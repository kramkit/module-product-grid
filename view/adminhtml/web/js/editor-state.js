define([], function () {
    'use strict';

    var inheritValue = '__INHERIT__',
        vectors = {
            ArrowLeft: [0, -1],
            ArrowRight: [0, 1],
            ArrowUp: [-1, 0],
            ArrowDown: [1, 0]
        };

    function cell(baseline, initial, inherited, hasInitial) {
        return {
            baseline: baseline,
            value: initial === inheritValue ? baseline : initial,
            inherited: inherited,
            inherit: initial === inheritValue && inherited !== null,
            override: inherited === true && initial !== inheritValue && initial === baseline && hasInitial
        };
    }

    function change(state) {
        if (state.inherit) {
            return state.inherited === false ? inheritValue : null;
        }

        return state.value !== state.baseline || state.override ? state.value : null;
    }

    function enter(state, value, explicitOverride) {
        state.inherit = value === inheritValue && state.inherited !== null;
        state.override = !state.inherit && state.inherited === true && (state.override || explicitOverride);
        state.value = state.inherit ? state.baseline : value;
    }

    function reset(state) {
        state.value = state.baseline;
        state.inherit = false;
        state.override = false;
    }

    function toggleInheritance(state) {
        if (state.inherit || (state.inherited === true && change(state) !== null)) {
            reset(state);
        } else if (state.inherited === true) {
            state.override = true;
        } else if (state.inherited === false) {
            enter(state, inheritValue);
        }
    }

    function next(layout, start, key) {
        var direction = vectors[key],
            row = start[0] + direction[0],
            column = start[1] + direction[1];

        while (layout[row] && column >= 0 && column < layout[row].length) {
            if (layout[row][column]) {
                return layout[row][column];
            }
            row += direction[0];
            column += direction[1];
        }

        return null;
    }

    function range(layout, start, end) {
        var result = [],
            direction,
            row;

        if (start[1] !== end[1]) {
            return null;
        }
        direction = start[0] <= end[0] ? 1 : -1;
        for (row = start[0]; row !== end[0] + direction; row += direction) {
            if (!layout[row] || !layout[row][start[1]]) {
                return null;
            }
            result.push(layout[row][start[1]]);
        }

        return result;
    }

    function membershipIds(field, input) {
        var maximum = field === 'website_ids' ? 65535 : 4294967295,
            text = input.trim(),
            ids = text ? text.split(',').map(function (id) { return id.trim(); }) : [];

        if (ids.some(function (id) { return !/^[0-9]{1,10}$/.test(id) || Number(id) < 1 || Number(id) > maximum; })) {
            return null;
        }
        return new Set(ids.map(function (id) { return String(Number(id)); }));
    }

    return {
        inheritValue: inheritValue,
        cell: cell,
        change: change,
        enter: enter,
        reset: reset,
        toggleInheritance: toggleInheritance,
        next: next,
        range: range,
        membershipIds: membershipIds
    };
});
