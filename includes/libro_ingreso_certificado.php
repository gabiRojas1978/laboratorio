<?php

declare(strict_types=1);

function libro_ingreso_para_certificado(mixed $id, int $empresa): array
{
    $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new InvalidArgumentException('El ingreso seleccionado no es válido.');
    }
    $statement = db()->prepare('SELECT * FROM libro_ingreso WHERE id_libro_ingreso = :id AND id_empresa = :id_empresa LIMIT 1');
    $statement->execute([':id' => $id, ':id_empresa' => $empresa]);
    $ingreso = $statement->fetch();
    if ($ingreso === false) {
        throw new InvalidArgumentException('El ingreso seleccionado no existe o no pertenece a tu empresa.');
    }
    return $ingreso;
}

function libro_ingreso_fuentes_certificado(string $pagina): array
{
    if (!in_array($pagina, ['Certificadogeneral', 'CertificadoINASE', 'CertificadoTetrazolio'], true)) {
        throw new InvalidArgumentException('El tipo de certificado seleccionado no es válido.');
    }
    if ($pagina === 'CertificadoTetrazolio') {
        return ['tetrazolio_soja' => 'Tetrazolio de soja'];
    }
    $fuentes = [];
    if ($pagina === 'Certificadogeneral') {
        $fuentes['germinacion_curado'] = 'Poder germinativo curado (selecciona el ensayo con tratamiento)';
        $fuentes['energia'] = 'Energía germinativa sin tratamiento';
        $fuentes['energia_curada'] = 'Energía germinativa con tratamiento';
    } else {
        $fuentes['germinacion'] = 'Poder germinativo sin tratamiento';
    }
    $fuentes += [
        'pureza' => 'Pureza física-botánica',
        'peso' => 'Peso de 1000 semillas',
        'malezas' => 'Otras especies en número',
    ];
    if ($pagina === 'Certificadogeneral') {
        $fuentes['cold_test'] = 'Vigor: Cold Test (prueba de frío)';
        $fuentes['envejecimiento'] = 'Vigor por envejecimiento acelerado (se vuelca en Otras determinaciones)';
    } else {
        $fuentes['tetrazolio'] = 'Tetrazolio — no soja (se vuelca en Otras determinaciones)';
    }
    return $fuentes;
}

function libro_ingreso_certificado_directo_destino(array $determinaciones): ?string
{
    // Correspondencia determinación → certificado. Si todas las determinaciones del
    // ingreso apuntan al mismo certificado, se abre directamente; si están mezcladas
    // o hay alguna desconocida, se mantiene la selección manual del tipo.
    $correspondencias = [
        'Poder Germinativo' => 'CertificadoINASE',
        'Peso de 1000 semillas' => 'CertificadoINASE',
        'Pureza (soja-trigo-maiz-sorgo-girasol)' => 'CertificadoINASE',
        'Pureza (otras semillas y forrajeras)' => 'CertificadoINASE',
        'Vigor por tetrazolio' => 'CertificadoINASE',
        'Vigor por tetrazolio (otras semillas y forrajeras)' => 'CertificadoINASE',
        'Otras semillas en numero' => 'CertificadoINASE',
        'Energia Germinativa - 1° Conteo' => 'Certificadogeneral',
        'Energia Germinativo- 1ª Conteo Con tratamiento' => 'Certificadogeneral',
        'Poder germinativo Con tratamiento' => 'Certificadogeneral',
        'Cold Test-Vigor' => 'Certificadogeneral',
        'Vigor por Envejecimiento Acelerado' => 'Certificadogeneral',
        'Pureza Genetica (hilo-peroxidasa-hipocotilo)' => 'Certificadogeneral',
        'Peroxidasa en semilla de soja' => 'Certificadogeneral',
        'Test de Lavandina- Evaluacion de daño Mecanico' => 'Certificadogeneral',
        'Viabilidad por tetrazolio-Soja' => 'CertificadoTetrazolio',
        'Vigor por tetrazolio Soja' => 'CertificadoTetrazolio',
    ];
    $destinos = [];
    foreach ($determinaciones as $determinacion) {
        if (!isset($correspondencias[$determinacion])) {
            return null;
        }
        $destinos[$correspondencias[$determinacion]] = true;
    }
    return count($destinos) === 1 ? array_key_first($destinos) : null;
}

