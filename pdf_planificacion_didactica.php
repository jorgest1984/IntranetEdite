<?php
// pdf_planificacion_didactica.php - Informe oficial en PDF de Planificación Didáctica
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/MixtaHelper.php';
require_once 'includes/fpdf/fpdf.php';

MixtaHelper::ensureSchema($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_FORMADOR])) {
    die("Acceso denegado.");
}

$grupo_id = isset($_GET['grupo_id']) ? intval($_GET['grupo_id']) : 0;
$accion_id = isset($_GET['accion_id']) ? intval($_GET['accion_id']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);

if (!$grupo_id && !$accion_id) {
    die("Se requiere el ID del grupo o de la acción formativa.");
}

// 1. Obtener datos del grupo y acción formativa
$grupo = null;
$accion = null;

if ($grupo_id) {
    $stmtG = $pdo->prepare("
        SELECT 
            g.*, 
            af.id as af_id, af.num_accion, af.titulo as curso_titulo, af.abreviatura as curso_codigo, af.duracion,
            af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
            conv.codigo_expediente as conv_expediente
        FROM grupos g
        JOIN acciones_formativas af ON g.accion_id = af.id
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
            af.id as af_id, af.num_accion, af.titulo as curso_titulo, af.abreviatura as curso_codigo, af.duracion,
            af.modalidad as af_modalidad, af.p as af_p, af.t as af_t,
            conv.codigo_expediente as conv_expediente
        FROM acciones_formativas af
        LEFT JOIN planes p ON af.plan_id = p.id
        LEFT JOIN convocatorias conv ON p.convocatoria_id = conv.id
        WHERE af.id = ?
    ");
    $stmtA->execute([$accion_id]);
    $accionData = $stmtA->fetch(PDO::FETCH_ASSOC);
    if ($accionData) {
        // Intentar obtener el primer grupo de esta acción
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
                'fecha_inicio' => date('Y-m-d'),
                'fecha_fin' => date('Y-m-d', strtotime('+30 days')),
                'expediente' => $accionData['conv_expediente'] ?? '---'
            ], $accionData);
        }
    }
}

if (!$grupo) {
    die("No se encontró información para el grupo o acción formativa especificada.");
}

// 2. Extraer campos
$codigoCurso = strtoupper(trim($grupo['curso_codigo'] ?? ''));
$tituloCurso = strtoupper(trim($grupo['curso_titulo'] ?? ''));
$cursoCompleto = ($codigoCurso ? $codigoCurso . ' - ' : '') . $tituloCurso;
$expediente = strtoupper(trim(!empty($grupo['expediente']) ? $grupo['expediente'] : ($grupo['conv_expediente'] ?? '---')));
$numAccion = $grupo['num_accion'] ?? '---';
$numeroGrupo = $grupo['numero_grupo'] ?? '1';
$duracion = floatval($grupo['duracion'] ?? 0);
$objPlan = MixtaHelper::getHorasObjetivo($grupo, [
    'modalidad' => $grupo['af_modalidad'] ?? '',
    'duracion' => $duracion,
    'p' => $grupo['af_p'] ?? 0,
    't' => $grupo['af_t'] ?? 0,
]);
$modalidadPlan = $objPlan['modalidad'];
$esMixtaPlan = $objPlan['es_mixta'];
$duracionDisplay = MixtaHelper::formatHoras($duracion) . " h";
if ($esMixtaPlan && ($objPlan['presenciales'] > 0 || $objPlan['teleformacion'] > 0)) {
    $duracionDisplay .= " (" . MixtaHelper::formatHoras($objPlan['presenciales']) . "h P + " . MixtaHelper::formatHoras($objPlan['teleformacion']) . "h T)";
}

$fechaIniTs = !empty($grupo['fecha_inicio']) ? strtotime($grupo['fecha_inicio']) : null;
$fechaFinTs = !empty($grupo['fecha_fin']) ? strtotime($grupo['fecha_fin']) : null;
$fechaIniFmt = $fechaIniTs ? date('d/m/Y', $fechaIniTs) : '---';
$fechaFinFmt = $fechaFinTs ? date('d/m/Y', $fechaFinTs) : '---';
$fechasImparticion = "$fechaIniFmt - $fechaFinFmt";

// Centro de formación y ubicación (Granada / Armilla por defecto o configurado)
$centroNombre = "MARSDIGITAL S. L.";
$centroDir = "C/BENJAMIN FRANKLIN, 1";
$centroLoc = "ARMILLA";
$centroProv = "GRANADA";

// 3. Obtener Unidades Didácticas
$stmtU = $pdo->prepare("SELECT * FROM unidades_didacticas WHERE accion_id = ? ORDER BY numero_unidad ASC, id ASC");
$stmtU->execute([$accion_id]);
$unidades = $stmtU->fetchAll(PDO::FETCH_ASSOC);

