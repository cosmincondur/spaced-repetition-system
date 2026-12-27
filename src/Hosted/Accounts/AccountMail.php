<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

final readonly class AccountMail
{
    private string $key;

    public function __construct(
        private Connection $db,
        private AccountSettings $settings,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] string $secret,
    ) {
        $this->key = hash_hkdf('sha256', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'recall hosted account mail');
    }

    public function queue(string $purpose, string $address, #[\SensitiveParameter] string $token, string $expiresAt): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $message = json_encode(['address' => $address, 'token' => $token], JSON_THROW_ON_ERROR);
        $this->db->insert('hosted_account_mail', [
            'id' => Uuid::v7()->toRfc4122(),
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $token),
            'payload' => base64_encode($nonce.sodium_crypto_secretbox($message, $nonce, $this->key)),
            'expires_at' => $expiresAt,
        ]);
    }

    public function deliverNext(MailerInterface $mailer): bool
    {
        return $this->db->transactional(function () use ($mailer): bool {
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT m.* FROM hosted_account_mail m
                WHERE m.retry_at <= CURRENT_TIMESTAMP AND m.expires_at > CURRENT_TIMESTAMP
                   AND EXISTS (SELECT FROM hosted_account_token t WHERE t.token_hash=m.token_hash)
                ORDER BY m.retry_at, m.id LIMIT 1 FOR UPDATE SKIP LOCKED
                SQL);
            if (!$row) {
                return false;
            }

            if ($this->enabled($row['purpose'])) {
                $bytes = base64_decode($row['payload'], true);
                $nonceLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
                $payload = $bytes && strlen($bytes) >= $nonceLength + SODIUM_CRYPTO_SECRETBOX_MACBYTES
                    ? sodium_crypto_secretbox_open(substr($bytes, $nonceLength), substr($bytes, 0, $nonceLength), $this->key)
                    : false;
                if (false !== $payload) {
                    $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                    try {
                        $this->send($mailer, $row['purpose'], $data['address'], $data['token']);
                    } catch (TransportExceptionInterface) {
                        $this->db->executeStatement(<<<'SQL'
                            UPDATE hosted_account_mail SET
                                attempts=attempts+1,
                                retry_at=CURRENT_TIMESTAMP + make_interval(mins => 5 * (1 << least(attempts, 6)))
                            WHERE id=?
                            SQL, [$row['id']]);

                        return true;
                    }
                }
            }
            $this->db->delete('hosted_account_mail', ['id' => $row['id']]);

            return true;
        });
    }

    public function removeExpired(): void
    {
        $this->db->executeStatement('DELETE FROM hosted_account_token WHERE expires_at <= CURRENT_TIMESTAMP');
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM hosted_account_mail m WHERE expires_at <= CURRENT_TIMESTAMP
                OR NOT EXISTS (SELECT FROM hosted_account_token t WHERE t.token_hash=m.token_hash)
            SQL);
    }

    private function enabled(string $purpose): bool
    {
        return match ($purpose) {
            'invite', 'verify-invite' => 'invite' === $this->settings->registration(),
            'verify-public' => 'public' === $this->settings->registration(),
            'reset' => $this->settings->recovery(),
            default => false,
        };
    }

    private function send(MailerInterface $mailer, string $purpose, string $address, #[\SensitiveParameter] string $token): void
    {
        [$subject, $path, $instruction] = match ($purpose) {
            'invite' => ['Your Recall invitation', '/register?invite=', 'Open your invitation'],
            'verify-invite', 'verify-public' => ['Verify your Recall email address', '/verify-email/', 'Verify your email address and choose a password'],
            'reset' => ['Reset your Recall password', '/reset-password/', 'Choose a new password'],
        };
        $link = $this->settings->origin().$path.$token;
        $mailer->send((new Email())->from($this->settings->sender())->to($address)->subject($subject)
            ->text("$instruction:\n$link\n\nIf you did not request this, you can ignore this message."));
    }
}
