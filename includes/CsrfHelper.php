<?php
// includes/CsrfHelper.php - Protección CSRF centralizada (ISO/IEC 27001:2022 - A.8.28)

class CsrfHelper {
    public static function token(): string {
        if (empty($_SESSION['csrf_token'])) {
            try {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            } catch (Throwable $e) {
                $_SESSION['csrf_token'] = bin2hex(openssl_random_pseudo_bytes(32));
            }
        }
        return (string)$_SESSION['csrf_token'];
    }

    public static function field(): string {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * Extrae el token CSRF enviado en POST, cabecera HTTP_X_CSRF_TOKEN o cuerpo JSON.
     */
    public static function extractProvidedToken(): string {
        if (!empty($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            return trim($_POST['csrf_token']);
        }
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            return trim($_SERVER['HTTP_X_CSRF_TOKEN']);
        }
        $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($contentType, 'application/json') !== false) {
            $raw = @file_get_contents('php://input');
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && !empty($decoded['csrf_token']) && is_string($decoded['csrf_token'])) {
                    return trim($decoded['csrf_token']);
                }
            }
        }
        return '';
    }

    /**
     * Comprueba si Origin o Referer pertenecen estrictamente al mismo host (defensa en profundidad).
     */
    public static function isSameOrigin(): bool {
        $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($host === '') return false;

        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '') {
            $oHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
            return ($oHost === $host);
        }

        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($referer !== '') {
            $rHost = strtolower((string)parse_url($referer, PHP_URL_HOST));
            return ($rHost === $host);
        }

        return false;
    }

    /**
     * Valida peticiones de cambio de estado (POST/PUT/DELETE/PATCH) en sesiones autenticadas.
     * - Si se envía un token CSRF, DEBE coincidir exactamente con $_SESSION['csrf_token'].
     * - Si no se envía token (p. ej. un formulario legacy sin JS), exige estrictamente Same-Origin
     *   (Origin o Referer idéntico al HTTP_HOST), bloqueando cualquier ataque CSRF externo.
     */
    public static function enforce(?PDO $pdo = null): void {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            return;
        }
        if (empty($_SESSION['user_id'])) {
            return;
        }

        $sessionToken  = (string)($_SESSION['csrf_token'] ?? '');
        $providedToken = self::extractProvidedToken();

        if ($providedToken !== '') {
            if ($sessionToken !== '' && hash_equals($sessionToken, $providedToken)) {
                return; // Token CSRF válido
            }
            self::reject($pdo, 'Token CSRF inválido');
        }

        // Si no llegó token explícito, verificar estrictamente Same-Origin
        if (self::isSameOrigin()) {
            return;
        }

        self::reject($pdo, 'Petición POST bloqueada por política CSRF/Same-Origin');
    }

    private static function reject(?PDO $pdo, string $reason): void {
        if ($pdo && function_exists('audit_log')) {
            try {
                audit_log($pdo, 'CSRF_BLOQUEADO', 'seguridad', null, null, [
                    'uri'    => $_SERVER['REQUEST_URI'] ?? '',
                    'reason' => $reason,
                    'origin' => $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '')
                ]);
            } catch (Throwable $e) {}
        }

        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        http_response_code(403);
        if (strpos($uri, 'api_') !== false || stripos($accept, 'application/json') !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Petición no autorizada: ' . $reason]);
            exit();
        }
        die("Error 403 — Petición no autorizada (" . htmlspecialchars($reason) . "). Refresca la página e inténtalo de nuevo.");
    }
}
