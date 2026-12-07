<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class MaintenanceGateTest extends TestCase
{
    public function testMaintenanceMarkerStopsRequestsBeforeDependenciesAreLoaded(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-gate-'.bin2hex(random_bytes(12));
        mkdir($root.'/public', 0700, true);
        mkdir($root.'/config', 0700, true);
        mkdir($root.'/storage', 0700, true);
        copy(dirname(__DIR__, 2).'/public/index.php', $root.'/public/index.php');
        file_put_contents($root.'/config/local.php', '<?php return ["storage" => '.var_export($root.'/storage', true).'];');
        file_put_contents($root.'/storage/maintenance.json', '{}');
        $script = 'register_shutdown_function(static function (): void { echo "\\nSTATUS=".http_response_code(); }); require '.var_export($root.'/public/index.php', true).';';
        try {
            $process = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $stderr);
            self::assertIsString($stdout);
            self::assertStringContainsString('OpenAccounts is in maintenance mode.', $stdout);
            self::assertStringContainsString('STATUS=503', $stdout);
        } finally {
            unlink($root.'/storage/maintenance.json');
            if (is_file($root.'/storage/maintenance.lock')) {
                unlink($root.'/storage/maintenance.lock');
            }
            unlink($root.'/public/index.php');
            unlink($root.'/config/local.php');
            rmdir($root.'/public');
            rmdir($root.'/config');
            rmdir($root.'/storage');
            rmdir($root);
        }
    }
}
