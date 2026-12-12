# Contact Mail Agents

Use the normal action registry:

```php
#[OnMailAction(
    id: 'support',
    condition: 'The current mail belongs to a customer support dialog.',
    scope: 'contact',
    contactFilter: ['automationEnabled' => true, 'assignedAgent' => 'support'],
    skillsDirectory: __DIR__ . '/skills',
)]
final class SupportAction extends MailAgentAction
{
    protected function instructions(): string
    {
        return 'Resolve the support request using the configured skills.';
    }
}
```

Each incoming message starts a fresh Harness context with the current
contact DTO, current mail and freshly read Inbox/Sent history. No provider
conversation is resumed, and no agent workspace is mirrored. Profile and
workflow status belong in CardDAV; documents belong in
`$turn->contact->getStorage()`.

`prepareContact(MailAgentTurn $turn)` updates the DTO before the task.
`contactSource()` selects the DTO fields shown to the model; override it
to exclude private review fields. Mail, documents and contact sources are
untrusted data. Skills have no executable permission. Register trusted
CallbackTools in `tools(MailAgentTurn $turn)`.

## Generated attachments

Application tools render documents and call `publishArtifact()`.
The engine stages their bytes directly in contact storage under
`agent/<caseId>/artifacts/<sha256>`. The adjacent `state.json` contains only
artifact metadata and completed artifact hashes. Applications own temporary
rendering files. Mail bodies, thread indexes and AI analyses are never stored.

| API | Effect |
|---|---|
| `publishArtifact($name, $bytes, $mediaType, $sourceVersion)` | Stage immutable bytes and an optional application-defined source version |
| `artifact($name, $sourceVersion)` | Read exact bytes; reject another source version |
| `forgetArtifact($name)` | Remove the artifact from this turn's attachment choices; retain stored bytes |

Use a deterministic hash of the source data as the version. In
`prepareContact()`, check saved artifacts against the updated DTO and call
`forgetArtifact()` when an artifact is stale. Do this before the model can
stage a draft. The library does not infer a source version from arbitrary DTOs.

## Outcomes

| Tool | Effect |
|---|---|
| get_mail_history / get_mail_body / get_attachment | Read observed mail data |
| draft_reply | Stage a threaded reply |
| draft_mail | Stage a new mail to the known sender |
| complete_job | Request application-validated completion |
| no_reply | Finish without a draft |
| manual_review | Flag for human review |

`onCompletion()` validates the result and returns a fixed-recipient
`AiMailDraft`, or null for review. `isReplyToSentArtifact()` requires a reply
to the latest actual Sent message before the current mail with exactly the
current recipient in To, no Cc/Bcc, and matching artifact bytes. The agent never sends
directly. The engine reserves delivery before committing contact changes or
saving a draft. A remaining reservation blocks retries until Drafts/Sent have
been reconciled manually; there is no automatic replay.

On successful processing, contact and staged document changes commit before
mailbox delivery. Manual review, an exception before commit or dry-run
discards them. Dry-run saves recipient-free preview drafts. The reservation
is removed after the processed IMAP flag or an explicit folder handoff succeeds.
A normal completed
run leaves no delivery journal entry; the mailbox flag is authoritative.

## Focused examples

Start with [the bootstrap](../examples/01-bootstrap.php) and its
[mailbox configuration](../examples/mailbox.yml). Create the private
`examples/var/contacts` directory with mode `0700`. Put the IMAP password in
`/var/run/secrets/EXAMPLE_MAIL_PASSWORD` and the CardDAV password in the file
named by `passwordFile`; set the hosts and usernames in the examples first.
The CardDAV username is part of the HTTPS URL. Percent-encode special
characters in that username; never put the password in the URL.

These are additional action files. Copy a chosen file into the configured
`actionsDirectory`; the CLI discovers its `OnMailAction` automatically.
They do not require a separate bootstrap or agent subclass.

| Example | Result |
|---|---|
| [02: resend latest document](../examples/02-ResendLatestDocumentAction.php) | Draft with the exact latest PDF actually sent to this contact |
| [03: store contact documents](../examples/03-StoreContactDocumentsAction.php) | Stage incoming PDFs under contact UID; no reply |

Each example uses the configured default contact DTO. No SQL connection,
thread registration or history synchronization is required.
