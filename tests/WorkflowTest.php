<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ArchiveCommand;
use App\Entity\User;
use App\Hosted\Accounts\AccountSettings;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Billing\CardQuota;
use App\Hosted\Retention\AccountRetirement;
use App\Hosted\Retention\RetentionNotices;
use App\Hosted\Retention\RetentionSettings;
use App\Hosted\RuntimeCheck;
use App\Library\Cards;
use App\Library\Decks;
use App\Portability\CollectionArchive;
use App\Review\ReviewQueue;
use App\Review\StudyDay;
use App\Review\StudySettings;
use App\Scheduling\FsrsScheduler;
use App\Scheduling\Rating;
use App\Security\CollectionScope;
use App\Security\TotpVault;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Psr\Log\NullLogger;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Uid\Uuid;

final class WorkflowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private Connection $db;
    private KernelBrowser $client;
    private string $schema;
    private Decks $decks;
    private Cards $cards;
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get('app.auth_logger')->setHandlers([$this->log = new TestHandler()]);
        $this->db = self::getContainer()->get(Connection::class);
        self::assertStringEndsWith('_test', $this->db->fetchOne('SELECT current_database()'), 'Use a separate, migrated *_test database.');
        $this->schema = 'fixture_'.bin2hex(random_bytes(8));
        $this->db->executeStatement("CREATE SCHEMA $this->schema");
        $this->db->executeStatement("SET search_path TO $this->schema");
        foreach (glob(dirname(__DIR__).'/migrations/Version*.php') as $file) {
            $this->migrate(basename($file, '.php'), 'up');
        }
        $this->decks = new Decks($this->db);
        $this->cards = new Cards($this->db, $this->decks, new CardQuota($this->db));
    }

    private function migrate(string $version, string $direction): void
    {
        require_once dirname(__DIR__).'/migrations/'.$version.'.php';
        $class = 'DoctrineMigrations\\'.$version;
        $migration = new $class($this->db, new NullLogger());
        $migration->$direction(new Schema());
        $this->db->transactional(function () use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->db->executeStatement("DROP SCHEMA $this->schema CASCADE");
        }
        parent::tearDown();
    }

    private function owner(array $codes = [], string $email = 'owner@example.invalid', bool $isOwner = true): array
    {
        $otp = TOTP::create();
        $password = bin2hex(random_bytes(16));
        $user = new User(Uuid::v7()->toRfc4122(), $email, $isOwner);
        $user->changePassword(password_hash($password, PASSWORD_DEFAULT));
        $user->enroll(self::getContainer()->get(TotpVault::class)->encrypt($otp->getSecret()), $codes);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $em->clear();

        return [$user, $password, $otp];
    }

    private function legacyOwner(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db->insert('app_user', [
            'id' => $id,
            'email' => 'legacy@example.invalid',
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'encrypted_seed' => self::getContainer()->get(TotpVault::class)->encrypt(TOTP::create()->getSecret()),
            'backup_codes' => json_encode([hash('sha256', 'synthetic-recovery-code')], JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    public function testCollectionUpgradePreservesLegacyRowsAndIdentity(): void
    {
        $version = 'Version20261227000100';
        $this->migrate('Version20261227000600', 'down');
        $this->migrate('Version20261227000500', 'down');
        $this->migrate('Version20261227000400', 'down');
        $this->migrate('Version20261227000300', 'down');
        $this->migrate('Version20261227000200', 'down');
        $this->migrate($version, 'down');
        $ownerId = $this->legacyOwner();
        $deck = $this->db->fetchOne("INSERT INTO deck(id, name) VALUES (uuidv7(), 'Legacy deck') RETURNING id");
        $card = $this->db->fetchOne(<<<'SQL'
            INSERT INTO card (id, deck_id, question, answer, question_image)
            VALUES (uuidv7(), ?, 'Legacy question', 'Legacy answer', '{"alt":"Legacy image"}')
            RETURNING id
            SQL, [$deck]);
        $tag = $this->db->fetchOne("INSERT INTO tag (id, name) VALUES (uuidv7(), 'legacy') RETURNING id");
        $this->db->insert('card_tag', ['card_id' => $card, 'tag_id' => $tag]);
        $memory = '{"state":2}';
        $this->db->insert('card_scheduling', ['card_id' => $card, 'revision' => 3, 'due_at' => '2026-12-27 12:00:00+00', 'memory' => $memory]);
        $this->db->insert('progress_reset', ['card_id' => $card, 'revision' => 2, 'previous_state' => $memory]);
        $this->db->insert('review', [
            'id' => Uuid::v7()->toRfc4122(), 'submission_id' => Uuid::v7()->toRfc4122(),
            'card_id' => $card, 'deck_id_at_review' => $deck, 'reviewed_at' => '2026-12-26 12:00:00+00',
            'rating' => 3, 'previous_state' => '{}', 'new_state' => $memory, 'algorithm' => 'FSRS-6', 'revision' => 1,
        ]);
        $tables = ['app_user', 'deck', 'card', 'tag', 'card_tag', 'card_scheduling', 'review', 'progress_reset'];
        $legacy = [];
        foreach ($tables as $table) {
            $legacy[$table] = $this->db->fetchOne("SELECT to_jsonb(row) FROM $table row");
        }

        $this->migrate($version, 'up');

        foreach ($tables as $table) {
            self::assertSame($legacy[$table], $this->db->fetchOne("SELECT to_jsonb(row) - 'account_id' FROM $table row"), $table);
            if ('app_user' !== $table) {
                self::assertSame($ownerId, $this->db->fetchOne("SELECT account_id FROM $table"), $table);
            }
        }

        $this->migrate($version, 'down');
        self::assertSame($legacy['card'], $this->db->fetchOne('SELECT to_jsonb(row) FROM card row'));
    }

    public function testCollectionUpgradeRefusesOwnerlessLegacyDataAndCanBeRetried(): void
    {
        $version = 'Version20261227000100';
        $this->migrate('Version20261227000600', 'down');
        $this->migrate('Version20261227000500', 'down');
        $this->migrate('Version20261227000400', 'down');
        $this->migrate('Version20261227000300', 'down');
        $this->migrate('Version20261227000200', 'down');
        $this->migrate($version, 'down');
        $deck = $this->db->fetchOne("INSERT INTO deck (id, name) VALUES (uuidv7(), 'Unassigned deck') RETURNING id");

        try {
            $this->migrate($version, 'up');
            self::fail('Upgrade accepted a non-empty collection without an owner.');
        } catch (DriverException $error) {
            self::assertStringContainsString('Provision the existing collection owner', $error->getMessage());
        }

        $ownerId = $this->legacyOwner();
        $this->migrate($version, 'up');
        self::assertSame($ownerId, $this->db->fetchOne('SELECT account_id FROM deck WHERE id = ?', [$deck]));
    }

    public function testRestrictedRoleAndHttpKeepCollectionsIndependent(): void
    {
        [$first] = $this->owner();
        [$second] = $this->owner(email: 'student@example.invalid', isOwner: false);
        $role = $this->schema.'_runtime';
        $this->db->executeStatement("CREATE ROLE $role NOLOGIN");
        try {
            $this->db->executeStatement("GRANT USAGE ON SCHEMA $this->schema TO $role");
            $this->db->executeStatement("GRANT SELECT ON app_user TO $role");
            $this->db->executeStatement("GRANT UPDATE (study_timezone, new_card_limit) ON app_user TO $role");
            $this->db->executeStatement("GRANT SELECT, INSERT, UPDATE, DELETE ON deck, card, tag, card_tag, card_scheduling, review, progress_reset TO $role");
            $this->db->executeStatement("SET ROLE $role");
            $scope = self::getContainer()->get(CollectionScope::class);
            $firstId = $first->getId();
            $secondId = $second->getId();
            [$deck, $card] = $scope->run($firstId, function (): array {
                $this->decks->save(null, 'Private deck', '', null);
                $deck = $this->decks->options()[0]['id'];
                $this->cards->save(null, [
                    'question' => 'First private question', 'answer' => 'First private answer',
                    'deck_id' => $deck, 'source' => '',
                ], 'private', 0);

                return [$deck, $this->cards->search('', '', null, '', 1)[0]['id']];
            });
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));
            self::assertNull($this->db->fetchOne('SELECT recall_session_account()'));
            $scope->run($secondId, function () use ($card): void {
                self::assertSame([], $this->cards->search('', '', null, '', 1));
                self::assertSame(0, $this->db->executeStatement("UPDATE card SET question='Changed' WHERE id=?", [$card]));
            });
            try {
                $scope->run($secondId, fn () => $this->db->insert('deck', [
                    'id' => Uuid::v7()->toRfc4122(), 'name' => 'Wrong account', 'account_id' => $firstId,
                ]));
                self::fail('PostgreSQL allowed a write into another account.');
            } catch (DriverException $error) {
                self::assertSame('42501', $error->getSQLState());
                self::assertNull($this->db->fetchOne('SELECT recall_session_account()'));
            }

            $this->client->loginUser($second);
            foreach (['/cards/edit/'.$card, '/cards/'.$card.'/image/question', '/decks/edit/'.$deck, '/?deck='.$deck] as $path) {
                $this->client->request('GET', $path);
                self::assertResponseStatusCodeSame(404);
            }
            foreach (['/cards?q=First&account_id='.$firstId, '/statistics', '/'] as $path) {
                $this->client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('First private question', $this->client->getResponse()->getContent());
            }
            $this->client->request('GET', '/settings');
            $this->client->submitForm('Download JSON');
            self::assertResponseIsSuccessful();
            self::assertSame([], json_decode($this->client->getInternalResponse()->getContent(), flags: JSON_THROW_ON_ERROR)->card);

            $archive = self::getContainer()->get(CollectionArchive::class);
            $json = '';
            $archive->export(static function (string $chunk) use (&$json): void {
                $json .= $chunk;
            }, $firstId);
            self::assertStringNotContainsString('account_id', $json);
            $scope->run($secondId, fn () => $archive->restore($json));
            $scope->run($secondId, function () use ($card, $deck): void {
                $this->cards->save($card, [
                    'question' => 'Second question', 'answer' => 'Second answer',
                    'deck_id' => $deck, 'source' => '',
                ], 'private', 0);
                self::assertSame('Second question', $this->cards->find($card)['question']);
            });
            $scope->run($firstId, function () use ($card): void {
                self::assertSame('First private question', $this->cards->find($card)['question']);
            });
            $this->client->request('GET', '/settings');
            $this->client->submitForm('Save study preferences', ['timezone' => 'UTC', 'daily_limit' => '0']);
            self::assertResponseRedirects('/settings', 303);
            $settings = self::getContainer()->get(StudySettings::class);
            self::assertSame(0, $scope->run($secondId, fn () => $settings->day())->limit);
            self::assertSame('UTC', $scope->run($secondId, fn () => $settings->day())->timezone);
            self::assertGreaterThan(0, $scope->run($firstId, fn () => $settings->day())->limit);
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));
        } finally {
            $this->db->executeStatement('RESET ROLE');
            $this->db->executeStatement("DROP OWNED BY $role");
            $this->db->executeStatement("DROP ROLE $role");
        }
    }

    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://recall.example.invalid')]
    public function testHostedStartupRequiresAnIsolatedDatabaseRole(): void
    {
        $accounts = new AccountSettings();
        $check = new RuntimeCheck($this->db, true, 'https://recall.example.invalid', $accounts, new BillingConfig(), new RetentionSettings($accounts));
        try {
            $check->check();
            self::fail('Hosted accepted the database owner role.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('restricted PostgreSQL runtime role', $error->getMessage());
        }

        $role = $this->schema.'_runtime';
        $this->db->executeStatement("CREATE ROLE $role NOLOGIN");
        try {
            $this->db->executeStatement("GRANT USAGE ON SCHEMA $this->schema TO $role");
            $this->db->executeStatement("GRANT SELECT ON app_user TO $role");
            $this->db->executeStatement("GRANT SELECT, INSERT, UPDATE, DELETE ON deck, card, tag, card_tag, card_scheduling, review, progress_reset TO $role");
            $this->db->executeStatement("SET ROLE $role");
            $check->check();
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM deck'));
            putenv('RECALL_DEPLOYMENT_MODE=hosted');
            try {
                $this->client->request('GET', '/login', server: [
                    'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https',
                    'HTTP_X_FORWARDED_FOR' => '192.0.2.24', 'HTTP_HOST' => 'recall.example.invalid',
                ]);
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('input[name="_csrf_token"]');
                $this->client->request('POST', '/login', server: [
                    'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https',
                    'HTTP_X_FORWARDED_FOR' => '192.0.2.24', 'HTTP_HOST' => 'recall.example.invalid',
                    'HTTP_ORIGIN' => 'https://other.example.invalid',
                ]);
                self::assertResponseStatusCodeSame(403);
            } finally {
                putenv('RECALL_DEPLOYMENT_MODE');
            }

            $this->db->executeStatement('RESET ROLE');
            $this->owner();
            $this->db->executeStatement("SET ROLE $role");
            $this->expectExceptionMessage('separate database without a self-hosted owner');
            $check->check();
        } finally {
            $this->db->executeStatement('RESET ROLE');
            $this->db->executeStatement("DROP OWNED BY $role");
            $this->db->executeStatement("DROP ROLE $role");
        }
    }

    public function testHostedUploadsAndImageArchivesRequireExplicitTextOnlyImport(): void
    {
        [$owner] = $this->owner();
        $this->decks->save(null, 'Media', '', null);
        $deckId = $this->decks->options()[0]['id'];
        $fields = ['question' => 'Private question', 'answer' => 'Answer', 'deck_id' => $deckId, 'source' => ''];
        $image = ['mime' => 'image/png', 'alt' => 'Synthetic image',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0ioAAAAASUVORK5CYII='];
        $this->cards->save(null, $fields, '', 0, ['question_image' => $image]);
        $archive = self::getContainer()->get(CollectionArchive::class);
        $scope = self::getContainer()->get(CollectionScope::class);
        $json = '';
        $archive->export(static function (string $chunk) use (&$json): void {
            $json .= $chunk;
        }, $owner->getId());
        $this->db->executeStatement('TRUNCATE deck, tag CASCADE');

        putenv('RECALL_DEPLOYMENT_MODE=hosted');
        try {
            try {
                $this->cards->save(null, $fields, '', 0, ['question_image' => $image]);
                self::fail('Hosted accepted a new image upload.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('New image uploads are disabled', $error->getMessage());
            }
            try {
                $scope->run($owner->getId(), fn () => $archive->restore($json));
                self::fail('Hosted accepted an archive containing an image.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('import without images', $error->getMessage());
                self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM deck'));
            }
            $scope->run($owner->getId(), fn () => $archive->restore($json, withoutImages: true));
            self::assertNull($this->db->fetchOne('SELECT question_image FROM card'));
            self::assertSame('Private question', $this->db->fetchOne('SELECT question FROM card'));
            self::assertStringContainsString('Synthetic image', $json);
        } finally {
            putenv('RECALL_DEPLOYMENT_MODE');
        }
    }

    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://recall.example.invalid')]
    #[WithEnvironmentVariable('RECALL_MAIL_FROM', 'recall@example.invalid')]
    public function testInactivityNoticesRetryAndWaitForBillingBeforeRemoval(): void
    {
        [$owner] = $this->owner();
        [$account] = $this->owner(email: 'inactive@example.invalid', isOwner: false);
        $accountId = $account->getId();
        $this->db->update('app_user', [
            'created_at' => '2025-01-31 16:00:00+00', 'email_verified_at' => '2025-01-31 16:00:00+00',
        ], ['id' => $accountId]);
        $scope = self::getContainer()->get(CollectionScope::class);
        $scope->run($accountId, fn () => $this->fixture());
        $clock = new MockClock('2025-07-01 16:00:00 UTC');
        $retirement = new AccountRetirement($this->db, $clock);
        $mailer = new RetentionNotices($this->db, $clock, new AccountSettings());
        self::assertSame(0, $retirement->sweep(true, '2025-07-01T00:00:00+00:00')['queued']);
        self::assertNull($this->db->fetchOne('SELECT disabled_at FROM app_user WHERE id=?', [$accountId]));
        self::assertSame(1, $retirement->sweep(false)['queued']);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM hosted_retention_notice'));
        self::assertSame(1, $retirement->sweep(true)['queued']);
        self::assertSame(1, $mailer->deliver(static function (): never {
            throw new \RuntimeException('Synthetic transport failure.');
        }));
        self::assertSame(0, $mailer->deliver(static function (): never {
            throw new \LogicException('Retried before retry deadline.');
        }));
        $clock->modify('+5 minutes');
        $messages = [];
        self::assertSame(0, $mailer->deliver(static function (Email $mail) use (&$messages): void {
            $messages[] = $mail;
        }));
        self::assertCount(1, $messages);
        self::assertStringContainsString('31 July 2025', $messages[0]->getTextBody());

        $this->db->update('app_user', ['last_login_at' => '2025-07-02 12:00:00+00'], ['id' => $accountId]);
        $clock->modify('+24 days');
        self::assertSame(0, $retirement->sweep(true)['queued']);
        $mailer->deliver(static function (): never { throw new \LogicException('Sent an obsolete reminder.'); });
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM hosted_retention_notice'));

        $this->db->update('app_user', ['last_login_at' => null], ['id' => $accountId]);
        self::assertSame(1, $retirement->sweep(true)['queued']);
        self::assertSame(7, $this->db->fetchOne('SELECT days FROM hosted_retention_notice'));
        $this->db->insert('billing_account', [
            'account_id' => $accountId, 'customer_id' => 'cus_test', 'subscription_id' => 'sub_test', 'subscription_status' => 'active',
        ]);
        $clock->modify('+6 days');
        self::assertSame(1, $retirement->sweep(true)['awaiting_billing']);
        self::assertSame(1, $this->db->fetchOne('SELECT session_version FROM app_user WHERE id=?', [$accountId]));
        self::assertCount(1, $retirement->pendingBilling());
        $this->db->update('billing_account', ['subscription_status' => 'canceled'], ['account_id' => $accountId]);
        self::assertSame(1, $retirement->sweep(true)['awaiting_billing']);
        $retirement->confirmBilling($accountId);
        self::assertSame(1, $retirement->sweep(true)['removed']);
        self::assertFalse($this->db->fetchOne('SELECT id FROM app_user WHERE id=?', [$accountId]));
        self::assertSame($owner->getId(), $this->db->fetchOne('SELECT id FROM app_user'));
        self::assertSame($accountId, $this->db->fetchOne('SELECT account_id FROM hosted_account_removal'));
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM deck'));

        $this->db->insert('app_user', [
            'id' => $accountId, 'email' => 'restored@example.invalid', 'password' => 'synthetic hash',
            'encrypted_seed' => '', 'backup_codes' => '[]', 'is_owner' => 'false',
        ]);
        self::assertSame(1, $retirement->reapplyRemovals(false));
        self::assertSame($accountId, $this->db->fetchOne('SELECT id FROM app_user WHERE NOT is_owner'));
        self::assertSame(1, $retirement->reapplyRemovals(true));
        self::assertSame(0, $retirement->reapplyRemovals(true));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM hosted_account_removal'));
    }

    private function startLogin(string $password): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => 'owner@example.invalid', '_password' => $password]);
        self::assertResponseRedirects('/2fa', 303);
        $this->client->followRedirect();
    }

    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('TRUSTED_PROXIES', '192.0.2.10')]
    public function testHttpsProxyRequiredBeforeAuthentication(): void
    {
        $this->client->request('GET', '/health');
        self::assertResponseIsSuccessful();
        $server = [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.34',
        ];
        foreach ([
            ['REMOTE_ADDR' => '192.0.2.11'],
            ['HTTP_X_FORWARDED_PROTO' => 'http'],
            ['HTTP_X_FORWARDED_FOR' => ''],
        ] as $invalid) {
            $this->client->request('POST', '/login', server: $invalid + $server);
            self::assertResponseStatusCodeSame(503);
            self::assertResponseNotHasHeader('Set-Cookie');
        }
        self::assertSame(['peer' => '192.0.2.11'], $this->log->getRecords()[0]->context);
        $this->client->request('GET', '/login', server: $server);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getRequest()->isSecure());
        self::assertSame('198.51.100.34', $this->client->getRequest()->getClientIp());
    }

    public function testAnonymousLoginAndFailureLogging(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->client->getRequest()->getSession()->isStarted());
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertStringNotContainsString('ga.jspm.io', $this->client->getResponse()->getContent());

        $details = ['_username' => 'owner@example.invalid', '_password' => 'never-log-this'];
        $this->client->submitForm('Sign in', $details, 'POST', ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseRedirects('/login');
        self::assertSame(InvalidCsrfTokenException::class, $this->log->getRecords()[0]->context['reason']);
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', $details);
        self::assertResponseRedirects('/login');
        $record = $this->log->getRecords()[1];
        self::assertSame('password', $record->context['stage']);
        self::assertNotSame(InvalidCsrfTokenException::class, $record->context['reason']);
        foreach ($details as $value) {
            self::assertStringNotContainsString($value, json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    public function testAnonymousRequestToProtectedPageStartsNoSession(): void
    {
        // The entry point's target path used to start a session for every anonymous
        // request, leaving one session file per request on the sessions volume.
        $this->client->request('GET', '/cards');
        self::assertResponseRedirects('/login');
        self::assertFalse($this->client->getRequest()->getSession()->isStarted());
        self::assertSame([], $this->client->getRequest()->getSession()->all());
        self::assertResponseNotHasHeader('Set-Cookie');

        $this->client->request('POST', '/cards/diagram-preview', ['source' => 'A --> B']);
        self::assertResponseRedirects('/login', 303);
        self::assertResponseNotHasHeader('Set-Cookie');
    }

    public function testRestoreRejectsOversizedCardFields(): void
    {
        [$user] = $this->owner();
        $this->client->loginUser($user);
        $this->fixture();
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Download JSON');
        $archive = json_decode($this->client->getInternalResponse()->getContent(), false, flags: JSON_THROW_ON_ERROR);
        $archive->card[0]->question = str_repeat('a', 65537);
        $file = tempnam(sys_get_temp_dir(), 'recall-test-');
        try {
            file_put_contents($file, json_encode($archive, JSON_THROW_ON_ERROR));
            $this->db->executeStatement('TRUNCATE deck, tag CASCADE');
            $this->client->request('GET', '/settings');
            $this->client->submitForm('Restore JSON', ['archive' => $file]);
            $this->client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'A card exceeds the maximum question, answer or source length.');
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));
        } finally {
            unlink($file);
        }
    }

    public function testCardFieldsAreBounded(): void
    {
        $this->owner();
        $this->decks->save(null, 'Limits', '', null);
        $deck = $this->decks->options()[0]['id'];
        $max = str_repeat('a', 65536);
        $this->cards->save(null, ['question' => $max, 'answer' => $max, 'deck_id' => $deck, 'source' => ''], '', 0);
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM card'));

        foreach (['question', 'answer'] as $field) {
            $data = ['question' => 'Q', 'answer' => 'A', 'deck_id' => $deck, 'source' => ''];
            $data[$field] = str_repeat('a', 65537);
            try {
                $this->cards->save(null, $data, '', 0);
                self::fail("Expected the oversized $field to be rejected.");
            } catch (\DomainException $e) {
                self::assertStringContainsString('65536', $e->getMessage());
            }
        }
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM card'));
    }

    public function testSessionPersistsOnlyAfterVerificationAndExpiresExactlyOnce(): void
    {
        $clock = self::mockTime();
        [, $password] = $this->owner(['one-use']);
        $this->startLogin($password);
        $jar = $this->client->getCookieJar();
        $pending = $jar->all()[0];
        self::assertNull($pending->getExpiresTime());
        $this->client->submitForm('Verify', ['_auth_code' => 'invalid']);
        self::assertNull($jar->all()[0]->getExpiresTime());
        $this->client->followRedirect();
        $this->client->submitForm('Verify', ['_auth_code' => 'one-use']);
        self::assertResponseRedirects('/');
        $cookie = $jar->all()[0];
        self::assertNotSame($pending->getValue(), $cookie->getValue());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame($clock->now()->getTimestamp() + 2592000, (int) $cookie->getExpiresTime());

        // Reopen the browser with just the persistent cookie. Activity must not extend it.
        $this->client->restart();
        $jar->set($cookie);
        $clock->sleep(2591999);
        $this->client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
        $clock->sleep(1);
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');
    }

    public function testSignOutAndPasswordRotationRevokeSavedSessions(): void
    {
        [$user, $password] = $this->owner(['first-code', 'second-code']);
        $this->startLogin($password);
        $this->client->submitForm('Verify', ['_auth_code' => 'first-code']);
        $jar = $this->client->getCookieJar();
        $saved = $jar->all()[0];
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Sign out');
        $jar->set($saved);
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');

        $this->startLogin($password);
        $this->client->submitForm('Verify', ['_auth_code' => 'second-code']);
        self::assertResponseRedirects('/');
        $this->db->update('app_user', ['password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)], ['id' => $user->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');
    }

    public function testFactorLimitFollowsOwnerAcrossAddresses(): void
    {
        [, $password] = $this->owner(['single-use-code']);
        $this->startLogin($password);
        for ($i = 1; $i <= 11; ++$i) {
            if (11 === $i) {
                $this->client->getCookieJar()->clear();
                $this->startLogin($password);
            }
            $code = 11 === $i ? 'single-use-code' : 'incorrect-code';
            $this->client->submitForm('Verify', ['_auth_code' => $code], 'POST', ['REMOTE_ADDR' => "192.0.2.$i"]);
            self::assertResponseRedirects('/2fa');
            $this->client->followRedirect();
        }
        $records = $this->log->getRecords();
        self::assertCount(11, $records);
        self::assertSame(InvalidTwoFactorCodeException::class, $records[9]->context['reason']);
        self::assertSame(TooManyLoginAttemptsAuthenticationException::class, $records[10]->context['reason']);
        self::assertSame('2fa', $records[10]->context['stage']);
        self::assertSame('192.0.2.11', $records[10]->context['ip']);
        self::assertStringNotContainsString('single-use-code', json_encode($records, JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->db->fetchOne('SELECT json_array_length(backup_codes) FROM app_user'));
    }

    public function testAnonymousFactorPostsOnlyConsumeIpLimit(): void
    {
        [, $password] = $this->owner(['one-use']);
        for ($i = 0; $i < 8; ++$i) {
            $this->client->request('POST', '/2fa/check', server: ['REMOTE_ADDR' => '192.0.2.43']);
            self::assertResponseRedirects('/login');
        }
        for ($i = 0; $i < 9; ++$i) {
            $this->client->request('POST', '/2fa/check', server: ['REMOTE_ADDR' => '192.0.2.42']);
        }
        self::assertResponseStatusCodeSame(429);
        self::assertSame('ip_limit', $this->log->getRecords()[0]->context['reason']);
        $this->startLogin($password);
        $this->client->submitForm('Verify', ['_auth_code' => 'one-use']);
        self::assertResponseRedirects('/');
    }

    public function testRecoveryAndOwnerResetAfterKeyLoss(): void
    {
        $command = new CommandTester((new Application(self::$kernel))->find('app:owner'));
        $password = bin2hex(random_bytes(16));
        $result = $command->run([], ['owner@example.invalid', $password, $password]);
        self::assertSame(0, $result->statusCode);
        $this->fixture();
        $id = $this->db->fetchOne('SELECT id FROM app_user');
        $oldVault = new TotpVault(bin2hex(random_bytes(32)));
        $this->db->update('app_user', ['encrypted_seed' => $oldVault->encrypt(TOTP::create()->getSecret())], ['id' => $id]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $password = bin2hex(random_bytes(16));
        $result = $command->run(['--reset-2fa' => true], [$password, $password]);
        self::assertSame(0, $result->statusCode);
        self::assertSame($id, $this->db->fetchOne('SELECT id FROM app_user'));
        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM card'));
        self::assertSame(8, preg_match_all('/^[0-9a-f]{24}$/m', $result->getOutput(), $matches));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $code = $matches[0][0];
        $this->startLogin($password);
        $this->client->submitForm('Verify', ['_auth_code' => $code]);
        self::assertResponseRedirects('/');
        self::assertSame(7, $this->db->fetchOne('SELECT json_array_length(backup_codes) FROM app_user'));
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Sign out');
        $this->startLogin($password);
        $this->client->submitForm('Verify', ['_auth_code' => $code]);
        self::assertResponseRedirects('/2fa');
    }

    public function testWebExportDeleteAndRestore(): void
    {
        [$user] = $this->owner();
        $this->client->loginUser($user);
        $this->fixture();
        self::assertSame(['Parent', 'Parent / Child'], array_column($this->decks->options(), 'path'));
        self::assertSame(2, $this->decks->all()[0]['total']);
        $id = $this->db->fetchOne('SELECT id FROM card ORDER BY id LIMIT 1');
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Download JSON');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->client->getInternalResponse()->getContent();
        self::assertCount(2, json_decode($json, false, flags: JSON_THROW_ON_ERROR)->card);
        self::assertStringNotContainsString('owner@example.invalid', $json);

        foreach (['Archive', 'Confirm permanent deletion'] as $button) {
            $this->client->request('GET', '/cards/edit/'.$id);
            $this->client->submitForm($button);
            self::assertResponseRedirects('/cards', 303);
        }
        self::assertFalse($this->db->fetchOne('SELECT id FROM card WHERE id = ?', [$id]));

        $file = tempnam(sys_get_temp_dir(), 'recall-test-');
        try {
            file_put_contents($file, $json);
            $this->client->request('GET', '/settings');
            $this->client->submitForm('Restore JSON', ['archive' => $file]);
            $this->client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'Restore requires an empty collection');
            $this->db->executeStatement('TRUNCATE deck, tag CASCADE');
            $this->client->submitForm('Restore JSON', ['archive' => $file]);
            $this->client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'Collection restored');
            self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM card'));
            self::assertSame($id, $this->cards->find($id)['id']);
        } finally {
            unlink($file);
        }
    }

    public function testCardImageFollowsTheAnswerAndSurvivesExport(): void
    {
        [$user] = $this->owner();
        $this->decks->save(null, 'Media', '', null);
        $deck = $this->decks->options()[0]['id'];
        $url = '/cards/edit?deck='.$deck;
        $this->client->loginUser($user);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0ioAAAAASUVORK5CYII=', true);
        $file = tempnam(sys_get_temp_dir(), 'recall-image-');
        try {
            file_put_contents($file, $bytes);
            $this->client->request('GET', $url);
            $this->client->submitForm('Save card', [
                'question' => 'Trace the request.',
                'answer' => "```diagram\nRequest ..|> Controller\n```",
                'question_image' => $file,
                'question_image_alt' => 'Synthetic prompt',
                'answer_image' => $file,
                'answer_image_alt' => 'Synthetic request diagram',
            ]);
            self::assertResponseStatusCodeSame(303);
            $id = $this->db->fetchOne("SELECT id FROM card WHERE question='Trace the request.'");
            $imageUrl = '/cards/'.$id.'/image/answer';

            $this->client->request('GET', '/?deck='.$deck);
            self::assertSelectorExists('.question img[alt="Synthetic prompt"]');
            self::assertSelectorExists('details:not([open]) .card-diagram');
            self::assertSelectorExists('details:not([open]) img[alt="Synthetic request diagram"]');
            $this->client->request('GET', '/cards?deck='.$deck.'&q=Trace');
            self::assertSelectorExists('details:not([open]) .card-diagram');
            $this->client->request('GET', $imageUrl);
            self::assertResponseHeaderSame('Content-Type', 'image/png');
            self::assertSame($bytes, $this->client->getInternalResponse()->getContent());

            $archive = self::getContainer()->get(CollectionArchive::class);
            $json = '';
            $archive->export(static function (string $chunk) use (&$json): void {
                $json .= $chunk;
            });
            $data = json_decode($json);
            self::assertSame(2, $data->version);
            $this->db->executeStatement('TRUNCATE deck, tag CASCADE');
            $archive->restore($json);
            self::assertSame($bytes, base64_decode($this->cards->image($id, 'answer')['data'], true));

            $this->client->request('GET', '/cards/edit/'.$id);
            $this->client->submitForm('Save card', ['answer_image_remove' => '1']);
            self::assertResponseStatusCodeSame(303);
            $this->client->request('GET', $imageUrl);
            self::assertResponseStatusCodeSame(404);

            $data->version = 1;
            foreach ($data->card as $row) {
                unset($row->question_image, $row->answer_image);
            }
            $this->db->executeStatement('TRUNCATE deck, tag CASCADE');
            $archive->restore(json_encode($data, JSON_THROW_ON_ERROR));
            self::assertNull($this->cards->image($id, 'answer'));
            self::assertSame('Trace the request.', $this->cards->find($id)['question']);
        } finally {
            unlink($file);
        }
    }

    public function testDiagramEditorPreviewsDraftAndSavesItWithTheCard(): void
    {
        [$user] = $this->owner();
        $this->client->loginUser($user);
        $this->decks->save(null, 'Diagrams', '', null);
        $deck = $this->decks->options()[0]['id'];
        $url = '/cards/edit?deck='.$deck;
        $page = $this->client->request('GET', $url);
        $token = $page->filter('form input[name="_token"]')->attr('value');
        self::assertSelectorTextContains('footer', 'A CyberHalla product');

        $this->client->request('POST', '/cards/diagram-preview', ['_token' => $token, 'source' => '<script> ..|> Controller']);
        self::assertResponseIsSuccessful();
        $preview = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Dotted line, hollow arrowhead, to', $preview['html']);
        self::assertStringContainsString('&lt;script&gt;', $preview['html']);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));

        $this->client->request('GET', $url);
        $this->client->submitForm('Save card', ['question' => 'Trace the request.', 'answer' => 'Follow the controller.', 'answer_diagram' => 'Incomplete']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('textarea[name="answer_diagram"]', 'Incomplete');

        $this->client->submitForm('Save card', ['answer_diagram' => 'Request --> Controller']);
        self::assertResponseStatusCodeSame(303);
        $id = $this->db->fetchOne('SELECT id FROM card');
        self::assertSame("Follow the controller.\n\n```diagram\nRequest --> Controller\n```", $this->cards->find($id)['answer']);
        $this->client->request('GET', '/cards/edit/'.$id);
        self::assertSelectorTextContains('textarea[name="answer"]', 'Follow the controller.');
        self::assertSelectorTextContains('textarea[name="answer_diagram"]', 'Request --> Controller');
        $this->client->request('GET', '/?deck='.$deck);
        self::assertSelectorExists('details:not([open]) .diagram-figure');
    }

    public function testPrivateLoginWithTotpAndStudy(): void
    {
        [$user, $password, $otp] = $this->owner();
        $this->client->request('GET', '/');
        self::assertResponseHeaderSame('Location', '/login');
        $this->client->followRedirect();
        $this->client->submitForm('Sign in', ['_username' => $user->getUserIdentifier(), '_password' => $password]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/2fa');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="_auth_code"]');

        foreach (['/login', '/cards'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseHeaderSame('Location', '/2fa');
        }
        $this->client->followRedirect();
        $this->client->submitForm('Verify', ['_auth_code' => 'invalid']);
        self::assertResponseHeaderSame('Location', '/2fa');
        $this->client->followRedirect();
        self::assertSelectorExists('[role="alert"]');
        $form = $this->client->getCrawler()->selectButton('Verify')->form(['_auth_code' => $otp->now()]);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav');

        // Retrying the old form should return the signed-in owner to the study page.
        $this->client->submit($form);
        self::assertResponseRedirects('/', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        foreach (['/login', '/2fa'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/');
        }

        foreach (['/decks', '/cards'] as $path) {
            $this->client->request('GET', $path);
            self::assertSelectorExists('.empty a[data-slot="button"][href="/decks/edit"]');
        }
        $this->client->request('GET', '/statistics');
        self::assertSelectorTextContains('main', 'No reviews yet.');
        $this->client->request('GET', '/cards?q=0');
        self::assertSelectorTextContains('main', 'Clear filters');
        self::assertSelectorNotExists('.empty');

        $this->client->request('GET', '/decks/edit');
        $this->client->submitForm('Save deck', ['name' => 'PHP']);
        self::assertResponseRedirects('/decks', 303);
        $this->client->request('GET', '/cards');
        self::assertSelectorExists('.empty a[href="/cards/edit"]');
        $this->client->request('GET', '/cards/edit');
        $this->client->submitForm('Save card', ['question' => 'Example?', 'answer' => 'Answer']);
        self::assertResponseRedirects();
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('.question', 'Example?');
        $this->client->submit($this->client->getCrawler()->filter('button[value="3"]')->form());
        self::assertResponseRedirects('/', 303);
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM review'));
        foreach (['/', '/cards', '/decks', '/statistics', '/settings'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
        $this->client->request('POST', '/decks/edit', ['name' => 'Forgery']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $this->decks->all());
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Sign out');
        self::assertResponseHeaderSame('Location', '/login');
        $this->client->submit($form);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/cards');
        self::assertResponseRedirects('/login');
    }

    private function fixture(): string
    {
        $this->decks->save(null, 'Parent', '', null);
        $parent = $this->decks->all()[0]['id'];
        $this->decks->save(null, 'Child', '', $parent);
        $id = $this->decks->all()[1]['id'];
        foreach (['One', 'Two'] as $question) {
            $this->cards->save(null, ['question' => $question, 'answer' => 'Answer', 'deck_id' => $id, 'source' => 'Book'], 'PHP, php', 0);
        }

        return $parent;
    }

    public function testArchiveBatchesAndInterruptedWrite(): void
    {
        $this->owner();
        $this->fixture();
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO card (id, deck_id, question, answer)
            SELECT uuidv7(), deck.id, 'Question ' || i, 'Țară "exemplu"'
            FROM deck CROSS JOIN generate_series(1, 10) i
            SQL);
        $this->db->executeStatement('INSERT INTO card_scheduling (card_id) SELECT id FROM card ON CONFLICT DO NOTHING');
        $archive = self::getContainer()->get(CollectionArchive::class);
        $chunks = [];
        try {
            $archive->export(static function (string $chunk): void {
                if (str_contains($chunk, 'Question ')) {
                    throw new \RuntimeException('Interrupted transfer');
                }
            });
            self::fail('Missing write failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Interrupted transfer', $error->getMessage());
            self::assertFalse($this->db->isTransactionActive());
        }

        $archive->export(static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        });
        self::assertGreaterThan(1, count(array_filter($chunks, static fn (string $chunk) => str_contains($chunk, 'Question '))));
        $data = json_decode(implode('', $chunks), false, flags: JSON_THROW_ON_ERROR);
        self::assertCount(22, $data->card);
        self::assertCount(22, $data->card_scheduling);
        self::assertContains('Țară "exemplu"', array_column($data->card, 'answer'));
    }

    public function testCycleRejected(): void
    {
        $this->owner();
        $parent = $this->fixture();
        $this->expectException(\DomainException::class);
        $this->decks->save($parent, 'Loop', '', $this->decks->all()[1]['id']);
    }

    public function testQueueHistoryAndLosslessRestore(): void
    {
        $this->owner();
        $parent = $this->fixture();
        $clock = new MockClock('2026-01-01 09:00 UTC');
        $day = new StudyDay('Europe/Bucharest', 1);
        $scheduler = new FsrsScheduler();
        $settings = new StudySettings($this->db, $day);
        $queue = new ReviewQueue($this->db, $scheduler, $settings, $clock);
        $card = $queue->next($parent);
        self::assertCount(2, $this->cards->search('', 'new', $parent, 'php', 1));
        self::assertTrue($queue->submit($card['id'], 0, $card['submission'], Rating::Again));
        self::assertFalse($queue->submit($card['id'], 0, $card['submission'], Rating::Again));
        self::assertFalse($queue->submit($card['id'], 0, Uuid::v7()->toRfc4122(), Rating::Easy));
        self::assertNull($queue->next(null));
        $clock->sleep(60);
        $this->cards->change($card['id'], 1, 'suspend');
        self::assertNull($queue->next(null));
        $this->cards->change($card['id'], 2, 'resume');
        $next = $queue->next(null);
        self::assertSame($card['id'], $next['id']);
        self::assertTrue($queue->submit($next['id'], 3, $next['submission'], Rating::Good));
        $clock->sleep(86400);
        self::assertSame($card['id'], $queue->next(null)['id']);
        $this->cards->change($card['id'], 4, 'reset');
        self::assertNull($this->cards->find($card['id'])['due_at']);
        $scope = new CollectionScope($this->db);
        $archive = new CollectionArchive($this->db, $scheduler, $settings, $scope, new CardQuota($this->db));
        $command = new CommandTester(new ArchiveCommand($archive, $scope));
        $result = $command->run(['operation' => 'export']);
        self::assertSame(0, $result->statusCode);
        $json = $result->getOutput();
        $data = json_decode($json, false);
        self::assertCount(2, $data->review);
        self::assertCount(1, $data->tag);
        $this->db->executeStatement('TRUNCATE card, deck, tag, card_tag, card_scheduling, review, progress_reset');
        $broken = json_decode($json);
        $broken->review[0]->rating = 4;
        try {
            $archive->restore(json_encode($broken));
            self::fail('Corrupt import accepted.');
        } catch (\DomainException) {
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));
        }
        self::assertSame(0, $command->run(['operation' => 'import'], [$json])->statusCode);
        $roundtrip = json_decode($command->run(['operation' => 'export'])->getOutput());
        unset($data->exported_at, $roundtrip->exported_at);
        self::assertEquals($data, $roundtrip);
        $this->expectException(\DomainException::class);
        $archive->restore($json);
    }

    public function testDatabaseFailureRollsBackReview(): void
    {
        $this->owner();
        $this->fixture();
        $settings = new StudySettings($this->db, new StudyDay('UTC', 10));
        $queue = new ReviewQueue($this->db, new FsrsScheduler(), $settings, new MockClock());
        $card = $queue->next(null);
        $this->db->executeStatement('ALTER TABLE card_scheduling ADD CONSTRAINT simulate_failure CHECK (revision = 0)');
        try {
            $queue->submit($card['id'], 0, $card['submission'], Rating::Hard);
            self::fail('Expected database failure.');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
            self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM review'));
            self::assertSame(0, $queue->next(null)['revision']);
        }
    }

    public function testEditArchiveAndDeleteWithStaleBrowser(): void
    {
        $this->owner();
        $this->fixture();
        $card = $this->cards->search('One', 'new', null, '', 1)[0];
        $id = $card['id'];
        $this->cards->save($id, ['question' => 'Revised', 'answer' => 'Text', 'deck_id' => $card['deck_id'], 'source' => ''], 'New', 0);
        try {
            $this->cards->change($id, 0, 'suspend');
            self::fail('Stale edit accepted.');
        } catch (\DomainException) {
            self::assertCount(1, $this->cards->search('Revised', 'new', null, 'new', 1));
        }
        $this->cards->change($id, 1, 'archive');
        self::assertCount(1, $this->cards->search('', 'archived', null, '', 1));
        $this->cards->change($id, 2, 'restore');
        $this->cards->change($id, 3, 'archive');
        $this->cards->change($id, 4, 'delete');
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM card_scheduling'));
        self::assertCount(1, $this->cards->search('', '', null, '', 1));
    }
}
