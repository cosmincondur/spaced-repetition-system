# Coolify operations

Keep each installation's database, sessions, secrets and backups separate. The first-deployment steps below cover the single-owner installation. Use [hosted staging](#hosted-staging) to prepare a separate hosted instance.

Publish configuration examples with placeholders. Keep live environment files, deployment credentials, database snapshots and user content private.

Set `RECALL_DEPLOYMENT_MODE` in the deployment's runtime environment. Omit it or set it to `self-hosted` for the single-owner workflow. The application rejects empty and unknown values. Use `hosted` with a separate database and a restricted runtime role. Public accounts and billing remain closed at this stage.

## First deployment

1. Use a private VPS with a firewall and synchronized clock. Decide whether to restrict ingress to a VPN. Expose only the TLS reverse proxy to browsers. Restrict SSH and Coolify administrator access.
2. Connect the Git source using a read-only deploy key or a scoped Git integration. For Gitea, use its clone URL and a deploy key. Select the main branch or a reviewed release revision. Verify the branch in Coolify after a GitHub default branch change. Create a Docker Compose resource with compose.yaml in the repository root. Do not apply the local ports override.
3. Generate three distinct values with `openssl rand -hex 32`. Put APP_SECRET, TOTP_KEY and POSTGRES_PASSWORD in Coolify's private runtime configuration. Record the values in a separate protected recovery store. Never paste secrets into the Dockerfile, image build arguments or Git. POSTGRES_PASSWORD is interpolated into a URL, so keep it hexadecimal.
4. Compose requires a nonempty TRUSTED_PROXIES before startup. Use the actual proxy IP or its narrow, controlled CIDR. The loopback value generated for local development is inappropriate for a separate Coolify proxy. The edge must strip spoofed forwarding headers and set X-Forwarded-Proto and X-Forwarded-For. Keep the original Host. Set STUDY_TIMEZONE (default Europe/Bucharest) and NEW_CARD_LIMIT (default 10) if needed. Zero suppresses new cards.
5. Assign an HTTPS hostname to app port 8080. Keep db internal. Retain the pgdata volume at /var/lib/postgresql across upgrades. Confirm backups before any volume or major version change. The supplied isolated database uses the PostgreSQL image's bootstrap role. On shared infrastructure provision a dedicated non-superuser database owner and replace DATABASE_URL accordingly.
6. Build and deploy. The production image runs pending Doctrine migrations before starting FrankenPHP. Review the startup log if the app fails to become healthy. After deployment, run `php bin/console doctrine:migrations:up-to-date --no-interaction` in the app container to confirm schema status.
7. Run `php bin/console app:owner` once in a **private interactive shell**, never a logged deploy hook. Store enrollment material privately and test a sign-in. Password changes also use app:owner. `php bin/console app:owner --reset-2fa` rotates the password, seed and recovery codes.
8. Verify HTTPS redirects, Secure and HttpOnly session cookies, anonymous redirects to login, second-factor enforcement, logout and the full synthetic acceptance scenario. Confirm a second device sees the next card. Complete a backup and restoration drill before storing personal data.

## Identify the Coolify proxy

Before deploying an update, open the running **app** container terminal in Coolify and resolve the proxy on its Docker network.

```sh
php -r 'print_r(gethostbynamel("coolify-proxy"));'
```

For a single matching proxy, set `TRUSTED_PROXIES` to its internal IP in the Coolify resource's runtime environment. Save it before pushing if automatic deployment is enabled. Keep the actual value out of Git. If the result is empty or ambiguous, compare network names and addresses from the VPS terminal. Replace APP_CONTAINER with the running app container name.

```sh
docker inspect --format '{{.Name}} {{range $name, $network := .NetworkSettings.Networks}}{{$name}}={{$network.IPAddress}} {{end}}' coolify-proxy APP_CONTAINER
```

