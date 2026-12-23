-- =====================================================================
--  Convivencia de proyecto_beta con la base cmms_test
--  Generado: 2026-12-08 (a partir de la estructura actual de proyecto_beta_v5.1)
--  Actualizado: 2026-12-14 (implementación en licencias y licencia_pagos)
--  Actualizado: 2026-12-16 (tipos de usuario por plan: tipo_usuario_has_plans)
--  Actualizado: 2026-12-21 (pagos con estado: pendiente / facturado / pagado)
--  Actualizado: 2026-12-22 (código de pago P000000 y anulación sin borrar)
--
--  Beta NO usa migraciones de Laravel: toda la estructura se crea y se
--  cambia con este script, directamente en la base.
--
--  Crea en cmms_test:
--    · 3 columnas nuevas en users (doble factor de Fortify)
--    · 11 tablas: 5 del módulo de licencias + 6 de soporte de Laravel
--    · 2 vistas del módulo de licencias (comentadas)
--
--  ¿La base YA tenía la convivencia? No ejecutes todo, solo lo que falte:
--    · script del 2026-12-08       -> secciones 8, 9 y 11
--    · ya aplicada la del 12-14    -> secciones 9 y 11
--    · ya aplicada la del 12-16    -> secciones 11 y 12
--    · ya aplicada la del 12-21    -> solo la sección 12
--
--  Criterios:
--    · Collation utf8mb4_0900_ai_ci (la de cmms_test), no la unicode_ci de beta.
--    · Llaves int unsigned, igual que users.id, empresas.id y plans.id.
--    · sessions.user_id pasa de bigint a int unsigned (igual que users.id).
--    · No modifica ni borra datos existentes del CMMS.
--
--  IMPORTANTE: las sentencias DDL (CREATE/ALTER) hacen COMMIT implícito en
--  MySQL, así que este script NO se puede deshacer con ROLLBACK. Al final hay
--  una sección comentada para revertirlo a mano si hiciera falta.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 0) Verificación previa: todo debe devolver 0
-- ---------------------------------------------------------------------
SELECT COUNT(*) AS tablas_que_ya_existen
FROM information_schema.tables
WHERE
    table_schema = 'cmms_test'
    AND table_name IN (
        'tipos_usuario',
        'tipo_usuario_has_plans',
        'licencias',
        'licencia_detalle_usuarios',
        'licencia_pagos',
        'passkeys',
        'sessions',
        'cache',
        'cache_locks',
        'job_batches',
        'password_reset_tokens',
        'vw_licencias_dashboard',
        'vw_licencia_detalle_costos'
    );

SELECT
    COUNT(*) AS columnas_two_factor_que_ya_existen
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND table_name = 'users'
    AND column_name LIKE 'two\_factor\_%';

-- ---------------------------------------------------------------------
-- 1) users: columnas de doble factor (Fortify). Nullables: no afectan al CMMS.
-- ---------------------------------------------------------------------
ALTER TABLE cmms_test.users
ADD COLUMN `two_factor_secret` TEXT NULL AFTER `password`,
ADD COLUMN `two_factor_recovery_codes` TEXT NULL AFTER `two_factor_secret`,
ADD COLUMN `two_factor_confirmed_at` TIMESTAMP NULL DEFAULT NULL AFTER `two_factor_recovery_codes`;

