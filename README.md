# Farmacia — Punto de venta (PHP + MariaDB/XAMPP)

## Instalación
1. Copia la carpeta `farmacia` a `C:\xampp\htdocs\farmacia`.
2. Inicia **Apache** y **MySQL** en el XAMPP Control Panel.
3. Abre `http://localhost/phpmyadmin` → pestaña **Importar** → elige `database/farmacia.sql` → **Importar**.
   Crea la BD `farmacia`, sus tablas, vistas, triggers, procedimientos, datos de ejemplo y el usuario `farmacia_app`.
4. Entra a `http://localhost/farmacia/public`.

| Usuario | Contraseña | Rol |
|---------|-----------|-----|
| admin   | 123456    | ADMINISTRADOR |
| caja    | 654321    | FARMACEUTICO |

Para cambiar el nombre de la farmacia edita `NOMBRE_FARMACIA` en `includes/auth.php`.

## Qué cambió respecto al punto de venta original
- **productos → medicamentos**: código de barras (hasta 20 caracteres), sustancia activa, presentación,
  laboratorio, lote, fecha de caducidad, stock mínimo, *requiere receta* y *grava IVA*. Búsqueda por nombre,
  sustancia activa o código.
- **Ventas**:
  - Si algún medicamento requiere receta, se exigen folio, médico y cédula profesional (7 u 8 dígitos).
  - Se bloquea la venta de caducados.
  - IVA por artículo: medicamentos al 0 %, el resto al 16 %.
- **Reportes**: caducados y por caducar (90 días), medicamentos por reordenar, libro de ventas con receta,
  ventas por periodo y bitácora.
- **Panel**: indicadores de inventario, caducidades y venta del día.
- **BD**:
  - Tablas `medicamentos` y `detalle_venta.id_medicamento`.
  - Vistas `vista_medicamentos` y `vw_medicamentos_stock`.
  - Procedimientos `sp_medicamentos_bajo_stock` y `sp_medicamentos_por_caducar`.
  - Trigger `trg_medicamento_cambio_precio`, que registra cada cambio de precio en la bitácora.
- `includes/layout.php`: encabezado y pie compartidos con el tema verde de farmacia.
