# Roadmap

Implemented in the repository

- M0–M2. Symfony, FrankenPHP, PostgreSQL migrations, owner provisioning, private login, TOTP and recovery.
- M3–M5. Manual creation, FSRS-6 reference checks and atomic multi-device review.
- M6. Compose configuration, Coolify instructions, backup utility and recovery procedure.
- M7–M10. Hierarchy, editing, search, tags, Markdown and code highlighting, suspension, archival, reset, deletion, JSON v1 and statistics.
- M11. Responsive layouts, keyboard and touch interactions, local assets, themes, rate limits and integration tests.
- Card diagrams, private image attachments and JSON v2 with v1 restore support.

Before daily production use

- Build the production Dockerfile on the target architecture. Verify HTTPS, forwarded headers, the chosen access policy and private database connectivity in Coolify.
- Run the acceptance scenario on a real MacBook, iPhone and Android tablet. Check screen-reader behavior, focus, performance and a longer session.
- Schedule encrypted off-host backups and perform a restore on the actual host setup. Repeat quarterly. Check dependency advisories and apply supported patches.

## Open-source releases

Recall is available under [AGPL-3.0-only](../LICENSE). Keep the [local setup](../README.md#run-locally) usable from a clean checkout without a hosted account, mail service or Stripe credentials. Before tagging a release, verify owner enrollment, study and JSON export and restore with synthetic cards and images. Document upgrade and rollback steps for changes to storage or configuration.

## Hosted rollout

The existing release supports the private self-hosted workflow. The following work adds a hosted mode in the same repository. See [the deployment decision](DECISIONS.md#006--shared-source-and-separate-deployments).

1. Add explicit deployment mode configuration. Test that self-hosted is the default and has no billing or hosted registration dependencies.
2. Scope collection reads and writes to the authenticated account. Add Symfony Security voters, account-aware database constraints and PostgreSQL row-level security in hosted mode. Verify the legacy self-hosted upgrade. With two synthetic accounts, check that neither can read or change the other's decks, cards, attachments or review history by ID, search, study or export. Run database tests with the hosted application's restricted role. Verify that missing account context denies access and that reusing a connection never carries one account's access into the next request.
3. Add hosted registration, email verification, password recovery, account retention and Stripe billing. Keep registration and billing disabled until staging verifies isolation, paid plan changes, retries and recovery.
4. Rehearse the personal instance move. Verify that sign-in, two-factor authentication, card images, review history and export work on the personal hostname. Revoke old personal sessions before reusing the public hostname. Start the hosted service on its separate hostname with a fresh database and confirm that it has no access to the personal database or sessions.
5. Publish the [matching source](DEPLOYMENT.md#source-availability) and test the download link on login and authenticated pages. Test upgrades, rollback and restoration of an encrypted hosted backup in an isolated environment. Verify import behavior for archives with images.
6. Open registration and billing only after the staging checks pass and the routing rollback has been rehearsed.

## Future evaluation

PWA and offline study, Anki exchange, personalized FSRS optimization, audio cards, cloze deletion, advanced analytics, undo, content revisions and public API.
