<?php
// includes/moodle_api.php

class MoodleAPI {
    private $url;
    private $token;
    private $pdo;
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
        // Cargar configuración de DB
        $stmt = $pdo->query("SELECT clave, valor FROM configuracion WHERE clave IN ('moodle_url', 'moodle_token')");
        $config = [];
        while ($row = $stmt->fetch()) {
            $config[$row['clave']] = $row['valor'];
        }
        
        $moodleUrl = $config['moodle_url'] ?? '';
        $moodleToken = $config['moodle_token'] ?? '';
        
        // Sobrescribir dinámicamente según el entorno para evitar errores de copia de Base de Datos
        if (defined('MOODLE_URL_OVERRIDE') && MOODLE_URL_OVERRIDE !== '') {
            $moodleUrl = MOODLE_URL_OVERRIDE;
        }
        if (defined('MOODLE_TOKEN_OVERRIDE') && MOODLE_TOKEN_OVERRIDE !== '') {
            $moodleToken = MOODLE_TOKEN_OVERRIDE;
        }
        
        // Formato URL correcto para REST
        $cleanUrl = rtrim($moodleUrl, '/');
        // Eliminar si el usuario pegó la URL de la página de tokens por error
        $cleanUrl = str_replace('/admin/webservice/tokens.php', '', $cleanUrl);
        
