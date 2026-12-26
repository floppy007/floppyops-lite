/**
 * FloppyOps Lite — Updates
 * Updates — App-Update, Repositories, System-Updates
 */

const UPD_TEXT = {
    checking: T.updates_checking,
    checkForUpdates: T.updates_check,
    installUpdates: T.updates_install,
    installAllUpdates: T.updates_install_all,
    installing: T.updates_installing,
    appUpdating: T.updates_app_updating,
    appReloading: T.updates_app_reload,
    appUpdateFailed: T.updates_app_update_failed,
    appUpdateTimeout: T.updates_app_update_timeout,
    systemUpdateFailed: T.updates_system_update_failed,
    systemCurrent: T.updates_system_current,
    updatesAvailable: T.updates_count_available,
    current: T.updates_current,
    checkFailed: T.updates_check_failed,
    error: T.error,
    aptRunning: T.updates_running,
    confirmInstall: T.updates_confirm_install,
    updatesInstalled: T.updates_installed,
    installedLabel: T.updates_installed_label,
    availableLabel: T.updates_available_label,
    methodLabel: T.updates_method_label,
    methodSigned: T.updates_method_signed,
    lastRun: T.updates_last_run,
    signedMissing: T.updates_signed_missing,
    verifyFailed: T.updates_verify_failed,
    versionAvailable: T.updates_version_available,
    repoWarnBoth: T.updates_repo_warn_both,
    repoWarnNoSub: T.updates_repo_warn_no_sub,
    repoWarnMissingEnt: T.updates_repo_warn_missing_ent,
    repoWarnNone: T.updates_repo_warn_none,
};

// ── Init: App-Start ─────────────────────────────────
loadStats();
loadDashboardVms();
pollEvery(loadStats, 4000);
pollEvery(loadDashboardVms, 30000);
// Restore tab from URL hash (after all functions are defined)
if (location.hash && location.hash.length > 1) {
    const h = location.hash.substring(1);
    // Map old tab names to new grouped tabs + sub-tabs
    const tabMap = { fail2ban: ['security','fail2ban'], firewall: ['security','firewall'], portscan: ['security','portscan'],
        nginx: ['network','nginx'], wireguard: ['network','wireguard'], updates: 'system' };
    if (tabMap[h] && Array.isArray(tabMap[h])) { switchTab(tabMap[h][0]); switchSubTab(tabMap[h][0], tabMap[h][1]); }
    else if (tabMap[h]) { switchTab(tabMap[h]); }
    else if (document.querySelector('.nav-tab[data-tab="' + h + '"]')) { switchTab(h); }
    // Ensure sub-tab data loads for grouped tabs opened via hash
    if (h === 'network') switchSubTab('network', getActiveSubTab('network', 'nginx'));
}

