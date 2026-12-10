<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Cli;

use Phore\AiHarness\Logging\Redactor;
use Phore\Log\Format\PhoreConsoleLogFormat;
use Phore\Log\Format\PhoreLogFormat;
use Phore\Log\LogLevelEnum;
use Phore\Log\LogRecord;

/** CLI presentation only; the original LogRecord stays intact for other drivers. */
final class MailConsoleFormat implements PhoreLogFormat
{
    private const DIVIDER = '------------------------------------------------------------';
    private PhoreConsoleLogFormat $fallback;

    public function __construct(private bool $debug = false, bool $colors = false)
    {
        $this->fallback = new PhoreConsoleLogFormat($colors);
    }

    public function format(LogRecord $record): string
    {
        if (!preg_match('/(?:^|\.)mailAutomation(?:\.|$)/', $record->scope)) {
            return $this->fallback->format($record);
        }

        $context = $record->context;
        switch ($context['mailEvent'] ?? null) {
            case 'start':
                $output = [
                    '',
                    self::DIVIDER,
                    sprintf(
                        'MAIL #%03d | %s | %s',
                        $context['mailNumber'],
                        self::line($context['folder']),
                        self::line($context['mailDate']),
                    ),
                    'From:    ' . self::line($context['from']),
                    'Subject: ' . self::line($context['subject']),
                ];
                if ($this->debug) {
                    $output[] = 'ID:      ' . self::line($context['messageId']);
                }
                $output[] = self::DIVIDER;
                return implode(PHP_EOL, $output);
            case 'end':
                return sprintf(
                    '  RESULT  %s | %.2fs',
                    self::line($context['status']),
                    $context['duration'],
                ) . PHP_EOL;
            case 'summary':
                return implode(PHP_EOL, [
                    '',
                    self::DIVIDER,
                    'SUMMARY',
                    sprintf('  Processed:        %d', $context['processed']),
                    sprintf('  Previewed:        %d', $context['previewed']),
                    sprintf('  No match:         %d', $context['unmatched']),
                    sprintf('  Skipped (total):  %d', $context['skipped']),
                    sprintf('  Action required:  %d', $context['actionRequired']),
                    sprintf('  Drafts created:   %d', $context['draftsCreated']),
                    sprintf('  Sent indexed:     %d', $context['indexedSent']),
                    sprintf('  Errors:           %d', $context['errors']),
                    sprintf('  Duration:         %.2fs', $context['duration']),
                ]);
        }

        if ($this->debug) {
            return $this->fallback->format($record);
        }

        $message = self::line($record->interpolatedMessage(3, 240));
        $prefix = preg_match('/(?:^|\.)mailAutomation\.message(?:\.|$)/', $record->scope)
            ? '  ' : '';
        $level = match (true) {
            $record->level->severity() <= LogLevelEnum::ERROR->severity() => 'ERROR: ',
            $record->level === LogLevelEnum::WARNING => 'WARNING: ',
            default => '',
        };
        return $prefix . $level . $message;
    }

    /** Untrusted mail headers must not create fake log lines or terminal controls. */
    private static function line(string $value): string
    {
        $value = Redactor::text($value);
        $value = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', ' ', $value)
            ?? preg_replace('/[\x00-\x1f\x7f]/', ' ', $value)
            ?? '';
        if (function_exists('mb_strimwidth') && preg_match('//u', $value) === 1) {
            return mb_strimwidth($value, 0, 240, '…');
        }
        return strlen($value) > 240 ? substr($value, 0, 237) . '...' : $value;
    }
}
