<?php
// includes/TotpHelper.php - Autenticación en dos pasos (TOTP RFC 6238 - Google Authenticator / Authy)
// Sin dependencias externas, compatible con PHP 7.4 y 8.x

class TotpHelper {
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * Asegura de forma idempotente las columnas de 2FA y control de sesiones en la tabla usuarios.
     */
    public static function ensureSecurityColumns(PDO $pdo): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;

        $alters = [
            "ALTER TABLE usuarios ADD COLUMN totp_secret VARCHAR(64) NULL DEFAULT NULL",
            "ALTER TABLE usuarios ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0",
            "ALTER TABLE usuarios ADD COLUMN totp_recovery_codes TEXT NULL DEFAULT NULL",
            "ALTER TABLE usuarios ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1"
        ];
        foreach ($alters as $sql) {
            try {
                $pdo->exec($sql);
            } catch (PDOException $e) {
                // La columna ya existe — ignorar
            }
        }
    }

    /**
     * Genera un secreto Base32 criptográficamente seguro (160 bits = 32 caracteres Base32).
     */
    public static function generateSecret(int $bytesLength = 20): string {
        $bytes = random_bytes($bytesLength);
        return self::base32Encode($bytes);
    }

    /**
     * Codifica bytes binarios a Base32 (RFC 4648 sin padding).
     */
    public static function base32Encode(string $data): string {
        $binary = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $binary .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
        }
        $result = '';
        $chunks = str_split($binary, 5);
        foreach ($chunks as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $result .= self::BASE32_ALPHABET[bindec($chunk)];
        }
        return $result;
    }

    /**
     * Decodifica una cadena Base32 a bytes binarios.
     */
    public static function base32Decode(string $secret): string {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret));
        if ($secret === '') return '';

        $binary = '';
        $len = strlen($secret);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $secret[$i]);
            if ($pos === false) continue;
            $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        $byteChunks = str_split($binary, 8);
        foreach ($byteChunks as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }
        return $bytes;
    }

    /**
     * Calcula el código TOTP de 6 dígitos para un timeSlice dado (30s por defecto).
     */
    public static function getCode(string $secret, ?int $timeSlice = null): string {
        if ($timeSlice === null) {
            $timeSlice = (int)floor(time() / 30);
        }
        $secretKey = self::base32Decode($secret);
        if ($secretKey === '') return '';

        // Contador de 64 bits big-endian
        $time = pack('N*', 0) . pack('N*', $timeSlice);
        $hmac = hash_hmac('sha1', $time, $secretKey, true);
        $offset = ord(substr($hmac, -1)) & 0x0F;
        $hashPart = substr($hmac, $offset, 4);
        $value = unpack('N', $hashPart)[1] & 0x7FFFFFFF;
        $modulo = 1000000;
        return str_pad((string)($value % $modulo), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Verifica un código TOTP de 6 dígitos permitiendo un margen de ±$discrepancy ventanas de 30s.
     */
    public static function verifyCode(string $secret, string $code, int $discrepancy = 1): bool {
        $cleanCode = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{6}$/', $cleanCode)) {
            return false;
        }
        $currentSlice = (int)floor(time() / 30);
        for ($i = -$discrepancy; $i <= $discrepancy; $i++) {
            $calc = self::getCode($secret, $currentSlice + $i);
            if ($calc !== '' && hash_equals($calc, $cleanCode)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Genera la URI estándar otpauth:// para Google Authenticator / Authy.
     */
    public static function getOtpAuthUri(string $issuer, string $accountName, string $secret): string {
        $label = rawurlencode($issuer . ':' . $accountName);
        return 'otpauth://totp/' . $label
            . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }

    /**
     * Devuelve la URL de imagen QR (compatible con la CSP actual de config.php).
     */
    public static function getQrUrl(string $otpAuthUri, int $size = 210): string {
        return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size . '&ecc=M&data=' . rawurlencode($otpAuthUri);
    }

    /**
     * Genera N códigos de recuperación de un solo uso (formato XXXX-XXXX) y sus hashes bcrypt.
     * @return array ['plain' => string[], 'hashes_json' => string]
     */
    public static function generateRecoveryCodes(int $count = 8): array {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $maxIdx = strlen($alphabet) - 1;
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < $count; $i++) {
            $part1 = '';
            $part2 = '';
            for ($j = 0; $j < 4; $j++) {
                $part1 .= $alphabet[random_int(0, $maxIdx)];
                $part2 .= $alphabet[random_int(0, $maxIdx)];
            }
            $code = $part1 . '-' . $part2;
            $plain[] = $code;
            $hashes[] = password_hash($code, PASSWORD_BCRYPT);
        }
        return [
            'plain' => $plain,
            'hashes_json' => json_encode($hashes)
        ];
    }

    /**
     * Comprueba y consume un código de recuperación de un solo uso.
     * @return array ['valid' => bool, 'remaining_json' => string]
     */
    public static function verifyAndConsumeRecoveryCode(string $inputCode, ?string $hashesJson): array {
        if (empty($hashesJson)) {
            return ['valid' => false, 'remaining_json' => '[]'];
        }
        $hashes = json_decode($hashesJson, true);
        if (!is_array($hashes)) {
            return ['valid' => false, 'remaining_json' => '[]'];
        }
        $normalized = strtoupper(trim($inputCode));
        if (strlen($normalized) === 8 && strpos($normalized, '-') === false) {
            $normalized = substr($normalized, 0, 4) . '-' . substr($normalized, 4, 4);
        }
        foreach ($hashes as $idx => $hash) {
            if (is_string($hash) && password_verify($normalized, $hash)) {
                unset($hashes[$idx]);
                return [
                    'valid' => true,
                    'remaining_json' => json_encode(array_values($hashes))
                ];
            }
        }
        return ['valid' => false, 'remaining_json' => $hashesJson];
    }
}
