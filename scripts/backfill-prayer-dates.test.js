const test = require('node:test');
const assert = require('node:assert/strict');
const { filenameDate } = require('./backfill-prayer-dates');

test('filename date extraction uses only a valid trailing date', () => {
    assert.equal(filenameDate('come-pray-with-me/A Glimpse Into 2026 09-02-2025.txt'), '2025-09-02');
    assert.equal(filenameDate('come-pray-with-me/Come pray with me 10-25-26.txt'), '2026-10-25');
    assert.equal(filenameDate('Prayer 02-29-2024.txt'), '2024-02-29');
    assert.equal(filenameDate('Prayer 02-30-2026.txt'), null);
    assert.equal(filenameDate('Prayer 13-25-2026.txt'), null);
    assert.equal(filenameDate('Prayer 10-25-2026 notes.txt'), null);
    assert.equal(filenameDate('Prayer.txt'), null);
});