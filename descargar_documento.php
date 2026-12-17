<?php
// descargar_documento.php - Controlador autenticado y auditado para descarga de documentos privados
// Cumplimiento ISO/IEC 27001:2022 (A.5.15 Control de acceso, A.8.3 Restricción de acceso, A.8.15 Registro, A.5.34 RGPD)
require_once 'includes/auth.php';
require_once 'includes/config.php';

$doc_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$tipo   = trim((string)($_GET['tipo'] ?? 'alumno'));
$inline = !empty($_GET['inline']);

if ($doc_id <= 0) {
    http_response_code(400);
    die("Documento no especificado.");
}

if ($tipo === 'trabajador') {
    if (!has_permission([ROLE_ADMIN, ROLE_COORD])) {
        http_response_code(403);
        die("Acceso denegado.");
    }
    $stmt = $pdo->prepare("SELECT id, profesor_id as owner_id, nombre_archivo, ruta_archivo, tipo_documento FROM prof_documentos WHERE id = ? LIMIT 1");
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    $entidad = 'prof_documentos';
} else {
    if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS, ROLE_LECTURA])) {
        http_response_code(403);
        die("Acceso denegado.");
    }
    $stmt = $pdo->prepare("SELECT id, alumno_id as owner_id, nombre_archivo, ruta_archivo, tipo_documento FROM documentos_alumno WHERE id = ? LIMIT 1");
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    $entidad = 'documentos_alumno';
}

if (!$doc || empty($doc['ruta_archivo'])) {
    http_response_code(404);
    die("Documento no encontrado.");
}

// Prevenir Path Traversal: el archivo DEBE existir dentro de /uploads/
$baseUploads = realpath(__DIR__ . '/uploads');
$relPath     = ltrim(str_replace('\\', '/', (string)$doc['ruta_archivo']), '/');
$fullPath    = realpath(__DIR__ . '/' . $relPath);

if (!$baseUploads || !$fullPath || strpos($fullPath, $baseUploads) !== 0 || !is_file($fullPath) || !is_readable($fullPath)) {
    http_response_code(404);
    die("El archivo físico no está disponible.");
}

// Determinar MIME real del archivo
$mime = 'application/octet-stream';
if (function_exists('finfo_open')) {
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $detected = @finfo_file($finfo, $fullPath);
        @finfo_close($finfo);
        if ($detected) $mime = $detected;
    }
}

// Registrar acceso en audit_log (ISO 27001 A.8.15)
try {
    audit_log($pdo, 'DOCUMENTO_DESCARGADO', $entidad, $doc_id, null, [
        'owner_id'       => (int)($doc['owner_id'] ?? 0),
        'nombre_archivo' => $doc['nombre_archivo'] ?? basename($fullPath),
        'tipo_documento' => $doc['tipo_documento'] ?? ''
    ]);
} catch (Throwable $e) {}

// Nombre limpio para Content-Disposition
$downloadName = preg_replace('/[^a-zA-Z0-9._\-\s()áéíóúÁÉÍÓÚñÑ]/u', '_', (string)($doc['nombre_archivo'] ?: basename($fullPath)));
if ($downloadName === '') $downloadName = 'documento_' . $doc_id;
$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
if ($ext !== '' && strtolower(pathinfo($downloadName, PATHINFO_EXTENSION)) !== $ext) {
    $downloadName .= '.' . $ext;
}

// Solo permitir inline para PDF e imágenes seguras (nunca HTML/SVG/JS para evitar XSS)
$safeInlineMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];
$disposition = ($inline && in_array($mime, $safeInlineMimes, true)) ? 'inline' : 'attachment';

if (ob_get_level()) {
    @ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($downloadName) . '"');
header('Content-Length: ' . filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($fullPath);
exit();
