<?php
// ficha_alumno.php - Perfil Exclusivo para Alumnos
require_once 'includes/auth.php';
require_once 'includes/moodle_api.php';
$moodle = new MoodleAPI($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_COORD, ROLE_PRACTICAS])) {
    header("Location: dashboard.php");
    exit();
}
$is_comercial = has_permission([ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]);

$id = $_GET['id'] ?? null;
if (!$id) {
    header("Location: alumnos.php");
    exit();
}

// 0. Migración automática: Asegurar que todas las columnas del Anexo I existan en `alumnos` y `empresas`
try {
    $checkColumn = $pdo->query("SHOW COLUMNS FROM `documentos_alumno` LIKE 'accion_id'")->fetch();
    if (!$checkColumn) {
        $pdo->exec("ALTER TABLE `documentos_alumno` ADD COLUMN `accion_id` INT(11) DEFAULT NULL AFTER `usuario_id`");
    }
    $alColsExisting = $pdo->query("SHOW COLUMNS FROM `alumnos`")->fetchAll(PDO::FETCH_COLUMN);
    $anexoAlumnoCols = [
        'foto'                        => "VARCHAR(255) DEFAULT NULL",
        'discapacidad'                => "TINYINT(1) DEFAULT 0",
        'estudios'                    => "VARCHAR(150) DEFAULT NULL",
        'otra_titulacion'             => "VARCHAR(100) DEFAULT NULL",
        'otra_titulacion_especificar' => "VARCHAR(150) DEFAULT NULL",
        'grupo_cotizacion'            => "VARCHAR(50) DEFAULT NULL",
        'categoria_profesional'       => "VARCHAR(100) DEFAULT NULL",
        'area_funcional'              => "VARCHAR(100) DEFAULT NULL",
        'ocupacion_cno'               => "VARCHAR(10) DEFAULT NULL",
        'situacion_laboral'           => "VARCHAR(100) DEFAULT NULL",
        'situacion_laboral_codigo'    => "VARCHAR(20) DEFAULT NULL",
        'entidad_trabaja'             => "VARCHAR(255) DEFAULT NULL",
        'empresa_razon_social'        => "VARCHAR(255) DEFAULT NULL",
        'empresa_cif'                 => "VARCHAR(50) DEFAULT NULL",
        'empresa_tamano'              => "VARCHAR(50) DEFAULT NULL",
        'empresa_sector'              => "VARCHAR(200) DEFAULT NULL",
        'empresa_convenio'            => "VARCHAR(255) DEFAULT NULL",
        'empresa_domicilio'           => "VARCHAR(255) DEFAULT NULL",
        'empresa_localidad'           => "VARCHAR(150) DEFAULT NULL",
        'empresa_cp'                  => "VARCHAR(20) DEFAULT NULL",
        'anexo_expediente'            => "VARCHAR(100) DEFAULT NULL",
        'anexo_sector_programa'       => "VARCHAR(200) DEFAULT NULL",
        'anexo_entidad_solicitante'   => "VARCHAR(200) DEFAULT NULL",
        'anexo_accion_formativa'      => "VARCHAR(255) DEFAULT NULL",
        'anexo_lugar_firma'           => "VARCHAR(150) DEFAULT NULL",
        'anexo_dia_firma'             => "VARCHAR(10) DEFAULT NULL",
        'anexo_mes_firma'             => "VARCHAR(40) DEFAULT NULL",
        'anexo_anio_firma'            => "VARCHAR(10) DEFAULT NULL",
        'anexo_fecha_firma'           => "DATE DEFAULT NULL",
        'anexo_firmado'               => "TINYINT(1) DEFAULT 1",
        'anexo_csv'                   => "VARCHAR(150) DEFAULT NULL",
        'anexo_firmante'              => "VARCHAR(255) DEFAULT NULL"
    ];
    foreach ($anexoAlumnoCols as $cName => $cDef) {
        if (!in_array($cName, $alColsExisting)) {
            $pdo->exec("ALTER TABLE `alumnos` ADD COLUMN `$cName` $cDef");
        }
    }

    $empColsExisting = $pdo->query("SHOW COLUMNS FROM `empresas`")->fetchAll(PDO::FETCH_COLUMN);
    $anexoEmpresaCols = [
        'cif'                 => "VARCHAR(50) DEFAULT NULL",
        'domicilio'           => "VARCHAR(255) DEFAULT NULL",
        'localidad'           => "VARCHAR(150) DEFAULT NULL",
        'cp'                  => "VARCHAR(20) DEFAULT NULL",
        'tamano_empresa'      => "VARCHAR(50) DEFAULT NULL",
        'sector_actividad'    => "VARCHAR(200) DEFAULT NULL",
        'convenio_aplicacion' => "VARCHAR(255) DEFAULT NULL"
    ];
    foreach ($anexoEmpresaCols as $cName => $cDef) {
        if (!in_array($cName, $empColsExisting)) {
            $pdo->exec("ALTER TABLE `empresas` ADD COLUMN `$cName` $cDef");
        }
    }
} catch (Exception $e) {
    // Ignorar errores silenciosamente en producción
}

// 1. Obtener datos del alumno combinando los campos directos de `alumnos` y los de `empresas`
$stmt = $pdo->prepare("
    SELECT a.*,
           COALESCE(NULLIF(a.entidad_trabaja, ''), NULLIF(a.empresa_razon_social, ''), e.nombre) as empresa_nombre,
           COALESCE(NULLIF(a.empresa_razon_social, ''), e.nombre, a.entidad_trabaja) as empresa_razon_social_val,
           COALESCE(NULLIF(a.empresa_cif, ''), e.cif) as empresa_cif,
           COALESCE(NULLIF(a.empresa_domicilio, ''), e.domicilio, a.centro_trabajo) as empresa_domicilio,
           COALESCE(NULLIF(a.empresa_localidad, ''), e.localidad) as empresa_localidad,
           COALESCE(NULLIF(a.empresa_cp, ''), e.cp) as empresa_cp,
           COALESCE(NULLIF(a.empresa_tamano, ''), e.tamano_empresa) as empresa_tamano,
           COALESCE(NULLIF(a.empresa_sector, ''), e.sector_actividad) as empresa_sector,
           COALESCE(NULLIF(a.empresa_convenio, ''), e.convenio_aplicacion) as empresa_convenio
    FROM alumnos a 
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id 
    WHERE a.id = ?
");
$stmt->execute([$id]);
$alumno = $stmt->fetch();

if (!$alumno) {
    die("Alumno no encontrado.");
}

// Cargar Acciones Formativas en las que el alumno está inscrito (para clasificar y agrupar documentos)
$acciones_inscrito = [];
try {
    $stmtAcciones = $pdo->prepare("
        SELECT DISTINCT af.id as accion_id, c.nombre_largo as curso_titulo, c.nombre_corto as curso_codigo
        FROM matriculas m 
        JOIN grupos g ON m.grupo_id = g.id 
        JOIN acciones_formativas af ON g.accion_id = af.id
        JOIN cursos c ON af.curso_id = c.id
        WHERE m.alumno_id = ?
    ");
    $stmtAcciones->execute([$id]);
    $acciones_inscrito = $stmtAcciones->fetchAll();
} catch (Exception $e) {
    $acciones_inscrito = [];
}

// Cargar documentos asociados con detalles de acción formativa si aplica
$stmtDocs = $pdo->prepare("
    SELECT d.*, u.nombre as username, c.nombre_largo as accion_titulo
    FROM documentos_alumno d
    JOIN usuarios u ON d.usuario_id = u.id
    LEFT JOIN acciones_formativas af ON d.accion_id = af.id
    LEFT JOIN cursos c ON af.curso_id = c.id
    WHERE d.alumno_id = ?
    ORDER BY d.fecha_subida DESC
");
$stmtDocs->execute([$id]);
$documentos = $stmtDocs->fetchAll();

// Cargar matrículas/inscripciones asociadas
$stmtMatriculas = $pdo->prepare("
    SELECT m.*, m.envio_claves, m.fecha_claves, c.nombre as convocatoria_nombre, c.codigo_expediente,
           p.nombre as plan_nombre, e.nombre as empresa_nombre,
           g.numero_grupo, g.codigo_plataforma as grupo_cod, g.fecha_inicio as grupo_inicio, g.fecha_fin as grupo_fin, g.horas,
           af.abreviatura as af_abreviatura, af.prioridad as af_prioridad, cu.nombre_corto as curso_nombre,
           u_tutor.nombre as tutor_nombre, u_tutor.apellidos as tutor_apellidos,
           COALESCE(af.modalidad, g.modalidad) as modalidad_real
    FROM matriculas m
    LEFT JOIN grupos g ON m.grupo_id = g.id
    LEFT JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN planes p ON p.id = COALESCE(af.plan_id, (SELECT pl.id FROM planes pl WHERE pl.convocatoria_id = m.convocatoria_id ORDER BY pl.id ASC LIMIT 1))
    LEFT JOIN convocatorias c ON c.id = COALESCE(m.convocatoria_id, p.convocatoria_id)
    LEFT JOIN cursos cu ON af.curso_id = cu.id
    LEFT JOIN usuarios u_tutor ON g.tutor_id = u_tutor.id
    LEFT JOIN alumnos a ON m.alumno_id = a.id
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
    WHERE m.alumno_id = ?
    GROUP BY m.id
    ORDER BY m.creado_en DESC
");
$stmtMatriculas->execute([$id]);
$matriculas = $stmtMatriculas->fetchAll();

// Cargar todas las convocatorias para el select de agregar inscripción
$convocatorias = $pdo->query("SELECT id, nombre, codigo_expediente FROM convocatorias ORDER BY nombre ASC")->fetchAll();

// Obtener los planes en los que el alumno tiene/tuvo matrículas registradas
$alumno_planes = [];
$alumno_plan_ids = [];
try {
    $stmtAP = $pdo->prepare("
        SELECT DISTINCT p.id as plan_id, p.nombre as plan_nombre, p.codigo as plan_codigo
        FROM matriculas m
        JOIN grupos g ON m.grupo_id = g.id
        JOIN acciones_formativas af ON g.accion_id = af.id
        JOIN planes p ON af.plan_id = p.id
        WHERE m.alumno_id = ? AND p.id IS NOT NULL
    ");
    $stmtAP->execute([$id]);
    $alumno_planes = $stmtAP->fetchAll(PDO::FETCH_ASSOC);
    $alumno_plan_ids = array_column($alumno_planes, 'plan_id');
} catch (Exception $e) {}

// Cargar Acciones Formativas / Grupos disponibles RESTRINGIDOS al mismo plan del alumno
$grupos_disponibles = [];
try {
    if (!empty($alumno_plan_ids)) {
        // Alumno tiene plan previo: RESTRINGIR a acciones pertenecientes al mismo plan
        $placeholders = implode(',', array_fill(0, count($alumno_plan_ids), '?'));
        $stmtGDisp = $pdo->prepare("
            SELECT g.id as grupo_id, g.numero_grupo, g.modalidad, g.horas,
                   af.id as accion_id, af.num_accion, af.abreviatura, af.plan_id,
                   c.nombre_largo as curso_nombre, c.nombre_corto as curso_codigo,
                   p.nombre as plan_nombre, p.convocatoria_id
            FROM grupos g
            JOIN acciones_formativas af ON g.accion_id = af.id
            JOIN cursos c ON af.curso_id = c.id
            JOIN planes p ON af.plan_id = p.id
            WHERE af.plan_id IN ($placeholders)
            ORDER BY p.nombre ASC, c.nombre_largo ASC, g.numero_grupo ASC
        ");
        $stmtGDisp->execute($alumno_plan_ids);
        $grupos_disponibles = $stmtGDisp->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // Alumno nuevo sin plan previo: mostrar grupos con plan activo
        $stmtGDisp = $pdo->query("
            SELECT g.id as grupo_id, g.numero_grupo, g.modalidad, g.horas,
                   af.id as accion_id, af.num_accion, af.abreviatura, af.plan_id,
                   c.nombre_largo as curso_nombre, c.nombre_corto as curso_codigo,
                   p.nombre as plan_nombre, p.convocatoria_id
            FROM grupos g
            JOIN acciones_formativas af ON g.accion_id = af.id
            JOIN cursos c ON af.curso_id = c.id
            JOIN planes p ON af.plan_id = p.id
            ORDER BY p.nombre ASC, c.nombre_largo ASC, g.numero_grupo ASC
            LIMIT 500
        ");
        if ($stmtGDisp) $grupos_disponibles = $stmtGDisp->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {}

$comerciales = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre LIKE '%Comercial%' AND u.activo = 1 ORDER BY u.nombre ASC")->fetchAll();
$empresas = $pdo->query("SELECT id, nombre FROM empresas ORDER BY nombre ASC LIMIT 100")->fetchAll();
$provincias = ["Álava", "Albacete", "Alicante", "Almería", "Asturias", "Ávila", "Badajoz", "Baleares", "Barcelona", "Burgos", "Cáceres", "Cádiz", "Cantabria", "Castellón", "Ciudad Real", "Córdoba", "Coruña (La)", "Cuenca", "Gerona", "Granada", "Guadalajara", "Guipúzcoa", "Huelva", "Huesca", "Jaén", "León", "Lérida", "Lugo", "Madrid", "Málaga", "Murcia", "Navarra", "Orense", "Palencia", "Las Palmas", "Pontevedra", "La Rioja", "Salamanca", "Santa Cruz de Tenerife", "Segovia", "Sevilla", "Soria", "Tarragona", "Teruel", "Toledo", "Valencia", "Valladolid", "Vizcaya", "Zamora", "Zaragoza", "Ceuta", "Melilla"];

$active_tab = $_GET['tab'] ?? 'personales';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        die("Error: Token CSRF no válido o expirado.");
    }
}

// Acción: Sincronización Inteligente Moodle
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'moodle_update') {
    try {
        if (!$moodle->isConfigured()) throw new Exception("Moodle no está configurado.");
        
        $muid = $alumno['moodle_user_id'];
        $was_created = false;
        
        $cleanDni = !empty($alumno['dni']) ? strtolower(trim(str_replace([' ', '-', '.'], '', $alumno['dni']))) : '';
        $username = !empty($alumno['plat_usuario']) ? $alumno['plat_usuario'] : (!empty($cleanDni) ? $cleanDni : strtolower(explode('@', $alumno['email'])[0]));
        $foundMUser = $moodle->findUserByAny($alumno['email'], $username, $cleanDni, $alumno['nombre'] . ' ' . $alumno['primer_apellido'] . ' ' . $alumno['segundo_apellido']);
        
        if (!empty($foundMUser['id'])) {
            $muid = (int)$foundMUser['id'];
        } else {
            $pass = MoodleAPI::ensureStrongPassword($alumno['plat_clave'] ?? '', $cleanDni ?: $username);
            $newUsers = $moodle->createUser(
                $username,
                $pass,
                $alumno['nombre'],
                $alumno['primer_apellido'] . ' ' . $alumno['segundo_apellido'],
                $alumno['email']
            );
            if (!empty($newUsers[0]['id'])) {
                $muid = (int)$newUsers[0]['id'];
                $was_created = true;
            }
        }
        
        if ($muid && $alumno['moodle_user_id'] != $muid) {
            $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$muid, $id]);
            $alumno['moodle_user_id'] = $muid;
        }
        
        $moodle->updateUser($muid, [
            'firstname' => $alumno['nombre'],
            'lastname'  => $alumno['primer_apellido'] . ' ' . $alumno['segundo_apellido'],
            'email'     => $alumno['email']
        ]);
        
        // Sincronizar foto de perfil con Moodle si existe localmente
        if (!empty($alumno['foto']) && file_exists(__DIR__ . '/' . $alumno['foto'])) {
            try {
                $moodle->updateUserPicture($muid, __DIR__ . '/' . $alumno['foto']);
            } catch (Exception $photoEx) {
                // Omitir fallos de foto para no bloquear el flujo principal de Moodle
            }
        }
        
        $msg = $was_created ? "&moodle_ok=1&created=1" : "&moodle_ok=1";
        header("Location: ficha_alumno.php?id=$id$msg");
        exit();
    } catch (Exception $e) {
        $error = "Moodle Sync Error: " . $e->getMessage();
    }
}

// Acción: Eliminar Alumno (a la Papelera)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_alumno') {
    try {
        $stmtAl = $pdo->prepare("SELECT * FROM alumnos WHERE id = ?");
        $stmtAl->execute([$id]);
        $alumno_data = $stmtAl->fetch(PDO::FETCH_ASSOC);

        if ($alumno_data) {
            // Obtener matrículas asociadas para archivarlas
            $stmtMat = $pdo->prepare("SELECT * FROM matriculas WHERE alumno_id = ?");
            $stmtMat->execute([$id]);
            $matriculas_data = $stmtMat->fetchAll(PDO::FETCH_ASSOC);

            // Obtener documentos asociados
            $stmtDocs = $pdo->prepare("SELECT * FROM documentos_alumno WHERE alumno_id = ?");
            $stmtDocs->execute([$id]);
            $docs_data = $stmtDocs->fetchAll(PDO::FETCH_ASSOC);

            $datos_archivados = [
                'alumnos' => $alumno_data,
                'matriculas' => $matriculas_data,
                'documentos_alumno' => $docs_data
            ];

            require_once 'includes/Papelera.php';
            $titulo_papelera = trim($alumno_data['nombre'] . ' ' . ($alumno_data['primer_apellido'] ?? '') . ' ' . ($alumno_data['segundo_apellido'] ?? '')) . " (DNI: " . $alumno_data['dni'] . ")";
            
            $pdo->beginTransaction();
            try {
                Papelera::archivar($pdo, 'alumnos', $id, $titulo_papelera, $datos_archivados);
                
                // Borrar matrículas, documentos y el alumno
                $pdo->prepare("DELETE FROM matriculas WHERE alumno_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM documentos_alumno WHERE alumno_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM alumnos WHERE id = ?")->execute([$id]);
                
                $pdo->commit();
                
                header("Location: alumnos.php?deleted=1");
                exit();
            } catch (Exception $transactionEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $transactionEx;
            }
        } else {
            throw new Exception("Alumno no encontrado.");
        }
    } catch (Exception $e) {
        $error = "Error al borrar alumno: " . $e->getMessage();
    }
}

// Acción: Actualizar Datos Personales
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'update_personales') {
    @file_put_contents(__DIR__ . '/uploads/post_debug.txt', print_r($_POST, true));
    try {
        if (isset($_POST['empresa_actual_txt']) && !isset($_POST['entidad_trabaja'])) {
            $_POST['entidad_trabaja'] = $_POST['empresa_actual_txt'];
        }
        if (!empty($_POST['empresa_domicilio']) && empty($_POST['centro_trabajo'])) {
            $_POST['centro_trabajo'] = $_POST['empresa_domicilio'];
        }

        $fields = [
            'nombre', 'primer_apellido', 'segundo_apellido', 'dni', 'comercial_id',
            'bloqueado', 'restringido', 'baja', 'alias', 'fecha_nacimiento',
            'seguridad_social', 'profesion', 'sexo', 'estudios', 'tipo_via',
            'nombre_via', 'tipo_num', 'num_domicilio', 'calificador', 'bloque',
            'portal', 'escalera', 'planta', 'puerta', 'complemento', 'domicilio',
            'cp', 'localidad', 'provincia', 'telefono', 'telefono_empresa',
            'mananas_desde', 'mananas_hasta', 'tardes_desde', 'tardes_hasta', 'solo_los',
            'email', 'email_2', 'email_personal', 'teams', 'nacionalidad',
            'activo_hasta', 'es_nuestro', 'ultima_empresa_id', 'centro_trabajo', 'enviar_emails',
            'plat_usuario', 'plat_clave', 'pref_presencial',
            'modulacion', 'horarios', 'observaciones',
            'discapacidad', 'grupo_cotizacion', 'categoria_profesional', 'area_funcional',
            'ocupacion_cno', 'situacion_laboral', 'situacion_laboral_codigo',
            'otra_titulacion', 'otra_titulacion_especificar',
            'entidad_trabaja', 'empresa_razon_social', 'empresa_cif', 'empresa_tamano',
            'empresa_sector', 'empresa_convenio', 'empresa_domicilio', 'empresa_localidad', 'empresa_cp',
            'anexo_expediente', 'anexo_sector_programa', 'anexo_entidad_solicitante', 'anexo_accion_formativa',
            'anexo_lugar_firma', 'anexo_dia_firma', 'anexo_mes_firma', 'anexo_anio_firma',
            'anexo_fecha_firma', 'anexo_firmado', 'anexo_csv', 'anexo_firmante'
        ];
        
        // Procesar subida de foto de perfil
        if (isset($_FILES['foto']) && $_FILES['foto']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            $file_ext = strtolower(pathinfo($_FILES['foto']['name'], PATHINFO_EXTENSION));
            if (in_array($file_ext, $allowed)) {
                $upload_dir = 'uploads/alumnos/' . $id . '/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                // Borrar foto anterior si existe
                if (!empty($alumno['foto']) && file_exists(__DIR__ . '/' . $alumno['foto'])) {
                    @unlink(__DIR__ . '/' . $alumno['foto']);
                }
                $new_avatar_path = $upload_dir . 'avatar_' . time() . '.' . $file_ext;
                if (move_uploaded_file($_FILES['foto']['tmp_name'], __DIR__ . '/' . $new_avatar_path)) {
                    $pdo->prepare("UPDATE alumnos SET foto = ? WHERE id = ?")->execute([$new_avatar_path, $id]);
                    $alumno['foto'] = $new_avatar_path; // Actualizar en memoria
                    
                    // Sincronizar automáticamente con Moodle si ya tiene cuenta
                    if (!empty($alumno['moodle_user_id'])) {
                        try {
                            $moodle->updateUserPicture($alumno['moodle_user_id'], __DIR__ . '/' . $new_avatar_path);
                        } catch (Exception $photoEx) {
                            // Ignorar errores silenciosamente para no interrumpir el guardado local
                        }
                    }
                }
            }
        }

        // Procesar campo de texto libre para la empresa (Entidad donde trabaja o Razón Social)
        $empresa_txt = trim($_POST['empresa_actual_txt'] ?? ($_POST['entidad_trabaja'] ?? ''));
        $razon_txt = trim($_POST['empresa_razon_social'] ?? '');
        $emp_lookup_name = $razon_txt ?: $empresa_txt;
        if (isset($_POST['empresa_actual_txt']) || isset($_POST['empresa_razon_social'])) {
            if (empty($emp_lookup_name)) {
                $_POST['ultima_empresa_id'] = null;
            } else {
                require_once 'includes/empresa_helper.php';
                $empresa_id = find_or_create_empresa($pdo, $emp_lookup_name, trim($_POST['empresa_cif'] ?? ''));
                $_POST['ultima_empresa_id'] = $empresa_id;
            }
        }
        
        // Actualizar datos de la empresa si están presentes
        if (!empty($_POST['ultima_empresa_id'])) {
            $emp_id = $_POST['ultima_empresa_id'];
            $emp_set = [];
            $emp_params = [];
            
            $emp_fields_map = [
                'cif' => 'empresa_cif',
                'domicilio' => 'empresa_domicilio',
                'localidad' => 'empresa_localidad',
                'cp' => 'empresa_cp',
                'tamano_empresa' => 'empresa_tamano',
                'sector_actividad' => 'empresa_sector',
                'convenio_aplicacion' => 'empresa_convenio'
            ];
            
            foreach($emp_fields_map as $db_field => $post_field) {
                if (isset($_POST[$post_field])) {
                    $emp_set[] = "$db_field = ?";
                    $emp_params[] = trim($_POST[$post_field]);
                }
            }
            if (!empty($emp_set)) {
                $emp_params[] = $emp_id;
                $stmtEmpUpd = $pdo->prepare("UPDATE empresas SET " . implode(', ', $emp_set) . " WHERE id = ?");
                $stmtEmpUpd->execute($emp_params);
            }
        }

        $set = [];
        $params = [];
        foreach($fields as $f) {
            $set[] = "$f = ?";
            
            // Checkboxes
            if (in_array($f, ['bloqueado', 'restringido', 'baja', 'enviar_emails', 'es_nuestro', 'discapacidad', 'anexo_firmado'])) {
                $val = isset($_POST[$f]) ? 1 : 0;
            } else {
                $val = isset($_POST[$f]) ? trim($_POST[$f]) : null;
                if ($val === '') {
                    $val = null;
                }
            }
            $params[] = $val;
        }
        $params[] = $id;
        
        $st = $pdo->prepare("UPDATE alumnos SET " . implode(', ', $set) . " WHERE id = ?");
        $st->execute($params);

        // Registrar auditoría detallada de los campos modificados (incluyendo cambios hechos por tutores)
        $oldDiff = [];
        $newDiff = [];
        foreach ($fields as $idx => $f) {
            $oldV = isset($alumno[$f]) ? (string)$alumno[$f] : '';
            $newV = isset($params[$idx]) ? (string)$params[$idx] : '';
            if ($oldV !== $newV) {
                $oldDiff[$f] = $oldV;
                $newDiff[$f] = $newV;
            }
        }
        if (!empty($newDiff)) {
            $newDiff['_alumno'] = trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['primer_apellido'] ?? '') . ' (' . ($alumno['dni'] ?? '') . ')');
            audit_log($pdo, 'ALUMNO_ACTUALIZADO', 'alumnos', $id, $oldDiff, $newDiff);
        }
        
        header("Location: ficha_alumno.php?id=$id&tab=personales&success=1");
        exit();
    } catch (Exception $e) {
        $error = "Error al actualizar datos personales: " . $e->getMessage();
    }
}

