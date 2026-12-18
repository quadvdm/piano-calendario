<?php
// admin/reservas-crear.php — CREAR RESERVA (Admin)
declare(strict_types=1);
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/auth.php';
require_admin();

$db = Database::getInstance();
$conn = $db->getConnection();

$msg = ''; $err = '';

// --- 1. Obtener Configuración Dinámica ---
$resConfig = $db->fetchAll("SELECT clave, valor FROM configuraciones WHERE clave IN ('max_reservas_semana', 'horario_apertura', 'horario_cierre', 'dias_anticipacion_reserva')");
$config = [];
foreach ($resConfig as $c) { $config[$c['clave']] = $c['valor']; }

$max_semanal = (int)($config['max_reservas_semana'] ?? 2);
$h_apertura  = $config['horario_apertura'] ?? '08:00';
$h_cierre    = $config['horario_cierre']   ?? '20:00';
$dias_ant    = (int)($config['dias_anticipacion_reserva'] ?? 0);
$fecha_min   = date('Y-m-d', strtotime("+$dias_ant days"));

// 2. Obtener Alumnos activos
$usuarios = [];
$res_u = $conn->query("SELECT id, nombre, apellido, email, rol FROM usuarios WHERE activo=1 ORDER BY apellido, nombre");
while($row = $res_u->fetch_assoc()) $usuarios[] = $row;

// 3. Obtener Profesores
$profesores_data = [];
$res_p = $conn->query("SELECT id, nombre, especialidad FROM profesores WHERE activo=1 ORDER BY nombre");
while($row = $res_p->fetch_assoc()) {
    $especialidades = array_map('trim', explode(',', (string)$row['especialidad']));
    $profesores_data[] = ['id' => (int)$row['id'], 'nombre' => $row['nombre'], 'instrumentos' => $especialidades];
}

// 4. Obtener Horarios disponibles existentes
$horarios_existentes = [];
$sql_h = "SELECT h.*, p.nombre AS profesor FROM horarios h JOIN profesores p ON p.id = h.profesor_id
          WHERE h.activo = 1 AND h.reservas_actuales < h.capacidad 
          ORDER BY h.fecha_especifica, h.hora";
$res_h = $conn->query($sql_h);
while($row = $res_h->fetch_assoc()) $horarios_existentes[] = $row;

