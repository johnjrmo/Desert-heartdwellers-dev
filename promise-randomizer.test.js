const { test } = require('node:test');
const assert = require('node:assert/strict');
const { selectRandomPromise } = require('./promise-randomizer');

test('category is chosen before verse regardless of category size', () => {
    const sections = [{ id: 'small', verses: ['a'] }, { id: 'large', verses: ['b', 'c', 'd'] }];
    sections.forEach((section, categoryIndex) => {
        section.verses.forEach((verse, verseIndex) => {
            const bounds = [];
            const selected = selectRandomPromise(sections, bound => {
                bounds.push(bound);
                return bounds.length === 1 ? categoryIndex : verseIndex;
            });
            assert.deepEqual(bounds, [2, section.verses.length]);
            assert.deepEqual(selected, { section, verse });
        });
    });
});

test('empty or malformed categories are excluded', () => {
    const section = { id: 'populated', verses: ['a'] };
    const selected = selectRandomPromise([{ verses: [] }, {}, section], bound => {
        assert.equal(bound, 1);
        return 0;
    });
    assert.deepEqual(selected, { section, verse: 'a' });
    assert.equal(selectRandomPromise([]), null);
    assert.equal(selectRandomPromise([{ verses: [] }]), null);
});