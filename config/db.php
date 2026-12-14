<?php
declare(strict_types=1);

ini_set('display_errors', '0');          // nunca mostrar errores PHP/SQL al usuario
ini_set('log_errors', '1');              // se registran en apache\logs\error.log
ini_set('session.use_strict_mode', '1'); // rechaza IDs de sesión no emitidos por el servidor
ini_set('session.use_only_cookies', '1'); // el ID de sesión nunca viaja en la URL

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);
    session_start();
}

$host = '127.0.0.1';
$db   = 'farmacia';
$user = 'farmacia_app';                // creado al final de database/farmacia.sql
$pass = 'Farmacia_Clave_Larga_2026!';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Conexión BD: ' . $e->getMessage());
    exit('Error de conexión a la base de datos.');
}