// ═══ Updates Tab ════════════════════════════════════
async function loadUpdates() {
    // Load all checks in parallel
    const [repo, app, sys] = await Promise.all([
        api('repo-check').catch(() => null),
        api('update-check').catch(() => null),
        api('apt-check').catch(() => null),
    ]);

    // Repo check
    try {
        const banner = document.getElementById('updRepoBanner');
        if (repo && repo.warning) banner.style.display = 'block';
        else banner.style.display = 'none';
    } catch(e) {}

    // App update check
    try {
        const el = document.getElementById('appUpdateInfo');
        if (app.ok) {
            let html = '<div style="display:flex;flex-direction:column;gap:6px">';
            html += '<div style="display:flex;justify-content:space-between"><span style="color:var(--text3)">' + UPD_TEXT.installedLabel + ':</span><span style="font-family:var(--mono);font-weight:600">v' + escapeHtml(app.local_version) + '</span></div>';
            html += '<div style="display:flex;justify-content:space-between"><span style="color:var(--text3)">' + UPD_TEXT.availableLabel + ':</span><span style="font-family:var(--mono)">v' + escapeHtml(app.remote_version) + '</span></div>';
            html += '<div style="display:flex;justify-content:space-between"><span style="color:var(--text3)">' + UPD_TEXT.methodLabel + ':</span><span>' + UPD_TEXT.methodSigned + '</span></div>';
            html += renderUpdaterStatus(app);
            if (app.update_available) {
                html += '<div style="margin-top:6px;padding:8px 12px;background:rgba(122,180,240,.06);border:1px solid rgba(122,180,240,.15);border-radius:6px;display:flex;align-items:center;gap:8px">';
                html += '<span style="color:var(--blue);font-weight:600">v' + escapeHtml(app.remote_version) + ' ' + UPD_TEXT.versionAvailable + '</span>';
                html += '<button class="btn btn-sm" onclick="appUpdate(this)" style="margin-left:auto">Update</button></div>';
            } else {
                html += '<div style="margin-top:4px;display:flex;align-items:center;gap:6px;color:var(--green);font-size:.8rem"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> ' + UPD_TEXT.current + '</div>';
            }
            html += '</div>';
            el.innerHTML = html;
        } else { el.innerHTML = '<span style="color:var(--text3)">' + UPD_TEXT.checkFailed + '</span>'; }
    } catch(e) { document.getElementById('appUpdateInfo').innerHTML = '<span style="color:var(--red)">' + UPD_TEXT.error + '</span>'; }

    // System updates — simple status
    try {
        if (!sys) throw new Error('no data');
        const countEl = document.getElementById('updCount');
        const iconEl = document.getElementById('updStatusIcon');
        const textEl = document.getElementById('updStatusText');
        const subEl = document.getElementById('updStatusSub');
        const rebootEl = document.getElementById('updRebootBanner');
        const rebootPkgsEl = document.getElementById('updRebootPkgs');
        if (sys.reboot_required) {
            rebootEl.style.display = '';
            if (rebootPkgsEl) {
                const pkgs = Array.isArray(sys.reboot_packages) ? sys.reboot_packages.filter(Boolean) : [];
                rebootPkgsEl.textContent = pkgs.length ? 'Pakete: ' + pkgs.join(', ') : '';
                rebootPkgsEl.style.display = pkgs.length ? '' : 'none';
            }
        } else {
            rebootEl.style.display = 'none';
            if (rebootPkgsEl) {
                rebootPkgsEl.textContent = '';
                rebootPkgsEl.style.display = 'none';
            }
        }
        countEl.textContent = sys.count;
        countEl.style.background = sys.count > 0 ? 'rgba(255,89,0,.15)' : 'rgba(95,202,142,.1)';
        countEl.style.color = sys.count > 0 ? 'var(--accent)' : 'var(--green)';
        if (sys.count === 0) {
            iconEl.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--green)" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';
            iconEl.style.background = 'rgba(95,202,142,.1)';
            textEl.textContent = UPD_TEXT.systemCurrent; textEl.style.color = 'var(--green)';
            subEl.textContent = ''; document.getElementById('btnAptUpgrade').style.display = 'none';
        } else {
            iconEl.innerHTML = '<span style="font-size:1.1rem;font-weight:600;color:var(--accent)">' + sys.count + '</span>';
            iconEl.style.background = 'rgba(255,89,0,.1)';
            textEl.textContent = sys.count + ' ' + UPD_TEXT.updatesAvailable; textEl.style.color = 'var(--accent)';
            const pve = sys.updates.filter(u => u.name.startsWith('pve-') || u.name.startsWith('proxmox-') || u.name.startsWith('qemu'));
            subEl.textContent = (pve.length ? pve.length + ' PVE, ' : '') + (sys.count - pve.length) + ' System';
            document.getElementById('btnAptUpgrade').style.display = '';
        }
        // Dashboard update card
        const dashUpd = document.getElementById('sUpdates');
        if (dashUpd) { dashUpd.textContent = sys.count; dashUpd.style.color = sys.count > 0 ? 'var(--accent)' : 'var(--green)'; }
    } catch(e) { const t = document.getElementById('updStatusText'); if(t) t.textContent = UPD_TEXT.error; }

    // Repos
    try {
        const el = document.getElementById('repoList');
        const warnEl = document.getElementById('repoWarning');
        const warnText = document.getElementById('repoWarningText');
        const subBadge = document.getElementById('repoSubBadge');
        const addBtn = document.getElementById('btnRepoAddNoSub');

        if (!repo || !repo.ok) throw new Error('repo-check failed');

        // Subscription badge
        if (repo.has_subscription) {
            subBadge.style.display = ''; subBadge.textContent = T.updates_repo_subscription_active;
            subBadge.style.background = 'rgba(95,202,142,.1)'; subBadge.style.color = 'var(--green)';
        } else if (repo.has_subscription === null) { // nicht lesbar
            subBadge.style.display = 'none';
        } else {
            subBadge.style.display = ''; subBadge.textContent = T.updates_repo_no_subscription;
            subBadge.style.background = 'rgba(227,182,79,.1)'; subBadge.style.color = 'var(--yellow)';
        }

        // Warnings
        if (repo.enterprise_active && repo.no_sub_active) {
            warnEl.style.display = 'flex';
            warnText.textContent = UPD_TEXT.repoWarnBoth;
        } else if (repo.enterprise_active && repo.has_subscription === false) {
            warnEl.style.display = 'flex';
            warnText.textContent = UPD_TEXT.repoWarnNoSub;
        } else if (repo.has_subscription && !repo.enterprise_active) {
            warnEl.style.display = 'flex';
            warnText.textContent = UPD_TEXT.repoWarnMissingEnt;
        } else if (!repo.no_sub_active && !repo.enterprise_active) {
            warnEl.style.display = 'flex';
            warnText.textContent = UPD_TEXT.repoWarnNone;
        } else {
            warnEl.style.display = 'none';
        }

        addBtn.style.display = 'none'; // not needed anymore, standard repos always shown

        function repoRow(r, hasSub) {
            const isEnt = r.components.includes('enterprise');
            const isTest = r.components.includes('pvetest');
            const label = r._label || r.components;
            const desc = r._desc || '';
            const missing = r._missing;

            let html = '<div style="display:flex;align-items:center;gap:10px;padding:10px 16px;border-bottom:1px solid var(--border-subtle)">';
            // Toggle
            html += '<input type="checkbox" ' + (r.active ? 'checked' : '') + ' onchange="repoToggle(\'' + escapeJsArg(r.file||'') + '\',this.checked,\'' + escapeJsArg(r.components) + '\')" style="width:16px;height:16px;accent-color:var(--accent);cursor:pointer;flex-shrink:0">';
            // Info
            html += '<div style="flex:1;min-width:0">';
            html += '<div style="font-size:.8rem;font-weight:600;display:flex;align-items:center;gap:6px">' + escapeHtml(label);
            if (r._standard) html += ' <span style="font-size:.8rem;padding:1px 5px;border-radius:3px;background:rgba(255,89,0,.08);color:var(--accent)">' + T.updates_repo_pve_badge + '</span>';
            if (isEnt && hasSub === false && r.active) html += ' <span style="font-size:.8rem;padding:1px 5px;border-radius:3px;background:rgba(240,107,116,.1);color:var(--red)">' + T.updates_repo_no_license + '</span>';
            if (isTest && r.active) html += ' <span style="font-size:.8rem;padding:1px 5px;border-radius:3px;background:rgba(227,182,79,.1);color:var(--yellow)">' + T.updates_repo_caution + '</span>';
            if (missing) html += ' <span style="font-size:.8rem;padding:1px 5px;border-radius:3px;background:var(--surface-solid);color:var(--text3)">' + T.updates_repo_missing + '</span>';
            html += '</div>';
            if (desc) html += '<div style="font-size:.8rem;color:var(--text3)">' + escapeHtml(desc) + '</div>';
            if (r.url && !missing) html += '<div style="font-family:var(--mono);font-size:.8rem;color:var(--text3);margin-top:1px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + escapeHtml(r.url) + ' ' + escapeHtml(r.suite) + '</div>';
            html += '</div>';
            if (r.file) html += '<span style="font-size:.8rem;color:var(--text3)">' + escapeHtml(r.file) + '</span>';
            html += '</div>';
            return html;
        }

        let html = '';
        // PVE Standard Repos
        (repo.pve_repos || []).forEach(r => html += repoRow(r, repo.has_subscription));
        // Other repos (separator)
        const others = repo.other_repos || [];
        if (others.length) {
            html += '<div style="padding:6px 16px;font-size:.8rem;font-weight:600;color:var(--text3);background:rgba(0,0,0,.1)">' + T.updates_repo_other + '</div>';
            others.forEach(r => { r._label = r.components; r._desc = ''; html += repoRow(r, repo.has_subscription); });
        }
        el.innerHTML = html;
    } catch(e) {}

    // App auto-update status
    try {
        const aau = await api('app-auto-update-status');
        if (!_appAutoDirty) {
            document.getElementById('appAutoUpdateToggle').checked = aau.enabled;
            document.getElementById('appAutoSchedule').style.opacity = aau.enabled ? '1' : '.4';
            document.getElementById('appAutoSchedule').style.pointerEvents = aau.enabled ? 'auto' : 'none';
            if (aau.enabled) {
                document.getElementById('appAutoDay').value = aau.day;
                document.getElementById('appAutoHour').value = aau.hour;
            }
        }
    } catch(e) {}

    // System auto-update status
    try {
        const au = await api('auto-update-status');
        if (!_autoUpdateDirty) {
            document.getElementById('autoUpdateToggle').checked = au.enabled;
            document.getElementById('autoUpdateSchedule').style.opacity = au.enabled ? '1' : '.4';
            document.getElementById('autoUpdateSchedule').style.pointerEvents = au.enabled ? 'auto' : 'none';
            if (au.enabled) {
                document.getElementById('autoUpdateDay').value = au.day;
                document.getElementById('autoUpdateHour').value = au.hour;
            }
        }
        document.getElementById('autoUpdateTz').textContent = au.timezone || '';
        document.getElementById('autoUpdateStatus').textContent = au.enabled ? (au.day === 0 ? 'täglich' : ['','Mo','Di','Mi','Do','Fr','Sa','So'][au.day]) + ' ' + String(au.hour).padStart(2,'0') + ':00' : '';
    } catch(e) {}
}

