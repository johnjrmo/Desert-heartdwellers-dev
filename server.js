const express = require('express');
const cors = require('cors');
const AWS = require('aws-sdk');
const http = require('http');
const path = require('path');
const fs = require('fs');
const mammoth = require('mammoth');
require('dotenv').config();

const app = express();
const PORT = process.env.PORT || 3000;

// Create logs directory if it doesn't exist
const logsDir = path.join(__dirname, 'logs');
if (!fs.existsSync(logsDir)) {
    fs.mkdirSync(logsDir, { recursive: true });
}

// Log file path
const logFilePath = path.join(logsDir, 'server.log');

// Simple logger utility with file output
const logger = {
    _writeLog: (level, emoji, msg, data = '') => {
        const timestamp = new Date().toISOString();
        const logMessage = `[${timestamp}] ${emoji} ${msg} ${data}`;
        
        // Write to console
        console.log(logMessage);
        
        // Write to file
        fs.appendFileSync(logFilePath, logMessage + '\n', { encoding: 'utf-8' });
    },
    info: (msg, data = '') => logger._writeLog('INFO', 'ℹ️ ', msg, data),
    success: (msg, data = '') => logger._writeLog('SUCCESS', '✓', msg, data),
    warn: (msg, data = '') => logger._writeLog('WARN', '⚠️ ', msg, data),
    error: (msg, data = '') => logger._writeLog('ERROR', '❌', msg, data),
    debug: (msg, data = '') => logger._writeLog('DEBUG', '🔍', msg, data)
};

logger.info('Starting Shorts Search Server...');

// Middleware
app.use(cors());
app.use(express.json());

const RHEMA_UPSTREAM_HOST = 'search.stillsmallvoicetriage.org';
const RHEMA_RESIZE_SCRIPT = `<script>
(function () {
    function reportHeight() {
        parent.postMessage({ type: 'rhema-frame-resize', height: Math.ceil(document.documentElement.scrollHeight) }, location.origin);
    }
    window.addEventListener('load', reportHeight);
    window.addEventListener('resize', reportHeight);
    if (window.ResizeObserver) new ResizeObserver(reportHeight).observe(document.documentElement);
    reportHeight();
})();
</script>`;

app.get('/api/rhema/*', (req, res, next) => {
    if (req.path === '/api/rhema/random-youtube' || req.path === '/api/rhema/random-short'
        || req.path === '/api/rhema/random-promise') {
        return next();
    }

    const upstreamPath = req.originalUrl.slice('/api/rhema'.length);
    let decodedPath;

    try {
        decodedPath = decodeURIComponent(upstreamPath.split('?')[0]);
    } catch {
        return res.sendStatus(400);
    }

    if (!upstreamPath.startsWith('/') || upstreamPath.startsWith('//') || decodedPath.split('/').includes('..')) {
        return res.sendStatus(400);
    }

    const upstreamRequest = http.get({
        hostname: RHEMA_UPSTREAM_HOST,
        path: upstreamPath,
        headers: { 'User-Agent': req.get('user-agent') || 'DesertHeartdwellersRhemaProxy/1.0' }
    }, upstreamResponse => {
        const contentType = upstreamResponse.headers['content-type'] || 'application/octet-stream';
        const canResize = contentType.startsWith('text/html') || contentType.startsWith('image/');
        if (!canResize) {
            res.status(upstreamResponse.statusCode || 502);
            res.setHeader('Content-Type', contentType);
            res.setHeader('Cache-Control', 'no-store');
            return upstreamResponse.pipe(res);
        }

        const chunks = [];
        upstreamResponse.on('data', chunk => chunks.push(chunk));
        upstreamResponse.on('end', () => {
            const body = Buffer.concat(chunks);
            let responseBody;
            if (contentType.startsWith('image/')) {
                const mimeType = contentType.split(';')[0];
                responseBody = `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>html,body{margin:0;min-height:0}img{display:block;width:auto;height:auto;max-width:100%;margin:auto}</style></head><body><img src="data:${mimeType};base64,${body.toString('base64')}" alt="Random Rhema">${RHEMA_RESIZE_SCRIPT}</body></html>`;
            } else {
                const html = body.toString('utf8');
                responseBody = /<\/body\s*>/i.test(html)
                    ? html.replace(/<\/body\s*>/i, `${RHEMA_RESIZE_SCRIPT}</body>`)
                    : `${html}${RHEMA_RESIZE_SCRIPT}`;
            }

            res.status(upstreamResponse.statusCode || 502)
                .type('html')
                .set('Cache-Control', 'no-store')
                .send(responseBody);
        });
    });

    upstreamRequest.setTimeout(20000, () => upstreamRequest.destroy(new Error('Rhema upstream timed out')));
    upstreamRequest.on('error', error => {
        logger.warn('Rhema upstream request failed', error.message);
        if (!res.headersSent) {
            res.status(502).type('text/plain').send('Rhema service unavailable');
        } else {
            res.destroy(error);
        }
    });
});

