<?php
// api_registrar_tutoria_masiva.php - Registro masivo de tutorías (Email, Plataforma, WhatsApp, Teléfono) para un grupo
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

$grupo_id = intval($input['grupo_id'] ?? 0);
$accion_id = intval($input['accion_id'] ?? 0);
$forma = trim($input['forma'] ?? 'Email');
$etapa = strtolower(trim($input['etapa'] ?? 'inicio')); // inicio, mitad, 7dias, cierre, general
$asunto = trim($input['asunto'] ?? 'Comunicación grupal');
$notas = trim($input['notas'] ?? '');
$modo = trim($input['modo'] ?? 'todos'); // todos, pendientes, seleccionados
$alumno_ids = is_array($input['alumno_ids'] ?? null) ? array_map('intval', $input['alumno_ids']) : [];

$fecha_raw = trim($input['fecha'] ?? '');
$hora_raw = trim($input['hora'] ?? '');
$fecha = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_raw)) ? $fecha_raw : date('Y-m-d');
if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hora_raw)) {
    $hora = (strlen($hora_raw) === 5) ? ($hora_raw . ':00') : $hora_raw;
} else {
    $hora = date('H:i:s');
}

if (!$grupo_id) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'Falta el grupo de destino.']);
    exit();
}

if (!$accion_id) {
    $stmtG = $pdo->prepare("SELECT accion_id, curso_id FROM grupos WHERE id = ? LIMIT 1");
    $stmtG->execute([$grupo_id]);
    $gRow = $stmtG->fetch(PDO::FETCH_ASSOC);
    $accion_id = (int)($gRow['accion_id'] ?? 0) ?: (int)($gRow['curso_id'] ?? 0);
}

$motivo = 'Seguimiento';
if ($etapa === 'inicio') $motivo = 'Bienvenida';
elseif ($etapa === 'mitad') $motivo = 'Mitad de curso';
elseif ($etapa === '7dias') $motivo = '7 días fin';
elseif ($etapa === 'cierre') $motivo = 'Cierre';

$usuario_id = (int)($_SESSION['user_id'] ?? 1);

try {
    // Obtener alumnos activos del grupo con su empresa
    $stmtAl = $pdo->prepare("
        SELECT m.id as matricula_id, m.alumno_id,
               m.llamada_inicio, m.llamada_mitad, m.llamada_7dias, m.llamada_cierre,
               COALESCE(e.nombre, a.empresa_razon_social, '') as empresa_nombre
        FROM matriculas m
        JOIN alumnos a ON m.alumno_id = a.id
        LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
        WHERE m.grupo_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')
    ");
    $stmtAl->execute([$grupo_id]);
    $alumnos = $stmtAl->fetchAll(PDO::FETCH_ASSOC);

    if (empty($alumnos)) {
        echo json_encode(['success' => false, 'status' => 'error', 'error' => 'No hay alumnos activos en este grupo.']);
        exit();
    }

    $targets = [];
    foreach ($alumnos as $al) {
        if ($modo === 'seleccionados') {
            if (!in_array((int)$al['alumno_id'], $alumno_ids, true)) continue;
        } elseif ($modo === 'pendientes' && in_array($etapa, ['inicio', 'mitad', '7dias', 'cierre'], true)) {
            $col = 'llamada_' . $etapa;
            if (!empty($al[$col])) continue;
        }
        $targets[] = $al;
    }

    if (empty($targets)) {
        echo json_encode(['success' => false, 'status' => 'error', 'error' => 'No hay alumnos que cumplan el criterio seleccionado.']);
        exit();
    }

    $pdo->beginTransaction();

    $stmtIns = $pdo->prepare("
        INSERT INTO tutorias_seguimiento 
        (empresa, alumno_id, curso_id, usuario_id, fecha, hora, forma, asunto, notas, motivo, quien_contacta, resultado, observaciones_internas)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Tutor', 'Realizada', ?)
    ");

    $updateStage = in_array($etapa, ['inicio', 'mitad', '7dias', 'cierre'], true);
    $stmtUpdMat = null;
    if ($updateStage) {
        $col = 'llamada_' . $etapa;
        $stmtUpdMat = $pdo->prepare("UPDATE matriculas SET {$col} = 1 WHERE id = ?");
    }

    $count = 0;
    foreach ($targets as $t) {
        $stmtIns->execute([
            $t['empresa_nombre'],
            (int)$t['alumno_id'],
            $accion_id,
            $usuario_id,
            $fecha,
            $hora,
            $forma,
            $asunto,
            $notas,
            $motivo,
            $notas
        ]);
        if ($stmtUpdMat) {
            $stmtUpdMat->execute([(int)$t['matricula_id']]);
        }
        $count++;
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'status' => 'ok',
        'registradas' => $count,
        'forma' => $forma,
        'message' => "Se han registrado {$count} actuaciones por {$forma} correctamente."
    ]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'status' => 'error', 'error' => $e->getMessage()]);
}
