<?php
// editar_documento.php
require_once 'includes/auth.php';
require_once 'includes/config.php';

$nombreSesion = mb_strtolower(trim((string)($_SESSION['nombre_completo'] ?? '')), 'UTF-8');
$esEvaAlvarez = (strpos($nombreSesion, 'eva') !== false && (strpos($nombreSesion, 'alvarez') !== false || strpos($nombreSesion, 'álvarez') !== false));

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS]) && !$esEvaAlvarez) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit();
}

if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    http_response_code(403);
    die("Error: Token CSRF no válido o expirado.");
}

$doc_id    = isset($_POST['doc_id'])       ? (int)$_POST['doc_id']  : 0;
$alumno_id = isset($_POST['alumno_id'])    ? (int)$_POST['alumno_id'] : 0;
$tipo_doc  = $_POST['tipo_documento']      ?? 'General';
$accion_id = isset($_POST['accion_id']) && $_POST['accion_id'] !== '' ? (int)$_POST['accion_id'] : null;
if ($accion_id <= 0) {
    $accion_id = null;
}

if ($doc_id <= 0 || $alumno_id <= 0) {
    die("Error: parámetros no válidos.");
}

// Verificar que el documento pertenece al alumno
$stmtCheck = $pdo->prepare("SELECT id, nombre_archivo, ruta_archivo, tipo_documento, accion_id FROM documentos_alumno WHERE id = ? AND alumno_id = ?");
$stmtCheck->execute([$doc_id, $alumno_id]);
$docActual = $stmtCheck->fetch(PDO::FETCH_ASSOC);
if (!$docActual) {
    die("Error: Documento no encontrado o no pertenece a este alumno.");
}

// Comprobar si ya existe OTRO documento del mismo tipo+destino para evitar colisión
if ($accion_id) {
    $stmtDup = $pdo->prepare("SELECT id FROM documentos_alumno WHERE alumno_id = ? AND tipo_documento = ? AND accion_id = ? AND id != ?");
    $stmtDup->execute([$alumno_id, $tipo_doc, $accion_id, $doc_id]);
} else {
    $stmtDup = $pdo->prepare("SELECT id FROM documentos_alumno WHERE alumno_id = ? AND tipo_documento = ? AND accion_id IS NULL AND id != ?");
    $stmtDup->execute([$alumno_id, $tipo_doc, $doc_id]);
}
if ($stmtDup->fetch()) {
    // Hay un duplicado: avisar al usuario
    header("Location: ficha_alumno.php?id=$alumno_id&tab=documentacion&edit_error=dup");
    exit();
}

$nuevoNombre = trim((string)($_POST['nombre_archivo'] ?? ''));
if ($nuevoNombre === '') {
    $nuevoNombre = $docActual['nombre_archivo'];
}
$nuevaRuta = $docActual['ruta_archivo'];

// Reemplazo opcional de archivo físico
if (isset($_FILES['nuevo_archivo']) && $_FILES['nuevo_archivo']['error'] === UPLOAD_ERR_OK) {
    $allowedExt = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];
    $origName = basename($_FILES['nuevo_archivo']['name']);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (in_array($ext, $allowedExt, true)) {
        $uploadDir = 'uploads/documentos_alumnos/';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0777, true);
        }
        $safeBase = preg_replace('/[^a-zA-Z0-9_\.\-]/', '_', $origName);
        $targetRel = $uploadDir . $alumno_id . '_' . time() . '_' . $safeBase;
        if (move_uploaded_file($_FILES['nuevo_archivo']['tmp_name'], $targetRel)) {
            $nuevaRuta = $targetRel;
            if (trim((string)($_POST['nombre_archivo'] ?? '')) === '' || $nuevoNombre === $docActual['nombre_archivo']) {
                $nuevoNombre = $origName;
            }
            // Eliminar archivo anterior si ya no lo usa otro registro
            $oldRuta = trim((string)($docActual['ruta_archivo'] ?? ''));
            if ($oldRuta !== '' && $oldRuta !== $nuevaRuta) {
                $stmtRef = $pdo->prepare("SELECT COUNT(*) FROM documentos_alumno WHERE ruta_archivo = ? AND id != ?");
                $stmtRef->execute([$oldRuta, $doc_id]);
                if ((int)$stmtRef->fetchColumn() === 0) {
                    $baseUploads = realpath(__DIR__ . '/uploads');
                    $fullOld = realpath(__DIR__ . '/' . ltrim($oldRuta, '/\\'));
                    if ($baseUploads && $fullOld && strpos($fullOld, $baseUploads) === 0 && is_file($fullOld)) {
                        @unlink($fullOld);
                    }
                }
            }
        }
    }
}

// Actualizar
$stmtUpdate = $pdo->prepare("UPDATE documentos_alumno SET nombre_archivo = ?, ruta_archivo = ?, tipo_documento = ?, accion_id = ? WHERE id = ? AND alumno_id = ?");
$stmtUpdate->execute([$nuevoNombre, $nuevaRuta, $tipo_doc, $accion_id, $doc_id, $alumno_id]);

audit_log($pdo, 'EDICION_DOC', 'documentos_alumno', $doc_id, [
    'nombre_archivo' => $docActual['nombre_archivo'],
    'tipo' => $docActual['tipo_documento'],
    'accion_id' => $docActual['accion_id']
], [
    'nombre_archivo' => $nuevoNombre,
    'tipo' => $tipo_doc,
    'accion_id' => $accion_id
]);

header("Location: ficha_alumno.php?id=$alumno_id&tab=documentacion&edit_success=1");
exit();
