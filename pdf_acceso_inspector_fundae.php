<?php
// pdf_acceso_inspector_fundae.php
// Documento oficial de credenciales de acceso para Inspección / Seguimiento FUNDAE - SEPE
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/inspector_helper.php';
require_once 'includes/fpdf/fpdf.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS, ROLE_LECTURA])) {
    http_response_code(403);
    die("Acceso denegado.");
}

$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
if ($grupo_id <= 0) {
    die("Se requiere el parámetro grupo_id.");
}

// Garantizar que el grupo tiene credenciales generadas y sincronizadas en Moodle
$inspInfo = ensure_group_inspector($pdo, $grupo_id, true);

// Cargar datos completos del grupo, acción formativa, convocatoria y tutor
$stmt = $pdo->prepare("
    SELECT g.*,
           af.num_accion, af.titulo as af_titulo, af.abreviatura as af_codigo, af.duracion as af_duracion, af.modalidad as af_modalidad,
           c.nombre_largo as curso_nombre_largo, c.nombre_corto as curso_nombre_corto,
           p.nombre as plan_nombre, p.codigo as plan_codigo,
           co.nombre as convocatoria_nombre, co.codigo_expediente as conv_expediente,
           u.nombre as tutor_nombre, u.apellidos as tutor_apellidos, u.email as tutor_email
    FROM grupos g
    JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN cursos c ON COALESCE(NULLIF(g.curso_id, 0), af.curso_id) = c.id
    LEFT JOIN planes p ON COALESCE(NULLIF(g.plan_id, 0), af.plan_id) = p.id
    LEFT JOIN convocatorias co ON p.convocatoria_id = co.id
    LEFT JOIN usuarios u ON COALESCE(NULLIF(g.tutor_id, 0), g.tutor_id_2) = u.id
    WHERE g.id = ?
    LIMIT 1
");
$stmt->execute([$grupo_id]);
$g = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$g) {
    die("Grupo no encontrado.");
}

function fpdf_iso($str) {
    if ($str === null || $str === '') return '';
    // Reemplazar caracteres Unicode que no existen en ISO-8859-1 para evitar símbolos '?'
    $clean = strtr((string)$str, [
        "\xE2\x80\x94" => '-',   // em-dash —
        "\xE2\x80\x93" => '-',   // en-dash –
        "\xE2\x80\x98" => "'",   // ‘
        "\xE2\x80\x99" => "'",   // ’
        "\xE2\x80\x9C" => '"',   // “
        "\xE2\x80\x9D" => '"',   // ”
        "\xE2\x80\xA2" => '-',   // •
        "\xE2\x80\xA6" => '...', // …
        "\xC2\xA0"     => ' ',   // NBSP
    ]);
    return mb_convert_encoding($clean, 'ISO-8859-1', 'UTF-8');
}

function fmt_date_es($d) {
    if (empty($d) || $d === '0000-00-00') return '---';
    $ts = strtotime($d);
    return $ts ? date('d/m/Y', $ts) : '---';
}

$aulaUrl = defined('MOODLE_AULA_VIRTUAL_URL') ? MOODLE_AULA_VIRTUAL_URL : 'https://aulavirtual.grupoefp.es/';
$expediente = trim((string)($g['expediente'] ?: ($g['conv_expediente'] ?: ($g['plan_codigo'] ?: '---'))));
$numAccion = trim((string)($g['num_accion'] ?? '---'));
$numGrupo = trim((string)($g['numero_grupo'] ?? '1'));
$cursoNombre = trim((string)($g['af_titulo'] ?: ($g['curso_nombre_largo'] ?: '---')));
$modalidad = trim((string)($g['modalidad'] ?: ($g['af_modalidad'] ?: 'Teleformación')));
$horas = (int)($g['af_duracion'] ?: ($g['horas_af'] ?: ($g['horas'] ?: 0)));
$horasStr = $horas > 0 ? ($horas . ' horas') : '---';
$fechaInicio = fmt_date_es($g['fecha_inicio'] ?? '');
$fechaFin = fmt_date_es($g['fecha_fin'] ?? '');
$tutorNombre = trim(($g['tutor_nombre'] ?? '') . ' ' . ($g['tutor_apellidos'] ?? '')) ?: 'Asignado en plataforma';
$tutorEmail = trim((string)($g['tutor_email'] ?? 'tutorias@grupoefp.es'));
$horario = (!empty($g['horario_desde']) && !empty($g['horario_hasta']))
    ? ($g['horario_desde'] . ' a ' . $g['horario_hasta'] . ' h')
    : (!empty($g['horario_info']) ? $g['horario_info'] : 'Lunes a Viernes (horario laboral)');

