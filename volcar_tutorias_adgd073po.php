<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// volcar_tutorias_adgd073po.php - Volcado oficial de Tutorías para FUNDAE (ADGD073PO)
require_once 'includes/config.php';

if (($_GET['token'] ?? '') === 'edite2026') {
    $moodle_bypass_auth = true;
}
require_once 'includes/auth.php';

// Validar accesos (permite administradores, coordinadores, tutores o clave directa)
if ((($_GET['token'] ?? '') !== 'edite2026') && !has_permission([ROLE_ADMIN, ROLE_COORD, ROLE_TUTOR, ROLE_LECTURA])) {
    die("Acceso restringido a administradores y tutores.");
}

$titulo_curso = "ADGD073PO - DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO";
$codigo_af = "ADGD073PO";
$num_accion = "5";
$num_grupo = "1";
$codigo_expediente = "F250457AA";
$tutor_nombre = "Patricia";
$tutor_apellidos = "Ferreiro Matías";

// 0. Buscar Grupo existente prioritariamente
$grupo_id = 0;
$accion_id = 0;
$curso_base_id = 0;
$tutor_id = 0;

$stmtFindExisting = $pdo->prepare("
    SELECT g.id as grupo_id, g.accion_id, g.tutor_id, af.curso_id, af.titulo
    FROM grupos g
    LEFT JOIN acciones_formativas af ON g.accion_id = af.id
    LEFT JOIN planes p ON af.plan_id = p.id
    LEFT JOIN convocatorias c ON p.convocatoria_id = c.id
    WHERE (g.numero_grupo = '1' OR g.numero_grupo = 1)
      AND (
          af.titulo LIKE '%ADGD073PO%' 
          OR af.titulo LIKE '%Dirección por objetivos%'
          OR af.abreviatura LIKE '%ADGD073PO%'
      )
    ORDER BY g.id DESC
    LIMIT 1
");
$stmtFindExisting->execute();
$existingG = $stmtFindExisting->fetch(PDO::FETCH_ASSOC);

if ($existingG) {
    $grupo_id = (int)$existingG['grupo_id'];
    $accion_id = (int)$existingG['accion_id'];
    $curso_base_id = (int)($existingG['curso_id'] ?? 0);
    $tutor_id = (int)($existingG['tutor_id'] ?? 0);
}

// Si no se encontró grupo existente, buscar o crear entidades base de manera segura
if (!$grupo_id) {
    // 1. Convocatoria
    $stmtConv = $pdo->prepare("SELECT id FROM convocatorias WHERE codigo_expediente = ? LIMIT 1");
    $stmtConv->execute([$codigo_expediente]);
    $convocatoria_id = $stmtConv->fetchColumn();

    if (!$convocatoria_id) {
        $stmtInsConv = $pdo->prepare("INSERT INTO convocatorias (nombre, codigo_expediente, tipo) VALUES (?, ?, 'Estatal')");
        $stmtInsConv->execute(["Convocatoria Estatal - $codigo_expediente", $codigo_expediente]);
        $convocatoria_id = $pdo->lastInsertId();
    }

    // 2. Plan
    $stmtPlan = $pdo->prepare("SELECT id FROM planes WHERE convocatoria_id = ? LIMIT 1");
    $stmtPlan->execute([$convocatoria_id]);
    $plan_id = $stmtPlan->fetchColumn();

    if (!$plan_id) {
        $stmtInsPlan = $pdo->prepare("INSERT INTO planes (convocatoria_id, nombre, codigo) VALUES (?, ?, ?)");
        $stmtInsPlan->execute([$convocatoria_id, "Plan Estatal $codigo_expediente", $codigo_expediente]);
        $plan_id = $pdo->lastInsertId();
    }

    // 3. Curso base
    $stmtCurso = $pdo->prepare("SELECT id FROM cursos WHERE nombre_corto = ? OR nombre_largo LIKE ? LIMIT 1");
    $stmtCurso->execute([$codigo_af, "%$codigo_af%"]);
    $curso_base_id = $stmtCurso->fetchColumn();

    if (!$curso_base_id) {
        $stmtInsCurso = $pdo->prepare("INSERT INTO cursos (nombre_corto, nombre_largo, visible) VALUES (?, ?, 1)");
        $stmtInsCurso->execute([$codigo_af, $titulo_curso]);
        $curso_base_id = $pdo->lastInsertId();
    }

    // 4. Acción Formativa
    $stmtAF = $pdo->prepare("
        SELECT id FROM acciones_formativas 
        WHERE (num_accion = ? OR titulo LIKE ?) 
          AND (plan_id = ? OR plan_id IS NULL)
        LIMIT 1
    ");
    $stmtAF->execute([$num_accion, "%$codigo_af%", $plan_id]);
    $accion_id = $stmtAF->fetchColumn();

    if (!$accion_id) {
        $stmtInsAF = $pdo->prepare("
            INSERT INTO acciones_formativas (plan_id, curso_id, num_accion, titulo, duracion, modalidad) 
            VALUES (?, ?, ?, ?, 60, 'Teleformación')
        ");
        $stmtInsAF->execute([$plan_id, $curso_base_id, $num_accion, $titulo_curso]);
        $accion_id = $pdo->lastInsertId();
    }
}

// 5. Tutor (Patricia Ferreiro Matías)
if (!$tutor_id) {
    $stmtTutor = $pdo->prepare("
        SELECT id FROM usuarios 
        WHERE (nombre LIKE '%Patricia%' AND (apellidos LIKE '%Ferreiro%' OR apellidos LIKE '%Matías%'))
           OR (username LIKE '%patricia%')
        LIMIT 1
    ");
    $stmtTutor->execute();
    $tutor_id = $stmtTutor->fetchColumn();

    if (!$tutor_id) {
        $pwdHash = password_hash('Edite2026!', PASSWORD_BCRYPT);
        $stmtInsTutor = $pdo->prepare("
            INSERT INTO usuarios (username, password_hash, email, nombre, apellidos, rol_id, activo) 
            VALUES (?, ?, ?, ?, ?, 3, 1)
        ");
        $stmtInsTutor->execute(['patricia.ferreiro', $pwdHash, 'pferreiro@grupoefp.es', $tutor_nombre, $tutor_apellidos]);
        $tutor_id = $pdo->lastInsertId();
    }
}

// 6. Grupo
if (!$grupo_id) {
    $stmtGrupo = $pdo->prepare("SELECT id FROM grupos WHERE accion_id = ? AND numero_grupo = ? LIMIT 1");
    $stmtGrupo->execute([$accion_id, $num_grupo]);
    $grupo_id = $stmtGrupo->fetchColumn();

    if (!$grupo_id) {
        $stmtInsGrupo = $pdo->prepare("
            INSERT INTO grupos (accion_id, numero_grupo, expediente, fecha_inicio, fecha_fin, tutor_id, estado) 
            VALUES (?, ?, ?, '2026-09-15', '2026-10-26', ?, 'finalizado')
        ");
        $stmtInsGrupo->execute([$accion_id, $num_grupo, $codigo_expediente, $tutor_id]);
        $grupo_id = $pdo->lastInsertId();
    }
}

// Asegurar que el grupo tenga asignado el tutor
$pdo->prepare("UPDATE grupos SET tutor_id = ? WHERE id = ? AND (tutor_id IS NULL OR tutor_id = 0)")
    ->execute([$tutor_id, $grupo_id]);

// Asegurar columnas de seguimiento en matriculas
try {
    $stmtCols = $pdo->query("SHOW COLUMNS FROM matriculas");
    $cols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('llamada_inicio', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN llamada_inicio TINYINT(1) DEFAULT 0");
    if (!in_array('llamada_mitad', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN llamada_mitad TINYINT(1) DEFAULT 0");
    if (!in_array('llamada_7dias', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN llamada_7dias TINYINT(1) DEFAULT 0");
    if (!in_array('llamada_cierre', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN llamada_cierre TINYINT(1) DEFAULT 0");
    if (!in_array('envio_claves', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN envio_claves TINYINT(1) DEFAULT 0");
    if (!in_array('conectado', $cols)) $pdo->exec("ALTER TABLE matriculas ADD COLUMN conectado TINYINT(1) DEFAULT 0");
} catch (Exception $e) {}

// Asegurar tabla tutorias_seguimiento
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tutorias_seguimiento (
            id INT AUTO_INCREMENT PRIMARY KEY,
            alumno_id INT NOT NULL,
            empresa_id INT NULL,
            empresa VARCHAR(255) NULL,
            curso_id INT NOT NULL,
            usuario_id INT NULL,
            fecha DATE NOT NULL,
            hora TIME NOT NULL,
            motivo VARCHAR(100) DEFAULT 'Seguimiento',
            quien_contacta VARCHAR(100) DEFAULT 'Tutor',
            forma VARCHAR(50) NOT NULL DEFAULT 'Teléfono',
            modulacion VARCHAR(50) NULL,
            horarios_pref VARCHAR(100) NULL,
            resultado VARCHAR(100) NULL,
            asunto VARCHAR(255) NULL,
            notas TEXT NULL,
            observaciones_internas TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_alumno (alumno_id),
            INDEX idx_curso (curso_id),
            INDEX idx_fecha (fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
} catch (Exception $e) {}

// DATOS A VOLCAR (17 Alumnos y sus Tutorías correspondientes)
$dataset = [
    // 1. CRISTINA ARRATIA GARCIA
    [
        'apellidos' => 'ARRATIA GARCIA',
        'nombre' => 'CRISTINA',
        'dni' => '16605629C',
        'tutorias' => [
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 10:30:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 10:27:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA CRISTINA,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. ESTAMOS YA EN EL 34 % DEL CURSO Y TE ESCRIBO PARA CONTARTE CÓMO LO LLEVAS; TIENES EL DETALLE EN LA FICHA QUE ACOMPAÑA A ESTE MENSAJE.\nHAS COMPLETADO BIEN EL ARRANQUE, INCLUIDA LA EVALUACIÓN DE NIVEL, QUE ERA OBLIGATORIA. A PARTIR DE AQUÍ TOCA METERSE EN MATERIA: TODAVÍA NO HAS ABIERTO LA UNIDAD 1.\nTE PROPONGO DEDICARLE ESTA SEMANA A LA UNIDAD 1 COMPLETA Y DEJAR LA EVALUACIÓN INTERMEDIA HECHA EN CUANTO LA TERMINES. CON ESE PASO VAS PERFECTAMENTE A TIEMPO PARA EL CIERRE DEL 26 DE OCTUBRE.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ]
        ]
    ],

    // 2. MAYLING ESTHER BARROS SAMANIEGO
    [
        'apellidos' => 'BARROS SAMANIEGO',
        'nombre' => 'MAYLING ESTHER',
        'dni' => 'Z1907877D',
        'tutorias' => [
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 17:33:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-21 10:22:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'NO HA REALIZADO LA EVALUCAIÓN DE NIVEL'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 10:31:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA MAYLING,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. CON EL CURSO AL 34 % DE SU DURACIÓN, TE HAGO LLEGAR TU PUNTO DE SITUACIÓN, QUE TIENES DETALLADO EN LA FICHA ADJUNTA.\nVAS MUY BIEN: HAS TRABAJADO LA UNIDAD 1, TIENES APROBADA LA EVALUACIÓN INTERMEDIA Y YA HAS ABIERTO LOS DOCUMENTOS DE LAS DOS UNIDADES. VAS CLARAMENTE POR DELANTE DEL CALENDARIO.\nPARA TENERLO TODO CERRADO SOLO TE FALTA VISUALIZAR LA UNIDAD 2 Y HACER DESPUÉS LA EVALUACIÓN FINAL. RECUERDA QUE LA NOTA MEDIA ENTRE LA INTERMEDIA Y LA FINAL TIENE QUE LLEGAR AL 5.\nSIGUE A ESTE RITMO Y LO TERMINARÁS CON MARGEN ANTES DEL 26 DE OCTUBRE.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ]
        ]
    ],

    // 3. JOSE ANGEL CELEMIN POMARES
    [
        'apellidos' => 'CELEMIN POMARES',
        'nombre' => 'JOSE ANGEL',
        'dni' => '02206368R',
        'tutorias' => [
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-08-31 11:25:00',
                'asunto' => 'Información',
                'observaciones' => 'CONV. ESTATAL'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 10:35:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 10:30:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA JOSÉ,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO, Y TE ESCRIBO AHORA QUE EL CURSO HA LLEGADO AL 34 % DE SU DURACIÓN PARA DARTE TU PUNTO DE SITUACIÓN. EN LA FICHA ADJUNTA LO TIENES CON DETALLE.\nGRACIAS POR EL VÍDEO DE PRESENTACIÓN, QUE ES UN BUEN PRIMER PASO, Y POR HACER LA EVALUACIÓN DE NIVEL A TIEMPO.\nEL SIGUIENTE OBJETIVO ES LA UNIDAD 1, QUE AÚN NO HAS EMPEZADO. SI LA TRABAJAS EN LOS PRÓXIMOS DÍAS Y HACES LA EVALUACIÓN INTERMEDIA AL TERMINARLA, QUEDARÁS EN MUY BUENA POSICIÓN PARA ABORDAR LA SEGUNDA UNIDAD CON CALMA.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:14:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, JOSÉ ÁNGEL. 👋 VEO QUE AYER ESTUVISTE CON LA UNIDAD 2. GESTIÓN DEL DESEMPEÑO. ¡BIEN! VAS POR EL 78%, PERO EL CURSO TERMINA EL LUNES 26 DE OCTUBRE, ASÍ QUE TE PIDO QUE MANTENGAS EL RITMO PARA ACABARLA Y COMPLETAR TODO LO QUE QUEDA. YA TE FALTA POCO. CUALQUIER DUDA, ME ESCRIBES.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-22 09:46:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO FIN DE CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-26 09:38:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO FIN CURSO'
            ]
        ]
    ],

    // 4. BLANCA DIAZ DEL VALLE
    [
        'apellidos' => 'DIAZ DEL VALLE',
        'nombre' => 'BLANCA',
        'dni' => '77871339D',
        'tutorias' => [
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-08-27 12:45:00',
                'asunto' => 'Información',
                'observaciones' => 'CONVOCATORIA ESTATAL 26 OCUPADOS '
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 17:36:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO SE LE LLAMA TAMBIEN A LAS 10:30'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:33:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA BLANCA,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. TE ESCRIBO CON TU PUNTO DE SITUACIÓN AHORA QUE ESTAMOS EN EL 34 % DEL CURSO; EL DETALLE ESTÁ EN LA FICHA ADJUNTA.\nENHORABUENA: HAS RECORRIDO LAS DOS UNIDADES, TIENES APROBADAS LA EVALUACIÓN INTERMEDIA Y LA FINAL Y YA HAS COMPLETADO LA ENCUESTA DE VALORACIÓN. ES UN RITMO EXCELENTE.\nSOLO TE QUEDA UN DETALLE PARA CUMPLIR EL REQUISITO DE CONTENIDOS AL 100 %: ABRIR LOS DOCUMENTOS UD1 Y UD2 QUE ACOMPAÑAN A CADA UNIDAD. CON ESO TENDRÍAS EL CURSO CERRADO MUCHO ANTES DEL 26 DE OCTUBRE.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ]
        ]
    ],

    // 5. IVET FONT PIQUE
    [
        'apellidos' => 'FONT PIQUE',
        'nombre' => 'IVET',
        'dni' => '48269972X',
        'tutorias' => [
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 10:40:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:17:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, IVET. 👏 ENHORABUENA POR APROBAR LA EVALUACIÓN INTERMEDIA. AUN ASÍ, TU PROGRESO ESTÁ EN EL 67% Y EL CURSO TERMINA EL 26 DE OCTUBRE. TE QUEDA SOLO UNA SEMANA PARA COMPLETAR LO PENDIENTE, ASÍ QUE NO LO DEJES PARA EL ÚLTIMO MOMENTO. SI NECESITAS ALGO, AQUÍ ESTOY.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-22 09:41:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO FIN DE CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-22 10:38:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'DEVUELVE LA LLAMADA PARA DECIRME QUE LO FINALIZA ENTRE HOY Y MAÑANA'
            ]
        ]
    ],

    // 6. CARLOS ALBERTO GARCIA GARCIA
    [
        'apellidos' => 'GARCIA GARCIA',
        'nombre' => 'CARLOS ALBERTO',
        'dni' => '03463069M',
        'tutorias' => [
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 10:48:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-21 12:04:00',
                'asunto' => 'Encuesta incidentada',
                'observaciones' => 'NO HA REALIZADO LA EVALUACIÓN DE NIVEL'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:09:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA CARLOS,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. CON EL CURSO AL 34 % DE SU DURACIÓN TE ENVÍO TU PUNTO DE SITUACIÓN, QUE TIENES DETALLADO EN LA FICHA ADJUNTA.\nHE VISTO QUE YA HAS RESPONDIDO LA ENCUESTA DE VALORACIÓN, ASÍ QUE ESE REQUISITO QUEDA CUMPLIDO. SIN EMBARGO, TODAVÍA NO HAS EMPEZADO LOS CONTENIDOS: LA UNIDAD 1 ESTÁ SIN ABRIR.\nPARA SUPERAR EL CURSO NECESITAS VISUALIZAR EL 100 % DE LAS DOS UNIDADES Y APROBAR LAS EVALUACIONES INTERMEDIA Y FINAL. TE SUGIERO EMPEZAR ESTA MISMA SEMANA POR LA UNIDAD 1; QUEDAN CASI CUATRO SEMANAS HASTA EL 26 DE OCTUBRE Y HAY TIEMPO DE SOBRA SI ARRANCAS YA.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:12:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "⚠️ CARLOS, BUENOS DÍAS. TE RECUERDO QUE EL CURSO FINALIZA EL 26 DE OCTUBRE Y ESTÁS EN EL 56%. ADEMÁS, TIENES LA EVALUACIÓN INTERMEDIA SIN TERMINAR Y NO ENTRAS DESDE EL 8 DE OCTUBRE. ME PREOCUPA QUE NO TE DÉ TIEMPO. RETÓMALA HOY SI PUEDES Y SIGUE CON LO QUE QUEDA. CUALQUIER DUDA, ME DICES.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-22 09:33:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO DE FIN DE CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-26 09:38:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO FIN CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-10-26 09:38:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'RECORDATORIO FIN CURSO'
            ]
        ]
    ],

    // 7. TERESA GARCIA PAZOS
    [
        'apellidos' => 'GARCIA PAZOS',
        'nombre' => 'TERESA',
        'dni' => '46915920Z',
        'tutorias' => [
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 09:15:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-21 10:32:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'NO SE HA CONECTADO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:42:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA TERESA,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. HEMOS CUBIERTO YA EL 34 % DEL CURSO Y TE DEJO AQUÍ TU SITUACIÓN ACTUAL, CON EL DETALLE EN LA FICHA QUE ACOMPAÑA A ESTE CORREO.\nTIENES SUPERADA LA PARTE INICIAL, CON LA EVALUACIÓN DE NIVEL HECHA. AHORA EL CURSO PIDE DAR EL SALTO A LA UNIDAD 1, QUE TODAVÍA ESTÁ PENDIENTE.\nSI RESERVAS ALGO DE TIEMPO ESTOS DÍAS PARA LEERLA Y HACES DESPUÉS LA EVALUACIÓN INTERMEDIA, LLEGARÁS A LA SEGUNDA MITAD DEL CURSO SIN AGOBIOS. CUENTA CONMIGO PARA LO QUE NECESITES.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:07:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, TERESA. TE ESCRIBO CON BASTANTE PREOCUPACIÓN: NO ENTRAS AL CURSO DESDE EL 21 DE SEPTIEMBRE Y TU PROGRESO ESTÁ EN EL 44%. EL CURSO CIERRA EL LUNES 26 DE OCTUBRE, DENTRO DE SOLO 6 DÍAS, Y SI NO LO COMPLETAS NO PODRÁS OBTENER EL CERTIFICADO. TODAVÍA ESTÁS A TIEMPO, PERO NECESITAS PONERTE HOY MISMO. SI TIENES ALGÚN PROBLEMA PARA ACCEDER, DÍMELO Y TE AYUDO ENSEGUIDA. 🙏\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ]
        ]
    ],

    // 8. LETICIA GONZALEZ SANTOS
    [
        'apellidos' => 'GONZALEZ SANTOS',
        'nombre' => 'LETICIA',
        'dni' => '71638757J',
        'tutorias' => [
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-08-31 10:57:00',
                'asunto' => 'Información',
                'observaciones' => 'CONV. ESTATAL'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 13:00:00',
                'asunto' => 'Inicio del curso',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-16 10:03:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'
            ],
            [
                'forma' => 'Teléfono',
                'fecha_hora' => '2026-09-21 16:10:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => 'NO SE HA CONECTADO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:43:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA LETICIA,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO, Y TE ESCRIBO PARA QUE SEPAS EN QUÉ PUNTO ESTÁS AHORA QUE EL CURSO VA POR EL 34 % DE SU DURACIÓN. EN LA FICHA ADJUNTA TIENES CADA REQUISITO.\nEL ARRANQUE ESTÁ COMPLETO Y LA EVALUACIÓN DE NIVEL, HECHA. LO QUE QUEDA POR DELANTE ES TODO EL CONTENIDO DE LAS DOS UNIDADES Y LAS EVALUACIONES INTERMEDIA Y FINAL.\nNO ES MUCHO SI LO REPARTES BIEN: UNA UNIDAD POR SEMANA TE DEJA MARGEN DE SOBRA. TE ANIMO A EMPEZAR LA UNIDAD 1 CUANTO ANTES.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ]
        ]
    ],

    // 9. NOYLIN VANESSA GRAJAL RODRIGUEZ
    [
        'apellidos' => 'GRAJAL RODRIGUEZ',
        'nombre' => 'NOYLIN VANESSA',
        'dni' => 'Y4810875W',
        'tutorias' => [
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-01-20 13:27:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN DE NIVEL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-01-20 13:27:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN DE NIVEL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-02-06 14:04:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'FINALIZA EL CURSO Y PREGUNTA POR EL DIPLOMA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-02-19 13:46:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'INICIO DEL CURSO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-03-05 13:47:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN INTERMEDIA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-03-09 13:50:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN INTERMEDIA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-03-10 11:55:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN INTERMEDIA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-04-09 13:13:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'INICIO DE CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-04-13 10:46:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN DE NIVEL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-04-24 13:59:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN INTERMEDIA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-04-30 12:02:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN INTERMEDIA'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-05-13 14:28:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN FINAL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-05-15 13:08:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN FINAL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-05-18 11:35:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'EVALUACIÓN FINAL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-05-19 12:26:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'FINALIZACIÓN DEL CURSO Y TIEMPO DE CONEXIÓN'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-05-21 12:00:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'CONFIRMAR TIEMPO DE CONEXIÓN'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-07-03 10:03:00', 'asunto' => 'Información', 'observaciones' => 'SEGUIMIENTO DEL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-07-08 18:24:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => '25%'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-09 19:00:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'SEGUIMIENTO 50%'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-20 22:47:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'INFORMACION'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-23 18:13:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-24 12:07:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-28 10:26:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-29 10:16:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:08:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:44:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA NOYLIN,\nSOY PATRICIA, TU TUTORA EN EL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. ESTAMOS EN EL 34 % DEL CURSO Y TE ENVÍO TU PUNTO DE SITUACIÓN, QUE TIENES EN DETALLE EN LA FICHA ADJUNTA.\nHAS CUMPLIDO CON LA EVALUACIÓN DE NIVEL Y LAS ACTIVIDADES DE BIENVENIDA, PERO TODAVÍA NO HAS ENTRADO EN LA UNIDAD 1.\nPARA QUE NO SE TE ACUMULE EL TRABAJO AL FINAL, TE ACONSEJO EMPEZAR LA UNIDAD 1 EN LOS PRÓXIMOS DÍAS Y HACER LA EVALUACIÓN INTERMEDIA EN CUANTO LA ACABES. SI HAY ALGO QUE TE LO ESTÉ PONIENDO DIFÍCIL, CUÉNTAMELO.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-30 10:07:00',
                'asunto' => 'Información',
                'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'
            ],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:16:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "⏰ NOYLIN, HOLA. TIENES LA EVALUACIÓN FINAL SIN TERMINAR, ESTÁS EN EL 67% Y NO TE CONECTAS DESDE EL 6 DE OCTUBRE. EL PLAZO ACABA EL LUNES 26 DE OCTUBRE Y DESPUÉS NO SE PODRÁ HACER. POR FAVOR, ENTRA ESTOS DÍAS Y TERMÍNALA. SI TUVISTE ALGÚN PROBLEMA CON ELLA, CUÉNTAMELO Y LO REVISAMOS.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ]
        ]
    ],

    // 10. VIOLETA LORA HERNANDEZ
    [
        'apellidos' => 'LORA HERNANDEZ',
        'nombre' => 'VIOLETA',
        'dni' => '41504908M',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:09:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:45:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA VIOLETA,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. TE ESCRIBO CON TU PUNTO DE SITUACIÓN AHORA QUE EL CURSO HA LLEGADO AL 34 % DE SU DURACIÓN; EN LA FICHA ADJUNTA ESTÁ TODO DESGLOSADO.\nLA EVALUACIÓN DE NIVEL ESTÁ HECHA, QUE ERA EL REQUISITO CON PLAZO MÁS TEMPRANO. LO QUE TIENES PENDIENTE AHORA ES EMPEZAR EL TEMARIO.\nLA UNIDAD 1 ES EL SIGUIENTE PASO, Y TRAS ELLA LA EVALUACIÓN INTERMEDIA. SI LA TRABAJAS ESTA SEMANA, IRÁS BIEN ENCAMINADA HACIA EL CIERRE DEL 26 DE OCTUBRE.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:13:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "🚨 HOLA, VIOLETA. TE ESCRIBO CON PREOCUPACIÓN: EN LA PLATAFORMA SOLO APARECE COMPLETADA LA BIENVENIDA AL CURSO, ASÍ QUE TE QUEDA PRÁCTICAMENTE TODO POR HACER, Y EL CURSO TERMINA EL LUNES 26 DE OCTUBRE. ES URGENTE QUE EMPIECES HOY MISMO Y LE DEDIQUES TIEMPO CADA DÍA. SI TIENES ALGÚN PROBLEMA CON EL ACCESO O CON LA PLATAFORMA, DÍMELO YA Y LO SOLUCIONAMOS.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ]
        ]
    ],

    // 11. MONICA MARZO CUEVAS
    [
        'apellidos' => 'MARZO CUEVAS',
        'nombre' => 'MONICA',
        'dni' => '29173152K',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:12:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-21 10:27:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'NO SE HA CONECTADO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-09 09:45:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'SEGUIMIENTO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-14 09:35:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'POCA ACTIVIDAD EN LA PLATAFORMA'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-22 09:36:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO FIN DE CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 18:19:00',
                'asunto' => 'Conexión 25%',
                'observaciones' => "[18:19, 15/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: ¡HOLA DE NUEVO MÓNICA!\n\nSOY PATRICIA FERREIRO, TU TUTORA DEL CURSO ADGD073PO - DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO, QUE COMIENZA EL 15/09/2026.\n\nANTES DE NADA, ¿PODRÍAS CONFIRMARME SI HAS RECIBIDO CORRECTAMENTE TUS CLAVES DE ACCESO A LA PLATAFORMA (USUARIO Y CONTRASEÑA)? SI TIENES CUALQUIER PROBLEMA PARA ENTRAR, DÍMELO Y LO SOLUCIONAMOS ENSEGUIDA.\n\nTE RECUERDO LOS REQUISITOS PARA SUPERAR EL CURSO:\n\n✅ REALIZAR LA EVALUACIÓN DE NIVEL ANTES DEL 23/09/2026 (OBLIGATORIA PARA PODER CONTINUAR).\n✅ VISUALIZAR EL 100% DE LOS CONTENIDOS DE LAS UNIDADES.\n✅ REALIZAR LA EVALUACIÓN INTERMEDIA Y LA EVALUACIÓN FINAL, CON UNA NOTA MEDIA ENTRE AMBAS DE 5 O MÁS.\n✅ COMPLETAR LA ENCUESTA DE SATISFACCIÓN AL FINALIZAR (OBLIGATORIA PARA EL DIPLOMA).\n\nESTOY A TU DISPOSICIÓN...\n[21:06, 15/9/2026] MONICA MARZO CUEVAS: HOLA!!!, LAS CLAVES DE ACCESO SON LAS MISMAS QUE EL CURSO ANTERIOR???\n[8:12, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: NO, HEMOS CAMBIADO DE PLATAFORMA!\n[8:13, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: TE ACABO DE REENVIAR EL MAIL Y TE LAS PASO TAMBIEN POR AQUI!\n[8:13, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: HTTPS://AULAVIRTUAL.GRUPOEFP.ES/\n[8:13, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: ALUMNO: MONICA MARZO CUEVAS\nE-MAIL: MMARZO@ATISAE.COM\nUSUARIO MOODLE: 29173152K\nCONTRASEÑA: EDITE29173152K!"
            ]
        ]
    ],

    // 12. FRANCISCO MOLERO AGUERA
    [
        'apellidos' => 'MOLERO AGUERA',
        'nombre' => 'FRANCISCO',
        'dni' => '22961387G',
        'tutorias' => [
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-02-11 17:13:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-02-17 11:34:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:16:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:47:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA FRANCISCO,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO, Y QUERÍA CONTARTE CÓMO VA TU AVANCE AHORA QUE HEMOS ALCANZADO EL 34 % DEL CURSO. TIENES EL DETALLE EN LA FICHA ADJUNTA.\nTODO LO DEL INICIO ESTÁ EN ORDEN, INCLUIDA LA EVALUACIÓN DE NIVEL. EL PASO QUE FALTA ES ENTRAR EN LOS CONTENIDOS: LA UNIDAD 1 SIGUE SIN ABRIR.\nTE RECOMIENDO PONERTE CON ELLA EN LOS PRÓXIMOS DÍAS Y HACER LA EVALUACIÓN INTERMEDIA AL TERMINARLA. SI TIENES CUALQUIER PROBLEMA PARA ACCEDER AL MATERIAL, DÍMELO Y LO VEMOS.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:08:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "⚠️ FRANCISCO, HOLA. TE ESCRIBO PORQUE ESTÁS EN EL 44% DEL CURSO Y NO TE CONECTAS DESDE EL 8 DE OCTUBRE. LA FECHA LÍMITE ES EL 26 DE OCTUBRE Y TE QUEDA MÁS DE LA MITAD POR HACER, ASÍ QUE ES IMPORTANTE QUE EMPIECES YA. SI LO DEJAS PARA EL FINAL, NO TE DARÁ TIEMPO. ¿PUEDES ENTRAR HOY? SI TIENES ALGÚN PROBLEMA, AVÍSAME.\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-22 09:39:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO DE FIN DE CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-26 09:33:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORUI FIN DE CURSO']
        ]
    ],

    // 13. MANUEL MIGUEL MONEDO LOPEZ
    [
        'apellidos' => 'MONEDO LOPEZ',
        'nombre' => 'MANUEL MIGUEL',
        'dni' => '01183604R',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-03-16 15:05:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'CASI FINALIZADO EL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-03-23 09:55:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-03-24 12:30:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-03-27 14:30:00', 'asunto' => 'Recepción diploma', 'observaciones' => 'DESCARGA DE DIPLOMA'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-05-14 14:31:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-05-18 09:18:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-07-17 11:36:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-08-27 10:38:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-08-27 12:18:00', 'asunto' => 'Información', 'observaciones' => 'CONV. ESTATAL'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:22:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:10:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, MANUEL. 👋 HE VISTO QUE ENTRASTE HACE UNOS DÍAS, PERO TU PROGRESO SIGUE EN EL 44% Y EL CURSO TERMINA EL LUNES 26 DE OCTUBRE. QUEDA MENOS DE UNA SEMANA Y AÚN TE FALTA MÁS DE LA MITAD, ASÍ QUE NECESITO QUE LE DES UN BUEN EMPUJÓN ESTOS DÍAS. SI TE ATASCAS EN ALGO, ESCRÍBEME Y LO VEMOS JUNTOS. ⏳\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-22 09:49:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO FIN CURSO Y PREGUNTARLE COMO SE ENCUENTRA']
        ]
    ],

    // 14. NEREA ROBAINA BELTRAN
    [
        'apellidos' => 'ROBAINA BELTRAN',
        'nombre' => 'NEREA',
        'dni' => '48833393T',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:22:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:22:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-15 18:21:00',
                'asunto' => 'Conexión 25%',
                'observaciones' => "[18:21, 15/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: ¡HOLA NEREA!\n\nSOY PATRICIA FERREIRO, TU TUTORA DEL CURSO ADGD073PO - DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO, QUE COMIENZA EL 15/09/2026.\n\nANTES DE NADA, ¿PODRÍAS CONFIRMARME SI HAS RECIBIDO CORRECTAMENTE TUS CLAVES DE ACCESO A LA PLATAFORMA (USUARIO Y CONTRASEÑA)? SI TIENES CUALQUIER PROBLEMA PARA ENTRAR, DÍMELO Y LO SOLUCIONAMOS ENSEGUIDA.\n\nTE RECUERDO LOS REQUISITOS PARA SUPERAR EL CURSO:\n\n✅ REALIZAR LA EVALUACIÓN DE NIVEL ANTES DEL 23/09/2026 (OBLIGATORIA PARA PODER CONTINUAR).\n✅ VISUALIZAR EL 100% DE LOS CONTENIDOS DE LAS UNIDADES.\n✅ REALIZAR LA EVALUACIÓN INTERMEDIA Y LA EVALUACIÓN FINAL, CON UNA NOTA MEDIA ENTRE AMBAS DE 5 O MÁS.\n✅ COMPLETAR LA ENCUESTA DE SATISFACCIÓN AL FINALIZAR (OBLIGATORIA PARA EL DIPLOMA).\n\nESTOY A TU DISPOSICIÓN...\n[22:54, 15/9/2026] NEREA ROBAINA BELTRAN: HOLA! NO ME DEJA ACCEDER A LA INTRODUCCIÓN. HE PODIDO PONER EL MENSAJE DE BIENVENIDA, PERO NADA MAS\n[8:12, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: BUENOS DIAS NEREA:\n[8:12, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: EL CURSO ES COMO UN VIDEOJUEGO. VA POR NIVELES.\n[8:12, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: Y HAY QUE DESBLOQUEARLOS. PRIMERO TIENES QUE REALIZAR LA PRESENTACIÓN EN EL FORO, DESPUÉS TIENES QUE ABRIR LA BIENVENIDA AL CURSO Y EL RECIBÍ ( EN ESE ORDEN) Y ENTONCES PODRÁS REALIZAR LA EVALUACIÓN DE NIVEL.\n[8:12, 16/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: INDEPENDIENTEMENTE DE LA CALIFICACIÓN, UNA VEZ REALIZADA LA EVALUACIÓN DE NIVEL SE DESBLOQUEARA LA UD1"
            ],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-22 12:18:00', 'asunto' => 'Conexión 25%', 'observaciones' => "HOLA NEREA,\nRECUERDA REALIZAR LA EVALUACION DE NIVEL EN CUANTO PUEDAS?"],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-23 11:29:00', 'asunto' => 'Conexión 25%', 'observaciones' => 'HOLA NEREA!!'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-01 11:07:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'REVISAR LOS REQUISITOS DE SUPERACIÓN'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-09 10:08:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LLAMADA DE SEGUIMIENTO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-14 10:09:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'NO AVANZA EN LOS CONTENIDOS'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-10-22 10:09:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => "[11:49, 23/9/2026] ESCUELA DE FORMACIÓN PROFESIONAL: HOLA NEREA!!\n[10:10, 22/10/2026] ESCUELA DE FORMACIÓN PROFESIONAL: HOLA NEREA, EL CURSO FINALIZA EL PRÓXIMO 26/10. AUN ESTAS A TIEMPO!"],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-26 09:40:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO FIN CURSO']
        ]
    ],

    // 15. MIGUEL ANGEL RODRIGUEZ CASAPERALTA
    [
        'apellidos' => 'RODRIGUEZ CASAPERALTA',
        'nombre' => 'MIGUEL ANGEL',
        'dni' => '80246424E',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:26:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-26 09:39:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'RECORDATORIO FIN CURSO']
        ]
    ],

    // 16. BEATRIZ RODRIGUEZ GARCIA
    [
        'apellidos' => 'RODRIGUEZ GARCIA',
        'nombre' => 'BEATRIZ',
        'dni' => '53557599Y',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-06-22 09:14:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-06-22 10:19:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-07-03 09:47:00', 'asunto' => 'Información', 'observaciones' => 'SEGUIMIENTO DEL CURSO'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-06 18:53:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'INFORMACION'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-06 18:53:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'INFORMACION'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-09 19:00:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'SEGUIMIENTO 50%'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-07-17 11:55:00', 'asunto' => 'Información', 'observaciones' => 'CONVOCATORIA NACIONAL 2024'],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-16 11:25:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'LA LLAMO PARA PRESENTARME Y COMENTARLE LOS REQUISITOS DE SUPERACION DEL CURSO'],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-09-21 09:54:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'NO HA REALIZADO LA EVALUACIÓN DE NIVEL'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:48:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA BEATRIZ,\nSOY PATRICIA, TUTORA DEL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. ESTAMOS EN EL 34 % DEL CURSO Y TE HAGO LLEGAR TU PUNTO DE SITUACIÓN, CON EL DETALLE EN LA FICHA ADJUNTA.\nVAS JUSTO DONDE TOCA: HAS COMPLETADO LA UNIDAD 1 Y TIENES APROBADA LA EVALUACIÓN INTERMEDIA. BUEN TRABAJO.\nEL SIGUIENTE PASO ES LA UNIDAD 2 Y, AL TERMINARLA, LA EVALUACIÓN FINAL. NO OLVIDES ABRIR TAMBIÉN LOS DOCUMENTOS UD1 Y UD2, QUE CUENTAN PARA EL 100 % DE LOS CONTENIDOS.\nSIGUIENDO ESTE RITMO, CERRARÁS EL CURSO SIN PROBLEMA ANTES DEL 26 DE OCTUBRE.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:18:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, BEATRIZ. TE ESCRIBO PORQUE LLEVAS DESDE EL 8 DE OCTUBRE SIN ENTRAR Y TU PROGRESO ESTÁ EN EL 67%. EL CURSO CIERRA EL LUNES 26 DE OCTUBRE, EN SOLO 6 DÍAS. YA TIENES BUENA PARTE HECHA, ASÍ QUE SERÍA UNA PENA QUEDARTE SIN EL CERTIFICADO POR EL ÚLTIMO TRAMO. 🙏 ¡ÁNIMO Y A POR ELLO!\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ],
            ['forma' => 'Teléfono', 'fecha_hora' => '2026-10-22 09:31:00', 'asunto' => 'Seguimiento del curso', 'observaciones' => 'SIN CONEXIÓN DESDE EL 8 DE OCTUBRE']
        ]
    ],

    // 17. ROMAN URRUTIA RUIZ DE LA FUENTE
    [
        'apellidos' => 'URRUTIA RUIZ DE LA FUENTE',
        'nombre' => 'ROMAN',
        'dni' => '74676629E',
        'tutorias' => [
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-15 13:00:00', 'asunto' => 'Inicio del curso', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS. Y REENVIO DE CLAVES NECESARIAS'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-09-29 09:50:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA ROMÁN,\nSOY PATRICIA, TU TUTORA EN EL CURSO DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO. AHORA QUE EL CURSO HA LLEGADO AL 34 % DE SU DURACIÓN, TE ENVÍO TU PUNTO DE SITUACIÓN; LO TIENES CON DETALLE EN LA FICHA ADJUNTA.\nHAS COMPLETADO LA EVALUACIÓN DE NIVEL Y LAS ACTIVIDADES INICIALES. LO QUE FALTA ES EMPEZAR LA UNIDAD 1, QUE TODAVÍA NO HAS ABIERTO.\nMI CONSEJO ES TRABAJARLA ESTA SEMANA Y HACER LA EVALUACIÓN INTERMEDIA EN CUANTO LA TERMINES. ASÍ TE QUEDARÁ LA SEGUNDA UNIDAD PARA LAS SEMANAS SIGUIENTES, CON TIEMPO DE SOBRA.\nUN SALUDO,\nPATRICIA FERREIRO\nTUTORA · DIRECCIÓN POR OBJETIVOS Y GESTIÓN DEL DESEMPEÑO (ADGD073PO)"
            ],
            ['forma' => 'Whatsapp', 'fecha_hora' => '2026-09-30 10:07:00', 'asunto' => 'Información', 'observaciones' => 'ENVIADO UN WHATSAPP A TODOS LOS ALUMNOS INDICANDO QUE LE HA LLEGADO POR ERROR UN MENSAJE DE LA PLATAFORMA DICIENDO QUE LES HAN DADO DE BAJA EN EL CURSO'],
            [
                'forma' => 'Whatsapp',
                'fecha_hora' => '2026-10-20 10:15:00',
                'asunto' => 'Seguimiento del curso',
                'observaciones' => "HOLA, ROMÁN. TE ESCRIBO PARA RECORDARTE QUE EL CURSO CIERRA EL 26 DE OCTUBRE Y ESTÁS EN EL 67%. QUEDAN 6 DÍAS PARA COMPLETAR LO QUE FALTA. NO ES MUCHO TIEMPO, ASÍ QUE TE RECOMIENDO ORGANIZARTE DESDE HOY PARA LLEGAR SIN AGOBIOS. ¡ÁNIMO! SE QUE ES UNA TEMPORADA COMPLICADA 💪\nPATRICIA FERREIRO\nTUTORA DEL CURSO"
            ]
        ]
    ]
];

