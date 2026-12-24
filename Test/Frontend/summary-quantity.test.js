'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
let mixin, enabled = false, current = {items_qty: '1.0000'}, reads = 0;
vm.runInNewContext(fs.readFileSync('view/frontend/web/js/summary-quantity.js', 'utf8'), {
    document: {querySelector: () => enabled},
    define: (_, factory) => { mixin = factory({totals() { reads++; return current; }}); }
});
const summary = mixin({extend: fields => ({_super: () => 9, ...fields})});
assert.equal(summary.getItemsQty(), 9);
assert.equal(reads, 0);
enabled = true;
for (const qty of [1, 2, 1, 1.5, 0]) {
    current = {items_qty: String(qty)};
    assert.equal(summary.getItemsQty(), qty);
}
assert.equal(reads, 5);
current = null;
assert.equal(summary.getItemsQty(), 9);
current = {};
assert.equal(summary.getItemsQty(), 9);
console.log('Live order summary quantity passed.');
