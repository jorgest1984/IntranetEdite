<?php
// api/ver_documento_profesor.php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';

$doc_id = $_GET['id'] ?? null;

if (!$doc_id) {
    die("ID de documento no especificado.");
}

try {
    $stmt = $pdo->prepare("SELECT usuario_id, nombre_archivo, archivo_contenido, mime_type FROM profesorado_documentos WHERE id = ?");
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch();

    if (!$doc || !$doc['archivo_contenido']) {
        http_response_code(404);
        die("Documento no encontrado o sin contenido.");
    }

    // Solo Admin, Coordinación o el propio trabajador pueden ver este documento
    if (!has_permission([ROLE_ADMIN, ROLE_COORD]) && (int)$doc['usuario_id'] !== (int)($_SESSION['user_id'] ?? 0)) {
        require_permission([ROLE_ADMIN, ROLE_COORD]);
    }

    // Limpiar cualquier salida previa
    if (ob_get_length()) ob_end_clean();

    // Servir el archivo decodificando el Base64
    $contenido_binario = base64_decode($doc['archivo_contenido']);
    $safeFilename = preg_replace('/[^a-zA-Z0-9._\- ]/', '_', $doc['nombre_archivo']);
    
    header("X-Content-Type-Options: nosniff");
    header("Content-Type: " . ($doc['mime_type'] ?: 'application/octet-stream'));
    header("Content-Disposition: inline; filename=\"" . $safeFilename . "\"");
    header("Content-Length: " . strlen($contenido_binario));
    
    echo $contenido_binario;
    exit();

} catch (Exception $e) {
    die("Error al recuperar el documento: " . $e->getMessage());
}
