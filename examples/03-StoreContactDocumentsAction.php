<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;

// Copy into the actionsDirectory configured by 01-bootstrap.php.
#[OnMailAction(
    condition: 'The contact supplies PDF documents for filing without asking for a reply.',
    priority: 200,
    scope: 'contact',
    contactFilter: ['automationEnabled' => true],
)]
final class StoreContactDocumentsAction
{
    public function __invoke(AiMail $mail): MailAction
    {
        $message = $mail->mailbox->inspect($mail->getId());
        $stored = 0;
        foreach ($message['attachments'] as $attachment) {
            if ($attachment['mediaType'] !== 'application/pdf') {
                continue;
            }
            // LACK stages selected bytes in ContactStorage under documents/<hash>-<filename>.
            $mail->mailbox->extractAttachment($mail->getId(), $attachment['id']);
            $stored++;
        }

        // complete() commits staged files; dry-run discards them.
        return $stored > 0 ? MailActions::complete() : MailActions::actionRequired();
    }
}
