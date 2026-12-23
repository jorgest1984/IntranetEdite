/* js/redesign_2026.js (v3) — Topbar Command Bar, Progress Bar, Spotlight/Tilt, Toasts, Click-to-Copy & Back-to-Top */
(function() {
    document.documentElement.classList.add('ui-v2');
    try { localStorage.removeItem('efp_ui_mode'); } catch (e) {}

    // 1. Toast Notification System (global window.efpToast)
    function ensureToastContainer() {
        let c = document.getElementById('efp-v2-toast-container');
        if (!c) {
            c = document.createElement('div');
            c.id = 'efp-v2-toast-container';
            c.setAttribute('aria-live', 'polite');
            document.body.appendChild(c);
        }
        return c;
    }

    window.efpToast = function(message, type = 'info', duration = 2600) {
        if (!message) return;
        const container = ensureToastContainer();
        const toast = document.createElement('div');
        toast.className = `efp-v2-toast toast-${type}`;
        const iconSvg = type === 'success'
            ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>'
            : (type === 'warning'
                ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
                : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>');
        toast.innerHTML = `<span style="display:inline-flex;flex-shrink:0;">${iconSvg}</span><span></span>`;
        toast.querySelector('span:last-child').textContent = String(message);
        container.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('is-shown'));
        setTimeout(() => {
            toast.classList.remove('is-shown');
            setTimeout(() => toast.remove(), 280);
        }, duration);
    };

    // 2. Topbar Command Bar (SVG icons, Back button on detail views, Live clock, 1-click Theme Toggle)
    function injectTopbar() {
        const main = document.querySelector('.main-content');
        if (!main || document.getElementById('efp-v2-topbar')) return;

        const h1 = main.querySelector('h1');
        const pageLabel = (h1 && h1.textContent.trim())
            ? h1.textContent.trim().slice(0, 52)
            : (document.title.split('|')[0].split('-')[0].trim() || 'Intranet Grupo EFP');

        const path = (window.location.pathname || '').toLowerCase();
        const isDetailPage = /(ficha_|informe_|programar_|editar_|nuevo_|gestion_|ver_|datos_)/.test(path);
        const isDark = document.documentElement.classList.contains('dark-theme');

        const bar = document.createElement('div');
        bar.id = 'efp-v2-topbar';
        bar.innerHTML = `
            <div class="v2-tb-left">
                ${isDetailPage ? `<button type="button" class="v2-tb-back" id="v2TopBackBtn" title="Volver atrás (Alt+←)" aria-label="Volver atrás">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><polyline points="12 19 5 12 12 5"/></svg>
                </button>` : ''}
                <span class="v2-tb-crumb">
                    <span class="v2-tb-dot"></span>
                    <span></span>
                </span>
                <span class="v2-tb-date"></span>
            </div>
            <div class="v2-tb-right">
                <button type="button" class="v2-tb-pill v2-tb-search" id="v2TopSearchBtn" title="Búsqueda rápida (Ctrl+K)">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <span>Buscar...</span>
                    <kbd style="font-size:0.68rem;opacity:0.7;margin-left:4px;">Ctrl K</kbd>
                </button>
                <a href="home.php" class="v2-tb-pill" title="Panel de Inicio">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                    <span>Inicio</span>
                </a>
                <a href="alumnos.php" class="v2-tb-pill" title="Gestión de Alumnos">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>Alumnos</span>
                </a>
                <a href="grupos.php" class="v2-tb-pill" title="Gestión de Grupos">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                    <span>Grupos</span>
                </a>
                <button type="button" class="v2-tb-pill" id="v2TopThemeBtn" title="Cambiar tema claro / oscuro" aria-label="Cambiar tema">
                    <span id="v2TopThemeIcon">${isDark ? getSunIcon() : getMoonIcon()}</span>
                </button>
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

        const backBtn = document.getElementById('v2TopBackBtn');
        if (backBtn) {
            backBtn.addEventListener('click', function() {
                if (window.history.length > 1) {
                    window.history.back();
                } else {
                    window.location.href = 'home.php';
                }
            });
        }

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

        const themeBtn = document.getElementById('v2TopThemeBtn');
        if (themeBtn) {
            themeBtn.addEventListener('click', function() {
                const nowDark = document.documentElement.classList.toggle('dark-theme');
                try { localStorage.setItem('theme', nowDark ? 'dark' : 'light'); } catch (e) {}
                const iconSpan = document.getElementById('v2TopThemeIcon');
                if (iconSpan) iconSpan.innerHTML = nowDark ? getSunIcon() : getMoonIcon();
                window.efpToast(nowDark ? 'Modo oscuro activado' : 'Modo claro activado', 'info', 1800);
            });
        }
    }

    function getSunIcon() {
        return '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>';
    }

    function getMoonIcon() {
        return '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
    }

    // 3. Scroll Progress Bar + Topbar Elevation + Floating Back-to-Top
    function initScrollEnhancements() {
        const progress = document.createElement('div');
        progress.id = 'efp-v2-progress';
        document.body.appendChild(progress);

        const btt = document.createElement('button');
        btt.id = 'efp-v2-btt';
        btt.type = 'button';
        btt.title = 'Volver arriba';
        btt.setAttribute('aria-label', 'Volver arriba');
        btt.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>';
        document.body.appendChild(btt);

        const main = document.querySelector('.main-content');
        const getScrollContainer = () => {
            if (main && main.scrollHeight > main.clientHeight + 20 && getComputedStyle(main).overflowY === 'auto') {
                return main;
            }
            return window;
        };

        btt.addEventListener('click', function() {
            const sc = getScrollContainer();
            if (sc === window) {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            } else {
                sc.scrollTo({ top: 0, behavior: 'smooth' });
            }
        });

        let ticking = false;
        function onScroll() {
            if (ticking) return;
            ticking = true;
            requestAnimationFrame(() => {
                const sc = getScrollContainer();
                let scrollTop = 0;
                let maxScroll = 0;
                if (sc === window) {
                    scrollTop = window.scrollY || document.documentElement.scrollTop || 0;
                    maxScroll = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
                } else {
                    scrollTop = sc.scrollTop;
                    maxScroll = Math.max(0, sc.scrollHeight - sc.clientHeight);
                }

                const topbar = document.getElementById('efp-v2-topbar');
                if (topbar) {
                    topbar.classList.toggle('is-scrolled', scrollTop > 18);
                }

                if (maxScroll > 120 && scrollTop > 10) {
                    const pct = Math.min(100, (scrollTop / maxScroll) * 100);
                    progress.style.width = pct.toFixed(1) + '%';
                    progress.classList.add('is-active');
                } else {
                    progress.classList.remove('is-active');
                    progress.style.width = '0%';
                }

                btt.classList.toggle('is-visible', scrollTop > 320);
                ticking = false;
            });
        }

        window.addEventListener('scroll', onScroll, { passive: true });
        if (main) main.addEventListener('scroll', onScroll, { passive: true });

        // Instant navigation feedback bar on internal link clicks
        document.addEventListener('click', function(e) {
            const link = e.target.closest('a[href]');
            if (!link || link.target === '_blank' || e.ctrlKey || e.metaKey || e.shiftKey) return;
            const href = link.getAttribute('href') || '';
            if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) return;
            progress.classList.add('is-active');
            progress.style.width = '68%';
        });
    }

    // 4. Interactive 3D Tilt, Cursor Spotlight & Tactile Button Ripple
    function initInteractiveTiltAndSpotlight() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        // 3D Tilt + spotlight en tiles
        document.querySelectorAll('.tile').forEach(tile => {
            tile.addEventListener('mousemove', function(e) {
                if (!document.documentElement.classList.contains('ui-v2')) return;
                const rect = tile.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                const rx = ((y / rect.height) - 0.5) * -6.5;
                const ry = ((x / rect.width) - 0.5) * 6.5;
                tile.style.setProperty('--mx', x + 'px');
                tile.style.setProperty('--my', y + 'px');
                tile.style.transform = `perspective(750px) rotateX(${rx.toFixed(2)}deg) rotateY(${ry.toFixed(2)}deg) translateY(-5px) scale(1.015)`;
            });
            tile.addEventListener('mouseleave', function() {
                tile.style.transform = '';
            });
        });

        // Subtle spotlight en KPI / stat cards
        document.querySelectorAll('.kpi-card, .stat-card, .stat-card-seguimiento').forEach(card => {
            card.addEventListener('mousemove', function(e) {
                const rect = card.getBoundingClientRect();
                card.style.setProperty('--mx', (e.clientX - rect.left) + 'px');
                card.style.setProperty('--my', (e.clientY - rect.top) + 'px');
            });
        });

        // Ripple táctil en botones principales
        document.addEventListener('click', function(e) {
            if (!document.documentElement.classList.contains('ui-v2')) return;
            const btn = e.target.closest('.btn-primary, .btn-save, .btn-buscar, .btn-search-submit, .btn-pdf-ip');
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

    // 5. Click-to-Copy on IP codes & [data-copy] elements
    function initClickToCopy() {
        document.querySelectorAll('.ip-code, [data-copy]').forEach(el => {
            const text = (el.getAttribute('data-copy') || el.textContent || '').trim();
            if (!text || text === 'Sin IP' || text === '---') return;
            el.classList.add('v2-copyable');
            if (!el.title) el.title = 'Haz clic para copiar';
        });

        document.addEventListener('click', function(e) {
            const target = e.target.closest('.v2-copyable');
            if (!target || target.closest('a')) return;
            const text = (target.getAttribute('data-copy') || target.textContent || '').trim();
            if (!text) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    window.efpToast(`Copiado: ${text}`, 'success', 2000);
                }).catch(() => {});
            }
        });
    }

    // 6. Staggered Reveal Motion
    function initStaggeredReveal() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const targets = document.querySelectorAll('.kpi-card, .stat-card, .stat-card-seguimiento, .panel-card, .widget, .filter-card, .table-wrap, .form-card, .ip-control-card');
        if (!targets.length || typeof IntersectionObserver === 'undefined') return;

        const io = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('v2-visible');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.04 });

        targets.forEach((el, idx) => {
            el.classList.add('v2-reveal');
            el.style.transitionDelay = Math.min(idx * 35, 220) + 'ms';
            io.observe(el);
        });
    }

    // 7. KPI Count-Up Animation
    function initKpiCountUp() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.querySelectorAll('.kpi-value, .stat-value, .stat-card-value').forEach(el => {
            if (el.children.length > 0) return;
            const raw = el.textContent.trim();
            const isPercent = /^\d+%$/.test(raw);
            if (!isPercent && !/^\d[\d.]*$/.test(raw)) return;
            const target = parseInt(raw.replace(/[^\d]/g, ''), 10);
            if (isNaN(target) || target <= 0 || target > 999999) return;
            const useDot = raw.includes('.');
            const dur = 480;
            const start = performance.now();
            function tick(now) {
                const p = Math.min(1, (now - start) / dur);
                const eased = 1 - Math.pow(1 - p, 3);
                const val = Math.round(target * eased);
                el.textContent = (useDot ? val.toLocaleString('es-ES') : String(val)) + (isPercent ? '%' : '');
                if (p < 1) requestAnimationFrame(tick);
            }
            requestAnimationFrame(tick);
        });
    }

    // 8. Auto-Toast for URL status params & Submit Loading Feedback
    function initFeedbackHelpers() {
        const params = new URLSearchParams(window.location.search);
        if (params.has('success') || params.get('msg') === 'saved') {
            window.efpToast('Cambios guardados correctamente', 'success', 3200);
        } else if (params.has('sync_success')) {
            window.efpToast('Sincronización con Moodle completada', 'success', 3400);
        } else if (params.has('import_success')) {
            window.efpToast('Importación completada con éxito', 'success', 3400);
        }

        // Prevent accidental double submit on POST forms without disabling button (preserves button name/value in POST)
        document.addEventListener('submit', function(e) {
            const form = e.target;
            if (!form || form.target === '_blank') return;
            const method = (form.method || 'get').toLowerCase();
            if (method !== 'post') return;
            const btn = e.submitter || form.querySelector('button[type="submit"]');
            if (!btn || btn.disabled || btn.dataset.noSpinner || btn.dataset.v2Submitting) return;
            btn.dataset.v2Submitting = '1';
            setTimeout(() => {
                if (e.defaultPrevented) {
                    delete btn.dataset.v2Submitting;
                    return;
                }
                btn.style.pointerEvents = 'none';
                btn.style.opacity = '0.72';
                const spin = document.createElement('span');
                spin.className = 'v2-btn-spinner';
                btn.insertBefore(spin, btn.firstChild);
            }, 20);
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        injectTopbar();
        initScrollEnhancements();
        initInteractiveTiltAndSpotlight();
        initClickToCopy();
        initStaggeredReveal();
        initKpiCountUp();
        initFeedbackHelpers();
    });
})();
