import assert from 'node:assert/strict';
import test from 'node:test';
import { sameOriginUrl } from '../resources/js/same-origin-url.js';

const current = 'https://support.example/admin/tickets?page=1';

test('allows internal links, filters, pagination and fragments', () => {
    const cases = [
        ['/admin/accounts?category_filter=recipients', 'https://support.example/admin/accounts?category_filter=recipients'],
        ['?page=2', 'https://support.example/admin/tickets?page=2'],
        ['#details', `${current}#details`],
        ['https://support.example:443/admin', 'https://support.example/admin'],
    ];

    for (const [link, expected] of cases) {
        assert.equal(sameOriginUrl(link, current)?.href, expected);
    }
    assert.equal(sameOriginUrl('/login', 'http://localhost:8000/')?.href, 'http://localhost:8000/login');
});

test('rejects external origins, credentials, and non-web URLs', () => {
    const destinations = [
        'https://other.example/admin',
        '//other.example/',
        String.raw`/\other.example/`,
        'http://support.example/admin',
        'https://support.example:8443/admin',
        'https://support.example@other.example/',
        'https://user@support.example/',
        'blob:https://support.example/example',
        'javascript:void(0)',
        'data:text/plain,example',
        'http://[',
        '',
        null,
    ];

    for (const destination of destinations) {
        assert.equal(sameOriginUrl(destination, current), null, String(destination));
    }
});
