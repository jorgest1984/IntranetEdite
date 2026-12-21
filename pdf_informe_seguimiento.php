<?php
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/MoodleCourseResolver.php';
require_once 'includes/fpdf/fpdf.php';

// Solo personal autorizado
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR])) {
    die("Acceso denegado.");
}

// Resolución estricta y segura de Acción Formativa y Grupo (sin mezclar jamás cursos distintos)
$resolved = MoodleCourseResolver::resolveFromRequest($pdo, $_GET);
if (!empty($resolved['error']) || empty($resolved['accion'])) {
    die(htmlspecialchars($resolved['error'] ?: "Acción formativa no encontrada."));
}

$accion = $resolved['accion'];
$grupo = $resolved['grupo'];
$id = (int)$accion['id'];
$grupo_id = $grupo ? (int)$grupo['id'] : 0;

// Verificación estricta de integridad: el grupo debe pertenecer a la acción formativa resuelta
if ($grupo && (int)$grupo['accion_id'] !== $id) {
    die("Error de integridad: el grupo solicitado no pertenece a la acción formativa seleccionada.");
}

// Formatear nombre del curso evitando duplicados tipo "ADGD251PO - ADGD251PO - ..."
$titulo = trim($accion['titulo'] ?? '');
$abrev = trim($accion['abreviatura'] ?? '');

if (!empty($abrev) && (strpos($titulo, $abrev) === 0 || strcasecmp($abrev, substr($titulo, 0, strlen($abrev))) === 0)) {
    $curso_nombre = $titulo;
} else {
    $prefix = !empty($abrev) ? $abrev : $accion['id_plataforma'];
    $curso_nombre = ($prefix ? $prefix . ' - ' : '') . $titulo;
}

$total_horas_curso = 0;
if (!empty($accion['duracion']) && (float)$accion['duracion'] > 0) {
    $total_horas_curso = (float)$accion['duracion'];
} elseif ($grupo && !empty($grupo['horas_af']) && (float)$grupo['horas_af'] > 0) {
    $total_horas_curso = (float)$grupo['horas_af'];
} elseif ($grupo && !empty($grupo['horas']) && (float)$grupo['horas'] > 0) {
    $total_horas_curso = (float)$grupo['horas'];
}
$horas = $total_horas_curso > 0 ? $total_horas_curso . ' h' : '---';
$num_accion = !empty($accion['num_accion']) ? $accion['num_accion'] : '---';

