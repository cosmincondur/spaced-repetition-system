# Development

Start with the Docker instructions in the README. A rebuild is required after source changes because the production image contains a snapshot. All asset sources live in assets, styles and templates. Only npm and Composer at build time need package registry access.

## Tests

```sh
./bin/test
```

GitHub Actions runs the Compose configuration checks and this suite on pushes and pull requests, then starts the production image, verifies the FrankenPHP process and requests the login form with simulated HTTPS proxy headers. The suite covers login and CSRF, IP and owner throttling, failure logs, recovery codes, owner reset after key loss, permanent deletion and v2 export and v1/v2 restore through HTTP and the CLI.

The test script uses a separate Compose project and a temporary PostgreSQL 18 database. Tests generate private keys in memory and create an isolated schema per case using both migrations. The integration suite rejects databases whose names do not end in _test. Never use real credentials, production URLs or personal learning records in tests.

For native development use PHP 8.6 with pdo_pgsql, sodium, intl, mbstring, XML and zip, Composer 2, Node 24, npm and an isolated PostgreSQL 18 database. Supply APP_SECRET and TOTP_KEY as independent random 32-byte hex strings, APP_ENV=dev and DATABASE_URL through the shell. Symfony reads process environment variables directly. Compose .env interpolation is separate.

```sh
composer install
npm ci
npm run build
php bin/console doctrine:migrations:migrate -n
php bin/console app:owner
php bin/console lint:container
php bin/console lint:twig templates
php bin/console lint:yaml config
php bin/console debug:router
php bin/console asset-map:compile
composer validate --strict
composer audit --locked
npm audit
```

With a dedicated test database URL in TEST_DATABASE_URL run the suite locally.

```sh
APP_ENV=test DATABASE_URL="$TEST_DATABASE_URL" php vendor/bin/phpunit
```

For fast checks without a database run `php vendor/bin/phpunit tests/SchedulingTest.php`. The optional PHP CS Fixer configuration covers src, tests and migrations. Review diffs and rerun tests after formatting. PHP CS Fixer 3.95.33 only declares syntax support through PHP 8.5.

## Diagnostics

Use `docker compose logs --tail=80 app`, `docker compose ps` and `docker compose exec app php bin/console doctrine:migrations:status`. Keep logs private. Do not copy environment output or emergency codes into bug reports. A 403 after a deploy may indicate an expired session or stale CSRF token. Reload and authenticate again. Repeated TOTP failures require checking server and device time synchronization.

## Browser verification

Exercise the scenario in PRODUCT.md at desktop, tablet and phone widths. Include keyboard reveal and ratings, scrolling through long code, inspecting both sides of cards with diagrams and photos, light and dark themes, the study day boundary, suspend/resume and restoring an export to an empty instance. Open a card in two independent sessions and rate it twice. Only the first rating may be saved. Check that the network log contains no third-party requests. Keep test accounts synthetic.

## Interface components

The local Button adapts the Symfony UX Toolkit shadcn recipe to Recall’s
own stylesheet. The toolkit is a development dependency. Twig Component
renders the markup in both deployment modes without client-side scripts.
EmptyState links to deck creation before the first deck exists, then to card
creation when there are no active cards. A filtered search offers to clear
filters instead. WorkflowTest covers these transitions and HostedAccountsTest
checks that the sign-in link remains available when registration is closed.

These presentation changes leave scheduling, storage, exports and recovery
unchanged. To roll back, rebuild the previous revision with its own lockfile.
