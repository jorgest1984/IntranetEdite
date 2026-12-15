<?php
// informe_diplomas.php - Informe de Envíos y Trazabilidad de Diplomas y Certificados
require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/DiplomasManager.php';

// Validar accesos
if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO, ROLE_TUTOR, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_LECTURA])) {
    header("Location: dashboard.php");
    exit();
}

$current_page = 'informe_diplomas.php';

// Asegurar tabla
DiplomasManager::ensureSetup($pdo);

// Parámetros de filtro
$filtro_texto = trim($_GET['q'] ?? '');
$filtro_tipo = trim($_GET['tipo'] ?? '');
$filtro_grupo = intval($_GET['grupo_id'] ?? 0);
$filtro_accion = intval($_GET['accion_id'] ?? 0);
$filtro_estado = trim($_GET['estado'] ?? '');
$filtro_desde = trim($_GET['desde'] ?? '');
$filtro_hasta = trim($_GET['hasta'] ?? '');

// Construir condición WHERE
$whereConditions = ["1=1"];
$params = [];

if ($filtro_texto !== '') {
    $whereConditions[] = "(a.nombre LIKE ? OR a.primer_apellido LIKE ? OR a.segundo_apellido LIKE ? OR a.dni LIKE ? OR ed.email LIKE ? OR ed.codigo_verificacion LIKE ?)";
    $like = "%{$filtro_texto}%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($filtro_tipo !== '' && in_array($filtro_tipo, ['diploma', 'certificado'])) {
    $whereConditions[] = "ed.tipo = ?";
    $params[] = $filtro_tipo;
}

if ($filtro_grupo > 0) {
    $whereConditions[] = "ed.grupo_id = ?";
    $params[] = $filtro_grupo;
}

if ($filtro_accion > 0) {
    $whereConditions[] = "ed.accion_id = ?";
    $params[] = $filtro_accion;
}

if ($filtro_estado !== '' && in_array($filtro_estado, ['enviado', 'error'])) {
    $whereConditions[] = "ed.estado = ?";
    $params[] = $filtro_estado;
}

if ($filtro_desde !== '') {
    $whereConditions[] = "DATE(ed.fecha_envio) >= ?";
    $params[] = $filtro_desde;
}

if ($filtro_hasta !== '') {
    $whereConditions[] = "DATE(ed.fecha_envio) <= ?";
    $params[] = $filtro_hasta;
}

$whereSql = implode(' AND ', $whereConditions);

// EXPORTACIÓN CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $sqlExport = "
        SELECT ed.id, ed.fecha_envio, ed.tipo, ed.email, ed.codigo_verificacion, ed.firma_digital, ed.estado,
               a.dni, CONCAT(a.nombre, ' ', a.primer_apellido, ' ', COALESCE(a.segundo_apellido, '')) as alumno_nombre,
               g.numero_grupo, af.num_accion, af.titulo as curso_titulo,
               u.nombre as usuario_nombre, u.apellidos as usuario_apellidos
        FROM envios_diplomas ed
        JOIN alumnos a ON ed.alumno_id = a.id
        LEFT JOIN grupos g ON ed.grupo_id = g.id
        LEFT JOIN acciones_formativas af ON af.id = COALESCE(NULLIF(g.accion_id, 0), ed.accion_id)
        LEFT JOIN usuarios u ON ed.usuario_id = u.id
        WHERE {$whereSql}
        ORDER BY ed.fecha_envio DESC
    ";
    $stmtExp = $pdo->prepare($sqlExport);
    $stmtExp->execute($params);
    $rowsExp = $stmtExp->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="informe_envios_diplomas_' . date('Ymd_His') . '.csv"');
    
    // BOM UTF-8 para Excel
    echo "\xEF\xBB\xBF";
    $fp = fopen('php://output', 'w');
    
    fputcsv($fp, [
        'ID', 'Fecha y Hora Envío', 'Tipo Documento', 'DNI Alumno', 'Nombre Alumno', 
        'Email Destino', 'Nº Acción', 'Curso', 'Grupo', 'Código CSV', 
        'Huella Digital (SHA256)', 'Enviado Por', 'Estado'
    ], ';');

    foreach ($rowsExp as $r) {
        fputcsv($fp, [
            $r['id'],
            date('d/m/Y H:i:s', strtotime($r['fecha_envio'])),
            ($r['tipo'] === 'diploma' ? 'Diploma de Aprovechamiento' : 'Certificado de Asistencia'),
            $r['dni'],
            trim($r['alumno_nombre']),
            $r['email'],
            $r['num_accion'],
            $r['curso_titulo'],
            $r['numero_grupo'],
            $r['codigo_verificacion'],
            $r['firma_digital'],
            trim($r['usuario_nombre'] . ' ' . ($r['usuario_apellidos'] ?? '')),
            strtoupper($r['estado'])
        ], ';');
    }
    fclose($fp);
    exit;
}