// 4. Calcular días laborables y rangos de fechas por unidad
$workingDays = [];
if ($fechaIniTs && $fechaFinTs && $fechaIniTs <= $fechaFinTs) {
    $stmtFest = $pdo->prepare("SELECT fecha FROM calendario_dias WHERE fecha BETWEEN ? AND ? AND (es_nacional = 1 OR es_vacacion = 1)");
    $stmtFest->execute([date('Y-m-d', $fechaIniTs), date('Y-m-d', $fechaFinTs)]);
    $festivos = $stmtFest->fetchAll(PDO::FETCH_COLUMN);

    $curr = $fechaIniTs;
    while ($curr <= $fechaFinTs) {
        $w = (int)date('N', $curr); // 1 = Lunes, 7 = Domingo
        $dStr = date('Y-m-d', $curr);
        if ($w < 6 && !in_array($dStr, $festivos)) {
            $workingDays[] = $dStr;
        }
        $curr += 86400;
    }
}

// Distribuir días laborables entre las unidades según sus horas
$unitRows = [];
$totalHorasUnidades = 0;
$totalWorkingDays = count($workingDays);

if (!empty($unidades)) {
    foreach ($unidades as $u) {
        $totalHorasUnidades += floatval($u['horas']);
    }
    $duracionCalculo = ($duracion > 0) ? $duracion : ($totalHorasUnidades > 0 ? $totalHorasUnidades : 1);

    $sliceStart = 0;
    $numUnidades = count($unidades);

    foreach ($unidades as $idx => $u) {
        $h = floatval($u['horas']);
        $tituloU = trim($u['titulo']);
        // Formato: si el título ya empieza por "Unidad X" o número, preservarlo
        $numU = $u['numero_unidad'] ?: ($idx + 1);
        if (!preg_match('/^unidad/i', $tituloU) && !preg_match('/^\d+\.?\s*unidad/i', $tituloU)) {
            $tituloDisplay = "$numU. Unidad $numU: $tituloU";
        } else {
            $tituloDisplay = "$numU. $tituloU";
        }

        $rangoFechas = "---";
        if ($totalWorkingDays > 0) {
            $prop = $h / $duracionCalculo;
            $daysForThisUnit = max(1, (int)round($totalWorkingDays * $prop));

            // Si es la última unidad, abarcar hasta el final exacto
            if ($idx === $numUnidades - 1) {
                $daysForThisUnit = max(1, $totalWorkingDays - $sliceStart);
            }

            $uDays = array_slice($workingDays, $sliceStart, $daysForThisUnit);
            $sliceStart += count($uDays);

            if (!empty($uDays)) {
                $uIni = date('d/m/Y', strtotime($uDays[0]));
                $uFin = date('d/m/Y', strtotime(end($uDays)));
                $rangoFechas = "$uIni al $uFin";
            }
        } elseif ($fechaIniTs && $fechaFinTs) {
            $rangoFechas = "$fechaIniFmt al $fechaFinFmt";
        }

        $hu = MixtaHelper::getHorasUnidad($u, $modalidadPlan);
        $modLabel = $hu['modalidad'];
        if ($modLabel === 'Mixta') {
            $modLabel = 'Mixta (' . MixtaHelper::formatHoras($hu['presenciales']) . 'h P / ' . MixtaHelper::formatHoras($hu['teleformacion']) . 'h T)';
        }

        $unitRows[] = [
            'numero' => $numU,
            'titulo' => $tituloDisplay,
            'modalidad' => $modLabel,
            'horas'  => $h,
            'fechas' => $rangoFechas
        ];
    }
}

// 5. Generar PDF con FPDF
class PDF_Planificacion extends FPDF {
    function iso($str) {
        return mb_convert_encoding($str ?? '', 'ISO-8859-1', 'UTF-8');
    }
}

$pdf = new PDF_Planificacion('P', 'mm', 'A4');
$pdf->SetMargins(15, 18, 15);
$pdf->SetAutoPageBreak(true, 15);
$pdf->AddPage();

// Título principal
$pdf->SetFont('Arial', 'B', 15);
$pdf->SetTextColor(0, 0, 0);
$pdf->Cell(0, 8, $pdf->iso("Planificación didáctica"), 0, 1, 'L');

// Línea horizontal separadora sólida debajo del título
$pdf->SetDrawColor(0, 0, 0);
$pdf->SetLineWidth(0.6);
$pdf->Line(15, $pdf->GetY() + 2, 195, $pdf->GetY() + 2);
$pdf->Ln(8);

// Bloque de datos informativos del encabezado
$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Write(5.5, $pdf->iso("ESPECIALIDAD FORMATIVA: "));
$pdf->SetFont('Arial', '', 8.5);
$pdf->Write(5.5, $pdf->iso($cursoCompleto));
$pdf->Ln(7);

