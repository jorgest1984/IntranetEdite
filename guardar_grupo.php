<?php
// guardar_grupo.php
require_once 'includes/auth.php';
require_once 'includes/MixtaHelper.php';
MixtaHelper::ensureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: grupos.php");
    exit();
}

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_ADMINISTRATIVO])) {
    die("Acceso denegado. No tienes permisos para modificar grupos.");
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : null;
$accion_id = (int)$_POST['accion_id'];

// Self-healing database check
function check_and_add_columns($pdo) {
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
        'horas_presenciales' => "DECIMAL(6,2) NULL DEFAULT NULL",
        'horas_teleformacion' => "DECIMAL(6,2) NULL DEFAULT NULL",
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

check_and_add_columns($pdo);

// Cálculo automático de hitos temporales si están vacíos
$fecha_inicio = !empty($_POST['fecha_inicio']) ? $_POST['fecha_inicio'] : null;
$fecha_fin = !empty($_POST['fecha_fin']) ? $_POST['fecha_fin'] : null;
$fecha_25 = !empty($_POST['fecha_25']) ? $_POST['fecha_25'] : null;
$fecha_1_2_curso = !empty($_POST['fecha_1_2_curso']) ? $_POST['fecha_1_2_curso'] : (!empty($_POST['fecha_mitad']) ? $_POST['fecha_mitad'] : null);
$fecha_7_dias_fin = !empty($_POST['fecha_7_dias_fin']) ? $_POST['fecha_7_dias_fin'] : (!empty($_POST['fecha_7_dias']) ? $_POST['fecha_7_dias'] : null);
$fecha_3_dias_fin = !empty($_POST['fecha_3_dias_fin']) ? $_POST['fecha_3_dias_fin'] : null;

if ($fecha_inicio && $fecha_fin && strtotime($fecha_fin) >= strtotime($fecha_inicio)) {
    require_once 'includes/FechaHitoHelper.php';
    $ts_inicio = strtotime($fecha_inicio);
    $ts_fin = strtotime($fecha_fin);
    $hitosCalc = FechaHitoHelper::calcularHitos($pdo, (int)($id ?? 0), $fecha_inicio, $fecha_fin);

    if (empty($fecha_25) && !empty($hitosCalc['fecha_25'])) {
        $fecha_25 = $hitosCalc['fecha_25'];
    }
    if (empty($fecha_1_2_curso) && !empty($hitosCalc['fecha_50'])) {
        $fecha_1_2_curso = $hitosCalc['fecha_50'];
    }
    if (empty($fecha_7_dias_fin)) {
        $fecha_7_dias_fin = date('Y-m-d', $ts_fin - (7 * 86400));
    }
    if (empty($fecha_3_dias_fin)) {
        $fecha_3_dias_fin = date('Y-m-d', $ts_fin - (3 * 86400));
    }
}

$expediente = trim($_POST['expediente'] ?? '');
if (empty($expediente) && !empty($accion_id)) {
    try {
        $stmtAfExp = $pdo->prepare("
            SELECT af.*, co.codigo_expediente as conv_expediente, p.codigo as plan_cod
            FROM acciones_formativas af 
            LEFT JOIN planes p ON af.plan_id = p.id 
            LEFT JOIN convocatorias co ON p.convocatoria_id = co.id 
            WHERE af.id = ?
        ");
        $stmtAfExp->execute([$accion_id]);
        $afRow = $stmtAfExp->fetch();
        if ($afRow) {
            $expediente = !empty($afRow['expediente']) ? $afRow['expediente'] : (!empty($afRow['codigo_expediente']) ? $afRow['codigo_expediente'] : (!empty($afRow['conv_expediente']) ? $afRow['conv_expediente'] : (!empty($afRow['plan_cod']) ? $afRow['plan_cod'] : '')));
        }
    } catch (Exception $e) {}
}

// Resolver horas_af: usar lo indicado por el usuario; si viene vacío o 0, heredar duración de acciones_formativas
$horas_af_post = isset($_POST['horas_af']) && $_POST['horas_af'] !== '' ? (int)$_POST['horas_af'] : 0;
if ($horas_af_post <= 0 && !empty($accion_id)) {
    try {
        $stmtDur = $pdo->prepare("SELECT duracion FROM acciones_formativas WHERE id = ?");
        $stmtDur->execute([$accion_id]);
        $afDur = (int)$stmtDur->fetchColumn();
        if ($afDur > 0) {
            $horas_af_post = $afDur;
        }
    } catch (Exception $e) {}
}

$fecha_comunicacion_post = !empty($_POST['fecha_comunicacion'])
    ? $_POST['fecha_comunicacion']
    : (!empty($_POST['fecha_communication']) ? $_POST['fecha_communication'] : null);

$data = [
    'accion_id' => $accion_id,
    'numero_grupo' => $_POST['numero_grupo'] ?? '',
    'codigo_plataforma' => $_POST['codigo_plataforma'] ?? '',
    'id_plataforma' => $_POST['id_plataforma'] ?? '',
    'sede_id' => !empty($_POST['sede_id']) ? (int)$_POST['sede_id'] : (((($_POST['modalidad'] ?? '') === 'Teleformación' || ($_POST['modalidad'] ?? '') === 'Teleformacion')) ? 1 : null),
    'tutor_id' => !empty($_POST['tutor_id']) ? (int)$_POST['tutor_id'] : null,
    'fecha_inicio' => $fecha_inicio,
    'fecha_mitad' => $fecha_1_2_curso,
    'fecha_7_dias' => $fecha_7_dias_fin,
    'fecha_fin' => $fecha_fin,
    'modalidad' => MixtaHelper::normalizarModalidad($_POST['modalidad'] ?? 'Teleformación'),
    'asignacion' => $_POST['asignacion'] ?? '',
    'situacion' => $_POST['situacion'] ?? '',
    'horas' => !empty($_POST['horas']) ? (int)$_POST['horas'] : $horas_af_post,
    'horas_presenciales' => (isset($_POST['horas_presenciales']) && $_POST['horas_presenciales'] !== '') ? (float)$_POST['horas_presenciales'] : null,
    'horas_teleformacion' => (isset($_POST['horas_teleformacion']) && $_POST['horas_teleformacion'] !== '') ? (float)$_POST['horas_teleformacion'] : null,

    'convocatoria_id' => !empty($_POST['convocatoria_id']) ? (int)$_POST['convocatoria_id'] : null,
    'plan_id' => !empty($_POST['plan_id']) ? (int)$_POST['plan_id'] : null,
    'expediente' => $expediente,
    'consultora_id' => !empty($_POST['consultora_id']) ? (int)$_POST['consultora_id'] : null,
    'curso_id' => !empty($_POST['curso_id']) ? (int)$_POST['curso_id'] : null,
    'codigo_plat' => $_POST['codigo_plat'] ?? '',
    'denominacion_grupo' => $_POST['denominacion_grupo'] ?? '',
    'fecha_solicitud_desempleados' => !empty($_POST['fecha_solicitud_desempleados']) ? $_POST['fecha_solicitud_desempleados'] : null,
    'hay_desempleados' => $_POST['hay_desempleados'] ?? 'NO',
    'contestacion_ca' => $_POST['contestacion_ca'] ?? 'NO',
    'comunidad_autonoma' => $_POST['comunidad_autonoma'] ?? '',
    'usuario_gestor' => trim($_POST['usuario_gestor'] ?? ''),
    'contrasena_gestor' => trim($_POST['contrasena_gestor'] ?? ''),
    
    'plazo_hoja_seleccion' => !empty($_POST['plazo_hoja_seleccion']) ? $_POST['plazo_hoja_seleccion'] : null,
    'comunicacion_finalizacion' => !empty($_POST['comunicacion_finalizacion']) ? $_POST['comunicacion_finalizacion'] : null,
    'fecha_tramitacion_becas' => !empty($_POST['fecha_tramitacion_becas']) ? $_POST['fecha_tramitacion_becas'] : null,
    'fecha_ds15' => !empty($_POST['fecha_ds15']) ? $_POST['fecha_ds15'] : null,
    'fecha_actas_evaluacion' => !empty($_POST['fecha_actas_evaluacion']) ? $_POST['fecha_actas_evaluacion'] : null,
    'fecha_cuestionarios_calidad' => !empty($_POST['fecha_cuestionarios_calidad']) ? $_POST['fecha_cuestionarios_calidad'] : null,
    
    'num_ac' => !empty($_POST['num_ac']) ? (int)$_POST['num_ac'] : 1,
    'fecha_25' => $fecha_25,
    'plazo_s10' => !empty($_POST['plazo_s10']) ? $_POST['plazo_s10'] : null,
    'modificacion_s10' => !empty($_POST['modificacion_s10']) ? $_POST['modificacion_s10'] : null,
    'plazo_s20' => !empty($_POST['plazo_s20']) ? $_POST['plazo_s20'] : null,
    'modificacion_s20' => !empty($_POST['modificacion_s20']) ? $_POST['modificacion_s20'] : null,
    
    'fecha_1_2_curso' => $fecha_1_2_curso,
    'fecha_7_dias_fin' => $fecha_7_dias_fin,
    'fecha_3_dias_fin' => $fecha_3_dias_fin,
    
    'total_sesiones' => !empty($_POST['total_sesiones']) ? (int)$_POST['total_sesiones'] : 0,
    'sesion_15' => $_POST['sesion_15'] ?? '',
    'sesion_25' => $_POST['sesion_25'] ?? '',
    'sesion_anterior' => !empty($_POST['sesion_anterior']) ? $_POST['sesion_anterior'] : null,
    'sesion_50' => $_POST['sesion_50'] ?? '',
    
    'comunicado' => isset($_POST['comunicado']) ? 1 : 0,
    'fecha_comunicacion' => $fecha_comunicacion_post,
    'comunicado_participantes' => isset($_POST['comunicado_participantes']) ? 1 : 0,
    'fecha_comunicacion_participantes' => !empty($_POST['fecha_comunicacion_participantes']) ? $_POST['fecha_comunicacion_participantes'] : null,
    'horas_tutorias_programadas' => !empty($_POST['horas_tutorias_programadas']) ? (float)$_POST['horas_tutorias_programadas'] : 0.00,
    'horas_af' => $horas_af_post,
    
    'provincia' => $_POST['provincia'] ?? '',
    'sede' => $_POST['sede'] ?? '',
    'no_certificar' => isset($_POST['no_certificar']) ? 1 : 0,
    'objeto_control' => isset($_POST['objeto_control']) ? 1 : 0,
    'material' => $_POST['material'] ?? '',

    'modulacion' => $_POST['modulacion'] ?? '',
    'horario_desde' => $_POST['horario_desde'] ?? '',
    'horario_hasta' => $_POST['horario_hasta'] ?? '',
    'horario_desde_2' => $_POST['horario_desde_2'] ?? '',
    'horario_hasta_2' => $_POST['horario_hasta_2'] ?? '',

    'horario_presencial_desde' => $_POST['horario_presencial_desde'] ?? '',
    'horario_presencial_hasta' => $_POST['horario_presencial_hasta'] ?? '',
    'horario_presencial_desde_2' => $_POST['horario_presencial_desde_2'] ?? '',
    'horario_presencial_hasta_2' => $_POST['horario_presencial_hasta_2'] ?? '',

    'horario_distancia_desde' => $_POST['horario_distancia_desde'] ?? '',
    'horario_distancia_hasta' => $_POST['horario_distancia_hasta'] ?? '',
    'horario_distancia_desde_2' => $_POST['horario_distancia_desde_2'] ?? '',
    'horario_distancia_hasta_2' => $_POST['horario_distancia_hasta_2'] ?? '',

    'horario_telef_desde' => $_POST['horario_telef_desde'] ?? '',
    'horario_telef_hasta' => $_POST['horario_telef_hasta'] ?? '',
    'horario_telef_desde_2' => $_POST['horario_telef_desde_2'] ?? '',
    'horario_telef_hasta_2' => $_POST['horario_telef_hasta_2'] ?? '',

    'dias_lunes' => isset($_POST['dias_lunes']) ? 1 : 0,
    'dias_martes' => isset($_POST['dias_martes']) ? 1 : 0,
    'dias_miercoles' => isset($_POST['dias_miercoles']) ? 1 : 0,
    'dias_jueves' => isset($_POST['dias_jueves']) ? 1 : 0,
    'dias_viernes' => isset($_POST['dias_viernes']) ? 1 : 0,
    'dias_sabado' => isset($_POST['dias_sabado']) ? 1 : 0,
    'dias_domingo' => isset($_POST['dias_domingo']) ? 1 : 0,

    'horario_info' => $_POST['horario_info'] ?? '',
    'tutor_id_2' => !empty($_POST['tutor_id_2']) ? (int)$_POST['tutor_id_2'] : null,
    'mostrar_tutor' => isset($_POST['mostrar_tutor']) ? 1 : 0,
    'tutor_reserva_id' => !empty($_POST['tutor_reserva_id']) ? (int)$_POST['tutor_reserva_id'] : null,
    'teleformador_id' => !empty($_POST['teleformador_id']) ? (int)$_POST['teleformador_id'] : null,
    'tecnico_id' => !empty($_POST['tecnico_id']) ? (int)$_POST['tecnico_id'] : null,

    'fecha_modificado' => !empty($_POST['fecha_modificado']) ? $_POST['fecha_modificado'] : null,
    'coste_hora_aula' => !empty($_POST['coste_hora_aula']) ? (float)$_POST['coste_hora_aula'] : 0.00,
    'coste_hora_profesor' => !empty($_POST['coste_hora_profesor']) ? (float)$_POST['coste_hora_profesor'] : 0.00,
    'encuestas_finales' => !empty($_POST['encuestas_finales']) ? (int)$_POST['encuestas_finales'] : 0,

    'doc_ficha_aula' => isset($_POST['doc_ficha_aula']) ? 1 : 0,
    'doc_cv_profesor' => isset($_POST['doc_cv_profesor']) ? 1 : 0,
    'doc_contrato_profesor' => isset($_POST['doc_contrato_profesor']) ? 1 : 0,
    'doc_contrato_aula' => isset($_POST['doc_contrato_aula']) ? 1 : 0,
    'doc_cert_ejecucion' => isset($_POST['doc_cert_ejecucion']) ? 1 : 0,

    'observaciones' => $_POST['observaciones'] ?? '',
    'modificacion_texto' => $_POST['modificacion_texto'] ?? '',
    'motivo_anulacion' => $_POST['motivo_anulacion'] ?? '',
    'justificacion' => $_POST['justificacion'] ?? '',
    'orientacion_ugt' => $_POST['orientacion_ugt'] ?? '',
    'notas_internas' => $_POST['notas_internas'] ?? '',

    'material_facturado' => $_POST['material_facturado'] ?? 'NO',
    'inspeccionado' => isset($_POST['inspeccionado']) ? 1 : 0,
    'fecha_inspeccion' => !empty($_POST['fecha_inspeccion']) ? $_POST['fecha_inspeccion'] : null
];

try {
    // Si estamos editando un grupo existente y el formulario no envió usuario/clave gestor, conservar los actuales
    if ($id && ($data['usuario_gestor'] === '' || $data['contrasena_gestor'] === '')) {
        $stmtCurInsp = $pdo->prepare("SELECT usuario_gestor, contrasena_gestor FROM grupos WHERE id = ?");
        $stmtCurInsp->execute([$id]);
        $curInsp = $stmtCurInsp->fetch(PDO::FETCH_ASSOC);
        if ($curInsp) {
            if ($data['usuario_gestor'] === '' && !empty($curInsp['usuario_gestor'])) {
                $data['usuario_gestor'] = $curInsp['usuario_gestor'];
            }
            if ($data['contrasena_gestor'] === '' && !empty($curInsp['contrasena_gestor'])) {
                $data['contrasena_gestor'] = $curInsp['contrasena_gestor'];
            }
        }
    }

    if ($id) {
        // Update
        $fields = [];
        foreach ($data as $key => $val) {
            $fields[] = "`$key` = :$key";
        }
        $sql = "UPDATE grupos SET " . implode(", ", $fields) . " WHERE id = :id";
        $data['id'] = $id;
    } else {
        // Insert
        $cols = array_keys($data);
        $placeholders = array_map(function($c) { return ":$c"; }, $cols);
        $sql = "INSERT INTO grupos (" . implode(", ", $cols) . ") VALUES (" . implode(", ", $placeholders) . ")";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($data);
    $grupo_id_actual = $id ?: (int)$pdo->lastInsertId();

    // Generar automáticamente usuario/contraseña de inspector si faltan y aprovisionar en Moodle
    require_once 'includes/inspector_helper.php';
    ensure_group_inspector($pdo, (int)$grupo_id_actual, true);

    // Programación automática de calendario de sesiones si se marcó en la ficha del grupo
    if (!empty($_POST['cal_programar_auto']) && !empty($fecha_inicio) && !empty($fecha_fin) && strtotime($fecha_fin) >= strtotime($fecha_inicio)) {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS calendario_sesiones (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    grupo_id INT NOT NULL,
                    tipo_programa VARCHAR(50) NOT NULL DEFAULT 'Contratos programa',
                    centro_id INT NULL,
                    aula VARCHAR(100) NULL,
                    fecha DATE NOT NULL,
                    hora_inicio TIME NOT NULL,
                    hora_fin TIME NOT NULL,
                    duracion_minutos INT NOT NULL DEFAULT 60,
                    publicado TINYINT(1) NOT NULL DEFAULT 1,
                    creado_por INT NULL,
                    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_cal_grupo_fecha (grupo_id, fecha)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $cal_h = max(0, min(23, (int)($_POST['cal_hora_comienzo'] ?? 9)));
            $cal_m = max(0, min(59, (int)($_POST['cal_minuto_comienzo'] ?? 0)));
            $cal_dh = max(0, min(23, (int)($_POST['cal_duracion_horas'] ?? 1)));
            $cal_dm = max(0, min(59, (int)($_POST['cal_duracion_minutos'] ?? 30)));
            $cal_dur_min = ($cal_dh * 60) + $cal_dm;

            if ($cal_dur_min > 0) {
                $cal_rep = $_POST['cal_repetir_cada'] ?? 'seleccionados';
                $dias_iso = [];
                if ($cal_rep === 'todos') {
                    $dias_iso = [1, 2, 3, 4, 5, 6, 7];
                } elseif ($cal_rep === 'lv') {
                    $dias_iso = [1, 2, 3, 4, 5];
                } elseif ($cal_rep === 'finde') {
                    $dias_iso = [6, 7];
                } else {
                    if ($data['dias_lunes']) $dias_iso[] = 1;
                    if ($data['dias_martes']) $dias_iso[] = 2;
                    if ($data['dias_miercoles']) $dias_iso[] = 3;
                    if ($data['dias_jueves']) $dias_iso[] = 4;
                    if ($data['dias_viernes']) $dias_iso[] = 5;
                    if ($data['dias_sabado']) $dias_iso[] = 6;
                    if ($data['dias_domingo']) $dias_iso[] = 7;
                }

                if (!empty($dias_iso)) {
                    $cal_mod_sesion = MixtaHelper::normalizarModalidadItem($_POST['cal_modalidad_sesion'] ?? ($data['modalidad'] === 'Presencial' ? 'Presencial' : 'Teleformación'), 'Presencial');
                    if ($cal_mod_sesion === 'Mixta') $cal_mod_sesion = 'Presencial';

                    if (!empty($_POST['cal_sustituir'])) {
                        $pdo->prepare("DELETE FROM calendario_sesiones WHERE grupo_id = ? AND modalidad = ?")->execute([$grupo_id_actual, $cal_mod_sesion]);
                    }

                    $festivos_set = [];
                    if (!empty($_POST['cal_saltar_festivos'])) {
                        try {
                            $stFest = $pdo->query("SELECT fecha FROM calendario_dias WHERE es_nacional = 1 OR es_vacacion = 1");
                            if ($stFest) $festivos_set = array_flip($stFest->fetchAll(PDO::FETCH_COLUMN));
                        } catch (Throwable $eF) {}
                    }

                    $startSec = ($cal_h * 3600) + ($cal_m * 60);
                    $endSec = $startSec + ($cal_dur_min * 60);
                    $hIniStr = sprintf('%02d:%02d:00', $cal_h, $cal_m);
                    $hFinStr = sprintf('%02d:%02d:00', floor(($endSec % 86400) / 3600), floor(($endSec % 3600) / 60));

                    $stInsCal = $pdo->prepare("
                        INSERT INTO calendario_sesiones (grupo_id, modalidad, tipo_programa, centro_id, aula, fecha, hora_inicio, hora_fin, duracion_minutos, publicado, creado_por)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");

                    $curr = strtotime($fecha_inicio);
                    $endTs = strtotime($fecha_fin);
                    $cal_tipo = trim($_POST['cal_tipo_programa'] ?? 'Contratos programa');
                    $cal_aula = trim($_POST['cal_aula'] ?? '');
                    $cal_pub = isset($_POST['cal_publicar']) ? 1 : 0;

                    while ($curr <= $endTs) {
                        $fStr = date('Y-m-d', $curr);
                        $isoDow = (int)date('N', $curr);
                        if (in_array($isoDow, $dias_iso, true) && !isset($festivos_set[$fStr])) {
                            $stInsCal->execute([
                                $grupo_id_actual, $cal_mod_sesion, $cal_tipo, $data['sede_id'], $cal_aula, $fStr,
                                $hIniStr, $hFinStr, $cal_dur_min, $cal_pub, $_SESSION['user_id'] ?? null
                            ]);
                        }
                        $curr = strtotime('+1 day', $curr);
                    }

                    $totalSes = (int)$pdo->query("SELECT COUNT(*) FROM calendario_sesiones WHERE grupo_id = " . (int)$grupo_id_actual)->fetchColumn();
                    $pdo->prepare("UPDATE grupos SET total_sesiones = ? WHERE id = ?")->execute([$totalSes, $grupo_id_actual]);
                }
            }
        } catch (Throwable $eCalSave) {}
    }

    header("Location: ficha_grupo_edicion.php?id=" . $grupo_id_actual . "&saved=1");
    exit();

} catch (Exception $e) {
    die("Error al guardar el grupo: " . $e->getMessage());
}