app.get('/index.html', (req, res) => res.sendFile(path.join(__dirname, 'index.html')));
app.get('/library.html', (req, res) => res.sendFile(path.join(__dirname, 'library.html')));

const S3_REQUEST_TIMEOUT_MS = 15000;
const INDEX_REFRESH_INTERVAL_MS = Number(process.env.INDEX_REFRESH_INTERVAL_MS || 300000);
const INDEX_FETCH_CONCURRENCY = Number(process.env.INDEX_FETCH_CONCURRENCY || 4);
const INDEX_PATH = process.env.SEARCH_INDEX_PATH || path.join(__dirname, 'data', 'search-index.json');

// Configure AWS
const s3 = new AWS.S3({
    region: process.env.AWS_REGION || 'us-east-1',
    credentials: new AWS.SharedIniFileCredentials({ profile: process.env.AWS_PROFILE || 'dropbox-sync' }),
    httpOptions: {
        connectTimeout: S3_REQUEST_TIMEOUT_MS,
        timeout: S3_REQUEST_TIMEOUT_MS
    }
});

const BUCKET = 'desert-heartdwellers';
const { createPrayerRouter } = require('./prayer-search');
const { SOURCES: propheticSources } = require('./prophetic-index');
app.use('/api/prayer', createPrayerRouter({ s3, token: process.env.PRAYER_SEARCH_TOKEN, bucket: BUCKET, sources: propheticSources }));
const MEDIA_LIBRARY_PREFIXES = {
    shorts: 'Shorts/',
    videos: 'YT-videos/'
};
const MEDIA_LIBRARY_CACHE_MS = 5 * 60 * 1000;
const mediaLibraryCache = new Map();
const videoFilesByDirectory = new Map();
const searchableTextByKey = new Map();
// Title/topic/date from the JSON file beside each MP4, keyed by the MP4's S3 key.
const videoMetadataByKey = new Map();
let indexRefreshedAt = 0;
let indexRefreshInFlight = null;
// Each library is one flat folder holding its MP4, DOCX, and JSON files side by side.
const LIBRARY_PREFIXES = ['Shorts/', 'YT-videos/'];
const SEARCH_PREFIXES = LIBRARY_PREFIXES;
const VIDEO_SEARCH_PREFIXES = LIBRARY_PREFIXES;
const RHEMA_VIDEO_PREFIXES = ['YT-videos/'];
const RHEMA_SHORT_PREFIXES = ['Shorts/'];
const PROMISE_CATALOG_PATH = process.env.BIBLE_PROMISES_PATH || path.join(__dirname, 'data', 'bible_promises.json');
const { selectRandomPromise } = require('./promise-randomizer');
let promiseCatalog;
try {
    promiseCatalog = JSON.parse(fs.readFileSync(PROMISE_CATALOG_PATH, 'utf8'));
    if (promiseCatalog.schemaVersion !== 1 || !Array.isArray(promiseCatalog.sections) || promiseCatalog.sections.length === 0) {
        throw new Error('Unsupported or empty catalog');
    }
} catch (error) {
    logger.warn('Bible Promise catalog unavailable', error.message);
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    })[character]);
}

async function sendRandomS3Video(res, prefixes, emptyMessage) {
    try {
        const groups = await Promise.all(prefixes.map(prefix => listObjects(prefix, '.mp4')));
        const videos = groups.flat();
        if (videos.length === 0) return res.status(404).type('text/plain').send(emptyMessage);

        const video = videos[Math.floor(Math.random() * videos.length)];
        const title = path.basename(video.Key, path.extname(video.Key));
        const videoUrl = s3.getSignedUrl('getObject', {
            Bucket: BUCKET,
            Key: video.Key,
            Expires: 3600,
            ResponseContentType: 'video/mp4'
        });
        const escapedUrl = escapeHtml(videoUrl);

        res.type('html').send(`<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${escapeHtml(title)}</title>
<style>body{margin:0;padding:16px;font:16px system-ui,sans-serif;color:#252525;background:#fff}h1{font-size:1rem;line-height:1.4;margin:0 0 12px}video{display:block;width:100%;max-height:70vh;background:#111}</style>
</head>
<body>
<h1>${escapeHtml(title)}</h1>
<video controls playsinline preload="metadata"><source src="${escapedUrl}" type="video/mp4">Your browser does not support HTML video.</video>
${RHEMA_RESIZE_SCRIPT}
</body>
</html>`);
    } catch (error) {
        logger.warn('Could not load random Rhema video', error.message);
        res.status(502).type('text/plain').send('Could not load a random video right now. Please try again.');
    }
}

app.get('/api/rhema/random-youtube', (req, res) => {
    sendRandomS3Video(res, RHEMA_VIDEO_PREFIXES, 'No YT-videos are available yet.');
});

