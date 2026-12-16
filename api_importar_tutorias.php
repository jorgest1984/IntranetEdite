<?php
// api_importar_tutorias.php - Endpoint para volcar/importar tutorías desde Excel (JSON)
header('Content-Type: application/json; charset=utf-8');
require_once 'includes/config.php';
require_once 'includes/auth.php';

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_LECTURA])) {
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input && !empty($_POST['data'])) {
    $input = json_decode($_POST['data'], true);
}

if (!$input || empty($input['registros']) || !is_array($input['registros'])) {
    echo json_encode(['success' => false, 'error' => 'No se han recibido registros válidos para importar.']);
    exit();
}

$grupo_id = !empty($input['grupo_id']) ? intval($input['grupo_id']) : 0;
$accion_id = !empty($input['accion_id']) ? intval($input['accion_id']) : 0;

if (!$grupo_id) {
    echo json_encode(['success' => false, 'error' => 'Debe especificar el grupo de destino.']);
    exit();
}

// Obtener info del grupo
$stmtG = $pdo->prepare("
    SELECT g.*, af.id as af_id, af.curso_id, af.titulo as curso_titulo, g.tutor_id,
           COALESCE(p.convocatoria_id, c.id) as conv_id
    FROM grupos g
    JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN planes p ON af.plan_id = p.id
    LEFT JOIN convocatorias c ON (p.convocatoria_id = c.id OR c.codigo_expediente = g.expediente)
    WHERE g.id = ?
    LIMIT 1
");
$stmtG->execute([$grupo_id]);
$grupo = $stmtG->fetch(PDO::FETCH_ASSOC);

if (!$grupo) {
    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'El grupo especificado no existe.']);
    exit();
}

// Validar que el grupo ya haya finalizado (no se permite volcar en grupos en curso o próximos)
$todayStr = date('Y-m-d');
if (!empty($grupo['fecha_inicio']) && !empty($grupo['fecha_fin']) && $todayStr <= $grupo['fecha_fin']) {
    echo json_encode([
        'success' => false,
        'status' => 'error',
        'error' => 'Solo se pueden cargar tutorías desde Excel en acciones formativas/grupos ya finalizados.'
    ]);
    exit();
}

if (!$accion_id) {
    $accion_id = (int)$grupo['af_id'];
}
$curso_base_id = (int)($grupo['curso_id'] ?? 0);
$tutor_id = !empty($input['tutor_id']) ? intval($input['tutor_id']) : ((int)($grupo['tutor_id'] ?? 0) ?: ($_SESSION['user_id'] ?? 1));
$convocatoria_id = (int)($grupo['conv_id'] ?? 1) ?: 1;

