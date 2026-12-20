const MAX_MESSAGE_LENGTH = 4096;
const MAX_MESSAGE_TOTAL_LENGTH = MAX_MESSAGE_LENGTH * 4;

export function getMaxMessageLength() {
    return MAX_MESSAGE_LENGTH;
}

export function getMaxMessageTotalLength() {
    return MAX_MESSAGE_TOTAL_LENGTH;
}

export function trimMessageText(text) {
    return String(text ?? '').replace(/^[\s\u200b\ufeff\u00a0\u200c\u200d]+|[\s\u200b\ufeff\u00a0\u200c\u200d]+$/g, '');
}

export function countMessageChars(text) {
    return Array.from(String(text ?? '')).length;
}

export function isMessageTooLong(text, maxLength = null) {
    const limit = Number(maxLength);
    const effectiveLimit = Number.isFinite(limit) && limit > 0 ? Math.floor(limit) : MAX_MESSAGE_LENGTH;
    return countMessageChars(trimMessageText(text)) > effectiveLimit;
}

export function truncateMessageChars(text, maxLength) {
    const chars = Array.from(String(text ?? ''));
    const limit = Number(maxLength);
    if (!Number.isFinite(limit) || limit < 0 || chars.length <= limit) {
        return chars.join('');
    }
    return chars.slice(0, Math.floor(limit)).join('');
}

export function splitMessageText(text, limit) {
    const source = String(text ?? '');
    const parsedLimit = Number(limit);
    const max = Number.isFinite(parsedLimit) && parsedLimit > 0 ? Math.floor(parsedLimit) : MAX_MESSAGE_LENGTH;
    const chars = Array.from(source);
    if (chars.length <= max) {
        return source ? [source] : [];
    }

    const chunks = [];
    let start = 0;
    while (start < chars.length) {
        let end = Math.min(start + max, chars.length);
        if (end < chars.length) {
            const minBoundary = start + Math.max(1, Math.floor(max * 0.6));
            for (let i = end - 1; i >= minBoundary; i--) {
                const ch = chars[i];
                if (ch === '\n' || ch === '\r' || ch === ' ' || ch === '\t') {
                    end = i + 1;
                    break;
                }
            }
        }
        chunks.push(chars.slice(start, end).join(''));
        start = end;
    }

    return chunks;
}