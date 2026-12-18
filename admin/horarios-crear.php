<?php
// admin/horarios-crear.php
declare(strict_types=1);
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/auth.php';
require_admin();

$db   = Database::getInstance();
$conn = $db->getConnection();

// --- 1. OBTENER CONFIGURACIONES ---
$resConf = $conn->query("SELECT clave, valor FROM configuraciones WHERE clave IN ('horario_apertura', 'horario_cierre','dias_anticipacion_reserva')");
$config = [];
while($rowC = $resConf->fetch_assoc()){
    $config[$rowC['clave']] = $rowC['valor'];
}
$h_apertura = $config['horario_apertura'] ?? '08:00';
$h_cierre   = $config['horario_cierre']   ?? '20:00';
$dias_anticipacion = (int)($config['dias_anticipacion_reserva'] ?? 7);
$fecha_minima_habilitar = date('Y-m-d', strtotime("+$dias_anticipacion days"));

$profesores_data = [];
$res_p = $conn->query("SELECT id, nombre, especialidad FROM profesores WHERE activo=1 ORDER BY nombre");
while($row = $res_p->fetch_assoc()) {
    $especialidades = array_map('trim', explode(',', (string)$row['especialidad']));
    $profesores_data[] = ['id' => (int)$row['id'], 'nombre' => $row['nombre'], 'instrumentos' => $especialidades];
}

