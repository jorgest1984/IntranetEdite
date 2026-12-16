<?php
// includes/MixtaHelper.php - Soporte centralizado para Formación Mixta (Presencial + Teleformación)

class MixtaHelper {
    private static $schemaChecked = false;

    /**
     * Normaliza cualquier variante textual de modalidad a un valor canónico.
     * Valores canónicos: 'Teleformación', 'Presencial', 'Mixta', 'Aula Virtual'
     */
    public static function normalizarModalidad($raw) {
        $v = mb_strtolower(trim((string)$raw), 'UTF-8');
        if ($v === '' || $v === 'teleformacion' || $v === 'teleformación' || $v === 'online' || $v === 'distancia') {
            return 'Teleformación';
        }
        if ($v === 'presencial') {
            return 'Presencial';
        }
        if ($v === 'mixta' || $v === 'bimodal' || strpos($v, 'mixt') !== false) {
            return 'Mixta';
        }
        if ($v === 'aula virtual' || $v === 'aulavirtual') {
            return 'Aula Virtual';
        }
        return trim((string)$raw);
    }

    /**
     * Normaliza la modalidad de una sesión o unidad didáctica ('Presencial', 'Teleformación' o 'Mixta').
     */
    public static function normalizarModalidadItem($raw, $default = 'Teleformación') {
        $v = mb_strtolower(trim((string)$raw), 'UTF-8');
        if ($v === '') return $default;
        if (strpos($v, 'presenc') !== false) return 'Presencial';
        if (strpos($v, 'mixt') !== false || strpos($v, 'bimod') !== false) return 'Mixta';
        if (strpos($v, 'telef') !== false || strpos($v, 'online') !== false || strpos($v, 'virtual') !== false) return 'Teleformación';
        return $default;
    }

    public static function esMixta($modalidad) {
        return self::normalizarModalidad($modalidad) === 'Mixta';
    }

    public static function esPresencial($modalidad) {
        return self::normalizarModalidad($modalidad) === 'Presencial';
    }

    /**
     * Asegura de forma idempotente todas las columnas y tablas necesarias para formación mixta.
     */
    public static function ensureSchema($pdo) {
        if (self::$schemaChecked) return;
        self::$schemaChecked = true;

        try {
            // 1. acciones_formativas: asegurar p, d, t (horas presencial, distancia, teleformación)
            $colsAf = $pdo->query("SHOW COLUMNS FROM acciones_formativas")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('p', $colsAf)) {
                $pdo->exec("ALTER TABLE acciones_formativas ADD COLUMN p DECIMAL(6,2) DEFAULT 0");
            }
            if (!in_array('d', $colsAf)) {
                $pdo->exec("ALTER TABLE acciones_formativas ADD COLUMN d DECIMAL(6,2) DEFAULT 0");
            }
            if (!in_array('t', $colsAf)) {
                $pdo->exec("ALTER TABLE acciones_formativas ADD COLUMN t DECIMAL(6,2) DEFAULT 0");
            }
        } catch (Exception $e) {
            error_log("MixtaHelper ensureSchema acciones_formativas: " . $e->getMessage());
        }

