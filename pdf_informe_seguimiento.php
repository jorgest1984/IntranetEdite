<?php
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/fpdf/fpdf.php';

// Solo personal autorizado
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR])) {
    die("Acceso denegado.");
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$moodle_id = isset($_GET['moodle_id']) ? (int)$_GET['moodle_id'] : (isset($_GET['cursoid']) ? (int)$_GET['cursoid'] : 0);
$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
$curso_id = isset($_GET['curso_id']) ? (int)$_GET['curso_id'] : 0;
$af_id = isset($_GET['af_id']) ? (int)$_GET['af_id'] : (isset($_GET['accion_id']) ? (int)$_GET['accion_id'] : 0);
$matricula_id = isset($_GET['matricula_id']) ? (int)$_GET['matricula_id'] : (isset($_GET['mat_id']) ? (int)$_GET['mat_id'] : 0);
$grupo_param = isset($_GET['grupo']) ? trim($_GET['grupo']) : (isset($_GET['g']) ? trim($_GET['g']) : (isset($_GET['numero_grupo']) ? trim($_GET['numero_grupo']) : ''));
$source = isset($_GET['source']) ? $_GET['source'] : '';

$accion = null;
$grupo = null;

// 1. Si se pasa grupo_id explícito por ID de tabla grupos
if ($grupo_id) {
    $stmtG = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
    $stmtG->execute([$grupo_id]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
    if ($grupo && !empty($grupo['accion_id'])) {
        $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
        $stmtA->execute([$grupo['accion_id']]);
        $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
    }
}

// 2. Si se pasa af_id / accion_id explícito
if (!$accion && $af_id) {
    $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
    $stmtA->execute([$af_id]);
    $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
}

// 3. Si se pasa curso_id explícito
if (!$accion && $curso_id) {
    $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ?");
    $stmtA->execute([$curso_id]);
    $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
    if (!$accion) {
        $stmtCur = $pdo->prepare("SELECT id, moodle_id FROM cursos WHERE id = ?");
        $stmtCur->execute([$curso_id]);
        $cRow = $stmtCur->fetch(PDO::FETCH_ASSOC);
        if ($cRow && !empty($cRow['moodle_id'])) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id_plataforma = ?");
            $stmtA->execute([$cRow['moodle_id']]);
            $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
        }
    }
}

// 4. Si se pasa matricula_id explícito
if (!$accion && $matricula_id) {
    $stmtMat = $pdo->prepare("SELECT m.*, g.accion_id FROM matriculas m LEFT JOIN grupos g ON m.grupo_id = g.id WHERE m.id = ?");
    $stmtMat->execute([$matricula_id]);
    $matRow = $stmtMat->fetch(PDO::FETCH_ASSOC);
    if ($matRow) {
        if (!empty($matRow['grupo_id']) && !$grupo) {
            $grupo_id = (int)$matRow['grupo_id'];
            $stmtG = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
            $stmtG->execute([$grupo_id]);
            $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
        }
        if (!empty($matRow['accion_id'])) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
            $stmtA->execute([$matRow['accion_id']]);
            $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
        }
    }
}

// 5. Si se pasa moodle_id / cursoid o petición proveniente de Moodle (source=moodle, referer Moodle, o ?id=X&grupo=Y)
$resolveByMoodleCourseId = function($mCourseId) use ($pdo) {
    if (!$mCourseId) return null;
    $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id_plataforma = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$mCourseId]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;

    $stCur = $pdo->prepare("SELECT id, moodle_id FROM cursos WHERE moodle_id = ? ORDER BY id DESC LIMIT 1");
    $stCur->execute([$mCourseId]);
    if ($curRow = $stCur->fetch(PDO::FETCH_ASSOC)) {
        $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ? OR id_plataforma = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$curRow['id'], $curRow['moodle_id']]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;
    }

    $stG = $pdo->prepare("SELECT accion_id FROM grupos WHERE id_plataforma = ? OR codigo_plat = ? ORDER BY id DESC LIMIT 1");
    $stG->execute([$mCourseId, (string)$mCourseId]);
    if ($accId = (int)$stG->fetchColumn()) {
        $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
        $st->execute([$accId]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;
    }
    return null;
};

