<?php
// includes/empresa_helper.php
// Normalización y prevención global de empresas duplicadas (por CIF/NIF y por razón social normalizada)

if (!function_exists('normalize_empresa_cif')) {
    function normalize_empresa_cif(?string $cif): string {
        $c = strtoupper(trim((string)$cif));
        $c = preg_replace('/[^A-Z0-9]/', '', $c);
        return $c;
    }
}

if (!function_exists('extract_cif_and_clean_name')) {
    /**
     * Detecta si el nombre de empresa trae un CIF/NIF incrustado (ej. "GARDA S.A. (A50595305)" o "EMPRESA CIF B12345678"),
     * extrae el CIF si no se proporcionó aparte y devuelve el nombre limpio + CIF normalizado.
     */
    function extract_cif_and_clean_name(?string $nombre, ?string $cif = ''): array {
        $cleanName = trim(preg_replace('/\s+/', ' ', (string)$nombre));
        $normCif = normalize_empresa_cif($cif);

        // Patrón CIF/NIF/NIE español: letra+7dígitos+control, 8dígitos+letra, o XYZ+7dígitos+letra
        $idPattern = '(?:[A-HJNPQRSUVW]\d{7}[0-9A-J]|\d{8}[A-Z]|[XYZ]\d{7}[A-Z])';

        // 1. Buscar CIF entre paréntesis: "(CIF: A50595305)" o "(A50595305)"
        if (preg_match('/\(\s*(?:C\.?I\.?F\.?|N\.?I\.?F\.?)?\s*[:\-]?\s*(' . $idPattern . ')\s*\)/i', $cleanName, $m)) {
            if ($normCif === '') {
                $normCif = normalize_empresa_cif($m[1]);
            }
            $cleanName = trim(preg_replace('/\s*\(\s*(?:C\.?I\.?F\.?|N\.?I\.?F\.?)?\s*[:\-]?\s*' . preg_quote($m[1], '/') . '\s*\)\s*/i', ' ', $cleanName));
        }

        // 2. Buscar CIF precedido de "CIF" / "NIF" o suelto al final del nombre
        if (preg_match('/(?:^|[\s\.\-,;])(?:C\.?I\.?F\.?|N\.?I\.?F\.?)\s*[:\-]?\s*(' . $idPattern . ')(?:$|[\s\.\-,;])/i', $cleanName, $m)) {
            if ($normCif === '') {
                $normCif = normalize_empresa_cif($m[1]);
            }
            $cleanName = trim(preg_replace('/[\s\.\-,;]*(?:C\.?I\.?F\.?|N\.?I\.?F\.?)\s*[:\-]?\s*' . preg_quote($m[1], '/') . '\s*/i', ' ', $cleanName));
        } elseif (preg_match('/[\s\-\/,]+(' . $idPattern . ')\s*$/i', $cleanName, $m)) {
            if ($normCif === '') {
                $normCif = normalize_empresa_cif($m[1]);
            }
            $cleanName = trim(preg_replace('/[\s\-\/,]+' . preg_quote($m[1], '/') . '\s*$/i', '', $cleanName));
        }

        $cleanName = trim(preg_replace('/\s+/', ' ', $cleanName), " \t\n\r\0\x0B-,.");
        if ($cleanName === '' && $normCif !== '') {
            $cleanName = trim((string)$nombre);
        }

        return [
            'nombre' => $cleanName,
            'cif'    => $normCif
        ];
    }
}

