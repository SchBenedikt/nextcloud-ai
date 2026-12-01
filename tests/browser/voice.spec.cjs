// Issue #991: the chat composer exposes browser speech recognition only when
// the user and the instance admin opted in, explains the privacy impact
// before first use, and degrades accessibly when the browser lacks support
// or the microphone permission is denied.
const { test, expect } = require('@playwright/test')
const { openChatView, setChatViewApi } = require('./chatview-harness.cjs')

const ENABLED = { voice_input_enabled: '1', voice_input_available: '1' }

async function openWithVoice(page, { settings = ENABLED, fakeRecognition = true, recognitionClass } = {}) {
	setChatViewApi({ settings })
	await page.addInitScript((config) => {
		window.__recognitions = []
		const Recognition = config.recognitionClass === 'denied'
			? class {
				constructor() { window.__recognitions.push(this) }
				start() {
					const error = new Error('denied')
					error.name = 'NotAllowedError'
					throw error
				}
				stop() {}
				abort() {}
			}
			: config.fakeRecognition
				? class {
					constructor() { window.__recognitions.push(this) }
					start() { this.onstart?.() }
					stop() { this.onend?.() }
					abort() { this.onend?.() }
				}
				: undefined
		window.SpeechRecognition = Recognition
		window.webkitSpeechRecognition = Recognition
	}, { settings, fakeRecognition, recognitionClass })
	await openChatView(page)
}

test('voice input shows a privacy note, dictates into the composer and exposes recording state', async ({ page }) => {
	await openWithVoice(page)
	const mic = page.locator('.chat-composer__mic')
	await expect(mic).toBeVisible()
	await expect(mic).toBeEnabled()
	// Privacy guidance is visible before the microphone is ever activated.
	await expect(page.locator('.chat-composer__voice')).toContainText('speech recognition')

	await mic.click()
	await expect(mic).toHaveAttribute('aria-pressed', 'true')
	await expect(mic).toHaveAttribute('aria-label', 'Stop voice input')
	await expect(page.locator('.chat-composer__voice')).toContainText('Listening')
	await expect(page.locator('.chat-composer__voice-cancel')).toBeVisible()

	await page.evaluate(() => {
		const recognition = window.__recognitions[window.__recognitions.length - 1]
		recognition.onresult({
			resultIndex: 0,
			results: [{ isFinal: true, 0: { transcript: 'Hello world' } }],
		})
		recognition.onend?.()
	})
	await expect(page.locator('#chatinput')).toHaveValue('Hello world')
	await expect(mic).toHaveAttribute('aria-pressed', 'false')
})

test('voice input explains unsupported browsers instead of showing a dead control', async ({ page }) => {
	await openWithVoice(page, { fakeRecognition: false })
	await expect(page.locator('.chat-composer__mic')).toHaveCount(0)
	await expect(page.locator('.chat-composer__voice')).toContainText('not supported in this browser')
	// The composer itself stays fully usable as the fallback.
	await expect(page.locator('#chatinput')).toBeEnabled()
})

test('voice input reports denied microphone permission with an accessible fallback', async ({ page }) => {
	await openWithVoice(page, { recognitionClass: 'denied' })
	const mic = page.locator('.chat-composer__mic')
	await expect(mic).toBeVisible()
	await mic.click()
	const notice = page.locator('.chat-composer__voice')
	await expect(notice).toContainText('permission was denied')
	await expect(notice).toHaveAttribute('role', 'alert')
	await expect(page.locator('#chatinput')).toBeEnabled()
})

test('voice input stays hidden unless both user and admin opt in', async ({ page }) => {
	await openWithVoice(page, { settings: {} })
	await expect(page.locator('.chat-composer__mic')).toHaveCount(0)
	await expect(page.locator('.chat-composer__voice')).toHaveCount(0)
})
