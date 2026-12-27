# Recall

Recall is an open-source spaced repetition app for the web. The current release runs on your own server for one owner. Type Markdown questions, organize decks, and study on any online device. Reviews use FSRS-6 with local storage in PostgreSQL. No registration, analytics, AI, CDN or third-party runtime service.

## Self-hosting and managed hosting

You can run Recall for free on your own infrastructure. You control the database, updates and backups. No Recall account, payment provider or email service is required.

We plan to offer managed hosting with subscriptions, automatic updates and managed backups. Both deployment modes will use this public repository and the same study engine. **Only self-hosting is available today.** The current database assumes one owner. See the [product comparison](docs/PRODUCT.md) and [hosted rollout](docs/ROADMAP.md#hosted-rollout).

## Run locally

Install Docker with Compose v2 and OpenSSL. Clone the repository, enter its root and run the following in a private terminal.

```sh
./bin/setup-env
export COMPOSE_FILE=compose.yaml:compose.local.yaml
docker compose up -d --build --wait
docker compose exec app php bin/console app:owner
```

The first command creates a private .env once and sets `TRUSTED_PROXIES=127.0.0.1` for direct local access. Add that line manually to an existing local .env. Keep the file safe. For Coolify, set the actual proxy address as described in [deployment](docs/DEPLOYMENT.md). On later shells, set COMPOSE_FILE again. The local override publishes only [localhost:3000](http://localhost:3000). The first build needs internet access to install locked dependencies. Node is used at build time only.

Use a browser with native import maps (Safari 16.4 or newer, Firefox 108 or newer, or a current Chromium browser) for JavaScript features. No external polyfill is loaded.

Enter the owner's email and a unique password. Copy the setup key into an authenticator using time-based OTP, SHA1, six digits and a 30-second period. Save the eight recovery codes offline. These values appear only during enrollment. Sign in, create a deck, add a question and answer, then choose Review. Press Space to reveal, 1–4 to rate, A to add or E to edit. On touch screens use the labeled controls.

After password and two-factor verification, this browser stays signed in for 30 days, including after a browser restart. The deadline stays fixed. Use **Settings → Sign out** on a shared device. Clearing cookies requires signing in again. Changing the password revokes access on other devices when they next connect.

Use the same owner command to change the password. Add `--reset-2fa` to replace the authenticator and recovery codes as well. Shell access to the application is privileged. Keep deployment logs and terminal recordings private.

Run `./bin/test` for the isolated Docker test suite. Stop local services with `docker compose down`. Removing volumes erases the database.

Open **Diagram** under the question or answer to insert a Markdown example with solid and dotted connectors and different arrowheads. Use **Add image** on either side to upload an illustration or photo. Both are included in JSON exports.

## Read the project

- [Scope and acceptance](docs/PRODUCT.md) · [Roadmap](docs/ROADMAP.md)
- [Architecture](docs/ARCHITECTURE.md) · [Domain and JSON format](docs/DOMAIN.md) · [Decisions](docs/DECISIONS.md)
- [Development](docs/DEVELOPMENT.md) · [Coolify, backup and recovery](docs/DEPLOYMENT.md)

## License

Copyright © 2026 Cosmin Condur. Recall is free software under the [GNU Affero General Public License, version 3 only](LICENSE) (`AGPL-3.0-only`). It comes without warranty. Dependencies retain their own licenses.

The [last MIT revision](https://github.com/cosmincondur/spaced-repetition-system/tree/2a9d1412ee8fedd88deec7416c7354e9c4bfb662) and earlier copies distributed under MIT retain their [original terms](https://github.com/cosmincondur/spaced-repetition-system/blob/2a9d1412ee8fedd88deec7416c7354e9c4bfb662/LICENSE). See [Contributing](CONTRIBUTING.md) for patches and [deployment](docs/DEPLOYMENT.md#source-availability) for the source offer.
