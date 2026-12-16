<?php
// rendimiento_usuarios.php — Panel de Rendimiento y Actividad de Usuarios de la Intranet (Solo Admin)
require_once 'includes/auth.php';
require_permission([ROLE_ADMIN]);

// --- 1. Filtros de fecha y búsqueda ---
$preset = $_GET['preset'] ?? '';
$fecha_desde = $_GET['fecha_desde'] ?? '';
$fecha_hasta = $_GET['fecha_hasta'] ?? '';

if ($preset === 'hoy') {
    $fecha_desde = date('Y-m-d');
    $fecha_hasta = date('Y-m-d');
} elseif ($preset === '7d') {
    $fecha_desde = date('Y-m-d', strtotime('-6 days'));
    $fecha_hasta = date('Y-m-d');
} elseif ($preset === '30d') {
    $fecha_desde = date('Y-m-d', strtotime('-29 days'));
    $fecha_hasta = date('Y-m-d');
} elseif ($preset === 'mes') {
    $fecha_desde = date('Y-m-01');
    $fecha_hasta = date('Y-m-d');
} elseif ($preset === 'anio') {
    $fecha_desde = date('Y-01-01');
    $fecha_hasta = date('Y-m-d');
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_desde)) {
    $fecha_desde = date('Y-m-d', strtotime('-29 days'));
    if ($preset === '') $preset = '30d';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_hasta)) {
    $fecha_hasta = date('Y-m-d');
}
if ($fecha_desde > $fecha_hasta) {
    $tmp = $fecha_desde;
    $fecha_desde = $fecha_hasta;
    $fecha_hasta = $tmp;
}

$rol_filtro = isset($_GET['rol_id']) ? (int)$_GET['rol_id'] : 0;
$solo_activos = isset($_GET['estado']) ? $_GET['estado'] : 'activos'; // 'activos' | 'todos'
$busqueda = trim($_GET['q'] ?? '');
$orden = $_GET['orden'] ?? 'puntuacion';

$dt_desde = $fecha_desde . ' 00:00:00';
$dt_hasta = $fecha_hasta . ' 23:59:59';

