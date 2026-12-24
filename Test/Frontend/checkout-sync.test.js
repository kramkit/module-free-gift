'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const refreshes = [], section = {inert: false, querySelector: () => null};
const document = {
    querySelectorAll: () => [section],
    querySelector: selector => selector.includes('price-summary') ? section : null
};
let shippingUpdates = 0, subscriptions = 0;
const current = {getKey: () => 'address', getCacheKey: () => 'cached'};
function address(value) {
    if (arguments.length) { assert.equal(value, current); shippingUpdates++; }
    return current;
}
const quote = {
    shippingAddress: address, isVirtual: () => false,
    totals: {subscribe: () => subscriptions++}
};
const config = {quoteItemData: [{item_id: 1, qty: 1, sku: 'PAID'}], imageData: {}};
const items = [{item_id: 1, qty: 2}, {item_id: 2, qty: 1, sku: 'GIFT'}];
const rates = {set: (key, value) => refreshes.push([key, value])};
let paidStep = false, totalsRequests = 0, paymentRequests = 0;
const steps = {isProcessed: () => paidStep};
const totals = () => ({
    done(callback) { totalsRequests++; callback({items}); return this; },
    fail() {}
});
const payment = () => ({
    done(callback) { paymentRequests++; callback({totals: {items}}); return this; },
    fail() {}
});
const window = {
    checkoutConfig: config, addEventListener() {}, setTimeout, clearTimeout,
    require: (names, ready) => ready(quote, rates, payment, totals, steps)
};
vm.runInNewContext(fs.readFileSync('view/frontend/web/js/checkout-sync.js', 'utf8'), {window, document});
const adapter = window.KramKitGiftCheckout;
(async () => {
    adapter.lock(true);
    assert.equal(section.inert, true);
    adapter.watch(() => {});
    assert.equal(subscriptions, 1);
    await adapter.refresh({offers: [{options: [{sku: 'GIFT', name: 'Sample', image: '/sample.png'}]}],
        gift_lines: [{id: 2, sku: 'GIFT'}]});
    adapter.lock(false);
    assert.equal(section.inert, false);
    assert.equal(config.quoteItemData[0].sku, 'PAID');
    assert.equal(config.quoteItemData[0].qty, 2);
    assert.equal(config.quoteItemData[1].sku, 'GIFT');
    assert.equal(config.imageData[2].src, '/sample.png');
    assert.equal(shippingUpdates, 1);
    assert.deepEqual(refreshes, [['address', null], ['cached', null]]);
    assert.equal(totalsRequests, 1);
    assert.equal(paymentRequests, 0);
    paidStep = true;
    await adapter.refresh({});
    assert.equal(totalsRequests, 1);
    assert.equal(paymentRequests, 1);
    refreshes.length = 0;
    window.Magewire = {find: id => ({call: method => { refreshes.push([id, method]); return Promise.resolve(); }})};
    await adapter.refresh({});
    assert.deepEqual(refreshes, [['price-summary.cart-items', '$refresh'], ['price-summary.total-segments', '$refresh']]);
    document.querySelector = () => null;
    await assert.rejects(adapter.refresh({}));
    console.log('Checkout refresh adapters passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
