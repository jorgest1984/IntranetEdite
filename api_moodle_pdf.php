<?php
// api_moodle_pdf.php
// Este archivo recibe peticiones firmadas desde Moodle para descargar PDFs
require_once 'includes/config.php';

global $moodle_bypass_auth;
$moodle_bypass_auth = true;

$secret = efp_env('MOODLE_PDF_HMAC_SECRET', 'EfpMoodleSecret2026!#');

$token = $_GET['token'] ?? '';
$moodle_course_id = (int)($_GET['courseid'] ?? 0);
$moodle_user_id = (int)($_GET['userid'] ?? 0);
$tipo = $_GET['tipo'] ?? '';
$ts = (int)($_GET['ts'] ?? 0);

if (!$token || !$moodle_user_id || !$tipo || !$ts) {
    die("Faltan parámetros.");
}

// Validar timestamp (validez de 5 minutos)
if (abs(time() - $ts) > 300) {
    die("El enlace ha caducado. Vuelve a intentarlo desde Moodle.");
}

// Validar token
$expected_token = hash_hmac('sha256', $moodle_course_id . '|' . $moodle_user_id . '|' . $tipo . '|' . $ts, $secret);
if (!hash_equals($expected_token, $token)) {
    die("Acceso denegado. Token inválido o firma incorrecta.");
}

// Mapear moodle_user_id -> Intranet alumno_id de forma exacta y segura
$alumno = null;
$is_direct_match = false;
$is_staff_preview = false;
$mUser = null;
$moodleDb = null;
$mpdo = null;
$prefix = 'mdl_';

$initMoodleDb = function() use (&$moodleDb, &$mpdo, &$prefix) {
    if ($mpdo !== null) return true;
    try {
        require_once 'includes/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            $mpdo = $moodleDb->getPDO();
            $prefix = $moodleDb->getTablePrefix();
            return true;
        }
    } catch (Throwable $e) {}
    return false;
};

$loadMoodleUser = function() use (&$mUser, &$mpdo, &$prefix, $moodle_user_id, $initMoodleDb) {
    if ($mUser !== null) return $mUser;
    if ($moodle_user_id <= 0 || !$initMoodleDb()) return null;
    try {
        $stmtMU = $mpdo->prepare("SELECT id, username, firstname, lastname, email, idnumber FROM {$prefix}user WHERE id = ? LIMIT 1");
        $stmtMU->execute([$moodle_user_id]);
        $mUser = $stmtMU->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $mUser = null;
    }
    return $mUser;
};