// 5. PROCESAR EL GUARDADO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['btn_crear'])) {
    
    // Capturamos los usuarios (puede ser 1 string o un array)
    $usuarios_ids = $_POST['usuarios_ids'] ?? [];
    if (!is_array($usuarios_ids)) {
        $usuarios_ids = !empty($usuarios_ids) ? [$usuarios_ids] : [];
    }

    $modo_horario = $_POST['modo_horario'] ?? 'existente';
    $nuevo_estado = (string)($_POST['estado'] ?? 'confirmada');
    $observaciones = trim((string)($_POST['descripcion'] ?? ''));
    
    $conn->begin_transaction();
    try {
        if (empty($usuarios_ids)) {
            throw new Exception('Debes seleccionar al menos un alumno para la reserva.');
        }

        $horario_id = 0;
        $fecha_clase = '';
        $hora_inicio = '';
        $duracion = 60; 
        $tipo_turno = '';
        $prof_id = 0;
        $modalidad = '';
        $instr = '';
        $dia_nombre = '';
        $fecha_fin_param = '';
        $instrumento_reserva = '';

        // --- 1. RECOLECCIÓN DE DATOS (Existente vs Nuevo) ---
        if ($modo_horario === 'existente') {
            $horario_id = (int)($_POST['horario_id'] ?? 0);
            $stmt_h = $conn->prepare("SELECT * FROM horarios WHERE id = ? AND activo = 1 FOR UPDATE");
            $stmt_h->bind_param('i', $horario_id);
            $stmt_h->execute();
            $h_data = $stmt_h->get_result()->fetch_assoc();

            if (!$h_data) throw new Exception('El horario seleccionado no existe o no está activo.');
            
            $fecha_clase = $h_data['fecha_especifica'];
            $hora_inicio = $h_data['hora'];
            $duracion = (int)$h_data['duracion_minutos'];
            $tipo_turno = $h_data['tipo_turno'];
            $modalidad = ucfirst(strtolower(trim((string)$h_data['modalidad']))); 
            $prof_id = (int)$h_data['profesor_id'];
            $instr = $h_data['instrumento'];
            $dia_nombre = $h_data['dia_semana'];
            $hora_fin = date('H:i:s', strtotime($hora_inicio) + ($duracion * 60));
            $fecha_fin_param = ($tipo_turno === 'taller') ? ($h_data['fecha_fin'] ?? $fecha_clase) : $fecha_clase;
            $instrumento_reserva = trim((string)($_POST['e_instrumento_reserva'] ?? $instr));
            if (empty($instrumento_reserva)) {
                throw new Exception('Debes seleccionar el instrumento que cursará el alumno.');
            }
            
            // Validar capacidad según cantidad de seleccionados
            $cupos_disponibles = (int)$h_data['capacidad'] - (int)$h_data['reservas_actuales'];
            $cantidad_inscribir = count($usuarios_ids);
            if ($cantidad_inscribir > $cupos_disponibles) {
                throw new Exception("El horario seleccionado solo tiene {$cupos_disponibles} cupos, pero intentas inscribir a {$cantidad_inscribir} alumnos.");
            }
            
        } else {
            // MODO NUEVO
            $fecha_clase = $_POST['n_fecha'] ?? '';
            $fecha_fin_post = $_POST['n_fecha_fin'] ?? '';
            $hora_inicio = trim((string)($_POST['n_hora'] ?? ''));
            $prof_id     = (int)($_POST['n_profesor_id'] ?? 0);
            $instr       = trim((string)($_POST['n_instrumento'] ?? ''));
            $instrumento_reserva = $instr;
            $tipo_turno  = $_POST['n_tipo_turno'] ?? 'extra';
            $modalidad   = ucfirst(strtolower(trim((string)($_POST['n_modalidad'] ?? 'Presencial')))); 
            $duracion    = (int)($_POST['n_duracion'] ?? 60);
            $cap         = (int)($_POST['n_capacidad'] ?? 1);
            if ($cap < 1) $cap = 1;

            if (empty($fecha_clase) || empty($hora_inicio) || $prof_id === 0 || empty($instr)) {
                throw new Exception('Por favor completa todos los campos del nuevo horario.');
            }
            if ($tipo_turno === 'taller' && empty($fecha_fin_post)) {
                throw new Exception('Los turnos Taller requieren una fecha de fin.');
            }

            $cantidad_inscribir = count($usuarios_ids);
            if ($cantidad_inscribir > $cap) {
                throw new Exception("Configuraste el salón para {$cap} cupos, pero seleccionaste {$cantidad_inscribir} alumnos.");
            }

            $timestamp_inicio = strtotime($fecha_clase . ' ' . $hora_inicio);
            $hora_fin = date('H:i:s', $timestamp_inicio + ($duracion * 60));
            $dias_esp = ['Sunday'=>'Domingo','Monday'=>'Lunes','Tuesday'=>'Martes','Wednesday'=>'Miércoles','Thursday'=>'Jueves','Friday'=>'Viernes','Saturday'=>'Sábado'];
            $dia_nombre = $dias_esp[date('l', $timestamp_inicio)] ?? '';

            $fecha_fin_param = ($tipo_turno === 'taller') ? $fecha_fin_post : $fecha_clase;
            $fecha_fin_insert = ($tipo_turno === 'taller') ? $fecha_fin_post : null;

            // --- CHEQUEO DEL PROFESOR Y SALÓN (18 Parámetros) ---
            $sql_prof_conf = "SELECT h.hora, h.duracion_minutos, h.tipo_turno, h.fecha_especifica, h.fecha_fin, h.modalidad, p.nombre as prof_nombre, h.profesor_id 
                              FROM horarios h JOIN profesores p ON h.profesor_id = p.id
                              WHERE h.activo = 1 AND h.dia_semana = ? 
                              AND (
                                 (? = 'extra' AND (
                                     (h.tipo_turno = 'extra' AND h.fecha_especifica = ?) OR 
                                     (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR
                                     (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?)
                                 ))
                                 OR 
                                 (? = 'fijo' AND (
                                     (h.tipo_turno = 'fijo') OR 
                                     (h.tipo_turno = 'extra' AND h.fecha_especifica >= ?) OR
                                     (h.tipo_turno = 'taller' AND h.fecha_fin >= ?)
                                 ))
                                 OR
                                 (? = 'taller' AND (
                                     (h.tipo_turno = 'extra' AND h.fecha_especifica >= ? AND h.fecha_especifica <= ?) OR
                                     (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR
                                     (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?)
                                 ))
                             )
                             AND (? < ADDTIME(h.hora, SEC_TO_TIME(h.duracion_minutos * 60)) AND ? > h.hora)";
                         
            $st_p = $conn->prepare($sql_prof_conf);
            $st_p->bind_param('sssssssssssssssss', 
    $dia_nombre, 
    $tipo_turno, $fecha_clase, $fecha_clase, $fecha_clase, $fecha_clase, 
    $tipo_turno, $fecha_clase, $fecha_clase,
    $tipo_turno, $fecha_clase, $fecha_fin_param, $fecha_fin_param, $fecha_fin_param, $fecha_clase,
    $hora_inicio, $hora_fin
);
            $st_p->execute();
            $res_p_conf = $st_p->get_result();

            $profesor_ocupado = false;
            $prof_ocupante = '';
            $h_ini_prof = '';
            $h_fin_prof = '';
            $presenciales_simultaneos = 0;

            while ($c = $res_p_conf->fetch_assoc()) {
                $h_ini_c = strtotime($c['hora']);
                $h_fin_c = $h_ini_c + ($c['duracion_minutos'] * 60);
                $nueva_ini = strtotime($hora_inicio);
                $nueva_fin = strtotime($hora_inicio) + ($duracion * 60);

                if ($nueva_ini < $h_fin_c && $nueva_fin > $h_ini_c) {
                    $h_ini_format = date('H:i', $h_ini_c);
                    $h_fin_format = date('H:i', $h_fin_c);
                    
                    if ((int)$c['profesor_id'] === $prof_id) {
                        throw new Exception("BLOQUEO DE PROFESOR: {$c['prof_nombre']} ya tiene clase de {$h_ini_format} a {$h_fin_format} hs.");
                    }
                    if (strtolower($modalidad) === 'presencial' && strtolower((string)$c['modalidad']) === 'presencial') {
                        $presenciales_simultaneos++;
                    }
                }
            }

            if ($profesor_ocupado) {
                throw new Exception("BLOQUEO DE PROFESOR: {$prof_ocupante} ya tiene clase de {$h_ini_prof} a {$h_fin_prof} hs.");
            }
            if ($presenciales_simultaneos >= 10) {
                throw new Exception("BLOQUEO DE SALÓN: Los 10 espacios presenciales ya están ocupados en ese rango horario.");
            }

            // CREAR EL HORARIO MAESTRO
            $ins_h = $conn->prepare("INSERT INTO horarios (dia_semana, hora, duracion_minutos, profesor_id, instrumento, tipo_turno, fecha_especifica, fecha_fin, capacidad, reservas_actuales, modalidad, activo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $ins_h->bind_param('ssiissssiis', $dia_nombre, $hora_inicio, $duracion, $prof_id, $instr, $tipo_turno, $fecha_clase, $fecha_fin_insert, $cap, $cantidad_inscribir, $modalidad);
            $ins_h->execute();
            $horario_id = (int)$conn->insert_id;
        }

        // --- SEGURIDAD: Validar Límite Multi-select ---
        if ($tipo_turno !== 'taller' && count($usuarios_ids) > 1) {
            throw new Exception("ERROR DE SEGURIDAD: Los turnos Fijo y Extra solo permiten inscribir a 1 alumno a la vez.");
        }

        // --- 3. BUCLE DE ALUMNOS (Chequeo individual y guardado) ---
        $alumnos_procesados = 0;

        foreach ($usuarios_ids as $u_id) {
            $u_id = (int)$u_id;
            
            // Obtener el nombre del alumno para los mensajes de error
            $alu_nombre = "ID $u_id";
            foreach ($usuarios as $us) {
                if ($us['id'] == $u_id) {
                    $alu_nombre = trim($us['nombre'].' '.$us['apellido']);
                    break;
                }
            }

            // A. CHEQUEO DEL ALUMNO (19 Parámetros)
            $sql_alumno_conf = "SELECT r.id, h.hora, h.duracion_minutos, h.tipo_turno, h.fecha_especifica, h.fecha_fin, p.nombre as prof_nombre
                                FROM reservas r
                                JOIN horarios h ON r.horario_id = h.id
                                JOIN profesores p ON h.profesor_id = p.id
                                WHERE r.usuario_id = ? 
                                AND r.estado IN ('confirmada', 'pendiente')
                                AND h.activo = 1
                                AND h.dia_semana = ?
                                AND (
                                    (? = 'extra' AND (
                                        (h.tipo_turno = 'extra' AND h.fecha_especifica = ?) OR 
                                        (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR
                                        (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?)
                                    ))
                                    OR 
                                    (? = 'fijo' AND (
                                        (h.tipo_turno = 'fijo') OR 
                                        (h.tipo_turno = 'extra' AND h.fecha_especifica >= ?) OR
                                        (h.tipo_turno = 'taller' AND h.fecha_fin >= ?)
                                    ))
                                    OR
                                    (? = 'taller' AND (
                                        (h.tipo_turno = 'extra' AND h.fecha_especifica >= ? AND h.fecha_especifica <= ?) OR
                                        (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR
                                        (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?)
                                    ))
                                )
                                AND (? < ADDTIME(h.hora, SEC_TO_TIME(h.duracion_minutos * 60)) AND ? > h.hora)";

            $st_alu = $conn->prepare($sql_alumno_conf);
            $st_alu->bind_param('isssssssssssssssss', 
    $u_id, $dia_nombre, 
    $tipo_turno, $fecha_clase, $fecha_clase, $fecha_clase, $fecha_clase, 
    $tipo_turno, $fecha_clase, $fecha_clase,
    $tipo_turno, $fecha_clase, $fecha_fin_param, $fecha_fin_param, $fecha_fin_param, $fecha_clase,
    $hora_inicio, $hora_fin
);
            $st_alu->execute();
            $res_alu = $st_alu->get_result();

            while ($c_alu = $res_alu->fetch_assoc()) {
                $h_ini_c = strtotime($c_alu['hora']);
                $h_fin_c = $h_ini_c + ($c_alu['duracion_minutos'] * 60);
                $nueva_ini = strtotime($hora_inicio);
                $nueva_fin = strtotime($hora_inicio) + ($duracion * 60);

                if ($nueva_ini < $h_fin_c && $nueva_fin > $h_ini_c) {
                    $h_ini_format = date('H:i', $h_ini_c);
                    $h_fin_format = date('H:i', $h_fin_c);
                    throw new Exception("El alumno {$alu_nombre} choca: ya tiene clase agendada de {$h_ini_format} a {$h_fin_format} hs.");
                }
            }

            // B. LÍMITE SEMANAL
            if ($max_semanal > 0) {
                $sql_limite = "SELECT COUNT(*) as total FROM reservas r JOIN horarios h ON r.horario_id = h.id 
                               WHERE r.usuario_id = ? AND r.estado IN ('confirmada', 'pendiente') AND YEARWEEK(h.fecha_especifica, 1) = YEARWEEK(?, 1)";
                $st_lim = $conn->prepare($sql_limite);
                $st_lim->bind_param('is', $u_id, $fecha_clase);
                $st_lim->execute();
                $total_reservas = (int)$st_lim->get_result()->fetch_assoc()['total'];
                if ($total_reservas >= $max_semanal) {
                    throw new Exception("LÍMITE: El alumno {$alu_nombre} ya alcanzó las {$max_semanal} reservas en esa semana.");
                }
            }

            // C. GESTIÓN DE SUSCRIPCIÓN (Fijo o Taller)
            $suscripcion_id = null; 
            if (in_array($tipo_turno, ['fijo', 'taller'])) {
                $st_check_s = $conn->prepare("SELECT id FROM suscripciones WHERE usuario_id = ? AND horario_id = ? AND activo = 1");
                $st_check_s->bind_param('ii', $u_id, $horario_id);
                $st_check_s->execute();
                $res_s = $st_check_s->get_result();

                if ($res_s->num_rows > 0) {
                    $suscripcion_id = (int)$res_s->fetch_assoc()['id'];
                } else {
                    $st_ins_s = $conn->prepare("INSERT INTO suscripciones (usuario_id, horario_id, fecha_inicio, activo) VALUES (?, ?, ?, 1)");
                    $st_ins_s->bind_param('iis', $u_id, $horario_id, $fecha_clase);
                    $st_ins_s->execute();
                    $suscripcion_id = (int)$conn->insert_id;
                    $conn->query("UPDATE usuarios SET tiene_suscripcion = tiene_suscripcion + 1 WHERE id = $u_id");
                }
            }

            // D. CREAR RESERVA
            $ins_r = $conn->prepare("INSERT INTO reservas (usuario_id, horario_id, suscripcion_id, fecha, estado, observaciones, instrumento_reserva) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ins_r->bind_param('iiissss', $u_id, $horario_id, $suscripcion_id, $fecha_clase, $nuevo_estado, $observaciones, $instrumento_reserva);
            $ins_r->execute();

            // E. NOTIFICACIONES
$id_sesion = (int)($_SESSION['user_id'] ?? 0);
$fecha_f = date('d/m', strtotime($fecha_clase));
$hora_f = substr($hora_inicio, 0, 5);
$estado_txt = ($nuevo_estado === 'pendiente') ? ' (Pendiente a confirmar)' : '';

$res_pro = $conn->query("SELECT nombre FROM profesores WHERE id=$prof_id");
$nombre_pro_completo = $res_pro->fetch_assoc()['nombre'] ?? 'Profesor';

if ($id_sesion !== $u_id) {
    // Cambiar $instr por $instrumento_reserva aquí:
    enviarNotificacion($conn, $u_id, "Se te ha agendado una reserva de $instrumento_reserva con $nombre_pro_completo el $fecha_f a las $hora_f hs ($tipo_turno)$estado_txt.", 'success', 'mis-reservas.php');
    if (!empty($observaciones)) {
        enviarNotificacion($conn, $u_id, "Nota para tu clase de $instrumento_reserva ($fecha_f): \"$observaciones\"", 'info', 'mis-reservas.php');
    }
}

if ($id_sesion !== $prof_id) {
    // Y cambiar $instr por $instrumento_reserva aquí también:
    enviarNotificacion($conn, $prof_id, "Se inscribió a $alu_nombre en tu clase de $instrumento_reserva del $fecha_f a las $hora_f hs ($tipo_turno)$estado_txt.", 'info', 'mis-reservas.php');
}

            $alumnos_procesados++;
        } // Fin loop alumnos

        // 4. Actualizar contadores si era horario existente
        if ($modo_horario === 'existente' && $alumnos_procesados > 0) {
            $conn->query("UPDATE horarios SET reservas_actuales = reservas_actuales + $alumnos_procesados WHERE id = $horario_id");
        }

        $conn->commit();
        header("Location: reservas.php?msg=" . urlencode("Se crearon las {$alumnos_procesados} reservas correctamente."));
        exit;

    } catch (Exception $e) {
        try { @$conn->rollback(); } catch (Throwable $t) {}
        $err = $e->getMessage();
    }
}
require_once __DIR__ . '/header.php';
?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

<style>
    :root { --pri:#4f46e5; --accent:#6366f1; --border:rgba(255,255,255,0.08); }
    select, input, textarea, option { background-color: #0f172a !important; color: #fff !important; }
    .info-guide { background: rgba(59, 130, 246, 0.05); border: 1px solid rgba(59, 130, 246, 0.2); padding: 15px; border-radius: 12px; margin: 0 auto 25px auto; max-width: 700px; }
    .info-guide summary { cursor: pointer; outline: none; list-style: none; display: flex; align-items: center; gap: 10px; font-weight: 800; color: #60a5fa; font-size: 13px; }
    .info-guide p { margin: 15px 0 0 0; font-size: 12.5px; color: #cbd5e1; line-height: 1.6; }
    .card { background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius:24px; padding:40px; max-width:700px; margin:auto; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
    .mode-selector { display: flex; background: #0f172a; padding: 6px; border-radius: 14px; margin-bottom: 25px; border: 1px solid var(--border); }
    .mode-btn { flex: 1; padding: 12px; text-align: center; cursor: pointer; border-radius: 10px; font-size: 13px; font-weight: 700; color: #64748b; transition: 0.3s; }
    .mode-btn.active { background: var(--pri); color: #fff; }
    .form-group { margin-bottom:25px }
    label { display:block; font-size:11px; font-weight:800; color:#6b7280; text-transform:uppercase; margin-bottom:10px; letter-spacing: 1px; }
    select, input, textarea { width:100%; border:1px solid var(--border); padding:16px; border-radius:14px; font-size:14px; transition: 0.3s; outline: none; }
    select:focus, input:focus, textarea:focus { border-color: var(--pri); background: #1e293b !important; }
    .grid-nuevo { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; background: rgba(255,255,255,0.03); padding: 20px; border-radius: 16px; border: 1px dashed rgba(255,255,255,0.1); margin-bottom: 20px; }
    .btn-group { display: flex; gap: 15px; margin-top: 35px; }
    .btn-save { background: var(--pri); color:#fff; border:none; padding:16px 30px; border-radius:14px; font-weight:800; cursor:pointer; transition:0.3s; flex: 2; font-size: 14px; box-shadow: 0 4px 15px rgba(79, 70, 229, 0.3); }
    .btn-save:hover { background: var(--accent); transform:translateY(-2px); }
    .btn-cancel { background: rgba(255,255,255,0.05); color:#9ca3af; border: 1px solid var(--border); padding:16px 30px; border-radius:14px; font-weight:800; cursor:pointer; transition:0.3s; flex: 1; text-align: center; text-decoration: none; font-size: 14px; }
    .alert-err { background:rgba(239,68,68,0.1); color:#fca5a5; border:1px solid rgba(239,68,68,0.2); padding:15px; border-radius:12px; margin-bottom:20px; font-weight:700; text-align: center; }

    /* Fix definitivo para Select2 (Simple y Múltiple) con Dark Theme */
    .select2-container--default .select2-selection--single,
    .select2-container--default .select2-selection--multiple {
        background-color: #0f172a !important;
        border: 1px solid var(--border) !important;
        border-radius: 14px !important;
    }
    .select2-container--default .select2-selection--single { height: 54px !important; display: flex; align-items: center; }
    .select2-container--default .select2-selection--multiple { min-height: 54px !important; padding: 4px 8px; }
    .select2-container--default .select2-selection--single .select2-selection__rendered { color: #fff !important; padding-left: 8px !important; }
    
    /* Etiquetas del Multi-Select */
    .select2-container--default .select2-selection--multiple .select2-selection__choice { 
        background-color: var(--pri) !important; 
        border: none !important; 
        border-radius: 8px !important; 
        padding: 6px 10px !important; 
        color: #fff !important; 
        margin-top: 6px; 
    }
    .select2-container--default .select2-selection--multiple .select2-selection__choice__remove { 
        color: rgba(255,255,255,0.7) !important; 
        margin-right: 8px; 
        border-right: 1px solid rgba(255,255,255,0.2); 
        padding-right: 8px; 
    }
    
    /* Fix de la "línea rara" (Cursor del input de búsqueda) */
    .select2-container--default .select2-search--inline .select2-search__field { 
        color: #fff !important; 
        margin-top: 8px !important; 
        caret-color: #fff;
        font-family: inherit;
    }
    
    /* Dropdown menú */
    .select2-dropdown { background-color: #0f172a !important; border: 1px solid var(--pri) !important; border-radius: 14px !important; color: #fff !important; overflow: hidden; }
    .select2-results__option { background-color: #0f172a !important; color: #fff !important; padding: 12px 16px !important; }
    .select2-container--default .select2-results__option--highlighted[aria-selected] { background-color: var(--pri) !important; color: #fff !important; }
    .select2-container--default .select2-selection--single .select2-selection__arrow { height: 52px !important; right: 10px !important; }
</style>

<div style="margin: 40px 0; text-align: center;">
    <h1 style="font-size: 2.2rem; letter-spacing: -1px; margin-bottom: 8px;">Nueva Reserva Manual</h1>
    <p style="color: #64748b;">Elige el horario de la clase y luego selecciona a los alumnos.</p>
</div>

<details class="info-guide">
    <summary><i class="fas fa-question-circle"></i> <span>¿Ayuda con las reservas?</span></summary>
    <p>• <strong>Turnos y Talleres:</strong> Si elijes un turno Taller, podrás inscribir a varios alumnos a la vez.<br>• <strong>Límite:</strong> Máximo <?= $max_semanal ?> reservas semanales por alumno.</p>
</details>

<div class="card">
    <?php if($err): ?><div class="alert-err">✗ <?= $err ?></div><?php endif; ?>

    <div id="horario-aviso" style="display:none; background: rgba(245, 158, 11, 0.1); color: #fbbf24; padding: 12px; border-radius: 12px; font-size: 13px; margin-bottom: 20px; border: 1px solid rgba(245, 158, 11, 0.3); text-align: center;">
        <i class="fas fa-clock"></i> 
        Horario de academia: <strong><?= $h_apertura ?> hs</strong> a <strong><?= $h_cierre ?> hs</strong>.
    </div>

    <form method="POST" id="formReserva" onsubmit="return validarAntesDeEnviar();">
        
        <label>1. Tipo de Horario</label>
        <div class="mode-selector">
            <button type="button" class="mode-btn active" onclick="setModo('existente')" id="btn-ex">Horario Existente</button>
            <button type="button" class="mode-btn" onclick="setModo('nuevo')" id="btn-nw">Crear Nuevo</button>
        </div>
        <input type="hidden" name="modo_horario" id="modo_horario" value="existente">

        <div id="panel-existente" class="form-group">
            <label>Seleccionar Horario Disponible</label>
            <!-- Agregamos actualizarInstrumentoExistente() al onchange -->
            <select name="horario_id" id="horario_selector" onchange="actualizarLimiteUsuarios(); actualizarInstrumentoExistente();">
                <option value="" data-tipo="fijo" data-prof-id="">-- Seleccionar --</option>
                <?php foreach($horarios_existentes as $h): 
                    $f = date('d/m', strtotime($h['fecha_especifica']));
                    $tipo_mayus = strtoupper($h['tipo_turno']); 
                    $txt = "[TURNO {$tipo_mayus}] {$h['dia_semana']} {$f} - ".substr($h['hora'],0,5)." | {$h['profesor']} ({$h['modalidad']})";
                ?>
                    <!-- Agregamos data-prof-id para que JS sepa quién es el profe -->
                    <option value="<?= $h['id'] ?>" data-tipo="<?= $h['tipo_turno'] ?>" data-prof-id="<?= $h['profesor_id'] ?>"><?= htmlspecialchars($txt) ?> (Cupos: <?= $h['capacidad']-$h['reservas_actuales'] ?>)</option>
                <?php endforeach; ?>
            </select>

            <!-- NUEVO: Selector de instrumento para la reserva -->
            <!-- Contenedor para ocultar/mostrar según el tipo de turno -->
            <div id="div-instrumento-reserva" style="display: none;">
                <label style="margin-top: 15px;">Instrumento a cursar</label>
                <select name="e_instrumento_reserva" id="e_instrumento_reserva">
                    <option value="">-- Selecciona el horario primero --</option>
                </select>
            </div>
            </div>

        <div id="panel-nuevo" style="display:none;">
            <div class="grid-nuevo">
                <div><label>Fecha Inicio</label><input type="date" name="n_fecha" id="n_fecha" min="<?= date('Y-m-d') ?>"></div>
                
                <div id="div_n_fecha_fin" style="display: none;">
                    <label>Fecha Fin (Taller)</label>
                    <input type="date" class="input" name="n_fecha_fin" id="n_fecha_fin" min="<?= date('Y-m-d') ?>">
                </div>

                <div><label>Hora Inicio</label><input type="time" name="n_hora" id="n_hora" onchange="verificarRangoHorario(this)"></div>
                <div><label>Duración (Min)</label><input type="number" name="n_duracion" value="60" ></div>
                <div><label>Profesor</label>
                    <select name="n_profesor_id" id="n_prof_id" onchange="actualizarInstrumentos()">
                        <option value="">--</option>
                        <?php foreach($profesores_data as $p): ?><option value="<?= $p['id'] ?>"><?= $p['nombre'] ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div><label>Instrumento</label><select name="n_instrumento" id="n_instr"><option value="">--</option></select></div>
                
                <div>
                    <label>Tipo</label>
                    <select name="n_tipo_turno" id="n_tipo_turno" onchange="gestionarTipoTurnoNuevo()">
                        <option value="extra">TURNO EXTRA (Una vez)</option>
                        <option value="fijo">TURNO FIJO (Semanal)</option>
                        <option value="taller">TURNO TALLER (Con inicio y fin)</option>
                    </select>
                </div>

                <div id="div_n_capacidad" style="display: none;">
                    <label>Cupos (Max. Alumnos)</label>
                    <input type="number" name="n_capacidad" id="n_capacidad" value="1" min="1">
                </div>

                <div><label>Modalidad</label><select name="n_modalidad"><option value="Presencial">Presencial</option><option value="Virtual">Virtual</option><option value="A domicilio">A domicilio</option></select></div>
            </div>
        </div>

        <hr style="border: 0; border-top: 1px solid var(--border); margin: 30px 0;">

        <div class="form-group">
            <label>2. Usuario(s) (Alumnos)</label>
            <!-- Inicialmente es Simple, JS lo cambiará a Multiple si es Taller -->
            <select name="usuarios_ids[]" id="usuario_selector" class="js-buscador">
                <option value="">-- Buscar usuario --</option>
                <?php foreach($usuarios as $u): ?>
                    <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['apellido']." ".$u['nombre']." [".strtoupper($u['rol'])."] - ".$u['email']) ?></option>
                <?php endforeach; ?>
            </select>
            <small id="alerta-multiple" style="display:none; color: #818cf8; font-weight: 600; font-size: 11px; margin-top: 8px;">
                <i class="fas fa-users"></i> Modo Taller: Puedes seleccionar varios alumnos a la vez para inscribirlos en bloque.
            </small>
        </div>

        <div class="form-group">
            <label>3. Estado Inicial y Notas</label>
            <div style="display:grid; grid-template-columns: 1fr 2fr; gap:10px;">
                <select name="estado"><option value="confirmada">✓ Confirmada</option><option value="pendiente">⏳ Pendiente</option></select>
                <input type="text" name="descripcion" placeholder="Notas internas para la clase...">
            </div>
        </div>

        <div class="btn-group">
            <a href="reservas.php" class="btn-cancel">Descartar</a>
            <button type="submit" name="btn_crear" class="btn-save">Confirmar Reserva</button>
        </div>
    </form>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
const profesores = <?= json_encode($profesores_data) ?>;
const hApertura = "<?= $h_apertura ?>";
const hCierre = "<?= $h_cierre ?>";

// --- MAGIA: Cambiar de Select Simple a Múltiple según el Tipo ---
function actualizarLimiteUsuarios() {
    let tipo = 'fijo'; 
    let modo = $('#modo_horario').val();

    if (modo === 'existente') {
        let selectedOption = $('#horario_selector').find('option:selected');
        if (selectedOption.length > 0 && selectedOption.val() !== "") {
            tipo = selectedOption.data('tipo');
        }
    } else {
        tipo = $('#n_tipo_turno').val();
    }

    let esMultiple = (tipo === 'taller');
    
    // --- Control de visibilidad y el atributo required ---
    if (modo === 'existente') {
        if (esMultiple) {
            $('#div-instrumento-reserva').hide();
            $('#e_instrumento_reserva').removeAttr('required');
        } else {
            $('#div-instrumento-reserva').show();
            $('#e_instrumento_reserva').attr('required', 'required');
        }
    } else {
        // Al estar en modo nuevo, ocultamos y quitamos el required para evitar bloqueos del navegador
        $('#div-instrumento-reserva').hide();
        $('#e_instrumento_reserva').removeAttr('required');
    }

    let $select = $('#usuario_selector');
    let actualmenteMultiple = $select.prop('multiple');

    if (esMultiple && !actualmenteMultiple) {
        // Transformar a Múltiple
        let val = $select.val();
        $select.select2('destroy');
        $select.prop('multiple', true);
        $select.val(val ? [val] : []); 
        $select.select2({ width: '100%', placeholder: '-- Seleccionar alumnos --' });
        $('#alerta-multiple').slideDown();
        
    } else if (!esMultiple && actualmenteMultiple) {
        // Volver a Simple
        let val = $select.val();
        let newVal = (val && val.length > 0) ? val[0] : ''; 
        
        $select.select2('destroy');
        $select.prop('multiple', false);
        $select.val(newVal);
        $select.select2({ width: '100%', placeholder: '-- Buscar usuario --' });
        $('#alerta-multiple').slideUp();
        
        if (val && val.length > 1) {
            alert("Este tipo de turno solo permite 1 alumno a la vez.\n\nSe ha limpiado la selección extra y solo quedó el primero de la lista.");
        }
    }
}
function setModo(m) {
    $('#modo_horario').val(m);
    $('#panel-existente').toggle(m==='existente');
    $('#panel-nuevo').toggle(m==='nuevo');
    $('#btn-ex').toggleClass('active', m==='existente');
    $('#btn-nw').toggleClass('active', m==='nuevo');
    if(m === 'nuevo') $('#horario-aviso').fadeIn();
    else $('#horario-aviso').fadeOut();
    
    actualizarLimiteUsuarios(); // Forzar revisión al cambiar de modo
}

function verificarRangoHorario(input) {
    if (input.value && (input.value < hApertura || input.value > hCierre)) {
        alert("Atención: El horario seleccionado está fuera del rango permitido.");
        input.value = ""; 
    }
}

function actualizarInstrumentoExistente() {
    const selectH = document.getElementById('horario_selector');
    const optionSelected = selectH.options[selectH.selectedIndex];
    const profId = optionSelected.getAttribute('data-prof-id');
    const selInstr = $('#e_instrumento_reserva').empty().append('<option value="">-- Selecciona instrumento --</option>');
    
    if (profId) {
        // Busca al profesor en el array de profesores generado en PHP y carga sus instrumentos
        const p = profesores.find(x => x.id == profId);
        if(p && p.instrumentos) {
            p.instrumentos.forEach(i => selInstr.append(new Option(i, i)));
        }
    }
}

function validarAntesDeEnviar() {
    return confirm('¿Procesar esta reserva?');
}

function actualizarInstrumentos() {
    const id = $('#n_prof_id').val();
    const sel = $('#n_instr').empty().append('<option value="">--</option>');
    const p = profesores.find(x => x.id == id);
    if(p) p.instrumentos.forEach(i => sel.append(new Option(i, i)));
}

function gestionarTipoTurnoNuevo() {
    const tipo = $('#n_tipo_turno').val();
    if (tipo === 'taller') {
        $('#div_n_fecha_fin').show();
        $('#n_fecha_fin').attr('required', true);
        $('#div_n_capacidad').show();
    } else {
        $('#div_n_fecha_fin').hide();
        $('#n_fecha_fin').removeAttr('required').val('');
        $('#div_n_capacidad').hide();
        $('#n_capacidad').val('1');
    }
    actualizarLimiteUsuarios(); // Forzar revisión al cambiar tipo en Nuevo
}

$(document).ready(function() {
    // Iniciar normal
    $('.js-buscador').select2({ 
        width: '100%',
        placeholder: '-- Buscar usuario --'
    });
    actualizarLimiteUsuarios();
});

// Validar que la Fecha Fin del Taller caiga el mismo día de la semana
const inputNFechaInicio = document.getElementById('n_fecha');
const inputNFechaFin = document.getElementById('n_fecha_fin');

if (inputNFechaInicio && inputNFechaFin) {
    inputNFechaFin.addEventListener('change', function() {
        if (!inputNFechaInicio.value || !this.value) return;

        const dateInicio = new Date(inputNFechaInicio.value + 'T00:00:00');
        const dateFin = new Date(this.value + 'T00:00:00');

        if (dateInicio.getDay() !== dateFin.getDay()) {
            const diasSemana = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
            const diaCorrecto = diasSemana[dateInicio.getDay()];
            
            alert(`Para un Taller, la Fecha de Fin debe caer el mismo día de la semana.\n\nPor favor, selecciona un ${diaCorrecto}.`);
            this.value = ''; 
        }
    });

    inputNFechaInicio.addEventListener('change', function() {
        inputNFechaFin.value = '';
    });
}
</script>