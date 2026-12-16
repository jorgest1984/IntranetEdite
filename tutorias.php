<?php
// tutorias.php
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_TUTOR])) {
    header("Location: home.php");
    exit();
}

$active_view = $_GET['view'] ?? 'dashboard';
$error = '';
$success = '';

// Listas para dropdowns (placeholder para la integración futura con DB)
$provincias = [
    "Álava", "Albacete", "Alicante", "Almería", "Asturias", "Ávila", "Badajoz", "Baleares", "Barcelona", "Burgos", "Cáceres", "Cádiz", "Cantabria", "Castellón", "Ciudad Real", "Córdoba", "Coruña (La)", "Cuenca", "Gerona", "Granada", "Guadalajara", "Guipúzcoa", "Huelva", "Huesca", "Jaén", "León", "Lérida", "Lugo", "Madrid", "Málaga", "Murcia", "Navarra", "Orense", "Palencia", "Las Palmas", "Pontevedra", "La Rioja", "Salamanca", "Santa Cruz de Tenerife", "Segovia", "Sevilla", "Soria", "Tarragona", "Teruel", "Toledo", "Valencia", "Valladolid", "Vizcaya", "Zamora", "Zaragoza", "Ceuta", "Melilla"
];
$comerciales = [];
$tutores = [];
$convocatorias = [];
$planes = [];