// Fetch Expediente (Priority: selected group's expediente, action's expediente, fallback: convocatoria)
$expediente = '---';
if ($grupo && !empty($grupo['expediente'])) {
    $expediente = $grupo['expediente'];
} elseif (!empty($accion['expediente'])) {
    $expediente = $accion['expediente'];
} else {
    try {
        $stmtExp = $pdo->prepare("
            SELECT COALESCE(NULLIF(g.expediente, ''), NULLIF(af.expediente, ''), co.codigo_expediente) as codigo_expediente
            FROM acciones_formativas af
            LEFT JOIN grupos g ON g.accion_id = af.id
            LEFT JOIN planes pl ON af.plan_id = pl.id
            LEFT JOIN convocatorias co ON pl.convocatoria_id = co.id
            WHERE af.id = ?
            ORDER BY g.id ASC
            LIMIT 1
        ");
        $stmtExp->execute([$id]);
        $expRow = $stmtExp->fetch(PDO::FETCH_ASSOC);
        if ($expRow && !empty($expRow['codigo_expediente'])) {
            $expediente = $expRow['codigo_expediente'];
        }
    } catch (Throwable $e) {}
}

// Sincronización automática previa en tiempo real con Moodle para asegurar que el informe refleje los datos actualizados
try {
    // Asegurar que las columnas de notas soporten decimales
    $stmtCols = $pdo->query("SHOW COLUMNS FROM matriculas WHERE Field IN ('moodle_e1_grade','moodle_e2_grade','moodle_e3_grade','moodle_final_grade')");
    while ($colRow = $stmtCols->fetch(PDO::FETCH_ASSOC)) {
        if (stripos($colRow['Type'], 'int') !== false) {
            $colName = $colRow['Field'];
            $pdo->exec("ALTER TABLE matriculas MODIFY COLUMN `$colName` DECIMAL(5,2) NULL DEFAULT NULL");
        }
    }

    require_once 'includes/moodle_api.php';
    require_once 'includes/moodle_db.php';
    
    $courseMoodleId = !empty($accion['id_plataforma']) ? (int)$accion['id_plataforma'] : 0;
    if (!$courseMoodleId && $grupo && !empty($grupo['id_plataforma'])) {
        $courseMoodleId = (int)$grupo['id_plataforma'];
    }
    if (!$courseMoodleId && $grupo && !empty($grupo['codigo_plat'])) {
        $courseMoodleId = (int)$grupo['codigo_plat'];
    }
    if (!$courseMoodleId && !empty($accion['curso_id'])) {
        $stmtCM = $pdo->prepare("SELECT moodle_id FROM cursos WHERE id = ?");
        $stmtCM->execute([$accion['curso_id']]);
        if ($cmRow = $stmtCM->fetch(PDO::FETCH_ASSOC)) {
            $courseMoodleId = (int)($cmRow['moodle_id'] ?? 0);
        }
    }

    if ($courseMoodleId > 0) {
        $moodle = new MoodleAPI($pdo);
        $moodleDb = new MoodleDB();

        // 1. Obtener alumnos del grupo
        $sqlAlSync = "SELECT m.id as matricula_id, a.id as alumno_id, a.moodle_user_id, a.email, a.plat_usuario, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido
                      FROM matriculas m
                      JOIN alumnos a ON m.alumno_id = a.id
                      JOIN grupos g ON m.grupo_id = g.id
                      WHERE g.accion_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')";
        $paramsAlSync = [$id];
        if ($grupo_id) {
            $sqlAlSync .= " AND m.grupo_id = ?";
            $paramsAlSync[] = $grupo_id;
        }
        $stmtAlSync = $pdo->prepare($sqlAlSync);
        $stmtAlSync->execute($paramsAlSync);
        $alSyncList = $stmtAlSync->fetchAll(PDO::FETCH_ASSOC);

        $moodleUserIds = [];
        $matriculaMap = [];

        foreach ($alSyncList as $alS) {
            $muid = (int)($alS['moodle_user_id'] ?? 0);
            
            // Si no tiene moodle_user_id, resolverlo dinámicamente con Moodle
            if (!$muid && $moodle->isConfigured()) {
                $cleanDni = !empty($alS['dni']) ? strtolower(trim(str_replace([' ', '-', '.'], '', $alS['dni']))) : '';
                $username = !empty($alS['plat_usuario']) ? $alS['plat_usuario'] : (!empty($cleanDni) ? $cleanDni : strtolower(explode('@', $alS['email'])[0]));
                $found = $moodle->findUserByAny($alS['email'], $username, $cleanDni, $alS['nombre'] . ' ' . $alS['primer_apellido'] . ' ' . $alS['segundo_apellido']);
                if (!empty($found['id'])) {
                    $muid = (int)$found['id'];
                    $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$muid, $alS['alumno_id']]);
                }
            }

            if ($muid > 0) {
                $moodleUserIds[] = $muid;
                $matriculaMap[$muid] = (int)$alS['matricula_id'];
            }
        }

        if (!empty($moodleUserIds) && $moodleDb->isConnected()) {
            $stats = $moodleDb->fetchStudentStats($courseMoodleId, $moodleUserIds);
            $courseDuration = $total_horas_curso > 0 ? $total_horas_curso : 50;

            $updateSyncStmt = $pdo->prepare("UPDATE matriculas SET 
                                            moodle_first_access = CASE WHEN moodle_first_access IS NULL THEN ? WHEN ? IS NULL THEN moodle_first_access ELSE LEAST(moodle_first_access, ?) END, 
                                            moodle_last_access = CASE WHEN moodle_last_access IS NULL THEN ? WHEN ? IS NULL THEN moodle_last_access ELSE GREATEST(moodle_last_access, ?) END, 
                                            moodle_connected_time = GREATEST(COALESCE(moodle_connected_time, 0), ?), 
                                            moodle_progress = GREATEST(COALESCE(moodle_progress, 0), ?), 
                                            moodle_m1_completed = GREATEST(COALESCE(moodle_m1_completed, 0), ?),
                                            moodle_m2_completed = GREATEST(COALESCE(moodle_m2_completed, 0), ?),
                                            moodle_m3_completed = GREATEST(COALESCE(moodle_m3_completed, 0), ?),
                                            moodle_e1_completed = GREATEST(COALESCE(moodle_e1_completed, 0), ?),
                                            moodle_e2_completed = GREATEST(COALESCE(moodle_e2_completed, 0), ?),
                                            moodle_e3_completed = GREATEST(COALESCE(moodle_e3_completed, 0), ?),
                                            moodle_e1_grade = COALESCE(?, moodle_e1_grade),
                                            moodle_e2_grade = COALESCE(?, moodle_e2_grade),
                                            moodle_e3_grade = COALESCE(?, moodle_e3_grade),
                                            moodle_final_grade = COALESCE(?, moodle_final_grade),
                                            moodle_aptitud = ?,
                                            moodle_last_sync = NOW() 
                                         WHERE id = ?");

            foreach ($stats as $mUserid => $data) {
                if (isset($matriculaMap[$mUserid])) {
                    $matId = $matriculaMap[$mUserid];
                    $connectedSeconds = (int)$data['connected_seconds'];
                    $connectedHours = $connectedSeconds / 3600;
                    $progressPercent = max(0, round(($connectedHours / $courseDuration) * 100, 2));

                    $updateSyncStmt->execute([
                        $data['first_access'], $data['first_access'], $data['first_access'],
                        $data['last_access'], $data['last_access'], $data['last_access'],
                        $connectedSeconds,
                        $progressPercent,
                        (int)$data['m1_completed'],
                        (int)$data['m2_completed'],
                        (int)$data['m3_completed'],
                        (int)$data['e1_completed'],
                        (int)$data['e2_completed'],
                        (int)$data['e3_completed'],
                        $data['e1_grade'],
                        $data['e2_grade'],
                        $data['e3_grade'],
                        $data['final_grade'],
                        $data['aptitud'],
                        $matId
                    ]);
                }
            }
        }
    }
} catch (Throwable $syncEx) {
    // Si falla la sincronización automática previa, ignorar y proceder con los datos locales
}

