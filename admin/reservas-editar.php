<?php
// admin/reservas-editar.php — EDITAR RESERVA (Admin)
declare(strict_types=1);
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/auth.php';
require_admin();
require_once __DIR__ . '/header.php';

$db = Database::getInstance();
$conn = $db->getConnection();

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$error = '';
$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    header('Location: reservas.php?err=' . urlencode('ID inválido'));
    exit;
}

// 1. CARGAR DATOS BASE
$query_base = "SELECT h.*, p.nombre AS profesor_nombre, r.fecha as fecha_reserva, r.estado as estado_reserva, r.observaciones as observaciones_reserva, r.instrumento_reserva 
               FROM reservas r 
               JOIN horarios h ON r.horario_id = h.id 
               LEFT JOIN profesores p ON h.profesor_id = p.id 
               WHERE r.id = ? LIMIT 1";
$st_base = $conn->prepare($query_base);
$st_base->bind_param('i', $id);
$st_base->execute();
$horario_data = $st_base->get_result()->fetch_assoc();

if (!$horario_data) {
    header('Location: reservas.php?err=' . urlencode('Reserva/Horario no encontrado'));
    exit;
}

$horario_id = (int)$horario_data['id'];
$es_taller = ($horario_data['tipo_turno'] === 'taller');
$fecha_clase = $horario_data['fecha_reserva'];
$profesor_id_actual = (int)$horario_data['profesor_id'];

// 2. OBTENER INSTRUMENTOS DEL HORARIO Y SEPARARLOS INDIVIDUALMENTE SI TIENEN COMAS
$instrumentos_raw = $horario_data['instrumento'] ?? '';
$lista_instrumentos = [];
if (!empty($instrumentos_raw)) {
    $tokens = explode(',', $instrumentos_raw);
    foreach ($tokens as $token) {
        $t_limpio = trim($token);
        if ($t_limpio !== '') {
            $lista_instrumentos[] = $t_limpio;
        }
    }
}
$lista_instrumentos = array_unique($lista_instrumentos);

// 3. OBTENER ALUMNOS ACTUALES
$query_alumnos = "SELECT r.id as reserva_id, r.usuario_id, r.suscripcion_id, u.nombre, u.apellido, u.rol 
                  FROM reservas r 
                  JOIN usuarios u ON r.usuario_id = u.id 
                  WHERE r.horario_id = ? AND r.fecha = ?";
$st_alumnos = $conn->prepare($query_alumnos);
$st_alumnos->bind_param('is', $horario_id, $fecha_clase);
$st_alumnos->execute();
$alumnos_db = $st_alumnos->get_result()->fetch_all(MYSQLI_ASSOC);

$alumnos_actuales_ids = array_column($alumnos_db, 'usuario_id');
$reservas_actuales_map = [];
foreach($alumnos_db as $a) {
    $reservas_actuales_map[(int)$a['usuario_id']] = ['reserva_id' => (int)$a['reserva_id'], 'suscripcion_id' => $a['suscripcion_id']];
}

// 4. OBTENER TODOS LOS USUARIOS ACTIVOS
$resUsuarios = $conn->query("SELECT id, nombre, apellido, rol FROM usuarios WHERE activo=1 AND id != $profesor_id_actual ORDER BY apellido ASC");
$usuarios_lista = $resUsuarios->fetch_all(MYSQLI_ASSOC);

