<?php
// includes/MoodleCourseResolver.php
// Resolución estricta y segura de Acción Formativa y Grupo sin mezclar jamás cursos distintos.

class MoodleCourseResolver {
    /**
     * Comprueba si una fila (accion + grupo + curso) coincide con un course_id de Moodle dado.
     */
    public static function matchesMoodleCourse($row, $moodleCourseId) {
        $mid = (int)$moodleCourseId;
        if ($mid <= 0 || !$row) return false;
        $candidates = [
            (int)($row['id_plataforma'] ?? 0),
            (int)($row['af_id_plataforma'] ?? 0),
            (int)($row['moodle_id'] ?? 0),
            (int)($row['curso_moodle_id'] ?? 0),
            (int)($row['grupo_id_plataforma'] ?? 0),
            (int)($row['grupo_codigo_plat'] ?? 0),
        ];
        return in_array($mid, $candidates, true);
    }

    /**
     * Busca una Acción Formativa exclusivamente por ID de curso de Moodle.
     * Si no está vinculada aún en BD local, consulta mdl_course (shortname/fullname) en MoodleDB
     * como respaldo seguro por nombre/código exacto. Nunca adivina por IDs locales numéricos.
     */
    public static function findAccionByMoodleId($pdo, $moodleCourseId, &$moodleCourseMeta = null) {
        $mid = (int)$moodleCourseId;
        if ($mid <= 0) return null;

        // 1. acciones_formativas.id_plataforma
        $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id_plataforma = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$mid]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;

