<?php
// notificaciones.php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
session_start();

$db = Database::getInstance();
$conn = $db->getConnection();
$user_id = (int)($_SESSION['user_id'] ?? 0);
if ($user_id <= 0) {
    header('Location: login.php');
    exit;
}

// 1. MARCAR TODAS COMO LEÍDAS AL ENTRAR
$conn->query("UPDATE notificaciones SET leido = 1 WHERE usuario_id = $user_id AND leido = 0");

// 2. LÓGICA DE PAGINACIÓN
$resultados_por_pagina = 10; 
$pagina_actual = isset($_GET['pagina']) ? (int)($_GET['pagina']) : 1;
if ($pagina_actual < 1) $pagina_actual = 1;
$offset = ($pagina_actual - 1) * $resultados_por_pagina;

// Obtener el total exacto de notificaciones de este usuario
$queryCount = "SELECT COUNT(*) as total FROM notificaciones WHERE usuario_id = ?";
$stmtCount = $conn->prepare($queryCount);
$stmtCount->bind_param("i", $user_id);
$stmtCount->execute();
$total_registros = $stmtCount->get_result()->fetch_assoc()['total'] ?? 0;
$total_paginas = ceil($total_registros / $resultados_por_pagina);
$stmtCount->close();

// 3. OBTENER NOTIFICACIONES 
$query = "SELECT * FROM notificaciones WHERE usuario_id = ? ORDER BY creado_en DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($query);
$stmt->bind_param("iii", $user_id, $resultados_por_pagina, $offset);
$stmt->execute();
$notificaciones = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mis Notificaciones | Anima Music</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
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
    padding: 0;
    min-height: 100vh;
}

