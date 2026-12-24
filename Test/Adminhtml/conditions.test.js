/* Run with node Test/Adminhtml/conditions.test.js from the module directory. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

let activeElement;

class Element {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.attributes = {};
        this.dataset = {};
        this.listeners = {};
    }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    replaceChildren(...children) {
        this.children = [];
        children.forEach((child) => this.appendChild(child));
    }

    remove() {
        this.parent.children = this.parent.children.filter((child) => child !== this);
    }

    addEventListener(type, handler) {
        this.listeners[type] = handler;
    }

    dispatchEvent(event) {
        this.listeners[event.type]?.(event);
    }

    setAttribute(name, value) {
        this.attributes[name] = value;
    }

    focus() {
        activeElement = this;
    }

    querySelector(selector) {
        return this.selectors[selector];
    }
}

function descendants(node) {
    return [node, ...node.children.flatMap(descendants)];
}

function named(node, name) {
    return descendants(node).find((element) => element.name === name);
}

function button(node, message) {
    return descendants(node).find((element) => element.tag === 'button' && element.textContent === message);
}

let initialize;
vm.runInNewContext(fs.readFileSync('view/adminhtml/web/js/conditions.js', 'utf8'), {
    define(dependencies, factory) {
        initialize = factory((text) => text);
    },
    document: {createElement: (tag) => new Element(tag)},
    Event
});

const section = new Element('section');
const builder = new Element('div');
const status = new Element('p');
const prefix = 'campaign[conditions]';
const first = prefix + '[groups][0]';
const rule = first + '[rules][0]';
const second = prefix + '[groups][1]';
const hiddenFallback = new Element('input');
let revisions = 0;

builder.appendChild(hiddenFallback);
section.selectors = {'[data-conditions-builder]': builder, '[data-conditions-status]': status};
section.dataset.conditionsDefinition = JSON.stringify({
    fields: {
        subtotal: ['Qualifying subtotal', 'number', 'Base currency subtotal.'],
        attribute: ['Basket product attribute', 'set', 'Enter raw attribute values or option IDs.']
    },
    operators: {number: {gte: 'is at least'}, set: {in: 'includes any of'}},
    initial: {
        match: 'any',
        groups: [
            {match: 'all', rules: [{field: 'subtotal', operator: 'gte', attribute: '', value: 'invalid amount'}]},
            {match: 'any', rules: [{field: 'attribute', operator: 'in', attribute: 'color', value: '42\n61'}]}
        ]
    }
});
section.addEventListener('input', () => revisions++);

initialize({}, section);
assert(!descendants(builder).includes(hiddenFallback), 'remove server-submitted fallback controls after enhancement');
assert.equal(named(builder, prefix + '[match]').value, 'any');
assert.equal(named(builder, first + '[match]').value, 'all');
assert.equal(named(builder, rule + '[value]').value, 'invalid amount', 'retain invalid edited value');
assert.equal(named(builder, rule + '[attribute]').disabled, true, 'exclude unused attribute control from submission');
assert.equal(named(builder, second + '[rules][0][attribute]').value, 'color');
assert.equal(named(builder, second + '[rules][0][value]').value, '42\n61');

const field = named(builder, rule + '[field]');
field.value = 'attribute';
field.dispatchEvent(new Event('change'));
assert.equal(named(builder, rule + '[value]').value, 'invalid amount');
assert.equal(named(builder, rule + '[attribute]').disabled, false);
assert.deepEqual(named(builder, rule + '[operator]').children.map((option) => option.value), ['', 'in']);
assert.equal(named(builder, rule + '[operator]').value, '');

button(builder, 'Add Rule').dispatchEvent(new Event('click'));
assert.equal(activeElement.name, first + '[rules][1][field]');
assert.equal(status.textContent, 'Rule added.');

const firstGroup = descendants(builder).find((element) => element.tag === 'fieldset');
button(firstGroup, 'Remove rule').dispatchEvent(new Event('click'));
assert.equal(activeElement.name, rule + '[field]');
assert.equal(named(builder, first + '[rules][1][field]'), undefined, 'renumber after removing a rule');
assert.equal(status.textContent, 'Rule removed.');

button(firstGroup, 'Remove group').dispatchEvent(new Event('click'));
assert.equal(named(builder, first + '[rules][0][attribute]').value, 'color', 'renumber surviving group');
assert.equal(activeElement.name, first + '[match]');
assert.equal(status.textContent, 'Condition group removed.');

for (let index = 1; index < 8; index++) {
    button(builder, 'Add Group').dispatchEvent(new Event('click'));
    assert.equal(activeElement.name, prefix + '[groups][' + index + '][match]');
}
assert.equal(button(builder, 'Add Group').disabled, true, 'enforce eight-group limit');

const addFirstRule = button(builder, 'Add Rule');
for (let index = 1; index < 12; index++) {
    addFirstRule.dispatchEvent(new Event('click'));
}
assert.equal(addFirstRule.disabled, true, 'enforce twelve-rule limit');
assert.equal(revisions, 21, 'all structural edits notify the basket preview');
console.log('Campaign condition builder rendering and interactions passed');