app.get('/api/rhema/random-short', (req, res) => {
    sendRandomS3Video(res, RHEMA_SHORT_PREFIXES, 'No Rhema Shorts are available yet.');
});

app.get('/api/rhema/random-promise', (req, res) => {
    if (!promiseCatalog) return res.status(503).type('text/plain').send('Bible Promises are temporarily unavailable.');
    const selected = selectRandomPromise(promiseCatalog.sections);
    if (!selected) return res.status(503).type('text/plain').send('No Bible Promise verses are available.');
    const { section, verse } = selected;
    const verseHtml = `<blockquote>${verse.subheading ? `<h2>${escapeHtml(verse.subheading)}</h2>` : ''}<p>${escapeHtml(verse.text)}</p><cite>${escapeHtml(verse.reference)}</cite></blockquote>`;
    const source = section.source || promiseCatalog.source;
    const permission = source?.reproductionNotice || '';
    res.set('Cache-Control', 'no-store').type('html').send(`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>body{margin:0;padding:16px;color:#24302d;background:#fff;font:16px/1.6 Georgia,serif}h1{margin:0 0 16px;color:#075d59;font:700 1.3rem/1.3 system-ui,sans-serif}blockquote{margin:0;padding:14px 0;border-top:1px solid #dce2df}blockquote h2{margin:0 0 8px;font:600 1rem system-ui,sans-serif}blockquote p{margin:0;white-space:normal}cite{display:block;margin-top:8px;color:#687475;font:italic .9rem system-ui,sans-serif}.source{margin-top:18px;padding-top:10px;border-top:1px solid #dce2df;color:#687475;font: .72rem/1.45 system-ui,sans-serif}</style></head>
<body><main><h1>${escapeHtml(section.title)}</h1>${verseHtml}<p class="source">Source: ${escapeHtml(source?.title || 'The Book of Bible Promises')} · ${escapeHtml(source?.website || '')}<br>${escapeHtml(permission)}</p></main>${RHEMA_RESIZE_SCRIPT}</body></html>`);
});

function loadSearchIndex() {
    try {
        const data = JSON.parse(fs.readFileSync(INDEX_PATH, 'utf8'));
        if (data.version !== 1 || !data.documents || typeof data.documents !== 'object') return;
        for (const [key, entry] of Object.entries(data.documents)) {
            if (entry && typeof entry.content === 'string') searchableTextByKey.set(key, entry);
        }
        for (const [key, entry] of Object.entries(data.metadata || {})) {
            if (entry && typeof entry.signature === 'string') videoMetadataByKey.set(key, entry);
        }
        logger.info(`Loaded ${searchableTextByKey.size} cached transcript texts from disk`);
    } catch (error) {
        if (error.code !== 'ENOENT') logger.warn('Could not load search index', error.message);
    }
}

function saveSearchIndex() {
    const directory = path.dirname(INDEX_PATH);
    fs.mkdirSync(directory, { recursive: true });
    const temporaryPath = `${INDEX_PATH}.tmp`;
    const documents = Object.fromEntries(searchableTextByKey);
    const metadata = Object.fromEntries(videoMetadataByKey);
    fs.writeFileSync(temporaryPath, JSON.stringify({ version: 1, documents, metadata }));
    fs.renameSync(temporaryPath, INDEX_PATH);
}

async function withConcurrency(items, limit, worker) {
    let next = 0;
    const workers = Array.from({ length: Math.min(limit, items.length) }, async () => {
        while (next < items.length) {
            const index = next++;
            await worker(items[index]);
        }
    });
    await Promise.all(workers);
}

async function listObjects(prefix, suffix) {
    const objects = [];
    let continuationToken;
    do {
        // Delimiter keeps the listing to files directly inside the folder, ignoring any old per-year subfolders.
        const params = { Bucket: BUCKET, Prefix: prefix, Delimiter: '/' };
        if (continuationToken) params.ContinuationToken = continuationToken;
        const data = await s3.listObjectsV2(params).promise();
        for (const object of data.Contents || []) {
            if (object.Size > 0 && object.Key.toLowerCase().endsWith(suffix)) objects.push(object);
        }
        continuationToken = data.NextContinuationToken;
    } while (continuationToken);
    return objects;
}

// Reads only the small JSON detail files for one library, reusing any already cached by signature.
async function refreshMetadataForPrefix(prefix) {
    const objects = await listObjects(prefix, '.json');
    const stale = [];
    for (const object of objects) {
        const mp4Key = object.Key.replace(/\.json$/i, '.mp4');
        const cached = videoMetadataByKey.get(mp4Key);
        if (!cached || cached.signature !== metadataSignature(object)) stale.push([mp4Key, object]);
    }
    await withConcurrency(stale, INDEX_FETCH_CONCURRENCY, async ([mp4Key, object]) => {
        try {
            videoMetadataByKey.set(mp4Key, await indexMetadata(object));
        } catch (error) {
            logger.warn(`Could not read video details ${object.Key}`, error.message);
        }
    });
}

