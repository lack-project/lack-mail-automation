<?php

declare(strict_types=1);

use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;
use Lack\MailAutomation\MailContext;
use Phore\AiHarness\PromptType\PromptFile;

#[OnMailAction(
    condition: 'A new direct applicant inquiry from a single sender, not a forwarded lead.',
    priority: 100,
    scope: 'unknown',
)]
final class InitialContactAction
{
    public function __invoke(AiMail $mail, MailContext $context): MailAction
    {
        $replyTo = array_map(
            static fn ($address): string => strtolower($address->getAddress()),
            $mail->getOriginalMail()->replyTo(),
        );
        if (count($mail->from) !== 1
            || ($replyTo !== [] && $replyTo !== [strtolower($mail->from[0])])) {
            return MailActions::actionRequired();
        }
        $contact = $context->createContact(strtolower($mail->from[0]));
        $data = $contact->getData();
        $data->automationEnabled = true;
        $data->status = 'initial-contact';
        return $mail->ai_reply(new PromptFile(__DIR__ . '/../prompts/01-initial-contact.md'))->draft();
    }
}