$usuarioInspector = $inspInfo['usuario_gestor'] ?: trim((string)($g['usuario_gestor'] ?? ''));
$claveInspector = $inspInfo['contrasena_gestor'] ?: trim((string)($g['contrasena_gestor'] ?? ''));

// Nombre de entidad impartidora
$entidadNombre = 'Marsdigital S.L';
$planNombre = trim((string)($g['plan_nombre'] ?? ''));

class FundaeInspectorAccessPDF extends FPDF {
    function Header() {
        if (file_exists('img/logo_efp.png')) {
            $this->Image('img/logo_efp.png', 15, 10, 42);
        }
        if (file_exists('img/logo_fundae.png')) {
            $this->Image('img/logo_fundae.png', 112, 11, 34);
        }
        if (file_exists('img/logo_ministerio.png')) {
            $this->Image('img/logo_ministerio.png', 152, 10, 43);
        }

        $this->SetDrawColor(0, 108, 228);
        $this->SetLineWidth(0.6);
        $this->Line(15, 29, 195, 29);

        $this->SetY(34);
        $this->SetFont('Arial', 'B', 13);
        $this->SetTextColor(15, 23, 42);
        $this->Cell(0, 7, fpdf_iso('CREDENCIALES DE ACCESO A LA PLATAFORMA DE TELEFORMACIÓN'), 0, 1, 'C');
        $this->SetFont('Arial', 'B', 9.5);
        $this->SetTextColor(0, 108, 228);
        $this->Cell(0, 5.5, fpdf_iso('DOCUMENTO DE INSPECCIÓN Y SEGUIMIENTO - FUNDAE / SEPE'), 0, 1, 'C');
        $this->Ln(5);
    }

    function Footer() {
        $this->SetY(-18);
        $this->SetDrawColor(203, 213, 225);
        $this->SetLineWidth(0.3);
        $this->Line(15, $this->GetY(), 195, $this->GetY());
        $this->Ln(2);
        $this->SetFont('Arial', '', 7.5);
        $this->SetTextColor(100, 116, 139);
        $this->Cell(120, 5, fpdf_iso('Grupo EFP · Gestión de Formación · Documento generado automáticamente'), 0, 0, 'L');
        $this->Cell(60, 5, fpdf_iso('Emisión: ' . date('d/m/Y H:i') . '  |  Pág. ' . $this->PageNo() . '/{nb}'), 0, 0, 'R');
    }

    function SectionHeader($title) {
        $this->SetFillColor(239, 246, 255);
        $this->SetDrawColor(191, 219, 254);
        $this->SetTextColor(30, 64, 175);
        $this->SetFont('Arial', 'B', 9.5);
        $this->Cell(180, 7.5, '  ' . fpdf_iso($title), 1, 1, 'L', true);
        $this->Ln(2);
    }

    function InfoRow($label, $value, $labelW = 48) {
        $this->SetFont('Arial', 'B', 9);
        $this->SetTextColor(71, 85, 105);
        $this->Cell($labelW, 6.5, fpdf_iso($label), 0, 0, 'L');
        $this->SetFont('Arial', '', 9.5);
        $this->SetTextColor(15, 23, 42);
        $this->MultiCell(180 - $labelW, 6.5, fpdf_iso($value), 0, 'L');
    }
}

$pdf = new FundaeInspectorAccessPDF('P', 'mm', 'A4');
$pdf->SetMargins(15, 15, 15);
$pdf->SetAutoPageBreak(true, 22);
$pdf->AliasNbPages();
$pdf->AddPage();

// 1. DATOS DE LA ACCIÓN FORMATIVA Y DEL GRUPO
$pdf->SectionHeader('1. DATOS DE LA ACCIÓN FORMATIVA Y DEL GRUPO');
$pdf->InfoRow('Entidad Impartidora:', $entidadNombre);
$pdf->InfoRow('Nº Expediente / Plan:', $expediente . ($planNombre !== '' ? ' (' . $planNombre . ')' : ''));
$pdf->InfoRow('Acción Formativa:', 'AF ' . $numAccion . ' - ' . $cursoNombre);
$pdf->InfoRow('Nº de Grupo:', 'Grupo ' . $numGrupo);
$pdf->InfoRow('Modalidad y Duración:', $modalidad . '  |  ' . $horasStr);
$pdf->InfoRow('Fechas de Impartición:', 'Del ' . $fechaInicio . ' al ' . $fechaFin);
$pdf->InfoRow('Tutor/a Asignado/a:', $tutorNombre);
$pdf->InfoRow('Horario de Tutorías:', $horario);

