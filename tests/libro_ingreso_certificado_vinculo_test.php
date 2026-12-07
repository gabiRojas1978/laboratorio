<?php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../includes/libro_ingreso.php';
require __DIR__ . '/../includes/libro_ingreso_certificado.php';
require __DIR__ . '/../includes/format_helpers.php';

function verificar_certificado_vinculo(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

$db = db();
$_SESSION['user'] = ['id' => null, 'id_empresa' => 4];
$db->exec('CREATE TEMPORARY TABLE libro_ingreso (
    id_libro_ingreso INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT,
    nro_muestra VARCHAR(20), nro_inase INT, fecha_entrada DATE
)');
$db->exec("INSERT INTO libro_ingreso VALUES (7, 4, 12, 8, 'M1', 3, '2026-10-01'), (8, 4, 12, 8, 'M2', 4, '2026-10-01'), (9, 5, 12, 8, 'M1', 3, '2026-10-01')");
$db->exec('CREATE TEMPORARY TABLE libro_ingreso_boletines (id_libro_ingreso INT, tipo_boletin VARCHAR(60), id_boletin INT)');
$fuentes = [
    'germinacion' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion', 'germinacion', 'no'],
    'germinacion_curado' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion_curado', 'germinacion', 'si'],
    'energia' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion', 'germinacion', 'no'],
    'energia_curada' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_germinacion_curado', 'germinacion', 'si'],
    'cold_test' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_cold_test', 'cold_test', null],
    'envejecimiento' => ['boletines_germinacion', 'id_boletin_germinacion', 'fecha_segundo_conteo', 'boletin_envejecimiento_acelerado', 'envejecimiento_acelerado', null],
    'pureza' => ['boletines_pureza', 'id_boletin_pureza', 'fecha_analisis', 'boletin_pureza', null, null],
    'peso' => ['boletines_peso_1000_semillas', 'id_boletin_peso', 'fecha_boletin', 'boletin_peso_1000_semillas', null, null],
    'malezas' => ['boletines_malezas', 'id_boletin_malezas', 'fecha_analisis', 'boletin_malezas', null, null],
    'tetrazolio' => ['boletines_tetrazolio', 'id_boletin_tetrazolio', 'fecha_finalizacion', 'boletin_tetrazolio', null, null],
    'tetrazolio_soja' => ['boletines_tetrazolio_soja', 'id_boletin_tetrazolio_soja', 'fecha_analisis', 'boletin_tetrazolio_soja', null, null],
];
foreach (array_unique(array_column($fuentes, 0)) as $tabla) {
    [$nombre, $clave, $fecha] = array_values(array_filter($fuentes, fn(array $f): bool => $f[0] === $tabla))[0];
    $db->exec("CREATE TEMPORARY TABLE $nombre ($clave INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT, muestra_nro VARCHAR(100), $fecha DATE, tipo_boletin VARCHAR(60), estado VARCHAR(30), pretratamiento_aplica VARCHAR(3), primer_promedio DECIMAL(6,2))");
}
$db->exec('CREATE TEMPORARY TABLE boletin_germinacion_repeticiones (id_boletin_germinacion INT, primer_conteo_normales INT)');
$ingreso = ['id_libro_ingreso' => 7, 'id_cliente' => 12, 'id_especie' => 8, 'nro_muestra' => 'M1'];
$id = 100;
foreach ($fuentes as $fuente => [$tabla, $clave, $fecha, $tipoVinculo, $tipo, $tratamiento]) {
    $db->exec('DELETE FROM libro_ingreso_boletines');
    $id += 2;
    $insert = $db->prepare("INSERT INTO $tabla ($clave, id_empresa, id_cliente, id_especie, muestra_nro, $fecha, tipo_boletin, estado, pretratamiento_aplica, primer_promedio) VALUES (?, 4, 12, 8, 'M1', '2026-10-10', ?, 'finalizado', ?, 80)");
    $insert->execute([$id, $tipo, $tratamiento]);
    $insert->execute([$id + 1, $tipo, $tratamiento]);
    $statement = $db->prepare('INSERT INTO libro_ingreso_boletines VALUES (7, ?, ?)');
    $statement->execute([$tipoVinculo, $id]);
    if ($tabla === 'boletines_germinacion') {
        $db->exec("INSERT INTO boletin_germinacion_repeticiones VALUES ($id, 80), (" . ($id + 1) . ", 80)");
    }
    $candidatos = libro_ingreso_candidatos_certificado($ingreso, 4, $fuente);
    verificar_certificado_vinculo(array_map('intval', array_column($candidatos, 'id_origen')) === [$id], "$fuente debe usar solo el boletín vinculado.");
    $db->exec("UPDATE $tabla SET muestra_nro = 'M2' WHERE $clave = $id");
    verificar_certificado_vinculo(libro_ingreso_candidatos_certificado($ingreso, 4, $fuente) === [], "$fuente debe rechazar una muestra distinta.");
}

$definicion = $db->query('SHOW CREATE TABLE certificados')->fetch(PDO::FETCH_NUM)[1];
$definicion = preg_replace('/,\s*CONSTRAINT\s+`[^`]+`[^\n,]*/', '', $definicion);
$definicion = preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $definicion);
$db->exec($definicion);
if ($db->query("SHOW COLUMNS FROM certificados LIKE 'id_libro_ingreso'")->fetch() === false) {
    $db->exec('ALTER TABLE certificados ADD COLUMN id_libro_ingreso INT NULL');
}
$db->exec('CREATE TEMPORARY TABLE clientes (id_cliente INT, id_empresa INT)');
$db->exec('CREATE TEMPORARY TABLE especies (id_especie INT, id_empresa INT)');
$db->exec('INSERT INTO clientes VALUES (12, 4)');
$db->exec('INSERT INTO especies VALUES (8, 4)');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = ['page' => 'CertificadoINASE', 'ingreso_id' => '7'];
$page = 'CertificadoINASE';
$_POST = [
    'save_certificado' => '1', 'tipo_certificado' => 'certificadoinase',
    'ingreso_id' => '7', 'ingreso_muestra' => 'M2',
    'id_cliente_certificado' => '12', 'id_especie_certificado' => '8',
    'nro_analisis_certificado' => '03', 'fecha_muestras_certificado' => '2026-10-01',
    'fecha_finalizacion_ensayos_certificado' => '2026-10-10',
];
$certForm = [];
$errors = [];
require __DIR__ . '/../handlers/certificados.php';
verificar_certificado_vinculo($errors !== [] && (int) $db->query('SELECT COUNT(*) FROM certificados')->fetchColumn() === 0, 'Debe rechazar la muestra de otro ingreso sin guardar.');
$_POST['ingreso_id'] = '9';
$_POST['ingreso_muestra'] = 'M1';
$_GET['ingreso_id'] = '9';
$errors = [];
require __DIR__ . '/../handlers/certificados.php';
verificar_certificado_vinculo($errors !== [] && (int) $db->query('SELECT COUNT(*) FROM certificados')->fetchColumn() === 0, 'Debe rechazar un ingreso de otra empresa.');
$_POST['ingreso_id'] = '7';
$_GET['ingreso_id'] = '7';
$_POST['ingreso_muestra'] = 'M1';
$errors = [];
require __DIR__ . '/../handlers/certificados.php';
verificar_certificado_vinculo($errors === [], 'Debe guardar el certificado válido: ' . implode('; ', $errors));
$guardado = $db->query('SELECT id_libro_ingreso FROM certificados')->fetchColumn();
verificar_certificado_vinculo((int) $guardado === 7, 'Debe persistir el vínculo del certificado con el ingreso.');

echo "OK: precarga exclusiva de boletines vinculados y vínculo persistente del certificado.\n";
