<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirLogin();
$esAdmin = esAdmin();

function txt(array $in, string $k): string {
    return (isset($in[$k]) && is_string($in[$k])) ? trim($in[$k]) : '';
}

function validarCliente(array $in): array {
    $d = [];
    foreach (['nombre', 'apellidos', 'telefono', 'correo', 'rfc'] as $k) {
        $d[$k] = txt($in, $k);
    }
    $d['rfc'] = mb_strtoupper($d['rfc']);
    $e = [];
    if ($d['nombre'] === '' || mb_strlen($d['nombre']) > 100) {
        $e[] = 'El nombre es obligatorio (máximo 100 caracteres).';
    }
    if ($d['apellidos'] === '' || mb_strlen($d['apellidos']) > 100) {
        $e[] = 'Los apellidos son obligatorios (máximo 100 caracteres).';
    }
    if ($d['telefono'] !== '' && !preg_match('/^[0-9 +()-]{7,20}$/', $d['telefono'])) {
        $e[] = 'Teléfono inválido (7 a 20 caracteres: dígitos, espacios, + ( ) -).';
    }
    if ($d['correo'] !== '' && (mb_strlen($d['correo']) > 100 || !filter_var($d['correo'], FILTER_VALIDATE_EMAIL))) {
        $e[] = 'Correo inválido.';
    }
    if ($d['rfc'] !== '' && !preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', $d['rfc'])) {
        $e[] = 'RFC inválido (formato: 4 letras, 6 dígitos y 3 caracteres).';
    }
    return [$d, $e];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfValidar();
    $accion = txt($_POST, 'accion');
    $id     = filter_var($_POST['id_cliente'] ?? null, FILTER_VALIDATE_INT);

    if ($accion === 'baja') {
        exigirRol([ROL_ADMIN]);
        if ($id) {
            $pdo->prepare("UPDATE clientes SET estado = 0 WHERE id_cliente = :id")->execute(['id' => $id]);
            flash('success', 'Cliente dado de baja.');
        }
    } elseif ($accion === 'crear' || ($accion === 'editar' && $id)) {
        [$d, $errores] = validarCliente($_POST);
        if ($errores) {
            flash('danger', implode(' ', $errores));
            header('Location: clientes.php' . ($accion === 'editar' ? '?editar=' . $id : ''));
            exit;
        }
        $params = [
            'nombre'    => $d['nombre'],
            'apellidos' => $d['apellidos'],
            'telefono'  => $d['telefono'] === '' ? null : $d['telefono'],
            'correo'    => $d['correo'] === '' ? null : $d['correo'],
            'rfc'       => $d['rfc'] === '' ? null : $d['rfc'],
        ];
        try {
            if ($accion === 'crear') {
                $pdo->prepare(
                    "INSERT INTO clientes (nombre, apellidos, telefono, correo, rfc)
                     VALUES (:nombre, :apellidos, :telefono, :correo, :rfc)"
                )->execute($params);
                flash('success', 'Cliente creado.');
            } else {
                $params['id'] = $id;
                $pdo->prepare(
                    "UPDATE clientes SET nombre = :nombre, apellidos = :apellidos, telefono = :telefono,
                            correo = :correo, rfc = :rfc
                     WHERE id_cliente = :id AND estado = 1"
                )->execute($params);
                flash('success', 'Cliente actualizado.');
            }
        } catch (PDOException $e) {
            error_log('clientes: ' . $e->getMessage());
            flash('danger', 'No se pudo completar la operación.');
        }
    }
    header('Location: clientes.php');
    exit;
}

// Búsqueda parametrizada
$q = mb_substr(txt($_GET, 'q'), 0, 100);
$like = '%' . addcslashes($q, '%_\\') . '%';

$stmt = $pdo->prepare(
    "SELECT id_cliente, nombre, apellidos, telefono, correo, rfc
     FROM clientes
     WHERE estado = 1
       AND (nombre LIKE :b1 OR apellidos LIKE :b2)
     ORDER BY apellidos, nombre
     LIMIT 50"
);
$stmt->execute(['b1' => $like, 'b2' => $like]);
$clientes = $stmt->fetchAll();

