<?php

declare(strict_types=1);

namespace Crunz\Tests\Unit;

use Crunz\EventRunner;
use Crunz\HttpClient\HttpClientInterface;
use Crunz\Invoker;
use Crunz\Logger\ConsoleLoggerInterface;
use Crunz\Logger\Logger;
use Crunz\Logger\LoggerFactory;
use Crunz\Mailer;
use Crunz\Schedule;
use Crunz\Tests\TestCase\FakeConfiguration;
use Crunz\Tests\TestCase\Logger\SpyPsrLogger;
use Crunz\Tests\TestCase\SpyConsoleOutput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\StoreInterface;

final class EventRunnerTest extends TestCase
{
    /** @test */
    public function url_is_pinged_before(): void
    {
        $url = 'https://ping-befo.re/';
        $output = $this->createMock(OutputInterface::class);

        $eventRunner = $this->createEventRunnerForPing($url);

        $schedule = new Schedule();
        $event = $schedule->run('php -v');
        $event->pingBefore($url);

        $eventRunner->handle($output, [$schedule]);
    }

    /** @test */
    public function url_is_pinged_after(): void
    {
        $url = 'https://ping-aft.er/';
        $output = $this->createMock(OutputInterface::class);

        $eventRunner = $this->createEventRunnerForPing($url);

        $schedule = new Schedule();
        $event = $schedule->run('php -v');
        $event->thenPing($url);

        $eventRunner->handle($output, [$schedule]);
    }

    public function test_realtime_output_is_streamed_raw_and_once(): void
    {
        // Output contains a Symfony style tag. The realtime path writes raw, so
        // the tag survives verbatim; the end-of-job display() path runs through
        // the output formatter, which would strip the tag. Asserting the literal
        // tag survives proves the realtime path produced the output.
        $taskOutput = '<info>RUNNER_REALTIME_MARKER</info>';
        $command = "php -r \"echo '{$taskOutput}';\"";

        $schedule = new Schedule();
        $schedule->run($command)
            ->everyMinute()
        ;

        $output = new BufferedOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(['output_realtime' => true]),
        );

        $eventRunner->handle($output, [$schedule]);

        $captured = $output->fetch();

