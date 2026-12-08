const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

const dashboard = fs.readFileSync(path.join(__dirname, '../resources/views/dashboard/master.blade.php'), 'utf8');

test('dashboard escapes uploaded site data before inserting it as HTML', () => {
    // Regression guard for stored XSS: these sinks once used raw values.
    for (const raw of ['data-owner="${item.name}"', '>${item.name}<', '>${site.site_id ||', '>${site.site_name ||', '>${site.alamat ||', 'title="${site.site_name']) {
        assert.ok(!dashboard.includes(raw), `unescaped sink still present: ${raw}`);
    }
    for (const safe of ['data-owner="${escapeAttr(item.name)}"', '${escapeAttr(site.site_name || \'—\')}', '${escapeAttr(site.alamat || \'—\')}']) {
        assert.ok(dashboard.includes(safe), `expected escaped sink: ${safe}`);
    }
});

test('escapeAttr neutralises markup and quotes', () => {
    const source = dashboard.match(/function escapeAttr\(value\) \{[\s\S]*?\n    \}/);
    assert.ok(source, 'escapeAttr helper not found');
    const context = vm.createContext({});
    vm.runInContext(`${source[0]}; globalThis.escapeAttr = escapeAttr;`, context);

    assert.equal(
        context.escapeAttr('<img src=x onerror="alert(1)">'),
        '&lt;img src=x onerror=&quot;alert(1)&quot;&gt;'
    );
    assert.equal(context.escapeAttr("O'Brien & Co"), 'O&#39;Brien &amp; Co');
    assert.equal(context.escapeAttr(null), '');
    assert.equal(context.escapeAttr(12), '12');
});
