<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Runtime;

use Lack\MailAutomation\Content\AiMailDraft;
use Lack\MailAutomation\DraftSender;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\RunReport;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Attachment;
use Phore\MailClient\Email;
use Phore\MailClient\MailClient;

/** @internal Executes an explicit schedule after contact changes have committed. */
final readonly class MailActionExecutor
{
    public function __construct(private MailClient $client, private ?DraftSender $sender)
    {
    }

    public function hasDelivery(MailAction $actions): bool
    {
        foreach ($actions->items() as $item) {
            if (in_array($item['type'], [
                'sendMail', 'sendReply', 'sendAiMailDraft', 'saveAiMailDraft',
            ], true)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $actionFolders @return array{Email,bool} Final message and handoff flag. */
    public function execute(
        Email $mail,
        MailAction $actions,
        PhoreLogger $logger,
        RunReport $report,
        bool $dryRun,
        array $actionFolders,
    ): array {
        $current = $mail;
        $reprocess = false;
        foreach ($actions->items() as $item) {
            $type = $item['type'];
            $logger->debug('Execute action {}', [$type]);
            $draft = match ($type) {
                'sendMail' => $item['args'][0],
                'sendReply' => $this->buildReply($current, $item['args']),
                'sendAiMailDraft', 'saveAiMailDraft' => $this->buildAiMailDraft($current, $item['args'][0]),
                default => null,
            };

            // Vorschau erzeugt ausschließlich empfängerlose Entwürfe.
            if ($dryRun) {
                if ($draft !== null) {
                    $this->saveDraft($this->previewDraft($draft), $logger, $report);
                }
                continue;
            }

            // Eine explizite Delivery-Reservierung schützt diese externe Wirkung.
            if ($draft !== null) {
                if ($type === 'saveAiMailDraft' || $this->sender === null) {
                    $this->saveDraft($draft, $logger, $report);
                } else {
                    $this->sender->send($draft);
                    $logger->info('Action     Message sent');
                    if ($type === 'sendReply' || ($type === 'sendAiMailDraft'
                        && $item['args'][0]->mode === AiMailDraft::MODE_REPLY)) {
                        $current = $this->client->markAnswered($current);
                    } elseif ($type === 'sendAiMailDraft'
                        && $item['args'][0]->mode === AiMailDraft::MODE_FORWARD) {
                        $current = $this->client->markForwarded($current);
                    }
                }
                continue;
            }

            switch ($type) {
                case 'addFlag':
                case 'removeFlag':
                    $flag = $item['args'][0];
                    $reserved = array_replace(
                        MailAutomation::DEFAULT_AUTOMATION_FLAGS,
                        $this->client->automationFlags(),
                    );
                    if (in_array($flag, $reserved, true)) {
                        throw new \InvalidArgumentException('Flag is reserved by the automation engine: ' . $flag);
                    }
                    $current = $type === 'addFlag'
                        ? $this->client->addFlag($current, $flag)
                        : $this->client->removeFlag($current, $flag);
                    break;
                case 'moveTo':
                case 'moveToRaw':
                    [$target, $handoff] = $item['args'];
                    if ($type === 'moveTo') {
                        $target = $this->client->managedFolder($target);
                    }
                    if ($handoff && !in_array($target, $actionFolders, true)) {
                        throw new \RuntimeException('Reprocess target has no registered automation chain: ' . $target);
                    }
                    $current = $this->client->moveTo($current, $target);
                    $reprocess = (bool) $handoff;
                    break;
                default:
                    throw new \LogicException('Unknown mail action: ' . $type);
            }
        }
        return [$current, $reprocess];
    }

    private function buildReply(Email $mail, array $args): Email
    {
        $reply = $this->client->reply($mail, $args[0]);
        foreach ($args[1] ?? [] as $attachment) {
            $reply = $reply->attach($attachment);
        }
        return $reply;
    }

    private function previewDraft(Email $draft): Email
    {
        $recipients = [];
        foreach (['To' => $draft->to(), 'Cc' => $draft->cc(), 'Bcc' => $draft->bcc()] as $field => $addresses) {
            $recipients[] = $field . ': ' . implode(', ', array_map(
                static fn ($address): string => $address->getAddress(), $addresses,
            ));
        }
        $preview = (new Email(subject: '[DRY RUN] ' . $draft->subject()))
            ->withSignature(false)
            ->withMarkdown("**DRY RUN - NICHT SENDEN**\n\n"
                . implode("\n\n", $recipients) . "\n\n---\n\n" . $draft->body()->markdown());
        foreach ($draft->attachments() as $attachment) {
            $preview = $preview->attach($attachment);
        }
        return $preview;
    }

    private function saveDraft(Email $draft, PhoreLogger $logger, RunReport $report): void
    {
        $this->client->saveDraft($draft);
        $report->draftsCreated++;
        $attachments = array_map(static fn ($attachment): string => $attachment->filename(), $draft->attachments());
        $logger->info('Action     Draft saved{}', [
            $attachments === [] ? '' : ' + ' . implode(', ', $attachments),
        ]);
    }

    private function buildAiMailDraft(Email $current, AiMailDraft $draft): Email
    {
        if ($draft->mode === AiMailDraft::MODE_REPLY) {
            $outgoing = $this->client->reply($current, $draft->getContent());
        } else {
            $recipient = $draft->recipient();
            $subject = $draft->draftSubject;
            if ($recipient === null || $recipient === [] || $subject === null || trim($subject) === '') {
                throw new \InvalidArgumentException('New and forwarded AI mail drafts require recipient and subject.');
            }
            $outgoing = (new Email(to: $recipient, subject: $subject))
                ->withMarkdown($draft->getContent());
        }
        foreach ($draft->draftAttachments() as $attachment) {
            if ($attachment->fileName === null) {
                throw new \InvalidArgumentException('AI mail draft attachment requires a filename.');
            }
            $outgoing = $outgoing->attach(Attachment::fromBytes(
                $attachment->fileName, $attachment->contentType, $attachment->rawData,
            ));
        }
        return $outgoing;
    }
}
