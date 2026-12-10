<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Analysis;

use Phore\AiHarness\Logging\LogEvent;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\Log\PhoreLogger;

/** Translate Harness diagnostics into the current message's structured log scope. */
final class HarnessLogAdapter implements LoggerInterface
{
    public function __construct(private PhoreLogger $logger)
    {
    }

    public function log(LogEvent $event): void
    {
        $log = $this->logger->withContext([
            'aiRunId' => $event->runId,
            'aiModel' => $event->model,
        ]);
        $context = $event->context;

        // Only metadata is forwarded. Mail text, tool arguments and tool results
        // may contain confidential data even after credential redaction.
        switch ($event->type) {
            case 'skill_loaded':
                if (isset($context['skill']) && is_string($context['skill'])
                    && ($context['status'] ?? 'ok') === 'ok') {
                    $log->info('Skill      {}', [$context['skill']]);
                }
                foreach ($context['entries'] ?? [] as $entry) {
                    if (($entry['status'] ?? null) === 'ok' && isset($entry['skill'])) {
                        $log->info('Skill      {}', [$entry['skill']]);
                    }
                }
                if (($context['status'] ?? 'ok') !== 'ok') {
                    $log->warning('Skill load failed');
                }
                return;
            case 'tool_start':
                $log->info('Tool       {}', [$context['tool'] ?? 'unknown']);
                return;
            case 'tool_end':
                if (($context['status'] ?? 'ok') !== 'ok') {
                    $log->warning('Tool {} ended with status {}', [
                        $context['tool'] ?? 'unknown', $context['status'],
                    ]);
                } else {
                    $log->debug('Tool {} completed', [$context['tool'] ?? 'unknown']);
                }
                return;
            case 'stats':
                $stats = $event->statistics;
                if ($stats !== null) {
                    $log->debug('AI run {}: {} requests, {} tools, {} tokens, {:dec=2}s', [
                        $stats->status, $stats->requests, $stats->tool_calls,
                        $stats->tokens_total, $stats->duration_total,
                    ]);
                }
                return;
            case 'text_delta':
            case 'response_end':
                return;
            default:
                if ($event->level === 'warning' || $event->level === 'error') {
                    $log->warning('AI event {}: {}', [$event->type, $event->message]);
                } else {
                    $log->debug('AI event {}', [$event->type]);
                }
        }
    }
}