// --- 2. Cargar roles y usuarios ---
$roles = [];
try {
    $roles = $pdo->query("SELECT id, nombre FROM roles ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$usuarios = [];
try {
    $sqlU = "SELECT u.id, u.username, u.nombre, u.apellidos, u.email, u.rol_id, u.activo, r.nombre as rol_nombre
             FROM usuarios u
             LEFT JOIN roles r ON u.rol_id = r.id
             WHERE 1=1";
    $paramsU = [];
    if ($rol_filtro > 0) {
        $sqlU .= " AND u.rol_id = ?";
        $paramsU[] = $rol_filtro;
    }
    if ($solo_activos === 'activos') {
        $sqlU .= " AND u.activo = 1";
    }
    if ($busqueda !== '') {
        $sqlU .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellidos LIKE ? OR CONCAT_WS(' ', u.nombre, u.apellidos) LIKE ? OR u.email LIKE ?)";
        $like = "%$busqueda%";
        array_push($paramsU, $like, $like, $like, $like, $like);
    }
    $sqlU .= " ORDER BY u.nombre ASC, u.apellidos ASC";
    $stU = $pdo->prepare($sqlU);
    $stU->execute($paramsU);
    $usuarios = $stU->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// --- 3. Métricas agregadas por usuario ---
$audit_map = [];
$audit_last_overall = [];
$daily_activity = [];
try {
    $stA = $pdo->prepare("
        SELECT usuario_id,
               COUNT(*) as total_acciones,
               COUNT(DISTINCT DATE(fecha)) as dias_activos,
               SUM(CASE WHEN UPPER(accion) LIKE '%LOGIN%' AND UPPER(accion) NOT LIKE '%FAIL%' AND UPPER(accion) NOT LIKE '%DENIED%' THEN 1 ELSE 0 END) as logins,
               SUM(CASE WHEN UPPER(accion) IN ('ACCESS_DENIED', 'LOGIN_FAILED') THEN 1 ELSE 0 END) as alertas,
               MAX(fecha) as ultima_accion_rango
        FROM audit_log
        WHERE usuario_id IS NOT NULL AND fecha >= ? AND fecha <= ?
        GROUP BY usuario_id
    ");
    $stA->execute([$dt_desde, $dt_hasta]);
    foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $audit_map[(int)$row['usuario_id']] = $row;
    }

    $stLast = $pdo->query("SELECT usuario_id, MAX(fecha) as ultima_global FROM audit_log WHERE usuario_id IS NOT NULL GROUP BY usuario_id");
    foreach ($stLast->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $audit_last_overall[(int)$row['usuario_id']] = $row['ultima_global'];
    }

    $stDaily = $pdo->prepare("
        SELECT DATE(fecha) as dia, COUNT(*) as total
        FROM audit_log
        WHERE usuario_id IS NOT NULL AND fecha >= ? AND fecha <= ?
        GROUP BY DATE(fecha)
        ORDER BY dia ASC
    ");
    $stDaily->execute([$dt_desde, $dt_hasta]);
    foreach ($stDaily->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $daily_activity[$row['dia']] = (int)$row['total'];
    }
} catch (Throwable $e) {}

// Llamadas y seguimientos (tutorias_seguimiento)
$llamadas_map = [];
try {
    $stL = $pdo->prepare("
        SELECT usuario_id,
               COUNT(*) as total_llamadas,
               SUM(CASE WHEN resultado IN ('Interesado', 'Cita concertada') THEN 1 ELSE 0 END) as positivas,
               MAX(fecha) as ultima_llamada
        FROM tutorias_seguimiento
        WHERE usuario_id IS NOT NULL AND fecha >= ? AND fecha <= ?
        GROUP BY usuario_id
    ");
    $stL->execute([$fecha_desde, $dt_hasta]);
    foreach ($stL->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $llamadas_map[(int)$row['usuario_id']] = $row;
    }
} catch (Throwable $e) {}

// Matrículas captadas por comercial (comprobando columna de fecha disponible)
$matriculas_map = [];
try {
    $colsMat = $pdo->query("SHOW COLUMNS FROM matriculas")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('comercial_id', $colsMat, true)) {
        $dateCol = null;
        foreach (['fecha_matricula', 'fecha_inscripcion', 'created_at', 'fecha_alta', 'fecha'] as $cand) {
            if (in_array($cand, $colsMat, true)) {
                $dateCol = $cand;
                break;
            }
        }
        if ($dateCol) {
            $stM = $pdo->prepare("
                SELECT comercial_id as uid, COUNT(*) as total_matriculas
                FROM matriculas
                WHERE comercial_id IS NOT NULL AND `$dateCol` >= ? AND `$dateCol` <= ?
                GROUP BY comercial_id
            ");
            $stM->execute([$fecha_desde, $dt_hasta]);
        } else {
            $stM = $pdo->query("SELECT comercial_id as uid, COUNT(*) as total_matriculas FROM matriculas WHERE comercial_id IS NOT NULL GROUP BY comercial_id");
        }
        foreach ($stM->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $matriculas_map[(int)$row['uid']] = (int)$row['total_matriculas'];
        }
    }
} catch (Throwable $e) {}

// Documentos subidos (documentos_alumno)
$docs_map = [];
try {
    $stD = $pdo->prepare("
        SELECT usuario_id, COUNT(*) as total_docs
        FROM documentos_alumno
        WHERE usuario_id IS NOT NULL AND fecha_subida >= ? AND fecha_subida <= ?
        GROUP BY usuario_id
    ");
    $stD->execute([$dt_desde, $dt_hasta]);
    foreach ($stD->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $docs_map[(int)$row['usuario_id']] = (int)$row['total_docs'];
    }
} catch (Throwable $e) {}

// Grupos asignados (tutor / tutor 2 / técnico)
$grupos_map = [];
try {
    $stG = $pdo->query("
        SELECT tutor_id as uid, COUNT(*) as cnt FROM grupos WHERE tutor_id IS NOT NULL GROUP BY tutor_id
        UNION ALL
        SELECT tutor_id_2 as uid, COUNT(*) as cnt FROM grupos WHERE tutor_id_2 IS NOT NULL GROUP BY tutor_id_2
        UNION ALL
        SELECT tecnico_id as uid, COUNT(*) as cnt FROM grupos WHERE tecnico_id IS NOT NULL GROUP BY tecnico_id
    ");
    foreach ($stG->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $uid = (int)$row['uid'];
        $grupos_map[$uid] = ($grupos_map[$uid] ?? 0) + (int)$row['cnt'];
    }
} catch (Throwable $e) {}

// Incidencias reportadas
$inc_map = [];
try {
    $stI = $pdo->prepare("
        SELECT usuario_id, COUNT(*) as total_inc
        FROM incidencias_seguridad
        WHERE usuario_id IS NOT NULL AND fecha_reporte >= ? AND fecha_reporte <= ?
        GROUP BY usuario_id
    ");
    $stI->execute([$dt_desde, $dt_hasta]);
    foreach ($stI->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $inc_map[(int)$row['usuario_id']] = (int)$row['total_inc'];
    }
} catch (Throwable $e) {}

// --- 4. Construir dataset unificado ---
$rows = [];
$kpi = [
    'total_usuarios' => count($usuarios),
    'usuarios_con_actividad' => 0,
    'total_acciones' => 0,
    'total_logins' => 0,
    'total_llamadas' => 0,
    'total_positivas' => 0,
    'total_matriculas' => 0,
    'total_docs' => 0,
];

$max_score = 1;
foreach ($usuarios as $u) {
    $uid = (int)$u['id'];
    $a = $audit_map[$uid] ?? [];
    $l = $llamadas_map[$uid] ?? [];

    $acciones = (int)($a['total_acciones'] ?? 0);
    $logins = (int)($a['logins'] ?? 0);
    $dias_activos = (int)($a['dias_activos'] ?? 0);
    $alertas = (int)($a['alertas'] ?? 0);
    $llamadas = (int)($l['total_llamadas'] ?? 0);
    $positivas = (int)($l['positivas'] ?? 0);
    $matriculas = (int)($matriculas_map[$uid] ?? 0);
    $docs = (int)($docs_map[$uid] ?? 0);
    $grupos = (int)($grupos_map[$uid] ?? 0);
    $incidencias = (int)($inc_map[$uid] ?? 0);

    $ultima = $a['ultima_accion_rango'] ?? ($audit_last_overall[$uid] ?? ($l['ultima_llamada'] ?? null));

    // Puntuación compuesta de rendimiento operativo en el periodo
    $score = $acciones + ($llamadas * 3) + ($matriculas * 10) + ($docs * 4);
    if ($score > $max_score) $max_score = $score;

    if ($acciones > 0 || $llamadas > 0 || $matriculas > 0 || $docs > 0) {
        $kpi['usuarios_con_actividad']++;
    }
    $kpi['total_acciones'] += $acciones;
    $kpi['total_logins'] += $logins;
    $kpi['total_llamadas'] += $llamadas;
    $kpi['total_positivas'] += $positivas;
    $kpi['total_matriculas'] += $matriculas;
    $kpi['total_docs'] += $docs;

    $fullName = trim(($u['nombre'] ?? '') . ' ' . ($u['apellidos'] ?? ''));
    if ($fullName === '') $fullName = $u['username'];

    $rows[] = [
        'id' => $uid,
        'username' => $u['username'],
        'nombre_completo' => $fullName,
        'email' => $u['email'] ?? '',
        'rol_id' => (int)$u['rol_id'],
        'rol_nombre' => $u['rol_nombre'] ?: 'Sin rol',
        'activo' => (int)$u['activo'],
        'ultima_actividad' => $ultima,
        'dias_activos' => $dias_activos,
        'logins' => $logins,
        'acciones' => $acciones,
        'alertas' => $alertas,
        'llamadas' => $llamadas,
        'positivas' => $positivas,
        'matriculas' => $matriculas,
        'docs' => $docs,
        'grupos' => $grupos,
        'incidencias' => $incidencias,
        'score' => $score,
    ];
}

// Ordenación
usort($rows, function($x, $y) use ($orden) {
    switch ($orden) {
        case 'acciones':   return $y['acciones'] <=> $x['acciones'];
        case 'llamadas':   return $y['llamadas'] <=> $x['llamadas'];
        case 'matriculas': return $y['matriculas'] <=> $x['matriculas'];
        case 'docs':       return $y['docs'] <=> $x['docs'];
        case 'logins':     return $y['logins'] <=> $x['logins'];
        case 'nombre':     return strcasecmp($x['nombre_completo'], $y['nombre_completo']);
        default:           return $y['score'] <=> $x['score'];
    }
});

// --- 5. Exportación CSV ---
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rendimiento_usuarios_' . $fecha_desde . '_a_' . $fecha_hasta . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM UTF-8 para Excel
    fputcsv($out, [
        'ID', 'Nombre', 'Usuario', 'Email', 'Rol', 'Estado',
        'Ultima actividad', 'Dias activos', 'Inicios sesion', 'Acciones intranet',
        'Llamadas / Seg.', 'Llamadas positivas', 'Matriculas', 'Docs subidos',
        'Grupos asignados', 'Alertas seguridad', 'Indice rendimiento'
    ], ';');
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'], $r['nombre_completo'], $r['username'], $r['email'], $r['rol_nombre'],
            $r['activo'] ? 'Activo' : 'Inactivo',
            $r['ultima_actividad'] ?: 'Sin registros',
            $r['dias_activos'], $r['logins'], $r['acciones'],
            $r['llamadas'], $r['positivas'], $r['matriculas'], $r['docs'],
            $r['grupos'], $r['alertas'], $r['score']
        ], ';');
    }
    fclose($out);
    exit();
}

// --- 6. Endpoint AJAX ligero para el modal de detalle de un usuario ---
if (isset($_GET['ajax_user']) && (int)$_GET['ajax_user'] > 0) {
    header('Content-Type: application/json; charset=utf-8');
    $targetUid = (int)$_GET['ajax_user'];
    $ult_audit = [];
    $ult_llamadas = [];
    $resumen_entidades = [];
    try {
        $st1 = $pdo->prepare("SELECT accion, entidad, registro_id, ip, fecha FROM audit_log WHERE usuario_id = ? AND fecha >= ? AND fecha <= ? ORDER BY fecha DESC LIMIT 15");
        $st1->execute([$targetUid, $dt_desde, $dt_hasta]);
        $ult_audit = $st1->fetchAll(PDO::FETCH_ASSOC);

        $st2 = $pdo->prepare("SELECT entidad, COUNT(*) as total FROM audit_log WHERE usuario_id = ? AND fecha >= ? AND fecha <= ? GROUP BY entidad ORDER BY total DESC LIMIT 8");
        $st2->execute([$targetUid, $dt_desde, $dt_hasta]);
        $resumen_entidades = $st2->fetchAll(PDO::FETCH_ASSOC);

        $st3 = $pdo->prepare("SELECT fecha, tipo, resultado, notas FROM tutorias_seguimiento WHERE usuario_id = ? AND fecha >= ? AND fecha <= ? ORDER BY fecha DESC LIMIT 10");
        $st3->execute([$targetUid, $fecha_desde, $dt_hasta]);
        $ult_llamadas = $st3->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    echo json_encode([
        'success' => true,
        'audit' => $ult_audit,
        'entidades' => $resumen_entidades,
        'llamadas' => $ult_llamadas
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// Preparar serie diaria (máximo últimos 31 días del rango para que el gráfico sea legible)
$chart_days = [];
$start_ts = strtotime($fecha_desde);
$end_ts = strtotime($fecha_hasta);
$span_days = (int)round(($end_ts - $start_ts) / 86400);
$chart_start_ts = $span_days > 30 ? strtotime('-30 days', $end_ts) : $start_ts;
$max_daily = 1;
for ($ts = $chart_start_ts; $ts <= $end_ts; $ts += 86400) {
    $dKey = date('Y-m-d', $ts);
    $val = $daily_activity[$dKey] ?? 0;
    if ($val > $max_daily) $max_daily = $val;
    $chart_days[] = ['fecha' => $dKey, 'label' => date('d/m', $ts), 'total' => $val];
}

$top_users = array_slice(array_filter($rows, function($r) { return $r['score'] > 0; }), 0, 8);

function tiempo_relativo($datetime) {
    if (empty($datetime)) return 'Sin actividad';
    $ts = strtotime($datetime);
    if (!$ts) return $datetime;
    $diff = time() - $ts;
    if ($diff < 60) return 'Hace un momento';
    if ($diff < 3600) return 'Hace ' . floor($diff / 60) . ' min';
    if ($diff < 86400) return 'Hace ' . floor($diff / 3600) . ' h';
    $dias = floor($diff / 86400);
    if ($dias === 1) return 'Ayer';
    if ($dias < 30) return 'Hace ' . $dias . ' días';
    return date('d/m/Y', $ts);
}

$qs_base = http_build_query([
    'fecha_desde' => $fecha_desde,
    'fecha_hasta' => $fecha_hasta,
    'rol_id' => $rol_filtro,
    'estado' => $solo_activos,
    'q' => $busqueda,
    'orden' => $orden
]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rendimiento de Usuarios - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .perf-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .perf-header h1 {
            margin: 0;
            font-size: 1.65rem;
            font-weight: 800;
            color: var(--text-color);
        }
        .perf-header p {
            margin: 0.25rem 0 0;
            color: var(--text-muted);
            font-size: 0.9rem;
        }
        .preset-pills {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
            margin-bottom: 1rem;
        }
        .preset-pill {
            padding: 6px 13px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 600;
            text-decoration: none;
            background: var(--card-bg);
            color: var(--text-muted);
            border: 1px solid var(--border-color);
            transition: all 0.15s ease;
        }
        .preset-pill:hover, .preset-pill.active {
            background: var(--primary-color);
            color: #fff;
            border-color: var(--primary-color);
        }
        .filter-card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 1.25rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 0.85rem;
            align-items: end;
        }
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .kpi-card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 1.15rem 1.25rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }
        .kpi-label {
            font-size: 0.76rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--text-muted);
        }
        .kpi-value {
            font-size: 1.75rem;
            font-weight: 800;
            color: var(--text-color);
            line-height: 1.1;
        }
        .kpi-sub {
            font-size: 0.78rem;
            color: var(--text-muted);
        }
        .charts-grid {
            display: grid;
            grid-template-columns: 1.15fr 1fr;
            gap: 1.25rem;
            margin-bottom: 1.5rem;
        }
        @media (max-width: 1024px) {
            .charts-grid { grid-template-columns: 1fr; }
        }
        .panel-card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 1.25rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .panel-card h3 {
            margin: 0 0 1rem;
            font-size: 0.98rem;
            font-weight: 700;
            color: var(--text-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .daily-bars {
            display: flex;
            align-items: flex-end;
            gap: 4px;
            height: 170px;
            padding-top: 12px;
            border-bottom: 1px solid var(--border-color);
        }
        .daily-bar-col {
            flex: 1;
            min-width: 8px;
            display: flex;
            flex-direction: column;
            align-items: center;
            height: 100%;
            justify-content: flex-end;
            position: relative;
        }
        .daily-bar {
            width: 100%;
            max-width: 24px;
            background: linear-gradient(180deg, #2563eb 0%, #60a5fa 100%);
            border-radius: 4px 4px 0 0;
            min-height: 2px;
            transition: opacity 0.15s;
        }
        .daily-bar:hover { opacity: 0.8; }
        .daily-bar-lbl {
            font-size: 0.62rem;
            color: var(--text-muted);
            margin-top: 5px;
            white-space: nowrap;
        }
        .top-row {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }
        .top-name {
            width: 150px;
            font-size: 0.82rem;
            font-weight: 600;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            color: var(--text-color);
        }
        .top-bar-wrap {
            flex: 1;
            height: 10px;
            background: rgba(148, 163, 184, 0.2);
            border-radius: 999px;
            overflow: hidden;
        }
        .top-bar-fill {
            height: 100%;
            border-radius: 999px;
            background: linear-gradient(90deg, #0ea5e9, #2563eb);
        }
        .top-val {
            width: 58px;
            text-align: right;
            font-size: 0.78rem;
            font-weight: 700;
            color: var(--text-muted);
        }
        .table-wrap {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            overflow-x: auto;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .perf-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.84rem;
            min-width: 1020px;
        }
        .perf-table th, .perf-table td {
            padding: 0.85rem 0.9rem;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
        }
        .perf-table th {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-weight: 700;
            color: var(--text-muted);
            background: rgba(148, 163, 184, 0.08);
            white-space: nowrap;
        }
        .perf-table tr:hover td {
            background: rgba(37, 99, 235, 0.04);
        }
        .user-cell {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .user-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: linear-gradient(135deg, #2563eb, #0ea5e9);
            color: #fff;
            font-weight: 700;
            font-size: 0.8rem;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .role-pill {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.7rem;
            font-weight: 700;
            background: rgba(37, 99, 235, 0.12);
            color: #2563eb;
        }
        .level-badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
        }
        .lvl-high { background: #dcfce7; color: #166534; }
        .lvl-med  { background: #dbeafe; color: #1d4ed8; }
        .lvl-low  { background: #fef3c7; color: #92400e; }
        .lvl-none { background: #f1f5f9; color: #64748b; }
        .num-cell { font-weight: 700; text-align: center !important; }
        .metric-link {
            color: #2563eb;
            text-decoration: none;
            font-weight: 700;
        }
        .metric-link:hover { text-decoration: underline; }
        .btn-detail {
            padding: 5px 10px;
            border-radius: 7px;
            font-size: 0.76rem;
            font-weight: 600;
            border: 1px solid var(--border-color);
            background: var(--card-bg);
            color: var(--text-color);
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-detail:hover {
            border-color: var(--primary-color);
            color: var(--primary-color);
        }
        /* Modal */
        .modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: var(--card-bg);
            color: var(--text-color);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            width: 100%;
            max-width: 780px;
            max-height: 85vh;
            overflow-y: auto;
            padding: 1.5rem;
            box-shadow: 0 20px 50px rgba(0,0,0,0.25);
        }
        .modal-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 0.9rem;
            border-bottom: 1px solid var(--border-color);
            margin-bottom: 1rem;
        }
        .chip-row {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 1rem;
        }
        .entity-chip {
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 0.76rem;
            font-weight: 600;
            background: rgba(37, 99, 235, 0.1);
            color: #1d4ed8;
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <div class="perf-header">
            <div>
                <h1>Rendimiento de Usuarios</h1>
                <p>Control de actividad, llamadas, matrículas, documentación y accesos por usuario (<?= date('d/m/Y', strtotime($fecha_desde)) ?> – <?= date('d/m/Y', strtotime($fecha_hasta)) ?>)</p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="rendimiento_usuarios.php?<?= htmlspecialchars($qs_base) ?>&export=csv" class="btn btn-primary" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                    ⬇️ Exportar CSV
                </a>
                <a href="auditoria.php?fecha_desde=<?= urlencode($fecha_desde) ?>&fecha_hasta=<?= urlencode($fecha_hasta) ?>" class="btn-detail" style="padding:8px 14px;">
                    🛡️ Ver Auditoría ISO
                </a>
            </div>
        </div>

        <!-- Presets rápidos -->
        <div class="preset-pills">
            <?php
            $presets = [
                'hoy'  => 'Hoy',
                '7d'   => 'Últimos 7 días',
                '30d'  => 'Últimos 30 días',
                'mes'  => 'Este mes',
                'anio' => 'Este año'
            ];
            foreach ($presets as $k => $lbl):
                $pQs = http_build_query(['preset' => $k, 'rol_id' => $rol_filtro, 'estado' => $solo_activos, 'q' => $busqueda, 'orden' => $orden]);
            ?>
                <a href="rendimiento_usuarios.php?<?= $pQs ?>" class="preset-pill <?= $preset === $k ? 'active' : '' ?>"><?= $lbl ?></a>
            <?php endforeach; ?>
        </div>

        <!-- Filtros -->
        <div class="filter-card">
            <form method="GET" class="filter-grid">
                <div class="form-group" style="margin:0;">
                    <label>Desde:</label>
                    <input type="date" name="fecha_desde" class="form-control" value="<?= htmlspecialchars($fecha_desde) ?>">
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Hasta:</label>
                    <input type="date" name="fecha_hasta" class="form-control" value="<?= htmlspecialchars($fecha_hasta) ?>">
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Perfil / Rol:</label>
                    <select name="rol_id" class="form-control">
                        <option value="0">Todos los roles</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= (int)$r['id'] ?>" <?= $rol_filtro === (int)$r['id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Estado cuenta:</label>
                    <select name="estado" class="form-control">
                        <option value="activos" <?= $solo_activos === 'activos' ? 'selected' : '' ?>>Solo activos</option>
                        <option value="todos" <?= $solo_activos === 'todos' ? 'selected' : '' ?>>Todos</option>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Ordenar por:</label>
                    <select name="orden" class="form-control">
                        <option value="puntuacion" <?= $orden === 'puntuacion' ? 'selected' : '' ?>>Índice de rendimiento</option>
                        <option value="acciones" <?= $orden === 'acciones' ? 'selected' : '' ?>>Acciones intranet</option>
                        <option value="llamadas" <?= $orden === 'llamadas' ? 'selected' : '' ?>>Llamadas / seguimientos</option>
                        <option value="matriculas" <?= $orden === 'matriculas' ? 'selected' : '' ?>>Matrículas captadas</option>
                        <option value="docs" <?= $orden === 'docs' ? 'selected' : '' ?>>Documentos subidos</option>
                        <option value="logins" <?= $orden === 'logins' ? 'selected' : '' ?>>Inicios de sesión</option>
                        <option value="nombre" <?= $orden === 'nombre' ? 'selected' : '' ?>>Nombre A-Z</option>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label>Buscar usuario:</label>
                    <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($busqueda) ?>" placeholder="Nombre, @usuario...">
                </div>
                <div>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Aplicar filtros</button>
                </div>
            </form>
        </div>

        <!-- KPIs -->
        <div class="kpi-grid">
            <div class="kpi-card">
                <span class="kpi-label">Usuarios con actividad</span>
                <span class="kpi-value"><?= $kpi['usuarios_con_actividad'] ?> <span style="font-size:1rem; font-weight:500; color:var(--text-muted);">/ <?= $kpi['total_usuarios'] ?></span></span>
                <span class="kpi-sub"><?= $kpi['total_logins'] ?> inicios de sesión en el periodo</span>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Acciones en Intranet</span>
                <span class="kpi-value"><?= number_format($kpi['total_acciones'], 0, ',', '.') ?></span>
                <span class="kpi-sub">Registros auditados de actividad</span>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Llamadas y Seguimientos</span>
                <span class="kpi-value"><?= number_format($kpi['total_llamadas'], 0, ',', '.') ?></span>
                <span class="kpi-sub"><?= $kpi['total_positivas'] ?> con resultado positivo / cita</span>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Matrículas Captadas</span>
                <span class="kpi-value"><?= number_format($kpi['total_matriculas'], 0, ',', '.') ?></span>
                <span class="kpi-sub">Atribuidas a comerciales en el periodo</span>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Documentos Subidos</span>
                <span class="kpi-value"><?= number_format($kpi['total_docs'], 0, ',', '.') ?></span>
                <span class="kpi-sub">Documentación de alumnos incorporada</span>
            </div>
        </div>

        <!-- Gráficos -->
        <div class="charts-grid">
            <div class="panel-card">
                <h3>
                    <span>Actividad diaria del equipo</span>
                    <span style="font-size:0.75rem; font-weight:500; color:var(--text-muted);">Últimos <?= count($chart_days) ?> días</span>
                </h3>
                <div class="daily-bars">
                    <?php
                    $stepLbl = count($chart_days) > 15 ? 3 : 1;
                    foreach ($chart_days as $idx => $cd):
                        $hPct = $cd['total'] > 0 ? max(4, round(($cd['total'] / $max_daily) * 100)) : 0;
                    ?>
                        <div class="daily-bar-col" title="<?= htmlspecialchars($cd['fecha']) ?>: <?= $cd['total'] ?> acciones">
                            <div class="daily-bar" style="height: <?= $hPct ?>%;"></div>
                            <span class="daily-bar-lbl"><?= ($idx % $stepLbl === 0 || $idx === count($chart_days) - 1) ? $cd['label'] : '' ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="panel-card">
                <h3>
                    <span>Top usuarios por rendimiento</span>
                    <span style="font-size:0.75rem; font-weight:500; color:var(--text-muted);">Índice ponderado</span>
                </h3>
                <?php if (empty($top_users)): ?>
                    <p style="color:var(--text-muted); font-size:0.86rem; margin-top:2rem; text-align:center;">Sin actividad registrada en este periodo.</p>
                <?php else: ?>
                    <?php foreach ($top_users as $tu):
                        $pct = max(5, round(($tu['score'] / $max_score) * 100));
                    ?>
                        <div class="top-row">
                            <div class="top-name" title="<?= htmlspecialchars($tu['nombre_completo']) ?> (<?= htmlspecialchars($tu['rol_nombre']) ?>)">
                                <?= htmlspecialchars($tu['nombre_completo']) ?>
                            </div>
                            <div class="top-bar-wrap">
                                <div class="top-bar-fill" style="width: <?= $pct ?>%;"></div>
                            </div>
                            <div class="top-val"><?= $tu['score'] ?> pts</div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tabla completa -->
        <div class="table-wrap">
            <table class="perf-table">
                <thead>
                    <tr>
                        <th>Usuario / Rol</th>
                        <th>Última actividad</th>
                        <th style="text-align:center;">Días act.</th>
                        <th style="text-align:center;">Logins</th>
                        <th style="text-align:center;">Acciones</th>
                        <th style="text-align:center;">Llamadas</th>
                        <th style="text-align:center;">Matrículas</th>
                        <th style="text-align:center;">Docs</th>
                        <th style="text-align:center;">Grupos</th>
                        <th>Nivel</th>
                        <th>Detalle</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="11" style="text-align:center; padding:2.5rem; color:var(--text-muted);">
                            No se encontraron usuarios con los filtros seleccionados.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rows as $r):
                        $parts = preg_split('/\s+/', trim($r['nombre_completo']));
                        $ini = strtoupper(mb_substr($parts[0] ?? 'U', 0, 1) . mb_substr($parts[1] ?? '', 0, 1));
                        $ratio = $max_score > 0 ? ($r['score'] / $max_score) : 0;
                        if ($r['score'] === 0) {
                            $lvlClass = 'lvl-none'; $lvlText = 'Sin actividad';
                        } elseif ($ratio >= 0.6) {
                            $lvlClass = 'lvl-high'; $lvlText = 'Alto';
                        } elseif ($ratio >= 0.2) {
                            $lvlClass = 'lvl-med'; $lvlText = 'Medio';
                        } else {
                            $lvlClass = 'lvl-low'; $lvlText = 'Bajo';
                        }
                    ?>
                        <tr>
                            <td>
                                <div class="user-cell">
                                    <div class="user-avatar" style="<?= $r['activo'] ? '' : 'background:#94a3b8;' ?>"><?= htmlspecialchars($ini) ?></div>
                                    <div>
                                        <div style="font-weight:700; color:var(--text-color);">
                                            <?= htmlspecialchars($r['nombre_completo']) ?>
                                            <?php if (!$r['activo']): ?>
                                                <span style="font-size:0.68rem; color:#dc2626; font-weight:700;">(Inactivo)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-size:0.75rem; color:var(--text-muted); display:flex; align-items:center; gap:6px; margin-top:2px;">
                                            <span>@<?= htmlspecialchars($r['username']) ?></span>
                                            <span class="role-pill"><?= htmlspecialchars($r['rol_nombre']) ?></span>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div style="font-weight:600; font-size:0.82rem;"><?= htmlspecialchars(tiempo_relativo($r['ultima_actividad'])) ?></div>
                                <?php if (!empty($r['ultima_actividad'])): ?>
                                    <div style="font-size:0.72rem; color:var(--text-muted);"><?= date('d/m/Y H:i', strtotime($r['ultima_actividad'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num-cell"><?= $r['dias_activos'] ?></td>
                            <td class="num-cell"><?= $r['logins'] ?></td>
                            <td class="num-cell">
                                <?php if ($r['acciones'] > 0): ?>
                                    <a class="metric-link" href="auditoria.php?user_id=<?= $r['id'] ?>&fecha_desde=<?= urlencode($fecha_desde) ?>&fecha_hasta=<?= urlencode($fecha_hasta) ?>"><?= $r['acciones'] ?></a>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">0</span>
                                <?php endif; ?>
                            </td>
                            <td class="num-cell">
                                <?php if ($r['llamadas'] > 0): ?>
                                    <a class="metric-link" href="comerciales_llamadas.php?comercial_id=<?= $r['id'] ?>&fecha_desde=<?= urlencode($fecha_desde) ?>&fecha_hasta=<?= urlencode($fecha_hasta) ?>" title="<?= $r['positivas'] ?> positivas"><?= $r['llamadas'] ?></a>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">0</span>
                                <?php endif; ?>
                            </td>
                            <td class="num-cell"><?= $r['matriculas'] > 0 ? '<span style="color:#059669;">' . $r['matriculas'] . '</span>' : '<span style="color:var(--text-muted);">0</span>' ?></td>
                            <td class="num-cell"><?= $r['docs'] > 0 ? $r['docs'] : '<span style="color:var(--text-muted);">0</span>' ?></td>
                            <td class="num-cell"><?= $r['grupos'] > 0 ? $r['grupos'] : '<span style="color:var(--text-muted);">0</span>' ?></td>
                            <td>
                                <span class="level-badge <?= $lvlClass ?>"><?= $lvlText ?></span>
                                <?php if ($r['alertas'] > 0): ?>
                                    <span title="<?= $r['alertas'] ?> alertas de acceso denegado/fallido" style="margin-left:4px; font-size:0.72rem; color:#dc2626; font-weight:700;">⚠️ <?= $r['alertas'] ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button type="button" class="btn-detail" onclick="abrirDetalleUsuario(<?= $r['id'] ?>, <?= htmlspecialchars(json_encode($r['nombre_completo']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($r['rol_nombre']), ENT_QUOTES, 'UTF-8') ?>)">
                                    🔍 Ver
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</div>

<!-- Modal Detalle Usuario -->
<div class="modal-backdrop" id="modalDetalle" onclick="if(event.target===this) cerrarDetalle()">
    <div class="modal-box">
        <div class="modal-head">
            <div>
                <h3 id="modalUserTitle" style="margin:0; font-size:1.15rem;">Detalle de actividad</h3>
                <div id="modalUserSub" style="font-size:0.8rem; color:var(--text-muted); margin-top:2px;"></div>
            </div>
            <button type="button" class="btn-detail" onclick="cerrarDetalle()">✕ Cerrar</button>
        </div>
        <div id="modalBody" style="font-size:0.85rem;">Cargando actividad...</div>
    </div>
</div>

<script>
const FECHA_DESDE = <?= json_encode($fecha_desde) ?>;
const FECHA_HASTA = <?= json_encode($fecha_hasta) ?>;

function cerrarDetalle() {
    document.getElementById('modalDetalle').classList.remove('open');
}

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

async function abrirDetalleUsuario(uid, nombre, rol) {
    document.getElementById('modalUserTitle').textContent = nombre;
    document.getElementById('modalUserSub').textContent = rol + ' · Periodo ' + FECHA_DESDE + ' a ' + FECHA_HASTA;
    const body = document.getElementById('modalBody');
    body.innerHTML = '<p style="color:var(--text-muted);">Cargando actividad del usuario...</p>';
    document.getElementById('modalDetalle').classList.add('open');

    try {
        const res = await fetch(`rendimiento_usuarios.php?ajax_user=${uid}&fecha_desde=${encodeURIComponent(FECHA_DESDE)}&fecha_hasta=${encodeURIComponent(FECHA_HASTA)}`);
        const data = await res.json();
        if (!data.success) throw new Error('Error al cargar');

        let html = '';
        if (data.entidades && data.entidades.length) {
            html += '<div style="font-weight:700; margin-bottom:6px;">Módulos más usados</div><div class="chip-row">';
            data.entidades.forEach(e => {
                html += `<span class="entity-chip">${escapeHtml(e.entidad || 'general')}: ${e.total}</span>`;
            });
            html += '</div>';
        }

        html += '<div style="font-weight:700; margin:12px 0 6px;">Últimas acciones en Intranet</div>';
        if (!data.audit || !data.audit.length) {
            html += '<p style="color:var(--text-muted);">Sin acciones auditadas en este periodo.</p>';
        } else {
            html += '<table class="perf-table" style="min-width:100%; font-size:0.8rem;"><thead><tr><th>Fecha</th><th>Acción</th><th>Módulo</th><th>IP</th></tr></thead><tbody>';
            data.audit.forEach(a => {
                html += `<tr><td>${escapeHtml(a.fecha)}</td><td><code>${escapeHtml(a.accion)}</code></td><td>${escapeHtml(a.entidad || '-')}</td><td>${escapeHtml(a.ip || '-')}</td></tr>`;
            });
            html += '</tbody></table>';
        }

        if (data.llamadas && data.llamadas.length) {
            html += '<div style="font-weight:700; margin:16px 0 6px;">Últimas llamadas / seguimientos</div>';
            html += '<table class="perf-table" style="min-width:100%; font-size:0.8rem;"><thead><tr><th>Fecha</th><th>Tipo</th><th>Resultado</th><th>Notas</th></tr></thead><tbody>';
            data.llamadas.forEach(l => {
                html += `<tr><td>${escapeHtml(l.fecha)}</td><td>${escapeHtml(l.tipo || '-')}</td><td><strong>${escapeHtml(l.resultado || '-')}</strong></td><td>${escapeHtml((l.notas || '').slice(0, 90))}</td></tr>`;
            });
            html += '</tbody></table>';
        }

        html += `<div style="margin-top:14px; text-align:right;">
            <a class="btn-detail" href="auditoria.php?user_id=${uid}&fecha_desde=${encodeURIComponent(FECHA_DESDE)}&fecha_hasta=${encodeURIComponent(FECHA_HASTA)}">Ver historial completo en Auditoría →</a>
        </div>`;
        body.innerHTML = html;
    } catch (e) {
        body.innerHTML = '<p style="color:#dc2626;">No se pudo cargar el detalle de actividad.</p>';
    }
}
</script>
</body>
</html>
