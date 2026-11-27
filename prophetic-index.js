const path = require('path').posix;
const mammoth = require('mammoth');

const SOURCES = [
    { id: 'prayers', label: 'Come Pray With Me', bucket: 'desert-heartdwellers', prefix: 'come-pray-with-me/' },
    { id: 'shorts', label: 'Shorts', bucket: 'desert-heartdwellers', prefix: 'Shorts/' },
    { id: 'videos', label: 'YT Videos', bucket: 'desert-heartdwellers', prefix: 'YT-videos/' },
    { id: 'heartdweller-videos', label: 'Heartdweller Videos', bucket: 'heartdweller-videos', prefix: '', recursive: true }
];

function validDate(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
    const date = new Date(`${value}T00:00:00Z`);
    return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value ? value : null;
}

function validMonth(value) {
    return typeof value === 'string' && /^(?!0000)\d{4}-(0[1-9]|1[0-2])$/.test(value) ? value : null;
}

function filenameDate(key) {
    const match = /(?:^|\s)(\d{2})-(\d{2})-(\d{4}|\d{2})\.(?:txt|docx)$/i.exec(key);
    if (!match) return null;
    return validDate(`${match[3].length === 2 ? '20' : ''}${match[3]}-${match[1]}-${match[2]}`);
}

function identity(bucket, key) { return JSON.stringify([bucket, key]); }
function stem(key) { return key.replace(/\.[^.\/]+$/, ''); }
function normalizedStem(key) {
    return path.basename(stem(key)).replace(/\s+edited$/i, '').replace(/[^\p{L}\p{N}]+/gu, '').toLowerCase();
}

function allowedKey(sources, bucket, key, extensions = ['txt', 'docx']) {
    if (typeof key !== 'string' || !key || /[\x00-\x1f\x7f\\]/.test(key)
        || key.split('/').some(part => !part || part === '.' || part === '..')) return false;
    if (!extensions.includes(path.extname(key).slice(1).toLowerCase())) return false;
    return sources.some(source => source.bucket === bucket && key.startsWith(source.prefix)
        && (source.recursive || !key.slice(source.prefix.length).includes('/')));
}

async function concurrent(items, worker) {
    let next = 0;
    await Promise.all(Array.from({ length: Math.min(1, items.length) }, async () => {
        while (next < items.length) await worker(items[next++]);
    }));
}

function compareMatches(sort) {
    return (left, right) => {
        if (sort === 'hits' && (right.hits || 0) !== (left.hits || 0)) return (right.hits || 0) - (left.hits || 0);
        const leftDate = left.recordedDate || (left.recordedMonth ? `${left.recordedMonth}-01` : null);
        const rightDate = right.recordedDate || (right.recordedMonth ? `${right.recordedMonth}-01` : null);
        if (sort !== 'title' && leftDate !== rightDate) {
            if (!leftDate) return 1;
            if (!rightDate) return -1;
            return leftDate.localeCompare(rightDate) * (sort === 'oldest' ? 1 : -1);
        }
        return left.title.localeCompare(right.title) || left.bucket.localeCompare(right.bucket) || left.key.localeCompare(right.key);
    };
}

