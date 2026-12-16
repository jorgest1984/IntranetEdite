<?php
// api_sync_moodle_times.php
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/moodle_db.php';

header('Content-Type: application/json; charset=utf-8');

// 1. Verificar permisos
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_PRACTICAS])) {
    echo json_encode(['success' => false, 'error' => 'Permisos insuficientes para realizar esta operación.']);
    exit();
}

// 2. Verificar CSRF token (o petición AJAX same-origin autenticada del mismo host)
$csrf_token = $_GET['csrf_token'] ?? ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
$csrf_ok = (!empty($csrf_token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $csrf_token));
if (!$csrf_ok) {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $refHost = strtolower((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST));
    $origHost = strtolower((string)parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST));
    $hostNoPort = explode(':', $host)[0];
    $sameOrigin = ($hostNoPort !== '' && ($refHost === $hostNoPort || $origHost === $hostNoPort));
    if (!$sameOrigin) {
        echo json_encode(['success' => false, 'error' => 'Petición no autorizada: Token CSRF no válido. Recarga la página e inténtalo de nuevo.']);
        exit();
    }
}

$af_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$af_id) {
    echo json_encode(['success' => false, 'error' => 'Identificador de acción formativa inválido.']);
    exit();
}

try {
    // 3. Obtener la Acción Formativa, su correspondiente id_plataforma (ID del curso en Moodle) y la duración en horas
    $stmt = $pdo->prepare("SELECT af.*, c.moodle_id as curso_moodle_id 
                           FROM acciones_formativas af 
                           LEFT JOIN cursos c ON af.curso_id = c.id 
                           WHERE af.id = ?");
    $stmt->execute([$af_id]);
    $af = $stmt->fetch();

    if (!$af) {
        echo json_encode(['success' => false, 'error' => 'No se encontró la acción formativa especificada.']);
        exit();
    }

    $courseMoodleId = !empty($af['curso_moodle_id']) ? (int)$af['curso_moodle_id'] : 0;
    if (!$courseMoodleId && !empty($af['id_plataforma'])) {
        $courseMoodleId = (int)$af['id_plataforma'];
    }

    if (!$courseMoodleId) {
        // Buscar en los grupos vinculados por id_plataforma o codigo_plat
        $stmtG = $pdo->prepare("SELECT id_plataforma, codigo_plat FROM grupos WHERE accion_id = ? AND ((id_plataforma IS NOT NULL AND id_plataforma > 0) OR (codigo_plat IS NOT NULL AND codigo_plat != '')) ORDER BY id ASC LIMIT 1");
        $stmtG->execute([$af_id]);
        $gRow = $stmtG->fetch();
        if ($gRow) {
            $courseMoodleId = (int)($gRow['id_plataforma'] ?: $gRow['codigo_plat']);
        }
    }

    if (!$courseMoodleId && !empty($af['abreviatura'])) {
        require_once 'includes/moodle_db.php';
        $moodleDbTmp = new MoodleDB();
        $foundId = $moodleDbTmp->findCourseId($af['abreviatura']);
        if ($foundId) {
            $courseMoodleId = (int)$foundId;
        }
    }

    if (!$courseMoodleId) {
        echo json_encode([
            'success' => false, 
            'error' => 'Esta acción formativa no está vinculada a ningún curso de Moodle (id_plataforma vacío).'
        ]);
        exit();
    }

    // Auto-corregir id_plataforma en la Intranet para que no vuelva a fallar
    $pdo->prepare("UPDATE acciones_formativas SET id_plataforma = ? WHERE id = ?")->execute([$courseMoodleId, $af_id]);
    if (!empty($af['curso_id'])) {
        $pdo->prepare("UPDATE cursos SET moodle_id = ? WHERE id = ?")->execute([$courseMoodleId, (int)$af['curso_id']]);
    }

    $grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;

    // 4. Obtener los alumnos matriculados en la Acción Formativa (o grupo específico si se proporcionó grupo_id)
    // que posean un moodle_user_id válido.
    // 4. Obtener todos los alumnos matriculados en la Acción Formativa (o grupo específico si se proporcionó grupo_id)
    $sqlAlumnos = "SELECT DISTINCT a.id as alumno_id, a.moodle_user_id, a.email, a.plat_usuario, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido, m.id as matricula_id, m.estado as matricula_estado, m.fecha_abandono 
                   FROM matriculas m 
                   JOIN alumnos a ON m.alumno_id = a.id 
                   JOIN grupos g ON m.grupo_id = g.id 
                   WHERE g.accion_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')";
    $paramsAl = [$af_id];
    if ($grupo_id > 0) {
        $sqlAlumnos .= " AND m.grupo_id = ?";
        $paramsAl[] = $grupo_id;
    }
    $stmtAlumnos = $pdo->prepare($sqlAlumnos);
    $stmtAlumnos->execute($paramsAl);
    $alumnos = $stmtAlumnos->fetchAll();

    if (empty($alumnos)) {
        echo json_encode([
            'success' => true,
            'count' => 0,
            'message' => 'No se encontraron alumnos matriculados en esta acción formativa.'
        ]);
        exit();
    }

    require_once 'includes/moodle_api.php';
    $moodleApi = new MoodleAPI($pdo);

    // Mapeo de moodle_user_id a la matricula_id local para poder guardar los datos
    $moodleUserIds = [];
    $matriculaMap = [];
    $matriculaAbandonoMap = [];
    foreach ($alumnos as $al) {
        $muid = (int)($al['moodle_user_id'] ?? 0);
        
        // Auto-resolver moodle_user_id si falta en la Intranet
        if (!$muid && $moodleApi->isConfigured()) {
            $cleanDni = !empty($al['dni']) ? strtolower(trim(str_replace([' ', '-', '.'], '', $al['dni']))) : '';
            $username = !empty($al['plat_usuario']) ? $al['plat_usuario'] : (!empty($cleanDni) ? $cleanDni : strtolower(explode('@', $al['email'])[0]));
            $foundMUser = $moodleApi->findUserByAny($al['email'], $username, $cleanDni, $al['nombre'] . ' ' . $al['primer_apellido'] . ' ' . $al['segundo_apellido']);
            if (!empty($foundMUser['id'])) {
                $muid = (int)$foundMUser['id'];
                $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$muid, $al['alumno_id']]);
            }
        }

        if ($muid > 0) {
            $moodleUserIds[] = $muid;
            $matriculaMap[$muid] = (int)$al['matricula_id'];
            $estUp = strtoupper(trim((string)($al['matricula_estado'] ?? '')));
            $matriculaAbandonoMap[$muid] = (strpos($estUp, 'ABANDONO') !== false || strpos($estUp, 'BAJA') !== false || !empty($al['fecha_abandono']));
        }
    }

    if (empty($moodleUserIds)) {
        echo json_encode([
            'success' => true,
            'count' => 0,
            'message' => 'No se encontraron alumnos con ID de Moodle vinculados a esta acción formativa.'
        ]);
        exit();
    }

    // 5. Instanciar el conector Moodle y descargar estadísticas
    $moodleDb = new MoodleDB();
    $stats = $moodleDb->fetchStudentStats($courseMoodleId, $moodleUserIds);
    $simulated = !$moodleDb->isConnected();

    // 6. Actualizar las matrículas locales con los datos de Moodle
    $updateStmt = $pdo->prepare("UPDATE matriculas SET 
                                    moodle_first_access = ?, 
                                    moodle_last_access = ?, 
                                    moodle_connected_time = GREATEST(COALESCE(moodle_connected_time, 0), ?), 
                                    moodle_progress = ?, 
                                    moodle_m1_completed = ?,
                                    moodle_m2_completed = ?,
                                    moodle_m3_completed = ?,
                                    moodle_e1_completed = ?,
                                    moodle_e2_completed = ?,
                                    moodle_e3_completed = ?,
                                    moodle_e1_grade = ?,
                                    moodle_e2_grade = ?,
                                    moodle_e3_grade = ?,
                                    moodle_final_grade = ?,
                                    moodle_aptitud = ?,
                                    moodle_last_sync = NOW() 
                                 WHERE id = ?");

    $updatedCount = 0;
    $courseDuration = (int)$af['duracion'] > 0 ? (int)$af['duracion'] : 60; // Duración en horas (default 60)

    // Detectar si el usuario ha indicado en la Intranet (Ajustes o Título) que M1 y M2 van juntos
    $ajustesTexto = strtoupper(($af['titulo'] ?? '') . ' ' . ($af['contenidos'] ?? '') . ' ' . ($af['contenidos_breves'] ?? '') . ' ' . ($af['objetivos'] ?? ''));
    $ajustesClean = str_replace([' ', '-', '_', '.', ',', '/'], '', $ajustesTexto);
    $m1m2_agrupados = (strpos($ajustesClean, 'M1M2') !== false || strpos($ajustesClean, 'M1YM2') !== false || strpos($ajustesClean, 'IGUALDAD') !== false);

    foreach ($stats as $moodleUserId => $data) {
        if (isset($matriculaMap[$moodleUserId])) {
            $matriculaId = $matriculaMap[$moodleUserId];
            
            // Si la matrícula figura como Abandono/Baja, siempre es NO APTO
            if (!empty($matriculaAbandonoMap[$moodleUserId])) {
                $data['aptitud'] = 'NO APTO';
            }

            // Regla especial solicitada por el usuario: si M1 y M2 comparten bloque (ej. curso de Igualdad), marcar M2 automáticamente al marcar M1
            if ($m1m2_agrupados && $data['m1_completed'] === 1) {
                $data['m2_completed'] = 1;
            }

            // Calcular % curso basándose en la mejor combinación entre tiempo y avance real de Moodle
            $connectedSeconds = (int)$data['connected_seconds'];
            $connectedHours = $connectedSeconds / 3600;
            $timeProgress = min(100, max(0, round(($connectedHours / $courseDuration) * 100)));
            $progressPercent = max((float)$data['progress'], $timeProgress);

            $updateStmt->execute([
                $data['first_access'],
                $data['last_access'],
                $connectedSeconds,
                $progressPercent,
                (int)$data['m1_completed'],
                (int)$data['m2_completed'],
                (int)$data['m3_completed'],
                (int)$data['e1_completed'],
                (int)$data['e2_completed'],
                (int)$data['e3_completed'],
                $data['e1_grade'],
                $data['e2_grade'],
                $data['e3_grade'],
                $data['final_grade'],
                $data['aptitud'],
                $matriculaId
            ]);
            $updatedCount++;
        }
    }

    echo json_encode([
        'success' => true,
        'simulated' => $simulated,
        'count' => $updatedCount,
        'message' => "Sincronización finalizada correctamente. Alumnos actualizados: $updatedCount." . ($simulated ? " (Modo Simulación)" : ""),
        'error_detail' => $simulated ? $moodleDb->getError() : ''
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => 'Ocurrió un error al procesar la sincronización: ' . $e->getMessage()
    ]);
}
?>
