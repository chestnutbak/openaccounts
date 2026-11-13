<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;

final class Amounts
{
    public static function currency(string $code): Currency
    {
        if (!preg_match('/^[A-Z]{3}$/D', $code)) {
            throw new AccountingError('Use an ISO currency code such as USD.');
        }
        try {
            $currency = Currency::of($code);
        } catch (\Brick\Money\Exception\UnknownCurrencyException $e) {
            throw new AccountingError('Unknown currency.', 0, $e);
        }
        if ($currency->getDefaultFractionDigits() > 8) {
            throw new AccountingError('This currency has no supported monetary precision.');
        }
        return $currency;
    }

    public static function decimal(string $value, int $scale = 8, int $integerDigits = 16): BigDecimal
    {
        if (!preg_match('/^-?\d{1,'.$integerDigits.'}(?:\.\d{1,'.$scale.'})?$/D', $value)) {
            throw new AccountingError('Amount is outside the supported precision or range. Use decimal digits, without separators.');
        }
        return BigDecimal::of($value);
    }

    public static function money(string $value, string $currency, bool $positive = true): BigDecimal
    {
        $amount = self::decimal($value);
        try {
            $amount = $amount->toScale(self::currency($currency)->getDefaultFractionDigits(), RoundingMode::Unnecessary);
        } catch (\Brick\Math\Exception\RoundingNecessaryException $e) {
            throw new AccountingError('Amount has too many fractional digits for its currency.', 0, $e);
        }
        if ($positive && !$amount->isPositive()) {
            throw new AccountingError('Amount must be positive.');
        }
        return $amount;
    }

    public static function rate(string $value): BigDecimal
    {
        $rate = self::decimal($value, 12);
        if (!$rate->isPositive()) {
            throw new AccountingError('Exchange rate must be positive.');
        }
        return $rate;
    }

    public static function round(BigDecimal $value, string $currency): BigDecimal
    {
        $rounded = $value->toScale(self::currency($currency)->getDefaultFractionDigits(), RoundingMode::HalfUp);
        self::decimal((string) $rounded);
        return $rounded;
    }

    public static function date(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '1000-01-01' || $date > '9999-12-31') {
            throw new AccountingError('Use a valid accounting date in YYYY-MM-DD format.');
        }
        return $date;
    }
}