// Acción: Añadir Inscripción (Restringida al mismo Plan del alumno)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add_inscripcion') {
    try {
        $grupo_id = !empty($_POST['grupo_id']) ? (int)$_POST['grupo_id'] : null;
        $convocatoria_id = !empty($_POST['convocatoria_id']) ? (int)$_POST['convocatoria_id'] : null;
        $estado = $_POST['estado'] ?? 'Inscrito';
        $fecha_matricula = !empty($_POST['fecha_matricula']) ? $_POST['fecha_matricula'] : date('Y-m-d');
        
        if (empty($grupo_id) && empty($convocatoria_id)) {
            throw new Exception("Debes seleccionar una Acción Formativa / Grupo.");
        }

        if ($grupo_id) {
            // Verificar datos del grupo y su plan
            $stmtGInfo = $pdo->prepare("
                SELECT g.id as grupo_id, g.accion_id, af.plan_id, af.curso_id,
                       p.nombre as plan_nombre, p.convocatoria_id as plan_convocatoria_id,
                       c.nombre_largo as curso_titulo, COALESCE(c.moodle_id, af.id_plataforma) as curso_moodle_id
                FROM grupos g
                JOIN acciones_formativas af ON g.accion_id = af.id
                JOIN planes p ON af.plan_id = p.id
                LEFT JOIN cursos c ON af.curso_id = c.id
                WHERE g.id = ?
            ");
            $stmtGInfo->execute([$grupo_id]);
            $gInfo = $stmtGInfo->fetch(PDO::FETCH_ASSOC);

            if (!$gInfo) {
                throw new Exception("El grupo seleccionado no existe o no tiene un Plan asignado.");
            }

            if (!$convocatoria_id && !empty($gInfo['plan_convocatoria_id'])) {
                $convocatoria_id = (int)$gInfo['plan_convocatoria_id'];
            }

            // RESTRICCIÓN ESTRICTA: El alumno solo puede matricularse en el MISMO plan previo
            $stmtCheckPlan = $pdo->prepare("
                SELECT DISTINCT af.plan_id, p.nombre as plan_nombre
                FROM matriculas m
                JOIN grupos g ON m.grupo_id = g.id
                JOIN acciones_formativas af ON g.accion_id = af.id
                JOIN planes p ON af.plan_id = p.id
                WHERE m.alumno_id = ? AND af.plan_id IS NOT NULL
            ");
            $stmtCheckPlan->execute([$id]);
            $priorPlanes = $stmtCheckPlan->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($priorPlanes)) {
                $priorPlanIds = array_column($priorPlanes, 'plan_id');
                if (!in_array($gInfo['plan_id'], $priorPlanIds)) {
                    $priorNames = implode(', ', array_column($priorPlanes, 'plan_nombre'));
                    throw new Exception("Acceso denegado: El alumno únicamente puede matricularse en Acciones Formativas pertenecientes a su mismo Plan previo ('{$priorNames}').");
                }
            }

            // Validar tope de horas del plan
            $checkHours = validate_plan_hours_limit($pdo, $id, $grupo_id);
            if (!$checkHours['allowed']) {
                throw new Exception($checkHours['message']);
            }
        }

        // Comprobar si ya está inscrito
        $stmtCheckMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND " . ($grupo_id ? "grupo_id = ?" : "convocatoria_id = ?"));
        $stmtCheckMat->execute([$id, $grupo_id ?: $convocatoria_id]);
        if ($stmtCheckMat->rowCount() > 0) {
            throw new Exception("El alumno ya está inscrito en este grupo / curso.");
        }
        
        // Insertar matrícula
        if ($grupo_id) {
            $stmtInsert = $pdo->prepare("INSERT INTO matriculas (alumno_id, convocatoria_id, grupo_id, estado, fecha_matricula, creado_en) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtInsert->execute([$id, $convocatoria_id, $grupo_id, $estado, $fecha_matricula, date('Y-m-d H:i:s')]);
        } else {
            $stmtInsert = $pdo->prepare("INSERT INTO matriculas (alumno_id, convocatoria_id, estado, fecha_matricula, creado_en) VALUES (?, ?, ?, ?, ?)");
            $stmtInsert->execute([$id, $convocatoria_id, $estado, $fecha_matricula, date('Y-m-d H:i:s')]);
        }
        $nuevaMatriculaId = $pdo->lastInsertId();
        
        // Sincronizar/Matricular automáticamente en Moodle si está configurado
        $moodle_sync_msg = '';
        if ($grupo_id && !empty($gInfo['curso_moodle_id'])) {
            try {
                require_once 'includes/moodle_api.php';
                $moodle = new MoodleAPI($pdo);
                if ($moodle->isConfigured()) {
                    $userData = [
                        'email' => $alumno['email'],
                        'username' => $alumno['plat_usuario'] ?: strtolower(explode('@', $alumno['email'])[0]),
                        'firstname' => $alumno['nombre'],
                        'lastname' => trim(($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? '')),
                        'password' => $alumno['plat_clave'] ?: 'Edite2026*'
                    ];
                    $mUserId = $moodle->provisionStudent($gInfo['curso_moodle_id'], null, $userData);
                    if ($mUserId && empty($alumno['moodle_user_id'])) {
                        $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$mUserId, $id]);
                    }
                    $moodle_sync_msg = "&moodle_enrol=1";
                }
            } catch (Exception $mEx) {
                // Omitir bloqueo si falla Moodle
            }
        }

        audit_log($pdo, 'MATRICULA_CREADA', 'matriculas', $nuevaMatriculaId, null, [
            'alumno_id' => $id,
            'grupo_id' => $grupo_id,
            'convocatoria_id' => $convocatoria_id,
            'estado' => $estado,
            'fecha_matricula' => $fecha_matricula
        ]);
        
        header("Location: ficha_alumno.php?id=$id&tab=inscripciones&success_add=1{$moodle_sync_msg}");
        exit();
    } catch (Exception $e) {
        $error = "Error al añadir inscripción: " . $e->getMessage();
    }
}

