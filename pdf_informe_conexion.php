<?php
// pdf_informe_conexion.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once 'includes/auth.php';
require_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_LECTURA, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS]);
require_once 'includes/config.php';
require_once 'includes/moodle_db.php';
require_once 'includes/fpdf/fpdf.php';

$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
if (!$grupo_id) {
    die("ID de grupo no proporcionado.");
}

// 1. Obtener datos del grupo y su curso
$stmt = $pdo->prepare("SELECT g.*, af.num_accion, af.duracion as af_duracion,
                              COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as curso_titulo,
                              COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.codigo_plat, 0), 0) as course_moodle_id
                       FROM grupos g
                       JOIN acciones_formativas af ON g.accion_id = af.id
                       LEFT JOIN cursos c ON af.curso_id = c.id
                       WHERE g.id = ?");
$stmt->execute([$grupo_id]);
$grupo = $stmt->fetch();

if (!$grupo) {
    die("Grupo no encontrado.");
}

// Parámetros de filtro IP / Bonificada
$modo = trim((string)($_GET['modo'] ?? ''));
$is_ip_mode = ($modo === 'ip');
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

// Helpers
function pdf_get_day_of_week_es($timestamp) {
    $days = ['Domingo', 'Lunes', 'Martes', 'Miercoles', 'Jueves', 'Viernes', 'Sabado'];
    return $days[date('w', $timestamp)];
}

function pdf_format_duration_hm($seconds) {
    $hours = floor($seconds / 3600);
    $mins = floor(($seconds % 3600) / 60);
    return "{$hours} h {$mins} min";
}

// Función compatible con PHP 8.2+ para evitar deprecación de utf8_decode
function pdf_utf8_to_iso($str) {
    if ($str === null || $str === '') {
        return '';
    }
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
    }
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $str);
        if ($converted !== false) {
            return $converted;
        }
    }
    return @utf8_decode($str);
}

// 4. Calcular sesiones por IP (incluyendo tiempo real de estudio SCORM)
$student_sessions = [];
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
            'day' => pdf_get_day_of_week_es($startTs) . (!empty($s['is_scorm_extra']) ? ' (SCORM)' : ''),
            'start_time' => date('H:i', $startTs),
            'ip' => $sIp,
            'matches_empresa' => $matchesEmp,
            'approx' => $approx,
            'adjusted' => $approx
        ];
    }
    $total_seconds = (int)$calc['total_seconds'];

    $rawIpSummary = MoodleDB::summarizeSessionsByIp($calc['sessions']);
    $ip_summary = [];
    $empresa_seconds = 0;
    $empresa_sessions = 0;

    foreach ($rawIpSummary as $ipRow) {
        $ipAddr = $ipRow['ip'];
        $sec = (int)$ipRow['total_seconds'];
        $matchesEmp = ($ip_empresa !== '' && MoodleDB::ipMatchesFilter($ipAddr, $ip_empresa));
        $pctCurso = $curso_total_seconds > 0 ? round(($sec / $curso_total_seconds) * 100, 1) : null;
        $pctConectado = $total_seconds > 0 ? round(($sec / $total_seconds) * 100, 1) : 0.0;

        if ($matchesEmp) {
            $empresa_seconds += $sec;
            $empresa_sessions += (int)$ipRow['sessions_count'];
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
    }

    $empPctCurso = $curso_total_seconds > 0 ? round(($empresa_seconds / $curso_total_seconds) * 100, 1) : null;
    $empPctConectado = $total_seconds > 0 ? round(($empresa_seconds / $total_seconds) * 100, 1) : 0.0;
    $cumple10Curso = ($curso_total_seconds > 0) ? ($empresa_seconds >= $objetivo_10_seconds) : null;

    $student_sessions[$al['alumno_id']] = [
        'sessions' => $sessions,
        'total_seconds' => $total_seconds,
        'ip_summary' => $ip_summary,
        'empresa_seconds' => $empresa_seconds,
        'empresa_sessions' => $empresa_sessions,
        'empresa_pct_curso' => $empPctCurso,
        'empresa_pct_conectado' => $empPctConectado,
        'cumple_10_curso' => $cumple10Curso
    ];
}

