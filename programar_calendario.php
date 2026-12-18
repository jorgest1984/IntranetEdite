<?php
// programar_calendario.php — Planificación de Calendario estilo FUNDAE (Presencial + Teleformación en la misma pantalla)
require_once 'includes/auth.php';
require_once 'includes/MixtaHelper.php';
require_once 'includes/FechaHitoHelper.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS])) {
    header("Location: home.php");
    exit();
}

MixtaHelper::ensureSchema($pdo);

$success = '';
$error = '';
$grupo_id = isset($_REQUEST['grupo_id']) ? (int)$_REQUEST['grupo_id'] : 0;

// Helpers de tiempo HH:MM -> minutos
function cal_parse_hm($str) {
    $str = trim((string)$str);
    if ($str === '' || !preg_match('/^(\d{1,2}):(\d{2})/', $str, $m)) return null;
    $h = (int)$m[1];
    $min = (int)$m[2];
    if ($h < 0 || $h > 23 || $min < 0 || $min > 59) return null;
    return ($h * 60) + $min;
}

function cal_fmt_time($str) {
    $m = cal_parse_hm($str);
    if ($m === null) return null;
    return sprintf('%02d:%02d:00', floor($m / 60), $m % 60);
}

function cal_calc_slot_minutes($mIni, $mFin, $tIni, $tFin) {
    $tot = 0;
    $a = cal_parse_hm($mIni); $b = cal_parse_hm($mFin);
    if ($a !== null && $b !== null && $b > $a) $tot += ($b - $a);
    $c = cal_parse_hm($tIni); $d = cal_parse_hm($tFin);
    if ($c !== null && $d !== null && $d > $c) $tot += ($d - $c);
    return $tot;
}

function cal_sync_group_summary($pdo, $grupo_id) {
    if ($grupo_id <= 0) return;
    $totalSes = (int)$pdo->query("SELECT COUNT(*) FROM calendario_sesiones WHERE grupo_id = " . (int)$grupo_id)->fetchColumn();
    $stDays = $pdo->prepare("SELECT DISTINCT DAYOFWEEK(fecha) FROM calendario_sesiones WHERE grupo_id = ?");
    $stDays->execute([$grupo_id]);
    $dows = $stDays->fetchAll(PDO::FETCH_COLUMN);
    $hitos = FechaHitoHelper::calcularHitos($pdo, (int)$grupo_id, null, null);
    if (!empty($hitos['fecha_25']) && !empty($hitos['fecha_50'])) {
        $pdo->prepare("
            UPDATE grupos
            SET total_sesiones = ?,
                dias_lunes = ?, dias_martes = ?, dias_miercoles = ?, dias_jueves = ?, dias_viernes = ?, dias_sabado = ?, dias_domingo = ?,
                fecha_25 = ?, fecha_1_2_curso = ?,
                sesion_15 = ?, sesion_25 = ?, sesion_anterior = ?, sesion_50 = ?
            WHERE id = ?
        ")->execute([
            $totalSes,
            in_array(2, $dows) ? 1 : 0,
            in_array(3, $dows) ? 1 : 0,
            in_array(4, $dows) ? 1 : 0,
            in_array(5, $dows) ? 1 : 0,
            in_array(6, $dows) ? 1 : 0,
            in_array(7, $dows) ? 1 : 0,
            in_array(1, $dows) ? 1 : 0,
            $hitos['fecha_25'],
            $hitos['fecha_50'],
            $hitos['sesion_15'] ?? '',
            $hitos['sesion_25'] ?? '',
            $hitos['sesion_anterior'] ?? null,
            $hitos['sesion_50'] ?? '',
            $grupo_id
        ]);
    } else {
        $pdo->prepare("
            UPDATE grupos
            SET total_sesiones = ?,
                dias_lunes = ?, dias_martes = ?, dias_miercoles = ?, dias_jueves = ?, dias_viernes = ?, dias_sabado = ?, dias_domingo = ?
            WHERE id = ?
        ")->execute([
            $totalSes,
            in_array(2, $dows) ? 1 : 0,
            in_array(3, $dows) ? 1 : 0,
            in_array(4, $dows) ? 1 : 0,
            in_array(5, $dows) ? 1 : 0,
            in_array(6, $dows) ? 1 : 0,
            in_array(7, $dows) ? 1 : 0,
            in_array(1, $dows) ? 1 : 0,
            $grupo_id
        ]);
    }
}

// Cargar festivos/vacaciones existentes en calendario_dias
$festivos_all = [];
try {
    $stFest = $pdo->query("SELECT fecha FROM calendario_dias WHERE es_nacional = 1 OR es_vacacion = 1");
    if ($stFest) $festivos_all = $stFest->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}
$festivos_set = array_flip($festivos_all);