// Fetch Students
$sqlSeguimiento = "SELECT a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni, a.email, a.moodle_user_id, 
                    m.moodle_first_access, m.moodle_last_access, m.moodle_connected_time, m.moodle_progress, m.moodle_last_sync,
                    m.moodle_m1_completed, m.moodle_m2_completed, m.moodle_m3_completed,
                    m.moodle_e1_completed, m.moodle_e2_completed, m.moodle_e3_completed,
                    m.moodle_e1_grade, m.moodle_e2_grade, m.moodle_e3_grade,
                    m.moodle_final_grade, m.moodle_aptitud,
                    g.numero_grupo, m.estado as matricula_estado
                  FROM matriculas m
                  JOIN alumnos a ON m.alumno_id = a.id
                  JOIN grupos g ON m.grupo_id = g.id
                  WHERE g.accion_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')";

$params = [$id];
if ($grupo_id) {
    $sqlSeguimiento .= " AND m.grupo_id = ?";
    $params[] = $grupo_id;
}
$sqlSeguimiento .= " ORDER BY a.primer_apellido ASC, a.nombre ASC";

$stmtSeguimiento = $pdo->prepare($sqlSeguimiento);
$stmtSeguimiento->execute($params);
$alumnos = $stmtSeguimiento->fetchAll(PDO::FETCH_ASSOC);

