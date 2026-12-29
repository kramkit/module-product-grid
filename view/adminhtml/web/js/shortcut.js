define(['uiRegistry'], function (registry) {
    'use strict';

    return function (config, element) {
        var key = 'kramkit.productgrid.shortcut',
            type = 'kramkit_bulk_edit',
            toggle = element.querySelector('input');

        registry.get('product_listing.product_listing.listing_top.listing_massaction', function (actions) {
            if (!actions.getAction(type)) {
                return;
            }
            try {
                toggle.checked = window.sessionStorage.getItem(key) === '1';
            } catch (error) {
                toggle.checked = false;
            }
            element.hidden = false;
            toggle.addEventListener('change', function () {
                try {
                    window.sessionStorage.setItem(key, toggle.checked ? '1' : '0');
                } catch (error) {
                    // The shortcut remains available for this page when browser storage is disabled.
                }
            });
            document.addEventListener('keydown', function (event) {
                var target = event.target;

                if (!toggle.checked || event.repeat || event.defaultPrevented || !event.altKey || !event.shiftKey
                    || event.ctrlKey || event.metaKey || event.code !== 'KeyE'
                    || target.closest('input:not([type=checkbox]):not([type=radio]), textarea, select, [contenteditable]:not([contenteditable=false])')) {
                    return;
                }
                if (actions.getSelections() && actions.getAction(type)) {
                    event.preventDefault();
                    actions.applyAction(type);
                }
            });
        });
    };
});
