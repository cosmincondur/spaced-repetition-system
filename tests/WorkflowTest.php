<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use App\Library\Cards;
use App\Library\Decks;
use App\Portability\CollectionArchive;
use App\Review\ReviewQueue;
use App\Review\StudyDay;
use App\Scheduling\FsrsScheduler;
use App\Scheduling\Rating;
use App\Security\TotpVault;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

final class WorkflowTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private Connection $db;
    private KernelBrowser $client;
    private string $schema;
    private Decks $decks;
    private Cards $cards;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertStringEndsWith('_test', $this->db->fetchOne('SELECT current_database()'), 'Use a separate, migrated *_test database.');
        $this->schema = 'fixture_'.bin2hex(random_bytes(8));
        $this->db->executeStatement("CREATE SCHEMA $this->schema");
        $this->db->executeStatement("SET search_path TO $this->schema");
        foreach (glob(dirname(__DIR__).'/migrations/Version*.php') as $file) {
            require_once $file;
            $class = 'DoctrineMigrations\\'.basename($file, '.php');
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) {
                $this->db->executeStatement($query->getStatement());
            }
        }
        $this->decks = new Decks($this->db);
        $this->cards = new Cards($this->db, $this->decks);
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->db->executeStatement("DROP SCHEMA $this->schema CASCADE");
        }
        parent::tearDown();
    }

    public function testPrivateLoginWithTotpAndStudy(): void
    {
        $otp = TOTP::create();
        $password = bin2hex(random_bytes(16));
        $user = new User(Uuid::v7()->toRfc4122(), 'owner@example.invalid');
        $user->changePassword(password_hash($password, PASSWORD_DEFAULT));
        $user->enroll(self::getContainer()->get(TotpVault::class)->encrypt($otp->getSecret()), []);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $em->clear();
        $this->client->request('GET', '/');
        self::assertResponseHeaderSame('Location', '/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('footer', 'Made by CyberHalla');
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

        $this->client->request('GET', '/decks/edit');
        $this->client->submitForm('Save deck', ['name' => 'PHP']);
        self::assertResponseRedirects('/decks', 303);
        $page = $this->client->request('GET', '/cards/edit');
        $token = $page->filter('form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/cards/diagram-preview', ['_token' => $token, 'source' => 'Request ..|> Controller']);
        self::assertResponseIsSuccessful();
        $preview = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Dotted line, hollow arrowhead, to', $preview['html']);
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM card'));

        $this->client->request('GET', '/cards/edit');
        $this->client->submitForm('Save card', ['question' => 'Example?', 'answer' => 'Answer', 'answer_diagram' => 'Incomplete']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('textarea[name="answer_diagram"]', 'Incomplete');
        $this->client->submitForm('Save card', ['answer_diagram' => 'Request ..|> Controller']);
        self::assertResponseRedirects();
        $id = $this->db->fetchOne('SELECT id FROM card');
        $this->client->request('GET', '/cards/edit/'.$id);
        self::assertSelectorTextContains('textarea[name="answer_diagram"]', 'Request ..|> Controller');
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('.question', 'Example?');
        self::assertSelectorExists('details:not([open]) .diagram-figure');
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

    public function testRememberedBrowserRequiresVerifiedOptInAndHasAFixedDeadline(): void
    {
        $clock = self::mockTime();
        [$user, $password] = $this->createSessionOwner();
        $this->startSessionLogin($user, $password);
        $jar = $this->client->getCookieJar();
        $pending = $jar->all()[0];
        self::assertNull($pending->getExpiresTime());
        $this->client->submitForm('Verify', ['_auth_code' => 'invalid', 'remember_browser' => '1']);
        self::assertNull($jar->all()[0]->getExpiresTime());
        $this->client->followRedirect();
        $this->client->submitForm('Verify', ['_auth_code' => 'first-code', 'remember_browser' => '1']);
        self::assertResponseRedirects('/');

        $saved = $jar->all()[0];
        self::assertNotSame($pending->getValue(), $saved->getValue());
        self::assertTrue($saved->isSecure());
        self::assertTrue($saved->isHttpOnly());
        self::assertSame($clock->now()->getTimestamp() + 60 * 86400, (int) $saved->getExpiresTime());
        $this->client->restart();
        $jar->set($saved);
        $clock->sleep(60 * 86400 - 1);
        $this->client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
        $clock->sleep(1);
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');
    }

    public function testSignOutAndPasswordChangeRevokeRememberedSessions(): void
    {
        [$user, $password] = $this->createSessionOwner();
        $this->startSessionLogin($user, $password);
        $this->client->submitForm('Verify', ['_auth_code' => 'first-code', 'remember_browser' => '1']);
        self::assertResponseRedirects('/');
        $jar = $this->client->getCookieJar();
        $saved = $jar->all()[0];
        $this->client->request('GET', '/settings');
        $this->client->submitForm('Sign out');
        $jar->set($saved);
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');

        $this->startSessionLogin($user, $password);
        $this->client->submitForm('Verify', ['_auth_code' => 'second-code', 'remember_browser' => '1']);
        self::assertResponseRedirects('/');
        $this->db->update('app_user', ['password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)], ['id' => $user->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->client->request('GET', '/settings');
        self::assertResponseRedirects('/login');
    }

    public function testSecureSignInWithoutOptInUsesABrowserSessionCookie(): void
    {
        [$user, $password] = $this->createSessionOwner();
        $this->startSessionLogin($user, $password);
        $this->client->submitForm('Verify', ['_auth_code' => 'first-code']);
        self::assertResponseRedirects('/');
        self::assertNull($this->client->getCookieJar()->all()[0]->getExpiresTime());
    }

    private function createSessionOwner(): array
    {
        $password = bin2hex(random_bytes(16));
        $user = new User(Uuid::v7()->toRfc4122(), 'owner@example.invalid');
        $user->changePassword(password_hash($password, PASSWORD_DEFAULT));
        $user->enroll(self::getContainer()->get(TotpVault::class)->encrypt(TOTP::create()->getSecret()), ['first-code', 'second-code']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $em->clear();

        return [$user, $password];
    }

    private function startSessionLogin(User $user, string $password): void
    {
        $this->client->setServerParameter('HTTPS', 'on');
        $this->client->request('GET', 'https://localhost/login');
        $this->client->submitForm('Sign in', ['_username' => $user->getUserIdentifier(), '_password' => $password]);
        self::assertResponseRedirects('/2fa');
        $this->client->followRedirect();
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

    public function testCycleRejected(): void
    {
        $parent = $this->fixture();
        $this->expectException(\DomainException::class);
        $this->decks->save($parent, 'Loop', '', $this->decks->all()[1]['id']);
    }

    public function testQueueHistoryAndLosslessRestore(): void
    {
        $parent = $this->fixture();
        $clock = new MockClock('2026-01-01 09:00 UTC');
        $day = new StudyDay('Europe/Bucharest', 1);
        $scheduler = new FsrsScheduler();
        $queue = new ReviewQueue($this->db, $scheduler, $day, $clock);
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
        $archive = new CollectionArchive($this->db, $scheduler, $day);
        $json = $archive->export();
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
        $archive->restore($json);
        $roundtrip = json_decode($archive->export());
        unset($data->exported_at, $roundtrip->exported_at);
        self::assertEquals($data, $roundtrip);
        $this->expectException(\DomainException::class);
        $archive->restore($json);
    }

    public function testDatabaseFailureRollsBackReview(): void
    {
        $this->fixture();
        $queue = new ReviewQueue($this->db, new FsrsScheduler(), new StudyDay('UTC', 10), new MockClock());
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
