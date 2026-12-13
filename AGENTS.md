# Project Instructions

## Application flow

Normal applications return one `MailAutomation::fromConfig(new
MailAutomationConfig(...))` from their bootstrap. The package CLI owns
connection, locking, resource checks and action discovery. Actions use
public methods with `#[OnMailAction(..., folder: ...)]`. Put cooperating
objects in one registration call so they share a choice set. Do not add a
forwarding folder wrapper just to reach the matcher.

CardDAV is authoritative for contacts and workflow data. Expose current direct correspondence through scoped Mailbox tools using
verified addresses. Read headers first and full text in bounded pages on demand;
retain quotes/forwards and make unread remainders explicit. Never add SQL mail copies, saved history cursors, thread stores,
analysis caches or persisted provider sessions. ObjectStore contains contact
documents, small agent artifact manifests and unfinished delivery markers.
Keep semantic routing separate from processing flags and delivery safety.

## Examples and structure

Use `examples/01-bootstrap.php` and `docs/direct-mail-actions.md` for the
normal flow. Additional examples answer one specific application question
and use real public APIs. Action filenames must match `*Action.php` when
copied into the configured discovery directory.

Legacy folder-attribute or programmatic registration examples must identify
that purpose explicitly. `AiMail` is a source reference using `AiContextTrait`. Generated messages are
`AiMailDraft` content; only drafts expose setters, attachments and delivery
scheduling. One production class, interface or enum per PSR-4 file.

## Processing and preview

`run()` processes registered Sent actions before Inbox actions.
No analyzer, eager history or baseline indexing pass is needed. Mailbox/Contact
Toolsets enforce immutable scope per turn. Composition stages one intent; Dry-run invokes handlers and AI, discards staged
contact/document changes and source flags, and saves only recipient-free
preview drafts marked `[DRY RUN]`. Application tools must use staged APIs.
Tests must never call live AI providers or production mailboxes.
