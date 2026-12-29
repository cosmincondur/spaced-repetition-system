<?php

declare(strict_types=1);

namespace App\Hosted;

use App\DeploymentMode;
use App\Hosted\Accounts\AccountSettings;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Retention\RetentionSettings;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class RuntimeCheck
{
    public function __construct(
        #[Autowire(lazy: true)] private Connection $db,
        private bool $requireHttpsProxy,
        private string $publicOrigin,
        private AccountSettings $accounts,
        private BillingConfig $billing,
        private RetentionSettings $retention,
    ) {
    }

    #[AsEventListener(priority: 250)]
    public function request(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return;
        }
        $request = $event->getRequest();
        // Coolify needs a live server before its Post-deployment command can run.
        if ('/health' === $request->getPathInfo()) {
            $this->checkConfiguration();

            return;
        }

        if ($request->getSchemeAndHttpHost() !== $this->publicOrigin) {
            throw new AccessDeniedHttpException('Use the configured Recall origin.');
        }
        if (!$request->isMethodSafe()) {
            $origin = $request->headers->get('Origin');
            $referer = $request->headers->get('Referer');
            if ((null !== $origin && $origin !== $this->publicOrigin)
                || (null === $origin && null !== $referer && !str_starts_with($referer, $this->publicOrigin.'/'))) {
                throw new AccessDeniedHttpException('Recall requires same-origin writes.');
            }
        }
        $this->check();
    }

    #[AsEventListener]
    public function command(ConsoleCommandEvent $event): void
    {
        if (DeploymentMode::Hosted === DeploymentMode::fromEnvironment()
            && 'doctrine:migrations:migrate' !== $event->getCommand()?->getName()) {
            $this->check();
        }
    }

    private function checkConfiguration(): void
    {
        if (!$this->requireHttpsProxy) {
            throw new \RuntimeException('Hosted Recall requires an HTTPS reverse proxy.');
        }
        $origin = parse_url($this->publicOrigin);
        if (false === filter_var($this->publicOrigin, FILTER_VALIDATE_URL) || !is_array($origin)
            || 'https' !== ($origin['scheme'] ?? null) || ($origin['host'] ?? '') !== strtolower($origin['host'] ?? '')
            || array_diff(array_keys($origin), ['scheme', 'host', 'port']) || 443 === ($origin['port'] ?? null)) {
            throw new \RuntimeException('Hosted Recall requires RECALL_PUBLIC_ORIGIN as an exact HTTPS origin.');
        }
        $restricted = $this->db->fetchOne(<<<'SQL'
            SELECT NOT EXISTS (
                SELECT FROM pg_roles WHERE (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb)
                    AND pg_has_role(oid, 'MEMBER')
            )
            SQL);
        if (!$restricted) {
            throw new \RuntimeException('Hosted Recall requires a restricted PostgreSQL runtime role.');
        }
        $this->accounts->check();
        $this->billing->check();
        $this->retention->check();
    }

    public function check(): void
    {
        $this->checkConfiguration();
        $isolated = $this->db->fetchOne(<<<'SQL'
            WITH collection(name) AS (
                VALUES ('deck'), ('card'), ('tag'), ('card_tag'), ('card_scheduling'), ('review'), ('progress_reset')
            )
            SELECT count(*) = 7 AND bool_and(
                c.relrowsecurity
                AND NOT pg_has_role(c.relowner, 'MEMBER')
                AND has_table_privilege(c.oid, 'SELECT')
                AND has_table_privilege(c.oid, 'INSERT')
                AND has_table_privilege(c.oid, 'UPDATE')
                AND has_table_privilege(c.oid, 'DELETE')
                AND NOT has_table_privilege(c.oid, 'TRUNCATE, TRIGGER')
            )
            FROM collection JOIN pg_class c ON c.oid=to_regclass(collection.name)
            SQL);
        $hostedTables = $this->db->fetchOne(<<<'SQL'
            SELECT to_regclass('hosted_account_token') IS NOT NULL AND to_regclass('hosted_account_mail') IS NOT NULL
               AND to_regclass('billing_account') IS NOT NULL AND to_regclass('billing_event') IS NOT NULL
               AND to_regclass('hosted_retirement') IS NOT NULL AND to_regclass('hosted_retention_notice') IS NOT NULL
               AND to_regclass('hosted_account_removal') IS NOT NULL
            SQL);
        if (!$isolated || !$hostedTables) {
            throw new ServiceUnavailableHttpException(10, 'Hosted Recall requires migrated collection tables with row security and runtime grants.');
        }
        if ($this->db->fetchOne('SELECT EXISTS(SELECT FROM app_user WHERE is_owner)')) {
            throw new \RuntimeException('Hosted Recall requires a separate database without a self-hosted owner.');
        }
    }
}
