<?php
// includes/PdfGenerator.php
require_once __DIR__ . '/fpdf/fpdf.php';
require_once __DIR__ . '/fpdf/fpdf_curve.php';

// Helpers FPDF
if (!function_exists('pdf_utf8_to_iso')) {
    function pdf_utf8_to_iso($string) {
        return mb_convert_encoding($string, 'ISO-8859-1', 'UTF-8');
    }
}

class PDF_Diploma extends PDF_Curve {
    function drawBackground($tipo = 'certificado') {
        // 1. Si existe imagen de fondo dedicada (ej. img/fondo_diploma.png o img/fondo_certificado.png)
        $bg_file = '';
        if ($tipo === 'diploma' && file_exists('img/fondo_diploma.png')) {
            $bg_file = 'img/fondo_diploma.png';
        } elseif ($tipo === 'certificado' && file_exists('img/fondo_certificado.png')) {
            $bg_file = 'img/fondo_certificado.png';
        } elseif (file_exists('img/fondo_diploma.png')) {
            $bg_file = 'img/fondo_diploma.png';
        }

        if (!empty($bg_file) && file_exists($bg_file)) {
            $this->Image($bg_file, 0, 0, 297, 210);
            return;
        }

        // 2. Diseño vectorial moderno de fondo
        $isDiploma = ($tipo === 'diploma');

        // Fondo suave de lienzo (Soft Off-White/Ice Tint)
        $this->SetFillColor(248, 250, 252);
        $this->Rect(0, 0, 297, 210, 'F');

        // Marco fino decorativo interior
        $this->SetDrawColor(226, 232, 240); // Soft Slate Gray
        $this->SetLineWidth(0.4);
        $this->Rect(6, 6, 285, 198, 'D');

        // Línea fina dorada o azul de acento en marco interior
        if ($isDiploma) {
            $this->SetDrawColor(217, 119, 6); // Dorado #d97706
        } else {
            $this->SetDrawColor(2, 132, 199); // Azul Cyán #0284c7
        }
        $this->SetLineWidth(0.8);
        $this->Rect(8, 8, 281, 194, 'D');

        // Layer 1: Sombra/Curva trasera (Deep Cyan/Blue)
        $this->SetFillColor(2, 132, 199); // #0284c7
        $pts_layer1 = array(
            array('type'=>'m', 'x'=>128, 'y'=>210),
            array('type'=>'c', 'x1'=>145, 'y1'=>140, 'x2'=>195, 'y2'=>75, 'x'=>140, 'y'=>0),
            array('type'=>'l', 'x'=>297, 'y'=>0),
            array('type'=>'l', 'x'=>297, 'y'=>210),
            array('type'=>'l', 'x'=>128, 'y'=>210),
        );
        $this->DrawShape($pts_layer1, 'F');

        // Layer 2: Onda principal (Cyan vivo o Teal)
        if ($isDiploma) {
            $this->SetFillColor(3, 105, 161); // Deep Ocean Blue #0369a1
        } else {
            $this->SetFillColor(13, 148, 136); // Teal elegante #0d9488
        }
        $pts_layer2 = array(
            array('type'=>'m', 'x'=>136, 'y'=>210),
            array('type'=>'c', 'x1'=>152, 'y1'=>135, 'x2'=>202, 'y2'=>70, 'x'=>148, 'y'=>0),
            array('type'=>'l', 'x'=>297, 'y'=>0),
            array('type'=>'l', 'x'=>297, 'y'=>210),
            array('type'=>'l', 'x'=>136, 'y'=>210),
        );
        $this->DrawShape($pts_layer2, 'F');

        // Layer 3: Esquina superior derecha (Dark Navy)
        $this->SetFillColor(15, 23, 42); // Dark Navy #0f172a
        $pts_blue = array(
            array('type'=>'m', 'x'=>148, 'y'=>0),
            array('type'=>'c', 'x1'=>180, 'y1'=>58, 'x2'=>248, 'y2'=>78, 'x'=>297, 'y'=>58),
            array('type'=>'l', 'x'=>297, 'y'=>0),
            array('type'=>'l', 'x'=>148, 'y'=>0),
        );
        $this->DrawShape($pts_blue, 'F');

        // Accesorios: Fina franja curva en dorado/acento
        if ($isDiploma) {
            $this->SetDrawColor(245, 158, 11); // Amber/Gold #f59e0b
        } else {
            $this->SetDrawColor(56, 189, 248); // Sky Blue #38bdf8
        }
        $this->SetLineWidth(1.2);
        $this->Curve(136, 210, 152, 135, 202, 70, 148, 0, 'D');
    }
}

