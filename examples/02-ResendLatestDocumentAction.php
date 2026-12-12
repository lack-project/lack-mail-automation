<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Content\AiMailDraft;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;

// Additional action: copy this file into the actionsDirectory from 01-bootstrap.php.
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
        $replyTo = array_map(
            static fn ($address): string => strtolower($address->getAddress()),
            $mail->getOriginalMail()->replyTo(),
        );
        if (count($mail->from) !== 1
            || ($replyTo !== [] && $replyTo !== [strtolower($mail->from[0])])) {
            return MailActions::actionRequired();
        }

        // History is chronological and freshly read from IMAP, including other subjects.
        // Drafts never count as sent documents.
        foreach (array_reverse($mail->getHistory()) as $previous) {
            if ($previous->direction !== 'outgoing') {
                continue;
            }
            $attachmentIds = array_column($previous->attachments, 'id');
            foreach ($mail->getConversationAttachments() as $document) {
                if ($document->contentType === 'application/pdf'
                    && in_array($document->getId(), $attachmentIds, true)) {
                    return (new AiMailDraft(
                        source: $mail,
                        markdown: 'Hier ist das zuletzt versendete PDF noch einmal.',
                        mode: AiMailDraft::MODE_REPLY,
                    ))->attach($document)->draft();
                }
            }
        }

        // There is no actual sent PDF to copy; ask a human instead of generating one.
        return MailActions::actionRequired();
    }
}
