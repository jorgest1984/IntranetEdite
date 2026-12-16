<?php
// gestion_matriculas.php
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_ADMINISTRATIVO])) {
    header("Location: home.php");
    exit();
}

$af_id = (int)($_GET['af_id'] ?? 0);
if (!$af_id) die("ID de Acción Formativa no proporcionado.");

// Obtener datos de la Acción Formativa
$af = $pdo->prepare("SELECT af.*, c.nombre_largo as titulo FROM acciones_formativas af JOIN cursos c ON af.curso_id = c.id WHERE af.id = ?");
$af->execute([$af_id]);
$accion = $af->fetch();

if (!$accion) die("Acción Formativa no encontrada.");

// Obtener todos los grupos asociados a esta Acción Formativa
$stmtGrupos = $pdo->prepare("SELECT * FROM grupos WHERE accion_id = ? ORDER BY CAST(numero_grupo AS UNSIGNED) ASC, id ASC");
$stmtGrupos->execute([$af_id]);
$todos_grupos = $stmtGrupos->fetchAll(PDO::FETCH_ASSOC);

$is_view_pendientes = (isset($_GET['view']) && $_GET['view'] === 'pendientes');

$req_grupo_id = (int)($_GET['grupo_id'] ?? ($_POST['grupo_id'] ?? 0));
$grupo_full = null;

if ($req_grupo_id > 0) {
    foreach ($todos_grupos as $g) {
        if ((int)$g['id'] === $req_grupo_id) {
            $grupo_full = $g;
            break;
        }
    }
}

if (!$grupo_full && !empty($todos_grupos)) {
    $grupo_full = $todos_grupos[0];
}

if (!$grupo_full) {
    // Crear grupo automático para esta acción si no existía ninguno
    $stmt = $pdo->prepare("INSERT INTO grupos (accion_id, numero_grupo, modalidad, horas) VALUES (?, ?, ?, ?)");
    $stmt->execute([$af_id, '1', $accion['modalidad'], $accion['duracion']]);
    $grupo_id = (int)$pdo->lastInsertId();
    require_once 'includes/inspector_helper.php';
    ensure_group_inspector($pdo, $grupo_id, true);
    
    $stmt = $pdo->prepare("SELECT * FROM grupos WHERE id = ?");
    $stmt->execute([$grupo_id]);
    $grupo_full = $stmt->fetch();
    $todos_grupos = [$grupo_full];
} else {
    $grupo_id = (int)$grupo_full['id'];
}

// Obtener alumnos pendientes (inscritos en la Acción Formativa sin grupo asignado)
$stmtPending = $pdo->prepare("
    SELECT m.id as matricula_id, m.estado as matricula_estado, m.fecha_matricula, m.creado_en,
           m.dni_entregado, m.nomina_entregada, m.anexo1_entregado,
           a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni, a.email, a.telefono, a.telefono_empresa,
           a.moodle_user_id, a.plat_usuario,
           e.nombre as empresa_nombre, e.cif as empresa_cif
    FROM matriculas m
    JOIN alumnos a ON m.alumno_id = a.id
    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
    WHERE (m.accion_id = ? OR (m.grupo_id IS NULL AND m.convocatoria_id = ?))
      AND m.grupo_id IS NULL
      AND (m.estado IS NULL OR UPPER(m.estado) != 'BAJA')
    ORDER BY m.id DESC
");
$stmtPending->execute([$af_id, $accion['plan_id']]);
$alumnos_pendientes = $stmtPending->fetchAll(PDO::FETCH_ASSOC);
$cntPendientes = count($alumnos_pendientes);

// Procesar Asignar Alumno Pendiente a un Grupo
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action_asignar_grupo'])) {
    $matricula_id = (int)($_POST['matricula_id'] ?? 0);
    $assign_grupo_id = (int)($_POST['assign_grupo_id'] ?? 0);
    
    try {
        if (!$matricula_id || !$assign_grupo_id) {
            throw new Exception("Debes seleccionar un grupo válido.");
        }
        
        $stmtCheckG = $pdo->prepare("SELECT id, accion_id FROM grupos WHERE id = ? AND accion_id = ?");
        $stmtCheckG->execute([$assign_grupo_id, $af_id]);
        if (!$stmtCheckG->fetch()) {
            throw new Exception("El grupo seleccionado no pertenece a esta Acción Formativa.");
        }
        
        $stmtMat = $pdo->prepare("SELECT alumno_id FROM matriculas WHERE id = ?");
        $stmtMat->execute([$matricula_id]);
        $alId = $stmtMat->fetchColumn();
        if (!$alId) {
            throw new Exception("Matrícula no encontrada.");
        }
        
        $checkHours = validate_plan_hours_limit($pdo, $alId, $assign_grupo_id);
        if (!$checkHours['allowed']) {
            throw new Exception($checkHours['message']);
        }
        
        $pdo->prepare("UPDATE matriculas SET grupo_id = ?, accion_id = ? WHERE id = ?")->execute([$assign_grupo_id, $af_id, $matricula_id]);
        
        header("Location: gestion_matriculas.php?af_id=$af_id&grupo_id=$assign_grupo_id&assigned_success=1");
        exit();
    } catch (Exception $e) {
        $error = "Error al asignar alumno a grupo: " . $e->getMessage();
    }
}

