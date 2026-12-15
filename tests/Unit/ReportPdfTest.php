<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Http\ReportPdf;
use PHPUnit\Framework\TestCase;

final class ReportPdfTest extends TestCase
{
    public function testRendersEmbeddedThaiAndLatinFont(): void
    {
        $storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'oa-pdf-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($storage, 0700));
        try {
            $pdf = ReportPdf::render('<html><meta charset="UTF-8"><body>Report <strong>&#x0e01;&#x0e2d;&#x0e07;&#x0e17;&#x0e38;&#x0e19;</strong> &#x0e3f;100.00</body></html>', $storage);
            self::assertStringStartsWith('%PDF-', $pdf);
            self::assertStringContainsString('/ToUnicode', $pdf);
            self::assertStringContainsString('Sarabun-Regular', $pdf);
            self::assertStringContainsString('Sarabun-Bold', $pdf);
        } finally {
            $cache = $storage.DIRECTORY_SEPARATOR.'pdf-cache';
            if (is_dir($cache)) {
                foreach (new \DirectoryIterator($cache) as $entry) {
                    if ($entry->isFile()) {
                        unlink($entry->getPathname());
                    }
                }
                rmdir($cache);
            }
            rmdir($storage);
        }
    }

    public function testFailsWhenPrivateStorageIsUnavailable(): void
    {
        $this->expectException(\RuntimeException::class);
        ReportPdf::render('<p>Report</p>', sys_get_temp_dir().DIRECTORY_SEPARATOR.'oa-missing-'.bin2hex(random_bytes(12)));
    }
}
