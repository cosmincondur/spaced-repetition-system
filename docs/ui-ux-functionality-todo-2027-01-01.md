# Recall — UI/UX + functionality briefs for worker pickup (2027-01-01)

Prepared by: Muse (orchestrator) — audit of the live hosted service and of this
repo, 2027-01-01. This file is a set of ready-to-execute briefs in the format of
`ai-context/knowledge/orchestrator-workers.md`. Each item is a separate brief;
take one at a time. **Worker: Codex/Claude (default)** on every item — Muse
workers do not write project code unless Condur explicitly orders it for that
task (rule adopted 2027-01-01).

## Shared context for every brief

- Repo: `cosmincondur/spaced-repetition-system`, branch `main`. One worker
  writes in this repo at a time; the other only reviews.
- Live: `https://recall.cyberhalla.com` (hosted mode). Self-hosted mode must
  keep working unchanged; both modes share this codebase (see `AGENTS.md`).
- Confirmed prices — never change them: Free $0 / 100 cards,
  Plus $2 USD/month / 1,000 cards, Pro $5 USD/month / 10,000 cards, via Stripe.
  Recall is paid *and* free to self-host; never present it as free-only.
- Design: Recall has its own CSS design system (`styles/app.css` for the app,
  `templates/hosted/marketing/style.css.twig` for marketing pages). Respect
  it; do not force a Symfony UX / shadcn kit onto this project.
- FTDD: every feature ships as business-logic explanation (in the brief /
  docs) + tests in code + production code, traceable rule → test → code.
- Baseline test state at audit time (clean tree at local HEAD `6a16ab5`):
  `OK (47 tests, 565 assertions)`.
- Exact test command used for the audit (adapt `DATABASE_URL` to your local
  PostgreSQL `*_test` database; the repo alternative is `./bin/test`):

  ```sh
  DATABASE_URL="postgresql://recall@127.0.0.1:5433/recall_test?serverVersion=18&charset=utf8" \
    ~/workspace/tools/frankenphp-1.14.2 php-cli vendor/bin/phpunit
  ```

  (FrankenPHP 1.14.2 / PHP 8.6.1 and PostgreSQL 18.7 under `~/workspace/tools/`
  on the Muse machine; on your machine use your own PHP 8.6 + PostgreSQL 18.)
- Report format (max ~600 tokens, in this file under the item or as a sibling
  report file): Commit / Tests (exact command → pass/fail counts) /
  Changed files / Decisions needed (max 3) / Risks / not verified.

> **Working-tree warning (orchestrator note, 2027-01-01):** before the
> "Muse workers don't write code by default" rule reached this audit, the
> Muse subagent had already drafted uncommitted changes for items R2, R3,
> R5 and R6 in the Muse clone (21 modified files + 3 new files; a test run
> on that draft gave 53 tests / 7 failures — the draft is NOT green and NOT
> reviewed). Those changes are **not committed and not part of any brief's
> baseline**. The main chat decides whether they are discarded or handed to
> you as a starting draft. Until it says so, start from a clean checkout of
> `main` and ignore any dirty working tree you find in the Muse clone.

---

## R1 — P0 — Live `/login` returns HTTP 500

```text
Goal: Find and fix why https://recall.cyberhalla.com/login returns
  500 Internal Server Error (verified 2027-01-01; /, /pricing, /ro_RO and
  /ro_RO/pricing return 200, /register correctly 404s while closed).
  The same sign-in flow passes locally, so suspect the live deployment or
  the live-only code divergence described in R2 first.
Worker: Codex/Claude (default)
Read first: AGENTS.md; src/Controller/SecurityController.php;
  templates/security/login.html.twig; templates/security/layout.html.twig;
  templates/base.html.twig; docs/DEPLOYMENT.md (hosted env vars).
Constraints: Do not change prices, plan limits or registration mode.
  Any code fix ships with a regression test that fails without it.
Acceptance: After deploy, GET /login returns 200 and renders the sign-in
  form; a synthetic hosted account can sign in and reach /study.
  Full suite green with the shared test command above.
  If the cause is deployment-only (env/log), write the exact cause and the
  exact fix into the report instead of changing code.
Forbidden: No changes to Salon Bookings or Tutors Curriculum. No new repo.
  Do not "fix" it by disabling security checks or error handling.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

Owner note: reading live server logs is an owner-deploy step; if you cannot
access them, state that in the report as the blocker instead of guessing.

## R2 — P0 — Port the live pricing tiers back into this repo

```text
Goal: The live / and /pricing pages render tier cards (.tiers) with prices
  $0 / $2 / $5, a #plans section on the homepage, a "Free account
  registration is currently closed." availability note and an
  "Upgrade requests are currently closed." note — none of which exists in
  this repo. Port that design into the repo so the next deploy does not
  regress the live pricing page. Prices and limits must come from one
  source: add Plan::price() (0 / 2 / 5) next to Plan::limit()
  (100 / 1000 / 10000) and render both from the enum.
