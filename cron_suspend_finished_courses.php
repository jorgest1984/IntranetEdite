<?php
// cron_suspend_finished_courses.php
// Script autónomo programable vía cron/Plesk (o ejecutable por Admin vía web) para suspender
// matrículas de alumnos en grupos finalizados, evitando avisos de Moodle Analytics ("Estudiantes en riesgo")
// sin borrar calificaciones ni registros históricos.

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    require_once 'includes/auth.php';
    if (!has_permission([ROLE_ADMIN])) {
        die("Acceso no autorizado.");
    }
    header('Content-Type: text/plain; charset=utf-8');
} else {
    require_once __DIR__ . '/includes/config.php';
}

require_once __DIR__ . '/includes/moodle_api.php';
require_once __DIR__ . '/includes/moodle_db.php';

$dryRun = !$isCli && !empty($_GET['dry_run']);
$onlyGrupoId = (!$isCli && !empty($_GET['grupo_id'])) ? (int)$_GET['grupo_id'] : 0;

if ($isCli && !empty($argv)) {
    foreach ($argv as $arg) {
        if ($arg === '--dry-run') $dryRun = true;
        if (strpos($arg, '--grupo=') === 0) $onlyGrupoId = (int)substr($arg, 8);
    }
}

echo "=== INICIANDO SUSPENSIÓN DE ALUMNOS EN GRUPOS FINALIZADOS ===\n";
echo "Fecha actual: " . date('Y-m-d H:i:s') . ($dryRun ? " [MODO SIMULACIÓN / DRY-RUN]" : "") . "\n\n";

