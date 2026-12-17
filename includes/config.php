<?php
// includes/config.php
require_once __DIR__ . '/env_loader.php';
efp_load_env();

// Forzar zona horaria en PHP para España (Madrid)
date_default_timezone_set('Europe/Madrid');

// Detección de entorno (Local vs Preproducción vs Producción)
$host = $_SERVER['HTTP_HOST'] ?? '';
$is_local = in_array($host, ['localhost', '127.0.0.1', 'localhost:8000', 'localhost:3000'], true);
$is_preproduction = ($host === 'pre-gestion.grupoefp.es');

if ($is_local) {
    // Configuración Local (XAMPP/WAMP) - Sobrescribible vía .env
    define('DB_HOST', efp_env('DB_HOST', 'localhost'));
    define('DB_USER', efp_env('DB_USER', 'root'));
    define('DB_PASS', efp_env('DB_PASS', ''));
    define('DB_NAME', efp_env('DB_NAME', 'intranet_formacion'));
    
    // Moodle Overrides (Local defaults)
    define('MOODLE_URL_OVERRIDE', efp_env('MOODLE_URL_OVERRIDE', ''));
    define('MOODLE_AULA_VIRTUAL_URL', efp_env('MOODLE_AULA_VIRTUAL_URL', 'https://aulavirtual.grupoefp.es/'));
    
    // Moodle Database Config (Local)
    define('MOODLE_DB_HOST', efp_env('MOODLE_DB_HOST', 'localhost'));
    define('MOODLE_DB_PORT', efp_env('MOODLE_DB_PORT', '3306'));
    define('MOODLE_DB_USER', efp_env('MOODLE_DB_USER', 'root'));
    define('MOODLE_DB_PASS', efp_env('MOODLE_DB_PASS', ''));
    define('MOODLE_DB_NAME', efp_env('MOODLE_DB_NAME', 'moodle'));
    define('MOODLE_DB_PREFIX', efp_env('MOODLE_DB_PREFIX', 'mdl_'));
    
    try {
        $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error de conexión LOCAL: " . $e->getMessage());
        throw new Exception("Error de conexión LOCAL con la base de datos.");
    }
} elseif ($is_preproduction) {
    // Configuración Preproducción (Plesk) - Prioriza variables de entorno (.env externo)
    define('DB_HOST', efp_env('DB_HOST', 'localhost'));
    define('DB_USER', efp_env('DB_USER', 'pre_gestion'));
    define('DB_PASS', efp_env('DB_PASS', 'Oy0v?ggswFBr6d0~'));
    define('DB_NAME', efp_env('DB_NAME', 'pre_intranet_formacion'));
    
    // Moodle Overrides (Preproduction values)
    define('MOODLE_URL_OVERRIDE', efp_env('MOODLE_URL_OVERRIDE', 'https://pre-aulavirtual.grupoefp.es'));
    define('MOODLE_AULA_VIRTUAL_URL', efp_env('MOODLE_AULA_VIRTUAL_URL', 'https://pre-aulavirtual.grupoefp.es/'));
    
    // Moodle Database Config (Preproduction)
    define('MOODLE_DB_HOST', efp_env('MOODLE_DB_HOST', 'localhost'));
    define('MOODLE_DB_PORT', efp_env('MOODLE_DB_PORT', '3306'));
    define('MOODLE_DB_USER', efp_env('MOODLE_DB_USER', 'pre-aulavirtual'));
    define('MOODLE_DB_PASS', efp_env('MOODLE_DB_PASS', 'Js7~29e1t'));
    define('MOODLE_DB_NAME', efp_env('MOODLE_DB_NAME', 'pre-bdaulavirtual'));
    define('MOODLE_DB_PREFIX', efp_env('MOODLE_DB_PREFIX', 'avefp_'));
    
    try {
        $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error de conexión en PREPRODUCCIÓN: " . $e->getMessage());
        throw new Exception("Servicio temporalmente no disponible. Contacte con soporte técnico.");
    }
} else {
    // Configuración para Producción (Plesk) - Prioriza variables de entorno (.env externo)
    define('DB_HOST', efp_env('DB_HOST', 'localhost'));
    define('DB_USER', efp_env('DB_USER', 'gestion.efp2026'));
    define('DB_PASS', efp_env('DB_PASS', '5g39zT!e4'));
    define('DB_NAME', efp_env('DB_NAME', 'intranet_formacion'));
    
    // Moodle Overrides (Production values)
    define('MOODLE_URL_OVERRIDE', efp_env('MOODLE_URL_OVERRIDE', 'https://aulavirtual.grupoefp.es'));
    define('MOODLE_AULA_VIRTUAL_URL', efp_env('MOODLE_AULA_VIRTUAL_URL', 'https://aulavirtual.grupoefp.es/'));
    
    // Moodle Database Config (Production)
    define('MOODLE_DB_HOST', efp_env('MOODLE_DB_HOST', 'localhost'));
    define('MOODLE_DB_PORT', efp_env('MOODLE_DB_PORT', '3306'));
    define('MOODLE_DB_USER', efp_env('MOODLE_DB_USER', 'aulavirtual_efp'));
    define('MOODLE_DB_PASS', efp_env('MOODLE_DB_PASS', 'EfP@v1rtu4l2024!'));
    define('MOODLE_DB_NAME', efp_env('MOODLE_DB_NAME', 'aulavirtual_efpdb'));
    define('MOODLE_DB_PREFIX', efp_env('MOODLE_DB_PREFIX', 'avefp_'));
    
    try {
        $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error de conexión en PRODUCCIÓN: " . $e->getMessage());
        throw new Exception("Servicio temporalmente no disponible. Contacte con soporte técnico.");
    }
}

