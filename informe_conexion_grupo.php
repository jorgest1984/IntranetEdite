<?php
// informe_conexion_grupo.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once 'includes/auth.php';
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_LECTURA, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS])) {
    header("Location: home.php");
    exit();
}
require_once 'includes/config.php';
require_once 'includes/moodle_db.php';

$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
if (!$grupo_id) {
    die("ID de grupo no proporcionado.");
}

// 1. Obtener datos del grupo y su curso
$stmt = $pdo->prepare("SELECT g.*, af.num_accion, af.duracion as af_duracion, COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as curso_titulo,
                              COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.codigo_plat, 0), 0) as course_moodle_id,
                              u1.nombre as tutor_g_nom, u1.apellidos as tutor_g_ape, u1.email as tutor_g_email, u1.username as tutor_g_user,
                              u2.nombre as tutor_af_nom, u2.apellidos as tutor_af_ape, u2.email as tutor_af_email, u2.username as tutor_af_user,
                              af.email_tutor_gestion
                       FROM grupos g
                       JOIN acciones_formativas af ON g.accion_id = af.id
                       LEFT JOIN cursos c ON af.curso_id = c.id
                       LEFT JOIN usuarios u1 ON g.tutor_id = u1.id
                       LEFT JOIN usuarios u2 ON af.tutor1_id = u2.id
                       WHERE g.id = ?");
$stmt->execute([$grupo_id]);
$grupo = $stmt->fetch();

if (!$grupo) {
    die("Grupo no encontrado.");
}

// Parámetros de filtro IP / Bonificada (10% en empresa)
$ip_empresa = trim((string)($_GET['ip_empresa'] ?? ''));
$solo_ip = !empty($_GET['solo_ip']);
$curso_horas_db = 0.0;
if (!empty($grupo['horas_af']) && (float)$grupo['horas_af'] > 0) {
    $curso_horas_db = (float)$grupo['horas_af'];
} elseif (!empty($grupo['af_duracion']) && (float)$grupo['af_duracion'] > 0) {
    $curso_horas_db = (float)$grupo['af_duracion'];
}
$curso_horas = (isset($_GET['horas_curso']) && $_GET['horas_curso'] !== '' && is_numeric($_GET['horas_curso']) && (float)$_GET['horas_curso'] >= 0)
    ? (float)$_GET['horas_curso']
    : $curso_horas_db;
$curso_total_seconds = $curso_horas * 3600;
$objetivo_10_seconds = $curso_total_seconds * 0.10;

