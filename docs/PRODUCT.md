# Recall

Recall uses a single public codebase. The paid service will cover operations, including hosting, monitoring, updates and recovery. Anyone can run the open-source application on their own infrastructure.

| Capability | Self-hosted today | Managed hosting (planned) |
| --- | --- | --- |
| FSRS, decks, cards and review history | Included | Same study engine |
| JSON import and export | Owner's collection | Signed-in account's collection |
| Accounts | One owner provisioned by CLI | Separate accounts with verified email |
| New image uploads | Supported | Disabled at launch |
| Updates and backups | Owner manages both | Operator automates updates and tests restores |
| Billing | No subscription or billing integration | Optional paid plans through Stripe |

The hosted image policy also applies to imports. Managed Recall rejects an archive with attachments before writing data. Select **Import without images** to restore the text and study history and keep the original archive. Self-hosted Recall supports full archives with attachments.

## Current self-hosted workflow

One person captures knowledge manually on a MacBook, recalls it on a tablet and continues from an iPhone. The server owns the queue. Study works across online devices with no sync service. Trilium remains independent.

Acceptance scenario: sign in with two factors, create PHP, add two synthetic questions, open Review on the tablet, reveal the answer, rate Good and see the next eligible card on the phone. Reloading or submitting twice must preserve a single review and one calculated due date. A learner can study all decks or one subtree.

The full MVP includes hierarchical organization, Markdown and code, tags, search, suspension, history and activity, versioned lossless JSON, private hosting and recovery. No tracking, external runtime requests, public accounts or gamification.