.particles { position: fixed; width: 100%; height: 100%; top: 0; left: 0; z-index: -1; pointer-events: none; overflow: hidden; }
.particle { position: absolute; color: #6b8f47; opacity: 0.3; user-select: none; display: flex; align-items: center; justify-content: center; filter: drop-shadow(0 4px 8px rgba(0,0,0,0.05)); }

.particle:nth-child(1) { top: 20%; left: 10%; animation: float 15s infinite linear; }
.particle:nth-child(2) { top: 60%; left: 85%; animation: float 18s infinite linear reverse; }
.particle:nth-child(3) { top: 80%; left: 15%; animation: float 12s infinite linear; }
.particle:nth-child(4) { top: 30%; left: 90%; animation: float 20s infinite linear reverse; }
@keyframes float { 0%, 100% { transform: translateY(0) translateX(0); } 50% { transform: translateY(-20px) translateX(20px); } }

.container { max-width: 750px; margin: 40px auto; padding: 20px; box-sizing: border-box; }

.header-section { display: flex; align-items: center; justify-content: space-between; margin-bottom: 35px; }

h2 { font-weight: 800; letter-spacing: -0.5px; display: flex; align-items: center; gap: 12px; margin: 0; font-size: 1.8rem; color: var(--text); }
h2 i { color: var(--accent); }

.notif-list { display: flex; flex-direction: column; gap: 15px; }

.notif-item {
    background: rgba(255, 255, 255, 0.6);
    backdrop-filter: blur(15px);
    border: 1px solid var(--glass-border);
    padding: 20px;
    border-radius: 20px;
    display: flex;
    gap: 18px;
    transition: transform 0.3s ease, box-shadow 0.3s ease, border-color 0.3s ease;
    text-decoration: none;
    color: var(--text);
    box-shadow: 0 10px 30px rgba(0,0,0,0.05);
}

.notif-item:hover {
    background: rgba(255, 255, 255, 0.8);
    border-color: var(--accent);
    transform: translateY(-4px);
    box-shadow: 0 15px 40px rgba(0,0,0,0.08);
}

.notif-icon {
    width: 45px; height: 45px; border-radius: 14px;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; font-size: 1.1rem;
}

.notif-info { background: rgba(59, 130, 246, 0.1); color: #1e40af; border: 1px solid rgba(59, 130, 246, 0.2); }
.notif-success { background: rgba(22, 101, 52, 0.1); color: #166534; border: 1px solid rgba(22, 101, 52, 0.2); }
.notif-warning { background: rgba(180, 83, 9, 0.1); color: #92400e; border: 1px solid rgba(180, 83, 9, 0.2); }
.notif-danger { background: rgba(185, 28, 28, 0.1); color: #991b1b; border: 1px solid rgba(185, 28, 28, 0.2); }

.notif-content { flex-grow: 1; display: flex; flex-direction: column; justify-content: center; }
.notif-message { font-size: 0.95rem; line-height: 1.5; margin-bottom: 6px; color: var(--text); }
.notif-time { font-size: 0.75rem; color: var(--muted); font-weight: 600; letter-spacing: 0.5px; text-transform: uppercase; }

.empty-state {
    text-align: center; padding: 60px 20px; background: var(--glass-bg);
    border-radius: var(--radius); border: 1px solid var(--glass-border);
    backdrop-filter: blur(10px); box-shadow: 0 15px 35px rgba(0,0,0,0.05);
}
.empty-state i { font-size: 3rem; color: var(--muted); margin-bottom: 15px; }

.btn-back {
    display: inline-flex; align-items: center; gap: 8px; color: var(--text);
    text-decoration: none; font-size: 0.9rem; font-weight: 600; transition: 0.3s;
    padding: 8px 16px; border-radius: 12px; background: rgba(255, 255, 255, 0.5);
    border: 1px solid var(--glass-border);
}
.btn-back:hover { background: rgba(255, 255, 255, 0.8); border-color: var(--accent); transform: translateX(-3px); }

.pagination { display: flex; justify-content: center; align-items: center; gap: 15px; margin-top: 40px; padding-top: 25px; border-top: 1px solid var(--glass-border); }
.btn-pag {
    display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px;
    background: rgba(255, 255, 255, 0.5); border: 1px solid var(--glass-border);
    border-radius: 14px; color: var(--text); text-decoration: none; transition: 0.3s;
}
.btn-pag:hover:not(.disabled) { background: var(--accent); color: #fff; transform: translateY(-2px); }
.btn-pag.disabled { opacity: 0.3; cursor: not-allowed; background: transparent; }

.pag-info { font-size: 0.85rem; color: var(--muted); font-weight: 600; letter-spacing: 1px; }

@media (max-width: 768px) {
    .notif-item { padding: 15px; flex-direction: column; gap: 12px; }
    .notif-icon { width: 35px; height: 35px; font-size: 0.9rem; }
}

[style*="color: #fff"], [style*="color: #cbd5e1"], [style*="color: #f8fafc"], [style*="color: white"] {
    color: var(--text) !important;
}

[style*="background: rgba(0,0,0"] {
    background: rgba(255,255,255,0.4) !important;
}
</style>
</head>
<body>
<div class="particles"><div class="particle"></div><div class="particle"></div><div class="particle"></div><div class="particle"></div></div>
    <?php include __DIR__ . '/navbar.php'; ?>

    <div class="container">
        <div class="header-section">
            <h2><i class="fas fa-bell"></i> Notificaciones</h2>
        </div>

        <div class="notif-list">
            <?php if ($notificaciones->num_rows > 0): ?>
                <?php while ($n = $notificaciones->fetch_assoc()): 
                    $icon = 'info-circle';
                    if($n['tipo'] == 'success') $icon = 'check-circle';
                    if($n['tipo'] == 'warning') $icon = 'exclamation-triangle';
                    if($n['tipo'] == 'danger') $icon = 'times-circle';
                ?>
                    <a href="<?= $n['link'] ?? '#' ?>" class="notif-item">
                        <div class="notif-icon notif-<?= $n['tipo'] ?>">
                            <i class="fas fa-<?= $icon ?>"></i>
                        </div>
                        <div class="notif-content">
                            <div class="notif-message"><?= htmlspecialchars($n['mensaje']) ?></div>
                            <div class="notif-time">
                                <i class="far fa-clock"></i> 
                                <?= date('d/m/y — H:i', strtotime($n['creado_en'])) ?>
                            </div>
                        </div>
                    </a>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-bell-slash" style="font-size: 2rem; margin-bottom: 15px; opacity: 0.5;"></i>
                    <p>No tienes notificaciones por el momento.</p>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($total_paginas > 1): ?>
        <div class="pagination">
            <a href="?pagina=<?= $pagina_actual - 1 ?>" class="btn-pag <?= ($pagina_actual <= 1) ? 'disabled' : '' ?>">
                <i class="fas fa-chevron-left"></i>
            </a>

            <span class="pag-info">
                Página <strong style="color: #fff;"><?= $pagina_actual ?></strong> de <?= $total_paginas ?>
            </span>

            <a href="?pagina=<?= $pagina_actual + 1 ?>" class="btn-pag <?= ($pagina_actual >= $total_paginas) ? 'disabled' : '' ?>">
                <i class="fas fa-chevron-right"></i>
            </a>
        </div>
        <?php endif; ?>

    </div>

</body>
</html>