// Acción: Eliminar / Dar de Baja Inscripción (Intranet + Moodle)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_inscripcion') {
    try {
        $matricula_id = $_POST['matricula_id'] ?? null;
        if (empty($matricula_id)) {
            throw new Exception("Inscripción no válida.");
        }
        
        // Obtener datos antes de borrar para Moodle y Papelera
        $stmtGetMat = $pdo->prepare("
            SELECT m.*, a.nombre, a.primer_apellido, a.segundo_apellido, a.moodle_user_id, a.email,
                   c.nombre as convocatoria_nombre,
                   cur.nombre_largo as curso_titulo,
                   COALESCE(cur.moodle_id, af.id_plataforma) as curso_moodle_id
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            LEFT JOIN convocatorias c ON m.convocatoria_id = c.id
            LEFT JOIN grupos g ON m.grupo_id = g.id
            LEFT JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos cur ON af.curso_id = cur.id
            WHERE m.id = ? AND m.alumno_id = ?
        ");
        $stmtGetMat->execute([$matricula_id, $id]);
        $oldMat = $stmtGetMat->fetch(PDO::FETCH_ASSOC);
        
        if ($oldMat) {
            $moodle_status = 'skipped';
            $moodle_error = null;
            
            // 1. Desmatricular de Moodle si está configurado
            try {
                require_once 'includes/moodle_api.php';
                $moodle = new MoodleAPI($pdo);
                if ($moodle->isConfigured()) {
                    $moodleUserId = $oldMat['moodle_user_id'];
                    $courseMoodleId = $oldMat['curso_moodle_id'];
                    $email = $oldMat['email'];

                    if (empty($moodleUserId) && !empty($email)) {
                        $existingUsers = $moodle->getUsersByField('email', [$email]);
                        if (!empty($existingUsers) && isset($existingUsers['users'][0])) {
                            $moodleUserId = $existingUsers['users'][0]['id'];
                            $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$moodleUserId, $id]);
                        }
                    }

                    if (!empty($moodleUserId) && !empty($courseMoodleId)) {
                        $moodle->unenrolUser($moodleUserId, $courseMoodleId);
                        $moodle_status = 'success';
                    }
                }
            } catch (Exception $mEx) {
                $moodle_error = $mEx->getMessage();
            }

            // 2. Archivar en Papelera y eliminar matrícula localmente
            require_once 'includes/Papelera.php';
            $alumno_nombre = trim($oldMat['nombre'] . ' ' . ($oldMat['primer_apellido'] ?? '') . ' ' . ($oldMat['segundo_apellido'] ?? ''));
            $nombre_curso = $oldMat['curso_titulo'] ?: ($oldMat['convocatoria_nombre'] ?? 'Sin Convocatoria/Curso');
            $titulo_papelera = $alumno_nombre . " - " . $nombre_curso;
            
            $pdo->beginTransaction();
            try {
                $stmtMatClean = $pdo->prepare("SELECT * FROM matriculas WHERE id = ?");
                $stmtMatClean->execute([$matricula_id]);
                $matricula_clean = $stmtMatClean->fetch(PDO::FETCH_ASSOC);

                if ($matricula_clean) {
                    Papelera::archivar($pdo, 'matriculas', $matricula_id, $titulo_papelera, ['matriculas' => $matricula_clean]);
                }
                
                $stmtDel = $pdo->prepare("DELETE FROM matriculas WHERE id = ?");
                $stmtDel->execute([$matricula_id]);
                
                audit_log($pdo, 'MATRICULA_ELIMINADA', 'matriculas', $matricula_id, $oldMat, null);
                
                $pdo->commit();
            } catch (Exception $transactionEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $transactionEx;
            }
        }
        
        $mParam = ($moodle_status === 'success') ? '&moodle_unenroll=1' : '';
        header("Location: ficha_alumno.php?id=$id&tab=inscripciones&success_delete=1{$mParam}");
        exit();
    } catch (Exception $e) {
        $error = "Error al dar de baja la inscripción: " . $e->getMessage();
    }
}

