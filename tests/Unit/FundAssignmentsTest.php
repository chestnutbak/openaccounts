<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Infrastructure\FundAssignments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class FundAssignmentsTest extends TestCase
{
    public function testValidAssignmentsAreCanonicalized(): void
    {
        self::assertSame([], FundAssignments::parse([]));
        self::assertSame([2, 9], FundAssignments::parse(['9', '2']));
    }

    public function testStagingFormShowsNoEnabledScopedRoles(): void
    {
        $root = dirname(__DIR__, 2);
        $loader = new FilesystemLoader($root.'/templates');
        $loader->addPath($root.'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
        $catalog = require $root.'/translations/en.php';
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => $catalog[$key]));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => $path));
        $html = $twig->render('users.twig', [
            'language' => 'en', 'direction' => 'ltr', 'user' => ['role' => 'admin'],
            'company' => ['name' => 'Fixture', 'base_currency' => 'USD'],
            'record' => null, 'csrf' => 'token', 'current_path' => '/users',
            'notice' => null, 'updates' => null, 'recovery_count' => 0,
            'recovery_notice_enabled' => false, 'corrections_available' => false,
            'data_entry_available' => true, 'fund_assignments_available' => true,
            'users' => [['id' => 2, 'name' => 'Reader', 'email' => 'reader@example.test', 'role' => 'reader']],
            'assignment_funds' => [['id' => 4, 'name' => '<Designated>', 'account' => 'Bank'], ['id' => 5, 'name' => 'Other', 'account' => 'Cash']],
            'fund_assignments' => [2 => [4]],
        ]);
        self::assertStringContainsString('name="funds[]" value="4" checked', $html);
        self::assertStringContainsString('name="funds[]" value="5"', $html);
        self::assertStringContainsString('&lt;Designated&gt;', $html);
        self::assertStringContainsString('assignments grant no access', $html);
        self::assertStringNotContainsString('value="fund_lead"', $html);
        self::assertStringNotContainsString('value="board_viewer"', $html);
    }

    #[DataProvider('invalidAssignments')]
    public function testMalformedAssignmentsAreRejected(mixed $value): void
    {
        $this->expectException(AccountingError::class);
        FundAssignments::parse($value);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidAssignments(): iterable
    {
        yield 'scalar' => ['1'];
        yield 'associative' => [['fund' => '1']];
        yield 'integer' => [[1]];
        yield 'zero' => [['0']];
        yield 'leading zero' => [['01']];
        yield 'negative' => [['-1']];
        yield 'duplicate' => [['1', '1']];
        yield 'nested' => [[['1']]];
        yield 'overflow' => [['999999999999999999999999999']];
        yield 'too many' => [array_fill(0, 1001, '1')];
    }
}
