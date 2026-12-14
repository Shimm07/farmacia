<?php
require_once __DIR__ . '/../includes/auth.php';

if (isset($_SESSION['id_usuario'])) {
    header('Location: dashboard.php');
    exit;
}

function registrarLogin(PDO $pdo, int $id, string $usuario, string $resultado, ?string $ip): void {
    try {
        $pdo->prepare(
            "INSERT INTO logins (id_usuario, usuario, resultado, ip)
             VALUES (:id, :usuario, :resultado, :ip)"
        )->execute(['id' => $id, 'usuario' => $usuario, 'resultado' => $resultado, 'ip' => $ip]);
    } catch (PDOException $e) {
        error_log('No se pudo registrar el login: ' . $e->getMessage());
    }
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario  = trim($_POST['usuario'] ?? '');
    $password = $_POST['password'] ?? '';
    $ip       = $_SERVER['REMOTE_ADDR'] ?? null;

    if ($usuario === '' || mb_strlen($usuario) > 50) {
        $error = 'Credenciales incorrectas.';
    } elseif (!preg_match('/^\d{6}$/', $password)) {
        $error = 'La contraseña debe contener exactamente 6 números.';
    } else {
        $stmt = $pdo->prepare(
            "SELECT u.id_usuario, u.usuario, u.nombre, u.password,
                    r.id_rol, r.nombre AS rol
             FROM usuarios u
             INNER JOIN roles r ON r.id_rol = u.id_rol
             WHERE u.usuario = :usuario AND u.estado = 1
             LIMIT 1"
        );
        $stmt->execute(['usuario' => $usuario]);
        $row = $stmt->fetch();

        if ($row && password_verify($password, $row['password'])) {
            session_regenerate_id(true);
            $_SESSION['id_usuario'] = (int)$row['id_usuario'];
            $_SESSION['usuario']    = $row['usuario'];
            $_SESSION['nombre']     = $row['nombre'];
            $_SESSION['id_rol']     = (int)$row['id_rol'];
            $_SESSION['rol']        = $row['rol'];
            registrarLogin($pdo, (int)$row['id_usuario'], $row['usuario'], 'EXITOSO', $ip);
            header('Location: dashboard.php');
            exit;
        }

        if ($row) {
            registrarLogin($pdo, (int)$row['id_usuario'], $row['usuario'], 'FALLIDO', $ip);
        }
        $error = 'Credenciales incorrectas.';
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <title>Login - <?= htmlspecialchars(NOMBRE_FARMACIA) ?></title>
</head>
<body style="background:#e8f5ee">
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="card shadow">
                <div class="card-body">
                    <h2 class="mb-1 text-center" style="color:#0f7a4a"><?= htmlspecialchars(NOMBRE_FARMACIA) ?></h2>
                    <p class="text-center text-muted mb-4">Punto de venta</p>

                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>

                    <form method="post">
                        <label class="form-label">Usuario</label>
                        <input class="form-control mb-3" name="usuario" required maxlength="50"
                               autocomplete="username" autofocus>

                        <label class="form-label">Contraseña numérica</label>
                        <input class="form-control mb-3" name="password" type="password"
                               inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6"
                               required autocomplete="current-password">

                        <button type="submit" class="btn btn-success w-100">Ingresar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>
</body>
</html>