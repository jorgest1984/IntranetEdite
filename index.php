<?php
// index.php
require_once 'includes/config.php';
require_once 'includes/TotpHelper.php';
TotpHelper::ensureSecurityColumns($pdo);

// ===========================================================
// MIGRACIÓN SEGURA — nunca borra registros ni la tabla
// Usa CREATE IF NOT EXISTS + ALTER ADD COLUMN (idempotentes)
// ===========================================================

// Paso 1: Crear tabla si no existe (con esquema correcto)
try {
    $pdo->query("CREATE TABLE IF NOT EXISTS `login_attempts` (
        `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `ip_address`    VARCHAR(45)  NOT NULL,
        `username`      VARCHAR(150) NOT NULL,
        `attempt_unix`  INT UNSIGNED NOT NULL DEFAULT 0
                        COMMENT 'PHP time() — sin zonas horarias',
        `is_successful` TINYINT(1)   NOT NULL DEFAULT 0,
        KEY `idx_lock` (`ip_address`, `username`, `attempt_unix`, `is_successful`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {}

// Paso 2: Si la tabla existía con esquema antiguo, añadir la columna nueva
// (falla silenciosamente si la columna ya existe — comportamiento correcto)
try {
    $pdo->query("ALTER TABLE `login_attempts`
                 ADD COLUMN `attempt_unix` INT UNSIGNED NOT NULL DEFAULT 0
                 COMMENT 'PHP time()' AFTER `username`");
} catch (PDOException $e) {}

// Paso 3: audit_log — usuario_id puede ser NULL
try {
    $pdo->query("ALTER TABLE `audit_log` MODIFY COLUMN `usuario_id` INT(11) NULL");
} catch (PDOException $e) {}

$error = '';


// Constantes de bloqueo (ajustadas para redes compartidas de oficina)
define('MAX_INTENTOS',      10);
define('VENTANA_SEGUNDOS',  900); // 15 minutos

// Si ya está logueado, redirigir al home o comerciales según rol
if (isset($_SESSION['user_id'])) {
    if (isset($_SESSION['rol_id']) && in_array($_SESSION['rol_id'], [ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL])) {
        header("Location: comerciales.php");
    } else {
        header("Location: home.php");
    }
    exit();
}

// Cancelar verificación 2FA pendiente
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['cancel_2fa'])) {
    unset($_SESSION['pending_2fa']);
}

// Procesar verificación en dos pasos (2FA - Google Authenticator / Código de recuperación)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['verify_2fa'])) {
    usleep(250000);
    $csrf_token = $_POST['csrf_token'] ?? '';
    $pending = $_SESSION['pending_2fa'] ?? null;

    if (!isset($_SESSION['csrf_token']) || empty($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $error = "Error de seguridad (CSRF). Por favor, refresque la página e inténtelo de nuevo.";
    } elseif (!$pending || ($pending['expires_at'] ?? 0) < time()) {
        unset($_SESSION['pending_2fa']);
        $error = "La verificación en dos pasos ha caducado. Por favor, inicie sesión de nuevo.";
    } else {
        $code = trim($_POST['totp_code'] ?? '');
        try {
            $st2fa = $pdo->prepare("SELECT id, username, totp_secret, totp_enabled, totp_recovery_codes, session_version, activo FROM usuarios WHERE id = ? LIMIT 1");
            $st2fa->execute([(int)$pending['user_id']]);
            $u2fa = $st2fa->fetch(PDO::FETCH_ASSOC);

            $valid2fa = false;
            $usedRecovery = false;
            if ($u2fa && (int)$u2fa['activo'] === 1 && !empty($u2fa['totp_secret'])) {
                if (TotpHelper::verifyCode($u2fa['totp_secret'], $code, 1)) {
                    $valid2fa = true;
                } else {
                    $recRes = TotpHelper::verifyAndConsumeRecoveryCode($code, $u2fa['totp_recovery_codes'] ?? null);
                    if ($recRes['valid']) {
                        $valid2fa = true;
                        $usedRecovery = true;
                        $pdo->prepare("UPDATE usuarios SET totp_recovery_codes = ? WHERE id = ?")
                            ->execute([$recRes['remaining_json'], (int)$u2fa['id']]);
                    }
                }
            }

            if ($valid2fa) {
                $ip_address = $pending['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
                $ahora = time();
                $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")
                    ->execute([strtolower($pending['username'])]);

                session_regenerate_id(true);
                $_SESSION['user_id']         = $pending['user_id'];
                $_SESSION['username']        = $pending['username'];
                $_SESSION['nombre_completo'] = $pending['nombre_completo'];
                $_SESSION['rol_id']          = $pending['rol_id'];
                $_SESSION['rol_nombre']      = $pending['rol_nombre'];
                $_SESSION['centro_id']       = $pending['centro_id'];
                $_SESSION['session_version'] = (int)($u2fa['session_version'] ?? 1);
                $_SESSION['created_ip']      = $ip_address;
                $_SESSION['created_ua']      = $_SERVER['HTTP_USER_AGENT'] ?? '';
                $_SESSION['session_created'] = $ahora;
                $_SESSION['_auth_last_active_check'] = $ahora;
                unset($_SESSION['pending_2fa']);

                $pdo->prepare("UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?")->execute([$pending['user_id']]);
                try {
                    $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempt_unix, is_successful) VALUES (?, ?, ?, 1)")
                        ->execute([$ip_address, strtolower($pending['username']), $ahora]);
                } catch (PDOException $e) {}

                audit_log($pdo, $usedRecovery ? 'LOGIN_2FA_RECOVERY_USED' : 'LOGIN_2FA_SUCCESS', 'sesion', $pending['user_id'], null, ['ip' => $ip_address], $pending['user_id']);

                if (in_array($pending['rol_id'], [ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL])) {
                    header("Location: comerciales.php");
                } else {
                    header("Location: home.php");
                }
                exit();
            } else {
                $_SESSION['pending_2fa']['attempts'] = ((int)($pending['attempts'] ?? 0)) + 1;
                $att = $_SESSION['pending_2fa']['attempts'];
                audit_log($pdo, 'LOGIN_2FA_FAILED', 'sesion', $pending['user_id'], null, ['ip' => $pending['ip'] ?? '', 'attempt' => $att], $pending['user_id']);
                if ($att >= 5) {
                    unset($_SESSION['pending_2fa']);
                    $error = "Demasiados intentos de verificación en dos pasos. Por seguridad, inicia sesión de nuevo.";
                } else {
                    $rest = 5 - $att;
                    $error = "Código 2FA incorrecto. Te queda" . ($rest > 1 ? "n " : " ") . $rest . " intento" . ($rest > 1 ? "s" : "") . ".";
                }
            }
        } catch (Throwable $e) {
            $error = "Error al verificar el código 2FA. Inténtalo de nuevo.";
        }
    }
}

// Procesar formulario de login
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['login'])) {

    usleep(250000); // 0.25s anti-timing attack

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $inputUser = strtolower($username);

    if (empty($username) || empty($password)) {
        $error = "Por favor, introduce usuario y contraseña.";
    } else {
        // Validar token CSRF
        $csrf_token = $_POST['csrf_token'] ?? '';
        if (!isset($_SESSION['csrf_token']) || empty($csrf_token) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
            $error = "Error de seguridad (CSRF). Por favor, refresque la página e inténtelo de nuevo.";
        } else {
            try {
                // Obtener IP real (compatible con balanceadores / Plesk)
                $ip_address = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
                if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                    $ip_address = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
                } elseif (!empty($_SERVER['HTTP_CLIENT_IP'])) {
                    $ip_address = $_SERVER['HTTP_CLIENT_IP'];
                }

                // ============================================================
                // BLOQUEO — timestamps Unix, inmune a zonas horarias
                // Nivel 1: IP global  (≥15 fallos cualquier cuenta en 15 min)
                // Nivel 2: IP+cuenta  (≥6 fallos mismo usuario en 15 min)
                // ============================================================
                $ahora = time();
                $desde = $ahora - VENTANA_SEGUNDOS;

                // ── Nivel 1: bloqueo por IP ──────────────────────────────────
                $st_ip = $pdo->prepare("
                    SELECT COUNT(*) FROM login_attempts
                    WHERE ip_address    = ?
                      AND is_successful = 0
                      AND attempt_unix  > ?
                ");
                $st_ip->execute([$ip_address, $desde]);
                $fallos_ip = (int) $st_ip->fetchColumn();

                if ($fallos_ip >= 100) {
                    // IP bloqueada globalmente (umbral alto para no bloquear redes compartidas de oficina)
                    $error = "Acceso bloqueado por seguridad (demasiados intentos desde esta red). Inténtelo de nuevo en 15 minutos.";

                } else {
                    // ── Nivel 2: bloqueo por IP + usuario ───────────────────
                    $st_count = $pdo->prepare("
                        SELECT COUNT(*) FROM login_attempts
                        WHERE ip_address    = ?
                          AND username      = ?
                          AND is_successful = 0
                          AND attempt_unix  > ?
                    ");
                    $st_count->execute([$ip_address, $inputUser, $desde]);
                    $fallos = (int) $st_count->fetchColumn();

                    if ($fallos >= MAX_INTENTOS) {
                        // Cuenta bloqueada para este usuario — calcular tiempo restante
                        $st_first = $pdo->prepare("
                            SELECT MIN(attempt_unix) FROM login_attempts
                            WHERE ip_address    = ?
                              AND username      = ?
                              AND is_successful = 0
                              AND attempt_unix  > ?
                        ");
                        $st_first->execute([$ip_address, $inputUser, $desde]);
                        $primer_fallo  = (int) $st_first->fetchColumn();
                        $desbloqueo    = $primer_fallo + VENTANA_SEGUNDOS;
                        $segundos_left = max(0, $desbloqueo - $ahora);
                        $minutos_left  = (int) ceil($segundos_left / 60);
                        $error = "Acceso bloqueado por seguridad. Inténtelo de nuevo en {$minutos_left} minuto" . ($minutos_left != 1 ? "s" : "") . ".";

                    } else {
                        // ── Sin bloqueo: verificar credenciales por usuario o email ──
                        $stmt = $pdo->prepare("
                            SELECT u.*, r.nombre as rol_nombre 
                            FROM usuarios u 
                            INNER JOIN roles r ON u.rol_id = r.id 
                            WHERE (LOWER(u.username) = ? OR LOWER(u.email) = ?) 
                              AND u.activo = 1 
                            LIMIT 1
                        ");
                        $stmt->execute([$inputUser, $inputUser]);
                        $user = $stmt->fetch();

                        if ($user && password_verify($password, $user['password_hash'])) {
                            $apellidos = $user['apellidos'] ?? (($user['primer_apellido'] ?? '') . ' ' . ($user['segundo_apellido'] ?? ''));
                            $nombreCompleto = trim($user['nombre'] . ' ' . trim($apellidos));

                            // Si el usuario tiene 2FA activado, exigir segundo factor antes de abrir sesión
                            if (!empty($user['totp_enabled']) && !empty($user['totp_secret'])) {
                                session_regenerate_id(true);
                                $_SESSION['pending_2fa'] = [
                                    'user_id'         => (int)$user['id'],
                                    'username'        => $user['username'],
                                    'nombre_completo' => $nombreCompleto,
                                    'rol_id'          => (int)$user['rol_id'],
                                    'rol_nombre'      => $user['rol_nombre'],
                                    'centro_id'       => $user['centro_id'] ?? null,
                                    'ip'              => $ip_address,
                                    'expires_at'      => time() + 300,
                                    'attempts'        => 0
                                ];
                            } else {
                                // ✅ LOGIN CORRECTO — limpiar intentos fallidos
                                $pdo->prepare("DELETE FROM login_attempts WHERE (username = ? OR username = ?)")
                                    ->execute([$inputUser, strtolower($user['username'])]);

                                session_regenerate_id(true);

                                $_SESSION['user_id']         = $user['id'];
                                $_SESSION['username']        = $user['username'];
                                $_SESSION['nombre_completo'] = $nombreCompleto;
                                $_SESSION['rol_id']          = $user['rol_id'];
                                $_SESSION['rol_nombre']      = $user['rol_nombre'];
                                $_SESSION['centro_id']       = $user['centro_id'] ?? null;
                                $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
                                
                                // Guardar huella de sesión para evitar secuestro (Hijacking)
                                $_SESSION['created_ip']      = $ip_address;
                                $_SESSION['created_ua']      = $_SERVER['HTTP_USER_AGENT'] ?? '';
                                $_SESSION['session_created'] = time();
                                $_SESSION['_auth_last_active_check'] = time();

                                $pdo->prepare("UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?")->execute([$user['id']]);

                                try {
                                    $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempt_unix, is_successful) VALUES (?, ?, ?, 1)")
                                        ->execute([$ip_address, strtolower($user['username']), $ahora]);
                                } catch (PDOException $e) {}
                                audit_log($pdo, 'LOGIN_SUCCESS', 'sesion', $user['id'], null, ['ip' => $ip_address]);

                                if (in_array($user['rol_id'], [ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL])) {
                                    header("Location: comerciales.php");
                                } else {
                                    header("Location: home.php");
                                }
                                exit();
                            }

                        } else {
                            // ❌ LOGIN INCORRECTO — registrar fallo
                            $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempt_unix, is_successful) VALUES (?, ?, ?, 0)")
                                ->execute([$ip_address, $inputUser, $ahora]);

                            $restantes = MAX_INTENTOS - ($fallos + 1);

                            if ($restantes <= 0) {
                                $error = "Acceso bloqueado por seguridad. Inténtelo de nuevo en 15 minutos.";
                            } else {
                                $error = "Usuario o contraseña incorrectos. Le queda" . ($restantes > 1 ? "n " : " ") . $restantes . " intento" . ($restantes > 1 ? "s" : "") . ".";
                            }

                            if ($user) {
                                audit_log($pdo, 'LOGIN_FAILED', 'sesion', $user['id'], null, ['ip' => $ip_address, 'username' => $username], $user['id']);
                            } else {
                                audit_log($pdo, 'LOGIN_FAILED_UNKNOWN', 'sesion', null, null, ['ip' => $ip_address, 'username' => $username], null);
                            }
                        }
                    } // fin nivel 2
                } // fin nivel 1
            } catch (PDOException $e) {
                $error = "Error del sistema. Por favor, contacte con el administrador.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Acceso - <?= APP_NAME ?></title>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        body {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100dvh;
            background:
                radial-gradient(ellipse 70% 55% at 15% 10%, rgba(0, 108, 228, 0.13) 0%, transparent 60%),
                radial-gradient(ellipse 60% 50% at 88% 85%, rgba(14, 165, 233, 0.12) 0%, transparent 58%),
                radial-gradient(ellipse 45% 45% at 80% 15%, rgba(79, 70, 229, 0.08) 0%, transparent 55%),
                #f4f7fb;
            margin: 0;
            overflow-x: hidden;
            overflow-y: auto;
            padding: 1.25rem;
            box-sizing: border-box;
        }
        @media (max-width: 480px) {
            .login-container {
                padding: 2rem 1.35rem !important;
                border-radius: 20px !important;
            }
            .login-logo {
                width: 150px !important;
            }
            .form-control {
                font-size: 16px !important;
            }
        }
        
        .bg-shapes {
            position: absolute;
            inset: 0;
            z-index: -1;
            overflow: hidden;
            background-image: radial-gradient(rgba(0, 108, 228, 0.16) 1px, transparent 1px);
            background-size: 28px 28px;
            opacity: 0.25;
        }
        .shape1 {
            position: absolute;
            width: 620px;
            height: 620px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(0, 108, 228, 0.14) 0%, rgba(0, 108, 228, 0) 70%);
            top: -180px;
            right: -160px;
            animation: float 20s infinite ease-in-out alternate;
        }
        .shape2 {
            position: absolute;
            width: 520px;
            height: 520px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(14, 165, 233, 0.12) 0%, rgba(14, 165, 233, 0) 70%);
            bottom: -140px;
            left: -140px;
            animation: float 16s infinite ease-in-out alternate-reverse;
        }
        @keyframes float {
            0% { transform: translate(0, 0); }
            100% { transform: translate(-30px, 30px); }
        }

        .login-container {
            width: 100%;
            max-width: 430px;
            padding: 2.75rem 2.5rem;
            background: rgba(255, 255, 255, 0.88);
            border-radius: 24px;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.04), 0 28px 60px -16px rgba(15, 23, 42, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(20px) saturate(180%);
            -webkit-backdrop-filter: blur(20px) saturate(180%);
            animation: fadeInBody 0.55s cubic-bezier(0.22, 1, 0.36, 1) forwards;
            position: relative;
            overflow: hidden;
        }

        .login-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #006ce4 0%, #0ea5e9 50%, #4f46e5 100%);
            background-size: 200% 200%;
            animation: loginAccentFlow 5s ease infinite;
        }
        @keyframes loginAccentFlow {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }
        
        .login-header {
            text-align: center;
            margin-bottom: 2rem;
        }
        
        .login-header h1 {
            font-size: 1.55rem;
            font-weight: 800;
            letter-spacing: -0.03em;
            margin: 0.75rem 0 0 0;
            color: var(--text-color);
        }
        
        .login-header p {
            color: var(--text-muted);
            font-size: 0.9rem;
            margin-top: 0.4rem;
            font-weight: 500;
        }
        
        .login-logo {
            width: 185px;
            height: auto;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1rem;
            overflow: hidden;
        }
        .login-logo img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .form-group {
            margin-bottom: 1.25rem;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 0.45rem;
            font-weight: 600;
            font-size: 0.82rem;
            color: #334155;
            letter-spacing: 0.01em;
        }
        
        .form-control {
            width: 100%;
            padding: 0.85rem 1rem !important;
            background-color: rgba(248, 250, 252, 0.9) !important;
            border: 1.5px solid rgba(148, 163, 184, 0.35) !important;
            border-radius: 12px !important;
            color: #0f172a !important;
            font-family: inherit;
            font-size: 0.95rem !important;
            transition: all 0.2s ease !important;
            box-sizing: border-box;
        }
        
        .form-control:focus {
            outline: none !important;
            border-color: #006ce4 !important;
            box-shadow: 0 0 0 4px rgba(0, 108, 228, 0.14) !important;
            background-color: #ffffff !important;
        }
        
        .btn-login {
            width: 100%;
            padding: 0.9rem 1rem;
            background: linear-gradient(135deg, #006ce4 0%, #2563eb 100%);
            color: white;
            border: none;
            border-radius: 12px;
            font-weight: 700;
            font-size: 0.98rem;
            letter-spacing: -0.01em;
            cursor: pointer;
            transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
            box-shadow: 0 6px 18px -4px rgba(0, 108, 228, 0.42), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            margin-top: 0.75rem;
        }
        
        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px -6px rgba(0, 108, 228, 0.5);
            background: linear-gradient(135deg, #0077f5 0%, #1d4ed8 100%);
        }

        .btn-login:active {
            transform: translateY(0) scale(0.99);
        }
        
        .alert {
            padding: 0.75rem 1rem;
            border-radius: 8px;
            margin-bottom: 1.5rem;
            font-size: 0.875rem;
            border-left: 4px solid;
            animation: slideIn 0.3s ease-out;
        }
        
        .alert-error {
            background-color: rgba(239, 68, 68, 0.1);
            color: #f87171;
            border-left-color: #ef4444;
        }
        
        .alert-info {
            background-color: rgba(59, 130, 246, 0.1);
            color: #60a5fa;
            border-left-color: #3b82f6;
        }

        .security-badge {
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: 2rem;
            font-size: 0.75rem;
            color: var(--text-muted);
            gap: 0.5rem;
        }
        
        .security-badge svg {
            width: 16px;
            height: 16px;
            fill: currentColor;
        }
    </style>
</head>
<body>
    <div class="bg-shapes">
        <div class="shape1"></div>
        <div class="shape2"></div>
    </div>

    <div class="login-container">
        <div class="login-header">
            <div class="login-logo">
                <img src="img/logo_efp.png" alt="Grupo EFP Logo">
            </div>
            <h1>Acceso al Sistema</h1>
            <p>Grupo EFP - Gestión Académica</p>
        </div>
        
        <?php if (!empty($error)) { ?>
            <div class="alert alert-error">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php } ?>
        
        <?php if (isset($_GET['timeout'])) { ?>
            <div class="alert alert-info">
                <?php if ($_GET['timeout'] == '2') { ?>
                    Acceso cerrado por seguridad (cambio de red o navegador detectado). Por favor, vuelva a identificarse.
                <?php } else { ?>
                    La sesión ha expirado por inactividad. Por favor, vuelva a identificarse.
                <?php } ?>
            </div>
        <?php } ?>
        
        <?php if (isset($_GET['logout'])) { ?>
            <div class="alert alert-info">
                Sesión cerrada correctamente.
            </div>
        <?php } ?>

        <?php
        $show2faForm = !empty($_SESSION['pending_2fa']) && (($_SESSION['pending_2fa']['expires_at'] ?? 0) >= time());
        if (!$show2faForm && isset($_SESSION['pending_2fa'])) {
            unset($_SESSION['pending_2fa']);
        }
        ?>

        <?php if ($show2faForm) { ?>
        <div class="alert alert-info" style="margin-bottom: 1rem;">
            <strong>🔐 Verificación en dos pasos (2FA)</strong><br>
            Introduce el código de 6 dígitos de tu app <em>Google Authenticator</em> (o un código de recuperación) para <strong><?= htmlspecialchars($_SESSION['pending_2fa']['username']) ?></strong>.
        </div>
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <div class="form-group">
                <label for="totp_code">Código de verificación</label>
                <input type="text" id="totp_code" name="totp_code" class="form-control" placeholder="000000 o XXXX-XXXX" required autofocus autocomplete="one-time-code" style="text-align: center; font-size: 1.25rem; letter-spacing: 0.25rem; font-weight: 700;">
            </div>
            <button type="submit" name="verify_2fa" class="btn-login">Verificar y Entrar</button>
        </form>
        <form method="POST" action="" style="margin-top: 0.75rem; text-align: center;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <button type="submit" name="cancel_2fa" style="background: none; border: none; color: #64748b; font-size: 0.85rem; cursor: pointer; text-decoration: underline;">← Cancelar y volver al inicio de sesión</button>
        </form>
        <?php } else { ?>
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <div class="form-group">
                <label for="username">Usuario</label>
                <input type="text" id="username" name="username" class="form-control" placeholder="Introduzca su usuario" required autofocus autocomplete="username">
            </div>
            
            <div class="form-group">
                <label for="password">Contraseña</label>
                <input type="password" id="password" name="password" class="form-control" placeholder="Introduzca su contraseña" required autocomplete="current-password">
            </div>
            
            <button type="submit" name="login" class="btn-login">Iniciar Sesión</button>
        </form>
        <?php } ?>
        
        <div class="security-badge">
            <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
            <span>Acceso Seguro y Auditado</span>
        </div>
    </div>
</body>
</html>