        $this->url = $cleanUrl !== '' ? $cleanUrl . '/webservice/rest/server.php' : '';
        $this->token = $moodleToken;
    }
    
    public function isConfigured() {
        return !empty($this->url) && !empty($this->token) && strpos($this->url, 'http') === 0;
    }
    
    private function call($functionName, $params = []) {
        if (!$this->isConfigured()) {
            throw new Exception("Moodle no está configurado (URL o Token faltante).");
        }
        
        $serverurl = $this->url . '?wstoken=' . $this->token . '&wsfunction=' . $functionName . '&moodlewsrestformat=json';
        
        $ch = curl_init($serverurl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        
        // En producción se debe verificar el SSL, desactivamos para entorno de pruebas/locales a veces problemáticos
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); 
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); // Seguir redirecciones (ej: http -> https)
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
        
        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        
        if ($error) {
            throw new Exception("Error de conexión cURL: " . $error . " (URL: " . $serverurl . ")");
        }
        
        $result = json_decode($response, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            $extra = "";
            if (strpos($response, '<title>Redireccionar</title>') !== false || strpos($response, 'Redirect') !== false) {
                $extra = " <strong>Sugerencia: Revisa si la URL de Moodle en Configuración es correcta y usa https://.</strong>";
            }
            throw new Exception("Error al decodificar respuesta JSON de Moodle en la URL: " . $serverurl . ". Posible página de redirección HTML recibida." . $extra);
        }
        
        if (isset($result['exception'])) {
            $msg = $result['message'] ?? $result['exception'];
            if (!empty($result['debuginfo'])) {
                $msg .= " (Detalles: " . $result['debuginfo'] . ")";
            }
            throw new Exception("Moodle API Error (" . $functionName . "): " . $msg);
        }
        
        if ($result === null) {
            if (trim($response) === 'null') {
                return true; // Es una respuesta exitosa tipo void (sin retorno) de Moodle
            }
            throw new Exception("Moodle devolvió una respuesta vacía o nula.");
        }
        
        return $result;
    }
    
    // ==========================================
    // FUNCIONES PRINCIPALES
    // ==========================================
    
    /**
     * Obtener información del sitio y funciones permitidas para el token
     */
    public function getSiteInfo() {
        return $this->call('core_webservice_get_site_info');
    }
    
    /**
     * Obtener lista de todos los cursos
     */
    public function getCourses() {
        // 1. Intentar por conexión directa a la Base de Datos de Moodle (si está disponible)
        try {
            require_once __DIR__ . '/moodle_db.php';
            $moodleDb = new MoodleDB();
            if ($moodleDb->isConnected()) {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                $stmt = $mpdo->query("SELECT id, shortname, fullname, visible FROM {$prefix}course WHERE id != 1 ORDER BY fullname ASC");
                $dbCourses = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($dbCourses)) {
                    return $dbCourses;
                }
            }
        } catch (Exception $e) {
            // Continuar con API REST si falla la BD
        }

        // 2. Intentar API core_course_get_courses
        try {
            return $this->call('core_course_get_courses', []);
        } catch (Exception $e) {
            // 3. Fallback: probar con core_course_search_courses si core_course_get_courses no está permitida en el token
            try {
                $res = $this->call('core_course_search_courses', ['criterianame' => 'search', 'criteriavalue' => '']);
                if (isset($res['courses']) && is_array($res['courses'])) {
                    return $res['courses'];
                }
            } catch (Exception $e2) {
                // Lanzar la excepción original para información clara
                throw $e;
            }
        }

        return [];
    }

    /**
     * Busca un curso por ID real, por idnumber o por shortname en Moodle y devuelve su ID real de Moodle
     */
    public function findCourseId($targetId) {
        if (empty($targetId)) return null;
        
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                
                // 1. Probar por id exacto y por idnumber, priorizando el curso que tenga módulos/contenido real si el de id exacto está vacío
                $stmt = $mpdo->prepare("
                    SELECT c.id, (SELECT COUNT(*) FROM {$prefix}course_modules cm WHERE cm.course = c.id) as mod_cnt
                    FROM {$prefix}course c
                    WHERE c.id = ? LIMIT 1
                ");
                $stmt->execute([(int)$targetId]);
                $byId = $stmt->fetch(PDO::FETCH_ASSOC);

                $stmt2 = $mpdo->prepare("
                    SELECT c.id, (SELECT COUNT(*) FROM {$prefix}course_modules cm WHERE cm.course = c.id) as mod_cnt
                    FROM {$prefix}course c
                    WHERE c.idnumber = ? OR c.idnumber = ?
                    ORDER BY mod_cnt DESC, c.id DESC LIMIT 1
                ");
                $stmt2->execute([(string)$targetId, (int)$targetId]);
                $byIdNum = $stmt2->fetch(PDO::FETCH_ASSOC);

                if ($byId && $byIdNum && (int)$byId['id'] !== (int)$byIdNum['id']) {
                    if ((int)$byId['mod_cnt'] === 0 && (int)$byIdNum['mod_cnt'] > 0) {
                        return (int)$byIdNum['id'];
                    }
                }
                if ($byId && !empty($byId['id'])) return (int)$byId['id'];
                if ($byIdNum && !empty($byIdNum['id'])) return (int)$byIdNum['id'];
                
                // 3. Probar por shortname
                $stmt3 = $mpdo->prepare("SELECT id FROM {$prefix}course WHERE shortname = ? LIMIT 1");
                $stmt3->execute([(string)$targetId]);
                $realId3 = $stmt3->fetchColumn();
                if ($realId3) return (int)$realId3;
                
            } catch (Exception $e) {}
        }

        // Fallback por API
        try {
            $res = $this->call('core_course_get_courses_by_field', ['field' => 'id', 'value' => (int)$targetId]);
            if (!empty($res['courses'][0]['id'])) {
                return (int)$res['courses'][0]['id'];
            }
        } catch (Exception $e) {}

        try {
            $res2 = $this->call('core_course_get_courses_by_field', ['field' => 'idnumber', 'value' => (string)$targetId]);
            if (!empty($res2['courses'][0]['id'])) {
                return (int)$res2['courses'][0]['id'];
            }
        } catch (Exception $e) {}

        try {
            $res3 = $this->call('core_course_get_courses_by_field', ['field' => 'shortname', 'value' => (string)$targetId]);
            if (!empty($res3['courses'][0]['id'])) {
                return (int)$res3['courses'][0]['id'];
            }
        } catch (Exception $e) {}

        return null;
    }

    /**
     * Verificar si un curso existe por su ID de Moodle (comprueba BD de Moodle primero)
     */
    public function courseExists($courseId) {
        return (bool)$this->findCourseId($courseId);
    }

    /**
     * Obtener todos los usuarios (requiere permiso de admin en el token)
     */
    public function getAllUsers() {
        // Intentar buscar por email que contenga @ (todos suelen tenerlo)
        return $this->call('core_user_get_users', ['criteria' => [['key' => 'email', 'value' => '%@%']]]);
    }
    
    /**
     * Obtener usuarios por campo (ej. 'email')
     */
    public function getUsersByField($field, $values) {
        // 1. Intentar consultar por base de datos directa primero
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected() && !empty($values)) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                $fieldSafe = in_array($field, ['id', 'username', 'email', 'idnumber']) ? $field : 'email';
                $val = $values[0];
                $stmt = $mpdo->prepare("SELECT id, username, firstname, lastname, email, auth, deleted, suspended FROM {$prefix}user WHERE {$fieldSafe} = ? AND deleted = 0 LIMIT 1");
                $stmt->execute([$val]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($user) {
                    return ['users' => [$user]];
                }
            } catch (Exception $dbEx) {
                // Fallback
            }
        }

        // 2. Intentamos con core_user_get_users_by_field
        try {
            $params = [
                'field' => $field,
                'values' => $values
            ];
            $res = $this->call('core_user_get_users_by_field', $params);
            if (is_array($res)) {
                return ['users' => $res];
            }
        } catch (Exception $e) {
            // Silencioso, intentamos el siguiente método
        }

        // 3. Fallback al método original core_user_get_users
        try {
            $params = [
                'criteria' => [
                    [
                        'key' => $field,
                        'value' => $values[0]
                    ]
                ]
            ];
            $res2 = $this->call('core_user_get_users', $params);
            if (is_array($res2)) {
                return $res2;
            }
        } catch (Exception $e2) {
            // Si el token no tiene permisos de lectura de usuarios, devolvemos vacío para continuar con la creación
            return ['users' => []];
        }

        return ['users' => []];
    }
    
    /**
     * Buscar un usuario en Moodle de forma exhaustiva (email, username, DNI, o nombre completo)
     */
    public function findUserByAny($email = '', $username = '', $dni = '', $fullname = '') {
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                
                // 1. Buscar todos los candidatos en Moodle (priorizando aquellos con matrículas activas y accesos recientes)
                $cleanDni = !empty($dni) ? strtolower(trim(str_replace([' ', '-', '.'], '', $dni))) : '';
                $cleanUser = !empty($username) ? strtolower(trim($username)) : '';
                $cleanEmail = !empty($email) ? strtolower(trim($email)) : '';
                
                $whereConds = [];
                $whereParams = [];
                
                if (!empty($cleanEmail)) {
                    $whereConds[] = "LOWER(u.email) = ?";
                    $whereParams[] = $cleanEmail;
                }
                if (!empty($cleanUser)) {
                    $whereConds[] = "LOWER(u.username) = ?";
                    $whereParams[] = $cleanUser;
                }
                if (!empty($cleanDni)) {
                    $whereConds[] = "LOWER(u.username) = ? OR LOWER(u.idnumber) = ?";
                    $whereParams[] = $cleanDni;
                    $whereParams[] = $cleanDni;
                }

                if (!empty($whereConds)) {
                    $sqlWhere = implode(' OR ', $whereConds);
                    $stmt = $mpdo->prepare("
                        SELECT u.id, u.username, u.firstname, u.lastname, u.email, u.firstaccess, u.lastaccess,
                               (SELECT COUNT(*) FROM {$prefix}user_enrolments ue WHERE ue.userid = u.id) as enrol_count
                        FROM {$prefix}user u
                        WHERE ($sqlWhere) AND u.deleted = 0
                        ORDER BY enrol_count DESC, u.lastaccess DESC, u.id DESC
                        LIMIT 1
                    ");
                    $stmt->execute($whereParams);
                    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) return $row;
                }

                // 2. Buscar por Nombre + Apellidos EXACTO solo si no hay conflicto de DNI ni email
                if (!empty($fullname)) {
                    $cleanFull = preg_replace('/\s+/', ' ', mb_strtolower(trim($fullname), 'UTF-8'));
                    if (strpos($cleanFull, ' ') !== false) {
                        $stmt = $mpdo->prepare("
                            SELECT u.id, u.username, u.firstname, u.lastname, u.email, u.idnumber,
                                   (SELECT COUNT(*) FROM {$prefix}user_enrolments ue WHERE ue.userid = u.id) as enrol_count
                            FROM {$prefix}user u
                            WHERE LOWER(TRIM(CONCAT(u.firstname, ' ', u.lastname))) = ? AND u.deleted = 0
                            ORDER BY enrol_count DESC, u.lastaccess DESC, u.id DESC
                            LIMIT 5
                        ");
                        $stmt->execute([$cleanFull]);
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cand) {
                            $candEmail = strtolower(trim((string)($cand['email'] ?? '')));
                            $candUser  = strtolower(trim((string)($cand['username'] ?? '')));
                            $candIdNum = strtolower(trim((string)($cand['idnumber'] ?? '')));
                            // Nunca solapar con otro alumno que tenga distinto email o distinto DNI
                            if ($cleanEmail !== '' && $candEmail !== '' && $candEmail !== $cleanEmail) {
                                continue;
                            }
                            if ($cleanDni !== '' && $candUser !== '' && $candUser !== $cleanDni && $candIdNum !== $cleanDni) {
                                continue;
                            }
                            return $cand;
                        }
                    }
                }
            } catch (Exception $e) {}
        }
        
        // Fallback por Web Services API
        if (!empty($email)) {
            try {
                $res = $this->getUsersByField('email', [$email]);
                if (!empty($res['users'][0])) return $res['users'][0];
            } catch (Exception $e) {}
        }
        if (!empty($username)) {
            try {
                $res = $this->getUsersByField('username', [$username]);
                if (!empty($res['users'][0])) return $res['users'][0];
            } catch (Exception $e) {}
        }
        return null;
    }
    
    /**
     * Garantiza que cualquier contraseña generada para Moodle cumpla la política de seguridad:
     * - Al menos 8 caracteres
     * - Al menos 1 dígito (0-9)
     * - Al menos 1 minúscula (a-z)
     * - Al menos 1 mayúscula (A-Z)
     * - Al menos 1 carácter especial (*, -, #)
     */
    public static function ensureStrongPassword($password = '', $seed = '') {
        $pwd = trim((string)$password);

        if ($pwd === '') {
            $cleanSeed = preg_replace('/[^a-zA-Z0-9]/', '', (string)$seed);
            if ($cleanSeed !== '' && preg_match('/\d/', $cleanSeed)) {
                $pwd = 'Edite-' . $cleanSeed . '*';
            } else {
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
                    $specials[random_int(0, strlen($specials) - 1)],
                ];
                for ($i = 0; $i < 3; $i++) {
                    $chars[] = $all[random_int(0, strlen($all) - 1)];
                }
                shuffle($chars);
                return implode('', $chars);
            }
        }

        if (!preg_match('/[A-Z]/', $pwd)) {
            $pwd .= 'E';
        }
        if (!preg_match('/[a-z]/', $pwd)) {
            $pwd .= 'f';
        }
        if (!preg_match('/[0-9]/', $pwd)) {
            $pwd .= '26';
        }
        if (!preg_match('/[^a-zA-Z0-9]/', $pwd)) {
            $pwd .= '*';
        }
        while (strlen($pwd) < 8) {
            $pwd .= random_int(2, 9);
        }

        return $pwd;
    }

    /**
     * Crear un usuario nuevo
     */
    public function createUser($username, $password, $firstname, $lastname, $email) {
        $username = strtolower(trim($username));
        $email = strtolower(trim($email));
        $password = self::ensureStrongPassword($password, $username);

        // 1. Intentar crear por base de datos directa si está disponible
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();

                // Comprobar si ya existe un usuario ACTIVO (deleted = 0) por username (DNI)
                $stmtCheck = $mpdo->prepare("SELECT id, username, email, firstname, lastname FROM {$prefix}user WHERE LOWER(username) = ? AND deleted = 0 LIMIT 1");
                $stmtCheck->execute([$username]);
                $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    return [['id' => (int)$existing['id'], 'username' => $existing['username']]];
                }

                // Si el email no está vacío, solo reutilizar por email si NO pertenece a otra persona con otro DNI/username
                if ($email !== '') {
                    $stmtCheckEm = $mpdo->prepare("SELECT id, username, email, firstname, lastname FROM {$prefix}user WHERE LOWER(email) = ? AND deleted = 0 LIMIT 1");
                    $stmtCheckEm->execute([$email]);
                    $existingEm = $stmtCheckEm->fetch(PDO::FETCH_ASSOC);
                    if ($existingEm) {
                        $exUser = strtolower(trim((string)$existingEm['username']));
                        $exFull = mb_strtolower(trim($existingEm['firstname'] . ' ' . $existingEm['lastname']), 'UTF-8');
                        $reqFull = mb_strtolower(trim($firstname . ' ' . $lastname), 'UTF-8');
                        // Si es la misma persona o mismo username, reutilizar; si es otra persona distinta (email compartido de empresa), crear cuenta propia con su DNI como username
                        if ($exUser === $username || $exFull === $reqFull) {
                            return [['id' => (int)$existingEm['id'], 'username' => $existingEm['username']]];
                        }
                    }
                }

                // Si existe un usuario borrado (deleted = 1) con exactamente ese username, evitar colisión de clave única (mnethostid, username)
                $stmtDel = $mpdo->prepare("SELECT id FROM {$prefix}user WHERE LOWER(username) = ? AND deleted = 1 LIMIT 1");
                $stmtDel->execute([$username]);
                if ($delRow = $stmtDel->fetch(PDO::FETCH_ASSOC)) {
                    $mpdo->prepare("UPDATE {$prefix}user SET username = CONCAT(username, '.del.', id) WHERE id = ?")->execute([(int)$delRow['id']]);
                }

                // Obtener columnas reales de la tabla user en esta versión de Moodle
                $colsStmt = $mpdo->query("SHOW COLUMNS FROM {$prefix}user");
                $existingCols = [];
                if ($colsStmt) {
                    while ($col = $colsStmt->fetch(PDO::FETCH_ASSOC)) {
                        $existingCols[$col['Field']] = $col;
                    }
                }

                $now = time();
                $hash = password_hash($password, PASSWORD_BCRYPT);
                
                // Mapeo completo de valores estándar en Moodle
                $dataMap = [
                    'auth' => 'manual',
                    'confirmed' => 1,
                    'policyagreed' => 0,
                    'deleted' => 0,
                    'suspended' => 0,
                    'mnethostid' => 1,
                    'username' => $username,
                    'password' => $hash,
                    'idnumber' => '',
                    'firstname' => $firstname,
                    'lastname' => $lastname,
                    'email' => $email,
                    'emailstop' => 0,
                    'phone1' => '',
                    'phone2' => '',
                    'institution' => '',
                    'department' => '',
                    'address' => '',
                    'city' => '',
                    'country' => 'ES',
                    'lang' => 'es',
                    'calendartype' => '',
                    'theme' => '',
                    'timezone' => '99',
                    'firstaccess' => 0,
                    'lastaccess' => 0,
                    'lastlogin' => 0,
                    'currentlogin' => 0,
                    'lastip' => '',
                    'secret' => '',
                    'picture' => 0,
                    'description' => '',
                    'descriptionformat' => 1,
                    'mailformat' => 1,
                    'maildigest' => 0,
                    'maildisplay' => 2,
                    'autosubscribe' => 1,
                    'trackforums' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'trustbitmask' => 0,
                    'imagealt' => '',
                    'lastnamephonetic' => '',
                    'firstnamephonetic' => '',
                    'middlename' => '',
                    'alternatename' => '',
                    'moodlenetprofile' => ''
                ];

                $fields = [];
                $placeholders = [];
                $values = [];

                foreach ($existingCols as $colName => $colInfo) {
                    if ($colName === 'id') continue;
                    if (array_key_exists($colName, $dataMap)) {
                        $fields[] = $colName;
                        $placeholders[] = '?';
                        $values[] = $dataMap[$colName];
                    } elseif ($colInfo['Null'] === 'NO' && $colInfo['Default'] === null) {
                        $fields[] = $colName;
                        $placeholders[] = '?';
                        $values[] = (strpos(strtolower($colInfo['Type']), 'int') !== false) ? 0 : '';
                    }
                }

                $sql = "INSERT INTO {$prefix}user (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
                $stmtIns = $mpdo->prepare($sql);
                $stmtIns->execute($values);
                $newUserId = (int)$mpdo->lastInsertId();

                if ($newUserId > 0) {
                    try {
                        $stmtUCtx = $mpdo->prepare("INSERT INTO {$prefix}context (contextlevel, instanceid, depth, path) VALUES (30, ?, 2, ?)");
                        $stmtUCtx->execute([$newUserId, '/1']);
                        $uctxId = (int)$mpdo->lastInsertId();
                        if ($uctxId > 0) {
                            $mpdo->prepare("UPDATE {$prefix}context SET path = ? WHERE id = ?")->execute(["/1/{$uctxId}", $uctxId]);
                        }
                    } catch (Exception $uEx) {}

                    return [['id' => $newUserId, 'username' => $username]];
                }
            } catch (Exception $dbEx) {
                // Fallback a API REST
            }
        }

        $params = [
            'users' => [
                [
                    'username' => $username,
                    'password' => $password,
                    'firstname' => $firstname,
                    'lastname' => $lastname,
                    'email' => $email,
                    'auth' => 'manual',
                    'lang' => 'es',
                    'maildisplay' => 0
                ]
            ]
        ];
        return $this->call('core_user_create_users', $params);
    }

    /**
     * Sube un archivo local al área de draft de Moodle y retorna el itemid de draft generado
     */
    public function uploadFile($localFilePath) {
        if (!$this->isConfigured()) {
            throw new Exception("Moodle no está configurado (URL o Token faltante).");
        }
        if (!file_exists($localFilePath)) {
            throw new Exception("El archivo local no existe: " . $localFilePath);
        }

        // Obtener URL de webservice/upload.php a partir de la URL de webservice/rest/server.php
        $uploadUrl = str_replace('/webservice/rest/server.php', '/webservice/upload.php', $this->url);
        
        $ch = curl_init($uploadUrl);
        
        $cFile = new CurlFile($localFilePath, mime_content_type($localFilePath), basename($localFilePath));
        
        $postData = [
            'token' => $this->token,
            'filearea' => 'draft',
            'itemid' => 0,
            'file' => $cFile
        ];
        
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        
        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        
        if ($error) {
            throw new Exception("Error cURL al subir archivo a Moodle: " . $error);
        }
        
        $result = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Error al decodificar respuesta de subida de Moodle: " . $response);
        }
        
        if (is_array($result) && isset($result[0]['itemid'])) {
            return (int)$result[0]['itemid'];
        }
        
        if (isset($result['exception'])) {
            throw new Exception("Excepción al subir archivo a Moodle: " . ($result['message'] ?? $result['exception']));
        }
        
        throw new Exception("Respuesta inesperada al subir archivo a Moodle: " . $response);
    }

    /**
     * Sincroniza la foto de un usuario con la de Moodle a partir de una ruta local
     */
    public function updateUserPicture($moodleUserId, $localFilePath) {
        $itemId = $this->uploadFile($localFilePath);
        if ($itemId > 0) {
            return $this->updateUser($moodleUserId, ['userpicture' => $itemId]);
        }
        return false;
    }

    /**
     * Descarga la foto de perfil desde Moodle y la establece en la Intranet
     */
    public function syncUserPictureFromMoodle($userId, $moodleUserId) {
        if (empty($userId) || empty($moodleUserId)) return false;
        
        $moodleUrl = rtrim($this->url, '/');
        $moodleUrl = str_replace('/webservice/rest/server.php', '', $moodleUrl);
        
        // f3 (alta resolución), f1 (estándar)
        $urls = [
            "$moodleUrl/user/pix.php/$moodleUserId/f3.jpg",
            "$moodleUrl/user/pix.php/$moodleUserId/f1.jpg"
        ];
        
        $imageData = null;
        foreach ($urls as $url) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');
            $res = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);
            
            if ($httpCode == 200 && strpos($contentType, 'image') !== false && strlen($res) > 500) {
                $imageData = $res;
                break;
            }
        }
        
        if ($imageData) {
            $uploadDir = __DIR__ . '/../uploads/usuarios/' . $userId;
            if (!file_exists($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $fileName = 'avatar_moodle_' . time() . '.jpg';
            $targetFile = $uploadDir . '/' . $fileName;
            $relPath = 'uploads/usuarios/' . $userId . '/' . $fileName;
            
            if (file_put_contents($targetFile, $imageData)) {
                if ($this->pdo) {
                    $this->pdo->prepare("UPDATE usuarios SET foto = ? WHERE id = ?")->execute([$relPath, $userId]);
                }
                return $relPath;
            }
        }
        
        return false;
    }

    /**
     * Actualizar un usuario existente
     */
    public function updateUser($moodleUserId, $data) {
        // 1. Intentar actualizar por base de datos directa si Moodle DB está disponible
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                
                $sets = [];
                $params = [];
                if (isset($data['password']) && !empty($data['password'])) {
                    $hash = password_hash($data['password'], PASSWORD_BCRYPT);
                    $sets[] = "password = ?";
                    $params[] = $hash;
                    $sets[] = "auth = 'manual'";
                    $sets[] = "suspended = 0";
                    $sets[] = "deleted = 0";
                }
                if (isset($data['firstname'])) {
                    $sets[] = "firstname = ?";
                    $params[] = $data['firstname'];
                }
                if (isset($data['lastname'])) {
                    $sets[] = "lastname = ?";
                    $params[] = $data['lastname'];
                }
                if (isset($data['email'])) {
                    $sets[] = "email = ?";
                    $params[] = strtolower($data['email']);
                }
                if (!empty($sets)) {
                    $params[] = (int)$moodleUserId;
                    $sql = "UPDATE {$prefix}user SET " . implode(', ', $sets) . " WHERE id = ?";
                    $stmt = $mpdo->prepare($sql);
                    $stmt->execute($params);
                }
            } catch (Exception $dbEx) {}
        }

        // 2. Fallback / actualización por API REST
        $user = ['id' => $moodleUserId];
        if (isset($data['firstname'])) $user['firstname'] = $data['firstname'];
        if (isset($data['lastname'])) $user['lastname'] = $data['lastname'];
        if (isset($data['email'])) $user['email'] = strtolower($data['email']);
        if (isset($data['password'])) $user['password'] = $data['password'];
        if (isset($data['userpicture'])) $user['userpicture'] = $data['userpicture'];

        $params = ['users' => [$user]];
        try {
            return $this->call('core_user_update_users', $params);
        } catch (Exception $e) {
            return true;
        }
    }

    /**
     * Crear o actualizar un Inspector/Gestor SEPE en Moodle y matricularlo en un curso y grupo
     */
    public function provisionInspector($courseId, $groupId, $gestorUsername, $gestorPassword) {
        $rawUsername = trim($gestorUsername ?? '');
        if (empty($rawUsername)) return null;

        $username = preg_replace('/[^a-z0-9_.-]/', '', strtolower(str_replace(' ', '_', $rawUsername)));
        $email = $username . '@avefp.es';
        $password = trim($gestorPassword ?? '');
        if (empty($password)) {
            $password = 'InspectorSepe-2026*';
        } else {
            $password = self::ensureStrongPassword($password, $username);
        }

        $cId = $this->findCourseId($courseId);
        if (!$cId && is_numeric($courseId)) {
            $cId = (int)$courseId;
        }

        $existingGestor = $this->getUsersByField('username', [$username]);
        $gestorUserId = null;
        if (!empty($existingGestor) && isset($existingGestor['users'][0])) {
            $gestorUserId = (int)$existingGestor['users'][0]['id'];
            // IMPORTANTE: Actualizar SIEMPRE la contraseña en Moodle para que coincida exactamente con la de la Intranet
            $this->updateUser($gestorUserId, ['password' => $password]);
        } else {
            $newGestor = $this->createUser(
                $username,
                $password,
                'Inspector',
                'SEPE',
                $email
            );
            if (!empty($newGestor) && isset($newGestor[0]['id'])) {
                $gestorUserId = (int)$newGestor[0]['id'];
            }
        }

        if ($gestorUserId && $cId) {
            // Matricular como Profesor sin permiso de edición (rol_id = 4)
            $this->enrolUser($gestorUserId, (int)$cId, 4);
            if ($groupId) {
                $this->addUserToGroup((int)$groupId, $gestorUserId);
            }
        }

        return $gestorUserId;
    }
    
    /**
     * Crear un grupo en un curso
     */
    public function createGroup($courseId, $groupName, $description = '') {
        // 1. Intentar buscar en la base de datos de Moodle primero
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
                $stmt = $mpdo->prepare("SELECT id FROM {$prefix}groups WHERE courseid = ? AND name = ? LIMIT 1");
                $stmt->execute([(int)$courseId, $groupName]);
                $row = $stmt->fetch();
                if ($row) {
                    return [
                        [
                            'id' => (int)$row['id'],
                            'courseid' => (int)$courseId,
                            'name' => $groupName
                        ]
                    ];
                }
            } catch (Exception $e) {
                // Silencioso, continuamos
            }
        }

        // 2. Intentar buscar mediante la API de Moodle si no se encontró en DB
        try {
            $groups = $this->call('core_group_get_course_groups', ['courseid' => (int)$courseId]);
            if (is_array($groups)) {
                foreach ($groups as $group) {
                    if (isset($group['name']) && $group['name'] === $groupName) {
                        return [
                            [
                                'id' => (int)$group['id'],
                                'courseid' => (int)$courseId,
                                'name' => $groupName
                            ]
                        ];
                    }
                }
            }
        } catch (Exception $e) {
            // Silencioso, continuamos
        }

        // 3. Crear el grupo si no existía
        try {
            $params = [
                'groups' => [
                    [
                        'courseid' => $courseId,
                        'name' => $groupName,
                        'description' => $description
                    ]
                ]
            ];
            return $this->call('core_group_create_groups', $params);
        } catch (Exception $e) {
            // 4. Si da error de "ya existe", intentar buscar una última vez en la base de datos o por API (por si acaso)
            if (strpos($e->getMessage(), 'already exists') !== false || strpos($e->getMessage(), 'existe') !== false) {
                // Intentar por DB de nuevo
                if ($moodleDb->isConnected()) {
                    try {
                        $mpdo = $moodleDb->getPDO();
                        $prefix = defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
                        $stmt = $mpdo->prepare("SELECT id FROM {$prefix}groups WHERE courseid = ? AND name = ? LIMIT 1");
                        $stmt->execute([(int)$courseId, $groupName]);
                        $row = $stmt->fetch();
                        if ($row) {
                            return [
                                [
                                    'id' => (int)$row['id'],
                                    'courseid' => (int)$courseId,
                                    'name' => $groupName
                                ]
                            ];
                        }
                    } catch (Exception $dbEx) {
                    }
                }
                
                // O intentar por API de nuevo
                try {
                    $groups = $this->call('core_group_get_course_groups', ['courseid' => (int)$courseId]);
                    if (is_array($groups)) {
                        foreach ($groups as $group) {
                            if (isset($group['name']) && $group['name'] === $groupName) {
                                return [
                                    [
                                        'id' => (int)$group['id'],
                                        'courseid' => (int)$courseId,
                                        'name' => $groupName
                                    ]
                                ];
                            }
                        }
                    }
                } catch (Exception $apiEx) {
                }
            }
            // Si todo falló, relanzar la excepción original
            throw $e;
        }
    }

    /**
     * Verificar si un grupo existe en Moodle por su ID
     */
    public function groupExists($groupId) {
        // 1. Intentar por DB
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = defined('MOODLE_DB_PREFIX') ? MOODLE_DB_PREFIX : 'avefp_';
                $stmt = $mpdo->prepare("SELECT id FROM {$prefix}groups WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$groupId]);
                $row = $stmt->fetch();
                if ($row) {
                    return true;
                }
            } catch (Exception $e) {
                // Silencioso
            }
        }

        // 2. Fallback a API
        try {
            $res = $this->call('core_group_get_groups', ['groupids' => [(int)$groupId]]);
            return is_array($res) && !empty($res);
        } catch (Exception $e) {
            return false;
        }
    }


    /**
     * Crear una categoría de curso en Moodle
     */
    public function createCategory($name, $parentId = 0, $description = '') {
        $params = [
            'categories' => [
                [
                    'name' => $name,
                    'parent' => $parentId,
                    'description' => $description
                ]
            ]
        ];
        return $this->call('core_course_create_categories', $params);
    }

    /**
     * Obtener o crear una categoría en Moodle por su nombre
     */
    public function getOrCreateCategory($name, $parentId = 0) {
        try {
            // Buscar si ya existe la categoría por nombre
            $categories = $this->call('core_course_get_categories', [
                'criteria' => [
                    ['key' => 'name', 'value' => $name]
                ]
            ]);
            if (is_array($categories) && !empty($categories)) {
                // Devolver el ID de la primera coincidencia
                return (int)$categories[0]['id'];
            }
        } catch (Exception $e) {
            // Si la búsqueda da error o no está habilitada, procedemos a crearla
        }
        
        // Si no existe, crear la categoría
        $result = $this->createCategory($name, $parentId);
        if (isset($result[0]['id'])) {
            return (int)$result[0]['id'];
        }
        
        throw new Exception("No se pudo obtener ni crear la categoría '$name' en Moodle.");
    }

    /**
     * Crear un curso nuevo en Moodle
     */
    public function createCourse($fullname, $shortname, $categoryId = 1, $summary = '') {
        // 1. Intentar crear a través de MoodleDB directo si está disponible
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                
                // Comprobar si ya existe por shortname
                $stmtCheck = $mpdo->prepare("SELECT id FROM {$prefix}course WHERE shortname = ? LIMIT 1");
                $stmtCheck->execute([$shortname]);
                $existing = $stmtCheck->fetch();
                if ($existing) {
                    return [['id' => (int)$existing['id']]];
                }
                
                // Resolver categoría válida en Moodle
                $catId = (int)$categoryId;
                try {
                    $stmtCat = $mpdo->query("SELECT id FROM {$prefix}course_categories ORDER BY id ASC LIMIT 1");
                    $catRow = $stmtCat ? $stmtCat->fetch() : null;
                    if ($catRow && !empty($catRow['id'])) {
                        $catId = (int)$catRow['id'];
                    }
                } catch (Exception $ce) {}
                
                $now = time();
                $stmtIns = $mpdo->prepare("
                    INSERT INTO {$prefix}course (
                        category, sortorder, fullname, shortname, idnumber, summary, summaryformat, 
                        format, showgrades, newsitems, startdate, enddate, 
                        marker, maxbytes, legacyfiles, showreports, 
                        visible, visibleold, groupmode, groupmodeforce, defaultgroupingid, 
                        lang, calendartype, theme, timecreated, timemodified, requested, enablecompletion, completionnotify
                    ) VALUES (
                        ?, 0, ?, ?, '', ?, 1, 
                        'topics', 1, 5, ?, 0, 
                        0, 0, 0, 0, 
                        1, 1, 0, 0, 0, 
                        '', '', '', ?, ?, 0, 1, 0
                    )
                ");
                $stmtIns->execute([$catId, $fullname, $shortname, (string)$summary, $now, $now, $now]);
                $newCourseId = (int)$mpdo->lastInsertId();
                
                if ($newCourseId > 0) {
                    // Crear contexto del curso (contextlevel 50)
                    try {
                        $stmtCtx = $mpdo->prepare("INSERT INTO {$prefix}context (contextlevel, instanceid, depth, path) VALUES (50, ?, 2, ?)");
                        $stmtCtx->execute([$newCourseId, '/1']);
                        $ctxId = (int)$mpdo->lastInsertId();
                        if ($ctxId > 0) {
                            $path = "/1/" . $ctxId;
                            $stmtCtxUpd = $mpdo->prepare("UPDATE {$prefix}context SET path = ? WHERE id = ?");
                            $stmtCtxUpd->execute([$path, $ctxId]);
                        }
                    } catch (Exception $ctxEx) {}
                    
                    // Crear sección 0 básica
                    try {
                        $stmtSec = $mpdo->prepare("INSERT INTO {$prefix}course_sections (course, section, summary, summaryformat, sequence) VALUES (?, 0, '', 1, '')");
                        $stmtSec->execute([$newCourseId]);
                    } catch (Exception $secEx) {}

                    // Crear método de matriculación manual (enrol = manual)
                    try {
                        $stmtEnrol = $mpdo->prepare("INSERT INTO {$prefix}enrol (enrol, status, courseid, sortorder, expirythreshold, roleid, timecreated, timemodified) VALUES ('manual', 0, ?, 0, 0, 5, ?, ?)");
                        $stmtEnrol->execute([$newCourseId, $now, $now]);
                    } catch (Exception $enrolEx) {}
                    
                    return [['id' => $newCourseId]];
                }
            } catch (Exception $e) {
                // Fallback a API REST si falla la DB
            }
        }

        // 2. Intentar vía API REST de Moodle
        $params = [
            'courses' => [
                [
                    'fullname' => $fullname,
                    'shortname' => $shortname,
                    'categoryid' => (int)$categoryId,
                    'summary' => $summary,
                    'format' => 'topics'
                ]
            ]
        ];

        try {
            return $this->call('core_course_create_courses', $params);
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'core_course_create_courses') !== false || strpos($e->getMessage(), 'Access to the function') !== false) {
                throw new Exception("El token de la API REST de Moodle no tiene autorizada la función 'core_course_create_courses'. Solución: En Moodle, accede como Administrador a Administración del sitio > Servidores > Servicios externos > Servicios externos, edita tu Servicio y en 'Funciones' añade 'core_course_create_courses'. O configura el acceso a la Base de Datos MoodleDB en el archivo de configuración.");
            }
            throw $e;
        }
    }
    
    /**
     * Matricular usuario en un curso (manual enrol)
     */
    public function enrolUser($userId, $courseId, $roleId = 5, $status = 0) { // 5 suele ser student
        // 1. Intentar por API REST de Moodle para disparar eventos y limpiar cachés internas de Moodle
        $apiSuccess = false;
        try {
            $params = [
                'enrolments' => [
                    [
                        'roleid' => (int)$roleId,
                        'userid' => (int)$userId,
                        'courseid' => (int)$courseId,
                        'suspend' => (int)$status
                    ]
                ]
            ];
            $this->call('enrol_manual_enrol_users', $params);
            $apiSuccess = true;
        } catch (Exception $apiEx) {
            // Continuamos con base de datos directa
        }

        // 2. Asegurar en base de datos directa que la matrícula y el rol existen correctamente
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                $now = time();
                
                // Buscar o crear el ID del método de matriculación manual para este curso
                $stmtEnrol = $mpdo->prepare("SELECT id FROM {$prefix}enrol WHERE courseid = ? AND enrol = 'manual' LIMIT 1");
                $stmtEnrol->execute([(int)$courseId]);
                $enrolRow = $stmtEnrol->fetch();
                
                if (!$enrolRow) {
                    $stmtNewEnrol = $mpdo->prepare("INSERT INTO {$prefix}enrol (enrol, status, courseid, sortorder, expirythreshold, roleid, timecreated, timemodified) VALUES ('manual', 0, ?, 0, 0, 5, ?, ?)");
                    $stmtNewEnrol->execute([(int)$courseId, $now, $now]);
                    $enrolId = (int)$mpdo->lastInsertId();
                } else {
                    $enrolId = (int)$enrolRow['id'];
                }
                
                if ($enrolId > 0) {
                    // Comprobar si ya está matriculado para evitar duplicados
                    $stmtCheck = $mpdo->prepare("SELECT id, status FROM {$prefix}user_enrolments WHERE userid = ? AND enrolid = ?");
                    $stmtCheck->execute([(int)$userId, $enrolId]);
                    $existingEnrol = $stmtCheck->fetch();
                    
                    if (!$existingEnrol) {
                        // Insertar la matriculación
                        $stmtEnrolUser = $mpdo->prepare("
                            INSERT INTO {$prefix}user_enrolments (status, enrolid, userid, timestart, timeend, modifierid, timecreated, timemodified)
                            VALUES (?, ?, ?, ?, 0, 2, ?, ?)
                        ");
                        $stmtEnrolUser->execute([$status, $enrolId, (int)$userId, $now, $now, $now]);
                    } else {
                        // Si ya existe, actualizar el estado (activo o suspendido) si difiere
                        if ((int)$existingEnrol['status'] !== $status) {
                            $stmtUpdateStatus = $mpdo->prepare("UPDATE {$prefix}user_enrolments SET status = ?, timemodified = ? WHERE id = ?");
                            $stmtUpdateStatus->execute([$status, $now, (int)$existingEnrol['id']]);
                        }
                    }
                    
                    // Asignar rol en el contexto del curso (contextlevel = 50)
                    $stmtContext = $mpdo->prepare("SELECT id FROM {$prefix}context WHERE contextlevel = 50 AND instanceid = ? LIMIT 1");
                    $stmtContext->execute([(int)$courseId]);
                    $contextRow = $stmtContext->fetch();
                    
                    if (!$contextRow) {
                        $stmtNewCtx = $mpdo->prepare("INSERT INTO {$prefix}context (contextlevel, instanceid, depth, path) VALUES (50, ?, 2, ?)");
                        $stmtNewCtx->execute([(int)$courseId, '/1']);
                        $contextId = (int)$mpdo->lastInsertId();
                        if ($contextId > 0) {
                            $mpdo->prepare("UPDATE {$prefix}context SET path = ? WHERE id = ?")->execute(["/1/{$contextId}", $contextId]);
                        }
                    } else {
                        $contextId = (int)$contextRow['id'];
                    }
                    
                    if ($contextId > 0) {
                        $stmtRoleCheck = $mpdo->prepare("SELECT id FROM {$prefix}role_assignments WHERE roleid = ? AND userid = ? AND contextid = ?");
                        $stmtRoleCheck->execute([(int)$roleId, (int)$userId, $contextId]);
                        if (!$stmtRoleCheck->fetch()) {
                            $stmtAssign = $mpdo->prepare("
                                INSERT INTO {$prefix}role_assignments (roleid, contextid, userid, timemodified, modifierid, component, itemid, sortorder)
                                VALUES (?, ?, ?, ?, 2, '', 0, 0)
                            ");
                            $stmtAssign->execute([(int)$roleId, $contextId, (int)$userId, $now]);
                        }
                    }
                    return ['status' => true];
                }
            } catch (Exception $dbEx) {
                if ($apiSuccess) return ['status' => true];
            }
        }

        if ($apiSuccess) {
            return ['status' => true];
        }

        // 3. Fallback a la API de Moodle
        $params = [
            'enrolments' => [
                [
                    'roleid' => (int)$roleId,
                    'userid' => (int)$userId,
                    'courseid' => (int)$courseId,
                    'suspend' => (int)$status
                ]
            ]
        ];
        return $this->call('enrol_manual_enrol_users', $params);
    }

    /**
     * Suspende la matrícula de un usuario en un curso de Moodle (sin desmatricular ni borrar calificaciones/logs).
     * Actualiza TODOS los métodos de matriculación activos (manual, self, etc.) en ese curso para que
     * Moodle Analytics ("Estudiantes en riesgo / sin acceso reciente") deje de emitir avisos de grupos finalizados.
     * Devuelve: 'suspended' si se suspendió ahora, 'already_suspended' si ya estaba suspendido, 'not_enrolled' si no estaba matriculado.
     */
    public function suspendUserInCourse($userId, $courseId, $timeend = null) {
        $userId = (int)$userId;
        $courseId = (int)$courseId;
        if ($userId <= 0 || $courseId <= 0) {
            return 'not_enrolled';
        }

        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        $now = time();

        if ($moodleDb->isConnected()) {
            $mpdo = $moodleDb->getPDO();
            $prefix = $moodleDb->getTablePrefix();

            $stmtCheck = $mpdo->prepare("
                SELECT ue.id, ue.status, ue.timeend, e.enrol
                FROM {$prefix}user_enrolments ue
                JOIN {$prefix}enrol e ON ue.enrolid = e.id
                WHERE e.courseid = ? AND ue.userid = ?
            ");
            $stmtCheck->execute([$courseId, $userId]);
            $rows = $stmtCheck->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                return 'not_enrolled';
            }

            $anyActive = false;
            foreach ($rows as $r) {
                if ((int)$r['status'] === 0) {
                    $anyActive = true;
                    break;
                }
            }

            if (!$anyActive) {
                return 'already_suspended';
            }

            // 1. Intentar por API REST para disparar eventos/cachés de Moodle si es matrícula manual
            try {
                $enrolPayload = [
                    'roleid' => 5,
                    'userid' => $userId,
                    'courseid' => $courseId,
                    'suspend' => 1
                ];
                if ($timeend !== null && (int)$timeend > 0) {
                    $enrolPayload['timeend'] = (int)$timeend;
                }
                $this->call('enrol_manual_enrol_users', ['enrolments' => [$enrolPayload]]);
            } catch (Exception $apiEx) {
                // Continuar con BD directa
            }

            // 2. Garantizar en BD directa que TODAS las matrículas del usuario en ese curso quedan suspendidas (status = 1)
            if ($timeend !== null && (int)$timeend > 0) {
                $stmtUpd = $mpdo->prepare("
                    UPDATE {$prefix}user_enrolments ue
                    JOIN {$prefix}enrol e ON ue.enrolid = e.id
                    SET ue.status = 1,
                        ue.timeend = CASE WHEN ue.timeend = 0 OR ue.timeend > ? THEN ? ELSE ue.timeend END,
                        ue.timemodified = ?
                    WHERE e.courseid = ? AND ue.userid = ? AND ue.status = 0
                ");
                $stmtUpd->execute([(int)$timeend, (int)$timeend, $now, $courseId, $userId]);
            } else {
                $stmtUpd = $mpdo->prepare("
                    UPDATE {$prefix}user_enrolments ue
                    JOIN {$prefix}enrol e ON ue.enrolid = e.id
                    SET ue.status = 1, ue.timemodified = ?
                    WHERE e.courseid = ? AND ue.userid = ? AND ue.status = 0
                ");
                $stmtUpd->execute([$now, $courseId, $userId]);
            }

            return 'suspended';
        }

        // Fallback solo API si no hay conexión directa a BD Moodle
        $enrolPayload = [
            'roleid' => 5,
            'userid' => $userId,
            'courseid' => $courseId,
            'suspend' => 1
        ];
        if ($timeend !== null && (int)$timeend > 0) {
            $enrolPayload['timeend'] = (int)$timeend;
        }
        $this->call('enrol_manual_enrol_users', ['enrolments' => [$enrolPayload]]);
        return 'suspended';
    }
    
    /**
     * Añadir usuario a un grupo
     */
    public function addUserToGroup($groupId, $userId) {
        $apiSuccess = false;
        try {
            $params = [
                'members' => [
                    [
                        'groupid' => (int)$groupId,
                        'userid' => (int)$userId
                    ]
                ]
            ];
            $this->call('core_group_add_group_members', $params);
            $apiSuccess = true;
        } catch (Exception $apiEx) {}

        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                $now = time();
                $stmtCheck = $mpdo->prepare("SELECT id FROM {$prefix}groups_members WHERE groupid = ? AND userid = ? LIMIT 1");
                $stmtCheck->execute([(int)$groupId, (int)$userId]);
                if (!$stmtCheck->fetch()) {
                    $stmtIns = $mpdo->prepare("INSERT INTO {$prefix}groups_members (groupid, userid, timeadded, component, itemid) VALUES (?, ?, ?, '', 0)");
                    $stmtIns->execute([(int)$groupId, (int)$userId, $now]);
                }
                return true;
            } catch (Exception $e) {
                if ($apiSuccess) return true;
            }
        }

        if ($apiSuccess) return true;

        $params = [
            'members' => [
                [
                    'groupid' => $groupId,
                    'userid' => $userId
                ]
            ]
        ];
        return $this->call('core_group_add_group_members', $params);
    }



    /**
     * Crear, matricular y asignar grupo a un estudiante
     */
    public function provisionStudent($courseId, $groupId, $userData, $status = 0) {
        $moodleUserId = null;
        $email = strtolower(trim($userData['email'] ?? ''));
        $username = strtolower(trim($userData['username'] ?? ''));

        // 1. Buscar si ya existe en Moodle estrictamente por username/DNI primero, y por email solo si no es otra persona
        $fname = !empty($userData['firstname']) ? $userData['firstname'] : '';
        $lname = !empty($userData['lastname']) ? $userData['lastname'] : '';
        $dni = !empty($userData['dni']) ? $userData['dni'] : '';
        $cleanDni = strtolower(trim(str_replace([' ', '-', '.'], '', $dni)));

        // Primero buscar por username o DNI (identificador único de la persona)
        $foundUser = $this->findUserByAny('', $username, $cleanDni, '');
        if (!$foundUser && $email !== '') {
            $candEmailUser = $this->findUserByAny($email, '', '', '');
            if (!empty($candEmailUser['id'])) {
                $candUser = strtolower(trim((string)($candEmailUser['username'] ?? '')));
                $candFull = mb_strtolower(trim(($candEmailUser['firstname'] ?? '') . ' ' . ($candEmailUser['lastname'] ?? '')), 'UTF-8');
                $reqFull  = mb_strtolower(trim($fname . ' ' . $lname), 'UTF-8');
                // Solo aceptar coincidencia por email si coincide el nombre o si no hay conflicto con otro DNI distinto
                if ($candFull === $reqFull || ($cleanDni === '' && $username === '') || $candUser === $cleanDni || $candUser === $username) {
                    $foundUser = $candEmailUser;
                }
            }
        }

        if (!empty($foundUser) && isset($foundUser['id'])) {
            $moodleUserId = (int)$foundUser['id'];
        }

        // 2. Si no existe en Moodle, crearlo
        if (!$moodleUserId) {
            $pass = self::ensureStrongPassword($userData['password'] ?? '', $dni ?: $username);
            $uFname = !empty($fname) ? $fname : 'Alumno';
            $uLname = !empty($lname) ? $lname : 'Sin apellidos';
            $uEmail = !empty($email) ? $email : ($username . '@aula.local');

            $newUsers = $this->createUser($username, $pass, $uFname, $uLname, $uEmail);
            if (!empty($newUsers) && isset($newUsers[0]['id'])) {
                $moodleUserId = (int)$newUsers[0]['id'];
            }
        }

        // 3. Matricular en el curso con rol de estudiante (roleid = 5)
        if ($moodleUserId && $courseId) {
            $this->enrolUser($moodleUserId, (int)$courseId, 5, $status);

            // 4. Asignar a grupo
            if ($groupId) {
                $this->addUserToGroup((int)$groupId, $moodleUserId);
            }
        }

        return $moodleUserId;
    }

    /**
     * Obtener el progreso de los usuarios en un curso
     */
    public function getCourseUserProgress($courseId) {
        $params = [
            'courseids' => [$courseId]
        ];
        return $this->call('core_completion_get_course_completion_status', ['courseid' => $courseId, 'userid' => 0]);
    }

    /**
     * Obtener usuarios matriculados con su último acceso y progreso
     */
    public function getEnrolledUsers($courseId) {
        // 1. Intentar por base de datos primero (evita bloqueos de token)
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                $sql = "SELECT DISTINCT u.id, u.username, u.firstname, u.lastname, u.email, u.phone1, u.phone2, u.firstaccess, u.lastaccess, u.lastlogin
                        FROM {$prefix}user u
                        JOIN {$prefix}user_enrolments ue ON ue.userid = u.id
                        JOIN {$prefix}enrol e ON e.id = ue.enrolid
                        WHERE e.courseid = ? AND u.deleted = 0";
                $stmt = $mpdo->prepare($sql);
                $stmt->execute([(int)$courseId]);
                $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($users)) {
                    return $users;
                }
            } catch (Exception $e) {
                // Fallback a API REST
            }
        }

        $params = [
            'courseid' => (int)$courseId,
        ];
        return $this->call('core_enrol_get_enrolled_users', $params);
    }

    /**
     * Obtener los cursos en los que un usuario está matriculado
     */
    public function getUserCourses($userId) {
        return $this->call('core_enrol_get_users_courses', ['userid' => (int)$userId]);
    }

    /**
     * Actualizar metadatos de un curso (ej. visibilidad, nombre)
     */
    public function updateCourse($courseId, $data) {
        $course = ['id' => $courseId];
        if (isset($data['fullname'])) $course['fullname'] = $data['fullname'];
        if (isset($data['shortname'])) $course['shortname'] = $data['shortname'];
        if (isset($data['visible'])) $course['visible'] = (int)$data['visible'];
        
        $params = ['courses' => [$course]];
        return $this->call('core_course_update_courses', $params);
    }

    /**
     * Eliminar un curso de Moodle
     */
    public function deleteCourse($courseId) {
        $params = ['courseids' => [(int)$courseId]];
        return $this->call('core_course_delete_courses', $params);
    }

    /**
     * Desmatricular usuario de un curso (manual unenrol)
     */
    public function unenrolUser($userId, $courseId) {
        // 1. Intentar por base de datos primero (para evitar el bloqueo de permisos del token)
        require_once __DIR__ . '/moodle_db.php';
        $moodleDb = new MoodleDB();
        if ($moodleDb->isConnected()) {
            try {
                $mpdo = $moodleDb->getPDO();
                $prefix = $moodleDb->getTablePrefix();
                
                // Borrar todas las matrículas del usuario en este curso
                $stmtUnenrol = $mpdo->prepare("
                    DELETE ue FROM {$prefix}user_enrolments ue
                    JOIN {$prefix}enrol e ON ue.enrolid = e.id
                    WHERE ue.userid = ? AND e.courseid = ?
                ");
                $stmtUnenrol->execute([(int)$userId, (int)$courseId]);

                // Borrar asignaciones de roles en el contexto de este curso (contextlevel = 50)
                $stmtCtx = $mpdo->prepare("SELECT id FROM {$prefix}context WHERE contextlevel = 50 AND instanceid = ? LIMIT 1");
                $stmtCtx->execute([(int)$courseId]);
                $ctx = $stmtCtx->fetch();
                if ($ctx && !empty($ctx['id'])) {
                    $mpdo->prepare("DELETE FROM {$prefix}role_assignments WHERE userid = ? AND contextid = ?")->execute([(int)$userId, (int)$ctx['id']]);
                }

                // Borrar pertenencia a grupos de este curso
                $mpdo->prepare("
                    DELETE gm FROM {$prefix}groups_members gm
                    JOIN {$prefix}groups g ON gm.groupid = g.id
                    WHERE gm.userid = ? AND g.courseid = ?
                ")->execute([(int)$userId, (int)$courseId]);

                return ['status' => true];
            } catch (Exception $dbEx) {
                // Si falla por base de datos, dejamos que pase al fallback de la API
            }
        }

        // 2. Fallback a la API de Moodle
        $params = [
            'enrolments' => [
                [
                    'userid' => (int)$userId,
                    'courseid' => (int)$courseId
                ]
            ]
        ];
        return $this->call('enrol_manual_unenrol_users', $params);
    }
}
?>
