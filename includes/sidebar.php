<?php
// includes/sidebar.php
if (!isset($_SESSION['user_id'])) exit();

$current_page = basename($_SERVER['PHP_SELF']);
?>
<link rel="stylesheet" href="css/modern_ui.css?v=20261127r">
<link rel="stylesheet" href="css/redesign_2026.css?v=20261222a">
<script src="js/modern_ui.js?v=20261127r" defer></script>
<script src="js/redesign_2026.js?v=20261223a" defer></script>
<script>
    // Aplicar el ancho de la sidebar, diseño 2026 y tema antes de que se renderice el resto para evitar destellos
    (function() {
        document.documentElement.classList.add('ui-v2');
        const savedWidth = localStorage.getItem('sidebarWidth');
        if (savedWidth && window.innerWidth > 1024) {
            document.documentElement.style.setProperty('--sidebar-width', savedWidth + 'px');
        }
        
        const savedTheme = localStorage.getItem('theme');
        if (savedTheme === 'dark' || (!savedTheme && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark-theme');
        } else {
            document.documentElement.classList.remove('dark-theme');
        }
    })();
</script>

<?php if (isset($_SESSION['impersonator_id'])): ?>
<div style="position: fixed; top: 15px; left: 50%; transform: translateX(-50%); background: #ef4444; color: white; padding: 8px 20px; border-radius: 30px; font-size: 0.85rem; font-weight: 600; z-index: 99999; box-shadow: 0 4px 12px rgba(239, 68, 68, 0.3); display: flex; align-items: center; gap: 15px;">
    <span>⚠️ Estás como <strong><?= htmlspecialchars($_SESSION['nombre_completo']) ?></strong></span>
    <a href="revert_impersonate.php" style="background: white; color: #ef4444; text-decoration: none; padding: 4px 12px; border-radius: 15px; font-size: 0.8rem; font-weight: 700; transition: transform 0.2s;">Volver a mi cuenta</a>
</div>
<?php endif; ?>

<!-- Mobile Toggle Button -->
<button class="menu-toggle" onclick="toggleSidebar()" aria-label="Abrir menú">
    <svg viewBox="0 0 24 24" width="24" height="24"><path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/></svg>
</button>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sidebar-logo">
            <img src="img/logo_efp.png" alt="Grupo EFP Logo">
        </div>
        <div class="sidebar-title">
            Grupo EFP
            <span>Gestión Académica</span>
        </div>
        <button class="mobile-close" onclick="toggleSidebar()" aria-label="Cerrar menú">
            <svg viewBox="0 0 24 24" width="24" height="24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
        </button>
    </div>

    <button type="button" class="sidebar-quick-search" onclick="window.openQuickSearch && window.openQuickSearch()" title="Búsqueda rápida y navegación (Ctrl+K)">
        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <span>Ir a / Buscar...</span>
        <kbd>Ctrl K</kbd>
    </button>
    
    <ul class="sidebar-menu">
        <?php if (has_permission([ROLE_COMERCIAL, ROLE_JEFE_COMERCIAL]) && !has_permission([ROLE_ADMIN])) { ?>
        <!-- Menú exclusivo para el Rol Comercial / Jefe Comercial -->
        <li class="menu-divider">Gestión Comercial</li>
        <li>
            <a href="comerciales.php" class="<?= ($current_page == 'comerciales.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
                Dashboard Comercial
            </a>
        </li>
        <li>
            <a href="buscador_global.php" class="<?= ($current_page == 'buscador_global.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27C15.41 12.59 16 11.11 16 9.5 16 5.91 13.09 3 9.5 3S3 5.91 3 9.5 5.91 16 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
                Buscador Global
            </a>
        </li>
        <li>
            <a href="comerciales_empresas.php" class="<?= in_array($current_page, ['comerciales_empresas.php', 'buscar_empresas.php', 'ficha_empresa.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
                Empresas
            </a>
        </li>
        <li>
            <a href="comerciales_trabajadores.php" class="<?= in_array($current_page, ['comerciales_trabajadores.php', 'buscar_alumnos.php', 'alumnos.php', 'ficha_alumno.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
                Trabajadores / Alumnos
            </a>
        </li>
        <li>
            <a href="comerciales_acciones.php" class="<?= ($current_page == 'comerciales_acciones.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-1 9H9V9h10v2zm-4 4H9v-2h6v2zm4-8H9V5h10v2z"/></svg>
                Acciones Formativas
            </a>
        </li>
        <li>
            <a href="comerciales_llamadas.php" class="<?= in_array($current_page, ['comerciales_llamadas.php', 'ficha_llamada.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M20 15.5c-1.25 0-2.45-.2-3.57-.57a1.02 1.02 0 00-1.02.24l-2.2 2.2a15.045 15.045 0 01-6.59-6.59l2.2-2.21a.96.96 0 00.25-1.01A11.36 11.36 0 018.5 4c0-.55-.45-1-1-1H4c-.55 0-1 .45-1 1 0 9.39 7.61 17 17 17 .55 0 1-.45 1-1v-3.5c0-.55-.45-1-1-1zM19 12h2a9 9 0 00-9-9v2c3.87 0 7 3.13 7 7zm-4 0h2c0-2.76-2.24-5-5-5v2c1.66 0 3 1.34 3 3z"/></svg>
                Llamadas
            </a>
        </li>
        <li>
            <a href="comerciales_contactos.php" class="<?= ($current_page == 'comerciales_contactos.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/></svg>
                Contactos
            </a>
        </li>

        <li class="menu-divider">Inscripciones y Altas</li>
        <li>
            <a href="alumnos.php?tab=nuevo" class="<?= ($current_page == 'alumnos.php' && ($_GET['tab'] ?? '') == 'nuevo') ? 'active' : '' ?>" style="color: #059669; font-weight: 700;">
                <svg viewBox="0 0 24 24" style="fill: #059669;"><path d="M15 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm-9-2V7H4v3H1v2h3v3h2v-3h3v-2H6zm9 4c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                Registrar Nuevo Alumno
            </a>
        </li>
        <li>
            <a href="inscripciones.php" class="<?= ($current_page == 'inscripciones.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M14.4 6L14 4H5v17h2v-7h5.6l.4 2h7V6h-5.6z"/></svg>
                Inscripciones
            </a>
        </li>
        <li>
            <a href="importar_empresas.php" class="<?= ($current_page == 'importar_empresas.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                Importar Empresas (CSV)
            </a>
        </li>

        <?php if (can_access_recursos_admin()) { ?>
        <li class="menu-divider">Repositorio</li>
        <li>
            <a href="recursos_admin.php" class="<?= $current_page == 'recursos_admin.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M20 6h-8l-2-2H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-1 10H5v-2h14v2zm0-4H5v-2h14v2z"/></svg>
                Recursos y Contenidos
            </a>
        </li>
        <?php } ?>

        <li class="menu-divider">Ayuda y Mi Cuenta</li>
        <li>
            <a href="manuales.php" class="<?= ($current_page == 'manuales.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M18 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zM6 4h5v8l-2.5-1.5L6 12V4z"/></svg>
                Manuales de Usuario
            </a>
        </li>
        <li>
            <a href="usuarios.php" class="<?= ($current_page == 'usuarios.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                Mi Perfil
            </a>
        </li>
        <li>
            <a href="mi_seguridad.php" class="<?= ($current_page == 'mi_seguridad.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
                Mi Seguridad y 2FA
            </a>
        </li>

        <?php } else { ?>

        <!-- Menú estándar (Administradores, Coordinadores, Tutores, etc.) -->
        <li class="menu-divider">Inicio</li>
        <li>
            <a href="home.php" class="<?= $current_page == 'home.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
                Inicio / Dashboard
            </a>
        </li>
        <li>
            <a href="buscador_global.php" class="<?= ($current_page == 'buscador_global.php') ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M15.5 14h-.79l-.28-.27C15.41 12.59 16 11.11 16 9.5 16 5.91 13.09 3 9.5 3S3 5.91 3 9.5 5.91 16 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
                Buscador Global
            </a>
        </li>

        <?php if (has_permission([ROLE_ADMIN])) { ?>
        <li class="menu-divider">Área Comercial</li>
        <li>
            <a href="comerciales.php" class="<?= in_array($current_page, ['comerciales.php', 'comerciales_empresas.php', 'comerciales_trabajadores.php', 'comerciales_acciones.php', 'comerciales_llamadas.php', 'comerciales_contactos.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
                Gestión Comercial
            </a>
        </li>
        <?php } ?>

        <?php if (has_permission([ROLE_ADMIN, ROLE_TUTOR, ROLE_COORD, ROLE_PRACTICAS])) { ?>
        <li class="menu-divider">Área Académica</li>
        <li>
            <a href="formacion.php" class="<?= $current_page == 'formacion.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 3L1 9l4 2.18v6L12 21l7-3.82v-6l2-1.09V17h2V9L12 3zm6.82 6L12 12.72 5.18 9 12 5.28 18.82 9zM17 15.99l-5 2.73-5-2.73v-3.72l5 2.73 5-2.73v3.72z"/></svg>
                Formación
            </a>
        </li>
        <li>
            <a href="acciones_formativas.php" class="<?= in_array($current_page, ['acciones_formativas.php', 'ficha_accion_formativa.php', 'editar_af.php', 'nueva_af.php', 'acciones_madre.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2h12c1.1 0 2-.9 2-2V8l-6-6zM6 20V4h7v5h5v11H6z"/></svg>
                Acciones Formativas
            </a>
        </li>
        <li>
            <a href="convocatorias.php" class="<?= $current_page == 'convocatorias.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 3h-4.18C14.4 1.84 13.3 1 12 1s-2.4.84-2.82 2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 0c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1zm2 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
                Convocatorias
            </a>
        </li>
        <li>
            <a href="inscripciones.php" class="<?= $current_page == 'inscripciones.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M14.4 6L14 4H5v17h2v-7h5.6l.4 2h7V6h-5.6z"/></svg>
                Inscripciones
            </a>
        </li>
        <li>
            <a href="importar_matriculas_rapido.php" class="<?= $current_page == 'importar_matriculas_rapido.php' ? 'active' : '' ?>" style="color: #006ce4; font-weight: 700;">
                <svg viewBox="0 0 24 24"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2" fill="currentColor"/></svg>
                Importación Rápida
            </a>
        </li>
        <li>
            <a href="tutorias.php" class="<?= $current_page == 'tutorias.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M21 6h-2v9H6v2c0 .55.45 1 1 1h11l4 4V7c0-.55-.45-1-1-1zm-4 6V3c0-.55-.45-1-1-1H3c-.55 0-1 .45-1 1v14l4-4h10c.55 0 1-.45 1-1z"/></svg>
                Tutorías
            </a>
        </li>
        <li>
            <a href="alumnos.php" class="<?= $current_page == 'alumnos.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M15 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm-9-2V7H4v3H1v2h3v3h2v-3h3v-2H6zm9 4c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                Alumnos
            </a>
        </li>
        <li>
            <a href="importar_alumnos.php" class="<?= $current_page == 'importar_alumnos.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                Importar Alumnos (CSV)
            </a>
        </li>
        <li>
            <a href="importar_empresas.php" class="<?= $current_page == 'importar_empresas.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                Importar Empresas (CSV)
            </a>
        </li>
        <li>
            <a href="cursos.php" class="<?= $current_page == 'cursos.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M21 3H3c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h18c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H3V5h18v14zM5 15h14v2H5zM5 11h9v2H5zm0-4h14v2H5z"/></svg>
                Cursos Moodle
            </a>
        </li>
        <li>
            <a href="informes.php" class="<?= in_array($current_page, ['informes.php', 'informe_diplomas.php', 'informe_ds15_ampliado.php', 'informe_ejecucion_plan.php', 'informe_grupos.php', 'informe_comunicaciones.php', 'informe_cambios_estado.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4z"/></svg>
                Informes SEPE/FUNDAE
            </a>
        </li>
        <li>
            <a href="conexion_inspectores.php" class="<?= in_array($current_page, ['conexion_inspectores.php', 'logs_inspector.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                Conexión de Inspectores
            </a>
        </li>
        <?php } ?>

        <?php if (has_permission([ROLE_ADMIN, ROLE_ADMINISTRATIVO])) { ?>
        <li class="menu-divider">Área Económica</li>
        <li>
            <a href="contabilidad.php" class="<?= $current_page == 'contabilidad.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-6 2h4v4h-4V5zm-2 4H7V5h4v4zm-4 2h4v4H7v-4zm6 0h4v4h-4v-4zm-6 6h4v4H7v-4zm6 0h4v4h-4v-4z"/></svg>
                Contabilidad
            </a>
        </li>
        <li>
            <a href="facturas.php" class="<?= $current_page == 'facturas.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
                Facturas
            </a>
        </li>
        <li>
            <a href="proveedores.php" class="<?= $current_page == 'proveedores.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M7 18h2V6H7v12zm4 4h2V6h-2v16zm-8-8h2V6H3v8zM15 6v16h2V6h-2zm4 16h2V6h-2v16zM1 2v2h22V2H1z"/></svg>
                Proveedores
            </a>
        </li>
        <?php } ?>

        <li class="menu-divider">Seguridad e ISO</li>
        <li>
            <a href="incidencias.php" class="<?= $current_page == 'incidencias.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 2L1 21h22L12 2zm1 14h-2v-2h2v2zm0-4h-2V8h2v4z"/></svg>
                Incidencias
            </a>
        </li>
        <li>
            <a href="seguridad.php" class="<?= $current_page == 'seguridad.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z"/></svg>
                Manual de Seguridad
            </a>
        </li>
        <li>
            <a href="manuales.php" class="<?= $current_page == 'manuales.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M18 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zM6 4h5v8l-2.5-1.5L6 12V4z"/></svg>
                Manuales de Usuario
            </a>
        </li>
        <li>
            <a href="usuarios.php" class="<?= $current_page == 'usuarios.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                <?= has_permission([ROLE_ADMIN]) ? 'Usuarios y Roles' : 'Mi Perfil' ?>
            </a>
        </li>
        <li>
            <a href="mi_seguridad.php" class="<?= $current_page == 'mi_seguridad.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
                Mi Seguridad y 2FA
            </a>
        </li>
        
        <?php if (has_permission([ROLE_ADMIN, ROLE_COORD])) { ?>
        <li class="menu-divider">Mantenimiento</li>
        <?php if (has_permission([ROLE_ADMIN])) { ?>
        <li>
            <a href="rendimiento_usuarios.php" class="<?= $current_page == 'rendimiento_usuarios.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M16 6l2.29 2.29-4.88 4.88-4-4L2 16.59 3.41 18l6-6 4 4 6.3-6.29L22 12V6z"/></svg>
                Rendimiento Usuarios
            </a>
        </li>
        <?php } ?>
        <?php if (can_access_recursos_admin()) { ?>
        <li>
            <a href="recursos_admin.php" class="<?= $current_page == 'recursos_admin.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M20 6h-8l-2-2H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-1 10H5v-2h14v2zm0-4H5v-2h14v2z"/></svg>
                Recursos y Contenidos
            </a>
        </li>
        <?php } ?>
        <li>
            <a href="centros.php" class="<?= $current_page == 'centros.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 2L2 22h20L12 2zm0 3.8L18.2 18H5.8L12 5.8z"/></svg>
                Sedes y Centros
            </a>
        </li>
        <li>
            <a href="auditoria.php" class="<?= $current_page == 'auditoria.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
                Auditoría ISO
            </a>
        </li>
        <li>
            <a href="centro_rescate.php" class="<?= in_array($current_page, ['centro_rescate.php', 'recuperar_foros_moodle.php', 'reparar_alumno_moodle.php']) ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 14.5c-2.49 0-4.5-2.01-4.5-4.5S9.51 7.5 12 7.5s4.5 2.01 4.5 4.5-2.01 4.5-4.5 4.5zm0-7C10.62 9.5 9.5 10.62 9.5 12s1.12 2.5 2.5 2.5 2.5-1.12 2.5-2.5S13.38 9.5 12 9.5zm-6.36 1.5H3.1c.24-2.16 1.24-4.09 2.75-5.48l1.8 1.8C6.63 8.33 5.91 9.6 5.64 11zm12.72 0c-.27-1.4-.99-2.67-2.01-3.68l1.8-1.8c1.51 1.39 2.51 3.32 2.75 5.48h-2.54zM5.64 13c.27 1.4.99 2.67 2.01 3.68l-1.8 1.8c-1.51-1.39-2.51-3.32-2.75-5.48h2.54zm12.72 0h2.54c-.24 2.16-1.24 4.09-2.75 5.48l-1.8-1.8c1.02-1.01 1.74-2.28 2.01-3.68z"/></svg>
                Centro de Rescate
            </a>
        </li>
        <li>
            <a href="papelera.php" class="<?= $current_page == 'papelera.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;margin-right:12px;opacity:0.7;"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                Papelera de Reciclaje
            </a>
        </li>
        <li>
            <a href="configuracion.php" class="<?= $current_page == 'configuracion.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M19.14,12.94c0.04-0.3,0.06-0.61,0.06-0.94c0-0.32-0.02-0.64-0.06-0.94l2.03-1.58c0.18-0.14,0.23-0.41,0.12-0.61 l-1.92-3.32c-0.12-0.22-0.37-0.29-0.59-0.22l-2.39,0.96c-0.5-0.38-1.03-0.7-1.62-0.94L14.4,2.81c-0.04-0.24-0.24-0.41-0.48-0.41 h-3.84c-0.24,0-0.43,0.17-0.47,0.41L9.25,5.35C8.66,5.59,8.12,5.92,7.63,6.29L5.24,5.33c-0.22-0.08-0.47,0-0.59,0.22L2.73,8.87 C2.62,9.08,2.66,9.34,2.86,9.48l2.03,1.58C4.84,11.36,4.8,11.69,4.8,12s0.02,0.64,0.06,0.94l-2.03,1.58 c-0.18,0.14-0.23,0.41-0.12,0.61l1.92,3.32c0.12,0.22,0.37,0.29,0.59,0.22l2.39-0.96c0.5,0.38,1.03,0.7,1.62,0.94l0.36,2.54 c0.05,0.24,0.24,0.41,0.48,0.41h3.84c0.24,0,0.43-0.17,0.47-0.41l0.36-2.54c0.59-0.24,1.13-0.56,1.62-0.94l2.39,0.96 c0.22,0.08,0.47,0,0.59-0.22l1.92-3.32c0.12-0.22,0.07-0.49-0.12-0.61L19.14,12.94z M12,15.6c-1.98,0-3.6-1.62-3.6-3.6 s1.62-3.6,3.6-3.6s3.6,1.62,3.6,3.6S13.98,15.6,12,15.6z"/></svg>
                Configuración
            </a>
        </li>
        <?php } elseif (can_access_recursos_admin()) { ?>
        <li class="menu-divider">Repositorio</li>
        <li>
            <a href="recursos_admin.php" class="<?= $current_page == 'recursos_admin.php' ? 'active' : '' ?>">
                <svg viewBox="0 0 24 24"><path d="M20 6h-8l-2-2H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-1 10H5v-2h14v2zm0-4H5v-2h14v2z"/></svg>
                Recursos y Contenidos
            </a>
        </li>
        <?php } ?>
        <?php } ?>
    </ul>
    
    <div class="sidebar-footer">


        <div class="user-info">
            <div class="avatar">
                <?= substr($_SESSION['nombre_completo'], 0, 1) ?>
            </div>
            <div class="user-details">
                <div class="user-name" title="<?= htmlspecialchars($_SESSION['nombre_completo']) ?>">
                    <?= htmlspecialchars($_SESSION['nombre_completo']) ?>
                </div>
                <div class="user-role"><?= htmlspecialchars($_SESSION['rol_nombre']) ?></div>
            </div>
        </div>
        <a href="logout.php" class="btn-logout">
            <svg viewBox="0 0 24 24" width="16" height="16"><path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/></svg>
            Cerrar Sesión
        </a>
    </div>

    <!-- Tirador para redimensionar -->
    <div class="sidebar-resizer" id="sidebarResizer"></div>
</aside>

<!-- Botón Flotante de Selector de Tema (Accesible en cualquier dispositivo) -->
<button id="floatingThemeToggleBtn" class="floating-theme-btn" aria-label="Cambiar tema">
    <svg id="floatThemeSun" class="theme-icon" style="display: none;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
    <svg id="floatThemeMoon" class="theme-icon" style="display: none;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
</button>

<!-- Overlay for Mobile Sidebar -->
<div id="mobile-overlay" class="mobile-overlay" onclick="toggleSidebar()"></div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    // Wrap all tables in .table-responsive to enable horizontal scrolling on mobile
    document.querySelectorAll("table").forEach(function(table) {
        if (!table.parentElement.classList.contains("table-responsive") && 
            !table.closest(".table-responsive") &&
            !table.closest(".table-scroll-container") &&
            !table.classList.contains("no-responsive")) {
            const wrapper = document.createElement('div');
            wrapper.className = 'table-responsive';
            table.parentNode.insertBefore(wrapper, table);
            wrapper.appendChild(table);
        }
    });
});

