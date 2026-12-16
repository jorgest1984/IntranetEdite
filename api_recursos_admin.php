<?php
// api_recursos_admin.php - API exclusiva para Administrador: Checklist de cursos y repositorio PDF/SCORM
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!can_access_recursos_admin()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Acceso denegado. No tienes permisos para el repositorio de recursos.']);
    exit();
}

// Auto-creación idempotente de tablas
function ensure_recursos_admin_tables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_cursos_recursos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            codigo VARCHAR(80) NULL,
            titulo VARCHAR(255) NOT NULL,
            curso_id INT NULL,
            moodle_id INT NULL,
            montado_moodle TINYINT(1) NOT NULL DEFAULT 0,
            tiene_pdf TINYINT(1) NOT NULL DEFAULT 0,
            tiene_scorm TINYINT(1) NOT NULL DEFAULT 0,
            notas TEXT NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_curso_id (curso_id),
            KEY idx_moodle_id (moodle_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_recursos_archivos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            curso_recurso_id INT NOT NULL,
            tipo ENUM('PDF','SCORM','OTRO') NOT NULL DEFAULT 'PDF',
            titulo VARCHAR(255) NOT NULL,
            nombre_archivo VARCHAR(255) NOT NULL,
            ruta_archivo VARCHAR(500) NOT NULL,
            tamano_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            subido_por INT NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_curso_recurso (curso_recurso_id),
            CONSTRAINT fk_admin_rec_curso FOREIGN KEY (curso_recurso_id) REFERENCES admin_cursos_recursos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function sync_admin_cursos_from_db(PDO $pdo): array {
    $added = 0;
    $updated = 0;

    // 1. Importar desde tabla cursos (Moodle)
    $cursos = $pdo->query("SELECT id, moodle_id, nombre_corto, nombre_largo FROM cursos ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cursos as $c) {
        $cid = (int)$c['id'];
        $mid = (int)($c['moodle_id'] ?? 0);
        $cod = trim((string)($c['nombre_corto'] ?? ''));
        $tit = trim((string)($c['nombre_largo'] ?? $cod));
        if ($tit === '') continue;

        $st = $pdo->prepare("SELECT id, moodle_id, montado_moodle FROM admin_cursos_recursos WHERE curso_id = ? OR (? > 0 AND moodle_id = ?) LIMIT 1");
        $st->execute([$cid, $mid, $mid]);
        $ex = $st->fetch(PDO::FETCH_ASSOC);

        if ($ex) {
            if ($mid > 0 && ((int)$ex['moodle_id'] !== $mid || (int)$ex['montado_moodle'] === 0)) {
                $pdo->prepare("UPDATE admin_cursos_recursos SET moodle_id = ?, montado_moodle = 1 WHERE id = ?")
                    ->execute([$mid, (int)$ex['id']]);
                $updated++;
            }
        } else {
            $pdo->prepare("INSERT INTO admin_cursos_recursos (codigo, titulo, curso_id, moodle_id, montado_moodle) VALUES (?, ?, ?, ?, ?)")
                ->execute([$cod ?: null, $tit, $cid, $mid > 0 ? $mid : null, $mid > 0 ? 1 : 0]);
            $added++;
        }
    }

    // 2. Importar Acciones Formativas que no estén ya vinculadas a un curso existente
    $afs = $pdo->query("SELECT id, abreviatura, titulo, curso_id, id_plataforma FROM acciones_formativas ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($afs as $af) {
        $cid = (int)($af['curso_id'] ?? 0);
        $mid = is_numeric($af['id_plataforma'] ?? '') ? (int)$af['id_plataforma'] : 0;
        $cod = trim((string)($af['abreviatura'] ?? ''));
        $tit = trim((string)($af['titulo'] ?? ''));
        if ($tit === '') continue;

        $st = $pdo->prepare("
            SELECT id FROM admin_cursos_recursos
            WHERE (? > 0 AND curso_id = ?)
               OR (? > 0 AND moodle_id = ?)
               OR LOWER(TRIM(titulo)) = LOWER(?)
            LIMIT 1
        ");
        $st->execute([$cid, $cid, $mid, $mid, $tit]);
        if (!$st->fetchColumn()) {
            $pdo->prepare("INSERT INTO admin_cursos_recursos (codigo, titulo, curso_id, moodle_id, montado_moodle) VALUES (?, ?, ?, ?, ?)")
                ->execute([$cod ?: null, $tit, $cid > 0 ? $cid : null, $mid > 0 ? $mid : null, $mid > 0 ? 1 : 0]);
            $added++;
        }
    }

    return ['added' => $added, 'updated' => $updated];
}

ensure_recursos_admin_tables($pdo);

$action = $_REQUEST['action'] ?? '';

// Descarga / visualización protegida de archivo (GET)
if ($action === 'download' || $action === 'view') {
    $fileId = (int)($_GET['file_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM admin_recursos_archivos WHERE id = ? LIMIT 1");
    $st->execute([$fileId]);
    $file = $st->fetch(PDO::FETCH_ASSOC);
    if (!$file) {
        http_response_code(404);
        die("Archivo no encontrado.");
    }
    $fullPath = __DIR__ . '/' . ltrim($file['ruta_archivo'], '/');
    if (!is_file($fullPath)) {
        http_response_code(404);
        die("El archivo físico no existe en el servidor.");
    }

    $ext = strtolower(pathinfo($file['nombre_archivo'], PATHINFO_EXTENSION));
    $mime = 'application/octet-stream';
    if ($ext === 'pdf') $mime = 'application/pdf';
    elseif ($ext === 'zip') $mime = 'application/zip';

    $disp = ($action === 'view' && $ext === 'pdf') ? 'inline' : 'attachment';
    $safeName = preg_replace('/[^a-zA-Z0-9._\- ]/', '_', $file['nombre_archivo']);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . $disp . '; filename="' . $safeName . '"');
    header('Content-Length: ' . filesize($fullPath));
    readfile($fullPath);
    exit();
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($action === 'list_files') {
        $cursoRecId = (int)($_GET['curso_recurso_id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM admin_recursos_archivos WHERE curso_recurso_id = ? ORDER BY tipo ASC, creado_en DESC");
        $st->execute([$cursoRecId]);
        echo json_encode(['ok' => true, 'files' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        exit();
    }
    echo json_encode(['ok' => false, 'error' => 'Método no permitido.']);
    exit();
}

// Validar CSRF en todas las mutaciones POST
$csrf = $_POST['csrf_token'] ?? '';
if (empty($csrf) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Token CSRF inválido. Recarga la página.']);
    exit();
}

// Los usuarios no administradores (tutores / autorizados) solo pueden subir archivos (y ver/descargar por GET)
$isRecursosAdmin = has_permission([ROLE_ADMIN]);
if (!$isRecursosAdmin && $action !== 'upload_file') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Acceso denegado. Solo administradores pueden realizar esta acción.']);
    exit();
}

try {
    if ($action === 'sync_cursos') {
        $res = sync_admin_cursos_from_db($pdo);
        echo json_encode(['ok' => true, 'added' => $res['added'], 'updated' => $res['updated']]);
        exit();
    }

    if ($action === 'toggle_field') {
        $id = (int)($_POST['id'] ?? 0);
        $field = $_POST['field'] ?? '';
        $allowed = ['montado_moodle', 'tiene_pdf', 'tiene_scorm'];
        if ($id <= 0 || !in_array($field, $allowed, true)) {
            throw new Exception("Parámetros inválidos.");
        }
        $val = (int)($_POST['value'] ?? 0) ? 1 : 0;
        $pdo->prepare("UPDATE admin_cursos_recursos SET `$field` = ? WHERE id = ?")->execute([$val, $id]);
        echo json_encode(['ok' => true, 'id' => $id, 'field' => $field, 'value' => $val]);
        exit();
    }

    if ($action === 'save_notas') {
        $id = (int)($_POST['id'] ?? 0);
        $notas = trim((string)($_POST['notas'] ?? ''));
        if ($id <= 0) throw new Exception("ID inválido.");
        $pdo->prepare("UPDATE admin_cursos_recursos SET notas = ? WHERE id = ?")->execute([$notas !== '' ? $notas : null, $id]);
        echo json_encode(['ok' => true]);
        exit();
    }

    if ($action === 'add_curso') {
        $codigo = trim((string)($_POST['codigo'] ?? ''));
        $titulo = trim((string)($_POST['titulo'] ?? ''));
        $moodle_id = !empty($_POST['moodle_id']) ? (int)$_POST['moodle_id'] : null;
        $montado = isset($_POST['montado_moodle']) && $_POST['montado_moodle'] == '1' ? 1 : ($moodle_id ? 1 : 0);
        $tiene_pdf = isset($_POST['tiene_pdf']) && $_POST['tiene_pdf'] == '1' ? 1 : 0;
        $tiene_scorm = isset($_POST['tiene_scorm']) && $_POST['tiene_scorm'] == '1' ? 1 : 0;
        $notas = trim((string)($_POST['notas'] ?? ''));
        if ($titulo === '') throw new Exception("El título del curso es obligatorio.");

        $st = $pdo->prepare("INSERT INTO admin_cursos_recursos (codigo, titulo, moodle_id, montado_moodle, tiene_pdf, tiene_scorm, notas) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$codigo ?: null, $titulo, $moodle_id, $montado, $tiene_pdf, $tiene_scorm, $notas ?: null]);
        echo json_encode(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
        exit();
    }

    if ($action === 'delete_curso') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) throw new Exception("ID inválido.");
        // Eliminar archivos físicos asociados
        $stFiles = $pdo->prepare("SELECT ruta_archivo FROM admin_recursos_archivos WHERE curso_recurso_id = ?");
        $stFiles->execute([$id]);
        foreach ($stFiles->fetchAll(PDO::FETCH_COLUMN) as $rPath) {
            $full = __DIR__ . '/' . ltrim($rPath, '/');
            if (is_file($full)) @unlink($full);
        }
        $pdo->prepare("DELETE FROM admin_cursos_recursos WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true]);
        exit();
    }

    if ($action === 'upload_file') {
        $cursoRecId = (int)($_POST['curso_recurso_id'] ?? 0);
        $tipo = strtoupper(trim((string)($_POST['tipo'] ?? 'PDF')));
        if (!in_array($tipo, ['PDF', 'SCORM', 'OTRO'], true)) $tipo = 'OTRO';
        $tituloArchivo = trim((string)($_POST['titulo'] ?? ''));

        if ($cursoRecId <= 0) throw new Exception("Debes seleccionar un curso.");
        if (!isset($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            $code = $_FILES['archivo']['error'] ?? -1;
            throw new Exception("Error al subir el archivo (código $code). Verifica que no supere 128 MB.");
        }

        $file = $_FILES['archivo'];
        $origName = basename($file['name']);
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = ['pdf', 'zip', 'rar', '7z', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx'];
        if (!in_array($ext, $allowedExt, true)) {
            throw new Exception("Formato no permitido (.$ext). Usa PDF, ZIP (SCORM) o documentos de temario.");
        }

        // Auto-ajustar tipo si procede
        if ($ext === 'pdf' && empty($_POST['tipo'])) $tipo = 'PDF';
        if ($ext === 'zip' && empty($_POST['tipo'])) $tipo = 'SCORM';
        if ($tituloArchivo === '') $tituloArchivo = pathinfo($origName, PATHINFO_FILENAME);

        $baseDir = __DIR__ . '/uploads/recursos_admin';
        if (!is_dir($baseDir)) {
            mkdir($baseDir, 0755, true);
        }
        // Proteger carpeta contra acceso directo público
        $htaccess = $baseDir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Deny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n");
        }

        $courseDir = $baseDir . '/' . $cursoRecId;
        if (!is_dir($courseDir)) {
            mkdir($courseDir, 0755, true);
        }

        $safeBase = preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
        $storedName = time() . '_' . $safeBase;
        $targetAbs = $courseDir . '/' . $storedName;
        $targetRel = 'uploads/recursos_admin/' . $cursoRecId . '/' . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $targetAbs)) {
            throw new Exception("No se pudo guardar el archivo en el servidor.");
        }

        $size = (int)filesize($targetAbs);
        $stIns = $pdo->prepare("
            INSERT INTO admin_recursos_archivos (curso_recurso_id, tipo, titulo, nombre_archivo, ruta_archivo, tamano_bytes, subido_por)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stIns->execute([$cursoRecId, $tipo, $tituloArchivo, $origName, $targetRel, $size, (int)($_SESSION['user_id'] ?? 0)]);
        $newFileId = (int)$pdo->lastInsertId();

        // Marcar automáticamente tiene_pdf o tiene_scorm en el curso
        if ($tipo === 'PDF') {
            $pdo->prepare("UPDATE admin_cursos_recursos SET tiene_pdf = 1 WHERE id = ?")->execute([$cursoRecId]);
        } elseif ($tipo === 'SCORM') {
            $pdo->prepare("UPDATE admin_cursos_recursos SET tiene_scorm = 1 WHERE id = ?")->execute([$cursoRecId]);
        }

        echo json_encode([
            'ok' => true,
            'file' => [
                'id' => $newFileId,
                'curso_recurso_id' => $cursoRecId,
                'tipo' => $tipo,
                'titulo' => $tituloArchivo,
                'nombre_archivo' => $origName,
                'tamano_bytes' => $size
            ]
        ]);
        exit();
    }

    if ($action === 'delete_file') {
        $fileId = (int)($_POST['file_id'] ?? 0);
        if ($fileId <= 0) throw new Exception("ID de archivo inválido.");
        $st = $pdo->prepare("SELECT * FROM admin_recursos_archivos WHERE id = ? LIMIT 1");
        $st->execute([$fileId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new Exception("Archivo no encontrado.");

        $full = __DIR__ . '/' . ltrim($row['ruta_archivo'], '/');
        if (is_file($full)) @unlink($full);
        $pdo->prepare("DELETE FROM admin_recursos_archivos WHERE id = ?")->execute([$fileId]);
        echo json_encode(['ok' => true]);
        exit();
    }

    throw new Exception("Acción no reconocida.");
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
