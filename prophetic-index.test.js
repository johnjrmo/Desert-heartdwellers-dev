const test = require('node:test');
const assert = require('node:assert/strict');
const express = require('express');
const { SOURCES, createIndex, identity, validDate, validMonth, filenameDate, allowedKey, compareMatches } = require('./prophetic-index');
const { createPrayerRouter } = require('./prayer-search');

function fixture() {
    const objects = [
        ['desert-heartdwellers', 'come-pray-with-me/Prayer.txt', 'mercy prayer', { 'recorded-date': '2026-11-01' }],
        ['desert-heartdwellers', 'come-pray-with-me/Prayer.docx', 'docx prayer'],
        ['desert-heartdwellers', 'Shorts/Message.docx', 'mercy short', { 'youtube-video-id': 'PuNBmAWHDm0', 'youtube-start-seconds': '0' }],
        ['desert-heartdwellers', 'Shorts/Message.mp4', 'video'],
        ['desert-heartdwellers', 'Shorts/Message.mp3', 'audio'],
        ['desert-heartdwellers', 'Shorts/Message.json', JSON.stringify({ date: '2025-02-28' })],
        ['desert-heartdwellers', 'YT-videos/Message.txt', '', {}],
        ['desert-heartdwellers', 'YT-videos/Message.docx', 'mercy video', { 'recorded-date': '2024-02-29' }],
        ['heartdweller-videos', 'nested/Message.docx', 'mercy audio', { 'youtube-video-id': 'dnn0mD5488Y', 'youtube-start-seconds': '120' }],
        ['heartdweller-videos', 'nested/Message.mp3', 'audio', { 'recorded-date': '2023-01-02' }],
        ['heartdweller-videos', 'nested/Message.mp4', ''],
        ['heartdweller-videos', 'Undated.txt', 'mercy unknown'],
        ['heartdweller-videos', 'Broken.txt', 'unreadable'],
        ['heartdweller-videos', 'Broken.docx', 'mercy recovered']
    ];
    const calls = [];
    const s3 = {
        listObjectsV2: params => ({ promise: async () => {
            calls.push(['list', params]);
            return { Contents: objects.filter(([bucket, key]) => bucket === params.Bucket && key.startsWith(params.Prefix))
                .map(([, Key, body]) => ({ Key, Size: Buffer.byteLength(body), ETag: body })) };
        } }),
        getObject: params => ({ promise: async () => {
            calls.push(['get', params]);
            if (params.Key === 'Broken.txt') throw new Error('Unreadable TXT');
            const entry = objects.find(([bucket, key]) => bucket === params.Bucket && key === params.Key);
            assert.ok(entry, `Unknown object ${params.Bucket}/${params.Key}`);
            return { Body: Buffer.from(entry[2]), Metadata: entry[3] || {} };
        } }),
        headObject: params => ({ promise: async () => {
            calls.push(['head', params]);
            return { Metadata: objects.find(([bucket, key]) => bucket === params.Bucket && key === params.Key)?.[3] || {} };
        } }),
        getSignedUrlPromise: async (operation, params) => {
            calls.push(['sign', params]);
            return `https://${params.Bucket}.s3.amazonaws.com/${encodeURIComponent(params.Key)}?signature=test`;
        }
    };
    return { s3, calls, extractDocx: async buffer => ({ value: buffer.toString() }) };
}

