<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Updates\GitHubRelease;
use PHPUnit\Framework\TestCase;

final class GitHubReleaseTest extends TestCase
{
    public function testSelectsOnlyPublishedRequiredReleaseAssets(): void
    {
        $release = [
            'tag_name' => '2026-12-07.2', 'draft' => false, 'prerelease' => false,
            'assets' => [
                ['name' => 'SHA256SUMS', 'id' => 10, 'state' => 'uploaded'],
                ['name' => 'release-dependencies.zip', 'id' => 20, 'state' => 'uploaded'],
            ],
        ];
        self::assertSame(['SHA256SUMS' => 10, 'release-dependencies.zip' => 20], GitHubRelease::assets($release, '2026-12-07.2'));
        $release['draft'] = true;
        $this->expectException(\RuntimeException::class);
        GitHubRelease::assets($release, '2026-12-07.2');
    }

    public function testMissingOrDuplicateAssetsFailExplicitly(): void
    {
        $release = ['tag_name' => '2026-12-07', 'draft' => false, 'prerelease' => false, 'assets' => [
            ['name' => 'SHA256SUMS', 'id' => 10, 'state' => 'uploaded'],
            ['name' => 'SHA256SUMS', 'id' => 11, 'state' => 'uploaded'],
        ]];
        $this->expectException(\RuntimeException::class);
        GitHubRelease::assets($release, '2026-12-07');
    }

    public function testFixedLengthHttpResponseDoesNotRequireEofButRejectsTruncation(): void
    {
        $verify = new \ReflectionMethod(GitHubRelease::class, 'verifyTransfer');
        $verify->invoke(null, 1971, 4096, 1971, false, false);
        $this->expectException(\RuntimeException::class);
        $verify->invoke(null, 1970, 4096, 1971, false, false);
    }

    public function testCopiesUnknownLengthAndRejectsOversizedResponse(): void
    {
        $copy = new \ReflectionMethod(GitHubRelease::class, 'copyBody');
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $oversized = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $output = fopen('php://temp', 'w+b');
        self::assertIsArray($pair);
        self::assertIsArray($oversized);
        self::assertIsResource($output);
        try {
            fwrite($pair[1], 'abcdef');
            stream_socket_shutdown($pair[1], STREAM_SHUT_WR);
            $copy->invoke(null, $pair[0], $output, 6, null);
            rewind($output);
            self::assertSame('abcdef', stream_get_contents($output));
            fwrite($oversized[1], 'abcdef');
            stream_socket_shutdown($oversized[1], STREAM_SHUT_WR);
            $this->expectException(\RuntimeException::class);
            $copy->invoke(null, $oversized[0], $output, 5, null);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
            fclose($oversized[0]);
            fclose($oversized[1]);
            fclose($output);
        }
    }
}
