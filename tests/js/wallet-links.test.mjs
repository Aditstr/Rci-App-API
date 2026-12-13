import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const membershipView = readFileSync(
    new URL('../../resources/js/views/client/MembershipView.vue', import.meta.url),
    'utf8',
);

const walletView = readFileSync(
    new URL('../../resources/js/views/client/WalletView.vue', import.meta.url),
    'utf8',
);

test('membership top-up link points at the client wallet page', () => {
    assert.match(membershipView, /href="\/client\/wallet"/);
    assert.doesNotMatch(membershipView, /href="\/wallet"/);
});

test('wallet page links back to the membership page', () => {
    assert.match(walletView, /to="\/client\/membership"/);
});

test('wallet page submits manual top-up to the existing API endpoint', () => {
    assert.match(walletView, /api\.post\('\/rci\/topup\/manual'/);
});
