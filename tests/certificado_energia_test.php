<?php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../includes/libro_ingreso_certificado.php';
require __DIR__ . '/../includes/format_helpers.php';
require __DIR__ . '/../includes/certificado_pdf.php';

$db = db();
$db->exec('CREATE TEMPORARY TABLE boletines_germinacion (
    id_boletin_germinacion INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT,
    muestra_nro VARCHAR(100), tipo_boletin VARCHAR(30), estado VARCHAR(30),
    pretratamiento_aplica VARCHAR(3), primer_promedio DECIMAL(6,2), fecha_segundo_conteo DATE
)');
$db->exec('CREATE TEMPORARY TABLE boletin_germinacion_repeticiones (
    id_boletin_germinacion INT, primer_conteo_normales INT NULL
)');
$db->exec('CREATE TEMPORARY TABLE libro_ingreso_boletines (id_libro_ingreso INT, tipo_boletin VARCHAR(60), id_boletin INT)');
$db->exec("INSERT INTO boletines_germinacion VALUES
    (1, 4, 12, 8, 'M1', 'germinacion', 'finalizado', 'no', 0, '2026-10-10'),
    (2, 4, 12, 8, 'M1', 'germinacion', 'finalizado', 'si', 72.5, '2026-10-10'),
    (3, 4, 12, 8, 'M1', 'germinacion', 'primer_conteo', 'no', 80, NULL),
    (4, 4, 12, 8, 'M1', 'germinacion', 'finalizado', 'no', 50, '2026-10-10'),
    (5, 4, 12, 8, 'M1', 'germinacion', 'finalizado', 'no', NULL, '2026-10-10'),
    (6, 4, 12, 8, 'M1', 'germinacion', 'finalizado', 'no', 80, '2026-10-10'),
    (7, 5, 12, 8, 'M1', 'germinacion', 'finalizado', 'no', 80, '2026-10-10'),
    (8, 4, 12, 8, 'M2', 'germinacion', 'finalizado', 'no', 80, '2026-10-10'),
    (9, 4, 12, 8, 'M1', 'cold_test', 'finalizado', 'no', 80, '2026-10-10')");
$db->exec('INSERT INTO boletin_germinacion_repeticiones VALUES
    (1, 0), (1, 0), (2, 18), (2, 19), (3, 20), (4, 20), (4, NULL),
    (5, NULL), (7, 20), (8, 20), (9, 20)');

$ingreso = ['id_libro_ingreso' => 7, 'id_cliente' => 12, 'id_especie' => 8, 'nro_muestra' => 'M1'];
$db->exec("INSERT INTO libro_ingreso_boletines VALUES (7, 'boletin_germinacion', 1), (7, 'boletin_germinacion_curado', 2)");
$sinTratamiento = libro_ingreso_candidatos_certificado($ingreso, 4, 'energia');
$conTratamiento = libro_ingreso_candidatos_certificado($ingreso, 4, 'energia_curada');
if (array_column($sinTratamiento, 'id_origen') !== [1] || array_column($conTratamiento, 'id_origen') !== [2]) {
    throw new RuntimeException('La selección de energía debe aislar muestra y empresa y exigir tratamiento y primer conteo completos en boletines finalizados.');
}
if ((float) $sinTratamiento[0]['primer_promedio'] !== 0.0 || (float) $conTratamiento[0]['primer_promedio'] !== 72.5) {
    throw new RuntimeException('La selección debe conservar el promedio del primer conteo, incluido cero.');
}

$definicion = $db->query('SHOW CREATE TABLE certificados')->fetch(PDO::FETCH_NUM)[1];
$definicion = preg_replace('/,\s*CONSTRAINT\s+`[^`]+`[^\n,]*/', '', $definicion);
$definicion = preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $definicion);
$db->exec($definicion);
if ($db->query("SHOW COLUMNS FROM certificados LIKE 'id_libro_ingreso'")->fetch() === false) {
    $db->exec('ALTER TABLE certificados ADD COLUMN id_libro_ingreso INT NULL');
}
foreach (['energia_sin_tratamiento_certificado', 'energia_con_tratamiento_certificado'] as $campo) {
    if ($db->query("SHOW COLUMNS FROM certificados LIKE '$campo'")->fetch() !== false) {
        $db->exec("ALTER TABLE certificados DROP COLUMN $campo");
    }
}
$db->exec(file_get_contents(__DIR__ . '/../database/migrations/2026-12-02_certificado_energia.sql'));
$db->exec('CREATE TEMPORARY TABLE clientes (id_cliente INT, id_empresa INT)');
$db->exec('CREATE TEMPORARY TABLE especies (id_especie INT, id_empresa INT)');
$db->exec('INSERT INTO clientes VALUES (12, 4)');
$db->exec('INSERT INTO especies VALUES (8, 4)');
$_SESSION['user'] = ['id' => 1, 'id_empresa' => 4];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = [];
$page = 'Certificadogeneral';
$_POST = [
    'save_certificado' => '1', 'tipo_certificado' => 'certificadogeneral',
    'id_cliente_certificado' => '12', 'id_especie_certificado' => '8',
    'nro_analisis_certificado' => '1', 'fecha_muestras_certificado' => '2026-10-01',
    'fecha_finalizacion_ensayos_certificado' => '2026-10-10',
    'energia_sin_tratamiento_certificado' => '101',
];
$certForm = [];
$errors = [];
require __DIR__ . '/../handlers/certificados.php';
if (!in_array('Los porcentajes de energía germinativa deben ser valores entre 0 y 100.', $errors, true)) {
    throw new RuntimeException('Debe rechazar porcentajes de energía mayores a 100.');
}
$_POST['energia_sin_tratamiento_certificado'] = '0';
$_POST['energia_con_tratamiento_certificado'] = '72.5';
$errors = [];
require __DIR__ . '/../handlers/certificados.php';
if ($errors !== []) {
    throw new RuntimeException('No se pudo guardar el certificado: ' . implode('; ', $errors));
}
$guardado = $db->query('SELECT energia_sin_tratamiento_certificado, energia_con_tratamiento_certificado FROM certificados')->fetch();
if ($guardado === false || (float) $guardado['energia_sin_tratamiento_certificado'] !== 0.0 || (float) $guardado['energia_con_tratamiento_certificado'] !== 72.5) {
    throw new RuntimeException('El certificado debe guardar las dos energías, incluido cero.');
}
$html = certificate_optional_results_html($guardado);
if (!str_contains($html, 'Energía germinativa sin tratamiento') || !str_contains($html, '0%')
    || !str_contains($html, 'Energía germinativa con tratamiento') || !str_contains($html, '72.5%')) {
    throw new RuntimeException('El PDF debe mostrar ambas energías guardadas.');
}

echo "OK: selección, migración, guardado y PDF de energías en tablas temporales.\n";
