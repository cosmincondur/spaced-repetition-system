# Working agreements

Keep Recall in one Symfony monolith with a shared codebase for self-hosted and hosted deployments. Self-hosted is the default and retains the private, single-owner workflow. Use English for code, documentation, commits and pull requests. Keep scheduling pure PHP, deterministic and independent of persistence or HTTP. Use a transaction for every review and preserve its history. Public registration, transactional email and Stripe belong to hosted deployments. Keep registration and billing disabled until the hosted isolation tests pass. Self-hosted deployments do not require these services. No telemetry, remote runtime assets, AI or Trilium integration.

Use synthetic fixtures only. Never commit secrets, dumps, logs or real cards. Keep credentials outside images and repositories. Prefer small verifiable commits. Add migrations for schema changes. Run unit, PostgreSQL integration and HTTP tests before delivery. Check mobile layouts and keyboard access when changing templates. Update the relevant docs with code, including export compatibility and recovery steps.

Keep both modes in this public repository under AGPL-3.0-only. Preserve dependency licenses. Keep live infrastructure details private and follow the source availability steps in docs/DEPLOYMENT.md for managed releases. Distinguish available features from planned work in user-facing docs.
