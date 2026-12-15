<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class TranslationCatalogTest extends TestCase
{
    public function testThaiCatalogContainsEveryEnglishKeyAndPlaceholder(): void
    {
        $english = require dirname(__DIR__, 2).'/translations/en.php';
        $thai = require dirname(__DIR__, 2).'/translations/th.php';
        self::assertSame([], array_diff_key($english, $thai));
        self::assertSame([], array_diff_key($thai, $english));
        foreach ($english as $key => $value) {
            preg_match_all('/%[a-z_]+%/', $value, $expected);
            preg_match_all('/%[a-z_]+%/', $thai[$key], $actual);
            self::assertEqualsCanonicalizing($expected[0], $actual[0], $key);
        }
    }
}
