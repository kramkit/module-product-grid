define(['mage/translate'], function ($t) {
    'use strict';

    return async function (file) {
        var extension = /\.(csv|tsv|txt)$/i.exec(file.name),
            text;

        if (!extension) {
            throw new Error($t('Choose a CSV, TSV or tab-delimited TXT file.'));
        }
        if (file.size === 0 || file.size > 100000) {
            throw new Error($t('Choose a file with data and a size of at most 100,000 bytes.'));
        }
        try {
            text = new TextDecoder('utf-8', {fatal: true}).decode(await file.arrayBuffer());
        } catch (error) {
            throw new Error($t('Could not read the file. Save it as UTF-8 and try again.'));
        }
        if (!text.trim() || text.includes('\0')) {
            throw new Error($t('Choose a UTF-8 spreadsheet file with data.'));
        }
        return {sheet: text, format: extension[1].toLowerCase() === 'csv' ? 'csv' : 'tsv'};
    };
});
