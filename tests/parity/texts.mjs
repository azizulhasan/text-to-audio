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
};
