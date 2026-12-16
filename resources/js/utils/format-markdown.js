const escapeHtml = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

const formatInline = (text) => {
    let out = escapeHtml(text);

    // Markdown links: [label](https://...)
    out = out.replace(
        /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g,
        '<a href="$2" target="_blank" rel="noopener noreferrer" class="underline text-[#fc5000] hover:opacity-80 break-all">$1</a>'
    );

    // Bare URLs not already inside an anchor tag
    out = out.replace(
        /(^|[\s(])(https?:\/\/[^\s<)]+)/g,
        '$1<a href="$2" target="_blank" rel="noopener noreferrer" class="underline text-[#fc5000] hover:opacity-80 break-all">$2</a>'
    );

    // Inline code
    out = out.replace(/`([^`]+)`/g, '<code class="px-1 py-0.5 rounded bg-black/5 text-[0.9em] font-mono">$1</code>');

    // Bold (**text**) and italic (*text*)
    out = out.replace(/\*\*([^*]+)\*\*/g, '<strong class="font-semibold">$1</strong>');
    out = out.replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>');

    return out;
};

/**
 * Render safe, HTML-escaped Markdown subset for AI chat bubbles.
 */
export function formatMarkdown(raw) {
    if (raw === null || raw === undefined) return '';
    const text = String(raw).replace(/\r\n?/g, '\n').trim();
    if (!text) return '';

    const lines = text.split('\n');
    const blocks = [];
    let listItems = [];

    const flushList = () => {
        if (!listItems.length) return;
        blocks.push(`<ul class="list-disc pl-5 space-y-1 my-1.5">${listItems.join('')}</ul>`);
        listItems = [];
    };

    for (const line of lines) {
        const trimmed = line.trim();

        if (!trimmed) {
            flushList();
            blocks.push('<div class="h-2"></div>');
            continue;
        }

        const heading = trimmed.match(/^#{1,4}\s+(.+)$/);
        if (heading) {
            flushList();
            blocks.push(`<p class="font-semibold text-[#070607] mt-2 mb-1">${formatInline(heading[1])}</p>`);
            continue;
        }

        const bullet = trimmed.match(/^[-*•]\s+(.+)$/);
        if (bullet) {
            listItems.push(`<li>${formatInline(bullet[1])}</li>`);
            continue;
        }

        flushList();
        blocks.push(`<p class="my-1">${formatInline(trimmed)}</p>`);
    }

    flushList();
    return blocks.join('');
}
