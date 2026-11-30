<?php

use App\Services\UpdateCheck\PagePicker;

$html = '<html><header><nav><a href="/">Home</a><a href="/leistungen/">Leistungen</a><a href="https://www.x.de/ueber-uns/">Über</a>
  <a href="#top">Top</a><a href="/flyer.pdf">Flyer</a><a href="https://facebook.com/x">FB</a><a href="tel:+49">Tel</a>
  <a href="/team/">Team</a><a href="/blog/">Blog</a></nav></header><footer><a href="/kontakt/">Kontakt</a><a href="/wp-login.php">Login</a></footer></html>';

test('picks home, the contact page, then up to 3 nav links', function () use ($html) {
    expect(PagePicker::pick($html, 'https://x.de'))->toBe(['/', '/kontakt/', '/leistungen/', '/ueber-uns/', '/team/']);
});

test('respects the maximum', fn () => expect(PagePicker::pick($html, 'https://x.de', 3))->toBe(['/', '/kontakt/', '/leistungen/']));

test('a page without links gives only the homepage', fn () => expect(PagePicker::pick('<html></html>', 'https://x.de'))->toBe(['/']));

test('finds impressum by link text', function () {
    expect(PagePicker::pick('<a href="/rechtliches/">Impressum</a>', 'https://x.de'))->toBe(['/', '/rechtliches/']);
});

test('skips query-only links, mailto, wp-admin and drops queries and fragments', function () {
    $h = '<nav><a href="?lang=en">EN</a><a href="mailto:a@x.de">Mail</a><a href="/wp-admin/">Admin</a>
          <a href="/angebot/?ref=nav#top">Angebot</a><a href="javascript:void(0)">JS</a></nav>';

    expect(PagePicker::pick($h, 'https://x.de'))->toBe(['/', '/angebot/']);
});

test('links outside a subdirectory install are skipped, inside ones are relative to it', function () {
    $h = '<nav><a href="https://x.de/blog/kontakt/">Kontakt</a><a href="https://x.de/other/">Other</a><a href="team/">Team</a></nav>';

    expect(PagePicker::pick($h, 'https://x.de/blog'))->toBe(['/', '/kontakt/', '/team/']);
});

test('no duplicates', function () {
    $h = '<nav><a href="/kontakt/">Kontakt</a><a href="/kontakt/">Kontakt</a><a href="https://x.de/kontakt/">K</a></nav>';

    expect(PagePicker::pick($h, 'https://x.de'))->toBe(['/', '/kontakt/']);
});
