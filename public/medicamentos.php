<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirLogin();
$esAdmin = esAdmin();

$categorias = $pdo->query(
    "SELECT id_categoria, nombre FROM categorias WHERE estado = 1 ORDER BY nombre"
)->fetchAll();
$idsCategoria = array_map(fn($c) => (int)$c['id_categoria'], $categorias);

function fechaValida(string $s): bool {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function validarMedicamento(array $in, array $idsCategoria): array {
    $d = [];
    foreach (['codigo', 'nombre', 'sustancia_activa', 'presentacion', 'laboratorio', 'precio',
              'stock', 'stock_minimo', 'lote', 'fecha_caducidad', 'id_categoria'] as $k) {
        $d[$k] = campo($in, $k);
    }
    $d['requiere_receta'] = isset($in['requiere_receta']) ? 1 : 0;
    $d['grava_iva']       = isset($in['grava_iva']) ? 1 : 0;

    $e = [];
    if (!preg_match('/^[A-Za-z0-9]{1,20}$/', $d['codigo'])) {
        $e[] = 'Código de barras inválido (1 a 20 letras o números).';
    }
    if ($d['nombre'] === '' || mb_strlen($d['nombre']) > 100) {
        $e[] = 'El nombre comercial es obligatorio (máximo 100 caracteres).';
    }
    foreach (['sustancia_activa' => 'La sustancia activa', 'presentacion' => 'La presentación',
              'laboratorio' => 'El laboratorio'] as $k => $txt) {
        if (mb_strlen($d[$k]) > 100) {
            $e[] = "$txt admite máximo 100 caracteres.";
        }
    }
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $d['precio'])) {
        $e[] = 'Precio inválido (número no negativo, máximo 2 decimales).';
    }
    if (!preg_match('/^\d{1,9}$/', $d['stock'])) {
        $e[] = 'Existencias inválidas (entero no negativo).';
    }
    if (!preg_match('/^\d{1,6}$/', $d['stock_minimo'])) {
        $e[] = 'Stock mínimo inválido (entero no negativo).';
    }
    if ($d['lote'] !== '' && !preg_match('/^[A-Za-z0-9-]{1,30}$/', $d['lote'])) {
        $e[] = 'Lote inválido (letras, números o guiones, máximo 30).';
    }
    if ($d['fecha_caducidad'] !== '' && !fechaValida($d['fecha_caducidad'])) {
        $e[] = 'Fecha de caducidad inválida.';
    }
    if ($d['id_categoria'] !== '' && !in_array((int)$d['id_categoria'], $idsCategoria, true)) {
        $e[] = 'Categoría inválida.';
    }
    return [$d, $e];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirRol([ROL_ADMIN]);
    csrfValidar();
    $accion = campo($_POST, 'accion');
    $id     = filter_var($_POST['id_medicamento'] ?? null, FILTER_VALIDATE_INT);

    if ($accion === 'baja' && $id) {
        $pdo->prepare("UPDATE medicamentos SET estado = 0 WHERE id_medicamento = :id")->execute(['id' => $id]);
        registrarEvento($pdo, 'BAJA_MEDICAMENTO', "Medicamento #$id dado de baja");
        flash('success', 'Medicamento dado de baja.');
    } elseif ($accion === 'crear' || ($accion === 'editar' && $id)) {
        [$d, $errores] = validarMedicamento($_POST, $idsCategoria);
        if ($errores) {
            flash('danger', implode(' ', $errores));
            header('Location: medicamentos.php' . ($accion === 'editar' ? '?editar=' . $id : ''));
            exit;
        }
        $nulo = fn(string $k) => $d[$k] === '' ? null : $d[$k];
        $params = [
            'codigo'           => $d['codigo'],
            'nombre'           => $d['nombre'],
            'sustancia_activa' => $nulo('sustancia_activa'),
            'presentacion'     => $nulo('presentacion'),
            'laboratorio'      => $nulo('laboratorio'),
            'id_categoria'     => $d['id_categoria'] === '' ? null : (int)$d['id_categoria'],
            'precio'           => $d['precio'],
            'stock'            => (int)$d['stock'],
            'stock_minimo'     => (int)$d['stock_minimo'],
            'lote'             => $nulo('lote'),
            'fecha_caducidad'  => $nulo('fecha_caducidad'),
            'requiere_receta'  => $d['requiere_receta'],
            'grava_iva'        => $d['grava_iva'],
        ];
        try {
            if ($accion === 'crear') {
                $pdo->prepare(
                    "INSERT INTO medicamentos (codigo, nombre, sustancia_activa, presentacion, laboratorio,
                            id_categoria, precio, stock, stock_minimo, lote, fecha_caducidad,
                            requiere_receta, grava_iva)
                     VALUES (:codigo, :nombre, :sustancia_activa, :presentacion, :laboratorio,
                            :id_categoria, :precio, :stock, :stock_minimo, :lote, :fecha_caducidad,
                            :requiere_receta, :grava_iva)"
                )->execute($params);
                registrarEvento($pdo, 'ALTA_MEDICAMENTO', "Alta de {$d['nombre']} ({$d['codigo']})");
                flash('success', 'Medicamento registrado.');
            } else {
                $params['id'] = $id;
                $pdo->prepare(
                    "UPDATE medicamentos SET codigo = :codigo, nombre = :nombre, sustancia_activa = :sustancia_activa,
                            presentacion = :presentacion, laboratorio = :laboratorio, id_categoria = :id_categoria,
                            precio = :precio, stock = :stock, stock_minimo = :stock_minimo, lote = :lote,
                            fecha_caducidad = :fecha_caducidad, requiere_receta = :requiere_receta,
                            grava_iva = :grava_iva
                     WHERE id_medicamento = :id AND estado = 1"
                )->execute($params);
                flash('success', 'Medicamento actualizado.');
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                flash('danger', 'Ya existe un medicamento con ese código de barras.');
            } else {
                error_log('medicamentos: ' . $e->getMessage());
                flash('danger', 'No se pudo completar la operación.');
            }
        }
    }
    header('Location: medicamentos.php');
    exit;
}

