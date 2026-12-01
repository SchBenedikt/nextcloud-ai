// A single NDJSON frame must stay well below this bound; a stream that
// never delivers a newline (or one giant event) is rejected instead of
// growing browser memory without limit. Valid chat events are far smaller.
const MAX_FRAME_CHARS = 4 * 1024 * 1024

/** Decode streaming chat events across arbitrary UTF-8/network boundaries. */
export async function readNdjson(body, onEvent, { maxFrameChars = MAX_FRAME_CHARS } = {}) {
	const reader = body.getReader()
	const decoder = new TextDecoder()
	let buffer = ''
	const emit = (line) => {
		if (line.length > maxFrameChars) throw new Error('Chat stream event exceeds the maximum frame size.')
		if (!line.trim()) return
		let event
		try {
			event = JSON.parse(line)
		} catch (error) {
			// A malformed line should not discard the valid events that follow it.
			// Keep the warning local to the stream and continue decoding.
			console.warn('Ignoring malformed chat stream event', error)
			return
		}
		if (!event || typeof event !== 'object' || Array.isArray(event)) {
			console.warn('Ignoring invalid chat stream event')
			return
		}
		onEvent(event)
	}
	try {
		while (true) {
			const { done, value } = await reader.read()
			buffer += done ? decoder.decode() : decoder.decode(value, { stream: true })
			let newline
			while ((newline = buffer.indexOf('\n')) !== -1) {
				emit(buffer.slice(0, newline))
				buffer = buffer.slice(newline + 1)
			}
			if (buffer.length > maxFrameChars) {
				throw new Error('Chat stream event exceeds the maximum frame size.')
			}
			if (done) {
				emit(buffer)
				return
			}
		}
	} catch (error) {
		try { await reader.cancel() } catch (_) { /* preserve original failure */ }
		throw error
	} finally {
		reader.releaseLock()
	}
}
