(function () {
    'use strict';
    var palettes = ['rose', 'ocean', 'forest', 'midnight'];
    function node(tag, cls, text) {
        var el = document.createElement(tag);
        el.className = cls;
        if (text) { el.textContent = text; }
        return el;
    }
    window.KramKitGiftBanner = {
        render: function (offer, placement, translate, onChoose) {
            var b = offer && offer.banner, root, content, button, option, url, img;
            if (!b || !Number(b.enabled) || ['cart', 'checkout', 'product', 'category'].indexOf(placement) < 0 || !Number(b[placement])) { return null; }
            root = node('div', 'kk-gift-banner kk-gift-banner--' + (palettes.indexOf(b.palette) >= 0 ? b.palette : 'rose') + ' kk-gift-banner--' + (b.layout === 'centered' ? 'centered' : 'split'));
            content = node('div', 'kk-gift-banner__content');
            if (b.eyebrow) { content.appendChild(node('div', 'kk-gift-banner__eyebrow', b.eyebrow)); }
            content.appendChild(node('strong', 'kk-gift-banner__headline', b.headline || offer.title || ''));
            if (b.body) { content.appendChild(node('p', 'kk-gift-banner__body', b.body)); }
            if (typeof onChoose === 'function') {
                button = node('button', 'kk-gift-banner__button', b.cta || translate('Choose your gift'));
                button.type = 'button'; button.addEventListener('click', onChoose); content.appendChild(button);
            }
            root.appendChild(content);
            option = offer.options && offer.options[0];
            if (Number(b.image) && option && option.image) {
                try { url = new URL(option.image, window.location.href); } catch (ignore) { url = null; }
                if (url && (url.protocol === 'https:' || url.protocol === 'http:')) {
                    img = node('img', 'kk-gift-banner__image'); img.src = url.href; img.alt = ''; img.loading = 'lazy'; root.appendChild(img);
                }
            }
            return root;
        }
    };
}());
