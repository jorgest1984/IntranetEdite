<?php
// alumnos.php - Versión Premium Unificada con Sincronización Moodle
require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/moodle_api.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])) {
    header("Location: dashboard.php");
    exit();
}

$moodle = new MoodleAPI($pdo);
$error = '';
$success = '';

// Procesar Formulario
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'create') {
    try {
        // 1. Recoger datos locales
        $data = [
            'nombre' => trim($_POST['nombre'] ?? ''),
            'primer_apellido' => trim($_POST['primer_apellido'] ?? ''),
            'segundo_apellido' => trim($_POST['segundo_apellido'] ?? ''),
            'dni' => trim($_POST['dni'] ?? '') !== '' ? trim($_POST['dni']) : null,
            'comercial_id' => !empty($_POST['comercial_id']) ? $_POST['comercial_id'] : null,
            'bloqueado' => isset($_POST['bloqueado']) ? 1 : 0,
            'restringido' => isset($_POST['restringido']) ? 1 : 0,
            'baja' => isset($_POST['baja']) ? 1 : 0,
            'alias' => trim($_POST['alias'] ?? ''),
            'fecha_nacimiento' => !empty($_POST['fecha_nacimiento']) ? $_POST['fecha_nacimiento'] : null,
            'seguridad_social' => trim($_POST['seguridad_social'] ?? ''),
            'profesion' => trim($_POST['profesion'] ?? ''),
            'sexo' => $_POST['sexo'] ?? 'Hombre',
            'estudios' => $_POST['estudios'] ?? '',
            'tipo_via' => $_POST['tipo_via'] ?? '',
            'nombre_via' => trim($_POST['nombre_via'] ?? ''),
            'tipo_num' => $_POST['tipo_num'] ?? '',
            'num_domicilio' => trim($_POST['num_domicilio'] ?? ''),
            'calificador' => $_POST['calificador'] ?? '',
            'bloque' => trim($_POST['bloque'] ?? ''),
            'portal' => trim($_POST['portal'] ?? ''),
            'escalera' => trim($_POST['escalera'] ?? ''),
            'planta' => trim($_POST['planta'] ?? ''),
            'puerta' => trim($_POST['puerta'] ?? ''),
            'complemento' => trim($_POST['complemento'] ?? ''),
            'domicilio' => trim($_POST['domicilio_full'] ?? ''),
            'cp' => trim($_POST['cp'] ?? ''),
            'localidad' => trim($_POST['localidad'] ?? ''),
            'provincia' => $_POST['provincia'] ?? '',
            'telefono' => trim($_POST['telefono'] ?? ''),
            'telefono_empresa' => trim($_POST['telefono_empresa'] ?? ''), // Usado para móvil en el form
            'mananas_desde' => trim($_POST['mananas_desde'] ?? ''),
            'mananas_hasta' => trim($_POST['mananas_hasta'] ?? ''),
            'tardes_desde' => trim($_POST['tardes_desde'] ?? ''),
            'tardes_hasta' => trim($_POST['tardes_hasta'] ?? ''),
            'solo_los' => trim($_POST['solo_los'] ?? ''),
            'email' => trim($_POST['email'] ?? '') !== '' ? trim($_POST['email']) : null,
            'email_2' => trim($_POST['email_2'] ?? ''),
            'ultima_empresa_id' => !empty($_POST['ultima_empresa_id']) ? $_POST['ultima_empresa_id'] : null,
            'centro_trabajo' => trim($_POST['centro_trabajo'] ?? ''),
            'enviar_emails' => isset($_POST['enviar_emails']) ? 1 : 0,
            'plat_usuario' => trim($_POST['plat_usuario'] ?? ''),
            'plat_clave' => trim($_POST['plat_clave'] ?? ''),
            'id_plat_2015' => trim($_POST['id_plat_2015'] ?? ''),
            'id_plat_2016' => trim($_POST['id_plat_2016'] ?? ''),
            'pref_presencial' => trim($_POST['pref_presencial'] ?? ''),
            'modulacion' => trim($_POST['modulacion'] ?? ''),
            'horarios' => trim($_POST['horarios'] ?? ''),
            'observaciones' => trim($_POST['observaciones'] ?? ''),
            'entrega_atencion' => trim($_POST['entrega_atencion'] ?? ''),
            'entrega_domicilio' => trim($_POST['entrega_domicilio'] ?? ''),
            'entrega_cp' => trim($_POST['entrega_cp'] ?? ''),
            'entrega_localidad' => trim($_POST['entrega_localidad'] ?? ''),
            'entrega_provincia' => $_POST['entrega_provincia'] ?? '',
            'creado_en' => date('Y-m-d H:i:s')
        ];

        // Validaciones básicas locales
        if (empty($data['nombre']) || empty($data['primer_apellido'])) {
            throw new Exception("Nombre y Primer Apellido son obligatorios.");
        }

        // 1.5 Comprobar duplicados en local antes de seguir (solo si se informaron)
        if (!empty($data['dni'])) {
            $stmtCheckDni = $pdo->prepare("SELECT id FROM alumnos WHERE dni = ?");
            $stmtCheckDni->execute([$data['dni']]);
            if ($stmtCheckDni->rowCount() > 0) {
                throw new Exception("Ya existe un alumno con el DNI '" . htmlspecialchars($data['dni']) . "' en el sistema.");
            }
        }

        if (!empty($data['email'])) {
            $stmtCheckEmail = $pdo->prepare("SELECT id FROM alumnos WHERE email = ?");
            $stmtCheckEmail->execute([$data['email']]);
            if ($stmtCheckEmail->rowCount() > 0) {
                throw new Exception("Ya existe un alumno con el Email '" . htmlspecialchars($data['email']) . "' en el sistema.");
            }
        }

        // 2. Sincronización con Moodle (Opcional, solo si hay email; no debe bloquear el registro local)
        $moodleUserId = null;
        if ($moodle->isConfigured() && !empty($data['email'])) {
            try {
                // Generar credenciales moodle si no vienen dadas
                $dniSuffix3 = !empty($data['dni']) ? substr($data['dni'], -3) : rand(100, 999);
                $username = !empty($data['plat_usuario']) ? $data['plat_usuario'] : strtolower(explode('@', $data['email'])[0]) . '_' . $dniSuffix3;
                $password = MoodleAPI::ensureStrongPassword($data['plat_clave'] ?? '', $data['dni'] ?: $username);
                
                // Buscar si existe
                $moodleSearch = $moodle->getUsersByField('email', [$data['email']]);
                if (!empty($moodleSearch) && !empty($moodleSearch['users'])) {
                    $moodleUserId = $moodleSearch['users'][0]['id'];
                } else {
                    // Crear en Moodle
                    $moodleCreate = $moodle->createUser(
                        $username, 
                        $password, 
                        $data['nombre'], 
                        $data['primer_apellido'] . ' ' . $data['segundo_apellido'], 
                        $data['email']
                    );
                    if (isset($moodleCreate[0]['id'])) {
                        $moodleUserId = $moodleCreate[0]['id'];
                        // Actualizamos las claves en el array data para que se guarden localmente
                        if (empty($data['plat_usuario'])) $data['plat_usuario'] = $username;
                        if (empty($data['plat_clave'])) $data['plat_clave'] = $password;
                    }
                }
            } catch (Exception $mEx) {
                // No lanzamos excepcion para no bloquear, pero guardamos el error para avisar
                $moodleError = "Ocurrió un aviso en Moodle: " . $mEx->getMessage();
            }
        }
        
        // Añadir moodle_id al registro
        $data['moodle_user_id'] = $moodleUserId;

        // 3. Insertar en DB Local
        $columns = implode(", ", array_keys($data));
        $placeholders = implode(", ", array_fill(0, count($data), "?"));
        $sql = "INSERT INTO alumnos ($columns) VALUES ($placeholders)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($data));
        $nuevoId = $pdo->lastInsertId();

        audit_log($pdo, 'ALUMNO_CREADO', 'alumnos', $nuevoId, null, ['dni' => $data['dni'], 'moodle_id' => $moodleUserId]);
        
        // Redirigir a la ficha
        $mErrorParam = isset($moodleError) ? "&m_error=" . urlencode($moodleError) : "";
        header("Location: ficha_alumno.php?id=$nuevoId&success=1" . $mErrorParam);
        exit();

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Control de pestaña activa (permitido también para Comerciales y Jefes Comerciales)
$active_tab = 'listado';
if ($_SERVER['REQUEST_METHOD'] == 'POST' || (isset($_GET['tab']) && $_GET['tab'] == 'nuevo')) {
    $active_tab = 'nuevo';
}

// Obtener estadísticas globales de alumnos
$totalAlumnos = 0;
$totalMoodle = 0;
try {
    $totalAlumnos = $pdo->query("SELECT COUNT(*) FROM alumnos")->fetchColumn();
    $totalMoodle = $pdo->query("SELECT COUNT(*) FROM alumnos WHERE moodle_user_id IS NOT NULL")->fetchColumn();
} catch (Exception $e) {
    // Silencioso
}

// Búsqueda y listado de alumnos
$search = trim($_GET['search'] ?? '');
$alumnosList = [];
try {
    $centro_filter = get_user_centro_filter('g.sede_id');
    
    // Si hay filtro de centro, utilizamos LEFT JOIN para no ocultar alumnos que no tengan matrículas activas
    $join_clause = "";
    $distinct = "";
    if ($centro_filter !== "1=1") {
        $join_clause = " LEFT JOIN matriculas m ON alumnos.id = m.alumno_id LEFT JOIN grupos g ON m.grupo_id = g.id ";
        $distinct = "DISTINCT";
    }

    if ($search !== '') {
        $where_filter = ($centro_filter !== "1=1") ? "AND ($centro_filter OR g.sede_id IS NULL)" : "";
        $cleanSearch = preg_replace('/[\s\-\.]+/', '', $search);
        $cleanPhone = preg_replace('/^\+?34/', '', $cleanSearch);
        $stmtList = $pdo->prepare("SELECT $distinct alumnos.* FROM alumnos $join_clause WHERE (
                alumnos.nombre LIKE :search
                OR alumnos.primer_apellido LIKE :search
                OR alumnos.segundo_apellido LIKE :search
                OR CONCAT(COALESCE(alumnos.nombre,''), ' ', COALESCE(alumnos.primer_apellido,''), ' ', COALESCE(alumnos.segundo_apellido,'')) LIKE :search
                OR REPLACE(REPLACE(REPLACE(COALESCE(alumnos.dni,''), ' ', ''), '-', ''), '.', '') LIKE :cleanSearch
                OR REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(alumnos.telefono,''), ' ', ''), '-', ''), '.', ''), '+34', '') LIKE :cleanPhone
                OR REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(alumnos.telefono_empresa,''), ' ', ''), '-', ''), '.', ''), '+34', '') LIKE :cleanPhone
                OR alumnos.email LIKE :search
                OR COALESCE(alumnos.email_personal, '') LIKE :search
            ) $where_filter ORDER BY alumnos.creado_en DESC LIMIT 500");
        $stmtList->execute([
            'search' => "%$search%",
            'cleanSearch' => "%$cleanSearch%",
            'cleanPhone' => '%' . ($cleanPhone !== '' ? $cleanPhone : $cleanSearch) . '%'
        ]);
    } else {
        $where_filter = ($centro_filter !== "1=1") ? "WHERE ($centro_filter OR g.sede_id IS NULL)" : "";
        $stmtList = $pdo->query("SELECT $distinct alumnos.* FROM alumnos $join_clause $where_filter ORDER BY alumnos.creado_en DESC LIMIT 500");
    }
    $alumnosList = $stmtList->fetchAll();
} catch (Exception $e) {
    $error = "Error al cargar el listado de alumnos: " . $e->getMessage();
}

