<?php
require_once 'calendario_logic.php'; 

$db = Database::getInstance();
$user_id = $_SESSION['user_id'] ?? 0;

if ($user_id <= 0) { header('Location: login.php'); exit; }


$sql = "SELECT u.*, p.nombre AS nombre_profesor, p.email AS email_profesor, p.descripcion, p.clases_dictadas 
        FROM usuarios u 
        LEFT JOIN profesores p ON u.id = p.id 
        WHERE u.id = ?";
$res = $db->fetchAll($sql, [$user_id]);
$usuario_actual = $res[0] ?? [];

$rol_db = $usuario_actual['rol'] ?? 'alumno';
$rol_display = ($rol_db === 'profesor' || $rol_db === 'admin-profesor') ? 'profesor' : $rol_db;
$es_profe = ($rol_display === 'profesor');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['actualizar_perfil'])) {
    $nuevo_nombre = $_POST['nombre'] ?? $usuario_actual['nombre'];
    $nuevo_apellido = $_POST['apellido'] ?? $usuario_actual['apellido'];
    $nuevo_tel = $_POST['telefono'] ?? '';
    $avatar_path = $usuario_actual['avatar'] ?? null;

    if (!empty($_FILES['avatar']['name'])) {
        $max_size = 5 * 1024 * 1024; // 5 MB en bytes

        // 1. Validar el peso
        if ($_FILES['avatar']['size'] > $max_size) {
            header("Location: perfil.php?error=size");
            exit;
        }

        // 2. Validar que realmente sea una imagen 
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $_FILES['avatar']['tmp_name']);
        finfo_close($finfo);
        
        // La extensión se decide por el tipo real del archivo, nunca por el nombre que envía el usuario
        $permitidos = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($permitidos[$mime_type])) {
            header("Location: perfil.php?error=type");
            exit;
        }

        // 3. Subir la imagen si todo está correcto
        $dir = "uploads/avatars/";
        if (!is_dir($dir)) mkdir($dir, 0755, true);

        $ext = $permitidos[$mime_type];
        $nombre_archivo = "user_" . $user_id . "_" . time() . "." . $ext;
        $ruta_final = $dir . $nombre_archivo;

        if (move_uploaded_file($_FILES['avatar']['tmp_name'], $ruta_final)) {
            if (!empty($usuario_actual['avatar']) && file_exists($usuario_actual['avatar'])) {
                unlink($usuario_actual['avatar']);
            }
            $avatar_path = $ruta_final;
        }
    }

    $sqlU = "UPDATE usuarios SET nombre = ?, apellido = ?, telefono = ?, avatar = ? WHERE id = ?";
    $db->query($sqlU, [$nuevo_nombre, $nuevo_apellido, $nuevo_tel, $avatar_path, $user_id]);

    if ($es_profe) {
        $nombre_publico = trim((string)($_POST['nombre_publico'] ?? $usuario_actual['nombre_profesor']));
        $email_alt = $_POST['email_profesor'] ?? '';
        $desc = $_POST['descripcion'] ?? '';

        $sqlP = "UPDATE profesores SET nombre = ?, telefono = ?, email = ?, descripcion = ? WHERE id = ?";
        $db->query($sqlP, [$nombre_publico, $nuevo_tel, $email_alt, $desc, $user_id]);
    }

    header("Location: perfil.php?success=1");
    exit;
}

include_once 'navbar.php';

$asistidas = (int)($usuario_actual['clases_asistidas'] ?? 0);
$dictadas  = (int)($usuario_actual['clases_dictadas'] ?? 0);

$sql_activas = "SELECT COUNT(*) as total FROM reservas WHERE usuario_id = ? AND estado IN ('confirmada', 'pendiente')";
$res_activas = $db->fetchAll($sql_activas, [$user_id]);
$total_activas = (int)($res_activas[0]['total'] ?? 0);

$mensaje_exito = isset($_GET['success']) ? "¡Perfil actualizado con éxito!" : null;

