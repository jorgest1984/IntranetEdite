<?php
// mi_seguridad.php - Seguridad de mi cuenta: 2FA (Google Authenticator), Contraseña y Sesiones
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/TotpHelper.php';

TotpHelper::ensureSecurityColumns($pdo);

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$isImpersonating = !empty($_SESSION['impersonator_id']);

$success = '';
$error = '';
$newRecoveryCodes = null;

// Cargar datos actuales del usuario
$stUser = $pdo->prepare("SELECT id, username, nombre, apellidos, email, password_hash, totp_secret, totp_enabled, totp_recovery_codes, session_version FROM usuarios WHERE id = ? LIMIT 1");
$stUser->execute([$currentUserId]);
$me = $stUser->fetch(PDO::FETCH_ASSOC);

if (!$me) {
    header("Location: logout.php");
    exit();
}

// Procesar acciones POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $csrf = $_POST['csrf_token'] ?? '';
    if (empty($csrf) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
        $error = "Error de seguridad (CSRF). Por favor, recarga la página e inténtalo de nuevo.";
    } elseif ($isImpersonating) {
        $error = "No puedes modificar la seguridad ni el 2FA mientras estás suplantando otra cuenta.";
    } else {
        $action = $_POST['action'];

        // 1. Activar 2FA
        if ($action === 'enable_2fa') {
            $currentPass = $_POST['current_password'] ?? '';
            $code = trim($_POST['totp_code'] ?? '');
            $pendingSecret = $_SESSION['setup_2fa_secret'] ?? '';

            if (empty($pendingSecret)) {
                $error = "La sesión de configuración 2FA ha caducado. Recarga la página e inténtalo de nuevo.";
            } elseif (!password_verify($currentPass, $me['password_hash'])) {
                $error = "La contraseña actual es incorrecta.";
                audit_log($pdo, 'USER_2FA_ENABLE_FAILED', 'usuarios', $currentUserId, null, ['motivo' => 'password_incorrecta']);
            } elseif (!TotpHelper::verifyCode($pendingSecret, $code, 1)) {
                $error = "El código de 6 dígitos no es válido. Comprueba la hora de tu móvil y vuelve a intentarlo.";
                audit_log($pdo, 'USER_2FA_ENABLE_FAILED', 'usuarios', $currentUserId, null, ['motivo' => 'codigo_invalido']);
            } else {
                $rec = TotpHelper::generateRecoveryCodes(8);
                $newVer = ((int)($me['session_version'] ?? 1)) + 1;
                $pdo->prepare("UPDATE usuarios SET totp_secret = ?, totp_enabled = 1, totp_recovery_codes = ?, session_version = ? WHERE id = ?")
                    ->execute([$pendingSecret, $rec['hashes_json'], $newVer, $currentUserId]);
                $_SESSION['session_version'] = $newVer;
                unset($_SESSION['setup_2fa_secret']);

                audit_log($pdo, 'USER_2FA_ENABLED', 'usuarios', $currentUserId, null, ['username' => $me['username']]);
                $newRecoveryCodes = $rec['plain'];
                $success = "Autenticación en dos pasos (2FA) activada correctamente. Se han cerrado el resto de sesiones activas. Guarda los códigos de recuperación en un lugar seguro.";

                // Refrescar registro
                $stUser->execute([$currentUserId]);
                $me = $stUser->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 2. Regenerar códigos de recuperación
        if ($action === 'regen_recovery') {
            $currentPass = $_POST['current_password'] ?? '';
            $code = trim($_POST['totp_code'] ?? '');

            if (empty($me['totp_enabled']) || empty($me['totp_secret'])) {
                $error = "El 2FA no está activado en tu cuenta.";
            } elseif (!password_verify($currentPass, $me['password_hash'])) {
                $error = "La contraseña actual es incorrecta.";
            } elseif (!TotpHelper::verifyCode($me['totp_secret'], $code, 1)) {
                $error = "El código 2FA de 6 dígitos es incorrecto.";
            } else {
                $rec = TotpHelper::generateRecoveryCodes(8);
                $pdo->prepare("UPDATE usuarios SET totp_recovery_codes = ? WHERE id = ?")
                    ->execute([$rec['hashes_json'], $currentUserId]);
                audit_log($pdo, 'USER_2FA_RECOVERY_REGEN', 'usuarios', $currentUserId, null, ['username' => $me['username']]);
                $newRecoveryCodes = $rec['plain'];
                $success = "Se han generado 8 nuevos códigos de recuperación. Los códigos anteriores han quedado invalidados.";

                $stUser->execute([$currentUserId]);
                $me = $stUser->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 3. Desactivar 2FA
        if ($action === 'disable_2fa') {
            $currentPass = $_POST['current_password'] ?? '';
            $code = trim($_POST['totp_code'] ?? '');

            if (empty($me['totp_enabled']) || empty($me['totp_secret'])) {
                $error = "El 2FA ya está desactivado.";
            } elseif (!password_verify($currentPass, $me['password_hash'])) {
                $error = "La contraseña actual es incorrecta.";
            } elseif (!TotpHelper::verifyCode($me['totp_secret'], $code, 1)) {
                $error = "El código 2FA de 6 dígitos es incorrecto.";
            } else {
                $pdo->prepare("UPDATE usuarios SET totp_secret = NULL, totp_enabled = 0, totp_recovery_codes = NULL WHERE id = ?")
                    ->execute([$currentUserId]);
                audit_log($pdo, 'USER_2FA_DISABLED', 'usuarios', $currentUserId, null, ['username' => $me['username']]);
                $success = "Autenticación en dos pasos (2FA) desactivada.";

                $stUser->execute([$currentUserId]);
                $me = $stUser->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 4. Cambiar contraseña propia (con contraseña actual obligatoria + revocación de otras sesiones)
        if ($action === 'change_password') {
            $currentPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confirmPass = $_POST['confirm_password'] ?? '';

            if (!password_verify($currentPass, $me['password_hash'])) {
                $error = "La contraseña actual es incorrecta.";
                audit_log($pdo, 'USER_PASSWORD_CHANGE_FAILED', 'usuarios', $currentUserId, null, ['motivo' => 'password_actual_incorrecta']);
            } elseif ($newPass !== $confirmPass) {
                $error = "La nueva contraseña y su confirmación no coinciden.";
            } elseif (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&#._\-]).{12,}$/', $newPass)) {
                $error = "La nueva contraseña debe tener al menos 12 caracteres e incluir mayúscula, minúscula, número y símbolo (@$!%*?&#._-).";
            } elseif (password_verify($newPass, $me['password_hash'])) {
                $error = "La nueva contraseña no puede ser igual a la actual.";
            } else {
                $newHash = password_hash($newPass, PASSWORD_BCRYPT);
                $newVer = ((int)($me['session_version'] ?? 1)) + 1;
                $pdo->prepare("UPDATE usuarios SET password_hash = ?, session_version = ? WHERE id = ?")
                    ->execute([$newHash, $newVer, $currentUserId]);
                $_SESSION['session_version'] = $newVer;
                session_regenerate_id(true);

                audit_log($pdo, 'USER_PASSWORD_CHANGED', 'usuarios', $currentUserId, null, ['username' => $me['username'], 'otras_sesiones_revocadas' => true]);
                $success = "Contraseña actualizada correctamente. Se han cerrado todas las demás sesiones abiertas en otros dispositivos.";

                $stUser->execute([$currentUserId]);
                $me = $stUser->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 5. Cerrar todas las demás sesiones activas
        if ($action === 'revoke_sessions') {
            $newVer = ((int)($me['session_version'] ?? 1)) + 1;
            $pdo->prepare("UPDATE usuarios SET session_version = ? WHERE id = ?")
                ->execute([$newVer, $currentUserId]);
            $_SESSION['session_version'] = $newVer;
            session_regenerate_id(true);

            audit_log($pdo, 'USER_SESSIONS_REVOKED', 'usuarios', $currentUserId, null, ['username' => $me['username']]);
            $success = "Se han cerrado todas las demás sesiones activas de tu cuenta. Solo permanece abierta esta sesión.";

            $stUser->execute([$currentUserId]);
            $me = $stUser->fetch(PDO::FETCH_ASSOC);
        }
    }
}

$is2faEnabled = !empty($me['totp_enabled']) && !empty($me['totp_secret']);
$remainingCodesCount = 0;
if ($is2faEnabled && !empty($me['totp_recovery_codes'])) {
    $decodedCodes = json_decode($me['totp_recovery_codes'], true);
    if (is_array($decodedCodes)) {
        $remainingCodesCount = count($decodedCodes);
    }
}

// Preparar secreto de configuración si aún no está activado
$setupSecret = '';
$qrUrl = '';
if (!$is2faEnabled) {
    if (empty($_SESSION['setup_2fa_secret'])) {
        $_SESSION['setup_2fa_secret'] = TotpHelper::generateSecret(20);
    }
    $setupSecret = $_SESSION['setup_2fa_secret'];
    $otpUri = TotpHelper::getOtpAuthUri('Grupo EFP Intranet', $me['username'], $setupSecret);
    $qrUrl = TotpHelper::getQrUrl($otpUri, 210);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi Seguridad y 2FA - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .sec-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 1.5rem; margin-top: 1.25rem; }
        .sec-card { background: var(--card-bg, #fff); border: 1px solid var(--border-color, #e2e8f0); border-radius: 16px; padding: 1.5rem; box-shadow: 0 2px 10px rgba(15,23,42,0.04); }
        .sec-card h2 { margin: 0 0 0.35rem; font-size: 1.1rem; font-weight: 800; color: var(--text-color, #0f172a); display: flex; align-items: center; gap: 0.5rem; }
        .sec-card p.desc { margin: 0 0 1.25rem; font-size: 0.85rem; color: var(--text-muted, #64748b); line-height: 1.45; }
        .sec-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: 0.75rem; font-weight: 700; }
        .sec-badge.on { background: rgba(16,185,129,0.12); color: #059669; border: 1px solid rgba(16,185,129,0.3); }
        .sec-badge.off { background: rgba(245,158,11,0.12); color: #b45309; border: 1px solid rgba(245,158,11,0.3); }
        .sec-field { margin-bottom: 0.9rem; }
        .sec-field label { display: block; font-size: 0.78rem; font-weight: 700; color: var(--text-muted, #475569); margin-bottom: 0.35rem; text-transform: uppercase; letter-spacing: 0.03em; }
        .sec-field input { width: 100%; padding: 0.65rem 0.85rem; border: 1px solid var(--border-color, #cbd5e1); border-radius: 10px; font-size: 0.9rem; background: var(--input-bg, #fff); color: var(--text-color, #0f172a); box-sizing: border-box; }
        .qr-box { display: flex; gap: 1.25rem; align-items: center; flex-wrap: wrap; background: rgba(37,99,235,0.04); border: 1px dashed rgba(37,99,235,0.28); border-radius: 14px; padding: 1rem; margin-bottom: 1.25rem; }
        .qr-box img { width: 170px; height: 170px; border-radius: 10px; background: #fff; padding: 8px; border: 1px solid #e2e8f0; }
        .secret-code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.95rem; font-weight: 700; letter-spacing: 0.08em; background: #f1f5f9; color: #0f172a; padding: 0.5rem 0.75rem; border-radius: 8px; display: inline-block; word-break: break-all; }
        .recovery-box { background: #fffbeb; border: 1px solid #fcd34d; border-radius: 14px; padding: 1.25rem; margin-bottom: 1.5rem; }
        .recovery-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(125px, 1fr)); gap: 0.5rem; margin: 0.85rem 0; }
        .recovery-code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.9rem; font-weight: 700; background: #fff; border: 1px solid #fde68a; border-radius: 8px; padding: 0.45rem 0.6rem; text-align: center; color: #78350f; }
        .alert-banner { padding: 0.9rem 1.1rem; border-radius: 12px; margin-bottom: 1.25rem; font-size: 0.9rem; font-weight: 600; }
        .alert-banner.ok { background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; }
        .alert-banner.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
        .btn-danger-soft { background: rgba(239,68,68,0.1); color: #dc2626; border: 1px solid rgba(239,68,68,0.28); padding: 0.6rem 1.1rem; border-radius: 10px; font-weight: 700; font-size: 0.85rem; cursor: pointer; }
        .btn-danger-soft:hover { background: rgba(239,68,68,0.18); }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div class="page-title">
                <h1>🔐 Seguridad de Mi Cuenta y 2FA</h1>
                <p>Protección con Google Authenticator (TOTP), contraseña segura y control de sesiones para <strong><?= htmlspecialchars($me['username']) ?></strong></p>
            </div>
            <a href="usuarios.php" class="btn btn-glass" style="border: 1px solid var(--border-color);">← Volver a Usuarios / Perfil</a>
        </header>

        <?php if ($success): ?>
            <div class="alert-banner ok">✅ <?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert-banner err">❌ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($newRecoveryCodes): ?>
            <div class="recovery-box">
                <div style="font-weight: 800; color: #92400e; font-size: 1rem;">⚠️ Guarda estos códigos de recuperación ahora (solo se muestran una vez)</div>
                <p style="margin: 0.35rem 0 0; font-size: 0.84rem; color: #78350f;">Si alguna vez pierdes el móvil, podrás usar cualquiera de estos 8 códigos de un solo uso en la pantalla de login en lugar del código de 6 dígitos.</p>
                <div class="recovery-grid" id="recoveryCodesGrid">
                    <?php foreach ($newRecoveryCodes as $rc): ?>
                        <div class="recovery-code"><?= htmlspecialchars($rc) ?></div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-primary" onclick="copyRecoveryCodes()" style="font-size: 0.82rem; padding: 0.45rem 0.9rem;">📋 Copiar todos los códigos</button>
            </div>
        <?php endif; ?>

        <div class="sec-grid">
            <!-- TARJETA 1: 2FA -->
            <section class="sec-card">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:0.5rem;">
                    <h2>📱 Autenticación en Dos Pasos (2FA)</h2>
                    <?php if ($is2faEnabled): ?>
                        <span class="sec-badge on">● Activado</span>
                    <?php else: ?>
                        <span class="sec-badge off">● Desactivado</span>
                    <?php endif; ?>
                </div>

                <?php if (!$is2faEnabled): ?>
                    <p class="desc">Escanea el código QR con <strong>Google Authenticator</strong>, <strong>Authy</strong> o <strong>Microsoft Authenticator</strong> e introduce el código de 6 dígitos junto con tu contraseña actual para activar el 2FA.</p>

                    <div class="qr-box">
                        <img src="<?= htmlspecialchars($qrUrl) ?>" alt="Código QR 2FA">
                        <div style="flex:1; min-width: 180px;">
                            <div style="font-size:0.75rem; font-weight:700; color:var(--text-muted); margin-bottom:0.35rem;">CLAVE MANUAL (SI NO PUEDES ESCANEAR):</div>
                            <div class="secret-code" id="manualSecretCode"><?= htmlspecialchars(trim(chunk_split($setupSecret, 4, ' '))) ?></div>
                            <div style="margin-top:0.5rem;">
                                <button type="button" class="btn btn-glass" style="font-size:0.76rem; padding:0.3rem 0.65rem; border:1px solid var(--border-color);" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($setupSecret) ?>').then(()=>alert('Clave copiada'))">📋 Copiar clave</button>
                            </div>
                        </div>
                    </div>

                    <form method="POST" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="action" value="enable_2fa">
                        <div class="sec-field">
                            <label for="enable_pass">Contraseña actual *</label>
                            <input type="password" id="enable_pass" name="current_password" required placeholder="Introduce tu contraseña actual">
                        </div>
                        <div class="sec-field">
                            <label for="enable_code">Código de 6 dígitos de la app *</label>
                            <input type="text" id="enable_code" name="totp_code" required inputmode="numeric" maxlength="6" placeholder="000000" style="letter-spacing:0.2rem; font-weight:700;">
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:100%;">🛡️ Activar Protección 2FA</button>
                    </form>
                <?php else: ?>
                    <p class="desc">Tu cuenta está protegida con verificación en dos pasos. Cada inicio de sesión pedirá el código temporal de 6 dígitos de tu app.<br>
                    Códigos de recuperación disponibles: <strong><?= $remainingCodesCount ?></strong>.</p>

                    <details style="margin-bottom: 1rem; border: 1px solid var(--border-color); border-radius: 12px; padding: 0.85rem;">
                        <summary style="cursor:pointer; font-weight:700; font-size:0.88rem; color:var(--primary-color);">🔄 Regenerar códigos de recuperación</summary>
                        <form method="POST" autocomplete="off" style="margin-top:0.85rem;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                            <input type="hidden" name="action" value="regen_recovery">
                            <div class="sec-field">
                                <label>Contraseña actual *</label>
                                <input type="password" name="current_password" required>
                            </div>
                            <div class="sec-field">
                                <label>Código 2FA actual (6 dígitos) *</label>
                                <input type="text" name="totp_code" required inputmode="numeric" maxlength="6" placeholder="000000">
                            </div>
                            <button type="submit" class="btn btn-primary">Generar nuevos 8 códigos</button>
                        </form>
                    </details>

                    <details style="border: 1px solid rgba(239,68,68,0.28); border-radius: 12px; padding: 0.85rem;">
                        <summary style="cursor:pointer; font-weight:700; font-size:0.88rem; color:#dc2626;">⚠️ Desactivar 2FA</summary>
                        <form method="POST" autocomplete="off" style="margin-top:0.85rem;" onsubmit="return confirm('¿Seguro que deseas desactivar la autenticación en dos pasos? Tu cuenta quedará menos protegida.');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                            <input type="hidden" name="action" value="disable_2fa">
                            <div class="sec-field">
                                <label>Contraseña actual *</label>
                                <input type="password" name="current_password" required>
                            </div>
                            <div class="sec-field">
                                <label>Código 2FA actual (6 dígitos) *</label>
                                <input type="text" name="totp_code" required inputmode="numeric" maxlength="6" placeholder="000000">
                            </div>
                            <button type="submit" class="btn-danger-soft">Desactivar 2FA</button>
                        </form>
                    </details>
                <?php endif; ?>
            </section>

            <!-- TARJETA 2: CONTRASEÑA Y SESIONES -->
            <div style="display:flex; flex-direction:column; gap:1.5rem;">
                <section class="sec-card">
                    <h2>🔑 Cambiar Mi Contraseña</h2>
                    <p class="desc">Al cambiar tu contraseña se cierran automáticamente todas las demás sesiones abiertas en otros ordenadores o navegadores.</p>
                    <form method="POST" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="action" value="change_password">
                        <div class="sec-field">
                            <label for="cur_pwd">Contraseña actual *</label>
                            <input type="password" id="cur_pwd" name="current_password" required autocomplete="current-password">
                        </div>
                        <div class="sec-field">
                            <label for="new_pwd">Nueva contraseña *</label>
                            <input type="password" id="new_pwd" name="new_password" required minlength="12" autocomplete="new-password" placeholder="Mín. 12 caracteres (Mayús, minús, número y símbolo)">
                        </div>
                        <div class="sec-field">
                            <label for="cfm_pwd">Confirmar nueva contraseña *</label>
                            <input type="password" id="cfm_pwd" name="confirm_password" required minlength="12" autocomplete="new-password">
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:100%;">Guardar Nueva Contraseña</button>
                    </form>
                </section>

                <section class="sec-card">
                    <h2>🖥️ Control de Sesiones Activas</h2>
                    <p class="desc">Si dejaste la sesión abierta en otro equipo o sospechas de un acceso no autorizado, cierra inmediatamente todas las demás sesiones activas de tu cuenta.</p>
                    <form method="POST" onsubmit="return confirm('¿Cerrar todas las demás sesiones activas de tu cuenta?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="action" value="revoke_sessions">
                        <button type="submit" class="btn-danger-soft" style="width:100%;">🚪 Cerrar sesión en todos los demás dispositivos</button>
                    </form>
                </section>
            </div>
        </div>
    </main>
</div>

<script>
function copyRecoveryCodes() {
    const codes = Array.from(document.querySelectorAll('#recoveryCodesGrid .recovery-code')).map(el => el.textContent.trim()).join('\n');
    navigator.clipboard.writeText(codes).then(() => alert('Códigos de recuperación copiados al portapapeles.'));
}
</script>
</body>
</html>
