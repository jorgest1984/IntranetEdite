<?php
// includes/moodle_db.php

class MoodleDB {
    private $mpdo = null;
    private $connected = false;
    private $error = '';
    private $detectedPrefix = null;

    public function __construct() {
        if (!defined('MOODLE_DB_HOST') || !defined('MOODLE_DB_NAME') || !defined('MOODLE_DB_USER')) {
            $this->error = 'Constantes de base de datos de Moodle no definidas.';
            return;
        }

        $host = MOODLE_DB_HOST;
        $port = defined('MOODLE_DB_PORT') ? MOODLE_DB_PORT : '3306';
        $dbname = MOODLE_DB_NAME;
        $user = MOODLE_DB_USER;
        $pass = defined('MOODLE_DB_PASS') ? MOODLE_DB_PASS : '';

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3
        ];

        try {
            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
            $this->mpdo = new PDO($dsn, $user, $pass, $options);
            $this->connected = true;
        } catch (PDOException $e) {
            // Intentar con 127.0.0.1 en caso de diferencia de sockets en Plesk/Linux
            if ($host === 'localhost') {
                try {
                    $dsnFallback = "mysql:host=127.0.0.1;port={$port};dbname={$dbname};charset=utf8mb4";
                    $this->mpdo = new PDO($dsnFallback, $user, $pass, $options);
                    $this->connected = true;
                } catch (PDOException $e2) {
                    $this->connected = false;
                    $this->error = $e->getMessage() . " | " . $e2->getMessage();
                }
            } else {
                $this->connected = false;
                $this->error = $e->getMessage();
            }
        }
    }

    public function isConnected() {
        return $this->connected;
    }

    public function getPDO() {
        return $this->mpdo;
    }

    public function getError() {
        return $this->error;
    }

    public function getTablePrefix() {
        if (!$this->connected || !$this->mpdo) {
            return defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
        }
        if ($this->detectedPrefix !== null) {
            return $this->detectedPrefix;
        }
        $configured = defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
        try {
            $stmt = $this->mpdo->query("SHOW TABLES LIKE '{$configured}course'");
            if ($stmt && $stmt->fetch()) {
                $this->detectedPrefix = $configured;
                return $configured;
            }
            $alt = ($configured === 'avefp_') ? 'mdl_' : 'avefp_';
            $stmtAlt = $this->mpdo->query("SHOW TABLES LIKE '{$alt}course'");
            if ($stmtAlt && $stmtAlt->fetch()) {
                $this->detectedPrefix = $alt;
                return $alt;
            }
        } catch (Exception $e) {}
        $this->detectedPrefix = $configured;
        return $configured;
    }

    /**
     * Obtiene estadísticas de conexión, visualización de contenidos (M1-M3) y evaluaciones (E1-E3)
     */
    public function fetchStudentStats($moodleCourseId, $moodleUserIds) {
        $stats = [];
        
        // Estructura inicial por defecto
        foreach ($moodleUserIds as $uid) {
            if (empty($uid)) continue;
            $stats[$uid] = [
                'first_access' => null,
                'last_access' => null,
                'connected_seconds' => 0,
                'progress' => 0, // Se calculará según las horas en api_sync_moodle_times.php
                'm1_completed' => 0,
                'm2_completed' => 0,
                'm3_completed' => 0,
                'e1_completed' => 0,
                'e2_completed' => 0,
                'e3_completed' => 0,
                'e1_grade' => null,
                'e2_grade' => null,
                'e3_grade' => null,
                'final_grade' => null,
                'aptitud' => 'PENDIENTE'
            ];
        }

        if (empty($moodleUserIds)) {
            return $stats;
        }

        $validUserIds = array_filter($moodleUserIds, function($id) {
            return !empty($id) && is_numeric($id);
        });

        if (empty($validUserIds)) {
            return $stats;
        }

        if ($this->isConnected()) {
            try {
                $prefix = $this->getTablePrefix();

                // Resolver ID real de Moodle si el ID enviado es un idnumber/código/shortname o referencia diferida
                if ($moodleCourseId) {
                    $stmtC = $this->mpdo->prepare("SELECT id FROM {$prefix}course WHERE id = ? LIMIT 1");
                    $stmtC->execute([$moodleCourseId]);
                    if (!$stmtC->fetch()) {
                        $stmtAlt = $this->mpdo->prepare("SELECT id FROM {$prefix}course WHERE idnumber = ? OR shortname = ? LIMIT 1");
                        $stmtAlt->execute([$moodleCourseId, (string)$moodleCourseId]);
                        if ($rowAlt = $stmtAlt->fetch()) {
                            $moodleCourseId = (int)$rowAlt['id'];
                        }
                    }
                }

                $placeholders = implode(',', array_fill(0, count($validUserIds), '?'));
                $params = array_merge([$moodleCourseId], $validUserIds);

                // 1. Primer y último acceso (por logstore_standard_log)
                try {
                    $sqlAccess = "SELECT userid, MIN(timecreated) as first_acc, MAX(timecreated) as last_acc 
                                  FROM {$prefix}logstore_standard_log 
                                  WHERE courseid = ? AND userid IN ($placeholders) 
                                  GROUP BY userid";
                    $stmtAccess = $this->mpdo->prepare($sqlAccess);
                    $stmtAccess->execute($params);
                    while ($row = $stmtAccess->fetch()) {
                        $uid = (int)$row['userid'];
                        if (isset($stats[$uid])) {
                            $stats[$uid]['first_access'] = date('Y-m-d H:i:s', $row['first_acc']);
                            $stats[$uid]['last_access'] = date('Y-m-d H:i:s', $row['last_acc']);
                        }
                    }
                } catch (Exception $ex) {}

                // 1.B Fallback de accesos por user_lastaccess y user
                try {
                    $sqlLA = "SELECT userid, timeaccess FROM {$prefix}user_lastaccess WHERE courseid = ? AND userid IN ($placeholders)";
                    $stmtLA = $this->mpdo->prepare($sqlLA);
                    $stmtLA->execute($params);
                    while ($row = $stmtLA->fetch()) {
                        $uid = (int)$row['userid'];
                        if (isset($stats[$uid]) && $row['timeaccess']) {
                            $dt = date('Y-m-d H:i:s', $row['timeaccess']);
                            if (empty($stats[$uid]['last_access']) || $dt > $stats[$uid]['last_access']) {
                                $stats[$uid]['last_access'] = $dt;
                            }
                            if (empty($stats[$uid]['first_access']) || $dt < $stats[$uid]['first_access']) {
                                $stats[$uid]['first_access'] = $dt;
                            }
                        }
                    }
                } catch (Exception $ex) {}

                // 1.C Fallback global de la tabla mdl_user (firstaccess, lastaccess)
                try {
                    $sqlUser = "SELECT id, firstaccess, lastaccess FROM {$prefix}user WHERE id IN ($placeholders)";
                    $stmtU = $this->mpdo->prepare($sqlUser);
                    $stmtU->execute($validUserIds);
                    while ($row = $stmtU->fetch()) {
                        $uid = (int)$row['id'];
                        if (isset($stats[$uid])) {
                            if (!empty($row['firstaccess']) && (empty($stats[$uid]['first_access']) || date('Y-m-d H:i:s', $row['firstaccess']) < $stats[$uid]['first_access'])) {
                                $stats[$uid]['first_access'] = date('Y-m-d H:i:s', $row['firstaccess']);
                            }
                            if (!empty($row['lastaccess']) && (empty($stats[$uid]['last_access']) || date('Y-m-d H:i:s', $row['lastaccess']) > $stats[$uid]['last_access'])) {
                                $stats[$uid]['last_access'] = date('Y-m-d H:i:s', $row['lastaccess']);
                            }
                        }
                    }
                } catch (Exception $ex) {}

                // 2. Tiempo de conexión real (logs de Moodle + seguimiento SCORM)
                try {
                    $timeData = $this->fetchCourseEventsAndScormTime($moodleCourseId, $validUserIds);
                    foreach ($validUserIds as $uid) {
                        if (!isset($stats[$uid])) continue;
                        $evts = $timeData['events'][$uid] ?? [];
                        $scormSec = $timeData['scorm_seconds'][$uid] ?? 0;
                        $scormLastTs = $timeData['scorm_last_ts'][$uid] ?? 0;
                        $calc = self::calculateSessionsFromEvents($evts, $scormSec, $scormLastTs);
                        $totalSeconds = (int)$calc['total_seconds'];
                        $stats[$uid]['connected_seconds'] = $totalSeconds;

                        // También actualizar first/last access si SCORM tiene timestamps más amplios
                        if (!empty($evts)) {
                            $firstTs = $evts[0]['t'];
                            $lastTs = $evts[count($evts) - 1]['t'];
                            $firstDt = date('Y-m-d H:i:s', $firstTs);
                            $lastDt = date('Y-m-d H:i:s', $lastTs);
                            if (empty($stats[$uid]['first_access']) || $firstDt < $stats[$uid]['first_access']) {
                                $stats[$uid]['first_access'] = $firstDt;
                            }
                            if (empty($stats[$uid]['last_access']) || $lastDt > $stats[$uid]['last_access']) {
                                $stats[$uid]['last_access'] = $lastDt;
                            }
                        }

                        // Calcular porcentaje de progresión basado en tiempo de conexión
                        $connectedHours = $totalSeconds / 3600;
                        $stats[$uid]['progress'] = min(100, max(0, round(($connectedHours / 60) * 100)));
                    }
                } catch (Exception $ex) {}

                // 3. Visualización de contenidos M1, M2, M3
                // Consultamos todos los módulos habilitados con completitud y sus nombres en Moodle
                $sqlModules = "SELECT cm.id as coursemoduleid, m.name as modname, cs.section as section_number, cs.name as section_name, 
                                     COALESCE(a.name, p.name, r.name, q.name, f.name, b.name, s.name, u.name, 'Actividad') as name,
                                     cmc.userid, cmc.completionstate
                              FROM {$prefix}course_modules cm
                              JOIN {$prefix}course_sections cs ON cm.section = cs.id
                              JOIN {$prefix}modules m ON cm.module = m.id
                              LEFT JOIN {$prefix}assign a ON m.name = 'assign' AND cm.instance = a.id
                              LEFT JOIN {$prefix}page p ON m.name = 'page' AND cm.instance = p.id
                              LEFT JOIN {$prefix}resource r ON m.name = 'resource' AND cm.instance = r.id
                              LEFT JOIN {$prefix}quiz q ON m.name = 'quiz' AND cm.instance = q.id
                              LEFT JOIN {$prefix}forum f ON m.name = 'forum' AND cm.instance = f.id
                              LEFT JOIN {$prefix}book b ON m.name = 'book' AND cm.instance = b.id
                              LEFT JOIN {$prefix}scorm s ON m.name = 'scorm' AND cm.instance = s.id
                              LEFT JOIN {$prefix}url u ON m.name = 'url' AND cm.instance = u.id
                              LEFT JOIN {$prefix}course_modules_completion cmc ON cmc.coursemoduleid = cm.id AND cmc.userid IN ($placeholders)
                              WHERE cm.course = ? AND cm.deletioninprogress = 0 AND cm.completion > 0";
                
                $stmtMod = $this->mpdo->prepare($sqlModules);
                $stmtMod->execute(array_merge($validUserIds, [$moodleCourseId]));
                $moduleRows = $stmtMod->fetchAll();

                $userCompletedCounts = [];
                $totalTrackedModules = 0;
                $moduleIdsSeen = [];
                $contentModTypes = ['scorm', 'page', 'resource', 'book', 'lesson', 'assign'];

                // Analizar nombres de módulos para asociar M1, M2, M3 y calcular el % de avance
                foreach ($moduleRows as $row) {
                    $cmodId = (int)($row['coursemoduleid'] ?? 0);
                    if ($cmodId > 0 && !isset($moduleIdsSeen[$cmodId])) {
                        $moduleIdsSeen[$cmodId] = true;
                        $totalTrackedModules++;
                    }

                    $uid = (int)($row['userid'] ?? 0);
                    if (!$uid || !isset($stats[$uid])) continue;

                    $modType = strtolower($row['modname'] ?? '');
                    $name = mb_strtolower($row['name'] ?? '', 'UTF-8');
                    $sectionName = mb_strtolower($row['section_name'] ?? '', 'UTF-8');
                    $combinedName = $name . ' ' . $sectionName;
                    
                    // Normalizar quitando acentos y caracteres especiales
                    $normalizedName = strtr($name, [
                        'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u', 'ñ'=>'n',
                        'à'=>'a', 'è'=>'e', 'ì'=>'i', 'ò'=>'o', 'ù'=>'u'
                    ]);
                    $cleanActivityName = preg_replace('/[^a-z0-9]/', '', $normalizedName);

                    $normalized = strtr($combinedName, [
                        'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u', 'ñ'=>'n',
                        'à'=>'a', 'è'=>'e', 'ì'=>'i', 'ò'=>'o', 'ù'=>'u'
                    ]);
                    $cleanName = preg_replace('/[^a-z0-9]/', '', $normalized);

                    // Cualquier estado mayor a 0 significa que se ha completado (1=complete, 2=complete pass, 3=complete fail)
                    $completed = ((int)$row['completionstate'] > 0);

                    if ($completed) {
                        $userCompletedCounts[$uid] = ($userCompletedCounts[$uid] ?? 0) + 1;

                        // Evaluaciones solo sobre cuestionarios/tareas (nunca sobre foros ni URLs de bienvenida)
                        if ($modType === 'quiz' || $modType === 'assign') {
                            // Buscar E1 (Evaluación inicial)
                            if (strpos($cleanName, 'inicial') !== false || strpos($cleanName, 'ev0') !== false || strpos($cleanName, 'evaluacioninicial') !== false || strpos($cleanName, 'evaluacion1') !== false || strpos($cleanName, 'e1') !== false || strpos($cleanName, 'diagnost') !== false || strpos($cleanName, 'conocimiento') !== false || strpos($cleanName, 'previa') !== false || strpos($cleanName, 'previo') !== false || strpos($cleanName, 'nivel') !== false) {
                                $stats[$uid]['e1_completed'] = 1;
                            }
                            // Buscar E2 (Evaluación intermedia)
                            if (strpos($cleanName, 'intermedia') !== false || strpos($cleanName, 'ev1') !== false || strpos($cleanName, 'evaluacionintermedia') !== false || strpos($cleanName, 'evaluacion2') !== false || strpos($cleanName, 'e2') !== false || strpos($cleanName, 'parcial') !== false) {
                                $stats[$uid]['e2_completed'] = 1;
                            }
                            // Buscar E3 (Evaluación final)
                            if (strpos($cleanName, 'final') !== false || strpos($cleanName, 'ev2') !== false || strpos($cleanName, 'evaluacionfinal') !== false || strpos($cleanName, 'evaluacion3') !== false || strpos($cleanName, 'e3') !== false || strpos($cleanName, 'examen') !== false) {
                                $stats[$uid]['e3_completed'] = 1;
                            }
                        }

                        // Contenidos M1, M2, M3: SOLO sobre módulos de contenido real (SCORM, páginas, recursos, libros, lecciones)
                        if (in_array($modType, $contentModTypes, true)) {
                            // Buscar M1, Módulo 1, Tema 1, Unidad 1, U1
                            if (strpos($cleanActivityName, 'unidad1') !== false || strpos($cleanActivityName, 'modulo1') !== false || strpos($cleanActivityName, 'tema1') !== false || strpos($cleanActivityName, 'm1') !== false || strpos($cleanActivityName, 'u1') !== false) {
                                $stats[$uid]['m1_completed'] = 1;
                            }
                            // Buscar M2, Módulo 2, Tema 2, Unidad 2, U2, M12, M1Y2
                            if (strpos($cleanActivityName, 'unidad2') !== false || strpos($cleanActivityName, 'modulo2') !== false || strpos($cleanActivityName, 'tema2') !== false || strpos($cleanActivityName, 'm2') !== false || strpos($cleanActivityName, 'u2') !== false || strpos($cleanActivityName, 'm12') !== false || strpos($cleanActivityName, 'm1y2') !== false || strpos($cleanActivityName, 'u12') !== false || strpos($cleanActivityName, 'u1y2') !== false) {
                                $stats[$uid]['m2_completed'] = 1;
                                $stats[$uid]['m1_completed'] = 1;
                            }
                            // Buscar M3, Módulo 3, Tema 3+, Unidad 3+, U3
                            if (strpos($cleanActivityName, 'unidad3') !== false || strpos($cleanActivityName, 'modulo3') !== false || strpos($cleanActivityName, 'tema3') !== false || strpos($cleanActivityName, 'tema4') !== false || strpos($cleanActivityName, 'tema5') !== false || strpos($cleanActivityName, 'tema6') !== false || strpos($cleanActivityName, 'm3') !== false || strpos($cleanActivityName, 'u3') !== false) {
                                $stats[$uid]['m3_completed'] = 1;
                                $stats[$uid]['m2_completed'] = 1;
                                $stats[$uid]['m1_completed'] = 1;
                            }
                        }
                    }
                }

                // Actualizar porcentaje de progresión real según actividades completadas de Moodle
                if ($totalTrackedModules > 0) {
                    foreach ($userCompletedCounts as $uid => $doneCount) {
                        if (isset($stats[$uid])) {
                            $actProgress = round(($doneCount / $totalTrackedModules) * 100);
                            $stats[$uid]['progress'] = max($stats[$uid]['progress'], min(100, $actProgress));
                        }
                    }
                }

                // 3.B Fallback a SCORM status puro si no usan activity completion general
                try {
                    $sqlScorm = "SELECT s.id as scormid, s.name, st.userid, st.value
                                 FROM {$prefix}scorm s
                                 JOIN {$prefix}scorm_scoes_track st ON st.scormid = s.id
                                 WHERE s.course = ? AND st.userid IN ($placeholders) 
                                   AND st.element IN ('cmi.core.lesson_status', 'cmi.completion_status')";
                    
                    $stmtScorm = $this->mpdo->prepare($sqlScorm);
                    $stmtScorm->execute($params);
                    $scormRows = $stmtScorm->fetchAll();

                    foreach ($scormRows as $row) {
                        $uid = (int)$row['userid'];
                        if (!isset($stats[$uid])) continue;

                        $name = mb_strtolower($row['name'] ?? '', 'UTF-8');
                        $normalized = strtr($name, [
                            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u', 'ñ'=>'n',
                            'à'=>'a', 'è'=>'e', 'ì'=>'i', 'ò'=>'o', 'ù'=>'u'
                        ]);
                        $cleanName = preg_replace('/[^a-z0-9]/', '', $normalized);
                        
                        $val = strtolower($row['value']);
                        $completed = ($val === 'completed' || $val === 'passed' || $val === 'browsed');

                        if ($completed) {
                            $stats[$uid]['m1_completed'] = 1;
                            if (strpos($cleanName, 'unidad2') !== false || strpos($cleanName, 'modulo2') !== false || strpos($cleanName, 'tema2') !== false || strpos($cleanName, 'm2') !== false || strpos($cleanName, 'u2') !== false) {
                                $stats[$uid]['m2_completed'] = 1;
                            }
                            if (strpos($cleanName, 'unidad3') !== false || strpos($cleanName, 'modulo3') !== false || strpos($cleanName, 'tema3') !== false || strpos($cleanName, 'm3') !== false || strpos($cleanName, 'u3') !== false) {
                                $stats[$uid]['m3_completed'] = 1;
                            }
                        }
                    }
                } catch (Exception $ex) {}

                // 4. Evaluaciones E1, E2, E3
                // Obtener cuestionarios de Moodle en este curso
                $sqlQuizzes = "SELECT id, name, grade FROM {$prefix}quiz WHERE course = ?";
                $stmtQuiz = $this->mpdo->prepare($sqlQuizzes);
                $stmtQuiz->execute([$moodleCourseId]);
                $quizzes = $stmtQuiz->fetchAll();

                $quizMap = ['e1' => null, 'e2' => null, 'e3' => null];
                $allQuizzes = [];
                $mappedQuizIds = [];

                foreach ($quizzes as $q) {
                    $qInfo = ['id' => (int)$q['id'], 'max_grade' => (float)$q['grade'], 'name' => $q['name']];
                    $allQuizzes[] = $qInfo;

                    $qName = mb_strtolower($q['name'], 'UTF-8');
                    // Corregir erratas comunes en Moodle (ej. "evalución" -> "evaluacion")
                    $qName = str_replace('evalución', 'evaluacion', $qName);
                    $normalized = strtr($qName, [
                        'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u', 'ñ'=>'n',
                        'à'=>'a', 'è'=>'e', 'ì'=>'i', 'ò'=>'o', 'ù'=>'u'
                    ]);

                    if (!$quizMap['e1'] && (
                        strpos($normalized, 'ev0') !== false || 
                        strpos($normalized, 'e1') !== false || 
                        strpos($normalized, 'inicial') !== false || 
                        strpos($normalized, 'evaluacion 1') !== false || 
                        strpos($normalized, 'evaluacion1') !== false || 
                        strpos($normalized, 'nivel') !== false || 
                        strpos($normalized, 'diagnost') !== false || 
                        strpos($normalized, 'previa') !== false || 
                        strpos($normalized, 'previo') !== false || 
                        strpos($normalized, 'conocimiento') !== false
                    )) {
                        $quizMap['e1'] = $qInfo;
                        $mappedQuizIds[] = $qInfo['id'];
                    } elseif (!$quizMap['e2'] && (
                        strpos($normalized, 'ev1') !== false || 
                        strpos($normalized, 'e2') !== false || 
                        strpos($normalized, 'intermedia') !== false || 
                        strpos($normalized, 'evaluacion 2') !== false || 
                        strpos($normalized, 'evaluacion2') !== false || 
                        strpos($normalized, 'parcial') !== false
                    )) {
                        $quizMap['e2'] = $qInfo;
                        $mappedQuizIds[] = $qInfo['id'];
                    } elseif (!$quizMap['e3'] && (
                        strpos($normalized, 'ev2') !== false || 
                        strpos($normalized, 'e3') !== false || 
                        strpos($normalized, 'final') !== false || 
                        strpos($normalized, 'evaluacion 3') !== false || 
                        strpos($normalized, 'evaluacion3') !== false || 
                        strpos($normalized, 'global') !== false || 
                        strpos($normalized, 'examen') !== false
                    )) {
                        $quizMap['e3'] = $qInfo;
                        $mappedQuizIds[] = $qInfo['id'];
                    }
                }

                // Fallback inteligente para cuestionarios no mapeados expresamente:
                $unmappedQuizzes = array_values(array_filter($allQuizzes, function($q) use ($mappedQuizIds) {
                    return !in_array($q['id'], $mappedQuizIds);
                }));

                $unmappedIdx = 0;
                foreach (['e1', 'e2', 'e3'] as $slot) {
                    if (!$quizMap[$slot] && isset($unmappedQuizzes[$unmappedIdx])) {
                        $quizMap[$slot] = $unmappedQuizzes[$unmappedIdx];
                        $unmappedIdx++;
                    }
                }

                // Consultar calificaciones en los cuestionarios mapeados
                $targetQuizIds = [];
                $quizReverseMap = [];
                foreach ($quizMap as $key => $qInfo) {
                    if ($qInfo) {
                        $targetQuizIds[] = $qInfo['id'];
                        $quizReverseMap[$qInfo['id']] = [
                            'key' => $key,
                            'max_grade' => $qInfo['max_grade']
                        ];
                    }
                }

                if (!empty($targetQuizIds)) {
                    $quizPlaceholders = implode(',', array_fill(0, count($targetQuizIds), '?'));
                    $sqlGrades = "SELECT userid, quiz, grade FROM {$prefix}quiz_grades 
                                  WHERE quiz IN ($quizPlaceholders) AND userid IN ($placeholders)";
                    
                    $stmtGrades = $this->mpdo->prepare($sqlGrades);
                    $gradesParams = array_merge($targetQuizIds, $validUserIds);
                    $stmtGrades->execute($gradesParams);

                    while ($row = $stmtGrades->fetch()) {
                        $uid = (int)$row['userid'];
                        $quizId = (int)$row['quiz'];
                        if (isset($stats[$uid]) && isset($quizReverseMap[$quizId])) {
                            $key = $quizReverseMap[$quizId]['key'];
                            $maxGrad = $quizReverseMap[$quizId]['max_grade'];
                            $rawGrade = (float)$row['grade'];

                            // Escalar la nota a base 10 y redondear con 1 decimal
                            $scaledGrade = ($maxGrad > 0) ? round(($rawGrade / $maxGrad) * 10, 1) : round($rawGrade, 1);
                            $scaledGrade = min(10.0, max(0.0, $scaledGrade));

                            $stats[$uid][$key . '_completed'] = 1;
                            $stats[$uid][$key . '_grade'] = $scaledGrade;
                        }
                    }
                }

                // 4.A2 Consulta de respaldo a intentos de cuestionarios en Moodle (mdl_quiz_attempts)
                if (!empty($targetQuizIds)) {
                    try {
                        $sqlAttempts = "SELECT userid, quiz, sumgrades FROM {$prefix}quiz_attempts 
                                        WHERE quiz IN ($quizPlaceholders) AND userid IN ($placeholders) 
                                          AND state IN ('finished', 'submitted')";
                        $stmtAtt = $this->mpdo->prepare($sqlAttempts);
                        $stmtAtt->execute($gradesParams);
                        while ($row = $stmtAtt->fetch()) {
                            $uid = (int)$row['userid'];
                            $quizId = (int)$row['quiz'];
                            if (isset($stats[$uid]) && isset($quizReverseMap[$quizId])) {
                                $key = $quizReverseMap[$quizId]['key'];
                                $maxGrad = $quizReverseMap[$quizId]['max_grade'];
                                $rawGrade = (float)($row['sumgrades'] ?? 0);
                                $scaledGrade = ($maxGrad > 0) ? round(($rawGrade / $maxGrad) * 10, 1) : 10.0;
                                $scaledGrade = min(10.0, max(0.0, $scaledGrade));

                                $stats[$uid][$key . '_completed'] = 1;
                                if ($stats[$uid][$key . '_grade'] === null) {
                                    $stats[$uid][$key . '_grade'] = $scaledGrade;
                                }
                            }
                        }
                    } catch (Exception $exAtt) {}
                }

                // 4.B Consulta de respaldo directa al Libro de Calificaciones de Moodle (grade_grades & grade_items)
                try {
                    $sqlGradebook = "SELECT gi.itemname, gi.itemtype, gi.itemmodule, gi.grademax, gg.userid, gg.finalgrade, gg.rawgrade 
                                     FROM {$prefix}grade_items gi 
                                     JOIN {$prefix}grade_grades gg ON gg.itemid = gi.id 
                                     WHERE gi.courseid = ? AND gg.userid IN ($placeholders) AND gg.finalgrade IS NOT NULL";
                    $stmtGB = $this->mpdo->prepare($sqlGradebook);
                    $stmtGB->execute($params);
                    while ($row = $stmtGB->fetch()) {
                        $uid = (int)$row['userid'];
                        if (!isset($stats[$uid])) continue;
                        $finalgrade = (float)$row['finalgrade'];
                        $grademax = (float)($row['grademax'] > 0 ? $row['grademax'] : 10);
                        $scaled = min(10.0, max(0.0, round(($finalgrade / $grademax) * 10, 1)));
                        
                        $itemName = mb_strtolower($row['itemname'] ?? '', 'UTF-8');
                        $normalized = strtr($itemName, [
                            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u', 'ñ'=>'n'
                        ]);

                        if (strpos($normalized, 'e1') !== false || strpos($normalized, 'inicial') !== false || strpos($normalized, 'nivel') !== false || strpos($normalized, 'diagnost') !== false || strpos($normalized, 'previa') !== false || strpos($normalized, 'previo') !== false || strpos($normalized, 'conocimiento') !== false) {
                            if (empty($stats[$uid]['e1_completed'])) {
                                $stats[$uid]['e1_completed'] = 1;
                                $stats[$uid]['e1_grade'] = $scaled;
                            }
                        } elseif (strpos($normalized, 'e2') !== false || strpos($normalized, 'intermedia') !== false) {
                            if (empty($stats[$uid]['e2_completed'])) {
                                $stats[$uid]['e2_completed'] = 1;
                                $stats[$uid]['e2_grade'] = $scaled;
                            }
                        } elseif (strpos($normalized, 'e3') !== false || strpos($normalized, 'final') !== false || strpos($normalized, 'examen') !== false) {
                            if (empty($stats[$uid]['e3_completed'])) {
                                $stats[$uid]['e3_completed'] = 1;
                                $stats[$uid]['e3_grade'] = $scaled;
                            }
                        }
                    }
                } catch (Exception $ex) {}

                // 5. Calcular Nota Media (solo E2 - Intermedia y E3 - Final; E1 no participa en la media salvo que sea la única evaluación del curso) y Aptitud
                foreach ($stats as $uid => &$student) {
                    // Si la evaluación fue completada pero no se guardó nota numérica, asignar 10 por defecto
                    if (!empty($student['e1_completed']) && $student['e1_grade'] === null) {
                        $student['e1_grade'] = 10;
                    }
                    if (!empty($student['e2_completed']) && $student['e2_grade'] === null) {
                        $student['e2_grade'] = 10;
                    }
                    if (!empty($student['e3_completed']) && $student['e3_grade'] === null) {
                        $student['e3_grade'] = 10;
                    }

                    // Inferencia de módulos visualizados M1, M2, M3 a partir de cuestionarios de evaluación (E2/E3; nunca desde E1 Inicial)
                    if (!empty($student['e3_completed'])) {
                        $student['m1_completed'] = 1;
                        $student['m2_completed'] = 1;
                        $student['m3_completed'] = 1;
                        if ($student['progress'] < 100) $student['progress'] = 100;
                    } elseif (!empty($student['e2_completed'])) {
                        $student['m1_completed'] = 1;
                        $student['m2_completed'] = 1;
                        if ($student['progress'] < 50) $student['progress'] = 50;
                    } elseif (!empty($student['m1_completed'])) {
                        if ($student['progress'] < 25) $student['progress'] = 25;
                    }

                    $eval_grades = [];
                    if ($student['e2_grade'] !== null) $eval_grades[] = (float)$student['e2_grade'];
                    if ($student['e3_grade'] !== null) $eval_grades[] = (float)$student['e3_grade'];

                    // Si no existen ni E2 ni E3 en la estructura del curso, pero sí se ha completado E1 (ej. cursos de evaluación única)
                    if (empty($eval_grades) && $quizMap['e2'] === null && $quizMap['e3'] === null && $student['e1_grade'] !== null) {
                        $eval_grades[] = (float)$student['e1_grade'];
                    }

                    if (!empty($eval_grades)) {
                        $media = array_sum($eval_grades) / count($eval_grades);
                        $student['final_grade'] = round($media, 1);

                        // Determinar la aptitud
                        $required_completed = true;
                        if ($quizMap['e2'] !== null && !$student['e2_completed']) $required_completed = false;
                        if ($quizMap['e3'] !== null && !$student['e3_completed']) $required_completed = false;

                        if (!$required_completed) {
                            $student['aptitud'] = 'NO APTO';
                        } else {
                            $student['aptitud'] = ($student['final_grade'] >= 5.0) ? 'APTO' : 'NO APTO';
                        }
                    } else {
                        $student['final_grade'] = null;
                        $student['aptitud'] = 'PENDIENTE';
                    }
                }

            } catch (Exception $e) {
                $this->error = "Fallo al ejecutar consultas en DB Moodle: " . $e->getMessage();
            }
        }

        // Si la base de datos de Moodle no está disponible, mantenemos los valores iniciales reales por defecto (0 horas, PENDIENTE)
        return $stats;
    }

    /**
     * Obtiene estadísticas detalladas y logs de conexión de un inspector en Moodle
     */
    public function fetchInspectorStats($moodleCourseId, $gestorUsername) {
        $result = [
            'found' => false,
            'moodle_user_id' => null,
            'username' => $gestorUsername,
            'fullname' => 'Inspector SEPE',
            'email' => '',
            'first_access' => null,
            'last_access' => null,
            'total_seconds' => 0,
            'session_count' => 0,
            'sessions' => [],
            'ips' => [],
            'logs' => []
        ];

        if (empty($gestorUsername) || !$this->isConnected()) {
            return $result;
        }

        try {
            $prefix = defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
            $cleanUser = strtolower(trim($gestorUsername));

            // 1. Buscar el usuario en Moodle por username o email
            $sqlUser = "SELECT id, username, firstname, lastname, email, firstaccess, lastaccess 
                        FROM {$prefix}user 
                        WHERE LOWER(username) = ? OR LOWER(username) = ? OR LOWER(email) = ? 
                        LIMIT 1";
            $stmtUser = $this->mpdo->prepare($sqlUser);
            $sanitizedUser = preg_replace('/[^a-z0-9_.-]/', '', str_replace(' ', '_', $cleanUser));
            $stmtUser->execute([$cleanUser, $sanitizedUser, $cleanUser]);
            $uRow = $stmtUser->fetch(PDO::FETCH_ASSOC);

            if (!$uRow) {
                // Buscar si hay algún usuario con rol de inspector (teacher non-editing) en el curso
                $sqlRoleUser = "SELECT u.id, u.username, u.firstname, u.lastname, u.email 
                                FROM {$prefix}role_assignments ra 
                                JOIN {$prefix}context ctx ON ra.contextid = ctx.id 
                                JOIN {$prefix}user u ON ra.userid = u.id 
                                WHERE ctx.instanceid = ? AND ctx.contextlevel = 50 
                                  AND (ra.roleid = 4 OR LOWER(u.username) LIKE '%inspect%' OR LOWER(u.username) LIKE '%gestor%')
                                LIMIT 1";
                $stmtRoleUser = $this->mpdo->prepare($sqlRoleUser);
                $stmtRoleUser->execute([$moodleCourseId]);
                $uRow = $stmtRoleUser->fetch(PDO::FETCH_ASSOC);
            }

            if ($uRow) {
                $result['found'] = true;
                $result['moodle_user_id'] = (int)$uRow['id'];
                $result['username'] = $uRow['username'];
                $result['fullname'] = trim($uRow['firstname'] . ' ' . $uRow['lastname']);
                $result['email'] = $uRow['email'];
                $muid = (int)$uRow['id'];

                // 2. Obtener logs completos del inspector en este curso
                $sqlLogs = "SELECT id, eventname, component, action, target, ip, timecreated 
                            FROM {$prefix}logstore_standard_log 
                            WHERE courseid = ? AND userid = ? 
                            ORDER BY timecreated ASC";
                $stmtLogs = $this->mpdo->prepare($sqlLogs);
                $stmtLogs->execute([(int)$moodleCourseId, $muid]);
                $rawLogs = $stmtLogs->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($rawLogs)) {
                    $timestamps = [];
                    $ips = [];
                    $formattedLogs = [];

                    foreach ($rawLogs as $log) {
                        $tc = (int)$log['timecreated'];
                        $timestamps[] = $tc;
                        if (!empty($log['ip']) && !in_array($log['ip'], $ips)) {
                            $ips[] = $log['ip'];
                        }
                        $formattedLogs[] = [
                            'id' => $log['id'],
                            'eventname' => $log['eventname'],
                            'action' => $log['action'],
                            'target' => $log['target'],
                            'ip' => $log['ip'],
                            'timestamp' => $tc,
                            'datetime' => date('Y-m-d H:i:s', $tc)
                        ];
                    }

                    $result['ips'] = $ips;
                    $result['logs'] = array_reverse($formattedLogs); // Más recientes primero para auditoría
                    $result['first_access'] = date('Y-m-d H:i:s', min($timestamps));
                    $result['last_access'] = date('Y-m-d H:i:s', max($timestamps));

                    // 3. Agrupar timestamps en sesiones (umbral de inactivad de 30 min)
                    sort($timestamps);
                    $sessions = [];
                    $total_seconds = 0;
                    $current_start = $timestamps[0];
                    $current_last = $timestamps[0];
                    $n = count($timestamps);

                    for ($i = 1; $i < $n; $i++) {
                        $diff = $timestamps[$i] - $current_last;
                        if ($diff < 1800) { // 30 minutos
                            $current_last = $timestamps[$i];
                        } else {
                            $duration = max(120, $current_last - $current_start + 120); // 2 min cortesía
                            $sessions[] = [
                                'start' => $current_start,
                                'end' => $current_last,
                                'date' => date('d/m/Y', $current_start),
                                'start_time' => date('H:i:s', $current_start),
                                'end_time' => date('H:i:s', $current_last),
                                'duration' => $duration
                            ];
                            $total_seconds += $duration;
                            $current_start = $timestamps[$i];
                            $current_last = $timestamps[$i];
                        }
                    }

                    $duration = max(120, $current_last - $current_start + 120);
                    $sessions[] = [
                        'start' => $current_start,
                        'end' => $current_last,
                        'date' => date('d/m/Y', $current_start),
                        'start_time' => date('H:i:s', $current_start),
                        'end_time' => date('H:i:s', $current_last),
                        'duration' => $duration
                    ];
                    $total_seconds += $duration;

                    $result['sessions'] = array_reverse($sessions);
                    $result['session_count'] = count($sessions);
                    $result['total_seconds'] = $total_seconds;
                }
            }
        } catch (Exception $e) {
            // Silencioso
        }

        return $result;
    }

    /**
     * Convierte una duración SCORM 1.2 (HHHH:MM:SS.ss) o SCORM 2004 (ISO-8601 PT#H#M#S) a segundos.
     */
    public static function parseScormDuration($val) {
        $val = trim((string)$val);
        if ($val === '') return 0;
        if (preg_match('/^(\d+):(\d{2}):(\d{2})(?:\.(\d+))?$/', $val, $m)) {
            return ((int)$m[1] * 3600) + ((int)$m[2] * 60) + (int)$m[3];
        }
        if (preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$/i', $val, $m)) {
            $d = (int)($m[1] ?? 0);
            $h = (int)($m[2] ?? 0);
            $min = (int)($m[3] ?? 0);
            $sec = (int)round((float)($m[4] ?? 0));
            return ($d * 86400) + ($h * 3600) + ($min * 60) + $sec;
        }
        return 0;
    }

    /**
     * Obtiene eventos de logstore_standard_log (con componente) y registros de tiempo/actividad SCORM
     * (scorm_scoes_track) para un curso y conjunto de usuarios de Moodle.
     */
    public function fetchCourseEventsAndScormTime($moodleCourseId, array $validUserIds) {
        $eventsByUser = [];
        $scormSecondsByUser = [];
        $scormLastTsByUser = [];

        if (!$this->isConnected() || empty($validUserIds) || !$moodleCourseId) {
            return ['events' => $eventsByUser, 'scorm_seconds' => $scormSecondsByUser, 'scorm_last_ts' => $scormLastTsByUser];
        }

        $prefix = $this->getTablePrefix();
        $placeholders = implode(',', array_fill(0, count($validUserIds), '?'));
        $params = array_merge([(int)$moodleCourseId], $validUserIds);

        // 1. Eventos estándar de Moodle con su componente e IP
        try {
            $sqlLogs = "SELECT userid, timecreated, component, ip, origin 
                        FROM {$prefix}logstore_standard_log 
                        WHERE courseid = ? AND userid IN ($placeholders) 
                        ORDER BY userid ASC, timecreated ASC";
            $stmtLogs = $this->mpdo->prepare($sqlLogs);
            $stmtLogs->execute($params);
            while ($row = $stmtLogs->fetch(PDO::FETCH_ASSOC)) {
                $uid = (int)$row['userid'];
                $ip = trim((string)($row['ip'] ?? ''));
                if ($ip === '0:0:0:0:0:0:0:1') {
                    $ip = '::1';
                }
                $eventsByUser[$uid][] = [
                    't' => (int)$row['timecreated'],
                    'c' => (string)($row['component'] ?? ''),
                    'ip' => $ip,
                    'origin' => (string)($row['origin'] ?? '')
                ];
            }
        } catch (Exception $ex) {}

        // 2. Actividad y tiempo real acumulado dentro de paquetes SCORM (scorm_scoes_track)
        try {
            $sqlScorm = "SELECT st.userid, st.scormid, st.scoid, st.attempt, st.element, st.value, st.timemodified
                         FROM {$prefix}scorm_scoes_track st
                         JOIN {$prefix}scorm s ON st.scormid = s.id
                         WHERE s.course = ? AND st.userid IN ($placeholders)
                           AND st.element IN (
                               'cmi.core.total_time', 'cmi.total_time',
                               'cmi.core.session_time', 'cmi.session_time',
                               'cmi.core.lesson_status', 'cmi.completion_status',
                               'cmi.core.lesson_location', 'cmi.location',
                               'cmi.suspend_data', 'cmi.core.score.raw', 'cmi.score.raw',
                               'x.start.time'
                           )";
            $stmtScorm = $this->mpdo->prepare($sqlScorm);
            $stmtScorm->execute($params);
            while ($row = $stmtScorm->fetch(PDO::FETCH_ASSOC)) {
                $uid = (int)$row['userid'];
                $tm = (int)$row['timemodified'];
                if ($tm > 0) {
                    $eventsByUser[$uid][] = ['t' => $tm, 'c' => 'mod_scorm', 'ip' => '', 'is_scorm_track' => true];
                    if (!isset($scormLastTsByUser[$uid]) || $tm > $scormLastTsByUser[$uid]) {
                        $scormLastTsByUser[$uid] = $tm;
                    }
                }
                if ($row['element'] === 'x.start.time' && is_numeric($row['value']) && (int)$row['value'] > 1000000000) {
                    $eventsByUser[$uid][] = ['t' => (int)$row['value'], 'c' => 'mod_scorm', 'ip' => '', 'is_scorm_track' => true];
                }
                if ($row['element'] === 'cmi.core.total_time' || $row['element'] === 'cmi.total_time') {
                    $sec = self::parseScormDuration($row['value']);
                    if ($sec > 0) {
                        // cmi.core.total_time es acumulativo entre todas las sesiones del SCO (no una sola sesión)
                        $scormSecondsByUser[$uid] = ($scormSecondsByUser[$uid] ?? 0) + min($sec, 1800000);
                    }
                }
            }
        } catch (Exception $ex) {}

        // Ordenar eventos cronológicamente por usuario
        foreach ($eventsByUser as $uid => &$evts) {
            usort($evts, function($a, $b) {
                return $a['t'] <=> $b['t'];
            });
        }
        unset($evts);

        return [
            'events' => $eventsByUser,
            'scorm_seconds' => $scormSecondsByUser,
            'scorm_last_ts' => $scormLastTsByUser
        ];
    }

    /**
     * Calcula sesiones y tiempo total de conexión combinando eventos de Moodle y seguimiento SCORM.
     * - En actividades SCORM (mod_scorm): permite pausas entre eventos de hasta 6 horas (21600s),
     *   ya que el estudio dentro del reproductor HTML5/SCORM no genera clics intermedios en Moodle.
     * - En cuestionarios/lecturas (quiz, resource, book, page, lesson, assign): hasta 2 horas (7200s).
     * - En navegación general del curso: umbral estándar de 30 minutos (1800s).
     * - Si $splitOnIpChange es true, divide la sesión cuando cambia la IP del alumno para poder
     *   imputar con exactitud las horas realizadas desde cada dirección IP (p. ej. 10% empresa FUNDAE).
     * - Si el tiempo real registrado por SCORM (cmi.core.total_time) supera al de la línea temporal
     *   (por ejemplo, cuando el alumno cierra la pestaña sin volver al curso), se consolida la diferencia.
     */
    public static function calculateSessionsFromEvents(array $events, $scormTotalSeconds = 0, $scormLastTs = 0, $splitOnIpChange = false) {
        $sessions = [];
        $timelineSeconds = 0;
        $lastKnownIp = '';
        $lastScormIp = '';

        if (!empty($events)) {
            usort($events, function($a, $b) {
                return $a['t'] <=> $b['t'];
            });

            $studyComponents = [
                'mod_quiz' => true, 'mod_resource' => true, 'mod_book' => true,
                'mod_page' => true, 'mod_lesson' => true, 'mod_assign' => true,
                'mod_url' => true, 'mod_folder' => true
            ];

            $currentStart = $events[0]['t'];
            $currentLast = $events[0]['t'];
            $prevComp = $events[0]['c'] ?? '';
            $currentIp = trim((string)($events[0]['ip'] ?? ''));
            $sessionEvents = 1;
            if ($currentIp !== '') {
                $lastKnownIp = $currentIp;
                if ($prevComp === 'mod_scorm') {
                    $lastScormIp = $currentIp;
                }
            }
            $n = count($events);

            for ($i = 1; $i < $n; $i++) {
                $currTs = $events[$i]['t'];
                $currComp = $events[$i]['c'] ?? '';
                $currIp = trim((string)($events[$i]['ip'] ?? ''));
                $diff = $currTs - $currentLast;

                if ($currIp !== '') {
                    $lastKnownIp = $currIp;
                    if ($currComp === 'mod_scorm') {
                        $lastScormIp = $currIp;
                    }
                }

                $ipChanged = ($splitOnIpChange && $currIp !== '' && $currentIp !== '' && $currIp !== $currentIp);

                if ($diff <= 0 && !$ipChanged) {
                    if ($currComp === 'mod_scorm') {
                        $prevComp = 'mod_scorm';
                    }
                    if ($currentIp === '' && $currIp !== '') {
                        $currentIp = $currIp;
                    }
                    $sessionEvents++;
                    continue;
                }

                if ($prevComp === 'mod_scorm' || $currComp === 'mod_scorm') {
                    $maxGap = 21600; // 6 horas para estudio continuo dentro de paquetes SCORM
                } elseif (isset($studyComponents[$prevComp]) || isset($studyComponents[$currComp])) {
                    $maxGap = 7200; // 2 horas para cuestionarios o lectura de temarios/PDF
                } else {
                    $maxGap = 1800; // 30 minutos para navegación general
                }

                if ($diff <= $maxGap && !$ipChanged) {
                    $currentLast = $currTs;
                    if ($currentIp === '' && $currIp !== '') {
                        $currentIp = $currIp;
                    }
                    $sessionEvents++;
                } else {
                    $dur = ($currentLast - $currentStart) + 120; // 2 min de cortesía al cerrar sesión
                    $sessions[] = [
                        'start' => $currentStart,
                        'end' => $currentLast,
                        'duration' => $dur,
                        'ip' => $currentIp !== '' ? $currentIp : 'Sin IP',
                        'events_count' => $sessionEvents
                    ];
                    $timelineSeconds += $dur;
                    $currentStart = $currTs;
                    $currentLast = $currTs;
                    $currentIp = $currIp;
                    $sessionEvents = 1;
                }
                $prevComp = $currComp;
            }

            $dur = ($currentLast - $currentStart) + 120;
            $sessions[] = [
                'start' => $currentStart,
                'end' => $currentLast,
                'duration' => $dur,
                'ip' => $currentIp !== '' ? $currentIp : 'Sin IP',
                'events_count' => $sessionEvents
            ];
            $timelineSeconds += $dur;
        }

        $scormTotalSeconds = (int)$scormTotalSeconds;
        $finalTotal = $timelineSeconds;

        // Si SCORM registró tiempo de estudio adicional no reflejado en eventos de salida del log
        if ($scormTotalSeconds > $timelineSeconds) {
            $extra = $scormTotalSeconds - $timelineSeconds;
            if ($extra >= 60) {
                $refTs = $scormLastTs > 0 ? $scormLastTs : (!empty($events) ? $events[count($events) - 1]['t'] : time());
                $scormIp = $lastScormIp !== '' ? $lastScormIp : ($lastKnownIp !== '' ? $lastKnownIp : 'Sin IP');
                $sessions[] = [
                    'start' => max(0, $refTs - $extra),
                    'end' => $refTs,
                    'duration' => $extra,
                    'ip' => $scormIp,
                    'events_count' => 1,
                    'is_scorm_extra' => true
                ];
            }
            $finalTotal = $scormTotalSeconds;
        }

        return [
            'sessions' => $sessions,
            'total_seconds' => $finalTotal,
            'timeline_seconds' => $timelineSeconds,
            'scorm_seconds' => $scormTotalSeconds
        ];
    }

    /**
     * Agrupa sesiones (ya calculadas con IP) en un resumen unificado por dirección IP,
     * ordenado de mayor a menor tiempo de conexión.
     */
    public static function summarizeSessionsByIp(array $sessions) {
        $byIp = [];
        foreach ($sessions as $s) {
            $ip = trim((string)($s['ip'] ?? ''));
            if ($ip === '') {
                $ip = 'Sin IP';
            }
            if (!isset($byIp[$ip])) {
                $byIp[$ip] = [
                    'ip' => $ip,
                    'total_seconds' => 0,
                    'sessions_count' => 0,
                    'events_count' => 0,
                    'first_access' => $s['start'],
                    'last_access' => $s['end'] ?? $s['start'],
                    'sessions' => []
                ];
            }
            $byIp[$ip]['total_seconds'] += (int)($s['duration'] ?? 0);
            $byIp[$ip]['sessions_count']++;
            $byIp[$ip]['events_count'] += (int)($s['events_count'] ?? 1);
            if ($s['start'] < $byIp[$ip]['first_access']) {
                $byIp[$ip]['first_access'] = $s['start'];
            }
            $sEnd = $s['end'] ?? $s['start'];
            if ($sEnd > $byIp[$ip]['last_access']) {
                $byIp[$ip]['last_access'] = $sEnd;
            }
            $byIp[$ip]['sessions'][] = $s;
        }

        uasort($byIp, function($a, $b) {
            return $b['total_seconds'] <=> $a['total_seconds'];
        });

        return array_values($byIp);
    }

    /**
     * Comprueba si una IP coincide con un filtro introducido por el usuario.
     * Soporta múltiples entradas separadas por coma, punto y coma o salto de línea,
     * coincidencias exactas, prefijos/comodines (ej. "88.12.45.*" o "88.12.45.") y CIDR IPv4 (ej. "88.12.45.0/24").
     */
    public static function ipMatchesFilter($ip, $filterString) {
        $ip = trim((string)$ip);
        $filterString = trim((string)$filterString);
        if ($ip === '' || $ip === 'Sin IP' || $filterString === '') {
            return false;
        }

        $tokens = preg_split('/[\s,;]+/', $filterString, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens as $tok) {
            $tok = trim($tok);
            if ($tok === '') continue;

            // Exact match
            if (strcasecmp($ip, $tok) === 0) {
                return true;
            }

            // CIDR IPv4 (ej. 88.12.45.0/24)
            if (strpos($tok, '/') !== false) {
                list($subnet, $bits) = explode('/', $tok, 2);
                $bits = (int)$bits;
                $ipLong = ip2long($ip);
                $subLong = ip2long($subnet);
                if ($ipLong !== false && $subLong !== false && $bits >= 0 && $bits <= 32) {
                    $mask = $bits === 0 ? 0 : (~0 << (32 - $bits));
                    if (($ipLong & $mask) === ($subLong & $mask)) {
                        return true;
                    }
                }
                continue;
            }

            // Wildcard (ej. 88.12.45.*)
            if (strpos($tok, '*') !== false) {
                $pattern = '/^' . str_replace('\*', '.*', preg_quote($tok, '/')) . '$/i';
                if (preg_match($pattern, $ip)) {
                    return true;
                }
                continue;
            }

            // Prefijo terminado en punto (ej. 88.12.45.)
            if (substr($tok, -1) === '.' && stripos($ip, $tok) === 0) {
                return true;
            }
        }

        return false;
    }
}
?>
