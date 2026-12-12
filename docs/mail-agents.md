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
contact DTO, current mail and observed Inbox/Sent history. No provider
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
`agent/<caseId>/artifacts/<sha256>`; SQLite holds only artifact metadata
and processing/draft markers. Applications own any temporary rendering files.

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
to the latest indexed Sent message before the current mail with exactly the
current recipient in To, no Cc, and matching artifact bytes. The agent never sends
directly. A draft reservation prevents blind retry after an ambiguous failure.

On successful processing, contact and staged document changes commit before
mailbox delivery. Manual review, an exception before commit or dry-run
discards them. Dry-run saves recipient-free preview drafts. No provider
response IDs or parallel Markdown profile are needed.
