<?php
// includes/UploadHelper.php - Validación segura centralizada de subidas (ISO/IEC 27001:2022 - A.8.28)

class UploadHelper {
    public const DEFAULT_MAX_BYTES = 15728640; // 15 MB

    public const ALLOWED_DOCS = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'csv'  => ['text/csv', 'text/plain', 'application/vnd.ms-excel'],
        'xml'  => ['application/xml', 'text/xml', 'text/plain'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
    ];

    public const ALLOWED_IMAGES = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
    ];

    /**
     * Valida un elemento de $_FILES y devuelve ['ok' => bool, 'error' => string, 'ext' => string, 'mime' => string].
     */
    public static function validate(array $file, array $allowedMap = self::ALLOWED_DOCS, int $maxBytes = self::DEFAULT_MAX_BYTES): array {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Error al subir el archivo (código ' . (int)($file['error'] ?? -1) . ').'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Archivo subido no válido.'];
        }
        if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > $maxBytes) {
            $mb = round($maxBytes / 1048576, 1);
            return ['ok' => false, 'error' => "El archivo supera el tamaño máximo permitido ({$mb} MB) o está vacío."];
        }

        $origName = (string)($file['name'] ?? '');
        // Bloquear dobles extensiones peligrosas (ej. shell.php.pdf)
        if (preg_match('/\.(php|phtml|phar|cgi|pl|py|sh|exe|js|html|htm|svg)\./i', $origName)) {
            return ['ok' => false, 'error' => 'Nombre de archivo no permitido por seguridad.'];
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext === '' || !isset($allowedMap[$ext])) {
            return ['ok' => false, 'error' => "Extensión de archivo '.$ext' no permitida."];
        }

        $mime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string)@finfo_file($finfo, $file['tmp_name']);
                @finfo_close($finfo);
            }
        }

        if ($mime !== '' && !in_array($mime, $allowedMap[$ext], true)) {
            return ['ok' => false, 'error' => "El contenido real del archivo ($mime) no coincide con la extensión .$ext."];
        }

        return ['ok' => true, 'error' => '', 'ext' => $ext, 'mime' => $mime];
    }

    /**
     * Genera un nombre de archivo seguro y no predecible conservando la extensión validada.
     */
    public static function safeFilename(string $ext, string $prefix = 'doc'): string {
        $rand = bin2hex(random_bytes(8));
        $cleanPrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'doc';
        return $cleanPrefix . '_' . date('Ymd_His') . '_' . $rand . '.' . strtolower($ext);
    }
}
