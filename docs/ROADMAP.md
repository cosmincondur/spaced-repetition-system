# Roadmap

Implemented in the repository

- M0–M2. MIT license, Symfony, FrankenPHP, PostgreSQL migrations, owner provisioning, private login, TOTP and recovery.
- M3–M5. Manual creation, FSRS-6 reference checks and atomic multi-device review.
- M6. Compose configuration, Coolify instructions, backup utility and recovery procedure.
- M7–M10. Hierarchy, editing, search, tags, Markdown and code highlighting, suspension, archival, reset, deletion, JSON v1 and statistics.
- M11. Responsive layouts, keyboard and touch interactions, local assets, themes, rate limits and integration tests.
- Card diagrams, private image attachments and JSON v2 with v1 restore support.

Before daily production use

- Build the production Dockerfile on the target architecture. Verify HTTPS, forwarded headers, the chosen access policy and private database connectivity in Coolify.
- Run the acceptance scenario on a real MacBook, iPhone and Android tablet. Check screen-reader behavior, focus, performance and a longer session.
- Schedule encrypted off-host backups and perform a restore on the actual host setup. Repeat quarterly. Check dependency advisories and apply supported patches.

## Hosted rollout

The existing release supports the private self-hosted workflow. The following work adds a hosted mode in the same repository. See [the deployment decision](DECISIONS.md#006--shared-source-and-separate-deployments).

1. Add explicit deployment mode configuration. Test that self-hosted is the default and has no billing or hosted registration dependencies.
2. Scope collection reads and writes to the authenticated account. Add Symfony Security voters, account-aware database constraints and PostgreSQL row-level security in hosted mode. Test across two synthetic accounts and verify the legacy self-hosted upgrade.
3. Add hosted registration, email verification, password recovery, account retention and Stripe billing. Keep registration and billing disabled until staging verifies isolation, paid plan changes, retries and recovery.
4. Rehearse the personal instance move. Verify that sign-in, two-factor authentication, card images, review history and export work on the personal hostname. Launch the hosted service on its separate hostname with a fresh database and confirm that it has no access to the personal database or sessions.

## Future evaluation

PWA and offline study, Anki exchange, personalized FSRS optimization, audio cards, cloze deletion, advanced analytics, undo, content revisions and public API.
