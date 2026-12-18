<?php
// ficha_grupo_edicion.php
require_once 'includes/auth.php';
require_once 'includes/MixtaHelper.php';
MixtaHelper::ensureSchema($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_ADMINISTRATIVO])) {
    die("No tiene permisos suficientes.");
}

$is_comercial = has_permission([ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]);

$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$accion_id = isset($_GET['accion_id']) ? (int)$_GET['accion_id'] : null;

// Self-healing database check
function check_and_add_columns_edit($pdo) {
    $columns = [
        'convocatoria_id' => "INT NULL",
        'plan_id' => "INT NULL",
        'expediente' => "VARCHAR(100) NULL",
        'consultora_id' => "INT NULL",
        'sede_id' => "INT NULL",
        'curso_id' => "INT NULL",
        'codigo_plat' => "VARCHAR(50) NULL",
        'denominacion_grupo' => "VARCHAR(255) NULL",
        'fecha_solicitud_desempleados' => "DATE NULL",
        'hay_desempleados' => "VARCHAR(5) DEFAULT 'NO'",
        'contestacion_ca' => "VARCHAR(5) DEFAULT 'NO'",
        'comunidad_autonoma' => "VARCHAR(100) NULL",
        'usuario_gestor' => "VARCHAR(100) NULL",
        'contrasena_gestor' => "VARCHAR(100) NULL",
        'plazo_hoja_seleccion' => "DATE NULL",
        'comunicacion_finalizacion' => "DATE NULL",
        'fecha_tramitacion_becas' => "DATE NULL",
        'fecha_ds15' => "DATE NULL",
        'fecha_actas_evaluacion' => "DATE NULL",
        'fecha_cuestionarios_calidad' => "DATE NULL",
        'num_ac' => "INT DEFAULT 1",
        'fecha_25' => "DATE NULL",
        'plazo_s10' => "DATE NULL",
        'modificacion_s10' => "DATE NULL",
        'plazo_s20' => "DATE NULL",
        'modificacion_s20' => "DATE NULL",
        'fecha_1_2_curso' => "DATE NULL",
        'fecha_7_dias_fin' => "DATE NULL",
        'fecha_3_dias_fin' => "DATE NULL",
        'total_sesiones' => "INT DEFAULT 0",
        'sesion_15' => "VARCHAR(100) NULL",
        'sesion_25' => "VARCHAR(100) NULL",
        'sesion_anterior' => "DATE NULL",
        'sesion_50' => "VARCHAR(100) NULL",
        'comunicado' => "TINYINT(1) DEFAULT 0",
        'fecha_comunicacion' => "DATE NULL",
        'comunicado_participantes' => "TINYINT(1) DEFAULT 0",
        'fecha_comunicacion_participantes' => "DATE NULL",
        'horas_tutorias_programadas' => "DECIMAL(10,2) DEFAULT 0.00",
        'horas_af' => "INT DEFAULT 0",
        'provincia' => "VARCHAR(100) NULL",
        'sede' => "VARCHAR(150) NULL",
        'no_certificar' => "TINYINT(1) DEFAULT 0",
        'objeto_control' => "TINYINT(1) DEFAULT 0",
        'material' => "TEXT NULL",

        'modulacion' => "VARCHAR(150) NULL",
        'horario_desde' => "VARCHAR(5) NULL",
        'horario_hasta' => "VARCHAR(5) NULL",
        'horario_desde_2' => "VARCHAR(5) NULL",
        'horario_hasta_2' => "VARCHAR(5) NULL",
        'horario_presencial_desde' => "VARCHAR(5) NULL",
        'horario_presencial_hasta' => "VARCHAR(5) NULL",
        'horario_presencial_desde_2' => "VARCHAR(5) NULL",
        'horario_presencial_hasta_2' => "VARCHAR(5) NULL",
        'horario_distancia_desde' => "VARCHAR(5) NULL",
        'horario_distancia_hasta' => "VARCHAR(5) NULL",
        'horario_distancia_desde_2' => "VARCHAR(5) NULL",
        'horario_distancia_hasta_2' => "VARCHAR(5) NULL",
        'horario_telef_desde' => "VARCHAR(5) NULL",
        'horario_telef_hasta' => "VARCHAR(5) NULL",
        'horario_telef_desde_2' => "VARCHAR(5) NULL",
        'horario_telef_hasta_2' => "VARCHAR(5) NULL",
        'dias_lunes' => "TINYINT(1) DEFAULT 0",
        'dias_martes' => "TINYINT(1) DEFAULT 0",
        'dias_miercoles' => "TINYINT(1) DEFAULT 0",
        'dias_jueves' => "TINYINT(1) DEFAULT 0",
        'dias_viernes' => "TINYINT(1) DEFAULT 0",
        'dias_sabado' => "TINYINT(1) DEFAULT 0",
        'dias_domingo' => "TINYINT(1) DEFAULT 0",
        'horario_info' => "VARCHAR(100) NULL",
        'tutor_id_2' => "INT NULL",
        'mostrar_tutor' => "TINYINT(1) DEFAULT 1",
        'tutor_reserva_id' => "INT NULL",
        'teleformador_id' => "INT NULL",
        'tecnico_id' => "INT NULL",
        'fecha_modificado' => "DATE NULL",
        'coste_hora_aula' => "DECIMAL(10,2) DEFAULT 0.00",
        'coste_hora_profesor' => "DECIMAL(10,2) DEFAULT 0.00",
        'encuestas_finales' => "INT DEFAULT 0",
        'doc_ficha_aula' => "TINYINT(1) DEFAULT 0",
        'doc_cv_profesor' => "TINYINT(1) DEFAULT 0",
        'doc_contrato_profesor' => "TINYINT(1) DEFAULT 0",
        'doc_contrato_aula' => "TINYINT(1) DEFAULT 0",
        'doc_cert_ejecucion' => "TINYINT(1) DEFAULT 0",
        'observaciones' => "TEXT NULL",
        'modificacion_texto' => "TEXT NULL",
        'motivo_anulacion' => "TEXT NULL",
        'justificacion' => "TEXT NULL",
        'orientacion_ugt' => "TEXT NULL",
        'notas_internas' => "TEXT NULL",
        'material_facturado' => "VARCHAR(5) DEFAULT 'NO'",
        'inspeccionado' => "TINYINT(1) DEFAULT 0",
        'fecha_inspeccion' => "DATE NULL"
    ];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM grupos");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        foreach ($columns as $name => $definition) {
            if (!in_array($name, $existing)) {
                $pdo->exec("ALTER TABLE grupos ADD COLUMN `$name` $definition");
            }
        }
    } catch (Exception $e) {}
}

check_and_add_columns_edit($pdo);

$grupo = [];
$accion = [];
$tutores = [];
$centros = [];
$convocatorias = [];
$planes = [];
$cursos = [];
$consultoras = [];

