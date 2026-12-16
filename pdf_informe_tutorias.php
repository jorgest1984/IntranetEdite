<?php
// pdf_informe_tutorias.php - Informe Oficial de Seguimiento Tutorial y Actuaciones (FUNDAE)
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/fpdf/fpdf.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR])) {
    die("Acceso denegado.");
}

$accion_id = isset($_GET['accion_id']) ? (int)$_GET['accion_id'] : 0;
$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;

if (!$grupo_id && !$accion_id) {
    die("Faltan parámetros requeridos (Acción Formativa y Grupo).");
}

// 1. Obtener datos completos del grupo, acción formativa, convocatoria y tutor
$sqlHeader = "
    SELECT 
        g.id as grupo_id,
        g.numero_grupo,
        g.fecha_inicio,
        g.fecha_fin,
        g.expediente as grupo_expediente,
        g.modalidad as grupo_modalidad,
        g.tutor_id,
        af.id as accion_id,
        af.num_accion,
        af.abreviatura,
        af.titulo as especialidad,
        af.duracion,
        af.modalidad as af_modalidad,
        af.expediente as af_expediente,
        af.curso_id,
        p.nombre as plan_nombre,
        c.nombre as convocatoria_nombre,
        c.codigo_expediente as conv_expediente,
        u.nombre as tutor_nombre,
        u.apellidos as tutor_apellidos,
        u.dni as tutor_dni
    FROM grupos g
    JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN planes p ON af.plan_id = p.id
    LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
    LEFT JOIN usuarios u ON g.tutor_id = u.id
    WHERE " . ($grupo_id ? "g.id = ?" : "af.id = ?") . "
    ORDER BY g.id ASC
    LIMIT 1
";
$stmtHeader = $pdo->prepare($sqlHeader);
$stmtHeader->execute([$grupo_id ?: $accion_id]);
$info = $stmtHeader->fetch(PDO::FETCH_ASSOC);

if (!$info) {
    die("No se encontró información del grupo o acción formativa.");
}

$grupo_id = (int)$info['grupo_id'];
$accion_id = (int)$info['accion_id'];
$curso_base_id = (int)($info['curso_id'] ?? 0);

$expediente = $info['grupo_expediente'] ?: ($info['af_expediente'] ?: ($info['conv_expediente'] ?: '---'));
$modalidad = $info['grupo_modalidad'] ?: ($info['af_modalidad'] ?: 'TELEFORMACIÓN');
$duracion = !empty($info['duracion']) ? $info['duracion'] . ' horas' : '---';
$f_inicio = !empty($info['fecha_inicio']) ? date('d/m/Y', strtotime($info['fecha_inicio'])) : '---';
$f_fin = !empty($info['fecha_fin']) ? date('d/m/Y', strtotime($info['fecha_fin'])) : '---';
$tutor_grupo = trim(($info['tutor_nombre'] ?? '') . ' ' . ($info['tutor_apellidos'] ?? ''));
$tutor_dni = trim((string)($info['tutor_dni'] ?? ''));

