<?php
require_once __DIR__ . '/../config/db.php';

const BASE_URL        = '/farmacia/public';
const NOMBRE_FARMACIA = 'Farmacia San Rafael';   // cámbialo por el nombre de tu farmacia
const ROL_ADMIN       = 1;

function esAdmin(): bool {
    return (int)($_SESSION['id_rol'] ?? 0) === ROL_ADMIN;
}

function exigirLogin(): void {
    if (!isset($_SESSION['id_usuario'])) {
        header('Location: ' . BASE_URL . '/index.php');
        exit;
    }
}

function exigirRol(array $rolesPermitidos): void {
    exigirLogin();
    if (!in_array((int)$_SESSION['id_rol'], $rolesPermitidos, true)) {
        http_response_code(403);
        exit('Acceso denegado');
    }
}

function csrfToken(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfValidar(): void {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(403);
        exit('Token CSRF inválido');
    }
}

function flash(string $tipo, string $msg): void {
    $_SESSION['flash'] = ['tipo' => $tipo, 'msg' => $msg];
}

function flashTomar(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Lee un campo de texto de $_GET/$_POST de forma segura. */
function campo(array $in, string $k): string {
    return (isset($in[$k]) && is_string($in[$k])) ? trim($in[$k]) : '';
}

/** Registra un evento en la bitácora (ventas, altas, bajas, etc.). */
function registrarEvento(PDO $pdo, string $evento, string $descripcion): void {
    $pdo->prepare(
        "INSERT INTO bitacora (id_usuario, usuario, evento, descripcion, ip)
         VALUES (:id, :u, :e, :d, :ip)"
    )->execute([
        'id' => $_SESSION['id_usuario'] ?? null,
        'u'  => $_SESSION['usuario'] ?? 'sistema',
        'e'  => $evento,
        'd'  => mb_substr($descripcion, 0, 255),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}