async function aptRefresh() {
    const btn = document.getElementById('btnAptRefresh');
    btn.disabled = true; btn.innerHTML = '<span class="spinner-small"></span> ' + UPD_TEXT.checking;
    try {
        const res = await api('apt-refresh', 'POST');
        if (!res.ok) toast(res.output || UPD_TEXT.checkFailed, 'error');
        await loadUpdates();
    } catch(e) { toast('Fehler: ' + e.message, 'error'); }
    btn.disabled = false; btn.textContent = UPD_TEXT.checkForUpdates;
}

async function aptUpgrade() {
    if (!await appConfirm(UPD_TEXT.installUpdates, UPD_TEXT.confirmInstall, 'warning')) return;
    const btn = document.getElementById('btnAptUpgrade');
    const outEl = document.getElementById('updOutput');
    btn.disabled = true; btn.innerHTML = '<span class="spinner-small"></span> ' + UPD_TEXT.installing;
    outEl.style.display = 'block'; outEl.textContent = UPD_TEXT.aptRunning;
    try {
        const res = await api('apt-upgrade', 'POST');
        if (!res.ok) {
            outEl.textContent = res.error || res.output || 'Fehler';
            toast(UPD_TEXT.systemUpdateFailed, 'error');
        } else {
            outEl.textContent = res.output || 'Update gestartet';
            await monitorAptUpgrade(btn, outEl);
            return;
        }
    } catch(e) { toast('Fehler: ' + e.message, 'error'); outEl.textContent = e.message; }
    btn.disabled = false; btn.textContent = UPD_TEXT.installAllUpdates;
}