// 5. Generar PDF
class ConnectionReportPDF extends FPDF {
    private $grupo;
    private $isIpMode = false;
    private $ipEmpresa = '';
    private $cursoHoras = 0.0;

    public function setGrupoData($g, $isIpMode = false, $ipEmpresa = '', $cursoHoras = 0.0) {
        $this->grupo = $g;
        $this->isIpMode = $isIpMode;
        $this->ipEmpresa = $ipEmpresa;
        $this->cursoHoras = $cursoHoras;
    }

    function Header() {
        // Logo de la empresa si existe
        if (file_exists('img/logo_efp.png')) {
            $this->Image('img/logo_efp.png', 10, 8, 25);
        } else {
            $this->SetFont('Arial', 'B', 12);
            $this->Cell(40, 10, 'GRUPO EFP', 0, 0);
        }
        
        $this->SetFont('Arial', 'B', 9);
        $this->SetTextColor(70, 80, 95);
        $title = $this->isIpMode
            ? 'JUSTIFICANTE DE CONEXIONES POR IP (BONIFICADA)'
            : 'INFORME DE CONEXIÓN EN EL AULA VIRTUAL';
        $this->Cell(0, 7, pdf_utf8_to_iso($title), 0, 1, 'R');
        
        $this->SetFont('Arial', '', 8);
        $this->Cell(0, 4, pdf_utf8_to_iso('Curso: ' . $this->grupo['curso_titulo']), 0, 1, 'R');
        $metaLine = 'Grupo: G' . $this->grupo['numero_grupo'] . ' | N. Acción: ' . $this->grupo['num_accion'];
        if ($this->cursoHoras > 0) {
            $metaLine .= ' | Duración: ' . rtrim(rtrim(number_format($this->cursoHoras, 1, ',', '.'), '0'), ',') . ' h (10%: ' . pdf_format_duration_hm((int)round($this->cursoHoras * 360)) . ')';
        }
        $this->Cell(0, 4, pdf_utf8_to_iso($metaLine), 0, 1, 'R');
        if ($this->ipEmpresa !== '') {
            $this->SetFont('Arial', 'B', 8);
            $this->SetTextColor(5, 120, 87);
            $this->Cell(0, 4, pdf_utf8_to_iso('IP(s) Empresa filtrada(s): ' . $this->ipEmpresa), 0, 1, 'R');
        }
        
        $this->Ln(3);
        $this->SetDrawColor(200, 210, 225);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->SetDrawColor(0, 0, 0);
        $this->Ln(4);
    }

    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
        $this->SetTextColor(100, 110, 120);
        $this->Cell(0, 10, pdf_utf8_to_iso('Página ') . $this->PageNo() . '/{nb} - Generado el ' . date('d/m/Y H:i'), 0, 0, 'C');
    }
}

$pdf = new ConnectionReportPDF();
$pdf->setGrupoData($grupo, $is_ip_mode, $ip_empresa, $curso_horas);
$pdf->AliasNbPages();
$pdf->SetAutoPageBreak(true, 20);
$pdf->AddPage();

// Helper para cabeceras de tabla de resumen por IP (total 190mm)
function draw_ip_summary_header($pdf) {
    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->SetFillColor(235, 245, 255);
    $pdf->SetTextColor(3, 105, 161);
    $pdf->Cell(42, 6.5, pdf_utf8_to_iso('Dirección IP'), 1, 0, 'L', true);
    $pdf->Cell(14, 6.5, pdf_utf8_to_iso('Ses.'), 1, 0, 'C', true);
    $pdf->Cell(32, 6.5, pdf_utf8_to_iso('Primera conexión'), 1, 0, 'C', true);
    $pdf->Cell(32, 6.5, pdf_utf8_to_iso('Última conexión'), 1, 0, 'C', true);
    $pdf->Cell(26, 6.5, pdf_utf8_to_iso('Tiempo'), 1, 0, 'R', true);
    $pdf->Cell(22, 6.5, pdf_utf8_to_iso('% Curso'), 1, 0, 'R', true);
    $pdf->Cell(22, 6.5, pdf_utf8_to_iso('% Conect.'), 1, 1, 'R', true);
    $pdf->SetFont('Arial', '', 7.5);
    $pdf->SetTextColor(40, 40, 40);
}

