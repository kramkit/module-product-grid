define(['mage/translate'], function ($t) {
    'use strict';

    var limit = 16;

    return function (config, form) {
        var panel = form && form.querySelector('.kk-presets'),
            namespace = form && form.dataset.preferenceKey,
            scope,
            options,
            save,
            restore,
            status;

        if (!panel || !namespace) {
            return;
        }
        scope = form.querySelector('[name="store_id"]');
        options = Array.from(form.querySelectorAll('[name="extras[]"][type="checkbox"], [name="extras[]"] option'));
        if (!scope || !options.length) {
            return;
        }
        save = panel.querySelector('.kk-preset-save');
        restore = panel.querySelector('.kk-preset-restore');
        status = panel.querySelector('.kk-preset-result');

        function key() {
            return 'kramkit.productgrid.columns.v1:' + namespace + ':' + scope.value;
        }

        function stored() {
            var value = window.localStorage.getItem(key()),
                parsed;

            try {
                parsed = JSON.parse(value);
            } catch (error) {
                return null;
            }
            if (!Array.isArray(parsed) || parsed.length > limit ||
                !parsed.every(function (code) { return typeof code === 'string'; })) {
                return null;
            }
            return parsed;
        }

        function refresh() {
            status.textContent = '';
            try {
                save.disabled = false;
                restore.disabled = stored() === null;
            } catch (error) {
                save.disabled = true;
                restore.disabled = true;
                status.textContent = $t('Column presets are unavailable in this browser.');
            }
        }

        save.addEventListener('click', function () {
            var selected = options.filter(function (option) {
                return !option.disabled && (option.checked || option.selected);
            }).map(function (option) {
                return option.value;
            });

            if (selected.length > limit) {
                status.textContent = $t('Choose up to 16 extra columns before saving.');

                return;
            }
            try {
                window.localStorage.setItem(key(), JSON.stringify(selected));
                restore.disabled = false;
                status.textContent = $t('Columns saved for this scope.');
            } catch (error) {
                status.textContent = $t('Could not save columns in this browser.');
            }
        });
        restore.addEventListener('click', function () {
            var selected,
                available = new Set();

            try {
                selected = stored();
            } catch (error) {
                refresh();

                return;
            }
            if (selected === null) {
                refresh();
                status.textContent = $t('There are no saved columns for this scope.');

                return;
            }
            options.forEach(function (option) {
                var use = !option.disabled && selected.includes(option.value);

                if (option.tagName === 'OPTION') {
                    option.selected = use;
                } else {
                    option.checked = use;
                }
                if (use) {
                    available.add(option.value);
                }
            });
            status.textContent = selected.some(function (code) { return !available.has(code); }) ?
                $t('Columns restored. Unavailable columns were skipped.') : $t('Columns restored for this scope.');
        });
        scope.addEventListener('change', refresh);
        panel.hidden = false;
        refresh();
    };
});
