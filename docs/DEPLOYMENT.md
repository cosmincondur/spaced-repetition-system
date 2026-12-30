# Coolify operations

Keep each installation's database, sessions, secrets and backups separate. The first-deployment steps below cover the single-owner installation. Use [hosted staging](#hosted-staging) to prepare a separate hosted instance.

Publish configuration examples with placeholders. Keep live environment files, deployment credentials, database snapshots and user content private.

Set `RECALL_DEPLOYMENT_MODE` in the deployment's runtime environment. Omit it or set it to `self-hosted` for the single-owner workflow. The application rejects empty and unknown values. Use `hosted` with a separate database and a restricted runtime role. Registration and billing are disabled by default.

## PostgreSQL in Coolify

Create a standalone PostgreSQL 18 resource with a persistent volume and a dedicated database such as `recall`. Start it and verify its health. Keep public access off and leave host port mappings empty. Connect the app and database to the same private Docker network. For a Compose resource, enable **Connect to Predefined Network** if needed to reach the database.

Use the internal hostname, port and database from Coolify's internal connection URL. Set the private runtime variable `DATABASE_URL` using the appropriate login for the deployment mode. Percent-encode special characters in credentials. Keep the bootstrap administrator password on the database resource. The app does not need `POSTGRES_PASSWORD`.

- **Dockerfile** — select the root Dockerfile and its final production stage. Set `REQUIRE_HTTPS_PROXY=1`, configure the HTTP health check at `/health` on port 8080 and mount a persistent volume at `/app/var/sessions/prod` writable by `www-data`.
- **Docker Compose** — select only `/compose.yaml`. It defines the app, HTTPS proxy requirement, health check and session volume. The local override adds a development database and disables HTTPS enforcement. Keep it out of production.

**Upgrading an existing deployment:** The root Compose file no longer starts `db` or mounts `pgdata`. If you already use an external database, move the previous `RECALL_DATABASE_URL` value to `DATABASE_URL` before deploying. For a bundled database, pause writes, back up using the previous release and verify a restore to the separate resource before switching. Keep the previous revision and volume intact for rollback. Changing the URL does not transfer data. Never import a personal database into a hosted installation.

## Environment variables

### Coolify Developer view