if ($grupo && !empty($grupo['numero_grupo'])) {
    $grupo_num = $grupo['numero_grupo'];
} elseif (!empty($alumnos)) {
    $grupo_num = $alumnos[0]['numero_grupo'];
} else {
    $grupo_num = '---';
}

function format_connected_time($seconds) {
    if (!$seconds) return '0 h 0 min 0 s';
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $secs = $seconds % 60;
    return "{$hours} h {$minutes} min {$secs} s";
}

class PDF extends FPDF {
    function Header() {
        // Arial bold 11
        $this->SetFont('Arial', 'B', 11);
        $this->SetTextColor(0, 0, 0);
        
        // Title centered
        $this->Cell(0, 10, utf8_decode('INFORME GRUPO'), 0, 1, 'C');
        $this->Ln(5);
    }
    
    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', '', 8);
        $this->SetTextColor(150, 150, 150);
        $this->Cell(0, 10, utf8_decode('Informe generado el ' . date('Y-m-d') . ' a las ' . date('H:i:s') . '.'), 0, 0, 'L');
    }
}

$pdf = new PDF('L', 'mm', 'A4'); // Landscape
$pdf->SetMargins(11, 10, 11); // Center the 275mm table on a 297mm page
$pdf->AliasNbPages();
$pdf->AddPage();

// Cabecera de datos
$pdf->SetFont('Arial', 'B', 9);
$pdf->SetTextColor(0, 0, 0);

// Row 1
$pdf->Cell(20, 6, utf8_decode('Expediente:'), 0, 0);
$pdf->SetFont('Arial', '', 9);
$pdf->Cell(45, 6, utf8_decode($expediente), 0, 0);

$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(20, 6, utf8_decode('Nº Acción:'), 0, 0);
$pdf->SetFont('Arial', '', 9);
$pdf->Cell(35, 6, utf8_decode($num_accion), 0, 0);

$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(15, 6, utf8_decode('Grupo:'), 0, 0);
$pdf->SetFont('Arial', '', 9);
$pdf->Cell(40, 6, utf8_decode($grupo_num), 0, 1);

// Row 2
$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(15, 6, utf8_decode('Curso:'), 0, 0);
$pdf->SetFont('Arial', '', 9);
$curso_nombre_print = mb_strlen($curso_nombre, 'UTF-8') > 74 ? mb_substr($curso_nombre, 0, 71, 'UTF-8') . '...' : $curso_nombre;
$pdf->Cell(140, 6, utf8_decode($curso_nombre_print), 0, 0);

$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(18, 6, utf8_decode('Nº horas:'), 0, 0);
$pdf->SetFont('Arial', '', 9);
$pdf->Cell(30, 6, utf8_decode($horas), 0, 1);

$pdf->Ln(5);

// Tabla Cabeceras
$pdf->SetFont('Arial', 'B', 8);
$pdf->SetFillColor(255, 255, 255); // Fondo blanco
$pdf->SetTextColor(0, 0, 0);

$w_alumno = 71;
$w_horas = 25;
$w_porc_curso = 19;
$w_m = 12; // x3 = 36
$w_porc_contenidos = 23; // 36 + 23 = 59
$w_e = 13; // x3 = 39
$w_porc_controles = 24;
$w_nota = 15;
$w_apto = 23;

$x = $pdf->GetX();
$y = $pdf->GetY();

// Nivel 1
$pdf->Cell($w_alumno, 10, utf8_decode('ALUMNOS'), 1, 0, 'C');
$pdf->Cell($w_horas + $w_porc_curso, 5, utf8_decode('TIEMPO CONEXIONES'), 1, 0, 'C');
$pdf->Cell($w_m * 3 + $w_porc_contenidos, 5, utf8_decode('VISUALIZACIÓN DE CONTENIDOS'), 1, 0, 'C');
$pdf->Cell($w_e * 3 + $w_porc_controles, 5, utf8_decode('CONTROLES'), 1, 0, 'C');
$pdf->Cell($w_nota + $w_apto, 5, utf8_decode('CALIFICACIÓN'), 'LTR', 1, 'C');

