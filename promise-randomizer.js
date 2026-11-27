function selectRandomPromise(sections, nextIndex = size => Math.floor(Math.random() * size)) {
    const eligible = sections.filter(section => Array.isArray(section.verses) && section.verses.length > 0);
    if (eligible.length === 0) return null;
    const section = eligible[nextIndex(eligible.length)];
    return { section, verse: section.verses[nextIndex(section.verses.length)] };
}

module.exports = { selectRandomPromise };