function libro_ingreso_seleccion_automatica(array $ingreso, int $empresa, string $pagina): array
{
    $seleccion = [];
    $avisos = [];
    $germinacionesSolicitadas = [];
    if ($pagina !== 'CertificadoTetrazolio') {
        $statement = db()->prepare(
            'SELECT d.nombre_determinacion_libro FROM libro_ingreso_determinaciones lid
             INNER JOIN determinaciones_libro_ingreso d ON d.id_determinacion_libro = lid.id_determinacion_libro AND d.id_empresa = :id_empresa
             WHERE lid.id_libro_ingreso = :id_ingreso'
        );
        $statement->execute([':id_empresa' => $empresa, ':id_ingreso' => $ingreso['id_libro_ingreso']]);
        $determinaciones = array_map('libro_ingreso_normalizar_determinacion', $statement->fetchAll(PDO::FETCH_COLUMN));
        $germinacionesSolicitadas = [
            'germinacion' => in_array('poder germinativo', $determinaciones, true),
            'germinacion_curado' => in_array('poder germinativo con tratamiento', $determinaciones, true),
            'energia' => in_array('energia germinativa - 1° conteo', $determinaciones, true),
            'energia_curada' => in_array('energia germinativo- 1ª conteo con tratamiento', $determinaciones, true)
                || in_array('energia germinativa - 1° conteo con tratamiento', $determinaciones, true),
        ];
    }
    foreach (libro_ingreso_fuentes_certificado($pagina) as $fuente => $label) {
        if (isset($germinacionesSolicitadas[$fuente]) && !$germinacionesSolicitadas[$fuente]) {
            continue;
        }
        $candidatos = libro_ingreso_candidatos_certificado($ingreso, $empresa, $fuente);
        if (count($candidatos) === 1) {
            $seleccion[$fuente] = (string) $candidatos[0]['id_origen'];
        } elseif (count($candidatos) > 1) {
            $avisos[] = 'Hay varios boletines que coinciden para "' . $label . '"; no se importó ninguno automáticamente.';
        } elseif (in_array($fuente, ['energia', 'energia_curada'], true)) {
            $avisos[] = 'No hay un boletín finalizado con primer conteo completo para "' . $label . '".';
        }
    }
    return [$seleccion, $avisos];
}

function libro_ingreso_candidatos_certificado(array $ingreso, int $empresa, string $fuente): array
{
    $tablas = [
        'germinacion' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion'],
        'germinacion_curado' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion_curado'],
        'energia' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion'],
        'energia_curada' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion_curado'],
        'cold_test' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_cold_test'],
        'envejecimiento' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_envejecimiento_acelerado'],
        'pureza' => ['boletines_pureza', 'id_boletin_pureza', 'fecha_analisis', 'boletin_pureza'],
        'peso' => ['boletines_peso_1000_semillas', 'id_boletin_peso', 'fecha_boletin', 'boletin_peso_1000_semillas'],
        'malezas' => ['boletines_malezas', 'id_boletin_malezas', 'fecha_analisis', 'boletin_malezas'],
        'tetrazolio' => ['boletines_tetrazolio', 'id_boletin_tetrazolio', 'fecha_finalizacion', 'boletin_tetrazolio'],
        'tetrazolio_soja' => ['boletines_tetrazolio_soja', 'id_boletin_tetrazolio_soja', 'fecha_analisis', 'boletin_tetrazolio_soja'],
    ];
    if (!isset($tablas[$fuente])) {
        throw new InvalidArgumentException('El tipo de boletín seleccionado no es válido.');
    }
    [$tabla, $clave, $fecha, $tipoVinculo] = $tablas[$fuente];
    $sql = "SELECT *, $clave AS id_origen, $fecha AS fecha_origen FROM $tabla
            WHERE id_empresa = :id_empresa AND id_cliente = :id_cliente AND id_especie <=> :id_especie
              AND muestra_nro = :muestra
              AND EXISTS (SELECT 1 FROM libro_ingreso_boletines lb
                          WHERE lb.id_libro_ingreso = :id_ingreso AND lb.tipo_boletin = :tipo_vinculo
                            AND lb.id_boletin = $tabla.$clave)";
    $params = [
        ':id_empresa' => $empresa,
        ':id_cliente' => $ingreso['id_cliente'],
        ':id_especie' => $ingreso['id_especie'],
        ':muestra' => $ingreso['nro_muestra'],
        ':id_ingreso' => $ingreso['id_libro_ingreso'],
        ':tipo_vinculo' => $tipoVinculo,
    ];
    // Los ensayos basados en germinación comparten tabla y se distinguen por tipo_boletin.
    $tiposGerminacion = [
        'germinacion' => 'germinacion',
        'germinacion_curado' => 'germinacion',
        'energia' => 'germinacion',
        'energia_curada' => 'germinacion',
        'cold_test' => 'cold_test',
        'envejecimiento' => 'envejecimiento_acelerado',
    ];
    if (isset($tiposGerminacion[$fuente])) {
        $sql .= " AND tipo_boletin = :tipo_boletin AND estado = 'finalizado'";
        $params[':tipo_boletin'] = $tiposGerminacion[$fuente];
    }
    if (in_array($fuente, ['germinacion', 'germinacion_curado', 'energia', 'energia_curada'], true)) {
        $sql .= ' AND pretratamiento_aplica = :pretratamiento';
        $params[':pretratamiento'] = in_array($fuente, ['germinacion_curado', 'energia_curada'], true) ? 'si' : 'no';
    }
    if (in_array($fuente, ['energia', 'energia_curada'], true)) {
        $sql .= ' AND primer_promedio IS NOT NULL
                  AND EXISTS (SELECT 1 FROM boletin_germinacion_repeticiones r
                              WHERE r.id_boletin_germinacion = boletines_germinacion.id_boletin_germinacion
                              HAVING COUNT(*) > 0 AND COUNT(r.primer_conteo_normales) = COUNT(*))';
    }
    $statement = db()->prepare($sql . " ORDER BY $clave DESC");
    $statement->execute($params);
    return $statement->fetchAll();
}

