const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const express = require('express');
const { createPrayerRouter, parseSource } = require('./prayer-search');
const { SOURCES } = require('./prophetic-index');

async function serve(options) {
    const token = 'source-registration-test-'.repeat(3);
    const app = express();
    app.use(express.json());
    app.use(createPrayerRouter({ sources: SOURCES, token, openAIKey: '', ...options }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    return {
        async post(route, body, authorized = true) {
            const response = await fetch(`http://127.0.0.1:${server.address().port}/${route}`, {
                method: 'POST', headers: { 'Content-Type': 'application/json',
                    ...(authorized ? { Authorization: `Bearer ${token}` } : {}) }, body: JSON.stringify(body)
            });
            return { code: response.status, text: await response.text() };
        },
        async close() { await new Promise(resolve => server.close(resolve)); }
    };
}

test('source paths normalize folder boundaries and reject unsafe or non-S3 input', () => {
    const body = { label: ' Archive ', path: 's3://message-archive/2026/November', recursive: true };
    const source = parseSource(body);
    assert.equal(source.prefix, '2026/November/');
    assert.equal(source.label, 'Archive');
    assert.match(source.id, /^custom-[a-f0-9]{32}$/);
    assert.deepEqual(source, parseSource({ ...body, path: body.path + '/' }));
    assert.equal(parseSource({ ...body, path: 's3://message-archive' }).prefix, '');
    for (const invalid of ['https://example.com/archive', 's3://ab/folder', 's3://Bucket/folder',
        's3://127.0.0.1/folder', 's3://bucket/../folder', 's3://bucket/a//b/', 's3://bucket/./',
        's3://bucket/a\\b', 's3://bucket/a?query', 's3://bucket/a#fragment', 's3://bucket/a\nb',
        's3://bucket/' + 'a'.repeat(1001)]) {
        assert.equal(parseSource({ ...body, path: invalid }), null, invalid);
    }
    for (const label of ['', ' ', null, [], 'x'.repeat(101), 'bad\nlabel']) {
        assert.equal(parseSource({ ...body, label }), null);
    }
    assert.equal(parseSource({ ...body, recursive: 'true' }), null);
});

test('added sources persist, search without restart, deduplicate overlaps and authorize downloads/media', async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'prophetic-sources-'));
    const sourceConfigPath = path.join(directory, 'sources.json');
    const calls = [];
    const s3 = {
        listObjectsV2: params => ({ promise: async () => {
            calls.push(params);
            return { Contents: [
                { Key: 'archive/Message.txt', Size: 30, ETag: 'text' },
                { Key: 'archive/Message.mp4', Size: 10, ETag: 'media' },
                { Key: 'archive/nested/Other.txt', Size: 20, ETag: 'nested' },
                { Key: 'archive-extra/No.txt', Size: 20, ETag: 'outside' }
            ] };
        } }),
        getObject: () => ({ promise: async () => ({ Body: Buffer.from('mercy and hope'), Metadata: { 'recorded-date': '2026-11-10' } }) }),
        getSignedUrlPromise: async (operation, params) => `https://${params.Bucket}.s3.amazonaws.com/${params.Key}?signature=test`
    };
    let api = await serve({ s3, sourceConfigPath });
    try {
        const body = { label: 'Archive', path: 's3://new-message-bucket/archive/', recursive: false };
        assert.equal((await api.post('sources-add', body, false)).code, 403);
        assert.equal(fs.existsSync(sourceConfigPath), false);
        const added = await api.post('sources-add', body);
        assert.equal(added.code, 200);
        const source = JSON.parse(added.text).source;
        assert.equal(calls[0].MaxKeys, 1);
        assert.equal(calls[0].Prefix, 'archive/');
        assert.equal(calls[0].Delimiter, '/');
        assert.equal(fs.statSync(sourceConfigPath).mode & 0o777, 0o600);
        assert.equal((await api.post('sources-add', body)).code, 409);
        const search = JSON.parse((await api.post('search', { query: 'mercy', sources: [source.id], summarize: false })).text);
        assert.equal(search.total, 1);
        const document = { bucket: source.bucket, key: 'archive/Message.txt' };
        assert.equal((await api.post('download', document)).text, 'mercy and hope');
        assert.equal((await api.post('download', { ...document, key: 'archive/nested/Other.txt' })).code, 400);
        assert.equal((await api.post('download', { ...document, key: 'archive-extra/No.txt' })).code, 400);
        assert.equal(JSON.parse((await api.post('playback', document)).text).mediaType, 'video');
        const recursive = JSON.parse((await api.post('sources-add', { ...body, label: 'Archive tree', recursive: true })).text).source;
        const overlapping = JSON.parse((await api.post('search', {
            query: 'mercy', sources: [source.id, recursive.id], summarize: false
        })).text);
        assert.equal(overlapping.total, 2);
        assert.equal(overlapping.indexed, 2);
        const start = JSON.parse((await api.post('search-start', {
            owner: '7', query: 'mercy', sources: [source.id, recursive.id], summarize: false
        })).text);
        let progress;
        for (let attempt = 0; attempt < 30; attempt++) {
            progress = JSON.parse((await api.post('search-status', { owner: '7', jobId: start.jobId })).text);
            if (progress.state === 'complete') break;
        }
        assert.equal(progress.state, 'complete');
        assert.equal(progress.total, 2);
        assert.equal(progress.indexed, 2);
        await api.close();
        api = await serve({ s3, sourceConfigPath });
        const restored = JSON.parse((await api.post('sources', {})).text).sources;
        assert.equal(restored.length, 6);
        assert.deepEqual(restored.find(record => record.id === source.id), source);
        const restoredSearch = JSON.parse((await api.post('search', { query: 'mercy', sources: [source.id], summarize: false })).text);
        assert.equal(restoredSearch.total, 1);
    } finally { await api.close(); fs.rmSync(directory, { recursive: true, force: true }); }
});

test('denied listing, concurrent duplicate adds and persistence failures never publish uncommitted sources', async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'prophetic-sources-errors-'));
    const sourceConfigPath = path.join(directory, 'sources.json');
    let denied = true;
    const s3 = { listObjectsV2: () => ({ promise: async () => {
        if (denied) throw new Error('AccessDenied private details');
        await new Promise(resolve => setImmediate(resolve));
        return { Contents: [] };
    } }) };
    const api = await serve({ s3, sourceConfigPath });
    try {
        const body = { label: 'New', path: 's3://new-bucket/folder/', recursive: false };
        const failure = await api.post('sources-add', body);
        assert.equal(failure.code, 403);
        assert.equal(failure.text.includes('private details'), false);
        assert.equal(fs.existsSync(sourceConfigPath), false);
        assert.equal(JSON.parse((await api.post('sources', {})).text).sources.length, 4);
        denied = false;
        const attempts = await Promise.all([api.post('sources-add', body), api.post('sources-add', body)]);
        assert.deepEqual(attempts.map(result => result.code).sort(), [200, 409]);
        assert.equal(JSON.parse(fs.readFileSync(sourceConfigPath, 'utf8')).sources.length, 1);
        fs.unlinkSync(sourceConfigPath);
        fs.mkdirSync(sourceConfigPath);
        assert.equal((await api.post('sources-add', { ...body, path: 's3://new-bucket/other/' })).code, 503);
        assert.equal(JSON.parse((await api.post('sources', {})).text).sources.length, 5);
        assert.equal(fs.readdirSync(directory).some(filename => filename.endsWith('.tmp')), false);
    } finally { await api.close(); fs.rmSync(directory, { recursive: true, force: true }); }
});