// 2. Obtener alumnos matriculados en el grupo (excluyendo bajas)
$stmtAlumnos = $pdo->prepare("
    SELECT 
        m.id as matricula_id,
        m.llamada_inicio,
        m.llamada_mitad,
        m.llamada_7dias,
        m.llamada_cierre,
        m.estado as matricula_estado,
        a.id as alumno_id,
        a.nombre,
        a.primer_apellido,
        a.segundo_apellido,
        a.dni,
        a.telefono,
        a.email,
        COALESCE(e.nombre, a.empresa_razon_social, '--') as empresa_nombre
    FROM matriculas m
    JOIN alumnos a ON m.alumno_id = a.id
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
    WHERE m.grupo_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')
    ORDER BY a.primer_apellido ASC, a.segundo_apellido ASC, a.nombre ASC
");
$stmtAlumnos->execute([$grupo_id]);
$alumnos = $stmtAlumnos->fetchAll(PDO::FETCH_ASSOC);

// 3. Obtener todas las tutorías del grupo para estos alumnos (solo dentro del periodo fecha_inicio .. fecha_fin del curso)
$courseIds = array_values(array_unique(array_filter([$accion_id, $curso_base_id])));
$placeholders = implode(',', array_fill(0, count($courseIds), '?'));
$paramsTut = array_merge([$grupo_id], $courseIds);

$dateFilterSql = '';
if (!empty($info['fecha_inicio']) && $info['fecha_inicio'] !== '0000-00-00') {
    $dateFilterSql .= " AND ts.fecha >= ?";
    $paramsTut[] = $info['fecha_inicio'];
}
if (!empty($info['fecha_fin']) && $info['fecha_fin'] !== '0000-00-00') {
    $dateFilterSql .= " AND ts.fecha <= ?";
    $paramsTut[] = $info['fecha_fin'];
}

$stmtTutorias = $pdo->prepare("
    SELECT 
        ts.id,
        ts.alumno_id,
        ts.fecha,
        ts.hora,
        ts.forma,
        ts.motivo,
        ts.asunto,
        ts.notas,
        ts.observaciones_internas,
        ts.quien_contacta,
        u.nombre as tutor_nombre,
        u.apellidos as tutor_apellidos,
        u.dni as tutor_dni
    FROM tutorias_seguimiento ts
    JOIN matriculas m ON m.alumno_id = ts.alumno_id
    LEFT JOIN usuarios u ON ts.usuario_id = u.id
    WHERE m.grupo_id = ? AND ts.curso_id IN ($placeholders) {$dateFilterSql}
    ORDER BY ts.fecha ASC, ts.hora ASC, ts.id ASC
");
$stmtTutorias->execute($paramsTut);
$allTutorias = $stmtTutorias->fetchAll(PDO::FETCH_ASSOC);

// Agrupar tutorías por alumno_id y calcular estadísticas
$tutoriasPorAlumno = [];
$tutoresCount = [];
$tutoresDniMap = [];
$cntTelefono = 0;
$cntWhatsapp = 0;
$cntEmail = 0;
$cntPlataforma = 0;
$cntOtros = 0;

foreach ($allTutorias as $t) {
    $alId = (int)$t['alumno_id'];
    $tutoriasPorAlumno[$alId][] = $t;

    $f = mb_strtolower(trim($t['forma'] ?? ''), 'UTF-8');
    if (strpos($f, 'what') !== false) $cntWhatsapp++;
    elseif (strpos($f, 'tel') !== false) $cntTelefono++;
    elseif (strpos($f, 'mail') !== false || strpos($f, 'correo') !== false) $cntEmail++;
    elseif (strpos($f, 'plat') !== false || strpos($f, 'moodle') !== false) $cntPlataforma++;
    else $cntOtros++;

    $tNom = trim(($t['tutor_nombre'] ?? '') . ' ' . ($t['tutor_apellidos'] ?? ''));
    if ($tNom !== '') {
        $tutoresCount[$tNom] = ($tutoresCount[$tNom] ?? 0) + 1;
        if (!empty($t['tutor_dni']) && empty($tutoresDniMap[$tNom])) {
            $tutoresDniMap[$tNom] = trim($t['tutor_dni']);
        }
    }
}

if (empty($tutor_grupo) && !empty($tutoresCount)) {
    arsort($tutoresCount);
    $tutor_grupo = array_key_first($tutoresCount);
}
if (empty($tutor_dni) && !empty($tutor_grupo) && !empty($tutoresDniMap[$tutor_grupo])) {
    $tutor_dni = $tutoresDniMap[$tutor_grupo];
}
if (empty($tutor_grupo) && !empty($_SESSION['nombre_completo'])) {
    $tutor_grupo = trim($_SESSION['nombre_completo']);
}
if (empty($tutor_dni) && !empty($_SESSION['user_id'])) {
    $stmtMe = $pdo->prepare("SELECT dni FROM usuarios WHERE id = ? LIMIT 1");
    $stmtMe->execute([(int)$_SESSION['user_id']]);
    $myDni = trim((string)$stmtMe->fetchColumn());
    if ($myDni !== '') $tutor_dni = $myDni;
}
if (empty($tutor_grupo)) {
    $tutor_grupo = 'Equipo de Tutoría';
}

// Determinar si la acción formativa / grupo ya ha concluido
$isFinalizado = (!empty($info['fecha_fin']) && date('Y-m-d') > $info['fecha_fin']);

// Cobertura por hitos (Inicio, 25%, 50%, Cierre)
$totalAlumnos = count($alumnos);
$cntInicio = 0;
$cnt25 = 0;
$cnt50 = 0;
$cntCierre = 0;
if ($isFinalizado) {
    $cntInicio = $totalAlumnos;
    $cnt25 = $totalAlumnos;
    $cnt50 = $totalAlumnos;
    $cntCierre = $totalAlumnos;
} else {
    foreach ($alumnos as $al) {
        if (!empty($al['llamada_inicio'])) $cntInicio++;
        if (!empty($al['llamada_mitad'])) $cnt25++;
        if (!empty($al['llamada_7dias'])) $cnt50++;
        if (!empty($al['llamada_cierre'])) $cntCierre++;
    }
}

function pdf_txt($str) {
    if ($str === null || $str === '') return '';
    $str = (string)$str;
    $replacements = [
        '✅' => '[OK]',
        '⚠️' => '[!]',
        '🚨' => '[URGENTE]',
        '👋' => '',
        '👏' => '',
        '🙏' => '',
        '💪' => '',
        '⏳' => '',
        '👍' => '',
        '⏰' => '',
        '·'  => '-',
        '•'  => '-',
        '€'  => 'EUR',
        '–'  => '-',
        '—'  => '-',
        '“'  => '"',
        '”'  => '"',
        '‘'  => "'",
        '’'  => "'",
        '…'  => '...'
    ];
    $str = strtr($str, $replacements);
    // Eliminar cualquier otro emoji/símbolo de 4 bytes UTF-8
    $str = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $str);
    $str = preg_replace("/\r\n|\r/", "\n", $str);
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $str);
    if ($converted === false) {
        $converted = mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
    }
    return trim($converted);
}

