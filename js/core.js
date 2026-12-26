/**
 * FloppyOps Lite — Core
 * Kernfunktionen — Navigation, API, Toast, Modals, Hilfsfunktionen
 */

// ── XSS-Schutz: Escaping-Helfer ──────────────────────
// Serverdaten (Logzeilen, Hostnamen, Peer-Namen, IPs, Zertifikatsfelder …)
// sind teils von Angreifern beeinflussbar. Jede Interpolation in innerHTML /
// value="" / title="" muss durch escapeHtml(); Werte in inline-Handlern
// (onclick="fn('…')") durch escapeJsArg().
function escapeHtml(s) {
    return String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// Sicher für einen einfach-gequoteten JS-String innerhalb eines doppelt-
// gequoteten HTML-Attributs: erst JS-String-Metazeichen escapen, dann HTML-
// escapen. So kann der Wert weder aus dem JS-String noch aus dem Attribut
// ausbrechen. Für numerische Argumente (z.B. vmid) nicht nötig.
function escapeJsArg(s) {
    return escapeHtml(String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'"));
}

// ── Navigation & Tabs ────────────────────────────────
function getActiveSubTab(group, fallback) {
    const active = document.querySelector('#' + group + 'SubTabs .sub-tab.active');
    const onclick = active ? active.getAttribute('onclick') || '' : '';
    const match = onclick.match(/switchSubTab\('[^']+','([^']+)'\)/);
    return match ? match[1] : fallback;
}

function loadNetworkSection(sub) {
    if (sub === 'wireguard') {
        loadWg();
        startWgGraph();
        return;
    }
    stopWgGraph();
    loadNginx();
    loadNginxChecks();
}

function switchTab(tabName) {
    document.querySelectorAll('.nav-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    const tab = document.querySelector('.nav-tab[data-tab="' + tabName + '"]');
    const panel = document.getElementById('panel-' + tabName);
    if (tab) tab.classList.add('active');
    if (panel) panel.classList.add('active');
    // Auf dem Telefon scrollt die Tab-Leiste seitlich: aktiven Tab sichtbar halten
    if (tab && tab.parentElement.scrollWidth > tab.parentElement.clientWidth) tab.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    location.hash = tabName;

    stopWgGraph();
    if (tabName === 'security') { Promise.all([loadFwTemplates(), loadFwVmList()]); }
    if (tabName === 'network') { loadNetworkSection(getActiveSubTab('network', 'nginx')); }
    if (tabName === 'zfs') loadZfs();
    if (tabName === 'system') loadUpdates();
}

function switchSubTab(group, sub) {
    const tabs = document.querySelectorAll('#' + group + 'SubTabs .sub-tab, [onclick*="switchSubTab(\'' + group + '\'"] ');
    // Find parent sub-tabs container
    const container = document.getElementById(group === 'security' ? 'secSubTabs' : 'netSubTabs');
    if (container) container.querySelectorAll('.sub-tab').forEach(t => t.classList.remove('active'));
    // Activate clicked tab
    const clicked = document.querySelector('[onclick="switchSubTab(\'' + group + '\',\'' + sub + '\')"]');
    if (clicked) clicked.classList.add('active');
    // Show/hide sub-panels
    document.querySelectorAll('[id^="sub-' + group + '-"]').forEach(p => p.classList.remove('active'));
    const panel = document.getElementById('sub-' + group + '-' + sub);
    if (panel) panel.classList.add('active');
    // Load data on sub-tab switch
    if (group === 'security' && sub === 'portscan') { loadSecScan(); loadSecFwRules(); }
    if (group === 'security' && sub === 'fail2ban') loadF2b();
    if (group === 'security' && sub === 'firewall') { loadFwTemplates(); loadFwVmList(); }
    if (group === 'network') loadNetworkSection(sub);
}

document.querySelectorAll('.nav-tab').forEach(tab => {
    tab.addEventListener('click', () => switchTab(tab.dataset.tab));
});

// ── Toast Benachrichtigungen ─────────────────────────
// Stapel unten rechts, neutrale Karte mit kleinem Status-Icon, max. 3 sichtbar,
// verschwindet nach ein paar Sekunden (Pause, solange die Maus darüber steht).
const _toastIcons = {
    success: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--green)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="16 9 10.5 15 8 12.5"/></svg>',
    error: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--red)" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
    warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--yellow)" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
    info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text2)" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>'
};
function toast(msg, type = 'success') {
    const box = document.getElementById('toasts');
    if (!box) return;
    if (!_toastIcons[type]) type = type === 'success' ? 'success' : 'error';
    const el = document.createElement('div');
    el.className = 'toast ' + type;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    // Icon ist statisches Markup; die Nachricht (oft Server-Fehlertext) wird
    // als Textknoten gesetzt, damit darin enthaltenes HTML nicht ausgeführt wird.
    el.innerHTML = _toastIcons[type];
    const span = document.createElement('span');
    span.textContent = String(msg ?? '');
    el.appendChild(span);
    box.appendChild(el);
    // Höchstens 3 gleichzeitig: die älteste verschwindet zuerst
    const live = box.querySelectorAll('.toast:not(.leaving)');
    if (live.length > 3) _toastDismiss(live[0]);
    const ms = type === 'error' ? 6000 : 4000;
    let timer = setTimeout(() => _toastDismiss(el), ms);
    el.addEventListener('mouseenter', () => clearTimeout(timer));
    el.addEventListener('mouseleave', () => { timer = setTimeout(() => _toastDismiss(el), 2000); });
    el.addEventListener('click', () => _toastDismiss(el));
}
function _toastDismiss(el) {
    if (!el || el.classList.contains('leaving')) return;
    el.classList.add('leaving');
    setTimeout(() => el.remove(), 160);
}

