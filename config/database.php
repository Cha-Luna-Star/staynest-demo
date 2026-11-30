<?php
return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => [
            'driver' => 'mysql', 'host' => 'mysql', 'database' => getenv('SERVICE'),
            'username' => getenv('SERVICE'), 'password' => getenv('DB_PASSWORD'),
            'charset' => 'utf8mb4', 'timezone' => '+00:00',
        ],
    ],
];