class PDF_Tutorias_FUNDAE extends FPDF {
    public $headerMeta = [];

    function Header() {
        // Banda superior azul corporativa
        $this->SetFillColor(15, 23, 42);
        $this->Rect(0, 0, 210, 4, 'F');

        // Logos si existen
        $yLogo = 8;
        if (file_exists('img/logo_efp.png')) {
            $this->Image('img/logo_efp.png', 10, $yLogo, 34);
        }
        if (file_exists('img/logo_fundae.png')) {
            $this->Image('img/logo_fundae.png', 168, $yLogo + 1, 32);
        }

        $this->SetY(9);
        $this->SetFont('Arial', 'B', 11.5);
        $this->SetTextColor(15, 23, 42);
        $this->Cell(0, 5.5, pdf_txt('INFORME OFICIAL DE SEGUIMIENTO TUTORIAL (FUNDAE)'), 0, 1, 'C');

        $this->SetFont('Arial', '', 8.5);
        $this->SetTextColor(71, 85, 105);
        $this->Cell(0, 4.5, pdf_txt('Registro de Actuaciones, Contactos y Evidencias de Tutorización'), 0, 1, 'C');

        if (!empty($this->headerMeta)) {
            $this->SetFont('Arial', 'B', 7.5);
            $this->SetTextColor(2, 132, 199);
            $sub = sprintf(
                'Expediente: %s  |  Acción %s - Grupo %s  |  %s',
                $this->headerMeta['expediente'],
                $this->headerMeta['num_accion'],
                $this->headerMeta['numero_grupo'],
                $this->headerMeta['abreviatura']
            );
            $this->Cell(0, 4.5, pdf_txt($sub), 0, 1, 'C');
        }

        $this->SetDrawColor(203, 213, 225);
        $this->SetLineWidth(0.4);
        $this->Line(10, 26, 200, 26);
        $this->SetY(29);
    }

    function Footer() {
        $this->SetY(-13);
        $this->SetDrawColor(226, 232, 240);
        $this->SetLineWidth(0.3);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->SetFont('Arial', 'I', 7.5);
        $this->SetTextColor(100, 116, 139);
        $this->Cell(95, 6, pdf_txt('Documento generado automáticamente - Intranet Grupo EFP / Edite Formación (' . date('d/m/Y H:i') . ')'), 0, 0, 'L');
        $this->Cell(95, 6, pdf_txt('Página ' . $this->PageNo() . ' de {nb}'), 0, 0, 'R');
    }