async function monitorAptUpgrade(btn, outEl) {
    for (let failed = 0; ;) {
        await new Promise(r => setTimeout(r, 2000));
        let res;
        try {
            res = await api('apt-upgrade-status');
            failed = 0;
        } catch (e) { // der Lauf startet PHP und nginx evtl. selbst neu
            if (++failed < 60) continue;
            throw e;
        }
        outEl.textContent = [res.log, res.output].filter(Boolean).join('\n\n') || UPD_TEXT.aptRunning;
        if (!res.running) {
            if (res.ok) toast(UPD_TEXT.updatesInstalled);
            else toast(UPD_TEXT.systemUpdateFailed, 'error');
            await loadUpdates();
            btn.disabled = false;
            btn.textContent = UPD_TEXT.installAllUpdates;
            return;
        }
    }
}

// Last result of the root updater (signature check, install, errors).
function renderUpdaterStatus(app) {
    const warnIcon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
    const box = (title, text) => '<div role="status" style="margin-top:6px;padding:8px 12px;border:1px solid var(--yellow);border-radius:6px;display:flex;gap:8px;align-items:flex-start;color:var(--text)">'
        + '<span style="color:var(--yellow);flex:none;margin-top:2px">' + warnIcon + '</span><span><strong>' + escapeHtml(title) + '</strong> ' + escapeHtml(text) + '</span></div>';
    if (!app.signed_updates) {
        return box(UPD_TEXT.signedMissing, (app.install_dir || '/var/www/server-admin') + '/update.sh');
    }
    const last = app.last;
    if (!last || !last.time) return '';
    const when = new Date(last.time * 1000).toLocaleString();
    if (last.result === 'verify-failed' || last.result === 'error') {
        return box(UPD_TEXT.verifyFailed + ' (' + when + '):', last.message || '');
    }
    return '<div style="display:flex;justify-content:space-between;gap:12px"><span style="color:var(--text3)">' + UPD_TEXT.lastRun + ':</span><span style="text-align:right">' + escapeHtml(when) + ', ' + escapeHtml(last.message || last.result) + '</span></div>';
}

