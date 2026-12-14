<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirLogin();
$esAdmin = esAdmin();
date_default_timezone_set('America/Merida');

const DIAS_ALERTA_CADUCIDAD = 90;

function tabla(array $cols, array $filas, string $vacio): void {
    echo '<div class="table-responsive"><table class="table table-striped table-hover table-sm"><thead class="table-dark"><tr>';
    foreach ($cols as $titulo => $k) {
        echo '<th>' . htmlspecialchars($titulo) . '</th>';
    }
    echo '</tr></thead><tbody>';
    if (!$filas) {
        echo '<tr><td colspan="' . count($cols) . '" class="text-center text-muted">' . htmlspecialchars($vacio) . '</td></tr>';
    }
    foreach ($filas as $f) {
        echo '<tr>';
        foreach ($cols as $k) {
            echo '<td>' . htmlspecialchars((string)($f[$k] ?? '')) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function fechaValida(mixed $s): ?string {
    if (!is_string($s)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : null;
}

// Rango de fechas (GET, validado en el servidor)
$inicio = date('Y-m-01');
$fin    = date('Y-m-d');
$aviso  = '';
if (isset($_GET['inicio']) || isset($_GET['fin'])) {
    $i = fechaValida($_GET['inicio'] ?? null);
    $f = fechaValida($_GET['fin'] ?? null);
    if ($i === null || $f === null) {
        $aviso = 'Fechas inválidas. Se muestra el mes actual.';
    } elseif ($i > $f) {
        $aviso = 'La fecha inicial no puede ser posterior a la final. Se muestra el mes actual.';
    } else {
        $inicio = $i;
        $fin    = $f;
    }
}
$finExclusivo = (new DateTimeImmutable($fin))->modify('+1 day')->format('Y-m-d');

try {
    // Procedimiento: medicamentos caducados o por caducar
    $st = $pdo->prepare('CALL sp_medicamentos_por_caducar(:dias)');
    $st->execute(['dias' => DIAS_ALERTA_CADUCIDAD]);
    $porCaducar = $st->fetchAll();
    $st->closeCursor();

    // Procedimiento: medicamentos en o por debajo del stock mínimo
    $st = $pdo->prepare('CALL sp_medicamentos_bajo_stock()');
    $st->execute();
    $bajoStock = $st->fetchAll();
    $st->closeCursor();

    // Vista: situación de existencias
    $situacion = $pdo->query(
        "SELECT codigo, nombre, stock, stock_minimo, situacion FROM vw_medicamentos_stock
         ORDER BY stock ASC, nombre LIMIT 15"
    )->fetchAll();

    // Procedimiento: ventas por periodo
    $st = $pdo->prepare('CALL sp_ventas_por_periodo(:inicio, :fin)');
    $st->execute(['inicio' => $inicio, 'fin' => $fin]);
    $ventasPeriodo = $st->fetchAll();
    $st->closeCursor();

    // Vista: medicamentos con receta vendidos en el periodo (libro de control)
    $st = $pdo->prepare(
        "SELECT id_venta, fecha, producto, cantidad, receta_folio, medico_nombre, medico_cedula, usuario
         FROM vw_ventas_detalladas
         WHERE estado_venta = 'PAGADA' AND requiere_receta = 1 AND fecha >= :i AND fecha < :f
         ORDER BY fecha DESC, id_venta DESC LIMIT 100"
    );
    $st->execute(['i' => $inicio, 'f' => $finExclusivo]);
    $conReceta = $st->fetchAll();

    // Vista: detalle de ventas del periodo (límite superior exclusivo)
    $st = $pdo->prepare(
        "SELECT id_venta, fecha, usuario, producto, cantidad, importe
         FROM vw_ventas_detalladas
         WHERE estado_venta = 'PAGADA' AND fecha >= :i AND fecha < :f
         ORDER BY fecha DESC, id_venta DESC LIMIT 100"
    );
    $st->execute(['i' => $inicio, 'f' => $finExclusivo]);
    $detalle = $st->fetchAll();

    // Bitácora (solo administrador)
    $bitacora = [];
    if ($esAdmin) {
        $bitacora = $pdo->query(
            "SELECT id_bitacora, usuario, evento, descripcion, fecha_hora, ip
             FROM bitacora ORDER BY id_bitacora DESC LIMIT 20"
        )->fetchAll();
    }
} catch (PDOException $e) {
    error_log('reportes: ' . $e->getMessage());
    http_response_code(500);
    exit('No se pudieron cargar los reportes.');
}

$totalCent = 0;
foreach ($ventasPeriodo as $v) {
    $totalCent += (int) round(((float)$v['total']) * 100);
}

encabezado('Reportes');
?>
<?php if ($aviso): ?><div class="alert alert-warning"><?= htmlspecialchars($aviso) ?></div><?php endif; ?>

<div class="card shadow-sm mb-4 border-danger"><div class="card-body">
    <h5>Caducados y por caducar (próximos <?= DIAS_ALERTA_CADUCIDAD ?> días)
        <small class="text-muted">(sp_medicamentos_por_caducar)</small></h5>
    <?php tabla(['Código' => 'codigo', 'Medicamento' => 'nombre', 'Lote' => 'lote', 'Caducidad' => 'fecha_caducidad',
                 'Días' => 'dias', 'Existencias' => 'stock', 'Situación' => 'situacion'],
                $porCaducar, 'Sin medicamentos próximos a caducar.'); ?>
</div></div>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Medicamentos por reordenar <small class="text-muted">(sp_medicamentos_bajo_stock)</small></h5>
    <?php tabla(['Código' => 'codigo', 'Medicamento' => 'nombre', 'Existencias' => 'stock', 'Mínimo' => 'stock_minimo'],
                $bajoStock, 'Todos los medicamentos están por encima del mínimo.'); ?>
</div></div>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Situación de existencias <small class="text-muted">(vw_medicamentos_stock, 15 con menos existencias)</small></h5>
    <?php tabla(['Código' => 'codigo', 'Medicamento' => 'nombre', 'Existencias' => 'stock',
                 'Mínimo' => 'stock_minimo', 'Situación' => 'situacion'], $situacion, 'Sin medicamentos.'); ?>
</div></div>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-4"><label class="form-label">Desde</label>
        <input type="date" class="form-control" name="inicio" value="<?= htmlspecialchars($inicio) ?>" required></div>
    <div class="col-md-4"><label class="form-label">Hasta</label>
        <input type="date" class="form-control" name="fin" value="<?= htmlspecialchars($fin) ?>" required></div>
    <div class="col-md-4 d-flex align-items-end"><button class="btn btn-dark">Consultar periodo</button></div>
</form>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Ventas del periodo <small class="text-muted">(sp_ventas_por_periodo)</small></h5>
    <?php tabla(['#' => 'id_venta', 'Fecha' => 'fecha', 'Vendedor' => 'usuario',
                 'Subtotal' => 'subtotal', 'IVA' => 'iva', 'Total' => 'total', 'Receta' => 'receta'],
                $ventasPeriodo, 'No hay ventas en este periodo.'); ?>
    <p class="mb-0"><strong><?= count($ventasPeriodo) ?></strong> ventas — total
       <strong>$<?= number_format($totalCent / 100, 2) ?></strong></p>
</div></div>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Medicamentos con receta vendidos <small class="text-muted">(vw_ventas_detalladas)</small></h5>
    <?php tabla(['#' => 'id_venta', 'Fecha' => 'fecha', 'Medicamento' => 'producto', 'Cant.' => 'cantidad',
                 'Folio' => 'receta_folio', 'Médico' => 'medico_nombre', 'Cédula' => 'medico_cedula',
                 'Vendedor' => 'usuario'],
                $conReceta, 'No se vendieron medicamentos con receta en este periodo.'); ?>
</div></div>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Detalle de ventas del periodo <small class="text-muted">(vw_ventas_detalladas)</small></h5>
    <?php tabla(['#' => 'id_venta', 'Fecha' => 'fecha', 'Vendedor' => 'usuario',
                 'Medicamento' => 'producto', 'Cantidad' => 'cantidad', 'Importe' => 'importe'],
                $detalle, 'No hay detalle en este periodo.'); ?>
</div></div>

<?php if ($esAdmin): ?>
<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Bitácora <small class="text-muted">(últimos 20 eventos)</small></h5>
    <?php tabla(['#' => 'id_bitacora', 'Usuario' => 'usuario', 'Evento' => 'evento',
                 'Descripción' => 'descripcion', 'Fecha' => 'fecha_hora', 'IP' => 'ip'],
                $bitacora, 'La bitácora está vacía.'); ?>
</div></div>
<?php endif; ?>
<?php pie(); ?>
