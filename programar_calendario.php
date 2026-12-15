<?php
// programar_calendario.php — Programador de Calendario de Acciones Formativas y Grupos
require_once 'includes/auth.php';
require_once 'includes/MixtaHelper.php';
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS])) {
    header("Location: home.php");
    exit();
}

// Auto-creación segura de tabla calendario_sesiones y columnas de formación mixta
MixtaHelper::ensureSchema($pdo);

$success = '';
$error = '';

$grupo_id = isset($_REQUEST['grupo_id']) ? (int)$_REQUEST['grupo_id'] : 0;
$tipo_programa = $_REQUEST['tipo_programa'] ?? 'Contratos programa';

// Cargar festivos/vacaciones existentes en calendario_dias
$festivos_all = [];
try {
    $stFest = $pdo->query("SELECT fecha FROM calendario_dias WHERE es_nacional = 1 OR es_vacacion = 1");
    if ($stFest) $festivos_all = $stFest->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}
$festivos_set = array_flip($festivos_all);

// --- PROCESAR ACCIONES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = $_POST['action'] ?? 'programar';

    if ($postAction === 'delete_session' && !empty($_POST['session_id'])) {
        try {
            $sid = (int)$_POST['session_id'];
            $stDel = $pdo->prepare("DELETE FROM calendario_sesiones WHERE id = ?");
            $stDel->execute([$sid]);
            if ($grupo_id > 0) {
                $cnt = (int)$pdo->query("SELECT COUNT(*) FROM calendario_sesiones WHERE grupo_id = " . (int)$grupo_id)->fetchColumn();
                $pdo->prepare("UPDATE grupos SET total_sesiones = ? WHERE id = ?")->execute([$cnt, $grupo_id]);
            }
            $success = "Sesión eliminada correctamente del calendario.";
        } catch (Throwable $e) {
            $error = "Error al eliminar la sesión: " . $e->getMessage();
        }
    } elseif ($postAction === 'clear_group' && $grupo_id > 0) {
        try {
            $clearMod = trim($_POST['clear_modalidad'] ?? '');
            if ($clearMod === 'Presencial' || $clearMod === 'Teleformación') {
                $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ? AND modalidad = ?")->execute([$grupo_id, $clearMod]);
                $cnt = (int)$pdo->query("SELECT COUNT(*) FROM calendario_sesiones WHERE grupo_id = " . (int)$grupo_id)->fetchColumn();
                $pdo->prepare("UPDATE grupos SET total_sesiones = ? WHERE id = ?")->execute([$cnt, $grupo_id]);
                $success = "Se han borrado las sesiones de modalidad {$clearMod} del grupo.";
            } else {
                $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ?")->execute([$grupo_id]);
                $pdo->prepare("UPDATE grupos SET total_sesiones = 0 WHERE id = ?")->execute([$grupo_id]);
                $success = "Se ha borrado toda la programación del grupo seleccionado.";
            }
        } catch (Throwable $e) {
            $error = "Error al limpiar la programación: " . $e->getMessage();
        }
    } elseif ($postAction === 'programar') {
        $grupo_id = (int)($_POST['grupo_id'] ?? 0);
        $tipo_programa = trim($_POST['tipo_programa'] ?? 'Contratos programa');
        $modalidad_sesion = MixtaHelper::normalizarModalidadItem($_POST['modalidad_sesion'] ?? 'Presencial', 'Presencial');
        if ($modalidad_sesion === 'Mixta') $modalidad_sesion = 'Presencial';
        $fecha_inicio = trim($_POST['fecha_inicio'] ?? '');
        $fecha_fin = trim($_POST['fecha_fin'] ?? '');
        $centro_id = !empty($_POST['centro_id']) ? (int)$_POST['centro_id'] : null;
        $aula = trim($_POST['aula'] ?? '');
        $observaciones = trim($_POST['observaciones'] ?? '');
        $hora_ini = max(0, min(23, (int)($_POST['hora_comienzo'] ?? 9)));
        $min_ini = max(0, min(59, (int)($_POST['minuto_comienzo'] ?? 0)));
        $dur_h = max(0, min(23, (int)($_POST['duracion_horas'] ?? 1)));
        $dur_m = max(0, min(59, (int)($_POST['duracion_minutos'] ?? 0)));
        $dur_total_min = ($dur_h * 60) + $dur_m;
        $publicar = isset($_POST['publicar']) ? 1 : 0;
        $sustituir = isset($_POST['sustituir']) ? 1 : 0;
        $saltar_festivos = isset($_POST['saltar_festivos']) ? 1 : 0;
        $repetir_modo = $_POST['repetir_cada'] ?? 'seleccionados';

        // Días de la semana seleccionados (ISO 1=L .. 7=D)
        $dias_iso = [];
        if ($repetir_modo === 'todos') {
            $dias_iso = [1, 2, 3, 4, 5, 6, 7];
        } elseif ($repetir_modo === 'lv') {
            $dias_iso = [1, 2, 3, 4, 5];
        } elseif ($repetir_modo === 'finde') {
            $dias_iso = [6, 7];
        } else {
            for ($d = 1; $d <= 7; $d++) {
                if (!empty($_POST['dia_' . $d])) $dias_iso[] = $d;
            }
        }

        if ($grupo_id <= 0) {
            $error = "Debes seleccionar un grupo para programar el calendario.";
        } elseif (!$fecha_inicio || !$fecha_fin || strtotime($fecha_fin) < strtotime($fecha_inicio)) {
            $error = "Indica un rango de fechas de Inicio y Fin válido.";
        } elseif ($dur_total_min <= 0) {
            $error = "La duración de cada sesión debe ser mayor que 0 minutos.";
        } elseif (empty($dias_iso)) {
            $error = "Selecciona al menos un día de la semana (L-D).";
        } else {
            try {
                $pdo->beginTransaction();

                if ($sustituir) {
                    $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ? AND modalidad = ?")->execute([$grupo_id, $modalidad_sesion]);
                }

                $startSec = ($hora_ini * 3600) + ($min_ini * 60);
                $endSec = $startSec + ($dur_total_min * 60);
                $hIniStr = sprintf('%02d:%02d:00', $hora_ini, $min_ini);
                $hFinStr = sprintf('%02d:%02d:00', floor(($endSec % 86400) / 3600), floor(($endSec % 3600) / 60));

                $stIns = $pdo->prepare("
                    INSERT INTO calendario_sesiones (grupo_id, modalidad, tipo_programa, centro_id, aula, fecha, hora_inicio, hora_fin, duracion_minutos, observaciones, publicado, creado_por)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $curr = strtotime($fecha_inicio);
                $end = strtotime($fecha_fin);
                $creadas = 0;
                $saltadas_festivo = 0;

                while ($curr <= $end) {
                    $fStr = date('Y-m-d', $curr);
                    $isoDow = (int)date('N', $curr);
                    if (in_array($isoDow, $dias_iso, true)) {
                        if ($saltar_festivos && isset($festivos_set[$fStr])) {
                            $saltadas_festivo++;
                        } else {
                            $stIns->execute([
                                $grupo_id, $modalidad_sesion, $tipo_programa, $centro_id, $aula, $fStr,
                                $hIniStr, $hFinStr, $dur_total_min, $observaciones, $publicar, $_SESSION['user_id'] ?? null
                            ]);
                            $creadas++;
                        }
                    }
                    $curr = strtotime('+1 day', $curr);
                }

                // Actualizar resumen en la ficha del grupo (días combinados de todas las sesiones)
                $totalSes = (int)$pdo->query("SELECT COUNT(*) FROM calendario_sesiones WHERE grupo_id = " . (int)$grupo_id)->fetchColumn();
                $stAllDays = $pdo->prepare("SELECT DISTINCT DAYOFWEEK(fecha) FROM calendario_sesiones WHERE grupo_id = ?");
                $stAllDays->execute([$grupo_id]);
                $mysqlDows = $stAllDays->fetchAll(PDO::FETCH_COLUMN);
                // MySQL DAYOFWEEK: 1=Dom, 2=Lun, 3=Mar, 4=Mie, 5=Jue, 6=Vie, 7=Sab
                $pdo->prepare("
                    UPDATE grupos
                    SET total_sesiones = ?,
                        dias_lunes = ?, dias_martes = ?, dias_miercoles = ?, dias_jueves = ?, dias_viernes = ?, dias_sabado = ?, dias_domingo = ?
                    WHERE id = ?
                ")->execute([
                    $totalSes,
                    in_array(2, $mysqlDows) ? 1 : 0,
                    in_array(3, $mysqlDows) ? 1 : 0,
                    in_array(4, $mysqlDows) ? 1 : 0,
                    in_array(5, $mysqlDows) ? 1 : 0,
                    in_array(6, $mysqlDows) ? 1 : 0,
                    in_array(7, $mysqlDows) ? 1 : 0,
                    in_array(1, $mysqlDows) ? 1 : 0,
                    $grupo_id
                ]);

                $pdo->commit();
                $hGen = floor(($creadas * $dur_total_min) / 60);
                $mGen = ($creadas * $dur_total_min) % 60;
                $success = "Programación ({$modalidad_sesion}) guardada: se han generado {$creadas} sesiones ({$hGen}h {$mGen} min.)" . ($saltadas_festivo > 0 ? " y se omitieron {$saltadas_festivo} días festivos/vacaciones." : ".");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = "Error al guardar la programación: " . $e->getMessage();
            }
        }
    }
}