// The date recorded in the video's JSON file (yyyy-MM-dd), or '' when it has none.
function libraryDate(mp4Key) {
    const date = videoMetadataByKey.get(mp4Key)?.date || '';
    return /^\d{4}-\d{2}-\d{2}$/.test(date) ? date : '';
}

// Undated videos always sort last, whichever direction is chosen.
function sortLibrary(objects, order) {
    const direction = order === 'asc' ? 1 : -1;
    return [...objects].sort((left, right) => {
        const leftDate = libraryDate(left.Key);
        const rightDate = libraryDate(right.Key);
        if (leftDate !== rightDate) {
            if (!leftDate) return 1;
            if (!rightDate) return -1;
            return leftDate < rightDate ? -direction : direction;
        }
        return left.Key.localeCompare(right.Key, undefined, { sensitivity: 'base' });
    });
}

async function getMediaLibraryObjects(type) {
    const cached = mediaLibraryCache.get(type);
    if (cached && Date.now() - cached.refreshedAt < MEDIA_LIBRARY_CACHE_MS) return cached.objects;

    const prefix = MEDIA_LIBRARY_PREFIXES[type];
    const [objects] = await Promise.all([listObjects(prefix, '.mp4'), refreshMetadataForPrefix(prefix)]);
    mediaLibraryCache.set(type, { objects, refreshedAt: Date.now() });
    return objects;
}

app.get('/api/library', async (req, res) => {
    const { type } = req.query;
    if (!Object.hasOwn(MEDIA_LIBRARY_PREFIXES, type)) {
        return res.status(400).json({ error: 'Choose either shorts or videos.' });
    }

    const page = Number.parseInt(req.query.page, 10) || 1;
    const requestedPageSize = Number.parseInt(req.query.pageSize, 10) || 12;
    const pageSize = Math.min(24, Math.max(1, requestedPageSize));
    if (page < 1) return res.status(400).json({ error: 'Page must be at least 1.' });

    try {
        const objects = sortLibrary(await getMediaLibraryObjects(type), req.query.order === 'asc' ? 'asc' : 'desc');
        const start = (page - 1) * pageSize;
        const items = objects.slice(start, start + pageSize).map(object => ({
            title: path.basename(object.Key, path.extname(object.Key)).replace(/[_-]+/g, ' ').trim(),
            date: libraryDate(object.Key) || null,
            topic: videoMetadataByKey.get(object.Key)?.topic || '',
            lastModified: object.LastModified ? object.LastModified.toISOString() : null,
            url: s3.getSignedUrl('getObject', {
                Bucket: BUCKET,
                Key: object.Key,
                Expires: 3600,
                ResponseContentType: 'video/mp4',
                ResponseContentDisposition: 'inline'
            })
        }));

        res.set('Cache-Control', 'no-store').json({
            type,
            page,
            pageSize,
            total: objects.length,
            hasMore: start + items.length < objects.length,
            items
        });
    } catch (error) {
        logger.warn(`Could not load ${type} media library`, error.message);
        res.status(502).json({ error: 'The video library is temporarily unavailable.' });
    }
});

function normalizeTitle(name) {
    return name.replace(/\s+EDITED$/i, '').replace(/[^a-z0-9]+/gi, '').toLowerCase();
}

// DOCX keys per folder, cached like the media library, so topic results can link a transcript.
const docxKeysCache = { refreshedAt: 0, byDirectory: new Map() };

async function getDocxKeysByDirectory() {
    if (Date.now() - docxKeysCache.refreshedAt < MEDIA_LIBRARY_CACHE_MS) return docxKeysCache.byDirectory;
    const byDirectory = new Map();
    await Promise.all(LIBRARY_PREFIXES.map(async prefix => {
        byDirectory.set(prefix, (await listObjects(prefix, '.docx')).map(object => object.Key));
    }));
    docxKeysCache.byDirectory = byDirectory;
    docxKeysCache.refreshedAt = Date.now();
    return byDirectory;
}

function findDocxForVideo(mp4Key, byDirectory) {
    const directory = mp4Key.replace(/[^/]+$/, '');
    const target = normalizeTitle(path.basename(mp4Key, path.extname(mp4Key)));
    return (byDirectory.get(directory) || []).find(key => normalizeTitle(path.basename(key, path.extname(key))) === target) || null;
}

async function getLibraryVideos() {
    const [shorts, videos] = await Promise.all([getMediaLibraryObjects('shorts'), getMediaLibraryObjects('videos')]);
    return [...shorts, ...videos];
}