test('four sources use TXT/DOCX fallback, sibling dedup, bucket identities and MP4 preference', async () => {
    const mocked = fixture();
    const index = createIndex({ ...mocked, sources: SOURCES });
    await index.refresh();
    assert.equal(index.documents.size, 6);
    const get = (bucket, key) => index.documents.get(identity(bucket, key));
    assert.equal(get('desert-heartdwellers', 'come-pray-with-me/Prayer.txt').text, 'mercy prayer');
    assert.equal(get('desert-heartdwellers', 'Shorts/Message.docx').mediaType, 'video');
    assert.equal(get('desert-heartdwellers', 'Shorts/Message.docx').recordedDate, '2025-02-28');
    assert.equal(get('desert-heartdwellers', 'YT-videos/Message.docx').recordedDate, '2024-02-29');
    assert.equal(get('heartdweller-videos', 'nested/Message.docx').mediaType, 'audio');
    assert.equal(get('heartdweller-videos', 'nested/Message.docx').recordedDate, '2023-01-02');
    assert.equal(get('heartdweller-videos', 'Broken.docx').text, 'mercy recovered');
    assert.ok(index.warnings.some(warning => warning.includes('Broken.txt')));
    const before = mocked.calls.length;
    await index.refresh();
    assert.equal(mocked.calls.length, before);
});

test('real DOCX parser extracts text from a Word archive', async () => {
        const JSZip = require(require.resolve('jszip', { paths: [require.resolve('mammoth')] }));
        const archive = new JSZip();
        archive.file('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        archive.file('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Mercy in a real DOCX.</w:t></w:r></w:p></w:body></w:document>');
        const body = await archive.generateAsync({ type: 'nodebuffer' });
        const s3 = {
            listObjectsV2: () => ({ promise: async () => ({ Contents: [{ Key: 'Message.docx', Size: body.length, ETag: 'fixture' }] }) }),
            getObject: () => ({ promise: async () => ({ Body: body }) })
        };
        const index = createIndex({ s3, sources: [SOURCES[3]] });
        await index.refresh();
        assert.match(index.documents.get(identity('heartdweller-videos', 'Message.docx')).text, /Mercy in a real DOCX\./);
});

test('refresh reuses text and metadata caches and reports stale source coverage', async () => {
    const mocked = fixture();
    let time = 100;
    const index = createIndex({ ...mocked, sources: SOURCES, now: () => time });
    await index.refresh();
    const gets = mocked.calls.filter(([operation]) => operation !== 'list').length;
    time += 300001;
    await index.refresh();
    assert.equal(mocked.calls.filter(([operation]) => operation !== 'list').length, gets + 1);
    const list = mocked.s3.listObjectsV2;
    mocked.s3.listObjectsV2 = params => params.Bucket === 'heartdweller-videos'
        ? { promise: async () => { throw new Error('Access denied'); } } : list(params);
    time += 300001;
    await index.refresh();
    assert.equal(index.documents.size, 6);
    assert.ok(index.warnings.some(warning => warning.includes('Source unavailable: heartdweller-videos/')));
});

test('documents above the former size cap are extracted without parallel large reads', async () => {
    const body = Buffer.alloc(6 * 1024 * 1024, 32);
    let active = 0;
    let maximumActive = 0;
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: ['Large.docx', 'Other.docx'].map(Key => ({ Key, Size: body.length, ETag: Key })) }) }),
        getObject: () => ({ promise: async () => ({ Body: body }) })
    };
    const index = createIndex({ s3, sources: [SOURCES[3]], extractDocx: async buffer => {
        active++;
        maximumActive = Math.max(maximumActive, active);
        assert.equal(buffer.length, body.length);
        await new Promise(resolve => setImmediate(resolve));
        active--;
        return { value: 'Large compiled message text' };
    } });
    await index.refresh();
    assert.equal(index.documents.size, 2);
    assert.equal(maximumActive, 1);
    assert.deepEqual(index.warnings, []);
});

