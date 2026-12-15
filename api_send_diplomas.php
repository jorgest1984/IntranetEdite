<?php
// api_send_diplomas.php - API unificada para envío de Diplomas y Certificados por Email
require_once 'includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/smtp_mailer.php';
require_once 'includes/PdfGenerator.php';
require_once 'includes/DiplomasManager.php';

header('Content-Type: application/json; charset=utf-8');

if (!has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_ADMINISTRATIVO, ROLE_TUTOR, ROLE_FORMADOR, ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL, ROLE_PRACTICAS])) {
    echo json_encode(['success' => false, 'message' => 'Acceso denegado. Permisos insuficientes.']);
    exit;
}

// Leer datos de entrada (JSON o POST)
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?: $_POST;

$matricula_id = intval($input['matricula_id'] ?? 0);
$grupo_id = intval($input['grupo_id'] ?? 0);
$accion_id = intval($input['accion_id'] ?? 0);
$tipo = strtolower(trim($input['tipo'] ?? 'diploma')); // 'diploma' o 'certificado'
$alumnos_input = $input['alumnos'] ?? [];
$lookup_by_matricula = false;

// Si se pasa matricula_id individual (ej. desde ficha_matricula.php)
if ($matricula_id && empty($alumnos_input)) {
    $alumnos_input = [$matricula_id];
    $lookup_by_matricula = true;
}

if (!in_array($tipo, ['diploma', 'certificado', 'aprovechamiento', 'asistencia'])) {
    $tipo = 'diploma';
}
// Normalizar tipo
$tipo_pdf = in_array($tipo, ['diploma', 'aprovechamiento']) ? 'diploma' : 'certificado';
$diploma_tipo_str = ($tipo_pdf === 'diploma') ? 'Aprovechamiento' : 'Asistencia';

if (empty($alumnos_input)) {
    echo json_encode(['success' => false, 'message' => 'Debe indicar al menos un alumno o matrícula para realizar el envío.']);
    exit;
}

// Asegurar que la tabla y directorio de almacenamiento existen
DiplomasManager::ensureSetup($pdo);

$enviados = 0;
$sin_email = 0;
$no_aptos = 0;
$errores = 0;
$current_user_id = $_SESSION['user_id'] ?? null;
$ip_actual = $_SERVER['REMOTE_ADDR'] ?? '';

