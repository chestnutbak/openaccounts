<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

final class AccountingError extends \DomainException
{
    public function __construct(string $message, int $code = 0, ?\Throwable $previous = null, public readonly ?string $field = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
