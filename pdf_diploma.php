<?php
// pdf_diploma.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/DiplomasManager.php';
require_once __DIR__ . '/includes/PdfGenerator.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO, ROLE_TUTOR, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_LECTURA])) {
    header("Location: dashboard.php");
    exit();
}

DiplomasManager::ensureSetup($pdo);

// Helper para comprobar si un PDF en disco ya dispone de protección (/Encrypt) y versión actualizada (con duración en horas)
function pdf_is_protected_file($path) {
    if (empty($path) || !file_exists($path) || !is_readable($path)) {
        return false;
    }
    // Forzar regeneración única de copias anteriores al 24/11/2026 09:02 para garantizar horas correctas (af.duracion = 50h en Contabilidad, etc.)
    $minVersionTs = strtotime('2026-11-24 09:02:00');
    if (@filemtime($path) < $minVersionTs) {
        return false;
    }
    $size = filesize($path);
    if ($size <= 0) return false;
    $fh = @fopen($path, 'rb');
    if (!$fh) return false;
    $readLen = min($size, 4096);
    fseek($fh, -$readLen, SEEK_END);
    $tail = fread($fh, $readLen);
    fclose($fh);
    return (strpos($tail, '/Encrypt') !== false);
}

// 1. Caso directo por envío_id (por ejemplo, desde el informe o trazabilidad)
$envio_id = intval($_GET['envio_id'] ?? 0);
if ($envio_id > 0) {
    $envio = DiplomasManager::getEnvioById($pdo, $envio_id);
    if ($envio) {
        $filePath = $envio['archivo_pdf'];
        if (!empty($filePath) && file_exists($filePath) && is_readable($filePath) && pdf_is_protected_file($filePath)) {
            $filename = basename($filePath);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($filePath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            readfile($filePath);
            exit;
        }

        // Si el archivo físico no existiera o fuera anterior a la protección contra edición, regenerarlo protegido conservando firma original
        $digitalSignData = [
            'fecha_envio' => $envio['fecha_envio'],
            'fecha_envio_formatted' => date('d/m/Y H:i:s', strtotime($envio['fecha_envio'])),
            'codigo_verificacion' => $envio['codigo_verificacion'],
            'firma_hash' => $envio['firma_digital'],
            'emisor' => 'GRUPO EFP (Marsdigital S.L.)',
            'email' => $envio['email'],
            'tipo' => $envio['tipo']
        ];
        $pdfBytes = PdfGenerator::generateDiplomaPdf($pdo, $envio['alumno_id'], $envio['grupo_id'], $envio['accion_id'], $envio['tipo'], 'S', $digitalSignData);
        if (!empty($filePath) && is_dir(dirname($filePath)) && is_writable(dirname($filePath))) {
            @file_put_contents($filePath, $pdfBytes);
        }
        $filename = !empty($filePath) ? basename($filePath) : (strtoupper($envio['tipo']) . '_' . $envio['alumno_id'] . '.pdf');
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');
        echo $pdfBytes;
        exit;
    }
}

// 2. Parámetros normales de búsqueda/generación
$alumno_id = intval($_GET['alumno_id'] ?? 0);
$grupo_id = intval($_GET['grupo_id'] ?? 0);
$accion_id = intval($_GET['accion_id'] ?? 0);
$tipo = $_GET['tipo'] ?? 'certificado'; // 'certificado' o 'diploma'
$isDraft = isset($_GET['draft']) && $_GET['draft'] == '1';

if ((!$alumno_id || !$grupo_id || !$accion_id) && (!empty($_GET['matricula_id']) || !empty($_GET['id']))) {
    $mId = intval($_GET['matricula_id'] ?? $_GET['id']);
    $stmtMat = $pdo->prepare("SELECT m.alumno_id, m.grupo_id, g.accion_id FROM matriculas m LEFT JOIN grupos g ON m.grupo_id = g.id WHERE m.id = ?");
    $stmtMat->execute([$mId]);
    if ($matRow = $stmtMat->fetch(PDO::FETCH_ASSOC)) {
        $alumno_id = $alumno_id ?: (int)$matRow['alumno_id'];
        $grupo_id = $grupo_id ?: (int)$matRow['grupo_id'];
        $accion_id = $accion_id ?: (int)$matRow['accion_id'];
    }
}

if (!$alumno_id || !$grupo_id || !$accion_id) {
    die("Faltan parámetros requeridos para generar el documento.");
}

// Garantizar que un alumno NO APTO (ej. nota media < 5) nunca reciba un Diploma de Aprovechamiento
if ($tipo === 'diploma') {
    $stmtEval = $pdo->prepare("SELECT estado, diploma_tipo, moodle_aptitud, moodle_final_grade, moodle_e2_grade, moodle_e3_grade, nota_media, nota_intermedia, nota_final FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
    $stmtEval->execute([$alumno_id, $grupo_id]);
    if ($evalRow = $stmtEval->fetch(PDO::FETCH_ASSOC)) {
        $evalPdf = DiplomasManager::evaluarAptitud($evalRow);
        if (!$evalPdf['apto']) {
            $tipo = 'certificado';
        }
    }
}

// Si no es borrador forzado, comprobar si ya existe una copia enviada y protegida
if (!$isDraft) {
    $envioPrevio = DiplomasManager::getUltimoEnvio($pdo, $alumno_id, $grupo_id, $tipo);
    if ($envioPrevio && !empty($envioPrevio['archivo_pdf']) && file_exists($envioPrevio['archivo_pdf'])) {
        $filePath = $envioPrevio['archivo_pdf'];
        if (pdf_is_protected_file($filePath)) {
            $filename = basename($filePath);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($filePath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            readfile($filePath);
            exit;
        } else {
            // Actualizar la copia en disco a versión protegida manteniendo los metadatos de envío originales
            $digitalSignData = [
                'fecha_envio' => $envioPrevio['fecha_envio'],
                'fecha_envio_formatted' => date('d/m/Y H:i:s', strtotime($envioPrevio['fecha_envio'])),
                'codigo_verificacion' => $envioPrevio['codigo_verificacion'],
                'firma_hash' => $envioPrevio['firma_digital'],
                'emisor' => 'GRUPO EFP (Marsdigital S.L.)',
                'email' => $envioPrevio['email'],
                'tipo' => $envioPrevio['tipo']
            ];
            $pdfBytes = PdfGenerator::generateDiplomaPdf($pdo, $alumno_id, $grupo_id, $accion_id, $tipo, 'S', $digitalSignData);
            if (is_dir(dirname($filePath)) && is_writable(dirname($filePath))) {
                @file_put_contents($filePath, $pdfBytes);
            }
            $filename = basename($filePath);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfBytes));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            echo $pdfBytes;
            exit;
        }
    }
}

try {
    PdfGenerator::generateDiplomaPdf($pdo, $alumno_id, $grupo_id, $accion_id, $tipo, 'I');
} catch (Exception $e) {
    die("Error al generar documento: " . htmlspecialchars($e->getMessage()));
}
