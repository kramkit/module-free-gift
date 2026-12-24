/* Run with node Test/Frontend/offers.test.js from the module directory. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Node {
    constructor(tag) { this.tag = tag; this.children = []; this.dataset = {}; this.attributes = {}; this.classList = {contains: () => false}; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren() { this.children = []; }
    setAttribute(key, value) { this.attributes[key] = value; }
    addEventListener(name, callback) { this[name] = callback; }
    removeAttribute(key) { delete this.attributes[key]; }
    checkValidity() { return true; }
    focus() { this.focused = true; }
    scrollIntoView() {}
    querySelector() { return null; }
    querySelectorAll() { return []; }
}
const root = new Node('div');
root.dataset.giftConfig = JSON.stringify({settings: {placement: 'checkout', offersUrl: '/offers', updateUrl: '/save', cartUrl: '/cart'}, translations: {}});
const productRoot = new Node('div');
productRoot.dataset.giftConfig = JSON.stringify({settings: {placement: 'product', offersUrl: '/offers', updateUrl: '/save', cartUrl: '/cart'}, translations: {}});
const document = {
    readyState: 'complete', body: new Node('body'), documentElement: {lang: 'en'},
    cookie: 'form_key=test-key', querySelector: () => null,
    createElement: tag => new Node(tag), querySelectorAll: () => [root, productRoot], addEventListener() {}
};
let refreshed = 0, busy = [];
const window = {dispatchEvent() {}, KramKitGiftCheckout: {watch() {}, lock(state) { busy.push(state); },
    refresh() { refreshed++; return Promise.resolve(); }}, location: {href: 'https://shop.example/'}, addEventListener() {}, setInterval() { return 1; }, clearInterval() {}};
const offer = {id: 4, token: 'test-token', banner: {enabled: 1, checkout: 1, category: 1, headline: 'Visit <here>'}, title: '<img src=x onerror=alert(1)>', eligible: true, limit: 1, options: [{sku: 'BLUE', name: 'Blue gift', free: true, max: 1, recommended: true}], selected: {}, ends_at: ''};
let requests = 0;
const teaser = {title: 'Locked offer', eligible: false, limit: 0, progress: 0.5, remaining: '2', options: [{sku: '__proto__', name: 'Preview item', details: 'Includes 2 × <img>', image: '', url: '', price: '$0', original: '$2', free: true, full_discount: true, max: 0}], selected: {}, ends_at: ''};
let saved;
const context = {document, window, URL, URLSearchParams, Intl, Date, Number, JSON, CustomEvent: class {}, fetch: (url, opts) => {
    if (url === '/save') {
        saved = new URLSearchParams(opts.body);
        return Promise.resolve({ok: true, json: () => Promise.resolve({success: true,
            offers: [Object.assign({}, offer, {selected: {BLUE: 1}})]})});
    }
    requests++; return Promise.resolve({ok: true, json: () => Promise.resolve({offers: [offer, teaser]})}); }};
vm.runInNewContext(fs.readFileSync('view/frontend/web/js/banner.js', 'utf8'), context);
vm.runInNewContext(fs.readFileSync('view/frontend/web/js/offers.js', 'utf8'), context);
setImmediate(async () => {
    function all(node) { return [node, ...node.children.flatMap(all)]; }
    const nodes = all(root);
    assert(nodes.some(node => node.textContent === offer.title), 'offer text is rendered literally');
    assert(!nodes.some(node => node.tag === 'img'), 'offer title cannot create markup');
    assert(nodes.some(node => node.textContent === 'Visit <here>'), 'merchant copy remains text');
    assert(nodes.some(node => node.textContent === 'Recommended'), 'suggestion is visible');
    assert(!nodes.some(node => node.tag === 'a' && node.href === '/cart'), 'choice stays at checkout');
    const pick = nodes.find(node => node.className === 'kk-gift-pick');
    assert.equal(pick.attributes['aria-pressed'], 'false', 'suggestion does not select a gift');
    pick.click();
    assert.equal(pick.attributes['aria-pressed'], 'true');
    nodes.find(node => node.textContent === 'Save choices').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(JSON.parse(saved.get('items')), {BLUE: 1});
    assert.equal(saved.get('form_key'), 'test-key');
    assert.equal(saved.get('token'), 'test-token');
    assert.equal(saved.get('action'), 'save');
    assert.deepEqual(busy, [true, false]);
    assert.equal(refreshed, 1, 'checkout refreshes after saving');
    assert(all(root).some(node => node.textContent === 'Selected'), 'refreshed selection is retained');
    const productNodes = all(productRoot);
    assert.equal(requests, 1, 'placements share an in-flight offers request');
    assert(productNodes.some(node => node.textContent === 'Preview item'), 'locked offer shows its products');
    assert(productNodes.some(node => node.textContent === '100% off'), 'free reward shows the selected discount format');
    assert(productNodes.some(node => node.tag === 's' && node.textContent === '$2'), 'catalog value remains visible');
    assert(productNodes.some(node => node.textContent === 'Includes 2 × <img>'), 'bundle contents are plain text');
    assert(!productNodes.some(node => node.tag === 'img'), 'empty image URL is not rendered');
    assert(!productNodes.some(node => node.tag === 'a' && node.textContent === 'Preview item'), 'empty product URL is not rendered');
    console.log('Storefront rendering passed');
});