$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fecha  = (string)($_POST['fecha_especifica'] ?? '');
    $hora_inicio = trim((string)($_POST['hora'] ?? ''));
    $dur    = (int)($_POST['duracion_minutos'] ?? 60);
    $prof   = (int)($_POST['profesor_id'] ?? 0);
    $instrumento_post = $_POST['instrumento'] ?? [];
    $instr = is_array($instrumento_post) ? trim(implode(', ', $instrumento_post)) : trim((string)$instrumento_post);
    $tipo   = (string)($_POST['tipo_turno'] ?? 'fijo');
    $mod    = (string)($_POST['modalidad'] ?? 'Presencial');
    $fecha_fin_post = (string)($_POST['fecha_fin'] ?? '');
    $cap = (int)($_POST['capacidad'] ?? 1);
    $observaciones = trim((string)($_POST['observaciones'] ?? ''));

    try {
        if (empty($fecha) || empty($hora_inicio) || $prof === 0 || empty($instr)) {
            throw new Exception('Por favor completa los campos obligatorios.');
        }

        if ($tipo === 'taller') {
            if (empty($fecha_fin_post)) throw new Exception('Los turnos tipo Taller requieren una fecha de finalización.');
            if ($fecha_fin_post < $fecha) throw new Exception('La fecha de finalización no puede ser anterior a la de inicio.');
        }

        $timestamp_inicio = strtotime($fecha . ' ' . $hora_inicio);
        $hora_fin = date('H:i:s', $timestamp_inicio + ($dur * 60));
        $dias_esp = ['Sunday'=>'Domingo','Monday'=>'Lunes','Tuesday'=>'Martes','Wednesday'=>'Miércoles','Thursday'=>'Jueves','Friday'=>'Viernes','Saturday'=>'Sábado'];
        $dia_nombre = $dias_esp[date('l', $timestamp_inicio)] ?? '';

        $fecha_fin_param = ($tipo === 'taller') ? $fecha_fin_post : $fecha;
        $fecha_fin_insert = ($tipo === 'taller') ? $fecha_fin_post : null;

        // --- LÓGICA DE SOLAPAMIENTO MAESTRA (RESTURADA) ---
        $sql_conf = "SELECT h.id, p.nombre as prof_nombre, h.tipo_turno, h.fecha_especifica, h.fecha_fin, h.modalidad, h.profesor_id, h.hora, h.duracion_minutos 
                     FROM horarios h 
                     JOIN profesores p ON h.profesor_id = p.id
                     WHERE h.activo = 1 AND h.dia_semana = ? 
                     AND (
                         (? = 'extra' AND ( (h.tipo_turno = 'extra' AND h.fecha_especifica = ?) OR (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?) ))
                         OR 
                         (? = 'fijo' AND ( (h.tipo_turno = 'fijo') OR (h.tipo_turno = 'extra' AND h.fecha_especifica >= ?) OR (h.tipo_turno = 'taller' AND h.fecha_fin >= ?) ))
                         OR
                         (? = 'taller' AND ( (h.tipo_turno = 'extra' AND h.fecha_especifica >= ? AND h.fecha_especifica <= ?) OR (h.tipo_turno = 'fijo' AND h.fecha_especifica <= ?) OR (h.tipo_turno = 'taller' AND h.fecha_especifica <= ? AND h.fecha_fin >= ?) ))
                     )
                     AND (? < ADDTIME(h.hora, SEC_TO_TIME(h.duracion_minutos * 60)) AND ? > h.hora)";

        $st_c = $conn->prepare($sql_conf);
        $st_c->bind_param('sssssssssssssssss', $dia_nombre, $tipo, $fecha, $fecha, $fecha, $fecha, $tipo, $fecha, $fecha, $tipo, $fecha, $fecha_fin_param, $fecha_fin_param, $fecha_fin_param, $fecha, $hora_inicio, $hora_fin);
        $st_c->execute();
        $res_c = $st_c->get_result();

        $presenciales_simultaneos = 0;
        $nueva_ini = strtotime($fecha . ' ' . $hora_inicio);
        $nueva_fin = $nueva_ini + ($dur * 60);

        while ($c = $res_c->fetch_assoc()) {
            $h_ini_c = strtotime($fecha . ' ' . $c['hora']);
            $h_fin_c = $h_ini_c + ($c['duracion_minutos'] * 60);
            
            // --- VALIDACIÓN ESTRICTA DE SOLAPAMIENTO (Permite clases continuas ej: 12 a 13 y 13 a 14) ---
            if ($nueva_ini < $h_fin_c && $nueva_fin > $h_ini_c) {
                
                $h_ini_format = date('H:i', $h_ini_c);
                $h_fin_format = date('H:i', $h_fin_c);

                // Texto descriptivo del choque según tipo
                if ($c['tipo_turno'] === 'fijo') {
                    $dia_texto = "fijo recurrente los {$dia_nombre}";
                } elseif ($c['tipo_turno'] === 'taller') {
                    $dia_texto = "en taller del " . date('d/m/Y', strtotime($c['fecha_especifica'])) . " al " . date('d/m/Y', strtotime($c['fecha_fin'] ?? ''));
                } else {
                    $dia_texto = "el día " . date('d/m/Y', strtotime($c['fecha_especifica']));
                }
                
                // 1. Verificar Profesor
                if ((int)$c['profesor_id'] === $prof) {
                    throw new Exception("El profesor {$c['prof_nombre']} ya tiene clase de {$h_ini_format} a {$h_fin_format} hs.");
                }
                
                // 2. Verificar Salón (Hasta 10 presenciales)
                if (strtolower($mod) === 'presencial' && strtolower((string)$c['modalidad']) === 'presencial') {
                    $presenciales_simultaneos++;
                    if ($presenciales_simultaneos >= 10) {
                        throw new Exception("Los 10 salones presenciales ya están ocupados {$dia_texto} de {$h_ini_format} a {$h_fin_format} hs.");
                    }
                }
            }
        }

        $st = $conn->prepare("INSERT INTO horarios (dia_semana, fecha_especifica, fecha_fin, hora, duracion_minutos, profesor_id, instrumento, tipo_turno, modalidad, capacidad, observaciones, activo) VALUES (?,?,?,?,?,?,?,?,?,?,?,1)");
        
        $st->bind_param('ssssiisssis', $dia_nombre, $fecha, $fecha_fin_insert, $hora_inicio, $dur, $prof, $instr, $tipo, $mod, $cap, $observaciones);
        
        if ($st->execute()) {
            header("Location: horarios.php");
            exit;
        } else { throw new Exception("Error al guardar."); }
    } catch (Exception $e) { $err = $e->getMessage(); }
}
require_once __DIR__ . '/header.php';
?>
<!-- Resto del HTML se mantiene igual -->

