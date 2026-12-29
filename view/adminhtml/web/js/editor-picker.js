define(['jquery', 'mage/translate', './editor-state'], function ($, $t, state) {
    'use strict';

    return function (root, cellState) {
        var dialog = root.find('#kk-membership')[0],
            search,
            operation,
            value,
            results,
            status,
            trigger,
            control,
            timer,
            sequence = 0,
            lookup;

        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }
        search = dialog.querySelector('#kk-picker-search');
        operation = dialog.querySelector('#kk-picker-operation');
        value = dialog.querySelector('#kk-picker-value');
        results = $(dialog.querySelector('#kk-picker-results'));
        status = dialog.querySelector('.kk-picker-status');

        function syncChecks() {
            var ids = state.membershipIds(control.dataset.field, value.value);

            results.find('input').each(function () {
                this.checked = Boolean(ids && ids.has(this.value));
            });
        }

        function cancelLookup() {
            sequence += 1;
            window.clearTimeout(timer);
            if (lookup) {
                lookup.abort();
                lookup = null;
            }
        }

        function render(data) {
            var items = data && Array.isArray(data.items) ? data.items : [];

            items.forEach(function (item) {
                var id = String(item.id),
                    label;

                if (!/^[1-9][0-9]{0,9}$/.test(id)) {
                    return;
                }
                label = $('<label>').appendTo($('<li>').appendTo(results));
                $('<input>', {type: 'checkbox', value: id}).appendTo(label);
                $('<span>').text(item.label + ' · ' + id).appendTo(label);
            });
            syncChecks();
            status.textContent = data && data.more ? $t('Refine the search to see additional matches.') :
                (results.children().length ? $t('Check entries to add their IDs to the list below.') : $t('No matches.'));
        }

        function find(delay) {
            var current;

            cancelLookup();
            current = sequence;

            results.empty();
            status.textContent = $t('Searching…');
            timer = window.setTimeout(function () {
                lookup = $.ajax({
                    url: root.attr('data-url'),
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        form_key: window.FORM_KEY,
                        payload: JSON.stringify({
                            token: root.attr('data-token'),
                            action: 'options',
                            field: control.dataset.field,
                            search: search.value.trim()
                        })
                    }
                }).done(function (response) {
                    if (current !== sequence) {
                        return;
                    }
                    lookup = null;
                    if (response && response.success) {
                        render(response.data);
                    } else {
                        status.textContent = response && response.message || $t('Could not load options. Try again.');
                    }
                }).fail(function () {
                    if (current === sequence) {
                        lookup = null;
                        status.textContent = $t('Could not load options. Try again.');
                    }
                });
            }, delay);
        }

        function validIds(requiresIds) {
            var ids = state.membershipIds(control.dataset.field, value.value);

            value.setCustomValidity(ids === null ? $t('Use a comma-separated list of valid positive IDs.') :
                (requiresIds && !ids.size ? $t('Enter or select at least one ID for this operation.') : ''));
            if (!value.reportValidity()) {
                return null;
            }
            return ids;
        }

        root.find('.kk-pick-membership').prop('hidden', false).on('click', function () {
            var cell,
                text;

            trigger = this;
            control = this.parentElement.querySelector('[data-field]');
            cell = cellState(control);
            text = state.change(cell);
            dialog.querySelector('h2').textContent = control.getAttribute('aria-label');
            dialog.querySelector('.kk-picker-current').textContent = cell.baseline ?
                $t('Current IDs · %1').replace('%1', cell.baseline) : $t('No current assignments.');
            operation.value = text === null ? '+' : (/^[+-]/.test(text.trim()) ? text.trim()[0] : '');
            value.value = text === null ? '' : text.trim().replace(/^[+-]\s*/, '');
            value.setCustomValidity('');
            search.value = '';
            dialog.showModal();
            search.focus();
            find(0);
        });
        search.addEventListener('input', function (event) {
            if (!event.isComposing) {
                find(250);
            }
        });
        search.addEventListener('keydown', function (event) {
            var first = results.find('input')[0];

            if (event.isComposing) {
                return;
            }
            if (event.key === 'Enter') {
                event.preventDefault();
                find(0);
            } else if (event.key === 'ArrowDown' && first) {
                event.preventDefault();
                first.focus();
            }
        });
        value.addEventListener('input', function () {
            value.setCustomValidity('');
            syncChecks();
        });
        operation.addEventListener('change', function () { value.setCustomValidity(''); });
        results.on('change', 'input', function () {
            var ids = validIds(false);

            if (!ids) {
                syncChecks();

                return;
            }
            if (this.checked) {
                ids.add(this.value);
            } else {
                ids.delete(this.value);
            }
            value.value = Array.from(ids).join(',');
        });
        results.on('keydown', 'input', function (event) {
            var options,
                target;

            if (event.altKey || event.ctrlKey || event.metaKey ||
                !['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
                return;
            }
            event.preventDefault();
            options = results.find('input').get();
            target = options.indexOf(this) + (event.key === 'ArrowUp' ? -1 : 1);
            if (event.key === 'Home') {
                target = 0;
            } else if (event.key === 'End') {
                target = options.length - 1;
            }
            if (target === -1) {
                search.focus();
            } else if (options[target]) {
                options[target].focus();
            }
        });
        dialog.querySelector('.kk-picker-cancel').addEventListener('click', function () { dialog.close(); });
        dialog.querySelector('.kk-picker-stage').addEventListener('click', function () {
            var ids = validIds(Boolean(operation.value));

            if (ids) {
                $(control).val(operation.value + Array.from(ids).join(',')).trigger('change');
                dialog.close('stage');
            }
        });
        dialog.addEventListener('close', function () {
            cancelLookup();
            (dialog.returnValue === 'stage' ? control : trigger).focus();
            dialog.returnValue = '';
        });
    };
});