function createIndex({ s3, sources, now = Date.now, extractDocx = buffer => mammoth.extractRawText({ buffer }) }) {
    let documents = new Map();
    let objectCache = new Map();
    let warnings = [];
    let refreshedAt = null;
    let refreshing;
    let pendingDocuments = new Map();
    const observers = new Set();

    function publish(entry) {
        pendingDocuments.set(identity(entry.bucket, entry.key), entry);
        for (const observer of observers) observer(entry);
    }

    async function visit(observer, signal) {
        signal?.throwIfAborted();
        if (!refreshing && refreshedAt !== null && now() - refreshedAt < 300000) {
            let visited = 0;
            for (const entry of documents.values()) {
                signal?.throwIfAborted();
                observer(entry);
                if (++visited % 20 === 0) await new Promise(resolve => setImmediate(resolve));
            }
            return;
        }
        observers.add(observer);
        let onAbort;
        try {
            for (const entry of pendingDocuments.values()) observer(entry);
            const cancelled = new Promise((resolve, reject) => {
                onAbort = () => reject(signal.reason);
                signal?.addEventListener('abort', onAbort, { once: true });
            });
            await Promise.race([refresh(), cancelled]);
        } finally {
            observers.delete(observer);
            signal?.removeEventListener('abort', onAbort);
        }
    }

    async function refresh() {
        if (refreshing) return refreshing;
        if (refreshedAt !== null && now() - refreshedAt < 300000) return;
        pendingDocuments = new Map();
        refreshing = (async () => {
            const next = new Map();
            const nextCache = new Map();
            const nextWarnings = [];
            let successfulSources = 0;
            for (const source of sources) {
                const inventory = new Map();
                try {
                    let continuation;
                    const tokens = new Set();
                    do {
                        const page = await s3.listObjectsV2({ Bucket: source.bucket, Prefix: source.prefix,
                            ...(!source.recursive ? { Delimiter: '/' } : {}),
                            ...(continuation ? { ContinuationToken: continuation } : {}) }).promise();
                        for (const object of page.Contents || []) {
                            if (object.Size > 0 && allowedKey([source], source.bucket, object.Key, ['txt', 'docx', 'mp3', 'mp4', 'json'])) {
                                inventory.set(object.Key, object);
                            }
                        }
                        continuation = page.IsTruncated ? page.NextContinuationToken : undefined;
                        if (page.IsTruncated && (!continuation || tokens.has(continuation))) throw new Error('Incomplete inventory');
                        tokens.add(continuation);
                    } while (continuation);
                    successfulSources++;
                } catch {
                    nextWarnings.push(`Source unavailable: ${source.bucket}/${source.prefix}. Previously indexed results may be stale.`);
                    for (const [id, entry] of documents) {
                        if (allowedKey([source], entry.bucket, entry.key)) {
                            next.set(id, entry);
                            publish(entry);
                        }
                    }
                    for (const [id, cached] of objectCache) {
                        if (cached.bucket === source.bucket && cached.key.startsWith(source.prefix)) nextCache.set(id, cached);
                    }
                    continue;
                }

                async function read(key, metadataOnly = false) {
                    const object = inventory.get(key);
                    if (!object) return null;
                    const id = identity(source.bucket, key);
                    const signature = `${object.ETag}:${object.Size}:${object.LastModified || ''}`;
                    const cached = objectCache.get(id);
                    if (cached && cached.signature === signature && (metadataOnly || cached.text !== undefined || cached.json !== undefined)) {
                        nextCache.set(id, cached);
                        return cached;
                    }
                    const result = await (metadataOnly
                        ? s3.headObject({ Bucket: source.bucket, Key: key })
                        : s3.getObject({ Bucket: source.bucket, Key: key })).promise();
                    const entry = { bucket: source.bucket, key, signature, metadata: result.Metadata || {} };
                    if (!metadataOnly) {
                        if (!result.Body || !result.Body.length) throw new Error('Document is empty');
                        if (/\.json$/i.test(key)) entry.json = JSON.parse(result.Body.toString('utf8'));
                        else entry.text = /\.docx$/i.test(key) ? (await extractDocx(result.Body)).value : result.Body.toString('utf8');
                    }
                    nextCache.set(id, entry);
                    return entry;
                }

                const groups = new Map();
                const mediaByDirectory = new Map();
                for (const key of inventory.keys()) {
                    const extension = path.extname(key).toLowerCase();
                    if (extension === '.txt' || extension === '.docx') {
                        const group = groups.get(stem(key)) || {};
                        group[extension.slice(1)] = key;
                        groups.set(stem(key), group);
                    } else if (extension === '.mp3' || extension === '.mp4') {
                        const directory = path.dirname(key);
                        if (!mediaByDirectory.has(directory)) mediaByDirectory.set(directory, []);
                        mediaByDirectory.get(directory).push(key);
                    }
                }
                await concurrent([...groups.entries()], async ([base, group]) => {
                    try {
                        let document;
                        let key;
                        for (const candidate of [group.txt, group.docx].filter(Boolean)) {
                            try {
                                const result = await read(candidate);
                                if (typeof result.text === 'string' && result.text.trim()) { document = result; key = candidate; break; }
                            } catch {
                                nextWarnings.push(`Could not read ${source.bucket}/${candidate}.`);
                            }
                        }
                        if (!document) {
                            nextWarnings.push(`No readable transcript: ${source.bucket}/${base}.`);
                            return;
                        }
                        const media = mediaByDirectory.get(path.dirname(key)) || [];
                        let mediaKey = null;
                        for (const extension of ['.mp4', '.mp3']) {
                            const exact = media.filter(candidate => path.extname(candidate).toLowerCase() === extension && stem(candidate) === base);
                            const fallback = media.filter(candidate => path.extname(candidate).toLowerCase() === extension && normalizedStem(candidate) === normalizedStem(key));
                            const candidates = exact.length ? exact : fallback;
                            if (candidates.length === 1) { mediaKey = candidates[0]; break; }
                        }
                        let recordedDate = validDate(document.metadata['recorded-date']);
                        let recordedMonth = recordedDate ? null : validMonth(document.metadata['recorded-month']);
                        let youtubeMetadata = document.metadata;
                        for (const related of [key === group.txt ? group.docx : group.txt, mediaKey].filter(Boolean)) {
                            if (recordedDate || recordedMonth) break;
                            try {
                                if (typeof s3.headObject !== 'function') continue;
                                const info = await read(related, true);
                                recordedDate = validDate(info.metadata['recorded-date']);
                                recordedMonth = recordedDate ? null : validMonth(info.metadata['recorded-month']);
                                if (!youtubeMetadata['youtube-video-id']) youtubeMetadata = info.metadata;
                            } catch { nextWarnings.push(`Could not read date metadata: ${source.bucket}/${related}.`); }
                        }
                        const jsonKey = base + '.json';
                        if (!recordedDate && !recordedMonth && inventory.has(jsonKey)) {
                            try {
                                const details = await read(jsonKey);
                                recordedDate = validDate(details.json.recordedDate) || validDate(details.json.date);
                                recordedMonth = recordedDate ? null : validMonth(details.json.recordedMonth);
                            }
                            catch { nextWarnings.push(`Could not read recording date: ${source.bucket}/${jsonKey}.`); }
                        }
                        if (!recordedDate && !recordedMonth) recordedDate = filenameDate(key);
                        const entry = { bucket: source.bucket, key, text: document.text, title: path.basename(base),
                            recordedDate, recordedMonth, metadata: youtubeMetadata, docxKey: group.docx || null,
                            mediaKey, mediaType: mediaKey ? (/\.mp4$/i.test(mediaKey) ? 'video' : 'audio') : null };
                        next.set(identity(source.bucket, key), entry);
                        publish(entry);
                        await new Promise(resolve => setImmediate(resolve));
                    } catch { nextWarnings.push(`Could not index ${source.bucket}/${base}.`); }
                });
            }
            if (!successfulSources && !next.size) throw new Error('No sources available');
            documents = next;
            objectCache = nextCache;
            warnings = [...new Set(nextWarnings)];
            refreshedAt = now();
        })().finally(() => { refreshing = undefined; pendingDocuments = new Map(); });
        return refreshing;
    }
    return { refresh, visit, get documents() { return documents; }, get warnings() { return warnings; } };
}

module.exports = { SOURCES, validDate, validMonth, filenameDate, identity, allowedKey, compareMatches, createIndex };