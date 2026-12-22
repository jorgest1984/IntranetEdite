<?php
// reparar_alumno_moodle.php — Diagnóstico y volcado directo de un alumno en Moodle (sin solapamientos)
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/moodle_api.php';
require_once 'includes/moodle_db.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD])) {
    die("Acceso denegado.");
}

$moodle = new MoodleAPI($pdo);
$moodleDb = new MoodleDB();
if (!$moodleDb->isConnected()) {
    die("Error conectando con BD de Moodle: " . htmlspecialchars($moodleDb->getError()));
}
$mpdo = $moodleDb->getPDO();
$prefix = $moodleDb->getTablePrefix();

$q = trim((string)($_REQUEST['q'] ?? ''));
$msgOk = '';
$msgErr = '';

// Acción POST: Forzar creación/reparación de cuenta propia en Moodle y matriculación en el grupo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action']) && $_POST['action'] === 'force_provision') {
    $alumnoId = (int)($_POST['alumno_id'] ?? 0);
    $grupoId  = (int)($_POST['grupo_id'] ?? 0);

    try {
        $stA = $pdo->prepare("SELECT * FROM alumnos WHERE id = ? LIMIT 1");
        $stA->execute([$alumnoId]);
        $al = $stA->fetch(PDO::FETCH_ASSOC);
        if (!$al) throw new Exception("Alumno #{$alumnoId} no encontrado.");

        $stG = $pdo->prepare("
            SELECT g.*, af.id_plataforma as af_moodle_id, c.moodle_id as c_moodle_id, af.titulo as af_titulo
            FROM grupos g
            JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos c ON af.curso_id = c.id
            WHERE g.id = ? LIMIT 1
        ");
        $stG->execute([$grupoId]);
        $gr = $stG->fetch(PDO::FETCH_ASSOC);
        if (!$gr) throw new Exception("Grupo #{$grupoId} no encontrado.");

        $rawCid = (int)($gr['af_moodle_id'] ?: ($gr['c_moodle_id'] ?: ($gr['id_plataforma'] ?: $gr['codigo_plat'])));
        $courseId = (int)($moodle->findCourseId($rawCid) ?: $rawCid);
        if ($courseId <= 0) throw new Exception("El grupo no tiene curso de Moodle vinculado.");

        // Resolver o crear grupo en Moodle (GRUPO-X)
        $moodleGroupId = (int)($gr['id_plataforma'] ?? 0);
        if ($moodleGroupId <= 0) {
            $gName = 'GRUPO-' . ($gr['numero_grupo'] ?: '1');
            $stMG = $mpdo->prepare("SELECT id FROM {$prefix}groups WHERE courseid = ? AND LOWER(name) = LOWER(?) LIMIT 1");
            $stMG->execute([$courseId, $gName]);
            $moodleGroupId = (int)$stMG->fetchColumn();
        }

        $cleanDni = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)($al['dni'] ?? ''))));
        $email = strtolower(trim((string)($al['email'] ?? '')));
        $username = $cleanDni !== '' ? $cleanDni : preg_replace('/[^a-z0-9_.-]/', '', strtolower(explode('@', $email)[0] ?: ('alu' . $alumnoId)));
        $rawPass = !empty($al['plat_clave']) ? trim((string)$al['plat_clave']) : ($cleanDni !== '' ? ('Edite' . strtoupper($cleanDni) . '!') : 'Efp2026!');
        $password = MoodleAPI::ensureStrongPassword($rawPass, $cleanDni ?: $username);
        $firstname = trim((string)($al['nombre'] ?? 'Alumno'));
        $lastname = trim((string)(($al['primer_apellido'] ?? '') . ' ' . ($al['segundo_apellido'] ?? '')));
        if ($lastname === '') $lastname = 'Sin apellidos';

        // 1. Buscar estrictamente por username (= DNI) activo en Moodle
        $stCheck = $mpdo->prepare("SELECT id, username, firstname, lastname, email, suspended FROM {$prefix}user WHERE LOWER(username) = ? AND deleted = 0 LIMIT 1");
        $stCheck->execute([$username]);
        $existingM = $stCheck->fetch(PDO::FETCH_ASSOC);

        if ($existingM) {
            $muid = (int)$existingM['id'];
            // Asegurar contraseña y datos sincronizados + no suspendido
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $mpdo->prepare("UPDATE {$prefix}user SET password = ?, firstname = ?, lastname = ?, email = ?, confirmed = 1, suspended = 0, timemodified = ? WHERE id = ?")
                 ->execute([$hash, $firstname, $lastname, $email ?: ($username . '@aula.local'), time(), $muid]);
            $accionCuenta = "Cuenta existente (UID #{$muid}, usuario '{$username}') reactivada y contraseña sincronizada";
        } else {
            // Crear cuenta nueva dedicada (sin tocar a ningún otro usuario)
            $created = $moodle->createUser($username, $password, $firstname, $lastname, $email ?: ($username . '@aula.local'));
            if (empty($created[0]['id'])) {
                throw new Exception("No se pudo crear el usuario en Moodle.");
            }
            $muid = (int)$created[0]['id'];
            $accionCuenta = "Cuenta NUEVA creada en Moodle (UID #{$muid})";
        }

        // 2. Matricular en el curso (activo) y meter en el grupo
        $moodle->enrolUser($muid, $courseId, 5, 0);
        if ($moodleGroupId > 0) {
            $moodle->addUserToGroup($moodleGroupId, $muid);
        }

        // 3. Guardar credenciales exactas en Intranet
        $pdo->prepare("UPDATE alumnos SET moodle_user_id = ?, plat_usuario = ?, plat_clave = ? WHERE id = ?")
            ->execute([$muid, $username, $password, $alumnoId]);

        $msgOk = "{$accionCuenta}. Matriculado en Curso Moodle #{$courseId}" . ($moodleGroupId > 0 ? " (Grupo Moodle #{$moodleGroupId})" : "") . ". Usuario: {$username} | Clave: {$password}";
    } catch (Throwable $ex) {
        $msgErr = $ex->getMessage();
    }
}