// PROCESAR VOLCADO
$total_alumnos = count($dataset);
$alumnos_creados = 0;
$alumnos_existentes = 0;
$matriculas_creadas = 0;
$tutorias_insertadas = 0;
$tutorias_existentes = 0;
$contactados_inicio = 0;
$contactados_mitad = 0;
$contactados_7dias = 0;
$contactados_cierre = 0;

// Obtener alumnos actualmente matriculados en este grupo si existe
$alumnosEnGrupo = [];
$conv_id_for_mat = $convocatoria_id ?? 0;

if ($grupo_id) {
    $stmtGroupM = $pdo->prepare("
        SELECT m.id as matricula_id, a.id as alumno_id, a.dni, a.nombre, a.primer_apellido, a.segundo_apellido
        FROM matriculas m
        JOIN alumnos a ON m.alumno_id = a.id
        WHERE m.grupo_id = ?
    ");
    $stmtGroupM->execute([$grupo_id]);
    $alumnosEnGrupo = $stmtGroupM->fetchAll(PDO::FETCH_ASSOC);

    $stmtConvId = $pdo->prepare("
        SELECT COALESCE(p.convocatoria_id, c.id) 
        FROM grupos g 
        JOIN acciones_formativas af ON g.accion_id = af.id 
        LEFT JOIN planes p ON af.plan_id = p.id 
        LEFT JOIN convocatorias c ON (p.convocatoria_id = c.id OR c.codigo_expediente = g.expediente OR c.codigo_expediente = ?) 
        WHERE g.id = ? LIMIT 1
    ");
    $stmtConvId->execute([$codigo_expediente, $grupo_id]);
    $conv_id_for_mat = (int)$stmtConvId->fetchColumn() ?: $conv_id_for_mat;
}

if (!$conv_id_for_mat) {
    $stmtC1 = $pdo->prepare("SELECT id FROM convocatorias WHERE codigo_expediente = ? LIMIT 1");
    $stmtC1->execute([$codigo_expediente]);
    $conv_id_for_mat = (int)$stmtC1->fetchColumn();
    if (!$conv_id_for_mat) {
        $stmtC2 = $pdo->query("SELECT id FROM convocatorias ORDER BY id ASC LIMIT 1");
        $conv_id_for_mat = (int)$stmtC2->fetchColumn() ?: 1;
    }
}

if (!function_exists('normalizarTextoParaComparar')) {
    function normalizarTextoParaComparar($str) {
        $str = mb_strtolower((string)$str, 'UTF-8');
        $str = str_replace(['á','é','í','ó','ú','ü','ñ','Á','É','Í','Ó','Ú','Ü','Ñ'], ['a','e','i','o','u','u','n','a','e','i','o','u','u','n'], $str);
        return preg_replace('/[^a-z0-9]/', '', $str);
    }
}

$pdo->beginTransaction();

try {
    foreach ($dataset as $rowAlumno) {
        $dni = strtoupper(trim(preg_replace('/[^a-zA-Z0-9]/', '', $rowAlumno['dni'])));
        $nombre = trim($rowAlumno['nombre']);
        $apellidos = trim($rowAlumno['apellidos']);

        // Separar primer y segundo apellido
        $parts = explode(' ', $apellidos, 2);
        $primer_ap = $parts[0] ?? '';
        $segundo_ap = $parts[1] ?? '';

        $norm_dni = normalizarTextoParaComparar($dni);
        $norm_nom = normalizarTextoParaComparar($nombre);
        $norm_ap1 = normalizarTextoParaComparar($primer_ap);
        $norm_apellidos = normalizarTextoParaComparar($apellidos);

        $alumno_id = 0;
        $matricula_id = 0;

        // 1. Buscar primero entre los alumnos ya matriculados en este grupo
        foreach ($alumnosEnGrupo as $alG) {
            $gDni = normalizarTextoParaComparar($alG['dni'] ?? '');
            $gNom = normalizarTextoParaComparar($alG['nombre'] ?? '');
            $gAp1 = normalizarTextoParaComparar($alG['primer_apellido'] ?? '');
            $gAps = normalizarTextoParaComparar(($alG['primer_apellido'] ?? '') . ' ' . ($alG['segundo_apellido'] ?? ''));

            if (!empty($norm_dni) && $gDni === $norm_dni) {
                $alumno_id = (int)$alG['alumno_id'];
                $matricula_id = (int)$alG['matricula_id'];
                break;
            }
            if (!empty($norm_ap1) && (strpos($gAps, $norm_ap1) !== false || strpos($norm_apellidos, $gAp1) !== false) && (strpos($gNom, $norm_nom) !== false || strpos($norm_nom, $gNom) !== false)) {
                $alumno_id = (int)$alG['alumno_id'];
                $matricula_id = (int)$alG['matricula_id'];
                break;
            }
        }

        // 2. Si no estaba en el grupo, buscar o crear alumno en la BD
        if (!$alumno_id) {
            $stmtSearchAl = $pdo->prepare("SELECT id FROM alumnos WHERE dni = ? LIMIT 1");
            $stmtSearchAl->execute([$dni]);
            $alumno_id = $stmtSearchAl->fetchColumn();

            if (!$alumno_id) {
                $stmtSearchAl2 = $pdo->prepare("
                    SELECT id FROM alumnos 
                    WHERE (primer_apellido LIKE ? AND nombre LIKE ?)
                       OR (CONCAT(nombre, ' ', primer_apellido) LIKE ?)
                    LIMIT 1
                ");
                $stmtSearchAl2->execute(["%$primer_ap%", "%$nombre%", "%$nombre%$primer_ap%"]);
                $alumno_id = $stmtSearchAl2->fetchColumn();
            }
        }

        if ($alumno_id) {
            $alumnos_existentes++;
            $pdo->prepare("UPDATE alumnos SET dni = COALESCE(NULLIF(dni, ''), ?), nombre = COALESCE(NULLIF(nombre, ''), ?), primer_apellido = COALESCE(NULLIF(primer_apellido, ''), ?), segundo_apellido = COALESCE(NULLIF(segundo_apellido, ''), ?) WHERE id = ?")
                ->execute([$dni, $nombre, $primer_ap, $segundo_ap, $alumno_id]);
        } else {
            $emailGen = strtolower($dni) . "@alumnos.grupoefp.es";
            $stmtInsAl = $pdo->prepare("INSERT INTO alumnos (dni, nombre, primer_apellido, segundo_apellido, email) VALUES (?, ?, ?, ?, ?)");
            $stmtInsAl->execute([$dni, $nombre, $primer_ap, $segundo_ap, $emailGen]);
            $alumno_id = $pdo->lastInsertId();
            $alumnos_creados++;
        }

        // 3. Asegurar Matrícula en el Grupo
        if (!$matricula_id) {
            $stmtMat = $pdo->prepare("SELECT id FROM matriculas WHERE alumno_id = ? AND grupo_id = ? LIMIT 1");
            $stmtMat->execute([$alumno_id, $grupo_id]);
            $matricula_id = $stmtMat->fetchColumn();

            if (!$matricula_id) {
                $stmtInsMat = $pdo->prepare("
                    INSERT INTO matriculas (convocatoria_id, alumno_id, grupo_id, fecha_matricula, estado, diploma_entregado, diploma_tipo, llamada_inicio, llamada_mitad, llamada_7dias, llamada_cierre, envio_claves, conectado) 
                    VALUES (?, ?, ?, '2026-09-15', 'finalizado', 1, 'Aprovechamiento', 0, 0, 0, 0, 1, 1)
                ");
                $stmtInsMat->execute([$conv_id_for_mat, $alumno_id, $grupo_id]);
                $matricula_id = $pdo->lastInsertId();
                $matriculas_creadas++;
            }
        }

        $has_inicio = 0;
        $has_mitad = 0;
        $has_7dias = 0;
        $has_cierre = 0;

        // 3. Volcar Tutorías del alumno
        foreach ($rowAlumno['tutorias'] as $tut) {
            $dt = new DateTime($tut['fecha_hora']);
            $fecha = $dt->format('Y-m-d');
            $hora = $dt->format('H:i:s');
            $forma = trim($tut['forma']);
            $asunto = trim($tut['asunto']);
            $observaciones = trim($tut['observaciones']);

            // Determinar motivo y etapa según fecha y contenido
            $motivo = 'Seguimiento';
            if (stripos($asunto, 'Inicio') !== false || stripos($observaciones, 'WHATSAPP A TODOS') !== false || ($fecha >= '2026-09-15' && $fecha <= '2026-09-22')) {
                $has_inicio = 1;
                $motivo = 'Bienvenida';
            } elseif (stripos($asunto, 'Mitad') !== false || ($fecha >= '2026-09-23' && $fecha <= '2026-10-18')) {
                $has_mitad = 1;
                $motivo = 'Seguimiento';
            } elseif (stripos($asunto, '7') !== false || ($fecha >= '2026-10-19' && $fecha <= '2026-10-25')) {
                $has_7dias = 1;
                $motivo = '7 días fin';
            } elseif (stripos($asunto, 'Cierre') !== false || stripos($observaciones, 'FIN CURSO') !== false || $fecha >= '2026-10-26') {
                $has_cierre = 1;
                $motivo = 'Cierre';
            }

            // Comprobar si ya existe idéntica para evitar duplicar
            $stmtCheckTut = $pdo->prepare("
                SELECT id FROM tutorias_seguimiento 
                WHERE alumno_id = ? AND (curso_id = ? OR curso_id = ?) AND fecha = ? AND hora = ? AND asunto = ?
                LIMIT 1
            ");
            $stmtCheckTut->execute([$alumno_id, $accion_id, $curso_base_id, $fecha, $hora, $asunto]);
            $tut_id = $stmtCheckTut->fetchColumn();

            if ($tut_id) {
                // Actualizar notas y observaciones por si hubiera cambios
                $pdo->prepare("UPDATE tutorias_seguimiento SET forma = ?, notas = ?, motivo = ?, usuario_id = ? WHERE id = ?")
                    ->execute([$forma, $observaciones, $motivo, $tutor_id, $tut_id]);
                $tutorias_existentes++;
            } else {
                $stmtInsTut = $pdo->prepare("
                    INSERT INTO tutorias_seguimiento 
                    (alumno_id, curso_id, usuario_id, fecha, hora, forma, asunto, notas, motivo, quien_contacta, resultado, observaciones_internas) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Tutor', 'Realizada', ?)
                ");
                $stmtInsTut->execute([
                    $alumno_id, $accion_id, $tutor_id, $fecha, $hora, $forma, $asunto, $observaciones, $motivo, $observaciones
                ]);
                $tutorias_insertadas++;
            }
        }

        // Actualizar estados de llamadas en la matrícula
        $pdo->prepare("
            UPDATE matriculas 
            SET llamada_inicio = ?, 
                llamada_mitad = ?, 
                llamada_7dias = ?, 
                llamada_cierre = ?,
                envio_claves = 1,
                conectado = 1
            WHERE id = ?
        ")->execute([$has_inicio, $has_mitad, $has_7dias, $has_cierre, $matricula_id]);

        if ($has_inicio) $contactados_inicio++;
        if ($has_mitad) $contactados_mitad++;
        if ($has_7dias) $contactados_7dias++;
        if ($has_cierre) $contactados_cierre++;
    }

    $pdo->commit();
    $exito = true;
} catch (Exception $e) {
    $pdo->rollBack();
    $exito = false;
    $error_msg = $e->getMessage();
}

$urlDescargaExcel = "excel_informe_tutorias.php?accion_id={$accion_id}&grupo_id={$grupo_id}";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Volcado de Tutorías FUNDAE - ADGD073PO</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/main.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background: #f8fafc; padding: 2rem; }
        .card-volcado { max-width: 800px; margin: 0 auto; background: white; border-radius: 12px; border: 1px solid #e2e8f0; padding: 2rem; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
        .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin: 1.5rem 0; }
        .stat-box { background: #f1f5f9; padding: 1rem; border-radius: 8px; border: 1px solid #cbd5e1; text-align: center; }
        .stat-num { font-size: 1.8rem; font-weight: 700; color: #0284c7; }
        .stat-label { font-size: 0.75rem; color: #475569; text-transform: uppercase; font-weight: 600; }
        .btn-action { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 8px; font-weight: 600; text-decoration: none; color: white; background: #059669; }
        .btn-action:hover { background: #047857; }
    </style>
</head>
<body>
    <div class="card-volcado">
        <?php if ($exito): ?>
            <h1 style="color: #059669; margin-top: 0; display: flex; align-items: center; gap: 10px;">
                <i class="fa-solid fa-circle-check"></i> Volcado a Intranet Completado con Éxito
            </h1>
            <p style="color: #475569; font-size: 0.95rem;">
                Todos los registros del informe de tutorías para la acción formativa <strong><?= htmlspecialchars($titulo_curso) ?></strong> (Expediente <?= htmlspecialchars($codigo_expediente) ?>, Acción <?= htmlspecialchars($num_accion) ?>, Grupo <?= htmlspecialchars($num_grupo) ?>) han sido volcados en la base de datos de la Intranet.
            </p>

            <div class="stat-grid">
                <div class="stat-box">
                    <div class="stat-num"><?= $total_alumnos ?></div>
                    <div class="stat-label">Alumnos Procesados</div>
                </div>
                <div class="stat-box">
                    <div class="stat-num"><?= $tutorias_insertadas + $tutorias_existentes ?></div>
                    <div class="stat-label">Total Tutorías Registradas</div>
                </div>
                <div class="stat-box">
                    <div class="stat-num" style="color: #059669;"><?= $tutorias_insertadas ?></div>
                    <div class="stat-label">Tutorías Nuevas</div>
                </div>
                <div class="stat-box">
                    <div class="stat-num"><?= $matriculas_creadas ?></div>
                    <div class="stat-label">Matrículas Vinculadas</div>
                </div>
            </div>

            <h3 style="margin-top: 1.5rem; margin-bottom: 0.5rem; color: #0f172a; font-size: 1rem;">
                <i class="fa-solid fa-chart-pie" style="color: #0284c7;"></i> Cobertura por Etapas del Seguimiento:
            </h3>
            <div class="stat-grid">
                <div class="stat-box" style="border-top: 4px solid #0284c7;">
                    <div class="stat-num" style="color: #0284c7;"><?= $contactados_inicio ?> / <?= $total_alumnos ?></div>
                    <div class="stat-label">1. Inicio / Bienvenida</div>
                </div>
                <div class="stat-box" style="border-top: 4px solid #0891b2;">
                    <div class="stat-num" style="color: #0891b2;"><?= $contactados_mitad ?> / <?= $total_alumnos ?></div>
                    <div class="stat-label">2. Mitad de curso</div>
                </div>
                <div class="stat-box" style="border-top: 4px solid #f59e0b;">
                    <div class="stat-num" style="color: #f59e0b;"><?= $contactados_7dias ?> / <?= $total_alumnos ?></div>
                    <div class="stat-label">3. 7 días antes de fin</div>
                </div>
                <div class="stat-box" style="border-top: 4px solid #10b981;">
                    <div class="stat-num" style="color: #10b981;"><?= $contactados_cierre ?> / <?= $total_alumnos ?></div>
                    <div class="stat-label">4. Cierre de curso</div>
                </div>
            </div>

            <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 1.25rem; margin: 1.5rem 0;">
                <h4 style="margin: 0 0 0.5rem 0; color: #1e40af;"><i class="fa-solid fa-file-excel"></i> Informe Oficial FUNDAE Listo para Descargar:</h4>
                <p style="margin: 0 0 1rem 0; font-size: 0.88rem; color: #1e3a8a;">
                    Ya puedes descargar el informe Excel estructurado conforme al modelo oficial exigido por FUNDAE en requerimientos de tutorías a distancia:
                </p>
                <a href="<?= htmlspecialchars($urlDescargaExcel) ?>" class="btn-action" target="_blank">
                    <i class="fa-solid fa-download"></i> Descargar Excel Informe de Tutorías FUNDAE
                </a>
                <a href="tutorias.php?grupo_id=<?= $grupo_id ?>" class="btn-action" style="background: #0284c7; margin-left: 10px;">
                    <i class="fa-solid fa-users"></i> Ver en Gestión de Tutorías
                </a>
            </div>
        <?php else: ?>
            <h1 style="color: #dc2626; margin-top: 0; display: flex; align-items: center; gap: 10px;">
                <i class="fa-solid fa-triangle-exclamation"></i> Error durante el volcado
            </h1>
            <p style="color: #dc2626;">Error: <?= htmlspecialchars($error_msg) ?></p>
        <?php endif; ?>
    </div>
</body>
</html>
