/**
 * FloppyOps Lite — WireGuard
 * WireGuard — VPN Tunnels, Traffic-Graph, Wizard
 */

// ── WireGuard Live-Traffic Chart ─────────────────────
const WG_MAX_POINTS = 60;
let wgChart = null;
let wgLastBytes = null;
let wgGraphTimer = null;
let wgPollCount = 0;
let wgStatusTimer = null;
let _wgStatusCache = [];
let _wgLxcLastRoutes = '';

function fmtSpeed(b) {
    if (b < 1024) return b.toFixed(0) + ' B/s';
    if (b < 1048576) return (b / 1024).toFixed(1) + ' KB/s';
    return (b / 1048576).toFixed(2) + ' MB/s';
}

function initWgChart() {
    if (wgChart) return;
    const canvas = document.getElementById('wgCanvas');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');

    // Flat fills, no gradients: RX leads in a light neutral, TX sits quieter
    const rxFill = 'rgba(200,203,210,.07)';
    const txFill = 'rgba(200,203,210,0)';

    wgChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: Array(WG_MAX_POINTS).fill(''),
            datasets: [
                {
                    label: 'RX',
                    data: Array(WG_MAX_POINTS).fill(0),
                    borderColor: 'rgba(225,227,231,1)',
                    backgroundColor: rxFill,
                    borderWidth: 1.5,
                    fill: true,
                    tension: .35,
                    pointRadius: 0,
                    pointHitRadius: 0,
                },
                {
                    label: 'TX',
                    data: Array(WG_MAX_POINTS).fill(0),
                    borderColor: 'rgba(200,203,210,.45)',
                    backgroundColor: txFill,
                    borderWidth: 1.5,
                    fill: true,
                    tension: .35,
                    pointRadius: 0,
                    pointHitRadius: 0,
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 400, easing: 'easeOutQuart' },
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#1c1d21',
                    titleColor: '#a8abb2',
                    bodyColor: '#ededef',
                    borderColor: 'rgba(255,255,255,.06)',
                    borderWidth: 1,
                    titleFont: { family: 'ui-monospace, SFMono-Regular, "DejaVu Sans Mono", Menlo, Consolas, monospace', size: 12 },
                    bodyFont: { family: 'ui-monospace, SFMono-Regular, "DejaVu Sans Mono", Menlo, Consolas, monospace', size: 12 },
                    padding: 8,
                    displayColors: true,
                    callbacks: {
                        title: () => '',
                        label: (c) => c.dataset.label + ': ' + fmtSpeed(c.raw)
                    }
                }
            },
            scales: {
                x: { display: false },
                y: {
                    display: true,
                    position: 'right',
                    beginAtZero: true,
                    grid: { color: 'rgba(255,255,255,.03)', drawBorder: false },
                    border: { display: false },
                    ticks: {
                        color: '#8d9199',
                        font: { family: 'ui-monospace, SFMono-Regular, "DejaVu Sans Mono", Menlo, Consolas, monospace', size: 12 },
                        maxTicksLimit: 4,
                        callback: (v) => fmtSpeed(v)
                    }
                }
            }
        }
    });
}

async function pollWgTraffic() {
    try {
        const data = await api('wg-status');
        if (!data.length) return;

        let totalRx = 0, totalTx = 0;
        data.forEach(iface => {
            iface.peers.forEach(p => { totalRx += p.rx_bytes; totalTx += p.tx_bytes; });
        });

        if (wgLastBytes !== null) {
            const elapsed = wgPollCount <= 1 ? 2 : 5;
            const dRx = Math.max(0, totalRx - wgLastBytes.rx) / elapsed;
            const dTx = Math.max(0, totalTx - wgLastBytes.tx) / elapsed;

            document.getElementById('wgGraphRx').textContent = fmtSpeed(dRx);
            document.getElementById('wgGraphTx').textContent = fmtSpeed(dTx);

            if (wgChart) {
                wgChart.data.datasets[0].data.push(dRx);
                wgChart.data.datasets[1].data.push(dTx);
                wgChart.data.labels.push('');
                if (wgChart.data.labels.length > WG_MAX_POINTS) {
                    wgChart.data.labels.shift();
                    wgChart.data.datasets[0].data.shift();
                    wgChart.data.datasets[1].data.shift();
                }
                wgChart.update('none');
                // Re-enable animation after first fast polls
                if (wgPollCount > 2) wgChart.options.animation.duration = 400;
            }
        }
        wgLastBytes = { rx: totalRx, tx: totalTx };
        wgPollCount++;
    } catch (e) {
    }
}

function startWgGraph() {
    if (wgGraphTimer) return;
    // Platzhalter: verhindert einen zweiten Start und lässt stopWgGraph() auch
    // die Anlaufphase abbrechen
    const start = wgGraphTimer = setTimeout(() => {
        pollWgTraffic();
        if (wgGraphTimer === start) wgGraphTimer = pollEvery(pollWgTraffic, 5000);
    }, 2000);
    initWgChart();
    wgPollCount = 0;
    wgLastBytes = null;
    // Fast start: poll immediately, then at 2s, then every 5s
    pollWgTraffic();
    // Auto-refresh peer status every 10s
    if (!wgStatusTimer) {
        wgStatusTimer = pollEvery(loadWg, 10000);
    }
}

function stopWgGraph() {
    if (wgGraphTimer) { clearInterval(wgGraphTimer); wgGraphTimer = null; }
    if (wgStatusTimer) { clearInterval(wgStatusTimer); wgStatusTimer = null; }
}

// ── WireGuard Tunnel-Verwaltung ─────────────────────
async function loadWg() {
    try {
        const data = await api('wg-status');
        _wgStatusCache = Array.isArray(data) ? data : [];
        document.getElementById('wgCount').textContent = data.length;
        const grid = document.getElementById('wgGrid');
        grid.innerHTML = '';

        if (data.length === 0) {
            grid.innerHTML = '<div class="empty">Keine WireGuard-Interfaces gefunden</div>';
            return;
        }

        data.forEach(iface => {
            const statusTag = iface.active
                ? '<span class="tag tag-green">Aktiv</span>'
                : '<span class="tag tag-red">Inaktiv</span>';
            const bootTag = iface.enabled
                ? '<span class="tag tag-green" title="Startet beim Booten">Autostart an</span>'
                : '<span class="tag tag-muted" title="Startet nicht beim Booten">Autostart aus</span>';

            let peersHtml = '';
            if (iface.peers.length > 0) {
                peersHtml = iface.peers.map(p => {
                    let handshakeText = 'Nie';
                    let handshakeTag = 'tag-red';
                    if (p.from_config) {
                        handshakeText = 'Config';
                        handshakeTag = 'tag-muted';
                    } else if (p.handshake_ago !== null) {
                        if (p.handshake_ago < 180) {
                            handshakeText = p.handshake_ago + 's';
                            handshakeTag = 'tag-green';
                        } else if (p.handshake_ago < 600) {
                            handshakeText = Math.round(p.handshake_ago / 60) + 'min';
                            handshakeTag = 'tag-yellow';
                        } else {
                            handshakeText = Math.round(p.handshake_ago / 60) + 'min';
                            handshakeTag = 'tag-red';
                        }
                    }
                    const vpnIp = (p.allowed_ips || '').split(',').map(s => s.trim()).find(s => s.endsWith('/32'))?.replace('/32','')
                        || (p.allowed_ips || '').split(',')[0]?.trim().split('/')[0] || '';
                    return `
                    <div style="display:grid;grid-template-columns:100px 110px 140px 160px 70px 110px 160px auto;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid var(--border-subtle)">
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Peer</div>
                            <div style="font-size:.82rem;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${escapeHtml(p.name || '')}">${p.name ? escapeHtml(p.name) : '<span style="color:var(--text3)">---</span>'}</div>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">VPN IP</div>
                            <div style="font-family:var(--mono);font-size:.8rem;color:var(--accent)">${vpnIp ? escapeHtml(vpnIp) : '---'}</div>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Endpoint</div>
                            <div style="font-family:var(--mono);font-size:.8rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${escapeHtml(p.endpoint || '')}">${p.endpoint ? escapeHtml(p.endpoint) : '<span style="color:var(--text3)">---</span>'}</div>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Allowed IPs</div>
                            <div style="font-family:var(--mono);font-size:.8rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${escapeHtml(p.allowed_ips)}">${escapeHtml(p.allowed_ips)}</div>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Status</div>
                            <span class="tag ${handshakeTag}">${handshakeText}</span>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Transfer</div>
                            <div style="font-family:var(--mono);font-size:.8rem;color:var(--text2)">
                                <span style="color:var(--green)">&darr;</span>${fmtBytes(p.rx_bytes)}
                                <span style="color:var(--blue)">&uarr;</span>${fmtBytes(p.tx_bytes)}
                            </div>
                        </div>
                        <div>
                            <div style="font-size:.8rem;color:var(--text3);margin-bottom:2px">Public Key</div>
                            <div style="font-family:var(--mono);font-size:.8rem;color:var(--text3);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:pointer" title="${escapeHtml(p.public_key)}" onclick="navigator.clipboard.writeText('${escapeJsArg(p.public_key)}');toast('Key kopiert')">${escapeHtml(p.public_key.substring(0,20))}...</div>
                        </div>
                        <div style="display:flex;gap:4px;justify-content:flex-end">
                            <button class="btn btn-sm" onclick="wgEditPeerOpen('${escapeJsArg(iface.name)}','${escapeJsArg(p.public_key)}')" title="Peer bearbeiten" style="padding:2px 6px">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                            </button>
                            <button class="btn btn-sm" onclick="wgDownloadConf('${escapeJsArg(iface.name)}','${escapeJsArg(p.public_key)}')" title=".conf" style="padding:2px 6px;font-size:.8rem">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                .conf
                            </button>
                            <button class="btn btn-sm" onclick="wgDownloadPeerScript('${escapeJsArg(iface.name)}','${escapeJsArg(p.public_key)}')" title=".sh" style="padding:2px 6px;font-size:.8rem">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                .sh
                            </button>
                            <button class="btn btn-sm btn-red" onclick="wgRemovePeer('${escapeJsArg(iface.name)}','${escapeJsArg(p.public_key)}')" title="${T.remove_peer}" style="padding:2px 6px">
                                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg>
                            </button>
                        </div>
                    </div>`;
                }).join('');
            } else {
                peersHtml = '<div style="color:var(--text3);font-size:.82rem;padding:8px 0">Keine Peers konfiguriert</div>';
            }

            const addr = iface.address || '';
            const gateway = addr ? addr.split('/')[0] : '';
            const subnet = addr || '';
            const pubShort = iface.public_key ? iface.public_key.substring(0,16) + '...' : '---';

            grid.innerHTML += `
                <div class="jail-card">
                    <div class="jail-header">
                        <div class="jail-name">
                            ${statusTag}
                            ${bootTag}
                            <span style="font-family:var(--mono);font-size:.95rem">${escapeHtml(iface.name)}</span>
                        </div>
                        <div style="display:flex;gap:6px;align-items:center">
                            <button class="btn btn-sm btn-green" onclick="wgAddPeerOpen('${escapeJsArg(iface.name)}')" title="${T.add_peer}">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                                + Peer
                            </button>
                            <button class="btn btn-sm" onclick="showWgConfig('${escapeJsArg(iface.name)}')" title="${T.show_config}">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                Config
                            </button>
                            <button class="btn btn-sm" onclick="wgShowLogs('${escapeJsArg(iface.name)}')" title="Logs">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                                Logs
                            </button>
                            ${iface.active ? `
                                <button class="btn btn-sm btn-red" onclick="wgControlAsk('${escapeJsArg(iface.name)}','stop')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="6" width="12" height="12" rx="1"/></svg>
                                    Stop
                                </button>
                                <button class="btn btn-sm" onclick="wgControlAsk('${escapeJsArg(iface.name)}','restart')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                                    Restart
                                </button>
                            ` : `
                                <button class="btn btn-sm btn-green" onclick="wgControl('${escapeJsArg(iface.name)}','start')">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                                    Start
                                </button>
                            `}
                            <button class="btn btn-sm ${iface.enabled ? 'btn-green' : ''}" onclick="wgSetAutostart('${escapeJsArg(iface.name)}', ${iface.enabled ? 'false' : 'true'})">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V8l5-5h11a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                                ${iface.enabled ? 'Autostart aktiv' : 'Autostart an'}
                            </button>
                            <button class="btn btn-sm btn-red" onclick="wgDelete('${escapeJsArg(iface.name)}')">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                ${T.delete_tunnel}
                            </button>
                        </div>
                    </div>
                    <div style="display:flex;gap:20px;padding:8px 20px;background:rgba(0,0,0,.15);border-bottom:1px solid var(--border-subtle);font-size:.8rem;flex-wrap:wrap">
                        <div><span style="color:var(--text3)">VPN-Netz:</span> <span style="font-family:var(--mono);color:var(--accent)">${subnet ? escapeHtml(subnet) : '---'}</span></div>
                        <div><span style="color:var(--text3)">Gateway:</span> <span style="font-family:var(--mono)">${gateway ? escapeHtml(gateway) : '---'}</span></div>
                        <div><span style="color:var(--text3)">Port:</span> <span style="font-family:var(--mono)">${iface.listen_port ? escapeHtml(String(iface.listen_port)) : 'random'}</span></div>
                        <div><span style="color:var(--text3)">Autostart:</span> <span style="font-family:var(--mono)">${iface.boot_status ? escapeHtml(iface.boot_status) : 'unknown'}</span></div>
                        <div><span style="color:var(--text3)">Public Key:</span> <span style="font-family:var(--mono);font-size:.8rem;cursor:pointer;color:var(--text3)" title="${escapeHtml(iface.public_key || '')}" onclick="navigator.clipboard.writeText('${escapeJsArg(iface.public_key || '')}');toast('Key kopiert')">${escapeHtml(pubShort)}</span></div>
                        <div><span style="color:var(--text3)">Peers:</span> <span style="font-family:var(--mono)">${iface.peers.length}</span></div>
                    </div>
                    <div class="jail-body">
                        ${peersHtml}
                    </div>
                </div>`;
        });

        // Show restart banner if any interface has pending config changes
        const needsRestart = data.find(i => i.needs_restart);
        if (needsRestart) {
            wgShowRestartBanner(needsRestart.name, needsRestart.name + ': Config seit dem letzten Start geändert. Neustart empfohlen.');
        } else {
            const banner = document.getElementById('wgRestartBanner');
            if (banner) banner.style.display = 'none';
        }
    } catch (e) {
    }
}

