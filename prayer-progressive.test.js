const test = require('node:test');
const assert = require('node:assert/strict');
const express = require('express');
const { SOURCES, createIndex } = require('./prophetic-index');
const { createPrayerRouter } = require('./prayer-search');

function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}

async function fixture(options = {}) {
    const token = 'progressive-search-test-token-'.repeat(3);
    const app = express();
    app.use(express.json());
    app.use(createPrayerRouter({ token, sources: SOURCES, openAIKey: '', ...options }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    return {
        async request(operation, body, authorized = true) {
            const response = await fetch(`http://127.0.0.1:${server.address().port}/${operation}`, {
                method: 'POST', headers: { 'Content-Type': 'application/json',
                    ...(authorized ? { Authorization: `Bearer ${token}` } : {}) },
                body: JSON.stringify(body)
            });
            return { code: response.status, ...await response.json() };
        },
        async close() { await new Promise(resolve => server.close(resolve)); }
    };
}

async function complete(request, jobId, owner = '7') {
    for (let attempt = 0; attempt < 2500; attempt++) {
        const status = await request('search-status', { jobId, owner });
        assert.equal(status.code, 200);
        if (status.state !== 'searching') return status;
        await new Promise(resolve => setImmediate(resolve));
    }
    assert.fail('Search failed to complete');
}

test('cold matches are available before indexing completes; shared late join and cancellation are isolated', async () => {
    const blocked = deferred();
    const secondStarted = deferred();
    const lists = [];
    let reads = 0;
    const s3 = {
        listObjectsV2: params => ({ promise: async () => {
            lists.push(params);
            return { Contents: ['Z first', 'A second'].map(title => ({ Key: `Shorts/${title}.txt`, Size: 30, ETag: title })) };
        } }),
        getObject: ({ Key }) => ({ promise: async () => {
            reads++;
            if (Key.includes('second')) { secondStarted.resolve(); await blocked.promise; }
            return { Body: Buffer.from('mercy and hope') };
        } })
    };
    let providerCalls = 0;
    const api = await fixture({ s3, openAIKey: 'test-key', fetchImpl: async () => { providerCalls++; } });
    const start = () => api.request('search-start', { owner: '7', query: 'mercy', sources: ['shorts'], summarize: false });
    try {
        const first = await start();
        assert.equal(first.code, 200);
        await secondStarted.promise;
        const status = await api.request('search-status', { owner: '7', jobId: first.jobId });
        assert.equal(status.state, 'searching');
        assert.deepEqual(status.results.map(row => row.title), ['Z first']);
        assert.equal(status.summary.status, 'disabled');
        assert.equal(status.nextCursor, 1);
        assert.equal((await api.request('search-status', { owner: '7', jobId: first.jobId, sort: 'title' })).code, 409);
        const joined = await start();
        const replay = await api.request('search-status', { owner: '7', jobId: joined.jobId });
        assert.deepEqual(replay.results, status.results);
        assert.equal((await start()).code, 429);
        assert.equal((await api.request('search-status', { owner: '8', jobId: first.jobId })).code, 409);
        assert.equal((await api.request('search-cancel', { owner: '8', jobId: first.jobId })).code, 409);
        assert.equal((await api.request('search-cancel', { owner: '7', jobId: first.jobId })).cancelled, true);
        blocked.resolve();
        const done = await complete(api.request, joined.jobId);
        assert.equal(done.state, 'complete');
        assert.deepEqual(done.results.map(row => row.title), ['Z first', 'A second']);
        assert.equal(lists.length, 1);
        assert.equal(lists[0].Prefix, 'Shorts/');
        assert.equal(reads, 2);
        assert.equal(providerCalls, 0);
        const sorted = await api.request('search-status', { owner: '7', jobId: joined.jobId, sort: 'title' });
        assert.deepEqual(sorted.results.map(row => row.title), ['A second', 'Z first']);
        assert.deepEqual((await api.request('search-status', { owner: '7', jobId: joined.jobId })).results, done.results);
        assert.equal(providerCalls, 0);
        const warm = await start();
        assert.deepEqual((await complete(api.request, warm.jobId)).results, done.results);
        assert.equal(reads, 2);
    } finally { blocked.resolve(); await api.close(); }
});

test('summary is strictly opt-in and does not block matching completion or manual sorting', async () => {
    const summaryGate = deferred();
    let providerCalls = 0;
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [{ Key: 'Shorts/Message.txt', Size: 20, ETag: 'one' }] }) }),
        getObject: () => ({ promise: async () => ({ Body: Buffer.from('mercy') }) })
    };
    const api = await fixture({ s3, openAIKey: 'test-key', fetchImpl: async () => {
        providerCalls++;
        await summaryGate.promise;
        return { ok: true, json: async () => ({ choices: [{ message: { content: 'Mercy.' } }] }) };
    } });
    try {
        assert.equal((await api.request('search-start', { query: 'mercy', sources: ['shorts'], owner: '7' })).code, 400);
        const start = await api.request('search-start', { query: 'mercy', sources: ['shorts'], owner: '7', summarize: true });
        const done = await complete(api.request, start.jobId);
        assert.equal(done.state, 'complete');
        assert.equal(done.summary.status, 'pending');
        assert.equal(providerCalls, 1);
        assert.equal((await api.request('search-status', { jobId: start.jobId, owner: '7', sort: 'newest' })).code, 200);
        summaryGate.resolve();
        let summary;
        for (let attempt = 0; attempt < 20; attempt++) {
            summary = await api.request('search-status', { jobId: start.jobId, owner: '7', cursor: 1 });
            if (summary.summary.status === 'ready') break;
        }
        assert.equal(summary.summary.status, 'ready');
        assert.equal(summary.results.length, 0);
        assert.equal(providerCalls, 1);
    } finally { summaryGate.resolve(); await api.close(); }
});

