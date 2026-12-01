const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const source = fs.readFileSync(`${__dirname}/../src/lib/api.js`, 'utf8')
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')

function isolatedApi(axiosImpl) {
  const isolated = vm.createContext({
    setTimeout,
    clearTimeout,
    generateOcsUrl: value => value,
    axios: { request: axiosImpl },
  })
  vm.runInContext(source, isolated)
  return isolated
}

test('retry delay honors Retry-After seconds, dates and bounds', () => {
  const isolated = isolatedApi(async () => ({ data: {} }))
  assert.equal(isolated.retryDelayMs({ response: { headers: { 'retry-after': '3' } } }, 0), 3000)
  const dateDelay = isolated.retryDelayMs({ response: { headers: { 'retry-after': new Date(Date.now() + 5000).toUTCString() } } }, 0)
  assert.ok(dateDelay > 4000 && dateDelay <= 5000, `HTTP-date Retry-After should wait ~5s, got ${dateDelay}`)
  assert.equal(isolated.retryDelayMs({ response: { headers: { 'retry-after': '3600' } } }, 0), 10000)
  for (let i = 0; i < 25; i++) {
    const fallback = isolated.retryDelayMs({ response: { headers: { 'retry-after': 'not-a-number' } } }, 2)
    assert.ok(fallback >= 0 && fallback <= 10000, `jittered fallback out of bounds: ${fallback}`)
  }
})

test('a 429 with Retry-After: 0 retries without the fixed backoff', async () => {
  let requests = 0
  const isolated = isolatedApi(async () => {
    requests++
    if (requests === 1) {
      const error = new Error('rate limited')
      error.response = { status: 429, data: {}, headers: { 'retry-after': '0' } }
      throw error
    }
    return { data: { ocs: { data: { ok: true } } } }
  })
  const started = Date.now()
  const result = await isolated.api('GET', 'models')
  assert.deepEqual(result, { ok: true })
  assert.equal(requests, 2)
  // Retry-After: 0 must not wait for the ~75ms minimum jittered backoff.
  assert.ok(Date.now() - started < 60, 'Retry-After: 0 should retry almost immediately')
})

test('aborting during the retry delay sends no further request', async () => {
  let requests = 0
  const controller = new AbortController()
  const isolated = isolatedApi(async () => {
    requests++
    const error = new Error('rate limited')
    error.response = { status: 429, data: {}, headers: {} }
    throw error
  })
  const promise = isolated.api('GET', 'models', null, { signal: controller.signal })
  // Abort while the retry delay is pending, not before the first response.
  setTimeout(() => controller.abort(), 10)
  await assert.rejects(promise, error => error && error.code === 'ERR_CANCELED')
  assert.equal(requests, 1)
})

test('mutating requests are still not retried by default', async () => {
  let requests = 0
  const isolated = isolatedApi(async () => {
    requests++
    const error = new Error('server error')
    error.response = { status: 500, data: {}, headers: {} }
    throw error
  })
  await assert.rejects(isolated.api('POST', 'chat', { text: 'hi' }))
  assert.equal(requests, 1)
})