// Topics that appear in the videos' JSON details, with how many videos use each.
app.get('/api/topics', async (req, res) => {
    try {
        const counts = new Map();
        for (const object of await getLibraryVideos()) {
            const topic = videoMetadataByKey.get(object.Key)?.topic;
            if (!topic) continue;
            const entry = counts.get(topic.toLowerCase()) || { topic, count: 0 };
            entry.count += 1;
            counts.set(topic.toLowerCase(), entry);
        }
        const topics = [...counts.values()].sort((left, right) => left.topic.localeCompare(right.topic, undefined, { sensitivity: 'base' }));
        res.set('Cache-Control', 'no-store').json({ topics });
    } catch (error) {
        logger.warn('Could not load topics', error.message);
        res.status(502).json({ error: 'Topics are temporarily unavailable.' });
    }
});

// Every Short and video filed under one topic, newest first unless order=asc.
app.get('/api/topic-videos', async (req, res) => {
    const topic = String(req.query.topic || '').trim().toLowerCase();
    if (!topic) return res.status(400).json({ error: 'Choose a topic.' });

    try {
        const matching = (await getLibraryVideos()).filter(object => (videoMetadataByKey.get(object.Key)?.topic || '').toLowerCase() === topic);
        const byDirectory = await getDocxKeysByDirectory();
        const results = sortLibrary(matching, req.query.order === 'asc' ? 'asc' : 'desc').map(object => {
            const details = videoMetadataByKey.get(object.Key);
            const docxKey = findDocxForVideo(object.Key, byDirectory);
            return {
                title: path.basename(object.Key, path.extname(object.Key)),
                key: object.Key,
                metadata: { title: details.title, topic: details.topic, date: details.date, description: details.description || '' },
                textFileUrl: docxKey ? getPresignedUrl(docxKey) : null,
                mp4Url: getPresignedUrl(object.Key)
            };
        });
        res.set('Cache-Control', 'no-store').json({ topic: results[0]?.metadata.topic || req.query.topic, total: results.length, results });
    } catch (error) {
        logger.warn('Could not load topic videos', error.message);
        res.status(502).json({ error: 'Topic videos are temporarily unavailable.' });
    }
});

function metadataSignature(object) {
    return `${object.ETag || ''}:${object.Size}:${object.LastModified ? object.LastModified.toISOString() : ''}`;
}

function cleanMetadataText(value) {
    return typeof value === 'string' ? value.trim().slice(0, 200) : '';
}

async function indexMetadata(object) {
    const data = await s3.getObject({ Bucket: BUCKET, Key: object.Key }).promise();
    const parsed = JSON.parse(data.Body.toString('utf8'));
    return {
        signature: metadataSignature(object),
        title: cleanMetadataText(parsed.title),
        topic: cleanMetadataText(parsed.topic),
        date: cleanMetadataText(parsed.date),
        description: typeof parsed.description === 'string' ? parsed.description.trim().slice(0, 600) : ''
    };
}

// The text a search term can match: title, topic, the ISO date, and the date spelled out (e.g. "October 17, 2026").
function metadataSearchText(metadata) {
    const parsed = /^\d{4}-\d{2}-\d{2}$/.test(metadata.date) ? new Date(`${metadata.date}T00:00:00Z`) : null;
    const spelledOut = parsed && !Number.isNaN(parsed.getTime())
        ? parsed.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' })
        : '';
    return [metadata.title, metadata.topic, metadata.date, spelledOut, metadata.description].filter(Boolean).join(' \n ').toLowerCase();
}

async function indexDocument(object) {
    const data = await s3.getObject({ Bucket: BUCKET, Key: object.Key }).promise();
    const result = await mammoth.extractRawText({ buffer: data.Body });
    return {
        signature: metadataSignature(object),
        content: result.value,
        lowerContent: result.value.toLowerCase()
    };
}

