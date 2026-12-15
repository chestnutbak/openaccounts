<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;
use OpenAccounts\Accounting\Reports;
use OpenAccounts\Http\Locale;
use OpenAccounts\Http\DateFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmountsTest extends TestCase
{
    public function testCurrencyPrecisionAndExactConversion(): void
    {
        self::assertSame('100', (string) Amounts::money('100', 'JPY'));
        self::assertSame('12.345', (string) Amounts::money('12.345', 'KWD'));
        self::assertSame('120.00', (string) Amounts::round(Amounts::money('100', 'EUR')->multipliedBy(Amounts::rate('1.20')), 'USD'));
        self::assertSame('0.01', (string) Amounts::round(BigDecimal::of('0.005'), 'USD'));
        self::assertSame('-0.01', (string) Amounts::round(BigDecimal::of('-0.005'), 'USD'));
    }

    /** @return list<array{string, string}> */
    public static function invalidAmounts(): array
    {
        return [['1.1', 'JPY'], ['1.0001', 'KWD'], ['0', 'USD'], ['-1', 'USD'], ['1e3', 'USD'], ['10000000000000000', 'USD'], ['1.000000001', 'USD'], ['1', 'ZZZ']];
    }

    #[DataProvider('invalidAmounts')]
    public function testInvalidMoneyFailsExplicitly(string $value, string $currency): void
    {
        $this->expectException(AccountingError::class);
        Amounts::money($value, $currency);
    }

    /** @return list<array{string}> */
    public static function invalidRates(): array
    {
        return [['0'], ['-1'], [''], ['1.0000000000001'], ['10000000000000000']];
    }

    #[DataProvider('invalidRates')]
    public function testInvalidRatesNeverDefaultToOne(string $value): void
    {
        $this->expectException(AccountingError::class);
        Amounts::rate($value);
    }

    public function testLocalizedDisplayDoesNotLoseLargeAmountDigits(): void
    {
        $locale = new Locale('de_DE');
        self::assertSame('$9.999.999.999.999.999,99', $locale->format('9999999999999999.99', 'USD'));
        self::assertSame('1234.56', $locale->parse('1234,56'));
        self::assertSame('$1,23,45,678.90', (new Locale('en_IN'))->format('12345678.90', 'USD'));
        self::assertSame('1234.56', $locale->parse('1.234,56'));
        self::assertSame('1234567.89', (new Locale('en'))->parse('1,234,567.89'));
        self::assertSame('12345678.90', (new Locale('en_IN'))->parse('1,23,45,678.90'));
        $this->expectException(AccountingError::class);
        $locale->parse('12.34,56');
    }

    public function testCurrencySymbolsRespectPrecisionAndExactValues(): void
    {
        $locale = new Locale('en');
        self::assertSame('฿1,234.50', $locale->format('1234.50', 'THB'));
        self::assertSame('-¥1,234', $locale->format('-1234', 'JPY'));
        self::assertSame('€12.34', $locale->format('12.34', 'EUR'));
        self::assertStringContainsString('12.345', $locale->format('12.345', 'KWD'));
        self::assertNotSame('', $locale->currencySymbol('KWD'));
        self::assertNotSame('', $locale->currencySymbol('CHF'));
    }

    public function testCsvEscapesTextFormulasButPreservesNegativeDecimals(): void
    {
        self::assertSame("'=CMD(),'@SUM(1),'-1+2,-12.50,\"Safe, name\"\r\n", Reports::csv([['=CMD()', '@SUM(1)', '-1+2', '-12.50', 'Safe, name']]));
    }

    public function testCalendarValidationRejectsNormalizedInvalidDate(): void
    {
        $this->expectException(AccountingError::class);
        Amounts::date('2025-02-29');
    }

    public function testOrganizationDateAndTimeFormatsRoundTripWithoutBrowserLocale(): void
    {
        foreach (['ymd' => '2026-10-12', 'dmy' => '12/10/2026', 'mdy' => '10/12/2026'] as $format => $display) {
            $date = new DateFormat($format, '24h', 'Asia/Bangkok');
            self::assertSame($display, $date->date('2026-10-12'));
            self::assertSame('2026-10-12', $date->parse($display, 'date'));
            self::assertSame('2026-10-12', $date->parse('2026-10-12', 'date'));
        }
        self::assertSame('13/10/2026 01:15:00 AM', (new DateFormat('dmy', '12h', 'Asia/Bangkok'))->timestamp('2026-10-12 18:15:00'));
        self::assertSame('10/2026', (new DateFormat('dmy', '24h', 'UTC'))->month('2026-10'));
    }

    public function testOrganizationDateFormatRejectsInvalidCalendarDates(): void
    {
        $this->expectException(AccountingError::class);
        (new DateFormat('dmy', '24h', 'UTC'))->parse('29/02/2025', 'date');
    }
}
