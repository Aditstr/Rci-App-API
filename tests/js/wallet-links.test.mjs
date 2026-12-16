import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { formatRichText, extractAccountNumber } from '../../resources/js/utils/format-setting.js';

const membershipView = readFileSync(
    new URL('../../resources/js/views/client/MembershipView.vue', import.meta.url),
    'utf8',
);

const walletView = readFileSync(
    new URL('../../resources/js/views/client/WalletView.vue', import.meta.url),
    'utf8',
);

test('membership top-up link points at the client wallet page', () => {
    assert.match(membershipView, /to="\/client\/wallet"/);
    assert.doesNotMatch(membershipView, /(?:href|to)="\/wallet"/);
});

test('wallet page links back to the membership page', () => {
    assert.match(walletView, /to="\/client\/membership"/);
});

test('wallet page submits manual top-up to the existing API endpoint', () => {
    assert.match(walletView, /api\.post\('\/rci\/topup\/manual'/);
});

test('rich text setting strips html tags and preserves line breaks', () => {
    assert.equal(formatRichText('<p>BCA: 1234567890</p><p>a.n. RCI</p>'), 'BCA: 1234567890\na.n. RCI');
    assert.equal(extractAccountNumber('BCA: 1234567890\na.n. RCI'), '1234567890');
});