// Helper para cabeceras de tabla de sesiones (total 190mm)
function draw_sessions_header($pdf) {
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetFillColor(240, 246, 255);
    $pdf->SetTextColor(0, 108, 228);
    $pdf->Cell(24, 7, pdf_utf8_to_iso('Fecha'), 1, 0, 'L', true);
    $pdf->Cell(34, 7, pdf_utf8_to_iso('Día de la semana'), 1, 0, 'L', true);
    $pdf->Cell(24, 7, pdf_utf8_to_iso('Hora inicio'), 1, 0, 'C', true);
    $pdf->Cell(48, 7, pdf_utf8_to_iso('Dirección IP'), 1, 0, 'L', true);
    $pdf->Cell(30, 7, pdf_utf8_to_iso('Duración aprox.'), 1, 0, 'R', true);
    $pdf->Cell(30, 7, pdf_utf8_to_iso('Duración ajust.'), 1, 1, 'R', true);
    $pdf->SetFont('Arial', '', 8);
    $pdf->SetTextColor(50, 50, 50);
}

// Cuadro Resumen del Grupo (en modo IP o cuando hay filtro de IP de empresa)
if ($is_ip_mode || $ip_empresa !== '') {
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell(0, 7, pdf_utf8_to_iso('RESUMEN DEL GRUPO - CONTROL DE IPs' . ($ip_empresa !== '' ? ' Y 10% EMPRESA' : '')), 0, 1);
    $pdf->Ln(1);

    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->SetFillColor(226, 238, 252);
    $pdf->SetTextColor(15, 23, 42);
    if ($ip_empresa !== '') {
        // 58 + 20 + 24 + 26 + 20 + 20 + 22 = 190
        $pdf->Cell(58, 6.5, pdf_utf8_to_iso('Alumno'), 1, 0, 'L', true);
        $pdf->Cell(20, 6.5, pdf_utf8_to_iso('DNI'), 1, 0, 'C', true);
        $pdf->Cell(24, 6.5, pdf_utf8_to_iso('Total con.'), 1, 0, 'R', true);
        $pdf->Cell(26, 6.5, pdf_utf8_to_iso('IP Empresa'), 1, 0, 'R', true);
        $pdf->Cell(20, 6.5, pdf_utf8_to_iso('% Curso'), 1, 0, 'R', true);
        $pdf->Cell(20, 6.5, pdf_utf8_to_iso('% Conect.'), 1, 0, 'R', true);
        $pdf->Cell(22, 6.5, pdf_utf8_to_iso('10% Emp.'), 1, 1, 'C', true);
    } else {
        // 56 + 20 + 24 + 42 + 24 + 24 = 190
        $pdf->Cell(56, 6.5, pdf_utf8_to_iso('Alumno'), 1, 0, 'L', true);
        $pdf->Cell(20, 6.5, pdf_utf8_to_iso('DNI'), 1, 0, 'C', true);
        $pdf->Cell(24, 6.5, pdf_utf8_to_iso('Total con.'), 1, 0, 'R', true);
        $pdf->Cell(42, 6.5, pdf_utf8_to_iso('IP principal'), 1, 0, 'L', true);
        $pdf->Cell(24, 6.5, pdf_utf8_to_iso('Tiempo IP'), 1, 0, 'R', true);
        $pdf->Cell(24, 6.5, pdf_utf8_to_iso('% Cur / Con'), 1, 1, 'R', true);
    }

    $pdf->SetFont('Arial', '', 7.5);
    foreach ($alumnos as $alSum) {
        if ($pdf->GetY() > 265) {
            $pdf->AddPage();
        }
        $stSum = $student_sessions[$alSum['alumno_id']];
        $nomSum = mb_strtoupper(trim(($alSum['primer_apellido'] ?? '') . ' ' . ($alSum['segundo_apellido'] ?? '')) . ', ' . $alSum['nombre']);
        if (mb_strlen($nomSum) > 34) {
            $nomSum = mb_substr($nomSum, 0, 33) . '.';
        }
        $dniStr = $alSum['dni'] ?: '-';

        if ($ip_empresa !== '') {
            $isMatchRow = ($stSum['empresa_seconds'] > 0);
            if ($isMatchRow) {
                $pdf->SetFillColor(236, 253, 245);
            } else {
                $pdf->SetFillColor(255, 255, 255);
            }
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(58, 6, pdf_utf8_to_iso($nomSum), 1, 0, 'L', $isMatchRow);
            $pdf->Cell(20, 6, pdf_utf8_to_iso($dniStr), 1, 0, 'C', $isMatchRow);
            $pdf->Cell(24, 6, pdf_utf8_to_iso(pdf_format_duration_hm($stSum['total_seconds'])), 1, 0, 'R', $isMatchRow);
            $pdf->Cell(26, 6, pdf_utf8_to_iso(pdf_format_duration_hm($stSum['empresa_seconds'])), 1, 0, 'R', $isMatchRow);
            $pctCStr = $stSum['empresa_pct_curso'] !== null ? number_format($stSum['empresa_pct_curso'], 1, ',', '.') . '%' : '-';
            $pctConStr = number_format($stSum['empresa_pct_conectado'], 1, ',', '.') . '%';
            $pdf->Cell(20, 6, pdf_utf8_to_iso($pctCStr), 1, 0, 'R', $isMatchRow);
            $pdf->Cell(20, 6, pdf_utf8_to_iso($pctConStr), 1, 0, 'R', $isMatchRow);

            $cumple = ($curso_horas > 0) ? $stSum['cumple_10_curso'] : ($stSum['empresa_pct_conectado'] >= 10.0);
            $pdf->SetFont('Arial', 'B', 7.5);
            if ($cumple) {
                $pdf->SetTextColor(21, 128, 61);
                $pdf->Cell(22, 6, 'CUMPLE', 1, 1, 'C', $isMatchRow);
            } else {
                $pdf->SetTextColor(185, 28, 28);
                $pdf->Cell(22, 6, 'NO CUMPLE', 1, 1, 'C', $isMatchRow);
            }
            $pdf->SetFont('Arial', '', 7.5);
        } else {
            $topIp = $stSum['ip_summary'][0] ?? null;
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(56, 6, pdf_utf8_to_iso($nomSum), 1, 0, 'L');
            $pdf->Cell(20, 6, pdf_utf8_to_iso($dniStr), 1, 0, 'C');
            $pdf->Cell(24, 6, pdf_utf8_to_iso(pdf_format_duration_hm($stSum['total_seconds'])), 1, 0, 'R');
            $pdf->Cell(42, 6, pdf_utf8_to_iso($topIp ? $topIp['ip'] : 'Sin accesos'), 1, 0, 'L');
            $pdf->Cell(24, 6, pdf_utf8_to_iso($topIp ? pdf_format_duration_hm($topIp['total_seconds']) : '-'), 1, 0, 'R');
            $pctMix = '-';
            if ($topIp) {
                $pC = $topIp['pct_curso'] !== null ? number_format($topIp['pct_curso'], 1, ',', '.') . '%' : '-';
                $pCon = number_format($topIp['pct_conectado'], 1, ',', '.') . '%';
                $pctMix = $pC . ' / ' . $pCon;
            }
            $pdf->Cell(24, 6, pdf_utf8_to_iso($pctMix), 1, 1, 'R');
        }
    }
    $pdf->Ln(8);
}

