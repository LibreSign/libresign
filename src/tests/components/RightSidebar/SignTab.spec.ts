/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import type { VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import type { Pinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { MockedFunction } from 'vitest'

import SignTab from '../../../components/RightSidebar/SignTab.vue'

import { FILE_STATUS } from '../../../constants.js'
import { useFilesStore } from '../../../store/files.js'
import { useSidebarStore } from '../../../store/sidebar.js'
import { useSignStore } from '../../../store/sign.js'
import type { SignatureMethodsRecord } from '../../../types/index.ts'
import type { TranslationFunction } from '../../test-types.ts'
import type * as initialStateModule from '@nextcloud/initial-state'

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn(),
}))

type SignDocument = {
	id: number
	name: string
	description: string
	status: number
	statusText: string
	url: string
	nodeId: number
	nodeType: 'file' | 'envelope'
	uuid: string
	signers: Array<{
		me?: boolean
		status?: number
		sign_request_uuid?: string
		signatureMethods?: SignatureMethodsRecord
	}>
	visibleElements: Array<Record<string, unknown>>
	settings?: Record<string, unknown>
	[key: string]: unknown
}

type SignTabVm = {
	signEnabled: () => boolean
	getSignRequestUuid: () => string | null
	openSignDocument: () => Promise<void> | void
	onSigned: (data: { signRequestUuid: string }) => Promise<void> | void
	onSigningStarted: (data: { signRequestUuid: string }) => Promise<void> | void
	onRejected: (outcome?: { workflowCanceled?: boolean }) => Promise<void> | void
	shouldReviewBeforeSigning?: boolean
	canOpenSignDocument?: boolean
	showSidebar?: boolean
	activeTab?: string
	show?: boolean
	canShow?: boolean
	isVisible?: boolean
	setActiveTab?: (id?: string | null) => void
	hideSidebar?: () => void
	toggleSidebar?: () => void
	activeSignTab?: () => void
	activeRequestSignatureTab?: () => void
	handleRouteChange?: (routeName?: string) => void
	signStore?: ReturnType<typeof useSignStore>
	sidebarStore?: ReturnType<typeof useSidebarStore>
}

type SignTabWrapper = VueWrapper<SignTabVm>

const createDocument = (overrides: Partial<SignDocument> = {}): SignDocument => ({
	id: 1,
	name: 'Contract.pdf',
	description: 'Contract description',
	status: FILE_STATUS.DRAFT,
	statusText: 'Draft',
	url: '/apps/libresign/f/1',
	nodeId: 1,
	nodeType: 'file',
	uuid: 'document-uuid',
	signers: [],
	visibleElements: [],
	...overrides,
})

