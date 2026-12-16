<?php
// pdf_acta_evaluacion.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/fpdf/fpdf.php';

// Control de acceso y configuración inicial
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL])) {
    header("Location: dashboard.php");
    exit();
}

$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
$accion_id = isset($_GET['accion_id']) ? (int)$_GET['accion_id'] : 0;

if (!$grupo_id || !$accion_id) {
    die("Faltan parámetros requeridos (Acción Formativa y Grupo).");
}

// Auto-crear columna DNI si no existe (evita errores si el usuario no ejecutó el script)
try {
    $pdo->exec("ALTER TABLE usuarios ADD COLUMN dni VARCHAR(20) DEFAULT NULL AFTER apellidos");
} catch (PDOException $e) {
    // Si ya existe u otro error menor, ignorar
}

// 1. Obtener datos de cabecera
$stmt = $pdo->prepare("SELECT g.*, af.num_accion, af.titulo as curso_titulo, 
                              COALESCE(NULLIF(af.duracion, 0), NULLIF(g.horas_af, 0), 0) as horas_curso,
                              COALESCE(NULLIF(g.expediente, ''), c.codigo_expediente) as codigo_expediente, u.nombre as tutor_nombre, u.apellidos as tutor_apellidos, pd.dni as tutor_dni
                       FROM grupos g
                       JOIN acciones_formativas af ON g.accion_id = af.id
                       LEFT JOIN planes p ON af.plan_id = p.id
                       LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
                       LEFT JOIN usuarios u ON g.tutor_id = u.id
                       LEFT JOIN profesorado_detalles pd ON u.id = pd.usuario_id
                       WHERE g.id = ? AND af.id = ?");
$stmt->execute([$grupo_id, $accion_id]);
$grupo = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$grupo) {
    die("Grupo no encontrado.");
}

// 2. Obtener todos los alumnos del grupo
$stmtAl = $pdo->prepare("SELECT m.id as matricula_id, m.estado as matricula_estado,
                                m.moodle_e1_grade, m.moodle_e2_grade, m.moodle_e3_grade, 
                                m.moodle_e1_completed, m.moodle_e2_completed, m.moodle_e3_completed,
                                m.moodle_final_grade,
                                a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido
                         FROM matriculas m
                         JOIN alumnos a ON m.alumno_id = a.id
                         WHERE m.grupo_id = ?
                           AND a.email NOT LIKE 'tutora.%'
                           AND a.email NOT LIKE 'tutor.%'
                           AND a.email NOT LIKE '%@avefp.es'
                           AND a.nombre NOT LIKE '%Inspector%'
                           AND a.nombre NOT LIKE '%SEPE%'
                           AND a.dni NOT LIKE 'e25%'
                           AND a.dni NOT LIKE 'e24%'
                         ORDER BY (CASE WHEN UPPER(m.estado) IN ('BAJA', 'ABANDONO', 'CANCELADA') THEN 1 ELSE 0 END) ASC, a.primer_apellido ASC, a.segundo_apellido ASC, a.nombre ASC");
$stmtAl->execute([$grupo_id]);
$alumnos = $stmtAl->fetchAll(PDO::FETCH_ASSOC);

function pdf_utf8_to_iso($str) {
    if ($str === null || $str === '') return '';
    if (function_exists('mb_convert_encoding')) return mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $str);
        if ($converted !== false) return $converted;
    }
    return @utf8_decode($str);
}

// Generador de PDF
class ActaPDF extends FPDF {
    private $grupo;
    
    public function setGrupoData($g) {
        $this->grupo = $g;
    }

