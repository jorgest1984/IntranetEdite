<?php
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO, ROLE_TUTOR, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])) {
    header("Location: index.php");
    exit();
}

$id = $_GET['id'] ?? null;
if (!$id) {
    die("ID de matrícula no especificado.");
}

// Auto-saneamiento de columnas en matriculas para que todos los campos de las pestañas se guarden siempre
try {
    $stmtColsCheck = $pdo->query("SHOW COLUMNS FROM matriculas");
    $existingMatCols = [];
    while ($colRow = $stmtColsCheck->fetch(PDO::FETCH_ASSOC)) {
        $existingMatCols[$colRow['Field']] = strtolower($colRow['Type']);
    }
    $neededMatCols = [
        'plan_id' => "INT(11) DEFAULT NULL",
        'validar_plan' => "TINYINT(1) DEFAULT 0",
        'estados_anteriores' => "VARCHAR(100) DEFAULT NULL",
        'estados_anteriores_sepe' => "VARCHAR(100) DEFAULT NULL",
        'estado_sepe' => "VARCHAR(100) DEFAULT NULL",
        'prioridad' => "VARCHAR(50) DEFAULT NULL",
        'fecha_abandono' => "DATE DEFAULT NULL",
        'exento_practicas' => "VARCHAR(10) DEFAULT NULL",
        'captado_ugt' => "TINYINT(1) DEFAULT 0",
        'no_preinscrito' => "TINYINT(1) DEFAULT 0",
        'no_desmatricular' => "TINYINT(1) DEFAULT 0",
        'anular_sepe' => "VARCHAR(10) DEFAULT 'NO'",
        'evaluacion_tic' => "VARCHAR(10) DEFAULT NULL",
        'preferencia_fechas' => "TEXT DEFAULT NULL",
        'motivo_baja' => "VARCHAR(150) DEFAULT NULL",
        'motivo_sepe' => "VARCHAR(150) DEFAULT NULL",
        'otros_motivos' => "TEXT DEFAULT NULL",
        'tutor_id' => "INT(11) DEFAULT NULL",
        'responsable_seguimiento' => "INT(11) DEFAULT NULL",
        'comunicado' => "TINYINT(1) DEFAULT 0",
        'comunicado_ugt' => "TINYINT(1) DEFAULT 0",
        'matricula_doc' => "VARCHAR(20) DEFAULT NULL",
        'correcto' => "TINYINT(1) DEFAULT 0",
        'recibi_material' => "TINYINT(1) DEFAULT 0",
        'asistencia' => "TINYINT(1) DEFAULT 0",
        'dias_asiste' => "VARCHAR(20) DEFAULT '0.0'",
        'recibi_diploma' => "VARCHAR(10) DEFAULT NULL",
        'copia_diploma' => "VARCHAR(10) DEFAULT NULL",
        'evaluacion_docente' => "TINYINT(1) DEFAULT 0",
        'apto' => "VARCHAR(10) DEFAULT NULL",
        'entrega_mat_1' => "TINYINT(1) DEFAULT 0",
        'fechas_envio' => "VARCHAR(50) DEFAULT NULL"
    ];
    foreach ($neededMatCols as $colName => $colDef) {
        if (!isset($existingMatCols[$colName])) {
            $pdo->exec("ALTER TABLE matriculas ADD COLUMN `$colName` $colDef");
        }
    }
    if (isset($existingMatCols['anexo1_entregado']) && strpos($existingMatCols['anexo1_entregado'], 'int') !== false) {
        $pdo->exec("ALTER TABLE matriculas MODIFY COLUMN `anexo1_entregado` VARCHAR(20) DEFAULT NULL");
    }
} catch (Exception $schemaEx) {
    // Continuar si el usuario de BD no permite ALTER en caliente
}

