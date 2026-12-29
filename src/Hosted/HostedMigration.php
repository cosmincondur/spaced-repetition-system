<?php

declare(strict_types=1);

namespace App\Hosted;

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

final class HostedMigration
{
    public static function run(Kernel $kernel, ArgvInput $input): int
    {
        $password = getenv('RECALL_MIGRATION_PASSWORD', true);
        $url = (string) getenv('DATABASE_URL', true);
        if (false === $password || '' === $password) {
            throw new \RuntimeException('Set RECALL_MIGRATION_PASSWORD for the hosted Post-deployment command.');
        }
        if (!preg_match('~\A(postgres(?:ql)?://)recall_runtime:[^@/?#]+@(.+)\z~', $url, $parts)) {
            throw new \RuntimeException('Hosted Post-deployment requires a PostgreSQL URL for recall_runtime.');
        }

        // Only this CLI process connects as the schema owner. Preserve the internal endpoint and TLS options.
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $parts[1].'recall_migrator:'.rawurlencode($password).'@'.$parts[2];
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $status = $application->run($input);
        if (0 !== $status || $input->hasParameterOption(['--dry-run', '--write-sql', '--help', '-h', '--version', '-V'])) {
            return $status;
        }

        // Repeat grants even on a no-op migration so a failed grant can be retried.
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        $db->transactional(static function (Connection $db): void {
            if ('recall_migrator' !== $db->fetchOne('SELECT current_user')
                || $db->fetchOne('SELECT EXISTS(SELECT FROM app_user WHERE is_owner)')) {
                throw new \RuntimeException('Check the migration login and use a dedicated hosted database.');
            }
            $db->executeStatement(<<<'SQL'
                GRANT SELECT ON app_user TO recall_runtime;
                GRANT INSERT (id, email, password, encrypted_seed, backup_codes, is_owner, email_verified_at)
                    ON app_user TO recall_runtime;
                GRANT UPDATE (password, backup_codes, study_timezone, new_card_limit, session_version, last_login_at, disabled_at)
                    ON app_user TO recall_runtime;
                GRANT SELECT, INSERT, UPDATE, DELETE ON deck, card, tag, card_tag, card_scheduling, review, progress_reset,
                    hosted_account_token, hosted_account_mail, billing_account, billing_event TO recall_runtime;
                GRANT INSERT ON hosted_retirement TO recall_runtime
                SQL);
        });
        fwrite(STDOUT, "Hosted runtime grants applied.\n");

        return 0;
    }
}
