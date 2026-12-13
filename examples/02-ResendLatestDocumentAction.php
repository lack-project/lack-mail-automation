<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Content\AiMailDraft;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;
use Phore\MailClient\MailboxFolder;

// Copy into the actionsDirectory configured by 01-bootstrap.php.
#[OnMailAction(
    condition: 'The contact explicitly asks for a copy of the most recent PDF we sent them.',
    priority: 200,
    scope: 'contact',
    contactFilter: ['automationEnabled' => true],
)]
final class ResendLatestDocumentAction
{
    public function __invoke(AiMail $mail): MailAction
    {
        if (count($mail->from) !== 1
            || ($mail->replyTo !== [] && $mail->replyTo !== $mail->from)) {
            return MailActions::actionRequired();
        }

        // Search all matching header pages; fetch only the selected PDF afterwards.
        $latest = null;
        $cursor = '';
        do {
            $page = $mail->mailbox->search(
                folder: $mail->context->client->folder(MailboxFolder::Sent),
                from: [$mail->context->client->fromAddress()->getAddress()],
                recipients: $mail->from,
                cursor: $cursor,
            );
            foreach ($page['messages'] as $message) {
                $pdfs = array_values(array_filter(
                    $message['attachments'],
                    static fn (array $attachment): bool => $attachment['mediaType'] === 'application/pdf',
                ));
                if ($pdfs === []) {
                    continue;
                }
                if ($message['date'] === null || count($pdfs) !== 1) {
                    return MailActions::actionRequired();
                }
                $date = new DateTimeImmutable($message['date']);
                if ($latest === null || $date > $latest['date']) {
                    $latest = ['date' => $date, 'message' => $message['id'], 'attachment' => $pdfs[0]['id']];
                } elseif ($date == $latest['date']) {
                    return MailActions::actionRequired();
                }
            }
            $cursor = $page['nextCursor'] ?? '';
        } while ($page['hasMore']);
        if ($latest === null) {
            return MailActions::actionRequired();
        }

        $resource = $mail->mailbox->extractAttachment($latest['message'], $latest['attachment']);
        return (new AiMailDraft(
            source: $mail,
            markdown: 'Hier ist das zuletzt versendete PDF noch einmal.',
            mode: AiMailDraft::MODE_REPLY,
        ))->attach($mail->extractedDocument($resource['resource']['resourceId']))->draft();
    }
}
