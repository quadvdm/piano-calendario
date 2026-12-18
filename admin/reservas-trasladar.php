<?php
// admin/reservas-trasladar.php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_admin();
exigir_mismo_origen(); // Seguridad: solo desde el propio sitio

$db = Database::getInstance();
$conn = $db->getConnection();

$id_solo = (int)($_GET['id'] ?? 0);
$ids_raw = $_GET['ids'] ?? '';
$ids_array = !empty($ids_raw) ? array_filter(array_map('intval', explode(',', (string)$ids_raw))) : ($id_solo > 0 ? [$id_solo] : []);
$from = $_GET['from'] ?? 'reservas.php'; 
$error_msg = ''; // Variable para capturar el mensaje de error

if (!empty($ids_array)) {
    $conn->begin_transaction();
    try {
        $horario_id = 0;
        $fecha_final_para_horario = '';

        foreach ($ids_array as $res_id) {
            $query = "SELECT r.*, u.nombre, u.apellido, h.hora, h.instrumento, h.tipo_turno, h.fecha_fin, h.modalidad, h.profesor_id, p.nombre as prof_n 
          FROM reservas r 
          JOIN horarios h ON r.horario_id = h.id 
          JOIN usuarios u ON u.id = r.usuario_id
          LEFT JOIN profesores p ON h.profesor_id = p.id
          WHERE r.id = ?";
            
            $st = $conn->prepare($query);
            $st->bind_param('i', $res_id);
            $st->execute();
            $r = $st->get_result()->fetch_assoc();

            if ($r) {
                $horario_id = (int)$r['horario_id'];
                $fecha_actual = $r['fecha'];
                $fecha_limite = $r['fecha_fin'];
                $nueva_fecha = date('Y-m-d', strtotime($fecha_actual . " + 7 days"));

                // Validación de Fecha Fin
                if ($r['tipo_turno'] === 'taller' && !empty($fecha_limite)) {
                    if ($fecha_actual >= $fecha_limite) {
                        $error_msg = "No se puede trasladar más: se ha alcanzado la fecha fin del taller.";
                        continue; 
                    }
                    if ($nueva_fecha > $fecha_limite) {
                        $nueva_fecha = $fecha_limite; 
                    }
                }

                $fecha_final_para_horario = $nueva_fecha;
                $nombre_alu = trim(($r['nombre'] ?? '') . ' ' . ($r['apellido'] ?? ''));
                $instrumento_a_guardar = ($r['tipo_turno'] === 'taller') ? $r['instrumento'] : ($r['instrumento_reserva'] ?? $r['instrumento']);

                // Registro en historial[cite: 5]
                $stH = $conn->prepare("INSERT INTO historial_reservas (reserva_id, usuario_id, profesor_id, nombre_alumno, nombre_profesor, instrumento, fecha_clase, hora, tipo_turno, estado, modalidad) VALUES (?,?,?,?,?,?,?,?,?, 'trasladada', ?)");
$stH->bind_param('iiisssssss', $res_id, $r['usuario_id'], $r['profesor_id'], $nombre_alu, $r['prof_n'], $instrumento_a_guardar, $fecha_actual, $r['hora'], $r['tipo_turno'], $r['modalidad']);
$stH->execute();

                $stR = $conn->prepare("UPDATE reservas SET fecha = ? WHERE id = ?");
                $stR->bind_param('si', $nueva_fecha, $res_id);
                $stR->execute();

                enviarNotificacion($conn, (int)$r['usuario_id'], "Tu clase de $instrumento_a_guardar se trasladó al " . date('d/m', strtotime($nueva_fecha)), 'warning', 'mis-reservas.php');
            }
        }

        if ($horario_id > 0 && !empty($fecha_final_para_horario)) {
            $stHor = $conn->prepare("UPDATE horarios SET fecha_especifica = ? WHERE id = ?");
            $stHor->bind_param('si', $fecha_final_para_horario, $horario_id);
            $stHor->execute();
        }

        $conn->commit();
    } catch (Exception $e) { $conn->rollback(); }
}

// Redirección con el mensaje de error si existe
$url_retorno = $from . ($error_msg ? (strpos($from, '?') !== false ? '&' : '?') . 'error=' . urlencode($error_msg) : '');
header('Location: ' . $url_retorno);
exit;