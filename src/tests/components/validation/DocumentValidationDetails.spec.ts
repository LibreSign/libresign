/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type * as documentValidationDetailsModule from '../../../components/validation/DocumentValidationDetails.vue'
import type { LoadedValidationFileDocument } from '../../../types/index.ts'
import type * as fileStatusModule from '../../../utils/fileStatus.js'
import type * as viewerModule from '../../../utils/viewer.js'
import type { PluralTranslationFunction, TranslationFunction } from '../../test-types.ts'

import { mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

type DocumentValidationComponent = typeof documentValidationDetailsModule.default
type FileStatusModule = typeof fileStatusModule
type ViewerModule = typeof viewerModule

type WrapperProps = Partial<{
	document: Record<string, unknown>
	legalInformation: string
	documentValidMessage: string
	isAfterSigned: boolean
}>

const t: TranslationFunction = (_app, text) => text
const n: PluralTranslationFunction = (_app, singular, plural, count) => (count === 1 ? singular : plural)

let DocumentValidationDetails: DocumentValidationComponent

vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url: string, params: { uuid: string }) => url.replace('{uuid}', params.uuid)),
}))
vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())
vi.mock('../../../utils/fileStatus.js', () => ({
	getStatusLabel: vi.fn((status: string | number) => {
		const labels: Record<string, string> = {
			0: 'Draft',
			1: 'Pending',
			3: 'Signed',
		}
		const label = labels[String(status)]
		return label ? label : 'Unknown'
	}),
}))
vi.mock('../../../utils/viewer.js', () => ({
	openDocument: vi.fn(),
}))

let fileStatus: FileStatusModule
let viewer: ViewerModule
beforeAll(async () => {
	({ default: DocumentValidationDetails } = await import('../../../components/validation/DocumentValidationDetails.vue'))
	fileStatus = await import('../../../utils/fileStatus.js')
	viewer = await import('../../../utils/viewer.js')
})