// 5. PROCESAR GUARDADO
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nuevo_estado = (string)($_POST['estado'] ?? 'confirmada');
    $observaciones = trim((string)($_POST['descripcion'] ?? ''));
    $nuevo_instrumento = trim((string)($_POST['instrumento_reserva'] ?? ''));
    $usuarios_seleccionados = array_unique(array_map('intval', $_POST['usuarios_ids'] ?? []));
    $nueva_capacidad = (int)($_POST['capacidad'] ?? $horario_data['capacidad']);

    $conn->begin_transaction();
    try {
        if (empty($usuarios_seleccionados)) throw new Exception('La clase no puede quedar vacía.');
        if (!$es_taller && count($usuarios_seleccionados) > 1) throw new Exception('Turno individual: solo 1 alumno.');
        if (empty($nuevo_instrumento)) throw new Exception('Debe seleccionar un instrumento.');

        $h_inicio = $horario_data['hora'];
        $h_fin = date('H:i:s', strtotime($h_inicio . " + {$horario_data['duracion_minutos']} minutes"));

        // ELIMINAR LOS QUE YA NO ESTÁN
        $eliminados = array_diff($alumnos_actuales_ids, $usuarios_seleccionados);
        foreach ($eliminados as $u_id) {
            $r_id = $reservas_actuales_map[$u_id]['reserva_id'];
            $conn->query("DELETE FROM reservas WHERE id = $r_id");
            $conn->query("UPDATE usuarios SET total_reservas = GREATEST(0, total_reservas - 1) WHERE id = $u_id");
        }

        // PROCESAR NUEVOS Y MANTENIDOS
        foreach ($usuarios_seleccionados as $u_id) {
            if (!in_array($u_id, $alumnos_actuales_ids)) {
                // VALIDAR SOLAPE
                $sql_sol = "SELECT r.id FROM reservas r JOIN horarios h ON r.horario_id = h.id WHERE r.usuario_id = ? AND r.fecha = ? AND r.estado IN ('confirmada', 'pendiente') AND ((h.hora < ? AND ADDTIME(h.hora, SEC_TO_TIME(h.duracion_minutos * 60)) > ?) OR (? < ADDTIME(h.hora, SEC_TO_TIME(h.duracion_minutos * 60)) AND ? >= h.hora))";
                $st_s = $conn->prepare($sql_sol);
                $st_s->bind_param('isssss', $u_id, $fecha_clase, $h_fin, $h_inicio, $h_inicio, $h_fin);
                $st_s->execute();
                if ($st_s->get_result()->num_rows > 0) throw new Exception("ID $u_id ya tiene clase en este horario.");

                // INSERTAR
                $ins = $conn->prepare("INSERT INTO reservas (usuario_id, horario_id, fecha, estado, observaciones, instrumento_reserva) VALUES (?, ?, ?, ?, ?, ?)");
                $ins->bind_param('iissss', $u_id, $horario_id, $fecha_clase, $nuevo_estado, $observaciones, $nuevo_instrumento);
                $ins->execute();
            } else {
                // ACTUALIZAR EXISTENTE
                $r_id = $reservas_actuales_map[$u_id]['reserva_id'];
                $st_upd = $conn->prepare("UPDATE reservas SET estado = ?, observaciones = ?, instrumento_reserva = ? WHERE id = ?");
                $st_upd->bind_param('sssi', $nuevo_estado, $observaciones, $nuevo_instrumento, $r_id);
                $st_upd->execute();
            }
        }

        $conn->query("UPDATE horarios SET capacidad = $nueva_capacidad, reservas_actuales = ".count($usuarios_seleccionados)." WHERE id = $horario_id");
        $conn->commit();
        echo "<script>window.location.href='reservas.php?ok=1';</script>";
        exit;
    } catch (Exception $e) { $conn->rollback(); $error = $e->getMessage(); }
}

