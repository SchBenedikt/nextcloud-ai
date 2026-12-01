const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')

// Minimal DOM stub: buildConfirmForm only needs createElement, append/appendChild,
// style, classList and value/checked/textContent.
function makeElement(tag) {
	const el = {
		tagName: tag,
		children: [],
		style: {},
		className: '',
		_value: '',
		checked: false,
		_text: '',
		classList: { toggle() {}, add() {}, remove() {} },
		appendChild(child) { el.children.push(child); el.lastChild = child; return child },
		append(...nodes) { nodes.forEach((node) => el.appendChild(node)) },
		addEventListener() {},
	}
	Object.defineProperty(el, 'value', { get() { return el._value }, set(v) { el._value = v } })
	Object.defineProperty(el, 'textContent', { get() { return el._text }, set(v) { el._text = v } })
	return el
}

const documentStub = {
	createElement: (tag) => makeElement(tag),
	head: { querySelector: () => null },
}

const source = fs.readFileSync(`${__dirname}/../src/lib/confirmForms.js`, 'utf8')
	.replace(/^import .*$/gm, '')
	.replace(/^export /gm, '')
const ctx = vm.createContext({ document: documentStub, t: (key) => key, JSON, String, Number, Array, Object, Boolean })
vm.runInContext(source + '\nthis.buildConfirmForm = buildConfirmForm', ctx)

test('run_terminal_sequence parses newline-separated commands (LF, CRLF, empty lines)', () => {
	for (const [input, expected] of [
		['echo one\necho two', ['echo one', 'echo two']],
		['echo one\r\necho two\r\n', ['echo one', 'echo two']],
		['echo one\n\n  \necho two\n', ['echo one', 'echo two']],
		['echo one', ['echo one']],
	]) {
		const form = ctx.buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: input } })
		assert.equal(JSON.stringify(form.getArguments().commands), JSON.stringify(expected))
	}
})

test('run_terminal_sequence still accepts a JSON string array', () => {
	const form = ctx.buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: '["ls -la", "pwd"]' } })
	assert.equal(JSON.stringify(form.getArguments().commands), JSON.stringify(['ls -la', 'pwd']))
	const prefilled = ctx.buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: ['ls', 'pwd'] } })
	assert.equal(JSON.stringify(prefilled.getArguments().commands), JSON.stringify(['ls', 'pwd']))
})

test('create_file preserves significant whitespace in content', () => {
	const content = '  indented first line\nsecond line\n\n'
	const form = ctx.buildConfirmForm({ name: 'create_file', arguments: { path: 'notes/a.txt', content } })
	const args = form.getArguments()
	assert.equal(args.content, content)
	assert.equal(args.path, 'notes/a.txt')
	assert.equal(form.validate(), true)
})

test('create_note preserves significant whitespace in content', () => {
	const content = '\nleading newline\ntrailing spaces   \n'
	const form = ctx.buildConfirmForm({ name: 'create_note', arguments: { title: 'T', content } })
	assert.equal(form.getArguments().content, content)
})

test('whitespace-only required content still fails validation', () => {
	const form = ctx.buildConfirmForm({ name: 'create_file', arguments: { path: 'a.txt', content: '   \n  ' } })
	assert.equal(form.validate(), false)
})