// Procesar Desasignar Alumno de Grupo (mover a Pendiente en Acción Formativa)
if (isset($_GET['desasignar_id'])) {
    $desasignar_id = (int)$_GET['desasignar_id'];
    try {
        $stmtM = $pdo->prepare("
            SELECT m.alumno_id, a.moodle_user_id, af.id_plataforma as af_moodle_id, g.id_plataforma as grupo_moodle_id
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            JOIN grupos g ON m.grupo_id = g.id
            JOIN acciones_formativas af ON g.accion_id = af.id
            WHERE m.id = ? AND m.grupo_id = ?
        ");
        $stmtM->execute([$desasignar_id, $grupo_id]);
        $rowM = $stmtM->fetch(PDO::FETCH_ASSOC);
        
        if ($rowM) {
            if (!empty($rowM['moodle_user_id']) && !empty($rowM['af_moodle_id'])) {
                try {
                    require_once 'includes/moodle_api.php';
                    $moodle = new MoodleAPI($pdo);
                    if ($moodle->isConfigured()) {
                        $moodle->unenrolUser($rowM['moodle_user_id'], $rowM['af_moodle_id']);
                    }
                } catch (Exception $mEx) {}
            }
            
            $pdo->prepare("UPDATE matriculas SET grupo_id = NULL, accion_id = ? WHERE id = ?")->execute([$af_id, $desasignar_id]);
            header("Location: gestion_matriculas.php?af_id=$af_id&view=pendientes&unassigned_success=1");
            exit();
        }
    } catch (Exception $e) {
        $error = "Error al desasignar del grupo: " . $e->getMessage();
    }
}

// Procesar Eliminar Preinscripción Pendiente
if (isset($_GET['remove_pending_id'])) {
    $rem_id = (int)$_GET['remove_pending_id'];
    try {
        $pdo->prepare("DELETE FROM matriculas WHERE id = ? AND accion_id = ? AND grupo_id IS NULL")->execute([$rem_id, $af_id]);
        header("Location: gestion_matriculas.php?af_id=$af_id&view=pendientes&removed=1");
        exit();
    } catch (Exception $e) {
        $error = "Error al eliminar inscripción pendiente: " . $e->getMessage();
    }
}

// Obtener listado de tutores activos
$stmtTutores = $pdo->query("SELECT u.id, CONCAT(u.nombre, ' ', u.apellidos) as nombre, u.email, u.username
                            FROM usuarios u 
                            JOIN roles r ON u.rol_id = r.id 
                            WHERE (r.nombre LIKE '%Tutor%' OR r.nombre LIKE '%Formador%' OR r.nombre LIKE '%Docente%') 
                            AND u.activo = 1
                            ORDER BY u.nombre ASC");
$tutores = $stmtTutores ? $stmtTutores->fetchAll(PDO::FETCH_ASSOC) : [];

// Procesar Guardado y Matriculación de Personal (Tutor e Inspector)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action_save_personal'])) {
    $tutor_id = $_POST['tutor_id'] !== '' ? (int)$_POST['tutor_id'] : null;
    $usuario_gestor = trim($_POST['usuario_gestor'] ?? '');
    $contrasena_gestor = trim($_POST['contrasena_gestor'] ?? '');

    try {
        $pdo->beginTransaction();
        
        // 1. Guardar en la base de datos de la Intranet
        $stmtUpdate = $pdo->prepare("UPDATE grupos 
                                     SET tutor_id = ?, usuario_gestor = ?, contrasena_gestor = ?
                                     WHERE id = ?");
        $stmtUpdate->execute([$tutor_id, $usuario_gestor, $contrasena_gestor, $grupo_id]);
        
        $pdo->commit();
        
        // 2. Intentar matricular y sincronizar en Moodle si está configurado
        $sync_msg = '';
        require_once 'includes/moodle_api.php';
        $moodle = new MoodleAPI($pdo);
        
        if ($moodle->isConfigured()) {
            // El ID del curso Moodle está en el campo de la acción formativa:
            $rawCourseId = $accion['id_plataforma'] ?: ($grupo_full['codigo_plat'] ?? null);
            $courseMoodleId = $rawCourseId ? ($moodle->findCourseId($rawCourseId) ?: (is_numeric($rawCourseId) ? (int)$rawCourseId : null)) : null;
            
            if ($courseMoodleId) {
                if ((string)$courseMoodleId !== (string)($accion['id_plataforma'] ?? '')) {
                    $pdo->prepare("UPDATE acciones_formativas SET id_plataforma = ? WHERE id = ?")->execute([$courseMoodleId, $af_id]);
                }
                $moodleGroupId = !empty($grupo_full['id_plataforma']) && is_numeric($grupo_full['id_plataforma']) ? (int)$grupo_full['id_plataforma'] : null;
                if (!$moodleGroupId) {
                    try {
                        $groupName = !empty($grupo_full['numero_grupo']) ? "GRUPO-" . $grupo_full['numero_grupo'] : "GRUPO-1";
                        $newGrp = $moodle->createGroup($courseMoodleId, $groupName, "Grupo sincronizado desde Intranet");
                        if (isset($newGrp[0]['id'])) {
                            $moodleGroupId = (int)$newGrp[0]['id'];
                            $pdo->prepare("UPDATE grupos SET id_plataforma = ? WHERE id = ?")->execute([$moodleGroupId, $grupo_id]);
                        }
                    } catch (Exception $grpEx) {}
                }

                // Sincronizar tutores seleccionados
                $tutors_synced = [];
                $tutor_ids_to_sync = array_filter([$tutor_id, $tutor_id_2, $tutor_reserva_id]);
                
                foreach ($tutor_ids_to_sync as $tid) {
                    $stmtT = $pdo->prepare("SELECT * FROM usuarios WHERE id = ?");
                    $stmtT->execute([$tid]);
                    $tutor_user = $stmtT->fetch();
                    
                    if ($tutor_user && !empty($tutor_user['email'])) {
                        // Limpiar username
                        $t_username = $tutor_user['username'] ?: strtolower(explode('@', $tutor_user['email'])[0]);
                        $t_username = preg_replace('/[^a-z0-9_.-]/', '', strtolower($t_username));
                        
                        $existingT = $moodle->getUsersByField('email', [$tutor_user['email']]);
                        $moodleTutorId = null;
                        if (!empty($existingT) && isset($existingT['users'][0])) {
                            $moodleTutorId = $existingT['users'][0]['id'];
                        } else {
                            $newT = $moodle->createUser(
                                $t_username,
                                'EditeTutor-2026*',
                                $tutor_user['nombre'],
                                $tutor_user['apellidos'] ?: 'Tutor',
                                $tutor_user['email']
                            );
                            if (isset($newT[0]['id'])) {
                                $moodleTutorId = $newT[0]['id'];
                            }
                        }
                        
                        if ($moodleTutorId) {
                            if (empty($tutor_user['moodle_user_id'])) {
                                $pdo->prepare("UPDATE usuarios SET moodle_user_id = ? WHERE id = ?")->execute([$moodleTutorId, $tid]);
                            }
                            // Enrol tutor as editing teacher (role ID 3)
                            $moodle->enrolUser($moodleTutorId, $courseMoodleId, 3);
                            if (!empty($moodleGroupId)) {
                                $moodle->addUserToGroup((int)$moodleGroupId, (int)$moodleTutorId);
                            }
                            $tutors_synced[] = $tutor_user['nombre'];
                        }
                    }
                }
                
                if (!empty($tutors_synced)) {
                    $sync_msg .= "Tutores matriculados en Moodle: " . implode(', ', $tutors_synced) . ".";
                }
                
                // Sincronizar Inspector del SEPE (Usuario Gestor)
                if (!empty($usuario_gestor)) {
                    $gestorUserId = $moodle->provisionInspector($courseMoodleId, $moodleGroupId, $usuario_gestor, $contrasena_gestor);
                    if ($gestorUserId) {
                        $clean_username = preg_replace('/[^a-z0-9_.-]/', '', strtolower(str_replace(' ', '_', $usuario_gestor)));
                        $sync_msg .= ($sync_msg ? ' ' : '') . "Inspector SEPE ('$clean_username') sincronizado y matriculado en Moodle.";
                    }
                }
            } else {
                $sync_msg .= " (Nota: El curso de Moodle no está creado o vinculado todavía. Los cambios se guardaron en la Intranet local).";
            }
        } else {
            $sync_msg .= " (Nota: Moodle no está configurado. Los cambios se guardaron en la Intranet local).";
        }
        
        $msg = "Personal del grupo actualizado con éxito." . ($sync_msg ? " " . $sync_msg : "");
        header("Location: gestion_matriculas.php?af_id=$af_id&grupo_id=$grupo_id&success_sync=1&sync_msg=" . urlencode($msg));
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = "Error al guardar el personal: " . $e->getMessage();
    }
}

// Procesar Creación Rápida y Matriculación de Alumno Nuevo
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action_quick_create_enrol'])) {
    $nombre = trim($_POST['new_nombre'] ?? '');
    $primer_apellido = trim($_POST['new_primer_apellido'] ?? '');
    $segundo_apellido = trim($_POST['new_segundo_apellido'] ?? '');
    $dni = strtoupper(trim(str_replace([' ', '-', '.'], '', $_POST['new_dni'] ?? '')));
    $email = trim($_POST['new_email'] ?? '');
    $telefono = trim($_POST['new_telefono'] ?? '');

    try {
        if (empty($nombre) || empty($dni)) {
            throw new Exception("El nombre y el DNI son campos obligatorios.");
        }

        // 1. Comprobar si ya existe el alumno por DNI
        $stmtCheck = $pdo->prepare("SELECT * FROM alumnos WHERE REPLACE(REPLACE(REPLACE(dni, ' ', ''), '-', ''), '.', '') = ? LIMIT 1");
        $stmtCheck->execute([$dni]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        // 2. Si no se encontró por DNI y hay email, comprobar si ya existe por email
        if (!$existing && !empty($email)) {
            $stmtCheckEmail = $pdo->prepare("SELECT * FROM alumnos WHERE LOWER(TRIM(email)) = LOWER(?) LIMIT 1");
            $stmtCheckEmail->execute([$email]);
            $existingByEmail = $stmtCheckEmail->fetch(PDO::FETCH_ASSOC);

            if ($existingByEmail) {
                $exDniRaw = strtoupper(trim((string)($existingByEmail['dni'] ?? '')));
                $exDniClean = str_replace([' ', '-', '.'], '', $exDniRaw);
                $esDniProvisional = ($exDniClean === '' || strpos($exDniRaw, 'M-') === 0);

                if ($esDniProvisional || $exDniClean === $dni) {
                    // Es la misma persona (ficha provisional sin DNI real): se reutiliza y completa el DNI
                    $existing = $existingByEmail;
                } else {
                    // Conflicto real: el email pertenece a OTRA persona con DNI distinto -> NO pisar ni duplicar
                    $exNombre = trim(($existingByEmail['nombre'] ?? '') . ' ' . ($existingByEmail['primer_apellido'] ?? '') . ' ' . ($existingByEmail['segundo_apellido'] ?? ''));
                    throw new Exception("Conflicto de email: el correo '{$email}' ya pertenece a otro alumno ({$exNombre}, DNI {$existingByEmail['dni']}). No se ha modificado ni duplicado ese alumno. Revisa el email introducido o corrige la ficha existente.");
                }
            }
        }

        if ($existing) {
            $alumno_id = (int)$existing['id'];
            // Actualizar únicamente campos vacíos o DNI provisional (ej: M-1056), NUNCA sobrescribir un DNI real distinto
            $updates = [];
            $updateParams = [];
            $exDniRaw = strtoupper(trim((string)($existing['dni'] ?? '')));
            if (!empty($dni) && ($exDniRaw === '' || strpos($exDniRaw, 'M-') === 0)) {
                $updates[] = "dni = ?";
                $updateParams[] = $dni;
            }
            if (!empty($nombre) && (empty($existing['nombre']) || $existing['nombre'] === 'Alumno')) {
                $updates[] = "nombre = ?";
                $updateParams[] = $nombre;
            }
            if (!empty($primer_apellido) && (empty($existing['primer_apellido']) || $existing['primer_apellido'] === 'Sin apellido')) {
                $updates[] = "primer_apellido = ?";
                $updateParams[] = $primer_apellido;
            }
            if (!empty($segundo_apellido) && empty($existing['segundo_apellido'])) {
                $updates[] = "segundo_apellido = ?";
                $updateParams[] = $segundo_apellido;
            }
            if (!empty($telefono) && empty($existing['telefono'])) {
                $updates[] = "telefono = ?";
                $updateParams[] = $telefono;
            }
            if (!empty($email) && empty($existing['email'])) {
                $updates[] = "email = ?";
                $updateParams[] = $email;
            }
            if (!empty($updates)) {
                $updateParams[] = $alumno_id;
                $pdo->prepare("UPDATE alumnos SET " . implode(", ", $updates) . " WHERE id = ?")->execute($updateParams);
            }
        } else {
            // Insertar nuevo alumno con control estricto de conflictos (nunca secuestrar otro alumno)
            try {
                $stmtIns = $pdo->prepare("INSERT INTO alumnos (nombre, primer_apellido, segundo_apellido, dni, email, telefono) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$nombre, $primer_apellido, $segundo_apellido, $dni, $email, $telefono]);
                $alumno_id = (int)$pdo->lastInsertId();
            } catch (PDOException $insEx) {
                if ($insEx->getCode() == 23000 || strpos($insEx->getMessage(), '1062') !== false) {
                    // Comprobar si la colisión fue por el mismo DNI o por un email duplicado de otra persona
                    $stmtRecDni = $pdo->prepare("SELECT id FROM alumnos WHERE REPLACE(REPLACE(REPLACE(dni, ' ', ''), '-', ''), '.', '') = ? LIMIT 1");
                    $stmtRecDni->execute([$dni]);
                    $alumno_id = (int)$stmtRecDni->fetchColumn();
                    if (!$alumno_id) {
                        throw new Exception("No se pudo crear el alumno porque el email '{$email}' o el DNI '{$dni}' ya existe asignado a otro alumno en la base de datos.");
                    }
                } else {
                    throw $insEx;
                }
            }
        }

        // Vincular o dar de alta empresa y CIF si se han indicado (sin duplicar)
        $new_empresa_nombre = trim($_POST['new_empresa_nombre'] ?? '');
        $new_empresa_cif = strtoupper(trim($_POST['new_empresa_cif'] ?? ''));
        if (!empty($new_empresa_cif) || !empty($new_empresa_nombre)) {
            require_once 'includes/empresa_helper.php';
            $emp_id = find_or_create_empresa($pdo, $new_empresa_nombre, $new_empresa_cif);
            $pdo->prepare("UPDATE alumnos SET ultima_empresa_id = ? WHERE id = ?")->execute([$emp_id, $alumno_id]);
        }

        if ($alumno_id > 0) {
            $target_grupo_id = !empty($_POST['target_grupo_id']) ? (int)$_POST['target_grupo_id'] : null;
            if ($target_grupo_id) {
                // Evitar duplicar matrícula del mismo alumno en el mismo grupo
                $stmtDupMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
                $stmtDupMat->execute([$alumno_id, $target_grupo_id]);
                if ($stmtDupMat->fetchColumn()) {
                    throw new Exception("Este alumno (DNI {$dni}) ya está matriculado en este grupo. No se ha creado ningún duplicado.");
                }
                $checkHours = validate_plan_hours_limit($pdo, $alumno_id, $target_grupo_id);
                if (!$checkHours['allowed']) {
                    throw new Exception($checkHours['message']);
                }
                $stmtMat = $pdo->prepare("INSERT INTO matriculas (alumno_id, accion_id, grupo_id, convocatoria_id, estado, fecha_matricula) VALUES (?, ?, ?, ?, 'Inscrito', CURDATE())");
                $stmtMat->execute([$alumno_id, $af_id, $target_grupo_id, $accion['plan_id']]);
                header("Location: gestion_matriculas.php?af_id=$af_id&grupo_id=$target_grupo_id&success=1");
            } else {
                $stmtDupPend = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND accion_id = ? AND grupo_id IS NULL LIMIT 1");
                $stmtDupPend->execute([$alumno_id, $af_id]);
                if ($stmtDupPend->fetchColumn()) {
                    throw new Exception("Este alumno (DNI {$dni}) ya está inscrito en la lista de pendientes de esta acción formativa.");
                }
                // Inscribir en la Acción Formativa sin grupo (Pendiente de confirmar documentación)
                $stmtMat = $pdo->prepare("INSERT INTO matriculas (alumno_id, accion_id, grupo_id, convocatoria_id, estado, fecha_matricula) VALUES (?, ?, NULL, ?, 'Inscrito', CURDATE())");
                $stmtMat->execute([$alumno_id, $af_id, $accion['plan_id']]);
                header("Location: gestion_matriculas.php?af_id=$af_id&view=pendientes&success_pending=1");
            }
            exit();
        } else {
            throw new Exception("No se pudo registrar el alumno.");
        }
    } catch (Exception $e) {
        $error = "Error al crear y matricular alumno: " . $e->getMessage();
    }
}

// Procesar Alta de Alumno Existente
if (isset($_POST['add_alumno_id']) || !empty($_POST['student_search_text'])) {
    $alumno_id = (int)($_POST['add_alumno_id'] ?? 0);
    $search_text = trim($_POST['student_search_text'] ?? '');

    try {
        if (!$alumno_id && !empty($search_text)) {
            // Buscar por DNI exacto o nombre exacto si no hay ID
            $stmt = $pdo->prepare("SELECT id FROM alumnos WHERE dni = ? OR CONCAT(nombre, ' ', primer_apellido) = ? LIMIT 1");
            $stmt->execute([$search_text, $search_text]);
            $found = $stmt->fetch();
            if ($found) {
                $alumno_id = $found['id'];
            } else {
                throw new Exception("No se encontró ningún alumno con ese DNI o nombre exacto.");
            }
        }

        if ($alumno_id) {
            $target_grupo_id = !empty($_POST['target_grupo_id']) ? (int)$_POST['target_grupo_id'] : null;
            if ($target_grupo_id) {
                $stmtDupMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
                $stmtDupMat->execute([$alumno_id, $target_grupo_id]);
                if ($stmtDupMat->fetchColumn()) {
                    throw new Exception("Este alumno ya está matriculado en este grupo.");
                }
                $checkHours = validate_plan_hours_limit($pdo, $alumno_id, $target_grupo_id);
                if (!$checkHours['allowed']) {
                    throw new Exception($checkHours['message']);
                }
                $stmt = $pdo->prepare("INSERT INTO matriculas (alumno_id, accion_id, grupo_id, convocatoria_id, estado, fecha_matricula) 
                                       VALUES (?, ?, ?, ?, 'Inscrito', CURDATE())");
                $stmt->execute([$alumno_id, $af_id, $target_grupo_id, $accion['plan_id']]);
                header("Location: gestion_matriculas.php?af_id=$af_id&grupo_id=$target_grupo_id&success=1");
            } else {
                $stmtDupPend = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND accion_id = ? AND grupo_id IS NULL LIMIT 1");
                $stmtDupPend->execute([$alumno_id, $af_id]);
                if ($stmtDupPend->fetchColumn()) {
                    throw new Exception("Este alumno ya está en la lista de pendientes de esta acción formativa.");
                }
                $stmt = $pdo->prepare("INSERT INTO matriculas (alumno_id, accion_id, grupo_id, convocatoria_id, estado, fecha_matricula) 
                                       VALUES (?, ?, NULL, ?, 'Inscrito', CURDATE())");
                $stmt->execute([$alumno_id, $af_id, $accion['plan_id']]);
                header("Location: gestion_matriculas.php?af_id=$af_id&view=pendientes&success_pending=1");
            }
            exit();
        }
    } catch (Exception $e) { $error = $e->getMessage(); }
}

// Procesar Reactivación de Alumno (Re-matricular en Moodle e Intranet)
if (isset($_GET['reactivar_id'])) {
    $matricula_id = (int)$_GET['reactivar_id'];
    $moodle_error = null;
    $moodle_status = 'skipped';
    
    try {
        $stmtMat = $pdo->prepare("SELECT m.alumno_id, a.moodle_user_id, a.email, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido,
                                          c.nombre_largo as curso_titulo,
                                          af.id_plataforma as af_moodle_id,
                                          c.moodle_id as curso_moodle_id,
                                          g.id_plataforma as grupo_moodle_id
                                  FROM matriculas m 
                                  JOIN alumnos a ON m.alumno_id = a.id
                                  JOIN grupos g ON m.grupo_id = g.id
                                  JOIN acciones_formativas af ON g.accion_id = af.id
                                  LEFT JOIN cursos c ON af.curso_id = c.id
                                  WHERE m.id = ? AND m.grupo_id = ?");
        $stmtMat->execute([$matricula_id, $grupo_id]);
        $mat_info = $stmtMat->fetch(PDO::FETCH_ASSOC);

        if ($mat_info) {
            $moodleUserId = $mat_info['moodle_user_id'];
            $courseMoodleId = !empty($mat_info['af_moodle_id']) ? (int)$mat_info['af_moodle_id'] : (int)($mat_info['curso_moodle_id'] ?? 0);
            $groupMoodleId = !empty($mat_info['grupo_moodle_id']) ? (int)$mat_info['grupo_moodle_id'] : null;

            require_once 'includes/moodle_api.php';
            $moodle = new MoodleAPI($pdo);
            if ($moodle->isConfigured() && !empty($moodleUserId) && !empty($courseMoodleId)) {
                try {
                    $moodle->enrolUser($moodleUserId, $courseMoodleId, 5); // Rol student (5)
                    if ($groupMoodleId) {
                        try {
                            $moodle->addUserToGroup($groupMoodleId, $moodleUserId);
                        } catch (Exception $grpEx) {}
                    }
                    $moodle_status = 'success';
                } catch (Exception $moodleEx) {
                    $moodle_error = $moodleEx->getMessage();
                }
            }
            
            $pdo->prepare("UPDATE matriculas SET estado = 'Inscrito' WHERE id = ? AND grupo_id = ?")->execute([$matricula_id, $grupo_id]);
        }
    } catch (Exception $e) {
        $moodle_error = $e->getMessage();
    }
    
    header("Location: gestion_matriculas.php?af_id=$af_id&grupo_id=$grupo_id&success_sync=1&sync_msg=" . urlencode("Alumno reactivado correctamente e inscrito de nuevo en Moodle."));
    exit();
}

// Procesar Baja de Alumno (Desmatricular de Moodle + Marcar con Franja Roja en Intranet)
if (isset($_GET['remove_id'])) {
    $matricula_id = (int)$_GET['remove_id'];
    $permanent = isset($_GET['permanent']) && $_GET['permanent'] == 1;
    $moodle_error = null;
    $moodle_status = 'skipped';
    
    // Obtener los IDs de Moodle y datos del alumno/curso antes de procesar
    try {
        $stmtMat = $pdo->prepare("SELECT m.alumno_id, a.moodle_user_id, a.email, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido,
                                          c.nombre_largo as curso_titulo,
                                          af.id_plataforma as af_moodle_id,
                                          c.moodle_id as curso_moodle_id,
                                          g.id_plataforma as grupo_moodle_id
                                  FROM matriculas m 
                                  JOIN alumnos a ON m.alumno_id = a.id
                                  JOIN grupos g ON m.grupo_id = g.id
                                  JOIN acciones_formativas af ON g.accion_id = af.id
                                  LEFT JOIN cursos c ON af.curso_id = c.id
                                  WHERE m.id = ? AND m.grupo_id = ?");
        $stmtMat->execute([$matricula_id, $grupo_id]);
        $mat_info = $stmtMat->fetch(PDO::FETCH_ASSOC);

        if ($mat_info) {
            $moodleUserId = $mat_info['moodle_user_id'];
            $email = $mat_info['email'];

            require_once 'includes/moodle_api.php';
            $moodle = new MoodleAPI($pdo);
            if ($moodle->isConfigured()) {
                // Fallback: si no tenemos el moodle_user_id guardado localmente, lo buscamos en Moodle por email o por DNI
                if (empty($moodleUserId)) {
                    if (!empty($email)) {
                        try {
                            $existingUsers = $moodle->getUsersByField('email', [$email]);
                            if (!empty($existingUsers) && isset($existingUsers['users'][0])) {
                                $moodleUserId = $existingUsers['users'][0]['id'];
                                $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$moodleUserId, $mat_info['alumno_id']]);
                            }
                        } catch (Exception $lookupEx) {}
                    }
                    if (empty($moodleUserId) && !empty($mat_info['dni'])) {
                        try {
                            $cleanDni = strtolower(trim(str_replace([' ', '-', '.'], '', $mat_info['dni'])));
                            $existingUsersDni = $moodle->getUsersByField('username', [$cleanDni]);
                            if (!empty($existingUsersDni) && isset($existingUsersDni['users'][0])) {
                                $moodleUserId = $existingUsersDni['users'][0]['id'];
                                $pdo->prepare("UPDATE alumnos SET moodle_user_id = ? WHERE id = ?")->execute([$moodleUserId, $mat_info['alumno_id']]);
                            }
                        } catch (Exception $lookupEx2) {}
                    }
                }

                // Desmatricular de TODOS los IDs de curso asociados (af.id_plataforma y c.moodle_id)
                $courseIdsToUnenrol = array_unique(array_filter([
                    (int)($mat_info['af_moodle_id'] ?? 0),
                    (int)($mat_info['curso_moodle_id'] ?? 0)
                ]));

                if (!empty($moodleUserId) && !empty($courseIdsToUnenrol)) {
                    try {
                        foreach ($courseIdsToUnenrol as $cid) {
                            $moodle->unenrolUser($moodleUserId, $cid);
                        }
                        $moodle_status = 'success';
                    } catch (Exception $moodleEx) {
                        $moodle_error = $moodleEx->getMessage();
                        $moodle_status = 'error';
                    }
                } else {
                    $moodle_status = 'missing_ids';
                }
            }
        }
    } catch (Exception $e) {
        $moodle_error = $e->getMessage();
        $moodle_status = 'error';
    }

    if ($permanent) {
        // Borrado definitivo: Archivar en Papelera y eliminar fila local de matriculas
        try {
            require_once 'includes/Papelera.php';
            Papelera::checkTable($pdo);
            $pdo->beginTransaction();
            $stmtMatClean = $pdo->prepare("SELECT * FROM matriculas WHERE id = ?");
            $stmtMatClean->execute([$matricula_id]);
            $matricula_clean = $stmtMatClean->fetch(PDO::FETCH_ASSOC);

            if ($matricula_clean && $mat_info) {
                $alumno_nombre = trim($mat_info['nombre'] . ' ' . ($mat_info['primer_apellido'] ?? '') . ' ' . ($mat_info['segundo_apellido'] ?? ''));
                $titulo_papelera = $alumno_nombre . " - " . $mat_info['curso_titulo'];
                Papelera::archivar($pdo, 'matriculas', $matricula_id, $titulo_papelera, ['matriculas' => $matricula_clean]);
            }

            $pdo->prepare("DELETE FROM matriculas WHERE id = ? AND grupo_id = ?")->execute([$matricula_id, $grupo_id]);
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $moodle_error = ($moodle_error ? $moodle_error . " | " : "") . "Error al eliminar matrícula local: " . $e->getMessage();
            $moodle_status = 'error';
        }
        $redirectParam = "removed=1";
    } else {
        // Dar de baja: Marcar estado = 'BAJA' y guardar fecha_comunicacion (Se mantiene en la Intranet con la franja roja)
        try {
            $pdo->prepare("UPDATE matriculas SET estado = 'BAJA', fecha_comunicacion = COALESCE(fecha_comunicacion, CURRENT_DATE) WHERE id = ? AND grupo_id = ?")->execute([$matricula_id, $grupo_id]);
        } catch (Exception $e) {
            $moodle_error = ($moodle_error ? $moodle_error . " | " : "") . "Error al marcar baja local: " . $e->getMessage();
        }
        $redirectParam = "baja_marked=1";
    }
    
    $redirectUrl = "gestion_matriculas.php?af_id=$af_id&grupo_id=$grupo_id&$redirectParam&moodle_status=$moodle_status";
    if ($moodle_error) {
        $redirectUrl .= "&error=" . urlencode("Operación procesada con advertencia: " . $moodle_error);
    }
    header("Location: $redirectUrl");
    exit();
}

// Limpieza automática únicamente de cuentas de inspectores/SEPE (no borrar tutores que cursan como alumnos)
try {
    $pdo->prepare("
        DELETE m FROM matriculas m
        JOIN alumnos a ON m.alumno_id = a.id
        WHERE m.grupo_id = ?
        AND (
            a.email LIKE '%@avefp.es'
            OR a.nombre LIKE '%Inspector%'
            OR a.nombre LIKE '%SEPE%'
            OR a.dni LIKE 'e25%'
            OR a.dni LIKE 'e24%'
        )
    ")->execute([$grupo_id]);
} catch (Exception $e) {}

// Auto-sanación columna fecha_abandono si no existe aún
try {
    $colsM = $pdo->query("SHOW COLUMNS FROM matriculas LIKE 'fecha_abandono'")->fetchAll();
    if (empty($colsM)) {
        $pdo->exec("ALTER TABLE matriculas ADD COLUMN `fecha_abandono` DATE DEFAULT NULL");
    }
} catch (Exception $e) {}

// Obtener alumnos matriculados reales (incluye tutores que cursan como alumnos; excluye inspectores/SEPE)
$matriculados = $pdo->prepare("SELECT m.id as matricula_id, m.estado as matricula_estado, m.fecha_abandono, m.fecha_comunicacion, m.envio_claves, m.fecha_claves, a.* 
                               FROM matriculas m 
                               JOIN alumnos a ON m.alumno_id = a.id 
                               WHERE m.grupo_id = ? 
                               AND a.email NOT LIKE '%@avefp.es'
                               AND a.nombre NOT LIKE '%Inspector%'
                               AND a.nombre NOT LIKE '%SEPE%'
                               AND a.dni NOT LIKE 'e25%'
                               AND a.dni NOT LIKE 'e24%'
                               ORDER BY (CASE WHEN UPPER(TRIM(m.estado)) IN ('BAJA', 'BAJA POR COLOCACIÓN', 'ABANDONO', 'CANCELADA', 'ANULADA') THEN 1 ELSE 0 END) ASC, a.nombre ASC, a.primer_apellido ASC, a.segundo_apellido ASC");
$matriculados->execute([$grupo_id]);
$alumnos = $matriculados->fetchAll();

$cntInscritos = 0;
$cntBajas = 0;
$cntAbandonos = 0;
$cntFinalizados = 0;
$cntClavesEnviadas = 0;
$ultimaFechaClaves = null;

foreach ($alumnos as $al_c) {
    $est_upper = strtoupper(trim((string)($al_c['matricula_estado'] ?? '')));
    if (in_array($est_upper, ['BAJA', 'BAJA POR COLOCACIÓN', 'CANCELADA', 'ANULADA'])) {
        $cntBajas++;
    } elseif ($est_upper === 'ABANDONO') {
        $cntAbandonos++;
    } else {
        $cntInscritos++;
        if (in_array($est_upper, ['FINALIZADO', 'FINALIZADA', 'FINALIZADO SOBRANTE'])) {
            $cntFinalizados++;
        }
        if (!empty($al_c['envio_claves'])) {
            $cntClavesEnviadas++;
            if (!empty($al_c['fecha_claves'])) {
                if (!$ultimaFechaClaves || $al_c['fecha_claves'] > $ultimaFechaClaves) {
                    $ultimaFechaClaves = $al_c['fecha_claves'];
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Alumnos - <?= htmlspecialchars($accion['titulo']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .gestion-container { display: grid; grid-template-columns: 1fr 350px; gap: 30px; }
        .student-card {
            background: white;
            padding: 15px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            transition: all 0.2s;
        }
        .student-card:hover { border-color: #3b82f6; transform: translateX(5px); }
        .search-box { position: relative; margin-bottom: 25px; }
        .search-results {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
            z-index: 100;
            max-height: 300px;
            overflow-y: auto;
            display: none;
        }
        .search-item {
            padding: 12px 15px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
        }
        .search-item:hover { background: #eff6ff; }
        .badge-count {
            background: #1e3a8a;
            color: white;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 700;
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/fp_sidebar.php'; ?>
    <main class="main-content">
        <header class="page-header" style="margin-bottom: 30px;">
            <div class="page-title">
                <span style="color: #64748b; font-weight: 700; font-size: 0.75rem; text-transform: uppercase;">Gestión de Matrículas</span>
                <h1 style="margin: 5px 0;"><?= htmlspecialchars($accion['titulo']) ?></h1>
                <p style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <?php if ($is_view_pendientes): ?>
                        <span style="background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; padding: 4px 12px; border-radius: 20px; font-weight: 700; font-size: 0.85rem; display: inline-flex; align-items: center; gap: 6px;">
                            📋 <strong>Alumnos Inscritos en la Acción Formativa (Sin Grupo / Pendientes de Confirmar Documentación)</strong>
                        </span>
                        <span style="font-size: 0.85rem; color: #64748b;">Modalidad: <strong><?= $accion['modalidad'] ?></strong></span>
                    <?php else: ?>
                        <span>
                            Grupo: <strong style="color: #0284c7; font-size: 1.05rem;"><?= htmlspecialchars($grupo_full['numero_grupo'] ? 'Grupo ' . $grupo_full['numero_grupo'] : 'Grupo ID ' . $grupo_id) ?></strong> (ID: <strong><?= $grupo_id ?></strong>) 
                            | Modalidad: <strong><?= $accion['modalidad'] ?></strong>
                            <?php if (!empty($grupo_full['fecha_inicio'])): ?>
                                | Fechas: <strong><?= date('d/m/Y', strtotime($grupo_full['fecha_inicio'])) ?> - <?= date('d/m/Y', strtotime($grupo_full['fecha_fin'])) ?></strong>
                            <?php endif; ?>
                        </span>
                        <?php if ($cntClavesEnviadas > 0): ?>
                            <span style="background: #dcfce7; color: #15803d; border: 1px solid #86efac; padding: 2px 10px; border-radius: 20px; font-weight: 700; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px;" title="Claves enviadas a <?= $cntClavesEnviadas ?> de <?= $cntInscritos ?> alumnos inscritos">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                Claves Enviadas (<?= $cntClavesEnviadas ?>/<?= $cntInscritos ?>)<?= $ultimaFechaClaves ? ' - ' . date('d/m/Y', strtotime($ultimaFechaClaves)) : '' ?>
                            </span>
                        <?php else: ?>
                            <span style="background: #fef3c7; color: #b45309; border: 1px solid #fde68a; padding: 2px 10px; border-radius: 20px; font-weight: 700; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px;">
                                ✉️ Claves pendientes
                            </span>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>

                <div style="display: flex; gap: 8px; margin-top: 10px; align-items: center; flex-wrap: wrap;">
                    <span style="font-size: 0.8rem; font-weight: 700; color: #64748b; text-transform: uppercase;">Grupos / Estado:</span>
                    <?php foreach ($todos_grupos as $tg): ?>
                        <?php 
                            $isActiveG = (!$is_view_pendientes && (int)$tg['id'] === (int)$grupo_id);
                            $stmtCountM = $pdo->prepare("SELECT COUNT(*) FROM matriculas WHERE grupo_id = ? AND (estado IS NULL OR UPPER(estado) != 'BAJA')");
                            $stmtCountM->execute([$tg['id']]);
                            $countM = (int)$stmtCountM->fetchColumn();
                        ?>
                        <a href="gestion_matriculas.php?af_id=<?= $af_id ?>&grupo_id=<?= $tg['id'] ?>" 
                           style="text-decoration: none; padding: 5px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s; <?= $isActiveG ? 'background: #0284c7; color: white; box-shadow: 0 2px 8px rgba(2,132,199,0.35);' : 'background: #e2e8f0; color: #334155;' ?>">
                            📁 Grupo <?= htmlspecialchars($tg['numero_grupo'] ?: $tg['id']) ?>
                            <span style="font-size: 0.75rem; padding: 1px 7px; border-radius: 12px; <?= $isActiveG ? 'background: rgba(255,255,255,0.25); color: white;' : 'background: #cbd5e1; color: #475569;' ?>">
                                <?= $countM ?> alum.
                            </span>
                        </a>
                    <?php endforeach; ?>

                    <a href="gestion_matriculas.php?af_id=<?= $af_id ?>&view=pendientes" 
                       style="text-decoration: none; padding: 5px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s; <?= $is_view_pendientes ? 'background: #ea580c; color: white; box-shadow: 0 2px 8px rgba(234,88,12,0.35);' : ($cntPendientes > 0 ? 'background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa;' : 'background: #e2e8f0; color: #334155;') ?>">
                        📋 Sin Grupo (Pendientes Confirmación)
                        <span style="font-size: 0.75rem; padding: 1px 7px; border-radius: 12px; <?= $is_view_pendientes ? 'background: rgba(255,255,255,0.25); color: white;' : ($cntPendientes > 0 ? 'background: #ea580c; color: white;' : 'background: #cbd5e1; color: #475569;') ?>">
                            <?= $cntPendientes ?>
                        </span>
                    </a>

                    <?php if (!$is_view_pendientes): ?>
                        <a href="relacion_alumnos.php?grupo_id=<?= $grupo_id ?>" style="text-decoration: none; padding: 5px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: 700; background: #10b981; color: white; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 8px rgba(16,185,129,0.3);">
                            📋 Relación Alumnos (Grupo <?= htmlspecialchars($grupo_full['numero_grupo'] ?: $grupo_id) ?>)
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                <?php if (!$is_view_pendientes): ?>
                    <a href="importar_matriculas_rapido.php?af_id=<?= $af_id ?>&grupo_id=<?= $grupo_id ?>" class="btn" style="background: linear-gradient(135deg, #006ce4 0%, #0284c7 100%); color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; font-weight: 800; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; box-shadow: 0 4px 12px rgba(0, 108, 228, 0.25);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>
                        ⚡ Importación Rápida
                    </a>
                    <?php if (has_permission([ROLE_ADMIN])): ?>
                        <a href="papelera.php" class="btn" style="background: #ef4444; color: white; text-decoration:none; padding: 10px 15px; border-radius:8px; font-weight:700; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                            Papelera
                        </a>
                    <?php endif; ?>
                    <button id="btnSyncMoodle" onclick="syncMoodle(<?= $af_id ?>, <?= $grupo_id ?>)" class="btn btn-primary" style="background: #ea580c; border: none; font-size: 0.85rem; padding: 10px 15px; border-radius: 8px;">
                        🚀 Volcar al Aula Virtual
                    </button>
                    <?php if (!empty($alumnos)): ?>
                        <a href="exportar_fundae_alta_xml.php?grupo_id=<?= $grupo_id ?>" target="_blank" class="btn" style="background: #f59e0b; color: white; border: none; font-weight: 700; padding: 10px 15px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; text-decoration: none;">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="18" x2="12" y2="12"></line><line x1="9" y1="15" x2="15" y2="15"></line></svg>
                            Alta FUNDAE (XML)
                        </a>
                        <a href="pdf_contactos_fundae.php?grupo_id=<?= $grupo_id ?>" target="_blank" class="btn" style="background: #ef4444; color: white; border: none; font-weight: 700; padding: 10px 15px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; text-decoration: none;">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><path d="M12 18v-6"></path><path d="M9 15l3 3 3-3"></path></svg>
                            Contactos FUNDAE (PDF)
                        </a>
                        <?php if ($cntClavesEnviadas > 0 && $cntClavesEnviadas >= $cntInscritos): ?>
                            <button type="button" onclick="openMassKeysModal()" class="btn" style="background: #10b981; color: white; border: none; font-weight: 700; padding: 10px 15px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; box-shadow: 0 2px 8px rgba(16,185,129,0.35);" title="Claves ya enviadas a los <?= $cntClavesEnviadas ?> alumnos inscritos. Clic para realizar un reenvío.">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                Claves Masivas Enviadas (<?= $cntClavesEnviadas ?>/<?= $cntInscritos ?>)
                            </button>
                        <?php elseif ($cntClavesEnviadas > 0): ?>
                            <button type="button" onclick="openMassKeysModal()" class="btn" style="background: #0284c7; color: white; border: none; font-weight: 700; padding: 10px 15px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem;" title="Claves enviadas a <?= $cntClavesEnviadas ?> de <?= $cntInscritos ?> alumnos">
                                📨 Envío Masivo Claves (<?= $cntClavesEnviadas ?>/<?= $cntInscritos ?>)
                            </button>
                        <?php else: ?>
                            <button type="button" onclick="openMassKeysModal()" class="btn" style="background: #0284c7; color: white; border: none; font-weight: 700; padding: 10px 15px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem;">
                                📨 Envío Masivo Claves
                            </button>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <a href="acciones_formativas.php?plan_id=<?= $accion['plan_id'] ?>" class="btn" style="background: #f1f5f9; color: #1e3a8a; text-decoration:none; padding: 10px 15px; border-radius:8px; font-weight:700; font-size: 0.85rem;">Volver</a>
            </div>
        </header>

        <?php if (!empty($error) || !empty($_GET['error'])): ?>
            <div class="alert alert-danger" style="background: #fef2f2; color: #991b1b; border-left: 4px solid #ef4444; border: 1px solid #fca5a5; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                <span><?= htmlspecialchars($error ?: $_GET['error']) ?></span>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['assigned_success'])): ?>
            <div class="alert alert-success" style="background: #ecfdf5; color: #065f46; border-left: 4px solid #10b981; border: 1px solid #a7f3d0; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <span>Alumno asignado con éxito al grupo.</span>
            </div>
        <?php elseif (isset($_GET['unassigned_success'])): ?>
            <div class="alert alert-success" style="background: #fff7ed; color: #9a3412; border-left: 4px solid #ea580c; border: 1px solid #fed7aa; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><polyline points="9 14 4 9 9 4"></polyline><path d="M20 20v-7a4 4 0 0 0-4-4H4"></path></svg>
                <span>Alumno quitado del grupo. Ahora se encuentra en la lista de inscritos pendientes de confirmar de esta Acción Formativa.</span>
            </div>
        <?php elseif (isset($_GET['success_pending'])): ?>
            <div class="alert alert-success" style="background: #eff6ff; color: #1e40af; border-left: 4px solid #3b82f6; border: 1px solid #bfdbfe; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <span>Alumno inscrito en la Acción Formativa correctamente (Sin grupo asignado, pendiente de confirmación y documentación).</span>
            </div>
        <?php elseif (isset($_GET['success'])): ?>
            <div class="alert alert-success" style="background: #ecfdf5; color: #065f46; border-left: 4px solid #10b981; border: 1px solid #a7f3d0; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <span>Alumno matriculado correctamente.</span>
            </div>
        <?php elseif (isset($_GET['success_sync'])): ?>
            <div class="alert alert-success" style="background: #ecfdf5; color: #065f46; border-left: 4px solid #10b981; border: 1px solid #a7f3d0; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <span><?= htmlspecialchars($_GET['sync_msg'] ?? 'Sincronización con Moodle realizada correctamente.') ?></span>
            </div>
        <?php elseif (isset($_GET['removed']) && !isset($_GET['error'])): ?>
            <?php
            $moodle_status = $_GET['moodle_status'] ?? '';
            $removed_msg = 'Inscripción eliminada correctamente. El alumno se mantiene en la Intranet.';
            if ($moodle_status === 'success') {
                $removed_msg .= ' También se desmatriculó al alumno de Moodle con éxito.';
            } elseif ($moodle_status === 'missing_ids') {
                $removed_msg .= ' ⚠️ Nota: No se pudo desmatricular del aula virtual porque el alumno no tenía una cuenta de Moodle vinculada.';
            }
            ?>
            <div class="alert alert-success" style="background: #ecfdf5; color: #065f46; border-left: 4px solid #10b981; border: 1px solid #a7f3d0; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <span><?= htmlspecialchars($removed_msg) ?></span>
            </div>
        <?php elseif (isset($_GET['baja_marked'])): ?>
            <?php
            $moodle_status = $_GET['moodle_status'] ?? '';
            $baja_msg = 'El alumno ha sido dado de baja del curso en Moodle y queda marcado en la Intranet con la franja roja (comunicado al principio del curso).';
            if ($moodle_status === 'success') {
                $baja_msg .= ' Se ha desmatriculado correctamente del curso en Moodle.';
            } elseif ($moodle_status === 'missing_ids') {
                $baja_msg .= ' ⚠️ Nota: No tenía cuenta de Moodle vinculada.';
            }
            ?>
            <div class="alert alert-success" style="background: #fef2f2; color: #991b1b; border-left: 4px solid #ef4444; border: 1px solid #fca5a5; padding: 12px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>
                <span><?= htmlspecialchars($baja_msg) ?></span>
            </div>
        <?php endif; ?>

        <div class="gestion-container">
            <?php if ($is_view_pendientes): ?>
                <div class="enrolled-section">
                    <h2 style="font-size: 1.1rem; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        Alumnos Inscritos en la Acción Formativa 
                        <span class="badge-count" style="background: #ea580c;"><?= $cntPendientes ?> Pendientes de Confirmar / Asignar Grupo</span>
                    </h2>
                    
                    <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-left: 4px solid #3b82f6; padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-size: 0.85rem; color: #1e40af; display: flex; align-items: center; gap: 10px;">
                        <span style="font-size: 1.3rem;">ℹ️</span>
                        <span>Estos alumnos están inscritos en la Acción Formativa pero aún <strong>no forman parte de ningún grupo</strong>. Una vez confirmen su participación y envíen la documentación requerida (DNI, Nómina, Anexo 1), selecciona el grupo correspondiente y pulsa <strong>Asignar a Grupo</strong>.</span>
                    </div>

                    <?php if (empty($alumnos_pendientes)): ?>
                        <div style="padding: 40px; text-align: center; background: white; border-radius: 16px; border: 2px dashed #e2e8f0; color: #94a3b8;">
                            No hay alumnos pendientes de asignar a grupo en esta Acción Formativa.
                        </div>
                    <?php else: ?>
                        <?php foreach ($alumnos_pendientes as $ap): ?>
                            <div class="student-card" style="display: flex; justify-content: space-between; align-items: center; padding: 16px; background: white; border-radius: 12px; border: 1px solid #fed7aa; margin-bottom: 12px; box-shadow: 0 2px 6px rgba(0,0,0,0.03);">
                                <div>
                                    <div style="font-weight: 700; color: #1e293b; font-size: 0.95rem; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                        <a href="ficha_alumno.php?id=<?= $ap['alumno_id'] ?>" target="_blank" style="color: #1e293b; text-decoration: none;" onmouseover="this.style.color='#2563eb'" onmouseout="this.style.color='#1e293b'" title="Abrir ficha del alumno">
                                            <?= htmlspecialchars($ap['nombre'] . ' ' . ($ap['primer_apellido'] ?? '') . ' ' . ($ap['segundo_apellido'] ?? '')) ?>
                                        </a>
                                        <span style="font-size: 0.72rem; background: #fef3c7; color: #b45309; border: 1px solid #fde68a; padding: 2px 8px; border-radius: 6px; font-weight: 700;">
                                            📋 Sin Grupo / Pendiente Confirmación
                                        </span>
                                        <?php if (!empty($ap['empresa_nombre'])): ?>
                                            <span style="font-size: 0.72rem; background: #f1f5f9; color: #475569; padding: 2px 7px; border-radius: 6px; font-weight: 600;">
                                                🏢 <?= htmlspecialchars($ap['empresa_nombre']) ?><?= !empty($ap['empresa_cif']) ? ' (' . htmlspecialchars($ap['empresa_cif']) . ')' : '' ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="margin-top: 4px; font-size: 0.8rem; color: #64748b; display: flex; gap: 15px; flex-wrap: wrap;">
                                        <span><strong>DNI:</strong> <?= htmlspecialchars($ap['dni']) ?></span>
                                        <?php if (!empty($ap['email'])): ?>
                                            <span><strong>Email:</strong> <?= htmlspecialchars($ap['email']) ?></span>
                                        <?php endif; ?>
                                        <?php 
                                        $telAp = $ap['telefono'] ?: $ap['telefono_empresa'] ?: '';
                                        if ($telAp): ?>
                                            <span><strong>Tel:</strong> <?= htmlspecialchars($telAp) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($ap['fecha_matricula'])): ?>
                                            <span><strong>Inscrito:</strong> <?= date('d/m/Y', strtotime($ap['fecha_matricula'])) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="margin-top: 8px; display: flex; gap: 8px; align-items: center; font-size: 0.75rem; flex-wrap: wrap;">
                                        <span style="font-weight: 700; color: #475569;">Documentación:</span>
                                        <span style="background: <?= !empty($ap['dni_entregado']) ? '#dcfce7' : '#fee2e2' ?>; color: <?= !empty($ap['dni_entregado']) ? '#166534' : '#991b1b' ?>; padding: 2px 7px; border-radius: 4px; font-weight: 700; border: 1px solid <?= !empty($ap['dni_entregado']) ? '#86efac' : '#fca5a5' ?>;">
                                            <?= !empty($ap['dni_entregado']) ? '✅ DNI' : '❌ DNI' ?>
                                        </span>
                                        <span style="background: <?= ($ap['anexo1_entregado'] === 'SI' || $ap['anexo1_entregado'] == 1) ? '#dcfce7' : '#fee2e2' ?>; color: <?= ($ap['anexo1_entregado'] === 'SI' || $ap['anexo1_entregado'] == 1) ? '#166534' : '#991b1b' ?>; padding: 2px 7px; border-radius: 4px; font-weight: 700; border: 1px solid <?= ($ap['anexo1_entregado'] === 'SI' || $ap['anexo1_entregado'] == 1) ? '#86efac' : '#fca5a5' ?>;">
                                            <?= ($ap['anexo1_entregado'] === 'SI' || $ap['anexo1_entregado'] == 1) ? '✅ Anexo 1' : '❌ Anexo 1' ?>
                                        </span>
                                        <span style="background: <?= !empty($ap['nomina_entregada']) ? '#dcfce7' : '#fee2e2' ?>; color: <?= !empty($ap['nomina_entregada']) ? '#166534' : '#991b1b' ?>; padding: 2px 7px; border-radius: 4px; font-weight: 700; border: 1px solid <?= !empty($ap['nomina_entregada']) ? '#86efac' : '#fca5a5' ?>;">
                                            <?= !empty($ap['nomina_entregada']) ? '✅ Nómina/Justif.' : '❌ Nómina/Justif.' ?>
                                        </span>
                                    </div>
                                </div>
                                <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                                    <!-- Formulario Asignar a Grupo -->
                                    <form method="POST" style="margin: 0; display: inline-flex; align-items: center; gap: 6px;">
                                        <input type="hidden" name="action_asignar_grupo" value="1">
                                        <input type="hidden" name="matricula_id" value="<?= $ap['matricula_id'] ?>">
                                        <select name="assign_grupo_id" style="padding: 7px 10px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 0.82rem; font-weight: 600; background: #f8fafc; font-family: inherit;">
                                            <?php foreach ($todos_grupos as $gOption): ?>
                                                <option value="<?= $gOption['id'] ?>">📁 Grupo <?= htmlspecialchars($gOption['numero_grupo'] ?: $gOption['id']) ?><?= !empty($gOption['fecha_inicio']) ? ' (' . date('d/m/Y', strtotime($gOption['fecha_inicio'])) . ' - ' . date('d/m/Y', strtotime($gOption['fecha_fin'])) . ')' : '' ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn" style="background: #0284c7; color: white; border: none; padding: 7px 14px; border-radius: 6px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; box-shadow: 0 2px 6px rgba(2,132,199,0.25);">
                                            ✅ Asignar a Grupo
                                        </button>
                                    </form>

                                    <!-- Ver / Subir Documentación en Ficha -->
                                    <a href="ficha_alumno.php?id=<?= $ap['alumno_id'] ?>&tab=documentacion" target="_blank" style="background: #2563eb; color: white; border: none; padding: 7px 14px; border-radius: 6px; font-weight: 700; font-size: 0.8rem; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; box-shadow: 0 2px 6px rgba(37,99,235,0.25);" title="Ver o subir documentos para formalizar la admisión">
                                        📁 Subir Documentación
                                    </a>

                                    <!-- Eliminar de Pendientes -->
                                    <a href="?af_id=<?= $af_id ?>&view=pendientes&remove_pending_id=<?= $ap['matricula_id'] ?>" 
                                       onclick="return confirm('¿Eliminar la preinscripción de este alumno en esta Acción Formativa?')"
                                       style="color: #ef4444; padding: 6px; border-radius: 6px; display: inline-flex; align-items: center; justify-content: center; text-decoration: none;"
                                       title="Eliminar preinscripción">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="enrolled-section">
                    <?php if ($cntPendientes > 0): ?>
                        <div style="background: #fff7ed; border: 1px solid #fed7aa; border-left: 4px solid #ea580c; padding: 12px 18px; border-radius: 10px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; gap: 15px; box-shadow: 0 2px 6px rgba(234,88,12,0.06);">
                            <div style="display: flex; align-items: center; gap: 10px; color: #9a3412; font-size: 0.88rem; font-weight: 600;">
                                <span style="font-size: 1.3rem;">📋</span>
                                <span>Hay <strong><?= $cntPendientes ?></strong> alumno(s) inscritos en esta Acción Formativa pendientes de confirmar y asignar a grupo.</span>
                            </div>
                            <a href="gestion_matriculas.php?af_id=<?= $af_id ?>&view=pendientes" style="background: #ea580c; color: white; text-decoration: none; padding: 6px 14px; border-radius: 6px; font-weight: 700; font-size: 0.8rem; white-space: nowrap; box-shadow: 0 2px 6px rgba(234,88,12,0.25);">
                                Ver <?= $cntPendientes ?> Pendientes →
                            </a>
                        </div>
                    <?php endif; ?>

                    <h2 style="font-size: 1.1rem; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        Alumnos Matriculados 
                        <span class="badge-count"><?= $cntInscritos ?> Activos</span>
                        <?php if ($cntFinalizados > 0): ?>
                            <span class="badge-count" style="background: #0284c7;"><?= $cntFinalizados ?> Finalizados</span>
                        <?php endif; ?>
                        <?php if ($cntAbandonos > 0): ?>
                            <span class="badge-count" style="background: #ea580c;"><?= $cntAbandonos ?> Abandonos</span>
                        <?php endif; ?>
                        <?php if ($cntBajas > 0): ?>
                            <span class="badge-count" style="background: #dc2626;"><?= $cntBajas ?> Bajas</span>
                        <?php endif; ?>
                        <?php if ($cntClavesEnviadas > 0): ?>
                            <span class="badge-count" style="background: #10b981; display: inline-flex; align-items: center; gap: 4px;" title="Claves de acceso enviadas por correo electrónico">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                Claves Enviadas (<?= $cntClavesEnviadas ?>/<?= $cntInscritos ?>)
                            </span>
                        <?php else: ?>
                            <span class="badge-count" style="background: #f59e0b;" title="Aún no se ha realizado el envío masivo de claves para este grupo">
                                ✉️ Claves Pendientes
                            </span>
                        <?php endif; ?>
                    </h2>
                    
                    <?php if (empty($alumnos)): ?>
                        <div style="padding: 40px; text-align: center; background: white; border-radius: 16px; border: 2px dashed #e2e8f0; color: #94a3b8;">
                            No hay alumnos matriculados en este curso todavía.
                        </div>
                    <?php else: ?>
                        <?php foreach($alumnos as $a): 
                            $est_raw = trim((string)($a['matricula_estado'] ?? 'Inscrito'));
                            $est_up = strtoupper($est_raw);
                            $isBaja = in_array($est_up, ['BAJA', 'BAJA POR COLOCACIÓN', 'CANCELADA', 'ANULADA']);
                            $isAbandono = ($est_up === 'ABANDONO');
                            $isFinalizado = in_array($est_up, ['FINALIZADO', 'FINALIZADA', 'FINALIZADO SOBRANTE']);
                            $fechaAbanFmt = (!empty($a['fecha_abandono']) && $a['fecha_abandono'] !== '0000-00-00') ? date('d/m/Y', strtotime($a['fecha_abandono'])) : '';
                        ?>
                            <div class="student-card" style="<?= ($isBaja || $isAbandono) ? 'background: #fef2f2; border: 2px solid ' . ($isAbandono ? '#f97316' : '#ef4444') . '; flex-direction: column; align-items: stretch; gap: 10px; padding: 12px 16px; position: relative;' : ($isFinalizado ? 'background: #f0fdf4; border: 1px solid #86efac;' : '') ?>">
                                <?php if ($isBaja || $isAbandono): ?>
                                    <div style="background: <?= $isAbandono ? '#ea580c' : '#dc2626' ?>; color: white; font-weight: 800; font-size: 0.78rem; padding: 6px 12px; border-radius: 8px; display: flex; align-items: center; justify-content: space-between; text-transform: uppercase; letter-spacing: 0.5px; box-shadow: 0 2px 5px rgba(220,38,38,0.2);">
                                        <span style="display: flex; align-items: center; gap: 6px;">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>
                                            <?= $isAbandono ? 'ABANDONO DEL CURSO' : 'DADO DE BAJA EN EL CURSO (' . htmlspecialchars($est_raw) . ')' ?><?= $fechaAbanFmt ? ' - Fecha: ' . $fechaAbanFmt : '' ?>
                                        </span>
                                        <span style="font-size: 0.7rem; font-weight: 600; opacity: 0.95; background: rgba(0,0,0,0.2); padding: 2px 8px; border-radius: 4px;"><?= htmlspecialchars($est_raw) ?></span>
                                    </div>
                                <?php endif; ?>

                                <div style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                                    <div>
                                        <div style="font-weight: 700; color: <?= ($isBaja || $isAbandono) ? '#991b1b' : '#1e293b' ?>; font-size: 0.95rem;">
                                            <a href="ficha_alumno.php?id=<?= $a['id'] ?>" target="_blank" style="color: <?= ($isBaja || $isAbandono) ? '#991b1b' : '#1e293b' ?>; text-decoration: none; transition: color 0.2s;" onmouseover="this.style.color='#2563eb'" onmouseout="this.style.color='<?= ($isBaja || $isAbandono) ? '#991b1b' : '#1e293b' ?>'" title="Abrir ficha del alumno para ver y modificar datos">
                                                <?= htmlspecialchars($a['nombre'] . ' ' . ($a['primer_apellido'] ?? '') . ' ' . ($a['segundo_apellido'] ?? '')) ?>
                                            </a>
                                            <a href="ficha_matricula.php?id=<?= $a['matricula_id'] ?>&active_tab=tab-curso" style="font-size: 0.72rem; background: <?= $isFinalizado ? '#dcfce7' : (($isBaja || $isAbandono) ? '#fee2e2' : '#f1f5f9') ?>; color: <?= $isFinalizado ? '#166534' : (($isBaja || $isAbandono) ? '#991b1b' : '#334155') ?>; border: 1px solid <?= $isFinalizado ? '#86efac' : (($isBaja || $isAbandono) ? '#fca5a5' : '#cbd5e1') ?>; padding: 2px 8px; border-radius: 6px; margin-left: 6px; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 3px;" title="Clic para cambiar estado de la matrícula (Finalizado, Abandono, Baja...)">
                                                <?= $isFinalizado ? '🎓 ' : (($isBaja || $isAbandono) ? '⚠️ ' : '📌 ') ?><?= htmlspecialchars($est_raw) ?>
                                            </a>
                                            <?php if (!empty($a['moodle_user_id'])): ?>
                                                <span style="font-size: 0.72rem; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 2px 7px; border-radius: 6px; margin-left: 6px; font-weight: 700; display: inline-flex; align-items: center; gap: 3px;" title="ID Moodle: <?= $a['moodle_user_id'] ?> | Usuario: <?= htmlspecialchars($a['plat_usuario'] ?? '') ?>">
                                                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                                    Moodle
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($a['envio_claves'])): ?>
                                                <span style="font-size: 0.72rem; background: #dcfce7; color: #15803d; border: 1px solid #86efac; padding: 2px 7px; border-radius: 6px; margin-left: 6px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;" title="Claves de acceso enviadas por correo el <?= !empty($a['fecha_claves']) ? date('d/m/Y', strtotime($a['fecha_claves'])) : '' ?>">
                                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                                    Claves Enviadas <?= !empty($a['fecha_claves']) ? '(' . date('d/m/Y', strtotime($a['fecha_claves'])) . ')' : '' ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="font-size: 0.72rem; background: #fef3c7; color: #b45309; border: 1px solid #fde68a; padding: 2px 7px; border-radius: 6px; margin-left: 6px; font-weight: 700; display: inline-flex; align-items: center; gap: 3px;" title="Claves de acceso aún no enviadas a este alumno">
                                                    ✉️ Pendiente Claves
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <small style="color: <?= ($isBaja || $isAbandono) ? '#b91c1c' : '#64748b' ?>; font-weight: 600;"><?= htmlspecialchars($a['dni']) ?> | <?= htmlspecialchars($a['email']) ?></small>
                                    </div>
                                    <div style="display: flex; gap: 8px; align-items: center;">
                                        <?php if ($isBaja || $isAbandono): ?>
                                            <a href="ficha_matricula.php?id=<?= $a['matricula_id'] ?>&active_tab=tab-curso" style="color: #6366f1; padding: 6px; border-radius: 8px; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none;" title="Editar Matrícula / Estado Curso">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                            </a>
                                            <a href="?af_id=<?= $af_id ?>&grupo_id=<?= $grupo_id ?>&reactivar_id=<?= $a['matricula_id'] ?>" 
                                               onclick="return confirm('¿Reactivar alumno y volver a matricularlo en el curso de Moodle?')"
                                               style="background: #10b981; color: white; padding: 6px 12px; border-radius: 8px; font-weight: 700; font-size: 0.78rem; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;"
                                               title="Reactivar y matricular de nuevo en Moodle">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>
                                                Reactivar
                                            </a>
                                            
                                            <a href="?af_id=<?= $af_id ?>&grupo_id=<?= $grupo_id ?>&remove_id=<?= $a['matricula_id'] ?>&permanent=1" 
                                               onclick="return confirm('¿Enviar esta matrícula a la Papelera y eliminarla del listado definitivo de la Intranet?')"
                                               style="color: #991b1b; padding: 6px; border-radius: 8px; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center;"
                                               title="Eliminar definitivamente (Papelera)">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                            </a>
                                        <?php else: ?>
                                            <!-- Volcar Alumno Individual a Moodle -->
                                            <button type="button" 
                                                    id="btnSyncInd_<?= $a['id'] ?>"
                                                    onclick="syncMoodleAlumno(<?= $af_id ?>, <?= $grupo_id ?>, <?= $a['id'] ?>, <?= $a['matricula_id'] ?>, <?= htmlspecialchars(json_encode($a['nombre'] . ' ' . ($a['primer_apellido'] ?? ''))) ?>)" 
                                                    style="background: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; padding: 5px 10px; border-radius: 8px; font-weight: 700; font-size: 0.78rem; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: all 0.2s;" 
                                                    onmouseover="this.style.background='#ffedd5'; this.style.borderColor='#fed7aa';" 
                                                    onmouseout="this.style.background='#fff7ed'; this.style.borderColor='#ffedd5';" 
                                                    title="<?= !empty($a['moodle_user_id']) ? 'Re-sincronizar este alumno individualmente en Moodle' : 'Volcar este alumno al Aula Virtual (Moodle)' ?>">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>
                                                <?= !empty($a['moodle_user_id']) ? 'Sincronizar Moodle' : 'Volcar a Moodle' ?>
                                            </button>

                                            <!-- Editar Matrícula (Estado Curso, Seguimiento, Doc...) -->
                                            <a href="ficha_matricula.php?id=<?= $a['matricula_id'] ?>&active_tab=tab-curso" style="color: #6366f1; padding: 6px; border-radius: 8px; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none;" title="Editar Matrícula / Estado del Curso (Finalizado, Abandono, Baja...)">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                            </a>

                                            <!-- Enviar Claves Individual -->
                                            <?php 
                                            $hasKeysSent = !empty($a['envio_claves']);
                                            $keysDateStr = !empty($a['fecha_claves']) ? date('d/m/Y', strtotime($a['fecha_claves'])) : '';
                                            $keysTitle = $hasKeysSent ? "Claves ya enviadas el {$keysDateStr}. Clic para reenviar." : "Enviar Claves de Acceso por correo";
                                            ?>
                                            <button type="button" 
                                                    onclick="openSingleKeysModal(<?= $a['matricula_id'] ?>, <?= htmlspecialchars(json_encode($a['nombre'] . ' ' . ($a['primer_apellido'] ?? '') . ' ' . ($a['segundo_apellido'] ?? ''))) ?>, <?= htmlspecialchars(json_encode($a['email'])) ?>, <?= htmlspecialchars(json_encode($a['plat_usuario'] ?? '')) ?>, <?= htmlspecialchars(json_encode($a['plat_clave'] ?? '')) ?>, <?= htmlspecialchars(json_encode($a['dni'] ?? '')) ?>)" 
                                                    style="background: <?= $hasKeysSent ? '#ecfdf5' : 'none' ?>; border: <?= $hasKeysSent ? '1px solid #a7f3d0' : 'none' ?>; border-radius: 6px; cursor: pointer; color: <?= $hasKeysSent ? '#059669' : '#0284c7' ?>; padding: 5px 7px; display: inline-flex; align-items: center; justify-content: center; gap: 3px;" 
                                                    title="<?= htmlspecialchars($keysTitle) ?>">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                                                <?php if ($hasKeysSent): ?>
                                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                                <?php endif; ?>
                                            </button>

                                            <!-- Quitar del Grupo y pasar a Pendiente en Acción Formativa -->
                                            <a href="?af_id=<?= $af_id ?>&grupo_id=<?= $grupo_id ?>&desasignar_id=<?= $a['matricula_id'] ?>" 
                                               onclick="return confirm('¿Quitar a este alumno del Grupo <?= htmlspecialchars($grupo_full['numero_grupo'] ?: $grupo_id) ?> y devolverlo a Inscritos Pendientes de Confirmar en la Acción Formativa?')"
                                               style="color: #ea580c; padding: 6px; border-radius: 8px; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center;"
                                               title="Quitar del Grupo y devolver a Pendientes de Confirmar">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 14 4 9 9 4"></polyline><path d="M20 20v-7a4 4 0 0 0-4-4H4"></path></svg>
                                            </a>
                                            
                                            <!-- Dar de Baja de Moodle y Marcar con Franja Roja -->
                                            <a href="?af_id=<?= $af_id ?>&grupo_id=<?= $grupo_id ?>&remove_id=<?= $a['matricula_id'] ?>" 
                                               onclick="return confirm('¿Dar de baja a este alumno del curso en Moodle? El alumno se desmatriculará de Moodle y se mostrará marcado con la franja roja en el listado.')"
                                               style="color: #ef4444; padding: 6px; border-radius: 8px; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center;"
                                               title="Dar de baja de este curso">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="add-section">
                    <!-- Formulario de Búsqueda -->
                    <div id="searchFormContainer" style="margin-bottom: 25px;">
                        <div class="form-group" style="margin-bottom: 15px; position: relative;">
                            <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a;">DNI o Teléfono:</label>
                            <input type="text" id="searchDni" class="form-control" placeholder="Ej: 12345678X o 612345678" style="width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #e2e8f0;" autocomplete="off">
                            <div id="dniAutocomplete" class="search-results"></div>
                        </div>
                        <div class="form-group" style="margin-bottom: 20px; position: relative;">
                            <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a;">Nombre Completo:</label>
                            <input type="text" id="searchNombre" class="form-control" placeholder="Nombre y apellidos..." style="width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #e2e8f0;" autocomplete="off">
                            <div id="nombreAutocomplete" class="search-results"></div>
                        </div>
                        <button type="button" id="btnBuscar" class="btn btn-primary" style="width: 100%; padding: 12px; border-radius: 8px; background: #1e3a8a; border: none; font-weight: 700;">
                            🔍 Buscar Alumno
                        </button>
                        
                        <div style="margin-top: 12px;">
                            <button type="button" onclick="openNewStudentModal()" class="btn" style="width: 100%; padding: 11px; border-radius: 8px; background: #059669; color: white; border: none; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-size: 0.85rem; cursor: pointer;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                                + Crear Nuevo Alumno e Inscribir
                            </button>
                        </div>
                    </div>

                    <!-- Resultado de Búsqueda -->
                    <div id="searchResultArea" style="display: none; background: white; padding: 20px; border-radius: 12px; border: 2px solid #3b82f6; margin-bottom: 20px; box-shadow: 0 4px 15px rgba(59,130,246,0.1);">
                        <h4 style="margin-top: 0; color: #1e40af; font-size: 0.9rem;">Alumno Encontrado:</h4>
                        <div id="foundStudentInfo" style="margin-bottom: 20px;">
                            <div id="foundName" style="font-weight: 700; color: #1e293b;"></div>
                            <div id="foundDni" style="font-size: 0.85rem; color: #64748b;"></div>
                        </div>
                        
                        <form id="addForm" method="POST">
                            <input type="hidden" name="add_alumno_id" id="selectedAlumnoId">
                            
                            <div style="margin-bottom: 15px; text-align: left;">
                                <label style="font-size: 0.78rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">Asignar a Grupo:</label>
                                <select name="target_grupo_id" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem; font-family: inherit;">
                                    <option value="" selected>📋 Sin grupo (Pendiente Documentación)</option>
                                    <?php foreach ($todos_grupos as $gOpt): ?>
                                        <option value="<?= $gOpt['id'] ?>">📁 Grupo <?= htmlspecialchars($gOpt['numero_grupo'] ?: $gOpt['id']) ?><?= !empty($gOpt['fecha_inicio']) ? ' (' . date('d/m/Y', strtotime($gOpt['fecha_inicio'])) . ' - ' . date('d/m/Y', strtotime($gOpt['fecha_fin'])) . ')' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <button type="submit" class="btn btn-primary" style="width: 100%; padding: 12px; border-radius: 8px; background: #059669; border: none; font-weight: 700;">
                                ✅ Inscribir Alumno
                            </button>
                        </form>
                        
                        <button type="button" onclick="resetSearch()" style="width: 100%; margin-top: 10px; background: none; border: none; color: #64748b; font-size: 0.8rem; cursor: pointer; text-decoration: underline;">
                            Nueva búsqueda
                        </button>
                    </div>

                    <div id="noResultsMsg" style="display: none; background: #fee2e2; color: #b91c1c; padding: 15px; border-radius: 12px; border: 1px solid #fecaca; margin-bottom: 20px; font-size: 0.85rem; text-align: center;">
                        <div style="font-weight: 600; margin-bottom: 8px;">❌ No se encontró ningún alumno con esos datos.</div>
                        <button type="button" onclick="openNewStudentModal()" style="background: #b91c1c; color: white; border: none; padding: 7px 14px; border-radius: 6px; font-weight: 700; font-size: 0.8rem; cursor: pointer;">
                            + Dar de Alta e Inscribir Nuevo
                        </button>
                    </div>

                    <div style="background: #eff6ff; padding: 15px; border-radius: 12px; border: 1px solid #bfdbfe; font-size: 0.8rem; color: #1e40af; margin-bottom: 25px;">
                        <strong>Instrucciones:</strong> Escribe en cualquiera de los campos anteriores para activar la búsqueda predictiva o pulsa en <em>Crear Nuevo Alumno</em> si no está registrado.
                    </div>

                    <?php if (!$is_view_pendientes): ?>
                        <!-- Personal del Grupo (Tutores y SEPE Inspector) -->
                        <div style="background: white; padding: 20px; border-radius: 12px; border: 1px solid #e2e8f0; margin-bottom: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.02);">
                            <h3 style="font-size: 0.95rem; font-weight: 700; color: #1e3a8a; margin-top: 0; margin-bottom: 15px; border-bottom: 1px solid #f1f5f9; padding-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;">👨‍🏫 Personal del Grupo</h3>
                            <form method="POST" action="">
                                <input type="hidden" name="action_save_personal" value="1">
                                
                                <div style="margin-bottom: 12px; text-align: left;">
                                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; text-transform: uppercase; display: block; margin-bottom: 6px;">Tutor del Curso:</label>
                                    <select name="tutor_id" class="form-control" style="width: 100%; padding: 8px 12px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 0.85rem; font-family: inherit;">
                                        <option value="">-- Sin asignar --</option>
                                        <?php foreach ($tutores as $t): ?>
                                            <option value="<?= $t['id'] ?>" <?= ($grupo_full['tutor_id'] ?? '') == $t['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div style="border-top: 1px solid #f1f5f9; margin-top: 15px; padding-top: 10px; margin-bottom: 15px; text-align: left;">
                                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; text-transform: uppercase; display: block; margin-bottom: 5px;">🕵️‍♂️ Inspector SEPE (Usuario Gestor):</label>
                                    
                                    <div style="display: flex; gap: 8px; margin-bottom: 8px;">
                                        <div style="flex: 1;">
                                            <span style="font-size: 0.7rem; font-weight: 600; color: #64748b;">Usuario:</span>
                                            <input type="text" name="usuario_gestor" class="form-control" value="<?= htmlspecialchars($grupo_full['usuario_gestor'] ?? '') ?>" placeholder="Ej: inspector_sepe" style="width: 100%; padding: 6px 8px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 0.8rem; font-family: inherit;">
                                        </div>
                                        <div style="flex: 1;">
                                            <span style="font-size: 0.7rem; font-weight: 600; color: #64748b;">Contraseña:</span>
                                            <input type="text" name="contrasena_gestor" class="form-control" value="<?= htmlspecialchars($grupo_full['contrasena_gestor'] ?? '') ?>" placeholder="Clave..." style="width: 100%; padding: 6px 8px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 0.8rem; font-family: inherit;">
                                        </div>
                                    </div>
                                </div>
                                
                                <button type="submit" class="btn" style="width: 100%; padding: 12px; border-radius: 8px; background: #ea580c; color: white; border: none; font-weight: 700; font-size: 0.85rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px; transition: all 0.2s;">
                                    💾 Guardar y Matricular Personal
                                </button>
                            </form>
                        </div>
                    <?php else: ?>
                        <div style="background: white; padding: 20px; border-radius: 12px; border: 1px solid #e2e8f0; margin-bottom: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.02);">
                            <h3 style="font-size: 0.95rem; font-weight: 700; color: #1e3a8a; margin-top: 0; margin-bottom: 10px; border-bottom: 1px solid #f1f5f9; padding-bottom: 8px; text-transform: uppercase;">📋 Preinscripciones</h3>
                            <p style="font-size: 0.8rem; color: #64748b; line-height: 1.5; margin: 0;">
                                Los alumnos de esta sección están inscritos en la Acción Formativa pero aún no tienen grupo. Al dar de alta nuevos alumnos desde este panel, quedarán guardados como pendientes hasta que confirmen su documentación.
                            </p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>
</div>

<script>
const btnBuscar = document.getElementById('btnBuscar');
const searchDni = document.getElementById('searchDni');
const searchNombre = document.getElementById('searchNombre');
const resultArea = document.getElementById('searchResultArea');
const noResultsMsg = document.getElementById('noResultsMsg');
const foundName = document.getElementById('foundName');
const foundDni = document.getElementById('foundDni');
const selectedIdInput = document.getElementById('selectedAlumnoId');

const dniAutocomplete = document.getElementById('dniAutocomplete');
const nombreAutocomplete = document.getElementById('nombreAutocomplete');

function setupAutocomplete(inputEl, resultsEl, type) {
    let debounceTimer;
    
    inputEl.addEventListener('input', function() {
        clearTimeout(debounceTimer);
        const val = this.value.trim();
        
        if (val.length === 0) {
            resultsEl.innerHTML = '';
            resultsEl.style.display = 'none';
            return;
        }
        
        // Si es búsqueda por DNI y no contiene ningún número, no mostramos resultados predictivos
        if (type === 'dni' && !/\d/.test(val)) {
            resultsEl.innerHTML = '';
            resultsEl.style.display = 'none';
            return;
        }
        
        debounceTimer = setTimeout(() => {
            fetch(`api_buscar_alumnos.php?q=${encodeURIComponent(val)}&type=${type}`)
                .then(r => r.json())
                .then(data => {
                    resultsEl.innerHTML = '';
                    if (data && data.length > 0) {
                        data.forEach(a => {
                            const item = document.createElement('div');
                            item.className = 'search-item';
                            
                            let fullName = `${a.nombre} ${a.primer_apellido || ''}`.trim();
                            let extra = a.dni ? ` (${a.dni})` : '';
                            let tel = a.telefono || a.telefono_empresa || '';
                            if (tel) {
                                extra += ` - 📞 ${tel}`;
                            }
                            item.textContent = `${fullName}${extra}`;
                            
                            item.addEventListener('click', function() {
                                selectStudent(a);
                                resultsEl.innerHTML = '';
                                resultsEl.style.display = 'none';
                            });
                            
                            resultsEl.appendChild(item);
                        });
                        resultsEl.style.display = 'block';
                    } else {
                        resultsEl.innerHTML = '<div class="search-item" style="color: #ef4444; cursor: default; padding: 12px 15px;">No hay coincidencias</div>';
                        resultsEl.style.display = 'block';
                    }
                })
                .catch(err => console.error("Error autocomplete:", err));
        }, 150); // Fast, responsive debounce
    });
    
    // Close dropdown when clicking outside
    document.addEventListener('click', function(e) {
        if (e.target !== inputEl && e.target !== resultsEl && !resultsEl.contains(e.target)) {
            resultsEl.style.display = 'none';
        }
    });
}

function selectStudent(a) {
    foundName.innerText = `${a.nombre} ${a.primer_apellido || ''}`;
    let tel = a.telefono || a.telefono_empresa || '';
    foundDni.innerText = `DNI: ${a.dni || 'N/A'}` + (tel ? ` | Tel: ${tel}` : '');
    selectedIdInput.value = a.id;
    
    resultArea.style.display = 'block';
    document.getElementById('searchFormContainer').style.display = 'none';
    noResultsMsg.style.display = 'none';
}

setupAutocomplete(searchDni, dniAutocomplete, 'dni');
setupAutocomplete(searchNombre, nombreAutocomplete, 'nombre');

btnBuscar.addEventListener('click', function() {
    const dni = searchDni.value.trim();
    const nombre = searchNombre.value.trim();
    
    const q = dni || nombre;
    
    if (q.length === 0) {
        alert("Por favor, introduce el DNI o el nombre para buscar.");
        return;
    }

    this.disabled = true;
    this.innerHTML = "⌛ Buscando...";

    fetch(`api_buscar_alumnos.php?q=${encodeURIComponent(q)}&exact=1`)
        .then(r => r.json())
        .then(data => {
            this.disabled = false;
            this.innerHTML = "🔍 Buscar Alumno";
            
            resultArea.style.display = 'none';
            noResultsMsg.style.display = 'none';

            if (data && data.length > 0) {
                selectStudent(data[0]);
            } else {
                noResultsMsg.style.display = 'block';
            }
        })
        .catch(err => {
            this.disabled = false;
            this.innerHTML = "🔍 Buscar Alumno";
            alert("Error al realizar la búsqueda. Por favor, inténtalo de nuevo.");
            console.error(err);
        });
});

function resetSearch() {
    document.getElementById('searchFormContainer').style.display = 'block';
    resultArea.style.display = 'none';
    noResultsMsg.style.display = 'none';
    searchDni.value = '';
    searchNombre.value = '';
    dniAutocomplete.innerHTML = '';
    nombreAutocomplete.innerHTML = '';
}

function syncMoodle(afId, grupoId) {
    const btn = document.getElementById('btnSyncMoodle');
    const originalText = btn ? btn.innerHTML : '';
    
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '⌛ Sincronizando con Moodle...';
        btn.style.opacity = '0.7';
    }
    
    fetch(`api_sync_moodle.php?id=${afId}&grupo_id=${grupoId}`)
        .then(response => {
            return response.text().then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    throw new Error("Respuesta del servidor no válida: " + text.substring(0, 300));
                }
            });
        })
        .then(data => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
                btn.style.opacity = '1';
            }
            
            if (data.success) {
                alert('✅ Sincronización exitosa:\n\n' + data.message);
                window.location.href = `gestion_matriculas.php?af_id=${afId}&grupo_id=${grupoId}&success_sync=1&sync_msg=${encodeURIComponent(data.message)}`;
            } else {
                alert('❌ Error al sincronizar con Moodle:\n\n' + data.error);
                window.location.href = `gestion_matriculas.php?af_id=${afId}&grupo_id=${grupoId}&error=${encodeURIComponent(data.error)}`;
            }
        })
        .catch(err => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
                btn.style.opacity = '1';
            }
            alert('❌ Error al comunicarse con el servidor:\n\n' + err.message);
            console.error('Sync error:', err);
        });
}

function syncMoodleAlumno(afId, grupoId, alumnoId, matriculaId, nombreAlumno) {
    const btn = document.getElementById(`btnSyncInd_${alumnoId}`);
    const originalText = btn ? btn.innerHTML : '';

    if (!confirm(`¿Deseas matricular y volcar individualmente a "${nombreAlumno}" en el Aula Virtual (Moodle)?`)) {
        return;
    }
    
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '⌛ Volcando...';
        btn.style.opacity = '0.7';
    }
    
    fetch(`api_sync_moodle.php?id=${afId}&grupo_id=${grupoId}&alumno_id=${alumnoId}&matricula_id=${matriculaId}`)
        .then(response => {
            return response.text().then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    throw new Error("Respuesta del servidor no válida: " + text.substring(0, 300));
                }
            });
        })
        .then(data => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
                btn.style.opacity = '1';
            }
            
            if (data.success) {
                alert('✅ ' + data.message);
                window.location.href = `gestion_matriculas.php?af_id=${afId}&grupo_id=${grupoId}&success_sync=1&sync_msg=${encodeURIComponent(data.message)}`;
            } else {
                alert('❌ Error al volcar el alumno en Moodle:\n\n' + data.error);
            }
        })
        .catch(err => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalText;
                btn.style.opacity = '1';
            }
            alert('❌ Error al comunicarse con el servidor:\n\n' + err.message);
            console.error('Sync alumno error:', err);
        });
}