if (!$accion && $moodle_id) {
    $accion = $resolveByMoodleCourseId($moodle_id);
}

$isMoodleReferer = !empty($_SERVER['HTTP_REFERER']) && (stripos($_SERVER['HTTP_REFERER'], 'aulavirtual') !== false || stripos($_SERVER['HTTP_REFERER'], 'moodle') !== false);
$isMoodleCall = ($source === 'moodle' || $isMoodleReferer || ($id > 0 && $grupo_param !== ''));

if (!$accion && $isMoodleCall && $id) {
    $accion = $resolveByMoodleCourseId($id);
}

// 6. Si se pasa $id (resolución inteligente multi-entidad)
if (!$accion && $id) {
    // A. Comprobar si $id es directamente el ID de acciones_formativas
    $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
    $stmtA->execute([$id]);
    $accion = $stmtA->fetch(PDO::FETCH_ASSOC);

    // B. Comprobar si $id es id_plataforma (Moodle course ID) o cursos.moodle_id antes que curso_id local
    if (!$accion) {
        $stmtPlat = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id_plataforma = ? LIMIT 1");
        $stmtPlat->execute([$id]);
        $accion = $stmtPlat->fetch(PDO::FETCH_ASSOC);
    }

    if (!$accion) {
        $stmtCurM = $pdo->prepare("SELECT id, moodle_id FROM cursos WHERE moodle_id = ? LIMIT 1");
        $stmtCurM->execute([$id]);
        if ($curMRow = $stmtCurM->fetch(PDO::FETCH_ASSOC)) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ? OR id_plataforma = ? LIMIT 1");
            $stmtA->execute([$curMRow['id'], $curMRow['moodle_id']]);
            $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
        }
    }

    // C. Comprobar si $id es el curso_id de acciones_formativas o cursos.id local
    // (No ejecutar si la petición proviene de Moodle, para evitar colisiones entre moodle_id y cursos.id local)
    if (!$accion && $source !== 'moodle' && !$isMoodleReferer) {
        $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ?");
        $stmtA->execute([$id]);
        $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
    }

    if (!$accion && $source !== 'moodle' && !$isMoodleReferer) {
        $stmtCur = $pdo->prepare("SELECT id, moodle_id FROM cursos WHERE id = ?");
        $stmtCur->execute([$id]);
        $curRow = $stmtCur->fetch(PDO::FETCH_ASSOC);
        if ($curRow) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ? OR id_plataforma = ? OR id_plataforma = ? LIMIT 1");
            $stmtA->execute([$curRow['id'], $curRow['moodle_id'], $curRow['id']]);
            $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
        }
    }

    // D. Comprobar si $id es directamente un grupo_id de la tabla grupos
    if (!$accion) {
        $stmtG = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
        $stmtG->execute([$id]);
        $possibleGrupo = $stmtG->fetch(PDO::FETCH_ASSOC);
        if ($possibleGrupo && !empty($possibleGrupo['accion_id'])) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
            $stmtA->execute([$possibleGrupo['accion_id']]);
            $possibleAccion = $stmtA->fetch(PDO::FETCH_ASSOC);
            if ($possibleAccion) {
                $accion = $possibleAccion;
                $grupo = $possibleGrupo;
                $grupo_id = $grupo['id'];
            }
        }
    }

    // E. Comprobar si $id es una matrícula de la tabla matriculas
    if (!$accion) {
        $stmtM = $pdo->prepare("SELECT m.*, g.accion_id FROM matriculas m LEFT JOIN grupos g ON m.grupo_id = g.id WHERE m.id = ?");
        $stmtM->execute([$id]);
        $matRow = $stmtM->fetch(PDO::FETCH_ASSOC);
        if ($matRow && !empty($matRow['accion_id'])) {
            $stmtA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
            $stmtA->execute([$matRow['accion_id']]);
            $accion = $stmtA->fetch(PDO::FETCH_ASSOC);
            if ($accion && !empty($matRow['grupo_id']) && !$grupo) {
                $grupo_id = (int)$matRow['grupo_id'];
                $stmtG = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
                $stmtG->execute([$grupo_id]);
                $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
            }
        }
    }

    // F. Comprobar si $id es id_plataforma (Moodle course ID)
    if (!$accion) {
        $stmtPlat = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id_plataforma = ?");
        $stmtPlat->execute([$id]);
        $platAccion = $stmtPlat->fetch(PDO::FETCH_ASSOC);
        if ($platAccion) {
            $accion = $platAccion;
        }
    }

    // G. Comprobar si $id es el num_accion
    if (!$accion) {
        $stmtNum = $pdo->prepare("SELECT * FROM acciones_formativas WHERE num_accion = ? ORDER BY id DESC LIMIT 1");
        $stmtNum->execute([$id]);
        $accion = $stmtNum->fetch(PDO::FETCH_ASSOC);
    }
}

