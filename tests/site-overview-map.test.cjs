const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

function loadMap() {
    const context = vm.createContext({ URL });
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../public/js/site-overview-map.js'), 'utf8'), context);
    return context.siteOverviewMap;
}

const colors = { 'Sudah berakhir': '#b91c1c', 'Aman (>180 hari)': '#15803d' };
const point = {
    site_id: 'JKT001', site_name: 'Site <b>Satu</b>', category: 'sewa_lahan', category_label: 'Sewa Lahan',
    lat: -6.2, lon: 106.8, lease_status: 'Sudah berakhir', end_date: '2026-01-31', loss: false, bill_anomaly: false,
};

test('marker fill follows the lease status and rings flag loss or bill anomalies', () => {
    const map = loadMap();
    assert.equal(map.markerStyle(point, colors).fillColor, '#b91c1c');
    assert.equal(map.markerStyle(point, colors).weight, 1);
    assert.equal(map.markerStyle({ ...point, lease_status: 'Unknown' }, colors).fillColor, '#6b7280');

    const loss = map.markerStyle({ ...point, loss: true }, colors);
    assert.equal(loss.color, '#111827');
    assert.equal(loss.weight, 3);
    assert.equal(loss.radius, 8);
    // A bill anomaly ring wins over the loss ring.
    assert.equal(map.markerStyle({ ...point, loss: true, bill_anomaly: true }, colors).color, '#7c3aed');
});

test('popup escapes site data and links to Site 360', () => {
    const html = loadMap().popupHtml({ ...point, loss: true }, 'https://simawar.test/data-potensi/site-360');
    assert.ok(html.includes('Site &lt;b&gt;Satu&lt;/b&gt;'));
    assert.ok(!html.includes('<b>Satu</b>'));
    assert.ok(html.includes('href="https://simawar.test/data-potensi/site-360?site=JKT001"'));
    assert.ok(html.includes('Loss'));
    assert.ok(html.includes('2026-01-31'));
});

test('filters combine category, status and flags', () => {
    const map = loadMap();
    const all = { categories: ['sewa_lahan', 'combat'], status: '', lossOnly: false, billOnly: false };
    assert.equal(map.matches(point, all), true);
    assert.equal(map.matches(point, { ...all, categories: ['combat'] }), false);
    assert.equal(map.matches(point, { ...all, status: 'Aman (>180 hari)' }), false);
    assert.equal(map.matches(point, { ...all, lossOnly: true }), false);
    assert.equal(map.matches({ ...point, bill_anomaly: true }, { ...all, billOnly: true }), true);
});