Choose the proxy address on the shared network. Avoid trusting all private networks, REMOTE_ADDR or a whole shared Docker subnet. Repeat this check if the proxy container or network is recreated. The proxy address may change.

Compose selects the production stage of the Dockerfile. Keep the image's default startup command in Coolify. FrankenPHP serves HTTP on internal port 8080 using /etc/frankenphp/Caddyfile. Coolify terminates public HTTPS. Verify with `docker compose top app` on a Compose host or look for `FrankenPHP started` in the app logs.

Production Compose sets `REQUIRE_HTTPS_PROXY=1`. Symfony returns HTTP 503 before starting a session if the peer is untrusted, HTTPS is missing or the client IP resolves to the proxy itself. The app log includes the immediate peer so you can compare it against the Docker inspection. Verify ownership before trusting an IP. The internal /health check remains accessible over HTTP. The local Compose override disables this requirement for development on localhost.

## Sign-in checks after deployment

In a fresh private window, open the HTTPS site and sign in once. In the browser's Network panel, expect `POST /login` to return 303 with `Location: /2fa`, then `POST /2fa/check` to return 303 with `Location: /`. Both destinations should load with 200 without a manual refresh. Keep request bodies, cookies and verification codes private.

If the page stalls or the console reports a blocked form redirect, check the deployed revision and the proxy settings in step 4. A proxy that Symfony does not recognize can make the app see HTTP behind public HTTPS. Verify that the session cookie has the Secure flag and that the proxy supplies the real client IP for throttling. Keep the same-origin form policy enabled. If a submission was interrupted, reopen `/` in the same window before entering another code. Each recovery code works only once.

A first anonymous GET /login without a cookie should leave the browser without a session cookie. Check cookie flags after submitting the form. Preserve Sec-Fetch-Site, Origin and Referer through the proxy for login CSRF validation. Authentication failures go to stderr through the Monolog authentication channel. Check the stage, client IP and exception class or IP limit marker in container logs. Never log passwords, submitted identifiers, codes, request bodies or cookies. Restrict log access and retention because IP addresses are personal data.

## Persistent sign-in

Keep the Compose sessions volume mounted at /app/var/sessions/prod across deployments. It must be writable by www-data. The first release using this volume requires a fresh sign-in. After verification, check that the new session cookie expires in 30 days. Reopening the browser or recreating the app with the same volume should preserve the original deadline. Sign out to revoke that browser. Rotate the owner password with `php bin/console app:owner` to revoke existing logins on their next requests.

Protect the volume like a credential. Exclude it from backups and use an empty sessions volume for disaster recovery. Losing it requires fresh authentication and leaves the collection intact.

## Backup policy

Target a maximum 24 hours of data loss and a two-hour restore. Validate these objectives on the actual VPS. Schedule a daily custom PostgreSQL dump. Encrypt before off-host transfer and keep the decryption key separately. Keep 14 daily, 8 weekly and 12 monthly copies on infrastructure under your control. Monitor job failures and backup age. A Docker volume on the same host is not a backup.

For Compose on a host with Bash and GnuPG, import and verify the backup recipient's public key. Set BACKUP_RECIPIENT to the trusted fingerprint and BACKUP_DIRECTORY to a private absolute path outside the checkout. Run `./bin/backup` from the directory with the correct Compose project name and environment. It uses pg_dump in db and publishes a complete encrypted file only after the pipeline succeeds. Schedule transfer, retention and monitoring separately. Coolify deployments with generated project names must use the matching service context or an equivalent managed PostgreSQL backup job.

## Restore drill

On an isolated replacement stack start db with a fresh volume, the original credentials and the same PostgreSQL major. Leave app stopped. Never restore over a live database. For the shipped Compose names, run this from a private Bash shell with access to the decryption key.

