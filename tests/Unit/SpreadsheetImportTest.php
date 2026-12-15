<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\SpreadsheetImport;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

final class SpreadsheetImportTest extends TestCase
{
    public function testMonthlyTabsAreDetectedAndMappedWithoutPostingBalances(): void
    {
        $book = new Spreadsheet();
        $january = $book->getActiveSheet();
        $january->setTitle('January');
        $january->fromArray([['Date', 'Description', 'Withdrawal', 'Deposit', 'Transfer', 'Outstanding Balance'], ['2026-01-01', 'Opening balance', null, null, null, 0], [Date::PHPToExcel(new \DateTimeImmutable('2026-01-02')), 'Gift', null, 25, null, 25]]);
        $january->setCellValue('F2', 0);
        $richDescription = new RichText();
        $richDescription->createTextRun('Gift')->getFont()->setBold(true);
        $january->setCellValue('B3', $richDescription);
        $february = $book->createSheet()->setTitle('February');
        $february->fromArray([['Memo', 'Date', 'Deposit', 'Withdrawal'], ['Supplies', '2026-02-01', null, 5]]);
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $sheets = $import->sheets();
            self::assertSame(4, $sheets[0]['map']['deposit']);
            self::assertSame(1, $sheets[1]['map']['description']);
            $rows = $import->rows([
                ['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'withdrawal' => '3', 'deposit' => '4', 'transfer' => '5', 'balance' => '6'],
                ['selected' => '1', 'header' => '1', 'date' => '2', 'description' => '1', 'deposit' => '3', 'withdrawal' => '4'],
            ], 'USD');
            self::assertSame(['in', 'out'], array_column($rows, 'kind'));
            self::assertSame(['25.00', '5.00'], array_column($rows, 'amount'));
            self::assertSame('25', $rows[0]['balance']);
            self::assertSame('2026-01-02', $rows[0]['date']);
            self::assertSame('February', $rows[1]['sheet']);
            self::assertSame('Opening balance', $import->skipped()[0]['description']);
            self::assertFalse($import->hasBalanceErrors());
        } finally {
            unlink($path);
        }
    }

    public function testAmbiguousRowsAreRejectedWithTheirLocation(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('March')->fromArray([['Date', 'Description', 'Deposit', 'Transfer'], ['2026-03-01', 'Ambiguous', 10, 5]]);
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $this->expectException(AccountingError::class);
            $this->expectExceptionMessage('March row 2: Exactly one');
            $import->rows([['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'deposit' => '3', 'transfer' => '4']], 'USD');
        } finally {
            unlink($path);
        }
    }

    public function testRunningBalanceChecksTransferDirectionAndTextDates(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['Date', 'Description', 'Withdrawal', 'Deposit', 'Transfer', 'Outstanding Balance'],
            [null, 'Opening', null, null, null, 10],
            ['25-01-26', 'Gift', null, 5, null, 15],
            ['26-01-26', 'Transfer', null, null, 3, 12],
            ['27-01-26', 'Incorrect', 2, null, null, 9],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $mapping = [['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'withdrawal' => '3', 'deposit' => '4', 'transfer' => '5', 'balance' => '6']];
            $rows = $import->rows($mapping, 'USD', 'dmy');
            self::assertSame('2026-01-25', $rows[0]['date']);
            self::assertSame(['match', 'transfer_out', 'mismatch'], array_column($rows, 'balance_status'));
            self::assertTrue($import->hasBalanceErrors());
            $postingRows = $import->rows($mapping, 'USD', 'dmy', false);
            self::assertSame(array_column($rows, 'amount'), array_column($postingRows, 'amount'));
            self::assertSame(['not_mapped', 'not_mapped', 'not_mapped'], array_column($postingRows, 'balance_status'));
            self::assertFalse($import->hasBalanceErrors());
            self::assertSame('Opening', $import->skipped()[0]['description']);
        } finally {
            unlink($path);
        }
    }

    public function testSelectedDateOrderAppliesToDisplayedExcelDates(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('October');
        $sheet->fromArray([
            ['Date', 'Description', 'Deposit'],
            [Date::PHPToExcel(new \DateTimeImmutable('2026-12-10')), 'Displayed date', 1],
            [Date::PHPToExcel(new \DateTimeImmutable('2026-10-13')), 'Unformatted serial', 1],
            ['04-10-26', 'Text date', 1],
            ['2026-10-15', 'ISO date', 1],
        ]);
        $sheet->getStyle('A2')->getNumberFormat()->setFormatCode('mm-dd-yy');
        $serialSheet = $book->createSheet()->setTitle('Serial only');
        $serialSheet->fromArray([['Date', 'Description', 'Deposit'], [Date::PHPToExcel(new \DateTimeImmutable('2026-12-10')), 'Excel date', 1]]);
        $serialSheet->getStyle('A2')->getNumberFormat()->setFormatCode('mm-dd-yy');
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $mapping = [['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'deposit' => '3']];
            self::assertSame(['2026-10-12', '2026-10-13', '2026-10-04', '2026-10-15'], array_column($import->rows($mapping, 'USD', 'dmy'), 'date'));
            self::assertSame('2026-12-10', $import->rows($mapping, 'USD', 'mdy')[0]['date']);
            self::assertSame('2026-12-10', $import->rows([[], $mapping[0]], 'USD')[0]['date']);
        } finally {
            unlink($path);
        }
    }

    public function testConsecutiveTabOpeningBalancesMustMatch(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('January')->fromArray([
            ['Date', 'Description', 'Deposit', 'Balance'],
            [null, 'Opening', null, 10],
            ['2026-01-01', 'Gift', 5, 15],
        ]);
        $book->createSheet()->setTitle('February')->fromArray([
            ['Date', 'Description', 'Deposit', 'Balance'],
            [null, 'Opening', null, 16],
            ['2026-02-01', 'Gift', 5, 21],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $map = ['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'deposit' => '3', 'balance' => '4'];
            $rows = $import->rows([$map, $map], 'USD');
            self::assertSame('sheet_mismatch', $rows[1]['balance_status']);
            self::assertTrue($import->hasBalanceErrors());
        } finally {
            unlink($path);
        }
    }

    public function testLegacyExcelWorkbookCanBeImported(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['Date', 'Description', 'Deposit'], ['2026-01-01', 'Gift', 5]]);
        $path = tempnam(sys_get_temp_dir(), 'oa-excel-');
        self::assertIsString($path);
        try {
            (new Xls($book))->save($path);
            $import = SpreadsheetImport::open($path, (int) filesize($path));
            $rows = $import->rows([['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'deposit' => '3']], 'USD');
            self::assertSame('5.00', $rows[0]['amount']);
        } finally {
            unlink($path);
        }
    }
}
