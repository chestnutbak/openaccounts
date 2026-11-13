<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use NumberFormatter;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;

final class Locale
{
    private NumberFormatter $formatter;

    public function __construct(private string $locale)
    {
        $this->formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
    }

    public function direction(): string
    {
        return preg_match('/^(ar|fa|he|ur)([_-]|$)/', $this->locale) ? 'rtl' : 'ltr';
    }

    public function separator(): string
    {
        return $this->formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
    }

    public function parse(string $value): string
    {
        $separator = preg_quote($this->separator(), '/');
        if (!preg_match('/^-?\d+(?:'.$separator.'\d+)?$/Du', trim($value))) {
            throw new AccountingError('Use decimal digits with the locale decimal separator and no grouping separators.');
        }
        return str_replace($this->separator(), '.', trim($value));
    }

    public function format(string $value, string $currency): string
    {
        $decimal = BigDecimal::of($value)->toScale(Amounts::currency($currency)->getDefaultFractionDigits(), RoundingMode::Unnecessary);
        $parts = explode('.', (string) $decimal->abs());
        $digits = $parts[0];
        $primary = (int) $this->formatter->getAttribute(NumberFormatter::GROUPING_SIZE);
        $secondary = (int) $this->formatter->getAttribute(NumberFormatter::SECONDARY_GROUPING_SIZE);
        $groups = [];
        $size = $primary > 0 ? $primary : strlen($digits);
        while (strlen($digits) > $size) {
            array_unshift($groups, substr($digits, -$size));
            $digits = substr($digits, 0, -$size);
            $size = $secondary > 0 ? $secondary : $size;
        }
        array_unshift($groups, $digits);
        return ($decimal->isNegative() ? $this->formatter->getSymbol(NumberFormatter::MINUS_SIGN_SYMBOL) : '')
            .implode($this->formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), $groups)
            .(isset($parts[1]) ? $this->separator().$parts[1] : '').' '.$currency;
    }
}
