define(['Magento_Checkout/js/model/quote'], function (quote) {
    'use strict';

    return function (Component) {
        return Component.extend({
            getItemsQty: function () {
                // Subscribe the quantity label to current totals when the gift picker can change cart lines.
                if (document.querySelector('.kk-gifts--checkout[data-gift-config]')) {
                    var current = quote.totals();
                    var quantity = current && parseFloat(current.items_qty);
                    if (Number.isFinite(quantity)) { return quantity; }
                }
                return this._super();
            }
        });
    };
});
