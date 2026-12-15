<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;

final class DateFormat
{
    public function __construct(private string $dateFormat, private string $timeFormat, private string $timezone)
    {
        if (!in_array($dateFormat, ['ymd', 'dmy', 'mdy'], true)
            || !in_array($timeFormat, ['24h', '12h'], true)) {
            throw new \RuntimeException('The organization date or time format is invalid.');
        }
    }

    public function placeholder(): string
    {
        return match ($this->dateFormat) {
            'dmy' => 'DD/MM/YYYY',
            'mdy' => 'MM/DD/YYYY',
            default => 'YYYY-MM-DD',
        };
    }

    public function date(string $value): string
    {
        $date = Amounts::date($value);
        return match ($this->dateFormat) {
            'dmy' => substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4),
            'mdy' => substr($date, 5, 2).'/'.substr($date, 8, 2).'/'.substr($date, 0, 4),
            default => $date,
        };
    }

    public function parse(string $value, string $field): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $date = $value;
        } elseif ($this->dateFormat !== 'ymd' && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/D', $value, $parts)) {
            $date = $parts[3].'-'.($this->dateFormat === 'dmy' ? $parts[2].'-'.$parts[1] : $parts[1].'-'.$parts[2]);
        } else {
            throw new AccountingError('Enter a valid date in the organization date format.', field: $field);
        }
        try {
            return Amounts::date($date);
        } catch (AccountingError $e) {
            throw new AccountingError('Enter a valid date in the organization date format.', previous: $e, field: $field);
        }
    }

    public function timestamp(string $value): string
    {
        $utc = new \DateTimeZone('UTC');
        $timestamp = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $utc);
        if ($timestamp === false || $timestamp->format('Y-m-d H:i:s') !== $value) {
            throw new \RuntimeException('A stored timestamp is invalid.');
        }
        $local = $timestamp->setTimezone(new \DateTimeZone($this->timezone));
        return $this->date($local->format('Y-m-d')).' '.$local->format($this->timeFormat === '12h' ? 'h:i:s A' : 'H:i:s');
    }

    public function month(string $value): string
    {
        Amounts::date($value.'-01');
        return $this->dateFormat === 'ymd' ? $value : substr($value, 5, 2).'/'.substr($value, 0, 4);
    }
}
