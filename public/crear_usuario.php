<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirRol([ROL_ADMIN]); // 1 = ADMINISTRADOR

$roles = $pdo->query("SELECT id_rol, nombre FROM roles ORDER BY id_rol")->fetchAll();
$idsValidos = array_map(fn($r) => (int)$r['id_rol'], $roles);
$mensaje = '';
$exito = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfValidar();

    $usuario  = trim($_POST['usuario'] ?? '');
    $nombre   = trim($_POST['nombre'] ?? '');
    $password = $_POST['password'] ?? '';
    $idRol    = (int)($_POST['id_rol'] ?? 0);

    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $usuario)) {
        $mensaje = 'Usuario inválido (3 a 50 caracteres: letras, números, _ . -).';
    } elseif ($nombre === '' || mb_strlen($nombre) > 100) {
        $mensaje = 'El nombre es obligatorio (máximo 100 caracteres).';
    } elseif (!preg_match('/^\d{6}$/', $password)) {
        $mensaje = 'La contraseña debe contener exactamente 6 números.';
    } elseif (!in_array($idRol, $idsValidos, true)) {
        $mensaje = 'Rol inválido.';
    } else {
        try {
            $pdo->prepare(
                "INSERT INTO usuarios (usuario, password, nombre, id_rol)
                 VALUES (:usuario, :password, :nombre, :id_rol)"
            )->execute([
                'usuario'  => $usuario,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'nombre'   => $nombre,
                'id_rol'   => $idRol,
            ]);
            $exito = true;
            $mensaje = 'Usuario creado correctamente.';
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $mensaje = 'Ese nombre de usuario ya existe.';
            } else {
                error_log('crear_usuario: ' . $e->getMessage());
                $mensaje = 'No se pudo crear el usuario.';
            }
        }
    }
}
encabezado('Crear usuario');
?>

    <?php if ($mensaje): ?>
        <div class="alert alert-<?= $exito ? 'success' : 'danger' ?>"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm col-md-6">
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">

                <label class="form-label">Usuario</label>
                <input class="form-control mb-3" name="usuario" required maxlength="50">

                <label class="form-label">Nombre completo</label>
                <input class="form-control mb-3" name="nombre" required maxlength="100">

                <label class="form-label">Contraseña numérica (6 dígitos)</label>
                <input class="form-control mb-3" name="password" type="password" inputmode="numeric"
                       pattern="[0-9]{6}" minlength="6" maxlength="6" required autocomplete="new-password">

                <label class="form-label">Rol</label>
                <select class="form-select mb-3" name="id_rol" required>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= (int)$r['id_rol'] ?>"><?= htmlspecialchars($r['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="btn btn-success w-100">Crear usuario</button>
            </form>
        </div>
    </div>
<?php pie(); ?>
