(function (global) {
    const LOSS_RING = '#111827';
    const BILL_RING = '#7c3aed';

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        })[character]);
    }

    /** Fill = lease status; ring = bill anomaly (purple) or loss (dark). */
    function markerStyle(point, statusColors) {
        const flagged = Boolean(point.loss || point.bill_anomaly);
        return {
            radius: flagged ? 8 : 6,
            fillColor: statusColors[point.lease_status] || '#6b7280',
            fillOpacity: 0.9,
            color: point.bill_anomaly ? BILL_RING : (point.loss ? LOSS_RING : '#ffffff'),
            weight: flagged ? 3 : 1,
        };
    }

    function popupHtml(point, site360Url) {
        const badges = [];
        if (point.loss) badges.push('<span class="badge text-bg-dark">Loss</span>');
        if (point.bill_anomaly) badges.push('<span class="badge" style="background:#7c3aed">Bill anomaly</span>');
        const url = new URL(site360Url, 'http://localhost');
        url.searchParams.set('site', point.site_id);
        const href = site360Url.startsWith('http') ? url.toString() : url.pathname + url.search;

        return `<div class="site-map-popup">
            <div class="fw-semibold">${escapeHtml(point.site_id)}</div>
            <div>${escapeHtml(point.site_name || '-')}</div>
            <div class="small text-muted">${escapeHtml(point.category_label)}</div>
            <div class="small mt-1">${escapeHtml(point.lease_status)}${point.end_date ? ' · ' + escapeHtml(point.end_date) : ''}</div>
            ${badges.length ? '<div class="mt-1 d-flex gap-1">' + badges.join('') + '</div>' : ''}
            <a class="d-inline-block mt-2" href="${escapeHtml(href)}">Open Site 360°</a>
        </div>`;
    }

    function matches(point, filters) {
        if (!filters.categories.includes(point.category)) return false;
        if (filters.status && point.lease_status !== filters.status) return false;
        if (filters.lossOnly && !point.loss) return false;
        if (filters.billOnly && !point.bill_anomaly) return false;
        return true;
    }

    function readFilters(root) {
        return {
            categories: [...root.querySelectorAll('[data-map-category]:checked')].map(input => input.value),
            status: root.querySelector('[data-map-status]')?.value || '',
            lossOnly: Boolean(root.querySelector('[data-map-loss]')?.checked),
            billOnly: Boolean(root.querySelector('[data-map-bill]')?.checked),
        };
    }

    async function render(root) {
        if (!root || root.dataset.mapReady || typeof global.L === 'undefined') return;
        root.dataset.mapReady = '1';
        const statusColors = JSON.parse(root.dataset.statusColors || '{}');
        const site360Url = root.dataset.site360Url;
        const counter = root.querySelector('[data-map-count]');
        const map = global.L.map(root.querySelector('[data-map-canvas]'), { preferCanvas: true }).setView([-2.5, 118], 5);
        global.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
        }).addTo(map);
        const cluster = global.L.markerClusterGroup({ chunkedLoading: true, showCoverageOnHover: false });
        map.addLayer(cluster);

        let points = [];
        try {
            const response = await fetch(root.dataset.dataUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            points = (await response.json()).points || [];
        } catch (_) {
            if (counter) counter.textContent = 'The map data could not be loaded. Reload the page to try again.';
            return;
        }

        const draw = (fit) => {
            const filters = readFilters(root);
            cluster.clearLayers();
            const markers = points.filter(point => matches(point, filters)).map(point =>
                global.L.circleMarker([point.lat, point.lon], markerStyle(point, statusColors))
                    .bindPopup(popupHtml(point, site360Url)));
            cluster.addLayers(markers);
            if (counter) counter.textContent = `${markers.length.toLocaleString('id-ID')} of ${points.length.toLocaleString('id-ID')} sites shown`;
            if (fit && markers.length) map.fitBounds(cluster.getBounds(), { padding: [24, 24], maxZoom: 14 });
        };
        root.querySelectorAll('[data-map-category], [data-map-status], [data-map-loss], [data-map-bill]')
            .forEach(input => input.addEventListener('change', () => draw(false)));
        draw(true);
    }

    function init() {
        document.querySelectorAll('[data-site-overview-map]').forEach(root => { render(root); });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
        else init();
    }
    global.siteOverviewMap = { markerStyle, popupHtml, matches, escapeHtml };
})(globalThis);