function openNewStudentModal() {
    const modal = document.getElementById('modal-nuevo-alumno');
    if (modal) {
        modal.style.display = 'flex';
        setTimeout(() => {
            const input = document.getElementById('modal_new_nombre');
            if (input) input.focus();
        }, 100);
    }
}

function closeNewStudentModal() {
    const modal = document.getElementById('modal-nuevo-alumno');
    if (modal) {
        modal.style.display = 'none';
    }
}
</script>

<!-- MODAL: Crear Alumno Nuevo y Matricular -->
<div id="modal-nuevo-alumno" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box;">
    <div style="background: white; width: 100%; max-width: 520px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow: hidden; display: flex; flex-direction: column; animation: modalFadeIn 0.3s ease;">
        <div style="background: #1e3a8a; color: white; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center; box-sizing: border-box;">
            <h3 style="margin: 0; font-size: 1.15rem; font-weight: 700; color: white;">➕ Alta y Matriculación de Alumno</h3>
            <button type="button" onclick="closeNewStudentModal()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <form method="POST" style="margin: 0; padding: 1.5rem;">
            <input type="hidden" name="action_quick_create_enrol" value="1">
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; text-align: left;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Nombre: *</label>
                    <input type="text" name="new_nombre" id="modal_new_nombre" required placeholder="Ej: Juan" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">DNI / NIE: *</label>
                    <input type="text" name="new_dni" id="modal_new_dni" required placeholder="12345678X" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
            </div>
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; text-align: left;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Primer Apellido:</label>
                    <input type="text" name="new_primer_apellido" placeholder="Ej: Pérez" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Segundo Apellido:</label>
                    <input type="text" name="new_segundo_apellido" placeholder="Ej: García" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
            </div>
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; text-align: left;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Email:</label>
                    <input type="email" name="new_email" placeholder="alumno@correo.com" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Teléfono:</label>
                    <input type="text" name="new_telefono" placeholder="600000000" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
            </div>
            
            <div style="display: grid; grid-template-columns: 1.5fr 1fr; gap: 12px; margin-bottom: 20px; text-align: left;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #475569; display: block; margin-bottom: 4px;">Empresa:</label>
                    <input type="text" name="new_empresa_nombre" placeholder="Nombre o Razón Social..." style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">CIF Empresa:</label>
                    <input type="text" name="new_empresa_cif" placeholder="Ej: B12345678" maxlength="20" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.9rem; font-weight: 700; text-transform: uppercase;">
                </div>
            </div>
            
            <div style="margin-bottom: 20px; text-align: left; background: #f8fafc; padding: 12px; border-radius: 8px; border: 1px solid #e2e8f0;">
                <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">Asignación de Grupo:</label>
                <select name="target_grupo_id" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-family: inherit; font-size: 0.88rem; background: white; font-weight: 600;">
                    <option value="" selected>📋 Sin grupo (Inscribir en Acción Formativa - Pendiente de Confirmar Documentación)</option>
                    <?php foreach ($todos_grupos as $g_opt): ?>
                        <option value="<?= $g_opt['id'] ?>">📁 Grupo <?= htmlspecialchars($g_opt['numero_grupo'] ?: $g_opt['id']) ?><?= !empty($g_opt['fecha_inicio']) ? ' (' . date('d/m/Y', strtotime($g_opt['fecha_inicio'])) . ' - ' . date('d/m/Y', strtotime($g_opt['fecha_fin'])) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <small style="color: #64748b; font-size: 0.75rem; display: block; margin-top: 4px;">Por defecto se inscribe en la Acción Formativa. Una vez envíe y confirme la documentación, podrás asignarlo al grupo con un solo clic.</small>
            </div>
            
            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closeNewStudentModal()" style="padding: 9px 16px; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 600; cursor: pointer;">Cancelar</button>
                <button type="submit" style="padding: 9px 20px; background: #059669; color: white; border: none; border-radius: 8px; font-weight: 700; cursor: pointer;">💾 Guardar e Inscribir Alumno</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: Enviar Claves Individual -->
