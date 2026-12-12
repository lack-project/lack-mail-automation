# LACK Mail Automation

AI-native mailbox automation with CardDAV contacts, contact-scoped ObjectStore
and IMAP Inbox/Sent/Drafts using `phore/ai-harness` and `phore/mail-client`.

## Start

Configure an HTTPS CardDAV address book and private persistent ObjectStore.
Return a `MailAutomation` instance from
[automail/bootstrap.php](examples/01-bootstrap.php), register actions and run:

```bash
vendor/bin/lack-mail-automation check
vendor/bin/lack-mail-automation run --dry-run --single-run
```

Preview executes actions and AI. Generated mail is saved in IMAP Drafts with
`[DRY RUN]`, no To/Cc/Bcc, and the intended recipients in the body. No SMTP,
source flags, cursor, contact or document changes persist.

Every run checks required resources before AI processing; `check` performs only
those checks. CardDAV must report an address book and authenticated DAV
`read`, `write-content` and `bind` privileges (or their aggregates). Missing
privilege information fails with a configuration error. The check issues only
PROPFIND/REPORT, never a test contact. Individual contact ACLs and ETags are
still enforced by the actual write.

SQLite verifies a write/read inside a rolled-back savepoint. ObjectStore
writes, reads and removes one random technical object outside `contacts/` and
checks listing support. IMAP checks readable configured source folders and
Drafts, without flags or cursor changes. The current mail-client API cannot
verify IMAP APPEND/STORE permissions; actual operations remain authoritative.

## Actions and contacts

| API | Purpose |
|---|---|
| `CardDavContactStore` | HTTPS address book, credentials, DTO class and ObjectStore |
| `Contact::getData()` | Typed mutable DTO, automatically committed on success |
| `Contact::getStorage()` | Scoped `files()`, `exists()`, `read()`, `write()`, `delete()` |
| `MailContext::createContact($email, $name)` | Stage/find and associate a contact |
| `#[OnMailAction(scope: ...)]` | mail = all, contact = resolved, unknown = no contact |
| `contactFilter` | Strict DTO property filters before AI |
| `priority` | Highest priority evaluated first |
| `MailActions::pass()` | Continue to the next eligible action |

```php
#[OnMailAction(
    condition: 'The current mail answers our initial enquiry.',
    priority: 50,
    scope: 'contact',
    contactFilter: ['automationEnabled' => true, 'status' => 'initial-contact'],
)]
final class ReplyAction
{
    public function __invoke(AiMail $mail, Contact $contact): MailAction
    {
        $contact->getData()->status = 'reply-received';
        return $mail->ai_reply('Thank the applicant and ask for missing details.')->draft();
    }
}
```

Inject `AiMail`, `MailContext`, `Contact`, a configured `ContactData` subclass
or `Contacts` by parameter type. The engine resolves the contact first, then
loads observed Inbox/Sent correspondence for its currently verified email
addresses, including other threads. Unknown senders retain reference-based
thread context. Known-contact history includes only correspondence whose visible
From/To/Cc addresses belong to the mailbox or that contact. Bcc is not part of
this history selection. Missing referenced messages or unreadable historical
attachments block routing;
no facts are silently reconstructed. Only one terminal action handles a mail;
`pass()` allows subsequent actions to use the staged contact.

Standard vCard fields include name, email addresses, phone, birthday, address,
categories and PHOTO. Edit status and automation through categories:

- `lack:automation`: present = enabled; absent = disabled (default).
- `lack:status:lead`: one application status.
- `lack:agent:recruiting`: one application agent.

Extend `ContactData` with initialized typed public properties and PHPDoc.
Other fields use individual `X-LACK-*` properties (scalar, backed enum or
JSON array). The client must preserve custom fields. Unrelated vCard
properties are preserved; updates use ETags.

Files use `contacts/uid-<sha256(uid)>/` within the private ObjectStore,
never a file inventory in the vCard. The filesystem driver requires an
existing private root; the bootstrap example creates it lazily. The driver
must support recursive `walk()`; the current Phore S3 driver does not.

## CLI

| Command | Effect |
|---|---|
| `check` | Verify configured resources without AI or mail processing |
| `run` | Check resources, then Sent, Inbox and additional action folders |
| `run --dry-run` | Full preview; recipient-free drafts only |
| `run --single-run` | Next unblocked message, including no match |
| `run --mail-id '<id>'` | Retry one message without cursor advance |
| `run --debug` | Technical logging |

Use the prefix `vendor/bin/lack-mail-automation` for every command.
SQLite contains cursor, analysis cache and technical conversation state.
Use a fresh database and contact store for this breaking change.
IMAP remains authoritative for observed mail and Sent evidence. Contact context
uses messages already indexed by this automation; a fresh installation must
complete its initial mailbox sync before the retained, indexed older
correspondence is available.

## Details

- [Bootstrap](examples/01-bootstrap.php)
- [Initial contact](examples/actions/InitialContactAction.php)
- [Contact reply](examples/actions/ReplyAction.php)
- [Action and Harness options](docs/direct-mail-actions.md)
- [Contact Mail Agents](docs/mail-agents.md)

`ThreadContactPolicy::Review` (default) requires manual review for unknown
senders linked by reply headers. `Auto` explicitly permits adding aliases;
headers alone do not prove identity. `Disabled` matches only known addresses.
Conflicting contacts are never silently merged.

Each agent turn starts with current contact data and actual mail sources.
No provider session is resumed and no local workspace is mirrored. Generated
artifacts use explicit source versions and immutable contact-storage bytes.

CardDAV, ObjectStore and IMAP/SMTP cannot share a transaction. The engine
validates and commits staged contact data before delivery. Reconcile ambiguous
failures manually rather than blindly retrying. Actions and plugins must use
the staged APIs; arbitrary application I/O is outside dry-run guarantees.
