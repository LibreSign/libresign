/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import IdentifySigner from '../../../components/Request/IdentifySigner.vue'
import RequestSignatureTab from '../../../components/RightSidebar/RequestSignatureTab.vue'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../../constants.js'
import { useFilesStore } from '../../../store/files.js'
import { usePoliciesStore } from '../../../store/policies.ts'

const { identifyMethodsPolicy, signedCopyMailPolicy } = vi.hoisted(() => ({
	identifyMethodsPolicy: {
		policyKey: 'identify_methods',
		effectiveValue: [
			{ name: 'account', enabled: true, friendly_name: 'Account' },
			{ name: 'email', enabled: true, friendly_name: 'Email' },
		],
		sourceScope: 'system',
		visible: true,
		editableByCurrentActor: true,
		allowedValues: [],
		canSaveAsUserDefault: false,
		canUseAsRequestOverride: true,
		preferenceWasCleared: false,
		blockedBy: null,
	},
	signedCopyMailPolicy: {
		policyKey: 'signed_copy_mail',
		effectiveValue: { enabled: true, link_validity_days: 30 },
		sourceScope: 'system',
		visible: true,
		editableByCurrentActor: true,
		allowedValues: [],
		canSaveAsUserDefault: false,
		canUseAsRequestOverride: false,
		preferenceWasCleared: false,
		blockedBy: null,
	},
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app: string, key: string, defaultValue: unknown) => {
		if (key === 'can_request_sign') {
			return true
		}
		if (key === 'effective_policies') {
			return {
				policies: {
					identify_methods: identifyMethodsPolicy,
					signed_copy_mail: signedCopyMailPolicy,
				},
			}
		}
		return defaultValue
	}),
}))
vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: vi.fn(() => ({
		libresign: { config: { 'sign-elements': { 'is-available': true } } },
	})),
}))
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: vi.fn(() => ({ uid: 'requester', displayName: 'Requester' })),
}))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
	showWarning: vi.fn(),
}))
vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string, params?: Record<string, string | number>) => {
		let out = `https://cloud.example.com/ocs/v2.php${path}`
		for (const [k, v] of Object.entries(params ?? {})) {
			out = out.replace(`{${k}}`, String(v))
		}
		return out
	}),
	generateUrl: vi.fn((path: string) => path),
	getRootUrl: vi.fn(() => ''),
}))
vi.mock('@libresign/pdf-elements', () => ({
	setWorkerPath: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => {
	const fn = vi.fn() as ReturnType<typeof vi.fn> & {
		get: ReturnType<typeof vi.fn>
		post: ReturnType<typeof vi.fn>
		put: ReturnType<typeof vi.fn>
		patch: ReturnType<typeof vi.fn>
		delete: ReturnType<typeof vi.fn>
	}
	fn.get = vi.fn()
	fn.post = vi.fn()
	fn.put = vi.fn()
	fn.patch = vi.fn()
	fn.delete = vi.fn()
	return { default: fn }
})

const axiosMock = axios as unknown as ReturnType<typeof vi.fn> & {
	get: ReturnType<typeof vi.fn>
}

describe('RequestSignatureTab -> IdentifySigner reload preserves sendSignedCopy', () => {
	let wrapper: VueWrapper | null = null

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.clearAllMocks()
		axiosMock.mockResolvedValue({
			data: { ocs: { data: { id: 42, uuid: 'file-uuid-42', status: 0, signers: [] } } },
		})
		usePoliciesStore().setPolicies({
			identify_methods: identifyMethodsPolicy,
			signed_copy_mail: signedCopyMailPolicy,
		})
	})

	afterEach(() => {
		wrapper?.unmount()
		wrapper = null
	})

	async function mountSidebarAfterPageReload() {
		const filesStore = useFilesStore()
		axiosMock.get.mockImplementation(async (url: string) => {
			if (url.includes('/api/v1/file/validate/file_id/42')) {
				return {
					data: {
						ocs: {
							data: {
								id: 42,
								uuid: 'file-uuid-42',
								name: 'contract.pdf',
								status: FILE_STATUS.DRAFT,
								nodeType: 'file',
								signatureFlow: 'parallel',
								signersCount: 1,
								signers: [{
									signRequestId: 101,
									displayName: 'Original Name',
									participantRole: 'signer',
									status: SIGN_REQUEST_STATUS.DRAFT,
									statusText: 'Draft',
									email: 'signer@example.com',
									identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
									sendSignedCopy: true,
									signed: null,
								}],
							},
						},
					},
				}
			}
			return {
				data: {
					ocs: {
						data: {
							policies: {
								identify_methods: identifyMethodsPolicy,
								signed_copy_mail: signedCopyMailPolicy,
							},
						},
					},
				},
			}
		})

		// 1. Initial list load after page reload omits detail-only sendSignedCopy.
		await filesStore.addFile({
			id: 42,
			uuid: 'file-uuid-42',
			name: 'contract.pdf',
			status: FILE_STATUS.DRAFT,
			nodeType: 'file',
			signatureFlow: 'parallel',
			signersCount: 1,
			signers: [{
				signRequestId: 101,
				displayName: 'Original Name',
				participantRole: 'signer',
				status: SIGN_REQUEST_STATUS.DRAFT,
				statusText: 'Draft',
				email: 'signer@example.com',
				identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
				signed: null,
			}],
		}, { detailsLoaded: false })
		filesStore.selectFile(42)
		filesStore.canRequestSign = true

		// 2. Mount real RequestSignatureTab so onMounted triggers ensureCurrentFileDetail -> fetchFileDetail
		// and clicking edit invokes RequestSignatureTab's real editSigner -> toIdentifySignerToEdit path.
		wrapper = mount(RequestSignatureTab, {
			global: {
				stubs: {
					NcListItem: {
						props: ['name', 'linkAriaLabel'],
						emits: ['click'],
						template: '<li><a :aria-label="linkAriaLabel" @click="$emit(\'click\', $event)">{{ name }}</a></li>',
					},
					NcDialog: {
						props: ['name'],
						template: '<div role="dialog" :aria-label="name"><slot /></div>',
					},
					NcAppSidebar: { template: '<div><slot /></div>' },
					NcAppSidebarTab: { template: '<div><slot /></div>' },
					NcIconSvgWrapper: true,
					SignerSelect: true,
					VisibleElements: true,
				},
			},
		})
		await flushPromises()

		await wrapper.get('a[aria-label="Edit signer Original Name"]').trigger('click')
		await flushPromises()

		const signerForms = wrapper.findAllComponents(IdentifySigner)
		expect(signerForms).toHaveLength(1)
		return signerForms[0]
	}

	it('keeps sendSignedCopy: true when opening via RequestSignatureTab after reload, changing only the name, and saving', async () => {
		const signerForm = await mountSidebarAfterPageReload()
		expect(signerForm.props('signerToEdit')).toEqual(expect.objectContaining({
			localKey: 'signer:101',
			displayName: 'Original Name',
			sendSignedCopy: true,
		}))
		expect((signerForm.vm as unknown as { sendSignedCopy: boolean }).sendSignedCopy).toBe(true)

		axiosMock.mockResolvedValueOnce({
			data: { ocs: { data: { id: 42, uuid: 'file-uuid-42', status: 0, signers: [] } } },
		})

		;(signerForm.vm as unknown as { displayName: string }).displayName = 'Updated Name'
		await (signerForm.vm as unknown as { saveSigner: () => Promise<void> }).saveSigner()
		await flushPromises()

		const patchRequest = axiosMock.mock.calls[0][0]
		expect(patchRequest.data.signers).toEqual([
			expect.objectContaining({
				displayName: 'Updated Name',
				sendSignedCopy: true,
			}),
		])
	})

	it('sends sendSignedCopy: false when turning the switch off in RequestSignatureTab edit dialog after reload', async () => {
		const signerForm = await mountSidebarAfterPageReload()
		expect((signerForm.vm as unknown as { sendSignedCopy: boolean }).sendSignedCopy).toBe(true)

		axiosMock.mockResolvedValueOnce({
			data: { ocs: { data: { id: 42, uuid: 'file-uuid-42', status: 0, signers: [] } } },
		})

		;(signerForm.vm as unknown as { sendSignedCopy: boolean }).sendSignedCopy = false
		await (signerForm.vm as unknown as { saveSigner: () => Promise<void> }).saveSigner()
		await flushPromises()

		const patchRequest = axiosMock.mock.calls[0][0]
		expect(patchRequest.data.signers).toEqual([
			expect.objectContaining({
				displayName: 'Original Name',
				sendSignedCopy: false,
			}),
		])
	})
})
