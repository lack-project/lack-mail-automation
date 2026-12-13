# Mail automation application flow

## 1. Bootstrap

Return the instance from [01-bootstrap.php](../examples/01-bootstrap.php).
Configure mailbox folders and automation flags in the mailbox YAML/JSON.
CardDAV and private ObjectStore are mandatory in the standard bootstrap.

Optional: set Harness options in `MailAutomationConfig(aiOptions: [...])`.
For example, `['model' => 'gpt-5.4-mini', 'max_output_tokens' => 4096]`.

| Option | Purpose |
|---|---|
| `client`, `model`, `reasoning` | Provider, model (GPT-5.4+), reasoning config |
| `timeout`, `connect_timeout` | Positive timeouts in seconds |
| `debug_log` | Harness debug logging |
| `max_output_tokens` | Positive output token limit |
| `max_callback_rounds` | Positive callback round limit or null |
| `compaction_threshold` | Positive token threshold or null to disable |

Omit options to use Harness defaults. Debug traces may contain sensitive
information; enable them only in an authorized environment.

## 2. Run

```bash
vendor/bin/lack-mail-automation run
```

`--dry-run` runs handlers and AI. Only recipient-free IMAP Drafts with
`[DRY RUN]` persist; contact and object changes are discarded.
`--mail-id '<id>'` explicitly retries one message, ignoring its status flags.
Pending deliveries still block. The library owns connection, locking and flags;
the AI retrieves current correspondence through policy-scoped mailbox tools.

## 3. Add actions

Concrete `*Action.php` classes under `actionsDirectory` with
`#[OnMailAction]` are discovered recursively. No parallel registry.
Put the complete semantic routing condition in the attribute. Higher priority
groups are evaluated first. `scope` and `contactFilter` are evaluated in PHP
before AI; an action can return `MailActions::pass()` to continue.

See [initial contact](../examples/actions/InitialContactAction.php),
[reply](../examples/actions/ReplyAction.php),
[actual Sent document](../examples/02-ResendLatestDocumentAction.php) and
[contact documents](../examples/03-StoreContactDocumentsAction.php).

## 4. Prompts and context

- `PromptFile`: application-owned Markdown prompt. Frontmatter supports
  `description`, `extends`, `references` and `requires_aliases`.
- `DeveloperPrompt`: persistent trusted rules. `AiInstruction`: compact
  trusted dynamic values only; sent with each request.
- `AiContent` / `FilePrompt`: source material, untrusted by default.
- `AiMail`: source IMAP ID, contact UID and scoped mailbox/CardDAV tools.
  No conversation alias, body excerpts or eager attachment sources are injected.

Use `AiMail::ai_*` with application instructions. The model calls
`mailbox_search`, `mailbox_open` and `carddav_read` for evidence. Quotes remain
in the paginated text. An unread remainder is not evidence that data is absent.
Use `$mail->contactTools(fn () => $dto->publicProfile())` and pass it as
`addressBook:` to `newAgentContext()` for a restricted application projection. A generated draft is not sent until its scheduled
`send()` action executes. Use `draft()` to schedule saving without sending.
