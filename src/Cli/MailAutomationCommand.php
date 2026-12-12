<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Cli;

use Lack\MailAutomation\MailAutomation;
use Phore\Cli\Annotation\CliParameter;
use Phore\Cli\Annotation\CliScope;
use Phore\Log\Driver\PhoreConsoleLoggerDriver;
use Phore\Log\LogLevelEnum;
use Phore\Log\PhoreLogger;

#[CliScope('mail-automation')]
final class MailAutomationCommand
{
    /**
     * Run the configured mail automation.
     *
     * The bootstrap must return one fully configured MailAutomation instance.
     * Passing a mail ID reprocesses exactly that message without advancing a
     * folder cursor.
     *
     * @param bool $dryRun Run handlers and save recipient-free preview drafts only.
     * @param string|null $mailId Optional phore/mail-client message reference.
     * @param string $bootstrap Bootstrap file returning MailAutomation.
     * @param bool $singleRun Process only the next unblocked message.
     * @param bool $debug Show detailed technical console logs.
     *
     * @example vendor/bin/lack-mail-automation run --dry-run
     * @example vendor/bin/lack-mail-automation run --mail-id '<id>'
     * @see MailAutomation::run()
     * @see MailAutomation::runMail()
     */
    public function run(
        #[CliParameter('dry-run', 'Run handlers and save recipient-free preview drafts')]
        bool $dryRun = false,
        #[CliParameter('mail-id', 'Reprocess exactly one mail-client message ID')]
        ?string $mailId = null,
        #[CliParameter('bootstrap', 'Bootstrap file returning MailAutomation')]
        string $bootstrap = 'automail/bootstrap.php',
        #[CliParameter('single-run', 'Process only the next unblocked message')]
        bool $singleRun = false,
        #[CliParameter('debug', 'Show detailed technical logs')]
        bool $debug = false,
    ): void {
        $started = hrtime(true);
        $this->configureConsole(PhoreLogger::GetInstance(), $debug);
        $automation = $this->loadBootstrap($bootstrap);
        $logger = $automation->logger();
        $this->configureConsole($logger, $debug);
        $mode = $dryRun ? 'dry-run' : 'live';
        $mode .= $mailId !== null ? ' | mail-id' : ($singleRun ? ' | single-run' : '');
        $logger->info('MAIL AUTOMATION | {}', [$mode]);
        $report = $mailId === null
            ? $automation->run(dryRun: $dryRun, singleRun: $singleRun)
            : $automation->runMail($mailId, dryRun: $dryRun);

        $message = sprintf(
            'processed=%d skipped=%d sent=%d errors=%d',
            $report->processed,
            $report->skipped,
            $report->indexedSent,
            count($report->errors()),
        );

        $logger->result('SUMMARY ' . $message, [
            'mailEvent' => 'summary',
            'processed' => $report->processed,
            'previewed' => $report->previewed,
            'unmatched' => $report->unmatched,
            'skipped' => $report->skipped,
            'actionRequired' => $report->actionRequired,
            'draftsCreated' => $report->draftsCreated,
            'indexedSent' => $report->indexedSent,
            'errors' => count($report->errors()),
            'duration' => (hrtime(true) - $started) / 1e9,
        ]);
        if (!$report->successful()) {
            throw new \RuntimeException('Mail automation failed: ' . $message);
        }
    }

    /**
     * Verify the configured resources without processing mail or invoking AI.
     *
     * @param string $bootstrap Bootstrap file returning MailAutomation.
     * @param bool $debug Show detailed technical console logs.
     * @throws \RuntimeException If bootstrap or any required resource check fails.
     * @example vendor/bin/lack-mail-automation check
     * @see MailAutomation::check()
     */
    public function check(
        #[CliParameter('bootstrap', 'Bootstrap file returning MailAutomation')]
        string $bootstrap = 'automail/bootstrap.php',
        #[CliParameter('debug', 'Show detailed technical logs')]
        bool $debug = false,
    ): void {
        $this->configureConsole(PhoreLogger::GetInstance(), $debug);
        $automation = $this->loadBootstrap($bootstrap);
        $this->configureConsole($automation->logger(), $debug);
        $automation->check();
        $automation->logger()->result('CHECK complete; no mail processed');
    }

    private function configureConsole(PhoreLogger $logger, bool $debug): void
    {
        foreach ($logger->getDrivers() as $driver) {
            if ($driver instanceof PhoreConsoleLoggerDriver) {
                $driver->setMinSeverity($debug ? LogLevelEnum::DEBUG : LogLevelEnum::INFO);
                $driver->setFormatter(new MailConsoleFormat($debug));
            }
        }
    }

    /**
     * Load the application bootstrap and validate its contract.
     *
     * @throws \RuntimeException When the file is missing, unreadable or returns
     *     anything other than MailAutomation.
     * @return MailAutomation Fully configured application instance.
     *
     * @example $automation = $this->loadBootstrap('automail/bootstrap.php');
     * @see MailAutomation::fromConfig()
     */
    private function loadBootstrap(string $path): MailAutomation
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(
                'Mail automation bootstrap must be a readable file: ' . $path,
            );
        }

        $automation = require $path;
        if (!$automation instanceof MailAutomation) {
            throw new \RuntimeException(
                'Mail automation bootstrap must return ' . MailAutomation::class . ': ' . $path,
            );
        }

        return $automation;
    }
}
