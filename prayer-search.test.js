const test = require('node:test');
const assert = require('node:assert/strict');
const express = require('express');
const { createPrayerRouter, youtubeSourceURL } = require('./prayer-search');

test('YouTube links use validated IDs and chapter start times only', () => {
    assert.equal(youtubeSourceURL({ 'youtube-video-id': '3EBkKb5vnrM', 'youtube-start-seconds': '2929' }),
        'https://www.youtube.com/watch?v=3EBkKb5vnrM&t=2929s');
    assert.equal(youtubeSourceURL({ 'youtube-video-id': 'javascript:alert(1)', 'youtube-start-seconds': '0' }), null);
    assert.equal(youtubeSourceURL({ 'youtube-video-id': '3EBkKb5vnrM', 'youtube-start-seconds': '-1' }), null);
    assert.equal(youtubeSourceURL(), null);
});

test('topic summary uses at most five matching excerpts and preserves search results', async () => {
    const token = 'summary-test-token-'.repeat(4);
    const objects = Array.from({ length: 6 }, (_, index) => ({
        Key: `come-pray-with-me/Prayer ${index + 1}.txt`, Size: 100, ETag: `etag-${index}`
    }));
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: objects }) }),
        getObject: ({ Key }) => ({ promise: async () => ({
            Body: Buffer.from(`Transcript ${Key} begins with mercy. ${'Additional private text. '.repeat(40)} PRIVATE_TAIL_MARKER`)
        }) })
    };
    let providerRequest;
    const app = express();
    app.use(express.json());
    app.use('/api/prayer', createPrayerRouter({
        s3, token, openAIKey: 'server-test-key',
        fetchImpl: async (url, options) => {
            assert.equal(url, 'https://api.openai.com/v1/chat/completions');
            providerRequest = JSON.parse(options.body);
            assert.equal(options.headers.Authorization, 'Bearer server-test-key');
            return { ok: true, json: async () => ({ choices: [{ message: { content: 'The transcripts discuss prayer, mercy, and seeking help.' } }] }) };
        }
    }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    try {
        const response = await fetch(`http://127.0.0.1:${server.address().port}/api/prayer/search`, {
            method: 'POST',
            headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            body: JSON.stringify({ query: 'mercy' })
        });
        const result = await response.json();
        assert.equal(response.status, 200);
        assert.equal(result.total, 6);
        assert.equal(result.results.length, 6);
        assert.deepEqual(result.summary, {
            status: 'ready',
            text: 'The transcripts discuss prayer, mercy, and seeking help.',
            sourceTitles: ['Prayer 1', 'Prayer 2', 'Prayer 3', 'Prayer 4', 'Prayer 5'].map(title => `${title} [desert-heartdwellers]`)
        });
        const userMessage = JSON.parse(providerRequest.messages[1].content);
        assert.equal(userMessage.query, 'mercy');
        assert.equal(userMessage.sources.length, 5);
        assert.ok(userMessage.sources.every(source => source.excerpt.length <= 400));
        assert.equal(JSON.stringify(providerRequest).includes('PRIVATE_TAIL_MARKER'), false);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('summary can be disabled without changing search results or calling OpenAI', async () => {
    const token = 'summary-disabled-token-'.repeat(3);
    let providerCalls = 0;
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [
            { Key: 'come-pray-with-me/Prayer.txt', Size: 30, ETag: 'one' },
            { Key: 'come-pray-with-me/Full.txt', Size: 30, ETag: 'two' },
            { Key: 'come-pray-with-me/Unknown.txt', Size: 30, ETag: 'three' }
        ] }) }),
        getObject: ({ Key }) => ({ promise: async () => ({ Body: Buffer.from('A message about mercy and hope.'),
            Metadata: Key.endsWith('/Prayer.txt') ? { 'recorded-month': '2026-03' }
                : Key.endsWith('/Full.txt') ? { 'recorded-date': '2026-03-02', 'recorded-month': '2026-03' }
                    : { 'recorded-month': '2026-13' } }) })
    };
    const app = express();
    app.use(express.json());
    app.use('/api/prayer', createPrayerRouter({
        s3, token, openAIKey: 'server-test-key',
        fetchImpl: async () => { providerCalls += 1; throw new Error('Should not be called'); }
    }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    try {
        const response = await fetch(`http://127.0.0.1:${server.address().port}/api/prayer/search`, {
            method: 'POST',
            headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            body: JSON.stringify({ query: 'mercy', summarize: false })
        });
        const result = await response.json();
        assert.equal(response.status, 200);
        assert.equal(result.total, 3);
        assert.deepEqual(result.results.map(({ title, recordedDate, recordedMonth }) => ({ title, recordedDate, recordedMonth })), [
            { title: 'Full', recordedDate: '2026-03-02', recordedMonth: null },
            { title: 'Prayer', recordedDate: null, recordedMonth: '2026-03' },
            { title: 'Unknown', recordedDate: null, recordedMonth: null }
        ]);
        const snapshotResponse = await fetch(`http://127.0.0.1:${server.address().port}/api/prayer/search`, {
            method: 'POST',
            headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            body: JSON.stringify({ query: 'mercy', page: 1, snapshotId: result.snapshotId })
        });
        assert.equal(snapshotResponse.status, 200);
        assert.deepEqual((await snapshotResponse.json()).results, result.results);
        assert.deepEqual(result.summary, { status: 'disabled', text: '', sourceTitles: [] });
        assert.equal(providerCalls, 0);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('search remains available when the summary provider is not configured or fails', async () => {
    const token = 'summary-fallback-token-'.repeat(3);
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [
            { Key: 'come-pray-with-me/Prayer.txt', Size: 12, ETag: 'one' }
        ] }) }),
        getObject: () => ({ promise: async () => ({ Body: Buffer.from('A message about mercy.') }) })
    };
    const app = express();
    app.use(express.json());
    app.use('/without-key', createPrayerRouter({ s3, token }));
    app.use('/provider-error', createPrayerRouter({
        s3, token, openAIKey: 'server-test-key',
        fetchImpl: async () => { throw new Error('Provider unavailable'); }
    }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    try {
        for (const prefix of ['/without-key', '/provider-error']) {
            const response = await fetch(`http://127.0.0.1:${server.address().port}${prefix}/search`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
                body: JSON.stringify({ query: 'mercy' })
            });
            const result = await response.json();
            assert.equal(response.status, 200);
            assert.equal(result.total, 1);
            assert.equal(result.results[0].title, 'Prayer');
            assert.deepEqual(result.summary, { status: 'unavailable', text: '', sourceTitles: [] });
        }
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('prayer API fails closed, isolates sources, and authorizes downloads', async () => {
    const token = 'test-token-'.repeat(5);
    const calls = [];
    const ellipsisKey = 'come-pray-with-me/Look...WOW.txt';
    let docxBody = Buffer.from([0x50, 0x4b, 0x03, 0x04, 0x00, 0xff]);
    let docxMissing = false;
    const s3 = {
        listObjectsV2(params) {
            calls.push(params);
            return { promise: async () => ({ Contents: [
                { Key: 'come-pray-with-me/Prayer.txt', Size: 100, ETag: 'one' },
                { Key: ellipsisKey, Size: 100, ETag: 'two' },
                { Key: 'Shorts/Public.docx', Size: 100 },
                { Key: 'come-pray-with-me/../escape.txt', Size: 100 }
            ] }) };
        },
        getObject(params) {
            if (params.Key.endsWith('.docx')) {
                assert.equal(params.Key, ellipsisKey.slice(0, -4) + '.docx');
                return { promise: async () => {
                    if (docxMissing) throw Object.assign(new Error('Missing'), { code: 'NoSuchKey' });
                    return { Body: docxBody };
                } };
            }
            if (params.Key === ellipsisKey) {
                return { promise: async () => ({ Body: Buffer.from('A separate transcript with an ellipsis in its title.') }) };
            }
            assert.equal(params.Key, 'come-pray-with-me/Prayer.txt');
            return { promise: async () => ({ Body: Buffer.from('A message about mercy and hope.') }) };
        }
    };
    const app = express();
    app.use(express.json());
    app.use('/api/prayer', createPrayerRouter({ s3, token }));
    app.use('/unconfigured', createPrayerRouter({ s3 }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    const request = (endpoint, body, authorized = true) => fetch(base + endpoint, {
        method: 'POST', headers: { 'Content-Type': 'application/json', ...(authorized ? { Authorization: `Bearer ${token}` } : {}) },
        body: JSON.stringify(body)
    });
    try {
        assert.equal((await request('/api/prayer/search', { query: 'mercy' }, false)).status, 403);
        assert.equal(calls.length, 0);
        assert.equal((await request('/unconfigured/search', { query: 'mercy' })).status, 503);
        const response = await request('/api/prayer/search', { query: 'mercy' });
        assert.match(response.headers.get('cache-control'), /no-store/);
        const result = await response.json();
        assert.equal(result.total, 1);
        assert.equal(result.indexed, 2);
        assert.equal(result.results[0].title, 'Prayer');
        assert.equal(calls[0].Prefix, 'come-pray-with-me/');
        assert.equal(JSON.stringify(result).includes('https://'), false);
        assert.equal((await request('/api/prayer/download', { key: 'Shorts/Public.docx' })).status, 400);
        assert.equal((await request('/api/prayer/download', { key: 'come-pray-with-me/Prayer.txt' }, false)).status, 403);
        assert.equal(await (await request('/api/prayer/download', { key: 'come-pray-with-me/Prayer.txt' })).text(), 'A message about mercy and hope.');
        assert.equal(await (await request('/api/prayer/download', { key: ellipsisKey })).text(), 'A separate transcript with an ellipsis in its title.');

        const docxResponse = await request('/api/prayer/download-docx', { key: ellipsisKey });
        assert.equal(docxResponse.status, 200);
        assert.match(docxResponse.headers.get('content-type'), /application\/vnd\.openxmlformats-officedocument\.wordprocessingml\.document/);
        assert.deepEqual(Buffer.from(await docxResponse.arrayBuffer()), docxBody);
        assert.equal((await request('/api/prayer/download-docx', { key: ellipsisKey }, false)).status, 403);
        assert.equal((await request('/api/prayer/download-docx', { key: 'Shorts/Public.txt' })).status, 400);

        docxMissing = true;
        assert.equal((await request('/api/prayer/download-docx', { key: ellipsisKey })).status, 404);
        docxMissing = false;
        docxBody = Buffer.alloc(5 * 1024 * 1024 + 1);
        const largeDownload = await request('/api/prayer/download-docx', { key: ellipsisKey });
        assert.equal(largeDownload.status, 200);
        assert.equal((await largeDownload.arrayBuffer()).byteLength, docxBody.length);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});