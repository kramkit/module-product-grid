define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm',
    './editor-state',
    './editor-file',
    './editor-picker',
    './editor-presets'
], function ($, $t, confirm, state, readFile, membershipPicker, columnPresets) {
    'use strict';

    return function (config, element) {
        var root = $(element),
            work = root.find('.kk-work'),
            notice = root.find('.kk-notice'),
            edit = root.find('.kk-edit'),
            review = root.find('.kk-review'),
            fileInput = edit.find('#kk-sheet-file')[0],
            importButton = edit.find('.kk-import'),
            rows = new Map(),
            cellsByControl = new Map(),
            columns = edit.find('[data-column]').map(function () {
                return this.dataset.column;
            }).get(),
            risks = {},
            activeCell,
            rangeAnchor,
            selectedRange = [],
            errors = [],
            reviewId,
            initialDraft,
            dirty = false,
            finished = false,
            busy = false;

        function format(phrase, args) {
            return phrase.replace(/%([1-9][0-9]*)/g, function (match, index) {
                return args[index - 1];
            });
        }

        function valueOf(control) {
            if (control.multiple) {
                return ($(control).val() || []).join(',');
            }
            return control.value;
        }

        function setControl(cell, value) {
            if (cell.control.multiple) {
                $(cell.control).val(value === '' ? [] : value.split(','));
            } else {
                cell.control.value = value;
            }
        }

        function supportsValue(cell, value) {
            var options;

            if (value === state.inheritValue) {
                return cell.state.inherited !== null;
            }
            if (cell.control.tagName !== 'SELECT') {
                return true;
            }
            options = Array.from(cell.control.options).map(function (option) {
                return option.value;
            });
            if (cell.control.multiple) {
                return value === '' || value.split(',').every(function (part) {
                    return options.includes(part);
                });
            }
            return options.includes(value);
        }

        function redrawCell(cell) {
            var cellState = cell.state,
                changed = state.change(cellState) !== null,
                handle = cell.$cell.find('.kk-inherit');

            cell.$cell.toggleClass('kk-changed', changed)
                .toggleClass('kk-reset-pending', cellState.inherit);
            if (cellState.inherited === null) {
                return;
            }
            if (cellState.inherit) {
                cell.$cell.find('.kk-inheritance-state').text(cell.fallback ?
                    format($t('Will inherit %1'), [cell.fallback]) : $t('Will use inherited value'));
                handle.text($t('Keep current value'));
            } else if (cellState.inherited === true && !changed) {
                cell.$cell.find('.kk-inheritance-state').text($t('Inherited'));
                handle.text($t('Create override'));
            } else {
                cell.$cell.find('.kk-inheritance-state').text(changed ? $t('Override pending') : $t('Override'));
                handle.text($t('Use inherited value'));
            }
        }

        function collect() {
            var values = {},
                cellCount = 0;

            rows.forEach(function (row) {
                row.cells.forEach(function (cell) {
                    var value = state.change(cell.state);

                    if (value !== null) {
                        values[row.id] = values[row.id] || {};
                        values[row.id][cell.field] = value;
                        cellCount += 1;
                    }
                });
            });

            return {values: values, cells: cellCount, products: Object.keys(values).length};
        }

        function visibleRows() {
            return Array.from(rows.values()).filter(function (row) {
                return !row.$row.prop('hidden');
            });
        }

        function checkedRows() {
            return visibleRows().filter(function (row) {
                return row.pick.checked;
            });
        }

        function update() {
            var visible = visibleRows().length,
                checked = checkedRows().length,
                changes = collect();

            edit.find('.kk-all').prop('checked', visible > 0 && checked === visible)
                .prop('indeterminate', checked > 0 && checked < visible).prop('disabled', !visible);
            edit.find('.kk-checked').text(format($t('%1 visible rows checked'), [checked]));
            edit.find('.kk-fill, .kk-revert').prop('disabled', !checked);
            edit.find('.kk-count').text(format($t('%1 pending edits across %2 products'), [changes.cells, changes.products]));
            edit.find('.kk-preview').prop('disabled', !changes.cells);
            dirty = JSON.stringify(changes.values) !== initialDraft;
        }

        function selectRange(anchor, cells) {
            selectedRange.forEach(function (cell) {
                cell.$cell.removeClass('kk-in-range kk-range-origin');
            });
            rangeAnchor = anchor;
            selectedRange = cells;
            cells.forEach(function (cell, index) {
                cell.$cell.addClass(index ? 'kk-in-range' : 'kk-in-range kk-range-origin');
            });
            edit.find('.kk-fill-range').prop('disabled', cells.length < 2);
            edit.find('.kk-range-size').text(cells.length > 1 ? format($t('%1 cells selected'), [cells.length]) : '');
        }

        function layout() {
            return visibleRows().map(function (row) {
                return columns.map(function (field) {
                    return row.cells.get(field);
                });
            });
        }

        function coordinates(grid, cell) {
            return [
                grid.findIndex(function (row) {
                    return row.includes(cell);
                }),
                columns.indexOf(cell.field)
            ];
        }

        function extendRange(grid, destination) {
            var anchor = rangeAnchor || activeCell,
                cells = anchor && state.range(grid, coordinates(grid, anchor), coordinates(grid, destination));

            if (cells) {
                selectRange(anchor, cells);
                destination.control.focus();
            } else {
                edit.find('.kk-range-size').text($t('Choose editable cells in one column without read-only gaps.'));
            }
        }

        function filter() {
            var query = edit.find('#kk-search').val().trim().toLocaleLowerCase(),
                category = edit.find('#kk-category').val(),
                type = edit.find('#kk-data-filter').val();

            rows.forEach(function (row) {
                var changedName = row.cells.has('name') ? row.cells.get('name').state.value : '',
                    name = row.name + ' ' + changedName,
                    matchesData = true,
                    matchesText = !query || row.sku.toLocaleLowerCase().includes(query)
                        || name.toLocaleLowerCase().includes(query),
                    matchesCategory = !category || row.categories.includes(category);

                if (type === 'missing') {
                    matchesData = row.$row.find('[data-missing="1"]').length > 0;
                } else if (type === 'uncategorized') {
                    matchesData = !row.categories.length;
                } else if (type === 'changed') {
                    matchesData = Array.from(row.cells.values()).some(function (cell) {
                        return state.change(cell.state) !== null;
                    });
                }
                row.$row.prop('hidden', !(matchesText && matchesCategory && matchesData));
            });
            if (selectedRange.some(function (cell) {
                return cell.row.$row.prop('hidden');
            })) {
                selectRange(null, []);
            }
            edit.find('.kk-visible').text(format($t('%1 of %2 products shown'), [visibleRows().length, rows.size]));
            edit.find('.kk-empty').prop('hidden', visibleRows().length > 0);
            update();
        }

        function clearFilters() {
            edit.find('#kk-search, #kk-category, #kk-data-filter').val('');
            filter();
        }

        function showEdit() {
            reviewId = null;
            review.prop('hidden', true);
            edit.prop('hidden', false);
        }

        function showErrors(message, focus) {
            var list = notice.find('.kk-errors').empty();

            rows.forEach(function (row) {
                row.$row.find('.kk-cell-error').empty().prop('hidden', true);
                row.$row.find('[aria-invalid]').removeAttr('aria-invalid');
            });
            errors.forEach(function (error) {
                var row = rows.get(String(error.id)),
                    cell = row && row.cells.get(error.field),
                    description = error.line ? format($t('Line %1'), [error.line]) : '',
                    label,
                    item;

                if (row) {
                    label = cell ? cell.$cell.attr('data-label') : error.field;
                    description = [description, row.sku, label].filter(Boolean).join(' · ');
                }
                item = $('<li>').appendTo(list);
                $('<span>').text(description ? description + ' · ' + error.message : error.message).appendTo(item);
                if (cell) {
                    cell.$cell.find('.kk-cell-error').text(error.message).prop('hidden', false);
                    $(cell.control).attr('aria-invalid', 'true');
                    $('<button>', {type: 'button', class: 'action-tertiary'})
                        .text($t('Go to cell'))
                        .attr('aria-label', format($t('Go to %1 · %2'), [row.sku, label]))
                        .on('click', function () {
                            showEdit();
                            if (row.$row.prop('hidden')) {
                                clearFilters();
                            }
                            cell.control.focus();
                        }).appendTo(item);
                }
                if (row && Array.from(row.cells.values()).some(function (itemCell) {
                    return state.change(itemCell.state) !== null;
                })) {
                    $('<button>', {type: 'button', class: 'action-tertiary'})
                        .text($t('Remove product edits'))
                        .attr('aria-label', format($t('Remove edits for %1'), [row.sku]))
                        .on('click', function () {
                            showEdit();
                            resetRows([row]);
                            preview();
                        }).appendTo(item);
                }
            });
            notice.find('strong').text(message || $t('Review the cells that need attention.'));
            list.prop('hidden', !errors.length);
            notice.prop('hidden', false);
            if (focus) {
                notice.trigger('focus');
            }
        }

        function clearErrors() {
            if (errors.length) {
                edit.find('.kk-cell-error').empty().prop('hidden', true);
                edit.find('[aria-invalid]').removeAttr('aria-invalid');
                errors = [];
            }
            notice.prop('hidden', true);
        }

        function clearCellError(cell) {
            var originalCount = errors.length;

            errors = errors.filter(function (error) {
                return String(error.id) !== cell.row.id || error.field !== cell.field;
            });
            if (errors.length === originalCount) {
                return;
            }
            cell.$cell.find('.kk-cell-error').empty().prop('hidden', true);
            $(cell.control).removeAttr('aria-invalid');
            if (errors.length) {
                showErrors(null, false);
            } else {
                notice.prop('hidden', true);
            }
        }

        function setBusy(value) {
            busy = value;
            work.prop('disabled', value);
        }

        function request(action, payload, done, afterFailure) {
            if (busy) {
                return;
            }
            setBusy(true);
            clearErrors();
            payload.action = action;
            payload.token = root.attr('data-token');

            $.ajax({
                url: root.attr('data-url'),
                type: 'POST',
                dataType: 'json',
                data: {form_key: window.FORM_KEY, payload: JSON.stringify(payload)},
                showLoader: true
            }).done(function (response) {
                setBusy(false);
                if (!response || !response.success) {
                    errors = response && Array.isArray(response.errors) ? response.errors : [];
                    if (afterFailure) {
                        afterFailure();
                    }
                    showErrors(response && response.message || $t('Reopen the selection and try again.'), true);

                    return;
                }
                done(response.data);
            }).fail(function () {
                setBusy(false);
                if (afterFailure) {
                    afterFailure();
                }
                showErrors($t('Could not confirm the request. Check Drafts & Jobs or Bulk Edit History before retrying.'), true);
            });
        }

        function updateCell(cell, value, explicitOverride) {
            state.enter(cell.state, value, explicitOverride);
            setControl(cell, cell.state.value);
            redrawCell(cell);
        }

        function resetRows(selection) {
            var ids = new Set(selection.map(function (row) {
                return row.id;
            }));

            selection.forEach(function (row) {
                row.cells.forEach(function (cell) {
                    state.reset(cell.state);
                    setControl(cell, cell.state.value);
                    redrawCell(cell);
                });
            });
            errors = errors.filter(function (error) {
                return !ids.has(String(error.id));
            });
            edit.find('.kk-cell-error').empty().prop('hidden', true);
            edit.find('[aria-invalid]').removeAttr('aria-invalid');
            if (errors.length) {
                showErrors(null, false);
            } else {
                notice.prop('hidden', true);
            }
            selectRange(null, []);
            filter();
        }

        function selectOperation() {
            var operation = edit.find('.kk-op').val(),
                isOption = ['status', 'visibility'].includes(operation);

            edit.find('.kk-find').prop('hidden', operation !== 'replace');
            edit.find('.kk-value').val('').prop('hidden', isOption);
            edit.find('[data-options]').each(function () {
                this.hidden = this.dataset.options !== operation;
            });
        }

        function fillChecked() {
            var operation = edit.find('.kk-op').val(),
                value = edit.find('.kk-value').val(),
                find = edit.find('.kk-find').val(),
                field = ['status', 'visibility'].includes(operation) ? operation :
                    (['prefix', 'suffix', 'replace'].includes(operation) ? 'name' : 'price'),
                cells = checkedRows().map(function (row) {
                    return row.cells.get(field);
                }),
                prices = {};

            clearErrors();
            if (cells.some(function (cell) {
                return !cell || cell.state.inherit;
            })) {
                showErrors($t('Uncheck rows with read-only cells or pending inheritance for this operation.'), true);

                return;
            }
            if (field === 'price') {
                cells.forEach(function (cell) {
                    prices[cell.row.id] = cell.state.value;
                });
                request('calculate', {operation: operation, operand: value, values: prices}, function (data) {
                    cells.forEach(function (cell) {
                        updateCell(cell, data.prices[cell.row.id]);
                    });
                    filter();
                });

                return;
            }
            if (operation === 'replace' && !find) {
                showErrors($t('Enter the text to find.'), true);

                return;
            }
            cells.forEach(function (cell) {
                var next = cell.state.value;

                switch (operation) {
                case 'prefix':
                    next = value + next;
                    break;
                case 'suffix':
                    next += value;
                    break;
                case 'replace':
                    next = next.split(find).join(value);
                    break;
                default:
                    next = edit.find('[data-options="' + operation + '"]').val();
                }
                if (next !== cell.state.value) {
                    updateCell(cell, next);
                }
            });
            filter();
        }

        function fillRange() {
            var first = selectedRange[0],
                target = selectedRange.slice(1);

            clearErrors();
            if (first.state.inherit || target.some(function (cell) {
                return !supportsValue(cell, first.state.value);
            })) {
                showErrors($t('Choose a source value that all cells in the range can use.'), true);

                return;
            }
            target.forEach(function (cell) {
                if (first.state.value !== cell.state.value || cell.state.inherit) {
                    updateCell(cell, first.state.value);
                }
            });
            filter();
        }

        function fillSheet(payload, clearSource) {
            var result = edit.find('.kk-match-result').empty();

            request('paste', payload, function (data) {
                var pending = [];

                Object.entries(data.values || {}).forEach(function (entry) {
                    var row = rows.get(entry[0]);

                    Object.entries(entry[1]).forEach(function (field) {
                        pending.push({
                            cell: row && row.cells.get(field[0]),
                            value: String(field[1])
                        });
                    });
                });
                if (pending.some(function (item) {
                    return !item.cell || !supportsValue(item.cell, item.value);
                })) {
                    showErrors($t('Some spreadsheet cells are unavailable in this view. Check the editable columns.'), true);

                    return;
                }
                pending.forEach(function (item) {
                    updateCell(item.cell, item.value, true);
                });
                clearSource();
                result.text(format($t('Matched SKUs · %1'), [Object.keys(data.values || {}).length]));
                filter();
            });
        }

        function paste() {
            var sheet = edit.find('#kk-sheet');

            fillSheet({sheet: sheet.val()}, function () { sheet.val(''); });
        }

        function importSheet() {
            var file = fileInput.files[0];

            if (!file || busy) {
                return;
            }
            edit.find('.kk-match-result').empty();
            setBusy(true);
            readFile(file).then(function (payload) {
                setBusy(false);
                fillSheet(payload, function () {
                    fileInput.value = '';
                    importButton.prop('disabled', true);
                });
            }, function (error) {
                setBusy(false);
                showErrors(error.message, true);
            });
        }

        function filterReview() {
            var risk = review.find('#kk-risk').val(),
                items = review.find('tbody tr'),
                checked = checkedReviewIds().size;

            items.each(function () {
                this.hidden = risk && !this.dataset.risks.split(',').includes(risk);
            });
            review.find('.kk-review-count')
                .text(format($t('%1 of %2 edits shown'), [items.filter(':not([hidden])').length, items.length]));
            review.find('.kk-review-empty').prop('hidden', items.filter(':not([hidden])').length > 0);
            review.find('.kk-remove').prop('disabled', !checked)
                .text(checked ? format($t('Remove edits for %1 products and re-review'), [checked]) :
                    $t('Remove checked products’ edits and re-review'));
        }

        function checkedReviewIds() {
            return new Set(review.find('.kk-remove-choice:checked').map(function () {
                return this.dataset.productId;
            }).get());
        }

        function reviewCell(line, column, value) {
            var heading = column === 'sku',
                headerId = 'kk-review-' + column,
                node = $(document.createElement(heading ? 'th' : 'td')).attr({
                    headers: headerId,
                    role: heading ? 'rowheader' : 'cell',
                    class: headerId
                }).appendTo(line);

            if (heading) {
                node.attr('scope', 'row');
            } else if (column !== 'remove') {
                $('<span>', {class: 'kk-review-caption', 'aria-hidden': 'true'})
                    .text(review.find('#' + headerId).text().trim()).appendTo(node);
            }
            if (value !== undefined && value !== null) {
                node[0].appendChild(document.createTextNode(value));
            }
            return node;
        }

        function showReview(data) {
            var body = review.find('tbody').empty(),
                notes = review.find('.kk-pricing-notes'),
                list = notes.find('ul').empty(),
                bySku = new Map();

            rows.forEach(function (row) {
                bySku.set(row.sku, row);
            });
            reviewId = data.review;
            data.cells.forEach(function (cell, index) {
                var meta = (data.meta || [])[index] || {},
                    flags = meta.risks || [],
                    row = bySku.get(cell.sku),
                    id = meta.id || (row && row.id),
                    line = $('<tr>', {role: 'row'}).attr('data-risks', flags.join(',')).appendTo(body),
                    remove = reviewCell(line, 'remove'),
                    label,
                    riskList;

                if (id) {
                    $('<input>', {type: 'checkbox', class: 'kk-remove-choice'})
                        .attr('data-product-id', id)
                        .attr('aria-label', format($t('Remove edits for %1'), [cell.sku]))
                        .appendTo(remove);
                }
                reviewCell(line, 'sku', cell.sku);
                label = reviewCell(line, 'scope', cell.field);
                if (meta.scope) {
                    $('<small>').text(meta.scope).appendTo(label);
                }
                reviewCell(line, 'before', cell.before);
                reviewCell(line, 'after', cell.after).addClass('kk-proposed');
                riskList = reviewCell(line, 'flags');
                flags.forEach(function (risk) {
                    if (risks[risk]) {
                        $('<span>', {class: 'kk-risk'}).text(risks[risk]).appendTo(riskList);
                    }
                });
            });
            notes.prop('hidden', !data.pricing || !data.pricing.length);
            (data.pricing || []).forEach(function (text) {
                $('<li>').text(text).appendTo(list);
            });
            review.find('.kk-apply').prop('hidden', Boolean(data.requiresApproval || data.revision));
            review.find('.kk-review-approval').prop('hidden', !data.requiresApproval);
            review.find('.kk-review-revision').prop('hidden', !data.revision);
            review.find('.kk-recovery').prop('hidden', !data.manualRecovery);
            review.find('.kk-save').text(data.revision ? $t('Save revision') :
                (data.requiresApproval ? $t('Save for approval') : $t('Save draft')));
            edit.prop('hidden', true);
            review.prop('hidden', false);
            filterReview();
            review.find('h2').text(format($t('Review %1 edits across %2 products'), [data.cells.length, data.products]))
                .trigger('focus');
        }

        function preview() {
            var changes = collect();

            if (!changes.cells) {
                showEdit();
                update();
                if (!errors.length) {
                    showErrors($t('No pending edits to review.'), true);
                }

                return;
            }
            request('preview', {values: changes.values, rounding: edit.find('#kk-rounding').val() || ''},
                showReview, showEdit);
        }

        function done(message, show) {
            finished = true;
            work.prop('hidden', true);
            root.find('.kk-done').prop('hidden', false).find('h2').text(message).trigger('focus');
            root.find(show).prop('hidden', false);
        }

        edit.find('[data-product]').each(function () {
            var row = {
                id: this.dataset.product,
                sku: this.dataset.sku,
                name: this.dataset.name,
                categories: this.dataset.categories ? this.dataset.categories.split(',') : [],
                $row: $(this),
                pick: $(this).find('.kk-pick')[0],
                cells: new Map()
            };

            rows.set(row.id, row);
            row.$row.find('[data-field]').each(function () {
                var $cell = $(this).closest('[data-cell]'),
                    data = this.parentElement.dataset,
                    cell = {
                        row: row,
                        control: this,
                        field: this.dataset.field,
                        fallback: data.fallback,
                        $cell: $cell,
                        state: state.cell($cell.attr('data-value'), data.initial,
                            data.inherited === '' ? null : data.inherited === '1', data.hasInitial === '1')
                    };

                row.cells.set(cell.field, cell);
                cellsByControl.set(cell.control, cell);
                setControl(cell, cell.state.value);
                redrawCell(cell);
            });
        });
        initialDraft = JSON.stringify(collect().values);
        columnPresets({}, edit.find('.kk-view')[0]);
        membershipPicker(root, function (control) {
            return cellsByControl.get(control).state;
        });

        edit.on('input change', '[data-field]', function () {
            var cell = cellsByControl.get(this),
                entered = valueOf(this);

            if (this.multiple && entered.split(',').sort().join(',') ===
                cell.state.baseline.split(',').sort().join(',')) {
                entered = cell.state.baseline;
            }
            if (entered === cell.state.value && !cell.state.inherit) {
                return;
            }
            state.enter(cell.state, entered);
            redrawCell(cell);
            clearCellError(cell);
            update();
        });
        edit.on('focusin', '[data-field]', function () {
            activeCell = cellsByControl.get(this);
            if (!selectedRange.includes(activeCell)) {
                selectRange(null, []);
            }
        });
        edit.on('mousedown', '[data-field]', function (event) {
            if (event.shiftKey && activeCell && !this.multiple) {
                event.preventDefault();
                extendRange(layout(), cellsByControl.get(this));
            }
        });
        edit.on('keydown', '[data-field]', function (event) {
            var cell = cellsByControl.get(this),
                grid,
                target;

            if (event.key === 'Escape' && (this.tagName === 'INPUT' || this.tagName === 'TEXTAREA')) {
                state.reset(cell.state);
                setControl(cell, cell.state.value);
                redrawCell(cell);
                clearCellError(cell);
                update();

                return;
            }
            if (!event.altKey || event.ctrlKey || event.metaKey || !event.key.startsWith('Arrow')) {
                return;
            }
            if (event.shiftKey && !['ArrowUp', 'ArrowDown'].includes(event.key)) {
                return;
            }
            event.preventDefault();
            grid = layout();
            target = state.next(grid, coordinates(grid, cell), event.key);
            if (!target) {
                return;
            }
            if (event.shiftKey) {
                extendRange(grid, target);
            } else {
                selectRange(null, []);
                target.control.focus();
            }
        });
        edit.on('click', '.kk-inherit', function () {
            var cell = cellsByControl.get($(this).closest('.kk-cell-control').find('[data-field]')[0]);

            state.toggleInheritance(cell.state);
            setControl(cell, cell.state.value);
            redrawCell(cell);
            clearCellError(cell);
            update();
        });
        edit.on('change', '.kk-pick', update);
        edit.find('.kk-all').on('change', function () {
            var checked = this.checked;

            visibleRows().forEach(function (row) {
                row.pick.checked = checked;
            });
            update();
        });
        edit.find('.kk-op').on('change', selectOperation);
        edit.find('.kk-fill').on('click', fillChecked);
        edit.find('.kk-fill-range').on('click', fillRange);
        edit.find('.kk-paste').on('click', paste);
        $(fileInput).on('change', function () {
            importButton.prop('disabled', !this.files.length);
        });
        importButton.on('click', importSheet);
        edit.find('.kk-revert').on('click', function () {
            resetRows(checkedRows());
        });
        edit.find('.kk-preview').on('click', preview);
        edit.find('#kk-search').on('input', filter);
        edit.find('#kk-category, #kk-data-filter').on('change', filter);
        edit.find('.kk-clear-filters').on('click', clearFilters);
        edit.find('.kk-view').on('submit', function (event) {
            var form = this;

            event.preventDefault();
            function submit() {
                form.querySelector('[name="form_key"]').value = window.FORM_KEY;
                finished = true;
                form.submit();
            }
            if (form.querySelectorAll('[name="extras[]"]:checked').length > 16) {
                clearErrors();
                showErrors($t('Choose up to 16 extra columns.'), true);

                return;
            }
            if (dirty) {
                confirm({
                    title: $t('Discard pending edits?'),
                    content: $t('Updating the view opens a new editing session. Save or apply your edits first to keep them.'),
                    actions: {confirm: submit}
                });
            } else {
                submit();
            }
        });
        notice.find('.kk-dismiss').on('click', function () {
            notice.prop('hidden', true);
            (review.prop('hidden') ? edit.find('.kk-preview:enabled, #kk-search').first() : review.find('h2'))
                .trigger('focus');
        });
        review.find('#kk-risk option').each(function () {
            risks[this.value] = this.textContent;
        });
        review.find('#kk-risk').on('change', filterReview);
        review.on('change', '.kk-remove-choice', function () {
            var choice = this;

            review.find('.kk-remove-choice').filter(function () {
                return this.dataset.productId === choice.dataset.productId;
            }).prop('checked', choice.checked);
            filterReview();
        });
        review.find('.kk-remove').on('click', function () {
            var ids = checkedReviewIds();

            showEdit();
            resetRows(Array.from(ids, function (id) {
                return rows.get(id);
            }).filter(Boolean));
            preview();
        });
        review.find('.kk-back').on('click', function () {
            showEdit();
            edit.find('.kk-preview').trigger('focus');
        });
        review.find('.kk-apply').on('click', function () {
            request('apply', {review: reviewId}, function (data) {
                done(format($t('Batch #%1 applied'), [data.batch]), '.kk-applied');
            }, function () {
                if (errors.length) {
                    showEdit();
                }
            });
        });
        review.find('.kk-save').on('click', function () {
            var title = review.find('#kk-job-title')[0],
                schedule = review.find('#kk-schedule')[0];

            title.value = title.value.trim();
            if (!title.reportValidity() || (schedule && !schedule.reportValidity())) {
                return;
            }
            request('save', {review: reviewId, title: title.value, schedule: schedule ?
                schedule.value.replace('T', ' ') : ''}, function (data) {
                var link = root.find('.kk-draft-link')[0],
                    url = new URL(link.href);

                url.searchParams.set('id', data.job);
                link.href = url.href;
                done(format($t('Draft #%1 saved'), [data.job]), '.kk-stored');
            }, function () {
                if (errors.length) {
                    showEdit();
                }
            });
        });
        window.addEventListener('beforeunload', function (event) {
            if (dirty && !finished) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        selectOperation();
        filter();
    };
});