Worker: Codex/Claude (default)
Read first: AGENTS.md; templates/hosted/marketing/landing.html.twig;
  templates/hosted/marketing/style.css.twig; src/Hosted/Marketing/en.yaml;
  src/Hosted/Marketing/ro.yaml; src/Hosted/Marketing/LandingController.php;
  src/Hosted/Billing/Plan.php; the live HTML of / and /pricing (curl them).
Constraints: Prices/limits unchanged. All three plans are always listed;
  closed registration / closed upgrades render as notes, not by hiding
  plans. Keep EN + RO copy in sync (ro.yaml mirrors en.yaml keys).
  Update docs/DEPLOYMENT.md where it says paid plans are listed only with
  billing live. No Symfony UX kit — marketing CSS stays in style.css.twig.
Acceptance: GET /pricing and /ro_RO/pricing render $0/$2/$5 with
  100 / 1,000 / 10,000 cards (locale number format), the homepage contains
  id="plans" with the same tiers, and the closed-state notes appear while
  RECALL_REGISTRATION_MODE=closed and billing is not live.
  Tests: extend tests/HostedAccountsTest (landing test) to assert the
  prices and notes; full suite green with the shared test command.
Forbidden: No price changes. No new checkout. No changes to billing logic.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

## R3 — P0 — Register: prove it end to end and fix the form gaps

Audit result (read-only, 2027-01-01): the flow **exists and is built** —
`GET/POST /register` → email validation → hashed verification token (1 h,
purpose `verify-public`/`verify-invite`) → password form (14–72 bytes,
mismatch check) → account created → redirect to `/login` → normal sign-in.
Rate limits exist (IP 12/15 min, per-email 4/15 min in
`config/packages/hosted_accounts.yaml`; CSRF on every POST; identical
"Check your email" response for eligible/ineligible addresses). It is
**closed on live by setting, not by missing code**: `GET /register` → 404.

```text
Goal: (1) Prove public registration end to end with a synthetic account —
  the existing public-mode test stops after queueing the token; only invite
  mode is proven through verify + login. (2) Fix two form gaps: the
  password form says "14–72 bytes" but has no minlength/maxlength
  attributes; the register email form does not say what the email is used
  for (add one line: it is only used to send the sign-up link).
Worker: Codex/Claude (default)
Read first: AGENTS.md; src/Controller/HostedAccountsController.php;
  src/Hosted/Accounts/HostedAccounts.php; src/Hosted/Accounts/AccountSettings.php;
  templates/hosted/accounts/email_form.html.twig;
  templates/hosted/accounts/password_form.html.twig;
  tests/HostedAccountsTest.php (invite + public tests as patterns).
Constraints: Keep registration a configuration switch
  (RECALL_REGISTRATION_MODE=closed|invite|public). Do not open it on live,
  do not weaken rate limits, token hashing, expiry or the generic
  email-sent response. Synthetic fixtures only.
Acceptance: New test (suggested name
  testPublicRegistrationCompletesVerificationAndLogin) drives:
  GET /register 200 → submit email → "Check your email" and no user row →
  deliver the queued mail → open the verification link → submit matching
  passwords → 303 to /login and a verified non-owner user row → sign in →
  303 to /study → GET /study 200. Password inputs carry
  minlength="14" maxlength="72". Full suite green (shared test command).
Forbidden: No legal/terms checkbox or text (that is R4, blocked on the
  owner). No auto-login after verification unless you also add a test and
  flag it as a decision in the report. No live env changes.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

**Exact settings that open registration live after a deploy** (for the
owner, not for the worker to apply): `RECALL_DEPLOYMENT_MODE=hosted`,
`RECALL_REGISTRATION_MODE=public` (or `invite`),
`RECALL_PUBLIC_ORIGIN=https://recall.cyberhalla.com`,
`RECALL_MAIL_FROM=<verified sender>`, `RECALL_MAILER_DSN=smtp://…` or
`smtps://…` with TLS peer verification, and the
`php bin/console app:hosted-mail:deliver` job every minute.
`AccountSettings::check()` refuses to boot if these are inconsistent.
Registration is only "open live" once `/register` returns 200 **and** a
synthetic sign-up email is delivered after deploy — owner decision: when
to flip the switch and which sender mailbox to use.