// Cargar historial de llamadas del alumno (interconectado con comerciales_llamadas.php y ficha_llamada.php)
$can_manage_llamadas = has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]);
$llamadas_alumno = [];
if ($can_manage_llamadas) {
    // Permitir eliminar llamada desde la ficha del alumno
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_llamada_alumno') {
        try {
            $llamada_id = (int)($_POST['llamada_id'] ?? 0);
            if ($llamada_id > 0) {
                $stmtChk = $pdo->prepare("SELECT usuario_id FROM tutorias_seguimiento WHERE id = ? AND alumno_id = ?");
                $stmtChk->execute([$llamada_id, $id]);
                $owner_id = $stmtChk->fetchColumn();
                $is_comercial_only = has_permission([ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]) && !has_permission([ROLE_ADMIN, ROLE_COORD]);
                if ($owner_id !== false && ($owner_id == $_SESSION['user_id'] || !$is_comercial_only)) {
                    $pdo->prepare("DELETE FROM tutorias_seguimiento WHERE id = ? AND alumno_id = ?")->execute([$llamada_id, $id]);
                    header("Location: ficha_alumno.php?id=$id&tab=llamadas&call_deleted=1");
                    exit();
                } else {
                    $error = "No tienes permiso para eliminar esta llamada.";
                }
            }
        } catch (Exception $e) {
            $error = "Error al eliminar la llamada: " . $e->getMessage();
        }
    }

    try {
        $stmtLlamadas = $pdo->prepare("
            SELECT ts.*, u.nombre as comercial_nombre, u.apellidos as comercial_apellidos,
                   c.nombre_largo as curso_nombre, e.nombre as empresa_nombre
            FROM tutorias_seguimiento ts
            LEFT JOIN usuarios u ON ts.usuario_id = u.id
            LEFT JOIN cursos c ON ts.curso_id = c.id
            LEFT JOIN empresas e ON ts.empresa_id = e.id
            WHERE ts.alumno_id = ?
            ORDER BY ts.fecha DESC, ts.hora DESC, ts.id DESC
            LIMIT 100
        ");
        $stmtLlamadas->execute([$id]);
        $llamadas_alumno = $stmtLlamadas->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $llamadas_alumno = [];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ficha Alumno: <?= htmlspecialchars($alumno['nombre'] . ' ' . $alumno['primer_apellido']) ?> - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        /* Tabs Premium Navigation */
        .tabs-header {
            display: flex;
            background: rgba(255, 255, 255, 0.4);
            backdrop-filter: blur(10px);
            border: 1px solid var(--border-color);
            border-radius: 14px 14px 0 0;
            padding: 0.5rem 0.5rem 0 0.5rem;
            gap: 4px;
            overflow-x: auto;
        }
        .tab-btn {
            padding: 0.8rem 1.6rem;
            border: none;
            background: none;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-muted);
            cursor: pointer;
            white-space: nowrap;
            border-radius: 10px 10px 0 0;
            transition: all 0.3s ease;
            position: relative;
        }
        .tab-btn:hover {
            color: var(--primary-color);
            background: rgba(30, 64, 175, 0.05);
        }
        .tab-btn.active {
            background: var(--card-bg);
            color: var(--primary-color);
            border: 1px solid var(--border-color);
            border-bottom: 2px solid var(--card-bg);
            box-shadow: 0 -4px 12px rgba(0, 0, 0, 0.03);
            margin-bottom: -1px;
            z-index: 10;
        }
        .tab-panel {
            background: var(--card-bg);
            padding: 2.2rem;
            border-radius: 0 0 16px 16px;
            border: 1px solid var(--border-color);
            box-shadow: var(--card-shadow);
            min-height: 450px;
            margin-bottom: 2rem;
        }
        
        /* Grid Form Layout */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: 1rem 1.25rem;
        }
        .form-group-custom {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }
        .form-group-custom label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #475569;
        }
        .form-group-custom:focus-within label {
            color: #1e40af;
            font-weight: 800;
        }
        .form-control-edit {
            padding: 0.5rem 0.75rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.85rem;
            font-weight: 500;
            background: rgba(255, 255, 255, 0.75);
            backdrop-filter: blur(10px) saturate(180%);
            -webkit-backdrop-filter: blur(10px) saturate(180%);
            color: var(--text-color);
            outline: none;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            width: 100%;
            box-sizing: border-box;
            height: 38px;
            text-overflow: ellipsis;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04), inset 0 1px 2px rgba(255, 255, 255, 0.8);
        }
        .form-control-edit:hover {
            background: rgba(255, 255, 255, 0.9);
            border-color: #3b82f6;
            box-shadow: 0 4px 12px rgba(59, 130, 246, 0.12), inset 0 1px 2px #ffffff;
        }
        select.form-control-edit {
            -webkit-appearance: none;
            -moz-appearance: none;
            appearance: none;
            background-image: url("data:image/svg+xml;utf8,<svg fill='%23475569' height='24' viewBox='0 0 24 24' width='24' xmlns='http://www.w3.org/2000/svg'><path d='M7 10l5 5 5-5z'/><path d='M0 0h24v24H0z' fill='none'/></svg>") !important;
            background-repeat: no-repeat !important;
            background-position: right 0.75rem center !important;
            background-size: 1.25rem !important;
            padding-right: 2.5rem !important;
        }
        .form-control-edit:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.25), 0 4px 16px rgba(37, 99, 235, 0.15);
            background: #ffffff;
            transform: translateY(-1px);
        }
        textarea.form-control-edit {
            height: auto;
            min-height: 80px;
            resize: vertical;
        }
        
        /* Columns sizing */
        .span-1 { grid-column: span 1; }
        .span-2 { grid-column: span 2; }
        .span-3 { grid-column: span 3; }
        .span-4 { grid-column: span 4; }
        .span-5 { grid-column: span 5; }
        .span-6 { grid-column: span 6; }
        .span-7 { grid-column: span 7; }
        .span-8 { grid-column: span 8; }
        .span-9 { grid-column: span 9; }
        .span-10 { grid-column: span 10; }
        .span-11 { grid-column: span 11; }
        .span-12 { grid-column: span 12; }

        /* Card Section Styles */
        .card-section-premium {
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            box-shadow: 0 2px 8px rgba(0,0,0,0.01);
        }
        .card-section-title {
            font-size: 0.9rem;
            font-weight: 800;
            color: var(--primary-color);
            text-transform: uppercase;
            margin-bottom: 1.25rem;
            border-left: 4px solid var(--primary-color);
            padding-left: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .card-section-moodle {
            background: #f0f9ff;
            border-color: #bae6fd;
        }
        .card-section-moodle .card-section-title {
            color: #0369a1;
            border-left-color: #0369a1;
        }
        .card-section-entrega {
            background: #faf5ff;
            border-color: #f3e8ff;
        }
        .card-section-entrega .card-section-title {
            color: #6b21a8;
            border-left-color: #6b21a8;
        }

        /* Checkbox Layout */
        .checkbox-group-custom {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            height: 38px;
            padding-top: 15px;
            font-weight: 700;
            font-size: 0.75rem;
            color: #ef4444;
        }
        .checkbox-group-custom input[type="checkbox"] {
            width: 17px;
            height: 17px;
            cursor: pointer;
            accent-color: var(--primary-color);
        }

        /* Avatar styles */
        .avatar-wrapper:hover .avatar-upload-overlay {
            opacity: 1 !important;
        }
        .avatar-wrapper:hover {
            transform: scale(1.02);
        }

        /* Table styles */
        .table-premium-dense {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.8rem;
        }
        .table-premium-dense th {
            background: #f8fafc;
            padding: 10px 12px;
            font-weight: 700;
            color: #334155;
            border-bottom: 2px solid var(--border-color);
            text-transform: uppercase;
            font-size: 0.7rem;
            letter-spacing: 0.5px;
        }
        .table-premium-dense td {
            padding: 12px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-color);
        }
        .table-premium-dense tbody tr:hover {
            background: #f8fafc;
        }

        /* Layout apilado: foto centrada arriba + ficha personal a ancho completo */
        .student-profile-layout {
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
            margin-bottom: 1.5rem;
        }
        .student-photo-banner {
            background: linear-gradient(180deg, rgba(37, 99, 235, 0.05) 0%, var(--v2-surface, #ffffff) 100%) !important;
            border: 1px solid var(--v2-border, #e2e8f0) !important;
            border-radius: 18px !important;
            padding: 1.4rem 1.5rem !important;
            margin-bottom: 0 !important;
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 10px;
        }
        .student-photo-actions {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 4px;
        }
        .card-section-premium .form-grid {
            align-items: end !important;
            gap: 0.9rem 1rem !important;
        }
        .card-section-premium .form-group-custom {
            min-width: 0;
        }
        .card-section-premium .form-group-custom label {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-size: 0.72rem !important;
            margin-bottom: 5px !important;
        }
        .card-section-premium .form-control-edit {
            width: 100% !important;
            min-height: 40px !important;
            box-sizing: border-box !important;
        }
        .alu-flags-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
        }
        .alu-flag-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            border-radius: 11px;
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
            background: var(--v2-surface-2, #f8fafc);
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.18s ease;
            user-select: none;
        }
        .alu-flag-pill input[type="checkbox"] {
            width: 16px;
            height: 16px;
            margin: 0;
            cursor: pointer;
            accent-color: #2563eb;
        }
        .alu-flag-pill:hover {
            border-color: #2563eb;
            transform: translateY(-1px);
        }

        /* ==========================================================================
           RESPONSIVE MOBILE STYLES (FICHA ALUMNO)
           ========================================================================== */
        @media (max-width: 1024px) {
            .main-content {
                padding: 4.5rem 1rem 1.5rem 1rem !important;
                max-width: 100vw !important;
                box-sizing: border-box !important;
                overflow-x: hidden !important;
            }

            .header-premium {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 1.25rem !important;
                padding-bottom: 1rem !important;
                margin-bottom: 1.25rem !important;
            }

            .header-premium h1 {
                font-size: 1.35rem !important;
                word-break: break-word !important;
            }

            .header-premium p {
                font-size: 0.82rem !important;
                word-break: break-all !important;
            }

            .header-premium > div:last-child {
                flex-direction: column !important;
                align-items: stretch !important;
                width: 100% !important;
                gap: 8px !important;
            }

            .header-premium > div:last-child button,
            .header-premium > div:last-child form {
                width: 100% !important;
            }

            .header-premium > div:last-child button {
                justify-content: center !important;
                text-align: center !important;
                box-sizing: border-box !important;
            }

            .tabs-header {
                display: flex !important;
                overflow-x: auto !important;
                flex-wrap: nowrap !important;
                -webkit-overflow-scrolling: touch !important;
                padding: 6px !important;
                gap: 6px !important;
                background: #f1f5f9 !important;
            }

            .tab-btn {
                white-space: nowrap !important;
                padding: 8px 14px !important;
                font-size: 0.82rem !important;
                flex-shrink: 0 !important;
                border-radius: 6px !important;
                border: none !important;
            }

            .tab-btn.active {
                background: var(--primary-color) !important;
                color: white !important;
                box-shadow: none !important;
            }

            .tab-panel {
                padding: 1.25rem 1rem !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
                overflow-x: hidden !important;
            }

            .student-profile-layout {
                display: flex !important;
                flex-direction: column !important;
                gap: 1.5rem !important;
                width: 100% !important;
            }
        }

        @media (max-width: 768px) {
            .form-grid {
                display: flex !important;
                flex-direction: column !important;
                gap: 12px !important;
                width: 100% !important;
            }

            .form-grid > div,
            .form-group-custom,
            .span-1, .span-2, .span-3, .span-4, .span-5, .span-6, 
            .span-7, .span-8, .span-9, .span-10, .span-11, .span-12 {
                grid-column: auto !important;
                width: 100% !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
            }

            .form-control-edit {
                width: 100% !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
            }

            .card-section-premium {
                padding: 1.25rem 1rem !important;
            }

            /* Tables in tabs */
            .table-premium-dense,
            .tab-panel table {
                display: block !important;
                width: 100% !important;
                overflow-x: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }
        }
    </style>
</head>
<body>

<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        <div class="header-premium" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; border-bottom: 1px solid var(--border-color); padding-bottom: 1.5rem;">
            <div>
                <a href="alumnos.php" class="btn-back" style="text-decoration:none; color: var(--primary-color); font-weight:700;">← Volver al listado</a>
                <h1 style="margin-top: 0.5rem; margin-bottom:0.25rem;"><?= htmlspecialchars($alumno['nombre'] . ' ' . $alumno['primer_apellido'] . ' ' . $alumno['segundo_apellido']) ?></h1>
                <p style="margin:0; color:#64748b; font-weight:500;">DNI/NIE: <strong><?= htmlspecialchars($alumno['dni']) ?></strong> | Moodle ID: <strong><?= $alumno['moodle_user_id'] ?: 'No sincronizado' ?></strong></p>
            </div>
            <div style="display: flex; gap: 1rem; align-items: center;">
                <?php if (!$is_comercial): ?>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="moodle_update">
                    <button type="submit" class="btn btn-primary" style="background: #0284c7; color:white; border:none; padding: 10px 20px; border-radius:8px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                        🔄 Sincronizar Moodle
                    </button>
                </form>
                <?php endif; ?>
                <?php if (!$is_comercial): ?>
                <form method="POST" style="margin:0;" onsubmit="return confirm('¿Estás seguro de que deseas eliminar permanentemente a este alumno? Se archivará en la Papelera con todos sus documentos e inscripciones asociadas.');">
                    <input type="hidden" name="action" value="delete_alumno">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <button type="submit" style="background: #ef4444; color: white; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; transition: all 0.2s;" onmouseover="this.style.background='#dc2626'" onmouseout="this.style.background='#ef4444'">
                        <i class="fas fa-trash"></i> Eliminar Alumno
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <nav class="tabs-header">
            <button class="tab-btn <?= $active_tab == 'personales' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=personales'">Datos Personales</button>
            <button class="tab-btn <?= $active_tab == 'inscripciones' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=inscripciones'">Cursos / Inscripciones</button>
            <button class="tab-btn <?= $active_tab == 'envio_claves' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=envio_claves'">Envío de Claves</button>
            <button class="tab-btn <?= $active_tab == 'documentacion' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=documentacion'">Documentación</button>
            <?php if ($can_manage_llamadas): ?>
            <button class="tab-btn <?= $active_tab == 'llamadas' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=llamadas'">
                <i class="fas fa-phone-alt" style="margin-right: 6px; font-size: 0.8rem;"></i>Llamadas<?= count($llamadas_alumno) > 0 ? ' (' . count($llamadas_alumno) . ')' : '' ?>
            </button>
            <?php endif; ?>
        </nav>

        <div class="tab-panel">
            <?php if (isset($_GET['success']) && $active_tab != 'inscripciones'): ?><div class="alert alert-success">Datos actualizados.</div><?php endif; ?>
            <?php if (isset($_GET['success_add'])): ?><div class="alert alert-success">¡Inscripción añadida correctamente!</div><?php endif; ?>
            <?php if (isset($_GET['success_delete'])): ?><div class="alert alert-success">Inscripción eliminada correctamente.</div><?php endif; ?>
            <?php if (isset($_GET['call_deleted'])): ?><div class="alert alert-success">Llamada eliminada correctamente.</div><?php endif; ?>
            <?php if (isset($_GET['moodle_ok'])): ?><div class="alert alert-success">Sincronización con Moodle completada.</div><?php endif; ?>
            <?php if (isset($_GET['upload_success'])): ?><div class="alert alert-success">✓ Documento subido y clasificado correctamente.</div><?php endif; ?>
            <?php if (isset($error)): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

            <!-- TAB: Personales -->
            <div id="tab-personales" style="<?= $active_tab == 'personales' ? '' : 'display:none;' ?>">
                <form method="POST" id="editForm" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="action" value="update_personales">
                    
                    <div class="student-profile-layout">
                        <!-- Cabecera Centrada: Foto de Perfil del Alumno -->
                        <div class="card-section-premium student-photo-banner">
                            <div class="avatar-wrapper" style="position: relative; width: 118px; height: 118px; border-radius: 50%; overflow: hidden; border: 4px solid var(--primary-color); background: #f8fafc; cursor: pointer; box-shadow: 0 8px 24px rgba(37, 99, 235, 0.18); transition: transform 0.3s ease;">
                                <div id="avatar-preview" style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;">
                                    <?php 
                                    $foto_path = $alumno['foto'] ?? '';
                                    if (!empty($foto_path) && file_exists(__DIR__ . '/' . $foto_path)) {
                                        echo '<img src="' . htmlspecialchars($foto_path) . '" alt="Foto Alumno" style="width: 100%; height: 100%; object-fit: cover;">';
                                    } else {
                                        echo '<i class="fas fa-user-circle" style="font-size: 118px; color: #cbd5e1;"></i>';
                                    }
                                    ?>
                                </div>
                                <div class="avatar-upload-overlay" onclick="document.getElementById('foto').click();" style="position: absolute; inset: 0; background: rgba(0, 0, 0, 0.45); display: flex; flex-direction: column; align-items: center; justify-content: center; color: white; opacity: 0; transition: opacity 0.2s ease; font-size: 0.78rem; gap: 4px; backdrop-filter: blur(2px);">
                                    <i class="fas fa-camera" style="font-size: 1.3rem;"></i>
                                    <span>Cambiar</span>
                                </div>
                            </div>
                            <input type="file" name="foto" id="foto" accept="image/*" style="display: none;" onchange="previewImage(this);">
                            <div>
                                <div style="font-size: 1.05rem; font-weight: 800; color: var(--v2-ink, #0f172a);">
                                    <?= htmlspecialchars(trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''))) ?>
                                </div>
                                <?php if (!empty($alumno['dni'])): ?>
                                    <div style="font-size: 0.8rem; color: var(--v2-muted, #64748b); font-family: var(--v2-font-mono, monospace); margin-top: 2px;">
                                        <?= htmlspecialchars($alumno['dni']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="student-photo-actions">
                                <button type="button" onclick="document.getElementById('foto').click();" style="background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 7px 15px; border-radius: 9px; font-size: 0.8rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                    <i class="fas fa-upload"></i> Subir Foto
                                </button>
                                <button type="button" id="btnSyncFotoMoodleAlumno" onclick="syncFotoMoodle(<?= $id ?>, 'alumno')" style="background: linear-gradient(135deg, #0284c7, #2563eb); color: white; border: none; padding: 7px 15px; border-radius: 9px; font-size: 0.8rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(2, 132, 199, 0.28);">
                                    <i class="fas fa-sync-alt"></i> Actualizar foto en Moodle
                                </button>
                                <span style="font-size: 0.72rem; color: var(--v2-muted, #64748b);">JPG, PNG, WEBP</span>
                            </div>
                        </div>

                        <!-- Datos Personales (100% Ancho) -->
                        <div>
                            <!-- SECCIÓN 1: DATOS PERSONALES -->
                            <div class="card-section-premium" style="margin-bottom: 0; height: 100%; box-sizing: border-box; display: flex; flex-direction: column; justify-content: space-between;">
                                <div>
                                    <h3 class="card-section-title" style="margin-bottom: 1.25rem;"><i class="fas fa-id-card"></i> Datos Personales y de Identificación</h3>
                                    <div class="form-grid">
                                        <div class="form-group-custom span-3">
                                            <label class="label-red">Nombre *</label>
                                            <input type="text" name="nombre" class="form-control-edit" value="<?= htmlspecialchars($alumno['nombre'] ?? '') ?>" required>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label class="label-red">1º Apellido *</label>
                                            <input type="text" name="primer_apellido" class="form-control-edit" value="<?= htmlspecialchars($alumno['primer_apellido'] ?? '') ?>" required>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>2º Apellido</label>
                                            <input type="text" name="segundo_apellido" class="form-control-edit" value="<?= htmlspecialchars($alumno['segundo_apellido'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>NIF / NIE</label>
                                            <input type="text" name="dni" class="form-control-edit" value="<?= htmlspecialchars($alumno['dni'] ?? '') ?>">
                                        </div>

                                        <div class="form-group-custom span-4">
                                            <label>Comercial Asignado</label>
                                            <select name="comercial_id" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php foreach ($comerciales as $c): ?>
                                                    <option value="<?= $c['id'] ?>" <?= ($alumno['comercial_id'] ?? '') == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre'] . ' ' . $c['apellidos']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-4">
                                            <label>Alias / Apodo</label>
                                            <input type="text" name="alias" class="form-control-edit" value="<?= htmlspecialchars($alumno['alias'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-4">
                                            <label>Fecha Nacimiento</label>
                                            <input type="date" name="fecha_nacimiento" class="form-control-edit" value="<?= htmlspecialchars($alumno['fecha_nacimiento'] ?? '') ?>">
                                        </div>

                                        <div class="form-group-custom span-3">
                                            <label>Nº Seguridad Social</label>
                                            <input type="text" name="seguridad_social" class="form-control-edit" value="<?= htmlspecialchars($alumno['seguridad_social'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Profesión</label>
                                            <input type="text" name="profesion" class="form-control-edit" value="<?= htmlspecialchars($alumno['profesion'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Sexo</label>
                                            <select name="sexo" class="form-control-edit">
                                                <option value="">---</option>
                                                <option value="Hombre" <?= ($alumno['sexo'] ?? '') == 'Hombre' ? 'selected' : '' ?>>Hombre</option>
                                                <option value="Mujer" <?= ($alumno['sexo'] ?? '') == 'Mujer' ? 'selected' : '' ?>>Mujer</option>
                                                <option value="Otro" <?= ($alumno['sexo'] ?? '') == 'Otro' ? 'selected' : '' ?>>Otro</option>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Nivel de Estudios (Anexo I)</label>
                                            <select name="estudios" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php 
                                                $opcionesEstudios = [
                                                    "0 - Sin titulación",
                                                    "1 - Educación Primaria",
                                                    "22 - Título de Graduado E.S.O. / E.G.B.",
                                                    "23 - Certificados de Profesionalidad Nivel 1",
                                                    "24 - Certificados de Profesionalidad Nivel 2",
                                                    "32 - Bachillerato",
                                                    "33 - Enseñanzas de Formación Profesional de Grado Medio",
                                                    "34 - Enseñanzas Profesionales de Música-danza",
                                                    "38 - Formación Profesional Básica",
                                                    "41 - Certificados de Profesionalidad Nivel 3",
                                                    "51 - Enseñanzas de Formación Profesional de Grado Superior",
                                                    "61 - Grados Universitarios de hasta 240 créditos",
                                                    "62 - Diplomados Universitarios",
                                                    "71 - Grados Universitarios de más 240 créditos",
                                                    "72 - Licenciados o equivalentes",
                                                    "73 - Másteres oficiales Universitarios",
                                                    "74 - Especialidades en CC. Salud (residentes)",
                                                    "81 - Doctorado Universitario"
                                                ];
                                                $estActual = trim($alumno['estudios'] ?? '');
                                                foreach ($opcionesEstudios as $est):
                                                    $estCode = explode(' -', $est)[0];
                                                    $isSel = ($estActual === $est || strpos($estActual, $estCode . ' -') === 0);
                                                ?>
                                                    <option value="<?= htmlspecialchars($est) ?>" <?= $isSel ? 'selected' : '' ?>><?= htmlspecialchars($est) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    
                                    <div class="form-grid" style="margin-top: 15px;">
                                        <div class="form-group-custom span-3">
                                            <label>Grupo Cotización</label>
                                            <select name="grupo_cotizacion" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php foreach(['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11'] as $g): ?>
                                                    <option value="<?= $g ?>" <?= ($alumno['grupo_cotizacion'] ?? '') == $g ? 'selected' : '' ?>><?= $g ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Categoría Profesional</label>
                                            <select name="categoria_profesional" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php foreach(['Directivo', 'Mando Intermedio', 'Técnico', 'Trabajador cualificado', 'Trabajador de baja cualificación'] as $cat): ?>
                                                    <option value="<?= $cat ?>" <?= ($alumno['categoria_profesional'] ?? '') == $cat ? 'selected' : '' ?>><?= $cat ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Área Funcional</label>
                                            <select name="area_funcional" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php foreach(['Dirección', 'Administración', 'Comercial', 'Mantenimiento', 'Producción'] as $area): ?>
                                                    <option value="<?= $area ?>" <?= ($alumno['area_funcional'] ?? '') == $area ? 'selected' : '' ?>><?= $area ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Ocupación CNO (4 dig.)</label>
                                            <input type="text" name="ocupacion_cno" maxlength="4" class="form-control-edit" value="<?= htmlspecialchars($alumno['ocupacion_cno'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Situación Laboral</label>
                                            <select name="situacion_laboral" class="form-control-edit">
                                                <option value="">---</option>
                                                <option value="Ocupado" <?= ($alumno['situacion_laboral'] ?? '') == 'Ocupado' ? 'selected' : '' ?>>Ocupado</option>
                                                <option value="Desempleado DSP" <?= ($alumno['situacion_laboral'] ?? '') == 'Desempleado DSP' ? 'selected' : '' ?>>Desempleado DSP</option>
                                                <option value="Desempleado DSPLD" <?= ($alumno['situacion_laboral'] ?? '') == 'Desempleado DSPLD' ? 'selected' : '' ?>>Desempleado DSPLD</option>
                                                <option value="Cuidador CPN" <?= ($alumno['situacion_laboral'] ?? '') == 'Cuidador CPN' ? 'selected' : '' ?>>Cuidador CPN</option>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Cod. Sit. Laboral (1)</label>
                                            <input type="text" name="situacion_laboral_codigo" class="form-control-edit" placeholder="Ej: RG, FD, ERTE, AU..." value="<?= htmlspecialchars($alumno['situacion_laboral_codigo'] ?? '') ?>">
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Otra Titulación (Anexo I)</label>
                                            <select name="otra_titulacion" class="form-control-edit">
                                                <option value="">---</option>
                                                <?php foreach([
                                                    "PR - Carnet profesional / Profesiones Reguladas",
                                                    "A1 - Nivel de idioma A1 del MCER",
                                                    "A2 - Nivel de idioma A2 del MCER",
                                                    "B1 - Nivel de idioma B1 del MCER",
                                                    "B2 - Nivel de idioma B2 del MCER",
                                                    "C1 - Nivel de idioma C1 del MCER",
                                                    "C2 - Nivel de idioma C2 del MCER",
                                                    "ZZ - Otra"
                                                ] as $ot): ?>
                                                    <option value="<?= htmlspecialchars($ot) ?>" <?= ($alumno['otra_titulacion'] ?? '') == $ot ? 'selected' : '' ?>><?= htmlspecialchars($ot) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-group-custom span-3">
                                            <label>Especificar Otra Tit. (ZZ)</label>
                                            <input type="text" name="otra_titulacion_especificar" class="form-control-edit" placeholder="Especificar si marcó ZZ..." value="<?= htmlspecialchars($alumno['otra_titulacion_especificar'] ?? '') ?>">
                                        </div>
                                    </div>
                                </div>

                                <!-- Fila inferior de Checkboxes de Control -->
                                <div style="border-top: 1px solid var(--v2-border, var(--border-color)); padding-top: 1.15rem; margin-top: 1.25rem;">
                                    <div class="alu-flags-row">
                                        <label class="alu-flag-pill" for="bloqueado" style="color: #dc2626;">
                                            <input type="checkbox" name="bloqueado" id="bloqueado" <?= ($alumno['bloqueado'] ?? 0) ? 'checked' : '' ?>>
                                            <span>🚫 BLOQUEADO</span>
                                        </label>
                                        <label class="alu-flag-pill" for="restringido" style="color: #d97706;">
                                            <input type="checkbox" name="restringido" id="restringido" <?= ($alumno['restringido'] ?? 0) ? 'checked' : '' ?>>
                                            <span>⚠️ RESTRINGIDO</span>
                                        </label>
                                        <label class="alu-flag-pill" for="baja" style="color: #475569;">
                                            <input type="checkbox" name="baja" id="baja" <?= ($alumno['baja'] ?? 0) ? 'checked' : '' ?>>
                                            <span>📉 BAJA</span>
                                        </label>
                                        <label class="alu-flag-pill" for="es_nuestro" style="color: #2563eb;">
                                            <input type="checkbox" name="es_nuestro" id="es_nuestro" <?= ($alumno['es_nuestro'] ?? 0) ? 'checked' : '' ?>>
                                            <span><i class="fas fa-star"></i> ALUMNO PROPIO</span>
                                        </label>
                                        <label class="alu-flag-pill" for="discapacidad" style="color: #7c3aed;">
                                            <input type="checkbox" name="discapacidad" id="discapacidad" <?= ($alumno['discapacidad'] ?? 0) ? 'checked' : '' ?>>
                                            <span><i class="fas fa-wheelchair"></i> DISCAPACIDAD</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                            <!-- SECCIÓN 2: DIRECCIÓN Y CONTACTO -->
                            <div class="card-section-premium">
                                <h3 class="card-section-title"><i class="fas fa-map-marked-alt"></i> Domicilio y Contacto</h3>
                                <div class="form-grid">
                                    <div class="form-group-custom span-2">
                                        <label>Tipo Vía</label>
                                        <select name="tipo_via" class="form-control-edit">
                                            <option value="">---</option>
                                            <?php 
                                            $vias = ["Calle", "Avenida", "Plaza", "Carretera", "Paseo"];
                                            foreach($vias as $v):
                                            ?>
                                                <option <?= ($alumno['tipo_via'] ?? '') == $v ? 'selected' : '' ?>><?= $v ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group-custom span-5">
                                        <label>Nombre de la Vía</label>
                                        <input type="text" name="nombre_via" class="form-control-edit" value="<?= htmlspecialchars($alumno['nombre_via'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Tipo Número</label>
                                        <select name="tipo_num" class="form-control-edit">
                                            <option <?= ($alumno['tipo_num'] ?? '') == 'Número' ? 'selected' : '' ?>>Número</option>
                                            <option <?= ($alumno['tipo_num'] ?? '') == 'Kilómetro' ? 'selected' : '' ?>>Kilómetro</option>
                                            <option <?= ($alumno['tipo_num'] ?? '') == 'Sin Número' ? 'selected' : '' ?>>Sin Número</option>
                                        </select>
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Número</label>
                                        <input type="text" name="num_domicilio" class="form-control-edit" value="<?= htmlspecialchars($alumno['num_domicilio'] ?? '') ?>">
                                    </div>

                                    <div class="form-group-custom span-2">
                                        <label>Bloque</label>
                                        <input type="text" name="bloque" class="form-control-edit" value="<?= htmlspecialchars($alumno['bloque'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Portal</label>
                                        <input type="text" name="portal" class="form-control-edit" value="<?= htmlspecialchars($alumno['portal'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Escalera</label>
                                        <input type="text" name="escalera" class="form-control-edit" value="<?= htmlspecialchars($alumno['escalera'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Planta</label>
                                        <input type="text" name="planta" class="form-control-edit" value="<?= htmlspecialchars($alumno['planta'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Puerta</label>
                                        <input type="text" name="puerta" class="form-control-edit" value="<?= htmlspecialchars($alumno['puerta'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Calificador</label>
                                        <select name="calificador" class="form-control-edit">
                                            <option value=""></option>
                                            <option <?= ($alumno['calificador'] ?? '') == 'Bis' ? 'selected' : '' ?>>Bis</option>
                                            <option <?= ($alumno['calificador'] ?? '') == 'Duplicado' ? 'selected' : '' ?>>Duplicado</option>
                                            <option <?= ($alumno['calificador'] ?? '') == 'Moderno' ? 'selected' : '' ?>>Moderno</option>
                                        </select>
                                    </div>

                                    <div class="form-group-custom span-8">
                                        <label>Complemento Dirección</label>
                                        <input type="text" name="complemento" class="form-control-edit" value="<?= htmlspecialchars($alumno['complemento'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Dirección Corta (Compatibilidad)</label>
                                        <input type="text" name="domicilio" class="form-control-edit" value="<?= htmlspecialchars($alumno['domicilio'] ?? '') ?>">
                                    </div>
                                    
                                    <input type="hidden" name="domicilio_full" id="domicilio_full">

                                    <div class="form-group-custom span-2">
                                        <label>Código Postal</label>
                                        <input type="text" name="cp" class="form-control-edit" value="<?= htmlspecialchars($alumno['cp'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-5">
                                        <label>Localidad</label>
                                        <input type="text" name="localidad" class="form-control-edit" value="<?= htmlspecialchars($alumno['localidad'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-5">
                                        <label>Provincia</label>
                                        <select name="provincia" class="form-control-edit">
                                            <option value="">---</option>
                                            <?php foreach ($provincias as $p): ?>
                                                <option value="<?= $p ?>" <?= ($alumno['provincia'] ?? '') == $p ? 'selected' : '' ?>><?= $p ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="form-group-custom span-3">
                                        <label>Teléfono Principal</label>
                                        <input type="text" name="telefono" class="form-control-edit" value="<?= htmlspecialchars($alumno['telefono'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Móvil / Trabajo</label>
                                        <input type="text" name="telefono_empresa" class="form-control-edit" value="<?= htmlspecialchars($alumno['telefono_empresa'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Email Académico</label>
                                        <input type="email" name="email" class="form-control-edit" value="<?= htmlspecialchars($alumno['email'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Email Secundario</label>
                                        <input type="email" name="email_2" class="form-control-edit" value="<?= htmlspecialchars($alumno['email_2'] ?? '') ?>">
                                    </div>

                                    <div class="form-group-custom span-4">
                                        <label>Email Personal</label>
                                        <input type="email" name="email_personal" class="form-control-edit" value="<?= htmlspecialchars($alumno['email_personal'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Nacionalidad</label>
                                        <input type="text" name="nacionalidad" class="form-control-edit" value="<?= htmlspecialchars($alumno['nacionalidad'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Usuario Teams</label>
                                        <input type="text" name="teams" class="form-control-edit" value="<?= htmlspecialchars($alumno['teams'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Activo Hasta</label>
                                        <input type="date" name="activo_hasta" class="form-control-edit" value="<?= htmlspecialchars($alumno['activo_hasta'] ?? '') ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- SECCIÓN 3: CONFIGURACIÓN MOODLE -->
                            <div class="card-section-premium card-section-moodle">
                                <h3 class="card-section-title"><i class="fas fa-graduation-cap"></i> Acceso Plataforma Moodle (Datos Manuales)</h3>
                                <div class="form-grid">
                                    <div class="form-group-custom span-5">
                                        <label>Usuario Moodle</label>
                                        <input type="text" name="plat_usuario" class="form-control-edit" value="<?= htmlspecialchars($alumno['plat_usuario'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-5">
                                        <label>Clave Acceso</label>
                                        <input type="text" name="plat_clave" class="form-control-edit" value="<?= htmlspecialchars($alumno['plat_clave'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <div class="checkbox-group-custom" style="color: #0369a1; padding-top: 25px;">
                                            <input type="checkbox" name="enviar_emails" id="enviar_emails" <?= ($alumno['enviar_emails'] ?? 1) ? 'checked' : '' ?>>
                                            <label for="enviar_emails" style="color: #0369a1; cursor: pointer;">Notificaciones</label>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- SECCIÓN 4: INFORMACIÓN LABORAL Y ACADÉMICA -->
                            <div class="card-section-premium">
                                <h3 class="card-section-title"><i class="fas fa-briefcase"></i> Información Laboral y Académica</h3>
                                <div class="form-grid">
                                    <div class="form-group-custom span-5">
                                        <label>Empresa Actual / Razón Social</label>
                                        <input type="text" name="empresa_actual_txt" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_nombre'] ?? '') ?>" placeholder="Escriba el nombre de la empresa...">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>C.I.F. Empresa</label>
                                        <input type="text" name="empresa_cif" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_cif'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Tamaño Empresa</label>
                                        <select name="empresa_tamano" class="form-control-edit">
                                            <option value="">---</option>
                                            <?php foreach(['Inferior a 10', 'De 10 a 49', 'De 50 a 99', 'De 100 a 249', '250 y más'] as $t): ?>
                                                <option value="<?= $t ?>" <?= ($alumno['empresa_tamano'] ?? '') == $t ? 'selected' : '' ?>><?= $t ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group-custom span-6">
                                        <label>Sector de Actividad</label>
                                        <input type="text" name="empresa_sector" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_sector'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-6">
                                        <label>Convenio de Aplicación</label>
                                        <input type="text" name="empresa_convenio" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_convenio'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Domicilio Empresa</label>
                                        <input type="text" name="empresa_domicilio" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_domicilio'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Localidad Empresa</label>
                                        <input type="text" name="empresa_localidad" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_localidad'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>C.P. Empresa</label>
                                        <input type="text" name="empresa_cp" class="form-control-edit" value="<?= htmlspecialchars($alumno['empresa_cp'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-3">
                                        <label>Centro de Trabajo</label>
                                        <input type="text" name="centro_trabajo" class="form-control-edit" value="<?= htmlspecialchars($alumno['centro_trabajo'] ?? '') ?>">
                                    </div>

                                    <div class="form-group-custom span-4">
                                        <label>Preferencia Presencialidad</label>
                                        <input type="text" name="pref_presencial" class="form-control-edit" value="<?= htmlspecialchars($alumno['pref_presencial'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Modulación</label>
                                        <input type="text" name="modulacion" class="form-control-edit" value="<?= htmlspecialchars($alumno['modulacion'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Horarios Disponibles</label>
                                        <input type="text" name="horarios" class="form-control-edit" value="<?= htmlspecialchars($alumno['horarios'] ?? '') ?>">
                                    </div>

                                    <div class="form-group-custom span-2">
                                        <label>Mañanas Desde</label>
                                        <input type="text" name="mananas_desde" class="form-control-edit" value="<?= htmlspecialchars($alumno['mananas_desde'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Mañanas Hasta</label>
                                        <input type="text" name="mananas_hasta" class="form-control-edit" value="<?= htmlspecialchars($alumno['mananas_hasta'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Tardes Desde</label>
                                        <input type="text" name="tardes_desde" class="form-control-edit" value="<?= htmlspecialchars($alumno['tardes_desde'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-2">
                                        <label>Tardes Hasta</label>
                                        <input type="text" name="tardes_hasta" class="form-control-edit" value="<?= htmlspecialchars($alumno['tardes_hasta'] ?? '') ?>">
                                    </div>
                                    <div class="form-group-custom span-4">
                                        <label>Solo los días</label>
                                        <input type="text" name="solo_los" class="form-control-edit" value="<?= htmlspecialchars($alumno['solo_los'] ?? '') ?>">
                                    </div>

                                    <div class="form-group-custom span-12">
                                        <label>Observaciones Generales</label>
                                        <textarea name="observaciones" class="form-control-edit" rows="3"><?= htmlspecialchars($alumno['observaciones'] ?? '') ?></textarea>
                                    </div>
                                </div>
                            </div>

                            <div style="margin-top: 2rem; text-align: right; border-top: 1px solid #e2e8f0; padding-top: 1.5rem;">
                                <button type="submit" class="btn btn-primary" style="padding: 0.8rem 2.5rem; font-weight: 700; font-size: 0.9rem;">💾 Guardar Todos los Cambios</button>
                            </div>
                </form>
            </div>

            <!-- TAB: Inscripciones -->
            <div id="tab-inscripciones" style="<?= $active_tab == 'inscripciones' ? '' : 'display:none;' ?>">
                
                <div class="card-section-premium" style="padding: 2rem;">
                    <?php if (isset($_GET['moodle_unenroll'])): ?>
                        <div style="background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; border-left: 4px solid #10b981; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-check-circle" style="font-size: 1.1rem; color: #10b981;"></i>
                            <span>Matrícula eliminada correctamente de la Intranet y alumno desmatriculado con éxito del Aula Virtual (Moodle).</span>
                        </div>
                    <?php endif; ?>
                    <?php if (isset($_GET['moodle_enrol'])): ?>
                        <div style="background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; border-left: 4px solid #10b981; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-check-circle" style="font-size: 1.1rem; color: #10b981;"></i>
                            <span>Alumno matriculado correctamente en la Intranet y volcado/inscrito en Moodle.</span>
                        </div>
                    <?php endif; ?>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem;">
                        <h3 class="card-section-title" style="margin-bottom: 0;"><i class="fas fa-graduation-cap"></i> Cursos Contratos-Programa</h3>
                        <button class="btn btn-primary" onclick="document.getElementById('form-nueva-inscripcion').style.display='block'; document.getElementById('form-nueva-inscripcion').scrollIntoView({behavior: 'smooth'}); return false;" style="padding: 8px 16px; font-size: 0.8rem; font-weight: 700; display: inline-flex; align-items: center; gap: 0.5rem;">
                            <i class="fas fa-plus"></i> Nueva inscripción
                        </button>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; background: #f8fafc; padding: 10px 15px; border-radius: 10px; border: 1px solid var(--border-color);">
                        <div style="color: var(--text-muted); font-size: 0.8rem; font-weight: 500;">
                            <i class="fas fa-info-circle" style="color: var(--primary-color); margin-right: 5px;"></i> Se muestran cursos de todas las convocatorias.
                        </div>
                        <a href="#" class="btn btn-secondary" style="padding: 5px 12px; font-size: 0.75rem; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; font-weight: 600; background: white;">
                            <i class="fas fa-filter"></i> Ver sólo convocatoria actual
                        </a>
                    </div>

                    <div style="overflow-x: auto; border: 1px solid var(--border-color); border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02);">
                        <table class="table-premium-dense">
                            <thead>
                                <tr>
                                    <th>Empresa</th>
                                    <th>Plan</th>
                                    <th>Nº Acción</th>
                                    <th>Nº Grupo</th>
                                    <th>Modalidad</th>
                                    <th>Horas</th>
                                    <th>Curso</th>
                                    <th>Tutor</th>
                                    <th>Situación</th>
                                    <th>Envío Claves</th>
                                    <th>Inicio</th>
                                    <th>Fin</th>
                                    <th style="text-align: center; width: 60px;">Ficha</th>
                                    <th style="text-align: center; width: 60px;">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($matriculas)): ?>
                                    <tr>
                                        <td colspan="14" style="text-align: center; color: var(--text-muted); padding: 2rem 0; font-style: italic;">No hay inscripciones registradas.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($matriculas as $mat): ?>
                                        <tr>
                                            <td style="font-weight: 600; color: var(--primary-color);"><?= htmlspecialchars($mat['empresa_nombre'] ?? 'DESEMPLEADO') ?></td>
                                            <td><?= htmlspecialchars($mat['plan_nombre'] ?? 'Formación 2025') ?></td>
                                            <td style="font-weight: 600;"><?= htmlspecialchars($mat['af_abreviatura'] ?? 'N/A') ?></td>
                                            <td><?= htmlspecialchars($mat['numero_grupo'] ?? '1') ?></td>
                                            <td>
                                                <span style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-weight: 600; font-size: 0.72rem; color: #475569;"><?= htmlspecialchars($mat['modalidad_real'] ?? 'T') ?></span>
                                            </td>
                                            <td style="font-weight: 500;"><?= htmlspecialchars($mat['horas'] ?? '0') ?> h</td>
                                            <td style="max-width: 250px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($mat['curso_nombre'] ?? $mat['convocatoria_nombre'] ?? '') ?>">
                                                <?= htmlspecialchars($mat['curso_nombre'] ?? $mat['convocatoria_nombre'] ?? '') ?>
                                            </td>
                                            <td style="color: var(--text-muted);"><?= htmlspecialchars(trim(($mat['tutor_nombre'] ?? '') . ' ' . ($mat['tutor_apellidos'] ?? ''))) ?></td>
                                            <td>
                                                <?php
                                                $estado_val = strtolower($mat['estado'] ?? '');
                                                $badge_class = 'badge-default';
                                                if (stripos($estado_val, 'admitido') !== false) $badge_class = 'badge-admitido';
                                                elseif (stripos($estado_val, 'inscrito') !== false || stripos($estado_val, 'preinscrito') !== false) $badge_class = 'badge-inscrito';
                                                elseif (stripos($estado_val, 'espera') !== false || stripos($estado_val, 'pendiente') !== false) $badge_class = 'badge-espera';
                                                elseif (stripos($estado_val, 'baja') !== false || stripos($estado_val, 'abandono') !== false) $badge_class = 'badge-baja';
                                                elseif (stripos($estado_val, 'finalizado') !== false || stripos($estado_val, 'finalizada') !== false) $badge_class = 'badge-finalizado';
                                                ?>
                                                <span class="badge <?= $badge_class ?>"><?= htmlspecialchars($mat['estado']) ?></span>
                                            </td>
                                            <td>
                                                <?php if (!empty($mat['envio_claves'])): ?>
                                                    <span class="badge badge-finalizado" style="font-size:0.75rem;" title="Enviado el <?= $mat['fecha_claves'] ? date('d/m/Y', strtotime($mat['fecha_claves'])) : '' ?>">SÍ <?= $mat['fecha_claves'] ? '(' . date('d/m/Y', strtotime($mat['fecha_claves'])) . ')' : '' ?></span>
                                                <?php else: ?>
                                                    <span class="badge badge-baja" style="font-size:0.75rem;">NO</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-weight: 500;"><?= !empty($mat['grupo_inicio']) && $mat['grupo_inicio'] != '0000-00-00' ? date('d/m/Y', strtotime($mat['grupo_inicio'])) : '' ?></td>
                                            <td style="font-weight: 500;"><?= !empty($mat['grupo_fin']) && $mat['grupo_fin'] != '0000-00-00' ? date('d/m/Y', strtotime($mat['grupo_fin'])) : '' ?></td>
                                            <td style="text-align: center;">
                                                <a href="ficha_matricula.php?id=<?= $mat['id'] ?>" class="btn btn-secondary" style="padding: 6px; border-radius: 6px; min-width: auto; background: rgba(30,64,175,0.05); color: var(--primary-color); border: 1px solid rgba(30,64,175,0.1); display: inline-flex; align-items: center; justify-content: center;" title="Editar Matrícula">
                                                    <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" style="display: inline-block;"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
                                                </a>
                                            </td>
                                            <td style="text-align: center;">
                                                <?php if (!$is_comercial): ?>
                                                <form method="POST" style="display: inline; margin: 0;" onsubmit="return confirm('¿Estás seguro de dar de baja al alumno de esta inscripción? (Se desmatriculará de la Intranet y del Aula Virtual Moodle).');">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                    <input type="hidden" name="action" value="delete_inscripcion">
                                                    <input type="hidden" name="matricula_id" value="<?= $mat['id'] ?>">
                                                    <button type="submit" class="btn" style="padding: 6px; border-radius: 6px; min-width: auto; background: rgba(239,68,68,0.05); color: #ef4444; border: 1px solid rgba(239,68,68,0.1); display: inline-flex; align-items: center; justify-content: center; cursor: pointer;" title="Dar de baja / Eliminar de Intranet y Moodle">
                                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" style="display: inline-block;"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Bonificados Header -->
                    <div style="margin-top: 2rem; background: #faf5ff; border: 1px solid #e9d5ff; border-radius: 12px; padding: 1.25rem; display: flex; align-items: center; justify-content: space-between;">
                        <div style="display: flex; align-items: center; gap: 0.5rem; color: #6b21a8; font-weight: 700; font-size: 0.85rem;">
                            <i class="fas fa-percentage"></i> CURSOS BONIFICADOS
                        </div>
                        <span style="font-size: 0.8rem; color: #7b39b3; font-weight: 500; font-style: italic;">No hay inscripciones bonificadas</span>
                    </div>
                </div>
                
                <!-- Formulario Añadir Inscripcion (Restringido al mismo Plan del alumno) -->
                <div id="form-nueva-inscripcion" class="card-section-premium" style="display: none; margin-top: 1.5rem; background: #f8fafc; border-color: var(--primary-color);">
                    <h3 class="card-section-title" style="color: var(--primary-color); border-left-color: var(--primary-color);"><i class="fas fa-plus-circle"></i> Registrar Nueva Inscripción (Mismo Plan del Alumno)</h3>
                    
                    <?php if (!empty($alumno_planes)): ?>
                        <div style="background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 0.82rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-lock" style="font-size: 1.1rem; flex-shrink: 0;"></i>
                            <span><strong>Restricción de Plan:</strong> El alumno únicamente puede realizar Acciones Formativas pertenecientes a su mismo Plan previa: <strong><?= htmlspecialchars(implode(', ', array_column($alumno_planes, 'plan_nombre'))) ?></strong>.</span>
                        </div>
                    <?php else: ?>
                        <div style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #475569; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 0.82rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-info-circle" style="font-size: 1.1rem; flex-shrink: 0;"></i>
                            <span>Selecciona la Acción Formativa / Grupo para matricular al alumno.</span>
                        </div>
                    <?php endif; ?>

                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="action" value="add_inscripcion">
                        
                        <div class="form-grid">
                            <div class="form-group-custom span-7">
                                <label>Acción Formativa / Grupo Disponible *</label>
                                <select name="grupo_id" required class="form-control-edit">
                                    <option value="">-- Seleccionar Acción Formativa del Plan --</option>
                                    <?php if (empty($grupos_disponibles)): ?>
                                        <option value="" disabled>No hay acciones formativas/grupos disponibles para el Plan del alumno</option>
                                    <?php else: ?>
                                        <?php foreach ($grupos_disponibles as $gDisp): ?>
                                            <option value="<?= $gDisp['grupo_id'] ?>">
                                                [<?= htmlspecialchars($gDisp['plan_nombre']) ?>] AF <?= htmlspecialchars($gDisp['num_accion']) ?>: <?= htmlspecialchars($gDisp['curso_nombre']) ?> (<?= htmlspecialchars($gDisp['numero_grupo']) ?> - <?= htmlspecialchars($gDisp['modalidad']) ?> - <?= $gDisp['horas'] ?>h)
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="form-group-custom span-2">
                                <label>Estado *</label>
                                <select name="estado" required class="form-control-edit">
                                    <option value="Inscrito" selected>Inscrito</option>
                                    <option value="Activo">Activo</option>
                                    <option value="Finalizada">Finalizada</option>
                                    <option value="Baja">Baja</option>
                                    <option value="Cancelada">Cancelada</option>
                                </select>
                            </div>
                            <div class="form-group-custom span-3">
                                <label>Fecha de Matrícula</label>
                                <input type="date" name="fecha_matricula" value="<?= date('Y-m-d') ?>" class="form-control-edit">
                            </div>
                        </div>
                        
                        <div style="margin-top: 1.5rem; text-align: right; display: flex; gap: 0.5rem; justify-content: flex-end;">
                            <button type="submit" class="btn btn-primary" style="padding: 8px 20px; font-weight: 700; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;">
                                <i class="fas fa-save"></i> Registrar Inscripción
                            </button>
                            <button type="button" class="btn" onclick="document.getElementById('form-nueva-inscripcion').style.display='none'; return false;" style="padding: 8px 20px; font-weight: 700; font-size: 0.8rem; background: #ef4444; color: white; border: 1px solid #ef4444; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; cursor: pointer;">
                                <i class="fas fa-times"></i> Cancelar
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- TAB: Envío de Claves -->
            <div id="tab-envio_claves" style="<?= $active_tab == 'envio_claves' ? '' : 'display:none;' ?>">
                <div class="card-section-premium" style="padding: 2rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem;">
                        <h3 class="card-section-title" style="margin-bottom: 0; color: #0284c7; border-left-color: #0284c7;">
                            <i class="fas fa-key"></i> Gestión y Envío de Claves por Mail
                        </h3>
                    </div>

                    <!-- Card Informativa de Credenciales del Alumno -->
                    <div style="background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 12px; padding: 1.25rem; margin-bottom: 2rem;">
                        <h4 style="margin: 0 0 10px 0; color: #0369a1; font-size: 0.9rem; font-weight: 700;">
                            <i class="fas fa-user-lock"></i> Credenciales de Acceso del Alumno
                        </h4>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; font-size: 0.85rem;">
                            <div>
                                <span style="color: #64748b; font-weight: 500;">Email destinatario:</span><br>
                                <strong style="color: #0f172a;"><?= htmlspecialchars($alumno['email'] ?? 'Sin e-mail registrado') ?></strong>
                            </div>
                            <div>
                                <span style="color: #64748b; font-weight: 500;">Usuario Plataforma:</span><br>
                                <strong style="color: #0369a1;"><?= htmlspecialchars($alumno['plat_usuario'] ?? 'Se generará automáticamente') ?></strong>
                            </div>
                            <div>
                                <span style="color: #64748b; font-weight: 500;">Contraseña Plataforma:</span><br>
                                <strong style="color: #0369a1;"><?= htmlspecialchars($alumno['plat_clave'] ?? 'Se generará automáticamente') ?></strong>
                            </div>
                        </div>
                    </div>

                    <!-- Tabla de Cursos para Envío de Claves -->
                    <div style="overflow-x: auto; border: 1px solid var(--border-color); border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02);">
                        <table class="table-premium-dense">
                            <thead>
                                <tr>
                                    <th>Curso / Acción Formativa</th>
                                    <th>Grupo</th>
                                    <th>Modalidad</th>
                                    <th>Estado Matrícula</th>
                                    <th>Envío Claves</th>
                                    <th>Último Envío</th>
                                    <th style="text-align: center; width: 140px;">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($matriculas)): ?>
                                    <tr>
                                        <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 2rem 0; font-style: italic;">No hay cursos registrados para este alumno.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($matriculas as $mat): ?>
                                        <tr>
                                            <td style="font-weight: 700; color: var(--primary-color);">
                                                <?= htmlspecialchars($mat['curso_nombre'] ?? $mat['convocatoria_nombre'] ?? 'Curso') ?>
                                            </td>
                                            <td><?= htmlspecialchars($mat['numero_grupo'] ?? '1') ?></td>
                                            <td>
                                                <span style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-weight: 600; font-size: 0.72rem; color: #475569;"><?= htmlspecialchars($mat['modalidad_real'] ?? 'T') ?></span>
                                            </td>
                                            <td>
                                                <span class="badge badge-admitido"><?= htmlspecialchars($mat['estado'] ?? 'Inscrito') ?></span>
                                            </td>
                                            <td>
                                                <?php if (!empty($mat['envio_claves'])): ?>
                                                    <span class="badge badge-finalizado" style="font-size:0.8rem;">SÍ</span>
                                                <?php else: ?>
                                                    <span class="badge badge-baja" style="font-size:0.8rem;">NO</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-weight: 600; color: #475569;">
                                                <?= !empty($mat['fecha_claves']) ? date('d/m/Y', strtotime($mat['fecha_claves'])) : '—' ?>
                                            </td>
                                            <td style="text-align: center;">
                                                <button type="button" class="btn" style="background: #0284c7; color: white; border: none; padding: 6px 14px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;" onclick="enviarClavesAlumno(<?= $mat['id'] ?>, '<?= htmlspecialchars(addslashes($alumno['nombre'] . ' ' . $alumno['primer_apellido']), ENT_QUOTES) ?>', <?= (int)($mat['envio_claves'] ?? 0) ?>, '<?= !empty($mat['fecha_claves']) ? date('d/m/Y', strtotime($mat['fecha_claves'])) : '' ?>')">
                                                    <i class="fas fa-paper-plane"></i> Enviar Claves
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            
            <!-- TAB: Documentación -->
            <div id="tab-documentacion" style="<?= $active_tab == 'documentacion' ? '' : 'display:none;' ?>">
                
                <div style="display: grid; grid-template-columns: minmax(0, 1fr) 290px; gap: 2rem; align-items: start;">
                    
                    <!-- Columna Izquierda: Documentos Categorizados -->
                    <?php
                    $nombreSesionDoc = mb_strtolower(trim((string)($_SESSION['nombre_completo'] ?? '')), 'UTF-8');
                    $esEvaAlvarezDoc = (strpos($nombreSesionDoc, 'eva') !== false && (strpos($nombreSesionDoc, 'alvarez') !== false || strpos($nombreSesionDoc, 'álvarez') !== false));
                    $can_edit_docs = has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS]) || $esEvaAlvarezDoc;
                    $can_delete_docs = has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_JEFE_COMERCIAL]) || $esEvaAlvarezDoc;
                    ?>
                    <div>
                        <!-- 1. Documentación Común / General -->
                        <div class="card-section-premium">
                            <h3 class="card-section-title" style="border-left-color: var(--primary-color); color: var(--primary-color); margin-bottom: 1.5rem;">
                                <i class="fas fa-folder-open"></i> Documentación Común / General
                            </h3>
                            
                            <?php 
                            $docsGenerales = array_filter($documentos, function($d) { return empty($d['accion_id']); });
                            ?>
                            
                            <?php if (empty($docsGenerales)): ?>
                                <p style="color: var(--text-muted); font-size: 0.85rem; text-align: center; padding: 2rem 0; margin: 0; font-style: italic;">No hay documentos comunes subidos.</p>
                            <?php else: ?>
                                <div style="overflow-x: auto; border: 1px solid var(--border-color); border-radius: 10px;">
                                    <table class="table-premium-dense">
                                        <thead>
                                            <tr>
                                                <th>Nombre del Archivo</th>
                                                <th style="width: 130px;">Tipo Documento</th>
                                                <th style="width: 140px;">Fecha Subida</th>
                                                <th style="width: 120px;">Subido Por</th>
                                                <th style="text-align: center; width: 110px;">Acción</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($docsGenerales as $doc): ?>
                                                <tr>
                                                    <td style="font-weight: 600; color: var(--primary-color);"><?= htmlspecialchars($doc['nombre_archivo']) ?></td>
                                                    <td>
                                                        <span style="background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 2px 6px; border-radius: 4px; font-weight: 600; font-size: 0.72rem;"><?= htmlspecialchars($doc['tipo_documento'] ?? 'General') ?></span>
                                                    </td>
                                                    <td style="color: var(--text-muted);"><?= date('d/m/Y H:i', strtotime($doc['fecha_subida'])) ?></td>
                                                    <td style="color: var(--text-muted); font-weight: 500;"><?= htmlspecialchars($doc['username']) ?></td>
                                                    <td style="text-align: center;">
                                                        <div style="display: flex; gap: 5px; justify-content: center; flex-wrap: wrap;">
                                                            <a href="<?= htmlspecialchars($doc['ruta_archivo']) ?>" target="_blank" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; text-decoration: none; background: rgba(30,64,175,0.06); color: var(--primary-color); border: 1px solid rgba(30,64,175,0.18); white-space: nowrap;" title="Descargar archivo">
                                                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                                                Descargar
                                                            </a>
                                                            <?php if ($can_edit_docs): ?>
                                                            <button type="button" onclick="abrirEditarDoc(<?= $doc['id'] ?>, '<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>', '<?= htmlspecialchars(addslashes($doc['tipo_documento'] ?? 'General')) ?>', <?= $doc['accion_id'] ?? 'null' ?>)" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(234,179,8,0.09); color: #b45309; border: 1px solid rgba(234,179,8,0.28); white-space: nowrap;" title="Editar clasificación o archivo">
                                                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                                Editar
                                                            </button>
                                                            <?php endif; ?>
                                                            <?php if ($can_delete_docs): ?>
                                                            <form action="eliminar_documento.php" method="POST" style="margin:0; display:inline;" onsubmit="return confirm('¿Seguro que deseas eliminar el documento &quot;<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>&quot;? Esta acción no se puede deshacer.');">
                                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                                <input type="hidden" name="alumno_id" value="<?= (int)$id ?>">
                                                                <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                                                <button type="submit" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(220,38,38,0.08); color: #b91c1c; border: 1px solid rgba(220,38,38,0.28); white-space: nowrap;" title="Eliminar documento">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                                                    Eliminar
                                                                </button>
                                                            </form>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                        
                        <!-- 2. Documentación Propia de cada Acción Formativa -->
                        <div class="card-section-premium" style="background: none; border: none; box-shadow: none; padding: 0; margin-bottom: 2rem;">
                            <h3 class="card-section-title" style="margin-top: 0; margin-bottom: 1.5rem; border-left-color: #8e1d52; color: #8e1d52;">
                                <i class="fas fa-graduation-cap"></i> Documentación por Acción Formativa
                            </h3>
                            
                            <?php if (empty($acciones_inscrito)): ?>
                                <div style="border: 2px dashed var(--border-color); padding: 2.5rem; text-align: center; border-radius: 12px; background: #fff;">
                                    <i class="fas fa-info-circle" style="font-size: 2rem; color: var(--text-muted); margin-bottom: 0.75rem;"></i>
                                    <p style="color: var(--text-muted); font-size: 0.85rem; margin: 0; font-weight: 500;">El alumno no está inscrito en ninguna acción formativa para clasificar documentos específicos.</p>
                                </div>
                            <?php else: ?>
                                <?php foreach ($acciones_inscrito as $acc): ?>
                                    <div class="card-section-premium" style="border-left: 4px solid #db2777; margin-bottom: 1.5rem;">
                                        <h4 style="margin-top: 0; display: flex; align-items: center; gap: 0.75rem; font-size: 0.9rem; color: #9d174d; border-bottom: 1px solid #f1f5f9; padding-bottom: 0.75rem; margin-bottom: 1.25rem;">
                                            <span style="background: #fdf2f8; color: #9d174d; padding: 3px 8px; border-radius: 6px; font-size: 0.72rem; font-weight: 700; border: 1px solid #fbcfe8;"><?= htmlspecialchars($acc['curso_codigo']) ?></span>
                                            <span style="font-weight: 700;"><?= htmlspecialchars($acc['curso_titulo']) ?></span>
                                        </h4>
                                        
                                        <?php 
                                        $docsAccion = array_filter($documentos, function($d) use ($acc) { 
                                            return $d['accion_id'] == $acc['accion_id']; 
                                        });
                                        ?>
                                        
                                        <?php if (empty($docsAccion)): ?>
                                            <p style="color: var(--text-muted); font-size: 0.8rem; text-align: center; padding: 1.5rem 0; margin: 0; font-style: italic;">No hay documentos específicos subidos para esta acción formativa.</p>
                                        <?php else: ?>
                                            <div style="overflow-x: auto; border: 1px solid var(--border-color); border-radius: 10px;">
                                                <table class="table-premium-dense">
                                                    <thead>
                                                        <tr>
                                                            <th>Nombre del Archivo</th>
                                                            <th style="width: 130px;">Tipo Documento</th>
                                                            <th style="width: 140px;">Fecha Subida</th>
                                                            <th style="width: 120px;">Subido Por</th>
                                                            <th style="text-align: center; width: 110px;">Acción</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($docsAccion as $doc): ?>
                                                            <tr>
                                                                <td style="font-weight: 600; color: #9d174d;"><?= htmlspecialchars($doc['nombre_archivo']) ?></td>
                                                                <td>
                                                                    <span style="background: #fdf2f8; color: #9d174d; border: 1px solid #fbcfe8; padding: 2px 6px; border-radius: 4px; font-weight: 600; font-size: 0.72rem;"><?= htmlspecialchars($doc['tipo_documento'] ?? 'General') ?></span>
                                                                </td>
                                                                <td style="color: var(--text-muted);"><?= date('d/m/Y H:i', strtotime($doc['fecha_subida'])) ?></td>
                                                                <td style="color: var(--text-muted); font-weight: 500;"><?= htmlspecialchars($doc['username']) ?></td>
                                                                <td style="text-align: center;">
                                                                     <div style="display: flex; gap: 5px; justify-content: center; flex-wrap: wrap;">
                                                                         <a href="<?= htmlspecialchars($doc['ruta_archivo']) ?>" target="_blank" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; text-decoration: none; background: rgba(30,64,175,0.06); color: var(--primary-color); border: 1px solid rgba(30,64,175,0.18); white-space: nowrap;" title="Descargar archivo">
                                                                             <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                                                             Descargar
                                                                         </a>
                                                                         <?php if ($can_edit_docs): ?>
                                                                         <button type="button" onclick="abrirEditarDoc(<?= $doc['id'] ?>, '<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>', '<?= htmlspecialchars(addslashes($doc['tipo_documento'] ?? 'General')) ?>', <?= $doc['accion_id'] ?? 'null' ?>)" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(234,179,8,0.09); color: #b45309; border: 1px solid rgba(234,179,8,0.28); white-space: nowrap;" title="Editar clasificación o archivo">
                                                                             <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                                             Editar
                                                                         </button>
                                                                         <?php endif; ?>
                                                                         <?php if ($can_delete_docs): ?>
                                                                         <form action="eliminar_documento.php" method="POST" style="margin:0; display:inline;" onsubmit="return confirm('¿Seguro que deseas eliminar el documento &quot;<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>&quot;? Esta acción no se puede deshacer.');">
                                                                             <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                                             <input type="hidden" name="alumno_id" value="<?= (int)$id ?>">
                                                                             <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                                                             <button type="submit" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(220,38,38,0.08); color: #b91c1c; border: 1px solid rgba(220,38,38,0.28); white-space: nowrap;" title="Eliminar documento">
                                                                                 <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                                                                 Eliminar
                                                                             </button>
                                                                         </form>
                                                                         <?php endif; ?>
                                                                     </div>
                                                                 </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        
                        <!-- 3. Documentación de Historial (Acciones no actuales si existen) -->
                        <?php 
                        $enrolledActionIds = array_column($acciones_inscrito, 'accion_id');
                        $docsOtros = array_filter($documentos, function($d) use ($enrolledActionIds) {
                            return !empty($d['accion_id']) && !in_array($d['accion_id'], $enrolledActionIds);
                        });
                        ?>
                        
                        <?php if (!empty($docsOtros)): ?>
                            <div class="card-section-premium" style="border-left: 4px solid var(--text-muted);">
                                <h3 class="card-section-title" style="margin-top: 0; border-left: none; padding-left: 0; color: #475569; margin-bottom: 1.5rem;">
                                    <i class="fas fa-history"></i> Historial / Otros Cursos
                                </h3>
                                <div style="overflow-x: auto; border: 1px solid var(--border-color); border-radius: 10px;">
                                    <table class="table-premium-dense">
                                        <thead>
                                            <tr>
                                                <th>Nombre del Archivo</th>
                                                <th style="width: 130px;">Tipo Documento</th>
                                                <th>Curso / Acción Relacionada</th>
                                                <th style="width: 120px;">Subido Por</th>
                                                <th style="text-align: center; width: 110px;">Acción</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($docsOtros as $doc): ?>
                                                <tr>
                                                    <td style="font-weight: 600; color: #475569;"><?= htmlspecialchars($doc['nombre_archivo']) ?></td>
                                                    <td>
                                                        <span style="background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 2px 6px; border-radius: 4px; font-weight: 600; font-size: 0.72rem;"><?= htmlspecialchars($doc['tipo_documento'] ?? 'General') ?></span>
                                                    </td>
                                                    <td style="font-weight: 600; color: #9d174d;"><?= htmlspecialchars($doc['accion_titulo'] ?? 'Acción Formativa desvinculada') ?></td>
                                                    <td style="color: var(--text-muted);"><?= htmlspecialchars($doc['username']) ?></td>
                                                    <td style="text-align: center;">
                                                         <div style="display: flex; gap: 5px; justify-content: center; flex-wrap: wrap;">
                                                             <a href="<?= htmlspecialchars($doc['ruta_archivo']) ?>" target="_blank" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; text-decoration: none; background: rgba(71,85,105,0.06); color: #475569; border: 1px solid rgba(71,85,105,0.18); white-space: nowrap;" title="Descargar archivo">
                                                                 <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                                                 Descargar
                                                             </a>
                                                             <?php if ($can_edit_docs): ?>
                                                             <button type="button" onclick="abrirEditarDoc(<?= $doc['id'] ?>, '<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>', '<?= htmlspecialchars(addslashes($doc['tipo_documento'] ?? 'General')) ?>', <?= $doc['accion_id'] ?? 'null' ?>)" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(234,179,8,0.09); color: #b45309; border: 1px solid rgba(234,179,8,0.28); white-space: nowrap;" title="Editar clasificación o archivo">
                                                                 <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                                 Editar
                                                             </button>
                                                             <?php endif; ?>
                                                             <?php if ($can_delete_docs): ?>
                                                             <form action="eliminar_documento.php" method="POST" style="margin:0; display:inline;" onsubmit="return confirm('¿Seguro que deseas eliminar el documento &quot;<?= htmlspecialchars(addslashes($doc['nombre_archivo'])) ?>&quot;? Esta acción no se puede deshacer.');">
                                                                 <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                                 <input type="hidden" name="alumno_id" value="<?= (int)$id ?>">
                                                                 <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                                                 <button type="submit" style="padding: 5px 9px; font-size: 0.72rem; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; font-weight: 600; cursor: pointer; background: rgba(220,38,38,0.08); color: #b91c1c; border: 1px solid rgba(220,38,38,0.28); white-space: nowrap;" title="Eliminar documento">
                                                                     <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                                                     Eliminar
                                                                 </button>
                                                             </form>
                                                             <?php endif; ?>
                                                         </div>
                                                     </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Columna Derecha: Formulario de Subida -->
                    <div style="position: sticky; top: 20px;">
                        <div class="card-section-premium" style="background: #f8fafc; border-color: var(--border-color); padding: 1.75rem;">
                            <h3 class="card-section-title" style="margin-top: 0; margin-bottom: 1.5rem; border-left-color: var(--primary-color); color: var(--primary-color);">
                                <i class="fas fa-cloud-upload-alt"></i> Subir Documentación
                            </h3>
                            
                            <form action="subir_documento.php" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                <input type="hidden" name="alumno_id" value="<?= $id ?>">
                                
                                <div style="margin-bottom: 1.25rem;">
                                    <label style="display: block; font-weight: 700; font-size: 0.72rem; text-transform: uppercase; color: #475569; margin-bottom: 0.4rem; letter-spacing: 0.5px;">Seleccionar Archivo *</label>
                                    <input type="file" name="archivo" required class="form-control-edit" style="padding-top: 6px; background: white; height: auto;">
                                </div>
                                
                                <div style="margin-bottom: 1.25rem;">
                                    <label style="display: block; font-weight: 700; font-size: 0.72rem; text-transform: uppercase; color: #475569; margin-bottom: 0.4rem; letter-spacing: 0.5px;">Clasificación / Destino *</label>
                                    <select name="accion_id" class="form-control-edit">
                                        <option value="0">📁 General / Común</option>
                                        <?php if (!empty($acciones_inscrito)): ?>
                                            <optgroup label="Cursos / Acciones Formativas">
                                                <?php foreach ($acciones_inscrito as $acc): ?>
                                                    <option value="<?= $acc['accion_id'] ?>">
                                                        🎓 [<?= htmlspecialchars($acc['curso_codigo']) ?>] <?= htmlspecialchars($acc['curso_titulo']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                    </select>
                                    <p style="color: var(--text-muted); font-size: 0.7rem; margin-top: 0.4rem; line-height: 1.3;">
                                        Elige si el documento es genérico del alumno o si pertenece de forma exclusiva a una acción formativa.
                                    </p>
                                </div>
                                
                                <div style="margin-bottom: 1.75rem;">
                                    <label style="display: block; font-weight: 700; font-size: 0.72rem; text-transform: uppercase; color: #475569; margin-bottom: 0.4rem; letter-spacing: 0.5px;">Tipo de Documento</label>
                                    <select name="tipo_documento" class="form-control-edit">
                                        <option value="General" selected>General / Otro</option>
                                        <option value="DNI">DNI / NIE</option>
                                        <option value="Contrato">Contrato de Trabajo</option>
                                        <option value="Cabecera_Nomina">Cabecera de Nómina</option>
                                        <option value="Recibo_Autonomo">Recibo de Autónomo</option>
                                        <option value="Vida_Laboral">Vida Laboral</option>
                                        <option value="Anexo1">Anexo 1</option>
                                        <option value="Diploma">Diploma / Certificado</option>
                                    </select>
                                </div>
                                
                                <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; padding: 0.75rem; font-weight: 700; display: inline-flex; align-items: center; gap: 0.5rem; height: 42px;">
                                    <i class="fas fa-cloud-upload-alt"></i> Subir y Clasificar
                                </button>
                            </form>
                        </div>
                    </div>
                    
                </div>
            </div>

            <?php if ($can_manage_llamadas): ?>
            <!-- TAB: Llamadas Comerciales -->
            <div id="tab-llamadas" style="<?= $active_tab == 'llamadas' ? '' : 'display:none;' ?>">
                <?php
                    $telsAlumno = array_values(array_unique(array_filter([
                        trim($alumno['telefono'] ?? ''),
                        trim($alumno['telefono_empresa'] ?? '')
                    ])));
                    $qListado = !empty($telsAlumno[0]) ? $telsAlumno[0] : trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['primer_apellido'] ?? ''));
                    $is_comercial_only_tab = has_permission([ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]) && !has_permission([ROLE_ADMIN, ROLE_COORD]);
                ?>
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color);">
                    <div>
                        <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: var(--text-color); display: flex; align-items: center; gap: 0.5rem;">
                            <i class="fas fa-phone-volume" style="color: var(--primary-color);"></i>
                            Seguimiento y Llamadas Comerciales
                        </h3>
                        <p style="margin: 0.35rem 0 0; font-size: 0.85rem; color: var(--text-muted);">
                            <?php if (!empty($telsAlumno)): ?>
                                Teléfonos del alumno:
                                <?php foreach ($telsAlumno as $idxTel => $telVal): ?>
                                    <?= $idxTel > 0 ? ' · ' : '' ?>
                                    <a href="tel:<?= htmlspecialchars(preg_replace('/\s+/', '', $telVal)) ?>" style="font-weight: 700; color: var(--primary-color); text-decoration: none;">
                                        <?= htmlspecialchars($telVal) ?>
                                    </a>
                                <?php endforeach; ?>
                            <?php else: ?>
                                Sin teléfono registrado en la ficha.
                            <?php endif; ?>
                        </p>
                    </div>
                    <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                        <a href="comerciales_llamadas.php?buscar=1&q=<?= urlencode($qListado) ?>" class="btn btn-glass" style="border: 1px solid var(--border-color); color: var(--text-color); font-weight: 600;">
                            <i class="fas fa-list-ul"></i> Ver en Listado de Llamadas
                        </a>
                        <a href="ficha_llamada.php?alumno_id=<?= $id ?>" class="btn btn-primary" style="font-weight: 700;">
                            <i class="fas fa-plus"></i> Registrar Nueva Llamada
                        </a>
                    </div>
                </div>

                <?php if (empty($llamadas_alumno)): ?>
                    <div style="text-align: center; padding: 3rem 1.5rem; background: rgba(15, 23, 42, 0.02); border: 1px dashed var(--border-color); border-radius: 14px;">
                        <div style="width: 56px; height: 56px; margin: 0 auto 1rem; border-radius: 16px; background: rgba(0, 108, 228, 0.1); color: var(--primary-color); display: flex; align-items: center; justify-content: center; font-size: 1.4rem;">
                            <i class="fas fa-phone-slash"></i>
                        </div>
                        <h4 style="margin: 0 0 0.4rem; font-size: 1rem; color: var(--text-color);">Aún no hay llamadas registradas para este alumno</h4>
                        <p style="margin: 0 0 1.25rem; font-size: 0.875rem; color: var(--text-muted);">
                            Puedes registrar una nueva llamada ahora mismo o consultar el listado general de llamadas.
                        </p>
                        <a href="ficha_llamada.php?alumno_id=<?= $id ?>" class="btn btn-primary">
                            <i class="fas fa-phone-alt"></i> Añadir Primera Llamada
                        </a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table" style="width: 100%; border-collapse: collapse;">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Hora</th>
                                    <th>Asunto</th>
                                    <th>Notas</th>
                                    <th>Comercial</th>
                                    <th>Enviada Info</th>
                                    <th>Resultado</th>
                                    <th style="text-align: right;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($llamadas_alumno as $ll): 
                                    $resTxt = trim($ll['resultado'] ?? '');
                                    $badgeStyle = 'background: rgba(100,116,139,0.12); color: #475569;';
                                    if (stripos($resTxt, 'Interesado') !== false || stripos($resTxt, 'Cita') !== false) {
                                        $badgeStyle = 'background: rgba(16,185,129,0.14); color: #059669;';
                                    } elseif (stripos($resTxt, 'Volver') !== false) {
                                        $badgeStyle = 'background: rgba(245,158,11,0.16); color: #b45309;';
                                    } elseif (stripos($resTxt, 'No interesa') !== false || stripos($resTxt, 'Equivocado') !== false) {
                                        $badgeStyle = 'background: rgba(239,68,68,0.14); color: #dc2626;';
                                    }
                                ?>
                                <tr>
                                    <td style="white-space: nowrap; font-weight: 600;">
                                        <?= !empty($ll['fecha']) ? date('d/m/Y', strtotime($ll['fecha'])) : '-' ?>
                                    </td>
                                    <td style="white-space: nowrap;"><?= htmlspecialchars($ll['hora'] ?? '-') ?></td>
                                    <td style="font-weight: 600;"><?= htmlspecialchars($ll['asunto'] ?: '-') ?></td>
                                    <td style="max-width: 320px; white-space: normal; font-size: 0.83rem; color: var(--text-muted);">
                                        <?= nl2br(htmlspecialchars($ll['notas'] ?: '-')) ?>
                                    </td>
                                    <td style="white-space: nowrap;">
                                        <?= htmlspecialchars(trim(($ll['comercial_nombre'] ?? '') . ' ' . ($ll['comercial_apellidos'] ?? ''))) ?: 'Sistema' ?>
                                    </td>
                                    <td style="text-align: center; white-space: nowrap;">
                                        <?= htmlspecialchars($ll['enviada_info'] ?: '-') ?>
                                        <?php if (!empty($ll['fecha_envio'])): ?>
                                            <div style="font-size: 0.72rem; color: var(--text-muted);"><?= date('d/m/Y', strtotime($ll['fecha_envio'])) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="white-space: nowrap;">
                                        <?php if ($resTxt !== ''): ?>
                                            <span style="display: inline-block; padding: 0.25rem 0.65rem; border-radius: 999px; font-size: 0.75rem; font-weight: 700; <?= $badgeStyle ?>">
                                                <?= htmlspecialchars($resTxt) ?>
                                            </span>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right; white-space: nowrap;">
                                        <a href="ficha_llamada.php?call_id=<?= (int)$ll['id'] ?>" class="btn btn-glass" style="padding: 0.35rem 0.7rem; font-size: 0.78rem; border: 1px solid var(--border-color);" title="Abrir / Editar llamada">
                                            <i class="fas fa-edit"></i> Editar
                                        </a>
                                        <?php if (!$is_comercial_only_tab || $ll['usuario_id'] == $_SESSION['user_id']): ?>
                                        <form method="POST" style="display: inline;" onsubmit="return confirm('¿Seguro que deseas eliminar esta llamada?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                            <input type="hidden" name="action" value="delete_llamada_alumno">
                                            <input type="hidden" name="llamada_id" value="<?= (int)$ll['id'] ?>">
                                            <button type="submit" style="background: rgba(239,68,68,0.1); color: #dc2626; border: 1px solid rgba(239,68,68,0.2); padding: 0.35rem 0.6rem; border-radius: 8px; font-size: 0.78rem; cursor: pointer; margin-left: 4px;" title="Eliminar llamada">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<!-- Modal Editar Documento -->