<style>
    .container-center { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 70vh; padding: 20px; }
    .card { border: 1px solid rgba(255,255,255,.12); background: rgba(255,255,255,.03); border-radius: 16px; padding: 24px; width: 100%; max-width: 850px; box-shadow: 0 10px 30px rgba(0,0,0,0.3); }
    .row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px; }
    @media(max-width:820px){ .row { grid-template-columns: 1fr; } }
    
    label { display: block; font-weight: 900; font-size: 11px; color: #9ca3af; margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.5px; }
    .input, select { width: 100%; padding: 12px; border-radius: 10px; border: 1px solid rgba(255,255,255,.2); background: #1f2937; color: #fff; outline: none; box-sizing: border-box; }
    select option { background: #1f2937; color: #fff; }
    
    .btn-save { background: #4f46e5; color: white; border: none; padding: 14px 28px; border-radius: 10px; font-weight: bold; cursor: pointer; transition: 0.2s; }
    .btn-save:hover { background: #4338ca; transform: translateY(-1px); }
    .alert-err { background: rgba(239,68,68,.1); color: #fca5a5; border: 1px solid rgba(239,68,68,.2); padding: 14px; border-radius: 12px; margin-bottom: 20px; font-size: 14px; width: 100%; max-width: 850px; box-sizing: border-box; }
</style>

<div class="container-center">
    <h1 style="margin-bottom: 10px;">Crear Nuevo Horario</h1>
    <p style="color: #9ca3af; margin-bottom: 25px;">Academia abierta de <b><?= $h_apertura ?></b> a <b><?= $h_cierre ?></b> hs.</p>

    <?php if($err): ?><div class="alert-err"><b>✗</b> <?= $err ?></div><?php endif; ?>

        <div class="info-box">
    <div style="display: flex; gap: 10px;">
        <i class="fas fa-info-circle" style="color: var(--accent); margin-top: 3px;"></i> 
        <div>
            Configuración de Reservas: Se requieren <strong><?= $dias_anticipacion ?> días</strong> de anticipación.
            Turnos públicos desde el <strong><?= date('d/m/Y', strtotime($fecha_minima_habilitar)) ?></strong>.
        </div>
    </div>
</div>

    <div class="card">
        <form method="post" id="formCrear">
            <div class="row">
                <div>
                    <label>Fecha Inicio</label>
                    <input type="date" class="input" name="fecha_especifica" required min="<?= $fecha_minima_habilitar ?>" value="<?= $_POST['fecha_especifica'] ?? $fecha_minima_habilitar ?>">
                </div>

                <!-- NUEVO CAMPO: Solo se muestra para Taller -->
                <div id="div_fecha_fin" style="display: none;">
                    <label>Fecha Fin (Taller)</label>
                    <input type="date" class="input" name="fecha_fin" id="input_fecha_fin" min="<?= $fecha_minima_habilitar ?>" value="<?= $_POST['fecha_fin'] ?? '' ?>">
                </div>

                <div>
                    <label>Hora Inicio</label>
                    <input type="time" class="input" name="hora" id="inputHora" required value="<?= $_POST['hora'] ?? date('H:i') ?>">
                </div>
                <div>
                    <label>Duración (min)</label>
                    <input type="number" class="input" name="duracion_minutos" required value="<?= $_POST['duracion_minutos'] ?? '60' ?>">
                </div>
                <div>
                    <label>Profesor</label>
                    <select name="profesor_id" id="profesor_id" class="input" onchange="actualizarInstrumentos()" required>
                        <option value="0">Seleccionar...</option>
                        <?php foreach($profesores_data as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= (isset($_POST['profesor_id']) && (int)$_POST['profesor_id'] === $p['id'] ? 'selected' : '') ?>>
                                <?= htmlspecialchars($p['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom: 15px;">
    <label>Instrumentos (Haz clic para elegir varios)</label>
    <div id="contenedor_instrumentos" style="display: flex; flex-wrap: wrap; gap: 15px; margin-top: 8px; padding: 12px; border: 1px solid rgba(255,255,255,.2); border-radius: 10px; background: #1f2937; color: white;">
        <!-- Los checkboxes aparecerán aquí automáticamente -->
    </div>
</div>
                <div>
                    <label>Modalidad</label>
                    <select name="modalidad" class="input">
                        <?php $m = $_POST['modalidad'] ?? 'Presencial'; ?>
                        <option value="Presencial" <?= $m === 'Presencial' ? 'selected' : '' ?>>Presencial</option>
                        <option value="Virtual" <?= $m === 'Virtual' ? 'selected' : '' ?>>Virtual</option>
                        <option value="A domicilio" <?= $m === 'A domicilio' ? 'selected' : '' ?>>A domicilio</option>
                    </select>                
                </div>
                <div>
                    <label>Tipo</label>
                    <select name="tipo_turno" id="tipo_turno" class="input" onchange="gestionarTipoTurno()">
                        <?php $t = $_POST['tipo_turno'] ?? 'fijo'; ?>
                        <option value="fijo" <?= $t === 'fijo' ? 'selected' : '' ?>>Fijo (Semanal)</option>
                        <option value="extra" <?= $t === 'extra' ? 'selected' : '' ?>>Extra (Una vez)</option>
                        <option value="taller" <?= $t === 'taller' ? 'selected' : '' ?>>Taller (Clase Finita)</option>
                    </select>
                </div>
                <div id="div_capacidad" style="display: none;">
                    <label>Cupos (Max. Alumnos)</label>
                    <input type="number" name="capacidad" id="input_capacidad" class="input" value="<?= $_POST['capacidad'] ?? '1' ?>" min="1" required>
                </div>
                
                <div id="div_observaciones" style="display: none; grid-column: 1 / -1;">
                    <label>Descripción / Observaciones (Taller)</label>
                    <textarea name="observaciones" id="input_observaciones" class="input" rows="2"><?= htmlspecialchars($_POST['observaciones'] ?? '') ?></textarea>
                </div>
            </div>

            <div style="margin-top:30px; display: flex; align-items: center; justify-content: space-between;">
                <a href="horarios.php" style="color:#9ca3af; text-decoration:none; font-size:14px;">← Volver al listado</a>
                <button type="submit" class="btn-save">Guardar Horario</button>
            </div>
        </form>
    </div>
</div>

<script>
const profesores = <?= json_encode($profesores_data) ?>;
const seleccionadoAnterior = "<?= $_POST['instrumento'] ?? '' ?>";
const H_APERTURA = "<?= $h_apertura ?>";
const H_CIERRE = "<?= $h_cierre ?>";
const inputFechaInicio = document.getElementById('fecha_especifica') || document.querySelector('input[name="fecha_especifica"]');
const inputFechaFin = document.getElementById('input_fecha_fin');

if (inputFechaInicio && inputFechaFin) {
    inputFechaFin.addEventListener('change', function() {
        if (!inputFechaInicio.value || !this.value) return;

        // Añadimos T00:00:00 para evitar desfasajes por la zona horaria
        const dateInicio = new Date(inputFechaInicio.value + 'T00:00:00');
        const dateFin = new Date(this.value + 'T00:00:00');

        if (dateInicio.getDay() !== dateFin.getDay()) {
            const diasSemana = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
            const diaCorrecto = diasSemana[dateInicio.getDay()];
            
            alert(`Para un Taller, la Fecha de Fin debe caer el mismo día de la semana.\n\nPor favor, selecciona un ${diaCorrecto}.`);
            this.value = ''; // Borramos la fecha incorrecta
        }
    });

    // Si cambian la fecha de inicio, borramos la fecha fin para obligarlos a elegir de nuevo
    inputFechaInicio.addEventListener('change', function() {
        inputFechaFin.value = '';
    });
}

const seleccionadosAnteriores = <?= json_encode($_POST['instrumento'] ?? []) ?>;

function actualizarInstrumentos() {
    const profId = document.getElementById('profesor_id').value;
    const divInstr = document.getElementById('contenedor_instrumentos');
    divInstr.innerHTML = ''; // Vaciamos el contenedor
    
    const prof = profesores.find(p => p.id == profId);
    if (prof && prof.instrumentos) {
        prof.instrumentos.forEach(instr => {
            if (instr) {
                // Creamos un mini contenedor para el checkbox y su texto
                const wrapper = document.createElement('label');
                wrapper.style.display = 'flex';
                wrapper.style.alignItems = 'center';
                wrapper.style.gap = '5px';
                wrapper.style.cursor = 'pointer';

                // Creamos el checkbox
                const cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.name = 'instrumento[]';
                cb.value = instr;
                cb.className = 'input-checkbox'; // Por si tienes estilos CSS propios
                
                // Lo marcamos si ya estaba seleccionado
                if (seleccionadosAnteriores.includes(instr)) {
                    cb.checked = true;
                }

                const texto = document.createTextNode(instr);
                
                wrapper.appendChild(cb);
                wrapper.appendChild(texto);
                divInstr.appendChild(wrapper);
            }
        });
    }
}

function gestionarTipoTurno() {
    const tipo = document.getElementById('tipo_turno').value;
    const divFechaFin = document.getElementById('div_fecha_fin');
    const inputFechaFin = document.getElementById('input_fecha_fin');
    const divCapacidad = document.getElementById('div_capacidad');
    const inputCapacidad = document.getElementById('input_capacidad');
    const divObservaciones = document.getElementById('div_observaciones');
    const inputObservaciones = document.getElementById('input_observaciones');
    
    if (tipo === 'taller') {
        divFechaFin.style.display = 'block';
        inputFechaFin.setAttribute('required', 'required');
        divCapacidad.style.display = 'block';
        divObservaciones.style.display = 'block';
    } else {
        divFechaFin.style.display = 'none';
        inputFechaFin.removeAttribute('required');
        divCapacidad.style.display = 'none';
        inputCapacidad.value = '1';
        divObservaciones.style.display = 'none';
        inputObservaciones.value = '';
    }
}

document.getElementById('formCrear').addEventListener('submit', function(e) {
    const hora = document.getElementById('inputHora').value;
    if (hora < H_APERTURA || hora > H_CIERRE) {
        e.preventDefault();
        alert(`La academia está cerrada.\nHorario permitido: ${H_APERTURA} a ${H_CIERRE} hs.`);
    }
});

document.addEventListener('DOMContentLoaded', function() {
    actualizarInstrumentos();
    gestionarTipoTurno();
});
</script>  