UPDATE libro_ingreso_boletines lb
INNER JOIN boletines_germinacion b ON b.id_boletin_germinacion = lb.id_boletin
SET lb.tipo_boletin = 'boletin_germinacion_curado'
WHERE lb.tipo_boletin = 'boletin_germinacion'
  AND b.tipo_boletin = 'germinacion'
  AND b.pretratamiento_aplica = 'si';