function libro_ingreso_precargar_certificado(array $form, array $ingreso, string $pagina, array $boletines): array
{
    $form['tipo_certificado'] = strtolower($pagina);
    $form['id_cliente_certificado'] = (string) $ingreso['id_cliente'];
    $form['id_especie_certificado'] = (string) ($ingreso['id_especie'] ?? '');
    $form['id_cultivar_certificado'] = $pagina === 'CertificadoTetrazolio' ? '' : (string) ($ingreso['id_cultivar'] ?? '');
    $form['nro_analisis_certificado'] = libro_ingreso_nro_inase_formateado((int) $ingreso['nro_inase']);
    $form['fecha_muestras_certificado'] = (string) $ingreso['fecha_entrada'];
    $form[$pagina === 'CertificadoTetrazolio' ? 'tetrazolio_detalle_certificado' : 'marca_lote_certificado'] = (string) ($ingreso['lote_observaciones'] ?? '');
    $form['otras_referencias_certificado'] = 'Muestra N° ' . $ingreso['nro_muestra'];
    $avisos = [];
    $fechas = [];
    $agregarOtraDeterminacion = static function (array $form, string $detalle): array {
        $texto = trim((string) ($form['otras_determinaciones_texto_certificado'] ?? ''));
        $form['otras_determinaciones_texto_certificado'] = $texto === '' ? $detalle : $texto . '; ' . $detalle;
        return $form;
    };
    foreach ($boletines as $fuente => $boletin) {
        if (!empty($boletin['fecha_origen'])) {
            $fechas[] = $boletin['fecha_origen'];
        }
        if (in_array($fuente, ['germinacion', 'germinacion_curado'], true)) {
            $prefijo = $fuente === 'germinacion' ? 'pg_' : 'pgc_';
            foreach (['plantulas_normales', 'plantulas_anormales', 'semillas_duras', 'semillas_frescas', 'semillas_muertas'] as $categoria) {
                $form[$prefijo . $categoria . '_certificado'] = (string) ($boletin['resultado_' . $categoria] ?? '');
            }
            if (!empty($boletin['fecha_siembra']) && !empty($boletin['fecha_segundo_conteo']) && $boletin['fecha_segundo_conteo'] >= $boletin['fecha_siembra']) {
                $form[$prefijo . 'numero_dias_certificado'] = (string) (new DateTimeImmutable($boletin['fecha_siembra']))->diff(new DateTimeImmutable($boletin['fecha_segundo_conteo']))->days;
            }
            if ($fuente === 'germinacion' && $pagina === 'CertificadoINASE' && $boletin['resultado_plantulas_anormales'] !== null) {
                $form = $agregarOtraDeterminacion($form, 'Plántulas anormales: ' . $boletin['resultado_plantulas_anormales'] . ' %');
            }
        } elseif ($fuente === 'energia' || $fuente === 'energia_curada') {
            $campo = $fuente === 'energia' ? 'energia_sin_tratamiento_certificado' : 'energia_con_tratamiento_certificado';
            $form[$campo] = (string) ($boletin['primer_promedio'] ?? '');
        } elseif ($fuente === 'pureza') {
            foreach ([
                'pureza_semilla_pura_certificado' => 'porcentaje_semilla_pura',
                'materia_inerte_certificado' => 'porcentaje_materia_inerte',
                'pureza_otras_semillas_certificado' => 'porcentaje_otras_semillas',
            ] as $campo => $origen) {
                $form[$campo] = number_format((float) $boletin[$origen], 2, '.', '');
            }
            $form['clase_materia_inerte_certificado'] = implode(', ', $boletin['materia_inerte_nombres']);
            $form['otras_semillas_certificado'] = implode(', ', $boletin['otras_semillas_nombres']);
        } elseif ($fuente === 'peso') {
            if ($boletin['resultado_peso_mil'] !== null) {
                $form = $agregarOtraDeterminacion($form, 'Peso de 1000 semillas: ' . $boletin['resultado_peso_mil'] . ' g');
            }
        } elseif ($fuente === 'cold_test') {
            $form['vigor_plantulas_normales_certificado'] = (string) ($boletin['resultado_plantulas_normales'] ?? '');
            if (!empty($boletin['fecha_siembra']) && !empty($boletin['fecha_segundo_conteo']) && $boletin['fecha_segundo_conteo'] >= $boletin['fecha_siembra']) {
                $form['vigor_nro_dias_certificado'] = (string) (new DateTimeImmutable($boletin['fecha_siembra']))->diff(new DateTimeImmutable($boletin['fecha_segundo_conteo']))->days;
            }
        } elseif ($fuente === 'envejecimiento') {
            if ($boletin['resultado_plantulas_normales'] !== null) {
                $form = $agregarOtraDeterminacion($form, 'Vigor por envejecimiento acelerado: ' . $boletin['resultado_plantulas_normales'] . ' %');
            }
        } elseif ($fuente === 'malezas') {
            $detalle = [];
            foreach ($boletin['especies_halladas'] as $especie) {
                $detalle[] = $especie['especie_latin'] . ': ' . $especie['numero_semillas'] . ' semillas';
            }
            $form['otras_semillas_certificado'] = trim(($form['otras_semillas_certificado'] ?? '') . '; ' . implode('; ', $detalle), '; ');
        } elseif ($fuente === 'tetrazolio') {
            if ($boletin['resultado_porcentaje'] !== null) {
                $form = $agregarOtraDeterminacion($form, 'Viabilidad por tetrazolio: ' . $boletin['resultado_porcentaje'] . ' %');
            }
            if ($boletin['resultado_no_viables_porcentaje'] !== null) {
                $form = $agregarOtraDeterminacion($form, 'No viables por tetrazolio: ' . $boletin['resultado_no_viables_porcentaje'] . ' %');
            }
        } elseif ($fuente === 'tetrazolio_soja') {
            $resultado = calcular_boletin_tetrazolio_soja($boletin['repeticiones']);
            $camposViabilidad = [
                'viable_sin_defectos' => 'viables_sin_defectos',
                'viable_defectos_leves' => 'viables_defectos_leves',
                'viable_defectos_moderados' => 'viables_defectos_moderados',
                'viable_defectos_severos' => 'viables_defectos_severos',
                'no_viables' => 'no_viables',
                'vigor_alto' => 'vigor_alto',
                'vigor_medio' => 'vigor_medio',
                'vigor_bajo' => 'vigor_bajo',
            ];
            foreach ($camposViabilidad as $campo => $origen) {
                $form['tetrazolio_' . $campo . '_certificado'] = number_format($resultado['categorias'][$origen]['porcentaje'], 2, '.', '');
            }
            foreach ([
                'danos_mecanicos' => 'danos_mecanicos',
                'danos_ambientes' => 'danos_ambiente',
                'danos_chinches' => 'danos_chinches',
                'danos_fracturas' => 'fracturas',
                'danos_otros' => 'otros_danos',
                'duras' => 'semillas_duras',
            ] as $campo => $origen) {
                $form['tetrazolio_' . $campo . '_certificado'] = number_format($resultado['danos_acumulados'][$origen]['porcentaje'], 2, '.', '');
            }
            $suma = 0.0;
            foreach (array_slice(array_keys($camposViabilidad), 0, 5) as $campo) {
                $suma += (float) $form['tetrazolio_' . $campo . '_certificado'];
            }
            if (abs($suma - 100.0) > 0.01) {
                $avisos[] = 'Los porcentajes de viabilidad redondeados no suman 100 %. Revisa los valores antes de guardar.';
            }
        }
    }
    if ($fechas !== []) {
        $form['fecha_finalizacion_ensayos_certificado'] = max($fechas);
    }
    foreach ([
        'clase_materia_inerte_certificado' => 'Clase de materia inerte',
        'otras_semillas_certificado' => 'Otras semillas',
    ] as $campo => $label) {
        if (mb_strlen($form[$campo] ?? '', 'UTF-8') > 100) {
            $avisos[] = $label . ' supera los 100 caracteres admitidos. Resume manualmente este detalle en el campo correspondiente: ' . $form[$campo];
            $form[$campo] = '';
        }
    }
    if (mb_strlen($form['otras_determinaciones_texto_certificado'] ?? '', 'UTF-8') > 255) {
        $avisos[] = 'Otras determinaciones supera los 255 caracteres admitidos. Resume manualmente este detalle en el campo correspondiente: ' . $form['otras_determinaciones_texto_certificado'];
        $form['otras_determinaciones_texto_certificado'] = '';
    }
    $avisos[] = 'Revisa los datos importados y las fechas antes de guardar. Los campos sin resultado disponible quedan pendientes.';
    return [$form, $avisos];
}

