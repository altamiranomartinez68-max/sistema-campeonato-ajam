<?php
// conexion.php — Conexión segura PDO para Render/Aiven y entorno local XAMPP

$host    = trim((string)getenv('DB_HOST'));
$port    = trim((string)getenv('DB_PORT')) ?: '3306';
$db      = trim((string)getenv('DB_NAME'));
$user    = trim((string)getenv('DB_USER'));
$pass    = (string)getenv('DB_PASS');
$ssl_ca  = trim((string)getenv('DB_SSL_CA'));
$charset = 'utf8mb4';

// Fallback automático para entorno local (XAMPP)
if ($host === '') {
    $host = '127.0.0.1';
    $port = '3306';
    $db   = 'campeonato_db';
    $user = 'root';
    $pass = '';
}

$dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

// Soporte opcional de certificado CA para Aiven/TLS estricto
if ($ssl_ca !== '' && file_exists($ssl_ca) && defined('PDO::MYSQL_ATTR_SSL_CA')) {
    $options[PDO::MYSQL_ATTR_SSL_CA] = $ssl_ca;
}

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    error_log('[L.I.D.A.M. DB Error] ' . $e->getMessage());
    http_response_code(503);
    die('Error temporal de conexión con la base de datos. Verifique la configuración del servidor e intente nuevamente.');
}
