<?php
/**
 * MySQL PDO database configuration.
 *
 * Reads environment variables when set, falling back to local XAMPP/WAMP/Laragon defaults.
 */

return [
    'host'    => getenv('DB_HOST') ?: 'localhost',
    'port'    => (int)(getenv('DB_PORT') ?: 3306),
    'db'      => getenv('DB_NAME') ?: 'bloodbank',
    'user'    => getenv('DB_USER') ?: 'root',
    'pass'    => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '',
    'charset' => 'utf8mb4',
];
