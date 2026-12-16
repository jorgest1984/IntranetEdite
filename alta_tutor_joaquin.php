<?php
// alta_tutor_joaquin.php - Script puntual e idempotente para dar de alta al tutor Joaquín Domínguez Gómez
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD])) {
    http_response_code(403);
    die("Acceso denegado. Solo administradores o coordinadores pueden ejecutar este alta.");
}

// Asegurar columnas opcionales en usuarios
try { $pdo->exec("ALTER TABLE usuarios ADD COLUMN dni VARCHAR(20) DEFAULT NULL AFTER apellidos"); } catch (PDOException $e) {}
try { $pdo->exec("ALTER TABLE usuarios ADD COLUMN moodle_user_id INT DEFAULT NULL"); } catch (PDOException $e) {}

$datos = [
    'username'           => 'joaquin.dominguez',
    'password_intranet'  => 'Docente2026*',
    'password_moodle'    => 'MoodleTemp123!',
    'nombre'             => 'Joaquín',
    'apellido1'          => 'Domínguez',
    'apellido2'          => 'Gómez',
    'apellidos'          => 'Domínguez Gómez',
    'dni'                => '18942607Z',
    'email'              => 'joaquin.dominguez@escueladeformacionprofesional.es',
    'email2'             => 'jdominguezg@ono.com',
    'skype'              => 'jdominguezg1963@gmail.com',
    'telefono'           => '950085635',
    'telefono_empresa'   => '696923749',
    'sexo'               => 'Hombre',
    'fecha_nacimiento'   => '1963-04-06',
    'nombre_via'         => 'C/Costa Verde nº 27',
    'cp_trabajador'      => '04009',
    'localidad_trabajador' => 'Almería',
    'provincia_trabajador' => 'ALMERÍA',
    'num_ss'             => '041041975043',
    'activo_hasta'       => '2026-12-31',
    'nuestro'            => 1,
    'observaciones'      => "Teléfono: 950085635 - 696923749\nCorreo electrónico: jdominguezg@ono.com",
    'rol_id'             => defined('ROLE_TUTOR') ? ROLE_TUTOR : 3,
];

$log = [];
$user_id = null;
$moodle_status = '';

