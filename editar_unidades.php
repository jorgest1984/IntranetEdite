<?php
// editar_unidades.php - Editor de Unidades Didácticas integrado en la estética de la Intranet
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/MixtaHelper.php';

MixtaHelper::ensureSchema($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])) {
    header("Location: dashboard.php");
    exit();
}

$accion_id = isset($_GET['id']) ? intval($_GET['id']) : (isset($_GET['accion_id']) ? intval($_GET['accion_id']) : 0);

// Si nos pasan grupo_id, deducir la acción formativa
$grupo_id = isset($_GET['grupo_id']) ? intval($_GET['grupo_id']) : 0;
if (!$accion_id && $grupo_id) {
    try {
        $stmtG = $pdo->prepare("SELECT accion_id FROM grupos WHERE id = ?");
        $stmtG->execute([$grupo_id]);
        $accion_id = (int)$stmtG->fetchColumn();
    } catch (Throwable $e) {}
}

if (!$accion_id) {
    header("Location: acciones_formativas.php");
    exit();
}

// 0. Auto-migración de la tabla unidades_didacticas
try {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS unidades_didacticas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        accion_id INT NOT NULL,
        numero_unidad INT NOT NULL,
        titulo VARCHAR(255) NOT NULL,
        horas DECIMAL(5,2) NOT NULL,
        temas TEXT NULL,
        INDEX (accion_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    $cols = $pdo->query("SHOW COLUMNS FROM unidades_didacticas")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('temas', $cols)) {
        $pdo->exec("ALTER TABLE unidades_didacticas ADD COLUMN temas TEXT NULL");
    }
} catch (Throwable $e) {}

// 1. Manejo de Peticiones POST (AJAX o Formulario Estándar)
$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_all') {
        $unidadesData = $_POST['unidades'] ?? [];
        try {
            $pdo->beginTransaction();
            // Borrar unidades existentes para esta acción
            $pdo->prepare("DELETE FROM unidades_didacticas WHERE accion_id = ?")->execute([$accion_id]);

            $stmtIns = $pdo->prepare("INSERT INTO unidades_didacticas (accion_id, numero_unidad, titulo, horas, temas, modalidad, horas_presenciales, horas_teleformacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $orderNum = 1;
            foreach ($unidadesData as $u) {
                $tit = trim($u['titulo'] ?? '');
                $modU = MixtaHelper::normalizarModalidadItem($u['modalidad'] ?? 'Teleformación', 'Teleformación');
                $h = floatval($u['horas'] ?? 0);
                $hp = floatval($u['horas_presenciales'] ?? 0);
                $ht = floatval($u['horas_teleformacion'] ?? 0);
                if ($modU === 'Mixta') {
                    if ($hp > 0 || $ht > 0) {
                        $h = round($hp + $ht, 2);
                    } else {
                        $ht = $h;
                    }
                } elseif ($modU === 'Presencial') {
                    $hp = $h;
                    $ht = 0;
                } else {
                    $hp = 0;
                    $ht = $h;
                }
                $temas = trim($u['temas'] ?? '');
                if ($tit !== '' && $h > 0) {
                    $stmtIns->execute([$accion_id, $orderNum, $tit, $h, $temas ?: null, $modU, $hp, $ht]);
                    $orderNum++;
                }
            }
            $pdo->commit();

            if ($isAjax) {
                echo json_encode(['success' => true, 'message' => 'Unidades didácticas guardadas correctamente.']);
                exit();
            } else {
                header("Location: editar_unidades.php?id=" . $accion_id . "&saved=1");
                exit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($isAjax) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                exit();
            } else {
                $errorMsg = "Error al guardar: " . $e->getMessage();
            }
        }
    } elseif ($action === 'copy_from_course') {
        $cursoOrigenId = intval($_POST['curso_origen_id'] ?? 0);
        if ($cursoOrigenId > 0) {
            try {
                $pdo->beginTransaction();
                // Obtener unidades del curso origen
                $stmtOrig = $pdo->prepare("SELECT numero_unidad, titulo, horas, temas, modalidad, horas_presenciales, horas_teleformacion FROM unidades_didacticas WHERE accion_id = ? ORDER BY numero_unidad ASC, id ASC");
                $stmtOrig->execute([$cursoOrigenId]);
                $origUnits = $stmtOrig->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($origUnits)) {
                    $pdo->prepare("DELETE FROM unidades_didacticas WHERE accion_id = ?")->execute([$accion_id]);
                    $stmtIns = $pdo->prepare("INSERT INTO unidades_didacticas (accion_id, numero_unidad, titulo, horas, temas, modalidad, horas_presenciales, horas_teleformacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    foreach ($origUnits as $u) {
                        $stmtIns->execute([
                            $accion_id,
                            $u['numero_unidad'],
                            $u['titulo'],
                            $u['horas'],
                            $u['temas'],
                            $u['modalidad'] ?? 'Teleformación',
                            $u['horas_presenciales'] ?? 0,
                            $u['horas_teleformacion'] ?? 0
                        ]);
                    }

                    // Copiar objetivos específicos si la acción actual los tiene vacíos
                    $stmtObjOrig = $pdo->prepare("SELECT objetivos_especificos FROM acciones_formativas WHERE id = ?");
                    $stmtObjOrig->execute([$cursoOrigenId]);
                    $objOrig = $stmtObjOrig->fetchColumn();

                    if (!empty($objOrig)) {
                        $pdo->prepare("UPDATE acciones_formativas SET objetivos_especificos = COALESCE(NULLIF(objetivos_especificos, ''), ?) WHERE id = ?")
                            ->execute([$objOrig, $accion_id]);
                    }
                }
                $pdo->commit();

                if ($isAjax) {
                    echo json_encode(['success' => true, 'copied_count' => count($origUnits)]);
                    exit();
                } else {
                    header("Location: editar_unidades.php?id=" . $accion_id . "&copied=1");
                    exit();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($isAjax) {
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    exit();
                } else {
                    $errorMsg = "Error al copiar unidades: " . $e->getMessage();
                }
            }
        }
    }
}

