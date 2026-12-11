<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\Contact;
use Phore\AiHarness\PromptType\PromptFile;

#[OnMailAction(
    condition: 'This is the first applicant reply and important CV information is still missing.',
    priority: 50,
    scope: 'contact',
    contactFilter: ['automationEnabled' => true, 'status' => 'initial-contact'],
)]
final class ReplyAction
{
    public function __invoke(AiMail $mail, Contact $contact): MailAction
    {
        $contact->getData()->status = 'reply-received';
        return $mail->ai_reply(
            new PromptFile(__DIR__ . '/../prompts/01-reply.md'),
        )->draft();
    }
}