test('date validation, source allowlist and stable undated-last ordering', () => {
    assert.equal(validDate('2026-02-30'), null);
    assert.equal(validDate('2024-02-29'), '2024-02-29');
    assert.equal(filenameDate('Message 10-25-26.docx'), '2026-10-25');
    assert.equal(filenameDate('Message 13-25-26.txt'), null);
    for (const key of ['../Bad.txt', 'nested/../Bad.docx', 'nested//Bad.txt', 'bad\\name.txt', 'bad\nname.txt']) {
        assert.equal(allowedKey(SOURCES, 'heartdweller-videos', key), false);
    }
    assert.equal(allowedKey(SOURCES, 'arbitrary', 'Prayer.txt'), false);
    assert.equal(allowedKey(SOURCES, 'desert-heartdwellers', 'Shorts/old/Message.docx'), false);
    const matches = [
        { title: 'Unknown', bucket: 'a', key: 'u', recordedDate: null },
        { title: 'New', bucket: 'a', key: 'n', recordedDate: '2026-01-01' },
        { title: 'Old', bucket: 'a', key: 'o', recordedDate: '2024-01-01' }
    ];
    assert.deepEqual([...matches].sort(compareMatches('newest')).map(item => item.title), ['New', 'Old', 'Unknown']);
    assert.deepEqual([...matches].sort(compareMatches('oldest')).map(item => item.title), ['Old', 'New', 'Unknown']);
});

test('month validation and mixed precision sorting retain deterministic ties and unknown last', () => {
    for (const month of [null, [], 202601, '', '0000-01', '2026-00', '2026-13', '2026-1', '26-01',
        '2026-01-01', '2026-01\n', '2026-01x']) assert.equal(validMonth(month), null);
    assert.equal(validMonth('2026-01'), '2026-01');
    assert.equal(validMonth('2026-12'), '2026-12');
    const matches = [
        { title: 'Unknown', bucket: 'a', key: 'u', recordedDate: null, recordedMonth: null },
        { title: 'Later', bucket: 'a', key: 'l', recordedDate: '2026-02-02', recordedMonth: '2099-12' },
        { title: 'Same', bucket: 'b', key: 'a', recordedMonth: '2026-02' },
        { title: 'Same', bucket: 'a', key: 'b', recordedDate: '2026-02-01' },
        { title: 'Same', bucket: 'a', key: 'a', recordedMonth: '2026-02' },
        { title: 'Old', bucket: 'a', key: 'o', recordedMonth: '2025-12' }
    ];
    const ids = items => items.map(item => `${item.bucket}/${item.key}`);
    assert.deepEqual(ids([...matches].sort(compareMatches('newest'))), ['a/l', 'a/a', 'a/b', 'b/a', 'a/o', 'a/u']);
    assert.deepEqual(ids([...matches].sort(compareMatches('oldest'))), ['a/o', 'a/a', 'a/b', 'b/a', 'a/l', 'a/u']);
    assert.deepEqual([...matches].sort(compareMatches('title')).map(item => item.title), ['Later', 'Old', 'Same', 'Same', 'Same', 'Unknown']);
    const hitMatches = matches.map((item, index) => ({ ...item, hits: index === 5 ? 9 : index % 2 }));
    assert.deepEqual(ids([...hitMatches].sort(compareMatches('hits'))), ['a/o', 'a/l', 'a/b', 'a/a', 'b/a', 'a/u']);
});