<div id="modal-envio-claves-single" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box;">
    <div style="background: white; width: 100%; max-width: 600px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow: hidden; display: flex; flex-direction: column; animation: modalFadeIn 0.3s ease;">
        <div style="background: #1e3a8a; color: white; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center; box-sizing: border-box;">
            <h3 style="margin: 0; font-size: 1.15rem; font-weight: 700; color: white;">📨 Enviar Claves de Acceso a Moodle</h3>
            <button type="button" onclick="closeSingleKeysModal()" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <form id="singleKeysForm" onsubmit="submitSingleKeys(event);" style="margin: 0;">
            <input type="hidden" name="matricula_id" id="single-matricula-id">
            
            <div style="padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem; box-sizing: border-box; text-align: left;">
                <div id="singleKeysError" style="display: none; background: #fee2e2; color: #b91c1c; padding: 0.75rem 1rem; border-radius: 6px; border-left: 4px solid #ef4444; font-size: 0.85rem; font-weight: 600;"></div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; font-size: 0.85rem; box-sizing: border-box;">
                    <div><strong>Alumno:</strong> <span id="s-alumno-nombre">Cargando...</span></div>
                    <div><strong>E-mail:</strong> <span id="s-alumno-email">Cargando...</span></div>
                    <div><strong>Usuario Moodle:</strong> <span id="s-alumno-usuario">Cargando...</span></div>
                    <div><strong>Contraseña:</strong> <span id="s-alumno-clave">Cargando...</span></div>
                </div>
                
                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <label style="font-weight: 600; color: #334155; font-size: 0.85rem;">Asunto del Correo:</label>
                    <input type="text" name="subject" id="s-correo-subject" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; font-family: inherit; font-size: 0.9rem; box-sizing: border-box;" value="Datos de Acceso al Aula Virtual - {curso}">
                </div>
                
                <div style="display: flex; flex-direction: column; gap: 5px;">
                    <label style="font-weight: 600; color: #334155; font-size: 0.85rem;">Cuerpo del Mensaje (Placeholders: {nombre}, {curso}, {url}, {usuario}, {contrasena}):</label>
                    <textarea name="body" id="s-correo-body" style="height: 180px; width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px; font-family: inherit; font-size: 0.85rem; line-height: 1.4; resize: vertical; box-sizing: border-box;">Estimado/a {nombre},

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
            <div style="background: #f1f5f9; padding: 1rem 1.5rem; display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; box-sizing: border-box;">
                <button type="button" onclick="closeSingleKeysModal()" class="btn-modern" style="background: #e2e8f0; color: #475569; border: 1px solid #cbd5e1; font-weight: 600; padding: 0.5rem 1.25rem; border-radius: 6px; cursor: pointer;">Cancelar</button>
                <button type="submit" id="btn-confirm-send-single" class="btn-modern btn-primary-modern" style="background: #2563eb; color: white; border: 1px solid #1d4ed8; font-weight: 600; min-width: 130px; padding: 0.5rem 1.25rem; border-radius: 6px; cursor: pointer;">Enviar Claves</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: Envío Masivo de Claves -->