// Datos para Selects
$provincias = ["Álava", "Albacete", "Alicante", "Almería", "Asturias", "Ávila", "Badajoz", "Baleares", "Barcelona", "Burgos", "Cáceres", "Cádiz", "Cantabria", "Castellón", "Ciudad Real", "Córdoba", "Coruña (La)", "Cuenca", "Gerona", "Granada", "Guadalajara", "Guipúzcoa", "Huelva", "Huesca", "Jaén", "León", "Lérida", "Lugo", "Madrid", "Málaga", "Murcia", "Navarra", "Orense", "Palencia", "Las Palmas", "Pontevedra", "La Rioja", "Salamanca", "Santa Cruz de Tenerife", "Segovia", "Sevilla", "Soria", "Tarragona", "Teruel", "Toledo", "Valencia", "Valladolid", "Vizcaya", "Zamora", "Zaragoza", "Ceuta", "Melilla"];
$comerciales = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre LIKE '%Comercial%' AND u.activo = 1 ORDER BY u.nombre ASC")->fetchAll();
$empresas = $pdo->query("SELECT id, nombre FROM empresas ORDER BY nombre ASC LIMIT 100")->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alumnos - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        :root {
            --title-red: #b91c1c;
            --label-blue: #1e40af;
            --border-gray: #cbd5e1;
            --bg-gray: #f1f5f9;
        }
        body { background-color: var(--bg-gray); font-size: 0.85rem; }
        .ficha-container { background: #fff; border: 1px solid var(--border-gray); padding: 20px; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); }
        .ficha-title { color: var(--title-red); font-weight: 800; text-align: center; text-transform: uppercase; border-bottom: 2px solid var(--border-gray); padding-bottom: 10px; margin-bottom: 20px; font-size: 1rem; }
        
        .form-section { border-bottom: 1px solid #e2e8f0; padding: 15px 0; }
        .form-section:last-child { border-bottom: none; }
        
        .field-row { display: flex; flex-wrap: wrap; gap: 15px; margin-bottom: 10px; align-items: center; }
        .field-group { display: flex; align-items: center; gap: 5px; }
        .field-group label { font-weight: 700; color: var(--label-blue); white-space: nowrap; font-size: 0.75rem; }
        .field-group input, .field-group select, .field-group textarea { font-size: 0.8rem; padding: 3px 6px; border: 1px solid var(--border-gray); border-radius: 2px; }
        
        .label-red { color: var(--title-red) !important; font-weight: 800 !important; }
        .checkbox-group { display: flex; align-items: center; gap: 4px; font-weight: 700; color: var(--title-red); font-size: 0.75rem; }

        input[type="text"]:focus, select:focus { outline: none; border-color: var(--label-blue); box-shadow: 0 0 0 2px rgba(30, 64, 175, 0.1); }
        
        .section-header { font-weight: 800; color: var(--label-blue); text-transform: uppercase; margin-bottom: 12px; font-size: 0.7rem; border-left: 3px solid var(--label-blue); padding-left: 8px; }
        
        .btn-submit { background: #f8fafc; border: 1px solid var(--border-gray); padding: 6px 20px; font-weight: 700; cursor: pointer; border-radius: 3px; font-size: 0.8rem; }
        .btn-submit:hover { background: #e2e8f0; }

        /* Helpers Ancho */
        .w-60 { width: 60px; } .w-100 { width: 100px; } .w-150 { width: 150px; } .w-200 { width: 200px; } .w-250 { width: 250px; } .w-full { flex: 1; }
        
        .alert { padding: 10px; border-radius: 4px; margin-bottom: 20px; font-weight: 600; }
        .alert-error { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }

        /* Pestañas */
        .tabs-header {
            display: flex;
            background: #f8fafc;
            border: 1px solid var(--border-color);
            border-radius: 12px 12px 0 0;
            overflow-x: auto;
            margin-bottom: 0;
        }
        .tab-btn {
            padding: 1rem 1.5rem;
            border: none;
            background: none;
            font-size: 0.85rem;
            font-weight: 500;
            color: var(--text-muted);
            cursor: pointer;
            white-space: nowrap;
            border-right: 1px solid var(--border-color);
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
        }
        .tab-btn:hover {
            background: #f1f5f9;
        }
        .tab-btn.active {
            background: white;
            color: var(--primary-color);
            font-weight: 600;
            border-bottom: 2px solid var(--primary-color);
        }
        .tab-panel {
            background: white;
            padding: 2rem;
            border-radius: 0 0 12px 12px;
            border: 1px solid var(--border-color);
            border-top: none;
            min-height: 400px;
        }

        /* Estadísticas */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        .stat-card {
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.05);
        }
        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .stat-icon.primary {
            background: #eff6ff;
            color: var(--primary-color);
        }
        .stat-icon.success {
            background: #d1fae5;
            color: #059669;
        }
        .stat-info {
            flex: 1;
        }
        .stat-value {
            font-size: 1.8rem;
            font-weight: 700;
            line-height: 1;
            margin-bottom: 0.25rem;
            color: var(--text-color);
        }
        .stat-label {
            font-size: 0.875rem;
            color: var(--text-muted);
            font-weight: 500;
        }

        /* Buscador Rápido */
        .search-container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            gap: 1rem;
            flex-wrap: wrap;
        }
        .search-box {
            position: relative;
            display: flex;
            align-items: center;
            max-width: 400px;
            width: 100%;
        }
        .search-input {
            width: 100%;
            padding: 0.6rem 1rem 0.6rem 2.75rem !important;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            font-size: 0.875rem;
            outline: none;
            transition: all 0.2s;
        }
        .search-input:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(0, 108, 228, 0.15);
        }
        .search-icon {
            position: absolute;
            left: 0.875rem;
            width: 1.2rem;
            height: 1.2rem;
            color: var(--text-muted);
            pointer-events: none;
        }
        .search-btn {
            background: var(--primary-color);
            color: white;
            border: none;
            border-radius: 8px;
            padding: 0.6rem 1.2rem;
            font-weight: 600;
            font-size: 0.875rem;
            cursor: pointer;
            transition: all 0.2s;
        }
        .search-btn:hover {
            background: var(--primary-hover);
        }

        /* Tabla de Alumnos */
        .table-scroll-wrapper {
            width: 100%;
            max-width: 100%;
            position: relative;
        }
        .table-top-scroll {
            overflow-x: auto;
            overflow-y: hidden;
            width: 100%;
            height: 14px;
            margin-bottom: 6px;
        }
        .table-top-scroll-inner {
            height: 1px;
        }
        .table-responsive {
            overflow-x: auto;
            overflow-y: visible;
            width: 100%;
            max-width: 100%;
            border-radius: 16px;
            border: 1px solid var(--v2-border, var(--border-color));
            background: var(--v2-surface, #ffffff);
            box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15, 23, 42, 0.04));
            position: relative;
        }
        .table-custom {
            width: 100%;
            min-width: 1120px;
            table-layout: auto;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 0.87rem;
            text-align: left;
        }
        .table-custom th {
            background: var(--v2-surface-2, #f8fafc);
            padding: 0.9rem 0.95rem;
            color: var(--v2-muted, #64748b);
            font-weight: 700;
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid var(--v2-border, var(--border-color));
            white-space: nowrap;
        }
        .table-custom td {
            padding: 0.85rem 0.95rem;
            border-bottom: 1px solid var(--v2-border, var(--border-color));
            color: var(--v2-ink, var(--text-color));
            vertical-align: middle;
            background-color: var(--v2-surface, #ffffff);
        }
        .table-custom tr:last-child td {
            border-bottom: none;
        }
        .table-custom tr:hover td {
            background-color: rgba(37, 99, 235, 0.04);
        }
        .dark-theme .table-custom th {
            background-color: #111a2e !important;
            color: #94a3b8 !important;
        }
        .dark-theme .table-custom td {
            background-color: #0d1526 !important;
            color: #e2e8f0 !important;
        }
        .dark-theme .table-custom tr:hover td {
            background-color: #131f38 !important;
        }
        .alu-cell {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }
        .alu-avatar {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: linear-gradient(135deg, #2563eb, #0ea5e9);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.76rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .alu-name-link {
            color: var(--v2-ink, #0f172a);
            font-weight: 700;
            text-decoration: none;
            line-height: 1.3;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .dark-theme .alu-name-link {
            color: #f1f5f9;
        }
        .alu-name-link:hover {
            color: #2563eb;
        }
        .cell-empty {
            color: #94a3b8;
            font-weight: 500;
        }
        .cell-email {
            max-width: 240px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: block;
            color: var(--v2-ink-2, #334155);
        }
        .dark-theme .cell-email {
            color: #cbd5e1;
        }
        
        /* Badges de Sincronización */
        .badge-sync {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        .badge-sync.active {
            background: #d1fae5;
            color: #065f46;
        }
        .badge-sync.inactive {
            background: #f1f5f9;
            color: #475569;
        }
        
        /* Acciones */
        .btn-action {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 6px 12px;
            background: #eff6ff;
            color: var(--primary-color);
            border: 1px solid #bfdbfe;
            border-radius: 6px;
            text-decoration: none;
            font-size: 0.8rem;
            font-weight: 600;
            transition: all 0.2s;
        }
        .btn-action:hover {
            background: var(--primary-color);
            color: white;
            border-color: var(--primary-color);
        }
        .btn-delete-alu {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 11px;
            background: #fef2f2;
            color: #dc2626;
            border: 1px solid #fca5a5;
            border-radius: 7px;
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .btn-delete-alu:hover {
            background: #dc2626;
            color: #ffffff;
            border-color: #b91c1c;
            box-shadow: 0 4px 12px rgba(220, 38, 38, 0.3);
        }
        /* Modal confirmación eliminar alumno */
        .del-modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(4px);
            z-index: 10000;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .del-modal-backdrop.open { display: flex; }
        .del-modal-box {
            background: var(--v2-surface, #ffffff);
            color: var(--v2-ink, #0f172a);
            border: 1px solid var(--v2-border-strong, #e2e8f0);
            border-radius: 20px;
            max-width: 460px;
            width: 100%;
            padding: 1.75rem;
            box-shadow: 0 24px 60px rgba(2, 6, 23, 0.45);
            text-align: center;
        }
        .del-modal-icon {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            background: #fee2e2;
            color: #dc2626;
            font-size: 1.75rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 0.9rem;
            box-shadow: 0 0 0 8px rgba(220, 38, 38, 0.1);
        }
        .del-modal-target {
            background: rgba(220, 38, 38, 0.08);
            border: 1px solid rgba(220, 38, 38, 0.25);
            border-radius: 12px;
            padding: 10px 14px;
            margin: 1rem 0;
            font-weight: 700;
            color: #b91c1c;
            font-size: 0.95rem;
        }
        .dark-theme .del-modal-target {
            color: #fca5a5;
        }
        .del-modal-actions {
            display: flex;
            gap: 10px;
            margin-top: 1.4rem;
        }
        .del-modal-actions button {
            flex: 1;
            padding: 0.75rem 1rem;
            border-radius: 11px;
            font-weight: 700;
            font-size: 0.88rem;
            cursor: pointer;
            transition: all 0.18s ease;
        }
        .del-btn-cancel {
            background: var(--v2-surface-2, #f1f5f9);
            color: var(--v2-ink-2, #334155);
            border: 1.5px solid var(--v2-border-strong, #cbd5e1);
        }
        .del-btn-cancel:hover {
            background: #e2e8f0;
        }
        .del-btn-confirm {
            background: linear-gradient(135deg, #dc2626 0%, #b91c1c 100%);
            color: #ffffff;
            border: none;
            box-shadow: 0 6px 16px rgba(220, 38, 38, 0.38);
        }
        .del-btn-confirm:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 22px rgba(220, 38, 38, 0.48);
        }

        /* Tabla responsive con scroll inferior nativo */
        .table-responsive {
            overflow-x: auto;
            overflow-y: visible;
            border-radius: 12px;
            scrollbar-width: thin;
            scrollbar-color: var(--primary-color) #e2e8f0;
        }
        .table-responsive::-webkit-scrollbar { height: 10px; }
        .table-responsive::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 5px; }
        .table-responsive::-webkit-scrollbar-thumb { background: var(--primary-color); border-radius: 5px; }

        /* Barra de scroll fija superior (inyectada por JS) */
        #fixedScrollBar {
            display: none;          /* oculta por defecto */
            position: fixed;
            z-index: 1000;
            overflow-x: auto;
            overflow-y: hidden;
            background: #fff;
            border-bottom: 2px solid #e2e8f0;
            box-shadow: 0 3px 10px rgba(0,0,0,0.10);
            scrollbar-width: thin;
            scrollbar-color: var(--primary-color) #e2e8f0;
        }
        #fixedScrollBar::-webkit-scrollbar { height: 10px; }
        #fixedScrollBar::-webkit-scrollbar-track { background: #e2e8f0; }
        #fixedScrollBar::-webkit-scrollbar-thumb { background: var(--primary-color); border-radius: 5px; }
        #fixedScrollBar.visible { display: block; }
    </style>
</head>
<body>
    <div class="app-container">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div class="page-title">
                    <?php if ($active_tab == 'listado'): ?>
                        <h1>Gestión de Alumnos</h1>
                        <p>Listado completo y matriculaciones en la intranet</p>
                    <?php else: ?>
                        <h1>Alta de Alumno</h1>
                        <p>Inscripción en la intranet y sincronización automática con Moodle</p>
                    <?php endif; ?>
                </div>
            </header>

            <?php if ($error): ?>
                <div class="alert alert-error" style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 1rem; display: flex; align-items: center; gap: 10px; font-weight: 500;">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success" style="background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 1rem; display: flex; align-items: center; gap: 10px; font-weight: 500;">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                    <span><?= htmlspecialchars($success) ?></span>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['deleted'])): ?>
                <div class="alert alert-success" style="background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 1rem; display: flex; align-items: center; gap: 10px; font-weight: 500;">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                    <span>Alumno eliminado correctamente y enviado a la Papelera.</span>
                </div>
            <?php endif; ?>

            <!-- Cabecera de Pestañas -->
            <nav class="tabs-header">
                <button class="tab-btn <?= $active_tab == 'listado' ? 'active' : '' ?>" onclick="location.href='?tab=listado'">
                    <svg viewBox="0 0 24 24" width="16" height="16" style="vertical-align: middle; margin-right: 6px; fill: currentColor;"><path d="M4 14h6v-6H4v6zm0 7h6v-6H4v6zm7 0h6v-6h-6v6zm0-14v6h6V7h-6z"/></svg>
                    Listado de Alumnos
                </button>
                <?php if (has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])): ?>
                <button class="tab-btn <?= $active_tab == 'nuevo' ? 'active' : '' ?>" onclick="location.href='?tab=nuevo'">
                    <svg viewBox="0 0 24 24" width="16" height="16" style="vertical-align: middle; margin-right: 6px; fill: currentColor;"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
                    Registrar Nuevo Alumno
                </button>
                <?php endif; ?>
            </nav>

            <?php if ($active_tab == 'listado'): ?>
                <div class="tab-panel">
                    <!-- Tarjetas de Estadísticas -->
                    <div class="stats-grid">
                        <div class="stat-card">
                            <div class="stat-icon primary">
                                <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                            </div>
                            <div class="stat-info">
                                <div class="stat-value"><?= number_format((int)$totalAlumnos) ?></div>
                                <div class="stat-label">Total Alumnos Registrados</div>
                            </div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-icon success">
                                <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/></svg>
                            </div>
                            <div class="stat-info">
                                <div class="stat-value"><?= number_format((int)$totalMoodle) ?></div>
                                <div class="stat-label">Sincronizados con Moodle</div>
                            </div>
                        </div>
                    </div>

                    <!-- Buscador Rápido -->
                    <form method="GET" class="search-container">
                        <input type="hidden" name="tab" value="listado">
                        <div class="search-box">
                            <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                            <input type="text" name="search" class="search-input" placeholder="Buscar por Nombre, DNI, Teléfono o Email..." value="<?= htmlspecialchars($search) ?>">
                        </div>
                        <div style="display: flex; gap: 0.5rem;">
                            <button type="submit" class="search-btn">Buscar</button>
                            <?php if ($search !== ''): ?>
                                <a href="?tab=listado" class="btn-action" style="padding: 0.6rem 1.2rem; background: #f1f5f9; color: #475569; border-color: #cbd5e1; display: inline-flex; align-items: center; justify-content: center; height: auto;">Limpiar</a>
                            <?php endif; ?>
                        </div>
                    </form>

                    <!-- Tabla de Alumnos -->
                    <div class="table-scroll-wrapper">
                        <div class="table-responsive" id="tableResponsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Nombre Completo</th>
                                        <th>NIF / NIE</th>
                                        <th>Email Principal</th>
                                        <th>Teléfono</th>
                                        <th>Moodle Sync</th>
                                        <th>Fecha Alta</th>
                                        <th style="text-align: center; width: 150px;">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($alumnosList)): ?>
                                        <tr>
                                            <td colspan="7" style="text-align: center; padding: 3rem; color: var(--text-muted);">
                                                No se encontraron alumnos registrados en el sistema.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($alumnosList as $alumno):
                                            $fullName = trim(($alumno['nombre'] ?? '') . ' ' . ($alumno['primer_apellido'] ?? '') . ' ' . ($alumno['segundo_apellido'] ?? ''));
                                            $phone = !empty($alumno['telefono']) ? $alumno['telefono'] : (!empty($alumno['telefono_empresa']) ? $alumno['telefono_empresa'] : '---');
                                            $dateAlta = !empty($alumno['creado_en']) ? date('d/m/Y H:i', strtotime($alumno['creado_en'])) : '---';
                                            $isSynced = !empty($alumno['moodle_user_id']);
                                            $initials = mb_strtoupper(mb_substr(trim($alumno['nombre'] ?? ''), 0, 1) . mb_substr(trim($alumno['primer_apellido'] ?? ''), 0, 1));
                                            if ($initials === '') $initials = 'AL';
                                        ?>
                                            <tr>
                                                <td>
                                                    <div style="display: flex; align-items: center; gap: 10px;">
                                                        <div class="alu-avatar" style="width: 34px; height: 34px; border-radius: 10px; background: linear-gradient(135deg, #2563eb, #4f46e5); color: #fff; font-size: 0.78rem; font-weight: 700;"><?= htmlspecialchars($initials) ?></div>
                                                        <a href="ficha_alumno.php?id=<?= (int)$alumno['id'] ?>" class="alu-name-link">
                                                            <?= htmlspecialchars($fullName !== '' ? $fullName : 'Sin nombre') ?>
                                                        </a>
                                                    </div>
                                                </td>
                                                <td style="font-family: monospace; font-size: 0.88rem;">
                                                    <?= !empty($alumno['dni']) ? htmlspecialchars($alumno['dni']) : '<span class="cell-empty">---</span>' ?>
                                                </td>
                                                <td>
                                                    <?php if (!empty($alumno['email'])): ?>
                                                        <span class="cell-email" title="<?= htmlspecialchars($alumno['email']) ?>"><?= htmlspecialchars($alumno['email']) ?></span>
                                                    <?php else: ?>
                                                        <span class="cell-empty">---</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($phone) ?></td>
                                                <td>
                                                    <?php if ($isSynced): ?>
                                                        <span class="badge-sync active" title="ID de Moodle: <?= (int)$alumno['moodle_user_id'] ?>">
                                                            <span style="width: 6px; height: 6px; background: #10b981; border-radius: 50%;"></span>
                                                            Sincronizado
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge-sync inactive">
                                                            <span style="width: 6px; height: 6px; background: #64748b; border-radius: 50%;"></span>
                                                            Local
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($dateAlta) ?></td>
                                                <td style="text-align: center; white-space: nowrap;">
                                                    <div style="display: flex; gap: 8px; justify-content: center; align-items: center;">
                                                        <a href="ficha_alumno.php?id=<?= (int)$alumno['id'] ?>" class="btn-action" title="Ver ficha del alumno">
                                                            <svg viewBox="0 0 24 24" width="14" height="14" style="fill: currentColor; vertical-align: middle; margin-right: 2px;"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>
                                                            Ficha
                                                        </a>
                                                        <?php if (has_permission([ROLE_ADMIN, ROLE_COORD])): ?>
                                                        <form method="POST" action="ficha_alumno.php?id=<?= (int)$alumno['id'] ?>" style="display: inline; margin: 0;" onsubmit="return confirm('¿Estás seguro de que deseas eliminar a este alumno? Se archivará en la Papelera con sus documentos e inscripciones asociadas.');">
                                                            <input type="hidden" name="action" value="delete_alumno">
                                                            <button type="submit" class="btn-delete-alu" title="Eliminar Alumno">
                                                                <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
                                                            </button>
                                                        </form>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div><!-- /#tableResponsive -->
                    </div><!-- /.table-scroll-wrapper -->
                </div>
            <?php else: ?>
                <style>
                    .alta-wrapper {
                        max-width: 1120px;
                        margin: 0 auto;
                    }
                    .alta-hero {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        flex-wrap: wrap;
                        gap: 12px;
                        background: var(--v2-surface, #ffffff);
                        border: 1px solid var(--v2-border, rgba(15,23,42,0.08));
                        border-radius: 18px;
                        padding: 1.25rem 1.5rem;
                        margin-bottom: 1.25rem;
                        box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
                    }
                    .alta-hero-title {
                        display: flex;
                        align-items: center;
                        gap: 14px;
                    }
                    .alta-hero-icon {
                        width: 46px;
                        height: 46px;
                        border-radius: 13px;
                        background: linear-gradient(135deg, #2563eb 0%, #0ea5e9 100%);
                        color: #fff;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        font-size: 1.3rem;
                        box-shadow: 0 8px 18px -4px rgba(37, 99, 235, 0.45);
                        flex-shrink: 0;
                    }
                    .alta-hero h2 {
                        margin: 0;
                        font-size: 1.28rem;
                        font-weight: 800;
                        color: var(--v2-ink, #0f172a);
                    }
                    .alta-hero p {
                        margin: 3px 0 0;
                        font-size: 0.84rem;
                        color: var(--v2-muted, #64748b);
                    }
                    .alta-card {
                        background: var(--v2-surface, #ffffff);
                        border: 1px solid var(--v2-border, rgba(15,23,42,0.08));
                        border-radius: 18px;
                        padding: 1.4rem 1.5rem 1.55rem;
                        margin-bottom: 1.25rem;
                        box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
                    }
                    .alta-card.moodle-accent {
                        border-color: rgba(37, 99, 235, 0.22);
                        background: linear-gradient(180deg, rgba(37, 99, 235, 0.04) 0%, var(--v2-surface, #ffffff) 100%);
                    }
                    .alta-card-head {
                        display: flex;
                        align-items: center;
                        gap: 10px;
                        padding-bottom: 0.9rem;
                        margin-bottom: 1.15rem;
                        border-bottom: 1px solid var(--v2-border, rgba(15,23,42,0.08));
                    }
                    .alta-step-badge {
                        display: inline-flex;
                        align-items: center;
                        justify-content: center;
                        width: 28px;
                        height: 28px;
                        border-radius: 9px;
                        background: rgba(37, 99, 235, 0.12);
                        color: #2563eb;
                        font-size: 0.78rem;
                        font-weight: 800;
                    }
                    .dark-theme .alta-step-badge {
                        background: rgba(56, 189, 248, 0.16);
                        color: #38bdf8;
                    }
                    .alta-card-head h3 {
                        margin: 0;
                        font-size: 0.98rem;
                        font-weight: 700;
                        color: var(--v2-ink, #0f172a);
                        letter-spacing: -0.01em;
                    }
                    .alta-grid {
                        display: grid;
                        grid-template-columns: repeat(12, minmax(0, 1fr));
                        gap: 1rem 1.1rem;
                    }
                    .ag-2  { grid-column: span 2; }
                    .ag-3  { grid-column: span 3; }
                    .ag-4  { grid-column: span 4; }
                    .ag-5  { grid-column: span 5; }
                    .ag-6  { grid-column: span 6; }
                    .ag-12 { grid-column: span 12; }
                    .alta-field {
                        display: flex;
                        flex-direction: column;
                        gap: 6px;
                        min-width: 0;
                    }
                    .alta-field label {
                        font-size: 0.75rem !important;
                        font-weight: 700 !important;
                        text-transform: uppercase;
                        letter-spacing: 0.04em;
                        color: var(--v2-ink-2, #475569) !important;
                        margin: 0 !important;
                    }
                    .alta-field label .req {
                        color: #dc2626;
                        margin-left: 2px;
                    }
                    .alta-field input[type="text"],
                    .alta-field input[type="email"],
                    .alta-field input[type="date"],
                    .alta-field select,
                    .alta-field textarea {
                        width: 100% !important;
                        min-height: 42px;
                        box-sizing: border-box;
                        padding: 0.55rem 0.85rem !important;
                        border-radius: 11px !important;
                        border: 1.5px solid var(--v2-border-strong, #cbd5e1) !important;
                        background: var(--v2-surface-2, #f8fafc) !important;
                        color: var(--v2-ink, #0f172a) !important;
                        font-size: 0.9rem !important;
                    }
                    .alta-field input:focus,
                    .alta-field select:focus,
                    .alta-field textarea:focus {
                        background: var(--v2-surface, #ffffff) !important;
                        border-color: #2563eb !important;
                        box-shadow: 0 0 0 3.5px rgba(37, 99, 235, 0.14) !important;
                        outline: none !important;
                    }
                    .alta-field textarea {
                        min-height: 92px;
                        resize: vertical;
                    }
                    .alta-toggles {
                        display: flex;
                        flex-wrap: wrap;
                        gap: 10px;
                        margin-top: 2px;
                    }
                    .alta-toggle-pill {
                        display: inline-flex;
                        align-items: center;
                        gap: 8px;
                        padding: 9px 14px;
                        border-radius: 11px;
                        border: 1.5px solid var(--v2-border-strong, #cbd5e1);
                        background: var(--v2-surface-2, #f8fafc);
                        cursor: pointer;
                        font-size: 0.8rem;
                        font-weight: 700;
                        color: var(--v2-ink-2, #334155);
                        transition: all 0.18s ease;
                        user-select: none;
                    }
                    .alta-toggle-pill:hover {
                        border-color: #2563eb;
                    }
                    .alta-toggle-pill input[type="checkbox"] {
                        width: 16px;
                        height: 16px;
                        accent-color: #2563eb;
                        margin: 0;
                        cursor: pointer;
                    }
                    .alta-toggle-pill.danger:has(input:checked) {
                        border-color: #dc2626;
                        background: rgba(220, 38, 38, 0.08);
                        color: #b91c1c;
                    }
                    .alta-toggle-pill.primary:has(input:checked) {
                        border-color: #2563eb;
                        background: rgba(37, 99, 235, 0.1);
                        color: #1d4ed8;
                    }
                    .alta-hint {
                        margin: 0.9rem 0 0;
                        font-size: 0.8rem;
                        color: var(--v2-muted, #64748b);
                    }
                    .alta-footer {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        flex-wrap: wrap;
                        gap: 14px;
                        background: var(--v2-surface, #ffffff);
                        border: 1px solid var(--v2-border, rgba(15,23,42,0.08));
                        border-radius: 18px;
                        padding: 1.1rem 1.5rem;
                        box-shadow: var(--v2-shadow-sm, 0 2px 8px rgba(15,23,42,0.05));
                    }
                    .alta-submit-btn {
                        background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%) !important;
                        color: #ffffff !important;
                        border: none !important;
                        padding: 0.85rem 2rem !important;
                        border-radius: 12px !important;
                        font-size: 0.92rem !important;
                        font-weight: 700 !important;
                        cursor: pointer;
                        display: inline-flex;
                        align-items: center;
                        gap: 8px;
                        box-shadow: 0 8px 20px -4px rgba(37, 99, 235, 0.45);
                        transition: transform 0.2s ease, box-shadow 0.2s ease;
                    }
                    .alta-submit-btn:hover {
                        transform: translateY(-2px);
                        box-shadow: 0 12px 26px -4px rgba(37, 99, 235, 0.55);
                    }
                    @media (max-width: 960px) {
                        .ag-2, .ag-3, .ag-4, .ag-5, .ag-6 { grid-column: span 6; }
                    }
                    @media (max-width: 600px) {
                        .alta-card { padding: 1.1rem; }
                        .ag-2, .ag-3, .ag-4, .ag-5, .ag-6, .ag-12 { grid-column: span 12; }
                        .alta-submit-btn { width: 100%; justify-content: center; }
                    }
                </style>

                <div class="alta-wrapper">
                    <form method="POST">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="domicilio_full" id="domicilio_full">

                        <div class="alta-hero">
                            <div class="alta-hero-title">
                                <div class="alta-hero-icon">👤</div>
                                <div>
                                    <h2>Ficha de Inscripción / Alta de Alumno</h2>
                                    <p>Completa los datos del alumno. Los campos con <strong style="color:#dc2626;">*</strong> son obligatorios; NIF/NIE y correo son opcionales.</p>
                                </div>
                            </div>
                        </div>

                        <!-- SECCIÓN 1: DATOS PERSONALES -->
                        <div class="alta-card">
                            <div class="alta-card-head">
                                <span class="alta-step-badge">01</span>
                                <h3>Datos Personales y de Control</h3>
                            </div>
                            <div class="alta-grid">
                                <div class="alta-field ag-4">
                                    <label>Nombre <span class="req">*</span></label>
                                    <input type="text" name="nombre" placeholder="Ej: María" required>
                                </div>
                                <div class="alta-field ag-4">
                                    <label>1º Apellido <span class="req">*</span></label>
                                    <input type="text" name="primer_apellido" placeholder="Ej: García" required>
                                </div>
                                <div class="alta-field ag-4">
                                    <label>2º Apellido</label>
                                    <input type="text" name="segundo_apellido" placeholder="Ej: López">
                                </div>

                                <div class="alta-field ag-3">
                                    <label>NIF / NIE</label>
                                    <input type="text" name="dni" placeholder="Ej: 12345678A">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Fecha de Nacimiento</label>
                                    <input type="date" name="fecha_nacimiento">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Sexo</label>
                                    <select name="sexo">
                                        <option>Hombre</option>
                                        <option>Mujer</option>
                                    </select>
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Nº Seguridad Social</label>
                                    <input type="text" name="seguridad_social" placeholder="Nº afiliación">
                                </div>

                                <div class="alta-field ag-3">
                                    <label>Alias</label>
                                    <input type="text" name="alias" placeholder="Opcional">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Profesión</label>
                                    <input type="text" name="profesion" placeholder="Ej: Administrativo">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Nivel de Estudios</label>
                                    <select name="estudios">
                                        <option value="">Seleccione...</option>
                                        <option>Sin estudios</option>
                                        <option>Primaria</option>
                                        <option>ESO/EGB</option>
                                        <option>Bachillerato</option>
                                        <option>FP Grado Medio</option>
                                        <option>FP Grado Superior</option>
                                        <option>Universidad</option>
                                        <option>Carnet Profesional</option>
                                    </select>
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Comercial Asignado</label>
                                    <select name="comercial_id">
                                        <option value="">Sin asignar</option>
                                        <?php foreach ($comerciales as $c): ?>
                                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre'] . ' ' . $c['apellidos']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="alta-field ag-12">
                                    <label>Estado y Control</label>
                                    <div class="alta-toggles">
                                        <label class="alta-toggle-pill danger" for="bloqueado">
                                            <input type="checkbox" name="bloqueado" id="bloqueado">
                                            <span>Bloqueado</span>
                                        </label>
                                        <label class="alta-toggle-pill danger" for="restringido">
                                            <input type="checkbox" name="restringido" id="restringido">
                                            <span>Restringido</span>
                                        </label>
                                        <label class="alta-toggle-pill danger" for="baja">
                                            <input type="checkbox" name="baja" id="baja">
                                            <span>Baja</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- SECCIÓN 2: DOMICILIO Y CONTACTO -->
                        <div class="alta-card">
                            <div class="alta-card-head">
                                <span class="alta-step-badge">02</span>
                                <h3>Domicilio y Contacto</h3>
                            </div>
                            <div class="alta-grid">
                                <div class="alta-field ag-2">
                                    <label>Tipo Vía</label>
                                    <select name="tipo_via">
                                        <option>Calle</option>
                                        <option>Avenida</option>
                                        <option>Plaza</option>
                                        <option>Carretera</option>
                                        <option>Paseo</option>
                                    </select>
                                </div>
                                <div class="alta-field ag-4">
                                    <label>Nombre de la Vía</label>
                                    <input type="text" name="nombre_via" placeholder="Ej: Gran Vía">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Tipo Nº</label>
                                    <select name="tipo_num">
                                        <option>Número</option>
                                        <option>Kilómetro</option>
                                        <option>Sin Número</option>
                                    </select>
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Nº</label>
                                    <input type="text" name="num_domicilio" placeholder="Ej: 14">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Calificador</label>
                                    <select name="calificador">
                                        <option value="">Ninguno</option>
                                        <option>Bis</option>
                                        <option>Duplicado</option>
                                        <option>Moderno</option>
                                    </select>
                                </div>

                                <div class="alta-field ag-2">
                                    <label>Bloque</label>
                                    <input type="text" name="bloque">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Portal</label>
                                    <input type="text" name="portal">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Escalera</label>
                                    <input type="text" name="escalera">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Planta</label>
                                    <input type="text" name="planta">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Puerta</label>
                                    <input type="text" name="puerta">
                                </div>
                                <div class="alta-field ag-2">
                                    <label>Complemento</label>
                                    <input type="text" name="complemento">
                                </div>

                                <div class="alta-field ag-2">
                                    <label>Código Postal</label>
                                    <input type="text" name="cp" placeholder="Ej: 18001">
                                </div>
                                <div class="alta-field ag-5">
                                    <label>Localidad</label>
                                    <input type="text" name="localidad" placeholder="Ej: Granada">
                                </div>
                                <div class="alta-field ag-5">
                                    <label>Provincia</label>
                                    <select name="provincia">
                                        <option value="">Seleccione provincia...</option>
                                        <?php foreach ($provincias as $p): ?>
                                            <option value="<?= htmlspecialchars($p) ?>"><?= htmlspecialchars($p) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="alta-field ag-3">
                                    <label>Teléfono</label>
                                    <input type="text" name="telefono" placeholder="Ej: 600123456">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Móvil / Empresa</label>
                                    <input type="text" name="telefono_empresa" placeholder="Opcional">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Email Principal</label>
                                    <input type="email" name="email" placeholder="alumno@correo.com">
                                </div>
                                <div class="alta-field ag-3">
                                    <label>Email Secundario</label>
                                    <input type="email" name="email_2" placeholder="Opcional">
                                </div>
                            </div>
                        </div>

                        <!-- SECCIÓN 3: PLATAFORMA MOODLE -->
                        <div class="alta-card moodle-accent">
                            <div class="alta-card-head">
                                <span class="alta-step-badge">03</span>
                                <h3>Configuración Aula Virtual (Moodle)</h3>
                            </div>
                            <div class="alta-grid" style="align-items: end;">
                                <div class="alta-field ag-4">
                                    <label>Usuario Plataforma</label>
                                    <input type="text" name="plat_usuario" placeholder="Automático si se deja vacío">
                                </div>
                                <div class="alta-field ag-4">
                                    <label>Contraseña Plataforma</label>
                                    <input type="text" name="plat_clave" placeholder="Automática segura si se deja vacía">
                                </div>
                                <div class="alta-field ag-4">
                                    <label>Notificación</label>
                                    <label class="alta-toggle-pill primary" for="enviar_emails" style="width:100%; justify-content:center; min-height:42px; box-sizing:border-box;">
                                        <input type="checkbox" name="enviar_emails" id="enviar_emails" checked>
                                        <span>Notificar claves por email</span>
                                    </label>
                                </div>
                            </div>
                            <p class="alta-hint">💡 Si no indicas usuario o contraseña, se generarán automáticamente según el DNI cumpliendo la política de seguridad de Moodle (mín. 8 caracteres, mayúscula, minúscula, número y símbolo).</p>
                        </div>

                        <!-- SECCIÓN 4: INFORMACIÓN LABORAL Y OBSERVACIONES -->
                        <div class="alta-card">
                            <div class="alta-card-head">
                                <span class="alta-step-badge">04</span>
                                <h3>Información Laboral y Adicional</h3>
                            </div>
                            <div class="alta-grid">
                                <div class="alta-field ag-6">
                                    <label>Última Empresa</label>
                                    <select name="ultima_empresa_id">
                                        <option value="">Seleccione empresa...</option>
                                        <?php foreach ($empresas as $e): ?>
                                            <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="alta-field ag-6">
                                    <label>Centro de Trabajo</label>
                                    <input type="text" name="centro_trabajo" placeholder="Nombre o sede del centro">
                                </div>
                                <div class="alta-field ag-12">
                                    <label>Observaciones</label>
                                    <textarea name="observaciones" rows="3" placeholder="Anotaciones internas sobre el alumno..."></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- BOTÓN SUBMIT -->
                        <div class="alta-footer">
                            <div style="font-size: 0.82rem; color: var(--v2-muted, #64748b);">
                                Se guardará el alumno en la intranet y se aprovisionará automáticamente en Moodle.
                            </div>
                            <button type="submit" class="alta-submit-btn">
                                <span>✓</span>
                                <span>Registrar Alumno y Sincronizar Moodle</span>
                            </button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script>
        // Script simple para concatenar domicilio si se desea (sólo si el formulario de registro está presente)
        const regForm = document.querySelector('form[method="POST"]');
        if (regForm) {
            regForm.addEventListener('submit', function() {
                const via = document.querySelector('[name="tipo_via"]').value;
                const nombre = document.querySelector('[name="nombre_via"]').value;
                const num = document.querySelector('[name="num_domicilio"]').value;
                document.getElementById('domicilio_full').value = via + ' ' + nombre + ', ' + num;
            });
        }

        // Sincronizar scroll superior FIJO con el scroll real de la tabla
        (function() {
            const tableResp = document.getElementById('tableResponsive');
            if (!tableResp) return;

            // Crear la barra fija de scroll en el body
            const fixedBar = document.createElement('div');
            fixedBar.id = 'fixedScrollBar';
            const fixedInner = document.createElement('div');
            fixedInner.style.height = '1px';
            fixedBar.appendChild(fixedInner);
            document.body.appendChild(fixedBar);

            // Actualizar posición y tamaño de la barra fija según el contenedor real
            function updateBarGeometry() {
                const rect = tableResp.getBoundingClientRect();
                fixedBar.style.left   = rect.left + 'px';
                fixedBar.style.width  = rect.width + 'px';
                fixedBar.style.top    = '0px';
                // El ancho del contenido desplazable
                const tableEl = tableResp.querySelector('table');
                fixedInner.style.width = (tableEl ? tableEl.scrollWidth : tableResp.scrollWidth) + 'px';
            }

            // Mostrar/ocultar la barra fija según si la tabla está por debajo del viewport
            function onScroll() {
                const rect = tableResp.getBoundingClientRect();
                // Mostrar cuando el borde superior de la tabla sale por arriba del viewport
                // y el borde inferior todavía es visible (tabla en pantalla)
                const tableVisible = rect.bottom > 40;
                const topAboveViewport = rect.top < 0;
                if (topAboveViewport && tableVisible) {
                    updateBarGeometry();
                    fixedBar.classList.add('visible');
                } else {
                    fixedBar.classList.remove('visible');
                }
            }

            // Sincronizar scroll: barra fija -> tabla
            let lockTable = false, lockFixed = false;
            fixedBar.addEventListener('scroll', function() {
                if (lockTable) return;
                lockFixed = true;
                tableResp.scrollLeft = fixedBar.scrollLeft;
                requestAnimationFrame(() => { lockFixed = false; });
            });
            // Sincronizar scroll: tabla -> barra fija
            tableResp.addEventListener('scroll', function() {
                if (lockFixed) return;
                lockTable = true;
                fixedBar.scrollLeft = tableResp.scrollLeft;
                requestAnimationFrame(() => { lockTable = false; });
            });

            updateBarGeometry();
            window.addEventListener('scroll', onScroll, { passive: true });
            window.addEventListener('resize', function() {
                updateBarGeometry();
                onScroll();
            });
        })();
    </script>
</body>
</html>