// Estadísticas globales (KPIs)
$stats = [
    'total' => 0,
    'diplomas' => 0,
    'certificados' => 0,
    'hoy' => 0
];
try {
    $stats['total'] = (int)$pdo->query("SELECT COUNT(*) FROM envios_diplomas WHERE estado = 'enviado'")->fetchColumn();
    $stats['diplomas'] = (int)$pdo->query("SELECT COUNT(*) FROM envios_diplomas WHERE tipo = 'diploma' AND estado = 'enviado'")->fetchColumn();
    $stats['certificados'] = (int)$pdo->query("SELECT COUNT(*) FROM envios_diplomas WHERE tipo = 'certificado' AND estado = 'enviado'")->fetchColumn();
    $stats['hoy'] = (int)$pdo->query("SELECT COUNT(*) FROM envios_diplomas WHERE DATE(fecha_envio) = CURDATE() AND estado = 'enviado'")->fetchColumn();
} catch (Exception $e) {}

// Obtener listado de grupos para el desplegable de filtros
$gruposDisponibles = [];
try {
    $stmtG = $pdo->query("
        SELECT DISTINCT g.id, g.numero_grupo, af.titulo, af.num_accion
        FROM envios_diplomas ed
        JOIN grupos g ON ed.grupo_id = g.id
        JOIN acciones_formativas af ON ed.accion_id = af.id
        ORDER BY g.id DESC
    ");
    $gruposDisponibles = $stmtG->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Paginación y Consulta de resultados
$page = max(1, intval($_GET['p'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$sqlCount = "
    SELECT COUNT(*) 
    FROM envios_diplomas ed
    JOIN alumnos a ON ed.alumno_id = a.id
    LEFT JOIN grupos g ON ed.grupo_id = g.id
    LEFT JOIN acciones_formativas af ON af.id = COALESCE(NULLIF(g.accion_id, 0), ed.accion_id)
    WHERE {$whereSql}
";
$stmtCount = $pdo->prepare($sqlCount);
$stmtCount->execute($params);
$totalRegistros = (int)$stmtCount->fetchColumn();
$totalPages = ceil($totalRegistros / $perPage);

$sqlQuery = "
    SELECT ed.*,
           a.dni, a.nombre, a.primer_apellido, a.segundo_apellido,
           g.numero_grupo, af.num_accion, af.titulo as curso_titulo,
           u.nombre as usuario_nombre, u.apellidos as usuario_apellidos
    FROM envios_diplomas ed
    JOIN alumnos a ON ed.alumno_id = a.id
    LEFT JOIN grupos g ON ed.grupo_id = g.id
    LEFT JOIN acciones_formativas af ON af.id = COALESCE(NULLIF(g.accion_id, 0), ed.accion_id)
    LEFT JOIN usuarios u ON ed.usuario_id = u.id
    WHERE {$whereSql}
    ORDER BY ed.fecha_envio DESC
    LIMIT {$perPage} OFFSET {$offset}
";
$stmtList = $pdo->prepare($sqlQuery);
$stmtList->execute($params);
$envios = $stmtList->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Informe de Envíos de Diplomas y Certificados - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 15px; }
        .breadcrumb { display: flex; gap: 8px; align-items: center; font-size: 0.85rem; color: #64748b; margin-bottom: 0.5rem; }
        .breadcrumb a { color: #0284c7; text-decoration: none; font-weight: 500; }
        .breadcrumb a:hover { text-decoration: underline; }

        /* KPI Cards */
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
        .kpi-card { background: white; border-radius: 10px; padding: 1.25rem; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,0.04); display: flex; align-items: center; gap: 15px; }
        .kpi-icon { width: 48px; height: 48px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
        .kpi-icon.blue { background: #e0f2fe; color: #0284c7; }
        .kpi-icon.green { background: #dcfce7; color: #16a34a; }
        .kpi-icon.teal { background: #ccfbf1; color: #0d9488; }
        .kpi-icon.purple { background: #f3e8ff; color: #9333ea; }
        .kpi-content h3 { margin: 0; font-size: 1.6rem; font-weight: 700; color: #1e293b; line-height: 1.2; }
        .kpi-content p { margin: 0; font-size: 0.8rem; color: #64748b; font-weight: 500; }

        /* Filters Card */
        .filters-card { background: white; border-radius: 10px; border: 1px solid #e2e8f0; padding: 1.25rem; margin-bottom: 1.5rem; box-shadow: 0 1px 3px rgba(0,0,0,0.04); }
        .filters-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: flex-end; }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 0.78rem; font-weight: 600; color: #475569; text-transform: uppercase; letter-spacing: 0.03em; }
        .form-control { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem; width: 100%; box-sizing: border-box; }
        .form-control:focus { outline: none; border-color: #0284c7; box-shadow: 0 0 0 2px rgba(2, 132, 199, 0.15); }
        .filter-actions { display: flex; gap: 8px; }

        /* Buttons */
        .btn { padding: 8px 14px; border-radius: 6px; font-weight: 600; font-size: 0.85rem; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; transition: all 0.15s; }
        .btn-primary { background: #0284c7; color: white; }
        .btn-primary:hover { background: #0369a1; }
        .btn-outline { background: white; border: 1px solid #cbd5e1; color: #475569; }
        .btn-outline:hover { background: #f8fafc; color: #1e293b; }
        .btn-success { background: #10b981; color: white; }
        .btn-success:hover { background: #059669; }
        .btn-pdf { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 5px 10px; font-size: 0.75rem; border-radius: 6px; }
        .btn-pdf:hover { background: #dbeafe; color: #1d4ed8; }

        /* Data Table */
        .table-responsive { background: white; border-radius: 10px; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,0.04); overflow-x: auto; margin-bottom: 1.5rem; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; text-align: left; }
        .data-table th { background: #f8fafc; color: #475569; font-weight: 600; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.04em; padding: 12px 14px; border-bottom: 1px solid #e2e8f0; }
        .data-table td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; color: #334155; vertical-align: middle; }
        .data-table tr:hover td { background: #f8fafc; }

        /* Badges */
        .badge-type { display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 12px; font-weight: 700; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.03em; }
        .badge-diploma { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
        .badge-certificado { background: #ccfbf1; color: #0f766e; border: 1px solid #99f6e4; }
        .badge-status { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 10px; font-weight: 600; font-size: 0.72rem; }
        .badge-success { background: #dcfce7; color: #15803d; }
        .badge-error { background: #fee2e2; color: #b91c1c; }

        .csv-code { font-family: 'Courier New', monospace; font-size: 0.75rem; font-weight: 700; color: #1e293b; background: #f1f5f9; padding: 2px 6px; border-radius: 4px; border: 1px solid #e2e8f0; display: inline-flex; align-items: center; gap: 5px; }
        .csv-copy-btn { border: none; background: transparent; cursor: pointer; color: #64748b; font-size: 0.75rem; padding: 0; }
        .csv-copy-btn:hover { color: #0284c7; }

        /* Pagination */
        .pagination { display: flex; justify-content: space-between; align-items: center; padding: 10px 15px; font-size: 0.85rem; color: #64748b; }
        .pagination-links { display: flex; gap: 6px; }
        .pagination-btn { padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 6px; background: white; color: #475569; text-decoration: none; font-weight: 500; font-size: 0.8rem; }
        .pagination-btn.active { background: #0284c7; color: white; border-color: #0284c7; font-weight: 700; }
        .pagination-btn:hover:not(.active) { background: #f8fafc; }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <div class="breadcrumb">
                        <a href="dashboard.php">Inicio</a>
                        <i class="fa-solid fa-chevron-right" style="font-size: 0.7rem;"></i>
                        <a href="informes.php">Informes</a>
                        <i class="fa-solid fa-chevron-right" style="font-size: 0.7rem;"></i>
                        <span>Envíos de Diplomas y Certificados</span>
                    </div>
                    <h1 style="margin: 0; font-size: 1.5rem; color: #0f172a; display: flex; align-items: center; gap: 10px;">
                        <i class="fa-solid fa-file-shield" style="color: #0284c7;"></i>
                        Informe de Envíos de Diplomas y Certificados
                    </h1>
                    <p style="margin: 4px 0 0 0; color: #64748b; font-size: 0.88rem;">
                        Registro histórico, trazabilidad de fecha/hora y copia electrónica certificada con firma digital.
                    </p>
                </div>
                <div style="display: flex; gap: 10px; align-items: center;">
                    <?php
                    $csvExportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
                    ?>
                    <a href="<?= htmlspecialchars($csvExportUrl) ?>" class="btn btn-success" title="Descargar informe completo en Excel / CSV">
                        <i class="fa-solid fa-file-excel"></i> Exportar a CSV
                    </a>
                    <a href="informes.php" class="btn btn-outline">
                        <i class="fa-solid fa-arrow-left"></i> Volver a Informes
                    </a>
                </div>
            </header>

            <!-- KPIs Resumen -->
            <div class="kpi-grid">
                <div class="kpi-card">
                    <div class="kpi-icon blue"><i class="fa-solid fa-paper-plane"></i></div>
                    <div class="kpi-content">
                        <h3><?= number_format($stats['total']) ?></h3>
                        <p>Total Envíos Registrados</p>
                    </div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-icon teal"><i class="fa-solid fa-graduation-cap"></i></div>
                    <div class="kpi-content">
                        <h3><?= number_format($stats['diplomas']) ?></h3>
                        <p>Diplomas de Aprovechamiento</p>
                    </div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-icon green"><i class="fa-solid fa-file-signature"></i></div>
                    <div class="kpi-content">
                        <h3><?= number_format($stats['certificados']) ?></h3>
                        <p>Certificados de Asistencia</p>
                    </div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-icon purple"><i class="fa-solid fa-calendar-day"></i></div>
                    <div class="kpi-content">
                        <h3><?= number_format($stats['hoy']) ?></h3>
                        <p>Enviados Hoy</p>
                    </div>
                </div>
            </div>

            <!-- Filtros de Búsqueda -->
            <div class="filters-card">
                <form method="GET" action="informe_diplomas.php" class="filters-grid">
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Buscar por Alumno / DNI / Email / CSV</label>
                        <input type="text" name="q" class="form-control" placeholder="Ej. García, 12345678Z, nombre@email.com, EFP-DIP..." value="<?= htmlspecialchars($filtro_texto) ?>">
                    </div>
                    <div class="form-group">
                        <label>Tipo Documento</label>
                        <select name="tipo" class="form-control">
                            <option value="">-- Todos los tipos --</option>
                            <option value="diploma" <?= $filtro_tipo === 'diploma' ? 'selected' : '' ?>>Diploma</option>
                            <option value="certificado" <?= $filtro_tipo === 'certificado' ? 'selected' : '' ?>>Certificado</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Grupo / Acción</label>
                        <select name="grupo_id" class="form-control">
                            <option value="">-- Todos los grupos --</option>
                            <?php foreach ($gruposDisponibles as $g): ?>
                                <option value="<?= $g['id'] ?>" <?= $filtro_grupo === (int)$g['id'] ? 'selected' : '' ?>>
                                    G<?= htmlspecialchars($g['numero_grupo']) ?> - <?= htmlspecialchars($g['titulo']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Fecha Desde</label>
                        <input type="date" name="desde" class="form-control" value="<?= htmlspecialchars($filtro_desde) ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha Hasta</label>
                        <input type="date" name="hasta" class="form-control" value="<?= htmlspecialchars($filtro_hasta) ?>">
                    </div>
                    <div class="form-group">
                        <label>Estado</label>
                        <select name="estado" class="form-control">
                            <option value="">-- Todos --</option>
                            <option value="enviado" <?= $filtro_estado === 'enviado' ? 'selected' : '' ?>>Enviado</option>
                            <option value="error" <?= $filtro_estado === 'error' ? 'selected' : '' ?>>Error</option>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filtrar</button>
                        <a href="informe_diplomas.php" class="btn btn-outline" title="Limpiar filtros"><i class="fa-solid fa-rotate-left"></i></a>
                    </div>
                </form>
            </div>

            <!-- Tabla de Datos -->
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Fecha y Hora Envío</th>
                            <th>Alumno</th>
                            <th>Email Notificado</th>
                            <th>Tipo Documento</th>
                            <th>Acción Formativa / Grupo</th>
                            <th>Firma / CSV</th>
                            <th>Enviado por</th>
                            <th>Estado</th>
                            <th style="text-align: center;">Copia Certificada</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($envios)): ?>
                            <tr>
                                <td colspan="9" style="text-align: center; padding: 2.5rem; color: #64748b;">
                                    <i class="fa-regular fa-folder-open" style="font-size: 2rem; margin-bottom: 8px; display: block; color: #94a3b8;"></i>
                                    No se encontraron registros de envíos con los filtros especificados.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($envios as $env): 
                                $isDiploma = ($env['tipo'] === 'diploma');
                                $nombreCompleto = trim($env['nombre'] . ' ' . $env['primer_apellido'] . ' ' . $env['segundo_apellido']);
                                $tsEnvio = strtotime($env['fecha_envio']);
                            ?>
                                <tr>
                                    <td>
                                        <strong style="color: #0f172a; display: block;">
                                            <i class="fa-regular fa-clock" style="color: #0284c7; margin-right: 4px;"></i>
                                            <?= date('d/m/Y', $tsEnvio) ?>
                                        </strong>
                                        <span style="font-size: 0.78rem; color: #64748b; font-weight: 600;">
                                            <?= date('H:i:s', $tsEnvio) ?> CET
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="color: #1e293b; display: block;"><?= htmlspecialchars($nombreCompleto) ?></strong>
                                        <span style="font-size: 0.75rem; color: #64748b; font-weight: 500;">DNI: <?= htmlspecialchars($env['dni']) ?></span>
                                    </td>
                                    <td>
                                        <span style="color: #334155; font-size: 0.82rem;">
                                            <i class="fa-regular fa-envelope" style="color: #94a3b8; margin-right: 4px;"></i>
                                            <?= htmlspecialchars($env['email']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($isDiploma): ?>
                                            <span class="badge-type badge-diploma">
                                                <i class="fa-solid fa-graduation-cap"></i> Diploma Aprovechamiento
                                            </span>
                                        <?php else: ?>
                                            <span class="badge-type badge-certificado">
                                                <i class="fa-solid fa-file-signature"></i> Certificado Asistencia
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="font-weight: 600; color: #1e293b; display: block;">
                                            Grupo <?= htmlspecialchars($env['numero_grupo'] ?? '1') ?>
                                        </span>
                                        <span style="font-size: 0.75rem; color: #64748b;" title="<?= htmlspecialchars($env['curso_titulo'] ?? '') ?>">
                                            <?= htmlspecialchars(mb_strimwidth($env['curso_titulo'] ?? '', 0, 32, '...')) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="csv-code" title="Huella SHA256: <?= htmlspecialchars($env['firma_digital'] ?? '') ?>">
                                            <span><?= htmlspecialchars($env['codigo_verificacion']) ?></span>
                                            <button type="button" class="csv-copy-btn" onclick="copiarCSV('<?= htmlspecialchars($env['codigo_verificacion']) ?>')" title="Copiar CSV">
                                                <i class="fa-regular fa-copy"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <span style="color: #475569; font-size: 0.8rem;">
                                            <?= htmlspecialchars(trim(($env['usuario_nombre'] ?? '') . ' ' . ($env['usuario_apellidos'] ?? ''))) ?: 'Sistema / Auto' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($env['estado'] === 'enviado'): ?>
                                            <span class="badge-status badge-success">
                                                <i class="fa-solid fa-check"></i> Enviado
                                            </span>
                                        <?php else: ?>
                                            <span class="badge-status badge-error" title="<?= htmlspecialchars($env['error_mensaje'] ?? 'Fallo en envío') ?>">
                                                <i class="fa-solid fa-xmark"></i> Error
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <a href="pdf_diploma.php?envio_id=<?= $env['id'] ?>" target="_blank" class="btn btn-pdf" title="Abrir y descargar copia del diploma con firma electrónica">
                                            <i class="fa-solid fa-file-pdf"></i> Ver Copia Firmada
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>

                <?php if ($totalPages > 1): ?>
                    <div class="pagination">
                        <div>Mostrando <strong><?= count($envios) ?></strong> de <strong><?= number_format($totalRegistros) ?></strong> registros</div>
                        <div class="pagination-links">
                            <?php for ($i = 1; $i <= $totalPages; $i++): 
                                $pageUrl = '?' . http_build_query(array_merge($_GET, ['p' => $i]));
                            ?>
                                <a href="<?= htmlspecialchars($pageUrl) ?>" class="pagination-btn <?= $i === $page ? 'active' : '' ?>">
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <script>
        function copiarCSV(csv) {
            navigator.clipboard.writeText(csv).then(() => {
                alert('Código CSV copiado al portapapeles: ' + csv);
            }).catch(err => {
                prompt('Copia este código CSV:', csv);
            });
        }
    </script>
</body>
</html>