<div id="modalEditarDoc" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.55); backdrop-filter:blur(4px); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:16px; padding:2rem; width:92%; max-width:480px; box-shadow:0 25px 50px rgba(0,0,0,0.25); animation:slideInModal 0.2s ease;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.5rem;">
            <div>
                <h3 style="margin:0; font-size:1.1rem; font-weight:800; color:#1e293b;"><i class="fas fa-pen" style="color:#b45309; margin-right:0.5rem;"></i>Editar Documento</h3>
                <p id="modalEditarDocNombre" style="margin:0.25rem 0 0; font-size:0.78rem; color:#64748b;"></p>
            </div>
            <button onclick="cerrarEditarDoc()" style="background:none; border:none; cursor:pointer; color:#94a3b8; font-size:1.3rem; padding:4px; line-height:1;"><i class="fas fa-times"></i></button>
        </div>
        <form action="editar_documento.php" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="alumno_id" value="<?= $id ?>">
            <input type="hidden" name="doc_id" id="editar_doc_id">

            <div style="margin-bottom:1.1rem;">
                <label style="display:block; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#475569; margin-bottom:0.4rem; letter-spacing:0.5px;">Nombre del Archivo</label>
                <input type="text" name="nombre_archivo" id="editar_nombre_archivo" class="form-control-edit" required>
            </div>

            <div style="margin-bottom:1.1rem;">
                <label style="display:block; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#475569; margin-bottom:0.4rem; letter-spacing:0.5px;">Tipo de Documento</label>
                <select name="tipo_documento" id="editar_tipo_documento" class="form-control-edit">
                    <option value="General">General / Otro</option>
                    <option value="DNI">DNI / NIE</option>
                    <option value="Contrato">Contrato de Trabajo</option>
                    <option value="Cabecera_Nomina">Cabecera de Nómina</option>
                    <option value="Recibo_Autonomo">Recibo de Autónomo</option>
                    <option value="Vida_Laboral">Vida Laboral</option>
                    <option value="Anexo1">Anexo 1</option>
                    <option value="Diploma">Diploma / Certificado</option>
                </select>
            </div>

            <div style="margin-bottom:1.1rem;">
                <label style="display:block; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#475569; margin-bottom:0.4rem; letter-spacing:0.5px;">Clasificación / Destino</label>
                <select name="accion_id" id="editar_accion_id" class="form-control-edit">
                    <option value="0">📁 General / Común</option>
                    <?php if (!empty($acciones_inscrito)): ?>
                        <optgroup label="Cursos / Acciones Formativas">
                            <?php foreach ($acciones_inscrito as $acc): ?>
                                <option value="<?= $acc['accion_id'] ?>">
                                    🎓 [<?= htmlspecialchars($acc['curso_codigo']) ?>] <?= htmlspecialchars($acc['curso_titulo']) ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
            </div>

            <div style="margin-bottom:1.5rem;">
                <label style="display:block; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#475569; margin-bottom:0.4rem; letter-spacing:0.5px;">Reemplazar Archivo (Opcional)</label>
                <input type="file" name="nuevo_archivo" class="form-control-edit" style="padding-top:6px; height:auto; background:#f8fafc;" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx">
                <small style="color:#64748b; font-size:0.72rem;">Déjalo vacío para conservar el archivo actual.</small>
            </div>

            <div style="display:flex; gap:0.75rem;">
                <button type="button" onclick="cerrarEditarDoc()" style="flex:1; padding:0.7rem; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc; color:#64748b; font-weight:600; cursor:pointer; font-size:0.875rem;">Cancelar</button>
                <button type="submit" style="flex:1; padding:0.7rem; border:none; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#d97706); color:#fff; font-weight:700; cursor:pointer; font-size:0.875rem; display:flex; align-items:center; justify-content:center; gap:0.5rem;"><i class="fas fa-save"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>
