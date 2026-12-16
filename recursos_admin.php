<?php
// recursos_admin.php - Repositorio de Contenidos (PDF / SCORM) y Checklist de Montaje en Moodle (SOLO ADMIN)
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!can_access_recursos_admin()) {
    header("Location: home.php");
    exit();
}
$isRecursosAdmin = has_permission([ROLE_ADMIN]);

// Reutilizar inicialización de tablas y primera sincronización automática si está vacía
$pdo->exec("
    CREATE TABLE IF NOT EXISTS admin_cursos_recursos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(80) NULL,
        titulo VARCHAR(255) NOT NULL,
        curso_id INT NULL,
        moodle_id INT NULL,
        montado_moodle TINYINT(1) NOT NULL DEFAULT 0,
        tiene_pdf TINYINT(1) NOT NULL DEFAULT 0,
        tiene_scorm TINYINT(1) NOT NULL DEFAULT 0,
        notas TEXT NULL,
        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_curso_id (curso_id),
        KEY idx_moodle_id (moodle_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS admin_recursos_archivos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        curso_recurso_id INT NOT NULL,
        tipo ENUM('PDF','SCORM','OTRO') NOT NULL DEFAULT 'PDF',
        titulo VARCHAR(255) NOT NULL,
        nombre_archivo VARCHAR(255) NOT NULL,
        ruta_archivo VARCHAR(500) NOT NULL,
        tamano_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        subido_por INT NULL,
        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_curso_recurso (curso_recurso_id),
        CONSTRAINT fk_admin_rec_curso FOREIGN KEY (curso_recurso_id) REFERENCES admin_cursos_recursos(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Si la tabla está vacía, poblarla automáticamente con los cursos de Moodle y Acciones Formativas
$existingCount = (int)$pdo->query("SELECT COUNT(*) FROM admin_cursos_recursos")->fetchColumn();
if ($existingCount === 0) {
    $cursosInit = $pdo->query("SELECT id, moodle_id, nombre_corto, nombre_largo FROM cursos ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cursosInit as $c) {
        $mid = (int)($c['moodle_id'] ?? 0);
        $tit = trim((string)($c['nombre_largo'] ?? $c['nombre_corto'] ?? ''));
        if ($tit === '') continue;
        $pdo->prepare("INSERT INTO admin_cursos_recursos (codigo, titulo, curso_id, moodle_id, montado_moodle) VALUES (?, ?, ?, ?, ?)")
            ->execute([trim((string)($c['nombre_corto'] ?? '')) ?: null, $tit, (int)$c['id'], $mid > 0 ? $mid : null, $mid > 0 ? 1 : 0]);
    }
    $afsInit = $pdo->query("SELECT id, abreviatura, titulo, curso_id, id_plataforma FROM acciones_formativas ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($afsInit as $af) {
        $cid = (int)($af['curso_id'] ?? 0);
        $mid = is_numeric($af['id_plataforma'] ?? '') ? (int)$af['id_plataforma'] : 0;
        $tit = trim((string)($af['titulo'] ?? ''));
        if ($tit === '') continue;
        $chk = $pdo->prepare("SELECT id FROM admin_cursos_recursos WHERE (? > 0 AND curso_id = ?) OR (? > 0 AND moodle_id = ?) OR LOWER(TRIM(titulo)) = LOWER(?) LIMIT 1");
        $chk->execute([$cid, $cid, $mid, $mid, $tit]);
        if (!$chk->fetchColumn()) {
            $pdo->prepare("INSERT INTO admin_cursos_recursos (codigo, titulo, curso_id, moodle_id, montado_moodle) VALUES (?, ?, ?, ?, ?)")
                ->execute([trim((string)($af['abreviatura'] ?? '')) ?: null, $tit, $cid > 0 ? $cid : null, $mid > 0 ? $mid : null, $mid > 0 ? 1 : 0]);
        }
    }
}

// Cargar cursos con conteo de archivos PDF y SCORM
$cursos = $pdo->query("
    SELECT r.*,
           (SELECT COUNT(*) FROM admin_recursos_archivos f WHERE f.curso_recurso_id = r.id AND f.tipo = 'PDF') as pdf_count,
           (SELECT COUNT(*) FROM admin_recursos_archivos f WHERE f.curso_recurso_id = r.id AND f.tipo = 'SCORM') as scorm_count,
           (SELECT COUNT(*) FROM admin_recursos_archivos f WHERE f.curso_recurso_id = r.id) as total_files
    FROM admin_cursos_recursos r
    ORDER BY r.montado_moodle ASC, r.titulo ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Cargar biblioteca completa de archivos
$archivos = $pdo->query("
    SELECT f.*, r.codigo as curso_codigo, r.titulo as curso_titulo
    FROM admin_recursos_archivos f
    JOIN admin_cursos_recursos r ON r.id = f.curso_recurso_id
    ORDER BY f.creado_en DESC
")->fetchAll(PDO::FETCH_ASSOC);

// KPIs
$kpiTotal = count($cursos);
$kpiMontados = 0;
$kpiPendientes = 0;
$kpiConPdf = 0;
$kpiConScorm = 0;
$kpiSinContenido = 0;

foreach ($cursos as $c) {
    $hasPdf = ((int)$c['tiene_pdf'] === 1 || (int)$c['pdf_count'] > 0);
    $hasScorm = ((int)$c['tiene_scorm'] === 1 || (int)$c['scorm_count'] > 0);
    if ((int)$c['montado_moodle'] === 1) $kpiMontados++; else $kpiPendientes++;
    if ($hasPdf) $kpiConPdf++;
    if ($hasScorm) $kpiConScorm++;
    if (!$hasPdf && !$hasScorm) $kpiSinContenido++;
}

function fmt_bytes_admin($bytes) {
    $b = (float)$bytes;
    if ($b >= 1048576) return round($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return round($b / 1024, 1) . ' KB';
    return $b . ' B';
}

$aulaBase = rtrim(defined('MOODLE_AULA_VIRTUAL_URL') ? MOODLE_AULA_VIRTUAL_URL : 'https://aulavirtual.grupoefp.es', '/');
$csrfToken = $_SESSION['csrf_token'] ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recursos y Contenidos - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .rec-kpis {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .rec-kpi {
            background: var(--glass-bg);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 1.15rem 1.25rem;
            cursor: pointer;
            transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
            box-shadow: var(--glass-shadow);
            text-align: left;
        }
        .rec-kpi:hover, .rec-kpi.active-kpi {
            transform: translateY(-3px);
            border-color: var(--primary-color);
            box-shadow: 0 10px 24px -8px rgba(0, 108, 228, 0.25);
        }
        .rec-kpi-val {
            font-size: 1.75rem;
            font-weight: 800;
            color: var(--text-color);
            line-height: 1.1;
            font-variant-numeric: tabular-nums;
        }
        .rec-kpi-lbl {
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--text-muted);
            margin-top: 0.35rem;
        }
        .rec-tabs {
            display: inline-flex;
            gap: 6px;
            padding: 5px;
            border-radius: 14px;
            background: rgba(15, 23, 42, 0.05);
            border: 1px solid var(--border-color);
            margin-bottom: 1.25rem;
        }
        .dark-theme .rec-tabs { background: rgba(255,255,255,0.04); }
        .rec-tab-btn {
            border: none;
            background: transparent;
            color: var(--text-muted);
            font-weight: 700;
            font-size: 0.86rem;
            padding: 0.55rem 1.1rem;
            border-radius: 10px;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .rec-tab-btn.active {
            background: #ffffff;
            color: var(--primary-color);
            box-shadow: 0 2px 8px rgba(15,23,42,0.08);
        }
        .dark-theme .rec-tab-btn.active {
            background: rgba(59, 130, 246, 0.22);
            color: #93c5fd;
        }
        .rec-toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1rem;
        }
        .rec-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }
        .rec-pill {
            padding: 0.4rem 0.8rem;
            border-radius: 999px;
            border: 1px solid var(--border-color);
            background: var(--glass-bg);
            color: var(--text-muted);
            font-size: 0.76rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .rec-pill.active, .rec-pill:hover {
            background: var(--primary-color);
            color: #ffffff;
            border-color: var(--primary-color);
        }
        .toggle-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 0.32rem 0.7rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 700;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.18s ease;
            white-space: nowrap;
        }
        .toggle-chip.yes {
            background: rgba(16, 185, 129, 0.14);
            color: #059669;
            border-color: rgba(16, 185, 129, 0.3);
        }
        .dark-theme .toggle-chip.yes { color: #6ee7b7; }
        .toggle-chip.no {
            background: rgba(148, 163, 184, 0.14);
            color: #64748b;
            border-color: rgba(148, 163, 184, 0.28);
        }
        .dark-theme .toggle-chip.no { color: #94a3b8; }
        .toggle-chip.warn {
            background: rgba(245, 158, 11, 0.15);
            color: #b45309;
            border-color: rgba(245, 158, 11, 0.32);
        }
        .dark-theme .toggle-chip.warn { color: #fcd34d; }
        .mini-upload-btn {
            background: rgba(0, 108, 228, 0.1);
            color: var(--primary-color);
            border: 1px solid rgba(0, 108, 228, 0.25);
            border-radius: 7px;
            padding: 3px 8px;
            font-size: 0.72rem;
            font-weight: 700;
            cursor: pointer;
            margin-left: 5px;
        }
        .mini-upload-btn:hover {
            background: var(--primary-color);
            color: #fff;
        }
        .rec-modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(15, 23, 42, 0.55);
            backdrop-filter: blur(6px);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .rec-modal-overlay.open { display: flex; }
        .rec-modal {
            width: 100%;
            max-width: 560px;
            background: #ffffff;
            border-radius: 18px;
            border: 1px solid var(--border-color);
            box-shadow: 0 25px 50px -12px rgba(15,23,42,0.35);
            overflow: hidden;
        }
        .dark-theme .rec-modal { background: #0f172a; }
        .rec-modal-head {
            padding: 1.1rem 1.4rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .rec-modal-head h3 { margin: 0; font-size: 1.05rem; font-weight: 800; color: var(--text-color); }
        .rec-modal-body { padding: 1.35rem 1.4rem; max-height: 75vh; overflow-y: auto; }
        .progress-track {
            width: 100%;
            height: 10px;
            border-radius: 999px;
            background: rgba(148,163,184,0.2);
            overflow: hidden;
            margin-top: 10px;
            display: none;
        }
        .progress-fill {
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #006ce4, #0ea5e9);
            transition: width 0.15s ease;
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div class="page-title">
                <h1>📦 Recursos y Contenidos</h1>
                <p>Repositorio privado de temarios PDF y paquetes SCORM + checklist de montaje en Moodle</p>
            </div>
            <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
                <?php if ($isRecursosAdmin): ?>
                <button type="button" class="btn btn-glass" onclick="syncCursos()" style="border: 1px solid var(--border-color);">
                    🔄 Sincronizar Moodle / AAFF
                </button>
                <button type="button" class="btn btn-glass" onclick="openAddCourseModal()" style="border: 1px solid var(--border-color);">
                    ➕ Añadir Curso al Checklist
                </button>
                <?php endif; ?>
                <button type="button" class="btn btn-primary" onclick="openUploadModal(0, 'PDF')">
                    ⬆️ Subir PDF / SCORM
                </button>
            </div>
        </header>

        <!-- KPIs clicables como filtros -->
        <div class="rec-kpis">
            <button type="button" class="rec-kpi active-kpi" data-filter="all" onclick="applyQuickFilter('all', this)">
                <div class="rec-kpi-val" id="kpiTotal"><?= $kpiTotal ?></div>
                <div class="rec-kpi-lbl">Total Cursos en Checklist</div>
            </button>
            <button type="button" class="rec-kpi" data-filter="montados" onclick="applyQuickFilter('montados', this)">
                <div class="rec-kpi-val" style="color: #059669;" id="kpiMontados"><?= $kpiMontados ?></div>
                <div class="rec-kpi-lbl">✅ Montados en Moodle</div>
            </button>
            <button type="button" class="rec-kpi" data-filter="pendientes" onclick="applyQuickFilter('pendientes', this)">
                <div class="rec-kpi-val" style="color: #d97706;" id="kpiPendientes"><?= $kpiPendientes ?></div>
                <div class="rec-kpi-lbl">⏳ Faltan por Montar</div>
            </button>
            <button type="button" class="rec-kpi" data-filter="con_pdf" onclick="applyQuickFilter('con_pdf', this)">
                <div class="rec-kpi-val" style="color: #006ce4;" id="kpiPdf"><?= $kpiConPdf ?></div>
                <div class="rec-kpi-lbl">📄 Con Temario PDF</div>
            </button>
            <button type="button" class="rec-kpi" data-filter="con_scorm" onclick="applyQuickFilter('con_scorm', this)">
                <div class="rec-kpi-val" style="color: #7c3aed;" id="kpiScorm"><?= $kpiConScorm ?></div>
                <div class="rec-kpi-lbl">📦 Con Paquete SCORM</div>
            </button>
            <button type="button" class="rec-kpi" data-filter="sin_contenido" onclick="applyQuickFilter('sin_contenido', this)">
                <div class="rec-kpi-val" style="color: #dc2626;" id="kpiSinCont"><?= $kpiSinContenido ?></div>
                <div class="rec-kpi-lbl">⚠️ Sin PDF ni SCORM</div>
            </button>
        </div>

        <!-- Pestañas -->
        <div class="rec-tabs">
            <button type="button" class="rec-tab-btn active" id="tabBtnChecklist" onclick="switchRecTab('checklist')">📋 Checklist de Cursos (<?= $kpiTotal ?>)</button>
            <button type="button" class="rec-tab-btn" id="tabBtnFiles" onclick="switchRecTab('files')">🗂️ Biblioteca de Archivos (<?= count($archivos) ?>)</button>
        </div>

        <!-- TAB 1: CHECKLIST DE CURSOS -->
        <section id="paneChecklist" class="card" style="padding: 1.35rem;">
            <div class="rec-toolbar">
                <input type="text" id="courseFilterInput" placeholder="Buscar curso por código o título..." style="min-width: 260px; flex: 1; max-width: 420px;" oninput="filterCoursesTable()">
                <div class="rec-pills">
                    <button type="button" class="rec-pill active" data-pill="all" onclick="applyQuickFilter('all')">Todos</button>
                    <button type="button" class="rec-pill" data-pill="montados" onclick="applyQuickFilter('montados')">Montados Moodle</button>
                    <button type="button" class="rec-pill" data-pill="pendientes" onclick="applyQuickFilter('pendientes')">Faltan montar</button>
                    <button type="button" class="rec-pill" data-pill="con_pdf" onclick="applyQuickFilter('con_pdf')">Con PDF</button>
                    <button type="button" class="rec-pill" data-pill="sin_pdf" onclick="applyQuickFilter('sin_pdf')">Sin PDF</button>
                    <button type="button" class="rec-pill" data-pill="con_scorm" onclick="applyQuickFilter('con_scorm')">Con SCORM</button>
                    <button type="button" class="rec-pill" data-pill="sin_scorm" onclick="applyQuickFilter('sin_scorm')">Sin SCORM</button>
                    <button type="button" class="rec-pill" data-pill="completos" onclick="applyQuickFilter('completos')">Completos</button>
                </div>
            </div>

            <div class="table-responsive" style="max-height: 68vh; overflow: auto;">
                <table class="data-table no-responsive" id="coursesChecklistTable" style="width: 100%; min-width: 980px;">
                    <thead>
                        <tr>
                            <th>Curso / Código</th>
                            <th style="text-align: center;">Moodle</th>
                            <th style="text-align: center;">Temario PDF</th>
                            <th style="text-align: center;">Paquete SCORM</th>
                            <th>Notas</th>
                            <th style="text-align: right;">Recursos / Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($cursos as $c):
                        $cid = (int)$c['id'];
                        $montado = (int)$c['montado_moodle'] === 1;
                        $hasPdf = ((int)$c['tiene_pdf'] === 1 || (int)$c['pdf_count'] > 0);
                        $hasScorm = ((int)$c['tiene_scorm'] === 1 || (int)$c['scorm_count'] > 0);
                        $searchBlob = mb_strtolower(trim(($c['codigo'] ?? '') . ' ' . $c['titulo'] . ' ' . ($c['notas'] ?? '')), 'UTF-8');
                    ?>
                        <tr data-id="<?= $cid ?>"
                            data-search="<?= htmlspecialchars($searchBlob) ?>"
                            data-montado="<?= $montado ? '1' : '0' ?>"
                            data-pdf="<?= $hasPdf ? '1' : '0' ?>"
                            data-scorm="<?= $hasScorm ? '1' : '0' ?>">
                            <td>
                                <div style="font-weight: 700; color: var(--text-color);">
                                    <?= htmlspecialchars($c['titulo']) ?>
                                </div>
                                <div style="font-size: 0.76rem; color: var(--text-muted); margin-top: 2px; display: flex; gap: 10px; flex-wrap: wrap;">
                                    <?php if (!empty($c['codigo'])): ?>
                                        <span>Código: <strong><?= htmlspecialchars($c['codigo']) ?></strong></span>
                                    <?php endif; ?>
                                    <?php if (!empty($c['moodle_id'])): ?>
                                        <a href="<?= $aulaBase ?>/course/view.php?id=<?= (int)$c['moodle_id'] ?>" target="_blank" style="color: var(--primary-color); font-weight: 600; text-decoration: none;">
                                            🔗 Moodle #<?= (int)$c['moodle_id'] ?> ↗
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td style="text-align: center;">
                                <?php if ($isRecursosAdmin): ?>
                                <button type="button"
                                        class="toggle-chip <?= $montado ? 'yes' : 'warn' ?>"
                                        onclick="toggleCourseFlag(<?= $cid ?>, 'montado_moodle', this)">
                                    <?= $montado ? '✅ Montado' : '⏳ Pendiente' ?>
                                </button>
                                <?php else: ?>
                                <span class="toggle-chip <?= $montado ? 'yes' : 'warn' ?>" style="cursor: default;">
                                    <?= $montado ? '✅ Montado' : '⏳ Pendiente' ?>
                                </span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center;">
                                <?php if ($isRecursosAdmin): ?>
                                <button type="button"
                                        class="toggle-chip <?= $hasPdf ? 'yes' : 'no' ?>"
                                        onclick="toggleCourseFlag(<?= $cid ?>, 'tiene_pdf', this)">
                                    <?= $hasPdf ? ('📄 Sí' . ((int)$c['pdf_count'] > 0 ? ' (' . (int)$c['pdf_count'] . ')' : '')) : '— No' ?>
                                </button>
                                <?php else: ?>
                                <span class="toggle-chip <?= $hasPdf ? 'yes' : 'no' ?>" style="cursor: default;">
                                    <?= $hasPdf ? ('📄 Sí' . ((int)$c['pdf_count'] > 0 ? ' (' . (int)$c['pdf_count'] . ')' : '')) : '— No' ?>
                                </span>
                                <?php endif; ?>
                                <button type="button" class="mini-upload-btn" title="Subir PDF a este curso" onclick="openUploadModal(<?= $cid ?>, 'PDF')">+ PDF</button>
                            </td>
                            <td style="text-align: center;">
                                <?php if ($isRecursosAdmin): ?>
                                <button type="button"
                                        class="toggle-chip <?= $hasScorm ? 'yes' : 'no' ?>"
                                        onclick="toggleCourseFlag(<?= $cid ?>, 'tiene_scorm', this)">
                                    <?= $hasScorm ? ('📦 Sí' . ((int)$c['scorm_count'] > 0 ? ' (' . (int)$c['scorm_count'] . ')' : '')) : '— No' ?>
                                </button>
                                <?php else: ?>
                                <span class="toggle-chip <?= $hasScorm ? 'yes' : 'no' ?>" style="cursor: default;">
                                    <?= $hasScorm ? ('📦 Sí' . ((int)$c['scorm_count'] > 0 ? ' (' . (int)$c['scorm_count'] . ')' : '')) : '— No' ?>
                                </span>
                                <?php endif; ?>
                                <button type="button" class="mini-upload-btn" title="Subir SCORM (.zip) a este curso" onclick="openUploadModal(<?= $cid ?>, 'SCORM')">+ SCORM</button>
                            </td>
                            <td style="min-width: 180px;">
                                <?php if ($isRecursosAdmin): ?>
                                <input type="text"
                                       value="<?= htmlspecialchars($c['notas'] ?? '') ?>"
                                       placeholder="Añadir nota..."
                                       style="width: 100%; font-size: 0.8rem !important; padding: 0.35rem 0.6rem !important; min-height: 32px;"
                                       onchange="saveCourseNote(<?= $cid ?>, this.value)">
                                <?php else: ?>
                                <span style="font-size: 0.8rem; color: var(--text-muted);"><?= htmlspecialchars($c['notas'] ?: '—') ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <button type="button" class="btn btn-glass" style="padding: 0.35rem 0.7rem; font-size: 0.78rem; border: 1px solid var(--border-color);" onclick="openCourseFilesModal(<?= $cid ?>, <?= htmlspecialchars(json_encode($c['titulo']), ENT_QUOTES, 'UTF-8') ?>)">
                                    📂 Archivos (<?= (int)$c['total_files'] ?>)
                                </button>
                                <?php if ($isRecursosAdmin): ?>
                                <button type="button" style="background: rgba(239,68,68,0.1); color: #dc2626; border: 1px solid rgba(239,68,68,0.25); border-radius: 8px; padding: 0.35rem 0.55rem; cursor: pointer; margin-left: 4px;" title="Eliminar del checklist" onclick="deleteCourse(<?= $cid ?>)">
                                    🗑️
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- TAB 2: BIBLIOTECA DE ARCHIVOS -->
        <section id="paneFiles" class="card" style="padding: 1.35rem; display: none;">
            <div class="rec-toolbar">
                <input type="text" id="fileFilterInput" placeholder="Buscar archivo o curso..." style="min-width: 260px; flex: 1; max-width: 420px;" oninput="filterFilesTable()">
                <div class="rec-pills">
                    <button type="button" class="rec-pill active" onclick="filterFilesByType('ALL', this)">Todos</button>
                    <button type="button" class="rec-pill" onclick="filterFilesByType('PDF', this)">📄 Solo PDFs</button>
                    <button type="button" class="rec-pill" onclick="filterFilesByType('SCORM', this)">📦 Solo SCORM</button>
                </div>
            </div>

            <?php if (empty($archivos)): ?>
                <div style="text-align: center; padding: 3rem 1rem; color: var(--text-muted);">
                    <p style="font-size: 1rem; margin: 0 0 1rem;">Todavía no has subido ningún archivo PDF ni paquete SCORM.</p>
                    <button type="button" class="btn btn-primary" onclick="openUploadModal(0, 'PDF')">⬆️ Subir Primer Recurso</button>
                </div>
            <?php else: ?>
                <div class="table-responsive" style="max-height: 68vh; overflow: auto;">
                    <table class="data-table no-responsive" id="allFilesTable" style="width: 100%; min-width: 850px;">
                        <thead>
                            <tr>
                                <th>Tipo</th>
                                <th>Título / Archivo</th>
                                <th>Curso Asociado</th>
                                <th>Tamaño</th>
                                <th>Fecha Subida</th>
                                <th style="text-align: right;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($archivos as $f):
                            $fSearch = mb_strtolower($f['titulo'] . ' ' . $f['nombre_archivo'] . ' ' . $f['curso_titulo'] . ' ' . ($f['curso_codigo'] ?? ''), 'UTF-8');
                        ?>
                            <tr data-type="<?= htmlspecialchars($f['tipo']) ?>" data-search="<?= htmlspecialchars($fSearch) ?>">
                                <td>
                                    <span class="toggle-chip <?= $f['tipo'] === 'PDF' ? 'yes' : 'warn' ?>" style="cursor: default;">
                                        <?= $f['tipo'] === 'PDF' ? '📄 PDF' : ($f['tipo'] === 'SCORM' ? '📦 SCORM' : '📎 OTRO') ?>
                                    </span>
                                </td>
                                <td>
                                    <div style="font-weight: 700; color: var(--text-color);"><?= htmlspecialchars($f['titulo']) ?></div>
                                    <div style="font-size: 0.75rem; color: var(--text-muted);"><?= htmlspecialchars($f['nombre_archivo']) ?></div>
                                </td>
                                <td><?= htmlspecialchars($f['curso_titulo']) ?></td>
                                <td style="white-space: nowrap;"><?= fmt_bytes_admin($f['tamano_bytes']) ?></td>
                                <td style="white-space: nowrap;"><?= date('d/m/Y H:i', strtotime($f['creado_en'])) ?></td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <?php if ($f['tipo'] === 'PDF'): ?>
                                        <a href="api_recursos_admin.php?action=view&file_id=<?= (int)$f['id'] ?>" target="_blank" class="btn btn-glass" style="padding: 0.3rem 0.65rem; font-size: 0.76rem; border: 1px solid var(--border-color);">👁️ Ver</a>
                                    <?php endif; ?>
                                    <a href="api_recursos_admin.php?action=download&file_id=<?= (int)$f['id'] ?>" class="btn btn-primary" style="padding: 0.3rem 0.7rem; font-size: 0.76rem;">⬇️ Descargar</a>
                                    <?php if ($isRecursosAdmin): ?>
                                    <button type="button" style="background: rgba(239,68,68,0.1); color: #dc2626; border: 1px solid rgba(239,68,68,0.25); border-radius: 8px; padding: 0.3rem 0.55rem; cursor: pointer; margin-left: 4px;" onclick="deleteFile(<?= (int)$f['id'] ?>)">🗑️</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>

<!-- MODAL SUBIR PDF / SCORM -->
<div class="rec-modal-overlay" id="modalUpload" onclick="if(event.target===this) closeModal('modalUpload')">
    <div class="rec-modal">
        <div class="rec-modal-head">
            <h3>⬆️ Subir Temario PDF o Paquete SCORM</h3>
            <button type="button" onclick="closeModal('modalUpload')" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:var(--text-muted);">&times;</button>
        </div>
        <div class="rec-modal-body">
            <form id="uploadForm" onsubmit="submitUpload(event)">
                <div style="margin-bottom: 1rem;">
                    <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">CURSO DESTINO *</label>
                    <select name="curso_recurso_id" id="uploadCursoSelect" required style="width:100%;">
                        <option value="">-- Selecciona un curso --</option>
                        <?php foreach ($cursos as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars(($c['codigo'] ? '['.$c['codigo'].'] ' : '') . $c['titulo']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 2fr;gap:0.75rem;margin-bottom:1rem;">
                    <div>
                        <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">TIPO *</label>
                        <select name="tipo" id="uploadTipoSelect" style="width:100%;">
                            <option value="PDF">📄 Temario PDF</option>
                            <option value="SCORM">📦 Paquete SCORM (.zip)</option>
                            <option value="OTRO">📎 Otro material</option>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">TÍTULO DESCRIPTIVO</label>
                        <input type="text" name="titulo" id="uploadTituloInput" placeholder="Ej: Manual completo o SCORM Módulo 1" style="width:100%;">
                    </div>
                </div>
                <div style="margin-bottom: 1rem;">
                    <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">ARCHIVO (Máx. 128 MB) *</label>
                    <input type="file" name="archivo" id="uploadFileInput" required accept=".pdf,.zip,.rar,.7z,.doc,.docx,.ppt,.pptx" style="width:100%;" onchange="autoDetectUploadType(this)">
                </div>
                <div class="progress-track" id="uploadProgressTrack"><div class="progress-fill" id="uploadProgressFill"></div></div>
                <div id="uploadStatusMsg" style="font-size:0.82rem;margin-top:8px;color:var(--text-muted);"></div>
                <div style="display:flex;justify-content:flex-end;gap:0.6rem;margin-top:1.25rem;">
                    <button type="button" class="btn btn-glass" onclick="closeModal('modalUpload')" style="border:1px solid var(--border-color);">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="btnSubmitUpload">Subir Archivo</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($isRecursosAdmin): ?>
<!-- MODAL AÑADIR CURSO AL CHECKLIST -->
<div class="rec-modal-overlay" id="modalAddCourse" onclick="if(event.target===this) closeModal('modalAddCourse')">
    <div class="rec-modal">
        <div class="rec-modal-head">
            <h3>➕ Añadir Curso al Checklist</h3>
            <button type="button" onclick="closeModal('modalAddCourse')" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:var(--text-muted);">&times;</button>
        </div>
        <div class="rec-modal-body">
            <form id="addCourseForm" onsubmit="submitAddCourse(event)">
                <div style="display:grid;grid-template-columns:1fr 2fr;gap:0.75rem;margin-bottom:1rem;">
                    <div>
                        <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">CÓDIGO</label>
                        <input type="text" name="codigo" placeholder="Ej: ADGD037PO" style="width:100%;">
                    </div>
                    <div>
                        <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">TÍTULO DEL CURSO *</label>
                        <input type="text" name="titulo" required placeholder="Nombre completo del curso" style="width:100%;">
                    </div>
                </div>
                <div style="display:flex;gap:1.2rem;flex-wrap:wrap;margin-bottom:1rem;">
                    <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.85rem;font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="montado_moodle" value="1"> Montado en Moodle
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.85rem;font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="tiene_pdf" value="1"> Tiene PDF
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.85rem;font-weight:600;cursor:pointer;">
                        <input type="checkbox" name="tiene_scorm" value="1"> Tiene SCORM
                    </label>
                </div>
                <div style="margin-bottom:1rem;">
                    <label style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:0.35rem;color:var(--text-muted);">NOTAS</label>
                    <input type="text" name="notas" placeholder="Observaciones sobre contenido o montaje..." style="width:100%;">
                </div>
                <div style="display:flex;justify-content:flex-end;gap:0.6rem;">
                    <button type="button" class="btn btn-glass" onclick="closeModal('modalAddCourse')" style="border:1px solid var(--border-color);">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Guardar Curso</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- MODAL VER ARCHIVOS DE UN CURSO -->
<div class="rec-modal-overlay" id="modalCourseFiles" onclick="if(event.target===this) closeModal('modalCourseFiles')">
    <div class="rec-modal" style="max-width: 660px;">
        <div class="rec-modal-head">
            <h3 id="modalCourseFilesTitle">📂 Recursos del Curso</h3>
            <button type="button" onclick="closeModal('modalCourseFiles')" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:var(--text-muted);">&times;</button>
        </div>
        <div class="rec-modal-body">
            <div style="display:flex;justify-content:flex-end;gap:0.5rem;margin-bottom:1rem;">
                <button type="button" class="btn btn-primary" id="btnUploadInsideCourse" style="padding:0.45rem 0.9rem;font-size:0.8rem;">⬆️ Subir PDF / SCORM a este curso</button>
            </div>
            <div id="courseFilesListContainer">Cargando...</div>
        </div>
    </div>
</div>

<script>
const CSRF_TOKEN = <?= json_encode($csrfToken) ?>;
const IS_RECURSOS_ADMIN = <?= $isRecursosAdmin ? 'true' : 'false' ?>;
let currentFilter = 'all';
let currentFileType = 'ALL';

function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

function switchRecTab(tab) {
    document.getElementById('paneChecklist').style.display = tab === 'checklist' ? '' : 'none';
    document.getElementById('paneFiles').style.display = tab === 'files' ? '' : 'none';
    document.getElementById('tabBtnChecklist').classList.toggle('active', tab === 'checklist');
    document.getElementById('tabBtnFiles').classList.toggle('active', tab === 'files');
}

function applyQuickFilter(filter, kpiBtn) {
    currentFilter = filter;
    switchRecTab('checklist');
    document.querySelectorAll('.rec-pill[data-pill]').forEach(p => p.classList.toggle('active', p.dataset.pill === filter));
    document.querySelectorAll('.rec-kpi').forEach(k => k.classList.toggle('active-kpi', k.dataset.filter === filter));
    filterCoursesTable();
}

function filterCoursesTable() {
    const q = (document.getElementById('courseFilterInput').value || '').trim().toLowerCase();
    const rows = document.querySelectorAll('#coursesChecklistTable tbody tr');
    rows.forEach(tr => {
        const hay = tr.dataset.search || '';
        const mont = tr.dataset.montado === '1';
        const pdf = tr.dataset.pdf === '1';
        const scorm = tr.dataset.scorm === '1';
        let ok = !q || hay.includes(q);
        if (ok) {
            if (currentFilter === 'montados') ok = mont;
            else if (currentFilter === 'pendientes') ok = !mont;
            else if (currentFilter === 'con_pdf') ok = pdf;
            else if (currentFilter === 'sin_pdf') ok = !pdf;
            else if (currentFilter === 'con_scorm') ok = scorm;
            else if (currentFilter === 'sin_scorm') ok = !scorm;
            else if (currentFilter === 'sin_contenido') ok = (!pdf && !scorm);
            else if (currentFilter === 'completos') ok = (mont && pdf && scorm);
        }
        tr.style.display = ok ? '' : 'none';
    });
}

function filterFilesByType(type, btn) {
    currentFileType = type;
    btn.parentElement.querySelectorAll('.rec-pill').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');
    filterFilesTable();
}

function filterFilesTable() {
    const q = (document.getElementById('fileFilterInput').value || '').trim().toLowerCase();
    document.querySelectorAll('#allFilesTable tbody tr').forEach(tr => {
        const matchQ = !q || (tr.dataset.search || '').includes(q);
        const matchT = currentFileType === 'ALL' || tr.dataset.type === currentFileType;
        tr.style.display = (matchQ && matchT) ? '' : 'none';
    });
}

function toggleCourseFlag(id, field, btn) {
    const tr = btn.closest('tr');
    const attrMap = { montado_moodle: 'montado', tiene_pdf: 'pdf', tiene_scorm: 'scorm' };
    const attr = attrMap[field];
    const nextVal = tr.dataset[attr] === '1' ? 0 : 1;

    const fd = new FormData();
    fd.append('action', 'toggle_field');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('id', id);
    fd.append('field', field);
    fd.append('value', nextVal);

    fetch('api_recursos_admin.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => {
            if (!d.ok) return alert(d.error || 'Error al actualizar');
            tr.dataset[attr] = String(nextVal);
            if (field === 'montado_moodle') {
                btn.className = 'toggle-chip ' + (nextVal ? 'yes' : 'warn');
                btn.textContent = nextVal ? '✅ Montado' : '⏳ Pendiente';
            } else if (field === 'tiene_pdf') {
                btn.className = 'toggle-chip ' + (nextVal ? 'yes' : 'no');
                btn.textContent = nextVal ? '📄 Sí' : '— No';
            } else {
                btn.className = 'toggle-chip ' + (nextVal ? 'yes' : 'no');
                btn.textContent = nextVal ? '📦 Sí' : '— No';
            }
            recalcKpis();
        });
}

function recalcKpis() {
    const rows = document.querySelectorAll('#coursesChecklistTable tbody tr');
    let tot = 0, mont = 0, pend = 0, pdf = 0, scorm = 0, sinC = 0;
    rows.forEach(tr => {
        tot++;
        if (tr.dataset.montado === '1') mont++; else pend++;
        if (tr.dataset.pdf === '1') pdf++;
        if (tr.dataset.scorm === '1') scorm++;
        if (tr.dataset.pdf !== '1' && tr.dataset.scorm !== '1') sinC++;
    });
    document.getElementById('kpiTotal').textContent = tot;
    document.getElementById('kpiMontados').textContent = mont;
    document.getElementById('kpiPendientes').textContent = pend;
    document.getElementById('kpiPdf').textContent = pdf;
    document.getElementById('kpiScorm').textContent = scorm;
    document.getElementById('kpiSinCont').textContent = sinC;
}

function saveCourseNote(id, val) {
    const fd = new FormData();
    fd.append('action', 'save_notas');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('id', id);
    fd.append('notas', val);
    fetch('api_recursos_admin.php', { method: 'POST', body: fd });
}

function syncCursos() {
    const fd = new FormData();
    fd.append('action', 'sync_cursos');
    fd.append('csrf_token', CSRF_TOKEN);
    fetch('api_recursos_admin.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => {
            if (d.ok) {
                alert('Sincronización completada: ' + d.added + ' cursos añadidos, ' + d.updated + ' actualizados.');
                location.reload();
            } else {
                alert(d.error || 'Error al sincronizar');
            }
        });
}

function openAddCourseModal() {
    document.getElementById('addCourseForm').reset();
    openModal('modalAddCourse');
}

function submitAddCourse(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'add_curso');
    fd.append('csrf_token', CSRF_TOKEN);
    fetch('api_recursos_admin.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => {
            if (d.ok) location.reload();
            else alert(d.error || 'Error al crear curso');
        });
}

function deleteCourse(id) {
    if (!confirm('¿Eliminar este curso del checklist y sus archivos subidos? (No borra nada de Moodle ni de Acciones Formativas)')) return;
    const fd = new FormData();
    fd.append('action', 'delete_curso');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('id', id);
    fetch('api_recursos_admin.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => { if (d.ok) location.reload(); else alert(d.error || 'Error'); });
}

function openUploadModal(cursoId, tipo) {
    document.getElementById('uploadForm').reset();
    document.getElementById('uploadProgressTrack').style.display = 'none';
    document.getElementById('uploadProgressFill').style.width = '0%';
    document.getElementById('uploadStatusMsg').textContent = '';
    if (cursoId) document.getElementById('uploadCursoSelect').value = String(cursoId);
    if (tipo) document.getElementById('uploadTipoSelect').value = tipo;
    openModal('modalUpload');
}

function autoDetectUploadType(input) {
    if (!input.files || !input.files[0]) return;
    const name = input.files[0].name.toLowerCase();
    if (name.endsWith('.pdf')) document.getElementById('uploadTipoSelect').value = 'PDF';
    else if (name.endsWith('.zip')) document.getElementById('uploadTipoSelect').value = 'SCORM';
    const titInput = document.getElementById('uploadTituloInput');
    if (!titInput.value.trim()) {
        titInput.value = input.files[0].name.replace(/\.[^.]+$/, '');
    }
}

function submitUpload(e) {
    e.preventDefault();
    const form = e.target;
    const fd = new FormData(form);
    fd.append('action', 'upload_file');
    fd.append('csrf_token', CSRF_TOKEN);

    const btn = document.getElementById('btnSubmitUpload');
    const track = document.getElementById('uploadProgressTrack');
    const fill = document.getElementById('uploadProgressFill');
    const msg = document.getElementById('uploadStatusMsg');
    btn.disabled = true;
    track.style.display = 'block';
    msg.textContent = 'Subiendo archivo...';

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'api_recursos_admin.php', true);
    xhr.upload.onprogress = function(ev) {
        if (ev.lengthComputable) {
            const pct = Math.round((ev.loaded / ev.total) * 100);
            fill.style.width = pct + '%';
            msg.textContent = 'Subiendo... ' + pct + '%';
        }
    };
    xhr.onload = function() {
        btn.disabled = false;
        try {
            const res = JSON.parse(xhr.responseText);
            if (res.ok) {
                msg.style.color = '#059669';
                msg.textContent = '✅ Archivo subido correctamente.';
                setTimeout(() => location.reload(), 450);
            } else {
                msg.style.color = '#dc2626';
                msg.textContent = '❌ ' + (res.error || 'Error al subir');
            }
        } catch (err) {
            msg.style.color = '#dc2626';
            msg.textContent = '❌ Error inesperado en el servidor.';
        }
    };
    xhr.onerror = function() {
        btn.disabled = false;
        msg.style.color = '#dc2626';
        msg.textContent = '❌ Error de red durante la subida.';
    };
    xhr.send(fd);
}

function openCourseFilesModal(cursoId, cursoTitle) {
    document.getElementById('modalCourseFilesTitle').textContent = '📂 ' + cursoTitle;
    document.getElementById('btnUploadInsideCourse').onclick = function() {
        closeModal('modalCourseFiles');
        openUploadModal(cursoId, 'PDF');
    };
    const box = document.getElementById('courseFilesListContainer');
    box.innerHTML = 'Cargando archivos...';
    openModal('modalCourseFiles');

    fetch('api_recursos_admin.php?action=list_files&curso_recurso_id=' + cursoId)
        .then(r => r.json())
        .then(d => {
            if (!d.ok || !d.files || d.files.length === 0) {
                box.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted);">No hay archivos PDF ni SCORM subidos todavía para este curso.</div>';
                return;
            }
            let html = '<div style="display:flex;flex-direction:column;gap:0.65rem;">';
            d.files.forEach(f => {
                const sz = f.tamano_bytes >= 1048576 ? (f.tamano_bytes/1048576).toFixed(2)+' MB' : (f.tamano_bytes/1024).toFixed(1)+' KB';
                const badge = f.tipo === 'PDF' ? '📄 PDF' : (f.tipo === 'SCORM' ? '📦 SCORM' : '📎 OTRO');
                html += `
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:0.75rem 0.9rem;border:1px solid var(--border-color);border-radius:12px;flex-wrap:wrap;">
                        <div>
                            <div style="font-weight:700;font-size:0.88rem;color:var(--text-color);">${badge} · ${escapeH(f.titulo)}</div>
                            <div style="font-size:0.75rem;color:var(--text-muted);">${escapeH(f.nombre_archivo)} · ${sz}</div>
                        </div>
                        <div style="display:flex;gap:6px;">
                            ${f.tipo === 'PDF' ? `<a href="api_recursos_admin.php?action=view&file_id=${f.id}" target="_blank" class="btn btn-glass" style="padding:0.3rem 0.65rem;font-size:0.76rem;border:1px solid var(--border-color);">👁️ Ver</a>` : ''}
                            <a href="api_recursos_admin.php?action=download&file_id=${f.id}" class="btn btn-primary" style="padding:0.3rem 0.7rem;font-size:0.76rem;">⬇️ Descargar</a>
                            ${IS_RECURSOS_ADMIN ? `<button type="button" onclick="deleteFile(${f.id})" style="background:rgba(239,68,68,0.1);color:#dc2626;border:1px solid rgba(239,68,68,0.25);border-radius:8px;padding:0.3rem 0.55rem;cursor:pointer;">🗑️</button>` : ''}
                        </div>
                    </div>`;
            });
            html += '</div>';
            box.innerHTML = html;
        });
}

function deleteFile(fileId) {
    if (!confirm('¿Eliminar permanentemente este archivo?')) return;
    const fd = new FormData();
    fd.append('action', 'delete_file');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('file_id', fileId);
    fetch('api_recursos_admin.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => { if (d.ok) location.reload(); else alert(d.error || 'Error'); });
}

function escapeH(s) {
    return String(s || '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
</script>
</body>
</html>