if (!$accion) {
    die("Acción formativa no encontrada.");
}

// Reasignar el ID real de la intranet
$id = (int)$accion['id'];

// Si se pasó un número de grupo (ej: ?grupo=1 o ?grupo=2 o ?g=2)
if (!$grupo && !empty($grupo_param)) {
    $stmtG = $pdo->prepare("SELECT * FROM grupos WHERE accion_id = ? AND (numero_grupo = ? OR numero_grupo = ? OR id = ?) LIMIT 1");
    $stmtG->execute([$id, $grupo_param, 'G' . $grupo_param, (int)$grupo_param]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
    if ($grupo) {
        $grupo_id = (int)$grupo['id'];
    }
}

// Si aún no tenemos grupo_id definido, seleccionar el Grupo 1 por defecto
if (!$grupo_id) {
    $stmtAllG = $pdo->prepare("SELECT * FROM grupos WHERE accion_id = ? ORDER BY (CASE WHEN numero_grupo = '1' OR numero_grupo = 'G1' THEN 0 ELSE 1 END) ASC, CAST(numero_grupo AS UNSIGNED) ASC, id ASC");
    $stmtAllG->execute([$id]);
    $grupos_accion = $stmtAllG->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($grupos_accion)) {
        $grupo = $grupos_accion[0];
        $grupo_id = (int)$grupo['id'];
    } elseif (!empty($accion['curso_id'])) {
        $stmtGByCurso = $pdo->prepare("SELECT * FROM grupos WHERE curso_id = ? ORDER BY (CASE WHEN numero_grupo = '1' OR numero_grupo = 'G1' THEN 0 ELSE 1 END) ASC, CAST(numero_grupo AS UNSIGNED) ASC, id ASC LIMIT 1");
        $stmtGByCurso->execute([$accion['curso_id']]);
        $gByCurso = $stmtGByCurso->fetch(PDO::FETCH_ASSOC);
        if ($gByCurso) {
            $grupo = $gByCurso;
            $grupo_id = (int)$grupo['id'];
        }
    }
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
                                            moodle_first_access = ?, 
                                            moodle_last_access = ?, 
                                            moodle_connected_time = ?, 
                                            moodle_progress = ?, 
                                            moodle_m1_completed = ?,
                                            moodle_m2_completed = ?,
                                            moodle_m3_completed = ?,
                                            moodle_e1_completed = ?,
                                            moodle_e2_completed = ?,
                                            moodle_e3_completed = ?,
                                            moodle_e1_grade = ?,
                                            moodle_e2_grade = ?,
                                            moodle_e3_grade = ?,
                                            moodle_final_grade = ?,
                                            moodle_aptitud = ?,
                                            moodle_last_sync = NOW() 
                                         WHERE id = ?");

            foreach ($stats as $mUserid => $data) {
                if (isset($matriculaMap[$mUserid])) {
                    $matId = $matriculaMap[$mUserid];
                    $connectedSeconds = (int)$data['connected_seconds'];
                    $connectedHours = $connectedSeconds / 3600;
                    $progressPercent = min(100, max(0, round(($connectedHours / $courseDuration) * 100, 2)));

                    $updateSyncStmt->execute([
                        $data['first_access'],
                        $data['last_access'],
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
        $porc_curso_val = ($total_horas_curso > 0) ? min(100, ($connectedSec / 3600 / $total_horas_curso) * 100) : 0;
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