test('recording precision stops metadata fallback in document, sibling, media, JSON, filename order', async () => {
    const full = { 'recorded-date': '2024-02-29', 'recorded-month': '2025-12' };
    const month = { 'recorded-month': '2026-03' };
    const invalid = { 'recorded-date': '2026-02-30', 'recorded-month': '2026-13' };
    const scenarios = [
        { document: full, sibling: month, date: '2024-02-29', heads: 0 },
        { document: month, sibling: full, heads: 0, month: '2026-03' },
        { document: { ...month, 'recorded-date': 'invalid' }, sibling: full, heads: 0, month: '2026-03' },
        { document: invalid, sibling: month, media: full, heads: 1, month: '2026-03' },
        { sibling: full, media: month, heads: 1, date: '2024-02-29' },
        { sibling: invalid, media: month, heads: 2, month: '2026-03' },
        { media: full, heads: 2, date: '2024-02-29' },
        { json: { recordedMonth: '2026-04' }, heads: 2, month: '2026-04' },
        { json: { recordedDate: '2024-02-29', recordedMonth: '2026-04' }, heads: 2, date: '2024-02-29' },
        { json: { date: '2025-01-02', recordedMonth: '2026-04' }, heads: 2, date: '2025-01-02' },
        { json: { recordedDate: 'invalid', recordedMonth: '2026-04' }, heads: 2, month: '2026-04' },
        { document: invalid, sibling: invalid, media: invalid, json: { recordedMonth: '2026-00' }, heads: 2, date: '2026-01-02' },
        { base: 'Unknown', json: { recordedMonth: '2026-13' }, heads: 2 }
    ];
    for (const scenario of scenarios) {
        const base = scenario.base || 'Message 01-02-26';
        const calls = [];
        const objects = {
            [`${base}.txt`]: { Body: Buffer.from('mercy'), Metadata: scenario.document || {} },
            [`${base}.docx`]: { Metadata: scenario.sibling || {} },
            [`${base}.mp4`]: { Metadata: scenario.media || {} },
            [`${base}.mp3`]: { Metadata: full },
            [`${base}.json`]: { Body: Buffer.from(JSON.stringify(scenario.json || { recordedDate: '2099-01-01' })) }
        };
        const s3 = {
            listObjectsV2: () => ({ promise: async () => ({ Contents: Object.keys(objects).map(Key => ({ Key, Size: 10, ETag: Key })) }) }),
            getObject: ({ Key }) => ({ promise: async () => { calls.push(['get', Key]); return objects[Key]; } }),
            headObject: ({ Key }) => ({ promise: async () => { calls.push(['head', Key]); return objects[Key]; } })
        };
        const index = createIndex({ s3, sources: [SOURCES[3]] });
        await index.refresh();
        const entry = index.documents.get(identity('heartdweller-videos', `${base}.txt`));
        assert.ok(entry, JSON.stringify(scenario));
        assert.equal(entry.recordedDate, scenario.date || null, JSON.stringify(scenario));
        assert.equal(entry.recordedMonth, scenario.month || null, JSON.stringify(scenario));
        assert.deepEqual(calls.filter(([operation]) => operation === 'head').map(([, key]) => key),
            [`${base}.docx`, `${base}.mp4`].slice(0, scenario.heads));
        assert.equal(calls.some(([operation, key]) => operation === 'get' && key.endsWith('.json')), Boolean(scenario.json));
        assert.deepEqual(index.warnings, []);
    }
});