```sh
set -o pipefail
docker compose up -d --wait db
gpg --decrypt "$ENCRYPTED_DUMP" | docker compose exec -T db pg_restore \
  --exit-on-error --single-transaction --no-owner --no-acl -U recall -d recall
docker compose up -d --wait app
docker compose exec app php bin/console doctrine:migrations:status
```

Start with the backed-up application revision and original TOTP_KEY. Restore APP_SECRET and the study settings too. Verify login, deck/card totals, recent reviews, next due times and exported IDs before switching traffic. Keep the old stack offline until recovery is confirmed. Repeat quarterly.

### Lost TOTP key

First check the configured key against the protected backup. If it is irretrievably lost, keep public access closed, back up the database, generate a fresh TOTP_KEY with `openssl rand -hex 32` and recreate the app container with that key. In a private interactive terminal run `php bin/console app:owner --reset-2fa`. Choose a new password, enroll the replacement authenticator, save the new recovery codes and key separately, and test a fresh sign-in before reopening access. The command keeps the owner ID, email and collection. Old authenticator and recovery codes stop working. Never delete the app_user row.

## Portable collection

Settings streams version 2 downloads, including card images, and accepts version 1 and 2 uploads up to 8 MiB. Base64 image data increases archive size. Use the CLI for larger archives. Export memory depends on batch and record sizes. Import still decodes the full file in memory and replays history. Adjust the example import memory limit for the file and available RAM. Use a PostgreSQL dump for full disaster recovery. The JSON file is unencrypted. Use a private directory outside the repository. Import into an empty collection with matching settings.

```sh
umask 077
docker compose exec -T app php bin/console app:archive export > "$PRIVATE_EXPORT"
docker compose exec -T app php -d memory_limit=1G bin/console app:archive import < "$PRIVATE_EXPORT"
```

## Updates

Review dependency and image security updates, run tests and build a tagged image. Take a verified backup. Pause writes for the upgrade. The app startup applies pending migrations. Verify sign-in, a rating and an export before resuming normal use. Roll back to the previous image only if its schema is compatible. Otherwise restore the pre-update dump into a fresh volume. PostgreSQL major upgrades need an explicit migration. Never change the major and reuse the volume blindly.

The collection ownership migration assigns existing decks, cards, images, schedules and review history to the existing owner without rotating credentials. The upgrade copies the server's study time zone and daily new-card limit to the owner. Change these preferences in Settings after the upgrade. The environment still supplies defaults for accounts without saved preferences. If you imported data before creating an owner, provision the owner with `app:owner` on the previous release before retrying the upgrade. Back up the database before migrating. Use the pre-upgrade backup with the previous image if you need to roll back.

## Hosted staging

Create a separate empty database before enabling hosted mode. Apply the migrations in a maintenance job with the database owner's credentials and the default deployment mode. Set `RECALL_DATABASE_URL` to the restricted runtime credentials in the hosted Compose resource. In hosted mode the startup command verifies the schema and runtime role before serving requests. Hosted requests require an HTTPS reverse proxy and an exact `RECALL_PUBLIC_ORIGIN`, for example `https://recall.example.invalid`. Use separate hostnames, secrets, session volumes and backup sets. Do not copy the personal PostgreSQL volume or run `app:owner` on the hosted database.

If you deploy the Dockerfile directly with a separate PostgreSQL resource, set `DATABASE_URL` and `REQUIRE_HTTPS_PROXY=1` on the app resource. In Coolify, make deployment settings and secrets available at runtime only. Asset compilation runs without the hosted database checks. The application runs those checks at startup using the restricted runtime credentials.

Grant the hosted runtime role schema usage and the table permissions below after migrations. The example uses the database's `public` schema and an already provisioned `recall_runtime` login dedicated to this database.