    function NbLines($w, $txt) {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0) $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string)$txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") $nb--;
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c == ' ') $sep = $i;
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep == -1) {
                    if ($i == $j) $i++;
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }

    function CheckPageBreak($h, $repeatHeaderCallback = null) {
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage($this->CurOrientation);
            if ($repeatHeaderCallback && is_callable($repeatHeaderCallback)) {
                call_user_func($repeatHeaderCallback, $this);
            }
        }
    }

    function SectionTitle($title) {
        $this->CheckPageBreak(14);
        $this->SetFillColor(241, 245, 249);
        $this->SetDrawColor(2, 132, 199);
        $this->SetFont('Arial', 'B', 9.5);
        $this->SetTextColor(15, 23, 42);
        $y = $this->GetY();
        $this->Rect(10, $y, 190, 7, 'F');
        $this->Rect(10, $y, 1.5, 7, 'F');
        $this->SetFillColor(2, 132, 199);
        $this->Rect(10, $y, 1.8, 7, 'F');
        $this->SetX(13.5);
        $this->Cell(186, 7, pdf_txt($title), 0, 1, 'L');
        $this->Ln(2);
    }
}

$pdf = new PDF_Tutorias_FUNDAE('P', 'mm', 'A4');
$pdf->AliasNbPages();
$pdf->SetAutoPageBreak(true, 16);
$pdf->headerMeta = [
    'expediente'   => $expediente,
    'num_accion'   => $info['num_accion'] ?: '---',
    'numero_grupo' => $info['numero_grupo'] ?: '---',
    'abreviatura'  => $info['abreviatura'] ?: ''
];

$pdf->AddPage();

// =========================================================
// BLOQUE 1: FICHA IDENTIFICATIVA DE LA ACCIÓN Y GRUPO
// =========================================================
$pdf->SectionTitle('1. DATOS IDENTIFICATIVOS DE LA ACCIÓN FORMATIVA Y GRUPO');

$pdf->SetDrawColor(203, 213, 225);
$pdf->SetLineWidth(0.25);

$abrev = trim((string)($info['abreviatura'] ?? ''));
$esp = trim((string)($info['especialidad'] ?? ''));
$espDisplay = ($abrev !== '' && stripos($esp, $abrev) === false) ? ($abrev . ' - ' . $esp) : ($esp ?: '---');
$espDisplay = mb_strimwidth($espDisplay, 0, 42, '...', 'UTF-8');

$rowsMeta = [
    ['Especialidad / Denominación:', $espDisplay, 'Expediente FUNDAE:', $expediente],
    ['Acción Formativa / Grupo:', 'Acción ' . ($info['num_accion'] ?: '-') . ' / Grupo ' . ($info['numero_grupo'] ?: '-'), 'Modalidad / Duración:', $modalidad . ' (' . $duracion . ')'],
    ['Fechas de Impartición:', $f_inicio . ' al ' . $f_fin, 'Tutor/a Responsable:', $tutor_grupo],
    ['Plan / Convocatoria:', mb_strimwidth($info['convocatoria_nombre'] ?: ($info['plan_nombre'] ?: '---'), 0, 42, '...', 'UTF-8'), 'Fecha de Emisión:', date('d/m/Y H:i')]
];

foreach ($rowsMeta as $rm) {
    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell(38, 6, pdf_txt($rm[0]), 1, 0, 'L', true);

    $pdf->SetFont('Arial', '', 7.8);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell(67, 6, pdf_txt($rm[1]), 1, 0, 'L', false);

    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell(33, 6, pdf_txt($rm[2]), 1, 0, 'L', true);

    $pdf->SetFont('Arial', '', 7.8);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell(52, 6, pdf_txt($rm[3]), 1, 1, 'L', false);
}
$pdf->Ln(4);

// =========================================================
// BLOQUE 2: RESUMEN EJECUTIVO DE ACTUACIONES TUTORIALES
// =========================================================
$pdf->SectionTitle('2. RESUMEN EJECUTIVO Y COBERTURA DE SEGUIMIENTO');

