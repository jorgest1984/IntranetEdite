<?php
// acciones_formativas.php
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_COORD, ROLE_PRACTICAS])) {
    header("Location: home.php");
    exit();
}

$is_subvencionada = (isset($_GET['context']) && $_GET['context'] === 'subvencionada');
$is_comercial = (isset($_GET['context']) && $_GET['context'] === 'comercial');

if ($is_subvencionada) {
    $page_title_prefix = 'FORMACIÓN SUBVENCIONADA';
    $back_url = 'formacion_subvencionada.php';
} elseif ($is_comercial) {
    $page_title_prefix = 'ACCIONES FORMATIVAS';
    $back_url = 'comerciales_acciones.php';
} else {
    $page_title_prefix = 'ACCIONES FORMATIVAS';
    $back_url = 'formacion_bonificada.php';
}

// Fetch lists for selects
$convocatorias = $pdo->query("SELECT id, nombre FROM convocatorias ORDER BY nombre ASC")->fetchAll();
$planes = $pdo->query("SELECT id, nombre FROM planes ORDER BY nombre ASC")->fetchAll();

// Dynamic lists from acciones_formativas table
// Helper function for safe filter queries
function getSafeDistinctValues($pdo, $column, $table = 'acciones_formativas') {
    try {
        return $pdo->query("SELECT DISTINCT $column FROM $table WHERE $column IS NOT NULL AND $column != '' ORDER BY $column ASC")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return [];
    }
}

$solicitantes = getSafeDistinctValues($pdo, 'solicitante');
$sectores = getSafeDistinctValues($pdo, 'sector');
$proveedores = getSafeDistinctValues($pdo, 'proveedor');
$catalogos = getSafeDistinctValues($pdo, 'catalogo');
$consultoras = getSafeDistinctValues($pdo, 'consultora');

