<?php

require_once __DIR__.'/../../scripts/lang.php';

test('the translation files are in order, so pull requests that add strings rarely conflict', function () {
    $unsorted = array_map(fn (string $file) => 'lang/'.basename($file), lang_unsorted(dirname(__DIR__, 2)));

    expect($unsorted)->toBe([], 'Out of order: '.implode(', ', $unsorted).'. Run: composer lang:sort');
});

test('sorting keeps every string, in byte order, and numbers stay keys', function () {
    $sorted = lang_sorted(['b' => '2', 'B' => '1', '404' => 'x', 'a b' => '3', 'Ä' => '4']);

    expect(array_map(strval(...), array_keys($sorted)))->toBe(['404', 'B', 'a b', 'b', 'Ä']);
    expect(lang_decode(lang_encode($sorted)))->toBe($sorted);
    expect(lang_encode(['404' => 'x']))->toBe("{\n    \"404\": \"x\"\n}\n");
});