    function Header() {
        // Logotipos Individuales
        $x = 10;
        if (file_exists('img/logo_fundae.png')) {
            $this->Image('img/logo_fundae.png', $x, 8, 25);
            $x += 28;
        }

        if (file_exists('img/logo_sepe.png')) {
            $this->Image('img/logo_sepe.png', $x, 8, 25);
        }
        
        if (file_exists('img/logo_efp.png')) {
            $this->Image('img/logo_efp.png', 160, 8, 30);
        }
        
        $this->Ln(20);
        
        $this->SetFont('Arial', 'B', 11);
        $this->Cell(0, 10, pdf_utf8_to_iso('ACTA DE EVALUACIÓN FINAL DE GRUPO'), 0, 1, 'C');
        $this->Ln(5);
        
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(22, 5, 'Expediente: ', 0, 0);
        $this->SetFont('Arial', '', 9);
        $this->Cell(40, 5, pdf_utf8_to_iso($this->grupo['codigo_expediente']), 0, 0);
        
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(20, 5, pdf_utf8_to_iso('Nº Accion: '), 0, 0);
        $this->SetFont('Arial', '', 9);
        $this->Cell(20, 5, $this->grupo['num_accion'], 0, 0);
        
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(15, 5, 'Grupo: ', 0, 0);
        $this->SetFont('Arial', '', 9);
        $this->Cell(20, 5, $this->grupo['numero_grupo'], 0, 1);
        
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(12, 5, 'Curso: ', 0, 0);
        $this->SetFont('Arial', '', 9);
        $this->Cell(140, 5, pdf_utf8_to_iso($this->grupo['curso_titulo']), 0, 0);
        
        // Nº horas
        $horas_txt = !empty($this->grupo['horas_curso']) ? $this->grupo['horas_curso'] . ' h' : '20 h';
        $this->SetFont('Arial', 'B', 9);
        $this->Cell(20, 5, pdf_utf8_to_iso('Nº horas: '), 0, 0, 'R');
        $this->SetFont('Arial', '', 9);
        $this->Cell(10, 5, $horas_txt, 0, 1, 'L');
        
        $this->Ln(5);
    }
}

$pdf = new ActaPDF();
$pdf->setGrupoData($grupo);
$pdf->AliasNbPages();
$pdf->SetAutoPageBreak(true, 40); // Leave space for signatures
$pdf->AddPage();

// Cabeceras de la tabla (Row 1)
$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(90, 6, '', 'LTR', 0, 'C');
$pdf->Cell(60, 6, 'CONTROLES', 1, 0, 'C');
$pdf->Cell(40, 6, pdf_utf8_to_iso('CALIFICACIÓN'), 'LTR', 1, 'C');

// Cabeceras de la tabla (Row 2)
$pdf->Cell(90, 6, 'ALUMNOS', 'LBR', 0, 'C');
$pdf->Cell(12, 6, 'E1', 1, 0, 'C');
$pdf->Cell(12, 6, 'E2', 1, 0, 'C');
$pdf->Cell(12, 6, 'E3', 1, 0, 'C');
$pdf->Cell(24, 6, '% CONTROLES', 1, 0, 'C');
$pdf->Cell(20, 6, 'FINAL', 'LBR', 0, 'C');
$pdf->Cell(20, 6, '', 'BR', 1, 'C'); // Under CALIFICACION but no text

// Contenido de la tabla (ajuste dinámico de altura de fila para que todo quepa en 1 página)
$pdf->SetAutoPageBreak(true, 10);
$numAlumnos = count($alumnos);
if ($numAlumnos <= 18) {
    $rowH = 6.5;
    $rowFont = 9;
} elseif ($numAlumnos <= 24) {
    $rowH = 5.6;
    $rowFont = 8.5;
} else {
    $rowH = 5.0;
    $rowFont = 8;
}
$pdf->SetFont('Arial', '', $rowFont);