// 2. Cargar información de la Acción Formativa actual
$accion = null;
try {
    $stmt = $pdo->prepare("
        SELECT 
            af.*, 
            c.nombre_largo as curso_nombre, c.nombre_corto as curso_cod,
            (SELECT id FROM grupos WHERE accion_id = af.id ORDER BY numero_grupo ASC, id ASC LIMIT 1) as primer_grupo_id
        FROM acciones_formativas af
        LEFT JOIN cursos c ON af.curso_id = c.id
        WHERE af.id = ?
    ");
    $stmt->execute([$accion_id]);
    $accion = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    try {
        $stmtFallback = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ?");
        $stmtFallback->execute([$accion_id]);
        $accion = $stmtFallback->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e2) {
        $accion = null;
    }
}

if (!$accion) {
    die("Acción Formativa no encontrada.");
}

$cursoCodigo = strtoupper(trim(!empty($accion['abreviatura']) ? $accion['abreviatura'] : (!empty($accion['curso_cod']) ? $accion['curso_cod'] : 'AF-' . ($accion['num_accion'] ?? $accion_id))));
$cursoTitulo = trim(!empty($accion['titulo']) ? $accion['titulo'] : (!empty($accion['curso_nombre']) ? $accion['curso_nombre'] : 'Curso sin título'));
$duracionTotal = floatval($accion['duracion'] ?? 0);
$primerGrupoId = (int)($accion['primer_grupo_id'] ?? 0);
$modalidadAf = MixtaHelper::normalizarModalidad($accion['modalidad'] ?? 'Teleformación');
$esMixtaAf = ($modalidadAf === 'Mixta');
$objetivoP = floatval($accion['p'] ?? 0);
$objetivoT = floatval($accion['t'] ?? 0);
if ($modalidadAf === 'Presencial' && $objetivoP <= 0) { $objetivoP = $duracionTotal; $objetivoT = 0; }
elseif (($modalidadAf === 'Teleformación' || $modalidadAf === 'Aula Virtual') && $objetivoT <= 0) { $objetivoT = $duracionTotal; $objetivoP = 0; }
$defaultUnitMod = ($modalidadAf === 'Presencial') ? 'Presencial' : 'Teleformación';

// 3. Obtener Unidades Didácticas existentes de esta Acción
$unidades = [];
try {
    $stmtU = $pdo->prepare("SELECT * FROM unidades_didacticas WHERE accion_id = ? ORDER BY numero_unidad ASC, id ASC");
    $stmtU->execute([$accion_id]);
    $unidades = $stmtU->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $unidades = [];
}

// 4. Obtener otros cursos que tengan unidades definidas para la lista de "Copiar unidades desde otro curso"
$cursosOrigen = [];
try {
    $stmtOtros = $pdo->prepare("
        SELECT af.id, 
               COALESCE(NULLIF(TRIM(af.abreviatura), ''), c.nombre_corto, '') as abreviatura, 
               COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo, '') as titulo, 
               af.num_accion, af.duracion, COUNT(u.id) as num_unidades
        FROM acciones_formativas af
        LEFT JOIN cursos c ON af.curso_id = c.id
        JOIN unidades_didacticas u ON af.id = u.accion_id
        WHERE af.id != ?
        GROUP BY af.id, af.abreviatura, af.titulo, af.num_accion, af.duracion, c.nombre_corto, c.nombre_largo
        HAVING COUNT(u.id) > 0
        ORDER BY af.abreviatura ASC, af.titulo ASC
    ");
    $stmtOtros->execute([$accion_id]);
    $cursosOrigen = $stmtOtros->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $cursosOrigen = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($cursoCodigo) ?> - Unidades Didácticas - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .units-main-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 32px;
            box-shadow: 0 4px 20px rgba(15, 23, 42, 0.05);
            max-width: 1040px;
            margin: 0 auto 60px auto;
        }
        .course-title-header {
            font-size: 1.5rem;
            font-weight: 800;
            color: #0f172a;
            margin: 0 0 6px 0;
            letter-spacing: -0.01em;
        }
        .course-duration-subtitle {
            font-size: 1rem;
            font-weight: 700;
            color: #475569;
            margin-bottom: 24px;
        }
        .duration-mismatch-warning {
            color: #dc2626 !important;
            font-weight: 800;
        }
        .duration-match-success {
            color: #16a34a !important;
            font-weight: 800;
        }

        /* Lista de Unidades */
        .units-list-wrap {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-bottom: 20px;
        }
        .unit-card-row {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            transition: all 0.2s ease;
        }
        .unit-card-row:hover {
            border-color: #cbd5e1;
            background: #f1f5f9;
        }
        .unit-title-col {
            display: flex;
            align-items: center;
            gap: 10px;
            flex: 1;
        }
        .unit-num-badge {
            font-weight: 800;
            font-size: 0.95rem;
            color: #1e40af;
            min-width: 24px;
        }
        .unit-input-title {
            width: 100%;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            color: #0f172a;
            font-weight: 700;
            font-size: 0.93rem;
            padding: 8px 12px;
            outline: none;
            transition: all 0.15s ease;
            box-sizing: border-box;
        }
        .unit-input-title:focus {
            border-color: #006ce4;
            box-shadow: 0 0 0 3px rgba(0, 108, 228, 0.12);
        }
        .unit-controls-col {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .unit-hours-wrap {
            display: flex;
            align-items: center;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 4px 10px 4px 6px;
            gap: 8px;
            flex-shrink: 0;
        }
        .unit-hours-wrap input.unit-hours-input {
            width: 72px !important;
            min-width: 72px !important;
            max-width: none !important;
            height: 34px !important;
            padding: 0 4px 0 8px !important;
            margin: 0 !important;
            background: #ffffff !important;
            border: 1px solid #cbd5e1 !important;
            border-radius: 6px !important;
            box-shadow: none !important;
            color: #0f172a;
            font-weight: 800;
            font-size: 0.95rem !important;
            line-height: 34px !important;
            text-align: center;
            outline: none;
            box-sizing: border-box !important;
        }
        .unit-hours-wrap input.unit-hours-input:focus {
            border-color: #006ce4 !important;
            box-shadow: 0 0 0 3px rgba(0, 108, 228, 0.12) !important;
        }
        .unit-hours-label {
            font-size: 0.82rem;
            color: #64748b;
            font-weight: 600;
        }
        .btn-order-arrow {
            background: #006ce4;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            width: 36px;
            height: 36px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 0.84rem;
            transition: all 0.15s ease;
        }
        .btn-order-arrow:hover:not(:disabled) {
            background: #0056b3;
            transform: translateY(-1px);
        }
        .btn-order-arrow:disabled {
            background: #e2e8f0;
            color: #94a3b8;
            cursor: not-allowed;
            opacity: 0.6;
        }
        .btn-unit-trash {
            background: #ef4444;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            width: 36px;
            height: 36px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 0.85rem;
            transition: all 0.15s ease;
        }
        .btn-unit-trash:hover {
            background: #dc2626;
            transform: translateY(-1px);
        }

        /* Botón Nueva Unidad */
        .btn-add-unit {
            background: #006ce4;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            padding: 9px 20px;
            font-size: 0.9rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.15s ease;
            box-shadow: 0 2px 6px rgba(0, 108, 228, 0.2);
        }
        .btn-add-unit:hover {
            background: #0056b3;
            transform: translateY(-1px);
        }

        /* Sección Copiar Unidades */
        .copy-section-box {
            margin-top: 36px;
            border-top: 1px solid #e2e8f0;
            padding-top: 24px;
        }
        .copy-title {
            font-size: 1.15rem;
            font-weight: 800;
            color: #0f172a;
            margin: 0 0 8px 0;
        }
        .copy-desc {
            font-size: 0.88rem;
            color: #475569;
            line-height: 1.55;
            margin: 0 0 6px 0;
        }
        .copy-form-grid {
            margin-top: 16px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .copy-input-row {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .copy-label {
            font-size: 0.88rem;
            font-weight: 700;
            color: #334155;
            min-width: 190px;
        }
        .select-light-custom {
            flex: 1;
            min-width: 280px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            color: #0f172a;
            padding: 8px 12px;
            font-size: 0.88rem;
            font-weight: 500;
            outline: none;
        }
        .input-light-custom {
            flex: 1;
            min-width: 280px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            color: #0f172a;
            padding: 8px 12px;
            font-size: 0.88rem;
            outline: none;
        }
        .btn-action-copy {
            background: #0284c7;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            padding: 8px 20px;
            font-size: 0.88rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-action-copy:hover {
            background: #0369a1;
        }

        /* Instrucciones */
        .instructions-divider {
            border: none;
            border-top: 1px solid #e2e8f0;
            margin: 36px 0 24px 0;
        }
        .instructions-heading {
            font-size: 1.15rem;
            font-weight: 800;
            color: #0f172a;
            margin: 0 0 12px 0;
        }
        .instructions-ul {
            margin: 0;
            padding-left: 20px;
            color: #475569;
            font-size: 0.88rem;
            line-height: 1.65;
        }
        .instructions-ul li {
            margin-bottom: 6px;
        }

        /* Barra de acciones inferior */
        .bottom-actions-bar {
            position: sticky;
            bottom: 20px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 14px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            z-index: 100;
            margin-top: 30px;
            box-shadow: 0 6px 25px rgba(15, 23, 42, 0.12);
        }
        .hours-status-badge {
            font-size: 0.95rem;
            font-weight: 800;
            padding: 6px 14px;
            border-radius: 8px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
        }
        .btn-save-primary {
            background: #16a34a;
            color: #fff;
            border: none;
            padding: 10px 22px;
            border-radius: 8px;
            font-weight: 800;
            font-size: 0.92rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 2px 8px rgba(22, 163, 74, 0.25);
            transition: all 0.15s ease;
        }
        .btn-save-primary:hover {
            background: #15803d;
            transform: translateY(-1px);
        }
        .btn-view-pdf {
            background: #dc2626;
            color: #fff;
            text-decoration: none;
            padding: 10px 18px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background 0.15s ease;
        }
        .btn-view-pdf:hover {
            background: #b91c1c;
        }
        .btn-back-link {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #cbd5e1;
            text-decoration: none;
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }
        .btn-back-link:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <header class="page-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 15px;">
            <div class="page-title">
                <span style="color: var(--primary-color, #1e40af); font-weight: 800; font-size: 0.76rem; text-transform: uppercase; letter-spacing: 1px;">Gestión Académica · Documentación Didáctica</span>
                <h1 style="font-size: 1.55rem; font-weight: 800; margin: 4px 0;">Editor de Unidades Didácticas</h1>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <a href="ficha_accion_formativa.php?id=<?= $accion_id ?>" class="btn-back-link">
                    <i class="fas fa-arrow-left"></i> Volver a Ficha
                </a>
                <a href="pdf_planificacion_didactica.php?<?= $primerGrupoId ? 'grupo_id=' . $primerGrupoId : 'accion_id=' . $accion_id ?>" target="_blank" class="btn-view-pdf">
                    <i class="fas fa-file-pdf"></i> Planificación Didáctica (PDF)
                </a>
            </div>
        </header>

        <div class="units-main-box">
            <!-- Encabezado con código, nombre y horas -->
            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; margin-bottom:6px;">
                <h1 class="course-title-header" style="margin:0;">
                    <?= htmlspecialchars($cursoCodigo . ' - ' . $cursoTitulo . ' ' . $duracionTotal . ' horas') ?>
                </h1>
                <span style="padding:5px 12px; border-radius:999px; font-size:0.78rem; font-weight:800; background:<?= $esMixtaAf ? '#fef3c7' : ($modalidadAf === 'Presencial' ? '#dbeafe' : '#ccfbf1') ?>; color:<?= $esMixtaAf ? '#92400e' : ($modalidadAf === 'Presencial' ? '#1e40af' : '#0f766e') ?>; border:1px solid <?= $esMixtaAf ? '#fcd34d' : ($modalidadAf === 'Presencial' ? '#93c5fd' : '#5eead4') ?>;">
                    Modalidad: <?= htmlspecialchars($modalidadAf) ?>
                    <?php if ($esMixtaAf): ?>
                        (<?= MixtaHelper::formatHoras($objetivoP) ?>h P + <?= MixtaHelper::formatHoras($objetivoT) ?>h T)
                    <?php endif; ?>
                </span>
            </div>
            <div class="course-duration-subtitle" id="courseDurationSubtitle">
                Duración total: <span id="displayDurationValue"><?= $duracionTotal ?></span> horas
            </div>
            <div id="mixtaUnitsSummaryBar" style="<?= $esMixtaAf ? '' : 'display:none;' ?> background:#f0f9ff; border:1px solid #bae6fd; border-radius:10px; padding:10px 14px; margin-bottom:18px; font-size:0.86rem; display:flex; flex-wrap:wrap; gap:16px; align-items:center;"></div>

            <!-- Formulario contenedor de unidades -->
            <form id="formUnidades" method="POST">
                <input type="hidden" name="action" value="save_all">
                <input type="hidden" name="id" value="<?= $accion_id ?>">

                <div class="units-list-wrap" id="unitsListContainer">
                    <?php if (!empty($unidades)): ?>
                        <?php foreach ($unidades as $idx => $u):
                            $hu = MixtaHelper::getHorasUnidad($u, $modalidadAf);
                            $uMod = $hu['modalidad'];
                            $uHp = $hu['presenciales'];
                            $uHt = $hu['teleformacion'];
                        ?>
                            <div class="unit-card-row" data-idx="<?= $idx ?>">
                                <div class="unit-title-col">
                                    <span class="unit-num-badge"><?= $idx + 1 ?>.</span>
                                    <input type="text" class="unit-input-title" name="unidades[<?= $idx ?>][titulo]" value="<?= htmlspecialchars($u['titulo']) ?>" placeholder="Título de la unidad..." required>
                                </div>
                                <div class="unit-controls-col" style="flex-wrap:wrap;">
                                    <select class="unit-mod-select" name="unidades[<?= $idx ?>][modalidad]" onchange="onUnitModChange(this)" style="height:38px; padding:0 8px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.82rem; font-weight:700; background:#fff; color:#1e293b;">
                                        <option value="Teleformación" <?= $uMod === 'Teleformación' ? 'selected' : '' ?>>Teleformación</option>
                                        <option value="Presencial" <?= $uMod === 'Presencial' ? 'selected' : '' ?>>Presencial</option>
                                        <option value="Mixta" <?= $uMod === 'Mixta' ? 'selected' : '' ?>>Mixta (P+T)</option>
                                    </select>
                                    <div class="unit-hours-wrap unit-single-hours" style="<?= $uMod === 'Mixta' ? 'display:none;' : '' ?>">
                                        <input type="number" step="0.5" min="0" class="unit-hours-input" name="unidades[<?= $idx ?>][horas]" value="<?= htmlspecialchars($u['horas']) ?>" oninput="recalcHoursTotal()">
                                        <span class="unit-hours-label">horas</span>
                                    </div>
                                    <div class="unit-mixta-hours" style="<?= $uMod === 'Mixta' ? 'display:flex;' : 'display:none;' ?> align-items:center; gap:6px;">
                                        <div class="unit-hours-wrap" style="border-color:#93c5fd;">
                                            <span class="unit-hours-label" style="color:#1d4ed8;">P:</span>
                                            <input type="number" step="0.5" min="0" class="unit-hours-input unit-hp-input" name="unidades[<?= $idx ?>][horas_presenciales]" value="<?= htmlspecialchars($uHp) ?>" oninput="syncMixtaRowHours(this)" style="width:58px !important; min-width:58px !important;">
                                        </div>
                                        <div class="unit-hours-wrap" style="border-color:#5eead4;">
                                            <span class="unit-hours-label" style="color:#0f766e;">T:</span>
                                            <input type="number" step="0.5" min="0" class="unit-hours-input unit-ht-input" name="unidades[<?= $idx ?>][horas_teleformacion]" value="<?= htmlspecialchars($uHt) ?>" oninput="syncMixtaRowHours(this)" style="width:58px !important; min-width:58px !important;">
                                        </div>
                                    </div>
                                    <button type="button" class="btn-order-arrow btn-arrow-up" onclick="moveUnit(this, -1)" title="Subir unidad"><i class="fas fa-chevron-up"></i></button>
                                    <button type="button" class="btn-order-arrow btn-arrow-down" onclick="moveUnit(this, 1)" title="Bajar unidad"><i class="fas fa-chevron-down"></i></button>
                                    <button type="button" class="btn-unit-trash" onclick="removeUnit(this)" title="Eliminar unidad"><i class="fas fa-trash-alt"></i></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <button type="button" class="btn-add-unit" onclick="addNewUnit()">
                    <i class="fas fa-plus"></i> Nueva unidad
                </button>

                <!-- Barra inferior de acciones y totalización -->
                <div class="bottom-actions-bar">
                    <div style="display:flex; align-items:center; gap:12px;">
                        <span class="hours-status-badge" id="hoursStatusBadge">Calculando horas...</span>
                    </div>
                    <div style="display:flex; align-items:center; gap:10px;">
                        <a href="ficha_accion_formativa.php?id=<?= $accion_id ?>" class="btn-back-link">
                            <i class="fas fa-arrow-left"></i> Volver a Ficha
                        </a>
                        <a href="pdf_planificacion_didactica.php?<?= $primerGrupoId ? 'grupo_id=' . $primerGrupoId : 'accion_id=' . $accion_id ?>" target="_blank" class="btn-view-pdf">
                            <i class="fas fa-file-pdf"></i> Planificación Didáctica (PDF)
                        </a>
                        <button type="submit" class="btn-save-primary">
                            <i class="fas fa-save"></i> Guardar Unidades
                        </button>
                    </div>
                </div>
            </form>

            <!-- Sección: Copiar unidades desde otro curso -->
            <div class="copy-section-box">
                <h3 class="copy-title">Copiar unidades desde otro curso</h3>
                <p class="copy-desc">
                    Se pueden importar las unidades y temas de otro curso que sea similar o igual en cuanto a contenidos. Selecciona un curso de la lista recomendada o utiliza el buscador para obtener una lista de cursos por título o código.
                </p>
                <p class="copy-desc">
                    También se copiarán los Objetivos específicos y el Supuesto práctico si no están ya rellenos.
                </p>

                <form method="POST" id="formCopiarCurso" onsubmit="return confirm('¿Deseas reemplazar las unidades actuales por las del curso seleccionado?');">
                    <input type="hidden" name="action" value="copy_from_course">
                    <input type="hidden" name="id" value="<?= $accion_id ?>">

                    <div class="copy-form-grid">
                        <div class="copy-input-row">
                            <label class="copy-label">Copiar unidades del curso:</label>
                            <select name="curso_origen_id" id="selectCursoOrigen" class="select-light-custom" required>
                                <option value="">- Seleccionar -</option>
                                <?php foreach ($cursosOrigen as $co): ?>
                                    <option value="<?= $co['id'] ?>" data-search="<?= strtolower(htmlspecialchars($co['abreviatura'] . ' ' . $co['titulo'])) ?>">
                                        <?= htmlspecialchars(($co['abreviatura'] ? $co['abreviatura'] . ' - ' : '') . $co['titulo']) ?> (<?= $co['num_unidades'] ?> uds, <?= $co['duracion'] ?>h)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn-action-copy">Copiar</button>
                        </div>

                        <div class="copy-input-row">
                            <label class="copy-label">Buscar curso:</label>
                            <input type="text" id="inputBuscarCurso" class="input-light-custom" placeholder="Título del curso, palabra del título o código del curso" oninput="filtrarDropdownCursos(this.value)">
                            <button type="button" class="btn-action-copy" onclick="filtrarDropdownCursos(document.getElementById('inputBuscarCurso').value)">Buscar</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Instrucciones -->
            <hr class="instructions-divider">

            <div class="instructions-section">
                <h3 class="instructions-heading">Instrucciones</h3>
                <ul class="instructions-ul">
                    <li>Clicar en el título de la unidad para modificarlo.</li>
                    <li>Establecer el número de horas de formación de cada unidad. Se puede clicar en el campo y utilizar la rueda del ratón para aumentar o disminuir el número de horas.</li>
                    <li>El número total de horas de formación de las unidades debe coincidir con el número de horas del curso. Si no es así, la duración se marcará en <span style="color: #ef4444; font-weight: 700;">rojo</span>, indicando que hay que ajustar las horas asignadas a las unidades.</li>
                    <li>Enumerar los temas de cada unidad, uno por línea, sin espacios ni líneas vacías. Se pueden poner las numeraciones.</li>
                    <li>Si ya existe un curso similar o igual al curso actual y que tenga establecida la lista de unidades y temas se puede hacer una copia de las mismas.</li>
                </ul>
            </div>
        </div>
    </main>
</div>

<script>
const TOTAL_DURACION_CURSO = <?= json_encode($duracionTotal) ?>;
const ES_MIXTA_AF = <?= json_encode($esMixtaAf) ?>;
const OBJETIVO_P = <?= json_encode($objetivoP) ?>;
const OBJETIVO_T = <?= json_encode($objetivoT) ?>;
const DEFAULT_UNIT_MOD = <?= json_encode($defaultUnitMod) ?>;

function onUnitModChange(sel) {
    const row = sel.closest('.unit-card-row');
    if (!row) return;
    const isMixta = sel.value === 'Mixta';
    const singleWrap = row.querySelector('.unit-single-hours');
    const mixtaWrap = row.querySelector('.unit-mixta-hours');
    const hInput = row.querySelector('.unit-hours-input:not(.unit-hp-input):not(.unit-ht-input)');
    const hpInput = row.querySelector('.unit-hp-input');
    const htInput = row.querySelector('.unit-ht-input');

    if (isMixta) {
        singleWrap.style.display = 'none';
        mixtaWrap.style.display = 'flex';
        const curH = parseFloat(hInput.value) || 0;
        const curP = parseFloat(hpInput.value) || 0;
        const curT = parseFloat(htInput.value) || 0;
        if (curP === 0 && curT === 0 && curH > 0) {
            htInput.value = curH;
        }
        syncMixtaRowHours(hpInput);
    } else {
        singleWrap.style.display = 'flex';
        mixtaWrap.style.display = 'none';
        const curP = parseFloat(hpInput.value) || 0;
        const curT = parseFloat(htInput.value) || 0;
        if ((parseFloat(hInput.value) || 0) === 0 && (curP + curT) > 0) {
            hInput.value = Math.round((curP + curT) * 100) / 100;
        }
        recalcHoursTotal();
    }
}

function syncMixtaRowHours(inp) {
    const row = inp.closest('.unit-card-row');
    if (!row) return;
    const hInput = row.querySelector('.unit-hours-input:not(.unit-hp-input):not(.unit-ht-input)');
    const hp = parseFloat(row.querySelector('.unit-hp-input')?.value) || 0;
    const ht = parseFloat(row.querySelector('.unit-ht-input')?.value) || 0;
    if (hInput) hInput.value = Math.round((hp + ht) * 100) / 100;
    recalcHoursTotal();
}

function recalcHoursTotal() {
    let sum = 0;
    let sumP = 0;
    let sumT = 0;
    const rows = document.querySelectorAll('.unit-card-row');
    rows.forEach(row => {
        const mod = row.querySelector('.unit-mod-select')?.value || 'Teleformación';
        const hInput = row.querySelector('.unit-hours-input:not(.unit-hp-input):not(.unit-ht-input)');
        const hpInput = row.querySelector('.unit-hp-input');
        const htInput = row.querySelector('.unit-ht-input');
        if (mod === 'Mixta') {
            const p = parseFloat(hpInput?.value) || 0;
            const t = parseFloat(htInput?.value) || 0;
            sumP += p;
            sumT += t;
            sum += (p + t);
        } else if (mod === 'Presencial') {
            const h = parseFloat(hInput?.value) || 0;
            sumP += h;
            sum += h;
        } else {
            const h = parseFloat(hInput?.value) || 0;
            sumT += h;
            sum += h;
        }
    });

    const statusBadge = document.getElementById('hoursStatusBadge');
    const subtitleEl = document.getElementById('courseDurationSubtitle');
    const mixtaBar = document.getElementById('mixtaUnitsSummaryBar');

    const roundedSum = Math.round(sum * 10) / 10;
    const roundedP = Math.round(sumP * 10) / 10;
    const roundedT = Math.round(sumT * 10) / 10;
    const roundedTarget = Math.round(TOTAL_DURACION_CURSO * 10) / 10;

    if (Math.abs(roundedSum - roundedTarget) < 0.05) {
        statusBadge.innerHTML = `<span style="color: #16a34a;"><i class="fas fa-check-circle"></i> ${roundedSum} / ${roundedTarget} horas (Correcto)</span>`;
        subtitleEl.innerHTML = `Duración total: <span class="duration-match-success">${roundedTarget} horas</span>`;
    } else {
        const diff = Math.round((roundedTarget - roundedSum) * 10) / 10;
        const msg = diff > 0 ? `(Faltan ${diff}h)` : `(Sobran ${Math.abs(diff)}h)`;
        statusBadge.innerHTML = `<span style="color: #dc2626;"><i class="fas fa-exclamation-triangle"></i> Asignadas: ${roundedSum}h / Total: ${roundedTarget}h ${msg}</span>`;
        subtitleEl.innerHTML = `Duración total: <span class="duration-mismatch-warning">${roundedTarget} horas (Asignadas: ${roundedSum}h - ${msg})</span>`;
    }

    if (mixtaBar) {
        if (ES_MIXTA_AF || (roundedP > 0 && roundedT > 0)) {
            mixtaBar.style.display = 'flex';
            const okP = OBJETIVO_P <= 0 || Math.abs(roundedP - OBJETIVO_P) < 0.05;
            const okT = OBJETIVO_T <= 0 || Math.abs(roundedT - OBJETIVO_T) < 0.05;
            const pTargetTxt = OBJETIVO_P > 0 ? ` / ${OBJETIVO_P}h objetivo` : '';
            const tTargetTxt = OBJETIVO_T > 0 ? ` / ${OBJETIVO_T}h objetivo` : '';
            mixtaBar.innerHTML = `
                <strong style="color:#0369a1;"><i class="fas fa-chalkboard-teacher"></i> Presencial:</strong>
                <span style="font-weight:700; color:${okP ? '#059669' : '#b45309'};">${roundedP}h${pTargetTxt} ${okP ? '✓' : '⚠'}</span>
                <span style="color:#cbd5e1;">|</span>
                <strong style="color:#0f766e;"><i class="fas fa-laptop"></i> Teleformación:</strong>
                <span style="font-weight:700; color:${okT ? '#059669' : '#b45309'};">${roundedT}h${tTargetTxt} ${okT ? '✓' : '⚠'}</span>
            `;
        } else {
            mixtaBar.style.display = 'none';
        }
    }

    updateArrowButtonsState();
}

function updateArrowButtonsState() {
    const rows = document.querySelectorAll('.unit-card-row');
    rows.forEach((row, idx) => {
        row.querySelector('.unit-num-badge').textContent = (idx + 1) + '.';
        const upBtn = row.querySelector('.btn-arrow-up');
        const downBtn = row.querySelector('.btn-arrow-down');
        if (upBtn) upBtn.disabled = (idx === 0);
        if (downBtn) downBtn.disabled = (idx === rows.length - 1);
    });
}

function moveUnit(btn, direction) {
    const row = btn.closest('.unit-card-row');
    if (!row) return;
    const parent = row.parentNode;
    if (direction === -1 && row.previousElementSibling) {
        parent.insertBefore(row, row.previousElementSibling);
    } else if (direction === 1 && row.nextElementSibling) {
        parent.insertBefore(row.nextElementSibling, row);
    }
    reindexRows();
    updateArrowButtonsState();
}

function removeUnit(btn) {
    const row = btn.closest('.unit-card-row');
    if (!row) return;
    if (confirm('¿Eliminar esta unidad didáctica?')) {
        row.remove();
        reindexRows();
        recalcHoursTotal();
    }
}

function addNewUnit() {
    const container = document.getElementById('unitsListContainer');
    const rows = container.querySelectorAll('.unit-card-row');
    const nextIdx = rows.length;
    const nextNum = nextIdx + 1;

    let currentSum = 0;
    document.querySelectorAll('.unit-hours-input').forEach(inp => currentSum += parseFloat(inp.value) || 0);
    let remHours = Math.max(1, TOTAL_DURACION_CURSO - currentSum);
    if (remHours <= 0) remHours = 10;

    const div = document.createElement('div');
    div.className = 'unit-card-row';
    div.dataset.idx = nextIdx;
    div.innerHTML = `
        <div class="unit-title-col">
            <span class="unit-num-badge">${nextNum}.</span>
            <input type="text" class="unit-input-title" name="unidades[${nextIdx}][titulo]" value="Unidad ${nextNum}: " placeholder="Título de la unidad..." required>
        </div>
        <div class="unit-controls-col" style="flex-wrap:wrap;">
            <select class="unit-mod-select" name="unidades[${nextIdx}][modalidad]" onchange="onUnitModChange(this)" style="height:38px; padding:0 8px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.82rem; font-weight:700; background:#fff; color:#1e293b;">
                <option value="Teleformación" ${DEFAULT_UNIT_MOD === 'Teleformación' ? 'selected' : ''}>Teleformación</option>
                <option value="Presencial" ${DEFAULT_UNIT_MOD === 'Presencial' ? 'selected' : ''}>Presencial</option>
                <option value="Mixta">Mixta (P+T)</option>
            </select>
            <div class="unit-hours-wrap unit-single-hours">
                <input type="number" step="0.5" min="0" class="unit-hours-input" name="unidades[${nextIdx}][horas]" value="${remHours}" oninput="recalcHoursTotal()">
                <span class="unit-hours-label">horas</span>
            </div>
            <div class="unit-mixta-hours" style="display:none; align-items:center; gap:6px;">
                <div class="unit-hours-wrap" style="border-color:#93c5fd;">
                    <span class="unit-hours-label" style="color:#1d4ed8;">P:</span>
                    <input type="number" step="0.5" min="0" class="unit-hours-input unit-hp-input" name="unidades[${nextIdx}][horas_presenciales]" value="0" oninput="syncMixtaRowHours(this)" style="width:58px !important; min-width:58px !important;">
                </div>
                <div class="unit-hours-wrap" style="border-color:#5eead4;">
                    <span class="unit-hours-label" style="color:#0f766e;">T:</span>
                    <input type="number" step="0.5" min="0" class="unit-hours-input unit-ht-input" name="unidades[${nextIdx}][horas_teleformacion]" value="0" oninput="syncMixtaRowHours(this)" style="width:58px !important; min-width:58px !important;">
                </div>
            </div>
            <button type="button" class="btn-order-arrow btn-arrow-up" onclick="moveUnit(this, -1)" title="Subir unidad"><i class="fas fa-chevron-up"></i></button>
            <button type="button" class="btn-order-arrow btn-arrow-down" onclick="moveUnit(this, 1)" title="Bajar unidad"><i class="fas fa-chevron-down"></i></button>
            <button type="button" class="btn-unit-trash" onclick="removeUnit(this)" title="Eliminar unidad"><i class="fas fa-trash-alt"></i></button>
        </div>
    `;
    container.appendChild(div);
    reindexRows();
    recalcHoursTotal();
    div.querySelector('.unit-input-title').focus();
}

function reindexRows() {
    const rows = document.querySelectorAll('.unit-card-row');
    rows.forEach((row, idx) => {
        row.dataset.idx = idx;
        row.querySelector('.unit-num-badge').textContent = (idx + 1) + '.';
        const titInput = row.querySelector('.unit-input-title');
        const modSel = row.querySelector('.unit-mod-select');
        const hInput = row.querySelector('.unit-hours-input:not(.unit-hp-input):not(.unit-ht-input)');
        const hpInput = row.querySelector('.unit-hp-input');
        const htInput = row.querySelector('.unit-ht-input');
        if (titInput) titInput.name = `unidades[${idx}][titulo]`;
        if (modSel) modSel.name = `unidades[${idx}][modalidad]`;
        if (hInput) hInput.name = `unidades[${idx}][horas]`;
        if (hpInput) hpInput.name = `unidades[${idx}][horas_presenciales]`;
        if (htInput) htInput.name = `unidades[${idx}][horas_teleformacion]`;
    });
}

function filtrarDropdownCursos(term) {
    term = (term || '').trim().toLowerCase();
    const select = document.getElementById('selectCursoOrigen');
    const options = select.querySelectorAll('option');
    options.forEach((opt, idx) => {
        if (idx === 0) return;
        const searchTxt = opt.getAttribute('data-search') || opt.textContent.toLowerCase();
        if (!term || searchTxt.includes(term)) {
            opt.style.display = '';
        } else {
            opt.style.display = 'none';
        }
    });
}

// Envío por AJAX del formulario de unidades para evitar parpadeos
document.getElementById('formUnidades').addEventListener('submit', async function(e) {
    e.preventDefault();
    const btnSubmit = this.querySelector('button[type="submit"]');
    const origHtml = btnSubmit.innerHTML;
    btnSubmit.disabled = true;
    btnSubmit.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';

    const formData = new FormData(this);
    formData.append('ajax', '1');

    try {
        const resp = await fetch('editar_unidades.php?id=<?= $accion_id ?>', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const json = await resp.json();
        if (json && json.success) {
            btnSubmit.style.background = '#059669';
            btnSubmit.innerHTML = '<i class="fas fa-check"></i> ¡Guardado!';
            setTimeout(() => {
                btnSubmit.style.background = '';
                btnSubmit.disabled = false;
                btnSubmit.innerHTML = origHtml;
            }, 2000);
        } else {
            alert(json.error || 'Ocurrió un error al guardar.');
            btnSubmit.disabled = false;
            btnSubmit.innerHTML = origHtml;
        }
    } catch(err) {
        this.submit();
    }
});

document.addEventListener('DOMContentLoaded', () => {
    recalcHoursTotal();
});
</script>
</body>
</html>