$mensaje_error = null;
if (isset($_GET['error'])) {
    if ($_GET['error'] === 'size') $mensaje_error = "Error: La imagen supera el límite de 5MB.";
    if ($_GET['error'] === 'type') $mensaje_error = "Error: Formato no válido. Solo se permiten JPG, PNG o WEBP.";
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi Perfil - Anima</title>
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
    padding-bottom: 50px;
    min-height: 100vh;
}

.particles { position: fixed; width: 100%; height: 100%; top: 0; left: 0; z-index: -1; pointer-events: none; overflow: hidden; }
.particle { position: absolute; color: #6b8f47; opacity: 0.3; user-select: none; display: flex; align-items: center; justify-content: center; filter: drop-shadow(0 4px 8px rgba(0,0,0,0.05)); }

.particle:nth-child(1) { top: 20%; left: 10%; animation: float 18s infinite linear; }
.particle:nth-child(2) { top: 60%; left: 85%; animation: float 22s infinite linear reverse; }
.particle:nth-child(3) { top: 80%; left: 15%; animation: float 15s infinite linear; }
.particle:nth-child(4) { top: 30%; left: 90%; animation: float 25s infinite linear reverse; }
@keyframes float { 0%, 100% { transform: translateY(0) translateX(0); } 50% { transform: translateY(-15px) translateX(15px); } }

.container { max-width: 800px; margin: 40px auto; padding: 0 20px; box-sizing: border-box; }

.glass-card { 
    background: var(--glass-bg); 
    backdrop-filter: blur(12px); 
    border: 1px solid var(--glass-border); 
    border-radius: var(--radius); 
    padding: 35px; 
    position: relative; 
    box-shadow: 0 15px 35px rgba(0,0,0,0.05), 0 0 20px rgba(154, 194, 107, 0.1);
}

.profile-stats-grid {
    display: grid;
    grid-template-columns: 1fr 140px 1fr;
    align-items: center;
    gap: 15px;
    margin-bottom: 30px;
}

.stat-box { text-align: center; }
.stat-number { display: block; font-size: clamp(1.5rem, 5vw, 2.2rem); font-weight: 900; color: var(--text); line-height: 1; }
.stat-label { font-size: 10px; font-weight: 800; color: var(--text); text-transform: uppercase; letter-spacing: 1px; margin-top: 8px; display: block; }

.avatar-wrapper { 
    width: clamp(100px, 25vw, 130px); height: clamp(100px, 25vw, 130px); 
    border-radius: 50%; margin: 0 auto; 
    padding: 4px; background: var(--gradient-primary); 
    position: relative; cursor: pointer; display: block;
    box-shadow: 0 0 20px rgba(61, 74, 54, 0.2);
    transition: transform 0.3s ease;
}
.avatar-wrapper:hover { transform: scale(1.05); }

.avatar-inner { width: 100%; height: 100%; border-radius: 50%; background: var(--bg-color); display: flex; align-items: center; justify-content: center; font-size: 2.5rem; overflow: hidden; color: var(--text); font-weight: 900;}
.avatar-inner img { width: 100%; height: 100%; object-fit: cover; }

.upload-hint { position: absolute; bottom: 2px; right: 2px; background: var(--gradient-primary); width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.8rem; border: 2px solid var(--bg-color); color: #efe4d5; box-shadow: 0 2px 10px rgba(0,0,0,0.1); transition: transform 0.3s ease;}
.avatar-wrapper:hover .upload-hint { transform: scale(1.1) rotate(5deg); }

.form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
.full-width { grid-column: span 2; }

.form-label { font-size: 11px; font-weight: 800; color: var(--text); text-transform: uppercase; letter-spacing: 1px; margin-bottom: 8px; display: block; margin-top: 15px; }

.input-dark { 
    width: 100%; background: rgba(255, 255, 255, 0.7); border: 1px solid var(--glass-border); 
    padding: 14px 16px; border-radius: 14px; color: var(--text); font-size: 14px; outline: none; transition: 0.3s; font-family: inherit; 
}
.input-dark:focus { border-color: var(--accent); background: rgba(255, 255, 255, 1); box-shadow: 0 0 10px rgba(154, 194, 107, 0.3); }
.input-readonly { background: rgba(255,255,255,0.3); color: var(--muted); cursor: not-allowed; border-color: transparent; }

.level-badge { display: inline-block; padding: 6px 14px; border-radius: 20px; font-size: 10px; font-weight: 800; text-transform: uppercase; background: rgba(154, 194, 107, 0.3); color: var(--text); border: 1px solid rgba(154, 194, 107, 0.5); margin-bottom: 5px; letter-spacing: 0.5px; }

.btn-glow { background: var(--gradient-primary); color: #efe4d5; border: none; padding: 16px; border-radius: 14px; font-weight: 800; cursor: pointer; width: 100%; text-transform: uppercase; transition: 0.3s; font-size: 13px; letter-spacing: 1px; box-shadow: 0 6px 15px rgba(61, 74, 54, 0.3); }
.btn-glow:hover { transform: translateY(-3px); box-shadow: 0 10px 25px rgba(61, 74, 54, 0.4); }

@media (max-width: 600px) {
    .container { margin: 20px auto; padding: 0 15px; }
    .glass-card { padding: 25px 20px; border-radius: 20px; }
    .profile-stats-grid { grid-template-columns: 1fr 110px 1fr; gap: 5px; margin-bottom: 20px;}
    .form-grid { grid-template-columns: 1fr; gap: 10px; }
    .full-width, .mobile-full { grid-column: span 1; }
    .stat-number { font-size: 1.4rem; }
    .stat-label { font-size: 8px; }
}

[style*="color: #fff"], [style*="color: white"], [style*="color: #cbd5e1"] {
    color: var(--text) !important;
}

[style*="background: rgba(0,0,0"], [style*="background: rgba(0, 0, 0"] {
    background: rgba(255, 255, 255, 0.6) !important;
}
</style>
</head>
<body>
<div class="particles"><div class="particle"></div><div class="particle"></div><div class="particle"></div><div class="particle"></div></div>
<div class="container">
    <?php if($mensaje_exito): ?>
        <div style="background:rgba(16,185,129,0.2); color:#10b981; padding:15px; border-radius:12px; margin-bottom:20px; text-align:center; border:1px solid #10b981; font-size: 14px;">
            <?= $mensaje_exito ?>
        </div>
    <?php endif; ?>

    <?php if($mensaje_error): ?>
        <div style="background:rgba(239,68,68,0.2); color:#ef4444; padding:15px; border-radius:12px; margin-bottom:20px; text-align:center; border:1px solid #ef4444; font-size: 14px;">
            <?= $mensaje_error ?>
        </div>
    <?php endif; ?>

    <div class="glass-card">
        <form id="perfilForm" method="POST" enctype="multipart/form-data">
            
            <div class="profile-stats-grid">
                <div class="stat-box">
                    <?php if($asistidas > 0): ?>
                        <span class="stat-number"><?= $asistidas ?></span>
                        <span class="stat-label">Clases asistidas</span>
                    <?php endif; ?>
                </div>

                <div style="text-align: center;">
                    <label for="avatar_input" class="avatar-wrapper">
                        <div class="avatar-inner" id="avatar_preview">
                            <?php if(!empty($usuario_actual['avatar'])): ?>
                                <img src="<?= $usuario_actual['avatar'] ?>">
                            <?php else: ?>
                                <?= strtoupper(substr($usuario_actual['nombre'], 0, 1)) ?>
                            <?php endif; ?>
                        </div>
                        <div class="upload-hint"><i class="fas fa-camera"></i></div>
                    </label>
                    <input type="file" name="avatar" id="avatar_input" hidden accept="image/*">
                </div>

                <div class="stat-box">
                    <?php if($es_profe && $dictadas > 0): ?>
                        <span class="stat-number"><?= $dictadas ?></span>
                        <span class="stat-label">Clases dictadas</span>
                    <?php elseif($total_activas > 0): ?>
                        <span class="stat-number"><?= $total_activas ?></span>
                        <span class="stat-label">Reservas activas</span>
                    <?php endif; ?>
                </div>
            </div>

            <div style="text-align: center; margin-bottom: 25px;">
                <h2 style="margin: 0; font-weight: 900; letter-spacing: -0.5px; font-size: 1.5rem;">
                    <?= h($usuario_actual['nombre'] . ' ' . $usuario_actual['apellido']) ?>
                </h2>
                <div style="margin-top: 8px;">
                    <span class="level-badge"><?= h($usuario_actual['nivel'] ?? 'Nivel 1') ?></span>
                    <span class="level-badge" style="background:rgba(255,255,255,0.05); color:#94a3b8; margin-left:5px;">
                        <?= strtoupper($rol_display) ?>
                    </span>
                </div>
            </div>

            <div class="form-grid">
                <div class="full-width">
                    <label class="form-label">Gmail Principal</label>
                    <input type="text" class="input-dark input-readonly" value="<?= h($usuario_actual['email']) ?>" readonly>
                </div>

                <div class="mobile-full">
                    <label class="form-label">Nombre</label>
                    <input type="text" name="nombre" class="input-dark detect-change" value="<?= h($usuario_actual['nombre']) ?>" required>
                </div>
                <div class="mobile-full">
                    <label class="form-label">Apellido</label>
                    <input type="text" name="apellido" class="input-dark detect-change" value="<?= h($usuario_actual['apellido']) ?>">
                </div>

                <div class="<?= $es_profe ? 'mobile-full' : 'full-width' ?>">
                    <label class="form-label">Teléfono</label>
                    <input type="text" name="telefono" class="input-dark detect-change" value="<?= h($usuario_actual['telefono']) ?>">
                </div>

                <?php if($es_profe): ?>
                    <div class="full-width">
                        <label class="form-label">Nombre Público (Como te ven los alumnos)</label>
                        <input type="text" name="nombre_publico" class="input-dark detect-change" value="<?= h($usuario_actual['nombre_profesor'] ?? '') ?>" placeholder="Ej: Profe Juan, o Juan Pérez">
                    </div>
                    
                    <div class="mobile-full">
                        <label class="form-label">Email Público</label>
                        <input type="email" name="email_profesor" class="input-dark detect-change" value="<?= h($usuario_actual['email_profesor'] ?? '') ?>">
                    </div>
                    <div class="full-width">
                        <label class="form-label">Descripción Académica</label>
                        <textarea name="descripcion" class="input-dark detect-change" rows="3"><?= h($usuario_actual['descripcion'] ?? '') ?></textarea>
                    </div>
                <?php endif; ?>
            </div>

            <div id="action-buttons" style="display: none; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 30px;">
                <button type="button" id="btn-cancelar" class="btn-glow">
                    Cancelar
                </button>
                <button type="submit" name="actualizar_perfil" class="btn-glow">
                    Guardar Cambios
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    const form = document.getElementById('perfilForm');
    const actionButtons = document.getElementById('action-buttons');
    const btnCancelar = document.getElementById('btn-cancelar');
    const avatarInput = document.getElementById('avatar_input');
    const avatarPreview = document.getElementById('avatar_preview');
    
    const initialValues = {};
    const inputs = form.querySelectorAll('.detect-change');
    const initialAvatarHTML = avatarPreview.innerHTML;

    inputs.forEach(input => {
        initialValues[input.name] = input.value;
        input.addEventListener('input', checkChanges);
    });

    avatarInput.onchange = function (evt) {
        const [file] = this.files;
        if (file) {
            if (file.size > 5 * 1024 * 1024) {
                alert("La imagen pesa más de 5MB. Por favor, selecciona una más ligera.");
                this.value = ""; 
                return; 
            }
            
            avatarPreview.innerHTML = `<img src="${URL.createObjectURL(file)}">`;
            checkChanges();
        }
    };

    function checkChanges() {
        let hasChanged = false;
        inputs.forEach(input => {
            if (input.value !== initialValues[input.name]) hasChanged = true;
        });
        if (avatarInput.files.length > 0) hasChanged = true;
        
        actionButtons.style.display = hasChanged ? 'grid' : 'none';
    }

    btnCancelar.addEventListener('click', () => {
        inputs.forEach(input => { input.value = initialValues[input.name]; });
        avatarInput.value = ""; 
        avatarPreview.innerHTML = initialAvatarHTML;
        checkChanges();
    });
</script>
</body>
</html>