function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('mobile-overlay');
    sidebar.classList.toggle('active');
    if (overlay) {
        overlay.classList.toggle('active');
    }
}

// Lógica de redimensionamiento
(function() {
    const resizer = document.getElementById('sidebarResizer');
    const sidebar = document.getElementById('sidebar');
    let isResizing = false;

    if (!resizer) return;

    resizer.addEventListener('mousedown', (e) => {
        if (window.innerWidth <= 1024) return; // No redimensionar en móvil/tablet
        
        isResizing = true;
        document.body.classList.add('is-resizing');
        document.addEventListener('mousemove', handleMouseMove);
        document.addEventListener('mouseup', stopResizing);
    });

    function handleMouseMove(e) {
        if (!isResizing || window.innerWidth <= 1024) return;
        
        let newWidth = e.clientX;
        
        // Límites
        if (newWidth < 200) newWidth = 200;
        if (newWidth > 600) newWidth = 600;
        
        document.documentElement.style.setProperty('--sidebar-width', newWidth + 'px');
    }

    function stopResizing() {
        if (!isResizing) return;
        isResizing = false;
        document.body.classList.remove('is-resizing');
        document.removeEventListener('mousemove', handleMouseMove);
        document.removeEventListener('mouseup', stopResizing);
        
        // Guardar preferencia
        const finalWidth = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--sidebar-width'));
        localStorage.setItem('sidebarWidth', finalWidth);
    }
})();

