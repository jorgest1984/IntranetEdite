<?php
// includes/FechaHitoHelper.php - Cálculo preciso de hitos FUNDAE (Fecha 15%, 25% y 50%)
// respetando calendario, festivos y redondeo hacia abajo (floor) igual que la plataforma antigua.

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

    private static function fmtEsDate(?string $iso): string {
        if (empty($iso)) return '';
        $ts = strtotime($iso);
        return $ts ? date('d/m/Y', $ts) : '';
    }

    /**
     * Calcula los hitos usando redondeo hacia abajo (floor), igual que la plataforma antigua:
     * - Prioridad 1: Sesiones reales en calendario_sesiones (por fecha/sesión).
     * - Prioridad 2: Días lectivos (L-V o días configurados) excluyendo festivos/vacaciones.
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
                    $n = count($rows);
                    $num15 = max(1, (int)floor($n * 0.15));
                    $num25 = max(1, (int)floor($n * 0.25));
                    $num50 = max(1, (int)floor($n * 0.50));
                    $idx15 = min($n - 1, $num15 - 1);
                    $idx25 = min($n - 1, $num25 - 1);
                    $idx50 = min($n - 1, $num50 - 1);

                    $f15 = substr((string)$rows[$idx15]['fecha'], 0, 10);
                    $f25 = substr((string)$rows[$idx25]['fecha'], 0, 10);
                    $f50 = substr((string)$rows[$idx50]['fecha'], 0, 10);
                    $fPrev = $idx25 > 0 ? substr((string)$rows[$idx25 - 1]['fecha'], 0, 10) : $f25;

                    return [
                        'fecha_15'        => $f15,
                        'fecha_25'        => $f25,
                        'fecha_50'        => $f50,
                        'sesion_anterior' => $fPrev,
                        'sesion_15'       => "sesión {$num15} - " . self::fmtEsDate($f15),
                        'sesion_25'       => "sesión {$num25} - " . self::fmtEsDate($f25),
                        'sesion_50'       => "sesión {$num50} - " . self::fmtEsDate($f50),
                        'fuente'          => 'calendario_sesiones'
                    ];
                }
            } catch (Throwable $e) {}
        }

        // 2. Prioridad 2: Días lectivos entre fechaInicio y fechaFin excluyendo festivos y fines de semana
        if (empty($fechaInicio) || empty($fechaFin)) {
            return ['fecha_15' => null, 'fecha_25' => null, 'fecha_50' => null, 'sesion_anterior' => null, 'sesion_15' => '', 'sesion_25' => '', 'sesion_50' => '', 'fuente' => 'none'];
        }
        $tsIni = strtotime($fechaInicio);
        $tsFin = strtotime($fechaFin);
        if (!$tsIni || !$tsFin || $tsFin < $tsIni) {
            return ['fecha_15' => null, 'fecha_25' => null, 'fecha_50' => null, 'sesion_anterior' => null, 'sesion_15' => '', 'sesion_25' => '', 'sesion_50' => '', 'fuente' => 'none'];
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
            $f25 = date('Y-m-d', strtotime('+' . (int)floor($diffDays * 0.25) . ' days', $tsIni));
            $f50 = date('Y-m-d', strtotime('+' . (int)floor($diffDays * 0.50) . ' days', $tsIni));
            return [
                'fecha_15'        => null,
                'fecha_25'        => $f25,
                'fecha_50'        => $f50,
                'sesion_anterior' => null,
                'sesion_15'       => '',
                'sesion_25'       => '',
                'sesion_50'       => '',
                'fuente'          => 'naturales'
            ];
        }

        $n = count($lectivos);
        $num15 = max(1, (int)floor($n * 0.15));
        $num25 = max(1, (int)floor($n * 0.25));
        $num50 = max(1, (int)floor($n * 0.50));
        $idx15 = min($n - 1, $num15 - 1);
        $idx25 = min($n - 1, $num25 - 1);
        $idx50 = min($n - 1, $num50 - 1);

        $f15 = $lectivos[$idx15];
        $f25 = $lectivos[$idx25];
        $f50 = $lectivos[$idx50];
        $fPrev = $idx25 > 0 ? $lectivos[$idx25 - 1] : $f25;

        return [
            'fecha_15'        => $f15,
            'fecha_25'        => $f25,
            'fecha_50'        => $f50,
            'sesion_anterior' => $fPrev,
            'sesion_15'       => "sesión {$num15} - " . self::fmtEsDate($f15),
            'sesion_25'       => "sesión {$num25} - " . self::fmtEsDate($f25),
            'sesion_50'       => "sesión {$num50} - " . self::fmtEsDate($f50),
            'fuente'          => 'lectivos_sin_festivos'
        ];
    }

    /**
     * Resuelve la Fecha 25% efectiva para mostrar en ficha/PDFs/informes:
     * - Si no hay fecha guardada, calcula la real (floor).
     * - Si la fecha guardada coincide con el cálculo antiguo de días naturales sin festivos,
     *   la sustituye automáticamente por la fecha real (sesiones o lectivos sin festivos).
     * - Si el coordinador introdujo manualmente otra fecha distinta, la respeta.
     */
    public static function resolverFecha25Efectiva(PDO $pdo, int $grupoId, ?string $fechaInicio, ?string $fechaFin, ?string $fecha25Guardada): ?string {
        $guardada = $fecha25Guardada ? substr(trim($fecha25Guardada), 0, 10) : '';
        $calc = self::calcularHitos($pdo, $grupoId, $fechaInicio, $fechaFin);

        if ($guardada === '') {
            return $calc['fecha_25'];
        }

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

    /**
     * Resuelve la Fecha 50% (1/2 curso) efectiva con la misma lógica que resolverFecha25Efectiva.
     */
    public static function resolverFecha50Efectiva(PDO $pdo, int $grupoId, ?string $fechaInicio, ?string $fechaFin, ?string $fecha50Guardada): ?string {
        $guardada = $fecha50Guardada ? substr(trim($fecha50Guardada), 0, 10) : '';
        $calc = self::calcularHitos($pdo, $grupoId, $fechaInicio, $fechaFin);

        if ($guardada === '') {
            return $calc['fecha_50'];
        }

        if (!empty($fechaInicio) && !empty($fechaFin) && !empty($calc['fecha_50'])) {
            $tsIni = strtotime($fechaInicio);
            $tsFin = strtotime($fechaFin);
            if ($tsIni && $tsFin && $tsFin >= $tsIni) {
                $diffDays = (int)round(($tsFin - $tsIni) / 86400);
                $naive50 = date('Y-m-d', strtotime('+' . (int)round($diffDays * 0.50) . ' days', $tsIni));
                if ($guardada === $naive50 && $calc['fecha_50'] !== $naive50) {
                    return $calc['fecha_50'];
                }
            }
        }

        return $guardada;
    }
}
