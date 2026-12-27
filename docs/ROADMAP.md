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

## Open-source releases

Recall is available under the [MIT license](../LICENSE). Keep the [local setup](../README.md#run-locally) usable from a clean checkout without a hosted account, mail service or Stripe credentials. Before tagging a release, verify owner enrollment, study and JSON export and restore with synthetic cards and images. Document upgrade and rollback steps for changes to storage or configuration.

## Hosted rollout

The repository includes deployment mode selection, an ownership migration, account isolation, hosted accounts and billing. The default installation remains self-hosted. Hosted registration, recovery, billing and retirement are closed by default. See [the deployment decision](DECISIONS.md#006--shared-source-and-separate-deployments).

1. Rehearse the self-hosted upgrade and a separate hosted database on staging. Confirm cross-account isolation and that hosted credentials cannot connect to the personal database.
2. Verify transactional email and Stripe in their test environments. Include account recovery, paid plan changes, retries, quotas and text-only import. Restore an encrypted hosted backup and reconcile the restored payment state.
3. Rehearse routing rollback, then move the personal instance. Verify two-factor login, card images, study history and export on the new hostname. Revoke old personal sessions before reusing the public hostname.
4. Open invited beta after provider and operational checks pass. Use the [rollout runbook](HOSTED-ROLLOUT.md) for staging evidence and launch approval.

## Future evaluation

PWA and offline study, Anki exchange, personalized FSRS optimization, audio cards, cloze deletion, advanced analytics, undo, content revisions and public API.
