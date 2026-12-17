const PREVIEW_MIMES = [
    'application/pdf',
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/gif',
];

const PREVIEW_EXT = /\.(pdf|jpe?g|png|webp|gif)$/i;

export function isPreviewableDocument(doc) {
    const mime = String(doc?.file_type || '').toLowerCase();
    const name = String(doc?.file_name || doc?.original_name || doc?.filename || '');
    return PREVIEW_MIMES.includes(mime) || PREVIEW_EXT.test(name);
}

/**
 * Fetch a private case document with Sanctum auth and open inline or download it.
 */
export async function openCaseDocument(api, url, doc, { preview = false } = {}) {
    const fileName = doc?.file_name || doc?.original_name || doc?.filename || 'dokumen';
    const response = await api.get(url, {
        params: preview ? { inline: 1 } : {},
        responseType: 'blob',
    });

    const contentType = response.headers?.['content-type'] || doc?.file_type || 'application/octet-stream';
    const blob = new Blob([response.data], { type: contentType });
    const objectUrl = URL.createObjectURL(blob);

    if (preview) {
        const win = window.open(objectUrl, '_blank', 'noopener,noreferrer');
        if (win) {
            setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
            return;
        }
        // Fallback to download if popup blocker blocked the new tab.
    }

    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(objectUrl), 10_000);
}