$results = [];
if ($q !== '') {
    $parts = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
    $conds = [];
    $params = [];
    foreach ($parts as $p) {
        $conds[] = "LOWER(CONCAT(COALESCE(a.nombre,''), ' ', COALESCE(a.primer_apellido,''), ' ', COALESCE(a.segundo_apellido,''), ' ', COALESCE(a.dni,''), ' ', COALESCE(a.email,''))) LIKE LOWER(?)";
        $params[] = '%' . $p . '%';
    }
    $stAl = $pdo->prepare("
        SELECT a.*, m.id as matricula_id, m.grupo_id, m.estado as mat_estado,
               g.numero_grupo, af.titulo as af_titulo, af.abreviatura as af_codigo, af.id_plataforma as af_moodle_id
        FROM alumnos a
        LEFT JOIN matriculas m ON m.alumno_id = a.id
        LEFT JOIN grupos g ON m.grupo_id = g.id
        LEFT JOIN acciones_formativas af ON g.accion_id = af.id
        WHERE " . implode(' AND ', $conds) . "
        ORDER BY a.id DESC, m.id DESC
        LIMIT 30
    ");
    $stAl->execute($params);
    $results = $stAl->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reparar Sincronización de Alumno en Moodle</title>
    <link rel="stylesheet" href="css/main.css">
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        <div class="page-header">
            <div class="page-title">
                <h1>Reparar / Volcar Alumno en Moodle</h1>
                <p>Detecta solapamientos por nombre o email compartido y crea/matricula la cuenta exacta del alumno por DNI.</p>
            </div>
        </div>

        <?php if ($msgOk): ?>
            <div style="background:#dcfce7;border:1px solid #86efac;color:#15803d;padding:14px 16px;border-radius:12px;margin-bottom:1rem;font-weight:700;">
                ✓ <?= htmlspecialchars($msgOk) ?>
            </div>
        <?php endif; ?>
        <?php if ($msgErr): ?>
            <div style="background:#fee2e2;border:1px solid #fca5a5;color:#b91c1c;padding:14px 16px;border-radius:12px;margin-bottom:1rem;font-weight:700;">
                ⚠ <?= htmlspecialchars($msgErr) ?>
            </div>
        <?php endif; ?>

        <div class="card" style="padding:1.25rem;margin-bottom:1.5rem;">
            <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <label style="font-weight:700;">Buscar alumno (Nombre, apellidos, DNI o email):</label>
                <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" style="min-width:280px;" placeholder="Ej: JOSE RODRIGUEZ LOPEZ">
                <button type="submit" class="btn-primary" style="padding:8px 16px;">Buscar</button>
            </form>
        </div>

        <?php if ($q !== '' && empty($results)): ?>
            <div class="card" style="padding:1.25rem;">No se encontraron alumnos en la Intranet para "<?= htmlspecialchars($q) ?>".</div>
        <?php elseif (!empty($results)): ?>
            <div class="card" style="padding:1.25rem;overflow-x:auto;">
                <table class="data-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>Alumno (Intranet)</th>
                            <th>DNI / Email</th>
                            <th>Credenciales Intranet</th>
                            <th>Cuenta Moodle vinculada actualmente</th>
                            <th>Curso / Grupo</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($results as $r): ?>
                            <?php
                            $mLinked = null;
                            if (!empty($r['moodle_user_id'])) {
                                $stML = $mpdo->prepare("SELECT id, username, firstname, lastname, email, deleted, suspended FROM {$prefix}user WHERE id = ? LIMIT 1");
                                $stML->execute([(int)$r['moodle_user_id']]);
                                $mLinked = $stML->fetch(PDO::FETCH_ASSOC);
                            }
                            $cleanDniRow = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)($r['dni'] ?? ''))));
                            $isCollision = false;
                            if ($mLinked && $cleanDniRow !== '' && strtolower(trim($mLinked['username'])) !== $cleanDniRow) {
                                $isCollision = true;
                            }
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars(trim($r['nombre'] . ' ' . $r['primer_apellido'] . ' ' . $r['segundo_apellido'])) ?></strong><br><small>ID Intranet #<?= (int)$r['id'] ?></small></td>
                                <td><span class="ip-code"><?= htmlspecialchars($r['dni'] ?: '-') ?></span><br><small><?= htmlspecialchars($r['email'] ?: '-') ?></small></td>
                                <td>Usu: <code><?= htmlspecialchars($r['plat_usuario'] ?: '-') ?></code><br>Clave: <code><?= htmlspecialchars($r['plat_clave'] ?: '-') ?></code></td>
                                <td>
                                    <?php if ($mLinked): ?>
                                        UID #<?= (int)$mLinked['id'] ?>: <strong><?= htmlspecialchars($mLinked['firstname'] . ' ' . $mLinked['lastname']) ?></strong><br>
                                        <small>user: <?= htmlspecialchars($mLinked['username']) ?> · <?= htmlspecialchars($mLinked['email']) ?></small>
                                        <?php if ($isCollision): ?>
                                            <div><span style="background:#fee2e2;color:#b91c1c;padding:2px 7px;border-radius:99px;font-size:0.72rem;font-weight:700;">SOLAPAMIENTO DETECTADO</span></div>
                                        <?php endif; ?>
                                        <?php if (!empty($mLinked['deleted'])): ?>
                                            <div><span style="background:#fee2e2;color:#b91c1c;padding:2px 7px;border-radius:99px;font-size:0.72rem;font-weight:700;">BORRADO EN MOODLE</span></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color:#64748b;">Sin vincular</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($r['grupo_id'])): ?>
                                        <strong><?= htmlspecialchars(($r['af_codigo'] ? $r['af_codigo'] . ' - ' : '') . $r['af_titulo']) ?></strong><br>
                                        <small>Grupo <?= htmlspecialchars($r['numero_grupo']) ?> · Estado: <?= htmlspecialchars($r['mat_estado'] ?: 'Activa') ?></small>
                                    <?php else: ?>
                                        <span style="color:#b91c1c;">Sin matrícula</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($r['grupo_id'])): ?>
                                        <form method="POST" style="margin:0;">
                                            <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                            <input type="hidden" name="alumno_id" value="<?= (int)$r['id'] ?>">
                                            <input type="hidden" name="grupo_id" value="<?= (int)$r['grupo_id'] ?>">
                                            <button type="submit" name="action" value="force_provision" class="btn-primary" style="padding:6px 12px;font-size:0.78rem;">Crear/Reparar y Matricular</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
