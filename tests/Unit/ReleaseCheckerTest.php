<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Updates\ReleaseChecker;
use PHPUnit\Framework\TestCase;

final class ReleaseCheckerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-release-test-'.bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) {
            self::fail('Cannot create isolated test directory.');
        }
    }

    protected function tearDown(): void
    {
        foreach (['release-check.json', 'release-check.lock'] as $name) {
            $path = $this->directory.DIRECTORY_SEPARATOR.$name;
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($this->directory);
    }

    public function testDateTagsAndNumericSuffixOrdering(): void
    {
        self::assertNull(ReleaseChecker::version('2026-02-29'));
        self::assertNull(ReleaseChecker::version('2026-12-07.1'));
        self::assertNull(ReleaseChecker::version('2026-12-07.02'));
        self::assertNull(ReleaseChecker::version('v2026-12-07'));
        self::assertGreaterThan(0, ReleaseChecker::compare('2026-12-07.10', '2026-12-07.2'));
        self::assertGreaterThan(0, ReleaseChecker::compare('2026-12-07.2', '2026-12-07'));
        self::assertGreaterThan(0, ReleaseChecker::compare('2026-12-08', '2026-12-07.99999999999999999999'));
    }

    public function testFindsLatestPublishedReleaseAcrossPagesAndCachesIt(): void
    {
        $requests = 0;
        $fetch = static function (string $url) use (&$requests): string {
            ++$requests;
            if (str_ends_with($url, 'page=1')) {
                return json_encode(array_fill(0, 100, ['tag_name' => '2026-12-07.2', 'draft' => false, 'prerelease' => false]), JSON_THROW_ON_ERROR);
            }
            return json_encode([
                ['tag_name' => '2026-12-07.10', 'draft' => false, 'prerelease' => false],
                ['tag_name' => '2027-01-01', 'draft' => true, 'prerelease' => false],
                ['tag_name' => '2027-02-01', 'draft' => false, 'prerelease' => true],
                ['tag_name' => 'not-a-release', 'draft' => false, 'prerelease' => false],
            ], JSON_THROW_ON_ERROR);
        };
        $checker = new ReleaseChecker($this->directory, $fetch);
        self::assertSame('2026-12-07.10', $checker->check()['latest']);
        self::assertSame(2, $requests);
        self::assertSame('2026-12-07.10', $checker->check()['latest']);
        self::assertSame(2, $requests);
        self::assertSame('2026-12-07.10', $checker->check(true)['latest']);
        self::assertSame(4, $requests);
    }

    public function testNoReleasesAndInvalidResponseAreDistinct(): void
    {
        $checker = new ReleaseChecker($this->directory, static fn (string $url): string => '[]');
        self::assertNull($checker->check()['latest']);
        $invalid = new ReleaseChecker($this->directory, static fn (string $url): string => '{"message":"rate limited"}');
        $this->expectException(\RuntimeException::class);
        $invalid->check(true);
    }

    public function testTokenCannotInjectHttpHeaders(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReleaseChecker($this->directory, null, "token\r\nInjected: value");
    }
}
