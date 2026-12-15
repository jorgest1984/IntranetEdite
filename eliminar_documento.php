<?php
// eliminar_documento.php - Eliminación controlada de documentos subidos por error en la ficha del alumno
require_once 'includes/auth.php';
require_once 'includes/config.php';

$nombreSesion = mb_strtolower(trim((string)($_SESSION['nombre_completo'] ?? '')), 'UTF-8');
$esEvaAlvarez = (strpos($nombreSesion, 'eva') !== false && (strpos($nombreSesion, 'alvarez') !== false || strpos($nombreSesion, 'álvarez') !== false));

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_JEFE_COMERCIAL]) && !$esEvaAlvarez) {
    http_response_code(403);
    die("Acceso denegado: no tienes permisos para eliminar documentos.");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit();
}

if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    http_response_code(403);
    die("Error: Token CSRF no válido o expirado.");
}

$doc_id    = isset($_POST['doc_id']) ? (int)$_POST['doc_id'] : 0;
$alumno_id = isset($_POST['alumno_id']) ? (int)$_POST['alumno_id'] : 0;

if ($doc_id <= 0 || $alumno_id <= 0) {
    die("Error: parámetros no válidos.");
}

// Verificar que el documento pertenece al alumno y recuperar sus datos para auditoría y borrado físico
$stmt = $pdo->prepare("SELECT id, alumno_id, nombre_archivo, ruta_archivo, tipo_documento, accion_id FROM documentos_alumno WHERE id = ? AND alumno_id = ?");
$stmt->execute([$doc_id, $alumno_id]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    header("Location: ficha_alumno.php?id=$alumno_id&tab=documentacion&delete_error=notfound");
    exit();
}

// Eliminar registro en BD
$stmtDel = $pdo->prepare("DELETE FROM documentos_alumno WHERE id = ? AND alumno_id = ?");
$stmtDel->execute([$doc_id, $alumno_id]);

// Borrar archivo físico en disco solo si está dentro de uploads/ y no es referenciado por otro documento
$ruta = trim((string)($doc['ruta_archivo'] ?? ''));
if ($ruta !== '') {
    $stmtRef = $pdo->prepare("SELECT COUNT(*) FROM documentos_alumno WHERE ruta_archivo = ?");
    $stmtRef->execute([$ruta]);
    $refs = (int)$stmtRef->fetchColumn();

    if ($refs === 0) {
        $baseUploads = realpath(__DIR__ . '/uploads');
        $fullPath = realpath(__DIR__ . '/' . ltrim($ruta, '/\\'));
        if ($baseUploads && $fullPath && strpos($fullPath, $baseUploads) === 0 && is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}

audit_log($pdo, 'ELIMINACION_DOC', 'documentos_alumno', $doc_id, [
    'alumno_id' => $alumno_id,
    'nombre_archivo' => $doc['nombre_archivo'],
    'tipo_documento' => $doc['tipo_documento'],
    'accion_id' => $doc['accion_id']
], null);

header("Location: ficha_alumno.php?id=$alumno_id&tab=documentacion&delete_success=1");
exit();
