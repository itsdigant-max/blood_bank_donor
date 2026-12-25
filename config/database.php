<?php
/**
 * MySQL PDO database configuration.
 *
 * Reads environment variables when set, falling back to local XAMPP/WAMP/Laragon defaults.
 */

$readEnv = static function (string ...$keys): ?string {
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false) {
            return (string)$val;
        }
        if (array_key_exists($key, $_ENV)) {
            return (string)$_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return (string)$_SERVER[$key];
        }
    }
    return null;
};

$host = $readEnv('DB_HOST', 'MYSQLHOST');
$port = $readEnv('DB_PORT', 'MYSQLPORT');
$db   = $readEnv('DB_NAME', 'MYSQLDATABASE', 'MYSQL_DATABASE');
$user = $readEnv('DB_USER', 'MYSQLUSER');
$pass = $readEnv('DB_PASS', 'MYSQLPASSWORD', 'MYSQL_ROOT_PASSWORD');

return [
    'host'    => ($host !== null && $host !== '') ? $host : 'localhost',
    'port'    => ($port !== null && $port !== '') ? (int)$port : 3306,
    'db'      => ($db !== null && $db !== '') ? $db : 'bloodbank',
    'user'    => ($user !== null && $user !== '') ? $user : 'root',
    'pass'    => $pass ?? '',
    'charset' => 'utf8mb4',
];
