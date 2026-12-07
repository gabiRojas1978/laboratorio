<?php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../includes/boletin_edicion.php';

function verificar_muestra(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

$_SESSION['user'] = ['id_empresa' => 4];
$db = db();
$db->exec('CREATE TEMPORARY TABLE libro_ingreso (
    id_libro_ingreso INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT,
    nro_muestra VARCHAR(100), nro_inase INT
)');
$db->exec('CREATE TEMPORARY TABLE libro_ingreso_boletines (
    id_libro_ingreso INT, tipo_boletin VARCHAR(60), id_boletin INT,
    PRIMARY KEY (id_libro_ingreso, tipo_boletin), UNIQUE KEY (tipo_boletin, id_boletin)
)');
$db->exec("INSERT INTO libro_ingreso VALUES (7, 4, 12, 8, '20260003', 3), (8, 4, 12, 8, '20260004', 4)");
$db->exec('CREATE TEMPORARY TABLE boletines_pureza (
    id_boletin_pureza INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT, analisis_nro VARCHAR(100)
)');
$db->exec("INSERT INTO boletines_pureza VALUES (20, 4, 12, 8, '03'), (21, 4, 12, 8, '03')");
$db->exec("INSERT INTO libro_ingreso_boletines VALUES (7, 'boletin_pureza', 20)");
$db->exec(file_get_contents(__DIR__ . '/../database/migrations/2026-12-07_boletin_pureza_muestra.sql'));
$muestras = $db->query('SELECT muestra_nro FROM boletines_pureza ORDER BY id_boletin_pureza')->fetchAll(PDO::FETCH_COLUMN);
verificar_muestra($muestras === ['20260003', null], 'La migración solo debe recuperar muestras de vínculos existentes.');

$ingreso = ['id_cliente' => 12, 'id_especie' => 8, 'nro_muestra' => '20260003', 'nro_inase' => 3];
verificar_muestra(libro_ingreso_buscar_boletin_legacy('boletin_pureza', $ingreso) === 20, 'Pureza debe buscar por muestra, no por análisis.');
libro_ingreso_vincular_boletin(7, 'boletin_pureza', 20);
try {
    libro_ingreso_vincular_boletin(8, 'boletin_pureza', 20);
    throw new RuntimeException('No debe vincular la misma muestra a otro ingreso.');
} catch (InvalidArgumentException $exception) {
    verificar_muestra(str_contains($exception->getMessage(), 'muestra'), 'Debe informar que la muestra no coincide.');
}

$tipos = [
    'boletin_peso_1000_semillas' => ['boletines_peso_1000_semillas', 'id_boletin_peso', null],
    'boletin_tetrazolio' => ['boletines_tetrazolio', 'id_boletin_tetrazolio', null],
    'boletin_tetrazolio_soja' => ['boletines_tetrazolio_soja', 'id_boletin_tetrazolio_soja', null],
    'boletin_malezas' => ['boletines_malezas', 'id_boletin_malezas', null],
    'boletin_germinacion' => ['boletines_germinacion', 'id_boletin_germinacion', 'germinacion'],
    'boletin_germinacion_curado' => ['boletines_germinacion', 'id_boletin_germinacion', 'germinacion'],
    'boletin_cold_test' => ['boletines_germinacion', 'id_boletin_germinacion', 'cold_test'],
    'boletin_envejecimiento_acelerado' => ['boletines_germinacion', 'id_boletin_germinacion', 'envejecimiento_acelerado'],
];
foreach (array_unique(array_column($tipos, 0)) as $tabla) {
    $clave = array_values(array_filter($tipos, fn(array $tipo): bool => $tipo[0] === $tabla))[0][1];
    $db->exec("CREATE TEMPORARY TABLE $tabla ($clave INT PRIMARY KEY, id_empresa INT, id_cliente INT, id_especie INT, muestra_nro VARCHAR(100), tipo_boletin VARCHAR(60), pretratamiento_aplica VARCHAR(3))");
}
$id = 30;
foreach ($tipos as $pagina => [$tabla, $clave, $tipo]) {
    $id++;
    $insert = $db->prepare("INSERT INTO $tabla ($clave, id_empresa, id_cliente, id_especie, muestra_nro, tipo_boletin, pretratamiento_aplica) VALUES (?, 4, 12, 8, '20260003', ?, ?)");
    $insert->execute([$id, $tipo, $pagina === 'boletin_germinacion_curado' ? 'si' : 'no']);
    libro_ingreso_vincular_boletin(7, $pagina, $id);
    libro_ingreso_validar_boletin_vinculado($pagina, $id);
    if ($pagina === 'boletin_germinacion_curado') {
        libro_ingreso_validar_boletin_vinculado('boletin_germinacion', $id);
        $idCurado = $id;
    }
    try {
        libro_ingreso_vincular_boletin(8, $pagina, $id);
        throw new RuntimeException("$pagina: se aceptó una muestra de otro ingreso.");
    } catch (InvalidArgumentException $exception) {
        verificar_muestra(str_contains($exception->getMessage(), 'muestra'), "$pagina: debe rechazar la muestra incorrecta.");
    }
    $db->beginTransaction();
    $update = $db->prepare("UPDATE $tabla SET muestra_nro = '20260004' WHERE $clave = ?");
    $update->execute([$id]);
    try {
        libro_ingreso_validar_boletin_vinculado($pagina, $id);
        throw new RuntimeException("$pagina: se aceptó cambiar la muestra vinculada.");
    } catch (InvalidArgumentException $exception) {
        verificar_muestra(str_contains($exception->getMessage(), 'muestra'), "$pagina: debe rechazar el cambio de muestra.");
        $db->rollBack();
    }
}

$db->beginTransaction();
$db->exec("UPDATE boletines_germinacion SET pretratamiento_aplica = 'no' WHERE id_boletin_germinacion = $idCurado");
try {
    libro_ingreso_validar_boletin_vinculado('boletin_germinacion', $idCurado);
    throw new RuntimeException('No debe permitir cambiar el tratamiento de un boletín vinculado.');
} catch (InvalidArgumentException $exception) {
    verificar_muestra(str_contains($exception->getMessage(), 'tratamiento'), 'Debe informar que el tratamiento no coincide.');
    $db->rollBack();
}
$db->exec("INSERT INTO boletines_germinacion VALUES (999, 4, 12, 8, '20260004', 'germinacion', 'si')");
$db->exec("INSERT INTO libro_ingreso_boletines VALUES (8, 'boletin_germinacion', 999)");
$db->exec(file_get_contents(__DIR__ . '/../database/migrations/2026-12-07_libro_ingreso_germinacion_tratamientos.sql'));
verificar_muestra($db->query("SELECT tipo_boletin FROM libro_ingreso_boletines WHERE id_boletin = 999")->fetchColumn() === 'boletin_germinacion_curado', 'La migración debe preservar el vínculo de germinación con tratamiento.');

$db->exec('CREATE TEMPORARY TABLE boletin_pureza_componentes (id_boletin_pureza INT)');
$db->exec('CREATE TEMPORARY TABLE boletin_pureza_determinaciones (id_boletin_pureza INT)');
$db->beginTransaction();
try {
    boletin_edicion_actualizar('pureza', 20, [':id_empresa' => 4, ':muestra_nro' => '20260004']);
    throw new RuntimeException('No debe permitir cambiar la muestra de un boletín vinculado.');
} catch (InvalidArgumentException $exception) {
    verificar_muestra(str_contains($exception->getMessage(), 'muestra'), 'Debe informar que la muestra no coincide.');
    $db->rollBack();
}
verificar_muestra($db->query('SELECT muestra_nro FROM boletines_pureza WHERE id_boletin_pureza = 20')->fetchColumn() === '20260003', 'La edición rechazada debe revertirse.');

echo "OK: vínculo por número de muestra en todos los boletines y protección de edición.\n";
