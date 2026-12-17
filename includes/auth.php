<?php
// includes/auth.php
require_once __DIR__ . '/config.php';

// Ocultar errores detallados en producción para evitar fuga de rutas o consultas SQL
$currHost = $_SERVER['HTTP_HOST'] ?? '';
if (!in_array($currHost, ['localhost', '127.0.0.1', 'localhost:8000', 'localhost:3000'], true)) {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
}

// Verificar si el usuario está logueado
global $moodle_bypass_auth;
if (empty($moodle_bypass_auth) && !isset($_SESSION['user_id'])) {
    // Si es una petición a un endpoint API, devolver JSON en lugar de redirección HTML
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (strpos($uri, 'api_') !== false || strpos($uri, '/api/') !== false) {
        if (ob_get_level()) { ob_clean(); }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Tu sesión ha expirado o no estás autenticado. Por favor, recarga la página o inicia sesión de nuevo.']);
        exit();
    }
    header("Location: index.php");
    exit();
}

// Verificar que el usuario siga activo, con su rol actualizado y que su sesión no haya sido revocada
if (empty($moodle_bypass_auth) && !empty($_SESSION['user_id']) && empty($_SESSION['impersonator_id']) && isset($pdo)) {
    $lastCheck = (int)($_SESSION['_auth_last_active_check'] ?? 0);
    $checkInterval = (isset($_SESSION['rol_id']) && (int)$_SESSION['rol_id'] === 1) ? 5 : 30;
    if ((time() - $lastCheck) >= $checkInterval) {
        try {
            $stAct = $pdo->prepare("SELECT activo, rol_id, session_version FROM usuarios WHERE id = ? LIMIT 1");
            $stAct->execute([(int)$_SESSION['user_id']]);
            $uRow = $stAct->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            try {
                $stAct = $pdo->prepare("SELECT activo, rol_id FROM usuarios WHERE id = ? LIMIT 1");
                $stAct->execute([(int)$_SESSION['user_id']]);
                $uRow = $stAct->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {
                $uRow = null;
            }
        }

        if ($uRow !== null) {
            $revoked = false;
            if (array_key_exists('session_version', $uRow)) {
                $dbVer = (int)$uRow['session_version'];
                if (!isset($_SESSION['session_version'])) {
                    $_SESSION['session_version'] = $dbVer;
                } elseif ((int)$_SESSION['session_version'] !== $dbVer) {
                    $revoked = true;
                }
            }
            if ((int)$uRow['activo'] !== 1 || $revoked) {
                session_unset();
                session_destroy();
                $uri = $_SERVER['REQUEST_URI'] ?? '';
                if (strpos($uri, 'api_') !== false || strpos($uri, '/api/') !== false) {
                    if (ob_get_level()) { ob_clean(); }
                    http_response_code(401);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'error' => 'Tu sesión ha sido cerrada por seguridad. Inicia sesión de nuevo.']);
                    exit();
                }
                header("Location: index.php?timeout=1");
                exit();
            }
            $_SESSION['rol_id'] = (int)$uRow['rol_id'];
            $_SESSION['_auth_last_active_check'] = time();
        }
    }
}

// Protección CSRF global para todas las peticiones POST/PUT/DELETE autenticadas (ISO/IEC 27001:2022 - A.8.28)
if (empty($moodle_bypass_auth) && !empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/CsrfHelper.php';
    CsrfHelper::enforce($pdo ?? null);

    // Exigencia opcional de 2FA (TOTP) para roles privilegiados (ISO/IEC 27001:2022 - A.8.5)
    // Activar poniendo ISO_ENFORCE_2FA_PRIVILEGED=1 en .env cuando los admins hayan configurado mi_seguridad.php
    if (function_exists('efp_env') && efp_env('ISO_ENFORCE_2FA_PRIVILEGED', '0') === '1') {
        $currScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $allowed2faSetup = ['mi_seguridad.php', 'logout.php', 'index.php'];
        if (in_array((int)($_SESSION['rol_id'] ?? 0), [ROLE_ADMIN, ROLE_COORD], true) && !in_array($currScript, $allowed2faSetup, true) && isset($pdo)) {
            if (empty($_SESSION['_totp_verified_active'])) {
                try {
                    $st2faEnf = $pdo->prepare("SELECT totp_enabled FROM usuarios WHERE id = ? LIMIT 1");
                    $st2faEnf->execute([(int)$_SESSION['user_id']]);
                    if ((int)$st2faEnf->fetchColumn() === 1) {
                        $_SESSION['_totp_verified_active'] = true;
                    } else {
                        header("Location: mi_seguridad.php?enforce_2fa=1");
                        exit();
                    }
                } catch (Throwable $e) {}
            }
        }
    }
}

// Variables de sesión disponibles:
// $_SESSION['user_id']
// $_SESSION['username']
// $_SESSION['nombre_completo']
// $_SESSION['rol_id']
// $_SESSION['rol_nombre']

