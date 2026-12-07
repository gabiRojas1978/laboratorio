ALTER TABLE boletines_pureza
    ADD COLUMN muestra_nro VARCHAR(100) NULL AFTER analisis_nro,
    ADD KEY idx_boletin_pureza_empresa_muestra (id_empresa, muestra_nro);

UPDATE boletines_pureza b
INNER JOIN libro_ingreso_boletines lb
    ON lb.tipo_boletin = 'boletin_pureza' AND lb.id_boletin = b.id_boletin_pureza
INNER JOIN libro_ingreso li
    ON li.id_libro_ingreso = lb.id_libro_ingreso AND li.id_empresa = b.id_empresa
SET b.muestra_nro = li.nro_muestra
WHERE b.muestra_nro IS NULL;