function wgSuggestedReachabilityRoutes(ifaceName) {
    const iface = (_wgStatusCache || []).find(x => x.name === ifaceName);
    if (!iface) return [];
    const routes = new Set();
    (iface.peers || []).forEach(peer => {
        String(peer.allowed_ips || '')
            .split(',')
            .map(s => s.trim())
            .forEach(route => {
                if (!route || route.endsWith('/32')) return;
                routes.add(route);
            });
    });
    return Array.from(routes);
}

function wgOpenLxcRouteModal() {
    const ifaceOptions = (_wgStatusCache || []).map(iface =>
        `<option value="${escapeHtml(iface.name)}">${escapeHtml(iface.name)}${iface.address ? ' - ' + escapeHtml(iface.address) : ''}</option>`
    ).join('');
    const firstIface = (_wgStatusCache[0] || {}).name || '';
    const presetRoutes = wgSuggestedReachabilityRoutes(firstIface).join(', ');
    _wgLxcLastRoutes = presetRoutes;

    document.getElementById('wgLxcRouteBody').innerHTML = `
        <div style="background:var(--bg2);border:1px solid var(--border-subtle);border-radius:6px;padding:10px 12px;margin-bottom:14px;font-size:.8rem;color:var(--text2);line-height:1.6">
            Prüft laufende LXC-Container auf fehlende Rückrouten für Tunnel-Netze und trägt die Routen auf Wunsch direkt in <span style="font-family:var(--mono)">/etc/network/interfaces</span> ein.
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">WireGuard Interface</label>
                <select class="form-input" id="wgLxcIface" onchange="wgLxcRoutesUsePreset()">${ifaceOptions || '<option value="">Kein Interface</option>'}</select>
            </div>
            <div class="form-group">
                <label class="form-label">Persistenz</label>
                <label class="form-check" style="margin-top:10px">
                    <input type="checkbox" id="wgLxcPersist" checked>
                    Route dauerhaft in /etc/network/interfaces eintragen
                </label>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label">Tunnel-Zielnetze</label>
            <input class="form-input" id="wgLxcRoutes" value="${escapeHtml(presetRoutes)}" placeholder="10.10.20.0/24, 192.168.10.0/24">
            <div class="form-hint">Netze, für die CTs eine Rückroute über ihr internes Interface brauchen.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:12px">
            <button class="btn btn-sm" onclick="wgLxcRoutesUsePreset()">Tunnel-Routen übernehmen</button>
            <button class="btn btn-sm btn-accent" onclick="wgScanLxcRoutes()">LXC-Check starten</button>
        </div>
        <div id="wgLxcRouteResults" style="font-size:.8rem;color:var(--text3)">Noch kein Check gelaufen.</div>
    `;
    openModal('wgLxcRouteModal');
}

function wgLxcRoutesUsePreset() {
    const iface = document.getElementById('wgLxcIface')?.value || '';
    const routes = wgSuggestedReachabilityRoutes(iface).join(', ');
    document.getElementById('wgLxcRoutes').value = routes;
    _wgLxcLastRoutes = routes;
}

