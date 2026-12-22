<?php
// pdf_logs_moodle.php - Exportación de Registros de Moodle (formato Informes -> Registros)
@set_time_limit(300);
@ini_set('memory_limit', '512M');
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/moodle_db.php';
require_once 'includes/fpdf/fpdf.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_FORMADOR])) {
    die("Acceso denegado.");
}

$courseid = isset($_GET['courseid']) ? (int)$_GET['courseid'] : 0;
$userid   = isset($_GET['userid']) ? (int)$_GET['userid'] : 0;
$alumno_id = isset($_GET['alumno_id']) ? (int)$_GET['alumno_id'] : 0;
$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
$is_tutor_mode = !empty($_GET['tutor']) || !empty($_GET['tutor_id']) || !empty($_GET['tutor_email']) || !empty($_GET['tutor_q']);
$tutor_id = isset($_GET['tutor_id']) ? (int)$_GET['tutor_id'] : 0;
$tutor_email_param = trim((string)($_GET['tutor_email'] ?? ''));
$tutor_q_param = trim((string)($_GET['tutor_q'] ?? ''));

if (!$userid && $alumno_id) {
    $stmtU = $pdo->prepare("SELECT moodle_user_id FROM alumnos WHERE id = ?");
    $stmtU->execute([$alumno_id]);
    $userid = (int)$stmtU->fetchColumn();
}

if (!$courseid && $grupo_id) {
    $stmtG = $pdo->prepare("
        SELECT COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.codigo_plat, 0), 0)
        FROM grupos g
        JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON af.curso_id = c.id
        WHERE g.id = ?
    ");
    $stmtG->execute([$grupo_id]);
    $courseid = (int)$stmtG->fetchColumn();
}

$moodleDb = new MoodleDB();
if (!$moodleDb->isConnected()) {
    die("No se pudo conectar con la base de datos de Moodle.");
}
$mpdo = $moodleDb->getPDO();
$prefix = $moodleDb->getTablePrefix();