// --- CARGAR CATÁLOGOS ---
$grupos = [];
try {
    $stG = $pdo->query("
        SELECT g.id, g.numero_grupo, g.fecha_inicio, g.fecha_fin, g.horas_af, g.horas, g.sede_id,
               g.modalidad, g.horas_presenciales, g.horas_teleformacion,
               g.horario_desde, g.horario_hasta,
               g.horario_presencial_desde, g.horario_presencial_hasta,
               g.horario_telef_desde, g.horario_telef_hasta,
               g.dias_lunes, g.dias_martes, g.dias_miercoles, g.dias_jueves, g.dias_viernes, g.dias_sabado, g.dias_domingo,
               af.num_accion, af.abreviatura, af.titulo as af_titulo, af.duracion as af_duracion,
               af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
               c.nombre_corto, c.nombre_largo
        FROM grupos g
        LEFT JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON COALESCE(NULLIF(g.curso_id, 0), af.curso_id) = c.id
        ORDER BY g.id DESC
    ");
    if ($stG) $grupos = $stG->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$centros = [];
try {
    $stC = $pdo->query("SELECT id, nombre FROM centros ORDER BY nombre ASC");
    if ($stC) $centros = $stC->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// Resumen de sesiones ya programadas por grupo (separando Presencial y Teleformación)
$resumen_por_grupo = [];
try {
    $stR = $pdo->query("
        SELECT grupo_id, modalidad, COUNT(*) as num_sesiones, COUNT(DISTINCT fecha) as num_dias, COALESCE(SUM(duracion_minutos), 0) as total_min
        FROM calendario_sesiones
        GROUP BY grupo_id, modalidad
    ");
    foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $gidR = (int)$r['grupo_id'];
        if (!isset($resumen_por_grupo[$gidR])) {
            $resumen_por_grupo[$gidR] = [
                'sesiones' => 0, 'dias' => 0, 'minutos' => 0,
                'p_sesiones' => 0, 'p_minutos' => 0,
                't_sesiones' => 0, 't_minutos' => 0,
            ];
        }
        $modR = MixtaHelper::normalizarModalidadItem($r['modalidad'] ?? 'Presencial', 'Presencial');
        $resumen_por_grupo[$gidR]['sesiones'] += (int)$r['num_sesiones'];
        $resumen_por_grupo[$gidR]['dias'] += (int)$r['num_dias'];
        $resumen_por_grupo[$gidR]['minutos'] += (int)$r['total_min'];
        if ($modR === 'Presencial') {
            $resumen_por_grupo[$gidR]['p_sesiones'] += (int)$r['num_sesiones'];
            $resumen_por_grupo[$gidR]['p_minutos'] += (int)$r['total_min'];
        } else {
            $resumen_por_grupo[$gidR]['t_sesiones'] += (int)$r['num_sesiones'];
            $resumen_por_grupo[$gidR]['t_minutos'] += (int)$r['total_min'];
        }
    }
} catch (Throwable $e) {}

// Sesiones del grupo activo
$sesiones_grupo = [];
$grupo_actual = null;
if ($grupo_id > 0) {
    foreach ($grupos as $g) {
        if ((int)$g['id'] === $grupo_id) { $grupo_actual = $g; break; }
    }
    try {
        $stS = $pdo->prepare("
            SELECT cs.*, ce.nombre as centro_nombre
            FROM calendario_sesiones cs
            LEFT JOIN centros ce ON cs.centro_id = ce.id
            WHERE cs.grupo_id = ?
            ORDER BY cs.fecha ASC, cs.hora_inicio ASC
        ");
        $stS->execute([$grupo_id]);
        $sesiones_grupo = $stS->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

$grupos_js = [];
foreach ($grupos as $g) {
    $gid = (int)$g['id'];
    $objH = MixtaHelper::getHorasObjetivo($g, [
        'modalidad' => $g['af_modalidad'] ?? '',
        'duracion' => $g['af_duracion'] ?? 0,
        'p' => $g['af_p'] ?? 0,
        't' => $g['af_t'] ?? 0,
    ]);
    $horasGrp = $objH['total'];
    $cod = trim((string)($g['abreviatura'] ?: ($g['nombre_corto'] ?: '')));
    $tit = trim((string)($g['af_titulo'] ?: ($g['nombre_largo'] ?: 'Sin título')));
    $modTag = $objH['es_mixta'] ? ' [MIXTA]' : '';
    $label = $gid . ' - ' . ($cod && stripos($tit, $cod) === false ? ($cod . ' - ' . $tit) : $tit) . ($g['numero_grupo'] ? ' (G' . $g['numero_grupo'] . ')' : '') . $modTag;
    $res = $resumen_por_grupo[$gid] ?? ['sesiones' => 0, 'dias' => 0, 'minutos' => 0, 'p_sesiones' => 0, 'p_minutos' => 0, 't_sesiones' => 0, 't_minutos' => 0];
    $grupos_js[$gid] = [
        'id' => $gid,
        'label' => $label,
        'modalidad' => $objH['modalidad'],
        'es_mixta' => $objH['es_mixta'],
        'fecha_inicio' => ($g['fecha_inicio'] && $g['fecha_inicio'] !== '0000-00-00') ? $g['fecha_inicio'] : '',
        'fecha_fin' => ($g['fecha_fin'] && $g['fecha_fin'] !== '0000-00-00') ? $g['fecha_fin'] : '',
        'horas' => $horasGrp,
        'obj_p' => $objH['presenciales'],
        'obj_t' => $objH['teleformacion'],
        'sede_id' => !empty($g['sede_id']) ? (int)$g['sede_id'] : 0,
        'horario_desde' => $g['horario_desde'] ?? '',
        'horario_hasta' => $g['horario_hasta'] ?? '',
        'horario_p_desde' => $g['horario_presencial_desde'] ?? '',
        'horario_t_desde' => $g['horario_telef_desde'] ?? '',
        'dias' => [
            1 => (int)($g['dias_lunes'] ?? 1),
            2 => (int)($g['dias_martes'] ?? 1),
            3 => (int)($g['dias_miercoles'] ?? 1),
            4 => (int)($g['dias_jueves'] ?? 1),
            5 => (int)($g['dias_viernes'] ?? 1),
            6 => (int)($g['dias_sabado'] ?? 0),
            7 => (int)($g['dias_domingo'] ?? 0),
        ],
        'prog_dias' => $res['dias'],
        'prog_min' => $res['minutos'],
        'prog_p_min' => $res['p_minutos'],
        'prog_t_min' => $res['t_minutos'],
    ];
}

$aulas_opciones = ['Aula Virtual', 'Aula 1', 'Aula 2', 'Aula 3', 'Aula 4', 'Aula Informática', 'Sala Polivalente'];
$opciones_programa = ['Bonificados', 'Contratos programa', 'Privados', 'FIP', 'Otros'];
$dias_nombres_es = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

// Valores por defecto del formulario
$def_inicio = $_POST['fecha_inicio'] ?? ($grupo_actual && $grupo_actual['fecha_inicio'] !== '0000-00-00' ? $grupo_actual['fecha_inicio'] : '');
$def_fin = $_POST['fecha_fin'] ?? ($grupo_actual && $grupo_actual['fecha_fin'] !== '0000-00-00' ? $grupo_actual['fecha_fin'] : '');
$def_horas = $grupo_id > 0 && isset($grupos_js[$grupo_id]) ? $grupos_js[$grupo_id]['horas'] : '';
$def_sede = $_POST['centro_id'] ?? ($grupo_actual['sede_id'] ?? '');
$def_h_ini = $_POST['hora_comienzo'] ?? '09';
$def_m_ini = $_POST['minuto_comienzo'] ?? '00';
$def_dur_h = $_POST['duracion_horas'] ?? '1';
$def_dur_m = $_POST['duracion_minutos'] ?? '30';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Programar Calendario - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .cal-wrap { max-width: 1220px; margin: 0 auto; }
        .cal-card {
            background: var(--v2-surface, #ffffff);
            border: 1px solid var(--v2-border, #e2e8f0);
            border-radius: 18px;
            padding: 1.5rem 1.65rem;
            margin-bottom: 1.35rem;
            box-shadow: var(--v2-shadow-sm, 0 2px 10px rgba(15,23,42,0.05));
        }
        .cal-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            padding-bottom: 1rem;
            margin-bottom: 1.25rem;
            border-bottom: 1px solid var(--v2-border, #e2e8f0);
        }
        .cal-card-head h2 {
            margin: 0;
            font-size: 1.08rem;
            font-weight: 800;
            color: var(--v2-ink, #0f172a);
        }
        .radio-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .radio-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 14px;
            border-radius: 999px;
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            background: var(--v2-surface-2, #f8fafc);
            color: var(--v2-ink-2, #334155);
            font-size: 0.83rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .radio-pill input { accent-color: #2563eb; margin: 0; }
        .radio-pill:has(input:checked) {
            background: rgba(37, 99, 235, 0.1);
            border-color: #2563eb;
            color: #1d4ed8;
        }
        .cal-grid {
            display: grid;
            grid-template-columns: repeat(12, minmax(0, 1fr));
            gap: 1rem 1.15rem;
            align-items: end;
        }
        .cg-2 { grid-column: span 2; }
        .cg-3 { grid-column: span 3; }
        .cg-4 { grid-column: span 4; }
        .cg-5 { grid-column: span 5; }
        .cg-6 { grid-column: span 6; }
        .cg-8 { grid-column: span 8; }
        .cg-9 { grid-column: span 9; }
        .cg-12 { grid-column: span 12; }
        .cal-field {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
        }
        .cal-field label {
            font-size: 0.74rem !important;
            font-weight: 700 !important;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--v2-ink-2, #475569) !important;
            margin: 0 !important;
        }
        .cal-field .form-control {
            width: 100% !important;
            min-height: 42px;
            box-sizing: border-box;
        }
        .prog-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 11px;
            font-size: 0.82rem;
            font-weight: 700;
            background: rgba(185, 28, 28, 0.08);
            color: #b91c1c;
            border: 1px solid rgba(185, 28, 28, 0.22);
            min-height: 42px;
            box-sizing: border-box;
        }
        .prog-status-pill.ok {
            background: rgba(16, 185, 129, 0.1);
            color: #047857;
            border-color: rgba(16, 185, 129, 0.28);
        }
        .day-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .day-pill {
            width: 48px;
            height: 44px;
            border-radius: 12px;
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            background: var(--v2-surface-2, #f8fafc);
            color: var(--v2-ink-2, #334155);
            font-weight: 800;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.18s ease;
            user-select: none;
        }
        .day-pill input { display: none; }
        .day-pill:has(input:checked) {
            background: linear-gradient(135deg, #2563eb, #0ea5e9);
            border-color: #2563eb;
            color: #ffffff;
            box-shadow: 0 6px 14px -3px rgba(37, 99, 235, 0.45);
        }
        .calc-summary-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding: 12px 16px;
            border-radius: 13px;
            background: rgba(37, 99, 235, 0.06);
            border: 1px solid rgba(37, 99, 235, 0.18);
        }
        .calc-metric {
            display: flex;
            flex-direction: column;
        }
        .calc-metric span { font-size: 0.72rem; text-transform: uppercase; font-weight: 700; color: var(--v2-muted, #64748b); }
        .calc-metric strong { font-size: 1.15rem; font-weight: 800; color: #1d4ed8; }
        .cal-check-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 13px;
            border-radius: 10px;
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            background: var(--v2-surface-2, #f8fafc);
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--v2-ink-2, #334155);
            cursor: pointer;
        }
        .cal-check-pill input { width: 16px; height: 16px; accent-color: #2563eb; margin: 0; }
        .cal-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 1.35rem;
            padding-top: 1.1rem;
            border-top: 1px solid var(--v2-border, #e2e8f0);
        }
        .ses-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.85rem;
        }
        .ses-table th, .ses-table td {
            padding: 0.78rem 0.9rem;
            border-bottom: 1px solid var(--v2-border, #e2e8f0);
            text-align: left;
        }
        .ses-table th {
            font-size: 0.72rem;
            text-transform: uppercase;
            color: var(--v2-muted, #64748b);
            background: var(--v2-surface-2, #f8fafc);
        }
        @media (max-width: 960px) {
            .cg-2, .cg-3, .cg-4, .cg-5, .cg-6, .cg-8, .cg-9 { grid-column: span 6; }
        }
        @media (max-width: 600px) {
            .cg-2, .cg-3, .cg-4, .cg-5, .cg-6, .cg-8, .cg-9, .cg-12 { grid-column: span 12; }
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <div class="cal-wrap">
            <header class="page-header">
                <div class="page-title">
                    <h1>Programar Calendario</h1>
                    <p>Planificación de sesiones, horarios y días lectivos para acciones formativas y grupos</p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="grupos.php" class="btn-detail" style="padding:8px 14px; border-radius:10px; text-decoration:none; border:1px solid var(--v2-border-strong,#cbd5e1); color:var(--v2-ink-2,#334155); font-weight:700; font-size:0.84rem;">← Volver a Grupos</a>
                </div>
            </header>

            <?php if ($success): ?>
                <div style="background:#ecfdf5; border:1px solid #6ee7b7; border-left:5px solid #10b981; color:#065f46; padding:13px 18px; border-radius:12px; margin-bottom:1.25rem; font-weight:600; font-size:0.9rem;">
                    ✅ <?= htmlspecialchars($success) ?>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div style="background:#fef2f2; border:1px solid #fecaca; border-left:5px solid #dc2626; color:#991b1b; padding:13px 18px; border-radius:12px; margin-bottom:1.25rem; font-weight:600; font-size:0.9rem;">
                    ⚠️ <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <div class="cal-card">
                <div class="cal-card-head">
                    <h2>📅 Configuración de Programación</h2>
                    <a id="btnVerCalPdf" href="<?= $grupo_id ? 'pdf_calendario_grupo.php?grupo_id=' . $grupo_id : '#' ?>" target="_blank"
                       style="display:<?= $grupo_id ? 'inline-flex' : 'none' ?>; align-items:center; gap:6px; padding:7px 14px; border-radius:10px; background:rgba(37,99,235,0.1); color:#1d4ed8; font-weight:700; font-size:0.82rem; text-decoration:none;">
                        📄 Ver calendario PDF del grupo
                    </a>
                </div>

                <form method="POST" id="calForm">
                    <input type="hidden" name="action" value="programar">

                    <div class="cal-grid">
                        <!-- Tipo de programa y Modalidad de Sesión -->
                        <div class="cal-field cg-7" style="grid-column: span 7;">
                            <label>Tipo de Programa</label>
                            <div class="radio-pills">
                                <?php foreach ($opciones_programa as $op): ?>
                                    <label class="radio-pill">
                                        <input type="radio" name="tipo_programa" value="<?= htmlspecialchars($op) ?>" <?= $tipo_programa === $op ? 'checked' : '' ?>>
                                        <span><?= htmlspecialchars($op) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="cal-field cg-5">
                            <label>Modalidad de estas sesiones (para formación Mixta o única)</label>
                            <?php
                            $defModSesion = $_POST['modalidad_sesion'] ?? (($grupo_id > 0 && isset($grupos_js[$grupo_id]) && $grupos_js[$grupo_id]['modalidad'] === 'Teleformación') ? 'Teleformación' : 'Presencial');
                            ?>
                            <div class="radio-pills">
                                <label class="radio-pill" style="border-color:#93c5fd;">
                                    <input type="radio" name="modalidad_sesion" value="Presencial" <?= $defModSesion === 'Presencial' ? 'checked' : '' ?>>
                                    <span>🏫 Presencial</span>
                                </label>
                                <label class="radio-pill" style="border-color:#5eead4;">
                                    <input type="radio" name="modalidad_sesion" value="Teleformación" <?= $defModSesion === 'Teleformación' ? 'checked' : '' ?>>
                                    <span>💻 Teleformación</span>
                                </label>
                            </div>
                        </div>

                        <!-- Grupo -->
                        <div class="cal-field cg-8">
                            <label>Grupo / Acción Formativa</label>
                            <select name="grupo_id" id="calGrupoSelect" class="form-control" required>
                                <option value="">-- Seleccione un grupo --</option>
                                <?php foreach ($grupos_js as $gid => $gItem): ?>
                                    <option value="<?= $gid ?>" <?= $grupo_id === $gid ? 'selected' : '' ?>><?= htmlspecialchars($gItem['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="cal-field cg-4">
                            <label>Estado actual del grupo</label>
                            <div id="yaProgramadoPill" class="prog-status-pill">
                                Seleccione un grupo...
                            </div>
                        </div>
                        <div id="mixtaCalDesglose" class="cg-12" style="display:none; background:#f0f9ff; border:1px solid #bae6fd; border-radius:12px; padding:10px 14px; font-size:0.84rem; display:flex; flex-wrap:wrap; gap:14px; align-items:center;"></div>

                        <!-- Fechas y Horas del curso -->
                        <div class="cal-field cg-3">
                            <label>Fecha Inicio</label>
                            <input type="date" name="fecha_inicio" id="calInicio" class="form-control" value="<?= htmlspecialchars($def_inicio) ?>" required>
                        </div>
                        <div class="cal-field cg-3">
                            <label>Fecha Fin</label>
                            <input type="date" name="fecha_fin" id="calFin" class="form-control" value="<?= htmlspecialchars($def_fin) ?>" required>
                        </div>
                        <div class="cal-field cg-3">
                            <label>Centro de Impartición</label>
                            <select name="centro_id" id="calCentro" class="form-control">
                                <option value="">-- Seleccione centro --</option>
                                <?php foreach ($centros as $ce): ?>
                                    <option value="<?= (int)$ce['id'] ?>" <?= (string)$def_sede === (string)$ce['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ce['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="cal-field cg-2">
                            <label>Aula</label>
                            <select name="aula" id="calAula" class="form-control">
                                <option value="">Sin aula</option>
                                <?php foreach ($aulas_opciones as $au): ?>
                                    <option value="<?= htmlspecialchars($au) ?>" <?= ($_POST['aula'] ?? 'Aula Virtual') === $au ? 'selected' : '' ?>><?= htmlspecialchars($au) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="cal-field cg-1" style="grid-column: span 1;">
                            <label>Horas AF</label>
                            <input type="text" id="calHorasAf" class="form-control" value="<?= htmlspecialchars((string)$def_horas) ?>" readonly style="text-align:center; font-weight:800;">
                        </div>

                        <!-- Horario y duración -->
                        <div class="cal-field cg-3">
                            <label>Hora comienzo (0-23)</label>
                            <input type="number" name="hora_comienzo" id="calHoraIni" min="0" max="23" class="form-control" value="<?= htmlspecialchars((string)$def_h_ini) ?>" required>
                        </div>
                        <div class="cal-field cg-3">
                            <label>Minuto comienzo (0-59)</label>
                            <input type="number" name="minuto_comienzo" id="calMinIni" min="0" max="59" class="form-control" value="<?= htmlspecialchars((string)$def_m_ini) ?>" required>
                        </div>
                        <div class="cal-field cg-3">
                            <label>Duración (Horas)</label>
                            <input type="number" name="duracion_horas" id="calDurH" min="0" max="15" class="form-control" value="<?= htmlspecialchars((string)$def_dur_h) ?>" required>
                        </div>
                        <div class="cal-field cg-3">
                            <label>Duración (Minutos)</label>
                            <input type="number" name="duracion_minutos" id="calDurM" min="0" max="59" class="form-control" value="<?= htmlspecialchars((string)$def_dur_m) ?>" required>
                        </div>

                        <!-- Repetición y días -->
                        <div class="cal-field cg-4">
                            <label>Repetir cada</label>
                            <select name="repetir_cada" id="calRepetir" class="form-control">
                                <option value="seleccionados">Días seleccionados</option>
                                <option value="lv">Lunes a Viernes</option>
                                <option value="todos">Todos los días (L-D)</option>
                                <option value="finde">Fines de semana (S-D)</option>
                            </select>
                        </div>
                        <div class="cal-field cg-8">
                            <label>Días de impartición</label>
                            <div class="day-pills">
                                <?php
                                $dayLetters = [1 => 'L', 2 => 'M', 3 => 'X', 4 => 'J', 5 => 'V', 6 => 'S', 7 => 'D'];
                                foreach ($dayLetters as $num => $let):
                                    $checked = $num <= 5;
                                ?>
                                    <label class="day-pill">
                                        <input type="checkbox" name="dia_<?= $num ?>" id="calDia_<?= $num ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                                        <span><?= $let ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Opciones y cálculo en vivo -->
                        <div class="cal-field cg-6">
                            <label>Opciones de publicación</label>
                            <div style="display:flex; flex-wrap:wrap; gap:8px;">
                                <label class="cal-check-pill">
                                    <input type="checkbox" name="publicar" value="1" checked>
                                    <span>Publicar</span>
                                </label>
                                <label class="cal-check-pill">
                                    <input type="checkbox" name="sustituir" value="1">
                                    <span>Sustituir sesiones previas de esta modalidad</span>
                                </label>
                                <label class="cal-check-pill">
                                    <input type="checkbox" name="saltar_festivos" id="calSaltarFestivos" value="1" checked>
                                    <span>Omitir festivos</span>
                                </label>
                            </div>
                        </div>
                        <div class="cal-field cg-6">
                            <label>Previsión de esta programación</label>
                            <div class="calc-summary-box">
                                <div class="calc-metric">
                                    <span>Horario sesión</span>
                                    <strong id="prevHorario">09:00 – 10:30</strong>
                                </div>
                                <div class="calc-metric">
                                    <span>Días programados</span>
                                    <strong id="prevDias">0 días</strong>
                                </div>
                                <div class="calc-metric">
                                    <span>Horas programadas</span>
                                    <strong id="prevHoras">0h 00m</strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="cal-footer">
                        <div style="font-size:0.82rem; color:var(--v2-muted,#64748b);">
                            Las sesiones generadas quedan vinculadas al grupo y actualizan el total de sesiones.
                        </div>
                        <div style="display:flex; gap:10px; flex-wrap:wrap;">
                            <?php if ($grupo_id > 0 && !empty($sesiones_grupo)): ?>
                                <button type="button" onclick="if(confirm('¿Borrar solo las sesiones Presenciales de este grupo?')){ document.getElementById('clearModInput').value='Presencial'; document.getElementById('clearGroupForm').submit(); }"
                                        style="padding:0.65rem 1rem; border-radius:11px; background:#eff6ff; color:#1d4ed8; border:1px solid #93c5fd; font-weight:700; font-size:0.8rem; cursor:pointer;">
                                    🗑️ Borrar Presenciales
                                </button>
                                <button type="button" onclick="if(confirm('¿Borrar solo las sesiones de Teleformación de este grupo?')){ document.getElementById('clearModInput').value='Teleformación'; document.getElementById('clearGroupForm').submit(); }"
                                        style="padding:0.65rem 1rem; border-radius:11px; background:#f0fdfa; color:#0f766e; border:1px solid #5eead4; font-weight:700; font-size:0.8rem; cursor:pointer;">
                                    🗑️ Borrar Teleformación
                                </button>
                                <button type="button" onclick="if(confirm('¿Borrar toda la programación de este grupo?')){ document.getElementById('clearModInput').value=''; document.getElementById('clearGroupForm').submit(); }"
                                        style="padding:0.65rem 1rem; border-radius:11px; background:#fef2f2; color:#dc2626; border:1px solid #fca5a5; font-weight:700; font-size:0.8rem; cursor:pointer;">
                                    🗑️ Borrar Todo
                                </button>
                            <?php endif; ?>
                            <button type="submit" class="btn-primary" style="padding:0.75rem 1.8rem;">
                                ✓ Guardar Programación
                            </button>
                        </div>
                    </div>
                </form>

                <?php if ($grupo_id > 0): ?>
                <form id="clearGroupForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="clear_group">
                    <input type="hidden" name="grupo_id" value="<?= (int)$grupo_id ?>">
                    <input type="hidden" name="clear_modalidad" id="clearModInput" value="">
                </form>
                <?php endif; ?>
            </div>

            <!-- SESIONES PROGRAMADAS DEL GRUPO -->
            <?php if ($grupo_id > 0): ?>
            <div class="cal-card">
                <div class="cal-card-head">
                    <h2>🗓️ Sesiones Programadas del Grupo (<?= count($sesiones_grupo) ?>)</h2>
                    <?php if (!empty($sesiones_grupo)):
                        $totM = array_sum(array_column($sesiones_grupo, 'duracion_minutos'));
                        $totMP = 0; $totMT = 0;
                        foreach ($sesiones_grupo as $sTmp) {
                            $mTmp = MixtaHelper::normalizarModalidadItem($sTmp['modalidad'] ?? 'Presencial', 'Presencial');
                            if ($mTmp === 'Presencial') $totMP += (int)$sTmp['duracion_minutos'];
                            else $totMT += (int)$sTmp['duracion_minutos'];
                        }
                    ?>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                            <?php if ($totMP > 0): ?>
                                <span style="font-size:0.8rem; font-weight:700; color:#1e40af; background:#dbeafe; padding:4px 10px; border-radius:999px; border:1px solid #93c5fd;">
                                    🏫 Presencial: <?= floor($totMP / 60) ?>h <?= $totMP % 60 ?>m
                                </span>
                            <?php endif; ?>
                            <?php if ($totMT > 0): ?>
                                <span style="font-size:0.8rem; font-weight:700; color:#0f766e; background:#ccfbf1; padding:4px 10px; border-radius:999px; border:1px solid #5eead4;">
                                    💻 Teleformación: <?= floor($totMT / 60) ?>h <?= $totMT % 60 ?>m
                                </span>
                            <?php endif; ?>
                            <span style="font-size:0.84rem; font-weight:700; color:#047857; background:#ecfdf5; padding:5px 12px; border-radius:999px; border:1px solid #a7f3d0;">
                                Total: <?= floor($totM / 60) ?>h <?= $totM % 60 ?> min.
                            </span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (empty($sesiones_grupo)): ?>
                    <p style="color:var(--v2-muted,#64748b); text-align:center; padding:1.5rem 0; margin:0;">
                        Este grupo todavía no tiene sesiones programadas. Configura el horario arriba y pulsa <strong>Guardar Programación</strong>.
                    </p>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="ses-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Modalidad</th>
                                    <th>Fecha</th>
                                    <th>Día</th>
                                    <th>Horario</th>
                                    <th>Duración</th>
                                    <th>Centro / Aula</th>
                                    <th>Estado</th>
                                    <th style="text-align:center;">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sesiones_grupo as $idx => $s):
                                    $dow = (int)date('N', strtotime($s['fecha']));
                                    $dh = floor($s['duracion_minutos'] / 60);
                                    $dm = $s['duracion_minutos'] % 60;
                                    $sMod = MixtaHelper::normalizarModalidadItem($s['modalidad'] ?? 'Presencial', 'Presencial');
                                    $isPresS = ($sMod === 'Presencial');
                                ?>
                                    <tr>
                                        <td style="font-weight:700; color:var(--v2-muted,#64748b);"><?= $idx + 1 ?></td>
                                        <td>
                                            <span style="display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:999px; font-size:0.75rem; font-weight:800; background:<?= $isPresS ? '#dbeafe' : '#ccfbf1' ?>; color:<?= $isPresS ? '#1e40af' : '#0f766e' ?>; border:1px solid <?= $isPresS ? '#93c5fd' : '#5eead4' ?>;">
                                                <?= $isPresS ? '🏫 Presencial' : '💻 Teleformación' ?>
                                            </span>
                                        </td>
                                        <td style="font-weight:700;"><?= date('d/m/Y', strtotime($s['fecha'])) ?></td>
                                        <td><?= $dias_nombres_es[$dow] ?? '' ?></td>
                                        <td style="font-family:var(--v2-font-mono,monospace); font-weight:600;">
                                            <?= substr($s['hora_inicio'], 0, 5) ?> – <?= substr($s['hora_fin'], 0, 5) ?>
                                        </td>
                                        <td><?= $dh ?>h <?= sprintf('%02d', $dm) ?>m</td>
                                        <td><?= htmlspecialchars(trim(($s['centro_nombre'] ?: 'Centro') . ($s['aula'] ? ' · ' . $s['aula'] : ''))) ?></td>
                                        <td>
                                            <?= $s['publicado'] ? '<span style="color:#047857;font-weight:700;">● Publicada</span>' : '<span style="color:#64748b;font-weight:600;">○ Borrador</span>' ?>
                                        </td>
                                        <td style="text-align:center;">
                                            <form method="POST" style="margin:0; display:inline;" onsubmit="return confirm('¿Eliminar esta sesión puntual?');">
                                                <input type="hidden" name="action" value="delete_session">
                                                <input type="hidden" name="grupo_id" value="<?= (int)$grupo_id ?>">
                                                <input type="hidden" name="session_id" value="<?= (int)$s['id'] ?>">
                                                <button type="submit" style="padding:4px 9px; border-radius:6px; border:1px solid #fecaca; background:#fef2f2; color:#dc2626; font-size:0.75rem; font-weight:700; cursor:pointer;">Eliminar</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<script>
const GRUPOS_DATA = <?= json_encode($grupos_js, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const FESTIVOS_SET = new Set(<?= json_encode(array_values($festivos_all)) ?>);

const selGrupo = document.getElementById('calGrupoSelect');
const inpIni = document.getElementById('calInicio');
const inpFin = document.getElementById('calFin');
const selCentro = document.getElementById('calCentro');
const inpHorasAf = document.getElementById('calHorasAf');
const inpH = document.getElementById('calHoraIni');
const inpM = document.getElementById('calMinIni');
const inpDurH = document.getElementById('calDurH');
const inpDurM = document.getElementById('calDurM');
const selRepetir = document.getElementById('calRepetir');
const chkFestivos = document.getElementById('calSaltarFestivos');
const pillYaProg = document.getElementById('yaProgramadoPill');
const btnVerPdf = document.getElementById('btnVerCalPdf');
const mixtaDesgloseBox = document.getElementById('mixtaCalDesglose');
const selAula = document.getElementById('calAula');

function pad2(n) { return String(Math.max(0, parseInt(n, 10) || 0)).padStart(2, '0'); }

document.querySelectorAll('input[name="modalidad_sesion"]').forEach(r => {
    r.addEventListener('change', function() {
        if (!selAula) return;
        if (this.value === 'Teleformación') {
            selAula.value = 'Aula Virtual';
        } else if (selAula.value === 'Aula Virtual') {
            selAula.value = 'Aula 1';
        }
    });
});

function updateGroupSummary(gid, fillFields) {
    const g = GRUPOS_DATA[gid];
    if (!g) {
        pillYaProg.textContent = 'Seleccione un grupo...';
        pillYaProg.classList.remove('ok');
        if (btnVerPdf) btnVerPdf.style.display = 'none';
        if (mixtaDesgloseBox) mixtaDesgloseBox.style.display = 'none';
        return;
    }
    const ph = Math.floor(g.prog_min / 60);
    const pm = g.prog_min % 60;
    pillYaProg.textContent = `Programado: ${ph}h ${pm}m / ${g.horas || 0}h (${g.modalidad})`;
    pillYaProg.classList.toggle('ok', g.prog_min > 0 && Math.abs((g.prog_min / 60) - (g.horas || 0)) < 0.1);

    if (mixtaDesgloseBox) {
        if (g.es_mixta || (g.prog_p_min > 0 && g.prog_t_min > 0)) {
            const pH = Math.round((g.prog_p_min / 60) * 100) / 100;
            const tH = Math.round((g.prog_t_min / 60) * 100) / 100;
            const totH = Math.round((g.prog_min / 60) * 100) / 100;
            const okP = !g.obj_p || Math.abs(pH - g.obj_p) < 0.05;
            const okT = !g.obj_t || Math.abs(tH - g.obj_t) < 0.05;
            const okTot = !g.horas || Math.abs(totH - g.horas) < 0.05;
            mixtaDesgloseBox.style.display = 'flex';
            mixtaDesgloseBox.innerHTML = `
                <strong style="color:#0f172a;">📊 Cuadre Mixto:</strong>
                <span style="font-weight:700; color:${okP ? '#047857' : '#b45309'};">🏫 Presencial: ${pH}h${g.obj_p ? ' / ' + g.obj_p + 'h' : ''} ${okP ? '✓' : '⚠'}</span>
                <span style="color:#cbd5e1;">|</span>
                <span style="font-weight:700; color:${okT ? '#047857' : '#b45309'};">💻 Teleformación: ${tH}h${g.obj_t ? ' / ' + g.obj_t + 'h' : ''} ${okT ? '✓' : '⚠'}</span>
                <span style="color:#cbd5e1;">|</span>
                <span style="font-weight:700; color:${okTot ? '#047857' : '#b45309'};">Total: ${totH}h / ${g.horas || 0}h ${okTot ? '✓' : '⚠'}</span>
            `;
        } else {
            mixtaDesgloseBox.style.display = 'none';
        }
    }

    if (btnVerPdf) {
        btnVerPdf.href = 'pdf_calendario_grupo.php?grupo_id=' + gid;
        btnVerPdf.style.display = 'inline-flex';
    }
    if (fillFields) {
        if (g.fecha_inicio) inpIni.value = g.fecha_inicio;
        if (g.fecha_fin) inpFin.value = g.fecha_fin;
        if (g.sede_id && selCentro) selCentro.value = String(g.sede_id);
        if (inpHorasAf) inpHorasAf.value = g.horas || '';
        for (let d = 1; d <= 7; d++) {
            const cb = document.getElementById('calDia_' + d);
            if (cb && g.dias && typeof g.dias[d] !== 'undefined') cb.checked = !!g.dias[d];
        }
        if (g.horario_desde && g.horario_desde.includes(':')) {
            const [hh, mm] = g.horario_desde.split(':');
            inpH.value = parseInt(hh, 10) || 9;
            inpM.value = parseInt(mm, 10) || 0;
        }
    }
    recalcularPrevision();
}

function recalcularPrevision() {
    const h = Math.max(0, Math.min(23, parseInt(inpH.value, 10) || 0));
    const m = Math.max(0, Math.min(59, parseInt(inpM.value, 10) || 0));
    const dh = Math.max(0, parseInt(inpDurH.value, 10) || 0);
    const dm = Math.max(0, parseInt(inpDurM.value, 10) || 0);
    const durMin = (dh * 60) + dm;

    const endTotal = (h * 60 + m + durMin) % 1440;
    document.getElementById('prevHorario').textContent = `${pad2(h)}:${pad2(m)} – ${pad2(Math.floor(endTotal / 60))}:${pad2(endTotal % 60)}`;

    if (!inpIni.value || !inpFin.value || inpFin.value < inpIni.value || durMin <= 0) {
        document.getElementById('prevDias').textContent = '0 días';
        document.getElementById('prevHoras').textContent = '0h 00m';
        return;
    }

    const mode = selRepetir.value;
    const activeDays = new Set();
    if (mode === 'todos') { [1,2,3,4,5,6,7].forEach(d => activeDays.add(d)); }
    else if (mode === 'lv') { [1,2,3,4,5].forEach(d => activeDays.add(d)); }
    else if (mode === 'finde') { [6,7].forEach(d => activeDays.add(d)); }
    else {
        for (let d = 1; d <= 7; d++) {
            const cb = document.getElementById('calDia_' + d);
            if (cb && cb.checked) activeDays.add(d);
        }
    }

    const [y1, mo1, d1] = inpIni.value.split('-').map(Number);
    const [y2, mo2, d2] = inpFin.value.split('-').map(Number);
    const cur = new Date(y1, mo1 - 1, d1);
    const end = new Date(y2, mo2 - 1, d2);
    let count = 0;
    const skipFest = chkFestivos && chkFestivos.checked;

    while (cur <= end) {
        const jsDow = cur.getDay();
        const isoDow = jsDow === 0 ? 7 : jsDow;
        const isoDate = `${cur.getFullYear()}-${pad2(cur.getMonth() + 1)}-${pad2(cur.getDate())}`;
        if (activeDays.has(isoDow) && !(skipFest && FESTIVOS_SET.has(isoDate))) {
            count++;
        }
        cur.setDate(cur.getDate() + 1);
    }

    const totMin = count * durMin;
    document.getElementById('prevDias').textContent = count + (count === 1 ? ' día' : ' días');
    document.getElementById('prevHoras').textContent = `${Math.floor(totMin / 60)}h ${pad2(totMin % 60)}m`;
}

if (selGrupo) {
    selGrupo.addEventListener('change', function() {
        const gid = parseInt(this.value, 10) || 0;
        if (gid > 0) {
            // Recargar para ver también las sesiones ya guardadas de ese grupo
            window.location.href = 'programar_calendario.php?grupo_id=' + gid;
        } else {
            updateGroupSummary(0, false);
        }
    });
}

if (selRepetir) {
    selRepetir.addEventListener('change', function() {
        const m = this.value;
        if (m === 'lv' || m === 'todos' || m === 'finde') {
            for (let d = 1; d <= 7; d++) {
                const cb = document.getElementById('calDia_' + d);
                if (!cb) continue;
                cb.checked = (m === 'todos') || (m === 'lv' && d <= 5) || (m === 'finde' && d >= 6);
            }
        }
        recalcularPrevision();
    });
}

[inpIni, inpFin, inpH, inpM, inpDurH, inpDurM, chkFestivos].forEach(el => {
    if (el) el.addEventListener('input', recalcularPrevision);
    if (el) el.addEventListener('change', recalcularPrevision);
});
for (let d = 1; d <= 7; d++) {
    const cb = document.getElementById('calDia_' + d);
    if (cb) cb.addEventListener('change', recalcularPrevision);
}

// Init
if (selGrupo && selGrupo.value) {
    updateGroupSummary(parseInt(selGrupo.value, 10), <?= $_SERVER['REQUEST_METHOD'] === 'POST' ? 'false' : 'true' ?>);
} else {
    recalcularPrevision();
}
</script>
</body>
</html>
