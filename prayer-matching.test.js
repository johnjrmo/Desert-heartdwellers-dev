const test = require('node:test');
const assert = require('node:assert/strict');
const express = require('express');
const { searchMatchers, matchOffset, countMatches, createPrayerRouter } = require('./prayer-search');

test('whole words and literal phrases respect Unicode boundaries and whitespace', () => {
    const matches = (text, query, wholeWord = true) => searchMatchers(query, wholeWord)
        .some(matcher => matchOffset(text, matcher) >= 0);
    assert.equal(matches('A WAR, then peace.', 'war'), true);
    assert.equal(matches('warning and warfare', 'war'), false);
    assert.equal(matches('warning and warfare', 'war', false), true);
    assert.equal(matches('war_cry war2 prewar', 'war'), false);
    assert.equal(matches('A peace\nof\t mind.', 'peace of mind'), true);
    assert.equal(matches('peace and quiet of mind', 'peace of mind'), false);
    assert.equal(matches('peace of mindfulness', 'peace of mind'), false);
    assert.equal(matches('red PEACE OF MIND blue', 'peace of mind'), true);
    assert.equal(matches('literal (hope) and C++.', '(hope), C++'), true);
    assert.equal(matches('aaab', 'a+b'), false);
    assert.equal(matches('a+b', 'a+b'), true);
    assert.equal(matches('catastrophe', '.*'), false);
    assert.equal(matches('before .* after', '.*'), true);
    assert.equal(matches('calm and hope', 'war, hope'), true);
    assert.equal(matches('caf\u00e9', 'caf'), false);
    assert.equal(matches('cafe\u0301', 'cafe'), false);
    assert.equal(matches('Peace \u00c9LAN.', '\u00e9lan'), true);
    assert.equal(matchOffset('warfare first, war later', searchMatchers('war', true)[0]), 15);
});

test('live and fallback searches share match mode; snapshots and sorted jobs retain it', async () => {
    const texts = new Map([
        ['Neutral', 'warning and warfare'],
        ['Second', 'A war, then peace.'],
        ['War', 'Only a title match.'],
        ['Phrase', 'Seeking peace\nof mind.'],
        ['Extended', 'peace of mindfulness'],
        ['Literal', 'An a+b expression.'],
        ['Regex', 'An aaab expression.']
    ]);
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: [...texts.keys()].map(title => ({
            Key: `come-pray-with-me/${title}.txt`, Size: 30, ETag: title
        })) }) }),
        getObject: ({ Key }) => ({ promise: async () => ({ Body: Buffer.from(texts.get(Key.split('/')[1].slice(0, -4))) }) })
    };
    const token = 'whole-word-search-tests-'.repeat(3);
    const app = express();
    app.use(express.json());
    app.use(createPrayerRouter({ s3, token, openAIKey: '' }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    const request = async (endpoint, body) => {
        const response = await fetch(`http://127.0.0.1:${server.address().port}/${endpoint}`, {
            method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        return { code: response.status, ...await response.json() };
    };
    try {
        const substring = await request('search', { query: 'war', summarize: false });
        assert.equal(substring.total, 3);
        assert.equal(substring.wholeWord, false);
        const exact = await request('search', { query: 'war', wholeWord: true, summarize: false });
        assert.deepEqual(exact.results.map(row => row.title), ['Second', 'War']);
        assert.equal(exact.wholeWord, true);
        assert.equal((await request('search', { query: 'war', wholeWord: true, snapshotId: exact.snapshotId })).code, 200);
        assert.equal((await request('search', { query: 'war', wholeWord: false, snapshotId: exact.snapshotId })).code, 409);
        assert.equal((await request('search', { query: 'war', wholeWord: true, snapshotId: substring.snapshotId })).code, 409);
        for (const [query, expected] of [['peace of mind', ['Phrase']], ['a+b', ['Literal']], ['war, peace of mind', ['Phrase', 'Second', 'War']]]) {
            const result = await request('search', { query, wholeWord: true, summarize: false });
            assert.deepEqual(result.results.map(row => row.title), expected);
        }
        const started = await request('search-start', { owner: '7', query: 'war', wholeWord: true, summarize: false });
        assert.equal(started.code, 200);
        let progress;
        for (let attempt = 0; attempt < 30; attempt++) {
            progress = await request('search-status', { owner: '7', jobId: started.jobId, wholeWord: false });
            if (progress.state === 'complete') break;
        }
        assert.equal(progress.state, 'complete');
        assert.equal(progress.wholeWord, true);
        assert.deepEqual(progress.results.map(row => row.title), ['Second', 'War']);
        const sorted = await request('search-status', { owner: '7', jobId: started.jobId, sort: 'title' });
        assert.equal(sorted.wholeWord, true);
        assert.deepEqual(sorted.results, exact.results);
        for (const wholeWord of [null, 'true', 1, [], {}]) {
            assert.equal((await request('search', { query: 'war', wholeWord })).code, 400);
            assert.equal((await request('search-start', { owner: '7', query: 'war', wholeWord, summarize: false })).code, 400);
        }
    } finally { await new Promise(resolve => server.close(resolve)); }
});
test('hit counts total all terms in text and title, honoring whole-word mode', async () => {
    assert.equal(countMatches('War and WAR; warning', searchMatchers('war', false)[0]), 3);
    assert.equal(countMatches('War and WAR; warning', searchMatchers('war', true)[0]), 2);
    assert.equal(countMatches('aaa', 'aa'), 1);

    const token = 'hits-test-token-'.repeat(4);
    const files = { 'Low.txt': 'mercy once', 'High.txt': 'mercy, grace, mercy and grace again', 'Title Mercy.txt': 'nothing else' };
    const s3 = {
        listObjectsV2: () => ({ promise: async () => ({ Contents: Object.keys(files).map(name => ({
            Key: `come-pray-with-me/${name}`, Size: 10, ETag: name })) }) }),
        getObject: ({ Key }) => ({ promise: async () => ({ Body: Buffer.from(files[Key.split('/').pop()]) }) })
    };
    const app = express();
    app.use(express.json());
    app.use('/api/prayer', createPrayerRouter({ s3, token }));
    const server = app.listen(0, '127.0.0.1');
    await new Promise(resolve => server.once('listening', resolve));
    try {
        const response = await fetch(`http://127.0.0.1:${server.address().port}/api/prayer/search`, {
            method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            body: JSON.stringify({ query: 'mercy, grace', sort: 'hits', summarize: false })
        });
        const result = await response.json();
        assert.equal(response.status, 200);
        assert.deepEqual(result.results.map(item => [item.title, item.hits]), [['High', 4], ['Low', 1], ['Title Mercy', 1]]);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});
