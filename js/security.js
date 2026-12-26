/**
 * FloppyOps Lite — Security
 * Security — Port-Scan, Host-Firewall Regeln
 */

const SEC_RISK_COLORS = { critical: 'var(--red)', high: '#f39a4f', medium: 'var(--yellow)', low: 'var(--blue)' };

async function loadSecScan() {
    const sp = `<div style="display:flex;align-items:center;justify-content:center;gap:8px;padding:14px"><span style="width:14px;height:14px;border:2px solid var(--border-subtle);border-top-color:var(--accent);border-radius:50%;animation:spin .6s linear infinite;flex-shrink:0"></span><span style="color:var(--text3)">${T.sec_scanning}</span></div>`;
    ['secSummary','secPortList','secFwStatus'].forEach(id => { const e = document.getElementById(id); if (e) e.innerHTML = sp; });
    const d = await apiSafe('sec-scan');
    if (!d.ok) { ['secSummary','secPortList','secFwStatus'].forEach(id => showLoadError(id, d)); return; }
    const s = d.summary;

    // Badge
    const badge = document.getElementById('secBadge');
    if (s.risky_ports > 0) { badge.textContent = s.risky_ports; badge.style.display = ''; }
    else badge.style.display = 'none';
    document.getElementById('secRiskCount').textContent = s.risky_ports;

    // Summary cards
    const fwColor = d.firewall_unknown ? 'var(--text3)' : s.fw_active ? 'var(--green)' : 'var(--red)';
    const fwText = d.firewall_unknown ? '?' : s.fw_active ? T.sec_fw_enabled : T.sec_fw_disabled;
    document.getElementById('secSummary').innerHTML = `
        <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px;text-align:center">
            <div style="font-size:1.3rem;font-weight:600;color:var(--text)">${s.total_ports}</div>
            <div style="font-size:.8rem;color:var(--text3)">${T.sec_total_ports}</div>
        </div>
        <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px;text-align:center">
            <div style="font-size:1.3rem;font-weight:600;color:var(--yellow)">${s.external_ports}</div>
            <div style="font-size:.8rem;color:var(--text3)">${T.sec_external}</div>
        </div>
        <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px;text-align:center">
            <div style="font-size:1.3rem;font-weight:600;color:${s.risky_ports > 0 ? 'var(--red)' : 'var(--green)'}">${s.risky_ports}</div>
            <div style="font-size:.8rem;color:var(--text3)">${T.sec_risky_ports}</div>
        </div>
        <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px;text-align:center">
            <div style="font-size:1.3rem;font-weight:600;color:${fwColor}">${fwText}</div>
            <div style="font-size:.8rem;color:var(--text3)">${T.sec_pve_firewall}</div>
        </div>`;

    // Port list
    if (d.ports.length === 0) {
        document.getElementById('secPortList').innerHTML = `<div style="padding:14px;color:var(--text3);text-align:center">${T.sec_no_risks}</div>`;
    } else {
        let html = '<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid var(--border-subtle)">'
            + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_port}</th>`
            + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_service}</th>`
            + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_process}</th>`
            + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_address}</th>`
            + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_risk}</th>`
            + `<th style="padding:8px 12px;text-align:right;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_action}</th>`
            + '</tr></thead><tbody>';
        d.ports.forEach(p => {
            const riskBadge = p.risk
                ? `<span style="color:${SEC_RISK_COLORS[p.risk]};border:1px solid ${SEC_RISK_COLORS[p.risk]};padding:0 6px;border-radius:6px;font-size:.8rem;font-weight:500;white-space:nowrap">${T['sec_risk_' + p.risk]}</span>`
                : (p.external ? `<span style="color:var(--text3);font-size:.8rem">—</span>` : `<span style="color:var(--green);font-size:.8rem">${T.sec_safe}</span>`);
            const addrBadge = p.external
                ? `<span style="color:var(--yellow);font-size:.8rem">${escapeHtml(p.addr)}</span>`
                : `<span style="color:var(--green);font-size:.8rem">${escapeHtml(p.addr)}</span>`;
            const blockBtn = p.risk
                ? `<button class="btn btn-sm btn-red" onclick="secBlockPort(${p.port},'${escapeJsArg(p.service)}')" style="padding:2px 8px;font-size:.8rem">${T.sec_blocked}</button>`
                : '';
            html += `<tr style="border-bottom:1px solid var(--border-subtle)">
                <td style="padding:6px 12px;font-family:var(--mono);font-weight:600">${p.port}</td>
                <td style="padding:6px 12px">${escapeHtml(p.service)}</td>
                <td style="padding:6px 12px;color:var(--text3)">${escapeHtml(p.process)}</td>
                <td style="padding:6px 12px">${addrBadge}</td>
                <td style="padding:6px 12px">${riskBadge}</td>
                <td style="padding:6px 12px;text-align:right">${blockBtn}</td>
            </tr>`;
        });
        html += '</tbody></table>';
        document.getElementById('secPortList').innerHTML = html;
    }

    // Firewall status
    if (d.firewall_unknown) { // kein Einschalten anbieten, wenn der Zustand unbekannt ist
        showLoadError('secFwStatus', { error: 'Proxmox' });
        document.getElementById('secAccessToggles').innerHTML = '';
        return;
    }
    const fw = d.firewall;
    const dot = (on) => `<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${on ? 'var(--green)' : 'var(--red)'};margin-right:6px"></span>`;
    const policyBadge = fw.dc_enabled ? `<span style="background:rgba(255,255,255,.06);padding:1px 8px;border-radius:4px;font-size:.8rem;font-family:var(--mono);margin-left:6px">Input: ${escapeHtml(fw.dc_policy_in || 'ACCEPT')}</span>` : '';
    const pvePublic = fw.pve_public_8006 || { enabled: false };
    const appPublic = fw.lite_app_public || { enabled: false, host: '' };
    document.getElementById('secFwStatus').innerHTML = `
        <div style="display:flex;gap:24px;align-items:center;flex-wrap:wrap">
            <div style="display:flex;align-items:center;gap:12px">
                <div>${dot(fw.dc_enabled)}${T.sec_dc_level}: <strong>${fw.dc_enabled ? T.sec_fw_enabled : T.sec_fw_disabled}</strong>${policyBadge}</div>
                ${!fw.dc_enabled ? `<button class="btn btn-sm btn-green" onclick="secEnableFw('dc')" style="padding:2px 10px;font-size:.8rem">${T.sec_fw_enable}</button>` : ''}
            </div>
            <div style="display:flex;align-items:center;gap:12px">
                <div>${dot(fw.node_enabled)}${T.sec_node_level} (${escapeHtml(fw.node)}): <strong>${fw.node_enabled ? T.sec_fw_enabled : T.sec_fw_disabled}</strong></div>
                ${fw.dc_enabled && !fw.node_enabled ? `<button class="btn btn-sm btn-green" onclick="secEnableFw('node')" style="padding:2px 10px;font-size:.8rem">${T.sec_fw_enable}</button>` : ''}
            </div>
        </div>`;
    document.getElementById('secAccessToggles').innerHTML = `
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px">
            <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px">
                    <div>
                        <div style="font-size:.8rem;font-weight:600">${T.sec_pve_public_title}</div>
                        <div style="font-size:.8rem;color:var(--text3);margin-top:3px">${T.sec_pve_public_desc}</div>
                    </div>
                    <button class="btn btn-sm ${pvePublic.enabled ? '' : 'btn-green'}" onclick="secTogglePvePublic(${pvePublic.enabled ? 0 : 1})">${pvePublic.enabled ? T.sec_public_disable : T.sec_public_enable}</button>
                </div>
                <div style="margin-top:10px;font-size:.8rem;color:${pvePublic.enabled ? 'var(--yellow)' : 'var(--text3)'}">${dot(pvePublic.enabled)}${pvePublic.enabled ? T.sec_public_enabled : T.sec_public_disabled}</div>
            </div>
            <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:12px 14px">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px">
                    <div>
                        <div style="font-size:.8rem;font-weight:600">${T.sec_app_public_title}</div>
                        <div style="font-size:.8rem;color:var(--text3);margin-top:3px">${T.sec_app_public_desc}${appPublic.host ? ' (' + escapeHtml(appPublic.host) + ')' : ''}</div>
                    </div>
                    <button class="btn btn-sm ${appPublic.enabled ? '' : 'btn-green'}" onclick="secToggleAppPublic(${appPublic.enabled ? 0 : 1})">${appPublic.enabled ? T.sec_public_disable : T.sec_public_enable}</button>
                </div>
                <div style="margin-top:10px;font-size:.8rem;color:${appPublic.enabled ? 'var(--green)' : 'var(--text3)'}">${dot(appPublic.enabled)}${appPublic.enabled ? T.sec_public_enabled : T.sec_public_disabled}</div>
            </div>
        </div>`;
}