try {
    $moodle = new MoodleAPI($pdo);
    if (!$moodle->isConfigured()) {
        die("ERROR: Moodle no está configurado.\n");
    }

    // 1. Obtener todos los grupos finalizados (fecha_fin < hoy o situación finalizada/cerrada/cancelada)
    $sqlGrupos = "
        SELECT g.id as grupo_id, g.numero_grupo, g.fecha_fin, g.situacion,
               COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.id_plataforma, 0), NULLIF(g.codigo_plat, 0), 0) as raw_course_id,
               COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo, 'Sin título') as curso_titulo,
               af.num_accion
        FROM grupos g
        JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON af.curso_id = c.id
        WHERE (
                (g.fecha_fin IS NOT NULL AND g.fecha_fin < CURDATE())
                OR UPPER(COALESCE(g.situacion, '')) IN ('FINALIZADO', 'FINALIZADA', 'CERRADO', 'CERRADA', 'CANCELADO', 'CANCELADA', 'ANULADO', 'ANULADA')
              )
          AND COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.id_plataforma, 0), NULLIF(g.codigo_plat, 0), 0) > 0
    ";
    $paramsG = [];
    if ($onlyGrupoId > 0) {
        $sqlGrupos .= " AND g.id = ? ";
        $paramsG[] = $onlyGrupoId;
    }
    $sqlGrupos .= " ORDER BY g.fecha_fin DESC, g.id DESC";

    $stmt = $pdo->prepare($sqlGrupos);
    $stmt->execute($paramsG);
    $grupos_finalizados = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($grupos_finalizados)) {
        echo "No hay grupos finalizados con curso Moodle asociado para procesar.\n";
        exit;
    }

    // 2. Precargar alumnos que siguen ACTIVOS en algún grupo en curso o futuro del mismo curso Moodle
    //    para NO suspender nunca a un alumno que también esté matriculado en un grupo activo (ej. Grupo 2).
    $stmtActive = $pdo->query("
        SELECT m.alumno_id,
               COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.id_plataforma, 0), NULLIF(g.codigo_plat, 0), 0) as raw_course_id
        FROM matriculas m
        JOIN grupos g ON m.grupo_id = g.id
        JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON af.curso_id = c.id
        WHERE (g.fecha_fin IS NULL OR g.fecha_fin >= CURDATE())
          AND UPPER(COALESCE(g.situacion, '')) NOT IN ('FINALIZADO', 'FINALIZADA', 'CERRADO', 'CERRADA', 'CANCELADO', 'CANCELADA', 'ANULADO', 'ANULADA')
          AND UPPER(COALESCE(m.estado, '')) NOT IN ('BAJA', 'ABANDONO', 'CANCELADA')
          AND COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.id_plataforma, 0), NULLIF(g.codigo_plat, 0), 0) > 0
    ");
    $activeEnrolMap = []; // [resolvedCourseId][alumnoId] => true
    $courseIdCache = [];
    foreach ($stmtActive->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $rawCid = (int)$ar['raw_course_id'];
        if (!isset($courseIdCache[$rawCid])) {
            $courseIdCache[$rawCid] = (int)($moodle->findCourseId($rawCid) ?: $rawCid);
        }
        $resolvedCid = $courseIdCache[$rawCid];
        $activeEnrolMap[$resolvedCid][(int)$ar['alumno_id']] = true;
    }

    echo "Se han encontrado " . count($grupos_finalizados) . " grupos finalizados. Procesando...\n\n";

    $totalSuspended = 0;
    $totalAlready = 0;
    $totalSkippedActive = 0;

    foreach ($grupos_finalizados as $grupo) {
        $grupo_id = (int)$grupo['grupo_id'];
        $rawCid = (int)$grupo['raw_course_id'];
        if (!isset($courseIdCache[$rawCid])) {
            $courseIdCache[$rawCid] = (int)($moodle->findCourseId($rawCid) ?: $rawCid);
        }
        $course_id = $courseIdCache[$rawCid];
        $timeendTs = !empty($grupo['fecha_fin']) ? strtotime($grupo['fecha_fin'] . ' 23:59:59') : null;

        echo "Grupo G{$grupo['numero_grupo']} (ID: $grupo_id) | AF {$grupo['num_accion']} - '{$grupo['curso_titulo']}' (Moodle ID: $course_id) | Fin: {$grupo['fecha_fin']}\n";

        // Obtener alumnos matriculados en este grupo finalizado
        $stmtAl = $pdo->prepare("
            SELECT a.id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni, a.moodle_user_id, a.email
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            WHERE m.grupo_id = ?
        ");
        $stmtAl->execute([$grupo_id]);
        $alumnos = $stmtAl->fetchAll(PDO::FETCH_ASSOC);

        if (empty($alumnos)) {
            echo "   -> Sin alumnos matriculados.\n\n";
            continue;
        }

        $suspended_count = 0;
        $already_count = 0;
        $skipped_active_count = 0;

        foreach ($alumnos as $alumno) {
            $aid = (int)$alumno['id'];
            $nombreCompleto = trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''));

            // Protección: si este alumno tiene matrícula activa en otro grupo del mismo curso Moodle, no suspender
            if (!empty($activeEnrolMap[$course_id][$aid])) {
                echo "   -> OMITIDO '{$nombreCompleto}': sigue activo en otro grupo de este mismo curso.\n";
                $skipped_active_count++;
                $totalSkippedActive++;
                continue;
            }

            $moodle_user_id = (int)($alumno['moodle_user_id'] ?? 0);

            // Resolver moodle_user_id por DNI (username) o email si falta
            if ($moodle_user_id <= 0 && !empty($alumno['dni'])) {
                try {
                    $moodle_user_id = (int)($moodle->getUserIdByUsername(strtolower(trim($alumno['dni']))) ?: 0);
                } catch (Exception $ex) {}
            }
            if ($moodle_user_id <= 0 && !empty($alumno['email'])) {
                try {
                    $existing = $moodle->getUsersByField('email', [trim($alumno['email'])]);
                    if (!empty($existing['users'][0]['id'])) {
                        $moodle_user_id = (int)$existing['users'][0]['id'];
                    }
                } catch (Exception $ex) {}
            }
            if ($moodle_user_id > 0 && empty($alumno['moodle_user_id']) && !$dryRun) {
                $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$moodle_user_id, $aid]);
            }

            if ($moodle_user_id > 0) {
                if ($dryRun) {
                    echo "   -> [DRY-RUN] Se suspendería '{$nombreCompleto}' [Moodle UID: $moodle_user_id].\n";
                    $suspended_count++;
                    $totalSuspended++;
                } else {
                    try {
                        $res = $moodle->suspendUserInCourse($moodle_user_id, $course_id, $timeendTs);
                        if ($res === 'suspended') {
                            echo "   -> SUSPENDIDO '{$nombreCompleto}' [Moodle UID: $moodle_user_id].\n";
                            $suspended_count++;
                            $totalSuspended++;
                        } elseif ($res === 'already_suspended') {
                            $already_count++;
                            $totalAlready++;
                        }
                    } catch (Exception $enrolEx) {
                        echo "   -> ERROR al suspender '{$nombreCompleto}': " . $enrolEx->getMessage() . "\n";
                    }
                }
            } else {
                echo "   -> SIN MOODLE ID '{$nombreCompleto}' (DNI: {$alumno['dni']}).\n";
            }
        }
        echo "   -> Resumen grupo: {$suspended_count} suspendidos ahora, {$already_count} ya suspendidos, {$skipped_active_count} omitidos por grupo activo.\n\n";
    }

    echo "=== PROCESO FINALIZADO CON ÉXITO ===\n";
    echo "Totales: {$totalSuspended} suspendidos ahora | {$totalAlready} ya suspendidos | {$totalSkippedActive} omitidos (activos en otro grupo)\n";

} catch (Exception $e) {
    echo "ERROR CRÍTICO: " . $e->getMessage() . "\n";
}
