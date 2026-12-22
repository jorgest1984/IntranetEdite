<?php
// centro_rescate.php — Centro de Rescate, Recuperación de Datos y Diagnóstico Moodle/Intranet
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD])) {
    header("Location: home.php");
    exit();
}

$isAdmin = has_permission([ROLE_ADMIN]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Centro de Rescate y Recuperación - <?= APP_NAME ?></title>
    <link rel="stylesheet" href="css/main.css">
    <style>
        .rescue-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(330px, 1fr));
            gap: 1.35rem;
            margin-top: 1rem;
        }
        .rescue-card {
            background: #ffffff;
            border: 1px solid rgba(15, 23, 42, 0.09);
            border-radius: 18px;
            padding: 1.5rem;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 1rem;
            box-shadow: 0 4px 14px -4px rgba(15, 23, 42, 0.06);
            transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease;
            position: relative;
            overflow: hidden;
        }
        .rescue-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 14px 30px -10px rgba(15, 23, 42, 0.14);
            border-color: rgba(37, 99, 235, 0.3);
        }
        .rescue-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 4px;
            background: var(--accent, linear-gradient(90deg, #2563eb, #0ea5e9));
        }
        .rescue-head {
            display: flex;
            align-items: flex-start;
            gap: 14px;
        }
        .rescue-icon {
            width: 46px;
            height: 46px;
            border-radius: 13px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            color: #ffffff;
            background: var(--accent, linear-gradient(135deg, #2563eb, #0ea5e9));
            box-shadow: 0 8px 18px -6px rgba(37, 99, 235, 0.45);
        }
        .rescue-title {
            margin: 0 0 4px 0;
            font-size: 1.06rem;
            font-weight: 800;
            color: #0f172a;
        }
        .rescue-desc {
            margin: 0;
            font-size: 0.86rem;
            line-height: 1.5;
            color: #475569;
        }
        .rescue-quick-form {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            align-items: center;
            padding-top: 0.5rem;
            border-top: 1px dashed rgba(148, 163, 184, 0.35);
        }
        .rescue-quick-form input {
            flex: 1;
            min-width: 140px;
            padding: 7px 11px;
            font-size: 0.85rem;
        }
        .rescue-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            padding-top: 0.5rem;
            border-top: 1px dashed rgba(148, 163, 184, 0.35);
        }
        .rescue-btn-sec {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 13px;
            border-radius: 10px;
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration: none;
            background: #f1f5f9;
            color: #1e293b;
            border: 1px solid #cbd5e1;
            transition: all 0.18s ease;
        }
        .rescue-btn-sec:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        html.ui-v2.dark-theme .rescue-card {
            background: var(--v2-surface) !important;
            border-color: var(--v2-border) !important;
        }
        html.ui-v2.dark-theme .rescue-title {
            color: var(--v2-ink) !important;
        }
        html.ui-v2.dark-theme .rescue-desc {
            color: var(--v2-muted) !important;
        }
        html.ui-v2.dark-theme .rescue-btn-sec {
            background: var(--v2-surface-2);
            color: var(--v2-ink);
            border-color: var(--v2-border-strong);
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        <header class="page-header">
            <div class="page-title">
                <h1>Centro de Rescate y Recuperación</h1>
                <p>Herramientas de diagnóstico, desbloqueo y recuperación de datos entre la Intranet y el Aula Virtual (Moodle)</p>
            </div>
        </header>

        <div class="rescue-grid">
            <!-- 1. Reparar / Volcar Alumno en Moodle -->
            <div class="rescue-card" style="--accent: linear-gradient(135deg, #2563eb, #4f46e5);">
                <div>
                    <div class="rescue-head">
                        <div class="rescue-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg>
                        </div>
                        <div>
                            <h3 class="rescue-title">Reparar / Volcar Alumno en Moodle</h3>
                            <p class="rescue-desc">Detecta solapamientos por nombre o email compartido, cuentas borradas y claves desincronizadas. Crea la cuenta exacta por DNI y matricula en su grupo.</p>
                        </div>
                    </div>
                </div>
                <form action="reparar_alumno_moodle.php" method="GET" class="rescue-quick-form">
                    <input type="text" name="q" placeholder="Nombre, apellidos o DNI del alumno...">
                    <button type="submit" class="btn-primary" style="padding: 8px 14px; font-size: 0.82rem;">Buscar</button>
                    <a href="reparar_alumno_moodle.php" class="rescue-btn-sec">Abrir</a>
                </form>
            </div>

            <!-- 2. Recuperar Foros y Anuncios Moodle -->
            <div class="rescue-card" style="--accent: linear-gradient(135deg, #0284c7, #0ea5e9);">
                <div>
                    <div class="rescue-head">
                        <div class="rescue-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                        </div>
                        <div>
                            <h3 class="rescue-title">Recuperar Foros y Anuncios Moodle</h3>
                            <p class="rescue-desc">Localiza temas ocultos por <em>Grupos separados</em>, fechas límite o papelera de reciclaje. Permite desbloquear foros del curso y añadir tutores a todos los grupos en 1 clic.</p>
                        </div>
                    </div>
                </div>
                <form action="recuperar_foros_moodle.php" method="GET" class="rescue-quick-form">
                    <input type="text" name="q" placeholder="Código o nombre del curso (ej. ADGD251PO)...">
                    <button type="submit" class="btn-primary" style="padding: 8px 14px; font-size: 0.82rem;">Diagnosticar</button>
                    <a href="recuperar_foros_moodle.php" class="rescue-btn-sec">Abrir</a>
                </form>
            </div>

            <!-- 3. Exportación Rápida de Logs PDF (Anti-504) -->
            <div class="rescue-card" style="--accent: linear-gradient(135deg, #059669, #10b981);">
                <div>
                    <div class="rescue-head">
                        <div class="rescue-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        </div>
                        <div>
                            <h3 class="rescue-title">Descargar Logs Moodle PDF (Anti-504)</h3>
                            <p class="rescue-desc">Cuando Moodle da error 504 por exceso de registros, genera aquí el PDF oficial de <em>Informes → Registros</em> al instante buscando por ID de curso y nombre o DNI del alumno.</p>
                        </div>
                    </div>
                </div>
                <form action="pdf_logs_moodle.php" method="GET" target="_blank" class="rescue-quick-form">
                    <input type="number" name="courseid" placeholder="ID Curso Moodle" required style="max-width: 135px;">
                    <input type="text" name="q" placeholder="Nombre o DNI del alumno..." required>
                    <button type="submit" class="btn-primary" style="padding: 8px 14px; font-size: 0.82rem;">Generar PDF</button>
                </form>
            </div>

            <!-- 4. Suspender Alumnos de Grupos Finalizados -->
            <?php if ($isAdmin): ?>
            <div class="rescue-card" style="--accent: linear-gradient(135deg, #d97706, #f59e0b);">
                <div>
                    <div class="rescue-head">
                        <div class="rescue-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
                        </div>
                        <div>
                            <h3 class="rescue-title">Suspender Grupos Finalizados en Moodle</h3>
                            <p class="rescue-desc">Suspende en Moodle a los alumnos de grupos ya finalizados (respetando alumnos activos en otros grupos y sin borrar notas ni logs) para detener alertas de alumnos en riesgo.</p>
                        </div>
                    </div>
                </div>
                <div class="rescue-actions">
                    <a href="cron_suspend_finished_courses.php?dry_run=1" target="_blank" class="rescue-btn-sec">Simular (Sin cambios)</a>
                    <a href="cron_suspend_finished_courses.php" target="_blank" class="btn-primary" style="padding: 8px 14px; font-size: 0.82rem; text-decoration: none;" onclick="return confirm('Se suspenderán en Moodle los alumnos de grupos ya finalizados (no se borran notas ni logs y se respetan alumnos activos en otros grupos). ¿Ejecutar ahora?');">Ejecutar Suspensión</a>
                </div>
            </div>
            <?php endif; ?>

            <!-- 5. Papelera de Reciclaje de la Intranet -->
            <div class="rescue-card" style="--accent: linear-gradient(135deg, #dc2626, #e11d48);">
                <div>
                    <div class="rescue-head">
                        <div class="rescue-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        </div>
                        <div>
                            <h3 class="rescue-title">Papelera de Reciclaje (Intranet)</h3>
                            <p class="rescue-desc">Consulta y restaura convocatorias, planes, grupos, alumnos o registros eliminados accidentalmente dentro de la base de datos de la Intranet.</p>
                        </div>
                    </div>
                </div>
                <div class="rescue-actions">
                    <a href="papelera.php" class="btn-primary" style="padding: 8px 14px; font-size: 0.82rem; text-decoration: none;">Abrir Papelera</a>
                </div>
            </div>
        </div>
    </main>
</div>
</body>
</html>
