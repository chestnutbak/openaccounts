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
}