// Lógica de cambio de tema (Botón Flotante)
(function() {
    const btn = document.getElementById('floatingThemeToggleBtn');
    const sunIcon = document.getElementById('floatThemeSun');
    const moonIcon = document.getElementById('floatThemeMoon');

    if (!btn) return;

    function updateToggleUI(theme) {
        if (theme === 'dark') {
            sunIcon.style.display = 'block';
            moonIcon.style.display = 'none';
        } else {
            sunIcon.style.display = 'none';
            moonIcon.style.display = 'block';
        }
    }

    // Inicializar interfaz según el tema cargado en el HTML
    const currentTheme = document.documentElement.classList.contains('dark-theme') ? 'dark' : 'light';
    updateToggleUI(currentTheme);

    btn.addEventListener('click', () => {
        const isDark = document.documentElement.classList.toggle('dark-theme');
        const theme = isDark ? 'dark' : 'light';
        localStorage.setItem('theme', theme);
        updateToggleUI(theme);
    });
})();

// Protección CSRF global transparente (ISO/IEC 27001:2022 - A.8.28)
(function() {
    const csrfToken = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
    if (!csrfToken) return;

    function injectIntoForm(form) {
        if (!form || !form.method || form.method.toUpperCase() !== 'POST') return;
        if (!form.querySelector('input[name="csrf_token"]')) {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'csrf_token';
            inp.value = csrfToken;
            form.appendChild(inp);
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('form').forEach(injectIntoForm);
    });
    document.addEventListener('submit', function(e) {
        injectIntoForm(e.target);
    }, true);

    if (window.fetch) {
        const origFetch = window.fetch;
        window.fetch = function(input, init) {
            init = init || {};
            const method = (init.method || 'GET').toUpperCase();
            if (['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
                const urlStr = typeof input === 'string' ? input : (input && input.url ? input.url : '');
                const isSameOrigin = !/^https?:\/\//i.test(urlStr) || urlStr.startsWith(window.location.origin);
                if (isSameOrigin) {
                    if (init.headers instanceof Headers) {
                        if (!init.headers.has('X-CSRF-Token')) init.headers.set('X-CSRF-Token', csrfToken);
                    } else {
                        init.headers = Object.assign({}, init.headers || {});
                        if (!init.headers['X-CSRF-Token'] && !init.headers['x-csrf-token']) {
                            init.headers['X-CSRF-Token'] = csrfToken;
                        }
                    }
                }
            }
            return origFetch.call(this, input, init);
        };
    }
})();
</script>