<style>
    @keyframes slideInModal { from { transform:translateY(-20px); opacity:0; } to { transform:translateY(0); opacity:1; } }
</style>
<?php if (isset($_GET['edit_success'])): ?>
<div id="notifEditOk" style="position:fixed; bottom:1.5rem; right:1.5rem; z-index:10000; background:#166534; color:#fff; padding:0.85rem 1.25rem; border-radius:10px; font-weight:700; font-size:0.875rem; display:flex; align-items:center; gap:0.6rem; box-shadow:0 8px 24px rgba(0,0,0,0.18); animation:slideInModal 0.3s ease;"><i class="fas fa-check-circle"></i> Documento actualizado correctamente.</div>
<script>setTimeout(()=>{const n=document.getElementById('notifEditOk'); if(n)n.remove();}, 3500);</script>
<?php endif; ?>
<?php if (isset($_GET['delete_success'])): ?>
<div id="notifDelOk" style="position:fixed; bottom:1.5rem; right:1.5rem; z-index:10000; background:#166534; color:#fff; padding:0.85rem 1.25rem; border-radius:10px; font-weight:700; font-size:0.875rem; display:flex; align-items:center; gap:0.6rem; box-shadow:0 8px 24px rgba(0,0,0,0.18); animation:slideInModal 0.3s ease;"><i class="fas fa-trash-alt"></i> Documento eliminado correctamente.</div>
<script>setTimeout(()=>{const n=document.getElementById('notifDelOk'); if(n)n.remove();}, 3500);</script>
<?php endif; ?>
<?php if (isset($_GET['edit_error']) && $_GET['edit_error'] === 'dup'): ?>
<div id="notifEditErr" style="position:fixed; bottom:1.5rem; right:1.5rem; z-index:10000; background:#991b1b; color:#fff; padding:0.85rem 1.25rem; border-radius:10px; font-weight:700; font-size:0.875rem; display:flex; align-items:center; gap:0.6rem; box-shadow:0 8px 24px rgba(0,0,0,0.18); animation:slideInModal 0.3s ease;"><i class="fas fa-exclamation-triangle"></i> Ya existe otro documento de ese tipo en ese destino.</div>
<script>setTimeout(()=>{const n=document.getElementById('notifEditErr'); if(n)n.remove();}, 5000);</script>
<?php endif; ?>

