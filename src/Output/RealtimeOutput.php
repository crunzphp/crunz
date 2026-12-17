<?php

declare(strict_types=1);

namespace Crunz\Output;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Writes a task's output, unchanged, to its destination while the task runs:
 * a log file, or the console with the task's standard error on the console's
 * error output. It writes whole lines, so the lines of tasks that run at the
 * same time and share a destination are not cut by each other.
 *
 * @internal
 */
final class RealtimeOutput
{
    /** Log file names for Crunz's own standard output and standard error. */
    private const CONSOLE_STREAMS = ['php://stdout', 'php://stderr', 'php://output'];

    /**
     * Each stream's output since its last line break, keyed by Process::OUT
     * or Process::ERR, written once the line is complete or the task ends.
     *
     * @var array<string,string>
     */
    private array $partialLines = [];

    private function __construct(
        private readonly ?OutputInterface $output,
        private readonly ?OutputInterface $errorOutput,
        private readonly ?string $file,
        private readonly bool $console,
    ) {
    }

    public static function toConsole(OutputInterface $output): self
    {
        $errorOutput = $output instanceof ConsoleOutputInterface
            ? $output->getErrorOutput()
            : $output
        ;

        return new self($output, $errorOutput, null, true);
    }

    /**
     * Creates the log file's directory, as the output logger does, and checks
     * that the file can be opened. Returns null when it cannot, so the output
     * is logged when the task finishes and the logger reports the error.
     */
    public static function toFile(string $path): ?self
    {
        $directory = self::directoryOf($path);
        if (null !== $directory && !\is_dir($directory)) {
            @\mkdir($directory, 0777, true);
        }

        $file = @\fopen($path, 'ab');
        if (false === $file) {
            return null;
        }
        \fclose($file);

        // PHP reads php:// names in any case.
        $console = \in_array(\mb_strtolower($path), self::CONSOLE_STREAMS, true);

        return new self(null, null, $path, $console);
    }

    /**
     * Writes the complete lines of a chunk of the task's output, $type being
     * Process::OUT or Process::ERR, and keeps the rest for the next chunk. A
     * chunk ends wherever the task's output did when Crunz read it, often in
     * the middle of a line.
     */
    public function write(string $type, string $content): void
    {
        // explode() works on bytes, unlike the mb_ functions the code style
        // asks for, so output that is not UTF-8 stays intact and a character
        // split between two chunks is joined again.
        $lines = \explode("\n", ($this->partialLines[$type] ?? '') . $content);
        // The last piece is the start of a line that has no line break yet.
        $unfinishedLine = \array_pop($lines);
        $this->partialLines[$type] = $unfinishedLine;
        if ([] !== $lines) {
            $this->writeToDestination($type, \implode("\n", $lines) . "\n");
        }
    }

    /** Writes what is left of each stream's last line, once the task has ended. */
    public function flush(): void
    {
        foreach ($this->partialLines as $type => $partialLine) {
            $this->writeToDestination($type, $partialLine);
        }
        $this->partialLines = [];
    }

    /**
     * Whether the output goes to the console, directly or through a log file
     * such as php://stdout, so a failed task's output is not printed again.
     */
    public function isConsole(): bool
    {
        return $this->console;
    }

    /** The directory to create for a path, or null for a stream such as php://stdout. */
    private static function directoryOf(string $path): ?string
    {
        if (\str_starts_with($path, 'file://')) {
            return \dirname(\mb_substr($path, 7));
        }

        return \str_contains($path, '://')
            ? null
            : \dirname($path)
        ;
    }

    /** Writes content to the destination as it is. */
    private function writeToDestination(string $type, string $content): void
    {
        if ('' === $content) {
            return;
        }

        if (null !== $this->file) {
            // The file is opened for each write, so a log file that is rotated
            // or removed while the task runs is created again.
            @\file_put_contents($this->file, $content, FILE_APPEND);

            return;
        }

        $output = Process::ERR === $type
            ? $this->errorOutput
            : $this->output
        ;
        $output?->write($content, false, OutputInterface::OUTPUT_RAW);
    }
}
