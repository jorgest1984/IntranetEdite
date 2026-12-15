<?php
// includes/DiplomasManager.php - Gestión de Envíos, Copias Digitales y Trazabilidad de Diplomas/Certificados

class DiplomasManager {
    const DIR_UPLOADS = __DIR__ . '/../uploads/diplomas_firmados/';

    /**
     * Asegura que la tabla y directorio de almacenamiento existen.
     */
    public static function ensureSetup($pdo) {
        static $setupDone = false;
        if ($setupDone) return;

        // Crear directorio de almacenamiento si no existe
        $uploadDir = self::DIR_UPLOADS;
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0777, true);
        }

        // Crear tabla envios_diplomas
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS envios_diplomas (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    matricula_id INT NULL,
                    alumno_id INT NOT NULL,
                    grupo_id INT NOT NULL,
                    accion_id INT NOT NULL,
                    usuario_id INT NULL,
                    tipo VARCHAR(50) NOT NULL DEFAULT 'diploma',
                    email VARCHAR(255) NOT NULL,
                    fecha_envio DATETIME NOT NULL,
                    estado VARCHAR(50) NOT NULL DEFAULT 'enviado',
                    codigo_verificacion VARCHAR(64) NOT NULL,
                    firma_digital VARCHAR(128) NOT NULL,
                    archivo_pdf VARCHAR(255) NULL,
                    ip_envio VARCHAR(45) NULL,
                    error_mensaje TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_alumno (alumno_id),
                    INDEX idx_matricula (matricula_id),
                    INDEX idx_grupo (grupo_id),
                    INDEX idx_accion (accion_id),
                    INDEX idx_fecha (fecha_envio),
                    INDEX idx_codigo (codigo_verificacion)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } catch (PDOException $e) {
            error_log("Error al crear tabla envios_diplomas: " . $e->getMessage());
        }

        $setupDone = true;
    }

    /**
     * Genera un Código Seguro de Verificación (CSV) único y formal.
     */
    public static function generarCodigoCSV($tipo = 'diploma') {
        $prefijo = ($tipo === 'diploma') ? 'DIP' : 'CER';
        $fecha = date('Ymd');
        $random = strtoupper(bin2hex(random_bytes(3)));
        $random2 = strtoupper(bin2hex(random_bytes(2)));
        return "EFP-{$prefijo}-{$fecha}-{$random}-{$random2}";
    }

    /**
     * Genera la huella criptográfica SHA-256 de autenticidad.
     */
    public static function generarFirmaHash($alumno_id, $grupo_id, $fecha_envio, $csv_code) {
        $secret = 'GRUPO_EFP_SELLO_SEGURIDAD_ISO27001';
        $payload = "{$alumno_id}|{$grupo_id}|{$fecha_envio}|{$csv_code}|{$secret}";
        return hash('sha256', $payload);
    }

    /**
     * Obtiene el último envío registrado para un alumno, grupo y tipo.
     */
    public static function getUltimoEnvio($pdo, $alumno_id, $grupo_id, $tipo = null) {
        self::ensureSetup($pdo);
        if ($tipo) {
            $stmt = $pdo->prepare("
                SELECT * FROM envios_diplomas 
                WHERE alumno_id = ? AND grupo_id = ? AND tipo = ? AND estado = 'enviado'
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([$alumno_id, $grupo_id, $tipo]);
        } else {
            $stmt = $pdo->prepare("
                SELECT * FROM envios_diplomas 
                WHERE alumno_id = ? AND grupo_id = ? AND estado = 'enviado'
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([$alumno_id, $grupo_id]);
        }
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Obtiene un envío por su ID primario.
     */
    public static function getEnvioById($pdo, $id) {
        self::ensureSetup($pdo);
        $stmt = $pdo->prepare("SELECT * FROM envios_diplomas WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Obtiene los envíos de un grupo organizados por alumno_id y tipo.
     */
    public static function getEnviosPorGrupo($pdo, $grupo_id) {
        self::ensureSetup($pdo);
        $stmt = $pdo->prepare("
            SELECT id, matricula_id, alumno_id, tipo, fecha_envio, estado, codigo_verificacion, archivo_pdf
            FROM envios_diplomas
            WHERE grupo_id = ? AND estado = 'enviado'
            ORDER BY id DESC
        ");
        $stmt->execute([$grupo_id]);
        
        $res = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $aid = (int)$row['alumno_id'];
            $tipo = $row['tipo'];
            if (!isset($res[$aid][$tipo])) {
                $res[$aid][$tipo] = $row;
            }
        }
        return $res;
    }

    /**
     * Evalúa de forma centralizada si un alumno es APTO para Diploma de Aprovechamiento
     * o NO APTO (solo Certificado de Asistencia).
     * Un alumno finalizado con nota media < 5 es siempre NO APTO.
     */
    public static function evaluarAptitud($row) {
        $estadoUpper = strtoupper(trim((string)($row['estado'] ?? ($row['matricula_estado'] ?? ''))));
        $moodleApt = strtoupper(trim((string)($row['moodle_aptitud'] ?? '')));

        // 1. Calcular nota media disponible (Moodle final -> media E2/E3 -> notas manuales)
        $media = null;
        if (isset($row['moodle_final_grade']) && is_numeric($row['moodle_final_grade'])) {
            $media = (float)$row['moodle_final_grade'];
        } else {
            $grades = [];
            if (isset($row['moodle_e2_grade']) && is_numeric($row['moodle_e2_grade'])) $grades[] = (float)$row['moodle_e2_grade'];
            if (isset($row['moodle_e3_grade']) && is_numeric($row['moodle_e3_grade'])) $grades[] = (float)$row['moodle_e3_grade'];
            if (!empty($grades)) {
                $media = round(array_sum($grades) / count($grades), 2);
            } elseif (isset($row['nota_media']) && is_numeric($row['nota_media'])) {
                $media = (float)$row['nota_media'];
            } else {
                $manGrades = [];
                if (isset($row['nota_intermedia']) && is_numeric($row['nota_intermedia'])) $manGrades[] = (float)$row['nota_intermedia'];
                if (isset($row['nota_final']) && is_numeric($row['nota_final'])) $manGrades[] = (float)$row['nota_final'];
                if (!empty($manGrades)) {
                    $media = round(array_sum($manGrades) / count($manGrades), 2);
                }
            }
        }

        // 2. Estados explícitamente no aptos
        if (strpos($estadoUpper, 'NO APTO') !== false || strpos($estadoUpper, 'BAJA') !== false || strpos($estadoUpper, 'ABANDONO') !== false || strpos($estadoUpper, 'SUSPENSO') !== false) {
            return ['apto' => false, 'media' => $media, 'motivo' => 'Estado de matrícula no apto'];
        }

        // 3. Si existe nota media numérica, prevalece estrictamente (>= 5.0)
        if ($media !== null) {
            if ($media < 5.0) {
                return ['apto' => false, 'media' => $media, 'motivo' => 'Nota media inferior a 5 (' . number_format($media, 2, ',', '.') . ')'];
            }
            if ($moodleApt === 'NO APTO') {
                return ['apto' => false, 'media' => $media, 'motivo' => 'Evaluación Moodle marcada como NO APTO'];
            }
            return ['apto' => true, 'media' => $media, 'motivo' => 'Superado con nota media >= 5'];
        }

        // 4. Sin nota media numérica: consultar moodle_aptitud o estado explícito APTO (nunca solo FINALIZADO)
        if ($moodleApt === 'APTO') {
            return ['apto' => true, 'media' => null, 'motivo' => 'APTO en Moodle'];
        }
        if ($moodleApt === 'NO APTO') {
            return ['apto' => false, 'media' => null, 'motivo' => 'NO APTO en Moodle'];
        }
        if (strpos($estadoUpper, 'APTO') !== false) {
            return ['apto' => true, 'media' => null, 'motivo' => 'Estado APTO'];
        }
        if (strtolower(trim((string)($row['diploma_tipo'] ?? ''))) === 'aprovechamiento') {
            return ['apto' => true, 'media' => null, 'motivo' => 'Diploma de aprovechamiento'];
        }

        return ['apto' => false, 'media' => null, 'motivo' => 'Sin superación acreditada'];
    }
}