function libro_ingreso_importar_certificado(array $form, array $ingreso, int $empresa, string $pagina, array $seleccion): array
{
    $boletines = [];
    $fuentes = libro_ingreso_fuentes_certificado($pagina);
    foreach ($seleccion as $fuente => $id) {
        if (!isset($fuentes[$fuente]) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('La selección de boletines no es válida.');
        }
        $candidatos = array_column(libro_ingreso_candidatos_certificado($ingreso, $empresa, $fuente), null, 'id_origen');
        if (!isset($candidatos[$id])) {
            throw new InvalidArgumentException('El boletín seleccionado no corresponde a la muestra, cliente, especie o empresa, o no está finalizado.');
        }
        $boletines[$fuente] = $candidatos[$id];
    }
    if (isset($boletines['germinacion'], $boletines['germinacion_curado']) && $boletines['germinacion']['id_origen'] === $boletines['germinacion_curado']['id_origen']) {
        throw new InvalidArgumentException('Selecciona ensayos distintos para poder germinativo y poder germinativo curado.');
    }
    foreach ($boletines as $fuente => &$boletin) {
        if ($fuente === 'pureza') {
            $statement = db()->prepare('SELECT tipo_componente, nombre_componente FROM boletin_pureza_componentes WHERE id_boletin_pureza = :id ORDER BY id_componente_pureza');
            $statement->execute([':id' => $boletin['id_origen']]);
            $boletin['materia_inerte_nombres'] = [];
            $boletin['otras_semillas_nombres'] = [];
            foreach ($statement->fetchAll() as $componente) {
                $boletin[$componente['tipo_componente'] . '_nombres'][] = $componente['nombre_componente'];
            }
        } elseif ($fuente === 'malezas') {
            $statement = db()->prepare('SELECT especie_latin, numero_semillas FROM boletin_malezas_especies WHERE id_boletin_malezas = :id ORDER BY id_especie_hallada');
            $statement->execute([':id' => $boletin['id_origen']]);
            $boletin['especies_halladas'] = $statement->fetchAll();
        } elseif ($fuente === 'tetrazolio_soja') {
            $statement = db()->prepare('SELECT * FROM boletin_tetrazolio_soja_repeticiones WHERE id_boletin_tetrazolio_soja = :id ORDER BY nro_repeticion');
            $statement->execute([':id' => $boletin['id_origen']]);
            $boletin['repeticiones'] = $statement->fetchAll();
            if (count($boletin['repeticiones']) !== 4) {
                throw new InvalidArgumentException('El boletín de tetrazolio de soja debe tener cuatro repeticiones para precargar el certificado.');
            }
        }
    }
    unset($boletin);
    $ordenados = [];
    foreach ($fuentes as $fuente => $label) {
        if (isset($boletines[$fuente])) {
            $ordenados[$fuente] = $boletines[$fuente];
        }
    }
    return libro_ingreso_precargar_certificado($form, $ingreso, $pagina, $ordenados);
}