// ── API Helper (fetch-Wrapper mit CSRF) ─────────────
async function api(endpoint, method = 'GET', data = null) {
    const opts = { method };
    if (method === 'POST') {
        const fd = new FormData();
        fd.append('_csrf', CSRF);
        if (data) {
            Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        }
        opts.body = fd;
    }
    const res = await fetch('?api=' + endpoint, opts);
    if (res.status === 401) {
        window.location.href = window.location.pathname;
        return {};
    }
    return res.json();
}

// Wie api(), aber ohne Ausnahme: Netzfehler oder keine JSON-Antwort (502) kommen
// als { ok: false, error } zurück.
async function apiSafe(endpoint, method = 'GET', data = null) {
    try { return await api(endpoint, method, data); }
    catch (e) { return { ok: false, error: e.message }; }
}
const apiErrorText = d => (d.error || T.error) + (d.output ? ': ' + d.output : '');
function showLoadError(id, d) {
    const el = document.getElementById(id);
    if (el) el.innerHTML = '<div role="alert" style="padding:14px;text-align:center;color:var(--red);font-size:.8rem">' + escapeHtml(T.load_failed + ' ' + apiErrorText(d)) + '</div>';
}

// Ruft fn regelmäßig auf, aber nie überlappend: Ist der letzte Aufruf noch
// unterwegs, fällt dieser Takt aus. Sonst stapeln sich Anfragen auf langsamen
// Hosts. Rückgabe wie setInterval (für clearInterval).
function pollEvery(fn, ms) {
    let busy = false;
    return setInterval(async () => {
        if (busy) return;
        busy = true;
        try { await fn(); } finally { busy = false; }
    }, ms);
}

// ── Formatierungs-Hilfsfunktionen ───────────────────
function fmtBytes(b) {
    if (b < 1073741824) return (b / 1048576).toFixed(0) + ' MB';
    return (b / 1073741824).toFixed(1) + ' GB';
}
function pct(used, total) {
    return total > 0 ? Math.round(used / total * 100) : 0;
}

// ── Hilfe-Seite + Suche ─────────────────────────────
function toggleHelp(id) {
    const sec = document.getElementById(id);
    if (!sec) return;
    const body = sec.querySelector('.help-body');
    const isOpen = body.style.display !== 'none';
    body.style.display = isOpen ? 'none' : '';
    sec.classList.toggle('open', !isOpen);
}

