<?php
// includes/env_loader.php - Cargador ligero de variables .env (ISO/IEC 27001:2022 - A.5.17)
// Busca primero un nivel por encima de la raíz web (fuera de httpdocs) y luego en la raíz del proyecto.

if (!function_exists('efp_load_env')) {
    function efp_load_env(): void {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;

        $candidates = [
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env', // fuera de httpdocs (recomendado Plesk)
            dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env',    // raíz del proyecto (protegido por .htaccess)
        ];

        foreach ($candidates as $envFile) {
            if (!is_file($envFile) || !is_readable($envFile)) {
                continue;
            }
            $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!$lines) continue;

            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || $trimmed[0] === '#') continue;
                $eqPos = strpos($trimmed, '=');
                if ($eqPos === false) continue;

                $key = trim(substr($trimmed, 0, $eqPos));
                $val = trim(substr($trimmed, $eqPos + 1));

                if ($key === '') continue;
                // Quitar comillas envolventes simples o dobles
                if (strlen($val) >= 2) {
                    $first = $val[0];
                    $last = $val[strlen($val) - 1];
                    if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                        $val = substr($val, 1, -1);
                    }
                }

                if (getenv($key) === false) {
                    putenv("$key=$val");
                }
                if (!isset($_ENV[$key])) {
                    $_ENV[$key] = $val;
                }
            }
            break; // Cargar solo el primer .env encontrado (prioridad al externo a httpdocs)
        }
    }
}

if (!function_exists('efp_env')) {
    function efp_env(string $key, $default = null) {
        efp_load_env();
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return $_ENV[$key];
        }
        $v = getenv($key);
        if ($v !== false && $v !== '') {
            return $v;
        }
        return $default;
    }
}
