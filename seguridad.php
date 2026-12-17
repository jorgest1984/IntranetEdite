<?php
// seguridad.php - Manual de Políticas de Seguridad ISO/IEC 27001:2022 y Registro de Aceptación
require_once 'includes/config.php';
require_once 'includes/auth.php';

// Crear tabla de aceptación de políticas si no existe (evidencia A.5.1 / A.6.3)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS politica_aceptaciones (
        id INT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NOT NULL,
        version_politica VARCHAR(20) NOT NULL DEFAULT '2026.1',
        ip_address VARCHAR(45) DEFAULT NULL,
        aceptado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_ver (usuario_id, version_politica)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {}

$versionActual = '2026.1';
$userId = (int)($_SESSION['user_id'] ?? 0);
$msgOk = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aceptar_politica']) && $userId > 0) {
    try {
        $stmtAc = $pdo->prepare("INSERT INTO politica_aceptaciones (usuario_id, version_politica, ip_address) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE aceptado_en = CURRENT_TIMESTAMP, ip_address = VALUES(ip_address)");
        $stmtAc->execute([$userId, $versionActual, $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0']);
        audit_log($pdo, 'POLITICA_SEGURIDAD_ACEPTADA', 'seguridad', $userId, null, ['version' => $versionActual]);
        $msgOk = "Has registrado correctamente la aceptación del Manual de Seguridad (versión {$versionActual}).";
    } catch (Throwable $e) {}
}

$yaAceptado = null;
try {
    $stCheck = $pdo->prepare("SELECT aceptado_en FROM politica_aceptaciones WHERE usuario_id = ? AND version_politica = ? LIMIT 1");
    $stCheck->execute([$userId, $versionActual]);
    $yaAceptado = $stCheck->fetchColumn() ?: null;
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Políticas de Seguridad ISO/IEC 27001:2022 - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .doc-container { background: var(--card-bg); border-radius: 12px; border: 1px solid var(--border-color); padding: 2.5rem; max-width: 960px; margin: 0 auto; line-height: 1.7; color: #1e293b; }
        .doc-header { text-align: center; margin-bottom: 2.5rem; border-bottom: 2px solid var(--primary-color); padding-bottom: 1.75rem; }
        .doc-section { margin-bottom: 2rem; }
        .doc-section h2 { color: var(--primary-color); font-size: 1.3rem; margin-bottom: 0.85rem; }
        .policy-list { list-style: none; padding: 0; }
        .policy-item { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1rem; margin-bottom: 0.85rem; }
        .policy-item strong { display: block; color: var(--text-color); margin-bottom: 0.25rem; }
        .accept-box { margin-top: 2rem; padding: 1.25rem 1.5rem; border-radius: 10px; border: 1px solid #bfdbfe; background: #eff6ff; display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
        .accept-box.done { border-color: #a7f3d0; background: #ecfdf5; color: #065f46; }
        @media print {
            .sidebar, .page-header, .no-print { display: none !important; }
            .main-content { margin: 0; padding: 0; }
            .doc-container { border: none; box-shadow: none; padding: 0; }
        }
    </style>
</head>
<body>

<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div class="page-title">
                <h1>Manual de Políticas de Seguridad</h1>
                <p>Cumplimiento normativo ISO/IEC 27001:2022 y RGPD (UE 2016/679) · Versión <?= htmlspecialchars($versionActual) ?></p>
            </div>
            <button class="btn btn-primary" onclick="window.print()">Imprimir / Guardar PDF</button>
        </header>

        <?php if ($msgOk): ?>
            <div style="max-width:960px; margin:0 auto 1rem; background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46; padding:12px 16px; border-radius:8px; font-weight:600;">
                ✓ <?= htmlspecialchars($msgOk) ?>
            </div>
        <?php endif; ?>

        <article class="doc-container">
            <div class="doc-header">
                <div style="font-weight: 700; font-size: 0.8rem; color: var(--primary-color); text-transform: uppercase; letter-spacing: 0.1em; margin-bottom: 0.5rem;">Documentación SGSI — Control A.5.1</div>
                <h1 style="font-size: 2rem; margin: 0;">Sistema de Gestión de Seguridad de la Información</h1>
                <p style="color: var(--text-muted); margin-top: 0.4rem;">Norma ISO/IEC 27001:2022 · Versión <?= htmlspecialchars($versionActual) ?></p>
            </div>

            <section class="doc-section">
                <h2>1. Objetivo y Alcance (Cláusula 4.3 / A.5.1)</h2>
                <p>Este manual establece las directrices técnicas y organizativas aplicables a la Intranet de <strong><?= APP_NAME ?></strong> y a todo su personal (administradores, coordinación, docentes, comerciales y prácticas) para garantizar la <strong>Confidencialidad, Integridad y Disponibilidad</strong> de los datos de alumnos, empresas, convocatorias FUNDAE/SEPE y documentación académica.</p>
            </section>

            <section class="doc-section">
                <h2>2. Control de Acceso e Identidad (A.5.15, A.5.17, A.8.3, A.8.5)</h2>
                <div class="policy-list">
                    <div class="policy-item">
                        <strong>Identificación Única y Prohibición de Cuentas Compartidas:</strong> Cada trabajador dispone de credenciales personales e intransferibles. Las contraseñas se almacenan cifradas con <code>bcrypt</code> y deben tener al menos 8 caracteres con mayúsculas, minúsculas y números.
                    </div>
                    <div class="policy-item">
                        <strong>Autenticación Multifactor (2FA / TOTP):</strong> Disponible en <em>Mi Seguridad</em> para todo el personal y obligatoria para perfiles privilegiados (Administración y Coordinación).
                    </div>
                    <div class="policy-item">
                        <strong>Mínimo Privilegio (RBAC) y Sesiones Seguras:</strong> El acceso está segmentado por roles. Las sesiones se almacenan en base de datos, caducan tras 30 minutos de inactividad, regeneran identificador cada 15 minutos y bloquean fuerza bruta (10 intentos / 15 min).
                    </div>
                </div>
            </section>

            <section class="doc-section">
                <h2>3. Criptografía, Comunicaciones y Protección de Datos (A.8.24, A.5.34, A.8.12)</h2>
                <div class="policy-list">
                    <div class="policy-item">
                        <strong>Cifrado en Tránsito (HTTPS / HSTS):</strong> Todo el tráfico se redirige obligatoriamente a HTTPS (TLS 1.2/1.3) con cabeceras HSTS, CSP, X-Frame-Options y X-Content-Type-Options.
                    </div>
                    <div class="policy-item">
                        <strong>Acceso Controlado a Documentación Privada (RGPD):</strong> DNIs, nóminas, vidas laborales y diplomas están bloqueados al acceso directo HTTP y se descargan únicamente a través de un controlador autenticado con verificación de permisos y registro en auditoría.
                    </div>
                </div>
            </section>

            <section class="doc-section">
                <h2>4. Registro de Auditoría, Copias de Seguridad e Incidentes (A.8.15, A.8.13, A.5.24)</h2>
                <div class="policy-list">
                    <div class="policy-item">
                        <strong>Trazabilidad e Integridad de Logs (A.8.15):</strong> Todas las operaciones críticas (accesos, fallos de login, descargas de documentos, cambios de usuarios y matrículas) se registran en <code>audit_log</code> con cadena criptográfica SHA-256 verificable.
                    </div>
                    <div class="policy-item">
                        <strong>Copias de Seguridad (A.8.13):</strong> Copias diarias automatizadas de base de datos y carpeta de documentos con copia externa cifrada y verificación trimestral de restauración.
                    </div>
                    <div class="policy-item">
                        <strong>Notificación de Incidentes y Brechas RGPD (A.5.24 – A.5.26):</strong> Cualquier sospecha de acceso indebido, pérdida de dispositivo o envío erróneo de datos personales debe comunicarse de inmediato a Dirección/DPO para su evaluación y notificación a la AEPD en menos de 72 horas si procede.
                    </div>
                </div>
            </section>

            <div class="accept-box <?= $yaAceptado ? 'done' : '' ?> no-print">
                <?php if ($yaAceptado): ?>
                    <div>
                        <strong>✓ Política aceptada</strong><br>
                        <small>Registrado el <?= htmlspecialchars(date('d/m/Y H:i', strtotime($yaAceptado))) ?> (versión <?= htmlspecialchars($versionActual) ?>).</small>
                    </div>
                <?php else: ?>
                    <div>
                        <strong>Declaración de lectura y cumplimiento (Control A.6.3):</strong><br>
                        <small>Confirma que has leído y te comprometes a cumplir este Manual de Seguridad ISO/IEC 27001:2022.</small>
                    </div>
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="aceptar_politica" value="1">
                        <button type="submit" class="btn btn-primary">Confirmar lectura y aceptar</button>
                    </form>
                <?php endif; ?>
            </div>
        </article>
    </main>
</div>

</body>
</html>