Open the **application** and select **Environment Variables → Developer view → Production**. In [Coolify v4.7.13](https://github.com/coollabsio/coolify/blob/v4.7.13/resources/views/livewire/project/shared/environment-variable/all.blade.php#L70-L76), the directive `# coolify: buildtime=false runtime=true` applies only to the assignment immediately below it. Repeat it for each variable. A blank line between the two lines is invalid. An inline comment does not set flags.

**Preserve existing assignments.** Saving the editor can delete keys omitted from the text. Edit existing keys in place, keep their values private and avoid duplicate keys. If a directive already exists, edit that line. Locked or multiline values may require **Normal view**.

After saving, verify **Buildtime** is off and **Runtime** is on in **Normal view**. Coolify may omit `runtime=true` when displaying the default. If your version lacks directive support, set both flags manually. Keep secrets out of build arguments, Git and screenshots.

### Hosted Dockerfile example

Use this template for a new application with a [separate PostgreSQL database](#postgresql-in-coolify). Replace every angle-bracket placeholder privately. Generate independent secrets with `openssl rand -hex 32` on first install. Preserve them on redeploy. Follow [Coolify Post-deployment](#coolify-post-deployment) to create the two logins and configure the migration command.

```dotenv
# coolify: buildtime=false runtime=true
APP_SECRET=<app-secret>
# coolify: buildtime=false runtime=true
TOTP_KEY=<totp-key>
# coolify: buildtime=false runtime=true
APP_ENV=prod
# coolify: buildtime=false runtime=true
RECALL_DEPLOYMENT_MODE=hosted
# coolify: buildtime=false runtime=true
RECALL_PUBLIC_ORIGIN=https://<public-hostname>
# coolify: buildtime=false runtime=true
REQUIRE_HTTPS_PROXY=1
# coolify: buildtime=false runtime=true
RECALL_REGISTRATION_MODE=closed
# coolify: buildtime=false runtime=true
STUDY_TIMEZONE=Europe/Bucharest
# coolify: buildtime=false runtime=true
NEW_CARD_LIMIT=10
# coolify: buildtime=false runtime=true
TRUSTED_PROXIES=<proxy-ip>
# coolify: buildtime=false runtime=true
DATABASE_URL=postgresql://recall_runtime:<encoded-password>@<internal-host>:5432/recall
# coolify: buildtime=false runtime=true
RECALL_MIGRATION_PASSWORD=<migration-password>
```

| Variable | Purpose and constraints |
| --- | --- |
| `APP_SECRET` | Private Symfony secret. Store a protected recovery copy. |
| `TOTP_KEY` | Encrypts authenticator seeds. Must be 64 hexadecimal characters. Retain the original key for restores. |
| `APP_ENV` | The production Docker image already sets `prod`. The explicit entry is optional. |
| `RECALL_DEPLOYMENT_MODE` | Use `hosted` for multiple accounts. Omitting it selects `self-hosted` for a single owner. An empty value is invalid. |
| `RECALL_PUBLIC_ORIGIN` | Exact public HTTPS origin with a lowercase host. Omit the trailing slash, path, default port and internal port 8080. |
| `REQUIRE_HTTPS_PROXY` | Set to `1` behind Coolify. Hosted mode enforces this. Root Compose sets it automatically. |
| `RECALL_REGISTRATION_MODE` | Defaults to `closed`. Test with `invite` before opening `public` registration. Both require working email. |
| `STUDY_TIMEZONE` | Default IANA time zone for study days, initially `Europe/Bucharest`. |
| `NEW_CARD_LIMIT` | Default daily number of new cards, initially `10`. Zero suppresses new cards. |
| `TRUSTED_PROXIES` | [Verify the proxy address](#identify-the-coolify-proxy) on the shared Docker network. Avoid broad private ranges. |
| `DATABASE_URL` | Use the internal PostgreSQL endpoint and percent-encoded credentials. Hosted web requests require the restricted role. Keep administrator credentials out of the web app. |
| `RECALL_MIGRATION_PASSWORD` | Raw password of the separate `recall_migrator` login for the hosted Post-deployment hook. Omit for self-hosting or an external migration job. |

### Optional hosted features

Omit these settings for the first closed deployment. When enabling features, apply the same runtime directive above each new assignment. See [hosted staging](#hosted-staging) for scheduled tasks and permissions.

| Variable | When to set it |
| --- | --- |
| `RECALL_MAILER_DSN` | Supply an `smtp://` or `smtps://` DSN with encoded credentials and verified TLS before enabling registration, recovery, upgrade requests or account retirement. |
| `RECALL_MAIL_FROM` | Use a verified sender email address. Schedule `php bin/console app:hosted-mail:deliver` every minute. |
| `RECALL_UPGRADE_EMAIL` | Private destination for manual Plus and Pro requests. Set a single email address with SMTP configured and Stripe disabled. Omit to close requests. |
| `RECALL_RECOVERY_ENABLED` | Defaults to `0`. Set to `1` to enable password reset. Test delivery and session revocation. |
| `RECALL_BILLING_ENABLED` | Defaults to `0`. Set to `1` only with the four Stripe settings below. |
| `RECALL_BILLING_LIVE` | Defaults to `0` for Stripe test mode. Use `1` only with matching live credentials and prices. |
| `RECALL_STRIPE_SECRET_KEY` | Server-side Stripe API key for the selected mode. |
| `RECALL_STRIPE_WEBHOOK_SECRET` | Signing secret for the corresponding `/billing/webhook` endpoint. |
| `RECALL_STRIPE_PRICE_PLUS` | Recurring Stripe price ID for Plus. |
| `RECALL_STRIPE_PRICE_PRO` | Recurring Stripe price ID for Pro, distinct from Plus. |
| `RECALL_RETENTION_ENABLED` | Defaults to `0`. Setting `1` enables the account closure form and permits the processing job to apply changes. Start with reports. |
| `RECALL_RETENTION_STARTED_AT` | Required when retirement is enabled. Keep the UTC policy date (`YYYY-MM-DD`) fixed. Accounts without a recorded sign-in get at least six months from this date. |

## First deployment (single owner)

1. Use a private VPS with a firewall and synchronized clock. Decide whether to restrict ingress to a VPN. Expose only the TLS reverse proxy to browsers. Restrict SSH and Coolify administrator access.
2. Connect the Git source with a read-only deploy key or scoped integration. Select the reviewed branch or release and configure the app as described above. For self-hosting, use a dedicated non-superuser database owner with schema migration rights in `DATABASE_URL`.
3. Generate two independent values with `openssl rand -hex 32` for `APP_SECRET` and `TOTP_KEY`. Save them in private runtime configuration and a protected recovery store. Keep all secrets out of build arguments, images and Git.
4. Set `TRUSTED_PROXIES` before startup. Use the actual proxy IP or its narrow, controlled CIDR. The loopback value generated for local development is inappropriate for a separate Coolify proxy. The edge must strip spoofed forwarding headers and set X-Forwarded-Proto and X-Forwarded-For. Keep the original Host. Set STUDY_TIMEZONE (default Europe/Bucharest) and NEW_CARD_LIMIT (default 10) if needed. Zero suppresses new cards.
5. Assign an HTTPS hostname to the app on internal port 8080. Confirm private database connectivity and persistent session storage.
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

## Hosted landing and study URLs

Use one HTTPS domain for the entire Recall service. The hosted homepage serves English at `/` and Romanian at `/ro_RO`. Plan limits appear at `/pricing` and `/ro_RO/pricing`. The app uses local assets. No separate website deployment or marketing variable is required.

On the first visit, Cloudflare’s `CF-IPCountry: RO` selects Romanian. Other or missing values default to English. A manual language choice takes precedence using a secure session cookie, including during sign-in and registration. The country hint has no effect on access control. Avoid caching these personalized pages and redirects at the proxy.

The landing page, pricing page and login form offer free registration at `/register` when `RECALL_REGISTRATION_MODE=public`. Invite links continue to work in invite mode. All three plans are visible even when billing is off. [Plan](../src/Hosted/Billing/Plan.php) defines card limits and monthly USD prices. Free includes 100 cards, Plus costs $2 for 1,000 and Pro costs $5 for 10,000. Archived cards count toward the limit. Check the displayed prices against Stripe before enabling live checkout.

Hosted sign-in, deck selection and ratings use `/study`. Signed-in visitors to the homepage go there too. Self-hosted study stays at `/` behind authentication. Marketing routes are absent from the self-hosted router.

When moving from a separate website, deploy Recall first and confirm the hosted plan page works. Then remove any proxy overrides for the landing paths. Verify both languages, sign-in, and registration when enabled.

### Open free registration and collect upgrade requests

1. Keep the existing hosted settings, including the public HTTPS origin and database credentials. Configure the SMTP DSN with URL-encoded credentials and a verified sender. Set a private inbox for requests. Keep both billing flags at zero and omit Stripe credentials.
2. In Coolify **Scheduled Tasks**, run `php bin/console app:hosted-mail:deliver` in the application every minute (`* * * * *`). This delivers queued verification and recovery emails. Test email delivery with a controlled inbox before opening registration.
3. Edit the existing production variables in place. Replace the sample values below. Use the SMTP host, port and TLS scheme from the provider. Save and redeploy.

```dotenv
# coolify: buildtime=false runtime=true
RECALL_MAILER_DSN=smtps://<encoded-user>:<encoded-password>@<smtp-host>:465
# coolify: buildtime=false runtime=true
RECALL_MAIL_FROM=<verified-sender>
# coolify: buildtime=false runtime=true
RECALL_UPGRADE_EMAIL=<private-inbox>
# coolify: buildtime=false runtime=true
RECALL_BILLING_ENABLED=0
# coolify: buildtime=false runtime=true
RECALL_BILLING_LIVE=0
# coolify: buildtime=false runtime=true
RECALL_REGISTRATION_MODE=public
```

4. In a private window, create a Free account, verify its email, sign in and open `/pricing`. Request Plus and confirm the inbox receives the plan, price and verified reply address. The plan must remain Free. Requests go directly through SMTP on submission, with a limit of three per account per hour. If delivery fails, check SMTP and retry. There is no automatic retry for upgrade requests.
5. Omit `RECALL_UPGRADE_EMAIL` and redeploy to stop requests independently of registration. Setting `RECALL_REGISTRATION_MODE=closed` also stops verification of pending registrations. Neither action changes existing subscriptions or the export format.

## Sign-in checks after deployment (single owner)

In a fresh private window, open the HTTPS site and sign in once. In the browser's Network panel, expect `POST /login` to return 303 with `Location: /2fa`, then `POST /2fa/check` to return 303 with `Location: /`. Both destinations should load with 200 without a manual refresh. Keep request bodies, cookies and verification codes private.

If the page stalls or the console reports a blocked form redirect, check the deployed revision and the proxy settings in step 4. A proxy that Symfony does not recognize can make the app see HTTP behind public HTTPS. Verify that the session cookie has the Secure flag and that the proxy supplies the real client IP for throttling. Keep the same-origin form policy enabled. If a submission was interrupted, reopen `/` in the same window before entering another code. Each recovery code works only once.

A first anonymous GET /login without a cookie should leave the browser without a session cookie. Check cookie flags after submitting the form. Preserve Sec-Fetch-Site, Origin and Referer through the proxy for login CSRF validation. Authentication failures go to stderr through the Monolog authentication channel. Check the stage, client IP and exception class or IP limit marker in container logs. Never log passwords, submitted identifiers, codes, request bodies or cookies. Restrict log access and retention because IP addresses are personal data.

## Persistent sign-in

Keep the sessions volume mounted at /app/var/sessions/prod across deployments. It must be writable by www-data. The first release using this volume requires a fresh sign-in. After verification, check that the new session cookie expires in 30 days. Reopening the browser or recreating the app with the same volume should preserve the original deadline. Sign out to revoke that browser. Rotate the owner password with `php bin/console app:owner` to revoke existing logins on their next requests.

Protect the volume like a credential. Exclude it from backups and use an empty sessions volume for disaster recovery. Losing it requires fresh authentication and leaves the collection intact.

## Backup policy

Target a maximum 24 hours of data loss and a two-hour restore. Validate these objectives on the actual VPS. Schedule a daily custom PostgreSQL dump. Encrypt before off-host transfer and keep the decryption key separately. Keep 14 daily, 8 weekly and 12 monthly copies on infrastructure under your control. Monitor job failures and backup age. A Docker volume on the same host is not a backup.

For standalone PostgreSQL, configure scheduled backups on the database resource in Coolify. Include the application database, set retention, arrange encrypted off-host storage and verify a manual backup and restore. Keep a separate record of database roles and grants for recovery.

For local development only, set `COMPOSE_FILE=compose.yaml:compose.local.yaml` and use Bash and GnuPG. Import and verify the backup recipient's public key. Set BACKUP_RECIPIENT to the trusted fingerprint and BACKUP_DIRECTORY to a private absolute path outside the checkout. Run `./bin/backup` to encrypt a dump from the local `db` service.

## Restore drill

Restore a Coolify backup to a fresh isolated PostgreSQL resource of the same major version, with the application stopped. Use the restore tool matching the backup format. Recreate the owner and runtime roles as needed, verify the grants and point an isolated app at the replacement internal URL. For hosted data, follow the [hosted recovery procedure](HOSTED-ROLLOUT.md#roll-back-after-hosted-accounts-exist) before resuming traffic. Never restore over a live database.

For a local encrypted dump, use a fresh isolated project with `COMPOSE_FILE=compose.yaml:compose.local.yaml` and a private Bash shell with access to the decryption key.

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

Review dependency and image security updates, run tests and build a tagged image. Take a verified backup. Pause writes for the upgrade. Self-hosted startup applies pending migrations. For hosted deployments, verify the Post-deployment command and login page after each release. Keep changes compatible with the previous schema while the hook runs, or pause traffic for breaking changes. Verify sign-in, a rating and an export before resuming normal use. Roll back to the previous image only if its schema is compatible. Otherwise restore the pre-update dump into a fresh volume. PostgreSQL major upgrades need an explicit migration. Never change the major and reuse the volume blindly.

The collection ownership migration assigns existing decks, cards, images, schedules and review history to the existing owner without rotating credentials. The upgrade copies the server's study time zone and daily new-card limit to the owner. Change these preferences in Settings after the upgrade. The environment still supplies defaults for accounts without saved preferences. If you imported data before creating an owner, provision the owner with `app:owner` on the previous release before retrying the upgrade. Back up the database before migrating. Use the pre-upgrade backup with the previous image if you need to roll back.

## Hosted staging

Use a new empty PostgreSQL resource and the application settings from [PostgreSQL in Coolify](#postgresql-in-coolify). Keep hostnames, secrets, session volumes and backups separate from personal installations. Never run `app:owner` on the hosted database.

### Coolify Post-deployment

On a fresh PostgreSQL 18 instance, open a private `psql -X -U postgres -d recall` session. Use the actual database name if you chose a different one. Skip the creation and password prompts for any roles you have already provisioned. Use a distinct password for each login and keep both roles independent.

```sql
CREATE ROLE recall_runtime LOGIN;
\password recall_runtime
CREATE ROLE recall_migrator LOGIN;
\password recall_migrator
GRANT CONNECT ON DATABASE recall TO recall_runtime, recall_migrator;
GRANT USAGE ON SCHEMA public TO recall_runtime;
GRANT USAGE, CREATE ON SCHEMA public TO recall_migrator;
```

1. Set the [hosted application variables](#hosted-dockerfile-example). Keep `DATABASE_URL` on `recall_runtime`. Set `RECALL_MIGRATION_PASSWORD` to the raw password for `recall_migrator` at runtime only. The CLI uses the same database, hostname, port and connection options.
2. Keep the default start command. Configure the internal health check as HTTP GET `http://127.0.0.1:8080/health`, expecting 200 and `OK`. The check validates the database connection, restricted role and hosted configuration. It can pass before tables exist so Coolify can run the hook. An empty installation returns 503 on `/login` until the required schema, row security and permissions exist.
3. Save this **Post-deployment** command and deploy with registration closed.

```sh
php bin/console doctrine:migrations:migrate --no-interaction
```

4. Look for `Hosted runtime grants applied.` and check that the public HTTPS `/login` returns the login form. A healthy container alone does not confirm the command succeeded. Check the command output if the form stays unavailable. Correct any errors and rerun the same command. Successful runs [apply table grants](../src/Hosted/HostedMigration.php) even if no migrations are pending.

The migration login owns the objects it creates. Keep it separate from the runtime role and never grant either login superuser or row-security bypass privileges. The startup script unsets the migration password before launching FrankenPHP. Docker still supplies the password to processes started by `docker exec`, including the hook. Limit access to the Coolify terminal and Docker daemon.

**Existing databases:** If another login owns the tables, keep using that owner's separate maintenance job until you have verified object ownership. For that workflow omit the hook and `RECALL_MIGRATION_PASSWORD`. Run `RECALL_DEPLOYMENT_MODE=self-hosted php bin/console doctrine:migrations:migrate --no-interaction` with owner credentials only in the job, then apply the grants below. Keep the hosted web app on its restricted login.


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

### Hosted account operations

Verify that the runtime login cannot connect to the personal database. PostgreSQL databases often grant `CONNECT` to `PUBLIC` by default. Review database-specific connect grants in the deployment. Reapply the runtime grants when later releases introduce new tables.

The default configuration closes registration, password recovery, billing and account retirement. Keep these features closed during the isolated startup and backup rehearsal.

See [optional hosted features](#optional-hosted-features) for the email, billing and retirement settings.

Use `php bin/console app:hosted:invite EMAIL` for invitations. Run `php bin/console app:hosted-mail:deliver` every minute through a supervised job. Set the reverse proxy to suppress request targets containing invitation, verification or reset tokens in access logs.

Only when enabling Stripe, configure Checkout and Customer Portal for the staged prices, scheduled downgrades and end-of-term cancellation. Point Stripe snapshot events at `/billing/webhook`. Subscribe to Checkout completion and asynchronous payment success, subscription creation, updates and deletion, and invoice payments and payment failures. Run `php bin/console app:billing:work` frequently and run it with `--reconcile` independently. Alert on delayed and exhausted retries.

Run `php bin/console app:hosted-retention` in report mode first. Use a separate worker login with the runtime grants plus the privileges below. Grant this worker login only to the scheduled job. Once account closure, notices, the paid-period policy and restore procedures have been verified, run the command daily with `--apply`. The job keeps collections inaccessible while an open subscription or Checkout needs reconciliation. Save the minimal removal registry separately for the lifetime of retained database backups. After importing the latest registry into a restored database, run `app:hosted-retention --reapply-removals` to report matches, then add `--apply` to remove those accounts before reopening access. Reconcile subscription state after restoration.

```sql
GRANT DELETE ON app_user TO recall_retention_worker;
GRANT SELECT, UPDATE ON hosted_retirement TO recall_retention_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON hosted_retention_notice TO recall_retention_worker;
GRANT SELECT, INSERT ON hosted_account_removal TO recall_retention_worker;
```

See the [rollout and recovery runbook](HOSTED-ROLLOUT.md) before opening access or applying production data changes.
