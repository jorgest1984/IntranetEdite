<?php
// api_moodle_pdf.php
// Este archivo recibe peticiones firmadas desde Moodle para descargar PDFs
require_once 'includes/config.php';

global $moodle_bypass_auth;
$moodle_bypass_auth = true;

$secret = "EfpMoodleSecret2026!#";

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

// 1. Buscar por moodle_user_id exacto (priorizando si está matriculado en el curso solicitado)
if ($moodle_user_id > 0) {
    if ($moodle_course_id > 0) {
        $stmtUserCourseMatch = $pdo->prepare("
            SELECT a.id, a.moodle_user_id
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            JOIN grupos g ON m.grupo_id = g.id
            JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos c ON af.curso_id = c.id
            WHERE a.moodle_user_id = ?
              AND (af.id_plataforma = ? OR g.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
            ORDER BY m.id DESC LIMIT 1
        ");
        $stmtUserCourseMatch->execute([$moodle_user_id, $moodle_course_id, $moodle_course_id, (string)$moodle_course_id, $moodle_course_id]);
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
        require_once 'includes/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            $mpdo = $moodleDb->getPDO();
            $prefix = $moodleDb->getTablePrefix();
            $stmtMU = $mpdo->prepare("SELECT id, username, firstname, lastname, email, idnumber FROM {$prefix}user WHERE id = ? LIMIT 1");
            $stmtMU->execute([$moodle_user_id]);
            $mUser = $stmtMU->fetch(PDO::FETCH_ASSOC);

            if ($mUser) {
                $mUsername = strtolower(trim($mUser['username'] ?? ''));
                $mIdnumber = strtolower(trim($mUser['idnumber'] ?? ''));
                $mEmail = strtolower(trim($mUser['email'] ?? ''));
                $cleanUserDni = strtoupper(str_replace([' ', '-', '.'], '', $mUsername));
                $cleanIdnDni = strtoupper(str_replace([' ', '-', '.'], '', $mIdnumber));
                $mFullName = trim(preg_replace('/\s+/', ' ', ($mUser['firstname'] ?? '') . ' ' . ($mUser['lastname'] ?? '')));

                // A. Buscar por DNI / plat_usuario / email (priorizando alumnos matriculados en este curso)
                $candidates = [];
                if ($cleanUserDni !== '' || $cleanIdnDni !== '' || $mUsername !== '' || $mEmail !== '') {
                    $stmtFind = $pdo->prepare("
                        SELECT a.id, a.moodle_user_id,
                               EXISTS(
                                   SELECT 1 FROM matriculas m
                                   JOIN grupos g ON m.grupo_id = g.id
                                   JOIN acciones_formativas af ON g.accion_id = af.id
                                   LEFT JOIN cursos c ON af.curso_id = c.id
                                   WHERE m.alumno_id = a.id
                                     AND (af.id_plataforma = ? OR g.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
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
                        $moodle_course_id, $moodle_course_id, (string)$moodle_course_id, $moodle_course_id,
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
                        SELECT a.id, a.moodle_user_id
                        FROM matriculas m
                        JOIN alumnos a ON m.alumno_id = a.id
                        JOIN grupos g ON m.grupo_id = g.id
                        JOIN acciones_formativas af ON g.accion_id = af.id
                        LEFT JOIN cursos c ON af.curso_id = c.id
                        WHERE (af.id_plataforma = ? OR g.id_plataforma = ? OR g.codigo_plat = ? OR c.moodle_id = ?)
                          AND LOWER(TRIM(CONCAT(a.nombre, ' ', a.primer_apellido, IF(a.segundo_apellido IS NOT NULL AND a.segundo_apellido != '', CONCAT(' ', a.segundo_apellido), '')))) = LOWER(?)
                        ORDER BY m.id DESC LIMIT 1
                    ");
                    $stmtByName->execute([$moodle_course_id, $moodle_course_id, (string)$moodle_course_id, $moodle_course_id, $mFullName]);
                    $alumno = $stmtByName->fetch();
                }

                if ($alumno) $is_direct_match = true;

                // C. Si no es alumno, comprobar si es tutor/profesor/gestor/admin en Moodle o usuario de la Intranet para permitir vista previa
                if (!$alumno) {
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
                    $hasStaffRole = ((int)$stmtRole->fetchColumn()) > 0;

                    if (!$hasStaffRole) {
                        $siteAdmins = (string)$mpdo->query("SELECT value FROM {$prefix}config WHERE name = 'siteadmins' LIMIT 1")->fetchColumn();
                        $adminIds = array_map('intval', array_filter(explode(',', $siteAdmins)));
                        if (in_array($moodle_user_id, $adminIds, true)) {
                            $hasStaffRole = true;
                        }
                    }

                    if (!$hasStaffRole && $mEmail !== '') {
                        $stmtIntranetUser = $pdo->prepare("SELECT id FROM usuarios WHERE LOWER(TRIM(email)) = ? LIMIT 1");
                        $stmtIntranetUser->execute([$mEmail]);
                        if ($stmtIntranetUser->fetchColumn()) {
                            $hasStaffRole = true;
                        }
                    }

                    if ($hasStaffRole) {
                        $is_staff_preview = true;
                    }
                }
            }
        }
    } catch (Throwable $eMoodleLookup) {}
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

// Mapear Moodle Course -> Intranet Accion Formativa
$accion = null;

if ($moodle_course_id > 0) {
    // 1. Buscar en acciones_formativas por id_plataforma
    $stmtCourse = $pdo->prepare("SELECT id FROM acciones_formativas WHERE id_plataforma = ?");
    $stmtCourse->execute([$moodle_course_id]);
    $accion = $stmtCourse->fetch();

    // 2. Buscar en grupos por id_plataforma o codigo_plat
    if (!$accion) {
        $stmtGrupo = $pdo->prepare("SELECT accion_id FROM grupos WHERE id_plataforma = ? OR codigo_plat = ? LIMIT 1");
        $stmtGrupo->execute([$moodle_course_id, (string)$moodle_course_id]);
        $grupo = $stmtGrupo->fetch();
        if ($grupo && !empty($grupo['accion_id'])) {
            $accion = ['id' => (int)$grupo['accion_id']];
        }
    }

    // 3. Buscar en cursos por moodle_id -> acciones_formativas
    if (!$accion) {
        $stmtCurso = $pdo->prepare("SELECT af.id FROM acciones_formativas af JOIN cursos c ON af.curso_id = c.id WHERE c.moodle_id = ? LIMIT 1");
        $stmtCurso->execute([$moodle_course_id]);
        $accion = $stmtCurso->fetch();
    }

    // 4. Buscar si el ID es directamente de acciones_formativas
    if (!$accion) {
        $stmtAFDirect = $pdo->prepare("SELECT id FROM acciones_formativas WHERE id = ?");
        $stmtAFDirect->execute([$moodle_course_id]);
        $accion = $stmtAFDirect->fetch();
    }
}

// 5. Fallback por matrículas del alumno si no se halló acción formativa por course_id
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

// 6. Último recurso: cualquier matrícula previa del alumno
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
    die("Acción formativa no encontrada en la Intranet para este curso de Moodle o alumno.");
}
$accion_id = (int)$accion['id'];

if ($is_staff_preview) {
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
