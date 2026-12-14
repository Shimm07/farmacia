-- =====================================================================
--  Base de datos: farmacia  (Punto de venta para farmacia)
--  Importar en phpMyAdmin (pestaña "Importar") o desde consola:
--      mysql -u root < farmacia.sql
--  Usuario de prueba:  admin / 123456   (ADMINISTRADOR)
--                      caja  / 654321   (FARMACEUTICO)
-- =====================================================================

DROP DATABASE IF EXISTS farmacia;
CREATE DATABASE farmacia CHARACTER SET utf8mb4 COLLATE utf8mb4_spanish_ci;
USE farmacia;

-- ---------------------------------------------------------------------
--  Seguridad: roles, usuarios, accesos y bitácora
-- ---------------------------------------------------------------------
CREATE TABLE roles (
    id_rol  TINYINT UNSIGNED PRIMARY KEY,
    nombre  VARCHAR(30) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE usuarios (
    id_usuario  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuario     VARCHAR(50)  NOT NULL UNIQUE,
    password    VARCHAR(255) NOT NULL,
    nombre      VARCHAR(100) NOT NULL,
    id_rol      TINYINT UNSIGNED NOT NULL,
    estado      TINYINT(1)   NOT NULL DEFAULT 1,
    fecha_alta  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_usuarios_rol FOREIGN KEY (id_rol) REFERENCES roles (id_rol)
) ENGINE=InnoDB;

CREATE TABLE logins (
    id_login    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_usuario  INT UNSIGNED NOT NULL,
    usuario     VARCHAR(50)  NOT NULL,
    resultado   ENUM('EXITOSO','FALLIDO') NOT NULL,
    ip          VARCHAR(45)  NULL,
    fecha_hora  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_logins_usuario FOREIGN KEY (id_usuario) REFERENCES usuarios (id_usuario)
) ENGINE=InnoDB;

CREATE TABLE bitacora (
    id_bitacora INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_usuario  INT UNSIGNED NULL,
    usuario     VARCHAR(50)  NOT NULL,
    evento      VARCHAR(30)  NOT NULL,
    descripcion VARCHAR(255) NOT NULL,
    fecha_hora  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip          VARCHAR(45)  NULL,
    CONSTRAINT fk_bitacora_usuario FOREIGN KEY (id_usuario) REFERENCES usuarios (id_usuario)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Catálogos
-- ---------------------------------------------------------------------
CREATE TABLE categorias (
    id_categoria INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(100) NOT NULL UNIQUE,
    estado       TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE medicamentos (
    id_medicamento   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo           VARCHAR(20)  NOT NULL UNIQUE,          -- código de barras (EAN-13)
    nombre           VARCHAR(100) NOT NULL,                 -- nombre comercial
    sustancia_activa VARCHAR(100) NULL,                     -- p. ej. Paracetamol
    presentacion     VARCHAR(100) NULL,                     -- p. ej. Tabletas 500 mg c/20
    laboratorio      VARCHAR(100) NULL,
    id_categoria     INT UNSIGNED NULL,
    precio           DECIMAL(10,2) NOT NULL,
    stock            INT NOT NULL DEFAULT 0,
    stock_minimo     INT NOT NULL DEFAULT 5,
    lote             VARCHAR(30)  NULL,
    fecha_caducidad  DATE         NULL,
    requiere_receta  TINYINT(1)   NOT NULL DEFAULT 0,       -- 1 = solo con receta médica
    grava_iva        TINYINT(1)   NOT NULL DEFAULT 0,       -- medicamentos: tasa 0 %; otros: 16 %
    estado           TINYINT(1)   NOT NULL DEFAULT 1,
    CONSTRAINT fk_medicamentos_categoria FOREIGN KEY (id_categoria) REFERENCES categorias (id_categoria),
    CONSTRAINT chk_med_precio CHECK (precio >= 0),
    CONSTRAINT chk_med_stock  CHECK (stock >= 0),
    CONSTRAINT chk_med_minimo CHECK (stock_minimo >= 0),
    INDEX idx_med_nombre (nombre),
    INDEX idx_med_sustancia (sustancia_activa),
    INDEX idx_med_caducidad (fecha_caducidad)
) ENGINE=InnoDB;

CREATE TABLE clientes (
    id_cliente INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre     VARCHAR(100) NOT NULL,
    apellidos  VARCHAR(100) NOT NULL,
    telefono   VARCHAR(20)  NULL,
    correo     VARCHAR(100) NULL,
    rfc        VARCHAR(13)  NULL,
    estado     TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Ventas
-- ---------------------------------------------------------------------
CREATE TABLE ventas (
    id_venta      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fecha         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_cliente    INT UNSIGNED NULL,
    id_usuario    INT UNSIGNED NOT NULL,
    subtotal      DECIMAL(12,2) NOT NULL,
    iva           DECIMAL(12,2) NOT NULL,
    total         DECIMAL(12,2) NOT NULL,
    estado        ENUM('PAGADA','CANCELADA') NOT NULL DEFAULT 'PAGADA',
    -- Datos de la receta (obligatorios si la venta incluye medicamentos con receta)
    receta_folio  VARCHAR(30)  NULL,
    medico_nombre VARCHAR(100) NULL,
    medico_cedula VARCHAR(8)   NULL,
    CONSTRAINT fk_ventas_cliente FOREIGN KEY (id_cliente) REFERENCES clientes (id_cliente),
    CONSTRAINT fk_ventas_usuario FOREIGN KEY (id_usuario) REFERENCES usuarios (id_usuario),
    INDEX idx_ventas_fecha (fecha)
) ENGINE=InnoDB;

CREATE TABLE detalle_venta (
    id_detalle     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_venta       INT UNSIGNED NOT NULL,
    id_medicamento INT UNSIGNED NOT NULL,
    cantidad       INT NOT NULL,
    precio         DECIMAL(10,2) NOT NULL,
    iva            DECIMAL(12,2) NOT NULL DEFAULT 0,
    subtotal       DECIMAL(12,2) NOT NULL,
    CONSTRAINT fk_detalle_venta       FOREIGN KEY (id_venta)       REFERENCES ventas (id_venta),
    CONSTRAINT fk_detalle_medicamento FOREIGN KEY (id_medicamento) REFERENCES medicamentos (id_medicamento),
    CONSTRAINT chk_detalle_cantidad CHECK (cantidad > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Trigger: descuenta existencias al registrar cada línea de venta
--  (si el stock quedara negativo, el CHECK chk_med_stock aborta la venta)
-- ---------------------------------------------------------------------
DELIMITER $$
CREATE TRIGGER trg_detalle_reduce_stock
AFTER INSERT ON detalle_venta
FOR EACH ROW
BEGIN
    UPDATE medicamentos
       SET stock = stock - NEW.cantidad
     WHERE id_medicamento = NEW.id_medicamento;
END$$

-- Trigger: registra en bitácora los cambios de precio
CREATE TRIGGER trg_medicamento_cambio_precio
AFTER UPDATE ON medicamentos
FOR EACH ROW
BEGIN
    IF OLD.precio <> NEW.precio THEN
        INSERT INTO bitacora (usuario, evento, descripcion)
        VALUES (SUBSTRING_INDEX(USER(), '@', 1), 'CAMBIO_PRECIO',
                CONCAT(NEW.nombre, ': $', OLD.precio, ' → $', NEW.precio));
    END IF;
END$$
DELIMITER ;

-- ---------------------------------------------------------------------
--  Vistas
-- ---------------------------------------------------------------------
CREATE VIEW vista_medicamentos AS
SELECT m.id_medicamento, m.codigo, m.nombre, m.sustancia_activa, m.presentacion,
       m.laboratorio, c.nombre AS categoria, m.precio, m.stock, m.stock_minimo,
       m.lote, m.fecha_caducidad, m.requiere_receta, m.grava_iva,
       DATEDIFF(m.fecha_caducidad, CURDATE()) AS dias_para_caducar
FROM medicamentos m
LEFT JOIN categorias c ON c.id_categoria = m.id_categoria
WHERE m.estado = 1
ORDER BY m.nombre;

CREATE VIEW vw_medicamentos_stock AS
SELECT codigo, nombre, stock, stock_minimo,
       CASE
           WHEN stock = 0             THEN 'SIN EXISTENCIA'
           WHEN stock <= stock_minimo THEN 'REORDENAR'
           ELSE 'SUFICIENTE'
       END AS situacion
FROM medicamentos
WHERE estado = 1;

CREATE VIEW vw_ventas_detalladas AS
SELECT v.id_venta, v.fecha, u.usuario, m.nombre AS producto, m.requiere_receta,
       d.cantidad, d.precio, d.iva, d.subtotal AS importe,
       v.estado AS estado_venta, v.receta_folio, v.medico_nombre, v.medico_cedula
FROM detalle_venta d
INNER JOIN ventas v       ON v.id_venta = d.id_venta
INNER JOIN usuarios u     ON u.id_usuario = v.id_usuario
INNER JOIN medicamentos m ON m.id_medicamento = d.id_medicamento;

-- ---------------------------------------------------------------------
--  Procedimientos almacenados
-- ---------------------------------------------------------------------
DELIMITER $$
CREATE PROCEDURE sp_medicamentos_bajo_stock()
BEGIN
    SELECT codigo, nombre, stock, stock_minimo
    FROM medicamentos
    WHERE estado = 1 AND stock <= stock_minimo
    ORDER BY stock, nombre;
END$$

CREATE PROCEDURE sp_medicamentos_por_caducar(IN p_dias INT)
BEGIN
    SELECT codigo, nombre, lote, fecha_caducidad, stock,
           DATEDIFF(fecha_caducidad, CURDATE()) AS dias,
           IF(fecha_caducidad < CURDATE(), 'CADUCADO', 'POR CADUCAR') AS situacion
    FROM medicamentos
    WHERE estado = 1
      AND fecha_caducidad IS NOT NULL
      AND fecha_caducidad <= DATE_ADD(CURDATE(), INTERVAL p_dias DAY)
    ORDER BY fecha_caducidad;
END$$

CREATE PROCEDURE sp_ventas_por_periodo(IN p_inicio DATE, IN p_fin DATE)
BEGIN
    SELECT v.id_venta, v.fecha, u.usuario, v.subtotal, v.iva, v.total,
           IF(v.receta_folio IS NULL, '', v.receta_folio) AS receta
    FROM ventas v
    INNER JOIN usuarios u ON u.id_usuario = v.id_usuario
    WHERE v.estado = 'PAGADA'
      AND v.fecha >= p_inicio
      AND v.fecha <  DATE_ADD(p_fin, INTERVAL 1 DAY)
    ORDER BY v.fecha DESC, v.id_venta DESC;
END$$
DELIMITER ;

-- ---------------------------------------------------------------------
--  Datos iniciales
-- ---------------------------------------------------------------------
INSERT INTO roles (id_rol, nombre) VALUES
    (1, 'ADMINISTRADOR'),
    (2, 'FARMACEUTICO');

-- Contraseñas: admin = 123456, caja = 654321 (hash bcrypt de PHP)
INSERT INTO usuarios (usuario, password, nombre, id_rol) VALUES
    ('admin', '$2y$10$wsa37A/1E1M0GZEtzr/ACOFfkAVwVtfbRwuSeBxYKxg.QWCjCuyWi', 'Administrador de la farmacia', 1),
    ('caja',  '$2y$10$TaKDNznKv0LoHN8XVD5BL.KsljIO.46YxDJRqJvt.2bDvKcDFDBGi', 'Farmacéutico de mostrador', 2);

INSERT INTO categorias (nombre) VALUES
    ('Analgésicos'), ('Antibióticos'), ('Antigripales'), ('Antihistamínicos'),
    ('Gastrointestinales'), ('Diabetes'), ('Respiratorio'), ('Vitaminas y suplementos'),
    ('Material de curación'), ('Higiene y cuidado personal');

INSERT INTO medicamentos
    (codigo, nombre, sustancia_activa, presentacion, laboratorio, id_categoria,
     precio, stock, stock_minimo, lote, fecha_caducidad, requiere_receta, grava_iva) VALUES
    ('7501000000011', 'Tempra',            'Paracetamol',            'Tabletas 500 mg c/20',        'Reckitt',      1,  65.00, 40, 10, 'L2401', DATE_ADD(CURDATE(), INTERVAL 540 DAY), 0, 0),
    ('7501000000028', 'Advil',             'Ibuprofeno',             'Tabletas 400 mg c/10',        'Haleon',       1,  89.50, 25,  8, 'L2402', DATE_ADD(CURDATE(), INTERVAL 400 DAY), 0, 0),
    ('7501000000035', 'Amoxil',            'Amoxicilina',            'Cápsulas 500 mg c/12',        'GSK',          2, 145.00, 15,  5, 'L2403', DATE_ADD(CURDATE(), INTERVAL 300 DAY), 1, 0),
    ('7501000000042', 'Ciproxina',         'Ciprofloxacino',         'Tabletas 500 mg c/14',        'Bayer',        2, 210.00,  4,  5, 'L2404', DATE_ADD(CURDATE(), INTERVAL 60 DAY),  1, 0),
    ('7501000000059', 'Desenfriol-D',      'Paracetamol/Fenilefrina','Tabletas c/12',               'Sanofi',       3,  72.00, 30, 10, 'L2405', DATE_ADD(CURDATE(), INTERVAL 20 DAY),  0, 0),
    ('7501000000066', 'Clarityne',         'Loratadina',             'Tabletas 10 mg c/10',         'Bayer',        4, 118.00, 18,  5, 'L2406', DATE_ADD(CURDATE(), INTERVAL 700 DAY), 0, 0),
    ('7501000000073', 'Losec',             'Omeprazol',              'Cápsulas 20 mg c/14',         'AstraZeneca',  5, 160.00, 12,  5, 'L2407', DATE_ADD(CURDATE(), INTERVAL 365 DAY), 0, 0),
    ('7501000000080', 'Glucophage',        'Metformina',             'Tabletas 850 mg c/30',        'Merck',        6,  95.00,  0,  5, 'L2408', DATE_ADD(CURDATE(), INTERVAL 500 DAY), 1, 0),
    ('7501000000097', 'Ventolin',          'Salbutamol',             'Inhalador 100 mcg 200 dosis', 'GSK',          7, 175.00,  9,  3, 'L2409', DATE_ADD(CURDATE(), INTERVAL 450 DAY), 1, 0),
    ('7501000000103', 'Electrolit',        'Sales de rehidratación', 'Solución 625 ml',             'Pisa',         5,  28.00, 60, 20, 'L2410', DATE_ADD(CURDATE(), INTERVAL -5 DAY),  0, 0),
    ('7501000000110', 'Redoxon',           'Vitamina C',             'Tabletas efervescentes c/10', 'Bayer',        8,  99.00, 20,  5, 'L2411', DATE_ADD(CURDATE(), INTERVAL 800 DAY), 0, 1),
    ('7501000000127', 'Curitas',           NULL,                     'Caja c/20 vendas adhesivas',  'Johnson & Johnson', 9, 45.00, 35, 10, NULL, NULL, 0, 1),
    ('7501000000134', 'Gel antibacterial', 'Alcohol etílico 70 %',   'Botella 250 ml',              'Asepxia',      10, 39.00, 50, 10, NULL, NULL, 0, 1);

INSERT INTO clientes (nombre, apellidos, telefono, correo, rfc) VALUES
    ('María',   'López Canché', '999 123 4567', 'maria.lopez@correo.com', NULL),
    ('José',    'Pech Uc',      '969 934 1100', NULL,                     'PEUJ800101AB1');

-- ---------------------------------------------------------------------
--  Usuario de la aplicación (mínimo privilegio, sin DELETE ni DDL)
--  Debe coincidir con $user / $pass de config/db.php
-- ---------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'farmacia_app'@'localhost' IDENTIFIED BY 'Farmacia_Clave_Larga_2026!';
CREATE USER IF NOT EXISTS 'farmacia_app'@'127.0.0.1' IDENTIFIED BY 'Farmacia_Clave_Larga_2026!';
GRANT SELECT, INSERT, UPDATE, EXECUTE ON farmacia.* TO 'farmacia_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, EXECUTE ON farmacia.* TO 'farmacia_app'@'127.0.0.1';
FLUSH PRIVILEGES;
