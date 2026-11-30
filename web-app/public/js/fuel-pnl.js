/**
 * Fuel Capacity P&L modal behaviour.
 *
 * Configuration comes from data attributes on #fuelPnlModal (written by
 * templates/fuel/_pnl_modal.html.twig), so this file stays a static asset:
 *   data-pnl-endpoint-compute | -download | -save
 *   data-pnl-csrf
 */
(function () {
    'use strict';

    const root = document.getElementById('fuelPnlModal');
    const form = document.getElementById('fuelPnlForm');
    if (!root || !form) { return; }

    const el = (id) => document.getElementById(id);

    const ENDPOINTS = {
        compute: root.dataset.pnlEndpointCompute,
        download: root.dataset.pnlEndpointDownload,
        save: root.dataset.pnlEndpointSave
    };
    const CSRF = root.dataset.pnlCsrf || '';

    let lastResult = null;
    let periodChart = null;
    let breakdownChart = null;

    const money = (v) => '₦' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const litres = (v) => Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 3, maximumFractionDigits: 3 }) + ' L';

    function payload() {
        const out = {};
        new FormData(form).forEach((value, key) => { out[key] = value; });
        return out;
    }

    function syncModel() {
        const fleet = el('pnlModelFleet').checked;
        el('pnlResaleFields').hidden = fleet;
        el('pnlFleetFields').hidden = !fleet;
        el('pnlResaleFields').querySelectorAll('input,select').forEach((i) => { i.disabled = fleet; });
        el('pnlFleetFields').querySelectorAll('input,select').forEach((i) => { i.disabled = !fleet; });
        el('pnlKmWrap').hidden = el('pnlUsageUnit').value !== 'km';
    }

    function syncVolumeMode() {
        const explicit = el('pnlVolumeMode').value === 'volume';
        el('pnlDailySoldWrap').hidden = !explicit;
        el('pnlDailySold').disabled = !explicit;
        el('pnlTurnover').disabled = explicit;
    }

    el('pnlModelResale').addEventListener('change', syncModel);
    el('pnlModelFleet').addEventListener('change', syncModel);
    el('pnlVolumeMode').addEventListener('change', syncVolumeMode);
    el('pnlUsageUnit').addEventListener('change', syncModel);

    function showError(messages) {
        const box = el('pnlAlert');
        box.innerHTML = (Array.isArray(messages) ? messages : [messages]).map((m) => '<div>' + String(m).replace(/[<>&]/g, '') + '</div>').join('');
        box.classList.remove('d-none');
    }

    function clearError() { el('pnlAlert').classList.add('d-none'); }

    async function post(url, raw = false) {
        const res = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(payload())
        });
        if (raw) {
            if (!res.ok) { throw new Error(await res.text() || 'Request failed'); }
            return res;
        }
        const json = await res.json().catch(() => ({ ok: false, errors: ['Unexpected server response.'] }));
        if (!res.ok || json.ok === false) { throw new Error((json.errors || ['Unable to calculate.']).join(' \u00b7 ')); }
        return json;
    }

    function render(data) {
        lastResult = data;
        const c = data.currency || '₦';
        el('pnlEmpty').classList.add('d-none');
        el('pnlResultArea').classList.remove('d-none');
        el('pnlSavedNote').classList.add('d-none');

        const status = data.day.status;
        const tone = status === 'profit' ? 'success' : (status === 'loss' ? 'danger' : 'secondary');
        el('pnlBadge').innerHTML =
            '<span class="badge rounded-pill bg-' + tone + ' px-3 py-2">' +
            (status === 'profit' ? 'Profit' : status === 'loss' ? 'Loss' : 'Break-even') +
            ' ' + c + Number(data.day.netProfit).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' / day</span>';

        const rows = [
            ['Revenue', 'revenue'],
            ['Fuel cost', 'fuelCost'],
            ['Shrinkage allowance', 'shrinkageCost'],
            ['Haulage / surcharge', 'haulage'],
            ['Variable OPEX', 'variableOpex'],
            ['Maintenance', 'maintenance'],
            ['Fixed OPEX', 'fixedCost'],
            ['Total cost', 'totalCost'],
            ['Net profit / loss', 'netProfit']
        ];
        el('pnlSummaryBody').innerHTML = rows.map(([label, key]) =>
            '<tr><td>' + label + '</td>' +
            '<td class="text-end">' + c + Number(data.day[key] || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td>' +
            '<td class="text-end">' + c + Number(data.week[key] || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td>' +
            '<td class="text-end">' + c + Number(data.month[key] || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td></tr>'
        ).join('') +
            '<tr class="table-light"><td>Volume</td><td class="text-end">' + litres(data.day.volume) + '</td><td class="text-end">' + litres(data.week.volume) + '</td><td class="text-end">' + litres(data.month.volume) + '</td></tr>' +
            '<tr class="table-light"><td>Margin</td><td class="text-end">' + (data.day.marginPct === null ? '—' : data.day.marginPct + '%') + '</td><td class="text-end">' + (data.week.marginPct === null ? '—' : data.week.marginPct + '%') + '</td><td class="text-end">' + (data.month.marginPct === null ? '—' : data.month.marginPct + '%') + '</td></tr>';

        const meta = data.meta;
        const metrics = [
            ['Capacity', litres(meta.capacity)],
            ['Daily throughput', litres(meta.dailyVolume)],
            ['Capacity runout', meta.capacityTurnoverDays === null ? '—' : meta.capacityTurnoverDays + ' days'],
            ['Operating days / week', meta.operatingDaysPerWeek],
            ['Operating days / month', meta.monthDays],
            [data.model === 'fleet' ? 'Break-even units' : 'Break-even volume', data.model === 'fleet'
                ? (meta.breakEvenUnits === null ? 'Not reachable' : meta.breakEvenUnits)
                : (meta.breakEvenVolume === null ? 'Not reachable' : litres(meta.breakEvenVolume))],
            ['Contribution per unit', money(meta.unitContribution)],
            ['Fixed cost / day', money(meta.fixedCostDay)]
        ];
        el('pnlMetrics').innerHTML = metrics.map(([label, value]) =>
            '<div class="col-6"><div class="small" style="color: var(--text-muted);">' + label + '</div><div class="fw-semibold" style="color: var(--text-main);">' + value + '</div></div>'
        ).join('');

        if (window.Chart) {
            if (periodChart) { periodChart.destroy(); }
            if (breakdownChart) { breakdownChart.destroy(); }
            const labels = data.chart.labels;
            periodChart = new Chart(el('pnlPeriodChart'), {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        { label: 'Revenue', data: data.chart.revenue, backgroundColor: 'rgba(13,148,136,0.85)' },
                        { label: 'Total cost', data: data.chart.cost, backgroundColor: 'rgba(239,68,68,0.75)' },
                        { label: 'Net profit / loss', data: data.chart.profit, backgroundColor: 'rgba(59,130,246,0.85)' }
                    ]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true } } }
            });
            breakdownChart = new Chart(el('pnlBreakdownChart'), {
                type: 'doughnut',
                data: {
                    labels: data.breakdown.map((b) => b.label),
                    datasets: [{ data: data.breakdown.map((b) => Number(b.value)), backgroundColor: ['#0d9488', '#f59e0b', '#3b82f6', '#8b5cf6', '#64748b'] }]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
            });
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearError();
        const btn = el('pnlComputeBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Calculating…';
        try {
            const json = await post(ENDPOINTS.compute);
            render(json.data);
        } catch (error) {
            showError(error.message);
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-calculator me-2"></i>Calculate P&amp;L';
        }
    });

    el('pnlPrintBtn').addEventListener('click', () => {
        document.body.classList.add('pnl-print-active');
        window.print();
        setTimeout(() => document.body.classList.remove('pnl-print-active'), 500);
    });

    el('pnlDownloadBtn').addEventListener('click', async () => {
        clearError();
        try {
            const res = await post(ENDPOINTS.download, true);
            const blob = await res.blob();
            const disposition = res.headers.get('Content-Disposition') || '';
            const match = disposition.match(/filename="?([^";]+)"?/i);
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = match ? match[1] : 'taci-fuel-pnl.pdf';
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 4000);
        } catch (error) {
            showError(error.message);
        }
    });

    el('pnlSaveBtn').addEventListener('click', async () => {
        clearError();
        const btn = el('pnlSaveBtn');
        btn.disabled = true;
        try {
            const json = await post(ENDPOINTS.save);
            const note = el('pnlSavedNote');
            note.innerHTML = 'Saved <strong>' + json.filename + '</strong> (' + Math.round(json.size / 1024) + ' KB, SHA-256 ' + String(json.sha256).slice(0, 12) + '…) · <a href="' + json.downloadUrl + '" target="_blank" rel="noopener">reopen report</a>';
            note.classList.remove('d-none');
        } catch (error) {
            showError(error.message);
        } finally {
            btn.disabled = false;
        }
    });

    syncModel();
    syncVolumeMode();
})();
