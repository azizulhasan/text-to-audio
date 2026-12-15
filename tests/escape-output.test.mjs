// TTS-404: Plugin Check (WordPress.Security.EscapeOutput.OutputNotEscaped) must
// find nothing to report in the bundled AtlasAiDev tracker library and in
// TTA_Notices. This test catches the same patterns without WordPress, so a
// regression fails `npm test` before it reaches a Plugin Check run.
// The markup itself is locked by tests/tracker-escape-output-test.php.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const root = new URL('../', import.meta.url);
const read = (path) => readFileSync(new URL(path, root), 'utf8');

const FILES = [
	'libs/AtlasAiDev/Insights.php',
	'libs/AtlasAiDev/Promotions.php',
	'libs/AtlasAiDev/Client.php',
	'includes/TTA_Notices.php',
];

// An echo/print whose first value is a variable, a concatenation with one, or a
// function that is not an escaping function.
const ESCAPERS = [
	'esc_html', 'esc_attr', 'esc_url', 'esc_js', 'esc_textarea', 'esc_xml',
	'esc_html__', 'esc_attr__', 'esc_html_x', 'esc_attr_x',
	'wp_kses', 'wp_kses_post', 'wp_kses_data', 'wp_json_encode', 'absint', 'intval',
];

// Split an expression on a top-level separator (outside strings and
// parentheses): "." for concatenation, "?" / ":" for a ternary.
function splitTop(expr, sep) {
	const parts = [];
	let depth = 0;
	let quote = null;
	let start = 0;
	for (let i = 0; i < expr.length; i++) {
		const c = expr[i];
		if (quote) {
			if (c === '\\') i++;
			else if (c === quote) quote = null;
			continue;
		}
		if (c === "'" || c === '"') quote = c;
		else if (c === '(' || c === '[') depth++;
		else if (c === ')' || c === ']') depth--;
		else if (c === sep && depth === 0) {
			parts.push(expr.slice(start, i).trim());
			start = i + 1;
		}
	}
	parts.push(expr.slice(start).trim());
	return parts;
}

const isLiteral = (part) => /^(['"])(?:\\[\s\S]|(?!\1)[\s\S])*\1$/.test(part);
const isEscaped = (part) => {
	const call = part.match(/^\\?([a-z_]+)\s*\(/i);
	return Boolean(call && ESCAPERS.includes(call[1]));
};

// Is the printed value safe? Literals and escaping calls, joined by "." or
// chosen by a ternary, are; anything else (a bare variable, a method call) is not.
function isSafe(expr) {
	const ternary = splitTop(expr, '?');
	if (ternary.length === 2) return splitTop(ternary[1], ':').every(isSafe);
	return splitTop(expr, '.').every((part) => isLiteral(part) || isEscaped(part));
}

// The statement after echo/print, up to the first ; or ?> outside a string.
function statementAfter(source, from) {
	let quote = null;
	for (let i = from; i < source.length; i++) {
		const c = source[i];
		if (quote) {
			if (c === '\\') i++;
			else if (c === quote) quote = null;
			continue;
		}
		if (c === "'" || c === '"') quote = c;
		else if (c === ';') return source.slice(from, i);
		else if (c === '?' && source[i + 1] === '>') return source.slice(from, i);
	}
	return source.slice(from);
}

function unescapedEchoes(source) {
	const found = [];
	const lines = source.split('\n');
	const re = /\b(echo|print)\s+/g;
	let m;
	while ((m = re.exec(source))) {
		const lineNo = source.slice(0, m.index).split('\n').length;
		const line = lines[lineNo - 1];
		// Only a NARROW ignore that names the sniff and says why counts; a blanket
		// "// phpcs:ignore" hides the line from review and is itself reported.
		const stmt = statementAfter(source, m.index + m[0].length);
		const tail = source.slice(m.index, m.index + m[0].length + stmt.length + 140).split('?>')[0];
		if (/phpcs:ignore\s+WordPress\.Security\.EscapeOutput\.OutputNotEscaped\s+--\s+\S/.test(tail)) continue;
		if (!isSafe(stmt.trim())) found.push(`${lineNo}: ${line.trim()}`);
	}
	return found;
}

// printf()/vprintf() with a variable format string prints whatever that variable
// holds; Plugin Check reports it. Use echo + an escaping function instead.
function variableFormatPrintf(source) {
	const found = [];
	source.split('\n').forEach((line, i) => {
		if (/\b(printf|vprintf)\s*\(\s*\$/.test(line)) found.push(`${i + 1}: ${line.trim()}`);
	});
	return found;
}

for (const file of FILES) {
	test(`${file}: every echo/print is escaped`, () => {
		assert.deepEqual(unescapedEchoes(read(file)), []);
	});
	test(`${file}: no printf() with a variable format string`, () => {
		assert.deepEqual(variableFormatPrintf(read(file)), []);
	});
}

test('escape helpers stay identical for the tracker prefix (markup unchanged)', () => {
	// esc_attr()/esc_js() change nothing for a plain slug, which is why escaping
	// the prefix leaves the rendered HTML, CSS and JS byte for byte the same.
	const prefix = read('libs/AtlasAiDev/Client.php').match(/const PLUGIN_PREFIX\s*=\s*'([^']+)'/)[1];
	assert.match(prefix, /^[a-z0-9_-]+$/);
});
