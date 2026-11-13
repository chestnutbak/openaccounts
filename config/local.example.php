<?php

declare(strict_types=1);

return [
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=openaccounts;charset=utf8mb4',
    'db_user' => 'openaccounts',
    'db_password' => 'CHANGE_ME',
    'setup_token' => 'REPLACE_WITH_64_RANDOM_HEX_CHARACTERS',
    'storage' => dirname(__DIR__).DIRECTORY_SEPARATOR.'storage',
    'base_path' => '',
    'rewrite' => true,
    'production' => true,
];
