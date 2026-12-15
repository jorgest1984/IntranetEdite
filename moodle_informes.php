<?php
// moodle_informes.php
require_once 'includes/auth.php';
require_once 'includes/config.php';

// Verificamos si el usuario tiene acceso (Tutor o superior)
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_FORMADOR])) {
    header("Location: dashboard.php");
    exit();
}

$cursoid = isset($_GET['cursoid']) ? (int)$_GET['cursoid'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
$grupo_id_param = isset($_GET['grupo_id']) && is_numeric($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : 0;
$grupo_num_param = isset($_GET['grupo']) ? trim((string)$_GET['grupo']) : (isset($_GET['g']) ? trim((string)$_GET['g']) : (isset($_GET['numero_grupo']) ? trim((string)$_GET['numero_grupo']) : ''));
$accion_id = isset($_GET['accion_id']) ? (int)$_GET['accion_id'] : (isset($_GET['af_id']) ? (int)$_GET['af_id'] : 0);

$grupo = null;
$todos_grupos = [];
$alumnos = [];

$baseSelectGrupo = "
    SELECT g.id as grupo_id, g.numero_grupo, g.fecha_inicio, g.fecha_fin,
           g.id_plataforma as grupo_id_plataforma, g.codigo_plat as grupo_codigo_plat,
           COALESCE(g.tutor_id, af.tutor1_id) as tutor_usuario_id,
           ut.nombre as tutor_nombre, ut.apellidos as tutor_apellidos, ut.email as tutor_email,
           af.email_tutor_gestion,
           af.id as accion_id, af.titulo, af.num_accion, af.id_plataforma, c.moodle_id
    FROM grupos g
    JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN cursos c ON af.curso_id = c.id
    LEFT JOIN usuarios ut ON COALESCE(g.tutor_id, af.tutor1_id) = ut.id
";

// 1. Si viene grupo_id explícito (ID primario de tabla grupos, ej: ?grupo_id=16)
if ($grupo_id_param > 0) {
    $stmtG = $pdo->prepare($baseSelectGrupo . " WHERE g.id = ?");
    $stmtG->execute([$grupo_id_param]);
    $cand = $stmtG->fetch(PDO::FETCH_ASSOC);

    if ($cand) {
        $coincideContexto = true;
        if ($accion_id > 0 && (int)$cand['accion_id'] !== $accion_id) {
            $coincideContexto = false;
        }
        if ($coincideContexto && $cursoid > 0) {
            $moodleMatches = [
                (int)($cand['moodle_id'] ?? 0),
                (int)($cand['id_plataforma'] ?? 0),
                (int)($cand['grupo_id_plataforma'] ?? 0),
                (int)($cand['grupo_codigo_plat'] ?? 0)
            ];
            if (!in_array($cursoid, $moodleMatches, true)) {
                $coincideContexto = false;
            }
        }
        if ($coincideContexto) {
            $grupo = $cand;
        } elseif ($grupo_num_param === '') {
            // Si grupo_id no pertenecía al cursoid/accion_id pedido, tratarlo como posible número de grupo
            $grupo_num_param = (string)$grupo_id_param;
        }
    }
}

// 2. Si viene cursoid de Moodle + número de grupo (ej: ?cursoid=43&grupo=1 o ?cursoid=43&g=1)
if (!$grupo && $cursoid > 0 && $grupo_num_param !== '') {
    $numLimpio = ltrim(strtoupper($grupo_num_param), 'G');
    $stmtG = $pdo->prepare($baseSelectGrupo . "
        WHERE (c.moodle_id = ? OR af.id_plataforma = ? OR g.id_plataforma = ? OR g.codigo_plat = ?)
          AND (g.numero_grupo = ? OR g.numero_grupo = ? OR g.numero_grupo = ?)
        ORDER BY g.id DESC
        LIMIT 1
    ");
    $stmtG->execute([$cursoid, $cursoid, $cursoid, $cursoid, $grupo_num_param, $numLimpio, 'G' . $numLimpio]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
}

// 3. Si viene accion_id + número de grupo
if (!$grupo && $accion_id > 0 && $grupo_num_param !== '') {
    $numLimpio = ltrim(strtoupper($grupo_num_param), 'G');
    $stmtG = $pdo->prepare($baseSelectGrupo . "
        WHERE af.id = ?
          AND (g.numero_grupo = ? OR g.numero_grupo = ? OR g.numero_grupo = ?)
        ORDER BY g.id DESC
        LIMIT 1
    ");
    $stmtG->execute([$accion_id, $grupo_num_param, $numLimpio, 'G' . $numLimpio]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
}

// 4. Si no hay grupo pero hay cursoid de Moodle, priorizar el grupo 1 (o primero disponible) de ese curso
if (!$grupo && $cursoid > 0) {
    $stmtG = $pdo->prepare($baseSelectGrupo . "
        WHERE c.moodle_id = ? 
           OR af.id_plataforma = ? 
           OR g.id_plataforma = ? 
           OR g.codigo_plat = ?
        ORDER BY (CASE WHEN g.numero_grupo = '1' OR g.numero_grupo = 'G1' THEN 0 ELSE 1 END) ASC, CAST(g.numero_grupo AS UNSIGNED) ASC, g.id ASC
    ");
    $stmtG->execute([$cursoid, $cursoid, $cursoid, $cursoid]);
    $grupos_encontrados = $stmtG->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($grupos_encontrados)) {
        $grupo = $grupos_encontrados[0];
    }
}

// 5. Si no hay grupo pero hay accion_id de la Intranet, priorizar el grupo 1
if (!$grupo && $accion_id > 0) {
    $stmtG = $pdo->prepare($baseSelectGrupo . "
        WHERE af.id = ?
        ORDER BY (CASE WHEN g.numero_grupo = '1' OR g.numero_grupo = 'G1' THEN 0 ELSE 1 END) ASC, CAST(g.numero_grupo AS UNSIGNED) ASC, g.id ASC
    ");
    $stmtG->execute([$accion_id]);
    $grupos_encontrados = $stmtG->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($grupos_encontrados)) {
        $grupo = $grupos_encontrados[0];
    }
}

// 6. Último recurso: si solo vino ?grupo=N o ?g=N sin cursoid ni accion_id
if (!$grupo && $cursoid === 0 && $accion_id === 0 && $grupo_num_param !== '' && is_numeric($grupo_num_param)) {
    $stmtG = $pdo->prepare($baseSelectGrupo . " WHERE g.id = ?");
    $stmtG->execute([(int)$grupo_num_param]);
    $grupo = $stmtG->fetch(PDO::FETCH_ASSOC);
}

if (!$grupo) {
    $error = "No se ha encontrado un grupo o acción formativa vinculada en la Intranet.";
} else {
    $current_accion_id = (int)$grupo['accion_id'];
    $current_grupo_id = (int)$grupo['grupo_id'];
    $cursoid = $cursoid ?: ($grupo['id_plataforma'] ?: $grupo['moodle_id']);

    // Cargar TODOS los grupos pertenecientes a esta acción formativa
    $stmtAllG = $pdo->prepare("
        SELECT g.id as grupo_id, g.numero_grupo, g.expediente
        FROM grupos g
        WHERE g.accion_id = ?
        ORDER BY g.numero_grupo ASC, g.id ASC
    ");
    $stmtAllG->execute([$current_accion_id]);
    $todos_grupos = $stmtAllG->fetchAll(PDO::FETCH_ASSOC);

    // Cargar los alumnos del grupo seleccionado
    $stmtAlumnos = $pdo->prepare("
        SELECT a.id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni
        FROM matriculas m
        JOIN alumnos a ON m.alumno_id = a.id
        WHERE m.grupo_id = ? AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA') AND m.estado != 'Cancelada'
        ORDER BY a.primer_apellido ASC, a.segundo_apellido ASC, a.nombre ASC
    ");
    $stmtAlumnos->execute([$current_grupo_id]);
    $alumnos = $stmtAlumnos->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <title>Informes de Alumnos - Moodle</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        :root {
            --title-blue: #1e3a8a;
            --border-gray: #e2e8f0;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.08), 0 4px 6px -2px rgba(0, 0, 0, 0.04);
            --lec-gradient: linear-gradient(135deg, #6b7280 0%, #374151 100%);
            --adm-gradient: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%);
        }

        /* Group Info Card */
        .info-card-premium {
            background: #ffffff;
            border: 1px solid var(--border-gray);
            border-radius: 16px;
            padding: 1.5rem 1.75rem;
            margin-bottom: 2rem;
            box-shadow: var(--shadow-sm);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1.25rem;
            position: relative;
            overflow: hidden;
        }

        .info-card-premium::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: #3b82f6;
        }

        .info-icon-wrapper {
            width: 52px;
            height: 52px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            background: #eff6ff;
            color: #2563eb;
        }

        .info-content h2 {
            margin: 0 0 0.25rem 0;
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--title-blue);
        }

        .info-content p {
            margin: 0;
            color: #64748b;
            font-size: 0.95rem;
            font-weight: 500;
        }

        .btn-group-tab {
            display: inline-flex;
            align-items: center;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.875rem;
            text-decoration: none;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            cursor: pointer;
        }

        .btn-group-tab.active {
            background: #2563eb;
            color: #ffffff;
            box-shadow: 0 2px 4px rgba(37, 99, 235, 0.25);
            border: 1px solid #2563eb;
        }

        .btn-group-tab:not(.active) {
            background: #f8fafc;
            color: #475569;
            border: 1px solid #cbd5e1;
        }

        .btn-group-tab:not(.active):hover {
            background: #e2e8f0;
            color: #0f172a;
        }

        /* List Section */
        .list-section-premium {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid var(--border-gray);
            box-shadow: var(--shadow-sm);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .section-header-premium {
            padding: 1.25rem 1.75rem;
            background: #ffffff;
            border-bottom: 1px solid var(--border-gray);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .section-header-premium h2 {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--title-blue);
            margin: 0;
        }

        /* Premium Table */
        .premium-table {
            width: 100%;
            border-collapse: collapse;
        }

        .premium-table th {
            background: #f8fafc;
            padding: 1rem 1.5rem;
            font-size: 0.75rem;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid var(--border-gray);
            text-align: left;
        }

        .premium-table td {
            padding: 1.25rem 1.5rem;
            font-size: 0.95rem;
            color: #334155;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }

        .premium-table tbody tr:last-child td {
            border-bottom: none;
        }

        .premium-table tbody tr:hover {
            background-color: #f8fafc;
        }

        /* Avatar & Identity */
        .identity-flex {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .user-avatar-gradient {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-weight: 700;
            font-size: 1rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            text-transform: uppercase;
            flex-shrink: 0;
        }

        .avatar-lec { background: var(--lec-gradient); box-shadow: 0 4px 8px rgba(107, 114, 128, 0.25); }

        .user-info-text {
            display: flex;
            flex-direction: column;
        }

        .user-info-text .username {
            font-weight: 700;
            color: var(--text-color);
            font-size: 0.975rem;
        }

        /* Action Buttons */
        .btn-action-premium {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            border: 1px solid transparent;
        }

        .btn-action-premium.pdf {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: #ffffff;
            border-color: #2563eb;
            box-shadow: 0 2px 4px rgba(37, 99, 235, 0.15);
        }

        .btn-action-premium.pdf:hover {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            transform: translateY(-1px);
            box-shadow: 0 4px 8px rgba(37, 99, 235, 0.25);
        }

        /* Alerts */
        .premium-alert {
            padding: 16px 24px;
            border-radius: 12px;
            margin-bottom: 2rem;
            display: flex;
            align-items: center;
            gap: 14px;
            font-weight: 600;
            font-size: 0.95rem;
            box-shadow: var(--shadow-sm);
            border-left: 6px solid transparent;
        }
        .premium-alert-error { background: #fff1f2; color: #991b1b; border-left-color: #ef4444; border: 1px solid #fecdd3; }
        .premium-alert svg { flex-shrink: 0; }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div class="page-title">
                    <h1>Informes Individuales de Seguimiento</h1>
                    <p>Generación de informes desde Moodle</p>
                </div>
            </header>

            <?php if (isset($error)): ?>
                <div class="premium-alert premium-alert-error">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php else: ?>
                <div class="info-card-premium">
                    <div style="display: flex; align-items: center; gap: 1.25rem;">
                        <div class="info-icon-wrapper">
                            <svg viewBox="0 0 24 24" width="28" height="28" fill="currentColor"><path d="M12 3L1 9l4 2.18v6L12 21l7-3.82v-6l2.12-1.15V17h2V9L12 3zm6.82 6L12 12.72 5.18 9 12 5.28 18.82 9zM17 15.99l-5 2.73-5-2.73v-3.72L12 15l5-2.73v3.72z"/></svg>
                        </div>
                        <div class="info-content">
                            <h2><?= htmlspecialchars($grupo['num_accion']) ?> - <?= htmlspecialchars($grupo['titulo']) ?></h2>
                            <p>Grupo: <strong><?= htmlspecialchars($grupo['numero_grupo']) ?></strong></p>
                        </div>
                    </div>

                    <?php if (count($todos_grupos) > 1): ?>
                        <div class="group-selector-tabs" style="display: flex; gap: 8px; align-items: center; background: #f8fafc; padding: 8px 12px; border-radius: 12px; border: 1px solid #e2e8f0;">
                            <span style="font-size: 0.85rem; font-weight: 700; color: #64748b; margin-right: 4px;">Seleccionar Grupo:</span>
                            <?php foreach ($todos_grupos as $g_item): ?>
                                <?php $is_active = ($g_item['grupo_id'] == $current_grupo_id); ?>
                                <a href="moodle_informes.php?<?= $cursoid ? 'cursoid=' . $cursoid . '&' : '' ?>grupo_id=<?= $g_item['grupo_id'] ?>" 
                                   class="btn-group-tab <?= $is_active ? 'active' : '' ?>">
                                    Grupo <?= htmlspecialchars($g_item['numero_grupo']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <section class="list-section-premium">
                    <div class="section-header-premium">
                        <h2>Listado de Alumnos (Grupo <?= htmlspecialchars($grupo['numero_grupo']) ?>)</h2>
                        <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                            <?php
                            $tutorNombreDisplay = trim(($grupo['tutor_nombre'] ?? '') . ' ' . ($grupo['tutor_apellidos'] ?? ''));
                            $tutorLabelBtn = $tutorNombreDisplay !== '' ? "Registros Tutor PDF ({$tutorNombreDisplay})" : "Registros Tutor PDF";
                            ?>
                            <a href="pdf_logs_moodle.php?grupo_id=<?= $grupo['grupo_id'] ?>&tutor=1<?= !empty($grupo['tutor_usuario_id']) ? '&tutor_id=' . (int)$grupo['tutor_usuario_id'] : '' ?>" 
                               target="_blank"
                               class="btn-action-premium pdf" 
                               style="background: linear-gradient(135deg, #6366f1 0%, #4338ca 100%); border-color: #3730a3; padding: 8px 14px; font-size: 0.8rem; font-weight: 700; border-radius: 8px; text-decoration: none; color: white;" 
                               title="Descargar registros de actividad de Moodle del tutor asignado<?= $tutorNombreDisplay ? ' (' . htmlspecialchars($tutorNombreDisplay) . ')' : '' ?>">
                                <?= htmlspecialchars($tutorLabelBtn) ?>
                            </a>
                            <a href="pdf_informe_seguimiento.php?af_id=<?= $grupo['accion_id'] ?>&grupo_id=<?= $grupo['grupo_id'] ?>" 
                               target="_blank"
                               class="btn-action-premium pdf" 
                               style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); border-color: #020617; padding: 8px 14px; font-size: 0.8rem; font-weight: 700; border-radius: 8px; text-decoration: none; color: white;" 
                               title="Descargar Informe de Seguimiento en PDF de este grupo">
                                Informe Grupo (PDF)
                            </a>
                            <a href="exportar_encuestas_xml.php?grupo_id=<?= $grupo['grupo_id'] ?>" 
                               class="btn-action-premium pdf" 
                               style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); border-color: #047857; padding: 8px 14px; font-size: 0.8rem; font-weight: 700; border-radius: 8px; text-decoration: none; color: white;" 
                               title="Descargar XML Encuestas FUNDAE de este grupo">
                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-right: 4px;">
                                    <polyline points="16 18 22 12 16 6"></polyline>
                                    <polyline points="8 6 2 12 8 18"></polyline>
                                </svg>
                                Exportar Encuestas XML FUNDAE
                            </a>
                            <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); background: #f1f5f9; padding: 6px 14px; border-radius: 8px;">
                                <?= count($alumnos) ?> alumnos
                            </div>
                        </div>
                    </div>
                    <div style="overflow-x: auto;">
                        <table class="premium-table">
                            <thead>
                                <tr>
                                    <th>Alumno</th>
                                    <th>DNI / NIE</th>
                                    <th style="text-align: center;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($alumnos)): ?>
                                    <tr>
                                        <td colspan="3" style="text-align: center; color: #64748b; padding: 2rem;">No hay alumnos matriculados en este grupo.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($alumnos as $al): ?>
                                        <?php 
                                            $iniciales = mb_substr($al['nombre'], 0, 1, 'UTF-8') . mb_substr($al['primer_apellido'], 0, 1, 'UTF-8');
                                        ?>
                                        <tr class="user-row-item">
                                            <td>
                                                <div class="identity-flex">
                                                    <div class="user-avatar-gradient avatar-lec">
                                                        <?= $iniciales ?>
                                                    </div>
                                                    <div class="user-info-text">
                                                        <span class="username"><?= htmlspecialchars($al['primer_apellido'] . ' ' . $al['segundo_apellido'] . ', ' . $al['nombre']) ?></span>
                                                    </div>
                                                </div>
                                            </td>
                                            <td style="font-weight: 600; color: #475569;"><?= htmlspecialchars($al['dni']) ?></td>
                                            <td style="text-align: center; white-space: nowrap;">
                                                <a href="pdf_informe_alumno.php?accion_id=<?= $grupo['accion_id'] ?>&grupo_id=<?= $grupo['grupo_id'] ?>&alumno_id=<?= $al['id'] ?>" 
                                                   target="_blank" 
                                                   class="btn-action-premium pdf">
                                                   <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>
                                                   Generar Informe
                                                </a>
                                                <a href="pdf_logs_moodle.php?grupo_id=<?= $grupo['grupo_id'] ?>&alumno_id=<?= $al['id'] ?>" 
                                                   target="_blank" 
                                                   class="btn-action-premium pdf"
                                                   style="background: #0284c7; border-color: #0369a1; margin-left: 6px;"
                                                   title="Descargar registros de actividad de Moodle (Informes - Registros)">
                                                   Registros PDF
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
