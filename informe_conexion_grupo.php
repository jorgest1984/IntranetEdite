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
$stmt = $pdo->prepare("SELECT g.*, af.num_accion, COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as curso_titulo,
                              COALESCE(NULLIF(g.id_plataforma, 0), NULLIF(g.codigo_plat, 0), NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), 0) as course_moodle_id,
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

// 2. Obtener alumnos del grupo
$stmtAl = $pdo->prepare("SELECT m.id as matricula_id, a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido, a.moodle_user_id, a.provincia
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

// 4. Calcular sesiones por alumno (incluyendo tiempo real de estudio SCORM)
$student_sessions = [];
foreach ($alumnos as $al) {
    $muid = (int)$al['moodle_user_id'];
    $evts = $timeData['events'][$muid] ?? [];
    $scormSec = $timeData['scorm_seconds'][$muid] ?? 0;
    $scormLastTs = $timeData['scorm_last_ts'][$muid] ?? 0;
    $calc = MoodleDB::calculateSessionsFromEvents($evts, $scormSec, $scormLastTs);

    $sessions = [];
    foreach ($calc['sessions'] as $s) {
        $startTs = $s['start'];
        $approx = $s['duration'];
        $sessions[] = [
            'date' => date('d/m/Y', $startTs),
            'day' => get_day_of_week_es($startTs) . (!empty($s['is_scorm_extra']) ? ' (SCORM)' : ''),
            'start_time' => date('H:i', $startTs),
            'approx' => $approx,
            'adjusted' => $approx
        ];
    }
    $total_seconds = $calc['total_seconds'];

    $student_sessions[$al['alumno_id']] = [
        'sessions' => $sessions,
        'total_seconds' => $total_seconds
    ];
}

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
                <a href="pdf_informe_conexion.php?grupo_id=<?= $grupo_id ?>" class="btn-pdf" target="_blank">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                    Imprimir PDF Conexiones
                </a>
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
                $total_seconds = $stats['total_seconds'];
                ?>
                <div class="premium-card">
                    <div class="student-header">
                        <span><?= htmlspecialchars($nombre_completo) ?></span>
                        <span class="badge-status <?= $alumno['moodle_user_id'] ? 'status-online' : 'status-offline' ?>">
                            <?= $alumno['moodle_user_id'] ? 'Moodle ID: ' . $alumno['moodle_user_id'] : 'Sin Moodle ID' ?> | <?= htmlspecialchars($alumno['provincia'] ?? 'Sin provincia') ?>
                        </span>
                    </div>
                    <div class="connection-summary">
                        Tiempo de conexión: <?= format_duration_hm($total_seconds) ?>
                    </div>

                    <div style="overflow-x: auto; width: 100%;">
                        <table class="premium-table">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Día de la semana</th>
                                    <th>Hora de inicio de actividad</th>
                                    <th>Duración aproximada</th>
                                    <th>Duración ajustada</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($sessions)): ?>
                                    <tr>
                                        <td colspan="5" style="text-align: center; color: var(--text-muted); font-style: italic; padding: 1.5rem 0;">No se registran accesos al Aula Virtual para este alumno.</td>
                                    </tr>
                                    <tr class="total-row">
                                        <td>Total</td>
                                        <td></td>
                                        <td></td>
                                        <td>0 h 0 min</td>
                                        <td>0 h 0 min</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($sessions as $session): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($session['date']) ?></td>
                                            <td><?= htmlspecialchars($session['day']) ?></td>
                                            <td><?= htmlspecialchars($session['start_time']) ?></td>
                                            <td><?= format_duration_hm($session['approx']) ?></td>
                                            <td><?= format_duration_hm($session['adjusted']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr class="total-row">
                                        <td>Total</td>
                                        <td></td>
                                        <td></td>
                                        <td><?= format_duration_hm($total_seconds) ?></td>
                                        <td><?= format_duration_hm($total_seconds) ?></td>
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
