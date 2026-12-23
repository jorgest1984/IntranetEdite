<?php
// recuperar_foros_moodle.php — Herramienta Admin de diagnóstico y recuperación de foros/anuncios en Moodle
require_once 'includes/auth.php';
require_once 'includes/config.php';
require_once 'includes/moodle_db.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD])) {
    die("Acceso denegado. Solo Administradores o Coordinadores.");
}

$moodleDb = new MoodleDB();
if (!$moodleDb->isConnected()) {
    die("No se pudo conectar a la base de datos de Moodle: " . htmlspecialchars($moodleDb->getError()));
}
$mpdo = $moodleDb->getPDO();
$prefix = $moodleDb->getTablePrefix();

$q = trim((string)($_REQUEST['q'] ?? ''));
$msgSuccess = '';
$msgError = '';

// Acciones de recuperación (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
    $action = (string)$_POST['action'];
    $discId = (int)($_POST['discussion_id'] ?? 0);
    $targetForumId = (int)($_POST['target_forum_id'] ?? 0);
    $targetGroupId = isset($_POST['target_group_id']) ? (int)$_POST['target_group_id'] : -1;

    try {
        // Helper local para reparar integridad de una discusión (firstpost, userid, usermodified, course, fechas, groupid)
        $repairDiscussion = function(int $did, int $gidToSet = -1, ?int $newForumId = null) use ($mpdo, $prefix) {
            $stD = $mpdo->prepare("SELECT * FROM {$prefix}forum_discussions WHERE id = ? LIMIT 1");
            $stD->execute([$did]);
            $d = $stD->fetch(PDO::FETCH_ASSOC);
            if (!$d) return false;

            $forumId = $newForumId ?: (int)$d['forum'];
            $stF = $mpdo->prepare("SELECT id, course FROM {$prefix}forum WHERE id = ? LIMIT 1");
            $stF->execute([$forumId]);
            $fRow = $stF->fetch(PDO::FETCH_ASSOC);
            $courseId = $fRow ? (int)$fRow['course'] : (int)$d['course'];

            // 1. Verificar firstpost válido
            $firstPostId = (int)$d['firstpost'];
            $postRow = null;
            if ($firstPostId > 0) {
                $stP = $mpdo->prepare("SELECT id, userid FROM {$prefix}forum_posts WHERE id = ? LIMIT 1");
                $stP->execute([$firstPostId]);
                $postRow = $stP->fetch(PDO::FETCH_ASSOC);
            }
            if (!$postRow) {
                $stP2 = $mpdo->prepare("SELECT id, userid FROM {$prefix}forum_posts WHERE discussion = ? ORDER BY id ASC LIMIT 1");
                $stP2->execute([$did]);
                $postRow = $stP2->fetch(PDO::FETCH_ASSOC);
                if ($postRow) {
                    $firstPostId = (int)$postRow['id'];
                }
            }

            // 2. Verificar que userid y usermodified existan y NO estén borrados (deleted = 0) en {$prefix}user
            $checkUser = function($uid) use ($mpdo, $prefix) {
                $uid = (int)$uid;
                if ($uid <= 0) return false;
                $stU = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE id = ? AND deleted = 0 LIMIT 1");
                $stU->execute([$uid]);
                return (bool)$stU->fetchColumn();
            };
            $fallbackAdmin = (int)($mpdo->query("SELECT id FROM {$prefix}user WHERE deleted = 0 ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 2);

            $validUserId = $checkUser($d['userid']) ? (int)$d['userid'] : ($postRow && $checkUser($postRow['userid']) ? (int)$postRow['userid'] : $fallbackAdmin);
            $validUserMod = $checkUser($d['usermodified']) ? (int)$d['usermodified'] : $validUserId;

            if ($postRow && !$checkUser($postRow['userid'])) {
                $mpdo->prepare("UPDATE {$prefix}forum_posts SET userid = ? WHERE id = ?")->execute([$validUserId, $firstPostId]);
            }
            if ($firstPostId > 0) {
                // Asegurar que el primer post apunta a esta discusión y no está borrado ni es respuesta privada
                try {
                    $mpdo->prepare("UPDATE {$prefix}forum_posts SET discussion = ?, parent = 0, privatereplyto = 0, deleted = 0 WHERE id = ?")->execute([$did, $firstPostId]);
                } catch (Throwable $eP) {
                    try {
                        $mpdo->prepare("UPDATE {$prefix}forum_posts SET discussion = ?, parent = 0 WHERE id = ?")->execute([$did, $firstPostId]);
                    } catch (Throwable $eP2) {}
                }
            }

            $stUpd = $mpdo->prepare("
                UPDATE {$prefix}forum_discussions
                SET course = ?, forum = ?, firstpost = ?, userid = ?, usermodified = ?,
                    groupid = ?, timestart = 0, timeend = 0, timemodified = ?
                WHERE id = ?
            ");
            $stUpd->execute([$courseId, $forumId, $firstPostId, $validUserId, $validUserMod, $gidToSet, time(), $did]);

            // Refrescar caché del curso en Moodle
            $mpdo->prepare("UPDATE {$prefix}course SET cacherev = cacherev + 1 WHERE id = ?")->execute([$courseId]);
            return $courseId;
        };

        if ($action === 'make_visible' && $discId > 0) {
            $repairDiscussion($discId, -1, null);
            $msgSuccess = "Tema #{$discId} reparado y puesto visible para 'Todos los participantes' (sin fechas límite y con integridad de autor/post verificada).";
        } elseif ($action === 'assign_group' && $discId > 0) {
            $repairDiscussion($discId, $targetGroupId, null);
            $msgSuccess = "Tema #{$discId} asignado al grupo ID {$targetGroupId} y reparado.";
        } elseif ($action === 'move_to_forum' && $discId > 0 && $targetForumId > 0) {
            $repairDiscussion($discId, -1, $targetForumId);
            $msgSuccess = "Tema #{$discId} movido al foro #{$targetForumId} y visible para todos los participantes.";
        } elseif ($action === 'fix_forum_all' && $targetForumId > 0) {
            // Desactivar groupmodeforce en el curso (si estaba forzado) para que este foro pueda ir en "Sin grupos",
            // poner este foro en groupmode = 0 y reparar TODOS sus temas.
            $stF = $mpdo->prepare("SELECT id, course FROM {$prefix}forum WHERE id = ? LIMIT 1");
            $stF->execute([$targetForumId]);
            $fRow = $stF->fetch(PDO::FETCH_ASSOC);
            if ($fRow) {
                $cidF = (int)$fRow['course'];
                // 1. Quitar groupmodeforce a nivel de curso (manteniendo el groupmode propio de los demás módulos intacto)
                $mpdo->prepare("UPDATE {$prefix}course SET groupmodeforce = 0, cacherev = cacherev + 1 WHERE id = ?")->execute([$cidF]);
                // 2. Poner este foro concreto en Sin grupos + visible
                $mpdo->prepare("
                    UPDATE {$prefix}course_modules cm
                    JOIN {$prefix}modules m ON cm.module = m.id
                    SET cm.groupmode = 0, cm.groupingid = 0, cm.visible = 1, cm.deletioninprogress = 0
                    WHERE m.name = 'forum' AND cm.instance = ? AND cm.course = ?
                ")->execute([$targetForumId, $cidF]);

                $stAllD = $mpdo->prepare("SELECT id FROM {$prefix}forum_discussions WHERE forum = ?");
                $stAllD->execute([$targetForumId]);
                $repairedCount = 0;
                foreach ($stAllD->fetchAll(PDO::FETCH_COLUMN) as $didItem) {
                    $repairDiscussion((int)$didItem, -1, $targetForumId);
                    $repairedCount++;
                }
                $mpdo->prepare("UPDATE {$prefix}course SET cacherev = cacherev + 1 WHERE id = ?")->execute([$cidF]);
                $msgSuccess = "Foro #{$targetForumId} cambiado a 'Sin grupos' (desactivado groupmodeforce del curso), caché refrescada y {$repairedCount} tema(s) reparados. Recarga Moodle ahora.";
            } else {
                $msgError = "No se encontró el foro #{$targetForumId}.";
            }
        } elseif ($action === 'assign_forum_group' && $targetForumId > 0 && $targetGroupId > 0) {
            // Asignar TODOS los temas del foro al grupo seleccionado (ej. GRUPO-1)
            $stF = $mpdo->prepare("SELECT id, course FROM {$prefix}forum WHERE id = ? LIMIT 1");
            $stF->execute([$targetForumId]);
            $fRow = $stF->fetch(PDO::FETCH_ASSOC);
            if ($fRow) {
                $cidF = (int)$fRow['course'];
                $stAllD = $mpdo->prepare("SELECT id FROM {$prefix}forum_discussions WHERE forum = ?");
                $stAllD->execute([$targetForumId]);
                $repairedCount = 0;
                foreach ($stAllD->fetchAll(PDO::FETCH_COLUMN) as $didItem) {
                    $repairDiscussion((int)$didItem, $targetGroupId, $targetForumId);
                    $repairedCount++;
                }
                $mpdo->prepare("UPDATE {$prefix}course SET cacherev = cacherev + 1 WHERE id = ?")->execute([$cidF]);
                $msgSuccess = "Todos los temas ({$repairedCount}) del foro #{$targetForumId} asignados al grupo ID {$targetGroupId} y reparados.";
            }
        } elseif ($action === 'unlock_all_course_forums' && !empty($_POST['course_id'])) {
            // Desbloquear TODOS los foros del curso: quitar groupmodeforce, poner groupmode=0 en curso y en todos los foros,
            // y poner todos los temas de debate en groupid=-1 (Todos los participantes) + sin fechas límite.
            $cidAll = (int)$_POST['course_id'];
            $mpdo->prepare("UPDATE {$prefix}course SET groupmode = 0, groupmodeforce = 0, cacherev = cacherev + 1 WHERE id = ?")->execute([$cidAll]);
            $mpdo->prepare("
                UPDATE {$prefix}course_modules cm
                JOIN {$prefix}modules m ON cm.module = m.id
                SET cm.groupmode = 0, cm.groupingid = 0, cm.visible = 1, cm.deletioninprogress = 0
                WHERE m.name = 'forum' AND cm.course = ?
            ")->execute([$cidAll]);
            $stAllD = $mpdo->prepare("SELECT id FROM {$prefix}forum_discussions WHERE course = ?");
            $stAllD->execute([$cidAll]);
            $repairedCount = 0;
            foreach ($stAllD->fetchAll(PDO::FETCH_COLUMN) as $didItem) {
                $repairDiscussion((int)$didItem, -1, null);
                $repairedCount++;
            }
            $mpdo->prepare("UPDATE {$prefix}course SET cacherev = cacherev + 1 WHERE id = ?")->execute([$cidAll]);
            $msgSuccess = "Curso #{$cidAll}: TODOS los foros puestos en 'Sin grupos' y {$repairedCount} tema(s) restaurados y visibles para todos. Recarga Moodle con Ctrl+F5.";
        } elseif ($action === 'add_teachers_to_groups' && !empty($_POST['course_id'])) {
            // Añadir a todos los profesores/tutores matriculados en el curso (roleid 3, 4 o 1) a todos los grupos del curso
            $cidAll = (int)$_POST['course_id'];
            $stGrps = $mpdo->prepare("SELECT id FROM {$prefix}groups WHERE courseid = ?");
            $stGrps->execute([$cidAll]);
            $gIds = $stGrps->fetchAll(PDO::FETCH_COLUMN);

            $stT = $mpdo->prepare("
                SELECT DISTINCT ra.userid
                FROM {$prefix}role_assignments ra
                JOIN {$prefix}context ctx ON ra.contextid = ctx.id
                WHERE ctx.contextlevel = 50 AND ctx.instanceid = ? AND ra.roleid IN (1, 2, 3, 4)
            ");
            $stT->execute([$cidAll]);
            $tIds = $stT->fetchAll(PDO::FETCH_COLUMN);

            $added = 0;
            $now = time();
            foreach ($gIds as $gidItem) {
                foreach ($tIds as $tidItem) {
                    $stChk = $mpdo->prepare("SELECT id FROM {$prefix}groups_members WHERE groupid = ? AND userid = ? LIMIT 1");
                    $stChk->execute([(int)$gidItem, (int)$tidItem]);
                    if (!$stChk->fetchColumn()) {
                        $mpdo->prepare("INSERT INTO {$prefix}groups_members (groupid, userid, timeadded, component, itemid) VALUES (?, ?, ?, '', 0)")
                             ->execute([(int)$gidItem, (int)$tidItem, $now]);
                        $added++;
                    }
                }
            }
            $mpdo->prepare("UPDATE {$prefix}course SET cacherev = cacherev + 1 WHERE id = ?")->execute([$cidAll]);
            $msgSuccess = "Tutores/profesores añadidos a todos los grupos del curso #{$cidAll} ({$added} asignaciones nuevas). Ahora podrán ver y publicar en cualquier grupo.";
        }
    } catch (Throwable $ex) {
        $msgError = "Error ejecutando acción: " . $ex->getMessage();
    }
}

// 1. Buscar cursos que coincidan con $q
$courses = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $stC = $mpdo->prepare("
        SELECT id, shortname, fullname, idnumber, visible, startdate, enddate, groupmode, groupmodeforce
        FROM {$prefix}course
        WHERE shortname LIKE ? OR fullname LIKE ? OR idnumber LIKE ? OR id = ?
        ORDER BY id DESC
        LIMIT 20
    ");
    $stC->execute([$like, $like, $like, is_numeric($q) ? (int)$q : -1]);
    $courses = $stC->fetchAll(PDO::FETCH_ASSOC);
}

$courseIds = array_map(function($c) { return (int)$c['id']; }, $courses);
$forumsByCourse = [];
$groupsByCourse = [];
$discussions = [];
$recycleItems = [];
$forumLogs = [];

if (!empty($courseIds)) {
    $ph = implode(',', array_fill(0, count($courseIds), '?'));

    // 2. Grupos existentes en esos cursos
    $stG = $mpdo->prepare("SELECT id, courseid, name FROM {$prefix}groups WHERE courseid IN ($ph)");
    $stG->execute($courseIds);
    foreach ($stG->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $groupsByCourse[(int)$g['courseid']][(int)$g['id']] = $g['name'];
    }

    // 3. Foros existentes en esos cursos
    $stF = $mpdo->prepare("
        SELECT f.id, f.course, f.type, f.name, cm.id as cmid, cm.visible as cm_visible, cm.groupmode, cm.deletioninprogress,
               (SELECT COUNT(*) FROM {$prefix}forum_discussions d WHERE d.forum = f.id) as disc_count
        FROM {$prefix}forum f
        LEFT JOIN {$prefix}modules m ON m.name = 'forum'
        LEFT JOIN {$prefix}course_modules cm ON cm.module = m.id AND cm.instance = f.id AND cm.course = f.course
        WHERE f.course IN ($ph)
        ORDER BY f.course ASC, f.id ASC
    ");
    $stF->execute($courseIds);
    foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $forumsByCourse[(int)$f['course']][] = $f;
    }

    // 4. Todos los temas de debate en esos cursos (verificando todos los JOIN que exige Moodle)
    $stD = $mpdo->prepare("
        SELECT d.id, d.course, d.forum, d.name, d.firstpost, d.groupid, d.timestart, d.timeend, d.timemodified, d.userid, d.usermodified,
               f.name as forum_name, f.type as forum_type, f.course as forum_course,
               p.id as post_exists_id, p.userid as post_userid, p.subject, p.message, p.created as post_created,
               u.id as author_exists_id, CONCAT(COALESCE(u.firstname,''), ' ', COALESCE(u.lastname,'')) as author_name,
               um.id as usermod_exists_id
        FROM {$prefix}forum_discussions d
        LEFT JOIN {$prefix}forum f ON d.forum = f.id
        LEFT JOIN {$prefix}forum_posts p ON p.id = d.firstpost
        LEFT JOIN {$prefix}user u ON u.id = p.userid
        LEFT JOIN {$prefix}user um ON um.id = d.usermodified
        WHERE d.course IN ($ph) OR f.course IN ($ph)
        ORDER BY d.timemodified DESC
    ");
    $stD->execute(array_merge($courseIds, $courseIds));
    $discussions = $stD->fetchAll(PDO::FETCH_ASSOC);

    // 5. Papelera de reciclaje de Moodle (si existe la tabla)
    try {
        $stR = $mpdo->prepare("SELECT id, courseid, name, timecreated FROM {$prefix}tool_recyclebin_course_items WHERE courseid IN ($ph) ORDER BY timecreated DESC");
        $stR->execute($courseIds);
        $recycleItems = $stR->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}

    // 6. Historial de eventos de foros (creados / borrados / movidos) en logstore_standard_log
    try {
        $stL = $mpdo->prepare("
            SELECT l.id, l.courseid, l.eventname, l.action, l.target, l.objectid, l.timecreated, l.ip,
                   CONCAT(COALESCE(u.firstname,''), ' ', COALESCE(u.lastname,'')) as actor_name
            FROM {$prefix}logstore_standard_log l
            LEFT JOIN {$prefix}user u ON u.id = l.userid
            WHERE l.courseid IN ($ph)
              AND l.component = 'mod_forum'
              AND l.action IN ('created', 'deleted', 'updated', 'moved')
            ORDER BY l.timecreated DESC
            LIMIT 40
        ");
        $stL->execute($courseIds);
        $forumLogs = $stL->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

$nowTs = time();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Diagnóstico y Recuperación de Foros Moodle</title>
    <link rel="stylesheet" href="css/main.css">
    <style>
        .diag-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 1.4rem; margin-bottom: 1.5rem; box-shadow: 0 2px 8px rgba(15,23,42,0.05); }
        .diag-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        .diag-table th { background: #f8fafc; padding: 9px 10px; text-align: left; border-bottom: 2px solid #e2e8f0; font-size: 0.75rem; text-transform: uppercase; color: #475569; }
        .diag-table td { padding: 9px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        .tag { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
        .tag-ok { background: #dcfce7; color: #15803d; }
        .tag-warn { background: #fef3c7; color: #b45309; }
        .tag-err { background: #fee2e2; color: #b91c1c; }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>
    <main class="main-content">
        <div class="page-header">
            <div class="page-title">
                <h1>Diagnóstico y Recuperación de Foros Moodle</h1>
                <p>Localiza temas ocultos por grupo/fechas, foros duplicados, papelera de reciclaje o eventos de borrado.</p>
            </div>
        </div>

        <?php if ($msgSuccess): ?>
            <div style="background:#dcfce7;border:1px solid #86efac;color:#15803d;padding:12px 16px;border-radius:10px;margin-bottom:1rem;font-weight:700;">
                ✓ <?= htmlspecialchars($msgSuccess) ?>
            </div>
        <?php endif; ?>
        <?php if ($msgError): ?>
            <div style="background:#fee2e2;border:1px solid #fca5a5;color:#b91c1c;padding:12px 16px;border-radius:10px;margin-bottom:1rem;font-weight:700;">
                ⚠ <?= htmlspecialchars($msgError) ?>
            </div>
        <?php endif; ?>

        <div class="diag-card">
            <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <label style="font-weight:700;">Curso Moodle (código, nombre o ID):</label>
                <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" style="min-width:260px;" placeholder="Ej: ADGD251PO">
                <button type="submit" class="btn-primary" style="padding:8px 16px;">Buscar en Moodle</button>
            </form>
        </div>

        <?php if (empty($courses)): ?>
            <div class="diag-card">No se encontraron cursos en Moodle para "<?= htmlspecialchars($q) ?>".</div>
        <?php else: ?>
            <div class="diag-card">
                <h3 style="margin-top:0;">1. Cursos y Foros encontrados (<?= count($courses) ?>)</h3>
                <?php foreach ($courses as $c): ?>
                    <?php $cid = (int)$c['id']; $cForums = $forumsByCourse[$cid] ?? []; ?>
                    <div style="margin-bottom:1rem;padding:12px;background:#f8fafc;border-radius:10px;border:1px solid #e2e8f0;">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                            <div>
                                <strong>Curso ID <?= $cid ?>:</strong> <?= htmlspecialchars($c['shortname']) ?> — <?= htmlspecialchars($c['fullname']) ?>
                                <span class="tag <?= $c['visible'] ? 'tag-ok' : 'tag-warn' ?>"><?= $c['visible'] ? 'Visible' : 'Oculto' ?></span>
                                <?php if (!empty($c['groupmodeforce'])): ?>
                                    <span class="tag tag-err">Modo grupo FORZADO (groupmodeforce=1)</span>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <form method="POST" style="margin:0;">
                                    <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                    <input type="hidden" name="course_id" value="<?= $cid ?>">
                                    <input type="hidden" name="action" value="unlock_all_course_forums">
                                    <button type="submit" class="btn-primary" style="padding:5px 11px;font-size:0.75rem;" onclick="return confirm('Esto pondrá TODOS los foros de este curso en Sin grupos y hará visibles todos los temas para todos los participantes. ¿Continuar?');">Desbloquear TODOS los foros del curso</button>
                                </form>
                                <?php if (!empty($groupsByCourse[$cid])): ?>
                                <form method="POST" style="margin:0;">
                                    <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                    <input type="hidden" name="course_id" value="<?= $cid ?>">
                                    <input type="hidden" name="action" value="add_teachers_to_groups">
                                    <button type="submit" style="padding:5px 11px;font-size:0.75rem;border-radius:8px;border:1px solid #0284c7;background:#eff6ff;color:#0369a1;font-weight:700;cursor:pointer;">Añadir tutores a todos los grupos</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div style="margin-top:8px;overflow-x:auto;">
                            <table class="diag-table">
                                <thead>
                                    <tr><th>Forum ID</th><th>Nombre</th><th>Tipo</th><th>CMID</th><th>Modo grupo</th><th>Temas</th><th>Acción rápida</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($cForums as $f): ?>
                                        <tr>
                                            <td>#<?= (int)$f['id'] ?></td>
                                            <td><strong><?= htmlspecialchars($f['name']) ?></strong></td>
                                            <td><?= htmlspecialchars($f['type']) ?></td>
                                            <td><?= $f['cmid'] ? ('#' . (int)$f['cmid'] . ($f['cm_visible'] ? '' : ' (Oculto)')) : '<span class="tag tag-err">Huérfano</span>' ?></td>
                                            <td><?= (int)$f['groupmode'] === 1 ? 'Grupos separados' : ((int)$f['groupmode'] === 2 ? 'Grupos visibles' : 'Sin grupos') ?></td>
                                            <td><strong><?= (int)$f['disc_count'] ?></strong></td>
                                            <td>
                                                <?php if ((int)$f['disc_count'] > 0): ?>
                                                <div style="display:flex;flex-direction:column;gap:5px;">
                                                    <form method="POST" style="margin:0;">
                                                        <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                                        <input type="hidden" name="target_forum_id" value="<?= (int)$f['id'] ?>">
                                                        <input type="hidden" name="action" value="fix_forum_all">
                                                        <button type="submit" class="btn-primary" style="padding:5px 10px;font-size:0.74rem;" onclick="return confirm('Esto desactivará el forzado de grupos del curso, pondrá este foro en Sin grupos y reparará todos sus temas para que sean visibles inmediatamente. ¿Continuar?');">Reparar foro y mostrar temas</button>
                                                    </form>
                                                    <?php if (!empty($groupsByCourse[$cid])): ?>
                                                    <form method="POST" style="margin:0;display:flex;gap:4px;">
                                                        <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                                        <input type="hidden" name="target_forum_id" value="<?= (int)$f['id'] ?>">
                                                        <input type="hidden" name="action" value="assign_forum_group">
                                                        <select name="target_group_id" style="font-size:0.72rem;padding:3px;">
                                                            <?php foreach ($groupsByCourse[$cid] as $gIdOpt => $gNameOpt): ?>
                                                                <option value="<?= (int)$gIdOpt ?>"><?= htmlspecialchars($gNameOpt) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" style="padding:3px 7px;font-size:0.72rem;border-radius:6px;border:1px solid #cbd5e1;cursor:pointer;">Asignar todos</button>
                                                    </form>
                                                    <?php endif; ?>
                                                </div>
                                                <?php else: ?>
                                                    <span style="color:#94a3b8;font-size:0.75rem;">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="diag-card">
                <h3 style="margin-top:0;">2. Temas de debate encontrados en BD Moodle (<?= count($discussions) ?>)</h3>
                <?php if (empty($discussions)): ?>
                    <p style="color:#64748b;">No hay ningún registro en <code><?= htmlspecialchars($prefix) ?>forum_discussions</code> para estos cursos. Revisa la sección 3 (Papelera) y 4 (Historial de eventos) abajo.</p>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="diag-table">
                            <thead>
                                <tr><th>ID</th><th>Curso / Foro</th><th>Asunto y Extracto</th><th>Autor / Fecha</th><th>Estado visibilidad</th><th>Recuperar</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($discussions as $d): ?>
                                    <?php
                                    $cid = (int)($d['forum_course'] ?: $d['course']);
                                    $gid = (int)$d['groupid'];
                                    $issues = [];
                                    if (empty($d['post_exists_id'])) $issues[] = "ERROR: firstpost (#{$d['firstpost']}) no existe en forum_posts";
                                    if (empty($d['author_exists_id'])) $issues[] = "ERROR: autor (UID {$d['post_userid']}) no existe en user";
                                    if (empty($d['usermod_exists_id'])) $issues[] = "ERROR: usermodified (UID {$d['usermodified']}) no existe en user";
                                    if ((int)$d['course'] !== $cid) $issues[] = "ERROR: course ({$d['course']}) != foro course ({$cid})";
                                    if ($gid > 0 && empty($groupsByCourse[$cid][$gid])) {
                                        $issues[] = "Grupo borrado (ID {$gid})";
                                    } elseif ($gid > 0) {
                                        $issues[] = "Solo grupo: " . $groupsByCourse[$cid][$gid];
                                    }
                                    if ((int)$d['timestart'] > $nowTs) $issues[] = "Programado futuro (" . date('d/m/Y H:i', (int)$d['timestart']) . ")";
                                    if ((int)$d['timeend'] > 0 && (int)$d['timeend'] < $nowTs) $issues[] = "Expirado (" . date('d/m/Y H:i', (int)$d['timeend']) . ")";
                                    $excerpt = trim(strip_tags((string)($d['message'] ?? '')));
                                    if (mb_strlen($excerpt) > 160) $excerpt = mb_substr($excerpt, 0, 160) . '...';
                                    ?>
                                    <tr>
                                        <td>#<?= (int)$d['id'] ?></td>
                                        <td>Curso #<?= $cid ?><br><strong><?= htmlspecialchars($d['forum_name'] ?? ('Foro #' . $d['forum'])) ?></strong> (ID #<?= (int)$d['forum'] ?>)</td>
                                        <td><strong><?= htmlspecialchars($d['name']) ?></strong><br><small style="color:#64748b;"><?= htmlspecialchars($excerpt) ?></small></td>
                                        <td><?= htmlspecialchars(trim($d['author_name']) ?: 'UID ' . $d['userid']) ?><br><small><?= $d['post_created'] ? date('d/m/Y H:i', (int)$d['post_created']) : '-' ?></small></td>
                                        <td>
                                            <?php if (empty($issues)): ?>
                                                <span class="tag tag-ok">Visible (Todos)</span>
                                            <?php else: ?>
                                                <?php foreach ($issues as $iss): ?>
                                                    <div style="margin-bottom:3px;"><span class="tag <?= strpos($iss, 'ERROR:') === 0 ? 'tag-err' : 'tag-warn' ?>"><?= htmlspecialchars($iss) ?></span></div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <form method="POST" style="display:flex;flex-direction:column;gap:6px;">
                                                <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                                                <input type="hidden" name="discussion_id" value="<?= (int)$d['id'] ?>">
                                                <button type="submit" name="action" value="make_visible" class="btn-primary" style="padding:5px 10px;font-size:0.75rem;">Reparar y hacer visible</button>
                                                <?php if (!empty($groupsByCourse[$cid])): ?>
                                                    <div style="display:flex;gap:4px;">
                                                        <select name="target_group_id" style="font-size:0.75rem;padding:4px;">
                                                            <?php foreach ($groupsByCourse[$cid] as $gIdOpt => $gNameOpt): ?>
                                                                <option value="<?= (int)$gIdOpt ?>" <?= $gid === (int)$gIdOpt ? 'selected' : '' ?>><?= htmlspecialchars($gNameOpt) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" name="action" value="assign_group" style="padding:4px 8px;font-size:0.75rem;border-radius:6px;border:1px solid #cbd5e1;cursor:pointer;">Asignar grupo</button>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($forumsByCourse[$cid]) && count($forumsByCourse[$cid]) > 1): ?>
                                                    <div style="display:flex;gap:4px;">
                                                        <select name="target_forum_id" style="font-size:0.75rem;padding:4px;">
                                                            <?php foreach ($forumsByCourse[$cid] as $tf): ?>
                                                                <option value="<?= (int)$tf['id'] ?>">#<?= (int)$tf['id'] ?> <?= htmlspecialchars($tf['name']) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" name="action" value="move_to_forum" style="padding:4px 8px;font-size:0.75rem;border-radius:6px;border:1px solid #cbd5e1;cursor:pointer;">Mover</button>
                                                    </div>
                                                <?php endif; ?>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($recycleItems)): ?>
                <div class="diag-card" style="border-left:4px solid #f59e0b;">
                    <h3 style="margin-top:0;">3. Papelera de reciclaje de Moodle (<?= count($recycleItems) ?> elementos)</h3>
                    <p style="font-size:0.85rem;color:#475569;">Estos elementos fueron eliminados recientemente y pueden restaurarse desde Moodle → Curso → <strong>Más → Papelera de reciclaje</strong>:</p>
                    <table class="diag-table">
                        <thead><tr><th>ID</th><th>Curso</th><th>Elemento eliminado</th><th>Fecha eliminación</th></tr></thead>
                        <tbody>
                            <?php foreach ($recycleItems as $ri): ?>
                                <tr>
                                    <td>#<?= (int)$ri['id'] ?></td>
                                    <td>Curso #<?= (int)$ri['courseid'] ?></td>
                                    <td><strong><?= htmlspecialchars($ri['name']) ?></strong></td>
                                    <td><?= date('d/m/Y H:i', (int)$ri['timecreated']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="diag-card">
                <h3 style="margin-top:0;">4. Historial de actividad en Foros (qué pasó, quién y cuándo)</h3>
                <?php if (empty($forumLogs)): ?>
                    <p style="color:#64748b;">No hay eventos de creación/borrado/modificación de foros registrados en estos cursos.</p>
                <?php else: ?>
                    <div style="overflow-x:auto;">
                        <table class="diag-table">
                            <thead><tr><th>Fecha y hora</th><th>Curso</th><th>Usuario</th><th>Acción</th><th>Objetivo</th><th>ID</th><th>IP</th></tr></thead>
                            <tbody>
                                <?php foreach ($forumLogs as $fl): ?>
                                    <tr>
                                        <td style="white-space:nowrap;"><?= date('d/m/Y H:i:s', (int)$fl['timecreated']) ?></td>
                                        <td>#<?= (int)$fl['courseid'] ?></td>
                                        <td><strong><?= htmlspecialchars(trim($fl['actor_name']) ?: '-') ?></strong></td>
                                        <td><span class="tag <?= $fl['action'] === 'deleted' ? 'tag-err' : ($fl['action'] === 'created' ? 'tag-ok' : 'tag-warn') ?>"><?= htmlspecialchars($fl['action']) ?></span></td>
                                        <td><?= htmlspecialchars($fl['target']) ?></td>
                                        <td>#<?= (int)$fl['objectid'] ?></td>
                                        <td><span class="ip-code"><?= htmlspecialchars($fl['ip'] ?? '-') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
