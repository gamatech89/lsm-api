<?php

/**
 * The production server (Hostinger) disables these PHP functions (disable_functions,
 * read on 2 Dec 2026). Calling one throws "Call to undefined function" — on 2 Dec a
 * getmypid() call stopped every scheduled check. Tests run where they all exist, so
 * this test reads app/ and fails on any call to them.
 */
const PRODUCTION_DISABLED_FUNCTIONS = [
        'apache_child_terminate',
        'apache_get_modules',
        'apache_get_version',
        'apache_getenv',
        'apache_note',
        'apache_setenv',
        'disk_free_space',
        'disk_total_space',
        'diskfreespace',
        'dl',
        'exec',
        'get_current_user',
        'getmygid',
        'getmyinode',
        'getmypid',
        'getmyuid',
        'getrusage',
        'highlight_file',
        'lchgrp',
        'lchown',
        'libxml_disable_entity_loader',
        'link',
        'passthru',
        'pclose',
        'pcntl_alarm',
        'pcntl_exec',
        'pcntl_fork',
        'pcntl_get_last_error',
        'pcntl_getpriority',
        'pcntl_setpriority',
        'pcntl_signal',
        'pcntl_signal_dispatch',
        'pcntl_sigprocmask',
        'pcntl_sigtimedwait',
        'pcntl_sigwaitinfo',
        'pcntl_strerror',
        'pcntl_wait',
        'pcntl_waitpid',
        'pcntl_wexitstatus',
        'pcntl_wifexited',
        'pcntl_wifsignaled',
        'pcntl_wifstopped',
        'pcntl_wstopsig',
        'pcntl_wtermsig',
        'popen',
        'posix_getpwuid',
        'posix_kill',
        'posix_mkfifo',
        'posix_setpgid',
        'posix_setsid',
        'posix_setuid',
        'posix_uname',
        'proc_nice',
        'proc_terminate',
        'prog_get_status',
        'shell_exec',
        'show_source',
        'symlink',
        'system',
];

/** Calls known to be broken on production, kept visible here until they are fixed. */
const KNOWN_DISABLED_CALLS = [
    // whois via exec() has never worked on Hostinger: the weekly domain expiry check fails.
    'app/Console/Commands/CheckDomainExpiry.php' => ['exec'],
];

/** Plain function calls in a PHP file: name followed by "(", not a method, static call, declaration or new. */
function phpFunctionCalls(string $file): array
{
    $tokens = token_get_all(file_get_contents($file));
    $calls = [];
    foreach ($tokens as $i => $token) {
        if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        $next = $i + 1;
        while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
            $next++;
        }
        if (($tokens[$next] ?? null) !== '(') {
            continue;
        }
        $prev = $i - 1;
        while (isset($tokens[$prev]) && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
            $prev--;
        }
        $before = $tokens[$prev] ?? null;
        if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }
        $calls[] = strtolower(ltrim($token[1], '\\'));
    }

    return $calls;
}

test('app code never calls a PHP function the production server disables', function () {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = str_replace(base_path() . '/', '', $file->getPathname());
        $hits = array_intersect(phpFunctionCalls($file->getPathname()), PRODUCTION_DISABLED_FUNCTIONS);
        $hits = array_diff($hits, KNOWN_DISABLED_CALLS[$relative] ?? []);
        if ($hits !== []) {
            $found[] = $relative . ': ' . implode(', ', array_unique($hits));
        }
    }

    expect($found)->toBe([]);
});

test('the scanner finds a disabled call', function () {
    $file = tempnam(sys_get_temp_dir(), 'php');
    file_put_contents($file, '<?php $pid = getmypid(); $x->exec(); Foo::system(); // shell_exec(');

    expect(array_values(array_intersect(phpFunctionCalls($file), PRODUCTION_DISABLED_FUNCTIONS)))->toBe(['getmypid']);
    unlink($file);
});
