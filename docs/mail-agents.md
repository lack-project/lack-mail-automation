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

The agent's private workspace and resumable state are keyed by contact UID
and action, not by email address or mail thread. The engine materializes a
temporary workspace from the contact ObjectStore for the Harness filesystem;
only changed objects are staged. No application workspace path is configured
per action. `$turn->contact->getStorage()` accesses contact documents;
`$turn->workspace` is temporary and must not be used as a persistent path.

`prepareContact(MailAgentTurn $turn)` may update the DTO before the task.
`contactSource()` selects DTO fields for the AI; override to exclude private
review fields. Mail, documents and contact sources are untrusted data.
Skills run without executable permission. Register trusted CallbackTools in
`tools(MailAgentTurn $turn)`. Use `publishArtifact()` for application-generated
attachment bytes; a changed source invalidates the artifact.

| Tool | Effect |
|---|---|
| get_mail_history / get_mail_body / get_attachment | Read observed thread data |
| draft_reply | Stage a threaded reply |
| draft_mail | Stage a new mail to the known sender |
| complete_job | Request application-validated completion |
| no_reply | Finish without a draft |
| manual_review | Flag for human review |

`onCompletion()` validates the result and returns a fixed-recipient
`AiMailDraft`, or null for review. `isReplyToSentArtifact()` requires the
latest actual Sent message with exact artifact bytes. The agent never sends
directly. A draft reservation prevents blind retry after an ambiguous failure.

Technical provider state remains in SQLite. Profile and workflow status
belong in CardDAV. On successful processing contact and workspace changes
commit before mailbox delivery; on manual review, exception before commit
or dry-run they are discarded. Dry-run saves recipient-free preview drafts.
