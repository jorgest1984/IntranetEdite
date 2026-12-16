<?php
// api_eliminar_tutoria.php - Eliminar un registro de tutoría/llamada/WhatsApp/email
header('Content-Type: application/json; charset=utf-8');
require_once 'includes/config.php';
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR])) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'No autorizado']);
    exit();
}

$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody, true);
if (!is_array($input)) {
    $input = $_POST;
}

$tutoria_id = intval($input['tutoria_id'] ?? 0);
$grupo_id = intval($input['grupo_id'] ?? 0);

if (!$tutoria_id) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'Identificador de registro inválido.']);
    exit();
}

try {
    $stmt = $pdo->prepare("SELECT id, alumno_id, curso_id, usuario_id, motivo, forma FROM tutorias_seguimiento WHERE id = ? LIMIT 1");
    $stmt->execute([$tutoria_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo json_encode(['success' => false, 'status' => 'error', 'error' => 'El registro no existe o ya fue eliminado.']);
        exit();
    }

    $currentUserId = (int)($_SESSION['user_id'] ?? 0);
    $isAdmin = has_permission([ROLE_ADMIN]);
    $isOwner = ((int)($row['usuario_id'] ?? 0) === $currentUserId && $currentUserId > 0);

    if (!$isAdmin && !$isOwner) {
        echo json_encode([
            'success' => false,
            'status' => 'error',
            'error' => 'Solo puedes borrar las llamadas o contactos que hayas creado tú.'
        ]);
        exit();
    }

    $pdo->beginTransaction();

    $stmtDel = $pdo->prepare("DELETE FROM tutorias_seguimiento WHERE id = ?");
    $stmtDel->execute([$tutoria_id]);

    // Mapear motivo a etapa de seguimiento
    $motivo = trim($row['motivo'] ?? '');
    $etapaMap = [
        'Bienvenida'     => 'inicio',
        'Mitad de curso' => 'mitad',
        '7 días fin'     => '7dias',
        'Cierre'         => 'cierre'
    ];
    $etapa = $etapaMap[$motivo] ?? '';
    $stageReverted = '';
    $matriculaId = 0;

    if ($grupo_id > 0) {
        $stmtMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
        $stmtMat->execute([(int)$row['alumno_id'], $grupo_id]);
        $matriculaId = (int)$stmtMat->fetchColumn();
    }

    if ($etapa !== '') {
        // Comprobar si quedan otros registros de la misma etapa para este alumno y curso/grupo
        $courseIds = [(int)$row['curso_id']];
        if ($grupo_id > 0) {
            $stmtG = $pdo->prepare("SELECT accion_id, curso_id FROM grupos WHERE id = ? LIMIT 1");
            $stmtG->execute([$grupo_id]);
            if ($gRow = $stmtG->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($gRow['accion_id'])) $courseIds[] = (int)$gRow['accion_id'];
                if (!empty($gRow['curso_id'])) $courseIds[] = (int)$gRow['curso_id'];
            }
        }
        $courseIds = array_values(array_unique(array_filter($courseIds)));

        $remCount = 0;
        if (!empty($courseIds)) {
            $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
            $stmtRem = $pdo->prepare("SELECT COUNT(*) FROM tutorias_seguimiento WHERE alumno_id = ? AND motivo = ? AND curso_id IN ($placeholders)");
            $stmtRem->execute(array_merge([(int)$row['alumno_id'], $motivo], $courseIds));
            $remCount = (int)$stmtRem->fetchColumn();
        }

        if ($remCount === 0) {
            $col = 'llamada_' . $etapa;
            if ($matriculaId > 0) {
                $pdo->prepare("UPDATE matriculas SET {$col} = 0 WHERE id = ?")->execute([$matriculaId]);
                $stageReverted = $etapa;
            } elseif (!empty($courseIds)) {
                $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
                $pdo->prepare("UPDATE matriculas m JOIN grupos g ON m.grupo_id = g.id SET m.{$col} = 0 WHERE m.alumno_id = ? AND (g.accion_id IN ($placeholders) OR g.curso_id IN ($placeholders))")
                    ->execute(array_merge([(int)$row['alumno_id']], $courseIds, $courseIds));
                $stageReverted = $etapa;
            }
        }
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'status' => 'ok',
        'tutoria_id' => $tutoria_id,
        'matricula_id' => $matriculaId,
        'stage_reverted' => $stageReverted,
        'message' => 'Registro eliminado correctamente.'
    ]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'status' => 'error', 'error' => $e->getMessage()]);
}
