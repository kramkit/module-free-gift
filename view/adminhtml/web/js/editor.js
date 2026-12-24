define(['mage/translate'], function ($t) {
    'use strict';

    var presets = {
        spend: {trigger: 'cart', min_amount: 75, mode: 'auto', price_type: 'free', units: 1, cap: 1},
        same: {trigger: 'same', threshold: 2, min_amount: 0, mode: 'auto', price_type: 'free', units: 1, cap: 5},
        choice: {trigger: 'cart', min_amount: 100, mode: 'choose', price_type: 'free', units: 1, cap: 1},
        paid: {trigger: 'cart', min_amount: 75, mode: 'choose', price_type: 'fixed', value: 10, units: 1, cap: 1}
    };
    var numberFormat = new Intl.NumberFormat(undefined, {maximumFractionDigits: 4});

    function line(parent, tag, message) {
        var node = document.createElement(tag);

        node.textContent = message;
        parent.appendChild(node);
        return node;
    }

    function showSimulation(result, simulation) {
        var remainingText = {
            amount: $t('Base subtotal needed for the next award (%1).'),
            distinct: $t('Additional distinct SKUs needed for the next award (%1).'),
            quantity: $t('Additional paid units needed for the next award (%1).')
        };
        var options, list;

        result.replaceChildren();
        if (!simulation || !Object.hasOwn(simulation, 'eligible')) {
            line(result, 'strong', $t('No offer shown'));
            line(result, 'p', $t('Check the audience, store view, paid item and reward stock.'));
            return;
        }

        line(result, 'strong', simulation.eligible ? $t('Basket qualifies') : $t('Basket does not qualify yet'));
        if (simulation.eligible) {
            line(result, 'p', $t('Maximum reward units in this basket (%1).').replace('%1', simulation.limit));
            options = Object.keys(simulation.options || {});
            list = document.createElement('ul');
            options.forEach(function (sku) {
                var option = simulation.options[sku];
                var selected = simulation.selected && Object.hasOwn(simulation.selected, sku)
                    ? simulation.selected[sku]
                    : 0;
                var price = option.price > 0
                    ? $t('%1 each (base currency)').replace('%1', numberFormat.format(option.price))
                    : $t('Free');
                if (Object.hasOwn(option, 'full_discount_amount')) {
                    price = $t('%1 each (base currency) · 100% off')
                        .replace('%1', numberFormat.format(option.full_discount_amount));
                }

                line(list, 'li', $t('%1 • %2 • up to %3 • %4 added automatically')
                    .replace('%2', function () { return price; })
                    .replace('%3', option.max)
                    .replace('%4', selected)
                    .replace('%1', function () { return sku; }));
            });
            result.appendChild(list);
        }

        if (simulation.remaining > 0 && remainingText[simulation.metric]) {
            line(result, 'p', remainingText[simulation.metric].replace('%1', numberFormat.format(simulation.remaining)));
        }
    }

    function setupProductFinder(editor, textarea) {
        var finder = editor.querySelector('[data-product-finder]');
        var query = finder.querySelector('[data-finder-query]');
        var store = finder.querySelector('[data-finder-store]');
        var search = finder.querySelector('[data-finder-search]');
        var status = finder.querySelector('[data-finder-status]');
        var results = finder.querySelector('[data-finder-results]');
        var selectedList = finder.querySelector('[data-finder-selected]');
        var selection = finder.querySelector('[data-finder-selection]');
        var actionStatus = finder.querySelector('[data-finder-action-status]');
        var request;

        function rewardSkus() {
            return Array.from(new Set(textarea.value.split(/[,\r\n]+/).map(function (sku) {
                return sku.trim();
            }).filter(Boolean)));
        }

        function setAction(button, sku, removing) {
            button.textContent = removing ? $t('Remove') : $t('Add');
            button.setAttribute('aria-label', (removing ? $t('Remove %1') : $t('Add %1'))
                .replace('%1', function () { return sku; }));
        }

        function toggle(sku) {
            var skus = rewardSkus();
            var index = skus.indexOf(sku);
            var adding = index === -1;

            if (adding) {
                skus.push(sku);
            } else {
                skus.splice(index, 1);
            }

            textarea.value = skus.join('\n');
            textarea.dispatchEvent(new Event('input', {bubbles: true}));
            actionStatus.textContent = (adding ? $t('%1 added to reward SKUs.') : $t('%1 removed from reward SKUs.'))
                .replace('%1', function () { return sku; });
        }

        function refreshSelection() {
            var skus = rewardSkus();

            results.querySelectorAll('button[data-sku]').forEach(function (button) {
                setAction(button, button.dataset.sku, skus.includes(button.dataset.sku));
            });

            selectedList.replaceChildren();
            selection.hidden = skus.length === 0;
            skus.forEach(function (sku, index) {
                var item = document.createElement('li');
                var button = document.createElement('button');

                line(item, 'span', sku);
                button.type = 'button';
                button.className = 'kkgift-link';
                setAction(button, sku, true);
                button.addEventListener('click', function () {
                    var remaining, next;

                    toggle(sku);
                    remaining = selectedList.querySelectorAll('button');
                    next = remaining[index] || remaining[index - 1] || textarea;
                    next.focus();
                });
                item.appendChild(button);
                selectedList.appendChild(item);
            });
        }

        function clearResults() {
            if (request) {
                request.abort();
                request = null;
            }
            status.textContent = store.value ? '' : $t('No active store views are available.');
            results.removeAttribute('aria-busy');
            results.replaceChildren();
            results.hidden = true;
        }

        function showProducts(data) {
            var skus = rewardSkus();
            var count = data.products.length;

            if (!count) {
                status.textContent = data.limited
                    ? $t('No eligible products in the first matches. Try a more specific name or SKU.')
                    : $t('No eligible products match this search in the selected store view.');
                return;
            }

            status.textContent = (data.limited ? $t('Showing %1 products. Refine the search to find others.')
                : (count === 1 ? $t('1 product found.') : $t('%1 products found.'))).replace('%1', count);

            data.products.forEach(function (product) {
                var item = document.createElement('li');
                var details = document.createElement('div');
                var button = document.createElement('button');

                line(details, 'strong', product.name || product.sku);
                line(details, 'span', $t('%1 · SKU %2')
                    .replace('%1', function () { return product.type; })
                    .replace('%2', function () { return product.sku; }));
                item.appendChild(details);
                button.type = 'button';
                button.className = 'action-secondary';
                button.dataset.sku = product.sku;
                setAction(button, product.sku, skus.includes(product.sku));
                button.addEventListener('click', function () {
                    toggle(product.sku);
                });
                item.appendChild(button);
                results.appendChild(item);
            });
            results.hidden = false;
        }

        function lookup() {
            var text = query.value.trim();
            var operation, body;

            clearResults();
            if (Array.from(text).length < 2) {
                status.textContent = $t('Enter at least 2 characters to search for products.');
                query.focus();
                return;
            }
            if (!store.value) {
                return;
            }

            operation = new AbortController();
            request = operation;
            body = new URLSearchParams({
                form_key: editor.elements.namedItem('form_key').value,
                query: text,
                store_id: store.value
            });
            status.textContent = $t('Searching the product catalog…');
            results.setAttribute('aria-busy', 'true');

            fetch(finder.dataset.url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                signal: operation.signal,
                body: body
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (request !== operation) {
                        return;
                    }
                    if (!response.ok || !Array.isArray(data.products)) {
                        status.textContent = data.message || $t('Could not search for gift products.');
                        return;
                    }
                    showProducts(data);
                });
            }).catch(function () {
                if (request === operation) {
                    status.textContent = $t('Could not search for gift products. Refresh the page and try again.');
                }
            }).finally(function () {
                if (request === operation) {
                    results.removeAttribute('aria-busy');
                    request = null;
                }
            });
        }

        textarea.addEventListener('input', refreshSelection);
        search.addEventListener('click', lookup);
        query.addEventListener('input', clearResults);
        store.addEventListener('change', clearResults);
        query.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                lookup();
            }
        });
        search.disabled = !store.value;
        clearResults();
        refreshSelection();
    }

    return function (config, workspace) {
        var editor = workspace.querySelector('#kkgift-editor-form');
        var preview = workspace.querySelector('[data-preview-form]');
        var result = workspace.querySelector('[data-preview-result]');
        var previewButton = preview.querySelector('button[type="submit"]');
        var presetButtons = workspace.querySelectorAll('[data-preset]');
        var rewardProducts = editor.querySelector('[data-reward-products]');
        var revision = 0;

        function input(name) {
            return editor.elements.namedItem('campaign[' + name + ']');
        }

        function display(name, visible) {
            var field = editor.querySelector('[data-field="' + name + '"]');

            field.hidden = !visible;
            field.querySelectorAll('input, textarea, select').forEach(function (control) {
                control.disabled = !visible;
            });
        }

        function sync() {
            var trigger = input('trigger').value;
            var price = input('price_type').value;
            var threshold = input('threshold');
            var giftSku = input('gift_skus');
            var priceValue = input('value');
            var dynamicReward = ['same', 'cheapest', 'most_expensive'].includes(trigger);

            display('threshold', trigger !== 'cart');
            threshold.min = trigger === 'spend' ? '0.0001' : '1';
            threshold.step = trigger === 'spend' ? 'any' : '1';
            threshold.required = trigger !== 'cart';

            rewardProducts.hidden = dynamicReward;
            display('gift_skus', !dynamicReward);
            giftSku.required = !dynamicReward;

            display('free_representation', price === 'free');
            display('value', price !== 'free');
            display('floor', price !== 'free');
            priceValue.required = price !== 'free';
            priceValue.min = '0.0001';
            priceValue.max = price === 'percent' ? '100' : '999999999';

            display('countdown', input('ends_at').value !== '');
            display('variant', input('experiment').value.trim() !== '');
            display('allocation', input('experiment').value.trim() !== '');
        }

        function invalidate() {
            revision += 1;
            result.hidden = true;
        }

        presetButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                Object.entries(presets[button.dataset.preset]).forEach(function (entry) {
                    input(entry[0]).value = entry[1];
                });
                presetButtons.forEach(function (candidate) {
                    candidate.setAttribute('aria-pressed', candidate === button ? 'true' : 'false');
                });
                workspace.querySelector('[data-preset-message]').textContent = $t('The campaign settings have been updated.');
                sync();
                invalidate();
            });
        });

        editor.addEventListener('change', function (event) {
            if (!event.target.closest('[data-product-finder]')) {
                sync();
                invalidate();
            }
        });
        editor.addEventListener('input', function (event) {
            if (event.target === input('experiment')) {
                sync();
            }
            if (!event.target.closest('[data-product-finder]')) {
                invalidate();
            }
        });
        preview.addEventListener('input', invalidate);
        workspace.addEventListener('invalid', function (event) {
            var details = event.target.closest('details');

            if (details) {
                details.open = true;
            }
        }, true);

        preview.addEventListener('submit', function (event) {
            var submittedRevision = revision;
            var body = new FormData(editor);

            event.preventDefault();
            if (!editor.reportValidity()) {
                return;
            }

            new FormData(preview).forEach(function (value, name) {
                if (value !== '') {
                    body.append(name, value);
                }
            });

            previewButton.disabled = true;
            result.hidden = false;
            result.textContent = $t('Checking the sample basket…');
            fetch(preview.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (submittedRevision !== revision) {
                        return;
                    }
                    if (!response.ok || data.error || !Object.hasOwn(data, 'simulation')) {
                        result.textContent = data.message || $t('Could not preview the gift campaign.');
                        return;
                    }
                    showSimulation(result, data.simulation);
                });
            }).catch(function () {
                if (submittedRevision === revision) {
                    result.textContent = $t('Could not preview the gift campaign. Refresh the page and try again.');
                }
            }).finally(function () {
                previewButton.disabled = false;
            });
        });

        var builder = editor.querySelector('[data-banner-builder]');
        if (builder) {
            var bannerPreview = builder.querySelector('[data-banner-preview]');
            var copy = builder.querySelector('[data-banner-text]');
            var mobile = builder.querySelector('[data-banner-mobile]');
            var image = builder.querySelector('[data-banner-image]');
            var note = builder.querySelector('[data-banner-note]');

            function updateBannerPreview() {
                function value(key) { return editor.elements.namedItem('campaign[banner][' + key + ']').value; }
                function checked(key) { return builder.querySelector('[name="campaign[banner][' + key + ']"][type="checkbox"]').checked; }
                function part(tag, cls, text) {
                    var el = document.createElement(tag);
                    el.className = cls;
                    el.textContent = text;
                    copy.appendChild(el);
                }
                bannerPreview.className = 'kkgift-banner-preview kkgift-banner-preview--' + value('palette') +
                    ' kkgift-banner-preview--' + value('layout');
                copy.replaceChildren();
                if (value('eyebrow')) { part('div', 'kkgift-banner-preview__eyebrow', value('eyebrow')); }
                part('strong', 'kkgift-banner-preview__headline', value('headline') || input('title').value || $t('Your reward'));
                if (value('body')) { part('p', '', value('body')); }
                part('span', 'kkgift-banner-preview__button', value('cta') || $t('Choose your gift'));
                image.toggleAttribute('hidden', !checked('image'));
                note.textContent = !checked('enabled') ? $t('Preview only. Enable the banner to show it to shoppers.') :
                    (checked('image') ? $t('The gift icon previews the position of the first available product image.') : '');
            }
            mobile.addEventListener('click', function () {
                var narrow = mobile.getAttribute('aria-pressed') !== 'true';
                mobile.setAttribute('aria-pressed', String(narrow));
                bannerPreview.toggleAttribute('data-narrow', narrow);
            });
            input('title').addEventListener('input', updateBannerPreview);
            builder.addEventListener('input', updateBannerPreview);
            builder.addEventListener('change', updateBannerPreview);
            updateBannerPreview();
        }
        setupProductFinder(editor, input('gift_skus'));
        sync();
        previewButton.disabled = false;
    };
});
