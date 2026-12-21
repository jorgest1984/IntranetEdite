<?php
// documentacion_didactica.php
require_once 'includes/auth.php';
require_once 'includes/config.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_LECTURA, ROLE_TUTOR, ROLE_ADMINISTRATIVO, ROLE_PRACTICAS])) {
    header("Location: dashboard.php");
    exit();
}

$grupo_id = isset($_GET['grupo_id']) ? intval($_GET['grupo_id']) : 0;
if (!$grupo_id) {
    die("Se requiere el ID del grupo.");
}

// Fetch group info
$stmt = $pdo->prepare("
    SELECT g.numero_grupo, g.accion_id, af.id as af_id, COALESCE(c.nombre_largo, af.titulo) as curso_titulo, COALESCE(c.nombre_corto, af.abreviatura) as curso_codigo
    FROM grupos g
    JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN cursos c ON af.curso_id = c.id
    WHERE g.id = ?
");
$stmt->execute([$grupo_id]);
$grupo = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$grupo) {
    die("Grupo no encontrado.");
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <link rel="icon" type="image/png" href="/img/logo_efp.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Documentación Didáctica - <?= APP_NAME ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <style>
        .didactica-container {
            background: #ffffff;
            padding: 2.5rem;
            border-radius: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            max-width: 1200px;
            margin: 0 auto;
        }

        .didactica-title {
            font-size: 1.75rem;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 0.5rem;
        }

        .didactica-subtitle {
            font-size: 1.5rem;
            font-weight: 700;
            color: #334155;
            margin-bottom: 2rem;
            text-transform: uppercase;
        }

        .didactica-instruction {
            font-size: 1rem;
            color: #475569;
            margin-bottom: 1.5rem;
        }

        .didactica-links {
            list-style-type: disc;
            padding-left: 2rem;
            margin-bottom: 3rem;
        }

        .didactica-links li {
            margin-bottom: 0.5rem;
        }

        .didactica-links a {
            color: #2563eb;
            text-decoration: none;
            font-size: 0.95rem;
        }

        .didactica-links a:hover {
            text-decoration: underline;
        }

        .notas-section h2 {
            font-size: 1.5rem;
            font-weight: 600;
            color: #0f172a;
            margin-bottom: 1rem;
        }

        .notas-section p {
            font-size: 0.95rem;
            line-height: 1.6;
            color: #334155;
            margin-bottom: 1rem;
        }

        mark.yellow-highlight {
            background-color: #fef08a;
            padding: 0 0.2rem;
            color: #000;
        }
    </style>
</head>
<body>
<div class="app-container">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main-content">
        <header class="page-header" style="margin-bottom: 1rem;">
            <div class="page-title">
                <h1>Área de Documentación Didáctica</h1>
            </div>
            <div class="page-actions">
                <a href="documentacion.php" class="btn btn-secondary">Volver a Documentación</a>
            </div>
        </header>

        <div class="didactica-container">
            <h1 class="didactica-title">Documentación del grupo <?= htmlspecialchars($grupo['numero_grupo']) ?></h1>
            <div class="didactica-subtitle">
                <?= htmlspecialchars($grupo['curso_codigo'] ? $grupo['curso_codigo'] . ' - ' : '') ?><?= htmlspecialchars($grupo['curso_titulo']) ?>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; flex-wrap: wrap; gap: 10px;">
                <p class="didactica-instruction" style="margin: 0;">Selecciona el documento que deseas generar y descargar:</p>
                <a href="editar_unidades.php?id=<?= $grupo['accion_id'] ?>&grupo_id=<?= $grupo_id ?>" style="background: #0284c7; color: #fff; text-decoration: none; padding: 6px 14px; border-radius: 6px; font-weight: 700; font-size: 0.84rem; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-edit"></i> Ver / Editar Unidades Didácticas
                </a>
            </div>

            <ul class="didactica-links">
                <li><a href="word_programacion_didactica.php?grupo_id=<?= $grupo_id ?>">Programación didáctica</a></li>
                <li style="display: flex; align-items: center; gap: 10px;">
                    <a href="pdf_planificacion_didactica.php?grupo_id=<?= $grupo_id ?>" target="_blank" style="font-weight: 800; color: #dc2626;">
                        <i class="fas fa-file-pdf"></i> Planificación didáctica (PDF)
                    </a>
                    <span style="color: #94a3b8;">·</span>
                    <a href="word_planificacion_didactica.php?grupo_id=<?= $grupo_id ?>" style="color: #2563eb; font-size: 0.9em;">
                        <i class="fas fa-file-word"></i> (Word)
                    </a>
                </li>
                <li><a href="word_planificacion_evaluacion.php?grupo_id=<?= $grupo_id ?>">Planificación de la evaluación</a></li>
                <li>
                    <a href="pdf_contenidos_herramientas_informes.php?grupo_id=<?= $grupo_id ?>" target="_blank" style="font-weight: 800; color: #dc2626;">
                        <i class="fas fa-file-pdf"></i> Contenidos, herramientas e informes (PDF)
                    </a>
                </li>
                <li><a href="word_justificante_comunicacion.php?grupo_id=<?= $grupo_id ?>">Justificante de comunicación con la administración sobre la preselección de desempleados</a></li>
                <li><a href="word_cumplimiento_requisitos.php?grupo_id=<?= $grupo_id ?>">Cumplimiento de los requisitos de acceso de los alumnos</a></li>
                <li><a href="word_criterios_seleccion.php?grupo_id=<?= $grupo_id ?>">Criterios para la selección de participantes en funcion de requisitos de formación</a></li>
            </ul>

            <div class="notas-section">
                <h2>Notas</h2>
                <p>Los textos resaltados con <mark class="yellow-highlight">marcador amarillo</mark> tienen que modificarse manualmente.</p>
                <p>Si las fechas no aparecen es porque no están establecidas aún en el grupo y hay que avisar a Administración.</p>
                <p>Los objetivos generales y específicos, así como el título del supuesto práctico, tienen que estar descritos en la ficha del curso en la intranet.</p>
                <p>Si no aparecen las unidades didácticas es porque no están establecidas en el curso. Hay que insertarlas en la ficha del mismo, haciendo clic en el enlace <strong>Ver / Editar unidades</strong>, indicando la programación de horas de cada unidad.</p>
                <p>Las fechas de la <strong>Planificación didáctica</strong> se calculan automáticamente en base a la asignación de horas de las unidades didácticas. Por favor, comprobar la planificación y ajustar la fecha de la <strong>Evaluación intermedia</strong> provisional para que concuerde con la mitad del curso. Si es necesario modificar la fecha intermedia, por favor, avisar al coordinador de tutores para que lo verifique.</p>
            </div>
        </div>
    </main>
</div>
</body>
</html>