$editar = null;
if (isset($_GET['editar']) && ($idEd = filter_var($_GET['editar'], FILTER_VALIDATE_INT))) {
    $st = $pdo->prepare(
        "SELECT id_cliente, nombre, apellidos, telefono, correo, rfc
         FROM clientes WHERE id_cliente = :id AND estado = 1"
    );
    $st->execute(['id' => $idEd]);
    $editar = $st->fetch() ?: null;
}
$v = fn(string $k) => htmlspecialchars((string)($editar[$k] ?? ''));
$flash = flashTomar();
encabezado('Clientes');
?>

    <?php if ($flash): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo']) ?>"><?= htmlspecialchars($flash['msg']) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm mb-4"><div class="card-body">
        <h5><?= $editar ? 'Editar cliente' : 'Nuevo cliente' ?></h5>
        <form method="post" class="row g-2">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="accion" value="<?= $editar ? 'editar' : 'crear' ?>">
            <?php if ($editar): ?>
                <input type="hidden" name="id_cliente" value="<?= (int)$editar['id_cliente'] ?>">
            <?php endif; ?>
            <div class="col-md-3"><input class="form-control" name="nombre" placeholder="Nombre" required maxlength="100" value="<?= $v('nombre') ?>"></div>
            <div class="col-md-3"><input class="form-control" name="apellidos" placeholder="Apellidos" required maxlength="100" value="<?= $v('apellidos') ?>"></div>
            <div class="col-md-2"><input class="form-control" name="telefono" placeholder="Teléfono" maxlength="20" value="<?= $v('telefono') ?>"></div>
            <div class="col-md-2"><input class="form-control" name="correo" placeholder="Correo" maxlength="100" value="<?= $v('correo') ?>"></div>
            <div class="col-md-2"><input class="form-control" name="rfc" placeholder="RFC" maxlength="13" value="<?= $v('rfc') ?>"></div>
            <div class="col-12">
                <button class="btn btn-success"><?= $editar ? 'Actualizar' : 'Agregar' ?></button>
                <?php if ($editar): ?><a href="clientes.php" class="btn btn-outline-secondary">Cancelar</a><?php endif; ?>
            </div>
        </form>
    </div></div>

    <form method="get" class="row g-2 mb-3">
        <div class="col-md-8">
            <input class="form-control" name="q" maxlength="100" placeholder="Buscar por nombre o apellidos"
                   value="<?= htmlspecialchars($q) ?>">
        </div>
        <div class="col-md-4">
            <button class="btn btn-dark">Buscar</button>
            <?php if ($q !== ''): ?><a href="clientes.php" class="btn btn-outline-secondary">Limpiar</a><?php endif; ?>
        </div>
    </form>

    <div class="card shadow-sm"><div class="card-body"><div class="table-responsive">
        <table class="table table-striped table-hover">
            <thead class="table-dark">
                <tr><th>ID</th><th>Cliente</th><th>Teléfono</th><th>Correo</th><th>RFC</th><th>Acciones</th></tr>
            </thead>
            <tbody>
            <?php foreach ($clientes as $c): ?>
                <tr>
                    <td><?= (int)$c['id_cliente'] ?></td>
                    <td><?= htmlspecialchars($c['apellidos'] . ', ' . $c['nombre']) ?></td>
                    <td><?= htmlspecialchars($c['telefono'] ?? '') ?></td>
                    <td><?= htmlspecialchars($c['correo'] ?? '') ?></td>
                    <td><?= htmlspecialchars($c['rfc'] ?? '') ?></td>
                    <td>
                        <a class="btn btn-sm btn-outline-primary" href="clientes.php?editar=<?= (int)$c['id_cliente'] ?>">Editar</a>
                        <?php if ($esAdmin): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('¿Dar de baja este cliente?');">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="accion" value="baja">
                            <input type="hidden" name="id_cliente" value="<?= (int)$c['id_cliente'] ?>">
                            <button class="btn btn-sm btn-outline-danger">Baja</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$clientes): ?>
                <tr><td colspan="6" class="text-center text-muted">No se encontraron clientes.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div></div>
<?php pie(); ?>
