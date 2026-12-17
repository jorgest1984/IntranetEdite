<?php
// ficha_trabajador.php - Perfil Profesional del Personal (Usuarios)
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!has_permission([ROLE_ADMIN])) {
    header("Location: dashboard.php");
    exit();
}

$id = $_GET['id'] ?? null;
if (!$id) {
    header("Location: usuarios.php");
    exit();
}

// Cargar datos del usuario/trabajador
$stmt = $pdo->prepare("SELECT * FROM usuarios WHERE id = ?");
$stmt->execute([$id]);
$trabajador = $stmt->fetch();

if (!$trabajador) {
    die("Trabajador no encontrado.");
}

$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$centros_list = $pdo->query("SELECT id, nombre FROM centros ORDER BY nombre ASC")->fetchAll();

try {
    $checkColFoto = $pdo->query("SHOW COLUMNS FROM `usuarios` LIKE 'foto'")->fetch();
    if (!$checkColFoto) {
        $pdo->exec("ALTER TABLE `usuarios` ADD COLUMN `foto` VARCHAR(255) DEFAULT NULL");
    }
} catch (Exception $e) {}


// Cargar detalles de profesorado (vínculo a usuario)
$stmtProf = $pdo->prepare("SELECT * FROM profesorado_detalles WHERE usuario_id = ?");
$stmtProf->execute([$id]);
$prof = $stmtProf->fetch();

if (!$prof) {
    // Si no existe, insertar un registro vacío para este usuario para poder actualizarlo
    $stmtInsertProf = $pdo->prepare("INSERT INTO profesorado_detalles (usuario_id) VALUES (?)");
    $stmtInsertProf->execute([$id]);
    
    // Volver a consultar
    $stmtProf->execute([$id]);
    $prof = $stmtProf->fetch() ?: [];
}

// Verificar y añadir columnas para comerciales de forma dinámica
$columns_to_check = [
    'fijo' => "DECIMAL(10,2) DEFAULT 0.00",
    'comision_tramo_1' => "DECIMAL(10,2) DEFAULT 0.00",
    'alumnos_fijo' => "INT DEFAULT 0",
    'fecha_fijo' => "DATE NULL",
    'comision_tramo_2' => "DECIMAL(10,2) DEFAULT 0.00",
    'tope_tramo_2' => "DECIMAL(10,2) DEFAULT 0.00",
    'comision_presenciales' => "DECIMAL(10,2) DEFAULT 0.00",
    'comision_tramo_3' => "DECIMAL(10,2) DEFAULT 0.00",
    'tope_tramo_3' => "DECIMAL(10,2) DEFAULT 0.00"
];
try {
    $stmtCols = $pdo->query("SHOW COLUMNS FROM profesorado_detalles");
    $existingCols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);
    $needs_reload = false;
    foreach ($columns_to_check as $name => $definition) {
        if (!in_array($name, $existingCols)) {
            $pdo->exec("ALTER TABLE profesorado_detalles ADD COLUMN `$name` $definition");
            $needs_reload = true;
        }
    }
    if ($needs_reload) {
        // Volver a consultar para obtener las nuevas columnas en $prof
        $stmtProf->execute([$id]);
        $prof = $stmtProf->fetch() ?: [];
    }
} catch (Exception $colEx) {}

$active_tab = $_GET['tab'] ?? 'personales';
$error = $_GET['error'] ?? null;

// Acciones CV: Definición
$cv_actions = [
    'add_formacion' => ['table' => 'prof_formacion', 'fields' => ['denominacion', 'organismo', 'centro', 'desde', 'hasta', 'horas', 'tipo_formacion']],
    'edit_formacion' => ['table' => 'prof_formacion', 'fields' => ['denominacion', 'organismo', 'centro', 'desde', 'hasta', 'horas', 'tipo_formacion'], 'id_field' => 'id'],
    'add_experiencia' => ['table' => 'prof_experiencia', 'fields' => ['empresa', 'desde', 'hasta', 'cargo', 'tareas']],
    'edit_experiencia' => ['table' => 'prof_experiencia', 'fields' => ['empresa', 'desde', 'hasta', 'cargo', 'tareas'], 'id_field' => 'id'],
    'add_idioma' => ['table' => 'prof_idiomas', 'fields' => ['idioma', 'nivel_hablado', 'nivel_oral', 'nivel_escrito', 'nivel_leido']],
    'edit_idioma' => ['table' => 'prof_idiomas', 'fields' => ['idioma', 'nivel_hablado', 'nivel_oral', 'nivel_escrito', 'nivel_leido'], 'id_field' => 'id'],
    'add_informatica' => ['table' => 'prof_informatica', 'fields' => ['programa', 'dominio']],
    'edit_informatica' => ['table' => 'prof_informatica', 'fields' => ['programa', 'dominio'], 'id_field' => 'id'],
    'add_asistencia' => ['table' => 'prof_asistencia', 'fields' => ['fecha_desde', 'fecha_hasta', 'tipo', 'causa', 'duracion_dias', 'duracion_horas', 'observaciones']],
    'edit_asistencia' => ['table' => 'prof_asistencia', 'fields' => ['fecha_desde', 'fecha_hasta', 'tipo', 'causa', 'duracion_dias', 'duracion_horas', 'observaciones'], 'id_field' => 'id']
];

