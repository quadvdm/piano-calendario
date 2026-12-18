<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';

if (empty($_SESSION['logged_in']) || empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (isset($_SESSION['user_rol'])) {
    $_SESSION['user_rol'] = strtolower(trim(str_replace(["\r", "\n"], '', (string)$_SESSION['user_rol'])));
}

$db = Database::getInstance();
$userId = (int)$_SESSION['user_id'];
$userRol = $_SESSION['user_rol'] ?? 'alumno';

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

include_once 'navbar.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');
$ahora = date('Y-m-d H:i:s');

$meses_traduccion = [
    'January'   => 'Enero',   'February' => 'Febrero', 'March'    => 'Marzo',
    'April'     => 'Abril',   'May'      => 'Mayo',    'June'     => 'Junio',
    'July'      => 'Julio',   'August'   => 'Agosto',  'September'=> 'Septiembre',
    'October'   => 'Octubre', 'November' => 'Noviembre','December' => 'Diciembre'
];

$nombre_mes_ingles = date('F');
$mes_en_espanol = $meses_traduccion[$nombre_mes_ingles];

// --- LISTA DE USUARIOS PARA EL BUSCADOR DEL PROFESOR ---
$sqlTodosUsuarios = "SELECT id, nombre, apellido, email FROM usuarios WHERE activo = 1 ORDER BY nombre ASC";
$todos_usuarios = $db->fetchAll($sqlTodosUsuarios);


// --- OBTENER TURNOS DEL USUARIO ---
if (str_contains($userRol, 'profesor')) {
    $profesorIdReal = $userId;

    // CORRECCIÓN: Se cambió IF(es_recurrente) por h.tipo_turno para respetar el badge del taller
    $sqlTurnos = "SELECT r.fecha, r.estado, r.es_recurrente,r.observaciones,
                         h.hora, h.dia_semana, h.duracion_minutos, h.instrumento, h.modalidad,
                         u.nombre as persona_nombre,
                         h.tipo_turno as tipo
                  FROM reservas r
                  JOIN horarios h ON r.horario_id = h.id
                  JOIN usuarios u ON r.usuario_id = u.id
                  WHERE h.profesor_id = ? 
                  AND (r.fecha > CURDATE() OR (r.fecha = CURDATE() AND h.hora >= CURTIME()))
                  AND r.estado IN ('confirmada', 'pendiente')
                  ORDER BY r.fecha ASC, h.hora ASC"; 
                  
    $proximos = $db->fetchAll($sqlTurnos, [$profesorIdReal]);
} else {
    $sqlTurnos = "SELECT r.fecha, r.estado, r.es_recurrente,r.observaciones,
                         h.hora, h.dia_semana, h.duracion_minutos, h.instrumento, h.modalidad,
                         p.nombre as persona_nombre, 
                         h.tipo_turno as tipo
                  FROM reservas r
                  JOIN horarios h ON r.horario_id = h.id
                  JOIN profesores p ON h.profesor_id = p.id
                  WHERE r.usuario_id = ?
                  AND (r.fecha > CURDATE() OR (r.fecha = CURDATE() AND h.hora >= CURTIME()))
                  AND r.estado IN ('confirmada', 'pendiente')
                  ORDER BY r.fecha ASC, h.hora ASC"; 
                  
    $proximos = $db->fetchAll($sqlTurnos, [$userId]);
}

$fechasOcupadas = array_column($proximos, 'fecha');

// --- OBTENER TALLERES ACTIVOS Y DISPONIBLES ---
$sqlTalleres = "SELECT h.id, h.fecha_especifica, h.fecha_fin, h.hora, h.duracion_minutos, 
                       h.instrumento, h.modalidad, h.profesor_id, h.capacidad, h.reservas_actuales,
                       h.dia_semana, p.nombre as prof_nombre, h.observaciones
                FROM horarios h
                JOIN profesores p ON h.profesor_id = p.id
                WHERE h.tipo_turno = 'taller' 
                  AND h.activo = 1 
                  AND h.fecha_fin >= CURDATE()
                ORDER BY h.fecha_especifica ASC";
$talleres_activos = $db->fetchAll($sqlTalleres);