function wgRenderLxcRouteResults(containers, routes) {
    const box = document.getElementById('wgLxcRouteResults');
    if (!containers.length) {
        box.innerHTML = '<div class="empty">Keine laufenden LXC-Container gefunden</div>';
        return;
    }

    box.innerHTML = containers.map(ct => {
        const target = ct.route_target || null;
        const missing = Array.isArray(ct.missing_routes) ? ct.missing_routes : [];
        const status = missing.length === 0
            ? '<span class="tag tag-green">OK</span>'
            : (ct.fixable ? '<span class="tag tag-yellow">Fix möglich</span>' : '<span class="tag tag-red">Manuell prüfen</span>');
        const routeLines = (ct.recommended_lines || []).map(line =>
            `<div style="font-family:var(--mono);font-size:.8rem;color:var(--text2)">${escapeHtml(line)}</div>`
        ).join('');
        return `
            <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:8px;padding:12px 14px;margin-bottom:10px">
                <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:8px">
                    <div>
                        <div style="font-weight:600">${ct.vmid} - ${ct.name ? escapeHtml(ct.name) : 'LXC'}</div>
                        <div style="font-size:.8rem;color:var(--text3)">
                            Default: <span style="font-family:var(--mono)">${ct.default_iface ? escapeHtml(ct.default_iface) : '---'}</span>
                            | Intern: <span style="font-family:var(--mono)">${target ? escapeHtml(target.iface) + ' via ' + escapeHtml(target.gateway) : '---'}</span>
                            | Dual-homed: ${ct.dual_homed ? 'ja' : 'nein'}
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center">
                        ${status}
                        ${ct.fixable ? `<button class="btn btn-sm" onclick="wgApplyLxcRouteFix(${ct.vmid})">Fix anwenden</button>` : ''}
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
                    <div>
                        <div style="font-size:.8rem;color:var(--text3);margin-bottom:4px">Fehlende Routen</div>
                        <div style="font-family:var(--mono);font-size:.8rem;color:${missing.length ? 'var(--yellow)' : 'var(--green)'}">${missing.length ? escapeHtml(missing.join(', ')) : 'Keine'}</div>
                    </div>
                    <div>
                        <div style="font-size:.8rem;color:var(--text3);margin-bottom:4px">Persistenz</div>
                        <div style="font-size:.8rem;color:${ct.persistent_supported ? 'var(--green)' : 'var(--red)'}">${ct.persistent_supported ? '/etc/network/interfaces erkannt' : 'nur Live-Route möglich'}</div>
                    </div>
                </div>
                ${routeLines ? `<div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border-subtle)">${routeLines}</div>` : ''}
            </div>
        `;
    }).join('');
}

async function wgScanLxcRoutes() {
    const routes = (document.getElementById('wgLxcRoutes')?.value || '').trim();
    if (!routes) {
        toast('Tunnel-Zielnetze erforderlich', 'error');
        return;
    }
    _wgLxcLastRoutes = routes;
    const box = document.getElementById('wgLxcRouteResults');
    box.innerHTML = `
        <div style="display:flex;align-items:center;justify-content:center;gap:12px;padding:18px 14px;border:1px solid var(--border-subtle);border-radius:8px;background:rgba(122,180,240,.04);color:var(--text2)">
            <span class="loading-spinner" style="width:18px;height:18px;border-width:2px;flex:0 0 auto"></span>
            <span style="font-size:.82rem;font-weight:600">Prüfe laufende LXC-Container...</span>
        </div>
    `;
    try {
        const res = await api('wg-lxc-route-audit&routes=' + encodeURIComponent(routes));
        if (!res.ok) {
            toast(res.error || 'Prüfung fehlgeschlagen', 'error');
            box.textContent = res.error || 'Prüfung fehlgeschlagen';
            return;
        }
        wgRenderLxcRouteResults(res.containers || [], res.routes || []);
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
        box.textContent = 'Prüfung fehlgeschlagen';
    }
}

async function wgApplyLxcRouteFix(vmid) {
    const routes = _wgLxcLastRoutes || (document.getElementById('wgLxcRoutes')?.value || '').trim();
    const persist = document.getElementById('wgLxcPersist')?.checked ? '1' : '0';
    if (!routes) {
        toast('Tunnel-Zielnetze erforderlich', 'error');
        return;
    }
    const ok = await appConfirm(
        'LXC Reachability Fix',
        `Rückrouten in LXC ${vmid} anwenden?\n\nNetze: ${routes}\nPersistenz: ${persist === '1' ? 'ja' : 'nein'}`
    );
    if (!ok) return;

    try {
        const res = await api('wg-lxc-route-fix', 'POST', { vmid, routes, persist });
        if (!res.ok) {
            toast(apiErrorText(res), 'error');
            return;
        }
        toast(res.message || 'Routen angewendet');
        await wgScanLxcRoutes();
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
    }
}

// Zeilen eines Schlüssels im [Interface]-Block. Kommentare und [Peer]-Blöcke zählen nicht.
function wgIfaceSection(conf) {
    const start = conf.search(/^[ \t]*\[Interface\]/im);
    if (start < 0) return null;
    const rest = conf.slice(start).split('\n');
    let end = rest.findIndex((l, i) => i > 0 && /^\s*\[/.test(l));
    if (end < 0) end = rest.length;
    return { before: conf.slice(0, start), lines: rest.slice(0, end), after: rest.slice(end) };
}
const _wgKeyOf = line => (line.match(/^\s*([A-Za-z]+)\s*=/) || [])[1]?.toLowerCase();

// Wert zum Anzeigen; mehrere Zeilen desselben Schlüssels zusammengefasst
function wgIfaceGet(conf, key) {
    const s = wgIfaceSection(conf);
    if (!s) return '';
    return s.lines.filter(l => _wgKeyOf(l) === key.toLowerCase()).map(l => l.slice(l.indexOf('=') + 1).trim())
        .join(/^(Pre|Post)/.test(key) ? '; ' : ', ');
}

// Setzt nur geänderte Werte. Alles andere (MTU, DNS, Table, Kommentare, Peers) bleibt stehen.
function wgIfaceSet(conf, values) {
    for (const [key, value] of Object.entries(values)) {
        if (wgIfaceGet(conf, key) === value) continue;
        const s = wgIfaceSection(conf);
        if (!s) return null;
        const is = l => _wgKeyOf(l) === key.toLowerCase();
        let at = s.lines.findIndex(is);
        if (at < 0) at = s.lines.reduce((last, l, i) => _wgKeyOf(l) ? i + 1 : last, 1);
        const kept = s.lines.map((l, i) => ({ l, i })).filter(x => !is(x.l));
        const head = kept.filter(x => x.i < at).map(x => x.l), tail = kept.filter(x => x.i >= at).map(x => x.l);
        conf = s.before + [...head, ...(value ? [key + ' = ' + value] : []), ...tail, ...s.after].join('\n');
    }
    return conf;
}

async function showWgConfig(iface) {
    try {
        const res = await api('wg-config&iface=' + iface);
        if (!res.ok) { toast(res.error || 'Fehler', 'error'); return; }
        const conf = res.config;
        const get = (key) => wgIfaceGet(conf, key);

        document.getElementById('wgEditIfaceTitle').textContent = iface + ' — Interface';
        document.getElementById('wgEditIfaceBody').innerHTML = `
            <input type="hidden" id="wgeiIface" value="${escapeHtml(iface)}">
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Address (Tunnel-IP)</label>
                    <input class="form-input" id="wgeiAddr" value="${escapeHtml(get('Address'))}" placeholder="10.10.20.1/24">
                </div>
                <div class="form-group">
                    <label class="form-label">ListenPort</label>
                    <input class="form-input" id="wgeiPort" type="number" value="${escapeHtml(get('ListenPort'))}" placeholder="51820">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">PostUp</label>
                <input class="form-input" id="wgeiPostUp" value="${escapeHtml(get('PostUp'))}" style="font-size:.8rem" placeholder="iptables Regeln etc.">
            </div>
            <div class="form-group">
                <label class="form-label">PostDown</label>
                <input class="form-input" id="wgeiPostDown" value="${escapeHtml(get('PostDown'))}" style="font-size:.8rem" placeholder="iptables Cleanup etc.">
            </div>
            <div class="form-group">
                <label class="form-label">Private Key</label>
                <input class="form-input" id="wgeiPriv" value="${escapeHtml(get('PrivateKey'))}" style="font-size:.8rem" readonly>
                <div class="form-hint">Kann nicht geändert werden (Public Key hängt davon ab)</div>
            </div>
        `;
        openModal('wgEditIfaceModal');
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

async function wgEditIfaceSave() {
    const iface = document.getElementById('wgeiIface').value;
    const addr = document.getElementById('wgeiAddr').value.trim();
    const port = document.getElementById('wgeiPort').value.trim();
    const postUp = document.getElementById('wgeiPostUp').value.trim();
    const postDown = document.getElementById('wgeiPostDown').value.trim();
    const privKey = document.getElementById('wgeiPriv').value.trim();

    if (!addr || !privKey) { toast('Address und Private Key erforderlich', 'error'); return; }

    const btn = document.getElementById('wgEditIfaceSaveBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span>'; }

    try {
        const cur = await api('wg-config&iface=' + iface);
        if (!cur.ok) throw new Error(cur.error || 'Config nicht lesbar');

        const content = wgIfaceSet(cur.config, { Address: addr, ListenPort: port, PostUp: postUp, PostDown: postDown });
        const res = content === null ? { ok: false, error: '[Interface] nicht gefunden' } : await api('wg-save', 'POST', { iface, content });
        if (res.ok) {
            toast('Interface gespeichert');
            closeModal('wgEditIfaceModal');
            loadWg();
            wgShowRestartBanner(iface, iface + ': Interface geändert. Neustart empfohlen.');
        } else {
            toast(res.error || 'Fehler', 'error');
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
    if (btn) { btn.disabled = false; btn.textContent = 'Speichern'; }
}

async function wgControlAsk(iface, cmd) {
    const text = (cmd === 'stop' ? T.wg_stop_confirm : T.wg_restart_confirm).replace('%s', escapeHtml(iface));
    if (await appConfirm('WireGuard', text, cmd === 'stop' ? 'danger' : 'warning')) wgControl(iface, cmd);
}

async function wgControl(iface, cmd) {
    const labels = { start: 'Starte', stop: 'Stoppe', restart: 'Restarte' };
    toast(labels[cmd] + ' ' + iface + '...', 'success');
    try {
        const res = await api('wg-control', 'POST', { iface, cmd });
        if (res.ok) {
            toast(iface + ' → ' + res.status);
            setTimeout(loadWg, 1000);
        } else {
            toast(apiErrorText(res), 'error');
            setTimeout(loadWg, 1000);
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

async function wgSetAutostart(iface, enabled) {
    try {
        const res = await api('wg-autostart', 'POST', {
            iface,
            enabled: enabled ? '1' : '0',
        });
        if (res.ok) {
            toast(iface + ' → Autostart ' + (res.enabled ? 'aktiv' : 'deaktiviert'));
            setTimeout(loadWg, 300);
        } else {
            toast(res.error || 'Autostart konnte nicht geändert werden', 'error');
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

// ── WireGuard Wizard (Schritt-für-Schritt Tunnel-Erstellung) ──
let _wgWizData = {};

async function wgWizardOpen() {
    _wgWizData = {};

    // Generate keys + find next free interface name
    const [keys, ifaces] = await Promise.all([
        apiSafe('wg-genkeys'),
        apiSafe('wg-list-ifaces')
    ]);
    const failed = [keys, ifaces].find(r => !r.ok);
    if (failed) { toast(apiErrorText(failed), 'error'); return; }

    _wgWizData.privateKey = keys.private_key || '';
    _wgWizData.publicKey = keys.public_key || '';
    _wgWizData.psk = keys.preshared_key || '';

    // Find next free wgN
    const existing = ifaces.interfaces || [];
    let nextNum = 0;
    while (existing.includes('wg' + nextNum)) nextNum++;
    _wgWizData.iface = 'wg' + nextNum;

    // Nächstes freies Netz 10.10.X.0/24
    const used = (ifaces.addresses || []).join(' ');
    let subnet = 30;
    while (new RegExp('\\b10\\.10\\.' + subnet + '\\.').test(used) && subnet < 250) subnet++;
    _wgWizData.address = '10.10.' + subnet + '.1/24';

    wgWizStep1();
    openModal('wgWizardModal');
}

function wgWizStep1() {
    document.getElementById('wgWizardTitle').textContent = 'Schritt 1/3 — Tunnel-Grundlagen';
    document.getElementById('wgWizardBody').innerHTML = `
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Interface-Name</label>
                <input class="form-input" id="wgWizIface" value="${escapeHtml(_wgWizData.iface || 'wg1')}" placeholder="wg1">
            </div>
            <div class="form-group">
                <label class="form-label">Listen Port</label>
                <input class="form-input" id="wgWizPort" type="number" value="${escapeHtml(_wgWizData.port || '')}" placeholder="51820 (leer = random)">
                <div class="form-hint">Leer lassen wenn dieser Server sich zum Peer verbindet</div>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label">Tunnel-IP (dieses Servers)</label>
            <input class="form-input" id="wgWizAddr" value="${escapeHtml(_wgWizData.address || '10.10.30.1/24')}" placeholder="10.10.30.1/24">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Private Key <span style="font-size:.8rem;color:var(--green)">(auto-generiert)</span></label>
                <input class="form-input" id="wgWizPriv" value="${escapeHtml(_wgWizData.privateKey)}" style="font-size:.8rem">
            </div>
            <div class="form-group">
                <label class="form-label">Public Key</label>
                <input class="form-input" id="wgWizPub" value="${escapeHtml(_wgWizData.publicKey)}" readonly style="font-size:.8rem;opacity:.7">
                <div class="form-hint">Wird aus dem Private Key abgeleitet</div>
            </div>
        </div>
        <div style="border:1px solid var(--border-subtle);border-radius:8px;padding:12px 14px">
            <div class="form-label" style="margin-bottom:10px">Firewall-Regeln (PostUp/PostDown)</div>

            <div style="display:flex;flex-direction:column;gap:6px;margin-bottom:10px">
                <label style="display:flex;align-items:center;gap:10px;padding:8px 10px;background:rgba(255,255,255,.02);border:1px solid var(--border-subtle);border-radius:6px;cursor:pointer">
                    <input type="checkbox" id="wgWizIpFwd" onchange="wgWizUpdatePostUp()" ${_wgWizData._ipfwd !== false ? 'checked' : ''} style="accent-color:var(--accent);width:15px;height:15px;flex-shrink:0">
                    <div style="flex:1">
                        <div style="font-size:.8rem;font-weight:500">IP-Forwarding (IPv4 + IPv6)</div>
                    </div>
                </label>

                <label style="display:flex;align-items:center;gap:10px;padding:8px 10px;background:rgba(255,255,255,.02);border:1px solid var(--border-subtle);border-radius:6px;cursor:pointer">
                    <input type="checkbox" id="wgWizNat" onchange="wgWizUpdatePostUp()" ${_wgWizData._nat ? 'checked' : ''} style="accent-color:var(--accent);width:15px;height:15px;flex-shrink:0">
                    <div style="flex:1">
                        <div style="font-size:.8rem;font-weight:500">NAT / Masquerading</div>
                    </div>
                    <select id="wgWizNatIface" onchange="wgWizUpdatePostUp()" style="width:140px;background:var(--surface-solid);border:1px solid var(--border-subtle);border-radius:4px;padding:4px 8px;font-size:.8rem;color:var(--text);flex-shrink:0">
                        <option value="">Laden...</option>
                    </select>
                </label>

                <label style="display:flex;align-items:center;gap:10px;padding:8px 10px;background:rgba(255,255,255,.02);border:1px solid var(--border-subtle);border-radius:6px;cursor:pointer">
                    <input type="checkbox" id="wgWizFwd" onchange="wgWizUpdatePostUp()" ${_wgWizData._fwd ? 'checked' : ''} style="accent-color:var(--accent);width:15px;height:15px;flex-shrink:0">
                    <div style="flex:1">
                        <div style="font-size:.8rem;font-weight:500">Forwarding zu Bridge</div>
                    </div>
                    <select id="wgWizFwdIface" onchange="wgWizUpdatePostUp()" style="width:140px;background:var(--surface-solid);border:1px solid var(--border-subtle);border-radius:4px;padding:4px 8px;font-size:.8rem;color:var(--text);flex-shrink:0">
                        <option value="">Laden...</option>
                    </select>
                </label>
            </div>

            <div id="wgWizPostUpPreview" style="display:none;background:rgba(0,0,0,.2);border:1px solid var(--border-subtle);border-radius:6px;padding:8px 10px">
                <div style="font-size:.8rem;color:var(--text3);margin-bottom:4px">Generierte Regeln</div>
                <pre id="wgWizPostUpPre" style="font-family:var(--mono);font-size:.8rem;color:var(--text2);margin:0;white-space:pre-wrap;line-height:1.6"></pre>
            </div>
            <input type="hidden" id="wgWizPostUp" value="${escapeHtml(_wgWizData.postUp || '')}">
        </div>
    `;
    document.getElementById('wgWizardFoot').innerHTML = `
        <button class="btn" onclick="closeModal('wgWizardModal')">Abbrechen</button>
        <button class="btn btn-accent" onclick="wgWizStep2()">Weiter &rarr;</button>
    `;

    // Load network interfaces for dropdowns
    api('wg-net-ifaces').then(d => {
        if (!d.ok) return;
        const ifaces = d.interfaces || [];
        ['wgWizNatIface', 'wgWizFwdIface'].forEach(selId => {
            const sel = document.getElementById(selId);
            if (!sel) return;
            sel.innerHTML = '';
            ifaces.forEach(i => {
                const label = i.name + (i.ip ? ' (' + i.ip + ')' : '');
                const selected = (selId === 'wgWizNatIface' && (i.name === (_wgWizData._natIface || 'vmbr0') || i.name.startsWith('vmbr0') || i.name.startsWith('eth')))
                    || (selId === 'wgWizFwdIface' && (i.name === (_wgWizData._fwdIface || 'vmbr1') || i.name === 'vmbr1'));
                sel.innerHTML += '<option value="' + escapeHtml(i.name) + '"' + (selected ? ' selected' : '') + '>' + escapeHtml(label) + '</option>';
            });
        });
        wgWizUpdatePostUp();
    });
}

function wgWizUpdatePostUp() {
    const nat = document.getElementById('wgWizNat')?.checked;
    const fwd = document.getElementById('wgWizFwd')?.checked;
    const ipfwd = document.getElementById('wgWizIpFwd')?.checked;
    const natIface = document.getElementById('wgWizNatIface')?.value || 'vmbr0';
    const fwdIface = document.getElementById('wgWizFwdIface')?.value || 'vmbr1';

    _wgWizData._nat = nat;
    _wgWizData._fwd = fwd;
    _wgWizData._ipfwd = ipfwd;
    _wgWizData._natIface = natIface;
    _wgWizData._fwdIface = fwdIface;

    let rules = [];
    if (ipfwd) {
        rules.push('echo 1 > /proc/sys/net/ipv4/ip_forward');
        rules.push('echo 1 > /proc/sys/net/ipv6/conf/all/forwarding');
    }
    if (nat) rules.push('iptables -t nat -A POSTROUTING -o ' + natIface + ' -j MASQUERADE');
    if (fwd) {
        rules.push('iptables -A FORWARD -i %i -o ' + fwdIface + ' -j ACCEPT');
        rules.push('iptables -A FORWARD -i ' + fwdIface + ' -o %i -j ACCEPT');
    }

    const joined = rules.join('; ');
    const hidden = document.getElementById('wgWizPostUp');
    if (hidden) hidden.value = joined;

    const preview = document.getElementById('wgWizPostUpPreview');
    const pre = document.getElementById('wgWizPostUpPre');
    if (preview && pre) {
        if (rules.length > 0) {
            preview.style.display = '';
            pre.textContent = rules.join('\n');
        } else {
            preview.style.display = 'none';
        }
    }
}

function wgWizStep2() {
    // Save step 1 values
    _wgWizData.iface = document.getElementById('wgWizIface').value.trim();
    _wgWizData.port = document.getElementById('wgWizPort').value.trim();
    _wgWizData.address = document.getElementById('wgWizAddr').value.trim();
    _wgWizData.privateKey = document.getElementById('wgWizPriv').value.trim();
    _wgWizData.publicKey = document.getElementById('wgWizPub').value.trim();
    _wgWizData.postUp = document.getElementById('wgWizPostUp').value.trim();

    if (!_wgWizData.iface || !_wgWizData.address || !_wgWizData.privateKey) {
        toast('Interface, IP und Private Key erforderlich', 'error');
        return;
    }

    document.getElementById('wgWizardTitle').textContent = 'Schritt 2/3 — Peer (Gegenstelle)';
    document.getElementById('wgWizardBody').innerHTML = `
        <div class="form-group">
            <label class="form-label">Peer Endpoint <span style="font-size:.8rem;color:var(--text3)">(IP:Port der Gegenstelle)</span></label>
            <input class="form-input" id="wgWizPeerEp" value="${escapeHtml(_wgWizData.peerEndpoint || '')}" placeholder="203.0.113.1:51820">
            <div class="form-hint">Leer lassen wenn der Peer sich hierher verbindet</div>
        </div>
        <div class="form-group">
            <label class="form-label">Peer Public Key</label>
            <input class="form-input" id="wgWizPeerPub" value="${escapeHtml(_wgWizData.peerPublicKey || '')}" placeholder="Public Key der Gegenstelle" style="font-size:.8rem">
            <div class="form-hint">Muss vom Admin der Gegenstelle mitgeteilt werden</div>
        </div>
        <div class="form-group">
            <label class="form-label">Allowed IPs</label>
            <input class="form-input" id="wgWizPeerIps" value="${escapeHtml(_wgWizData.peerAllowedIps || '10.10.30.0/24')}" placeholder="10.10.30.0/24, 192.168.1.0/24">
            <div class="form-hint">Netzwerke die über den Tunnel erreichbar sein sollen</div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">PresharedKey <span style="font-size:.8rem;color:var(--green)">(auto)</span></label>
                <input class="form-input" id="wgWizPsk" value="${escapeHtml(_wgWizData.psk)}" style="font-size:.8rem">
            </div>
            <div class="form-group">
                <label class="form-label">Keepalive (Sekunden)</label>
                <input class="form-input" id="wgWizKeepalive" type="number" value="${escapeHtml(String(_wgWizData.keepalive || 25))}" placeholder="25">
            </div>
        </div>
        <label class="form-check" style="margin-top:8px">
            <input type="checkbox" id="wgWizAutoStart" checked>
            Tunnel nach Erstellung automatisch starten + beim Boot aktivieren
        </label>
        <label class="form-check" style="margin-top:4px">
            <input type="checkbox" id="wgWizAddFw" checked>
            UDP-Port in PVE-Firewall freigeben (ACCEPT-Regel)
        </label>
    `;
    document.getElementById('wgWizardFoot').innerHTML = `
        <button class="btn" onclick="wgWizStep1()">&larr; Zurück</button>
        <button class="btn btn-accent" onclick="wgWizStep3()">Vorschau &rarr;</button>
    `;
}

function wgWizStep3() {
    // Save step 2
    _wgWizData.peerEndpoint = document.getElementById('wgWizPeerEp').value.trim();
    _wgWizData.peerPublicKey = document.getElementById('wgWizPeerPub').value.trim();
    _wgWizData.peerAllowedIps = document.getElementById('wgWizPeerIps').value.trim();
    _wgWizData.psk = document.getElementById('wgWizPsk').value.trim();
    _wgWizData.keepalive = document.getElementById('wgWizKeepalive').value.trim() || '25';
    _wgWizData.autoStart = document.getElementById('wgWizAutoStart').checked;
    _wgWizData.addFirewall = document.getElementById('wgWizAddFw').checked;

    if (!_wgWizData.peerPublicKey) {
        toast('Peer Public Key erforderlich', 'error');
        return;
    }

    // Build local config preview
    let localConf = '[Interface]\n';
    localConf += 'PrivateKey = ' + _wgWizData.privateKey + '\n';
    localConf += 'Address = ' + _wgWizData.address + '\n';
    if (_wgWizData.port) localConf += 'ListenPort = ' + _wgWizData.port + '\n';
    if (_wgWizData.postUp) {
        localConf += 'PostUp = ' + _wgWizData.postUp + '\n';
        // PostDown: replace -A with -D, remove echo commands
        const postDown = _wgWizData.postUp.split('; ')
            .filter(r => !r.startsWith('echo '))
            .map(r => r.replace(/-A /g, '-D ').replace(/ -A /g, ' -D '))
            .join('; ');
        if (postDown) localConf += 'PostDown = ' + postDown + '\n';
    }
    localConf += '\n[Peer]\n';
    localConf += 'PublicKey = ' + _wgWizData.peerPublicKey + '\n';
    if (_wgWizData.psk) localConf += 'PresharedKey = ' + _wgWizData.psk + '\n';
    if (_wgWizData.peerEndpoint) localConf += 'Endpoint = ' + _wgWizData.peerEndpoint + '\n';
    localConf += 'AllowedIPs = ' + _wgWizData.peerAllowedIps + '\n';
    localConf += 'PersistentKeepalive = ' + _wgWizData.keepalive + '\n';

    // Build remote peer config (what the other side needs to add)
    const localIp = _wgWizData.address.split('/')[0];
    const peerSubnet = _wgWizData.address; // the peer needs to route to our address
    let remoteConf = '# === Auf der Gegenstelle hinzufügen ===\n\n';
    remoteConf += '[Peer]\n';
    remoteConf += '# ' + (_wgWizData.iface) + ' auf diesem Server\n';
    remoteConf += 'PublicKey = ' + _wgWizData.publicKey + '\n';
    if (_wgWizData.psk) remoteConf += 'PresharedKey = ' + _wgWizData.psk + '\n';
    if (_wgWizData.port) remoteConf += 'Endpoint = DEINE-SERVER-IP:' + _wgWizData.port + '\n';
    remoteConf += 'AllowedIPs = ' + localIp + '/32\n';
    remoteConf += 'PersistentKeepalive = ' + _wgWizData.keepalive + '\n';

    document.getElementById('wgWizardTitle').textContent = 'Schritt 3/3 — Vorschau';
    document.getElementById('wgWizardBody').innerHTML = `
        <div style="margin-bottom:12px">
            <div style="font-size:.8rem;font-weight:600;margin-bottom:4px;display:flex;align-items:center;gap:6px">
                <span style="color:var(--green)">&#9679;</span> Lokale Config: /etc/wireguard/${escapeHtml(_wgWizData.iface)}.conf
            </div>
            <pre style="background:rgba(0,0,0,.3);border:1px solid var(--border-subtle);border-radius:8px;padding:10px 12px;font-family:var(--mono);font-size:.8rem;line-height:1.6;overflow-x:auto;margin:0;color:var(--text2)">${escapeHtml(localConf)}</pre>
        </div>
        <div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">
                <div style="font-size:.8rem;font-weight:600;display:flex;align-items:center;gap:6px">
                    <span style="color:var(--blue)">&#9679;</span> Remote-Config (für die Gegenstelle)
                </div>
                <div style="display:flex;gap:4px">
                    <button class="btn btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('wgRemoteConf').textContent);toast('Kopiert')">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    </button>
                    <button class="btn btn-sm btn-green" onclick="wgDownloadFile('${escapeJsArg(_wgWizData.iface)}-remote.conf', document.getElementById('wgRemoteConf').textContent)">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        .conf
                    </button>
                    <button class="btn btn-sm btn-green" onclick="wgDownloadRemoteScript('${escapeJsArg(_wgWizData.iface)}')">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        .sh
                    </button>
                </div>
            </div>
            <pre id="wgRemoteConf" style="background:var(--bg2);border:1px solid var(--border-subtle);border-radius:8px;padding:10px 12px;font-family:var(--mono);font-size:.8rem;line-height:1.6;overflow-x:auto;margin:0;color:var(--blue)">${escapeHtml(remoteConf)}</pre>
        </div>
        ${_wgWizData.addFirewall && _wgWizData.port ? `
        <div style="margin-top:12px;padding:8px 12px;background:var(--bg2);border:1px solid var(--border-subtle);border-radius:6px;font-size:.8rem;color:var(--text2);display:flex;align-items:center;gap:8px">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--green)" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            <span>PVE-Firewall: <strong>UDP ${escapeHtml(String(_wgWizData.port))}</strong> wird automatisch freigegeben (ACCEPT-Regel)</span>
        </div>` : ''}
    `;
    document.getElementById('wgWizardFoot').innerHTML = `
        <button class="btn" onclick="wgWizStep2()">&larr; Zurück</button>
        <button class="btn btn-accent" id="wgWizCreateBtn" onclick="wgWizCreate()">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
            Tunnel erstellen
        </button>
    `;
}

async function wgWizCreate() {
    const btn = document.getElementById('wgWizCreateBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span> Erstelle...'; }

    try {
        const res = await api('wg-create', 'POST', {
            iface: _wgWizData.iface,
            listen_port: _wgWizData.port || '0',
            address: _wgWizData.address,
            private_key: _wgWizData.privateKey,
            peer_public_key: _wgWizData.peerPublicKey,
            peer_endpoint: _wgWizData.peerEndpoint,
            peer_allowed_ips: _wgWizData.peerAllowedIps,
            peer_psk: _wgWizData.psk,
            keepalive: _wgWizData.keepalive,
            post_up: _wgWizData.postUp,
            post_down: _wgWizData.postUp ? _wgWizData.postUp.split('; ').filter(r => !r.startsWith('echo ')).map(r => r.replace(/-A /g, '-D ')).join('; ') : '',
            auto_start: _wgWizData.autoStart ? '1' : '0',
            add_firewall: _wgWizData.addFirewall ? '1' : '0',
        });

        if (res.ok) {
            toast('Tunnel ' + _wgWizData.iface + ' erstellt' + (res.started ? ' und gestartet' : '') + (res.fw_added ? ' + Firewall-Regel' : ''));
            if (res.fw_failed) toast(T.wg_fw_failed, 'error');
            closeModal('wgWizardModal');
            loadWg();
            if (!res.started) {
                wgShowRestartBanner(_wgWizData.iface, _wgWizData.iface + ' wurde erstellt — Tunnel starten?');
            }
        } else {
            toast(res.error || 'Fehler', 'error');
            if (btn) { btn.disabled = false; btn.innerHTML = 'Tunnel erstellen'; }
        }
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
        if (btn) { btn.disabled = false; btn.innerHTML = 'Tunnel erstellen'; }
    }
}

// ── WireGuard: Restart Banner ────────────────────────
function wgShowRestartBanner(iface, msg) {
    const banner = document.getElementById('wgRestartBanner');
    const msgEl = document.getElementById('wgRestartMsg');
    const btn = document.getElementById('wgRestartBtn');
    if (!banner || !msgEl || !btn) return;
    msgEl.textContent = msg;
    btn.onclick = async () => {
        btn.disabled = true;
        btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span>';
        await wgControl(iface, 'restart');
        banner.style.display = 'none';
    };
    banner.style.display = '';
}

// ── WireGuard: Logs ──────────────────────────────────
let _wgLogsIface = '';

async function wgShowLogs(iface) {
    _wgLogsIface = iface;
    document.getElementById('wgLogsTitle').textContent = iface + ' — Logs';
    document.getElementById('wgLogsContent').textContent = 'Laden...';
    openModal('wgLogsModal');
    wgRefreshLogs();
}

async function wgRefreshLogs() {
    const lines = document.getElementById('wgLogsLines')?.value || 50;
    const btn = document.getElementById('wgLogsRefreshBtn');
    if (btn) btn.disabled = true;
    try {
        const res = await api('wg-logs&iface=' + _wgLogsIface + '&lines=' + lines);
        if (res.ok) {
            let output = res.log || 'Keine Logs vorhanden.';
            if (res.dmesg) output += '\n\n── dmesg (WireGuard) ──\n' + res.dmesg;
            const pre = document.getElementById('wgLogsContent');
            pre.textContent = output;
            pre.scrollTop = pre.scrollHeight;
        } else {
            document.getElementById('wgLogsContent').textContent = res.error || 'Fehler';
        }
    } catch (e) {
        document.getElementById('wgLogsContent').textContent = 'Fehler: ' + e.message;
    }
    if (btn) btn.disabled = false;
}

// ── WireGuard: Import Config ─────────────────────────
async function wgImportOpen() {
    // Suggest next free interface name
    const d = await apiSafe('wg-list-ifaces');
    if (!d.ok) { toast(apiErrorText(d), 'error'); return; }
    const existing = d.interfaces || [];
    let n = 0;
    while (existing.includes('wg' + n)) n++;
    document.getElementById('wgImportIface').value = 'wg' + n;
    document.getElementById('wgImportPeerName').value = '';
    document.getElementById('wgImportContent').value = '';
    document.getElementById('wgImportAutoStart').checked = true;
    document.getElementById('wgImportAddFw').checked = false;
    openModal('wgImportModal');
}

function wgImportFileLoad(input) {
    const file = input.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = (e) => {
        document.getElementById('wgImportContent').value = e.target.result;
        // Auto-check firewall if ListenPort found
        if (/ListenPort\s*=\s*\d+/.test(e.target.result)) {
            document.getElementById('wgImportAddFw').checked = true;
        }
    };
    reader.readAsText(file);
}

async function wgImportSave() {
    const iface = document.getElementById('wgImportIface').value.trim();
    const peerName = document.getElementById('wgImportPeerName').value.trim();
    const content = document.getElementById('wgImportContent').value.trim();
    const autoStart = document.getElementById('wgImportAutoStart').checked;
    const addFw = document.getElementById('wgImportAddFw').checked;

    if (!iface || !content) { toast('Interface-Name und Config erforderlich', 'error'); return; }

    const btn = document.getElementById('wgImportBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span>'; }

    try {
        const res = await api('wg-import', 'POST', {
            iface,
            peer_name: peerName,
            content,
            auto_start: autoStart ? '1' : '0',
            add_firewall: addFw ? '1' : '0',
        });
        if (res.ok) {
            let msg = 'Config ' + iface + ' importiert';
            if (peerName) msg += ' (' + peerName + ')';
            if (res.started) msg += ' + gestartet';
            if (res.fw_added) msg += ' + Firewall';
            toast(msg);
            if (res.fw_failed) toast(T.wg_fw_failed, 'error');
            if (Array.isArray(res.warnings)) {
                res.warnings.filter(Boolean).forEach(w => toast(w, 'error'));
            }
            closeModal('wgImportModal');
            loadWg();
            if (!res.started) {
                wgShowRestartBanner(iface, iface + ' importiert — Tunnel starten?');
            }
        } else {
            toast(res.error || 'Fehler', 'error');
            if (btn) { btn.disabled = false; btn.textContent = 'Importieren'; }
        }
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
        if (btn) { btn.disabled = false; btn.textContent = 'Importieren'; }
    }
}

// ── WireGuard: Download Helper ───────────────────────
// Generierte Setup-Skripte laufen als root auf dem Peer. Werte daher
// shell-sicher einsetzen: einfache Quotes ('\'' für ein enthaltenes ').
function wgShQuote(v) {
    return "'" + String(v ?? '').replace(/'/g, "'\\''") + "'";
}
// Für Kommentarzeilen: ein Zeilenumbruch würde aus dem Kommentar ausbrechen.
function wgShComment(v) {
    return String(v ?? '').replace(/[\r\n]+/g, ' ');
}
// Heredoc-Terminator wählen, der nicht als eigene Zeile im Inhalt vorkommt —
// sonst endet der Heredoc vorzeitig und der Rest läuft als Shell-Code.
function wgHeredocTag(body) {
    let tag = 'WGEOF';
    while (new RegExp('^' + tag + '\\s*$', 'm').test(String(body ?? ''))) tag += '_X';
    return tag;
}

function wgDownloadFile(filename, content) {
    const blob = new Blob([content], { type: 'text/plain' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    a.click();
    URL.revokeObjectURL(a.href);
}

function wgParsePeerBlock(config, pubkey) {
    const blocks = config.split(/(?=\[Peer\])/i);
    return blocks.find(b => /\[Peer\]/i.test(b) && b.includes(pubkey)) || '';
}

function wgParsePeerExportMeta(block) {
    const readComment = (label) => {
        const escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const match = block.match(new RegExp('^#\\s*FloppyOps-' + escaped + ':\\s*(.+)$', 'm'));
        return match ? match[1].trim() : '';
    };
    const readSetting = (key) => {
        const match = block.match(new RegExp(key + '\\s*=\\s*(.+)'));
        return match ? match[1].trim() : '';
    };
    const nameMatch = block.match(/^#\s*(?!FloppyOps-)(.+)$/m);

    return {
        name: nameMatch ? nameMatch[1].trim() : '',
        privateKey: readComment('ClientPrivateKey'),
        address: readComment('ClientAddress'),
        dns: readComment('ClientDNS'),
        allowedIps: readComment('ClientAllowedIPs'),
        endpoint: readComment('ClientEndpoint'),
        psk: readSetting('PresharedKey'),
        keepalive: readSetting('PersistentKeepalive') || '25',
    };
}

async function wgBuildPeerExport(iface, pubkey) {
    const [confRes, infoRes] = await Promise.all([
        api('wg-config&iface=' + iface),
        api('wg-server-info&iface=' + iface),
    ]);
    if (!confRes.ok) throw new Error(confRes.error || 'Config nicht gefunden');
    if (!infoRes.ok) throw new Error(infoRes.error || 'Server-Info nicht gefunden');

    const block = wgParsePeerBlock(confRes.config, pubkey);
    if (!block) throw new Error('Peer-Block nicht gefunden');

    const meta = wgParsePeerExportMeta(block);
    if (!meta.privateKey) {
        throw new Error('Dieser Peer wurde ohne exportierbare Private-Key-Metadaten angelegt. Nur neu ab jetzt angelegte Peers lassen sich später direkt exportieren.');
    }

    let peerConf = '[Interface]\n';
    if (meta.name) peerConf += '# ' + meta.name + '\n';
    peerConf += 'PrivateKey = ' + meta.privateKey + '\n';
    if (meta.address) peerConf += 'Address = ' + meta.address + '\n';
    const allowed = meta.allowedIps || '';
    if (meta.dns) peerConf += 'DNS = ' + meta.dns + '\n';
    peerConf += '\n[Peer]\n';
    peerConf += 'PublicKey = ' + (infoRes.public_key || '') + '\n';
    if (meta.psk) peerConf += 'PresharedKey = ' + meta.psk + '\n';
    if (meta.endpoint) peerConf += 'Endpoint = ' + meta.endpoint + '\n';
    if (allowed) peerConf += 'AllowedIPs = ' + allowed + '\n';
    if (meta.keepalive) peerConf += 'PersistentKeepalive = ' + meta.keepalive + '\n';

    return {
        iface,
        peerConf,
        peerName: meta.name,
        endpoint: meta.endpoint,
    };
}

function wgDownloadRemoteScript(iface) {
    const conf = document.getElementById('wgRemoteConf')?.textContent
        || document.getElementById('wgPeerConfPre')?.textContent || '';
    if (!conf) { toast('Keine Config vorhanden', 'error'); return; }
    let s = '#!/bin/bash\n';
    s += '# WireGuard Peer Setup — Generated by FloppyOps Lite\n';
    s += 'set -e\n';
    s += 'IFACE=' + wgShQuote(iface) + '\n';
    s += 'CONF="/etc/wireguard/${IFACE}.conf"\n\n';
    s += 'if [ "$(id -u)" -ne 0 ]; then echo "Bitte als root ausführen"; exit 1; fi\n\n';
    s += 'EXISTING=$(ls /etc/wireguard/*.conf 2>/dev/null)\n';
    s += 'if [ -n "$EXISTING" ]; then\n';
    s += '    echo ""\n';
    s += '    echo "Bestehende WireGuard-Configs:"\n';
    s += '    for f in $EXISTING; do\n';
    s += '        NAME=$(basename "$f" .conf)\n';
    s += '        STATUS=$(systemctl is-active "wg-quick@${NAME}" 2>/dev/null || echo "inactive")\n';
    s += '        echo "   - ${NAME}.conf  [${STATUS}]"\n';
    s += '    done\n';
    s += '    echo ""\n';
    s += '    if [ -f "$CONF" ]; then\n';
    s += '        read -p "${CONF} existiert. Überschreiben? (j/N): " OW\n';
    s += '        if [ "$OW" != "j" ] && [ "$OW" != "J" ]; then echo "Abgebrochen."; exit 0; fi\n';
    s += '        systemctl stop "wg-quick@${IFACE}" 2>/dev/null || true\n';
    s += '    fi\n';
    s += 'fi\n\n';
    s += 'if ! command -v wg &>/dev/null; then\n';
    s += '    echo ">> WireGuard wird installiert..."\n';
    s += '    apt-get update -qq && apt-get install -y -qq wireguard >/dev/null\n';
    s += 'fi\n\n';
    const tag = wgHeredocTag(conf);
    s += 'cat > "$CONF" << \'' + tag + '\'\n';
    s += conf + '\n';
    s += tag + '\n\n';
    s += 'chmod 600 "$CONF"\n';
    s += 'systemctl enable "wg-quick@${IFACE}"\n';
    s += 'systemctl start "wg-quick@${IFACE}"\n\n';
    s += 'echo ""\n';
    s += 'echo "WireGuard ${IFACE} konfiguriert und gestartet"\n';
    s += 'wg show "${IFACE}"\n';
    wgDownloadFile('wg-setup-' + iface + '.sh', s);
}

async function wgEditPeerOpen(iface, pubkey) {
    try {
        const res = await api('wg-config&iface=' + iface);
        if (!res.ok) { toast(res.error || 'Fehler', 'error'); return; }
        // Extract the [Peer] block matching this public key
        const blocks = res.config.split(/(?=\[Peer\])/i);
        let block = '';
        for (const b of blocks) { if (b.includes(pubkey)) { block = b; break; } }

        const get = (key) => { const m = block.match(new RegExp(key + '\\s*=\\s*(.+)')); return m ? m[1].trim() : ''; };
        const nameMatch = block.match(/^#\s*(.+)/m);

        const body = document.getElementById('wgEditPeerBody');
        body.innerHTML = `
            <input type="hidden" id="wgepIface" value="${escapeHtml(iface)}">
            <input type="hidden" id="wgepOldPub" value="${escapeHtml(pubkey)}">
            <div class="form-group">
                <label class="form-label">Peer-Name</label>
                <input class="form-input" id="wgepName" value="${escapeHtml(nameMatch ? nameMatch[1].trim() : '')}" placeholder="z.B. Laptop, Büro-Router">
            </div>
            <div class="form-group">
                <label class="form-label">Public Key</label>
                <input class="form-input" id="wgepPub" value="${escapeHtml(pubkey)}" style="font-size:.8rem" readonly>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Endpoint</label>
                    <input class="form-input" id="wgepEndpoint" value="${escapeHtml(get('Endpoint'))}" placeholder="IP:Port (leer = kein)">
                </div>
                <div class="form-group">
                    <label class="form-label">PersistentKeepalive</label>
                    <input class="form-input" id="wgepKeepalive" type="number" value="${escapeHtml(get('PersistentKeepalive') || '25')}">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">AllowedIPs</label>
                <input class="form-input" id="wgepAllowed" value="${escapeHtml(get('AllowedIPs'))}" placeholder="10.10.30.0/24">
            </div>
            <div class="form-group">
                <label class="form-label">PresharedKey</label>
                <input class="form-input" id="wgepPsk" value="${escapeHtml(get('PresharedKey'))}" style="font-size:.8rem" placeholder="(optional)">
            </div>
        `;
        document.getElementById('wgEditPeerTitle').textContent = (nameMatch ? nameMatch[1].trim() : 'Peer') + ' bearbeiten';
        openModal('wgEditPeerModal');
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

async function wgEditPeerSave() {
    const iface = document.getElementById('wgepIface').value;
    const oldPub = document.getElementById('wgepOldPub').value;
    const name = document.getElementById('wgepName').value.trim();
    const endpoint = document.getElementById('wgepEndpoint').value.trim();
    const keepalive = document.getElementById('wgepKeepalive').value.trim();
    const allowed = document.getElementById('wgepAllowed').value.trim();
    const psk = document.getElementById('wgepPsk').value.trim();

    if (!allowed) { toast('AllowedIPs erforderlich', 'error'); return; }

    const btn = document.getElementById('wgEditPeerSaveBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span>'; }

    try {
        const res = await api('wg-update-peer', 'POST', {
            iface, public_key: oldPub, name, endpoint, keepalive, allowed_ips: allowed, psk
        });
        if (res.ok) {
            toast('Peer aktualisiert');
            closeModal('wgEditPeerModal');
            loadWg();
            wgShowRestartBanner(iface, iface + ': Peer geändert. Neustart empfohlen.');
        } else {
            toast(res.error || 'Fehler', 'error');
            if (btn) { btn.disabled = false; btn.textContent = 'Speichern'; }
        }
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
        if (btn) { btn.disabled = false; btn.textContent = 'Speichern'; }
    }
}

async function wgDownloadPeerScript(iface, pubkey = '') {
    if (pubkey) {
        try {
            const exportData = await wgBuildPeerExport(iface, pubkey);
            const conf = exportData.peerConf;
            let s = '#!/bin/bash\n';
            s += '# WireGuard Peer Setup — Generated by FloppyOps Lite\n';
            if (exportData.peerName) s += '# Peer: ' + wgShComment(exportData.peerName) + '\n';
            s += 'set -e\n';
            s += 'IFACE=' + wgShQuote(iface) + '\n';
            s += 'CONF="/etc/wireguard/${IFACE}.conf"\n\n';
            s += 'if [ "$(id -u)" -ne 0 ]; then echo "Bitte als root ausführen"; exit 1; fi\n\n';
            const tag = wgHeredocTag(conf);
            s += 'cat > "$CONF" << \'' + tag + '\'\n';
            s += conf + '\n';
            s += tag + '\n\n';
            s += 'chmod 600 "$CONF"\n';
            s += 'systemctl enable "wg-quick@${IFACE}"\n';
            s += 'systemctl start "wg-quick@${IFACE}"\n\n';
            s += 'wg show "${IFACE}"\n';
            wgDownloadFile('wg-peer-' + iface + '.sh', s);
        } catch (e) {
            toast(e.message || 'Peer-Export fehlgeschlagen', 'error');
        }
        return;
    }
    try {
        const res = await api('wg-config&iface=' + iface);
        if (!res.ok) { toast(res.error || 'Config nicht gefunden', 'error'); return; }
        let s = '#!/bin/bash\n';
        s += '# WireGuard Setup — Generated by FloppyOps Lite\n';
        s += 'set -e\n';
        s += 'IFACE=' + wgShQuote(iface) + '\n';
        s += 'CONF="/etc/wireguard/${IFACE}.conf"\n\n';
        s += 'if [ "$(id -u)" -ne 0 ]; then echo "Bitte als root ausführen"; exit 1; fi\n\n';
        s += 'EXISTING=$(ls /etc/wireguard/*.conf 2>/dev/null)\n';
        s += 'if [ -n "$EXISTING" ]; then\n';
        s += '    echo ""\n';
        s += '    echo "Bestehende WireGuard-Configs:"\n';
        s += '    for f in $EXISTING; do\n';
        s += '        NAME=$(basename "$f" .conf)\n';
        s += '        STATUS=$(systemctl is-active "wg-quick@${NAME}" 2>/dev/null || echo "inactive")\n';
        s += '        echo "   - ${NAME}.conf  [${STATUS}]"\n';
        s += '    done\n';
        s += '    echo ""\n';
        s += '    if [ -f "$CONF" ]; then\n';
        s += '        read -p "${CONF} existiert. Überschreiben? (j/N): " OW\n';
        s += '        if [ "$OW" != "j" ] && [ "$OW" != "J" ]; then echo "Abgebrochen."; exit 0; fi\n';
        s += '        systemctl stop "wg-quick@${IFACE}" 2>/dev/null || true\n';
        s += '    fi\n';
        s += 'fi\n\n';
        s += 'if ! command -v wg &>/dev/null; then\n';
        s += '    echo ">> WireGuard wird installiert..."\n';
        s += '    apt-get update -qq && apt-get install -y -qq wireguard >/dev/null\n';
        s += 'fi\n\n';
        const tag = wgHeredocTag(res.config);
        s += 'cat > "$CONF" << \'' + tag + '\'\n';
        s += res.config + '\n';
        s += tag + '\n\n';
        s += 'chmod 600 "$CONF"\n';
        s += 'systemctl enable "wg-quick@${IFACE}"\n';
        s += 'systemctl start "wg-quick@${IFACE}"\n\n';
        s += 'echo ""\n';
        s += 'echo "WireGuard ${IFACE} konfiguriert und gestartet"\n';
        s += 'wg show "${IFACE}"\n';
        wgDownloadFile('wg-setup-' + iface + '.sh', s);
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

async function wgDownloadConf(iface, pubkey = '') {
    if (pubkey) {
        try {
            const exportData = await wgBuildPeerExport(iface, pubkey);
            wgDownloadFile(iface + '-peer.conf', exportData.peerConf);
        } catch (e) {
            toast(e.message || 'Peer-Export fehlgeschlagen', 'error');
        }
        return;
    }
    try {
        const res = await api('wg-config&iface=' + iface);
        if (res.ok) {
            wgDownloadFile(iface + '.conf', res.config);
        } else {
            toast(res.error || 'Config nicht gefunden', 'error');
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

// ── WireGuard: Add Peer Wizard ───────────────────────
let _wgPeerData = {};

async function wgAddPeerOpen(iface) {
    _wgPeerData = { iface };

    // Fetch server info + generate keys in parallel
    const [info, keys] = await Promise.all([
        api('wg-server-info&iface=' + iface),
        api('wg-genkeys')
    ]);

    if (!info.ok) { toast(info.error || 'Server-Info nicht verfügbar', 'error'); return; }

    _wgPeerData.serverPubKey = info.public_key || '';
    _wgPeerData.serverPort = info.listen_port || 0;
    _wgPeerData.serverAddress = info.address || '';
    _wgPeerData.publicIp = info.public_ip || '';
    _wgPeerData.suggestedIp = info.suggested_ip || '';
    _wgPeerData.peerPrivKey = keys.private_key || '';
    _wgPeerData.peerPubKey = keys.public_key || '';
    _wgPeerData.psk = keys.preshared_key || '';

    wgAddPeerStep1();
    openModal('wgAddPeerModal');
}

function _wgSubnetFromAddr(addr) {
    return addr ? addr.replace(/\.\d+\//, '.0/') : '';
}

function wgAddPeerStep1() {
    const d = _wgPeerData;
    document.getElementById('wgAddPeerTitle').textContent = T.step1of2;
    document.getElementById('wgAddPeerBody').innerHTML = `
        <div style="background:var(--bg2);border:1px solid var(--border-subtle);border-radius:6px;padding:8px 12px;margin-bottom:14px;font-size:.8rem;color:var(--text2)">
            <strong>${escapeHtml(d.iface)}</strong> &mdash; Server: ${d.serverAddress ? escapeHtml(d.serverAddress) : '?'} | Port: ${d.serverPort ? escapeHtml(String(d.serverPort)) : 'random'}
        </div>
        <div class="form-group">
            <label class="form-label">${T.peer_name}</label>
            <input class="form-input" id="wgPeerName" value="${escapeHtml(d.peerName || '')}" placeholder="z.B. Laptop, Büro-Router, Handy">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">${T.peer_tunnel_ip}</label>
                <input class="form-input" id="wgPeerIp" value="${escapeHtml(d.peerIp || d.suggestedIp)}" placeholder="10.10.30.2/24">
                <div class="form-hint">Tunnel-IP die der Peer bekommt</div>
            </div>
            <div class="form-group">
                <label class="form-label">${T.peer_dns}</label>
                <input class="form-input" id="wgPeerDns" value="${escapeHtml(d.peerDns || '1.1.1.1, 8.8.8.8')}" placeholder="1.1.1.1">
                <div class="form-hint">DNS-Server für den Peer (optional)</div>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label">${T.peer_routes}</label>
            <input class="form-input" id="wgPeerRoutes" value="${escapeHtml(d.peerRoutes || _wgSubnetFromAddr(d.serverAddress))}" placeholder="10.10.30.0/24, 10.10.10.0/24">
            <div class="form-hint">Netzwerke die der Peer über den Tunnel erreichen soll (AllowedIPs in der Peer-Config)</div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">${T.server_endpoint}</label>
                <input class="form-input" id="wgPeerEndpoint" value="${escapeHtml(d.peerEndpoint || (d.publicIp ? d.publicIp + ':' + (d.serverPort || 51820) : ''))}" placeholder="203.0.113.1:51820">
                <div class="form-hint">Öffentliche IP:Port dieses Servers</div>
            </div>
            <div class="form-group">
                <label class="form-label">${T.keepalive}</label>
                <input class="form-input" id="wgPeerKeepalive" type="number" value="${escapeHtml(String(d.keepalive || 25))}" placeholder="25">
            </div>
        </div>
        <div style="border:1px solid var(--border-subtle);border-radius:6px;padding:10px 12px;margin-top:4px">
            <div style="font-size:.8rem;color:var(--text3);margin-bottom:6px">Keys (auto-generiert)</div>
            <div class="form-row" style="gap:8px">
                <div class="form-group" style="flex:1">
                    <label class="form-label" style="font-size:.8rem">${T.private_key}</label>
                    <input class="form-input" id="wgPeerPrivKey" value="${escapeHtml(d.peerPrivKey)}" style="font-size:.8rem" readonly>
                </div>
                <div class="form-group" style="flex:1">
                    <label class="form-label" style="font-size:.8rem">${T.public_key}</label>
                    <input class="form-input" id="wgPeerPubKey" value="${escapeHtml(d.peerPubKey)}" style="font-size:.8rem" readonly>
                </div>
            </div>
        </div>
    `;
    document.getElementById('wgAddPeerFoot').innerHTML = `
        <button class="btn" onclick="closeModal('wgAddPeerModal')">${T.back}</button>
        <button class="btn btn-accent" onclick="wgAddPeerStep2()">${T.next} &rarr;</button>
    `;
}

function wgAddPeerStep2() {
    const d = _wgPeerData;
    d.peerName = document.getElementById('wgPeerName').value.trim();
    d.peerIp = document.getElementById('wgPeerIp').value.trim();
    d.peerDns = document.getElementById('wgPeerDns').value.trim();
    d.peerRoutes = document.getElementById('wgPeerRoutes').value.trim();
    d.peerEndpoint = document.getElementById('wgPeerEndpoint').value.trim();
    d.keepalive = document.getElementById('wgPeerKeepalive').value.trim() || '25';
    d.peerPrivKey = document.getElementById('wgPeerPrivKey').value.trim();
    d.peerPubKey = document.getElementById('wgPeerPubKey').value.trim();

    if (!d.peerIp || !d.peerPubKey) {
        toast('Tunnel-IP und Public Key erforderlich', 'error');
        return;
    }

    // Build peer WireGuard config
    let peerConf = '[Interface]\n';
    if (d.peerName) peerConf += '# ' + wgShComment(d.peerName) + '\n';
    peerConf += 'PrivateKey = ' + d.peerPrivKey + '\n';
    peerConf += 'Address = ' + d.peerIp + '\n';
    if (d.peerDns) peerConf += 'DNS = ' + d.peerDns + '\n';
    peerConf += '\n[Peer]\n';
    peerConf += 'PublicKey = ' + d.serverPubKey + '\n';
    if (d.psk) peerConf += 'PresharedKey = ' + d.psk + '\n';
    if (d.peerEndpoint) peerConf += 'Endpoint = ' + d.peerEndpoint + '\n';
    peerConf += 'AllowedIPs = ' + d.peerRoutes + '\n';
    peerConf += 'PersistentKeepalive = ' + d.keepalive + '\n';

    // Build setup script
    const peerIfaceName = d.iface;
    let script = '#!/bin/bash\n';
    script += '# ─── WireGuard Peer Setup ───────────────────────\n';
    script += '# Generated by FloppyOps Lite\n';
    if (d.peerName) script += '# Peer: ' + wgShComment(d.peerName) + '\n';
    script += '# Server: ' + wgShComment(d.iface + ' @ ' + (d.peerEndpoint || 'unknown')) + '\n';
    script += '# ────────────────────────────────────────────────\n\n';
    script += 'set -e\n';
    script += 'IFACE=' + wgShQuote(peerIfaceName) + '\n';
    script += 'CONF="/etc/wireguard/${IFACE}.conf"\n\n';
    script += '# 0. Root-Check\n';
    script += 'if [ "$(id -u)" -ne 0 ]; then echo "Bitte als root ausführen"; exit 1; fi\n\n';
    script += '# 1. Bestehende WireGuard-Configs prüfen\n';
    script += 'EXISTING=$(ls /etc/wireguard/*.conf 2>/dev/null)\n';
    script += 'if [ -n "$EXISTING" ]; then\n';
    script += '    echo ""\n';
    script += '    echo "\u26a0  Bestehende WireGuard-Configs gefunden:"\n';
    script += '    for f in $EXISTING; do\n';
    script += '        NAME=$(basename "$f" .conf)\n';
    script += '        STATUS=$(systemctl is-active "wg-quick@${NAME}" 2>/dev/null || echo "inactive")\n';
    script += '        echo "   - ${NAME}.conf  [${STATUS}]"\n';
    script += '    done\n';
    script += '    echo ""\n';
    script += '    if [ -f "$CONF" ]; then\n';
    script += '        echo "Achtung: ${CONF} existiert bereits"\n';
    script += '        read -p "Überschreiben? (j/N): " OVERWRITE\n';
    script += '        if [ "$OVERWRITE" != "j" ] && [ "$OVERWRITE" != "J" ]; then\n';
    script += '            echo "Abgebrochen."; exit 0\n';
    script += '        fi\n';
    script += '        echo ">> Stoppe bestehenden Tunnel..."\n';
    script += '        systemctl stop "wg-quick@${IFACE}" 2>/dev/null || true\n';
    script += '    fi\n';
    script += 'fi\n\n';
    script += '# 2. WireGuard installieren\n';
    script += 'if ! command -v wg &>/dev/null; then\n';
    script += '    echo ">> WireGuard wird installiert..."\n';
    script += '    apt-get update -qq && apt-get install -y -qq wireguard >/dev/null\n';
    script += 'fi\n\n';
    script += '# 3. Config schreiben\n';
    const tag = wgHeredocTag(peerConf);
    script += 'cat > "$CONF" << \'' + tag + '\'\n';
    script += peerConf;
    script += tag + '\n\n';
    script += 'chmod 600 "$CONF"\n\n';
    script += '# 4. Tunnel starten + Autostart\n';
    script += 'systemctl enable "wg-quick@${IFACE}"\n';
    script += 'systemctl start "wg-quick@${IFACE}"\n\n';
    script += 'echo ""\n';
    script += 'echo "\u2713 WireGuard Peer konfiguriert und gestartet"\n';
    script += 'echo "  Interface: ${IFACE}"\n';
    script += 'echo "  Tunnel-IP: ' + d.peerIp + '"\n';
    script += 'echo ""\n';
    script += 'wg show "${IFACE}"\n';

    // Server-side allowed IPs: just the peer's tunnel IP /32
    const peerIpOnly = d.peerIp.split('/')[0];
    d._serverAllowedIps = peerIpOnly + '/32';

    _wgPeerData._peerConf = peerConf;
    _wgPeerData._script = script;

    document.getElementById('wgAddPeerTitle').textContent = T.step2of2;
    document.getElementById('wgAddPeerBody').innerHTML = `
        <div style="margin-bottom:14px">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">
                <div style="font-size:.8rem;font-weight:600;display:flex;align-items:center;gap:6px">
                    <span style="color:var(--green)">&#9679;</span> ${T.peer_config}: ${escapeHtml(peerIfaceName)}.conf
                </div>
                <div style="display:flex;gap:4px">
                    <button class="btn btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('wgPeerConfPre').textContent);toast('${T.copy_config}!')">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    </button>
                    <button class="btn btn-sm btn-green" onclick="wgDownloadFile('${escapeJsArg(peerIfaceName)}.conf', document.getElementById('wgPeerConfPre').textContent)">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        .conf
                    </button>
                </div>
            </div>
            <pre id="wgPeerConfPre" style="background:rgba(0,0,0,.3);border:1px solid var(--border-subtle);border-radius:8px;padding:10px 12px;font-family:var(--mono);font-size:.8rem;line-height:1.6;overflow-x:auto;margin:0;color:var(--text2);max-height:180px">${escapeHtml(peerConf)}</pre>
        </div>
        <div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">
                <div style="font-size:.8rem;font-weight:600;display:flex;align-items:center;gap:6px">
                    <span style="color:var(--blue)">&#9679;</span> ${T.setup_script}
                </div>
                <div style="display:flex;gap:4px">
                    <button class="btn btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('wgScriptPre').textContent);toast('${T.copy_script}!')">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    </button>
                    <button class="btn btn-sm btn-green" onclick="wgDownloadFile('wg-peer-setup.sh', document.getElementById('wgScriptPre').textContent)">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        .sh
                    </button>
                </div>
            </div>
            <pre id="wgScriptPre" style="background:var(--bg2);border:1px solid var(--border-subtle);border-radius:8px;padding:10px 12px;font-family:var(--mono);font-size:.8rem;line-height:1.5;overflow-x:auto;margin:0;color:var(--blue);max-height:220px">${escapeHtml(script)}</pre>
            <div style="font-size:.8rem;color:var(--text3);margin-top:6px">${T.setup_script_hint}</div>
        </div>
    `;
    document.getElementById('wgAddPeerFoot').innerHTML = `
        <button class="btn" onclick="wgAddPeerStep1()">&larr; ${T.back}</button>
        <button class="btn btn-accent" id="wgAddPeerBtn" onclick="wgAddPeerCreate()">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
            ${T.add_peer}
        </button>
    `;
}

async function wgAddPeerCreate() {
    const d = _wgPeerData;
    const btn = document.getElementById('wgAddPeerBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="loading-spinner" style="width:12px;height:12px;border-width:1.5px"></span>'; }

    try {
        const res = await api('wg-add-peer', 'POST', {
            iface: d.iface,
            peer_public_key: d.peerPubKey,
            peer_name: d.peerName || '',
            allowed_ips: d._serverAllowedIps,
            psk: d.psk,
            keepalive: d.keepalive,
            client_private_key: d.peerPrivKey,
            client_address: d.peerIp,
            client_dns: d.peerDns,
            client_allowed_ips: d.peerRoutes,
            client_endpoint: d.peerEndpoint,
        });

        if (res.ok) {
            toast(T.peer_added + (res.live ? ' (live)' : ''));
            closeModal('wgAddPeerModal');
            loadWg();
            wgShowRestartBanner(d.iface, d.iface + ': Peer hinzugefügt. Neustart empfohlen.');
        } else {
            toast(res.error || 'Fehler', 'error');
            if (btn) { btn.disabled = false; btn.textContent = T.add_peer; }
        }
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
        if (btn) { btn.disabled = false; btn.textContent = T.add_peer; }
    }
}

async function wgRemovePeer(iface, pubkey) {
    if (!await appConfirm(T.remove_peer, T.confirm_remove_peer)) return;
    try {
        const res = await api('wg-remove-peer', 'POST', { iface, public_key: pubkey });
        if (res.ok) {
            toast(T.peer_removed);
            loadWg();
        } else {
            toast(res.error || 'Fehler', 'error');
        }
    } catch (e) { toast('Fehler: ' + e.message, 'error'); }
}

async function wgDelete(iface) {
    if (!await appConfirm(iface, T.confirm_delete_tunnel)) return;
    try {
        const res = await api('wg-delete', 'POST', { iface });
        if (res.ok) {
            toast((T.tunnel_deleted || 'WireGuard-Netz gelöscht') + ': ' + iface);
            loadWg();
        } else {
            toast(res.error || 'Fehler', 'error');
        }
    } catch (e) {
        toast('Fehler: ' + e.message, 'error');
    }
}
