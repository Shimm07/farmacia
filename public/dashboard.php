<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirLogin();

// Indicadores rápidos para el mostrador
$ind = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM medicamentos WHERE estado = 1)                               AS total_meds,
        (SELECT COUNT(*) FROM medicamentos WHERE estado = 1 AND stock <= stock_minimo)     AS por_reordenar,
        (SELECT COUNT(*) FROM medicamentos WHERE estado = 1 AND fecha_caducidad < CURDATE()) AS caducados,
        (SELECT COUNT(*) FROM medicamentos WHERE estado = 1 AND fecha_caducidad
                BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 90 DAY))                AS por_caducar,
        (SELECT COALESCE(SUM(total), 0) FROM ventas
          WHERE estado = 'PAGADA' AND fecha >= CURDATE())                                  AS vendido_hoy"
)->fetch();

$tarjetas = [
    ['Medicamentos activos', (int)$ind['total_meds'],    'success'],
    ['Por reordenar',        (int)$ind['por_reordenar'], 'warning'],
    ['Por caducar (90 días)',(int)$ind['por_caducar'],   'warning'],
    ['Caducados',            (int)$ind['caducados'],     'danger'],
];

encabezado('Panel principal', false);
?>
<div class="row g-3 mb-4">
    <?php foreach ($tarjetas as [$titulo, $valor, $color]): ?>
        <div class="col-6 col-md-3">
            <div class="card shadow-sm border-<?= $color ?> h-100"><div class="card-body">
                <div class="small text-muted"><?= htmlspecialchars($titulo) ?></div>
                <div class="fs-3 fw-bold text-<?= $valor > 0 && $color !== 'success' ? $color : 'body' ?>"><?= $valor ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>
<p class="text-muted">Vendido hoy: <strong>$<?= number_format((float)$ind['vendido_hoy'], 2) ?></strong></p>

<div class="list-group">
    <a class="list-group-item list-group-item-action" href="ventas.php">Ventas (mostrador)</a>
    <a class="list-group-item list-group-item-action" href="medicamentos.php">Medicamentos e inventario</a>
    <a class="list-group-item list-group-item-action" href="clientes.php">Clientes</a>
    <a class="list-group-item list-group-item-action" href="reportes.php">Reportes (caducidades, recetas, ventas)</a>

    <?php if (esAdmin()): ?>
        <a class="list-group-item list-group-item-action" href="categorias.php">Categorías / grupos terapéuticos</a>
        <a class="list-group-item list-group-item-action" href="crear_usuario.php">Crear usuario</a>
    <?php endif; ?>

    <a class="list-group-item list-group-item-action text-danger" href="logout.php">Cerrar sesión</a>
</div>
<?php pie(); ?>