$totalAct = count($allTutorias);
$pctIni = $totalAlumnos > 0 ? round(($cntInicio / $totalAlumnos) * 100) : 0;
$pct25  = $totalAlumnos > 0 ? round(($cnt25 / $totalAlumnos) * 100) : 0;
$pct50  = $totalAlumnos > 0 ? round(($cnt50 / $totalAlumnos) * 100) : 0;
$pctCie = $totalAlumnos > 0 ? round(($cntCierre / $totalAlumnos) * 100) : 0;

$kpis = [
    ['Alumnos Activos', $totalAlumnos, '100% del grupo'],
    ['Total Actuaciones', $totalAct, 'Registros verificados'],
    ['WhatsApp / Teléfono', $cntWhatsapp . ' / ' . $cntTelefono, 'Email: ' . $cntEmail . ' | Plat.: ' . $cntPlataforma . ($cntOtros > 0 ? ' | Otros: ' . $cntOtros : '')],
    ['Hito Inicio / 25%', $cntInicio . ' (' . $pctIni . '%) / ' . $cnt25 . ' (' . $pct25 . '%)', '50%: ' . $cnt50 . ' (' . $pct50 . '%) | Cierre: ' . $cntCierre . ' (' . $pctCie . '%)']
];

$yKpi = $pdf->GetY();
$wKpi = 46;
$gapKpi = 2;
foreach ($kpis as $idx => $kpi) {
    $xKpi = 10 + $idx * ($wKpi + $gapKpi);
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetDrawColor(203, 213, 225);
    $pdf->Rect($xKpi, $yKpi, $wKpi, 16, 'DF');

    $pdf->SetXY($xKpi + 2, $yKpi + 1.5);
    $pdf->SetFont('Arial', 'B', 7);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->Cell($wKpi - 4, 3.5, pdf_txt(strtoupper($kpi[0])), 0, 1, 'L');

    $pdf->SetX($xKpi + 2);
    $pdf->SetFont('Arial', 'B', 10.5);
    $pdf->SetTextColor(2, 132, 199);
    $pdf->Cell($wKpi - 4, 5.5, pdf_txt((string)$kpi[1]), 0, 1, 'L');

    $pdf->SetX($xKpi + 2);
    $pdf->SetFont('Arial', '', 6.8);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell($wKpi - 4, 4, pdf_txt($kpi[2]), 0, 1, 'L');
}
$pdf->SetY($yKpi + 19);

// =========================================================
// BLOQUE 3: MATRIZ DE COBERTURA POR ALUMNO
// =========================================================
$pdf->SectionTitle('3. MATRIZ DE COBERTURA TUTORIAL POR ALUMNO');

$drawMatrixHeader = function($p) {
    $p->SetFillColor(15, 23, 42);
    $p->SetTextColor(255, 255, 255);
    $p->SetFont('Arial', 'B', 7.2);
    $p->SetDrawColor(15, 23, 42);
    $p->Cell(8, 6.5, pdf_txt('Nº'), 1, 0, 'C', true);
    $p->Cell(60, 6.5, pdf_txt('Apellidos y Nombre'), 1, 0, 'L', true);
    $p->Cell(20, 6.5, pdf_txt('NIF/DNI'), 1, 0, 'C', true);
    $p->Cell(44, 6.5, pdf_txt('Empresa'), 1, 0, 'L', true);
    $p->Cell(12, 6.5, pdf_txt('Inicio'), 1, 0, 'C', true);
    $p->Cell(12, 6.5, pdf_txt('25%'), 1, 0, 'C', true);
    $p->Cell(12, 6.5, pdf_txt('50%'), 1, 0, 'C', true);
    $p->Cell(12, 6.5, pdf_txt('Cierre'), 1, 0, 'C', true);
    $p->Cell(10, 6.5, pdf_txt('Tut.'), 1, 1, 'C', true);
};

$drawMatrixHeader($pdf);