```sql
GRANT USAGE ON SCHEMA public TO recall_runtime;
GRANT SELECT ON app_user TO recall_runtime;
GRANT INSERT (id, email, password, encrypted_seed, backup_codes, is_owner, email_verified_at) ON app_user TO recall_runtime;
GRANT UPDATE (password, backup_codes, study_timezone, new_card_limit, session_version, last_login_at, disabled_at)
    ON app_user TO recall_runtime;
GRANT SELECT, INSERT, UPDATE, DELETE ON deck, card, tag, card_tag, card_scheduling, review, progress_reset TO recall_runtime;
GRANT SELECT, INSERT, UPDATE, DELETE ON hosted_account_token, hosted_account_mail TO recall_runtime;
GRANT SELECT, INSERT, UPDATE, DELETE ON billing_account, billing_event TO recall_runtime;
GRANT INSERT ON hosted_retirement TO recall_runtime;
```

Verify that the runtime login cannot connect to the personal database. PostgreSQL databases often grant `CONNECT` to `PUBLIC` by default. Review database-specific connect grants in the deployment. Reapply the runtime grants when later releases introduce new tables.

The default configuration closes registration, password recovery, billing and account retirement. Keep these features closed during the isolated startup and backup rehearsal.

| Runtime setting | Purpose |
| --- | --- |
| `RECALL_REGISTRATION_MODE` | `closed` by default. Use `invite` for beta or `public` after approval. |
| `RECALL_RECOVERY_ENABLED` | Set to `1` after testing delivery and session revocation. |
| `RECALL_MAILER_DSN`, `RECALL_MAIL_FROM` | Private SMTP credentials and a verified sender for operational email. |
| `RECALL_BILLING_ENABLED`, `RECALL_BILLING_LIVE` | Both default to `0`. Use Stripe test mode before enabling live charges. |
| `RECALL_STRIPE_SECRET_KEY`, `RECALL_STRIPE_WEBHOOK_SECRET` | Credentials for the matching Stripe environment. |
| `RECALL_STRIPE_PRICE_PLUS`, `RECALL_STRIPE_PRICE_PRO` | Distinct recurring price IDs for the agreed prices in that environment. |
| `RECALL_RETENTION_ENABLED` | Enables the hosted account closure form and permits the processing job to apply changes. Start with reports. |
| `RECALL_RETENTION_STARTED_AT` | The date when the policy starts, in UTC `YYYY-MM-DD` format. Keep it fixed after activation. Accounts without a recorded sign-in get at least six months from this date. |

Use `php bin/console app:hosted:invite EMAIL` for invitations. Run `php bin/console app:hosted-mail:deliver` every minute through a supervised job. Set the reverse proxy to suppress request targets containing invitation, verification or reset tokens in access logs.

Configure Stripe Checkout and Customer Portal for the staged prices, scheduled downgrades and end-of-term cancellation. Point Stripe snapshot events at `/billing/webhook`. Subscribe to Checkout completion and asynchronous payment success, subscription creation, updates and deletion, and invoice payments and payment failures. Run `php bin/console app:billing:work` frequently and run it with `--reconcile` independently. Alert on delayed and exhausted retries.

Run `php bin/console app:hosted-retention` in report mode first. Use a separate worker login with the runtime grants plus the privileges below. Grant this worker login only to the scheduled job. Once account closure, notices, the paid-period policy and restore procedures have been verified, run the command daily with `--apply`. The job keeps collections inaccessible while an open subscription or Checkout needs reconciliation. Save the minimal removal registry separately for the lifetime of retained database backups. After importing the latest registry into a restored database, run `app:hosted-retention --reapply-removals` to report matches, then add `--apply` to remove those accounts before reopening access. Reconcile subscription state after restoration.

```sql
GRANT DELETE ON app_user TO recall_retention_worker;
GRANT SELECT, UPDATE ON hosted_retirement TO recall_retention_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON hosted_retention_notice TO recall_retention_worker;
GRANT SELECT, INSERT ON hosted_account_removal TO recall_retention_worker;
```

See the [rollout and recovery runbook](HOSTED-ROLLOUT.md) before opening access or applying production data changes.