try {
    $convocatorias = $pdo->query("SELECT id, nombre FROM convocatorias ORDER BY nombre ASC LIMIT 50")->fetchAll();
    
    // Obtener Comerciales (Rol 'Comercial' o buscando por nombre de rol similar)
    $stmtComerciales = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE r.nombre LIKE '%Comercial%' AND u.activo = 1 ORDER BY u.nombre ASC");
    $comerciales = $stmtComerciales->fetchAll();

    // Obtener Tutores (Rol 'Formador' o 'Tutor')
    $stmtTutores = $pdo->query("SELECT u.id, u.nombre, u.apellidos FROM usuarios u JOIN roles r ON u.rol_id = r.id WHERE (r.nombre LIKE '%Formador%' OR r.nombre LIKE '%Tutor%' OR r.nombre LIKE '%Docente%' OR u.rol_id = 3) AND u.activo = 1 ORDER BY u.nombre ASC");
    $tutores = $stmtTutores->fetchAll();

    // Obtener Centros (Tabla empresas)
    $stmtEmpresas = $pdo->query("SELECT id, nombre FROM empresas ORDER BY nombre ASC");
    $centros_db = $stmtEmpresas->fetchAll();

    // Obtener todos los grupos con información completa para el panel y selector
    $stmtAllGrupos = $pdo->query("
        SELECT g.id, g.numero_grupo, g.fecha_inicio, g.fecha_fin, g.expediente, g.tutor_id,
               af.id as accion_id,
               COALESCE(NULLIF(TRIM(af.titulo), ''), cu.nombre_largo, cu.nombre_corto, 'Curso sin título') as curso_titulo,
               COALESCE(NULLIF(TRIM(af.num_accion), ''), 'S/N') as num_accion,
               COALESCE(NULLIF(TRIM(p.codigo), ''), p.nombre, '') as plan_nombre,
               COALESCE(NULLIF(TRIM(conv.codigo_expediente), ''), conv.nombre, '') as expediente_convocatoria,
               COALESCE(CONCAT(u.nombre, ' ', u.apellidos), 'Sin tutor asignado') as tutor_nombre,
               (SELECT COUNT(*) FROM matriculas m WHERE m.grupo_id = g.id) as num_alumnos,
               (SELECT COUNT(*) FROM tutorias_seguimiento ts JOIN matriculas m ON ts.alumno_id = m.alumno_id WHERE m.grupo_id = g.id AND (ts.curso_id = af.id OR (af.curso_id > 0 AND ts.curso_id = af.curso_id) OR (g.curso_id > 0 AND ts.curso_id = g.curso_id))) as num_tutorias
        FROM grupos g
        LEFT JOIN acciones_formativas af ON g.accion_id = af.id
        LEFT JOIN cursos cu ON (g.curso_id = cu.id OR af.curso_id = cu.id)
        LEFT JOIN planes p ON af.plan_id = p.id
        LEFT JOIN convocatorias conv ON p.convocatoria_id = conv.id
        LEFT JOIN usuarios u ON g.tutor_id = u.id
        WHERE (g.fecha_inicio IS NOT NULL AND g.fecha_inicio != '' AND g.fecha_inicio != '0000-00-00')
           OR (SELECT COUNT(*) FROM matriculas m WHERE m.grupo_id = g.id) > 0
        ORDER BY 
           CASE 
             WHEN CURDATE() BETWEEN g.fecha_inicio AND g.fecha_fin THEN 1
             WHEN CURDATE() <= g.fecha_inicio THEN 2
             ELSE 3
           END ASC,
           g.fecha_inicio DESC,
           g.id DESC
    ");
    $todos_los_grupos = $stmtAllGrupos->fetchAll(PDO::FETCH_ASSOC);

    // Contadores para filtros de grupos
    $total_grupos_count = count($todos_los_grupos);
    $grupos_en_curso_count = 0;
    $grupos_proximos_count = 0;
    $grupos_finalizados_count = 0;
    $today_str = date('Y-m-d');

    foreach ($todos_los_grupos as &$tg_item) {
        $fi = $tg_item['fecha_inicio'];
        $ff = $tg_item['fecha_fin'];
        if (!empty($fi) && !empty($ff)) {
            if ($today_str >= $fi && $today_str <= $ff) {
                $tg_item['estado_calculado'] = 'en_curso';
                $grupos_en_curso_count++;
            } elseif ($today_str < $fi) {
                $tg_item['estado_calculado'] = 'proximo';
                $grupos_proximos_count++;
            } else {
                $tg_item['estado_calculado'] = 'finalizado';
                $grupos_finalizados_count++;
            }
        } else {
            $tg_item['estado_calculado'] = 'finalizado';
            $grupos_finalizados_count++;
        }
    }
    unset($tg_item);

    // Gestión del Grupo Seleccionado
    $grupo_id = isset($_GET['grupo_id']) ? intval($_GET['grupo_id']) : 0;
    $accion_id = isset($_GET['accion_id']) ? intval($_GET['accion_id']) : 0;
    $grupo_info = null;
    $alumnos_grupo = [];
    $tutorias_grupo_count = 0;

    // Si no viene grupo_id pero viene cod_grupo o numero_grupo y accion
    if (!$grupo_id && !empty($_GET['grupo']) && !empty($_GET['accion'])) {
        $stmtFindG = $pdo->prepare("
            SELECT g.id 
            FROM grupos g 
            JOIN acciones_formativas af ON g.accion_id = af.id 
            WHERE (g.numero_grupo = ? OR g.id = ?) AND (af.num_accion = ? OR af.abreviatura = ?)
            LIMIT 1
        ");
        $stmtFindG->execute([$_GET['grupo'], $_GET['grupo'], $_GET['accion'], $_GET['accion']]);
        $grupo_id = (int)$stmtFindG->fetchColumn() ?: 0;
    }

    if ($grupo_id) {
        $stmtG = $pdo->prepare("
            SELECT g.*, 
                   af.id as accion_id, 
                   COALESCE(NULLIF(af.curso_id, 0), NULLIF(g.curso_id, 0), cu.id, 0) as curso_base_id,
                   COALESCE(NULLIF(TRIM(af.num_accion), ''), 'S/N') as num_accion,
                   COALESCE(NULLIF(TRIM(af.titulo), ''), cu.nombre_largo, cu.nombre_corto, 'Curso sin título') as curso_titulo,
                   af.abreviatura as curso_codigo,
                   p.id as plan_id, p.nombre as plan_nombre, p.codigo as plan_codigo,
                   c.id as convocatoria_id, c.nombre as convocatoria_nombre, c.codigo_expediente as expediente_convocatoria,
                   u.nombre as tutor_nombre, u.apellidos as tutor_apellidos, u.email as tutor_email
            FROM grupos g
            LEFT JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos cu ON (g.curso_id = cu.id OR af.curso_id = cu.id)
            LEFT JOIN planes p ON af.plan_id = p.id
            LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
            LEFT JOIN usuarios u ON g.tutor_id = u.id
            WHERE g.id = ?
        ");
        $stmtG->execute([$grupo_id]);
        $grupo_info = $stmtG->fetch(PDO::FETCH_ASSOC);

        if ($grupo_info) {
            $accion_id = (int)$grupo_info['accion_id'];

            $curso_base_id = (int)($grupo_info['curso_base_id'] ?? 0);
            if ($curso_base_id <= 0) {
                $curso_base_id = $accion_id;
            }

            // Alumnos matriculados en este grupo
            $stmtAl = $pdo->prepare("
                SELECT m.id as matricula_id, m.fecha_matricula as fecha_matriculacion, m.estado, m.diploma_entregado, m.diploma_tipo,
                       COALESCE(m.llamada_inicio, 0) as llamada_inicio,
                       COALESCE(m.llamada_mitad, 0) as llamada_mitad,
                       COALESCE(m.llamada_7dias, 0) as llamada_7dias,
                       COALESCE(m.llamada_cierre, 0) as llamada_cierre,
                       COALESCE(m.envio_claves, 0) as envio_claves,
                       COALESCE(m.conectado, 0) as conectado,
                       a.id as alumno_id, a.nombre, a.primer_apellido, a.segundo_apellido, a.dni, a.email, a.telefono,
                       COALESCE(e.nombre, a.empresa_razon_social, '--') as empresa_nombre,
                       (SELECT MAX(CONCAT(ts.fecha, ' ', ts.hora)) FROM tutorias_seguimiento ts WHERE ts.alumno_id = a.id AND (ts.curso_id = ? OR ts.curso_id = ?)) as ultima_tutoria,
                       (SELECT COUNT(*) FROM tutorias_seguimiento ts WHERE ts.alumno_id = a.id AND (ts.curso_id = ? OR ts.curso_id = ?)) as total_tutorias_alumno
                FROM matriculas m
                JOIN alumnos a ON m.alumno_id = a.id
                LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
                WHERE m.grupo_id = ?
                ORDER BY a.primer_apellido ASC, a.segundo_apellido ASC, a.nombre ASC
            ");
            $stmtAl->execute([$accion_id, $curso_base_id, $accion_id, $curso_base_id, $grupo_id]);
            $alumnos_grupo = $stmtAl->fetchAll(PDO::FETCH_ASSOC);

            // Conteo total de tutorías del grupo
            $stmtCountTut = $pdo->prepare("
                SELECT COUNT(*) 
                FROM tutorias_seguimiento ts
                JOIN matriculas m ON m.alumno_id = ts.alumno_id
                WHERE (ts.curso_id = ? OR ts.curso_id = ?) AND m.grupo_id = ?
            ");
            $stmtCountTut->execute([$accion_id, $curso_base_id, $grupo_id]);
            $tutorias_grupo_count = (int)$stmtCountTut->fetchColumn();

            // Estadísticas y progreso de cobertura de etapas
            $total_alumnos = count($alumnos_grupo);
            $cnt_inicio = 0;
            $cnt_mitad = 0;
            $cnt_7dias = 0;
            $cnt_cierre = 0;
            $cnt_sin_campus = 0;

            foreach ($alumnos_grupo as $al) {
                if (!empty($al['llamada_inicio'])) $cnt_inicio++;
                if (!empty($al['llamada_mitad'])) $cnt_mitad++;
                if (!empty($al['llamada_7dias'])) $cnt_7dias++;
                if (!empty($al['llamada_cierre'])) $cnt_cierre++;
                if (empty($al['conectado'])) $cnt_sin_campus++;
            }

            $pct_inicio = $total_alumnos > 0 ? round(($cnt_inicio / $total_alumnos) * 100) : 0;
            $pct_mitad = $total_alumnos > 0 ? round(($cnt_mitad / $total_alumnos) * 100) : 0;
            $pct_7dias = $total_alumnos > 0 ? round(($cnt_7dias / $total_alumnos) * 100) : 0;
            $pct_cierre = $total_alumnos > 0 ? round(($cnt_cierre / $total_alumnos) * 100) : 0;

            // Fechas y tiempo transcurrido
            $f_inicio_str = $grupo_info['fecha_inicio'] ?? '';
            $f_fin_str = $grupo_info['fecha_fin'] ?? '';
            $dias_totales = 0;
            $dias_transcurridos = 0;
            $pct_transcurrido = 0;
            $curso_finalizado = false;
            $dias_desde_inicio = 0;

            if (!empty($f_inicio_str) && !empty($f_fin_str)) {
                $fi = new DateTime($f_inicio_str);
                $ff = new DateTime($f_fin_str);
                $now = new DateTime();
                $fi->setTime(0,0,0);
                $ff->setTime(23,59,59);
                $now->setTime(12,0,0);

                $dias_totales = max(1, $fi->diff($ff)->days + 1);

                if ($now > $ff) {
                    $dias_transcurridos = $dias_totales;
                    $pct_transcurrido = 100;
                    $curso_finalizado = true;
                    $dias_desde_inicio = $fi->diff($now)->days;
                } elseif ($now < $fi) {
                    $dias_transcurridos = 0;
                    $pct_transcurrido = 0;
                    $dias_desde_inicio = 0;
                } else {
                    $dias_transcurridos = max(0, $fi->diff($now)->days + 1);
                    $pct_transcurrido = min(100, round(($dias_transcurridos / $dias_totales) * 100));
                    $dias_desde_inicio = $dias_transcurridos;
                }
            }
        }
    }

    // Carga de llamadas y seguimientos (Siempre disponible en el grupo seleccionado)
    $llamadas = [];
    if ($grupo_id && $grupo_info) {
        $stmtLlamadasG = $pdo->prepare("
            SELECT ts.*, 
                   a.nombre as alumno_nombre, a.primer_apellido as alumno_apellido, a.segundo_apellido as alumno_segundo_apellido, a.dni as alumno_dni,
                   u.nombre as tutor_nombre, u.apellidos as tutor_apellidos,
                   COALESCE(e.nombre, ts.empresa, a.empresa_razon_social, '--') as empresa_nombre,
                   ? as curso_nombre
            FROM tutorias_seguimiento ts
            JOIN alumnos a ON ts.alumno_id = a.id
            JOIN matriculas m ON m.alumno_id = a.id
            LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
            LEFT JOIN usuarios u ON ts.usuario_id = u.id
            WHERE (ts.curso_id = ? OR ts.curso_id = ?) AND m.grupo_id = ?
            ORDER BY ts.fecha DESC, ts.hora DESC
        ");
        $stmtLlamadasG->execute([$grupo_info['curso_titulo'], $accion_id, $curso_base_id, $grupo_id]);
        $llamadas = $stmtLlamadasG->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($active_view === 'llamadas') {
        if (isset($_GET['fecha_desde']) || isset($_GET['nombre']) || isset($_GET['apellidos']) || isset($_GET['forma'])) {
            $where = ["1=1"];
            $params = [];
            if (!empty($_GET['fecha_desde'])) { $where[] = "fecha >= ?"; $params[] = $_GET['fecha_desde']; }
            if (!empty($_GET['fecha_hasta'])) { $where[] = "fecha <= ?"; $params[] = $_GET['fecha_hasta']; }
            if (!empty($_GET['nombre'])) { $where[] = "a.nombre LIKE ?"; $params[] = "%".$_GET['nombre']."%"; }
            if (!empty($_GET['apellidos'])) { $where[] = "a.primer_apellido LIKE ?"; $params[] = "%".$_GET['apellidos']."%"; }
            if (!empty($_GET['empresa'])) { $where[] = "(ts.empresa LIKE ? OR e.nombre LIKE ?)"; $params[] = "%".$_GET['empresa']."%"; $params[] = "%".$_GET['empresa']."%"; }
            if (!empty($_GET['usuario_id'])) { $where[] = "ts.usuario_id = ?"; $params[] = $_GET['usuario_id']; }
            if (!empty($_GET['motivo'])) { $where[] = "ts.motivo = ?"; $params[] = $_GET['motivo']; }
            if (!empty($_GET['forma'])) { $where[] = "ts.forma = ?"; $params[] = $_GET['forma']; }

            $sql = "SELECT ts.*, a.nombre as alumno_nombre, a.primer_apellido as alumno_apellido, COALESCE(e.nombre, ts.empresa, a.empresa_razon_social, '--') as empresa_nombre, c.nombre as curso_nombre
                    FROM tutorias_seguimiento ts
                    LEFT JOIN alumnos a ON ts.alumno_id = a.id
                    LEFT JOIN matriculas m ON m.alumno_id = a.id
                    LEFT JOIN empresas e ON a.ultima_empresa_id = e.id
                    LEFT JOIN cursos c ON ts.curso_id = c.id
                    WHERE " . implode(" AND ", $where) . " ORDER BY ts.fecha DESC, ts.hora DESC LIMIT 100";
            $stmtS = $pdo->prepare($sql);
            $stmtS->execute($params);
            $llamadas = $stmtS->fetchAll();
        }
    }

} catch (Exception $e) {}

$current_page = 'tutorias.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tutorías - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        :root {
            --primary-color: #006ce4;
            --primary-hover: #0056b3;
            --accent-blue: #0ea5e9;
            --text-color: #0f172a;
            --text-muted: #64748b;
            --border-color: rgba(0, 108, 228, 0.08);
            --card-shadow: 0 4px 20px rgba(0, 0, 0, 0.02);
            --title-red: #b91c1c;
        }

        .main-content {
            padding: 2rem !important;
            max-width: 1600px;
        }

        /* Premium Card / Panel */
        .card-premium {
            background: #ffffff;
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: var(--card-shadow);
        }

        .card-header-premium {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 1rem;
            margin-bottom: 1.5rem;
        }

        .card-header-premium h2 {
            margin: 0;
            font-size: 1.1rem;
            font-weight: 800;
            color: var(--primary-color);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        /* Form elements matching premium spec */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: 1.25rem;
            margin-bottom: 1rem;
        }

        .form-group-custom {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }

        /* Grid Column Spans */
        .span-1 { grid-column: span 1; }
        .span-2 { grid-column: span 2; }
        .span-3 { grid-column: span 3; }
        .span-4 { grid-column: span 4; }
        .span-5 { grid-column: span 5; }
        .span-6 { grid-column: span 6; }
        .span-7 { grid-column: span 7; }
        .span-8 { grid-column: span 8; }
        .span-9 { grid-column: span 9; }
        .span-10 { grid-column: span 10; }
        .span-11 { grid-column: span 11; }
        .span-12 { grid-column: span 12; }

        @media (max-width: 1024px) {
            .form-grid { grid-template-columns: repeat(6, 1fr); }
            .span-4 { grid-column: span 3; }
            .span-3 { grid-column: span 3; }
            .span-2 { grid-column: span 3; }
        }

        @media (max-width: 640px) {
            .form-grid { grid-template-columns: 1fr; }
            .span-1, .span-2, .span-3, .span-4, .span-5, .span-6, .span-7, .span-8, .span-9, .span-10, .span-11, .span-12 { grid-column: span 1 / -1; }
        }

        .form-section-divider {
            grid-column: span 12;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--primary-color);
            border-bottom: 1px dashed var(--border-color);
            padding-bottom: 0.35rem;
            margin-top: 0.75rem;
            display: flex;
            align-items: center;
            gap: 0.4rem;
        }

        .form-group-custom label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
        }

        .form-group-custom label.label-red {
            color: #ef4444 !important;
        }

        .form-control-edit {
            padding: 0.5rem 0.75rem;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            font-size: 0.85rem;
            background: rgba(248, 250, 252, 0.8);
            color: var(--text-color);
            outline: none;
            transition: all 0.2s ease;
            width: 100%;
            box-sizing: border-box;
            height: 38px;
        }

        .form-control-edit:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(0, 108, 228, 0.12);
            background: #fff;
        }

        select.form-control-edit {
            -webkit-appearance: none;
            -moz-appearance: none;
            appearance: none;
            background-image: url("data:image/svg+xml;utf8,<svg fill='%23475569' height='24' viewBox='0 0 24 24' width='24' xmlns='http://www.w3.org/2000/svg'><path d='M7 10l5 5 5-5z'/><path d='M0 0h24v24H0z' fill='none'/></svg>") !important;
            background-repeat: no-repeat !important;
            background-position: right 0.75rem center !important;
            background-size: 1.25rem !important;
            padding-right: 2.5rem !important;
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.6rem 1.25rem;
            font-size: 0.85rem;
            font-weight: 700;
            border-radius: 8px;
            border: 1px solid transparent;
            cursor: pointer;
            transition: all 0.2s ease;
            height: 38px;
            box-sizing: border-box;
            text-decoration: none;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--primary-color), var(--primary-hover));
            color: #fff;
            box-shadow: 0 4px 12px rgba(0, 108, 228, 0.15);
        }

        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(0, 108, 228, 0.25);
        }

        .btn-secondary {
            background: #f1f5f9;
            color: var(--text-color);
            border-color: #cbd5e1;
        }

        .btn-secondary:hover {
            background: #e2e8f0;
            transform: translateY(-1px);
        }

        /* Action Bar for Tutorias */
        .action-bar {
            display: flex;
            gap: 0.75rem;
            flex-wrap: wrap;
            background: var(--glass-bg);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            padding: 1.25rem;
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            margin-bottom: 2.5rem;
            box-shadow: var(--glass-shadow);
        }

        .action-bar .btn-action {
            padding: 0.7rem 1.25rem;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--sidebar-text);
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            display: inline-flex;
            align-items: center;
            gap: 0.6rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.03);
            height: 42px;
            box-sizing: border-box;
        }

        .action-bar .btn-action i {
            font-size: 0.95rem;
            color: var(--primary-color);
            transition: transform 0.3s ease;
        }

        .action-bar .btn-action:hover {
            color: var(--primary-color);
            border-color: var(--primary-hover);
            background: #eff6ff;
            transform: translateY(-2px);
            box-shadow: 0 10px 15px -3px rgba(0, 108, 228, 0.1);
        }

        .action-bar .btn-action:hover i {
            transform: scale(1.15) rotate(5deg);
        }

        .action-bar .btn-action.active-btn {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-hover) 100%);
            color: #ffffff !important;
            border-color: transparent;
            box-shadow: 0 8px 20px rgba(0, 108, 228, 0.25);
        }

        .action-bar .btn-action.active-btn i {
            color: #ffffff !important;
        }

        /* Premium Table dense */
        .table-premium {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 0.78rem;
            text-align: left;
        }

        .table-premium th {
            background: #f8fafc;
            padding: 0.75rem 1rem;
            color: #334155;
            font-weight: 700;
            border-bottom: 2px solid #e2e8f0;
            border-top: 1px solid var(--border-color);
            white-space: nowrap;
        }

        .table-premium th .sort-icon {
            display: inline-flex;
            align-items: center;
            margin-right: 4px;
            vertical-align: middle;
            color: var(--primary-color);
        }

        .table-premium td {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #f1f5f9;
            color: var(--text-color);
            vertical-align: middle;
            background-color: #ffffff;
            white-space: nowrap;
        }

        .table-premium tr:hover td {
            background-color: #f8fafc;
        }

        .table-premium tr:last-child td {
            border-bottom: none;
        }

        /* Custom Scrollbar for Results Table & Super Table */
        .table-responsive::-webkit-scrollbar,
        #superTableResponsive::-webkit-scrollbar,
        #topFullScrollBar::-webkit-scrollbar,
        #bottomFullScrollBar::-webkit-scrollbar {
            height: 14px;
            width: 14px;
        }

        .table-responsive::-webkit-scrollbar-track,
        #superTableResponsive::-webkit-scrollbar-track,
        #topFullScrollBar::-webkit-scrollbar-track,
        #bottomFullScrollBar::-webkit-scrollbar-track {
            background: #e2e8f0;
            border-radius: 9999px;
        }

        .table-responsive::-webkit-scrollbar-thumb,
        #superTableResponsive::-webkit-scrollbar-thumb,
        #topFullScrollBar::-webkit-scrollbar-thumb,
        #bottomFullScrollBar::-webkit-scrollbar-thumb {
            background: #0284c7;
            border-radius: 9999px;
            border: 2px solid #e2e8f0;
        }

        .table-responsive::-webkit-scrollbar-thumb:hover,
        #superTableResponsive::-webkit-scrollbar-thumb:hover,
        #topFullScrollBar::-webkit-scrollbar-thumb:hover,
        #bottomFullScrollBar::-webkit-scrollbar-thumb:hover {
            background: #0369a1;
        }
        
        .dark-theme .table-responsive::-webkit-scrollbar-thumb,
        .dark-theme #superTableResponsive::-webkit-scrollbar-thumb,
        .dark-theme #topFullScrollBar::-webkit-scrollbar-thumb,
        .dark-theme #bottomFullScrollBar::-webkit-scrollbar-thumb {
            background: #38bdf8;
            border-color: #0f172a;
        }
        
        .dark-theme .table-responsive::-webkit-scrollbar-thumb:hover,
        .dark-theme #superTableResponsive::-webkit-scrollbar-thumb:hover,
        .dark-theme #topFullScrollBar::-webkit-scrollbar-thumb:hover,
        .dark-theme #bottomFullScrollBar::-webkit-scrollbar-thumb:hover {
            background: #7dd3fc;
        }

        /* Columna Alumno Sticky (Fijada a la izquierda durante el scroll lateral) */
        .col-sticky-alumno {
            position: sticky !important;
            left: 0 !important;
            background-color: #ffffff !important;
            z-index: 8 !important;
            box-shadow: 4px 0 12px -2px rgba(15, 23, 42, 0.15) !important;
            border-right: 2px solid #cbd5e1 !important;
        }
        thead th.col-sticky-alumno {
            z-index: 18 !important;
            background-color: #f8fafc !important;
            border-right: 2px solid #cbd5e1 !important;
        }
        tr.alumno-row:hover td.col-sticky-alumno {
            background-color: #f1f5f9 !important;
        }
        .dark-theme th.col-sticky-alumno {
            background-color: #1e293b !important;
            border-right: 2px solid #475569 !important;
        }
        .dark-theme td.col-sticky-alumno {
            background-color: #0f172a !important;
            border-right: 2px solid #475569 !important;
        }
        .dark-theme tr.alumno-row:hover td.col-sticky-alumno {
            background-color: #1e293b !important;
        }

        /* Estilos de pastillas de filtro del historial */
        .hist-filter-pill {
            background: #ffffff;
            color: #475569;
            border: 1.5px solid #cbd5e1;
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .hist-filter-pill:hover {
            border-color: #0284c7;
            color: #0284c7;
        }
        .hist-filter-pill.active {
            background: #0f172a;
            color: #ffffff;
            border-color: #0f172a;
        }

        /* Estilos barras de scroll */
        #topFullScrollBar::-webkit-scrollbar,
        #bottomFullScrollBar::-webkit-scrollbar,
        #superTableResponsive::-webkit-scrollbar {
            height: 12px;
        }
        #topFullScrollBar::-webkit-scrollbar-track,
        #bottomFullScrollBar::-webkit-scrollbar-track,
        #superTableResponsive::-webkit-scrollbar-track {
            background: #e2e8f0;
            border-radius: 6px;
        }
        #topFullScrollBar::-webkit-scrollbar-thumb,
        #bottomFullScrollBar::-webkit-scrollbar-thumb,
        #superTableResponsive::-webkit-scrollbar-thumb {
            background: #0284c7;
            border-radius: 6px;
        }
        #topFullScrollBar::-webkit-scrollbar-thumb:hover,
        #bottomFullScrollBar::-webkit-scrollbar-thumb:hover,
        #superTableResponsive::-webkit-scrollbar-thumb:hover {
            background: #0369a1;
        }

        /* Status colors & Badges */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 8px;
            border-radius: 9999px;
            font-size: 0.72rem;
            font-weight: 600;
        }

        .status-badge.autonomo { background: #ffedd5; color: #b45309; border: 1px solid #fed7aa; }
        .status-badge.desempleado { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .status-badge.suspendido { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        .status-badge.restringido { background: #f3e8ff; color: #6b21a8; border: 1px solid #e9d5ff; }

        .legend-container {
            margin-top: 2rem;
            display: flex;
            flex-wrap: wrap;
            gap: 1.5rem;
            font-size: 0.8rem;
            font-weight: 600;
            padding: 1.25rem;
            background: #fff;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            box-shadow: var(--card-shadow);
        }

        /* Status Header layout */
        .status-header {
            display: flex;
            gap: 10px;
            padding: 1rem;
            flex-wrap: wrap;
            background: rgba(248, 250, 252, 0.5);
            border-bottom: 1px solid var(--border-color);
            border-radius: 12px 12px 0 0;
        }

        .status-box {
            padding: 5px 12px;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
            border: 1px solid rgba(0,0,0,0.04);
        }

        .status-box.bg-orange { background: #ffedd5; color: #ea580c; border-color: #fed7aa; }
        .status-box.bg-cyan { background: #ecfeff; color: #0891b2; border-color: #cffafe; }
        .status-box.bg-pink { background: #fdf2f8; color: #db2777; border-color: #fbcfe8; }
        .status-box.bg-green { background: #f0fdf4; color: #16a34a; border-color: #bbf7d0; }

        /* Super Pantalla Tutorías Styles */
        .stage-card {
            background: #ffffff;
            border-radius: 14px;
            padding: 1.25rem;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.04);
            border: 1px solid #e2e8f0;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            cursor: pointer;
            position: relative;
        }
        .stage-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 20px -3px rgba(15, 23, 42, 0.08);
        }
        .stage-card-1 { border-top: 5px solid #0284c7; }
        .stage-card-2 { border-top: 5px solid #0891b2; }
        .stage-card-3 { border-top: 5px solid #ea580c; }
        .stage-card-4 { border-top: 5px solid #10b981; }

        .btn-whatsapp {
            background: #25d366;
            color: #ffffff !important;
            border: none;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.2s ease;
            box-shadow: 0 2px 6px rgba(37, 211, 102, 0.25);
        }
        .btn-whatsapp:hover {
            background: #128c7e;
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(18, 140, 126, 0.35);
        }
        .btn-call {
            background: #0284c7;
            color: #ffffff;
            border: none;
            padding: 6px 10px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-call:hover {
            background: #0369a1;
            transform: translateY(-1px);
        }
        .filter-pill {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #cbd5e1;
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .filter-pill:hover {
            background: #e2e8f0;
        }
        .filter-pill.active {
            background: #0f172a;
            color: #ffffff;
            border-color: #0f172a;
        }
        .stage-badge {
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 0.72rem;
            font-weight: 700;
            display: inline-block;
            text-align: center;
            min-width: 55px;
        }
        .stage-badge.done {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
        }
        .stage-badge.pending {
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #fde68a;
        }
        .badge-tutorias-count {
            background: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 700;
            text-decoration: none;
            display: inline-block;
        }
        .badge-tutorias-count:hover {
            background: #0284c7;
            color: #ffffff;
        }
        .modal-backdrop-custom {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(4px);
            z-index: 99999;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            box-sizing: border-box;
        }
        .modal-backdrop-custom.show {
            display: flex !important;
        }
        .modal-card-custom,
        .modal-box-custom {
            background: #ffffff;
            border-radius: 16px;
            max-width: 650px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2);
            padding: 1.75rem;
            box-sizing: border-box;
            border: 1px solid #e2e8f0;
        }
        .dropzone-excel {
            border: 2px dashed #0284c7;
            background: #f0f9ff;
            border-radius: 12px;
            padding: 2rem;
            text-align: center;
            cursor: pointer;
            transition: all 0.2s;
        }
        .dropzone-excel:hover {
            background: #e0f2fe;
            border-color: #0369a1;
        }
    </style>
    <!-- SheetJS para importar Excel directamente en el navegador -->
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
</head>
<body>
    <div class="app-container" style="display: flex; min-height: 100vh;">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content" style="flex: 1; overflow-y: auto;">
            
            <!-- ACTION BAR -->
            <div class="action-bar">
                <a href="tutorias.php<?= $grupo_id ? '?grupo_id='.$grupo_id : '' ?>" class="btn-action <?= $active_view == 'dashboard' ? 'active-btn' : '' ?>">
                    <i class="fas fa-users"></i> General
                </a>
                <a href="tutorias.php?view=calcular<?= $grupo_id ? '&grupo_id='.$grupo_id : '' ?>" class="btn-action <?= $active_view == 'calcular' ? 'active-btn' : '' ?>">
                    <i class="fas fa-calculator"></i> Calcular llamadas
                </a>
                <a href="email_masivo.php" class="btn-action <?= ($current_page ?? '') == 'email_masivo.php' ? 'active-btn' : '' ?>">
                    <i class="fas fa-envelope"></i> E-mails masivos
                </a>
                <a href="email_masivo.php?conectados=N&action_type=search" class="btn-action">
                    <i class="fas fa-play"></i> Inicio curso (no conectados)
                </a>
                <a href="email_masivo.php?action_type=search" class="btn-action">
                    <i class="fas fa-adjust"></i> Mitad de curso
                </a>
                <a href="email_masivo.php?action_type=search" class="btn-action">
                    <i class="fas fa-calendar-check"></i> 7 días fin
                </a>
                <a href="<?= $grupo_id ? 'documentacion.php?grupo_id='.$grupo_id : 'documentacion.php' ?>" class="btn-action">
                    <i class="fas fa-file-alt"></i> Documentación <?= $grupo_info ? '(Grupo '.$grupo_info['numero_grupo'].')' : '' ?>
                </a>
                <button type="button" class="btn-action">
                    <i class="fas fa-upload"></i> Subir evals
                </button>
                <button type="button" class="btn-action">
                    <i class="fas fa-print"></i> Imprimir evals
                </button>
                <a href="tutorias.php?view=llamadas<?= $grupo_id ? '&grupo_id='.$grupo_id : '' ?>" class="btn-action <?= $active_view == 'llamadas' ? 'active-btn' : '' ?>">
                    <i class="fas fa-phone-alt"></i> Llamadas seguimiento
                </a>
                <a href="calendario_tutorias.php" class="btn-action <?= ($current_page ?? '') == 'calendario_tutorias.php' ? 'active-btn' : '' ?>">
                    <i class="fas fa-calendar-alt"></i> Calendario de tutorias
                </a>
                <button type="button" onclick="openImportTutoriasModal()" class="btn-action" style="color: #059669; font-weight: 700; border: 1px solid #6ee7b7; background: #f0fdf4; cursor: pointer;">
                    <i class="fa-solid fa-file-excel"></i> Volcar Tutorías (Excel)
                </button>
            </div>

            <?php if ($grupo_info && ($active_view === 'llamadas' || $active_view === 'calcular')): ?>
            <!-- BANNER DEL GRUPO SELECCIONADO -->
            <div class="card-premium" style="background: linear-gradient(135deg, #f0fdf4 0%, #ecfeff 100%); border: 1px solid #6ee7b7; margin-bottom: 1.5rem; padding: 1.5rem; border-radius: 14px; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.08);">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
                    <div>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                            <span style="background: #059669; color: #fff; font-weight: 700; padding: 4px 10px; font-size: 0.82rem; border-radius: 6px;">
                                GRUPO <?= htmlspecialchars($grupo_info['numero_grupo']) ?>
                            </span>
                            <span style="font-size: 0.88rem; font-weight: 700; color: #065f46;">
                                Expediente: <?= htmlspecialchars($grupo_info['expediente'] ?: $grupo_info['expediente_convocatoria']) ?> | Acción <?= htmlspecialchars($grupo_info['num_accion']) ?>
                            </span>
                            <span style="font-size: 0.8rem; background: #e0f2fe; color: #0369a1; padding: 2px 8px; border-radius: 4px; border: 1px solid #bae6fd;">
                                <?= htmlspecialchars($grupo_info['plan_codigo'] ?: $grupo_info['plan_nombre']) ?>
                            </span>
                        </div>
                        <h1 style="margin: 0; font-size: 1.35rem; font-weight: 800; color: #064e3b;">
                            <?= htmlspecialchars($grupo_info['curso_titulo']) ?>
                        </h1>
                        <div style="font-size: 0.88rem; color: #334155; margin-top: 8px; display: flex; gap: 16px; flex-wrap: wrap;">
                            <span><i class="fa-solid fa-chalkboard-user" style="color: #0284c7;"></i> <strong>Tutor/a:</strong> <?= htmlspecialchars(($grupo_info['tutor_nombre'] ?? '') . ' ' . ($grupo_info['tutor_apellidos'] ?? 'Sin asignar')) ?></span>
                            <span><i class="fa-solid fa-calendar-days" style="color: #0284c7;"></i> <strong>Periodo:</strong> <?= $grupo_info['fecha_inicio'] ? date('d/m/Y', strtotime($grupo_info['fecha_inicio'])) : '--' ?> al <?= $grupo_info['fecha_fin'] ? date('d/m/Y', strtotime($grupo_info['fecha_fin'])) : '--' ?></span>
                            <span><i class="fa-solid fa-users" style="color: #0284c7;"></i> <strong>Alumnos:</strong> <span style="font-weight: 700; color: #0284c7;"><?= count($alumnos_grupo) ?></span></span>
                            <span><i class="fa-solid fa-comments" style="color: #059669;"></i> <strong>Tutorías:</strong> <span style="font-weight: 700; color: #059669;"><?= $tutorias_grupo_count ?></span></span>
                        </div>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                        <a href="excel_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" class="btn-action" target="_blank" style="background: #059669; color: white; padding: 10px 18px; border-radius: 8px; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 4px rgba(5,150,105,0.25);">
                            <i class="fa-solid fa-file-excel"></i> Descargar Informe FUNDAE (Excel)
                        </a>
                        <a href="tutorias.php?view=llamadas&grupo_id=<?= $grupo_info['id'] ?>" class="btn-action" style="background: <?= $active_view === 'llamadas' ? '#0369a1' : '#0284c7' ?>; color: white; padding: 10px 16px; border-radius: 8px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fa-solid fa-list-check"></i> <?= $active_view === 'llamadas' ? 'Viendo Llamadas' : 'Ver Llamadas' ?> (<?= $tutorias_grupo_count ?>)
                        </a>
                        <?php if ($active_view === 'llamadas'): ?>
                            <a href="tutorias.php?grupo_id=<?= $grupo_info['id'] ?>" class="btn-action" style="background: #ffffff; color: #475569; border: 1px solid #cbd5e1; padding: 10px 14px; border-radius: 8px; font-weight: 600; text-decoration: none;">
                                <i class="fa-solid fa-users"></i> Ver Alumnos
                            </a>
                        <?php endif; ?>
                        <a href="documentacion.php?grupo_id=<?= $grupo_info['id'] ?>" class="btn-action" style="background: #ffffff; color: #475569; border: 1px solid #cbd5e1; padding: 10px 14px; border-radius: 8px; font-weight: 600; text-decoration: none;">
                            <i class="fa-solid fa-folder-open"></i> Documentación
                        </a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($active_view === 'calcular'): ?>
            <!-- VISTA: CALCULAR LLAMADAS (BUSCADOR AVANZADO v1.5) -->
            <div class="card-premium">
                <div class="card-header-premium">
                    <h2><i class="fas fa-calculator"></i> Calcular llamadas (Buscador Avanzado v1.5)</h2>
                    <button type="button" class="btn btn-secondary" onclick="window.location.href='tutorias.php?view=calcular'" style="height: 32px; padding: 0 12px; font-size: 0.78rem;">Quitar autofiltro</button>
                </div>
                
                <form class="search-form" method="GET" style="padding: 0;">
                    <input type="hidden" name="view" value="calcular">
                    
                    <div class="form-grid">
                        <!-- Section 1: Autofiltros superiores -->
                        <div class="form-section-divider"><i class="fas fa-user-tag"></i> 1. Asignaciones y Autofiltros</div>
                        <div class="form-group-custom span-4">
                            <label>Tutor</label>
                            <select name="tutor" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach ($tutores as $t): ?><option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['nombre'].' '.$t['apellidos']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Solicitante</label>
                            <select name="solicitante" class="form-control-edit">
                                <option value="">---</option>
                                <option value="COMFIA">COMFIA</option>
                                <option value="FED. COM. Y TTE. CCOO MADRID">FED. COM. Y TTE. CCOO MADRID</option>
                                <option value="UGT DE CATALUNYA">UGT DE CATALUNYA</option>
                                <option value="UGT Madrid">UGT Madrid</option>
                                <option value="FETCM-UGT">FETCM-UGT</option>
                                <option value="FETE-UGT">FETE-UGT</option>
                                <option value="FED. NACIONAL DE DETALLISTAS DE FRUTAS Y HORTALIZA">FED. NACIONAL DE DETALLISTAS DE FRUTAS Y HORTALIZA</option>
                                <option value="MARS">MARS</option>
                                <option value="FITAG">FITAG</option>
                                <option value="Comunidad de Madrid">Comunidad de Madrid</option>
                                <option value="FAECTA">FAECTA</option>
                                <option value="UGT Andalucía">UGT Andalucía</option>
                                <option value="FTFE">FTFE</option>
                                <option value="Criteria">Criteria</option>
                                <option value="FSP-UGT Palencia">FSP-UGT Palencia</option>
                                <option value="JUNTA DE CASTILLA Y LEON">JUNTA DE CASTILLA Y LEON</option>
                                <option value="JUNTA DE ANDALUCIA">JUNTA DE ANDALUCIA</option>
                                <option value="CRUZ ROJA ESPAÑOLA">CRUZ ROJA ESPAÑOLA</option>
                                <option value="MARSDIGITAL S.L.">MARSDIGITAL S.L.</option>
                                <option value="FUNDACIÓN PIQUER">FUNDACIÓN PIQUER</option>
                                <option value="Fed. Estatal de servicios - UGT">Fed. Estatal de servicios - UGT</option>
                            </select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Comercial</label>
                            <select name="comercial" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach ($comerciales as $c): ?><option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre'].' '.$c['apellidos']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        
                        <!-- Section 2: Datos Personales -->
                        <div class="form-section-divider"><i class="fas fa-user"></i> 2. Datos del Alumno y Empresa</div>
                        <div class="form-group-custom span-3">
                            <label>Nombre</label>
                            <input type="text" name="nombre" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Apellidos</label>
                            <input type="text" name="apellidos" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>NIF</label>
                            <input type="text" name="nif" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>E-mail</label>
                            <input type="text" name="email" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Teléfono</label>
                            <input type="text" name="telefono" class="form-control-edit">
                        </div>

                        <!-- Ubicación y Empresa -->
                        <div class="form-group-custom span-4">
                            <label>Provincia</label>
                            <select name="provincia" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach($provincias as $p): ?><option value="<?= $p ?>"><?= $p ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Empresa</label>
                            <input type="text" name="empresa" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Colectivo</label>
                            <select name="colectivo" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Régimen general">Régimen general</option>
                                <option value="Autónomo">Autónomo</option>
                                <option value="Desempleado">Desempleado</option>
                            </select>
                        </div>

                        <!-- Section 3: Académico -->
                        <div class="form-section-divider"><i class="fas fa-graduation-cap"></i> 3. Datos de Formación, Grupo y Convocatoria</div>
                        <div class="form-group-custom span-2">
                            <label>Acción</label>
                            <input type="text" name="accion" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Grupo</label>
                            <input type="text" name="grupo" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Curso</label>
                            <input type="text" name="curso" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Grupos en curso</label>
                            <select name="grupos_en_curso" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Cod grupo</label>
                            <input type="text" name="cod_grupo" class="form-control-edit">
                        </div>

                        <!-- Plan y Estado -->
                        <div class="form-group-custom span-4">
                            <label>Convocatoria</label>
                            <select name="convocatoria" class="form-control-edit"><option value="Todas">Todas</option></select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Plan</label>
                            <select name="plan" class="form-control-edit"><option value="">Todos los planes</option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Estado</label>
                            <select name="estado" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Modalidad</label>
                            <select name="modalidad" class="form-control-edit"><option value=""></option></select>
                        </div>

                        <!-- Section 4: Estados Documentales -->
                        <div class="form-section-divider"><i class="fas fa-file-alt"></i> 4. Estados Documentales y Seguimiento</div>
                        <div class="form-group-custom span-2">
                            <label>Entregado mat</label>
                            <select name="entregado" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Horario</label>
                            <input type="text" name="horario" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Conectados</label>
                            <select name="conectados" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Realizó encuesta</label>
                            <select name="encuesta" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Docu alumno pte</label>
                            <select name="docu_alumno_pte" class="form-control-edit"><option value=""></option></select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Docu curso pte</label>
                            <select name="docu_curso_pte" class="form-control-edit"><option value=""></option></select>
                        </div>

                        <!-- Section 5: Fechas v2 -->
                        <div class="form-section-divider"><i class="fas fa-calendar-alt"></i> 5. Filtros por Rangos de Fechas</div>
                        <div class="form-group-custom span-3">
                            <label>Inicio desde / hasta</label>
                            <div style="display: flex; gap: 5px;">
                                <input type="text" name="inicio_desde" class="form-control-edit" placeholder="Desde" style="flex: 1;">
                                <input type="text" name="inicio_hasta" class="form-control-edit" placeholder="Hasta" style="flex: 1;">
                            </div>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>25% desde / hasta</label>
                            <div style="display: flex; gap: 5px;">
                                <input type="text" name="pct25_desde" class="form-control-edit" placeholder="Desde" style="flex: 1;">
                                <input type="text" name="pct25_hasta" class="form-control-edit" placeholder="Hasta" style="flex: 1;">
                            </div>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Mitad desde / hasta</label>
                            <div style="display: flex; gap: 5px;">
                                <input type="text" name="mitad_desde" class="form-control-edit" placeholder="Desde" style="flex: 1;">
                                <input type="text" name="mitad_hasta" class="form-control-edit" placeholder="Hasta" style="flex: 1;">
                            </div>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Fin desde / hasta</label>
                            <div style="display: flex; gap: 5px;">
                                <input type="text" name="fin_desde" class="form-control-edit" placeholder="Desde" style="flex: 1;">
                                <input type="text" name="fin_hasta" class="form-control-edit" placeholder="Hasta" style="flex: 1;">
                            </div>
                        </div>

                        <!-- Section 6: Checkboxes / Toggles -->
                        <div class="form-section-divider"><i class="fas fa-exclamation-triangle"></i> 6. Alertas y Excepciones</div>
                        <div class="form-group-custom span-4" style="flex-direction: row; align-items: center; gap: 8px; padding-top: 5px;">
                            <input type="checkbox" name="eval_hechas_sin_subir" id="eval_no_sub" style="width: 17px; height: 17px;">
                            <label for="eval_no_sub" style="cursor: pointer; margin: 0; color: #ef4444; font-weight: bold;">Evals hechas sin subir</label>
                        </div>
                        <div class="form-group-custom span-4" style="flex-direction: row; align-items: center; gap: 8px; padding-top: 5px;">
                            <input type="checkbox" name="no_conec_15" id="no_conec_15" style="width: 17px; height: 17px;">
                            <label for="no_conec_15" style="cursor: pointer; margin: 0; color: #ef4444; font-weight: bold;">No conectados antes del 15%</label>
                        </div>
                        <div class="form-group-custom span-4" style="flex-direction: row; align-items: center; gap: 8px; padding-top: 5px;">
                            <input type="checkbox" name="no_conec_25" id="no_conec_25" style="width: 17px; height: 17px;">
                            <label for="no_conec_25" style="cursor: pointer; margin: 0; color: #ef4444; font-weight: bold;">No conectados antes del 25%</label>
                        </div>
                    </div>

                    <div style="text-align: center; margin-top: 2rem; display: flex; justify-content: center; gap: 0.75rem;">
                        <button type="submit" class="btn btn-primary" style="padding: 0 2.5rem; height: 42px;"><i class="fas fa-search"></i> Buscar</button>
                        <button type="reset" class="btn btn-secondary" style="padding: 0 1.5rem; height: 42px;"><i class="fas fa-undo"></i> Limpiar filtros</button>
                    </div>
                </form>
            </div>
            
            <!-- RESULTADOS: RELACION DE CURSOS (27 COLUMNAS) -->
            <div class="card-premium" style="margin-top: 20px;">
                <div class="card-header-premium">
                    <h2><i class="fas fa-list-alt"></i> Relación de Cursos</h2>
                    <div style="font-size: 0.85rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                        <input type="checkbox" id="ord_mult_1" style="width: 16px; height: 16px;">
                        <label for="ord_mult_1" style="color: var(--text-muted); cursor: pointer;">Ordenar múltiple</label>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table-premium" style="min-width: 2500px;">
                        <thead>
                            <tr style="background: #eff6ff;">
                                <th><span class="sort-icon">⬇</span>Plan</th>
                                <th><span class="sort-icon">⬇</span>Ac/Gr</th>
                                <th><span class="sort-icon">⬇</span>Curso</th>
                                <th><span class="sort-icon">⬇</span>Alumno</th>
                                <th><span class="sort-icon">⬇</span>NIF</th>
                                <th><span class="sort-icon">⬇</span>Empresa</th>
                                <th><span class="sort-icon">⬇</span>Fecha ins</th>
                                <th><span class="sort-icon">⬇</span>Inicio</th>
                                <th><span class="sort-icon">⬇</span>25%</th>
                                <th><span class="sort-icon">⬇</span>Mitad</th>
                                <th><span class="sort-icon">⬇</span>Fin</th>
                                <th><span class="sort-icon">⬇</span>Estado</th>
                                <th><span class="sort-icon">⬇</span>Ult Fecha Mat.</th>
                                <th><span class="sort-icon">⬇</span>Ultima conex</th>
                                <th style="color: var(--title-red); background: #fee2e2;"><span class="sort-icon">⬇</span>Fecha ult. llam.</th>
                                <th><span class="sort-icon">⬇</span>Eval N</th>
                                <th><span class="sort-icon">⬇</span>Eval I</th>
                                <th><span class="sort-icon">⬇</span>Eval F</th>
                                <th><span class="sort-icon">⬇</span>Fecha final. alumno</th>
                                <th><span class="sort-icon">⬇</span>Doc conexión</th>
                                <th><span class="sort-icon">⬇</span>Encu</th>
                                <th><span class="sort-icon">⬇</span>Dipl</th>
                                <th><span class="sort-icon">⬇</span>Fecha Dipl.</th>
                                <th><span class="sort-icon">⬇</span>Doc inic. pte</th>
                                <th><span class="sort-icon">⬇</span>Datos ptes</th>
                                <th><span class="sort-icon">⬇</span>Docu alumno pte</th>
                                <th><span class="sort-icon">⬇</span>Docu curso pte</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td colspan="27" style="text-align: center; padding: 3rem; color: #94a3b8; font-style: italic;">
                                    Realice una búsqueda para generar resultados.
                                </td>
                            </tr>
                         <!-- LEYENDAS Y EXPORTACIÓN -->
            <div class="legend-container">
                <div style="display: flex; align-items: center; gap: 6px;"><span class="status-badge autonomo">Autónom@</span></div>
                <div style="display: flex; align-items: center; gap: 6px;"><span class="status-badge desempleado">Desemplead@</span></div>
                <div style="display: flex; align-items: center; gap: 6px;"><span class="status-badge suspendido">Suspendid@</span></div>
                <div style="display: flex; align-items: center; gap: 6px;"><span class="status-badge restringido">Restringid@</span></div>
                <div style="display: flex; align-items: center; gap: 6px; color: var(--text-muted);"><i class="fas fa-cog" style="color: #64748b;"></i> Incid. pendientes &lt; 4 días</div>
                <div style="display: flex; align-items: center; gap: 6px; color: #ef4444;"><i class="fas fa-bomb" style="color: #ef4444;"></i> Incid. pendientes más de 4 días</div>
            </div>

            <div style="text-align: center; margin-top: 20px; display: flex; justify-content: center; gap: 10px; margin-bottom: 2rem;">
                <button type="button" class="btn btn-primary"><i class="fas fa-file-excel"></i> Exportar a Excel</button>
                <a href="tutorias.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Volver</a>
            </div>

            <?php elseif ($active_view === 'llamadas'): ?>
            <!-- VISTA: LLAMADAS DE SEGUIMIENTO -->
            <div class="card-premium">
                <div class="card-header-premium">
                    <h2><i class="fas fa-phone-alt"></i> Llamadas Realizadas - Campos de Búsqueda</h2>
                </div>
                <form class="search-form" method="GET" style="padding: 0;">
                    <input type="hidden" name="view" value="llamadas">
                    
                    <div class="form-grid">
                        <div class="form-group-custom span-3">
                            <label>Desde</label>
                            <input type="date" name="fecha_desde" class="form-control-edit" value="<?= date('Y-m-d', strtotime('-7 days')) ?>">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Hasta</label>
                            <input type="date" name="fecha_hasta" class="form-control-edit" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Nombre</label>
                            <input type="text" name="nombre" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Apellidos</label>
                            <input type="text" name="apellidos" class="form-control-edit">
                        </div>

                        <div class="form-group-custom span-4">
                            <label>Empresa</label>
                            <input type="text" name="empresa" class="form-control-edit" list="centros_list">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Usuario</label>
                            <select name="usuario_id" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach ($tutores as $t): ?>
                                    <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['nombre'] . ' ' . $t['apellidos']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Motivo</label>
                            <select name="motivo" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Seguimiento">Seguimiento</option>
                                <option value="Bienvenida">Bienvenida</option>
                                <option value="Incidencia">Incidencia</option>
                                <option value="Encuesta">Encuesta</option>
                            </select>
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Forma</label>
                            <select name="forma" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Teléfono">Teléfono</option>
                                <option value="Email">Email</option>
                                <option value="WhatsApp">WhatsApp</option>
                            </select>
                        </div>
                    </div>

                    <div style="text-align: center; margin-top: 1.5rem;">
                        <button type="submit" class="btn btn-primary" style="padding: 0 2.5rem; height: 42px;"><i class="fas fa-search"></i> Buscar</button>
                    </div>
                </form>
            </div>
            
            <!-- RESULTADOS LLAMADAS -->
            <div class="card-premium" style="margin-top: 20px;">
                <div class="card-header-premium" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap;">
                    <h2><i class="fas fa-history"></i> Historial de Tutorías y Llamadas <?= $grupo_info ? '- Grupo ' . htmlspecialchars($grupo_info['numero_grupo']) . ' (' . count($llamadas) . ' registros)' : '' ?></h2>
                    <div style="display: flex; gap: 10px; align-items: center;">
                        <?php if ($grupo_info && ($active_view === 'llamadas' || $active_view === 'calcular')): ?>
                            <a href="excel_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" class="btn-action" target="_blank" style="background: #059669; color: white; padding: 6px 12px; border-radius: 6px; font-size: 0.82rem; font-weight: 600; text-decoration: none;">
                                <i class="fa-solid fa-file-excel"></i> Descargar Excel FUNDAE
                            </a>
                        <?php endif; ?>
                        <div style="font-size: 0.85rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <input type="checkbox" id="ord_mult_2" style="width: 16px; height: 16px;">
                            <label for="ord_mult_2" style="color: var(--text-muted); cursor: pointer;">Ordenar múltiple</label>
                        </div>
                    </div>
                </div>
                
                <div class="table-responsive">
                    <table class="table-premium">
                        <thead>
                            <tr>
                                <th><span class="sort-icon">⬇</span>Empresa</th>
                                <th><span class="sort-icon">⬇</span>Alumno</th>
                                <th><span class="sort-icon">⬇</span>Curso</th>
                                <th><span class="sort-icon">⬇</span>Motivo</th>
                                <th><span class="sort-icon">⬇</span>Forma</th>
                                <th><span class="sort-icon">⬇</span>Fecha</th>
                                <th><span class="sort-icon">⬇</span>Hora</th>
                                <th><span class="sort-icon">⬇</span>Asunto</th>
                                <th><span class="sort-icon">⬇</span>Notas</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($llamadas)): ?>
                                <tr>
                                    <td colspan="9" style="text-align: center; padding: 1.5rem; color: #64748b; font-weight: bold;">
                                        0 registros de llamadas encontrados.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($llamadas as $ll): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($ll['empresa_nombre'] ?: ($ll['empresa'] ?? '--')) ?></td>
                                        <td><strong><?= htmlspecialchars($ll['alumno_nombre'] . ' ' . $ll['alumno_apellido']) ?></strong></td>
                                        <td><?= htmlspecialchars($ll['curso_nombre']) ?></td>
                                        <td><span class="status-badge bg-cyan"><?= htmlspecialchars($ll['motivo'] ?? 'Seguimiento') ?></span></td>
                                        <td><strong><?= htmlspecialchars($ll['forma'] ?? 'Teléfono') ?></strong></td>
                                        <td><?= date('d/m/Y', strtotime($ll['fecha'])) ?></td>
                                        <td><?= date('H:i', strtotime($ll['hora'])) ?></td>
                                        <td><?= htmlspecialchars($ll['asunto']) ?></td>
                                        <td>
                                            <span title="<?= htmlspecialchars($ll['notas']) ?>">
                                                <?= htmlspecialchars(mb_strimwidth($ll['notas'], 0, 45, "...")) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div style="text-align: center; margin-top: 20px;">
                <a href="tutorias.php<?= $grupo_id ? '?grupo_id='.$grupo_id : '' ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Volver</a>
            </div>
            <?php else: ?>
            <?php if ($grupo_info): ?>
            <!-- ========================================== -->
            <!-- SUPER PANTALLA DE TUTORÍAS (GRUPO ACTIVO) -->
            <!-- ========================================== -->

            <!-- HEADER CARD DEL GRUPO -->
            <div class="card-premium" style="margin-bottom: 1.5rem; padding: 1.5rem 2rem; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.03);">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1.5rem;">
                    
                    <!-- Lado izquierdo: Título y Metadatos -->
                    <div style="flex: 1.2; min-width: 320px;">
                        <div style="color: #0284c7; font-size: 0.82rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">
                            <i class="fas fa-layer-group"></i>
                            GRUPO <?= htmlspecialchars($grupo_info['numero_grupo']) ?> &bull; <?= htmlspecialchars($grupo_info['num_accion']) ?>-<?= htmlspecialchars($grupo_info['numero_grupo']) ?> &bull; EXP: <?= htmlspecialchars($grupo_info['expediente'] ?: $grupo_info['expediente_convocatoria']) ?>
                        </div>
                        <h1 style="font-size: 1.45rem; font-weight: 800; color: #0f172a; margin: 0 0 12px 0; line-height: 1.3;">
                            <?= htmlspecialchars($grupo_info['num_accion']) ?> - <?= htmlspecialchars($grupo_info['curso_titulo']) ?>
                        </h1>
                        <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                            <span style="background: #f1f5f9; color: #475569; padding: 5px 12px; border-radius: 8px; font-size: 0.82rem; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;">
                                <i class="far fa-calendar-alt" style="color: #0284c7;"></i>
                                <?= $f_inicio_str ? date('d/m/Y', strtotime($f_inicio_str)) : '--' ?> al <?= $f_fin_str ? date('d/m/Y', strtotime($f_fin_str)) : '--' ?>
                            </span>
                            <span style="background: #e0f2fe; color: #0369a1; padding: 5px 12px; border-radius: 8px; font-size: 0.82rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
                                <i class="fas fa-user-tie"></i>
                                <?= htmlspecialchars(($grupo_info['tutor_nombre'] ? ($grupo_info['tutor_nombre'].' '.$grupo_info['tutor_apellidos']) : 'Patricia Ferreiro')) ?> (Tutor)
                            </span>
                            <span style="background: #f0fdf4; color: #16a34a; padding: 5px 12px; border-radius: 8px; font-size: 0.82rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
                                <i class="fas fa-user-friends"></i>
                                <?= $total_alumnos ?> Alumnos
                            </span>
                        </div>
                    </div>

                    <!-- Centro: Tiempo transcurrido y progreso -->
                    <div style="flex: 0.9; min-width: 270px; max-width: 340px; background: #f8fafc; padding: 14px 18px; border-radius: 12px; border: 1px solid #e2e8f0;">
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.82rem; font-weight: 700; color: #059669; margin-bottom: 6px;">
                            <span><i class="far fa-clock"></i> Tiempo transcurrido</span>
                            <span><?= $pct_transcurrido ?>% (Día <?= $dias_transcurridos ?> de <?= $dias_totales ?>)</span>
                        </div>
                        <div style="background: #e2e8f0; height: 9px; border-radius: 999px; overflow: hidden; margin-bottom: 6px;">
                            <div style="background: #10b981; height: 100%; width: <?= $pct_transcurrido ?>%; border-radius: 999px; transition: width 0.4s ease;"></div>
                        </div>
                        <div style="display: flex; justify-content: space-between; font-size: 0.75rem; color: #64748b; font-weight: 600;">
                            <span>Inició hace <?= $dias_desde_inicio ?> días</span>
                            <span style="color: <?= $curso_finalizado ? '#059669' : '#0284c7' ?>; font-weight: 700;">
                                <?= $curso_finalizado ? '¡Curso finalizado!' : 'En impartición' ?>
                            </span>
                        </div>
                    </div>

                    <!-- Lado derecho: Botones de acceso rápido -->
                    <div style="display: flex; flex-direction: column; gap: 8px; min-width: 200px;">
                        <a href="relacion_alumnos.php?grupo_id=<?= $grupo_id ?>" target="_blank" class="btn" style="background: #ffffff; color: #334155; border: 1px solid #cbd5e1; font-weight: 600; font-size: 0.82rem; padding: 8px 14px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 8px; transition: all 0.2s;">
                            <i class="fas fa-list-ul"></i> Relación Alumnos
                        </a>
                        <a href="ficha_grupo.php?id=<?= $grupo_id ?>" target="_blank" class="btn" style="background: #ffffff; color: #334155; border: 1px solid #cbd5e1; font-weight: 600; font-size: 0.82rem; padding: 8px 14px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 8px; transition: all 0.2s;">
                            <i class="fas fa-info-circle"></i> Ficha del Grupo
                        </a>
                        <a href="excel_informe_tutorias.php?accion_id=<?= $accion_id ?>&grupo_id=<?= $grupo_id ?>" class="btn" style="background: #10b981; color: #ffffff; border: none; font-weight: 700; font-size: 0.82rem; padding: 8px 14px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 2px 6px rgba(16, 185, 129, 0.25);">
                            <i class="fas fa-file-excel"></i> Descargar Excel FUNDAE
                        </a>
                    </div>
                </div>
            </div>

            <!-- LAS 4 TARJETAS DE ETAPAS DE SEGUIMIENTO (STAGE CARDS) -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 1.25rem; margin-bottom: 1.5rem;">
                
                <!-- ETAPA 1: INICIO / BIENVENIDA -->
                <div class="stage-card stage-card-1" onclick="filterByPill('pte-inicio')">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                        <div style="font-size: 0.85rem; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.3px;">
                            1. INICIO / BIENVENIDA
                        </div>
                        <div style="width: 32px; height: 32px; border-radius: 8px; background: #e0f2fe; color: #0284c7; display: flex; align-items: center; justify-content: center; font-size: 0.9rem;">
                            <i class="fas fa-phone"></i>
                        </div>
                    </div>
                    <div style="font-size: 1.75rem; font-weight: 800; color: #0f172a; line-height: 1.1; margin-bottom: 4px;">
                        <span id="kpi-cnt-inicio"><?= $cnt_inicio ?></span> <span style="font-size: 1.05rem; font-weight: 600; color: #94a3b8;">/ <span id="kpi-total-alumnos"><?= $total_alumnos ?></span></span>
                    </div>
                    <div id="kpi-pct-inicio" style="font-size: 0.8rem; font-weight: 700; color: #0284c7; margin-bottom: 8px;">
                        <?= $pct_inicio ?>% alumnos contactados
                    </div>
                    <div style="background: #e2e8f0; height: 6px; border-radius: 999px; overflow: hidden; margin-bottom: 10px;">
                        <div id="kpi-bar-inicio" style="background: #0284c7; height: 100%; width: <?= $pct_inicio ?>%;"></div>
                    </div>
                    <div style="font-size: 0.75rem; color: #64748b; line-height: 1.4;">
                        Claves enviadas, acceso al campus Moodle y bienvenida inicial.
                    </div>
                </div>

                <!-- ETAPA 2: MITAD DE CURSO -->
                <div class="stage-card stage-card-2" onclick="filterByPill('pte-mitad')">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                        <div style="font-size: 0.85rem; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.3px;">
                            2. MITAD DE CURSO
                        </div>
                        <div style="width: 32px; height: 32px; border-radius: 8px; background: #ecfeff; color: #0891b2; display: flex; align-items: center; justify-content: center; font-size: 0.9rem;">
                            <i class="fas fa-adjust"></i>
                        </div>
                    </div>
                    <div style="font-size: 1.75rem; font-weight: 800; color: #0f172a; line-height: 1.1; margin-bottom: 4px;">
                        <span id="kpi-cnt-mitad"><?= $cnt_mitad ?></span> <span style="font-size: 1.05rem; font-weight: 600; color: #94a3b8;">/ <?= $total_alumnos ?></span>
                    </div>
                    <div id="kpi-pct-mitad" style="font-size: 0.8rem; font-weight: 700; color: #0891b2; margin-bottom: 8px;">
                        <?= $pct_mitad ?>% alumnos contactados
                    </div>
                    <div style="background: #e2e8f0; height: 6px; border-radius: 999px; overflow: hidden; margin-bottom: 10px;">
                        <div id="kpi-bar-mitad" style="background: #0891b2; height: 100%; width: <?= $pct_mitad ?>%;"></div>
                    </div>
                    <div style="font-size: 0.75rem; color: #64748b; line-height: 1.4;">
                        Seguimiento de avance temario, resolución de dudas e incidencias.
                    </div>
                </div>

                <!-- ETAPA 3: 7 DÍAS ANTES DE FIN -->
                <div class="stage-card stage-card-3" onclick="filterByPill('pte-7dias')">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                        <div style="font-size: 0.85rem; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.3px;">
                            3. 7 DÍAS ANTES DE FIN
                        </div>
                        <div style="width: 32px; height: 32px; border-radius: 8px; background: #fff7ed; color: #ea580c; display: flex; align-items: center; justify-content: center; font-size: 0.9rem;">
                            <i class="fas fa-hourglass-half"></i>
                        </div>
                    </div>
                    <div style="font-size: 1.75rem; font-weight: 800; color: #0f172a; line-height: 1.1; margin-bottom: 4px;">
                        <span id="kpi-cnt-7dias"><?= $cnt_7dias ?></span> <span style="font-size: 1.05rem; font-weight: 600; color: #94a3b8;">/ <?= $total_alumnos ?></span>
                    </div>
                    <div id="kpi-pct-7dias" style="font-size: 0.8rem; font-weight: 700; color: #ea580c; margin-bottom: 8px;">
                        <?= $pct_7dias ?>% alumnos contactados
                    </div>
                    <div style="background: #e2e8f0; height: 6px; border-radius: 999px; overflow: hidden; margin-bottom: 10px;">
                        <div id="kpi-bar-7dias" style="background: #ea580c; height: 100%; width: <?= $pct_7dias ?>%;"></div>
                    </div>
                    <div style="font-size: 0.75rem; color: #64748b; line-height: 1.4;">
                        Recordatorio de fecha fin, entrega de cuestionarios y tareas pendientes.
                    </div>
                </div>

                <!-- ETAPA 4: CIERRE DE CURSO -->
                <div class="stage-card stage-card-4" onclick="filterByPill('pte-cierre')">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                        <div style="font-size: 0.85rem; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 0.3px;">
                            4. CIERRE DE CURSO
                        </div>
                        <div style="width: 32px; height: 32px; border-radius: 8px; background: #f0fdf4; color: #16a34a; display: flex; align-items: center; justify-content: center; font-size: 0.9rem;">
                            <i class="fas fa-flag-checkered"></i>
                        </div>
                    </div>
                    <div style="font-size: 1.75rem; font-weight: 800; color: #0f172a; line-height: 1.1; margin-bottom: 4px;">
                        <span id="kpi-cnt-cierre"><?= $cnt_cierre ?></span> <span style="font-size: 1.05rem; font-weight: 600; color: #94a3b8;">/ <?= $total_alumnos ?></span>
                    </div>
                    <div id="kpi-pct-cierre" style="font-size: 0.8rem; font-weight: 700; color: #16a34a; margin-bottom: 8px;">
                        <?= $pct_cierre ?>% alumnos contactados
                    </div>
                    <div style="background: #e2e8f0; height: 6px; border-radius: 999px; overflow: hidden; margin-bottom: 10px;">
                        <div id="kpi-bar-cierre" style="background: #16a34a; height: 100%; width: <?= $pct_cierre ?>%;"></div>
                    </div>
                    <div style="font-size: 0.75rem; color: #64748b; line-height: 1.4;">
                        Comprobación de evaluaciones finales, encuestas Fundae y diplomas.
                    </div>
                </div>
            </div>

            <!-- SELECTOR DE PESTAÑAS PRINCIPALES DE LA SUPER PANTALLA -->
            <div style="display: flex; gap: 10px; margin-bottom: 1.5rem; border-bottom: 2px solid #e2e8f0; padding-bottom: 12px; flex-wrap: wrap; align-items: center;">
                <button type="button" id="tabBtnAlumnos" onclick="switchSuperTab('alumnos')" 
                        style="padding: 11px 24px; border-radius: 10px; font-weight: 800; font-size: 0.95rem; cursor: pointer; border: none; background: #0284c7; color: #ffffff; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 14px rgba(2, 132, 199, 0.25); transition: all 0.2s;">
                    <i class="fas fa-users"></i> 1. Alumnos y Contactos Rápidos (<?= $total_alumnos ?>)
                </button>
                <button type="button" id="tabBtnHistorial" onclick="switchSuperTab('historial')" 
                        style="padding: 11px 24px; border-radius: 10px; font-weight: 700; font-size: 0.95rem; cursor: pointer; border: 1.5px solid #cbd5e1; background: #ffffff; color: #475569; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s;">
                    <i class="fas fa-history"></i> 2. Historial de Tutorías y Llamadas (<span id="tabCountHistorial"><?= count($llamadas) ?></span> registros)
                </button>
                <div style="margin-left: auto; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <button type="button" onclick="openBulkTutoriaModal()"
                       style="padding: 11px 18px; border-radius: 10px; font-weight: 700; font-size: 0.88rem; border: none; cursor: pointer; background: #4f46e5; color: #ffffff; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 8px rgba(79, 70, 229, 0.25);">
                        <i class="fas fa-mail-bulk"></i> Registro Masivo (Email / Plataforma)
                    </button>
                    <a href="pdf_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" target="_blank"
                       style="padding: 11px 20px; border-radius: 10px; font-weight: 700; font-size: 0.88rem; text-decoration: none; background: #dc2626; color: #ffffff; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 8px rgba(220, 38, 38, 0.25);">
                        <i class="fas fa-file-pdf"></i> Informe PDF FUNDAE
                    </a>
                    <a href="excel_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" target="_blank"
                       style="padding: 11px 20px; border-radius: 10px; font-weight: 700; font-size: 0.88rem; text-decoration: none; background: #059669; color: #ffffff; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 8px rgba(5, 150, 105, 0.2);">
                        <i class="fas fa-file-excel"></i> Descargar Excel FUNDAE
                    </a>
                </div>
            </div>

            <!-- PANEL 1: LISTADO DE ALUMNOS Y CONTACTOS RÁPIDOS -->
            <div id="panelSuperAlumnos">

            <!-- BUSCADOR EN VIVO Y FILTROS INTERACTIVOS -->
            <div class="card-premium" style="padding: 1.25rem 1.5rem; margin-bottom: 1.5rem; border-radius: 14px;">
                <div style="margin-bottom: 1rem;">
                    <input type="text" id="liveSearchInput" onkeyup="filterAlumnos()" placeholder="Buscar por alumno, DNI, teléfono o empresa..." 
                           style="width: 100%; padding: 12px 18px; border-radius: 10px; border: 1.5px solid #cbd5e1; font-size: 0.92rem; outline: none; transition: border-color 0.2s;"
                           onfocus="this.style.borderColor='#006ce4'" onblur="this.style.borderColor='#cbd5e1'">
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                    <button type="button" class="filter-pill active" data-filter="todos" onclick="filterByPill('todos')">
                        Todos (<?= $total_alumnos ?>)
                    </button>
                    <button type="button" class="filter-pill" data-filter="pte-inicio" onclick="filterByPill('pte-inicio')">
                        <i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i> Pte. Inicio (<?= max(0, $total_alumnos - $cnt_inicio) ?>)
                    </button>
                    <button type="button" class="filter-pill" data-filter="pte-mitad" onclick="filterByPill('pte-mitad')">
                        <i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i> Pte. Mitad (<?= max(0, $total_alumnos - $cnt_mitad) ?>)
                    </button>
                    <button type="button" class="filter-pill" data-filter="pte-7dias" onclick="filterByPill('pte-7dias')">
                        <i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i> Pte. 7 Días (<?= max(0, $total_alumnos - $cnt_7dias) ?>)
                    </button>
                    <button type="button" class="filter-pill" data-filter="pte-cierre" onclick="filterByPill('pte-cierre')">
                        <i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i> Pte. Cierre (<?= max(0, $total_alumnos - $cnt_cierre) ?>)
                    </button>
                    <button type="button" class="filter-pill" data-filter="sin-campus" onclick="filterByPill('sin-campus')">
                        <i class="fas fa-circle" style="color: #ef4444; font-size: 0.65rem;"></i> Sin Acceso Campus (<?= $cnt_sin_campus ?>)
                    </button>
                </div>
            </div>

            <!-- BARRA SUPERIOR DE NAVEGACIÓN Y DESPLAZAMIENTO LATERAL -->
            <div style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 12px; padding: 12px 18px; margin-bottom: 12px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.03);">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <span style="font-size: 0.82rem; font-weight: 800; color: #0284c7; text-transform: uppercase; letter-spacing: 0.5px; display: inline-flex; align-items: center; gap: 6px;">
                        <i class="fas fa-arrows-alt-h" style="font-size: 1rem;"></i> Mover a:
                    </span>
                    <button type="button" class="btn" onclick="scrollToSuperCol('inicio')" style="background: #f1f5f9; color: #1e293b; border: 1.5px solid #cbd5e1; font-size: 0.82rem; font-weight: 700; padding: 7px 14px; border-radius: 8px; cursor: pointer;">
                        <i class="fas fa-arrow-left"></i> 1. Datos Alumno
                    </button>
                    <button type="button" class="btn" onclick="scrollToSuperCol('mitad')" style="background: #f0fdf4; color: #166534; border: 1.5px solid #86efac; font-size: 0.82rem; font-weight: 700; padding: 7px 14px; border-radius: 8px; cursor: pointer;">
                        <i class="fas fa-adjust" style="color: #16a34a;"></i> 2. Mitad
                    </button>
                    <button type="button" class="btn" onclick="scrollToSuperCol('7dias')" style="background: #fff7ed; color: #9a3412; border: 1.5px solid #fdba74; font-size: 0.82rem; font-weight: 700; padding: 7px 14px; border-radius: 8px; cursor: pointer;">
                        <i class="fas fa-hourglass-half" style="color: #ea580c;"></i> 3. 7 Días
                    </button>
                    <button type="button" class="btn" onclick="scrollToSuperCol('cierre')" style="background: #fef2f2; color: #991b1b; border: 1.5px solid #fca5a5; font-size: 0.82rem; font-weight: 700; padding: 7px 14px; border-radius: 8px; cursor: pointer;">
                        <i class="fas fa-flag-checkered" style="color: #dc2626;"></i> 4. Cierre
                    </button>
                    <button type="button" class="btn" onclick="scrollToSuperCol('actions')" style="background: #10b981; color: #ffffff; border: none; font-size: 0.85rem; font-weight: 800; padding: 7px 18px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 3px 10px rgba(16,185,129,0.3);">
                        <i class="fab fa-whatsapp" style="font-size: 1.05rem;"></i> Ver WhatsApp y Contactar <i class="fas fa-arrow-right"></i>
                    </button>
                </div>
            </div>

            <!-- TABLA DE ALUMNOS CON BOTONES DE WHATSAPP, LLAMADA Y ETAPAS -->
            <div class="card-premium" style="padding: 0; overflow: visible; margin-bottom: 2rem; border-radius: 14px; position: relative; border: 1.5px solid #cbd5e1;">
                
                <!-- BARRA DE SCROLL SUPERIOR ANCHA (SINCRONIZADA 1:1 CON LA TABLA) -->
                <div id="topFullScrollContainer" style="background: #f8fafc; border-bottom: 1.5px solid #cbd5e1; border-radius: 14px 14px 0 0; padding: 8px 16px 6px 16px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; flex-wrap: wrap; gap: 8px;">
                        <span style="font-size: 0.8rem; font-weight: 800; color: #0284c7; display: flex; align-items: center; gap: 6px;">
                            <i class="fas fa-arrows-alt-h" style="font-size: 1rem;"></i> SCROLL HORIZONTAL SUPERIOR (Arrastra la barra para ver Teléfonos, WhatsApp y Acciones)
                        </span>
                    </div>
                    <div id="topFullScrollBar" style="width: 100%; overflow-x: scroll; overflow-y: hidden; height: 22px; background: #e2e8f0; border-radius: 8px; cursor: pointer;">
                        <div id="topFullScrollTrack" style="height: 22px; min-width: 1650px; width: 1650px;"></div>
                    </div>
                </div>

                <div class="table-responsive" id="superTableResponsive" style="width: 100%; overflow-x: auto; overflow-y: visible; -webkit-overflow-scrolling: touch; border-radius: 0; margin-bottom: 0;">
                    <table class="table-premium" id="tablaAlumnosSuper" style="width: 100%; min-width: 1650px !important; border-collapse: separate; border-spacing: 0;">
                        <thead>
                            <tr>
                                <th class="col-sticky-alumno" style="min-width: 250px; width: 250px;">Alumno</th>
                                <th style="min-width: 110px;">DNI</th>
                                <th style="min-width: 180px;">Empresa</th>
                                <th style="min-width: 130px;">Teléfono</th>
                                <th style="text-align: center; min-width: 110px;">1. Inicio</th>
                                <th style="text-align: center; min-width: 110px;">2. Mitad</th>
                                <th style="text-align: center; min-width: 110px;">3. 7 Días</th>
                                <th style="text-align: center; min-width: 110px;">4. Cierre</th>
                                <th style="text-align: center; min-width: 95px;">Tutorías</th>
                                <th style="text-align: center; min-width: 230px; width: 240px;">Acciones Rápidas</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($alumnos_grupo)): ?>
                                <?php foreach ($alumnos_grupo as $al): 
                                    $tel_limpio = preg_replace('/[^0-9]/', '', $al['telefono']);
                                    $nombre_completo = trim($al['nombre'] . ' ' . $al['primer_apellido'] . ' ' . $al['segundo_apellido']);
                                ?>
                                    <tr class="alumno-row" 
                                        data-nombre="<?= htmlspecialchars(mb_strtolower($nombre_completo, 'UTF-8')) ?>"
                                        data-dni="<?= htmlspecialchars(mb_strtolower($al['dni'], 'UTF-8')) ?>"
                                        data-telefono="<?= htmlspecialchars($tel_limpio) ?>"
                                        data-empresa="<?= htmlspecialchars(mb_strtolower($al['empresa_nombre'] ?: '', 'UTF-8')) ?>"
                                        data-inicio="<?= !empty($al['llamada_inicio']) ? '1' : '0' ?>"
                                        data-mitad="<?= !empty($al['llamada_mitad']) ? '1' : '0' ?>"
                                        data-7dias="<?= !empty($al['llamada_7dias']) ? '1' : '0' ?>"
                                        data-cierre="<?= !empty($al['llamada_cierre']) ? '1' : '0' ?>"
                                        data-campus="<?= !empty($al['conectado']) ? '1' : '0' ?>">
                                        <td class="col-sticky-alumno">
                                            <div style="font-weight: 700; color: #0f172a; font-size: 0.88rem;">
                                                <?= htmlspecialchars($al['primer_apellido'] . ' ' . $al['segundo_apellido'] . ', ' . $al['nombre']) ?>
                                            </div>
                                            <div style="font-size: 0.72rem; color: #64748b;">
                                                <?= htmlspecialchars($al['email'] ?: 'Sin email') ?>
                                            </div>
                                        </td>
                                        <td>
                                            <code style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-weight: 600; color: #0284c7; font-size: 0.8rem;">
                                                <?= htmlspecialchars($al['dni']) ?>
                                            </code>
                                        </td>
                                        <td>
                                            <span style="font-weight: 500; font-size: 0.82rem; color: #334155;">
                                                <?= htmlspecialchars($al['empresa_nombre'] ?: '--') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if (!empty($tel_limpio)): ?>
                                                <a href="tel:<?= $tel_limpio ?>" style="color: #0284c7; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;" title="Llamar directamente">
                                                    <i class="fas fa-phone-alt" style="font-size: 0.7rem;"></i> <?= htmlspecialchars($al['telefono']) ?>
                                                </a>
                                            <?php else: ?>
                                                <span style="color: #94a3b8;">--</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align: center;">
                                            <span class="stage-badge <?= !empty($al['llamada_inicio']) ? 'done' : 'pending' ?>" 
                                                  id="badge-inicio-<?= $al['matricula_id'] ?>"
                                                  onclick='openStageModalFromBadge(<?= json_encode([
                                                      'alumno_id' => $al['alumno_id'],
                                                      'matricula_id' => $al['matricula_id'],
                                                      'nombre' => $nombre_completo,
                                                      'curso_id' => $accion_id,
                                                      'grupo_id' => $grupo_id,
                                                      'etapa' => 'inicio'
                                                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                  style="cursor: pointer;"
                                                  title="Clic para registrar o revisar llamada de Inicio">
                                                <?= !empty($al['llamada_inicio']) ? '<i class="fas fa-check"></i> Inicio' : 'Pendiente' ?>
                                            </span>
                                        </td>
                                        <td style="text-align: center;">
                                            <span class="stage-badge <?= !empty($al['llamada_mitad']) ? 'done' : 'pending' ?>" 
                                                  id="badge-mitad-<?= $al['matricula_id'] ?>"
                                                  onclick='openStageModalFromBadge(<?= json_encode([
                                                      'alumno_id' => $al['alumno_id'],
                                                      'matricula_id' => $al['matricula_id'],
                                                      'nombre' => $nombre_completo,
                                                      'curso_id' => $accion_id,
                                                      'grupo_id' => $grupo_id,
                                                      'etapa' => 'mitad'
                                                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                  style="cursor: pointer;"
                                                  title="Clic para registrar o revisar llamada de Mitad">
                                                <?= !empty($al['llamada_mitad']) ? '<i class="fas fa-check"></i> Mitad' : 'Pendiente' ?>
                                            </span>
                                        </td>
                                        <td style="text-align: center;">
                                            <span class="stage-badge <?= !empty($al['llamada_7dias']) ? 'done' : 'pending' ?>" 
                                                  id="badge-7dias-<?= $al['matricula_id'] ?>"
                                                  onclick='openStageModalFromBadge(<?= json_encode([
                                                      'alumno_id' => $al['alumno_id'],
                                                      'matricula_id' => $al['matricula_id'],
                                                      'nombre' => $nombre_completo,
                                                      'curso_id' => $accion_id,
                                                      'grupo_id' => $grupo_id,
                                                      'etapa' => '7dias'
                                                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                  style="cursor: pointer;"
                                                  title="Clic para registrar o revisar llamada de 7 Días">
                                                <?= !empty($al['llamada_7dias']) ? '<i class="fas fa-check"></i> 7 Días' : 'Pendiente' ?>
                                            </span>
                                        </td>
                                        <td style="text-align: center;">
                                            <span class="stage-badge <?= !empty($al['llamada_cierre']) ? 'done' : 'pending' ?>" 
                                                  id="badge-cierre-<?= $al['matricula_id'] ?>"
                                                  onclick='openStageModalFromBadge(<?= json_encode([
                                                      'alumno_id' => $al['alumno_id'],
                                                      'matricula_id' => $al['matricula_id'],
                                                      'nombre' => $nombre_completo,
                                                      'curso_id' => $accion_id,
                                                      'grupo_id' => $grupo_id,
                                                      'etapa' => 'cierre'
                                                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                  style="cursor: pointer;"
                                                  title="Clic para registrar o revisar llamada de Cierre">
                                                <?= !empty($al['llamada_cierre']) ? '<i class="fas fa-check"></i> Cierre' : 'Pendiente' ?>
                                            </span>
                                        </td>
                                        <td style="text-align: center;">
                                            <button type="button" class="badge-tutorias-count" 
                                                    id="btn-tut-count-<?= $al['matricula_id'] ?>"
                                                    onclick="verHistorialAlumno('<?= htmlspecialchars($al['nombre'], ENT_QUOTES) ?>')"
                                                    style="background: #e0f2fe; color: #0369a1; border: 1.5px solid #bae6fd; font-weight: 700; font-size: 0.8rem; padding: 4px 10px; border-radius: 999px; cursor: pointer; transition: all 0.2s;"
                                                    title="Ver las tutorías de <?= htmlspecialchars($al['nombre']) ?> en la pestaña de historial">
                                                <span id="tut-num-<?= $al['matricula_id'] ?>"><?= $al['total_tutorias_alumno'] ?></span> tut.
                                            </button>
                                        </td>
                                        <td style="text-align: center;">
                                            <div style="display: inline-flex; align-items: center; gap: 6px;">
                                                <!-- BOTÓN WHATSAPP -->
                                                <button type="button" class="btn-whatsapp" 
                                                        onclick='openWhatsAppModal(<?= json_encode([
                                                            'alumno_id' => $al['alumno_id'],
                                                            'matricula_id' => $al['matricula_id'],
                                                            'nombre' => $nombre_completo,
                                                            'primer_nombre' => $al['nombre'],
                                                            'telefono' => $tel_limpio,
                                                            'curso' => $grupo_info['curso_titulo'],
                                                            'grupo_id' => $grupo_id,
                                                            'accion_id' => $accion_id,
                                                            'tutor' => $grupo_info['tutor_nombre'] ? ($grupo_info['tutor_nombre'].' '.$grupo_info['tutor_apellidos']) : 'Tu tutor'
                                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                        title="Contactar por WhatsApp">
                                                    <i class="fab fa-whatsapp" style="font-size: 1rem;"></i> WhatsApp
                                                </button>

                                                <!-- BOTÓN REGISTRAR LLAMADA -->
                                                <button type="button" class="btn-call" 
                                                        onclick='openCallModal(<?= json_encode([
                                                            'alumno_id' => $al['alumno_id'],
                                                            'matricula_id' => $al['matricula_id'],
                                                            'nombre' => $nombre_completo,
                                                            'curso_id' => $accion_id,
                                                            'grupo_id' => $grupo_id
                                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                        title="Registrar llamada telefónica">
                                                    <i class="fas fa-phone-alt"></i>
                                                </button>

                                                <!-- FICHA MATRÍCULA -->
                                                <a href="ficha_matricula.php?id=<?= $al['matricula_id'] ?>" target="_blank" 
                                                   style="background: #f1f5f9; color: #475569; padding: 6px 9px; border-radius: 8px; font-size: 0.8rem; text-decoration: none; border: 1px solid #cbd5e1; display: inline-flex; align-items: center;"
                                                   title="Ficha de matrícula">
                                                    <i class="fas fa-id-card"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="10" style="text-align: center; padding: 3rem; color: #64748b;">
                                        <i class="fas fa-user-slash" style="font-size: 2rem; color: #cbd5e1; margin-bottom: 10px; display: block;"></i>
                                        No hay alumnos matriculados en este grupo todavía.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- BARRA FLOTANTE FIJA / STICKY EN EL BORDE INFERIOR (SIEMPRE ACCESIBLE EN PANTALLA) -->
                <div id="stickyTableBottomBar" style="position: sticky; bottom: 0; z-index: 30; background: rgba(255, 255, 255, 0.98); backdrop-filter: blur(8px); border-top: 2px solid #0284c7; padding: 12px 18px; border-radius: 0 0 12px 12px; box-shadow: 0 -6px 20px rgba(0,0,0,0.1); display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap;">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <button type="button" onclick="scrollToSuperCol('inicio')" class="btn" style="background: #f1f5f9; color: #1e293b; border: 1.5px solid #cbd5e1; font-size: 0.8rem; font-weight: 700; padding: 6px 14px; border-radius: 8px; cursor: pointer;">
                            <i class="fas fa-arrow-left"></i> Inicio (Datos Alumno)
                        </button>
                        <button type="button" onclick="scrollSuperTableByStep(-250)" class="btn" style="background: #f8fafc; color: #334155; border: 1.5px solid #cbd5e1; font-size: 0.8rem; padding: 6px 12px; border-radius: 8px; cursor: pointer;" title="Mover 250px a la izquierda">
                            <i class="fas fa-chevron-left"></i>
                        </button>
                    </div>

                    <!-- Barra de scroll horizontal ancha en la parte inferior -->
                    <div id="bottomFullScrollBar" style="flex: 1; min-width: 200px; max-width: 550px; overflow-x: scroll; overflow-y: hidden; height: 20px; border-radius: 8px; background: #e2e8f0; cursor: pointer;">
                        <div id="bottomFullScrollTrack" style="height: 20px; min-width: 1650px; width: 1650px;"></div>
                    </div>

                    <div style="display: flex; align-items: center; gap: 8px;">
                        <button type="button" onclick="scrollSuperTableByStep(250)" class="btn" style="background: #f8fafc; color: #334155; border: 1.5px solid #cbd5e1; font-size: 0.8rem; padding: 6px 12px; border-radius: 8px; cursor: pointer;" title="Mover 250px a la derecha">
                            <i class="fas fa-chevron-right"></i>
                        </button>
                        <button type="button" onclick="scrollToSuperCol('actions')" class="btn" style="background: #10b981; color: #ffffff; border: none; font-size: 0.82rem; font-weight: 800; padding: 7px 18px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 8px rgba(16,185,129,0.3);">
                            <i class="fab fa-whatsapp"></i> Ver WhatsApp y Cierre <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>
            </div>
            </div> <!-- FIN PANEL 1 ALUMNOS -->

            <!-- PANEL 2: HISTORIAL COMPLETO DE LLAMADAS Y TUTORÍAS DEL GRUPO -->
            <div id="panelSuperHistorial" style="display: none;">
                <div class="card-premium" style="margin-bottom: 2rem; border-radius: 14px; padding: 1.25rem 1.5rem; border: 1.5px solid #cbd5e1;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 1.25rem;">
                        <div>
                            <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                                <i class="fas fa-history" style="color: #0284c7;"></i> Historial Completo de Contactos y Llamadas
                            </h3>
                            <span style="font-size: 0.82rem; color: #64748b;">
                                Registros correspondientes a este grupo (<strong id="historialTotalCount"><?= count($llamadas) ?></strong> registros en total)
                            </span>
                        </div>
                        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                            <a href="pdf_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" target="_blank"
                               style="background: #dc2626; color: #ffffff; padding: 9px 18px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(220,38,38,0.25);">
                                <i class="fas fa-file-pdf"></i> Exportar Informe FUNDAE (PDF)
                            </a>
                            <a href="excel_informe_tutorias.php?accion_id=<?= $grupo_info['accion_id'] ?>&grupo_id=<?= $grupo_info['id'] ?>" target="_blank"
                               style="background: #059669; color: #ffffff; padding: 9px 18px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(5,150,105,0.25);">
                                <i class="fas fa-file-excel"></i> Exportar Informe FUNDAE (Excel)
                            </a>
                        </div>
                    </div>

                    <!-- Buscador y pastillas de canal -->
                    <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 1.25rem;">
                        <div style="flex: 1; min-width: 250px;">
                            <input type="text" id="historialSearchInput" onkeyup="filterHistorialCalls()" placeholder="Buscar por alumno, DNI, empresa, tutor o notas..."
                                   style="width: 100%; padding: 10px 16px; border-radius: 8px; border: 1.5px solid #cbd5e1; font-size: 0.88rem; outline: none;"
                                   onfocus="this.style.borderColor='#006ce4'" onblur="this.style.borderColor='#cbd5e1'">
                        </div>
                        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                            <button type="button" class="hist-filter-pill active" data-forma="todos" onclick="filterHistorialByForma('todos')">
                                Todos (<span id="cntHistTodos"><?= count($llamadas) ?></span>)
                            </button>
                            <button type="button" class="hist-filter-pill" data-forma="whatsapp" onclick="filterHistorialByForma('whatsapp')">
                                <i class="fab fa-whatsapp" style="color: #16a34a;"></i> Solo WhatsApp
                            </button>
                            <button type="button" class="hist-filter-pill" data-forma="telefono" onclick="filterHistorialByForma('telefono')">
                                <i class="fas fa-phone-alt" style="color: #0284c7;"></i> Solo Teléfono
                            </button>
                            <button type="button" class="hist-filter-pill" data-forma="email" onclick="filterHistorialByForma('email')">
                                <i class="fas fa-envelope" style="color: #9333ea;"></i> Solo Email
                            </button>
                            <button type="button" class="hist-filter-pill" data-forma="plataforma" onclick="filterHistorialByForma('plataforma')">
                                <i class="fas fa-laptop" style="color: #4f46e5;"></i> Solo Plataforma
                            </button>
                        </div>
                    </div>

                    <!-- Tabla del Historial -->
                    <div class="table-responsive" style="border: 1px solid #e2e8f0; border-radius: 10px; overflow-x: auto;">
                        <table class="table-premium" id="tablaHistorialCalls" style="width: 100%; margin: 0;">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th style="min-width: 110px;">Fecha / Hora</th>
                                    <th style="min-width: 200px;">Alumno</th>
                                    <th style="min-width: 150px;">Empresa</th>
                                    <th style="min-width: 120px; text-align: center;">Canal</th>
                                    <th style="min-width: 130px;">Etapa / Motivo</th>
                                    <th style="min-width: 140px;">Tutor / Usuario</th>
                                    <th style="min-width: 250px;">Asunto y Notas</th>
                                    <th style="min-width: 80px; text-align: center;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($llamadas)): ?>
                                    <?php 
                                        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
                                        $isAdminUser = has_permission([ROLE_ADMIN]);
                                    ?>
                                    <?php foreach ($llamadas as $ll): 
                                        $formaL = strtolower(trim($ll['forma'] ?? ''));
                                        $fIcon = 'fas fa-comment';
                                        $formaKey = 'otro';
                                        if (strpos($formaL, 'what') !== false) {
                                            $fIcon = 'fab fa-whatsapp';
                                            $formaKey = 'whatsapp';
                                        } elseif (strpos($formaL, 'tel') !== false) {
                                            $fIcon = 'fas fa-phone-alt';
                                            $formaKey = 'telefono';
                                        } elseif (strpos($formaL, 'mail') !== false || strpos($formaL, 'correo') !== false) {
                                            $fIcon = 'fas fa-envelope';
                                            $formaKey = 'email';
                                        } elseif (strpos($formaL, 'plat') !== false || strpos($formaL, 'moodle') !== false || strpos($formaL, 'aula') !== false) {
                                            $fIcon = 'fas fa-laptop';
                                            $formaKey = 'plataforma';
                                        }
                                        $alNom = trim(($ll['alumno_apellido'] ?? '') . ' ' . ($ll['alumno_segundo_apellido'] ?? '') . ', ' . ($ll['alumno_nombre'] ?? ''));
                                        if ($alNom === ', ') $alNom = '--';
                                        $canDeleteRow = $isAdminUser || ((int)($ll['usuario_id'] ?? 0) === $currentUserId && $currentUserId > 0);
                                    ?>
                                        <tr class="historial-call-row" 
                                            id="historial-row-<?= (int)$ll['id'] ?>"
                                            data-forma="<?= $formaKey ?>"
                                            data-search="<?= htmlspecialchars(mb_strtolower($alNom . ' ' . ($ll['alumno_dni'] ?? '') . ' ' . ($ll['empresa_nombre'] ?? '') . ' ' . ($ll['tutor_nombre'] ?? '') . ' ' . ($ll['asunto'] ?? '') . ' ' . ($ll['notas'] ?? ''), 'UTF-8')) ?>">
                                            <td style="white-space: nowrap; font-size: 0.82rem;">
                                                <div style="font-weight: 700; color: #0f172a;">
                                                    <?= !empty($ll['fecha']) ? date('d/m/Y', strtotime($ll['fecha'])) : '--' ?>
                                                </div>
                                                <div style="font-size: 0.72rem; color: #64748b;">
                                                    <?= !empty($ll['hora']) ? substr($ll['hora'], 0, 5) : '' ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div style="font-weight: 700; color: #0f172a; font-size: 0.85rem;">
                                                    <?= htmlspecialchars($alNom) ?>
                                                </div>
                                                <?php if (!empty($ll['alumno_dni'])): ?>
                                                    <div style="font-size: 0.72rem; color: #64748b;">
                                                        DNI: <?= htmlspecialchars($ll['alumno_dni']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span style="font-size: 0.8rem; color: #334155;">
                                                    <?= htmlspecialchars($ll['empresa_nombre'] ?: '--') ?>
                                                </span>
                                            </td>
                                            <td style="text-align: center;">
                                                <span style="display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-weight: 700; font-size: 0.75rem; <?= $formaKey === 'whatsapp' ? 'background: #dcfce7; color: #166534;' : ($formaKey === 'telefono' ? 'background: #e0f2fe; color: #0369a1;' : ($formaKey === 'plataforma' ? 'background: #eef2ff; color: #4338ca;' : 'background: #f3e8ff; color: #6b21a8;')) ?>">
                                                    <i class="<?= $fIcon ?>"></i> <?= htmlspecialchars($ll['forma'] ?: 'Tutoría') ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span style="font-size: 0.8rem; font-weight: 700; color: #0f172a; background: #f1f5f9; padding: 3px 8px; border-radius: 6px;">
                                                    <?= htmlspecialchars($ll['motivo'] ?: 'Seguimiento') ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div style="font-size: 0.8rem; font-weight: 600; color: #334155;">
                                                    <?= htmlspecialchars(trim(($ll['tutor_nombre'] ?? '') . ' ' . ($ll['tutor_apellidos'] ?? '')) ?: ($ll['quien_contacta'] ?: 'Tutor')) ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div style="font-weight: 700; color: #0f172a; font-size: 0.82rem; margin-bottom: 2px;">
                                                    <?= htmlspecialchars($ll['asunto'] ?: 'Sin asunto') ?>
                                                </div>
                                                <div style="font-size: 0.78rem; color: #475569; line-height: 1.4; max-height: 60px; overflow-y: auto;">
                                                    <?= nl2br(htmlspecialchars($ll['notas'] ?: ($ll['observaciones_internas'] ?: '--'))) ?>
                                                </div>
                                            </td>
                                            <td style="text-align: center; white-space: nowrap;">
                                                <?php if ($canDeleteRow): ?>
                                                    <button type="button"
                                                            onclick="deleteTutoriaRecord(<?= (int)$ll['id'] ?>, <?= (int)$grupo_id ?>)"
                                                            title="Borrar este registro"
                                                            style="background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; padding: 6px 10px; border-radius: 8px; cursor: pointer; font-size: 0.8rem; transition: all 0.2s;">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </button>
                                                <?php else: ?>
                                                    <span title="Solo el usuario que creó este registro puede borrarlo" style="color: #cbd5e1; font-size: 0.85rem;">
                                                        <i class="fas fa-lock"></i>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr id="rowNoHistorial">
                                        <td colspan="8" style="text-align: center; padding: 3rem 1.5rem; color: #64748b;">
                                            <i class="fas fa-phone-slash" style="font-size: 2.5rem; color: #cbd5e1; margin-bottom: 12px; display: block;"></i>
                                            <div style="font-weight: 700; font-size: 1.05rem; color: #334155; margin-bottom: 6px;">No hay tutorías o llamadas registradas aún en este grupo</div>
                                            <div style="font-size: 0.85rem; color: #64748b;">Usa los botones de WhatsApp o Llamada en la pestaña de Alumnos para registrar el primer contacto.</div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div> <!-- FIN PANEL 2 HISTORIAL -->

            <!-- ACORDEÓN PLEGABLE: BÚSQUEDA AVANZADA -->
            <details style="background: #ffffff; border: 1px solid var(--border-color); border-radius: 14px; padding: 1.25rem 1.5rem; margin-bottom: 2rem;">
                <summary style="font-size: 0.95rem; font-weight: 700; color: #334155; cursor: pointer; display: flex; align-items: center; gap: 8px; user-select: none;">
                    <i class="fas fa-sliders-h" style="color: var(--primary-color);"></i>
                    <span>Búsqueda Avanzada y Filtros Específicos del Grupo</span>
                </summary>
                <div style="margin-top: 1.5rem; border-top: 1px solid #e2e8f0; padding-top: 1.25rem;">
            <?php else: ?>
            <!-- SI NO HAY GRUPO SELECCIONADO: LISTADO COMPLETO DE GRUPOS ACTIVOS -->
            <div class="card-premium" style="margin-bottom: 2rem;">
                <div class="card-header-premium" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                    <h2><i class="fas fa-graduation-cap"></i> Grupos Formativos - Gestión de Tutorías</h2>
                    <span style="font-size: 0.85rem; color: #64748b; font-weight: 700;">
                        <?= $total_grupos_count ?> Grupos detectados
                    </span>
                </div>

                <!-- Buscador de grupos y pastillas de estado -->
                <script>
                window.currentGrupoFilter = 'todos';

                window.filterGruposCards = function() {
                    var input = document.getElementById('searchGruposInput');
                    var term = input ? input.value.toLowerCase().trim() : '';
                    var cards = document.querySelectorAll('.grupo-card-item');

                    cards.forEach(function(card) {
                        var cardSearch = (card.getAttribute('data-search') || '').toLowerCase();
                        var cardStatus = card.getAttribute('data-status') || '';
                        
                        var matchText = (!term || cardSearch.indexOf(term) !== -1);
                        var matchStatus = (window.currentGrupoFilter === 'todos' || cardStatus === window.currentGrupoFilter);

                        if (matchText && matchStatus) {
                            card.style.setProperty('display', 'flex', 'important');
                        } else {
                            card.style.setProperty('display', 'none', 'important');
                        }
                    });
                };

                window.filterGruposByStatus = function(status) {
                    window.currentGrupoFilter = status;
                    var buttons = document.querySelectorAll('[data-filter-grupo]');
                    buttons.forEach(function(btn) {
                        var val = btn.getAttribute('data-filter-grupo');
                        if (val === status) {
                            btn.classList.add('active');
                        } else {
                            btn.classList.remove('active');
                        }
                    });
                    window.filterGruposCards();
                };
                </script>
                <div style="margin-bottom: 1.5rem; display: flex; flex-direction: column; gap: 1rem;">
                    <input type="text" id="searchGruposInput" onkeyup="filterGruposCards()" 
                           placeholder="Buscar grupo por curso, código, acción, expediente o tutor..." 
                           style="width: 100%; padding: 12px 18px; border-radius: 10px; border: 1.5px solid #cbd5e1; font-size: 0.92rem; outline: none; transition: border-color 0.2s;"
                           onfocus="this.style.borderColor='#006ce4'" onblur="this.style.borderColor='#cbd5e1'">

                    <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <button type="button" class="filter-pill active" data-filter-grupo="todos" onclick="filterGruposByStatus('todos')">
                            Todos los Grupos (<?= $total_grupos_count ?>)
                        </button>
                        <button type="button" class="filter-pill" data-filter-grupo="en_curso" onclick="filterGruposByStatus('en_curso')">
                            <i class="fas fa-circle" style="color: #10b981; font-size: 0.65rem;"></i> En Curso (<?= $grupos_en_curso_count ?>)
                        </button>
                        <button type="button" class="filter-pill" data-filter-grupo="proximo" onclick="filterGruposByStatus('proximo')">
                            <i class="fas fa-clock" style="color: #f59e0b; font-size: 0.75rem;"></i> Próximos (<?= $grupos_proximos_count ?>)
                        </button>
                        <button type="button" class="filter-pill" data-filter-grupo="finalizado" onclick="filterGruposByStatus('finalizado')">
                            <i class="fas fa-flag-checkered" style="color: #64748b; font-size: 0.75rem;"></i> Finalizados (<?= $grupos_finalizados_count ?>)
                        </button>
                    </div>
                </div>

                <!-- Cuadrícula de tarjetas de grupos -->
                <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(360px, 1fr)); gap: 1.25rem;" id="gruposCardsGrid">
                    <?php foreach ($todos_los_grupos as $tg): 
                        $statusClass = $tg['estado_calculado'];
                        $isEnCurso = ($statusClass === 'en_curso');
                        $isProximo = ($statusClass === 'proximo');
                    ?>
                        <div class="grupo-card-item" 
                             data-status="<?= $statusClass ?>"
                             data-search="<?= htmlspecialchars(mb_strtolower($tg['curso_titulo'] . ' ' . $tg['num_accion'] . ' ' . $tg['numero_grupo'] . ' ' . $tg['expediente'] . ' ' . $tg['expediente_convocatoria'] . ' ' . $tg['tutor_nombre'] . ' ' . $tg['plan_nombre'], 'UTF-8')) ?>"
                             style="background: #ffffff; border: 1.5px solid <?= $isEnCurso ? '#86efac' : '#e2e8f0' ?>; border-radius: 14px; padding: 1.25rem 1.5rem; transition: all 0.25s ease; box-shadow: 0 4px 12px rgba(15,23,42,0.03); display: flex; flex-direction: column; justify-content: space-between;">
                            
                            <div>
                                <!-- Cabecera de la tarjeta: Códigos y Badge de Estado -->
                                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-bottom: 8px;">
                                    <div style="font-size: 0.75rem; font-weight: 800; color: #0284c7; text-transform: uppercase; letter-spacing: 0.3px;">
                                        GRUPO <?= htmlspecialchars($tg['numero_grupo']) ?> &bull; ACCIÓN <?= htmlspecialchars($tg['num_accion']) ?> &bull; EXP: <?= htmlspecialchars($tg['expediente'] ?: $tg['expediente_convocatoria']) ?>
                                    </div>
                                    <?php if ($isEnCurso): ?>
                                        <span class="status-badge" style="background: #dcfce7; color: #15803d; border: 1px solid #86efac; font-weight: 700; white-space: nowrap;">
                                            <i class="fas fa-circle" style="font-size: 0.55rem;"></i> EN CURSO
                                        </span>
                                    <?php elseif ($isProximo): ?>
                                        <span class="status-badge" style="background: #fef3c7; color: #b45309; border: 1px solid #fde68a; font-weight: 700; white-space: nowrap;">
                                            <i class="fas fa-clock" style="font-size: 0.65rem;"></i> PRÓXIMO
                                        </span>
                                    <?php else: ?>
                                        <span class="status-badge" style="background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; font-weight: 700; white-space: nowrap;">
                                            FINALIZADO
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <!-- Título del Curso -->
                                <h3 style="font-weight: 800; font-size: 1.05rem; color: #0f172a; margin: 0 0 10px 0; line-height: 1.35;">
                                    <?= htmlspecialchars($tg['curso_titulo']) ?>
                                </h3>

                                <!-- Badges informativos: Fechas, Tutor, Alumnos -->
                                <div style="display: flex; flex-direction: column; gap: 6px; font-size: 0.8rem; color: #475569; margin-bottom: 14px;">
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <i class="far fa-calendar-alt" style="color: #0284c7; width: 14px;"></i>
                                        <span><strong>Fechas:</strong> <?= $tg['fecha_inicio'] ? date('d/m/Y', strtotime($tg['fecha_inicio'])) : '--' ?> al <?= $tg['fecha_fin'] ? date('d/m/Y', strtotime($tg['fecha_fin'])) : '--' ?></span>
                                    </div>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <i class="fas fa-user-tie" style="color: #0284c7; width: 14px;"></i>
                                        <span><strong>Tutor:</strong> <?= htmlspecialchars($tg['tutor_nombre']) ?></span>
                                    </div>
                                    <div style="display: flex; align-items: center; gap: 12px; margin-top: 4px;">
                                        <span style="background: #f0fdf4; color: #16a34a; font-weight: 700; padding: 2px 8px; border-radius: 6px; border: 1px solid #bbf7d0;">
                                            <i class="fas fa-user-friends"></i> <?= $tg['num_alumnos'] ?> alumnos
                                        </span>
                                        <span style="background: #e0f2fe; color: #0369a1; font-weight: 700; padding: 2px 8px; border-radius: 6px; border: 1px solid #bae6fd;">
                                            <i class="fas fa-comments"></i> <?= $tg['num_tutorias'] ?> tutorías
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Botones de Acción -->
                            <div style="display: flex; gap: 8px; margin-top: 10px; border-top: 1px solid #f1f5f9; padding-top: 12px;">
                                <a href="tutorias.php?grupo_id=<?= $tg['id'] ?>" class="btn btn-primary" style="flex: 1.4; text-align: center; font-size: 0.85rem; font-weight: 700; padding: 8px 12px; text-decoration: none; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 6px rgba(0,108,228,0.2);">
                                    <i class="fas fa-tachometer-alt"></i> Entrar a Tutorías
                                </a>
                                <a href="excel_informe_tutorias.php?accion_id=<?= $tg['accion_id'] ?>&grupo_id=<?= $tg['id'] ?>" class="btn" style="background: #f0fdf4; color: #16a34a; border: 1px solid #86efac; font-size: 0.82rem; font-weight: 700; padding: 8px 12px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center;" title="Descargar Informe Excel FUNDAE">
                                    <i class="fas fa-file-excel"></i> Excel
                                </a>
                                <a href="ficha_grupo.php?id=<?= $tg['id'] ?>" target="_blank" class="btn" style="background: #f8fafc; color: #475569; border: 1px solid #cbd5e1; font-size: 0.82rem; padding: 8px 10px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center;" title="Ficha del Grupo">
                                    <i class="fas fa-info-circle"></i>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- BUSCADOR GENERAL -->
            <div class="card-premium">
                <div class="card-header-premium">
                    <h2><i class="fas fa-search"></i> Tutorías - Campos de Búsqueda</h2>
                </div>
            <?php endif; ?>

                <form class="search-form" method="GET" style="padding: 0;">
                    <?php if ($grupo_id): ?><input type="hidden" name="grupo_id" value="<?= $grupo_id ?>"><?php endif; ?>
                    <div class="form-grid">
                        <div class="form-group-custom span-4">
                            <label>Curso</label>
                            <input type="text" name="curso" class="form-control-edit" value="<?= htmlspecialchars($grupo_info ? $grupo_info['curso_titulo'] : ($_GET['curso'] ?? '')) ?>">
                        </div>
                        <div class="form-group-custom span-2">
                            <label>Código grupo</label>
                            <input type="text" name="cod_grupo" class="form-control-edit" value="<?= htmlspecialchars($grupo_info ? ($grupo_info['expediente'] ?: $grupo_info['expediente_convocatoria']) : ($_GET['cod_grupo'] ?? '')) ?>">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Comercial</label>
                            <select name="comercial" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach ($comerciales as $c): ?>
                                    <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre'] . ' ' . $c['apellidos']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Tutor</label>
                            <select name="tutor" class="form-control-edit">
                                <option value="">---</option>
                                <?php foreach ($tutores as $t): ?>
                                    <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['nombre'] . ' ' . $t['apellidos']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Fechas Inscripción -->
                        <div class="form-group-custom span-3">
                            <label>Inscripción desde</label>
                            <input type="date" name="fecha_desde" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Inscripción hasta</label>
                            <input type="date" name="fecha_hasta" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Provincia</label>
                            <input type="text" name="provincia" class="form-control-edit" list="provincias_list" placeholder="Escriba provincia...">
                            <datalist id="provincias_list">
                                <?php foreach($provincias as $prov): ?><option value="<?= mb_strtoupper($prov, 'UTF-8') ?>"><?php endforeach; ?></option>
                            </datalist>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Motivo No-Admisión</label>
                            <select name="motivo_rechazo" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Acción agotada">Acción agotada</option>
                                <option value="Acción no programable">Acción no programable</option>
                                <option value="Falta doc">Falta doc</option>
                                <option value="Falta grupo">Falta grupo</option>
                                <option value="Falta tutor">Falta tutor</option>
                                <option value="Otro curso">Otro curso</option>
                                <option value="Plan agotado">Plan agotado</option>
                                <option value="Sector NO Correcto">Sector NO Correcto</option>
                                <option value="Tutor completo">Tutor completo</option>
                            </select>
                        </div>

                        <!-- Solicitante, Sexo, Colectivo -->
                        <div class="form-group-custom span-4">
                            <label>Solicitante</label>
                            <select name="solicitante" class="form-control-edit">
                                <option value="">---</option>
                                <option value="COMFIA">COMFIA</option>
                                <option value="FED. COM. Y TTE. CCOO MADRID">FED. COM. Y TTE. CCOO MADRID</option>
                                <option value="UGT DE CATALUNYA">UGT DE CATALUNYA</option>
                                <option value="UGT Madrid">UGT Madrid</option>
                                <option value="FETCM-UGT">FETCM-UGT</option>
                                <option value="FETE-UGT">FETE-UGT</option>
                                <option value="FED. NACIONAL DE DETALLISTAS DE FRUTAS Y HORTALIZA">FED. NACIONAL DE DETALLISTAS DE FRUTAS Y HORTALIZA</option>
                                <option value="MARS">MARS</option>
                                <option value="FITAG">FITAG</option>
                            </select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Sexo</label>
                            <select name="sexo" class="form-control-edit">
                                <option value="">---</option>
                                <option value="H">Hombre</option>
                                <option value="M">Mujer</option>
                            </select>
                        </div>
                        <div class="form-group-custom span-4">
                            <label>Colectivo</label>
                            <select name="colectivo" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Régimen General">Régimen General</option>
                                <option value="Autónomo">Autónomo</option>
                                <option value="Desempleado">Desempleado</option>
                                <option value="Agrario Cuenta Propia">Agrario Cuenta Propia</option>
                                <option value="Agrario Cuenta Ajena">Agrario Cuenta Ajena</option>
                                <option value="Mar Cuenta Propia">Mar Cuenta Propia</option>
                                <option value="Mar Cuenta Ajena">Mar Cuenta Ajena</option>
                                <option value="Carbón Cuenta Ajena">Carbón Cuenta Ajena</option>
                                <option value="Otros">Otros</option>
                            </select>
                        </div>

                        <!-- Fechas Curso -->
                        <div class="form-group-custom span-3">
                            <label>Inicio desde</label>
                            <input type="date" name="inicio_desde" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Inicio hasta</label>
                            <input type="date" name="inicio_hasta" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Fin desde</label>
                            <input type="date" name="fin_desde" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Fin hasta</label>
                            <input type="date" name="fin_hasta" class="form-control-edit">
                        </div>

                        <!-- Fechas Impartición -->
                        <div class="form-group-custom span-3">
                            <label>Impartición desde</label>
                            <input type="date" name="imp_desde" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Impartición hasta</label>
                            <input type="date" name="imp_hasta" class="form-control-edit">
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Estado</label>
                            <select name="estado" class="form-control-edit">
                                <option value="">---</option>
                                <option value="Admitido">Admitido</option>
                                <option value="Baja">Baja</option>
                                <option value="Cancelado">Cancelado</option>
                                <option value="Finalizado">Finalizado</option>
                                <option value="Inscrito">Inscrito</option>
                                <option value="No Admitido">No Admitido</option>
                                <option value="No Seleccionado">No Seleccionado</option>
                                <option value="Pendiente">Pendiente</option>
                                <option value="Seleccionado">Seleccionado</option>
                            </select>
                        </div>
                        <div class="form-group-custom span-3">
                            <label>Empresa</label>
                            <input type="text" name="empresa" class="form-control-edit">
                        </div>

                        <!-- Checkboxes fila superior -->
                        <div class="form-section-divider">Condiciones y Filtros Especiales</div>
                        <div class="form-group-custom span-12" style="display: flex; flex-wrap: wrap; gap: 15px; align-items: center;">
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_discapacidad" value="1"> Discapacidad
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_terrorismo" value="1"> Víctima Terrorismo
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_genero" value="1"> Violencia Género
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_baja" value="1"> Baja
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_eval_recibida" value="1"> Eval. recibida
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_diploma_recibido" value="1"> Diploma recibido
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; font-weight: normal; font-size: 0.8rem; cursor: pointer;">
                                <input type="checkbox" name="chk_diploma_entregado" value="1"> Diploma entregado
                            </label>
                        </div>
                    </div>

                    <div style="text-align: center; margin-top: 1.5rem;">
                        <button type="submit" class="btn btn-primary" style="padding: 0 2.5rem; height: 42px;"><i class="fas fa-search"></i> Buscar</button>
                    </div>
                </form>

            <?php if ($grupo_info): ?>
                </div>
            </details>
            <?php else: ?>
            </div>
            <?php endif; ?>

            <?php endif; // End view check ?>

            <!-- ========================================== -->
            <!-- MODAL 1: VOLCAR TUTORÍAS DESDE EXCEL      -->
            <!-- ========================================== -->
            <div id="modalImportTutorias" class="modal-backdrop-custom" style="display: none;">
                <div class="modal-box-custom">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 1rem; margin-bottom: 1.25rem;">
                        <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-file-excel" style="color: #10b981;"></i> Volcar Tutorías desde Archivo Excel
                        </h3>
                        <button type="button" onclick="closeImportTutoriasModal()" style="background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #94a3b8;">&times;</button>
                    </div>

                    <form id="formImportExcel" onsubmit="submitExcelImport(event)">
                        <div style="margin-bottom: 1.25rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">
                                Grupo Destino
                            </label>
                            <?php
                                $grupos_import_sorted = array_values(array_filter($todos_los_grupos, function($g) {
                                    return ($g['estado_calculado'] ?? '') === 'finalizado';
                                }));
                                usort($grupos_import_sorted, function($a, $b) {
                                    $cmpTitle = strcasecmp($a['curso_titulo'] ?? '', $b['curso_titulo'] ?? '');
                                    if ($cmpTitle !== 0) return $cmpTitle;
                                    $gA = intval(preg_replace('/[^0-9]/', '', (string)($a['numero_grupo'] ?? '0')));
                                    $gB = intval(preg_replace('/[^0-9]/', '', (string)($b['numero_grupo'] ?? '0')));
                                    if ($gA !== $gB) return $gA <=> $gB;
                                    return strcmp((string)($a['numero_grupo'] ?? ''), (string)($b['numero_grupo'] ?? ''));
                                });
                            ?>
                            <input type="text" id="filterImportGrupoInput" onkeyup="filterImportGrupoOptions()" placeholder="Filtrar grupo finalizado (ej: ADGG057PO, Grupo 1)..." class="form-control-edit" style="width: 100%; margin-bottom: 6px; font-size: 0.82rem; padding: 6px 10px;">
                            <select id="importTargetGrupo" class="form-control-edit" style="width: 100%;" required>
                                <?php if (empty($grupos_import_sorted)): ?>
                                    <option value="">No hay grupos finalizados disponibles</option>
                                <?php else: ?>
                                    <?php foreach ($grupos_import_sorted as $tg): 
                                        $fiStr = !empty($tg['fecha_inicio']) ? date('d/m/y', strtotime($tg['fecha_inicio'])) : '--';
                                        $ffStr = !empty($tg['fecha_fin']) ? date('d/m/y', strtotime($tg['fecha_fin'])) : '--';
                                    ?>
                                        <option value="<?= $tg['id'] ?>" data-accion="<?= $tg['accion_id'] ?>" <?= ($grupo_id == $tg['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($tg['curso_titulo']) ?> — Grupo <?= htmlspecialchars($tg['numero_grupo']) ?> (Acc. <?= htmlspecialchars($tg['num_accion']) ?> | <?= $fiStr ?> - <?= $ffStr ?> | Finalizado)
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <div style="font-size: 0.75rem; color: #64748b; margin-top: 4px;">
                                Solo se permiten grupos ya finalizados. Las llamadas y seguimientos del Excel se volcarán únicamente al grupo seleccionado.
                            </div>
                        </div>

                        <div style="margin-bottom: 1.25rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">
                                Archivo Excel de Tutorías (.xlsx, .xls, .csv)
                            </label>
                            <div class="dropzone-excel" onclick="document.getElementById('excelFileInput').click()" id="dropzoneContainer">
                                <i class="fas fa-cloud-upload-alt" style="font-size: 2.2rem; color: #0284c7; margin-bottom: 8px; display: block;"></i>
                                <div style="font-weight: 700; color: #1e293b; margin-bottom: 4px;" id="dropzoneText">
                                    Arrastre su archivo Excel aquí o haga clic para seleccionarlo
                                </div>
                                <div style="font-size: 0.75rem; color: #64748b;">
                                    Formatos compatibles: .xlsx, .xls, .csv (Columnas: NOMBRE, DNI, FECHA, HORA, ASUNTO, NOTAS)
                                </div>
                            </div>
                            <input type="file" id="excelFileInput" accept=".xlsx, .xls, .csv" style="display: none;" onchange="handleExcelUpload(event)">
                        </div>

                        <!-- Preview del Excel procesado -->
                        <div id="importPreviewContainer" style="display: none; margin-bottom: 1.25rem;">
                            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px; font-size: 0.8rem; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                                <span style="font-weight: 700; color: #0284c7;" id="previewCountBadge">0 registros listos</span>
                                <span style="color: #64748b;" id="previewStudentsBadge">0 alumnos detectados</span>
                            </div>
                            <div style="max-height: 160px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px;">
                                <table style="width: 100%; font-size: 0.75rem; border-collapse: collapse;" id="previewTable">
                                    <thead style="background: #f1f5f9; position: sticky; top: 0;">
                                        <tr>
                                            <th style="padding: 6px 10px; text-align: left;">Alumno</th>
                                            <th style="padding: 6px 10px; text-align: left;">DNI</th>
                                            <th style="padding: 6px 10px; text-align: left;">Fecha</th>
                                            <th style="padding: 6px 10px; text-align: left;">Asunto</th>
                                        </tr>
                                    </thead>
                                    <tbody id="previewTableBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="importStatusMessage" style="display: none; padding: 10px 14px; border-radius: 8px; font-size: 0.82rem; margin-bottom: 1rem;"></div>

                        <div style="display: flex; justify-content: flex-end; gap: 10px;">
                            <button type="button" class="btn btn-secondary" onclick="closeImportTutoriasModal()">Cancelar</button>
                            <button type="submit" class="btn btn-primary" id="btnSubmitImport" disabled style="background: #10b981; border: none; font-weight: 700; padding: 8px 18px;">
                                <i class="fas fa-upload"></i> Confirmar y Volcar a Base de Datos
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- MODAL 2: ENVIAR WHATSAPP Y REGISTRAR       -->
            <!-- ========================================== -->
            <div id="modalWhatsApp" class="modal-backdrop-custom" style="display: none;">
                <div class="modal-box-custom">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.75rem; margin-bottom: 1rem;">
                        <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #15803d; display: flex; align-items: center; gap: 8px;">
                            <i class="fab fa-whatsapp" style="font-size: 1.3rem;"></i> Enviar WhatsApp al Alumno
                        </h3>
                        <button type="button" onclick="closeWhatsAppModal()" style="background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #94a3b8;">&times;</button>
                    </div>

                    <div style="margin-bottom: 1rem; background: #f8fafc; border-radius: 8px; padding: 10px 14px; border: 1px solid #e2e8f0;">
                        <div style="font-weight: 700; color: #0f172a; font-size: 0.95rem;" id="waAlumnoNombre">--</div>
                        <div style="font-size: 0.8rem; color: #64748b; display: flex; gap: 15px; margin-top: 4px;">
                            <span><i class="fas fa-phone"></i> <strong id="waAlumnoTel">--</strong></span>
                            <span><i class="fas fa-book"></i> <span id="waCursoNombre">--</span></span>
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 1rem;">
                        <div>
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Fecha</label>
                            <input type="date" id="waFecha" class="form-control-edit" style="width: 100%;" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div>
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Hora</label>
                            <input type="time" id="waHora" class="form-control-edit" style="width: 100%;" value="<?= date('H:i') ?>">
                        </div>
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">
                            Plantilla de Mensaje / Etapa
                        </label>
                        <select id="waTemplateSelect" class="form-control-edit" style="width: 100%;" onchange="applyWhatsAppTemplate()">
                            <option value="bienvenida">1. Inicio / Bienvenida y Claves Moodle</option>
                            <option value="mitad">2. Mitad de Curso (Avance y Dudas)</option>
                            <option value="7dias">3. Aviso 7 Días Antes del Cierre</option>
                            <option value="cierre">4. Cierre de Curso y Diploma</option>
                            <option value="personalizado">Mensaje Personalizado</option>
                        </select>
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">
                            Asunto
                        </label>
                        <input type="text" id="waAsunto" class="form-control-edit" style="width: 100%;" placeholder="Asunto del WhatsApp (editable)...">
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">
                            Texto del Mensaje (Editable)
                        </label>
                        <textarea id="waMessageText" class="form-control-edit" rows="6" placeholder="Escribe o edita aquí el mensaje de WhatsApp..." style="width: 100%; min-height: 150px; height: auto; padding: 10px 12px; font-size: 0.88rem; line-height: 1.5; resize: vertical;"></textarea>
                    </div>

                    <div style="margin-bottom: 1.25rem;">
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 0.82rem; font-weight: 600; color: #334155; cursor: pointer;">
                            <input type="checkbox" id="waCheckAutoRegister" checked>
                            Registrar automáticamente en el seguimiento de tutorías y marcar etapa
                        </label>
                    </div>

                    <div style="display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
                        <button type="button" class="btn btn-secondary" onclick="closeWhatsAppModal()">Cancelar</button>
                        <button type="button" class="btn" onclick="sendWhatsAppAndLog(false)" style="background: #dcfce7; color: #15803d; font-weight: 700; border: 1px solid #86efac; padding: 8px 14px; border-radius: 8px; display: inline-flex; align-items: center; gap: 6px;" title="Guardar en el historial sin abrir WhatsApp Web (útil para días anteriores)">
                            <i class="fas fa-save"></i> Solo Registrar
                        </button>
                        <button type="button" class="btn" onclick="sendWhatsAppAndLog(true)" style="background: #25d366; color: #ffffff; font-weight: 700; border: none; padding: 8px 16px; border-radius: 8px; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(37,211,102,0.3);">
                            <i class="fab fa-whatsapp"></i> Abrir WhatsApp y Registrar
                        </button>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- MODAL 3: REGISTRO DE LLAMADA TELEFÓNICA    -->
            <!-- ========================================== -->
            <div id="modalLlamada" class="modal-backdrop-custom" style="display: none;">
                <div class="modal-box-custom">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.75rem; margin-bottom: 1rem;">
                        <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #0284c7; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-phone-alt"></i> Registrar Llamada Telefónica
                        </h3>
                        <button type="button" onclick="closeCallModal()" style="background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #94a3b8;">&times;</button>
                    </div>

                    <div style="margin-bottom: 1rem; background: #f8fafc; border-radius: 8px; padding: 10px 14px; border: 1px solid #e2e8f0;">
                        <div style="font-weight: 700; color: #0f172a;" id="callAlumnoNombre">--</div>
                    </div>

                    <form id="formQuickCall" onsubmit="submitQuickCall(event)">
                        <input type="hidden" id="callAlumnoId">
                        <input type="hidden" id="callMatriculaId">
                        <input type="hidden" id="callCursoId">
                        <input type="hidden" id="callGrupoId">

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 1rem;">
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Fecha</label>
                                <input type="date" id="callFecha" class="form-control-edit" style="width: 100%;" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Hora</label>
                                <input type="time" id="callHora" class="form-control-edit" style="width: 100%;" value="<?= date('H:i') ?>" required>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 1rem;">
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Canal</label>
                                <select id="callForma" class="form-control-edit" style="width: 100%;" onchange="onCallFormaChange()">
                                    <option value="Teléfono">Teléfono</option>
                                    <option value="WhatsApp">WhatsApp</option>
                                    <option value="Email">Email / Correo</option>
                                    <option value="Plataforma">Plataforma (Aula Virtual)</option>
                                </select>
                            </div>
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Etapa / Motivo</label>
                                <select id="callEtapa" class="form-control-edit" style="width: 100%;">
                                    <option value="inicio">1. Inicio / Bienvenida</option>
                                    <option value="mitad">2. Mitad de Curso</option>
                                    <option value="7dias">3. Aviso 7 Días</option>
                                    <option value="cierre">4. Cierre de Curso</option>
                                    <option value="general">Seguimiento General</option>
                                </select>
                            </div>
                        </div>

                        <div style="margin-bottom: 1rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Asunto</label>
                            <input type="text" id="callAsunto" class="form-control-edit" style="width: 100%;" value="Llamada de seguimiento" required>
                        </div>

                        <div style="margin-bottom: 1.25rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Notas / Observaciones</label>
                            <textarea id="callNotas" class="form-control-edit" rows="4" style="width: 100%; min-height: 110px; height: auto; padding: 10px 12px; font-size: 0.88rem; line-height: 1.5; resize: vertical;" placeholder="Detalles de la conversación..." required></textarea>
                        </div>

                        <div style="display: flex; justify-content: flex-end; gap: 10px;">
                            <button type="button" class="btn btn-secondary" onclick="closeCallModal()">Cancelar</button>
                            <button type="submit" class="btn btn-primary" style="background: #0284c7; border: none; font-weight: 700;">
                                <i class="fas fa-save"></i> Guardar Llamada
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ========================================================== -->
            <!-- MODAL 4: REGISTRO MASIVO DE TUTORÍAS (EMAIL / PLATAFORMA)  -->
            <!-- ========================================================== -->
            <div id="modalBulkTutoria" class="modal-backdrop-custom" style="display: none;">
                <div class="modal-box-custom" style="max-width: 650px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.75rem; margin-bottom: 1rem;">
                        <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #4f46e5; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-mail-bulk"></i> Registro Masivo de Tutoría (Grupo <?= htmlspecialchars($grupo_info['numero_grupo'] ?? '') ?>)
                        </h3>
                        <button type="button" onclick="closeBulkTutoriaModal()" style="background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #94a3b8;">&times;</button>
                    </div>

                    <form id="formBulkTutoria" onsubmit="submitBulkTutoria(event)">
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 1rem;">
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Canal de Comunicación</label>
                                <select id="bulkForma" class="form-control-edit" style="width: 100%;" onchange="updateBulkDefaults()">
                                    <option value="Email">Email / Correo electrónico</option>
                                    <option value="Plataforma">Plataforma (Aula Virtual / Moodle)</option>
                                    <option value="WhatsApp">WhatsApp</option>
                                    <option value="Teléfono">Teléfono</option>
                                </select>
                            </div>
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Etapa / Motivo</label>
                                <select id="bulkEtapa" class="form-control-edit" style="width: 100%;" onchange="updateBulkDefaults()">
                                    <option value="inicio">1. Inicio / Bienvenida</option>
                                    <option value="mitad">2. Mitad de Curso / 25%</option>
                                    <option value="7dias">3. Aviso 7 Días / 50%</option>
                                    <option value="cierre">4. Cierre de Curso</option>
                                    <option value="general">Seguimiento General</option>
                                </select>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 1rem;">
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Fecha</label>
                                <input type="date" id="bulkFecha" class="form-control-edit" style="width: 100%;" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div>
                                <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Hora</label>
                                <input type="time" id="bulkHora" class="form-control-edit" style="width: 100%;" value="<?= date('H:i') ?>" required>
                            </div>
                        </div>

                        <div style="margin-bottom: 1rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Destinatarios</label>
                            <select id="bulkModo" class="form-control-edit" style="width: 100%;" onchange="toggleBulkStudentChecklist()">
                                <option value="todos">Todos los alumnos activos del grupo (<?= count($alumnos_grupo ?? []) ?>)</option>
                                <option value="pendientes">Solo alumnos pendientes de esta etapa</option>
                                <option value="seleccionados">Selección manual de alumnos...</option>
                            </select>
                            <div id="bulkStudentsChecklistBox" style="display: none; margin-top: 8px; max-height: 150px; overflow-y: auto; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 10px; background: #f8fafc;">
                                <div style="display: flex; justify-content: space-between; margin-bottom: 6px; font-size: 0.75rem;">
                                    <a href="javascript:void(0)" onclick="setAllBulkChecks(true)" style="color: #0284c7; font-weight: 700;">Marcar todos</a>
                                    <a href="javascript:void(0)" onclick="setAllBulkChecks(false)" style="color: #64748b; font-weight: 700;">Desmarcar todos</a>
                                </div>
                                <?php if (!empty($alumnos_grupo)): foreach ($alumnos_grupo as $alB): ?>
                                    <label style="display: flex; align-items: center; gap: 6px; font-size: 0.8rem; padding: 3px 0; cursor: pointer;">
                                        <input type="checkbox" class="bulk-alumno-chk" value="<?= (int)$alB['alumno_id'] ?>" checked>
                                        <span><?= htmlspecialchars(trim($alB['primer_apellido'] . ' ' . $alB['segundo_apellido'] . ', ' . $alB['nombre'])) ?></span>
                                    </label>
                                <?php endforeach; endif; ?>
                            </div>
                        </div>

                        <div style="margin-bottom: 1rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Asunto</label>
                            <input type="text" id="bulkAsunto" class="form-control-edit" style="width: 100%;" value="Correo de bienvenida y claves de acceso" required>
                        </div>

                        <div style="margin-bottom: 1.25rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 4px;">Contenido / Observaciones (se guardará en el historial de todos)</label>
                            <textarea id="bulkNotas" class="form-control-edit" rows="4" style="width: 100%; min-height: 110px; height: auto; padding: 10px 12px; font-size: 0.88rem; line-height: 1.5; resize: vertical;" placeholder="Ej: Se envía correo de bienvenida con instrucciones y claves de acceso al campus..." required></textarea>
                        </div>

                        <div style="display: flex; justify-content: flex-end; gap: 10px;">
                            <button type="button" class="btn btn-secondary" onclick="closeBulkTutoriaModal()">Cancelar</button>
                            <button type="submit" id="btnSubmitBulkTutoria" class="btn btn-primary" style="background: #4f46e5; border: none; font-weight: 700;">
                                <i class="fas fa-save"></i> Grabar en Historial del Grupo
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- JAVASCRIPT DE LA SUPER PANTALLA & MODALES  -->
            <!-- ========================================== -->
            <script>
            let currentFilterPill = 'todos';
            let currentWaAlumno = null;
            let parsedExcelRecords = [];

            // 1. Filtrado en vivo por texto (Nombre, DNI, Teléfono, Empresa)
            function filterAlumnos() {
                const term = (document.getElementById('liveSearchInput') ? document.getElementById('liveSearchInput').value : '').toLowerCase().trim();
                const rows = document.querySelectorAll('#tablaAlumnosSuper .alumno-row');

                rows.forEach(row => {
                    const matchText = !term || 
                        row.dataset.nombre.includes(term) ||
                        row.dataset.dni.includes(term) ||
                        row.dataset.telefono.includes(term) ||
                        row.dataset.empresa.includes(term);

                    let matchPill = true;
                    if (currentFilterPill === 'pte-inicio') matchPill = (row.dataset.inicio === '0');
                    else if (currentFilterPill === 'pte-mitad') matchPill = (row.dataset.mitad === '0');
                    else if (currentFilterPill === 'pte-7dias') matchPill = (row.dataset['7dias'] === '0');
                    else if (currentFilterPill === 'pte-cierre') matchPill = (row.dataset.cierre === '0');
                    else if (currentFilterPill === 'sin-campus') matchPill = (row.dataset.campus === '0');

                    if (matchText && matchPill) {
                        row.style.display = '';
                    } else {
                        row.style.display = 'none';
                    }
                });
            }

            // 2. Filtrado por pastillas interactivas
            function filterByPill(pillType) {
                currentFilterPill = pillType;
                document.querySelectorAll('.filter-pill').forEach(btn => {
                    if (btn.dataset.filter === pillType) {
                        btn.classList.add('active');
                    } else {
                        btn.classList.remove('active');
                    }
                });
                filterAlumnos();
            }

            function getTodayDateInput() {
                const now = new Date();
                const y = now.getFullYear();
                const m = String(now.getMonth() + 1).padStart(2, '0');
                const d = String(now.getDate()).padStart(2, '0');
                return `${y}-${m}-${d}`;
            }

            function getCurrentTimeInput() {
                const now = new Date();
                const hh = String(now.getHours()).padStart(2, '0');
                const mm = String(now.getMinutes()).padStart(2, '0');
                return `${hh}:${mm}`;
            }

            // 3. Modal de WhatsApp
            function openWhatsAppModal(alumno) {
                currentWaAlumno = alumno;
                document.getElementById('waAlumnoNombre').textContent = alumno.nombre;
                document.getElementById('waAlumnoTel').textContent = alumno.telefono || 'Sin teléfono';
                document.getElementById('waCursoNombre').textContent = alumno.curso;
                document.getElementById('waFecha').value = getTodayDateInput();
                document.getElementById('waHora').value = getCurrentTimeInput();
                document.getElementById('waTemplateSelect').value = 'bienvenida';
                applyWhatsAppTemplate();
                document.getElementById('modalWhatsApp').style.display = 'flex';
            }

            function closeWhatsAppModal() {
                document.getElementById('modalWhatsApp').style.display = 'none';
            }

            function applyWhatsAppTemplate() {
                if (!currentWaAlumno) return;
                const tmpl = document.getElementById('waTemplateSelect').value;
                const nombre = currentWaAlumno.primer_nombre || currentWaAlumno.nombre.split(' ')[0] || 'Alumno';
                const curso = currentWaAlumno.curso;
                const tutor = currentWaAlumno.tutor;
                let txt = '';
                let asunto = '';

                if (tmpl === 'bienvenida') {
                    asunto = 'WhatsApp: Bienvenida y Claves';
                    txt = `Hola ${nombre}, te damos la bienvenida al curso "${curso}". Te recordamos que tienes disponibles tus claves de acceso en el Campus Virtual. Tu tutor/a es ${tutor} y está a tu disposición para ayudarte. ¡Mucho ánimo con el inicio!`;
                } else if (tmpl === 'mitad') {
                    asunto = 'WhatsApp: Seguimiento mitad de curso';
                    txt = `Hola ${nombre}, te contactamos desde Grupo EFP para hacer seguimiento de tu curso "${curso}". ¿Cómo llevas el temario y los ejercicios? Recuerda que estamos aquí para resolver cualquier duda que tengas.`;
                } else if (tmpl === '7dias') {
                    asunto = 'WhatsApp: Aviso 7 días antes de fin';
                    txt = `Estimado/a ${nombre}, te recordamos que quedan sólo 7 días para la finalización del curso "${curso}". Es muy importante que completes las actividades y cuestionarios pendientes antes del cierre. ¡Un último esfuerzo!`;
                } else if (tmpl === 'cierre') {
                    asunto = 'WhatsApp: Cierre de curso y diploma';
                    txt = `Hola ${nombre}, el curso "${curso}" está finalizando. Por favor, asegúrate de haber completado la evaluación final y el cuestionario de calidad de Fundae para la tramitación de tu diploma. ¡Enhorabuena por tu participación!`;
                } else {
                    asunto = '';
                    txt = `Hola ${nombre}, me pongo en contacto contigo respecto al curso "${curso}".`;
                }

                const asuntoEl = document.getElementById('waAsunto');
                if (asuntoEl) {
                    asuntoEl.value = asunto;
                    if (tmpl === 'personalizado') {
                        asuntoEl.focus();
                    }
                }
                document.getElementById('waMessageText').value = txt;
            }

            function sendWhatsAppAndLog(openWa = true) {
                if (!currentWaAlumno) return;
                const tel = currentWaAlumno.telefono;
                if (openWa && !tel) {
                    alert('El alumno no tiene un número de teléfono registrado.');
                    return;
                }
                const msg = document.getElementById('waMessageText').value;
                const tmpl = document.getElementById('waTemplateSelect').value;
                const fecha = document.getElementById('waFecha').value || getTodayDateInput();
                const hora = document.getElementById('waHora').value || getCurrentTimeInput();
                const autoRegister = !openWa || document.getElementById('waCheckAutoRegister').checked;

                // Abrir enlace de WhatsApp Web si procede
                if (openWa) {
                    const waUrl = 'https://wa.me/34' + tel + '?text=' + encodeURIComponent(msg);
                    window.open(waUrl, '_blank');
                }

                // Si está marcado (o es solo registro), registrar en base de datos
                if (autoRegister) {
                    let etapa = 'general';
                    let defaultAsunto = 'Contacto por WhatsApp';
                    if (tmpl === 'bienvenida') { etapa = 'inicio'; defaultAsunto = 'WhatsApp: Bienvenida y Claves'; }
                    else if (tmpl === 'mitad') { etapa = 'mitad'; defaultAsunto = 'WhatsApp: Seguimiento mitad de curso'; }
                    else if (tmpl === '7dias') { etapa = '7dias'; defaultAsunto = 'WhatsApp: Aviso 7 días antes de fin'; }
                    else if (tmpl === 'cierre') { etapa = 'cierre'; defaultAsunto = 'WhatsApp: Cierre de curso y diploma'; }

                    const asuntoEl = document.getElementById('waAsunto');
                    const asunto = (asuntoEl && asuntoEl.value.trim() !== '') ? asuntoEl.value.trim() : defaultAsunto;

                    fetch('api_registrar_tutoria_rapida.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            alumno_id: currentWaAlumno.alumno_id,
                            matricula_id: currentWaAlumno.matricula_id,
                            curso_id: currentWaAlumno.accion_id,
                            grupo_id: currentWaAlumno.grupo_id,
                            forma: 'WhatsApp',
                            etapa: etapa,
                            asunto: asunto,
                            notas: msg,
                            fecha: fecha,
                            hora: hora
                        })
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.status === 'ok' || data.success) {
                            if (etapa && etapa !== 'general') {
                                const badge = document.getElementById('badge-' + etapa + '-' + currentWaAlumno.matricula_id);
                                if (badge) {
                                    badge.className = 'stage-badge done';
                                    let lbl = (etapa === '7dias' ? '7 Días' : (etapa === 'inicio' ? 'Inicio' : (etapa === 'mitad' ? 'Mitad' : 'Cierre')));
                                    badge.innerHTML = '<i class="fas fa-check"></i> ' + lbl;
                                }
                                incrementKpiCounter(etapa);
                            }
                            incrementAlumnoTutorias(currentWaAlumno.matricula_id);
                            appendTutoriaToHistorial({
                                id: data.tutoria_id,
                                grupo_id: currentWaAlumno.grupo_id,
                                can_delete: true,
                                fecha: data.fecha_display || new Date().toLocaleDateString('es-ES'),
                                hora: data.hora_display || hora,
                                alumno: currentWaAlumno.nombre,
                                forma: 'WhatsApp',
                                motivo: (tmpl === 'bienvenida' ? 'Bienvenida' : (tmpl === 'mitad' ? 'Mitad de curso' : (tmpl === '7dias' ? '7 días fin' : (tmpl === 'cierre' ? 'Cierre' : 'Seguimiento')))),
                                asunto: asunto,
                                notas: msg
                            });
                            showSuperToast('✅ Contacto por WhatsApp registrado en el seguimiento.');
                        } else {
                            alert('Error al registrar WhatsApp: ' + (data.error || data.message || 'Error desconocido'));
                        }
                    })
                    .catch(err => console.error(err));
                }

                closeWhatsAppModal();
            }

            // 4. Modal de Registro de Llamada
            function openStageModalFromBadge(data) {
                openCallModal(data);
            }

            function onCallFormaChange() {
                const forma = document.getElementById('callForma').value;
                const asuntoEl = document.getElementById('callAsunto');
                if (!asuntoEl) return;
                const cur = asuntoEl.value.trim();
                const defaults = ['Llamada de seguimiento', 'Contacto por WhatsApp', 'Correo electrónico de seguimiento', 'Mensaje en Plataforma (Aula Virtual)'];
                if (cur === '' || defaults.includes(cur)) {
                    if (forma === 'Email') asuntoEl.value = 'Correo electrónico de seguimiento';
                    else if (forma === 'Plataforma') asuntoEl.value = 'Mensaje en Plataforma (Aula Virtual)';
                    else if (forma === 'WhatsApp') asuntoEl.value = 'Contacto por WhatsApp';
                    else asuntoEl.value = 'Llamada de seguimiento';
                }
            }

            function openCallModal(data) {
                document.getElementById('callAlumnoNombre').textContent = data.nombre || '--';
                document.getElementById('callAlumnoId').value = data.alumno_id || '';
                document.getElementById('callMatriculaId').value = data.matricula_id || '';
                document.getElementById('callCursoId').value = data.curso_id || '';
                document.getElementById('callGrupoId').value = data.grupo_id || '';
                document.getElementById('callForma').value = data.forma || 'Teléfono';
                document.getElementById('callFecha').value = getTodayDateInput();
                document.getElementById('callHora').value = getCurrentTimeInput();
                if (data.etapa) {
                    document.getElementById('callEtapa').value = data.etapa;
                } else {
                    document.getElementById('callEtapa').value = 'inicio';
                }
                onCallFormaChange();
                document.getElementById('callNotas').value = '';
                document.getElementById('modalLlamada').style.display = 'flex';
            }

            function closeCallModal() {
                document.getElementById('modalLlamada').style.display = 'none';
            }

            function submitQuickCall(e) {
                e.preventDefault();
                const alumnoId = document.getElementById('callAlumnoId').value;
                const matId = document.getElementById('callMatriculaId').value;
                const cursoId = document.getElementById('callCursoId').value;
                const grupoId = document.getElementById('callGrupoId').value;
                const forma = document.getElementById('callForma').value || 'Teléfono';
                const fecha = document.getElementById('callFecha').value || getTodayDateInput();
                const hora = document.getElementById('callHora').value || getCurrentTimeInput();
                const etapa = document.getElementById('callEtapa').value;
                const asunto = document.getElementById('callAsunto').value;
                const notas = document.getElementById('callNotas').value;

                const btnSubmit = document.querySelector('#formQuickCall button[type="submit"]');
                if (btnSubmit) {
                    btnSubmit.disabled = true;
                    btnSubmit.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';
                }

                fetch('api_registrar_tutoria_rapida.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        alumno_id: alumnoId,
                        matricula_id: matId,
                        curso_id: cursoId,
                        grupo_id: grupoId,
                        forma: forma,
                        etapa: etapa,
                        asunto: asunto,
                        notas: notas,
                        fecha: fecha,
                        hora: hora
                    })
                })
                .then(r => r.json())
                .then(data => {
                    if (btnSubmit) {
                        btnSubmit.disabled = false;
                        btnSubmit.innerHTML = '<i class="fas fa-save"></i> Guardar';
                    }
                    if (data.status === 'ok' || data.success) {
                        if (etapa && etapa !== 'general') {
                            const badge = document.getElementById('badge-' + etapa + '-' + matId);
                            if (badge) {
                                badge.className = 'stage-badge done';
                                let lbl = (etapa === '7dias' ? '7 Días' : (etapa === 'inicio' ? 'Inicio' : (etapa === 'mitad' ? 'Mitad' : 'Cierre')));
                                badge.innerHTML = '<i class="fas fa-check"></i> ' + lbl;
                            }
                            incrementKpiCounter(etapa);
                        }
                        incrementAlumnoTutorias(matId);
                        appendTutoriaToHistorial({
                            id: data.tutoria_id,
                            grupo_id: grupoId,
                            can_delete: true,
                            fecha: data.fecha_display || new Date().toLocaleDateString('es-ES'),
                            hora: data.hora_display || hora,
                            alumno: document.getElementById('callAlumnoNombre').textContent,
                            forma: forma,
                            motivo: (etapa === 'inicio' ? 'Bienvenida' : (etapa === 'mitad' ? 'Mitad de curso' : (etapa === '7dias' ? '7 días fin' : (etapa === 'cierre' ? 'Cierre' : 'Seguimiento')))),
                            asunto: asunto,
                            notas: notas
                        });
                        closeCallModal();
                        showSuperToast('✅ Llamada registrada correctamente.');
                    } else {
                        alert('Error al registrar llamada: ' + (data.error || data.message || 'Error desconocido'));
                    }
                })
                .catch(err => {
                    if (btnSubmit) {
                        btnSubmit.disabled = false;
                        btnSubmit.innerHTML = '<i class="fas fa-save"></i> Guardar Llamada';
                    }
                    console.error(err);
                    alert('Error en la comunicación con el servidor al registrar la llamada.');
                });
            }

            // Cambiar entre Pestaña 1 (Alumnos) y Pestaña 2 (Historial)
            window.switchSuperTab = function(tabName) {
                const panelAlumnos = document.getElementById('panelSuperAlumnos');
                const panelHistorial = document.getElementById('panelSuperHistorial');
                const btnAlumnos = document.getElementById('tabBtnAlumnos');
                const btnHistorial = document.getElementById('tabBtnHistorial');

                if (tabName === 'alumnos') {
                    if (panelAlumnos) panelAlumnos.style.display = 'block';
                    if (panelHistorial) panelHistorial.style.display = 'none';
                    if (btnAlumnos) {
                        btnAlumnos.style.background = '#0284c7';
                        btnAlumnos.style.color = '#ffffff';
                        btnAlumnos.style.border = 'none';
                        btnAlumnos.style.boxShadow = '0 4px 14px rgba(2, 132, 199, 0.25)';
                    }
                    if (btnHistorial) {
                        btnHistorial.style.background = '#ffffff';
                        btnHistorial.style.color = '#475569';
                        btnHistorial.style.border = '1.5px solid #cbd5e1';
                        btnHistorial.style.boxShadow = 'none';
                    }
                    setTimeout(initThreeWayScrollSync, 50);
                } else if (tabName === 'historial') {
                    if (panelAlumnos) panelAlumnos.style.display = 'none';
                    if (panelHistorial) panelHistorial.style.display = 'block';
                    if (btnHistorial) {
                        btnHistorial.style.background = '#0284c7';
                        btnHistorial.style.color = '#ffffff';
                        btnHistorial.style.border = 'none';
                        btnHistorial.style.boxShadow = '0 4px 14px rgba(2, 132, 199, 0.25)';
                    }
                    if (btnAlumnos) {
                        btnAlumnos.style.background = '#ffffff';
                        btnAlumnos.style.color = '#475569';
                        btnAlumnos.style.border = '1.5px solid #cbd5e1';
                        btnAlumnos.style.boxShadow = 'none';
                    }
                }
            };

            // Filtrado del Historial de llamadas por texto
            window.filterHistorialCalls = function() {
                const term = (document.getElementById('historialSearchInput') ? document.getElementById('historialSearchInput').value : '').toLowerCase().trim();
                const rows = document.querySelectorAll('#tablaHistorialCalls .historial-call-row');
                const activeFormaBtn = document.querySelector('.hist-filter-pill.active');
                const formaFilter = activeFormaBtn ? activeFormaBtn.dataset.forma : 'todos';

                rows.forEach(r => {
                    const textMatch = !term || (r.dataset.search && r.dataset.search.includes(term));
                    const formaMatch = (formaFilter === 'todos') || (r.dataset.forma === formaFilter);
                    if (textMatch && formaMatch) {
                        r.style.display = '';
                    } else {
                        r.style.display = 'none';
                    }
                });
            };

            // Filtrado del Historial por canal (WhatsApp, Teléfono, Email)
            window.filterHistorialByForma = function(forma) {
                document.querySelectorAll('.hist-filter-pill').forEach(btn => {
                    if (btn.dataset.forma === forma) {
                        btn.classList.add('active');
                    } else {
                        btn.classList.remove('active');
                    }
                });
                filterHistorialCalls();
            };

            // Abrir historial y filtrar directamente por el alumno
            window.verHistorialAlumno = function(nombreAlumno) {
                switchSuperTab('historial');
                const input = document.getElementById('historialSearchInput');
                if (input) {
                    input.value = nombreAlumno;
                    filterHistorialCalls();
                    input.focus();
                }
            };

            // Notificación flotante Toast
            window.showSuperToast = function(msg, type = 'success') {
                let t = document.getElementById('superToastBox');
                if (!t) {
                    t = document.createElement('div');
                    t.id = 'superToastBox';
                    t.style.cssText = 'position: fixed; bottom: 24px; right: 24px; z-index: 999999; padding: 14px 22px; border-radius: 10px; font-weight: 700; font-size: 0.92rem; box-shadow: 0 8px 24px rgba(0,0,0,0.18); display: flex; align-items: center; gap: 10px; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); opacity: 0; transform: translateY(20px);';
                    document.body.appendChild(t);
                }
                t.style.background = (type === 'success' ? '#065f46' : '#991b1b');
                t.style.color = '#ffffff';
                t.innerHTML = msg;
                t.style.opacity = '1';
                t.style.transform = 'translateY(0)';
                setTimeout(() => {
                    t.style.opacity = '0';
                    t.style.transform = 'translateY(20px)';
                }, 3500);
            };

            // Incrementar / decrementar contadores en tarjetas superiores
            function updateKpiCounter(etapa, delta) {
                const cntEl = document.getElementById('kpi-cnt-' + etapa);
                if (!cntEl) return;
                let current = parseInt(cntEl.textContent) || 0;
                current = Math.max(0, current + delta);
                cntEl.textContent = current;
                const totalEl = document.getElementById('kpi-total-alumnos');
                const total = totalEl ? parseInt(totalEl.textContent) : 0;
                if (total > 0) {
                    const pct = Math.min(100, Math.round((current / total) * 100));
                    const pctEl = document.getElementById('kpi-pct-' + etapa);
                    if (pctEl) pctEl.textContent = pct + '% alumnos contactados';
                    const barEl = document.getElementById('kpi-bar-' + etapa);
                    if (barEl) barEl.style.width = pct + '%';
                }
            }
            function incrementKpiCounter(etapa) { updateKpiCounter(etapa, 1); }
            function decrementKpiCounter(etapa) { updateKpiCounter(etapa, -1); }

            // Incrementar / decrementar contador de tutorías del alumno
            function incrementAlumnoTutorias(matId) {
                const el = document.getElementById('tut-num-' + matId);
                if (el) {
                    let num = parseInt(el.textContent) || 0;
                    el.textContent = (num + 1);
                }
            }
            function decrementAlumnoTutorias(matId) {
                const el = document.getElementById('tut-num-' + matId);
                if (el) {
                    let num = parseInt(el.textContent) || 0;
                    el.textContent = Math.max(0, num - 1);
                }
            }

            // Actualizar contadores globales de la pestaña Historial
            function adjustHistorialCounts(delta) {
                ['historialTotalCount', 'cntHistTodos', 'tabCountHistorial'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) {
                        let c = parseInt(el.textContent) || 0;
                        el.textContent = Math.max(0, c + delta);
                    }
                });
            }

            // Eliminar registro de tutoría / llamada / WhatsApp / email
            window.deleteTutoriaRecord = function(tutoriaId, grupoId) {
                if (!confirm('¿Seguro que deseas eliminar este registro del historial?')) return;

                fetch('api_eliminar_tutoria.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        tutoria_id: tutoriaId,
                        grupo_id: grupoId || 0
                    })
                })
                .then(r => r.json())
                .then(data => {
                    if (data.status === 'ok' || data.success) {
                        const row = document.getElementById('historial-row-' + tutoriaId);
                        if (row) row.remove();
                        adjustHistorialCounts(-1);

                        if (data.matricula_id) {
                            decrementAlumnoTutorias(data.matricula_id);
                            if (data.stage_reverted) {
                                const etapa = data.stage_reverted;
                                const badge = document.getElementById('badge-' + etapa + '-' + data.matricula_id);
                                if (badge) {
                                    badge.className = 'stage-badge pending';
                                    badge.textContent = 'Pendiente';
                                    const parentRow = badge.closest('tr.alumno-row');
                                    if (parentRow) {
                                        parentRow.setAttribute('data-' + etapa, '0');
                                    }
                                }
                                decrementKpiCounter(etapa);
                            }
                        }

                        showSuperToast('🗑️ Registro eliminado correctamente.');
                    } else {
                        alert(data.error || 'No se pudo eliminar el registro.');
                    }
                })
                .catch(err => {
                    console.error(err);
                    alert('Error de conexión con el servidor al eliminar el registro.');
                });
            };

            // Añadir fila al historial en tiempo real
            function appendTutoriaToHistorial(item) {
                const tbody = document.querySelector('#tablaHistorialCalls tbody');
                if (!tbody) return;
                const emptyRow = document.getElementById('rowNoHistorial');
                if (emptyRow) emptyRow.remove();

                const tr = document.createElement('tr');
                tr.className = 'historial-call-row';
                if (item.id) tr.id = 'historial-row-' + item.id;
                const fLow = (item.forma || '').toLowerCase();
                let fKey = 'otro', fIcon = 'fas fa-comment', fStyle = 'background: #f1f5f9; color: #334155;';
                if (fLow.includes('what')) {
                    fKey = 'whatsapp'; fIcon = 'fab fa-whatsapp'; fStyle = 'background: #dcfce7; color: #166534;';
                } else if (fLow.includes('tel')) {
                    fKey = 'telefono'; fIcon = 'fas fa-phone-alt'; fStyle = 'background: #e0f2fe; color: #0369a1;';
                } else if (fLow.includes('mail') || fLow.includes('correo')) {
                    fKey = 'email'; fIcon = 'fas fa-envelope'; fStyle = 'background: #f3e8ff; color: #6b21a8;';
                } else if (fLow.includes('plat') || fLow.includes('moodle')) {
                    fKey = 'plataforma'; fIcon = 'fas fa-laptop'; fStyle = 'background: #eef2ff; color: #4338ca;';
                }
                tr.dataset.forma = fKey;
                tr.dataset.search = (item.alumno + ' ' + item.asunto + ' ' + item.notas).toLowerCase();
                const tutorNombre = <?= json_encode($_SESSION['nombre_completo'] ?? 'Tutor') ?>;
                const actionHtml = (item.id && item.can_delete)
                    ? `<button type="button" onclick="deleteTutoriaRecord(${item.id}, ${item.grupo_id || 0})" title="Borrar este registro" style="background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; padding: 6px 10px; border-radius: 8px; cursor: pointer; font-size: 0.8rem; transition: all 0.2s;"><i class="fas fa-trash-alt"></i></button>`
                    : '';

                tr.innerHTML = `
                    <td style="white-space: nowrap; font-size: 0.82rem;">
                        <div style="font-weight: 700; color: #0f172a;">${item.fecha}</div>
                        <div style="font-size: 0.72rem; color: #64748b;">${item.hora}</div>
                    </td>
                    <td><div style="font-weight: 700; color: #0f172a; font-size: 0.85rem;">${item.alumno}</div></td>
                    <td><span style="font-size: 0.8rem; color: #334155;">--</span></td>
                    <td style="text-align: center;">
                        <span style="display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-weight: 700; font-size: 0.75rem; ${fStyle}">
                            <i class="${fIcon}"></i> ${item.forma}
                        </span>
                    </td>
                    <td><span style="font-size: 0.8rem; font-weight: 700; color: #0f172a; background: #f1f5f9; padding: 3px 8px; border-radius: 6px;">${item.motivo}</span></td>
                    <td><div style="font-size: 0.8rem; font-weight: 600; color: #334155;">${tutorNombre}</div></td>
                    <td>
                        <div style="font-weight: 700; color: #0f172a; font-size: 0.82rem; margin-bottom: 2px;">${item.asunto}</div>
                        <div style="font-size: 0.78rem; color: #475569; line-height: 1.4;">${item.notas}</div>
                    </td>
                    <td style="text-align: center; white-space: nowrap;">${actionHtml}</td>
                `;
                tbody.prepend(tr);

                adjustHistorialCounts(1);
            }

            // 4B. Modal de Registro Masivo (Email / Plataforma / WhatsApp / Teléfono)
            window.openBulkTutoriaModal = function() {
                document.getElementById('bulkFecha').value = getTodayDateInput();
                document.getElementById('bulkHora').value = getCurrentTimeInput();
                document.getElementById('bulkModo').value = 'todos';
                toggleBulkStudentChecklist();
                updateBulkDefaults();
                document.getElementById('bulkNotas').value = '';
                document.getElementById('modalBulkTutoria').style.display = 'flex';
            };

            window.closeBulkTutoriaModal = function() {
                document.getElementById('modalBulkTutoria').style.display = 'none';
            };

            window.toggleBulkStudentChecklist = function() {
                const modo = document.getElementById('bulkModo').value;
                const box = document.getElementById('bulkStudentsChecklistBox');
                if (box) box.style.display = (modo === 'seleccionados') ? 'block' : 'none';
            };

            window.setAllBulkChecks = function(checked) {
                document.querySelectorAll('.bulk-alumno-chk').forEach(c => { c.checked = checked; });
            };

            window.updateBulkDefaults = function() {
                const forma = document.getElementById('bulkForma').value;
                const etapa = document.getElementById('bulkEtapa').value;
                const asuntoEl = document.getElementById('bulkAsunto');
                if (!asuntoEl) return;

                let etapaTxt = 'Seguimiento del curso';
                if (etapa === 'inicio') etapaTxt = 'Bienvenida y claves de acceso';
                else if (etapa === 'mitad') etapaTxt = 'Seguimiento 25% / Mitad de curso';
                else if (etapa === '7dias') etapaTxt = 'Seguimiento 50% / Aviso fin de curso';
                else if (etapa === 'cierre') etapaTxt = 'Cierre de curso y encuesta/diploma';

                if (forma === 'Email') asuntoEl.value = 'Correo: ' + etapaTxt;
                else if (forma === 'Plataforma') asuntoEl.value = 'Mensaje en Plataforma: ' + etapaTxt;
                else if (forma === 'WhatsApp') asuntoEl.value = 'WhatsApp grupal: ' + etapaTxt;
                else asuntoEl.value = etapaTxt;
            };

            window.submitBulkTutoria = function(e) {
                e.preventDefault();
                const forma = document.getElementById('bulkForma').value;
                const etapa = document.getElementById('bulkEtapa').value;
                const fecha = document.getElementById('bulkFecha').value || getTodayDateInput();
                const hora = document.getElementById('bulkHora').value || getCurrentTimeInput();
                const modo = document.getElementById('bulkModo').value;
                const asunto = document.getElementById('bulkAsunto').value.trim();
                const notas = document.getElementById('bulkNotas').value.trim();

                let alumnoIds = [];
                if (modo === 'seleccionados') {
                    document.querySelectorAll('.bulk-alumno-chk:checked').forEach(c => alumnoIds.push(parseInt(c.value, 10)));
                    if (alumnoIds.length === 0) {
                        alert('Debes marcar al menos un alumno.');
                        return;
                    }
                }

                const btn = document.getElementById('btnSubmitBulkTutoria');
                if (btn) {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Grabando...';
                }

                fetch('api_registrar_tutoria_masiva.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        grupo_id: <?= (int)($grupo_id ?? 0) ?>,
                        accion_id: <?= (int)($accion_id ?? 0) ?>,
                        forma: forma,
                        etapa: etapa,
                        fecha: fecha,
                        hora: hora,
                        modo: modo,
                        alumno_ids: alumnoIds,
                        asunto: asunto,
                        notas: notas
                    })
                })
                .then(r => r.json())
                .then(data => {
                    if (data.status === 'ok' || data.success) {
                        closeBulkTutoriaModal();
                        showSuperToast('✅ ' + (data.message || 'Registros grabados correctamente.'));
                        setTimeout(() => { window.location.reload(); }, 900);
                    } else {
                        alert(data.error || 'No se pudieron registrar las tutorías.');
                        if (btn) {
                            btn.disabled = false;
                            btn.innerHTML = '<i class="fas fa-save"></i> Grabar en Historial del Grupo';
                        }
                    }
                })
                .catch(err => {
                    console.error(err);
                    alert('Error de conexión con el servidor.');
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-save"></i> Grabar en Historial del Grupo';
                    }
                });
            };

            // 5. Modal de Volcar Tutorías (Excel)
            function filterImportGrupoOptions() {
                const inp = document.getElementById('filterImportGrupoInput');
                const sel = document.getElementById('importTargetGrupo');
                if (!inp || !sel) return;
                const term = inp.value.toLowerCase().trim();
                let firstVisible = null;
                Array.from(sel.options).forEach(opt => {
                    const txt = opt.textContent.toLowerCase();
                    const match = !term || txt.includes(term);
                    opt.style.display = match ? '' : 'none';
                    if (match && !firstVisible) firstVisible = opt;
                });
                if (firstVisible && sel.selectedOptions[0] && sel.selectedOptions[0].style.display === 'none') {
                    firstVisible.selected = true;
                }
            }

            function openImportTutoriasModal() {
                parsedExcelRecords = [];
                const filterInp = document.getElementById('filterImportGrupoInput');
                if (filterInp) {
                    filterInp.value = '';
                    filterImportGrupoOptions();
                }
                document.getElementById('excelFileInput').value = '';
                document.getElementById('importPreviewContainer').style.display = 'none';
                document.getElementById('importStatusMessage').style.display = 'none';
                document.getElementById('btnSubmitImport').disabled = true;
                document.getElementById('dropzoneText').textContent = 'Arrastre su archivo Excel aquí o haga clic para seleccionarlo';
                document.getElementById('modalImportTutorias').style.display = 'flex';
            }

            function closeImportTutoriasModal() {
                document.getElementById('modalImportTutorias').style.display = 'none';
            }

            function handleExcelUpload(e) {
                const file = e.target.files[0];
                if (!file) return;

                document.getElementById('dropzoneText').innerHTML = '<strong>' + file.name + '</strong> (' + Math.round(file.size / 1024) + ' KB)';
                
                const reader = new FileReader();
                reader.onload = function(evt) {
                    try {
                        const data = new Uint8Array(evt.target.result);
                        const workbook = XLSX.read(data, { type: 'array' });
                        const firstSheet = workbook.Sheets[workbook.SheetNames[0]];
                        const matrix = XLSX.utils.sheet_to_json(firstSheet, { header: 1, defval: '', raw: false });

                        if (!matrix || matrix.length === 0) {
                            alert('El archivo Excel está vacío o no tiene filas válidas.');
                            return;
                        }

                        // 1. Localizar la fila real de encabezados (ej: Nº, Apellidos, Nombre, NIF, Forma, Fecha, Asunto, Observaciones)
                        let headerIdx = -1;
                        let cols = { apellidos: -1, nombre: -1, dni: -1, telefono: -1, forma: -1, fecha: -1, hora: -1, asunto: -1, notas: -1 };

                        for (let i = 0; i < Math.min(matrix.length, 30); i++) {
                            const row = matrix[i] || [];
                            let temp = { apellidos: -1, nombre: -1, dni: -1, telefono: -1, forma: -1, fecha: -1, hora: -1, asunto: -1, notas: -1 };
                            let score = 0;

                            row.forEach((cell, cIdx) => {
                                const h = String(cell || '').toLowerCase().trim()
                                    .normalize('NFD').replace(/[\u0300-\u036f]/g, '');
                                if (!h) return;
                                if (h.includes('apellido')) { temp.apellidos = cIdx; score++; }
                                else if (h === 'nombre' || h.includes('alumno') || h.includes('nombre')) { if (temp.nombre === -1) { temp.nombre = cIdx; score++; } }
                                else if (h === 'nif' || h === 'dni' || h === 'nie' || h.includes('dni') || h.includes('nif')) { temp.dni = cIdx; score++; }
                                else if (h.includes('tel') || h.includes('movil')) { temp.telefono = cIdx; }
                                else if (h === 'forma' || h.includes('canal') || h.includes('forma')) { temp.forma = cIdx; score++; }
                                else if (h === 'fecha' || h.includes('fecha')) { if (temp.fecha === -1) { temp.fecha = cIdx; score++; } }
                                else if (h === 'hora' || h.includes('hora')) { temp.hora = cIdx; }
                                else if (h.includes('asunto') || h.includes('motivo')) { temp.asunto = cIdx; score++; }
                                else if (h.includes('observacion') || h.includes('nota') || h.includes('detalle')) { temp.notas = cIdx; score++; }
                            });

                            if (score >= 3 && (temp.dni !== -1 || temp.nombre !== -1) && (temp.fecha !== -1 || temp.asunto !== -1)) {
                                headerIdx = i;
                                cols = temp;
                                break;
                            }
                        }

                        if (headerIdx === -1) {
                            alert('No se pudieron detectar las columnas de tutorías (Nombre/NIF, Fecha, Asunto) en el archivo Excel.');
                            return;
                        }

                        // 2. Recorrer filas de datos propagando el último alumno (formato agrupado de Intranet antigua)
                        const normalized = [];
                        let lastStudent = null;

                        for (let i = headerIdx + 1; i < matrix.length; i++) {
                            const row = matrix[i] || [];
                            const getVal = (idx) => (idx >= 0 && row[idx] !== undefined && row[idx] !== null) ? String(row[idx]).trim() : '';

                            let apellidos = getVal(cols.apellidos);
                            let nombre = getVal(cols.nombre);
                            let dni = getVal(cols.dni);
                            let telefono = getVal(cols.telefono);
                            const forma = getVal(cols.forma);
                            let fechaRaw = getVal(cols.fecha);
                            let horaRaw = getVal(cols.hora);
                            const asunto = getVal(cols.asunto);
                            const notas = getVal(cols.notas);

                            // Ignorar filas de pie de informe ("Fecha: ...", "Firmado:") o completamente vacías
                            const apLower = apellidos.toLowerCase();
                            if (apLower.startsWith('fecha:') || apLower.startsWith('firmado:')) continue;
                            if (!apellidos && !nombre && !dni && !forma && !fechaRaw && !asunto && !notas) continue;

                            // Si trae datos de alumno, actualizar alumno activo
                            if (dni || nombre || apellidos) {
                                lastStudent = { apellidos, nombre, dni, telefono };
                            } else if (lastStudent && (forma || fechaRaw || asunto || notas)) {
                                apellidos = lastStudent.apellidos;
                                nombre = lastStudent.nombre;
                                dni = lastStudent.dni;
                                telefono = lastStudent.telefono;
                            } else {
                                continue;
                            }

                            // Separar fecha y hora si vienen juntas (ej. "15/09/2026 13:00:00" o "9/15/26 13:00")
                            let fecha = fechaRaw;
                            let hora = horaRaw;
                            const dtMatch = fechaRaw.match(/^(\d{1,2}\/\d{1,2}\/\d{2,4}|\d{4}-\d{2}-\d{2})\s+(\d{1,2}:\d{2}(?::\d{2})?)/);
                            if (dtMatch) {
                                fecha = dtMatch[1];
                                if (!hora) hora = dtMatch[2];
                            }

                            // Normalizar año de 2 dígitos si SheetJS devuelve MM/DD/YY o DD/MM/YY
                            const shortYearMatch = fecha.match(/^(\d{1,2})\/(\d{1,2})\/(\d{2})$/);
                            if (shortYearMatch) {
                                let p1 = parseInt(shortYearMatch[1], 10);
                                let p2 = parseInt(shortYearMatch[2], 10);
                                let yr = '20' + shortYearMatch[3];
                                // Si p2 > 12, SheetJS formateó como M/D/YY (ej. 9/15/26 -> 15/09/2026)
                                if (p2 > 12) {
                                    fecha = String(p2).padStart(2, '0') + '/' + String(p1).padStart(2, '0') + '/' + yr;
                                } else {
                                    fecha = String(p1).padStart(2, '0') + '/' + String(p2).padStart(2, '0') + '/' + yr;
                                }
                            }

                            if ((nombre || apellidos || dni) && (fecha || asunto || notas || forma)) {
                                normalized.push({
                                    dni: dni,
                                    nombre: nombre,
                                    apellidos: apellidos,
                                    telefono: telefono,
                                    forma: forma || 'Teléfono',
                                    fecha: fecha,
                                    hora: hora,
                                    asunto: asunto || 'Seguimiento del curso',
                                    observaciones: notas,
                                    notas: notas
                                });
                            }
                        }

                        if (normalized.length === 0) {
                            alert('No se encontraron registros válidos de tutorías dentro del Excel.');
                            return;
                        }

                        parsedExcelRecords = normalized;
                        showExcelPreview(normalized);
                    } catch (err) {
                        alert('Error al leer el archivo Excel: ' + err.message);
                    }
                };
                reader.readAsArrayBuffer(file);
            }

            function showExcelPreview(rows) {
                const tbody = document.getElementById('previewTableBody');
                tbody.innerHTML = '';

                let studentCount = new Set();
                let validCount = 0;

                rows.forEach((r) => {
                    const nombreCompleto = ((r.apellidos ? r.apellidos + ', ' : '') + (r.nombre || '')).trim();
                    const dni = r.dni || '';
                    const fecha = (r.fecha || '--') + (r.hora ? ' ' + r.hora.substring(0, 5) : '');
                    const asunto = r.asunto || '--';

                    if (nombreCompleto || dni) {
                        validCount++;
                        if (dni) studentCount.add(dni.toUpperCase());
                        else if (nombreCompleto) studentCount.add(nombreCompleto.toUpperCase());

                        if (validCount <= 25) {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9; font-weight: 600;">${nombreCompleto || '--'}</td>
                                <td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9;"><code>${dni || '--'}</code></td>
                                <td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9;">${fecha}</td>
                                <td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9;">${asunto}</td>
                            `;
                            tbody.appendChild(tr);
                        }
                    }
                });

                document.getElementById('previewCountBadge').textContent = validCount + ' registros listos';
                document.getElementById('previewStudentsBadge').textContent = studentCount.size + ' alumnos detectados';
                document.getElementById('importPreviewContainer').style.display = 'block';
                document.getElementById('btnSubmitImport').disabled = (validCount === 0);
            }

            function submitExcelImport(e) {
                e.preventDefault();
                if (!parsedExcelRecords || parsedExcelRecords.length === 0) {
                    alert('No hay registros cargados del Excel.');
                    return;
                }

                const selGrupo = document.getElementById('importTargetGrupo');
                const targetGrupoId = selGrupo.value;
                const targetAccionId = selGrupo.options[selGrupo.selectedIndex].dataset.accion || '';

                const btn = document.getElementById('btnSubmitImport');
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Procesando e importando...';

                const statusBox = document.getElementById('importStatusMessage');
                statusBox.style.display = 'block';
                statusBox.style.background = '#e0f2fe';
                statusBox.style.color = '#0369a1';
                statusBox.textContent = 'Enviando registros al servidor...';

                fetch('api_importar_tutorias.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        grupo_id: targetGrupoId,
                        accion_id: targetAccionId,
                        registros: parsedExcelRecords
                    })
                })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'ok' || res.success) {
                        statusBox.style.background = '#dcfce7';
                        statusBox.style.color = '#15803d';
                        const alCount = res.alumnos_actualizados || res.alumnos_count || 0;
                        const updCount = res.actualizadas || 0;
                        statusBox.innerHTML = `<strong>¡Importación completada!</strong> Se insertaron ${res.insertadas} tutorías${updCount ? ' (y ' + updCount + ' actualizadas)' : ''} para ${alCount} alumnos en el grupo.`;
                        setTimeout(() => {
                            window.location.href = 'tutorias.php?grupo_id=' + targetGrupoId;
                        }, 1800);
                    } else {
                        statusBox.style.background = '#fee2e2';
                        statusBox.style.color = '#b91c1c';
                        statusBox.textContent = 'Error: ' + (res.error || res.message || 'No se pudo completar la importación.');
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-upload"></i> Confirmar y Volcar a Base de Datos';
                    }
                })
                .catch(err => {
                    statusBox.style.background = '#fee2e2';
                    statusBox.style.color = '#b91c1c';
                    statusBox.textContent = 'Error de conexión con el servidor.';
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-upload"></i> Confirmar y Volcar a Base de Datos';
                });
            }

            // Cerrar modales al hacer clic fuera del recuadro
            window.addEventListener('click', function(e) {
                if (e.target && e.target.classList && e.target.classList.contains('modal-backdrop-custom')) {
                    e.target.style.display = 'none';
                    e.target.classList.remove('show');
                }
            });

            // ==========================================
            // CONTROL DE SCROLL LATERAL SINCRONIZADO
            // ==========================================
            window.scrollToSuperCol = function(step) {
                const c = document.getElementById('superTableResponsive');
                if (!c) return;
                let target = 0;
                if (step === 'inicio') {
                    target = 0;
                } else if (step === 'mitad') {
                    target = 480;
                } else if (step === '7dias') {
                    target = 620;
                } else if (step === 'cierre') {
                    target = 760;
                } else if (step === 'actions') {
                    target = c.scrollWidth || 1650;
                }
                c.scrollTo({ left: target, behavior: 'smooth' });
            };

            window.scrollSuperTableByStep = function(delta) {
                const c = document.getElementById('superTableResponsive');
                if (!c) return;
                c.scrollBy({ left: delta, behavior: 'smooth' });
            };

            // Compatibilidad hacia atrás
            window.scrollSuperTable = window.scrollToSuperCol;
            window.scrollSuperTableBy = window.scrollSuperTableByStep;

            function initThreeWayScrollSync() {
                const tableC = document.getElementById('superTableResponsive');
                const topBar = document.getElementById('topFullScrollBar');
                const bottomBar = document.getElementById('bottomFullScrollBar');
                const topTrack = document.getElementById('topFullScrollTrack');
                const bottomTrack = document.getElementById('bottomFullScrollTrack');
                const table = document.getElementById('tablaAlumnosSuper');

                if (!tableC) return;

                function syncWidths() {
                    const tableW = table ? table.offsetWidth : 1650;
                    const w = Math.max(1650, tableW, tableC.scrollWidth);
                    if (topTrack) topTrack.style.width = w + 'px';
                    if (bottomTrack) bottomTrack.style.width = w + 'px';
                }

                syncWidths();
                window.addEventListener('resize', syncWidths);

                let activeScroller = null;
                let clearTimer = null;

                function bindSync(source, targets) {
                    if (!source) return;
                    source.addEventListener('scroll', function() {
                        if (activeScroller && activeScroller !== source) return;
                        activeScroller = source;
                        const sl = source.scrollLeft;
                        targets.forEach(function(o) {
                            if (o && Math.abs(o.scrollLeft - sl) > 1) {
                                o.scrollLeft = sl;
                            }
                        });
                        clearTimeout(clearTimer);
                        clearTimer = setTimeout(function() {
                            activeScroller = null;
                        }, 50);
                    }, { passive: true });
                }

                bindSync(topBar, [tableC, bottomBar]);
                bindSync(tableC, [topBar, bottomBar]);
                bindSync(bottomBar, [tableC, topBar]);

                // Soporte para Shift + Rueda de ratón para scroll lateral fluido
                tableC.addEventListener('wheel', function(e) {
                    if (e.shiftKey && e.deltaY !== 0) {
                        tableC.scrollLeft += e.deltaY;
                        e.preventDefault();
                    }
                }, { passive: false });
            }

            // Asegurar que al cargar la página todos los modales estén ocultos e inicializar scroll
            document.addEventListener('DOMContentLoaded', function() {
                document.querySelectorAll('.modal-backdrop-custom').forEach(m => {
                    m.style.display = 'none';
                    m.classList.remove('show');
                });
                initThreeWayScrollSync();
            });
            </script>


        </main>
    </div>
</body>
</html>