$pdf->Ln(6);

// 2. CREDENCIALES DE ACCESO PARA INSPECCIÓN (CAJA DESTACADA)
$pdf->SectionHeader('2. CLAVES DE ACCESO PARA INSPECCIÓN / ÓRGANO DE CONTROL');

$boxY = $pdf->GetY();
$pdf->SetFillColor(248, 250, 252);
$pdf->SetDrawColor(0, 108, 228);
$pdf->SetLineWidth(0.5);
$pdf->Rect(15, $boxY, 180, 48, 'DF');

$pdf->SetXY(21, $boxY + 5);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(46, 7.5, fpdf_iso('URL de la Plataforma:'), 0, 0, 'L');
$pdf->SetFont('Arial', 'B', 10.5);
$pdf->SetTextColor(0, 108, 228);
$pdf->Cell(122, 7.5, fpdf_iso($aulaUrl), 0, 1, 'L', false, $aulaUrl);

$pdf->SetX(21);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(46, 8.5, fpdf_iso('Usuario Inspector:'), 0, 0, 'L');
$pdf->SetFont('Courier', 'B', 12);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(122, 8.5, fpdf_iso($usuarioInspector), 0, 1, 'L');

$pdf->SetX(21);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(46, 8.5, fpdf_iso('Contraseña de Acceso:'), 0, 0, 'L');
$pdf->SetFont('Courier', 'B', 12);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(122, 8.5, fpdf_iso($claveInspector), 0, 1, 'L');

$pdf->SetX(21);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(46, 7, fpdf_iso('Perfil Asignado:'), 0, 0, 'L');
$pdf->SetFont('Arial', '', 9.5);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(122, 7, fpdf_iso('Inspector / Profesor sin permiso de edición (acceso completo de seguimiento)'), 0, 1, 'L');

$pdf->SetX(21);
$pdf->SetFont('Arial', 'B', 9.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->Cell(46, 7, fpdf_iso('Soporte Técnico:'), 0, 0, 'L');
$pdf->SetFont('Arial', '', 9.5);
$pdf->SetTextColor(15, 23, 42);
$pdf->Cell(122, 7, fpdf_iso('soporte@grupoefp.es  |  www.escueladeformacionprofesional.es'), 0, 1, 'L');

$pdf->SetY($boxY + 55);

// 3. INSTRUCCIONES PARA LA INSPECCIÓN
$pdf->SectionHeader('3. INSTRUCCIONES DE ACCESO Y VERIFICACIÓN');
$pdf->SetFont('Arial', '', 9);
$pdf->SetTextColor(51, 65, 85);
$instrucciones =
    "1. Acceda a la dirección web de la plataforma indicada arriba e introduzca el usuario y la contraseña exactamente respetando mayúsculas, minúsculas y signos.\n" .
    "2. Una vez dentro, seleccione el curso \"" . $cursoNombre . "\" en el apartado 'Mis cursos'.\n" .
    "3. Desde el menú del curso podrá consultar los contenidos formativos, pruebas de evaluación, registros de conexión, participación en foros, mensajería tutorial y los Informes de Seguimiento por grupo disponibles en el bloque lateral.\n" .
    "4. Estas credenciales permiten la supervisión íntegra en tiempo real conforme a los requisitos de control y seguimiento establecidos por FUNDAE y el SEPE.";
$pdf->MultiCell(180, 5.5, fpdf_iso($instrucciones), 0, 'L');

$pdf->Ln(8);
$pdf->SetFont('Arial', 'I', 8.5);
$pdf->SetTextColor(100, 116, 139);
$pdf->Cell(0, 5, fpdf_iso('En Granada, a ' . date('d/m/Y') . ' - Coordinación de Formación · Grupo EFP'), 0, 1, 'R');

$safeAf = preg_replace('/[^a-zA-Z0-9_-]/', '', $numAccion ?: (string)$g['accion_id']);
$safeGrp = preg_replace('/[^a-zA-Z0-9_-]/', '', $numGrupo ?: (string)$grupo_id);
$filename = "Credenciales_Inspector_FUNDAE_AF{$safeAf}_G{$safeGrp}.pdf";
$mode = !empty($_GET['download']) ? 'D' : 'I';
$pdf->Output($mode, $filename);
