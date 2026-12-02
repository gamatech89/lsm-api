<?php

use App\Support\UrlGuard;

afterEach(function () {
    UrlGuard::resolveUsing(null);
});

test('blocks private, loopback, metadata and non-http urls', function () {
    foreach (['http://127.0.0.1/', 'http://10.0.0.5/', 'http://169.254.169.254/', 'file:///etc/passwd', 'ftp://1.1.1.1/', 'http://[::1]/'] as $u) {
        expect(UrlGuard::isBlocked($u))->toBeTrue($u);
    }
});

test('allows a public ip literal', function () {
    expect(UrlGuard::isBlocked('https://93.184.216.34/'))->toBeFalse();
});

test('uses the injected resolver for host names', function () {
    UrlGuard::resolveUsing(fn ($h) => $h === 'client.example.com' ? ['93.184.216.34'] : ['10.0.0.1']);

    expect(UrlGuard::isBlocked('https://client.example.com/'))->toBeFalse();
    expect(UrlGuard::isBlocked('https://intranet.example.com/'))->toBeTrue();
});

test('blocks when any resolved address is private', function () {
    UrlGuard::resolveUsing(fn () => ['93.184.216.34', '192.168.1.10']);

    expect(UrlGuard::isBlocked('https://mixed.example.com/'))->toBeTrue();
});

test('fails closed when the host does not resolve', function () {
    UrlGuard::resolveUsing(fn () => []);

    expect(UrlGuard::isBlocked('https://nowhere.example/'))->toBeTrue();
});

test('fails closed on urls without a host', function () {
    expect(UrlGuard::isBlocked('not a url'))->toBeTrue();
});
