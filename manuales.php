<?php
// manuales.php - Centro Oficial de Documentación y Manuales por Rol
require_once 'includes/config.php';
require_once 'includes/auth.php';

$user_role = (int)($_SESSION['rol_id'] ?? 0);
$user_name = $_SESSION['nombre_completo'] ?? 'Usuario';

$manuals = [
    [
        'id' => 'coord',
        'title' => 'Manual de Coordinación Académica',
        'role_badge' => 'ROLE_COORD (Nivel 2)',
        'target_roles' => [ROLE_COORD],
        'pdf_file' => 'manuales/Manual_Coordinacion_Academica_GrupoEFP.pdf',
        'html_file' => 'manuales/manual_coordinacion_academica.html',
        'size' => '1.6 MB',
        'version' => 'v2.5 (2026)',
        'description' => 'Guía completa para la creación de acciones formativas, convocatorias, planificación de grupos, gestión de matrículas sin asignación previa, admisión documental (DNI, Anexo 1, Nómina), importación CSV y conexión de inspectores SEPE/FUNDAE.',
        'color' => '#0284c7',
        'icon' => '📚'
    ],
    [
        'id' => 'tutor',
        'title' => 'Manual de Tutores y Formadores',
        'role_badge' => 'ROLE_TUTOR / FORMADOR (Nivel 3 y 4)',
        'target_roles' => [ROLE_TUTOR, ROLE_FORMADOR],
        'pdf_file' => 'manuales/Manual_Tutores_Formadores_GrupoEFP.pdf',
        'html_file' => 'manuales/manual_tutores_formadores.html',
        'size' => '1.5 MB',
        'version' => 'v2.5 (2026)',
        'description' => 'Manual del docente para la gestión del aula, semáforo de inactividad, protocolo de las 4 llamadas pedagógicas obligatorias de FUNDAE, sincronización de notas y horas con Moodle LMS, encuestas de calidad y actas de evaluación.',
        'color' => '#10b981',
        'icon' => '🎓'
    ],
    [
        'id' => 'comercial',
        'title' => 'Manual de Área Comercial y Ventas',
        'role_badge' => 'ROLE_COMERCIAL / JEFE (Nivel 5 y 6)',
        'target_roles' => [ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL],
        'pdf_file' => 'manuales/Manual_Comercial_GrupoEFP.pdf',
        'html_file' => 'manuales/manual_comercial.html',
        'size' => '1.3 MB',
        'version' => 'v2.5 (2026)',
        'description' => 'Guía de prospección y asesoramiento empresarial, cálculo de crédito formativo bonificado, gestión de cartera de clientes, tipificación de llamadas, agenda de rellamadas, preinscripción de candidatos y KPIs de jefatura.',
        'color' => '#f59e0b',
        'icon' => '💼'
    ],
    [
        'id' => 'admin_contable',
        'title' => 'Manual de Administración y Contabilidad',
        'role_badge' => 'ROLE_ADMINISTRATIVO (Nivel 7)',
        'target_roles' => [ROLE_ADMINISTRATIVO],
        'pdf_file' => 'manuales/Manual_Administracion_Contabilidad_GrupoEFP.pdf',
        'html_file' => 'manuales/manual_administracion_contabilidad.html',
        'size' => '1.3 MB',
        'version' => 'v2.5 (2026)',
        'description' => 'Manual financiero para la facturación de cursos con exención de IVA (Art. 20), liquidación de honorarios a docentes, justificación económica de costes directos e indirectos para FUNDAE y remesas bancarias SEPA XML.',
        'color' => '#8b5cf6',
        'icon' => '💶'
    ],
    [
        'id' => 'admin_general',
        'title' => 'Manual de Administrador General',
        'role_badge' => 'ROLE_ADMIN (Nivel 1 - Superusuario)',
        'target_roles' => [ROLE_ADMIN],
        'pdf_file' => 'manuales/Manual_Administrador_GrupoEFP.pdf',
        'html_file' => 'manuales/manual_administrador.html',
        'size' => '1.4 MB',
        'version' => 'v2.5 (2026)',
        'description' => 'Manual de infraestructura técnica y gobernanza: gestión de usuarios y roles RBAC, suplantación segura (Impersonate), tokens API Web Services Moodle, pasarela SMTP, auditoría ISO 27001, papelera de reciclaje y tareas CRON.',
        'color' => '#0f172a',
        'icon' => '⚙️'
    ]
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manuales Oficiales de Usuario | Intranet Grupo EFP</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <style>
        .manuals-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 25px 20px 60px 20px;
        }
        .manuals-header {
            background: linear-gradient(135deg, #091a2f 0%, #173865 50%, #0284c7 100%);
            color: #ffffff;
            padding: 35px 30px;
            border-radius: 16px;
            margin-bottom: 35px;
            box-shadow: 0 10px 25px -5px rgba(2, 132, 199, 0.25);
            position: relative;
            overflow: hidden;
        }
        .manuals-header h1 {
            margin: 0 0 10px 0;
            font-size: 1.85rem;
            font-weight: 800;
        }
        .manuals-header p {
            margin: 0;
            color: #cbd5e1;
            font-size: 1rem;
            max-width: 750px;
            line-height: 1.6;
        }
        .manuals-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
            gap: 25px;
        }
        .manual-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 26px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            transition: transform 0.2s, box-shadow 0.2s, border-color 0.2s;
            position: relative;
        }
        .manual-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 20px -3px rgba(0, 0, 0, 0.08);
            border-color: #cbd5e1;
        }
        .manual-card.recommended {
            border: 2px solid #0284c7;
            background: #f8fafc;
        }
        .badge-recommended {
            position: absolute;
            top: -12px;
            right: 20px;
            background: #0284c7;
            color: #ffffff;
            font-size: 0.72rem;
            font-weight: 700;
            padding: 4px 12px;
            border-radius: 20px;
            letter-spacing: 0.5px;
            box-shadow: 0 4px 10px rgba(2, 132, 199, 0.3);
            text-transform: uppercase;
        }
        .manual-icon-header {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 16px;
        }
        .manual-icon {
            font-size: 2rem;
            width: 52px;
            height: 52px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f9;
            border-radius: 12px;
        }
        .manual-role-badge {
            display: inline-block;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: 6px;
            margin-bottom: 6px;
            background: #e0f2fe;
            color: #0369a1;
        }
        .manual-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: #0f172a;
            margin: 0 0 10px 0;
            line-height: 1.35;
        }
        .manual-desc {
            color: #475569;
            font-size: 0.92rem;
            line-height: 1.55;
            margin-bottom: 20px;
            flex-grow: 1;
        }
        .manual-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 0;
            border-top: 1px dashed #e2e8f0;
            font-size: 0.8rem;
            color: #64748b;
            margin-bottom: 18px;
        }
        .manual-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }
        .btn-manual-download {
            background: #0284c7;
            color: #ffffff;
            text-align: center;
            padding: 10px 14px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.88rem;
            text-decoration: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: background 0.2s;
        }
        .btn-manual-download:hover {
            background: #0369a1;
            color: #ffffff;
        }
        .btn-manual-view {
            background: #f1f5f9;
            color: #334155;
            text-align: center;
            padding: 10px 14px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.88rem;
            text-decoration: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border: 1px solid #cbd5e1;
            transition: background 0.2s, color 0.2s;
        }
        .btn-manual-view:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        @media (max-width: 768px) {
            .manuals-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
        <div class="manuals-container">
            
            <div class="manuals-header">
                <h1>Centro Oficial de Manuales y Documentación</h1>
                <p>
                    Bienvenido, <strong><?= htmlspecialchars($user_name) ?></strong>. A continuación dispone de los manuales de uso extendido de la Intranet Grupo EFP en formato PDF oficial de alta resolución. Cada documento contiene el desglose paso a paso de las tareas, pantallas, validaciones y normativas legales aplicables a su rol.
                </p>
            </div>

            <div class="manuals-grid">
                <?php foreach ($manuals as $m): 
                    $is_recommended = in_array($user_role, $m['target_roles']) || ($user_role === ROLE_ADMIN && $m['id'] === 'admin_general');
                ?>
                <div class="manual-card <?= $is_recommended ? 'recommended' : '' ?>">
                    <?php if ($is_recommended): ?>
                        <div class="badge-recommended">⭐ Tu Manual Asignado</div>
                    <?php endif; ?>

                    <div>
                        <div class="manual-icon-header">
                            <div class="manual-icon" style="background: <?= $m['color'] ?>15; color: <?= $m['color'] ?>;">
                                <?= $m['icon'] ?>
                            </div>
                            <div>
                                <span class="manual-role-badge"><?= htmlspecialchars($m['role_badge']) ?></span>
                                <h2 class="manual-title"><?= htmlspecialchars($m['title']) ?></h2>
                            </div>
                        </div>

                        <p class="manual-desc">
                            <?= htmlspecialchars($m['description']) ?>
                        </p>
                    </div>

                    <div>
                        <div class="manual-meta">
                            <span>Formato: <strong>PDF Oficial</strong></span>
                            <span>Tamaño: <strong><?= $m['size'] ?></strong></span>
                            <span>Edición: <strong><?= $m['version'] ?></strong></span>
                        </div>

                        <div class="manual-actions">
                            <a href="<?= htmlspecialchars($m['pdf_file']) ?>" download class="btn-manual-download" target="_blank">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                                Descargar PDF
                            </a>
                            <a href="<?= htmlspecialchars($m['pdf_file']) ?>" class="btn-manual-view" target="_blank">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                Ver Online
                            </a>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

        </div>
    </main>
    </div>
</body>
</html>
