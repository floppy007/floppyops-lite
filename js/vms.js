/**
 * FloppyOps Lite — VMs & Container
 * VMs & Container — Liste, Clone, Start/Stop
 */

let _pveVms = [];

async function loadDashboardVms() {
    try {
        const d = await apiSafe('pve-vms');
        if (!d.ok) { // eine schon gezeigte Liste stehen lassen
            if (!document.querySelector('#dashVmList table')) showLoadError('dashVmList', d);
            return;
        }
        _pveVms = d.vms;
        document.getElementById('pveVmCount').textContent = d.vms.length;
        const el = document.getElementById('dashVmList');
        if (!d.vms.length) { el.innerHTML = '<span style="color:var(--text3)">Keine VMs/CTs</span>'; return; }

        const running = d.vms.filter(v => v.status === 'running').length;
        const stopped = d.vms.length - running;

        let html = '<div style="display:flex;gap:12px;margin-bottom:8px;font-size:.8rem">';
        html += '<span style="color:var(--green)">' + running + ' running</span>';
        html += '<span style="color:var(--text3)">' + stopped + ' stopped</span>';
        html += '</div>';
        html += '<table style="width:100%;border-collapse:collapse;font-size:.8rem">';
        html += '<thead><tr style="border-bottom:1px solid var(--border-subtle)">';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">Status</th>';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">VMID</th>';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">Name</th>';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">Typ</th>';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">vCPU</th>';
        html += '<th style="text-align:left;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600">RAM</th>';
        html += '<th style="text-align:right;padding:4px 6px;font-size:.8rem;color:var(--text3);font-weight:600"></th>';
        html += '</tr></thead><tbody>';
        d.vms.sort((a, b) => a.vmid - b.vmid).forEach(v => {
            const isUp = v.status === 'running';
            const dot = isUp ? 'var(--green)' : 'var(--text3)';
            const typeC = v.type === 'qemu' ? 'var(--text2)' : 'var(--blue)';
            const typeL = v.type === 'qemu' ? 'VM' : 'CT';
            const memPct = v.mem > 0 ? Math.round(v.mem_used / v.mem * 100) : 0;
            html += '<tr style="border-bottom:1px solid var(--border-subtle)">';
            html += '<td style="padding:5px 6px"><span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:' + dot + '"></span></td>';
            html += '<td style="padding:5px 6px;font-family:var(--mono);font-weight:600">' + v.vmid + '</td>';
            html += '<td style="padding:5px 6px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + escapeHtml(v.name || '—') + '</td>';
            html += '<td style="padding:5px 6px"><span style="font-size:.8rem;padding:1px 5px;border-radius:3px;background:rgba(' + (v.type==='qemu'?'168,85,247':'64,196,255') + ',.08);color:' + typeC + '">' + typeL + '</span></td>';
            html += '<td style="padding:5px 6px;font-family:var(--mono);font-size:.8rem;color:var(--text2)">' + v.cpus + '</td>';
            html += '<td style="padding:5px 6px;font-family:var(--mono);font-size:.8rem;color:var(--text2)">' + (isUp ? fmtBytes(v.mem_used) + ' <span style="color:var(--text3)">/ ' + fmtBytes(v.mem) + '</span>' : fmtBytes(v.mem)) + '</td>';
            html += '<td style="padding:5px 6px;text-align:right;white-space:nowrap">';
            if (isUp) {
                html += '<button class="btn btn-sm btn-red" onclick="pveVmAction(' + v.vmid + ',\'' + escapeJsArg(v.type) + '\',\'stop\')" style="padding:1px 5px;font-size:.8rem" title="Stop">Stop</button> ';
                html += '<button class="btn btn-sm" onclick="pveVmAction(' + v.vmid + ',\'' + escapeJsArg(v.type) + '\',\'restart\')" style="padding:1px 5px;font-size:.8rem" title="Restart">Restart</button>';
            } else {
                html += '<button class="btn btn-sm btn-green" onclick="pveVmAction(' + v.vmid + ',\'' + escapeJsArg(v.type) + '\',\'start\')" style="padding:1px 5px;font-size:.8rem" title="Start">Start</button>';
            }
            html += '</td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    } catch (e) { }
}

async function pveVmAction(vmid, type, action) {
    if (action !== 'start') {
        const label = (type === 'qemu' ? 'VM ' : 'CT ') + vmid;
        if (!await appConfirm(label, action === 'stop' ? T.vm_stop_confirm : T.vm_restart_confirm)) return;
    }
    toast(action + ' ' + vmid + '...');
    try {
        const res = await api('pve-control', 'POST', { vmid, type, action });
        if (res.ok) {
            toast(vmid + ' → ' + action + ' OK');
            setTimeout(loadDashboardVms, 2000);
        } else {
            toast(res.error || 'Fehler', 'error');
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}
