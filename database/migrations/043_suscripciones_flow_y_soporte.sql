-- 043_suscripciones_flow_y_soporte.sql
-- Suscripciones recurrentes automáticas con Flow (PAC tarjeta + pago directo)
-- y ampliación de categorías del centro de soporte de clientes.

CREATE TABLE IF NOT EXISTS suscripciones_empresa (
    empresa_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    plan_codigo ENUM('mensual', 'anual') NOT NULL DEFAULT 'mensual',
    estado ENUM('trial', 'activa', 'mora', 'suspendida', 'cancelada') NOT NULL DEFAULT 'trial',
    trial_hasta DATETIME(6) NOT NULL,
    periodo_actual_hasta DATETIME(6) NULL,
    flow_customer_id VARCHAR(80) NULL,
    flow_plan_id VARCHAR(80) NULL,
    flow_subscription_id VARCHAR(80) NULL,
    tarjeta_tipo VARCHAR(40) NULL,
    tarjeta_ultimos4 VARCHAR(8) NULL,
    ultimo_pago_en DATETIME(6) NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    KEY idx_susc_estado (estado, periodo_actual_hasta),
    KEY idx_susc_flow_sub (flow_subscription_id),
    FOREIGN KEY (empresa_id) REFERENCES empresas (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS suscripcion_pagos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    empresa_id BIGINT UNSIGNED NOT NULL,
    tipo ENUM('suscripcion', 'pago_unico', 'enrolamiento') NOT NULL DEFAULT 'pago_unico',
    plan_codigo ENUM('mensual', 'anual') NOT NULL DEFAULT 'mensual',
    commerce_order VARCHAR(80) NOT NULL,
    flow_order VARCHAR(80) NULL,
    flow_token VARCHAR(120) NULL,
    monto_clp INT UNSIGNED NOT NULL DEFAULT 0,
    estado ENUM('pendiente', 'pagado', 'rechazado', 'anulado') NOT NULL DEFAULT 'pendiente',
    detalle VARCHAR(255) NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    pagado_en DATETIME(6) NULL,
    UNIQUE KEY uk_pago_commerce_order (commerce_order),
    KEY idx_pago_empresa (empresa_id, id),
    KEY idx_pago_token (flow_token),
    FOREIGN KEY (empresa_id) REFERENCES empresas (id)
) ENGINE=InnoDB;

ALTER TABLE soporte_solicitudes
    MODIFY COLUMN tramite VARCHAR(40) NOT NULL;

ALTER TABLE soporte_solicitudes
    ADD COLUMN IF NOT EXISTS telefono_contacto VARCHAR(40) NULL AFTER paso;
