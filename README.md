# LACK Mail Automation

Contact-based mail automation with CardDAV, IMAP and a private ObjectStore.

## Start

1. Configure [mailbox.yml](examples/mailbox.yml) and the CardDAV URL in
   [01-bootstrap.php](examples/01-bootstrap.php). The CardDAV username is
   URL userinfo; percent-encode special characters such as `%40` for an
   email username. The password comes from `passwordFile`.
2. Provide the IMAP secret at `/var/run/secrets/EXAMPLE_MAIL_PASSWORD`
   and the CardDAV password at `/run/secrets/carddav_password`.
3. Create the private object directory, then check and preview:

```bash
mkdir -p examples/var/contacts
chmod 0700 examples/var/contacts
vendor/bin/lack-mail-automation check --bootstrap examples/01-bootstrap.php
vendor/bin/lack-mail-automation run --bootstrap examples/01-bootstrap.php --dry-run --single-run
```

A normal application places its bootstrap at `automail/bootstrap.php`;
then the `--bootstrap` option is unnecessary. The bootstrap returns
`MailAutomation::fromConfig(new MailAutomationConfig(...))`.
The package CLI owns connection, discovery, locking and processing.

Preview invokes handlers and AI. It saves generated mail only as
recipient-free IMAP Drafts with `[DRY RUN]` and the intended recipients in
the body. Contact, document and source-flag changes are discarded.

## Where data lives

| Data | Source of truth |
|---|---|
| Contact identity, verified addresses, profile and workflow status | CardDAV contact UID and typed DTO |
| Incoming and sent correspondence, including attachments | IMAP, retrieved on demand through scoped tools |
| Processing status | IMAP processed/error/action-required flags |
| Contact documents and agent artifact manifests | Private ObjectStore |
| Unfinished external delivery | Small temporary ObjectStore marker |

No SQL connection, saved folder cursor, mail copy, analysis cache or
persistent AI session is required. Each turn starts from the current
contact and current mailbox contents.

## Contact correspondence

The engine finds a contact by the actual sender's address. All current
addresses in that CardDAV entry select its direct Inbox/Sent correspondence,
including unrelated subjects and reply chains. To, Cc and Bcc are considered.
Other participants are excluded; unknown senders receive only the current
mail as context. Reply headers never create contacts or add aliases.

Managed and registered action folders are available to the policy.
Add archives with `MailAutomationConfig(historyFolders: ['Archive'])`.
Drafts and deleted messages are excluded. Each mailbox location keeps its
own ID; archive copies are not silently merged into synthetic messages.
RFC Message-ID, In-Reply-To and References remain ordinary metadata.

The AI initially receives the source IMAP ID, contact UID and task. Tools
provide the evidence:

| Tool | Result |
|---|---|
| `mailbox_search` | Header-only search, with a continuation cursor |
| `mailbox_open` | Full body text including quotes, in bounded pages |
| `mailbox_extract_attachment` | Selected bytes staged under contact `documents/`; returns a resource ID |
| `mailbox_compose` | One recipient-checked draft intent in a MailAgentAction |
| `carddav_search` / `carddav_read` | Exact contact lookup with an explicit field projection |

