<?php
// export_xml_grupo.php
require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/MixtaHelper.php';

MixtaHelper::ensureSchema($pdo);

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO])) {
    die("Acceso denegado.");
}

$grupo_id = intval($_GET['grupo_id'] ?? 0);
$accion_id = intval($_GET['accion_id'] ?? 0);

if (!$grupo_id || !$accion_id) {
    die("Faltan parámetros.");
}

// 1. Obtener datos básicos
$stmt = $pdo->prepare("SELECT g.*, 
                              af.num_accion, af.modalidad as af_modalidad, af.duracion as af_duracion, af.p as af_p, af.t as af_t,
                              COALESCE(NULLIF(TRIM(af.titulo), ''), cu.nombre_largo) as denominacion, 
                              COALESCE(NULLIF(g.expediente, ''), c.codigo_expediente) as codigo_expediente, 
                              u.nombre as tutor_nombre, u.apellidos as tutor_apellidos, u.email as tutor_email
                       FROM grupos g
                       JOIN acciones_formativas af ON g.accion_id = af.id
                       LEFT JOIN cursos cu ON af.curso_id = cu.id
                       LEFT JOIN planes p ON af.plan_id = p.id
                       LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
                       LEFT JOIN usuarios u ON g.tutor_id = u.id
                       WHERE g.id = ? AND af.id = ?");
$stmt->execute([$grupo_id, $accion_id]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    die("Grupo no encontrado.");
}

// Configurar el documento XML
$dom = new DOMDocument('1.0', 'UTF-8');
$dom->formatOutput = true;

$root = $dom->createElement('grupos');
$dom->appendChild($root);

$grupo = $dom->createElement('grupo');
$root->appendChild($grupo);

// Datos básicos del grupo
$grupo->appendChild($dom->createElement('expediente', htmlspecialchars($data['codigo_expediente'] ?? '')));
$grupo->appendChild($dom->createElement('num_accion', htmlspecialchars($data['num_accion'] ?? '')));
$grupo->appendChild($dom->createElement('num_grupo', htmlspecialchars($data['numero_grupo'] ?? '')));
$grupo->appendChild($dom->createElement('denominacion', htmlspecialchars($data['denominacion'] ?? '')));

$f_inicio = date('d/m/Y', strtotime($data['fecha_inicio']));
$f_fin = date('d/m/Y', strtotime($data['fecha_fin']));

$grupo->appendChild($dom->createElement('fecha_inicio', $f_inicio));
$grupo->appendChild($dom->createElement('fecha_fin', $f_fin));
$grupo->appendChild($dom->createElement('solicitud_servicios_empleo_candidatos_desemp', '0'));
$grupo->appendChild($dom->createElement('comprobacion_requisitos', '1'));

// Cargar sesiones reales de calendario_sesiones separadas por modalidad
$sesionesP = [];
$sesionesT = [];
try {
    $stSes = $pdo->prepare("SELECT fecha, modalidad, hora_inicio, hora_fin, hora_manana_inicio, hora_manana_fin, hora_tarde_inicio, hora_tarde_fin FROM calendario_sesiones WHERE grupo_id = ? ORDER BY fecha ASC, hora_inicio ASC");
    $stSes->execute([$grupo_id]);
    foreach ($stSes->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $m = MixtaHelper::normalizarModalidadItem($sr['modalidad'] ?? 'Presencial', 'Presencial');
        if ($m === 'Presencial') $sesionesP[] = $sr;
        else $sesionesT[] = $sr;
    }
} catch (Throwable $e) {}

$objXml = MixtaHelper::getHorasObjetivo($data, [
    'modalidad' => $data['af_modalidad'] ?? '',
    'duracion' => $data['af_duracion'] ?? 0,
    'p' => $data['af_p'] ?? 0,
    't' => $data['af_t'] ?? 0,
]);
$modalidadXml = $objXml['modalidad'];

// Helper para construir un nodo <centro> FUNDAE por modalidad (1=Presencial, 4=Teleformación)
$buildCentroNode = function($tipoFormacion, $sesionesList, $horarioDesdeDef, $horarioHastaDef, $incluirGestorTelef) use ($dom, $data) {
    $centro = $dom->createElement('centro');
    $centro->appendChild($dom->createElement('tipo_formacion', (string)$tipoFormacion));

    // Calcular máscara dias_imparticion (LMXJVSD)
    $maskArr = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0];
    if (!empty($sesionesList)) {
        foreach ($sesionesList as $s) {
            $dow = (int)date('N', strtotime($s['fecha']));
            if (isset($maskArr[$dow])) $maskArr[$dow] = 1;
        }
    } else {
        $maskArr = [
            1 => !empty($data['dias_lunes']) ? 1 : 0,
            2 => !empty($data['dias_martes']) ? 1 : 0,
            3 => !empty($data['dias_miercoles']) ? 1 : 0,
            4 => !empty($data['dias_jueves']) ? 1 : 0,
            5 => !empty($data['dias_viernes']) ? 1 : 0,
            6 => !empty($data['dias_sabado']) ? 1 : 0,
            7 => !empty($data['dias_domingo']) ? 1 : 0,
        ];
        if (array_sum($maskArr) === 0) {
            $maskArr = [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1, 6 => 0, 7 => 0];
        }
    }
    $centro->appendChild($dom->createElement('dias_imparticion', implode('', $maskArr)));

    // Horarios
    $horarios = $dom->createElement('horarios');
    $centro->appendChild($horarios);

    if (!empty($sesionesList)) {
        // Agrupar por fecha
        $byDate = [];
        foreach ($sesionesList as $s) {
            $byDate[$s['fecha']][] = $s;
        }
        foreach ($byDate as $fIso => $items) {
            $horario = $dom->createElement('horario');
            $horario->appendChild($dom->createElement('fecha_imparticion', date('d/m/Y', strtotime($fIso))));
            foreach ($items as $it) {
                $mI = !empty($it['hora_manana_inicio']) ? substr($it['hora_manana_inicio'], 0, 5) : '';
                $mF = !empty($it['hora_manana_fin']) ? substr($it['hora_manana_fin'], 0, 5) : '';
                $tI = !empty($it['hora_tarde_inicio']) ? substr($it['hora_tarde_inicio'], 0, 5) : '';
                $tF = !empty($it['hora_tarde_fin']) ? substr($it['hora_tarde_fin'], 0, 5) : '';
                if ($mI && $mF) {
                    $horario->appendChild($dom->createElement('horario_manana_desde', $mI));
                    $horario->appendChild($dom->createElement('horario_manana_hasta', $mF));
                }
                if ($tI && $tF) {
                    $horario->appendChild($dom->createElement('horario_tarde_desde', $tI));
                    $horario->appendChild($dom->createElement('horario_tarde_hasta', $tF));
                }
                if (!$mI && !$tI) {
                    $hi = substr($it['hora_inicio'], 0, 5);
                    $hf = substr($it['hora_fin'], 0, 5);
                    if ((int)substr($hi, 0, 2) < 15) {
                        $horario->appendChild($dom->createElement('horario_manana_desde', $hi));
                        $horario->appendChild($dom->createElement('horario_manana_hasta', $hf));
                    } else {
                        $horario->appendChild($dom->createElement('horario_tarde_desde', $hi));
                        $horario->appendChild($dom->createElement('horario_tarde_hasta', $hf));
                    }
                }
            }
            $horarios->appendChild($horario);
        }
    } else {
        // Fallback por rango de fechas y días de impartición del grupo
        $start = new DateTime($data['fecha_inicio']);
        $end = new DateTime($data['fecha_fin']);
        $period = new DatePeriod($start, new DateInterval('P1D'), (clone $end)->modify('+1 day'));
        $hi = $horarioDesdeDef ?: '17:00';
        $hf = $horarioHastaDef ?: '18:30';
        $isManana = ((int)substr($hi, 0, 2)) < 15;
        $tagDesde = $isManana ? 'horario_manana_desde' : 'horario_tarde_desde';
        $tagHasta = $isManana ? 'horario_manana_hasta' : 'horario_tarde_hasta';
        foreach ($period as $date) {
            $dow = (int)$date->format('N');
            if (!empty($maskArr[$dow])) {
                $horario = $dom->createElement('horario');
                $horario->appendChild($dom->createElement('fecha_imparticion', $date->format('d/m/Y')));
                $horario->appendChild($dom->createElement($tagDesde, $hi));
                $horario->appendChild($dom->createElement($tagHasta, $hf));
                $horarios->appendChild($horario);
            }
        }
    }

    // Datos de contacto fijos
    $centro->appendChild($dom->createElement('persona_contacto', 'Enrique Cirera Salas'));
    $centro->appendChild($dom->createElement('telefono_contacto', '958089725'));
    $centro->appendChild($dom->createElement('email_contacto', 'edite@editeformacion.com'));

    // Lugar de imparticion
    $lugar = $dom->createElement('lugar_imparticion');
    $lugar->appendChild($dom->createElement('cif', 'B18579953'));
    $lugar->appendChild($dom->createElement('razon_social', 'MARSDIGITAL, S.L.'));
    $lugar->appendChild($dom->createElement('direccion', 'Calle Benjamin Franklin nº1 2ª Planta'));
    $lugar->appendChild($dom->createElement('codigo_postal', '18100'));
    $lugar->appendChild($dom->createElement('poblacion', 'Armilla'));
    $lugar->appendChild($dom->createElement('aclaracion', ''));
    $centro->appendChild($lugar);

    // Centro gestor (solo para Teleformación)
    if ($incluirGestorTelef) {
        $gestor = $dom->createElement('centro_gestor_teleformacion');
        $gestor->appendChild($dom->createElement('url', 'https://www.escueladeformacionprofesional.es'));
        $gestor->appendChild($dom->createElement('usuario', 'e24027g2'));
        $gestor->appendChild($dom->createElement('clave', 'I2W4nmwMd5'));
        $gestor->appendChild($dom->createElement('aclaracion_conexion', ''));
        $centro->appendChild($gestor);
    }

    // Formador
    $formador = $dom->createElement('formador');
    $formador->appendChild($dom->createElement('idTipoDocumento', '1'));
    $formador->appendChild($dom->createElement('nif', '75242684R'));
    $apellidos_arr = explode(' ', $data['tutor_apellidos'] ?? '');
    $apellido1 = array_shift($apellidos_arr);
    $apellido2 = implode(' ', $apellidos_arr);
    $formador->appendChild($dom->createElement('nombre', htmlspecialchars($data['tutor_nombre'] ?? '')));
    $formador->appendChild($dom->createElement('apellido1', htmlspecialchars($apellido1 ?? '')));
    $formador->appendChild($dom->createElement('apellido2', htmlspecialchars($apellido2 ?? '')));
    $formador->appendChild($dom->createElement('email', htmlspecialchars($data['tutor_email'] ?? '')));
    $formador->appendChild($dom->createElement('telefono', '958089725'));
    $formador->appendChild($dom->createElement('horasDisponibles', '20'));
    $centro->appendChild($formador);

    return $centro;
};