$checkIsStaff = function() use ($pdo, &$mpdo, &$prefix, $moodle_user_id, $moodle_course_id, $initMoodleDb, $loadMoodleUser) {
    if ($moodle_user_id <= 0) return false;
    // 1. Comprobar en tabla usuarios de la Intranet por moodle_user_id
    try {
        $stU = $pdo->prepare("SELECT id FROM usuarios WHERE moodle_user_id = ? AND activo = 1 LIMIT 1");
        $stU->execute([$moodle_user_id]);
        if ($stU->fetchColumn()) return true;
    } catch (Throwable $e) {}

    if (!$initMoodleDb()) return false;
    $mu = $loadMoodleUser();
    $mEmail = strtolower(trim($mu['email'] ?? ''));

    // 2. Comprobar roles de staff/docente/gestor en Moodle
    try {
        $stmtRole = $mpdo->prepare("
            SELECT COUNT(*)
            FROM {$prefix}role_assignments ra
            JOIN {$prefix}role r ON r.id = ra.roleid
            JOIN {$prefix}context ctx ON ctx.id = ra.contextid
            WHERE ra.userid = ?
              AND r.shortname IN ('editingteacher', 'teacher', 'manager', 'coursecreator')
              AND (ctx.contextlevel IN (10, 40) OR (ctx.contextlevel = 50 AND ctx.instanceid = ?))
        ");
        $stmtRole->execute([$moodle_user_id, $moodle_course_id]);
        if ((int)$stmtRole->fetchColumn() > 0) return true;
    } catch (Throwable $e) {}

    // 3. Comprobar siteadmins en Moodle
    try {
        $siteAdmins = (string)$mpdo->query("SELECT value FROM {$prefix}config WHERE name = 'siteadmins' LIMIT 1")->fetchColumn();
        $adminIds = array_map('intval', array_filter(explode(',', $siteAdmins)));
        if (in_array($moodle_user_id, $adminIds, true)) return true;
    } catch (Throwable $e) {}

    // 4. Comprobar por email en tabla usuarios de la Intranet
    if ($mEmail !== '') {
        try {
            $stmtIntranetUser = $pdo->prepare("SELECT id FROM usuarios WHERE LOWER(TRIM(email)) = ? AND activo = 1 LIMIT 1");
            $stmtIntranetUser->execute([$mEmail]);
            if ($stmtIntranetUser->fetchColumn()) return true;
        } catch (Throwable $e) {}
    }

    return false;
};

// 1. Buscar por moodle_user_id exacto (priorizando si está matriculado en el curso solicitado)
if ($moodle_user_id > 0) {
    if ($moodle_course_id > 0) {
        $stmtUserCourseMatch = $pdo->prepare("
            SELECT a.id, a.moodle_user_id, af.id as matched_accion_id
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            JOIN grupos g ON m.grupo_id = g.id
            JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos c ON af.curso_id = c.id
            WHERE a.moodle_user_id = ?
              AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
              AND (af.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
            ORDER BY m.id DESC LIMIT 1
        ");
        $stmtUserCourseMatch->execute([$moodle_user_id, $moodle_course_id, (string)$moodle_course_id, $moodle_course_id]);
        $alumno = $stmtUserCourseMatch->fetch();
    }
    if (!$alumno) {
        $stmtUser = $pdo->prepare("SELECT id, moodle_user_id FROM alumnos WHERE moodle_user_id = ? ORDER BY (dni NOT LIKE 'M-%') DESC, id DESC LIMIT 1");
        $stmtUser->execute([$moodle_user_id]);
        $alumno = $stmtUser->fetch();
    }
    if ($alumno) $is_direct_match = true;
}

// 2. Si no coincide moodle_user_id directamente (ej. usuario duplicado o sin vincular), consultar MoodleDB por userid y emparejar por DNI/username/email/nombre
if (!$alumno && $moodle_user_id > 0) {
    try {
        $mu = $loadMoodleUser();
        if ($mu) {
            $mUsername = strtolower(trim($mu['username'] ?? ''));
            $mIdnumber = strtolower(trim($mu['idnumber'] ?? ''));
            $mEmail = strtolower(trim($mu['email'] ?? ''));
            $cleanUserDni = strtoupper(str_replace([' ', '-', '.'], '', $mUsername));
            $cleanIdnDni = strtoupper(str_replace([' ', '-', '.'], '', $mIdnumber));
            $mFullName = trim(preg_replace('/\s+/', ' ', ($mu['firstname'] ?? '') . ' ' . ($mu['lastname'] ?? '')));

            // A. Buscar por DNI / plat_usuario / email (priorizando alumnos matriculados en este curso)
            if ($cleanUserDni !== '' || $cleanIdnDni !== '' || $mUsername !== '' || $mEmail !== '') {
                $stmtFind = $pdo->prepare("
                    SELECT a.id, a.moodle_user_id,
                           EXISTS(
                               SELECT 1 FROM matriculas m
                               JOIN grupos g ON m.grupo_id = g.id
                               JOIN acciones_formativas af ON g.accion_id = af.id
                               LEFT JOIN cursos c ON af.curso_id = c.id
                               WHERE m.alumno_id = a.id
                                 AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
                                 AND (af.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
                           ) as en_curso
                    FROM alumnos a
                    WHERE (
                        (? != '' AND REPLACE(REPLACE(UPPER(a.dni), '-', ''), ' ', '') = ?)
                        OR (? != '' AND REPLACE(REPLACE(UPPER(a.dni), '-', ''), ' ', '') = ?)
                        OR (? != '' AND LOWER(TRIM(a.plat_usuario)) = ?)
                        OR (? != '' AND LOWER(TRIM(a.email)) = ?)
                    )
                    ORDER BY en_curso DESC, a.id DESC
                    LIMIT 1
                ");
                $stmtFind->execute([
                    $moodle_course_id, (string)$moodle_course_id, $moodle_course_id,
                    $cleanUserDni, $cleanUserDni,
                    $cleanIdnDni, $cleanIdnDni,
                    $mUsername, $mUsername,
                    $mEmail, $mEmail
                ]);
                $alumno = $stmtFind->fetch();
            }

            // B. Respaldo: buscar por nombre y apellidos exactos dentro del curso
            if (!$alumno && $mFullName !== '' && $moodle_course_id > 0) {
                $stmtByName = $pdo->prepare("
                    SELECT a.id, a.moodle_user_id, af.id as matched_accion_id
                    FROM matriculas m
                    JOIN alumnos a ON m.alumno_id = a.id
                    JOIN grupos g ON m.grupo_id = g.id
                    JOIN acciones_formativas af ON g.accion_id = af.id
                    LEFT JOIN cursos c ON af.curso_id = c.id
                    WHERE (af.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
                      AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
                      AND LOWER(TRIM(CONCAT(a.nombre, ' ', a.primer_apellido, IF(a.segundo_apellido IS NOT NULL AND a.segundo_apellido != '', CONCAT(' ', a.segundo_apellido), '')))) = LOWER(?)
                    ORDER BY m.id DESC LIMIT 1
                ");
                $stmtByName->execute([$moodle_course_id, (string)$moodle_course_id, $moodle_course_id, $mFullName]);
                $alumno = $stmtByName->fetch();
            }

            if ($alumno) $is_direct_match = true;

            // C. Si no es alumno, comprobar si es tutor/profesor/gestor/admin para permitir vista previa
            if (!$alumno && $checkIsStaff()) {
                $is_staff_preview = true;
            }
        }
    } catch (Throwable $eMoodleLookup) {}
}

if (!$alumno && !$is_staff_preview && $checkIsStaff()) {
    $is_staff_preview = true;
}

if (!$alumno && !$is_staff_preview) {
    die("No se ha podido identificar tu ficha de alumno en la Intranet (Usuario Moodle ID: " . (int)$moodle_user_id . "). Contacta con coordinación.");
}
$alumno_id = $alumno ? (int)$alumno['id'] : 0;

// Auto-corregir/Vincular moodle_user_id SOLO si fue un match directo del alumno
if ($is_direct_match && $moodle_user_id > 0 && ($alumno['moodle_user_id'] != $moodle_user_id)) {
    try {
        $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$moodle_user_id, $alumno_id]);
    } catch (Throwable $e) {}
}

// Mapear Moodle Course -> Intranet Accion Formativa (sin mezclar cursos y priorizando matrícula del alumno y acciones con alumnos activos)
$accion = null;

if (!empty($alumno['matched_accion_id'])) {
    $accion = ['id' => (int)$alumno['matched_accion_id']];
}

// 0. Si tenemos alumno_id y moodle_course_id, priorizar la acción formativa en la que este alumno está matriculado para este curso
if (!$accion && $alumno_id > 0 && $moodle_course_id > 0) {
    $stmtAlCurso = $pdo->prepare("
        SELECT af.id
        FROM matriculas m
        JOIN grupos g ON m.grupo_id = g.id
        JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos c ON af.curso_id = c.id
        WHERE m.alumno_id = ?
          AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
          AND (af.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
        ORDER BY m.id DESC LIMIT 1
    ");
    $stmtAlCurso->execute([$alumno_id, $moodle_course_id, (string)$moodle_course_id, $moodle_course_id]);
    $accion = $stmtAlCurso->fetch() ?: null;
}

if (!$accion && $moodle_course_id > 0) {
    // 1. Buscar en acciones_formativas por id_plataforma (priorizando las que tienen matrículas activas y más recientes)
    $stmtCourse = $pdo->prepare("
        SELECT af.id,
               (SELECT COUNT(*) FROM matriculas m2 JOIN grupos g2 ON m2.grupo_id = g2.id
                WHERE g2.accion_id = af.id AND (m2.estado IS NULL OR (m2.estado != 'Baja' AND m2.estado != 'Cancelada'))) as num_mat
        FROM acciones_formativas af
        WHERE af.id_plataforma = ?
        ORDER BY (num_mat > 0) DESC, af.id DESC
        LIMIT 1
    ");
    $stmtCourse->execute([$moodle_course_id]);
    $accion = $stmtCourse->fetch() ?: null;

    // 2. Buscar en grupos por codigo_plat (ID de curso en plataforma)
    if (!$accion) {
        $stmtGrupo = $pdo->prepare("
            SELECT g.accion_id as id,
                   (SELECT COUNT(*) FROM matriculas m2 WHERE m2.grupo_id = g.id AND (m2.estado IS NULL OR (m2.estado != 'Baja' AND m2.estado != 'Cancelada'))) as num_mat
            FROM grupos g
            WHERE g.codigo_plat = ?
            ORDER BY (num_mat > 0) DESC, g.id DESC
            LIMIT 1
        ");
        $stmtGrupo->execute([(string)$moodle_course_id]);
        $grupo = $stmtGrupo->fetch();
        if ($grupo && !empty($grupo['id'])) {
            $accion = ['id' => (int)$grupo['id']];
        }
    }

    // 3. Buscar en cursos por moodle_id -> acciones_formativas (priorizando las que tienen matrículas activas)
    if (!$accion) {
        $stmtCurso = $pdo->prepare("
            SELECT af.id,
                   (SELECT COUNT(*) FROM matriculas m2 JOIN grupos g2 ON m2.grupo_id = g2.id
                    WHERE g2.accion_id = af.id AND (m2.estado IS NULL OR (m2.estado != 'Baja' AND m2.estado != 'Cancelada'))) as num_mat
            FROM acciones_formativas af
            JOIN cursos c ON af.curso_id = c.id
            WHERE c.moodle_id = ?
            ORDER BY (num_mat > 0) DESC, af.id DESC
            LIMIT 1
        ");
        $stmtCurso->execute([$moodle_course_id]);
        $accion = $stmtCurso->fetch() ?: null;
    }

    // 4. Respaldo seguro con MoodleCourseResolver (empareja por shortname/código de especialidad ADGD... si id_plataforma no estaba relleno)
    if (!$accion && file_exists(__DIR__ . '/includes/MoodleCourseResolver.php')) {
        require_once __DIR__ . '/includes/MoodleCourseResolver.php';
        $resolvedAf = MoodleCourseResolver::findAccionByMoodleId($pdo, $moodle_course_id);
        if ($resolvedAf && !empty($resolvedAf['id'])) {
            $accion = ['id' => (int)$resolvedAf['id']];
        }
    }

    // 5. Respaldo legado: grupos.id_plataforma (solo si ningún método anterior encontró el curso)
    if (!$accion) {
        $stmtGrupoLegacy = $pdo->prepare("
            SELECT g.accion_id as id,
                   (SELECT COUNT(*) FROM matriculas m2 WHERE m2.grupo_id = g.id AND (m2.estado IS NULL OR (m2.estado != 'Baja' AND m2.estado != 'Cancelada'))) as num_mat
            FROM grupos g
            WHERE g.id_plataforma = ?
            ORDER BY (num_mat > 0) DESC, g.id DESC
            LIMIT 1
        ");
        $stmtGrupoLegacy->execute([$moodle_course_id]);
        $grupoLeg = $stmtGrupoLegacy->fetch();
        if ($grupoLeg && !empty($grupoLeg['id'])) {
            $accion = ['id' => (int)$grupoLeg['id']];
        }
    }
}

// 6. Fallback por matrículas del alumno si no se halló acción formativa por course_id
if (!$accion && $alumno_id > 0) {
    $stmtMatAF = $pdo->prepare("
        SELECT g.accion_id 
        FROM matriculas m 
        JOIN grupos g ON m.grupo_id = g.id 
        WHERE m.alumno_id = ? AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
        ORDER BY m.id DESC LIMIT 1
    ");
    $stmtMatAF->execute([$alumno_id]);
    $matAf = $stmtMatAF->fetch();
    if ($matAf && !empty($matAf['accion_id'])) {
        $accion = ['id' => (int)$matAf['accion_id']];
    }
}

// 7. Último recurso: cualquier matrícula previa del alumno
if (!$accion && $alumno_id > 0) {
    $stmtMatAFAny = $pdo->prepare("
        SELECT g.accion_id 
        FROM matriculas m 
        JOIN grupos g ON m.grupo_id = g.id 
        WHERE m.alumno_id = ? 
        ORDER BY m.id DESC LIMIT 1
    ");
    $stmtMatAFAny->execute([$alumno_id]);
    $matAfAny = $stmtMatAFAny->fetch();
    if ($matAfAny && !empty($matAfAny['accion_id'])) {
        $accion = ['id' => (int)$matAfAny['accion_id']];
    }
}

if (!$accion) {
    die("Acción formativa no encontrada en la Intranet para este curso de Moodle (Course ID: " . (int)$moodle_course_id . ").");
}
$accion_id = (int)$accion['id'];

// Verificar si el alumno encontrado realmente tiene matrícula activa en esta acción formativa.
// Si NO está matriculado aquí pero es admin/tutor/staff (ej. userid=3 probando desde Moodle aunque tenga ficha vieja en alumnos),
// cambiar automáticamente a Vista Previa de Staff para que genere el documento sin error.
if ($alumno_id > 0 && !$is_staff_preview) {
    $stmtCheckMat = $pdo->prepare("
        SELECT COUNT(*)
        FROM matriculas m
        JOIN grupos g ON m.grupo_id = g.id
        WHERE m.alumno_id = ? AND g.accion_id = ?
          AND (m.estado IS NULL OR (m.estado != 'Baja' AND m.estado != 'Cancelada'))
    ");
    $stmtCheckMat->execute([$alumno_id, $accion_id]);
    $hasMatInAccion = ((int)$stmtCheckMat->fetchColumn()) > 0;

    if (!$hasMatInAccion) {
        if ($checkIsStaff()) {
            $loadMoodleUser();
            $is_staff_preview = true;
            $alumno_id = 0;
        } else {
            // Comprobar si el alumno está matriculado en otra edición/convocatoria de la misma especialidad/curso
            $stmtSameCourse = $pdo->prepare("
                SELECT af2.id
                FROM matriculas m2
                JOIN grupos g2 ON m2.grupo_id = g2.id
                JOIN acciones_formativas af2 ON g2.accion_id = af2.id
                JOIN acciones_formativas af1 ON af1.id = ?
                WHERE m2.alumno_id = ?
                  AND (m2.estado IS NULL OR (m2.estado != 'Baja' AND m2.estado != 'Cancelada'))
                  AND (
                      (af1.curso_id IS NOT NULL AND af2.curso_id = af1.curso_id)
                      OR (af1.abreviatura IS NOT NULL AND af1.abreviatura != '' AND LOWER(TRIM(af2.abreviatura)) = LOWER(TRIM(af1.abreviatura)))
                      OR (af1.id_plataforma IS NOT NULL AND af1.id_plataforma > 0 AND af2.id_plataforma = af1.id_plataforma)
                  )
                ORDER BY m2.id DESC LIMIT 1
            ");
            $stmtSameCourse->execute([$accion_id, $alumno_id]);
            $altAccionId = (int)$stmtSameCourse->fetchColumn();
            if ($altAccionId > 0) {
                $accion_id = $altAccionId;
            }
        }
    }
}

if ($is_staff_preview) {
    $loadMoodleUser();
    $_GET['preview_staff'] = 1;
    $_GET['preview_name'] = trim(($mUser['firstname'] ?? '') . ' ' . ($mUser['lastname'] ?? '')) ?: 'Vista Previa Tutor';
    $_GET['preview_email'] = trim($mUser['email'] ?? '');
}

if ($tipo === 'recibi') {
    // Generar PDF usando FPDF directamente
    $_GET['accion_id'] = $accion_id;
    $_GET['alumno_id'] = $alumno_id;
    $_GET['exact_match'] = 1;
    require 'pdf_recibi_material.php';
    exit;

} elseif ($tipo === 'bienvenida') {
    // Generar PDF de bienvenida usando FPDF
    $_GET['accion_id'] = $accion_id;
    $_GET['alumno_id'] = $alumno_id;
    $_GET['exact_match'] = 1;
    require 'pdf_hoja_bienvenida.php';
    exit;
} else {
    die("Tipo de documento no válido.");
}
