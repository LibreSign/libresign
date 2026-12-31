/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { useFilesStore as useFilesStoreType } from '../../../store/files.js'

import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import VisibleElements from '../../../components/Request/VisibleElements.vue'
import { FILE_STATUS } from '../../../constants.js'

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: vi.fn(() => ({
		libresign: {
			config: {
				'sign-elements': {
					'is-available': true,
					'full-signature-width': 200,
					'full-signature-height': 100,
				},
			},
		},
	})),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((app, key, defaultValue) => {
		if (key === 'can_request_sign') {
			return true
		}
		return defaultValue
	}),
}))

vi.mock('@nextcloud/event-bus', () => ({
	subscribe: vi.fn(),
	unsubscribe: vi.fn(),
}))

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn(),
		delete: vi.fn(),
	},
}))

vi.mock('@nextcloud/dialogs', () => ({
	showSuccess: vi.fn(),
	showError: vi.fn(),
}))
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path) => `/ocs${path}`),
	generateUrl: vi.fn((path, params) => path.replace('{uuid}', params?.uuid ?? '')),
	getRootUrl: vi.fn(() => ''),
}))

vi.mock('@libresign/pdf-elements', () => ({
	ensureWorkerReady: vi.fn(),
}))

describe('VisibleElements Component - Business Rules', () => {
	type FilePageInfo = {
		id: number
		fileIndex: number
		startPage: number
		fileName: string
	}

	type VisibleElementRecord = {
		elementId?: number
		fileId?: number
		signRequestId?: number
		coordinates: {
			page: number
			width: number
			height: number
			left: number
			top: number
		}
	}

	type VisibleElementsVm = {
		$: {
			refs?: {
				pdfEditor?: {
					startAddingSigner?: (signer: Record<string, unknown>, size: { width: number, height: number }) => boolean
					cancelAdding?: () => void
					$refs?: {
						pdfElements?: {
							getAllObjects: (docIndex: number) => Array<Record<string, unknown>>
						}
					}
				}
			}
		}
		$nextTick: () => Promise<void>
		canSign: boolean
		canSave: boolean
		isReadOnly: boolean
		status: number
		isDraft: boolean
		variantOfSaveButton: string
		variantOfSignButton: string
		pdfFileNames: string[]
		pdfFiles: unknown[]
		getPageHeightForFile: (fileId: number, page: number) => number | undefined
		signerSelected: Record<string, unknown> | null
		loading: boolean
		modal: boolean
		elementsLoaded: boolean
		documentNameWithExtension: string | undefined
		canRequestSign: boolean
		filePagesMap: Record<number, FilePageInfo>
		document: Record<string, any>
		sidebarSigners: Array<{ signer: Record<string, any>, index: number }>
		pdfEditorSigners: Array<Record<string, any>>
		buildFilePagesMap: () => void
		stopAddSigner: () => void
		closeModal: () => void
		showModal: () => Promise<void>
		onSelectSigner: (signer: Record<string, unknown>) => void
		buildVisibleElements: () => VisibleElementRecord[]
		save: () => Promise<boolean>
		goToSign: () => Promise<void>
		aggregateVisibleElementsByFiles: (input: unknown) => unknown[]
		fetchFiles: () => Promise<void>
	}

	type VisibleElementsWrapper = VueWrapper<VisibleElementsVm>

	let wrapper: VisibleElementsWrapper
	let filesStore: ReturnType<typeof useFilesStoreType>
	let fetchMock: ReturnType<typeof vi.fn>

	function createWrapper(): VisibleElementsWrapper {
		return mount(VisibleElements, {
			global: {
				stubs: {
					NcModal: true,
					NcNoteCard: true,
					NcChip: true,
					NcButton: true,
					NcLoadingIcon: true,
					PdfEditor: true,
					Signer: true,
				},
			},
		}) as unknown as VisibleElementsWrapper
	}

	beforeEach(async () => {
		setActivePinia(createPinia())
		const { useFilesStore } = await import('../../../store/files.js')
		filesStore = useFilesStore()
		fetchMock = vi.fn().mockResolvedValue({
			ok: true,
			headers: {
				get: vi.fn(() => 'application/pdf'),
			},
			blob: vi.fn(async () => new Blob(['pdf'], { type: 'application/pdf' })),
		})
		vi.stubGlobal('fetch', fetchMock)

		filesStore.files[1] = {
			id: 1,
			name: 'test.pdf',
			status: FILE_STATUS.DRAFT,
			statusText: 'Draft',
			signers: [],
			files: [],
		}
		filesStore.selectedFileId = 1

		wrapper = createWrapper()
	})

	describe('RULE: canSign depends on status and signer UUID', () => {
		it('returns false when status is not ABLE_TO_SIGN', () => {
			filesStore.files[1].status = FILE_STATUS.DRAFT
			filesStore.files[1].signers = [{ me: true, sign_request_uuid: 'valid-uuid' }]

			expect(wrapper.vm.canSign).toBe(false)
		})

		it('returns false when status is ABLE_TO_SIGN but there is no current signer uuid', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN
			filesStore.files[1].signers = []
			filesStore.files[1].settings = { isApprover: false }

			expect(wrapper.vm.canSign).toBe(false)
		})

		it('returns true when status is ABLE_TO_SIGN and the current signer has sign_request_uuid', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN
			filesStore.files[1].signers = [{ me: true, sign_request_uuid: 'valid-uuid' }]

			expect(wrapper.vm.canSign).toBe(true)
		})
	})

	describe('RULE: canSave allows specific statuses', () => {
		it('allows saving when status is DRAFT', () => {
			filesStore.files[1].status = FILE_STATUS.DRAFT

			expect(wrapper.vm.canSave).toBe(true)
		})

		it('allows saving when status is ABLE_TO_SIGN', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN

			expect(wrapper.vm.canSave).toBe(true)
		})

		it('allows saving when status is PARTIAL_SIGNED', () => {
			filesStore.files[1].status = FILE_STATUS.PARTIAL_SIGNED

			expect(wrapper.vm.canSave).toBe(true)
		})

		it('blocks saving when status is SIGNED', () => {
			filesStore.files[1].status = FILE_STATUS.SIGNED

			expect(wrapper.vm.canSave).toBe(false)
		})

		it('blocks saving when status is DELETED', () => {
			filesStore.files[1].status = FILE_STATUS.DELETED

			expect(wrapper.vm.canSave).toBe(false)
		})
	})

	describe('RULE: signature positions only list signing participants', () => {
		it('hides observers from the sidebar and PDF editor signer lists', () => {
			filesStore.files[1].signers = [
				{ displayName: 'Alice Signer', participantRole: 'signer', signRequestId: 11, email: 'alice@example.com' },
				{ displayName: 'Bob Observer', participantRole: 'observer', signRequestId: 22, email: 'bob@example.com' },
			]

			expect(wrapper.vm.sidebarSigners).toHaveLength(1)
			expect(wrapper.vm.sidebarSigners[0].signer.displayName).toBe('Alice Signer')
			expect(wrapper.vm.pdfEditorSigners).toHaveLength(1)
			expect(wrapper.vm.pdfEditorSigners[0].displayName).toBe('Alice Signer')
			expect(wrapper.vm.pdfEditorSigners[0].signRequestId).toBe(11)
		})
	})

	describe('RULE: buildFilePagesMap creates correct page mappings', () => {
		it('maps single file pages correctly', () => {
			filesStore.files[1].files = [
				{
					id: 10,
					name: 'doc1.pdf',
					file: '/path/to/doc1.pdf',
					metadata: { p: 3 },
				},
			]

			wrapper.vm.buildFilePagesMap()

			expect(wrapper.vm.filePagesMap[1]).toEqual({
				id: 10,
				fileIndex: 0,
				startPage: 1,
				fileName: 'doc1.pdf',
			})
			expect(wrapper.vm.filePagesMap[2]).toEqual({
				id: 10,
				fileIndex: 0,
				startPage: 1,
				fileName: 'doc1.pdf',
			})
			expect(wrapper.vm.filePagesMap[3]).toEqual({
				id: 10,
				fileIndex: 0,
				startPage: 1,
				fileName: 'doc1.pdf',
			})
		})

		it('maps multiple files pages sequentially', () => {
			filesStore.files[1].files = [
				{ id: 10, name: 'doc1.pdf', file: '/path/to/doc1.pdf', metadata: { p: 2 } },
				{ id: 20, name: 'doc2.pdf', file: '/path/to/doc2.pdf', metadata: { p: 3 } },
				{ id: 30, name: 'doc3.pdf', file: '/path/to/doc3.pdf', metadata: { p: 1 } },
			]

			wrapper.vm.buildFilePagesMap()

			// First file: pages 1-2
			expect(wrapper.vm.filePagesMap[1].id).toBe(10)
			expect(wrapper.vm.filePagesMap[2].id).toBe(10)

			// Second file: pages 3-5
			expect(wrapper.vm.filePagesMap[3].id).toBe(20)
			expect(wrapper.vm.filePagesMap[3].startPage).toBe(3)
			expect(wrapper.vm.filePagesMap[5].id).toBe(20)

			// Third file: page 6
			expect(wrapper.vm.filePagesMap[6].id).toBe(30)
			expect(wrapper.vm.filePagesMap[6].startPage).toBe(6)
		})

		it('handles files with zero pages', () => {
			filesStore.files[1].files = [
				{ id: 10, name: 'doc1.pdf', file: '/path/to/doc1.pdf', metadata: { p: 0 } },
				{ id: 20, name: 'doc2.pdf', file: '/path/to/doc2.pdf', metadata: { p: 2 } },
			]

			wrapper.vm.buildFilePagesMap()

			// First file adds no pages, second file starts at page 1
			expect(wrapper.vm.filePagesMap[1]).toBeDefined()
			expect(wrapper.vm.filePagesMap[1].id).toBe(20)
		})

		it('handles empty files array', () => {
			filesStore.files[1].files = []

			wrapper.vm.buildFilePagesMap()

			expect(wrapper.vm.filePagesMap).toEqual({})
		})

		it('handles missing files property', () => {
			delete filesStore.files[1].files

			wrapper.vm.buildFilePagesMap()

			expect(wrapper.vm.filePagesMap).toEqual({})
		})
	})

	describe('RULE: status computation and display', () => {
		it('computes status from document', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN

			expect(wrapper.vm.status).toBe(FILE_STATUS.ABLE_TO_SIGN)
		})

		it('reads numeric status values from the files store', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN

			expect(wrapper.vm.status).toBe(FILE_STATUS.ABLE_TO_SIGN)
		})

		it('identifies draft status', () => {
			filesStore.files[1].status = FILE_STATUS.DRAFT

			expect(wrapper.vm.isDraft).toBe(true)
		})

		it('identifies non-draft status', () => {
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN

			expect(wrapper.vm.isDraft).toBe(false)
		})
	})

	describe('RULE: button variants based on permissions', () => {
		it('save button is primary when canSave is true', () => {
			filesStore.files[1].status = FILE_STATUS.DRAFT

			expect(wrapper.vm.variantOfSaveButton).toBe('primary')
		})

		it('save button is secondary when canSave is false', () => {
			filesStore.files[1].status = FILE_STATUS.SIGNED

			expect(wrapper.vm.variantOfSaveButton).toBe('secondary')
		})

		it('sign button is secondary when canSave is true', () => {
			filesStore.files[1].status = FILE_STATUS.DRAFT

			expect(wrapper.vm.variantOfSignButton).toBe('secondary')
		})

		it('sign button is primary when canSave is false', () => {
			filesStore.files[1].status = FILE_STATUS.SIGNED

			expect(wrapper.vm.variantOfSignButton).toBe('primary')
		})
	})

	describe('RULE: PDF file name generation', () => {
		it('generates file names with extension', () => {
			filesStore.files[1].files = [
				{ name: 'doc1', file: '/path/to/doc1.pdf', metadata: { extension: 'pdf' } },
				{ name: 'doc2', file: '/path/to/doc2.docx', metadata: { extension: 'docx' } },
			]

			expect(wrapper.vm.pdfFileNames).toEqual(['doc1.pdf', 'doc2.docx'])
		})

		it('defaults to pdf extension when not specified', () => {
			filesStore.files[1].files = [
				{ name: 'doc1', file: '/path/to/doc1.pdf', metadata: {} },
			]

			expect(wrapper.vm.pdfFileNames).toEqual(['doc1.pdf'])
		})

		it('handles missing metadata', () => {
			filesStore.files[1].files = [
				{ name: 'doc1', file: '/path/to/doc1.pdf' },
			]

			expect(wrapper.vm.pdfFileNames).toEqual(['doc1.pdf'])
		})
	})

	describe('RULE: PDF files extraction', () => {
		it('extracts file objects from files array', () => {
			const file1 = '/path/to/file1.pdf'
			const file2 = '/path/to/file2.pdf'

			filesStore.files[1].files = [
				{ name: 'doc1', file: file1 },
				{ name: 'doc2', file: file2 },
			]

			expect(wrapper.vm.pdfFiles).toEqual([file1, file2])
		})

		it('filters out files without file object', () => {
			const file1 = '/path/to/file1.pdf'

			filesStore.files[1].files = [
				{ name: 'doc1', file: file1 },
				{ name: 'doc2', file: null },
				{ name: 'doc3' },
			]

			expect(wrapper.vm.pdfFiles).toEqual([file1])
		})

		it('returns empty array when no files', () => {
			filesStore.files[1].files = []

			expect(wrapper.vm.pdfFiles).toEqual([])
		})

		it('falls back to the current document file when there are no child files', () => {
			filesStore.files[1].files = []
			filesStore.files[1].name = 'test'
			filesStore.files[1].file = '/path/to/single-file.pdf'
			filesStore.files[1].metadata = { extension: 'pdf', p: 1 }

			expect(wrapper.vm.pdfFiles).toEqual(['/path/to/single-file.pdf'])
			expect(wrapper.vm.pdfFileNames).toEqual(['test.pdf'])
		})

		it('supports current document file objects with nested URLs', () => {
			filesStore.files[1].files = []
			filesStore.files[1].name = 'test'
			filesStore.files[1].file = { url: '/path/to/single-file.pdf' }
			filesStore.files[1].metadata = { extension: 'pdf', p: 1 }

			expect(wrapper.vm.pdfFiles).toEqual(['/path/to/single-file.pdf'])
			expect(wrapper.vm.pdfFileNames).toEqual(['test.pdf'])
		})

		it('falls back to the document uuid when no direct file URL is present', () => {
			wrapper.vm.document.files = []
			wrapper.vm.document.file = null
			wrapper.vm.document.uuid = 'uuid-123'
			wrapper.vm.document.name = 'draft-document'
			wrapper.vm.document.metadata = { extension: 'pdf', p: 1 }

			expect(wrapper.vm.pdfFiles).toEqual(['/apps/libresign/p/pdf/uuid-123'])
			expect(wrapper.vm.pdfFileNames).toEqual(['draft-document.pdf'])
		})

		it('ignores placeholder document files without a renderable PDF URL', () => {
			wrapper.vm.document.files = [{ id: 10, name: 'placeholder.pdf', file: null, metadata: { extension: 'pdf', p: 1 } }]
			wrapper.vm.document.file = null
			wrapper.vm.document.uuid = 'uuid-123'
			wrapper.vm.document.name = 'draft-document'
			wrapper.vm.document.metadata = { extension: 'pdf', p: 1 }

			expect(wrapper.vm.pdfFiles).toEqual(['/apps/libresign/p/pdf/uuid-123'])
			expect(wrapper.vm.pdfFileNames).toEqual(['draft-document.pdf'])
		})

		it('extracts file objects from nested files array payload', () => {
			const file1 = '/path/to/file1.pdf'
			const file2 = '/path/to/file2.pdf'

			filesStore.files[1].files = [
				{ id: 10, files: [{ file: file1 }] },
				{ id: 20, files: [{ file: file2 }] },
			]

			expect(wrapper.vm.pdfFiles).toEqual([file1, file2])
		})

		it('extracts file URLs from nested file objects', () => {
			const file1 = '/path/to/file1.pdf'
			const file2 = '/path/to/file2.pdf'

			filesStore.files[1].files = [
				{ id: 10, file: { url: file1 } },
				{ id: 20, file: { url: file2 } },
			]

			expect(wrapper.vm.pdfFiles).toEqual([file1, file2])
		})
	})

	describe('RULE: page height retrieval', () => {
		it('retrieves correct page height from file metadata', () => {
			filesStore.files[1].files = [
				{
					id: 10,
					file: '/path/to/doc1.pdf',
					metadata: {
						d: [
							{ w: 595.28, h: 841.89 },
							{ w: 600.0, h: 600.0 },
							{ w: 612.0, h: 792.0 },
						],
					},
				},
			]

			expect(wrapper.vm.getPageHeightForFile(10, 1)).toBe(841.89)
			expect(wrapper.vm.getPageHeightForFile(10, 2)).toBe(600.0)
			expect(wrapper.vm.getPageHeightForFile(10, 3)).toBe(792.0)
		})

		it('returns undefined for non-existent file', () => {
			filesStore.files[1].files = [
				{ id: 10, file: '/path/to/doc1.pdf', metadata: { d: [{ w: 595.28, h: 841.89 }] } },
			]

			expect(wrapper.vm.getPageHeightForFile(999, 1)).toBeUndefined()
		})

		it('returns undefined for non-existent page', () => {
			filesStore.files[1].files = [
				{ id: 10, file: '/path/to/doc1.pdf', metadata: { d: [{ w: 595.28, h: 841.89 }] } },
			]

			expect(wrapper.vm.getPageHeightForFile(10, 5)).toBeUndefined()
		})
	})

	describe('RULE: signer selection state management', () => {
		it('initializes with no signer selected', () => {
			expect(wrapper.vm.signerSelected).toBe(null)
		})

		it('forwards actions slot to Signer component', async () => {
			filesStore.files[1].signers = [{ email: 'john@example.com' }]

			const wrapperWithSlots = mount(VisibleElements, {
				slots: {
					actions: '<span class="slot-action">Action</span>',
				},
				global: {
					stubs: {
						NcModal: { template: '<div><slot /></div>' },
						NcNoteCard: true,
						NcChip: true,
						NcButton: true,
						NcLoadingIcon: true,
						PdfEditor: true,
						Signer: {
							props: ['signerIndex', 'event'],
							template: '<div class="signer-stub"><slot name="actions" /></div>',
						},
					},
				},
			}) as unknown as VisibleElementsWrapper
			wrapperWithSlots.vm.modal = true
			await wrapperWithSlots.vm.$nextTick()

			expect(wrapperWithSlots.find('.slot-action').exists()).toBe(true)
		})

		it('stops adding signer clears selection', () => {
			wrapper.vm.signerSelected = { email: 'test@example.com' }

			wrapper.vm.stopAddSigner()

			expect(wrapper.vm.signerSelected).toBe(null)
		})

		it('hides the selected signer while placement mode is active', async () => {
			filesStore.files[1].signers = [
				{ signRequestId: 101, displayName: 'Admin Name' },
				{ signRequestId: 202, displayName: 'Second Signer' },
			]

			const wrapperWithSignerList = mount(VisibleElements, {
				global: {
					stubs: {
						NcModal: { template: '<div><slot /></div>' },
						NcNoteCard: true,
						NcChip: true,
						NcButton: true,
						NcLoadingIcon: true,
						PdfEditor: true,
						Signer: {
							props: ['signerIndex'],
							template: '<div class="signer-stub">{{ signerIndex }}</div>',
						},
					},
				},
			}) as unknown as VisibleElementsWrapper

			wrapperWithSignerList.vm.modal = true
			await wrapperWithSignerList.vm.$nextTick()

			expect(wrapperWithSignerList.findAll('.signer-stub')).toHaveLength(2)

			wrapperWithSignerList.vm.signerSelected = filesStore.files[1].signers?.[0] ?? null
			await wrapperWithSignerList.vm.$nextTick()

			expect(wrapperWithSignerList.findAll('.signer-stub')).toHaveLength(1)
			expect(wrapperWithSignerList.text()).not.toContain('0')
		})

		it('returns to signer list after placing a visible element', async () => {
			filesStore.files[1].signers = [
				{ signRequestId: 101, displayName: 'Admin Name' },
				{ signRequestId: 202, displayName: 'Second Signer' },
			]
			filesStore.files[1].files = [
				{ id: 10, name: 'test.pdf', file: 'https://example.com/test.pdf', metadata: { p: 1 } },
			]

			const wrapperWithPdfEditorEvent = mount(VisibleElements, {
				global: {
					stubs: {
						NcModal: { template: '<div><slot /></div>' },
						NcNoteCard: true,
						NcChip: true,
						NcButton: {
							template: '<button @click="$emit(\'click\')"><slot /></button>',
						},
						NcLoadingIcon: true,
						PdfEditor: {
							template: '<div class="pdf-editor-stub" @click="$emit(\'pdf-editor:adding-ended\')" />',
						},
						Signer: {
							props: ['signerIndex'],
							template: '<div class="signer-stub">{{ signerIndex }}</div>',
						},
					},
				},
			}) as unknown as VisibleElementsWrapper

			await wrapperWithPdfEditorEvent.vm.showModal()
			wrapperWithPdfEditorEvent.vm.signerSelected = filesStore.files[1].signers?.[0] ?? null
			await wrapperWithPdfEditorEvent.vm.$nextTick()

			expect(wrapperWithPdfEditorEvent.find('button').text()).toContain('Cancel')
			expect(wrapperWithPdfEditorEvent.findAll('.signer-stub')).toHaveLength(1)

			await wrapperWithPdfEditorEvent.find('.pdf-editor-stub').trigger('click')
			await wrapperWithPdfEditorEvent.vm.$nextTick()

			expect(wrapperWithPdfEditorEvent.vm.signerSelected).toBe(null)
			expect(wrapperWithPdfEditorEvent.text()).not.toContain('Cancel')
			expect(wrapperWithPdfEditorEvent.findAll('.signer-stub')).toHaveLength(2)
		})
	})

	describe('RULE: modal state management', () => {
		it('initializes with modal closed', () => {
			expect(wrapper.vm.modal).toBe(false)
		})

		it('renders the sign-details action wrapper inside the modal sidebar', async () => {
			const wrapperWithModalContent = mount(VisibleElements, {
				global: {
					stubs: {
						NcModal: { template: '<div class="modal-stub"><slot /></div>' },
						NcNoteCard: true,
						NcChip: true,
						NcButton: true,
						NcLoadingIcon: true,
						PdfEditor: true,
						Signer: true,
					},
				},
			}) as unknown as VisibleElementsWrapper
			wrapperWithModalContent.vm.modal = true
			await wrapperWithModalContent.vm.$nextTick()

			expect(wrapperWithModalContent.find('.sign-details__actions').exists()).toBe(true)
		})

		it('closeModal resets all modal state', () => {
			wrapper.vm.modal = true
			wrapper.vm.elementsLoaded = true
			wrapper.vm.signerSelected = { email: 'test@example.com' }
			filesStore.loading = true

			wrapper.vm.closeModal()

			expect(wrapper.vm.modal).toBe(false)
			expect(wrapper.vm.elementsLoaded).toBe(false)
			expect(wrapper.vm.signerSelected).toBe(null)
			expect(filesStore.loading).toBe(false)
		})
	})

	describe('RULE: document name with extension', () => {
		it('appends extension when available', () => {
			filesStore.files[1].name = 'contract'
			filesStore.files[1].metadata = { extension: 'pdf' }

			expect(wrapper.vm.documentNameWithExtension).toBe('contract.pdf')
		})

		it('returns name without extension when not available', () => {
			filesStore.files[1].name = 'contract.pdf'
			filesStore.files[1].metadata = {}

			expect(wrapper.vm.documentNameWithExtension).toBe('contract.pdf')
		})

		it('handles missing metadata for document name', () => {
			filesStore.files[1].name = 'contract'
			delete filesStore.files[1].metadata

			expect(wrapper.vm.documentNameWithExtension).toBe('contract')
		})
	})

	describe('RULE: modal open constraints', () => {
		it('does not open modal when user cannot create signature requests', async () => {
			wrapper.vm.canRequestSign = false

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(false)
		})

		it('opens modal in read-only mode when the current user is only an observer', async () => {
			wrapper.vm.canRequestSign = false
			filesStore.canRequestSign = false
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN
			filesStore.files[1].signers = [
				{
					displayName: 'Observer Me',
					me: true,
					participantRole: 'observer',
					signRequestId: 10,
				},
				{
					displayName: 'Signer Name',
					me: false,
					participantRole: 'signer',
					signRequestId: 11,
				},
			]
			filesStore.files[1].visibleElements = [{
				elementId: 1,
				fileId: 1,
				signRequestId: 11,
				type: 'signature',
				coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 },
			}]
			filesStore.files[1].nodeId = 100
			filesStore.files[1].uuid = 'file-uuid'

			expect(filesStore.isObservingOnly()).toBe(true)

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(true)
			expect(wrapper.vm.isReadOnly).toBe(true)
			expect(wrapper.vm.canSave).toBe(false)
		})

		it('does not open modal when sign-elements capability disabled', async () => {
			vi.mocked(getCapabilities).mockReturnValueOnce({
				libresign: {
					config: {
						'sign-elements': {
							'is-available': false,
							'full-signature-width': 200,
							'full-signature-height': 100,
						},
					},
				},
			})
			wrapper.unmount()
			wrapper = createWrapper()

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(false)
		})

		it('opens modal to review elements placed before the capability was disabled', async () => {
			vi.mocked(getCapabilities).mockReturnValueOnce({
				libresign: {
					config: {
						'sign-elements': {
							'is-available': false,
							'full-signature-width': 200,
							'full-signature-height': 100,
						},
					},
				},
			})
			filesStore.files[1].visibleElements = [{
				elementId: 7,
				fileId: 1,
				signRequestId: 3,
				coordinates: { page: 1, width: 10, height: 10, left: 0, top: 0 },
			}]
			filesStore.files[1].uuid = 'uuid-123'
			filesStore.files[1].metadata = { extension: 'pdf', p: 1 }
			wrapper.unmount()
			wrapper = createWrapper()

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(true)
		})

		it('does not allow saving while reviewing with the capability disabled', async () => {
			vi.mocked(getCapabilities).mockReturnValueOnce({
				libresign: {
					config: {
						'sign-elements': {
							'is-available': false,
							'full-signature-width': 200,
							'full-signature-height': 100,
						},
					},
				},
			})
			filesStore.files[1].visibleElements = [{
				elementId: 7,
				fileId: 1,
				signRequestId: 3,
				coordinates: { page: 1, width: 10, height: 10, left: 0, top: 0 },
			}]
			wrapper.unmount()
			wrapper = createWrapper()

			expect(wrapper.vm.canSave).toBe(false)
		})

		it('loads files when opening modal with empty file list', async () => {
			filesStore.files[1].files = []
			;(vi.mocked(axios).get as ReturnType<typeof vi.fn>).mockResolvedValue({
				data: {
					ocs: {
						data: {
							data: [
								{ id: 10, name: 'doc1', metadata: { p: 1 } },
							],
						},
					},
				},
			})

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(true)
			expect(filesStore.loading).toBe(false)
			expect(filesStore.files[1].files).toHaveLength(1)
		})

		it('uses the current document PDF without fetching child files', async () => {
			wrapper.vm.document.files = []
			wrapper.vm.document.file = null
			wrapper.vm.document.uuid = 'uuid-123'
			wrapper.vm.document.metadata = { extension: 'pdf', p: 1 }
			;(vi.mocked(axios).get as ReturnType<typeof vi.fn>).mockClear()
			fetchMock.mockClear()
			await wrapper.vm.$nextTick()

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(true)
			expect(filesStore.loading).toBe(false)
			expect(vi.mocked(axios).get).not.toHaveBeenCalled()
			expect(fetchMock).toHaveBeenCalledWith('/apps/libresign/p/pdf/uuid-123')
			expect(wrapper.vm.pdfFiles).toEqual(['/apps/libresign/p/pdf/uuid-123'])
		})

		it('uses nested file URLs from the current document without fetching child files', async () => {
			wrapper.vm.document.files = []
			wrapper.vm.document.file = { url: '/path/to/current-document.pdf' }
			wrapper.vm.document.metadata = { extension: 'pdf', p: 1 }
			;(vi.mocked(axios).get as ReturnType<typeof vi.fn>).mockClear()
			fetchMock.mockClear()
			await wrapper.vm.$nextTick()

			await wrapper.vm.showModal()

			expect(wrapper.vm.modal).toBe(true)
			expect(filesStore.loading).toBe(false)
			expect(vi.mocked(axios).get).not.toHaveBeenCalled()
			expect(fetchMock).toHaveBeenCalledWith('/path/to/current-document.pdf')
			expect(wrapper.vm.pdfFiles).toEqual(['/path/to/current-document.pdf'])
		})
	})

	describe('RULE: signer selection requires pdf editor', () => {
		it('clears selection when pdf editor cannot start adding', () => {
				Object.defineProperty(wrapper.vm.$, 'refs', {
					value: {
						pdfEditor: {
							startAddingSigner: vi.fn(() => false),
							cancelAdding: vi.fn(),
						},
					},
					configurable: true,
				})

			wrapper.vm.onSelectSigner({ email: 'test@example.com' })

			expect(wrapper.vm.signerSelected).toBe(null)
		})

		it('starts adding when a signer component emits select', async () => {
			const startAddingSigner = vi.fn(() => true)
			Object.defineProperty(wrapper.vm.$, 'refs', {
				value: {
					pdfEditor: {
						startAddingSigner,
						cancelAdding: vi.fn(),
						$refs: {
							pdfElements: {
								isAddingMode: true,
							},
						},
					},
				},
				configurable: true,
			})

			wrapper.vm.onSelectSigner({ email: 'local@example.com' })
			await wrapper.vm.$nextTick()

			expect(startAddingSigner).toHaveBeenCalledWith(
				expect.objectContaining({ email: 'local@example.com' }),
				{ width: 200, height: 100 },
			)
			expect(wrapper.vm.signerSelected).toEqual(expect.objectContaining({ email: 'local@example.com' }))
		})
	})

	describe('RULE: buildVisibleElements mapping', () => {
		it('maps elements to correct file and signer', () => {
			filesStore.files[1].files = [
				{
					id: 10,
					name: 'doc1',
					file: '/path/to/doc1.pdf',
					metadata: { p: 2, d: [{ w: 80, h: 100 }, { w: 80, h: 100 }] },
					signers: [
						{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any,
					],
				},
				{
					id: 20,
					name: 'doc2',
					file: '/path/to/doc2.pdf',
					metadata: { p: 1, d: [{ w: 160, h: 200 }] },
					signers: [
						{ signRequestId: 202, identifyMethods: [{ method: 'email', value: 'b', requirement: 'optional' }] } as any,
					],
				},
			]

			wrapper.vm.buildFilePagesMap()
				Object.defineProperty(wrapper.vm.$, 'refs', {
					value: {
						pdfEditor: {
							$refs: {
								pdfElements: {
									getAllObjects: (docIndex: number) => {
							if (docIndex === 0) {
								return [
									{
										signer: {
											identifyMethods: [{ method: 'email', value: 'a' }],
											element: { elementId: 'el1' },
										},
										pageNumber: 1,
										x: 10,
										y: 20,
										width: 30,
										height: 40,
									},
								]
							}
							return [
								{
									signer: {
										identifyMethods: [{ method: 'email', value: 'b' }],
										element: { elementId: 'el2' },
									},
									pageNumber: 1,
									x: 15,
									y: 25,
									width: 35,
									height: 45,
								},
							]
									},
								},
							},
						},
					},
					configurable: true,
				})
			const result = wrapper.vm.buildVisibleElements()

			expect(result).toHaveLength(2)
			expect(result[0].fileId).toBe(10)
			expect(result[0].signRequestId).toBe(101)
			expect(result[0].coordinates.page).toBe(1)
			expect(result[1].fileId).toBe(20)
			expect(result[1].signRequestId).toBe(202)
			expect(result[1].coordinates.page).toBe(1)
		})

		const mockEditorObjects = (objects: unknown[], objectsDocIndex = 0) => {
			Object.defineProperty(wrapper.vm.$, 'refs', {
				value: {
					pdfEditor: {
						$refs: {
							pdfElements: {
								getAllObjects: (docIndex: number) => (docIndex === objectsDocIndex ? objects : []),
							},
						},
					},
				},
				configurable: true,
			})
		}

		const savedElement = {
			elementId: 7,
			fileId: 10,
			signRequestId: 101,
			type: 'signature',
			coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 },
		}

		it.each([
			{
				action: 'moving and resizing',
				box: { x: 50, y: 60, width: 70, height: 25 },
				expected: { left: 50, top: 60, width: 70, height: 25 },
			},
			{
				action: 'clicking without moving',
				box: { x: 39.99999999999997, y: 39.99999999999997, width: 29.99999999999998, height: 39.99999999999997 },
				expected: { left: 40, top: 40, width: 30, height: 40 },
			},
			{
				action: 'moving to fractional coordinates',
				box: { x: 144.3, y: 130.7, width: 30.8, height: 40.6 },
				expected: { left: 144, top: 130, width: 30, height: 40 },
			},
		])('saves the box coordinates after $action', ({ box, expected }) => {
			filesStore.files[1].files = [{
				id: 10,
				name: 'doc1',
				file: '/path/to/doc1.pdf',
				metadata: { p: 2, d: [{ w: 595, h: 842 }, { w: 595, h: 842 }] },
				signers: [{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any],
			}]
			wrapper.vm.buildFilePagesMap()
			mockEditorObjects([{
				signer: { signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a' }] },
				visibleElement: { ...savedElement, coordinates: { ...savedElement.coordinates, page: 2, left: 40, top: 40 } },
				pageNumber: 2,
				...box,
			}])

			expect(wrapper.vm.buildVisibleElements()).toEqual([{
				type: 'signature',
				fileId: 10,
				signRequestId: 101,
				elementId: 7,
				coordinates: { page: 2, ...expected },
			}])
		})

		it('saves a saved element for the signer it was reassigned to', () => {
			filesStore.files[1].files = [{
				id: 10,
				name: 'doc1',
				file: '/path/to/doc1.pdf',
				metadata: { p: 1, d: [{ w: 80, h: 100 }] },
				signers: [
					{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any,
					{ signRequestId: 102, identifyMethods: [{ method: 'email', value: 'b', requirement: 'optional' }] } as any,
				],
			}]
			wrapper.vm.buildFilePagesMap()
			mockEditorObjects([{
				signer: { signRequestId: 102, identifyMethods: [{ method: 'email', value: 'b' }] },
				visibleElement: savedElement,
				pageNumber: 1,
				x: 10,
				y: 20,
				width: 30,
				height: 40,
			}])

			const [element] = wrapper.vm.buildVisibleElements()
			expect(element.signRequestId).toBe(102)
			expect(element.elementId).toBe(7)
		})

		it.each([
			{ action: 'keeps the signer', signRequestId: 101 },
			{ action: 'saves the signer it was reassigned to', signRequestId: 102 },
		])('keeps a saved element where it is stored while its page is not measured and $action', ({ signRequestId }) => {
			filesStore.files[1].files = [{
				id: 10,
				name: 'doc1',
				file: '/path/to/doc1.pdf',
				metadata: { p: 1 },
				signers: [
					{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any,
					{ signRequestId: 102, identifyMethods: [{ method: 'email', value: 'b', requirement: 'optional' }] } as any,
				],
			}]
			wrapper.vm.buildFilePagesMap()
			mockEditorObjects([{
				signer: { signRequestId },
				visibleElement: savedElement,
				pageNumber: 1,
				x: 99,
				y: 99,
				width: 30,
				height: 40,
			}])

			expect(wrapper.vm.buildVisibleElements()).toEqual([{
				type: 'signature',
				fileId: 10,
				signRequestId,
				elementId: 7,
				coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 },
			}])
		})

		it('keeps a saved element in its own document when only another document has a page count', () => {
			const signers = [{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any]
			filesStore.files[1].files = [
				{ id: 20, name: 'other', file: '/path/to/other.pdf', metadata: { p: 1, d: [{ w: 80, h: 100 }] }, signers },
				{ id: 10, name: 'doc1', file: '/path/to/doc1.pdf', metadata: {}, signers },
			]
			wrapper.vm.buildFilePagesMap()
			mockEditorObjects([{
				signer: { signRequestId: 101 },
				visibleElement: savedElement,
				pageNumber: 1,
				x: 50,
				y: 50,
				width: 30,
				height: 40,
			}], 1)

			expect(wrapper.vm.buildVisibleElements()).toEqual([
				expect.objectContaining({ elementId: 7, fileId: 10, coordinates: savedElement.coordinates }),
			])
		})

		it.each([
			{ order: 'after the original', copyFirst: false },
			{ order: 'before the original', copyFirst: true },
		])('saves a copy of a saved element listed $order as a new element and keeps the original in place', ({ copyFirst }) => {
			filesStore.files[1].files = [{
				id: 10,
				name: 'doc1',
				file: '/path/to/doc1.pdf',
				metadata: { p: 2, d: [{ w: 80, h: 100 }, { w: 80, h: 100 }] },
				signers: [{ signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a', requirement: 'optional' }] } as any],
			}]
			wrapper.vm.buildFilePagesMap()
			const signer = { signRequestId: 101, identifyMethods: [{ method: 'email', value: 'a' }] }
			const original = { id: 'obj-original', visibleElementObjectId: 'obj-original', signer, visibleElement: savedElement, pageNumber: 2, x: 10, y: 20, width: 30, height: 40 }
			// The editor's Duplicate action copies every field and gives the copy a new id.
			// Moved to page 1, the copy is listed before the original.
			const copy = { ...original, id: 'obj-copy', pageNumber: copyFirst ? 1 : 2, x: 22, y: 32 }
			mockEditorObjects(copyFirst ? [copy, original] : [original, copy])

			const saved = wrapper.vm.buildVisibleElements()

			expect(saved).toHaveLength(2)
			expect(saved).toContainEqual({
				type: 'signature',
				fileId: 10,
				signRequestId: 101,
				elementId: 7,
				coordinates: { page: 2, left: 10, top: 20, width: 30, height: 40 },
			})
			expect(saved).toContainEqual({
				type: 'signature',
				fileId: 10,
				signRequestId: 101,
				coordinates: { page: copyFirst ? 1 : 2, left: 22, top: 32, width: 30, height: 40 },
			})
		})

		it('falls back to the only file signer when placed object lacks signer identifiers', () => {
			filesStore.files[1].id = 1
			filesStore.files[1].name = 'contract'
			filesStore.files[1].metadata = { p: 1, d: [{ w: 120, h: 200 }] }
			filesStore.files[1].signers = [
				{
					signRequestId: 501,
					displayName: 'Admin Name',
					email: 'admin@email.tld',
					identifyMethods: [{ method: 'account', value: 'admin', requirement: 'required' }],
				} as any,
			]

			wrapper.vm.buildFilePagesMap()
			Object.defineProperty(wrapper.vm.$, 'refs', {
				value: {
					pdfEditor: {
						$refs: {
							pdfElements: {
								getAllObjects: () => ([{
									signer: {
										displayName: 'Admin Name',
										email: 'admin@email.tld',
									},
									pageNumber: 1,
									x: 10,
									y: 20,
									width: 30,
									height: 40,
								}]),
							},
						},
					},
				},
				configurable: true,
			})

			const result = wrapper.vm.buildVisibleElements()

			expect(result).toHaveLength(1)
			expect(result[0].signRequestId).toBe(501)
			expect(result[0].fileId).toBe(1)
		})

		it('falls back to raw pdfDocuments objects when getAllObjects is empty', () => {
			filesStore.files[1].id = 1
			filesStore.files[1].name = 'contract'
			filesStore.files[1].metadata = { p: 1, d: [{ w: 120, h: 200 }] }
			filesStore.files[1].signers = [
				{
					signRequestId: 601,
					displayName: 'Admin Name',
					identifyMethods: [{ method: 'account', value: 'admin', requirement: 'required' }],
				} as any,
			]

			wrapper.vm.buildFilePagesMap()
			Object.defineProperty(wrapper.vm.$, 'refs', {
				value: {
					pdfEditor: {
						$refs: {
							pdfElements: {
								getAllObjects: () => [],
								pdfDocuments: [{
									allObjects: [[{
										signer: {
											displayName: 'Admin Name',
											identifyMethods: [{ method: 'account', value: 'admin' }],
										},
										x: 10,
										y: 20,
										width: 30,
										height: 40,
									}]],
								}],
							},
						},
					},
				},
				configurable: true,
			})

			const result = wrapper.vm.buildVisibleElements()

			expect(result).toHaveLength(1)
			expect(result[0].signRequestId).toBe(601)
			expect(result[0].coordinates.page).toBe(1)
		})
	})

	describe('RULE: save handles success and error', () => {
		it('closes modal and shows success after save', async () => {
			wrapper.vm.modal = true
			filesStore.saveOrUpdateSignatureRequest = vi.fn().mockResolvedValue({ message: 'ok' })
				Object.defineProperty(wrapper.vm.$, 'refs', {
					value: {
						pdfEditor: {
							cancelAdding: vi.fn(),
							$refs: { pdfElements: { getAllObjects: () => [] } },
						},
					},
					configurable: true,
				})
			filesStore.files[1].files = []

			const result = await wrapper.vm.save()

			expect(result).toBe(true)
			expect(showSuccess).toHaveBeenCalled()
			expect(wrapper.vm.modal).toBe(false)
		})

		it('shows error message when save fails', async () => {
			filesStore.saveOrUpdateSignatureRequest = vi.fn().mockRejectedValue({
				response: { data: { ocs: { data: { message: 'save failed' } } } },
			})
				Object.defineProperty(wrapper.vm.$, 'refs', {
					value: {
						pdfEditor: {
							cancelAdding: vi.fn(),
							$refs: { pdfElements: { getAllObjects: () => [] } },
						},
					},
					configurable: true,
				})
			filesStore.files[1].files = []

			const result = await wrapper.vm.save()

			expect(result).toBe(false)
			expect(showError).toHaveBeenCalledWith('save failed')
		})

		it('shows the refusal and keeps the dialog open when the server refuses the positions', async () => {
			wrapper.vm.modal = true
			filesStore.saveOrUpdateSignatureRequest = vi.fn().mockResolvedValue({
				success: false,
				message: 'only one visible signature is allowed',
			})
			Object.defineProperty(wrapper.vm.$, 'refs', {
				value: {
					pdfEditor: {
						cancelAdding: vi.fn(),
						$refs: { pdfElements: { getAllObjects: () => [] } },
					},
				},
				configurable: true,
			})
			filesStore.files[1].files = []

			const result = await wrapper.vm.save()

			expect(result).toBe(false)
			expect(showError).toHaveBeenCalledWith('only one visible signature is allowed')
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.modal).toBe(true)
			expect(wrapper.vm.loading).toBe(false)
		})
	})

	describe('RULE: signing from the dialog opens the sign page', () => {
		const initialLocation = window.location

		beforeEach(() => {
			Object.defineProperty(window, 'location', {
				configurable: true,
				value: { pathname: '/apps/files/files/1', href: '/apps/files/files/1' },
			})
			filesStore.files[1].status = FILE_STATUS.ABLE_TO_SIGN
			filesStore.files[1].signers = [{ me: true, sign_request_uuid: 'valid-uuid' }]
		})

		afterEach(() => {
			Object.defineProperty(window, 'location', { configurable: true, value: initialLocation })
		})

		// The Files sidebar tab mounts the dialog without installing the router
		it('goes to the sign page after saving, also without a router in the app', async () => {
			filesStore.saveOrUpdateSignatureRequest = vi.fn().mockResolvedValue({ message: 'saved' })

			await wrapper.vm.goToSign()

			expect(window.location.href).toBe('/apps/libresign/f/sign/valid-uuid/pdf')
		})

		it.each([
			{ label: 'saving fails', save: () => Promise.reject(new Error('failed')) },
			{ label: 'the server refuses the positions', save: () => Promise.resolve({ success: false, message: 'refused' }) },
		])('stays on the page when $label', async ({ save }) => {
			filesStore.saveOrUpdateSignatureRequest = vi.fn().mockImplementation(save)

			await wrapper.vm.goToSign()

			expect(window.location.href).toBe('/apps/files/files/1')
		})
	})

	describe('RULE: aggregateVisibleElementsByFiles', () => {
		it.each([
			{
				label: 'undefined input',
				input: undefined,
				expected: [],
			},
			{
				label: 'null input',
				input: null,
				expected: [],
			},
			{
				label: 'empty array',
				input: [],
				expected: [],
			},
			{
				label: 'mixed files with invalid entries',
				input: [
					{ id: 545, visibleElements: [{ elementId: 185, fileId: 545, signRequestId: 603, type: 'signature', coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } }] },
					{ id: 999, visibleElements: null },
					{ id: 546, visibleElements: [{ elementId: 186, fileId: 546, signRequestId: 604, type: 'signature', coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } }] },
				],
				expected: [
					{ elementId: 185, fileId: 545, signRequestId: 603, type: 'signature', coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } },
					{ elementId: 186, fileId: 546, signRequestId: 604, type: 'signature', coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } },
				],
			},
			{
				label: 'preserves order when a file has multiple elements',
				input: [
					{
						id: 100,
						visibleElements: [
							{ elementId: 1, fileId: 100, signRequestId: 601, type: 'signature', coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } },
							{ elementId: 2, fileId: 100, signRequestId: 602, type: 'signature', coordinates: { page: 2, left: 11, top: 21, width: 31, height: 41 } },
						],
					},
					{ id: 200, visibleElements: [{ elementId: 3, fileId: 200, signRequestId: 603, type: 'signature', coordinates: { page: 1, left: 12, top: 22, width: 32, height: 42 } }] },
				],
				expected: [
					{ elementId: 1, fileId: 100, signRequestId: 601, type: 'signature', coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } },
					{ elementId: 2, fileId: 100, signRequestId: 602, type: 'signature', coordinates: { page: 2, left: 11, top: 21, width: 31, height: 41 } },
					{ elementId: 3, fileId: 200, signRequestId: 603, type: 'signature', coordinates: { page: 1, left: 12, top: 22, width: 32, height: 42 } },
				],
			},
		])('handles $label', ({ input, expected }) => {
			expect(wrapper.vm.aggregateVisibleElementsByFiles(input)).toEqual(expected)
		})
	})

	describe('RULE: fetchFiles updates document files and visible elements', () => {
		it.each([
			{
				label: 'applies aggregated visible elements when available',
				childFiles: [
					{ id: 545, name: 'file1.pdf', visibleElements: [{ type: 'signature', elementId: 185, fileId: 545, signRequestId: 603, coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } }] },
					{ id: 546, name: 'file2.pdf', visibleElements: [{ type: 'signature', elementId: 186, fileId: 546, signRequestId: 604, coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } }] },
				],
				initialVisibleElements: [{ type: 'signature', elementId: 999, fileId: 1, signRequestId: 600, coordinates: { page: 1, left: 1, top: 2, width: 3, height: 4 } }],
				expectedVisibleElements: [
					{ type: 'signature', elementId: 185, fileId: 545, signRequestId: 603, coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } },
					{ type: 'signature', elementId: 186, fileId: 546, signRequestId: 604, coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } },
				],
			},
			{
				label: 'keeps existing visibleElements when aggregated result is empty',
				childFiles: [
					{ id: 545, name: 'file1.pdf', visibleElements: [] },
					{ id: 546, name: 'file2.pdf' },
				],
				initialVisibleElements: [{ type: 'signature', elementId: 999, fileId: 1, signRequestId: 600, coordinates: { page: 1, left: 1, top: 2, width: 3, height: 4 } }],
				expectedVisibleElements: [{ type: 'signature', elementId: 999, fileId: 1, signRequestId: 600, coordinates: { page: 1, left: 1, top: 2, width: 3, height: 4 } }],
			},
		])('$label', async ({ childFiles, initialVisibleElements, expectedVisibleElements }) => {
			filesStore.files[1].id = 544
			filesStore.files[1].files = []
			filesStore.files[1].visibleElements = initialVisibleElements

			;(vi.mocked(axios).get as ReturnType<typeof vi.fn>).mockResolvedValue({
				data: {
					ocs: {
						data: {
							data: childFiles,
						},
					},
				},
			})

			await wrapper.vm.fetchFiles()

			expect(wrapper.vm.document.files).toEqual(childFiles)
			expect(wrapper.vm.document.visibleElements).toEqual(expectedVisibleElements)
		})

		it('uses signer visibleElements when file-level visibleElements is empty', async () => {
			filesStore.files[1].id = 544
			filesStore.files[1].files = []
			filesStore.files[1].visibleElements = []

			const childFiles = [
				{
					id: 545,
					name: 'file1.pdf',
					visibleElements: [],
					signers: [
						{
							signRequestId: 603,
							visibleElements: [{ type: 'signature', elementId: 185, fileId: 545, signRequestId: 603, coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } }],
						},
					],
				},
				{
					id: 546,
					name: 'file2.pdf',
					visibleElements: [],
					signers: [
						{
							signRequestId: 604,
							visibleElements: [{ type: 'signature', elementId: 186, fileId: 546, signRequestId: 604, coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } }],
						},
					],
				},
			]

			;(vi.mocked(axios).get as ReturnType<typeof vi.fn>).mockResolvedValue({
				data: {
					ocs: {
						data: {
							data: childFiles,
						},
					},
				},
			})

			await wrapper.vm.fetchFiles()

			expect(wrapper.vm.document.visibleElements).toEqual([
				{ type: 'signature', elementId: 185, fileId: 545, signRequestId: 603, coordinates: { page: 1, left: 10, top: 20, width: 30, height: 40 } },
				{ type: 'signature', elementId: 186, fileId: 546, signRequestId: 604, coordinates: { page: 1, left: 15, top: 25, width: 35, height: 45 } },
			])
		})
	})
})
