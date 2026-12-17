<?php
// includes/FechaHitoHelper.php - Cálculo preciso de hitos FUNDAE (Fecha 25% y 50%) respetando calendario y festivos

class FechaHitoHelper {
    private static $festivosCache = null;

    /**
     * Devuelve el mapa [YYYY-MM-DD => true] de festivos/vacaciones en calendario_dias
     * más los festivos nacionales fijos de España para los años implicados.
     */
    public static function getFestivosSet(PDO $pdo, array $years = []): array {
        if (self::$festivosCache === null) {
            self::$festivosCache = [];
            try {
                $st = $pdo->query("SELECT fecha FROM calendario_dias WHERE es_nacional = 1 OR es_vacacion = 1");
                if ($st) {
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $f) {
                        if ($f) self::$festivosCache[substr((string)$f, 0, 10)] = true;
                    }
                }
            } catch (Throwable $e) {}
        }

        $set = self::$festivosCache;
        $fixedNational = ['01-01', '01-06', '05-01', '08-15', '10-12', '11-01', '12-06', '12-08', '12-25'];
        foreach ($years as $y) {
            $yi = (int)$y;
            if ($yi >= 2000 && $yi <= 2100) {
                foreach ($fixedNational as $md) {
                    $set["{$yi}-{$md}"] = true;
                }
            }
        }
        return $set;
    }

    /**
     * Calcula ['fecha_25' => 'YYYY-MM-DD'|null, 'fecha_50' => 'YYYY-MM-DD'|null, 'fuente' => string]
     * Prioridad 1: Sesiones reales en calendario_sesiones (acumulando minutos/sesiones).
     * Prioridad 2: Días lectivos (L-V o días configurados) excluyendo festivos/vacaciones.
     */
    public static function calcularHitos(PDO $pdo, int $grupoId, ?string $fechaInicio, ?string $fechaFin, ?array $allowedIsoDays = null): array {
        // 1. Prioridad 1: Sesiones reales en calendario_sesiones
        if ($grupoId > 0) {
            try {
                $st = $pdo->prepare("
                    SELECT fecha, SUM(COALESCE(NULLIF(duracion_minutos, 0), 60)) as mins
                    FROM calendario_sesiones
                    WHERE grupo_id = ? AND fecha IS NOT NULL
                    GROUP BY fecha
                    ORDER BY fecha ASC
                ");
                $st->execute([$grupoId]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($rows)) {
                    $totalMins = 0;
                    foreach ($rows as $r) $totalMins += (float)$r['mins'];
                    if ($totalMins > 0) {
                        $target25 = $totalMins * 0.25;
                        $target50 = $totalMins * 0.50;
                        $acc = 0.0;
                        $f25 = null;
                        $f50 = null;
                        foreach ($rows as $r) {
                            $acc += (float)$r['mins'];
                            if ($f25 === null && $acc >= $target25) $f25 = substr((string)$r['fecha'], 0, 10);
                            if ($f50 === null && $acc >= $target50) $f50 = substr((string)$r['fecha'], 0, 10);
                        }
                        return [
                            'fecha_25' => $f25 ?: substr((string)$rows[0]['fecha'], 0, 10),
                            'fecha_50' => $f50 ?: substr((string)$rows[count($rows) - 1]['fecha'], 0, 10),
                            'fuente'   => 'calendario_sesiones'
                        ];
                    }
                }
            } catch (Throwable $e) {}
        }

        // 2. Prioridad 2: Días lectivos entre fechaInicio y fechaFin excluyendo festivos y fines de semana
        if (empty($fechaInicio) || empty($fechaFin)) {
            return ['fecha_25' => null, 'fecha_50' => null, 'fuente' => 'none'];
        }
        $tsIni = strtotime($fechaInicio);
        $tsFin = strtotime($fechaFin);
        if (!$tsIni || !$tsFin || $tsFin < $tsIni) {
            return ['fecha_25' => null, 'fecha_50' => null, 'fuente' => 'none'];
        }

        $y1 = (int)date('Y', $tsIni);
        $y2 = (int)date('Y', $tsFin);
        $years = range($y1, $y2);
        $festivos = self::getFestivosSet($pdo, $years);
        $daysFilter = !empty($allowedIsoDays) ? $allowedIsoDays : [1, 2, 3, 4, 5];

        $lectivos = [];
        for ($t = $tsIni; $t <= $tsFin; $t = strtotime('+1 day', $t)) {
            $isoDow = (int)date('N', $t);
            $fStr = date('Y-m-d', $t);
            if (in_array($isoDow, $daysFilter, true) && !isset($festivos[$fStr])) {
                $lectivos[] = $fStr;
            }
        }

        if (empty($lectivos)) {
            $diffDays = (int)round(($tsFin - $tsIni) / 86400);
            return [
                'fecha_25' => date('Y-m-d', strtotime('+' . (int)round($diffDays * 0.25) . ' days', $tsIni)),
                'fecha_50' => date('Y-m-d', strtotime('+' . (int)round($diffDays * 0.50) . ' days', $tsIni)),
                'fuente'   => 'naturales'
            ];
        }

        $n = count($lectivos);
        $idx25 = max(0, min($n - 1, (int)ceil($n * 0.25) - 1));
        $idx50 = max(0, min($n - 1, (int)ceil($n * 0.50) - 1));

        return [
            'fecha_25' => $lectivos[$idx25],
            'fecha_50' => $lectivos[$idx50],
            'fuente'   => 'lectivos_sin_festivos'
        ];
    }

    /**
     * Resuelve la Fecha 25% efectiva para mostrar en PDFs/informes:
     * - Si no hay fecha guardada, calcula la real.
     * - Si la fecha guardada coincide exactamente con el cálculo antiguo ingenuo de días naturales
     *   (sin festivos ni calendario), la sustituye por la fecha real descontando festivos / usando sesiones.
     * - Si el coordinador introdujo manualmente otra fecha distinta, la respeta.
     */
    public static function resolverFecha25Efectiva(PDO $pdo, int $grupoId, ?string $fechaInicio, ?string $fechaFin, ?string $fecha25Guardada): ?string {
        $guardada = $fecha25Guardada ? substr(trim($fecha25Guardada), 0, 10) : '';
        $calc = self::calcularHitos($pdo, $grupoId, $fechaInicio, $fechaFin);

        if ($guardada === '') {
            return $calc['fecha_25'];
        }

        // Detectar si la fecha guardada provenía del cálculo antiguo de días naturales sin festivos
        if (!empty($fechaInicio) && !empty($fechaFin) && !empty($calc['fecha_25'])) {
            $tsIni = strtotime($fechaInicio);
            $tsFin = strtotime($fechaFin);
            if ($tsIni && $tsFin && $tsFin >= $tsIni) {
                $diffDays = (int)round(($tsFin - $tsIni) / 86400);
                $naive25 = date('Y-m-d', strtotime('+' . (int)round($diffDays * 0.25) . ' days', $tsIni));
                if ($guardada === $naive25 && $calc['fecha_25'] !== $naive25) {
                    return $calc['fecha_25'];
                }
            }
        }

        return $guardada;
    }
}