// Resolver userid de Moodle por nombre, DNI o email cuando viene ?q=...
$user_q_param = trim((string)($_GET['q'] ?? ''));
if (!$userid && $user_q_param !== '' && !$is_tutor_mode) {
    $qParts = preg_split('/\s+/', $user_q_param, -1, PREG_SPLIT_NO_EMPTY);
    $conds = [];
    $qParams = [];
    foreach ($qParts as $p) {
        $conds[] = "LOWER(CONCAT(firstname, ' ', lastname, ' ', username, ' ', email)) LIKE LOWER(?)";
        $qParams[] = '%' . $p . '%';
    }
    if (!empty($conds)) {
        $stFindU = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE deleted = 0 AND " . implode(' AND ', $conds) . " LIMIT 20");
        $stFindU->execute($qParams);
        $candUids = array_map('intval', $stFindU->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($candUids)) {
            if ($courseid > 0 && count($candUids) > 1) {
                $phU = implode(',', array_fill(0, count($candUids), '?'));
                $stBestU = $mpdo->prepare("
                    SELECT userid, COUNT(*) as cnt
                    FROM {$prefix}logstore_standard_log
                    WHERE courseid = ? AND userid IN ($phU)
                    GROUP BY userid
                    ORDER BY cnt DESC
                    LIMIT 1
                ");
                $stBestU->execute(array_merge([$courseid], $candUids));
                $bestU = (int)$stBestU->fetchColumn();
                $userid = $bestU > 0 ? $bestU : $candUids[0];
            } else {
                $userid = $candUids[0];
            }
        }
    }
}

// Resolver userid de Moodle cuando se solicitan los registros del Tutor
if (!$userid && $is_tutor_mode) {
    $tutorEmails = [];
    $tutorUsernames = [];
    $tutorFullNames = [];

    if ($tutor_email_param !== '') {
        $tutorEmails[] = $tutor_email_param;
    }
    if ($tutor_q_param !== '') {
        $tutorFullNames[] = $tutor_q_param;
    }

    // Buscar tutor en tabla usuarios si viene tutor_id o grupo_id
    if ($tutor_id > 0) {
        $stT = $pdo->prepare("SELECT nombre, apellidos, email, username FROM usuarios WHERE id = ? LIMIT 1");
        $stT->execute([$tutor_id]);
        if ($tRow = $stT->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($tRow['email'])) $tutorEmails[] = trim($tRow['email']);
            if (!empty($tRow['username'])) $tutorUsernames[] = trim($tRow['username']);
            $fn = trim(($tRow['nombre'] ?? '') . ' ' . ($tRow['apellidos'] ?? ''));
            if ($fn !== '') $tutorFullNames[] = $fn;
        }
    } elseif ($grupo_id > 0) {
        $stGT = $pdo->prepare("
            SELECT u1.nombre as g_nom, u1.apellidos as g_ape, u1.email as g_email, u1.username as g_user,
                   u2.nombre as af_nom, u2.apellidos as af_ape, u2.email as af_email, u2.username as af_user,
                   af.email_tutor_gestion
            FROM grupos g
            JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN usuarios u1 ON g.tutor_id = u1.id
            LEFT JOIN usuarios u2 ON af.tutor1_id = u2.id
            WHERE g.id = ?
            LIMIT 1
        ");
        $stGT->execute([$grupo_id]);
        if ($gt = $stGT->fetch(PDO::FETCH_ASSOC)) {
            foreach (['g_email', 'af_email', 'email_tutor_gestion'] as $ek) {
                if (!empty($gt[$ek])) $tutorEmails[] = trim($gt[$ek]);
            }
            foreach (['g_user', 'af_user'] as $uk) {
                if (!empty($gt[$uk])) $tutorUsernames[] = trim($gt[$uk]);
            }
            $fn1 = trim(($gt['g_nom'] ?? '') . ' ' . ($gt['g_ape'] ?? ''));
            $fn2 = trim(($gt['af_nom'] ?? '') . ' ' . ($gt['af_ape'] ?? ''));
            if ($fn1 !== '') $tutorFullNames[] = $fn1;
            if ($fn2 !== '') $tutorFullNames[] = $fn2;
        }
    }

    // Recoger TODOS los candidatos en Moodle (email, username, nombre) y elegir el que tenga más logs en este curso
    $candidateIds = [];
    foreach (array_unique($tutorEmails) as $em) {
        $stM = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE LOWER(email) = LOWER(?) AND deleted = 0");
        $stM->execute([$em]);
        foreach ($stM->fetchAll(PDO::FETCH_COLUMN) as $fid) { $candidateIds[(int)$fid] = true; }
    }
    foreach (array_unique($tutorUsernames) as $un) {
        $stM = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE LOWER(username) = LOWER(?) AND deleted = 0");
        $stM->execute([$un]);
        foreach ($stM->fetchAll(PDO::FETCH_COLUMN) as $fid) { $candidateIds[(int)$fid] = true; }
    }
    foreach (array_unique($tutorFullNames) as $fn) {
        $parts = preg_split('/\s+/', trim($fn));
        if (count($parts) >= 2) {
            $stM = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE deleted = 0 AND LOWER(CONCAT(firstname, ' ', lastname)) LIKE LOWER(?)");
            $stM->execute(['%' . $parts[0] . '%' . $parts[1] . '%']);
            foreach ($stM->fetchAll(PDO::FETCH_COLUMN) as $fid) { $candidateIds[(int)$fid] = true; }
        }
        $stM = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE deleted = 0 AND LOWER(CONCAT(firstname, ' ', lastname)) LIKE LOWER(?)");
        $stM->execute(['%' . $fn . '%']);
        foreach ($stM->fetchAll(PDO::FETCH_COLUMN) as $fid) { $candidateIds[(int)$fid] = true; }
    }

    $candList = array_keys($candidateIds);
    if (!empty($candList)) {
        if ($courseid > 0 && count($candList) > 1) {
            $ph = implode(',', array_fill(0, count($candList), '?'));
            $stBest = $mpdo->prepare("
                SELECT userid, COUNT(*) as cnt
                FROM {$prefix}logstore_standard_log
                WHERE courseid = ? AND userid IN ($ph)
                GROUP BY userid
                ORDER BY cnt DESC
                LIMIT 1
            ");
            $stBest->execute(array_merge([$courseid], $candList));
            $bestUid = (int)$stBest->fetchColumn();
            $userid = $bestUid > 0 ? $bestUid : $candList[0];
        } else {
            $userid = $candList[0];
        }
    }
}

if (!$courseid || !$userid) {
    if ($is_tutor_mode && $courseid && !$userid) {
        die("No se pudo localizar al tutor asignado en Moodle (comprueba que el grupo o la acción formativa tenga tutor asignado con el mismo email/nombre que en el Aula Virtual).");
    }
    die("Faltan parámetros requeridos (courseid y userid).");
}

// Datos del curso y usuario
$stmtC = $mpdo->prepare("SELECT id, shortname, fullname FROM {$prefix}course WHERE id = ?");
$stmtC->execute([$courseid]);
$course = $stmtC->fetch(PDO::FETCH_ASSOC);
if (!$course) die("Curso no encontrado en Moodle.");

$stmtUser = $mpdo->prepare("SELECT id, firstname, lastname, username FROM {$prefix}user WHERE id = ?");
$stmtUser->execute([$userid]);
$mUser = $stmtUser->fetch(PDO::FETCH_ASSOC);
if (!$mUser) die("Usuario no encontrado en Moodle.");

$userFullName = trim($mUser['firstname'] . ' ' . $mUser['lastname']);

// Consultar logs con contexto y nombre de actividad
$sqlLogs = "
    SELECT 
        l.id, l.eventname, l.component, l.action, l.target, l.objecttable, l.objectid,
        l.contextid, l.contextlevel, l.contextinstanceid, l.userid, l.courseid, l.relateduserid,
        l.other, l.timecreated, l.origin, l.ip,
        CONCAT(COALESCE(ru.firstname, ''), ' ', COALESCE(ru.lastname, '')) as related_fullname,
        m.name as modname,
        COALESCE(sc.name, q.name, f.name, r.name, u.name, p.name, b.name, a.name, ch.name, fl.name, gl.name, w.name, '') as mod_title
    FROM {$prefix}logstore_standard_log l
    LEFT JOIN {$prefix}user ru ON l.relateduserid = ru.id
    LEFT JOIN {$prefix}course_modules cm ON (l.contextlevel = 70 AND l.contextinstanceid = cm.id)
    LEFT JOIN {$prefix}modules m ON cm.module = m.id
    LEFT JOIN {$prefix}scorm sc ON (m.name = 'scorm' AND cm.instance = sc.id)
    LEFT JOIN {$prefix}quiz q ON (m.name = 'quiz' AND cm.instance = q.id)
    LEFT JOIN {$prefix}forum f ON (m.name = 'forum' AND cm.instance = f.id)
    LEFT JOIN {$prefix}resource r ON (m.name = 'resource' AND cm.instance = r.id)
    LEFT JOIN {$prefix}url u ON (m.name = 'url' AND cm.instance = u.id)
    LEFT JOIN {$prefix}page p ON (m.name = 'page' AND cm.instance = p.id)
    LEFT JOIN {$prefix}book b ON (m.name = 'book' AND cm.instance = b.id)
    LEFT JOIN {$prefix}assign a ON (m.name = 'assign' AND cm.instance = a.id)
    LEFT JOIN {$prefix}chat ch ON (m.name = 'chat' AND cm.instance = ch.id)
    LEFT JOIN {$prefix}folder fl ON (m.name = 'folder' AND cm.instance = fl.id)
    LEFT JOIN {$prefix}glossary gl ON (m.name = 'glossary' AND cm.instance = gl.id)
    LEFT JOIN {$prefix}wiki w ON (m.name = 'wiki' AND cm.instance = w.id)
    WHERE l.courseid = ? AND l.userid = ?
    ORDER BY l.timecreated DESC, l.id DESC
";
$stmtLogs = $mpdo->prepare($sqlLogs);
$stmtLogs->execute([$courseid, $userid]);

function log_pdf_txt($str) {
    if ($str === null || $str === '') return '';
    $str = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', (string)$str);
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $str);
    if ($converted === false) {
        $converted = mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
    }
    return $converted;
}

function map_component_es($comp) {
    $map = [
        'core' => 'Sistema',
        'mod_scorm' => 'Paquete SCORM',
        'mod_quiz' => 'Cuestionario',
        'mod_forum' => 'Foro',
        'mod_resource' => 'Archivo',
        'mod_url' => 'URL',
        'mod_page' => 'Página',
        'mod_book' => 'Libro',
        'mod_assign' => 'Tarea',
        'mod_folder' => 'Carpeta',
        'mod_glossary' => 'Glosario',
        'mod_chat' => 'Chat',
        'mod_wiki' => 'Wiki',
        'gradereport_user' => 'Informe de usuario',
        'gradereport_overview' => 'Informe general',
        'report_log' => 'Registros',
    ];
    return $map[$comp] ?? $comp;
}

function map_mod_label_es($modname) {
    $map = [
        'scorm' => 'Paquete SCORM',
        'quiz' => 'Cuestionario',
        'forum' => 'Foro',
        'resource' => 'Archivo',
        'url' => 'URL',
        'page' => 'Página',
        'book' => 'Libro',
        'assign' => 'Tarea',
        'folder' => 'Carpeta',
        'glossary' => 'Glosario',
        'chat' => 'Chat',
        'wiki' => 'Wiki',
    ];
    return $map[$modname] ?? ucfirst((string)$modname);
}

function map_event_name_es($eventname) {
    $map = [
        '\core\event\course_viewed' => 'Curso visto',
        '\core\event\course_completed' => 'Curso finalizado',
        '\core\event\course_module_completion_updated' => 'Finalización de actividad de curso actualizada',
        '\core\event\user_graded' => 'Usuario calificado',
        '\core\event\course_user_report_viewed' => 'Informe de usuario del curso visto',
        '\core\event\user_enrolment_created' => 'Usuario matriculado en curso',
        '\mod_scorm\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_scorm\event\sco_launched' => 'Sco iniciado',
        '\mod_quiz\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_quiz\event\attempt_started' => 'Ha comenzado el intento',
        '\mod_quiz\event\attempt_viewed' => 'Intento de cuestionario visualizado',
        '\mod_quiz\event\attempt_autosaved' => 'Intento de cuestionario guardado automáticamente',
        '\mod_quiz\event\attempt_updated' => 'Intento de cuestionario actualizado',
        '\mod_quiz\event\attempt_summary_viewed' => 'Resumen del intento de cuestionario visualizado',
        '\mod_quiz\event\attempt_submitted' => 'Intento enviado',
        '\mod_quiz\event\attempt_reviewed' => 'Intento del cuestionario revisado',
        '\mod_forum\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_forum\event\discussion_viewed' => 'Tema visto',
        '\mod_forum\event\discussion_created' => 'Tema creado',
        '\mod_forum\event\post_created' => 'Mensaje creado',
        '\mod_forum\event\assessable_uploaded' => 'Algún contenido ha sido publicado.',
        '\mod_forum\event\subscription_created' => 'Suscripción activada',
        '\mod_forum\event\discussion_subscription_created' => 'Suscripción a tema activada',
        '\mod_resource\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_url\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_page\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_book\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_folder\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_glossary\event\course_module_viewed' => 'Módulo de curso visto',
        '\mod_chat\event\course_module_viewed' => 'Módulo de curso visto',
        '\gradereport_user\event\grade_report_viewed' => 'Informe de calificaciones del usuario visto',
        '\report_log\event\report_viewed' => 'Informe de registros visto',
    ];
    if (isset($map[$eventname])) return $map[$eventname];
    $parts = explode('\\', (string)$eventname);
    return ucfirst(str_replace('_', ' ', end($parts)));
}

function build_moodle_description($l) {
    $uid = $l['userid'];
    $ruid = $l['relateduserid'];
    $ev = $l['eventname'];
    $cmid = $l['contextinstanceid'];
    $cid = $l['courseid'];
    $oid = $l['objectid'];
    $mod = $l['modname'] ?: str_replace('mod_', '', (string)$l['component']);

    if ($ev === '\core\event\course_viewed') {
        return "The user with id '{$uid}' viewed the course with id '{$cid}'.";
    }
    if ($ev === '\core\event\course_completed') {
        return "The user with id '{$uid}' completed the course with id '{$cid}'.";
    }
    if ($ev === '\core\event\course_module_completion_updated') {
        return "The user with id '{$uid}' updated the completion state for the course module with id '{$cmid}' for the user with id '{$ruid}'.";
    }
    if ($ev === '\mod_scorm\event\sco_launched') {
        return "The user with id '{$uid}' launched the sco with id '{$oid}' for the scorm with course module id '{$cmid}'.";
    }
    if (strpos($ev, 'course_module_viewed') !== false) {
        return "The user with id '{$uid}' viewed the '{$mod}' activity with course module id '{$cmid}'.";
    }
    if ($ev === '\mod_quiz\event\attempt_started') {
        return "The user with id '{$uid}' has started the attempt with id '{$oid}' for the quiz with course module id '{$cmid}'.";
    }
    if ($ev === '\mod_quiz\event\attempt_submitted') {
        return "The user with id '{$uid}' has submitted the attempt with id '{$oid}' for the quiz with course module id '{$cmid}'.";
    }
    if ($ev === '\mod_quiz\event\attempt_reviewed') {
        return "The user with id '{$uid}' has reviewed quiz attempt with id '{$oid}' by user with id '{$ruid}' for the quiz with course module id '{$cmid}'.";
    }
    if ($ev === '\mod_quiz\event\attempt_autosaved') {
        return "The user with id '{$uid}' is working on the attempt with id '{$oid}' for the quiz with course module id '{$cmid}', and their latest responses have been saved automatically.";
    }
    if ($ev === '\core\event\user_graded') {
        return "The user with id '{$uid}' updated the grade with id '{$oid}' for the user with id '{$ruid}'.";
    }
    return "The user with id '{$uid}' performed '{$l['action']}' on '{$l['target']}' (course module/context id '{$cmid}').";
}

class PDF_Moodle_Logs extends FPDF {
    public $widths = [24, 34, 30, 42, 24, 32, 48, 16, 27]; // Total 277mm (A4 Landscape 297 - 20mm margins)

    function Header() {
        $this->SetFont('Times', 'B', 8.5);
        $this->SetDrawColor(0, 0, 0);
        $this->SetLineWidth(0.25);
        $headers = [
            'Hora',
            'Nombre completo del usuario',
            'Usuario afectado',
            'Contexto del evento',
            'Componente',
            'Nombre evento',
            'Descripción',
            'Origen',
            'Dirección IP'
        ];
        $hMax = 10;
        $x0 = $this->GetX();
        $y0 = $this->GetY();
        $cx = $x0;
        foreach ($headers as $i => $h) {
            $w = $this->widths[$i];
            $this->Rect($cx, $y0, $w, $hMax);
            $this->SetXY($cx, $y0 + 1.5);
            $this->MultiCell($w, 3.5, log_pdf_txt($h), 0, 'C');
            $cx += $w;
        }
        $this->SetY($y0 + $hMax);
    }

    function Footer() {
        $this->SetY(-12);
        $this->SetFont('Times', '', 8.5);
        $this->Cell(0, 6, log_pdf_txt('Página ' . $this->PageNo() . ' / {nb}'), 0, 0, 'R');
    }

    function NbLines($w, $txt) {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0) $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string)$txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c == ' ') $sep = $i;
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep == -1) { if ($i == $j) $i++; } else { $i = $sep + 1; }
                $sep = -1; $j = $i; $l = 0; $nl++;
            } else { $i++; }
        }
        return $nl;
    }
}