// Lista completa de Tutores
$tutores = [];
try {
    $stmtTutores = $pdo->query("
        SELECT id, nombre FROM (
            SELECT u.id, CONCAT(u.nombre, ' ', u.apellidos) as nombre 
            FROM usuarios u 
            LEFT JOIN roles r ON u.rol_id = r.id 
            WHERE (r.nombre LIKE '%Tutor%' OR r.nombre LIKE '%Formador%' OR r.nombre LIKE '%Docente%' OR u.rol_id = 4)
            UNION
            SELECT a.id, CONCAT(a.nombre, ' ', a.primer_apellido, ' ', COALESCE(a.segundo_apellido, '')) as nombre 
            FROM alumnos a 
            JOIN profesorado_detalles p ON a.id = p.alumno_id 
            UNION
            SELECT u2.id, CONCAT(u2.nombre, ' ', u2.apellidos) as nombre
            FROM grupos g
            JOIN usuarios u2 ON (g.tutor_id = u2.id OR g.tutor_id_2 = u2.id OR g.tutor_reserva_id = u2.id)
            WHERE u2.nombre IS NOT NULL AND u2.nombre != ''
        ) t_all
        GROUP BY id, nombre
        ORDER BY nombre ASC
    ");
    if ($stmtTutores) $tutores = $stmtTutores->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}


$modalidades = ['TELEFORMACIÓN', 'PRESENCIAL', 'MIXTA', 'AULA VIRTUAL'];
$prioridades = ['Alta', 'Media', 'Baja'];

// Search Logic
$results = [];
$searched = false;
$current_plan_name = '';

if (!empty($_GET['plan_id'])) {
    $stmt = $pdo->prepare("SELECT nombre FROM planes WHERE id = ?");
    $stmt->execute([$_GET['plan_id']]);
    $current_plan_name = $stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET)) {
    $searched = true;
    $params = [];
    $sql = "SELECT af.*, COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) as titulo, c.moodle_id as curso_moodle_id, p.nombre as nombre_plan,
            (SELECT COUNT(*) FROM matriculas m 
             LEFT JOIN grupos g ON m.grupo_id = g.id 
             WHERE COALESCE(m.accion_id, g.accion_id) = af.id) as participantes
            FROM acciones_formativas af
            LEFT JOIN cursos c ON af.curso_id = c.id
            LEFT JOIN planes p ON af.plan_id = p.id
            WHERE 1=1";

    if (!empty($_GET['nombre'])) {
        $sql .= " AND (af.titulo LIKE ? OR c.nombre_largo LIKE ?)";
        $params[] = "%" . $_GET['nombre'] . "%";
        $params[] = "%" . $_GET['nombre'] . "%";
    }
    if (!empty($_GET['convocatoria_id'])) {
        $sql .= " AND p.convocatoria_id = ?";
        $params[] = $_GET['convocatoria_id'];
    }
    if (!empty($_GET['plan_id'])) {
        $sql .= " AND af.plan_id = ?";
        $params[] = $_GET['plan_id'];
    }
    if (!empty($_GET['solicitante'])) {
        $sql .= " AND af.solicitante = ?";
        $params[] = $_GET['solicitante'];
    }
    if (!empty($_GET['sector'])) {
        $sql .= " AND af.sector = ?";
        $params[] = $_GET['sector'];
    }
    if (!empty($_GET['proveedor'])) {
        $sql .= " AND af.proveedor = ?";
        $params[] = $_GET['proveedor'];
    }
    if (!empty($_GET['catalogo'])) {
        $sql .= " AND af.catalogo = ?";
        $params[] = $_GET['catalogo'];
    }
    if (!empty($_GET['consultora'])) {
        $sql .= " AND af.consultora = ?";
        $params[] = $_GET['consultora'];
    }
    if (!empty($_GET['id_accion'])) {
        $sql .= " AND af.id = ?";
        $params[] = $_GET['id_accion'];
    }
    if (!empty($_GET['prioridad'])) {
        $sql .= " AND af.prioridad = ?";
        $params[] = $_GET['prioridad'];
    }
    if (!empty($_GET['modalidad'])) {
        $sql .= " AND af.modalidad = ?";
        $params[] = $_GET['modalidad'];
    }
    if (!empty($_GET['tutor_id'])) {
        $sql .= " AND EXISTS (
            SELECT 1 FROM grupos g_tut 
            WHERE g_tut.accion_id = af.id 
            AND (g_tut.tutor_id = ? OR g_tut.tutor_id_2 = ? OR g_tut.tutor_reserva_id = ?)
        )";
        $params[] = (int)$_GET['tutor_id'];
        $params[] = (int)$_GET['tutor_id'];
        $params[] = (int)$_GET['tutor_id'];
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $results = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $current_plan_name ? 'Cursos del Plan: ' . htmlspecialchars($current_plan_name) : ($is_subvencionada ? 'Formación Subvencionada' : 'Acciones Formativas') ?> - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        /* ===== ACCIONES FORMATIVAS STYLES ===== */

        /* Search Card Premium */
        .search-card-premium {
            background: var(--glass-bg);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            margin-bottom: 2rem;
            box-shadow: var(--glass-shadow);
            overflow: hidden;
            transition: background-color 0.4s ease, border-color 0.4s ease;
        }

        .card-header-premium {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-hover) 100%);
            padding: 1rem 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 15px rgba(0, 108, 228, 0.15);
        }

        .card-header-premium h2 {
            margin: 0;
            font-size: 0.95rem;
            font-weight: 800;
            color: white;
            text-transform: uppercase;
            letter-spacing: 2px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: 1.25rem;
            padding: 2rem;
        }

        .form-group-custom {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
        }

        .form-group-custom.span-12 { grid-column: span 12; }
        .form-group-custom.span-8 { grid-column: span 8; }
        .form-group-custom.span-6 { grid-column: span 6; }
        .form-group-custom.span-5 { grid-column: span 5; }
        .form-group-custom.span-4 { grid-column: span 4; }
        .form-group-custom.span-3 { grid-column: span 3; }
        .form-group-custom.span-2 { grid-column: span 2; }

        .form-group-custom label {
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        /* Results Card Layout */
        .results-section-premium {
            background: var(--glass-bg);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            box-shadow: var(--glass-shadow);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .results-header-premium {
            background: rgba(0, 108, 228, 0.03);
            padding: 1.25rem 2rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .results-header-premium h2 {
            margin: 0;
            font-size: 1rem;
            font-weight: 800;
            color: var(--primary-color);
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        /* Table */
        .table-premium {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.85rem;
        }
        
        .table-premium th {
            background: rgba(0, 108, 228, 0.04);
            border-bottom: 2px solid var(--border-color);
            padding: 1rem 1.5rem;
            text-align: left;
            color: var(--primary-color);
            font-weight: 700;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .table-premium td {
            padding: 1rem 1.5rem;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-color);
        }

        .table-premium tr:last-child td {
            border-bottom: none;
        }

        .table-premium tr:hover td {
            background-color: rgba(0, 108, 228, 0.015);
        }

        .btn-action {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            border-radius: 8px;
            background: var(--input-bg);
            border: 1px solid var(--border-color);
            color: var(--primary-color);
            transition: all 0.2s;
            text-decoration: none;
        }
        
        .btn-action:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 108, 228, 0.15);
            border-color: var(--primary-color);
        }

        /* Loading Spinner */
        .syncing { animation: spin 1s linear infinite; color: #ea580c !important; }
        @keyframes spin { 100% { transform: rotate(360deg); } }

        /* Tabs Styles */
        .tabs-header-af {
            display: flex;
            gap: 8px;
            margin-bottom: 1.5rem;
            padding-left: 5px;
        }

        .tab-af-btn {
            padding: 10px 24px;
            background: var(--glass-bg);
            border: 1px solid var(--glass-border);
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.25s ease;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .tab-af-btn:hover {
            background: rgba(0, 108, 228, 0.04);
            color: var(--primary-color);
            border-color: var(--card-hover-border);
        }

        .tab-af-btn.active {
            background: var(--primary-color);
            color: white !important;
            border-color: var(--primary-color);
            box-shadow: 0 4px 12px rgba(0, 108, 228, 0.2);
        }

        /* Form Styles for Tab */
        .form-card-tab {
            background: var(--v2-surface, #ffffff);
            border: 1px solid var(--v2-border, var(--glass-border));
            padding: 20px 24px;
            border-radius: 16px;
            max-width: 1040px;
            margin: 0 auto;
            box-shadow: var(--v2-shadow-sm, var(--glass-shadow));
        }
        
        .section-title-tab {
            color: var(--primary-color);
            font-size: 0.82rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border-bottom: 1px solid var(--v2-border, var(--border-color));
            padding-bottom: 7px;
            margin: 14px 0 12px 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .section-title-tab:first-of-type {
            margin-top: 0;
        }
        
        .grid-form-tab {
            display: grid;
            grid-template-columns: repeat(12, minmax(0, 1fr));
            gap: 12px 14px;
            align-items: end;
        }
        
        .form-group-tab {
            display: flex;
            flex-direction: column;
            gap: 5px;
            min-width: 0;
        }
        
        .form-group-tab label {
            display: block;
            font-size: 0.72rem !important;
            font-weight: 700 !important;
            color: var(--v2-ink-2, var(--text-muted)) !important;
            margin: 0 !important;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }
        
        .form-group-tab .form-control {
            width: 100% !important;
            min-height: 40px;
            box-sizing: border-box !important;
            padding: 0.45rem 0.8rem !important;
        }
        
        .moodle-sync-box-tab {
            background: rgba(37, 99, 235, 0.06);
            border: 1px solid rgba(37, 99, 235, 0.18);
            padding: 11px 15px;
            border-radius: 11px;
            margin-top: 16px;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        /* Responsive Media Queries */
        @media (max-width: 768px) {
            .app-container {
                flex-direction: column !important;
            }
            .main-content {
                padding: 15px !important;
                width: 100% !important;
                box-sizing: border-box !important;
                overflow-x: hidden !important;
            }
            .card-header-premium {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 12px !important;
                padding: 15px !important;
            }
            .card-header-premium h2 {
                text-align: center !important;
            }
            .form-grid {
                padding: 15px !important;
                gap: 12px !important;
            }
            .form-group-custom {
                grid-column: span 12 !important;
            }
            .tabs-header-af {
                flex-direction: column !important;
                gap: 5px !important;
                padding-left: 0 !important;
            }
            .tab-af-btn {
                border-radius: 6px !important;
                border: 1px solid var(--glass-border) !important;
                text-align: center !important;
                padding: 12px 15px !important;
            }
            .form-card-tab {
                padding: 15px !important;
                border-radius: 8px !important;
            }
            .grid-form-tab {
                grid-template-columns: 1fr !important;
                gap: 12px !important;
            }
            .moodle-sync-box-tab {
                flex-direction: column !important;
                align-items: flex-start !important;
                gap: 8px !important;
            }
            
            /* Responsive Table (Cards transformation) */
            .table-premium, .table-premium thead, .table-premium tbody, .table-premium th, .table-premium td, .table-premium tr {
                display: block !important;
                width: 100% !important;
                box-sizing: border-box !important;
            }
            .table-premium thead {
                display: none !important;
            }
            .table-premium tr {
                margin-bottom: 20px !important;
                border: 1px solid var(--border-color) !important;
                border-radius: 12px !important;
                background: var(--glass-bg) !important;
                box-shadow: var(--glass-shadow) !important;
                padding: 12px !important;
            }
            .table-premium td {
                display: flex !important;
                justify-content: space-between !important;
                align-items: center !important;
                border-bottom: 1px solid var(--border-color) !important;
                padding: 12px 5px !important;
                text-align: right !important;
                white-space: normal !important;
                color: var(--text-color) !important;
            }
            .table-premium td:last-child {
                border-bottom: none !important;
            }
            .table-premium td::before {
                content: attr(data-label) !important;
                font-weight: 700 !important;
                color: var(--primary-color) !important;
                font-size: 0.75rem !important;
                text-transform: uppercase !important;
                text-align: left !important;
                margin-right: 15px !important;
                flex-shrink: 0 !important;
            }
            .table-premium td div {
                text-align: right !important;
            }
        }
    </style>
</head>
<body>

<div class="app-container">
    <?php include 'includes/fp_sidebar.php'; ?>

    <main class="main-content" style="flex: 1; overflow-y: auto;">
        
        <?php if (!empty($_GET['msg'])): ?>
            <div style="background: #dcfce7; border-left: 4px solid #16a34a; padding: 15px; margin: 15px 0; color: #15803d; border-radius: 4px; font-weight: bold; font-size: 0.85rem;">
                ✓ <?= htmlspecialchars($_GET['msg']) ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($_GET['error'])): ?>
            <div style="background: #fee2e2; border-left: 4px solid #dc2626; padding: 15px; margin: 15px 0; color: #b91c1c; border-radius: 4px; font-weight: bold; font-size: 0.85rem;">
                ✗ Error: <?= htmlspecialchars($_GET['error']) ?>
            </div>
        <?php endif; ?>
          <div class="search-card-premium">
            <div class="card-header-premium" style="display: flex; justify-content: space-between; align-items: center; padding: 1rem 2rem;">
                <h2 style="margin: 0; color: white; font-size: 0.95rem; font-weight: 800; text-transform: uppercase; letter-spacing: 2px;"><?= $current_plan_name ? 'CURSOS DEL PLAN: ' . htmlspecialchars($current_plan_name) : ($page_title_prefix . ' - FILTROS DE BÚSQUEDA') ?></h2>
                <div style="display: flex; gap: 10px; align-items: center;">
                    <?php if ($current_plan_name): ?>
                        <button type="button" onclick="document.getElementById('searchForm').style.display = (document.getElementById('searchForm').style.display === 'none' ? 'block' : 'none')" class="btn btn-glass" style="font-size: 0.7rem; padding: 4px 10px; cursor:pointer; color: white; border: 1px solid rgba(255,255,255,0.3);">🔍 Filtros</button>
                    <?php endif; ?>
                </div>
            </div>
            
            <form id="searchForm" method="GET" style="margin:0; <?= $current_plan_name ? 'display: none;' : '' ?>">
                <input type="hidden" name="context" value="<?= htmlspecialchars($_GET['context'] ?? '') ?>">
                
                <div class="form-grid">
                    <!-- Fila 1 -->
                    <div class="form-group-custom span-6">
                        <label>Nombre:</label>
                        <input type="text" name="nombre" value="<?= htmlspecialchars($_GET['nombre'] ?? '') ?>" class="form-control" style="width: 100%;">
                    </div>
                    
                    <div class="form-group-custom span-6">
                        <label>Plan:</label>
                        <select name="plan_id" class="form-control" style="width: 100%;">
                            <option value="">Todos los planes</option>
                            <?php foreach ($planes as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= (($_GET['plan_id'] ?? '') == $p['id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Fila 2 -->
                    <div class="form-group-custom span-4">
                        <label>Convocatoria:</label>
                        <select name="convocatoria_id" class="form-control" style="width: 100%;">
                            <option value="">Todas</option>
                            <?php foreach ($convocatorias as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= (($_GET['convocatoria_id'] ?? '') == $c['id']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-4">
                        <label>Solicitante:</label>
                        <select name="solicitante" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($solicitantes as $s): ?>
                                <option value="<?= htmlspecialchars($s) ?>" <?= (($_GET['solicitante'] ?? '') == $s) ? 'selected' : '' ?>><?= htmlspecialchars($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-4">
                        <label>Sector:</label>
                        <select name="sector" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($sectores as $s): ?>
                                <option value="<?= htmlspecialchars($s) ?>" <?= (($_GET['sector'] ?? '') == $s) ? 'selected' : '' ?>><?= htmlspecialchars($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Fila 3 -->
                    <div class="form-group-custom span-4">
                        <label>Proveedor:</label>
                        <select name="proveedor" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($proveedores as $p): ?>
                                <option value="<?= htmlspecialchars($p) ?>" <?= (($_GET['proveedor'] ?? '') == $p) ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-4">
                        <label>Catálogo:</label>
                        <select name="catalogo" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($catalogos as $c): ?>
                                <option value="<?= htmlspecialchars($c) ?>" <?= (($_GET['catalogo'] ?? '') == $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-4">
                        <label>Consultora:</label>
                        <select name="consultora" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($consultoras as $c): ?>
                                <option value="<?= htmlspecialchars($c) ?>" <?= (($_GET['consultora'] ?? '') == $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Fila 4 -->
                    <div class="form-group-custom span-3">
                        <label>Num. acción:</label>
                        <input type="text" name="id_accion" class="form-control" value="<?= htmlspecialchars($_GET['id_accion'] ?? '') ?>" style="width: 100%;">
                    </div>
                    
                    <div class="form-group-custom span-3">
                        <label>Prioridad:</label>
                        <select name="prioridad" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($prioridades as $p): ?>
                                <option value="<?= $p ?>" <?= (($_GET['prioridad'] ?? '') == $p) ? 'selected' : '' ?>><?= $p ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-3">
                        <label>Modalidad:</label>
                        <select name="modalidad" class="form-control" style="width: 100%;">
                            <option value=""></option>
                            <?php foreach ($modalidades as $m): ?>
                                <option value="<?= $m ?>" <?= (($_GET['modalidad'] ?? '') == $m) ? 'selected' : '' ?>><?= $m ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group-custom span-3">
                        <label>Tutor / Docente:</label>
                        <select name="tutor_id" class="form-control" style="width: 100%;">
                            <option value="">--- Todos los tutores ---</option>
                            <?php foreach ($tutores as $tut): ?>
                                <option value="<?= $tut['id'] ?>" <?= (($_GET['tutor_id'] ?? '') == $tut['id']) ? 'selected' : '' ?>><?= htmlspecialchars($tut['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Botón de Búsqueda -->
                    <div style="grid-column: span 12; display: flex; justify-content: center; margin-top: 15px; align-items: center;">
                        <button type="submit" class="btn btn-primary" style="padding: 0.65rem 2.5rem;">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle; margin-right: 4px;"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                            Buscar
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <?php if (!empty($_GET['plan_id'])): ?>
        <div class="tabs-header-af">
            <button class="tab-af-btn active" data-tab="tab-listado" onclick="switchTab('tab-listado')">Listado de Acciones</button>
            <button class="tab-af-btn" data-tab="tab-nueva" onclick="switchTab('tab-nueva')">Nueva Acción Formativa</button>
        </div>
        <?php endif; ?>

        <div id="tab-listado" class="tab-content-af active">
            <div class="results-section-premium">
                <div class="results-header-premium">
                    <h2>Gestión de Acciones Formativas</h2>
                    <div>
                        <button type="button" class="btn btn-glass" style="border: 1px solid var(--border-color); font-size: 0.78rem; padding: 0.5rem 1rem;" onclick="window.print()">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="#475569" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle; margin-right: 4px;"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                            Imprimir Pantalla
                        </button>
                    </div>
                </div>

                <div class="table-responsive" style="background: transparent; border-radius: 0 0 16px 16px; box-shadow: none; border-bottom: none; overflow-x: auto; max-width: 100%;">
                    <table class="table-premium" style="width: 100%; border-collapse: collapse; min-width: 900px;">
                        <thead>
                            <tr style="border-bottom: 2px solid var(--border-color);">
                                <th style="text-align: left;">ID / CÓDIGO</th>
                                <th style="text-align: left;">NOMBRE DEL CURSO</th>
                                <th style="text-align: center;">MODALIDAD</th>
                                <th style="text-align: center;">DURACIÓN</th>
                                <th style="text-align: center;">MATRÍCULAS</th>
                                <th style="text-align: center;">ESTADO</th>
                                <th style="text-align: center;">ACCIONES</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($searched && count($results) > 0): ?>
                                <?php foreach ($results as $row): ?>
                                    <tr style="border-bottom: 1px solid var(--border-color); transition: background 0.2s;">
                                        <td data-label="ID / Código">
                                            <div style="font-weight: 800; color: var(--primary-color);">#<?= $row['id'] ?></div>
                                            <small style="color: var(--text-muted); font-weight: 600;"><?= htmlspecialchars($row['num_accion'] ?? '---') ?></small>
                                        </td>
                                        <td data-label="Nombre del Curso">
                                            <div style="font-weight: 700; color: var(--text-color); font-size: 0.9rem; white-space: normal;"><?= htmlspecialchars($row['titulo'] ?? '') ?></div>
                                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 2px;">
                                                <small style="color: var(--text-muted); font-weight: 600;"><?= htmlspecialchars($row['nombre_plan'] ?? 'Sin Plan') ?></small>
                                                <?php 
                                                $mCourseId = !empty($row['id_plataforma']) ? $row['id_plataforma'] : $row['curso_moodle_id'];
                                                if (!empty($mCourseId)): ?>
                                                    <div style="display: inline-flex; align-items: center; gap: 4px;">
                                                        <a href="https://aulavirtual.grupoefp.es/course/view.php?id=<?= $mCourseId ?>" target="_blank" style="display: inline-flex; align-items: center; gap: 4px; background: rgba(234, 88, 12, 0.1); color: #ea580c; border: 1px solid rgba(234, 88, 12, 0.3); padding: 2px 8px; border-radius: 6px; font-size: 0.68rem; font-weight: 800; text-decoration: none;" title="Abrir curso en Aula Virtual Moodle">
                                                            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg>
                                                            Moodle #<?= $mCourseId ?> ↗
                                                        </a>
                                                        <?php if (has_permission([ROLE_ADMIN])): ?>
                                                            <button type="button" onclick="openMoodleLinkModal(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['titulo'] ?? ''), ENT_QUOTES) ?>', <?= $mCourseId ?>)" style="background: none; border: none; cursor: pointer; color: #ea580c; padding: 2px 4px; font-size: 0.85rem;" title="Cambiar / Desvincular Moodle ID">
                                                                ✏️
                                                            </button>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <?php if (has_permission([ROLE_ADMIN])): ?>
                                                        <button type="button" onclick="openMoodleLinkModal(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['titulo'] ?? ''), ENT_QUOTES) ?>', 0)" style="display: inline-flex; align-items: center; gap: 4px; background: rgba(148, 163, 184, 0.1); color: var(--text-muted); border: 1px dashed rgba(148, 163, 184, 0.5); padding: 2px 8px; border-radius: 6px; font-size: 0.68rem; font-weight: 600; cursor: pointer;" title="Vincular a ID de Moodle existente">
                                                            + Vincular Moodle
                                                        </button>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td data-label="Modalidad" style="text-align: center;">
                                            <span style="background: rgba(0, 108, 228, 0.08); color: var(--primary-color); padding: 4px 10px; border-radius: 6px; font-size: 0.7rem; font-weight: 800;"><?= htmlspecialchars($row['modalidad'] ?? '') ?></span>
                                        </td>
                                        <td data-label="Duración" style="text-align: center; font-weight: 800; color: var(--text-color);"><?= $row['duracion'] ?>h</td>
                                        <td data-label="Matrículas" style="text-align: center;">
                                            <div style="background: rgba(148, 163, 184, 0.08); padding: 5px 10px; border-radius: 8px; display: inline-flex; align-items: center; gap: 5px;">
                                                <span style="font-weight: 800; color: var(--primary-color); font-size: 1rem;"><?= $row['participantes'] ?? 0 ?></span>
                                                <small style="font-weight: 700; color: var(--text-muted); font-size: 0.6rem;">ALUMNOS</small>
                                            </div>
                                        </td>
                                        <td data-label="Estado" style="text-align: center;">
                                            <span style="font-weight: 800; font-size: 0.75rem; color: <?= ($row['estado'] == 'ACTIVA' || $row['estado'] == 'En curso') ? '#16a34a' : '#ef4444' ?>;">
                                                ● <?= htmlspecialchars($row['estado'] ?? 'PENDIENTE') ?>
                                            </span>
                                        </td>
                                        <td data-label="Acciones">
                                            <div style="display: flex; gap: 8px; justify-content: center;">
                                                <a href="ficha_accion_formativa.php?id=<?= $row['id'] ?>" class="btn-action" style="color: #6366f1;" title="Ficha Acción Formativa">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                                </a>
                                                <a href="editar_unidades.php?id=<?= $row['id'] ?>" class="btn-action" style="color: #0284c7;" title="Unidades Didácticas">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2L2 7l10 5 10-5-10-5z"></path><path d="M2 17l10 5 10-5"></path><path d="M2 12l10 5 10-5"></path></svg>
                                                </a>
                                                <a href="imprimir_contenidos.php?id_accion=<?= $row['id'] ?>" target="_blank" class="btn-action" style="color: #dc2626;" title="Imprimir Contenidos">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                                                </a>
                                                <a href="imprimir_objetivos.php?id_accion=<?= $row['id'] ?>" target="_blank" class="btn-action" style="color: #f59e0b;" title="Imprimir Objetivos">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><circle cx="12" cy="12" r="6"></circle><circle cx="12" cy="12" r="2"></circle></svg>
                                                </a>
                                                <a href="imprimir_contenidos.php?id_accion=<?= $row['id'] ?>&tipo=resumido" target="_blank" class="btn-action" style="color: #2563eb;" title="Contenidos resumidos">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
                                                </a>
                                                <a href="editar_af.php?id=<?= $row['id'] ?>" class="btn-action" title="Editar Parámetros">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                                </a>
                                                <a href="gestion_matriculas.php?af_id=<?= $row['id'] ?>" class="btn-action" style="color: #16a34a;" title="Matricular Alumnos">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="17" y1="11" x2="23" y2="11"></line></svg>
                                                </a>
                                                <?php 
                                                $mCourseId = !empty($row['id_plataforma']) ? $row['id_plataforma'] : $row['curso_moodle_id'];
                                                ?>
                                                <button type="button" 
                                                        class="btn-action" 
                                                        style="color: #ea580c; border-color: rgba(234, 88, 12, 0.35); background: <?= !empty($mCourseId) ? 'rgba(234, 88, 12, 0.06)' : 'var(--input-bg)' ?>;" 
                                                        title="<?= !empty($mCourseId) ? 'Recrear / Actualizar en Moodle (ID actual: #' . $mCourseId . ')' : 'Crear Curso en Moodle' ?>" 
                                                        onclick="createMoodleCourse(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['titulo'] ?? '')) ?>', <?= !empty($mCourseId) ? $mCourseId : 'null' ?>)">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg>
                                                </button>
                                                <?php if (has_permission([ROLE_ADMIN])): ?>
                                                <a href="borrar_af.php?id=<?= $row['id'] ?>&csrf_token=<?= urlencode($_SESSION['csrf_token'] ?? '') ?>" class="btn-action" style="color: #ef4444;" title="Borrar Acción Formativa" onclick="return confirm('¿Seguro que deseas eliminar esta Acción Formativa? Esta acción no se puede deshacer y eliminará sus grupos y matrículas.');">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                                                </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php elseif ($searched): ?>
                                <tr>
                                    <td colspan="7" style="padding: 40px; text-align: center;">
                                        <div style="color: #ef4444; font-weight: 600; margin-bottom: 20px;">No se encontraron resultados para los filtros aplicados.</div>
                                        <?php if (!empty($_GET['plan_id'])): ?>
                                            <a href="nueva_af.php?plan_id=<?= (int)$_GET['plan_id'] ?>" class="btn btn-primary" style="text-decoration: none; padding: 10px 25px; display: inline-block;">
                                                Crear Nueva Acción Formativa para este Plan
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" style="padding: 40px; text-align: center; color: var(--text-muted);">Utilice los filtros superiores para comenzar la gestión.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if (!empty($_GET['plan_id'])): ?>
        <div id="tab-nueva" class="tab-content-af">
            <form action="procesar_nueva_af.php" method="POST" class="form-card-tab">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="plan_id" value="<?= (int)$_GET['plan_id'] ?>">
                
                <div class="section-title-tab">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                    Identificación de la Acción
                </div>
                
                <div class="grid-form-tab">
                    <div class="form-group-tab" style="grid-column: span 6;">
                        <label>Título Completo del Curso:</label>
                        <input type="text" name="titulo" class="form-control" placeholder="Ej: Gestión de Equipos de Trabajo" required>
                    </div>
                    <div class="form-group-tab" style="grid-column: span 3;">
                        <label>Nombre Corto / Abrev:</label>
                        <input type="text" name="abreviatura" class="form-control" placeholder="Ej: GET-2024" required>
                    </div>
                    <div class="form-group-tab" style="grid-column: span 3;">
                        <label>Nº de Acción (Código):</label>
                        <input type="text" name="num_accion" class="form-control" placeholder="0001">
                    </div>
                </div>

                <div class="section-title-tab">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2L2 7l10 5 10-5-10-5z"></path><path d="M2 17l10 5 10-5"></path><path d="M2 12l10 5 10-5"></path></svg>
                    Configuración Didáctica
                </div>

                <div class="grid-form-tab">
                    <div class="form-group-tab" style="grid-column: span 3;">
                        <label>Plan Estratégico:</label>
                        <select class="form-control" disabled style="opacity: 0.75;">
                            <option><?= htmlspecialchars($current_plan_name) ?></option>
                        </select>
                    </div>
                    <div class="form-group-tab" style="grid-column: span 3;">
                        <label>Modalidad:</label>
                        <select name="modalidad" class="form-control">
                            <option value="TELEFORMACIÓN">TELEFORMACIÓN</option>
                            <option value="PRESENCIAL">PRESENCIAL</option>
                            <option value="MIXTA">MIXTA</option>
                            <option value="AULA VIRTUAL">AULA VIRTUAL</option>
                        </select>
                    </div>
                    <div class="form-group-tab" style="grid-column: span 2;">
                        <label>Horas Totales:</label>
                        <input type="number" name="duracion" class="form-control" value="60">
                    </div>
                    <div class="form-group-tab" style="grid-column: span 4;">
                        <label>Familia Profesional:</label>
                        <select name="familia_profesional" class="form-control">
                            <option value=""></option>
                            <option value="Actividades Físicas y Deportivas">Actividades Físicas y Deportivas</option>
                            <option value="Actividades y Competencias Transversales">Actividades y Competencias Transversales</option>
                            <option value="Administración y Gestión">Administración y Gestión</option>
                            <option value="Agraria">Agraria</option>
                            <option value="Artes Gráficas">Artes Gráficas</option>
                            <option value="Artes y Artesanías">Artes y Artesanías</option>
                            <option value="Comercio y Marketing">Comercio y Marketing</option>
                            <option value="Edificación y Obra Civil">Edificación y Obra Civil</option>
                            <option value="Electricidad y Electrónica">Electricidad y Electrónica</option>
                            <option value="Energía y Agua">Energía y Agua</option>
                            <option value="Fabricación Mecánica">Fabricación Mecánica</option>
                            <option value="Hostelería y Turismo">Hostelería y Turismo</option>
                            <option value="Imagen Personal">Imagen Personal</option>
                            <option value="Imagen y Sonido">Imagen y Sonido</option>
                            <option value="Industrias Alimentarias">Industrias Alimentarias</option>
                            <option value="Industrias Extractivas">Industrias Extractivas</option>
                            <option value="Informática y Comunicaciones">Informática y Comunicaciones</option>
                            <option value="Instalación y Mantenimiento">Instalación y Mantenimiento</option>
                            <option value="Inteligencia Artificial y Data">Inteligencia Artificial y Data</option>
                            <option value="Madera, Mueble y Corcho">Madera, Mueble y Corcho</option>
                            <option value="Marítimo-Pesquera">Marítimo-Pesquera</option>
                            <option value="Química">Química</option>
                            <option value="Sanidad">Sanidad</option>
                            <option value="Seguridad y Medio Ambiente">Seguridad y Medio Ambiente</option>
                            <option value="Servicios Socioculturales y a la Comunidad">Servicios Socioculturales y a la Comunidad</option>
                            <option value="Textil, Confección y Piel">Textil, Confección y Piel</option>
                            <option value="Transporte y Mantenimiento de Vehículos">Transporte y Mantenimiento de Vehículos</option>
                            <option value="Vidrio y Cerámica">Vidrio y Cerámica</option>
                            <option value="Transversal">Transversal</option>
                        </select>
                    </div>
                </div>

                <div class="moodle-sync-box-tab">
                    <input type="checkbox" name="crear_moodle" id="crear_moodle_tab" checked style="width: 18px; height: 18px; cursor: pointer;">
                    <div>
                        <label for="crear_moodle_tab" style="font-weight: 700; color: var(--primary-color); cursor: pointer; display: block; font-size: 0.8rem; margin-bottom: 0;">Aprovisionar automáticamente en el Aula Virtual</label>
                        <span style="font-size: 0.7rem; color: var(--text-muted);">Se creará un curso en Moodle y se vinculará automáticamente.</span>
                    </div>
                </div>

                <div style="margin-top: 18px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                    <button type="button" class="btn" onclick="scrollToTop()" style="background: #dc2626; color: #ffffff; border: none; font-weight: 700; display: inline-flex; align-items: center; gap: 8px; padding: 0.65rem 1.5rem; border-radius: 8px; box-shadow: 0 4px 14px rgba(220, 38, 38, 0.3); cursor: pointer; transition: all 0.2s;">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="19" x2="12" y2="5"></line><polyline points="5 12 12 5 19 12"></polyline></svg>
                        Volver arriba
                    </button>
                    <button type="submit" class="btn btn-primary" style="padding: 0.65rem 2.5rem; border-radius: 8px; cursor: pointer;">Crear Acción Formativa</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <div style="text-align: center; margin-top: 30px;">
            <a href="<?= $back_url ?>" class="btn btn-glass" style="border: 1px solid var(--border-color); font-weight: 700; text-transform: uppercase; letter-spacing: 1px; text-decoration: none; display: inline-block;">« Volver</a>
        </div>

    </main>
</div>

<script>
function scrollToTop() {
    window.scrollTo({ top: 0, behavior: 'smooth' });
    const mainContent = document.querySelector('.main-content');
    if (mainContent) {
        mainContent.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

function switchTab(tabId) {
    document.querySelectorAll('.tab-af-btn').forEach(btn => btn.classList.remove('active'));
    document.querySelectorAll('.tab-content-af').forEach(content => content.classList.remove('active'));
    
    const activeBtn = document.querySelector(`.tab-af-btn[data-tab="${tabId}"]`);
    const activeContent = document.getElementById(tabId);
    
    if (activeBtn && activeContent) {
        activeBtn.classList.add('active');
        activeContent.classList.add('active');
        
        if (tabId === 'tab-nueva') {
            setTimeout(() => {
                activeContent.scrollIntoView({ behavior: 'smooth', block: 'start' });
                const mainContent = document.querySelector('.main-content');
                if (mainContent) {
                    const offset = activeContent.offsetTop - 20;
                    mainContent.scrollTo({ top: offset, behavior: 'smooth' });
                }
                const firstInput = activeContent.querySelector('input[name="titulo"]');
                if (firstInput) {
                    firstInput.focus({ preventScroll: true });
                }
            }, 60);
        } else if (tabId === 'tab-listado') {
            scrollToTop();
        }
    }
}

function createMoodleCourse(afId, title, existingId) {
    const actionText = existingId 
        ? `Esta acción formativa ya está vinculada al curso Moodle #${existingId}.\n\n¿Deseas recrear o actualizar el curso "${title}" en Moodle?`
        : `¿Deseas crear el curso "${title}" en Moodle?\n\nSe creará automáticamente en la categoría de su Plan/Convocatoria en el Aula Virtual y quedará vinculado a esta Acción Formativa.`;
    
    if (!confirm(actionText)) {
        return;
    }

    const csrfToken = '<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>';
    const btn = event.currentTarget;
    const originalHtml = btn.innerHTML;
    
    btn.innerHTML = '<svg class="syncing" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="2" x2="12" y2="6"></line><line x1="12" y1="18" x2="12" y2="22"></line><line x1="4.93" y1="4.93" x2="7.76" y2="7.76"></line><line x1="16.24" y1="16.24" x2="19.07" y2="19.07"></line><line x1="2" y1="12" x2="6" y2="12"></line><line x1="18" y1="12" x2="22" y2="12"></line><line x1="4.93" y1="19.07" x2="7.76" y2="16.24"></line><line x1="16.24" y1="7.76" x2="19.07" y2="4.93"></line></svg>';
    btn.disabled = true;

    fetch(`api_create_moodle_course.php?id=${afId}&csrf_token=${encodeURIComponent(csrfToken)}`)
        .then(res => res.json())
        .then(data => {
            btn.innerHTML = originalHtml;
            btn.disabled = false;
            if (data.success) {
                alert(`✅ ¡Éxito!\n${data.message}`);
                window.location.reload();
            } else {
                alert(`❌ Error al crear curso en Moodle:\n${data.error || 'Error desconocido'}`);
            }
        })
        .catch(err => {
            btn.innerHTML = originalHtml;
            btn.disabled = false;
            alert(`❌ Error de comunicación con el servidor:\n${err.message}`);
        });
}

function openMoodleLinkModal(afId, afTitle, currentMoodleId) {
    document.getElementById('modalAfId').value = afId;
    document.getElementById('modalAfTitle').textContent = `[#${afId}] ${afTitle}`;
    document.getElementById('modalMoodleId').value = (currentMoodleId && currentMoodleId > 0) ? currentMoodleId : '';
    document.getElementById('btnUnlinkMoodle').style.display = (currentMoodleId && currentMoodleId > 0) ? 'inline-block' : 'none';
    
    const modal = document.getElementById('moodleLinkModal');
    modal.style.display = 'flex';
}

function closeMoodleLinkModal() {
    document.getElementById('moodleLinkModal').style.display = 'none';
}

function submitMoodleLink(e) {
    e.preventDefault();
    const afId = document.getElementById('modalAfId').value;
    const moodleId = document.getElementById('modalMoodleId').value;
    
    if (!moodleId || parseInt(moodleId) <= 0) {
        alert('Por favor introduce un ID numérico válido de Moodle o pulsa "Desvincular".');
        return;
    }
    
    const btn = document.getElementById('btnSaveMoodleLink');
    btn.disabled = true;
    btn.innerHTML = 'Guardando...';
    
    const formData = new FormData();
    formData.append('action', 'link');
    formData.append('af_id', afId);
    formData.append('moodle_id', moodleId);
    
    fetch('api_relink_moodle.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = '💾 Guardar Vinculación';
        if (data.success) {
            alert('✅ ' + data.message);
            closeMoodleLinkModal();
            window.location.reload();
        } else {
            alert('❌ Error: ' + (data.error || 'No se pudo guardar la vinculación'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '💾 Guardar Vinculación';
        alert('❌ Error de comunicación: ' + err.message);
    });
}

function submitMoodleUnlink() {
    const afId = document.getElementById('modalAfId').value;
    if (!confirm('¿Seguro que deseas desvincular este curso de Moodle? Los alumnos permanecerán en Moodle pero la Intranet dejará de asociarlo a este curso.')) {
        return;
    }
    
    const btn = document.getElementById('btnUnlinkMoodle');
    btn.disabled = true;
    btn.innerHTML = 'Desvinculando...';
    
    const formData = new FormData();
    formData.append('action', 'unlink');
    formData.append('af_id', afId);
    
    fetch('api_relink_moodle.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = '🗑️ Desvincular';
        if (data.success) {
            alert('✅ ' + data.message);
            closeMoodleLinkModal();
            window.location.reload();
        } else {
            alert('❌ Error: ' + (data.error || 'No se pudo desvincular'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '🗑️ Desvincular';
        alert('❌ Error de comunicación: ' + err.message);
    });
}
</script>

<!-- Modal Vinculación Moodle -->
<div id="moodleLinkModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 9999; align-items: center; justify-content: center;">
    <div style="background: #ffffff; width: 90%; max-width: 480px; border-radius: 16px; padding: 24px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2); border: 1px solid var(--border-color);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 700; color: var(--text-color); display: flex; align-items: center; gap: 8px;">
                <span style="color: #ea580c;">🧡</span> Vincular / Desvincular Moodle
            </h3>
            <button type="button" onclick="closeMoodleLinkModal()" style="background: none; border: none; font-size: 1.2rem; cursor: pointer; color: var(--text-muted);">&times;</button>
        </div>
        
        <p id="modalAfTitle" style="font-size: 0.85rem; font-weight: 600; color: var(--primary-color); margin-bottom: 12px;"></p>
        
        <div style="background: #fff7ed; border: 1px solid #ffedd5; border-radius: 8px; padding: 12px; margin-bottom: 16px; font-size: 0.8rem; color: #9a3412;">
            💡 <strong>Gestión de Copias de Seguridad:</strong> Si restauraste un curso en Moodle y tiene un ID nuevo (ej: 68), escribe aquí el nuevo número. Se desvinculará la versión vieja y se reajustarán los grupos sin errores de duplicidad.
        </div>
        
        <form id="moodleLinkForm" onsubmit="submitMoodleLink(event)">
            <input type="hidden" id="modalAfId" name="af_id">
            
            <div style="margin-bottom: 20px;">
                <label style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; margin-bottom: 6px;">ID del Curso Moodle</label>
                <input type="number" id="modalMoodleId" name="moodle_id" placeholder="Ej: 68" style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border-color); font-size: 0.95rem; font-weight: 600;">
            </div>
            
            <div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: center;">
                <button type="button" id="btnUnlinkMoodle" onclick="submitMoodleUnlink()" style="background: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; padding: 10px 14px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer;" title="Desvincular Moodle completamente">
                    🗑️ Desvincular
                </button>
                <div style="display: flex; gap: 8px; margin-left: auto;">
                    <button type="button" onclick="closeMoodleLinkModal()" style="background: var(--bg-hover); color: var(--text-color); border: 1px solid var(--border-color); padding: 10px 14px; border-radius: 8px; font-weight: 600; font-size: 0.8rem; cursor: pointer;">
                        Cancelar
                    </button>
                    <button type="submit" id="btnSaveMoodleLink" style="background: #ea580c; color: white; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer;">
                        💾 Guardar Vinculación
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
</body>
</html>