// Configurar zona horaria de la conexión a la base de datos (compatibilidad con y sin tablas de zonas cargadas en MySQL)
try {
    $pdo->exec("SET time_zone = 'Europe/Madrid'");
} catch (PDOException $e) {
    $now = new DateTime();
    $mins = $now->getOffset() / 60;
    $sgn = ($mins < 0 ? -1 : 1);
    $mins = abs($mins);
    $hrs = floor($mins / 60);
    $mins -= $hrs * 60;
    $offset = sprintf('%+03d:%02d', $hrs * $sgn, $mins);
    $pdo->exec("SET time_zone = '$offset'");
}

// Cabeceras de seguridad HTTP globales (ISO 27001)
if (!headers_sent()) {
    header("X-Frame-Options: SAMEORIGIN");
    header("X-Content-Type-Options: nosniff");
    header("X-XSS-Protection: 1; mode=block");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Strict-Transport-Security: max-age=31536000; includeSubDomains; preload");
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com data:; img-src 'self' data: blob: https://api.qrserver.com; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; frame-src 'self' blob: data:; worker-src 'self' blob: https://cdn.jsdelivr.net; connect-src 'self' blob: https://cdn.jsdelivr.net https://tessdata.projectnaptha.com; frame-ancestors 'self';");
    header("Permissions-Policy: geolocation=(), camera=(), microphone=(), payment=()");
}

// Inicializar Manejador de Sesiones en Base de Datos (debe hacerse ANTES de session_start)
require_once __DIR__ . '/SessionHandlerDB.php';
if (session_status() === PHP_SESSION_NONE) {
    // Configuración de cookies seguras de sesión
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    
    // Cookie secure sólo si se usa HTTPS
    $is_secure_conn = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    if ($is_secure_conn) {
        ini_set('session.cookie_secure', 1);
    }
    
    // Configurar parámetros de cookie con SameSite Lax (compatible PHP 7.3+)
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $is_secure_conn,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        session_set_cookie_params(0, '/; HttpOnly; SameSite=Lax', '', $is_secure_conn, true);
    }
    
    session_set_save_handler(new SessionHandlerDB($pdo), true);
    session_start();

    // Vinculación de huella de sesión para evitar secuestro de sesión (Hijacking - ISO 27001 A.8.5)
    // Usar exclusivamente REMOTE_ADDR (no cabeceras spoofeables como X-Forwarded-For / Client-IP)
    if (isset($_SESSION['user_id'])) {
        $client_ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $client_ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        // Migración retroactiva para sesiones activas que no tengan guardada la huella
        if (!isset($_SESSION['created_ip'])) {
            $_SESSION['created_ip'] = $client_ip;
        }
        if (!isset($_SESSION['created_ua'])) {
            $_SESSION['created_ua'] = $client_ua;
        }

        // Validar si la IP o el User-Agent han cambiado
        if ($_SESSION['created_ip'] !== $client_ip || $_SESSION['created_ua'] !== $client_ua) {
            session_unset();
            session_destroy();
            header("Location: index.php?timeout=2");
            exit();
        }

        // Regeneración periódica de ID de sesión (cada 15 minutos - 900s)
        if (!isset($_SESSION['session_created'])) {
            $_SESSION['session_created'] = time();
        } elseif (time() - $_SESSION['session_created'] > 900) {
            session_regenerate_id(true);
            $_SESSION['session_created'] = time();
        }
    }
}

// Inicializar token CSRF global para protección en formularios
if (empty($_SESSION['csrf_token'])) {
    try {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $_SESSION['csrf_token'] = bin2hex(openssl_random_pseudo_bytes(32));
    }
}


// Configuración de la aplicación
define('APP_NAME', 'Grupo EFP - Gestión Académica');

if ($is_local) {
    define('APP_URL', 'http://localhost/intranet');
} elseif ($is_preproduction) {
    define('APP_URL', 'https://pre-gestion.grupoefp.es');
} else {
    define('APP_URL', 'https://gestion.grupoefp.es');
}