// 1. Obtener datos masivos de la matrícula (IMPORTANTE: a.* primero y m.* después para que m.estado, m.observaciones, m.creado_en, m.id NO sean sobrescritos por alumnos)
$stmtMatricula = $pdo->prepare("
    SELECT a.*,
           m.*,
           m.id as matricula_id,
           a.id as alumno_id,
           a.estado as alumno_estado,
           a.observaciones as alumno_observaciones,
           a.creado_en as alumno_creado_en,
           COALESCE(m.comercial_id, a.comercial_id) as comercial_id,
           COALESCE(m.tutor_id, g.tutor_id) as tutor_id,
           c.nombre as convocatoria_nombre, c.codigo_expediente,
           COALESCE(m.plan_id, af.plan_id, p.id) as matricula_plan_id,
           p.nombre as plan_nombre, 
           e.nombre as empresa_nombre,
           g.numero_grupo, g.codigo_plataforma as grupo_cod, g.fecha_inicio as grupo_inicio, g.fecha_fin as grupo_fin, g.accion_id,
           af.curso_id as af_curso_id, af.abreviatura as af_abreviatura, af.prioridad as af_prioridad, af.num_accion as af_num_accion,
           cu.nombre_corto as curso_nombre, cu.nombre_largo as curso_titulo
    FROM matriculas m
    LEFT JOIN alumnos a ON m.alumno_id = a.id
    LEFT JOIN grupos g ON m.grupo_id = g.id
    LEFT JOIN acciones_formativas af ON COALESCE(g.accion_id, m.accion_id) = af.id
    LEFT JOIN convocatorias c ON m.convocatoria_id = c.id
    LEFT JOIN planes p ON p.id = COALESCE(m.plan_id, af.plan_id, (SELECT pl.id FROM planes pl WHERE pl.convocatoria_id = c.id ORDER BY pl.id ASC LIMIT 1))
    LEFT JOIN cursos cu ON af.curso_id = cu.id
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
    WHERE m.id = ?
");
$stmtMatricula->execute([$id]);
$matricula = $stmtMatricula->fetch(PDO::FETCH_ASSOC);

if (!$matricula) {
    die("Matrícula no encontrada.");
}

require_once 'includes/DiplomasManager.php';
$evalApt = DiplomasManager::evaluarAptitud($matricula);
$isApto = $evalApt['apto'];

$empresas = $pdo->query("SELECT id, nombre, cif FROM empresas ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$planes = $pdo->query("SELECT id, nombre FROM planes ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$todos_cursos = $pdo->query("SELECT id, nombre_corto, nombre_largo FROM cursos ORDER BY nombre_corto ASC")->fetchAll(PDO::FETCH_ASSOC);

// Cargar Comerciales, Tutores y lista de Grupos
$comerciales = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre LIKE '%Comercial%' AND u.activo = 1 ORDER BY u.nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$tutores = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE (r.nombre LIKE '%Formador%' OR r.nombre LIKE '%Tutor%' OR r.nombre LIKE '%Docente%' OR u.rol_id = 3) AND u.activo = 1 ORDER BY u.nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$todos_grupos = $pdo->query("
    SELECT g.id, g.numero_grupo, c.nombre_corto as curso_codigo
    FROM grupos g
    LEFT JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN cursos c ON af.curso_id = c.id
    ORDER BY c.nombre_corto ASC, g.numero_grupo ASC
")->fetchAll(PDO::FETCH_ASSOC);

$active_tab = $_GET['active_tab'] ?? 'tab-personales';

// 2. Procesar formulario (Si el usuario guarda datos)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_datos_personales') {
    $sql = "UPDATE alumnos SET 
            dni = ?, seguridad_social = ?, fecha_nacimiento = ?, 
            nombre = ?, primer_apellido = ?, segundo_apellido = ?, 
            sexo = ?, profesion = ?, estudios = ?,
            tipo_via = ?, nombre_via = ?, num_domicilio = ?, escalera = ?, planta = ?, puerta = ?,
            cp = ?, provincia = ?, localidad = ?,
            telefono = ?, email = ?
            WHERE id = ?";
            
    try {
        $stmtUpdate = $pdo->prepare($sql);
        $stmtUpdate->execute([
            $_POST['dni'] ?? null, $_POST['ss'] ?? null, empty($_POST['fecha_nacimiento']) ? null : $_POST['fecha_nacimiento'],
            $_POST['nombre'] ?? null, $_POST['primer_apellido'] ?? null, $_POST['segundo_apellido'] ?? null,
            empty($_POST['sexo']) ? null : $_POST['sexo'],
            $_POST['profesion'] ?? null, $_POST['estudios'] ?? null,
            $_POST['tipo_via'] ?? null, $_POST['nombre_via'] ?? null, $_POST['num_domicilio'] ?? null, $_POST['escalera'] ?? null, $_POST['planta'] ?? null, $_POST['puerta'] ?? null,
            $_POST['codigo_postal'] ?? null, $_POST['provincia'] ?? null, $_POST['localidad'] ?? null,
            $_POST['telefono'] ?? null, $_POST['email'] ?? null,
            $matricula['alumno_id']
        ]);
        header("Location: ficha_matricula.php?id=$id&success=1&active_tab=tab-personales");
        exit();
    } catch (Exception $e) {
        $error = "Error al actualizar datos personales: " . $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_datos_laborales') {
    $sql = "UPDATE alumnos SET 
            ultima_empresa_id = ?, 
            centro_trabajo = ?,
            colectivo = ?, 
            desempleado_larga_duracion = ?, 
            parado_sepe = ?, 
            conductor = ?, 
            ocupacion = ?, 
            puesto_sepe = ?, 
            categoria_profesional = ?, 
            area_funcional = ?, 
            antiguedad = ?, 
            grupo_cotizacion = ?, 
            contrato = ?
            WHERE id = ?";
            
    try {
        require_once 'includes/empresa_helper.php';
        $empresa_id = empty($_POST['ultima_empresa_id']) ? null : $_POST['ultima_empresa_id'];
        $empresa_cif_post = normalize_empresa_cif($_POST['empresa_cif'] ?? '');

        if ($empresa_id && !is_numeric($empresa_id)) {
            $empresa_id = find_or_create_empresa($pdo, (string)$empresa_id, $empresa_cif_post);
        } elseif ($empresa_id && is_numeric($empresa_id)) {
            $empresa_id = (int)$empresa_id;
            if ($empresa_cif_post !== '') {
                // Comprobar si otra empresa ya tiene ese CIF para no violar UNIQUE ni duplicar
                $otherEmp = find_existing_empresa($pdo, '', $empresa_cif_post, $empresa_id);
                if ($otherEmp) {
                    $empresa_id = (int)$otherEmp['id'];
                } else {
                    $pdo->prepare("UPDATE empresas SET cif = ? WHERE id = ?")->execute([$empresa_cif_post, $empresa_id]);
                }
            }
        } elseif (!$empresa_id && $empresa_cif_post !== '') {
            $empresa_id = find_or_create_empresa($pdo, '', $empresa_cif_post);
        }

        $stmtUpdate = $pdo->prepare($sql);
        $stmtUpdate->execute([
            $empresa_id,
            $_POST['centro_trabajo'] ?? null,
            $_POST['colectivo'] ?? null,
            $_POST['desempleado_larga_duracion'] ?? null,
            $_POST['parado_sepe'] ?? null,
            $_POST['conductor'] ?? null,
            $_POST['ocupacion'] ?? null,
            $_POST['puesto_sepe'] ?? null,
            $_POST['categoria_profesional'] ?? null,
            $_POST['area_funcional'] ?? null,
            empty($_POST['antiguedad']) ? null : $_POST['antiguedad'],
            $_POST['grupo_cotizacion'] ?? null,
            $_POST['contrato'] ?? null,
            $matricula['alumno_id']
        ]);

        // Sincronizar también alumnos.empresa_cif si existe la columna
        try {
            $finalCif = $empresa_cif_post;
            if ($finalCif === '' && $empresa_id) {
                $stCif = $pdo->prepare("SELECT cif FROM empresas WHERE id = ?");
                $stCif->execute([$empresa_id]);
                $finalCif = trim((string)($stCif->fetchColumn() ?: ''));
            }
            $pdo->prepare("UPDATE alumnos SET empresa_cif = ? WHERE id = ?")->execute([$finalCif !== '' ? $finalCif : null, $matricula['alumno_id']]);
        } catch (Throwable $eCifCol) {}

        header("Location: ficha_matricula.php?id=$id&success=1&active_tab=tab-laborales");
        exit();
    } catch (Exception $e) {
        $error = "Error al actualizar datos laborales: " . $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['update_datos_curso', 'update_datos_docs', 'update_datos_seguimiento'])) {
    try {
        $action = $_POST['action'];
        $from_resumen = !empty($_POST['from_resumen']);
        
        // 1. Obtener columnas existentes en matriculas y alumnos
        $stmtM = $pdo->query("DESCRIBE matriculas");
        $matriculas_columns = $stmtM->fetchAll(PDO::FETCH_COLUMN);
        
        $stmtA = $pdo->query("DESCRIBE alumnos");
        $alumnos_columns = $stmtA->fetchAll(PDO::FETCH_COLUMN);
        
        // Mapeo de campos a columnas de la base de datos
        $matriculas_mapping = [
            'grupo_id' => 'grupo_id',
            'validar_plan' => 'validar_plan',
            'estados_anteriores' => 'estados_anteriores',
            'estados_anteriores_sepe' => 'estados_anteriores_sepe',
            'estado_nuevo' => 'estado',
            'estado' => 'estado',
            'estado_sepe' => 'estado_sepe',
            'observaciones' => 'observaciones',
            'comercial_id' => 'comercial_id',
            'captado_ugt' => 'captado_ugt',
            'exento_practicas' => 'exento_practicas',
            'prioridad' => 'prioridad',
            'fecha_abandono' => 'fecha_abandono',
            'no_preinscrito' => 'no_preinscrito',
            'no_desmatricular' => 'no_desmatricular',
            'certificables' => 'certificables',
            'facturables' => 'facturables',
            'anular_sepe' => 'anular_sepe',
            'evaluacion_tic' => 'evaluacion_tic',
            'preferencia_fechas' => 'preferencia_fechas',
            'motivo_baja' => 'motivo_baja',
            'motivo_sepe' => 'motivo_sepe',
            'otros_motivos' => 'otros_motivos',
            'tutor_id' => 'tutor_id',
            'responsable_seguimiento' => 'responsable_seguimiento',
            'diploma_entregado' => 'diploma_entregado',
            'diploma_tipo' => 'diploma_tipo',
            'comunicado' => 'comunicado',
            'fecha_comunicacion' => 'fecha_comunicacion',
            'comunicado_ugt' => 'comunicado_ugt',
            'nomina_entregada' => 'nomina_entregada',
            'anexo1_entregado' => 'anexo1_entregado',
            'matricula_doc' => 'matricula_doc',
            'correcto' => 'correcto',
            'recibi_material' => 'recibi_material',
            'asistencia' => 'asistencia',
            'dias_asiste' => 'dias_asiste',
            'recibi_diploma' => 'recibi_diploma',
            'copia_diploma' => 'copia_diploma',
            'evaluacion_docente' => 'evaluacion_docente',
            'apto' => 'apto',
            'entrega_mat_1' => 'entrega_mat_1',
            'fechas_envio' => 'fechas_envio',
            'envio_claves' => 'envio_claves',
            'fecha_claves' => 'fecha_claves',
            'email_admision_enviado' => 'email_admision_enviado',
            'encuesta' => 'encuesta',
            'conectado' => 'conectado',
            'fecha_conectado' => 'fecha_conectado',
            'email_1_check' => 'email_1_check',
            'email_1_fecha' => 'email_1_fecha',
            'email_2_check' => 'email_2_check',
            'email_2_fecha' => 'email_2_fecha',
            'email_3_check' => 'email_3_check',
            'email_3_fecha' => 'email_3_fecha',
            'email_4_check' => 'email_4_check',
            'email_4_fecha' => 'email_4_fecha',
            'email_5_check' => 'email_5_check',
            'email_5_fecha' => 'email_5_fecha',
            'email_6_check' => 'email_6_check',
            'email_6_fecha' => 'email_6_fecha',
            'email_7_check' => 'email_7_check',
            'email_7_fecha' => 'email_7_fecha',
            'eval_inicial' => 'eval_inicial',
            'fecha_eval_inicial' => 'fecha_eval_inicial',
            'eval_final' => 'eval_final',
            'fecha_eval_final' => 'fecha_eval_final',
            'nota_media' => 'nota_media',
            'observaciones_solicitante' => 'observaciones_solicitante',
            'llamada_inicio' => 'llamada_inicio',
            'llamada_mitad' => 'llamada_mitad',
            'llamada_7dias' => 'llamada_7dias',
            'llamada_cierre' => 'llamada_cierre',
            'llamada_4_fecha' => 'llamada_4_fecha',
            'llamada_5_fecha' => 'llamada_5_fecha',
            'llamada_6_fecha' => 'llamada_6_fecha',
            'llamada_8_fecha' => 'llamada_8_fecha',
            'no_pedir_nomina' => 'no_pedir_nomina'
        ];
        
        // Checkboxes por pestaña para no sobreescribir con 0 los de otras pestañas
        $checkboxes_by_action = [
            'update_datos_curso' => $from_resumen ? [] : ['validar_plan', 'captado_ugt', 'no_preinscrito', 'no_desmatricular'],
            'update_datos_docs' => ['entrega_mat_1', 'diploma_entregado', 'comunicado', 'comunicado_ugt', 'nomina_entregada', 'correcto', 'recibi_material', 'asistencia', 'evaluacion_docente'],
            'update_datos_seguimiento' => ['envio_claves', 'email_admision_enviado', 'encuesta', 'conectado', 'email_1_check', 'email_2_check', 'email_3_check', 'email_4_check', 'email_5_check', 'email_6_check', 'email_7_check', 'llamada_inicio', 'llamada_mitad', 'llamada_7dias', 'llamada_cierre', 'no_pedir_nomina']
        ];
        $all_checkbox_cols = array_merge(
            ['validar_plan', 'captado_ugt', 'no_preinscrito', 'no_desmatricular'],
            $checkboxes_by_action['update_datos_docs'],
            $checkboxes_by_action['update_datos_seguimiento']
        );
        $active_checkbox_cols = $checkboxes_by_action[$action] ?? [];
        
        // Si cambia el estado y no se especificó estados_anteriores manualmente, guardar el estado previo
        if (isset($_POST['estado_nuevo']) && $_POST['estado_nuevo'] !== '' && strcasecmp(trim((string)$_POST['estado_nuevo']), trim((string)($matricula['estado'] ?? ''))) !== 0) {
            if (empty($_POST['estados_anteriores']) && !empty($matricula['estado'])) {
                $_POST['estados_anteriores'] = $matricula['estado'];
            }
        }
        
        // 2. Preparar consulta de matrículas
        $update_matriculas = [];
        $update_matriculas_params = [];
        
        // Resolver convocatoria_id a partir de plan_id si se envía
        if (isset($_POST['plan_id'])) {
            $convocatoria_id = null;
            if (!empty($_POST['plan_id'])) {
                $stmtPlan = $pdo->prepare("SELECT convocatoria_id FROM planes WHERE id = ?");
                $stmtPlan->execute([$_POST['plan_id']]);
                $convocatoria_id = $stmtPlan->fetchColumn() ?: null;
            }
            if (in_array('convocatoria_id', $matriculas_columns)) {
                $update_matriculas[] = "`convocatoria_id` = ?";
                $update_matriculas_params[] = $convocatoria_id;
            }
            if (in_array('plan_id', $matriculas_columns)) {
                $update_matriculas[] = "`plan_id` = ?";
                $update_matriculas_params[] = !empty($_POST['plan_id']) ? (int)$_POST['plan_id'] : null;
            }
        }
        
        // Resolver grupo_id de destino (para actualizar fechas y num_accion de grupo/accion)
        $target_grupo_id = null;
        if (isset($_POST['grupo_id'])) {
            $target_grupo_id = !empty($_POST['grupo_id']) ? (int)$_POST['grupo_id'] : null;
        } else {
            $target_grupo_id = !empty($matricula['grupo_id']) ? (int)$matricula['grupo_id'] : null;
        }
        
        $added_cols = [];
        foreach ($matriculas_mapping as $post_key => $col_name) {
            if (in_array($col_name, $matriculas_columns) && !isset($added_cols[$col_name])) {
                if (in_array($col_name, $all_checkbox_cols)) {
                    if (in_array($col_name, $active_checkbox_cols)) {
                        $update_matriculas[] = "`$col_name` = ?";
                        $update_matriculas_params[] = isset($_POST[$post_key]) ? 1 : 0;
                        $added_cols[$col_name] = true;
                    }
                } else {
                    if (isset($_POST[$post_key])) {
                        $val = $_POST[$post_key];
                        $update_matriculas[] = "`$col_name` = ?";
                        $update_matriculas_params[] = ($val === '') ? null : $val;
                        $added_cols[$col_name] = true;
                    }
                }
            }
        }
        
        // 4. Preparar consulta de alumnos (solo cuando se guarda el formulario completo de tab-curso)
        $update_alumnos = [];
        $update_alumnos_params = [];
        if ($action === 'update_datos_curso' && !$from_resumen) {
            $alumnos_mapping = [
                'enviar_mail' => 'enviar_emails',
                'bloqueado' => 'bloqueado'
            ];
            foreach ($alumnos_mapping as $post_key => $col_name) {
                if (in_array($col_name, $alumnos_columns)) {
                    $update_alumnos[] = "`$col_name` = ?";
                    $update_alumnos_params[] = isset($_POST[$post_key]) ? 1 : 0;
                }
            }
        }
        
        // 5. Ejecutar actualizaciones
        $estado_post = $_POST['estado_nuevo'] ?? $_POST['estado'] ?? ($matricula['estado'] ?? 'Inscrito');
        
        // Si el estado es Baja/Cancelada/Abandono y no hay fecha_abandono, asignamos la fecha de hoy automáticamente
        if (in_array(strtoupper(trim((string)$estado_post)), ['BAJA', 'BAJA POR COLOCACIÓN', 'CANCELADA', 'ABANDONO', 'ANULADA'])) {
            if (in_array('fecha_abandono', $matriculas_columns) && empty($_POST['fecha_abandono']) && empty($matricula['fecha_abandono'])) {
                if (!isset($added_cols['fecha_abandono'])) {
                    $update_matriculas[] = "`fecha_abandono` = ?";
                    $update_matriculas_params[] = date('Y-m-d');
                } else {
                    // Reemplazar el valor null de fecha_abandono por la fecha de hoy
                    $idx = array_search("`fecha_abandono` = ?", $update_matriculas);
                    if ($idx !== false && $update_matriculas_params[$idx] === null) {
                        $update_matriculas_params[$idx] = date('Y-m-d');
                    }
                }
            }
        }
        
        if ($target_grupo_id && !in_array(strtoupper(trim((string)$estado_post)), ['BAJA', 'BAJA POR COLOCACIÓN', 'CANCELADA', 'ANULADA', 'ABANDONO'])) {
            $checkHours = validate_plan_hours_limit($pdo, $matricula['alumno_id'], $target_grupo_id, $id);
            if (!$checkHours['allowed']) {
                throw new Exception($checkHours['message']);
            }
        }

        $pdo->beginTransaction();
        
        if (!empty($update_matriculas)) {
            $update_matriculas_params[] = $id;
            $sqlM = "UPDATE matriculas SET " . implode(', ', $update_matriculas) . " WHERE id = ?";
            $pdo->prepare($sqlM)->execute($update_matriculas_params);
        }
        
        if (!empty($update_alumnos)) {
            $update_alumnos_params[] = $matricula['alumno_id'];
            $sqlA = "UPDATE alumnos SET " . implode(', ', $update_alumnos) . " WHERE id = ?";
            $pdo->prepare($sqlA)->execute($update_alumnos_params);
        }
        
        if ($target_grupo_id) {
            // Fechas del grupo
            if (isset($_POST['grupo_inicio']) || isset($_POST['grupo_fin'])) {
                $stmtGroupDates = $pdo->prepare("UPDATE grupos SET fecha_inicio = ?, fecha_fin = ? WHERE id = ?");
                $stmtGroupDates->execute([
                    !empty($_POST['grupo_inicio']) ? $_POST['grupo_inicio'] : null,
                    !empty($_POST['grupo_fin']) ? $_POST['grupo_fin'] : null,
                    $target_grupo_id
                ]);
            }
            
            // Número de acción formativa, abreviatura y curso asignado
            if (isset($_POST['af_num_accion']) || isset($_POST['af_abreviatura']) || isset($_POST['curso_id'])) {
                $stmtGetAcc = $pdo->prepare("SELECT accion_id FROM grupos WHERE id = ?");
                $stmtGetAcc->execute([$target_grupo_id]);
                $accion_id = $stmtGetAcc->fetchColumn();
                
                if ($accion_id) {
                    $update_af = [];
                    $update_af_params = [];
                    
                    if (isset($_POST['af_num_accion'])) {
                        $update_af[] = "`num_accion` = ?";
                        $val_num = trim($_POST['af_num_accion']);
                        $update_af_params[] = ($val_num === '') ? null : (int)$val_num;
                    }
                    if (isset($_POST['af_abreviatura'])) {
                        $update_af[] = "`abreviatura` = ?";
                        $update_af_params[] = $_POST['af_abreviatura'];
                    }
                    if (isset($_POST['curso_id']) && !empty($_POST['curso_id'])) {
                        $update_af[] = "`curso_id` = ?";
                        $update_af_params[] = (int)$_POST['curso_id'];
                    }
                    
                    if (!empty($update_af)) {
                        $update_af_params[] = $accion_id;
                        $sqlAF = "UPDATE acciones_formativas SET " . implode(', ', $update_af) . " WHERE id = ?";
                        $pdo->prepare($sqlAF)->execute($update_af_params);
                    }
                }
            }
        }
        
        $pdo->commit();
        
        $target_tab = ($action === 'update_datos_curso') ? 'tab-curso' : (($action === 'update_datos_docs') ? 'tab-docs' : 'tab-seguimiento');
        header("Location: ficha_matricula.php?id=$id&success=1&active_tab=$target_tab");
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = "Error al actualizar la inscripción: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edición de Matrícula - <?= htmlspecialchars(trim(($matricula['nombre'] ?? '') . ' ' . ($matricula['primer_apellido'] ?? '') . ' ' . ($matricula['segundo_apellido'] ?? ''))) ?> - <?= APP_NAME ?? 'Gestión' ?></title>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .header-premium {
            background: var(--v2-surface, #ffffff);
            border: 1px solid var(--v2-border, var(--border-color));
            border-radius: 18px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.15rem !important;
            box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
        }
        .header-premium h1 {
            color: var(--v2-ink, #0f172a) !important;
            font-size: 1.5rem !important;
            font-weight: 800 !important;
            margin: 0.65rem 0 0.35rem !important;
        }
        .header-premium .btn-back,
        .header-premium a {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 11px;
            border-radius: 9px;
            font-size: 0.8rem;
            background: rgba(37, 99, 235, 0.08);
            transition: all 0.18s ease;
        }
        .header-premium a:hover {
            transform: translateY(-1px);
            background: rgba(37, 99, 235, 0.15);
        }
        .card-resumen {
            background: linear-gradient(180deg, rgba(37, 99, 235, 0.035) 0%, var(--v2-surface, #ffffff) 100%);
            border-radius: 16px;
            padding: 1.15rem 1.4rem;
            box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
            border: 1px solid var(--v2-border, var(--border-color));
            border-top: 3px solid var(--v2-primary, #2563eb);
            margin-bottom: 1.15rem;
        }
        .resumen-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 0.9rem 1.25rem;
            align-items: end;
        }
        .resumen-item {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            min-width: 0;
        }
        .resumen-label {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-weight: 700;
            color: var(--v2-muted, #64748b);
        }
        .resumen-value {
            font-weight: 700;
            color: var(--v2-ink, var(--text-color));
            font-size: 0.92rem;
        }
        
        .actions-bar {
            display: flex;
            gap: 0.55rem;
            flex-wrap: wrap;
            margin-bottom: 1.15rem;
        }
        .btn-outline {
            background: var(--v2-surface, #ffffff);
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            color: var(--v2-ink-2, #334155);
            font-size: 0.82rem;
            font-weight: 700;
            padding: 0.5rem 0.95rem;
            border-radius: 10px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.18s ease;
        }
        .btn-outline:hover {
            background: rgba(37, 99, 235, 0.08);
            border-color: #2563eb;
            color: #1d4ed8;
            transform: translateY(-1px);
        }

        .tabs-header {
            display: inline-flex;
            flex-wrap: wrap;
            gap: 4px;
            background: rgba(15, 23, 42, 0.05);
            border: 1px solid var(--v2-border, var(--border-color));
            border-radius: 14px;
            padding: 5px;
            margin-bottom: 1rem;
            overflow-x: auto;
            max-width: 100%;
        }
        .tab-btn {
            padding: 0.62rem 1.15rem;
            border: none;
            border-radius: 10px;
            background: transparent;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--v2-muted, #64748b);
            cursor: pointer;
            white-space: nowrap;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            transition: all 0.18s ease;
        }
        .tab-btn:hover {
            color: var(--v2-ink, #0f172a);
        }
        .tab-btn.active { 
            background: var(--v2-surface, #ffffff); 
            color: var(--v2-primary, #2563eb); 
            font-weight: 700; 
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.08);
        }
        .tab-panel {
            background: var(--v2-surface, #ffffff);
            padding: 1.4rem 1.65rem;
            border-radius: 18px;
            border: 1px solid var(--v2-border, var(--border-color));
            box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
        }
        
        .form-section-title {
            font-weight: 800;
            color: var(--v2-ink, #0f172a);
            font-size: 0.92rem;
            margin: 1.25rem 0 0.9rem;
            padding: 7px 12px;
            border-left: 4px solid #2563eb;
            border-bottom: none;
            border-radius: 0 9px 9px 0;
            background: linear-gradient(90deg, rgba(37, 99, 235, 0.07) 0%, transparent 80%);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .tab-panel .form-section-title:first-of-type {
            margin-top: 0;
        }
        
        .grid-form {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 0.9rem 1.1rem;
            align-items: end;
            margin-bottom: 1.25rem;
        }
        .form-group {
            margin: 0;
            min-width: 0;
        }
        .form-group label {
            display: block;
            margin-bottom: 0.32rem;
            font-weight: 700;
            font-size: 0.73rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--v2-ink-2, #475569);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        
        .form-control {
            width: 100%;
            min-height: 40px;
            padding: 0.48rem 0.8rem;
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            border-radius: 10px;
            font-size: 0.88rem;
            background: var(--v2-surface-2, #f8fafc);
            color: var(--v2-ink, #0f172a);
            transition: all 0.18s ease;
            box-sizing: border-box;
        }
        select.form-control {
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%23475569'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.7rem center;
            background-size: 1.05em 1.05em;
            padding-right: 2.1rem;
        }
        .form-control:focus {
            outline: none;
            background: var(--v2-surface, #ffffff);
            border-color: #2563eb;
            box-shadow: 0 0 0 3.5px rgba(37, 99, 235, 0.14);
        }
        
        .btn-modern {
            padding: 0.6rem 1.35rem;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.86rem;
            cursor: pointer;
            border: none;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
        }
        .btn-primary-modern {
            background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
            color: #ffffff;
            box-shadow: 0 6px 16px -3px rgba(37, 99, 235, 0.42);
        }
        .btn-primary-modern:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 22px -4px rgba(37, 99, 235, 0.5);
        }
        
        .tab-panel.hidden {
            display: none;
        }
        .dark-theme .tabs-header {
            background: rgba(255, 255, 255, 0.05);
        }
        .dark-theme .tab-btn.active {
            background: #1e293b;
            color: #38bdf8;
        }
        .dark-theme .btn-outline {
            background: #131e36;
            color: #e2e8f0;
        }
        @media (max-width: 640px) {
            .tab-panel { padding: 1rem; }
            .header-premium { padding: 1rem; }
        }
    </style>
</head>
<body>

<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        
        <!-- HEADER -->
        <div class="header-premium" style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1.5rem;">
            <div>
                <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: center;">
                    <a href="ficha_alumno.php?id=<?= $matricula['alumno_id'] ?>" class="btn-back" style="text-decoration:none; color: var(--primary-color); font-weight:700;">⬅ Volver a Ficha de Alumno</a>
                    <?php if (!empty($matricula['grupo_id'])): ?>
                        <span style="color: #cbd5e1;">|</span>
                        <a href="relacion_alumnos.php?grupo_id=<?= $matricula['grupo_id'] ?>" style="text-decoration:none; color: #059669; font-weight:700;">📋 Relación de Alumnos (Grupo <?= htmlspecialchars($matricula['numero_grupo'] ?? '') ?>)</a>
                        <span style="color: #cbd5e1;">|</span>
                        <a href="gestion_matriculas.php?af_id=<?= $matricula['accion_id'] ?? '' ?>&grupo_id=<?= $matricula['grupo_id'] ?>" style="text-decoration:none; color: #0284c7; font-weight:700;">👥 Gestión de Matrículas</a>
                    <?php endif; ?>
                </div>
                <h1 style="margin-top: 0.8rem; margin-bottom:0.4rem; font-size: 1.8rem; color: #1e293b;">
                    Edición: <?= htmlspecialchars(trim(($matricula['nombre'] ?? '') . ' ' . ($matricula['primer_apellido'] ?? '') . ' ' . ($matricula['segundo_apellido'] ?? ''))) ?>
                </h1>
                <p style="margin:0; color:#64748b; font-weight:500;">
                    DNI: <strong style="color:#0f172a;"><?= htmlspecialchars($matricula['dni'] ?? 'N/A') ?></strong> | 
                    Matrícula ID: <strong style="color:#0f172a;">#<?= $matricula['matricula_id'] ?></strong> |
                    Estado actual: <strong style="color: #1e40af; background: #dbeafe; padding: 2px 8px; border-radius: 999px; font-size: 0.82rem;"><?= htmlspecialchars($matricula['estado'] ?? 'Inscrito') ?></strong>
                    <?php if (!empty($matricula['fecha_abandono']) && in_array(strtoupper(trim((string)($matricula['estado'] ?? ''))), ['ABANDONO', 'BAJA', 'BAJA POR COLOCACIÓN', 'CANCELADA', 'ANULADA'])): ?>
                        <span style="color: #b91c1c; background: #fee2e2; padding: 2px 8px; border-radius: 999px; font-size: 0.8rem; font-weight: 700; margin-left: 4px;">Fecha baja/abandono: <?= date('d/m/Y', strtotime($matricula['fecha_abandono'])) ?></span>
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <?php if (isset($error)): ?>
            <div style="background: #fee2e2; color: #b91c1c; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem; border-left: 4px solid #ef4444;">
                <?= $error ?>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['success'])): ?>
            <div style="background: #dcfce3; color: #15803d; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem; border-left: 4px solid #22c55e;">
                ✅ Datos guardados correctamente.
            </div>
        <?php endif; ?>

        <!-- TARJETA RESUMEN CURSO -->
        <div class="card-resumen" style="position: relative;">
            <!-- Botón Editar en la esquina superior derecha -->
            <button id="btn-edit-resumen" class="btn-outline" style="position: absolute; top: 10px; right: 10px; padding: 4px 8px; font-size: 0.75rem; display: flex; align-items: center; gap: 4px; cursor: pointer; border-radius: 6px;">
                ✏️ Editar Curso / Fechas
            </button>

            <!-- Modo Vista (Static View) -->
            <div id="resumen-view-mode" class="resumen-grid">
                <div class="resumen-item">
                    <span class="resumen-label">Acción / Grupo</span>
                    <span class="resumen-value">
                        <span style="background: #e0f2fe; color: #0284c7; padding: 2px 6px; border-radius: 4px; font-size: 0.8rem; margin-right: 4px;">AC</span><?= htmlspecialchars($matricula['af_num_accion'] ?? '') ?><?= !empty($matricula['af_num_accion']) && !empty($matricula['af_abreviatura']) ? ' - ' : '' ?><?= htmlspecialchars($matricula['af_abreviatura'] ?? 'N/A') ?> 
                        <span style="background: #f1f5f9; color: #475569; padding: 2px 6px; border-radius: 4px; font-size: 0.8rem; margin-left: 8px; margin-right: 4px;">GR</span><?= htmlspecialchars($matricula['numero_grupo'] ?? 'N/A') ?>
                    </span>
                </div>
                <div class="resumen-item" style="grid-column: span 2;">
                    <span class="resumen-label">Plan / Curso</span>
                    <span class="resumen-value">
                        <div style="color: #64748b; font-size: 0.8rem; margin-bottom: 2px;"><?= htmlspecialchars($matricula['plan_nombre'] ?? 'Sin Plan') ?></div>
                        <div style="color: #1e3a8a;"><?= htmlspecialchars($matricula['curso_titulo'] ?? 'Sin Curso') ?></div>
                    </span>
                </div>
                <div class="resumen-item">
                    <span class="resumen-label">Fechas</span>
                    <span class="resumen-value">
                        📅 <?= !empty($matricula['grupo_inicio']) ? date('d/m/Y', strtotime($matricula['grupo_inicio'])) : '--/--/----' ?> <br>
                        🏁 <?= !empty($matricula['grupo_fin']) ? date('d/m/Y', strtotime($matricula['grupo_fin'])) : '--/--/----' ?>
                    </span>
                </div>
            </div>

            <!-- Modo Edición (Form View) - Oculto por defecto -->
            <div id="resumen-edit-mode" style="display: none; padding-top: 15px;">
                <form method="POST">
                    <input type="hidden" name="action" value="update_datos_curso">
                    <input type="hidden" name="from_resumen" value="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    
                    <div class="resumen-grid" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Plan</label>
                            <select name="plan_id" class="form-control" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                                <option value="">Seleccione Plan</option>
                                <?php foreach($planes as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= ($matricula['matricula_plan_id'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Código grupo</label>
                            <select name="grupo_id" class="form-control" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                                <option value="">Seleccione Grupo...</option>
                                <?php foreach ($todos_grupos as $g): ?>
                                    <option value="<?= $g['id'] ?>" <?= ($matricula['grupo_id'] ?? '') == $g['id'] ? 'selected' : '' ?>>
                                        [<?= htmlspecialchars($g['curso_codigo'] ?? '') ?>] Grupo <?= htmlspecialchars($g['numero_grupo'] ?? '') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Nº de Acción</label>
                            <input type="text" name="af_num_accion" class="form-control" value="<?= htmlspecialchars($matricula['af_num_accion'] ?? '') ?>" placeholder="Ej: 0001" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                        </div>

                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Abreviatura Acción</label>
                            <input type="text" name="af_abreviatura" class="form-control" value="<?= htmlspecialchars($matricula['af_abreviatura'] ?? '') ?>" placeholder="Ej: PRUEBA26" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                        </div>

                        <div class="resumen-item" style="grid-column: span 2;">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Asignar Curso</label>
                            <select name="curso_id" class="form-control" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                                <option value="">Seleccione Curso...</option>
                                <?php foreach ($todos_cursos as $c): ?>
                                    <option value="<?= $c['id'] ?>" <?= ($matricula['af_curso_id'] ?? $matricula['curso_id'] ?? '') == $c['id'] ? 'selected' : '' ?>>
                                        [<?= htmlspecialchars($c['nombre_corto']) ?>] <?= htmlspecialchars($c['nombre_largo']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Fecha de Inicio</label>
                            <input type="date" name="grupo_inicio" class="form-control" value="<?= !empty($matricula['grupo_inicio']) ? date('Y-m-d', strtotime($matricula['grupo_inicio'])) : '' ?>" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                        </div>

                        <div class="resumen-item">
                            <label class="resumen-label" style="font-weight: 700; margin-bottom: 4px;">Fecha de Fin</label>
                            <input type="date" name="grupo_fin" class="form-control" value="<?= !empty($matricula['grupo_fin']) ? date('Y-m-d', strtotime($matricula['grupo_fin'])) : '' ?>" style="padding: 6px; font-size: 0.85rem; height: 32px;">
                        </div>
                    </div>

                    <div style="margin-top: 15px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" id="btn-cancel-resumen" class="btn-outline" style="padding: 6px 12px; font-size: 0.8rem; cursor: pointer; border-radius: 6px;">Cancelar</button>
                        <button type="submit" class="btn-modern btn-primary-modern" style="padding: 6px 16px; font-size: 0.8rem; cursor: pointer; border-radius: 6px;">💾 Guardar</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ACCIONES RÁPIDAS (Migradas del Top Bar antiguo) -->
        <div class="actions-bar">
            <button type="button" class="btn-outline" onclick="document.querySelector('.tab-btn[data-target=\'tab-docs\']').click()">📄 Documentos</button>
            <button type="button" class="btn-outline" onclick="window.location.href='incidencias.php'">⚠️ Incidencia</button>
            <button type="button" id="btn-quick-sync-moodle" class="btn-outline" onclick="syncMoodleUser()">🔄 Sincronizar Moodle</button>
            <button type="button" class="btn-outline" onclick="goToBajasSection()">📥 Notificar Baja/Aban</button>
            <button type="button" class="btn-outline" onclick="openClavesModal()">🔑 Envío Claves</button>
        </div>

        <!-- TABS MODERNOS -->
        <div class="tabs-header">
            <button class="tab-btn <?= $active_tab === 'tab-personales' ? 'active' : '' ?>" data-target="tab-personales">Datos Personales</button>
            <button class="tab-btn <?= $active_tab === 'tab-laborales' ? 'active' : '' ?>" data-target="tab-laborales">Datos Laborales</button>
            <button class="tab-btn <?= $active_tab === 'tab-curso' ? 'active' : '' ?>" data-target="tab-curso">Datos Curso</button>
            <button class="tab-btn <?= $active_tab === 'tab-docs' ? 'active' : '' ?>" data-target="tab-docs">Material y doc.</button>
            <button class="tab-btn <?= $active_tab === 'tab-seguimiento' ? 'active' : '' ?>" data-target="tab-seguimiento">Seguimiento</button>
        </div>

        <div id="tab-personales" class="tab-panel <?= $active_tab === 'tab-personales' ? '' : 'hidden' ?>">
            <form method="POST">
                <input type="hidden" name="action" value="update_datos_personales">
                
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1.5rem;">
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar Cambios
                    </button>
                </div>

                <!-- SECCIÓN: IDENTIFICACIÓN -->
                <h3 class="form-section-title">Información Básica</h3>
                <div class="grid-form">
                    <div class="form-group">
                        <label>NIF / NIE</label>
                        <input type="text" name="dni" class="form-control" value="<?= htmlspecialchars($matricula['dni'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Seguridad Social</label>
                        <input type="text" name="ss" class="form-control" value="<?= htmlspecialchars($matricula['seguridad_social'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha de Nacimiento</label>
                        <input type="date" name="fecha_nacimiento" class="form-control" value="<?= !empty($matricula['fecha_nacimiento']) ? date('Y-m-d', strtotime($matricula['fecha_nacimiento'])) : '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Sexo</label>
                        <select name="sexo" class="form-control">
                            <option value=""></option>
                            <option value="Hombre" <?= ($matricula['sexo'] ?? '') == 'Hombre' ? 'selected' : '' ?>>Hombre</option>
                            <option value="Mujer" <?= ($matricula['sexo'] ?? '') == 'Mujer' ? 'selected' : '' ?>>Mujer</option>
                        </select>
                    </div>
                </div>

                <div class="grid-form">
                    <div class="form-group">
                        <label>Nombre</label>
                        <input type="text" name="nombre" class="form-control" value="<?= htmlspecialchars($matricula['nombre'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Primer Apellido</label>
                        <input type="text" name="primer_apellido" class="form-control" value="<?= htmlspecialchars($matricula['primer_apellido'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Segundo Apellido</label>
                        <input type="text" name="segundo_apellido" class="form-control" value="<?= htmlspecialchars($matricula['segundo_apellido'] ?? '') ?>">
                    </div>
                </div>

                <!-- SECCIÓN: PERFIL -->
                <h3 class="form-section-title" style="margin-top: 2rem;">Perfil Académico / Profesional</h3>
                <div class="grid-form">
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Profesión</label>
                        <input type="text" name="profesion" class="form-control" value="<?= htmlspecialchars($matricula['profesion'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Nivel de Estudios</label>
                        <select name="estudios" class="form-control">
                            <option value=""></option>
                            <option value="Bachillerato, BUP" <?= ($matricula['estudios'] ?? '') == 'Bachillerato, BUP' ? 'selected' : '' ?>>Bachillerato, BUP</option>
                            <option value="Carnet profesional" <?= ($matricula['estudios'] ?? '') == 'Carnet profesional' ? 'selected' : '' ?>>Carnet profesional</option>
                            <option value="Certificados de Profesionalidad nivel 1" <?= ($matricula['estudios'] ?? '') == 'Certificados de Profesionalidad nivel 1' ? 'selected' : '' ?>>Certificados de Profesionalidad nivel 1</option>
                            <option value="Certificados de profesionalidad nivel 2" <?= ($matricula['estudios'] ?? '') == 'Certificados de profesionalidad nivel 2' ? 'selected' : '' ?>>Certificados de profesionalidad nivel 2</option>
                            <option value="Certificados de profesionalidad nivel 3" <?= ($matricula['estudios'] ?? '') == 'Certificados de profesionalidad nivel 3' ? 'selected' : '' ?>>Certificados de profesionalidad nivel 3</option>
                            <option value="Educación primaria" <?= ($matricula['estudios'] ?? '') == 'Educación primaria' ? 'selected' : '' ?>>Educación primaria</option>
                            <option value="Enseñanzas de escuelas oficiales de idiomas" <?= ($matricula['estudios'] ?? '') == 'Enseñanzas de escuelas oficiales de idiomas' ? 'selected' : '' ?>>Enseñanzas de escuelas oficiales de idiomas</option>
                            <option value="Especialidades en CC. Salud (residentes)" <?= ($matricula['estudios'] ?? '') == 'Especialidades en CC. Salud (residentes)' ? 'selected' : '' ?>>Especialidades en CC. Salud (residentes)</option>
                            <option value="Estudios Universitarios 1er ciclo (Diplomatura - Grados)" <?= ($matricula['estudios'] ?? '') == 'Estudios Universitarios 1er ciclo (Diplomatura - Grados)' ? 'selected' : '' ?>>Estudios Universitarios 1er ciclo (Diplomatura - Grados)</option>
                            <option value="Estudios Universitarios 2º ciclo (Licenciatura - Máster)" <?= ($matricula['estudios'] ?? '') == 'Estudios Universitarios 2º ciclo (Licenciatura - Máster)' ? 'selected' : '' ?>>Estudios Universitarios 2º ciclo (Licenciatura - Máster)</option>
                            <option value="Estudios Universitarios 3er ciclo (Doctorado)" <?= ($matricula['estudios'] ?? '') == 'Estudios Universitarios 3er ciclo (Doctorado)' ? 'selected' : '' ?>>Estudios Universitarios 3er ciclo (Doctorado)</option>
                            <option value="Formación Profesional Básica/Cualificación Profesional Inicial" <?= ($matricula['estudios'] ?? '') == 'Formación Profesional Básica/Cualificación Profesional Inicial' ? 'selected' : '' ?>>Formación Profesional Básica/Cualificación Profesional Inicial</option>
                            <option value="FP grado medio, FPI" <?= ($matricula['estudios'] ?? '') == 'FP grado medio, FPI' ? 'selected' : '' ?>>FP grado medio, FPI</option>
                            <option value="FPII" <?= ($matricula['estudios'] ?? '') == 'FPII' ? 'selected' : '' ?>>FPII</option>
                            <option value="Grados Universitarios de hasta 240 créditos" <?= ($matricula['estudios'] ?? '') == 'Grados Universitarios de hasta 240 créditos' ? 'selected' : '' ?>>Grados Universitarios de hasta 240 créditos</option>
                            <option value="Grados Universitarios de más 240 créditos" <?= ($matricula['estudios'] ?? '') == 'Grados Universitarios de más 240 créditos' ? 'selected' : '' ?>>Grados Universitarios de más 240 créditos</option>
                            <option value="Másteres Oficiales Universitarios" <?= ($matricula['estudios'] ?? '') == 'Másteres Oficiales Universitarios' ? 'selected' : '' ?>>Másteres Oficiales Universitarios</option>
                            <option value="Nivel de idioma A1 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma A1 del MCER' ? 'selected' : '' ?>>Nivel de idioma A1 del MCER</option>
                            <option value="Nivel de idioma A2 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma A2 del MCER' ? 'selected' : '' ?>>Nivel de idioma A2 del MCER</option>
                            <option value="Nivel de idioma B1 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma B1 del MCER' ? 'selected' : '' ?>>Nivel de idioma B1 del MCER</option>
                            <option value="Nivel de idioma B2 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma B2 del MCER' ? 'selected' : '' ?>>Nivel de idioma B2 del MCER</option>
                            <option value="Nivel de idioma C1 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma C1 del MCER' ? 'selected' : '' ?>>Nivel de idioma C1 del MCER</option>
                            <option value="Nivel de idioma C2 del MCER" <?= ($matricula['estudios'] ?? '') == 'Nivel de idioma C2 del MCER' ? 'selected' : '' ?>>Nivel de idioma C2 del MCER</option>
                            <option value="Otras titulaciones" <?= ($matricula['estudios'] ?? '') == 'Otras titulaciones' ? 'selected' : '' ?>>Otras titulaciones</option>
                            <option value="Segunda etapa de educación secundaria (Bachillerato, FP Grado Medio, BUP, FPI y FPII)" <?= ($matricula['estudios'] ?? '') == 'Segunda etapa de educación secundaria (Bachillerato, FP Grado Medio, BUP, FPI y FPII)' ? 'selected' : '' ?>>Segunda etapa de educación secundaria (Bachillerato, FP Grado Medio, BUP, FPI y FPII)</option>
                            <option value="Sin titulación" <?= ($matricula['estudios'] ?? '') == 'Sin titulación' ? 'selected' : '' ?>>Sin titulación</option>
                            <option value="Técnico Superior / FP grado superior y equivalente" <?= ($matricula['estudios'] ?? '') == 'Técnico Superior / FP grado superior y equivalente' ? 'selected' : '' ?>>Técnico Superior / FP grado superior y equivalente</option>
                            <option value="Título de Doctor" <?= ($matricula['estudios'] ?? '') == 'Título de Doctor' ? 'selected' : '' ?>>Título de Doctor</option>
                            <option value="Título de ESO, EGB, Graduado Escolar" <?= ($matricula['estudios'] ?? '') == 'Título de ESO, EGB, Graduado Escolar' ? 'selected' : '' ?>>Título de ESO, EGB, Graduado Escolar</option>
                            <option value="Título profesional enseñanzas música/danza; artes plásticas - diseño" <?= ($matricula['estudios'] ?? '') == 'Título profesional enseñanzas música/danza; artes plásticas - diseño' ? 'selected' : '' ?>>Título profesional enseñanzas música/danza; artes plásticas - diseño</option>
                        </select>
                    </div>
                </div>

                <!-- SECCIÓN: DIRECCIÓN -->
                <h3 class="form-section-title" style="margin-top: 2rem;">Dirección y Contacto</h3>
                <div class="grid-form">
                    <div class="form-group">
                        <label>Tipo de Vía</label>
                        <select name="tipo_via" class="form-control">
                            <option value=""></option>
                            <option value="Agregado" <?= ($matricula['tipo_via'] ?? '') == 'Agregado' ? 'selected' : '' ?>>Agregado</option>
                            <option value="Alameda" <?= ($matricula['tipo_via'] ?? '') == 'Alameda' ? 'selected' : '' ?>>Alameda</option>
                            <option value="Aldea" <?= ($matricula['tipo_via'] ?? '') == 'Aldea' ? 'selected' : '' ?>>Aldea</option>
                            <option value="Apartamento" <?= ($matricula['tipo_via'] ?? '') == 'Apartamento' ? 'selected' : '' ?>>Apartamento</option>
                            <option value="Area" <?= ($matricula['tipo_via'] ?? '') == 'Area' ? 'selected' : '' ?>>Area</option>
                            <option value="Arroyo" <?= ($matricula['tipo_via'] ?? '') == 'Arroyo' ? 'selected' : '' ?>>Arroyo</option>
                            <option value="Avenida" <?= ($matricula['tipo_via'] ?? '') == 'Avenida' ? 'selected' : '' ?>>Avenida</option>
                            <option value="Bajada" <?= ($matricula['tipo_via'] ?? '') == 'Bajada' ? 'selected' : '' ?>>Bajada</option>
                            <option value="Barranco" <?= ($matricula['tipo_via'] ?? '') == 'Barranco' ? 'selected' : '' ?>>Barranco</option>
                            <option value="Barriada" <?= ($matricula['tipo_via'] ?? '') == 'Barriada' ? 'selected' : '' ?>>Barriada</option>
                            <option value="Barrio" <?= ($matricula['tipo_via'] ?? '') == 'Barrio' ? 'selected' : '' ?>>Barrio</option>
                            <option value="Bloque" <?= ($matricula['tipo_via'] ?? '') == 'Bloque' ? 'selected' : '' ?>>Bloque</option>
                            <option value="Calle" <?= ($matricula['tipo_via'] ?? '') == 'Calle' ? 'selected' : '' ?>>Calle</option>
                            <option value="Calleja" <?= ($matricula['tipo_via'] ?? '') == 'Calleja' ? 'selected' : '' ?>>Calleja</option>
                            <option value="Camino" <?= ($matricula['tipo_via'] ?? '') == 'Camino' ? 'selected' : '' ?>>Camino</option>
                            <option value="Campa" <?= ($matricula['tipo_via'] ?? '') == 'Campa' ? 'selected' : '' ?>>Campa</option>
                            <option value="Carrera" <?= ($matricula['tipo_via'] ?? '') == 'Carrera' ? 'selected' : '' ?>>Carrera</option>
                            <option value="Carretera" <?= ($matricula['tipo_via'] ?? '') == 'Carretera' ? 'selected' : '' ?>>Carretera</option>
                            <option value="Caserio" <?= ($matricula['tipo_via'] ?? '') == 'Caserio' ? 'selected' : '' ?>>Caserio</option>
                            <option value="Chalet" <?= ($matricula['tipo_via'] ?? '') == 'Chalet' ? 'selected' : '' ?>>Chalet</option>
                            <option value="Colegio" <?= ($matricula['tipo_via'] ?? '') == 'Colegio' ? 'selected' : '' ?>>Colegio</option>
                            <option value="Colonia" <?= ($matricula['tipo_via'] ?? '') == 'Colonia' ? 'selected' : '' ?>>Colonia</option>
                            <option value="Conjunto" <?= ($matricula['tipo_via'] ?? '') == 'Conjunto' ? 'selected' : '' ?>>Conjunto</option>
                            <option value="Corregidor" <?= ($matricula['tipo_via'] ?? '') == 'Corregidor' ? 'selected' : '' ?>>Corregidor</option>
                            <option value="Cuesta" <?= ($matricula['tipo_via'] ?? '') == 'Cuesta' ? 'selected' : '' ?>>Cuesta</option>
                            <option value="Diputación" <?= ($matricula['tipo_via'] ?? '') == 'Diputación' ? 'selected' : '' ?>>Diputación</option>
                            <option value="Diseminados" <?= ($matricula['tipo_via'] ?? '') == 'Diseminados' ? 'selected' : '' ?>>Diseminados</option>
                            <option value="Edificio" <?= ($matricula['tipo_via'] ?? '') == 'Edificio' ? 'selected' : '' ?>>Edificio</option>
                            <option value="Entrada" <?= ($matricula['tipo_via'] ?? '') == 'Entrada' ? 'selected' : '' ?>>Entrada</option>
                            <option value="Escalinata" <?= ($matricula['tipo_via'] ?? '') == 'Escalinata' ? 'selected' : '' ?>>Escalinata</option>
                            <option value="Explanada" <?= ($matricula['tipo_via'] ?? '') == 'Explanada' ? 'selected' : '' ?>>Explanada</option>
                            <option value="Extramuros" <?= ($matricula['tipo_via'] ?? '') == 'Extramuros' ? 'selected' : '' ?>>Extramuros</option>
                            <option value="Extrarradio" <?= ($matricula['tipo_via'] ?? '') == 'Extrarradio' ? 'selected' : '' ?>>Extrarradio</option>
                            <option value="Ferrocarril" <?= ($matricula['tipo_via'] ?? '') == 'Ferrocarril' ? 'selected' : '' ?>>Ferrocarril</option>
                            <option value="Glorieta" <?= ($matricula['tipo_via'] ?? '') == 'Glorieta' ? 'selected' : '' ?>>Glorieta</option>
                            <option value="Gran Vía" <?= ($matricula['tipo_via'] ?? '') == 'Gran Vía' ? 'selected' : '' ?>>Gran Vía</option>
                            <option value="Grupo" <?= ($matricula['tipo_via'] ?? '') == 'Grupo' ? 'selected' : '' ?>>Grupo</option>
                            <option value="Huerta" <?= ($matricula['tipo_via'] ?? '') == 'Huerta' ? 'selected' : '' ?>>Huerta</option>
                            <option value="Jardines" <?= ($matricula['tipo_via'] ?? '') == 'Jardines' ? 'selected' : '' ?>>Jardines</option>
                            <option value="Ladera" <?= ($matricula['tipo_via'] ?? '') == 'Ladera' ? 'selected' : '' ?>>Ladera</option>
                            <option value="Lugar" <?= ($matricula['tipo_via'] ?? '') == 'Lugar' ? 'selected' : '' ?>>Lugar</option>
                            <option value="Manzana" <?= ($matricula['tipo_via'] ?? '') == 'Manzana' ? 'selected' : '' ?>>Manzana</option>
                            <option value="Masía" <?= ($matricula['tipo_via'] ?? '') == 'Masía' ? 'selected' : '' ?>>Masía</option>
                            <option value="Mercado" <?= ($matricula['tipo_via'] ?? '') == 'Mercado' ? 'selected' : '' ?>>Mercado</option>
                            <option value="Monte" <?= ($matricula['tipo_via'] ?? '') == 'Monte' ? 'selected' : '' ?>>Monte</option>
                            <option value="Muelle" <?= ($matricula['tipo_via'] ?? '') == 'Muelle' ? 'selected' : '' ?>>Muelle</option>
                            <option value="Municipio" <?= ($matricula['tipo_via'] ?? '') == 'Municipio' ? 'selected' : '' ?>>Municipio</option>
                            <option value="Parque" <?= ($matricula['tipo_via'] ?? '') == 'Parque' ? 'selected' : '' ?>>Parque</option>
                            <option value="Pasaje" <?= ($matricula['tipo_via'] ?? '') == 'Pasaje' ? 'selected' : '' ?>>Pasaje</option>
                            <option value="Passatge" <?= ($matricula['tipo_via'] ?? '') == 'Passatge' ? 'selected' : '' ?>>Passatge</option>
                            <option value="Poligono" <?= ($matricula['tipo_via'] ?? '') == 'Poligono' ? 'selected' : '' ?>>Poligono</option>
                            <option value="Ramal" <?= ($matricula['tipo_via'] ?? '') == 'Ramal' ? 'selected' : '' ?>>Ramal</option>
                            <option value="Rampa" <?= ($matricula['tipo_via'] ?? '') == 'Rampa' ? 'selected' : '' ?>>Rampa</option>
                            <option value="Riera" <?= ($matricula['tipo_via'] ?? '') == 'Riera' ? 'selected' : '' ?>>Riera</option>
                            <option value="Ronda" <?= ($matricula['tipo_via'] ?? '') == 'Ronda' ? 'selected' : '' ?>>Ronda</option>
                            <option value="Rua" <?= ($matricula['tipo_via'] ?? '') == 'Rua' ? 'selected' : '' ?>>Rua</option>
                            <option value="Salida" <?= ($matricula['tipo_via'] ?? '') == 'Salida' ? 'selected' : '' ?>>Salida</option>
                            <option value="Senda" <?= ($matricula['tipo_via'] ?? '') == 'Senda' ? 'selected' : '' ?>>Senda</option>
                            <option value="sin definir" <?= ($matricula['tipo_via'] ?? '') == 'sin definir' ? 'selected' : '' ?>>sin definir</option>
                            <option value="Solar" <?= ($matricula['tipo_via'] ?? '') == 'Solar' ? 'selected' : '' ?>>Solar</option>
                            <option value="Subida" <?= ($matricula['tipo_via'] ?? '') == 'Subida' ? 'selected' : '' ?>>Subida</option>
                            <option value="Terrenos" <?= ($matricula['tipo_via'] ?? '') == 'Terrenos' ? 'selected' : '' ?>>Terrenos</option>
                            <option value="Torrente" <?= ($matricula['tipo_via'] ?? '') == 'Torrente' ? 'selected' : '' ?>>Torrente</option>
                            <option value="Travesía" <?= ($matricula['tipo_via'] ?? '') == 'Travesía' ? 'selected' : '' ?>>Travesía</option>
                            <option value="Urbanización" <?= ($matricula['tipo_via'] ?? '') == 'Urbanización' ? 'selected' : '' ?>>Urbanización</option>
                            <option value="Vía" <?= ($matricula['tipo_via'] ?? '') == 'Vía' ? 'selected' : '' ?>>Vía</option>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Nombre de Vía</label>
                        <input type="text" name="nombre_via" class="form-control" value="<?= htmlspecialchars($matricula['nombre_via'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Nº Domicilio</label>
                        <input type="text" name="num_domicilio" class="form-control" value="<?= htmlspecialchars($matricula['num_domicilio'] ?? '') ?>">
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: repeat(4, 1fr);">
                    <div class="form-group">
                        <label>Escalera</label>
                        <input type="text" name="escalera" class="form-control" value="<?= htmlspecialchars($matricula['escalera'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Planta</label>
                        <input type="text" name="planta" class="form-control" value="<?= htmlspecialchars($matricula['planta'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Puerta</label>
                        <input type="text" name="puerta" class="form-control" value="<?= htmlspecialchars($matricula['puerta'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Código Postal</label>
                        <input type="text" name="codigo_postal" class="form-control" value="<?= htmlspecialchars($matricula['cp'] ?? '') ?>">
                    </div>
                </div>

                <div class="grid-form">
                    <div class="form-group">
                        <label>Localidad</label>
                        <input type="text" name="localidad" class="form-control" value="<?= htmlspecialchars($matricula['localidad'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Provincia</label>
                        <select name="provincia" class="form-control">
                            <option value=""></option>
                            <option value="A CORUÑA" <?= ($matricula['provincia'] ?? '') == 'A CORUÑA' ? 'selected' : '' ?>>A CORUÑA</option>
                            <option value="ALAVA" <?= ($matricula['provincia'] ?? '') == 'ALAVA' ? 'selected' : '' ?>>ALAVA</option>
                            <option value="ALBACETE" <?= ($matricula['provincia'] ?? '') == 'ALBACETE' ? 'selected' : '' ?>>ALBACETE</option>
                            <option value="ALICANTE" <?= ($matricula['provincia'] ?? '') == 'ALICANTE' ? 'selected' : '' ?>>ALICANTE</option>
                            <option value="ALMERIA" <?= ($matricula['provincia'] ?? '') == 'ALMERIA' ? 'selected' : '' ?>>ALMERIA</option>
                            <option value="ASTURIAS" <?= ($matricula['provincia'] ?? '') == 'ASTURIAS' ? 'selected' : '' ?>>ASTURIAS</option>
                            <option value="AVILA" <?= ($matricula['provincia'] ?? '') == 'AVILA' ? 'selected' : '' ?>>AVILA</option>
                            <option value="BADAJOZ" <?= ($matricula['provincia'] ?? '') == 'BADAJOZ' ? 'selected' : '' ?>>BADAJOZ</option>
                            <option value="BALEARES" <?= ($matricula['provincia'] ?? '') == 'BALEARES' ? 'selected' : '' ?>>BALEARES</option>
                            <option value="BARCELONA" <?= ($matricula['provincia'] ?? '') == 'BARCELONA' ? 'selected' : '' ?>>BARCELONA</option>
                            <option value="BURGOS" <?= ($matricula['provincia'] ?? '') == 'BURGOS' ? 'selected' : '' ?>>BURGOS</option>
                            <option value="CACERES" <?= ($matricula['provincia'] ?? '') == 'CACERES' ? 'selected' : '' ?>>CACERES</option>
                            <option value="CADIZ" <?= ($matricula['provincia'] ?? '') == 'CADIZ' ? 'selected' : '' ?>>CADIZ</option>
                            <option value="CANTABRIA" <?= ($matricula['provincia'] ?? '') == 'CANTABRIA' ? 'selected' : '' ?>>CANTABRIA</option>
                            <option value="CASTELLON" <?= ($matricula['provincia'] ?? '') == 'CASTELLON' ? 'selected' : '' ?>>CASTELLON</option>
                            <option value="CEUTA" <?= ($matricula['provincia'] ?? '') == 'CEUTA' ? 'selected' : '' ?>>CEUTA</option>
                            <option value="CIUDAD REAL" <?= ($matricula['provincia'] ?? '') == 'CIUDAD REAL' ? 'selected' : '' ?>>CIUDAD REAL</option>
                            <option value="CORDOBA" <?= ($matricula['provincia'] ?? '') == 'CORDOBA' ? 'selected' : '' ?>>CORDOBA</option>
                            <option value="CUENCA" <?= ($matricula['provincia'] ?? '') == 'CUENCA' ? 'selected' : '' ?>>CUENCA</option>
                            <option value="GIRONA" <?= ($matricula['provincia'] ?? '') == 'GIRONA' ? 'selected' : '' ?>>GIRONA</option>
                            <option value="GRANADA" <?= ($matricula['provincia'] ?? '') == 'GRANADA' ? 'selected' : '' ?>>GRANADA</option>
                            <option value="GUADALAJARA" <?= ($matricula['provincia'] ?? '') == 'GUADALAJARA' ? 'selected' : '' ?>>GUADALAJARA</option>
                            <option value="GUIPUZCOA" <?= ($matricula['provincia'] ?? '') == 'GUIPUZCOA' ? 'selected' : '' ?>>GUIPUZCOA</option>
                            <option value="HUELVA" <?= ($matricula['provincia'] ?? '') == 'HUELVA' ? 'selected' : '' ?>>HUELVA</option>
                            <option value="HUESCA" <?= ($matricula['provincia'] ?? '') == 'HUESCA' ? 'selected' : '' ?>>HUESCA</option>
                            <option value="JAEN" <?= ($matricula['provincia'] ?? '') == 'JAEN' ? 'selected' : '' ?>>JAEN</option>
                            <option value="LA RIOJA" <?= ($matricula['provincia'] ?? '') == 'LA RIOJA' ? 'selected' : '' ?>>LA RIOJA</option>
                            <option value="LAS PALMAS" <?= ($matricula['provincia'] ?? '') == 'LAS PALMAS' ? 'selected' : '' ?>>LAS PALMAS</option>
                            <option value="LEON" <?= ($matricula['provincia'] ?? '') == 'LEON' ? 'selected' : '' ?>>LEON</option>
                            <option value="LLEIDA" <?= ($matricula['provincia'] ?? '') == 'LLEIDA' ? 'selected' : '' ?>>LLEIDA</option>
                            <option value="LUGO" <?= ($matricula['provincia'] ?? '') == 'LUGO' ? 'selected' : '' ?>>LUGO</option>
                            <option value="MADRID" <?= ($matricula['provincia'] ?? '') == 'MADRID' ? 'selected' : '' ?>>MADRID</option>
                            <option value="MALAGA" <?= ($matricula['provincia'] ?? '') == 'MALAGA' ? 'selected' : '' ?>>MALAGA</option>
                            <option value="MELILLA" <?= ($matricula['provincia'] ?? '') == 'MELILLA' ? 'selected' : '' ?>>MELILLA</option>
                            <option value="MURCIA" <?= ($matricula['provincia'] ?? '') == 'MURCIA' ? 'selected' : '' ?>>MURCIA</option>
                            <option value="NAVARRA" <?= ($matricula['provincia'] ?? '') == 'NAVARRA' ? 'selected' : '' ?>>NAVARRA</option>
                            <option value="OURENSE" <?= ($matricula['provincia'] ?? '') == 'OURENSE' ? 'selected' : '' ?>>OURENSE</option>
                            <option value="PALENCIA" <?= ($matricula['provincia'] ?? '') == 'PALENCIA' ? 'selected' : '' ?>>PALENCIA</option>
                            <option value="PONTEVEDRA" <?= ($matricula['provincia'] ?? '') == 'PONTEVEDRA' ? 'selected' : '' ?>>PONTEVEDRA</option>
                            <option value="SALAMANCA" <?= ($matricula['provincia'] ?? '') == 'SALAMANCA' ? 'selected' : '' ?>>SALAMANCA</option>
                            <option value="SANTA CRUZ DE TENERIFE" <?= ($matricula['provincia'] ?? '') == 'SANTA CRUZ DE TENERIFE' ? 'selected' : '' ?>>SANTA CRUZ DE TENERIFE</option>
                            <option value="SEGOVIA" <?= ($matricula['provincia'] ?? '') == 'SEGOVIA' ? 'selected' : '' ?>>SEGOVIA</option>
                            <option value="SEVILLA" <?= ($matricula['provincia'] ?? '') == 'SEVILLA' ? 'selected' : '' ?>>SEVILLA</option>
                            <option value="SORIA" <?= ($matricula['provincia'] ?? '') == 'SORIA' ? 'selected' : '' ?>>SORIA</option>
                            <option value="TARRAGONA" <?= ($matricula['provincia'] ?? '') == 'TARRAGONA' ? 'selected' : '' ?>>TARRAGONA</option>
                            <option value="TERUEL" <?= ($matricula['provincia'] ?? '') == 'TERUEL' ? 'selected' : '' ?>>TERUEL</option>
                            <option value="TOLEDO" <?= ($matricula['provincia'] ?? '') == 'TOLEDO' ? 'selected' : '' ?>>TOLEDO</option>
                            <option value="VALENCIA" <?= ($matricula['provincia'] ?? '') == 'VALENCIA' ? 'selected' : '' ?>>VALENCIA</option>
                            <option value="VALLADOLID" <?= ($matricula['provincia'] ?? '') == 'VALLADOLID' ? 'selected' : '' ?>>VALLADOLID</option>
                            <option value="VIZCAYA" <?= ($matricula['provincia'] ?? '') == 'VIZCAYA' ? 'selected' : '' ?>>VIZCAYA</option>
                            <option value="ZAMORA" <?= ($matricula['provincia'] ?? '') == 'ZAMORA' ? 'selected' : '' ?>>ZAMORA</option>
                            <option value="ZARAGOZA" <?= ($matricula['provincia'] ?? '') == 'ZARAGOZA' ? 'selected' : '' ?>>ZARAGOZA</option>
                        </select>
                    </div>
                </div>

                <div class="grid-form">
                    <div class="form-group">
                        <label>Teléfono</label>
                        <input type="text" name="telefono" class="form-control" value="<?= htmlspecialchars($matricula['telefono'] ?? '') ?>">
                    </div>
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Correo Electrónico</label>
                        <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($matricula['email'] ?? '') ?>">
                    </div>
                </div>
            </form>
        </div>

        <div id="tab-laborales" class="tab-panel <?= $active_tab === 'tab-laborales' ? '' : 'hidden' ?>">
            <form method="POST">
                <input type="hidden" name="action" value="update_datos_laborales">
                
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1.5rem;">
                    <button type="button" class="btn-modern btn-outline" style="margin-right: 10px;">
                        Ficha Seguimiento
                    </button>
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar Registro
                    </button>
                </div>

                <h3 class="form-section-title">Datos de la Empresa</h3>
                <?php
                    $current_empresa_cif = trim((string)($matricula['empresa_cif'] ?? ''));
                    if (!empty($matricula['ultima_empresa_id'])) {
                        foreach ($empresas as $empItem) {
                            if ((int)$empItem['id'] === (int)$matricula['ultima_empresa_id']) {
                                if (!empty($empItem['cif'])) {
                                    $current_empresa_cif = trim((string)$empItem['cif']);
                                }
                                break;
                            }
                        }
                    }
                ?>
                <div class="grid-form" style="grid-template-columns: 1fr 2fr;">
                    <div class="form-group">
                        <label>CIF de la Empresa (buscar o guardar)</label>
                        <input type="text" name="empresa_cif" id="buscar_cif" class="form-control" value="<?= htmlspecialchars($current_empresa_cif) ?>" placeholder="Introduzca CIF...">
                    </div>
                    <div class="form-group">
                        <label>Empresa</label>
                        <select name="ultima_empresa_id" id="empresa_select" class="form-control">
                            <option value="" data-cif="">DESEMPLEADO [D00000001]</option>
                            <?php foreach($empresas as $emp): ?>
                                <option value="<?= $emp['id'] ?>" data-cif="<?= htmlspecialchars($emp['cif'] ?? '') ?>" <?= ($matricula['ultima_empresa_id'] ?? '') == $emp['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($emp['nombre']) ?><?= !empty($emp['cif']) ? ' [' . htmlspecialchars($emp['cif']) . ']' : '' ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="A. F. C. CONSULTING DEPORTIVO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'A. F. C. CONSULTING DEPORTIVO' ? 'selected' : '' ?>>A. F. C. CONSULTING DEPORTIVO</option>
                            <option value="ACADEMIA CERVANTES , CARLOS AMEZ LAIZ CB" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA CERVANTES , CARLOS AMEZ LAIZ CB' ? 'selected' : '' ?>>ACADEMIA CERVANTES , CARLOS AMEZ LAIZ CB</option>
                            <option value="ACADEMIA FIPP" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA FIPP' ? 'selected' : '' ?>>ACADEMIA FIPP</option>
                            <option value="ACADEMIA SOCE S.L.U." <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA SOCE S.L.U.' ? 'selected' : '' ?>>ACADEMIA SOCE S.L.U.</option>
                            <option value="ACADEMIA TECNAS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA TECNAS' ? 'selected' : '' ?>>ACADEMIA TECNAS</option>
                            <option value="ACADEMIA VIGILANT S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA VIGILANT S.L.' ? 'selected' : '' ?>>ACADEMIA VIGILANT S.L.</option>
                            <option value="ACADEMIA VISAN" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ACADEMIA VISAN' ? 'selected' : '' ?>>ACADEMIA VISAN</option>
                            <option value="ADAMS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ADAMS' ? 'selected' : '' ?>>ADAMS</option>
                            <option value="AE S. MARTIN" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AE S. MARTIN' ? 'selected' : '' ?>>AE S. MARTIN</option>
                            <option value="AEFOL EXPOELEARNING S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'AEFOL EXPOELEARNING S.L.' ? 'selected' : '' ?>>AEFOL EXPOELEARNING S.L.</option>
                            <option value="AESS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AESS' ? 'selected' : '' ?>>AESS</option>
                            <option value="AFA-FORMACION CONTINUA S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'AFA-FORMACION CONTINUA S.L.' ? 'selected' : '' ?>>AFA-FORMACION CONTINUA S.L.</option>
                            <option value="AGE" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AGE' ? 'selected' : '' ?>>AGE</option>
                            <option value="AMUSAL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AMUSAL' ? 'selected' : '' ?>>AMUSAL</option>
                            <option value="AREA FORMACION AULAS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AREA FORMACION AULAS' ? 'selected' : '' ?>>AREA FORMACION AULAS</option>
                            <option value="asimag servicios empresariales, s.l" <?= ($matricula['ultima_empresa_id'] ?? '') == 'asimag servicios empresariales, s.l' ? 'selected' : '' ?>>asimag servicios empresariales, s.l</option>
                            <option value="ASIMAG SERVICIOS EMPRESARIALES, S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'ASIMAG SERVICIOS EMPRESARIALES, S.L.' ? 'selected' : '' ?>>ASIMAG SERVICIOS EMPRESARIALES, S.L.</option>
                            <option value="Association Puerta de Alcalá" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Association Puerta de Alcalá' ? 'selected' : '' ?>>Association Puerta de Alcalá</option>
                            <option value="ATENTO TELESERVICIOS ESPAÑA, S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'ATENTO TELESERVICIOS ESPAÑA, S.A.' ? 'selected' : '' ?>>ATENTO TELESERVICIOS ESPAÑA, S.A.</option>
                            <option value="AUDEMA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AUDEMA' ? 'selected' : '' ?>>AUDEMA</option>
                            <option value="AUTOESCUELA EMERITA S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'AUTOESCUELA EMERITA S.L.' ? 'selected' : '' ?>>AUTOESCUELA EMERITA S.L.</option>
                            <option value="AVEFOR ARAGÓN DAIDA PEREZ HERNANDEZ" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AVEFOR ARAGÓN DAIDA PEREZ HERNANDEZ' ? 'selected' : '' ?>>AVEFOR ARAGÓN DAIDA PEREZ HERNANDEZ</option>
                            <option value="AVIZOR, CENTRO SUPERIOR DE FORMACIÓN EN ESTUDIOS D" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AVIZOR, CENTRO SUPERIOR DE FORMACIÓN EN ESTUDIOS D' ? 'selected' : '' ?>>AVIZOR, CENTRO SUPERIOR DE FORMACIÓN EN ESTUDIOS D</option>
                            <option value="Ayuntamiento de Cajar" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Ayuntamiento de Cajar' ? 'selected' : '' ?>>Ayuntamiento de Cajar</option>
                            <option value="AZUVIS S.C.A" <?= ($matricula['ultima_empresa_id'] ?? '') == 'AZUVIS S.C.A' ? 'selected' : '' ?>>AZUVIS S.C.A</option>
                            <option value="BODYFACTORY SOMOSAGUAS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'BODYFACTORY SOMOSAGUAS' ? 'selected' : '' ?>>BODYFACTORY SOMOSAGUAS</option>
                            <option value="BOROXSPORT CLUB SPORT" <?= ($matricula['ultima_empresa_id'] ?? '') == 'BOROXSPORT CLUB SPORT' ? 'selected' : '' ?>>BOROXSPORT CLUB SPORT</option>
                            <option value="C/ CORCEGA,371" <?= ($matricula['ultima_empresa_id'] ?? '') == 'C/ CORCEGA,371' ? 'selected' : '' ?>>C/ CORCEGA,371</option>
                            <option value="CAD-SEGURIDAD" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CAD-SEGURIDAD' ? 'selected' : '' ?>>CAD-SEGURIDAD</option>
                            <option value="CENTRO DE ENSEÑANZAS PROFESIONALES Y TECNOLOGICAS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE ENSEÑANZAS PROFESIONALES Y TECNOLOGICAS' ? 'selected' : '' ?>>CENTRO DE ENSEÑANZAS PROFESIONALES Y TECNOLOGICAS</option>
                            <option value="Centro de Estudio Arsenio Toral S.A.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'Centro de Estudio Arsenio Toral S.A.L.' ? 'selected' : '' ?>>Centro de Estudio Arsenio Toral S.A.L.</option>
                            <option value="Centro de Estudio Arsenio Toral S.A.L.. 2012" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Centro de Estudio Arsenio Toral S.A.L.. 2012' ? 'selected' : '' ?>>Centro de Estudio Arsenio Toral S.A.L.. 2012</option>
                            <option value="CENTRO DE ESTUDIOS APPA SCL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE ESTUDIOS APPA SCL' ? 'selected' : '' ?>>CENTRO DE ESTUDIOS APPA SCL</option>
                            <option value="CENTRO DE ESTUDIOS DE FORMACION ALFER" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE ESTUDIOS DE FORMACION ALFER' ? 'selected' : '' ?>>CENTRO DE ESTUDIOS DE FORMACION ALFER</option>
                            <option value="CENTRO DE ESTUDIOS DE FORMACION ALFER S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE ESTUDIOS DE FORMACION ALFER S.L.' ? 'selected' : '' ?>>CENTRO DE ESTUDIOS DE FORMACION ALFER S.L.</option>
                            <option value="CENTRO DE ESTUDIOS LA ACADEMIA CB" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE ESTUDIOS LA ACADEMIA CB' ? 'selected' : '' ?>>CENTRO DE ESTUDIOS LA ACADEMIA CB</option>
                            <option value="Centro de Estudios y Experimentación de Obras Públ" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Centro de Estudios y Experimentación de Obras Públ' ? 'selected' : '' ?>>Centro de Estudios y Experimentación de Obras Públ</option>
                            <option value="CENTRO DE FORMACION ALFER" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE FORMACION ALFER' ? 'selected' : '' ?>>CENTRO DE FORMACION ALFER</option>
                            <option value="CENTRO DE FORMACION ARSENIO JIMENO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE FORMACION ARSENIO JIMENO' ? 'selected' : '' ?>>CENTRO DE FORMACION ARSENIO JIMENO</option>
                            <option value="centro de formación oasis" <?= ($matricula['ultima_empresa_id'] ?? '') == 'centro de formación oasis' ? 'selected' : '' ?>>centro de formación oasis</option>
                            <option value="CENTRO DE FORMACION PRAXIS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE FORMACION PRAXIS' ? 'selected' : '' ?>>CENTRO DE FORMACION PRAXIS</option>
                            <option value="CENTRO DE FORMACION PRAXIS II" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO DE FORMACION PRAXIS II' ? 'selected' : '' ?>>CENTRO DE FORMACION PRAXIS II</option>
                            <option value="CENTRO EMPRESARIAL CEMEI" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CENTRO EMPRESARIAL CEMEI' ? 'selected' : '' ?>>CENTRO EMPRESARIAL CEMEI</option>
                            <option value="CEPAL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CEPAL' ? 'selected' : '' ?>>CEPAL</option>
                            <option value="CFI SEGURIDAD" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CFI SEGURIDAD' ? 'selected' : '' ?>>CFI SEGURIDAD</option>
                            <option value="CICE S.A" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CICE S.A' ? 'selected' : '' ?>>CICE S.A</option>
                            <option value="CIS-FORMACION ESPECIALIZADA SEGURIDAD-SALUD S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'CIS-FORMACION ESPECIALIZADA SEGURIDAD-SALUD S.L.' ? 'selected' : '' ?>>CIS-FORMACION ESPECIALIZADA SEGURIDAD-SALUD S.L.</option>
                            <option value="Ciudad Escuela de Formacion" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Ciudad Escuela de Formacion' ? 'selected' : '' ?>>Ciudad Escuela de Formacion</option>
                            <option value="CLUB DE GOLF GUADALMINA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CLUB DE GOLF GUADALMINA' ? 'selected' : '' ?>>CLUB DE GOLF GUADALMINA</option>
                            <option value="CLUB DE TENIS Y PADEL MONTEVERDE" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CLUB DE TENIS Y PADEL MONTEVERDE' ? 'selected' : '' ?>>CLUB DE TENIS Y PADEL MONTEVERDE</option>
                            <option value="Club Natació Barcelona" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Club Natació Barcelona' ? 'selected' : '' ?>>Club Natació Barcelona</option>
                            <option value="CLUB NAUTICO DE GANDIA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CLUB NAUTICO DE GANDIA' ? 'selected' : '' ?>>CLUB NAUTICO DE GANDIA</option>
                            <option value="COMERCIANTES DEL PONIENTE, S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'COMERCIANTES DEL PONIENTE, S.A.' ? 'selected' : '' ?>>COMERCIANTES DEL PONIENTE, S.A.</option>
                            <option value="Consultores de Formacion" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Consultores de Formacion' ? 'selected' : '' ?>>Consultores de Formacion</option>
                            <option value="CONSULTORIA Y FORMACION BALBO S.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CONSULTORIA Y FORMACION BALBO S.L' ? 'selected' : '' ?>>CONSULTORIA Y FORMACION BALBO S.L</option>
                            <option value="CONTROL DE FORMACION" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CONTROL DE FORMACION' ? 'selected' : '' ?>>CONTROL DE FORMACION</option>
                            <option value="CREATI MOMENTUM" <?= ($matricula['ultima_empresa_id'] ?? '') == 'CREATI MOMENTUM' ? 'selected' : '' ?>>CREATI MOMENTUM</option>
                            <option value="D.D. SPORT FG S.L. (CIS)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'D.D. SPORT FG S.L. (CIS)' ? 'selected' : '' ?>>D.D. SPORT FG S.L. (CIS)</option>
                            <option value="Dedalo Proyectos XYZ (Vicar)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Dedalo Proyectos XYZ (Vicar)' ? 'selected' : '' ?>>Dedalo Proyectos XYZ (Vicar)</option>
                            <option value="EDIFICIO SINDICATOS (A CORUÑA)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EDIFICIO SINDICATOS (A CORUÑA)' ? 'selected' : '' ?>>EDIFICIO SINDICATOS (A CORUÑA)</option>
                            <option value="EDITEFORMACION (Madrid)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EDITEFORMACION (Madrid)' ? 'selected' : '' ?>>EDITEFORMACION (Madrid)</option>
                            <option value="EDITEFORMACION-MERCAOLID" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EDITEFORMACION-MERCAOLID' ? 'selected' : '' ?>>EDITEFORMACION-MERCAOLID</option>
                            <option value="EDITRAIN SL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EDITRAIN SL' ? 'selected' : '' ?>>EDITRAIN SL</option>
                            <option value="EDITRAIN, S.L. (P.E.LA FINCA)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EDITRAIN, S.L. (P.E.LA FINCA)' ? 'selected' : '' ?>>EDITRAIN, S.L. (P.E.LA FINCA)</option>
                            <option value="El Ser Creativo SL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'El Ser Creativo SL' ? 'selected' : '' ?>>El Ser Creativo SL</option>
                            <option value="EL VENTAL DE OCASION S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'EL VENTAL DE OCASION S.L.' ? 'selected' : '' ?>>EL VENTAL DE OCASION S.L.</option>
                            <option value="ELOGOS, S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'ELOGOS, S.L.' ? 'selected' : '' ?>>ELOGOS, S.L.</option>
                            <option value="EMPRESA MIXTA DE SERVICIOS FUNERARIOS DE MADRID" <?= ($matricula['ultima_empresa_id'] ?? '') == 'EMPRESA MIXTA DE SERVICIOS FUNERARIOS DE MADRID' ? 'selected' : '' ?>>EMPRESA MIXTA DE SERVICIOS FUNERARIOS DE MADRID</option>
                            <option value="ENSEÑANZAS ORTHOS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ENSEÑANZAS ORTHOS' ? 'selected' : '' ?>>ENSEÑANZAS ORTHOS</option>
                            <option value="ESCUELA DE FORMACIÓN PROFESIONAL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ESCUELA DE FORMACIÓN PROFESIONAL' ? 'selected' : '' ?>>ESCUELA DE FORMACIÓN PROFESIONAL</option>
                            <option value="ESCUELA DE FORMACIÓN PROFESIONAL (Vícar)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ESCUELA DE FORMACIÓN PROFESIONAL (Vícar)' ? 'selected' : '' ?>>ESCUELA DE FORMACIÓN PROFESIONAL (Vícar)</option>
                            <option value="Escuela Internacional de Gerencia" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Escuela Internacional de Gerencia' ? 'selected' : '' ?>>Escuela Internacional de Gerencia</option>
                            <option value="ESTACION DISEÑO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ESTACION DISEÑO' ? 'selected' : '' ?>>ESTACION DISEÑO</option>
                            <option value="ESTACION DISEÑO (Antiguo)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ESTACION DISEÑO (Antiguo)' ? 'selected' : '' ?>>ESTACION DISEÑO (Antiguo)</option>
                            <option value="EUROPEANQUALITY S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'EUROPEANQUALITY S.L.' ? 'selected' : '' ?>>EUROPEANQUALITY S.L.</option>
                            <option value="F.I.P.P" <?= ($matricula['ultima_empresa_id'] ?? '') == 'F.I.P.P' ? 'selected' : '' ?>>F.I.P.P</option>
                            <option value="FEDERAC. PROV. DE MINUSVALIDOS FISICOS DE CORDOBA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FEDERAC. PROV. DE MINUSVALIDOS FISICOS DE CORDOBA' ? 'selected' : '' ?>>FEDERAC. PROV. DE MINUSVALIDOS FISICOS DE CORDOBA</option>
                            <option value="FESS LA SALLE" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FESS LA SALLE' ? 'selected' : '' ?>>FESS LA SALLE</option>
                            <option value="FONDO DE PROMOCION Y DESARROLLO PROFESIONAL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FONDO DE PROMOCION Y DESARROLLO PROFESIONAL' ? 'selected' : '' ?>>FONDO DE PROMOCION Y DESARROLLO PROFESIONAL</option>
                            <option value="FPDP" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FPDP' ? 'selected' : '' ?>>FPDP</option>
                            <option value="FPDP-VALENCIA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FPDP-VALENCIA' ? 'selected' : '' ?>>FPDP-VALENCIA</option>
                            <option value="FUNDACIÓN SAN VALERO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'FUNDACIÓN SAN VALERO' ? 'selected' : '' ?>>FUNDACIÓN SAN VALERO</option>
                            <option value="GENERAL PLAN" <?= ($matricula['ultima_empresa_id'] ?? '') == 'GENERAL PLAN' ? 'selected' : '' ?>>GENERAL PLAN</option>
                            <option value="GESTIÓN DE LA EXCELENCIA Y COACHING APLICADO A LOS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'GESTIÓN DE LA EXCELENCIA Y COACHING APLICADO A LOS' ? 'selected' : '' ?>>GESTIÓN DE LA EXCELENCIA Y COACHING APLICADO A LOS</option>
                            <option value="Gimnasio Triunfo S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'Gimnasio Triunfo S.A.' ? 'selected' : '' ?>>Gimnasio Triunfo S.A.</option>
                            <option value="Green Apple School" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Green Apple School' ? 'selected' : '' ?>>Green Apple School</option>
                            <option value="GREEN TAL S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'GREEN TAL S.A.' ? 'selected' : '' ?>>GREEN TAL S.A.</option>
                            <option value="Grupo Coremsa" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Grupo Coremsa' ? 'selected' : '' ?>>Grupo Coremsa</option>
                            <option value="GRUPO DTM CONSULTING S.L.U." <?= ($matricula['ultima_empresa_id'] ?? '') == 'GRUPO DTM CONSULTING S.L.U.' ? 'selected' : '' ?>>GRUPO DTM CONSULTING S.L.U.</option>
                            <option value="GRUPO EDNE, S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'GRUPO EDNE, S.L.' ? 'selected' : '' ?>>GRUPO EDNE, S.L.</option>
                            <option value="GRUPO SUR RECICLAJE Y FORMACIÓN S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'GRUPO SUR RECICLAJE Y FORMACIÓN S.L.' ? 'selected' : '' ?>>GRUPO SUR RECICLAJE Y FORMACIÓN S.L.</option>
                            <option value="Hotel Avenida" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Hotel Avenida' ? 'selected' : '' ?>>Hotel Avenida</option>
                            <option value="IDFO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IDFO' ? 'selected' : '' ?>>IDFO</option>
                            <option value="IFES" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES' ? 'selected' : '' ?>>IFES</option>
                            <option value="IFES ( ZARAGOZA)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES ( ZARAGOZA)' ? 'selected' : '' ?>>IFES ( ZARAGOZA)</option>
                            <option value="IFES (EUSKADI)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES (EUSKADI)' ? 'selected' : '' ?>>IFES (EUSKADI)</option>
                            <option value="IFES NAVARRA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES NAVARRA' ? 'selected' : '' ?>>IFES NAVARRA</option>
                            <option value="IFES UGT" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES UGT' ? 'selected' : '' ?>>IFES UGT</option>
                            <option value="IFES-CENTRO DE FORMACION ARSENIO JIMENO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES-CENTRO DE FORMACION ARSENIO JIMENO' ? 'selected' : '' ?>>IFES-CENTRO DE FORMACION ARSENIO JIMENO</option>
                            <option value="IFES-SEVILLA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES-SEVILLA' ? 'selected' : '' ?>>IFES-SEVILLA</option>
                            <option value="IFES-UGT (ALICANTE)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'IFES-UGT (ALICANTE)' ? 'selected' : '' ?>>IFES-UGT (ALICANTE)</option>
                            <option value="INGAFOR" <?= ($matricula['ultima_empresa_id'] ?? '') == 'INGAFOR' ? 'selected' : '' ?>>INGAFOR</option>
                            <option value="INSFORCAN, S.L CENTRO DE ESTUDIOS EMPRESARIALES" <?= ($matricula['ultima_empresa_id'] ?? '') == 'INSFORCAN, S.L CENTRO DE ESTUDIOS EMPRESARIALES' ? 'selected' : '' ?>>INSFORCAN, S.L CENTRO DE ESTUDIOS EMPRESARIALES</option>
                            <option value="Instituto Educacion Secundaria Elaios" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Instituto Educacion Secundaria Elaios' ? 'selected' : '' ?>>Instituto Educacion Secundaria Elaios</option>
                            <option value="INSTITUTO FORMACION ESTUDIOS SOCIALES" <?= ($matricula['ultima_empresa_id'] ?? '') == 'INSTITUTO FORMACION ESTUDIOS SOCIALES' ? 'selected' : '' ?>>INSTITUTO FORMACION ESTUDIOS SOCIALES</option>
                            <option value="INSTITUTO MADRILEÑO DE FORMACION S.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'INSTITUTO MADRILEÑO DE FORMACION S.L' ? 'selected' : '' ?>>INSTITUTO MADRILEÑO DE FORMACION S.L</option>
                            <option value="LA MIRADA DIGITAL" <?= ($matricula['ultima_empresa_id'] ?? '') == 'LA MIRADA DIGITAL' ? 'selected' : '' ?>>LA MIRADA DIGITAL</option>
                            <option value="LA MIRADA DIGITAL, S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'LA MIRADA DIGITAL, S.L.' ? 'selected' : '' ?>>LA MIRADA DIGITAL, S.L.</option>
                            <option value="MAREN" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MAREN' ? 'selected' : '' ?>>MAREN</option>
                            <option value="MARSDIGITAL S.L (antiguo)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MARSDIGITAL S.L (antiguo)' ? 'selected' : '' ?>>MARSDIGITAL S.L (antiguo)</option>
                            <option value="Marsdigital S.L (Granada )" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Marsdigital S.L (Granada )' ? 'selected' : '' ?>>Marsdigital S.L (Granada )</option>
                            <option value="Marsdigital S.L. (Barcelona)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Marsdigital S.L. (Barcelona)' ? 'selected' : '' ?>>Marsdigital S.L. (Barcelona)</option>
                            <option value="Marsdigital S.L. (la Mirada)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Marsdigital S.L. (la Mirada)' ? 'selected' : '' ?>>Marsdigital S.L. (la Mirada)</option>
                            <option value="MASTER (CENTRO DE ESTUDIOS - TIENDA DE INFORMATICA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MASTER (CENTRO DE ESTUDIOS - TIENDA DE INFORMATICA' ? 'selected' : '' ?>>MASTER (CENTRO DE ESTUDIOS - TIENDA DE INFORMATICA</option>
                            <option value="MBNA EUROPE BANK LIMITED ESPAÑA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MBNA EUROPE BANK LIMITED ESPAÑA' ? 'selected' : '' ?>>MBNA EUROPE BANK LIMITED ESPAÑA</option>
                            <option value="Método Consultores, S.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Método Consultores, S.L' ? 'selected' : '' ?>>Método Consultores, S.L</option>
                            <option value="METODO ESTUDIOS CONSULTORES ( ARENAL)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'METODO ESTUDIOS CONSULTORES ( ARENAL)' ? 'selected' : '' ?>>METODO ESTUDIOS CONSULTORES ( ARENAL)</option>
                            <option value="METODO ESTUDIOS CONSULTORES, S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'METODO ESTUDIOS CONSULTORES, S.L.' ? 'selected' : '' ?>>METODO ESTUDIOS CONSULTORES, S.L.</option>
                            <option value="METODO ESTUDIOS CONSULTORES,S.L (C/DIEGO)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'METODO ESTUDIOS CONSULTORES,S.L (C/DIEGO)' ? 'selected' : '' ?>>METODO ESTUDIOS CONSULTORES,S.L (C/DIEGO)</option>
                            <option value="MGI NEVA CENTROS DE FORMACION" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MGI NEVA CENTROS DE FORMACION' ? 'selected' : '' ?>>MGI NEVA CENTROS DE FORMACION</option>
                            <option value="MORTUALBA SCL ( TANATORIO MUNICIPAL ALBACETE)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'MORTUALBA SCL ( TANATORIO MUNICIPAL ALBACETE)' ? 'selected' : '' ?>>MORTUALBA SCL ( TANATORIO MUNICIPAL ALBACETE)</option>
                            <option value="OROVIDA S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'OROVIDA S.L.' ? 'selected' : '' ?>>OROVIDA S.L.</option>
                            <option value="PARCESA, PARQUES DE LA PAZ S.A" <?= ($matricula['ultima_empresa_id'] ?? '') == 'PARCESA, PARQUES DE LA PAZ S.A' ? 'selected' : '' ?>>PARCESA, PARQUES DE LA PAZ S.A</option>
                            <option value="PARCESA, PARQUES DE LA PAZ S.A ( segundo centro)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'PARCESA, PARQUES DE LA PAZ S.A ( segundo centro)' ? 'selected' : '' ?>>PARCESA, PARQUES DE LA PAZ S.A ( segundo centro)</option>
                            <option value="PARCESA, PARQUES DE LA PAZ S.A ( tercer centro)" <?= ($matricula['ultima_empresa_id'] ?? '') == 'PARCESA, PARQUES DE LA PAZ S.A ( tercer centro)' ? 'selected' : '' ?>>PARCESA, PARQUES DE LA PAZ S.A ( tercer centro)</option>
                            <option value="POLIDEPORTIVO LAS CRUCES" <?= ($matricula['ultima_empresa_id'] ?? '') == 'POLIDEPORTIVO LAS CRUCES' ? 'selected' : '' ?>>POLIDEPORTIVO LAS CRUCES</option>
                            <option value="PRODUCCIONES HINOJOSA BECERRA MEDIA2 S.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'PRODUCCIONES HINOJOSA BECERRA MEDIA2 S.L' ? 'selected' : '' ?>>PRODUCCIONES HINOJOSA BECERRA MEDIA2 S.L</option>
                            <option value="PROINTEC S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'PROINTEC S.A.' ? 'selected' : '' ?>>PROINTEC S.A.</option>
                            <option value="PROMAX S.L.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'PROMAX S.L.L' ? 'selected' : '' ?>>PROMAX S.L.L</option>
                            <option value="Remo RCNGandia" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Remo RCNGandia' ? 'selected' : '' ?>>Remo RCNGandia</option>
                            <option value="SANTAGADEA GESTIÓN S.L. ( CENTRO DE DEPORTIVO DEHESA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'SANTAGADEA GESTIÓN S.L. ( CENTRO DE DEPORTIVO DEHESA' ? 'selected' : '' ?>>SANTAGADEA GESTIÓN S.L. ( CENTRO DE DEPORTIVO DEHESA</option>
                            <option value="SEGURIDAD CERES S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'SEGURIDAD CERES S.A.' ? 'selected' : '' ?>>SEGURIDAD CERES S.A.</option>
                            <option value="SERVICIOS FUNERARIOS DE BARCELONA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'SERVICIOS FUNERARIOS DE BARCELONA' ? 'selected' : '' ?>>SERVICIOS FUNERARIOS DE BARCELONA</option>
                            <option value="SERVICIOS SECURITAS S.A." <?= ($matricula['ultima_empresa_id'] ?? '') == 'SERVICIOS SECURITAS S.A.' ? 'selected' : '' ?>>SERVICIOS SECURITAS S.A.</option>
                            <option value="Soom Management S.L" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Soom Management S.L' ? 'selected' : '' ?>>Soom Management S.L</option>
                            <option value="SQUASH GYM SIERRA S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'SQUASH GYM SIERRA S.L.' ? 'selected' : '' ?>>SQUASH GYM SIERRA S.L.</option>
                            <option value="Swiss Sports Club" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Swiss Sports Club' ? 'selected' : '' ?>>Swiss Sports Club</option>
                            <option value="TALKING ENGLISH" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TALKING ENGLISH' ? 'selected' : '' ?>>TALKING ENGLISH</option>
                            <option value="TANATORIO MONTSERRAT TRUYOLS" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO MONTSERRAT TRUYOLS' ? 'selected' : '' ?>>TANATORIO MONTSERRAT TRUYOLS</option>
                            <option value="TANATORIO MUNICIPAL CIUDAD DE VALENCIA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO MUNICIPAL CIUDAD DE VALENCIA' ? 'selected' : '' ?>>TANATORIO MUNICIPAL CIUDAD DE VALENCIA</option>
                            <option value="TANATORIO SAN LAZARO S.L." <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO SAN LAZARO S.L.' ? 'selected' : '' ?>>TANATORIO SAN LAZARO S.L.</option>
                            <option value="TANATORIO SERVICIOS FUNERARIOS SAGUNTO. FUALRUB S." <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO SERVICIOS FUNERARIOS SAGUNTO. FUALRUB S.' ? 'selected' : '' ?>>TANATORIO SERVICIOS FUNERARIOS SAGUNTO. FUALRUB S.</option>
                            <option value="TANATORIO TORRERO" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO TORRERO' ? 'selected' : '' ?>>TANATORIO TORRERO</option>
                            <option value="TANATORIO VELATORIO LUCENSES" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TANATORIO VELATORIO LUCENSES' ? 'selected' : '' ?>>TANATORIO VELATORIO LUCENSES</option>
                            <option value="Tecnas" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Tecnas' ? 'selected' : '' ?>>Tecnas</option>
                            <option value="TWENTY4HELP KNOWLEDGE SERVICE ESPAÑA" <?= ($matricula['ultima_empresa_id'] ?? '') == 'TWENTY4HELP KNOWLEDGE SERVICE ESPAÑA' ? 'selected' : '' ?>>TWENTY4HELP KNOWLEDGE SERVICE ESPAÑA</option>
                            <option value="ULTRAGYM/BODY FACTORY" <?= ($matricula['ultima_empresa_id'] ?? '') == 'ULTRAGYM/BODY FACTORY' ? 'selected' : '' ?>>ULTRAGYM/BODY FACTORY</option>
                            <option value="Universidad de Granada" <?= ($matricula['ultima_empresa_id'] ?? '') == 'Universidad de Granada' ? 'selected' : '' ?>>Universidad de Granada</option>
                            <option value="VALLADOLID 1402 S.L. ESCUELA DE SEGURIDAD" <?= ($matricula['ultima_empresa_id'] ?? '') == 'VALLADOLID 1402 S.L. ESCUELA DE SEGURIDAD' ? 'selected' : '' ?>>VALLADOLID 1402 S.L. ESCUELA DE SEGURIDAD</option>
                            <option value="vigilantes" <?= ($matricula['ultima_empresa_id'] ?? '') == 'vigilantes' ? 'selected' : '' ?>>vigilantes</option>
                        </select>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group">
                        <label>Centro de trabajo</label>
                        <div style="display: flex; gap: 10px; align-items: center;">
                            <input type="text" name="centro_trabajo" class="form-control" value="<?= htmlspecialchars($matricula['centro_trabajo'] ?? '1') ?>" style="width: 100px;">
                            <span style="font-size: 1.2rem; cursor: pointer;">📋</span>
                        </div>
                    </div>
                    <div class="form-group" style="display: flex; align-items: flex-end; padding-bottom: 0.6rem;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                            <input type="checkbox" name="no_valido" value="1" style="width: 16px; height: 16px;">
                            <span style="font-weight: 600; color: #475569;">No válido</span>
                        </label>
                    </div>
                </div>

                <h3 class="form-section-title" style="margin-top: 2rem;">Situación Laboral</h3>
                <div class="grid-form" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Colectivo</label>
                        <select name="colectivo" class="form-control">
                            <option value=""></option>
                            <option value="Administración pública" <?= ($matricula['colectivo'] ?? '') == 'Administración pública' ? 'selected' : '' ?>>Administración pública</option>
                            <option value="Cuidadores no profesionales de las personas en situación de dependencia" <?= ($matricula['colectivo'] ?? '') == 'Cuidadores no profesionales de las personas en situación de dependencia' ? 'selected' : '' ?>>Cuidadores no profesionales de las personas en situación de dependencia</option>
                            <option value="Empleado hogar" <?= ($matricula['colectivo'] ?? '') == 'Empleado hogar' ? 'selected' : '' ?>>Empleado hogar</option>
                            <option value="ERE (Art. 51 y 52 del Estatuto de los Trabajadores)" <?= ($matricula['colectivo'] ?? '') == 'ERE (Art. 51 y 52 del Estatuto de los Trabajadores)' ? 'selected' : '' ?>>ERE (Art. 51 y 52 del Estatuto de los Trabajadores)</option>
                            <option value="ERTE (Art. 47 del Estatuto de los Trabajadores)" <?= ($matricula['colectivo'] ?? '') == 'ERTE (Art. 47 del Estatuto de los Trabajadores)' ? 'selected' : '' ?>>ERTE (Art. 47 del Estatuto de los Trabajadores)</option>
                            <option value="Fijos discontinuos en periodo de no ocupación" <?= ($matricula['colectivo'] ?? '') == 'Fijos discontinuos en periodo de no ocupación' ? 'selected' : '' ?>>Fijos discontinuos en periodo de no ocupación</option>
                            <option value="Mutualistas de Colegios Profesionales no incluidos como autónomos" <?= ($matricula['colectivo'] ?? '') == 'Mutualistas de Colegios Profesionales no incluidos como autónomos' ? 'selected' : '' ?>>Mutualistas de Colegios Profesionales no incluidos como autónomos</option>
                            <option value="Persona actualmente desempleada que anteriormente ha estado en situación de ERTE." <?= ($matricula['colectivo'] ?? '') == 'Persona actualmente desempleada que anteriormente ha estado en situación de ERTE.' ? 'selected' : '' ?>>Persona actualmente desempleada que anteriormente ha estado en situación de ERTE.</option>
                            <option value="Persona que actualmente está trabajando pero que anteriormente ha estado en situación de ERTE." <?= ($matricula['colectivo'] ?? '') == 'Persona que actualmente está trabajando pero que anteriormente ha estado en situación de ERTE.' ? 'selected' : '' ?>>Persona que actualmente está trabajando pero que anteriormente ha estado en situación de ERTE.</option>
                            <option value="Régimen especial agrario por cuenta ajena" <?= ($matricula['colectivo'] ?? '') == 'Régimen especial agrario por cuenta ajena' ? 'selected' : '' ?>>Régimen especial agrario por cuenta ajena</option>
                            <option value="Régimen especial agrario por cuenta propia" <?= ($matricula['colectivo'] ?? '') == 'Régimen especial agrario por cuenta propia' ? 'selected' : '' ?>>Régimen especial agrario por cuenta propia</option>
                            <option value="Régimen especial autónomos" <?= ($matricula['colectivo'] ?? '') == 'Régimen especial autónomos' ? 'selected' : '' ?>>Régimen especial autónomos</option>
                            <option value="Régimen general" <?= ($matricula['colectivo'] ?? '') == 'Régimen general' ? 'selected' : '' ?>>Régimen general</option>
                            <option value="Regulación de empleo en periodos de no ocupación" <?= ($matricula['colectivo'] ?? '') == 'Regulación de empleo en periodos de no ocupación' ? 'selected' : '' ?>>Regulación de empleo en periodos de no ocupación</option>
                            <option value="Trabajador con contrato a tiempo parcial" <?= ($matricula['colectivo'] ?? '') == 'Trabajador con contrato a tiempo parcial' ? 'selected' : '' ?>>Trabajador con contrato a tiempo parcial</option>
                            <option value="Trabajador con contrato temporal" <?= ($matricula['colectivo'] ?? '') == 'Trabajador con contrato temporal' ? 'selected' : '' ?>>Trabajador con contrato temporal</option>
                            <option value="Trabajadores a tiempo parcial de carácter indefinido con trabajos discontinuos en sus periodos de no ocupación" <?= ($matricula['colectivo'] ?? '') == 'Trabajadores a tiempo parcial de carácter indefinido con trabajos discontinuos en sus periodos de no ocupación' ? 'selected' : '' ?>>Trabajadores a tiempo parcial de carácter indefinido con trabajos discontinuos en sus periodos de no ocupación</option>
                            <option value="Trabajadores con convenio especial con la Seguridad Social" <?= ($matricula['colectivo'] ?? '') == 'Trabajadores con convenio especial con la Seguridad Social' ? 'selected' : '' ?>>Trabajadores con convenio especial con la Seguridad Social</option>
                            <option value="Trabajadores con relaciones laborales de carácter especial que se recogen en el art.2 del Estatuto de los Trabajadores" <?= ($matricula['colectivo'] ?? '') == 'Trabajadores con relaciones laborales de carácter especial que se recogen en el art.2 del Estatuto de los Trabajadores' ? 'selected' : '' ?>>Trabajadores con relaciones laborales de carácter especial que se recogen en el art.2 del Estatuto de los Trabajadores</option>
                            <option value="Trabajadores incluidos en el Régimen especial del mar" <?= ($matricula['colectivo'] ?? '') == 'Trabajadores incluidos en el Régimen especial del mar' ? 'selected' : '' ?>>Trabajadores incluidos en el Régimen especial del mar</option>
                        </select>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: repeat(3, 1fr);">
                    <div class="form-group">
                        <label>Desempleado larga duración</label>
                        <select name="desempleado_larga_duracion" class="form-control">
                            <option value="NO" <?= ($matricula['desempleado_larga_duracion'] ?? 'NO') == 'NO' ? 'selected' : '' ?>>NO</option>
                            <option value="SI" <?= ($matricula['desempleado_larga_duracion'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Parado selección SEPE</label>
                        <select name="parado_sepe" class="form-control">
                            <option value="NO" <?= ($matricula['parado_sepe'] ?? 'NO') == 'NO' ? 'selected' : '' ?>>NO</option>
                            <option value="SI" <?= ($matricula['parado_sepe'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Conductor</label>
                        <select name="conductor" class="form-control">
                            <option value="NO" <?= ($matricula['conductor'] ?? 'NO') == 'NO' ? 'selected' : '' ?>>NO</option>
                            <option value="SI" <?= ($matricula['conductor'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                        </select>
                    </div>
                </div>

                <h3 class="form-section-title" style="margin-top: 2rem;">Ocupación y Puesto</h3>
                <div class="grid-form" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Ocupación</label>
                        <select name="ocupacion" class="form-control">
                            <option value=""></option>
                            <option value="Artesanos y trabajadores cualificados de las industrias manufactureras y la construcción" <?= ($matricula['ocupacion'] ?? '') == 'Artesanos y trabajadores cualificados de las industrias manufactureras y la construcción' ? 'selected' : '' ?>>Artesanos y trabajadores cualificados de las industrias manufactureras y la construcción</option>
                            <option value="Directores y gerentes" <?= ($matricula['ocupacion'] ?? '') == 'Directores y gerentes' ? 'selected' : '' ?>>Directores y gerentes</option>
                            <option value="Empleados contables, administrativos y otros empleados de oficina" <?= ($matricula['ocupacion'] ?? '') == 'Empleados contables, administrativos y otros empleados de oficina' ? 'selected' : '' ?>>Empleados contables, administrativos y otros empleados de oficina</option>
                            <option value="Ocupaciones elementales" <?= ($matricula['ocupacion'] ?? '') == 'Ocupaciones elementales' ? 'selected' : '' ?>>Ocupaciones elementales</option>
                            <option value="Ocupaciones militares" <?= ($matricula['ocupacion'] ?? '') == 'Ocupaciones militares' ? 'selected' : '' ?>>Ocupaciones militares</option>
                            <option value="Operadores de instalaciones y maquinaria y montadores" <?= ($matricula['ocupacion'] ?? '') == 'Operadores de instalaciones y maquinaria y montadores' ? 'selected' : '' ?>>Operadores de instalaciones y maquinaria y montadores</option>
                            <option value="Técnicos profesionales de apoyo" <?= ($matricula['ocupacion'] ?? '') == 'Técnicos profesionales de apoyo' ? 'selected' : '' ?>>Técnicos profesionales de apoyo</option>
                            <option value="Técnicos y profesionales científicos e intelectuales" <?= ($matricula['ocupacion'] ?? '') == 'Técnicos y profesionales científicos e intelectuales' ? 'selected' : '' ?>>Técnicos y profesionales científicos e intelectuales</option>
                            <option value="Trabaj. cualificado agrícola, ganadero, forestal y pesquero" <?= ($matricula['ocupacion'] ?? '') == 'Trabaj. cualificado agrícola, ganadero, forestal y pesquero' ? 'selected' : '' ?>>Trabaj. cualificado agrícola, ganadero, forestal y pesquero</option>
                            <option value="Trabaj. de restauración, personales, protección y vendedores" <?= ($matricula['ocupacion'] ?? '') == 'Trabaj. de restauración, personales, protección y vendedores' ? 'selected' : '' ?>>Trabaj. de restauración, personales, protección y vendedores</option>
                        </select>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 2fr 1fr 1fr 1fr;">
                    <div class="form-group">
                        <label>Puesto de trabajo SEPE</label>
                        <input type="text" name="puesto_sepe" class="form-control" value="<?= htmlspecialchars($matricula['puesto_sepe'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Categoría Profesional</label>
                        <select name="categoria_profesional" class="form-control">
                            <option value=""></option>
                            <option value="Directivo" <?= ($matricula['categoria_profesional'] ?? '') == 'Directivo' ? 'selected' : '' ?>>Directivo</option>
                            <option value="Mando Intermedio" <?= ($matricula['categoria_profesional'] ?? '') == 'Mando Intermedio' ? 'selected' : '' ?>>Mando Intermedio</option>
                            <option value="Técnico especializado" <?= ($matricula['categoria_profesional'] ?? '') == 'Técnico especializado' ? 'selected' : '' ?>>Técnico especializado</option>
                            <option value="Trabajador cualificado" <?= ($matricula['categoria_profesional'] ?? '') == 'Trabajador cualificado' ? 'selected' : '' ?>>Trabajador cualificado</option>
                            <option value="Trabajador no cualificado" <?= ($matricula['categoria_profesional'] ?? '') == 'Trabajador no cualificado' ? 'selected' : '' ?>>Trabajador no cualificado</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Área Funcional</label>
                        <select name="area_funcional" class="form-control">
                            <option value=""></option>
                            <option value="Administración" <?= ($matricula['area_funcional'] ?? '') == 'Administración' ? 'selected' : '' ?>>Administración</option>
                            <option value="Comercial" <?= ($matricula['area_funcional'] ?? '') == 'Comercial' ? 'selected' : '' ?>>Comercial</option>
                            <option value="Dirección" <?= ($matricula['area_funcional'] ?? '') == 'Dirección' ? 'selected' : '' ?>>Dirección</option>
                            <option value="Mantenimiento" <?= ($matricula['area_funcional'] ?? '') == 'Mantenimiento' ? 'selected' : '' ?>>Mantenimiento</option>
                            <option value="Producción" <?= ($matricula['area_funcional'] ?? '') == 'Producción' ? 'selected' : '' ?>>Producción</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Antigüedad</label>
                        <input type="date" name="antiguedad" class="form-control" value="<?= !empty($matricula['antiguedad']) ? date('Y-m-d', strtotime($matricula['antiguedad'])) : '' ?>">
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group">
                        <label>Grupo Cotización</label>
                        <select name="grupo_cotizacion" class="form-control">
                            <option value=""></option>
                            <option value="1.- Ingenieros y licenciados" <?= ($matricula['grupo_cotizacion'] ?? '') == '1.- Ingenieros y licenciados' ? 'selected' : '' ?>>1.- Ingenieros y licenciados</option>
                            <option value="2.- Ingenieros técnicos, peritos y Aytes. titulados" <?= ($matricula['grupo_cotizacion'] ?? '') == '2.- Ingenieros técnicos, peritos y Aytes. titulados' ? 'selected' : '' ?>>2.- Ingenieros técnicos, peritos y Aytes. titulados</option>
                            <option value="3.- Jefes Advos. y de taller" <?= ($matricula['grupo_cotizacion'] ?? '') == '3.- Jefes Advos. y de taller' ? 'selected' : '' ?>>3.- Jefes Advos. y de taller</option>
                            <option value="4.- Ayudantes no titulados" <?= ($matricula['grupo_cotizacion'] ?? '') == '4.- Ayudantes no titulados' ? 'selected' : '' ?>>4.- Ayudantes no titulados</option>
                            <option value="5.- Oficiales administrativos" <?= ($matricula['grupo_cotizacion'] ?? '') == '5.- Oficiales administrativos' ? 'selected' : '' ?>>5.- Oficiales administrativos</option>
                            <option value="6.- Subalternos" <?= ($matricula['grupo_cotizacion'] ?? '') == '6.- Subalternos' ? 'selected' : '' ?>>6.- Subalternos</option>
                            <option value="7.- Auxiliares administrativos" <?= ($matricula['grupo_cotizacion'] ?? '') == '7.- Auxiliares administrativos' ? 'selected' : '' ?>>7.- Auxiliares administrativos</option>
                            <option value="8.- Oficiales de primera y segunda" <?= ($matricula['grupo_cotizacion'] ?? '') == '8.- Oficiales de primera y segunda' ? 'selected' : '' ?>>8.- Oficiales de primera y segunda</option>
                            <option value="9.- Oficiales de tercera y especialistas" <?= ($matricula['grupo_cotizacion'] ?? '') == '9.- Oficiales de tercera y especialistas' ? 'selected' : '' ?>>9.- Oficiales de tercera y especialistas</option>
                            <option value="10.- Peones" <?= ($matricula['grupo_cotizacion'] ?? '') == '10.- Peones' ? 'selected' : '' ?>>10.- Peones</option>
                            <option value="11.- Trabajadores menores de 18 años" <?= ($matricula['grupo_cotizacion'] ?? '') == '11.- Trabajadores menores de 18 años' ? 'selected' : '' ?>>11.- Trabajadores menores de 18 años</option>
                            <option value="Trabajadores mayores de 18 años no cualif." <?= ($matricula['grupo_cotizacion'] ?? '') == 'Trabajadores mayores de 18 años no cualif.' ? 'selected' : '' ?>>Trabajadores mayores de 18 años no cualif.</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Contrato</label>
                        <select name="contrato" class="form-control">
                            <option value=""></option>
                            <option value="Contrato en prácticas" <?= ($matricula['contrato'] ?? '') == 'Contrato en prácticas' ? 'selected' : '' ?>>Contrato en prácticas</option>
                            <option value="Contrato formación" <?= ($matricula['contrato'] ?? '') == 'Contrato formación' ? 'selected' : '' ?>>Contrato formación</option>
                            <option value="Fijo-discontinuo" <?= ($matricula['contrato'] ?? '') == 'Fijo-discontinuo' ? 'selected' : '' ?>>Fijo-discontinuo</option>
                            <option value="Indefinido tiempo completo" <?= ($matricula['contrato'] ?? '') == 'Indefinido tiempo completo' ? 'selected' : '' ?>>Indefinido tiempo completo</option>
                            <option value="Indefinido tiempo parcial" <?= ($matricula['contrato'] ?? '') == 'Indefinido tiempo parcial' ? 'selected' : '' ?>>Indefinido tiempo parcial</option>
                            <option value="Otro" <?= ($matricula['contrato'] ?? '') == 'Otro' ? 'selected' : '' ?>>Otro</option>
                            <option value="Temporal circunstancias producc." <?= ($matricula['contrato'] ?? '') == 'Temporal circunstancias producc.' ? 'selected' : '' ?>>Temporal circunstancias producc.</option>
                            <option value="Temporal media jornada" <?= ($matricula['contrato'] ?? '') == 'Temporal media jornada' ? 'selected' : '' ?>>Temporal media jornada</option>
                            <option value="Temporal obra-servicio" <?= ($matricula['contrato'] ?? '') == 'Temporal obra-servicio' ? 'selected' : '' ?>>Temporal obra-servicio</option>
                        </select>
                    </div>
                </div>
            </form>
        </div>

        <div id="tab-curso" class="tab-panel <?= $active_tab === 'tab-curso' ? '' : 'hidden' ?>">
            <form method="POST">
                <input type="hidden" name="action" value="update_datos_curso">
                
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1.5rem;">
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar Registro
                    </button>
                </div>

                <h3 class="form-section-title">Asignación de Curso</h3>
                <div class="grid-form" style="grid-template-columns: 1fr auto;">
                    <div class="form-group" style="grid-column: 1;">
                        <label>Plan</label>
                        <select name="plan_id" class="form-control">
                            <option value="">Seleccione Plan</option>
                            <?php foreach($planes as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= ($matricula['matricula_plan_id'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="display: flex; align-items: flex-end; padding-bottom: 0.6rem; grid-column: 2;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                            <input type="checkbox" name="validar_plan" value="1" <?= !empty($matricula['validar_plan']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            <span style="font-weight: 600; color: #475569;">Validar Plan</span>
                        </label>
                    </div>
                </div>
                <div class="grid-form" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Curso</label>
                        <select name="curso_id" class="form-control">
                            <option value="">Seleccione Curso...</option>
                            <?php foreach ($todos_cursos as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= ($matricula['af_curso_id'] ?? $matricula['curso_id'] ?? '') == $c['id'] ? 'selected' : '' ?>>
                                    [<?= htmlspecialchars($c['nombre_corto']) ?>] <?= htmlspecialchars($c['nombre_largo']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr 1fr;">
                    <div class="form-group">
                        <label>Nº de Acción</label>
                        <input type="text" name="af_num_accion" class="form-control" value="<?= htmlspecialchars($matricula['af_num_accion'] ?? '') ?>" placeholder="Ej: 0001">
                    </div>
                    <div class="form-group">
                        <label>Fecha de Inicio</label>
                        <input type="date" name="grupo_inicio" class="form-control" value="<?= !empty($matricula['grupo_inicio']) ? date('Y-m-d', strtotime($matricula['grupo_inicio'])) : '' ?>">
                    </div>
                    <div class="form-group">
                        <label>Fecha de Fin</label>
                        <input type="date" name="grupo_fin" class="form-control" value="<?= !empty($matricula['grupo_fin']) ? date('Y-m-d', strtotime($matricula['grupo_fin'])) : '' ?>">
                    </div>
                </div>

                <?php
                $lista_estados_curso = [
                    'Pendiente validacion', 'Pendiente estado', 'Pendiente docu', 'Pendiente otro curso',
                    'Admitido', 'Activo', 'Reserva', 'Espera', 'Empleado en curso',
                    'Finalizado', 'Finalizado sobrante', 'Abandono', 'Baja', 'Baja por colocación',
                    'Inscrito', 'Preinscrito', 'Cancelada', 'Anulada'
                ];
                ?>
                <h3 class="form-section-title" style="margin-top: 2rem;">Seguimiento y Estado</h3>
                <div class="grid-form" style="grid-template-columns: repeat(2, 1fr);">
                    <div class="form-group">
                        <label>Comercial</label>
                        <select name="comercial_id" class="form-control">
                            <option value="">Seleccione Comercial...</option>
                            <?php foreach ($comerciales as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= ($matricula['comercial_id'] ?? '') == $c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['nombre'] . ' ' . $c['apellidos']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Estados Anteriores</label>
                        <select name="estados_anteriores" class="form-control">
                            <option value="">Seleccione...</option>
                            <?php foreach ($lista_estados_curso as $est_ant): ?>
                                <option value="<?= htmlspecialchars($est_ant) ?>" <?= strcasecmp(trim((string)($matricula['estados_anteriores'] ?? '')), $est_ant) == 0 ? 'selected' : '' ?>><?= htmlspecialchars($est_ant) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr 1fr 1fr 1fr 1fr;">
                    <div class="form-group" style="grid-column: span 1;">
                        <label style="font-size: 0.75rem;">Estados anteriores SEPE</label>
                        <select name="estados_anteriores_sepe" class="form-control">
                            <option value=""></option>
                            <?php foreach ($lista_estados_curso as $est_ant_s): ?>
                                <option value="<?= htmlspecialchars($est_ant_s) ?>" <?= strcasecmp(trim((string)($matricula['estados_anteriores_sepe'] ?? '')), $est_ant_s) == 0 ? 'selected' : '' ?>><?= htmlspecialchars($est_ant_s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column: span 1;">
                        <label>Estado nuevo</label>
                        <select name="estado_nuevo" class="form-control">
                            <option value="Pendiente validacion" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Pendiente validacion') == 0 ? 'selected' : '' ?>>Pendiente validacion</option>
                            <option value="Pendiente estado" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Pendiente estado') == 0 ? 'selected' : '' ?>>Pendiente estado</option>
                            <option value="Pendiente docu" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Pendiente docu') == 0 ? 'selected' : '' ?>>Pendiente docu</option>
                            <option value="Pendiente otro curso" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Pendiente otro curso') == 0 ? 'selected' : '' ?>>Pendiente otro curso</option>
                            <option value="Admitido" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Admitido') == 0 ? 'selected' : '' ?>>Admitido</option>
                            <option value="Activo" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Activo') == 0 ? 'selected' : '' ?>>Activo</option>
                            <option value="Reserva" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Reserva') == 0 ? 'selected' : '' ?>>Reserva</option>
                            <option value="Espera" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Espera') == 0 ? 'selected' : '' ?>>Espera</option>
                            <option value="Empleado en curso" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Empleado en curso') == 0 ? 'selected' : '' ?>>Empleado en curso</option>
                            <option value="Finalizado" <?= in_array(strtolower(trim((string)($matricula['estado'] ?? ''))), ['finalizado', 'finalizada']) ? 'selected' : '' ?>>Finalizado</option>
                            <option value="Finalizado sobrante" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Finalizado sobrante') == 0 ? 'selected' : '' ?>>Finalizado sobrante</option>
                            <option value="Abandono" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Abandono') == 0 ? 'selected' : '' ?>>Abandono</option>
                            <option value="Baja" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Baja') == 0 ? 'selected' : '' ?>>Baja</option>
                            <option value="Baja por colocación" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Baja por colocación') == 0 ? 'selected' : '' ?>>Baja por colocación</option>
                            <option value="Inscrito" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Inscrito') == 0 ? 'selected' : '' ?>>Inscrito</option>
                            <option value="Preinscrito" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Preinscrito') == 0 ? 'selected' : '' ?>>Preinscrito</option>
                            <option value="Cancelada" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Cancelada') == 0 ? 'selected' : '' ?>>Cancelada</option>
                            <option value="Anulada" <?= strcasecmp(trim((string)($matricula['estado'] ?? '')), 'Anulada') == 0 ? 'selected' : '' ?>>Anulada</option>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column: span 1;">
                        <label>Prioridad</label>
                        <input type="text" name="prioridad" class="form-control" value="<?= htmlspecialchars($matricula['prioridad'] ?? $matricula['af_prioridad'] ?? '1') ?>">
                    </div>
                    <div class="form-group" style="grid-column: span 1;">
                        <label>Estado para SEPE</label>
                        <select name="estado_sepe" class="form-control">
                            <option value="">Seleccione...</option>
                            <option value="Pendiente validacion" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Pendiente validacion') == 0 ? 'selected' : '' ?>>Pendiente validacion</option>
                            <option value="Pendiente estado" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Pendiente estado') == 0 ? 'selected' : '' ?>>Pendiente estado</option>
                            <option value="Admitido" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Admitido') == 0 ? 'selected' : '' ?>>Admitido</option>
                            <option value="Activo" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Activo') == 0 ? 'selected' : '' ?>>Activo</option>
                            <option value="Pendiente docu" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Pendiente docu') == 0 ? 'selected' : '' ?>>Pendiente docu</option>
                            <option value="Reserva" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Reserva') == 0 ? 'selected' : '' ?>>Reserva</option>
                            <option value="Espera" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Espera') == 0 ? 'selected' : '' ?>>Espera</option>
                            <option value="Empleado en curso" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Empleado en curso') == 0 ? 'selected' : '' ?>>Empleado en curso</option>
                            <option value="Finalizado" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Finalizado') == 0 ? 'selected' : '' ?>>Finalizado</option>
                            <option value="Abandono" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Abandono') == 0 ? 'selected' : '' ?>>Abandono</option>
                            <option value="Baja" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Baja') == 0 ? 'selected' : '' ?>>Baja</option>
                            <option value="Baja por colocación" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Baja por colocación') == 0 ? 'selected' : '' ?>>Baja por colocación</option>
                            <option value="Inscrito" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Inscrito') == 0 ? 'selected' : '' ?>>Inscrito</option>
                            <option value="Preinscrito" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Preinscrito') == 0 ? 'selected' : '' ?>>Preinscrito</option>
                            <option value="Cancelada" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Cancelada') == 0 ? 'selected' : '' ?>>Cancelada</option>
                            <option value="Anulada" <?= strcasecmp(trim((string)($matricula['estado_sepe'] ?? '')), 'Anulada') == 0 ? 'selected' : '' ?>>Anulada</option>
                        </select>
                    </div>
                    <div class="form-group" style="grid-column: span 1;">
                        <label>Fecha abandono</label>
                        <input type="date" name="fecha_abandono" class="form-control" value="<?= htmlspecialchars($matricula['fecha_abandono'] ?? '') ?>">
                    </div>
                    <div class="form-group" style="grid-column: span 1;">
                        <label>Exento prácticas</label>
                        <select name="exento_practicas" class="form-control">
                            <option value=""></option>
                            <option value="SI" <?= in_array(strtoupper(trim((string)($matricula['exento_practicas'] ?? ''))), ['SI', 'SÍ', '1']) ? 'selected' : '' ?>>SI</option>
                            <option value="NO" <?= in_array(strtoupper(trim((string)($matricula['exento_practicas'] ?? ''))), ['NO', '0']) ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                </div>

                <!-- Flags / Switches -->
                <div class="actions-bar" style="background: #f8fafc; padding: 1rem; border-radius: 8px; border: 1px solid #e2e8f0; display: flex; align-items: center; flex-wrap: wrap; gap: 1.5rem; margin-bottom: 2rem;">
                    <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; margin: 0; color: #1e40af; font-weight: 600;">
                        <input type="checkbox" name="enviar_mail" <?= !empty($matricula['enviar_emails']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> Enviar mail automáticos
                    </label>
                    <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; margin: 0; color: #b91c1c; font-weight: 600;">
                        <input type="checkbox" name="no_preinscrito" value="1" <?= !empty($matricula['no_preinscrito']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> No volver preinscrito
                    </label>
                    <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; margin: 0; color: #b91c1c; font-weight: 600;">
                        <input type="checkbox" name="bloqueado" <?= !empty($matricula['bloqueado']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> BLOQUEADO
                    </label>
                    <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; margin: 0; color: #b91c1c; font-weight: 600;">
                        <input type="checkbox" name="no_desmatricular" value="1" <?= !empty($matricula['no_desmatricular']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> NO DESMATRICULAR
                    </label>
                    
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <label style="font-weight: 600; font-size: 0.85rem;">CERTIFICABLES:</label>
                        <select name="certificables" class="form-control" style="width: auto; padding: 0.3rem;">
                            <option value="SI" <?= ($matricula['certificables'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                            <option value="NO" <?= ($matricula['certificables'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <label style="font-weight: 600; font-size: 0.85rem;">FACTURABLES:</label>
                        <select name="facturables" class="form-control" style="width: auto; padding: 0.3rem;">
                            <option value=""></option>
                            <option value="SI" <?= ($matricula['facturables'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                            <option value="NO" <?= ($matricula['facturables'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <label style="font-weight: 600; font-size: 0.85rem;">ANULAR para SEPE:</label>
                        <select name="anular_sepe" class="form-control" style="width: auto; padding: 0.3rem;">
                            <option value="NO" <?= ($matricula['anular_sepe'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                            <option value="SI" <?= ($matricula['anular_sepe'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                        </select>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <label style="font-weight: 600; font-size: 0.85rem;">Evaluación TIC:</label>
                        <select name="evaluacion_tic" class="form-control" style="width: auto; padding: 0.3rem;">
                            <option value=""></option>
                            <option value="SI" <?= ($matricula['evaluacion_tic'] ?? '') == 'SI' ? 'selected' : '' ?>>SI</option>
                            <option value="NO" <?= ($matricula['evaluacion_tic'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                </div>

                <div style="margin-bottom: 1.5rem;">
                    <button type="button" onclick="marcarBajaPlataforma()" class="btn-modern btn-outline" style="color: #b91c1c; border-color: #fca5a5; font-weight: 700; cursor: pointer;">
                        🔻 Marcar Estado Baja
                    </button>
                </div>

                <!-- Info Box -->
                <div style="background: #f1f5f9; padding: 1rem; border-left: 4px solid #3b82f6; border-radius: 4px; margin-bottom: 2rem; font-weight: 500; color: #334155;">
                    Este alumno ha realizado <span style="background: white; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px;">--</span> h de formación en esta convocatoria, distribuidas en <span style="background: white; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px;">--</span> cursos. (Máximo permitido: 5000 h) || Inscrito el <?= !empty($matricula['creado_en']) ? date('d/m/Y', strtotime($matricula['creado_en'])) : date('d/m/Y') ?>
                </div>

                <h3 class="form-section-title">Comentarios y Observaciones</h3>
                <div class="grid-form" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Prefiere las fechas:</label>
                        <textarea name="preferencia_fechas" class="form-control" rows="2"><?= htmlspecialchars($matricula['preferencia_fechas'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Observaciones:</label>
                        <textarea name="observaciones" class="form-control" rows="3"><?= htmlspecialchars($matricula['observaciones'] ?? '') ?></textarea>
                    </div>
                </div>

                <h3 class="form-section-title" style="margin-top: 2rem;">Grupo y Bajas</h3>
                <div class="grid-form" style="grid-template-columns: 1fr 2fr;">
                    <div class="form-group">
                        <label>Código grupo</label>
                        <select name="grupo_id" class="form-control">
                            <option value="">Seleccione Grupo...</option>
                            <?php foreach ($todos_grupos as $g): ?>
                                <option value="<?= $g['id'] ?>" <?= ($matricula['grupo_id'] ?? '') == $g['id'] ? 'selected' : '' ?>>
                                    [<?= htmlspecialchars($g['curso_codigo'] ?? '') ?>] Grupo <?= htmlspecialchars($g['numero_grupo'] ?? '') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="display: flex; align-items: center; padding-top: 1.5rem; font-weight: 600; color: #2563eb;">
                        <?= htmlspecialchars($matricula['af_abreviatura'] ?? '') ?>-G<?= htmlspecialchars($matricula['numero_grupo'] ?? '') ?>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group">
                        <label>Si el alumno causa baja o abandono en el curso, indica aquí el motivo:</label>
                        <select name="motivo_baja" class="form-control">
                            <option value=""></option>
                            <?php
                            $motivos = ["Voluntaria", "Incompatibilidad horaria", "Trabajo", "Enfermedad", "Otros"];
                            if (!empty($matricula['motivo_baja']) && !in_array($matricula['motivo_baja'], $motivos)) {
                                $motivos[] = $matricula['motivo_baja'];
                            }
                            foreach ($motivos as $m):
                            ?>
                                <option value="<?= htmlspecialchars($m) ?>" <?= ($matricula['motivo_baja'] ?? '') == $m ? 'selected' : '' ?>><?= htmlspecialchars($m) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Motivo abandono para el SEPE:</label>
                        <select name="motivo_sepe" class="form-control">
                            <option value=""></option>
                            <?php
                            $motivos_sepe = ["Baja voluntaria", "Colocación", "Incomparecencia", "Otras causas"];
                            if (!empty($matricula['motivo_sepe']) && !in_array($matricula['motivo_sepe'], $motivos_sepe)) {
                                $motivos_sepe[] = $matricula['motivo_sepe'];
                            }
                            foreach ($motivos_sepe as $ms):
                            ?>
                                <option value="<?= htmlspecialchars($ms) ?>" <?= ($matricula['motivo_sepe'] ?? '') == $ms ? 'selected' : '' ?>><?= htmlspecialchars($ms) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid-form" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Otros motivos:</label>
                        <textarea name="otros_motivos" class="form-control" rows="2"><?= htmlspecialchars($matricula['otros_motivos'] ?? '') ?></textarea>
                    </div>
                </div>

                <div class="grid-form" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group">
                        <label>Tutor:</label>
                        <select name="tutor_id" class="form-control">
                            <option value="">Seleccione Tutor...</option>
                            <?php foreach ($tutores as $t): ?>
                                <option value="<?= $t['id'] ?>" <?= ($matricula['tutor_id'] ?? '') == $t['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($t['nombre'] . ' ' . $t['apellidos']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Responsable seguimiento:</label>
                        <select name="responsable_seguimiento" class="form-control">
                            <option value="">Seleccione Responsable...</option>
                            <?php foreach ($tutores as $t): ?>
                                <option value="<?= $t['id'] ?>" <?= ($matricula['responsable_seguimiento'] ?? '') == $t['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($t['nombre'] . ' ' . $t['apellidos']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div style="margin-top: 1.5rem; display: flex; justify-content: flex-end;">
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar Registro
                    </button>
                </div>
            </form>
        </div>

        <div id="tab-docs" class="tab-panel <?= $active_tab === 'tab-docs' ? '' : 'hidden' ?>">
            <form method="POST">
                <input type="hidden" name="action" value="update_datos_docs">
                
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1.5rem;">
                    <button type="button" class="btn-modern btn-outline" style="margin-right: 10px;">
                        Ficha Seguimiento
                    </button>
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar Registro
                    </button>
                </div>

                <div style="background: #f8fafc; padding: 1.5rem; border-radius: 8px; border: 1px solid #e2e8f0; margin-bottom: 1.5rem;">
                    <div class="grid-form" style="grid-template-columns: auto auto 1fr; align-items: center; margin-bottom: 0;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; color: #1e3a8a;">
                            <input type="checkbox" name="entrega_mat_1" value="1" <?= !empty($matricula['entrega_mat_1']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> Entrega mat 1 :
                        </label>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="font-weight: 600; color: #475569;">Fechas envío:</label>
                            <select name="fechas_envio" class="form-control" style="width: auto;">
                                <option value=""></option>
                                <?php
                                $fechas_opt = [];
                                if (!empty($matricula['fechas_envio'])) {
                                    $fechas_opt[] = $matricula['fechas_envio'];
                                }
                                $today = date('Y-m-d');
                                if (!in_array($today, $fechas_opt)) {
                                    $fechas_opt[] = $today;
                                }
                                foreach ($fechas_opt as $fo):
                                ?>
                                    <option value="<?= htmlspecialchars($fo) ?>" <?= ($matricula['fechas_envio'] ?? '') == $fo ? 'selected' : '' ?>><?= htmlspecialchars($fo) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <button type="button" class="btn-modern" style="background: #fbbf24; color: #92400e; font-weight: 700; border: 1px solid #f59e0b; padding: 0.4rem 1rem;">
                                📦 Enviar Material
                            </button>
                        </div>
                    </div>
                </div>

                <div style="background: <?= $isApto ? '#eff6ff' : '#fff7ed' ?>; padding: 1.25rem 1.5rem; border-radius: 12px; border: 1px solid <?= $isApto ? '#bfdbfe' : '#fed7aa' ?>; margin-bottom: 2rem; box-shadow: 0 2px 5px rgba(0,0,0,0.03);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid <?= $isApto ? '#dbeafe' : '#ffedd5' ?>;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <strong style="font-size: 0.95rem; color: <?= $isApto ? '#1e40af' : '#9a3412' ?>;">
                                <i class="fa-solid <?= $isApto ? 'fa-graduation-cap' : 'fa-certificate' ?>"></i> Documentación de Finalización:
                            </strong>
                            <?php if ($isApto): ?>
                                <span style="background: #d1fae5; color: #065f46; font-size: 0.8rem; font-weight: 700; padding: 3px 10px; border-radius: 12px; border: 1px solid #34d399; display: inline-flex; align-items: center; gap: 5px;">
                                    <i class="fa-solid fa-circle-check"></i> CURSO FINALIZADO APTO - Corresponde Diploma
                                </span>
                            <?php else: ?>
                                <span style="background: #fee2e2; color: #991b1b; font-size: 0.8rem; font-weight: 700; padding: 3px 10px; border-radius: 12px; border: 1px solid #f87171; display: inline-flex; align-items: center; gap: 5px;">
                                    <i class="fa-solid fa-triangle-exclamation"></i> CASO NEGATIVO / NO APTO - Corresponde Certificado
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Botones de Envio y Descarga de Diploma y Certificado -->
                    <?php
                    require_once 'includes/DiplomasManager.php';
                    $envioMatricula = DiplomasManager::getUltimoEnvio($pdo, $matricula['alumno_id'], $matricula['grupo_id']);
                    ?>
                    <div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-bottom: 1.25rem;">
                        <!-- SECCIÓN DIPLOMA -->
                        <div style="display: flex; gap: 6px; align-items: center; background: white; padding: 6px 12px; border-radius: 8px; border: 1px solid <?= $isApto ? '#93c5fd' : '#cbd5e1' ?>;">
                            <span style="font-size: 0.85rem; font-weight: 700; color: #1e293b; margin-right: 4px;">Diploma:</span>
                            <button type="button" onclick="enviarDocumentoMatricula('diploma')" id="btn-env-diploma" class="btn-modern" style="background: #fbbf24; color: #78350f; font-weight: 700; border: 1px solid #f59e0b; padding: 0.4rem 0.9rem; font-size: 0.85rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                🎓 Enviar Diploma
                            </button>
                            <a href="pdf_diploma.php?alumno_id=<?= $matricula['alumno_id'] ?>&grupo_id=<?= $matricula['grupo_id'] ?>&accion_id=<?= $matricula['accion_id'] ?>&tipo=diploma" target="_blank" class="btn-modern" style="background: #2563eb; color: white; font-weight: 700; border: 1px solid #1d4ed8; padding: 0.4rem 0.9rem; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
                                ⬇️ Descargar Diploma
                            </a>
                        </div>

                        <!-- SECCIÓN CERTIFICADO -->
                        <div style="display: flex; gap: 6px; align-items: center; background: white; padding: 6px 12px; border-radius: 8px; border: 1px solid <?= !$isApto ? '#fca5a5' : '#cbd5e1' ?>;">
                            <span style="font-size: 0.85rem; font-weight: 700; color: #1e293b; margin-right: 4px;">Certificado:</span>
                            <button type="button" onclick="enviarDocumentoMatricula('certificado')" id="btn-env-certificado" class="btn-modern" style="background: #10b981; color: white; font-weight: 700; border: 1px solid #059669; padding: 0.4rem 0.9rem; font-size: 0.85rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                📜 Enviar Certificado
                            </button>
                            <a href="pdf_diploma.php?alumno_id=<?= $matricula['alumno_id'] ?>&grupo_id=<?= $matricula['grupo_id'] ?>&accion_id=<?= $matricula['accion_id'] ?>&tipo=certificado" target="_blank" class="btn-modern" style="background: #0d9488; color: white; font-weight: 700; border: 1px solid #0f766e; padding: 0.4rem 0.9rem; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
                                ⬇️ Descargar Certificado
                            </a>
                        </div>

                        <?php if ($envioMatricula): ?>
                            <a href="pdf_diploma.php?envio_id=<?= $envioMatricula['id'] ?>" target="_blank" class="btn-modern" style="background: #1e293b; color: white; border: 1px solid #0f172a; padding: 0.4rem 0.9rem; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;" title="Ver copia firmada guardada">
                                🛡️ Copia Firmada (<?= date('d/m/Y H:i', strtotime($envioMatricula['fecha_envio'])) ?>)
                            </a>
                            <a href="informe_diplomas.php?q=<?= urlencode($matricula['dni'] ?? '') ?>" target="_blank" style="font-size: 0.82rem; color: #0284c7; text-decoration: underline; font-weight: 600;">
                                Ver en Informe
                            </a>
                        <?php endif; ?>
                    </div>

                    <!-- Campos de Registro/Comunicación -->
                    <div class="grid-form" style="grid-template-columns: auto auto auto auto 1fr; align-items: center; margin-bottom: 0;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; color: #1e293b;">
                            <input type="checkbox" id="chk_diploma_entregado" name="diploma_entregado" value="1" <?= !empty($matricula['diploma_entregado']) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> Entregado:
                        </label>
                        <select id="sel_diploma_tipo" name="diploma_tipo" class="form-control" style="width: auto; font-size: 0.85rem;">
                            <option value="">-- Tipo --</option>
                            <?php
                            $tipos = ["Aprovechamiento", "Asistencia"];
                            if (!empty($matricula['diploma_tipo']) && !in_array($matricula['diploma_tipo'], $tipos)) {
                                $tipos[] = $matricula['diploma_tipo'];
                            }
                            foreach ($tipos as $t):
                            ?>
                                <option value="<?= htmlspecialchars($t) ?>" <?= ($matricula['diploma_tipo'] ?? '') == $t ? 'selected' : '' ?>><?= htmlspecialchars($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.9rem 1.1rem; align-items: end; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--v2-border, #e2e8f0);">
                        <div class="form-group">
                            <label>Comunicación</label>
                            <label for="chk_comunicado" style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid var(--v2-border-strong, #cbd5e1); background: var(--v2-surface-2, #f8fafc); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: var(--v2-ink, #0f172a); text-transform: none; margin: 0; box-sizing: border-box;">
                                <input type="checkbox" id="chk_comunicado" name="comunicado" value="1" <?= !empty($matricula['comunicado']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                                <span>Comunicado</span>
                            </label>
                        </div>
                        <div class="form-group">
                            <label>Fecha comunicación</label>
                            <input type="date" id="input_fecha_comunicacion" name="fecha_comunicacion" class="form-control" value="<?= htmlspecialchars($matricula['fecha_comunicacion'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label>Comunicación UGT</label>
                            <label for="chk_comunicado_ugt" style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid rgba(37, 99, 235, 0.35); background: rgba(37, 99, 235, 0.06); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: #1d4ed8; text-transform: none; margin: 0; box-sizing: border-box;">
                                <input type="checkbox" id="chk_comunicado_ugt" name="comunicado_ugt" value="1" <?= !empty($matricula['comunicado_ugt']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                                <span>Comunicado UGT</span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- NOMENCLATURA ESTÁNDAR DE ARCHIVOS (VISTA EN VIDEO IMG_5398) -->
                <?php
                    $std_dni = preg_replace('/[^a-zA-Z0-9]/', '', $matricula['dni'] ?? 'DNI');
                    $std_grp = preg_replace('/[^a-zA-Z0-9]/', '', $matricula['af_abreviatura'] ?? $matricula['grupo_cod'] ?? 'GRUPO');
                    if (empty($std_grp)) { $std_grp = 'GRUPO' . ($matricula['numero_grupo'] ?? '1'); }
                    
                    $file_types = [
                        'Ficha' => $std_dni . '-FCH-' . $std_grp . '.pdf',
                        'Anexo 1' => $std_dni . '-ANX-' . $std_grp . '.pdf',
                        'Recibí 1' => $std_dni . '-RCB1-' . $std_grp . '.pdf',
                        'Recibí 2' => $std_dni . '-RCB2-' . $std_grp . '.pdf',
                        'Recibí diploma' => $std_dni . '-RCBD-' . $std_grp . '.pdf',
                        'Copia diploma' => $std_dni . '-CPD-' . $std_grp . '.pdf',
                        'Encuesta' => $std_dni . '-ENC-' . $std_grp . '.pdf',
                        'Eval 0' => $std_dni . '-EVO-' . $std_grp . '.pdf',
                        'Eval 1' => $std_dni . '-EV1-' . $std_grp . '.pdf',
                        'Protección de datos' => $std_dni . '-PDD-' . $std_grp . '.pdf'
                    ];
                ?>
                <div style="background: #f0f9ff; border: 1px solid #bae6fd; padding: 1.25rem; border-radius: 8px; margin-bottom: 2rem;">
                    <h4 style="margin-top: 0; margin-bottom: 0.75rem; color: #0369a1; font-size: 0.95rem; font-weight: 700; display: flex; align-items: center; gap: 8px;">
                        📁 Nomenclatura Estándar para Archivos (Clic para copiar el nombre exacto):
                    </h4>
                    <p style="font-size: 0.8rem; color: #0284c7; margin-top: 0; margin-bottom: 1rem;">
                        Forma de nombrar los archivos para cumplimiento administrativo y almacenamiento digital:
                    </p>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 0.6rem;">
                        <?php foreach ($file_types as $label => $fname): ?>
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; background: white; padding: 0.45rem 0.8rem; border-radius: 8px; border: 1px solid #e0f2fe; font-size: 0.82rem;">
                                <span style="min-width: 0; overflow-wrap: anywhere;"><strong><?= $label ?>:</strong> <code style="color: #0369a1; font-weight: 600; background: #f8fafc; padding: 2px 6px; border-radius: 4px;"><?= $fname ?></code></span>
                                <button type="button" onclick="navigator.clipboard.writeText('<?= $fname ?>'); alert('¡Copiado!: <?= $fname ?>');" class="btn-outline" style="padding: 4px 10px; font-size: 0.75rem; border-color: #38bdf8; color: #0284c7; background: #f0f9ff; cursor: pointer; white-space: nowrap; flex-shrink: 0;">
                                    📋 Copiar
                                </button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <h3 class="form-section-title">Documentación general alumno</h3>
                <div style="background: rgba(245, 158, 11, 0.08); padding: 1.15rem 1.25rem; border-radius: 14px; border: 1px solid rgba(245, 158, 11, 0.3); margin-bottom: 1.5rem;">
                    <div class="grid-form" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); align-items: end; margin-bottom: 0;">
                        <div class="form-group">
                            <label>Nómina atrasada</label>
                            <label style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid var(--v2-border-strong, #cbd5e1); background: var(--v2-surface, #ffffff); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: var(--v2-ink, #0f172a); text-transform: none; margin: 0; box-sizing: border-box;">
                                <input type="checkbox" name="nomina_entregada" value="1" <?= !empty($matricula['nomina_entregada']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                                <span>Validar nómina atrasada</span>
                            </label>
                        </div>
                        <div class="form-group">
                            <label>Anexo 1</label>
                            <select name="anexo1_entregado" class="form-control">
                                <option value="">Seleccione...</option>
                                <option value="SI" <?= ($matricula['anexo1_entregado'] ?? '') == 'SI' ? 'selected' : '' ?>>SÍ</option>
                                <option value="NO" <?= ($matricula['anexo1_entregado'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                                <option value="PENDIENTE" <?= ($matricula['anexo1_entregado'] ?? '') == 'PENDIENTE' ? 'selected' : '' ?>>PENDIENTE</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Matrícula</label>
                            <select name="matricula_doc" class="form-control">
                                <option value="">Seleccione...</option>
                                <option value="SI" <?= ($matricula['matricula_doc'] ?? '') == 'SI' ? 'selected' : '' ?>>SÍ</option>
                                <option value="NO" <?= ($matricula['matricula_doc'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                                <option value="PENDIENTE" <?= ($matricula['matricula_doc'] ?? '') == 'PENDIENTE' ? 'selected' : '' ?>>PENDIENTE</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Validación</label>
                            <label style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid rgba(16, 185, 129, 0.4); background: rgba(16, 185, 129, 0.08); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: #047857; text-transform: none; margin: 0; box-sizing: border-box;">
                                <input type="checkbox" name="correcto" value="1" <?= !empty($matricula['correcto']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #059669; margin: 0;">
                                <span>Documentación correcta</span>
                            </label>
                        </div>
                    </div>
                </div>

                <h3 class="form-section-title">Curso presencial y evaluación final</h3>
                <div class="grid-form" style="grid-template-columns: repeat(auto-fit, minmax(185px, 1fr)); align-items: end; gap: 0.9rem 1rem;">
                    <div class="form-group">
                        <label>Material</label>
                        <label style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid var(--v2-border-strong, #cbd5e1); background: var(--v2-surface-2, #f8fafc); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: var(--v2-ink, #0f172a); text-transform: none; margin: 0; box-sizing: border-box;">
                            <input type="checkbox" name="recibi_material" value="1" <?= !empty($matricula['recibi_material']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                            <span>Recibí material</span>
                        </label>
                    </div>
                    <div class="form-group">
                        <label>Asistencia</label>
                        <label style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid var(--v2-border-strong, #cbd5e1); background: var(--v2-surface-2, #f8fafc); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: var(--v2-ink, #0f172a); text-transform: none; margin: 0; box-sizing: border-box;">
                            <input type="checkbox" name="asistencia" value="1" <?= !empty($matricula['asistencia']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                            <span>Asistencia confirmada</span>
                        </label>
                    </div>
                    <div class="form-group">
                        <label>Días que asiste</label>
                        <input type="text" name="dias_asiste" class="form-control" value="<?= htmlspecialchars($matricula['dias_asiste'] ?? '0.0') ?>">
                    </div>
                    <div class="form-group">
                        <label>Recibí diploma</label>
                        <select name="recibi_diploma" class="form-control">
                            <option value="">---</option>
                            <option value="SI" <?= ($matricula['recibi_diploma'] ?? '') == 'SI' ? 'selected' : '' ?>>SÍ</option>
                            <option value="NO" <?= ($matricula['recibi_diploma'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Copia diploma</label>
                        <select name="copia_diploma" class="form-control">
                            <option value="">---</option>
                            <option value="SI" <?= ($matricula['copia_diploma'] ?? '') == 'SI' ? 'selected' : '' ?>>SÍ</option>
                            <option value="NO" <?= ($matricula['copia_diploma'] ?? '') == 'NO' ? 'selected' : '' ?>>NO</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Evaluación Docente</label>
                        <label style="display: flex; align-items: center; gap: 9px; min-height: 40px; padding: 0 13px; border-radius: 10px; border: 1.5px solid var(--v2-border-strong, #cbd5e1); background: var(--v2-surface-2, #f8fafc); cursor: pointer; font-weight: 700; font-size: 0.84rem; color: var(--v2-ink, #0f172a); text-transform: none; margin: 0; box-sizing: border-box;">
                            <input type="checkbox" name="evaluacion_docente" value="1" <?= !empty($matricula['evaluacion_docente']) ? 'checked' : '' ?> style="width: 17px; height: 17px; accent-color: #2563eb; margin: 0;">
                            <span>Realizada</span>
                        </label>
                    </div>
                    <div class="form-group">
                        <label style="color: #047857;">Resultado Apto</label>
                        <?php $aptoVal = $matricula['apto'] ?? ''; ?>
                        <select name="apto" id="select_apto_mat" class="form-control" style="font-weight: 800; <?= $aptoVal === 'SI' ? 'border-color:#10b981; background:#ecfdf5; color:#047857;' : ($aptoVal === 'NO' ? 'border-color:#ef4444; background:#fef2f2; color:#b91c1c;' : '') ?>" onchange="this.style.borderColor=this.value==='SI'?'#10b981':(this.value==='NO'?'#ef4444':''); this.style.background=this.value==='SI'?'#ecfdf5':(this.value==='NO'?'#fef2f2':''); this.style.color=this.value==='SI'?'#047857':(this.value==='NO'?'#b91c1c':'');">
                            <option value="">Sin valorar</option>
                            <option value="SI" <?= $aptoVal == 'SI' ? 'selected' : '' ?>>✓ APTO (SÍ)</option>
                            <option value="NO" <?= $aptoVal == 'NO' ? 'selected' : '' ?>>✕ NO APTO (NO)</option>
                        </select>
                    </div>
                </div>

            </form>
        </div>

        <div id="tab-seguimiento" class="tab-panel <?= $active_tab === 'tab-seguimiento' ? '' : 'hidden' ?>">
            <form method="POST">
                <input type="hidden" name="action" value="update_datos_seguimiento">
                
                <!-- Botón de guardado y ficha de seguimiento -->
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-bottom: 1.5rem;">
                    <button type="submit" class="btn-modern btn-primary-modern">
                        💾 Guardar registro
                    </button>
                    <button type="button" class="btn-modern btn-outline" onclick="window.open('pdf_informe_seguimiento.php?matricula_id=<?= $id ?>', '_blank')" style="border-color: #cbd5e1; color: #475569;">
                        📄 Ficha Seguimiento
                    </button>
                </div>

                <!-- SECCIÓN VERDE: Envío de Claves -->
                <div style="background: #e6f4ea; border: 1px solid #a8dab5; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem;">
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 1.5rem;">
                        <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; color: #137333; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="envio_claves" value="1" <?= !empty($matricula['envio_claves']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            Envío claves:
                        </label>
                        
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="font-weight: 600; color: #137333; margin: 0;">Fecha claves:</label>
                            <input type="date" name="fecha_claves" class="form-control" value="<?= htmlspecialchars($matricula['fecha_claves'] ?? '') ?>" style="width: auto; height: 30px;">
                        </div>

                        <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; color: #137333; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="email_admision_enviado" value="1" <?= !empty($matricula['email_admision_enviado']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            E-mail admisión enviado:
                        </label>

                        <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; color: #137333; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="encuesta" value="1" <?= !empty($matricula['encuesta']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            Encuesta:
                        </label>

                        <div style="margin-left: auto;">
                            <button type="button" class="btn-modern" onclick="openClavesModal()" style="background: #2563eb; color: white; border: 1px solid #1d4ed8; font-weight: 700; padding: 0.4rem 1.2rem;">
                                Enviar Claves
                            </button>
                        </div>
                    </div>
                </div>

                <!-- SECCIÓN AMARILLA: Seguimiento distancia o teleformación -->
                <div style="background: #fffbeb; border: 1px solid #fde68a; padding: 1.5rem; border-radius: 8px; margin-bottom: 1.5rem; color: #78350f;">
                    <h4 style="margin-top: 0; margin-bottom: 1rem; color: #b91c1c; font-size: 0.95rem; font-weight: 700; border-bottom: 1px solid #fde68a; padding-bottom: 0.5rem;">
                        Seguimiento distancia o teleformación:
                    </h4>
                    
                    <!-- Fila Conectado -->
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 1.5rem; margin-bottom: 1.2rem;">
                        <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="conectado" value="1" <?= !empty($matricula['conectado']) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            Conectado:
                        </label>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="font-weight: 600; margin: 0;">Fecha:</label>
                            <input type="date" name="fecha_conectado" class="form-control" value="<?= htmlspecialchars($matricula['fecha_conectado'] ?? '') ?>" style="width: auto; height: 30px;">
                        </div>
                    </div>

                    <!-- Filas E-mails -->
                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; margin-bottom: 1.2rem;">
                        <!-- Email 1 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_1_check" value="1" <?= !empty($matricula['email_1_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail1:
                            </label>
                            <input type="date" name="email_1_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_1_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        <!-- Email 2 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_2_check" value="1" <?= !empty($matricula['email_2_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail2:
                            </label>
                            <input type="date" name="email_2_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_2_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        <!-- Email 3 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_3_check" value="1" <?= !empty($matricula['email_3_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail3:
                            </label>
                            <input type="date" name="email_3_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_3_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        <!-- Email 4 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_4_check" value="1" <?= !empty($matricula['email_4_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail4:
                            </label>
                            <input type="date" name="email_4_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_4_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        <!-- Email 5 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_5_check" value="1" <?= !empty($matricula['email_5_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail5:
                            </label>
                            <input type="date" name="email_5_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_5_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        <!-- Email 6 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_6_check" value="1" <?= !empty($matricula['email_6_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail6:
                            </label>
                            <input type="date" name="email_6_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_6_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                    </div>

                    <!-- Email 7 & Evals -->
                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; margin-bottom: 1.2rem;">
                        <!-- Email 7 -->
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 0; min-width: 80px; cursor: pointer;">
                                <input type="checkbox" name="email_7_check" value="1" <?= !empty($matricula['email_7_check']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                                E-mail7:
                            </label>
                            <input type="date" name="email_7_fecha" class="form-control" value="<?= htmlspecialchars($matricula['email_7_fecha'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                        
                        <!-- Eval Inicial -->
                        <div style="display: flex; align-items: center; gap: 8px; grid-column: span 1;">
                            <label style="font-weight: 600; margin: 0; min-width: 50px;">Eval I:</label>
                            <input type="text" name="eval_inicial" class="form-control" value="<?= htmlspecialchars($matricula['eval_inicial'] ?? '') ?>" style="width: 50px; height: 28px; text-align: center;">
                            <label style="font-weight: 500; margin: 0; font-size: 0.85rem; white-space: nowrap;">Realizada el</label>
                            <input type="date" name="fecha_eval_inicial" class="form-control" value="<?= htmlspecialchars($matricula['fecha_eval_inicial'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>

                        <!-- Eval Final -->
                        <div style="display: flex; align-items: center; gap: 8px; grid-column: span 1;">
                            <label style="font-weight: 600; margin: 0; min-width: 50px;">Eval F:</label>
                            <input type="text" name="eval_final" class="form-control" value="<?= htmlspecialchars($matricula['eval_final'] ?? '') ?>" style="width: 50px; height: 28px; text-align: center;">
                            <label style="font-weight: 500; margin: 0; font-size: 0.85rem; white-space: nowrap;">Realizada el</label>
                            <input type="date" name="fecha_eval_final" class="form-control" value="<?= htmlspecialchars($matricula['fecha_eval_final'] ?? '') ?>" style="flex: 1; height: 28px;">
                        </div>
                    </div>

                    <!-- Nota Media -->
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 1.2rem;">
                        <label style="font-weight: 600; margin: 0;">Nota media:</label>
                        <input type="text" name="nota_media" class="form-control" value="<?= htmlspecialchars($matricula['nota_media'] ?? '0') ?>" style="width: 60px; height: 28px; text-align: center;">
                    </div>

                    <!-- Connection Time Stats -->
                    <?php
                        $conn_hours = number_format(($matricula['moodle_connected_time'] ?? 0) / 3600, 2);
                        $conn_progress = number_format($matricula['moodle_progress'] ?? 0, 2);
                    ?>
                    <div style="background: #fef3c7; border: 1px solid #fcd34d; padding: 0.8rem 1rem; border-radius: 4px; font-weight: 700; margin-bottom: 1.2rem; color: #92400e;">
                        Tiempo total de conexión: <?= $conn_hours ?> h (<?= $conn_progress ?>%)
                    </div>

                    <!-- Observaciones solicitante -->
                    <div style="display: flex; flex-direction: column; gap: 6px;">
                        <label style="font-weight: 700; color: #1e3a8a;">Observaciones para el solicitante:</label>
                        <textarea name="observaciones_solicitante" class="form-control" rows="3" style="background: #f0f7ff; border: 1px solid #b9ddff; color: #1e3a8a; padding: 8px; font-size: 0.85rem;"><?= htmlspecialchars($matricula['observaciones_solicitante'] ?? '') ?></textarea>
                    </div>
                </div>

                <!-- SECCIÓN AZUL: Llamadas de seguimiento -->
                <div style="background: #eff6ff; border: 1px solid #bfdbfe; padding: 1.5rem; border-radius: 8px; margin-bottom: 1.5rem; color: #1e3a8a;">
                    <h4 style="margin-top: 0; margin-bottom: 1rem; color: #b91c1c; font-size: 0.95rem; font-weight: 700; border-bottom: 1px solid #bfdbfe; padding-bottom: 0.5rem;">
                        Llamadas de seguimiento:
                    </h4>

                    <!-- Checks & Inputs de Llamadas -->
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 1.2rem; margin-bottom: 1.2rem; font-size: 0.85rem;">
                        <label style="display: flex; align-items: center; gap: 6px; font-weight: 700; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="llamada_inicio" value="1" <?= !empty($matricula['llamada_inicio']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                            Inicio curso:
                        </label>

                        <label style="display: flex; align-items: center; gap: 6px; font-weight: 700; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="llamada_mitad" value="1" <?= !empty($matricula['llamada_mitad']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                            Mitad curso:
                        </label>

                        <label style="display: flex; align-items: center; gap: 6px; font-weight: 700; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="llamada_7dias" value="1" <?= !empty($matricula['llamada_7dias']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                            7 dias fin:
                        </label>

                        <label style="display: flex; align-items: center; gap: 6px; font-weight: 700; margin: 0; cursor: pointer;">
                            <input type="checkbox" name="llamada_cierre" value="1" <?= !empty($matricula['llamada_cierre']) ? 'checked' : '' ?> style="width: 15px; height: 15px;">
                            Llamada cierre:
                        </label>

                        <div style="display: flex; align-items: center; gap: 6px;">
                            <label style="font-weight: 700; margin: 0;">Llamada4:</label>
                            <input type="date" name="llamada_4_fecha" class="form-control" value="<?= htmlspecialchars($matricula['llamada_4_fecha'] ?? '') ?>" style="width: auto; height: 26px; font-size: 0.8rem; padding: 2px 4px;">
                        </div>

                        <div style="display: flex; align-items: center; gap: 6px;">
                            <label style="font-weight: 700; margin: 0;">Llamada5:</label>
                            <input type="date" name="llamada_5_fecha" class="form-control" value="<?= htmlspecialchars($matricula['llamada_5_fecha'] ?? '') ?>" style="width: auto; height: 26px; font-size: 0.8rem; padding: 2px 4px;">
                        </div>

                        <div style="display: flex; align-items: center; gap: 6px;">
                            <label style="font-weight: 700; margin: 0;">Llamada6:</label>
                            <input type="date" name="llamada_6_fecha" class="form-control" value="<?= htmlspecialchars($matricula['llamada_6_fecha'] ?? '') ?>" style="width: auto; height: 26px; font-size: 0.8rem; padding: 2px 4px;">
                        </div>

                        <div style="display: flex; align-items: center; gap: 6px;">
                            <label style="font-weight: 700; margin: 0;">Llamada8:</label>
                            <input type="date" name="llamada_8_fecha" class="form-control" value="<?= htmlspecialchars($matricula['llamada_8_fecha'] ?? '') ?>" style="width: auto; height: 26px; font-size: 0.8rem; padding: 2px 4px;">
                        </div>
                    </div>

                    <!-- NO PEDIR NÓMINA check -->
                    <div style="margin-bottom: 1.5rem;">
                        <label style="display: flex; flex-direction: column; font-weight: 700; color: #1e3a8a; margin: 0; cursor: pointer;">
                            <span>NO PEDIR NÓMINA:</span>
                            <input type="checkbox" name="no_pedir_nomina" value="1" <?= !empty($matricula['no_pedir_nomina']) ? 'checked' : '' ?> style="width: 16px; height: 16px; margin-top: 4px;">
                        </label>
                    </div>

                    <!-- Botones/Enlaces inferiores -->
                    <div style="display: flex; gap: 1rem; border-top: 1px solid #bfdbfe; padding-top: 1.2rem;">
                        <a href="ficha_llamada.php?matricula_id=<?= $id ?>" class="btn-modern" style="background: white; border: 1px solid #bfdbfe; color: #1e40af; font-weight: 700; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; padding: 0.5rem 1.2rem;">
                            📞 Listado de llamadas
                        </a>
                        <a href="tutorias.php?view=llamadas&alumno_id=<?= $matricula['alumno_id'] ?>" class="btn-modern" style="background: white; border: 1px solid #bfdbfe; color: #1e40af; font-weight: 700; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; padding: 0.5rem 1.2rem;">
                            💬 Comunicación con el tutor
                        </a>
                    </div>
                </div>

                <!-- Botón de guardado inferior -->
                <div style="display: flex; justify-content: center; margin-top: 2rem;">
                    <button type="submit" class="btn-modern btn-primary-modern" style="padding: 0.6rem 3rem; font-size: 1rem;">
                        Guardar registro
                    </button>
                </div>
            </form>
        </div>

    </main>
</div>

<script>
    // Tab Switching Logic
    document.addEventListener('DOMContentLoaded', () => {
        const tabBtns = document.querySelectorAll('.tab-btn');
        const tabPanels = document.querySelectorAll('.tab-panel');

        tabBtns.forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                
                // Remove active from all
                tabBtns.forEach(b => b.classList.remove('active'));
                tabPanels.forEach(p => p.classList.add('hidden'));

                // Add active to current
                btn.classList.add('active');
                const targetId = btn.getAttribute('data-target');
                const targetPanel = document.getElementById(targetId);
                if (targetPanel) {
                    targetPanel.classList.remove('hidden');
                }
            });
        });

        // Resumen Edit/View Mode toggle
        const btnEditResumen = document.getElementById('btn-edit-resumen');
        const btnCancelResumen = document.getElementById('btn-cancel-resumen');
        const resumenViewMode = document.getElementById('resumen-view-mode');
        const resumenEditMode = document.getElementById('resumen-edit-mode');

        if (btnEditResumen && btnCancelResumen && resumenViewMode && resumenEditMode) {
            btnEditResumen.addEventListener('click', (e) => {
                e.preventDefault();
                resumenViewMode.style.display = 'none';
                resumenEditMode.style.display = 'block';
                btnEditResumen.style.display = 'none';
            });

            btnCancelResumen.addEventListener('click', (e) => {
                e.preventDefault();
                resumenViewMode.style.display = 'grid';
                resumenEditMode.style.display = 'none';
                btnEditResumen.style.display = 'block';
            });
        }
    });
</script>

<!-- Modal para Enviar Claves de Acceso -->
<div id="modal-envio-claves" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 1000; justify-content: center; align-items: center; padding: 20px;">
    <div style="background: white; width: 100%; max-width: 650px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow: hidden; display: flex; flex-direction: column; animation: modalFadeIn 0.3s ease;">
        <div style="background: #1e3a8a; color: white; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.15rem; font-weight: 700; color: white;">📨 Enviar Claves de Acceso a Moodle</h3>
            <button type="button" onclick="closeClavesModal()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <div style="padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem;">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; font-size: 0.85rem;">
                <div><strong>Alumno:</strong> <span id="m-alumno-nombre">Cargando...</span></div>
                <div><strong>E-mail:</strong> <span id="m-alumno-email">Cargando...</span></div>
                <div><strong>Usuario Moodle:</strong> <span id="m-alumno-usuario">Cargando...</span></div>
                <div><strong>Contraseña:</strong> <span id="m-alumno-clave">Cargando...</span></div>
            </div>
            
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label style="font-weight: 600; color: #334155; font-size: 0.85rem; text-align: left; display: block;">Asunto del Correo:</label>
                <input type="text" id="m-correo-subject" class="form-control" style="font-family: inherit; font-size: 0.9rem;" value="Datos de Acceso al Aula Virtual - {curso}">
            </div>
            
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label style="font-weight: 600; color: #334155; font-size: 0.85rem; text-align: left; display: block;">Cuerpo del Mensaje (Soporta marcadores: {nombre}, {curso}, {url}, {usuario}, {contrasena}):</label>
                <textarea id="m-correo-body" style="height: 180px; width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px; font-family: inherit; font-size: 0.85rem; line-height: 1.4; resize: vertical;">Estimado/a {nombre},

Nos complace darte la bienvenida al curso "{curso}".

A continuación, te facilitamos tus datos de acceso al Aula Virtual:

Plataforma: {url}
Usuario: {usuario}
Contraseña: {contrasena}

Te recomendamos acceder a la plataforma lo antes posible para comenzar tu formación.

Quedamos a tu entera disposición para cualquier consulta.

Un cordial saludo,
Equipo de Soporte de Formación</textarea>
            </div>
        </div>
        <div style="background: #f1f5f9; padding: 1rem 1.5rem; display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0;">
            <button type="button" onclick="closeClavesModal()" class="btn-modern" style="background: #e2e8f0; color: #475569; border: 1px solid #cbd5e1; font-weight: 600; padding: 0.4rem 1rem;">Cancelar</button>
            <button type="button" id="btn-confirm-send-claves" onclick="sendClavesAction()" class="btn-modern btn-primary-modern" style="background: #2563eb; color: white; border: 1px solid #1d4ed8; font-weight: 600; min-width: 130px; padding: 0.4rem 1rem;">Enviar Claves</button>
        </div>
    </div>
</div>

<style>
@keyframes modalFadeIn {
    from { opacity: 0; transform: translateY(-20px); }
    to { opacity: 1; transform: translateY(0); }
}
</style>

<script>
    // Modal de envío de claves
    const modalClaves = document.getElementById('modal-envio-claves');
    
    window.openClavesModal = function() {
        const alumnoNombre = <?= json_encode(trim(($matricula['nombre'] ?? '') . ' ' . ($matricula['primer_apellido'] ?? '') . ' ' . ($matricula['segundo_apellido'] ?? ''))) ?>;
        const alumnoEmail = <?= json_encode($matricula['email'] ?? '') ?>;
        const cleanDni = <?= json_encode(!empty($matricula['dni']) ? strtolower(trim(str_replace([' ', '-', '.'], '', $matricula['dni']))) : '') ?>;
        const rawDni = <?= json_encode(!empty($matricula['dni']) ? str_replace(['-', '.', ' '], '', $matricula['dni']) : '') ?>;
        const alumnoUsuario = <?= json_encode($matricula['plat_usuario'] ?? '') ?> || cleanDni || <?= json_encode(!empty($matricula['email']) ? strtolower(explode('@', $matricula['email'])[0]) : '') ?>;
        const alumnoClave = <?= json_encode($matricula['plat_clave'] ?? '') ?> || (rawDni ? ("Edite" + rawDni + "!") : "Efp2026!");
        
        document.getElementById('m-alumno-nombre').textContent = alumnoNombre;
        document.getElementById('m-alumno-email').textContent = alumnoEmail;
        document.getElementById('m-alumno-usuario').textContent = alumnoUsuario;
        document.getElementById('m-alumno-clave').textContent = alumnoClave;
        
        modalClaves.style.display = 'flex';
    };
    
    window.closeClavesModal = function() {
        modalClaves.style.display = 'none';
    };
    
    window.sendClavesAction = function() {
        const btn = document.getElementById('btn-confirm-send-claves');
        const originalText = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Enviando...';
        
        const formData = new FormData();
        formData.append('matricula_id', '<?= $id ?>');
        formData.append('subject', document.getElementById('m-correo-subject').value);
        formData.append('body', document.getElementById('m-correo-body').value);
        
        fetch('api_send_matricula_keys.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            btn.disabled = false;
            btn.textContent = originalText;
            if (data.success) {
                alert(data.message);
                
                // Marcar el checkbox en el formulario principal
                const checkboxClaves = document.querySelector('input[name="envio_claves"]');
                if (checkboxClaves) checkboxClaves.checked = true;
                
                // Actualizar la fecha del input fecha_claves
                const inputFecha = document.querySelector('input[name="fecha_claves"]');
                if (inputFecha) inputFecha.value = data.fecha_claves;
                
                closeClavesModal();
            } else {
                alert('Error: ' + data.error);
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.textContent = originalText;
            alert('Error de red al intentar enviar las claves.');
        });
    };

    // Ir a la sección de Bajas y resaltar
    window.goToBajasSection = function() {
        // Cambiar a Datos Curso (donde se gestiona el estado y motivo de baja)
        const tabCursoBtn = document.querySelector('.tab-btn[data-target="tab-curso"]');
        if (tabCursoBtn) tabCursoBtn.click();
        
        setTimeout(() => {
            const selectEstado = document.querySelector('select[name="estado_nuevo"]');
            const selectBaja = document.querySelector('select[name="motivo_baja"]');
            if (selectEstado) {
                selectEstado.focus();
                selectEstado.style.outline = '3px solid #ef4444';
                setTimeout(() => { selectEstado.style.outline = ''; }, 3000);
            }
            if (selectBaja) {
                selectBaja.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }, 100);
    };

    // Marcar alumno en Baja
    window.marcarBajaPlataforma = function() {
        const selectEstado = document.querySelector('select[name="estado_nuevo"]');
        if (selectEstado) {
            selectEstado.value = 'Baja';
            selectEstado.style.outline = '3px solid #ef4444';
            setTimeout(() => { selectEstado.style.outline = ''; }, 3000);
        }
        const inputFecha = document.querySelector('input[name="fecha_abandono"]');
        if (inputFecha && !inputFecha.value) {
            inputFecha.value = new Date().toISOString().split('T')[0];
        }
        const selectMotivo = document.querySelector('select[name="motivo_baja"]');
        if (selectMotivo && !selectMotivo.value) {
            selectMotivo.focus();
        }
        alert('Se ha seleccionado el estado "BAJA". Selecciona el motivo si lo deseas y haz clic en "💾 Guardar Registro" para confirmar.');
    };

    // Sincronizar usuario y matrícula con Moodle
    window.syncMoodleUser = function() {
        const btn = document.getElementById('btn-quick-sync-moodle');
        const originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '🔄 Sincronizando...';

        const formData = new FormData();
        formData.append('matricula_id', '<?= $id ?>');

        fetch('api_sync_moodle_user.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            alert(data.message || data.error);
            if (data.success) {
                // Recargar para ver los datos de acceso actualizados en la ficha si corresponde
                window.location.reload();
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            alert('Error de red al sincronizar con Moodle.');
        });
    };

    // Enviar diploma o certificado manualmente por AJAX
    window.enviarDocumentoMatricula = function(tipo) {
        const isDiploma = (tipo === 'diploma');
        const labelDoc = isDiploma ? 'Diploma de Aprovechamiento' : 'Certificado de Asistencia';
        
        if (!confirm(`¿Deseas enviar el ${labelDoc} al alumno por correo electrónico?`)) {
            return;
        }
        
        const btn = document.getElementById(isDiploma ? 'btn-env-diploma' : 'btn-env-certificado');
        const originalText = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '⌛ Enviando...';
        }
        
        const formData = new FormData();
        formData.append('matricula_id', '<?= $id ?>');
        formData.append('tipo', tipo);
        
        fetch('api_send_diplomas.php', {
            method: 'POST',
            body: formData
        })
        .then(r => r.json())
        .then(data => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
            
            if (data.success) {
                alert('✅ ' + (data.message || `${labelDoc} enviado correctamente.`));
                
                // Actualizar checkboxes y campos en UI
                const chkEntregado = document.getElementById('chk_diploma_entregado');
                if (chkEntregado) chkEntregado.checked = true;
                
                const selTipo = document.getElementById('sel_diploma_tipo');
                if (selTipo) selTipo.value = isDiploma ? 'Aprovechamiento' : 'Asistencia';
                
                const chkComunicado = document.getElementById('chk_comunicado');
                if (chkComunicado) chkComunicado.checked = true;
                
                const inputFecha = document.getElementById('input_fecha_comunicacion');
                if (inputFecha) inputFecha.value = new Date().toISOString().split('T')[0];
            } else {
                alert('❌ Error al enviar: ' + (data.message || data.error || 'Ocurrió un problema en el servidor.'));
            }
        })
        .catch(err => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
            alert('❌ Error de red al enviar el correo.');
        });
    };

    // Sincronización bidireccional CIF <-> Empresa en Datos Laborales
    (function() {
        const cifInput = document.getElementById('buscar_cif');
        const empSelect = document.getElementById('empresa_select');
        if (!cifInput || !empSelect) return;
        const norm = v => (v || '').toUpperCase().replace(/[^A-Z0-9]/g, '');

        empSelect.addEventListener('change', function() {
            const opt = empSelect.options[empSelect.selectedIndex];
            if (opt && opt.hasAttribute('data-cif')) {
                cifInput.value = opt.getAttribute('data-cif') || '';
            }
        });

        cifInput.addEventListener('input', function() {
            const q = norm(cifInput.value);
            if (q.length < 7) return;
            for (let i = 0; i < empSelect.options.length; i++) {
                const oc = norm(empSelect.options[i].getAttribute('data-cif'));
                if (oc && oc === q) {
                    empSelect.selectedIndex = i;
                    break;
                }
            }
        });
    })();
</script>

</body>
</html>