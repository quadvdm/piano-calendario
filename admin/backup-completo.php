<?php
// admin/backup-completo.php
// Descarga a la PC un .zip con TODO lo necesario para reconstruir el sitio en otro hosting:
//   - base-de-datos.sql : exportación completa de la base (estructura + datos)
//   - sitio/            : todos los archivos de la carpeta public (código, imágenes, fotos, config)
//   - LEEME-restaurar.txt
// Solo para administradores, y solo desde el propio panel.
declare(strict_types=1);
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/auth.php';
require_admin();
exigir_mismo_origen();

@set_time_limit(600);
@ini_set('memory_limit', '256M');
session_write_close(); // no bloquear otras pestañas mientras se arma el backup

$db    = Database::getInstance();
$conn  = $db->getConnection();
$raiz  = dirname(__DIR__);            // carpeta public
$fecha = date('Y-m-d_H-i');
$tmp   = sys_get_temp_dir();

/** Convierte un valor de la base a texto SQL. */
function sql_valor(mysqli $c, $valor, bool $binario): string
{
    if ($valor === null) return 'NULL';
    if ($binario) return $valor === '' ? "''" : '0x' . bin2hex((string)$valor);
    return "'" . $c->real_escape_string((string)$valor) . "'";
}

/** Escribe en $f la exportación completa de la base de datos. */
function exportar_base(mysqli $c, $f): void
{
    $bd = $c->query('SELECT DATABASE()')->fetch_row()[0];
    fwrite($f, "-- Backup completo de la base `{$bd}`\n-- Generado: " . date('d/m/Y H:i') . "\n\n");
    fwrite($f, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n");
    $c->query("SET time_zone='+00:00'");

    $tablas = [];
    $vistas = [];
    $res = $c->query('SHOW FULL TABLES');
    while ($r = $res->fetch_row()) {
        if (strtoupper($r[1]) === 'VIEW') $vistas[] = $r[0]; else $tablas[] = $r[0];
    }

    foreach ($tablas as $t) {
        $tq = '`' . str_replace('`', '``', $t) . '`';
        $create = $c->query("SHOW CREATE TABLE {$tq}")->fetch_row()[1];
        fwrite($f, "-- Tabla {$t}\nDROP TABLE IF EXISTS {$tq};\n{$create};\n\n");

        $res = $c->query("SELECT * FROM {$tq}", MYSQLI_USE_RESULT);
        $campos = $res->fetch_fields();
        $columnas = implode(', ', array_map(fn($x) => '`' . str_replace('`', '``', $x->name) . '`', $campos));
        $binarios = array_map(fn($x) => $x->charsetnr === 63 && in_array($x->type, [
            MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB,
            MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_GEOMETRY, MYSQLI_TYPE_BIT,
        ], true), $campos);

        $lote = [];
        while ($fila = $res->fetch_row()) {
            $vals = [];
            foreach ($fila as $i => $v) $vals[] = sql_valor($c, $v, $binarios[$i]);
            $lote[] = '(' . implode(', ', $vals) . ')';
            if (count($lote) >= 200) {
                fwrite($f, "INSERT INTO {$tq} ({$columnas}) VALUES\n" . implode(",\n", $lote) . ";\n");
                $lote = [];
            }
        }
        if ($lote) fwrite($f, "INSERT INTO {$tq} ({$columnas}) VALUES\n" . implode(",\n", $lote) . ";\n");
        $res->free();
        fwrite($f, "\n");
    }

    foreach ($vistas as $v) {
        $vq = '`' . str_replace('`', '``', $v) . '`';
        $create = $c->query("SHOW CREATE VIEW {$vq}")->fetch_row()[1];
        $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create);
        fwrite($f, "-- Vista {$v}\nDROP VIEW IF EXISTS {$vq};\n{$create};\n\n");
    }

    $res = $c->query('SHOW TRIGGERS');
    $triggers = [];
    while ($r = $res->fetch_assoc()) $triggers[] = $r['Trigger'];
    foreach ($triggers as $tr) {
        $trq = '`' . str_replace('`', '``', $tr) . '`';
        $create = $c->query("SHOW CREATE TRIGGER {$trq}")->fetch_row()[2];
        $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create);
        fwrite($f, "-- Trigger {$tr}\nDROP TRIGGER IF EXISTS {$trq};\nDELIMITER ;;\n{$create};;\nDELIMITER ;\n\n");
    }

    fwrite($f, "SET FOREIGN_KEY_CHECKS=1;\n-- Fin del backup\n");
}

$leeme = "BACKUP COMPLETO - animamusica.ar\r\n"
    . "Generado: " . date('d/m/Y H:i') . "\r\n\r\n"
    . "Contenido:\r\n"
    . "  base-de-datos.sql  -> toda la base de datos (estructura y datos)\r\n"
    . "  sitio/             -> todos los archivos de la carpeta public del hosting\r\n\r\n"
    . "Como restaurar en otro hosting:\r\n"
    . "  1. Crear una base de datos MySQL vacia en el nuevo hosting.\r\n"
    . "  2. Importar base-de-datos.sql (phpMyAdmin > Importar).\r\n"
    . "  3. Subir el contenido de sitio/ a la carpeta publica del nuevo hosting.\r\n"
    . "  4. Editar sitio/config/credenciales.php con los datos de la nueva base.\r\n"
    . "  5. En Google Cloud, agregar el nuevo dominio a los origenes autorizados del login.\r\n\r\n"
    . "IMPORTANTE: este archivo contiene contrasenas y datos personales de alumnos.\r\n"
    . "Guardalo en un lugar seguro y no lo compartas.\r\n";

// 1) Exportar la base a un archivo temporal
$sqlPath = tempnam($tmp, 'anima_sql_');
$f = fopen($sqlPath, 'wb');
try {
    exportar_base($conn, $f);
} catch (Throwable $e) {
    fclose($f);
    @unlink($sqlPath);
    error_log('Backup completo: ' . $e->getMessage());
    http_response_code(500);
    exit('No se pudo exportar la base de datos. Intentá de nuevo en unos minutos.');
}
fclose($f);

// 2) Sin ZipArchive en el servidor: se descarga solo la base
if (!class_exists('ZipArchive')) {
    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="base-animamusica-' . $fecha . '.sql"');
    header('Content-Length: ' . filesize($sqlPath));
    header('Cache-Control: no-store');
    readfile($sqlPath);
    @unlink($sqlPath);
    exit;
}

// 3) Armar el .zip con la base y todos los archivos del sitio
$zipPath = tempnam($tmp, 'anima_zip_');
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
    @unlink($sqlPath);
    http_response_code(500);
    exit('No se pudo crear el archivo zip.');
}
$zip->addFile($sqlPath, 'base-de-datos.sql');
$zip->addFromString('LEEME-restaurar.txt', $leeme);

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($it as $item) {
    $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($raiz) + 1));
    if ($item->isDir()) {
        $zip->addEmptyDir('sitio/' . $rel);
    } elseif ($item->isFile() && $item->isReadable()) {
        $zip->addFile($item->getPathname(), 'sitio/' . $rel);
    }
}
$zip->close();
@unlink($sqlPath);

// 4) Enviar la descarga y borrar el temporal
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="backup-completo-animamusica-' . $fecha . '.zip"');
header('Content-Length: ' . filesize($zipPath));
header('Cache-Control: no-store');
readfile($zipPath);
@unlink($zipPath);
exit;
