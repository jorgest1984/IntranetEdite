<?php
// relacion_alumnos.php
require_once 'includes/auth.php';
require_once 'includes/DiplomasManager.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO, ROLE_TUTOR, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])) {
    header("Location: dashboard.php");
    exit();
}

$grupo_id = isset($_GET['grupo_id']) ? (int)$_GET['grupo_id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);

if (!$grupo_id) {
    die("ID de grupo no proporcionado.");
}

// Auto-saneamiento de la base de datos (por si faltan columnas en la tabla matriculas)
try {
    $stmtCols = $pdo->query("DESCRIBE matriculas");
    $existing_cols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array('facturables', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN facturables VARCHAR(10) DEFAULT 'NO'");
    }
    if (!in_array('certificables', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN certificables VARCHAR(10) DEFAULT 'NO'");
    }
    if (!in_array('diploma_entregado', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN diploma_entregado TINYINT(1) DEFAULT 0");
    }
    if (!in_array('diploma_tipo', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN diploma_tipo VARCHAR(50) DEFAULT NULL");
    }
    if (!in_array('fecha_comunicacion', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN fecha_comunicacion DATE DEFAULT NULL");
    }
    if (!in_array('envio_claves', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN envio_claves TINYINT(1) DEFAULT 0");
    }
    if (!in_array('fecha_claves', $existing_cols)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN fecha_claves DATE DEFAULT NULL");
    }
} catch (Exception $e) {
    // Silencioso
}

$success_msg = '';
$error_msg = '';

// Procesar Guardar Cambios (Facturables)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_facturables'])) {
    try {
        $facturables_post = $_POST['facturable'] ?? []; // Array of matricula_id => '1'
        
        // Primero obtenemos todas las matrículas asociadas a este grupo
        $stmtAllM = $pdo->prepare("SELECT id FROM matriculas WHERE grupo_id = ?");
        $stmtAllM->execute([$grupo_id]);
        $all_m_ids = $stmtAllM->fetchAll(PDO::FETCH_COLUMN);

        $stmtUpdate = $pdo->prepare("UPDATE matriculas SET facturables = ? WHERE id = ?");
        
        $pdo->beginTransaction();
        foreach ($all_m_ids as $mid) {
            $is_facturable = isset($facturables_post[$mid]) ? 'SI' : 'NO';
            $stmtUpdate->execute([$is_facturable, $mid]);
        }
        $pdo->commit();
        $success_msg = "Cambios guardados correctamente.";
    } catch (Exception $e) {
        $pdo->rollBack();
        $error_msg = "Error al guardar cambios: " . $e->getMessage();
    }
}

// Procesar Baja/Eliminación de matrícula si se solicita
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['matricula_id'])) {
    $matricula_id = (int)$_GET['matricula_id'];
    try {
        $stmtDel = $pdo->prepare("DELETE FROM matriculas WHERE id = ? AND grupo_id = ?");
        $stmtDel->execute([$matricula_id, $grupo_id]);
        $success_msg = "Matrícula eliminada correctamente del grupo. El alumno se mantiene registrado en la Intranet.";
    } catch (Exception $e) {
        $error_msg = "Error al eliminar matrícula: " . $e->getMessage();
    }
}

try {
    // Obtener datos del grupo
    $stmtGrupo = $pdo->prepare("
        SELECT g.*, af.id as accion_id, af.abreviatura as af_abreviatura, 
               c.nombre_largo as curso_titulo, c.nombre_corto as curso_codigo
        FROM grupos g
        INNER JOIN acciones_formativas af ON g.accion_id = af.id
        INNER JOIN cursos c ON af.curso_id = c.id
        WHERE g.id = ?
    ");
    $stmtGrupo->execute([$grupo_id]);
    $group = $stmtGrupo->fetch(PDO::FETCH_ASSOC);

    if (!$group) {
        die("Grupo no encontrado.");
    }

    // Auto-sanación columna fecha_abandono si no existe aún
    try {
        $colsM = $pdo->query("SHOW COLUMNS FROM matriculas LIKE 'fecha_abandono'")->fetchAll();
        if (empty($colsM)) {
            $pdo->exec("ALTER TABLE matriculas ADD COLUMN `fecha_abandono` DATE DEFAULT NULL");
        }
    } catch (Exception $e) {}

    // Obtener alumnos matriculados
    $stmtAlumnos = $pdo->prepare("
        SELECT m.id as matricula_id, m.estado as matricula_estado, m.fecha_abandono, m.fecha_matricula, m.facturables, m.certificables, m.diploma_entregado, m.diploma_tipo, m.fecha_comunicacion, m.envio_claves, m.fecha_claves,
               m.moodle_aptitud, m.moodle_final_grade, m.moodle_e2_grade, m.moodle_e3_grade, m.nota_media, m.nota_intermedia, m.nota_final,
               a.id as alumno_id, CONCAT(a.nombre, ' ', a.primer_apellido, ' ', COALESCE(a.segundo_apellido, '')) as alumno_nombre,
               a.dni, a.fecha_nacimiento, a.localidad, a.provincia,
               e.nombre as empresa_nombre, e.cif as empresa_cif
        FROM matriculas m
        INNER JOIN alumnos a ON m.alumno_id = a.id
        LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
        WHERE m.grupo_id = ?
        ORDER BY a.nombre ASC, a.primer_apellido ASC
    ");
    $stmtAlumnos->execute([$grupo_id]);
    $alumnos = $stmtAlumnos->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    die("Error de base de datos: " . $e->getMessage());
}

$current_page = 'grupos.php'; // Para marcar activo en la sidebar
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relación de Alumnos | Intranet Edite</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .main-content { padding: 1.5rem; max-width: 100%; box-sizing: border-box; }
        
        .relacion-header {
            text-align: center;
            margin-bottom: 20px;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 20px;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
        }
        
        .relacion-header h1 {
            color: #b91c1c;
            font-size: 1.25rem;
            font-weight: 800;
            margin-top: 0;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: 0.8px;
        }
        
        .relacion-header .sub-info {
            color: #475569;
            font-weight: 600;
            font-size: 0.82rem;
            line-height: 1.6;
        }

        .relacion-header .highlight-group {
            color: #1e3a8a;
            font-weight: 700;
        }

        .table-responsive {
            overflow-x: auto;
            max-height: calc(100vh - 250px);
            overflow-y: auto;
            width: 100%;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.05);
            border: 1px solid #cbd5e1;
            margin-bottom: 15px;
        }

        .table-responsive::-webkit-scrollbar {
            width: 10px;
            height: 10px;
        }
        .table-responsive::-webkit-scrollbar-track {
            background: #f1f5f9;
            border-radius: 6px;
        }
        .table-responsive::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 6px;
            border: 2px solid #f1f5f9;
        }
        .table-responsive::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }

        .table-relacion {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.82rem;
            text-align: left;
        }

        .table-relacion th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: linear-gradient(180deg, #1e3a8a 0%, #172554 100%);
            color: #ffffff;
            font-weight: 600;
            padding: 7px 8px;
            border: 1px solid rgba(255, 255, 255, 0.1);
            text-transform: uppercase;
            font-size: 0.7rem;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }

        .table-relacion td {
            padding: 4px 8px; /* Compact height */
            border: 1px solid #cbd5e1;
            vertical-align: middle;
            color: #334155;
            white-space: nowrap;
            font-size: 0.8rem;
            line-height: 1.2;
        }

        .table-relacion tr:nth-child(even) td {
            background-color: #f8fafc;
        }

        .table-relacion tr:hover td {
            background-color: #eff6ff; /* Soft blue highlight */
        }

        .table-relacion td.alumno-highlight,
        .table-relacion td:first-child {
            white-space: normal;
        }

        .alumno-highlight {
            font-weight: 700;
            color: #d97706; /* Nice warm orange */
            font-size: 0.82rem;
        }

        .badge-status {
            padding: 2px 7px;
            border-radius: 9999px;
            font-size: 0.68rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .badge-finalizado { background-color: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .badge-finalizado::before { content: '•'; font-size: 0.9rem; line-height: 0; }
        
        .badge-abandono { background-color: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        .badge-abandono::before { content: '•'; font-size: 0.9rem; line-height: 0; }
        
        .badge-otros { background-color: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
        .badge-otros::before { content: '•'; font-size: 0.9rem; line-height: 0; }

        .actions-wrapper {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }

        .btn-action-relacion {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            background: #fff;
            color: #64748b;
            text-decoration: none;
            transition: all 0.15s ease;
            cursor: pointer;
            flex-shrink: 0;
        }

        .btn-action-relacion:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 6px rgba(0,0,0,0.12);
        }

        .btn-email { color: #047857; background-color: #ecfdf5; border-color: #a7f3d0; }
        .btn-email:hover { background-color: #10b981; color: #fff; border-color: #10b981; }

        .btn-edit { color: #d97706; background-color: #fffbeb; border-color: #fde68a; }
        .btn-edit:hover { background-color: #f59e0b; color: #fff; border-color: #f59e0b; }

        .btn-user { color: #2563eb; background-color: #eff6ff; border-color: #bfdbfe; }
        .btn-user:hover { background-color: #2563eb; color: #fff; border-color: #2563eb; }

        .btn-doc { color: #475569; background-color: #f8fafc; border-color: #cbd5e1; }
        .btn-doc:hover { background-color: #475569; color: #fff; border-color: #475569; }

        .btn-delete { color: #dc2626; background-color: #fef2f2; border-color: #fecaca; }
        .btn-delete:hover { background-color: #dc2626; color: #fff; border-color: #dc2626; }

        .footer-info {
            display: flex;
            flex-direction: column;
            align-items: center;
            margin-top: 15px;
            gap: 10px;
        }

        .registros-count {
            font-weight: 700;
            color: #1e3a8a;
            font-size: 0.85rem;
        }

        .btn-volver {
            background-color: #ffffff;
            color: #475569;
            padding: 6px 20px;
            border-radius: 6px;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.82rem;
            border: 1px solid #cbd5e1;
            transition: all 0.2s ease;
            display: inline-block;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }

        .btn-volver:hover {
            background-color: #f8fafc;
            border-color: #94a3b8;
            color: #1e293b;
        }

        .btn-guardar {
            background: linear-gradient(135deg, #1e3a8a 0%, #1e40af 100%);
            color: #ffffff;
            padding: 8px 24px;
            border-radius: 6px;
            font-weight: 600;
            font-size: 0.82rem;
            border: none;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 4px 10px rgba(30, 58, 138, 0.25);
        }

        .btn-guardar:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 14px rgba(30, 58, 138, 0.35);
            background: linear-gradient(135deg, #1d4ed8 0%, #1e40af 100%);
        }
        
        .alert {
            padding: 10px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-size: 0.85rem;
            font-weight: 500;
        }
        .alert-success { background-color: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .alert-danger { background-color: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/fp_sidebar.php'; ?>

    <main class="main-content" style="flex: 1; overflow-y: auto;">
        <div class="relacion-header">
            <h1>RELACIÓN DE ALUMNOS</h1>
            <div class="sub-info">
                Grupo: <span class="highlight-group"><?= htmlspecialchars($group['numero_grupo'] ?? '') ?> <?= htmlspecialchars($group['curso_codigo'] ?? '') ?> - <?= htmlspecialchars($group['curso_titulo'] ?? '') ?></span><br>
                Fechas: <?= htmlspecialchars($group['fecha_inicio'] ? date('d/m/Y', strtotime($group['fecha_inicio'])) : '—') ?> al <?= htmlspecialchars($group['fecha_fin'] ? date('d/m/Y', strtotime($group['fecha_fin'])) : '—') ?><?= !empty($group['horas']) ? ', de 09:00 a 10:00 h' : '' ?><br>
                Modalidad: <span class="badge-status badge-otros" style="font-weight:700; margin-left:4px;"><?= htmlspecialchars($group['modalidad'] ?? '—') ?></span>
            </div>
            <?php if (!empty($group['id'])): ?>
            <div style="margin-top: 12px; padding: 10px 14px; background: rgba(0, 108, 228, 0.06); border: 1px solid rgba(0, 108, 228, 0.18); border-radius: 10px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px;">
                <div style="font-size: 0.82rem; color: #1e293b;">
                    <strong style="color: #006ce4;">🕵️ Inspector FUNDAE:</strong>
                    <?php if (!empty($group['usuario_gestor'])): ?>
                        Usuario: <code style="background: rgba(15,23,42,0.06); padding: 2px 6px; border-radius: 4px; font-weight: 700;"><?= htmlspecialchars($group['usuario_gestor']) ?></code>
                        &nbsp;|&nbsp;
                        Clave: <code style="background: rgba(15,23,42,0.06); padding: 2px 6px; border-radius: 4px; font-weight: 700;"><?= htmlspecialchars($group['contrasena_gestor'] ?? '') ?></code>
                    <?php else: ?>
                        <span style="color: #64748b;">Se generará automáticamente al descargar el documento</span>
                    <?php endif; ?>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= (int)$group['id'] ?>" target="_blank" style="background: #ffffff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 5px 12px; border-radius: 7px; font-size: 0.78rem; font-weight: 700; text-decoration: none;">👁️ Ver Doc. FUNDAE</a>
                    <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= (int)$group['id'] ?>&download=1" style="background: #006ce4; color: #ffffff; border: none; padding: 5px 12px; border-radius: 7px; font-size: 0.78rem; font-weight: 700; text-decoration: none;">⬇️ Descargar PDF FUNDAE</a>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($success_msg): ?>
            <div class="alert alert-success"><?= htmlspecialchars($success_msg) ?></div>
        <?php endif; ?>
        <?php if ($error_msg): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error_msg) ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="guardar_facturables" value="1">
            <div class="table-responsive">
                <table class="table-relacion">
                    <thead>
                        <tr>
                            <th>Curso</th>
                            <th>Alumno</th>
                            <th>Empresa</th>
                            <th>Localidad</th>
                            <th>Provincia</th>
                            <th>NIF</th>
                            <th>Fecha nac.</th>
                            <th>Estado</th>
                            <th>Envío Claves</th>
                            <th>Certifica</th>
                            <th>Diploma</th>
                            <th>Fecha Diploma</th>
                            <th style="text-align: center;">Facturable</th>
                            <th style="text-align: center; width: 170px;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($alumnos)): ?>
                            <tr>
                                <td colspan="14" style="text-align: center; padding: 2rem; color: var(--text-muted);">No hay alumnos matriculados en este grupo.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($alumnos as $row): ?>
                                <tr>
                                    <td><?= htmlspecialchars($group['curso_codigo'] ?? '') ?> - <?= htmlspecialchars($group['curso_titulo'] ?? '') ?></td>
                                    <td class="alumno-highlight"><?= htmlspecialchars($row['alumno_nombre'] ?? '') ?></td>
                                    <td>
                                        <?php if (!empty($row['empresa_nombre'])): ?>
                                            <?= htmlspecialchars($row['empresa_nombre']) ?> [<?= htmlspecialchars($row['empresa_cif']) ?>]
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($row['localidad'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($row['provincia'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($row['dni'] ?? '—') ?></td>
                                    <td><?= $row['fecha_nacimiento'] ? date('d/m/Y', strtotime($row['fecha_nacimiento'])) : '—' ?></td>
                                    <td>
                                        <?php 
                                        $est = mb_strtolower($row['matricula_estado'] ?? '');
                                        $fechaAbanTxt = (!empty($row['fecha_abandono']) && $row['fecha_abandono'] !== '0000-00-00') ? ' (' . date('d/m/Y', strtotime($row['fecha_abandono'])) . ')' : '';
                                        if (strpos($est, 'fin') !== false) {
                                            echo '<span class="badge-status badge-finalizado">' . htmlspecialchars($row['matricula_estado']) . '</span>';
                                        } elseif (strpos($est, 'aban') !== false || strpos($est, 'baja') !== false || strpos($est, 'cancel') !== false || strpos($est, 'anul') !== false) {
                                            echo '<span class="badge-status badge-abandono" title="Fecha: ' . trim($fechaAbanTxt, ' ()') . '">' . htmlspecialchars($row['matricula_estado']) . $fechaAbanTxt . '</span>';
                                        } else {
                                            echo '<span class="badge-status badge-otros">' . htmlspecialchars($row['matricula_estado'] ?? '—') . '</span>';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($row['envio_claves'])): ?>
                                            <span class="badge-status badge-finalizado" title="Enviado el <?= $row['fecha_claves'] ? date('d/m/Y', strtotime($row['fecha_claves'])) : '' ?>">SÍ <?= $row['fecha_claves'] ? '(' . date('d/m/Y', strtotime($row['fecha_claves'])) . ')' : '' ?></span>
                                        <?php else: ?>
                                            <span class="badge-status badge-abandono">NO</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($row['certificables'] ?? '—') ?></td>
                                    <td><?= !empty($row['diploma_entregado']) ? '<span class="badge-status badge-finalizado" style="font-size: 0.75rem;">SÍ ' . (!empty($row['diploma_tipo']) ? '(' . htmlspecialchars($row['diploma_tipo']) . ')' : '') . '</span>' : '<span class="badge-status badge-abandono" style="font-size: 0.75rem;">NO</span>' ?></td>
                                    <td><?= $row['fecha_comunicacion'] ? date('d/m/Y', strtotime($row['fecha_comunicacion'])) : '—' ?></td>
                                    <td style="text-align: center;">
                                        <input type="checkbox" name="facturable[<?= $row['matricula_id'] ?>]" value="1" <?= ($row['facturables'] ?? '') === 'SI' ? 'checked' : '' ?> style="width: 15px; height: 15px; cursor: pointer; vertical-align: middle;">
                                    </td>
                                    <td style="text-align: center;">
                                        <div class="actions-wrapper">
                                            <!-- Enviar Claves por Mail -->
                                            <button type="button" class="btn-action-relacion btn-email" title="Enviar Claves por Mail" onclick="enviarClavesAlumno(<?= $row['matricula_id'] ?>, '<?= htmlspecialchars(addslashes($row['alumno_nombre']), ENT_QUOTES) ?>', <?= (int)($row['envio_claves'] ?? 0) ?>, '<?= $row['fecha_claves'] ? date('d/m/Y', strtotime($row['fecha_claves'])) : '' ?>')">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                                            </button>
                                            <!-- Editar Matrícula -->
                                            <a href="ficha_matricula.php?id=<?= $row['matricula_id'] ?>&active_tab=tab-curso" class="btn-action-relacion btn-edit" title="Editar Matrícula / Estado Curso">
                                                 <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                             </a>
                                             <!-- Diploma / Certificado PDF -->
                                             <?php 
                                                 $evalRel = DiplomasManager::evaluarAptitud($row);
                                                 $isNoAptoRel = !$evalRel['apto'];
                                                 $docTipoRel = $isNoAptoRel ? 'certificado' : 'diploma';
                                                 $docTitleRel = $isNoAptoRel ? 'Descargar Certificado de Asistencia' : 'Descargar Diploma de Aprovechamiento';
                                             ?>
                                             <a href="pdf_diploma.php?alumno_id=<?= $row['alumno_id'] ?>&grupo_id=<?= $grupo_id ?>&accion_id=<?= $group['accion_id'] ?>&tipo=<?= $docTipoRel ?>" target="_blank" class="btn-action-relacion" style="background: <?= $isNoAptoRel ? '#ecfdf5' : '#eff6ff' ?>; color: <?= $isNoAptoRel ? '#059669' : '#2563eb' ?>; border: 1px solid <?= $isNoAptoRel ? '#6ee7b7' : '#93c5fd' ?>;" title="<?= $docTitleRel ?>">
                                                 <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 15l-5-5h3V4h4v6h3l-5 5z"></path><path d="M2 20h20v2H2z"></path></svg>
                                             </a>
                                            <!-- Ver Ficha Alumno -->
                                            <a href="ficha_alumno.php?id=<?= $row['alumno_id'] ?>" class="btn-action-relacion btn-user" title="Ficha del Alumno">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                                            </a>
                                            <!-- Documentos -->
                                            <a href="ficha_matricula.php?id=<?= $row['matricula_id'] ?>&active_tab=tab-docs" class="btn-action-relacion btn-doc" title="Documentación">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                                            </a>
                                            <!-- Dar de baja matrícula -->
                                            <a href="relacion_alumnos.php?grupo_id=<?= $grupo_id ?>&action=delete&matricula_id=<?= $row['matricula_id'] ?>" class="btn-action-relacion btn-delete" title="Eliminar Matrícula" onclick="return confirm('¿Seguro que deseas dar de baja este alumno de este grupo? (El alumno NO se borrará de la Intranet, solo se elimina esta matrícula).');">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if (!empty($alumnos)): ?>
                <div style="display: flex; justify-content: flex-end; margin-right: 5px;">
                    <button type="submit" class="btn-guardar">Guardar cambios</button>
                </div>
            <?php endif; ?>
        </form>

        <div class="footer-info">
            <div class="registros-count"><?= count($alumnos) ?> registros.</div>
            <a href="grupos.php" class="btn-volver">Volver</a>
        </div>
    </main>
</div>

<script>
function enviarClavesAlumno(matriculaId, alumnoNombre, yaEnviado, fechaEnviado) {
    if (yaEnviado == 1) {
        var msg = "¡ATENCIÓN!\n\nLas claves ya fueron enviadas previamente a " + alumnoNombre + (fechaEnviado ? " el " + fechaEnviado : "") + ".\n\n¿Estás seguro de que deseas volver a enviar las claves por correo electrónico?";
        if (!confirm(msg)) {
            return;
        }
    }
    
    var defaultSubject = "Acceso a Aula Virtual / Plataforma";
    var defaultBody = "Estimado/a {nombre},\n\nLe enviamos las credenciales de acceso para su curso {curso}:\n\nURL: {url}\nUsuario: {usuario}\nContraseña: {contrasena}\n\nUn cordial saludo.";
    
    var formData = new FormData();
    formData.append('matricula_id', matriculaId);
    formData.append('subject', defaultSubject);
    formData.append('body', defaultBody);
    
    fetch('api_send_matricula_keys.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            alert("✓ " + data.message);
            location.reload();
        } else {
            alert("❌ Error: " + (data.error || "No se pudo enviar el correo."));
        }
    })
    .catch(err => {
        alert("❌ Error de comunicación con el servidor: " + err);
    });
}
</script>
</body>
</html>