try {
    // 1. Buscar si ya existe por email, dni o username
    $stmtFind = $pdo->prepare("SELECT * FROM usuarios WHERE email = ? OR dni = ? OR username = ? LIMIT 1");
    $stmtFind->execute([$datos['email'], $datos['dni'], $datos['username']]);
    $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $user_id = (int)$existing['id'];
        $stmtUpd = $pdo->prepare("UPDATE usuarios SET nombre = ?, apellidos = ?, dni = ?, email = ?, rol_id = ?, activo = 1 WHERE id = ?");
        $stmtUpd->execute([
            $datos['nombre'],
            $datos['apellidos'],
            $datos['dni'],
            $datos['email'],
            $datos['rol_id'],
            $user_id
        ]);
        $log[] = "Usuario ya existía en Intranet (ID #{$user_id}, username: {$existing['username']}). Datos básicos y estado activo actualizados.";
        $datos['username'] = $existing['username'];
    } else {
        $password_hash = password_hash($datos['password_intranet'], PASSWORD_BCRYPT);
        $stmtIns = $pdo->prepare("INSERT INTO usuarios (username, password_hash, nombre, apellidos, dni, email, rol_id, centro_id, activo) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 1)");
        $stmtIns->execute([
            $datos['username'],
            $password_hash,
            $datos['nombre'],
            $datos['apellidos'],
            $datos['dni'],
            $datos['email'],
            $datos['rol_id']
        ]);
        $user_id = (int)$pdo->lastInsertId();
        if (function_exists('audit_log')) {
            audit_log($pdo, 'USUARIO_CREADO', 'usuarios', $user_id, null, [
                'username' => $datos['username'],
                'rol'      => $datos['rol_id'],
                'origen'   => 'alta_tutor_joaquin.php'
            ]);
        }
        $log[] = "Usuario creado en Intranet (ID #{$user_id}, usuario: {$datos['username']}, contraseña temporal: {$datos['password_intranet']}).";
    }

    // 2. Insertar o actualizar ficha extendida en profesorado_detalles
    $stmtProf = $pdo->prepare("SELECT usuario_id FROM profesorado_detalles WHERE usuario_id = ?");
    $stmtProf->execute([$user_id]);
    if (!$stmtProf->fetch()) {
        $pdo->prepare("INSERT INTO profesorado_detalles (usuario_id) VALUES (?)")->execute([$user_id]);
    }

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
        activo_hasta = ?,
        nuestro = ?,
        observaciones_personales = ?
        WHERE usuario_id = ?");
    $stmtDet->execute([
        $datos['dni'],
        $datos['telefono'],
        $datos['telefono_empresa'],
        $datos['email2'],
        $datos['skype'],
        $datos['sexo'],
        $datos['fecha_nacimiento'],
        $datos['nombre_via'],
        $datos['cp_trabajador'],
        $datos['localidad_trabajador'],
        $datos['provincia_trabajador'],
        $datos['apellido1'],
        $datos['apellido2'],
        $datos['num_ss'],
        $datos['activo_hasta'],
        $datos['nuestro'],
        $datos['observaciones'],
        $user_id
    ]);
    $log[] = "Ficha completa guardada en profesorado_detalles (DNI, SS, dirección, teléfonos, email personal, Skype y observaciones).";

    // 3. Sincronizar / dar de alta en Moodle
    if (file_exists(__DIR__ . '/includes/moodle_api.php')) {
        require_once __DIR__ . '/includes/moodle_api.php';
        try {
            $moodle = new MoodleAPI($pdo);
            if ($moodle->isConfigured()) {
                $existingMoodle = null;
                try {
                    $checkByEmail = $moodle->getUsersByField('email', [$datos['email']]);
                    if (!empty($checkByEmail['users'])) {
                        $existingMoodle = $checkByEmail['users'][0];
                    } else {
                        $checkByUser = $moodle->getUsersByField('username', [strtolower($datos['username'])]);
                        if (!empty($checkByUser['users'])) {
                            $existingMoodle = $checkByUser['users'][0];
                        }
                    }
                } catch (Exception $e) {}

                if ($existingMoodle) {
                    $mUserId = (int)$existingMoodle['id'];
                    $pdo->prepare("UPDATE usuarios SET moodle_user_id = ? WHERE id = ?")->execute([$mUserId, $user_id]);
                    try { $moodle->syncUserPictureFromMoodle($user_id, $mUserId); } catch (Exception $e) {}
                    if (function_exists('audit_log')) {
                        audit_log($pdo, 'USUARIO_MOODLE_ALTA', 'usuarios', $user_id, null, ['moodle_user_id' => $mUserId, 'modo' => 'vinculado_existente']);
                    }
                    $moodle_status = "Vinculado con usuario ya existente en Moodle (Moodle ID #{$mUserId}).";
                } else {
                    $newUsers = $moodle->createUser(
                        strtolower($datos['username']),
                        $datos['password_moodle'],
                        $datos['nombre'],
                        $datos['apellidos'],
                        $datos['email']
                    );
                    if (!empty($newUsers) && isset($newUsers[0]['id'])) {
                        $mUserId = (int)$newUsers[0]['id'];
                        $pdo->prepare("UPDATE usuarios SET moodle_user_id = ? WHERE id = ?")->execute([$mUserId, $user_id]);
                        if (function_exists('audit_log')) {
                            audit_log($pdo, 'USUARIO_MOODLE_ALTA', 'usuarios', $user_id, null, ['moodle_user_id' => $mUserId, 'modo' => 'creado_nuevo']);
                        }
                        $moodle_status = "Creado correctamente en Moodle (Moodle ID #{$mUserId}, contraseña temporal Moodle: {$datos['password_moodle']}).";
                    } else {
                        $moodle_status = "Aviso: Moodle devolvió una respuesta inesperada al crear el usuario. Puedes reintentar desde usuarios.php.";
                    }
                }
            } else {
                $moodle_status = "Moodle no está configurado en el sistema (alta hecha solo en Intranet).";
            }
        } catch (Exception $mEx) {
            $moodle_status = "Aviso al sincronizar con Moodle: " . $mEx->getMessage();
        }
    }
    if ($moodle_status !== '') {
        $log[] = $moodle_status;
    }

} catch (Exception $e) {
    http_response_code(500);
    die("Error durante el alta: " . htmlspecialchars($e->getMessage()));
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Alta Tutor - Joaquín Domínguez Gómez</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f1f5f9; padding: 40px; color: #1e293b; }
        .card { max-width: 680px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); }
        h1 { margin-top: 0; color: #0f172a; font-size: 22px; }
        .ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 14px 16px; border-radius: 8px; margin-bottom: 18px; }
        ul { margin: 0; padding-left: 20px; line-height: 1.7; }
        .creds { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; margin-bottom: 20px; font-size: 14px; }
        .actions { display: flex; gap: 12px; flex-wrap: wrap; }
        .btn { display: inline-block; padding: 10px 18px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 14px; }
        .btn-primary { background: #2563eb; color: #fff; }
        .btn-secondary { background: #e2e8f0; color: #1e293b; }
    </style>
</head>
<body>
<div class="card">
    <h1>Alta completada: Joaquín Domínguez Gómez</h1>
    <div class="ok">
        <ul>
            <?php foreach ($log as $item): ?>
                <li><?= htmlspecialchars($item) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <div class="creds">
        <strong>Usuario:</strong> <?= htmlspecialchars($datos['username']) ?><br>
        <strong>Contraseña temporal Intranet:</strong> <?= htmlspecialchars($datos['password_intranet']) ?><br>
        <strong>Email:</strong> <?= htmlspecialchars($datos['email']) ?><br>
        <strong>DNI:</strong> <?= htmlspecialchars($datos['dni']) ?><br>
        <strong>Rol:</strong> Tutor / Formador / Docente
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="ficha_trabajador.php?id=<?= (int)$user_id ?>">Abrir ficha de Joaquín</a>
        <a class="btn btn-secondary" href="usuarios.php">Ir a Gestión de Usuarios</a>
    </div>
</div>
</body>
</html>
