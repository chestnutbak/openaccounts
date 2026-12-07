<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

final class UpdateTemplateTest extends TestCase
{
    public function testInstallFormRequiresKnownOlderRelease(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2).'/templates/updates.twig');
        self::assertIsString($template);
        $twig = new Environment(new ArrayLoader(['updates.twig' => $template, 'base.twig' => '{% block content %}{% endblock %}']), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        $updates = ['installed' => '2026-01-01', 'latest' => '2026-01-02', 'available' => true, 'error' => false];
        $html = $twig->render('updates.twig', ['updates' => $updates, 'csrf' => 'fixture-csrf']);
        self::assertStringContainsString('action="/admin/updates/install"', $html);
        self::assertStringContainsString('name="tag" value="2026-01-02"', $html);
        self::assertStringContainsString('name="csrf" value="fixture-csrf"', $html);
        $updates['installed'] = 'development';
        self::assertStringNotContainsString('action="/admin/updates/install"', $twig->render('updates.twig', ['updates' => $updates, 'csrf' => 'fixture-csrf']));
    }
}
