define(['mage/translate'], function ($t) {
    'use strict';

    function element(tag, style, text) {
        const node = document.createElement(tag);

        if (style) {
            node.className = style;
        }
        if (text) {
            node.textContent = text;
        }

        return node;
    }

    function button(style, text, action) {
        const control = element('button', style, text);

        control.type = 'button';
        control.addEventListener('click', action);
        return control;
    }

    function options(control, choices, current) {
        control.replaceChildren();
        Object.entries(choices).forEach(function (entry) {
            const option = element('option', '', entry[1]);

            option.value = entry[0];
            control.appendChild(option);
        });
        if (!Object.hasOwn(choices, current)) {
            const unavailable = element('option', '', $t('Unavailable (%1)').replace('%1', function () {
                return current;
            }));

            unavailable.value = current;
            control.appendChild(unavailable);
        }
        control.value = current;
    }

    return function (config, section) {
        const definition = JSON.parse(section.dataset.conditionsDefinition);
        const builder = section.querySelector('[data-conditions-builder]');
        const status = section.querySelector('[data-conditions-status]');
        const fieldChoices = {'': $t('Select a field')};
        const matchChoices = {all: $t('All'), any: $t('Any')};
        const groupList = element('div', 'kkgift-condition-groups');
        const groups = [];
        const empty = element('p', 'kkgift-hint', $t('No condition groups. The other eligibility settings still apply.'));
        let counter = 0;

        Object.entries(definition.fields).forEach(function (entry) {
            fieldChoices[entry[0]] = entry[1][0];
        });

        function field(label, control, help) {
            const wrapper = element('div', 'kkgift-field');
            const title = element('label', '', label);

            counter += 1;
            control.id = 'kkgift-condition-control-' + counter;
            title.htmlFor = control.id;
            wrapper.appendChild(title);
            if (help) {
                help.id = control.id + '-help';
                control.setAttribute('aria-describedby', help.id);
            }
            wrapper.appendChild(control);
            if (help) {
                wrapper.appendChild(help);
            }

            return wrapper;
        }

        function select() {
            return element('select', 'admin__control-select');
        }

        function nameFields() {
            const prefix = 'campaign[conditions]';
            rootMatch.name = prefix + '[match]';
            empty.hidden = groups.length !== 0;
            addGroup.disabled = groups.length >= 8;

            groups.forEach(function (group, index) {
                const groupName = prefix + '[groups][' + index + ']';
                group.legend.textContent = $t('Group %1').replace('%1', index + 1);
                group.match.name = groupName + '[match]';
                group.add.disabled = group.rows.length >= 12;
                group.remove.setAttribute('aria-label', $t('Remove group %1').replace('%1', index + 1));

                group.rows.forEach(function (row, rowIndex) {
                    const rule = groupName + '[rules][' + rowIndex + ']';
                    row.field.name = rule + '[field]';
                    row.operator.name = rule + '[operator]';
                    row.value.name = rule + '[value]';
                    row.attribute.name = rule + '[attribute]';
                    row.remove.setAttribute('aria-label', $t('Remove rule %1 from group %2')
                        .replace('%1', rowIndex + 1).replace('%2', index + 1));
                });
            });
        }

        function updated(message) {
            nameFields();
            status.textContent = message;
            section.dispatchEvent(new Event('input', {bubbles: true}));
        }

        function addRule(group, record) {
            const row = {
                node: element('div', 'kkgift-condition-rule'),
                field: select(),
                operator: select(),
                value: element('textarea', 'admin__control-textarea'),
                attribute: element('input', 'admin__control-text')
            };
            const help = element('span', 'kkgift-hint');
            const attributeHelp = element('span', 'kkgift-hint', $t('Enter a catalog attribute code such as color.'));
            const attributeField = field($t('Attribute code'), row.attribute, attributeHelp);

            row.value.rows = 2;
            row.value.maxLength = 2000;
            row.value.value = record.value;
            row.attribute.value = record.attribute;
            row.attribute.type = 'text';
            row.remove = button('kkgift-link kkgift-danger', $t('Remove rule'), function () {
                const index = group.rows.indexOf(row);

                row.node.remove();
                group.rows.splice(index, 1);
                updated($t('Rule removed.'));
                (group.rows[index]?.field || group.rows[index - 1]?.field || group.add).focus();
            });

            function sync(operator) {
                const settings = Object.hasOwn(definition.fields, row.field.value)
                    ? definition.fields[row.field.value] : ['', '', ''];
                const operators = Object.assign({'': $t('Select an operator')}, definition.operators[settings[1]]);
                const usesAttribute = row.field.value === 'attribute';

                options(row.operator, operators, operator);
                attributeField.hidden = !usesAttribute;
                row.attribute.disabled = !usesAttribute;
                row.value.inputMode = settings[1] === 'number' ? 'decimal' : 'text';
                help.textContent = settings[2];
                help.hidden = !settings[2];
            }

            options(row.field, fieldChoices, record.field);
            sync(record.operator);
            row.field.addEventListener('change', function () {
                sync('');
            });
            row.node.appendChild(field($t('Field'), row.field));
            row.node.appendChild(field($t('Operator'), row.operator));
            row.node.appendChild(field($t('Value'), row.value, help));
            row.node.appendChild(attributeField);
            row.node.appendChild(row.remove);
            group.rules.appendChild(row.node);
            group.rows.push(row);
            return row;
        }

        function createGroup(record) {
            const group = {
                node: element('fieldset', 'kkgift-condition-group'),
                legend: element('legend', 'kkgift-condition-legend'),
                match: select(),
                rules: element('div', 'kkgift-condition-rules'),
                rows: []
            };
            const bar = element('div', 'kkgift-condition-bar');

            options(group.match, matchChoices, record.match);
            group.add = button('action-secondary', $t('Add Rule'), function () {
                const row = addRule(group, {field: '', operator: '', value: '', attribute: ''});

                updated($t('Rule added.'));
                row.field.focus();
            });
            group.remove = button('kkgift-link kkgift-danger', $t('Remove group'), function () {
                const index = groups.indexOf(group);

                group.node.remove();
                groups.splice(index, 1);
                updated($t('Condition group removed.'));
                (groups[index]?.match || groups[index - 1]?.match || addGroup).focus();
            });

            group.node.appendChild(group.legend);
            bar.appendChild(field($t('Match rules in this group'), group.match));
            bar.appendChild(group.remove);
            group.node.appendChild(bar);
            group.node.appendChild(group.rules);
            group.node.appendChild(group.add);
            record.rules.forEach(function (rule) {
                addRule(group, rule);
            });
            groupList.appendChild(group.node);
            groups.push(group);
            return group;
        }

        const rootMatch = select();
        const header = element('div', 'kkgift-condition-bar');
        const addGroup = button('action-secondary', $t('Add Group'), function () {
            const group = createGroup({match: 'all', rules: [{field: '', operator: '', value: '', attribute: ''}]});

            updated($t('Condition group added.'));
            group.match.focus();
        });

        options(rootMatch, matchChoices, definition.initial.match);
        header.appendChild(field($t('Match condition groups'), rootMatch));
        header.appendChild(addGroup);
        definition.initial.groups.forEach(createGroup);
        builder.replaceChildren(header, groupList, empty);
        nameFields();
    };
});