// 2. Obtener alumnos del grupo
$stmtAl = $pdo->prepare("SELECT m.id as matricula_id, a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni, a.moodle_user_id, a.provincia
                         FROM matriculas m
                         JOIN alumnos a ON m.alumno_id = a.id
                         WHERE m.grupo_id = ?
                         ORDER BY a.primer_apellido ASC, a.nombre ASC");
$stmtAl->execute([$grupo_id]);
$alumnos = $stmtAl->fetchAll();

// 3. Obtener logs desde Moodle
$user_logs = [];
$moodleUserIds = [];
foreach ($alumnos as $al) {
    if (!empty($al['moodle_user_id'])) {
        $moodleUserIds[] = (int)$al['moodle_user_id'];
    }
}

$courseMoodleId = (int)$grupo['course_moodle_id'];
$moodleDb = new MoodleDB();
$moodleConnected = $moodleDb->isConnected();

$timeData = ['events' => [], 'scorm_seconds' => [], 'scorm_last_ts' => []];
if ($moodleConnected && !empty($moodleUserIds)) {
    $timeData = $moodleDb->fetchCourseEventsAndScormTime($courseMoodleId, $moodleUserIds);
}

// Funciones helpers
function get_day_of_week_es($timestamp) {
    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
    return $days[date('w', $timestamp)];
}

function format_duration_hm($seconds) {
    $hours = floor($seconds / 3600);
    $mins = floor(($seconds % 3600) / 60);
    return "{$hours} h {$mins} min";
}

// 4. Calcular sesiones por alumno (separando al cambiar de IP para imputar horas exactas por IP)
$student_sessions = [];
$group_ip_catalog = []; // [ip => ['students' => [aid => true], 'total_seconds' => 0, 'sessions_count' => 0]]
foreach ($alumnos as $al) {
    $muid = (int)$al['moodle_user_id'];
    $evts = $timeData['events'][$muid] ?? [];
    $scormSec = $timeData['scorm_seconds'][$muid] ?? 0;
    $scormLastTs = $timeData['scorm_last_ts'][$muid] ?? 0;
    $calc = MoodleDB::calculateSessionsFromEvents($evts, $scormSec, $scormLastTs, true);

    $sessions = [];
    foreach ($calc['sessions'] as $s) {
        $startTs = $s['start'];
        $approx = $s['duration'];
        $sIp = trim((string)($s['ip'] ?? ''));
        if ($sIp === '') $sIp = 'Sin IP';
        $matchesEmp = ($ip_empresa !== '' && MoodleDB::ipMatchesFilter($sIp, $ip_empresa));
        $sessions[] = [
            'date' => date('d/m/Y', $startTs),
            'day' => get_day_of_week_es($startTs) . (!empty($s['is_scorm_extra']) ? ' (SCORM)' : ''),
            'start_time' => date('H:i', $startTs),
            'ip' => $sIp,
            'matches_empresa' => $matchesEmp,
            'approx' => $approx,
            'adjusted' => $approx
        ];
    }
    $total_seconds = (int)$calc['total_seconds'];

    // Resumen unificado por IP para este alumno
    $rawIpSummary = MoodleDB::summarizeSessionsByIp($calc['sessions']);
    $ip_summary = [];
    $empresa_seconds = 0;
    $empresa_sessions = 0;
    $empresa_ips_matched = [];

    foreach ($rawIpSummary as $ipRow) {
        $ipAddr = $ipRow['ip'];
        $sec = (int)$ipRow['total_seconds'];
        $matchesEmp = ($ip_empresa !== '' && MoodleDB::ipMatchesFilter($ipAddr, $ip_empresa));
        $pctCurso = $curso_total_seconds > 0 ? round(($sec / $curso_total_seconds) * 100, 1) : null;
        $pctConectado = $total_seconds > 0 ? round(($sec / $total_seconds) * 100, 1) : 0.0;

        if ($matchesEmp) {
            $empresa_seconds += $sec;
            $empresa_sessions += (int)$ipRow['sessions_count'];
            $empresa_ips_matched[] = $ipAddr;
        }

        $ip_summary[] = [
            'ip' => $ipAddr,
            'total_seconds' => $sec,
            'sessions_count' => (int)$ipRow['sessions_count'],
            'events_count' => (int)$ipRow['events_count'],
            'first_access' => $ipRow['first_access'],
            'last_access' => $ipRow['last_access'],
            'pct_curso' => $pctCurso,
            'pct_conectado' => $pctConectado,
            'matches_empresa' => $matchesEmp
        ];

        if ($ipAddr !== 'Sin IP') {
            if (!isset($group_ip_catalog[$ipAddr])) {
                $group_ip_catalog[$ipAddr] = ['ip' => $ipAddr, 'students' => [], 'total_seconds' => 0, 'sessions_count' => 0];
            }
            $group_ip_catalog[$ipAddr]['students'][$al['alumno_id']] = true;
            $group_ip_catalog[$ipAddr]['total_seconds'] += $sec;
            $group_ip_catalog[$ipAddr]['sessions_count'] += (int)$ipRow['sessions_count'];
        }
    }

    $empPctCurso = $curso_total_seconds > 0 ? round(($empresa_seconds / $curso_total_seconds) * 100, 1) : null;
    $empPctConectado = $total_seconds > 0 ? round(($empresa_seconds / $total_seconds) * 100, 1) : 0.0;
    $cumple10Curso = ($curso_total_seconds > 0) ? ($empresa_seconds >= $objetivo_10_seconds) : null;
    $cumple10Conectado = ($total_seconds > 0) ? ($empPctConectado >= 10.0) : false;

    $student_sessions[$al['alumno_id']] = [
        'sessions' => $sessions,
        'total_seconds' => $total_seconds,
        'ip_summary' => $ip_summary,
        'empresa_seconds' => $empresa_seconds,
        'empresa_sessions' => $empresa_sessions,
        'empresa_ips' => $empresa_ips_matched,
        'empresa_pct_curso' => $empPctCurso,
        'empresa_pct_conectado' => $empPctConectado,
        'cumple_10_curso' => $cumple10Curso,
        'cumple_10_conectado' => $cumple10Conectado
    ];
}

// Ordenar catálogo global de IPs del grupo: primero las compartidas por más alumnos, luego por tiempo total
$group_ips_sorted = array_values($group_ip_catalog);
usort($group_ips_sorted, function($a, $b) {
    $cmpStu = count($b['students']) <=> count($a['students']);
    if ($cmpStu !== 0) return $cmpStu;
    return $b['total_seconds'] <=> $a['total_seconds'];
});

// Query string para enlaces PDF
$pdfQueryBase = ['grupo_id' => $grupo_id];
if ($ip_empresa !== '') $pdfQueryBase['ip_empresa'] = $ip_empresa;
if ($curso_horas > 0) $pdfQueryBase['horas_curso'] = $curso_horas;
if ($solo_ip) $pdfQueryBase['solo_ip'] = 1;
$pdfUrlStandard = 'pdf_informe_conexion.php?' . http_build_query($pdfQueryBase);
$pdfUrlIpOnly = 'pdf_informe_conexion.php?' . http_build_query(array_merge($pdfQueryBase, ['modo' => 'ip']));

// 4B. Calcular sesiones del Tutor asignado al grupo en Moodle
$tutor_nombre_full = trim(($grupo['tutor_g_nom'] ?? '') . ' ' . ($grupo['tutor_g_ape'] ?? ''));
if ($tutor_nombre_full === '') {
    $tutor_nombre_full = trim(($grupo['tutor_af_nom'] ?? '') . ' ' . ($grupo['tutor_af_ape'] ?? ''));
}
$tutor_sessions = [];
$tutor_total_seconds = 0;
$tutor_moodle_uid = 0;
if ($moodleConnected && $courseMoodleId > 0) {
    try {
        $mpdo = $moodleDb->getPDO();
        $pref = $moodleDb->getTablePrefix();
        $tEmails = array_values(array_filter(array_unique([trim((string)($grupo['tutor_g_email'] ?? '')), trim((string)($grupo['tutor_af_email'] ?? '')), trim((string)($grupo['email_tutor_gestion'] ?? ''))])));
        $tUsers = array_values(array_filter(array_unique([trim((string)($grupo['tutor_g_user'] ?? '')), trim((string)($grupo['tutor_af_user'] ?? ''))])));
        foreach ($tEmails as $em) {
            $stM = $mpdo->prepare("SELECT id FROM {$pref}user WHERE LOWER(email) = LOWER(?) AND deleted = 0 ORDER BY id ASC LIMIT 1");
            $stM->execute([$em]);
            if ($fid = (int)$stM->fetchColumn()) { $tutor_moodle_uid = $fid; break; }
        }
        if (!$tutor_moodle_uid) {
            foreach ($tUsers as $un) {
                $stM = $mpdo->prepare("SELECT id FROM {$pref}user WHERE LOWER(username) = LOWER(?) AND deleted = 0 ORDER BY id ASC LIMIT 1");
                $stM->execute([$un]);
                if ($fid = (int)$stM->fetchColumn()) { $tutor_moodle_uid = $fid; break; }
            }
        }
        if (!$tutor_moodle_uid && $tutor_nombre_full !== '') {
            $parts = preg_split('/\s+/', $tutor_nombre_full);
            $likeN = count($parts) >= 2 ? ('%' . $parts[0] . '%' . $parts[1] . '%') : ('%' . $tutor_nombre_full . '%');
            $stM = $mpdo->prepare("SELECT id FROM {$pref}user WHERE deleted = 0 AND LOWER(CONCAT(firstname, ' ', lastname)) LIKE LOWER(?) ORDER BY id ASC LIMIT 1");
            $stM->execute([$likeN]);
            $tutor_moodle_uid = (int)$stM->fetchColumn();
        }
        if ($tutor_moodle_uid > 0) {
            $tData = $moodleDb->fetchCourseEventsAndScormTime($courseMoodleId, [$tutor_moodle_uid]);
            $evtsT = $tData['events'][$tutor_moodle_uid] ?? [];
            $calcT = MoodleDB::calculateSessionsFromEvents($evtsT, 0, 0);
            foreach ($calcT['sessions'] as $s) {
                $startTs = $s['start'];
                $tutor_sessions[] = [
                    'date' => date('d/m/Y', $startTs),
                    'day' => get_day_of_week_es($startTs),
                    'start_time' => date('H:i', $startTs),
                    'approx' => $s['duration'],
                ];
            }
            $tutor_total_seconds = (int)$calcT['total_seconds'];
        }
    } catch (Throwable $eTutInf) {}
}

$current_page = 'grupos.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Informe de Conexión - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .premium-card {
            background: var(--glass-bg);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            box-shadow: var(--glass-shadow);
            padding: 2rem;
            margin-bottom: 2rem;
        }

        .student-header {
            font-family: 'Outfit', sans-serif;
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--primary-color);
            margin-bottom: 0.5rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid rgba(0, 108, 228, 0.15);
            padding-bottom: 0.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .connection-summary {
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--text-color);
            margin-bottom: 1.25rem;
        }

        .premium-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
            margin-bottom: 1rem;
        }

        .premium-table th {
            background: rgba(0, 108, 228, 0.05);
            border-bottom: 2px solid var(--border-color);
            padding: 10px 15px;
            text-align: left;
            font-weight: 700;
            color: var(--primary-color);
            font-size: 0.82rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .premium-table td {
            padding: 12px 15px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-color);
        }

        .premium-table tr:hover td {
            background-color: rgba(0, 108, 228, 0.015);
        }

        .total-row td {
            font-weight: 700;
            background-color: rgba(0, 0, 0, 0.02);
            color: var(--text-color);
            border-bottom: 2px solid var(--border-color);
            border-top: 1px solid var(--border-color);
        }

        .actions-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            gap: 1rem;
            flex-wrap: wrap;
        }

        .btn-pdf {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            padding: 0.6rem 1.5rem;
            border-radius: 8px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 4px 15px rgba(220, 38, 38, 0.2);
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.85rem;
        }

        .btn-pdf:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(220, 38, 38, 0.3);
            filter: brightness(1.1);
        }

        .btn-back {
            background: rgba(0, 108, 228, 0.08);
            color: var(--primary-color);
            padding: 0.6rem 1.5rem;
            border-radius: 8px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s ease;
            border: 1px solid rgba(0, 108, 228, 0.15);
            font-size: 0.85rem;
        }

        .btn-back:hover {
            background: rgba(0, 108, 228, 0.12);
            transform: translateY(-2px);
        }

        .badge-status {
            font-size: 0.75rem;
            padding: 4px 10px;
            border-radius: 50px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .status-online {
            background: rgba(16, 185, 129, 0.12);
            color: #10b981;
        }

        .status-offline {
            background: rgba(100, 116, 139, 0.1);
            color: #64748b;
        }

        .ip-control-card {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border: 1px solid #cbd5e1;
            border-left: 5px solid #0284c7;
            border-radius: 16px;
            padding: 1.5rem 1.75rem;
            margin-bottom: 2rem;
            box-shadow: var(--glass-shadow);
        }

        .ip-filter-grid {
            display: grid;
            grid-template-columns: minmax(260px, 2fr) minmax(140px, 0.7fr) auto;
            gap: 12px;
            align-items: end;
            margin-top: 1rem;
        }

        @media (max-width: 900px) {
            .ip-filter-grid {
                grid-template-columns: 1fr;
            }
        }

        .ip-input {
            width: 100%;
            padding: 0.6rem 0.85rem;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.9rem;
            background: #fff;
            color: #0f172a;
            box-sizing: border-box;
        }

        .ip-input:focus {
            outline: none;
            border-color: #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
        }

        .ip-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 10px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.15s ease;
        }

        .ip-chip:hover {
            background: #dbeafe;
            border-color: #60a5fa;
        }

        .ip-chip.active {
            background: #059669;
            color: #fff;
            border-color: #047857;
        }

        .ip-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.84rem;
            background: #f1f5f9;
            color: #0f172a;
            padding: 2px 7px;
            border-radius: 5px;
            font-weight: 600;
        }

        .row-ip-match td {
            background-color: rgba(16, 185, 129, 0.09) !important;
        }

        .badge-cumple {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.73rem;
            font-weight: 800;
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
        }

        .badge-nocumple {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.73rem;
            font-weight: 800;
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
        }

        .badge-empresa {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 0.68rem;
            font-weight: 800;
            background: #059669;
            color: #fff;
            margin-left: 6px;
            vertical-align: middle;
        }

        .btn-pdf-ip {
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            color: white;
            padding: 0.6rem 1.35rem;
            border-radius: 8px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 4px 14px rgba(2, 132, 199, 0.22);
            transition: all 0.2s ease;
            border: none;
            cursor: pointer;
            font-size: 0.85rem;
        }

        .btn-pdf-ip:hover {
            transform: translateY(-2px);
            filter: brightness(1.08);
        }

        .ip-summary-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 0.9rem 1rem;
            margin-bottom: 1.25rem;
        }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/fp_sidebar.php'; ?>

        <main class="main-content" style="flex: 1; overflow-y: auto; padding: 2rem;">
            <!-- Breadcrumbs -->
            <div class="breadcrumb-premium" style="margin-bottom: 2rem; background: var(--glass-bg); padding: 0.75rem 1.5rem; border-radius: 10px; border: 1px solid var(--glass-border); font-size: 0.85rem; display: flex; gap: 8px; align-items: center;">
                <a href="home.php" style="color: var(--primary-color); text-decoration: none;">Inicio</a>
                <span style="color: var(--text-muted);">/</span>
                <a href="grupos.php" style="color: var(--primary-color); text-decoration: none;">Grupos</a>
                <span style="color: var(--text-muted);">/</span>
                <a href="ficha_grupo_edicion.php?id=<?= $grupo_id ?>" style="color: var(--primary-color); text-decoration: none;">Grupo</a>
                <span style="color: var(--text-muted);">/</span>
                <span style="color: var(--text-color); font-weight: 600;">Informe de conexión del grupo</span>
            </div>

            <!-- Page Title -->
            <div style="margin-bottom: 2rem;">
                <h1 style="font-family: 'Outfit', sans-serif; font-size: 1.8rem; font-weight: 800; color: var(--primary-color); text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 0.5rem 0;">Grupos</h1>
                <h2 style="font-family: 'Outfit', sans-serif; font-size: 1.3rem; font-weight: 700; color: var(--text-color); margin: 0 0 0.5rem 0;"><?= htmlspecialchars($grupo['num_accion'] . ' - ' . $grupo['curso_titulo'] . ' - G' . $grupo['numero_grupo']) ?></h2>
                <p style="font-size: 1rem; color: var(--text-muted); font-weight: 500; margin: 0;">Informe de conexión en el Aula Virtual</p>
            </div>

            <!-- Tarjeta de Conexión del Tutor del Grupo -->
            <div class="premium-card" style="border-left: 5px solid #4f46e5;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 1rem;">
                    <div>
                        <span style="font-size: 0.72rem; text-transform: uppercase; font-weight: 800; color: #4f46e5; letter-spacing: 0.05em;">Tutor / Docente del Grupo</span>
                        <h3 style="margin: 4px 0 0 0; font-size: 1.15rem; font-weight: 800; color: #0f172a;">
                            👨‍🏫 <?= htmlspecialchars($tutor_nombre_full ?: 'Sin tutor asignado') ?>
                        </h3>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <span class="badge-status <?= !empty($tutor_sessions) ? 'status-online' : 'status-offline' ?>">
                            <?= !empty($tutor_sessions) ? ('Conectado · ' . count($tutor_sessions) . ' ses. · ' . format_duration_hm($tutor_total_seconds)) : 'Sin conexiones registradas' ?>
                        </span>
                        <a href="pdf_logs_moodle.php?grupo_id=<?= (int)$grupo_id ?>&tutor=1" target="_blank" class="btn-back" style="background: #4f46e5; color: #fff; border-color: #4338ca;">
                            📄 Descargar Logs Tutor (PDF)
                        </a>
                    </div>
                </div>
                <?php if (!empty($tutor_sessions)): ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
                            <thead>
                                <tr style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; text-align: left;">
                                    <th style="padding: 8px 10px;">Fecha</th>
                                    <th style="padding: 8px 10px;">Día</th>
                                    <th style="padding: 8px 10px;">Hora entrada</th>
                                    <th style="padding: 8px 10px;">Duración estimada</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($tutor_sessions as $ts): ?>
                                    <tr style="border-bottom: 1px solid #f1f5f9;">
                                        <td style="padding: 7px 10px; font-weight: 600;"><?= htmlspecialchars($ts['date']) ?></td>
                                        <td style="padding: 7px 10px;"><?= htmlspecialchars($ts['day']) ?></td>
                                        <td style="padding: 7px 10px;"><?= htmlspecialchars($ts['start_time']) ?></td>
                                        <td style="padding: 7px 10px; font-weight: 600; color: #1d4ed8;"><?= format_duration_hm($ts['approx']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Actions Bar -->
            <div class="actions-bar">
                <a href="ficha_grupo_edicion.php?id=<?= $grupo_id ?>" class="btn-back">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                    Volver al Grupo
                </a>
                <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                    <a href="<?= htmlspecialchars($pdfUrlIpOnly) ?>" class="btn-pdf-ip" target="_blank">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        PDF Justificante IPs (Bonificada)
                    </a>
                    <a href="<?= htmlspecialchars($pdfUrlStandard) ?>" class="btn-pdf" target="_blank">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                        Imprimir PDF Conexiones
                    </a>
                </div>
            </div>

            <!-- Panel de Control de IPs Unificadas y Justificación 10% Empresa (Bonificada) -->
            <div class="ip-control-card">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <span style="font-size: 0.72rem; text-transform: uppercase; font-weight: 800; color: #0284c7; letter-spacing: 0.05em;">Formación Bonificada · FUNDAE</span>
                        <h3 style="margin: 4px 0 4px 0; font-size: 1.15rem; font-weight: 800; color: #0f172a;">
                            Registro de IPs Unificadas y Control del 10% en Empresa
                        </h3>
                        <p style="margin: 0; font-size: 0.85rem; color: #475569;">
                            Introduce una o varias IPs de la empresa (separadas por coma, prefijo <code>88.12.45.*</code> o rango <code>/24</code>) para calcular automáticamente las horas realizadas desde la empresa y el % respecto al curso y al tiempo conectado.
                        </p>
                    </div>
                    <?php if ($curso_horas > 0): ?>
                        <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 10px; padding: 8px 14px; text-align: right;">
                            <div style="font-size: 0.72rem; text-transform: uppercase; font-weight: 700; color: #1d4ed8;">Duración curso: <?= rtrim(rtrim(number_format($curso_horas, 2, ',', '.'), '0'), ',') ?> h</div>
                            <div style="font-size: 0.9rem; font-weight: 800; color: #0f172a;">Mínimo 10% empresa: <?= format_duration_hm((int)round($objetivo_10_seconds)) ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <form method="GET" action="informe_conexion_grupo.php" class="ip-filter-grid">
                    <input type="hidden" name="grupo_id" value="<?= (int)$grupo_id ?>">
                    <div>
                        <label for="ip_empresa" style="display: block; font-size: 0.78rem; font-weight: 700; color: #334155; margin-bottom: 5px;">IP(s) de la empresa a localizar</label>
                        <input type="text" id="ip_empresa" name="ip_empresa" class="ip-input"
                               value="<?= htmlspecialchars($ip_empresa) ?>"
                               placeholder="Ej: 213.97.44.12  ó  88.12.45.10, 88.12.45.*">
                    </div>
                    <div>
                        <label for="horas_curso" style="display: block; font-size: 0.78rem; font-weight: 700; color: #334155; margin-bottom: 5px;">Horas del curso</label>
                        <input type="number" step="0.5" min="0" id="horas_curso" name="horas_curso" class="ip-input"
                               value="<?= $curso_horas > 0 ? htmlspecialchars((string)$curso_horas) : '' ?>"
                               placeholder="Ej: 60">
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                        <button type="submit" class="btn-pdf-ip" style="padding: 0.62rem 1.15rem;">Analizar IP</button>
                        <?php if ($ip_empresa !== '' || $solo_ip): ?>
                            <a href="informe_conexion_grupo.php?grupo_id=<?= (int)$grupo_id ?>" class="btn-back" style="padding: 0.6rem 1rem;">Limpiar</a>
                        <?php endif; ?>
                    </div>
                    <div style="grid-column: 1 / -1; margin-top: 2px;">
                        <label style="display: inline-flex; align-items: center; gap: 7px; font-size: 0.83rem; color: #334155; cursor: pointer; font-weight: 500;">
                            <input type="checkbox" name="solo_ip" value="1" <?= $solo_ip ? 'checked' : '' ?>>
                            Mostrar en el detalle de cada alumno solo las sesiones realizadas desde la IP filtrada
                        </label>
                    </div>
                </form>

                <?php if (!empty($group_ips_sorted)): ?>
                    <div style="margin-top: 1rem; padding-top: 0.85rem; border-top: 1px dashed #cbd5e1;">
                        <div style="font-size: 0.76rem; font-weight: 700; color: #475569; margin-bottom: 7px; text-transform: uppercase; letter-spacing: 0.03em;">
                            IPs detectadas en el grupo (haz clic para seleccionar):
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 7px;">
                            <?php foreach (array_slice($group_ips_sorted, 0, 18) as $gip): ?>
                                <?php
                                $isMatchedChip = ($ip_empresa !== '' && MoodleDB::ipMatchesFilter($gip['ip'], $ip_empresa));
                                $chipUrl = 'informe_conexion_grupo.php?' . http_build_query([
                                    'grupo_id' => $grupo_id,
                                    'ip_empresa' => $gip['ip'],
                                    'horas_curso' => $curso_horas > 0 ? $curso_horas : '',
                                    'solo_ip' => $solo_ip ? 1 : 0
                                ]);
                                $numAluIp = count($gip['students']);
                                ?>
                                <a href="<?= htmlspecialchars($chipUrl) ?>" class="ip-chip <?= $isMatchedChip ? 'active' : '' ?>" title="Tiempo total en el grupo: <?= format_duration_hm($gip['total_seconds']) ?>">
                                    <span><?= htmlspecialchars($gip['ip']) ?></span>
                                    <span style="opacity: 0.85; font-weight: 500;">(<?= $numAluIp ?> <?= $numAluIp === 1 ? 'alum.' : 'alum.' ?> · <?= format_duration_hm($gip['total_seconds']) ?>)</span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Tabla Resumen Comparativa por Alumno (IPs unificadas + Cumplimiento 10%) -->
                <?php if (!empty($alumnos)): ?>
                    <div style="margin-top: 1.25rem; overflow-x: auto;">
                        <table class="premium-table" style="margin-bottom: 0; font-size: 0.84rem; background: #fff; border-radius: 8px; overflow: hidden;">
                            <thead>
                                <tr>
                                    <th>Alumno</th>
                                    <th>DNI</th>
                                    <th style="text-align: right;">Total conectado</th>
                                    <th style="text-align: center;">IPs</th>
                                    <?php if ($ip_empresa !== ''): ?>
                                        <th style="text-align: right;">Tiempo en IP empresa</th>
                                        <th style="text-align: right;">% s/ Curso<?= $curso_horas > 0 ? ' (' . rtrim(rtrim(number_format($curso_horas, 1, ',', '.'), '0'), ',') . 'h)' : '' ?></th>
                                        <th style="text-align: right;">% s/ Conectado</th>
                                        <th style="text-align: center;">10% Empresa</th>
                                    <?php else: ?>
                                        <th>IP principal (más tiempo)</th>
                                        <th style="text-align: right;">Tiempo IP principal</th>
                                        <th style="text-align: right;">% s/ Curso</th>
                                        <th style="text-align: right;">% s/ Conectado</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($alumnos as $alSum): ?>
                                    <?php
                                    $stSum = $student_sessions[$alSum['alumno_id']];
                                    $nomSum = mb_strtoupper(trim(($alSum['primer_apellido'] ?? '') . ' ' . ($alSum['segundo_apellido'] ?? '')) . ', ' . $alSum['nombre']);
                                    $numIps = count($stSum['ip_summary']);
                                    $topIp = $stSum['ip_summary'][0] ?? null;
                                    ?>
                                    <tr class="<?= ($ip_empresa !== '' && $stSum['empresa_seconds'] > 0) ? 'row-ip-match' : '' ?>">
                                        <td style="font-weight: 600;">
                                            <a href="#alumno-<?= (int)$alSum['alumno_id'] ?>" style="color: #0f172a; text-decoration: none;"><?= htmlspecialchars($nomSum) ?></a>
                                        </td>
                                        <td><?= htmlspecialchars($alSum['dni'] ?? '-') ?></td>
                                        <td style="text-align: right; font-weight: 600;"><?= format_duration_hm($stSum['total_seconds']) ?></td>
                                        <td style="text-align: center;"><?= $numIps ?></td>
                                        <?php if ($ip_empresa !== ''): ?>
                                            <td style="text-align: right; font-weight: 700; color: <?= $stSum['empresa_seconds'] > 0 ? '#047857' : '#64748b' ?>;">
                                                <?= format_duration_hm($stSum['empresa_seconds']) ?>
                                            </td>
                                            <td style="text-align: right; font-weight: 700;">
                                                <?= $stSum['empresa_pct_curso'] !== null ? number_format($stSum['empresa_pct_curso'], 1, ',', '.') . '%' : '—' ?>
                                            </td>
                                            <td style="text-align: right; font-weight: 600;">
                                                <?= number_format($stSum['empresa_pct_conectado'], 1, ',', '.') ?>%
                                            </td>
                                            <td style="text-align: center;">
                                                <?php if ($curso_horas > 0): ?>
                                                    <?php if ($stSum['cumple_10_curso']): ?>
                                                        <span class="badge-cumple">CUMPLE</span>
                                                    <?php else: ?>
                                                        <span class="badge-nocumple">NO CUMPLE</span>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <?php if ($stSum['cumple_10_conectado']): ?>
                                                        <span class="badge-cumple">≥10% con.</span>
                                                    <?php else: ?>
                                                        <span class="badge-nocumple">&lt;10% con.</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        <?php else: ?>
                                            <td>
                                                <?php if ($topIp): ?>
                                                    <span class="ip-code"><?= htmlspecialchars($topIp['ip']) ?></span>
                                                <?php else: ?>
                                                    <span style="color: #94a3b8;">Sin accesos</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right; font-weight: 600;"><?= $topIp ? format_duration_hm($topIp['total_seconds']) : '—' ?></td>
                                            <td style="text-align: right;"><?= ($topIp && $topIp['pct_curso'] !== null) ? number_format($topIp['pct_curso'], 1, ',', '.') . '%' : '—' ?></td>
                                            <td style="text-align: right;"><?= $topIp ? number_format($topIp['pct_conectado'], 1, ',', '.') . '%' : '—' ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Status Indicator if Moodle is not connected -->
            <?php if (!$moodleConnected): ?>
                <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.2); border-radius: 12px; padding: 1rem 1.5rem; color: #ef4444; font-weight: 600; margin-bottom: 2rem; display: flex; align-items: center; gap: 10px;">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span>No se pudo conectar a la base de datos de Moodle. Se muestran datos locales / simulados.</span>
                </div>
            <?php endif; ?>

            <!-- Alumnos detailed connection cards -->
            <?php foreach ($alumnos as $alumno): ?>
                <?php 
                $apellidos = trim(($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''));
                $nombre_completo = mb_strtoupper($apellidos . ', ' . $alumno['nombre']);
                $stats = $student_sessions[$alumno['alumno_id']];
                $sessions = $stats['sessions'];
                $ip_summary = $stats['ip_summary'];
                $total_seconds = $stats['total_seconds'];
                $display_sessions = $sessions;
                $display_total_seconds = $total_seconds;
                if ($solo_ip && $ip_empresa !== '') {
                    $display_sessions = array_values(array_filter($sessions, function($s) {
                        return !empty($s['matches_empresa']);
                    }));
                    $display_total_seconds = $stats['empresa_seconds'];
                }
                ?>
                <div class="premium-card" id="alumno-<?= (int)$alumno['alumno_id'] ?>">
                    <div class="student-header">
                        <span><?= htmlspecialchars($nombre_completo) ?><?= !empty($alumno['dni']) ? ' <small style="font-weight:600; color:#64748b; font-size:0.85rem;">(' . htmlspecialchars($alumno['dni']) . ')</small>' : '' ?></span>
                        <span class="badge-status <?= $alumno['moodle_user_id'] ? 'status-online' : 'status-offline' ?>">
                            <?= $alumno['moodle_user_id'] ? 'Moodle ID: ' . $alumno['moodle_user_id'] : 'Sin Moodle ID' ?> | <?= htmlspecialchars($alumno['provincia'] ?? 'Sin provincia') ?>
                        </span>
                    </div>
                    <div class="connection-summary" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                        <span>Tiempo total de conexión: <?= format_duration_hm($total_seconds) ?> · IPs distintas: <?= count($ip_summary) ?></span>
                        <?php if ($ip_empresa !== ''): ?>
                            <span style="display: inline-flex; align-items: center; gap: 8px; font-size: 0.85rem; background: #f8fafc; border: 1px solid #cbd5e1; padding: 5px 11px; border-radius: 8px;">
                                <strong>IP Empresa:</strong> <?= format_duration_hm($stats['empresa_seconds']) ?>
                                <?php if ($stats['empresa_pct_curso'] !== null): ?>
                                    · <strong><?= number_format($stats['empresa_pct_curso'], 1, ',', '.') ?>%</strong> curso
                                <?php endif; ?>
                                · <strong><?= number_format($stats['empresa_pct_conectado'], 1, ',', '.') ?>%</strong> conectado
                                <?php if ($curso_horas > 0): ?>
                                    <?= $stats['cumple_10_curso'] ? '<span class="badge-cumple">CUMPLE 10%</span>' : '<span class="badge-nocumple">NO CUMPLE 10%</span>' ?>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- Resumen unificado por IP -->
                    <?php if (!empty($ip_summary)): ?>
                        <div class="ip-summary-box">
                            <div style="font-size: 0.78rem; font-weight: 800; color: #0369a1; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 0.6rem;">
                                Resumen unificado por dirección IP
                            </div>
                            <div style="overflow-x: auto;">
                                <table class="premium-table" style="margin-bottom: 0; font-size: 0.83rem;">
                                    <thead>
                                        <tr>
                                            <th>Dirección IP</th>
                                            <th style="text-align: center;">Sesiones</th>
                                            <th style="text-align: center;">Registros</th>
                                            <th>Primera conexión</th>
                                            <th>Última conexión</th>
                                            <th style="text-align: right;">Tiempo total</th>
                                            <th style="text-align: right;">% s/ Curso</th>
                                            <th style="text-align: right;">% s/ Conectado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($ip_summary as $ipr): ?>
                                            <tr class="<?= !empty($ipr['matches_empresa']) ? 'row-ip-match' : '' ?>">
                                                <td>
                                                    <span class="ip-code"><?= htmlspecialchars($ipr['ip']) ?></span>
                                                    <?php if (!empty($ipr['matches_empresa'])): ?>
                                                        <span class="badge-empresa">EMPRESA</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="text-align: center;"><?= (int)$ipr['sessions_count'] ?></td>
                                                <td style="text-align: center;"><?= (int)$ipr['events_count'] ?></td>
                                                <td><?= date('d/m/Y H:i', $ipr['first_access']) ?></td>
                                                <td><?= date('d/m/Y H:i', $ipr['last_access']) ?></td>
                                                <td style="text-align: right; font-weight: 700;"><?= format_duration_hm($ipr['total_seconds']) ?></td>
                                                <td style="text-align: right; font-weight: 600;"><?= $ipr['pct_curso'] !== null ? number_format($ipr['pct_curso'], 1, ',', '.') . '%' : '—' ?></td>
                                                <td style="text-align: right; font-weight: 600;"><?= number_format($ipr['pct_conectado'], 1, ',', '.') ?>%</td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div style="overflow-x: auto; width: 100%;">
                        <table class="premium-table">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Día de la semana</th>
                                    <th>Hora de inicio de actividad</th>
                                    <th>Dirección IP</th>
                                    <th>Duración aproximada</th>
                                    <th>Duración ajustada</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($display_sessions)): ?>
                                    <tr>
                                        <td colspan="6" style="text-align: center; color: var(--text-muted); font-style: italic; padding: 1.5rem 0;">
                                            <?= ($solo_ip && $ip_empresa !== '') ? 'No se registran sesiones para este alumno desde la IP filtrada.' : 'No se registran accesos al Aula Virtual para este alumno.' ?>
                                        </td>
                                    </tr>
                                    <tr class="total-row">
                                        <td>Total</td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td>0 h 0 min</td>
                                        <td>0 h 0 min</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($display_sessions as $session): ?>
                                        <tr class="<?= !empty($session['matches_empresa']) ? 'row-ip-match' : '' ?>">
                                            <td><?= htmlspecialchars($session['date']) ?></td>
                                            <td><?= htmlspecialchars($session['day']) ?></td>
                                            <td><?= htmlspecialchars($session['start_time']) ?></td>
                                            <td>
                                                <span class="ip-code"><?= htmlspecialchars($session['ip']) ?></span>
                                                <?php if (!empty($session['matches_empresa'])): ?>
                                                    <span class="badge-empresa">EMPRESA</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= format_duration_hm($session['approx']) ?></td>
                                            <td><?= format_duration_hm($session['adjusted']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr class="total-row">
                                        <td><?= ($solo_ip && $ip_empresa !== '') ? 'Total IP Empresa' : 'Total' ?></td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td><?= format_duration_hm($display_total_seconds) ?></td>
                                        <td><?= format_duration_hm($display_total_seconds) ?></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </main>
    </div>
</body>
</html>