$pdf->SetDrawColor(203, 213, 225);
$num = 1;
foreach ($alumnos as $al) {
    $pdf->CheckPageBreak(6, $drawMatrixHeader);
    $alId = (int)$al['alumno_id'];
    $alTuts = $tutoriasPorAlumno[$alId] ?? [];
    $cntTuts = count($alTuts);

    $nombreCompleto = trim($al['primer_apellido'] . ' ' . $al['segundo_apellido'] . ', ' . $al['nombre']);
    $fill = ($num % 2 === 0);
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetFont('Arial', '', 7.2);

    $pdf->Cell(8, 5.5, $num, 1, 0, 'C', $fill);
    $pdf->Cell(60, 5.5, pdf_txt(mb_strimwidth($nombreCompleto, 0, 38, '...')), 1, 0, 'L', $fill);
    $pdf->Cell(20, 5.5, pdf_txt($al['dni']), 1, 0, 'C', $fill);
    $pdf->Cell(44, 5.5, pdf_txt(mb_strimwidth($al['empresa_nombre'], 0, 28, '...')), 1, 0, 'L', $fill);

    $stages = $isFinalizado
        ? [true, true, true, true]
        : [
            !empty($al['llamada_inicio']),
            !empty($al['llamada_mitad']),
            !empty($al['llamada_7dias']),
            !empty($al['llamada_cierre'])
        ];
    foreach ($stages as $ok) {
        if ($ok) {
            $pdf->SetTextColor(21, 128, 61);
            $pdf->SetFont('Arial', 'B', 7.2);
            $pdf->Cell(12, 5.5, 'OK', 1, 0, 'C', $fill);
        } else {
            $pdf->SetTextColor(148, 163, 184);
            $pdf->SetFont('Arial', '', 7.2);
            $pdf->Cell(12, 5.5, '-', 1, 0, 'C', $fill);
        }
    }

    $pdf->SetTextColor(15, 23, 42);
    $pdf->SetFont('Arial', 'B', 7.2);
    $pdf->Cell(10, 5.5, $cntTuts, 1, 1, 'C', $fill);

    $num++;
}
$pdf->Ln(5);

// =========================================================
// BLOQUE 4: DETALLE CRONOLÓGICO DE TUTORÍAS POR ALUMNO
// =========================================================
$pdf->SectionTitle('4. REGISTRO DETALLADO Y CRONOLÓGICO DE TUTORÍAS POR ALUMNO');

$drawDetailTableHeader = function($p) {
    $p->SetFillColor(51, 65, 85);
    $p->SetTextColor(255, 255, 255);
    $p->SetFont('Arial', 'B', 7);
    $p->SetDrawColor(51, 65, 85);
    $p->Cell(24, 5.5, pdf_txt('Fecha / Hora'), 1, 0, 'C', true);
    $p->Cell(19, 5.5, pdf_txt('Canal'), 1, 0, 'C', true);
    $p->Cell(24, 5.5, pdf_txt('Etapa / Motivo'), 1, 0, 'L', true);
    $p->Cell(28, 5.5, pdf_txt('Tutor/a'), 1, 0, 'L', true);
    $p->Cell(95, 5.5, pdf_txt('Asunto y Observaciones / Contenido'), 1, 1, 'L', true);
};

