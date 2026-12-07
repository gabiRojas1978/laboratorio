ALTER TABLE certificados
    ADD COLUMN id_libro_ingreso INT NULL,
    ADD KEY idx_certificado_libro_ingreso (id_libro_ingreso),
    ADD CONSTRAINT fk_certificado_libro_ingreso FOREIGN KEY (id_libro_ingreso)
        REFERENCES libro_ingreso(id_libro_ingreso) ON DELETE RESTRICT;