## R4 — P0 — Legal acceptance in the register flow — BLOCKED, owner decision

```text
Goal: Accounts must not be creatable without the user seeing the Terms /
  Privacy texts. Today there is no legal text, link or checkbox anywhere
  in the register flow or this repo (only the retention notice when
  retention is enabled).
Worker: Codex/Claude (default) — but DO NOT START until the owner supplies
  the legal texts / page URLs. This item is listed so it is not lost.
Read first: templates/hosted/accounts/email_form.html.twig;
  templates/hosted/accounts/password_form.html.twig.
Constraints: Never invent legal text. Acceptance must be provable
  (what was accepted, when) if the owner asks for stored proof.
Acceptance: To be defined with the owner once the texts exist.
Forbidden: Writing or paraphrasing Terms/Privacy yourself.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

## R5 — P0/P1 — "Recommended for you" section at the paid step

Business rule (FTDD): **R-REC-1** — recommend the *next* plan when usage
reaches **80%** of the current plan's limit (Free ≥ 80/100 → Plus;
Plus ≥ 800/1,000 → Pro; Pro → none). Below the threshold, show nothing.
Prices/limits are the confirmed ones above. The recommendation explains
what unlocks (new limit), shows a short comparison, and its CTA is the
**existing** upgrade flow only.

```text
Goal: Build the "Recommended for you" section in three places:
  (a) the signed-in review/dashboard page (hosted mode only), when
      R-REC-1 fires for the signed-in account;
  (b) the upgrade page /billing — same recommendation, the recommended
      plan's existing Stripe checkout button highlighted as primary and
      labelled "Recommended", and every upgrade button showing its price
      ($2 / $5 USD per month) next to its limit;
  (c) the public pricing page — a short usage-based guide for anonymous
      visitors (Free to start; Plus past 100 cards; Pro past 1,000),
      inside/near the R2 tiers section, with the sign-up CTA only when
      registration is public.
Worker: Codex/Claude (default)
Read first: AGENTS.md; src/Hosted/Billing/Plan.php;
  src/Hosted/Billing/CardQuota.php (assertCanAdd counts archived cards —
  usage counting must match it exactly); src/Controller/StudyController.php;
  templates/review.html.twig; src/Controller/HostedBillingController.php;
  templates/hosted/billing/index.html.twig; R2's tiers template.
Constraints: One pure, unit-testable recommendation rule (suggested:
  App\Hosted\Billing\PlanRecommendation) used by both (a) and (b).
  No new checkout, no payment collection outside the existing Stripe
  flow (billing_checkout → BillingService). When billing is disabled,
  the dashboard section shows "Upgrade requests are currently closed."
  instead of a link to the 404 billing page. Self-hosted mode: no
  section, no behaviour change. Prices/limits only from Plan.
Acceptance: Unit tests prove R-REC-1 at 79/80 (Free) and 799/800 (Plus)
  and none for Pro, and pin Plan prices/limits at 0/2/5 and
  100/1000/10000. A DB test proves the usage count includes archived
  cards. A web test proves a hosted Free account at 80 cards sees
  "Recommended for you" + Plus on /study, and a below-threshold account
  does not. Full suite green (shared test command).
Forbidden: No invented discounts, trials or urgency copy. No changes to
  CardQuota's enforcement behaviour. No Salon/Tutors changes.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

Owner note — exact settings that enable live upgrades (owner applies,
worker does not): `RECALL_BILLING_ENABLED=1`, `RECALL_BILLING_LIVE=1`,
`RECALL_STRIPE_SECRET_KEY`, `RECALL_STRIPE_WEBHOOK_SECRET`,
`RECALL_STRIPE_PRICE_PLUS`, `RECALL_STRIPE_PRICE_PRO`,
`RECALL_PUBLIC_ORIGIN`. Until then the section is informational only.

## R6 — P1 — Small UI defects: checkboxes and empty states