// Función para comprobar permisos (RBAC - ISO 27001)
function has_permission($required_roles) {
    if (!isset($_SESSION['rol_id'])) return false;
    
    // Si $required_roles es un array
    if (is_array($required_roles)) {
        return in_array($_SESSION['rol_id'], $required_roles);
    }
    
    // Si es un solo rol
    return $_SESSION['rol_id'] == $required_roles;
}

// Acceso al Repositorio de Contenidos (PDF / SCORM): Administradores, Tutores + usuarios autorizados (Patricia Ferreiro)
if (!function_exists('can_access_recursos_admin')) {
    function can_access_recursos_admin(): bool {
        if (has_permission([ROLE_ADMIN, ROLE_TUTOR])) {
            return true;
        }

        $normalize = static function ($str): string {
            $s = trim((string)$str);
            $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
            $s = strtr($s, [
                'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
                'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
                'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
                'ñ' => 'n'
            ]);
            return (string)preg_replace('/\s+/', ' ', $s);
        };

        $matchesAuthorized = static function ($fullName, $username = '', $email = '') use ($normalize): bool {
            $n = $normalize($fullName);
            if ($n !== '' && strpos($n, 'patricia') !== false && strpos($n, 'ferreiro') !== false) {
                return true;
            }
            $u = $normalize($username);
            $e = $normalize($email);
            foreach ([$u, $e] as $val) {
                if ($val !== '' && strpos($val, 'ferreiro') !== false && (strpos($val, 'patricia') !== false || preg_match('/(^|[._-])p[._-]?ferreiro/', $val))) {
                    return true;
                }
            }
            return false;
        };

        if ($matchesAuthorized($_SESSION['nombre_completo'] ?? '', $_SESSION['username'] ?? '')) {
            return true;
        }

        // Respaldo consultando BD por si la sesión no incluye apellidos o el username difiere
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid > 0) {
            static $cache = [];
            if (array_key_exists($uid, $cache)) {
                return $cache[$uid];
            }
            global $pdo;
            $allowed = false;
            if (isset($pdo) && $pdo instanceof PDO) {
                try {
                    $st = $pdo->prepare("SELECT nombre, apellidos, username, email FROM usuarios WHERE id = ? LIMIT 1");
                    $st->execute([$uid]);
                    $uRow = $st->fetch(PDO::FETCH_ASSOC);
                    if ($uRow) {
                        $full = trim(($uRow['nombre'] ?? '') . ' ' . ($uRow['apellidos'] ?? ''));
                        $allowed = $matchesAuthorized($full, $uRow['username'] ?? '', $uRow['email'] ?? '');
                    }
                } catch (Throwable $e) {
                    $allowed = false;
                }
            }
            $cache[$uid] = $allowed;
            return $allowed;
        }

        return false;
    }
}

// Bloqueo estricto con registro en Auditoría ISO si un rol intenta acceder a un recurso no autorizado
function require_permission($required_roles, $is_api = false) {
    if (has_permission($required_roles)) {
        return true;
    }
    global $pdo;
    if (isset($pdo) && function_exists('audit_log')) {
        try {
            audit_log($pdo, 'ACCESS_DENIED', 'seguridad', null, null, [
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'rol_id' => $_SESSION['rol_id'] ?? null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? ''
            ]);
        } catch (Throwable $e) {}
    }
    http_response_code(403);
    if ($is_api) {
        if (ob_get_level()) { ob_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Acceso denegado: tu perfil no tiene permisos para esta operación.']);
        exit();
    }
    header("Location: home.php");
    exit();
}

// Roles ID (NUEVA ESTRUCTURA):
// 1 = Administrador (Acceso total)
// 2 = Coordinador
// 3 = Tutor
// 4 = Lectura (Legacy / Mantenimiento)
// 5 = Comercial
// 7 = Administrativo (Acceso contabilidad)
if (!defined('ROLE_ADMIN')) define('ROLE_ADMIN', 1);
if (!defined('ROLE_COORD')) define('ROLE_COORD', 2);
if (!defined('ROLE_TUTOR')) define('ROLE_TUTOR', 3);
if (!defined('ROLE_LECTURA')) define('ROLE_LECTURA', 4); // Legacy / Mantenimiento
if (!defined('ROLE_COMERCIAL')) define('ROLE_COMERCIAL', 5);
if (!defined('ROLE_JEFE_COMERCIAL')) define('ROLE_JEFE_COMERCIAL', 6);
if (!defined('ROLE_ADMINISTRATIVO')) define('ROLE_ADMINISTRATIVO', 7); // Separado de Coordinador
if (!defined('ROLE_PRACTICAS')) define('ROLE_PRACTICAS', 8); // Rol de Prácticas

// Alias para compatibilidad con código antiguo
if (!defined('ROLE_FORMADOR')) define('ROLE_FORMADOR', 3);

function get_user_centro_filter($column_name = 'grupos.centro_id') {
    if (!empty($_SESSION['centro_id'])) {
        $cid = intval($_SESSION['centro_id']);
        return " {$column_name} = {$cid} ";
    }
    return " 1=1 ";
}

// Automatic migration for Jefe Comercial role
if (!isset($_SESSION['jefe_comercial_migrated_3']) && isset($pdo)) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM roles WHERE id = 6");
        if ($stmt->fetchColumn() == 0) {
            $pdo->exec("INSERT INTO roles (id, nombre) VALUES (6, 'Jefe Comercial')");
        } else {
            $pdo->exec("UPDATE roles SET nombre = 'Jefe Comercial' WHERE id = 6");
        }
        $_SESSION['jefe_comercial_migrated_3'] = true;
    } catch (Exception $e) {
        // Ignore silently
    }
}