// Poll update-pull-status until the background run has written a result
// (at most 20 minutes). Returns {ok, output} like update-pull.
async function waitForAppUpdate(startedAt) {
    const done = ['ok', 'up-to-date', 'migrated'];
    for (let i = 0; i < 400; i++) {
        await new Promise(r => setTimeout(r, 3000));
        let st;
        try { st = await api('update-pull-status'); } catch (e) { continue; } // PHP-FPM reload
        const last = st && st.last;
        if (!last || last.result === 'running') continue;
        if (last.time < startedAt) continue;
        return { ok: done.includes(last.result), output: last.message || last.result };
    }
    return { ok: false, output: UPD_TEXT.appUpdateTimeout };
}

async function appUpdate(btnEl) {
    const btn = btnEl || null;
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-small"></span> ' + UPD_TEXT.appUpdating;
    }
    try {
        let res = await api('update-pull', 'POST');
        // The updater runs in the background (update.sh --panel): follow its status.
        if (res.ok && res.last && res.last.result === 'running') res = await waitForAppUpdate(res.last.time);
        if (res.ok) { toast(UPD_TEXT.appReloading); setTimeout(() => location.reload(), 1500); }
        else {
            toast(UPD_TEXT.appUpdateFailed + ': ' + (res.output || ''), 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Update';
            }
        }
    } catch(e) {
        toast('Fehler: ' + e.message, 'error');
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Update';
        }
    }
}