```text
Goal: Fix four proven template/CSS defects in the app's own design system:
  (1) styles/app.css gives every input display:block;width:100%, so the
      Settings checkboxes ("Import without images", "Permanently close
      my account") render full-width; add a proper checkbox rule
      (the card editor's .remove-image rescue rule shows the pattern).
  (2) templates/decks.html.twig empty state is a bare paragraph — give it
      the panel + hills + primary "Create deck" pattern the review empty
      state already uses.
  (3) templates/cards.html.twig always says "No matching cards / Clear
      filters", even for an empty collection with no filters — show a
      "No cards yet" panel with an "Add card" button when no search /
      deck / status / tag filter is active, keep the filter text only
      when a filter is active.
  (4) templates/statistics.html.twig "Recall by deck" loop has no else —
      add "No reviews yet." like the history loop below it.
Worker: Codex/Claude (default)
Read first: AGENTS.md; styles/app.css; templates/settings.html.twig;
  templates/decks.html.twig; templates/cards.html.twig;
  templates/statistics.html.twig; templates/review.html.twig (empty-state
  pattern to match).
Constraints: styles/app.css is the source; assets/vendor/app.css is
  generated at image build (npm run build) and is not committed.
  No design-system replacement, no new colours/fonts.
Acceptance: Settings checkboxes render inline at normal size in the
  rebuilt CSS; each empty state above renders as described; existing
  WorkflowTest flows (login → decks/cards/statistics) stay green;
  full suite green (shared test command). Note in the report that the
  visual check was HTTP/template-level unless you also ran a browser.
Forbidden: No other template restyling in this item.
Report: use the report format from ai-context knowledge/orchestrator-workers.md
```

## Verified at audit — no work needed (do not re-open without new evidence)

- **Plan limits are enforced.** `Plan::limit()` = 100 / 1,000 / 10,000;
  `CardQuota::assertCanAdd()` counts archived cards too and throws
  "Your plan allows %d cards, including archived cards."; restore calls the
  same quota. Proven by
  `BillingTest::testHostedQuotaCountsArchivedCardsAndPreservesExistingCollection`.
- **Import/restore limits are enforced.** Web import rejects > 8 MiB with an
  explicit message and points to the CLI (`DataController::import`);
  restored card fields re-validated (question/answer ≤ 65,536 chars,
  source ≤ 1,024) in `CollectionArchive::restore`; images validated
  (type, ≤ 2 MiB, ≤ 6,000 px/side) in `CardImage::validate`.
- **Diagram rendering is safe.** Valid ` ```diagram ` fences render as the
  diagram figure; an invalid fence falls back to a plain code block
  (verified by executing `App\Library\Markdown::render`); the ReDoS bound
  (80-char labels, 20,000-byte source cap, 16,384-byte preview cap) is
  intact and covered by `CardMediaTest`.
- **Register security defaults are in place** (see R3 audit paragraph):
  throttling, CSRF, hashed 1-hour tokens, no account enumeration.

## P2 — later, each needs its own go-ahead

- **P2-1 (owner decision — navigation):** the signed-in nav (Review / Decks /
  Add card / Cards / Stats / Settings) has no pricing/upgrade entry point;
  below the R5 threshold a user must already know the Settings → Billing
  path. Worker: Codex/Claude (default), only after the owner approves a
  nav change.
- **P2-2 (owner decision — brand):** marketing pages are light-only while
  the app supports dark mode. Worker: Codex/Claude (default), only after
  the owner chooses the public-page behaviour.
- **P2-3 (no decision needed):** card form textareas cap at 65,536 chars
  silently (`maxlength`) with no counter/hint; add hint text under the
  fields. Worker: Codex/Claude (default). Acceptance: hint visible on the
  card form; suite green.
- **P2-4 (owner decision — semantics):** setting
  `RECALL_REGISTRATION_MODE=closed` also 404s `/verify-email/…`, so
  in-flight sign-ups (1-hour tokens) can never finish. Candidate fix: let
  verify consume already-issued tokens in closed mode. This weakens
  "closed means closed" — owner's call. Worker: Codex/Claude (default).
- **P2-5 (owner-deploy, not code):** from the 2026-12-30 hardening, still
  open on the live deployment: (1) rate limit for unauthenticated requests
  at the reverse proxy, (2) an alarm on `var/sessions` volume growth.
  Not verifiable from this repo.

## Not verified by this audit

- Real-browser click-through of the signed-in pages (rating buttons,
  mobile bottom nav, theme toggle, light + dark, desktop + mobile) —
  audit checks were HTTP-level (fetches + WebTestCase patterns) plus the
  local test suite. A browser pass is still owed after the next deploy.
- Whether the live-only tier code (R2) differs from the live HTML in any
  behaviour beyond markup/copy — the live binary cannot be diffed from here.
