<?php
// admin/reservas-eliminar.php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_admin();
exigir_mismo_origen(); // Seguridad: solo desde el propio sitio

$db = Database::getInstance();
$conn = $db->getConnection();

// --- SOPORTE PARA IDs INDIVIDUALES O GRUPALES ---
$id_principal = (int)($_GET['id'] ?? 0);
$ids_raw = $_GET['ids'] ?? '';
$ids_array = !empty($ids_raw) ? array_filter(array_map('intval', explode(',', (string)$ids_raw))) : ($id_principal > 0 ? [$id_principal] : []);
$horario_id_url = (int)($_GET['horario_id'] ?? 0);
$from = $_GET['from'] ?? 'reservas.php'; 

if (!empty($ids_array)) {
    $conn->begin_transaction();
    try {
        $horario_id_final = $horario_id_url;
        $hoy = date('Y-m-d');

        foreach ($ids_array as $res_id) {
            $query = "SELECT r.*, u.nombre, u.apellido, h.id as hid, h.hora, h.instrumento, h.tipo_turno, p.nombre as prof_n, p.id as pid 
          FROM reservas r 
          JOIN horarios h ON r.horario_id = h.id 
          JOIN usuarios u ON r.usuario_id = u.id
          LEFT JOIN profesores p ON h.profesor_id = p.id
          WHERE r.id = ?";
            $st = $conn->prepare($query);
            $st->bind_param('i', $res_id);
            $st->execute();
            $r = $st->get_result()->fetch_assoc();

            if ($r) {
                $horario_id_final = (int)$r['hid'];
                $nombre_alu = trim(($r['nombre'] ?? '') . ' ' . ($r['apellido'] ?? ''));
                $instrumento_a_guardar = ($r['tipo_turno'] === 'taller') ? $r['instrumento'] : ($r['instrumento_reserva'] ?? $r['instrumento']);
                $u_id = (int)$r['usuario_id'];

                $estado_cancelada = 'cancelada';
$stH = $conn->prepare("INSERT INTO historial_reservas (reserva_id, usuario_id, profesor_id, nombre_alumno, nombre_profesor, instrumento, fecha_clase, hora, tipo_turno, estado) VALUES (?,?,?,?,?,?,?,?,?,?)");
$stH->bind_param('iiisssssss', $res_id, $u_id, $r['pid'], $nombre_alu, $r['prof_n'], $instrumento_a_guardar, $r['fecha'], $r['hora'], $r['tipo_turno'], $estado_cancelada);
$stH->execute();

                // 2. Borrar reserva[cite: 5]
                $conn->query("DELETE FROM reservas WHERE id = $res_id");

                // 3. Suscripción: horario_id = NULL (tu corrección importante)[cite: 5]
                $stS = $conn->prepare("UPDATE suscripciones SET horario_id = NULL, activo = 0, fecha_fin = ? WHERE usuario_id = ? AND horario_id = ? AND activo = 1");
                $stS->bind_param('sii', $hoy, $u_id, $horario_id_final);
                $stS->execute();

                if ($stS->affected_rows > 0) {
                    $conn->query("UPDATE usuarios SET tiene_suscripcion = GREATEST(0, tiene_suscripcion - 1) WHERE id = $u_id");
                }

                // Notificación[cite: 5]
                $fecha_f = date('d/m', strtotime($r['fecha']));
                $msg_alu = "La administración ha cancelado tu reserva de $instrumento_a_guardar del $fecha_f.";
                enviarNotificacion($conn, $u_id, $msg_alu, 'danger', 'mis-reservas.php');
            }
        }

        // 4. Liberar cupos (se restan tantos como alumnos haya en el grupo)[cite: 5]
        if ($horario_id_final > 0) {
            $cant = count($ids_array);
            $conn->query("UPDATE horarios SET reservas_actuales = GREATEST(0, reservas_actuales - $cant) WHERE id = $horario_id_final");
        }

        $conn->commit();
    } catch (Exception $e) { $conn->rollback(); }
}

header('Location: ' . $from);
exit;