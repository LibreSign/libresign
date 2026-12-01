/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

type InkMetrics = Pick<TextMetrics,
	'actualBoundingBoxLeft' | 'actualBoundingBoxRight'
	| 'actualBoundingBoxAscent' | 'actualBoundingBoxDescent'
	| 'fontBoundingBoxAscent' | 'fontBoundingBoxDescent'>

interface LayoutOptions {
	text: string
	canvasWidth: number
	canvasHeight: number
	measureText: (text: string, fontSize: number) => InkMetrics
}

interface Line {
	text: string
	x: number
	y: number
}

interface TextSignatureLayout {
	fontSize: number
	lines: Line[]
}

interface MeasuredLine {
	text: string
	metrics: InkMetrics
}

function inkWidth(metrics: InkMetrics): number {
	return metrics.actualBoundingBoxLeft + metrics.actualBoundingBoxRight
}

function wrapWords(text: string, maxWidth: number, measure: (text: string) => InkMetrics): MeasuredLine[] | null {
	const lines: MeasuredLine[] = []
	for (const paragraph of text.split(/\r?\n/)) {
		const words = paragraph.trim().split(/\s+/).filter(Boolean)
		let line: MeasuredLine | undefined
		for (const word of words) {
			const candidate = line ? line.text + ' ' + word : word
			const metrics = measure(candidate)
			if (inkWidth(metrics) <= maxWidth) {
				line = { text: candidate, metrics }
				continue
			}
			// Preserve whole words, including connected scripts and combining marks.
			// A word that is too wide must be measured again at a smaller size.
			if (!line) {
				return null
			}
			lines.push(line)
			const wordMetrics = measure(word)
			if (inkWidth(wordMetrics) > maxWidth) {
				return null
			}
			line = { text: word, metrics: wordMetrics }
		}
		if (line) {
			lines.push(line)
		}
	}
	return lines
}

function fitAtSize(options: LayoutOptions, fontSize: number, margin: number): TextSignatureLayout | null {
	const { text, canvasWidth, canvasHeight, measureText } = options
	const lines = wrapWords(text, canvasWidth - margin * 2, line => measureText(line, fontSize))
	if (!lines?.length) {
		return null
	}

	const ascent = Math.max(...lines.map(({ metrics }) => metrics.actualBoundingBoxAscent))
	const descent = Math.max(...lines.map(({ metrics }) => metrics.actualBoundingBoxDescent))
	const lineHeight = Math.max(ascent + descent, ...lines.map(({ metrics }) => metrics.fontBoundingBoxAscent + metrics.fontBoundingBoxDescent)) + fontSize * 0.1
	const top = lines[0]!.metrics.actualBoundingBoxAscent
	const bottom = lines[lines.length - 1]!.metrics.actualBoundingBoxDescent
	const height = top + (lines.length - 1) * lineHeight + bottom

	if (!Number.isFinite(height) || height <= 0 || height > canvasHeight - margin * 2
		|| lines.every(({ metrics }) => inkWidth(metrics) <= 0)) {
		return null
	}

	const firstBaseline = (canvasHeight - height) / 2 + top
	return {
		fontSize,
		lines: lines.map(({ text, metrics }, index) => ({
			text,
			x: (canvasWidth + metrics.actualBoundingBoxLeft - metrics.actualBoundingBoxRight) / 2,
			y: firstBaseline + index * lineHeight,
		})),
	}
}

/**
 * Fit the actual ink bounds, not just the advance width. Positions are in
 * canvas coordinates, with left alignment and an alphabetic baseline.
 * The maximum and minimum sizes scale with the signature area, not the
 * viewport. Returning null prevents saving a blank or unreadable signature.
 */
export function resolveTextSignatureLayout(options: LayoutOptions): TextSignatureLayout | null {
	const { text, canvasWidth, canvasHeight } = options
	if (!text.trim() || !Number.isFinite(canvasWidth) || !Number.isFinite(canvasHeight) || canvasWidth <= 0 || canvasHeight <= 0) {
		return null
	}

	const margin = Math.max(1, Math.min(canvasWidth, canvasHeight) * 0.06)
	const maxFontSize = Math.floor(canvasHeight * 0.6)
	const minFontSize = Math.max(1, Math.ceil(canvasHeight * 0.08))
	if (canvasWidth <= margin * 2 || canvasHeight <= margin * 2) {
		return null
	}

	// Smaller sizes can accommodate wider words and more lines. Measure each
	// candidate at its final size to account for the font's glyph metrics.
	let low = minFontSize
	let high = maxFontSize
	let best: TextSignatureLayout | null = null
	while (low <= high) {
		const size = Math.floor((low + high) / 2)
		const layout = fitAtSize(options, size, margin)
		if (layout) {
			best = layout
			low = size + 1
		} else {
			high = size - 1
		}
	}
	return best
}