// Limpiar la descripción si trae un '0' residual de la base de datos
$obs_actual = $horario_data['observaciones_reserva'];
$obs_limpia = ($obs_actual === '0' || $obs_actual === 0 || $obs_actual === null) ? '' : (string)$obs_actual;
?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<style>
    :root { --card:#1f2937; --bg:#0f172a; --muted:#9ca3af; --border:rgba(255,255,255,0.08); --pri:#4f46e5; }
    .container-edit { max-width: 700px; margin: 40px auto; padding: 0 20px; font-family: 'Inter', sans-serif; }
    .info-card { background: linear-gradient(165deg, #1e293b 0%, #0f172a 100%); border: 1px solid var(--border); border-radius: 24px; padding: 30px; margin-bottom: 25px; }
    .form-edit { background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 24px; padding: 35px; color: #fff; }
    .field-group { margin-bottom: 25px; }
    label { display: block; font-size: 11px; font-weight: 800; color: #64748b; text-transform: uppercase; margin-bottom: 10px; }
    select, input, textarea { width: 100%; padding: 16px; border-radius: 14px; background: #0f172a; border: 1px solid var(--border); color: #fff; outline: none; }
    
    .alumnos-lista-visual { display: flex; flex-direction: column; gap: 8px; margin-top: 15px; }
    .alumno-item { background: rgba(79, 70, 229, 0.1); border: 1px solid rgba(79, 70, 229, 0.3); padding: 12px 16px; border-radius: 12px; display: flex; justify-content: space-between; align-items: center; animation: fadeIn 0.3s ease; }
    .alumno-item span { font-size: 14px; font-weight: 600; color: #e2e8f0; }
    .btn-remove { background: rgba(239, 68, 68, 0.2); color: #f87171; border: none; width: 28px; height: 28px; border-radius: 8px; cursor: pointer; font-weight: bold; transition: 0.2s; }
    .btn-remove:hover { background: #ef4444; color: #fff; }

    .select2-container--default .select2-selection--single { background-color: #0f172a !important; border: 1px solid var(--border) !important; border-radius: 14px !important; height: 54px !important; display: flex; align-items: center; }
    .select2-container--default .select2-selection--single .select2-selection__rendered { color: #fff !important; }
    .select2-dropdown { background-color: #0f172a !important; border: 1px solid var(--pri) !important; border-radius: 14px !important; color: #fff !important; }
    .select2-results__option { background-color: #0f172a !important; padding: 12px !important; }
    .select2-container--default .select2-results__option--highlighted[aria-selected] { background-color: var(--pri) !important; }

    @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
</style>

<div class="container-edit">
    <div class="info-card">
        <div style="display: flex; justify-content: space-between; margin-bottom: 20px;">
            <span style="font-size: 10px; color: var(--muted); font-weight: 700;">H-<?= $horario_id ?></span>
            <span style="padding: 5px 12px; border-radius: 8px; font-size: 10px; font-weight: 900; background: rgba(99, 102, 241, 0.2); color: #a5b4fc;"><?= strtoupper($horario_data['tipo_turno']) ?></span>
        </div>
        <h2 style="color:#fff; margin:0; font-weight:800;"><?= h($horario_data['profesor_nombre']) ?></h2>
        <p style="color:var(--muted); margin:10px 0 0 0; font-size:14px;"><?= h($horario_data['instrumento_reserva']) ?> | <?= $horario_data['dia_semana'] ?> <?= date('d/m', strtotime($fecha_clase)) ?> a las <?= substr($horario_data['hora'], 0, 5) ?> hs</p>
    </div>

    <?php if ($error): ?><div style="background:rgba(239,68,68,0.1); color:#fca5a5; padding:15px; border-radius:12px; border:1px solid rgba(239,68,68,0.2); margin-bottom:20px; font-weight:700; text-align:center;">✗ <?= h($error) ?></div><?php endif; ?>

    <div class="form-edit">
        <form method="POST" id="formEditar">
            
            <div class="field-group">
                <label>Instrumento de la Reserva</label>
                <select name="instrumento_reserva" required>
                    <option value="">-- Selecciona un instrumento --</option>
                    <?php foreach($lista_instrumentos as $inst_nombre): 
                        $selected = ($horario_data['instrumento_reserva'] === $inst_nombre) ? 'selected' : '';
                    ?>
                        <option value="<?= h($inst_nombre) ?>" <?= $selected ?>><?= h($inst_nombre) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label>Buscar y Agregar Alumno</label>
                <select id="buscador_alumnos" class="js-buscador">
                    <option value="">-- Escribe el nombre del alumno --</option>
                    <?php foreach($usuarios_lista as $u): ?>
                        <option value="<?= $u['id'] ?>" data-nombre="<?= h($u['apellido'] . ' ' . $u['nombre']) ?>" data-rol="<?= strtoupper($u['rol']) ?>">
                            <?= h($u['apellido'] . " " . $u['nombre']) ?> [<?= strtoupper($u['rol']) ?>]
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="alumnos-lista-visual" id="lista_alumnos">
                    <!-- Aquí JS dibujará los alumnos -->
                </div>
            </div>

            <?php if ($es_taller): ?>
            <div class="field-group">
                <label>Capacidad del Taller</label>
                <input type="number" name="capacidad" value="<?= (int)$horario_data['capacidad'] ?>" min="1">
            </div>
            <?php endif; ?>

            <div class="field-group">
                <label>Estado</label>
                <select name="estado">
                    <option value="confirmada" <?= ($horario_data['estado_reserva'] !== 'pendiente') ? 'selected' : '' ?>>✓ Confirmada</option>
                    <option value="pendiente" <?= ($horario_data['estado_reserva'] === 'pendiente') ? 'selected' : '' ?>>⏳ Pendiente</option>
                </select>
            </div>

            <div class="field-group">
                <label>Descripción / Notas</label>
                <textarea name="descripcion" rows="3"><?= h($obs_limpia) ?></textarea>
            </div>

            <div class="btn-group" style="display:flex; gap:15px; margin-top:30px;">
                <a href="reservas.php" style="flex:1; text-align:center; text-decoration:none; padding:16px; border-radius:14px; background:rgba(255,255,255,0.05); color:var(--muted); font-weight:800;">Descartar</a>
                <button type="submit" style="flex:2; padding:16px; border-radius:14px; background:var(--pri); color:#fff; border:none; font-weight:800; cursor:pointer;">Guardar Cambios</button>
            </div>
        </form>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
const alumnosIniciales = <?= json_encode($alumnos_db) ?>;
const esTaller = <?= $es_taller ? 'true' : 'false' ?>;

function agregarAlumnoLista(id, nombreCompleto) {
    if ($(`.alumno-item[data-id="${id}"]`).length > 0) return;

    if (!esTaller) $('#lista_alumnos').empty();

    const html = `
        <div class="alumno-item" data-id="${id}">
            <span>${nombreCompleto}</span>
            <button type="button" class="btn-remove" onclick="quitarAlumno(${id})">×</button>
            <input type="hidden" name="usuarios_ids[]" value="${id}">
        </div>
    `;
    $('#lista_alumnos').append(html);
    actualizarBuscador();
}

function quitarAlumno(id) {
    $(`.alumno-item[data-id="${id}"]`).remove();
    actualizarBuscador();
}

function actualizarBuscador() {
    $('#buscador_alumnos').val('').trigger('change');
}

$(document).ready(function() {
    $('#buscador_alumnos').select2({
        width: '100%',
        templateResult: function(data) {
            if (!data.id) return data.text;
            if ($(`.alumno-item[data-id="${data.id}"]`).length > 0) return null;
            return data.text;
        }
    });

    $('#buscador_alumnos').on('select2:select', function(e) {
        const data = e.params.data;
        const nombre = $(data.element).data('nombre');
        const rol = $(data.element).data('rol');
        agregarAlumnoLista(data.id, `${nombre} [${rol}]`);
    });

    alumnosIniciales.forEach(a => {
        agregarAlumnoLista(a.usuario_id, `${a.apellido} ${a.nombre} [${a.rol.toUpperCase()}]`);
    });
});
</script>