async function repoToggle(file, enable, component) {
    try {
        const data = { enable: enable ? '1' : '0' };
        if (file) data.file = file; else data.component = component;
        const res = await api('repo-toggle', 'POST', data);
        if (res.ok) toast(res.output || (enable ? 'Aktiviert' : 'Deaktiviert'));
        else toast([res.error || 'Fehler', res.output].filter(Boolean).join(': '), 'error');
    } catch(e) { toast('Fehler: ' + e.message, 'error'); }
    loadUpdates(); // echten Zustand zeigen
}

// Alias für HTML onclick="repoFix()"
const repoFix = () => repoAddNoSub();

async function repoAddNoSub() {
    try {
        const res = await api('repo-add-nosub', 'POST');
        if (res.ok) { toast('No-Subscription Repository hinzugefügt'); loadUpdates(); }
        else { toast([res.error || 'Fehler', res.output].filter(Boolean).join(': '), 'error'); loadUpdates(); }
    } catch(e) { toast('Fehler: ' + e.message, 'error'); }
}

let _appAutoTimer = null;
let _appAutoDirty = false;
function appAutoUpdateChanged() {
    _appAutoDirty = true;
    const enabled = document.getElementById('appAutoUpdateToggle').checked;
    document.getElementById('appAutoSchedule').style.opacity = enabled ? '1' : '.4';
    document.getElementById('appAutoSchedule').style.pointerEvents = enabled ? 'auto' : 'none';
    clearTimeout(_appAutoTimer);
    _appAutoTimer = setTimeout(() => saveAppAutoUpdate(), 500);
}

async function saveAppAutoUpdate() {
    const enabled = document.getElementById('appAutoUpdateToggle').checked;
    const day = document.getElementById('appAutoDay').value;
    const hour = document.getElementById('appAutoHour').value;
    try {
        const res = await api('app-auto-update-save', 'POST', { enabled: enabled ? '1' : '0', day, hour });
        if (res.ok) {
            _appAutoDirty = false;
            toast(enabled ? 'App Auto-Update gespeichert' : 'App Auto-Update deaktiviert');
            return;
        }
        toast([res.error || 'Fehler', res.output].filter(Boolean).join(': '), 'error');
    } catch(e) { toast('Fehler: ' + e.message, 'error'); }
    _appAutoDirty = false;
    loadUpdates(); // Schalter wieder auf den echten Stand
}

let _autoUpdateTimer = null;
let _autoUpdateDirty = false;
function autoUpdateChanged() {
    _autoUpdateDirty = true;
    const enabled = document.getElementById('autoUpdateToggle').checked;
    document.getElementById('autoUpdateSchedule').style.opacity = enabled ? '1' : '.4';
    document.getElementById('autoUpdateSchedule').style.pointerEvents = enabled ? 'auto' : 'none';
    // Debounce save
    clearTimeout(_autoUpdateTimer);
    _autoUpdateTimer = setTimeout(() => saveAutoUpdate(), 500);
}

async function saveAutoUpdate() {
    const enabled = document.getElementById('autoUpdateToggle').checked;
    const day = document.getElementById('autoUpdateDay').value;
    const hour = document.getElementById('autoUpdateHour').value;
    try {
        const res = await api('auto-update-save', 'POST', { enabled: enabled ? '1' : '0', day, hour });
        if (res.ok) {
            _autoUpdateDirty = false;
            const dayNames = ['täglich','Mo','Di','Mi','Do','Fr','Sa','So'];
            document.getElementById('autoUpdateStatus').textContent = enabled ? dayNames[res.day] + ' ' + String(res.hour).padStart(2,'0') + ':00' : '';
            toast(enabled ? 'Auto-Update gespeichert' : 'Auto-Update deaktiviert');
            return;
        }
        toast([res.error || 'Fehler', res.output].filter(Boolean).join(': '), 'error');
    } catch(e) { toast('Fehler: ' + e.message, 'error'); }
    _autoUpdateDirty = false;
    loadUpdates(); // Schalter wieder auf den echten Stand
}
