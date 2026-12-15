<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Infrastructure\DataEntryPreferences;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DataEntryPreferencesTest extends TestCase
{
    public function testInputOrdersAndTogglesOnlyAllowedCards(): void
    {
        self::assertSame([
            ['type' => 'recent', 'visible' => true],
            ['type' => 'summary', 'visible' => false],
            ['type' => 'missing', 'visible' => true],
        ], DataEntryPreferences::fromInput([
            'csrf' => 'token', 'action' => 'save', 'order' => ['summary' => '2', 'missing' => '3', 'recent' => '1'],
            'visible' => ['recent' => '1', 'missing' => '1'],
        ]));
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidInputs')]
    public function testInputRejectsUnsafeWidgetsAndFilters(array $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DataEntryPreferences::fromInput($input);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidInputs(): iterable
    {
        $valid = ['order' => ['summary' => '1', 'missing' => '2', 'recent' => '3'], 'visible' => ['summary' => '1']];
        yield 'duplicate order' => [array_replace($valid, ['order' => ['summary' => '1', 'missing' => '1', 'recent' => '3']])];
        yield 'missing widget' => [array_replace($valid, ['order' => ['summary' => '1', 'recent' => '3']])];
        yield 'privileged widget' => [array_replace($valid, ['order' => ['summary' => '1', 'recent' => '2', 'snapshot' => '3']])];
        yield 'privileged visible widget' => [array_replace($valid, ['visible' => ['snapshot' => '1']])];
        yield 'forged filter' => [$valid + ['filters' => ['fund_id' => '1']]];
        yield 'forged user' => [$valid + ['user_id' => '1']];
        yield 'bad checkbox' => [array_replace($valid, ['visible' => ['summary' => ['1']]])];
        yield 'bad rank type' => [array_replace($valid, ['order' => ['summary' => 1, 'missing' => '2', 'recent' => '3']])];
    }

    public function testStoredUntrustedWidgetsAreRejected(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchColumn')->willReturn('[{"type":"snapshot","visible":true},{"type":"missing","visible":true},{"type":"recent","visible":true}]');
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);
        $this->expectException(\UnexpectedValueException::class);
        (new DataEntryPreferences($db))->load(1);
    }
}
