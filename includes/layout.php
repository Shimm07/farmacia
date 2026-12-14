<?php
// Encabezado y pie comunes a todas las páginas internas de la farmacia.

function encabezado(string $titulo, bool $botonRegresar = true): void {
    $h = fn(string $s) => htmlspecialchars($s);
    ?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <title><?= $h($titulo) ?> - <?= $h(NOMBRE_FARMACIA) ?></title>
    <style>
        .navbar-farmacia { background: #0f7a4a; }
        .cruz { display:inline-block; width:1.4rem; height:1.4rem; position:relative; margin-right:.5rem; vertical-align:-.2rem; }
        .cruz::before, .cruz::after { content:""; position:absolute; background:#fff; border-radius:2px; }
        .cruz::before { left:35%; top:0; width:30%; height:100%; }
        .cruz::after  { top:35%; left:0; height:30%; width:100%; }
        .table-dark { --bs-table-bg: #145c3c; }
    </style>
</head>
<body class="bg-light">
<nav class="navbar navbar-dark navbar-farmacia mb-4">
    <div class="container">
        <a class="navbar-brand fw-semibold" href="dashboard.php"><span class="cruz"></span><?= $h(NOMBRE_FARMACIA) ?></a>
        <?php if (isset($_SESSION['usuario'])): ?>
            <span class="navbar-text text-white small">
                <?= $h($_SESSION['nombre'] ?? $_SESSION['usuario']) ?> · <?= $h($_SESSION['rol']) ?>
                · <a class="link-light" href="logout.php">Salir</a>
            </span>
        <?php endif; ?>
    </div>
</nav>
<div class="container pb-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h2 mb-0"><?= $h($titulo) ?></h1>
        <?php if ($botonRegresar): ?><a href="dashboard.php" class="btn btn-secondary">Regresar</a><?php endif; ?>
    </div>
    <?php
}

function mostrarFlash(?array $flash): void {
    if ($flash) {
        echo '<div class="alert alert-' . htmlspecialchars($flash['tipo']) . '">'
            . htmlspecialchars($flash['msg']) . '</div>';
    }
}

function pie(): void {
    echo "</div>\n</body>\n</html>\n";
}