$editar = null;
if ($esAdmin && isset($_GET['editar']) && ($idEd = filter_var($_GET['editar'], FILTER_VALIDATE_INT))) {
    $st = $pdo->prepare(
        "SELECT id_medicamento, codigo, nombre, sustancia_activa, presentacion, laboratorio, id_categoria,
                precio, stock, stock_minimo, lote, fecha_caducidad, requiere_receta, grava_iva
         FROM medicamentos WHERE id_medicamento = :id AND estado = 1"
    );
    $st->execute(['id' => $idEd]);
    $editar = $st->fetch() ?: null;
}
$v = fn(string $k) => htmlspecialchars((string)($editar[$k] ?? ''));

// Búsqueda por nombre comercial, sustancia activa o código de barras
$q = mb_substr(campo($_GET, 'q'), 0, 100);
$like = '%' . addcslashes($q, '%_\\') . '%';
$st = $pdo->prepare(
    "SELECT id_medicamento, codigo, nombre, sustancia_activa, presentacion, laboratorio, categoria,
            precio, stock, stock_minimo, lote, fecha_caducidad, dias_para_caducar, requiere_receta, grava_iva
     FROM vista_medicamentos
     WHERE nombre LIKE :b1 OR sustancia_activa LIKE :b2 OR codigo LIKE :b3"
);
$st->execute(['b1' => $like, 'b2' => $like, 'b3' => $like]);
$medicamentos = $st->fetchAll();
$flash = flashTomar();

encabezado('Medicamentos');
mostrarFlash($flash);
?>