async function refreshSearchIndex() {
    if (indexRefreshInFlight) return indexRefreshInFlight;
    if (Date.now() - indexRefreshedAt < INDEX_REFRESH_INTERVAL_MS) return;

    indexRefreshInFlight = (async () => {
        const refreshStartedAt = Date.now();
        const listStartedAt = Date.now();
        const prefixWork = [
            ...SEARCH_PREFIXES.map(prefix => ({ prefix, suffix: '.docx', type: 'document' })),
            ...VIDEO_SEARCH_PREFIXES.map(prefix => ({ prefix, suffix: '.mp4', type: 'video' })),
            ...VIDEO_SEARCH_PREFIXES.map(prefix => ({ prefix, suffix: '.json', type: 'metadata' }))
        ];
        const listed = new Map();
        const videos = new Map();
        const listedMetadata = new Map();
        await withConcurrency(prefixWork, INDEX_FETCH_CONCURRENCY, async ({ prefix, suffix, type }) => {
            const objects = await listObjects(prefix, suffix);
            if (type === 'document') {
                for (const object of objects) listed.set(object.Key, object);
            } else if (type === 'metadata') {
                for (const object of objects) listedMetadata.set(object.Key.replace(/\.json$/i, '.mp4'), object);
            } else {
                videos.set(prefix, objects);
            }
        });
        const listDuration = Date.now() - listStartedAt;
        logger.info(`S3 inventory refresh: ${listed.size} DOCX, ${Array.from(videos.values()).reduce((count, items) => count + items.length, 0)} MP4 in ${listDuration}ms`);

        const nextIndex = new Map();
        const changed = [];
        for (const [key, object] of listed) {
            const signature = metadataSignature(object);
            const cached = searchableTextByKey.get(key);
            if (cached && cached.signature === signature) nextIndex.set(key, cached);
            else changed.push(object);
        }

        const extractionStartedAt = Date.now();
        const extractionErrors = [];
        await withConcurrency(changed, INDEX_FETCH_CONCURRENCY, async object => {
            try {
                nextIndex.set(object.Key, await indexDocument(object));
            } catch (error) {
                extractionErrors.push({ key: object.Key, error });
                const prior = searchableTextByKey.get(object.Key);
                if (prior) nextIndex.set(object.Key, prior);
                logger.warn(`Could not index DOCX ${object.Key}`, error.message);
            }
        });

        const nextMetadata = new Map();
        const changedMetadata = [];
        for (const [mp4Key, object] of listedMetadata) {
            const cached = videoMetadataByKey.get(mp4Key);
            if (cached && cached.signature === metadataSignature(object)) nextMetadata.set(mp4Key, cached);
            else changedMetadata.push([mp4Key, object]);
        }
        await withConcurrency(changedMetadata, INDEX_FETCH_CONCURRENCY, async ([mp4Key, object]) => {
            try {
                nextMetadata.set(mp4Key, await indexMetadata(object));
            } catch (error) {
                const prior = videoMetadataByKey.get(mp4Key);
                if (prior) nextMetadata.set(mp4Key, prior);
                logger.warn(`Could not read video details ${object.Key}`, error.message);
            }
        });

        searchableTextByKey.clear();
        for (const entry of nextIndex) searchableTextByKey.set(...entry);
        videoMetadataByKey.clear();
        for (const entry of nextMetadata) videoMetadataByKey.set(...entry);
        videoFilesByDirectory.clear();
        for (const [prefix, objects] of videos) videoFilesByDirectory.set(prefix, objects);
        saveSearchIndex();
        indexRefreshedAt = Date.now();

        logger.info(`Index refresh timings: S3 listing=${listDuration}ms, DOCX fetch/parse=${Date.now() - extractionStartedAt}ms (${changed.length} changed, ${extractionErrors.length} errors), total=${Date.now() - refreshStartedAt}ms`);
    })().catch(error => {
        logger.error('Search index refresh failed', error.message);
        if (searchableTextByKey.size === 0) throw error;
        logger.warn('Using last persisted search index after refresh failure');
    }).finally(() => {
        indexRefreshInFlight = null;
    });
    return indexRefreshInFlight;
}

loadSearchIndex();

function isKnownMp4(key) {
    const videoFiles = videoFilesByDirectory.get(key.replace(/[^/]+$/, '')) || [];
    return videoFiles.some(object => object.Key === key);
}

/**
 * Find matching MP4 file for a text file
 */
function findMatchingMp4(textFileKey) {
    try {
        const fileName = path.basename(textFileKey, path.extname(textFileKey));
        const directory = textFileKey.replace(/[^/]+$/, '');
        const normalizedTitle = fileName
            .replace(/\s+EDITED$/i, '')
            .replace(/[^a-z0-9]+/gi, '')
            .toLowerCase();

        const videoFiles = videoFilesByDirectory.get(directory) || [];

        for (const obj of videoFiles) {
            const videoTitle = path.basename(obj.Key, path.extname(obj.Key));
            const normalizedVideoTitle = videoTitle.replace(/[^a-z0-9]+/gi, '').toLowerCase();

            if (normalizedVideoTitle === normalizedTitle) {
                return obj.Key;
            }
        }

        return null;
    } catch (error) {
        console.error(`Error finding MP4 for ${textFileKey}:`, error);
        return null;
    }
}

/**
 * Generate presigned URL for S3 object
 */
function getPresignedUrl(key) {
    const params = {
        Bucket: BUCKET,
        Key: key,
        Expires: 3600 // 1 hour
    };

    return s3.getSignedUrl('getObject', params);
}

/**
 * Search endpoint with progress updates via Server-Sent Events
 */