// Recorrer alumnos y volcar al PDF
foreach ($alumnos as $alumno) {
    // Si queda poco espacio en la página, insertar salto de página preventivo
    if ($pdf->GetY() > 215) {
        $pdf->AddPage();
    }
    
    $apellidos = trim(($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''));
    $nombre_completo = mb_strtoupper($apellidos . ', ' . $alumno['nombre']);
    $stats = $student_sessions[$alumno['alumno_id']];
    $sessions = $stats['sessions'];
    $ip_summary = $stats['ip_summary'];
    $total_seconds = $stats['total_seconds'];
    
    $pdf->SetFont('Arial', 'B', 10.5);
    $pdf->SetTextColor(0, 108, 228); // Color primario
    $headerAlumno = $nombre_completo;
    if (!empty($alumno['dni'])) {
        $headerAlumno .= ' | DNI: ' . $alumno['dni'];
    }
    $headerAlumno .= ' | Provincia: ' . ($alumno['provincia'] ?? '-');
    $pdf->Cell(0, 7, pdf_utf8_to_iso($headerAlumno), 0, 1);
    
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(30, 41, 59);
    $resumenLine = 'Tiempo total de conexión: ' . pdf_format_duration_hm($total_seconds) . ' | IPs distintas: ' . count($ip_summary);
    if ($ip_empresa !== '') {
        $resumenLine .= ' | IP Empresa: ' . pdf_format_duration_hm($stats['empresa_seconds']);
        if ($stats['empresa_pct_curso'] !== null) {
            $resumenLine .= ' (' . number_format($stats['empresa_pct_curso'], 1, ',', '.') . '% curso';
            $resumenLine .= ' / ' . number_format($stats['empresa_pct_conectado'], 1, ',', '.') . '% conect.)';
        } else {
            $resumenLine .= ' (' . number_format($stats['empresa_pct_conectado'], 1, ',', '.') . '% conect.)';
        }
        if ($curso_horas > 0) {
            $resumenLine .= $stats['cumple_10_curso'] ? ' [CUMPLE 10%]' : ' [NO CUMPLE 10%]';
        }
    }
    $pdf->Cell(0, 5.5, pdf_utf8_to_iso($resumenLine), 0, 1);
    $pdf->Ln(1.5);

    // 1) Tabla Resumen Unificado por IP
    if (!empty($ip_summary)) {
        draw_ip_summary_header($pdf);
        foreach ($ip_summary as $ipr) {
            if ($pdf->GetY() > 265) {
                $pdf->AddPage();
                draw_ip_summary_header($pdf);
            }
            $isMatch = !empty($ipr['matches_empresa']);
            if ($isMatch) {
                $pdf->SetFillColor(236, 253, 245);
                $pdf->SetFont('Arial', 'B', 7.5);
                $pdf->SetTextColor(4, 120, 87);
            } else {
                $pdf->SetFillColor(255, 255, 255);
                $pdf->SetFont('Arial', '', 7.5);
                $pdf->SetTextColor(40, 40, 40);
            }
            $ipLabel = $ipr['ip'] . ($isMatch ? ' [EMP]' : '');
            $pdf->Cell(42, 6, pdf_utf8_to_iso($ipLabel), 1, 0, 'L', $isMatch);
            $pdf->Cell(14, 6, (string)$ipr['sessions_count'], 1, 0, 'C', $isMatch);
            $pdf->Cell(32, 6, date('d/m/Y H:i', $ipr['first_access']), 1, 0, 'C', $isMatch);
            $pdf->Cell(32, 6, date('d/m/Y H:i', $ipr['last_access']), 1, 0, 'C', $isMatch);
            $pdf->Cell(26, 6, pdf_utf8_to_iso(pdf_format_duration_hm($ipr['total_seconds'])), 1, 0, 'R', $isMatch);
            $pctC = $ipr['pct_curso'] !== null ? number_format($ipr['pct_curso'], 1, ',', '.') . '%' : '-';
            $pdf->Cell(22, 6, pdf_utf8_to_iso($pctC), 1, 0, 'R', $isMatch);
            $pdf->Cell(22, 6, pdf_utf8_to_iso(number_format($ipr['pct_conectado'], 1, ',', '.') . '%'), 1, 1, 'R', $isMatch);
        }
        $pdf->Ln(3);
    } else {
        $pdf->SetFont('Arial', 'I', 8);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(190, 6.5, pdf_utf8_to_iso('No se registran accesos al Aula Virtual para este alumno.'), 1, 1, 'C');
        $pdf->Ln(3);
    }

    // 2) Tabla Detalle de Sesiones:
    // - En modo estándar: siempre se muestran (filtradas a IP empresa si solo_ip=1)
    // - En modo IP: se muestran solo las sesiones coincidentes si hay filtro de IP de empresa
    $showSessionsTable = !$is_ip_mode || ($ip_empresa !== '');
    if ($showSessionsTable) {
        $displaySessions = $sessions;
        $displayTotal = $total_seconds;
        $filterApplied = ($ip_empresa !== '' && ($solo_ip || $is_ip_mode));
        if ($filterApplied) {
            $displaySessions = array_values(array_filter($sessions, function($s) {
                return !empty($s['matches_empresa']);
            }));
            $displayTotal = $stats['empresa_seconds'];
        }

        if ($pdf->GetY() > 250) {
            $pdf->AddPage();
        }

        if ($filterApplied) {
            $pdf->SetFont('Arial', 'B', 8);
            $pdf->SetTextColor(4, 120, 87);
            $pdf->Cell(0, 5.5, pdf_utf8_to_iso('Detalle de sesiones desde IP(s) de la empresa:'), 0, 1);
        }

        draw_sessions_header($pdf);

        if (empty($displaySessions)) {
            $emptyMsg = $filterApplied
                ? 'No se registran sesiones para este alumno desde la IP de empresa filtrada.'
                : 'No se registran accesos al Aula Virtual para este alumno.';
            $pdf->Cell(190, 7, pdf_utf8_to_iso($emptyMsg), 1, 1, 'C');
            $pdf->SetFont('Arial', 'B', 8);
            $pdf->Cell(130, 7, pdf_utf8_to_iso($filterApplied ? 'Total IP Empresa' : 'Total'), 1, 0, 'L');
            $pdf->Cell(30, 7, '0 h 0 min', 1, 0, 'R');
            $pdf->Cell(30, 7, '0 h 0 min', 1, 1, 'R');
        } else {
            foreach ($displaySessions as $session) {
                if ($pdf->GetY() > 265) {
                    $pdf->AddPage();
                    draw_sessions_header($pdf);
                }
                $isMatch = !empty($session['matches_empresa']);
                if ($isMatch) {
                    $pdf->SetFillColor(236, 253, 245);
                } else {
                    $pdf->SetFillColor(255, 255, 255);
                }
                $pdf->Cell(24, 6.5, pdf_utf8_to_iso($session['date']), 1, 0, 'L', $isMatch);
                $pdf->Cell(34, 6.5, pdf_utf8_to_iso($session['day']), 1, 0, 'L', $isMatch);
                $pdf->Cell(24, 6.5, pdf_utf8_to_iso($session['start_time']), 1, 0, 'C', $isMatch);
                $pdf->Cell(48, 6.5, pdf_utf8_to_iso($session['ip'] . ($isMatch ? ' [EMP]' : '')), 1, 0, 'L', $isMatch);
                $pdf->Cell(30, 6.5, pdf_utf8_to_iso(pdf_format_duration_hm($session['approx'])), 1, 0, 'R', $isMatch);
                $pdf->Cell(30, 6.5, pdf_utf8_to_iso(pdf_format_duration_hm($session['adjusted'])), 1, 1, 'R', $isMatch);
            }

            // Fila Total
            $pdf->SetFont('Arial', 'B', 8);
            $pdf->Cell(130, 7, pdf_utf8_to_iso($filterApplied ? 'Total IP Empresa' : 'Total'), 1, 0, 'L');
            $pdf->Cell(30, 7, pdf_utf8_to_iso(pdf_format_duration_hm($displayTotal)), 1, 0, 'R');
            $pdf->Cell(30, 7, pdf_utf8_to_iso(pdf_format_duration_hm($displayTotal)), 1, 1, 'R');
        }
    }
    
    $pdf->Ln(7);
}

// Limpiar buffer de salida para evitar "Some data has already been output"
if (ob_get_length()) {
    ob_clean();
}

// Enviar al navegador
$filename = $is_ip_mode
    ? ("justificante_ips_grupo_" . $grupo_id . ".pdf")
    : ("informe_conexion_grupo_" . $grupo_id . ".pdf");
$pdf->Output('I', $filename);
