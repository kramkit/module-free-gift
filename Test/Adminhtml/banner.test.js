'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Element {
    constructor(tag) {
        this.tag = tag;
        this.fields = new Map();
        this.attributes = new Map();
        this.events = new Map();
        this.children = [];
        this.value = '';
    }
    querySelector(selector) {
        if (!this.fields.has(selector)) { this.fields.set(selector, new Element(selector)); }
        return this.fields.get(selector);
    }
    querySelectorAll() { return []; }
    replaceChildren() { this.children = []; }
    appendChild(child) { this.children.push(child); }
    addEventListener(event, callback) { this.events.set(event, callback); }
    emit(event) { this.events.get(event)(); }
    setAttribute(name, value) { this.attributes.set(name, value); }
    getAttribute(name) { return this.attributes.get(name); }
    removeAttribute(name) { this.attributes.delete(name); }
    toggleAttribute(name, state) {
        if (state) { this.setAttribute(name, ''); } else { this.removeAttribute(name); }
    }
}

let initialize;
vm.runInNewContext(fs.readFileSync('view/adminhtml/web/js/editor.js', 'utf8'), {
    document: {createElement: tag => new Element(tag)},
    define: (_, factory) => { initialize = factory(text => text); }
});
const workspace = new Element('main');
const editor = workspace.querySelector('#kkgift-editor-form');
editor.elements = {namedItem: name => editor.querySelector(name)};
const builder = editor.querySelector('[data-banner-builder]');
const preview = builder.querySelector('[data-banner-preview]');
const image = builder.querySelector('[data-banner-image]');
const copy = builder.querySelector('[data-banner-text]');
const note = builder.querySelector('[data-banner-note]');
const mobile = builder.querySelector('[data-banner-mobile]');
const field = key => editor.elements.namedItem('campaign[banner][' + key + ']');
const option = key => builder.querySelector('[name="campaign[banner][' + key + ']"][type="checkbox"]');
const title = editor.elements.namedItem('campaign[title]');
title.value = 'Holiday selection';
field('palette').value = 'ocean';
field('layout').value = 'split';
initialize({}, workspace);
assert.match(preview.className, /--ocean .*--split/);
assert.match(note.textContent, /Preview only/);
assert.ok(image.attributes.has('hidden'));
assert.deepEqual(copy.children.map(node => node.textContent), ['Holiday selection', 'Choose your gift']);
title.value = 'Café gift';
title.emit('input');
assert.equal(copy.children[0].textContent, title.value);
option('enabled').checked = true;
option('image').checked = true;
field('palette').value = 'forest';
field('layout').value = 'centered';
builder.emit('change');
assert.match(preview.className, /--forest .*--centered/);
assert.match(note.textContent, /gift icon/);
assert.ok(!image.attributes.has('hidden'));
const parts = ['Today', 'Select <one>', 'Choose a colour', 'See gifts'];
['eyebrow', 'headline', 'body', 'cta'].forEach((key, index) => { field(key).value = parts[index]; });
builder.emit('input');
assert.deepEqual(copy.children.map(node => node.textContent), parts);
assert.deepEqual(copy.children.map(node => node.tag), ['div', 'strong', 'p', 'span']);
for (const state of [true, false]) {
    mobile.emit('click');
    assert.equal(mobile.getAttribute('aria-pressed'), String(state));
    assert.equal(preview.attributes.has('data-narrow'), state);
}
console.log('Campaign banner editor preview passed.');
