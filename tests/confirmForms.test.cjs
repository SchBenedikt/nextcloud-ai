'use strict'

// Confirmation-form regressions for the calendar batch:
//   #998 update_calendar_event must keep datetime controls intact (no split)
//   #999 explicit UTC offsets must survive review/approve untouched or edited
//   #1006 fields the model never supplied must stay absent (no implicit clears)
//   #1011 recurring occurrence ids carry an explicit "#occ=" scope fragment

const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')

class El {
	constructor(tag) {
		this.tagName = tag
		this.children = []
		this.style = {}
		this.classList = { toggle() {} }
		this.listeners = {}
		this.value = ''
		this.checked = false
		this._text = ''
		this._html = ''
	}
	append(...nodes) {
		for (const n of nodes) {
			if (typeof n === 'string') this._text += n
			else { n.parent = this; this.children.push(n) }
		}
	}
	appendChild(n) { this.append(n); return n }
	get lastChild() { return this.children[this.children.length - 1] }
	addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn) }
	dispatch(ev) { (this.listeners[ev] || []).slice().forEach((f) => f({ target: this })) }
	set textContent(v) { this._text = String(v) }
	get textContent() { return this._text }
	set innerHTML(v) { this._html = String(v) }
	get innerHTML() { return this._html }
}

function loadConfirmForms() {
	const source = fs.readFileSync(`${__dirname}/../src/lib/confirmForms.js`, 'utf8')
		.replace(/^import .+$/gm, '')
		.replace(/^export /gm, '')
	const sandbox = {
		document: {
			createElement: (tag) => new El(tag),
			head: { querySelector: () => null },
		},
		fetch: () => Promise.reject(new Error('no fetch in tests')),
		t: (s) => s,
		console,
	}
	vm.runInNewContext(source + '\n;globalThis.__cf = { buildConfirmForm }', sandbox)
	return sandbox.__cf ? sandbox.__cf.buildConfirmForm : vm.runInNewContext('buildConfirmForm', sandbox)
}

const buildConfirmForm = loadConfirmForms()

function controlFor(form, labelStart) {
	for (const row of form.element.children) {
		const cap = row.children.find((c) => c.tagName === 'span')
		if (cap && String(cap.textContent).startsWith(labelStart)) {
			return row.children.find((c) => ['input', 'textarea', 'select'].includes(c.tagName))
		}
	}
	return null
}

function edit(control, value) {
	control.value = value
	control.dispatch('input')
}

test('#998 update_calendar_event keeps ISO start/end intact without edits', () => {
	const form = buildConfirmForm({
		name: 'update_calendar_event',
		arguments: {
			event_id: 'personal/ev.ics',
			summary: 'Review',
			start: '2030-07-01T10:00:00Z',
			end: '2030-07-01T11:30:00Z',
		},
	})
	const args = form.getArguments()
	assert.equal(args.start, '2030-07-01T10:00:00Z')
	assert.equal(args.end, '2030-07-01T11:30:00Z')
	assert.equal(args.start_time, undefined)
	assert.equal(args.end_time, undefined)
})

test('#999 untouched datetime fields return the original value verbatim', () => {
	for (const original of [
		'2030-07-01T10:00:00+05:30',
		'2030-07-01T10:00:45-08:00',
		'2030-07-01T10:00:00Z',
		'morgen 10:00',
	]) {
		const form = buildConfirmForm({
			name: 'update_calendar_event',
			arguments: { event_id: 'personal/ev.ics', start: original },
		})
		assert.equal(form.getArguments().start, original, original)
	}
})

test('#999 edited datetime keeps the explicit offset', () => {
	const form = buildConfirmForm({
		name: 'update_calendar_event',
		arguments: { event_id: 'personal/ev.ics', start: '2030-07-01T10:00:00+05:30' },
	})
	edit(controlFor(form, 'Start'), '2030-07-01T12:30')
	assert.equal(form.getArguments().start, '2030-07-01T12:30+05:30')
})

test('#999 edited datetime without offset stays naive local', () => {
	const form = buildConfirmForm({
		name: 'update_calendar_event',
		arguments: { event_id: 'personal/ev.ics', start: '2030-07-01T10:00:00' },
	})
	edit(controlFor(form, 'Start'), '2030-07-01T12:30')
	assert.equal(form.getArguments().start, '2030-07-01T12:30')
})