<script>
    const editForm = document.getElementById('editForm');
    if (editForm) {
        editForm.addEventListener('submit', function() {
            const viaEl = document.querySelector('[name="tipo_via"]');
            const nombreEl = document.querySelector('[name="nombre_via"]');
            const numEl = document.querySelector('[name="num_domicilio"]');
            
            const via = viaEl ? viaEl.value : '';
            const nombre = nombreEl ? nombreEl.value : '';
            const num = numEl ? numEl.value : '';
            
            const domFullEl = document.getElementById('domicilio_full');
            if (domFullEl) {
                domFullEl.value = (via + ' ' + nombre + ', ' + num).trim();
            }
        });
    }

    function previewImage(input) {
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('avatar-preview').innerHTML = '<img src="' + e.target.result + '" alt="Foto Alumno" style="width: 100%; height: 100%; object-fit: cover;">';
            }
            reader.readAsDataURL(input.files[0]);
        }
    }

    function abrirEditarDoc(docId, nombre, tipoDoc, accionId) {
        document.getElementById('editar_doc_id').value = docId;
        document.getElementById('modalEditarDocNombre').textContent = nombre;
        const inpNombre = document.getElementById('editar_nombre_archivo');
        if (inpNombre) inpNombre.value = nombre;
        const selTipo = document.getElementById('editar_tipo_documento');
        const selAccion = document.getElementById('editar_accion_id');
        // Seleccionar tipo
        for (let opt of selTipo.options) { opt.selected = (opt.value === tipoDoc); }
        // Seleccionar accion
        const accionVal = accionId ? String(accionId) : '0';
        for (let opt of selAccion.options) { opt.selected = (opt.value === accionVal); }
        const modal = document.getElementById('modalEditarDoc');
        modal.style.display = 'flex';
    }

    function cerrarEditarDoc() {
        document.getElementById('modalEditarDoc').style.display = 'none';
    }

    document.getElementById('modalEditarDoc').addEventListener('click', function(e) {
        if (e.target === this) cerrarEditarDoc();
    });

    function syncFotoMoodle(id, type = 'alumno') {
        const btn = document.getElementById('btnSyncFotoMoodleAlumno') || document.getElementById('btnSyncFotoMoodle');
        const originalHtml = btn ? btn.innerHTML : 'Actualizar foto de perfil en Moodle';
        if (btn) {
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sincronizando foto en Moodle...';
            btn.disabled = true;
        }

        fetch(`api/sync_user_photo_moodle.php?id=${id}&type=${type}`)
            .then(res => res.json())
            .then(data => {
                if (btn) {
                    btn.innerHTML = originalHtml;
                    btn.disabled = false;
                }
                if (data.success) {
                    alert(`✅ ¡Éxito!\n\n${data.message}`);
                } else {
                    alert(`❌ Error:\n\n${data.error || 'Error desconocido al sincronizar la foto.'}`);
                }
            })
            .catch(err => {
                if (btn) {
                    btn.innerHTML = originalHtml;
                    btn.disabled = false;
                }
                alert(`❌ Error de comunicación con el servidor:\n\n${err.message}`);
            });
    }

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
