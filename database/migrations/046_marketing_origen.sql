-- Origen de marketing: qué publicación o campaña trajo a cada comercio registrado,
-- y eventos anónimos de la landing (visitas, clic a registrarse, clic a WhatsApp).
-- No guarda datos personales: el visitante es un hash de un identificador aleatorio del navegador.
CREATE TABLE IF NOT EXISTS marketing_origenes (
    empresa_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    ref VARCHAR(40) NULL,
    utm_source VARCHAR(80) NULL,
    utm_medium VARCHAR(80) NULL,
    utm_campaign VARCHAR(80) NULL,
    utm_content VARCHAR(80) NULL,
    sitio VARCHAR(80) NULL,
    primer_contacto DATETIME(6) NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_mkt_origen_ref (ref),
    CONSTRAINT fk_mkt_origen_empresa FOREIGN KEY (empresa_id) REFERENCES empresas (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS marketing_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('visita', 'clic_registro', 'whatsapp') NOT NULL,
    ref VARCHAR(40) NULL,
    utm_source VARCHAR(80) NULL,
    utm_content VARCHAR(80) NULL,
    sitio VARCHAR(80) NULL,
    visitante_hash CHAR(64) NOT NULL,
    dia DATE NOT NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uk_mkt_evento_dia (tipo, visitante_hash, dia),
    KEY idx_mkt_evento_dia (dia, ref)
) ENGINE=InnoDB;
