/**
 * TTS-378 step 0: the fixed texts every parity test cuts.
 *
 * The same file lives in Free and Pro (tests/parity/texts.mjs) so both cutters
 * are pinned against the same input. Never edit a text: add a new one, or the
 * recorded cuts no longer describe today's behaviour.
 */

const latinSentence = 'The quick brown fox jumps over the lazy dog, then rests in the shade. ';
const questions = 'Is this the right place? Yes, it is! Read on. ';

export const PARITY_TEXTS = {
    latin: latinSentence.repeat(40) + questions.repeat(10),
    cjk: '今日はいい天気です。散歩に行きましょう！どこへ行きますか？公園へ行きます；そこで休みます。'.repeat(40),
    devanagari: 'यह एक परीक्षण वाक्य है। हम हिंदी में पढ़ रहे हैं। क्या आप सुन सकते हैं? '.repeat(40),
    bengali: 'আমি বাংলায় গান গাই। আমার সোনার বাংলা, আমি তোমায় ভালোবাসি। '.repeat(40),
    arabic: 'هذه جملة للاختبار. هل تسمعني؟ نعم، أسمعك جيدا۔ '.repeat(40),
    emoji: 'Good morning 🌅! Coffee ☕ is ready. Family 👨‍👩‍👧‍👦 time 🎉 starts now. '.repeat(40),
    longSentence: Array.from({ length: 700 }, (_, n) => 'word' + n).join(' '),
    noSpaces: 'x'.repeat(3200),
    over5000: (latinSentence + 'Second clause: yes; third (aside) part. ').repeat(60),
    // TTS-378 F5: one sentence end (or one clause end) early in the first
    // window, then only words. They pin the "sentence end or last word" ratio
    // of both cutters: Free takes a sentence end past half the window
    // (size * 0.5); Pro takes a sentence end, then a clause end, past 30%
    // (charlen * 0.3). The ends sit at 180 and 220 characters: 45% and 55% of
    // Free's 400, 30% and 37% of Pro's 600, so a ratio moved either way
    // changes a cut.
    ratioEarly: sentenceOf(180) + wordsAfter(2400),
    ratioLate: sentenceOf(220) + wordsAfter(2400),
    clauseEarly: sentenceOf(180).replace(/\. $/, ', ') + wordsAfter(2400),
    clauseLate: sentenceOf(220).replace(/\. $/, ', ') + wordsAfter(2400),
};

/** A sentence of exactly `length` characters, ending in ". ". */
function sentenceOf(length) {
    let text = 'Opening';
    while (text.length < length - 2) {
        text += ' a';
    }
    // No space before the full stop: "… a a." not "… a .".
    return text.slice(0, length - 3).replace(/ $/, 'a') + 'a. ';
}

/** About `length` characters of words with no punctuation at all. */
function wordsAfter(length) {
    const words = [];
    for (let n = 0; words.join(' ').length < length; n++) {
        words.push('plain' + n);
    }
    return words.join(' ');
}