// --- PROCESAR ACCIONES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $grupo_id > 0) {
    $postAction = $_POST['action'] ?? '';

    try {
        if ($postAction === 'generar_bloque') {
            $mod = MixtaHelper::normalizarModalidadItem($_POST['modalidad'] ?? 'Presencial', 'Presencial');
            if ($mod === 'Mixta') $mod = 'Presencial';
            $fecha_inicio = trim($_POST['fecha_inicio'] ?? '');
            $fecha_fin = trim($_POST['fecha_fin'] ?? '');
            $dur_obj = (isset($_POST['duracion_objetivo']) && is_numeric($_POST['duracion_objetivo'])) ? (float)$_POST['duracion_objetivo'] : null;
            $m_ini = trim($_POST['manana_desde'] ?? '');
            $m_fin = trim($_POST['manana_hasta'] ?? '');
            $t_ini = trim($_POST['tarde_desde'] ?? '');
            $t_fin = trim($_POST['tarde_hasta'] ?? '');
            $aclaracion = trim($_POST['aclaracion_horario'] ?? '');
            $centro_id = !empty($_POST['centro_id']) ? (int)$_POST['centro_id'] : null;
            $aula = trim($_POST['aula'] ?? ($mod === 'Teleformación' ? 'Aula Virtual' : ''));
            $saltar_festivos = !empty($_POST['saltar_festivos']);
            $sustituir = !empty($_POST['sustituir']);

            $dias_iso = [];
            for ($d = 1; $d <= 7; $d++) {
                if (!empty($_POST['dia_' . $d])) $dias_iso[] = $d;
            }

            $dur_min = cal_calc_slot_minutes($m_ini, $m_fin, $t_ini, $t_fin);

            if (!$fecha_inicio || !$fecha_fin || strtotime($fecha_fin) < strtotime($fecha_inicio)) {
                throw new Exception("Indica un rango de fechas Inicio / Fin válido.");
            }
            if (empty($dias_iso)) {
                throw new Exception("Selecciona al menos un día de impartición (L–D) para {$mod}.");
            }
            if ($dur_min <= 0) {
                throw new Exception("Indica al menos un tramo horario válido (mañana y/o tarde) para {$mod}.");
            }

            $pdo->beginTransaction();

            // Guardar duración objetivo, aclaración y horarios por modalidad en grupos
            if ($mod === 'Presencial') {
                $pdo->prepare("
                    UPDATE grupos
                    SET horas_presenciales = COALESCE(?, horas_presenciales),
                        aclaracion_horario_presencial = ?,
                        horario_presencial_desde = ?, horario_presencial_hasta = ?,
                        horario_presencial_desde_2 = ?, horario_presencial_hasta_2 = ?
                    WHERE id = ?
                ")->execute([
                    $dur_obj,
                    $aclaracion,
                    substr($m_ini ?: $t_ini, 0, 5),
                    substr($m_fin ?: $t_fin, 0, 5),
                    ($m_ini && $t_ini) ? substr($t_ini, 0, 5) : '',
                    ($m_ini && $t_ini) ? substr($t_fin, 0, 5) : '',
                    $grupo_id
                ]);
            } else {
                $pdo->prepare("
                    UPDATE grupos
                    SET horas_teleformacion = COALESCE(?, horas_teleformacion),
                        aclaracion_horario_teleformacion = ?,
                        horario_telef_desde = ?, horario_telef_hasta = ?,
                        horario_telef_desde_2 = ?, horario_telef_hasta_2 = ?
                    WHERE id = ?
                ")->execute([
                    $dur_obj,
                    $aclaracion,
                    substr($m_ini ?: $t_ini, 0, 5),
                    substr($m_fin ?: $t_fin, 0, 5),
                    ($m_ini && $t_ini) ? substr($t_ini, 0, 5) : '',
                    ($m_ini && $t_ini) ? substr($t_fin, 0, 5) : '',
                    $grupo_id
                ]);
            }

            if ($sustituir) {
                $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ? AND modalidad = ?")->execute([$grupo_id, $mod]);
            }

            $hmIni = cal_fmt_time($m_ini);
            $hmFin = cal_fmt_time($m_fin);
            $htIni = cal_fmt_time($t_ini);
            $htFin = cal_fmt_time($t_fin);
            $hIniMain = $hmIni ?: $htIni;
            $hFinMain = $htFin ?: $hmFin;

            $stIns = $pdo->prepare("
                INSERT INTO calendario_sesiones (
                    grupo_id, modalidad, tipo_programa, centro_id, aula, fecha,
                    hora_inicio, hora_fin, hora_manana_inicio, hora_manana_fin, hora_tarde_inicio, hora_tarde_fin,
                    duracion_minutos, publicado, creado_por
                ) VALUES (?, ?, 'Formación', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");

            $curr = strtotime($fecha_inicio);
            $end = strtotime($fecha_fin);
            $creadas = 0;
            $omitidas = 0;
            while ($curr <= $end) {
                $fStr = date('Y-m-d', $curr);
                $isoDow = (int)date('N', $curr);
                if (in_array($isoDow, $dias_iso, true)) {
                    if ($saltar_festivos && isset($festivos_set[$fStr])) {
                        $omitidas++;
                    } else {
                        $stIns->execute([
                            $grupo_id, $mod, $centro_id, $aula, $fStr,
                            $hIniMain, $hFinMain, $hmIni, $hmFin, $htIni, $htFin,
                            $dur_min, $_SESSION['user_id'] ?? null
                        ]);
                        $creadas++;
                    }
                }
                $curr = strtotime('+1 day', $curr);
            }

            cal_sync_group_summary($pdo, $grupo_id);
            $pdo->commit();
            $hTot = floor(($creadas * $dur_min) / 60);
            $mTot = ($creadas * $dur_min) % 60;
            $success = "Calendario de {$mod} generado: {$creadas} días ({$hTot}h {$mTot}m)" . ($omitidas > 0 ? " ({$omitidas} festivos omitidos)." : ".");

        } elseif ($postAction === 'edit_session') {
            $sid = (int)($_POST['session_id'] ?? 0);
            $fecha = trim($_POST['fecha'] ?? '');
            $m_ini = trim($_POST['manana_desde'] ?? '');
            $m_fin = trim($_POST['manana_hasta'] ?? '');
            $t_ini = trim($_POST['tarde_desde'] ?? '');
            $t_fin = trim($_POST['tarde_hasta'] ?? '');
            $aula = trim($_POST['aula'] ?? '');
            $dur_min = cal_calc_slot_minutes($m_ini, $m_fin, $t_ini, $t_fin);
            if ($sid <= 0 || !$fecha || $dur_min <= 0) {
                throw new Exception("Indica fecha y al menos un tramo horario válido.");
            }
            $hmIni = cal_fmt_time($m_ini);
            $hmFin = cal_fmt_time($m_fin);
            $htIni = cal_fmt_time($t_ini);
            $htFin = cal_fmt_time($t_fin);
            $hIniMain = $hmIni ?: $htIni;
            $hFinMain = $htFin ?: $hmFin;

            $pdo->prepare("
                UPDATE calendario_sesiones
                SET fecha = ?, hora_inicio = ?, hora_fin = ?,
                    hora_manana_inicio = ?, hora_manana_fin = ?,
                    hora_tarde_inicio = ?, hora_tarde_fin = ?,
                    duracion_minutos = ?, aula = ?
                WHERE id = ? AND grupo_id = ?
            ")->execute([$fecha, $hIniMain, $hFinMain, $hmIni, $hmFin, $htIni, $htFin, $dur_min, $aula, $sid, $grupo_id]);
            cal_sync_group_summary($pdo, $grupo_id);
            $success = "Horario del día " . date('d/m/Y', strtotime($fecha)) . " actualizado correctamente.";

        } elseif ($postAction === 'add_single_session') {
            $mod = MixtaHelper::normalizarModalidadItem($_POST['modalidad'] ?? 'Presencial', 'Presencial');
            if ($mod === 'Mixta') $mod = 'Presencial';
            $fecha = trim($_POST['fecha'] ?? '');
            $m_ini = trim($_POST['manana_desde'] ?? '');
            $m_fin = trim($_POST['manana_hasta'] ?? '');
            $t_ini = trim($_POST['tarde_desde'] ?? '');
            $t_fin = trim($_POST['tarde_hasta'] ?? '');
            $aula = trim($_POST['aula'] ?? ($mod === 'Teleformación' ? 'Aula Virtual' : 'Aula 1'));
            $dur_min = cal_calc_slot_minutes($m_ini, $m_fin, $t_ini, $t_fin);
            if (!$fecha || $dur_min <= 0) {
                throw new Exception("Indica fecha y al menos un tramo horario válido para añadir el día.");
            }
            $hmIni = cal_fmt_time($m_ini);
            $hmFin = cal_fmt_time($m_fin);
            $htIni = cal_fmt_time($t_ini);
            $htFin = cal_fmt_time($t_fin);
            $pdo->prepare("
                INSERT INTO calendario_sesiones (
                    grupo_id, modalidad, tipo_programa, aula, fecha,
                    hora_inicio, hora_fin, hora_manana_inicio, hora_manana_fin, hora_tarde_inicio, hora_tarde_fin,
                    duracion_minutos, publicado, creado_por
                ) VALUES (?, ?, 'Formación', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ")->execute([
                $grupo_id, $mod, $aula, $fecha,
                $hmIni ?: $htIni, $htFin ?: $hmFin, $hmIni, $hmFin, $htIni, $htFin,
                $dur_min, $_SESSION['user_id'] ?? null
            ]);
            cal_sync_group_summary($pdo, $grupo_id);
            $success = "Sesión añadida al calendario de {$mod} (" . date('d/m/Y', strtotime($fecha)) . ").";

        } elseif ($postAction === 'delete_session') {
            $sid = (int)($_POST['session_id'] ?? 0);
            if ($sid > 0) {
                $pdo->prepare("DELETE FROM calendario_sesiones WHERE id = ? AND grupo_id = ?")->execute([$sid, $grupo_id]);
                cal_sync_group_summary($pdo, $grupo_id);
                $success = "Sesión eliminada del calendario.";
            }

        } elseif ($postAction === 'clear_modalidad') {
            $mod = trim($_POST['modalidad'] ?? '');
            if ($mod === 'Presencial' || $mod === 'Teleformación') {
                $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ? AND modalidad = ?")->execute([$grupo_id, $mod]);
                cal_sync_group_summary($pdo, $grupo_id);
                $success = "Se ha vaciado el calendario de {$mod}.";
            }

        } elseif ($postAction === 'save_aclaracion') {
            $mod = trim($_POST['modalidad'] ?? 'Presencial');
            $aclaracion = trim($_POST['aclaracion_horario'] ?? '');
            $col = ($mod === 'Presencial') ? 'aclaracion_horario_presencial' : 'aclaracion_horario_teleformacion';
            $pdo->prepare("UPDATE grupos SET {$col} = ? WHERE id = ?")->execute([$aclaracion, $grupo_id]);
            $success = "Aclaración de horario ({$mod}) guardada.";

        } elseif ($postAction === 'add_formador') {
            $mod = MixtaHelper::normalizarModalidadItem($_POST['modalidad'] ?? 'Presencial', 'Presencial');
            if ($mod === 'Mixta') $mod = 'Presencial';
            $uid = (int)($_POST['usuario_id'] ?? 0);
            $horasF = (float)($_POST['horas_formador'] ?? 0);
            if ($uid <= 0 || $horasF <= 0) {
                throw new Exception("Selecciona un formador e indica un número de horas mayor que 0.");
            }
            $pdo->prepare("INSERT INTO grupo_formadores_modalidad (grupo_id, modalidad, usuario_id, horas) VALUES (?, ?, ?, ?)")
                ->execute([$grupo_id, $mod, $uid, $horasF]);
            $success = "Formador añadido a la parte de {$mod} ({$horasF}h).";

        } elseif ($postAction === 'delete_formador') {
            $fid = (int)($_POST['formador_row_id'] ?? 0);
            if ($fid > 0) {
                $pdo->prepare("DELETE FROM grupo_formadores_modalidad WHERE id = ? AND grupo_id = ?")->execute([$fid, $grupo_id]);
                $success = "Formador eliminado de esta modalidad.";
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

// --- CARGAR CATÁLOGOS ---
$grupos = [];
try {
    $stG = $pdo->query("
        SELECT g.*, af.num_accion, af.abreviatura, af.titulo as af_titulo, af.duracion as af_duracion,
               af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
               c.nombre_corto, c.nombre_largo
        FROM grupos g
        LEFT JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON COALESCE(NULLIF(g.curso_id, 0), af.curso_id) = c.id
        ORDER BY g.id DESC
    ");
    if ($stG) $grupos = $stG->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$centros = $pdo->query("SELECT id, nombre FROM centros ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$formadores_catalogo = $pdo->query("SELECT id, nombre, apellidos, email FROM usuarios WHERE activo = 1 ORDER BY nombre ASC, apellidos ASC")->fetchAll(PDO::FETCH_ASSOC);

$grupo_actual = null;
foreach ($grupos as $g) {
    if ((int)$g['id'] === $grupo_id) { $grupo_actual = $g; break; }
}

$objHoras = $grupo_actual ? MixtaHelper::getHorasObjetivo($grupo_actual, [
    'modalidad' => $grupo_actual['af_modalidad'] ?? '',
    'duracion' => $grupo_actual['af_duracion'] ?? 0,
    'p' => $grupo_actual['af_p'] ?? 0,
    't' => $grupo_actual['af_t'] ?? 0,
]) : ['modalidad' => 'Teleformación', 'es_mixta' => false, 'total' => 0, 'presenciales' => 0, 'teleformacion' => 0];

// Cargar sesiones separadas por modalidad
$sesiones_p = [];
$sesiones_t = [];
$min_p = 0;
$min_t = 0;
$formadores_p = [];
$formadores_t = [];

if ($grupo_actual) {
    $stS = $pdo->prepare("
        SELECT cs.*, ce.nombre as centro_nombre
        FROM calendario_sesiones cs
        LEFT JOIN centros ce ON cs.centro_id = ce.id
        WHERE cs.grupo_id = ?
        ORDER BY cs.fecha ASC, cs.hora_inicio ASC
    ");
    $stS->execute([$grupo_id]);
    foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $s) {
        // Normalizar visualización mañana/tarde si son sesiones antiguas sin hora_manana_*/hora_tarde_*
        if (empty($s['hora_manana_inicio']) && empty($s['hora_tarde_inicio']) && !empty($s['hora_inicio'])) {
            $hStart = (int)substr($s['hora_inicio'], 0, 2);
            if ($hStart < 15) {
                $s['hora_manana_inicio'] = $s['hora_inicio'];
                $s['hora_manana_fin'] = $s['hora_fin'];
            } else {
                $s['hora_tarde_inicio'] = $s['hora_inicio'];
                $s['hora_tarde_fin'] = $s['hora_fin'];
            }
        }
        $mItem = MixtaHelper::normalizarModalidadItem($s['modalidad'] ?? 'Presencial', 'Presencial');
        if ($mItem === 'Presencial') {
            $sesiones_p[] = $s;
            $min_p += (int)$s['duracion_minutos'];
        } else {
            $sesiones_t[] = $s;
            $min_t += (int)$s['duracion_minutos'];
        }
    }

    $stF = $pdo->prepare("
        SELECT gfm.*, u.nombre, u.apellidos, u.email
        FROM grupo_formadores_modalidad gfm
        JOIN usuarios u ON gfm.usuario_id = u.id
        WHERE gfm.grupo_id = ?
        ORDER BY gfm.id ASC
    ");
    $stF->execute([$grupo_id]);
    foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $fRow) {
        if ($fRow['modalidad'] === 'Presencial') $formadores_p[] = $fRow;
        else $formadores_t[] = $fRow;
    }
}

$dias_nombres_es = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
$dayLetters = [1 => 'L', 2 => 'M', 3 => 'X', 4 => 'J', 5 => 'V', 6 => 'S', 7 => 'D'];
$aulas_opciones = ['Aula 1', 'Aula 2', 'Aula 3', 'Aula 4', 'Aula Informática', 'Sala Polivalente', 'Aula Virtual'];

$mostrarPresencial = !$grupo_actual || $objHoras['es_mixta'] || $objHoras['modalidad'] === 'Presencial' || !empty($sesiones_p) || !empty($_GET['show_all']);
$mostrarTeleformacion = !$grupo_actual || $objHoras['es_mixta'] || $objHoras['modalidad'] !== 'Presencial' || !empty($sesiones_t) || !empty($_GET['show_all']);

$fIniDef = ($grupo_actual && !empty($grupo_actual['fecha_inicio']) && $grupo_actual['fecha_inicio'] !== '0000-00-00') ? $grupo_actual['fecha_inicio'] : '';
$fFinDef = ($grupo_actual && !empty($grupo_actual['fecha_fin']) && $grupo_actual['fecha_fin'] !== '0000-00-00') ? $grupo_actual['fecha_fin'] : '';

// Función para renderizar un bloque completo estilo FUNDAE (Presencial o Teleformación)
function render_fundae_block($mod, $grupo_actual, $sesiones, $total_min, $obj_horas, $formadores_list, $centros, $formadores_catalogo, $aulas_opciones, $dayLetters, $dias_nombres_es, $fIniDef, $fFinDef) {
    $isPres = ($mod === 'Presencial');
    $accent = $isPres ? '#0369a1' : '#0f766e';
    $accentBg = $isPres ? '#f0f9ff' : '#f0fdfa';
    $accentBorder = $isPres ? '#bae6fd' : '#99f6e4';
    $icon = $isPres ? '🏫' : '💻';
    $titulo = $isPres ? 'FORMACIÓN PRESENCIAL' : 'TELEFORMACIÓN';
    $slug = $isPres ? 'presencial' : 'teleformacion';

    $aclaracion = $isPres ? ($grupo_actual['aclaracion_horario_presencial'] ?? '') : ($grupo_actual['aclaracion_horario_teleformacion'] ?? '');
    $hCalc = floor($total_min / 60);
    $mCalc = $total_min % 60;
    $horasCalcDec = round($total_min / 60, 2);
    $cuadra = ($obj_horas > 0 && abs($horasCalcDec - $obj_horas) < 0.05);

    // Horarios por defecto desde el grupo
    $defMIni = $isPres ? ($grupo_actual['horario_presencial_desde'] ?? '') : ($grupo_actual['horario_telef_desde'] ?? '09:00');
    $defMFin = $isPres ? ($grupo_actual['horario_presencial_hasta'] ?? '') : ($grupo_actual['horario_telef_hasta'] ?? '11:30');
    $defTIni = $isPres ? ($grupo_actual['horario_presencial_desde_2'] ?? '16:00') : ($grupo_actual['horario_telef_desde_2'] ?? '');
    $defTFin = $isPres ? ($grupo_actual['horario_presencial_hasta_2'] ?? '20:00') : ($grupo_actual['horario_telef_hasta_2'] ?? '');
    if ($isPres && $defMIni !== '' && (int)substr($defMIni, 0, 2) >= 15) {
        $defTIni = $defMIni; $defTFin = $defMFin; $defMIni = ''; $defMFin = '';
    }
    ?>
    <section class="fundae-block" style="border-top: 4px solid <?= $accent ?>;">
        <div class="fundae-block-head" style="background: <?= $accentBg ?>; border-bottom: 1px solid <?= $accentBorder ?>;">
            <div style="display:flex; align-items:center; gap:10px;">
                <span style="font-size:1.25rem;"><?= $icon ?></span>
                <div>
                    <h2 style="margin:0; font-size:1.05rem; font-weight:800; color:<?= $accent ?>; letter-spacing:0.03em;"><?= $titulo ?></h2>
                    <div style="font-size:0.78rem; color:#475569;">Configura los días, horario de mañana/tarde, edita días concretos y asigna formadores</div>
                </div>
            </div>
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <span style="padding:5px 12px; border-radius:999px; font-size:0.8rem; font-weight:800; background:<?= $cuadra ? '#dcfce7' : '#fef3c7' ?>; color:<?= $cuadra ? '#166534' : '#92400e' ?>; border:1px solid <?= $cuadra ? '#86efac' : '#fcd34d' ?>;">
                    <?= $hCalc ?>h <?= sprintf('%02d', $mCalc) ?>m / <?= MixtaHelper::formatHoras($obj_horas) ?>h <?= $cuadra ? '✓ Cuadra' : '⚠ Pendiente de cuadrar' ?>
                </span>
            </div>
        </div>

        <div class="fundae-block-body">
            <!-- Generador de Calendario -->
            <form method="POST" class="fundae-gen-form">
                <input type="hidden" name="action" value="generar_bloque">
                <input type="hidden" name="grupo_id" value="<?= (int)$grupo_actual['id'] ?>">
                <input type="hidden" name="modalidad" value="<?= htmlspecialchars($mod) ?>">

                <div class="f-grid">
                    <div class="f-col-2">
                        <label>Duración (h)</label>
                        <input type="number" name="duracion_objetivo" step="0.5" min="0" class="form-control" value="<?= htmlspecialchars((string)$obj_horas) ?>">
                    </div>
                    <div class="f-col-2">
                        <label>Fecha Inicio</label>
                        <input type="date" name="fecha_inicio" class="form-control" value="<?= htmlspecialchars($fIniDef) ?>" required>
                    </div>
                    <div class="f-col-2">
                        <label>Fecha Fin</label>
                        <input type="date" name="fecha_fin" class="form-control" value="<?= htmlspecialchars($fFinDef) ?>" required>
                    </div>
                    <div class="f-col-6">
                        <label>Días de impartición</label>
                        <div class="day-pills">
                            <?php foreach ($dayLetters as $num => $let): ?>
                                <label class="day-pill">
                                    <input type="checkbox" name="dia_<?= $num ?>" value="1" <?= ($isPres ? ($num <= 2) : ($num <= 4)) ? 'checked' : '' ?>>
                                    <span><?= $let ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="f-col-3">
                        <label>Horario de mañana (00:01 – 15:00)</label>
                        <div class="time-pair">
                            <input type="time" name="manana_desde" class="form-control" value="<?= htmlspecialchars($defMIni) ?>">
                            <span>a</span>
                            <input type="time" name="manana_hasta" class="form-control" value="<?= htmlspecialchars($defMFin) ?>">
                        </div>
                    </div>
                    <div class="f-col-3">
                        <label>Horario de tarde (15:01 – 23:59)</label>
                        <div class="time-pair">
                            <input type="time" name="tarde_desde" class="form-control" value="<?= htmlspecialchars($defTIni) ?>">
                            <span>a</span>
                            <input type="time" name="tarde_hasta" class="form-control" value="<?= htmlspecialchars($defTFin) ?>">
                        </div>
                    </div>
                    <?php if ($isPres): ?>
                    <div class="f-col-3">
                        <label>Centro de impartición</label>
                        <select name="centro_id" class="form-control">
                            <option value="">-- Centro --</option>
                            <?php foreach ($centros as $ce): ?>
                                <option value="<?= (int)$ce['id'] ?>" <?= (int)($grupo_actual['sede_id'] ?? 0) === (int)$ce['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ce['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="f-col-3">
                        <label>Aula</label>
                        <select name="aula" class="form-control">
                            <?php foreach ($aulas_opciones as $au): ?>
                                <option value="<?= htmlspecialchars($au) ?>"><?= htmlspecialchars($au) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php else: ?>
                    <input type="hidden" name="aula" value="Aula Virtual">
                    <div class="f-col-6" style="display:flex; align-items:flex-end;">
                        <div style="font-size:0.78rem; color:#0f766e; background:#f0fdfa; border:1px solid #99f6e4; border-radius:8px; padding:9px 12px; width:100%;">
                            💻 Plataforma: <strong>Aula Virtual (24h/7d)</strong> — Los horarios definen las franjas de tutoría y cómputo FUNDAE.
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="f-col-8">
                        <label>Aclaración de horario (ej. festivos o cambios puntuales)</label>
                        <input type="text" name="aclaracion_horario" class="form-control" value="<?= htmlspecialchars($aclaracion) ?>" placeholder="Ej: El lunes 21/12/2026 el horario de formación será de 16:00 a 18:00 h.">
                    </div>
                    <div class="f-col-4" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding-top:16px;">
                        <label class="chk-mini"><input type="checkbox" name="sustituir" value="1" checked> Sustituir previos</label>
                        <label class="chk-mini"><input type="checkbox" name="saltar_festivos" value="1" checked> Omitir festivos</label>
                    </div>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:12px;">
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="submit" class="btn-fundae" style="background:<?= $accent ?>;">
                            📅 Generar Calendario <?= htmlspecialchars($mod) ?>
                        </button>
                        <button type="button" class="btn-fundae-sec" onclick="openAddModal('<?= htmlspecialchars($mod) ?>')">
                            + Añadir día suelto
                        </button>
                    </div>
                    <?php if (!empty($sesiones)): ?>
                        <button type="button" class="btn-fundae-del" onclick="if(confirm('¿Vaciar todas las sesiones de <?= htmlspecialchars($mod) ?>?')) document.getElementById('clearForm_<?= $slug ?>').submit();">
                            🗑️ Vaciar <?= htmlspecialchars($mod) ?>
                        </button>
                    <?php endif; ?>
                </div>
            </form>

            <form id="clearForm_<?= $slug ?>" method="POST" style="display:none;">
                <input type="hidden" name="action" value="clear_modalidad">
                <input type="hidden" name="grupo_id" value="<?= (int)$grupo_actual['id'] ?>">
                <input type="hidden" name="modalidad" value="<?= htmlspecialchars($mod) ?>">
            </form>

            <!-- Tabla interactiva de días (estilo FUNDAE) -->
            <div style="margin-top:18px;">
                <div style="overflow-x:auto; border:1px solid #e2e8f0; border-radius:10px;">
                    <table class="fundae-table">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Día impartición</th>
                                <th>Mañana Inicio</th>
                                <th>Mañana Fin</th>
                                <th>Tarde Inicio</th>
                                <th>Tarde Fin</th>
                                <th>Duración</th>
                                <th style="text-align:center;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($sesiones)): ?>
                                <tr>
                                    <td colspan="8" style="text-align:center; color:#64748b; padding:1.25rem;">
                                        Sin días programados en <strong><?= htmlspecialchars($mod) ?></strong>. Configura los días y horarios arriba y pulsa <strong>Generar Calendario</strong>.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($sesiones as $s):
                                    $dow = (int)date('N', strtotime($s['fecha']));
                                    $mI = !empty($s['hora_manana_inicio']) ? substr($s['hora_manana_inicio'], 0, 5) : '';
                                    $mF = !empty($s['hora_manana_fin']) ? substr($s['hora_manana_fin'], 0, 5) : '';
                                    $tI = !empty($s['hora_tarde_inicio']) ? substr($s['hora_tarde_inicio'], 0, 5) : '';
                                    $tF = !empty($s['hora_tarde_fin']) ? substr($s['hora_tarde_fin'], 0, 5) : '';
                                    $dh = floor(((int)$s['duracion_minutos']) / 60);
                                    $dm = ((int)$s['duracion_minutos']) % 60;
                                ?>
                                    <tr>
                                        <td style="font-weight:700;"><?= date('d/m/Y', strtotime($s['fecha'])) ?></td>
                                        <td><?= $dias_nombres_es[$dow] ?? '' ?></td>
                                        <td class="mono"><?= $mI ?: '—' ?></td>
                                        <td class="mono"><?= $mF ?: '—' ?></td>
                                        <td class="mono"><?= $tI ?: '—' ?></td>
                                        <td class="mono"><?= $tF ?: '—' ?></td>
                                        <td style="font-weight:700; color:<?= $accent ?>;"><?= $dh ?>h <?= sprintf('%02d', $dm) ?>m</td>
                                        <td style="text-align:center; white-space:nowrap;">
                                            <button type="button" class="btn-mini-edit"
                                                onclick="openEditModal(<?= (int)$s['id'] ?>, '<?= htmlspecialchars($s['fecha']) ?>', '<?= htmlspecialchars($mI) ?>', '<?= htmlspecialchars($mF) ?>', '<?= htmlspecialchars($tI) ?>', '<?= htmlspecialchars($tF) ?>', '<?= htmlspecialchars(addslashes($s['aula'] ?? '')) ?>', '<?= htmlspecialchars($mod) ?>')">
                                                ✏️ Editar
                                            </button>
                                            <form method="POST" style="display:inline; margin:0;" onsubmit="return confirm('¿Eliminar este día?');">
                                                <input type="hidden" name="action" value="delete_session">
                                                <input type="hidden" name="grupo_id" value="<?= (int)$grupo_actual['id'] ?>">
                                                <input type="hidden" name="session_id" value="<?= (int)$s['id'] ?>">
                                                <button type="submit" class="btn-mini-del">✕</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Barra de cuadre estilo FUNDAE -->
                <div class="fundae-cuadre-bar">
                    <div class="cuadre-group">
                        <span class="cuadre-title">TIEMPO TOTAL EN EL CALENDARIO (<?= strtoupper($mod) ?>)</span>
                        <div class="cuadre-boxes">
                            <div class="cuadre-box" style="background:<?= $cuadra ? '#047857' : '#0f766e' ?>;">
                                <strong><?= $hCalc ?></strong><span>HORAS</span>
                            </div>
                            <div class="cuadre-box" style="background:<?= $cuadra ? '#047857' : '#0f766e' ?>;">
                                <strong><?= $mCalc ?></strong><span>MINUTOS</span>
                            </div>
                        </div>
                    </div>
                    <div class="cuadre-group">
                        <span class="cuadre-title">Nº HORAS TOTALES PARA ESTA FORMACIÓN</span>
                        <div class="cuadre-boxes">
                            <div class="cuadre-box" style="background:<?= $cuadra ? '#16a34a' : '#d97706' ?>;">
                                <strong><?= MixtaHelper::formatHoras($obj_horas) ?></strong><span>HORAS</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Formadores asignados a esta modalidad (estilo FUNDAE) -->
            <div style="margin-top:18px; padding-top:14px; border-top:1px dashed #cbd5e1;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
                    <strong style="font-size:0.85rem; color:#0f172a;">👨‍🏫 Formadores asignados — <?= htmlspecialchars($mod) ?></strong>
                    <form method="POST" style="display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin:0;">
                        <input type="hidden" name="action" value="add_formador">
                        <input type="hidden" name="grupo_id" value="<?= (int)$grupo_actual['id'] ?>">
                        <input type="hidden" name="modalidad" value="<?= htmlspecialchars($mod) ?>">
                        <select name="usuario_id" class="form-control" style="min-height:34px; font-size:0.8rem; width:220px;" required>
                            <option value="">-- Seleccionar formador --</option>
                            <?php foreach ($formadores_catalogo as $fc): ?>
                                <option value="<?= (int)$fc['id'] ?>"><?= htmlspecialchars(trim($fc['nombre'] . ' ' . $fc['apellidos'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="horas_formador" step="0.5" min="0.5" class="form-control" style="min-height:34px; font-size:0.8rem; width:90px;" placeholder="Horas" value="<?= htmlspecialchars((string)$obj_horas) ?>" required>
                        <button type="submit" class="btn-fundae-sec" style="padding:6px 12px;">+ Añadir</button>
                    </form>
                </div>
                <?php if (!empty($formadores_list)): ?>
                    <div style="display:flex; flex-wrap:wrap; gap:8px;">
                        <?php foreach ($formadores_list as $fl): ?>
                            <div style="display:inline-flex; align-items:center; gap:8px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:6px 10px; font-size:0.82rem;">
                                <strong><?= htmlspecialchars(trim($fl['nombre'] . ' ' . $fl['apellidos'])) ?></strong>
                                <span style="color:<?= $accent ?>; font-weight:700;"><?= MixtaHelper::formatHoras($fl['horas']) ?>h</span>
                                <form method="POST" style="margin:0; display:inline;" onsubmit="return confirm('¿Quitar formador?');">
                                    <input type="hidden" name="action" value="delete_formador">
                                    <input type="hidden" name="grupo_id" value="<?= (int)$grupo_actual['id'] ?>">
                                    <input type="hidden" name="formador_row_id" value="<?= (int)$fl['id'] ?>">
                                    <button type="submit" style="border:none; background:none; color:#dc2626; cursor:pointer; font-weight:800;">✕</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="font-size:0.8rem; color:#64748b;">Puedes añadir uno o varios formadores con las horas que imparte cada uno en esta parte.</div>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Planificación de Calendario (FUNDAE) - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .cal-wrap { max-width: 1260px; margin: 0 auto; }
        .top-card { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:1.25rem 1.5rem; margin-bottom:1.25rem; box-shadow:0 2px 8px rgba(15,23,42,0.04); }
        .fundae-block { background:#fff; border:1px solid #e2e8f0; border-radius:14px; margin-bottom:1.5rem; overflow:hidden; box-shadow:0 3px 12px rgba(15,23,42,0.05); }
        .fundae-block-head { padding:1rem 1.4rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .fundae-block-body { padding:1.25rem 1.4rem; }
        .f-grid { display:grid; grid-template-columns:repeat(12, minmax(0, 1fr)); gap:12px 14px; align-items:end; }
        .f-col-2 { grid-column:span 2; } .f-col-3 { grid-column:span 3; } .f-col-4 { grid-column:span 4; }
        .f-col-6 { grid-column:span 6; } .f-col-8 { grid-column:span 8; } .f-col-12 { grid-column:span 12; }
        .f-grid label { display:block; font-size:0.72rem; font-weight:700; text-transform:uppercase; color:#475569; margin-bottom:5px; }
        .f-grid .form-control { width:100%; min-height:38px; box-sizing:border-box; padding:6px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.86rem; }
        .time-pair { display:flex; align-items:center; gap:6px; }
        .time-pair span { font-size:0.8rem; color:#64748b; font-weight:600; }
        .day-pills { display:flex; gap:6px; flex-wrap:wrap; }
        .day-pill { width:38px; height:38px; border-radius:8px; border:1.5px solid #cbd5e1; background:#f8fafc; display:inline-flex; align-items:center; justify-content:center; font-weight:800; font-size:0.84rem; cursor:pointer; user-select:none; color:#334155; }
        .day-pill input { display:none; }
        .day-pill:has(input:checked) { background:#0284c7; border-color:#0284c7; color:#fff; }
        .chk-mini { display:inline-flex !important; align-items:center; gap:6px; text-transform:none !important; font-size:0.8rem !important; cursor:pointer; margin:0 !important; }
        .btn-fundae { border:none; color:#fff; padding:9px 18px; border-radius:9px; font-weight:700; font-size:0.85rem; cursor:pointer; }
        .btn-fundae-sec { background:#f1f5f9; color:#1e293b; border:1px solid #cbd5e1; padding:8px 14px; border-radius:9px; font-weight:700; font-size:0.83rem; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:5px; }
        .btn-fundae-del { background:#fef2f2; color:#dc2626; border:1px solid #fca5a5; padding:8px 14px; border-radius:9px; font-weight:700; font-size:0.82rem; cursor:pointer; }
        .fundae-table { width:100%; border-collapse:collapse; font-size:0.84rem; }
        .fundae-table th { background:#0f4c5c; color:#fff; font-size:0.74rem; text-transform:uppercase; padding:9px 10px; text-align:left; }
        .fundae-table td { padding:8px 10px; border-bottom:1px solid #f1f5f9; color:#1e293b; }
        .fundae-table tr:hover td { background:#f8fafc; }
        .mono { font-family:monospace; font-weight:600; }
        .btn-mini-edit { background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; padding:4px 9px; border-radius:6px; font-size:0.75rem; font-weight:700; cursor:pointer; }
        .btn-mini-del { background:#fef2f2; color:#dc2626; border:1px solid #fecaca; padding:4px 8px; border-radius:6px; font-size:0.75rem; font-weight:700; cursor:pointer; margin-left:4px; }
        .fundae-cuadre-bar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px; margin-top:14px; padding:12px 16px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; }
        .cuadre-group { display:flex; flex-direction:column; gap:6px; }
        .cuadre-title { font-size:0.72rem; font-weight:800; color:#475569; letter-spacing:0.04em; }
        .cuadre-boxes { display:flex; gap:10px; }
        .cuadre-box { color:#fff; border-radius:8px; padding:6px 14px; display:flex; flex-direction:column; align-items:center; min-width:74px; }
        .cuadre-box strong { font-size:1.1rem; line-height:1.1; }
        .cuadre-box span { font-size:0.64rem; font-weight:700; letter-spacing:0.04em; opacity:0.9; }
        .modal-bg { display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; }
        .modal-box { background:#fff; border-radius:14px; padding:1.5rem; width:92%; max-width:460px; box-shadow:0 20px 50px rgba(0,0,0,0.25); }
        @media (max-width: 900px) { .f-col-2, .f-col-3, .f-col-4, .f-col-6, .f-col-8 { grid-column: span 12; } }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        <div class="cal-wrap">
            <header class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:1.25rem;">
                <div>
                    <h1 style="margin:0;">📅 Planificación de Calendario (Estilo FUNDAE)</h1>
                    <p style="margin:4px 0 0; color:#64748b; font-size:0.88rem;">Calendariza la parte Presencial y de Teleformación en la misma pantalla, edita días concretos y cuadra las horas</p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <?php if ($grupo_actual): ?>
                        <a href="ficha_grupo_edicion.php?id=<?= (int)$grupo_id ?>" class="btn-fundae-sec">← Ficha del Grupo</a>
                        <a href="pdf_calendario_grupo.php?grupo_id=<?= (int)$grupo_id ?>" target="_blank" class="btn-fundae-sec" style="background:#eff6ff; color:#1d4ed8; border-color:#bfdbfe;">📄 Calendario PDF</a>
                        <a href="export_xml_grupo.php?grupo_id=<?= (int)$grupo_id ?>&accion_id=<?= (int)$grupo_actual['accion_id'] ?>" class="btn-fundae-sec" style="background:#ecfdf5; color:#047857; border-color:#a7f3d0;">⬇ XML FUNDAE</a>
                    <?php endif; ?>
                </div>
            </header>

            <?php if ($success): ?>
                <div style="background:#ecfdf5; border:1px solid #6ee7b7; border-left:5px solid #10b981; color:#065f46; padding:12px 16px; border-radius:10px; margin-bottom:1rem; font-weight:600;">✅ <?= htmlspecialchars($success) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div style="background:#fef2f2; border:1px solid #fecaca; border-left:5px solid #dc2626; color:#991b1b; padding:12px 16px; border-radius:10px; margin-bottom:1rem; font-weight:600;">⚠️ <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <!-- Selector de grupo y resumen -->
            <div class="top-card">
                <div class="f-grid">
                    <div class="f-col-8">
                        <label>Grupo / Acción Formativa</label>
                        <select class="form-control" onchange="if(this.value) window.location.href='programar_calendario.php?grupo_id='+this.value;">
                            <option value="">-- Seleccione un grupo --</option>
                            <?php foreach ($grupos as $g):
                                $gid = (int)$g['id'];
                                $cod = trim((string)($g['abreviatura'] ?: ($g['nombre_corto'] ?: '')));
                                $tit = trim((string)($g['af_titulo'] ?: ($g['nombre_largo'] ?: 'Sin título')));
                                $modG = MixtaHelper::normalizarModalidad($g['modalidad'] ?: ($g['af_modalidad'] ?: 'Teleformación'));
                                $lbl = "#{$gid} - " . ($cod && stripos($tit, $cod) === false ? "{$cod} - {$tit}" : $tit) . " (G" . ($g['numero_grupo'] ?: '1') . ") [{$modG}]";
                            ?>
                                <option value="<?= $gid ?>" <?= $grupo_id === $gid ? 'selected' : '' ?>><?= htmlspecialchars($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="f-col-4">
                        <?php if ($grupo_actual): ?>
                            <label>Resumen del Grupo</label>
                            <div style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:8px 12px; font-size:0.82rem; font-weight:700; color:#0f172a;">
                                Modalidad: <span style="color:#0284c7;"><?= htmlspecialchars($objHoras['modalidad']) ?></span> ·
                                Total: <?= MixtaHelper::formatHoras($objHoras['total']) ?>h
                                <?php if ($objHoras['es_mixta']): ?>
                                    (<?= MixtaHelper::formatHoras($objHoras['presenciales']) ?>h P + <?= MixtaHelper::formatHoras($objHoras['teleformacion']) ?>h T)
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($grupo_actual && (!$mostrarPresencial || !$mostrarTeleformacion)): ?>
                    <div style="margin-top:10px; font-size:0.8rem;">
                        <a href="programar_calendario.php?grupo_id=<?= (int)$grupo_id ?>&show_all=1" style="color:#0284c7; font-weight:700; text-decoration:underline;">
                            Mostrar ambos bloques (Presencial + Teleformación) en pantalla
                        </a>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($grupo_actual): ?>
                <?php if ($mostrarPresencial) {
                    render_fundae_block('Presencial', $grupo_actual, $sesiones_p, $min_p, $objHoras['presenciales'], $formadores_p, $centros, $formadores_catalogo, $aulas_opciones, $dayLetters, $dias_nombres_es, $fIniDef, $fFinDef);
                } ?>
                <?php if ($mostrarTeleformacion) {
                    render_fundae_block('Teleformación', $grupo_actual, $sesiones_t, $min_t, $objHoras['teleformacion'], $formadores_t, $centros, $formadores_catalogo, $aulas_opciones, $dayLetters, $dias_nombres_es, $fIniDef, $fFinDef);
                } ?>
            <?php else: ?>
                <div class="top-card" style="text-align:center; padding:2.5rem; color:#64748b;">
                    Selecciona un grupo arriba para planificar sus días de <strong>Formación Presencial</strong> y <strong>Teleformación</strong>.
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<!-- Modal Editar / Añadir Día (estilo FUNDAE) -->
<div id="sessionModal" class="modal-bg">
    <div class="modal-box">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3 id="modalTitle" style="margin:0; font-size:1.05rem; font-weight:800; color:#0f172a;">Editar horario del día</h3>
            <button type="button" onclick="closeSessionModal()" style="border:none; background:none; font-size:1.3rem; cursor:pointer; color:#64748b;">&times;</button>
        </div>
        <form method="POST" id="sessionModalForm">
            <input type="hidden" name="action" id="modalAction" value="edit_session">
            <input type="hidden" name="grupo_id" value="<?= (int)$grupo_id ?>">
            <input type="hidden" name="session_id" id="modalSessionId" value="">
            <input type="hidden" name="modalidad" id="modalMod" value="Presencial">

            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#475569; margin-bottom:4px;">Fecha</label>
                <input type="date" name="fecha" id="modalFecha" class="form-control" style="width:100%; box-sizing:border-box;" required>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#475569; margin-bottom:4px;">Horario de mañana (00:01 – 15:00)</label>
                <div class="time-pair">
                    <input type="time" name="manana_desde" id="modalMIni" class="form-control" style="flex:1;">
                    <span>a</span>
                    <input type="time" name="manana_hasta" id="modalMFin" class="form-control" style="flex:1;">
                </div>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#475569; margin-bottom:4px;">Horario de tarde (15:01 – 23:59)</label>
                <div class="time-pair">
                    <input type="time" name="tarde_desde" id="modalTIni" class="form-control" style="flex:1;">
                    <span>a</span>
                    <input type="time" name="tarde_hasta" id="modalTFin" class="form-control" style="flex:1;">
                </div>
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#475569; margin-bottom:4px;">Aula</label>
                <input type="text" name="aula" id="modalAula" class="form-control" style="width:100%; box-sizing:border-box;" placeholder="Ej: Aula 1 / Aula Virtual">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" onclick="closeSessionModal()" class="btn-fundae-sec">Cancelar</button>
                <button type="submit" class="btn-fundae" style="background:#0284c7;">✓ Aceptar</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditModal(id, fecha, mI, mF, tI, tF, aula, mod) {
    document.getElementById('modalTitle').textContent = 'Editar horario (' + mod + ')';
    document.getElementById('modalAction').value = 'edit_session';
    document.getElementById('modalSessionId').value = id;
    document.getElementById('modalMod').value = mod;
    document.getElementById('modalFecha').value = fecha;
    document.getElementById('modalMIni').value = mI || '';
    document.getElementById('modalMFin').value = mF || '';
    document.getElementById('modalTIni').value = tI || '';
    document.getElementById('modalTFin').value = tF || '';
    document.getElementById('modalAula').value = aula || '';
    document.getElementById('sessionModal').style.display = 'flex';
}
function openAddModal(mod) {
    document.getElementById('modalTitle').textContent = 'Añadir día suelto (' + mod + ')';
    document.getElementById('modalAction').value = 'add_single_session';
    document.getElementById('modalSessionId').value = '';
    document.getElementById('modalMod').value = mod;
    document.getElementById('modalFecha').value = '<?= htmlspecialchars($fIniDef ?: date('Y-m-d')) ?>';
    document.getElementById('modalMIni').value = mod === 'Teleformación' ? '09:00' : '';
    document.getElementById('modalMFin').value = mod === 'Teleformación' ? '11:30' : '';
    document.getElementById('modalTIni').value = mod === 'Presencial' ? '16:00' : '';
    document.getElementById('modalTFin').value = mod === 'Presencial' ? '20:00' : '';
    document.getElementById('modalAula').value = mod === 'Teleformación' ? 'Aula Virtual' : 'Aula 1';
    document.getElementById('sessionModal').style.display = 'flex';
}
function closeSessionModal() {
    document.getElementById('sessionModal').style.display = 'none';
}
document.getElementById('sessionModal').addEventListener('click', function(e) {
    if (e.target === this) closeSessionModal();
});
</script>
</body>
</html>
