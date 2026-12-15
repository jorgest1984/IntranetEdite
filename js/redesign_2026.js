/* js/redesign_2026.js (v2) — Dynamic Topbar, 3D Tilt, Spotlight, Reveal Motion & Ripple */
(function() {
    // Diseño 2026 siempre activo para todos los usuarios
    document.documentElement.classList.add('ui-v2');
    try { localStorage.removeItem('efp_ui_mode'); } catch (e) {}

    function injectTopbar() {
        const main = document.querySelector('.main-content');
        if (!main || document.getElementById('efp-v2-topbar')) return;

        // Detectar título actual de la página
        const h1 = main.querySelector('h1');
        const pageLabel = (h1 && h1.textContent.trim())
            ? h1.textContent.trim().slice(0, 48)
            : (document.title.split('|')[0].split('-')[0].trim() || 'Intranet Grupo EFP');

        const now = new Date();
        const fechaStr = now.toLocaleDateString('es-ES', {
            weekday: 'short', day: 'numeric', month: 'short'
        });
        const fechaFmt = fechaStr.charAt(0).toUpperCase() + fechaStr.slice(1);

        const bar = document.createElement('div');
        bar.id = 'efp-v2-topbar';
        bar.innerHTML = `
            <div class="v2-tb-left">
                <span class="v2-tb-crumb">
                    <span class="v2-tb-dot"></span>
                    <span></span>
                </span>
                <span class="v2-tb-date"></span>
            </div>
            <div class="v2-tb-right">
                <button type="button" class="v2-tb-pill v2-tb-search" id="v2TopSearchBtn" title="Búsqueda rápida (Ctrl+K)">
                    <span>🔍</span><span>Buscar...</span><kbd style="font-size:0.68rem;opacity:0.7;margin-left:4px;">Ctrl K</kbd>
                </button>
                <a href="home.php" class="v2-tb-pill">🏠 Inicio</a>
                <a href="alumnos.php" class="v2-tb-pill">👥 Alumnos</a>
                <a href="grupos.php" class="v2-tb-pill">📚 Grupos</a>
            </div>
        `;
        bar.querySelector('.v2-tb-crumb span:last-child').textContent = pageLabel;
        const dateEl = bar.querySelector('.v2-tb-date');

        function updateLiveClock() {
            const d = new Date();
            const fStr = d.toLocaleDateString('es-ES', {
                weekday: 'short', day: 'numeric', month: 'short'
            });
            const fFmt = fStr.charAt(0).toUpperCase() + fStr.slice(1);
            const hFmt = d.toLocaleTimeString('es-ES', {
                hour: '2-digit', minute: '2-digit', second: '2-digit'
            });
            dateEl.innerHTML = `${fFmt} <span style="margin:0 5px;opacity:0.45;">·</span> <span style="font-variant-numeric:tabular-nums;font-weight:700;color:var(--v2-ink);">${hFmt}</span>`;
        }
        updateLiveClock();
        setInterval(updateLiveClock, 1000);

        main.insertBefore(bar, main.firstChild);

        const searchBtn = document.getElementById('v2TopSearchBtn');
        if (searchBtn) {
            searchBtn.addEventListener('click', function() {
                if (typeof window.openQuickSearch === 'function') {
                    window.openQuickSearch();
                } else {
                    window.location.href = 'buscador_global.php';
                }
            });
        }
    }

    function initInteractiveTiltAndSpotlight() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        // 3D Tilt suave en tiles
        document.querySelectorAll('.tile').forEach(tile => {
            tile.addEventListener('mousemove', function(e) {
                if (!document.documentElement.classList.contains('ui-v2')) return;
                const rect = tile.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                const rx = ((y / rect.height) - 0.5) * -7;
                const ry = ((x / rect.width) - 0.5) * 7;
                tile.style.setProperty('--mx', x + 'px');
                tile.style.setProperty('--my', y + 'px');
                tile.style.transform = `perspective(700px) rotateX(${rx.toFixed(2)}deg) rotateY(${ry.toFixed(2)}deg) translateY(-5px) scale(1.015)`;
            });
            tile.addEventListener('mouseleave', function() {
                tile.style.transform = '';
            });
        });

        // Ripple táctil en botones principales
        document.addEventListener('click', function(e) {
            if (!document.documentElement.classList.contains('ui-v2')) return;
            const btn = e.target.closest('.btn-primary, .btn-save, .btn-buscar, .btn-search-submit');
            if (!btn) return;
            const rect = btn.getBoundingClientRect();
            const size = Math.max(rect.width, rect.height);
            const ripple = document.createElement('span');
            ripple.className = 'v2-ripple';
            ripple.style.width = ripple.style.height = size + 'px';
            ripple.style.left = (e.clientX - rect.left - size / 2) + 'px';
            ripple.style.top = (e.clientY - rect.top - size / 2) + 'px';
            btn.appendChild(ripple);
            setTimeout(() => ripple.remove(), 580);
        });
    }

    function initStaggeredReveal() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const targets = document.querySelectorAll('.kpi-card, .stat-card, .panel-card, .widget, .filter-card, .table-wrap, .form-card');
        if (!targets.length || typeof IntersectionObserver === 'undefined') return;

        const io = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('v2-visible');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.05 });

        targets.forEach((el, idx) => {
            el.classList.add('v2-reveal');
            el.style.transitionDelay = Math.min(idx * 40, 260) + 'ms';
            io.observe(el);
        });
    }

    function initKpiCountUp() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.querySelectorAll('.kpi-value, .stat-value').forEach(el => {
            if (el.children.length > 0) return; // Evitar nodos con sub-spans
            const raw = el.textContent.trim();
            if (!/^\d[\d.]*$/.test(raw)) return;
            const target = parseInt(raw.replace(/\./g, ''), 10);
            if (isNaN(target) || target <= 0 || target > 999999) return;
            const useDot = raw.includes('.');
            const dur = 480;
            const start = performance.now();
            function tick(now) {
                const p = Math.min(1, (now - start) / dur);
                const eased = 1 - Math.pow(1 - p, 3);
                const val = Math.round(target * eased);
                el.textContent = useDot ? val.toLocaleString('es-ES') : String(val);
                if (p < 1) requestAnimationFrame(tick);
            }
            requestAnimationFrame(tick);
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        // Topbar dinámico + micro-interacciones
        injectTopbar();
        initInteractiveTiltAndSpotlight();
        initStaggeredReveal();
        initKpiCountUp();
    });
})();
