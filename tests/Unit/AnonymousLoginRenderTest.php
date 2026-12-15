<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

final class AnonymousLoginRenderTest extends TestCase
{
    public function testAnonymousLoginRendersWithoutDatabaseQueries(): void
    {
        foreach (['pdo_mysql', 'mbstring', 'intl'] as $extension) {
            if (!extension_loaded($extension)) {
                self::markTestSkipped('The application requires the '.$extension.' extension.');
            }
        }
        $root = dirname(__DIR__, 2);
        $config = new Config([
            'dsn' => 'unused', 'db_user' => '', 'db_password' => '', 'setup_token' => str_repeat('a', 64),
            'storage' => $root.'/storage', 'base_path' => '', 'production' => false, 'rewrite' => true,
        ], $root);
        $db = $this->createMock(PDO::class);
        $db->expects(self::never())->method('query');
        $app = new Application($db, $config);
        $session = $_SESSION ?? [];
        $_SESSION = [];
        try {
            $view = new \ReflectionMethod(Application::class, 'view');
            $response = $view->invoke($app, new Response(), 'login');
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('name="email"', (string) $response->getBody());
            self::assertStringContainsString('name="csrf"', (string) $response->getBody());
            self::assertStringNotContainsString('record-menu', (string) $response->getBody());
        } finally {
            $_SESSION = $session;
        }
    }
}