`mailbox_open` defaults to ten lines and 8 KiB for the complete JSON response.
`nextCursor` continues the same text without removing quotes, forwards or
signatures. `hasMore: false` means the end was reached; a source-work limit
returns an explicit continuation status. Search and opening recheck policy.
Toolset defaults also bound calls, source bytes and selected attachments;
see the [Mailbox tool contract](https://github.com/phore/phore-ai-harness/blob/feat/scoped-mailbox-tools/src/Tools/Mailbox/README.md).

No history, source index or attachment collection is built before routing.
No quote parser, SQL history or provider session is required. Applications
explicitly read selected document resources; PDF/image conversion may need
the complete selected file within its own size limit.

## Actions

| API | Purpose |
|---|---|
| `#[OnMailAction(...)]` | Semantic condition, source folder, priority and contact filter |
| `Contact::getData()` | Mutable typed contact data, committed on successful handling |
| `Contact::getStorage()` | Staged `files/exists/read/write/delete` under the contact UID |
| `MailContext::createContact($email, $name)` | Find/stage an explicitly validated contact and associate it |
| `MailActions::pass()` | Continue to the next eligible action |
| `MailActions::complete()` | Finish without mailbox operations |
| `MailActions::actionRequired()` | Stop for manual review |
| `MailActions::schedule()` | Schedule flags, moves or delivery explicitly |
| `AiMailDraft::draft()/send()` | Schedule a draft or configured delivery |

The registry injects `AiMail`, `MailContext`, `Contact`, `Contacts` or
the configured `ContactData` subclass by parameter type.
`scope: 'contact'` requires a resolved contact; `'unknown'` requires an
unambiguous unknown sender; `'mail'` permits a generic action.
Strict DTO filters run before AI. Highest priority is evaluated first.
After a staged contact or alias change followed by `pass()`, the next
action receives new immutable mailbox/contact policies.

See the small examples in order:

| Example | Demonstrates |
|---|---|
| [01 Bootstrap](examples/01-bootstrap.php) | One runtime with mailbox, CardDAV and ObjectStore |
| [Initial contact](examples/actions/InitialContactAction.php) | Explicitly create a contact and return a draft |
| [Contact reply](examples/actions/ReplyAction.php) | Update a contact DTO and draft a reply |
| [02 Resend document](examples/02-ResendLatestDocumentAction.php) | Reuse exact PDF bytes from actual Sent history |
| [03 Store documents](examples/03-StoreContactDocumentsAction.php) | Save incoming PDFs under the contact UID |

Copy either additional Action file into the configured actions directory;
its filename matches the default `*Action.php` pattern.
Low-level integrations may register deterministic rules directly with
`register()`. An unmatched low-level rule leaves the source unprocessed
and therefore eligible on the next run. The standard semantic bootstrap
flags unmatched mail for review by default.

## Contacts and documents

Standard vCard fields include name, email addresses, phone, birthday,
address, categories and PHOTO. Workflow categories are
`lack:automation`, `lack:status:<id>` and `lack:agent:<id>`.
Automation is disabled by default.

Extend `ContactData` with initialized typed public properties.
Additional fields map to individual `X-LACK-*` properties; the address-book
client must preserve them. Unrelated vCard properties remain intact.
Updates use ETags to detect concurrent changes.

Documents use `contacts/uid-<sha256(uid)>/` in the existing ObjectStore;
their inventory is not duplicated in the vCard. The backend must support
recursive `walk()`; the current Phore S3 driver does not.

## Startup and delivery

Every run checks CardDAV access, reported read/update/create privileges,
DTO mapping, ObjectStore reads/writes and required IMAP folders before AI.
The standalone `check` command performs only these checks.
CardDAV must report `current-user-privilege-set`; absent privilege
information fails visibly. Checks never create a test contact.
ObjectStore probes are removed after readback.

IMAP checks use EXAMINE and reported rights without fetching message bodies.
Denied required APPEND/flag rights stop startup. Unknown rights are logged
explicitly and remain subject to the actual write operation. Provision missing
managed folders explicitly with `MailClient::provisionManagedFolders()` during
setup; neither construction nor the resource check creates folders.

CardDAV, ObjectStore and IMAP/SMTP cannot share a transaction.
Before contact commit and external delivery, the engine writes a small
`automation/<account-hash>/delivery/<message-hash>.json` reservation.
It contains a source reference and start time, never mail content.
After delivery and successful source flagging, or an explicit successful
folder handoff, the marker is removed.

A remaining marker blocks all retries, including `runMail()`.
Inspect Drafts/Sent and committed contact changes, reconcile the outcome,
then remove the named ObjectStore marker before retrying. The engine never
guesses whether an interrupted external delivery succeeded.
Combining delivery with a move requires an RFC Message-ID, because a move
changes the fallback IMAP reference.

All workers of one mailbox must share the same ObjectStore and lock file.
Application tools must use the staged contact APIs; arbitrary application
I/O is outside preview guarantees.

## CLI

| Command | Effect |
|---|---|
| `check` | Check resources without AI or mail processing |
| `run` | Process unblocked mail in registered folders, Sent before Inbox |
| `run --dry-run` | Run handlers and create recipient-free preview drafts |
| `run --single-run` | Stop after the next unblocked message, including no match |
| `run --mail-id '<id>'` | Explicitly retry one source, ignoring its status flags |
| `run --debug` | Show technical logging |

Prefix commands with `vendor/bin/lack-mail-automation`.
A successful explicit retry clears stale error/review flags. Retrying an
already completed source can intentionally create another draft; ordinary
runs respect its processed flag. Pending delivery markers always block.

## Updating an existing installation

This is a breaking simplification. Remove the SQLite/PDO setup,
`ThreadContactPolicy` and `ScheduledMailActions` usage. Use
`MailActions::schedule()->moveTo(...)` instead of static move factories.
Use `Contact::getData()` for profile fields and `getStorage()` for files.
Replace history preparation and `getHistory()/loadPrevious()` with
`$mail->mailbox->search()/open()/extractAttachment()`. `MailAnalyzer` and
`MailSummary` are removed. `AiMail` uses `AiContextTrait` and represents a
mailbox reference; it is no longer an eagerly loaded `AiContent`. Generated
`AiMailDraft` remains content and exposes explicit `draft()/send()` scheduling.

Existing databases are neither read nor deleted. Verify contact data and
documents in their authoritative stores before separately removing an old
database. No mailbox or address-book migration is required.

- [Action and Harness options](docs/direct-mail-actions.md)
- [Contact Mail Agents](docs/mail-agents.md)
