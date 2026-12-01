const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

function loadModule() {
	let source = fs.readFileSync(path.join(__dirname, '../src/lib/prompt-history.js'), 'utf8')
	source = source.replace('export function createPromptHistory', 'function createPromptHistory') + '\nmodule.exports = { createPromptHistory }'
	const module = { exports: {} }
	vm.runInNewContext(source, { module, Math, Date, JSON, String, Number, Boolean, Object })
	return module.exports.createPromptHistory
}

function memoryStorage() {
	const data = new Map()
	return { getItem: (key) => data.get(key) ?? null, setItem: (key, value) => data.set(key, value) }
}

test('prompt history records usage, searches, favorites, categorizes and removes prompts', () => {
	const history = loadModule()(memoryStorage(), 'prompts')
	history.record('Summarize this report')
	history.record('Translate this report')
	history.record('Summarize this report')
	let prompts = history.list('summarize')
	assert.equal(prompts.length, 1)
	assert.equal(prompts[0].usageCount, 2)
	history.update(prompts[0].id, { favorite: true, category: 'Work' })
	assert.equal(history.list()[0].category, 'Work')
	assert.equal(history.list('work').length, 1)
	history.remove(prompts[0].id)
	assert.equal(history.list().length, 1)
})

test('prompt history survives malformed storage without throwing', () => {
	const storage = memoryStorage()
	storage.setItem('prompts', '{bad json')
	const history = loadModule()(storage, 'prompts')
	assert.equal(history.list().length, 0)
	history.record('A valid prompt')
	assert.equal(history.list().length, 1)
})

test('favorite prompts survive the 500-entry history limit', () => {
	const storage = memoryStorage()
	const history = loadModule()(storage, 'prompts')
	history.record('old favorite')
	const [fav] = history.list()
	history.update(fav.id, { favorite: true })
	for (let i = 0; i < 500; i++) history.record('prompt ' + i)
	const prompts = history.list()
	assert.equal(prompts.length, 500)
	assert.ok(prompts.some((item) => item.favorite && item.text === 'old favorite'))
	// Non-favorites were evicted oldest-first to make room.
	assert.equal(prompts.filter((item) => !item.favorite).length, 499)
})

test('history stays bounded when every prompt is a favorite', () => {
	const storage = memoryStorage()
	const history = loadModule()(storage, 'prompts')
	for (let i = 0; i < 510; i++) {
		history.record('fav ' + i)
		const entry = history.list().find((item) => item.text === 'fav ' + i)
		if (entry) history.update(entry.id, { favorite: true })
	}
	const stored = JSON.parse(storage.getItem('prompts'))
	assert.equal(stored.length, 500)
	assert.ok(stored.every((item) => item.favorite))
	// Once 500 favorites fill the history, further non-favorite records
	// cannot evict a pinned favorite and are not stored.
	assert.ok(stored.some((item) => item.text === 'fav 0'))
	assert.ok(!stored.some((item) => item.text === 'fav 509'))
})