describe('SignTab', () => {
	let wrapper: SignTabWrapper | null
	let loadStateMock: MockedFunction<typeof initialStateModule.loadState>
	let signStore: ReturnType<typeof useSignStore>
	let mockRouter: {
		push: MockedFunction<(location: unknown) => Promise<unknown>>
		currentRoute: { value: { path: string } }
	}
	let pinia: Pinia

	const createWrapper = async (routePath = '/'): Promise<SignTabWrapper> => {
		const t: TranslationFunction = (_app, text) => text
		// Create a mock router that the component will use via $router
		mockRouter = {
			push: vi.fn().mockResolvedValue(true),
			currentRoute: {
				value: {
					path: routePath,
				},
			},
		}

		return mount(SignTab, {
			global: {
				plugins: [pinia],
				mocks: {
					$router: mockRouter,
					$route: {
						path: routePath,
					},
					t,
				},
				stubs: {
					NcButton: {
						emits: ['click'],
						template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
						props: ['disabled'],
					},
					NcChip: true,
					Sign: true,
				},
			},
		}) as unknown as SignTabWrapper
	}

	beforeEach(async () => {
		const { loadState } = await import('@nextcloud/initial-state')
		loadStateMock = loadState as MockedFunction<typeof initialStateModule.loadState>
		loadStateMock.mockReset()
		loadStateMock.mockReturnValue(null)

		pinia = createPinia()
		setActivePinia(pinia)
		signStore = useSignStore()
		signStore.document = createDocument()
		if (wrapper) {
			wrapper.unmount()
			wrapper = null
		}
		vi.clearAllMocks()
	})

	describe('RULE: signEnabled checks if document status allows signing', () => {
		it('renders status from the document contract', async () => {
			signStore.document = createDocument({ statusText: 'Draft' })
			wrapper = await createWrapper()

			expect(wrapper.find('.document-status').text()).toContain('Draft')
		})

		it.each([
			{ status: FILE_STATUS.ABLE_TO_SIGN, originalText: 'Ready to sign' },
			{ status: FILE_STATUS.PARTIAL_SIGNED, originalText: 'Partially signed' },
		])('shows approval-specific status only in the document approval route for $status', async ({ status, originalText }) => {
			signStore.document = createDocument({ status, statusText: originalText })
			wrapper = await createWrapper('/f/id-docs/approve/file-uuid')
			expect(wrapper.find('.document-status__text').text()).toBe('waiting for approval')

			wrapper.unmount()
			wrapper = await createWrapper('/f/sign/file-uuid')
			expect(wrapper.find('.document-status__text').text()).toBe(originalText)
		})

		it('returns true for ABLE_TO_SIGN status', async () => {
			signStore.document = createDocument({ status: FILE_STATUS.ABLE_TO_SIGN })
			wrapper = await createWrapper()

			expect(wrapper.vm.signEnabled()).toBe(true)
		})

		it('returns true for PARTIAL_SIGNED status', async () => {
			signStore.document = createDocument({ status: FILE_STATUS.PARTIAL_SIGNED })
			wrapper = await createWrapper()

			expect(wrapper.vm.signEnabled()).toBe(true)
		})

		it('returns false for other statuses', async () => {
			signStore.document = createDocument({ status: FILE_STATUS.SIGNED })
			wrapper = await createWrapper()

			expect(wrapper.vm.signEnabled()).toBe(false)
		})

		it('returns false for DRAFT status', async () => {
			signStore.document = createDocument({ status: FILE_STATUS.DRAFT })
			wrapper = await createWrapper()

			expect(wrapper.vm.signEnabled()).toBe(false)
		})
	})

	describe('RULE: getSignRequestUuid uses the current signer contract', () => {
		it('uses the current signer sign_request_uuid when available', async () => {
			signStore.document = createDocument({
				signers: [{ me: true, sign_request_uuid: 'signer-uuid' }],
			})
			wrapper = await createWrapper()

			expect(wrapper.vm.getSignRequestUuid()).toBe('signer-uuid')
		})

		it('prefers signer uuid even when approver flag is true', async () => {
			signStore.document = createDocument({
				uuid: 'approver-file-uuid',
				settings: { isApprover: true },
				signers: [{ me: true, sign_request_uuid: 'signer-uuid' }],
			})
			wrapper = await createWrapper()

			expect(wrapper.vm.getSignRequestUuid()).toBe('signer-uuid')
		})

		it('does not fall back to a non-current signer', async () => {
			signStore.document = createDocument({
				signers: [
					{ sign_request_uuid: 'first-uuid' },
					{ sign_request_uuid: 'second-uuid' },
				],
			})
			loadStateMock.mockReturnValue(null)
			wrapper = await createWrapper()

			expect(wrapper.vm.getSignRequestUuid()).toBeNull()
		})

		it('falls back to loadState when no current signer uuid is available', async () => {
			loadStateMock.mockReturnValue('state-uuid')
			signStore.document = createDocument()
			wrapper = await createWrapper()

			expect(wrapper.vm.getSignRequestUuid()).toBe('state-uuid')
			expect(loadStateMock).toHaveBeenCalledWith('libresign', 'sign_request_uuid', null)
		})

		it('returns null when all sources empty', async () => {
			loadStateMock.mockReturnValue(null)
			signStore.document = createDocument()
			wrapper = await createWrapper()

			expect(wrapper.vm.getSignRequestUuid()).toBeNull()
		})
	})

	describe('RULE: files list sidebar must send the signer to the review screen before signing', () => {
		it('shows a review-first CTA instead of the embedded signing flow on the files list route', async () => {
			signStore.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				signers: [{ me: true, sign_request_uuid: 'signer-uuid' }],
			})

			wrapper = await createWrapper('/f/filelist/sign')

			expect(wrapper.vm.shouldReviewBeforeSigning).toBe(true)
			expect(wrapper.vm.canOpenSignDocument).toBe(true)
			expect(wrapper.text()).toContain('Open the document to review it before signing.')
			expect(wrapper.text()).toContain('Review and sign document')
			expect(wrapper.findComponent({ name: 'Sign' }).exists()).toBe(false)
		})

		it('routes to the full signing page from the files list CTA', async () => {
			const sidebarStore = useSidebarStore()
			const hideSidebarSpy = vi.spyOn(sidebarStore, 'hideSidebar')
			signStore.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				signers: [{ me: true, sign_request_uuid: 'signer-uuid' }],
			})

			wrapper = await createWrapper('/f/filelist/sign')
			hideSidebarSpy.mockClear()
			mockRouter.push.mockClear()

			await wrapper.find('button').trigger('click')

			expect(hideSidebarSpy).toHaveBeenCalledTimes(1)
			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'SignPDF',
				params: { uuid: 'signer-uuid' },
			})
		})
	})

	describe('RULE: onSigned routes to validation page with isAfterSigned true', () => {
		it('routes to ValidationFile for internal path', async () => {
			wrapper = await createWrapper('/')
			mockRouter.push.mockClear()

			await wrapper.vm.onSigned({ signRequestUuid: 'test-uuid' })

			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'ValidationFile',
				params: { uuid: 'test-uuid' },
				state: { isAfterSigned: true },
			})
		})

		it('routes to ValidationFileExternal for public path', async () => {
			wrapper = await createWrapper('/p/sign/abc')
			mockRouter.push.mockClear()

			await wrapper.vm.onSigned({ signRequestUuid: 'test-uuid' })

			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'ValidationFileExternal',
				params: { uuid: 'test-uuid' },
				state: { isAfterSigned: true },
			})
		})
	})

	describe('RULE: onSigningStarted routes with isAfterSigned false and isAsync true', () => {
		it('routes to ValidationFile with async flag for internal', async () => {
			wrapper = await createWrapper('/')
			mockRouter.push.mockClear()

			await wrapper.vm.onSigningStarted({ signRequestUuid: 'test-uuid' })

			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'ValidationFile',
				params: { uuid: 'test-uuid' },
				state: { isAfterSigned: false, isAsync: true },
			})
		})

		it('routes to ValidationFileExternal with async flag for public', async () => {
			wrapper = await createWrapper('/p/sign/xyz')
			mockRouter.push.mockClear()

			await wrapper.vm.onSigningStarted({ signRequestUuid: 'test-uuid' })

			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'ValidationFileExternal',
				params: { uuid: 'test-uuid' },
				state: { isAfterSigned: false, isAsync: true },
			})
		})
	})

	describe('RULE: mounted lifecycle triggers onSigningStarted for in-progress documents', () => {
		it('calls onSigningStarted when status is SIGNING_IN_PROGRESS', async () => {
			signStore.document = createDocument({
				status: FILE_STATUS.SIGNING_IN_PROGRESS,
				signers: [{ me: true, sign_request_uuid: 'progress-uuid' }],
			})
			wrapper = await createWrapper('/')

			// onSigningStarted should be called in mounted hook and push to router
			expect(mockRouter.push).toHaveBeenCalledWith({
				name: 'ValidationFile',
				params: { uuid: 'progress-uuid' },
				state: { isAfterSigned: false, isAsync: true },
			})
		})

		it('does not call onSigningStarted for other statuses', async () => {
			signStore.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ me: true, sign_request_uuid: 'able-uuid' }],
			})
			wrapper = await createWrapper('/')

			// Should not push for non-SIGNING_IN_PROGRESS status
			expect(mockRouter.push).not.toHaveBeenCalled()
		})

		it('does not call when UUID not available', async () => {
			signStore.document = createDocument({
				status: FILE_STATUS.SIGNING_IN_PROGRESS,
			})
			loadStateMock.mockReturnValue(null)
			wrapper = await createWrapper('/')

			// Should not push when UUID is not available
			expect(mockRouter.push).not.toHaveBeenCalled()
		})
	})

	describe('RULE: signature rejection outcomes in SignTab', () => {
		it('renders canceled notice when document status is CANCELED', async () => {
			signStore.document = createDocument({
				status: FILE_STATUS.CANCELED,
				statusText: 'Canceled',
			})
			wrapper = await createWrapper('/f/sign/test-uuid')

			expect(wrapper.text()).toContain('This signing request has been canceled.')
			expect(wrapper.vm.signEnabled()).toBe(false)
		})

		it('refreshes authenticated file detail and hides sidebar on workflow-canceling rejection', async () => {
			const filesStore = useFilesStore()
			const sidebarStore = useSidebarStore()
			const refreshedDoc = createDocument({
				id: 55,
				uuid: 'doc-55',
				status: FILE_STATUS.CANCELED,
				statusText: 'Canceled',
			})
			const fetchFileDetailSpy = vi.spyOn(filesStore, 'fetchFileDetail').mockResolvedValue(refreshedDoc as never)

			signStore.document = createDocument({
				id: 55,
				uuid: 'doc-55',
				status: FILE_STATUS.ABLE_TO_SIGN,
			})
			sidebarStore.activeSignTab()
			expect(sidebarStore.show).toBe(true)
			wrapper = await createWrapper('/f/sign/test-uuid')

			await wrapper.vm.onRejected({ workflowCanceled: true })

			expect(fetchFileDetailSpy).toHaveBeenCalledWith({ fileId: 55, force: true })
			expect(signStore.document?.status).toBe(FILE_STATUS.CANCELED)
			expect(sidebarStore.show).toBe(false)
		})

		it('refreshes authenticated file detail without hiding sidebar when workflow remains active', async () => {
			const filesStore = useFilesStore()
			const sidebarStore = useSidebarStore()
			const fetchFileDetailSpy = vi.spyOn(filesStore, 'fetchFileDetail').mockResolvedValue(null as never)

			signStore.document = createDocument({
				id: 55,
				uuid: 'doc-55',
				status: FILE_STATUS.ABLE_TO_SIGN,
			})
			sidebarStore.activeSignTab()
			expect(sidebarStore.show).toBe(true)
			wrapper = await createWrapper('/f/sign/test-uuid')

			await wrapper.vm.onRejected({ workflowCanceled: false })

			expect(fetchFileDetailSpy).toHaveBeenCalledWith({ fileId: 55, force: true })
			expect(sidebarStore.show).toBe(true)
		})

		it('does not overwrite newly selected document or hide sidebar if selection changed during rejection refresh', async () => {
			const filesStore = useFilesStore()
			const sidebarStore = useSidebarStore()
			let resolveRefresh!: (value: unknown) => void
			vi.spyOn(filesStore, 'fetchFileDetail').mockImplementation(() => new Promise((resolve) => {
				resolveRefresh = resolve
			}) as never)

			signStore.document = createDocument({
				id: 55,
				uuid: 'doc-55',
				status: FILE_STATUS.ABLE_TO_SIGN,
			})
			sidebarStore.activeSignTab()
			wrapper = await createWrapper('/f/sign/test-uuid')

			const pending = wrapper.vm.onRejected({ workflowCanceled: true })

			// User selects another document while the refresh is in flight
			signStore.document = createDocument({
				id: 99,
				uuid: 'doc-99',
				name: 'Other.pdf',
				status: FILE_STATUS.ABLE_TO_SIGN,
			})

			resolveRefresh(createDocument({
				id: 55,
				uuid: 'doc-55',
				status: FILE_STATUS.CANCELED,
				statusText: 'Canceled',
			}))
			await pending

			expect(signStore.document?.id).toBe(99)
			expect(signStore.document?.name).toBe('Other.pdf')
			expect(sidebarStore.show).toBe(true)
		})

		it('does not fetch authenticated file detail on public signing routes', async () => {
			const filesStore = useFilesStore()
			const fetchFileDetailSpy = vi.spyOn(filesStore, 'fetchFileDetail').mockResolvedValue(null as never)

			signStore.document = createDocument({
				id: 55,
				status: FILE_STATUS.ABLE_TO_SIGN,
			})
			wrapper = await createWrapper('/p/sign/public-uuid')

			await wrapper.vm.onRejected({ workflowCanceled: false })

			expect(fetchFileDetailSpy).not.toHaveBeenCalled()
		})
	})
})