test('private multi-source API returns dates, protected playback and DOCX-only text', async () => {
    const mocked = fixture();
    const token = 'private-test-token'.repeat(4);
    const app = express();
    app.use(express.json());
    app.use(createPrayerRouter({ ...mocked, sources: SOURCES, token }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    const request = (route, body, authorized = true) => fetch(`http://127.0.0.1:${server.address().port}/${route}`, {
        method: 'POST', headers: { 'Content-Type': 'application/json', ...(authorized ? { Authorization: `Bearer ${token}` } : {}) },
        body: JSON.stringify(body)
    });
    try {
        const search = await (await request('search', { query: 'mercy', summarize: false })).json();
        assert.equal(search.total, 6);
        assert.equal(search.results[0].recordedDate, '2026-11-01');
        assert.ok(search.results.every(item => item.bucket));
        assert.equal(search.results.find(item => item.mediaType === 'video').youtubeURL, null);
        assert.equal(search.results.find(item => item.mediaType === 'audio').youtubeURL,
            'https://www.youtube.com/watch?v=dnn0mD5488Y&t=120s');
        const body = { bucket: 'heartdweller-videos', key: 'nested/Message.docx' };
        assert.equal((await request('playback', body, false)).status, 403);
        const playback = await (await request('playback', body)).json();
        assert.equal(playback.mediaType, 'audio');
        const signed = mocked.calls.find(([operation]) => operation === 'sign')[1];
        assert.equal(signed.Expires, 300);
        assert.equal(signed.Key, 'nested/Message.mp3');
        assert.equal(signed.ResponseContentType, 'audio/mpeg');
        assert.equal(await (await request('download', body)).text(), 'mercy audio');
        assert.match((await request('download-docx', body)).headers.get('content-type'), /wordprocessingml/);
        assert.equal((await request('playback', { bucket: 'evil', key: 'Message.docx' })).status, 400);
        assert.equal((await request('search', { query: 'mercy', sort: 'evil' })).status, 400);
    } finally { await new Promise(resolve => server.close(resolve)); }
});

test('pagination snapshots expire without silently changing result sets', async () => {
    const mocked = fixture();
    const token = 'snapshot-expiry-token'.repeat(3);
    let clock = 100;
    const app = express(); app.use(express.json());
    app.use(createPrayerRouter({ ...mocked, sources: SOURCES, token, now: () => clock }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    const request = body => fetch(`http://127.0.0.1:${server.address().port}/search`, { method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    try {
        const first = await (await request({ query: 'mercy', summarize: false })).json();
        const calls = mocked.calls.length;
        clock += 300001;
        const again = await request({ query: 'mercy', page: 1, snapshotId: first.snapshotId });
        assert.equal(again.status, 200);
        assert.deepEqual((await again.json()).results, first.results);
        assert.equal(mocked.calls.length, calls);
        clock += 30 * 60 * 1000;
        assert.equal((await request({ query: 'mercy', page: 1, snapshotId: first.snapshotId })).status, 409);
        assert.equal(mocked.calls.length, calls);
    } finally { await new Promise(resolve => server.close(resolve)); }
});

test('paginated search retains all sorted matches in stable snapshots and coalesces refresh', async () => {
    const token = 'pagination-token'.repeat(4);
    let lists = 0;
    const s3 = {
        listObjectsV2: ({ ContinuationToken }) => ({ promise: async () => {
            lists++;
            return ContinuationToken ? { Contents: [{ Key: 'come-pray-with-me/Z newest.txt', Size: 5, ETag: 'newest' }] }
                : { Contents: Array.from({ length: 1000 }, (_, index) => ({ Key: `come-pray-with-me/A${index}.txt`, Size: 5, ETag: String(index) })),
                    IsTruncated: true, NextContinuationToken: 'next' };
        } }),
        getObject: ({ Key }) => ({ promise: async () => ({ Body: Buffer.from('mercy'),
            Metadata: { 'recorded-date': Key.includes('newest') ? '2026-11-09' : '2024-01-01' } }) })
    };
    const app = express(); app.use(express.json()); app.use(createPrayerRouter({ s3, token }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    try {
        const request = (extra = {}) => fetch(`http://127.0.0.1:${server.address().port}/search`, { method: 'POST',
            headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: JSON.stringify({ query: 'mercy', summarize: false, ...extra }) });
        const responses = await Promise.all([request(), request()]);
        for (const response of responses) {
            const data = await response.json();
            assert.equal(data.total, 1001); assert.equal(data.results.length, 100); assert.equal(data.results[0].title, 'Z newest');
            assert.equal(data.page, 1); assert.equal(data.hasMore, true);
            const keys = new Set(data.results.map(item => item.key));
            for (let page = 2; page <= 11; page++) {
                const nextResponse = await request({ page, snapshotId: data.snapshotId });
                assert.equal(nextResponse.status, 200);
                const next = await nextResponse.json();
                assert.equal(next.results.length, page === 11 ? 1 : 100);
                assert.equal(next.hasMore, page < 11);
                for (const item of next.results) { assert.ok(!keys.has(item.key)); keys.add(item.key); }
            }
            assert.equal(keys.size, 1001);
            assert.equal((await request({ page: 12, snapshotId: data.snapshotId })).status, 400);
            assert.equal((await request({ query: 'different', page: 2, snapshotId: data.snapshotId })).status, 409);
        }
        assert.equal((await request({ page: 2 })).status, 409);
        assert.equal((await request({ page: -1 })).status, 400);
        assert.equal((await request({ snapshotId: 'invalid' })).status, 400);
        assert.equal(lists, 2);
    } finally { await new Promise(resolve => server.close(resolve)); }
});