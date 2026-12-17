<?php

declare(strict_types=1);

namespace Crunz\Tests\Unit\Output;

use Crunz\Output\RealtimeOutput;
use PHPUnit\Framework\TestCase;

final class RealtimeOutputTest extends TestCase
{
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

    /** @return iterable<string,array{string}> */
    public static function standardStreamProvider(): iterable
    {
        yield 'php stdout' => ['php://stdout'];
        yield 'php stderr' => ['php://stderr'];
        yield 'php output' => ['php://output'];
        yield 'upper case' => ['PHP://STDOUT'];
    }
}
