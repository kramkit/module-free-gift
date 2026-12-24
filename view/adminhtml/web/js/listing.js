define(['Magento_Ui/js/modal/confirm', 'mage/translate'], function (confirm, $t) {
    'use strict';

    return function (config, workspace) {
        workspace.querySelectorAll('[data-confirm-delete] button[type="submit"]').forEach(function (button) {
            button.disabled = false;
        });
        workspace.addEventListener('submit', function (event) {
            var form = event.target;

            if (!form.matches('[data-confirm-delete]')) {
                return;
            }

            event.preventDefault();
            confirm({
                title: $t('Delete gift campaign?'),
                content: $t('This permanently removes the campaign from the campaign library. Existing orders are kept.'),
                actions: {
                    confirm: function () {
                        form.submit();
                    }
                }
            });
        });
    };
});