<div id="modal-envio-claves-mass" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box;">
    <div style="background: white; width: 100%; max-width: 650px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04); overflow: hidden; display: flex; flex-direction: column; animation: modalFadeIn 0.3s ease;">
        <div style="background: #0284c7; color: white; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center; box-sizing: border-box;">
            <h3 style="margin: 0; font-size: 1.15rem; font-weight: 700; color: white;">📨 Envío Masivo de Claves (<?= count($alumnos) ?> alumnos)</h3>
            <button type="button" onclick="closeMassKeysModal()" id="btn-close-mass-modal" style="background: transparent; border: none; color: white; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        
        <div id="mass-setup-view" style="padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem; box-sizing: border-box; text-align: left;">
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label style="font-weight: 600; color: #334155; font-size: 0.85rem;">Asunto del Correo para todos:</label>
                <input type="text" id="m-mass-subject" style="width:100%; padding:8px; border:1px solid #cbd5e1; border-radius:6px; font-family: inherit; font-size: 0.9rem; box-sizing: border-box;" value="Datos de Acceso al Aula Virtual - {curso}">
            </div>
            
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label style="font-weight: 600; color: #334155; font-size: 0.85rem;">Cuerpo del Mensaje (Placeholders: {nombre}, {curso}, {url}, {usuario}, {contrasena}):</label>
                <textarea id="m-mass-body" style="height: 180px; width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px; font-family: inherit; font-size: 0.85rem; line-height: 1.4; resize: vertical; box-sizing: border-box;">Estimado/a {nombre},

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
            
            <div style="background: #f1f5f9; padding: 1rem; border-radius: 8px; font-size: 0.82rem; color: #475569; border-left: 4px solid #0284c7; box-sizing: border-box;">
                ℹ️ Esta acción procesará secuencialmente el envío individual a cada uno de los <strong><?= count($alumnos) ?></strong> alumnos. El proceso es transparente y podrás ver su evolución en tiempo real.
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; padding-top: 1rem; box-sizing: border-box;">
                <button type="button" onclick="closeMassKeysModal()" class="btn-modern" style="background: #e2e8f0; color: #475569; border: 1px solid #cbd5e1; font-weight: 600; padding: 0.5rem 1.25rem; border-radius: 6px; cursor: pointer;">Cancelar</button>
                <button type="button" onclick="startMassSending()" class="btn-modern" style="background: #0284c7; color: white; border: 1px solid #025a87; font-weight: 600; padding: 0.5rem 1.25rem; border-radius: 6px; cursor: pointer;">Iniciar Envío Masivo</button>
            </div>
        </div>

        <div id="mass-progress-view" style="display: none; padding: 1.5rem; flex-direction: column; gap: 1rem; box-sizing: border-box; text-align: left;">
            <div style="font-weight: 700; color: #1e293b; font-size: 1rem;" id="mass-progress-title">Procesando envíos...</div>
            
            <!-- Progress Bar -->
            <div style="width: 100%; height: 16px; background: #e2e8f0; border-radius: 99px; overflow: hidden; position: relative;">
                <div id="mass-progress-bar" style="width: 0%; height: 100%; background: #0284c7; transition: width 0.3s ease;"></div>
            </div>
            <div style="display: flex; justify-content: space-between; font-size: 0.8rem; color: #64748b; font-weight: 600;">
                <span id="mass-progress-pct">0% completado</span>
                <span id="mass-progress-counts">0 / 0 enviados</span>
            </div>

            <!-- Logging Area -->
            <div id="mass-sending-log" style="height: 180px; overflow-y: auto; background: #0f172a; color: #38bdf8; font-family: monospace; font-size: 0.78rem; padding: 10px; border-radius: 8px; border: 1px solid #1e293b; box-sizing: border-box; line-height: 1.5;">
            </div>

            <div style="display: flex; justify-content: flex-end; border-top: 1px solid #e2e8f0; padding-top: 1rem; box-sizing: border-box;">
                <button type="button" id="btn-finish-mass" disabled onclick="location.reload();" class="btn-modern" style="background: #e2e8f0; color: #94a3b8; border: 1px solid #cbd5e1; font-weight: 600; padding: 0.5rem 1.5rem; border-radius: 6px; cursor: not-allowed;">Espere a que termine...</button>
            </div>
        </div>
    </div>