        try {
            // 2. grupos: horas_presenciales y horas_teleformacion
            $colsGr = $pdo->query("SHOW COLUMNS FROM grupos")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('horas_presenciales', $colsGr)) {
                $pdo->exec("ALTER TABLE grupos ADD COLUMN horas_presenciales DECIMAL(6,2) NULL DEFAULT NULL");
            }
            if (!in_array('horas_teleformacion', $colsGr)) {
                $pdo->exec("ALTER TABLE grupos ADD COLUMN horas_teleformacion DECIMAL(6,2) NULL DEFAULT NULL");
            }
            if (!in_array('aclaracion_horario_presencial', $colsGr)) {
                $pdo->exec("ALTER TABLE grupos ADD COLUMN aclaracion_horario_presencial TEXT NULL");
            }
            if (!in_array('aclaracion_horario_teleformacion', $colsGr)) {
                $pdo->exec("ALTER TABLE grupos ADD COLUMN aclaracion_horario_teleformacion TEXT NULL");
            }
        } catch (Exception $e) {
            error_log("MixtaHelper ensureSchema grupos: " . $e->getMessage());
        }

        try {
            // 3. unidades_didacticas: asegurar tabla y columnas modalidad, horas_presenciales, horas_teleformacion
            $pdo->exec("CREATE TABLE IF NOT EXISTS unidades_didacticas (
                id INT AUTO_INCREMENT PRIMARY KEY,
                accion_id INT NOT NULL,
                numero_unidad INT NOT NULL,
                titulo VARCHAR(255) NOT NULL,
                horas DECIMAL(5,2) NOT NULL DEFAULT 0,
                temas TEXT NULL,
                modalidad VARCHAR(30) NOT NULL DEFAULT 'Teleformación',
                horas_presenciales DECIMAL(5,2) NOT NULL DEFAULT 0,
                horas_teleformacion DECIMAL(5,2) NOT NULL DEFAULT 0,
                INDEX (accion_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            $colsUd = $pdo->query("SHOW COLUMNS FROM unidades_didacticas")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('modalidad', $colsUd)) {
                $pdo->exec("ALTER TABLE unidades_didacticas ADD COLUMN modalidad VARCHAR(30) NOT NULL DEFAULT 'Teleformación'");
            }
            if (!in_array('horas_presenciales', $colsUd)) {
                $pdo->exec("ALTER TABLE unidades_didacticas ADD COLUMN horas_presenciales DECIMAL(5,2) NOT NULL DEFAULT 0");
            }
            if (!in_array('horas_teleformacion', $colsUd)) {
                $pdo->exec("ALTER TABLE unidades_didacticas ADD COLUMN horas_teleformacion DECIMAL(5,2) NOT NULL DEFAULT 0");
            }
        } catch (Exception $e) {
            error_log("MixtaHelper ensureSchema unidades_didacticas: " . $e->getMessage());
        }

        try {
            // 4. calendario_sesiones: asegurar tabla y columnas modalidad, unidad_id, observaciones
            $pdo->exec("CREATE TABLE IF NOT EXISTS calendario_sesiones (
                id INT AUTO_INCREMENT PRIMARY KEY,
                grupo_id INT NOT NULL,
                modalidad VARCHAR(30) NOT NULL DEFAULT 'Presencial',
                tipo_programa VARCHAR(50) DEFAULT 'Formación',
                centro_id INT NULL,
                aula VARCHAR(150) DEFAULT '',
                unidad_id INT NULL,
                fecha DATE NOT NULL,
                hora_inicio TIME NOT NULL,
                hora_fin TIME NOT NULL,
                duracion_minutos INT NOT NULL DEFAULT 60,
                observaciones VARCHAR(255) DEFAULT '',
                publicado TINYINT(1) DEFAULT 0,
                creado_por INT NULL,
                creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_grupo_fecha (grupo_id, fecha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            $colsCs = $pdo->query("SHOW COLUMNS FROM calendario_sesiones")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('modalidad', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN modalidad VARCHAR(30) NOT NULL DEFAULT 'Presencial' AFTER grupo_id");
            }
            if (!in_array('unidad_id', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN unidad_id INT NULL AFTER aula");
            }
            if (!in_array('observaciones', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN observaciones VARCHAR(255) DEFAULT '' AFTER duracion_minutos");
            }
            if (!in_array('hora_manana_inicio', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN hora_manana_inicio TIME NULL AFTER hora_fin");
            }
            if (!in_array('hora_manana_fin', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN hora_manana_fin TIME NULL AFTER hora_manana_inicio");
            }
            if (!in_array('hora_tarde_inicio', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN hora_tarde_inicio TIME NULL AFTER hora_manana_fin");
            }
            if (!in_array('hora_tarde_fin', $colsCs)) {
                $pdo->exec("ALTER TABLE calendario_sesiones ADD COLUMN hora_tarde_fin TIME NULL AFTER hora_tarde_inicio");
            }
        } catch (Exception $e) {
            error_log("MixtaHelper ensureSchema calendario_sesiones: " . $e->getMessage());
        }

        try {
            // 5. grupo_formadores_modalidad: formadores por modalidad (Presencial / Teleformación) con sus horas
            $pdo->exec("CREATE TABLE IF NOT EXISTS grupo_formadores_modalidad (
                id INT AUTO_INCREMENT PRIMARY KEY,
                grupo_id INT NOT NULL,
                modalidad VARCHAR(30) NOT NULL DEFAULT 'Presencial',
                usuario_id INT NOT NULL,
                horas DECIMAL(6,2) NOT NULL DEFAULT 0,
                creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_gfm_grupo_mod (grupo_id, modalidad)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        } catch (Exception $e) {
            error_log("MixtaHelper ensureSchema grupo_formadores_modalidad: " . $e->getMessage());
        }
    }

    /**
     * Obtiene las horas objetivo (total, presenciales, teleformacion) para un grupo/AF.
     */
    public static function getHorasObjetivo($grupoRow, $afRow = null) {
        $modalidad = self::normalizarModalidad($grupoRow['modalidad'] ?? ($afRow['modalidad'] ?? 'Teleformación'));
        $total = (float)($grupoRow['horas_af'] ?? ($grupoRow['horas'] ?? ($afRow['duracion'] ?? 0)));
        if ($total <= 0 && $afRow) {
            $total = (float)($afRow['duracion'] ?? 0);
        }

        $hp = isset($grupoRow['horas_presenciales']) && $grupoRow['horas_presenciales'] !== null && $grupoRow['horas_presenciales'] !== ''
            ? (float)$grupoRow['horas_presenciales']
            : (float)($afRow['p'] ?? ($grupoRow['af_p'] ?? 0));

        $ht = isset($grupoRow['horas_teleformacion']) && $grupoRow['horas_teleformacion'] !== null && $grupoRow['horas_teleformacion'] !== ''
            ? (float)$grupoRow['horas_teleformacion']
            : (float)($afRow['t'] ?? ($grupoRow['af_t'] ?? 0));

        if ($modalidad === 'Presencial' && $hp <= 0 && $total > 0) {
            $hp = $total;
            $ht = 0.0;
        } elseif (($modalidad === 'Teleformación' || $modalidad === 'Aula Virtual') && $ht <= 0 && $total > 0) {
            $ht = $total;
            $hp = 0.0;
        }

        return [
            'modalidad' => $modalidad,
            'es_mixta' => ($modalidad === 'Mixta'),
            'total' => round($total, 2),
            'presenciales' => round($hp, 2),
            'teleformacion' => round($ht, 2)
        ];
    }

    /**
     * Calcula horas presenciales y de teleformación de una fila de unidad didáctica.
     */
    public static function getHorasUnidad($u, $modalidadAf = 'Teleformación') {
        $horas = (float)($u['horas'] ?? 0);
        $modAf = self::normalizarModalidad($modalidadAf);
        $modU = self::normalizarModalidadItem($u['modalidad'] ?? '', $modAf === 'Presencial' ? 'Presencial' : 'Teleformación');
        $hp = (float)($u['horas_presenciales'] ?? 0);
        $ht = (float)($u['horas_teleformacion'] ?? 0);

        if ($modU === 'Mixta') {
            if ($hp <= 0 && $ht <= 0 && $horas > 0) {
                $ht = $horas;
            }
            $total = ($hp + $ht) > 0 ? ($hp + $ht) : $horas;
            return ['modalidad' => 'Mixta', 'presenciales' => round($hp, 2), 'teleformacion' => round($ht, 2), 'total' => round($total, 2)];
        }
        if ($modU === 'Presencial') {
            $val = $hp > 0 ? $hp : $horas;
            return ['modalidad' => 'Presencial', 'presenciales' => round($val, 2), 'teleformacion' => 0.0, 'total' => round($val, 2)];
        }
        $val = $ht > 0 ? $ht : $horas;
        return ['modalidad' => 'Teleformación', 'presenciales' => 0.0, 'teleformacion' => round($val, 2), 'total' => round($val, 2)];
    }

    /**
     * Resume las sesiones programadas en calendario_sesiones para un grupo.
     */
    public static function getResumenSesiones($pdo, $grupo_id) {
        self::ensureSchema($pdo);
        $stmt = $pdo->prepare("
            SELECT modalidad, COUNT(*) as num_sesiones, COALESCE(SUM(duracion_minutos), 0) as total_minutos
            FROM calendario_sesiones
            WHERE grupo_id = ?
            GROUP BY modalidad
        ");
        $stmt->execute([$grupo_id]);
        $res = [
            'presencial_sesiones' => 0,
            'presencial_minutos' => 0,
            'presencial_horas' => 0.0,
            'teleformacion_sesiones' => 0,
            'teleformacion_minutos' => 0,
            'teleformacion_horas' => 0.0,
            'total_sesiones' => 0,
            'total_minutos' => 0,
            'total_horas' => 0.0
        ];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $mod = self::normalizarModalidadItem($row['modalidad'], 'Presencial');
            $cnt = (int)$row['num_sesiones'];
            $min = (int)$row['total_minutos'];
            if ($mod === 'Presencial') {
                $res['presencial_sesiones'] += $cnt;
                $res['presencial_minutos'] += $min;
            } else {
                $res['teleformacion_sesiones'] += $cnt;
                $res['teleformacion_minutos'] += $min;
            }
            $res['total_sesiones'] += $cnt;
            $res['total_minutos'] += $min;
        }
        $res['presencial_horas'] = round($res['presencial_minutos'] / 60, 2);
        $res['teleformacion_horas'] = round($res['teleformacion_minutos'] / 60, 2);
        $res['total_horas'] = round($res['total_minutos'] / 60, 2);
        return $res;
    }

    /**
     * Formatea un número de horas evitando decimales innecesarios (ej. 20 -> "20", 12.5 -> "12,5").
     */
    public static function formatHoras($h) {
        $h = (float)$h;
        if (floor($h) == $h) {
            return (string)(int)$h;
        }
        return str_replace('.', ',', rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.'));
    }
}