// Centros según modalidad (Presencial=1, Teleformación=4, Mixta=ambos)
$centros = $dom->createElement('centros');
$grupo->appendChild($centros);

$hpDesde = $data['horario_presencial_desde'] ?: ($data['horario_desde'] ?: '09:00');
$hpHasta = $data['horario_presencial_hasta'] ?: ($data['horario_hasta'] ?: '14:00');
$htDesde = $data['horario_telef_desde'] ?: ($data['horario_desde'] ?: '17:00');
$htHasta = $data['horario_telef_hasta'] ?: ($data['horario_hasta'] ?: '18:30');

if ($modalidadXml === 'Mixta') {
    // Bloque Presencial (tipo_formacion = 1)
    $centros->appendChild($buildCentroNode(1, $sesionesP, $hpDesde, $hpHasta, false));
    // Bloque Teleformación (tipo_formacion = 4)
    $centros->appendChild($buildCentroNode(4, $sesionesT, $htDesde, $htHasta, true));
} elseif ($modalidadXml === 'Presencial') {
    $centros->appendChild($buildCentroNode(1, !empty($sesionesP) ? $sesionesP : $sesionesT, $hpDesde, $hpHasta, false));
} else {
    $centros->appendChild($buildCentroNode(4, !empty($sesionesT) ? $sesionesT : $sesionesP, $htDesde, $htHasta, true));
}

// Generar respuesta
$xmlContent = $dom->saveXML();

header('Content-Type: text/xml; charset=utf-8');
header('Content-Disposition: attachment; filename="grupo_' . $data['numero_grupo'] . '.xml"');
header('Content-Length: ' . strlen($xmlContent));

echo $xmlContent;
exit;
