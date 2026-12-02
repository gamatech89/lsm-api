<?php

use App\Services\UpdateCheck\PhpErrorDiff;

test('snapshot keys the plugin error list by hash', function () {
    $list = [
        ['hash' => 'f1', 'type' => 'fatal', 'count' => 2, 'plugin_slug' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php', 'message' => 'x'],
        ['hash' => 'w1', 'type' => 'warning', 'count' => 7, 'plugin_slug' => null, 'file' => '/x.php'],
        ['type' => 'notice'], // no hash: ignored
    ];

    expect(PhpErrorDiff::snapshot($list))->toBe([
        'f1' => ['type' => 'fatal', 'count' => 2, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php'],
        'w1' => ['type' => 'warning', 'count' => 7, 'plugin' => null, 'file' => '/x.php'],
    ]);
    expect(PhpErrorDiff::snapshot(null))->toBeNull();
});

test('a new fatal hash and a higher fatal count both count', function () {
    $b = ['f1' => ['type' => 'fatal', 'count' => 2, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/a.php']];
    $a = $b + ['f2' => ['type' => 'fatal', 'count' => 1, 'plugin' => null, 'file' => '/x.php']];
    $a['f1']['count'] = 3;

    $f = PhpErrorDiff::findings($b, $a, 'core', null);

    expect(collect($f)->pluck('rule')->all())->toBe(['new_fatal', 'new_fatal'])
        ->and(collect($f)->pluck('level')->unique()->all())->toBe(['warning'])
        ->and(collect($f)->pluck('target')->unique()->all())->toBe(['php_errors'])
        ->and($f[0]['text'])->toBe('PHP errors: 1 new fatal error in plugin "imagify"')
        ->and($f[1]['text'])->toBe('PHP errors: 1 new fatal error');
});

test('several new errors from one plugin are one line with a count', function () {
    $a = ['f1' => ['type' => 'fatal', 'count' => 1, 'plugin' => 'break-me', 'file' => 'a'],
          'f2' => ['type' => 'fatal', 'count' => 1, 'plugin' => 'break-me', 'file' => 'b'],
          'w1' => ['type' => 'warning', 'count' => 1, 'plugin' => 'break-me', 'file' => '/wp-content/plugins/break-me/x.php'],
          'w2' => ['type' => 'notice', 'count' => 1, 'plugin' => 'break-me', 'file' => '/wp-content/plugins/break-me/y.php']];

    $f = PhpErrorDiff::findings([], $a, 'plugin', 'break-me');

    expect(collect($f)->pluck('text')->all())->toBe([
        'PHP errors: 2 new fatal errors in plugin "break-me"',
        'PHP errors: 1 new warning in plugin "break-me"',
        'PHP errors: 1 new notice in plugin "break-me"',
    ]);
});

test('an unchanged fatal gives nothing', function () {
    $b = ['f1' => ['type' => 'fatal', 'count' => 2, 'plugin' => 'imagify', 'file' => 'x']];

    expect(PhpErrorDiff::findings($b, $b, 'plugins_all', null))->toBe([]);
});

test('a new warning counts only from the plugin that was updated', function () {
    $a = ['w1' => ['type' => 'warning', 'count' => 1, 'plugin' => 'yoast', 'file' => '/wp-content/plugins/yoast/x.php'],
          'w2' => ['type' => 'warning', 'count' => 1, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/x.php'],
          'w3' => ['type' => 'notice', 'count' => 1, 'plugin' => null, 'file' => '/var/www/wp-content/plugins/imagify/y.php']];

    $f = PhpErrorDiff::findings([], $a, 'plugin', 'imagify');

    expect($f)->toHaveCount(2)
        ->and(collect($f)->pluck('rule')->unique()->all())->toBe(['new_warning'])
        ->and($f[0]['text'])->toContain('imagify');
});

test('update all counts new warnings only from plugins that had an update', function () {
    $a = ['w1' => ['type' => 'warning', 'count' => 1, 'plugin' => 'yoast', 'file' => '/wp-content/plugins/yoast/x.php'],
          'w2' => ['type' => 'warning', 'count' => 1, 'plugin' => 'other', 'file' => '/wp-content/plugins/other/x.php'],
          'w3' => ['type' => 'warning', 'count' => 1, 'plugin' => null, 'file' => '/wp-includes/x.php']];

    expect(PhpErrorDiff::findings([], $a, 'plugins_all', null, ['yoast']))->toHaveCount(1);
    expect(PhpErrorDiff::findings([], $a, 'plugins_all', null, null))->toBe([]); // list unknown: warnings don't count
});

test('theme updates match warnings by theme folder; core ignores warnings', function () {
    $a = ['w1' => ['type' => 'warning', 'count' => 1, 'plugin' => null, 'file' => '/wp-content/themes/astra/functions.php']];

    expect(PhpErrorDiff::findings([], $a, 'theme', 'astra'))->toHaveCount(1);
    expect(PhpErrorDiff::findings([], $a, 'theme', 'hello'))->toBe([]);
    expect(PhpErrorDiff::findings([], $a, 'core', null))->toBe([]);
});

test('deprecated messages never count', function () {
    $a = ['d1' => ['type' => 'deprecated', 'count' => 1, 'plugin' => 'imagify', 'file' => '/wp-content/plugins/imagify/x.php']];

    expect(PhpErrorDiff::findings([], $a, 'plugin', 'imagify'))->toBe([]);
});

test('an old warning whose count rises gives nothing', function () {
    $b = ['w1' => ['type' => 'warning', 'count' => 5, 'plugin' => 'imagify', 'file' => 'x']];
    $a = ['w1' => ['type' => 'warning', 'count' => 9, 'plugin' => 'imagify', 'file' => 'x']];

    expect(PhpErrorDiff::findings($b, $a, 'plugin', 'imagify'))->toBe([]);
});

test('no snapshot on either side gives no findings', function () {
    expect(PhpErrorDiff::findings(null, ['x' => ['type' => 'fatal', 'count' => 1, 'plugin' => null, 'file' => 'x']], 'core', null))->toBe([]);
    expect(PhpErrorDiff::findings([], null, 'core', null))->toBe([]);
});
