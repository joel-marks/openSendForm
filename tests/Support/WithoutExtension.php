<?php

declare(strict_types=1);

namespace OpenSendForm\Tests\Support;

/**
 * Runs PHP code or bin/osf in a child process where one extension's functions
 * do not exist, as on a host that has the extension turned off.
 */
final class WithoutExtension
{
    private const FUNCTIONS = [
        'curl'     => ['curl_init', 'curl_exec', 'curl_setopt', 'curl_setopt_array', 'curl_getinfo'],
        'mbstring' => ['mb_strlen', 'mb_substr', 'mb_strtoupper', 'mb_check_encoding', 'mb_convert_encoding'],
    ];

    /**
     * @param array<string, string> $env
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function code(string $extension, string $php, array $env = []): array
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);

        return self::run($extension, ['-r', "require {$autoload};\n{$php}"], $env);
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function osf(string $extension, array $args, array $env): array
    {
        return self::run($extension, [dirname(__DIR__, 2) . '/bin/osf', ...$args], $env);
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function run(string $extension, array $args, array $env): array
    {
        $command = [
            PHP_BINARY,
            '-d', 'disable_functions=' . implode(',', self::FUNCTIONS[$extension]),
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            ...$args,
        ];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start PHP.');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