async function loadSecFwRules() {
    const rl = document.getElementById('secRuleList');
    if (rl) rl.innerHTML = `<div style="display:flex;align-items:center;justify-content:center;gap:8px;padding:14px"><span style="width:14px;height:14px;border:2px solid var(--border-subtle);border-top-color:var(--accent);border-radius:50%;animation:spin .6s linear infinite;flex-shrink:0"></span><span style="color:var(--text3)">${T.loading}</span></div>`;
    const d = await apiSafe('sec-fw-rules');
    if (!d.ok) { showLoadError('secRuleList', d); return; }
    const all = [
        ...d.node_rules.map(r => ({...r, _level: 'node'})),
        ...d.cluster_rules.map(r => ({...r, _level: 'dc'}))
    ];
    if (all.length === 0) {
        document.getElementById('secRuleList').innerHTML = `<div style="padding:14px;color:var(--text3);text-align:center;font-size:.8rem">${T.sec_no_rules}</div>`;
        return;
    }
    let html = '<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid var(--border-subtle)">'
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">#</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_action}</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_rule_type}</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_rule_dport}</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_rule_source}</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">${T.sec_rule_comment}</th>`
        + `<th style="padding:8px 12px;text-align:left;font-size:.8rem;color:var(--text3);font-weight:600">Level</th>`
        + `<th style="padding:8px 12px;text-align:right;font-size:.8rem;color:var(--text3);font-weight:600"></th>`
        + '</tr></thead><tbody>';
    all.forEach(r => {
        const actionColor = r.action === 'ACCEPT' ? 'var(--green)' : r.action === 'DROP' ? 'var(--red)' : 'var(--yellow)';
        const levelBadge = r._level === 'dc'
            ? '<span style="background:var(--border-subtle);color:var(--text3);padding:1px 6px;border-radius:3px;font-size:.8rem">DC</span>'
            : '<span style="background:rgba(255,255,255,.06);color:var(--text3);padding:1px 6px;border-radius:3px;font-size:.8rem">Node</span>';
        html += `<tr style="border-bottom:1px solid var(--border-subtle)">
            <td style="padding:6px 12px;color:var(--text3)">${r.pos ?? ''}</td>
            <td style="padding:6px 12px;font-weight:600;color:${actionColor}">${escapeHtml(r.action ?? '')}</td>
            <td style="padding:6px 12px">${escapeHtml(r.type ?? '')}</td>
            <td style="padding:6px 12px;font-family:var(--mono)">${escapeHtml(r.dport ?? '*')}</td>
            <td style="padding:6px 12px;font-family:var(--mono)">${escapeHtml(r.source ?? '*')}</td>
            <td style="padding:6px 12px;color:var(--text3);font-size:.8rem">${escapeHtml(r.comment ?? '')}</td>
            <td style="padding:6px 12px">${levelBadge}</td>
            <td style="padding:6px 12px;text-align:right">
                <button class="btn btn-sm btn-red" onclick="secDeleteRule(${r.pos},'${r._level}','${escapeJsArg(r.digest || '')}')" style="padding:1px 6px;font-size:.8rem" title="${T.sec_delete_rule}">
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg>
                </button>
            </td>
        </tr>`;
    });
    html += '</tbody></table>';
    document.getElementById('secRuleList').innerHTML = html;
}

async function secBlockPort(port, service) {
    const msg = T.sec_block_confirm.replace('%d', port).replace('%s', escapeHtml(service));
    if (!await appConfirm(T.sec_block_port, msg)) return;
    const d = await apiSafe('sec-fw-block', 'POST', { port });
    if (d.ok) { loadSecScan(); loadSecFwRules(); }
    else toast(apiErrorText(d), 'error');
}

async function secEnableFw(level) {
    const plan = await apiSafe('sec-fw-enable-plan');
    if (!plan.ok) { toast(apiErrorText(plan), 'error'); return; }
    const ports = l => l.map(p => p.port + '/' + p.proto).join(', ') || '—';
    const msg = `<p>${T.sec_fw_enable_warn}</p>
        <p style="margin-top:10px"><strong>${T.sec_fw_plan_open}</strong><br><span style="font-family:var(--mono)">${ports(plan.open)}</span></p>
        ${plan.blocked.length ? `<p style="margin-top:10px"><strong>${T.sec_fw_plan_blocked}</strong><br><span style="font-family:var(--mono)">${ports(plan.blocked)}</span></p>` : ''}
        ${level === 'dc' && plan.guests.length ? `<p style="margin-top:10px"><strong>${T.sec_fw_plan_guests}</strong> ${plan.guests.join(', ')}</p>` : ''}`;
    if (!await appConfirm(T.sec_fw_enable, msg, 'warning')) return;
    const d = await apiSafe('sec-fw-enable', 'POST', { level });
    if (d.ok) { loadSecScan(); loadSecFwRules(); }
    else { toast(apiErrorText(d), 'error'); loadSecFwRules(); }
}

async function secDeleteRule(pos, level, digest) {
    if (!await appConfirm(T.sec_delete_rule, T.sec_delete_rule_confirm)) return;
    const d = await apiSafe('sec-fw-delete-rule', 'POST', { pos, level, digest });
    if (!d.ok) toast(apiErrorText(d), 'error');
    loadSecFwRules();
}

async function secTogglePvePublic(enable) {
    const msg = enable ? T.sec_pve_public_enable_warn : T.sec_pve_public_disable_warn;
    if (!await appConfirm(T.sec_pve_public_title, msg, enable ? 'warning' : 'danger')) return;
    const d = await apiSafe('sec-pve-public-toggle', 'POST', { enable: enable ? '1' : '0' });
    if (!d.ok) toast(apiErrorText(d), 'error');
    loadSecScan(); loadSecFwRules();
}

async function secToggleAppPublic(enable) {
    const msg = enable ? T.sec_app_public_enable_warn : T.sec_app_public_disable_warn;
    if (!await appConfirm(T.sec_app_public_title, msg, enable ? 'warning' : 'danger')) return;
    let d = await apiSafe('sec-app-public-toggle', 'POST', { enable: enable ? '1' : '0' });
    if (d.need_list) { // keine gemerkte Liste, oder die eigene Adresse fehlt darin
        const allow = await appPrompt(T.sec_app_public_title, T.sec_app_public_list, d.suggest.join(', '));
        if (!allow) return;
        d = await apiSafe('sec-app-public-toggle', 'POST', { enable: '0', allow });
    }
    if (!d.ok) toast(apiErrorText(d), 'error');
    loadSecScan();
}

function secApplyDefaults() { openModal('secDefaultsModal'); }
async function secApplyDefaultsConfirm() {
    const selected = [];
    document.querySelectorAll('.sec-def-cb').forEach(cb => {
        if (cb.checked) selected.push(parseInt(cb.dataset.idx));
    });
    if (selected.length === 0) { closeModal('secDefaultsModal'); return; }
    closeModal('secDefaultsModal');
    const d = await apiSafe('sec-fw-defaults', 'POST', { selected: JSON.stringify(selected) });
    if (d.ok) { loadSecScan(); loadSecFwRules(); }
    else { toast(apiErrorText(d), 'error'); loadSecFwRules(); }
}

function secAddRuleModal() { openModal('secRuleModal'); }
let _secSaving = false;
async function secSaveRule() {
    if (_secSaving) return; // Doppelklick
    _secSaving = true;
    const d = await apiSafe('sec-fw-add-rule', 'POST', {
        rule_action: document.getElementById('sarAction').value,
        type: document.getElementById('sarType').value,
        dport: document.getElementById('sarDport').value,
        proto: document.getElementById('sarProto').value,
        source: document.getElementById('sarSource').value,
        comment: document.getElementById('sarComment').value,
        level: document.getElementById('sarLevel').value
    });
    _secSaving = false;
    if (d.ok) { closeModal('secRuleModal'); loadSecScan(); loadSecFwRules(); }
    else toast(d.error || 'Fehler', 'error');
}