class PdfGenerator {
    /**
     * Genera un Diploma o Certificado y lo devuelve en el formato especificado.
     * @param PDO $pdo Conexión a base de datos
     * @param int $alumno_id
     * @param int $grupo_id
     * @param int $accion_id
     * @param string $tipo 'certificado' o 'diploma'
     * @param string $outputMode 'I' para navegador, 'S' para string
     * @return string|void
     * @throws Exception
     */
    public static function generateDiplomaPdf($pdo, $alumno_id, $grupo_id, $accion_id, $tipo = 'certificado', $outputMode = 'I', $digitalSignData = null) {
        // Cargar gestor si es necesario
        require_once __DIR__ . '/DiplomasManager.php';
        if ($digitalSignData === null) {
            $prevEnvio = DiplomasManager::getUltimoEnvio($pdo, $alumno_id, $grupo_id, $tipo);
            if ($prevEnvio) {
                $digitalSignData = [
                    'fecha_envio' => $prevEnvio['fecha_envio'],
                    'fecha_envio_formatted' => date('d/m/Y H:i:s', strtotime($prevEnvio['fecha_envio'])),
                    'codigo_verificacion' => $prevEnvio['codigo_verificacion'],
                    'firma_hash' => $prevEnvio['firma_digital'],
                    'emisor' => 'GRUPO EFP (Marsdigital S.L.)',
                    'destinatario' => null, // se completará abajo
                    'email' => $prevEnvio['email'],
                    'tipo' => $tipo
                ];
            }
        }
        // 1. Obtener datos del alumno
        $stmt = $pdo->prepare("SELECT a.nombre, a.primer_apellido, a.segundo_apellido, a.dni 
                               FROM alumnos a WHERE a.id = ?");
        $stmt->execute([$alumno_id]);
        $alumno = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$alumno) {
            throw new Exception("Alumno no encontrado.");
        }

        $nombre_completo = mb_strtoupper($alumno['nombre'] . ' ' . $alumno['primer_apellido'] . ' ' . $alumno['segundo_apellido']);
        $dni_alumno = strtoupper($alumno['dni']);

        // 2. Obtener datos de la acción, plan, convocatoria
        require_once __DIR__ . '/MixtaHelper.php';
        MixtaHelper::ensureSchema($pdo);
        $stmtData = $pdo->prepare("SELECT g.fecha_inicio, g.fecha_fin, g.numero_grupo, g.modalidad as grupo_modalidad,
                                          g.horas_presenciales, g.horas_teleformacion,
                                          af.num_accion, af.titulo as curso_titulo, af.contenidos as af_contenidos, af.contenidos_breves as af_contenidos_breves, af.modalidad as af_modalidad,
                                          af.p as af_p, af.t as af_t,
                                          COALESCE(NULLIF(af.duracion, 0), NULLIF(g.horas_af, 0), 0) as horas_curso,
                                          COALESCE(NULLIF(g.expediente, ''), c.codigo_expediente) as codigo_expediente, c.contenidos_diploma, u.nombre as tutor_nombre, u.apellidos as tutor_apellidos
                                   FROM grupos g
                                   JOIN acciones_formativas af ON g.accion_id = af.id
                                   LEFT JOIN planes p ON af.plan_id = p.id
                                   LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
                                   LEFT JOIN usuarios u ON g.tutor_id = u.id
                                   WHERE g.id = ? AND af.id = ?");
        $stmtData->execute([$grupo_id, $accion_id]);
        $data = $stmtData->fetch(PDO::FETCH_ASSOC);

        if (!$data) {
            throw new Exception("Error al obtener datos del grupo.");
        }

        $curso_titulo = mb_strtoupper($data['curso_titulo'] ?? '', 'UTF-8');
        $num_accion = strtoupper(trim((string)($data['num_accion'] ?? '')));
        $numero_grupo = trim((string)($data['numero_grupo'] ?? ''));
        $expediente = strtoupper($data['codigo_expediente'] ?? '');
        $horas_curso = (float)($data['horas_curso'] ?? 0);
        $horas_fmt = '';
        if ($horas_curso > 0) {
            $horas_fmt = (floor($horas_curso) == $horas_curso)
                ? (string)(int)$horas_curso
                : str_replace('.', ',', rtrim(rtrim(number_format($horas_curso, 2, '.', ''), '0'), '.'));
        }

        $modalidad_raw = trim((string)($data['grupo_modalidad'] ?: ($data['af_modalidad'] ?: 'Teleformación')));
        $modLower = mb_strtolower($modalidad_raw, 'UTF-8');
        if ($modLower === 'teleformacion' || $modLower === 'teleformación' || $modLower === 'online') {
            $modalidad = 'Teleformación';
        } elseif ($modLower === 'presencial') {
            $modalidad = 'Presencial';
        } elseif ($modLower === 'mixta' || $modLower === 'bimodal') {
            $hpDip = isset($data['horas_presenciales']) && $data['horas_presenciales'] !== null && $data['horas_presenciales'] !== ''
                ? (float)$data['horas_presenciales']
                : (float)($data['af_p'] ?? 0);
            $htDip = isset($data['horas_teleformacion']) && $data['horas_teleformacion'] !== null && $data['horas_teleformacion'] !== ''
                ? (float)$data['horas_teleformacion']
                : (float)($data['af_t'] ?? 0);
            if ($hpDip > 0 && $htDip > 0) {
                $modalidad = 'Mixta (' . MixtaHelper::formatHoras($hpDip) . ' h presenciales y ' . MixtaHelper::formatHoras($htDip) . ' h de teleformación)';
            } else {
                $modalidad = 'Mixta';
            }
        } else {
            $modalidad = mb_convert_case($modalidad_raw, MB_CASE_TITLE, 'UTF-8');
        }

        $fecha_inicio_fmt = (!empty($data['fecha_inicio']) && $data['fecha_inicio'] !== '0000-00-00')
            ? date('d/m/Y', strtotime($data['fecha_inicio'])) : '';
        $fecha_fin_fmt = (!empty($data['fecha_fin']) && $data['fecha_fin'] !== '0000-00-00')
            ? date('d/m/Y', strtotime($data['fecha_fin'])) : '';
        
        $cleanHtmlToText = function($html) {
            if (empty($html)) return '';
            $txt = preg_replace('/<li[^>]*>/i', "\n- ", $html);
            $txt = preg_replace('/<br\s*\/?>/i', "\n", $txt);
            $txt = preg_replace('/<\/(p|div|li|tr|h[1-6])>/i', "\n", $txt);
            $txt = strip_tags($txt);
            $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $txt = str_replace("\xC2\xA0", ' ', $txt);
            $txt = preg_replace("/[ \t]+/", " ", $txt);
            $txt = preg_replace("/[\r\n]+/", "\n", $txt);
            return trim($txt);
        };

        // Priorizar Contenidos Breves de la Acción Formativa (ideal para diploma/certificado); si está vacío, usar contenidos completos
        $contenidos_breves_txt = $cleanHtmlToText($data['af_contenidos_breves'] ?? '');
        $contenidos_full_txt = $cleanHtmlToText($data['af_contenidos'] ?? '');
        $contenidos_conv_txt = $cleanHtmlToText($data['contenidos_diploma'] ?? '');

        if ($contenidos_breves_txt !== '') {
            $contenidos = $contenidos_breves_txt;
        } elseif ($contenidos_full_txt !== '') {
            $contenidos = $contenidos_full_txt;
        } elseif ($contenidos_conv_txt !== '') {
            $contenidos = $contenidos_conv_txt;
        } else {
            $contenidos = "Módulo 1: Introducción\nMódulo 2: Desarrollo\nMódulo 3: Conclusiones";
        }

        $meses = array('Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre');

        if (!empty($data['fecha_fin']) && $data['fecha_fin'] !== '0000-00-00') {
            $ts_fin = strtotime($data['fecha_fin']);
            $fecha_expedicion = date('d', $ts_fin) . ' de ' . $meses[date('n', $ts_fin)-1] . ' de ' . date('Y', $ts_fin);
        } else {
            $fecha_expedicion = date('d') . ' de ' . $meses[date('n')-1] . ' de ' . date('Y');
        }

        // Inicializar PDF Horizontal (Landscape, A4)
        $pdf = new PDF_Diploma('L', 'mm', 'A4');
        // Proteger el documento contra edición, modificación, copia y anotaciones (solo visualización e impresión)
        $ownerSecret = hash('sha256', 'EFP_DIPLOMA_LOCK_' . $dni_alumno . '_' . $grupo_id . '_' . $accion_id . '_2026_Marsdigital');
        $pdf->SetProtection(array('print', 'print-high'), '', $ownerSecret);
        $pdf->SetTitle(($tipo === 'diploma' ? 'Diploma - ' : 'Certificado de Asistencia - ') . $nombre_completo, true);
        $pdf->SetAuthor('Grupo EFP - Marsdigital S.L.', true);
        $pdf->SetCreator('Intranet Grupo EFP', true);
        $pdf->SetAutoPageBreak(false); // EVITA QUE CREE PÁGINAS EN BLANCO SI EL TEXTO ES LARGO
        $pdf->AddPage();
        $pdf->drawBackground($tipo);

        // Logos (Esquina superior derecha en la zona azul oscuro)
        if (file_exists('img/logo_diploma.png')) {
            // El nuevo logo es apaisado con certificados ISO, lo hacemos más grande y ajustamos la X
            $pdf->Image('img/logo_diploma.png', 190, 12, 95); 
        }

        // Título Principal
        $pdf->SetXY(15, 25);
        $pdf->SetTextColor(5, 149, 197); // Cyan

        if ($tipo === 'diploma') {
            $pdf->SetFont('Arial', 'B', 45);
            $pdf->Cell(150, 15, pdf_utf8_to_iso("DIPLOMA"), 0, 1, 'L');
            $pdf->Ln(15);
        } else {
            $pdf->SetFont('Arial', 'B', 38);
            $pdf->Cell(150, 14, pdf_utf8_to_iso("CERTIFICADO DE"), 0, 1, 'L');
            $pdf->SetX(15);
            $pdf->Cell(150, 14, pdf_utf8_to_iso("ASISTENCIA"), 0, 1, 'L');
            $pdf->Ln(5);
        }

        // Nombre del alumno (ajuste dinámico de tamaño para nombres largos)
        $pdf->SetX(15);
        $nameFontSize = 24;
        $nameIso = pdf_utf8_to_iso($nombre_completo);
        while ($nameFontSize > 15) {
            $pdf->SetFont('Arial', 'B', $nameFontSize);
            if ($pdf->GetStringWidth($nameIso) <= 142) {
                break;
            }
            $nameFontSize -= 1;
        }
        $pdf->SetTextColor(24, 60, 125); // Dark Blue
        $pdf->Cell(145, 10, $nameIso, 0, 1, 'L');

        // Línea separadora
        $pdf->SetX(15);
        $pdf->SetDrawColor(24, 60, 125);
        $pdf->SetLineWidth(0.8);
        $pdf->Line(15, $pdf->GetY() + 5, 165, $pdf->GetY() + 5);
        $pdf->Ln(10);

        // Textos legales (Cuerpo)
        $pdf->SetX(15);
        $pdf->SetFont('Arial', '', 11);
        $pdf->SetTextColor(40, 40, 40);

        $pdf->Cell(140, 6, pdf_utf8_to_iso("Con NIF " . $dni_alumno), 0, 1, 'L');
        $pdf->Ln(2);

        // Acción Formativa y Grupo
        $verboAccion = ($tipo === 'diploma')
            ? "Ha superado satisfactoriamente la Acción Formativa:"
            : "Ha participado en la Acción Formativa:";
        $afGrupoParts = [];
        if ($num_accion !== '') {
            $afGrupoParts[] = "AF " . $num_accion;
        }
        if ($numero_grupo !== '') {
            $afGrupoParts[] = "Grupo " . $numero_grupo;
        }
        $lineaAccion = $verboAccion . (!empty($afGrupoParts) ? " " . implode(' ', $afGrupoParts) : "");
        $pdf->SetX(15);
        $pdf->SetFont('Arial', '', 11);
        $pdf->SetTextColor(40, 40, 40);
        $pdf->MultiCell(140, 5.5, pdf_utf8_to_iso($lineaAccion), 0, 'L');
        $pdf->Ln(1.5);

        // Denominación del curso
        $pdf->SetX(15);
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetTextColor(25, 60, 126);
        $pdf->MultiCell(140, 5.5, pdf_utf8_to_iso($curso_titulo), 0, 'L');
        $pdf->Ln(2);

        // Duración y fechas de realización
        $lineaDuracion = '';
        if ($horas_fmt !== '' && $fecha_inicio_fmt !== '' && $fecha_fin_fmt !== '') {
            $lineaDuracion = "Con una duración de {$horas_fmt} horas, realizada del {$fecha_inicio_fmt} al {$fecha_fin_fmt}.";
        } elseif ($horas_fmt !== '') {
            $lineaDuracion = "Con una duración de {$horas_fmt} horas.";
        } elseif ($fecha_inicio_fmt !== '' && $fecha_fin_fmt !== '') {
            $lineaDuracion = "Realizada del {$fecha_inicio_fmt} al {$fecha_fin_fmt}.";
        }
        if ($lineaDuracion !== '') {
            $pdf->SetX(15);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetTextColor(30, 30, 30);
            $pdf->MultiCell(140, 5.5, pdf_utf8_to_iso($lineaDuracion), 0, 'L');
            $pdf->Ln(1);
        }

        // Modalidad
        $pdf->SetX(15);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(30, 30, 30);
        $pdf->Cell(140, 5.5, pdf_utf8_to_iso("Modalidad: " . $modalidad), 0, 1, 'L');
        $pdf->Ln(2.5);

        // Texto legal del Plan de Formación Estatal
        $pdf->SetX(15);
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(40, 40, 40);
        $texto3 = "Esta Acción Formativa se encuentra incluida en el Plan de Formación Estatal, con nº de expediente $expediente, perteneciente a la aprobación de subvenciones públicas para la ejecución de programas de formación de ámbito estatal, dirigido prioritariamente a personas trabajadoras ocupadas, al amparo de la convocatoria aprobada mediante Resolución del Servicio Público de Empleo Estatal de 6 de agosto de 2024, solicitada por Marsdigital S.L.";
        $pdf->MultiCell(140, 4.8, pdf_utf8_to_iso($texto3), 0, 'L');
        $pdf->Ln(6);

        // Firmas
        $pdf->SetX(15);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(25, 60, 126);
        $pdf->Cell(80, 6, pdf_utf8_to_iso("Fecha de expedición: " . $fecha_expedicion), 0, 1, 'L');
        $pdf->Ln(4);
        $pdf->SetX(15);
        $pdf->Cell(80, 6, pdf_utf8_to_iso("Firma y sello del centro de formación"), 0, 0, 'L');
        $pdf->Cell(70, 6, pdf_utf8_to_iso("Firma del trabajador"), 0, 1, 'L');

        $firmaY = $pdf->GetY() + 4;

        // Colocar imagen de la firma debajo de la firma del centro
        if (file_exists('img/firma_mars.png')) {
            $pdf->Image('img/firma_mars.png', 15, $firmaY, 38);
        }

        // Colocar Sello Digital / Firma Electrónica con Fecha y Hora de Envío si procede
        if (!empty($digitalSignData)) {
            $sigX = 66;
            $sigY = $firmaY - 2;
            $sigW = 104;
            $sigH = 37;

            // Recuadro exterior
            $pdf->SetFillColor(248, 250, 252); // slate-50
            $pdf->SetDrawColor(24, 60, 125); // navy
            $pdf->SetLineWidth(0.4);
            $pdf->Rect($sigX, $sigY, $sigW, $sigH, 'DF');

            // Encabezado del sello (Barra azul marino)
            $pdf->SetFillColor(24, 60, 125);
            $pdf->Rect($sigX, $sigY, $sigW, 5.8, 'F');

            $pdf->SetXY($sigX + 2, $sigY + 0.9);
            $pdf->SetFont('Arial', 'B', 7);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->Cell($sigW - 4, 4, pdf_utf8_to_iso("[ SELLO DE EMISIÓN Y FIRMA ELECTRÓNICA ]"), 0, 1, 'C');

            // Filas de metadatos
            $curY = $sigY + 6.8;

            // 1. Fecha y hora de envío (Destacado)
            $pdf->SetXY($sigX + 2.5, $curY);
            $pdf->SetFont('Arial', 'B', 6.2);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(31, 3.8, pdf_utf8_to_iso("Fecha y hora de envío:"), 0, 0, 'L');
            $pdf->SetFont('Arial', 'B', 6.5);
            $pdf->SetTextColor(2, 132, 199);
            $fecha_env_txt = (!empty($digitalSignData['fecha_envio_formatted']) ? $digitalSignData['fecha_envio_formatted'] : date('d/m/Y H:i:s')) . " (CET)";
            $pdf->Cell($sigW - 35, 3.8, pdf_utf8_to_iso($fecha_env_txt), 0, 1, 'L');

            // 2. Entidad emisora
            $curY += 3.8;
            $pdf->SetXY($sigX + 2.5, $curY);
            $pdf->SetFont('Arial', 'B', 6.2);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(31, 3.8, pdf_utf8_to_iso("Entidad emisora:"), 0, 0, 'L');
            $pdf->SetFont('Arial', '', 6.2);
            $pdf->Cell($sigW - 35, 3.8, pdf_utf8_to_iso("GRUPO EFP (Marsdigital S.L.)"), 0, 1, 'L');

            // 3. Notificado a (Destinatario)
            $curY += 3.8;
            $pdf->SetXY($sigX + 2.5, $curY);
            $pdf->SetFont('Arial', 'B', 6.2);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(31, 3.8, pdf_utf8_to_iso("Notificado a:"), 0, 0, 'L');
            $pdf->SetFont('Arial', '', 6.2);
            $dest_label = !empty($digitalSignData['destinatario']) ? $digitalSignData['destinatario'] : ($nombre_completo . ' (' . $dni_alumno . ')');
            if (!empty($digitalSignData['email'])) {
                $dest_label .= ' - ' . $digitalSignData['email'];
            }
            if (strlen($dest_label) > 46) {
                $dest_label = substr($dest_label, 0, 43) . '...';
            }
            $pdf->Cell($sigW - 35, 3.8, pdf_utf8_to_iso($dest_label), 0, 1, 'L');

            // 4. Código Seguro de Verificación (CSV)
            $curY += 3.8;
            $pdf->SetXY($sigX + 2.5, $curY);
            $pdf->SetFont('Arial', 'B', 6.2);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(31, 3.8, pdf_utf8_to_iso("Código CSV:"), 0, 0, 'L');
            $pdf->SetFont('Courier', 'B', 6.8);
            $pdf->SetTextColor(24, 60, 125);
            $csv_val = !empty($digitalSignData['codigo_verificacion']) ? $digitalSignData['codigo_verificacion'] : 'EFP-VERIF-DIGITAL';
            $pdf->Cell($sigW - 35, 3.8, pdf_utf8_to_iso($csv_val), 0, 1, 'L');

            // 5. Huella SHA-256
            $curY += 3.8;
            $pdf->SetXY($sigX + 2.5, $curY);
            $pdf->SetFont('Arial', 'B', 5.8);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(31, 3.5, pdf_utf8_to_iso("Huella SHA-256:"), 0, 0, 'L');
            $pdf->SetFont('Courier', '', 5.2);
            $pdf->SetTextColor(100, 116, 139);
            $hash_val = !empty($digitalSignData['firma_hash']) ? substr($digitalSignData['firma_hash'], 0, 38) . '...' : 'AUTENTICADO_DIGITAL';
            $pdf->Cell($sigW - 35, 3.5, $hash_val, 0, 1, 'L');

            // 6. Leyenda legal de pie
            $curY += 3.8;
            $pdf->SetXY($sigX + 2, $curY);
            $pdf->SetFont('Arial', 'I', 4.8);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell($sigW - 4, 3, pdf_utf8_to_iso("Copia auténtica con registro telemático y plena validez conforme a la Ley 39/2015 y Reg. eIDAS"), 0, 1, 'C');
        }

        // ------ PANEL DERECHO (Contenidos Breves / Formativos) ------
        $pdf->SetXY(185, 70);
        $pdf->SetFont('Arial', 'B', 10.5);
        $pdf->SetTextColor(255, 255, 255); // White text
        $pdf->Cell(102, 7, pdf_utf8_to_iso("CONTENIDOS:"), 0, 1, 'L');
        // Línea fina de acento bajo el título de Contenidos
        if ($tipo === 'diploma') {
            $pdf->SetDrawColor(245, 158, 11); // Dorado
        } else {
            $pdf->SetDrawColor(56, 189, 248); // Azul cielo
        }
        $pdf->SetLineWidth(0.5);
        $pdf->Line(185, 77.5, 287, 77.5);
        $pdf->SetY(80);

        $lineas_contenidos = explode("\n", $contenidos);
        
        // Calcular tamaño de fuente óptimo para que no se desborde (Dynamic Font Resizing)
        $max_height = 109; // Espacio vertical disponible (80..189) respetando la marca en el pie de página
        $w = 102; // Ancho de la caja de contenidos
        $fontSize = 9.5; // Tamaño máximo inicial
        
        while ($fontSize >= 4.5) {
            $pdf->SetFont('Arial', '', $fontSize);
            $lh = $fontSize * 0.46; // Interlineado dinámico
            $totalHeight = 0;
            
            foreach ($lineas_contenidos as $linea) {
                $linea = trim($linea);
                if (empty($linea)) continue;
                
                $str = pdf_utf8_to_iso($linea);
                $strWidth = $pdf->GetStringWidth($str);
                
                // Aproximación de líneas que ocupará el texto
                if ($strWidth <= $w) {
                    $lines = 1;
                } else {
                    $lines = ceil($strWidth / $w) + 0.35; // Margen de seguridad para palabras largas
                }
                $totalHeight += ceil($lines) * $lh + 0.4;
            }
            
            if ($totalHeight <= $max_height) {
                break; // Cabe en el espacio disponible
            }
            $fontSize -= 0.5; // Reducir fuente y volver a intentar
        }

        // Renderizar con el tamaño óptimo calculado sin invadir el pie de página
        $pdf->SetFont('Arial', '', $fontSize);
        $pdf->SetTextColor(248, 250, 252);
        $lh = $fontSize * 0.46;
        
        foreach ($lineas_contenidos as $linea) {
            $linea = trim($linea);
            if (!empty($linea)) {
                if ($pdf->GetY() + $lh > 190) {
                    break;
                }
                $pdf->SetX(185);
                $pdf->MultiCell($w, $lh, pdf_utf8_to_iso($linea), 0, 'L');
                $pdf->Ln(0.4);
            }
        }

        // -------------------------------------------------------------------------
        // MARCA VISIBLE EN EL PIE DEL DIPLOMA (JUSTIFICACIÓN DE FECHA Y HORA DE ENVÍO)
        // -------------------------------------------------------------------------
        if (!empty($digitalSignData)) {
            $footX = 8;
            $footY = 194.2;
            $footW = 281;
            $footH = 7.6;

            $isDiplomaDoc = ($tipo === 'diploma');

            // 1. Fondo de la barra del pie
            $pdf->SetFillColor(15, 23, 42); // Navy oficial #0f172a
            $pdf->SetDrawColor($isDiplomaDoc ? 217 : 2, $isDiplomaDoc ? 119 : 132, $isDiplomaDoc ? 6 : 199); // Borde dorado o cyan
            $pdf->SetLineWidth(0.5);
            $pdf->Rect($footX, $footY, $footW, $footH, 'DF');

            // 2. Línea 1: MARCA DE ENVÍO CON FECHA Y HORA DESTACADA
            $pdf->SetXY($footX + 2.5, $footY + 0.8);
            
            // Etiqueta destacada
            $pdf->SetFont('Arial', 'B', 6.8);
            if ($isDiplomaDoc) {
                $pdf->SetTextColor(245, 158, 11); // Amber / Gold
            } else {
                $pdf->SetTextColor(56, 189, 248); // Sky Blue
            }
            $pdf->Cell(44, 3.2, pdf_utf8_to_iso("[ JUSTIFICANTE DE ENVÍO ]"), 0, 0, 'L');

            // Fecha y hora exacta de envío
            $pdf->SetFont('Arial', 'B', 6.8);
            $pdf->SetTextColor(255, 255, 255);
            $fechaEnvioCompleta = !empty($digitalSignData['fecha_envio_formatted']) ? $digitalSignData['fecha_envio_formatted'] : date('d/m/Y H:i:s');
            $txtFechaHora = "Fecha y hora de envío: " . $fechaEnvioCompleta . " (CET)";
            $pdf->Cell(68, 3.2, pdf_utf8_to_iso($txtFechaHora), 0, 0, 'L');

            // Separador
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(4, 3.2, "|", 0, 0, 'C');

            // Código CSV
            $pdf->SetFont('Arial', 'B', 6.2);
            $pdf->SetTextColor(255, 255, 255);
            $csvCode = !empty($digitalSignData['codigo_verificacion']) ? $digitalSignData['codigo_verificacion'] : 'EFP-VERIF';
            $pdf->Cell(58, 3.2, pdf_utf8_to_iso("CSV: " . $csvCode), 0, 0, 'L');

            // Separador
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(4, 3.2, "|", 0, 0, 'C');

            // Destinatario
            $pdf->SetFont('Arial', '', 5.8);
            $pdf->SetTextColor(226, 232, 240);
            $destLabelFoot = !empty($digitalSignData['destinatario']) ? $digitalSignData['destinatario'] : ($nombre_completo . ' (' . $dni_alumno . ')');
            if (!empty($digitalSignData['email'])) {
                $destLabelFoot .= ' - ' . $digitalSignData['email'];
            }
            $destTexto = "Notificado a: " . $destLabelFoot;
            if (strlen($destTexto) > 60) {
                $destTexto = substr($destTexto, 0, 57) . '...';
            }
            $pdf->Cell(0, 3.2, pdf_utf8_to_iso($destTexto), 0, 1, 'L');

            // 3. Línea 2: Leyenda de justificación y autenticidad
            $pdf->SetXY($footX + 2.5, $footY + 4.1);
            $pdf->SetFont('Arial', '', 5.0);
            $pdf->SetTextColor(148, 163, 184); // Slate-400
            $hashFoot = !empty($digitalSignData['firma_hash']) ? substr($digitalSignData['firma_hash'], 0, 34) . '...' : '';
            $legalFoot = "Copia auténtica certificada con justificación de entrega telemática conforme a Ley 39/2015 y Reg. eIDAS. Emisor: Grupo EFP (Marsdigital S.L.) | Huella SHA-256: " . $hashFoot;
            $pdf->Cell($footW - 5, 2.8, pdf_utf8_to_iso($legalFoot), 0, 1, 'L');
        }

        $filename = strtoupper($tipo) . '_' . $dni_alumno . '.pdf';
        
        if ($outputMode === 'S') {
            return $pdf->Output('S');
        } else {
            $pdf->Output('I', $filename);
        }
    }
}
