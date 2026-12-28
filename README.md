# Recall

A private, single-owner spaced repetition system for the web. Type Markdown questions, organize decks, and study on any online device. Reviews use FSRS-6 with local storage in PostgreSQL. No registration, analytics, AI, CDN or third-party runtime service.

## Run locally

Install Docker with Compose v2 and OpenSSL. Clone the repository, enter its root and run the following in a private terminal.

```sh
./bin/setup-env
export COMPOSE_FILE=compose.yaml:compose.local.yaml
docker compose up -d --build --wait
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console app:owner
```

The first command creates a private .env once. Keep it safe. On later shells, set COMPOSE_FILE again. The local override publishes only [localhost:3000](http://localhost:3000). The first build needs internet access to install locked dependencies. Node is used at build time only.

Enter the owner's email and a unique password. Copy the setup key into an authenticator using time-based OTP, SHA1, six digits and a 30-second period. Save the eight recovery codes offline. These values appear only during enrollment. Sign in, create a deck, add a question and answer, then choose Review. Press Space to reveal, 1–4 to rate, A to add or E to edit. On touch screens use the labeled controls.

Use the same owner command to change the password. Add `--reset-2fa` to replace the authenticator and recovery codes as well. Shell access to the application is privileged. Keep deployment logs and terminal recordings private.

On a trusted browser over HTTPS, select **Keep me signed in for 60 days** when entering the verification code. The deadline is set at verification. A regular sign-in uses a browser session cookie and expires after seven days at most. Signing out ends the current session. Changing the password revokes sessions on other devices when they next connect.

Run `./bin/test` for the isolated Docker test suite. Stop local services with `docker compose down`. Removing volumes erases the database.

Open **Question diagram** or **Answer diagram** in the card editor. Write one connection per line in **Edit**, such as `Request --> Controller`, and switch to **Preview** to see how it will look on the card. A standalone `diagram` block at the end of either side opens in the diagram editor. Inline blocks can still be edited in Markdown. Diagrams remain Markdown in JSON exports.

## Read the project

- [Scope and acceptance](docs/PRODUCT.md) · [Roadmap](docs/ROADMAP.md)
- [Architecture](docs/ARCHITECTURE.md) · [Domain and JSON format](docs/DOMAIN.md) · [Decisions](docs/DECISIONS.md)
- [Development](docs/DEVELOPMENT.md) · [Coolify, backup and recovery](docs/DEPLOYMENT.md)

[MIT](LICENSE) © 2026 Cosmin Condur. Third-party dependencies retain their respective licenses.
