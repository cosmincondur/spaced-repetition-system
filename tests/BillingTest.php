<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\StripeWebhookController;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Billing\BillingInbox;
use App\Hosted\Billing\BillingService;
use App\Hosted\Billing\CardQuota;
use App\Hosted\Billing\CheckoutSession;
use App\Hosted\Billing\Plan;
use App\Hosted\Billing\StripeGateway;
use App\Hosted\Billing\StripeSubscription;
use App\Security\CollectionScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

#[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
#[WithEnvironmentVariable('RECALL_BILLING_ENABLED', '1')]
#[WithEnvironmentVariable('RECALL_BILLING_LIVE', '0')]
#[WithEnvironmentVariable('RECALL_STRIPE_SECRET_KEY', 'sk_test_local')]
#[WithEnvironmentVariable('RECALL_STRIPE_WEBHOOK_SECRET', 'whsec_local_test')]
#[WithEnvironmentVariable('RECALL_STRIPE_PRICE_PLUS', 'price_plus')]
#[WithEnvironmentVariable('RECALL_STRIPE_PRICE_PRO', 'price_pro')]
#[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://recall.example.invalid')]
final class BillingTest extends KernelTestCase
{
    private Connection $db;
    private string $schema;
    private string $accountId;
    private BillingConfig $config;
    private BillingService $billing;
    private BillingInbox $inbox;
    private FakeStripeGateway $stripe;
    private int $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertStringEndsWith('_test', $this->db->fetchOne('SELECT current_database()'));
        $this->schema = 'billing_'.bin2hex(random_bytes(6));
        $this->db->executeStatement("CREATE SCHEMA $this->schema");
        $this->db->executeStatement("SET search_path TO $this->schema");
        foreach ([
            'Version20261221000100', 'Version20261221000200', 'Version20261221000300',
            'Version20261227000100', 'Version20261227000200', 'Version20261227000300', 'Version20261227000400', 'Version20261227000500',
        ] as $version) {
            require_once dirname(__DIR__).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            $this->db->transactional(function () use ($migration): void {
                foreach ($migration->getSql() as $query) {
                    $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                }
            });
        }
        $this->accountId = Uuid::v7()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO app_user(id, email, password, encrypted_seed, backup_codes, is_owner, email_verified_at) VALUES (?, ?, 'synthetic', 'synthetic', '[]', false, now())",
            [$this->accountId, 'billing@example.invalid'],
        );
        $this->config = new BillingConfig();
        $this->stripe = new FakeStripeGateway();
        $this->now = time();
        $this->billing = new BillingService($this->db, $this->stripe, $this->config, new MockClock('@'.$this->now));
        $this->inbox = new BillingInbox($this->db, $this->billing, new NullLogger());
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->db->executeStatement("DROP SCHEMA $this->schema CASCADE");
        }
        parent::tearDown();
    }

    public function testCheckoutReusesAttemptAfterAConnectionFailure(): void
    {
        $this->config->check();
        $this->stripe->failCheckoutOnce = true;
        try {
            $this->billing->checkout($this->accountId, Plan::Plus);
            self::fail('Expected the simulated connection failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Simulated connection failure.', $error->getMessage());
        }
        self::assertSame('https://checkout.stripe.com/c/synthetic', $this->billing->checkout($this->accountId, Plan::Plus));
        self::assertSame('https://checkout.stripe.com/c/synthetic', $this->billing->checkout($this->accountId, Plan::Plus));
        self::assertSame(1, count(array_unique($this->stripe->attempts)));
        self::assertCount(2, $this->stripe->attempts);
        self::assertSame('https://billing.stripe.com/p/synthetic', $this->billing->portal($this->accountId));
        $this->expectExceptionMessage('Complete your open checkout');
        $this->billing->checkout($this->accountId, Plan::Pro);
    }

    public function testRetiredAccountCannotReserveCheckoutOrCreateStripeCustomer(): void
    {
        $this->db->executeStatement('UPDATE app_user SET disabled_at=now() WHERE id=?', [$this->accountId]);
        try {
            $this->billing->checkout($this->accountId, Plan::Plus);
            self::fail('A retired account started billing.');
        } catch (\DomainException $error) {
            self::assertSame('Billing requires an active verified account.', $error->getMessage());
        }
        self::assertSame(0, $this->stripe->customersCreated);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM billing_account'));
    }

    public function testSignedWebhooksAreDurableAndReconcileCurrentState(): void
    {
        $this->billing->checkout($this->accountId, Plan::Pro);
        $quota = new CardQuota($this->db);
        $this->stripe->remote = $this->subscription(Plan::Pro, paid: false);
        self::assertSame(400, $this->webhook('evt_bad_signature', correctlySigned: false));
        self::assertSame(400, $this->webhook('evt_wrong_mode', live: true));
        self::assertSame(204, $this->webhook('evt_first'));
        self::assertSame(204, $this->webhook('evt_first'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM billing_event'));
        self::assertTrue($this->inbox->processOne());
        self::assertFalse($this->inbox->processOne());
        self::assertSame(Plan::Free, $quota->planFor($this->accountId));

        $this->stripe->remote = $this->subscription(Plan::Pro);
        self::assertSame(204, $this->webhook('evt_paid'));
        $this->stripe->failSubscriptionOnce = true;
        self::assertTrue($this->inbox->processOne());
        self::assertSame(1, $this->db->fetchOne("SELECT attempts FROM billing_event WHERE id='evt_paid'"));
        self::assertTrue($this->inbox->replay('evt_paid'));
        self::assertTrue($this->inbox->processOne());
        self::assertSame(Plan::Pro, $quota->planFor($this->accountId));

        $this->stripe->remote = $this->subscription(Plan::Plus);
        self::assertSame(0, $this->inbox->reconcile());
        self::assertSame(Plan::Pro, $quota->planFor($this->accountId));
        $this->db->executeStatement("UPDATE billing_account SET access_until=now() - interval '1 minute'");
        self::assertSame(0, $this->inbox->reconcile());
        self::assertSame(Plan::Plus, $quota->planFor($this->accountId));
        $this->billing->setCancelAtPeriodEnd($this->accountId, true);
        self::assertTrue($this->db->fetchOne('SELECT cancel_at_period_end FROM billing_account'));
    }

    public function testHostedQuotaCountsArchivedCardsAndPreservesExistingCollection(): void
    {
        $scope = new CollectionScope($this->db);
        $quota = new CardQuota($this->db);
        $scope->run($this->accountId, function () use ($quota): void {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            $quota->assertCanAdd(100);
            $deck = $this->db->fetchOne("INSERT INTO deck (id,name) VALUES (uuidv7(),'Synthetic') RETURNING id");
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO card (id, deck_id, question, answer, archived_at)
                SELECT uuidv7(), ?, 'Archived question', 'Archived answer', now() FROM generate_series(1, 100)
                SQL, [$deck]);
        });
        try {
            $scope->run($this->accountId, function () use ($quota): void {
                $this->db->fetchOne('SELECT recall_lock_collection()');
                $quota->assertCanAdd(1);
            });
            self::fail('The Free limit allowed a new card.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('100 cards, including archived cards', $error->getMessage());
        }
        self::assertSame(100, $this->db->fetchOne('SELECT count(*) FROM card'));
    }

    public function testSecondActiveSubscriptionDoesNotReplaceConfirmedEntitlement(): void
    {
        $this->billing->checkout($this->accountId, Plan::Plus);
        $this->stripe->remote = $this->subscription(Plan::Plus);
        self::assertSame(204, $this->webhook('evt_first_payment'));
        self::assertTrue($this->inbox->processOne());

        $this->stripe->additional = new StripeSubscription(
            'sub_duplicate', 'cus_synthetic', 'active', Plan::Pro, $this->now + 7200, true, false,
        );
        self::assertSame(204, $this->webhook('evt_duplicate_subscription', subscriptionId: 'sub_duplicate'));
        self::assertTrue($this->inbox->processOne());
        self::assertSame('operator_review', $this->db->fetchOne("SELECT last_error FROM billing_event WHERE id='evt_duplicate_subscription'"));
        self::assertSame('sub_synthetic', $this->db->fetchOne('SELECT subscription_id FROM billing_account'));
        self::assertSame(Plan::Plus, (new CardQuota($this->db))->planFor($this->accountId));
    }

    private function webhook(string $id, bool $correctlySigned = true, bool $live = false, string $subscriptionId = 'sub_synthetic'): int
    {
        $body = json_encode([
            'id' => $id,
            'object' => 'event',
            'type' => 'invoice.paid',
            'livemode' => $live,
            'data' => ['object' => [
                'customer' => 'cus_synthetic',
                'parent' => ['subscription_details' => ['subscription' => $subscriptionId]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$body, $correctlySigned ? 'whsec_local_test' : 'different_synthetic_key');
        $request = Request::create('/billing/webhook', 'POST', server: ['HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature"], content: $body);

        return (new StripeWebhookController())->receive($request, $this->config, $this->inbox)->getStatusCode();
    }

    private function subscription(Plan $plan, bool $paid = true): StripeSubscription
    {
        return new StripeSubscription('sub_synthetic', 'cus_synthetic', 'active', $plan, $this->now + 3600, $paid, false);
    }
}

final class FakeStripeGateway implements StripeGateway
{
    public array $attempts = [];
    public int $customersCreated = 0;
    public bool $failCheckoutOnce = false;
    public bool $failSubscriptionOnce = false;
    public ?StripeSubscription $remote = null;
    public ?StripeSubscription $additional = null;

    public function createCustomer(string $accountId): string
    {
        ++$this->customersCreated;

        return 'cus_synthetic';
    }

    public function createCheckout(string $customer, string $price, string $attempt, int $expiresAt): CheckoutSession
    {
        $this->attempts[] = $attempt;
        if ($this->failCheckoutOnce) {
            $this->failCheckoutOnce = false;
            throw new \RuntimeException('Simulated connection failure.');
        }

        return $this->checkout('cs_synthetic');
    }

    public function checkout(string $sessionId): CheckoutSession
    {
        return new CheckoutSession($sessionId, 'open', 'https://checkout.stripe.com/c/synthetic');
    }

    public function portal(string $customer): string
    {
        return 'https://billing.stripe.com/p/synthetic';
    }

    public function subscription(string $subscriptionId): StripeSubscription
    {
        if ($this->failSubscriptionOnce) {
            $this->failSubscriptionOnce = false;
            throw new \RuntimeException('Simulated connection failure.');
        }

        foreach ([$this->remote, $this->additional] as $remote) {
            if ($remote?->id === $subscriptionId) {
                return $remote;
            }
        }

        throw new \LogicException('No synthetic subscription was configured.');
    }

    public function activeSubscriptions(string $customer): array
    {
        return array_values(array_filter([$this->remote?->id, $this->additional?->id]));
    }

    public function setCancelAtPeriodEnd(string $subscriptionId, bool $cancel): void
    {
        $remote = $this->subscription($subscriptionId);
        $this->remote = new StripeSubscription(
            $remote->id, $remote->customer, $remote->status, $remote->plan, $remote->periodEnd, $remote->invoicePaid, $cancel,
        );
    }
}
