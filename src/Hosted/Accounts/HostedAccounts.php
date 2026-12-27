<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Uid\Uuid;

final readonly class HostedAccounts
{
    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
        private AccountSettings $settings,
        private AccountMail $mail,
        private PasswordHasherFactoryInterface $hashers,
    ) {
    }

    public static function email(string $input): ?string
    {
        $email = strtolower(trim($input));

        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function validToken(#[\SensitiveParameter] string $token): bool
    {
        return 1 === preg_match('/\A[a-f0-9]{64}\z/D', $token);
    }

    public function invite(string $email): void
    {
        if ('invite' !== $this->settings->registration()) {
            throw new \DomainException('Invitation registration is disabled.');
        }
        $this->db->transactional(fn () => $this->issue('invite', $email, 7 * 86400));
    }

    public function requestRegistration(string $email, #[\SensitiveParameter] string $invitation): void
    {
        $mode = $this->settings->registration();
        if ('closed' === $mode) {
            return;
        }
        $this->db->transactional(function () use ($email, $invitation, $mode): void {
            if ($this->db->fetchOne('SELECT 1 FROM app_user WHERE email=?', [$email])) {
                return;
            }
            if ('invite' === $mode && (!self::validToken($invitation) || !$this->db->fetchOne(<<<'SQL'
                SELECT 1 FROM hosted_account_token WHERE purpose='invite' AND email=?
                    AND token_hash=? AND expires_at > CURRENT_TIMESTAMP FOR UPDATE
                SQL, [$email, hash('sha256', $invitation)]))) {
                return;
            }
            $this->issue('verify-'.$mode, $email, 3600);
        });
    }

    public function verify(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        $mode = $this->settings->registration();
        if ('closed' === $mode || !self::validToken($token)) {
            return false;
        }
        $hash = $this->passwordHash($password);

        return $this->db->transactional(function () use ($mode, $token, $hash): bool {
            if ('invite' === $mode) {
                // Requesting and consuming an invitation both lock its row before the verification token.
                $invited = $this->db->fetchOne(<<<'SQL'
                    SELECT i.email FROM hosted_account_token i JOIN hosted_account_token v ON i.email=v.email
                    WHERE i.purpose='invite' AND v.purpose='verify-invite' AND v.token_hash=?
                        AND i.expires_at > CURRENT_TIMESTAMP AND v.expires_at > CURRENT_TIMESTAMP FOR UPDATE OF i
                    SQL, [hash('sha256', $token)]);
                if (!$invited) {
                    return false;
                }
            }
            $email = $this->consume('verify-'.$mode, $token);
            if (!$email) {
                return false;
            }
            if ('invite' === $mode) {
                $this->db->delete('hosted_account_token', ['purpose' => 'invite', 'email' => $email]);
            }

            return 1 === $this->db->executeStatement(<<<'SQL'
                INSERT INTO app_user (id, email, password, encrypted_seed, backup_codes, is_owner, email_verified_at)
                VALUES (?, ?, ?, '', '[]', false, CURRENT_TIMESTAMP) ON CONFLICT (email) DO NOTHING
                SQL, [Uuid::v7()->toRfc4122(), $email, $hash]);
        });
    }

    public function requestReset(string $email): void
    {
        if (!$this->settings->recovery()) {
            return;
        }
        $this->db->transactional(function () use ($email): void {
            if ($this->db->fetchOne(<<<'SQL'
                SELECT 1 FROM app_user WHERE email=? AND NOT is_owner AND email_verified_at IS NOT NULL AND disabled_at IS NULL
                SQL, [$email])) {
                $this->issue('reset', $email, 1800);
            }
        });
    }

    public function reset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        if (!$this->settings->recovery() || !self::validToken($token)) {
            return false;
        }
        $hash = $this->passwordHash($password);

        return $this->db->transactional(function () use ($token, $hash): bool {
            $email = $this->consume('reset', $token);
            if (!$email) {
                return false;
            }

            return 1 === $this->db->executeStatement(<<<'SQL'
                UPDATE app_user SET password=?, session_version=session_version+1
                WHERE email=? AND NOT is_owner AND email_verified_at IS NOT NULL AND disabled_at IS NULL
                SQL, [$hash, $email]);
        });
    }

    private function issue(string $purpose, string $email, int $seconds): void
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = $this->clock->now()->modify("+$seconds seconds")->format(DATE_ATOM);
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO hosted_account_token (purpose, email, token_hash, expires_at) VALUES (?, ?, ?, ?)
            ON CONFLICT (purpose, email) DO UPDATE SET token_hash=excluded.token_hash, expires_at=excluded.expires_at
            SQL, [$purpose, $email, hash('sha256', $token), $expiresAt]);
        $this->mail->queue($purpose, $email, $token, $expiresAt);
    }

    private function consume(string $purpose, #[\SensitiveParameter] string $token): string|false
    {
        return $this->db->fetchOne(<<<'SQL'
            DELETE FROM hosted_account_token WHERE purpose=? AND token_hash=? AND expires_at > CURRENT_TIMESTAMP RETURNING email
            SQL, [$purpose, hash('sha256', $token)]);
    }

    private function passwordHash(#[\SensitiveParameter] string $password): string
    {
        if (strlen($password) < 14 || strlen($password) > 72) {
            throw new \DomainException('Use a password of 14–72 bytes.');
        }

        return $this->hashers->getPasswordHasher(User::class)->hash($password);
    }
}
