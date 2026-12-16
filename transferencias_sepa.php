<?php
// transferencias_sepa.php
require_once 'includes/auth.php';
require_permission([ROLE_ADMIN, ROLE_ADMINISTRATIVO]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Transferencias SEPA - Grupo EFP</title>
    <link rel="stylesheet" href="css/main.css">
</head>
<body>
    <div class="app-container">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <h1>Transferencias Excel a SEPA XML</h1>
                <a href="contabilidad.php" class="btn btn-primary">Volver a Contabilidad</a>
            </header>
            <div style="padding: 2rem; background: white; border-radius: 8px; border: 1px solid #e2e8f0; margin-top: 2rem; text-align: center;">
                <h2>Módulo de Transferencias SEPA</h2>
                <p>Esta sección está actualmente en desarrollo.</p>
            </div>
        </main>
    </div>
</body>
</html>