        // Streamed verbatim (raw), not formatter-stripped.
        self::assertStringContainsString($taskOutput, $captured);
        // Exactly once: the realtime stream replaces the end-of-job console
        // emission, so display() must not also write the same output.
        self::assertSame(
            1,
            \mb_substr_count($captured, 'RUNNER_REALTIME_MARKER'),
            'Realtime output must not be duplicated by the end-of-job emission.'
        );
    }

    public function test_output_is_not_streamed_raw_when_realtime_disabled(): void
    {
        $taskOutput = '<info>RUNNER_BUFFERED_MARKER</info>';
        $command = "php -r \"echo '{$taskOutput}';\"";

        $schedule = new Schedule();
        $schedule->run($command)
            ->everyMinute()
        ;

        $output = new BufferedOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(['output_realtime' => false]),
        );

        $eventRunner->handle($output, [$schedule]);

        $captured = $output->fetch();

        // With realtime off, output still reaches the console once, via the
        // existing end-of-job display() path (which strips the style tag).
        self::assertStringContainsString('RUNNER_BUFFERED_MARKER', $captured);
        self::assertStringNotContainsString($taskOutput, $captured);
        self::assertSame(1, \mb_substr_count($captured, 'RUNNER_BUFFERED_MARKER'));
    }

    public function test_realtime_output_streams_to_global_log_file(): void
    {
        // With log_output enabled, realtime streams the raw output to the global
        // output_log_file as it is produced (replacing the end-of-job framed
        // record), so a file target is written live, not dropped.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_global_');
        self::assertIsString($logFile);

        try {
            $command = "php -r \"echo 'GLOBAL_FILE_OUTPUT';\"";

            $schedule = new Schedule();
            $schedule->run($command)
                ->everyMinute()
            ;

            $psrLogger = new SpyPsrLogger();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => $logFile,
                    ]
                ),
                logger: new Logger($psrLogger),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            // Streamed raw, and the end-of-job record is not logged.
            self::assertSame('GLOBAL_FILE_OUTPUT', \file_get_contents($logFile));
            self::assertSame([], $psrLogger->getLogs());
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_output_streams_to_per_event_log_file(): void
    {
        // With log_output enabled, a task with sendOutputTo()/appendOutputTo()
        // streams its raw output to that dedicated file as it is produced.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_per_event_');
        self::assertIsString($logFile);

        try {
            $command = "php -r \"echo 'PER_EVENT_FILE_OUTPUT';\"";

            $schedule = new Schedule();
            $schedule->run($command)
                ->everyMinute()
                ->appendOutputTo($logFile)
            ;

            $psrLogger = new SpyPsrLogger();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                    ]
                ),
                logger: new Logger($psrLogger),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertSame('PER_EVENT_FILE_OUTPUT', \file_get_contents($logFile));
            self::assertSame([], $psrLogger->getLogs());
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_output_still_sends_email(): void
    {
        $command = "php -r \"echo 'MAIL_BODY';\"";

        $schedule = new Schedule();
        $schedule->run($command)
            ->everyMinute()
        ;

        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())
            ->method('send')
            ->with(self::anything(), self::stringContains('MAIL_BODY'))
        ;

        $eventRunner = new EventRunner(
            new Invoker(),
            new FakeConfiguration(
                [
                    'output_realtime' => true,
                    'email_output' => true,
                ]
            ),
            $mailer,
            $this->createMock(LoggerFactory::class),
            $this->createMock(HttpClientInterface::class),
            $this->createMock(ConsoleLoggerInterface::class)
        );

        $eventRunner->handle(new BufferedOutput(), [$schedule]);
    }

    public function test_realtime_routes_stderr_to_error_stream(): void
    {
        // With a real console output, stdout chunks go to the main stream and
        // stderr chunks to the error stream.
        $command = "php -r \"echo 'OUTCHUNK'; fwrite(STDERR, 'ERRCHUNK');\"";

        $schedule = new Schedule();
        $schedule->run($command)
            ->everyMinute()
        ;

        $output = new SpyConsoleOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(['output_realtime' => true]),
        );

        $eventRunner->handle($output, [$schedule]);

        $stdout = $output->fetch();
        $stderr = $output->fetchErrorOutput();

        self::assertStringContainsString('OUTCHUNK', $stdout);
        self::assertStringNotContainsString('ERRCHUNK', $stdout);
        self::assertStringContainsString('ERRCHUNK', $stderr);
    }

    public function test_realtime_output_does_not_duplicate_failed_task_output(): void
    {
        // A failing task's output already went to the console while it ran, so
        // handleError must not print it again.
        $command = "php -r \"fwrite(STDERR, 'BOOM'); exit(1);\"";

        $schedule = new Schedule();
        $schedule->run($command)
            ->everyMinute()
        ;

        $output = new BufferedOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(
                [
                    'output_realtime' => true,
                    'log_errors' => false,
                ]
            ),
        );

        $eventRunner->handle($output, [$schedule]);

        $captured = $output->fetch();

        self::assertStringContainsString('BOOM', $captured);
        self::assertSame(
            1,
            \mb_substr_count($captured, 'BOOM'),
            'Failed task output must not be duplicated by handleError in realtime mode.'
        );
    }

    public function test_realtime_does_not_write_an_event_file_without_log_output(): void
    {
        // Without log_output, an event's output file gets nothing when the task
        // finishes, so it gets nothing while the task runs either.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_no_log_');
        self::assertIsString($logFile);

        try {
            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'UNLOGGED_OUTPUT';\"")
                ->everyMinute()
                ->appendOutputTo($logFile)
            ;

            $output = new BufferedOutput();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(['output_realtime' => true]),
            );

            $eventRunner->handle($output, [$schedule]);

            self::assertSame('', \file_get_contents($logFile));
            self::assertStringNotContainsString('UNLOGGED_OUTPUT', $output->fetch());
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_send_output_to_replaces_the_file(): void
    {
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_send_');
        self::assertIsString($logFile);

        try {
            \file_put_contents($logFile, 'PREVIOUS_RUN');

            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'CURRENT_RUN';\"")
                ->everyMinute()
                ->sendOutputTo($logFile)
            ;

            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                    ]
                ),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertSame('CURRENT_RUN', \file_get_contents($logFile));
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_keeps_the_error_log_record(): void
    {
        $schedule = new Schedule();
        $schedule->run("php -r \"echo 'LOGGED_FAILURE'; exit(1);\"")
            ->everyMinute()
        ;

        $output = new BufferedOutput();
        $psrLogger = new SpyPsrLogger();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(
                [
                    'output_realtime' => true,
                    'log_errors' => true,
                ]
            ),
            logger: new Logger($psrLogger),
        );

        $eventRunner->handle($output, [$schedule]);

        $logs = $psrLogger->getLogs();
        self::assertCount(1, $logs);
        self::assertSame('error', $logs[0]['level']);
        self::assertStringContainsString('LOGGED_FAILURE', (string) $logs[0]['message']);
        self::assertSame('LOGGED_FAILURE', $output->fetch());
    }

    public function test_realtime_output_creates_the_log_directory(): void
    {
        $directory = \sys_get_temp_dir() . '/crunz_rt_' . \bin2hex(\random_bytes(4));
        $logFile = "{$directory}/logs/output.log";

        try {
            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'NEW_DIRECTORY_OUTPUT';\"")
                ->everyMinute()
            ;

            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => $logFile,
                    ]
                ),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertSame('NEW_DIRECTORY_OUTPUT', \file_get_contents($logFile));
        } finally {
            @\unlink($logFile);
            @\rmdir("{$directory}/logs");
            @\rmdir($directory);
        }
    }

    public function test_realtime_output_follows_a_rotated_log_file(): void
    {
        // The task waits until its first line is in the log file, then moves
        // the file away as logrotate does. Its next line goes to a new file.
        // Windows cannot rename a file that is open, so the task retries the
        // move until Crunz has closed the file after writing.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_rotate_');
        self::assertIsString($logFile);
        $script = "{$logFile}.php";

        try {
            \file_put_contents(
                $script,
                <<<'PHP'
                    <?php
                    $logFile = $argv[1];
                    echo "FIRST\n";
                    for ($i = 0; $i < 500 && "FIRST\n" !== \file_get_contents($logFile); ++$i) {
                        \usleep(10000);
                    }
                    for ($i = 0; $i < 500 && !@\rename($logFile, "{$logFile}.1"); ++$i) {
                        \usleep(10000);
                    }
                    echo "SECOND\n";
                    PHP
            );

            $schedule = new Schedule();
            $schedule->run('php ' . \escapeshellarg($script) . ' ' . \escapeshellarg($logFile))
                ->everyMinute()
            ;

            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => $logFile,
                    ]
                ),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertSame("FIRST\n", \file_get_contents("{$logFile}.1"));
            self::assertSame("SECOND\n", \file_get_contents($logFile));
        } finally {
            @\unlink($logFile);
            @\unlink("{$logFile}.1");
            @\unlink($script);
        }
    }

    public function test_realtime_leaves_output_for_a_custom_logger_to_the_end(): void
    {
        // A custom logger_factory receives whole records, so the output is
        // logged when the task finishes, as without output_realtime.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_custom_');
        self::assertIsString($logFile);

        try {
            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'CUSTOM_LOGGER_OUTPUT';\"")
                ->everyMinute()
            ;

            $psrLogger = new SpyPsrLogger();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => $logFile,
                        'logger_factory' => 'Acme\\CustomLoggerFactory',
                    ]
                ),
                logger: new Logger($psrLogger),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertSame('', \file_get_contents($logFile));
            self::assertLoggedOnce($psrLogger, 'CUSTOM_LOGGER_OUTPUT');
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_leaves_output_to_the_end_when_the_log_file_cannot_be_opened(): void
    {
        // A log file inside a regular file cannot be created. The output is then
        // logged when the task finishes, so the logger reports the error as it
        // does without output_realtime.
        $file = \tempnam(\sys_get_temp_dir(), 'crunz_rt_blocked_');
        self::assertIsString($file);

        try {
            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'UNOPENABLE_OUTPUT';\"")
                ->everyMinute()
            ;

            $psrLogger = new SpyPsrLogger();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => "{$file}/output.log",
                    ]
                ),
                logger: new Logger($psrLogger),
            );

            $eventRunner->handle(new BufferedOutput(), [$schedule]);

            self::assertLoggedOnce($psrLogger, 'UNOPENABLE_OUTPUT');
        } finally {
            @\unlink($file);
        }
    }

    public function test_realtime_prints_failed_task_output_that_went_to_a_file(): void
    {
        // Without log_errors, a failed task's output is printed to the console
        // when it finishes. Output that went to a file while the task ran is
        // printed too.
        $logFile = \tempnam(\sys_get_temp_dir(), 'crunz_rt_failed_');
        self::assertIsString($logFile);

        try {
            $schedule = new Schedule();
            $schedule->run("php -r \"echo 'FAILED_OUTPUT'; exit(1);\"")
                ->everyMinute()
            ;

            $output = new BufferedOutput();
            $eventRunner = $this->createEventRunner(
                realInvoker: true,
                configuration: new FakeConfiguration(
                    [
                        'output_realtime' => true,
                        'log_output' => true,
                        'output_log_file' => $logFile,
                    ]
                ),
            );

            $eventRunner->handle($output, [$schedule]);

            self::assertSame('FAILED_OUTPUT', \file_get_contents($logFile));
            self::assertSame(1, \mb_substr_count($output->fetch(), 'FAILED_OUTPUT'));
        } finally {
            @\unlink($logFile);
        }
    }

    public function test_realtime_does_not_print_failed_task_output_again_on_standard_output(): void
    {
        // php://output is Crunz's own standard output, so the failed task's
        // output is already on the console and is not printed a second time.
        $schedule = new Schedule();
        $schedule->run("php -r \"echo 'FAILED_OUTPUT'; exit(1);\"")
            ->everyMinute()
        ;

        $output = new BufferedOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(
                [
                    'output_realtime' => true,
                    'log_output' => true,
                    'output_log_file' => 'php://output',
                ]
            ),
        );

        \ob_start();
        try {
            $eventRunner->handle($output, [$schedule]);
        } finally {
            $written = \ob_get_clean();
        }

        self::assertSame('FAILED_OUTPUT', $written);
        self::assertStringNotContainsString('FAILED_OUTPUT', $output->fetch());
    }

    public function test_realtime_output_includes_callback_output(): void
    {
        $schedule = new Schedule();
        $schedule->run("php -r \"echo 'TASK';\"")
            ->everyMinute()
            ->before(static function (): void {
                echo 'BEFORE ';
            })
            ->then(static function (): void {
                echo ' AFTER';
            })
        ;

        $output = new BufferedOutput();
        $eventRunner = $this->createEventRunner(
            realInvoker: true,
            configuration: new FakeConfiguration(['output_realtime' => true]),
        );

        $eventRunner->handle($output, [$schedule]);

        self::assertSame('BEFORE TASK AFTER', $output->fetch());
    }

    public function test_event_logging_configuration(): void
    {
        $logTarget = 'event.log';

        // create schedule with event that changes logging configuration
        $schedule = new Schedule();
        $schedule->run('php -v')
            ->appendOutputTo($logTarget)
        ;

        // mock the LoggerFactory
        $loggerFactory = $this->createMock(LoggerFactory::class);
        $loggerFactory->expects(self::once())
            ->method('createEvent')
            ->with($logTarget);

        // create an EventRunner to handle the Schedule
        $eventRunner = new EventRunner(
            $this->createMock(Invoker::class),
            new FakeConfiguration(),
            $this->createMock(Mailer::class),
            $loggerFactory,
            $this->createMock(HttpClientInterface::class),
            $this->createMock(ConsoleLoggerInterface::class)
        );

        $output = $this->createMock(OutputInterface::class);
        $eventRunner->handle($output, [$schedule]);
    }

    public function test_lock_is_released_on_error(): void
    {
        $output = $this->createMock(OutputInterface::class);

        if (\interface_exists(StoreInterface::class)) {
            $mockStore = $this->createMock(StoreInterface::class);
        } else {
            $mockStore = $this->createMock(BlockingStoreInterface::class);
        }

        $mockStore
            ->expects(self::once())
            ->method('delete')
        ;
        $schedule = new Schedule();
        $event = $schedule->run('wrong-command');
        $event->preventOverlapping($mockStore);

        $eventRunner = $this->createEventRunner(true);
        $eventRunner->handle($output, [$schedule]);
    }

    /**
     * @param string $url
     *
     * @return EventRunner
     */
    private function createEventRunnerForPing($url)
    {
        $invoker = $this->createMock(Invoker::class);
        $mailer = $this->createMock(Mailer::class);
        $loggerFactory = $this->createMock(LoggerFactory::class);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $consoleLogger = $this->createMock(ConsoleLoggerInterface::class);

        $httpClient
            ->expects(self::once())
            ->method('ping')
            ->with($url)
        ;

        return new EventRunner(
            $invoker,
            new FakeConfiguration(),
            $mailer,
            $loggerFactory,
            $httpClient,
            $consoleLogger
        );
    }

    private static function assertLoggedOnce(SpyPsrLogger $psrLogger, string $output): void
    {
        $logs = $psrLogger->getLogs();

        self::assertCount(1, $logs);
        self::assertSame('info', $logs[0]['level']);
        self::assertStringContainsString($output, (string) $logs[0]['message']);
    }

    private function createEventRunner(
        bool $realInvoker = false,
        ?FakeConfiguration $configuration = null,
        ?Logger $logger = null,
    ): EventRunner {
        $invoker = true === $realInvoker
            ? new Invoker()
            : $this->createMock(Invoker::class)
        ;
        $mailer = $this->createMock(Mailer::class);
        $loggerFactory = $this->createMock(LoggerFactory::class);
        if (null !== $logger) {
            $loggerFactory->method('create')
                ->willReturn($logger)
            ;
            $loggerFactory->method('createEvent')
                ->willReturn($logger)
            ;
        }
        $httpClient = $this->createMock(HttpClientInterface::class);
        $consoleLogger = $this->createMock(ConsoleLoggerInterface::class);

        return new EventRunner(
            $invoker,
            $configuration ?? new FakeConfiguration(),
            $mailer,
            $loggerFactory,
            $httpClient,
            $consoleLogger
        );
    }
}
