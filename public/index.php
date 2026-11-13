<?php

declare(strict_types=1);

// For public_html deployments, set this to the private application directory.
$root = dirname(__DIR__);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (!is_file($root.'/config/local.php') || !is_file($root.'/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('OpenAccounts configuration or dependencies are missing. Follow the private configuration and deployment instructions in docs/hosting.md.');
}

try {
    require $root.'/vendor/autoload.php';
    $config = new OpenAccounts\Infrastructure\Config(require $root.'/config/local.php', $root);
    ini_set('error_log', $config->string('storage').'/application.log');
    if ($config->boolean('production') && ($_SERVER['HTTPS'] ?? '') !== 'on') {
        throw new RuntimeException('HTTPS is required in production. Configure TLS directly or a trusted server HTTPS mapping.');
    }
    $sessionPath = $config->string('storage').'/sessions';
    if (!is_dir($sessionPath) && !mkdir($sessionPath, 0700)) {
        throw new RuntimeException('Cannot create session storage.');
    }
    session_save_path($sessionPath);
    ini_set('session.use_strict_mode', '1');
    session_name('openaccounts');
    session_set_cookie_params([
        'httponly' => true, 'secure' => $config->boolean('production'),
        'samesite' => 'Lax', 'path' => $config->string('base_path').'/', 'lifetime' => 0,
    ]);
    if (!session_start()) {
        throw new RuntimeException('Cannot start session.');
    }
    $db = OpenAccounts\Infrastructure\Database::connect($config->string('dsn'), $config->string('db_user'), $config->string('db_password'));
    $application = new OpenAccounts\Http\Application($db, $config);
    $app = Slim\Factory\AppFactory::create();
    $app->addBodyParsingMiddleware();
    $app->map(['GET', 'POST'], '/{path:.*}', [$application, 'handle']);
    $app->run();
} catch (Throwable $e) {
    error_log(get_class($e).': '.$e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OpenAccounts cannot start. Check hosting requirements and private configuration. Details are in the server/private error log.';
}
