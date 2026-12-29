const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const file = path.join(__dirname, '../../view/adminhtml/web/js/editor-file.js');
let readFile;

vm.runInThisContext(`(function (define) { ${fs.readFileSync(file, 'utf8')} })`)((dependencies, factory) => {
    readFile = factory((phrase) => phrase);
});

function choice(name, content) {
    const bytes = new Blob([content]);

    return {
        name,
        size: bytes.size,
        arrayBuffer: () => bytes.arrayBuffer()
    };
}

test('file staging preserves quoted cells, SKU spelling, newlines and Unicode for server validation', async () => {
    const csv = 'SKU,name\r\nMug-01,"Café, 日本"\r\n';
    const tsv = 'SKU\tname\nCafé-A\t日本\n';

    assert.deepEqual(await readFile(choice('chosen.CSV', '\uFEFF' + csv)), {sheet: csv, format: 'csv'});
    assert.deepEqual(await readFile(choice('chosen.tsv', tsv)), {sheet: tsv, format: 'tsv'});
    assert.deepEqual(await readFile(choice('chosen.txt', tsv)), {sheet: tsv, format: 'tsv'});
});

test('file staging validates byte bounds before reading and rejects unreadable or binary content', async () => {
    const maximum = choice('exact.tsv', 'é'.repeat(50000));
    const oversized = {name: 'large.tsv', size: 100001, arrayBuffer: () => assert.fail('should not read')};

    assert.equal((await readFile(maximum)).sheet.length, 50000);
    await assert.rejects(readFile(oversized), /100,000 bytes/);
    await assert.rejects(readFile(choice('empty.csv', '')), /with data/);
    await assert.rejects(readFile(choice('blank.csv', ' \t\n')), /with data/);
    await assert.rejects(readFile(choice('binary.csv', 'SKU\0name')), /with data/);
    await assert.rejects(readFile(choice('invalid.csv', new Uint8Array([0xC3, 0x28]))), /UTF-8/);
    await assert.rejects(readFile(choice('book.xlsx', 'SKU,name')), /Choose a CSV/);
});