// Constantes de Roles (RBAC)
if (!defined('ROLE_ADMIN')) define('ROLE_ADMIN', 1);
if (!defined('ROLE_COORD')) define('ROLE_COORD', 2);
if (!defined('ROLE_TUTOR')) define('ROLE_TUTOR', 3);
if (!defined('ROLE_LECTURA')) define('ROLE_LECTURA', 4);
if (!defined('ROLE_COMERCIAL')) define('ROLE_COMERCIAL', 5);
if (!defined('ROLE_JEFE_COMERCIAL')) define('ROLE_JEFE_COMERCIAL', 6);
if (!defined('ROLE_ADMINISTRATIVO')) define('ROLE_ADMINISTRATIVO', 7);
if (!defined('ROLE_FORMADOR')) define('ROLE_FORMADOR', 3);

// Tiempo de expiración de sesión (ej. 30 minutos para ISO 27001)
define('SESSION_TIMEOUT', 1800);

// Verificar expiración de sesión por inactividad
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY'] > SESSION_TIMEOUT)) {
    session_unset();
    session_destroy();
    header("Location: index.php?timeout=1");
    exit();
}
$_SESSION['LAST_ACTIVITY'] = time();

// Función para registrar logs de auditoría con integridad encadenada SHA-256 (ISO/IEC 27001:2022 - A.8.15)
function audit_log($pdo, $accion, $entidad, $entidad_id = null, $datos_antiguos = null, $datos_nuevos = null, $usuario_id = null) {
    static $integrityChecked = false;
    static $hasIntegrityCols = false;

    $uid = $usuario_id;
    if ($uid === null && isset($_SESSION['user_id'])) {
        $uid = $_SESSION['user_id'];
    }

    if (!$integrityChecked) {
        $integrityChecked = true;
        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM audit_log LIKE 'integrity_hash'")->fetch();
            if (!$colCheck) {
                $pdo->exec("ALTER TABLE audit_log ADD COLUMN prev_hash VARCHAR(64) DEFAULT NULL, ADD COLUMN integrity_hash VARCHAR(64) DEFAULT NULL");
            }
            $hasIntegrityCols = true;
        } catch (Throwable $e) {
            $hasIntegrityCols = false;
        }
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 0, 255);

    $old_json = $datos_antiguos ? json_encode($datos_antiguos, JSON_UNESCAPED_UNICODE) : null;
    $new_json = $datos_nuevos ? json_encode($datos_nuevos, JSON_UNESCAPED_UNICODE) : null;

    if ($hasIntegrityCols) {
        try {
            $prevHash = (string)($pdo->query("SELECT integrity_hash FROM audit_log WHERE integrity_hash IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 'GENESIS');
            $payload = implode('|', [$prevHash, (string)$uid, (string)$accion, (string)$entidad, (string)$entidad_id, (string)$old_json, (string)$new_json, $ip]);
            $currHash = hash('sha256', $payload);
            $stmt = $pdo->prepare("INSERT INTO audit_log (usuario_id, accion, entidad, entidad_id, datos_antiguos, datos_nuevos, ip_address, user_agent, prev_hash, integrity_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            return $stmt->execute([$uid, $accion, $entidad, $entidad_id, $old_json, $new_json, $ip, $agent, $prevHash, $currHash]);
        } catch (Throwable $e) {
            // Fallback al esquema clásico si fallara la inserción con hash
        }
    }

    $stmt = $pdo->prepare("INSERT INTO audit_log (usuario_id, accion, entidad, entidad_id, datos_antiguos, datos_nuevos, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    return $stmt->execute([
        $uid,
        $accion,
        $entidad,
        $entidad_id,
        $old_json,
        $new_json,
        $ip,
        $agent
    ]);
}

/**
 * Protege la cuenta principal del Super-Administrador (id = 1 / username = 'admin').
 * Devuelve true si otro usuario distinto intenta modificar/tocar dicha cuenta.
 */
if (!function_exists('is_protected_superadmin_target')) {
    function is_protected_superadmin_target($targetUserId, $pdo = null) {
        $tid = (int)$targetUserId;
        $actorId = (int)($_SESSION['user_id'] ?? 0);
        if ($tid <= 0) return false;

        $isSuperAdmin = ($tid === 1);
        if (!$isSuperAdmin && $pdo) {
            try {
                $st = $pdo->prepare("SELECT username FROM usuarios WHERE id = ? LIMIT 1");
                $st->execute([$tid]);
                $uname = strtolower(trim((string)$st->fetchColumn()));
                if ($uname === 'admin') {
                    $isSuperAdmin = true;
                }
            } catch (Exception $e) {}
        }

        return ($isSuperAdmin && $actorId !== $tid);
    }
}

?>