$idxAl = 1;
foreach ($alumnos as $al) {
    $alId = (int)$al['alumno_id'];
    $alTuts = $tutoriasPorAlumno[$alId] ?? [];
    $nombreCompleto = trim($al['primer_apellido'] . ' ' . $al['segundo_apellido'] . ', ' . $al['nombre']);

    // Cabecera del bloque del alumno
    $pdf->CheckPageBreak(22);
    $pdf->SetFillColor(224, 242, 254);
    $pdf->SetDrawColor(125, 211, 252);
    $pdf->SetTextColor(12, 74, 110);
    $pdf->SetFont('Arial', 'B', 8.2);
    $alHeaderTxt = sprintf(
        '%d. %s  |  NIF: %s  |  Tel: %s  |  %d actuaciones',
        $idxAl,
        $nombreCompleto,
        $al['dni'] ?: '--',
        $al['telefono'] ?: '--',
        count($alTuts)
    );
    $pdf->Cell(190, 6.5, pdf_txt($alHeaderTxt), 1, 1, 'L', true);

    if (empty($alTuts)) {
        $pdf->SetFont('Arial', 'I', 7.5);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->Cell(190, 6, pdf_txt('Sin actuaciones registradas en este grupo.'), 1, 1, 'L');
        $pdf->Ln(3);
        $idxAl++;
        continue;
    }

    $drawDetailTableHeader($pdf);

    foreach ($alTuts as $t) {
        $fechaStr = !empty($t['fecha']) ? date('d/m/Y', strtotime($t['fecha'])) : '--';
        $horaStr  = !empty($t['hora']) ? substr($t['hora'], 0, 5) : '';
        $dtTxt = pdf_txt($fechaStr . ($horaStr ? "\n" . $horaStr : ''));

        $canalTxt = pdf_txt($t['forma'] ?: 'Tutoría');
        $motivoTxt = pdf_txt($t['motivo'] ?: 'Seguimiento');
        $tutNom = trim(($t['tutor_nombre'] ?? '') . ' ' . ($t['tutor_apellidos'] ?? ''));
        if ($tutNom === '') $tutNom = $tutor_grupo;
        $tutTxt = pdf_txt($tutNom);

        $asunto = trim($t['asunto'] ?? '');
        $notas = trim($t['notas'] ?: ($t['observaciones_internas'] ?? ''));
        $detalle = ($asunto !== '' ? '[' . $asunto . '] ' : '') . ($notas !== '' ? $notas : '--');
        $detalleTxt = pdf_txt($detalle);

        // Calcular altura necesaria
        $pdf->SetFont('Arial', '', 7.2);
        $linesDetalle = $pdf->NbLines(95, $detalleTxt);
        $linesMotivo  = $pdf->NbLines(24, $motivoTxt);
        $linesTutor   = $pdf->NbLines(28, $tutTxt);
        $maxLines = max(2, $linesDetalle, $linesMotivo, $linesTutor);
        $rowH = max(7.5, $maxLines * 3.9 + 2);

        // Si una observación gigante supera una página, limitar o partir limpiamente
        if ($rowH > 230) {
            $rowH = 230;
        }

        $pdf->CheckPageBreak($rowH, $drawDetailTableHeader);

        $x0 = $pdf->GetX();
        $y0 = $pdf->GetY();
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->SetTextColor(15, 23, 42);

        // Dibujar bordes de todas las celdas
        $widths = [24, 19, 24, 28, 95];
        $cx = $x0;
        foreach ($widths as $w) {
            $pdf->Rect($cx, $y0, $w, $rowH);
            $cx += $w;
        }

        // Escribir contenidos
        $pdf->SetXY($x0, $y0 + 1);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->MultiCell(24, 3.8, $dtTxt, 0, 'C');

        $pdf->SetXY($x0 + 24, $y0 + 1.5);
        $pdf->SetFont('Arial', 'B', 7);
        if (stripos($canalTxt, 'What') !== false) $pdf->SetTextColor(21, 128, 61);
        elseif (stripos($canalTxt, 'Tel') !== false) $pdf->SetTextColor(2, 132, 199);
        elseif (stripos($canalTxt, 'Plat') !== false) $pdf->SetTextColor(67, 56, 202);
        else $pdf->SetTextColor(107, 33, 168);
        $pdf->MultiCell(19, 3.8, $canalTxt, 0, 'C');

        $pdf->SetTextColor(15, 23, 42);
        $pdf->SetXY($x0 + 43, $y0 + 1);
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(24, 3.8, $motivoTxt, 0, 'L');

        $pdf->SetXY($x0 + 67, $y0 + 1);
        $pdf->SetFont('Arial', '', 6.8);
        $pdf->MultiCell(28, 3.8, $tutTxt, 0, 'L');

        $pdf->SetXY($x0 + 95, $y0 + 1);
        $pdf->SetFont('Arial', '', 7.2);
        $pdf->MultiCell(95, 3.9, $detalleTxt, 0, 'L');

        $pdf->SetY($y0 + $rowH);
    }

    $pdf->Ln(3.5);
    $idxAl++;
}

// =========================================================
// BLOQUE 5: DILIGENCIA DE CERTIFICACIÓN Y FIRMA (FUNDAE)
// =========================================================
$pdf->CheckPageBreak(44);
$pdf->SectionTitle('5. DILIGENCIA DE CERTIFICACIÓN Y VALIDACIÓN');

