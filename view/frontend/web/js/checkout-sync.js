(function () {
    'use strict';

    var locked = [];
    function lock(active) {
        if (active) {
            document.querySelectorAll('#checkout, #hyva-checkout-main, [wire\\:id="hyva-checkout-main"]').forEach(function (node) {
                if (!node.inert && !node.querySelector('[data-gift-config]')) {
                    node.inert = true;
                    locked.push(node);
                }
            });
        } else {
            locked.forEach(function (node) { node.inert = false; });
            locked = [];
        }
    }

    function luma(result) {
        return new Promise(function (resolve, reject) {
            window.require([
                'Magento_Checkout/js/model/quote',
                'Magento_Checkout/js/model/shipping-rate-registry',
                'Magento_Checkout/js/action/get-payment-information',
                'Magento_Checkout/js/action/get-totals',
                'Magento_Checkout/js/model/step-navigator'
            ], function (quote, rates, getPaymentInformation, getTotals, steps) {
                try {
                    var config = window.checkoutConfig, address = quote.shippingAddress();
                    var details = new Map();
                    (result.offers || []).forEach(function (offer) {
                        offer.options.forEach(function (option) { details.set(option.sku, option); });
                    });
                    (result.gift_lines || []).forEach(function (line) {
                        var option = details.get(line.sku);
                        if (config.imageData && option && option.image) {
                            config.imageData[line.id] = {src: option.image, alt: option.name, width: 75, height: 75};
                        }
                    });
                    if (address && !quote.isVirtual()) {
                        if (address.getKey) { rates.set(address.getKey(), null); }
                        if (address.getCacheKey) { rates.set(address.getCacheKey(), null); }
                        // Re-publish the address through the writable observable for registered rate processors.
                        quote.shippingAddress(address);
                    }
                    // On the shipping step, loading payment methods may submit an incomplete address.
                    var paymentStep = quote.isVirtual() || steps.isProcessed('shipping');
                    var request = paymentStep ? getPaymentInformation() : getTotals([]);
                    request.done(function (response) {
                        var totals = paymentStep ? response.totals : response;
                        var previous = new Map((config.quoteItemData || []).map(function (item) {
                            return [String(item.item_id), item];
                        }));
                        config.quoteItemData = totals.items.map(function (item) {
                            var current = previous.get(String(item.item_id));
                            return current ? Object.assign({}, current, {qty: item.qty}) : item;
                        });
                        resolve();
                    }).fail(reject);
                } catch (error) { reject(error); }
            }, reject);
        });
    }

    function hyva() {
        var updates = [];
        ['checkout.shipping.methods', 'checkout.payment.methods', 'price-summary.cart-items',
            'price-summary.total-segments'].forEach(function (id) {
            if (document.querySelector('[wire\\:id="' + id + '"]')) {
                updates.push(window.Magewire.find(id).call('$refresh'));
            }
        });
        return updates.length ? Promise.all(updates) : Promise.reject();
    }

    function refresh(result) {
        return new Promise(function (resolve, reject) {
            var timer = window.setTimeout(reject, 15000);
            var update = window.Magewire && window.Magewire.find ? hyva() :
                (window.checkoutConfig && typeof window.require === 'function' ? luma(result) : Promise.reject());
            update.then(resolve, reject).finally(function () { window.clearTimeout(timer); });
        });
    }

    function watch(refreshOffers) {
        var timer, subscribed = false;
        function changed() {
            window.clearTimeout(timer);
            timer = window.setTimeout(refreshOffers, 300);
        }
        function subscribe() {
            if (subscribed || !window.Magewire || !window.Magewire.on) { return; }
            subscribed = true;
            ['shipping_method_selected', 'payment_method_selected', 'coupon_code_applied', 'coupon_code_revoked',
                'shipping_address_saved', 'billing_address_saved'].forEach(function (event) {
                window.Magewire.on(event, changed);
            });
        }
        subscribe();
        window.addEventListener('checkout:init:after', subscribe);
        if (window.checkoutConfig && typeof window.require === 'function') {
            window.require(['Magento_Checkout/js/model/quote'], function (quote) {
                quote.totals.subscribe(changed);
            });
        }
    }

    window.KramKitGiftCheckout = {refresh: refresh, lock: lock, watch: watch};
}());