if (empty($alumnos)) {
    $pdf->Cell(190, 8, pdf_utf8_to_iso('No hay alumnos matriculados en este grupo.'), 1, 1, 'C');
} else {
    foreach ($alumnos as $alumno) {
        $apellidos = trim(($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''));
        $nombre_completo = mb_strtoupper($apellidos . ', ' . $alumno['nombre']);
        
        $estado_upper = strtoupper(trim((string)($alumno['matricula_estado'] ?? '')));
        $isBajaOrAbandono = (
            strpos($estado_upper, 'BAJA') !== false ||
            strpos($estado_upper, 'ABANDONO') !== false ||
            strpos($estado_upper, 'CANCELAD') !== false ||
            strpos($estado_upper, 'ANULAD') !== false ||
            !empty($alumno['fecha_abandono'])
        );
        
        $e1_done = !empty($alumno['moodle_e1_completed']);
        $e2_done = !empty($alumno['moodle_e2_completed']);
        $e3_done = !empty($alumno['moodle_e3_completed']);
        
        $isCompleted = ($e1_done && $e2_done && $e3_done);

        // Notas individuales (sin truncar con floor; mostrar 1 decimal si lo tiene)
        $fmtInd = function($v) {
            if ($v === null || $v === '') return '-';
            $r = round((float)$v, 1);
            return (floor($r) == $r) ? number_format($r, 0) : number_format($r, 1);
        };
        $e1 = $fmtInd($alumno['moodle_e1_grade']);
        $e2 = $fmtInd($alumno['moodle_e2_grade']);
        $e3 = $fmtInd($alumno['moodle_e3_grade']);

        // Porcentaje de controles y nota media final (SOLO E2 y E3; E1 es prueba de nivel y no contabiliza)
        $mediaNum = null;
        $grades = [];
        if ($alumno['moodle_e2_grade'] !== null && $alumno['moodle_e2_grade'] !== '') {
            $grades[] = (float)$alumno['moodle_e2_grade'];
        }
        if ($alumno['moodle_e3_grade'] !== null && $alumno['moodle_e3_grade'] !== '') {
            $grades[] = (float)$alumno['moodle_e3_grade'];
        }

        if ($isCompleted) {
            $pctControles = '100.00%';
            if (count($grades) > 0) {
                $mediaNum = round(array_sum($grades) / count($grades), 1);
            } elseif ($alumno['moodle_final_grade'] !== null && $alumno['moodle_final_grade'] !== '') {
                $mediaNum = round((float)$alumno['moodle_final_grade'], 1);
            } else {
                $mediaNum = 10.0;
            }
            $media = number_format($mediaNum, 1);
        } else {
            $countDone = ($e1_done ? 1 : 0) + ($e2_done ? 1 : 0) + ($e3_done ? 1 : 0);
            $pctControles = $countDone > 0 ? number_format(($countDone / 3) * 100, 2) . '%' : '0.00%';
            $mediaNum = count($grades) > 0 ? round(array_sum($grades) / count($grades), 1) : null;
            $media = $mediaNum !== null ? number_format($mediaNum, 1) : '-';
        }

        if ($isBajaOrAbandono) {
            $calificacion = 'NO APTO';
        } elseif ($isCompleted && ($mediaNum === null || $mediaNum >= 5)) {
            $calificacion = 'APTO';
        } else {
            $calificacion = 'NO APTO';
        }

        $pdf->Cell(90, $rowH, pdf_utf8_to_iso($nombre_completo), 1, 0, 'L');
        $pdf->Cell(12, $rowH, pdf_utf8_to_iso($e1), 1, 0, 'C');
        $pdf->Cell(12, $rowH, pdf_utf8_to_iso($e2), 1, 0, 'C');
        $pdf->Cell(12, $rowH, pdf_utf8_to_iso($e3), 1, 0, 'C');
        $pdf->Cell(24, $rowH, pdf_utf8_to_iso($pctControles), 1, 0, 'C');
        $pdf->Cell(20, $rowH, pdf_utf8_to_iso($media), 1, 0, 'C');
        $pdf->Cell(20, $rowH, pdf_utf8_to_iso($calificacion), 1, 1, 'C');
    }
}

$pdf->Ln(8);

// Evitar que el bloque de firmas se parta entre dos páginas
if ($pdf->GetY() + 38 > 287) {
    $pdf->AddPage();
}

// Firmas
$pdf->SetFont('Arial', '', 10);
$pdf->Cell(95, 6, 'El centro:', 0, 0, 'L');
$pdf->Cell(95, 6, 'El formador:', 0, 1, 'L');

$y = $pdf->GetY();

if (file_exists('img/firma_mars.png')) {
    $pdf->Image('img/firma_mars.png', 10, $y + 2, 44);
}

$tutor_nombre = pdf_utf8_to_iso(trim($grupo['tutor_nombre'] . ' ' . $grupo['tutor_apellidos']));
if (empty(trim($tutor_nombre))) $tutor_nombre = '______________________________';

$tutor_dni = pdf_utf8_to_iso(trim($grupo['tutor_dni'] ?? ''));
if (empty(trim($tutor_dni))) $tutor_dni = '_________________';

$pdf->SetXY(105, $y + 22);
$pdf->Cell(95, 5, $tutor_nombre, 0, 1, 'L');
$pdf->SetX(105);
$pdf->Cell(95, 5, 'NIF: ' . $tutor_dni, 0, 1, 'L');

// Output
$filename = "Acta_Evaluacion_Final_Accion_" . $grupo['num_accion'] . "_Grupo_" . $grupo['numero_grupo'] . ".pdf";
$pdf->Output('I', $filename);
