<?php

declare(strict_types=1);

namespace App\Tests;

use App\Hosted\Accounts\AccountMail;
use App\Hosted\Accounts\HostedAccounts;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class HostedAccountsTest extends WebTestCase
{
    private Connection $db;
    private KernelBrowser $client;
    private string $schema;
    private string $role;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: [
            'HTTP_HOST' => 'hosted.example.invalid',
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.11',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_ORIGIN' => 'https://hosted.example.invalid',
        ]);
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertStringEndsWith('_test', $this->db->fetchOne('SELECT current_database()'));
        $this->schema = 'account_fixture_'.bin2hex(random_bytes(6));
        $this->db->executeStatement("CREATE SCHEMA $this->schema");
        $this->db->executeStatement("SET search_path TO $this->schema");
        foreach (glob(dirname(__DIR__).'/migrations/Version*.php') as $file) {
            require_once $file;
            $class = 'DoctrineMigrations\\'.basename($file, '.php');
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            $this->db->transactional(function () use ($migration): void {
                foreach ($migration->getSql() as $query) {
                    $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                }
            });
        }
        $this->role = $this->schema.'_runtime';
        $this->db->executeStatement("CREATE ROLE $this->role NOLOGIN");
        $this->db->executeStatement("GRANT USAGE ON SCHEMA $this->schema TO $this->role");
        $this->db->executeStatement("GRANT SELECT ON app_user, billing_account TO $this->role");
        $this->db->executeStatement("GRANT INSERT (id,email,password,encrypted_seed,backup_codes,is_owner,email_verified_at) ON app_user TO $this->role");
        $this->db->executeStatement("GRANT UPDATE (password, session_version, last_login_at) ON app_user TO $this->role");
        $this->db->executeStatement("GRANT SELECT, INSERT, UPDATE, DELETE ON deck, card, tag, card_tag, card_scheduling, review, progress_reset, hosted_account_token, hosted_account_mail TO $this->role");
        $this->db->executeStatement("SET ROLE $this->role");
    }

    protected function tearDown(): void
    {
        if (isset($this->role)) {
            $this->db->executeStatement('RESET ROLE');
            $this->db->executeStatement("DROP OWNED BY $this->role");
            $this->db->executeStatement("DROP ROLE $this->role");
        }
        if (isset($this->schema)) {
            $this->db->executeStatement("DROP SCHEMA $this->schema CASCADE");
        }
        parent::tearDown();
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://hosted.example.invalid')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'closed')]
    public function testHostedLandingDoesNotOpenRegistrationOrStudy(): void
    {
        foreach (['/' => 'en', '/pricing' => 'en', '/ro_RO' => 'ro', '/ro_RO/pricing' => 'ro'] as $path => $lang) {
            $this->client->request('GET', $path.'?utm_source=test');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('html[lang="'.$lang.'"]');
            self::assertSelectorExists('link[rel="canonical"][href="https://hosted.example.invalid'.$path.'"]');
            self::assertSelectorExists('nav a[data-slot="button"][href="/login"]');
            self::assertSelectorNotExists('a[href="/register"]');
            self::assertSelectorNotExists('form');
            self::assertFalse($this->client->getRequest()->getSession()->isStarted());
            self::assertSelectorTextContains('#free', '$0');
            self::assertSelectorTextContains('#plus', '$2');
            self::assertSelectorTextContains('#pro', '$5');
        }
        $this->client->request('GET', '/register');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/study');
        self::assertResponseRedirects('/login');
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://hosted.example.invalid')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'invite')]
    #[WithEnvironmentVariable('RECALL_RECOVERY_ENABLED', '1')]
    #[WithEnvironmentVariable('RECALL_MAILER_DSN', 'smtp://localhost')]
    #[WithEnvironmentVariable('RECALL_MAIL_FROM', 'noreply@example.invalid')]
    public function testInvitationVerificationLoginAndReset(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/register"]');
        $service = self::getContainer()->get(HostedAccounts::class);
        $mail = self::getContainer()->get(AccountMail::class);
        $mailer = new class implements MailerInterface {
            public ?Email $message = null;
            public bool $fail = true;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new TransportException('Synthetic outage');
                }
                $this->message = $message;
            }
        };
        $address = 'learner@example.invalid';
        $service->invite($address);
        self::assertTrue($mail->deliverNext($mailer));
        self::assertSame(1, $this->db->fetchOne('SELECT attempts FROM hosted_account_mail'));
        self::assertFalse($mail->deliverNext($mailer));
        $this->db->executeStatement('UPDATE hosted_account_mail SET retry_at=CURRENT_TIMESTAMP');
        self::assertTrue($mail->deliverNext($mailer));
        $invite = $this->link($mailer->message);

        $this->client->request('GET', $invite);
        $this->client->submitForm('Send email', ['email' => 'other@example.invalid']);
        self::assertSelectorTextContains('h1', 'Check your email');
        self::assertFalse($mail->deliverNext($mailer));
        $this->client->request('GET', $invite);
        $this->client->submitForm('Send email', ['email' => $address]);
        self::assertSelectorTextContains('h1', 'Check your email');
        self::assertTrue($mail->deliverNext($mailer));
        $verify = $this->link($mailer->message);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM app_user'));
        $this->client->request('GET', $verify);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM app_user'));
        $password = 'synthetic account password';
        $this->client->submitForm('Create account', ['password' => $password, 'confirm_password' => $password]);
        self::assertResponseRedirects('/login', 303);
        self::assertTrue($this->db->fetchOne('SELECT email_verified_at IS NOT NULL AND NOT is_owner FROM app_user'));
        $this->client->request('GET', $verify);
        $this->client->submitForm('Create account', ['password' => $password, 'confirm_password' => $password]);
        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => $address, '_password' => $password]);
        self::assertResponseRedirects('/study', 303);
        $login = $this->db->fetchOne('SELECT last_login_at FROM app_user');
        self::assertNotNull($login);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/study');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.brand[href="/study"]');
        self::assertSelectorExists('nav a[aria-current="page"][href="/study"]');
        $this->client->request('GET', '/login');
        self::assertResponseRedirects('/study');
        self::assertSame($login, $this->db->fetchOne('SELECT last_login_at FROM app_user'));

        $this->client->request('GET', '/forgot-password');
        $this->client->submitForm('Send email', ['email' => $address]);
        self::assertSelectorTextContains('h1', 'Check your email');
        self::assertTrue($mail->deliverNext($mailer));
        $reset = $this->link($mailer->message);
        $this->client->request('GET', $reset);
        $this->client->submitForm('Save new password', [
            'password' => 'replacement account password', 'confirm_password' => 'replacement account password',
        ]);
        self::assertResponseRedirects('/login', 303);
        self::assertSame(1, $this->db->fetchOne('SELECT session_version FROM app_user'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->client->request('GET', '/study');
        self::assertResponseRedirects('/login');
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'self-hosted')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'public')]
    #[WithEnvironmentVariable('RECALL_RECOVERY_ENABLED', '1')]
    public function testAccountEndpointsAreInertInSelfHostedMode(): void
    {
        foreach (['/pricing/request', '/ro_RO', '/pricing', '/ro_RO/pricing', '/register', '/forgot-password', '/verify-email/'.str_repeat('a', 64), '/reset-password/'.str_repeat('a', 64)] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', $path);
            self::assertResponseStatusCodeSame(404);
        }
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://hosted.example.invalid')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'public')]
    #[WithEnvironmentVariable('RECALL_RECOVERY_ENABLED', '0')]
    #[WithEnvironmentVariable('RECALL_RETENTION_ENABLED', '1')]
    #[WithEnvironmentVariable('RECALL_RETENTION_STARTED_AT', '2026-01-01')]
    #[WithEnvironmentVariable('RECALL_MAILER_DSN', 'smtp://localhost')]
    #[WithEnvironmentVariable('RECALL_MAIL_FROM', 'noreply@example.invalid')]
    public function testPublicRegistrationQueuesOnlyAHashedVerificationToken(): void
    {
        $this->client->request('GET', '/ro_RO');
        self::assertSelectorTextContains('h1', 'Ține minte ce înveți.');
        self::assertSelectorExists('details summary');
        self::assertSelectorExists('a[href="/register"]');
        $this->client->clickLink('Creează un cont gratuit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="invite"]');
        self::assertSelectorTextContains('#retention-policy', 'Fiecare autentificare');
        $this->client->submitForm('Trimite e-mailul', ['email' => 'Learner@Example.Invalid']);
        self::assertSelectorTextContains('h1', 'Verifică e-mailul');
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM app_user'));
        $token = $this->db->fetchAssociative('SELECT purpose, email, token_hash FROM hosted_account_token');
        self::assertSame('verify-public', $token['purpose']);
        self::assertSame('learner@example.invalid', $token['email']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token['token_hash']);
        self::assertFalse(self::getContainer()->get(HostedAccounts::class)->verify($token['token_hash'], 'synthetic account password'));
        $this->client->request('GET', '/forgot-password');
        self::assertResponseStatusCodeSame(404);
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://hosted.example.invalid')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'closed')]
    public function testCountryHintAndExplicitEnglishPreference(): void
    {
        $this->client->setServerParameter('HTTP_CF_IPCOUNTRY', 'RO');
        $this->client->request('GET', '/?utm_source=launch');
        self::assertResponseRedirects('/ro_RO?utm_source=launch');
        $this->client->followRedirect();
        self::assertSelectorExists('html[lang="ro"]');
        $this->client->request('GET', '/pricing');
        self::assertResponseRedirects('/ro_RO/pricing');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Planuri și prețuri');
        $this->client->clickLink('English');
        self::assertResponseRedirects('/pricing');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Plans and pricing');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="en"]');
        $this->client->clickLink('Română');
        self::assertSelectorExists('html[lang="ro"]');
        $this->client->request('GET', '/login');
        self::assertSelectorTextContains('h1', 'Bine ai revenit');
    }

    #[WithEnvironmentVariable('RECALL_DEPLOYMENT_MODE', 'hosted')]
    #[WithEnvironmentVariable('REQUIRE_HTTPS_PROXY', '1')]
    #[WithEnvironmentVariable('RECALL_PUBLIC_ORIGIN', 'https://hosted.example.invalid')]
    #[WithEnvironmentVariable('RECALL_REGISTRATION_MODE', 'public')]
    #[WithEnvironmentVariable('RECALL_MAILER_DSN', 'smtp://localhost')]
    #[WithEnvironmentVariable('RECALL_MAIL_FROM', 'noreply@example.invalid')]
    #[WithEnvironmentVariable('RECALL_UPGRADE_EMAIL', 'plans@example.invalid')]
    #[WithEnvironmentVariable('RECALL_BILLING_ENABLED', '0')]
    public function testVerifiedUpgradeUsesTheAccountEmailAndNeverChangesThePlan(): void
    {
        $mailer = new class implements MailerInterface {
            public array $messages = [];
            public bool $fail = false;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if ($this->fail) {
                    throw new TransportException('Synthetic outage');
                }
                $this->messages[] = $message;
            }
        };
        self::getContainer()->set('app.upgrade_mailer', $mailer);
        $address = 'learner@example.invalid';
        $password = 'synthetic account password';
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO app_user (id, email, password, encrypted_seed, backup_codes, is_owner, email_verified_at)
            VALUES (gen_random_uuid(), ?, ?, '', '[]', false, CURRENT_TIMESTAMP)
            SQL, [$address, password_hash($password, PASSWORD_DEFAULT)]);
        $this->client->request('POST', '/pricing/request', ['plan' => 'pro']);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/pricing');
        self::assertSelectorTextContains('#free', 'Create a free account');
        $this->client->clickLink('Sign in to request Plus');
        $this->client->submitForm('Sign in', ['_username' => $address, '_password' => $password]);
        self::assertResponseRedirects('/pricing#plus', 303);
        $this->client->request('POST', '/pricing/request', ['plan' => 'plus', '_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $page = $this->client->request('GET', '/pricing');
        self::assertSelectorTextContains('#free', 'Your plan');
        self::assertSelectorNotExists('form[action="/billing/checkout"]');
        $token = $page->filter('#plus input[name="_token"]')->attr('value');
        $this->client->request('POST', '/pricing/request', ['plan' => 'free', '_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $mailer->messages);
        $this->client->request('POST', '/pricing/request', ['plan' => 'plus', '_token' => $token, 'email' => 'fake@example.invalid']);
        self::assertResponseRedirects('/pricing', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Request sent');
        self::assertCount(1, $mailer->messages);
        $message = $mailer->messages[0];
        self::assertSame('plans@example.invalid', $message->getTo()[0]->getAddress());
        self::assertSame($address, $message->getReplyTo()[0]->getAddress());
        self::assertStringContainsString('Plus (2 USD/month)', $message->getTextBody());
        $this->client->request('GET', '/ro_RO/pricing');
        $this->client->submitForm('Solicită Pro');
        self::assertResponseRedirects('/ro_RO/pricing', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Am trimis cererea');
        self::assertStringContainsString('Pro (5 USD/month)', $mailer->messages[1]->getTextBody());
        $mailer->fail = true;
        $this->client->submitForm('Solicită Pro');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Nu am putut');
        $this->client->submitForm('Solicită Pro');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'peste o oră');
        self::assertCount(2, $mailer->messages);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM billing_account'));
    }

    private function link(?Email $message): string
    {
        self::assertNotNull($message);
        self::assertSame(1, preg_match('~^https://hosted\.example\.invalid\K/\S+$~m', $message->getTextBody(), $matches));

        return $matches[0];
    }
}