$pdf = new PDF_Moodle_Logs('L', 'mm', 'A4');
$pdf->AliasNbPages();
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(true, 15);
$pdf->AddPage();
$pdf->SetFont('Times', '', 8);

$userFullNamePdf = log_pdf_txt($userFullName);
$courseCtxPdf = log_pdf_txt('Curso: ' . $course['fullname']);

while ($l = $stmtLogs->fetch(PDO::FETCH_ASSOC)) {
    $horaStr = date('j/n/y,', $l['timecreated']) . "\n" . date('H:i:s', $l['timecreated']);
    $afectado = trim($l['related_fullname']);
    if ($afectado === '') $afectado = '-';

    if ((int)$l['contextlevel'] === 70 && !empty($l['modname'])) {
        $ctxPdf = log_pdf_txt(map_mod_label_es($l['modname']) . ': ' . ($l['mod_title'] ?: 'Actividad'));
    } else {
        $ctxPdf = $courseCtxPdf;
    }

    $compStr = map_component_es($l['component']);
    $evStr   = map_event_name_es($l['eventname']);
    $descStr = build_moodle_description($l);
    $origStr = $l['origin'] ?: 'web';
    $ipStr   = $l['ip'] ?: '';

    $cells = [
        $horaStr,
        $userFullNamePdf,
        log_pdf_txt($afectado),
        $ctxPdf,
        log_pdf_txt($compStr),
        log_pdf_txt($evStr),
        log_pdf_txt($descStr),
        log_pdf_txt($origStr),
        $ipStr
    ];

    $maxLines = 1;
    foreach ($cells as $i => $txt) {
        $nl = $pdf->NbLines($pdf->widths[$i], $txt);
        if ($nl > $maxLines) $maxLines = $nl;
    }
    $rowH = max(7, $maxLines * 3.6 + 2);

    if ($pdf->GetY() + $rowH > $pdf->GetPageHeight() - 15) {
        $pdf->AddPage();
    }

    $x0 = $pdf->GetX();
    $y0 = $pdf->GetY();
    $cx = $x0;
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetLineWidth(0.2);

    foreach ($cells as $i => $txt) {
        $w = $pdf->widths[$i];
        $pdf->Rect($cx, $y0, $w, $rowH);
        $pdf->SetXY($cx, $y0 + 1);
        $pdf->MultiCell($w, 3.6, $txt, 0, 'L');
        $cx += $w;
    }
    $pdf->SetY($y0 + $rowH);
}

$safeCourse = preg_replace('/[^a-zA-Z0-9_-]/', '', $course['shortname']);
$safeUser   = preg_replace('/[^a-zA-Z0-9 _-]/', '', $userFullName);
$filename = "logs_{$safeCourse}_" . date('Ymd-Hi') . "-{$safeUser}.pdf";
$pdf->Output('I', $filename);
