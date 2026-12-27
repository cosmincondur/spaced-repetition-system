<?php

declare(strict_types=1);

namespace App\Hosted\Retention;

use App\Hosted\Accounts\AccountSettings;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mime\Email;

final readonly class RetentionNotices
{
    public function __construct(private Connection $db, private ClockInterface $clock, private AccountSettings $accounts)
    {
    }

    /** @param callable(Email): void $send */
    public function deliver(callable $send, ?string $policyStart = null): int
    {
        $now = $this->clock->now();
        $time = $now->format(DATE_ATOM);
        $anchor = RetentionSettings::ACTIVITY_ANCHOR;
        $this->db->executeStatement(<<<SQL
            DELETE FROM hosted_retention_notice n USING app_user u
            WHERE n.account_id=u.id AND (n.expires_at<=:now OR n.anchor<>$anchor)
            SQL, ['now' => $time, 'policy_start' => $policyStart]);
        $pending = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT account_id, anchor, days FROM hosted_retention_notice
            WHERE sent_at IS NULL AND expires_at>? AND retry_at<=? ORDER BY retry_at, account_id, days LIMIT 100
            SQL, [$time, $time]);
        $failures = 0;
        foreach ($pending as $notice) {
            $failures += (int) !$this->db->transactional(function () use ($notice, $send, $now, $time, $anchor, $policyStart): bool {
                $account = $this->db->fetchAssociative(<<<SQL
                    SELECT email, disabled_at, $anchor AS anchor
                    FROM app_user u WHERE id=:account FOR UPDATE
                    SQL, ['account' => $notice['account_id'], 'policy_start' => $policyStart]);
                if (!$account || $account['disabled_at'] || $account['anchor'] !== $notice['anchor']) {
                    return true;
                }
                $key = ['account_id' => $notice['account_id'], 'anchor' => $notice['anchor'], 'days' => $notice['days']];
                $delivery = $this->db->fetchAssociative(<<<'SQL'
                    SELECT attempts, expires_at FROM hosted_retention_notice
                    WHERE account_id=? AND anchor=? AND days=? AND sent_at IS NULL AND retry_at<=? FOR UPDATE
                    SQL, [...array_values($key), $time]);
                if (!$delivery) {
                    return true;
                }
                $message = $this->message($account['email'], $delivery['expires_at'], $key);
                try {
                    $send($message);
                } catch (\Exception) {
                    $attempt = min(16, 1 + (int) $delivery['attempts']);
                    $minutes = min(1440, 2 ** $attempt);
                    $this->db->update('hosted_retention_notice', [
                        'attempts' => $attempt, 'retry_at' => $now->modify("+$minutes minutes")->format(DATE_ATOM),
                    ], $key);

                    return false;
                }
                $this->db->update('hosted_retention_notice', ['sent_at' => $time], $key);

                return true;
            });
        }

        return $failures;
    }

    private function message(string $recipient, string $expiration, array $key): Email
    {
        $origin = $this->accounts->origin();
        $date = (new \DateTimeImmutable($expiration))->setTimezone(new \DateTimeZone('UTC'))->format('j F Y \a\t H:i \U\T\C');
        $message = (new Email())->from($this->accounts->sender())->to($recipient)
            ->subject('Your Recall account is scheduled for deletion')
            ->text("Your Recall account is scheduled for deletion on $date after six months of inactivity.\n\n"
                ."Sign in to keep using Recall: $origin/login\n"
                ."After signing in, use Settings to export your collection: $origin/settings\n");
        $message->getHeaders()->addIdHeader('Message-ID', hash('sha256', implode('|', $key)).'@'.parse_url($origin, PHP_URL_HOST));

        return $message;
    }
}
