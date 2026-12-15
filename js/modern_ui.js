/* js/modern_ui.js - 2026 Micro-interactions, Route Bar, Spotlight & Ctrl+K Palette */
(function () {
    'use strict';

    // 1. Top slim navigation progress bar
    const bar = document.createElement('div');
    bar.id = 'efp-route-bar';
    document.body.appendChild(bar);

    function startBar() {
        bar.classList.remove('done');
        bar.classList.add('loading');
    }

    document.addEventListener('click', function (e) {
        const a = e.target.closest('a[href]');
        if (!a) return;
        const href = a.getAttribute('href') || '';
        if (
            href.startsWith('#') ||
            href.startsWith('javascript:') ||
            href.startsWith('mailto:') ||
            href.startsWith('tel:') ||
            a.target === '_blank' ||
            e.metaKey || e.ctrlKey || e.shiftKey || e.altKey
        ) {
            return;
        }
        startBar();
    });

    window.addEventListener('pageshow', function () {
        bar.classList.remove('loading');
        bar.classList.add('done');
    });

    document.addEventListener('DOMContentLoaded', function () {
        // 2. Snappy stagger index for tiles, stat cards & widgets (capped for speed)
        const staggerGroups = ['.tiles-grid .tile', '.stats-grid .stat-card', '.dashboard-widgets .widget'];
        staggerGroups.forEach(function (sel) {
            const items = document.querySelectorAll(sel);
            items.forEach(function (el, idx) {
                el.style.setProperty('--efp-stagger', Math.min(idx, 10));
                el.classList.add('efp-animate-in');
            });
        });

        // 3. Tactile radial spotlight hover on tiles & stat cards
        const spotlightTargets = document.querySelectorAll('.tile, .stat-card');
        spotlightTargets.forEach(function (card) {
            card.addEventListener('mousemove', function (e) {
                const rect = card.getBoundingClientRect();
                const x = ((e.clientX - rect.left) / rect.width) * 100;
                const y = ((e.clientY - rect.top) / rect.height) * 100;
                card.style.setProperty('--mx', x.toFixed(1) + '%');
                card.style.setProperty('--my', y.toFixed(1) + '%');
            });
        });

        // 4. Ctrl+K / Cmd+K Quick Command Palette (auto-populated from user's permitted sidebar links)
        const sidebarLinks = Array.from(document.querySelectorAll('.sidebar-menu a[href]')).map(function (a) {
            return {
                title: a.textContent.trim().replace(/\s+/g, ' '),
                href: a.getAttribute('href'),
                iconHtml: a.querySelector('svg') ? a.querySelector('svg').outerHTML : ''
            };
        });

        if (sidebarLinks.length === 0) return;

        const overlay = document.createElement('div');
        overlay.id = 'efp-cmd-overlay';
        overlay.className = 'efp-cmd-overlay';
        overlay.innerHTML =
            '<div class="efp-cmd-modal" role="dialog" aria-modal="true" aria-label="Búsqueda rápida">' +
                '<div class="efp-cmd-input-row">' +
                    '<svg class="efp-cmd-search-ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>' +
                    '<input type="text" id="efpCmdInput" class="efp-cmd-input" placeholder="Ir a una sección o buscar alumno, teléfono, DNI, empresa..." autocomplete="off">' +
                    '<kbd class="efp-cmd-kbd">ESC</kbd>' +
                '</div>' +
                '<div id="efpCmdList" class="efp-cmd-list"></div>' +
                '<div class="efp-cmd-footer">' +
                    '<span><kbd>↑</kbd><kbd>↓</kbd> navegar</span>' +
                    '<span><kbd>↵</kbd> abrir</span>' +
                    '<span><kbd>Ctrl</kbd>+<kbd>K</kbd> abrir/cerrar</span>' +
                '</div>' +
            '</div>';
        document.body.appendChild(overlay);

        const cmdInput = document.getElementById('efpCmdInput');
        const cmdList = document.getElementById('efpCmdList');
        let activeIdx = 0;
        let currentItems = [];

        function escapeHtml(s) {
            return String(s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function renderCmdList(query) {
            const q = (query || '').trim().toLowerCase();
            const matches = sidebarLinks.filter(function (item) {
                return !q || item.title.toLowerCase().indexOf(q) !== -1;
            }).slice(0, 8);

            currentItems = [];
            let html = '';

            if (q.length >= 2) {
                const searchUrl = 'buscador_global.php?term=' + encodeURIComponent(query.trim());
                currentItems.push({ href: searchUrl });
                html +=
                    '<a href="' + searchUrl + '" class="efp-cmd-item efp-cmd-global" data-idx="0">' +
                        '<span class="efp-cmd-ico"><svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0016 9.5 6.5 6.5 0 109.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg></span>' +
                        '<span class="efp-cmd-label">Buscar <strong>"' + escapeHtml(query.trim()) + '"</strong> en Buscador Global</span>' +
                        '<span class="efp-cmd-tag">Global</span>' +
                    '</a>';
            }

            matches.forEach(function (item) {
                const idx = currentItems.length;
                currentItems.push(item);
                html +=
                    '<a href="' + escapeHtml(item.href) + '" class="efp-cmd-item" data-idx="' + idx + '">' +
                        '<span class="efp-cmd-ico">' + item.iconHtml + '</span>' +
                        '<span class="efp-cmd-label">' + escapeHtml(item.title) + '</span>' +
                        '<span class="efp-cmd-tag">Sección</span>' +
                    '</a>';
            });

            if (!html) {
                html = '<div class="efp-cmd-empty">Sin coincidencias. Pulsa Enter para buscar en Buscador Global.</div>';
            }

            cmdList.innerHTML = html;
            activeIdx = 0;
            highlightActive();
        }

        function highlightActive() {
            const nodes = cmdList.querySelectorAll('.efp-cmd-item');
            nodes.forEach(function (el, idx) {
                el.classList.toggle('is-selected', idx === activeIdx);
                if (idx === activeIdx) el.scrollIntoView({ block: 'nearest' });
            });
        }

        function openCmd() {
            overlay.classList.add('open');
            cmdInput.value = '';
            renderCmdList('');
            setTimeout(function () { cmdInput.focus(); }, 30);
        }

        function closeCmd() {
            overlay.classList.remove('open');
        }

        window.openQuickSearch = openCmd;

        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) closeCmd();
        });

        cmdInput.addEventListener('input', function () {
            renderCmdList(cmdInput.value);
        });

        cmdInput.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeCmd();
            } else if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (currentItems.length > 0) {
                    activeIdx = (activeIdx + 1) % currentItems.length;
                    highlightActive();
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (currentItems.length > 0) {
                    activeIdx = (activeIdx - 1 + currentItems.length) % currentItems.length;
                    highlightActive();
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (currentItems[activeIdx]) {
                    startBar();
                    window.location.href = currentItems[activeIdx].href;
                } else if (cmdInput.value.trim().length > 0) {
                    startBar();
                    window.location.href = 'buscador_global.php?term=' + encodeURIComponent(cmdInput.value.trim());
                }
            }
        });

        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                if (overlay.classList.contains('open')) closeCmd();
                else openCmd();
            } else if (e.key === 'Escape') {
                if (overlay.classList.contains('open')) closeCmd();
                const sb = document.getElementById('sidebar');
                const ov = document.getElementById('mobile-overlay');
                if (sb && sb.classList.contains('active')) {
                    sb.classList.remove('active');
                    if (ov) ov.classList.remove('active');
                }
            }
        });

        // Auto-close mobile drawer when tapping a navigation link
        document.querySelectorAll('.sidebar-menu a[href]').forEach(function (link) {
            link.addEventListener('click', function () {
                if (window.innerWidth <= 1024) {
                    const sb = document.getElementById('sidebar');
                    const ov = document.getElementById('mobile-overlay');
                    if (sb) sb.classList.remove('active');
                    if (ov) ov.classList.remove('active');
                }
            });
        });
    });
})();
