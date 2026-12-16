<?php
// api_registrar_tutoria_rapida.php - Registrar rápidamente una llamada o WhatsApp desde la lista de alumnos
header('Content-Type: application/json; charset=utf-8');
require_once 'includes/config.php';
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR])) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'No autorizado']);
    exit();
}

// Aceptar tanto JSON en cuerpo como parámetros $_POST
$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody, true);
if (!is_array($input)) {
    $input = $_POST;
}

$alumno_id = intval($input['alumno_id'] ?? 0);
$matricula_id = intval($input['matricula_id'] ?? 0);
$grupo_id = intval($input['grupo_id'] ?? 0);
$accion_id = intval($input['accion_id'] ?? ($input['curso_id'] ?? 0));
$forma = trim($input['forma'] ?? 'WhatsApp');
$asunto = trim($input['asunto'] ?? 'Seguimiento');
$notas = trim($input['notas'] ?? '');
$etapa = strtolower(trim($input['etapa'] ?? 'general')); // inicio, mitad, 7dias, cierre, general

// Si tenemos matricula_id pero falta alumno_id o grupo_id
if ($matricula_id && (!$alumno_id || !$grupo_id)) {
    $stmtM = $pdo->prepare("SELECT alumno_id, grupo_id FROM matriculas WHERE id = ?");
    $stmtM->execute([$matricula_id]);
    $matData = $stmtM->fetch(PDO::FETCH_ASSOC);
    if ($matData) {
        if (!$alumno_id) $alumno_id = (int)$matData['alumno_id'];
        if (!$grupo_id) $grupo_id = (int)$matData['grupo_id'];
    }
}

if (!$alumno_id || !$grupo_id) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'Faltan parámetros de alumno o grupo.']);
    exit();
}

// Obtener info del grupo y accion formativa si falta
if (!$accion_id) {
    $stmtG = $pdo->prepare("SELECT accion_id, curso_id FROM grupos WHERE id = ?");
    $stmtG->execute([$grupo_id]);
    $gData = $stmtG->fetch(PDO::FETCH_ASSOC);
    $accion_id = (int)($gData['accion_id'] ?? 0) ?: (int)($gData['curso_id'] ?? 0);
}

// Obtener empresa del alumno
$empresaNombre = '';
$stmtEmp = $pdo->prepare("
    SELECT COALESCE(e.nombre, a.empresa_razon_social, '') as emp_nombre
    FROM alumnos a
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
    WHERE a.id = ?
");
$stmtEmp->execute([$alumno_id]);
$empresaNombre = $stmtEmp->fetchColumn() ?: '';

$fecha_raw = trim($input['fecha'] ?? '');
$hora_raw = trim($input['hora'] ?? '');

$fecha = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_raw)) ? $fecha_raw : date('Y-m-d');
if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hora_raw)) {
    $hora = (strlen($hora_raw) === 5) ? ($hora_raw . ':00') : $hora_raw;
} else {
    $hora = date('H:i:s');
}
$usuario_id = $_SESSION['user_id'] ?? 1;

$motivo = 'Seguimiento';
if ($etapa === 'inicio') $motivo = 'Bienvenida';
elseif ($etapa === 'mitad') $motivo = 'Mitad de curso';
elseif ($etapa === '7dias') $motivo = '7 días fin';
elseif ($etapa === 'cierre') $motivo = 'Cierre';

try {
    $stmtIns = $pdo->prepare("
        INSERT INTO tutorias_seguimiento 
        (empresa, alumno_id, curso_id, usuario_id, fecha, hora, forma, asunto, notas, motivo, quien_contacta, resultado, observaciones_internas)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Tutor', 'Realizada', ?)
    ");
    $stmtIns->execute([$empresaNombre, $alumno_id, $accion_id, $usuario_id, $fecha, $hora, $forma, $asunto, $notas, $motivo, $notas]);
    $tutoria_id = $pdo->lastInsertId();

    // Actualizar matrícula si corresponde a una de las 4 etapas
    if (in_array($etapa, ['inicio', 'mitad', '7dias', 'cierre'])) {
        $col = 'llamada_' . $etapa;
        if ($matricula_id) {
            $pdo->prepare("UPDATE matriculas SET {$col} = 1 WHERE id = ?")->execute([$matricula_id]);
        } else {
            $pdo->prepare("UPDATE matriculas SET {$col} = 1 WHERE alumno_id = ? AND grupo_id = ?")->execute([$alumno_id, $grupo_id]);
        }
    }

    echo json_encode([
        'success' => true,
        'status' => 'ok',
        'tutoria_id' => $tutoria_id,
        'alumno_id' => $alumno_id,
        'matricula_id' => $matricula_id,
        'etapa' => $etapa,
        'fecha_display' => date('d/m/Y', strtotime($fecha)),
        'hora_display' => substr($hora, 0, 5),
        'message' => "Tutoría por {$forma} registrada correctamente."
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => $e->getMessage()]);
}
