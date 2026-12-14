<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirRol([ROL_ADMIN]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfValidar();
    $accion = is_string($_POST['accion'] ?? null) ? $_POST['accion'] : '';
    $id     = filter_var($_POST['id_categoria'] ?? null, FILTER_VALIDATE_INT);
    $nombre = is_string($_POST['nombre'] ?? null) ? trim($_POST['nombre']) : '';

    try {
        if ($accion === 'crear' || $accion === 'editar') {
            if ($nombre === '' || mb_strlen($nombre) > 100) {
                flash('danger', 'El nombre es obligatorio (máximo 100 caracteres).');
            } elseif ($accion === 'crear') {
                $pdo->prepare("INSERT INTO categorias (nombre) VALUES (:nombre)")
                    ->execute(['nombre' => $nombre]);
                flash('success', 'Categoría creada.');
            } elseif ($id) {
                $pdo->prepare("UPDATE categorias SET nombre = :nombre WHERE id_categoria = :id")
                    ->execute(['nombre' => $nombre, 'id' => $id]);
                flash('success', 'Categoría actualizada.');
            }
        } elseif ($accion === 'baja' && $id) {
            $pdo->prepare("UPDATE categorias SET estado = 0 WHERE id_categoria = :id")
                ->execute(['id' => $id]);
            flash('success', 'Categoría dada de baja.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            flash('danger', 'Ya existe una categoría con ese nombre.');
        } else {
            error_log('categorias: ' . $e->getMessage());
            flash('danger', 'No se pudo completar la operación.');
        }
    }
    header('Location: categorias.php');
    exit;
}

$editar = null;
if (isset($_GET['editar']) && ($idEd = filter_var($_GET['editar'], FILTER_VALIDATE_INT))) {
    $st = $pdo->prepare("SELECT id_categoria, nombre FROM categorias WHERE id_categoria = :id AND estado = 1");
    $st->execute(['id' => $idEd]);
    $editar = $st->fetch() ?: null;
}

$categorias = $pdo->query(
    "SELECT id_categoria, nombre FROM categorias WHERE estado = 1 ORDER BY nombre"
)->fetchAll();
$flash = flashTomar();
encabezado('Categorías');
?>

    <?php if ($flash): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo']) ?>"><?= htmlspecialchars($flash['msg']) ?></div>
    <?php endif; ?>

    <form method="post" class="row g-2 mb-4">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="<?= $editar ? 'editar' : 'crear' ?>">
        <?php if ($editar): ?>
            <input type="hidden" name="id_categoria" value="<?= (int)$editar['id_categoria'] ?>">
        <?php endif; ?>
        <div class="col-md-8">
            <input class="form-control" name="nombre" required maxlength="100" placeholder="Nombre de la categoría (p. ej. Antibióticos)"
                   value="<?= htmlspecialchars($editar['nombre'] ?? '') ?>">
        </div>
        <div class="col-md-4">
            <button class="btn btn-success"><?= $editar ? 'Actualizar' : 'Agregar' ?></button>
            <?php if ($editar): ?><a href="categorias.php" class="btn btn-outline-secondary">Cancelar</a><?php endif; ?>
        </div>
    </form>

    <div class="card shadow-sm"><div class="card-body">
        <table class="table table-striped table-hover mb-0">
            <thead class="table-dark"><tr><th>ID</th><th>Nombre</th><th>Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($categorias as $c): ?>
                <tr>
                    <td><?= (int)$c['id_categoria'] ?></td>
                    <td><?= htmlspecialchars($c['nombre']) ?></td>
                    <td>
                        <a class="btn btn-sm btn-outline-primary" href="categorias.php?editar=<?= (int)$c['id_categoria'] ?>">Editar</a>
                        <form method="post" class="d-inline" onsubmit="return confirm('¿Dar de baja esta categoría?');">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="accion" value="baja">
                            <input type="hidden" name="id_categoria" value="<?= (int)$c['id_categoria'] ?>">
                            <button class="btn btn-sm btn-outline-danger">Baja</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$categorias): ?>
                <tr><td colspan="3" class="text-center text-muted">No hay categorías.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>
<?php pie(); ?>