// Automatic migration for Prácticas role
if (!isset($_SESSION['practicas_migrated_1']) && isset($pdo)) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM roles WHERE id = 8");
        if ($stmt->fetchColumn() == 0) {
            $pdo->exec("INSERT INTO roles (id, nombre) VALUES (8, 'Prácticas')");
        } else {
            $pdo->exec("UPDATE roles SET nombre = 'Prácticas' WHERE id = 8");
        }
        $_SESSION['practicas_migrated_1'] = true;
    } catch (Exception $e) {
        // Ignore silently
    }
}

/**
 * Validates if enrolling a student in a group exceeds the maximum hours cap of the Plan.
 * 
 * @param PDO $pdo
 * @param int $alumno_id
 * @param int $grupo_id
 * @param int|null $current_matricula_id Optional, to exclude current matricula if updating
 * @return array ['allowed' => bool, 'message' => string, 'max_hours' => int, 'current_hours' => int, 'new_hours' => int, 'total_hours' => int]
 */
function validate_plan_hours_limit($pdo, $alumno_id, $grupo_id, $current_matricula_id = null) {
    if (!$alumno_id || !$grupo_id) {
        return ['allowed' => true];
    }

    $stmtG = $pdo->prepare("
        SELECT g.id as grupo_id, g.accion_id, af.plan_id,
               COALESCE(NULLIF(af.duracion, 0), af.horas_teoricas + af.horas_practicas, 0) as duracion_accion,
               p.nombre as plan_nombre, p.tope_horas_alumno
        FROM grupos g
        JOIN acciones_formativas af ON g.accion_id = af.id
        JOIN planes p ON af.plan_id = p.id
        WHERE g.id = ?
    ");
    $stmtG->execute([(int)$grupo_id]);
    $groupData = $stmtG->fetch(PDO::FETCH_ASSOC);

    if (!$groupData || empty($groupData['plan_id'])) {
        return ['allowed' => true];
    }

    $tope_horas = (int)($groupData['tope_horas_alumno'] ?? 0);
    if ($tope_horas <= 0) {
        return ['allowed' => true];
    }

    $duracion_nueva = (int)$groupData['duracion_accion'];
    $plan_id = (int)$groupData['plan_id'];

    $sqlSum = "
        SELECT SUM(COALESCE(NULLIF(af.duracion, 0), af.horas_teoricas + af.horas_practicas, 0)) as total_horas
        FROM matriculas m
        JOIN grupos g ON m.grupo_id = g.id
        JOIN acciones_formativas af ON g.accion_id = af.id
        WHERE m.alumno_id = :alumno_id
          AND af.plan_id = :plan_id
          AND (m.estado IS NULL OR UPPER(m.estado) NOT IN ('BAJA', 'CANCELADA', 'ANULADA'))
    ";
    $paramsSum = [
        'alumno_id' => (int)$alumno_id,
        'plan_id' => $plan_id
    ];
    if (!empty($current_matricula_id)) {
        $sqlSum .= " AND m.id != :current_matricula_id";
        $paramsSum['current_matricula_id'] = (int)$current_matricula_id;
    }

    $stmtSum = $pdo->prepare($sqlSum);
    $stmtSum->execute($paramsSum);
    $current_horas = (int)($stmtSum->fetchColumn() ?: 0);

    $total_final = $current_horas + $duracion_nueva;

    if ($total_final > $tope_horas) {
        $plan_nombre = $groupData['plan_nombre'];
        return [
            'allowed' => false,
            'message' => "No se puede matricular al alumno en el grupo: supera el límite de {$tope_horas} horas permitido para el plan '{$plan_nombre}'. (Horas acumuladas en el plan: {$current_horas}h, Horas de este grupo: {$duracion_nueva}h, Total: {$total_final}h / Máximo: {$tope_horas}h).",
            'max_hours' => $tope_horas,
            'current_hours' => $current_horas,
            'new_hours' => $duracion_nueva,
            'total_hours' => $total_final
        ];
    }

    return ['allowed' => true];
}
?>
