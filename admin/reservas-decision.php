<?php
// admin/reservas-decision.php
declare(strict_types=1);
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/auth.php';
require_admin(); 
exigir_mismo_origen(); // Seguridad: solo desde el propio sitio

$db = Database::getInstance();
$conn = $db->getConnection();

// --- NUEVO: SOPORTAR MÚLTIPLES IDs (Agrupados) ---
$ids_raw = $_GET['ids'] ?? ($_GET['id'] ?? '');
$ids_array = array_filter(array_map('intval', explode(',', (string)$ids_raw)));
$accion = $_GET['accion'] ?? '';
$id_sesion = (int)($_SESSION['user_id'] ?? 0); 

if (!empty($ids_array) && in_array($accion, ['confirmar', 'rechazar'])) {
    
    // Iniciar bucle para procesar todos los alumnos del grupo
    foreach ($ids_array as $id) {
        $query = "SELECT r.usuario_id, h.profesor_id, h.instrumento, h.tipo_turno, r.fecha, h.hora, h.id as horario_id, r.suscripcion_id,
                         u.nombre as alu_nom, u.apellido as alu_ape, p.nombre as prof_nom
                  FROM reservas r
                  JOIN horarios h ON r.horario_id = h.id
                  JOIN usuarios u ON r.usuario_id = u.id
                  LEFT JOIN profesores p ON h.profesor_id = p.id
                  WHERE r.id = ?";
        
        $st = $conn->prepare($query);
        $st->bind_param('i', $id);
        $st->execute();
        $reserva = $st->get_result()->fetch_assoc();

        if ($reserva) {
            $id_alumno = (int)$reserva['usuario_id'];
            $id_profesor = (int)$reserva['profesor_id'];
            $fecha_f = date('d/m', strtotime($reserva['fecha']));
            $hora_f = substr($reserva['hora'], 0, 5);
            $instr = $reserva['instrumento'];
            $alu_nombre = trim($reserva['alu_nom'] . ' ' . $reserva['alu_ape']);
            $prof_nombre = $reserva['prof_nom'] ?? 'Profesor';

            if ($accion === 'confirmar') {
                $conn->query("UPDATE reservas SET estado = 'confirmada' WHERE id = $id");
                
                $msg_alu = "¡Tu clase de $instr del $fecha_f a las $hora_f hs ha sido confirmada!";
                enviarNotificacion($conn, $id_alumno, $msg_alu, 'success', 'mis-reservas.php');
                
                if ($id_profesor > 0 && $id_sesion !== $id_profesor) {
                    $msg_pro = "La administración ha confirmado tu clase de $instr con $alu_nombre para el $fecha_f a las $hora_f hs.";
                    enviarNotificacion($conn, $id_profesor, $msg_pro, 'success', 'mis-reservas.php');
                }

            } else if ($accion === 'rechazar') {
                $horario_id = (int)$reserva['horario_id'];
                
                $conn->query("DELETE FROM reservas WHERE id = $id");
                $conn->query("UPDATE horarios SET reservas_actuales = GREATEST(0, reservas_actuales - 1) WHERE id = $horario_id");
                
                // --- CORRECCIÓN: Borrar suscripción si es Fijo o Taller ---
                if (in_array($reserva['tipo_turno'], ['fijo', 'taller']) && !empty($reserva['suscripcion_id'])) {
                    $sus_id = (int)$reserva['suscripcion_id'];
                    $conn->query("DELETE FROM suscripciones WHERE id = $sus_id");
                    $conn->query("UPDATE usuarios SET tiene_suscripcion = GREATEST(0, tiene_suscripcion - 1) WHERE id = $id_alumno");
                }
                
                $msg_alu = "Lo sentimos, tu solicitud de reserva de $instr del $fecha_f a las $hora_f hs ha sido rechazada.";
                enviarNotificacion($conn, $id_alumno, $msg_alu, 'danger', 'mis-reservas.php');
                
                if ($id_profesor > 0 && $id_sesion !== $id_profesor) {
                    $msg_pro = "La administración ha rechazado la solicitud de $alu_nombre para tu clase de $instr del $fecha_f a las $hora_f hs.";
                    enviarNotificacion($conn, $id_profesor, $msg_pro, 'warning', 'mis-reservas.php');
                }
            }
        }
    }
}

header("Location: reservas.php");
exit;