<?php

declare(strict_types=1);

namespace App\Hosted\Retention;

use App\DeploymentMode;
use App\Hosted\Accounts\AccountSettings;

final readonly class RetentionSettings
{
    public function __construct(private AccountSettings $accounts)
    {
    }

    public function enabled(): bool
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return false;
        }

        return match (getenv('RECALL_RETENTION_ENABLED', true)) {
            false, '0' => false,
            '1' => true,
            default => throw new \RuntimeException('RECALL_RETENTION_ENABLED must be 0 or 1.'),
        };
    }

    public function check(): void
    {
        if (!$this->enabled()) {
            return;
        }
        if (!filter_var($this->accounts->sender(), FILTER_VALIDATE_EMAIL)
            || !preg_match('~\Asmtps?://~', $this->accounts->mailDsn())) {
            throw new \RuntimeException('Hosted retirement requires RECALL_MAIL_FROM and an SMTP RECALL_MAILER_DSN.');
        }
        $this->accounts->transport();
    }
}
