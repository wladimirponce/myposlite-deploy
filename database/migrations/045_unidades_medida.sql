-- Amplía las unidades base de productos para soportar ventas en gramos (g) y litros (l),
-- además de unidades y kilogramos (kg).
ALTER TABLE productos
    MODIFY COLUMN unidad_base ENUM('unidad', 'kg', 'g', 'l') NOT NULL;
