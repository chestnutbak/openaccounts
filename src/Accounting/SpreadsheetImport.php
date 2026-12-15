<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class SpreadsheetImport
{
    /** @var list<array{sheet: string, row: int, description: string, balance: string, reason: string}> */
    private array $skipped = [];
    private bool $balanceErrors = false;
    private const FIELDS = ['date', 'description', 'withdrawal', 'deposit', 'transfer', 'balance'];
    private const HEADERS = [
        'date' => ['date', 'transaction date'],
        'description' => ['description', 'descriptions', 'memo', 'details', 'particulars'],
        'withdrawal' => ['withdrawal', 'withdrawals', 'money out', 'expense', 'debit'],
        'deposit' => ['deposit', 'deposits', 'money in', 'income', 'credit'],
        'transfer' => ['transfer', 'transfers'],
        'balance' => ['outstanding', 'outstanding balance', 'running balance', 'balance'],
    ];

    /** @param list<array{worksheetName: string, totalRows: int, totalColumns: int}> $info */
    private function __construct(private Spreadsheet $workbook, private array $info)
    {
    }

    public static function open(string $path, int $size): self
    {
        if ($size < 1 || $size > 5 * 1024 * 1024 || !is_file($path)) {
            throw new AccountingError('Choose an Excel workbook no larger than 5 MB.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) === true) {
            $total = 0;
            try {
                if ($zip->numFiles > 5000) {
                    throw new AccountingError('The workbook contains too many files.');
                }
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if ($stat === false) {
                        throw new AccountingError('The workbook archive cannot be read.');
                    }
                    $total += $stat['size'];
                    if ($total > 30 * 1024 * 1024) {
                        throw new AccountingError('The workbook is too large when unpacked.');
                    }
                }
            } finally {
                $zip->close();
            }
        }
        try {
            $reader = IOFactory::createReaderForFile($path, ['Xlsx', 'Xls']);
            $reader->setReadEmptyCells(false);
            $info = $reader->listWorksheetInfo($path);
            if (count($info) < 1 || count($info) > 24) {
                throw new AccountingError('A workbook must contain between 1 and 24 worksheets.');
            }
            $rows = 0;
            foreach ($info as $sheet) {
                $rows += $sheet['totalRows'];
                if ($sheet['totalColumns'] > 50 || $rows > 3000) {
                    throw new AccountingError('The workbook is limited to 50 columns per sheet and 3,000 rows total.');
                }
            }
            $reader->setReadDataOnly(false);
            $workbook = $reader->load($path);
            foreach ($info as $index => $sheet) {
                $loaded = $workbook->getSheet($index);
                if ($loaded->getCellCollection()->getCoordinates() !== [] && ($loaded->getHighestDataRow() > $sheet['totalRows']
                    || Coordinate::columnIndexFromString($loaded->getHighestDataColumn()) > $sheet['totalColumns'])) {
                    throw new AccountingError('The workbook contains data outside the reported worksheet bounds.');
                }
            }
            return new self($workbook, $info);
        } catch (\PhpOffice\PhpSpreadsheet\Exception $e) {
            throw new AccountingError('The Excel workbook could not be read.', 0, $e);
        }
    }

    /** @return list<array<string, mixed>> */
    public function sheets(): array
    {
        $result = [];
        foreach ($this->info as $index => $info) {
            $sheet = $this->workbook->getSheet($index);
            $best = ['row' => 1, 'map' => [], 'score' => 0];
            for ($row = 1; $row <= min(20, $info['totalRows']); $row++) {
                $map = [];
                for ($column = 1; $column <= $info['totalColumns']; $column++) {
                    $value = $this->value($sheet, $column, $row, false);
                    $header = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', ' ', (string) $value)));
                    foreach (self::HEADERS as $field => $names) {
                        if (!isset($map[$field]) && in_array($header, $names, true)) {
                            $map[$field] = $column;
                        }
                    }
                }
                if (count($map) > $best['score']) {
                    $best = ['row' => $row, 'map' => $map, 'score' => count($map)];
                }
            }
            $columns = [];
            for ($column = 1; $column <= $info['totalColumns']; $column++) {
                $columns[$column] = (string) $this->value($sheet, $column, $best['row'], false);
            }
            $result[] = ['index' => $index, 'name' => $info['worksheetName'], 'row' => $best['row'], 'map' => $best['map'], 'columns' => $columns, 'detected' => $best['score'] >= 2];
        }
        $transfers = [];
        foreach ($result as $sheet) {
            if (isset($sheet['map']['transfer'])) {
                $transfers[] = $sheet['map']['transfer'];
            }
        }
        if (count($transfers) >= 2 && count(array_unique($transfers)) === 1) {
            $column = $transfers[0];
            foreach ($result as &$sheet) {
                if (!isset($sheet['map']['transfer']) && isset($sheet['columns'][$column]) && trim($sheet['columns'][$column]) === ''
                    && !in_array($column, $sheet['map'], true)) {
                    $sheet['map']['transfer'] = $column;
                }
            }
            unset($sheet);
        }
        return $result;
    }

    /**
     * @param array<mixed> $mappings
     * @return list<array{sheet: string, row: int, date: string, description: string, kind: string, amount: string, balance: string, balance_status: string}>
     */
    public function rows(array $mappings, string $currency, string $dateFormat = '', bool $checkBalances = true): array
    {
        if (!in_array($dateFormat, ['', 'dmy', 'mdy', 'ymd'], true)) {
            throw new AccountingError('Choose a valid text-date format.');
        }
        $result = [];
        $this->skipped = [];
        $this->balanceErrors = false;
        $previousSheet = null;
        foreach ($this->info as $index => $info) {
            $map = $mappings[$index] ?? null;
            if (!is_array($map) || ($map['selected'] ?? '') !== '1') {
                continue;
            }
            $header = $map['header'] ?? '';
            if (!is_string($header) || !preg_match('/^[1-9]\d{0,3}$/D', $header) || (int) $header > $info['totalRows']) {
                throw new AccountingError($info['worksheetName'].': choose a valid header row.');
            }
            $columns = [];
            foreach (self::FIELDS as $field) {
                $value = $map[$field] ?? '';
                if (!is_string($value) || ($value !== '' && (!preg_match('/^[1-9]\d?$/D', $value) || (int) $value > $info['totalColumns']))) {
                    throw new AccountingError($info['worksheetName'].': choose valid columns.');
                }
                if ($value !== '') {
                    $columns[$field] = (int) $value;
                }
            }
            if (!isset($columns['date'], $columns['description']) || !array_intersect(['withdrawal', 'deposit', 'transfer'], array_keys($columns)) || count(array_unique($columns)) !== count($columns)) {
                throw new AccountingError($info['worksheetName'].': map distinct date, description and transaction-type columns.');
            }
            $opening = $map['opening'] ?? '';
            if (!is_string($opening)) {
                throw new AccountingError($info['worksheetName'].': enter a valid starting balance.');
            }
            $previous = !$checkBalances || trim($opening) === '' ? null : Amounts::money(trim($opening), $currency, false);
            $sheetOpening = $previous;
            $firstRow = count($result);
            $sheet = $this->workbook->getSheet($index);
            for ($row = (int) $header + 1; $row <= $info['totalRows']; $row++) {
                $values = [];
                foreach ($columns as $field => $column) {
                    $values[$field] = $this->value($sheet, $column, $row);
                }
                if (count(array_filter($values, static fn ($value): bool => $value !== null && trim((string) $value) !== '')) === 0) {
                    continue;
                }
                $prefix = $info['worksheetName'].' row '.$row.': ';
                try {
                    $summary = $row === $info['totalRows'] && trim((string) ($values['date'] ?? '')) === '' && trim((string) ($values['balance'] ?? '')) === '';
                    $formulaCount = 0;
                    foreach (['withdrawal', 'deposit', 'transfer'] as $field) {
                        if (isset($columns[$field]) && trim((string) ($values[$field] ?? '')) !== '') {
                            if ($sheet->getCell([$columns[$field], $row])->getDataType() !== DataType::TYPE_FORMULA) {
                                $summary = false;
                            } else {
                                $formulaCount++;
                            }
                        }
                    }
                    if ($summary && $formulaCount > 0) {
                        $this->skipped[] = ['sheet' => $info['worksheetName'], 'row' => $row, 'description' => trim((string) ($values['description'] ?? '')), 'balance' => '', 'reason' => 'summary'];
                        continue;
                    }
                    $types = [];
                    foreach (['withdrawal' => 'out', 'deposit' => 'in', 'transfer' => 'transfer'] as $field => $kind) {
                        $value = trim((string) ($values[$field] ?? ''));
                        if ($value !== '' && !preg_match('/^0+(?:\.0+)?$/D', $value)) {
                            $types[$kind] = (string) Amounts::money($value, $currency);
                        }
                    }
                    $balance = trim((string) ($values['balance'] ?? ''));
                    $current = !$checkBalances || $balance === '' ? null : Amounts::money($balance, $currency, false);
                    if ($types === [] && $balance !== '') {
                        if (!$checkBalances) {
                            $this->skipped[] = ['sheet' => $info['worksheetName'], 'row' => $row, 'description' => trim((string) ($values['description'] ?? '')), 'balance' => $balance, 'reason' => 'balance'];
                            continue;
                        }
                        if ($sheetOpening === null && count($result) === $firstRow) {
                            $sheetOpening = $current;
                        }
                        $matches = $previous === null || $previous->isEqualTo($current);
                        $this->balanceErrors = $this->balanceErrors || !$matches;
                        $this->skipped[] = ['sheet' => $info['worksheetName'], 'row' => $row, 'description' => trim((string) ($values['description'] ?? '')), 'balance' => $balance, 'reason' => $matches ? 'balance' : 'mismatch'];
                        $previous = $current;
                        continue;
                    }
                    if (count($types) !== 1) {
                        throw new AccountingError('Exactly one withdrawal, deposit or transfer amount is required.');
                    }
                    $date = $this->date($values['date'] ?? '', $dateFormat, $sheet->getCell([$columns['date'], $row]));
                    $description = trim((string) ($values['description'] ?? ''));
                    if ($description === '' || mb_strlen($description) > 255) {
                        throw new AccountingError('Enter a description of up to 255 characters.');
                    }
                    $kind = (string) array_key_first($types);
                    $status = 'not_mapped';
                    if ($checkBalances && isset($columns['balance'])) {
                        if ($current === null) {
                            $status = 'missing';
                        } elseif ($previous === null) {
                            $status = 'no_start';
                        } else {
                            $amount = BigDecimal::of($types[$kind]);
                            $status = match (true) {
                                $kind === 'transfer' && $previous->plus($amount)->isEqualTo($current) => 'transfer_in',
                                $kind === 'transfer' && $previous->minus($amount)->isEqualTo($current) => 'transfer_out',
                                $kind === 'in' && $previous->plus($amount)->isEqualTo($current) => 'match',
                                $kind === 'out' && $previous->minus($amount)->isEqualTo($current) => 'match',
                                default => 'mismatch',
                            };
                        }
                        $this->balanceErrors = $this->balanceErrors || in_array($status, ['missing', 'no_start', 'mismatch'], true);
                        $previous = $current;
                    }
                    $result[] = ['sheet' => $info['worksheetName'], 'row' => $row, 'date' => $date, 'description' => $description, 'kind' => $kind, 'amount' => $types[$kind], 'balance' => $balance, 'balance_status' => $status];
                    if (count($result) > 1000) {
                        throw new AccountingError('An import is limited to 1,000 transactions.');
                    }
                } catch (AccountingError $e) {
                    throw new AccountingError($prefix.$e->getMessage(), 0, $e);
                }
            }
            if ($checkBalances && count($result) > $firstRow && isset($columns['balance'])) {
                $firstDate = $result[$firstRow]['date'];
                $lastDate = $result[array_key_last($result)]['date'];
                if ($previousSheet !== null && $previousSheet['index'] + 1 === $index
                    && $previousSheet['last_date'] < $firstDate && $previousSheet['balance'] !== null && $sheetOpening !== null
                    && !$previousSheet['balance']->isEqualTo($sheetOpening)) {
                    $this->balanceErrors = true;
                    $result[$firstRow]['balance_status'] = 'sheet_mismatch';
                }
                $previousSheet = ['index' => $index, 'last_date' => $lastDate, 'balance' => $previous];
            } else {
                $previousSheet = null;
            }
        }
        if ($result === []) {
            throw new AccountingError('Select a worksheet containing transactions.');
        }
        return $result;
    }

    /** @return list<array{sheet: string, row: int, description: string, balance: string, reason: string}> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    public function hasBalanceErrors(): bool
    {
        return $this->balanceErrors;
    }

    private function date(string|int|float $value, string $format, Cell $cell): string
    {
        if (is_int($value) || is_float($value)) {
            if ($value < 1 || $value > 2958465 || floor((float) $value) !== (float) $value) {
                throw new AccountingError('Use a valid Excel date without a time.');
            }
            $numberFormat = $cell->getStyle()->getNumberFormat();
            $display = $format !== '' && Date::isDateTimeFormat($numberFormat)
                ? NumberFormat::toFormattedString($value, $numberFormat->getFormatCode())
                : '';
            if (!preg_match('/^\d{1,4}[-\/.]\d{1,2}[-\/.]\d{1,4}$/D', $display)) {
                return Amounts::date(Date::excelToDateTimeObject($value)->format('Y-m-d'));
            }
            $value = $display;
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return Amounts::date($value);
        }
        if ($format === '' || !preg_match('/^(\d{1,4})[-\/.](\d{1,2})[-\/.](\d{1,4})$/D', $value, $parts)) {
            throw new AccountingError('Choose the text-date format, or use YYYY-MM-DD.');
        }
        [$year, $month, $day] = match ($format) {
            'dmy' => [(int) $parts[3], (int) $parts[2], (int) $parts[1]],
            'mdy' => [(int) $parts[3], (int) $parts[1], (int) $parts[2]],
            'ymd' => [(int) $parts[1], (int) $parts[2], (int) $parts[3]],
            default => throw new AccountingError('Choose a valid text-date format.'),
        };
        $yearPart = $format === 'ymd' ? $parts[1] : $parts[3];
        if (strlen($yearPart) === 2) {
            $year += 2000;
        } elseif (strlen($yearPart) !== 4) {
            throw new AccountingError('Use a two- or four-digit year.');
        }
        return Amounts::date(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    private function value(Worksheet $sheet, int $column, int $row, bool $requireFormulaResult = true): string|int|float|null
    {
        $cell = $sheet->getCell([$column, $row]);
        $formula = $cell->getDataType() === DataType::TYPE_FORMULA;
        $value = $formula ? $cell->getOldCalculatedValue() : $cell->getValue();
        if ($formula && $value === null && $requireFormulaResult) {
            throw new AccountingError($sheet->getTitle().' row '.$row.': a formula has no saved result. Recalculate and save the workbook.');
        }
        if ($value instanceof RichText) {
            return $value->getPlainText();
        }
        if ($value === null || is_string($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        throw new AccountingError($sheet->getTitle().' row '.$row.': unsupported cell value.');
    }
}
