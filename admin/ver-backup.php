<?php
// admin/ver-backup.php - Muestra un backup de admin/backups solo a administradores.
// La carpeta backups/ está bloqueada para la web; los reportes se ven desde acá.
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_admin();

$archivo = (string)($_GET['archivo'] ?? '');
if (!preg_match('/^emergencia_\d{4}-\d{2}-\d{2}\.html$/', $archivo)) {
    http_response_code(400);
    exit('Archivo inválido.');
}

$ruta = __DIR__ . '/backups/' . $archivo;
if (!is_file($ruta)) {
    http_response_code(404);
    exit('El backup no existe.');
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
readfile($ruta);