// PROCESAR POST
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // Protección estricta: nadie puede modificar NADA de la cuenta del administrador principal (id=1 / admin)
    if (is_protected_superadmin_target($id, $pdo)) {
        audit_log($pdo, 'INTENTO_BLOQUEADO_ADMIN', 'usuarios', $id, null, [
            'origen' => 'ficha_trabajador.php',
            'action' => $action
        ]);
        header("Location: ficha_trabajador.php?id=$id&tab=" . urlencode($active_tab) . "&error=" . urlencode("Acceso denegado: nadie puede modificar ningún dato del administrador principal."));
        exit();
    }

    try {
        if (isset($cv_actions[$action])) {
            $table = $cv_actions[$action]['table'];
            $fields = $cv_actions[$action]['fields'];
            $params = [];
            
            if (strpos($action, 'add_') === 0) {
                // INSERTAR
                $fields[] = 'profesor_id';
                $fields_str = implode(', ', $fields);
                $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                $sql = "INSERT INTO $table ($fields_str) VALUES ($placeholders)";
                foreach ($cv_actions[$action]['fields'] as $f) $params[] = $_POST[$f] ?? null;
                $params[] = $id;
            } else {
                // EDITAR
                $set_part = implode(' = ?, ', $fields) . ' = ?';
                $sql = "UPDATE $table SET $set_part WHERE id = ? AND profesor_id = ?";
                foreach ($fields as $f) $params[] = $_POST[$f] ?? null;
                $params[] = $_POST['entry_id']; // El ID del registro a editar
                $params[] = $id; // Seguridad: validar que pertenece al profesor
            }
            
            $st = $pdo->prepare($sql);
            $st->execute($params);
            header("Location: ficha_trabajador.php?id=$id&tab=cv&success=1");
            exit;
        }

        if ($action == 'update_perfiles_dept') {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM usuario_departamentos WHERE usuario_id = ?")->execute([$id]);
            if (isset($_POST['depts']) && is_array($_POST['depts'])) {
                $stD = $pdo->prepare("INSERT INTO usuario_departamentos (usuario_id, departamento) VALUES (?, ?)");
                foreach($_POST['depts'] as $d) $stD->execute([$id, $d]);
            }
            $pdo->prepare("DELETE FROM usuario_perfiles WHERE usuario_id = ?")->execute([$id]);
            if (isset($_POST['perfiles']) && is_array($_POST['perfiles'])) {
                $stP = $pdo->prepare("INSERT INTO usuario_perfiles (usuario_id, perfil) VALUES (?, ?)");
                foreach($_POST['perfiles'] as $p) $stP->execute([$id, $p]);
            }
            $pdo->commit();
            header("Location: ficha_trabajador.php?id=$id&tab=perfil&success=1");
            exit();
        }

        if ($action == 'import_moodle_photo') {
            require_once 'includes/moodle_api.php';
            try {
                $moodle = new MoodleAPI($pdo);
                $muid = $trabajador['moodle_user_id'] ?? null;
                if (!$muid && !empty($trabajador['email'])) {
                    $mResult = $moodle->getUsersByField('email', [$trabajador['email']]);
                    if (!empty($mResult['users'][0]['id'])) {
                        $muid = $mResult['users'][0]['id'];
                        $pdo->prepare("UPDATE usuarios SET moodle_user_id = ? WHERE id = ?")->execute([$muid, $id]);
                    }
                }
                if ($muid) {
                    $newFoto = $moodle->syncUserPictureFromMoodle($id, $muid);
                    if ($newFoto) {
                        header("Location: ficha_trabajador.php?id=$id&tab=" . ($active_tab ?? 'personales') . "&success=" . urlencode("Foto de perfil descargada e importada correctamente desde Moodle."));
                        exit();
                    } else {
                        header("Location: ficha_trabajador.php?id=$id&tab=" . ($active_tab ?? 'personales') . "&error=" . urlencode("No se encontró una foto de perfil personalizada en Moodle para este usuario."));
                        exit();
                    }
                } else {
                    header("Location: ficha_trabajador.php?id=$id&tab=" . ($active_tab ?? 'personales') . "&error=" . urlencode("El usuario no está vinculado a Moodle. Sincroniza primero la cuenta con Moodle."));
                    exit();
                }
            } catch (Exception $e) {
                header("Location: ficha_trabajador.php?id=$id&tab=" . ($active_tab ?? 'personales') . "&error=" . urlencode("Error al importar foto de Moodle: " . $e->getMessage()));
                exit();
            }
        }

        if ($action == 'update_observaciones_cv') {
            $obs = $_POST['observaciones_personales'] ?? '';
            $stmtObs = $pdo->prepare("UPDATE profesorado_detalles SET observaciones_personales = ? WHERE usuario_id = ?");
            $stmtObs->execute([$obs, $id]);
            header("Location: ficha_trabajador.php?id=$id&tab=" . ($_GET['tab'] ?? 'cv') . "&success=1");
            exit();
        }

        if ($action == 'update_personales') {
            $centro_id = !empty($_POST['centro_id']) ? intval($_POST['centro_id']) : null;
            $centro_nombre = null;
            if ($centro_id) {
                $stC = $pdo->prepare("SELECT nombre FROM centros WHERE id = ?");
                $stC->execute([$centro_id]);
                $centro_nombre = $stC->fetchColumn() ?: null;
            }

            // Procesar subida de foto de perfil
            $foto_path = $trabajador['foto'] ?? null;
            if (isset($_FILES['foto']) && $_FILES['foto']['error'] === UPLOAD_ERR_OK) {
                $allowed = ['jpg', 'jpeg', 'png', 'webp'];
                $file_ext = strtolower(pathinfo($_FILES['foto']['name'], PATHINFO_EXTENSION));
                if (in_array($file_ext, $allowed)) {
                    $upload_dir = 'uploads/usuarios/' . $id . '/';
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0777, true);
                    }
                    // Borrar foto anterior si existe
                    if (!empty($trabajador['foto']) && file_exists(__DIR__ . '/' . $trabajador['foto'])) {
                        @unlink(__DIR__ . '/' . $trabajador['foto']);
                    }
                    $new_avatar_path = $upload_dir . 'avatar_' . time() . '.' . $file_ext;
                    if (move_uploaded_file($_FILES['foto']['tmp_name'], __DIR__ . '/' . $new_avatar_path)) {
                        $foto_path = $new_avatar_path;
                        $pdo->prepare("UPDATE usuarios SET foto = ? WHERE id = ?")->execute([$new_avatar_path, $id]);
                        $trabajador['foto'] = $new_avatar_path;
                        
                        // Sincronizar foto inmediatamente con Moodle
                        try {
                            require_once 'includes/moodle_api.php';
                            $moodle = new MoodleAPI($pdo);
                            if ($moodle->isConfigured()) {
                                $muid = $trabajador['moodle_user_id'] ?? null;
                                if (!$muid && !empty($trabajador['email'])) {
                                    $mResult = $moodle->getUsersByField('email', [$trabajador['email']]);
                                    if (!empty($mResult) && isset($mResult['users'][0])) {
                                        $muid = $mResult['users'][0]['id'];
                                    }
                                }
                                if ($muid) {
                                    $moodle->updateUserPicture($muid, __DIR__ . '/' . $new_avatar_path);
                                }
                            }
                        } catch (Exception $mEx) {
                            // Silencioso para no bloquear el guardado
                        }
                    }
                }
            }

            // Actualizar tabla usuarios (datos básicos y email)
            $new_email = trim($_POST['email'] ?? '');
            if (!empty($new_email)) {
                if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
                    header("Location: ficha_trabajador.php?id=$id&tab=personales&error=" . urlencode("El formato del e-mail no es válido."));
                    exit();
                }

                // Verificar si el email pertenece a otro usuario
                $stmtCheckEmail = $pdo->prepare("SELECT id FROM usuarios WHERE email = ? AND id != ?");
                $stmtCheckEmail->execute([$new_email, $id]);
                if ($stmtCheckEmail->fetch()) {
                    header("Location: ficha_trabajador.php?id=$id&tab=personales&error=" . urlencode("El e-mail '$new_email' ya pertenece a otro usuario."));
                    exit();
                }

                $old_email = $trabajador['email'] ?? '';

                $stmt = $pdo->prepare("UPDATE usuarios SET nombre = ?, apellidos = ?, centro_id = ?, email = ? WHERE id = ?");
                $apellidos_full = trim(($_POST['apellido1'] ?? '') . ' ' . ($_POST['apellido2'] ?? ''));
                $stmt->execute([$_POST['nombre'] ?? '', $apellidos_full, $centro_id, $new_email, $id]);

                // Actualizar en Moodle si aplica y el email cambió
                if (!empty($trabajador['moodle_user_id']) && $old_email !== $new_email) {
                    try {
                        require_once 'includes/moodle_api.php';
                        $moodle = new MoodleAPI($pdo);
                        if ($moodle->isConfigured()) {
                            $moodle->updateUser($trabajador['moodle_user_id'], ['email' => $new_email]);
                            audit_log($pdo, 'USUARIO_EMAIL_MOODLE_UPDATED', 'usuarios', $id, null, ['old_email' => $old_email, 'new_email' => $new_email, 'moodle_user_id' => $trabajador['moodle_user_id']]);
                        }
                    } catch (Exception $mEx) {
                        error_log("Error al actualizar email en Moodle: " . $mEx->getMessage());
                    }
                }
            } else {
                $stmt = $pdo->prepare("UPDATE usuarios SET nombre = ?, apellidos = ?, centro_id = ? WHERE id = ?");
                $apellidos_full = trim(($_POST['apellido1'] ?? '') . ' ' . ($_POST['apellido2'] ?? ''));
                $stmt->execute([$_POST['nombre'] ?? '', $apellidos_full, $centro_id, $id]);
            }

            // Normalizar fechas para evitar SQLSTATE[22007] (ej. si llega '2027' o 'DD/MM/YYYY')
            $normalizeDate = function($val, $yearAsEndOfYear = false) {
                $val = trim((string)($val ?? ''));
                if ($val === '') return null;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    $p = explode('-', $val);
                    return checkdate((int)$p[1], (int)$p[2], (int)$p[0]) ? $val : null;
                }
                if (preg_match('/^(\d{2})[\/\-](\d{2})[\/\-](\d{4})$/', $val, $m)) {
                    return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? ($m[3] . '-' . $m[2] . '-' . $m[1]) : null;
                }
                if ($yearAsEndOfYear && preg_match('/^\d{4}$/', $val)) {
                    return $val . '-12-31';
                }
                return null;
            };

            $fecha_nacimiento_clean = $normalizeDate($_POST['fecha_nacimiento'] ?? null, false);
            $activo_hasta_clean = $normalizeDate($_POST['activo_hasta'] ?? null, true);

            // Actualizar tabla profesorado_detalles (datos extendidos)
            $obs = $_POST['observaciones_personales'] ?? '';
            $stmtDet = $pdo->prepare("UPDATE profesorado_detalles SET 
                dni = ?, 
                telefono = ?, 
                telefono_empresa = ?,
                email2 = ?,
                skype = ?,
                sexo = ?,
                fecha_nacimiento = ?, 
                nombre_via = ?, 
                cp_trabajador = ?, 
                localidad_trabajador = ?, 
                provincia_trabajador = ?,
                apellido1 = ?,
                apellido2 = ?,
                num_ss = ?,
                cuenta_bancaria = ?,
                activo_hasta = ?,
                nuestro = ?,
                centro = ?,
                observaciones_personales = ? 
                WHERE usuario_id = ?");
            
            $stmtDet->execute([
                $_POST['dni'] ?? null, 
                $_POST['telefono'] ?? null, 
                $_POST['telefono_empresa'] ?? null,
                $_POST['email2'] ?? null,
                $_POST['skype'] ?? null,
                $_POST['sexo'] ?? null,
                $fecha_nacimiento_clean, 
                $_POST['nombre_via'] ?? null, 
                $_POST['cp_trabajador'] ?? null, 
                $_POST['localidad_trabajador'] ?? null, 
                $_POST['provincia_trabajador'] ?? null,
                $_POST['apellido1'] ?? null,
                $_POST['apellido2'] ?? null,
                $_POST['num_ss'] ?? null,
                $_POST['cuenta_bancaria'] ?? null,
                $activo_hasta_clean,
                (($_POST['nuestro'] ?? '') == 'SI' ? 1 : 0),
                $centro_nombre,
                $obs, 
                $id
            ]);
            audit_log($pdo, 'TRABAJADOR_PERSONALES_ACTUALIZADO', 'usuarios', $id, [
                'nombre' => $trabajador['nombre'] ?? '',
                'apellidos' => $trabajador['apellidos'] ?? '',
                'email' => $trabajador['email'] ?? '',
                'dni' => $prof['dni'] ?? '',
                'telefono' => $prof['telefono'] ?? ''
            ], [
                'nombre' => $_POST['nombre'] ?? '',
                'apellidos' => $apellidos_full ?? '',
                'email' => trim($_POST['email'] ?? ($trabajador['email'] ?? '')),
                'dni' => $_POST['dni'] ?? '',
                'telefono' => $_POST['telefono'] ?? '',
                'activo_hasta' => $activo_hasta_clean
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=" . ($_GET['tab'] ?? 'personales') . "&success=1");
            exit();
        }

        if ($action == 'update_comerciales') {
            $fijo = $_POST['fijo'] !== '' ? (float)$_POST['fijo'] : 0.00;
            $comision_tramo_1 = $_POST['comision_tramo_1'] !== '' ? (float)$_POST['comision_tramo_1'] : 0.00;
            $alumnos_fijo = $_POST['alumnos_fijo'] !== '' ? (int)$_POST['alumnos_fijo'] : 0;
            $fecha_fijo = $_POST['fecha_fijo'] !== '' ? $_POST['fecha_fijo'] : null;
            $comision_tramo_2 = $_POST['comision_tramo_2'] !== '' ? (float)$_POST['comision_tramo_2'] : 0.00;
            $tope_tramo_2 = $_POST['tope_tramo_2'] !== '' ? (float)$_POST['tope_tramo_2'] : 0.00;
            $comision_presenciales = $_POST['comision_presenciales'] !== '' ? (float)$_POST['comision_presenciales'] : 0.00;
            $comision_tramo_3 = $_POST['comision_tramo_3'] !== '' ? (float)$_POST['comision_tramo_3'] : 0.00;
            $tope_tramo_3 = $_POST['tope_tramo_3'] !== '' ? (float)$_POST['tope_tramo_3'] : 0.00;

            $stmtDet = $pdo->prepare("UPDATE profesorado_detalles SET 
                fijo = ?, 
                comision_tramo_1 = ?, 
                alumnos_fijo = ?, 
                fecha_fijo = ?, 
                comision_tramo_2 = ?, 
                tope_tramo_2 = ?, 
                comision_presenciales = ?, 
                comision_tramo_3 = ?, 
                tope_tramo_3 = ?
                WHERE usuario_id = ?");
            
            $stmtDet->execute([
                $fijo, 
                $comision_tramo_1, 
                $alumnos_fijo, 
                $fecha_fijo, 
                $comision_tramo_2, 
                $tope_tramo_2, 
                $comision_presenciales, 
                $comision_tramo_3, 
                $tope_tramo_3, 
                $id
            ]);
            
            header("Location: ficha_trabajador.php?id=$id&tab=comerciales&success=1");
            exit();
        }

        if ($action == 'update_cuenta') {
            $username = trim($_POST['username']);
            $password = $_POST['password'];
            $codigo_profesor = $_POST['codigo_profesor'] ?? '0';
            $centro = $_POST['centro'] ?? '';
            $centro_id = !empty($_POST['centro_id']) ? intval($_POST['centro_id']) : null;
            $rol_id = intval($_POST['rol_id'] ?? 1);
            $nivel_acceso = intval($_POST['nivel_acceso'] ?? 1);
            $acceso_multicentro = isset($_POST['acceso_multicentro']) ? 1 : 0;
            $activo = isset($_POST['activo']) ? 1 : 0;
            $fuentes_grandes = isset($_POST['fuentes_grandes']) ? 1 : 0;
            $comercial = isset($_POST['comercial']) ? 1 : 0;
            $mensajeria_interna = isset($_POST['mensajeria_interna']) ? 1 : 0;

            $params = [$username, $codigo_profesor, $centro, $centro_id, $rol_id, $nivel_acceso, $acceso_multicentro, $activo, $fuentes_grandes, $comercial, $mensajeria_interna];
            $sql = "UPDATE usuarios SET username = ?, codigo_profesor = ?, centro = ?, centro_id = ?, rol_id = ?, nivel_acceso = ?, acceso_multicentro = ?, activo = ?, fuentes_grandes = ?, comercial = ?, mensajeria_interna = ?";
            
            if (!empty($password)) {
                $sql .= ", password_hash = ?";
                $params[] = password_hash($password, PASSWORD_BCRYPT);
            }
            
            $sql .= " WHERE id = ?";
            $params[] = $id;
            
            $pdo->prepare($sql)->execute($params);
            audit_log($pdo, 'TRABAJADOR_CUENTA_ACTUALIZADA', 'usuarios', $id, [
                'username' => $trabajador['username'] ?? '',
                'rol_id' => $trabajador['rol_id'] ?? null,
                'activo' => $trabajador['activo'] ?? null
            ], [
                'username' => $username,
                'rol_id' => $rol_id,
                'activo' => $activo,
                'password_changed' => !empty($password)
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=cuenta&success=1");
            exit();
        }

        if ($action == 'update_asistencia_resumen') {
            $stmt = $pdo->prepare("UPDATE profesorado_detalles SET horario_general = ?, obs_asistencia = ?, vac_dias_pendientes = ? WHERE usuario_id = ?");
            $stmt->execute([
                $_POST['horario_general'] ?? '',
                $_POST['obs_asistencia'] ?? '',
                $_POST['vac_dias_pendientes'] ?: 0,
                $id
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=asistencia&success=1");
            exit();
        }

        if ($action == 'add_tarea') {
            $stmt = $pdo->prepare("INSERT INTO prof_tareas (profesor_id, expediente_id, num_accion, anio, mes_1, mes_2, mes_3, mes_4, mes_5, mes_6, mes_7, mes_8, mes_9, mes_10, mes_11, mes_12, horas_imparticion, horas_tutorizacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $id, $_POST['expediente'], $_POST['num_accion'], $_POST['anio'],
                $_POST['mes_1'] ?: 0, $_POST['mes_2'] ?: 0, $_POST['mes_3'] ?: 0, $_POST['mes_4'] ?: 0, $_POST['mes_5'] ?: 0, $_POST['mes_6'] ?: 0,
                $_POST['mes_7'] ?: 0, $_POST['mes_8'] ?: 0, $_POST['mes_9'] ?: 0, $_POST['mes_10'] ?: 0, $_POST['mes_11'] ?: 0, $_POST['mes_12'] ?: 0,
                $_POST['horas_impartidas'] ?: 0, $_POST['horas_tutorizadas'] ?: 0
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=tareas&success=1");
            exit();
        }

        if ($action == 'edit_tarea') {
            $stmt = $pdo->prepare("UPDATE prof_tareas SET expediente_id = ?, num_accion = ?, anio = ?, mes_1 = ?, mes_2 = ?, mes_3 = ?, mes_4 = ?, mes_5 = ?, mes_6 = ?, mes_7 = ?, mes_8 = ?, mes_9 = ?, mes_10 = ?, mes_11 = ?, mes_12 = ?, horas_imparticion = ?, horas_tutorizacion = ? WHERE id = ? AND profesor_id = ?");
            $stmt->execute([
                $_POST['expediente'], $_POST['num_accion'], $_POST['anio'],
                $_POST['mes_1'] ?: 0, $_POST['mes_2'] ?: 0, $_POST['mes_3'] ?: 0, $_POST['mes_4'] ?: 0, $_POST['mes_5'] ?: 0, $_POST['mes_6'] ?: 0,
                $_POST['mes_7'] ?: 0, $_POST['mes_8'] ?: 0, $_POST['mes_9'] ?: 0, $_POST['mes_10'] ?: 0, $_POST['mes_11'] ?: 0, $_POST['mes_12'] ?: 0,
                $_POST['horas_impartidas'] ?: 0, $_POST['horas_tutorizadas'] ?: 0,
                $_POST['entry_id'], $id
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=tareas&success=1");
            exit();
        }
        if ($action == 'add_formacion') {
            $stmt = $pdo->prepare("INSERT INTO prof_formacion (profesor_id, usuario_id, denominacion, organismo, centro, desde, hasta, horas, tipo_formacion, calificacion, valoracion_usuario, observaciones) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $id, $id,
                $_POST['denominacion'] ?? $_POST['accion_formativa'] ?? '',
                $_POST['organismo'] ?? '',
                $_POST['centro'] ?? '',
                $_POST['desde'] ?? $_POST['fecha_desde'] ?? null,
                $_POST['hasta'] ?? $_POST['fecha_hasta'] ?? null,
                $_POST['horas'] ?? 0,
                $_POST['tipo_formacion'] ?? '',
                $_POST['calificacion'] ?? '',
                $_POST['valoracion_usuario'] ?? '',
                $_POST['observaciones'] ?? ''
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=formacion&success=1");
            exit();
        }

        if ($action == 'edit_formacion') {
            $stmt = $pdo->prepare("UPDATE prof_formacion SET denominacion = ?, organismo = ?, centro = ?, desde = ?, hasta = ?, horas = ?, tipo_formacion = ?, calificacion = ?, valoracion_usuario = ?, observaciones = ? WHERE id = ? AND profesor_id = ?");
            $stmt->execute([
                $_POST['denominacion'] ?? $_POST['accion_formativa'] ?? '',
                $_POST['organismo'] ?? '',
                $_POST['centro'] ?? '',
                $_POST['desde'] ?? $_POST['fecha_desde'] ?? null,
                $_POST['hasta'] ?? $_POST['fecha_hasta'] ?? null,
                $_POST['horas'] ?? 0,
                $_POST['tipo_formacion'] ?? '',
                $_POST['calificacion'] ?? '',
                $_POST['valoracion_usuario'] ?? '',
                $_POST['observaciones'] ?? '',
                $_POST['entry_id'],
                $id
            ]);
            header("Location: ficha_trabajador.php?id=$id&tab=formacion&success=1");
            exit();
        }

        if ($action == 'update_profesorado') {
            $fields = ['titulacion', 'es_tutor', 'es_teleformador', 'es_presencial', 'hace_seguimiento', 'tope_alumnos_turno', 'aplicar_viernes', 'tramo1_de', 'tramo1_a', 'tramo1_v2_de', 'tramo1_v2_a', 'tramo2_de', 'tramo2_a', 'tramo2_v2_de', 'tramo2_v2_a'];
            $set_part = implode(' = ?, ', array_map(function($f) { return "`$f`"; }, $fields)) . ' = ?';
            $params = [];
            foreach ($fields as $f) {
                $val = $_POST[$f] ?? null;
                if (in_array($f, ['es_tutor', 'es_teleformador', 'es_presencial', 'hace_seguimiento', 'aplicar_viernes'])) $val = ($val == 'SI') ? 1 : 0;
                $params[] = ($val === '') ? null : $val;
            }
            $params[] = $id;
            $pdo->prepare("UPDATE profesorado_detalles SET $set_part WHERE usuario_id = ?")->execute($params);
            header("Location: ficha_trabajador.php?id=$id&tab=profesorado&success=1");
            exit();
        }
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        $error = "Error: " . $e->getMessage();
    }
}

// PROCESAR BORRADO CV (GET)
if (isset($_GET['del_tab']) && isset($_GET['del_id'])) {
    $tables_map = ['formacion' => 'prof_formacion', 'experiencia' => 'prof_experiencia', 'idioma' => 'prof_idiomas', 'informatica' => 'prof_informatica', 'asistencia' => 'prof_asistencia', 'documento' => 'profesorado_documentos', 'tareas' => 'prof_tareas'];
    if (isset($tables_map[$_GET['del_tab']])) {
        $stmt = $pdo->prepare("DELETE FROM {$tables_map[$_GET['del_tab']]} WHERE id = ? AND " . ($_GET['del_tab'] == 'documento' ? 'usuario_id' : 'profesor_id') . " = ?");
        $stmt->execute([$_GET['del_id'], $id]);
        header("Location: ficha_trabajador.php?id=$id&tab=" . $_GET['del_tab'] . "&deleted=1");
        exit;
    }
}

// CARGAR DATOS VISTA
$stmt_tutorias = $pdo->prepare("SELECT * FROM prof_tutorias WHERE profesor_id = ? ORDER BY anio DESC");
$stmt_tutorias->execute([$id]);
$tutorias = $stmt_tutorias->fetchAll();

$stmt_formacion = $pdo->prepare("SELECT * FROM prof_formacion WHERE profesor_id = ? ORDER BY desde DESC");
$stmt_formacion->execute([$id]);
$formaciones = $stmt_formacion->fetchAll();

$stmt_exp_prof = $pdo->prepare("SELECT * FROM prof_experiencia WHERE profesor_id = ? ORDER BY desde DESC");
$stmt_exp_prof->execute([$id]);
$experiencias_prof = $stmt_exp_prof->fetchAll();

$stmt_idiomas = $pdo->prepare("SELECT * FROM prof_idiomas WHERE profesor_id = ?");
$stmt_idiomas->execute([$id]);
$idiomas = $stmt_idiomas->fetchAll();

$stmt_informatica = $pdo->prepare("SELECT * FROM prof_informatica WHERE profesor_id = ?");
$stmt_informatica->execute([$id]);
$informatica = $stmt_informatica->fetchAll();

$stmt_asist = $pdo->prepare("SELECT * FROM prof_asistencia WHERE profesor_id = ? ORDER BY fecha_desde DESC");
$stmt_asist->execute([$id]);
$asistencias = $stmt_asist->fetchAll();

$stmt_docs = $pdo->prepare("SELECT * FROM profesorado_documentos WHERE usuario_id = ? ORDER BY fecha_subida DESC");
$stmt_docs->execute([$id]);
$documentos = $stmt_docs->fetchAll();

$stmt_form = $pdo->prepare("SELECT * FROM prof_formacion WHERE profesor_id = ? ORDER BY desde DESC");
$stmt_form->execute([$id]);
$formaciones = $stmt_form->fetchAll();

// Cargar departamentos y perfiles (Mapeo manual para compatibilidad con DBBridge)
$stmt_curr_depts = $pdo->prepare("SELECT departamento FROM usuario_departamentos WHERE usuario_id = ?");
$stmt_curr_depts->execute([$id]);
$raw_depts = $stmt_curr_depts->fetchAll();
$current_depts = [];
foreach($raw_depts as $rd) $current_depts[] = is_array($rd) ? ($rd['departamento'] ?? '') : $rd;

$stmt_curr_perfiles = $pdo->prepare("SELECT perfil FROM usuario_perfiles WHERE usuario_id = ?");
$stmt_curr_perfiles->execute([$id]);
$raw_perfiles = $stmt_curr_perfiles->fetchAll();
$current_perfiles = [];
foreach($raw_perfiles as $rp) $current_perfiles[] = is_array($rp) ? ($rp['perfil'] ?? '') : $rp;

// Cargar tareas
$stmt_tareas = $pdo->prepare("SELECT * FROM prof_tareas WHERE profesor_id = ? ORDER BY anio DESC, expediente_id ASC");
$stmt_tareas->execute([$id]);
$tareas = $stmt_tareas->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Perfil Personal: <?= htmlspecialchars(($trabajador['nombre'] ?? '') . ' ' . ($trabajador['apellidos'] ?? '')) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .trabajador-header {
            background: white; padding: 1.5rem 2rem; border-radius: 12px; border: 1px solid var(--border-color);
            margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .tabs-header {
            display: flex; flex-wrap: wrap; background: #f8fafc; border: 1px solid var(--border-color); border-radius: 8px 8px 0 0;
        }
        .tab-btn {
            padding: 0.75rem 1.25rem; border: none; background: none; font-size: 0.8rem; font-weight: 500;
            color: #64748b; cursor: pointer; white-space: nowrap; border-right: 1px solid var(--border-color);
            border-bottom: 1px solid var(--border-color);
            transition: all 0.2s;
        }
        .tab-btn.active { background: white; color: #1e40af; font-weight: 700; box-shadow: inset 0 2px 0 #1e40af; border-bottom-color: white; }
        .tab-panel { background: white; padding: 2rem; border: 1px solid var(--border-color); border-top: none; border-radius: 0 0 8px 8px; }
        .form-premium-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1rem; }
        .form-group { display: flex; flex-direction: column; gap: 0.4rem; min-width: 0; }
        .form-group label { font-size: 0.75rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.025em; }
        .form-group input, .form-group select, .form-group textarea {
            padding: 0.6rem 0.75rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.9rem;
            color: #1e293b; background-color: #fff; transition: border-color 0.2s;
            width: 100%; min-width: 0; box-sizing: border-box;
        }
        .form-group input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); }
        .email-wrapper { display: flex; gap: 0.5rem; align-items: center; width: 100%; min-width: 0; }
        .email-wrapper input { flex: 1 1 auto; min-width: 0; width: 100%; }
        .btn-yellow-icon {
            background: #fef08a; border: 1px solid #facc15; padding: 0.5rem 0.9rem; border-radius: 8px; cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center; gap: 0.45rem; transition: all 0.2s;
            flex-shrink: 0; width: auto; min-width: 38px; min-height: 38px; box-sizing: border-box;
            white-space: nowrap; line-height: 1.2; text-decoration: none;
        }
        .email-wrapper .btn-yellow-icon { width: 38px; height: 38px; padding: 0.5rem; }
        .btn-yellow-icon:hover { background: #fde047; }
        .btn-yellow-icon svg { width: 16px; height: 16px; fill: #854d0e; }
        .radio-group-premium { display: flex; gap: 1.5rem; font-size: 0.85rem; color: #0f172a; padding: 0.5rem 0; }
        .radio-item { display: flex; align-items: center; gap: 0.4rem; cursor: pointer; font-weight: 500; }
        .radio-item input[type="radio"] { accent-color: #1e40af; cursor: pointer; }
        .observations-box { grid-column: span 12; margin-top: 1rem; display: flex; flex-direction: column; gap: 0.5rem; }
        .observations-box textarea { min-height: 80px; resize: vertical; }
        .btn-actualizar {
            background: #1e40af; color: white; border: none; padding: 0.75rem 2.5rem; border-radius: 6px;
            font-weight: 600; cursor: pointer; transition: all 0.2s; margin-top: 1.5rem;
        }
        .btn-actualizar:hover { background: #1e3a8a; transform: translateY(-1px); box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); }
        .alert { padding: 1rem; border-radius: 6px; margin-bottom: 1.5rem; font-size: 0.9rem; }
        .alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .table-premium { width: 100%; border-collapse: collapse; font-size: 0.85rem; margin-top: 1rem; }
        .table-premium th { text-align: left; background: #f8fafc; padding: 0.75rem 1rem; border-bottom: 2px solid #e2e8f0; color: #475569; font-weight: 600; }
        .table-premium td { padding: 0.75rem 1rem; border-bottom: 1px solid #f1f5f9; color: #1e293b; }
        /* MODAL STYLES (Copiados de usuarios.php para consistencia) */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(4px);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 2000;
            padding: 20px;
        }

        .modal-container {
            background: white;
            width: 100%;
            max-width: 500px;
            border-radius: 12px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
            overflow: hidden;
            animation: modalFadeIn 0.3s ease-out;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
        }

        @keyframes modalFadeIn {
            from { opacity: 0; transform: translateY(-20px) scale(0.95); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        .modal-header {
            padding: 20px 25px;
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .modal-header h2 {
            margin: 0;
            font-size: 1.1rem;
            font-weight: 800;
            text-transform: uppercase;
        }

        .modal-close {
            background: none;
            border: none;
            color: #64748b;
            cursor: pointer;
            padding: 5px;
            border-radius: 50%;
            transition: background 0.2s;
        }

        .modal-close:hover { background: #f1f5f9; color: #b91c1c; }

        .modal-body {
            padding: 25px;
            overflow-y: auto;
        }
        
        .btn-create-full {
            background: #1e3a8a;
            color: white;
            padding: 12px;
            border: none;
            border-radius: 6px;
            width: 100%;
            font-weight: 700;
            text-transform: uppercase;
            cursor: pointer;
            letter-spacing: 0.5px;
            transition: all 0.2s;
        }
        .btn-create-full:hover { background: #1e40af; transform: translateY(-1px); }

        /* Estilos específicos para el grid de formación (estilo tabla premium) */
        .formacion-table-grid {
            display: grid;
            grid-template-columns: 140px 1fr 120px 1fr 100px 120px;
            border: 1px solid #cbd5e1;
            background: white;
        }
        .formacion-table-grid > div {
            border: 1px solid #cbd5e1;
            padding: 12px 15px;
            display: flex;
            align-items: center;
        }
        .formacion-label {
            background: #fff;
            color: #1e3a8a;
            font-weight: 800;
            font-size: 0.85rem;
            justify-content: flex-end;
            text-align: right;
        }
        .formacion-input-cell {
            background: #f8fafc;
        }
        .formacion-input-cell input, .formacion-input-cell select {
            width: 100%;
            border: 1px solid #cbd5e1;
            padding: 8px;
            border-radius: 4px;
            background: #eef2f6;
            font-size: 0.9rem;
            color: #1e293b;
        }
        .formacion-input-cell input:focus {
            border-color: #1e3a8a;
            outline: none;
            background: #fff;
        }
        .formacion-radio-group {
            flex-direction: column;
            align-items: flex-start !important;
            gap: 10px;
        }
        .formacion-radio-item {
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            color: #1e3a8a;
            font-weight: 700;
            font-size: 0.85rem;
        }
        .formacion-radio-item input[type="radio"] {
            width: 18px;
            height: 18px;
            accent-color: #1e3a8a;
        }
        .formacion-bottom-row {
            grid-template-columns: 120px 1fr 120px 1fr 80px 100px;
        }

        .avatar-wrapper:hover .avatar-upload-overlay {
            opacity: 1 !important;
        }

        /* Layout for profile photo and fields */
        .worker-profile-layout {
            display: grid;
            grid-template-columns: 240px 1fr;
            gap: 2rem;
            align-items: start;
            margin-bottom: 1.5rem;
        }

        .avatar-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 2rem 1.25rem;
            text-align: center;
            display: flex;
            flex-direction: column;
            align-items: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            width: 100%;
            box-sizing: border-box;
        }

        /* ==========================================================================
           RESPONSIVE MOBILE STYLES (FICHA TRABAJADOR)
           ========================================================================== */
        @media (max-width: 1024px) {
            .main-content {
                padding: 4.5rem 1rem 1.5rem 1rem !important;
                max-width: 100vw !important;
                box-sizing: border-box !important;
                overflow-x: hidden !important;
            }

            .trabajador-header {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 1.25rem !important;
                padding: 1.25rem 1rem !important;
                margin-bottom: 1.25rem !important;
            }

            .trabajador-header > div:first-child {
                flex-direction: row !important;
                align-items: center !important;
                gap: 1rem !important;
            }

            .trabajador-header h1 {
                font-size: 1.35rem !important;
                word-break: break-word !important;
            }

            .trabajador-header p {
                font-size: 0.82rem !important;
                word-break: break-all !important;
            }

            .trabajador-header > div:last-child {
                flex-direction: column !important;
                align-items: stretch !important;
                width: 100% !important;
                gap: 8px !important;
            }

            .trabajador-header > div:last-child button,
            .trabajador-header > div:last-child span {
                width: 100% !important;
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
                background: #1e40af !important;
                color: white !important;
                box-shadow: none !important;
            }

            .tab-panel {
                padding: 1.25rem 1rem !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
                overflow-x: hidden !important;
            }

            .worker-profile-layout {
                display: flex !important;
                flex-direction: column !important;
                gap: 1.5rem !important;
                width: 100% !important;
            }
        }

        @media (max-width: 768px) {
            .form-premium-grid {
                display: flex !important;
                flex-direction: column !important;
                gap: 12px !important;
                width: 100% !important;
            }

            .form-premium-grid > .form-group,
            .form-premium-grid > div,
            .form-group {
                grid-column: auto !important;
                width: 100% !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
            }

            .form-group input, 
            .form-group select, 
            .form-group textarea {
                width: 100% !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
            }

            .email-wrapper {
                width: 100% !important;
                display: flex !important;
                gap: 8px !important;
            }

            .email-wrapper input {
                flex: 1 1 auto !important;
                width: 0 !important;
                min-width: 0 !important;
            }

            .email-wrapper .btn-yellow-icon {
                flex-shrink: 0 !important;
            }

            .radio-group-premium {
                flex-wrap: wrap !important;
                gap: 1rem !important;
            }

            .formacion-table-grid, .formacion-bottom-row {
                grid-template-columns: 1fr !important;
            }

            .formacion-label {
                justify-content: flex-start !important;
                text-align: left !important;
            }

            /* Responsive tables container */
            .table-responsive-wrapper,
            .tab-panel table {
                display: block !important;
                width: 100% !important;
                overflow-x: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }

            /* Horarios tramos profesorado */
            #tab-profesorado div[style*="display: flex; align-items: center; gap: 1rem"] {
                flex-wrap: wrap !important;
                gap: 0.5rem !important;
            }
            #tab-profesorado div[style*="display: flex; align-items: center; gap: 1rem"] input[type="time"] {
                flex: 1 1 110px !important;
                width: auto !important;
            }

            /* Tab Perfil */
            #tab-perfil div[style*="grid-template-columns: repeat(3, 1fr)"] {
                grid-template-columns: 1fr !important;
                gap: 1rem !important;
                padding: 1rem !important;
            }

            /* Tab Comerciales */
            #tab-comerciales > div {
                padding: 1.25rem 1rem !important;
            }
            #tab-comerciales div[style*="display: flex; gap: 2rem; flex-wrap: wrap"] {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 1.25rem !important;
            }
            #tab-comerciales div[style*="display: flex; gap: 2rem; flex-wrap: wrap"] > div {
                min-width: 0 !important;
                width: 100% !important;
            }

            /* Tab Cuenta & Asistencia tables */
            #tab-cuenta table, #tab-cuenta tbody, #tab-cuenta tr, #tab-cuenta td,
            #tab-asistencia table, #tab-asistencia tbody, #tab-asistencia tr, #tab-asistencia td {
                display: block !important;
                width: 100% !important;
                box-sizing: border-box !important;
            }
            #tab-cuenta td[style*="width:"], #tab-asistencia td[style*="width:"] {
                width: 100% !important;
            }
            #tab-cuenta input, #tab-cuenta select,
            #tab-asistencia input, #tab-asistencia textarea {
                width: 100% !important;
                max-width: 100% !important;
            }
            .btn-actualizar {
                width: 100% !important;
                padding: 0.85rem 1rem !important;
                box-sizing: border-box !important;
            }
        }
    </style>
</head>
<body>

<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <div class="trabajador-header" style="display: flex; justify-content: space-between; align-items: center;">
            <div style="display: flex; align-items: center; gap: 1.25rem;">
                <div style="width: 60px; height: 60px; border-radius: 50%; overflow: hidden; border: 3px solid #1e3a8a; background: #f8fafc; flex-shrink: 0; box-shadow: 0 4px 10px rgba(0,0,0,0.1); display: flex; align-items: center; justify-content: center;">
                    <?php 
                    $header_foto = $trabajador['foto'] ?? '';
                    if (!empty($header_foto) && file_exists(__DIR__ . '/' . $header_foto)) {
                        echo '<img src="' . htmlspecialchars($header_foto) . '" alt="Avatar" style="width: 100%; height: 100%; object-fit: cover;">';
                    } else {
                        echo '<i class="fas fa-user-circle" style="font-size: 60px; color: #cbd5e1;"></i>';
                    }
                    ?>
                </div>
                <div>
                    <a href="usuarios.php" class="btn-back" style="text-decoration:none; color:#64748b; font-size:0.85rem;">← Volver a Usuarios</a>
                    <h1 style="margin-top: 0.25rem; margin-bottom: 0.25rem; color: #1e3a8a; font-size: 1.6rem;"><?= htmlspecialchars(($trabajador['nombre'] ?? '') . ' ' . ($trabajador['apellidos'] ?? '')) ?></h1>
                    <p style="color: #64748b; margin: 0; font-size:0.88rem;"><?= htmlspecialchars($trabajador['email'] ?? '') ?> | Perfil de Trabajador</p>
                </div>
            </div>
            <div style="display: flex; gap: 10px; align-items: center;">
                <button type="button" onclick="openSendKeysModal()" style="background: #0284c7; color: white; border: none; padding: 0.5rem 1rem; border-radius: 6px; font-weight: 700; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(2, 132, 199, 0.15); transition: all 0.2s;">
                    <i class="fas fa-envelope"></i> Enviar Claves Intranet
                </button>
                <span class="badge" style="background: #fee2e2; color: #b91c1c; padding: 0.5rem 1rem; border-radius: 99px; font-weight: 700; font-size:0.75rem;">TRABAJADOR</span>
            </div>
        </div>

        <nav class="tabs-header">
            <button class="tab-btn <?= $active_tab == 'personales' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=personales'">Datos Personales</button>
            <button class="tab-btn <?= $active_tab == 'profesorado' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=profesorado'">Profesorado</button>
            <button class="tab-btn <?= $active_tab == 'cv' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=cv'">Currículum</button>
            <button class="tab-btn <?= $active_tab == 'asistencia' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=asistencia'">Control de Asistencia</button>
            <button class="tab-btn <?= $active_tab == 'docs' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=docs'">Docs Asociados</button>
            <button class="tab-btn <?= $active_tab == 'cuenta' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=cuenta'">Cuenta</button>
            <button class="tab-btn <?= $active_tab == 'formacion' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=formacion'">Formación</button>
            <button class="tab-btn <?= $active_tab == 'perfil' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=perfil'">Departamentos/Perfiles</button>
            <button class="tab-btn <?= $active_tab == 'comerciales' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=comerciales'">Comerciales</button>
            <button class="tab-btn <?= $active_tab == 'tareas' ? 'active' : '' ?>" onclick="location.href='?id=<?= $id ?>&tab=tareas'">Tareas</button>
        </nav>

        <div class="tab-panel">
            <?php if (isset($_GET['success'])) { ?>
                <div class="alert alert-success" style="background: #d1fae5; color: #065f46; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem; border-left: 4px solid #10b981; font-weight: 600;">
                    <?php 
                        if($_GET['success'] == 'upload') echo "Documento subido y registrado correctamente.";
                        elseif($_GET['success'] == 'deleted') echo "Documento eliminado correctamente.";
                        elseif(strlen($_GET['success']) > 2) echo htmlspecialchars($_GET['success']);
                        else echo "Cambios guardados con éxito.";
                    ?>
                </div>
            <?php } ?>
            
            <?php if ($error) { ?>
                <div class="alert alert-error" style="background: #fee2e2; color: #991b1b; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem; border-left: 4px solid #ef4444; font-weight: 600;"><?= htmlspecialchars($error) ?></div>
            <?php } ?>

            <!-- TAB: Personales -->
            <div id="tab-personales" style="<?= $active_tab == 'personales' ? '' : 'display:none;' ?>">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=personales" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="update_personales">
                    
                    <div class="worker-profile-layout">
                        <!-- Columna Izquierda: Perfil / Foto -->
                        <div class="avatar-card">
                            <div class="avatar-wrapper" style="position: relative; width: 140px; height: 140px; border-radius: 50%; overflow: hidden; border: 4px solid #1e3a8a; background: #f8fafc; cursor: pointer; box-shadow: 0 8px 24px rgba(0,0,0,0.08); transition: transform 0.3s ease;">
                                <div id="avatar-preview" style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;">
                                    <?php 
                                    $foto_path = $trabajador['foto'] ?? '';
                                    if (!empty($foto_path) && file_exists(__DIR__ . '/' . $foto_path)) {
                                        echo '<img src="' . htmlspecialchars($foto_path) . '" alt="Foto Trabajador" style="width: 100%; height: 100%; object-fit: cover;">';
                                    } else {
                                        echo '<i class="fas fa-user-circle" style="font-size: 140px; color: #cbd5e1;"></i>';
                                    }
                                    ?>
                                </div>
                                <div class="avatar-upload-overlay" onclick="document.getElementById('foto').click();" style="position: absolute; inset: 0; background: rgba(0, 0, 0, 0.45); display: flex; flex-direction: column; align-items: center; justify-content: center; color: white; opacity: 0; transition: opacity 0.2s ease; font-size: 0.8rem; gap: 5px; backdrop-filter: blur(2px);">
                                    <i class="fas fa-camera" style="font-size: 1.5rem;"></i>
                                    <span style="font-weight: 600;">Cambiar Foto</span>
                                </div>
                            </div>
                            <input type="file" name="foto" id="foto" accept="image/*" style="display: none;" onchange="previewImage(this);">
                            
                            <div style="margin-top: 15px; text-align: center; width: 100%;">
                                <div style="display: flex; flex-direction: column; gap: 8px;">
                                    <button type="button" onclick="document.getElementById('foto').click();" style="background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 7px 14px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px;">
                                        <i class="fas fa-upload"></i> Subir Foto Local
                                    </button>
                                    <button type="submit" name="action" value="import_moodle_photo" style="background: #059669; color: white; border: 1px solid #047857; padding: 7px 12px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 4px rgba(5, 150, 105, 0.15);" title="Descargar e importar foto de perfil desde Moodle">
                                        <i class="fas fa-download"></i> Cargar foto desde Moodle
                                    </button>
                                    <button type="button" id="btnSyncFotoMoodle" onclick="syncFotoMoodle(<?= $id ?>, 'usuario')" style="background: #0284c7; color: white; border: 1px solid #0369a1; padding: 7px 12px; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 4px rgba(2, 132, 199, 0.15);" title="Enviar foto actual a Moodle">
                                        <i class="fas fa-upload"></i> Enviar foto a Moodle
                                    </button>
                                </div>
                                <span style="font-size: 0.72rem; color: #64748b; display: block; margin-top: 8px;">Formatos: JPG, PNG, WEBP</span>
                            </div>
                        </div>

                        <!-- Columna Derecha: Formulario de Datos Personales -->
                        <div>
                            <div class="form-premium-grid">
                        
                        <div class="form-group" style="grid-column: span 4;">
                            <label>DNI:</label>
                            <input type="text" name="dni" value="<?= htmlspecialchars($prof['dni'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 8;">
                            <label>Fecha de nacimiento:</label>
                            <input type="date" name="fecha_nacimiento" value="<?= htmlspecialchars($prof['fecha_nacimiento'] ?? '') ?>" style="max-width: 150px;">
                        </div>

                        <div class="form-group" style="grid-column: span 3;">
                            <label>Nombre:</label>
                            <input type="text" name="nombre" value="<?= htmlspecialchars($trabajador['nombre'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 4;">
                            <label>Primer apellido:</label>
                            <input type="text" name="apellido1" value="<?= htmlspecialchars($prof['apellido1'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 5;">
                            <label>Segundo apellido:</label>
                            <input type="text" name="apellido2" value="<?= htmlspecialchars($prof['apellido2'] ?? '') ?>">
                        </div>

                        <div class="form-group" style="grid-column: span 4;">
                            <label>Seguridad Social:</label>
                            <input type="text" name="num_ss" value="<?= htmlspecialchars($prof['num_ss'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 8;">
                            <label>Cuenta Bancaria:</label>
                            <input type="text" name="cuenta_bancaria" value="<?= htmlspecialchars($prof['cuenta_bancaria'] ?? '') ?>">
                        </div>

                        <div class="form-group" style="grid-column: span 12;">
                            <label>Domicilio:</label>
                            <input type="text" name="nombre_via" value="<?= htmlspecialchars($prof['nombre_via'] ?? '') ?>">
                        </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bloque Inferior a Ancho Completo (debajo de la foto) -->
                    <div class="form-premium-grid" style="margin-top: 1.25rem;">
                        <div class="form-group" style="grid-column: span 2;">
                            <label>CP:</label>
                            <input type="text" name="cp_trabajador" value="<?= htmlspecialchars($prof['cp_trabajador'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 5;">
                            <label>Localidad:</label>
                            <input type="text" name="localidad_trabajador" value="<?= htmlspecialchars($prof['localidad_trabajador'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 5;">
                            <label>Provincia:</label>
                            <select name="provincia_trabajador">
                                <option value="<?= htmlspecialchars($prof['provincia_trabajador'] ?? '') ?>"><?= htmlspecialchars($prof['provincia_trabajador'] ?? 'Seleccionar...') ?></option>
                                <?php 
                                $provincias = ["Álava","Albacete","Alicante","Almería","Asturias","Ávila","Badajoz","Baleares","Barcelona","Burgos","Cáceres","Cádiz","Cantabria","Castellón","Ciudad Real","Córdoba","Cuenca","Gerona","Granada","Guadalajara","Guipúzcoa","Huelva","Huesca","Jaén","La Coruña","La Rioja","Las Palmas","León","Lérida","Lugo","Madrid","Málaga","Murcia","Navarra","Orense","Palencia","Pontevedra","Salamanca","Santa Cruz de Tenerife","Segovia","Sevilla","Soria","Tarragona","Teruel","Toledo","Valencia","Valladolid","Vizcaya","Zamora","Zaragoza","Ceuta","Melilla"];
                                foreach($provincias as $p) {
                                    echo "<option value=\"$p\">$p</option>";
                                }
                                ?>
                            </select>
                        </div>

                        <div class="form-group" style="grid-column: span 3;">
                            <label>Teléfono:</label>
                            <input type="text" name="telefono" value="<?= htmlspecialchars($prof['telefono'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 3;">
                            <label>Teléfono empresa:</label>
                            <input type="text" name="telefono_empresa" value="<?= htmlspecialchars($prof['telefono_empresa'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 6;">
                            <label>Centro de trabajo asignado:</label>
                            <select name="centro_id">
                                <option value="">--- Sin centro asignado ---</option>
                                <?php foreach ($centros_list as $c): ?>
                                    <option value="<?= $c['id'] ?>" <?= ($trabajador['centro_id'] ?? '') == $c['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['nombre']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group" style="grid-column: span 6;">
                            <label>E-mail (Acceso/Notificaciones):</label>
                            <div class="email-wrapper">
                                <input type="email" name="email" value="<?= htmlspecialchars($trabajador['email'] ?? '') ?>" required>
                                <?php if (!empty($trabajador['email'])): ?>
                                    <a href="mailto:<?= htmlspecialchars($trabajador['email']) ?>" class="btn-yellow-icon" title="Enviar email" style="display: inline-flex; align-items: center; justify-content: center;">
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/></svg>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="form-group" style="grid-column: span 6;">
                            <label>E-mail personal:</label>
                            <div class="email-wrapper">
                                <input type="email" name="email2" value="<?= htmlspecialchars($prof['email2'] ?? '') ?>">
                                <button type="button" class="btn-yellow-icon" title="Enviar email personal">
                                    <svg viewBox="0 0 24 24"><path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/></svg>
                                </button>
                            </div>
                        </div>

                        <div class="form-group" style="grid-column: span 3;">
                            <label>Sexo:</label>
                            <select name="sexo">
                                <option value="Hombre" <?= ($prof['sexo'] ?? '') == 'Hombre' ? 'selected' : '' ?>>Hombre</option>
                                <option value="Mujer" <?= ($prof['sexo'] ?? '') == 'Mujer' ? 'selected' : '' ?>>Mujer</option>
                                <option value="Otro" <?= ($prof['sexo'] ?? '') == 'Otro' ? 'selected' : '' ?>>Otro</option>
                            </select>
                        </div>
                        <div class="form-group" style="grid-column: span 4;">
                            <label>Activo hasta:</label>
                            <input type="date" name="activo_hasta" value="<?= htmlspecialchars($prof['activo_hasta'] ?? '') ?>">
                        </div>
                        <div class="form-group" style="grid-column: span 5;">
                            <label>Nuestro:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="nuestro" value="SI" <?= ($prof['nuestro'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="nuestro" value="NO" <?= !($prof['nuestro'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>

                        <div class="observations-box" style="grid-column: span 12;">
                            <label>Observaciones:</label>
                            <textarea name="observaciones_personales"><?= htmlspecialchars($prof['observaciones_personales'] ?? '') ?></textarea>
                        </div>
                    </div>

            <div style="text-align: center; margin-top: 1rem;">
                <button type="submit" class="btn-actualizar">Actualizar Datos</button>
            </div>
        </form>
            </div>

            <!-- TAB: Profesorado -->
            <div id="tab-profesorado" style="<?= $active_tab == 'profesorado' ? '' : 'display:none;' ?>">
                
                <!-- Botones de Acción Superiores -->
                <div style="display: flex; gap: 0.75rem; margin-bottom: 1.25rem; flex-wrap: wrap; align-items: center;">
                    <button type="button" class="btn-yellow-icon" onclick="window.open('generar_certificado.php?id=<?= $id ?>', '_blank')" style="padding: 0.6rem 1.2rem; font-size: 0.85rem; font-weight: 600; color: #854d0e; cursor: pointer;">Certificado</button>
                    <button type="button" id="btnSyncProfesorMoodle" class="btn-yellow-icon" onclick="syncProfesorMoodle(<?= $id ?>)" style="padding: 0.6rem 1.2rem; font-size: 0.85rem; font-weight: 600; color: #854d0e; cursor: pointer;"><i class="fas fa-chalkboard-teacher"></i> Crear/actualizar profesor en Aula Virtual</button>
                    <button type="button" class="btn-yellow-icon" onclick="openModalDocumentos()" style="padding: 0.6rem 1.2rem; font-size: 0.85rem; font-weight: 600; color: #854d0e; cursor: pointer;">Subir documento</button>
                </div>

                <!-- Listado de Documentos Subidos -->
                <?php
                $stmt_docs = $pdo->prepare("SELECT id, nombre_archivo, tipo_documento, fecha_subida FROM profesorado_documentos WHERE usuario_id = ? ORDER BY fecha_subida DESC");
                $stmt_docs->execute([$id]);
                $docs_subidos = $stmt_docs->fetchAll();
                
                if (count($docs_subidos) > 0):
                ?>
                <div style="margin-top: 1.5rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">
                    <div style="background: #f8fafc; padding: 10px 15px; border-bottom: 1px solid #e2e8f0; font-weight: 700; font-size: 0.8rem; color: #1e3a8a; text-transform: uppercase;">Documentación Registrada</div>
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                        <thead>
                            <tr style="background: #f1f5f9; text-align: left;">
                                <th style="padding: 10px 15px; border-bottom: 1px solid #e2e8f0;">Tipo</th>
                                <th style="padding: 10px 15px; border-bottom: 1px solid #e2e8f0;">Archivo</th>
                                <th style="padding: 10px 15px; border-bottom: 1px solid #e2e8f0;">Fecha</th>
                                <th style="padding: 10px 15px; border-bottom: 1px solid #e2e8f0; text-align: right;">Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($docs_subidos as $d): ?>
                            <tr>
                                <td style="padding: 10px 15px; border-bottom: 1px solid #f1f5f9; font-weight: 600;"><?= htmlspecialchars($d['tipo_documento']) ?></td>
                                <td style="padding: 10px 15px; border-bottom: 1px solid #f1f5f9;"><?= htmlspecialchars($d['nombre_archivo']) ?></td>
                                <td style="padding: 10px 15px; border-bottom: 1px solid #f1f5f9; color: #64748b;"><?= date('d/m/Y H:i', strtotime($d['fecha_subida'])) ?></td>
                                <td style="padding: 10px 15px; border-bottom: 1px solid #f1f5f9; text-align: right; display: flex; gap: 10px; justify-content: flex-end;">
                                    <a href="api/ver_documento_profesor.php?id=<?= $d['id'] ?>" target="_blank" style="color: #1e3a8a; text-decoration: none; font-weight: 700;">Ver</a>
                                    <span style="color: #cbd5e1;">|</span>
                                    <a href="javascript:void(0)" onclick="eliminarDocumento(<?= $d['id'] ?>, '<?= htmlspecialchars($d['nombre_archivo']) ?>')" style="color: #b91c1c; text-decoration: none; font-weight: 700;">Eliminar</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>

                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=profesorado">
                    <input type="hidden" name="action" value="update_profesorado">
                    
                    <div class="form-premium-grid">
                        <!-- Titulación -->
                        <div class="form-group" style="grid-column: span 12;">
                            <label>Titulación:</label>
                            <input type="text" name="titulacion" value="<?= htmlspecialchars($prof['titulacion'] ?? '') ?>" style="width: 100%;">
                        </div>

                        <!-- Checks Radios -->
                        <div class="form-group" style="grid-column: span 3;">
                            <label>Tutor:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="es_tutor" value="SI" <?= ($prof['es_tutor'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="es_tutor" value="NO" <?= !($prof['es_tutor'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>
                        <div class="form-group" style="grid-column: span 3;">
                            <label>Teleformador:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="es_teleformador" value="SI" <?= ($prof['es_teleformador'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="es_teleformador" value="NO" <?= !($prof['es_teleformador'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>
                        <div class="form-group" style="grid-column: span 3;">
                            <label>Presencial:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="es_presencial" value="SI" <?= ($prof['es_presencial'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="es_presencial" value="NO" <?= !($prof['es_presencial'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>
                        <div class="form-group" style="grid-column: span 3;">
                            <label>Seguimiento:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="hace_seguimiento" value="SI" <?= ($prof['hace_seguimiento'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="hace_seguimiento" value="NO" <?= !($prof['hace_seguimiento'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>

                        <!-- Tope Alumnos -->
                        <div class="form-group" style="grid-column: span 12; margin-top: 1rem;">
                            <label>Tope de alumnos por turno:</label>
                            <input type="number" name="tope_alumnos_turno" value="<?= htmlspecialchars($prof['tope_alumnos_turno'] ?? 0) ?>" style="max-width: 100px;">
                        </div>

                        <!-- HORARIOS (TRAMOS) -->
                        <div style="grid-column: span 12; margin-top: 2rem;">
                            <h4 style="color: #1e3a8a; margin-bottom: 1rem; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.5rem; font-size: 0.9rem;">Tramos de tutorías (horarios)</h4>
                            
                            <div style="display: flex; flex-direction: column; gap: 1rem;">
                                <!-- Tramo 1 -->
                                <div style="display: flex; align-items: center; gap: 1rem; font-size: 0.85rem; color: #475569;">
                                    <span style="font-weight: 600; min-width: 80px;">Tramo 1, de</span>
                                    <input type="time" name="tramo1_de" value="<?= $prof['tramo1_de'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>a</span>
                                    <input type="time" name="tramo1_a" value="<?= $prof['tramo1_a'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>y de</span>
                                    <input type="time" name="tramo1_v2_de" value="<?= $prof['tramo1_v2_de'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>a</span>
                                    <input type="time" name="tramo1_v2_a" value="<?= $prof['tramo1_v2_a'] ?? '' ?>" style="padding: 0.3rem;">
                                </div>

                                <!-- Tramo 2 -->
                                <div style="display: flex; align-items: center; gap: 1rem; font-size: 0.85rem; color: #475569;">
                                    <span style="font-weight: 600; min-width: 80px;">Tramo 2, de</span>
                                    <input type="time" name="tramo2_de" value="<?= $prof['tramo2_de'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>a</span>
                                    <input type="time" name="tramo2_a" value="<?= $prof['tramo2_a'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>y de</span>
                                    <input type="time" name="tramo2_v2_de" value="<?= $prof['tramo2_v2_de'] ?? '' ?>" style="padding: 0.3rem;">
                                    <span>a</span>
                                    <input type="time" name="tramo2_v2_a" value="<?= $prof['tramo2_v2_a'] ?? '' ?>" style="padding: 0.3rem;">
                                </div>
                            </div>
                        </div>

                        <!-- Aplicar Viernes -->
                        <div class="form-group" style="grid-column: span 12; margin-top: 1.5rem;">
                            <label>Aplicar horario de tutorías también los viernes:</label>
                            <div class="radio-group-premium">
                                <label class="radio-item"><input type="radio" name="aplicar_viernes" value="SI" <?= ($prof['aplicar_viernes'] ?? 0) ? 'checked' : '' ?>> Sí</label>
                                <label class="radio-item"><input type="radio" name="aplicar_viernes" value="NO" <?= !($prof['aplicar_viernes'] ?? 0) ? 'checked' : '' ?>> No</label>
                            </div>
                        </div>

                    </div>

                    <div style="text-align: center; margin-top: 2rem;">
                        <button type="submit" class="btn-actualizar">Actualizar Profesorado</button>
                    </div>
                </form>

                <!-- Tabla de Tutorías Existente (se mantiene abajo como historial) -->
                <div class="info-section" style="margin-top: 4rem; border-top: 2px dashed #e2e8f0; padding-top: 2rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                        <h3 style="font-size: 1rem;">Historial de Tutorías y Cargos</h3>
                        <button class="btn-actualizar" style="margin:0; padding: 0.5rem 1rem; font-size:0.75rem; background: #64748b;">+ Nueva Asignación</button>
                    </div>
                    <table class="table-premium">
                        <thead>
                            <tr>
                                <th>Año</th>
                                <th>Curso / Grupo</th>
                                <th>Modalidad</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($tutorias as $tut) { ?>
                            <tr>
                                <td style="font-weight: 600;"><?= htmlspecialchars($tut['anio']) ?></td>
                                <td><?= htmlspecialchars($tut['curso']) ?></td>
                                <td><span class="badge" style="background: #f1f5f9; color: #475569; padding:0.2rem 0.5rem; border-radius:4px; font-size:0.75rem;"><?= htmlspecialchars($tut['modalidad']) ?></span></td>
                                <td>
                                    <button class="btn-icon" style="background:none; border:none; cursor:pointer;"><svg viewBox="0 0 24 24" width="14" fill="#64748b"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg></button>
                                </td>
                            </tr>
                            <?php } ?>
                            <?php if (empty($tutorias)) { ?>
                            <tr>
                                <td colspan="4" style="text-align: center; color: #94a3b8; padding: 2rem;">No hay tutorías registradas en el historial.</td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
            <!-- RESTO DE TABS (Placeholder) -->
            <!-- TAB: Currículum -->
            <div id="tab-cv" style="<?= $active_tab == 'cv' ? '' : 'display:none;' ?>">
                
                <!-- Resumen Superior (Cabecera Ficha) -->
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1.5rem; margin-bottom: 2rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; border-bottom: 2px solid #1e3a8a; padding-bottom: 0.5rem;">
                        <h2 style="margin: 0; color: #1e3a8a; font-size: 1.1rem; text-transform: uppercase; font-weight: 800;">Ficha del Currículum</h2>
                        <span style="font-size: 0.75rem; color: #64748b; font-weight: 600;">Ult. actualización: <?= date('d/m/Y') ?></span>
                    </div>
                    
                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 1rem; font-size: 0.85rem;">
                        <div><strong style="color: #1e3a8a;">DNI:</strong> <?= htmlspecialchars(!empty($prof['dni']) ? $prof['dni'] : '-') ?></div>
                        <div><strong style="color: #1e3a8a;">Nombre:</strong> <?= htmlspecialchars(!empty($trabajador['nombre']) ? $trabajador['nombre'] : '-') ?></div>
                        <div><strong style="color: #1e3a8a;">Primer Apellido:</strong> <?= htmlspecialchars(!empty($prof['apellido1']) ? $prof['apellido1'] : ($trabajador['apellidos'] ?? '-')) ?></div>
                        <div><strong style="color: #1e3a8a;">Segundo Apellido:</strong> <?= htmlspecialchars(!empty($prof['apellido2']) ? $prof['apellido2'] : '-') ?></div>
                        
                        <div><strong style="color: #1e3a8a;">F. Nacimiento:</strong> <?= htmlspecialchars(!empty($prof['fecha_nacimiento']) && $prof['fecha_nacimiento'] !== '0000-00-00' ? date('d/m/Y', strtotime($prof['fecha_nacimiento'])) : '-') ?></div>
                        <div style="grid-column: span 3;"><strong style="color: #1e3a8a;">Email:</strong> <?= htmlspecialchars(!empty($trabajador['email']) ? $trabajador['email'] : '-') ?></div>
                        
                        <div style="grid-column: span 2;"><strong style="color: #1e3a8a;">Teléfono:</strong> <?= htmlspecialchars(!empty($prof['telefono']) ? $prof['telefono'] : '-') ?></div>
                        <div style="grid-column: span 2;"><strong style="color: #1e3a8a;">Domicilio:</strong> <?= htmlspecialchars(!empty($prof['nombre_via']) ? $prof['nombre_via'] : '-') ?></div>
                        
                        <div><strong style="color: #1e3a8a;">CP:</strong> <?= htmlspecialchars(!empty($prof['cp_trabajador']) ? $prof['cp_trabajador'] : '-') ?></div>
                        <div style="grid-column: span 3;"><strong style="color: #1e3a8a;">Localidad:</strong> <?= htmlspecialchars(!empty($prof['localidad_trabajador']) ? $prof['localidad_trabajador'] : '-') ?></div>
                    </div>
                </div>

                <!-- Experiencia como Tutor -->
                <div style="margin-bottom: 3rem;">
                    <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem; margin-bottom: 1rem;">Experiencia como Tutor</h3>
                    <p style="font-size: 0.75rem; color: #64748b; font-style: italic; margin-bottom: 1rem;">*Haga click en el año para ver los cursos</p>
                    
                    <table class="table-premium" style="max-width: 600px;">
                        <thead>
                            <tr>
                                <th style="width: 80px;">Año</th>
                                <th>Curso</th>
                                <th style="width: 120px;">Modalidad</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($tutorias)): ?>
                                <tr><td colspan="3" style="text-align: center; color: #94a3b8; padding: 1.5rem;">No hay registros de experiencia como tutor.</td></tr>
                            <?php else: ?>
                                <?php foreach ($tutorias as $t): ?>
                                <tr>
                                    <td style="font-weight: 700; color: #1e3a8a; cursor: pointer;"><?= htmlspecialchars($t['anio']) ?></td>
                                    <td><?= htmlspecialchars($t['curso']) ?></td>
                                    <td><span class="badge" style="background: #f1f5f9; color: #475569; font-size: 0.7rem;"><?= htmlspecialchars($t['modalidad']) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Formación -->
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem;">
                        <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; margin: 0;">Formación</h3>
                        <button class="btn-yellow-icon" onclick="openModalFormacion()" style="padding: 0.4rem 1rem; font-size: 0.75rem; color: #854d0e; font-weight: 700;">+ Añadir Formación</button>
                    </div>
                    
                    <table class="table-premium">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th>Denominación</th>
                                <th>Organismo</th>
                                <th>Centro</th>
                                <th style="width: 100px;">Desde</th>
                                <th style="width: 100px;">Hasta</th>
                                <th style="width: 70px;">Horas</th>
                                <th style="width: 130px;">Tipo Formación</th>
                                <th style="width: 120px; text-align: right;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($formaciones)): ?>
                                <tr><td colspan="8" style="text-align: center; color: #94a3b8; padding: 2rem;">No hay registros de formación.</td></tr>
                            <?php else: ?>
                                <?php foreach ($formaciones as $f): ?>
                                <tr style="<?= $f['tipo_formacion'] == 'Académica' ? 'background: rgba(59, 130, 246, 0.05);' : '' ?>">
                                    <td style="font-weight: 700; color: #1e3a8a; font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($f['denominacion']) ?></td>
                                    <td style="font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($f['organismo']) ?></td>
                                    <td style="font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($f['centro']) ?></td>
                                    <td style="color: #1e40af; font-weight: 600; font-size: 0.75rem;"><?= $f['desde'] ? date('d/m/Y', strtotime($f['desde'])) : '-' ?></td>
                                    <td style="color: #1e40af; font-weight: 600; font-size: 0.75rem;"><?= $f['hasta'] ? date('d/m/Y', strtotime($f['hasta'])) : '-' ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($f['horas'] ?? '0') ?></td>
                                    <td><span style="font-size: 0.7rem; font-weight: 700; color: <?= $f['tipo_formacion'] == 'Académica' ? '#1e40af' : '#64748b' ?>;"><?= htmlspecialchars($f['tipo_formacion']) ?></span></td>
                                    <td style="text-align: right; display: flex; gap: 5px; justify-content: flex-end;">
                                        <button onclick='openModalFormacion(<?= json_encode($f) ?>)' style="padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #475569; cursor: pointer;">Editar</button>
                                        <button onclick="confirmDeleteEntry('formacion', <?= $f['id'] ?>, '<?= addslashes($f['denominacion']) ?>')" style="padding: 4px 8px; border: 1px solid #fecaca; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #b91c1c; cursor: pointer;">Borrar</button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                    </table>
                </div>

                <!-- Experiencia Profesional -->
                <div style="margin-bottom: 3rem; margin-top: 2rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem;">
                        <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; margin: 0;">Experiencia Profesional</h3>
                        <button class="btn-yellow-icon" onclick="openModalExperiencia()" style="padding: 0.4rem 1rem; font-size: 0.75rem; color: #854d0e; font-weight: 700;">+ Nueva Experiencia</button>
                    </div>
                    
                    <table class="table-premium">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="width: 200px;">Empresa</th>
                                <th style="width: 100px;">Desde</th>
                                <th style="width: 100px;">Hasta</th>
                                <th style="width: 180px;">Cargo</th>
                                <th>Tareas</th>
                                <th style="width: 120px; text-align: right;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($experiencias_prof)): ?>
                                <tr><td colspan="6" style="text-align: center; color: #94a3b8; padding: 2rem;">No hay registros de experiencia profesional.</td></tr>
                            <?php else: ?>
                                <?php foreach ($experiencias_prof as $ep): ?>
                                <tr>
                                    <td style="font-weight: 700; color: #1e3a8a; font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($ep['empresa']) ?></td>
                                    <td style="color: #1e40af; font-weight: 600; font-size: 0.75rem;"><?= $ep['desde'] ? date('d/m/Y', strtotime($ep['desde'])) : '-' ?></td>
                                    <td style="color: #1e40af; font-weight: 600; font-size: 0.75rem;"><?= $ep['hasta'] ? date('d/m/Y', strtotime($ep['hasta'])) : '-' ?></td>
                                    <td style="font-weight: 700; color: #475569; font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($ep['cargo']) ?></td>
                                    <td style="font-size: 0.75rem; color: #64748b; line-height: 1.4;"><?= nl2br(htmlspecialchars($ep['tareas'])) ?></td>
                                    <td style="text-align: right; display: flex; gap: 5px; justify-content: flex-end;">
                                        <button onclick='openModalExperiencia(<?= json_encode($ep) ?>)' style="padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #475569; cursor: pointer;">Editar</button>
                                        <button onclick="confirmDeleteEntry('experiencia', <?= $ep['id'] ?>, '<?= addslashes($ep['empresa']) ?>')" style="padding: 4px 8px; border: 1px solid #fecaca; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #b91c1c; cursor: pointer;">Borrar</button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Idiomas e Informática (Stack vertical) -->
                <div style="display: flex; flex-direction: column; gap: 3rem; margin-bottom: 3rem;">
                    
                    <!-- Idiomas -->
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem;">
                            <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; margin: 0;">Idiomas</h3>
                            <button class="btn-yellow-icon" onclick="openModalIdioma()" style="padding: 0.4rem 1rem; font-size: 0.75rem; color: #854d0e; font-weight: 700;">+ Nuevo Idioma</button>
                        </div>
                        <table class="table-premium">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th>Idioma</th>
                                    <th>Hablado</th>
                                    <th>Oral</th>
                                    <th>Escrito</th>
                                    <th>Leído</th>
                                    <th style="text-align: right;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($idiomas)): ?>
                                    <tr><td colspan="6" style="text-align: center; color: #94a3b8; padding: 1.5rem;">No hay idiomas registrados.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($idiomas as $idm): ?>
                                    <tr>
                                        <td style="font-weight: 700; color: #1e3a8a; font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($idm['idioma']) ?></td>
                                        <td style="font-size: 0.75rem; color: #64748b;"><?= htmlspecialchars($idm['nivel_hablado']) ?></td>
                                        <td style="font-size: 0.75rem; color: #64748b;"><?= htmlspecialchars($idm['nivel_oral']) ?></td>
                                        <td style="font-size: 0.75rem; color: #64748b;"><?= htmlspecialchars($idm['nivel_escrito']) ?></td>
                                        <td style="font-size: 0.75rem; color: #64748b;"><?= htmlspecialchars($idm['nivel_leido']) ?></td>
                                        <td style="text-align: right; display: flex; gap: 5px; justify-content: flex-end;">
                                            <button onclick='openModalIdioma(<?= json_encode($idm) ?>)' style="padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #475569; cursor: pointer;">Editar</button>
                                            <button onclick="confirmDeleteEntry('idioma', <?= $idm['id'] ?>, '<?= addslashes($idm['idioma']) ?>')" style="padding: 4px 8px; border: 1px solid #fecaca; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #b91c1c; cursor: pointer;">Borrar</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Informática -->
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem;">
                            <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; margin: 0;">Informática</h3>
                            <button class="btn-yellow-icon" onclick="openModalInformatica()" style="padding: 0.4rem 1rem; font-size: 0.75rem; color: #854d0e; font-weight: 700;">+ Nuevo Programa</button>
                        </div>
                        <table class="table-premium">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th>Programa</th>
                                    <th>Dominio</th>
                                    <th style="text-align: right;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($informatica)): ?>
                                    <tr><td colspan="3" style="text-align: center; color: #94a3b8; padding: 1.5rem;">No hay programas registrados.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($informatica as $inf): ?>
                                    <tr>
                                        <td style="font-weight: 700; color: #1e3a8a; font-size: 0.75rem; text-transform: uppercase;"><?= htmlspecialchars($inf['programa']) ?></td>
                                        <td><span class="badge" style="background: #f1f5f9; color: #1e40af; font-size: 0.7rem; font-weight: 700;"><?= htmlspecialchars($inf['dominio']) ?></span></td>
                                        <td style="text-align: right; display: flex; gap: 5px; justify-content: flex-end;">
                                            <button onclick='openModalInformatica(<?= json_encode($inf) ?>)' style="padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #475569; cursor: pointer;">Editar</button>
                                            <button onclick="confirmDeleteEntry('informatica', <?= $inf['id'] ?>, '<?= addslashes($inf['programa']) ?>')" style="padding: 4px 8px; border: 1px solid #fecaca; border-radius: 4px; background: #fff; font-size: 0.7rem; font-weight: 600; color: #b91c1c; cursor: pointer;">Borrar</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                </div>

                <!-- Otros Datos de Interés -->
                <div style="margin-top: 3rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1.5rem;">
                    <h3 style="color: #b91c1c; font-size: 0.9rem; text-transform: uppercase; margin-top: 0; margin-bottom: 1rem; border-bottom: 1px solid #fee2e2; padding-bottom: 0.5rem;">Otros Datos de Interés</h3>
                    <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cv">
                        <input type="hidden" name="action" value="update_observaciones_cv">
                        <textarea name="observaciones_personales" style="width: 100%; min-height: 120px; padding: 15px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; font-size: 0.9rem; color: #1e293b; resize: vertical;" placeholder="Ingrese aquí congresos, publicaciones, méritos u otros datos relevantes..."><?= htmlspecialchars($prof['observaciones_personales'] ?? '') ?></textarea>
                        <div style="text-align: right; margin-top: 1rem;">
                            <button type="submit" class="btn-actualizar" style="margin: 0;">Actualizar Otros Datos</button>
                        </div>
                    </form>
                </div>

                <!-- Botón Curriculum PDF -->
                <div style="text-align: center; margin-top: 4rem; padding-bottom: 2rem;">
                    <button class="btn-actualizar" style="background: #fff; color: #1e3a8a; border: 2px solid #1e3a8a; padding: 1rem 3rem; font-size: 1rem; text-transform: uppercase; letter-spacing: 1px;">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" style="vertical-align: middle; margin-right: 10px;"><path d="M20 2H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-8.5 7.5c0 .83-.67 1.5-1.5 1.5H9v2H7.5V7H10c.83 0 1.5.67 1.5 1.5v1zm5 2c0 .83-.67 1.5-1.5 1.5h-2.5V7H15c.83 0 1.5.67 1.5 1.5v3zm4-3H19v1h1.5V11H19v2h-1.5V7h3v1.5zM9 9.5h1v-1H9v1zM4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm10 5.5h1v-3h-1v3z"/></svg>
                        Currículum en PDF
                    </button>
                </div>

            </div>
            <div id="tab-asistencia" style="<?= $active_tab == 'asistencia' ? '' : 'display:none;' ?>">
                <div style="background: white; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); padding: 1.5rem;">
                    <div style="text-align: center; margin-bottom: 2rem;">
                        <h2 style="color: #b91c1c; font-weight: 800; font-size: 1.1rem; text-transform: uppercase; letter-spacing: 1px; border-bottom: 2px solid #b91c1c; display: inline-block; padding-bottom: 5px;">ASISTENCIA</h2>
                    </div>

                    <div style="display: flex; justify-content: flex-end; margin-bottom: 1rem;">
                        <button class="btn-yellow-icon" onclick="openModalAsistencia()" style="padding: 0.5rem 1.5rem; font-size: 0.8rem; font-weight: 700; color: #854d0e;">+ Añadir Registro</button>
                    </div>

                    <table class="table-premium" style="border: 1px solid #e2e8f0;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="color: #1e40af; font-weight: 800; text-transform: none;">Desde</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none;">Hasta</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none; text-align: center;">Días</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none; text-align: center;">Horas</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none;">Tipo</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none;">Causa</th>
                                <th style="color: #1e40af; font-weight: 800; text-transform: none;">Observaciones</th>
                                <th style="width: 150px; text-align: center;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($asistencias)): ?>
                                <tr><td colspan="8" style="text-align: center; color: #94a3b8; padding: 3rem;">No hay registros de asistencia.</td></tr>
                            <?php else: ?>
                                <?php foreach ($asistencias as $a): ?>
                                <tr style="background: #fff; border-bottom: 1px solid #f1f5f9;">
                                    <td style="font-weight: 700; color: #1e3a8a;"><?= $a['fecha_desde'] ? date('d/m/Y', strtotime($a['fecha_desde'])) : '-' ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a;"><?= $a['fecha_hasta'] ? date('d/m/Y', strtotime($a['fecha_hasta'])) : '-' ?></td>
                                    <td style="text-align: center; font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($a['duracion_dias']) ?></td>
                                    <td style="text-align: center; font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($a['duracion_horas']) ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($a['tipo']) ?></td>
                                    <td style="color: #1e3a8a; font-weight: 500; font-size: 0.8rem;"><?= htmlspecialchars($a['causa']) ?></td>
                                    <td style="color: #1e3a8a; font-weight: 500; font-size: 0.8rem;"><?= htmlspecialchars($a['observaciones']) ?></td>
                                    <td style="text-align: center; display: flex; gap: 5px; justify-content: center;">
                                        <button onclick='openModalAsistencia(<?= json_encode($a) ?>)' style="padding: 4px 10px; border: 1px solid #cbd5e1; border-radius: 4px; background: #eef2f6; color: #1e3a8a; font-weight: 700; font-size: 0.75rem; cursor: pointer;">Editar</button>
                                        <button onclick="confirmDeleteEntry('asistencia', <?= $a['id'] ?>, 'Registro del <?= date('d/m/Y', strtotime($a['fecha_desde'])) ?>')" style="padding: 4px 10px; border: 1px solid #cbd5e1; border-radius: 4px; background: #eef2f6; color: #1e3a8a; font-weight: 700; font-size: 0.75rem; cursor: pointer;">Borrar</button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <!-- Resumen Inferior Asistencia -->
                    <div style="margin-top: 3rem; border-top: 1px solid #e2e8f0; padding-top: 2rem;">
                        <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=asistencia">
                            <input type="hidden" name="action" value="update_asistencia_resumen">
                            
                            <table style="width: 100%; border-collapse: collapse; border: 1px solid #cbd5e1; table-layout: fixed; background: white;">
                                <tr>
                                    <td style="width: 140px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Horario:</td>
                                    <td colspan="3" style="background: #f1f5f9; border: 1px solid #cbd5e1; padding: 5px;">
                                        <input type="text" name="horario_general" value="<?= htmlspecialchars($prof['horario_general'] ?? '') ?>" style="width: 100%; border: 1px solid #cbd5e1; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 500; box-sizing: border-box;">
                                    </td>
                                </tr>
                                <tr>
                                    <td style="width: 140px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; vertical-align: top; padding-top: 15px;">Observaciones:</td>
                                    <td style="background: #fff; border: 1px solid #cbd5e1; padding: 5px;">
                                        <textarea name="obs_asistencia" style="width: 100%; min-height: 80px; padding: 10px; border: 1px solid #cbd5e1; background: #fff; font-family: inherit; color: #1e3a8a; font-weight: 500; box-sizing: border-box; display: block; resize: vertical;"><?= htmlspecialchars($prof['obs_asistencia'] ?? '') ?></textarea>
                                    </td>
                                    <td style="width: 160px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Vac. días pendientes:</td>
                                    <td style="width: 100px; background: #f1f5f9; border: 1px solid #cbd5e1; padding: 5px;">
                                        <input type="number" name="vac_dias_pendientes" value="<?= htmlspecialchars($prof['vac_dias_pendientes'] ?? 0) ?>" style="width: 100%; border: 1px solid #cbd5e1; background: #fff; text-align: center; font-weight: 700; color: #1e3a8a; padding: 8px; box-sizing: border-box;">
                                    </td>
                                </tr>
                            </table>

                            <div style="text-align: center; margin-top: 2rem;">
                                <button type="submit" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px 40px; font-weight: 700; font-size: 0.85rem; border-radius: 4px; cursor: pointer; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Actualizar</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div id="tab-docs" style="<?= $active_tab == 'docs' ? '' : 'display:none;' ?>">
                <div style="background: white; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); padding: 1.5rem;">
                    
                    <!-- Subir Documento -->
                    <div style="margin-bottom: 3rem;">
                        <div style="text-align: center; margin-bottom: 2rem;">
                            <h2 style="color: #b91c1c; font-weight: 800; font-size: 1.1rem; text-transform: uppercase; letter-spacing: 1px; border-bottom: 2px solid #b91c1c; display: inline-block; padding-bottom: 5px;">SUBIR DOCUMENTO</h2>
                        </div>
                        
                        <div style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 2rem; border-radius: 8px;">
                            <form action="api/subir_documento_profesor.php" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="usuario_id" value="<?= $id ?>">
                                <div style="display: flex; flex-wrap: wrap; gap: 2rem; align-items: center; justify-content: center;">
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Tipo:</label>
                                        <select name="tipo_doc" required style="padding: 8px; border: 2px solid #1e3a8a; border-radius: 4px; color: #1e3a8a; font-weight: 700; background: white; min-width: 200px;">
                                            <option value="Contrato">Contrato</option>
                                            <option value="DNI">DNI</option>
                                            <option value="Curriculum">Curriculum</option>
                                            <option value="Títulos Académicos">Títulos Académicos</option>
                                            <option value="Seguridad Social">Seguridad Social</option>
                                            <option value="Justificante">Justificante</option>
                                            <option value="OTRO">otros</option>
                                        </select>
                                    </div>
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <input type="file" name="documento" required style="padding: 5px; border: 1px solid #cbd5e1; background: white; border-radius: 4px; font-size: 0.85rem;">
                                    </div>
                                    <button type="submit" style="background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 8px 30px; font-weight: 800; border-radius: 4px; cursor: pointer; text-transform: uppercase; font-size: 0.85rem; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Subir</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Listado de Documentos -->
                    <div>
                        <div style="text-align: center; margin-bottom: 2rem;">
                            <h2 style="color: #b91c1c; font-weight: 800; font-size: 1.1rem; text-transform: uppercase; letter-spacing: 1px; border-bottom: 2px solid #b91c1c; display: inline-block; padding-bottom: 5px;">LISTADO DE DOCUMENTOS</h2>
                        </div>

                        <table class="table-premium" style="border: 1px solid #cbd5e1;">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1;">Documento</th>
                                    <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 120px;">Fecha</th>
                                    <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 60px; text-align: center;">Ext</th>
                                    <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1;">Fichero</th>
                                    <th style="width: 100px; text-align: center; border: 1px solid #cbd5e1;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($documentos)): ?>
                                    <tr><td colspan="5" style="text-align: center; color: #94a3b8; padding: 3rem;">No hay documentos asociados.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($documentos as $d): 
                                        $ext = pathinfo($d['nombre_archivo'], PATHINFO_EXTENSION);
                                    ?>
                                    <tr style="background: #fff;">
                                        <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 12px;"><?= htmlspecialchars($d['tipo_documento']) ?></td>
                                        <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 12px;"><?= $d['fecha_subida'] ? date('d/m/Y', strtotime($d['fecha_subida'])) : '-' ?></td>
                                        <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 12px; text-align: center;"><?= htmlspecialchars($ext) ?></td>
                                        <td style="border: 1px solid #cbd5e1; padding: 12px;">
                                            <a href="api/ver_documento_profesor.php?id=<?= $d['id'] ?>" target="_blank" style="color: #1e40af; font-weight: 600; text-decoration: none; display: flex; align-items: center; gap: 8px;">
                                                <svg viewBox="0 0 24 24" width="16" fill="currentColor"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
                                                <?= htmlspecialchars($d['nombre_archivo']) ?>
                                            </a>
                                        </td>
                                        <td style="text-align: center; border: 1px solid #cbd5e1; padding: 12px;">
                                            <button onclick="confirmDeleteEntry('documento', <?= $d['id'] ?>, '<?= addslashes($d['tipo_documento']) ?>')" style="padding: 4px 15px; border: 1px solid #cbd5e1; border-radius: 4px; background: #eef2f6; color: #1e3a8a; font-weight: 800; font-size: 0.75rem; cursor: pointer;">Borrar</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div id="tab-cuenta" style="<?= $active_tab == 'cuenta' ? '' : 'display:none;' ?>">
                <div style="background: white; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); padding: 1.5rem;">
                    <div style="text-align: center; margin-bottom: 2rem;">
                        <h2 style="color: #b91c1c; font-weight: 800; font-size: 1.1rem; text-transform: uppercase; letter-spacing: 1px; border-bottom: 2px solid #b91c1c; display: inline-block; padding-bottom: 5px;">DATOS DE LA CUENTA</h2>
                    </div>

                    <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cuenta">
                        <input type="hidden" name="action" value="update_cuenta">
                        
                        <table style="width: 100%; border-collapse: collapse; border: 1px solid #cbd5e1; background: white;">
                            <!-- Usuario y Clave -->
                            <tr>
                                <td style="width: 120px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Usuario:</td>
                                <td style="background: #f1f5f9; border: 1px solid #cbd5e1; padding: 5px;">
                                    <input type="text" name="username" value="<?= htmlspecialchars($trabajador['username'] ?? '') ?>" style="width: 100%; border: 1px solid #cbd5e1; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 500; box-sizing: border-box;">
                                </td>
                                <td style="width: 100px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Clave:</td>
                                <td style="background: #f1f5f9; border: 1px solid #cbd5e1; padding: 5px;">
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <div style="position: relative;">
                                            <input type="password" name="password" id="trabajador_password" placeholder="**********" style="width: 200px; border: 1px solid #cbd5e1; background: #fff; padding: 8px; padding-right: 35px; color: #1e3a8a; font-weight: 500; box-sizing: border-box;">
                                            <i class="fas fa-eye" id="togglePasswordBtn" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #64748b;" onclick="var x = document.getElementById('trabajador_password'); if(x.type === 'password'){ x.type = 'text'; this.classList.remove('fa-eye'); this.classList.add('fa-eye-slash'); } else { x.type = 'password'; this.classList.remove('fa-eye-slash'); this.classList.add('fa-eye'); }"></i>
                                        </div>
                                        <span style="font-size: 0.75rem; color: #64748b;">(dejar en blanco para conservar la actual)</span>
                                    </div>
                                </td>
                            </tr>
                            <!-- Código profesor y Centro -->
                            <tr>
                                <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Código profesor:</td>
                                <td style="background: #fff; border: 1px solid #cbd5e1; padding: 5px;">
                                    <select name="codigo_profesor" style="width: 100%; border: 1px solid #1e3a8a; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 600; box-sizing: border-box; border-radius: 4px;">
                                        <option value="0" <?= ($trabajador['codigo_profesor'] ?? '') == '0' ? 'selected' : '' ?>>0</option>
                                        <!-- Otros códigos si existieran -->
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Sede / Centro:</td>
                                <td style="background: #fff; border: 1px solid #cbd5e1; padding: 5px;">
                                    <select name="centro_id" style="width: 100%; border: 1px solid #1e3a8a; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 600; box-sizing: border-box; border-radius: 4px;">
                                        <option value="">-- Global / Sin Asignar --</option>
                                        <?php foreach ($centros_list as $c): ?>
                                            <option value="<?= $c['id'] ?>" <?= ($trabajador['centro_id'] ?? '') == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Rol ISO:</td>
                                <td style="background: #fff; border: 1px solid #cbd5e1; padding: 5px;">
                                    <select name="rol_id" style="width: 100%; border: 1px solid #1e3a8a; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 600; box-sizing: border-box; border-radius: 4px;">
                                        <?php foreach ($roles as $r): ?>
                                            <option value="<?= $r['id'] ?>" <?= ($trabajador['rol_id'] ?? '') == $r['id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                            <!-- Nivel de Acceso y Checkboxes -->
                            <tr>
                                <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Legacy:</td>
                                <td colspan="3" style="background: #fff; border: 1px solid #cbd5e1; padding: 15px;">
                                    <div style="display: flex; align-items: center; gap: 25px; flex-wrap: wrap;">
                                        <select name="nivel_acceso" style="width: 300px; border: 1px solid #1e3a8a; background: #fff; padding: 8px; color: #1e3a8a; font-weight: 700; box-sizing: border-box; border-radius: 4px;">
                                            <option value="1" <?= ($trabajador['nivel_acceso'] ?? 1) == 1 ? 'selected' : '' ?>>1 - Acceso total</option>
                                            <option value="2" <?= ($trabajador['nivel_acceso'] ?? 1) == 2 ? 'selected' : '' ?>>2 - Comercial</option>
                                            <option value="3" <?= ($trabajador['nivel_acceso'] ?? 1) == 3 ? 'selected' : '' ?>>3 - Madrid</option>
                                            <option value="4" <?= ($trabajador['nivel_acceso'] ?? 1) == 4 ? 'selected' : '' ?>>4 - Documentación</option>
                                            <option value="5" <?= ($trabajador['nivel_acceso'] ?? 1) == 5 ? 'selected' : '' ?>>5 - Admin. Madrid</option>
                                            <option value="6" <?= ($trabajador['nivel_acceso'] ?? 1) == 6 ? 'selected' : '' ?>>6 - Datos IDFO</option>
                                            <option value="7" <?= ($trabajador['nivel_acceso'] ?? 1) == 7 ? 'selected' : '' ?>>7 - FES-UGT</option>
                                            <option value="8" <?= ($trabajador['nivel_acceso'] ?? 1) == 8 ? 'selected' : '' ?>>8 - Candidatos</option>
                                            <option value="9" <?= ($trabajador['nivel_acceso'] ?? 1) == 9 ? 'selected' : '' ?>>9 - Arto Blanco</option>
                                            <option value="10" <?= ($trabajador['nivel_acceso'] ?? 1) == 10 ? 'selected' : '' ?>>10 - Financiero</option>
                                        </select>
                                        
                                        <label style="display: flex; align-items: center; gap: 8px; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; cursor: pointer;">
                                            Acceso multicentro: <input type="checkbox" name="acceso_multicentro" <?= ($trabajador['acceso_multicentro'] ?? 0) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                        </label>
                                        <label style="display: flex; align-items: center; gap: 8px; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; cursor: pointer;">
                                            Activo: <input type="checkbox" name="activo" <?= ($trabajador['activo'] ?? 0) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                        </label>
                                        <label style="display: flex; align-items: center; gap: 8px; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; cursor: pointer;">
                                            Fuentes grandes: <input type="checkbox" name="fuentes_grandes" <?= ($trabajador['fuentes_grandes'] ?? 0) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                        </label>
                                        <label style="display: flex; align-items: center; gap: 8px; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; cursor: pointer;">
                                            Comercial: <input type="checkbox" name="comercial" <?= ($trabajador['comercial'] ?? 0) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                        </label>
                                        <label style="display: flex; align-items: center; gap: 8px; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; cursor: pointer;">
                                            Mensajería interna: <input type="checkbox" name="mensajeria_interna" <?= ($trabajador['mensajeria_interna'] ?? 0) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                        </label>
                                    </div>
                                </td>
                            </tr>
                        </table>

                        <div style="text-align: center; margin-top: 2rem;">
                            <button type="submit" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px 40px; font-weight: 700; font-size: 0.85rem; border-radius: 4px; cursor: pointer; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Actualizar</button>
                        </div>
                    </form>
                </div>
            </div>
            <div id="tab-formacion" style="<?= $active_tab == 'formacion' ? '' : 'display:none;' ?>">
                <div style="background: white; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); padding: 1.5rem;">
                    
                    <div style="text-align: center; margin-bottom: 2rem;">
                        <h2 style="color: #b91c1c; font-weight: 800; font-size: 1.1rem; text-transform: uppercase; letter-spacing: 1px; border-bottom: 2px solid #b91c1c; display: inline-block; padding-bottom: 5px;">FORMACIÓN</h2>
                    </div>

                    <table class="table-premium" style="border: 1px solid #cbd5e1; margin-bottom: 1.5rem;">
                        <thead>
                            <tr style="background: #f8fafc;">
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1;">Acción formativa</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 110px;">Desde</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 110px;">Hasta</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 90px; text-align: center;">Duración</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1; width: 100px; text-align: center;">Calificación</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1;">Valoración del empleado</th>
                                <th style="color: #1e40af; font-weight: 800; border: 1px solid #cbd5e1;">Observaciones</th>
                                <th style="width: 80px; text-align: center; border: 1px solid #cbd5e1;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($formaciones)): ?>
                                <tr><td colspan="8" style="text-align: center; color: #94a3b8; padding: 2rem;">No hay registros de formación.</td></tr>
                            <?php else: ?>
                                <?php foreach ($formaciones as $f): ?>
                                <tr style="background: #fff;">
                                    <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px;"><?= htmlspecialchars($f['denominacion'] ?? '') ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px;"><?= ($f['desde'] ?? false) ? date('d/m/Y', strtotime($f['desde'])) : '-' ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px;"><?= ($f['hasta'] ?? false) ? date('d/m/Y', strtotime($f['hasta'])) : '-' ?></td>
                                    <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px; text-align: center;"><?= htmlspecialchars($f['horas'] ?? '0') ?>h</td>
                                    <td style="font-weight: 700; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px; text-align: center;"><?= htmlspecialchars($f['calificacion'] ?? '') ?></td>
                                    <td style="border: 1px solid #cbd5e1; padding: 10px; font-size: 0.85rem;"><?= nl2br(htmlspecialchars($f['valoracion_usuario'] ?? '')) ?></td>
                                    <td style="border: 1px solid #cbd5e1; padding: 10px; font-size: 0.85rem;"><?= nl2br(htmlspecialchars($f['observaciones'] ?? '')) ?></td>
                                    <td style="text-align: center; border: 1px solid #cbd5e1; padding: 10px;">
                                        <div style="display: flex; gap: 4px; justify-content: center;">
                                            <button onclick='openModalFormacionTab(<?= json_encode($f) ?>)' style="padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; color: #475569; font-weight: 800; font-size: 0.7rem; cursor: pointer;">Editar</button>
                                            <button onclick="confirmDeleteEntry('formacion', <?= $f['id'] ?>, '<?= addslashes($f['denominacion'] ?? '') ?>')" style="padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fef2f2; color: #b91c1c; font-weight: 800; font-size: 0.7rem; cursor: pointer;">Borrar</button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <div style="margin-bottom: 2rem;">
                        <button onclick="openModalFormacionTab()" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 8px 20px; font-weight: 700; font-size: 0.85rem;">Nueva Acción Formativa</button>
                    </div>

                    <!-- Modal Insertar Formación -->
                    <div id="modalNuevaFormacion" class="modal-overlay">
                        <div class="modal-container" style="max-width: 900px;">
                            <div class="modal-header" style="justify-content: center; position: relative; border-bottom: 2px solid #b91c1c;">
                                <h2 style="color: #b91c1c; font-weight: 900; letter-spacing: 1px;">ACCIÓN FORMATIVA</h2>
                                <button class="modal-close" onclick="closeModal('modalNuevaFormacion')" style="position: absolute; right: 20px;">
                                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                                </button>
                            </div>
                            <div class="modal-body" style="padding: 20px;">
                                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=formacion">
                                    <input type="hidden" name="action" value="add_formacion">
                                    
                                    <table style="width: 100%; border-collapse: collapse; border: 1px solid #cbd5e1; table-layout: fixed; background: white;">
                                        <tr>
                                            <td style="width: 160px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Acción formativa:</td>
                                            <td colspan="3" style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <input type="text" name="denominacion" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                                            </td>
                                        </tr>
                                        <tr>
                                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Fecha desde:</td>
                                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <input type="date" name="desde" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                                            </td>
                                            <td style="width: 160px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Fecha hasta:</td>
                                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <input type="date" name="hasta" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                                            </td>
                                        </tr>
                                        <tr>
                                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Duración (horas):</td>
                                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <input type="number" name="horas" placeholder="0" style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                                            </td>
                                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left;">Calificación:</td>
                                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <input type="text" name="calificacion" style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                                            </td>
                                        </tr>
                                        <tr>
                                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left; vertical-align: top; padding-top: 15px;">Valoración del usuario:</td>
                                            <td colspan="3" style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <textarea name="valoracion_usuario" style="width: 100%; min-height: 80px; padding: 10px; border: 1px solid #1e3a8a; border-radius: 4px; background: #eef2f6; font-family: inherit; box-sizing: border-box; display: block; resize: vertical;"></textarea>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: left; vertical-align: top; padding-top: 15px;">Observaciones:</td>
                                            <td colspan="3" style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                                <textarea name="observaciones" style="width: 100%; min-height: 80px; padding: 10px; border: 1px solid #1e3a8a; border-radius: 4px; background: #eef2f6; font-family: inherit; box-sizing: border-box; display: block; resize: vertical;"></textarea>
                                            </td>
                                        </tr>
                                    </table>

                                    <div style="text-align: center; margin-top: 25px;">
                                        <button type="submit" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px 40px; font-weight: 700; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Añadir Acción Formativa</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
            <div id="tab-perfil" style="<?= $active_tab == 'perfil' ? '' : 'display:none;' ?>">
                <div style="background: white; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">
                    <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=perfil">
                        <input type="hidden" name="action" value="update_perfiles_dept">
                        
                        <!-- DEPARTAMENTOS ASOCIADOS -->
                        <div style="border-bottom: 1px solid #e2e8f0;">
                            <div style="background: #fff; padding: 10px; border-bottom: 2px solid #b91c1c; text-align: center;">
                                <h3 style="color: #b91c1c; margin: 0; font-size: 0.95rem; font-weight: 800; text-transform: uppercase;">DEPARTAMENTOS ASOCIADOS</h3>
                            </div>
                            <div style="padding: 2rem; display: grid; grid-template-columns: repeat(3, 1fr); gap: 1.5rem;">
                                <?php 
                                $depts = ['Tutorial', 'Gestión y Documentación', 'Informática', 'Comercial y Marketing', 'Administración', 'I+D'];
                                foreach($depts as $d): ?>
                                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color: #1e3a8a; font-weight: 700; font-size: 0.9rem;">
                                    <input type="checkbox" name="depts[]" value="<?= $d ?>" <?= in_array($d, $current_depts) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                    <?= $d ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- PERFILES -->
                        <div>
                            <div style="background: #fff; padding: 10px; border-bottom: 2px solid #b91c1c; border-top: 1px solid #e2e8f0; text-align: center;">
                                <h3 style="color: #b91c1c; margin: 0; font-size: 0.95rem; font-weight: 800; text-transform: uppercase;">PERFILES</h3>
                            </div>
                            <div style="padding: 2rem; display: grid; grid-template-columns: repeat(3, 1fr); gap: 1.5rem;">
                                <?php 
                                $perfiles = ['ADMINISTRATIVO', 'COMERCIAL/TELEOPERADOR', 'INFORMÁTICO', 'TUTOR/FORMADOR', 'DIRECTOR', 'RESPONSABLE DE CALIDAD', 'COORDINADOR DE ÁREA'];
                                foreach($perfiles as $p): ?>
                                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color: #1e3a8a; font-weight: 700; font-size: 0.9rem;">
                                    <input type="checkbox" name="perfiles[]" value="<?= $p ?>" <?= in_array($p, $current_perfiles) ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                                    <?= $p ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div style="padding: 2rem; text-align: center; background: #f8fafc; border-top: 1px solid #e2e8f0;">
                            <button type="submit" class="btn-actualizar" style="margin: 0; padding: 10px 40px; font-weight: 800; text-transform: uppercase;">Actualizar</button>
                        </div>
                    </form>
                </div>
            </div>
            <div id="tab-comerciales" style="<?= $active_tab == 'comerciales' ? '' : 'display:none;' ?>">
                <div style="background: white; border: 1px solid #e2e8f0; border-radius: 8px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); padding: 2.5rem; margin-bottom: 2rem;">
                    <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=comerciales">
                        <input type="hidden" name="action" value="update_comerciales">
                        
                        <!-- Fila 1 -->
                        <div style="display: flex; gap: 2rem; flex-wrap: wrap; margin-bottom: 2rem; justify-content: flex-start; align-items: center;">
                            <!-- Fijo -->
                            <div style="flex: 1 1 180px; display: flex; align-items: center; gap: 10px; min-width: 150px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Fijo:</label>
                                <input type="number" step="0.01" name="fijo" value="<?= htmlspecialchars($prof['fijo'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Comisión tramo 1 -->
                            <div style="flex: 1.2 1 250px; display: flex; align-items: center; gap: 10px; min-width: 220px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Comisión tramo 1:</label>
                                <input type="number" step="0.01" name="comision_tramo_1" value="<?= htmlspecialchars($prof['comision_tramo_1'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Alumnos fijo -->
                            <div style="flex: 1.1 1 220px; display: flex; align-items: center; gap: 10px; min-width: 190px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Alumnos fijo:</label>
                                <input type="number" name="alumnos_fijo" value="<?= htmlspecialchars($prof['alumnos_fijo'] ?? '0') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Fecha fijo -->
                            <div style="flex: 1.1 1 210px; display: flex; align-items: center; gap: 10px; min-width: 180px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Fecha fijo:</label>
                                <input type="date" name="fecha_fijo" value="<?= htmlspecialchars($prof['fecha_fijo'] ?? '') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0; font-family: inherit;">
                            </div>
                        </div>

                        <!-- Fila 2 -->
                        <div style="display: flex; gap: 2rem; flex-wrap: wrap; margin-bottom: 2rem; justify-content: flex-start; align-items: center;">
                            <!-- Comisión tramo 2 -->
                            <div style="flex: 1.2 1 250px; display: flex; align-items: center; gap: 10px; min-width: 220px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Comisión tramo 2:</label>
                                <input type="number" step="0.01" name="comision_tramo_2" value="<?= htmlspecialchars($prof['comision_tramo_2'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Tope tramo 2 -->
                            <div style="flex: 1.1 1 230px; display: flex; align-items: center; gap: 10px; min-width: 200px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Tope tramo 2:</label>
                                <input type="number" step="0.01" name="tope_tramo_2" value="<?= htmlspecialchars($prof['tope_tramo_2'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Comisión presenciales -->
                            <div style="flex: 2 1 350px; display: flex; align-items: center; gap: 10px; min-width: 300px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Comisión presenciales:</label>
                                <input type="number" step="0.01" name="comision_presenciales" value="<?= htmlspecialchars($prof['comision_presenciales'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                        </div>

                        <!-- Fila 3 -->
                        <div style="display: flex; gap: 2rem; flex-wrap: wrap; margin-bottom: 2.5rem; justify-content: flex-start; align-items: center;">
                            <!-- Comisión tramo 3 -->
                            <div style="flex: 1.2 1 250px; display: flex; align-items: center; gap: 10px; min-width: 220px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Comisión tramo 3:</label>
                                <input type="number" step="0.01" name="comision_tramo_3" value="<?= htmlspecialchars($prof['comision_tramo_3'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Tope tramo 3 -->
                            <div style="flex: 1.1 1 230px; display: flex; align-items: center; gap: 10px; min-width: 200px;">
                                <label style="font-weight: 700; color: #000; font-size: 0.9rem; white-space: nowrap; margin: 0; padding: 0;">Tope tramo 3:</label>
                                <input type="number" step="0.01" name="tope_tramo_3" value="<?= htmlspecialchars($prof['tope_tramo_3'] ?? '0.00') ?>" style="border: none !important; border-bottom: 2px solid #cbd5e1 !important; background-color: transparent !important; background: transparent !important; border-radius: 0 !important; padding: 4px !important; outline: none; font-size: 0.95rem; font-weight: 600; color: #1e3a8a; box-shadow: none !important; transition: none !important; width: 0; flex: 1; min-width: 0;">
                            </div>
                            
                            <!-- Hueco para mantener la estructura -->
                            <div style="flex: 2 1 350px; min-width: 300px;"></div>
                        </div>

                        <div style="display: flex; justify-content: flex-end; border-top: 1px solid #e2e8f0; padding-top: 1.5rem;">
                            <button type="submit" style="background: #f1f5f9; color: #1e3a8a; border: 1px solid #cbd5e1; border-radius: 4px; padding: 0.6rem 2rem; font-weight: 700; font-size: 0.85rem; cursor: pointer; transition: all 0.2s;" onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
                                Actualizar
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <div id="tab-tareas" style="<?= $active_tab == 'tareas' ? '' : 'display:none;' ?>">
                <div style="background: white; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);">
                    <div style="background: #fff; padding: 12px; border-bottom: 2px solid #b91c1c; text-align: center;">
                        <h3 style="color: #b91c1c; margin: 0; font-size: 1rem; font-weight: 900; text-transform: uppercase; letter-spacing: 1px;">TAREAS</h3>
                    </div>
                    
                    <div style="padding: 1rem; overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; min-width: 1000px; font-size: 0.85rem;">
                            <thead>
                                <tr style="background: #f8fafc; color: #1e3a8a; font-weight: 800; border-bottom: 2px solid #cbd5e1;">
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center;">Expediente</th>
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center;">Nº Acción</th>
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center;">Año</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Ene</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Feb</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Mar</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Abr</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">May</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Jun</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Jul</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Ago</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Sep</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Oct</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Nov</th>
                                    <th style="padding: 8px; border: 1px solid #cbd5e1; text-align: center; width: 40px;">Dic</th>
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center;">Horas impart.</th>
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center;">Horas tutoriz.</th>
                                    <th style="padding: 12px; border: 1px solid #cbd5e1; text-align: center; width: 100px;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($tareas)): ?>
                                    <tr><td colspan="18" style="text-align: center; color: #94a3b8; padding: 2rem;">No hay tareas registradas.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($tareas as $t): ?>
                                    <tr style="border-bottom: 1px solid #e2e8f0; background: #fff;">
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center; font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($t['expediente_id'] ?? '') ?></td>
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center; font-weight: 700; color: #1e3a8a;"><?= htmlspecialchars($t['num_accion'] ?? '') ?></td>
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center;"><?= htmlspecialchars($t['anio'] ?? '') ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_1'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_2'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_3'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_4'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_5'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_6'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_7'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_8'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_9'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_10'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_11'] ?? 0, 0) ?></td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1; text-align: center;"><?= number_format($t['mes_12'] ?? 0, 0) ?></td>
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center; font-weight: 700; color: #1e3a8a;"><?= number_format($t['horas_imparticion'] ?? 0, 1) ?>h</td>
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center; font-weight: 700; color: #1e3a8a;"><?= number_format($t['horas_tutorizacion'] ?? 0, 1) ?>h</td>
                                        <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center;">
                                            <div style="display: flex; gap: 4px; justify-content: center;">
                                                <button onclick='openModalTarea(<?= json_encode($t) ?>)' style="padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; color: #475569; font-weight: 800; font-size: 0.7rem; cursor: pointer;">Editar</button>
                                                <button onclick="confirmDeleteEntry('tareas', <?= $t['id'] ?>, 'Tarea <?= addslashes($t['expediente_id'] ?? '') ?>')" style="padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fef2f2; color: #b91c1c; font-weight: 800; font-size: 0.7rem; cursor: pointer;">Borrar</button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div style="padding: 1.5rem; background: #f8fafc; border-top: 1px solid #e2e8f0;">
                        <button onclick="openModalTarea()" class="btn-actualizar" style="margin: 0; padding: 8px 25px; font-weight: 800; text-transform: uppercase; font-size: 0.85rem;">Nueva Tarea</button>
                    </div>
                </div>

                <!-- Modal Nueva/Editar Tarea -->
                <div id="modalTarea" class="modal-overlay">
                    <div class="modal-container" style="max-width: 900px;">
                        <div class="modal-header" style="background: #fff; border-bottom: 2px solid #b91c1c;">
                            <h2 style="color: #b91c1c; font-weight: 900; text-transform: uppercase;">GESTIÓN DE TAREA</h2>
                            <button class="modal-close" onclick="closeModal('modalTarea')">
                                <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                            </button>
                        </div>
                        <div class="modal-body" style="padding: 2rem;">
                            <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=tareas">
                                <input type="hidden" name="action" value="add_tarea">
                                <table style="width: 100%; border-collapse: collapse; border: 1px solid #cbd5e1; background: white;">
                                    <tr style="background: #f8fafc;">
                                        <td style="padding: 12px; border: 1px solid #cbd5e1; font-weight: 800; color: #1e3a8a; width: 150px;">Expediente:</td>
                                        <td colspan="2" style="padding: 8px; border: 1px solid #cbd5e1;">
                                            <input type="text" name="expediente" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px;">
                                        </td>
                                        <td style="padding: 12px; border: 1px solid #cbd5e1; font-weight: 800; color: #1e3a8a; width: 150px;">Nº Acción:</td>
                                        <td colspan="2" style="padding: 8px; border: 1px solid #cbd5e1;">
                                            <input type="text" name="num_accion" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px;">
                                        </td>
                                        <td style="padding: 12px; border: 1px solid #cbd5e1; font-weight: 800; color: #1e3a8a; width: 100px;">Año:</td>
                                        <td style="padding: 8px; border: 1px solid #cbd5e1;">
                                            <input type="number" name="anio" value="<?= date('Y') ?>" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px;">
                                        </td>
                                    </tr>
                                    <tr>
                                        <td colspan="8" style="background: #e2e8f0; padding: 8px; font-weight: 800; color: #1e3a8a; text-align: center;">HORAS POR MES</td>
                                    </tr>
                                    <tr>
                                        <?php 
                                        $months = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
                                        foreach($months as $i => $m): ?>
                                            <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: center; background: #f8fafc;">
                                                <div style="font-weight: 800; color: #1e3a8a; margin-bottom: 5px;"><?= $m ?></div>
                                                <input type="number" step="0.1" name="mes_<?= $i+1 ?>" value="0" style="width: 50px; border: 1px solid #cbd5e1; padding: 5px; text-align: center; border-radius: 4px;">
                                            </td>
                                            <?php if (($i+1) % 4 == 0 && $i < 11): ?> </tr><tr> <?php endif; ?>
                                        <?php endforeach; ?>
                                    </tr>
                                    <tr style="background: #f8fafc;">
                                        <td colspan="2" style="padding: 12px; border: 1px solid #cbd5e1; font-weight: 800; color: #1e3a8a; text-align: right;">HORAS IMPARTIDAS:</td>
                                        <td colspan="2" style="padding: 8px; border: 1px solid #cbd5e1;">
                                            <input type="number" step="0.1" name="horas_impartidas" value="0" style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; font-weight: 700; color: #1e3a8a;">
                                        </td>
                                        <td colspan="2" style="padding: 12px; border: 1px solid #cbd5e1; font-weight: 800; color: #1e3a8a; text-align: right;">HORAS TUTORIZADAS:</td>
                                        <td colspan="2" style="padding: 8px; border: 1px solid #cbd5e1;">
                                            <input type="number" step="0.1" name="horas_tutorizadas" value="0" style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; font-weight: 700; color: #1e3a8a;">
                                        </td>
                                    </tr>
                                </table>

                                <div style="text-align: center; margin-top: 2rem;">
                                    <button type="submit" class="btn-actualizar" style="margin: 0; padding: 12px 50px; font-weight: 900; text-transform: uppercase; letter-spacing: 1px;">Guardar Tarea</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </main>
</div>

    <!-- MODAL: Subir Documentos Profesorado -->
    <div class="modal-overlay" id="modalDocumentos">
        <div class="modal-container" style="max-width: 700px;">
            <div class="modal-header">
                <h2 style="color: var(--label-blue);">Subir Documentación del Profesor</h2>
                <button class="modal-close" onclick="closeModalDocumentos()">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body">
                <!-- Info Profesor -->
                <div style="background: #f1f5f9; padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center;">
                    <div style="color: #b91c1c; font-weight: 800; font-size: 1.1rem;"><?= htmlspecialchars(($trabajador['nombre'] ?? '') . ' ' . ($trabajador['apellidos'] ?? '')) ?></div>
                    <div style="color: #475569; font-weight: 600; font-size: 0.9rem;">NIF: <?= htmlspecialchars($prof['dni'] ?? 'No definido') ?></div>
                </div>

                <form action="api/subir_documento_profesor.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="usuario_id" value="<?= $id ?>">
                    
                    <label style="display: block; font-weight: 700; color: #1e3a8a; font-size: 0.8rem; text-transform: uppercase; margin-bottom: 15px;">Seleccione el tipo de archivo a subir:</label>
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 25px;">
                        <?php 
                        $doc_types = [
                            'ACP' => 'Acreditación profesor',
                            'CNP' => 'Contrato profesor',
                            'CVP' => 'CV profesor',
                            'FVP' => 'FV profesor',
                            'MERP' => 'Méritos',
                            'NIFP' => 'NIF profesor',
                            'OTRO' => 'Otros documentos'
                        ];
                        foreach ($doc_types as $code => $label): ?>
                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; border: 1px solid #e2e8f0; border-radius: 8px; cursor: pointer; transition: background 0.2s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                            <input type="radio" name="tipo_doc" value="<?= $code ?>" required style="width: 18px; height: 18px; accent-color: #1e3a8a;">
                            <span style="font-size: 0.85rem; font-weight: 600; color: #334155;"><?= $label ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="premium-field">
                        <label>Seleccionar Archivo</label>
                        <input type="file" name="documento" required style="width:100%; padding: 20px; border: 2px dashed #cbd5e1; background: #f8fafc; cursor: pointer; box-sizing: border-box;">
                    </div>

                    <button type="submit" class="btn-create-full" style="background: #1e3a8a; margin-top: 1rem;">Aceptar y Subir Archivo</button>
                </form>

                <!-- Guía de Nomenclatura -->
                <div style="margin-top: 30px; padding-top: 20px; border-top: 1px solid #e2e8f0;">
                    <div style="font-weight: 700; color: #1e3a8a; font-size: 0.85rem; margin-bottom: 12px;">Forma de nombrar los archivos (clic para copiar):</div>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
                        <?php 
                        $nif = $prof['dni'] ?? 'NIF';
                        foreach ($doc_types as $code => $label): 
                            $filename = $nif . "-" . $code;
                        ?>
                        <div onclick="copyToClipboard('<?= $filename ?>', this)" style="display: flex; justify-content: space-between; align-items: center; padding: 8px 15px; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; cursor: pointer; transition: all 0.2s;" title="Clic para copiar nombre">
                            <span style="font-size: 0.8rem; color: #64748b; font-weight: 500;"><?= $label ?>:</span>
                            <span style="font-family: monospace; font-weight: 700; color: #1e3a8a;"><?= $filename ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        let docIdToDelete = null;
        let deleteTab = null;

        function openModalDocumentos() {
            document.getElementById('modalDocumentos').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
        function closeModalDocumentos() {
            document.getElementById('modalDocumentos').style.display = 'none';
            document.body.style.overflow = 'auto';
        }
        function copyToClipboard(text, element) {
            navigator.clipboard.writeText(text).then(() => {
                const originalBg = element.style.background;
                element.style.background = '#dcfce7';
                element.style.borderColor = '#22c55e';
                setTimeout(() => {
                    element.style.background = originalBg;
                    element.style.borderColor = '#e2e8f0';
                }, 1000);
            });
        }

        function confirmDelete(id, name) {
            docIdToDelete = id;
            deleteTab = null;
            document.getElementById('deleteItemName').innerText = name;
            document.getElementById('modalConfirmDelete').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function confirmDeleteEntry(tab, entryId, name) {
            deleteTab = tab;
            docIdToDelete = entryId;
            document.getElementById('deleteItemName').innerText = name;
            document.getElementById('modalConfirmDelete').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeConfirmDelete() {
            document.getElementById('modalConfirmDelete').style.display = 'none';
            document.body.style.overflow = 'auto';
            docIdToDelete = null;
            deleteTab = null;
        }

        function ejecutarBorrado() {
            if (docIdToDelete) {
                if (deleteTab) {
                    location.href = 'ficha_trabajador.php?id=<?= $id ?>&del_tab=' + deleteTab + '&del_id=' + docIdToDelete;
                } else {
                    location.href = 'api/eliminar_documento_profesor.php?id=' + docIdToDelete + '&usuario_id=<?= $id ?>';
                }
            }
        }

        function openModal(id) {
            document.getElementById(id).style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        // MODAL FORMACION
        function openModalFormacion(editData = null) {
            const modal = document.getElementById('modalFormacion');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR FORMACIÓN';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_formacion';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.denominacion.value = editData.denominacion;
                form.organismo.value = editData.organismo;
                form.centro.value = editData.centro;
                form.desde.value = editData.desde;
                form.hasta.value = editData.hasta;
                form.horas.value = editData.horas;
                form.querySelector(`input[name="tipo_formacion"][value="${editData.tipo_formacion}"]`).checked = true;
            } else {
                title.innerText = 'INSERTAR FORMACIÓN';
                btn.innerText = 'Añadir Formación';
                form.action.value = 'add_formacion';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            modal.style.display = 'flex';
        }
        function closeModalFormacion() {
            document.getElementById('modalFormacion').style.display = 'none';
        }

        // MODAL EXPERIENCIA
        function openModalExperiencia(editData = null) {
            const modal = document.getElementById('modalExperiencia');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR EXPERIENCIA';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_experiencia';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.empresa.value = editData.empresa;
                form.cargo.value = editData.cargo;
                form.desde.value = editData.desde;
                form.hasta.value = editData.hasta;
                form.tareas.value = editData.tareas;
            } else {
                title.innerText = 'INSERTAR EXPERIENCIA PROFESIONAL';
                btn.innerText = 'Añadir Experiencia';
                form.action.value = 'add_experiencia';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            modal.style.display = 'flex';
        }
        function closeModalExperiencia() {
            document.getElementById('modalExperiencia').style.display = 'none';
        }

        // MODAL IDIOMA
        function openModalIdioma(editData = null) {
            const modal = document.getElementById('modalIdioma');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR IDIOMA';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_idioma';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.idioma.value = editData.idioma;
                form.nivel_hablado.value = editData.nivel_hablado;
                form.nivel_oral.value = editData.nivel_oral;
                form.nivel_escrito.value = editData.nivel_escrito;
                form.nivel_leido.value = editData.nivel_leido;
            } else {
                title.innerText = 'INSERTAR IDIOMA';
                btn.innerText = 'Añadir Idioma';
                form.action.value = 'add_idioma';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            modal.style.display = 'flex';
        }
        function closeModalIdioma() {
            document.getElementById('modalIdioma').style.display = 'none';
        }

        // MODAL INFORMATICA
        function openModalInformatica(editData = null) {
            const modal = document.getElementById('modalInformatica');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR PROGRAMA INFORMÁTICO';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_informatica';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.programa.value = editData.programa;
                form.dominio.value = editData.dominio;
            } else {
                title.innerText = 'INSERTAR PROGRAMA INFORMÁTICO';
                btn.innerText = 'Añadir Programa Informático';
                form.action.value = 'add_informatica';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            modal.style.display = 'flex';
        }
        function closeModalInformatica() {
            document.getElementById('modalInformatica').style.display = 'none';
        }

        function handleSubmitCV(form, modalId) {
            const btn = form.querySelector('button[type="submit"]');
            btn.disabled = true;
            btn.innerText = 'Guardando...';
            // Ocultar modal visualmente antes de que la página refresque
            document.getElementById(modalId).style.display = 'none';
            return true;
        }

        // MODAL ASISTENCIA
        function openModalAsistencia(editData = null) {
            const modal = document.getElementById('modalAsistencia');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR REGISTRO DE ASISTENCIA';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_asistencia';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.fecha_desde.value = editData.fecha_desde;
                form.fecha_hasta.value = editData.fecha_hasta;
                form.tipo.value = editData.tipo;
                form.causa.value = editData.causa;
                form.duracion_dias.value = editData.duracion_dias;
                form.duracion_horas.value = editData.duracion_horas;
                form.observaciones.value = editData.observaciones;
            } else {
                title.innerText = 'INSERTAR REGISTRO DE ASISTENCIA';
                btn.innerText = 'Añadir Registro';
                form.action.value = 'add_asistencia';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            modal.style.display = 'flex';
        }
        function closeModalAsistencia() {
            document.getElementById('modalAsistencia').style.display = 'none';
        }

        // MODAL FORMACION TAB (DEDICADA)
        function openModalFormacionTab(editData = null) {
            const modal = document.getElementById('modalNuevaFormacion');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR ACCIÓN FORMATIVA';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_formacion';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.denominacion.value = editData.denominacion || '';
                form.desde.value = editData.desde || '';
                form.hasta.value = editData.hasta || '';
                form.horas.value = editData.horas || '';
                form.calificacion.value = editData.calificacion || '';
                form.valoracion_usuario.value = editData.valoracion_usuario || '';
                form.observaciones.value = editData.observaciones || '';
            } else {
                title.innerText = 'INSERTAR ACCIÓN FORMATIVA';
                btn.innerText = 'Añadir Acción Formativa';
                form.action.value = 'add_formacion';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            openModal('modalNuevaFormacion');
        }
        // MODAL TAREAS
        function openModalTarea(editData = null) {
            const modal = document.getElementById('modalTarea');
            const form = modal.querySelector('form');
            const title = modal.querySelector('h2');
            const btn = form.querySelector('button[type="submit"]');

            if (editData) {
                title.innerText = 'EDITAR TAREA';
                btn.innerText = 'Guardar Cambios';
                form.action.value = 'edit_tarea';
                if (!form.entry_id) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'entry_id';
                    form.appendChild(hidden);
                }
                form.entry_id.value = editData.id;
                form.expediente.value = editData.expediente_id || '';
                form.num_accion.value = editData.num_accion || '';
                form.anio.value = editData.anio || '';
                for (let i = 1; i <= 12; i++) {
                    form['mes_' + i].value = editData['mes_' + i] || 0;
                }
                form.horas_impartidas.value = editData.horas_imparticion || 0;
                form.horas_tutorizadas.value = editData.horas_tutorizacion || 0;
            } else {
                title.innerText = 'INSERTAR TAREA';
                btn.innerText = 'Guardar Tarea';
                form.action.value = 'add_tarea';
                form.reset();
                if (form.entry_id) form.entry_id.remove();
            }
            openModal('modalTarea');
        }
    </script>
    <!-- MODAL: Confirmar Borrado -->
    <div class="modal-overlay" id="modalConfirmDelete" style="z-index: 3000;">
        <div class="modal-container" style="max-width: 400px; text-align: center;">
            <div class="modal-body" style="padding: 40px 30px;">
                <div style="width: 60px; height: 60px; background: #fee2e2; color: #ef4444; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <svg viewBox="0 0 24 24" width="32" height="32" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
                </div>
                <h3 style="margin: 0 0 10px; color: #1e293b; font-weight: 800; font-size: 1.2rem; text-transform: uppercase;">¿Eliminar registro?</h3>
                <p style="color: #64748b; font-size: 0.9rem; line-height: 1.5; margin-bottom: 30px;">
                    Estás a punto de eliminar <strong id="deleteItemName" style="color: #1e3a8a;"></strong>.<br>
                    Esta acción es <strong>permanente</strong> y no se puede deshacer.
                </p>
                <div style="display: flex; gap: 10px;">
                    <button onclick="closeConfirmDelete()" style="flex: 1; padding: 12px; border: 1px solid #e2e8f0; background: #fff; color: #475569; border-radius: 8px; font-weight: 700; cursor: pointer; text-transform: uppercase; font-size: 0.75rem;">Cancelar</button>
                    <button onclick="ejecutarBorrado()" style="flex: 1; padding: 12px; border: none; background: #ef4444; color: #fff; border-radius: 8px; font-weight: 700; cursor: pointer; text-transform: uppercase; font-size: 0.75rem; box-shadow: 0 4px 12px rgba(239, 68, 68, 0.2);">Sí, eliminar</button>
                </div>
            </div>
        </div>
    </div>
    <!-- MODAL: Añadir Formación -->
    <div class="modal-overlay" id="modalFormacion">
        <div class="modal-container" style="max-width: 850px;">
            <div class="modal-header" style="justify-content: center; position: relative;">
                <h2 style="color: #1e3a8a; font-weight: 900; letter-spacing: 1px;">INSERTAR FORMACIÓN</h2>
                <button class="modal-close" onclick="closeModalFormacion()" style="position: absolute; right: 20px;">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body" style="padding: 20px;">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cv" onsubmit="return handleSubmitCV(this, 'modalFormacion')">
                    <input type="hidden" name="action" value="add_formacion">
                    
                    <div class="formacion-table-grid">
                        <!-- Fila 1: Denominación -->
                        <div class="formacion-label" style="grid-column: span 1;">Denominación:</div>
                        <div class="formacion-input-cell" style="grid-column: span 5;">
                            <input type="text" name="denominacion" required>
                        </div>

                        <!-- Fila 2 y 3: Organismo, Centro y Tipo -->
                        <div class="formacion-label">Organismo:</div>
                        <div class="formacion-input-cell">
                            <input type="text" name="organismo" required>
                        </div>
                        <div class="formacion-label" style="grid-row: span 2; border-left: 1px solid #cbd5e1;">Tipo:</div>
                        <div class="formacion-input-cell formacion-radio-group" style="grid-row: span 2; grid-column: span 3;">
                            <label class="formacion-radio-item">
                                <input type="radio" name="tipo_formacion" value="Académica" checked> Académica
                            </label>
                            <label class="formacion-radio-item">
                                <input type="radio" name="tipo_formacion" value="Complementaria"> Complementaria
                            </label>
                        </div>

                        <div class="formacion-label">Centro:</div>
                        <div class="formacion-input-cell">
                            <input type="text" name="centro" required>
                        </div>

                        <!-- Fila 4: Fechas y Horas -->
                        <div class="formacion-label">Fecha desde:</div>
                        <div class="formacion-input-cell">
                            <input type="date" name="desde" required>
                        </div>
                        <div class="formacion-label" style="justify-content: center; text-align: center; border-left: 1px solid #cbd5e1;">Fecha hasta:</div>
                        <div class="formacion-input-cell">
                            <input type="date" name="hasta" required>
                        </div>
                        <div class="formacion-label" style="justify-content: center; text-align: center; border-left: 1px solid #cbd5e1;">Horas:</div>
                        <div class="formacion-input-cell">
                            <input type="number" name="horas" style="width: 80px;">
                        </div>
                    </div>

                    <div style="text-align: center; margin-top: 25px;">
                        <button type="submit" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px 40px; font-weight: 700; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Añadir Formacion</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- MODAL: Añadir Experiencia Profesional -->
    <div class="modal-overlay" id="modalExperiencia">
        <div class="modal-container" style="max-width: 650px;">
            <div class="modal-header">
                <h2 style="color: var(--label-blue);">INSERTAR EXPERIENCIA PROFESIONAL</h2>
                <button class="modal-close" onclick="closeModalExperiencia()">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cv" onsubmit="return handleSubmitCV(this, 'modalExperiencia')">
                    <input type="hidden" name="action" value="add_experiencia">
                    
                    <div class="form-premium-grid">
                        <div class="form-group" style="grid-column: span 12;">
                            <label>Empresa:</label>
                            <input type="text" name="empresa" required placeholder="Ej: Grupo EFP">
                        </div>
                        
                        <div class="form-group" style="grid-column: span 12;">
                            <label>Cargo:</label>
                            <input type="text" name="cargo" required placeholder="Ej: Consultor de Formación">
                        </div>

                        <div class="form-group" style="grid-column: span 4;">
                            <label>Fecha desde:</label>
                            <input type="date" name="desde" required style="width: 100%;">
                        </div>
                        
                        <div class="form-group" style="grid-column: span 4;">
                            <label>Fecha hasta:</label>
                            <input type="date" name="hasta" required style="width: 100%;">
                        </div>

                        <div class="form-group" style="grid-column: span 12;">
                            <label>Tareas:</label>
                            <textarea name="tareas" style="width: 100%; min-height: 100px; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; font-size: 0.9rem;" placeholder="Describa brevemente sus funciones..."></textarea>
                        </div>
                    </div>

                    <div style="text-align: center; margin-top: 2rem; padding-top: 1.5rem; border-top: 1px solid #e2e8f0;">
                        <button type="submit" class="btn-actualizar" style="margin: 0;">Añadir Experiencia</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- MODAL: Añadir Idioma -->
    <div class="modal-overlay" id="modalIdioma">
        <div class="modal-container" style="max-width: 600px;">
            <div class="modal-header" style="border-bottom: 2px solid #e2e8f0; position: relative;">
                <h2 style="color: #1e3a8a; font-size: 1.1rem; text-transform: uppercase; font-weight: 800; width: 100%; text-align: center; margin: 0;">INSERTAR IDIOMA</h2>
                <button class="modal-close" onclick="closeModalIdioma()" style="position: absolute; right: 20px; top: 50%; transform: translateY(-50%);">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body" style="padding: 0;">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cv" onsubmit="return handleSubmitCV(this, 'modalIdioma')">
                    <input type="hidden" name="action" value="add_idioma">
                    
                    <table style="width: 100%; border-collapse: collapse;">
                        <tr>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff; width: 30%;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Idioma:</label>
                            </td>
                            <td colspan="3" style="padding: 15px; border: 1px solid #cbd5e1; background: #f8fafc;">
                                <input type="text" name="idioma" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px;">
                            </td>
                        </tr>
                        <tr>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Nivel Hablado:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <select name="nivel_hablado" style="width: 100%; border: 2px solid #1e3a8a; padding: 5px; border-radius: 4px; color: #1e3a8a; font-weight: 600;">
                                    <option value="Básico">Básico</option>
                                    <option value="Medio">Medio</option>
                                    <option value="Avanzado">Avanzado</option>
                                    <option value="Nativo">Nativo</option>
                                </select>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff; width: 25%;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Nivel Escrito:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <select name="nivel_escrito" style="width: 100%; border: 2px solid #1e3a8a; padding: 5px; border-radius: 4px; color: #1e3a8a; font-weight: 600;">
                                    <option value="Básico">Básico</option>
                                    <option value="Medio">Medio</option>
                                    <option value="Avanzado">Avanzado</option>
                                    <option value="Nativo">Nativo</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Nivel Oral:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <select name="nivel_oral" style="width: 100%; border: 2px solid #1e3a8a; padding: 5px; border-radius: 4px; color: #1e3a8a; font-weight: 600;">
                                    <option value="Básico">Básico</option>
                                    <option value="Medio">Medio</option>
                                    <option value="Avanzado">Avanzado</option>
                                    <option value="Nativo">Nativo</option>
                                </select>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Nivel Leido:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <select name="nivel_leido" style="width: 100%; border: 2px solid #1e3a8a; padding: 5px; border-radius: 4px; color: #1e3a8a; font-weight: 600;">
                                    <option value="Básico">Básico</option>
                                    <option value="Medio">Medio</option>
                                    <option value="Avanzado">Avanzado</option>
                                    <option value="Nativo">Nativo</option>
                                </select>
                            </td>
                        </tr>
                    </table>

                    <div style="text-align: center; padding: 20px; background: #fff;">
                        <button type="submit" style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #1e3a8a; font-weight: 800; padding: 8px 25px; cursor: pointer; font-size: 1rem; border-radius: 4px;">Añadir Idioma</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- MODAL: Añadir Programa Informático -->
    <div class="modal-overlay" id="modalInformatica">
        <div class="modal-container" style="max-width: 600px;">
            <div class="modal-header" style="border-bottom: 2px solid #e2e8f0; position: relative;">
                <h2 style="color: #1e3a8a; font-size: 1.1rem; text-transform: uppercase; font-weight: 800; width: 100%; text-align: center; margin: 0;">INSERTAR PROGRAMA INFORMÁTICO</h2>
                <button class="modal-close" onclick="closeModalInformatica()" style="position: absolute; right: 20px; top: 50%; transform: translateY(-50%);">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body" style="padding: 0;">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=cv" onsubmit="return handleSubmitCV(this, 'modalInformatica')">
                    <input type="hidden" name="action" value="add_informatica">
                    
                    <table style="width: 100%; border-collapse: collapse;">
                        <tr>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff; width: 30%;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Programa:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #f8fafc;">
                                <input type="text" name="programa" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px;">
                            </td>
                        </tr>
                        <tr>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <label style="color: #1e3a8a; font-weight: 800; font-size: 0.9rem;">Dominio:</label>
                            </td>
                            <td style="padding: 15px; border: 1px solid #cbd5e1; background: #fff;">
                                <select name="dominio" style="width: 100%; border: 2px solid #1e3a8a; padding: 5px; border-radius: 4px; color: #1e3a8a; font-weight: 600; max-width: 150px;">
                                    <option value="Básico">Básico</option>
                                    <option value="Medio">Medio</option>
                                    <option value="Avanzado">Avanzado</option>
                                    <option value="Experto">Experto</option>
                                </select>
                            </td>
                        </tr>
                    </table>

                    <div style="text-align: center; padding: 20px; background: #fff;">
                        <button type="submit" style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #1e3a8a; font-weight: 800; padding: 8px 25px; cursor: pointer; font-size: 1rem; border-radius: 4px;">Añadir Programa Informático</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- MODAL: Añadir Registro Asistencia -->
    <div class="modal-overlay" id="modalAsistencia">
        <div class="modal-container" style="max-width: 700px;">
            <div class="modal-header" style="justify-content: center; position: relative; border-bottom: 2px solid #b91c1c;">
                <h2 style="color: #b91c1c; font-weight: 900; letter-spacing: 1px;">INSERTAR ASISTENCIA</h2>
                <button class="modal-close" onclick="closeModalAsistencia()" style="position: absolute; right: 20px;">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body" style="padding: 20px;">
                <form method="POST" action="ficha_trabajador.php?id=<?= $id ?>&tab=asistencia" onsubmit="return handleSubmitCV(this, 'modalAsistencia')">
                    <input type="hidden" name="action" value="add_asistencia">
                    
                    <table style="width: 100%; border-collapse: collapse; border: 1px solid #cbd5e1; table-layout: fixed; background: white;">
                        <tr>
                            <td style="width: 120px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Desde:</td>
                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <input type="date" name="fecha_desde" required style="width: 100%; border: 1px solid #cbd5e1; padding: 6px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                            </td>
                            <td style="width: 120px; background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Hasta:</td>
                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <input type="date" name="fecha_hasta" required style="width: 100%; border: 1px solid #cbd5e1; padding: 6px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                            </td>
                        </tr>
                        <tr>
                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Días:</td>
                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <input type="number" name="duracion_dias" placeholder="0" style="width: 100%; border: 1px solid #cbd5e1; padding: 6px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                            </td>
                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Horas:</td>
                            <td style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <input type="number" name="duracion_horas" placeholder="0" style="width: 100%; border: 1px solid #cbd5e1; padding: 6px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                            </td>
                        </tr>
                        <tr>
                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Tipo:</td>
                            <td colspan="3" style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <select name="tipo" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; color: #1e3a8a; font-weight: 600; box-sizing: border-box;">
                                    <option value="Vacaciones">Vacaciones</option>
                                    <option value="Horas extra">Horas extra</option>
                                    <option value="Ausencia">Ausencia</option>
                                    <option value="Asuntos Propios">Asuntos Propios</option>
                                    <option value="Baja Médica">Baja Médica</option>
                                    <option value="Formación">Formación</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right;">Causa:</td>
                            <td colspan="3" style="background: #f8fafc; border: 1px solid #cbd5e1; padding: 8px;">
                                <input type="text" name="causa" placeholder="Ej: Fallecimiento familiar, Auditoría..." style="width: 100%; border: 1px solid #cbd5e1; padding: 8px; border-radius: 4px; background: #eef2f6; box-sizing: border-box;">
                            </td>
                        </tr>
                        <tr>
                            <td style="background: #fff; color: #1e3a8a; font-weight: 800; font-size: 0.85rem; padding: 12px; border: 1px solid #cbd5e1; text-align: right; vertical-align: top; padding-top: 15px;">Observaciones:</td>
                            <td colspan="3" style="background: #fff; border: 1px solid #cbd5e1; padding: 8px;">
                                <textarea name="observaciones" style="width: 100%; min-height: 80px; padding: 10px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; font-family: inherit; color: #1e3a8a; font-weight: 500; box-sizing: border-box; display: block; resize: vertical;"></textarea>
                            </td>
                        </tr>
                    </table>

                    <div style="text-align: center; margin-top: 25px;">
                        <button type="submit" class="btn-actualizar" style="margin: 0; background: #eef2f6; color: #1e3a8a; border: 1px solid #cbd5e1; padding: 10px 40px; font-weight: 700; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">Añadir Registro</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL: Enviar Claves de Acceso Intranet -->
    <div class="modal-overlay" id="modalSendKeys" style="display: none; justify-content: center; align-items: center; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 10000; opacity: 0; transition: opacity 0.3s ease;">
        <div class="modal-container" style="max-width: 650px; background: white; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow: hidden; width: 90%; transform: scale(0.9); transition: transform 0.3s ease; box-sizing: border-box; text-align: left;">
            <div class="modal-header" style="border-bottom: 1px solid #e2e8f0; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; box-sizing: border-box;">
                <h2 style="color: #1e3a8a; font-size: 1.1rem; font-weight: 800; margin: 0; display: flex; align-items: center; gap: 8px;">
                    ✉️ Enviar Claves de Acceso a Intranet
                </h2>
                <button type="button" onclick="closeSendKeysModal()" style="background: none; border: none; cursor: pointer; color: #64748b; padding: 4px;">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
                </button>
            </div>
            <div class="modal-body" style="padding: 1.5rem; box-sizing: border-box;">
                <div id="sendKeysError" style="display: none; background: #fee2e2; color: #b91c1c; padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1rem; border-left: 4px solid #ef4444; font-size: 0.85rem; font-weight: 600;"></div>
                
                <form id="sendKeysForm" onsubmit="submitSendKeys(event);">
                    <input type="hidden" name="trabajador_id" value="<?= $id ?>">
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 15px;">
                        <div>
                            <label style="display: block; font-weight: 700; color: #475569; margin-bottom: 5px; font-size: 0.85rem;">Destinatario (Email)</label>
                            <input type="email" name="email" id="sendKeysEmail" value="<?= htmlspecialchars($trabajador['email'] ?? '') ?>" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; font-size: 0.9rem; box-sizing: border-box;">
                        </div>
                        <div>
                            <label style="display: block; font-weight: 700; color: #475569; margin-bottom: 5px; font-size: 0.85rem;">Nombre de Usuario (Log-in)</label>
                            <input type="text" value="<?= htmlspecialchars($trabajador['username'] ?? '') ?>" disabled style="width: 100%; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; font-size: 0.9rem; background: #f1f5f9; color: #64748b; box-sizing: border-box;">
                        </div>
                    </div>

                    <div style="margin-bottom: 15px;">
                        <label style="display: block; font-weight: 700; color: #1e3a8a; margin-bottom: 5px; font-size: 0.85rem;">Contraseña de Acceso (se guardará en el sistema y se enviará por email)</label>
                        <div style="display: flex; gap: 8px; align-items: center;">
                            <input type="text" name="password" id="sendKeysPassword" required placeholder="Escribe o genera una contraseña" style="flex: 1; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; font-size: 0.95rem; font-weight: 600; color: #1e293b; box-sizing: border-box;" oninput="updateKeysEmailBody();">
                            <button type="button" onclick="generateSendKeysPassword()" style="padding: 8px 14px; border-radius: 6px; background: #2563eb; color: white; border: 1px solid #2563eb; cursor: pointer; font-weight: 700; font-size: 0.85rem; display: flex; align-items: center; gap: 4px;">
                                🔑 Generar Nueva
                            </button>
                        </div>
                        <span style="font-size: 0.75rem; color: #059669; font-weight: 600; display: block; margin-top: 4px;">✅ Esta contraseña se guardará en la base de datos y se notificará directamente al usuario.</span>
                    </div>

                    <div style="margin-bottom: 15px;">
                        <label style="display: block; font-weight: 700; color: #475569; margin-bottom: 5px; font-size: 0.85rem;">Asunto del Correo</label>
                        <input type="text" name="subject" id="sendKeysSubject" value="Claves de acceso a la Intranet - Grupo EFP" required style="width: 100%; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 6px; font-size: 0.9rem; box-sizing: border-box;">
                    </div>

                    <div style="margin-bottom: 15px;">
                        <label style="display: block; font-weight: 700; color: #475569; margin-bottom: 5px; font-size: 0.85rem;">Cuerpo del Correo (Editable)</label>
                        <textarea name="body" id="sendKeysBody" rows="8" required style="width: 100%; border: 1px solid #cbd5e1; padding: 10px 12px; border-radius: 6px; font-size: 0.9rem; font-family: monospace; resize: vertical; box-sizing: border-box;"></textarea>
                    </div>

                    <div style="display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; padding-top: 1.25rem; margin-top: 1.25rem; box-sizing: border-box;">
                        <button type="button" onclick="closeSendKeysModal()" style="padding: 8px 16px; border-radius: 6px; background: white; border: 1px solid #cbd5e1; color: #475569; cursor: pointer; font-weight: 600;">Cancelar</button>
                        <button type="submit" id="sendKeysSubmitBtn" style="padding: 8px 24px; border-radius: 6px; background: #0284c7; border: 1px solid #0284c7; color: white; cursor: pointer; font-weight: 700; display: flex; align-items: center; gap: 6px;">
                            🚀 Enviar Correo
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const workerUsername = <?= json_encode($trabajador['username'] ?? '') ?>;
        const workerNombre = <?= json_encode($trabajador['nombre'] ?? '') ?>;
        const workerEmail = <?= json_encode($trabajador['email'] ?? '') ?>;

        function openSendKeysModal() {
            const overlay = document.getElementById('modalSendKeys');
            const container = overlay.querySelector('.modal-container');
            
            // Limpiar errores e inputs y generar siempre contraseña por defecto
            document.getElementById('sendKeysError').style.display = 'none';
            generateSendKeysPassword();
            
            overlay.style.display = 'flex';
            // Force reflow
            overlay.offsetHeight;
            overlay.style.opacity = '1';
            container.style.transform = 'scale(1)';
        }

        function closeSendKeysModal() {
            const overlay = document.getElementById('modalSendKeys');
            const container = overlay.querySelector('.modal-container');
            
            overlay.style.opacity = '0';
            container.style.transform = 'scale(0.9)';
            
            setTimeout(() => {
                overlay.style.display = 'none';
            }, 300);
        }

        function generateSendKeysPassword() {
            const chars = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789";
            let randomPart = "";
            for (let i = 0; i < 6; i++) {
                randomPart += chars.charAt(Math.floor(Math.random() * chars.length));
            }
            const pass = "Efp" + (Math.floor(100 + Math.random() * 900)) + randomPart + "!";
            document.getElementById('sendKeysPassword').value = pass;
            updateKeysEmailBody();
        }

        function updateKeysEmailBody() {
            const passVal = document.getElementById('sendKeysPassword').value.trim();
            const passwordText = passVal ? passVal : '[Pendiente de indicar]';
            
            const bodyText = `Hola ${workerNombre},

Te facilitamos tus credenciales para acceder a la Intranet de Grupo EFP:

Dirección de acceso: https://gestion.grupoefp.es/
Usuario: ${workerUsername}  (o con su email: ${workerEmail})
Contraseña: ${passwordText}

Por favor, guarde estos datos en un lugar seguro. Puede acceder tanto con su nombre de usuario como con su dirección de correo electrónico.

Un saludo,
El equipo de administración.`;

            document.getElementById('sendKeysBody').value = bodyText;
        }

        function submitSendKeys(e) {
            e.preventDefault();
            const btn = document.getElementById('sendKeysSubmitBtn');
            const errDiv = document.getElementById('sendKeysError');
            
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';
            errDiv.style.display = 'none';
            
            const formData = new FormData(document.getElementById('sendKeysForm'));
            
            fetch('api_send_trabajador_keys.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('¡Claves enviadas correctamente por correo electrónico!');
                    closeSendKeysModal();
                } else {
                    errDiv.textContent = data.error || 'Ocurrió un error inesperado al enviar.';
                    errDiv.style.display = 'block';
                    btn.disabled = false;
                    btn.innerHTML = '🚀 Enviar Correo';
                }
            })
            .catch(error => {
                errDiv.textContent = 'Error de conexión con el servidor.';
                errDiv.style.display = 'block';
                btn.disabled = false;
                btn.innerHTML = '🚀 Enviar Correo';
            });
        }

        function syncProfesorMoodle(trabajadorId) {
            if (!confirm('¿Deseas crear o actualizar la cuenta de este profesor en el Aula Virtual Moodle y matricularlo en sus cursos asignados?')) {
                return;
            }
            const btn = document.getElementById('btnSyncProfesorMoodle');
            const originalHtml = btn ? btn.innerHTML : 'Crear/actualizar profesor en Aula Virtual';
            if (btn) {
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sincronizando en Moodle...';
                btn.disabled = true;
            }

            fetch(`api/sync_profesor_moodle.php?id=${trabajadorId}`)
                .then(res => res.json())
                .then(data => {
                    if (btn) {
                        btn.innerHTML = originalHtml;
                        btn.disabled = false;
                    }
                    if (data.success) {
                        alert(`✅ ¡Éxito!\n\n${data.message}`);
                    } else {
                        alert(`❌ Error al sincronizar con Moodle:\n\n${data.error || 'Error desconocido'}`);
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

        function previewImage(input) {
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    const preview = document.getElementById('avatar-preview');
                    if (preview) {
                        preview.innerHTML = '<img src="' + e.target.result + '" alt="Foto Trabajador" style="width: 100%; height: 100%; object-fit: cover;">';
                    }
                }
                reader.readAsDataURL(input.files[0]);
            }
        }

        function syncFotoMoodle(id, type = 'usuario') {
            const btn = document.getElementById('btnSyncFotoMoodle');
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
    </script>
</body>
</html>
