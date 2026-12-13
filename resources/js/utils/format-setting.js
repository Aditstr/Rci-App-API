/**
 * Convert Filament RichEditor HTML into clean plain text with preserved line breaks.
 * Uses DOMParser instead of v-html so untrusted markup is never rendered as HTML.
 */
export function formatRichText(raw) {
    if (!raw || typeof raw !== 'string') return '';

    const withBreaks = raw
        .replace(/<\s*br\s*\/?>/gi, '\n')
        .replace(/<\/\s*(p|div|li|h[1-6]|tr)\s*>/gi, '\n')
        .replace(/<\s*li[^>]*>/gi, '- ');

    const cleaned =
        typeof DOMParser !== 'undefined'
            ? (new DOMParser().parseFromString(withBreaks, 'text/html').body.textContent || '')
                  .replace(/\u00a0/g, ' ')
                  .replace(/[ \t]+\n/g, '\n')
                  .replace(/\n{3,}/g, '\n\n')
                  .trim()
            : withBreaks
                  .replace(/<[^>]*>/g, '')
                  .replace(/&nbsp;/gi, ' ')
                  .replace(/&amp;/gi, '&')
                  .replace(/\n{3,}/g, '\n\n')
                  .trim();

    if (cleaned.startsWith('{') && cleaned.endsWith('}')) {
        try {
            const parsed = JSON.parse(cleaned);
            if (parsed && typeof parsed === 'object' && (parsed.bank_name || parsed.account_number)) {
                const lines = [];
                if (parsed.bank_name || parsed.account_number) {
                    lines.push([parsed.bank_name, parsed.account_number].filter(Boolean).join(': '));
                }
                if (parsed.account_name) {
                    lines.push(`a.n. ${parsed.account_name}`);
                }
                return lines.join('\n');
            }
        } catch {
            // Fall back to cleaned text when not valid JSON.
        }
    }

    return cleaned;
}

/**
 * Extract the primary bank account number (8+ digits) for one-click copy.
 */
export function extractAccountNumber(text) {
    if (!text) return '';
    const match = text.match(/\b\d[\d\s-]{6,20}\d\b/);
    return match ? match[0].replace(/[\s-]/g, '') : '';
}
