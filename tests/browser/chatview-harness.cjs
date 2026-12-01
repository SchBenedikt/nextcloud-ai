const path = require('node:path')
const fs = require('node:fs/promises')

const root = path.resolve(__dirname, '../..')
const bundlePath = path.join(root, 'node_modules/.cache/eva-ai-browser/chatview.js')

function html() {
  return `<!doctype html><html lang="en"><head>
    <meta charset="utf-8">
    <meta name="eva-ai-api" content="/apps/eva_ai/api">
    <meta name="eva-ai-stream" content="/apps/eva_ai/api/streamChat">
    <meta name="requesttoken" content="test-token">
    <meta name="eva-ai-display-name" content="Alice Example">
  </head><body><main id="chat-root"></main><script>
    window.__calls = []
    window.__generatedImages = [
      { id: 11, name: 'eva-generated-1.png', mime: 'image/png', previewUrl: '/preview/11', downloadUrl: '/download/11' },
      { id: 12, name: 'eva-generated-2.webp', mime: 'image/webp', previewUrl: '/preview/12', downloadUrl: '/download/12' }
    ]
    window.fetch = async function (url, options) {
      const method = options && options.method || 'GET'
      let body = null
      try { body = options && options.body ? JSON.parse(options.body) : null } catch (_) {}
      window.__calls.push({ url: String(url), method, body })
      const path = String(url)
      let data = {}
      if (path.endsWith('/settings') && method === 'GET') data = window.__evaAiSettings || {}
      else if (path.endsWith('/models') && method === 'GET') data = { provider: 'ollama', chat: 'gemma4:cloud', models: ['gemma4:cloud', 'llama3.2:latest'], roles: { 'gemma4:cloud': { roles: ['chat'] }, 'llama3.2:latest': { roles: ['chat'] } } }
      else if (path.endsWith('/images') && method === 'GET') data = { images: window.__generatedImages }
      else if (path.endsWith('/images/generate') && method === 'POST') data = { images: window.__generatedImages }
      else if (path.endsWith('/chats') && method === 'POST') data = { id: 'generated-test-chat', rev: 1 }
      else if (path.endsWith('/turns') && method === 'POST') {
        if (!body || typeof body.requestId !== 'string' || !/^[A-Za-z0-9_-]{16,128}$/.test(body.requestId) || !Number.isSafeInteger(body.expectedRev)) {
          return new Response(JSON.stringify({ error: 'Invalid turn receipt' }), { status: 400, headers: { 'Content-Type': 'application/json' } })
        }
        data = { ok: true, rev: body.expectedRev + 2 }
      }
      else if (path.endsWith('/backgroundChat') && method === 'GET') data = { items: [] }
      else if (path.endsWith('/streamChat') && method === 'POST') {
        return new Response('{"type":"done","answer":"A test answer","model":"gpt-test","sources":[],"followups":[]}\\n', {
          status: 200,
          headers: { 'Content-Type': 'application/x-ndjson' }
        })
      }
      return new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }
  </script><style>html,body{margin:0;min-height:100%;}#chat-root{height:100vh;min-height:0}</style></body></html>`
}

// API responses for the axios-based lib/api.js client (XHR), which bypasses
// the page's window.fetch mock. Specs set per-endpoint payloads before
// opening the view; unknown endpoints get an empty OCS data object.
let apiOverrides = {}
function setChatViewApi(overrides) {
  apiOverrides = overrides || {}
}

async function openChatView(page) {
  page.on('pageerror', (error) => console.error('[chatview pageerror]', error))
  await page.route('http://127.0.0.1:4173/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname
    if (pathname === '/harness') {
      await route.fulfill({ body: html(), contentType: 'text/html' })
      return
    }
    const apiMarker = '/apps/eva_ai/api/'
    const apiIndex = pathname.indexOf(apiMarker)
    if (apiIndex !== -1) {
      const key = pathname.slice(apiIndex + apiMarker.length)
      const data = Object.prototype.hasOwnProperty.call(apiOverrides, key) ? apiOverrides[key] : {}
      await route.fulfill({
        body: JSON.stringify({ ocs: { meta: { status: 'ok', statuscode: 100, statusstring: 'OK', message: 'OK' }, data } }),
        contentType: 'application/json',
      })
      return
    }
    const name = path.basename(pathname)
    try {
      const body = await fs.readFile(path.join(path.dirname(bundlePath), name))
      await route.fulfill({ body, contentType: name.endsWith('.js') ? 'text/javascript' : 'application/octet-stream' })
    } catch (_) {
      await route.fulfill({ status: 404, body: 'Not found' })
    }
  })
  await page.goto('http://127.0.0.1:4173/harness')
  await page.addScriptTag({ url: 'http://127.0.0.1:4173/chatview.js' })
  await page.waitForSelector('.head .chat-actions')
}

module.exports = { openChatView, setChatViewApi }