// Fila: Expediente / Acción / Grupo
$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(25, 5, $pdf->iso("EXPEDIENTE: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(45, 5, $pdf->iso($expediente), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(20, 5, $pdf->iso("ACCIÓN: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(40, 5, $pdf->iso($numAccion), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(18, 5, $pdf->iso("GRUPO: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(32, 5, $pdf->iso($numeroGrupo), 0, 1, 'L');

$pdf->Ln(3);

// Fila: Duración / Fechas de impartición
$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(60, 5, $pdf->iso("DURACIÓN / MODALIDAD: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(55, 5, $pdf->iso($duracionDisplay . " · " . $modalidadPlan), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(40, 5, $pdf->iso("FECHAS IMPARTICIÓN: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(25, 5, $pdf->iso($fechasImparticion), 0, 1, 'L');

// Fila: Centro de formación / Dirección
$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(45, 5, $pdf->iso("CENTRO DE FORMACIÓN: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(60, 5, $pdf->iso($centroNombre), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(22, 5, $pdf->iso("DIRECCIÓN: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(53, 5, $pdf->iso($centroDir), 0, 1, 'L');

// Fila: Localidad / Provincia
$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(22, 5, $pdf->iso("LOCALIDAD: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(83, 5, $pdf->iso($centroLoc), 0, 0, 'L');

$pdf->SetFont('Arial', 'B', 8.5);
$pdf->Cell(22, 5, $pdf->iso("PROVINCIA: "), 0, 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->Cell(53, 5, $pdf->iso($centroProv), 0, 1, 'L');

$pdf->Ln(8);

// Subtítulo centrado de la planificación
$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(0, 6, $pdf->iso("PLANIFICACIÓN DIDÁCTICA DEL CURSO COMPLETO"), 0, 1, 'C');
$pdf->Ln(3);

// Tabla de Unidades Didácticas
$col1_w = $esMixtaPlan ? 80 : 105; // Unidades didácticas
$colMod_w = $esMixtaPlan ? 33 : 0; // Modalidad (solo si Mixta)
$col2_w = 19;  // Horas
$col3_w = $esMixtaPlan ? 48 : 56;  // Fechas

// Cabecera de la tabla (Fondo gris claro #D9D9D9 como en la imagen)
$pdf->SetFillColor(217, 217, 217);
$pdf->SetDrawColor(0, 0, 0);
$pdf->SetLineWidth(0.35);
$pdf->SetFont('Arial', 'B', 8);

$pdf->Cell($col1_w, 14, $pdf->iso("UNIDADES DIDÁCTICAS"), 1, 0, 'C', true);
if ($esMixtaPlan) {
    $pdf->Cell($colMod_w, 14, $pdf->iso("MODALIDAD"), 1, 0, 'C', true);
}
$pdf->Cell($col2_w, 14, $pdf->iso("HORAS"), 1, 0, 'C', true);
$pdf->Cell($col3_w, 14, $pdf->iso("FECHAS"), 1, 1, 'C', true);

// Filas de Unidades
$pdf->SetFont('Arial', '', 8.5);

if (!empty($unitRows)) {
    foreach ($unitRows as $r) {
        // Altura adaptable si el título es largo
        $tituloIso = $pdf->iso($r['titulo']);
        $horasIso  = $pdf->iso($r['horas']);
        $fechasIso = $pdf->iso($r['fechas']);

        // Calcular altura estimada
        $nbLines = $pdf->GetStringWidth($tituloIso) > ($col1_w - 6) ? 2 : 1;
        $rowH = ($nbLines > 1) ? 10 : 8.5;

        // Celda de unidad (con pequeña sangría a la izquierda)
        $x = $pdf->GetX();
        $y = $pdf->GetY();

        $pdf->Rect($x, $y, $col1_w, $rowH);
        $pdf->SetXY($x + 2, $y + ($rowH - 5) / 2);
        $pdf->MultiCell($col1_w - 4, 4.5, $tituloIso, 0, 'L');

        // Celda Modalidad (si Mixta)
        $pdf->SetXY($x + $col1_w, $y);
        if ($esMixtaPlan) {
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->Cell($colMod_w, $rowH, $pdf->iso($r['modalidad']), 1, 0, 'C');
            $pdf->SetFont('Arial', '', 8.5);
        }

        // Celda Horas
        $pdf->Cell($col2_w, $rowH, $horasIso, 1, 0, 'C');

        // Celda Fechas
        $pdf->Cell($col3_w, $rowH, $fechasIso, 1, 1, 'C');
    }
} else {
    $pdf->Cell($col1_w + $colMod_w + $col2_w + $col3_w, 12, $pdf->iso("No hay unidades didácticas configuradas para esta Acción Formativa."), 1, 1, 'C');
}

// Salida directa del PDF inline en navegador
header('Content-Type: application/pdf; charset=utf-8');
header('Content-Disposition: inline; filename="Planificacion_didactica_' . ($codigoCurso ?: 'AF' . $numAccion) . '.pdf"');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

$pdf->Output('I', 'Planificacion_didactica.pdf');
exit();

