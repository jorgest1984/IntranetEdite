<?php
// includes/inspector_helper.php
// Generación automática y aprovisionamiento en Moodle de credenciales de Inspector (FUNDAE / SEPE)

if (!function_exists('generate_inspector_password')) {
    /**
     * Genera una contraseña segura compatible con la política estricta de Moodle:
     * >= 8 caracteres (11), >= 1 dígito, >= 1 minúscula, >= 1 mayúscula y >= 1 carácter especial (*, -, #).
     */
    function generate_inspector_password(): string {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $specials = '*-#';
        $all = $upper . $lower . $digits;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];
        for ($i = 0; $i < 4; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        shuffle($chars);
        $spec = $specials[random_int(0, strlen($specials) - 1)];
        return implode('', $chars) . $spec;
    }
}

if (!function_exists('generate_inspector_username')) {
    /**
     * Genera un nombre de usuario único para el inspector del grupo siguiendo la convención histórica.
     * Ej: e2026005g2 o bon2601g1
     */
    function generate_inspector_username(PDO $pdo, array $grupoRow): string {
        $yearFull = date('Y');
        if (!empty($grupoRow['fecha_inicio']) && preg_match('/^(\d{4})/', $grupoRow['fecha_inicio'], $m)) {
            $yearFull = $m[1];
        }
        $yearShort = substr($yearFull, -2);

        $exp = strtoupper(trim((string)($grupoRow['expediente'] ?? $grupoRow['conv_expediente'] ?? '')));
        $isBonif = (strpos($exp, 'B') === 0 || stripos($exp, 'BONIF') !== false);

        $numAccionRaw = preg_replace('/\D+/', '', (string)($grupoRow['num_accion'] ?? ''));
        $accionCode = $numAccionRaw !== '' ? str_pad($numAccionRaw, 3, '0', STR_PAD_LEFT) : str_pad((string)($grupoRow['accion_id'] ?? $grupoRow['id']), 3, '0', STR_PAD_LEFT);

        $numGrupoRaw = preg_replace('/[^a-zA-Z0-9]/', '', (string)($grupoRow['numero_grupo'] ?? '1'));
        $numGrupoClean = strtolower(ltrim($numGrupoRaw, 'gG'));
        if ($numGrupoClean === '') {
            $numGrupoClean = (string)($grupoRow['id'] ?? '1');
        }

        $base = $isBonif
            ? ('bon' . $yearShort . ltrim($accionCode, '0') . 'g' . $numGrupoClean)
            : ('e' . $yearFull . $accionCode . 'g' . $numGrupoClean);

        $base = preg_replace('/[^a-z0-9]/', '', strtolower($base));
        if (strlen($base) < 5) {
            $base = 'e' . $yearFull . 'g' . (int)($grupoRow['id'] ?? 1);
        }

        // Comprobar unicidad en la tabla grupos
        $candidate = $base;
        $grupoId = (int)($grupoRow['id'] ?? 0);
        $suffix = 2;
        while (true) {
            $stmt = $pdo->prepare("SELECT id FROM grupos WHERE LOWER(usuario_gestor) = LOWER(?) AND id != ? LIMIT 1");
            $stmt->execute([$candidate, $grupoId]);
            if (!$stmt->fetchColumn()) {
                return $candidate;
            }
            $candidate = $base . '_' . $suffix;
            $suffix++;
            if ($suffix > 50) {
                return $base . '_' . $grupoId;
            }
        }
    }
}

if (!function_exists('ensure_group_inspector')) {
    /**
     * Garantiza que un grupo tenga usuario_gestor y contrasena_gestor generados, guardados en BD
     * y aprovisionados en Moodle como Inspector SEPE (rol profesor sin edición).
     */
    function ensure_group_inspector(PDO $pdo, int $grupoId, bool $provisionMoodle = true): array {
        $result = [
            'usuario_gestor' => '',
            'contrasena_gestor' => '',
            'generated' => false,
            'moodle_synced' => false,
            'moodle_course_id' => 0
        ];

        if ($grupoId <= 0) {
            return $result;
        }

        $stmt = $pdo->prepare("
            SELECT g.*, af.num_accion, af.id_plataforma as af_id_plataforma, af.curso_id as af_curso_id,
                   c.moodle_id as curso_moodle_id,
                   co.codigo_expediente as conv_expediente
            FROM grupos g
            LEFT JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos c ON COALESCE(NULLIF(g.curso_id, 0), af.curso_id) = c.id
            LEFT JOIN planes p ON af.plan_id = p.id
            LEFT JOIN convocatorias co ON p.convocatoria_id = co.id
            WHERE g.id = ?
            LIMIT 1
        ");
        $stmt->execute([$grupoId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $result;
        }

        $usuario = trim((string)($row['usuario_gestor'] ?? ''));
        $clave = trim((string)($row['contrasena_gestor'] ?? ''));
        $changed = false;

        if ($usuario === '') {
            $usuario = generate_inspector_username($pdo, $row);
            $changed = true;
        }
        if ($clave === '') {
            $clave = generate_inspector_password();
            $changed = true;
        }

        if ($changed) {
            $upd = $pdo->prepare("UPDATE grupos SET usuario_gestor = ?, contrasena_gestor = ? WHERE id = ?");
            $upd->execute([$usuario, $clave, $grupoId]);
            $result['generated'] = true;
        }

        $result['usuario_gestor'] = $usuario;
        $result['contrasena_gestor'] = $clave;

        if ($provisionMoodle && $usuario !== '') {
            try {
                require_once __DIR__ . '/moodle_api.php';
                $moodle = new MoodleAPI($pdo);
                if ($moodle->isConfigured()) {
                    $courseRef = '';
                    if (!empty($row['codigo_plat'])) {
                        $courseRef = $row['codigo_plat'];
                    } elseif (!empty($row['id_plataforma'])) {
                        $courseRef = $row['id_plataforma'];
                    } elseif (!empty($row['af_id_plataforma'])) {
                        $courseRef = $row['af_id_plataforma'];
                    } elseif (!empty($row['curso_moodle_id'])) {
                        $courseRef = $row['curso_moodle_id'];
                    }

                    $cId = $courseRef !== '' ? $moodle->findCourseId($courseRef) : null;
                    if (!$cId && is_numeric($courseRef) && (int)$courseRef > 0) {
                        $cId = (int)$courseRef;
                    }
                    if ($cId) {
                        $result['moodle_course_id'] = (int)$cId;
                        $moodleGroupId = (!empty($row['id_plataforma']) && is_numeric($row['id_plataforma']) && (int)$row['id_plataforma'] !== (int)$cId)
                            ? (int)$row['id_plataforma']
                            : null;
                        $moodle->provisionInspector((int)$cId, $moodleGroupId, $usuario, $clave);
                        $result['moodle_synced'] = true;
                    }
                }
            } catch (Throwable $e) {
                // No bloquear el flujo local si Moodle no responde temporalmente
            }
        }

        return $result;
    }
}
