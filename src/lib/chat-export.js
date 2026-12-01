import { escHtml, mdToHtml } from './chat-utils'

const xmlEscape = (value) => String(value ?? '')
	.replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '')
	.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char])

const HTTP_URL = /^https?:\/\/\S+$/i
const MAX_DOCX_LINKS = 500
const DOCX_CONTENT_WIDTH = 9360

/** Split a Markdown table row into trimmed cells (`\|` stays literal). */
function splitTableCells(line) {
	const trimmed = String(line).trim().replace(/^\|/, '').replace(/\|$/, '')
	return trimmed.split('|').map(cell => cell.trim().replace(/\\\|/g, '|'))
}

/** A delimiter row consists only of `:`, `-` and `|` with at least one dash. */
function isTableDelimiter(line) {
	const trimmed = String(line).trim()
	if (!trimmed.includes('-')) return false
	return splitTableCells(trimmed).every(cell => /^:?-+:?$/.test(cell))
}

/**
 * Parse inline Markdown into styled runs for OOXML. Runs carry text plus
 * bold/italic/code flags and an optional http(s) href; unsafe or
 * non-hyperlink destinations degrade to their visible text.
 */
function parseInlineRuns(source) {
	const runs = []
	const push = (text, format = {}) => {
		if (text) runs.push({ text: String(text), ...format })
	}
	const src = String(source ?? '')
	let i = 0
	let plain = ''
	const flush = () => { if (plain) { push(plain); plain = '' } }
	while (i < src.length) {
		const rest = src.slice(i)
		let match = rest.match(/^!\[([^\]]*)\]\(\s*([^)\s]+)(?:\s+"[^"]*")?\s*\)/)
			|| rest.match(/^\[([^\]]+)\]\(\s*([^)\s]+)(?:\s+"[^"]*")?\s*\)/)
		if (match) {
			flush()
			const label = match[1] || match[2]
			const url = match[2]
			if (HTTP_URL.test(url)) push(label, { href: url })
			else push(label + ' (' + url + ')')
			i += match[0].length
			continue
		}
		if ((match = rest.match(/^`([^`]+)`/))) {
			flush()
			push(match[1], { code: true })
			i += match[0].length
			continue
		}
		if ((match = rest.match(/^\*\*([^*]+)\*\*/) || rest.match(/^__([^_]+)__/))) {
			flush()
			for (const run of parseInlineRuns(match[1])) runs.push({ ...run, bold: true })
			i += match[0].length
			continue
		}
		if ((match = rest.match(/^\*([^*]+)\*/) || rest.match(/^_([^_]+)_/))) {
			flush()
			for (const run of parseInlineRuns(match[1])) runs.push({ ...run, italic: true })
			i += match[0].length
			continue
		}
		plain += src[i]
		i++
	}
	flush()
	return runs
}

/**
 * Split Markdown into block-level structures: headings, paragraphs, fenced
 * code, quotes, tables and (possibly nested) lists. Anything unrecognized
 * stays a plain paragraph, which is the safe fallback for unsupported
 * constructs.
 */
function markdownBlocks(markdown) {
	const blocks = []
	const lines = String(markdown).split(/\r?\n/)
	let i = 0
	const columns = (text) => String(text).replace(/\t/g, '    ').length
	while (i < lines.length) {
		const line = lines[i]
		if (/^\s*```/.test(line)) {
			const code = []
			i++
			while (i < lines.length && !/^\s*```/.test(lines[i])) { code.push(lines[i]); i++ }
			i++
			blocks.push({ type: 'code', lines: code })
			continue
		}
		if (line.includes('|') && i + 1 < lines.length && isTableDelimiter(lines[i + 1])) {
			const header = splitTableCells(line)
			const rows = []
			i += 2
			while (i < lines.length && lines[i].trim() !== '' && lines[i].includes('|')) {
				rows.push(splitTableCells(lines[i]))
				i++
			}
			blocks.push({ type: 'table', header, rows })
			continue
		}
		const heading = line.match(/^(#{1,6})\s+(.*)$/)
		if (heading) {
			blocks.push({ type: 'heading', level: heading[1].length, text: heading[2] })
			i++
			continue
		}
		if (!line.trim()) {
			blocks.push({ type: 'space' })
			i++
			continue
		}
		if (/^\s*>/.test(line)) {
			const quote = []
			while (i < lines.length && /^\s*>/.test(lines[i])) {
				quote.push(lines[i].replace(/^\s*>\s?/, ''))
				i++
			}
			blocks.push({ type: 'quote', lines: quote })
			continue
		}
		const item = line.match(/^(\s*)([-*+]|\d{1,9}[.)])[ \t]+(.*)$/)
		if (item) {
			const items = []
			// Track marker content indents so nested items keep their depth.
			const stack = []
			while (i < lines.length) {
				const current = lines[i].match(/^(\s*)([-*+]|\d{1,9}[.)])[ \t]+(.*)$/)
				if (!current) break
				const indent = columns(current[1])
				const marker = current[2]
				const gapMatch = lines[i].slice(current[1].length + marker.length).match(/^[ \t]*/)
				const gap = columns(gapMatch ? gapMatch[0] : ' ') || 1
				const contentIndent = indent + marker.length + gap
				while (stack.length && stack[stack.length - 1].contentIndent > indent) stack.pop()
				const level = Math.min(8, stack.length)
				stack.push({ indent, contentIndent })
				items.push({ level, ordered: /^\d/.test(marker), text: current[3] })
				i++
			}
			blocks.push({ type: 'list', items })
			continue
		}
		blocks.push({ type: 'paragraph', text: line })
		i++
	}
	return blocks
}

function crc32(bytes) {
	let crc = 0xffffffff
	for (const byte of bytes) {
		crc ^= byte
		for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0)
	}
	return (crc ^ 0xffffffff) >>> 0
}

/** Create a small standards-compliant, uncompressed ZIP package for a DOCX. */
function zipStore(entries) {
	const encoder = new TextEncoder()
	const chunks = []
	const central = []
	let offset = 0
	for (const [name, content] of Object.entries(entries)) {
		const nameBytes = encoder.encode(name)
		const data = content instanceof Uint8Array ? content : encoder.encode(content)
		const crc = crc32(data)
		const local = new Uint8Array(30 + nameBytes.length + data.length)
		const view = new DataView(local.buffer)
		view.setUint32(0, 0x04034b50, true); view.setUint16(4, 20, true); view.setUint16(6, 0x0800, true)
		view.setUint16(8, 0, true); view.setUint32(14, crc, true); view.setUint32(18, data.length, true); view.setUint32(22, data.length, true)
		view.setUint16(26, nameBytes.length, true); view.setUint16(28, 0, true)
		local.set(nameBytes, 30); local.set(data, 30 + nameBytes.length)
		chunks.push(local)

		const directory = new Uint8Array(46 + nameBytes.length)
		const directoryView = new DataView(directory.buffer)
		directoryView.setUint32(0, 0x02014b50, true); directoryView.setUint16(4, 20, true); directoryView.setUint16(6, 20, true)
		directoryView.setUint16(8, 0x0800, true); directoryView.setUint16(10, 0, true)
		directoryView.setUint32(16, crc, true); directoryView.setUint32(20, data.length, true); directoryView.setUint32(24, data.length, true)
		directoryView.setUint16(28, nameBytes.length, true); directoryView.setUint16(30, 0, true); directoryView.setUint16(32, 0, true)
		directoryView.setUint32(38, 0, true); directoryView.setUint32(42, offset, true)
		directory.set(nameBytes, 46); central.push(directory)
		offset += local.length
	}
	const centralSize = central.reduce((sum, chunk) => sum + chunk.length, 0)
	const end = new Uint8Array(22)
	const endView = new DataView(end.buffer)
	endView.setUint32(0, 0x06054b50, true); endView.setUint16(8, central.length, true); endView.setUint16(10, central.length, true)
	endView.setUint32(12, centralSize, true); endView.setUint32(16, offset, true)
	const output = new Uint8Array(offset + centralSize + end.length)
	let cursor = 0
	for (const chunk of [...chunks, ...central, end]) { output.set(chunk, cursor); cursor += chunk.length }
	return output
}

/** Package multiple conversations into one bounded archive. */
export function createChatArchive(chats, { format = 'md', ...options } = {}) {
	const conversations = Array.isArray(chats) ? chats : []
	if (conversations.length === 0) throw new Error('There are no conversations to export.')
	if (conversations.length > 100) throw new Error('A chat archive can contain up to 100 conversations at a time.')
	if (format === 'pdf') throw new Error('Print to PDF is available for one chat at a time; choose HTML for a batch archive.')
	const entries = {}
	const encoder = new TextEncoder()
	let totalTextBytes = 0
	const usedNames = new Set()
	conversations.forEach((chat, index) => {
		if (!chat || typeof chat.id !== 'string' || !Array.isArray(chat.messages)) throw new Error('A conversation in the archive is invalid.')
		for (const message of chat.messages) totalTextBytes += encoder.encode(String(message?.text || '')).length
		if (totalTextBytes > 50 * 1024 * 1024) throw new Error('The chat archive is larger than 50 MB.')
		const file = createChatExport(chat.messages, { ...options, format, title: chat.title || 'Eva chat export' })
		const id = chat.id.replace(/[^a-zA-Z0-9_-]/g, '_').slice(0, 80) || 'chat'
		let name = 'chat-' + id + '.' + file.extension
		for (let suffix = index + 1; usedNames.has(name); suffix++) {
			name = 'chat-' + id + '-' + suffix + '.' + file.extension
		}
		usedNames.add(name)
		entries[name] = file.content
	})
	return zipStore(entries)
}

const DOCX_HEADING_STYLES = { 1: 'Title', 2: 'Heading1', 3: 'Heading2', 4: 'Heading3', 5: 'Heading4', 6: 'Heading5' }

/**
 * Serialize styled runs to OOXML. `resolveLink(url)` returns a relationship
 * id or null when the link budget is exhausted; exhausted links degrade to
 * their visible text plus the URL.
 */
function docxRunsXml(runs, resolveLink) {
	return runs.map((run) => {
		const props = []
		if (run.bold) props.push('<w:b/>')
		if (run.italic) props.push('<w:i/>')
		if (run.code) props.push('<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/><w:sz w:val="20"/>')
		const text = '<w:t xml:space="preserve">' + xmlEscape(run.text) + '</w:t>'
		if (run.href && typeof resolveLink === 'function') {
			const relId = resolveLink(run.href)
			if (relId) {
				return '<w:hyperlink r:id="' + relId + '" w:history="1"><w:r>'
					+ '<w:rPr><w:rStyle w:val="Hyperlink"/>' + props.join('') + '</w:rPr>' + text + '</w:r></w:hyperlink>'
			}
		}
		const fallback = run.href && typeof resolveLink === 'function' ? run.text + ' (' + run.href + ')' : run.text
		const fallbackText = '<w:t xml:space="preserve">' + xmlEscape(fallback) + '</w:t>'
		const rPr = props.length ? '<w:rPr>' + props.join('') + '</w:rPr>' : ''
		return '<w:r>' + rPr + (run.href && typeof resolveLink === 'function' ? fallbackText : text) + '</w:r>'
	}).join('')
}

function docxParagraphXml(runsXml, { style = '', numPr = '' } = {}) {
	const pPr = (style || numPr)
		? '<w:pPr>' + (style ? '<w:pStyle w:val="' + style + '"/>' : '') + numPr + '</w:pPr>'
		: ''
	return '<w:p>' + pPr + runsXml + '</w:p>'
}

/** Serialize one table block into w:tbl markup with a real grid and borders. */
function docxTableXml(block, resolveLink) {
	const rows = [block.header, ...block.rows].filter(Array.isArray)
	const columns = Math.max(1, ...rows.map(row => row.length))
	const colWidth = Math.floor(DOCX_CONTENT_WIDTH / columns)
	const borders = ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']
		.map(side => '<w:' + side + ' w:val="single" w:sz="4" w:space="0" w:color="auto"/>').join('')
	const grid = Array.from({ length: columns }, () => '<w:gridCol w:w="' + colWidth + '"/>').join('')
	const cellXml = (cell, isHeader) => {
		const runs = parseInlineRuns(cell)
		if (isHeader) for (const run of runs) run.bold = true
		const inner = runs.length ? docxRunsXml(runs, resolveLink) : '<w:r><w:t xml:space="preserve"> </w:t></w:r>'
		return '<w:tc><w:tcPr><w:tcW w:w="' + colWidth + '" w:type="dxa"/></w:tcPr>'
			+ docxParagraphXml(inner) + '</w:tc>'
	}
	const rowXml = (cells, isHeader) => {
		const padded = Array.from({ length: columns }, (_, index) => cells[index] ?? '')
		const headerMark = isHeader ? '<w:trPr><w:tblHeader/></w:trPr>' : ''
		return '<w:tr>' + headerMark + padded.map(cell => cellXml(cell, isHeader)).join('') + '</w:tr>'
	}
	const bodyRows = block.rows.map(row => rowXml(row, false)).join('')
	return '<w:tbl><w:tblPr><w:tblW w:w="' + DOCX_CONTENT_WIDTH + '" w:type="dxa"/>'
		+ '<w:tblBorders>' + borders + '</w:tblBorders></w:tblPr>'
		+ '<w:tblGrid>' + grid + '</w:tblGrid>'
		+ rowXml(block.header, true) + bodyRows + '</w:tbl>'
}

function docxNumberingXml() {
	const bulletGlyphs = ['•', '◦', '▪']
	const levels = (format, textFor) => Array.from({ length: 9 }, (_, level) => {
		const indent = 360 + level * 720
		return '<w:lvl w:ilvl="' + level + '"><w:start w:val="1"/><w:numFmt w:val="' + format + '"/>'
			+ '<w:lvlText w:val="' + textFor(level) + '"/><w:lvlJc w:val="left"/>'
			+ '<w:pPr><w:ind w:left="' + indent + '" w:hanging="360"/></w:pPr></w:lvl>'
	}).join('')
	const decimalText = (level) => Array.from({ length: level + 1 }, (_, index) => '%' + (index + 1) + '.').join('')
	return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
		+ '<w:abstractNum w:abstractNumId="0">' + levels('bullet', level => bulletGlyphs[level % bulletGlyphs.length]) + '</w:abstractNum>'
		+ '<w:abstractNum w:abstractNumId="1">' + levels('decimal', decimalText) + '</w:abstractNum>'
		+ '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>'
		+ '<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
		+ '</w:numbering>'
}

function createDocx(markdown) {
	// Hyperlink relationships are collected while serializing runs; rId1 is the
	// styles part and rId2 the numbering part, so links start at rId3.
	const linkIds = new Map()
	let linkCount = 0
	const resolveLink = (url) => {
		if (linkIds.has(url)) return linkIds.get(url)
		if (linkCount >= MAX_DOCX_LINKS) return null
		linkCount++
		const id = 'rId' + (linkCount + 2)
		linkIds.set(url, id)
		return id
	}

	const body = []
	for (const block of markdownBlocks(markdown)) {
		if (block.type === 'space') { body.push('<w:p/>'); continue }
		if (block.type === 'code') {
			for (const text of block.lines) {
				body.push(docxParagraphXml('<w:r><w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/></w:rPr><w:t xml:space="preserve">' + xmlEscape(text || ' ') + '</w:t></w:r>', { style: 'CodeBlock' }))
			}
			continue
		}
		if (block.type === 'table') { body.push(docxTableXml(block, resolveLink)); continue }
		if (block.type === 'quote') {
			for (const text of block.lines) body.push(docxParagraphXml(docxRunsXml(parseInlineRuns(text), resolveLink), { style: 'Quote' }))
			continue
		}
		if (block.type === 'list') {
			for (const item of block.items) {
				const numPr = '<w:numPr><w:ilvl w:val="' + item.level + '"/><w:numId w:val="' + (item.ordered ? 2 : 1) + '"/></w:numPr>'
				body.push(docxParagraphXml(docxRunsXml(parseInlineRuns(item.text), resolveLink), { numPr }))
			}
			continue
		}
		if (block.type === 'heading') {
			body.push(docxParagraphXml(docxRunsXml(parseInlineRuns(block.text), resolveLink), { style: DOCX_HEADING_STYLES[block.level] || 'Heading2' }))
			continue
		}
		body.push(docxParagraphXml(docxRunsXml(parseInlineRuns(block.text), resolveLink)))
	}

	const rels = ['<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
		'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>']
	for (const [url, id] of linkIds) {
		rels.push('<Relationship Id="' + id + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="' + xmlEscape(url) + '" TargetMode="External"/>')
	}

	const documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body>' + body.join('') + '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr></w:body></w:document>'
	const stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style><w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:rPr><w:b/><w:sz w:val="36"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:rPr><w:b/><w:sz w:val="30"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:rPr><w:b/><w:sz w:val="26"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading3"><w:name w:val="heading 3"/><w:rPr><w:b/><w:sz w:val="23"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading4"><w:name w:val="heading 4"/><w:rPr><w:b/><w:i/><w:sz w:val="21"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading5"><w:name w:val="heading 5"/><w:rPr><w:i/><w:sz w:val="20"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="CodeBlock"><w:name w:val="Code Block"/><w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Quote"><w:name w:val="Quote"/><w:pPr><w:ind w:left="360"/></w:pPr></w:style><w:style w:type="character" w:styleId="Hyperlink"><w:name w:val="Hyperlink"/><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr></w:style></w:styles>'
	return zipStore({
		'[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/></Types>',
		'_rels/.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
		'word/document.xml': documentXml,
		'word/styles.xml': stylesXml,
		'word/numbering.xml': docxNumberingXml(),
		'word/_rels/document.xml.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' + rels.join('') + '</Relationships>',
	})
}

/** Build a downloadable or printable export from the messages currently loaded in a chat. */
export function createChatExport(messages, { format = 'md', title = 'Eva chat export', exportedAt = new Date().toISOString(), language = 'en', labels = {}, includeTimestamps = true, includeModelInfo = true, includeUserName = false, userName = '', fromDate = '', toDate = '' } = {}) {
	const boundary = (date, endOfDay) => {
		if (!date) return null
		const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date)
		if (!match) throw new Error('The export date is invalid.')
		const parts = match.slice(1).map(Number)
		const value = new Date(parts[0], parts[1] - 1, parts[2], endOfDay ? 23 : 0, endOfDay ? 59 : 0, endOfDay ? 59 : 0, endOfDay ? 999 : 0)
		if (value.getFullYear() !== parts[0] || value.getMonth() !== parts[1] - 1 || value.getDate() !== parts[2]) throw new Error('The export date is invalid.')
		return value.getTime()
	}
	const startAt = boundary(fromDate, false)
	const endAt = boundary(toDate, true)
	if (startAt !== null && endAt !== null && startAt > endAt) throw new Error('The start date must be on or before the end date.')
	const items = (Array.isArray(messages) ? messages : []).filter((message) => {
		if (startAt === null && endAt === null) return true
		const timestamp = Number(message?.createdAt)
		if (!Number.isFinite(timestamp) || timestamp <= 0) return false
		const time = timestamp < 10_000_000_000 ? timestamp * 1000 : timestamp
		return (startAt === null || time >= startAt) && (endAt === null || time <= endAt)
	})
	const roleName = (message) => {
		const name = message?.role === 'user'
			? (includeUserName && userName ? userName : (labels.you || 'You'))
			: (labels.eva || 'EVA')
		return String(name).replace(/[\r\n\u0000-\u001F\u007F]/g, ' ').slice(0, 120)
	}
	const exportedLine = labels.exportedAt ? labels.exportedAt(exportedAt) : 'Exported ' + exportedAt
	const messageText = (message) => {
		const lines = []
		const createdAt = Number(message?.createdAt)
		if (includeTimestamps && Number.isFinite(createdAt) && createdAt > 0) {
			const date = new Date(createdAt < 10_000_000_000 ? createdAt * 1000 : createdAt).toISOString()
			lines.push(labels.timestamp ? labels.timestamp(date) : 'Sent ' + date, '')
		}
		if (includeModelInfo && message?.role === 'assistant' && typeof message.model === 'string' && message.model !== '') {
			lines.push(labels.model ? labels.model(message.model) : 'Model: ' + message.model, '')
		}
		lines.push(String(message?.text || ''))
		return lines.join('\n\n')
	}
	const markdown = ['# ' + title, '', ...(includeTimestamps ? ['_' + exportedLine + '_'] : []), ...items.flatMap((message) => [
		'', '## ' + roleName(message), '', messageText(message),
	])].join('\n')
	if (format === 'docx') return { content: createDocx(markdown), mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', extension: 'docx' }
	if (format === 'md') return { content: markdown, mime: 'text/markdown;charset=utf-8', extension: 'md' }
	if (format === 'txt') {
		const plain = markdown
			.replace(/^#{1,6}\s+/gm, '')
			.replace(/^\s*[-*+]\s+/gm, '• ')
			.replace(/^\s*>\s?/gm, '')
			.replace(/`{1,3}/g, '')
			.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g, '$1 ($2)')
			.replace(/\*\*([^*]+)\*\*/g, '$1')
			.replace(/\*([^*]+)\*/g, '$1')
		return { content: plain, mime: 'text/plain;charset=utf-8', extension: 'txt' }
	}
	if (format === 'html' || format === 'pdf') {
		const documentHtml = '<!doctype html><html lang="' + escHtml(language) + '"><head><meta charset="utf-8">'
			+ '<meta name="viewport" content="width=device-width,initial-scale=1">'
			+ '<title>' + escHtml(title) + '</title><style>'
			+ 'body{font:16px/1.6 system-ui,sans-serif;max-width:850px;margin:3rem auto;padding:0 1.25rem;color:#202124}'
			+ 'h1{font-size:2rem;border-bottom:1px solid #ddd;padding-bottom:.5rem}h2{font-size:1.1rem;margin-bottom:.25rem}'
			+ 'header{color:#666;margin-bottom:2rem}article{border-bottom:1px solid #eee;padding:0 0 1.5rem;margin:1.5rem 0}'
			+ 'pre{white-space:pre-wrap;background:#f5f5f5;padding:1rem;overflow-wrap:anywhere}blockquote{border-left:3px solid #bbb;margin-left:0;padding-left:1rem;color:#555}'
			+ '@media print{body{max-width:none;margin:0;padding:0}article{break-inside:avoid}}'
			+ '</style></head><body><h1>' + escHtml(title) + '</h1><header>' + escHtml(exportedLine)
			+ '</header>' + items.map((message) => '<article><h2>' + escHtml(roleName(message)) + '</h2>' + mdToHtml(messageText(message)) + '</article>').join('')
			+ '</body></html>'
		return { content: documentHtml, mime: 'text/html;charset=utf-8', extension: format === 'pdf' ? 'html' : 'html', print: format === 'pdf' }
	}
	return { content: markdown, mime: 'text/markdown;charset=utf-8', extension: 'md' }
}
