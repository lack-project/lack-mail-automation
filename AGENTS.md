# Project Instructions

## Application flow

Normal applications return one `MailAutomation::fromConfig(new
MailAutomationConfig(...))` from their bootstrap. The package CLI owns
connection, locking, resource checks and action discovery. Actions use
public methods with `#[OnMailAction(..., folder: ...)]`. Put cooperating
objects in one registration call so they share a choice set. Do not add a
forwarding folder wrapper just to reach the matcher.

CardDAV is authoritative for contacts and workflow data. Read full available
direct correspondence from IMAP on each contact turn, using current verified
addresses. Never add SQL mail copies, saved history cursors, thread stores,
analysis caches or persisted provider sessions. ObjectStore contains contact
documents, small agent artifact manifests and unfinished delivery markers.
Keep semantic routing separate from processing flags and delivery safety.

## Examples and structure

Use `examples/01-bootstrap.php` and `docs/direct-mail-actions.md` for the
normal flow. Additional examples answer one specific application question
and use real public APIs. Action filenames must match `*Action.php` when
copied into the configured discovery directory.

Legacy folder-attribute or programmatic registration examples must identify
that purpose explicitly. Generated messages are `AiMailDraft` instances
extending `AiMail`; only drafts expose setters, attachments and delivery
scheduling. One production class, interface or enum per PSR-4 file.

## Processing and preview

`run()` processes registered Sent actions before Inbox actions.
The analyzer independently reads fresh Inbox/Sent correspondence; no baseline
indexing pass is needed. Dry-run invokes handlers and AI, discards staged
contact/document changes and source flags, and saves only recipient-free
preview drafts marked `[DRY RUN]`. Application tools must use staged APIs.
Tests must never call live AI providers or production mailboxes.