<?php if ($esAdmin): ?>
<div class="card shadow-sm mb-4"><div class="card-body">
    <h5><?= $editar ? 'Editar medicamento' : 'Nuevo medicamento' ?></h5>
    <form method="post" class="row g-2">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="<?= $editar ? 'editar' : 'crear' ?>">
        <?php if ($editar): ?>
            <input type="hidden" name="id_medicamento" value="<?= (int)$editar['id_medicamento'] ?>">
        <?php endif; ?>

        <div class="col-md-3"><label class="form-label small">Código de barras</label>
            <input class="form-control" name="codigo" required maxlength="20" value="<?= $v('codigo') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Nombre comercial</label>
            <input class="form-control" name="nombre" required maxlength="100" value="<?= $v('nombre') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Sustancia activa</label>
            <input class="form-control" name="sustancia_activa" maxlength="100" value="<?= $v('sustancia_activa') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Categoría</label>
            <select class="form-select" name="id_categoria">
                <option value="">Sin categoría</option>
                <?php foreach ($categorias as $c): ?>
                    <option value="<?= (int)$c['id_categoria'] ?>"
                        <?= ((string)($editar['id_categoria'] ?? '') === (string)$c['id_categoria']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select></div>

        <div class="col-md-4"><label class="form-label small">Presentación</label>
            <input class="form-control" name="presentacion" maxlength="100" placeholder="Tabletas 500 mg c/20" value="<?= $v('presentacion') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Laboratorio</label>
            <input class="form-control" name="laboratorio" maxlength="100" value="<?= $v('laboratorio') ?>"></div>
        <div class="col-md-2"><label class="form-label small">Lote</label>
            <input class="form-control" name="lote" maxlength="30" value="<?= $v('lote') ?>"></div>
        <div class="col-md-3"><label class="form-label small">Caducidad</label>
            <input class="form-control" type="date" name="fecha_caducidad" value="<?= $v('fecha_caducidad') ?>"></div>

        <div class="col-md-2"><label class="form-label small">Precio</label>
            <input class="form-control" name="precio" required inputmode="decimal" value="<?= $v('precio') ?>"></div>
        <div class="col-md-2"><label class="form-label small">Existencias</label>
            <input class="form-control" name="stock" required inputmode="numeric" value="<?= $v('stock') ?>"></div>
        <div class="col-md-2"><label class="form-label small">Stock mínimo</label>
            <input class="form-control" name="stock_minimo" required inputmode="numeric" value="<?= $editar ? $v('stock_minimo') : '5' ?>"></div>
        <div class="col-md-6 d-flex align-items-end gap-4">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="requiere_receta" id="receta"
                    <?= !empty($editar['requiere_receta']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="receta">Requiere receta médica</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="grava_iva" id="iva"
                    <?= !empty($editar['grava_iva']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="iva">Grava IVA 16 % (no es medicamento)</label>
            </div>
        </div>

        <div class="col-12">
            <button class="btn btn-success"><?= $editar ? 'Actualizar' : 'Agregar' ?></button>
            <?php if ($editar): ?><a href="medicamentos.php" class="btn btn-outline-secondary">Cancelar</a><?php endif; ?>
        </div>
    </form>
</div></div>
<?php endif; ?>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-8">
        <input class="form-control" name="q" maxlength="100" placeholder="Buscar por nombre, sustancia activa o código"
               value="<?= htmlspecialchars($q) ?>">
    </div>
    <div class="col-md-4">
        <button class="btn btn-dark">Buscar</button>
        <?php if ($q !== ''): ?><a href="medicamentos.php" class="btn btn-outline-secondary">Limpiar</a><?php endif; ?>
    </div>
</form>

<div class="card shadow-sm"><div class="card-body"><div class="table-responsive">
    <table class="table table-striped table-hover align-middle">
        <thead class="table-dark">
            <tr><th>Código</th><th>Medicamento</th><th>Presentación</th><th>Categoría</th><th>Precio</th>
                <th>Existencias</th><th>Lote / Caducidad</th>
                <?php if ($esAdmin): ?><th>Acciones</th><?php endif; ?></tr>
        </thead>
        <tbody>
        <?php foreach ($medicamentos as $m): ?>
            <?php $dias = $m['dias_para_caducar'] === null ? null : (int)$m['dias_para_caducar']; ?>
            <tr>
                <td class="small"><?= htmlspecialchars($m['codigo']) ?></td>
                <td>
                    <strong><?= htmlspecialchars($m['nombre']) ?></strong>
                    <?php if ((int)$m['requiere_receta'] === 1): ?><span class="badge bg-danger">Con receta</span><?php endif; ?>
                    <?php if ((int)$m['grava_iva'] === 1): ?><span class="badge bg-secondary">IVA 16 %</span><?php endif; ?>
                    <div class="small text-muted"><?= htmlspecialchars($m['sustancia_activa'] ?? '') ?></div>
                </td>
                <td class="small"><?= htmlspecialchars($m['presentacion'] ?? '') ?>
                    <div class="text-muted"><?= htmlspecialchars($m['laboratorio'] ?? '') ?></div></td>
                <td><?= htmlspecialchars($m['categoria'] ?? '—') ?></td>
                <td>$<?= number_format((float)$m['precio'], 2) ?></td>
                <td>
                    <?php if ((int)$m['stock'] === 0): ?>
                        <span class="badge bg-danger">Sin existencia</span>
                    <?php elseif ((int)$m['stock'] <= (int)$m['stock_minimo']): ?>
                        <span class="badge bg-warning text-dark"><?= (int)$m['stock'] ?> · reordenar</span>
                    <?php else: ?>
                        <span class="badge bg-success"><?= (int)$m['stock'] ?></span>
                    <?php endif; ?>
                </td>
                <td class="small">
                    <?= htmlspecialchars($m['lote'] ?? '') ?>
                    <?php if ($dias === null): ?>
                        <div class="text-muted">Sin caducidad</div>
                    <?php elseif ($dias < 0): ?>
                        <div><span class="badge bg-danger">Caducado <?= htmlspecialchars($m['fecha_caducidad']) ?></span></div>
                    <?php elseif ($dias <= 90): ?>
                        <div><span class="badge bg-warning text-dark">Caduca en <?= $dias ?> días</span></div>
                    <?php else: ?>
                        <div><?= htmlspecialchars($m['fecha_caducidad']) ?></div>
                    <?php endif; ?>
                </td>
                <?php if ($esAdmin): ?>
                <td class="text-nowrap">
                    <a class="btn btn-sm btn-outline-primary" href="medicamentos.php?editar=<?= (int)$m['id_medicamento'] ?>">Editar</a>
                    <form method="post" class="d-inline" onsubmit="return confirm('¿Dar de baja este medicamento?');">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="accion" value="baja">
                        <input type="hidden" name="id_medicamento" value="<?= (int)$m['id_medicamento'] ?>">
                        <button class="btn btn-sm btn-outline-danger">Baja</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$medicamentos): ?>
            <tr><td colspan="8" class="text-center text-muted">No se encontraron medicamentos.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div></div></div>
<?php pie(); ?>
