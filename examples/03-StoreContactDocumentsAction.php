<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Contact;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;

// Additional action: copy this file into the actionsDirectory from 01-bootstrap.php.
#[OnMailAction(
    condition: 'The contact supplies PDF documents for filing without asking for a reply.',
    priority: 200,
    scope: 'contact',
    contactFilter: ['automationEnabled' => true],
)]
final class StoreContactDocumentsAction
{
    public function __invoke(AiMail $mail, Contact $contact): MailAction
    {
        $stored = 0;
        foreach ($mail->getAttachments() as $document) {
            if ($document->contentType !== 'application/pdf') {
                continue;
            }
            // Same bytes use the same key. All paths are scoped to this contact's UID.
            $contact->getStorage()->write(
                'documents/' . hash('sha256', $document->rawData) . '.pdf',
                $document->rawData,
            );
            $stored++;
        }

        // complete() commits the staged files and marks the mail as processed.
        // In dry-run no contact files persist; no draft is needed for this action.
        return $stored > 0 ? MailActions::complete() : MailActions::actionRequired();
    }
}
