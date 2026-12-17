<?php

declare(strict_types=1);

namespace Crunz\Tests\Unit\Output;

use Crunz\Output\RealtimeOutput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

final class RealtimeOutputTest extends TestCase
{
    private ?string $logFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->logFile) {
            @\unlink($this->logFile);
        }
    }

    /**
     * @test
     *
     * @dataProvider standardStreamProvider
     */
    public function a_log_file_on_standard_output_or_error_is_the_console(string $path): void
    {
        $output = RealtimeOutput::toFile($path);

        self::assertNotNull($output);
        self::assertTrue($output->isConsole());
    }

    /** @test */
    public function a_regular_log_file_is_not_the_console(): void
    {
        $path = \tempnam(\sys_get_temp_dir(), 'crunz_rt_console_');
        self::assertIsString($path);

        try {
            $output = RealtimeOutput::toFile($path);

            self::assertNotNull($output);
            self::assertFalse($output->isConsole());
        } finally {
            @\unlink($path);
        }
    }

    /** @test */
    public function a_line_is_written_once_its_line_break_arrives(): void
    {
        $output = $this->fileOutput();

        $output->write(Process::OUT, "first\nsec");
        self::assertSame("first\n", $this->logged());

        $output->write(Process::OUT, 'ond');
        self::assertSame("first\n", $this->logged());

        $output->write(Process::OUT, "\nthird\n");
        self::assertSame("first\nsecond\nthird\n", $this->logged());
    }

    /** @test */
    public function each_stream_keeps_its_own_unfinished_line(): void
    {
        $output = $this->fileOutput();

        $output->write(Process::OUT, 'out-');
        $output->write(Process::ERR, "err\n");
        $output->write(Process::OUT, "line\n");

        self::assertSame("err\nout-line\n", $this->logged());
    }

    /** @test */
    public function flush_writes_the_last_line_of_each_stream(): void
    {
        $output = $this->fileOutput();

        $output->write(Process::OUT, "done\nOUT_TAIL");
        $output->write(Process::ERR, 'ERR_TAIL');
        $output->flush();
        $output->flush();

        self::assertSame("done\nOUT_TAILERR_TAIL", $this->logged());
    }

    /** @test */
    public function output_that_is_not_utf8_is_written_unchanged(): void
    {
        $output = $this->fileOutput();

        // An "é" split between two chunks, then bytes that are not UTF-8.
        $output->write(Process::OUT, "caf\xC3");
        $output->write(Process::OUT, "\xA9\n\xFF\xFE");
        $output->flush();

        self::assertSame("caf\xC3\xA9\n\xFF\xFE", $this->logged());
    }

    /** @test */
    public function the_console_gets_whole_lines(): void
    {
        $console = new BufferedOutput();
        $output = RealtimeOutput::toConsole($console);

        $output->write(Process::OUT, 'TASK_');
        self::assertSame('', $console->fetch());

        $output->write(Process::OUT, "LINE\nNEXT");
        self::assertSame("TASK_LINE\n", $console->fetch());

        $output->flush();
        self::assertSame('NEXT', $console->fetch());
    }

    /** @return iterable<string,array{string}> */
    public static function standardStreamProvider(): iterable
    {
        yield 'php stdout' => ['php://stdout'];
        yield 'php stderr' => ['php://stderr'];
        yield 'php output' => ['php://output'];
        yield 'upper case' => ['PHP://STDOUT'];
    }

    private function fileOutput(): RealtimeOutput
    {
        $path = \tempnam(\sys_get_temp_dir(), 'crunz_rt_lines_');
        self::assertIsString($path);
        $this->logFile = $path;

        $output = RealtimeOutput::toFile($path);
        self::assertNotNull($output);

        return $output;
    }

    private function logged(): string
    {
        return (string) \file_get_contents((string) $this->logFile);
    }
}
