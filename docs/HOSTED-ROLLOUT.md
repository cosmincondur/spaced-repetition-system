# Hosted rollout and recovery

Use the [deployment instructions](DEPLOYMENT.md) for release configuration, database grants and backups. Track approval, the deployed revision, test results and recovery timings in the operator's private change record.

## 1. Stage the release

1. Build the reviewed revision and run its automated tests. Pin the image digest for the rehearsal and record the current production digest for rollback.
2. In Coolify, prepare isolated self-hosted and hosted staging resources with their own hostnames, databases, runtime credentials, session volumes and backup sets. Restrict PostgreSQL to the internal network. Use a test mail inbox and Stripe test mode for any provider checks.
3. Use a synthetic legacy collection with an image, tags and review history to exercise the self-hosted upgrade. Confirm password and TOTP sign-in, deck and card counts, image display, exports and the next scheduled review. Rehearse one new review from each of two devices.
4. Start hosted staging with an empty database. Configure [Coolify Post-deployment](DEPLOYMENT.md#coolify-post-deployment) to run migrations and grant table privileges. Verify both the internal health check and the public login form. Check that the runtime role can connect to its database and cannot connect to the self-hosted database.
5. Keep registration closed and billing disabled during the infrastructure checks. In an isolated test configuration, use two synthetic users to check deck and card isolation, review history, image access, quotas and import/export. Check that the same exported IDs can exist in both accounts. Verify that session cookies are host-only and that session data from one installation gives no access to the other.

## 2. Rehearse data and routing recovery

1. Back up the staged self-hosted installation and restore it into a fresh isolated database and session volume. Use the same TOTP key for this recovery test. Repeat the collection, study and 2FA checks with the restored data. Measure elapsed recovery time and the age of the restored backup.
2. Repeat a backup and restore on hosted staging with synthetic users. Verify account isolation after restore. Reconcile test subscriptions before reopening billing in the rehearsal.
3. Record the reverse proxy and DNS state, expected health checks and the rollback order. Check that there is space for the backup, the restored database, PostgreSQL WAL and both release images. Assign an operator and approve the change window.

## 3. Move the personal instance

1. Confirm the backup and rollback evidence from staging. Take a final encrypted off-host backup before any change that could write to the personal database. Record the release, volume and settings used for recovery.
2. Move the existing instance to its dedicated personal hostname. Keep its database and TOTP key. Use a fresh browser session at the new hostname and confirm HTTPS, 2FA, images, review history, export and study on two devices.
3. If verification fails, restore the previous routing and release. Use the verified backup in a fresh volume if the database changed. Verify the personal service before resuming the rollout.

## 4. Launch hosted Recall

1. Route the public hostname to the separate hosted resource after the personal move is verified. Start with an empty hosted database and new secrets. Check that an old session or a known personal resource URL gives no access to personal data on the public hostname.
2. In staging, verify account invitations, email verification, password reset and session revocation with a test inbox. Before enabling billing, verify Stripe Checkout, Customer Portal, webhook replay, retries, cancellation and plan changes in test mode. Verify the alert path for failed mail, stale backups, low disk space and delayed billing events.
3. Confirm who bills customers, prices and tax handling, cancellation and grace periods, the policy for inactive accounts, the operator and the recovery objectives. Open invited beta after approval and record the results before enabling public registration or payments.
4. Point the product catalog at the hosted homepage. Verify English and Romanian landing pages and the free registration link. For a launch without Stripe, follow [manual upgrade requests](DEPLOYMENT.md#open-free-registration-and-collect-upgrade-requests). Verify that a request sends email without charging the user or changing their plan.

## Roll back after hosted accounts exist

Close registration and billing and remove the public service link during recovery. Preserve the hosted database and personal database separately. Roll back the image if the schema is compatible. Before restoring an older database, account for writes and deletions since the backup. Reconcile subscription state with Stripe before reopening billing. Verify health, login and cross-account isolation before reopening service.
