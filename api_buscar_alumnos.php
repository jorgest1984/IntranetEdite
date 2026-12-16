<?php
// api_buscar_alumnos.php
require_once 'includes/auth.php';
require_once 'includes/config.php';

require_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS, ROLE_ADMINISTRATIVO], true);

header('Content-Type: application/json');

$q = trim($_GET['q'] ?? '');
$exact = isset($_GET['exact']) && $_GET['exact'] == '1';
$type = trim($_GET['type'] ?? '');

if (strlen($q) < 1) { echo json_encode([]); exit; }

$qDigits = preg_replace('/\D+/', '', $q);
$phoneNormSql = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(telefono, ''), ' ', ''), '-', ''), '.', ''), '+', '')";
$phoneEmpNormSql = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(telefono_empresa, ''), ' ', ''), '-', ''), '.', ''), '+', '')";

if ($exact) {
    // Búsqueda exacta por DNI, Nombre Completo, Email o Teléfono
    $sql = "SELECT id, nombre, primer_apellido, segundo_apellido, dni, email, telefono, telefono_empresa FROM alumnos 
            WHERE dni = ? OR nombre = ? OR email = ? OR CONCAT(nombre, ' ', primer_apellido) = ?
               OR telefono = ? OR telefono_empresa = ?";
    $params = [$q, $q, $q, $q, $q, $q];
    if (strlen($qDigits) >= 6) {
        $sql .= " OR $phoneNormSql = ? OR $phoneEmpNormSql = ?";
        $params[] = $qDigits;
        $params[] = $qDigits;
    }
    $sql .= " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
} else {
    if ($type === 'dni') {
        // Si no contiene ningún número (0-9), no se muestran resultados predictivos para DNI
        if (!preg_match('/[0-9]/', $q)) {
            echo json_encode([]);
            exit;
        }
        // Búsqueda por coincidencia en cualquier parte del DNI (contenga ese número)
        $stmt = $pdo->prepare("SELECT id, nombre, primer_apellido, segundo_apellido, dni, email, telefono, telefono_empresa FROM alumnos 
                               WHERE dni LIKE ? 
                               ORDER BY dni ASC 
                               LIMIT 10");
        $term = "%$q%";
        $stmt->execute([$term]);
    } else if ($type === 'nombre') {
        // Búsqueda por nombre, apellidos, email o teléfono
        $sql = "SELECT id, nombre, primer_apellido, segundo_apellido, dni, email, telefono, telefono_empresa FROM alumnos 
                WHERE nombre LIKE ? OR primer_apellido LIKE ? OR segundo_apellido LIKE ?
                   OR CONCAT_WS(' ', nombre, primer_apellido, segundo_apellido) LIKE ?
                   OR email LIKE ? OR telefono LIKE ? OR telefono_empresa LIKE ?";
        $like = "%$q%";
        $params = [$like, $like, $like, $like, $like, $like, $like];
        if (strlen($qDigits) >= 3) {
            $sql .= " OR $phoneNormSql LIKE ? OR $phoneEmpNormSql LIKE ?";
            $params[] = "%$qDigits%";
            $params[] = "%$qDigits%";
        }
        $sql .= " ORDER BY nombre ASC, primer_apellido ASC LIMIT 10";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } else {
        // Búsqueda general: nombre, apellidos, DNI, email y teléfonos (normalizados)
        $sql = "SELECT id, nombre, primer_apellido, segundo_apellido, dni, email, telefono, telefono_empresa FROM alumnos 
                WHERE nombre LIKE ? OR primer_apellido LIKE ? OR segundo_apellido LIKE ?
                   OR CONCAT_WS(' ', nombre, primer_apellido, segundo_apellido) LIKE ?
                   OR dni LIKE ? OR email LIKE ? OR telefono LIKE ? OR telefono_empresa LIKE ?";
        $like = "%$q%";
        $params = [$like, $like, $like, $like, $like, $like, $like, $like];
        if (strlen($qDigits) >= 3) {
            $sql .= " OR $phoneNormSql LIKE ? OR $phoneEmpNormSql LIKE ?";
            $params[] = "%$qDigits%";
            $params[] = "%$qDigits%";
        }
        $sql .= " ORDER BY nombre ASC, primer_apellido ASC LIMIT 15";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }
}

$results = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($results);