foreach ($alumnos_input as $target_id) {
    $target_id = intval($target_id);
    if (!$target_id) continue;

    try {
        // Resolver la matrícula exacta sin mezclar matricula_id con alumno_id
        $baseSelect = "
            SELECT m.id as matricula_id, m.alumno_id, m.grupo_id,
                   m.estado, m.diploma_tipo, m.moodle_aptitud,
                   m.moodle_final_grade, m.moodle_e2_grade, m.moodle_e3_grade,
                   m.nota_media, m.nota_intermedia, m.nota_final,
                   a.nombre, a.primer_apellido, a.segundo_apellido, a.email, a.dni,
                   g.accion_id, g.numero_grupo,
                   COALESCE(NULLIF(TRIM(af.titulo), ''), NULLIF(TRIM(c.nombre_largo), ''), 'Formación Grupo EFP') as curso_titulo,
                   u_g.email as grupo_tutor_email,
                   u_af.email as af_tutor_email,
                   u_m.email as mat_tutor_email,
                   af.email_tutor_gestion as af_tutor_gestion_email
            FROM matriculas m
            JOIN alumnos a ON m.alumno_id = a.id
            LEFT JOIN grupos g ON m.grupo_id = g.id
            LEFT JOIN acciones_formativas af ON g.accion_id = af.id
            LEFT JOIN cursos c ON af.curso_id = c.id
            LEFT JOIN usuarios u_g ON g.tutor_id = u_g.id
            LEFT JOIN usuarios u_af ON af.tutor1_id = u_af.id
            LEFT JOIN usuarios u_m ON m.tutor_id = u_m.id
        ";

        if ($lookup_by_matricula) {
            $stmtMat = $pdo->prepare($baseSelect . " WHERE m.id = ? LIMIT 1");
            $stmtMat->execute([$target_id]);
        } elseif ($grupo_id > 0) {
            $stmtMat = $pdo->prepare($baseSelect . " WHERE m.alumno_id = ? AND m.grupo_id = ? ORDER BY m.id DESC LIMIT 1");
            $stmtMat->execute([$target_id, $grupo_id]);
        } else {
            $stmtMat = $pdo->prepare($baseSelect . " WHERE m.alumno_id = ? ORDER BY m.id DESC LIMIT 1");
            $stmtMat->execute([$target_id]);
        }
        $row = $stmtMat->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $errores++;
            continue;
        }

        // Bloquear envío de Diploma de Aprovechamiento si el alumno es NO APTO (ej. nota media < 5)
        if ($tipo_pdf === 'diploma') {
            $evalAptitud = DiplomasManager::evaluarAptitud($row);
            if (!$evalAptitud['apto']) {
                if (count($alumnos_input) === 1) {
                    echo json_encode([
                        'success' => false,
                        'message' => 'No se puede enviar el Diploma de Aprovechamiento porque el alumno es NO APTO (' . $evalAptitud['motivo'] . '). Debes enviarle el Certificado de Asistencia.'
                    ]);
                    exit;
                }
                $no_aptos++;
                continue;
            }
        }

        $real_alumno_id = (int)$row['alumno_id'];
        $real_grupo_id = (int)($row['grupo_id'] ?: $grupo_id);
        $real_accion_id = (int)($row['accion_id'] ?: $accion_id);
        $real_matricula_id = (int)$row['matricula_id'];

        $email = trim($row['email'] ?? '');
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $sin_email++;
            continue;
        }

        $nombre_alumno = trim($row['nombre'] . ' ' . $row['primer_apellido']);
        $nombre_completo = trim($row['nombre'] . ' ' . $row['primer_apellido'] . ' ' . $row['segundo_apellido']);
        $curso_titulo = !empty($row['curso_titulo']) ? $row['curso_titulo'] : 'Formación Grupo EFP';
        $dni_clean = !empty($row['dni']) ? strtoupper(trim(preg_replace('/[^a-zA-Z0-9]/', '', $row['dni']))) : 'ALUMNO';

        // 1. Generar metadatos de Firma Electrónica con Fecha y Hora exacta de envío
        $fecha_envio = date('Y-m-d H:i:s');
        $csv_code = DiplomasManager::generarCodigoCSV($tipo_pdf);
        $firma_hash = DiplomasManager::generarFirmaHash($real_alumno_id, $real_grupo_id, $fecha_envio, $csv_code);

        $digitalSignData = [
            'fecha_envio' => $fecha_envio,
            'fecha_envio_formatted' => date('d/m/Y H:i:s', strtotime($fecha_envio)),
            'codigo_verificacion' => $csv_code,
            'firma_hash' => $firma_hash,
            'emisor' => 'GRUPO EFP (Marsdigital S.L.)',
            'destinatario' => $nombre_completo . ' (' . ($row['dni'] ?? 'S/D') . ')',
            'email' => $email,
            'tipo' => $tipo_pdf
        ];

        // 2. Generar el PDF incorporando el sello digital / firma electrónica
        $pdf_content = PdfGenerator::generateDiplomaPdf($pdo, $real_alumno_id, $real_grupo_id, $real_accion_id, $tipo_pdf, 'S', $digitalSignData);

        if (!$pdf_content) {
            $errores++;
            continue;
        }

        // 3. Guardar copia auténtica del documento firmado en el servidor
        $upload_dir = 'uploads/diplomas_firmados/';
        if (!is_dir($upload_dir)) {
            @mkdir($upload_dir, 0777, true);
        }
        $saved_filename = ($tipo_pdf === 'diploma' ? 'DIPLOMA_' : 'CERTIFICADO_') . $dni_clean . '_' . date('Ymd_His', strtotime($fecha_envio)) . '_' . substr($csv_code, -7) . '.pdf';
        $saved_path = $upload_dir . $saved_filename;
        @file_put_contents($saved_path, $pdf_content);

        // 4. Preparar email y adjunto
        $doc_title = ($tipo_pdf === 'diploma') ? 'Diploma de Aprovechamiento' : 'Certificado de Asistencia';
        $filename_email = ($tipo_pdf === 'diploma' ? 'DIPLOMA_' : 'CERTIFICADO_') . $dni_clean . '.pdf';

        $asunto = "Tu $doc_title - $curso_titulo";
        $cuerpo = "Hola $nombre_alumno,\n\n"
                . "Nos complace adjuntarte tu $doc_title del curso '$curso_titulo', emitido y certificado digitalmente con fecha " . date('d/m/Y H:i', strtotime($fecha_envio)) . ".\n\n"
                . "Código Seguro de Verificación (CSV): $csv_code\n\n"
                . ($tipo_pdf === 'diploma' 
                    ? "¡Enhorabuena por haber superado con éxito la formación y completado los objetivos del curso!\n\n" 
                    : "Gracias por tu participación y asistencia a nuestra formación.\n\n")
                . "Un cordial saludo,\n"
                . "Equipo de Formación Grupo EFP.";

        $attachment = [
            'name' => $filename_email,
            'content' => $pdf_content
        ];

        // Destinatarios en copia (tutor de la AF/grupo + seguimiento@editeformacion.com)
        $ccRecipients = ['seguimiento@editeformacion.com'];
        $tutorEmail = trim((string)($row['grupo_tutor_email'] ?? ''));
        if ($tutorEmail === '') $tutorEmail = trim((string)($row['af_tutor_email'] ?? ''));
        if ($tutorEmail === '') $tutorEmail = trim((string)($row['af_tutor_gestion_email'] ?? ''));
        if ($tutorEmail === '') $tutorEmail = trim((string)($row['mat_tutor_email'] ?? ''));
        if ($tutorEmail !== '' && filter_var($tutorEmail, FILTER_VALIDATE_EMAIL)) {
            $ccRecipients[] = $tutorEmail;
        }

        // 5. Envío mediante SMTP
        $enviado = send_smtp_email($email, $asunto, $cuerpo, 'Intranet Grupo EFP', [$attachment], true, $ccRecipients);

        if ($enviado) {
            $enviados++;

            // 6. Registrar en informe/trazabilidad de envíos (envios_diplomas)
            try {
                $stmtLog = $pdo->prepare("
                    INSERT INTO envios_diplomas (
                        matricula_id, alumno_id, grupo_id, accion_id, usuario_id, 
                        tipo, email, fecha_envio, estado, codigo_verificacion, 
                        firma_digital, archivo_pdf, ip_envio
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'enviado', ?, ?, ?, ?)
                ");
                $stmtLog->execute([
                    $real_matricula_id, $real_alumno_id, $real_grupo_id, $real_accion_id, $current_user_id,
                    $tipo_pdf, $email, $fecha_envio, $csv_code,
                    $firma_hash, $saved_path, $ip_actual
                ]);
            } catch (Exception $exLog) {
                error_log("Error al registrar envio_diploma: " . $exLog->getMessage());
            }

            // 7. Sincronizar copia en documentos_alumno para que figure en la ficha del alumno
            try {
                $doc_tipo_label = ($tipo_pdf === 'diploma') ? 'Copia diploma' : 'Copia certificado';
                $stmtCheckDoc = $pdo->prepare("SELECT id FROM documentos_alumno WHERE alumno_id = ? AND tipo_documento = ? AND accion_id = ?");
                $stmtCheckDoc->execute([$real_alumno_id, $doc_tipo_label, $real_accion_id]);
                $existingDoc = $stmtCheckDoc->fetch(PDO::FETCH_ASSOC);

                if ($existingDoc) {
                    $pdo->prepare("UPDATE documentos_alumno SET nombre_archivo = ?, ruta_archivo = ?, usuario_id = ?, fecha_subida = ? WHERE id = ?")
                        ->execute([$saved_filename, $saved_path, $current_user_id, $fecha_envio, $existingDoc['id']]);
                } else {
                    $pdo->prepare("INSERT INTO documentos_alumno (alumno_id, usuario_id, nombre_archivo, ruta_archivo, tipo_documento, accion_id, fecha_subida) VALUES (?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$real_alumno_id, $current_user_id, $saved_filename, $saved_path, $doc_tipo_label, $real_accion_id, $fecha_envio]);
                }
            } catch (Exception $exDoc) {
                error_log("Error al sincronizar documentos_alumno: " . $exDoc->getMessage());
            }

            // 8. Actualizar estado en la matrícula
            try {
                $pdo->prepare("
                    UPDATE matriculas 
                    SET diploma_entregado = 1, 
                        diploma_tipo = ?, 
                        fecha_comunicacion = COALESCE(fecha_comunicacion, CURDATE()) 
                    WHERE id = ?
                ")->execute([$diploma_tipo_str, $real_matricula_id]);
            } catch (Exception $exUpdate) {
                error_log("Error al actualizar estado diploma en matricula $real_matricula_id: " . $exUpdate->getMessage());
            }

        } else {
            $errores++;
            // Registrar intento fallido en el informe
            try {
                $stmtLog = $pdo->prepare("
                    INSERT INTO envios_diplomas (
                        matricula_id, alumno_id, grupo_id, accion_id, usuario_id, 
                        tipo, email, fecha_envio, estado, codigo_verificacion, 
                        firma_digital, archivo_pdf, ip_envio, error_mensaje
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'error', ?, ?, ?, ?, ?)
                ");
                $stmtLog->execute([
                    $real_matricula_id, $real_alumno_id, $real_grupo_id, $real_accion_id, $current_user_id,
                    $tipo_pdf, $email, $fecha_envio, $csv_code,
                    $firma_hash, $saved_path, $ip_actual, 'Error al conectar con servidor SMTP'
                ]);
            } catch (Exception $exLogErr) {}
        }

    } catch (Exception $e) {
        error_log("Error al enviar $tipo_pdf a target $target_id: " . $e->getMessage());
        $errores++;
    }
}

if ($enviados > 0) {
    $doc_label = ($tipo_pdf === 'diploma') ? 'Diploma' : 'Certificado';
    $msg = ($enviados === 1) 
        ? "Se ha enviado correctamente el $doc_label por correo electrónico."
        : "Se han enviado correctamente $enviados {$doc_label}s por correo electrónico.";

    $details = [];
    if ($no_aptos > 0) {
        $details[] = "$no_aptos omitidos por ser NO APTO (nota < 5)";
    }
    if ($sin_email > 0) {
        $details[] = "$sin_email no pudieron enviarse por falta de email";
    }
    if ($errores > 0) {
        $details[] = "$errores con error de envío";
    }

    if (!empty($details)) {
        $msg .= " (" . implode(', ', $details) . ").";
    }

    echo json_encode([
        'success' => true,
        'message' => $msg,
        'enviados' => $enviados,
        'no_aptos' => $no_aptos,
        'sin_email' => $sin_email,
        'errores' => $errores,
        'fecha_comunicacion' => date('d/m/Y')
    ]);
} else {
    $error_msg = "No se pudo enviar el correo electrónico.";
    if ($no_aptos > 0 && $sin_email === 0 && $errores === 0) {
        $error_msg = "Los alumnos seleccionados son NO APTO (nota media < 5). Solo se les puede enviar el Certificado de Asistencia.";
    } elseif ($sin_email > 0 && $errores === 0) {
        $error_msg .= " El alumno no tiene una dirección de email válida en su ficha.";
    } else {
        $error_msg .= " Ocurrió un problema técnico al generar o enviar el documento.";
    }
    echo json_encode([
        'success' => false,
        'message' => $error_msg,
        'sin_email' => $sin_email,
        'errores' => $errores
    ]);
}