function filterHelp(query) {
    const q = query.toLowerCase().trim();
    const sections = document.querySelectorAll('.help-section');
    let found = 0;
    sections.forEach(sec => {
        const title = sec.querySelector('[style*="font-weight:600"]')?.textContent || '';
        const body = sec.querySelector('.help-body');
        if (!body) return;
        // Remove old highlights
        body.querySelectorAll('mark').forEach(m => m.replaceWith(m.textContent));
        body.normalize();
        if (!q) {
            sec.style.display = '';
            body.style.display = 'none';
            sec.classList.remove('open');
            found++;
            return;
        }
        const text = (title + ' ' + body.textContent).toLowerCase();
        if (text.includes(q)) {
            sec.style.display = '';
            body.style.display = '';
            sec.classList.add('open');
            // Highlight matches in body
            const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
            const nodes = [];
            while (walker.nextNode()) nodes.push(walker.currentNode);
            nodes.forEach(node => {
                const idx = node.textContent.toLowerCase().indexOf(q);
                if (idx === -1) return;
                const mark = document.createElement('mark');
                mark.textContent = node.textContent.substring(idx, idx + q.length);
                node.replaceWith(node.textContent.substring(0, idx), mark, node.textContent.substring(idx + q.length));
            });
            found++;
        } else {
            sec.style.display = 'none';
        }
    });
    const noRes = document.getElementById('helpNoResults');
    if (noRes) noRes.style.display = found === 0 && q ? '' : 'none';
}

// ── App-eigene Confirm/Prompt Dialoge (ersetzt browser-native) ──
function appConfirm(title, message, type = 'danger') {
    return new Promise(resolve => {
        let modal = document.getElementById('appConfirmModal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'appConfirmModal';
            modal.className = 'modal-overlay';
            modal.innerHTML = '<div class="modal" style="max-width:400px"><div class="modal-head"><div class="modal-title" id="appConfirmTitle"></div><button class="modal-close" id="appConfirmClose">&times;</button></div><div class="modal-body" id="appConfirmBody" style="font-size:.82rem"></div><div class="modal-foot"><button class="btn" id="appConfirmNo">' + T.cancel + '</button><button class="btn" id="appConfirmYes">OK</button></div></div>';
            document.body.appendChild(modal);
        }
        document.getElementById('appConfirmTitle').textContent = title;
        document.getElementById('appConfirmBody').innerHTML = message;
        const yesBtn = document.getElementById('appConfirmYes');
        yesBtn.className = type === 'danger' ? 'btn btn-red' : 'btn btn-accent';
        yesBtn.textContent = type === 'danger' ? T.yes_proceed : 'OK';
        modal.classList.add('active');
        const cleanup = (val) => { modal._dismiss = null; modal.classList.remove('active'); resolve(val); };
        modal._dismiss = () => cleanup(false);
        document.getElementById('appConfirmYes').onclick = () => cleanup(true);
        document.getElementById('appConfirmNo').onclick = () => cleanup(false);
        document.getElementById('appConfirmClose').onclick = () => cleanup(false);
    });
}

function appPrompt(title, label, defaultVal = '') {
    return new Promise(resolve => {
        let modal = document.getElementById('appPromptModal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'appPromptModal';
            modal.className = 'modal-overlay';
            modal.innerHTML = '<div class="modal" style="max-width:420px"><div class="modal-head"><div class="modal-title" id="appPromptTitle"></div><button class="modal-close" id="appPromptClose">&times;</button></div><div class="modal-body"><div style="font-size:.8rem;margin-bottom:8px" id="appPromptLabel"></div><input class="form-input" id="appPromptInput" style="font-family:var(--mono);font-size:.8rem"></div><div class="modal-foot"><button class="btn" id="appPromptNo">' + T.cancel + '</button><button class="btn btn-accent" id="appPromptYes">OK</button></div></div>';
            document.body.appendChild(modal);
        }
        document.getElementById('appPromptTitle').textContent = title;
        document.getElementById('appPromptLabel').textContent = label;
        const input = document.getElementById('appPromptInput');
        input.value = defaultVal;
        modal.classList.add('active');
        setTimeout(() => input.focus(), 100);
        const cleanup = (val) => { modal._dismiss = null; modal.classList.remove('active'); resolve(val); };
        modal._dismiss = () => cleanup(null);
        document.getElementById('appPromptYes').onclick = () => cleanup(input.value.trim());
        document.getElementById('appPromptNo').onclick = () => cleanup(null);
        document.getElementById('appPromptClose').onclick = () => cleanup(null);
        input.onkeydown = (e) => { if (e.key === 'Enter') cleanup(input.value.trim()); };
    });
}