try {
    // Tutors
    $stmtTutores = $pdo->query("SELECT u.id, CONCAT(u.nombre, ' ', u.apellidos) as nombre 
                                FROM usuarios u 
                                JOIN roles r ON u.rol_id = r.id 
                                WHERE (r.nombre LIKE '%Tutor%' OR r.nombre LIKE '%Formador%' OR r.nombre LIKE '%Docente%') 
                                AND u.activo = 1
                                ORDER BY u.nombre ASC");
    if ($stmtTutores) $tutores = $stmtTutores->fetchAll(PDO::FETCH_ASSOC);

    // Centers / Consultoras (Legacy empresas)
    $stmtCentros = $pdo->query("SELECT id, nombre FROM empresas ORDER BY nombre ASC");
    if ($stmtCentros) {
        $centros = $stmtCentros->fetchAll(PDO::FETCH_ASSOC);
        $consultoras = $centros;
    }

    // Sedes Físicas (Tabla Centros)
    $sedes_fisicas = [];
    $stmtSedes = $pdo->query("SELECT id, nombre FROM centros ORDER BY nombre ASC");
    if ($stmtSedes) {
        $sedes_fisicas = $stmtSedes->fetchAll(PDO::FETCH_ASSOC);
    }

    // Convocatorias
    $stmtConv = $pdo->query("SELECT id, nombre FROM convocatorias ORDER BY nombre ASC");
    if ($stmtConv) $convocatorias = $stmtConv->fetchAll(PDO::FETCH_ASSOC);

    // Planes (con convocatoria y código para autocompletado)
    $stmtPlanes = $pdo->query("
        SELECT p.id, p.nombre, p.codigo, p.convocatoria_id, co.codigo_expediente as conv_codigo_expediente
        FROM planes p
        LEFT JOIN convocatorias co ON p.convocatoria_id = co.id
        ORDER BY p.nombre ASC
    ");
    if ($stmtPlanes) $planes = $stmtPlanes->fetchAll(PDO::FETCH_ASSOC);

    // Cursos (fallback para grupos históricos sin acción formativa)
    $stmtCursos = $pdo->query("SELECT id, moodle_id, CONCAT(nombre_corto, ' - ', nombre_largo) as nombre FROM cursos ORDER BY nombre_largo ASC");
    if ($stmtCursos) $cursos = $stmtCursos->fetchAll(PDO::FETCH_ASSOC);

    // Todas las Acciones Formativas con datos generales para filtrado por Plan y autocompletado
    $acciones_catalogo = [];
    $stmtTodasAf = $pdo->query("
        SELECT af.*,
               c.nombre_largo as curso_titulo,
               c.nombre_corto as curso_codigo,
               c.moodle_id as curso_moodle_id,
               p.nombre as plan_nombre,
               p.codigo as plan_codigo,
               p.convocatoria_id as plan_convocatoria_id,
               co.codigo_expediente as conv_codigo_expediente
        FROM acciones_formativas af
        LEFT JOIN cursos c ON af.curso_id = c.id
        LEFT JOIN planes p ON af.plan_id = p.id
        LEFT JOIN convocatorias co ON p.convocatoria_id = co.id
        ORDER BY CAST(af.num_accion AS UNSIGNED) ASC, af.num_accion ASC, COALESCE(NULLIF(TRIM(af.titulo), ''), c.nombre_largo) ASC
    ");
    if ($stmtTodasAf) {
        foreach ($stmtTodasAf->fetchAll(PDO::FETCH_ASSOC) as $afRow) {
            $afTitulo = trim((string)($afRow['titulo'] ?? ''));
            if ($afTitulo === '') $afTitulo = trim((string)($afRow['curso_titulo'] ?? ''));
            $afAbrev = trim((string)($afRow['abreviatura'] ?? ''));
            if ($afAbrev === '') $afAbrev = trim((string)($afRow['curso_codigo'] ?? ''));

            $afExp = '';
            if (!empty($afRow['expediente'])) $afExp = $afRow['expediente'];
            elseif (!empty($afRow['codigo_expediente'])) $afExp = $afRow['codigo_expediente'];
            elseif (!empty($afRow['conv_codigo_expediente'])) $afExp = $afRow['conv_codigo_expediente'];
            elseif (!empty($afRow['plan_codigo'])) $afExp = $afRow['plan_codigo'];

            $afCodPlat = '';
            if (!empty($afRow['id_plataforma'])) $afCodPlat = (string)$afRow['id_plataforma'];
            elseif (!empty($afRow['codigo_plataforma'])) $afCodPlat = (string)$afRow['codigo_plataforma'];
            elseif (!empty($afRow['curso_moodle_id'])) $afCodPlat = (string)$afRow['curso_moodle_id'];

            $afMod = trim((string)($afRow['modalidad'] ?? ''));
            if (strcasecmp($afMod, 'Teleformacion') === 0) $afMod = 'Teleformación';

            $acciones_catalogo[] = [
                'id' => (int)$afRow['id'],
                'plan_id' => !empty($afRow['plan_id']) ? (int)$afRow['plan_id'] : 0,
                'convocatoria_id' => !empty($afRow['plan_convocatoria_id']) ? (int)$afRow['plan_convocatoria_id'] : 0,
                'curso_id' => !empty($afRow['curso_id']) ? (int)$afRow['curso_id'] : 0,
                'num_accion' => $afRow['num_accion'] !== null && $afRow['num_accion'] !== '' ? (string)$afRow['num_accion'] : '',
                'abreviatura' => $afAbrev,
                'titulo' => $afTitulo,
                'duracion' => !empty($afRow['duracion']) ? (int)$afRow['duracion'] : 0,
                'modalidad' => $afMod,
                'expediente' => $afExp,
                'codigo_plat' => $afCodPlat,
            ];
        }
    }

    if ($id) {
        $stmt = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
        $stmt->execute([$id]);
        $grupo = $stmt->fetch();
        if ($grupo) {
            $accion_id = $grupo['accion_id'];
        }
    }

    if ($accion_id) {
        $stmt = $pdo->prepare("
            SELECT af.*, 
                   c.nombre_largo as curso_titulo, c.nombre_corto as curso_codigo, c.moodle_id as curso_moodle_id,
                   p.nombre as plan_nombre, p.codigo as plan_codigo, p.convocatoria_id,
                   co.nombre as convocatoria_nombre, co.codigo_expediente as conv_codigo_expediente
            FROM acciones_formativas af
            LEFT JOIN cursos c ON af.curso_id = c.id
            LEFT JOIN planes p ON af.plan_id = p.id
            LEFT JOIN convocatorias co ON p.convocatoria_id = co.id
            WHERE af.id = ?
        ");
        $stmt->execute([$accion_id]);
        $accion = $stmt->fetch() ?: [];
    }

    // Valores efectivos iniciales (grupo existente o heredados de la Acción Formativa)
    $selected_plan_id = !empty($grupo['plan_id']) ? (int)$grupo['plan_id'] : (!empty($accion['plan_id']) ? (int)$accion['plan_id'] : 0);
    $selected_curso_id = !empty($grupo['curso_id']) ? (int)$grupo['curso_id'] : (!empty($accion['curso_id']) ? (int)$accion['curso_id'] : 0);

    $expediente_af = '';
    if (!empty($accion)) {
        if (!empty($accion['expediente'])) {
            $expediente_af = $accion['expediente'];
        } elseif (!empty($accion['codigo_expediente'])) {
            $expediente_af = $accion['codigo_expediente'];
        } elseif (!empty($accion['conv_codigo_expediente'])) {
            $expediente_af = $accion['conv_codigo_expediente'];
        } elseif (!empty($accion['plan_codigo'])) {
            $expediente_af = $accion['plan_codigo'];
        }
    }

    $codigo_plat_af = '';
    if (!empty($accion)) {
        if (!empty($accion['id_plataforma'])) {
            $codigo_plat_af = (string)$accion['id_plataforma'];
        } elseif (!empty($accion['codigo_plataforma'])) {
            $codigo_plat_af = (string)$accion['codigo_plataforma'];
        } elseif (!empty($accion['curso_moodle_id'])) {
            $codigo_plat_af = (string)$accion['curso_moodle_id'];
        }
    }

    $modalidad_actual = !empty($grupo['modalidad']) ? $grupo['modalidad'] : (!empty($accion['modalidad']) ? $accion['modalidad'] : 'Teleformación');
    if (strcasecmp($modalidad_actual, 'Teleformacion') === 0) {
        $modalidad_actual = 'Teleformación';
    }

    $num_ac_val = (isset($grupo['num_ac']) && $grupo['num_ac'] !== '' && $grupo['num_ac'] !== null)
        ? $grupo['num_ac']
        : ((!empty($accion['num_accion'])) ? $accion['num_accion'] : '1');

    // Resumen de sesiones ya programadas en calendario_sesiones + festivos para previsión en vivo
    $cal_resumen = ['sesiones' => 0, 'dias' => 0, 'minutos' => 0];
    $festivos_cal = [];
    try {
        if ($id) {
            $stCalRes = $pdo->prepare("SELECT COUNT(*) as sesiones, COUNT(DISTINCT fecha) as dias, COALESCE(SUM(duracion_minutos), 0) as minutos FROM calendario_sesiones WHERE grupo_id = ?");
            $stCalRes->execute([$id]);
            $rowCal = $stCalRes->fetch(PDO::FETCH_ASSOC);
            if ($rowCal) {
                $cal_resumen = [
                    'sesiones' => (int)$rowCal['sesiones'],
                    'dias' => (int)$rowCal['dias'],
                    'minutos' => (int)$rowCal['minutos'],
                ];
            }
        }
        $stFestCal = $pdo->query("SELECT fecha FROM calendario_dias WHERE es_nacional = 1 OR es_vacacion = 1");
        if ($stFestCal) $festivos_cal = $stFestCal->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $eCal) {}

} catch (Throwable $e) {
    // Silently fail
}

$modalidades = ['Teleformación', 'Presencial', 'Mixta', 'Aula Virtual'];
$situaciones = ['Válido', 'Suspendido', 'Finalizado', 'Lista espera', 'Inactivo'];
$asignaciones = ['I', 'E', 'M'];

$ccaa = [
    'Andalucía', 'Aragón', 'Asturias', 'Baleares', 'Canarias', 'Cantabria', 'Castilla y León', 
    'Castilla-La Mancha', 'Cataluña', 'Comunidad Valenciana', 'Extremadura', 'Galicia', 
    'Madrid', 'Murcia', 'Navarra', 'País Vasco', 'La Rioja', 'Ceuta', 'Melilla'
];

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ficha de Grupo | Intranet Edite</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .main-content { padding: 1.5rem 2rem; max-width: 1400px; box-sizing: border-box; }
        
        /* Top banner matching screenshot */
        .top-banner {
            background: linear-gradient(135deg, #b91c1c 0%, #991b1b 100%);
            padding: 10px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 6px;
            box-shadow: 0 4px 10px rgba(185, 28, 28, 0.15);
        }
        
        .banner-btn {
            background: rgba(255, 255, 255, 0.12);
            color: #ffffff;
            border: 1px solid rgba(255, 255, 255, 0.2);
            padding: 5px 10px;
            border-radius: 4px;
            font-size: 0.68rem;
            font-weight: 700;
            text-decoration: none;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            transition: all 0.2s ease;
        }
        
        .banner-btn:hover {
            background: #ffffff;
            color: #b91c1c;
            border-color: #ffffff;
            transform: translateY(-1px);
        }

        .page-header-premium {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 12px;
        }

        .page-header-premium h1 {
            font-size: 1.3rem;
            font-weight: 800;
            color: #1e3a8a;
            margin: 0;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* Navigation Tabs */
        .tabs-container {
            display: flex;
            gap: 4px;
            margin-bottom: 20px;
            border-bottom: 2px solid #cbd5e1;
            padding-bottom: 1px;
        }

        .tab-item {
            padding: 8px 16px;
            font-size: 0.8rem;
            font-weight: 700;
            color: #64748b;
            text-decoration: none;
            border: 1px solid #cbd5e1;
            border-bottom: none;
            border-radius: 6px 6px 0 0;
            background: #f1f5f9;
            transition: all 0.2s ease;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .tab-item:hover {
            background: #e2e8f0;
            color: #1e3a8a;
        }

        .tab-item.active {
            background: #ffffff;
            color: #1e3a8a;
            border-color: #cbd5e1 #cbd5e1 #ffffff #cbd5e1;
            position: relative;
            bottom: -2px;
            z-index: 2;
        }

        .action-info-box {
            background: #fff;
            padding: 16px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
        }

        .action-info-title {
            font-size: 0.72rem;
            text-transform: uppercase;
            font-weight: 700;
            color: #64748b;
            margin-bottom: 4px;
        }

        .action-info-content {
            font-size: 1rem;
            font-weight: 700;
            color: #1e3a8a;
        }

        .form-card {
            background: #fff;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 15px rgba(0,0,0,0.03);
            padding: 24px;
            margin-bottom: 30px;
        }

        .form-section-title {
            color: #1e3a8a;
            font-size: 0.95rem;
            font-weight: 700;
            margin-bottom: 18px;
            padding-bottom: 8px;
            border-bottom: 2px solid #f1f5f9;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-top: 15px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 15px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
        }

        .form-group.col-span-2 { grid-column: span 2; }
        .form-group.col-span-3 { grid-column: span 3; }
        .form-group.col-span-4 { grid-column: span 4; }

        .form-group label {
            font-size: 0.78rem;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
        }

        .form-control {
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
            padding: 8px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 0.85rem;
            outline: none;
            transition: all 0.2s;
            font-family: inherit;
        }

        .form-control:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }

        /* Inline group for schedule inputs */
        .inline-inputs {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.85rem;
        }

        .inline-inputs input[type="text"] {
            width: 85px;
            padding-left: 6px;
            padding-right: 6px;
            text-align: center;
        }

        /* Checkbox row layout */
        .checkbox-row {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            padding: 10px 0;
        }

        .checkbox-custom-label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.82rem;
            font-weight: 600;
            color: #334155;
            cursor: pointer;
            text-transform: uppercase;
        }

        .checkbox-custom-label input {
            width: 16px;
            height: 16px;
            accent-color: #1e3a8a;
        }

        /* Radio group */
        .radio-group {
            display: flex;
            gap: 15px;
            align-items: center;
        }

        .radio-custom-label {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.82rem;
            font-weight: 700;
            color: #334155;
            cursor: pointer;
        }

        .radio-custom-label input {
            width: 16px;
            height: 16px;
            accent-color: #1e3a8a;
        }

        .btn-save {
            background: linear-gradient(135deg, #1e3a8a 0%, #1e40af 100%);
            color: white;
            border: none;
            padding: 12px 35px;
            border-radius: 6px;
            font-weight: 700;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 4px 10px rgba(30, 58, 138, 0.2);
            display: block;
            margin: 0 auto;
        }

        .btn-save:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 14px rgba(30, 58, 138, 0.3);
            background: linear-gradient(135deg, #1d4ed8 0%, #1e40af 100%);
        }

        .footer-actions {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #e2e8f0;
        }

        @keyframes autoCalcHighlight {
            0% { background-color: #dbeafe; border-color: #2563eb; transform: scale(1.02); }
            50% { background-color: #eff6ff; border-color: #3b82f6; }
            100% { background-color: #ffffff; border-color: #cbd5e1; transform: scale(1); }
        }

        .auto-calculated-flash {
            animation: autoCalcHighlight 0.9s ease-out;
        }

        .btn-calc-auto {
            background: #eff6ff;
            color: #1e40af;
            border: 1px solid #bfdbfe;
            padding: 5px 12px;
            border-radius: 6px;
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .btn-calc-auto:hover {
            background: #dbeafe;
            border-color: #93c5fd;
            color: #1d4ed8;
        }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/fp_sidebar.php'; ?>

        <main class="main-content" style="flex: 1; overflow-y: auto;">
            <!-- Top Actions Crimson Bar -->
            <div class="top-banner">
                <a href="informe_evaluaciones_grupo.php?grupo_id=<?= $id ?>" class="banner-btn">Generar PDF evaluaciones grupo</a>
                <a href="informe_conexion_grupo.php?grupo_id=<?= $id ?>" class="banner-btn">Informe de conexión</a>
                <a href="pdf_calendario_grupo.php?grupo_id=<?= $id ?>" class="banner-btn" target="_blank">Calendario</a>
                <?php if ($id): ?>
                <a href="programar_calendario.php?grupo_id=<?= $id ?>" class="banner-btn">📅 Programar Calendario</a>
                <?php endif; ?>
                <?php if ($id): ?>
                <a href="moodle_informes.php?grupo_id=<?= $id ?>" class="banner-btn" style="background: rgba(99, 102, 241, 0.28); border-color: rgba(255,255,255,0.45); font-weight: 700;">📋 Logs / Informes Moodle</a>
                <a href="pdf_logs_moodle.php?grupo_id=<?= $id ?>&tutor=1" class="banner-btn" target="_blank" style="background: rgba(16, 185, 129, 0.28); border-color: rgba(255,255,255,0.45); font-weight: 700;">👨‍🏫 Logs Tutor (PDF)</a>
                <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= $id ?>&download=1" class="banner-btn" style="background: rgba(14, 165, 233, 0.28); border-color: rgba(255,255,255,0.45); font-weight: 700;">📄 Claves Inspector FUNDAE (PDF)</a>
                <?php endif; ?>
                <a href="datos_certificacion_grupo.php?grupo_id=<?= $id ?>" class="banner-btn">Datos certificación</a>
                <a href="#" class="banner-btn">S20</a>
                <a href="#" class="banner-btn">Registro de diplomas</a>
                <a href="asistencia.php?grupo_id=<?= $id ?>" class="banner-btn">Asistencia presenciales</a>
                <a href="subir_documento.php?grupo_id=<?= $id ?>" class="banner-btn">Subir documento</a>
                <a href="documentacion.php?grupo_id=<?= $id ?>" class="banner-btn">Documentos</a>
                <a href="#" class="banner-btn">Ficha grupo</a>
                <a href="home.php" class="banner-btn">Página Inicio</a>
                <a href="logout.php" class="banner-btn" style="background: rgba(0,0,0,0.2);">Desconectar</a>
            </div>

            <div class="page-header-premium">
                <h1>Ficha de Grupo</h1>
            </div>

            <?php if (isset($_GET['saved']) && $id): ?>
                <div style="background: #ecfdf5; border: 1px solid #6ee7b7; border-left: 5px solid #10b981; border-radius: 10px; padding: 14px 18px; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; box-shadow: 0 2px 8px rgba(16, 185, 129, 0.1);">
                    <div style="display: flex; align-items: center; gap: 10px; color: #065f46; font-size: 0.92rem; font-weight: 600;">
                        <span style="font-size: 1.25rem;">✅</span>
                        <div>
                            <div>Grupo guardado correctamente (ID #<?= (int)$id ?>).</div>
                            <div style="font-size: 0.8rem; font-weight: 400; color: #047857;">Puedes comprobar todos los datos guardados, seguir editando o acceder directamente a los alumnos.</div>
                        </div>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <a href="relacion_alumnos.php?grupo_id=<?= (int)$id ?>" style="background: #10b981; color: #ffffff; padding: 7px 14px; border-radius: 7px; font-size: 0.82rem; font-weight: 700; text-decoration: none;">👥 Ir a Alumnos del Grupo</a>
                        <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= (int)$id ?>&download=1" style="background: #0284c7; color: #ffffff; padding: 7px 14px; border-radius: 7px; font-size: 0.82rem; font-weight: 700; text-decoration: none;">📄 Claves Inspector FUNDAE</a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Tabs Navigation -->
            <?php if ($id): ?>
                <div class="tabs-container">
                    <a href="gestion_matriculas.php?af_id=<?= $accion_id ?>&grupo_id=<?= $id ?>" class="tab-item">Listado de alumnos</a>
                    <a href="relacion_alumnos.php?grupo_id=<?= $id ?>" class="tab-item active">Listado de alumnos nuevo</a>
                </div>
            <?php endif; ?>

            <div class="action-info-box">
                <div class="action-info-title">Acción Formativa vinculada</div>
                <div class="action-info-content">
                    <span id="af_banner_titulo"><?= htmlspecialchars($accion['titulo'] ?? ($accion['curso_titulo'] ?? '---')) ?></span>
                    <span id="af_banner_meta" style="color:#64748b; font-weight:500; font-size:0.88rem; margin-left: 6px;">
                        (Acción Nº <?= htmlspecialchars($accion['num_accion'] ?? '0') ?><?php if (!empty($accion['duracion'])): ?> · <?= (int)$accion['duracion'] ?> horas<?php endif; ?><?php if (!empty($modalidad_actual)): ?> · <?= htmlspecialchars($modalidad_actual) ?><?php endif; ?>)
                    </span>
                </div>
            </div>

            <form action="guardar_grupo.php" method="POST" class="form-card">
                <?php if ($id): ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                <?php endif; ?>
                <input type="hidden" name="accion_id" id="hidden_accion_id" value="<?= (int)$accion_id ?>">
                <input type="hidden" name="curso_id" id="hidden_curso_id" value="<?= (int)$selected_curso_id ?>">

                <!-- SECTION 1: IDENTIFICACIÓN Y PLANIFICACIÓN -->
                <div class="form-section-title">Identificación y Planificación del Grupo</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>COD (ID Registro):</label>
                        <input type="text" class="form-control" style="background-color: #f1f5f9; font-weight:700;" value="<?= $id ?: 'Nuevo' ?>" readonly>
                    </div>
                    <div class="form-group">
                        <label>Convocatoria:</label>
                        <select name="convocatoria_id" id="grupo_convocatoria_select" class="form-control">
                            <option value="">Todas</option>
                            <?php foreach ($convocatorias as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= (($grupo['convocatoria_id'] ?? '') == $c['id'] || (empty($grupo['convocatoria_id']) && ($accion['convocatoria_id'] ?? '') == $c['id'])) ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-span-2">
                        <label>Plan Formativo:</label>
                        <select name="plan_id" id="grupo_plan_select" class="form-control">
                            <option value="">Seleccione plan...</option>
                            <?php foreach ($planes as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= ($selected_plan_id == $p['id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Expediente:</label>
                        <input type="text" name="expediente" id="grupo_expediente_input" class="form-control" value="<?= htmlspecialchars(!empty($grupo['expediente']) ? $grupo['expediente'] : $expediente_af) ?>" placeholder="Ej: EXP-2024">
                    </div>
                    <div class="form-group">
                        <label>Consultora:</label>
                        <select name="consultora_id" class="form-control">
                            <option value="">Seleccione consultora...</option>
                            <?php foreach ($consultoras as $con): ?>
                                <option value="<?= $con['id'] ?>" <?= ($grupo['consultora_id'] ?? '') == $con['id'] ? 'selected' : '' ?>><?= htmlspecialchars($con['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Modalidad:</label>
                        <select name="modalidad" id="grupo_modalidad_select" class="form-control">
                            <?php foreach ($modalidades as $m): ?>
                                <option value="<?= $m ?>" <?= ($modalidad_actual == $m) ? 'selected' : '' ?>><?= $m ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label style="color: #0369a1; font-weight: 800;">Sede / Centro Físico:</label>
                        <select name="sede_id" id="grupo_sede_id_select" class="form-control" style="border: 2px solid #bae6fd;">
                            <option value="">-- Seleccione Centro --</option>
                            <?php foreach ($sedes_fisicas as $sede): ?>
                                <option value="<?= $sede['id'] ?>" <?= (($grupo['sede_id'] ?? '') == $sede['id'] || (empty($grupo['sede_id']) && (strtoupper($sede['nombre']) === 'GRANADA'))) ? 'selected' : '' ?>><?= htmlspecialchars($sede['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Código Plat.:</label>
                        <input type="text" name="codigo_plat" id="grupo_codigo_plat_input" class="form-control" value="<?= htmlspecialchars(!empty($grupo['codigo_plat']) ? $grupo['codigo_plat'] : $codigo_plat_af) ?>" placeholder="Ej: 1218">
                    </div>

                    <div class="form-group col-span-3">
                        <label>Acción Formativa / Curso <span id="af_plan_count_badge" style="font-weight: 500; color: #0369a1; font-size: 0.78rem;"></span>:</label>
                        <select id="grupo_accion_select" class="form-control">
                            <option value="">Seleccione acción formativa...</option>
                            <?php
                            $acciones_plan_inicial = [];
                            foreach ($acciones_catalogo as $afItem) {
                                if ($selected_plan_id > 0) {
                                    if ($afItem['plan_id'] === $selected_plan_id) {
                                        $acciones_plan_inicial[] = $afItem;
                                    }
                                } else {
                                    $acciones_plan_inicial[] = $afItem;
                                }
                            }
                            $matched_af = false;
                            foreach ($acciones_plan_inicial as $afItem):
                                $isSelectedAf = ($accion_id && $afItem['id'] === (int)$accion_id)
                                    || (!$accion_id && $selected_curso_id && $afItem['curso_id'] === $selected_curso_id);
                                if ($isSelectedAf) $matched_af = true;
                                $labelParts = [];
                                if ($afItem['num_accion'] !== '') $labelParts[] = 'Nº ' . $afItem['num_accion'];
                                if ($afItem['abreviatura'] !== '' && stripos($afItem['titulo'], $afItem['abreviatura']) === false) {
                                    $labelParts[] = $afItem['abreviatura'] . ' - ' . $afItem['titulo'];
                                } else {
                                    $labelParts[] = $afItem['titulo'] ?: $afItem['abreviatura'];
                                }
                                $labelText = implode(' · ', $labelParts);
                                if ($afItem['duracion'] > 0) $labelText .= ' (' . $afItem['duracion'] . 'h)';
                            ?>
                                <option value="<?= $afItem['id'] ?>" <?= $isSelectedAf ? 'selected' : '' ?>><?= htmlspecialchars($labelText) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- SECTION 2: PLAZOS Y TRÁMITES ADMINISTRATIVOS -->
                <div class="form-section-title">Plazos y Trámites Administrativos</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Plazo Hoja Selección:</label>
                        <input type="date" name="plazo_hoja_seleccion" class="form-control" value="<?= $grupo['plazo_hoja_seleccion'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Com. finalización y Evaluación:</label>
                        <input type="date" name="comunicacion_finalizacion" class="form-control" value="<?= $grupo['comunicacion_finalizacion'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha tramitación Becas:</label>
                        <input type="date" name="fecha_tramitacion_becas" class="form-control" value="<?= $grupo['fecha_tramitacion_becas'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha DS-15:</label>
                        <input type="date" name="fecha_ds15" class="form-control" value="<?= $grupo['fecha_ds15'] ?? '' ?>">
                    </div>

                    <div class="form-group col-span-2">
                        <label>Fecha Actas, informes, pruebas y cuestionarios:</label>
                        <input type="date" name="fecha_actas_evaluacion" class="form-control" value="<?= $grupo['fecha_actas_evaluacion'] ?? '' ?>">
                    </div>
                    <div class="form-group col-span-2">
                        <label>Fecha Cuestionarios Calidad:</label>
                        <input type="date" name="fecha_cuestionarios_calidad" class="form-control" value="<?= $grupo['fecha_cuestionarios_calidad'] ?? '' ?>">
                    </div>
                </div>

                <!-- SECTION 3: GRUPOS Y SEGUIMIENTO DIARIO -->
                <div class="form-section-title" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <span>Parámetros de Seguimiento y Fechas Hito</span>
                    <button type="button" class="btn-calc-auto" onclick="recalcularFechasHito(true)" title="Calcula automáticamente 25%, 1/2 curso, 7 días fin y 3 días fin según fecha de inicio y fin">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-2 10h-4v4h-2v-4H7v-2h4V7h2v4h4v2z"/></svg>
                        Auto-calcular Fechas Hito
                    </button>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nº ac.:</label>
                        <input type="number" name="num_ac" id="grupo_num_ac_input" class="form-control" value="<?= htmlspecialchars((string)$num_ac_val) ?>">
                    </div>
                    <div class="form-group">
                        <label>Nº Grupo:</label>
                        <input type="text" name="numero_grupo" class="form-control" value="<?= htmlspecialchars($grupo['numero_grupo'] ?? '') ?>" placeholder="Ej: G1">
                    </div>
                    <div class="form-group">
                        <label style="color: #1e40af; font-weight: 800;">Fecha Inicio:</label>
                        <input type="date" name="fecha_inicio" id="fecha_inicio" class="form-control" value="<?= $grupo['fecha_inicio'] ?? '' ?>" style="border-color: #93c5fd;">
                    </div>
                    <div class="form-group">
                        <label style="color: #1e40af; font-weight: 800;">Fecha Fin:</label>
                        <input type="date" name="fecha_fin" id="fecha_fin" class="form-control" value="<?= $grupo['fecha_fin'] ?? '' ?>" style="border-color: #93c5fd;">
                    </div>

                    <?php
                    require_once 'includes/FechaHitoHelper.php';
                    $fecha_25_mostrar = $grupo['fecha_25'] ?? '';
                    $fecha_50_mostrar = $grupo['fecha_1_2_curso'] ?? '';
                    if (!empty($grupo['fecha_inicio']) && !empty($grupo['fecha_fin'])) {
                        $fecha_25_mostrar = FechaHitoHelper::resolverFecha25Efectiva($pdo, (int)$id, $grupo['fecha_inicio'], $grupo['fecha_fin'], $fecha_25_mostrar) ?? $fecha_25_mostrar;
                        $fecha_50_mostrar = FechaHitoHelper::resolverFecha50Efectiva($pdo, (int)$id, $grupo['fecha_inicio'], $grupo['fecha_fin'], $fecha_50_mostrar) ?? $fecha_50_mostrar;
                    }
                    ?>
                    <div class="form-group">
                        <label>Fecha 25%:</label>
                        <input type="date" name="fecha_25" id="fecha_25" class="form-control" value="<?= htmlspecialchars($fecha_25_mostrar) ?>">
                    </div>
                    <div class="form-group">
                        <label>Plazo S10:</label>
                        <input type="date" name="plazo_s10" id="plazo_s10" class="form-control" value="<?= $grupo['plazo_s10'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Modificación S10:</label>
                        <input type="date" name="modificacion_s10" id="modificacion_s10" class="form-control" value="<?= $grupo['modificacion_s10'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Plazo S20:</label>
                        <input type="date" name="plazo_s20" id="plazo_s20" class="form-control" value="<?= $grupo['plazo_s20'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Modificación S20:</label>
                        <input type="date" name="modificacion_s20" id="modificacion_s20" class="form-control" value="<?= $grupo['modificacion_s20'] ?? '' ?>">
                    </div>

                    <div class="form-group">
                        <label>Fecha 1/2 curso:</label>
                        <input type="date" name="fecha_1_2_curso" id="fecha_1_2_curso" class="form-control" value="<?= htmlspecialchars($fecha_50_mostrar) ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha 7 días fin:</label>
                        <input type="date" name="fecha_7_dias_fin" id="fecha_7_dias_fin" class="form-control" value="<?= $grupo['fecha_7_dias_fin'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha 3 días fin:</label>
                        <input type="date" name="fecha_3_dias_fin" id="fecha_3_dias_fin" class="form-control" value="<?= $grupo['fecha_3_dias_fin'] ?? '' ?>">
                    </div>
                </div>

                <!-- SECTION 4: SESIONES E HITOS -->
                <div class="form-section-title">Sesiones e Hitos de Seguimiento</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nº Total Sesiones:</label>
                        <input type="number" name="total_sesiones" class="form-control" value="<?= htmlspecialchars($grupo['total_sesiones'] ?? '0') ?>">
                    </div>
                    <div class="form-group">
                        <label>Hito 15%:</label>
                        <input type="text" name="sesion_15" class="form-control" value="<?= htmlspecialchars($grupo['sesion_15'] ?? '') ?>" placeholder="Ej: sesión 3 - 23/07/2025">
                    </div>
                    <div class="form-group">
                        <label>Hito 25%:</label>
                        <input type="text" name="sesion_25" class="form-control" value="<?= htmlspecialchars($grupo['sesion_25'] ?? '') ?>" placeholder="Ej: sesión 6 - 29/07/2025">
                    </div>
                    <div class="form-group">
                        <label>Sesión Anterior:</label>
                        <input type="date" name="sesion_anterior" class="form-control" value="<?= $grupo['sesion_anterior'] ?? '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Sesión del 50%:</label>
                        <input type="text" name="sesion_50" class="form-control" value="<?= htmlspecialchars($grupo['sesion_50'] ?? '') ?>" placeholder="Ej: sesión 12 - 03/09/2025">
                    </div>
                </div>

                <!-- SECTION 4B: CREDENCIALES DE INSPECTOR (FUNDAE / SEPE) -->
                <div class="form-section-title" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <span>Credenciales de Inspector (FUNDAE / SEPE)</span>
                    <?php if ($id): ?>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= $id ?>" target="_blank" style="background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 5px 12px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; text-decoration: none;">👁️ Ver Documento FUNDAE</a>
                        <a href="pdf_acceso_inspector_fundae.php?grupo_id=<?= $id ?>&download=1" style="background: #006ce4; color: #ffffff; border: none; padding: 5px 12px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; text-decoration: none;">⬇️ Descargar PDF FUNDAE</a>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="form-grid">
                    <div class="form-group col-span-2">
                        <label>Usuario Inspector (Gestor):</label>
                        <input type="text" name="usuario_gestor" id="usuario_gestor_input" class="form-control" value="<?= htmlspecialchars($grupo['usuario_gestor'] ?? '') ?>" placeholder="Se genera automáticamente al guardar si está vacío">
                    </div>
                    <div class="form-group col-span-2">
                        <label>Contraseña Inspector (Gestor):</label>
                        <input type="text" name="contrasena_gestor" id="contrasena_gestor_input" class="form-control" value="<?= htmlspecialchars($grupo['contrasena_gestor'] ?? '') ?>" placeholder="Se genera automáticamente al guardar si está vacía">
                    </div>
                </div>
                <p style="margin: 6px 0 18px; font-size: 0.78rem; color: #64748b;">
                    💡 Al crear o guardar el grupo, si estos campos están vacíos se generan automáticamente un usuario y contraseña seguros para el inspector y se dan de alta en Moodle.
                </p>

                <!-- SECTION 5: EQUIPO DOCENTE Y TÉCNICO -->
                <div class="form-section-title">Equipo Docente y Técnico</div>
                <div class="form-grid">
                    <div class="form-group col-span-2">
                        <label>Tutor / Docente Principal:</label>
                        <select name="tutor_id" class="form-control">
                            <option value="">Seleccione tutor...</option>
                            <?php foreach ($tutores as $t): ?>
                                <option value="<?= $t['id'] ?>" <?= ($grupo['tutor_id'] ?? '') == $t['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group col-span-2">
                        <div style="margin-top: 25px;">
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="mostrar_tutor" value="1" <?= ($grupo['mostrar_tutor'] ?? 1) ? 'checked' : '' ?>>
                                Mostrar tutor en plataforma
                            </label>
                        </div>
                    </div>
                </div>

                <?php if ($id):
                    $tutorConnInfo = [
                        'nombre' => '',
                        'connected' => false,
                        'moodle_ok' => false,
                        'found_in_moodle' => false,
                        'first_access' => null,
                        'last_access' => null,
                        'sessions_count' => 0,
                        'total_seconds' => 0,
                        'course_moodle_id' => 0,
                        'moodle_uid' => 0,
                    ];
                    try {
                        $stTInfo = $pdo->prepare("
                            SELECT COALESCE(NULLIF(af.id_plataforma, 0), NULLIF(c.moodle_id, 0), NULLIF(g.codigo_plat, 0), 0) as cmid,
                                   u1.nombre as g_nom, u1.apellidos as g_ape, u1.email as g_email, u1.username as g_user,
                                   u2.nombre as af_nom, u2.apellidos as af_ape, u2.email as af_email, u2.username as af_user,
                                   af.email_tutor_gestion
                            FROM grupos g
                            JOIN acciones_formativas af ON g.accion_id = af.id
                            LEFT JOIN cursos c ON af.curso_id = c.id
                            LEFT JOIN usuarios u1 ON g.tutor_id = u1.id
                            LEFT JOIN usuarios u2 ON af.tutor1_id = u2.id
                            WHERE g.id = ? LIMIT 1
                        ");
                        $stTInfo->execute([$id]);
                        $ti = $stTInfo->fetch(PDO::FETCH_ASSOC);
                        if ($ti) {
                            $tutorConnInfo['course_moodle_id'] = (int)$ti['cmid'];
                            $tNom = trim(($ti['g_nom'] ?? '') . ' ' . ($ti['g_ape'] ?? ''));
                            if ($tNom === '') $tNom = trim(($ti['af_nom'] ?? '') . ' ' . ($ti['af_ape'] ?? ''));
                            $tutorConnInfo['nombre'] = $tNom;

                            $tEmails = array_values(array_filter(array_unique([trim((string)($ti['g_email'] ?? '')), trim((string)($ti['af_email'] ?? '')), trim((string)($ti['email_tutor_gestion'] ?? ''))])));
                            $tUsers = array_values(array_filter(array_unique([trim((string)($ti['g_user'] ?? '')), trim((string)($ti['af_user'] ?? ''))])));

                            if ($tutorConnInfo['course_moodle_id'] > 0 && (!empty($tEmails) || !empty($tUsers) || $tNom !== '')) {
                                require_once 'includes/moodle_db.php';
                                $mdbT = new MoodleDB();
                                if ($mdbT->isConnected()) {
                                    $tutorConnInfo['moodle_ok'] = true;
                                    $mpdoT = $mdbT->getPDO();
                                    $prefT = $mdbT->getTablePrefix();
                                    $mUidT = 0;
                                    foreach ($tEmails as $em) {
                                        $stM = $mpdoT->prepare("SELECT id FROM {$prefT}user WHERE LOWER(email) = LOWER(?) AND deleted = 0 ORDER BY id ASC LIMIT 1");
                                        $stM->execute([$em]);
                                        if ($fid = (int)$stM->fetchColumn()) { $mUidT = $fid; break; }
                                    }
                                    if (!$mUidT) {
                                        foreach ($tUsers as $un) {
                                            $stM = $mpdoT->prepare("SELECT id FROM {$prefT}user WHERE LOWER(username) = LOWER(?) AND deleted = 0 ORDER BY id ASC LIMIT 1");
                                            $stM->execute([$un]);
                                            if ($fid = (int)$stM->fetchColumn()) { $mUidT = $fid; break; }
                                        }
                                    }
                                    if (!$mUidT && $tNom !== '') {
                                        $parts = preg_split('/\s+/', $tNom);
                                        $likeN = count($parts) >= 2 ? ('%' . $parts[0] . '%' . $parts[1] . '%') : ('%' . $tNom . '%');
                                        $stM = $mpdoT->prepare("SELECT id FROM {$prefT}user WHERE deleted = 0 AND LOWER(CONCAT(firstname, ' ', lastname)) LIKE LOWER(?) ORDER BY id ASC LIMIT 1");
                                        $stM->execute([$likeN]);
                                        $mUidT = (int)$stM->fetchColumn();
                                    }
                                    if ($mUidT > 0) {
                                        $tutorConnInfo['found_in_moodle'] = true;
                                        $tutorConnInfo['moodle_uid'] = $mUidT;
                                        $tEvData = $mdbT->fetchCourseEventsAndScormTime($tutorConnInfo['course_moodle_id'], [$mUidT]);
                                        $evtsT = $tEvData['events'][$mUidT] ?? [];
                                        if (!empty($evtsT)) {
                                            $calcT = MoodleDB::calculateSessionsFromEvents($evtsT, 0, 0);
                                            $tutorConnInfo['connected'] = true;
                                            $tutorConnInfo['first_access'] = min($evtsT);
                                            $tutorConnInfo['last_access'] = max($evtsT);
                                            $tutorConnInfo['sessions_count'] = count($calcT['sessions']);
                                            $tutorConnInfo['total_seconds'] = (int)$calcT['total_seconds'];
                                        }
                                    }
                                }
                            }
                        }
                    } catch (Throwable $eTutorConn) {}
                    $tHours = floor($tutorConnInfo['total_seconds'] / 3600);
                    $tMins = floor(($tutorConnInfo['total_seconds'] % 3600) / 60);
                ?>
                <div style="background: #f8fafc; border: 1px solid #cbd5e1; border-left: 4px solid <?= $tutorConnInfo['connected'] ? '#10b981' : '#f59e0b' ?>; border-radius: 10px; padding: 14px 16px; margin: 12px 0 20px 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px;">
                        <div style="font-weight: 800; color: #0f172a; font-size: 0.9rem;">
                            👨‍🏫 Conexión del Tutor en el Aula Virtual (Moodle)
                            <?php if ($tutorConnInfo['nombre'] !== ''): ?>
                                <span style="color: #1d4ed8; font-weight: 700;">— <?= htmlspecialchars($tutorConnInfo['nombre']) ?></span>
                            <?php endif; ?>
                        </div>
                        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                            <a href="pdf_logs_moodle.php?grupo_id=<?= (int)$id ?>&tutor=1" target="_blank" style="padding: 6px 12px; border-radius: 7px; background: #4f46e5; color: #fff; font-size: 0.78rem; font-weight: 700; text-decoration: none;">
                                📄 Logs Tutor (PDF)
                            </a>
                            <a href="informe_conexion_grupo.php?grupo_id=<?= (int)$id ?>" style="padding: 6px 12px; border-radius: 7px; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-size: 0.78rem; font-weight: 700; text-decoration: none;">
                                📊 Informe de Conexión
                            </a>
                            <a href="moodle_informes.php?grupo_id=<?= (int)$id ?>" style="padding: 6px 12px; border-radius: 7px; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; font-size: 0.78rem; font-weight: 700; text-decoration: none;">
                                📋 Informes Moodle
                            </a>
                        </div>
                    </div>
                    <?php if ($tutorConnInfo['connected']): ?>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; font-size: 0.82rem;">
                            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Estado</div>
                                <div style="color: #059669; font-weight: 800;">● Conectado</div>
                            </div>
                            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Primer Acceso</div>
                                <div style="color: #0f172a; font-weight: 700;"><?= date('d/m/Y H:i', $tutorConnInfo['first_access']) ?></div>
                            </div>
                            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Último Acceso</div>
                                <div style="color: #0f172a; font-weight: 700;"><?= date('d/m/Y H:i', $tutorConnInfo['last_access']) ?></div>
                            </div>
                            <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px;">
                                <div style="font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Sesiones / Tiempo</div>
                                <div style="color: #1d4ed8; font-weight: 800;"><?= $tutorConnInfo['sessions_count'] ?> ses. · <?= $tHours ?>h <?= $tMins ?>m</div>
                            </div>
                        </div>
                    <?php elseif ($tutorConnInfo['nombre'] === ''): ?>
                        <div style="font-size: 0.82rem; color: #64748b;">Asigna un tutor principal arriba y guarda el grupo para ver su conexión en Moodle.</div>
                    <?php elseif ($tutorConnInfo['course_moodle_id'] <= 0): ?>
                        <div style="font-size: 0.82rem; color: #b45309;">Este grupo/acción formativa no tiene curso de Moodle vinculado todavía.</div>
                    <?php elseif (!$tutorConnInfo['moodle_ok']): ?>
                        <div style="font-size: 0.82rem; color: #b45309;">No se pudo conectar con la base de datos de Moodle en este momento.</div>
                    <?php elseif (!$tutorConnInfo['found_in_moodle']): ?>
                        <div style="font-size: 0.82rem; color: #b45309;">No se encontró al tutor en Moodle por su email/nombre. Comprueba que coincida con su usuario del Aula Virtual.</div>
                    <?php else: ?>
                        <div style="font-size: 0.82rem; color: #b45309; font-weight: 600;">○ Sin accesos registrados todavía en este curso de Moodle.</div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- SECTION 6: MODULACIÓN Y HORARIOS -->
                <div class="form-section-title">Modulación y Horarios de Impartición</div>
                <div class="form-grid">
                    <div class="form-group col-span-2">
                        <label>Modulación (Días de clase):</label>
                        <input type="text" name="modulacion" class="form-control" value="<?= htmlspecialchars($grupo['modulacion'] ?? 'Lunes a Viernes') ?>" placeholder="Ej: Lunes a Viernes">
                    </div>
                    <div class="form-group col-span-2">
                        <label>Horario General (Formato: hh:mm):</label>
                        <div class="inline-inputs">
                            <span>desde</span>
                            <input type="text" name="horario_desde" class="form-control" value="<?= htmlspecialchars($grupo['horario_desde'] ?? '') ?>" placeholder="09:00">
                            <span>hasta</span>
                            <input type="text" name="horario_hasta" class="form-control" value="<?= htmlspecialchars($grupo['horario_hasta'] ?? '') ?>" placeholder="10:00">
                            <span>y desde</span>
                            <input type="text" name="horario_desde_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_desde_2'] ?? '') ?>" placeholder="00:00">
                            <span>hasta</span>
                            <input type="text" name="horario_hasta_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_hasta_2'] ?? '') ?>" placeholder="00:00">
                        </div>
                    </div>

                    <div class="form-group col-span-4">
                        <label>Horarios por Modalidad Específica</label>
                        <div style="display: flex; flex-direction: column; gap: 10px; margin-top: 5px;">
                            <div class="inline-inputs">
                                <span style="width: 140px; font-weight: 600; color: #475569;">Horario Presencial:</span>
                                <span>desde</span>
                                <input type="text" name="horario_presencial_desde" class="form-control" value="<?= htmlspecialchars($grupo['horario_presencial_desde'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_presencial_hasta" class="form-control" value="<?= htmlspecialchars($grupo['horario_presencial_hasta'] ?? '') ?>" placeholder="00:00">
                                <span>y desde</span>
                                <input type="text" name="horario_presencial_desde_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_presencial_desde_2'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_presencial_hasta_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_presencial_hasta_2'] ?? '') ?>" placeholder="00:00">
                            </div>
                            <div class="inline-inputs">
                                <span style="width: 140px; font-weight: 600; color: #475569;">Horario Distancia:</span>
                                <span>desde</span>
                                <input type="text" name="horario_distancia_desde" class="form-control" value="<?= htmlspecialchars($grupo['horario_distancia_desde'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_distancia_hasta" class="form-control" value="<?= htmlspecialchars($grupo['horario_distancia_hasta'] ?? '') ?>" placeholder="00:00">
                                <span>y desde</span>
                                <input type="text" name="horario_distancia_desde_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_distancia_desde_2'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_distancia_hasta_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_distancia_hasta_2'] ?? '') ?>" placeholder="00:00">
                            </div>
                            <div class="inline-inputs">
                                <span style="width: 140px; font-weight: 600; color: #0f766e;">Horario Teleformación:</span>
                                <span>desde</span>
                                <input type="text" name="horario_telef_desde" class="form-control" value="<?= htmlspecialchars($grupo['horario_telef_desde'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_telef_hasta" class="form-control" value="<?= htmlspecialchars($grupo['horario_telef_hasta'] ?? '') ?>" placeholder="00:00">
                                <span>y desde</span>
                                <input type="text" name="horario_telef_desde_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_telef_desde_2'] ?? '') ?>" placeholder="00:00">
                                <span>hasta</span>
                                <input type="text" name="horario_telef_hasta_2" class="form-control" value="<?= htmlspecialchars($grupo['horario_telef_hasta_2'] ?? '') ?>" placeholder="00:00">
                            </div>
                        </div>
                    </div>

                    <div class="form-group col-span-4">
                        <label>Días de Impartición:</label>
                        <div class="checkbox-row">
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_lunes" value="1" <?= ($grupo['dias_lunes'] ?? 1) ? 'checked' : '' ?>> Lunes
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_martes" value="1" <?= ($grupo['dias_martes'] ?? 1) ? 'checked' : '' ?>> Martes
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_miercoles" value="1" <?= ($grupo['dias_miercoles'] ?? 1) ? 'checked' : '' ?>> Miércoles
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_jueves" value="1" <?= ($grupo['dias_jueves'] ?? 1) ? 'checked' : '' ?>> Jueves
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_viernes" value="1" <?= ($grupo['dias_viernes'] ?? 1) ? 'checked' : '' ?>> Viernes
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_sabado" value="1" <?= ($grupo['dias_sabado'] ?? 0) ? 'checked' : '' ?>> Sábado
                            </label>
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="dias_domingo" value="1" <?= ($grupo['dias_domingo'] ?? 0) ? 'checked' : '' ?>> Domingo
                            </label>
                        </div>
                    </div>

                    <div class="form-group col-span-4">
                        <label>Información del Horario (Texto libre):</label>
                        <input type="text" name="horario_info" class="form-control" value="<?= htmlspecialchars($grupo['horario_info'] ?? '09:00 a 10:00 h') ?>" placeholder="Ej: 09:00 a 10:00 h">
                    </div>
                </div>

                <!-- SECTION 6B: PROGRAMACIÓN DE CALENDARIO DEL GRUPO -->
                <?php
                    $cal_prog_h = floor(($cal_resumen['minutos'] ?? 0) / 60);
                    $cal_prog_m = ($cal_resumen['minutos'] ?? 0) % 60;
                    $cal_h_def = '09';
                    $cal_m_def = '00';
                    if (!empty($grupo['horario_desde']) && strpos($grupo['horario_desde'], ':') !== false) {
                        [$tmpH, $tmpM] = explode(':', $grupo['horario_desde']);
                        $cal_h_def = (string)(int)$tmpH;
                        $cal_m_def = (string)(int)$tmpM;
                    }
                ?>
                <div class="form-section-title" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <span>📅 Programación de Calendario y Sesiones</span>
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <?php if ($id): ?>
                            <span style="font-size: 0.78rem; font-weight: 700; padding: 4px 10px; border-radius: 999px; <?= $cal_resumen['dias'] > 0 ? 'background:#ecfdf5; color:#047857; border:1px solid #a7f3d0;' : 'background:#fef2f2; color:#b91c1c; border:1px solid #fecaca;' ?>">
                                <?= $cal_resumen['dias'] > 0 ? "Programado: {$cal_prog_h}h {$cal_prog_m}m / {$cal_resumen['dias']} días ({$cal_resumen['sesiones']} ses.)" : 'Sin calendario programado aún' ?>
                            </span>
                            <a href="programar_calendario.php?grupo_id=<?= (int)$id ?>" style="background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 5px 11px; border-radius: 7px; font-size: 0.78rem; font-weight: 700; text-decoration: none;">🗓️ Ver / Editar sesiones</a>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="background: rgba(37, 99, 235, 0.035); border: 1px solid rgba(37, 99, 235, 0.16); border-radius: 14px; padding: 16px 18px; margin-bottom: 18px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px;">
                        <label class="checkbox-custom-label" style="font-weight: 700; color: #1e40af; font-size: 0.9rem;">
                            <input type="checkbox" name="cal_programar_auto" id="cal_programar_auto" value="1">
                            Programar / generar sesiones de calendario automáticamente al guardar este grupo
                        </label>
                        <span style="font-size: 0.76rem; color: #64748b;">Usa la Fecha Inicio, Fecha Fin y Días de Impartición configurados arriba</span>
                    </div>

                    <div class="form-grid" id="calProgramarFields">
                        <div class="form-group">
                            <label>Modalidad de Sesiones:</label>
                            <select name="cal_modalidad_sesion" id="cal_modalidad_sesion" class="form-control">
                                <option value="Presencial" <?= (MixtaHelper::normalizarModalidad($modalidad_actual ?? '') === 'Presencial') ? 'selected' : '' ?>>🏫 Presencial</option>
                                <option value="Teleformación" <?= (MixtaHelper::normalizarModalidad($modalidad_actual ?? '') !== 'Presencial') ? 'selected' : '' ?>>💻 Teleformación</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Tipo de Programa:</label>
                            <select name="cal_tipo_programa" class="form-control">
                                <option value="Contratos programa" selected>Contratos programa</option>
                                <option value="Bonificados">Bonificados</option>
                                <option value="Privados">Privados</option>
                                <option value="FIP">FIP</option>
                                <option value="Otros">Otros</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Aula:</label>
                            <select name="cal_aula" class="form-control">
                                <option value="Aula Virtual">Aula Virtual</option>
                                <option value="Aula 1">Aula 1</option>
                                <option value="Aula 2">Aula 2</option>
                                <option value="Aula 3">Aula 3</option>
                                <option value="Aula 4">Aula 4</option>
                                <option value="Aula Informática">Aula Informática</option>
                                <option value="Sala Polivalente">Sala Polivalente</option>
                                <option value="">Sin aula</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Repetir cada:</label>
                            <select name="cal_repetir_cada" id="cal_repetir_cada" class="form-control">
                                <option value="seleccionados">Días seleccionados (L–D)</option>
                                <option value="lv">Lunes a Viernes</option>
                                <option value="todos">Todos los días (L–D)</option>
                                <option value="finde">Fines de semana (S–D)</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Hora comienzo (0-23):</label>
                            <input type="number" name="cal_hora_comienzo" id="cal_hora_comienzo" min="0" max="23" class="form-control" value="<?= htmlspecialchars($cal_h_def) ?>">
                        </div>
                        <div class="form-group">
                            <label>Minuto comienzo (0-59):</label>
                            <input type="number" name="cal_minuto_comienzo" id="cal_minuto_comienzo" min="0" max="59" class="form-control" value="<?= htmlspecialchars($cal_m_def) ?>">
                        </div>
                        <div class="form-group">
                            <label>Duración (Horas):</label>
                            <input type="number" name="cal_duracion_horas" id="cal_duracion_horas" min="0" max="15" class="form-control" value="1">
                        </div>
                        <div class="form-group">
                            <label>Duración (Minutos):</label>
                            <input type="number" name="cal_duracion_minutos" id="cal_duracion_minutos" min="0" max="59" class="form-control" value="30">
                        </div>

                        <div class="form-group col-span-2" style="justify-content: center;">
                            <div style="display: flex; flex-wrap: wrap; gap: 14px;">
                                <label class="checkbox-custom-label">
                                    <input type="checkbox" name="cal_publicar" value="1" checked> Publicar
                                </label>
                                <label class="checkbox-custom-label">
                                    <input type="checkbox" name="cal_sustituir" value="1" checked> Sustituir programación previa de esta modalidad
                                </label>
                                <label class="checkbox-custom-label">
                                    <input type="checkbox" name="cal_saltar_festivos" id="cal_saltar_festivos" value="1" checked> Omitir festivos
                                </label>
                            </div>
                        </div>
                        <div class="form-group col-span-2">
                            <div style="display: flex; align-items: center; justify-content: space-around; gap: 10px; background: var(--v2-surface, #ffffff); border: 1px solid rgba(37, 99, 235, 0.22); border-radius: 10px; padding: 8px 12px;">
                                <div style="text-align: center;">
                                    <div style="font-size: 0.68rem; text-transform: uppercase; font-weight: 700; color: #64748b;">Horario</div>
                                    <div id="fgCalPrevHorario" style="font-size: 0.92rem; font-weight: 800; color: #1d4ed8;">09:00 – 10:30</div>
                                </div>
                                <div style="text-align: center;">
                                    <div style="font-size: 0.68rem; text-transform: uppercase; font-weight: 700; color: #64748b;">Días</div>
                                    <div id="fgCalPrevDias" style="font-size: 0.92rem; font-weight: 800; color: #1d4ed8;">0 días</div>
                                </div>
                                <div style="text-align: center;">
                                    <div style="font-size: 0.68rem; text-transform: uppercase; font-weight: 700; color: #64748b;">Horas prog.</div>
                                    <div id="fgCalPrevHoras" style="font-size: 0.92rem; font-weight: 800; color: #047857;">0h 00m</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SECTION 7: COMUNICACIÓN Y PLANIFICACIÓN HORARIA -->
                <div class="form-section-title">Horas y Comunicaciones</div>
                <div class="form-grid">
                    <div class="form-group" style="justify-content: center;">
                        <label class="checkbox-custom-label">
                            <input type="checkbox" name="comunicado" value="1" <?= ($grupo['comunicado'] ?? 1) ? 'checked' : '' ?>>
                            Comunicado (Inicio)
                        </label>
                    </div>
                    <div class="form-group">
                        <label>Fecha comunicación (Inicio):</label>
                        <input type="date" name="fecha_comunicacion" class="form-control" value="<?= htmlspecialchars(($grupo['fecha_comunicacion'] ?? '') !== '0000-00-00' ? ($grupo['fecha_comunicacion'] ?? '') : '') ?>">
                    </div>
                    <div class="form-group" style="justify-content: center;">
                        <label class="checkbox-custom-label">
                            <input type="checkbox" name="comunicado_participantes" value="1" <?= !empty($grupo['comunicado_participantes']) ? 'checked' : '' ?>>
                            Comunicación participantes
                        </label>
                    </div>
                    <div class="form-group">
                        <label>Fecha com. participantes:</label>
                        <input type="date" name="fecha_comunicacion_participantes" class="form-control" value="<?= htmlspecialchars(($grupo['fecha_comunicacion_participantes'] ?? '') !== '0000-00-00' ? ($grupo['fecha_comunicacion_participantes'] ?? '') : '') ?>">
                    </div>
                    <?php
                    $af_duracion_default = (!empty($accion['duracion']) && (float)$accion['duracion'] > 0) ? (int)$accion['duracion'] : '';
                    $horas_af_val = (!empty($grupo['horas_af']) && (int)$grupo['horas_af'] > 0) ? (int)$grupo['horas_af'] : $af_duracion_default;
                    $horas_tut_val = (isset($grupo['horas_tutorias_programadas']) && $grupo['horas_tutorias_programadas'] !== '' && $grupo['horas_tutorias_programadas'] !== null)
                        ? $grupo['horas_tutorias_programadas']
                        : ($af_duracion_default !== '' ? number_format((float)$af_duracion_default, 2, '.', '') : '0.00');
                    ?>
                    <div class="form-group col-span-2">
                        <label>Horas de tutorías programadas:</label>
                        <input type="number" step="0.01" name="horas_tutorias_programadas" id="grupo_horas_tutorias_input" class="form-control" value="<?= htmlspecialchars((string)$horas_tut_val) ?>">
                    </div>
                    <div class="form-group col-span-2">
                        <label>Horas A.F.:</label>
                        <input type="number" name="horas_af" id="grupo_horas_af_input" step="0.5" min="0" class="form-control" value="<?= htmlspecialchars((string)$horas_af_val) ?>" placeholder="Horas de la AF">
                    </div>
                    <?php
                    $grpMixtaObj = MixtaHelper::getHorasObjetivo($grupo ?? [], $af_actual ?? null);
                    $grpHpVal = isset($grupo['horas_presenciales']) && $grupo['horas_presenciales'] !== null && $grupo['horas_presenciales'] !== '' ? $grupo['horas_presenciales'] : $grpMixtaObj['presenciales'];
                    $grpHtVal = isset($grupo['horas_teleformacion']) && $grupo['horas_teleformacion'] !== null && $grupo['horas_teleformacion'] !== '' ? $grupo['horas_teleformacion'] : $grpMixtaObj['teleformacion'];
                    ?>
                    <div id="grupo_mixta_horas_wrap" class="form-group col-span-4" style="<?= MixtaHelper::esMixta($modalidad_actual ?? '') ? '' : 'display:none;' ?> background:#f0f9ff; border:1px solid #bae6fd; border-radius:10px; padding:12px 14px;">
                        <div style="display:grid; grid-template-columns: 1fr 1fr 2fr; gap:12px; align-items:end;">
                            <div>
                                <label style="color:#0369a1; font-weight:700;">Horas Presenciales (P):</label>
                                <input type="number" name="horas_presenciales" id="grupo_horas_p_input" step="0.5" min="0" class="form-control" value="<?= htmlspecialchars((string)$grpHpVal) ?>">
                            </div>
                            <div>
                                <label style="color:#0f766e; font-weight:700;">Horas Teleformación (T):</label>
                                <input type="number" name="horas_teleformacion" id="grupo_horas_t_input" step="0.5" min="0" class="form-control" value="<?= htmlspecialchars((string)$grpHtVal) ?>">
                            </div>
                            <div id="grupo_mixta_aviso" style="font-size:0.82rem; font-weight:600;"></div>
                        </div>
                    </div>
                    <script>
                    (function(){
                        const mod = document.getElementById('grupo_modalidad_select');
                        const wrap = document.getElementById('grupo_mixta_horas_wrap');
                        const tot = document.getElementById('grupo_horas_af_input');
                        const hp = document.getElementById('grupo_horas_p_input');
                        const ht = document.getElementById('grupo_horas_t_input');
                        const av = document.getElementById('grupo_mixta_aviso');
                        function upd(){
                            if (!mod || !wrap) return;
                            const isM = mod.value === 'Mixta';
                            wrap.style.display = isM ? 'block' : 'none';
                            if (isM && av) {
                                const d = parseFloat(tot?.value)||0, p = parseFloat(hp?.value)||0, t = parseFloat(ht?.value)||0;
                                const s = Math.round((p+t)*100)/100;
                                av.innerHTML = Math.abs(s - d) > 0.01
                                    ? `<span style="color:#b45309;">⚠ P+T = ${s}h (Horas AF: ${d}h). Puedes guardar igualmente.</span>`
                                    : `<span style="color:#047857;">✓ Cuadra con las ${d}h totales del grupo.</span>`;
                            }
                        }
                        if (mod) {
                            mod.addEventListener('change', upd);
                            [tot, hp, ht].forEach(el => el && el.addEventListener('input', upd));
                            upd();
                        }
                    })();
                    </script>
                </div>

                <!-- SECTION 8: UBICACIÓN Y CONTROL -->
                <div class="form-section-title">Ubicación y Centro de Impartición</div>
                <div class="form-grid">
                    <div class="form-group col-span-2">
                        <label>Centro:</label>
                        <select name="centro_id" class="form-control">
                            <option value="">Seleccione centro...</option>
                            <?php foreach ($centros as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= ($grupo['centro_id'] ?? '') == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Provincia:</label>
                        <input type="text" name="provincia" class="form-control" value="<?= htmlspecialchars($grupo['provincia'] ?? 'GRANADA') ?>">
                    </div>
                    <div class="form-group">
                        <label>Sede:</label>
                        <input type="text" name="sede" class="form-control" value="<?= htmlspecialchars($grupo['sede'] ?? '') ?>" placeholder="Ej: Marsdigital S.L (Granada)">
                    </div>

                    <div class="form-group">
                        <div style="margin-top: 15px;">
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="no_certificar" value="1" <?= ($grupo['no_certificar'] ?? 0) ? 'checked' : '' ?>>
                                No certificar
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <div style="margin-top: 15px;">
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="objeto_control" value="1" <?= ($grupo['objeto_control'] ?? 0) ? 'checked' : '' ?>>
                                Objeto de control
                            </label>
                        </div>
                    </div>
                </div>

                <!-- SECTION 9: COSTES Y SEGUIMIENTO -->
                <div class="form-section-title">Costes y Encuestas</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Coste/Hora Aula:</label>
                        <input type="number" step="0.01" name="coste_hora_aula" class="form-control" value="<?= htmlspecialchars($grupo['coste_hora_aula'] ?? '0.00') ?>">
                    </div>
                    <div class="form-group">
                        <label>Coste/Hora Profesor:</label>
                        <input type="number" step="0.01" name="coste_hora_profesor" class="form-control" value="<?= htmlspecialchars($grupo['coste_hora_profesor'] ?? '0.00') ?>">
                    </div>
                    <div class="form-group">
                        <label>Nº Encuestas Finales:</label>
                        <input type="number" name="encuestas_finales" class="form-control" value="<?= htmlspecialchars($grupo['encuestas_finales'] ?? '0') ?>">
                    </div>
                    <div class="form-group">
                        <label>Situación / Estado:</label>
                        <select name="situacion" class="form-control">
                            <?php foreach ($situaciones as $s): ?>
                                <option value="<?= $s ?>" <?= ($grupo['situacion'] ?? '') == $s ? 'selected' : '' ?>><?= $s ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- SECTION 10: CHECKLIST DE DOCUMENTACIÓN -->
                <div class="form-section-title">Documentación y Checklist</div>
                <div class="checkbox-row" style="margin-bottom: 20px;">
                    <label class="checkbox-custom-label">
                        <input type="checkbox" name="doc_ficha_aula" value="1" <?= ($grupo['doc_ficha_aula'] ?? 0) ? 'checked' : '' ?>> Ficha Aula
                    </label>
                    <label class="checkbox-custom-label">
                        <input type="checkbox" name="doc_cv_profesor" value="1" <?= ($grupo['doc_cv_profesor'] ?? 0) ? 'checked' : '' ?>> CV Profesor
                    </label>
                    <label class="checkbox-custom-label">
                        <input type="checkbox" name="doc_contrato_profesor" value="1" <?= ($grupo['doc_contrato_profesor'] ?? 0) ? 'checked' : '' ?>> Contrato Profesor
                    </label>
                    <label class="checkbox-custom-label">
                        <input type="checkbox" name="doc_contrato_aula" value="1" <?= ($grupo['doc_contrato_aula'] ?? 0) ? 'checked' : '' ?>> Contrato Aula
                    </label>
                    <label class="checkbox-custom-label">
                        <input type="checkbox" name="doc_cert_ejecucion" value="1" <?= ($grupo['doc_cert_ejecucion'] ?? 0) ? 'checked' : '' ?>> Cert. Ejecución
                    </label>
                </div>

                <!-- SECTION 11: TEXTOS DE GESTIÓN Y OBSERVACIONES -->
                <div class="form-section-title">Textos de Gestión y Observaciones</div>
                <div class="form-grid">
                    <div class="form-group col-span-4">
                        <label>Material / Descripción:</label>
                        <textarea name="material" class="form-control" rows="3" placeholder="Indique materiales..."><?= htmlspecialchars($grupo['material'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Modificaciones:</label>
                        <textarea name="modificacion_texto" class="form-control" rows="3" placeholder="Indique modificaciones realizadas..."><?= htmlspecialchars($grupo['modificacion_texto'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Motivo de Anulación (en su caso):</label>
                        <textarea name="motivo_anulacion" class="form-control" rows="3" placeholder="Indique el motivo en caso de anular el grupo..."><?= htmlspecialchars($grupo['motivo_anulacion'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Justificación:</label>
                        <textarea name="justificacion" class="form-control" rows="3"><?= htmlspecialchars($grupo['justificacion'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Observaciones:</label>
                        <textarea name="observaciones" class="form-control" rows="4"><?= htmlspecialchars($grupo['observaciones'] ?? "Del 01/08/2025 al 29/08/2025 no hay tutorías por periodo vacacional.\nLos participantes tienen la opción de conectarse a la plataforma las 24 horas del día los 7 días de la semana.") ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Servicio de orientación sociolaboral-FES UGT:</label>
                        <textarea name="orientacion_ugt" class="form-control" rows="3"><?= htmlspecialchars($grupo['orientacion_ugt'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group col-span-4">
                        <label>Notas Internas:</label>
                        <textarea name="notas_internas" class="form-control" rows="3"><?= htmlspecialchars($grupo['notas_internas'] ?? '') ?></textarea>
                    </div>
                </div>

                <!-- SECTION 12: FACTURACIÓN E INSPECCIÓN -->
                <div class="form-section-title">Facturación e Inspección</div>
                <div class="form-grid" style="align-items: center;">
                    <div class="form-group col-span-2">
                        <label>Material didáctico facturado:</label>
                        <div class="radio-group" style="margin-top: 5px;">
                            <label class="radio-custom-label">
                                <input type="radio" name="material_facturado" value="SI" <?= ($grupo['material_facturado'] ?? 'NO') === 'SI' ? 'checked' : '' ?>> SÍ
                            </label>
                            <label class="radio-custom-label">
                                <input type="radio" name="material_facturado" value="NO" <?= ($grupo['material_facturado'] ?? 'NO') === 'NO' ? 'checked' : '' ?>> NO
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <div style="margin-top: 15px;">
                            <label class="checkbox-custom-label">
                                <input type="checkbox" name="inspeccionado" value="1" <?= ($grupo['inspeccionado'] ?? 0) ? 'checked' : '' ?>>
                                Inspeccionado
                            </label>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Fecha de Inspección:</label>
                        <input type="date" name="fecha_inspeccion" class="form-control" value="<?= htmlspecialchars(($grupo['fecha_inspeccion'] ?? '') !== '0000-00-00' ? ($grupo['fecha_inspeccion'] ?? '') : '') ?>">
                    </div>
                </div>

                <div class="footer-actions">
                    <?php if (!$is_comercial): ?>
                    <button type="submit" class="btn-save">Guardar registro</button>
                    <?php endif; ?>
                </div>
            </form>
        </main>
    </div>

    <script>
    (function() {
        function parseDateParts(dateStr) {
            if (!dateStr || typeof dateStr !== 'string') return null;
            const parts = dateStr.trim().split('-');
            if (parts.length !== 3) return null;
            const year = parseInt(parts[0], 10);
            const month = parseInt(parts[1], 10);
            const day = parseInt(parts[2], 10);
            if (isNaN(year) || isNaN(month) || isNaN(day)) return null;
            return new Date(year, month - 1, day);
        }

        function formatDateISO(dateObj) {
            if (!dateObj || isNaN(dateObj.getTime())) return '';
            const year = dateObj.getFullYear();
            const month = String(dateObj.getMonth() + 1).padStart(2, '0');
            const day = String(dateObj.getDate()).padStart(2, '0');
            return `${year}-${month}-${day}`;
        }

        function flashElement(el) {
            if (!el) return;
            el.classList.remove('auto-calculated-flash');
            void el.offsetWidth;
            el.classList.add('auto-calculated-flash');
        }

        // Festivos de calendario_dias + sesiones programadas del grupo para cálculo preciso FUNDAE (25% / 50%)
        <?php
            require_once 'includes/FechaHitoHelper.php';
            $festivosHitoJs = array_keys(FechaHitoHelper::getFestivosSet($pdo, [date('Y') - 1, date('Y'), date('Y') + 1, date('Y') + 2]));
            $sesionesHitoJs = [];
            if (!empty($grupo['id'])) {
                try {
                    $stSesH = $pdo->prepare("SELECT fecha, SUM(COALESCE(NULLIF(duracion_minutos, 0), 60)) as mins FROM calendario_sesiones WHERE grupo_id = ? AND fecha IS NOT NULL GROUP BY fecha ORDER BY fecha ASC");
                    $stSesH->execute([(int)$grupo['id']]);
                    $sesionesHitoJs = $stSesH->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $eSH) {}
            }
        ?>
        const FESTIVOS_HITO_SET = new Set(<?= json_encode($festivosHitoJs) ?>);
        const SESIONES_GRUPO_HITO = <?= json_encode($sesionesHitoJs) ?>;
        const FESTIVOS_NACIONALES_FIJOS = new Set(['01-01', '01-06', '05-01', '08-15', '10-12', '11-01', '12-06', '12-08', '12-25']);

        function esFestivoHito(isoDate) {
            if (FESTIVOS_HITO_SET.has(isoDate)) return true;
            return FESTIVOS_NACIONALES_FIJOS.has(isoDate.slice(5));
        }

        window.recalcularFechasHito = function(manual = false) {
            const inputInicio = document.getElementById('fecha_inicio');
            const inputFin = document.getElementById('fecha_fin');
            const input25 = document.getElementById('fecha_25');
            const inputMitad = document.getElementById('fecha_1_2_curso');
            const input7Dias = document.getElementById('fecha_7_dias_fin');
            const input3Dias = document.getElementById('fecha_3_dias_fin');

            if (!inputInicio || !inputFin) return;

            const valInicio = inputInicio.value;
            const valFin = inputFin.value;

            if (!valInicio || !valFin) {
                if (manual) {
                    alert('Por favor, introduzca tanto la Fecha de Inicio como la Fecha de Fin para calcular los hitos.');
                }
                return;
            }

            const dInicio = parseDateParts(valInicio);
            const dFin = parseDateParts(valFin);

            if (!dInicio || !dFin) return;

            if (dFin.getTime() < dInicio.getTime()) {
                if (manual) {
                    alert('La Fecha de Fin no puede ser anterior a la Fecha de Inicio.');
                }
                return;
            }

            let iso25 = null;
            let iso50 = null;

            // Prioridad 1: Si existen sesiones reales programadas en calendario_sesiones dentro del rango (redondeo floor igual que plataforma antigua)
            const sesEnRango = (SESIONES_GRUPO_HITO || []).filter(s => s.fecha >= valInicio && s.fecha <= valFin);
            if (sesEnRango.length > 0) {
                const nSes = sesEnRango.length;
                const idx25Ses = Math.min(nSes - 1, Math.max(1, Math.floor(nSes * 0.25)) - 1);
                const idx50Ses = Math.min(nSes - 1, Math.max(1, Math.floor(nSes * 0.50)) - 1);
                iso25 = sesEnRango[idx25Ses].fecha;
                iso50 = sesEnRango[idx50Ses].fecha;
            }

            // Prioridad 2: Días lectivos (L-V o días marcados) excluyendo festivos nacionales y vacaciones de calendario_dias (redondeo floor)
            if (!iso25 || !iso50) {
                const lectivos = [];
                const cursor = new Date(dInicio.getTime());
                while (cursor.getTime() <= dFin.getTime()) {
                    const dow = cursor.getDay(); // 0=Dom, 6=Sab
                    const iso = formatDateISO(cursor);
                    if (dow !== 0 && dow !== 6 && !esFestivoHito(iso)) {
                        lectivos.push(iso);
                    }
                    cursor.setDate(cursor.getDate() + 1);
                }

                if (lectivos.length > 0) {
                    const idx25 = Math.min(lectivos.length - 1, Math.max(1, Math.floor(lectivos.length * 0.25)) - 1);
                    const idx50 = Math.min(lectivos.length - 1, Math.max(1, Math.floor(lectivos.length * 0.50)) - 1);
                    if (!iso25) iso25 = lectivos[idx25];
                    if (!iso50) iso50 = lectivos[idx50];
                } else {
                    const diffDays = Math.round((dFin.getTime() - dInicio.getTime()) / (1000 * 60 * 60 * 24));
                    const d25Fallback = new Date(dInicio.getTime());
                    d25Fallback.setDate(d25Fallback.getDate() + Math.floor(diffDays * 0.25));
                    const d50Fallback = new Date(dInicio.getTime());
                    d50Fallback.setDate(d50Fallback.getDate() + Math.floor(diffDays * 0.50));
                    if (!iso25) iso25 = formatDateISO(d25Fallback);
                    if (!iso50) iso50 = formatDateISO(d50Fallback);
                }
            }

            // 3. Fecha 7 días fin (Fecha fin - 7 días)
            const d7 = new Date(dFin.getTime());
            d7.setDate(d7.getDate() - 7);

            // 4. Fecha 3 días fin (Fecha fin - 3 días)
            const d3 = new Date(dFin.getTime());
            d3.setDate(d3.getDate() - 3);

            if (input25 && iso25) {
                input25.value = iso25;
                flashElement(input25);
            }
            if (inputMitad && iso50) {
                inputMitad.value = iso50;
                flashElement(inputMitad);
            }
            if (input7Dias) {
                input7Dias.value = formatDateISO(d7);
                flashElement(input7Dias);
            }
            if (input3Dias) {
                input3Dias.value = formatDateISO(d3);
                flashElement(input3Dias);
            }
        };

        document.addEventListener('DOMContentLoaded', function() {
            const inputInicio = document.getElementById('fecha_inicio');
            const inputFin = document.getElementById('fecha_fin');

            if (inputInicio) {
                inputInicio.addEventListener('change', function() {
                    recalcularFechasHito(false);
                });
                inputInicio.addEventListener('input', function() {
                    if (this.value && this.value.length === 10) {
                        recalcularFechasHito(false);
                    }
                });
            }

            if (inputFin) {
                inputFin.addEventListener('change', function() {
                    recalcularFechasHito(false);
                });
                inputFin.addEventListener('input', function() {
                    if (this.value && this.value.length === 10) {
                        recalcularFechasHito(false);
                    }
                });
            }

            const modSelect = document.getElementById('grupo_modalidad_select');
            const sedeSelect = document.getElementById('grupo_sede_id_select');
            function checkModality() {
                if (!modSelect || !sedeSelect) return;
                const val = modSelect.value;
                if (val === 'Teleformación' || val === 'Teleformacion') {
                    for (let opt of sedeSelect.options) {
                        if (opt.text.trim().toUpperCase() === 'GRANADA') {
                            opt.selected = true;
                            break;
                        }
                    }
                }
            }
            if (modSelect && sedeSelect) {
                modSelect.addEventListener('change', checkModality);
            }

            // --- Filtrado dinámico de Acciones Formativas por Plan y autocompletado ---
            const ACCIONES_CATALOGO = <?= json_encode($acciones_catalogo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const PLANES_CATALOGO = <?= json_encode($planes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const planSelect = document.getElementById('grupo_plan_select');
            const convSelect = document.getElementById('grupo_convocatoria_select');
            const afSelect = document.getElementById('grupo_accion_select');
            const hiddenAccionId = document.getElementById('hidden_accion_id');
            const hiddenCursoId = document.getElementById('hidden_curso_id');
            const numAcInput = document.getElementById('grupo_num_ac_input');
            const horasAfInput = document.getElementById('grupo_horas_af_input');
            const horasTutInput = document.getElementById('grupo_horas_tutorias_input');
            const codigoPlatInput = document.getElementById('grupo_codigo_plat_input');
            const expedienteInput = document.getElementById('grupo_expediente_input');
            const bannerTitulo = document.getElementById('af_banner_titulo');
            const bannerMeta = document.getElementById('af_banner_meta');
            const afCountBadge = document.getElementById('af_plan_count_badge');

            function formatAfLabel(af) {
                const parts = [];
                if (af.num_accion !== '') parts.push('Nº ' + af.num_accion);
                const titulo = af.titulo || af.abreviatura || ('AF #' + af.id);
                if (af.abreviatura && titulo.toLowerCase().indexOf(af.abreviatura.toLowerCase()) === -1) {
                    parts.push(af.abreviatura + ' - ' + titulo);
                } else {
                    parts.push(titulo);
                }
                let text = parts.join(' · ');
                if (af.duracion > 0) text += ' (' + af.duracion + 'h)';
                return text;
            }

            function aplicarDatosAccion(af, flash = true) {
                if (!af) return;
                if (hiddenAccionId) hiddenAccionId.value = af.id || '';
                if (hiddenCursoId) hiddenCursoId.value = af.curso_id || '';

                if (planSelect && af.plan_id && String(planSelect.value) !== String(af.plan_id)) {
                    planSelect.value = String(af.plan_id);
                }
                if (convSelect && af.convocatoria_id) {
                    convSelect.value = String(af.convocatoria_id);
                }
                if (numAcInput && af.num_accion !== '') {
                    numAcInput.value = af.num_accion;
                    if (flash) flashElement(numAcInput);
                }
                if (horasAfInput && af.duracion > 0) {
                    horasAfInput.value = af.duracion;
                    if (flash) flashElement(horasAfInput);
                }
                if (horasTutInput && af.duracion > 0) {
                    horasTutInput.value = Number(af.duracion).toFixed(2);
                    if (flash) flashElement(horasTutInput);
                }
                if (modSelect && af.modalidad) {
                    modSelect.value = af.modalidad;
                    checkModality();
                    if (flash) flashElement(modSelect);
                }
                if (codigoPlatInput && af.codigo_plat) {
                    codigoPlatInput.value = af.codigo_plat;
                    if (flash) flashElement(codigoPlatInput);
                }
                if (expedienteInput && af.expediente) {
                    expedienteInput.value = af.expediente;
                    if (flash) flashElement(expedienteInput);
                }
                if (bannerTitulo) {
                    bannerTitulo.textContent = af.titulo || '---';
                }
                if (bannerMeta) {
                    const metaBits = ['Acción Nº ' + (af.num_accion || '0')];
                    if (af.duracion > 0) metaBits.push(af.duracion + ' horas');
                    if (af.modalidad) metaBits.push(af.modalidad);
                    bannerMeta.textContent = '(' + metaBits.join(' · ') + ')';
                }
            }

            function poblarAccionesPorPlan(planId, preserveAfId) {
                if (!afSelect) return;
                const pid = parseInt(planId, 10) || 0;
                const filtradas = pid > 0
                    ? ACCIONES_CATALOGO.filter(a => a.plan_id === pid)
                    : ACCIONES_CATALOGO;

                afSelect.innerHTML = '';
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = pid > 0
                    ? (filtradas.length ? 'Seleccione acción formativa de este plan...' : 'No hay acciones formativas en este plan')
                    : 'Seleccione acción formativa...';
                afSelect.appendChild(placeholder);

                let foundSelected = false;
                filtradas.forEach(af => {
                    const opt = document.createElement('option');
                    opt.value = String(af.id);
                    opt.textContent = formatAfLabel(af);
                    if (preserveAfId && String(af.id) === String(preserveAfId)) {
                        opt.selected = true;
                        foundSelected = true;
                    }
                    afSelect.appendChild(opt);
                });

                if (afCountBadge) {
                    afCountBadge.textContent = pid > 0
                        ? '(' + filtradas.length + ' ' + (filtradas.length === 1 ? 'acción en este plan' : 'acciones en este plan') + ')'
                        : '(' + filtradas.length + ' acciones)';
                }

                if (!foundSelected && preserveAfId) {
                    if (hiddenAccionId) hiddenAccionId.value = '';
                    if (hiddenCursoId) hiddenCursoId.value = '';
                }
            }

            if (planSelect && afSelect) {
                // Mostrar contador inicial sin perder la selección PHP
                const initialPlanId = parseInt(planSelect.value, 10) || 0;
                const initialCount = initialPlanId > 0
                    ? ACCIONES_CATALOGO.filter(a => a.plan_id === initialPlanId).length
                    : ACCIONES_CATALOGO.length;
                if (afCountBadge) {
                    afCountBadge.textContent = initialPlanId > 0
                        ? '(' + initialCount + ' ' + (initialCount === 1 ? 'acción en este plan' : 'acciones en este plan') + ')'
                        : '(' + initialCount + ' acciones)';
                }

                planSelect.addEventListener('change', function() {
                    const pid = parseInt(this.value, 10) || 0;
                    const planObj = PLANES_CATALOGO.find(p => parseInt(p.id, 10) === pid);
                    if (planObj) {
                        if (convSelect && planObj.convocatoria_id) {
                            convSelect.value = String(planObj.convocatoria_id);
                        }
                        if (expedienteInput) {
                            const exp = planObj.conv_codigo_expediente || planObj.codigo || '';
                            if (exp) {
                                expedienteInput.value = exp;
                                flashElement(expedienteInput);
                            }
                        }
                    }
                    poblarAccionesPorPlan(pid, 0);
                    if (hiddenAccionId) hiddenAccionId.value = '';
                    if (hiddenCursoId) hiddenCursoId.value = '';
                    if (bannerTitulo) bannerTitulo.textContent = '---';
                    if (bannerMeta) bannerMeta.textContent = '(Seleccione una acción formativa del plan)';
                });

                afSelect.addEventListener('change', function() {
                    const aid = parseInt(this.value, 10) || 0;
                    const af = ACCIONES_CATALOGO.find(a => a.id === aid);
                    if (af) {
                        aplicarDatosAccion(af, true);
                    } else {
                        if (hiddenAccionId) hiddenAccionId.value = '';
                        if (hiddenCursoId) hiddenCursoId.value = '';
                    }
                });
            }

            // --- Previsión en vivo del Programador de Calendario integrado ---
            const FG_FESTIVOS = new Set(<?= json_encode(array_values($festivos_cal)) ?>);
            const fgCalH = document.getElementById('cal_hora_comienzo');
            const fgCalM = document.getElementById('cal_minuto_comienzo');
            const fgCalDH = document.getElementById('cal_duracion_horas');
            const fgCalDM = document.getElementById('cal_duracion_minutos');
            const fgCalRep = document.getElementById('cal_repetir_cada');
            const fgCalFest = document.getElementById('cal_saltar_festivos');

            function fgPad2(n) { return String(Math.max(0, parseInt(n, 10) || 0)).padStart(2, '0'); }

            function recalcularCalendarioGrupo() {
                if (!fgCalH || !fgCalM || !fgCalDH || !fgCalDM) return;
                const h = Math.max(0, Math.min(23, parseInt(fgCalH.value, 10) || 0));
                const m = Math.max(0, Math.min(59, parseInt(fgCalM.value, 10) || 0));
                const dh = Math.max(0, parseInt(fgCalDH.value, 10) || 0);
                const dm = Math.max(0, parseInt(fgCalDM.value, 10) || 0);
                const durMin = (dh * 60) + dm;
                const endMin = (h * 60 + m + durMin) % 1440;

                const elH = document.getElementById('fgCalPrevHorario');
                const elD = document.getElementById('fgCalPrevDias');
                const elT = document.getElementById('fgCalPrevHoras');
                if (elH) elH.textContent = `${fgPad2(h)}:${fgPad2(m)} – ${fgPad2(Math.floor(endMin / 60))}:${fgPad2(endMin % 60)}`;

                const iniVal = inputInicio ? inputInicio.value : '';
                const finVal = inputFin ? inputFin.value : '';
                if (!iniVal || !finVal || finVal < iniVal || durMin <= 0) {
                    if (elD) elD.textContent = '0 días';
                    if (elT) elT.textContent = '0h 00m';
                    return;
                }

                const mode = fgCalRep ? fgCalRep.value : 'seleccionados';
                const activeDays = new Set();
                if (mode === 'todos') { [1,2,3,4,5,6,7].forEach(d => activeDays.add(d)); }
                else if (mode === 'lv') { [1,2,3,4,5].forEach(d => activeDays.add(d)); }
                else if (mode === 'finde') { [6,7].forEach(d => activeDays.add(d)); }
                else {
                    const dayNames = ['', 'dias_lunes', 'dias_martes', 'dias_miercoles', 'dias_jueves', 'dias_viernes', 'dias_sabado', 'dias_domingo'];
                    for (let d = 1; d <= 7; d++) {
                        const cb = document.querySelector(`input[name="${dayNames[d]}"]`);
                        if (cb && cb.checked) activeDays.add(d);
                    }
                }

                const [y1, mo1, d1] = iniVal.split('-').map(Number);
                const [y2, mo2, d2] = finVal.split('-').map(Number);
                const cur = new Date(y1, mo1 - 1, d1);
                const end = new Date(y2, mo2 - 1, d2);
                const skipFest = fgCalFest && fgCalFest.checked;
                let count = 0;

                while (cur <= end) {
                    const jsDow = cur.getDay();
                    const isoDow = jsDow === 0 ? 7 : jsDow;
                    const isoDate = `${cur.getFullYear()}-${fgPad2(cur.getMonth() + 1)}-${fgPad2(cur.getDate())}`;
                    if (activeDays.has(isoDow) && !(skipFest && FG_FESTIVOS.has(isoDate))) {
                        count++;
                    }
                    cur.setDate(cur.getDate() + 1);
                }

                const totMin = count * durMin;
                if (elD) elD.textContent = count + (count === 1 ? ' día' : ' días');
                if (elT) elT.textContent = `${Math.floor(totMin / 60)}h ${fgPad2(totMin % 60)}m`;
            }

            [inputInicio, inputFin, fgCalH, fgCalM, fgCalDH, fgCalDM, fgCalRep, fgCalFest].forEach(el => {
                if (el) {
                    el.addEventListener('change', recalcularCalendarioGrupo);
                    el.addEventListener('input', recalcularCalendarioGrupo);
                }
            });
            ['dias_lunes','dias_martes','dias_miercoles','dias_jueves','dias_viernes','dias_sabado','dias_domingo'].forEach(dn => {
                const cb = document.querySelector(`input[name="${dn}"]`);
                if (cb) cb.addEventListener('change', recalcularCalendarioGrupo);
            });
            recalcularCalendarioGrupo();
        });
    })();
    </script>
</body>
</html>