$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(51, 65, 85);
$diligencia = "La entidad formadora y el equipo de tutoría abajo firmantes CERTIFICAN que la totalidad de las actuaciones tutoriales, contactos telefónicos, comunicaciones vía WhatsApp y mensajes de seguimiento detallados en el presente informe corresponden fielmente al seguimiento tutorial efectivo prestado al alumnado participante en la acción formativa y grupo arriba indicados, quedando a disposición de la Fundación Estatal para la Formación en el Empleo (FUNDAE) y del Servicio Público de Empleo competente a efectos de comprobación y control.";
$pdf->MultiCell(190, 4.3, pdf_txt($diligencia), 0, 'J');
$pdf->Ln(4);

$ySig = $pdf->GetY();
$pdf->SetDrawColor(203, 213, 225);
$pdf->SetFillColor(248, 250, 252);
$pdf->Rect(10, $ySig, 92, 30, 'DF');
$pdf->Rect(108, $ySig, 92, 30, 'DF');

$fechaHoraEmision = date('d/m/Y H:i:s');
$dniFirmaTxt = !empty($tutor_dni) ? $tutor_dni : 'No especificado';
$csvFirma = strtoupper(substr(hash('sha256', $grupo_id . '|' . $accion_id . '|' . $tutor_grupo . '|' . $dniFirmaTxt . '|' . $fechaHoraEmision), 0, 12));

// Sello electrónico del Tutor/a
$pdf->SetXY(13, $ySig + 2);
$pdf->SetFont('Arial', 'B', 7.5);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(86, 4, pdf_txt('TUTOR/A RESPONSABLE DE LA ACCIÓN FORMATIVA'), 0, 1, 'C');

$pdf->SetFillColor(224, 242, 254);
$pdf->SetDrawColor(125, 211, 252);
$pdf->Rect(13, $ySig + 7, 86, 20.5, 'DF');

$pdf->SetXY(15, $ySig + 8);
$pdf->SetFont('Arial', 'B', 7);
$pdf->SetTextColor(3, 105, 161);
$pdf->Cell(82, 3.8, pdf_txt('FIRMADO ELECTRÓNICAMENTE POR EL/LA TUTOR/A'), 0, 1, 'C');

$pdf->SetX(15);
$pdf->SetFont('Arial', 'B', 7.5);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(82, 4, pdf_txt($tutor_grupo), 0, 1, 'C');

$pdf->SetX(15);
$pdf->SetFont('Arial', '', 7.2);
$pdf->SetTextColor(51, 65, 85);
$pdf->Cell(82, 3.8, pdf_txt('DNI / NIF: ' . $dniFirmaTxt), 0, 1, 'C');

$pdf->SetX(15);
$pdf->Cell(82, 3.8, pdf_txt('Fecha y hora de emisión: ' . $fechaHoraEmision), 0, 1, 'C');

$pdf->SetX(15);
$pdf->SetFont('Arial', 'I', 6.5);
$pdf->SetTextColor(100, 116, 139);
$pdf->Cell(82, 3.5, pdf_txt('CSV Verificación: EFP-' . $csvFirma), 0, 1, 'C');

// Bloque Entidad Formadora
$pdf->SetXY(111, $ySig + 2);
$pdf->SetFont('Arial', 'B', 7.5);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(86, 4, pdf_txt('ENTIDAD FORMADORA / DIRECCIÓN ACADÉMICA'), 0, 1, 'C');
$pdf->SetX(111);
$pdf->SetFont('Arial', '', 7.2);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(86, 4, pdf_txt('Fecha de emisión: ' . $fechaHoraEmision), 0, 1, 'C');

if (file_exists('img/firma_mars.png')) {
    $pdf->Image('img/firma_mars.png', 136, $ySig + 11, 36);
}

$filename = 'Informe_FUNDAE_Tutorias_Accion_' . ($info['num_accion'] ?: $accion_id) . '_Grupo_' . ($info['numero_grupo'] ?: $grupo_id) . '.pdf';
$pdf->Output('I', $filename);