// Alumnos actualmente en el grupo
$stmtAlG = $pdo->prepare("
    SELECT m.id as matricula_id, a.id as alumno_id, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido
    FROM matriculas m
    JOIN alumnos a ON m.alumno_id = a.id
    WHERE m.grupo_id = ?
");
$stmtAlG->execute([$grupo_id]);
$alumnosEnGrupo = $stmtAlG->fetchAll(PDO::FETCH_ASSOC);

function normTxt($str) {
    $str = mb_strtolower((string)$str, 'UTF-8');
    $str = str_replace(['á','é','í','ó','ú','ü','ñ','Á','É','Í','Ó','Ú','Ü','Ñ'], ['a','e','i','o','u','u','n','a','e','i','o','u','u','n'], $str);
    return preg_replace('/[^a-z0-9]/', '', $str);
}

$pdo->beginTransaction();

try {
    $insertadas = 0;
    $existentes = 0;
    $alumnos_procesados = [];
    $stages_por_alumno = []; // alumno_id => ['inicio'=>bool, 'mitad'=>bool, '7dias'=>bool, 'cierre'=>bool]

    foreach ($input['registros'] as $r) {
        $dni = strtoupper(trim(preg_replace('/[^a-zA-Z0-9]/', '', $r['dni'] ?? '')));
        $nombre = trim($r['nombre'] ?? '');
        $apellidos = trim($r['apellidos'] ?? '');
        $telefono = trim($r['telefono'] ?? '');
        $fecha = trim($r['fecha'] ?? '');
        $hora = trim($r['hora'] ?? '');
        $forma = trim($r['forma'] ?? 'Teléfono');
        $asunto = trim($r['asunto'] ?? 'Seguimiento del curso');
        $notas = trim($r['notas'] ?? ($r['observaciones'] ?? ''));

        // Normalizar forma
        if (stripos($forma, 'what') !== false || stripos($forma, 'wsp') !== false || stripos($forma, 'wpp') !== false) {
            $forma = 'Whatsapp';
        } elseif (stripos($forma, 'tel') !== false || stripos($forma, 'llam') !== false) {
            $forma = 'Teléfono';
        } elseif (stripos($forma, 'mail') !== false || stripos($forma, 'correo') !== false) {
            $forma = 'Email';
        }

        // Extraer hora embebida en fecha si viene junta (ej. "15/09/2026 13:00:00")
        if (empty($hora) && preg_match('/\b(\d{1,2}:\d{2}(?::\d{2})?)\b/', $fecha, $mH)) {
            $hora = $mH[1];
            if (strlen($hora) === 4) $hora = '0' . $hora;
        }

        // Normalizar fecha
        if (!empty($fecha)) {
            // Soportar formato DD/MM/YYYY o YYYY-MM-DD
            if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})/', $fecha, $mF)) {
                $fecha = sprintf('%04d-%02d-%02d', $mF[3], $mF[2], $mF[1]);
            } else {
                $dObj = date_create($fecha);
                if ($dObj) $fecha = $dObj->format('Y-m-d');
            }
        }
        if (empty($fecha)) {
            $fecha = date('Y-m-d');
        }

        // Normalizar hora
        if (!preg_match('/^\d{2}:\d{2}/', $hora)) {
            $hora = '10:00:00';
        } elseif (strlen($hora) === 5) {
            $hora .= ':00';
        }

        // Buscar alumno en el grupo
        $alumno_id = 0;
        $matricula_id = 0;

        $norm_dni = normTxt($dni);
        $norm_nom = normTxt($nombre);
        $parts_ap = explode(' ', $apellidos, 2);
        $primer_ap = $parts_ap[0] ?? '';
        $segundo_ap = $parts_ap[1] ?? '';
        $norm_ap1 = normTxt($primer_ap);
        $norm_apellidos = normTxt($apellidos);

        foreach ($alumnosEnGrupo as $alG) {
            $gDni = normTxt($alG['dni'] ?? '');
            $gNom = normTxt($alG['nombre'] ?? '');
            $gAp1 = normTxt($alG['primer_apellido'] ?? '');
            $gAps = normTxt(($alG['primer_apellido'] ?? '') . ' ' . ($alG['segundo_apellido'] ?? ''));

            if (!empty($norm_dni) && $gDni === $norm_dni) {
                $alumno_id = (int)$alG['alumno_id'];
                $matricula_id = (int)$alG['matricula_id'];
                break;
            }
            if (!empty($norm_ap1) && (strpos($gAps, $norm_ap1) !== false || strpos($norm_apellidos, $gAp1) !== false) && (!empty($norm_nom) && (strpos($gNom, $norm_nom) !== false || strpos($norm_nom, $gNom) !== false))) {
                $alumno_id = (int)$alG['alumno_id'];
                $matricula_id = (int)$alG['matricula_id'];
                break;
            }
        }

        // Si no estaba en el grupo, buscar globalmente
        if (!$alumno_id) {
            if (!empty($dni)) {
                $stmtSAl = $pdo->prepare("SELECT id FROM alumnos WHERE dni = ? LIMIT 1");
                $stmtSAl->execute([$dni]);
                $alumno_id = $stmtSAl->fetchColumn();
            }
            if (!$alumno_id && !empty($primer_ap) && !empty($nombre)) {
                $stmtSAl2 = $pdo->prepare("
                    SELECT id FROM alumnos 
                    WHERE (primer_apellido LIKE ? AND nombre LIKE ?)
                    LIMIT 1
                ");
                $stmtSAl2->execute(["%$primer_ap%", "%$nombre%"]);
                $alumno_id = $stmtSAl2->fetchColumn();
            }
        }

        // Si aún no existe, crearlo
        if (!$alumno_id) {
            $emailGen = (!empty($dni) ? strtolower($dni) : 'alumno_' . time() . '_' . mt_rand(100,999)) . "@alumnos.grupoefp.es";
            $stmtInsAl = $pdo->prepare("INSERT INTO alumnos (dni, nombre, primer_apellido, segundo_apellido, email, telefono) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtInsAl->execute([$dni ?: 'SINDNI', $nombre ?: 'Alumno', $primer_ap, $segundo_ap, $emailGen, $telefono]);
            $alumno_id = (int)$pdo->lastInsertId();
        } else {
            // Actualizar teléfono si venía en el Excel y el alumno no lo tenía
            if (!empty($telefono)) {
                $pdo->prepare("UPDATE alumnos SET telefono = COALESCE(NULLIF(telefono, ''), ?) WHERE id = ?")
                    ->execute([$telefono, $alumno_id]);
            }
        }

        // Asegurar matrícula en el grupo
        if (!$matricula_id) {
            $stmtMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
            $stmtMat->execute([$alumno_id, $grupo_id]);
            $matricula_id = $stmtMat->fetchColumn();

            if (!$matricula_id) {
                $stmtInsM = $pdo->prepare("
                    INSERT INTO matriculas (convocatoria_id, alumno_id, grupo_id, fecha_matricula, estado, diploma_entregado, diploma_tipo, llamada_inicio, llamada_mitad, llamada_7dias, llamada_cierre, envio_claves, conectado)
                    VALUES (?, ?, ?, ?, 'finalizado', 1, 'Aprovechamiento', 0, 0, 0, 0, 1, 1)
                ");
                $stmtInsM->execute([$convocatoria_id, $alumno_id, $grupo_id, $fecha]);
                $matricula_id = $pdo->lastInsertId();
            }
        }

        $alumnos_procesados[$alumno_id] = $matricula_id;

        if (!isset($stages_por_alumno[$alumno_id])) {
            $stages_por_alumno[$alumno_id] = [
                'inicio' => 0,
                'mitad' => 0,
                '7dias' => 0,
                'cierre' => 0
            ];
        }

        // Determinar motivo y etapa
        $motivo = 'Seguimiento';
        if (stripos($asunto, 'Inicio') !== false || stripos($asunto, 'Bienvenida') !== false || stripos($notas, 'WHATSAPP A TODOS') !== false || stripos($notas, 'PRESENTARME') !== false) {
            $stages_por_alumno[$alumno_id]['inicio'] = 1;
            $motivo = 'Bienvenida';
        } elseif (stripos($asunto, 'Mitad') !== false || stripos($notas, '34 %') !== false || stripos($notas, '50%') !== false) {
            $stages_por_alumno[$alumno_id]['mitad'] = 1;
            $motivo = 'Seguimiento';
        } elseif (stripos($asunto, '7') !== false || stripos($notas, 'MENOS DE UNA SEMANA') !== false || stripos($notas, '6 DÍAS') !== false || stripos($notas, 'RECORDATORIO DE FIN') !== false) {
            $stages_por_alumno[$alumno_id]['7dias'] = 1;
            $motivo = '7 días fin';
        } elseif (stripos($asunto, 'Cierre') !== false || stripos($notas, 'FIN CURSO') !== false || stripos($notas, 'FINALIZADO') !== false) {
            $stages_por_alumno[$alumno_id]['cierre'] = 1;
            $motivo = 'Cierre';
        } else {
            // Deducción por fecha relativa al periodo del grupo si tiene fecha_inicio y fecha_fin
            if (!empty($grupo['fecha_inicio']) && !empty($grupo['fecha_fin'])) {
                $fi = $grupo['fecha_inicio'];
                $ff = $grupo['fecha_fin'];
                $dTot = max(1, (strtotime($ff) - strtotime($fi)) / 86400);
                $dCur = (strtotime($fecha) - strtotime($fi)) / 86400;
                $pct = ($dCur / $dTot) * 100;

                if ($pct <= 25) {
                    $stages_por_alumno[$alumno_id]['inicio'] = 1;
                    $motivo = 'Bienvenida';
                } elseif ($pct <= 75) {
                    $stages_por_alumno[$alumno_id]['mitad'] = 1;
                    $motivo = 'Seguimiento';
                } elseif ($pct < 100) {
                    $stages_por_alumno[$alumno_id]['7dias'] = 1;
                    $motivo = '7 días fin';
                } else {
                    $stages_por_alumno[$alumno_id]['cierre'] = 1;
                    $motivo = 'Cierre';
                }
            }
        }

        // Comprobar si existe idéntica para evitar duplicar
        $stmtChk = $pdo->prepare("
            SELECT id FROM tutorias_seguimiento 
            WHERE alumno_id = ? AND (curso_id = ? OR curso_id = ?) AND fecha = ? AND hora = ? AND forma = ? AND asunto = ?
            LIMIT 1
        ");
        $stmtChk->execute([$alumno_id, $accion_id, $curso_base_id, $fecha, $hora, $forma, $asunto]);
        $tut_id = $stmtChk->fetchColumn();

        if ($tut_id) {
            $pdo->prepare("UPDATE tutorias_seguimiento SET forma = ?, notas = ?, motivo = ?, usuario_id = ? WHERE id = ?")
                ->execute([$forma, $notas, $motivo, $tutor_id, $tut_id]);
            $existentes++;
        } else {
            $stmtInsTut = $pdo->prepare("
                INSERT INTO tutorias_seguimiento 
                (alumno_id, curso_id, usuario_id, fecha, hora, forma, asunto, notas, motivo, quien_contacta, resultado, observaciones_internas) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Tutor', 'Realizada', ?)
            ");
            $stmtInsTut->execute([
                $alumno_id, $accion_id, $tutor_id, $fecha, $hora, $forma, $asunto, $notas, $motivo, $notas
            ]);
            $insertadas++;
        }
    }

    // Actualizar estados de llamadas en matriculas
    foreach ($stages_por_alumno as $alId => $stg) {
        $matId = $alumnos_procesados[$alId] ?? 0;
        if ($matId) {
            $pdo->prepare("
                UPDATE matriculas 
                SET llamada_inicio = GREATEST(COALESCE(llamada_inicio, 0), ?),
                    llamada_mitad  = GREATEST(COALESCE(llamada_mitad, 0), ?),
                    llamada_7dias  = GREATEST(COALESCE(llamada_7dias, 0), ?),
                    llamada_cierre = GREATEST(COALESCE(llamada_cierre, 0), ?),
                    envio_claves = 1,
                    conectado = 1
                WHERE id = ?
            ")->execute([$stg['inicio'], $stg['mitad'], $stg['7dias'], $stg['cierre'], $matId]);
        }
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'status' => 'ok',
        'grupo_id' => $grupo_id,
        'accion_id' => $accion_id,
        'total_procesados' => count($input['registros']),
        'insertadas' => $insertadas,
        'actualizadas' => $existentes,
        'alumnos_count' => count($alumnos_procesados),
        'alumnos_actualizados' => count($alumnos_procesados),
        'message' => "Volcado finalizado con éxito: {$insertadas} nuevas tutorías registradas y " . count($alumnos_procesados) . " alumnos actualizados."
    ]);
} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode([
        'success' => false,
        'status' => 'error',
        'message' => 'Error durante el volcado: ' . $e->getMessage(),
        'error' => 'Error durante el volcado: ' . $e->getMessage()
    ]);
}