test('#1006 absent optional fields are not sent as empty clears', () => {
	const form = buildConfirmForm({
		name: 'update_calendar_event',
		arguments: { event_id: 'personal/ev.ics', summary: 'Renamed' },
	})
	const args = form.getArguments()
	assert.equal(args.summary, 'Renamed')
	for (const key of ['location', 'description', 'categories', 'reminder_minutes', 'start', 'end']) {
		assert.equal(key in args, false, key + ' must stay absent')
	}
})

test('#1006 explicitly cleared fields are still sent as empty', () => {
	const form = buildConfirmForm({
		name: 'update_calendar_event',
		arguments: { event_id: 'personal/ev.ics', location: 'Room 4' },
	})
	const control = controlFor(form, 'Location')
	edit(control, '')
	const args = form.getArguments()
	assert.equal('location' in args, true)
	assert.equal(args.location, '')
})

test('create_calendar_event round-trips date, time, seconds and offset', () => {
	const form = buildConfirmForm({
		name: 'create_calendar_event',
		arguments: {
			summary: 'Sync',
			start: '2030-07-01T10:00:45+02:00',
			end: '2030-07-01T11:00:00Z',
		},
	})
	const args = form.getArguments()
	assert.equal(args.start, '2030-07-01 10:00:45+02:00')
	assert.equal(args.end, '2030-07-01 11:00:00Z')
	assert.equal(args.start_time, undefined)
	assert.equal(args.end_time, undefined)
})

test('create_calendar_event edited time keeps the original offset', () => {
	const form = buildConfirmForm({
		name: 'create_calendar_event',
		arguments: { summary: 'Sync', start: '2030-07-01T10:00:00-05:00' },
	})
	edit(controlFor(form, 'Start time'), '14:15')
	const args = form.getArguments()
	assert.equal(args.start, '2030-07-01 14:15-05:00')
})

test('create_calendar_event absent optionals stay absent', () => {
	const form = buildConfirmForm({
		name: 'create_calendar_event',
		arguments: { summary: 'Sync', start: '2030-07-01' },
	})
	const args = form.getArguments()
	for (const key of ['end', 'end_time', 'location', 'description', 'categories', 'reminder_minutes', 'duration_minutes']) {
		assert.equal(key in args, false, key + ' must stay absent')
	}
	assert.equal(args.start, '2030-07-01')
})

test('run_terminal_sequence parses newline-separated commands (LF, CRLF, empty lines)', () => {
	for (const [input, expected] of [
		['echo one\necho two', ['echo one', 'echo two']],
		['echo one\r\necho two\r\n', ['echo one', 'echo two']],
		['echo one\n\n  \necho two\n', ['echo one', 'echo two']],
		['echo one', ['echo one']],
	]) {
		const form = buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: input } })
		assert.equal(JSON.stringify(form.getArguments().commands), JSON.stringify(expected))
	}
})

test('run_terminal_sequence still accepts a JSON string array', () => {
	const form = buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: '["ls -la", "pwd"]' } })
	assert.equal(JSON.stringify(form.getArguments().commands), JSON.stringify(['ls -la', 'pwd']))
	const prefilled = buildConfirmForm({ name: 'run_terminal_sequence', arguments: { commands: ['ls', 'pwd'] } })
	assert.equal(JSON.stringify(prefilled.getArguments().commands), JSON.stringify(['ls', 'pwd']))
})

test('create_file preserves significant whitespace in content', () => {
	const content = '  indented first line\nsecond line\n\n'
	const form = buildConfirmForm({ name: 'create_file', arguments: { path: 'notes/a.txt', content } })
	const args = form.getArguments()
	assert.equal(args.content, content)
	assert.equal(args.path, 'notes/a.txt')
	assert.equal(form.validate(), true)
})

test('create_note preserves significant whitespace in content', () => {
	const content = '\nleading newline\ntrailing spaces   \n'
	const form = buildConfirmForm({ name: 'create_note', arguments: { title: 'T', content } })
	assert.equal(form.getArguments().content, content)
})

test('whitespace-only required content still fails validation', () => {
	const form = buildConfirmForm({ name: 'create_file', arguments: { path: 'a.txt', content: '   \n  ' } })
	assert.equal(form.validate(), false)
})