// Verificar en qué talleres ya está anotado el usuario logueado
$mis_suscripciones_talleres = [];
$sqlMisTalleres = "SELECT horario_id FROM suscripciones WHERE usuario_id = ? AND activo = 1";
$resMisTalleres = $db->fetchAll($sqlMisTalleres, [$userId]);
foreach ($resMisTalleres as $mt) {
    $mis_suscripciones_talleres[] = (int)$mt['horario_id'];
}
// Identificador del profesor si el logueado es profesor (0 si es alumno)
$profesorOwnerId = isset($profesorIdReal) ? $profesorIdReal : 0;
?>

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<style>
    :root {
        --bg-color: #efe4d5;
        --bg-darker: #e3d5c1;
        --glass-bg: rgba(255, 255, 255, 0.5);
        --glass-border: rgba(61, 74, 54, 0.1);
        --text: #3d4a36;
        --muted: #6b7562;
        --accent: #9ac26b;
        --accent-glow: rgba(154, 194, 107, 0.4);
        --gradient-primary: linear-gradient(135deg, #4a5741, #3d4a36);
        --radius: 24px;
    }

    body {
        margin: 0;
        font-family: 'Inter', sans-serif;
        background: 
            radial-gradient(circle at 15% 20%, rgba(154, 194, 107, 0.15) 0%, transparent 45%), 
            radial-gradient(circle at 85% 70%, rgba(212, 184, 149, 0.15) 0%, transparent 45%), 
            linear-gradient(180deg, var(--bg-color), var(--bg-darker)); 
        background-attachment: fixed;
        color: var(--text);
        min-height: 100vh;
    }

    .particles { position: fixed; width: 100%; height: 100%; top: 0; left: 0; z-index: -1; pointer-events: none; overflow: hidden; }
    .particle { position: absolute; color: #6b8f47; opacity: 0.9; user-select: none; display: flex; align-items: center; justify-content: center; filter: drop-shadow(0 4px 8px rgba(0,0,0,0.08)); }

    .particle:nth-child(1) { top: 15%; left: 10%; animation: floatA 18s infinite linear; }
    .particle:nth-child(1)::after { content: '♪'; font-size: 40px; }
    .particle:nth-child(2) { top: 65%; left: 85%; animation: floatB 22s infinite linear; }
    .particle:nth-child(2)::after { content: '♫'; font-size: 55px; }
    .particle:nth-child(3) { top: 85%; left: 15%; animation: floatC 15s infinite linear; }
    .particle:nth-child(3)::after { content: '♬'; font-size: 35px; }
    .particle:nth-child(4) { top: 25%; left: 90%; animation: floatD 25s infinite linear; }
    .particle:nth-child(4)::after { content: '♩'; font-size: 45px; }

    @keyframes floatA { 0% { transform: translate(0, 0) rotate(0deg); } 33% { transform: translate(40px, -60px) rotate(15deg); } 66% { transform: translate(-20px, -30px) rotate(-10deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
    @keyframes floatB { 0% { transform: translate(0, 0) rotate(0deg); } 50% { transform: translate(-50px, -80px) rotate(-20deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
    @keyframes floatC { 0% { transform: translate(0, 0) rotate(0deg); } 50% { transform: translate(60px, 50px) rotate(25deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
    @keyframes floatD { 0% { transform: translate(0, 0) rotate(0deg); } 33% { transform: translate(-40px, 50px) rotate(-15deg); } 66% { transform: translate(30px, -40px) rotate(10deg); } 100% { transform: translate(0, 0) rotate(0deg); } }

    .dashboard-layout { display: grid; grid-template-columns: 1fr 350px; gap: 30px; padding: 40px 20px; max-width: 1300px; margin: 0 auto; box-sizing: border-box; }
    
    .glass-card { background: var(--glass-bg); border: 1px solid var(--glass-border); border-radius: var(--radius); padding: 30px; backdrop-filter: blur(20px); box-shadow: 0 20px 50px rgba(0,0,0,0.05), 0 0 30px rgba(154, 194, 107, 0.1); box-sizing: border-box; }
    .helper-box { background: rgba(154, 194, 107, 0.15); border: 1px solid rgba(154, 194, 107, 0.3); padding: 20px; border-radius: 20px; margin-bottom: 30px; display: flex; align-items: center; gap: 18px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
    .mini-cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 8px; margin-top: 15px; }
    .cal-dot { aspect-ratio: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; border-radius: 12px; font-size: 0.85rem; background: rgba(61, 74, 54, 0.05); transition: 0.3s; border: 1px solid transparent; color: var(--text); }
    .cal-dot.active { background: var(--gradient-primary); color: white; box-shadow: 0 5px 15px rgba(61, 74, 54, 0.2); font-weight: bold; border: none; }
    .cal-dot.today { border: 1px solid var(--text); color: var(--text); font-weight: 700; }
    
    .turno-item { display: flex; justify-content: space-between; align-items: center; padding: 20px 0; border-bottom: 1px solid var(--glass-border); gap: 15px; transition: 0.3s ease; }
    .turno-item:hover { background: rgba(61, 74, 54, 0.03); border-radius: 12px; padding-left: 10px; padding-right: 10px; margin-left: -10px; margin-right: -10px; border-bottom-color: transparent; }

    .badge-tipo, .badge-estado { font-size: 11px; padding: 6px 14px; border-radius: 10px; text-transform: uppercase; font-weight: 800; display: inline-block; letter-spacing: 0.5px; }
    

    .estado-confirmada { background: rgba(154, 194, 107, 0.2); color: #3d4a36; border: 1px solid rgba(154, 194, 107, 0.4); }
    .estado-pendiente { background: rgba(212, 184, 149, 0.2); color: #854d0e; border: 1px solid rgba(212, 184, 149, 0.4); }
    .tipo-fijo { background: rgba(61, 74, 54, 0.1); color: #3d4a36; border: 1px solid rgba(61, 74, 54, 0.3); }
    .tipo-extra { background: rgba(107, 143, 71, 0.15); color: #3d4a36; border: 1px solid rgba(107, 143, 71, 0.3); }
    .tipo-taller { background: rgba(212, 184, 149, 0.3); color: #3d4a36; border: 1px solid rgba(212, 184, 149, 0.5); }

    .btn-glow { background: var(--gradient-primary); color: #fff; padding: 14px; border-radius: 14px; font-weight: 800; text-decoration: none; display: flex; align-items: center; justify-content: center; transition: 0.3s; text-transform: uppercase; box-shadow: 0 10px 25px rgba(61, 74, 54, 0.3); letter-spacing: 1px; }
    .btn-glow:hover { transform: translateY(-2px); box-shadow: 0 15px 35px rgba(61, 74, 54, 0.4); }
    
    @media (max-width: 850px) { .dashboard-layout { grid-template-columns: 1fr; } aside { order: -1; } .turno-item { flex-direction: column; align-items: flex-start; } .turno-item > div:last-child { width: 100%; text-align: left !important; display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--glass-border); padding-top: 15px; } }


    .dashboard-layout [style*="color: #fff"], 
    .dashboard-layout [style*="color: #cbd5e1"], 
    .dashboard-layout [style*="color: #94a3b8"],
    .dashboard-layout [style*="color: #e2e8f0"],
    .dashboard-layout [style*="color: #a78bfa"] {
        color: var(--text) !important;
    }
    
    .dashboard-layout p, .dashboard-layout span {
        color: var(--text);
    }
    
    .dashboard-layout i {
        color: var(--accent) !important;
    }

    .dashboard-layout [style*="background: rgba(0,0,0,0.25)"] {
        background: rgba(255, 255, 255, 0.4) !important;
        border: 1px solid var(--glass-border) !important;
    }

    .dashboard-layout [style*="background: rgba(255,255,255,0.03)"] {
        background: rgba(255, 255, 255, 0.4) !important;
        border: 1px solid var(--glass-border) !important;
    }

    .dashboard-layout [style*="background: rgba(139, 92, 246, 0.08)"] {
        background: rgba(154, 194, 107, 0.1) !important;
        border-left-color: var(--accent) !important;
    }

    input[id^="input_alumno_"] {
        background: rgba(255, 255, 255, 0.7) !important;
        color: var(--text) !important;
        border: 1px solid var(--glass-border) !important;
    }
    
    input[id^="input_alumno_"]::placeholder {
        color: var(--muted) !important;
    }

    details summary {
        color: var(--text) !important;
    }
</style>

<datalist id="lista-usuarios-sistema">
    <?php foreach($todos_usuarios as $us): ?>
        <option value="<?= $us['id'] ?> - <?= h($us['nombre'] . ' ' . $us['apellido']) ?>"><?= h($us['email']) ?></option>
    <?php endforeach; ?>
</datalist>

<div class="dashboard-layout">

<div class="particles">
    <div class="particle"></div>
    <div class="particle"></div>
    <div class="particle"></div>
    <div class="particle"></div>
</div>
    
    <main>
        <div class="helper-box">
            <div style="background: var(--accent); width: 45px; height: 45px; border-radius: 12px; display:flex; align-items:center; justify-content:center; flex-shrink: 0;">
                <i class="fas fa-lightbulb" style="color: white;"></i>
            </div>
            <div>
                <h4 style="margin:0; font-size: 1rem;">Asistente Anima</h4>
                <p style="margin:0; font-size: 0.85rem; color: #94a3b8;">
                    <?php if(str_contains($userRol, 'profesor')): ?>
                        Agenda activa. Revisa los turnos que requieren confirmación.
                    <?php else: ?>
                        Tus próximas clases programadas.
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div class="glass-card">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 10px;">
                <h2 style="margin:0; font-size: 1.8rem;">Próximos Turnos</h2>
                <span style="font-size: 0.9rem; opacity: 0.7; font-weight: 500;">Sesión: <?= h(ucfirst($userRol)) ?></span>
            </div>

            <div class="list">
                <?php if (empty($proximos)): ?>
                    <div style="text-align: center; padding: 50px 0;">
                        <i class="far fa-calendar-times" style="font-size: 2.5rem; color: rgba(255,255,255,0.1); margin-bottom: 15px;"></i>
                        <p style="color: #94a3b8; font-size: 1.1rem;">No hay turnos registrados.</p>
                    </div>
                <?php else: ?>
                <?php foreach ($proximos as $t): ?>
                    <div class="turno-item">
                        <div style="flex: 1;">
                            <div style="font-weight: 800; font-size: 1.3rem; display: flex; align-items: center; color: #fff; flex-wrap: wrap; gap: 12px;">
                                <?= date('d/m', strtotime((string)$t['fecha'])) ?> — <?= substr((string)$t['hora'], 0, 5) ?> hs
                                <span class="badge-estado estado-<?= strtolower($t['estado']) ?>">
                                    <?= h(ucfirst($t['estado'])) ?>
                                </span>
                            </div>
                            
                            <div style="font-size: 1.1rem; margin-top: 8px; color: #cbd5e1;">
                                <i class="fas fa-user-circle" style="color: var(--accent); margin-right: 5px;"></i>
                                <?= str_contains($userRol, 'profesor') ? 'Alumno' : 'Profesor' ?>: 
                                <strong style="color: #fff;"><?= h((string)$t['persona_nombre']) ?></strong>
                            </div>

                            <div style="display: flex; gap: 12px; margin-top: 10px; flex-wrap: wrap;">
                                <span style="color: #94a3b8; font-size: 0.9rem;"><i class="far fa-clock"></i> <?= $t['duracion_minutos'] ?> min</span>
                                <span style="color: #94a3b8; font-size: 0.9rem;"><i class="fas fa-music"></i> <?= h((string)$t['instrumento']) ?></span>
                            </div>

                            <?php if (!empty($t['observaciones'])): ?>
                                <div style="margin-top: 15px; padding: 12px; background: rgba(139, 92, 246, 0.08); border-left: 3px solid #8b5cf6; border-radius: 8px;">
                                    <span style="display: block; color: #a78bfa; font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 5px; font-weight: 800;">Descripción</span>
                                    <p style="margin: 0; font-size: 0.95rem; line-height: 1.4; color: #e2e8f0;">
                                        <i class="fas fa-info-circle" style="margin-right: 5px; opacity: 0.6;"></i>
                                        <?= h((string)$t['observaciones']) ?>
                                    </p>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div style="text-align: right; min-width: 160px;">
                            <div class="badge-tipo tipo-<?= strtolower($t['tipo']) ?>" style="margin-bottom: 10px;">
                                TURNO <?= strtoupper($t['tipo']) ?>
                            </div>
                            <div style="font-size: 0.9rem; color: #fff;">
                                <i class="fas fa-video" style="color: var(--accent);"></i> <?= h((string)($t['modalidad'] ?? 'Presencial')) ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            </div>
        </div>

        <div class="glass-card" style="margin-top: 30px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 10px;">
                <h2 style="margin:0; font-size: 1.8rem;">
                    <i class="fas fa-users" style="color: var(--accent); margin-right: 10px;"></i> Talleres Disponibles
                </h2>
            </div>

            <div class="list">
                <?php if (empty($talleres_activos)): ?>
                    <div style="text-align: center; padding: 40px 0;">
                        <i class="fas fa-calendar-alt" style="font-size: 2.5rem; color: rgba(255,255,255,0.1); margin-bottom: 15px;"></i>
                        <p style="color: #94a3b8; font-size: 1.1rem;">No hay talleres programados en este momento.</p>
                    </div>
                <?php else: ?>
                    <?php foreach($talleres_activos as $taller): 
                        $es_mi_taller = ($profesorOwnerId === (int)$taller['profesor_id']);
                        $ya_inscripto = in_array((int)$taller['id'], $mis_suscripciones_talleres);
                        $lleno = ((int)$taller['reservas_actuales'] >= (int)$taller['capacidad']);
                        $sqlAlumnosTaller = "SELECT u.nombre, u.apellido, s.id as suscripcion_id 
                         FROM suscripciones s 
                         JOIN usuarios u ON s.usuario_id = u.id 
                         WHERE s.horario_id = ? AND s.activo = 1";
    $alumnos_taller = $db->fetchAll($sqlAlumnosTaller, [$taller['id']]);

    $sqlDisponibles = "SELECT id, nombre, apellido, email 
                       FROM usuarios 
                       WHERE activo = 1 
                       AND id NOT IN (
                           SELECT usuario_id FROM suscripciones WHERE horario_id = ? AND activo = 1
                       )
                       ORDER BY nombre ASC";
    $usuarios_disponibles = $db->fetchAll($sqlDisponibles, [(int)$taller['id']]);
                        
                        // Arreglar pluralidad para que no diga "MARTESS"
                        $dia_upper = strtoupper((string)$taller['dia_semana']);
                        $dia_plural = (substr($dia_upper, -1) === 'S') ? $dia_upper : $dia_upper . 'S';
                    ?>
                        <div class="turno-item" style="flex-direction: column; align-items: stretch; gap: 15px;">
                            
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px;">
                                <div>
                                    <div style="font-weight: 800; font-size: 1.4rem; color: #fff; display: flex; align-items: center;">
                                        Taller de <?= h((string)$taller['instrumento']) ?>
                                        <?php if($es_mi_taller): ?>
                                            <span class="badge-estado estado-confirmada" style="margin-left: 10px; font-size: 0.65rem;">Tu Taller</span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="color: #cbd5e1; margin-top: 8px; font-size: 1rem;">
                                        <i class="fas fa-user-tie" style="color: var(--accent); margin-right: 5px;"></i> Prof. <?= h((string)$taller['prof_nombre']) ?>
                                    </div>
                                </div>
                                <div style="text-align: right;">
                                    <div class="badge-tipo tipo-taller">
                                        TALLER: LOS <?= h($dia_plural) ?> A LAS <?= substr((string)$taller['hora'], 0, 5) ?> HS
                                    </div>
                                </div>
                            </div>

                            <div style="display: flex; gap: 15px; flex-wrap: wrap; background: rgba(0,0,0,0.25); padding: 15px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05);">
                                <div style="flex: 1; min-width: 120px;">
                                    <span style="display: block; font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; font-weight: 800; margin-bottom: 4px;">Inicia</span>
                                    <strong style="color: #fff; font-size: 1.1rem;"><?= date('d/m/Y', strtotime((string)$taller['fecha_especifica'])) ?></strong>
                                </div>
                                <div style="flex: 1; min-width: 120px;">
                                    <span style="display: block; font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; font-weight: 800; margin-bottom: 4px;">Cierra</span>
                                    <strong style="color: #fff; font-size: 1.1rem;"><?= date('d/m/Y', strtotime((string)$taller['fecha_fin'])) ?></strong>
                                </div>
                                <div style="flex: 1; min-width: 120px;">
                                    <span style="display: block; font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; font-weight: 800; margin-bottom: 4px;">Cupos</span>
                                    <strong style="font-size: 1.1rem; color: <?= $lleno ? '#f87171' : '#4ade80' ?>;">
                                        <?= $taller['reservas_actuales'] ?> / <?= $taller['capacidad'] ?>
                                    </strong>
                                </div>
                            </div>

                            <div style="margin-top: 5px;">
                                <?php if (!empty($taller['observaciones'])): ?>
                                    <div style="margin-top: 15px; margin-bottom: 20px; padding: 15px; background: rgba(139, 92, 246, 0.08); border-left: 3px solid #8b5cf6; border-radius: 8px;">
                                        <span style="display: block; color: #a78bfa; font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 5px; font-weight: 800;">Descripción del Taller</span>
                                        <p style="margin: 0; font-size: 0.95rem; line-height: 1.5; color: #e2e8f0; white-space: pre-wrap;">
                                            <?= h((string)$taller['observaciones']) ?>
                                        </p>
                                    </div>
                                <?php endif; ?>
                                <?php if ($es_mi_taller): ?>
                                    <?php 
                                        // Extraer alumnos activos de este taller usando las suscripciones
                                        $sqlAlumnosTaller = "SELECT u.nombre, u.apellido, s.id as suscripcion_id 
                                                             FROM suscripciones s 
                                                             JOIN usuarios u ON s.usuario_id = u.id 
                                                             WHERE s.horario_id = ? AND s.activo = 1";
                                        $alumnos_taller = $db->fetchAll($sqlAlumnosTaller, [$taller['id']]);

                                        // NUEVO: Extraer a todos los usuarios ACTIVOS que NO estén ya en este taller
                                        $sqlDisponibles = "SELECT id, nombre, apellido, email 
                                                           FROM usuarios 
                                                           WHERE activo = 1 
                                                           AND id NOT IN (
                                                               SELECT usuario_id FROM suscripciones WHERE horario_id = ? AND activo = 1
                                                           )
                                                           ORDER BY nombre ASC";
                                        $usuarios_disponibles = $db->fetchAll($sqlDisponibles, [(int)$taller['id']]);
                                    ?>
                                    <details style="margin-bottom: 15px;" open>
                                        <summary style="cursor: pointer; color: #a5b4fc; font-size: 0.95rem; font-weight: bold; outline: none; display: inline-block;">
                                            <i class="fas fa-users" style="margin-right: 5px;"></i> Gestionar Alumnos Inscriptos (<?= count($alumnos_taller) ?>)
                                        </summary>
                                        
                                        <div style="margin-top: 10px; padding: 12px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; font-size: 0.9rem; color: #cbd5e1;">
                                            
                                            <?php if(empty($alumnos_taller)): ?>
                                                <span style="opacity: 0.6;">No hay inscriptos aún.</span>
                                            <?php else: ?>
                                                <ul style="margin: 0; padding-left: 0; line-height: 1.6; list-style:none;">
                                                <?php foreach($alumnos_taller as $al_t): ?>
                                                    <li style="display:flex; justify-content:space-between; border-bottom: 1px solid rgba(255,255,255,0.05); padding: 6px 0; align-items: center;">
                                                        <span>• <?= h((string)$al_t['nombre'] . ' ' . (string)$al_t['apellido']) ?></span>
                                                        <form action="procesar.php" method="POST" style="margin:0;" onsubmit="return confirm('¿Seguro que deseas quitar a este alumno del taller? Se cancelará su reserva y se liberará un cupo.');">
                                                            <input type="hidden" name="accion" value="cancelar">
                                                            <input type="hidden" name="suscripcion_id" value="<?= $al_t['suscripcion_id'] ?>">
                                                            <input type="hidden" name="from" value="dashboard.php">
                                                            <button type="submit" style="background:none; border:none; color:#f87171; cursor:pointer; font-size: 1.1rem; padding: 0 5px;" title="Quitar alumno"><i class="fas fa-times"></i></button>
                                                        </form>
                                                    </li>
                                                <?php endforeach; ?>
                                                </ul>
                                            <?php endif; ?>

                                            <datalist id="lista-usuarios-taller-<?= $taller['id'] ?>">
                                                <?php foreach($usuarios_disponibles as $us): ?>
                                                    <option value="<?= $us['id'] ?> - <?= h($us['nombre'] . ' ' . $us['apellido']) ?>"><?= h($us['email']) ?></option>
                                                <?php endforeach; ?>
                                            </datalist>

                                            <form action="procesar.php" method="POST" style="display:flex; gap:10px; margin-top:15px; border-top: 1px solid rgba(255,255,255,0.05); padding-top: 15px;" onsubmit="prepararEnvio(<?= $taller['id'] ?>); return confirm('¿Inscribir a este alumno al taller?');">
                                                <input type="hidden" name="accion" value="reservar">
                                                <input type="hidden" name="tipo_turno_elegido" value="fijo">
                                                <input type="hidden" name="horario_id" value="<?= $taller['id'] ?>">
                                                <input type="hidden" name="fecha_seleccionada" value="<?= $taller['fecha_especifica'] ?>">
                                                <input type="hidden" name="from" value="dashboard.php">
                                                <input type="hidden" name="alumno_id" id="hidden_alumno_<?= $taller['id'] ?>">
                                                
                                                <input type="text" id="input_alumno_<?= $taller['id'] ?>" list="lista-usuarios-taller-<?= $taller['id'] ?>" placeholder="Agregar alumno (Buscar por nombre o ID)..." required style="flex:1; padding:8px 12px; border-radius:6px; border:1px solid rgba(255,255,255,0.2); background:rgba(0,0,0,0.2); color:#fff; font-size:13px;" autocomplete="off">
                                                
                                                <button type="submit" style="background:rgba(16, 185, 129, 0.2); color:#34d399; border:1px solid rgba(16, 185, 129, 0.4); border-radius:6px; padding:0 15px; cursor:pointer; font-weight:bold; transition: 0.2s;" onmouseover="this.style.background='#10b981'; this.style.color='#fff';" onmouseout="this.style.background='rgba(16, 185, 129, 0.2)'; this.style.color='#34d399';">
                                                    <i class="fas fa-plus"></i> Añadir
                                                </button>
                                            </form>
                                        </div>
                                    </details>

                                <?php else: ?>
                                    <?php if ($ya_inscripto): ?>
                                        <div style="padding: 12px 20px; background: rgba(34, 197, 94, 0.1); color: #4ade80; border-radius: 12px; font-weight: bold; font-size: 0.95rem; border: 1px solid rgba(34, 197, 94, 0.3); display: inline-block;">
                                            <i class="fas fa-check-circle" style="margin-right: 5px;"></i> Ya estás inscripto
                                        </div>
                                    <?php elseif ($lleno): ?>
                                        <div style="padding: 12px 20px; background: rgba(239, 68, 68, 0.1); color: #f87171; border-radius: 12px; font-weight: bold; font-size: 0.95rem; border: 1px solid rgba(239, 68, 68, 0.3); display: inline-block;">
                                            <i class="fas fa-times-circle" style="margin-right: 5px;"></i> Reservas Agotadas
                                        </div>
                                    <?php else: ?>
                                        <form action="procesar.php" method="POST" style="margin:0;">
                                            <input type="hidden" name="accion" value="reservar">
                                            <input type="hidden" name="tipo_turno_elegido" value="fijo">
                                            <input type="hidden" name="horario_id" value="<?= $taller['id'] ?>">
                                            <input type="hidden" name="fecha_seleccionada" value="<?= $taller['fecha_especifica'] ?>">
                                            <input type="hidden" name="from" value="<?= basename($_SERVER['PHP_SELF']) ?>">
                                            <button type="submit" class="btn-glow" style="padding: 12px 25px; font-size: 0.95rem; border: none; cursor: pointer;">
                                                <i class="fas fa-star" style="margin-right: 5px;"></i> ¡Sumarme al Taller!
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

    </main>

    <aside>
        <div class="glass-card mini-calendar">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <div>
                    <h3 style="margin: 0; font-size: 1.1rem; text-transform: capitalize;"><?= $mes_en_espanol ?> <?= date('Y') ?></h3>
                    <p style="margin: 0; font-size: 0.75rem; color: #94a3b8;">Actividad mensual</p>
                </div>
                <div style="background: rgba(139, 92, 246, 0.1); padding: 5px 10px; border-radius: 8px; border: 1px solid rgba(139, 92, 246, 0.2);">
                    <span style="font-size: 0.75rem; color: var(--accent); font-weight: 700;">
                        <?= count(array_unique($fechasOcupadas)) ?> Clases
                    </span>
                </div>
            </div>

            <div class="mini-cal-grid">
                <?php
                $hoy = new DateTime('today');
                $ultimoDiaMes = new DateTime('last day of this month');
                $intervalo = $hoy->diff($ultimoDiaMes);
                $diasRestantes = $intervalo->days;

                $inicio = clone $hoy;
                for($i = 0; $i <= $diasRestantes; $i++):
                    $fActual = $inicio->format('Y-m-d');
                    $esHoy = ($i === 0);
                    $tieneClase = in_array($fActual, $fechasOcupadas);
                ?>
                    <div class="cal-dot <?= $esHoy ? 'today' : '' ?> <?= $tieneClase ? 'active' : '' ?>" 
                         title="<?= $tieneClase ? 'Tienes clase este día' : '' ?>">
                        <strong style="font-size: 0.9rem;"><?= $inicio->format('d') ?></strong>
                    </div>
                <?php 
                    $inicio->modify('+1 day'); 
                endfor; 
                ?>
            </div>
            
            <div style="margin-top: 15px; padding-top: 15px; border-top: 1px solid var(--glass-border); display: flex; gap: 15px;">
                <div style="display: flex; align-items: center; gap: 5px;">
                    <div style="width: 8px; height: 8px; border-radius: 50%; background: var(--accent);"></div>
                    <span style="font-size: 0.7rem; color: #94a3b8;">Día de clase</span>
                </div>
                <div style="display: flex; align-items: center; gap: 5px;">
                    <div style="width: 8px; height: 8px; border-radius: 50%; border: 1px solid var(--accent);"></div>
                    <span style="font-size: 0.7rem; color: #94a3b8;">Hoy</span>
                </div>
            </div>
        </div>

        <div class="glass-card" style="margin-top: 20px;">
            <a href="calendario.php" class="btn-glow" style="margin-bottom: 12px;">Reservar Clase</a>
            <a href="mis-reservas.php" style="display: block; text-decoration: none; color: #94a3b8; font-size: 0.9rem; text-align: center; padding: 10px; border: 1px solid var(--glass-border); border-radius: 12px; transition: 0.3s;" onmouseover="this.style.borderColor='var(--accent)'" onmouseout="this.style.borderColor='var(--glass-border)'">
                Ver Historial Completo
            </a>
        </div>
    </aside>
</div>

<script>
    // Animación de entrada
    document.querySelectorAll('.turno-item').forEach((el, i) => {
        el.style.opacity = '0';
        el.style.transform = 'translateY(10px)';
        el.style.transition = 'all 0.5s ease';
        setTimeout(() => {
            el.style.opacity = '1';
            el.style.transform = 'translateY(0)';
        }, i * 120);
    });

    // Separar el ID del texto en el buscador antes de hacer Submit
    function prepararEnvio(tallerId) {
        const inputVal = document.getElementById('input_alumno_' + tallerId).value;
        const realId = inputVal.split(' - ')[0]; // Extrae el número de ID antes del guion
        document.getElementById('hidden_alumno_' + tallerId).value = realId;
    }
</script>