/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { SignerSummaryRecord } from '../../../types/index.ts'

import { describe, expect, it } from 'vitest'
import {
	buildPdfEditorSignerPayload,
	calculatePdfPlacement,
	createPdfEditorObject,
	createPdfObjectId,
	findPdfObjectLocation,
	getPdfEditorSignerId,
	getPdfEditorSignerLabel,
	ownsSavedVisibleElement,
	resolvePdfEditorSignerChange,
} from '../../../components/PdfEditor/pdfEditorModel.ts'

const createSigner = (overrides: Partial<SignerSummaryRecord> = {}): SignerSummaryRecord => ({
	signRequestId: 0,
	displayName: '',
	email: '',
	signed: null,
	status: 0,
	displayStatus: 'draft',
	statusText: '',
	...overrides,
})

describe('pdfEditorModel', () => {
	describe('RULE: signer identity is derived from a single stable key', () => {
		it('prefers signRequestId over email', () => {
			expect(getPdfEditorSignerId(createSigner({ signRequestId: 15, email: 'fallback@example.com' }))).toBe('15')
		})

		it('falls back to email when signRequestId is absent', () => {
			expect(getPdfEditorSignerId(createSigner({ signRequestId: undefined, email: 'fallback@example.com' }))).toBe('fallback@example.com')
		})

		it('returns empty string when signer has no identity', () => {
			expect(getPdfEditorSignerId(createSigner({ signRequestId: undefined }))).toBe('')
		})
	})

	describe('RULE: signer labels come from a single presentation rule', () => {
		it('prefers displayName', () => {
			expect(getPdfEditorSignerLabel(createSigner({ displayName: 'Ada', email: 'ada@example.com', signRequestId: 9 }))).toBe('Ada')
		})

		it('falls back to identity fields', () => {
			expect(getPdfEditorSignerLabel(createSigner({ signRequestId: undefined, email: 'ada@example.com' }))).toBe('ada@example.com')
			expect(getPdfEditorSignerLabel(createSigner({ signRequestId: 9 }))).toBe('9')
		})
	})

	describe('RULE: signer payload cloning never mutates caller input', () => {
		it('ensures a detached signer payload exists', () => {
			const source = createSigner({ signRequestId: undefined, email: 'ada@example.com' })

			const payload = buildPdfEditorSignerPayload(source)

			expect(payload).toEqual(source)
			expect(payload).not.toBe(source)
		})
	})

	describe('RULE: object lookup is a pure document traversal', () => {
		it('finds the object document and page indexes', () => {
			const location = findPdfObjectLocation([
				{ allObjects: [[{ id: 'obj-1' }], [{ id: 'obj-2' }]] },
				{ allObjects: [[{ id: 'obj-3' }]] },
			], 'obj-2')

			expect(location).toEqual({ docIndex: 0, pageIndex: 1 })
		})

		it('returns null when the object does not exist', () => {
			expect(findPdfObjectLocation([{ allObjects: [[{ id: 'obj-1' }]] }], 'missing')).toBeNull()
		})
	})

	describe('RULE: signer replacement is resolved without component state mutation', () => {
		it('returns the next signer and preserves current placement', () => {
			const result = resolvePdfEditorSignerChange({
				availableSigners: [
					createSigner({ signRequestId: 1, displayName: 'One' }),
					createSigner({ signRequestId: 2, email: 'two@example.com', displayName: '' }),
				],
				selectedSigner: createSigner({ signRequestId: 2, displayName: '', email: '' }),
				object: {
					id: 'obj-1',
					signer: createSigner({ signRequestId: 1, displayName: '', email: '' }),
					visibleElement: { type: 'signature', elementId: 99, signRequestId: 1, fileId: 7, coordinates: { page: 1, left: 10, top: 20 } },
					documentIndex: 0,
				},
				documents: [{ allObjects: [[{ id: 'obj-1' }]] }],
			})

			expect(result).toEqual({
				docIndex: 0,
				signer: {
					signRequestId: 2,
					email: 'two@example.com',
					displayName: '2',
					signed: null,
					status: 0,
					displayStatus: 'draft',
					statusText: '',
				},
			})
		})

		it('returns null when no target signer can be resolved', () => {
			const result = resolvePdfEditorSignerChange({
				availableSigners: [createSigner({ signRequestId: 1, displayName: 'One' })],
				selectedSigner: createSigner({ signRequestId: 3, displayName: '', email: '' }),
				object: { id: 'obj-1' },
				documents: [],
			})

			expect(result).toBeNull()
		})
	})

	describe('RULE: placement calculation is isolated from component orchestration', () => {
		it('uses left/top coordinates directly', () => {
			const placement = calculatePdfPlacement({
				visibleElement: {
					type: 'signature',
					elementId: 9,
					signRequestId: 5,
					fileId: 3,
					coordinates: { page: 2, left: 10, top: 20, width: 30, height: 40 },
				},
				documentIndex: 1,
				defaultDocIndex: 0,
				pageHeight: 800,
			})

			expect(placement).toEqual({
				docIndex: 1,
				pageIndex: 1,
				x: 10,
				y: 20,
				width: 30,
				height: 40,
			})
		})

		it('converts PDF coordinate boxes into canvas placement', () => {
			const placement = calculatePdfPlacement({
				visibleElement: {
					type: 'signature',
					elementId: 9,
					signRequestId: 5,
					fileId: 3,
					coordinates: { page: 1, llx: 50, lly: 100, urx: 250, ury: 700 },
				},
				defaultDocIndex: 0,
				pageHeight: 841.89,
			})

			expect(placement).toEqual({
				docIndex: 0,
				pageIndex: 0,
				x: 50,
				y: 141.89,
				width: 200,
				height: 600,
			})
		})

		it('returns null when page number is invalid', () => {
			expect(calculatePdfPlacement({ visibleElement: { type: 'signature', elementId: 1, signRequestId: 1, fileId: 1, coordinates: { left: 10, top: 10 } }, defaultDocIndex: 0, pageHeight: 500 })).toBeNull()
		})
	})

	describe('RULE: object creation is deterministic except for id generation', () => {
		it('builds a signature object from signer and placement', () => {
			const signer = createSigner({ signRequestId: undefined, email: 'ada@example.com' })
			const object = createPdfEditorObject({
				signer,
				visibleElement: { type: 'signature', elementId: 1, signRequestId: 2, fileId: 3, coordinates: { page: 1, left: 10, top: 20 } },
				documentIndex: 0,
				placement: { docIndex: 0, pageIndex: 0, x: 10, y: 20, width: 30, height: 40 },
				objectId: 'obj-fixed',
			})

			expect(object).toEqual({
				id: 'obj-fixed',
				type: 'signature',
				signer,
				visibleElement: { type: 'signature', elementId: 1, signRequestId: 2, fileId: 3, coordinates: { page: 1, left: 10, top: 20 } },
				visibleElementObjectId: 'obj-fixed',
				documentIndex: 0,
				x: 10,
				y: 20,
				width: 30,
				height: 40,
			})
		})

		it('lets only the box created for a saved element stand for it, not a copy of the box', () => {
			const visibleElement = { type: 'signature' as const, elementId: 1, signRequestId: 2, fileId: 3, coordinates: { page: 1, left: 10, top: 20 } }
			const original = createPdfEditorObject({
				signer: createSigner(),
				visibleElement,
				placement: { docIndex: 0, pageIndex: 0, x: 10, y: 20, width: 30, height: 40 },
				objectId: 'obj-original',
			})
			// What the editor's Duplicate action makes of it.
			const copy = { ...original, id: 'obj-copy', x: 22, y: 32 }

			expect(ownsSavedVisibleElement(original)).toBe(true)
			expect(ownsSavedVisibleElement(copy)).toBe(false)
			expect(ownsSavedVisibleElement({ id: 'obj-new' })).toBe(false)
		})

		it('creates ids with the expected prefix and random suffix', () => {
			expect(createPdfObjectId()).toMatch(/^obj-\d+-[a-z0-9]{6}$/)
		})
	})
})
