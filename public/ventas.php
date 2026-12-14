<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';
exigirLogin();
$esAdmin = esAdmin();

// En México los medicamentos tienen IVA tasa 0 %; el resto de artículos (higiene,
// material de curación, suplementos) paga 16 %. Se controla con medicamentos.grava_iva.
const IVA_PORCENTAJE = 16;

class VentaException extends RuntimeException {}

function centavos(string $monto): int {
    return (int) round(((float)$monto) * 100);
}

function dinero(int $cent): string {
    return number_format($cent / 100, 2, '.', '');
}

/**
 * @param array $receta ['folio' => ?string, 'medico' => ?string, 'cedula' => ?string]
 */
function registrarVenta(PDO $pdo, ?int $idCliente, array $items, array $receta): array {
    ksort($items); // bloquear siempre en el mismo orden evita interbloqueos
    $pdo->beginTransaction();
    try {
        if ($idCliente !== null) {
            $c = $pdo->prepare("SELECT 1 FROM clientes WHERE id_cliente = :id AND estado = 1");
            $c->execute(['id' => $idCliente]);
            if (!$c->fetchColumn()) {
                throw new VentaException('El cliente no existe o está dado de baja.');
            }
        }

        $sel = $pdo->prepare(
            "SELECT id_medicamento, nombre, precio, stock, requiere_receta, grava_iva, fecha_caducidad,
                    (fecha_caducidad IS NOT NULL AND fecha_caducidad < CURDATE()) AS caducado
             FROM medicamentos WHERE id_medicamento = :id AND estado = 1 FOR UPDATE"
        );
        $lineas = [];
        $subtotal = 0;
        $iva = 0;
        $conReceta = [];
        foreach ($items as $idMed => $cant) {
            $sel->execute(['id' => $idMed]);
            $m = $sel->fetch();
            $sel->closeCursor();
            if (!$m) {
                throw new VentaException("El medicamento $idMed no existe o está inactivo.");
            }
            if ((int)$m['caducado'] === 1) {
                throw new VentaException("«{$m['nombre']}» está caducado ({$m['fecha_caducidad']}) y no se puede vender.");
            }
            if ($cant > (int)$m['stock']) {
                throw new VentaException(
                    "Existencias insuficientes de «{$m['nombre']}»: disponible {$m['stock']}, solicitado $cant."
                );
            }
            if ((int)$m['requiere_receta'] === 1) {
                $conReceta[] = $m['nombre'];
            }
            $precio    = centavos((string)$m['precio']);
            $importe   = $precio * $cant;
            $ivaLinea  = (int)$m['grava_iva'] === 1 ? (int) round($importe * IVA_PORCENTAJE / 100) : 0;
            $lineas[]  = ['id' => $idMed, 'cant' => $cant, 'precio' => $precio, 'iva' => $ivaLinea,
                          'nombre' => $m['nombre'], 'antes' => (int)$m['stock']];
            $subtotal += $importe;
            $iva      += $ivaLinea;
        }

        // Validación de receta médica
        if ($conReceta) {
            if ($receta['folio'] === null || $receta['medico'] === null || $receta['cedula'] === null) {
                throw new VentaException(
                    'Requieren receta: ' . implode(', ', $conReceta)
                    . '. Captura folio de receta, nombre del médico y cédula profesional.'
                );
            }
        } else {
            $receta = ['folio' => null, 'medico' => null, 'cedula' => null];
        }

        $total = $subtotal + $iva;

        $pdo->prepare(
            "INSERT INTO ventas (id_cliente, id_usuario, subtotal, iva, total, estado,
                                 receta_folio, medico_nombre, medico_cedula)
             VALUES (:c, :u, :s, :i, :t, 'PAGADA', :rf, :rm, :rc)"
        )->execute([
            'c'  => $idCliente,
            'u'  => $_SESSION['id_usuario'],
            's'  => dinero($subtotal),
            'i'  => dinero($iva),
            't'  => dinero($total),
            'rf' => $receta['folio'],
            'rm' => $receta['medico'],
            'rc' => $receta['cedula'],
        ]);
        $idVenta = (int)$pdo->lastInsertId();

        // El trigger trg_detalle_reduce_stock descuenta las existencias en cada INSERT
        $ins = $pdo->prepare(
            "INSERT INTO detalle_venta (id_venta, id_medicamento, cantidad, precio, iva, subtotal)
             VALUES (:v, :m, :c, :pr, :iva, :s)"
        );
        foreach ($lineas as $l) {
            $ins->execute([
                'v'   => $idVenta,
                'm'   => $l['id'],
                'c'   => $l['cant'],
                'pr'  => dinero($l['precio']),
                'iva' => dinero($l['iva']),
                's'   => dinero($l['precio'] * $l['cant']),
            ]);
        }

        $leer = $pdo->prepare("SELECT stock FROM medicamentos WHERE id_medicamento = :id");
        $cambios = [];
        foreach ($lineas as $l) {
            $leer->execute(['id' => $l['id']]);
            $cambios[] = $l['nombre'] . ': ' . $l['antes'] . ' → ' . (int)$leer->fetchColumn();
            $leer->closeCursor();
        }

        $desc = "Venta #$idVenta por $" . dinero($total);
        if ($receta['folio'] !== null) {
            $desc .= " (receta {$receta['folio']}, céd. {$receta['cedula']})";
        }
        registrarEvento($pdo, 'VENTA', $desc);
        $pdo->commit();
        return ['id' => $idVenta, 'cambios' => $cambios];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function cancelarVenta(PDO $pdo, int $idVenta): void {
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT estado FROM ventas WHERE id_venta = :id FOR UPDATE");
        $st->execute(['id' => $idVenta]);
        $v = $st->fetch();
        $st->closeCursor();
        if (!$v) {
            throw new VentaException('La venta no existe.');
        }
        if ($v['estado'] !== 'PAGADA') {
            throw new VentaException('La venta ya estaba cancelada.');
        }

        $det = $pdo->prepare(
            "SELECT id_medicamento, cantidad FROM detalle_venta
             WHERE id_venta = :id ORDER BY id_medicamento"
        );
        $det->execute(['id' => $idVenta]);
        $lineas = $det->fetchAll();

        $upd = $pdo->prepare("UPDATE medicamentos SET stock = stock + :c WHERE id_medicamento = :m");
        foreach ($lineas as $l) {
            $upd->execute(['c' => $l['cantidad'], 'm' => $l['id_medicamento']]);
        }

        $pdo->prepare("UPDATE ventas SET estado = 'CANCELADA' WHERE id_venta = :id")
            ->execute(['id' => $idVenta]);
        registrarEvento($pdo, 'CANCELACION', "Venta #$idVenta cancelada; existencias devueltas");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Lee y valida los datos de la receta. Devuelve null en cada campo vacío. */
function leerReceta(array $in): array {
    $folio  = campo($in, 'receta_folio');
    $medico = campo($in, 'medico_nombre');
    $cedula = campo($in, 'medico_cedula');
    if ($folio !== '' && !preg_match('/^[A-Za-z0-9-]{1,30}$/', $folio)) {
        throw new VentaException('Folio de receta inválido (letras, números o guiones, máximo 30).');
    }
    if ($medico !== '' && mb_strlen($medico) > 100) {
        throw new VentaException('El nombre del médico admite máximo 100 caracteres.');
    }
    if ($cedula !== '' && !preg_match('/^\d{7,8}$/', $cedula)) {
        throw new VentaException('La cédula profesional debe tener 7 u 8 dígitos.');
    }
    return [
        'folio'  => $folio  === '' ? null : mb_strtoupper($folio),
        'medico' => $medico === '' ? null : $medico,
        'cedula' => $cedula === '' ? null : $cedula,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfValidar();
    $accion = campo($_POST, 'accion');

    try {
        if ($accion === 'vender') {
            $meds  = $_POST['medicamento'] ?? [];
            $cants = $_POST['cantidad'] ?? [];
            if (!is_array($meds) || !is_array($cants)
                || count($meds) !== count($cants)
                || count($meds) < 1 || count($meds) > 50) {
                throw new VentaException('Datos de venta inválidos.');
            }
            $items = [];
            foreach ($meds as $i => $m) {
                $c = $cants[$i] ?? null;
                if (!is_string($m) || !is_string($c)) {
                    throw new VentaException('Datos de venta inválidos.');
                }
                if (!preg_match('/^\d{1,9}$/', $m) || (int)$m < 1) {
                    throw new VentaException('Medicamento inválido.');
                }
                if (!preg_match('/^\d{1,5}$/', $c) || (int)$c < 1) {
                    throw new VentaException('La cantidad debe ser un entero positivo.');
                }
                $items[(int)$m] = ($items[(int)$m] ?? 0) + (int)$c;
            }

            $cli = $_POST['id_cliente'] ?? '';
            if ($cli === '') {
                $idCliente = null;
            } elseif (is_string($cli) && preg_match('/^\d{1,9}$/', $cli)) {
                $idCliente = (int)$cli;
            } else {
                throw new VentaException('Cliente inválido.');
            }

            $res = registrarVenta($pdo, $idCliente, $items, leerReceta($_POST));
            flash('success', "Venta #{$res['id']} registrada. Existencias: " . implode('; ', $res['cambios']));

        } elseif ($accion === 'cancelar') {
            exigirRol([ROL_ADMIN]);
            $id = filter_var($_POST['id_venta'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                throw new VentaException('Venta inválida.');
            }
            cancelarVenta($pdo, $id);
            flash('success', "Venta #$id cancelada; las existencias fueron devueltas.");
        }
    } catch (VentaException $e) {
        flash('danger', $e->getMessage() . ' No se guardó nada.');
    } catch (Throwable $e) {
        error_log('ventas: ' . $e->getMessage());
        flash('danger', 'No se pudo completar la operación. No se guardó nada.');
    }
    header('Location: ventas.php');
    exit;
}

// Datos para la pantalla: solo medicamentos con existencias y no caducados
$medicamentos = $pdo->query(
    "SELECT id_medicamento, codigo, nombre, presentacion, precio, stock, requiere_receta, grava_iva
     FROM vista_medicamentos
     WHERE stock > 0 AND (fecha_caducidad IS NULL OR fecha_caducidad >= CURDATE())"
)->fetchAll();
$clientes = $pdo->query(
    "SELECT id_cliente, nombre, apellidos FROM clientes WHERE estado = 1 ORDER BY apellidos, nombre"
)->fetchAll();

$opciones = '<option value="">Selecciona un medicamento</option>';
foreach ($medicamentos as $m) {
    $etiqueta = $m['nombre']
        . ($m['presentacion'] ? ' ' . $m['presentacion'] : '')
        . ' ($' . number_format((float)$m['precio'], 2) . ') — existencias ' . $m['stock']
        . ((int)$m['requiere_receta'] === 1 ? ' — ℞ RECETA' : '')
        . ((int)$m['grava_iva'] === 1 ? ' — IVA 16 %' : '');
    $opciones .= '<option value="' . (int)$m['id_medicamento'] . '" data-receta="' . (int)$m['requiere_receta'] . '">'
        . htmlspecialchars($etiqueta) . '</option>';
}

$ventas = $pdo->query(
    "SELECT v.id_venta, v.fecha, CONCAT_WS(' ', c.nombre, c.apellidos) AS cliente,
            u.usuario, v.subtotal, v.iva, v.total, v.estado, v.receta_folio
     FROM ventas v
     LEFT JOIN clientes c ON c.id_cliente = v.id_cliente
     INNER JOIN usuarios u ON u.id_usuario = v.id_usuario
     ORDER BY v.fecha DESC, v.id_venta DESC
     LIMIT 20"
)->fetchAll();

$detalle = [];
$ventaVer = null;
$verId = isset($_GET['ver']) ? filter_var($_GET['ver'], FILTER_VALIDATE_INT) : false;
if ($verId) {
    $st = $pdo->prepare(
        "SELECT producto, requiere_receta, cantidad, precio, iva, importe FROM vw_ventas_detalladas
         WHERE id_venta = :id ORDER BY producto"
    );
    $st->execute(['id' => $verId]);
    $detalle = $st->fetchAll();
    $st = $pdo->prepare("SELECT receta_folio, medico_nombre, medico_cedula FROM ventas WHERE id_venta = :id");
    $st->execute(['id' => $verId]);
    $ventaVer = $st->fetch() ?: null;
}
$flash = flashTomar();

encabezado('Ventas');
mostrarFlash($flash);
?>

<div class="card shadow-sm mb-4"><div class="card-body">
    <h5>Nueva venta</h5>
    <form method="post" id="formVenta">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="accion" value="vender">

        <label class="form-label">Cliente (opcional)</label>
        <select class="form-select mb-3" name="id_cliente">
            <option value="">Público general</option>
            <?php foreach ($clientes as $c): ?>
                <option value="<?= (int)$c['id_cliente'] ?>">
                    <?= htmlspecialchars($c['apellidos'] . ', ' . $c['nombre']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <div id="lineas"></div>
        <button type="button" id="agregar" class="btn btn-outline-secondary btn-sm mb-3">+ Agregar medicamento</button>

        <div id="bloqueReceta" class="border border-danger rounded p-3 mb-3 d-none">
            <h6 class="text-danger mb-2">℞ Datos de la receta médica (obligatorios)</h6>
            <div class="row g-2">
                <div class="col-md-3"><input class="form-control" name="receta_folio" maxlength="30" placeholder="Folio de receta"></div>
                <div class="col-md-6"><input class="form-control" name="medico_nombre" maxlength="100" placeholder="Nombre del médico"></div>
                <div class="col-md-3"><input class="form-control" name="medico_cedula" maxlength="8" inputmode="numeric"
                                             pattern="[0-9]{7,8}" placeholder="Cédula profesional"></div>
            </div>
        </div>

        <p class="text-muted small">Medicamentos: IVA tasa 0 %. Otros artículos: IVA <?= IVA_PORCENTAJE ?> %.
            No se muestran medicamentos caducados ni sin existencias.</p>
        <button class="btn btn-success">Registrar venta</button>
    </form>
</div></div>

<template id="tpl">
    <div class="row g-2 mb-2 linea">
        <div class="col-md-8"><select class="form-select med" name="medicamento[]" required><?= $opciones ?></select></div>
        <div class="col-md-3"><input class="form-control" type="number" name="cantidad[]" min="1" step="1" value="1" required></div>
        <div class="col-md-1"><button type="button" class="btn btn-outline-danger quitar">×</button></div>
    </div>
</template>

<div class="card shadow-sm mb-4"><div class="card-body"><div class="table-responsive">
    <h5>Últimas ventas</h5>
    <table class="table table-striped table-hover">
        <thead class="table-dark">
            <tr><th>#</th><th>Fecha</th><th>Cliente</th><th>Vendedor</th><th>Subtotal</th><th>IVA</th><th>Total</th><th>Receta</th><th>Estado</th><th>Acciones</th></tr>
        </thead>
        <tbody>
        <?php foreach ($ventas as $v): ?>
            <tr>
                <td><?= (int)$v['id_venta'] ?></td>
                <td><?= htmlspecialchars($v['fecha']) ?></td>
                <td><?= htmlspecialchars($v['cliente'] !== '' ? $v['cliente'] : 'Público general') ?></td>
                <td><?= htmlspecialchars($v['usuario']) ?></td>
                <td>$<?= number_format((float)$v['subtotal'], 2) ?></td>
                <td>$<?= number_format((float)$v['iva'], 2) ?></td>
                <td>$<?= number_format((float)$v['total'], 2) ?></td>
                <td><?= htmlspecialchars($v['receta_folio'] ?? '—') ?></td>
                <td><span class="badge bg-<?= $v['estado'] === 'PAGADA' ? 'success' : 'secondary' ?>"><?= htmlspecialchars($v['estado']) ?></span></td>
                <td class="text-nowrap">
                    <a class="btn btn-sm btn-outline-primary" href="ventas.php?ver=<?= (int)$v['id_venta'] ?>">Ver</a>
                    <?php if ($esAdmin && $v['estado'] === 'PAGADA'): ?>
                    <form method="post" class="d-inline" onsubmit="return confirm('¿Cancelar esta venta y devolver las existencias?');">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="accion" value="cancelar">
                        <input type="hidden" name="id_venta" value="<?= (int)$v['id_venta'] ?>">
                        <button class="btn btn-sm btn-outline-danger">Cancelar</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$ventas): ?>
            <tr><td colspan="10" class="text-center text-muted">Aún no hay ventas.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div></div></div>

<?php if ($detalle): ?>
<div class="card shadow-sm"><div class="card-body">
    <h5>Detalle de la venta #<?= (int)$verId ?></h5>
    <?php if ($ventaVer && $ventaVer['receta_folio']): ?>
        <p class="small mb-2">℞ Receta <strong><?= htmlspecialchars($ventaVer['receta_folio']) ?></strong> —
            Dr(a). <?= htmlspecialchars($ventaVer['medico_nombre']) ?>, cédula <?= htmlspecialchars($ventaVer['medico_cedula']) ?></p>
    <?php endif; ?>
    <table class="table table-sm">
        <thead><tr><th>Medicamento</th><th>Cantidad</th><th>Precio</th><th>IVA</th><th>Importe</th></tr></thead>
        <tbody>
        <?php foreach ($detalle as $d): ?>
            <tr>
                <td><?= htmlspecialchars($d['producto']) ?>
                    <?php if ((int)$d['requiere_receta'] === 1): ?><span class="badge bg-danger">℞</span><?php endif; ?></td>
                <td><?= (int)$d['cantidad'] ?></td>
                <td>$<?= number_format((float)$d['precio'], 2) ?></td>
                <td>$<?= number_format((float)$d['iva'], 2) ?></td>
                <td>$<?= number_format((float)$d['importe'], 2) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>

<script>
const cont   = document.getElementById('lineas');
const tpl    = document.getElementById('tpl');
const receta = document.getElementById('bloqueReceta');

// Muestra y hace obligatorios los datos de receta si algún medicamento la requiere
function revisarReceta() {
    const requiere = [...cont.querySelectorAll('select.med')]
        .some(s => s.selectedOptions[0]?.dataset.receta === '1');
    receta.classList.toggle('d-none', !requiere);
    receta.querySelectorAll('input').forEach(i => i.required = requiere);
}
function agregar() { cont.appendChild(tpl.content.cloneNode(true)); }

document.getElementById('agregar').addEventListener('click', agregar);
cont.addEventListener('change', revisarReceta);
cont.addEventListener('click', e => {
    if (e.target.classList.contains('quitar') && cont.children.length > 1) {
        e.target.closest('.linea').remove();
        revisarReceta();
    }
});
agregar();
</script>
<?php pie(); ?>
