(function () {
    'use strict';

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function button(text, className, handler) {
        var node = element('button', className, text);
        node.type = 'button';
        node.addEventListener('click', handler);
        return node;
    }

    var pending = Object.create(null);

    function safeUrl(value) {
        if (!value || typeof value !== 'string' || !value.trim()) { return ''; }
        try {
            var url = new URL(value, window.location.href);
            return (url.protocol === 'https:' || url.protocol === 'http:') ? url.href : '';
        } catch (e) { return ''; }
    }

    function initialise(root) {
        var parsed = JSON.parse(root.dataset.giftConfig), config = parsed.settings;
        function $t(text) { return parsed.translations[text] || text; }
        function formKey() {
            var field = document.querySelector('input[name="form_key"]');
            var cookie = document.cookie.match(/(?:^|;\s*)form_key=([^;]*)/);
            return (window.hyva && window.hyva.getFormKey && window.hyva.getFormKey()) || (field && field.value) || window.FORM_KEY || (cookie && decodeURIComponent(cookie[1])) || '';
        }
        function refreshCart() {
            window.dispatchEvent(new CustomEvent('reload-customer-section-data'));
            if (typeof window.require === 'function') {
                window.require(['Magento_Customer/js/customer-data'], function (customerData) {
                    customerData.invalidate(['cart']); customerData.reload(['cart'], true);
                });
            }
        }
        var data = [], dialog, content, trigger, status, loading = false, requestId = 0;
        var isCheckout = config.placement === 'checkout' || document.body.classList.contains('checkout-index-index') ||
            document.body.classList.contains('hyva-checkout-index-index');
        var isCart = config.placement === 'cart';
        var isCategory = config.placement === 'category';
        var isHeader = config.placement === 'header';
        if (isHeader && (document.body.classList.contains('checkout-cart-index') || isCheckout)) { root.hidden = true; return; }

        function fetchOffers() {
            if (loading) { return; }
            var id = ++requestId;
            if (!pending[config.offersUrl]) {
                var request = fetch(config.offersUrl, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}})
                    .then(function (response) { if (!response.ok) { throw new Error('Request failed'); } return response.json(); })
                    .finally(function () { if (pending[config.offersUrl] === request) { delete pending[config.offersUrl]; } });
                pending[config.offersUrl] = request;
            }
            pending[config.offersUrl].then(function (result) {
                    if (id !== requestId) { return; }
                    var next = Array.isArray(result.offers) ? result.offers : [];
                    // Preserve keyboard focus and unsaved quantities when only private sections refresh.
                    if (content && JSON.stringify(next) === JSON.stringify(data)) { return; }
                    data = next;
                    render();
                }).catch(function () {});
        }

        function update(offer, action, items) {
            if (loading) { return; }
            loading = true;
            requestId++;
            var checkout = isCheckout && window.KramKitGiftCheckout;
            if (checkout) { checkout.lock(true); }
            root.setAttribute('aria-busy', 'true');
            status.textContent = $t('Updating your order…');
            var body = new URLSearchParams({form_key: formKey(), id: offer.id, action: action, token: offer.token || '', items: JSON.stringify(items || {})});
            fetch(config.updateUrl, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'Accept': 'application/json'}, body: body.toString()})
                .then(function (response) { if (!response.ok) { throw new Error('Request failed'); } return response.json(); })
                .then(function (result) {
                    if (result.success) {
                        requestId++;
                        delete pending[config.offersUrl];
                        data = Array.isArray(result.offers) ? result.offers : [];
                        if (isCart) { window.location.reload(); return; }
                        refreshCart();
                        render();
                        if (isCheckout) {
                            if (!checkout || result.shipping_changed) { window.location.reload(); return; }
                            return checkout.refresh(result).then(function () {
                                status.textContent = result.message || $t('Your gift choices were saved.');
                                status.focus();
                            }).catch(function () { window.location.reload(); });
                        }
                    }
                    status.textContent = result.message || (result.success ? $t('Your gift choices were saved.') : $t('We could not update your gift choices.'));
                }).catch(function () { status.textContent = $t('We could not update your gift choices. Please try again.'); })
                .finally(function () {
                    if (checkout) { checkout.lock(false); }
                    loading = false;
                    root.removeAttribute('aria-busy');
                });
        }

        function updateDeadline(node) {
            var end = Date.parse(node.dataset.endsAt), seconds = Math.max(0, Math.ceil((end - Date.now()) / 1000)),
                unit = seconds >= 86400 ? 'day' : (seconds >= 3600 ? 'hour' : 'minute'),
                divisor = unit === 'day' ? 86400 : (unit === 'hour' ? 3600 : 60),
                relative = typeof Intl.RelativeTimeFormat === 'function' ?
                    new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, {numeric: 'always'}).format(Math.ceil(seconds / divisor), unit) :
                    new Date(end).toLocaleString();
            node.textContent = $t('Ends %1').replace('%1', relative);
        }

        function renderOffer(offer) {
            var card = element('article', 'kk-gift-card'), heading = element('h3', 'kk-gift-card__title', offer.title),
                list, inputs = Object.create(null), actions, progress, deadline, counter, choices = Object.create(null);
            function updateCounter() {
                var total = Object.keys(inputs).reduce(function (sum, sku) { return sum + (Number(inputs[sku].value) || 0); }, 0);
                Object.keys(choices).forEach(function (sku) {
                    var chosen = Number(inputs[sku].value) === 1;
                    choices[sku].setAttribute('aria-pressed', String(chosen));
                    choices[sku].textContent = chosen ? $t('Selected') : $t('Choose');
                });
                if (counter) { counter.textContent = $t('%1 of %2 remaining').replace('%1', Math.max(0, Number(offer.limit) - total)).replace('%2', offer.limit); }
            }
            var wrapper = element('div', 'kk-gift-offer');
            var banner = window.KramKitGiftBanner && window.KramKitGiftBanner.render(offer, config.placement, $t, function () {
                card.hidden = false;
                var first = card.querySelector('.kk-gift-pick, input, .kk-gift-actions button') || heading;
                first.focus();
                first.scrollIntoView({block: 'nearest'});
            });
            if (banner) { wrapper.appendChild(banner); }
            if (isCategory && !banner) { return null; }
            heading.tabIndex = -1;
            card.hidden = !!(isCategory && banner);
            card.appendChild(heading);
            if (offer.label) { card.appendChild(element('span', 'kk-gift-card__label', offer.label)); }
            if (offer.description) { card.appendChild(element('p', 'kk-gift-card__description', offer.description)); }
            if (!offer.eligible) {
                progress = element('progress', 'kk-gift-progress');
                progress.max = 1;
                progress.value = Math.max(0, Math.min(1, Number(offer.progress) || 0));
                progress.setAttribute('aria-label', $t('Progress toward your gift'));
                card.appendChild(progress);
                card.appendChild(element('p', 'kk-gift-card__hint', offer.metric === 'amount' ?
                    $t('Add %1 more to unlock this offer.').replace('%1', offer.remaining) :
                    (offer.metric === 'distinct' ? $t('Only %1 more distinct products to unlock this offer.') :
                        $t('%1 more to unlock this offer.')).replace('%1', offer.remaining)));
            } else if (offer.declined) {
                card.appendChild(element('p', 'kk-gift-card__hint', $t('You declined this offer.')));
            } else {
                counter = element('p', 'kk-gift-card__hint'); card.appendChild(counter);
                if (offer.remaining && (offer.remaining_value !== undefined ? Number(offer.remaining_value) > 0 : /[1-9]/.test(String(offer.remaining))) && Number(offer.progress) < 1) {
                    card.appendChild(element('p', 'kk-gift-card__hint', $t('%1 more to reach the next reward.').replace('%1', offer.remaining)));
                }
            }
            if (offer.ends_at && !isNaN(Date.parse(offer.ends_at))) {
                deadline = element('p', 'kk-gift-card__deadline');
                deadline.dataset.endsAt = offer.ends_at;
                updateDeadline(deadline);
                card.appendChild(deadline);
            }
            if (!offer.declined && Array.isArray(offer.options)) {
                list = element('div', 'kk-gift-options');
                offer.options.forEach(function (option) {
                    var row = element('div', 'kk-gift-option'), info = element('div', 'kk-gift-option__info'),
                        imageUrl = safeUrl(option.image), productUrl = safeUrl(option.url), title, input, label;
                    if (imageUrl) {
                        var image = element('img', 'kk-gift-option__image');
                        image.src = imageUrl; image.alt = ''; image.loading = 'lazy'; row.appendChild(image);
                    }
                    title = element(productUrl ? 'a' : 'span', 'kk-gift-option__name', option.name);
                    if (productUrl) { title.href = productUrl; }
                    if (option.recommended) {
                        var badge = element('span', 'kk-gift-recommendation', $t('Recommended'));
                        if (option.recommendation_reason) { badge.title = option.recommendation_reason; }
                        info.appendChild(badge);
                    }
                    info.appendChild(title);
                    if (option.details) {
                        info.appendChild(element('span', 'kk-gift-option__details', option.details));
                    }
                    info.appendChild(element('span', 'kk-gift-option__price', option.full_discount ? $t('100% off') : (option.free ? $t('Free') : option.price)));
                    if (option.original && option.original !== option.price) {
                        info.appendChild(element('s', 'kk-gift-option__original', option.original));
                    }
                    row.appendChild(info);
                    if (offer.mode !== 'choose' && option.free && Object.prototype.hasOwnProperty.call(offer.selected || {}, option.sku) && Number(offer.selected[option.sku]) > 0) {
                        info.appendChild(element('span', 'kk-gift-option__included', $t('Included automatically')));
                    }
                    if (offer.eligible && Number(option.max) > 0) {
                        label = element('div', 'kk-gift-option__quantity');
                        input = element('input'); input.type = 'number'; input.min = '0';
                        input.max = String(Math.max(0, Number(option.max) || 0)); input.step = '1';
                        input.value = String(Object.prototype.hasOwnProperty.call(offer.selected || {}, option.sku) ? offer.selected[option.sku] : 0);
                        input.setAttribute('aria-label', $t('Quantity for %1').replace('%1', option.name));
                        inputs[option.sku] = input;
                        if (Number(offer.limit) === 1) {
                            var pick = button($t('Choose'), 'kk-gift-pick', function () {
                                var wasSelected = Number(input.value) === 1;
                                Object.keys(inputs).forEach(function (key) { inputs[key].value = '0'; });
                                if (!wasSelected) { input.value = '1'; }
                                updateCounter();
                            });
                            choices[option.sku] = pick;
                            pick.setAttribute('aria-label', $t('Choose') + ' ' + option.name);
                            row.appendChild(pick);
                            list.appendChild(row);
                            return;
                        }
                        label.appendChild(element('span', '', $t('Quantity')));
                        var controls = element('div', 'kk-gift-stepper');
                        var minus = button('−', 'kk-gift-stepper__button', function () { input.stepDown(); updateCounter(); });
                        var plus = button('+', 'kk-gift-stepper__button', function () { input.stepUp(); updateCounter(); });
                        minus.setAttribute('aria-label', $t('Decrease quantity for %1').replace('%1', option.name));
                        plus.setAttribute('aria-label', $t('Increase quantity for %1').replace('%1', option.name));
                        input.addEventListener('input', updateCounter);
                        controls.appendChild(minus); controls.appendChild(input); controls.appendChild(plus);
                        label.appendChild(controls); row.appendChild(label);
                    }
                    list.appendChild(row);
                });
                card.appendChild(list);
            }
            updateCounter();
            actions = element('div', 'kk-gift-actions');
            if (offer.eligible) {
                if (offer.declined) {
                    actions.appendChild(button($t('Undo decline'), 'action secondary', function () { update(offer, 'reset'); }));
                } else {
                    actions.appendChild(button($t('Save choices'), 'action primary', function () {
                        var items = Object.create(null), valid = true, total = 0;
                        Object.keys(inputs).forEach(function (sku) {
                            var input = inputs[sku], value = Number(input.value);
                            if (!input.checkValidity() || !Number.isInteger(value) || value < 0) { valid = false; }
                            if (value > 0) { items[sku] = value; total += value; }
                        });
                        if (!valid || total > Number(offer.limit)) {
                            status.textContent = $t('Check quantities and the offer limit before saving.'); return;
                        }
                        update(offer, 'save', items);
                    }));
                    actions.appendChild(button($t('No thanks'), 'action secondary', function () { update(offer, 'decline'); }));
                }
            }
            card.appendChild(actions);
            wrapper.appendChild(card);
            return wrapper;
        }

        function render() {
            root.hidden = !data.length || (isCategory && !data.some(function (offer) {
                return offer.banner && Number(offer.banner.enabled) && Number(offer.banner.category);
            }));
            if (!data.length) { if (dialog && dialog.open) { dialog.close(); } return; }
            if (!content) {
                if (isHeader) {
                    trigger = button($t('Gifts'), 'kk-gift-trigger', function () { dialog.showModal(); });
                    root.appendChild(trigger);
                    dialog = element('dialog', 'kk-gift-dialog');
                    dialog.setAttribute('aria-label', $t('Your gift offers'));
                    dialog.appendChild(button($t('Close'), 'kk-gift-close', function () { dialog.close(); trigger.focus(); }));
                    dialog.addEventListener('close', function () { trigger.focus(); });
                    content = element('div', 'kk-gift-content'); dialog.appendChild(content); root.appendChild(dialog);
                } else { content = element('div', 'kk-gift-content'); root.appendChild(content); }
            }
            content.replaceChildren();
            var unlocked = data.some(function (offer) { return offer.eligible; });
            if (!isCategory) {
                content.appendChild(element('h2', 'kk-gift-heading', isCheckout ? $t('Your gifts') :
                    (isCart ? $t('Cart rewards') : (unlocked ? $t('Available gifts') : $t('Your next gift')))));
            }
            if (isCheckout) {
                content.appendChild(element('p', 'kk-gift-intro', $t('Choose or change gifts here before placing your order.')));
            }
            status = element('p', 'kk-gift-status'); status.tabIndex = -1; status.setAttribute('role', 'status'); content.appendChild(status);
            data.forEach(function (offer) {
                var block = renderOffer(offer);
                if (block) { content.appendChild(block); }
            });
        }
        root.hidden = true;
        fetchOffers();
        if (isCheckout && window.KramKitGiftCheckout) { window.KramKitGiftCheckout.watch(fetchOffers); }
        var timer = window.setInterval(function () {
            root.querySelectorAll('[data-ends-at]').forEach(updateDeadline);
            if (data.some(function (offer) { return offer.ends_at && Date.parse(offer.ends_at) <= Date.now(); })) { fetchOffers(); }
        }, 60000);
        window.addEventListener('pagehide', function () { window.clearInterval(timer); }, {once: true});
        document.addEventListener('ajax:addToCart', fetchOffers);
        document.addEventListener('ajax:removeFromCart', fetchOffers);
        window.addEventListener('private-content-loaded', fetchOffers);
        if (window.jQuery) { window.jQuery(document).on('ajax:addToCart ajax:removeFromCart', fetchOffers); }
        if (typeof window.require === 'function') {
            window.require(['Magento_Customer/js/customer-data'], function (customerData) { customerData.get('cart').subscribe(fetchOffers); });
        }
    }
    function start() { document.querySelectorAll('[data-gift-config]').forEach(initialise); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
}());
