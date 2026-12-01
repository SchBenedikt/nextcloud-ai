import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const MAX_RETRY_DELAY_MS = 10000

/**
 * Delay before the next attempt. A server-supplied Retry-After header wins
 * (seconds or HTTP date, bounded); otherwise a jittered linear backoff keeps
 * retries from synchronizing across clients.
 */
function retryDelayMs(error, attempt) {
	const headers = error?.response?.headers || {}
	const retryAfter = headers['retry-after'] ?? (typeof headers.get === 'function' ? headers.get('retry-after') : undefined)
	if (retryAfter !== undefined && retryAfter !== null && retryAfter !== '') {
		const seconds = Number(retryAfter)
		if (Number.isFinite(seconds) && seconds >= 0) {
			return Math.min(seconds * 1000, MAX_RETRY_DELAY_MS)
		}
		const date = Date.parse(String(retryAfter))
		if (Number.isFinite(date)) {
			return Math.min(Math.max(0, date - Date.now()), MAX_RETRY_DELAY_MS)
		}
	}
	const base = 150 * (attempt + 1)
	return Math.min(Math.round(base * (0.5 + Math.random() * 0.5)), MAX_RETRY_DELAY_MS)
}

function abortError(signal) {
	const reason = signal && signal.reason
	if (reason instanceof Error && reason.code === 'ERR_CANCELED') return reason
	const error = new Error((reason && reason.message) || 'The request was aborted.')
	error.name = (reason && reason.name) || 'CanceledError'
	error.code = 'ERR_CANCELED'
	return error
}

/** Sleep that rejects as soon as the caller's signal aborts. */
function waitForRetry(ms, signal) {
	return new Promise((resolve, reject) => {
		if (signal?.aborted) {
			reject(abortError(signal))
			return
		}
		const timer = setTimeout(() => {
			signal?.removeEventListener?.('abort', onAbort)
			resolve()
		}, ms)
		const onAbort = () => {
			clearTimeout(timer)
			reject(abortError(signal))
		}
		signal?.addEventListener?.('abort', onAbort, { once: true })
	})
}

/**
 * Wraps the OCS JSON API used by the backend (same contract as before).
 * Uses the standard Nextcloud axios client, which automatically sends the
 * CSRF requesttoken and the OCS-APIRequest header, exactly like core apps.
 * Unwraps the ocs envelope and returns the data object.
 */
export async function api(method, path, data, options = {}) {
	const normalizedPath = String(path || '').replace(/^\/+/, '')
	const url = generateOcsUrl('/apps/eva_ai/api/' + normalizedPath)
	const cfg = {
		method,
		url,
		timeout: normalizedPath.toLowerCase().includes('chat') ? 60000 : 30000,
		...(options && typeof options === 'object' ? options : {}),
	}
	if (method === 'GET' && data !== undefined && data !== null) {
		cfg.params = data
	} else if (method !== 'GET' && data !== undefined) {
		cfg.data = data
	}
	const maxRetries = Number.isInteger(options?.retries)
		? Math.max(0, Math.min(3, options.retries))
		: (method === 'GET' || method === 'HEAD' ? 2 : 0)
	let res
	let lastError
	for (let attempt = 0; attempt <= maxRetries; attempt++) {
		try {
			res = await axios.request(cfg)
			break
		} catch (error) {
			if (cfg.signal?.aborted || error?.code === 'ERR_CANCELED') throw error
			lastError = error
			const status = Number(error?.response?.status || 0)
			const retryable = status === 408 || status === 429 || status >= 500 || !error?.response
			if (!retryable || attempt >= maxRetries) throw error
			await waitForRetry(retryDelayMs(error, attempt), cfg.signal)
		}
	}
	if (!res) throw lastError || new Error('API request failed')
	const body = res && res.data
	const ocsStatus = Number(body?.ocs?.meta?.statuscode)
	if (Number.isFinite(ocsStatus) && ocsStatus >= 400) {
		const error = new Error(body?.ocs?.meta?.message || body?.ocs?.message || 'OCS request failed')
		error.response = { status: ocsStatus, data: body }
		throw error
	}
	if (body && body.ocs && typeof body.ocs.data !== 'undefined') {
		return body.ocs.data
	}
	return body
}

/** Extracts a human-readable error from any thrown value (axios or other). */
export function errMsg(e) {
	if (e && e.response) {
		const data = e.response.data
		const status = Number(e.response.status || 0)
		let detail = ''
		try {
			const payload = data?.ocs?.data ?? data
			const apiError = payload?.error
			const validationErrors = Array.isArray(payload?.validationErrors)
				? payload.validationErrors.filter(value => typeof value === 'string' && value.trim()).slice(0, 5)
				: []
			detail = validationErrors.join(' ')
				|| data?.ocs?.data?.message
				|| (typeof apiError === 'object' ? apiError?.message : '')
				|| data?.ocs?.message
				|| data?.message
				|| (typeof apiError === 'string' ? apiError : '')
				|| ''
		} catch (_) { /* ignore */ }
		if (!detail && typeof data === 'string' && !/^\s*</.test(data)) detail = data
		detail = String(detail || '').replace(/\s+/g, ' ').trim().slice(0, 240)
		if (!detail || /<!doctype\s+html|<html[\s>]/i.test(detail)) {
			if (status === 408 || status === 504) detail = 'The AI service took too long to respond. Please retry; if this continues, check the configured provider and gateway timeout.'
			else if (status >= 500) detail = 'The AI service is temporarily unavailable. Please retry shortly.'
		}
		return String(status || 'HTTP error') + (detail ? ' ' + detail : '')
	}
	return e && e.message ? String(e.message).replace(/\s+/g, ' ').trim().slice(0, 240) : String(e)
}

/** Escapes a string for safe injection in raw HTML. */
export function esc(s) {
	return String(s || '').replace(/[&<>"']/g, (c) => ({
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#39;',
	}[c]))
}
