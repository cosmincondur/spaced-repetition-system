# Coolify operations

## First deployment

1. Use a private VPS with a firewall and synchronized clock. Decide whether to restrict ingress to a VPN. Expose only the TLS reverse proxy to browsers. Restrict SSH and Coolify administrator access.
2. Connect the Git source using a read-only deploy key or a scoped Git integration. For Gitea, use its clone URL and a deploy key. Select the reviewed branch or release revision. Create a Docker Compose resource with compose.yaml in the repository root. Do not apply the local ports override.
3. Generate three distinct values with `openssl rand -hex 32`. Put APP_SECRET, TOTP_KEY and POSTGRES_PASSWORD in Coolify's private runtime configuration. Record the values in a separate protected recovery store. Never paste secrets into the Dockerfile, image build arguments or Git. POSTGRES_PASSWORD is interpolated into a URL, so keep it hexadecimal.
4. Configure TRUSTED_PROXIES with the actual proxy IP or its narrow, controlled CIDR. The edge must strip spoofed forwarding headers and set X-Forwarded-Proto and X-Forwarded-For. Keep the original Host. Set STUDY_TIMEZONE (default Europe/Bucharest) and NEW_CARD_LIMIT (default 10) if needed. Zero suppresses new cards.
5. Assign an HTTPS hostname to app port 8080. Keep db internal. Retain the pgdata volume at /var/lib/postgresql across upgrades. Confirm backups before any volume or major version change. The supplied isolated database uses the PostgreSQL image's bootstrap role. On shared infrastructure provision a dedicated non-superuser database owner and replace DATABASE_URL accordingly.
6. Build and deploy. Before admitting traffic run `php bin/console doctrine:migrations:migrate --no-interaction` in the app container, once per release. Use the same command in the controlled deployment hook. The health endpoint checks connectivity only. A successful response does not imply completed migrations.
7. Run `php bin/console app:owner` once in a **private interactive shell**, never a logged deploy hook. Store enrollment material privately and test a sign-in. Password changes also use app:owner. With the original TOTP_KEY available, app:owner --reset-2fa rotates the seed and recovery codes.
8. Verify HTTPS redirects, Secure and HttpOnly session cookies, anonymous redirects to login, second-factor enforcement, logout and the full synthetic acceptance scenario. Confirm a second device sees the next card. Complete a backup and restoration drill before storing personal data.

## Sign-in checks after deployment

In a fresh private window, open the HTTPS site and sign in once. In the browser's Network panel, expect `POST /login` to return 303 with `Location: /2fa`, then `POST /2fa/check` to return 303 with `Location: /`. Both destinations should load with 200 without a manual refresh. Keep request bodies, cookies and verification codes private.

If the page stalls or the console reports a blocked form redirect, check the deployed revision and the proxy settings in step 4. A proxy that Symfony does not recognize can make the app see HTTP behind public HTTPS. Verify that the session cookie has the Secure flag and that the proxy supplies the real client IP for throttling. Keep the same-origin form policy enabled. If a submission was interrupted, reopen `/` in the same window before entering another code. Each recovery code works only once.

## Persistent sign-in

Keep the Compose `sessions` volume mounted at `/app/var/sessions/prod` across deployments. The first deployment with this volume requires a fresh sign-in. Verify that only a completed HTTPS sign-in with **Keep me signed in for 60 days** selected writes a persistent session cookie. Reopening the browser or recreating the app with the same volume should preserve the original deadline.

Keep this volume private and exclude it from backups. Restore with an empty sessions volume and sign in again.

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

Start with the backed-up application revision and original TOTP_KEY. Restore APP_SECRET and the study settings too. Verify login, deck/card totals, recent reviews, next due times and exported IDs before switching traffic. Keep the old stack offline until recovery is confirmed. Repeat quarterly. Losing the TOTP key prevents decrypting enrolled credentials. A learning JSON export can instead be imported into a fresh installation with a newly provisioned owner.

## Portable collection

Use Settings for JSON or these commands for larger files. The archive is unencrypted and processed in memory. Allow enough memory to hold the decoded collection and replay history. Use a private directory outside the repository. Import into an empty collection with matching settings.

```sh
umask 077
docker compose exec -T app php -d memory_limit=-1 bin/console app:archive export > "$PRIVATE_EXPORT"
docker compose exec -T app php -d memory_limit=-1 bin/console app:archive import < "$PRIVATE_EXPORT"
```

## Updates

Review dependency and image security updates, run tests and build a tagged image. Take a verified backup. Pause writes, run pending migrations and verify sign-in, a rating and an export. Roll back to the previous image only if its schema is compatible. Otherwise restore the pre-update dump into a fresh volume. PostgreSQL major upgrades need an explicit migration. Never change the major and reuse the volume blindly.
