(() => {
    'use strict';

    const apiBase = () => (window.CFG_GLPI?.root_doc || '') + '/plugins/prtg';

    const STATUS_META = {
        down: { label: 'Fallo', short: 'Fallo', icon: 'ti-alert-octagon' },
        partial: { label: 'Fallo parcial', short: 'Parcial', icon: 'ti-alert-circle' },
        warning: { label: 'Advertencia', short: 'Aviso', icon: 'ti-alert-triangle' },
        unusual: { label: 'Inusual', short: 'Inusual', icon: 'ti-activity-heartbeat' },
        ack: { label: 'Confirmado', short: 'Ack', icon: 'ti-circle-check' },
        paused: { label: 'Pausado', short: 'Pausa', icon: 'ti-player-pause' },
        unknown: { label: 'Desconocido', short: 'Desc.', icon: 'ti-help-circle' },
        up: { label: 'OK', short: 'OK', icon: 'ti-check' },
    };
    const BADGE_ORDER = ['down', 'partial', 'warning', 'unusual', 'ack', 'up', 'paused', 'unknown'];
    const ALERT_KINDS = new Set(['down', 'partial', 'warning', 'unusual', 'ack']);
    const ACK_STATUSES = new Set([5, 13, 14]);
    const AUTO_ACK_STATUSES = new Set([5, 14]);
    const KIND_LABELS = { root: 'Raíz', probe: 'Sonda', group: 'Grupo', device: 'Dispositivo' };
    const STATUS_TO_RULE = { 5: 'down', 14: 'partial', 13: 'ack', 4: 'warning', 10: 'unusual' };

    const compareText = (a, b) => a.localeCompare(b, document.documentElement.lang || undefined, {
        sensitivity: 'base',
        numeric: true,
    });

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    async function requestJson(path, init) {
        const res = await fetch(apiBase() + path, init);
        const type = res.headers.get('Content-Type') || '';
        if (!type.includes('application/json')) {
            throw new Error('GLPI no devolvió una respuesta JSON válida. Comprueba la sesión o los permisos.');
        }
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.error || `Error HTTP ${res.status}`);
        }
        return data;
    }

    function showToast(htmlContent, variant = 'success') {
        document.querySelectorAll('.prtg-toast').forEach((n) => n.remove());
        const toast = el('div', `alert alert-${variant} alert-dismissible prtg-toast`);
        toast.setAttribute('role', 'status');
        const body = el('div');
        body.innerHTML = htmlContent;
        const close = el('button', 'btn-close');
        close.type = 'button';
        close.setAttribute('aria-label', 'Cerrar');
        close.addEventListener('click', () => toast.remove());
        toast.append(body, close);
        document.body.append(toast);
        window.setTimeout(() => toast.remove(), 7000);
    }

    function escapeHtml(text) {
        return String(text ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    // -------------------------------------------------------------------------
    // Configuration page: live connection test console
    // -------------------------------------------------------------------------
    const configRoot = document.getElementById('prtg-config');
    if (configRoot) {
        const form = configRoot.querySelector('[data-prtg-config-form]');
        const testBtn = configRoot.querySelector('[data-prtg-test]');
        const consoleEl = configRoot.querySelector('[data-prtg-console]');

        if (form && testBtn && consoleEl) {
            const renderLog = (entries) => {
                consoleEl.innerHTML = '';
                const tags = { ok: '[OK]', warn: '[AVISO]', error: '[ERROR]', info: '[INFO]' };
                for (const entry of entries) {
                    const line = el('div', `prtg-console-line prtg-console-${entry.level || 'info'}`);
                    line.append(
                        el('span', 'prtg-console-tag', tags[entry.level] || '[INFO]'),
                        el('span', 'prtg-console-text', entry.text || ''),
                    );
                    if (entry.ms !== null && entry.ms !== undefined) {
                        line.append(el('span', 'prtg-console-ms', `${entry.ms} ms`));
                    }
                    consoleEl.append(line);
                }
                consoleEl.scrollTop = consoleEl.scrollHeight;
            };

            testBtn.addEventListener('click', async () => {
                const origHtml = testBtn.innerHTML;
                testBtn.disabled = true;
                testBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Probando…';
                consoleEl.hidden = false;
                renderLog([{ level: 'info', text: 'Iniciando pruebas de conexión y lectura con PRTG…', ms: null }]);
                try {
                    const fd = new FormData(form);
                    const data = await requestJson('/config/test', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            url: fd.get('url') || '',
                            api_key: fd.get('api_key') || '',
                            verify_ssl: form.querySelector('[name="verify_ssl"]')?.checked || false,
                            timeout: Number(fd.get('timeout') || 15),
                        }),
                    });
                    renderLog(data.log || []);
                } catch (err) {
                    renderLog([{ level: 'error', text: err.message, ms: null }]);
                } finally {
                    testBtn.disabled = false;
                    testBtn.innerHTML = origHtml;
                }
            });
        }
    }

    // -------------------------------------------------------------------------
    // Monitor page
    // -------------------------------------------------------------------------
    const monitor = document.getElementById('prtg-monitor');
    if (!monitor || monitor.dataset.configured !== '1') {
        return;
    }

    const cfg = {
        refresh: Math.max(15, Number(monitor.dataset.refresh || 60)),
        defaultCategory: Number(monitor.dataset.defaultCategory || 0),
        prtgUrl: monitor.dataset.prtgUrl || '',
        ticketUrl: monitor.dataset.ticketUrl || '/front/ticket.form.php',
        userName: monitor.dataset.userName || '',
        canTicket: monitor.dataset.canTicket === '1',
        canAck: monitor.dataset.canAck === '1',
        canCategory: monitor.dataset.canCategory === '1',
        categories: JSON.parse(monitor.dataset.categories || '{}'),
        ackDurations: JSON.parse(monitor.dataset.ackDurations || '{}'),
        rules: JSON.parse(monitor.dataset.rules || '{}'),
    };

    const sortedCategories = Object.entries(cfg.categories)
        .map(([id, name]) => ({ id: Number(id), name: String(name) }))
        .sort((a, b) => compareText(a.name, b.name));

    let storedDetailOpen = true;
    try {
        storedDetailOpen = localStorage.getItem('prtg:detailOpen') !== '0';
    } catch {
        // Storage is optional.
    }

    const state = {
        tree: null,
        expanded: new Set(),
        initializedExpand: false,
        detailOpen: storedDetailOpen,
        selectedId: null,
        selectedHistory: [],
        selectedPath: [],
        filter: 'all',
        statusFilter: null,
        search: '',
        sensorFilter: 'all',
        countdown: cfg.refresh,
        loading: false,
        sensorDetails: new Map(),
        ackContext: null,
        ticketContext: null,
    };

    const dom = {
        meta: monitor.querySelector('[data-prtg-meta]'),
        summary: monitor.querySelector('[data-prtg-summary]'),
        error: monitor.querySelector('[data-prtg-error]'),
        refreshBtn: monitor.querySelector('[data-prtg-refresh]'),
        autoRefresh: monitor.querySelector('[data-prtg-autorefresh]'),
        countdown: monitor.querySelector('[data-prtg-countdown]'),
        search: monitor.querySelector('[data-prtg-search]'),
        filters: monitor.querySelectorAll('[data-prtg-filter]'),
        expandAlerts: monitor.querySelector('[data-prtg-expand-alerts]'),
        expandAll: monitor.querySelector('[data-prtg-expand-all]'),
        collapseAll: monitor.querySelector('[data-prtg-collapse-all]'),
        layout: monitor.querySelector('[data-prtg-layout]'),
        toggleDetail: monitor.querySelector('[data-prtg-toggle-detail]'),
        loading: monitor.querySelector('[data-prtg-loading]'),
        table: monitor.querySelector('[data-prtg-tree-table]'),
        tbody: monitor.querySelector('[data-prtg-tree-body]'),
        detailEmpty: monitor.querySelector('[data-prtg-detail-empty]'),
        detailContent: monitor.querySelector('[data-prtg-detail-content]'),
        ackDialog: monitor.querySelector('[data-prtg-ack-dialog]'),
        ackForm: monitor.querySelector('[data-prtg-ack-form]'),
        ackSummary: monitor.querySelector('[data-prtg-ack-summary]'),
        ackError: monitor.querySelector('[data-prtg-ack-error]'),
        ackSubmit: monitor.querySelector('[data-prtg-ack-submit]'),
        ticketDialog: monitor.querySelector('[data-prtg-ticket-dialog]'),
        ticketForm: monitor.querySelector('[data-prtg-ticket-form]'),
        ticketExisting: monitor.querySelector('[data-prtg-ticket-existing]'),
        ticketModeWrap: monitor.querySelector('[data-prtg-ticket-mode-wrap]'),
        ticketFollowupOption: monitor.querySelector('[data-prtg-mode-followup-option]'),
        ticketExistingSelect: monitor.querySelector('[data-prtg-existing-select]'),
        ticketLinkFields: monitor.querySelector('[data-prtg-ticket-link-fields]'),
        ticketLinkId: monitor.querySelector('#prtg-ticket-link-id'),
        ticketLinkFollowup: monitor.querySelector('[data-prtg-link-followup]'),
        ticketCreateFields: monitor.querySelector('[data-prtg-ticket-create-fields]'),
        ticketSensors: monitor.querySelector('[data-prtg-ticket-sensors]'),
        ticketCategory: monitor.querySelector('#prtg-ticket-category'),
        ticketUrgency: monitor.querySelector('#prtg-ticket-urgency'),
        ticketName: monitor.querySelector('#prtg-ticket-name'),
        ticketNotes: monitor.querySelector('#prtg-ticket-notes'),
        ticketNotesWrap: monitor.querySelector('#prtg-ticket-notes')?.closest('.mb-3'),
        ticketAckWrap: monitor.querySelector('[data-prtg-ticket-ack-wrap]'),
        ticketError: monitor.querySelector('[data-prtg-ticket-error]'),
        ticketSubmit: monitor.querySelector('[data-prtg-ticket-submit]'),
    };

    function objectUrl(kind, id) {
        if (!cfg.prtgUrl) return '';
        const page = kind === 'sensor' ? 'sensor.htm'
            : kind === 'device' ? 'device.htm'
            : kind === 'probe' ? 'probenode.htm'
            : 'group.htm';
        return `${cfg.prtgUrl}/${page}?id=${id}`;
    }

    function ticketHref(id) {
        const sep = cfg.ticketUrl.includes('?') ? '&' : '?';
        return `${cfg.ticketUrl}${sep}id=${id}`;
    }

    function hasAlerts(counts) {
        return (counts.down || 0) + (counts.partial || 0) + (counts.warning || 0)
            + (counts.unusual || 0) + (counts.ack || 0) > 0;
    }

    function statusPill(kind, countOrText, title) {
        const meta = STATUS_META[kind] || STATUS_META.unknown;
        const pill = el('span', `prtg-pill prtg-kind-${kind}`);
        pill.title = title || meta.label;
        const icon = el('i', `ti ${meta.icon}`);
        icon.setAttribute('aria-hidden', 'true');
        pill.append(icon, document.createTextNode(String(countOrText)));
        return pill;
    }

    function renderCounts(counts, includeZero = false) {
        const wrap = el('div', 'prtg-badges');
        for (const kind of BADGE_ORDER) {
            const n = Number(counts[kind] || 0);
            if (n > 0 || includeZero) {
                const meta = STATUS_META[kind];
                wrap.append(statusPill(kind, n, `${n} × ${meta.label}`));
            }
        }
        return wrap;
    }

    function syncFilterButtons() {
        dom.filters.forEach((b) => {
            const val = b.dataset.prtgFilter || 'all';
            b.classList.toggle('active', !state.statusFilter && state.filter === val);
        });
    }

    function renderSummary() {
        dom.summary.innerHTML = '';
        dom.summary.classList.toggle('has-filter', Boolean(state.statusFilter));
        if (!state.tree) return;
        const totals = state.tree.totals || {};
        for (const kind of ['down', 'partial', 'warning', 'unusual', 'ack', 'up', 'paused']) {
            const n = Number(totals[kind] || 0);
            if (n > 0 || kind === 'down' || kind === 'warning' || kind === 'up') {
                const meta = STATUS_META[kind];
                const active = state.statusFilter === kind;
                const btn = el('button', `prtg-pill prtg-pill-filter prtg-kind-${kind}${active ? ' is-active' : ''}`);
                btn.type = 'button';
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                btn.title = active
                    ? `Quitar filtro «${meta.label}»`
                    : `Filtrar por estado «${meta.label}» (${n} sensores)`;
                const icon = el('i', `ti ${meta.icon}`);
                icon.setAttribute('aria-hidden', 'true');
                btn.append(icon, document.createTextNode(`${n} ${meta.short}`));
                btn.addEventListener('click', () => {
                    state.statusFilter = state.statusFilter === kind ? null : kind;
                    if (state.statusFilter) {
                        state.filter = 'all';
                    }
                    syncFilterButtons();
                    renderSummary();
                    renderTree();
                });
                dom.summary.append(btn);
            }
        }
    }

    function getNode(id) {
        return state.tree?.nodes?.[id] || null;
    }

    function computePath(id) {
        const path = [];
        let cur = getNode(id)?.parent;
        let guard = 0;
        while (cur !== null && cur !== undefined && getNode(cur) && guard++ < 50) {
            path.unshift(getNode(cur).name);
            cur = getNode(cur).parent;
        }
        return path;
    }

    function inheritedCategory(id) {
        let cur = getNode(id)?.parent;
        let guard = 0;
        while (cur !== null && cur !== undefined && getNode(cur) && guard++ < 50) {
            const cat = Number(getNode(cur).category || 0);
            if (cat > 0) {
                return { id: cat, source: getNode(cur).name };
            }
            cur = getNode(cur).parent;
        }
        if (cfg.defaultCategory > 0) {
            return { id: cfg.defaultCategory, source: 'configuración general' };
        }
        return { id: 0, source: '' };
    }

    function initDefaultExpansion() {
        state.expanded.clear();
        const root = getNode(state.tree.root);
        if (!root) return;
        state.expanded.add(root.id);
        for (const childId of root.children || []) {
            const child = getNode(childId);
            if (child && (child.kind === 'probe' || hasAlerts(child.counts))) {
                state.expanded.add(child.id);
            }
        }
        expandAlertBranches();
    }

    function expandAlertBranches() {
        if (!state.tree) return;
        const walk = (id) => {
            const node = getNode(id);
            if (!node) return false;
            if (node.kind === 'device') {
                const severe = (node.counts.down || 0) + (node.counts.partial || 0)
                    + (node.counts.warning || 0) + (node.counts.ack || 0) > 0;
                if (severe) {
                    state.expanded.add(id);
                }
                return severe;
            }
            let found = false;
            for (const childId of node.children || []) {
                if (walk(childId)) found = true;
            }
            if (found) state.expanded.add(id);
            return found;
        };
        walk(state.tree.root);
    }

    function computeVisibility() {
        const visible = new Set();
        const forceExpand = new Set();
        const q = state.search.trim().toLowerCase();

        const matchesSensor = (s) => {
            if (state.statusFilter && s.kind !== state.statusFilter) return false;
            if (!state.statusFilter && state.filter === 'alerts' && !ALERT_KINDS.has(s.kind)) return false;
            if (!q) return true;
            return (s.name || '').toLowerCase().includes(q)
                || (s.message || '').toLowerCase().includes(q)
                || (s.type || '').toLowerCase().includes(q);
        };

        const walk = (id) => {
            const node = getNode(id);
            if (!node) return false;

            const selfTextMatch = !q
                || (node.name || '').toLowerCase().includes(q)
                || (node.host || '').toLowerCase().includes(q)
                || (node.tags || '').toLowerCase().includes(q)
                || (node.location || '').toLowerCase().includes(q);

            if (node.kind === 'device') {
                if (state.statusFilter) {
                    if (!((node.counts[state.statusFilter] || 0) > 0)) return false;
                } else {
                    if (state.filter === 'alerts' && !hasAlerts(node.counts)) return false;
                    if (state.filter === 'tickets' && !(node.open_tickets_count > 0)) return false;
                }
                const sensorMatch = (node.sensors || []).some(matchesSensor);
                if (selfTextMatch || (q && sensorMatch)) {
                    visible.add(id);
                    if ((q && sensorMatch && !selfTextMatch) || (state.statusFilter && state.statusFilter !== 'up')) {
                        forceExpand.add(id);
                    }
                    return true;
                }
                return false;
            }

            let childVisible = false;
            for (const childId of node.children || []) {
                if (walk(childId)) childVisible = true;
            }

            if (childVisible) {
                visible.add(id);
                if (q || state.filter !== 'all' || state.statusFilter) forceExpand.add(id);
                return true;
            }
            if (q && selfTextMatch && state.filter === 'all' && !state.statusFilter) {
                visible.add(id);
                return true;
            }
            return false;
        };

        walk(state.tree.root);
        return { visible, forceExpand, query: q };
    }

    function renderTree() {
        if (!state.tree) return;
        dom.loading.classList.add('d-none');
        dom.table.classList.remove('d-none');
        dom.tbody.innerHTML = '';

        const { visible, forceExpand, query } = computeVisibility();
        const frag = document.createDocumentFragment();
        let rowCount = 0;

        const renderNode = (id, depth) => {
            if (!visible.has(id)) return;
            const node = getNode(id);
            if (!node) return;
            rowCount++;

            const isDevice = node.kind === 'device';
            const hasChildren = isDevice
                ? (node.sensors || []).length > 0
                : (node.children || []).some((cid) => visible.has(cid));
            const isExpanded = hasChildren && (state.expanded.has(id) || forceExpand.has(id));

            const tr = el('tr');
            if (isDevice) {
                tr.className = 'prtg-row-device';
                if ((node.counts.down || 0) + (node.counts.partial || 0) > 0) tr.classList.add('prtg-has-down');
                else if ((node.counts.warning || 0) + (node.counts.ack || 0) > 0) tr.classList.add('prtg-has-warn');
            } else {
                const depthClass = depth <= 2 ? `prtg-depth-${depth}` : 'prtg-depth-deep';
                tr.className = `prtg-row-group ${depthClass}`;
            }
            if (state.selectedId === id) tr.classList.add('is-selected');

            // Col 1: Node name & toggle
            const tdName = el('td');
            const cell = el('div', 'prtg-node-cell');
            cell.style.setProperty('--prtg-depth', String(depth));

            if (hasChildren) {
                const toggle = el('button', 'prtg-toggle-btn');
                toggle.type = 'button';
                toggle.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                toggle.setAttribute('aria-label', isExpanded ? `Contraer ${node.name}` : `Desplegar ${node.name}`);
                toggle.innerHTML = `<i class="ti ${isExpanded ? 'ti-chevron-down' : 'ti-chevron-right'}" aria-hidden="true"></i>`;
                toggle.addEventListener('click', (e) => {
                    e.stopPropagation();
                    if (state.expanded.has(id)) state.expanded.delete(id);
                    else state.expanded.add(id);
                    renderTree();
                });
                cell.append(toggle);
            } else {
                cell.append(el('span', 'prtg-toggle-spacer'));
            }

            const selectBtn = el('button', 'prtg-node-select');
            selectBtn.type = 'button';
            const iconClass = node.kind === 'root' ? 'ti-world'
                : node.kind === 'probe' ? 'ti-broadcast'
                : node.kind === 'group' ? 'ti-folder'
                : 'ti-server';
            const icon = el('i', `ti ${iconClass} prtg-node-icon`);
            icon.setAttribute('aria-hidden', 'true');
            selectBtn.append(icon, el('span', 'prtg-node-name', node.name));
            if (isDevice && node.host) {
                selectBtn.append(el('span', 'prtg-node-host', node.host));
            }
            selectBtn.addEventListener('click', () => selectNode(id));
            cell.append(selectBtn);
            tdName.append(cell);

            // Col 2: Sensor counts
            const tdStatus = el('td');
            tdStatus.append(renderCounts(node.counts));

            // Col 3: Open tickets
            const tdTickets = el('td');
            const openList = Array.isArray(node.tickets) ? node.tickets : [];
            if (openList.length > 0) {
                tdTickets.append(renderTicketPills(openList, isDevice ? 6 : 4));
            }

            // Col 4: Quick actions
            const tdActions = el('td', 'prtg-col-actions text-end');
            const actGroup = el('div', 'prtg-actions');

            if (isDevice) {
                const ackable = (node.sensors || []).filter((s) => ACK_STATUSES.has(s.status));
                if (cfg.canAck && ackable.length > 0) {
                    const isAcked = ackable.some((s) => s.status === 13);
                    const ackBtn = el('button', `btn ${isAcked ? 'btn-outline-danger' : 'btn-outline-secondary'} prtg-action-btn`);
                    ackBtn.type = 'button';
                    ackBtn.title = isAcked
                        ? 'Fallo confirmado en PRTG (pulsar para modificar)'
                        : `Confirmar ${ackable.length} alarma(s) en PRTG (Acknowledge)`;
                    ackBtn.setAttribute('aria-label', ackBtn.title);
                    ackBtn.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i>';
                    ackBtn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        openAckDialog(node, ackable);
                    });
                    actGroup.append(ackBtn);
                }
                if (cfg.canTicket) {
                    const hasOpen = openList.length > 0;
                    const cls = hasOpen ? 'btn btn-outline-warning prtg-action-btn' : 'btn btn-outline-secondary prtg-action-btn';
                    const ticketBtn = el('button', cls);
                    ticketBtn.type = 'button';
                    ticketBtn.title = hasOpen
                        ? `Gestionar / añadir seguimiento (${openList.length} abierta)`
                        : 'Crear incidencia en GLPI';
                    ticketBtn.setAttribute('aria-label', ticketBtn.title);
                    ticketBtn.innerHTML = '<i class="ti ti-ticket" aria-hidden="true"></i>';
                    ticketBtn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        openTicketDialog(node, null);
                    });
                    actGroup.append(ticketBtn);
                }
            }

            const ext = el('a', 'btn btn-outline-secondary prtg-action-btn');
            ext.href = objectUrl(node.kind, id);
            ext.target = '_blank';
            ext.rel = 'noopener noreferrer';
            ext.title = 'Abrir en PRTG';
            ext.setAttribute('aria-label', `Abrir ${node.name} en PRTG`);
            ext.innerHTML = '<i class="ti ti-external-link" aria-hidden="true"></i>';
            actGroup.append(ext);
            tdActions.append(actGroup);

            tr.append(tdName, tdStatus, tdTickets, tdActions);
            frag.append(tr);

            if (!isExpanded) return;

            if (isDevice) {
                const sensors = [...(node.sensors || [])].sort((a, b) => {
                    const rank = (k) => ({ down: 0, partial: 1, warning: 2, unusual: 3, ack: 4, unknown: 5, up: 6, paused: 7 }[k] ?? 8);
                    return rank(a.kind) - rank(b.kind) || compareText(a.name, b.name);
                });
                for (const sensor of sensors) {
                    if (state.statusFilter && sensor.kind !== state.statusFilter) continue;
                    if (!state.statusFilter && state.filter === 'alerts' && !ALERT_KINDS.has(sensor.kind)) continue;
                    if (query
                        && !(node.name || '').toLowerCase().includes(query)
                        && !(node.host || '').toLowerCase().includes(query)
                        && !(sensor.name || '').toLowerCase().includes(query)
                        && !(sensor.message || '').toLowerCase().includes(query)) {
                        continue;
                    }
                    frag.append(renderSensorRow(node, sensor, depth + 1));
                }
            } else {
                for (const childId of node.children || []) {
                    renderNode(childId, depth + 1);
                }
            }
        };

        renderNode(state.tree.root, 0);

        if (rowCount === 0) {
            const tr = el('tr');
            const td = el('td', 'text-center text-secondary py-4', 'No hay nodos que coincidan con el filtro actual.');
            td.colSpan = 4;
            tr.append(td);
            frag.append(tr);
        }

        dom.tbody.append(frag);
    }

    function renderTicketPills(tickets, maxVisible = 4) {
        const wrap = el('div', 'prtg-badges');
        const visible = tickets.slice(0, maxVisible);
        for (const t of visible) {
            const link = el('a', 'prtg-ticket-pill');
            link.href = ticketHref(t.id);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.title = `Incidencia abierta: #${t.id} — ${t.name} (Estado: ${t.status_label})`;
            link.innerHTML = `<i class="ti ti-ticket" aria-hidden="true"></i>#${t.id}`;
            wrap.append(link);
        }
        if (tickets.length > maxVisible) {
            const rest = tickets.slice(maxVisible);
            const more = el('span', 'prtg-ticket-pill', `+${rest.length}`);
            more.title = rest.map((t) => `#${t.id} — ${t.name} (${t.status_label})`).join('\n');
            wrap.append(more);
        }
        return wrap;
    }

    function renderSensorRow(device, sensor, depth) {
        const tr = el('tr', 'prtg-row-sensor');

        const tdName = el('td');
        const cell = el('div', 'prtg-node-cell');
        cell.style.setProperty('--prtg-depth', String(depth));
        cell.append(el('span', 'prtg-toggle-spacer'));

        const btn = el('button', 'prtg-node-select');
        btn.type = 'button';
        btn.append(statusPill(sensor.kind, sensor.label, sensor.label), el('span', 'prtg-node-name', sensor.name));
        btn.addEventListener('click', () => selectNode(device.id, sensor.id));
        cell.append(btn);
        tdName.append(cell);

        const tdMsg = el('td');
        const infoText = [
            sensor.downtime ? `Caído ${sensor.downtime}` : '',
            sensor.lastvalue,
            sensor.message && sensor.message !== 'OK' ? sensor.message : '',
        ].filter(Boolean).join(' · ');
        const msgEl = el('div', 'prtg-sensor-msg', infoText || 'OK');
        msgEl.title = infoText || sensor.label;
        tdMsg.append(msgEl);

        const sensorTickets = Array.isArray(sensor.tickets) ? sensor.tickets : [];
        const tdTickets = el('td');
        if (sensorTickets.length > 0) {
            tdTickets.append(renderTicketPills(sensorTickets, 4));
        }

        const tdAct = el('td', 'prtg-col-actions text-end');
        const grp = el('div', 'prtg-actions');
        if (cfg.canAck && ACK_STATUSES.has(sensor.status)) {
            const isAcked = sensor.status === 13;
            const ackBtn = el('button', `btn ${isAcked ? 'btn-outline-danger' : 'btn-outline-secondary'} prtg-action-btn`);
            ackBtn.type = 'button';
            ackBtn.title = isAcked ? 'Fallo confirmado en PRTG (pulsar para modificar)' : 'Confirmar alarma (Acknowledge)';
            ackBtn.setAttribute('aria-label', ackBtn.title);
            ackBtn.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i>';
            ackBtn.addEventListener('click', () => openAckDialog(device, [sensor]));
            grp.append(ackBtn);
        }
        if (cfg.canTicket) {
            const hasOpen = sensorTickets.length > 0;
            const cls = hasOpen ? 'btn btn-outline-warning prtg-action-btn' : 'btn btn-outline-secondary prtg-action-btn';
            const tBtn = el('button', cls);
            tBtn.type = 'button';
            tBtn.title = hasOpen
                ? `Gestionar / añadir seguimiento (${sensorTickets.length} abierta)`
                : 'Crear incidencia para este sensor';
            tBtn.setAttribute('aria-label', tBtn.title);
            tBtn.innerHTML = '<i class="ti ti-ticket" aria-hidden="true"></i>';
            tBtn.addEventListener('click', () => openTicketDialog(device, sensor.id));
            grp.append(tBtn);
        }
        const ext = el('a', 'btn btn-outline-secondary prtg-action-btn');
        ext.href = objectUrl('sensor', sensor.id);
        ext.target = '_blank';
        ext.rel = 'noopener noreferrer';
        ext.title = 'Abrir sensor en PRTG';
        ext.setAttribute('aria-label', ext.title);
        ext.innerHTML = '<i class="ti ti-external-link" aria-hidden="true"></i>';
        grp.append(ext);
        tdAct.append(grp);

        tr.append(tdName, tdMsg, tdTickets, tdAct);
        return tr;
    }

    function setDetailOpen(open) {
        state.detailOpen = Boolean(open);
        try {
            localStorage.setItem('prtg:detailOpen', state.detailOpen ? '1' : '0');
        } catch {
            // Storage is optional.
        }
        dom.layout?.classList.toggle('prtg-detail-hidden', !state.detailOpen);
        if (dom.toggleDetail) {
            dom.toggleDetail.setAttribute('aria-expanded', state.detailOpen ? 'true' : 'false');
            dom.toggleDetail.title = state.detailOpen ? 'Ocultar panel lateral' : 'Mostrar panel lateral';
            dom.toggleDetail.classList.toggle('active', state.detailOpen);
            dom.toggleDetail.innerHTML = state.detailOpen
                ? '<i class="ti ti-layout-sidebar-right-collapse me-1" aria-hidden="true"></i><span>Ocultar panel</span>'
                : '<i class="ti ti-layout-sidebar-right-expand me-1" aria-hidden="true"></i><span>Mostrar panel</span>';
        }
    }

    async function selectNode(id, highlightSensorId = null, preserveUi = false) {
        state.selectedId = id;
        state.selectedPath = computePath(id);
        if (!preserveUi && !state.detailOpen) {
            setDetailOpen(true);
        }
        if (!preserveUi) {
            state.selectedHistory = [];
            state.sensorFilter = 'all';
            renderTree();
            renderDetail(true, highlightSensorId);
        } else {
            renderDetail(false, highlightSensorId);
        }

        try {
            const data = await requestJson(`/api/node/${id}`);
            if (state.selectedId !== id) return;
            state.selectedPath = data.path || state.selectedPath;
            state.selectedHistory = data.history || [];
            renderDetail(false, highlightSensorId);
        } catch (err) {
            if (state.selectedId === id) {
                renderDetail(false, highlightSensorId, err.message);
            }
        }
    }

    function renderDetail(loadingHistory = false, highlightSensorId = null, historyError = '') {
        const node = getNode(state.selectedId);
        if (!node) {
            dom.detailEmpty.classList.remove('d-none');
            dom.detailContent.classList.add('d-none');
            return;
        }
        dom.detailEmpty.classList.add('d-none');
        dom.detailContent.classList.remove('d-none');
        dom.detailContent.innerHTML = '';

        const isDevice = node.kind === 'device';
        const openTickets = Array.isArray(node.tickets) ? node.tickets : [];
        const ackableSensors = isDevice ? (node.sensors || []).filter((s) => ACK_STATUSES.has(s.status)) : [];

        // Header
        const header = el('div', 'card-header d-flex flex-column align-items-stretch gap-2');
        const topRow = el('div', 'd-flex align-items-start justify-content-between gap-2');
        const titleWrap = el('div', 'min-w-0');
        const kindBadge = el('span', 'badge bg-secondary-lt me-2', KIND_LABELS[node.kind] || node.kind);
        const h2 = el('h2', 'h3 mb-0 d-inline align-middle', node.name);
        titleWrap.append(kindBadge, h2);
        if (state.selectedPath.length > 0) {
            titleWrap.append(el('div', 'small text-secondary mt-1', state.selectedPath.join(' › ')));
        }

        const headerRight = el('div', 'd-flex align-items-center gap-1 flex-shrink-0');
        const prtgLink = el('a', 'btn btn-sm btn-outline-secondary');
        prtgLink.href = objectUrl(node.kind, node.id);
        prtgLink.target = '_blank';
        prtgLink.rel = 'noopener noreferrer';
        prtgLink.innerHTML = '<i class="ti ti-external-link me-1" aria-hidden="true"></i>PRTG';
        const hideBtn = el('button', 'btn btn-sm btn-ghost-secondary btn-icon');
        hideBtn.type = 'button';
        hideBtn.title = 'Ocultar panel lateral';
        hideBtn.setAttribute('aria-label', 'Ocultar panel lateral');
        hideBtn.innerHTML = '<i class="ti ti-x" aria-hidden="true"></i>';
        hideBtn.addEventListener('click', () => setDetailOpen(false));
        headerRight.append(prtgLink, hideBtn);
        topRow.append(titleWrap, headerRight);
        header.append(topRow);

        if (isDevice && (cfg.canTicket || (cfg.canAck && ackableSensors.length > 0))) {
            const actionRow = el('div', 'd-flex flex-wrap gap-2');
            if (cfg.canTicket) {
                const btn = el('button', 'btn btn-sm btn-primary');
                btn.type = 'button';
                btn.innerHTML = '<i class="ti ti-ticket me-1" aria-hidden="true"></i>Crear incidencia';
                btn.addEventListener('click', () => openTicketDialog(node, null));
                actionRow.append(btn);
            }
            if (cfg.canAck && ackableSensors.length > 0) {
                const btn = el('button', 'btn btn-sm btn-outline-danger');
                btn.type = 'button';
                btn.innerHTML = `<i class="ti ti-check me-1" aria-hidden="true"></i>Confirmar alarmas (${ackableSensors.length})`;
                btn.addEventListener('click', () => openAckDialog(node, ackableSensors));
                actionRow.append(btn);
            }
            header.append(actionRow);
        }

        const body = el('div', 'card-body d-flex flex-column gap-3');

        // Open tickets alert banner (both devices and parent groups)
        if (openTickets.length > 0) {
            const alertBox = el('div', 'alert alert-warning mb-0 py-2 px-3');
            const heading = el('div', 'fw-semibold mb-1');
            const scope = isDevice ? 'Este nodo ya tiene' : 'Esta rama tiene';
            heading.innerHTML = `<i class="ti ti-alert-circle me-1" aria-hidden="true"></i>${scope} ${openTickets.length} incidencia${openTickets.length > 1 ? 's' : ''} abierta${openTickets.length > 1 ? 's' : ''}`;
            alertBox.append(heading);
            for (const t of openTickets) {
                const row = el('div', 'small d-flex align-items-center justify-content-between gap-2 mt-1');
                const a = el('a', 'fw-medium text-break', `#${t.id} — ${t.name}`);
                a.href = ticketHref(t.id);
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
                const st = el('span', 'badge bg-warning-lt flex-shrink-0', `Estado: ${t.status_label}`);
                row.append(a, st);
                alertBox.append(row);
            }
            body.append(alertBox);
        }

        // Overview metadata
        const overview = el('section');
        overview.append(el('h3', 'h4 mb-2', 'Resumen del nodo'));
        overview.append(renderCounts(node.counts));

        const grid = el('div', 'prtg-meta-grid mt-2');
        const addMeta = (label, value, mono = false) => {
            if (value === undefined || value === null || value === '') return;
            const item = el('div');
            item.append(el('div', 'prtg-meta-label', label));
            const val = el('div', mono ? 'font-monospace small' : 'small', value);
            item.append(val);
            grid.append(item);
        };
        addMeta('ID en PRTG', `#${node.id}`, true);
        if (isDevice) {
            addMeta('Host / IP', node.host || '—', true);
            addMeta('Sonda', node.probe || '—');
            addMeta('Prioridad', '★'.repeat(node.priority || 3) + '☆'.repeat(5 - (node.priority || 3)));
            if (node.location) addMeta('Ubicación', node.location);
            if (node.tags) addMeta('Etiquetas', node.tags);
            if (node.message && node.message !== 'OK') addMeta('Mensaje', node.message);
            if (node.comments) addMeta('Comentarios', node.comments);
        } else {
            addMeta('Elementos directos', String((node.children || []).length));
            addMeta('Total de sensores', String(node.counts.total || 0));
            if (node.open_tickets_count > 0) {
                addMeta('Incidencias abiertas en la rama', String(node.open_tickets_count));
            }
        }
        overview.append(grid);
        body.append(overview);

        // ITIL Category association
        const catSec = el('section');
        const catHead = el('div', 'd-flex align-items-center justify-content-between mb-1');
        catHead.append(el('h3', 'h4 mb-0', 'Categoría ITIL por defecto'));
        const catFeedback = el('span', 'small text-secondary');
        catHead.append(catFeedback);
        catSec.append(catHead);

        const inherited = inheritedCategory(node.id);
        const catSelect = el('select', 'form-select form-select-sm');
        catSelect.setAttribute('aria-label', 'Categoría ITIL por defecto del nodo');
        catSelect.disabled = !cfg.canCategory;

        const inheritOpt = document.createElement('option');
        inheritOpt.value = '0';
        inheritOpt.textContent = inherited.id > 0
            ? `Heredar (${cfg.categories[inherited.id] || '#' + inherited.id} — desde ${inherited.source})`
            : 'Heredar (sin categoría)';
        catSelect.append(inheritOpt);
        for (const cat of sortedCategories) {
            const opt = document.createElement('option');
            opt.value = String(cat.id);
            opt.textContent = cat.name;
            catSelect.append(opt);
        }
        catSelect.value = String(node.category || 0);
        catSelect.addEventListener('change', async () => {
            const newId = Number(catSelect.value);
            catSelect.disabled = true;
            catFeedback.textContent = 'Guardando…';
            catFeedback.className = 'small text-secondary';
            try {
                const res = await requestJson(`/api/node/${node.id}/category`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        itilcategories_id: newId,
                        kind: node.kind,
                        name: node.name,
                    }),
                });
                node.category = newId;
                if (res.categories) {
                    for (const [nid, info] of Object.entries(res.categories)) {
                        const target = getNode(Number(nid));
                        if (target) {
                            target.category = info.category;
                            target.category_effective = info.category_effective;
                        }
                    }
                }
                catFeedback.textContent = 'Guardada';
                catFeedback.className = 'small text-success';
            } catch (err) {
                catSelect.value = String(node.category || 0);
                catFeedback.textContent = err.message;
                catFeedback.className = 'small text-danger';
            } finally {
                catSelect.disabled = !cfg.canCategory;
            }
        });
        catSec.append(catSelect);
        if (!isDevice) {
            catSec.append(el('div', 'form-hint mt-1', 'Los dispositivos y subgrupos sin categoría propia heredarán esta categoría.'));
        }
        body.append(catSec);

        // Sensors section (devices)
        if (isDevice) {
            const sensSec = el('section');
            const sHead = el('div', 'd-flex align-items-center justify-content-between gap-2 mb-2');
            sHead.append(el('h3', 'h4 mb-0', `Sensores (${(node.sensors || []).length})`));
            if ((node.sensors || []).length > 4) {
                const fGrp = el('div', 'btn-group btn-group-sm');
                for (const [val, lbl] of [['all', 'Todos'], ['alerts', 'Alertas']]) {
                    const b = el('button', `btn btn-outline-secondary ${state.sensorFilter === val ? 'active' : ''}`, lbl);
                    b.type = 'button';
                    b.addEventListener('click', () => {
                        state.sensorFilter = val;
                        renderDetail(false);
                    });
                    fGrp.append(b);
                }
                sHead.append(fGrp);
            }
            sensSec.append(sHead);

            const sensors = [...(node.sensors || [])]
                .filter((s) => state.sensorFilter === 'all' || ALERT_KINDS.has(s.kind))
                .sort((a, b) => {
                    const rank = (k) => ({ down: 0, partial: 1, warning: 2, unusual: 3, ack: 4, unknown: 5, up: 6, paused: 7 }[k] ?? 8);
                    return rank(a.kind) - rank(b.kind) || compareText(a.name, b.name);
                });

            if (sensors.length === 0) {
                sensSec.append(el('p', 'small text-secondary mb-0', 'No hay sensores que mostrar con este filtro.'));
            } else {
                const list = el('div', 'd-flex flex-column gap-2');
                for (const sensor of sensors) {
                    const card = el('div', `prtg-sensor-item prtg-kind-${sensor.kind}`);
                    if (ALERT_KINDS.has(sensor.kind)) card.classList.add('prtg-sensor-alert');
                    if (highlightSensorId === sensor.id) card.classList.add('border-primary');

                    const row1 = el('div', 'd-flex align-items-start justify-content-between gap-2');
                    const left = el('div', 'min-w-0');
                    const titleLine = el('div', 'd-flex flex-wrap align-items-center gap-2');
                    const sensorTickets = Array.isArray(sensor.tickets) ? sensor.tickets : [];
                    titleLine.append(statusPill(sensor.kind, sensor.label), el('strong', 'small', sensor.name));
                    if (sensorTickets.length > 0) {
                        titleLine.append(renderTicketPills(sensorTickets, 4));
                    }
                    left.append(titleLine);

                    const metaLine = [sensor.type, sensor.lastvalue ? `Valor: ${sensor.lastvalue}` : '', sensor.interval ? `Cada ${sensor.interval}` : '', sensor.downtime ? `Caído: ${sensor.downtime}` : '']
                        .filter(Boolean).join(' · ');
                    if (metaLine) left.append(el('div', 'small text-secondary mt-1', metaLine));
                    if (sensor.message && sensor.message !== 'OK') {
                        left.append(el('div', 'small mt-1', sensor.message));
                    }

                    const btns = el('div', 'prtg-actions flex-shrink-0');
                    const infoBtn = el('button', 'btn btn-outline-secondary prtg-action-btn');
                    infoBtn.type = 'button';
                    infoBtn.title = 'Ver detalles en vivo desde PRTG';
                    infoBtn.setAttribute('aria-label', infoBtn.title);
                    infoBtn.innerHTML = '<i class="ti ti-info-circle" aria-hidden="true"></i>';

                    const liveBox = el('div', 'prtg-sensor-live d-none');
                    infoBtn.addEventListener('click', () => toggleSensorLiveDetails(sensor.id, liveBox));
                    btns.append(infoBtn);

                    if (cfg.canAck && ACK_STATUSES.has(sensor.status)) {
                        const isAcked = sensor.status === 13;
                        const ackBtn = el('button', `btn ${isAcked ? 'btn-outline-danger' : 'btn-outline-secondary'} prtg-action-btn`);
                        ackBtn.type = 'button';
                        ackBtn.title = isAcked ? 'Fallo confirmado en PRTG (pulsar para modificar)' : 'Confirmar alarma (Acknowledge)';
                        ackBtn.setAttribute('aria-label', ackBtn.title);
                        ackBtn.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i>';
                        ackBtn.addEventListener('click', () => openAckDialog(node, [sensor]));
                        btns.append(ackBtn);
                    }
                    if (cfg.canTicket) {
                        const hasOpen = sensorTickets.length > 0;
                        const cls = hasOpen ? 'btn btn-outline-warning prtg-action-btn' : 'btn btn-outline-secondary prtg-action-btn';
                        const tBtn = el('button', cls);
                        tBtn.type = 'button';
                        tBtn.title = hasOpen
                            ? `Gestionar / añadir seguimiento (${sensorTickets.length} abierta)`
                            : 'Crear incidencia para este sensor';
                        tBtn.setAttribute('aria-label', tBtn.title);
                        tBtn.innerHTML = '<i class="ti ti-ticket" aria-hidden="true"></i>';
                        tBtn.addEventListener('click', () => openTicketDialog(node, sensor.id));
                        btns.append(tBtn);
                    }

                    row1.append(left, btns);
                    card.append(row1, liveBox);
                    if (highlightSensorId === sensor.id) {
                        toggleSensorLiveDetails(sensor.id, liveBox);
                    }
                    list.append(card);
                }
                sensSec.append(list);
            }
            body.append(sensSec);

            // Ticket history section
            const histSec = el('section');
            histSec.append(el('h3', 'h4 mb-2', 'Histórico de incidencias'));
            if (loadingHistory) {
                histSec.append(el('div', 'small text-secondary', 'Cargando histórico…'));
            } else if (historyError) {
                histSec.append(el('div', 'small text-danger', historyError));
            } else if (state.selectedHistory.length === 0) {
                histSec.append(el('p', 'small text-secondary mb-0', 'Aún no se han abierto incidencias asociadas a este nodo.'));
            } else {
                const list = el('div', 'd-flex flex-column gap-2');
                for (const item of state.selectedHistory) {
                    const box = el('div', `prtg-history-item ${item.open ? 'is-open' : ''}`);
                    const hRow = el('div', 'd-flex align-items-start justify-content-between gap-2');
                    const link = el('a', 'fw-semibold small', `#${item.id} — ${item.name}`);
                    link.href = ticketHref(item.id);
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    const badge = el('span', `badge ${item.open ? 'bg-warning-lt' : 'bg-secondary-lt'} flex-shrink-0`, item.status_label);
                    hRow.append(link, badge);
                    box.append(hRow);
                    if (item.date) {
                        box.append(el('div', 'small text-secondary', item.date));
                    }
                    if (Array.isArray(item.events) && item.events.length > 0) {
                        const evList = el('ul', 'list-unstyled mb-0 mt-1 small text-secondary');
                        for (const ev of item.events) {
                            const li = el('li');
                            const origin = ev.origin === 'auto' ? 'Auto' : 'Manual';
                            li.textContent = `[${origin}] ${ev.sensor || 'Dispositivo'}${ev.status ? ' (' + ev.status + ')' : ''}${ev.date ? ' · ' + ev.date : ''}`;
                            evList.append(li);
                        }
                        box.append(evList);
                    }
                    list.append(box);
                }
                histSec.append(list);
            }
            body.append(histSec);
        }

        dom.detailContent.append(header, body);
    }

    async function toggleSensorLiveDetails(sensorId, box) {
        if (!box.classList.contains('d-none')) {
            box.classList.add('d-none');
            return;
        }
        box.classList.remove('d-none');
        if (state.sensorDetails.has(sensorId)) {
            renderLiveDetails(box, state.sensorDetails.get(sensorId));
            return;
        }
        box.textContent = 'Consultando PRTG…';
        try {
            const res = await requestJson(`/api/sensor/${sensorId}`);
            const details = res.details || {};
            state.sensorDetails.set(sensorId, details);
            renderLiveDetails(box, details);
        } catch (err) {
            box.innerHTML = `<span class="text-danger">${escapeHtml(err.message)}</span>`;
        }
    }

    function renderLiveDetails(box, d) {
        box.innerHTML = '';
        const pairs = [
            ['Disponibilidad', d.uptime ? `${d.uptime}${d.uptimetime ? ' (' + d.uptimetime + ')' : ''}` : ''],
            ['Inactividad', d.downtime ? `${d.downtime}${d.downtimetime ? ' (' + d.downtimetime + ')' : ''}` : ''],
            ['Última comprobación', d.lastcheck || ''],
            ['Último OK', d.lastup || ''],
            ['Último fallo', d.lastdown || ''],
        ].filter(([, v]) => v);
        const grid = el('div', 'prtg-meta-grid');
        for (const [k, v] of pairs) {
            const cell = el('div');
            cell.append(el('div', 'prtg-meta-label', k), el('div', '', v));
            grid.append(cell);
        }
        box.append(grid);
        if (d.lastmessage) {
            const msg = el('div', 'mt-2 text-break');
            const tmp = document.createElement('div');
            tmp.innerHTML = d.lastmessage;
            msg.append(el('div', 'prtg-meta-label', 'Último mensaje completo'), el('div', '', tmp.textContent || ''));
            box.append(msg);
        }
    }

    // -------------------------------------------------------------------------
    // Acknowledge dialog
    // -------------------------------------------------------------------------
    function openAckDialog(device, sensors) {
        state.ackContext = { device, sensors };
        dom.ackError.classList.add('d-none');
        const names = sensors.map((s) => s.name).join(', ');
        dom.ackSummary.textContent = `${device.name} — ${sensors.length === 1 ? 'Sensor' : sensors.length + ' sensores'}: ${names}`;
        const msgInput = dom.ackForm.querySelector('[name="message"]');
        const openRef = Array.isArray(device.tickets) && device.tickets[0] ? ` (Incidencia #${device.tickets[0].id})` : '';
        msgInput.value = `Confirmado desde GLPI${cfg.userName ? ' por ' + cfg.userName : ''}${openRef}`;
        dom.ackForm.querySelector('[name="minutes"]').value = '60';
        dom.ackDialog.showModal();
    }

    dom.ackForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!state.ackContext) return;
        dom.ackError.classList.add('d-none');
        const origHtml = dom.ackSubmit.innerHTML;
        dom.ackSubmit.disabled = true;
        dom.ackSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Confirmando…';
        try {
            const fd = new FormData(dom.ackForm);
            const res = await requestJson('/api/acknowledge', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    sensor_ids: state.ackContext.sensors.map((s) => s.id),
                    minutes: Number(fd.get('minutes') || 0),
                    message: String(fd.get('message') || ''),
                }),
            });
            dom.ackDialog.close();
            state.sensorDetails.clear();
            const warn = res.errors?.length ? ` Con avisos: ${escapeHtml(res.errors.join(' | '))}` : '';
            showToast(`Alarma confirmada en PRTG (${res.acknowledged.length} sensor/es).${warn}`, res.errors?.length ? 'warning' : 'success');
            await loadTree(true);
        } catch (err) {
            dom.ackError.textContent = err.message;
            dom.ackError.classList.remove('d-none');
        } finally {
            dom.ackSubmit.disabled = false;
            dom.ackSubmit.innerHTML = origHtml;
        }
    });

    // -------------------------------------------------------------------------
    // Create Ticket / Followup dialog
    // -------------------------------------------------------------------------
    function populateTicketCategories(selectedId) {
        dom.ticketCategory.innerHTML = '';
        const none = document.createElement('option');
        none.value = '0';
        none.textContent = 'Sin categoría';
        dom.ticketCategory.append(none);
        for (const cat of sortedCategories) {
            const opt = document.createElement('option');
            opt.value = String(cat.id);
            opt.textContent = cat.name;
            dom.ticketCategory.append(opt);
        }
        dom.ticketCategory.value = String(selectedId || 0);
    }

    function suggestedUrgency(sensors) {
        let maxU = 0;
        for (const s of sensors) {
            const ruleKey = STATUS_TO_RULE[s.status];
            if (ruleKey && cfg.rules[ruleKey]) {
                maxU = Math.max(maxU, Number(cfg.rules[ruleKey].urgency || 3));
            }
        }
        return maxU || 3;
    }

    function suggestedTitle(device, sensors) {
        if (sensors.length === 1) {
            return `[PRTG] ${device.name}: ${sensors[0].name} (${sensors[0].label})`;
        }
        if (sensors.length > 1) {
            return `[PRTG] ${device.name}: ${sensors.length} alertas`;
        }
        return `[PRTG] ${device.name}`;
    }

    function syncTicketModeUi() {
        const mode = dom.ticketForm.querySelector('[name="mode"]:checked')?.value || 'create';
        const isFollowup = mode === 'followup';
        const isLink = mode === 'link';
        const showNotes = !isLink || Boolean(dom.ticketLinkFollowup?.checked);

        dom.ticketCreateFields.hidden = isFollowup || isLink;
        dom.ticketName.required = !isFollowup && !isLink;
        dom.ticketExistingSelect.classList.toggle('d-none', !isFollowup);
        if (dom.ticketLinkFields) dom.ticketLinkFields.hidden = !isLink;
        if (dom.ticketLinkId) dom.ticketLinkId.required = isLink;
        if (dom.ticketNotesWrap) dom.ticketNotesWrap.hidden = !showNotes;

        dom.ticketSubmit.innerHTML = isFollowup
            ? '<i class="ti ti-message-plus me-1" aria-hidden="true"></i>Añadir seguimiento'
            : isLink
                ? '<i class="ti ti-link me-1" aria-hidden="true"></i>Vincular incidencia'
                : '<i class="ti ti-ticket me-1" aria-hidden="true"></i>Crear incidencia';
    }

    function openTicketDialog(device, preselectedSensorId) {
        state.ticketContext = { device };
        dom.ticketError.classList.add('d-none');
        dom.ticketNotes.value = '';
        if (dom.ticketLinkId) dom.ticketLinkId.value = '';
        if (dom.ticketLinkFollowup) dom.ticketLinkFollowup.checked = false;

        const openTickets = Array.isArray(device.tickets) ? device.tickets : [];
        if (openTickets.length > 0) {
            const titleText = openTickets.length === 1
                ? 'Ya existe una incidencia abierta para este nodo:'
                : `Ya existen ${openTickets.length} incidencias abiertas para este nodo:`;
            const rows = openTickets.map((t) => `<div class="d-flex align-items-center justify-content-between gap-2 mt-1">`
                + `<a href="${escapeHtml(ticketHref(t.id))}" target="_blank" rel="noopener noreferrer" class="fw-semibold text-break">#${t.id} — ${escapeHtml(t.name)}</a>`
                + `<span class="badge bg-warning-lt flex-shrink-0">Estado: ${escapeHtml(t.status_label)}</span>`
                + `</div>`).join('');
            dom.ticketExisting.innerHTML = `<div class="fw-semibold">${titleText}</div>${rows}`;
            dom.ticketExisting.classList.remove('d-none');
            if (dom.ticketFollowupOption) dom.ticketFollowupOption.hidden = false;
            dom.ticketExistingSelect.innerHTML = '';
            for (const t of openTickets) {
                const opt = document.createElement('option');
                opt.value = String(t.id);
                opt.textContent = `#${t.id} — ${t.name} [Estado: ${t.status_label}]`;
                dom.ticketExistingSelect.append(opt);
            }
            dom.ticketForm.querySelector('[name="mode"][value="followup"]').checked = true;
        } else {
            dom.ticketExisting.classList.add('d-none');
            if (dom.ticketFollowupOption) dom.ticketFollowupOption.hidden = true;
            dom.ticketForm.querySelector('[name="mode"][value="create"]').checked = true;
        }

        // Sensor checkboxes
        dom.ticketSensors.innerHTML = '';
        const sensors = [...(device.sensors || [])].sort((a, b) => {
            const rank = (k) => ({ down: 0, partial: 1, warning: 2, unusual: 3, ack: 4, unknown: 5, up: 6, paused: 7 }[k] ?? 8);
            return rank(a.kind) - rank(b.kind) || compareText(a.name, b.name);
        });
        const checkedSensors = [];
        for (const s of sensors) {
            const checked = preselectedSensorId !== null
                ? s.id === preselectedSensorId
                : ALERT_KINDS.has(s.kind);
            if (checked) checkedSensors.push(s);
            const label = el('label', 'form-check form-check-sm mb-1');
            const cb = document.createElement('input');
            cb.className = 'form-check-input';
            cb.type = 'checkbox';
            cb.name = 'sensor_ids';
            cb.value = String(s.id);
            cb.checked = checked;
            const span = el('span', 'form-check-label small d-inline-flex align-items-center gap-1');
            span.append(statusPill(s.kind, s.label), document.createTextNode(s.name));
            if (s.message && s.message !== 'OK') {
                span.append(el('span', 'text-secondary', ` — ${s.message.slice(0, 70)}`));
            }
            label.append(cb, span);
            dom.ticketSensors.append(label);
        }
        if (sensors.length === 0) {
            dom.ticketSensors.append(el('div', 'small text-secondary', 'Este dispositivo no tiene sensores configurados.'));
        }

        dom.ticketName.value = suggestedTitle(device, checkedSensors);
        populateTicketCategories(device.category_effective || 0);
        dom.ticketUrgency.value = String(suggestedUrgency(checkedSensors));

        if (dom.ticketAckWrap) {
            const hasAckable = sensors.some((s) => AUTO_ACK_STATUSES.has(s.status));
            dom.ticketAckWrap.classList.toggle('d-none', !hasAckable);
            const ackCb = dom.ticketAckWrap.querySelector('[name="ack"]');
            if (ackCb) ackCb.checked = false;
        }

        syncTicketModeUi();
        dom.ticketDialog.showModal();
    }

    dom.ticketForm.querySelectorAll('[name="mode"]').forEach((r) => r.addEventListener('change', syncTicketModeUi));
    dom.ticketLinkFollowup?.addEventListener('change', syncTicketModeUi);

    dom.ticketForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!state.ticketContext) return;
        dom.ticketError.classList.add('d-none');
        const origHtml = dom.ticketSubmit.innerHTML;
        dom.ticketSubmit.disabled = true;
        dom.ticketSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Guardando…';

        try {
            const mode = dom.ticketForm.querySelector('[name="mode"]:checked')?.value || 'create';
            const sensorIds = [...dom.ticketSensors.querySelectorAll('input[type="checkbox"]:checked')].map((c) => Number(c.value));
            const ackCb = dom.ticketAckWrap?.querySelector('[name="ack"]');
            const ackMins = dom.ticketAckWrap?.querySelector('[name="ack_minutes"]');
            const ticketId = mode === 'followup'
                ? Number(dom.ticketExistingSelect.value || 0)
                : mode === 'link'
                    ? Number(dom.ticketLinkId?.value || 0)
                    : 0;

            const res = await requestJson('/api/ticket', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    device_id: state.ticketContext.device.id,
                    sensor_ids: sensorIds,
                    mode,
                    ticket_id: ticketId,
                    link_followup: Boolean(dom.ticketLinkFollowup?.checked),
                    name: dom.ticketName.value,
                    itilcategories_id: Number(dom.ticketCategory.value || 0),
                    urgency: Number(dom.ticketUrgency.value || 3),
                    notes: dom.ticketNotes.value,
                    ack: Boolean(ackCb?.checked),
                    ack_minutes: Number(ackMins?.value || 60),
                }),
            });

            dom.ticketDialog.close();
            const verb = res.mode === 'followup'
                ? 'Seguimiento añadido a la incidencia'
                : res.mode === 'link'
                    ? 'Incidencia vinculada'
                    : 'Incidencia creada';
            const ackWarn = res.ack_errors?.length ? `<div class="small mt-1">Aviso al confirmar en PRTG: ${escapeHtml(res.ack_errors.join(' | '))}</div>` : '';
            showToast(
                `${verb} <a href="${escapeHtml(res.ticket_url)}" target="_blank" rel="noopener noreferrer" class="fw-bold">#${res.ticket_id}</a>.${ackWarn}`,
                res.ack_errors?.length ? 'warning' : 'success',
            );

            await loadTree(Boolean(ackCb?.checked));
        } catch (err) {
            dom.ticketError.textContent = err.message;
            dom.ticketError.classList.remove('d-none');
        } finally {
            dom.ticketSubmit.disabled = false;
            dom.ticketSubmit.innerHTML = origHtml;
        }
    });

    // Close dialog buttons & backdrop click
    monitor.querySelectorAll('[data-prtg-close-dialog]').forEach((btn) => {
        btn.addEventListener('click', () => btn.closest('dialog')?.close());
    });
    for (const dlg of [dom.ackDialog, dom.ticketDialog]) {
        dlg?.addEventListener('click', (e) => {
            if (e.target === dlg) dlg.close();
        });
    }

    // -------------------------------------------------------------------------
    // Data loading & auto-refresh
    // -------------------------------------------------------------------------
    async function loadTree(force = false) {
        if (state.loading) return;
        state.loading = true;
        dom.refreshBtn.disabled = true;
        const icon = dom.refreshBtn.querySelector('i');
        if (icon) icon.classList.add('ti-spin');

        try {
            const data = await requestJson('/api/tree' + (force ? '?force=1' : ''));
            state.tree = data;
            dom.error.classList.add('d-none');

            const updated = data.generated_at ? new Date(data.generated_at).toLocaleTimeString() : new Date().toLocaleTimeString();
            const totals = data.totals || {};
            dom.meta.textContent = `Actualizado a las ${updated} · ${totals.total || 0} sensores monitorizados`;

            if (!state.initializedExpand) {
                initDefaultExpansion();
                state.initializedExpand = true;
            }
            renderSummary();
            renderTree();

            if (state.selectedId !== null && getNode(state.selectedId)) {
                selectNode(state.selectedId, null, true);
            }
        } catch (err) {
            dom.loading.classList.add('d-none');
            dom.error.textContent = err.message;
            dom.error.classList.remove('d-none');
        } finally {
            state.loading = false;
            dom.refreshBtn.disabled = false;
            if (icon) icon.classList.remove('ti-spin');
            state.countdown = cfg.refresh;
            if (dom.countdown) dom.countdown.textContent = String(state.countdown);
        }
    }

    dom.refreshBtn.addEventListener('click', () => loadTree(true));

    dom.search.addEventListener('input', () => {
        state.search = dom.search.value;
        renderTree();
    });

    dom.filters.forEach((btn) => {
        btn.addEventListener('click', () => {
            state.statusFilter = null;
            state.filter = btn.dataset.prtgFilter || 'all';
            syncFilterButtons();
            renderSummary();
            renderTree();
        });
    });

    dom.expandAlerts.addEventListener('click', () => {
        state.expanded.clear();
        if (state.tree) state.expanded.add(state.tree.root);
        expandAlertBranches();
        renderTree();
    });

    dom.expandAll.addEventListener('click', () => {
        if (!state.tree) return;
        for (const node of Object.values(state.tree.nodes)) {
            if (node.kind !== 'device' || (node.sensors || []).length > 0) {
                state.expanded.add(node.id);
            }
        }
        renderTree();
    });

    dom.collapseAll.addEventListener('click', () => {
        state.expanded.clear();
        if (state.tree) state.expanded.add(state.tree.root);
        renderTree();
    });

    dom.toggleDetail?.addEventListener('click', () => setDetailOpen(!state.detailOpen));

    setDetailOpen(state.detailOpen);

    window.setInterval(() => {
        if (!dom.autoRefresh?.checked || document.hidden || state.loading) return;
        if (dom.ackDialog?.open || dom.ticketDialog?.open) return;
        state.countdown -= 1;
        if (state.countdown <= 0) {
            loadTree(true);
        } else if (dom.countdown) {
            dom.countdown.textContent = String(state.countdown);
        }
    }, 1000);

    loadTree(false);
})();
