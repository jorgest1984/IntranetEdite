<?php
// pdf_contenidos_herramientas_informes.php - Informe automático en PDF "Contenidos, herramientas e informes"
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/MixtaHelper.php';
require_once 'includes/fpdf/fpdf.php';

MixtaHelper::ensureSchema($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS, ROLE_FORMADOR])) {
    die("Acceso denegado.");
}

$grupo_id = isset($_GET['grupo_id']) ? intval($_GET['grupo_id']) : 0;
$accion_id = isset($_GET['accion_id']) ? intval($_GET['accion_id']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);

if (!$grupo_id && !$accion_id) {
    die("Se requiere el ID del grupo o de la acción formativa.");
}

// 1. Obtener datos del grupo y acción formativa
$grupo = null;

if ($grupo_id) {
    $stmtG = $pdo->prepare("
        SELECT
            g.*,
            af.id as af_id, af.num_accion,
            COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as curso_titulo,
            COALESCE(NULLIF(TRIM(af.abreviatura), ''), c.nombre_corto) as curso_codigo,
            af.duracion, af.objetivos, af.contenidos,
            af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
            conv.codigo_expediente as conv_expediente
        FROM grupos g
        JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON af.curso_id = c.id
        LEFT JOIN planes p ON af.plan_id = p.id
        LEFT JOIN convocatorias conv ON p.convocatoria_id = conv.id
        WHERE g.id = ?
    ");
    $stmtG->execute([$grupo_id]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
    if ($grupo) {
        $accion_id = (int)$grupo['af_id'];
    }
}

if (!$grupo && $accion_id) {
    $stmtA = $pdo->prepare("
        SELECT
            af.id as af_id, af.num_accion,
            COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as curso_titulo,
            COALESCE(NULLIF(TRIM(af.abreviatura), ''), c.nombre_corto) as curso_codigo,
            af.duracion, af.objetivos, af.contenidos,
            af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
            conv.codigo_expediente as conv_expediente
        FROM acciones_formativas af
        LEFT JOIN cursos c ON af.curso_id = c.id
        LEFT JOIN planes p ON af.plan_id = p.id
        LEFT JOIN convocatorias conv ON p.convocatoria_id = conv.id
        WHERE af.id = ?
    ");
    $stmtA->execute([$accion_id]);
    $accionData = $stmtA->fetch(PDO::FETCH_ASSOC);
    if ($accionData) {
        $stmtFirstG = $pdo->prepare("SELECT * FROM grupos WHERE accion_id = ? ORDER BY numero_grupo ASC, id ASC LIMIT 1");
        $stmtFirstG->execute([$accion_id]);
        $firstG = $stmtFirstG->fetch(PDO::FETCH_ASSOC);
        if ($firstG) {
            $grupo = array_merge($firstG, $accionData);
            $grupo_id = (int)$firstG['id'];
        } else {
            $grupo = array_merge([
                'id' => 0,
                'numero_grupo' => '1',
                'fecha_inicio' => null,
                'fecha_fin' => null,
                'expediente' => $accionData['conv_expediente'] ?? '---'
            ], $accionData);
        }
    }
}

if (!$grupo) {
    die("No se encontró información para el grupo o acción formativa especificada.");
}

// 2. Preparar campos de cabecera
$codigoCurso = mb_strtoupper(trim((string)($grupo['curso_codigo'] ?? '')), 'UTF-8');
$tituloCurso = mb_strtoupper(trim((string)($grupo['curso_titulo'] ?? '')), 'UTF-8');
if ($codigoCurso !== '' && stripos($tituloCurso, $codigoCurso) === 0) {
    $cursoCompleto = $tituloCurso;
} else {
    $cursoCompleto = ($codigoCurso !== '' ? $codigoCurso . ' - ' : '') . $tituloCurso;
}

$expediente = mb_strtoupper(trim(!empty($grupo['expediente']) ? (string)$grupo['expediente'] : (string)($grupo['conv_expediente'] ?? '---')), 'UTF-8');
$numAccion = trim((string)($grupo['num_accion'] ?? '---'));
$numeroGrupo = trim((string)($grupo['numero_grupo'] ?? '1'));

$duracion = (!empty($grupo['horas_af']) && (float)$grupo['horas_af'] > 0)
    ? (float)$grupo['horas_af']
    : (float)($grupo['duracion'] ?? 0);
$duracionNum = ($duracion == (int)$duracion) ? (string)(int)$duracion : rtrim(rtrim(number_format($duracion, 2, ',', '.'), '0'), ',');
$duracionDisplay = $duracionNum . ' h';

$fechaIniTs = !empty($grupo['fecha_inicio']) ? strtotime($grupo['fecha_inicio']) : null;
$fechaFinTs = !empty($grupo['fecha_fin']) ? strtotime($grupo['fecha_fin']) : null;
$fechaIniFmt = $fechaIniTs ? date('d/m/Y', $fechaIniTs) : '---';
$fechaFinFmt = $fechaFinTs ? date('d/m/Y', $fechaFinTs) : '---';
$fechasImparticion = "{$fechaIniFmt} - {$fechaFinFmt}";

// Centro de formación y ubicación
$centroNombre = "MARSDIGITAL S. L.";
$centroDir = "C/BENJAMIN FRANKLIN, 1";
$centroLoc = "ARMILLA";
$centroProv = "GRANADA";

// Objetivo general limpio
$objetivoRaw = html_entity_decode(strip_tags((string)($grupo['objetivos'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$objetivoGeneral = trim(preg_replace('/\s+/', ' ', $objetivoRaw));
if ($objetivoGeneral === '') {
    $objetivoGeneral = "Adquirir los conocimientos, competencias y habilidades prácticas definidas en el programa formativo de la especialidad.";
}

// 3. Obtener Unidades Didácticas / Contenidos
$stmtU = $pdo->prepare("SELECT numero_unidad, titulo, horas FROM unidades_didacticas WHERE accion_id = ? ORDER BY numero_unidad ASC, id ASC");
$stmtU->execute([$accion_id]);
$unidades = $stmtU->fetchAll(PDO::FETCH_ASSOC);

$contenidosItems = [];
if (!empty($unidades)) {
    foreach ($unidades as $idx => $u) {
        $numU = !empty($u['numero_unidad']) ? (int)$u['numero_unidad'] : ($idx + 1);
        $titU = mb_strtoupper(trim((string)$u['titulo']), 'UTF-8');
        if ($titU === '') continue;
        if (preg_match('/^\d+\.\s*UNIDAD/i', $titU)) {
            $contenidosItems[] = $titU;
        } elseif (preg_match('/^UNIDAD\s*\d+/i', $titU)) {
            $contenidosItems[] = "{$numU}. {$titU}";
        } else {
            $contenidosItems[] = "{$numU}. UNIDAD {$numU}: {$titU}";
        }
    }
} elseif (!empty($grupo['contenidos'])) {
    $rawCont = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", (string)$grupo['contenidos'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = preg_split('/\r?\n/', $rawCont);
    $nIdx = 1;
    foreach ($lines as $ln) {
        $ln = trim(preg_replace('/\s+/', ' ', $ln));
        if ($ln === '') continue;
        $contenidosItems[] = mb_strtoupper(preg_match('/^\d+\./', $ln) ? $ln : "{$nIdx}. {$ln}", 'UTF-8');
        $nIdx++;
    }
}

if (empty($contenidosItems)) {
    $contenidosItems[] = "CONTENIDOS DE LA ESPECIALIDAD FORMATIVA (VER UNIDADES DIDÁCTICAS EN LA FICHA DEL CURSO).";
}

// 4. Clase FPDF (A4 Apaisado / Landscape)
class PDF_ContenidosHerramientas extends FPDF {
    public $cursoCompleto = '';
    public $duracionNum = '';

    public function iso($str) {
        if ($str === null || $str === '') return '';
        $str = str_replace(["\u{2013}", "\u{2014}", "\u{2022}", "\u{00A0}"], ['-', '-', '-', ' '], (string)$str);
        $conv = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $str);
        if ($conv === false) {
            $conv = mb_convert_encoding($str, 'ISO-8859-1', 'UTF-8');
        }
        return $conv;
    }

    /**
     * Dibuja la cabecera gris de la tabla principal (se repite en página 1 y página 2).
     * Ancho total: 267 mm (72 + 105 + 90).
     */
    public function drawTableHeader($showHours = true) {
        $x = 15;
        $y = $this->GetY();
        $this->SetFillColor(217, 217, 217);
        $this->SetDrawColor(0, 0, 0);
        $this->SetLineWidth(0.3);
        $this->SetTextColor(0, 0, 0);

        // Fila 1: Nombre de especialidad (212mm) + Horas (55mm)
        $this->SetXY($x, $y);
        $this->SetFont('Arial', 'B', 9.5);
        $this->Cell(212, 10, $this->iso($this->cursoCompleto), 1, 0, 'C', true);
        $hoursLabel = $showHours ? ('Horas : ' . $this->duracionNum . ' h.') : 'Horas';
        $this->Cell(55, 10, $this->iso($hoursLabel), 1, 1, 'C', true);

        // Fila 2: Contenidos (72mm) | Herramientas (105mm) | Informes (90mm)
        $this->SetX($x);
        $this->SetFont('Arial', 'B', 9.5);
        $this->Cell(72, 10, $this->iso('Contenidos'), 1, 0, 'C', true);
        $this->Cell(105, 10, $this->iso('Herramientas'), 1, 0, 'C', true);
        $this->Cell(90, 10, $this->iso('Informes'), 1, 1, 'C', true);
    }

    /**
     * Dibuja una línea con viñeta (- u o) con sangría francesa dentro de una columna.
     */
    public function drawBullet($colX, $colW, $bullet, $text, $indentLeft = 4, $bulletW = 6, $boldPrefix = '', $lineH = 4.6) {
        $y = $this->GetY();
        $this->SetFont('Arial', $bullet === '-' && $boldPrefix !== '' ? 'B' : '', 8.8);
        $this->SetXY($colX + $indentLeft, $y);
        $this->Cell($bulletW, $lineH, $this->iso($bullet), 0, 0, 'L');

        $textX = $colX + $indentLeft + $bulletW;
        $textW = $colW - $indentLeft - $bulletW - 3;
        $this->SetXY($textX, $y);

        if ($boldPrefix !== '' && $text === '') {
            $this->SetFont('Arial', 'B', 8.8);
            $this->MultiCell($textW, $lineH, $this->iso($boldPrefix), 0, 'L');
        } elseif ($boldPrefix !== '') {
            // Prefijo en negrita seguido de texto normal (usando Write con margen izquierdo temporal)
            $savedLM = $this->lMargin;
            $savedRM = $this->rMargin;
            $this->SetLeftMargin($textX);
            $this->SetRightMargin(297 - ($textX + $textW));
            $this->SetXY($textX, $y);
            $this->SetFont('Arial', 'B', 8.8);
            $this->Write($lineH, $this->iso($boldPrefix));
            $this->SetFont('Arial', '', 8.8);
            $this->Write($lineH, $this->iso($text));
            $this->Ln($lineH);
            $this->SetLeftMargin($savedLM);
            $this->SetRightMargin($savedRM);
        } else {
            $this->SetFont('Arial', '', 8.8);
            $this->MultiCell($textW, $lineH, $this->iso($text), 0, 'L');
        }
    }
}

$pdf = new PDF_ContenidosHerramientas('L', 'mm', 'A4');
$pdf->cursoCompleto = $cursoCompleto;
$pdf->duracionNum = $duracionNum;
$pdf->SetMargins(15, 12, 15);
$pdf->SetAutoPageBreak(false);

// =========================================================================
// PÁGINA 1
// =========================================================================
$pdf->AddPage();

// Título centrado + línea separadora
$pdf->SetFont('Arial', 'B', 15);
$pdf->SetTextColor(0, 0, 0);
$pdf->Cell(0, 8, $pdf->iso('Contenidos, herramientas e informes'), 0, 1, 'C');
$pdf->SetDrawColor(0, 0, 0);
$pdf->SetLineWidth(0.5);
$pdf->Line(15, $pdf->GetY() + 1, 282, $pdf->GetY() + 1);
$pdf->Ln(5);

// Fila 1: Especialidad formativa
$pdf->SetFont('Arial', 'B', 10);
$pdf->Write(5.5, $pdf->iso('ESPECIALIDAD FORMATIVA: '));
$pdf->SetFont('Arial', '', 10);
$pdf->Write(5.5, $pdf->iso($cursoCompleto));
$pdf->Ln(7.5);

// Fila 2: Expediente | Acción | Grupo
$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(26, 5.5, $pdf->iso('EXPEDIENTE:'), 0, 0, 'L');
$pdf->SetFont('Arial', '', 10);
$pdf->Cell(62, 5.5, $pdf->iso($expediente), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(18, 5.5, $pdf->iso('ACCIÓN:'), 0, 0, 'L');
$pdf->SetFont('Arial', '', 10);
$pdf->Cell(38, 5.5, $pdf->iso($numAccion), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(16, 5.5, $pdf->iso('GRUPO:'), 0, 0, 'L');
$pdf->SetFont('Arial', '', 10);
$pdf->Cell(40, 5.5, $pdf->iso($numeroGrupo), 0, 1, 'L');

$pdf->Ln(4.5);

// Bloque 2 columnas (Izquierda: Duración y Centro/Localidad | Derecha: Fechas, Dirección, Provincia)
$yBlock = $pdf->GetY();
$rightX = 185;

// Columna izquierda
$pdf->SetXY(15, $yBlock + 2);
$pdf->SetFont('Arial', 'B', 9);
$pdf->Write(5, $pdf->iso('DURACIÓN DE LA ESPECIALIDAD FORMATIVA: '));
$pdf->SetFont('Arial', '', 9);
$pdf->Write(5, $pdf->iso($duracionDisplay));

$pdf->SetXY(15, $yBlock + 13);
$pdf->SetFont('Arial', 'B', 9);
$pdf->Write(5, $pdf->iso('CENTRO DE FORMACIÓN: '));
$pdf->SetFont('Arial', '', 9);
$pdf->Write(5, $pdf->iso($centroNombre . '   '));
$pdf->SetFont('Arial', 'B', 9);
$pdf->Write(5, $pdf->iso('LOCALIDAD: '));
$pdf->SetFont('Arial', '', 9);
$pdf->Write(5, $pdf->iso($centroLoc));

// Columna derecha
$pdf->SetXY($rightX, $yBlock);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso('FECHAS DE IMPARTICIÓN: '));
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso($fechasImparticion));

$pdf->SetXY($rightX, $yBlock + 6);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso('DIRECCIÓN: '));
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso($centroDir));

$pdf->SetXY($rightX, $yBlock + 12);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso('PROVINCIA: '));
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->Write(5, $pdf->iso($centroProv));

$pdf->SetXY(15, $yBlock + 22);

// Objetivo general
$savedLM = $pdf->lMargin;
$savedRM = $pdf->rMargin;
$pdf->SetLeftMargin(15);
$pdf->SetRightMargin(15);
$pdf->SetFont('Arial', 'B', 9);
$pdf->Write(5, $pdf->iso('Objetivo general: '));
$pdf->SetFont('Arial', '', 9);
$pdf->Write(5, $pdf->iso($objetivoGeneral));
$pdf->Ln(7.5);
$pdf->SetLeftMargin($savedLM);
$pdf->SetRightMargin($savedRM);

// Tabla principal Página 1
$pdf->drawTableHeader(true);

$col1X = 15;   $col1W = 72;
$col2X = 87;   $col2W = 105;
$col3X = 192;  $col3W = 90;

$bodyY1 = $pdf->GetY();
$bodyBottom1 = 196;
$bodyH1 = max(72, $bodyBottom1 - $bodyY1);

// Dibujar marco de las 3 columnas de Página 1
$pdf->SetDrawColor(0, 0, 0);
$pdf->SetLineWidth(0.3);
$pdf->Rect($col1X, $bodyY1, $col1W, $bodyH1);
$pdf->Rect($col2X, $bodyY1, $col2W, $bodyH1);
$pdf->Rect($col3X, $bodyY1, $col3W, $bodyH1);

// --- Columna 1 (Contenidos / Unidades) ---
$overflowContenidos = [];
$pdf->SetXY($col1X + 4, $bodyY1 + 5);
$pdf->SetFont('Arial', 'B', 8.5);
foreach ($contenidosItems as $itemTxt) {
    if ($pdf->GetY() > $bodyBottom1 - 14) {
        $overflowContenidos[] = $itemTxt;
        continue;
    }
    $pdf->SetX($col1X + 4);
    $pdf->MultiCell($col1W - 8, 4.6, $pdf->iso($itemTxt), 0, 'L');
    $pdf->Ln(3.5);
}

// --- Columna 2 (Herramientas - Página 1) ---
$pdf->SetXY($col2X + 3, $bodyY1 + 4);
$pdf->SetFont('Arial', 'B', 8.8);
$pdf->Cell($col2W - 6, 5, $pdf->iso('1. HERRAMIENTAS DE LA PLATAFORMA:'), 0, 1, 'L');
$pdf->Ln(1.5);

$pdf->drawBullet($col2X, $col2W, '-', 'Estudio secuencial del temario de los contenidos del curso (SCORM) a través de la plataforma.', 3, 6, '', 4.4);
$pdf->Ln(0.8);
$pdf->drawBullet($col2X, $col2W, '-', 'Evaluaciones de los contenidos del curso:', 3, 6, '', 4.4);
$pdf->drawBullet($col2X, $col2W, 'o', 'Evaluación de nivel', 9, 5, '', 4.3);
$pdf->drawBullet($col2X, $col2W, 'o', 'Evaluación intermedia', 9, 5, '', 4.3);
$pdf->drawBullet($col2X, $col2W, 'o', 'Evaluación final', 9, 5, '', 4.3);
$pdf->Ln(0.8);
$pdf->drawBullet($col2X, $col2W, '-', 'Posibles ejercicios de autoevaluación insertos en cada una de las unidades interactivas (SCORM).', 3, 6, '', 4.4);
$pdf->Ln(0.8);
$pdf->drawBullet($col2X, $col2W, '-', 'Recursos didácticos complementarios de consulta: enlaces de interés, vídeos relacionados, bibliografía, wiki y glosario.', 3, 6, '', 4.4);
$pdf->Ln(0.8);
$pdf->drawBullet($col2X, $col2W, '-', 'Posibilidad de realizar actividades prácticas de aprendizaje de carácter voluntario.', 3, 6, '', 4.4);

// --- Columna 3 (Informes - Página 1) ---
$pdf->SetXY($col3X + 3, $bodyY1 + 4);
$pdf->drawBullet($col3X, $col3W, '-', '', 3, 6, 'Documentación para el alumno en el aula virtual:', 4.8);
$pdf->Ln(2);
$docAlumnoItems = [
    'Hoja de Bienvenida al curso',
    'Guía Didáctica del alumno',
    'Guía de usuario del aula virtual',
    'Recibí material',
    'Nota informativa de la convocatoria',
    'Diploma del curso',
    'Informe para desempleados',
];
foreach ($docAlumnoItems as $docIt) {
    $pdf->drawBullet($col3X, $col3W, 'o', $docIt, 13, 5, '', 5.2);
}

// =========================================================================
// PÁGINA 2
// =========================================================================
$pdf->AddPage();
$pdf->SetY(14);
$pdf->drawTableHeader(false);

$bodyY2 = $pdf->GetY();
$bodyBottom2 = 196;
$bodyH2 = $bodyBottom2 - $bodyY2;

// Marco de las 3 columnas de Página 2
$pdf->SetDrawColor(0, 0, 0);
$pdf->SetLineWidth(0.3);
$pdf->Rect($col1X, $bodyY2, $col1W, $bodyH2);
$pdf->Rect($col2X, $bodyY2, $col2W, $bodyH2);
$pdf->Rect($col3X, $bodyY2, $col3W, $bodyH2);

// --- Columna 1 (Continuación de Contenidos si hubo muchas unidades) ---
if (!empty($overflowContenidos)) {
    $pdf->SetXY($col1X + 4, $bodyY2 + 6);
    $pdf->SetFont('Arial', 'B', 8.5);
    foreach ($overflowContenidos as $itemTxt) {
        if ($pdf->GetY() > $bodyBottom2 - 12) break;
        $pdf->SetX($col1X + 4);
        $pdf->MultiCell($col1W - 8, 4.6, $pdf->iso($itemTxt), 0, 'L');
        $pdf->Ln(3.5);
    }
}

// --- Columna 2 (Herramientas - Página 2) ---
$pdf->SetXY($col2X + 3, $bodyY2 + 8);
$pdf->drawBullet($col2X, $col2W, '-', 'Se establecerán tres notificaciones en el tablón de anuncios para mantener al alumnado informado del proceso formativo:', 4, 6, '', 4.8);
$pdf->drawBullet($col2X, $col2W, 'o', 'Mensaje de bienvenida', 9, 5, '', 4.6);
$pdf->drawBullet($col2X, $col2W, 'o', 'Mensaje de mitad del curso', 9, 5, '', 4.6);
$pdf->drawBullet($col2X, $col2W, 'o', 'Mensaje de finalización del curso', 9, 5, '', 4.6);
$pdf->Ln(1.5);
$pdf->drawBullet($col2X, $col2W, '-', 'se habilitarán espacios de debate con contenidos complementarios y preguntas orientadoras para profundizar en la materia y fomentar la participación.', 4, 6, 'Foros temáticos: ', 4.8);

$pdf->Ln(4);
$pdf->SetX($col2X + 4);
$pdf->SetFont('Arial', 'B', 9);
$pdf->MultiCell($col2W - 8, 5, $pdf->iso('2.- HERRAMIENTAS DE NOTIFICACIÓN EN EL AULA VIRTUAL:'), 0, 'L');
$pdf->Ln(2);
foreach (['Foros de Debate', 'Tablón de anuncios', 'Chats online', 'FAQs (Preguntas frecuentes)'] as $hNotif) {
    $pdf->drawBullet($col2X, $col2W, 'o', $hNotif, 11, 5, '', 5.4);
}

$pdf->Ln(5);
$pdf->SetX($col2X + 4);
$pdf->SetFont('Arial', 'B', 9);
$pdf->MultiCell($col2W - 8, 5, $pdf->iso('3.- HERRAMIENTAS DE COMUNICACIÓN DIRECTA CON EL TUTOR:'), 0, 'L');
$pdf->Ln(2);
foreach (['Teléfono móvil', 'Email', 'Mensajería interna en plataforma (Comunicación con el tutor)'] as $hCom) {
    $pdf->drawBullet($col2X, $col2W, 'o', $hCom, 11, 5, '', 5.4);
}

// --- Columna 3 (Informes - Página 2) ---
$pdf->SetXY($col3X + 3, $bodyY2 + 12);
$pdf->drawBullet($col3X, $col3W, '-', '', 4, 6, 'Informes del aula virtual:', 5);
$pdf->Ln(2.5);
$informesAula = [
    'Informe de registros del curso/individual',
    'Informe de registros activos',
    'Informe de actividad del curso',
    'Informe de seguimiento del grupo',
    'Informe de finalización del curso',
    'Informe de finalización de actividad',
];
foreach ($informesAula as $infIt) {
    $pdf->drawBullet($col3X, $col3W, 'o', $infIt, 14, 5, '', 5.8);
}

if (ob_get_length()) {
    ob_clean();
}

$safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', $codigoCurso ?: ('G' . $numeroGrupo));
$pdf->Output('I', "Contenidos_herramientas_e_informes_{$safeCode}_G{$numeroGrupo}.pdf");
