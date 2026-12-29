# Recall

Recall is an open-source spaced repetition app for the web. Type Markdown questions, organize decks, and study on any online device. Reviews use FSRS-6 with local storage in PostgreSQL. Self-hosted Recall runs for one owner without registration or external runtime services.

## Self-hosting and managed hosting

You can run Recall for free on your own infrastructure. You control the database, updates and backups. No Recall account, payment provider or email service is required.

Both deployment modes use this repository and the same study engine. **Only self-hosting is publicly available today.** The hosted mode is ready for an isolated staging rehearsal with registration and billing closed by default. See the [product comparison](docs/PRODUCT.md) and [hosted rollout](docs/ROADMAP.md#hosted-rollout).

## Deploy with Coolify

Create a private PostgreSQL 18 resource in Coolify, then deploy the app using the Dockerfile or the root `compose.yaml`. Both expect the internal PostgreSQL connection string in `DATABASE_URL`. The production stack only runs the app. In hosted mode, configure [Coolify Post-deployment](docs/DEPLOYMENT.md#coolify-post-deployment) once to apply migrations and grants on each deploy. See [environment variables and the Coolify Developer view template](docs/DEPLOYMENT.md#environment-variables). Follow the [deployment and upgrade instructions](docs/DEPLOYMENT.md#postgresql-in-coolify) before switching an existing database or enabling hosted mode.

## Run locally

Install Docker with Compose v2 and OpenSSL. Clone the repository, enter its root and run the following in a private terminal.

```sh
./bin/setup-env
export COMPOSE_FILE=compose.yaml:compose.local.yaml
docker compose up -d --build --wait
docker compose exec app php bin/console app:owner
```

The first command creates a private local `.env` once. The local override adds PostgreSQL and publishes the app only on [localhost:3000](http://localhost:3000). Set `COMPOSE_FILE` again in later shells. Keep your existing secrets when upgrading. If missing, add these lines to the local `.env` after `POSTGRES_PASSWORD`:

```dotenv
DATABASE_URL=postgresql://recall:${POSTGRES_PASSWORD}@db:5432/recall
TRUSTED_PROXIES=127.0.0.1
```

The first build needs internet access to install locked dependencies. Node is used at build time only.

Use a browser with native import maps (Safari 16.4 or newer, Firefox 108 or newer, or a current Chromium browser) for JavaScript features. No external polyfill is loaded.

Enter the owner's email and a unique password. Copy the setup key into an authenticator using time-based OTP, SHA1, six digits and a 30-second period. Save the eight recovery codes offline. These values appear only during enrollment. Sign in, create a deck, add a question and answer, then choose Review. Press Space to reveal, 1–4 to rate, A to add or E to edit. On touch screens use the labeled controls.

After password and two-factor verification, this browser stays signed in for 30 days, including after a browser restart. The deadline stays fixed. Use **Settings → Sign out** on a shared device. Clearing cookies requires signing in again. Changing the password revokes access on other devices when they next connect.

Use the same owner command to change the password. Add `--reset-2fa` to replace the authenticator and recovery codes as well. Shell access to the application is privileged. Keep deployment logs and terminal recordings private.

Run `./bin/test` for the isolated Docker test suite. Stop local services with `docker compose down`. Removing volumes erases the database.

Open **Question diagram** or **Answer diagram** in the card editor. Write one connection per line in **Edit**, such as `Request --> Controller`, and switch to **Preview** to see how it will look on the card. A standalone `diagram` block at the end of either side opens in the diagram editor. Inline blocks can still be edited in Markdown. Use **Add image** on either side to upload an illustration or photo. Diagrams remain Markdown in JSON exports, which also include the images.

## Read the project

- [Scope and acceptance](docs/PRODUCT.md) · [Roadmap](docs/ROADMAP.md)
- [Architecture](docs/ARCHITECTURE.md) · [Domain and JSON format](docs/DOMAIN.md) · [Decisions](docs/DECISIONS.md)
- [Development](docs/DEVELOPMENT.md) · [Coolify, backup and recovery](docs/DEPLOYMENT.md)

See [Contributing](CONTRIBUTING.md) to submit changes.

## License

[MIT](LICENSE) © 2026 Cosmin Condur. Third-party dependencies retain their respective licenses.