test('progressive cursors retain every match across transport chunks, including empty and boundary result counts', async () => {
    for (const count of [0, 1, 99, 100, 101, 1001]) {
        const s3 = {
            listObjectsV2: () => ({ promise: async () => ({ Contents: Array.from({ length: count }, (_, number) => ({
                Key: `Shorts/Message ${number}.txt`, Size: 20, ETag: String(number)
            })) }) }),
            getObject: () => ({ promise: async () => ({ Body: Buffer.from('mercy') }) })
        };
        const api = await fixture({ s3 });
        try {
            const start = await api.request('search-start', { query: 'mercy', sources: ['shorts'], owner: '7', summarize: false });
            const done = await complete(api.request, start.jobId);
            assert.equal(done.total, count);
            const rows = [];
            let cursor = 0;
            do {
                const batch = await api.request('search-status', { jobId: start.jobId, owner: '7', cursor });
                assert.equal(batch.cursor, cursor);
                assert.deepEqual(batch, await api.request('search-status', { jobId: start.jobId, owner: '7', cursor }));
                rows.push(...batch.results);
                cursor = batch.nextCursor;
                if (!batch.hasMore) break;
            } while (true);
            assert.equal(rows.length, count);
            assert.equal(new Set(rows.map(row => row.key)).size, count);
            assert.equal((await api.request('search-status', { jobId: start.jobId, owner: '7', cursor: count + 1 })).code, 400);
            assert.equal((await api.request('search-status', { jobId: start.jobId, owner: '7', cursor: -1 })).code, 400);
        } finally { await api.close(); }
    }
});

test('selected sources fail closed, bind fallback snapshots, and expiry denies private jobs', async () => {
    let time = 0;
    const lists = [];
    const s3 = {
        listObjectsV2: params => ({ promise: async () => {
            lists.push(params.Prefix);
            return { Contents: [{ Key: `${params.Prefix}Message.txt`, Size: 10, ETag: 'one' }] };
        } }),
        getObject: () => ({ promise: async () => ({ Body: Buffer.from('mercy') }) })
    };
    const api = await fixture({ s3, now: () => time });
    try {
        const body = { owner: '7', query: 'mercy', summarize: false };
        for (const sources of [[], ['unknown'], 'shorts', [null]]) {
            assert.equal((await api.request('search-start', { ...body, sources })).code, 400);
            assert.equal((await api.request('search', { ...body, sources })).code, 400);
        }
        assert.equal(lists.length, 0);
        assert.equal((await api.request('sources', {}, false)).code, 403);
        const catalog = await api.request('sources', {});
        assert.deepEqual(catalog.sources.map(source => source.id), SOURCES.map(source => source.id));
        const first = await api.request('search', { ...body, sources: ['prayers'] });
        assert.equal(first.total, 1);
        assert.equal((await api.request('search', { ...body, sources: ['shorts'], snapshotId: first.snapshotId })).code, 409);
        assert.deepEqual(lists, ['come-pray-with-me/']);
        const start = await api.request('search-start', { ...body, sources: ['shorts'] });
        await complete(api.request, start.jobId);
        time = 30 * 60 * 1000;
        assert.equal((await api.request('search-status', { jobId: start.jobId, owner: '7' })).code, 409);
    } finally { await api.close(); }
});

test('aborting a visit detaches immediately without aborting the shared source refresh', async () => {
    const gate = deferred();
    const entered = deferred();
    const index = createIndex({ sources: [SOURCES[1]], s3: {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [{ Key: 'Shorts/Message.txt', Size: 10, ETag: 'one' }] }) }),
        getObject: () => ({ promise: async () => { entered.resolve(); await gate.promise; return { Body: Buffer.from('mercy') }; } })
    } });
    const abort = new AbortController();
    let abandonedCalls = 0;
    const abandoned = index.visit(() => { abandonedCalls++; }, abort.signal);
    await entered.promise;
    abort.abort();
    await assert.rejects(abandoned, { name: 'AbortError' });
    const rows = [];
    const joined = index.visit(entry => rows.push(entry));
    gate.resolve();
    await joined;
    assert.equal(abandonedCalls, 0);
    assert.equal(rows.length, 1);
});

test('cancelled provider requests are aborted and remain bounded until they settle', async () => {
    const gate = deferred();
    const signals = [];
    const api = await fixture({ openAIKey: 'test-key', s3: {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [{ Key: 'Shorts/Message.txt', Size: 10, ETag: 'one' }] }) }),
        getObject: () => ({ promise: async () => ({ Body: Buffer.from('mercy') }) })
    }, fetchImpl: async (url, options) => {
        signals.push(options.signal);
        await gate.promise;
        throw new Error('Cancelled test provider');
    } });
    try {
        for (let count = 0; count < 2; count++) {
            const start = await api.request('search-start', { owner: '7', query: 'mercy', sources: ['shorts'], summarize: true });
            assert.equal(start.code, 200);
            await complete(api.request, start.jobId);
            await api.request('search-cancel', { owner: '7', jobId: start.jobId });
            assert.equal(signals[count].aborted, true);
        }
        assert.equal((await api.request('search-start', { owner: '7', query: 'mercy', sources: ['shorts'], summarize: true })).code, 429);
    } finally { gate.resolve(); await api.close(); }
});