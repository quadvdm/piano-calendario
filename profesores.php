<?php
// profesores.php - Interfaz de Reservas Directas con Perfil de Profesor
include_once 'navbar.php';
require_once 'config/database.php';

$db = Database::getInstance();
$user_id = (int)($_SESSION['user_id'] ?? 0);

// 1. OBTENER PROFESORES ACTIVOS 
$profesores = $db->fetchAll("
    SELECT p.*, u.avatar 
    FROM profesores p 
    INNER JOIN usuarios u ON p.id = u.id 
    WHERE p.activo = 1 
    ORDER BY p.nombre
");

// Manejo de mensajes de sesión (Éxito y Error)
$mensaje = $_SESSION['msg_profesores'] ?? $_SESSION['msg'] ?? null;
$error = $_SESSION['error_profesores'] ?? $_SESSION['error'] ?? null;

unset($_SESSION['msg_profesores'], $_SESSION['msg']);
unset($_SESSION['error_profesores'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nuestros Profesores - Anima Music</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
:root {
    --bg-color: #efe4d5;
    --bg-darker: #e3d5c1;
    --glass-bg: rgba(255, 255, 255, 0.5);
    --glass-border: rgba(61, 74, 54, 0.2);
    --text: #3d4a36;
    --muted: #6b7562;
    --text-dim: #6b7562;
    --accent: #9ac26b;
    --accent-glow: rgba(154, 194, 107, 0.4);
    --gradient-primary: linear-gradient(135deg, #4a5741, #3d4a36);
    --radius: 24px;
}

* { box-sizing: border-box; }

body {
    background: 
        radial-gradient(circle at 15% 20%, rgba(154, 194, 107, 0.15) 0%, transparent 45%), 
        radial-gradient(circle at 85% 70%, rgba(212, 184, 149, 0.15) 0%, transparent 45%), 
        linear-gradient(180deg, var(--bg-color), var(--bg-darker)); 
    background-attachment: fixed;
    color: var(--text);
    font-family: 'Inter', sans-serif;
    margin: 0;
    padding-bottom: 40px;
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
.particle:nth-child(5) { top: 50%; left: 5%; animation: floatB 20s infinite linear reverse; }
.particle:nth-child(5)::after { content: '𝄢'; font-size: 60px; }
.particle:nth-child(6) { top: 10%; left: 65%; animation: floatC 19s infinite linear reverse; }
.particle:nth-child(6)::after { content: '♪'; font-size: 30px; }
.particle:nth-child(7) { top: 75%; left: 50%; animation: floatA 24s infinite linear reverse; }
.particle:nth-child(7)::after { content: '♫'; font-size: 40px; }
.particle:nth-child(8) { top: 35%; left: 40%; animation: floatD 17s infinite linear; }
.particle:nth-child(8)::after { content: '♬'; font-size: 50px; }

@keyframes floatA { 0% { transform: translate(0, 0) rotate(0deg); } 33% { transform: translate(40px, -60px) rotate(15deg); } 66% { transform: translate(-20px, -30px) rotate(-10deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
@keyframes floatB { 0% { transform: translate(0, 0) rotate(0deg); } 50% { transform: translate(-50px, -80px) rotate(-20deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
@keyframes floatC { 0% { transform: translate(0, 0) rotate(0deg); } 50% { transform: translate(60px, 50px) rotate(25deg); } 100% { transform: translate(0, 0) rotate(0deg); } }
@keyframes floatD { 0% { transform: translate(0, 0) rotate(0deg); } 33% { transform: translate(-40px, 50px) rotate(-15deg); } 66% { transform: translate(30px, -40px) rotate(10deg); } 100% { transform: translate(0, 0) rotate(0deg); } }

.container { max-width: 1200px; margin: 40px auto; padding: 0 20px; }
.profesores-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(360px, 1fr)); gap: 30px; }

.glass-card { 
    background: var(--glass-bg); 
    backdrop-filter: blur(12px); 
    border: 1px solid var(--glass-border); 
    padding: 30px; 
    border-radius: var(--radius); 
    display: flex; 
    flex-direction: column; 
    transition: transform 0.3s ease, box-shadow 0.3s ease; 
    box-shadow: 0 15px 35px rgba(0,0,0,0.05); 
}
.glass-card:hover { transform: translateY(-8px); box-shadow: 0 25px 50px rgba(0,0,0,0.05); border-color: var(--accent); }

.avatar-wrapper {
    width: 90px; height: 90px; border-radius: 50%;
    margin: 0 auto 20px; padding: 4px;
    background: var(--gradient-primary);
    box-shadow: 0 0 20px rgba(154, 194, 107, 0.2);
}
.avatar-inner {
    width: 100%; height: 100%; border-radius: 50%;
    background: var(--bg-color); display: flex;
    align-items: center; justify-content: center;
    font-size: 2.2rem; font-weight: 900; overflow: hidden;
    color: var(--text);
}
.avatar-inner img { width: 100%; height: 100%; object-fit: cover; }

.profesor-meta { text-align: center; margin-bottom: 25px; border-bottom: 1px solid var(--glass-border); padding-bottom: 20px; }
.contact-info { display: flex; justify-content: center; gap: 15px; font-size: 0.8rem; color: var(--muted); margin: 10px 0; flex-wrap: wrap; font-weight: 500; }
.contact-info i { color: var(--accent); }
.descripcion { font-size: 0.9rem; color: var(--muted); line-height: 1.5; margin: 15px 0; text-align: center; font-style: italic; min-height: 45px; }
.info-label { font-size: 11px; font-weight: 800; color: var(--text); text-transform: uppercase; letter-spacing: 1px; margin-bottom: 15px; display: block; text-align: center; }

.horarios-list { display: flex; flex-direction: column; gap: 12px; max-height: 260px; overflow-y: auto; padding-right: 5px; }
.horarios-list::-webkit-scrollbar { width: 6px; }
.horarios-list::-webkit-scrollbar-track { background: transparent; }
.horarios-list::-webkit-scrollbar-thumb { background: var(--accent); border-radius: 10px; }

.horario-item {
    background: rgba(255,255,255,0.4); border: 1px solid var(--glass-border);
    padding: 14px 16px; border-radius: 16px; display: flex; justify-content: space-between; align-items: center;
    transition: 0.3s ease;
}
.horario-item:hover { background: rgba(255,255,255,0.7); border-color: var(--accent); }

.horario-info strong { font-size: 0.9rem; color: var(--text); }
.meta-clase { font-size: 0.75rem; color: var(--muted); display: flex; align-items: center; gap: 6px; margin-top: 4px; }

.tag { font-size: 9px; padding: 4px 8px; border-radius: 6px; text-transform: uppercase; font-weight: 800; letter-spacing: 0.5px; }
.tag-fijo { background: rgba(154, 194, 107, 0.3); color: var(--text); border: 1px solid rgba(154, 194, 107, 0.5); }
.tag-extra { background: rgba(212, 184, 149, 0.4); color: var(--text); border: 1px solid rgba(212, 184, 149, 0.6); }

.btn-take {
    background: var(--gradient-primary); color: #efe4d5; border: none;
    padding: 10px 18px; border-radius: 12px; font-size: 0.8rem; font-weight: 800;
    cursor: pointer; transition: 0.3s ease; display: flex; align-items: center; gap: 8px;
    box-shadow: 0 5px 15px rgba(61, 74, 54, 0.3);
}
.btn-take:hover { transform: translateY(-2px); box-shadow: 0 10px 25px rgba(61, 74, 54, 0.4); }

.msg-alert { padding: 18px; border-radius: 16px; text-align: center; margin-bottom: 35px; font-weight: 600; backdrop-filter: blur(10px); transition: opacity 0.5s ease; }
.msg-success { background: rgba(154, 194, 107, 0.2); color: var(--text); border: 1px solid rgba(154, 194, 107, 0.4); }
.msg-error { background: rgba(239, 68, 68, 0.15); color: #b91c1c; border: 1px solid rgba(239, 68, 68, 0.3); }

h1, h2, h3, h4, p, span, strong, i, td { color: var(--text) !important; }

[style*="color: #fff"], [style*="color: #cbd5e1"], [style*="color: #94a3b8"], [style*="color: white"] {
    color: var(--text) !important;
}

[style*="background: rgba(0,0,0,0.2)"] {
    background: rgba(255,255,255,0.4) !important;
}
</style>
</head>
<body>
<div class="particles"><div class="particle"></div><div class="particle"></div><div class="particle"></div><div class="particle"></div></div>
<div class="container">

    <?php if($mensaje): ?>
        <div class="msg-alert msg-success"><i class="fas fa-check-circle"></i> <?= $mensaje ?></div>
    <?php endif; ?>
    
    <?php if($error): ?>
        <div class="msg-alert msg-error"><i class="fas fa-exclamation-triangle"></i> <?= $error ?></div>
    <?php endif; ?>

    <div style="text-align: center; margin-bottom: 40px;">
        <h1 style="font-weight: 900; letter-spacing: -1.5px; margin-bottom: 5px; font-size: 2.5rem;">
            Nuestros <span style="color:var(--accent)">Profesores</span>
        </h1>
        <p style="opacity: 0.5; font-size: 0.9rem;">Selecciona un profesor y elige el horario que mejor te quede.</p>
    </div>

    <div class="profesores-grid">
        <?php foreach ($profesores as $p): ?>
            <?php
            // Buscamos horarios disponibles para este profesor (Excluyendo los talleres)
            $horarios = $db->fetchAll("
                SELECT h.*, r.id as reserva_id 
                FROM horarios h 
                LEFT JOIN reservas r ON h.id = r.horario_id AND r.estado != 'cancelada'
                WHERE h.profesor_id = ? 
                  AND h.activo = 1 
                  AND h.tipo_turno IN ('fijo', 'extra') 
                  AND r.id IS NULL
                ORDER BY FIELD(h.dia_semana, 'Lunes','Martes','Miércoles','Jueves','Viernes','Sábado','Domingo'), h.hora
            ", [$p['id']]);
            ?>

            <div class="glass-card">
                <div class="profesor-meta">
                    <div class="avatar-wrapper">
                        <div class="avatar-inner">
                            <?php if(!empty($p['avatar']) && file_exists($p['avatar'])): ?>
                                <img src="<?= $p['avatar'] ?>" alt="<?= htmlspecialchars($p['nombre']) ?>">
                            <?php else: ?>
                                <span style="color: var(--accent)"><?= strtoupper(substr($p['nombre'], 0, 1)) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <h3 style="margin: 0; font-size: 1.25rem; font-weight: 800;"><?= htmlspecialchars($p['nombre']) ?></h3>
                    
                    <p style="color: var(--accent); font-size: 0.8rem; font-weight: 700; margin: 6px 0;">
                        <?= htmlspecialchars($p['especialidad'] ?? 'Instructor') ?> 
                        <span> | <?= htmlspecialchars($p['experiencia'] ?? 'Exp. Pro') ?> de experiencia</span>
                    </p>

                    <div class="contact-info">
                        <?php if(!empty($p['email'])): ?>
                            <span><i class="fas fa-envelope"></i> <?= htmlspecialchars($p['email']) ?></span>
                        <?php endif; ?>
                        <?php if(!empty($p['telefono'])): ?>
                            <span><i class="fas fa-phone"></i> <?= htmlspecialchars($p['telefono']) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if(!empty($p['descripcion'])): ?>
                        <p class="descripcion">"<?= htmlspecialchars($p['descripcion']) ?>"</p>
                    <?php endif; ?>
                </div>

                <span class="info-label">Clases Disponibles</span>

                <div class="horarios-list">
                    <?php if(empty($horarios)): ?>
                        <p style="text-align:center; opacity:0.3; font-size:0.75rem; padding: 20px;">Sin turnos libres actualmente.</p>
                    <?php else: ?>
                        <?php foreach($horarios as $h): 
                            $fecha_formateada = $h['fecha_especifica'] ? date('d/m', strtotime($h['fecha_especifica'])) : '';
                            // Si el usuario logueado es el mismo profesor, no puede reservarse a sí mismo
                            $es_mi_clase = ($user_id > 0 && (int)$p['id'] === $user_id);
                            $listaInstrumentos = array_map('trim', explode(',', $h['instrumento']));
                        ?>
                            <div class="horario-item">
    <div class="horario-info">
        <strong>
            <?= $h['dia_semana'] ?> <?= $fecha_formateada ?>
            <span style="color: var(--accent); margin-left: 4px;"><?= substr($h['hora'],0,5) ?></span>
        </strong>
        <div class="meta-clase">
            <span class="tag <?= ($h['tipo_turno'] == 'fijo') ? 'tag-fijo' : 'tag-extra' ?>">
                <?= $h['tipo_turno'] ?>
            </span>
            <span><i class="far fa-clock"></i> <?= $h['duracion_minutos'] ?> min</span>
        </div>
        <!-- Visualización rápida de instrumentos disponibles -->
        <div style="margin-top: 5px;">
            <?php foreach($listaInstrumentos as $inst): ?>
                <span style="font-size: 8px; background: rgba(0,0,0,0.05); padding: 2px 5px; border-radius: 4px;"><?= strtoupper($inst) ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($es_mi_clase): ?>
        <span style="font-size: 9px; color: var(--accent); font-weight: 800; text-transform: uppercase; opacity: 0.6;">
            Tu horario
        </span>
    <?php else: ?>
        <form action="procesar.php" method="POST" style="margin:0; width: 140px;">
            <input type="hidden" name="horario_id" value="<?= $h['id'] ?>">
            <input type="hidden" name="fecha_seleccionada" value="<?= $h['fecha_especifica'] ?>">
            <input type="hidden" name="tipo_turno_elegido" value="<?= $h['tipo_turno'] ?>">
            <input type="hidden" name="from" value="profesores.php">
            
            <!-- Selector de instrumento -->
            <select name="instrumento_elegido" required style="width: 100%; margin-bottom: 5px; padding: 4px; border-radius: 8px; border: 1px solid var(--glass-border); font-size: 10px; background: rgba(255,255,255,0.7);">
                <option value="">¿Instrumento?</option>
                <?php foreach($listaInstrumentos as $inst): ?>
                    <option value="<?= htmlspecialchars($inst) ?>"><?= htmlspecialchars($inst) ?></option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn-take" style="width: 100%; justify-content: center;" onclick="return confirm('¿Confirmar reserva con <?= addslashes($p['nombre']) ?>?')">
                Reservar <i class="fas fa-plus"></i>
            </button>
        </form>
    <?php endif; ?>
</div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
// Script corregido para que desvanezca CUALQUIER mensaje (Error o Éxito) a los 2 segundos
setTimeout(() => {
    const alerts = document.querySelectorAll('.msg-alert');
    alerts.forEach(alert => {
        alert.style.opacity = '0';
        setTimeout(() => alert.style.display = 'none', 500); // 500ms después de que se hace invisible, se quita del espacio
    });
}, 2000);
</script>
</body>
</html>