app.post('/api/search', async (req, res) => {
    try {
        const { query } = req.body;

        if (!query || query.trim().length === 0) {
            return res.json({ error: 'Query cannot be empty' });
        }

        // Set SSE headers
        res.setHeader('Content-Type', 'text/event-stream');
        res.setHeader('Cache-Control', 'no-cache');
        res.setHeader('Connection', 'keep-alive');
        res.setHeader('Access-Control-Allow-Origin', '*');

        let clientDisconnected = false;
        res.on('close', () => {
            clientDisconnected = true;
        });

        performSearch(res, query, () => clientDisconnected);

    } catch (error) {
        console.error('Search error:', error);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
});

/**
 * GET endpoint for EventSource (uses query parameter)
 */
app.get('/api/search', async (req, res) => {
    try {
        const { query } = req.query;

        if (!query || query.trim().length === 0) {
            return res.json({ error: 'Query cannot be empty' });
        }

        // Set SSE headers
        res.setHeader('Content-Type', 'text/event-stream');
        res.setHeader('Cache-Control', 'no-cache');
        res.setHeader('Connection', 'keep-alive');
        res.setHeader('Access-Control-Allow-Origin', '*');

        let clientDisconnected = false;
        res.on('close', () => {
            clientDisconnected = true;
        });

        performSearch(res, query, () => clientDisconnected);

    } catch (error) {
        console.error('Search error:', error);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
});

/**
 * Perform the actual search and stream results
 */
async function performSearch(res, query, isClientDisconnected) {
    const searchTerms = query.split(',').map(term => term.trim().toLowerCase()).filter(Boolean);
    const results = [];
    const startTime = Date.now();
    const refreshStartedAt = Date.now();

    logger.info(`🔍 NEW SEARCH: "${query}" (${searchTerms.join(', ')})`);

    try {
        if (searchTerms.length === 0) {
            res.write(`data: ${JSON.stringify({ type: 'error', message: 'Enter one or more search terms separated by commas.' })}\n\n`);
            res.end();
            return;
        }

        // Send initial event
        res.write(`data: ${JSON.stringify({ type: 'started', query })}\n\n`);

        await refreshSearchIndex();
        const refreshDuration = Date.now() - refreshStartedAt;
        const textFiles = Array.from(searchableTextByKey.entries()).sort(([left], [right]) => left.localeCompare(right));
        const searchStartedAt = Date.now();
        logger.info(`📁 Searching ${textFiles.length} indexed DOCX transcripts (inventory/index refresh ${refreshDuration}ms)`);

        res.write(`data: ${JSON.stringify({ type: 'fileCount', count: textFiles.length })}\n\n`);

        // Search through each file
        const docMp4Keys = new Set();
        for (let i = 0; i < textFiles.length; i++) {
            if (isClientDisconnected()) {
                logger.info(`Search cancelled after ${i} of ${textFiles.length} files: "${query}"`);
                return;
            }

            const [fileKey, indexedDocument] = textFiles[i];
            const fileName = path.basename(fileKey);

            try {
                res.write(`data: ${JSON.stringify({ 
                    type: 'progress', 
                    currentFile: fileName,
                    currentPath: fileKey,
                    index: i + 1,
                    total: textFiles.length
                })}\n\n`);

                const occurrences = searchTerms.flatMap(term =>
                    findWholeWordMatches(indexedDocument.lowerContent, term).map(match => ({ ...match, term }))
                ).sort((left, right) => left.index - right.index);
                const mp4Key = findMatchingMp4(fileKey);
                if (mp4Key) docMp4Keys.add(mp4Key);
                const videoMetadata = mp4Key ? videoMetadataByKey.get(mp4Key) : null;
                const metadataText = videoMetadata ? metadataSearchText(videoMetadata) : '';
                const metadataHits = searchTerms.reduce((count, term) => count + findWholeWordMatches(metadataText, term).length, 0);
                if (occurrences.length > 0 || metadataHits > 0) {
                    const title = path.basename(fileKey, path.extname(fileKey));
                    const titleMatch = searchTerms.some(term =>
                        findWholeWordMatches(title.toLowerCase(), term).length > 0
                        || (videoMetadata && findWholeWordMatches(videoMetadata.title.toLowerCase(), term).length > 0));
                    const preview = occurrences.length > 0
                        ? extractPreview(indexedDocument.content, occurrences[0].term, 300, occurrences[0].index)
                        : [videoMetadata.title, videoMetadata.topic && `Topic: ${videoMetadata.topic}`, videoMetadata.date && `Date: ${videoMetadata.date}`, videoMetadata.description].filter(Boolean).join(' · ');

                    const match = {
                        title: fileName,
                        key: fileKey,
                        titleMatch,
                        hitCount: occurrences.length + metadataHits,
                        preview: preview,
                        metadata: videoMetadata ? { title: videoMetadata.title, topic: videoMetadata.topic, date: videoMetadata.date, description: videoMetadata.description || '' } : null,
                        textFileUrl: getPresignedUrl(fileKey),
                        mp4Url: mp4Key ? getPresignedUrl(mp4Key) : null
                    };

                    results.push(match);
                    res.write(`data: ${JSON.stringify({ type: 'match', result: match })}\n\n`);
                }
            } catch (error) {
                logger.warn(`Error processing file ${fileKey}`, error.message);
                // Send error event but continue
                res.write(`data: ${JSON.stringify({ type: 'fileError', file: fileKey, error: error.message })}\n\n`);
            }
        }

        // Videos with a JSON details file but no transcript can still match on their title, topic, date, or description.
        for (const [mp4Key, details] of videoMetadataByKey) {
            if (docMp4Keys.has(mp4Key) || !isKnownMp4(mp4Key)) continue;
            const metadataText = metadataSearchText(details);
            const metadataHits = searchTerms.reduce((count, term) => count + findWholeWordMatches(metadataText, term).length, 0);
            if (metadataHits === 0) continue;
            const match = {
                title: path.basename(mp4Key, path.extname(mp4Key)),
                key: mp4Key,
                titleMatch: searchTerms.some(term => findWholeWordMatches(details.title.toLowerCase(), term).length > 0),
                hitCount: metadataHits,
                preview: [details.title, details.topic && `Topic: ${details.topic}`, details.date && `Date: ${details.date}`, details.description].filter(Boolean).join(' · '),
                metadata: { title: details.title, topic: details.topic, date: details.date, description: details.description || '' },
                textFileUrl: null,
                mp4Url: getPresignedUrl(mp4Key)
            };
            results.push(match);
            res.write(`data: ${JSON.stringify({ type: 'match', result: match })}\n\n`);
        }

        const searchDuration = Date.now() - searchStartedAt;
        const duration = ((Date.now() - startTime) / 1000).toFixed(2);
        logger.success(`SEARCH COMPLETE: ${results.length} matches; refresh=${refreshDuration}ms, indexed scan=${searchDuration}ms, total=${duration}s`);

        const rankedResults = results.sort((left, right) =>
            Number(right.titleMatch) - Number(left.titleMatch)
            || right.hitCount - left.hitCount
            || left.title.localeCompare(right.title, undefined, { sensitivity: 'base' })
            || left.key.localeCompare(right.key, undefined, { sensitivity: 'base' })
        );

        // Send completion event
        res.write(`data: ${JSON.stringify({ 
            type: 'complete',
            resultCount: results.length,
            results: rankedResults,
            duration: duration
        })}\n\n`);

        res.end();

    } catch (error) {
        logger.error('Search error', error.message);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
}

function escapeRegExp(value) {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function findWholeWordMatches(text, searchTerm) {
    const expression = new RegExp(`(^|[^\\p{L}\\p{N}_])(${escapeRegExp(searchTerm)})(?=$|[^\\p{L}\\p{N}_])`, 'giu');
    return Array.from(text.matchAll(expression), match => ({
        index: match.index + match[1].length,
        text: match[2]
    }));
}

/**
 * Extract preview text around search term
 */
function extractPreview(text, searchTerm, maxLength, matchIndex) {
    const index = matchIndex ?? findWholeWordMatches(text.toLowerCase(), searchTerm)[0]?.index ?? -1;

    if (index === -1) {
        return text.substring(0, maxLength);
    }

    const start = Math.max(0, index - 100);
    const end = Math.min(text.length, index + searchTerm.length + 200);

    let preview = text.substring(start, end);

    if (start > 0) preview = '...' + preview;
    if (end < text.length) preview = preview + '...';

    return preview;
}

/**
 * Health check endpoint
 */
app.get('/api/health', (req, res) => {
    logger.debug('Health check requested');
    res.json({
        status: 'ok',
        message: 'Shorts search server is running',
        indexedDocxCount: searchableTextByKey.size,
        indexedVideoDetailsCount: videoMetadataByKey.size,
        lastIndexRefresh: indexRefreshedAt ? new Date(indexRefreshedAt).toISOString() : null
    });
});

/**
 * Root endpoint
 */
app.get('/', (req, res) => {
    logger.debug('Serving index.html');
    res.sendFile(path.join(__dirname, 'index.html'));
});

app.get('/library', (req, res) => {
    res.sendFile(path.join(__dirname, 'library.html'));
});

app.get('/app', (req, res) => {
    res.sendFile(path.join(__dirname, 'index.html'));
});

// Start server
app.listen(PORT, () => {
    logger.success(`Server started on port ${PORT}`);
    console.log(`
╔══════════════════════════════════════════╗
║     Shorts Search Server Running          ║
╠══════════════════════════════════════════╣
║  URL: http://localhost:${PORT}                ║
║  S3 Bucket: ${BUCKET}         ║
║  Profile: ${process.env.AWS_PROFILE || 'dropbox-sync'}                        ║
║  Logging: ENABLED                        ║
║  Log File: ${logFilePath}  ║
╚══════════════════════════════════════════╝
    `);
    logger.info(`Log file: ${logFilePath}`);
});

// Graceful shutdown
process.on('SIGINT', () => {
    logger.info('Shutting down...');
    process.exit(0);
});