// ── Modal-Management ────────────────────────────────
function openModal(id) { document.getElementById(id).classList.add('active'); }
function closeModal(id) {
    const m = document.getElementById(id);
    m.classList.remove('active');
    // appConfirm/appPrompt warten auf eine Antwort: Schließen heißt Abbrechen
    if (m._dismiss) m._dismiss();
}

// Schließen per Klick daneben oder Escape. Fenster ohne sichtbaren Schließen-Knopf
// (Site wird gerade erstellt) bleiben offen, sonst über den Knopf mit seinen Folgeaktionen.
function dismissModal(m) {
    const btn = m.querySelector('.modal-close');
    if (btn && btn.style.display === 'none') return;
    if (btn) btn.click(); else closeModal(m.id);
}

// Am Dokument, damit auch später angelegte Dialoge (Rückfragen, ZFS) dabei sind
document.addEventListener('click', e => {
    if (e.target.classList?.contains('modal-overlay') && e.target.id !== 'wgWizardModal') dismissModal(e.target);
});

document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    // Eine offene Rückfrage liegt über dem Dialog, der sie gestellt hat: nur sie schließen
    const ask = document.querySelector('#appConfirmModal.active, #appPromptModal.active');
    if (ask) dismissModal(ask);
    else document.querySelectorAll('.modal-overlay.active').forEach(dismissModal);
});

// ── Bottom Sheet (Telefon): am Griff nach unten ziehen schließt ──
// Unter 640 px sitzen Modals als Sheet am unteren Rand (CSS). Ein Zug von mehr
// als 100 px am Kopf schließt das Sheet über seinen Schließen-Button, damit
// eigene Aufräum-Handler (z.B. bei appConfirm) wie gewohnt laufen.
(function initSheetDrag() {
    const isSheet = () => window.matchMedia('(max-width: 640px)').matches;
    let drag = null;
    document.addEventListener('touchstart', e => {
        if (!isSheet()) return;
        const modal = e.target.closest('.modal');
        if (!modal) return;
        const head = e.target.closest('.modal-head');
        const onHandle = e.touches[0].clientY - modal.getBoundingClientRect().top < 24;
        if (!head && !onHandle) return;
        if (e.target.closest('button, input, select, textarea, a')) return;
        drag = { modal, y0: e.touches[0].clientY, dy: 0 };
        modal.style.transition = 'none';
    }, { passive: true });
    document.addEventListener('touchmove', e => {
        if (!drag) return;
        drag.dy = Math.max(0, e.touches[0].clientY - drag.y0);
        drag.modal.style.transform = 'translateY(' + drag.dy + 'px)';
    }, { passive: true });
    document.addEventListener('touchend', () => {
        if (!drag) return;
        const { modal, dy } = drag;
        drag = null;
        modal.style.transition = 'transform .2s cubic-bezier(.32,.72,0,1)';
        modal.style.transform = '';
        const overlay = modal.closest('.modal-overlay');
        if (dy > 100 && overlay && overlay.id !== 'wgWizardModal') {
            dismissModal(overlay);
        }
    });
})();

