# Domain

## Collection

Each card has one deck, two required Markdown fields, an optional source and zero or more normalized tags. Tags are comma separated and case folded. Empty tags are discarded. A deck may have a parent. Sibling names are unique ignoring case. Reparenting checks ancestors under a write lock. Studying or browsing a parent includes descendants. Deck totals include descendants. Performance counts direct reviews using the deck ID at review time.

Suspension and archival exclude a card from study without deleting history. A restored card keeps its suspension state. Permanent deletion is only available after archival and cascades to its history. A deck must have no children, cards or historical references before deletion. Editing preserves progress. Reset changes the card to new and keeps a record of the previous schedule. Prior question text is not versioned.

## Scheduling

New cards have empty memory and no due time. Reviewed cards have a UTC due time, last review, difficulty, stability, state (learning, review or relearning), step and preset identifier. Retrievability is derived from elapsed time. The preset uses FSRS-6 defaults, retention 0.90, steps 60 and 600 seconds, relearning 600 seconds, a 36,500-day cap and deterministic intervals. Previews round to minutes or days. The submission time determines the exact due time.

- Again (1) means recall failed.
- Hard (2) means correct with effort.
- Good (3) means correct with normal effort.
- Easy (4) means effortless recall.

Due learning and relearning cards take priority over other due cards. Overdue cards stay eligible until reviewed. New cards follow in creation order, subject to the daily introduction quota across all decks. A first review after a reset counts toward this quota. The study day rolls over at 04:00 in the configured IANA zone. PostgreSQL stores actual instants as timestamptz. Changing zones recomputes day groupings. UTC elapsed times continue across daylight-saving transitions.

Statistics count individual ratings, including relearning. Recall is the share rated 2–4. Upcoming dates include only the next scheduled review for each eligible card.

## Portable JSON v1

The root object has format "recall", integer version 1, exported_at, settings, scheduler and arrays named deck, tag, card, card_tag, card_scheduling, review and progress_reset. See CollectionArchive::TABLES for the exact fields and the migrations for types. UUIDs remain strings. Timestamps have offsets. State snapshots are JSON objects. The scheduler object includes all weights, parameters and a stable identifier. Identity, sessions, deployment secrets and authentication data are excluded.

Web and CLI exports stream the same v1 document. PostgreSQL cursors read bounded batches in a single repeatable-read snapshot. Whitespace and numeric spelling can differ from older exports. Compare parsed records and ignore exported_at when checking a round trip. A failed transfer can leave a truncated file. Check the command status and verify a restore before relying on an export.

Restore supports an empty collection with matching server study settings and scheduler. It preserves UUIDs and applies constraints inside one transaction. Validation checks tree coverage, every schedule, review and reset continuity, chronology, previous and current states, due times, and recalculates each outcome. Invalid data rolls back. The archive has no authenticity signature. Only import trusted exports.

Use a new format version and an explicit compatibility reader for incompatible schema changes. Preserve support for old algorithm presets before changing calculations. Keep an export and database dump from before any migration.
