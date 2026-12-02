-- 044_suscripciones_por_local.sql
-- Vigencia y cobro independiente por cada local ($10.000 + IVA / mes o $100.000 + IVA / año por local).
-- Mantiene suscripciones_empresa por compatibilidad y migra los locales existentes sin pérdida de vigencia.

CREATE TABLE IF NOT EXISTS suscripciones_local (
    empresa_id BIGINT UNSIGNED NOT NULL,
    local_codigo VARCHAR(24) NOT NULL,
    plan_codigo ENUM('mensual', 'anual') NOT NULL DEFAULT 'mensual',
    estado ENUM('trial', 'activa', 'mora', 'suspendida', 'cancelada') NOT NULL DEFAULT 'trial',
    trial_hasta DATETIME(6) NOT NULL,
    periodo_actual_hasta DATETIME(6) NULL,
    ultimo_pago_en DATETIME(6) NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (empresa_id, local_codigo),
    KEY idx_susc_local_estado (estado, periodo_actual_hasta),
    FOREIGN KEY (empresa_id, local_codigo) REFERENCES locales (empresa_id, codigo)
) ENGINE=InnoDB;

ALTER TABLE suscripcion_pagos
    ADD COLUMN IF NOT EXISTS local_codigo VARCHAR(24) NULL AFTER empresa_id;

-- Migrar locales existentes heredando la vigencia actual de suscripciones_empresa (o 30 días de trial si no tenía)
INSERT IGNORE INTO suscripciones_local (
    empresa_id,
    local_codigo,
    plan_codigo,
    estado,
    trial_hasta,
    periodo_actual_hasta,
    ultimo_pago_en
)
SELECT
    l.empresa_id,
    l.codigo,
    COALESCE(se.plan_codigo, 'mensual'),
    COALESCE(se.estado, 'trial'),
    COALESCE(se.trial_hasta, UTC_TIMESTAMP(6) + INTERVAL 30 DAY),
    se.periodo_actual_hasta,
    se.ultimo_pago_en
FROM locales l
LEFT JOIN suscripciones_empresa se ON se.empresa_id = l.empresa_id;
