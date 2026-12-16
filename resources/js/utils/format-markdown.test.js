import test from 'node:test';
import assert from 'node:assert/strict';
import { formatMarkdown } from './format-markdown.js';

test('formatMarkdown renders bold, italic, and headings cleanly', () => {
    const html = formatMarkdown('### Dasar Hukum\nHalo **RCI AI** dengan *catatan*.');
    assert.match(html, /<p class="font-semibold[^"]*">Dasar Hukum<\/p>/);
    assert.match(html, /<strong class="font-semibold">RCI AI<\/strong>/);
    assert.match(html, /<em>catatan<\/em>/);
});

test('formatMarkdown renders bullet lists and safe external links', () => {
    const html = formatMarkdown('- Lihat [UU Cipta Kerja](https://peraturan.bpk.go.id)\n- Sumber: https://jdih.go.id');
    assert.match(html, /<ul class="list-disc/);
    assert.match(html, /href="https:\/\/peraturan\.bpk\.go\.id"/);
    assert.match(html, /rel="noopener noreferrer"/);
    assert.match(html, /href="https:\/\/jdih\.go\.id"/);
});

test('formatMarkdown escapes raw HTML and blocks javascript URLs', () => {
    const html = formatMarkdown('<script>alert(1)</script> [klik](javascript:alert(1))');
    assert.doesNotMatch(html, /<script>/i);
    assert.doesNotMatch(html, /href="javascript:/i);
    assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
});