        // 2. cursos.moodle_id -> acciones_formativas
        $stCur = $pdo->prepare("SELECT id, moodle_id FROM cursos WHERE moodle_id = ? ORDER BY id DESC LIMIT 1");
        $stCur->execute([$mid]);
        if ($curRow = $stCur->fetch(PDO::FETCH_ASSOC)) {
            $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ? OR id_plataforma = ? ORDER BY id DESC LIMIT 1");
            $st->execute([$curRow['id'], $curRow['moodle_id']]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;
        }

        // 3. grupos.id_plataforma o grupos.codigo_plat -> acciones_formativas
        $stG = $pdo->prepare("SELECT accion_id FROM grupos WHERE id_plataforma = ? OR codigo_plat = ? ORDER BY id DESC LIMIT 1");
        $stG->execute([$mid, (string)$mid]);
        if ($accId = (int)$stG->fetchColumn()) {
            $st = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
            $st->execute([$accId]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;
        }

        // 4. Respaldo seguro vía MoodleDB: leer shortname y fullname real de mdl_course y emparejar por código/título
        try {
            if (file_exists(__DIR__ . '/moodle_db.php')) {
                require_once __DIR__ . '/moodle_db.php';
                $mdb = new MoodleDB();
                if ($mdb->isConnected()) {
                    $mpdo = $mdb->getPDO();
                    $pref = $mdb->getTablePrefix();
                    $stMC = $mpdo->prepare("SELECT id, shortname, fullname FROM {$pref}course WHERE id = ? LIMIT 1");
                    $stMC->execute([$mid]);
                    $mc = $stMC->fetch(PDO::FETCH_ASSOC);
                    if ($mc) {
                        $moodleCourseMeta = $mc;
                        $short = trim((string)($mc['shortname'] ?? ''));
                        $full = trim((string)($mc['fullname'] ?? ''));

                        // 4a. Coincidencia exacta por abreviatura o cursos.nombre_corto
                        if ($short !== '') {
                            $stA = $pdo->prepare("
                                SELECT af.*
                                FROM acciones_formativas af
                                LEFT JOIN cursos c ON af.curso_id = c.id
                                WHERE LOWER(TRIM(af.abreviatura)) = LOWER(?)
                                   OR LOWER(TRIM(c.nombre_corto)) = LOWER(?)
                                ORDER BY af.id DESC LIMIT 1
                            ");
                            $stA->execute([$short, $short]);
                            if ($row = $stA->fetch(PDO::FETCH_ASSOC)) return $row;
                        }

                        // 4b. Coincidencia por código de especialidad tipo ADGD061PO / ADGG057PO dentro de shortname o fullname
                        if (preg_match('/\b([A-Z]{4}\d{3,4}[A-Z]{0,2})\b/i', $short . ' ' . $full, $mCode)) {
                            $code = strtoupper($mCode[1]);
                            $stA = $pdo->prepare("
                                SELECT af.*
                                FROM acciones_formativas af
                                LEFT JOIN cursos c ON af.curso_id = c.id
                                WHERE UPPER(af.abreviatura) LIKE ?
                                   OR UPPER(af.titulo) LIKE ?
                                   OR UPPER(c.nombre_corto) LIKE ?
                                   OR UPPER(c.nombre_largo) LIKE ?
                                ORDER BY af.id DESC LIMIT 1
                            ");
                            $likeC = '%' . $code . '%';
                            $stA->execute([$likeC, $likeC, $likeC, $likeC]);
                            if ($row = $stA->fetch(PDO::FETCH_ASSOC)) return $row;
                        }

                        // 4c. Coincidencia exacta por título completo
                        if ($full !== '') {
                            $stA = $pdo->prepare("
                                SELECT af.*
                                FROM acciones_formativas af
                                LEFT JOIN cursos c ON af.curso_id = c.id
                                WHERE LOWER(TRIM(af.titulo)) = LOWER(?)
                                   OR LOWER(TRIM(c.nombre_largo)) = LOWER(?)
                                ORDER BY af.id DESC LIMIT 1
                            ");
                            $stA->execute([$full, $full]);
                            if ($row = $stA->fetch(PDO::FETCH_ASSOC)) return $row;
                        }
                    }
                }
            }
        } catch (Throwable $e) {}

        return null;
    }

    /**
     * Resuelve un grupo perteneciente ESTRICTAMENTE a una acción formativa dada.
     */
    public static function findGrupoForAccion($pdo, $accionId, $grupoIdExplicit = 0, $grupoNumParam = '') {
        $aid = (int)$accionId;
        if ($aid <= 0) return null;

        // 1. Si vino grupo_id explícito y pertenece realmente a esta acción
        if ($grupoIdExplicit > 0) {
            $st = $pdo->prepare("SELECT * FROM grupos WHERE id = ? AND accion_id = ? LIMIT 1");
            $st->execute([$grupoIdExplicit, $aid]);
            if ($g = $st->fetch(PDO::FETCH_ASSOC)) return $g;
        }

        // 2. Si vino número de grupo (ej. "1", "G1", "2")
        $numStr = trim((string)$grupoNumParam);
        if ($numStr === '' && $grupoIdExplicit > 0) {
            // Si grupo_id no pertenecía a esta acción, puede haber sido enviado por Moodle como número de grupo (ej. grupo_id=1)
            $numStr = (string)$grupoIdExplicit;
        }
        if ($numStr !== '') {
            $numClean = ltrim(strtoupper($numStr), 'G');
            $st = $pdo->prepare("
                SELECT * FROM grupos
                WHERE accion_id = ?
                  AND (numero_grupo = ? OR numero_grupo = ? OR numero_grupo = ?)
                ORDER BY id DESC LIMIT 1
            ");
            $st->execute([$aid, $numStr, $numClean, 'G' . $numClean]);
            if ($g = $st->fetch(PDO::FETCH_ASSOC)) return $g;
        }

        // 3. Por defecto: Grupo 1 (o primero disponible) de ESTA acción formativa
        $st = $pdo->prepare("
            SELECT * FROM grupos
            WHERE accion_id = ?
            ORDER BY (CASE WHEN numero_grupo = '1' OR numero_grupo = 'G1' THEN 0 ELSE 1 END) ASC,
                     CAST(numero_grupo AS UNSIGNED) ASC, id ASC
            LIMIT 1
        ");
        $st->execute([$aid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Resuelve de forma segura (accion, grupo, error) a partir de $_GET.
     * Garantiza que NUNCA se mezcle una acción formativa con otra ni un grupo de otro curso.
     */
    public static function resolveFromRequest($pdo, $get) {
        $id = isset($get['id']) ? (int)$get['id'] : 0;
        $moodle_id = isset($get['moodle_id']) ? (int)$get['moodle_id'] : (isset($get['cursoid']) ? (int)$get['cursoid'] : 0);
        $af_id = isset($get['af_id']) ? (int)$get['af_id'] : (isset($get['accion_id']) ? (int)$get['accion_id'] : 0);
        $grupo_id = isset($get['grupo_id']) && is_numeric($get['grupo_id']) ? (int)$get['grupo_id'] : 0;
        $curso_id = isset($get['curso_id']) ? (int)$get['curso_id'] : 0;
        $matricula_id = isset($get['matricula_id']) ? (int)$get['matricula_id'] : (isset($get['mat_id']) ? (int)$get['mat_id'] : 0);
        $grupo_param = isset($get['grupo']) ? trim((string)$get['grupo']) : (isset($get['g']) ? trim((string)$get['g']) : (isset($get['numero_grupo']) ? trim((string)$get['numero_grupo']) : ''));
        $source = strtolower(trim((string)($get['source'] ?? '')));

        $isMoodleReferer = !empty($_SERVER['HTTP_REFERER']) && (
            stripos($_SERVER['HTTP_REFERER'], 'aulavirtual') !== false ||
            stripos($_SERVER['HTTP_REFERER'], 'moodle') !== false
        );

        // Detectar si la petición viene en contexto Moodle
        $isMoodleContext = ($moodle_id > 0)
            || ($source === 'moodle')
            || $isMoodleReferer
            || ($id > 0 && $af_id === 0 && ($grupo_param !== '' || $grupo_id > 0));

        $accion = null;
        $grupo = null;
        $moodleCourseMeta = null;

        // CASO A: Contexto Moodle (NUNCA caer a acciones_formativas.id / grupos.id de otro curso)
        if ($isMoodleContext) {
            $effectiveMoodleId = $moodle_id > 0 ? $moodle_id : $id;
            if ($effectiveMoodleId > 0) {
                $accion = self::findAccionByMoodleId($pdo, $effectiveMoodleId, $moodleCourseMeta);
                if ($accion) {
                    $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], $grupo_id, $grupo_param);
                    return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
                }
                // Si no se encontró por Moodle ID, comprobar si $af_id vino explícito
                if ($af_id > 0) {
                    $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
                    $stA->execute([$af_id]);
                    $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($accion) {
                        $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], $grupo_id, $grupo_param);
                        return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
                    }
                }
                $extraName = $moodleCourseMeta ? (' ("' . trim(($moodleCourseMeta['shortname'] ?? '') . ' - ' . ($moodleCourseMeta['fullname'] ?? ''), ' -') . '")') : '';
                return [
                    'accion' => null,
                    'grupo' => null,
                    'error' => "El curso de Moodle #{$effectiveMoodleId}{$extraName} no está vinculado a ninguna Acción Formativa en la Intranet. Vincúlalo desde Acciones Formativas -> Moodle ID."
                ];
            }
        }

        // CASO B: Contexto Intranet explícito (claves exactas sin colisiones)
        // 1. af_id / accion_id explícito
        if ($af_id > 0) {
            $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
            $stA->execute([$af_id]);
            $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($accion) {
                $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], $grupo_id, $grupo_param);
                return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
            }
        }

        // 2. grupo_id explícito (sin moodle_id/af_id conflictivo)
        if ($grupo_id > 0) {
            $stG = $pdo->prepare("SELECT * FROM grupos WHERE id = ? LIMIT 1");
            $stG->execute([$grupo_id]);
            $grupo = $stG->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($grupo && !empty($grupo['accion_id'])) {
                $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
                $stA->execute([(int)$grupo['accion_id']]);
                $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($accion) {
                    return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
                }
            }
        }

        // 3. matricula_id explícito
        if ($matricula_id > 0) {
            $stM = $pdo->prepare("SELECT m.grupo_id, g.accion_id FROM matriculas m LEFT JOIN grupos g ON m.grupo_id = g.id WHERE m.id = ? LIMIT 1");
            $stM->execute([$matricula_id]);
            if ($mRow = $stM->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($mRow['accion_id'])) {
                    $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
                    $stA->execute([(int)$mRow['accion_id']]);
                    $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($accion) {
                        $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], (int)($mRow['grupo_id'] ?? 0), $grupo_param);
                        return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
                    }
                }
            }
        }

        // 4. curso_id explícito
        if ($curso_id > 0) {
            $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE curso_id = ? ORDER BY id DESC LIMIT 1");
            $stA->execute([$curso_id]);
            $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($accion) {
                $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], $grupo_id, $grupo_param);
                return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
            }
        }

        // 5. $id genérico desde Intranet (solo acciones_formativas.id, o como respaldo Moodle ID si no existe AF)
        if ($id > 0) {
            $stA = $pdo->prepare("SELECT * FROM acciones_formativas WHERE id = ? LIMIT 1");
            $stA->execute([$id]);
            $accion = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$accion) {
                $accion = self::findAccionByMoodleId($pdo, $id, $moodleCourseMeta);
            }
            if ($accion) {
                $grupo = self::findGrupoForAccion($pdo, (int)$accion['id'], $grupo_id, $grupo_param);
                return ['accion' => $accion, 'grupo' => $grupo, 'error' => null];
            }
        }

        return [
            'accion' => null,
            'grupo' => null,
            'error' => "No se ha encontrado la Acción Formativa o Grupo solicitado. Verifica que el curso esté correctamente vinculado."
        ];
    }
}
