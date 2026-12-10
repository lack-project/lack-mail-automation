# Lack Mail Automation

AI-native mailbox automation using `phore/mail-client` and
`phore/ai-harness` (`dev-main`, GPT-5.4 or newer).

## Bootstrap

Return one `MailAutomation` instance from `automail/bootstrap.php`:

```php
<?php

use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\MailAutomationConfig;

return MailAutomation::fromConfig(new MailAutomationConfig(
    mailbox: dirname(__DIR__) . '/mailclient.yaml',
    actionsDirectory: __DIR__ . '/actions',
));
```

Configure folders and the `processed`, `error` and `actionRequired` flags in
the mailbox YAML/JSON. The library owns connection, storage, locking, sync,
analysis and action discovery.

## CLI

| Command | Effect |
|---|---|
| `vendor/bin/lack-mail-automation run` | Scan Sent, Inbox, then additional action folders |
| `vendor/bin/lack-mail-automation run --dry-run` | Analyze/select without executing handlers or delivery |
| `vendor/bin/lack-mail-automation run --single-run` | Process only the next unblocked message, then stop |
| `vendor/bin/lack-mail-automation run --mail-id '<id>'` | Retry one message without advancing a folder cursor |

Combine `--single-run` with `--dry-run` to preview one message. Sent history
indexing without automation still runs first; an unmatched message counts as
one attempt. A normal single run saves its cursor before stopping.

Console output is grouped by mail with a header, selected action, loaded
skills, tool names, draft results and duration. Already blocked messages and
Sent indexing without actions remain in sync diagnostics. `--debug` shows
technical details and full message IDs. The CLI only changes console drivers;
other structured log drivers retain the full context. Explicit Harness
`debug_log` configuration takes precedence over the default log adapter.
Dry-run previews routing, not actual skill or tool execution by business handlers.

Override the default bootstrap with `--bootstrap`.

## Actions

Register public methods or invokable classes using `#[OnMailAction]`.
The condition defines the complete semantic rule; higher priority breaks ties
between equally valid matches. Unmatched or ambiguous mail is not routed.

- [Bootstrap](examples/01-bootstrap.php)
- [Initial contact](examples/actions/InitialContactAction.php)
- [Reply requesting missing CV data](examples/actions/ReplyAction.php)
- [Application flow and AI options](docs/direct-mail-actions.md)

## AI content

`AiMail` extends Harness `AiContent`: use `ai_text()`, `ai_struct()`,
`ai_choice()` or `ai_query_content()` on the bound conversation. Use
`PromptFile` for trusted application prompts; mail and attachments are data,
not instructions.

| Method | Result |
|---|---|
| `ai_mail()`, `ai_reply()`, `ai_forward()` | Generate an `AiMailDraft` |
| `setRecipient()`, `setSubject()`, `setText()`, `attach()` | Return an updated draft |
| `draft()`, `send()` | Schedule saving or delivery |

Replies derive recipient and subject from the source mail to preserve
threading. An unanswerable draft requires manual review; generation alone
does not send mail.

## Stateful Mail Agents

Use `MailAgentAction` for a recurring dialog with case-local skills, tools,
workspace and resumable AI state. See [Mail Agents](docs/mail-agents.md).