// ── Befehlspalette (Strg+K / Cmd+K) ──────────────────
// Springt zu Tabs und Unterbereichen und startet ein paar häufige Aktionen.
// Ruft nur vorhandene Frontend-Funktionen auf.
const _cmdkIsMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
const _cmdkDe = (typeof LANG === 'undefined' ? 'de' : LANG) === 'de';
const _cmdkIcon = {
    tab: '<path d="M4 6h16M4 12h16M4 18h10"/>',
    go: '<polyline points="9 18 15 12 9 6"/>',
    plus: '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
    refresh: '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
    globe: '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/>',
    link: '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>'
};
function _cmdkGoto(tab, sub) {
    switchTab(tab);
    if (sub) switchSubTab(tab, sub);
}
function _cmdkItems() {
    const de = _cmdkDe;
    const navLabel = t => (document.querySelector('.nav-tab[data-tab="' + t + '"] .tab-text') || {}).textContent || t;
    const subLabel = (g, s) => {
        const b = document.querySelector('[onclick="switchSubTab(\'' + g + '\',\'' + s + '\')"]');
        return b ? b.textContent.trim() : s;
    };
    const items = [];
    ['dashboard', 'security', 'network', 'zfs', 'system', 'help'].forEach(t => {
        if (document.querySelector('.nav-tab[data-tab="' + t + '"]'))
            items.push({ group: de ? 'Bereiche' : 'Sections', icon: 'tab', label: navLabel(t), run: () => _cmdkGoto(t) });
    });
    [['security', 'firewall'], ['security', 'portscan'], ['security', 'fail2ban'], ['network', 'nginx'], ['network', 'wireguard']].forEach(([g, s]) => {
        items.push({ group: de ? 'Unterbereiche' : 'Subsections', icon: 'go', label: subLabel(g, s), hint: navLabel(g), run: () => _cmdkGoto(g, s) });
    });
    const act = de ? 'Aktionen' : 'Actions';
    const add = (label, icon, fn, exists) => { if (typeof exists === 'function') items.push({ group: act, icon, label, run: fn }); };
    add(de ? 'Neue Proxy-Site' : 'New proxy site', 'plus', () => { _cmdkGoto('network', 'nginx'); showAddSite(); }, window.showAddSite);
    add(de ? 'Neuer WireGuard-Tunnel' : 'New WireGuard tunnel', 'plus', () => { _cmdkGoto('network', 'wireguard'); wgWizardOpen(); }, window.wgWizardOpen);
    add(de ? 'WireGuard-Config importieren' : 'Import WireGuard config', 'plus', () => { _cmdkGoto('network', 'wireguard'); wgImportOpen(); }, window.wgImportOpen);
    add(de ? 'Eigenes Firewall-Template' : 'Custom firewall template', 'plus', () => { _cmdkGoto('security', 'firewall'); fwOpenBuilder(); }, window.fwOpenBuilder);
    add(de ? 'Host-Firewall-Regel hinzufügen' : 'Add host firewall rule', 'plus', () => { _cmdkGoto('security', 'portscan'); secAddRuleModal(); }, window.secAddRuleModal);
    add(de ? 'Nach Updates suchen' : 'Check for updates', 'refresh', () => { _cmdkGoto('system'); aptRefresh(); }, window.aptRefresh);
    add(de ? 'VM-Liste aktualisieren' : 'Refresh VM list', 'refresh', () => { _cmdkGoto('dashboard'); loadDashboardVms(); }, window.loadDashboardVms);
    items.push({ group: act, icon: 'globe', label: de ? 'Sprache: English' : 'Language: Deutsch', run: () => { location.href = '?lang=' + (de ? 'en' : 'de'); } });
    const bug = document.querySelector('a[href*="bug_report"]');
    if (bug) items.push({ group: act, icon: 'link', label: de ? 'Fehler melden' : 'Report a bug', hint: 'GitHub', run: () => window.open(bug.href, '_blank', 'noopener') });
    const feat = document.querySelector('a[href*="feature_request"]');
    if (feat) items.push({ group: act, icon: 'link', label: de ? 'Funktion vorschlagen' : 'Suggest a feature', hint: 'GitHub', run: () => window.open(feat.href, '_blank', 'noopener') });
    return items;
}
let _cmdkState = null;
function cmdkOpen() {
    let ov = document.getElementById('cmdkOverlay');
    if (!ov) {
        ov = document.createElement('div');
        ov.id = 'cmdkOverlay';
        ov.className = 'cmdk-overlay';
        ov.innerHTML = '<div class="cmdk" role="dialog" aria-modal="true" aria-label="' + (_cmdkDe ? 'Befehle' : 'Commands') + '">' +
            '<div class="cmdk-input-row"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="20" y1="20" x2="16.65" y2="16.65"/></svg>' +
            '<input class="cmdk-input" id="cmdkInput" type="text" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" aria-controls="cmdkList" placeholder="' + (_cmdkDe ? 'Bereich oder Aktion suchen' : 'Search sections or actions') + '"></div>' +
            '<div class="cmdk-list" id="cmdkList" role="listbox"></div>' +
            '<div class="cmdk-foot"><span><span class="kbd">↑</span><span class="kbd">↓</span> ' + (_cmdkDe ? 'auswählen' : 'select') + '</span><span><span class="kbd">Enter</span> ' + (_cmdkDe ? 'öffnen' : 'open') + '</span><span><span class="kbd">Esc</span> ' + (_cmdkDe ? 'schließen' : 'close') + '</span></div></div>';
        document.body.appendChild(ov);
        ov.addEventListener('click', e => { if (e.target === ov) cmdkClose(); });
        const input = ov.querySelector('#cmdkInput');
        input.addEventListener('input', () => _cmdkRender(input.value));
        input.addEventListener('keydown', e => {
            const st = _cmdkState; if (!st) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); _cmdkSelect(st.sel + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); _cmdkSelect(st.sel - 1); }
            else if (e.key === 'Enter') { e.preventDefault(); _cmdkRun(st.sel); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cmdkClose(); }
        });
    }
    _cmdkState = { items: _cmdkItems(), shown: [], sel: 0, prevFocus: document.activeElement };
    ov.classList.add('active');
    const input = ov.querySelector('#cmdkInput');
    input.value = '';
    _cmdkRender('');
    input.focus();
}
function cmdkClose() {
    const ov = document.getElementById('cmdkOverlay');
    if (ov) ov.classList.remove('active');
    const prev = _cmdkState && _cmdkState.prevFocus;
    _cmdkState = null;
    if (prev && prev.focus) prev.focus();
}
function _cmdkRender(q) {
    const st = _cmdkState; if (!st) return;
    const words = q.toLowerCase().trim().split(/\s+/).filter(Boolean);
    st.shown = st.items.filter(it => {
        const hay = (it.label + ' ' + (it.hint || '') + ' ' + it.group).toLowerCase();
        return words.every(w => hay.includes(w));
    });
    st.sel = 0;
    const list = document.getElementById('cmdkList');
    if (!st.shown.length) {
        list.innerHTML = '<div class="cmdk-empty">' + (_cmdkDe ? 'Nichts gefunden' : 'No results') + '</div>';
        return;
    }
    let html = '', group = '';
    st.shown.forEach((it, i) => {
        if (it.group !== group) { group = it.group; html += '<div class="cmdk-group" role="presentation">' + escapeHtml(group) + '</div>'; }
        html += '<button type="button" class="cmdk-item" role="option" id="cmdk-opt-' + i + '" data-i="' + i + '" aria-selected="' + (i === 0) + '">' +
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + _cmdkIcon[it.icon] + '</svg>' +
            '<span>' + escapeHtml(it.label) + '</span>' + (it.hint ? '<span class="cmdk-hint">' + escapeHtml(it.hint) + '</span>' : '') + '</button>';
    });
    list.innerHTML = html;
    list.querySelectorAll('.cmdk-item').forEach(b => {
        b.addEventListener('click', () => _cmdkRun(+b.dataset.i));
        b.addEventListener('mousemove', () => { if (st.sel !== +b.dataset.i) _cmdkSelect(+b.dataset.i); });
    });
    document.getElementById('cmdkInput').setAttribute('aria-activedescendant', 'cmdk-opt-0');
}
function _cmdkSelect(i) {
    const st = _cmdkState; if (!st || !st.shown.length) return;
    st.sel = (i + st.shown.length) % st.shown.length;
    document.querySelectorAll('#cmdkList .cmdk-item').forEach(b => b.setAttribute('aria-selected', String(+b.dataset.i === st.sel)));
    const cur = document.getElementById('cmdk-opt-' + st.sel);
    if (cur) cur.scrollIntoView({ block: 'nearest' });
    document.getElementById('cmdkInput').setAttribute('aria-activedescendant', 'cmdk-opt-' + st.sel);
}
function _cmdkRun(i) {
    const st = _cmdkState; if (!st || !st.shown[i]) return;
    const it = st.shown[i];
    cmdkClose();
    try { it.run(); } catch (e) { toast(e.message || String(e), 'error'); }
}
document.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && (e.key === 'k' || e.key === 'K')) {
        e.preventDefault();
        if (_cmdkState) cmdkClose(); else cmdkOpen();
    }
});
(function () {
    const k = document.getElementById('cmdkKbd');
    if (k && _cmdkIsMac) k.textContent = '⌘K';
})();