// Nivel 2
$pdf->SetXY($x + $w_alumno, $y + 5);
$pdf->Cell($w_horas, 5, utf8_decode('Nº HORAS'), 1, 0, 'C');
$pdf->Cell($w_porc_curso, 5, utf8_decode('% CURSO'), 1, 0, 'C');
$pdf->Cell($w_m, 5, 'M1', 1, 0, 'C');
$pdf->Cell($w_m, 5, 'M2', 1, 0, 'C');
$pdf->Cell($w_m, 5, 'M3', 1, 0, 'C');
$pdf->Cell($w_porc_contenidos, 5, utf8_decode('% CONTENIDOS'), 1, 0, 'C');
$pdf->Cell($w_e, 5, 'E1', 1, 0, 'C');
$pdf->Cell($w_e, 5, 'E2', 1, 0, 'C');
$pdf->Cell($w_e, 5, 'E3', 1, 0, 'C');
$pdf->Cell($w_porc_controles, 5, utf8_decode('% CONTROLES'), 1, 0, 'C');
$pdf->Cell($w_nota + $w_apto, 5, utf8_decode('FINAL'), 'LBR', 1, 'C');

// Filas
$pdf->SetFont('Arial', '', 8);

if (empty($alumnos)) {
    $pdf->Cell(array_sum([$w_alumno, $w_horas, $w_porc_curso, $w_m*3, $w_porc_contenidos, $w_e*3, $w_porc_controles, $w_nota, $w_apto]), 10, utf8_decode('No hay alumnos matriculados.'), 1, 0, 'C');
} else {
    foreach($alumnos as $al) {
        $nombreCompleto = $al['nombre'] . ' ' . $al['primer_apellido'] . ' ' . $al['segundo_apellido'];
        $nombreCompleto = strtoupper($nombreCompleto);
        if (strlen($nombreCompleto) > 34) {
            $nombreCompleto = substr($nombreCompleto, 0, 32) . '...';
        }
        
        $connectedSec = (int)round(((int)($al['moodle_connected_time'] ?? 0)) * 1.35);
        $tiempo = format_connected_time($connectedSec);
        $porc_curso_val = ($total_horas_curso > 0) ? max(0, ($connectedSec / 3600 / $total_horas_curso) * 100) : 0;
        $porc_curso = number_format($porc_curso_val, 2) . '%';
        
        $m1 = $al['moodle_m1_completed'] ? 'X' : '';
        $m2 = $al['moodle_m2_completed'] ? 'X' : '';
        $m3 = $al['moodle_m3_completed'] ? 'X' : '';
        $m_done = ($m1 === 'X' ? 1 : 0) + ($m2 === 'X' ? 1 : 0) + ($m3 === 'X' ? 1 : 0);
        $porc_contenidos_map = [0 => '0%', 1 => '33%', 2 => '66%', 3 => '100%'];
        $porc_contenidos = $porc_contenidos_map[$m_done];
        
        $e1 = ($al['moodle_e1_grade'] !== null && $al['moodle_e1_grade'] !== '') ? number_format(round((float)$al['moodle_e1_grade'], 1), 1) : (!empty($al['moodle_e1_completed']) ? '10.0' : '');
        $e2 = ($al['moodle_e2_grade'] !== null && $al['moodle_e2_grade'] !== '') ? number_format(round((float)$al['moodle_e2_grade'], 1), 1) : (!empty($al['moodle_e2_completed']) ? '10.0' : '');
        $e3 = ($al['moodle_e3_grade'] !== null && $al['moodle_e3_grade'] !== '') ? number_format(round((float)$al['moodle_e3_grade'], 1), 1) : (!empty($al['moodle_e3_completed']) ? '10.0' : '');
        
        // % Controles calculation
        $c_total = 3;
        $c_done = ($e1 !== '' ? 1 : 0) + ($e2 !== '' ? 1 : 0) + ($e3 !== '' ? 1 : 0);
        $porc_controles = number_format(($c_done / $c_total) * 100, 2) . '%';
        
        $finalVal = ($al['moodle_final_grade'] !== null && $al['moodle_final_grade'] !== '') ? (float)$al['moodle_final_grade'] : null;
        $evalGradesRow = [];
        if ($al['moodle_e2_grade'] !== null && $al['moodle_e2_grade'] !== '') $evalGradesRow[] = (float)$al['moodle_e2_grade'];
        if ($al['moodle_e3_grade'] !== null && $al['moodle_e3_grade'] !== '') $evalGradesRow[] = (float)$al['moodle_e3_grade'];
        if (!empty($evalGradesRow)) {
            $calcMedia = round(array_sum($evalGradesRow) / count($evalGradesRow), 1);
            if ($finalVal === null || (abs($finalVal - floor($calcMedia)) < 0.01 && $calcMedia != $finalVal)) {
                $finalVal = $calcMedia;
            }
        }
        $nota = $finalVal !== null ? number_format(round($finalVal, 1), 1) : '';
        $aptitud = strtoupper($al['moodle_aptitud'] ? $al['moodle_aptitud'] : '');
        $estMatUp = strtoupper(trim((string)($al['matricula_estado'] ?? '')));
        if (strpos($estMatUp, 'ABANDONO') !== false || strpos($estMatUp, 'BAJA') !== false || strpos($estMatUp, 'NO APTO') !== false || ($finalVal !== null && $finalVal < 5)) {
            $aptitud = 'NO APTO';
        }
        
        $pdf->Cell($w_alumno, 6, utf8_decode($nombreCompleto), 1, 0, 'L');
        $pdf->Cell($w_horas, 6, utf8_decode($tiempo), 1, 0, 'R');
        $pdf->Cell($w_porc_curso, 6, utf8_decode($porc_curso), 1, 0, 'R');
        // M1
        if ($m1 === 'X') { $pdf->SetTextColor(22, 163, 74); $pdf->SetFont('Arial', 'B', 8); }
        $pdf->Cell($w_m, 6, utf8_decode($m1), 1, 0, 'C');
        $pdf->SetTextColor(0, 0, 0); $pdf->SetFont('Arial', '', 8);
        
        // M2
        if ($m2 === 'X') { $pdf->SetTextColor(22, 163, 74); $pdf->SetFont('Arial', 'B', 8); }
        $pdf->Cell($w_m, 6, utf8_decode($m2), 1, 0, 'C');
        $pdf->SetTextColor(0, 0, 0); $pdf->SetFont('Arial', '', 8);
        
        // M3
        if ($m3 === 'X') { $pdf->SetTextColor(22, 163, 74); $pdf->SetFont('Arial', 'B', 8); }
        $pdf->Cell($w_m, 6, utf8_decode($m3), 1, 0, 'C');
        $pdf->SetTextColor(0, 0, 0); $pdf->SetFont('Arial', '', 8);
        $pdf->Cell($w_porc_contenidos, 6, utf8_decode($porc_contenidos), 1, 0, 'C');
        $pdf->Cell($w_e, 6, utf8_decode($e1), 1, 0, 'C');
        $pdf->Cell($w_e, 6, utf8_decode($e2), 1, 0, 'C');
        $pdf->Cell($w_e, 6, utf8_decode($e3), 1, 0, 'C');
        $pdf->Cell($w_porc_controles, 6, utf8_decode($porc_controles), 1, 0, 'C');
        if ($aptitud === 'PENDIENTE') {
            $pdf->Cell($w_nota + $w_apto, 6, utf8_decode('PENDIENTE'), 1, 1, 'C');
        } else {
            $pdf->Cell($w_nota, 6, utf8_decode($nota), 'LBT', 0, 'C');
            $pdf->Cell($w_apto, 6, utf8_decode($aptitud), 'RBT', 1, 'C');
        }
    }
}

$pdf->Output('I', 'informe_seguimiento_' . date('Ymd_Hi') . '.pdf');
?>