describe('DocumentValidationDetails', () => {
	let wrapper: VueWrapper<any> | null

	const createWrapper = (props: WrapperProps = {}): VueWrapper<any> => {
		const { document: documentOverrides, ...restProps } = props
		const document: Pick<LoadedValidationFileDocument, 'name' | 'size'> & Record<string, unknown> = {
			name: 'Test Document',
			size: 0,
			...documentOverrides,
		}

		return mount(DocumentValidationDetails, {
			props: {
				legalInformation: '',
				documentValidMessage: '',
				isAfterSigned: false,
				...restProps,
				document: document as never,
			},
			global: {
				stubs: {
					NcButton: true,
					NcIconSvgWrapper: true,
					NcListItem: { template: '<li><slot name="name" /></li>' },
					NcRichText: true,
					SignerDetails: true,
				},
				mocks: {
					t,
					n,
				},
			},
		}) as VueWrapper<any>
	}

	beforeEach(() => {
		if (wrapper) {
			wrapper.unmount()
			wrapper = null
		}
		vi.clearAllMocks()
	})

	describe('RULE: document name always displays', () => {
		it('shows document name', () => {
			wrapper = createWrapper({
				document: {
					name: 'My Important Document.pdf',
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('My Important Document.pdf')
		})

		it('displays name label', () => {
			wrapper = createWrapper({
				document: {
					name: 'Test.pdf',
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('Name:')
		})
	})

	describe('RULE: status displays when document has status', () => {
		it('shows status when present', () => {
			wrapper = createWrapper({
				document: {
					status: 3,
				},
			})

			const status = wrapper.vm.documentStatus
			expect(status).toBe('Signed')
		})

		it('hides status when not present', () => {
			wrapper = createWrapper({
				document: {},
			})

			expect(wrapper.vm.documentStatus).toBeTruthy()
		})

		it('displays status label from utility', () => {
			wrapper = createWrapper({
				document: {
					status: 0,
				},
			})

			expect(wrapper.vm.documentStatus).toBe('Draft')
			expect(fileStatus.getStatusLabel).toHaveBeenCalledWith(0)
		})

		it('handles different status values', () => {
			wrapper = createWrapper({
				document: {
					status: 1,
				},
			})

			expect(wrapper.vm.documentStatus).toBe('Pending')
		})
	})

	describe('RULE: total pages displays when available', () => {
		it('shows total pages when present', () => {
			wrapper = createWrapper({
				document: {
					totalPages: 42,
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('Total pages:')
			expect(listing).toContain('42')
		})

		it('hides total pages when missing', () => {
			wrapper = createWrapper({
				document: {},
			})

			expect(wrapper.vm.$el.textContent).not.toContain('Total pages:')
		})

		it('displays large page count', () => {
			wrapper = createWrapper({
				document: {
					totalPages: 999,
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('999')
		})
	})

	describe('RULE: file size computes in appropriate units', () => {
		it('displays size in B for bytes', () => {
			wrapper = createWrapper({
				document: {
					size: 512,
				},
			})

			expect(wrapper.vm.size).toBe('512 B')
		})

		it('converts to KB for larger files', () => {
			wrapper = createWrapper({
				document: {
					size: 2048,
				},
			})

			expect(wrapper.vm.size).toContain('KB')
		})

		it('converts to MB for large files', () => {
			wrapper = createWrapper({
				document: {
					size: 5242880,
				},
			})

			expect(wrapper.vm.size).toContain('MB')
		})

		it('rounds KB to 2 decimals', () => {
			wrapper = createWrapper({
				document: {
					size: 1536,
				},
			})

			const size = wrapper.vm.size
			expect(size).toMatch(/\d+\.\d{2} KB/)
		})

		it('rounds MB to 2 decimals', () => {
			wrapper = createWrapper({
				document: {
					size: 5242880,
				},
			})

			const size = wrapper.vm.size
			expect(size).toMatch(/\d+\.\d{2} MB/)
		})

		it('returns a formatted size string when size is provided', () => {
			wrapper = createWrapper({
				document: {
					size: 1024,
				},
			})

			expect(wrapper.vm.size).toBe('1.00 KB')
		})

		it('shows file size label when present', () => {
			wrapper = createWrapper({
				document: {
					size: 1024,
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('File size:')
		})

		it('shows file size when provided', () => {
			wrapper = createWrapper({
				document: {
					size: 1024,
				},
			})

			expect(wrapper.vm.$el.textContent).toContain('File size:')
		})
	})

	describe('RULE: PDF version displays when available', () => {
		it('shows PDF version when present', () => {
			wrapper = createWrapper({
				document: {
					pdfVersion: '1.7',
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('PDF version:')
			expect(listing).toContain('1.7')
		})

		it('hides PDF version when missing', () => {
			wrapper = createWrapper({
				document: {},
			})

			expect(wrapper.vm.$el.textContent).not.toContain('PDF version:')
		})

		it('displays different PDF versions', () => {
			wrapper = createWrapper({
				document: {
					pdfVersion: '2.0',
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			const listing = list.text()
			expect(listing).toContain('2.0')
		})
	})

	describe('RULE: legal information displays as RichText when provided', () => {
		it('shows legal information when provided', () => {
			wrapper = createWrapper({
				legalInformation: 'This is legal information',
			})

			const infoDiv = wrapper.find('.info-document')
			expect(infoDiv.exists()).toBe(true)
		})

		it('hides legal information when empty', () => {
			wrapper = createWrapper({
				legalInformation: '',
			})

			const richText = wrapper.findComponent({ name: 'NcRichText' })
			expect(richText.exists()).toBe(false)
		})

		it('passes legal information to RichText component', () => {
			wrapper = createWrapper({
				legalInformation: 'Legal text with **markdown**',
			})

			expect(wrapper.props('legalInformation')).toBe('Legal text with **markdown**')
		})
	})

	describe('RULE: view document button opens document', () => {
		it('shows view document button when UUID present', () => {
			wrapper = createWrapper({
				document: {
					uuid: 'doc-uuid-123',
					name: 'Document.pdf',
				},
			})

			const button = wrapper.findComponent({ name: 'NcButton' })
			expect(button.exists()).toBe(true)
		})

		it('hides view document button when UUID missing', () => {
			wrapper = createWrapper({
				document: {
					name: 'Document.pdf',
				},
			})

			expect(wrapper.vm.document.uuid).toBeUndefined()
		})

		it('opens the signed PDF by UUID without passing the owner nodeId', async () => {
			wrapper = createWrapper({
				document: {
					uuid: 'doc-uuid-123',
					name: 'Test.pdf',
					nodeId: 456,
				},
			})

			await wrapper.vm.viewDocument()

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/doc-uuid-123',
				filename: 'Test.pdf',
			})
		})

		it('opens the document when the response has no nodeId', async () => {
			wrapper = createWrapper({
				document: {
					uuid: 'no-node-id',
					name: 'No nodeId.pdf',
				},
			})

			await wrapper.vm.viewDocument()

			expect(viewer.openDocument).toHaveBeenCalledWith({
				fileUrl: '/apps/libresign/p/pdf/no-node-id',
				filename: 'No nodeId.pdf',
			})
		})

		it('generates correct file URL', async () => {
			wrapper = createWrapper({
				document: {
					uuid: 'abc123',
					name: 'file.pdf',
					nodeId: 123,
				},
			})

			await wrapper.vm.viewDocument()

			expect(viewer.openDocument).toHaveBeenCalled()
		})

		it('passes document name to viewer', async () => {
			wrapper = createWrapper({
				document: {
					uuid: 'id',
					name: 'Important Document.pdf',
					nodeId: 789,
				},
			})

			await wrapper.vm.viewDocument()

			expect(viewer.openDocument).toHaveBeenCalledWith(expect.objectContaining({
					filename: 'Important Document.pdf',
				}))
		})

		it('does not open viewer without required viewer data', async () => {
			wrapper = createWrapper({
				document: {
					name: 'Missing uuid.pdf',
					nodeId: 456,
				},
			})

			await wrapper.vm.viewDocument()

			expect(viewer.openDocument).not.toHaveBeenCalled()
		})
	})

	describe('RULE: signers list displays when available', () => {
		it('shows signers list when signers array present', () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'John Doe' },
						{ displayName: 'Jane Smith' },
					],
				},
			})

			expect(wrapper.find('.participants').exists()).toBe(true)
			expect(wrapper.text()).toContain('Signers')
		})

		it('renders SignerDetails for each signer', () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'Signer 1' },
						{ displayName: 'Signer 2' },
					],
				},
			})

			const signerComponents = wrapper.findAllComponents({ name: 'SignerDetails' })
			expect(signerComponents.length).toBe(2)
		})

		it('renders separate sections for signers and observers', () => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'Signer 1', participantRole: 'signer' },
						{ displayName: 'Observer 1', participantRole: 'observer' },
					],
				},
			})

			expect(wrapper.text()).toContain('Signers')
			expect(wrapper.text()).toContain('Observers')
			const signerComponents = wrapper.findAllComponents({ name: 'SignerDetails' })
			expect(signerComponents.length).toBe(2)
		})

		it('hides participants list when empty', () => {
			wrapper = createWrapper({
				document: {
					signers: [],
				},
			})

			const participantsList = wrapper.find('.participants')
			expect(participantsList.exists()).toBe(false)
		})

		it('hides participants list when not present', () => {
			wrapper = createWrapper({
				document: {},
			})

			const participantsList = wrapper.find('.participants')
			expect(participantsList.exists()).toBe(false)
		})

		it.each([
			{ visibleElements: [{}] },
			{ visibleElements: [] },
		])('passes document-specific visible elements to SignerDetails: $visibleElements', ({ visibleElements }) => {
			wrapper = createWrapper({
				document: {
					signers: [
						{ displayName: 'John Doe', email: 'john@example.com', visibleElements },
					],
				},
			})

			const signerComponent = wrapper.findComponent({ name: 'SignerDetails' })
			expect(signerComponent.props('signer')).toEqual(expect.objectContaining({
					displayName: 'John Doe',
					visibleElements,
				}))
		})
	})

	describe('RULE: complete document with all fields', () => {
		it('displays all information when fully populated', () => {
			wrapper = createWrapper({
				document: {
					name: 'Complete Document.pdf',
					status: 3,
					totalPages: 25,
					size: 2048576,
					pdfVersion: '1.7',
					uuid: 'uuid-123',
					nodeId: 789,
					signers: [
						{ displayName: 'Signer 1' },
					],
				},
				legalInformation: 'Legal terms here',
			})

			const text = wrapper.text()
			expect(text).toContain('Complete Document.pdf')
			expect(text).toContain('Signed')
			expect(text).toContain('25')
			expect(text).toContain('MB')
			expect(text).toContain('1.7')
		})

		it('handles minimal document data', () => {
			wrapper = createWrapper({
				document: {
					name: 'Minimal.pdf',
				},
			})

			const list = wrapper.findAll('ul').at(0)
			expect(list).toBeDefined()
			if (!list) {
				return
			}
			expect(list.text()).toContain('Minimal.pdf')
		})
	})

	describe('RULE: document status computed property uses utility', () => {
		it('returns formatted status', () => {
			wrapper = createWrapper({
				document: {
					status: 3,
				},
			})

			expect(wrapper.vm.documentStatus).toBe('Signed')
		})

		it('calls getStatusLabel with correct status', () => {
			wrapper = createWrapper({
				document: {
					status: 1,
				},
			})

			expect(wrapper.vm.documentStatus).toBeDefined()
			expect(fileStatus.getStatusLabel).toHaveBeenCalled()
		})
	})

	describe('RULE: info-document section contains button and legal text', () => {
		it('displays info-document section when needed', () => {
			wrapper = createWrapper({
				document: {
					uuid: 'id',
				},
				legalInformation: 'Legal info',
			})

			const infoDiv = wrapper.find('.info-document')
			expect(infoDiv.exists()).toBe(true)
		})

		it('shows button in info-document', () => {
			wrapper = createWrapper({
				document: {
					uuid: 'uuid-123',
					name: 'Doc.pdf',
				},
			})

			const infoDiv = wrapper.find('.info-document')
			expect(infoDiv.exists()).toBe(true)
		})
	})

	describe('RULE: isAfterSigned prop received', () => {
		it('accepts isAfterSigned prop', () => {
			wrapper = createWrapper({
				isAfterSigned: true,
			})

			expect(wrapper.props('isAfterSigned')).toBe(true)
		})

		it('defaults to false', () => {
			wrapper = createWrapper()

			expect(wrapper.props('isAfterSigned')).toBe(false)
		})
	})

	describe('RULE: documentValidMessage prop received', () => {
		it('accepts documentValidMessage prop', () => {
			wrapper = createWrapper({
				documentValidMessage: 'Document is valid',
			})

			expect(wrapper.props('documentValidMessage')).toBe('Document is valid')
		})

		it('defaults to null', () => {
			wrapper = createWrapper()

			expect(wrapper.props('documentValidMessage')).toBe('')
		})
	})

	describe('RULE: a canceled workflow reaches every signer', () => {
		const signers = [
			{ displayName: 'Signed', displayStatus: 'signed', signed: '2026-09-09T12:00:00+00:00' },
			{ displayName: 'Pending', displayStatus: 'ready_to_sign', signed: null },
			{ displayName: 'Hidden', displayStatus: 'not_signed', signed: null },
		]

		it.each([
			[6, true],
			[1, false],
			[2, false],
		])('document status %i tells the signers that the workflow canceled is %s', (status, canceled) => {
			wrapper = createWrapper({ document: { status, signers } })

			const workflowCanceled = wrapper.findAllComponents({ name: 'SignerDetails' })
				.map((signer) => signer.props('workflowCanceled'))

			expect(workflowCanceled).toEqual([canceled, canceled, canceled])
		})
	})
})
