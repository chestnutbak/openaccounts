<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use NumberFormatter;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;
use ResourceBundle;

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
        $grouping = $this->formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
        $primary = (int) $this->formatter->getAttribute(NumberFormatter::GROUPING_SIZE);
        $secondary = (int) $this->formatter->getAttribute(NumberFormatter::SECONDARY_GROUPING_SIZE);
        $secondary = $secondary > 0 ? $secondary : $primary;
        $grouped = $primary > 0 && $secondary > 0 && $grouping !== $this->separator()
            ? '|\\d{1,'.$secondary.'}(?:'.preg_quote($grouping, '/').'\\d{'.$secondary.'})*'.preg_quote($grouping, '/').'\\d{'.$primary.'}'
            : '';
        $value = trim($value);
        if (!preg_match('/^-?(?:\\d+'.$grouped.')(?:'.$separator.'\\d+)?$/Du', $value)) {
            throw new AccountingError('Enter a valid number using the organization number format.');
        }
        return str_replace($this->separator(), '.', str_replace($grouping, '', $value));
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
            .$this->currencySymbol($currency).implode($this->formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), $groups)
            .(isset($parts[1]) ? $this->separator().$parts[1] : '');
    }

    public function currencySymbol(string $currency): string
    {
        Amounts::currency($currency);
        $bundle = ResourceBundle::create($this->locale, 'ICUDATA-curr');
        $narrow = $bundle?->get('Currencies%narrow');
        $symbol = $narrow instanceof ResourceBundle ? $narrow->get($currency) : null;
        if (is_string($symbol) && $symbol !== '') {
            return $symbol;
        }
        $formatter = new NumberFormatter($this->locale, NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $symbol = $formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        if ($symbol === $currency) {
            $native = new NumberFormatter('ar', NumberFormatter::CURRENCY);
            $native->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
            $symbol = $native->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        }
        return $symbol;
    }
}
