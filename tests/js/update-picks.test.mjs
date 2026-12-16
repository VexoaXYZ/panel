import assert from 'node:assert/strict';
import test from 'node:test';
import {
    allPicked,
    toggle,
    uniqueUpdates,
} from '../../resources/js/lib/updatePicks.ts';

const pkg = (name, extra = {}) => ({
    name,
    from: '1.0',
    to: '1.1',
    security: false,
    archs: ['amd64'],
    ...extra,
});

await test('a package listed once per architecture is one row', () => {
    const rows = uniqueUpdates([
        pkg('ibus-gtk3'),
        pkg('ibus-gtk3', { archs: ['i386'] }),
        pkg('ibus-gtk3'),
        pkg('libc6'),
        pkg('libc6', { archs: ['i386'], security: true }),
    ]);

    assert.deepEqual(
        rows.map((p) => [p.name, p.security, p.archs]),
        [
            ['libc6', true, ['amd64', 'i386']],
            ['ibus-gtk3', false, ['amd64', 'i386']],
        ],
    );
});

await test('the input list is left as it was', () => {
    const input = [pkg('curl'), pkg('curl', { archs: ['i386'] })];
    uniqueUpdates(input);
    assert.deepEqual(input[0].archs, ['amd64']);
});

await test('unticking one row unticks only that row, and ticking it again brings it back', () => {
    const rows = uniqueUpdates([
        pkg('ibus-data'),
        pkg('ibus-gtk3'),
        pkg('ibus-gtk3', { archs: ['i386'] }),
        pkg('ibus-gtk4'),
    ]);
    let selected = rows.map((p) => p.name);
    assert.equal(allPicked(selected, rows), true);

    selected = toggle(selected, 'ibus-gtk3', false);
    assert.deepEqual(selected, ['ibus-data', 'ibus-gtk4']);
    assert.equal(allPicked(selected, rows), false);

    selected = toggle(selected, 'ibus-gtk3', false);
    assert.deepEqual(selected, ['ibus-data', 'ibus-gtk4']);

    selected = toggle(selected, 'ibus-gtk3', true);
    selected = toggle(selected, 'ibus-gtk3', true);
    assert.equal(selected.filter((n) => n === 'ibus-gtk3').length, 1);
    assert.equal(allPicked(selected, rows), true);
});

await test('everything picked means every listed update, not a matching count', () => {
    const rows = [pkg('a'), pkg('b')];
    assert.equal(allPicked(['a', 'a'], rows), false);
    assert.equal(allPicked(['a', 'gone'], rows), false);
    assert.equal(allPicked([], []), false);
});