-- ---------------------------------------------------------------------
-- 2) Módulo de licencias
-- ---------------------------------------------------------------------
CREATE TABLE cmms_test.tipos_usuario (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `codigo` VARCHAR(10) NOT NULL COMMENT 'GT-1, GT-2, GT-3 (nivel del cargo; se puede repetir)',
    `nombre` VARCHAR(60) NOT NULL COMMENT 'Ej: Administrador, Jefe Tecnico, Auxiliar',
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- Cada tipo de usuario pertenece a un plan y ahí tiene su costo.
-- El periodo (mensual / anual) es el del plan: plans.lapso.
CREATE TABLE cmms_test.tipo_usuario_has_plans (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `plan_id` INT UNSIGNED NOT NULL,
    `tipo_usuario_id` INT UNSIGNED NOT NULL,
    `costo` DECIMAL(10, 2) NOT NULL COMMENT 'Precio por usuario de este tipo en este plan (periodo = plans.lapso)',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tipo_usuario_has_plans_unico` (`plan_id`, `tipo_usuario_id`),
    KEY `tipo_usuario_has_plans_tipo_index` (`tipo_usuario_id`),
    CONSTRAINT `tipo_usuario_has_plans_plan_foreign` FOREIGN KEY (`plan_id`) REFERENCES cmms_test.plans (`id`),
    CONSTRAINT `tipo_usuario_has_plans_tipo_foreign` FOREIGN KEY (`tipo_usuario_id`) REFERENCES cmms_test.tipos_usuario (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencias (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `empresa_id` INT UNSIGNED NOT NULL COMMENT 'Cliente que adquirio la licencia (FK a empresas)',
    `plan_id` INT UNSIGNED NOT NULL COMMENT 'FK a plans (Lite/Connect/Ultra/Insight)',
    `monto_plan_aplicado` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'Precio del plan pactado en la venta (copia de plans.monto)',
    `reemplaza_a_licencia_id` INT UNSIGNED DEFAULT NULL,
    `codigo_licencia` VARCHAR(40) DEFAULT NULL,
    `fecha_inicio` DATE NOT NULL,
    `fecha_vencimiento` DATE NOT NULL,
    `periodicidad` CHAR(1) NOT NULL DEFAULT 'M' COMMENT 'M=Mensual, A=Anual, P=Personalizada',
    `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Monto por periodo: monto_plan_aplicado + suma(licencia_detalle_usuarios) + implementacion (si no es unica) - descuento',
    `descuento` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'Costo de implementación en USD (0 = sin implementación)',
    `implementacion_unica` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = se cobra solo en el primer pago; 0 = se cobra en cada pago (incluida en monto)',
    `moneda` VARCHAR(5) NOT NULL DEFAULT 'USD',
    `estado` CHAR(1) NOT NULL DEFAULT 'V' COMMENT 'V=Vigente, X=Por vencer, N=Vencida, P=En proceso, C=Cancelada',
    `vendedor_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users, quien registro la venta',
    `observaciones` MEDIUMTEXT,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `licencias_empresa_id_index` (`empresa_id`),
    KEY `licencias_plan_id_index` (`plan_id`),
    KEY `licencias_estado_index` (`estado`),
    KEY `licencias_fecha_vencimiento_index` (`fecha_vencimiento`),
    KEY `licencias_reemplaza_a_foreign` (`reemplaza_a_licencia_id`),
    KEY `licencias_vendedor_foreing` (`vendedor_id`),
    CONSTRAINT `licencias_empresa_id_foreign` FOREIGN KEY (`empresa_id`) REFERENCES cmms_test.empresas (`id`),
    CONSTRAINT `licencias_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES cmms_test.plans (`id`),
    CONSTRAINT `licencias_reemplaza_a_foreign` FOREIGN KEY (`reemplaza_a_licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencias_vendedor_foreing` FOREIGN KEY (`vendedor_id`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencia_detalle_usuarios (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `licencia_id` INT UNSIGNED NOT NULL,
    `tipo_usuario_id` INT UNSIGNED NOT NULL,
    `cantidad` INT NOT NULL DEFAULT 0,
    `precio_unitario_aplicado` DECIMAL(10, 2) NOT NULL COMMENT 'Copia de tipo_usuario_has_plans.costo al momento de la venta',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `licencia_detalle_unico` (
        `licencia_id`,
        `tipo_usuario_id`
    ),
    KEY `licencia_detalle_usuarios_tipo_usuario_id_foreign` (`tipo_usuario_id`),
    CONSTRAINT `licencia_detalle_usuarios_licencia_id_foreign` FOREIGN KEY (`licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencia_detalle_usuarios_tipo_usuario_id_foreign` FOREIGN KEY (`tipo_usuario_id`) REFERENCES cmms_test.tipos_usuario (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.licencia_pagos (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `codigo` VARCHAR(10) NOT NULL COMMENT 'P000001, P000002... correlativo sin huecos (lo genera el backend)',
    `licencia_id` INT UNSIGNED NOT NULL,
    `estado` CHAR(1) NOT NULL DEFAULT 'P' COMMENT 'P=Pendiente, F=Facturado, C=Pagado, X=Anulado',
    `fecha_pendiente` DATETIME NOT NULL COMMENT 'Fecha de registro del pago (estado Pendiente)',
    `fecha_facturado` DATETIME NULL DEFAULT NULL COMMENT 'Cuándo se facturó (estado F o C)',
    `fecha_pagado` DATETIME NULL DEFAULT NULL COMMENT 'Cuándo se pagó (estado C)',
    `fecha_anulado` DATETIME NULL DEFAULT NULL COMMENT 'Cuándo se anuló (estado X)',
    `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Total cobrado: periodo + implementacion',
    `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'Parte del monto que es implementación en USD (0 = no incluye)',
    `descripcion` TEXT NULL,
    `fecha_vencimiento_anterior` DATE DEFAULT NULL COMMENT 'NULL = primer pago (no extiende); con fecha = renovación',
    `fecha_vencimiento_nueva` DATE NOT NULL,
    `registrado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users: quién lo registró',
    `facturado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users: quién lo marcó facturado',
    `pagado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users: quién lo marcó pagado',
    `anulado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users: quién lo anuló',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `licencia_pagos_codigo_unique` (`codigo`),
    KEY `licencia_pagos_licencia_id_index` (`licencia_id`),
    KEY `licencia_pagos_estado_index` (`estado`),
    KEY `licencia_pagos_fecha_pendiente_index` (`fecha_pendiente`),
    KEY `licencia_pagos_realizado_foreing` (`registrado_por`),
    KEY `licencia_pagos_facturado_por_foreign` (`facturado_por`),
    KEY `licencia_pagos_pagado_por_foreign` (`pagado_por`),
    KEY `licencia_pagos_anulado_por_foreign` (`anulado_por`),
    CONSTRAINT `licencia_pagos_licencia_id_foreign` FOREIGN KEY (`licencia_id`) REFERENCES cmms_test.licencias (`id`),
    CONSTRAINT `licencia_pagos_realizado_foreing` FOREIGN KEY (`registrado_por`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `licencia_pagos_facturado_por_foreign` FOREIGN KEY (`facturado_por`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `licencia_pagos_pagado_por_foreign` FOREIGN KEY (`pagado_por`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `licencia_pagos_anulado_por_foreign` FOREIGN KEY (`anulado_por`) REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 3) Soporte de Laravel / Fortify
--    (.env de beta: SESSION_DRIVER, CACHE_STORE y QUEUE_CONNECTION = database)
-- ---------------------------------------------------------------------
CREATE TABLE cmms_test.passkeys (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `credential_id` VARCHAR(255) NOT NULL,
    `credential` JSON NOT NULL,
    `last_used_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `passkeys_credential_id_unique` (`credential_id`),
    KEY `passkeys_user_id_index` (`user_id`),
    CONSTRAINT `passkeys_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES cmms_test.users (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.sessions (
    `id` VARCHAR(255) NOT NULL,
    `user_id` INT UNSIGNED DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `user_agent` TEXT,
    `payload` LONGTEXT NOT NULL,
    `last_activity` INT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `sessions_user_id_index` (`user_id`),
    KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.cache (
    `key` VARCHAR(255) NOT NULL,
    `value` MEDIUMTEXT NOT NULL,
    `expiration` BIGINT NOT NULL,
    PRIMARY KEY (`key`),
    KEY `cache_expiration_index` (`expiration`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.cache_locks (
    `key` VARCHAR(255) NOT NULL,
    `owner` VARCHAR(255) NOT NULL,
    `expiration` BIGINT NOT NULL,
    PRIMARY KEY (`key`),
    KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.job_batches (
    `id` VARCHAR(255) NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `total_jobs` INT NOT NULL,
    `pending_jobs` INT NOT NULL,
    `failed_jobs` INT NOT NULL,
    `failed_job_ids` LONGTEXT NOT NULL,
    `options` MEDIUMTEXT,
    `cancelled_at` INT DEFAULT NULL,
    `created_at` INT NOT NULL,
    `finished_at` INT DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

CREATE TABLE cmms_test.password_reset_tokens (
    `email` VARCHAR(255) NOT NULL,
    `token` VARCHAR(255) NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`email`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------
-- 4) Vistas del módulo de licencias
-- ---------------------------------------------------------------------
-- CREATE VIEW cmms_test.vw_licencias_dashboard AS
-- SELECT
--     l.id,
--     e.razon_social,
--     e.nombre_comercial,
--     p.nombre AS plan,
--     l.fecha_inicio,
--     l.fecha_vencimiento,
--     l.estado,
--     (
--         TO_DAYS(l.fecha_vencimiento) - TO_DAYS(CURDATE())
--     ) AS dias_restantes,
--     l.monto,
--     l.descuento,
--     l.moneda,
--     u.name AS vendedor
-- FROM cmms_test.licencias l
--     JOIN cmms_test.empresas e ON e.id = l.empresa_id
--     JOIN cmms_test.plans p ON p.id = l.plan_id
--     LEFT JOIN cmms_test.users u ON u.id = l.vendedor_id;

-- CREATE VIEW cmms_test.vw_licencia_detalle_costos AS
-- SELECT
--     d.licencia_id,
--     t.codigo AS tipo_usuario,
--     t.nombre AS tipo_usuario_nombre,
--     d.cantidad,
--     d.precio_unitario_aplicado,
--     (
--         d.cantidad * d.precio_unitario_aplicado
--     ) AS subtotal
-- FROM cmms_test.licencia_detalle_usuarios d
--     JOIN cmms_test.tipos_usuario t ON t.id = d.tipo_usuario_id;

-- ---------------------------------------------------------------------
-- 5) Verificación posterior
-- ---------------------------------------------------------------------
SELECT
    table_name,
    table_type,
    table_collation
FROM information_schema.tables
WHERE
    table_schema = 'cmms_test'
    AND table_name IN (
        'tipos_usuario',
        'tipo_usuario_has_plans',
        'licencias',
        'licencia_detalle_usuarios',
        'licencia_pagos',
        'passkeys',
        'sessions',
        'cache',
        'cache_locks',
        'job_batches',
        'password_reset_tokens',
        'vw_licencias_dashboard',
        'vw_licencia_detalle_costos'
    )
ORDER BY table_type, table_name;
-- debe devolver 13 filas

SELECT
    column_name,
    column_type,
    is_nullable
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND table_name = 'users'
    AND column_name LIKE 'two\_factor\_%';
-- 3 filas

SELECT table_name, column_name, column_type, column_default
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND (
        (table_name = 'licencias' AND column_name IN ('implementacion', 'implementacion_unica'))
        OR (table_name = 'licencia_pagos' AND column_name = 'implementacion')
    );
-- 3 filas

-- ---------------------------------------------------------------------
-- 6) REVERSIÓN (solo si hiciera falta; está comentada a propósito)
-- ---------------------------------------------------------------------
-- DROP VIEW  IF EXISTS cmms_test.vw_licencia_detalle_costos;
-- DROP VIEW  IF EXISTS cmms_test.vw_licencias_dashboard;
-- DROP TABLE IF EXISTS cmms_test.licencia_pagos;
-- DROP TABLE IF EXISTS cmms_test.licencia_detalle_usuarios;
-- DROP TABLE IF EXISTS cmms_test.licencias;
-- DROP TABLE IF EXISTS cmms_test.tipo_usuario_has_plans;
-- DROP TABLE IF EXISTS cmms_test.tipos_usuario;
-- DROP TABLE IF EXISTS cmms_test.passkeys;
-- DROP TABLE IF EXISTS cmms_test.sessions;
-- DROP TABLE IF EXISTS cmms_test.cache;
-- DROP TABLE IF EXISTS cmms_test.cache_locks;
-- DROP TABLE IF EXISTS cmms_test.job_batches;
-- DROP TABLE IF EXISTS cmms_test.password_reset_tokens;
-- ALTER TABLE cmms_test.users
--     DROP COLUMN two_factor_secret,
--     DROP COLUMN two_factor_recovery_codes,
--     DROP COLUMN two_factor_confirmed_at;

-- =====================================================================
-- 8) ACTUALIZACIÓN INCREMENTAL (2026-12-14)
--    Solo para una base que YA tenía la convivencia del 2026-12-08.
--    MySQL no admite ADD COLUMN IF NOT EXISTS: primero revisa qué falta.
-- =====================================================================

-- 8.1) ¿Qué ya existe? (columnas: 0..3)
SELECT table_name, column_name
FROM information_schema.columns
WHERE
    table_schema = 'cmms_test'
    AND (
        (table_name = 'licencias' AND column_name IN ('implementacion', 'implementacion_unica'))
        OR (table_name = 'licencia_pagos' AND column_name = 'implementacion')
    );

-- 8.2) Implementación en licencias (omitir si 8.1 ya la muestra)
ALTER TABLE cmms_test.licencias
    ADD COLUMN `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Costo de implementación en USD (0 = sin implementación)' AFTER `descuento`,
    ADD COLUMN `implementacion_unica` TINYINT(1) NOT NULL DEFAULT 1
        COMMENT '1 = se cobra solo en el primer pago; 0 = se cobra en cada pago (incluida en monto)' AFTER `implementacion`;

-- 8.3) Implementación en licencia_pagos (omitir si 8.1 ya la muestra)
ALTER TABLE cmms_test.licencia_pagos
    ADD COLUMN `implementacion` DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Parte del monto que es implementación en USD (0 = no incluye)' AFTER `monto`;

-- 8.4) Comentarios actualizados (no cambian datos ni tipos; se puede repetir)
ALTER TABLE cmms_test.licencias
    MODIFY `monto` DECIMAL(12, 2) NOT NULL
        COMMENT 'Monto por periodo: plan.monto + suma(licencia_detalle_usuarios) + implementacion (si no es unica) - descuento';

ALTER TABLE cmms_test.licencia_pagos
    MODIFY `monto` DECIMAL(12, 2) NOT NULL COMMENT 'Total cobrado: periodo + implementacion',
    MODIFY `fecha_vencimiento_anterior` DATE DEFAULT NULL
        COMMENT 'NULL = pago de venta / activación; con fecha = renovación';

-- 8.5) Reversión de esta sección (comentada a propósito)
-- ALTER TABLE cmms_test.licencia_pagos DROP COLUMN implementacion;
-- ALTER TABLE cmms_test.licencias DROP COLUMN implementacion_unica, DROP COLUMN implementacion;

-- =====================================================================
-- 9) ACTUALIZACIÓN INCREMENTAL (2026-12-16): tipos de usuario por plan
--    Para una base que ya tenía la convivencia (con la sección 8 aplicada).
--
--    · Crea tipo_usuario_has_plans (plan_id, tipo_usuario_id, costo).
--    · tipos_usuario: se quita precio_unitario y codigo deja de ser único.
--    · licencias: monto_plan_aplicado (precio del plan pactado en la venta).
--
--    Los tipos de usuario que ya existen quedan SIN plan: no se ofrecen en
--    licencias nuevas. Las licencias existentes no pierden nada: su detalle
--    guarda el precio aplicado y siguen mostrándose al editarlas.
-- =====================================================================

-- 9.1) Verificación previa
SELECT COUNT(*) AS pivote_ya_existe              -- debe ser 0
FROM information_schema.tables
WHERE table_schema = 'cmms_test' AND table_name = 'tipo_usuario_has_plans';

SELECT table_name, column_name                    -- debe mostrar solo precio_unitario
FROM information_schema.columns
WHERE table_schema = 'cmms_test'
    AND (
        (table_name = 'tipos_usuario' AND column_name = 'precio_unitario')
        OR (table_name = 'licencias' AND column_name = 'monto_plan_aplicado')
    );

-- Respaldo de los precios que se van a borrar (solo para consultarlos)
SELECT id, codigo, nombre, precio_unitario, activo FROM cmms_test.tipos_usuario ORDER BY id;

-- 9.2) Tabla pivote
CREATE TABLE cmms_test.tipo_usuario_has_plans (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `plan_id` INT UNSIGNED NOT NULL,
    `tipo_usuario_id` INT UNSIGNED NOT NULL,
    `costo` DECIMAL(10, 2) NOT NULL COMMENT 'Precio por usuario de este tipo en este plan (periodo = plans.lapso)',
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tipo_usuario_has_plans_unico` (`plan_id`, `tipo_usuario_id`),
    KEY `tipo_usuario_has_plans_tipo_index` (`tipo_usuario_id`),
    CONSTRAINT `tipo_usuario_has_plans_plan_foreign` FOREIGN KEY (`plan_id`) REFERENCES cmms_test.plans (`id`),
    CONSTRAINT `tipo_usuario_has_plans_tipo_foreign` FOREIGN KEY (`tipo_usuario_id`) REFERENCES cmms_test.tipos_usuario (`id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;

-- 9.3) tipos_usuario: sin precio y con código repetible
ALTER TABLE cmms_test.tipos_usuario
    DROP INDEX `tipos_usuario_codigo_unique`,
    DROP COLUMN `precio_unitario`,
    MODIFY `codigo` VARCHAR(10) NOT NULL COMMENT 'GT-1, GT-2, GT-3 (nivel del cargo; se puede repetir)';

-- 9.4) licencias: precio del plan pactado
ALTER TABLE cmms_test.licencias
    ADD COLUMN `monto_plan_aplicado` DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Precio del plan pactado en la venta (copia de plans.monto)' AFTER `plan_id`,
    MODIFY `monto` DECIMAL(12, 2) NOT NULL
        COMMENT 'Monto por periodo: monto_plan_aplicado + suma(licencia_detalle_usuarios) + implementacion (si no es unica) - descuento';

-- Las licencias que ya existen toman el precio actual de su plan
UPDATE cmms_test.licencias l
JOIN cmms_test.plans p ON p.id = l.plan_id
SET l.monto_plan_aplicado = p.monto;

ALTER TABLE cmms_test.licencia_detalle_usuarios
    MODIFY `precio_unitario_aplicado` DECIMAL(10, 2) NOT NULL
        COMMENT 'Copia de tipo_usuario_has_plans.costo al momento de la venta';

-- 9.5) Verificación posterior
SELECT COUNT(*) AS pivote FROM information_schema.tables
WHERE table_schema = 'cmms_test' AND table_name = 'tipo_usuario_has_plans';               -- 1

SELECT COUNT(*) AS precio_unitario_sigue FROM information_schema.columns
WHERE table_schema = 'cmms_test' AND table_name = 'tipos_usuario' AND column_name = 'precio_unitario';  -- 0

SELECT COUNT(*) AS indice_unico_codigo FROM information_schema.statistics
WHERE table_schema = 'cmms_test' AND table_name = 'tipos_usuario' AND index_name = 'tipos_usuario_codigo_unique';  -- 0

SELECT l.id, l.codigo_licencia, p.nombre AS plan, p.monto AS precio_plan, l.monto_plan_aplicado
FROM cmms_test.licencias l JOIN cmms_test.plans p ON p.id = l.plan_id;   -- precio_plan = monto_plan_aplicado

-- 9.6) Reversión de esta sección (comentada a propósito)
-- ALTER TABLE cmms_test.licencias DROP COLUMN monto_plan_aplicado;
-- ALTER TABLE cmms_test.tipos_usuario ADD COLUMN `precio_unitario` DECIMAL(10, 2) NOT NULL DEFAULT 0.00 AFTER `nombre`;
-- DROP TABLE IF EXISTS cmms_test.tipo_usuario_has_plans;
--   (el índice único de codigo solo se puede volver a crear si no hay códigos repetidos)

-- =====================================================================
-- 10) PLANTILLA para cargar tipos de usuario por plan (a mano, para verificar)
--     Opcional: lo mismo se hace desde la pantalla Tipos de usuario.
--     Un tipo = una fila en tipos_usuario + una fila en la pivote.
-- =====================================================================

-- 10.1) Planes disponibles y su periodo
-- SELECT id, nombre, CASE lapso WHEN 'M' THEN 'Mensual' WHEN 'A' THEN 'Anual' END AS periodo,
--        CASE tipo WHEN '1' THEN 'Primario' WHEN '2' THEN 'Personal' ELSE 'Otro' END AS tipo
-- FROM cmms_test.plans ORDER BY nombre, lapso;

-- 10.2) Crear un tipo para un plan (repetir por cada tipo; cambia los 4 valores)
-- START TRANSACTION;
-- INSERT INTO cmms_test.tipos_usuario (codigo, nombre, activo, created_at, updated_at)
-- VALUES ('GT-1', 'Administrador', 1, NOW(), NOW());
-- INSERT INTO cmms_test.tipo_usuario_has_plans (plan_id, tipo_usuario_id, costo, created_at, updated_at)
-- VALUES (1 /* plan_id */, LAST_INSERT_ID(), 10.00 /* costo */, NOW(), NOW());
-- COMMIT;

-- 10.3) Revisar lo cargado
-- SELECT p.nombre AS plan, p.lapso, t.codigo, t.nombre, h.costo, t.activo
-- FROM cmms_test.tipo_usuario_has_plans h
-- JOIN cmms_test.plans p ON p.id = h.plan_id
-- JOIN cmms_test.tipos_usuario t ON t.id = h.tipo_usuario_id
-- ORDER BY p.nombre, p.lapso, t.codigo, t.nombre;

-- =====================================================================
-- 11) ACTUALIZACIÓN INCREMENTAL (2026-12-21): pagos con estado
--     Para una base que ya tenía la sección 9.
--
--     · estado: P = Pendiente, F = Facturado, C = Pagado.
--     · fecha_pendiente (fecha de registro), fecha_facturado, fecha_pagado.
--       fecha_pago pasa a llamarse fecha_pagado y queda vacía hasta que se pague.
--     · descripcion (texto libre) y quién facturó / quién marcó pagado.
--     · Los pagos que ya existen (de prueba) quedan como Pagados, con las
--       3 fechas iguales.
-- =====================================================================

-- 11.1) Verificación previa: debe mostrar solo fecha_pago
SELECT column_name FROM information_schema.columns
WHERE table_schema = 'cmms_test' AND table_name = 'licencia_pagos'
  AND column_name IN ('fecha_pago', 'estado', 'fecha_pendiente', 'fecha_facturado', 'fecha_pagado',
                      'descripcion', 'facturado_por', 'pagado_por');

-- 11.2) Columnas nuevas
ALTER TABLE cmms_test.licencia_pagos
    ADD COLUMN `estado` CHAR(1) NOT NULL DEFAULT 'P'
        COMMENT 'P=Pendiente, F=Facturado, C=Pagado' AFTER `licencia_id`,
    ADD COLUMN `fecha_pendiente` DATETIME NULL DEFAULT NULL
        COMMENT 'Fecha de registro del pago (estado Pendiente)' AFTER `estado`,
    ADD COLUMN `fecha_facturado` DATETIME NULL DEFAULT NULL
        COMMENT 'Cuándo se facturó (estado F o C)' AFTER `fecha_pendiente`,
    ADD COLUMN `descripcion` TEXT NULL AFTER `implementacion`,
    ADD COLUMN `facturado_por` INT UNSIGNED DEFAULT NULL
        COMMENT 'FK a users: quién lo marcó facturado' AFTER `registrado_por`,
    ADD COLUMN `pagado_por` INT UNSIGNED DEFAULT NULL
        COMMENT 'FK a users: quién lo marcó pagado' AFTER `facturado_por`,
    ADD KEY `licencia_pagos_estado_index` (`estado`),
    ADD KEY `licencia_pagos_facturado_por_foreign` (`facturado_por`),
    ADD KEY `licencia_pagos_pagado_por_foreign` (`pagado_por`),
    ADD CONSTRAINT `licencia_pagos_facturado_por_foreign` FOREIGN KEY (`facturado_por`)
        REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT `licencia_pagos_pagado_por_foreign` FOREIGN KEY (`pagado_por`)
        REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- 11.3) fecha_pago pasa a ser fecha_pagado (vacía hasta que se pague)
ALTER TABLE cmms_test.licencia_pagos
    CHANGE COLUMN `fecha_pago` `fecha_pagado` DATETIME NULL DEFAULT NULL
        COMMENT 'Cuándo se pagó (estado C)' AFTER `fecha_facturado`,
    MODIFY `fecha_vencimiento_anterior` DATE DEFAULT NULL
        COMMENT 'NULL = primer pago (no extiende); con fecha = renovación',
    MODIFY `registrado_por` INT UNSIGNED DEFAULT NULL COMMENT 'FK a users: quién lo registró';

-- 11.4) Los pagos de prueba quedan como Pagados, con las 3 fechas iguales
UPDATE cmms_test.licencia_pagos
SET estado = 'C',
    fecha_pendiente = fecha_pagado,
    fecha_facturado = fecha_pagado,
    facturado_por = registrado_por,
    pagado_por = registrado_por;

-- 11.5) La fecha de registro es obligatoria (y se busca/ordena por ella)
ALTER TABLE cmms_test.licencia_pagos
    MODIFY `fecha_pendiente` DATETIME NOT NULL
        COMMENT 'Fecha de registro del pago (estado Pendiente)',
    ADD KEY `licencia_pagos_fecha_pendiente_index` (`fecha_pendiente`);

-- 11.6) Verificación posterior
SELECT id, licencia_id, estado, fecha_pendiente, fecha_facturado, fecha_pagado, monto, descripcion
FROM cmms_test.licencia_pagos
ORDER BY fecha_pendiente DESC;          -- todos con estado C y las 3 fechas llenas

SELECT COUNT(*) AS columnas_nuevas FROM information_schema.columns
WHERE table_schema = 'cmms_test' AND table_name = 'licencia_pagos'
  AND column_name IN ('estado', 'fecha_pendiente', 'fecha_facturado', 'fecha_pagado',
                      'descripcion', 'facturado_por', 'pagado_por');            -- 7

-- 11.7) (OPCIONAL) Quitar el permiso beta.licenses.renovar: el botón Renovar ya no
--       existe (se renueva registrando un pago). El seeder ya no lo crea.
-- DELETE rp FROM cmms_test.role_has_permissions rp
--     JOIN cmms_test.permissions p ON p.id = rp.permission_id
--     WHERE p.name = 'beta.licenses.renovar' AND p.shown_in = 'D';
-- DELETE mp FROM cmms_test.model_has_permissions mp
--     JOIN cmms_test.permissions p ON p.id = mp.permission_id
--     WHERE p.name = 'beta.licenses.renovar' AND p.shown_in = 'D';
-- DELETE FROM cmms_test.permissions WHERE name = 'beta.licenses.renovar' AND shown_in = 'D';

-- 11.8) Reversión de esta sección (comentada a propósito)
-- ALTER TABLE cmms_test.licencia_pagos
--     DROP FOREIGN KEY licencia_pagos_facturado_por_foreign,
--     DROP FOREIGN KEY licencia_pagos_pagado_por_foreign;
-- UPDATE cmms_test.licencia_pagos SET fecha_pagado = fecha_pendiente WHERE fecha_pagado IS NULL;
-- ALTER TABLE cmms_test.licencia_pagos
--     CHANGE COLUMN `fecha_pagado` `fecha_pago` DATETIME NOT NULL AFTER `licencia_id`,
--     DROP INDEX licencia_pagos_estado_index,
--     DROP INDEX licencia_pagos_fecha_pendiente_index,
--     DROP INDEX licencia_pagos_facturado_por_foreign,
--     DROP INDEX licencia_pagos_pagado_por_foreign,
--     DROP COLUMN estado, DROP COLUMN fecha_pendiente, DROP COLUMN fecha_facturado,
--     DROP COLUMN descripcion, DROP COLUMN facturado_por, DROP COLUMN pagado_por;

-- =====================================================================
-- 12) ACTUALIZACIÓN INCREMENTAL (2026-12-22): código de pago y anulación
--     Para una base que ya tenía la sección 11.
--
--     · codigo: P000001, P000002... correlativo SIN huecos. Lo genera el
--       backend al registrar (último + 1). Los pagos que ya existen se
--       numeran por orden de creación (id).
--     · Anular ya NO borra: el pago queda con estado X (Anulado), conserva su
--       código y se guarda cuándo y quién lo anuló. Así no hay huecos.
-- =====================================================================

-- 12.1) Verificación previa: debe devolver 0 filas
SELECT column_name FROM information_schema.columns
WHERE table_schema = 'cmms_test' AND table_name = 'licencia_pagos'
  AND column_name IN ('codigo', 'fecha_anulado', 'anulado_por');

-- 12.2) Columnas nuevas (codigo se agrega vacío y se llena en 12.3)
ALTER TABLE cmms_test.licencia_pagos
    ADD COLUMN `codigo` VARCHAR(10) NULL DEFAULT NULL
        COMMENT 'P000001, P000002... correlativo sin huecos (lo genera el backend)' AFTER `id`,
    ADD COLUMN `fecha_anulado` DATETIME NULL DEFAULT NULL
        COMMENT 'Cuándo se anuló (estado X)' AFTER `fecha_pagado`,
    ADD COLUMN `anulado_por` INT UNSIGNED DEFAULT NULL
        COMMENT 'FK a users: quién lo anuló' AFTER `pagado_por`,
    MODIFY `estado` CHAR(1) NOT NULL DEFAULT 'P'
        COMMENT 'P=Pendiente, F=Facturado, C=Pagado, X=Anulado',
    ADD KEY `licencia_pagos_anulado_por_foreign` (`anulado_por`),
    ADD CONSTRAINT `licencia_pagos_anulado_por_foreign` FOREIGN KEY (`anulado_por`)
        REFERENCES cmms_test.users (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- 12.3) Código de los pagos que ya existen: por orden de creación
UPDATE cmms_test.licencia_pagos p
JOIN (
    SELECT id, ROW_NUMBER() OVER (ORDER BY id) AS n
    FROM cmms_test.licencia_pagos
) x ON x.id = p.id
SET p.codigo = CONCAT('P', LPAD(x.n, 6, '0'));

-- 12.4) El código es obligatorio y único
ALTER TABLE cmms_test.licencia_pagos
    MODIFY `codigo` VARCHAR(10) NOT NULL
        COMMENT 'P000001, P000002... correlativo sin huecos (lo genera el backend)',
    ADD UNIQUE KEY `licencia_pagos_codigo_unique` (`codigo`);

-- 12.5) Verificación posterior
SELECT id, codigo, estado, fecha_pendiente FROM cmms_test.licencia_pagos ORDER BY id;   -- P000001, P000002...

SELECT COUNT(*) AS sin_codigo FROM cmms_test.licencia_pagos WHERE codigo IS NULL;      -- 0

-- 12.6) Reversión de esta sección (comentada a propósito)
-- ALTER TABLE cmms_test.licencia_pagos DROP FOREIGN KEY licencia_pagos_anulado_por_foreign;
-- ALTER TABLE cmms_test.licencia_pagos
--     DROP INDEX licencia_pagos_codigo_unique,
--     DROP INDEX licencia_pagos_anulado_por_foreign,
--     DROP COLUMN codigo, DROP COLUMN fecha_anulado, DROP COLUMN anulado_por,
--     MODIFY `estado` CHAR(1) NOT NULL DEFAULT 'P' COMMENT 'P=Pendiente, F=Facturado, C=Pagado';
--   (antes, decide qué hacer con los pagos en estado X: con la versión anterior no existen)