if (!function_exists('normalize_empresa_name')) {
    /**
     * Normaliza la razón social para detectar duplicados con diferencias de acentos, puntuación o forma jurídica (S.L., S.A., etc.).
     */
    function normalize_empresa_name(?string $nombre): string {
        $parsed = extract_cif_and_clean_name($nombre, '');
        $s = mb_strtolower($parsed['nombre'], 'UTF-8');
        $s = strtr($s, [
            'á'=>'a','à'=>'a','ä'=>'a','â'=>'a','é'=>'e','è'=>'e','ë'=>'e','ê'=>'e',
            'í'=>'i','ì'=>'i','ï'=>'i','î'=>'i','ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o',
            'ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u','ñ'=>'n','ç'=>'c'
        ]);
        // Quitar puntuación
        $s = preg_replace('/[^a-z0-9\s]/', ' ', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        // Quitar formas jurídicas comunes al final
        $s = preg_replace('/\b(sociedad limitada unipersonal|sociedad limitada profesional|sociedad limitada|sociedad anonima unipersonal|sociedad anonima|sociedad cooperativa|s\s*l\s*u|s\s*a\s*u|s\s*l\s*p|s\s*l\s*l|s\s*l|s\s*a|s\s*c|s\s*coop|slu|sau|slp|sll|sl|sa|sc|coop)\b\s*$/', '', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    }
}

if (!function_exists('find_existing_empresa')) {
    /**
     * Busca si ya existe una empresa por CIF normalizado o por razón social normalizada.
     * Devuelve la fila ['id', 'nombre', 'cif'] o null si no existe.
     */
    function find_existing_empresa(PDO $pdo, ?string $nombre, ?string $cif = '', int $excludeId = 0): ?array {
        $parsed = extract_cif_and_clean_name($nombre, $cif);
        $cleanName = $parsed['nombre'];
        $normCif = $parsed['cif'];

        // 1. Búsqueda por CIF normalizado (la más fiable)
        if ($normCif !== '') {
            $stmt = $pdo->prepare("
                SELECT id, nombre, cif
                FROM empresas
                WHERE id != ?
                  AND cif IS NOT NULL AND TRIM(cif) != ''
                  AND UPPER(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(cif), '-', ''), ' ', ''), '.', ''), '/', '')) = ?
                ORDER BY id ASC
                LIMIT 1
            ");
            $stmt->execute([$excludeId, $normCif]);
            $found = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($found) return $found;

            // También comprobar si alguna empresa antigua tenía ese CIF metido dentro del nombre
            $stmtInName = $pdo->prepare("
                SELECT id, nombre, cif
                FROM empresas
                WHERE id != ?
                  AND UPPER(nombre) LIKE ?
                ORDER BY (cif IS NOT NULL AND TRIM(cif) != '') DESC, id ASC
                LIMIT 1
            ");
            $stmtInName->execute([$excludeId, '%' . $normCif . '%']);
            $foundInName = $stmtInName->fetch(PDO::FETCH_ASSOC);
            if ($foundInName) return $foundInName;
        }

        // 2. Búsqueda por nombre exacto (case-insensitive)
        if ($cleanName !== '') {
            $stmtExact = $pdo->prepare("
                SELECT id, nombre, cif
                FROM empresas
                WHERE id != ? AND LOWER(TRIM(nombre)) = LOWER(?)
                ORDER BY (cif IS NOT NULL AND TRIM(cif) != '') DESC, id ASC
                LIMIT 1
            ");
            $stmtExact->execute([$excludeId, $cleanName]);
            $foundExact = $stmtExact->fetch(PDO::FETCH_ASSOC);
            if ($foundExact) return $foundExact;

            // 3. Búsqueda por nombre normalizado (sin acentos, puntos ni S.L./S.A.)
            $targetNorm = normalize_empresa_name($cleanName);
            if (strlen($targetNorm) >= 4) {
                $firstWord = explode(' ', $targetNorm)[0];
                $stmtCand = $pdo->prepare("
                    SELECT id, nombre, cif
                    FROM empresas
                    WHERE id != ? AND LOWER(nombre) LIKE ?
                    ORDER BY (cif IS NOT NULL AND TRIM(cif) != '') DESC, id ASC
                    LIMIT 50
                ");
                $stmtCand->execute([$excludeId, '%' . $firstWord . '%']);
                while ($row = $stmtCand->fetch(PDO::FETCH_ASSOC)) {
                    if (normalize_empresa_name($row['nombre']) === $targetNorm) {
                        return $row;
                    }
                }
            }
        }

        return null;
    }
}

if (!function_exists('find_or_create_empresa')) {
    /**
     * Devuelve el ID de la empresa existente si ya existe (evitando duplicados) o la crea limpia.
     */
    function find_or_create_empresa(PDO $pdo, ?string $nombre, ?string $cif = '', array $extraFields = []): int {
        $parsed = extract_cif_and_clean_name($nombre, $cif);
        $cleanName = $parsed['nombre'];
        $normCif = $parsed['cif'];

        $existing = find_existing_empresa($pdo, $cleanName, $normCif, 0);
        if ($existing) {
            $empId = (int)$existing['id'];
            // Completar CIF si la empresa existente no lo tenía
            if ($normCif !== '' && empty(trim((string)($existing['cif'] ?? '')))) {
                try {
                    $pdo->prepare("UPDATE empresas SET cif = ? WHERE id = ?")->execute([$normCif, $empId]);
                } catch (Throwable $e) {}
            }
            return $empId;
        }

        $finalName = $cleanName !== '' ? $cleanName : ($normCif !== '' ? "Empresa $normCif" : 'Sin Nombre');
        $fields = array_merge(['nombre' => $finalName, 'cif' => ($normCif !== '' ? $normCif : null)], $extraFields);
        $cols = array_keys($fields);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $colSql = implode(', ', array_map(function ($c) { return "`$c`"; }, $cols));

        $stmt = $pdo->prepare("INSERT INTO empresas ($colSql) VALUES ($placeholders)");
        $stmt->execute(array_values($fields));
        return (int)$pdo->lastInsertId();
    }
}