</div>

<script>
    // Inyección de alumnos para uso del bucle de JS
    const alumnosParaEnvio = <?= json_encode($alumnos) ?>;
    
    // Modal Single Claves
    function openSingleKeysModal(matriculaId, nombre, email, usuario, clave, dni) {
        document.getElementById('single-matricula-id').value = matriculaId;
        document.getElementById('s-alumno-nombre').textContent = nombre;
        document.getElementById('s-alumno-email').textContent = email;
        
        const cleanDni = dni ? dni.toLowerCase().replace(/[\s\.-]/g, '') : '';
        const displayUser = usuario || cleanDni || (email ? email.split('@')[0].toLowerCase() : '---');
        const displayClave = clave || (cleanDni ? ('Edite' + dni.replace(/[\s\.-]/g, '') + '!') : 'Efp2026!');
        
        document.getElementById('s-alumno-usuario').textContent = displayUser;
        document.getElementById('s-alumno-clave').textContent = displayClave;
        document.getElementById('singleKeysError').style.display = 'none';
        
        document.getElementById('modal-envio-claves-single').style.display = 'flex';
    }

    function closeSingleKeysModal() {
        document.getElementById('modal-envio-claves-single').style.display = 'none';
    }

    function submitSingleKeys(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-confirm-send-single');
        const originalText = btn.innerHTML;
        const errDiv = document.getElementById('singleKeysError');
        
        btn.disabled = true;
        btn.innerHTML = '⌛ Enviando...';
        errDiv.style.display = 'none';
        
        const formData = new FormData(document.getElementById('singleKeysForm'));
        
        fetch('api_send_matricula_keys.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            if (data.success) {
                alert('¡Claves de acceso enviadas correctamente al alumno!');
                closeSingleKeysModal();
                location.reload();
            } else {
                errDiv.textContent = data.error || 'Ocurrió un error inesperado al enviar.';
                errDiv.style.display = 'block';
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = originalText;
            errDiv.textContent = 'Error de comunicación con el servidor.';
            errDiv.style.display = 'block';
        });
    }

    // Modal Mass Claves
    function openMassKeysModal() {
        if (!alumnosParaEnvio || alumnosParaEnvio.length === 0) {
            alert('No hay alumnos matriculados en este curso para realizar envíos.');
            return;
        }
        document.getElementById('mass-setup-view').style.display = 'flex';
        document.getElementById('mass-progress-view').style.display = 'none';
        document.getElementById('modal-envio-claves-mass').style.display = 'flex';
    }

    function closeMassKeysModal() {
        document.getElementById('modal-envio-claves-mass').style.display = 'none';
    }

    async function startMassSending() {
        // Ocultar modal close button temporalmente para evitar interrupciones
        document.getElementById('btn-close-mass-modal').style.display = 'none';
        document.getElementById('mass-setup-view').style.display = 'none';
        document.getElementById('mass-progress-view').style.display = 'flex';
        
        const subject = document.getElementById('m-mass-subject').value;
        const body = document.getElementById('m-mass-body').value;
        const logArea = document.getElementById('mass-sending-log');
        const progressBar = document.getElementById('mass-progress-bar');
        const progressPct = document.getElementById('mass-progress-pct');
        const progressCounts = document.getElementById('mass-progress-counts');
        const finishBtn = document.getElementById('btn-finish-mass');
        
        logArea.innerHTML = '';
        logArea.innerHTML += `> Iniciando envío masivo para ${alumnosParaEnvio.length} alumnos...\n`;
        
        let successCount = 0;
        let errorCount = 0;
        
        for (let i = 0; i < alumnosParaEnvio.length; i++) {
            const student = alumnosParaEnvio[i];
            const name = student.nombre + ' ' + (student.primer_apellido || '') + ' ' + (student.segundo_apellido || '');
            
            if (student.matricula_estado && student.matricula_estado.toUpperCase() === 'BAJA') {
                logArea.innerHTML += `> [${i+1}/${alumnosParaEnvio.length}] Omitido (Alumno en BAJA): ${name}\n`;
                logArea.scrollTop = logArea.scrollHeight;
                continue;
            }
            
            logArea.innerHTML += `> [${i+1}/${alumnosParaEnvio.length}] Procesando: ${name}... `;
            logArea.scrollTop = logArea.scrollHeight;
            
            const formData = new FormData();
            formData.append('matricula_id', student.matricula_id);
            formData.append('subject', subject);
            formData.append('body', body);
            
            try {
                const response = await fetch('api_send_matricula_keys.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await response.json();
                
                if (data.success) {
                    successCount++;
                    logArea.innerHTML += `<span style="color:#22c55e;">[ÉXITO]</span>\n`;
                } else {
                    errorCount++;
                    logArea.innerHTML += `<span style="color:#ef4444;">[ERROR: ${data.error}]</span>\n`;
                }
            } catch (err) {
                errorCount++;
                logArea.innerHTML += `<span style="color:#ef4444;">[ERROR CONEXIÓN]</span>\n`;
            }
            
            // Actualizar interfaz
            const pct = Math.round(((i + 1) / alumnosParaEnvio.length) * 100);
            progressBar.style.width = `${pct}%`;
            progressPct.textContent = `${pct}% completado`;
            progressCounts.textContent = `${i + 1} / ${alumnosParaEnvio.length} procesados`;
            logArea.scrollTop = logArea.scrollHeight;
        }
        
        logArea.innerHTML += `\n> --- PROCESO COMPLETADO ---\n`;
        logArea.innerHTML += `> Envíos con éxito: ${successCount}\n`;
        logArea.innerHTML += `> Errores / Omisiones: ${errorCount}\n`;
        logArea.scrollTop = logArea.scrollHeight;
        
        document.getElementById('mass-progress-title').textContent = '¡Proceso masivo completado!';
        finishBtn.disabled = false;
        finishBtn.style.background = '#10b981';
        finishBtn.style.color = 'white';
        finishBtn.style.border = '1px solid #059669';
        finishBtn.style.cursor = 'pointer';
        finishBtn.textContent = 'Cerrar y Actualizar';
        document.getElementById('btn-close-mass-modal').style.display = 'block';
    }
</script>
</body>
</html>
