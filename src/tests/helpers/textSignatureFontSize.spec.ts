/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { resolveTextSignatureLayout } from '../../helpers/textSignatureFontSize.ts'

const measureText = (text: string, size: number) => ({
	actualBoundingBoxLeft: size * 0.1,
	actualBoundingBoxRight: [...text].length * size * 0.55,
	actualBoundingBoxAscent: size * 0.8,
	actualBoundingBoxDescent: size * 0.3,
	fontBoundingBoxAscent: size * 0.9,
	fontBoundingBoxDescent: size * 0.4,
})

describe('resolveTextSignatureLayout', () => {
	it.each([
		['initials', 'JD'],
		['medium name', 'João da Silva'],
		['long name', 'Maria Antônia de Albuquerque da Silva e Oliveira'],
		['long word', 'Anticonstitucionalissimamente'],
		['explicit lines', 'João\nda Silva'],
	])('fits the complete %s inside both margins', (_label, text) => {
		const canvasWidth = 350
		const canvasHeight = 100
		const layout = resolveTextSignatureLayout({ text, canvasWidth, canvasHeight, measureText })
		expect(layout).not.toBeNull()
		if (!layout) {
			throw new Error('Expected a visible layout')
		}
		expect(layout.lines.map((line) => line.text).join(' ')).toBe(text.replace(/\s+/g, ' '))
		for (const line of layout.lines) {
			const bounds = measureText(line.text, layout.fontSize)
			expect(line.x - bounds.actualBoundingBoxLeft).toBeGreaterThanOrEqual(6 - 0.001)
			expect(line.x + bounds.actualBoundingBoxRight).toBeLessThanOrEqual(344 + 0.001)
			expect(line.y - bounds.actualBoundingBoxAscent).toBeGreaterThanOrEqual(6 - 0.001)
			expect(line.y + bounds.actualBoundingBoxDescent).toBeLessThanOrEqual(94 + 0.001)
		}
	})

	it('uses a bounded size for initials', () => {
		const layout = resolveTextSignatureLayout({ text: 'JD', canvasWidth: 350, canvasHeight: 100, measureText })
		expect(layout?.fontSize).toBeLessThanOrEqual(60)
		expect(layout?.lines).toHaveLength(1)
	})

	it('wraps at word boundaries without overlapping adjacent lines', () => {
		const layout = resolveTextSignatureLayout({ text: 'Maria Antônia de Albuquerque da Silva e Oliveira', canvasWidth: 350, canvasHeight: 100, measureText })
		expect(layout?.lines.length).toBeGreaterThan(1)
		if (!layout) {
			throw new Error('Expected a visible layout')
		}
		for (let index = 1; index < layout.lines.length; index++) {
			const previous = layout.lines[index - 1]!
			const current = layout.lines[index]!
			expect(current.y - measureText(current.text, layout.fontSize).actualBoundingBoxAscent)
				.toBeGreaterThan(previous.y + measureText(previous.text, layout.fontSize).actualBoundingBoxDescent)
		}
	})

	it('finds the larger fitting size when an accent moves to the second line', () => {
		// The real Dancing Script font exhibits this wrap at 91 x 35:
		// 13 and 14px do not fit, but 15px does after the accented word wraps.
		const measure = (text: string, size: number) => {
			const widths: Record<string, number> = { m: 0.65, ' ': 0.25, É: 0.55, g: 0.45, y: 0.45 }
			return {
				actualBoundingBoxLeft: 0,
				actualBoundingBoxRight: [...text].reduce((sum, char) => sum + widths[char]!, 0) * size,
				actualBoundingBoxAscent: size * (text.includes('É') ? 0.95 : 0.35),
				actualBoundingBoxDescent: size * (text.includes('gy') ? 0.28 : 0),
				fontBoundingBoxAscent: size * 0.9,
				fontBoundingBoxDescent: size * 0.3,
			}
		}
		const layout = resolveTextSignatureLayout({
			text: 'mmmmmmmm É gy',
			canvasWidth: 91,
			canvasHeight: 35,
			measureText: measure,
		})
		expect(layout?.fontSize).toBe(15)
		expect(layout?.lines.map((line) => line.text)).toEqual(['mmmmmmmm', 'É gy'])
	})

	it('preserves the layout proportions at twice the canvas resolution', () => {
		const text = 'João da Silva'
		const small = resolveTextSignatureLayout({ text, canvasWidth: 350, canvasHeight: 100, measureText })
		const large = resolveTextSignatureLayout({ text, canvasWidth: 700, canvasHeight: 200, measureText })
		expect(Math.abs((large?.fontSize ?? 0) - (small?.fontSize ?? 0) * 2)).toBeLessThanOrEqual(1)
		expect(large?.lines.map((line) => line.text)).toEqual(small?.lines.map((line) => line.text))
	})

	it.each([
		['', 350, 100],
		['  ', 350, 100],
		['JD', 0, 100],
		['JD', 350, 0],
		['W'.repeat(1000), 350, 100],
	])('does not return an overflowing or unreadable layout for %s', (text, canvasWidth, canvasHeight) => {
		expect(resolveTextSignatureLayout({ text, canvasWidth, canvasHeight, measureText })).toBeNull()
	})
})
