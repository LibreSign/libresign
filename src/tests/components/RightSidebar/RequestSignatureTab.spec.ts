/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { useFilesStore as useFilesStoreType } from '../../../store/files.js'

import axios from '@nextcloud/axios'
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import RequestSignatureTab from '../../../components/RightSidebar/RequestSignatureTab.vue'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../../constants.js'
import { useFilesStore } from '../../../store/files.js'
import { usePoliciesStore } from '../../../store/policies.ts'
import { useUserConfigStore } from '../../../store/userconfig.js'
import { PARTICIPANT_ROLE } from '../../../utils/participantRole.ts'

const { capabilitiesState, generateUrlMock } = vi.hoisted(() => ({
	capabilitiesState: { signElementsAvailable: true },
	generateUrlMock: vi.fn((path: string, params?: Record<string, string | number>) => {
		if (!params) {
			return path
		}

		return Object.entries(params).reduce((url, [key, value]) => {
			return url.replace(`{${key}}`, String(value))
		}, path)
	}),
}))

// Mock translation function
;(globalThis as typeof globalThis & { t: (app: string, msg: string) => string }).t = vi.fn((app: string, msg: string) => msg)

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((app, key, defaultValue) => {
		if (key === 'config') {
			return {
				'sign-elements': { 'is-available': true },
				identification_documents: { enabled: false },
				warn_without_visible_signature_fields: true,
			}
		}
		if (key === 'can_request_sign') {
			return true
		}
		if (key === 'effective_policies') {
			return {
				policies: {
					identify_methods: {
						policyKey: 'identify_methods',
						effectiveValue: [
							{ name: 'email', enabled: true, friendly_name: 'Email' },
							{ name: 'phone', enabled: false, friendly_name: 'Phone' },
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
					signature_flow: {
						policyKey: 'signature_flow',
						effectiveValue: 'none',
						sourceScope: 'system',
						visible: true,
						editableByCurrentActor: true,
						allowedValues: ['none', 'parallel', 'ordered_numeric'],
						canSaveAsUserDefault: true,
						canUseAsRequestOverride: true,
						preferenceWasCleared: false,
						blockedBy: null,
					},
				},
			}
		}
		return defaultValue
	}),
}))

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: vi.fn(() => ({
		libresign: {
			config: {
				'sign-elements': { 'is-available': capabilitiesState.signElementsAvailable },
			},
		},
	})),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: vi.fn(() => ({ uid: 'admin', displayName: 'Administrator' })),
}))

vi.mock('@nextcloud/event-bus', () => ({
	subscribe: vi.fn(),
	unsubscribe: vi.fn(),
	emit: vi.fn(),
}))

vi.mock('@nextcloud/dialogs')
vi.mock('../../../logger.js', () => ({
	default: {
		error: vi.fn(),
		warn: vi.fn(),
		info: vi.fn(),
		debug: vi.fn(),
	},
}))
vi.mock('@nextcloud/axios', () => ({
	default: Object.assign(vi.fn(async () => ({ data: { ocs: { data: { id: 1, status: 0, signers: [] } } } })), {
		get: vi.fn(),
		post: vi.fn(),
		put: vi.fn(),
		delete: vi.fn(),
		patch: vi.fn(),
	}),
}))
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path) => `/ocs${path}`),
	generateUrl: (...args: Parameters<typeof generateUrlMock>) => generateUrlMock(...args),
	getRootUrl: vi.fn(() => ''),
}))

vi.mock('@libresign/pdf-elements', () => ({
	setWorkerPath: vi.fn(),
}))

describe('RequestSignatureTab - Critical Business Rules', () => {
	let wrapper: VueWrapper<any>
	let filesStore: ReturnType<typeof useFilesStoreType>
	let userConfigStore: ReturnType<typeof useUserConfigStore>

	it('opens CSV import only for an existing clean owned draft without saving it', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' } })
		const before = JSON.stringify(filesStore.getFile())
		const entry = wrapper.findAll('button').find((button) => button.text().includes('From CSV'))
		expect(entry, 'The persisted draft needs a From CSV entry').toBeDefined()
		await entry!.trigger('click')
		expect(wrapper.findComponent({ name: 'CsvParticipantImportDialog' }).exists()).toBe(true)
		expect(JSON.stringify(filesStore.getFile())).toBe(before)
		expect(axios.post).not.toHaveBeenCalled()
		expect(axios.patch).not.toHaveBeenCalled()
	})

	it('refuses CSV while local request changes would be discarded', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' } })
		filesStore.getEditableFile().name = 'Unsaved name'
		await wrapper.vm.$nextTick()
		expect(wrapper.findAll('button').some((button) => button.text().includes('From CSV'))).toBe(false)
	})

	it('refreshes authoritative old and imported participants without an ordinary replacement save', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' }, signers: [{ signRequestId: 11, displayName: 'Existing' }] })
		const save = vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest')
		const refresh = vi.spyOn(filesStore, 'fetchFileDetail')
		const latest = { ...filesStore.getFile(), signers: [{ signRequestId: 11, displayName: 'Existing' }, { signRequestId: 12, displayName: 'Imported' }], signersCount: 2 }
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: latest } } })
		await wrapper.findAll('button').find((button) => button.text().includes('From CSV'))!.trigger('click')
		wrapper.findComponent({ name: 'CsvParticipantImportDialog' }).vm.$emit('imported')
		await flushPromises()
		expect(refresh).toHaveBeenCalledWith({ fileId: 1, force: true, preserveLocalChanges: true })
		expect(filesStore.getFile()?.signers?.map((signer) => signer.signRequestId)).toEqual([11, 12])
		expect(save).not.toHaveBeenCalled()
		expect(axios.patch).not.toHaveBeenCalled()
	})

	it('does not close or report errors into a reopened importer for the same file', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' } })
		let reject!: (reason: Error) => void
		vi.mocked(axios.get).mockReturnValue(new Promise((_resolve, fail) => {
			reject = fail
		}))
		const open = async () => wrapper.findAll('button').find((button) => button.text().includes('From CSV'))!.trigger('click')
		await open()
		const old = wrapper.findComponent({ name: 'CsvParticipantImportDialog' })
		old.vm.$emit('imported')
		old.vm.$emit('close')
		await wrapper.vm.$nextTick()
		await open()
		reject(new Error('old refresh failed'))
		await flushPromises()
		expect(wrapper.findComponent({ name: 'CsvParticipantImportDialog' }).exists()).toBe(true)
		expect(showError).not.toHaveBeenCalled()
	})

	it('blocks replacement save and send after a confirmed import refresh fails', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' }, signers: [{ signRequestId: 11, displayName: 'A' }] })
		vi.mocked(axios.get).mockRejectedValue(new Error('offline'))
		await wrapper.findAll('button').find((button) => button.text().includes('From CSV'))!.trigger('click')
		wrapper.findComponent({ name: 'CsvParticipantImportDialog' }).vm.$emit('imported')
		await flushPromises()
		for (const status of [0, 1]) {
			const result = await filesStore.saveOrUpdateSignatureRequest({ status })
			expect(result).toMatchObject({ success: false })
		}
		expect(axios).not.toHaveBeenCalled()
		expect(axios.patch).not.toHaveBeenCalled()
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('preserves an in-place local edit made while the CSV refresh GET is pending', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' }, signers: [{ signRequestId: 11, displayName: 'Existing' }] })
		let finish!: (value: Awaited<ReturnType<typeof axios.get>>) => void
		const pending = new Promise<Awaited<ReturnType<typeof axios.get>>>((resolve) => {
			finish = resolve
		})
		vi.mocked(axios.get).mockImplementation(async (url: string) => url.includes('/file/validate/') ? pending : { data: { ocs: { data: null } } })
		await wrapper.findAll('button').find((button) => button.text().includes('From CSV'))!.trigger('click')
		const dialog = wrapper.findComponent({ name: 'CsvParticipantImportDialog' })
		dialog.vm.$emit('imported')
		await wrapper.vm.$nextTick()
		dialog.vm.$emit('close')
		filesStore.getEditableFile().name = 'New local edit while refreshing'
		finish({ data: { ocs: { data: { ...filesStore.getFile(), name: 'Server name', signers: [{ signRequestId: 11 }, { signRequestId: 12 }] } } } } as Awaited<ReturnType<typeof axios.get>>)
		await flushPromises()
		expect(filesStore.getFile()?.name).toBe('New local edit while refreshing')
		expect(showError).not.toHaveBeenCalled()
		expect(await filesStore.saveOrUpdateSignatureRequest({ status: 1 })).toMatchObject({ success: false })
		expect(axios).not.toHaveBeenCalled()
		expect(axios.patch).not.toHaveBeenCalled()
	})

	const createEffectivePoliciesResponse = (policyOverrides: Record<string, unknown> = {}) => ({
		data: {
			ocs: {
				data: {
					policies: {
						signature_flow: {
							policyKey: 'signature_flow',
							effectiveValue: 'none',
							sourceScope: 'system',
							visible: true,
							editableByCurrentActor: true,
							allowedValues: ['none', 'parallel', 'ordered_numeric'],
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: true,
							preferenceWasCleared: false,
							blockedBy: null,
							...policyOverrides,
						},
						add_footer: {
							policyKey: 'add_footer',
							effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>My footer</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
							inheritedValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Team footer</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
							sourceScope: 'user',
							visible: true,
							editableByCurrentActor: true,
							allowedValues: [],
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: true,
							preferenceWasCleared: false,
							blockedBy: null,
						},
						identify_methods: {
							policyKey: 'identify_methods',
							effectiveValue: [
								{ name: 'email', enabled: true, friendly_name: 'Email' },
								{ name: 'phone', enabled: false, friendly_name: 'Phone' },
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
					},
				},
			},
		},
	})

	const createSignatureFlowPolicy = (policyOverrides: Record<string, unknown> = {}) => {
		return createEffectivePoliciesResponse(policyOverrides).data.ocs.data.policies.signature_flow
	}

	async function updateFile(patch: Record<string, unknown>) {
		const current = filesStore.files[1] || { id: 1 }
		const hasSigners = Object.hasOwn(patch, 'signers')
		await filesStore.addFile({
			...current,
			...patch,
			id: 1,
			detailsLoaded: hasSigners ? true : current.detailsLoaded,
		})
		await wrapper.vm.$nextTick()
	}
	const setVmState = async (patch: Record<string, unknown>) => {
		Object.entries(patch).forEach(([key, value]) => {
			(wrapper.vm as unknown as Record<string, unknown>)[key] = value
		})
		await wrapper.vm.$nextTick()
	}
	const updateMethods = async (methods: unknown[]) => {
		await setVmState({ methods })
	}
	const mockEffectivePoliciesAxios = (policyOverrides: Record<string, unknown> = {}) => {
		const response = createEffectivePoliciesResponse(policyOverrides)
		vi.mocked(axios.get).mockImplementation(async (url: string) => {
			if (url.includes('/apps/libresign/api/v1/policies/effective')) {
				return response as Awaited<ReturnType<typeof axios.get>>
			}

			return { data: { ocs: { data: null } } } as Awaited<ReturnType<typeof axios.get>>
		})
		return response.data.ocs.data.policies
	}
	const updateIdentifyMethodsPolicy = async (effectiveValue: unknown) => {
		const policiesStore = usePoliciesStore()
		const policies = mockEffectivePoliciesAxios()
		policiesStore.setPolicies({
			signature_flow: policies.signature_flow,
			add_footer: policies.add_footer,
			identify_methods: {
				...policies.identify_methods,
				effectiveValue,
			},
		})
		await flushPromises()
		await wrapper.vm.$nextTick()
	}
	const updatePolicies = async (policyOverrides: Record<string, unknown>) => {
		const policiesStore = usePoliciesStore()
		policiesStore.setPolicies(mockEffectivePoliciesAxios(policyOverrides))
		await flushPromises()
		await wrapper.vm.$nextTick()
	}
	const updateFooterPolicy = async (policyOverrides: Record<string, unknown>) => {
		const policiesStore = usePoliciesStore()
		const policies = mockEffectivePoliciesAxios()
		policiesStore.setPolicies({
			signature_flow: policies.signature_flow,
			add_footer: {
				...policies.add_footer,
				...policyOverrides,
			},
			identify_methods: policies.identify_methods,
		})
		await flushPromises()
		await wrapper.vm.$nextTick()
	}

	const mountComponent = (realCsv = false) => shallowMount(RequestSignatureTab, {
		mocks: {
			t: (_app: string, text: string) => text,
		},
		global: {
			stubs: {
				CsvParticipantImportDialog: !realCsv,
				EnvelopeFilesList: { name: 'EnvelopeFilesList', template: '<div><slot /></div>' },
				NcDialog: { name: 'NcDialog', template: '<div class="nc-dialog"><slot /><slot name="actions" /></div>' },
				NcButton: {
					name: 'NcButton',
					props: ['disabled', 'variant'],
					emits: ['click'],
					template: '<button :disabled="disabled" @click="$emit(\'click\', $event)"><slot /><slot name="icon" /></button>',
				},
				NcCheckboxRadioSwitch: {
					name: 'NcCheckboxRadioSwitch',
					props: ['modelValue', 'type', 'disabled'],
					emits: ['update:modelValue', 'change'],
					template: '<label class="nc-checkbox-radio-switch"><input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked); $emit(\'change\', $event.target.checked)" /><slot /></label>',
				},
				NcNoteCard: {
					name: 'NcNoteCard',
					props: ['type', 'heading', 'showAlert'],
					template: '<div class="nc-note-card" :data-note-type="type" :data-note-heading="heading"><slot /></div>',
				},
				NcActionInput: true,
				NcActionButton: true,
				NcFormBox: true,
				NcLoadingIcon: true,
				Signers: true,
				SigningProgress: true,
				AccountPlus: true,
				ChartGantt: true,
				FileMultiple: true,
				Send: true,
				Delete: true,
				Bell: true,
				Draw: true,
				Pencil: true,
				MessageText: true,
				OrderNumericAscending: true,
			},
		},
	}) as VueWrapper<any>

	beforeEach(async () => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
		capabilitiesState.signElementsAvailable = true
		generateUrlMock.mockClear()
		vi.mocked(emit).mockClear()
		filesStore = useFilesStore()
		userConfigStore = useUserConfigStore()
		const policiesStore = usePoliciesStore()
		policiesStore.setPolicies(mockEffectivePoliciesAxios())

		await filesStore.addFile({
			id: 1,
			name: 'test.pdf',
			status: FILE_STATUS.DRAFT,
			signers: [],
			detailsLoaded: true,
			nodeType: 'file',
		})
		filesStore.selectFile(1)
		filesStore.canRequestSign = true

		wrapper = mountComponent()
		await flushPromises()
	})

	afterEach(() => {
		wrapper.unmount()
		vi.restoreAllMocks()
	})

	it('keeps original-file writes blocked when navigating during the import POST', async () => {
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' }, signers: [{ signRequestId: 11, email: 'old@example.test' }] })
		wrapper.unmount()
		wrapper = mountComponent(true)
		await flushPromises()
		await wrapper.findAll('button').find((button) => button.text().includes('From CSV'))!.trigger('click')
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: { rows: [{ record: 1, signer: { identifyMethods: [{ method: 'email', value: 'new@example.test' }] }, errors: [] }] } } } })
		const input = wrapper.find('input[type="file"]')
		Object.defineProperty(input.element, 'files', { value: [{ size: 10, arrayBuffer: async () => new TextEncoder().encode('email\nnew@example.test').buffer }] })
		await input.trigger('change')
		await flushPromises()
		await wrapper.find('input[type="checkbox"]').setValue(true)
		let finish!: (value: unknown) => void
		vi.mocked(axios.post).mockImplementationOnce(() => new Promise((resolve) => {
			finish = resolve
		}))
		await wrapper.findAll('button').find((button) => button.text() === 'Import selected')!.trigger('click')
		await filesStore.addFile({ id: 2, uuid: 'other', status: FILE_STATUS.DRAFT, detailsLoaded: true, signers: [] })
		filesStore.selectFile(2)
		await flushPromises()
		expect(wrapper.find('input[type="file"]').exists()).toBe(false)
		finish({ data: { ocs: { data: {} } } })
		await flushPromises()
		vi.mocked(axios).mockResolvedValueOnce({ data: { ocs: { data: { id: 2, uuid: 'other', status: 0, signers: [] } } } })
		expect(await filesStore.saveOrUpdateSignatureRequest()).not.toMatchObject({ success: false })
		vi.mocked(axios).mockClear()
		vi.mocked(axios.patch).mockClear()
		vi.mocked(axios.post).mockClear()
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: null } } })
		filesStore.selectFile(1)
		await flushPromises()
		await wrapper.vm.save()
		await wrapper.vm.confirmRequest()
		expect(axios).not.toHaveBeenCalled()
		expect(axios.patch).not.toHaveBeenCalled()
		expect(axios.post).not.toHaveBeenCalled()
	})

	it.each(['ordinary', 'debounced'])('shows refresh refusal from %s Save without advancing visible elements', async (kind) => {
		filesStore.requireParticipantRefresh(1)
		if (kind === 'ordinary') {
			await wrapper.vm.save()
		} else {
			wrapper.vm.debouncedSave()
			await wrapper.vm.debouncedSave.flush()
		}
		await flushPromises()
		expect(showError).toHaveBeenCalledWith('Reload the document before saving or sending imported participants.')
		expect(emit).not.toHaveBeenCalledWith('libresign:show-visible-elements', expect.anything())
		expect(axios).not.toHaveBeenCalled()
		expect(wrapper.vm.hasLoading).toBe(false)
	})

	it.each(['all', 'single'])('clears busy state after guarded %s Send and keeps another file usable', async (kind) => {
		const signer = { signRequestId: 11, email: 'old@example.test', participantRole: 'signer', status: 0 }
		await updateFile({ uuid: 'csv-draft', requested_by: { userId: 'admin' }, signers: [signer] })
		filesStore.requireParticipantRefresh(1)
		if (kind === 'all') {
			await wrapper.vm.request()
			await wrapper.vm.confirmRequest()
		} else {
			await wrapper.vm.requestSignatureForSigner(signer)
			await wrapper.vm.confirmRequestSigner()
		}
		expect(showError).toHaveBeenCalledWith('Reload the document before saving or sending imported participants.')
		expect(axios).not.toHaveBeenCalled()
		expect(wrapper.vm.hasLoading).toBe(false)
		await filesStore.addFile({ id: 2, uuid: 'clean-other', status: FILE_STATUS.DRAFT, detailsLoaded: true, requested_by: { userId: 'admin' }, signers: [{ ...signer, signRequestId: 22 }] })
		filesStore.selectFile(2)
		await flushPromises()
		expect(wrapper.vm.hasLoading).toBe(false)
		expect(wrapper.vm.showRequestButton).toBe(true)
		vi.mocked(axios).mockResolvedValueOnce({ data: { ocs: { data: { ...filesStore.getFile(), id: 2 } } } })
		await wrapper.vm.save()
		expect(emit).toHaveBeenCalledWith('libresign:show-visible-elements', expect.anything())
		vi.mocked(axios).mockResolvedValueOnce({ data: { ocs: { data: { ...filesStore.getFile(), id: 2, status: 1 } } } })
		if (kind === 'all') {
			await wrapper.vm.request()
			await wrapper.vm.confirmRequest()
			expect(wrapper.vm.showConfirmRequest).toBe(false)
		} else {
			await wrapper.vm.requestSignatureForSigner(filesStore.getFile()!.signers![0])
			await wrapper.vm.confirmRequestSigner()
			expect(wrapper.vm.showConfirmRequestSigner).toBe(false)
		}
		expect(axios).toHaveBeenCalledTimes(2)
		expect(wrapper.vm.hasLoading).toBe(false)
	})

	it('clears single-Send busy state when the signer has no request identity', async () => {
		await wrapper.vm.requestSignatureForSigner({ email: 'missing@example.test' })
		await wrapper.vm.confirmRequestSigner()
		expect(showError).toHaveBeenCalledWith('Signer request not found')
		expect(wrapper.vm.hasLoading).toBe(false)
		expect(axios).not.toHaveBeenCalled()
	})

	it('continues ordinary Save after a genuine successful write', async () => {
		await wrapper.vm.save()
		expect(axios).toHaveBeenCalled()
		expect(emit).toHaveBeenCalledWith('libresign:show-visible-elements', expect.anything())
	})

	describe('RULE: include the current user without selecting an account', () => {
		it('shows the shortcut only for an enabled account method', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			expect(wrapper.vm.canIncludeMyself).toBe(false)
			await updateIdentifyMethodsPolicy([{ name: 'account', enabled: true }])
			expect(wrapper.vm.canIncludeMyself).toBe(true)
		})

		it('hides the shortcut when the current user is already a signer', async () => {
			await updateIdentifyMethodsPolicy([{ name: 'account', enabled: true }])
			await updateFile({
				signers: [{
					displayName: 'Administrator',
					participantRole: PARTICIPANT_ROLE.SIGNER,
					identifyMethods: [{ method: 'account', value: 'admin' }],
				}],
			})
			expect(wrapper.vm.canIncludeMyself).toBe(false)
		})

		it('does not offer self-selection when request editing is forbidden', async () => {
			await updateIdentifyMethodsPolicy([{ name: 'account', enabled: true }])
			filesStore.canRequestSign = false
			expect(wrapper.vm.canIncludeMyself).toBe(false)
		})
	})

	describe('RULE: showDocMdpWarning when DocMDP level prevents changes', () => {
		it('shows warning when DocMDP level is 1 with existing signers', async () => {
			await updateFile({
				docmdpLevel: 1,
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showDocMdpWarning).toBe(true)
		})

		it('hides warning when DocMDP level is not 1', async () => {
			await updateFile({
				docmdpLevel: 2,
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showDocMdpWarning).toBe(false)
		})

		it('hides warning when no signers exist', async () => {
			await updateFile({ docmdpLevel: 1, signers: [] })

			expect(wrapper.vm.showDocMdpWarning).toBe(false)
		})
	})

	describe('RULE: isOriginalFileDeleted detection', () => {
		it('detects when original file is deleted', async () => {
			await updateFile({ metadata: { original_file_deleted: true } })

			expect(wrapper.vm.isOriginalFileDeleted).toBe(true)
		})

		it('returns false when file is not deleted', async () => {
			await updateFile({ metadata: { original_file_deleted: false } })

			expect(wrapper.vm.isOriginalFileDeleted).toBe(false)
		})

		it('returns false when metadata is missing', async () => {
			await updateFile({ metadata: undefined })

			expect(wrapper.vm.isOriginalFileDeleted).toBe(false)
		})
	})

	describe('RULE: isEnvelope detection', () => {
		it('detects envelope by nodeType', async () => {
			await updateFile({ nodeType: 'envelope' })

			expect(wrapper.vm.isEnvelope).toBe(true)
		})

		it('normalizes identify_methods when policy arrives in object payload format', async () => {
			await updateIdentifyMethodsPolicy({
				minimumTotalVerifiedFactors: '2',
				factors: [
					{
						name: 'email',
						signatureMethods: {
							emailToken: { enabled: false },
						},
					},
				],
			})

			expect(wrapper.vm.methods).toHaveLength(1)
			expect(wrapper.vm.methods[0].name).toBe('email')
			expect(wrapper.vm.methods[0].enabled).toBe(true)
		})

		it('returns false for regular file', async () => {
			await updateFile({ nodeType: 'file' })

			expect(wrapper.vm.isEnvelope).toBe(false)
		})
	})

	describe('RULE: envelopeFilesCount calculation', () => {
		it('returns filesCount from document', async () => {
			await updateFile({ filesCount: 5 })

			expect(wrapper.vm.envelopeFilesCount).toBe(5)
		})

		it('defaults to 0 when neither available', () => {
			expect(wrapper.vm.envelopeFilesCount).toBe(0)
		})
	})

	describe('RULE: hasSigners detection', () => {
		it('returns true when document has signers', async () => {
			await updateFile({ signers: [{ email: 'test@example.com', signed: [] }] })

			expect(wrapper.vm.hasSigners).toBe(true)
		})

		it('returns false when signers array is empty', async () => {
			await updateFile({ signers: [] })

			expect(wrapper.vm.hasSigners).toBe(false)
		})

		it('returns false when signers is null', async () => {
			await updateFile({ signers: null })

			expect(wrapper.vm.hasSigners).toBe(false)
		})
	})

	describe('RULE: showPreserveOrder when multiple signers', () => {
		it('shows when document has multiple signers', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})

			expect(wrapper.vm.showPreserveOrder).toBe(true)
		})

		it('hides when document has no signers', async () => {
			await updateFile({ signers: [] })

			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})

		it('hides when document has only one signer', async () => {
			await updateFile({ signers: [{ email: 'test@example.com', signed: [] }] })

			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})

		it('hides when document has one signer and observers', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test@example.com', signed: [], participantRole: 'signer' },
					{ email: 'observer@example.com', signed: [], participantRole: 'observer' },
				],
			})

			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})
	})

	describe('RULE: showRememberSignatureFlow only when signing order is meaningful', () => {
		it('shows when document has multiple signers and user can save preference', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})

			expect(wrapper.vm.showRememberSignatureFlow).toBe(true)
		})

		it('hides when document has only one signer', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showRememberSignatureFlow).toBe(false)
		})

		it('hides when user cannot save preference even with multiple signers', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})
			await updatePolicies({ canSaveAsUserDefault: false })

			expect(wrapper.vm.showRememberSignatureFlow).toBe(false)
		})

		it('hides when effective signature flow policy is fixed to parallel', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})
			await updatePolicies({ effectiveValue: 'parallel', canUseAsRequestOverride: false })

			expect(wrapper.vm.showPreserveOrder).toBe(false)
			expect(wrapper.vm.showRememberSignatureFlow).toBe(false)
		})

		it('hides when effective signature flow policy is fixed to ordered_numeric', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})
			await updatePolicies({ effectiveValue: 'ordered_numeric', canUseAsRequestOverride: false })

			expect(wrapper.vm.showPreserveOrder).toBe(false)
			expect(wrapper.vm.showRememberSignatureFlow).toBe(false)
		})

		it('keeps toggles available when ordered_numeric is only the default and request overrides are still allowed', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})
			await updatePolicies({ effectiveValue: 'ordered_numeric', canUseAsRequestOverride: true })

			expect(wrapper.vm.showPreserveOrder).toBe(true)
			expect(wrapper.vm.showRememberSignatureFlow).toBe(true)
		})
	})

	describe('RULE: footer template selection at request time', () => {
		it('shows template selector when add_footer supports request override and has two options', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
				],
			})
			await updateFooterPolicy({
				canUseAsRequestOverride: true,
				effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Personal template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
				inheritedValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Group template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
			})

			expect(wrapper.vm.showFooterTemplateSelector).toBe(true)
			expect(wrapper.vm.footerTemplateSourceOptions).toHaveLength(2)
		})

		it('builds payload using selected inherited template source', async () => {
			await updateFooterPolicy({
				canUseAsRequestOverride: true,
				effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Personal template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
				inheritedValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Group template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
			})

			wrapper.vm.selectedFooterTemplateSource = 'inherited'
			await wrapper.vm.$nextTick()

			expect(wrapper.vm.getFooterPolicyPayloadForSave()).toContain('Group template')
		})

		it('saves add_footer preference when remember footer template is enabled', async () => {
			vi.mocked(axios.put).mockResolvedValue({
				data: {
					ocs: {
						data: {
							policy: {
								...createEffectivePoliciesResponse().data.ocs.data.policies.add_footer,
								sourceScope: 'user',
							},
						},
					},
				},
			})
			await updateFooterPolicy({
				canSaveAsUserDefault: true,
				canUseAsRequestOverride: true,
			})

			wrapper.vm.rememberFooterTemplate = true
			await wrapper.vm.onFooterTemplateSourceChange()
			await flushPromises()

			expect(axios.put).toHaveBeenCalledWith(
				'/ocs/apps/libresign/api/v1/policies/user/add_footer',
				expect.objectContaining({ value: expect.any(String) }),
			)
		})
	})

	describe('RULE: a frozen request keeps the footer it was sent with', () => {
		const twoTemplates = {
			canSaveAsUserDefault: true,
			canUseAsRequestOverride: true,
			effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Personal template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
			inheritedValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Group template</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}',
		}

		it('does not offer the footer template choice and sends no footer', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				policySnapshotFrozen: true,
				signers: [{ email: 'test1@example.com', signed: [] }],
			})
			await updateFooterPolicy(twoTemplates)

			expect(wrapper.vm.showFooterTemplateSelector).toBe(false)
			expect(wrapper.vm.showRememberFooterTemplate).toBe(false)
			expect(wrapper.vm.getFooterPolicyPayloadForSave()).toBeNull()
		})

		it('keeps the footer template choice while the request is a draft', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				policySnapshotFrozen: false,
				signers: [{ email: 'test1@example.com', signed: [] }],
			})
			await updateFooterPolicy(twoTemplates)

			expect(wrapper.vm.showFooterTemplateSelector).toBe(true)
			expect(wrapper.vm.getFooterPolicyPayloadForSave()).toContain('Personal template')
		})
	})

	describe('RULE: showViewOrderButton for ordered signatures', () => {
		it('shows when signature flow is ordered_numeric', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'test1@example.com', signingOrder: 1, signed: [] },
					{ email: 'test2@example.com', signingOrder: 2, signed: [] },
				],
			})

			expect(wrapper.vm.showViewOrderButton).toBe(true)
		})

		it('shows when signature flow is ordered_numeric', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'test1@example.com', signingOrder: 1, signed: [] },
					{ email: 'test2@example.com', signingOrder: 2, signed: [] },
				],
			})

			expect(wrapper.vm.showViewOrderButton).toBe(true)
		})

		it('hides when signature flow is parallel', async () => {
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})

			expect(wrapper.vm.showViewOrderButton).toBe(false)
		})

		it('hides when only one signer', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showViewOrderButton).toBe(false)
		})
	})

	describe('RULE: showSaveButton permission logic', () => {
		it('shows when user can save and has signers', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showSaveButton).toBe(true)
		})

		it('hides when user cannot save', async () => {
			await updateFile({
				status: FILE_STATUS.SIGNED,
				signers: [{ email: 'test@example.com', signed: ['sig'] }],
			})

			expect(wrapper.vm.showSaveButton).toBe(false)
		})

		it('hides when no signers', async () => {
			await updateFile({ status: FILE_STATUS.DRAFT, signers: [] })

			expect(wrapper.vm.showSaveButton).toBe(false)
		})
	})

	describe('RULE: signature positioning entry point follows sign-elements capability', () => {
		const draftWithSigner = {
			status: FILE_STATUS.DRAFT,
			signatureFlow: 'parallel',
			signers: [{ email: 'test@example.com', signed: [], status: 0 }],
		}

		it('offers the positioning step while the capability is available', async () => {
			await updateFile(draftWithSigner)

			expect(wrapper.vm.isSignElementsAvailable()).toBe(true)
			expect(wrapper.vm.showSaveButton).toBe(true)
		})

		it('hides only the positioning step when the capability is unavailable', async () => {
			capabilitiesState.signElementsAvailable = false
			wrapper = mountComponent()
			await flushPromises()
			await updateFile(draftWithSigner)

			expect(wrapper.vm.showSaveButton).toBe(false)
			expect(wrapper.vm.showRequestButton).toBe(true)
		})

		it('keeps the positioning step reachable to review elements placed before the capability was disabled', async () => {
			capabilitiesState.signElementsAvailable = false
			wrapper = mountComponent()
			await flushPromises()
			await updateFile({
				...draftWithSigner,
				visibleElements: [{
					elementId: 7,
					signRequestId: 3,
					coordinates: { page: 1, width: 10, height: 10, left: 0, top: 0 },
				}],
			})

			expect(wrapper.vm.showSaveButton).toBe(true)
		})

		it('labels the button after the action it performs', async () => {
			await updateFile(draftWithSigner)
			expect(wrapper.vm.saveButtonLabel).toBe('Setup signature positions')

			capabilitiesState.signElementsAvailable = false
			wrapper = mountComponent()
			await flushPromises()
			await updateFile(draftWithSigner)

			expect(wrapper.vm.saveButtonLabel).toBe('Save')
		})

		it('opens the visible elements editor after saving the draft', async () => {
			await updateFile(draftWithSigner)
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ message: 'ok' })

			await wrapper.vm.save()

			expect(vi.mocked(emit)).toHaveBeenCalledWith('libresign:show-visible-elements', expect.anything())
		})
	})

	describe('RULE: showRequestButton permission logic', () => {
		it('shows when user can save and document not requested yet', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{ email: 'test@example.com', signed: [], status: 0 }],
			})

			expect(wrapper.vm.showRequestButton).toBe(true)
		})

		it('hides when document is signed', async () => {
			await updateFile({
				status: FILE_STATUS.SIGNED,
				signers: [{ email: 'test@example.com', signed: ['sig'] }],
			})

			expect(wrapper.vm.showRequestButton).toBe(false)
		})

		it('hides when user cannot save', async () => {
			filesStore.canRequestSign = false
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [{ email: 'test@example.com', signed: [] }],
			})

			expect(wrapper.vm.showRequestButton).toBe(false)
		})

		it('hides request action when only observers are present', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					participantRole: 'observer',
					email: 'witness@example.com',
					signed: [],
					status: 0,
				}],
			})

			expect(wrapper.vm.showRequestButton).toBe(false)
		})
	})

	describe('RULE: signature request requires signers', () => {
		it('shows error toast when requesting signatures with only observers', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					participantRole: 'observer',
					email: 'witness@example.com',
					signed: [],
					status: 0,
				}],
			})

			await wrapper.vm.request()

			expect(showError).toHaveBeenCalledWith('At least one signer is required')
			expect(wrapper.vm.showConfirmRequest).toBe(false)
		})

		it('shows error toast when confirm request API rejects observer-only payload', async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					participantRole: 'signer',
					email: 'signer@example.com',
					signed: [],
					status: 0,
				}],
			})
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({
				success: false,
				message: 'At least one signer is required',
			})

			await wrapper.vm.confirmRequest()

			expect(showError).toHaveBeenCalledWith('At least one signer is required')
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.showConfirmRequest).toBe(false)
		})
	})

	describe('RULE: showSigningProgress when document active', () => {
		it('shows when signingProgressStatus is SIGNING_IN_PROGRESS', async () => {
			await setVmState({ signingProgressStatus: FILE_STATUS.SIGNING_IN_PROGRESS })

			expect(wrapper.vm.showSigningProgress).toBe(true)
		})

		it('hides when signingProgressStatus is not SIGNING_IN_PROGRESS', async () => {
			await setVmState({ signingProgressStatus: FILE_STATUS.DRAFT })

			expect(wrapper.vm.showSigningProgress).toBe(false)
		})
	})

	describe('RULE: modal navigation uses absolute generated URLs', () => {
		it('uses generateUrl for validation modal links', async () => {
			await wrapper.setProps({ useModal: true })
			await updateFile({ uuid: 'validation-uuid' })

			wrapper.vm.validationFile()

			expect(generateUrlMock).toHaveBeenCalledWith('/apps/libresign/p/validation/{uuid}', { uuid: 'validation-uuid' })
			expect(wrapper.vm.modalSrc).toBe('/apps/libresign/p/validation/validation-uuid')
		})

		it('uses generateUrl for signing modal links', async () => {
			await wrapper.setProps({ useModal: true })
			await updateFile({ signers: [{ me: true, sign_request_uuid: 'sign-uuid' }] })

			await wrapper.vm.sign()

			expect(generateUrlMock).toHaveBeenCalledWith('/apps/libresign/p/sign/{uuid}/pdf', { uuid: 'sign-uuid' })
			expect(wrapper.vm.modalSrc).toBe('/apps/libresign/p/sign/sign-uuid/pdf')
		})

		it('uses the file uuid for approver signing modal links', async () => {
			await wrapper.setProps({ useModal: true })
			await updateFile({
				uuid: 'approver-file-uuid',
				signers: [],
				settings: { isApprover: true },
			})
			generateUrlMock.mockClear()

			await wrapper.vm.sign()

			expect(generateUrlMock).toHaveBeenCalledWith('/apps/libresign/p/sign/{uuid}/pdf', { uuid: 'approver-file-uuid' })
			expect(wrapper.vm.modalSrc).toBe('/apps/libresign/p/sign/approver-file-uuid/pdf')
		})

		it('uses the current signer sign_request_uuid when signing root fields are absent', async () => {
			await wrapper.setProps({ useModal: true })
			await updateFile({
				signers: [{ me: true, sign_request_uuid: 'signer-uuid-123' }],
			})
			generateUrlMock.mockClear()

			await wrapper.vm.sign()

			expect(generateUrlMock).toHaveBeenCalledWith('/apps/libresign/p/sign/{uuid}/pdf', { uuid: 'signer-uuid-123' })
			expect(wrapper.vm.modalSrc).toBe('/apps/libresign/p/sign/signer-uuid-123/pdf')
		})

		it('does not use stale sign_request_uuid from initial state when file has no signing UUIDs', async () => {
			vi.mocked(loadState).mockImplementation((_app: string, key: string, defaultValue: unknown) => {
				if (key === 'sign_request_uuid') {
					return 'stale-sign-request-uuid'
				}
				if (key === 'config') {
					return {
						'sign-elements': { 'is-available': true },
						identification_documents: { enabled: false },
						warn_without_visible_signature_fields: true,
					}
				}
				if (key === 'can_request_sign') {
					return true
				}
				return defaultValue
			})

			await wrapper.setProps({ useModal: true })
			await updateFile({
				signers: [],
				settings: { isApprover: false },
			})
			generateUrlMock.mockClear()

			await wrapper.vm.sign()

			expect(generateUrlMock).not.toHaveBeenCalledWith('/apps/libresign/p/sign/{uuid}/pdf', { uuid: 'stale-sign-request-uuid' })
			expect(wrapper.vm.modalSrc).toBe('')
		})
	})

	describe('RULE: canEditSigningOrder when using ordered flow', () => {
		beforeEach(async () => {
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'ordered_numeric',
				signers: [
						{ email: 'test1@example.com', signingOrder: 1 },
						{ email: 'test2@example.com', signingOrder: 2 },
				],
			})
		})

		it('allows editing when flow is ordered_numeric', () => {
			expect(wrapper.vm.canEditSigningOrder(wrapper.vm.filesStore.files[1]!.signers[0]!)).toBe(true)
		})

		it('allows editing when flow is ordered_numeric', async () => {
			await updateFile({ signatureFlow: 'ordered_numeric' })

			expect(wrapper.vm.canEditSigningOrder(wrapper.vm.filesStore.files[1]!.signers[0]!)).toBe(true)
		})

		it('blocks editing when signer has signed', async () => {
			await updateFile({
				signers: [
					{ ...filesStore.files[1]!.signers![0]!, signed: ['signature'] },
					filesStore.files[1]!.signers![1]!,
				],
			})

			expect(wrapper.vm.canEditSigningOrder(wrapper.vm.filesStore.files[1]!.signers[0]!)).toBe(false)
		})

		it('blocks editing when flow is parallel', async () => {
			await updateFile({ signatureFlow: 'parallel' })

			expect(wrapper.vm.canEditSigningOrder(wrapper.vm.filesStore.files[1]!.signers[0]!)).toBe(false)
		})
	})

	describe('RULE: canDelete signer permission', () => {
		it('allows deleting unsigned signer', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
					signers: [{ email: 'test@example.com' }],
			})
				const signer = { email: 'test@example.com' }

			expect(wrapper.vm.canDelete(signer)).toBe(true)
		})

		it('blocks deleting signed signer', () => {
			const signer = { email: 'test@example.com', signed: ['signature'] }

			expect(wrapper.vm.canDelete(signer)).toBe(false)
		})

		it('blocks deleting when array has signature', () => {
			const signer = { email: 'test@example.com', signed: ['sig1', 'sig2'] }

			expect(wrapper.vm.canDelete(signer)).toBe(false)
		})
	})

	describe('RULE: canRequestSignature for individual signer', () => {
		it('allows request when signer unsigned and document able to sign', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					status: 0,
					signRequestId: 10,
				}],
			})
				const signer = { email: 'test@example.com', status: 0, signRequestId: 10 }

			expect(wrapper.vm.canRequestSignature(signer)).toBe(true)
		})

		it('blocks request when signer already signed', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					signed: ['signature'],
					status: 0,
					signRequestId: 10,
				}],
			})
			const signer = { email: 'test@example.com', signed: ['signature'], status: 0, signRequestId: 10 }

			expect(wrapper.vm.canRequestSignature(signer)).toBe(false)
		})

		it('blocks request when document is draft', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					signed: [],
					status: 0,
					signRequestId: 10,
				}],
			})
			const signer = { email: 'test@example.com', signed: [], status: 0, signRequestId: 10 }

			expect(wrapper.vm.canRequestSignature(signer)).toBe(false)
		})
	})

	describe('RULE: canSendReminder for pending signers', () => {
		it('allows reminder when signer unsigned and document able to sign', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					status: 1,
					signRequestId: 10,
				}],
			})
				const signer = { email: 'test@example.com', status: 1, signRequestId: 10 }

			expect(wrapper.vm.canSendReminder(signer)).toBe(true)
		})

		it('allows reminder when document partially signed', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.PARTIAL_SIGNED,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					status: 1,
					signRequestId: 10,
				}],
			})
				const signer = { email: 'test@example.com', status: 1, signRequestId: 10 }

			expect(wrapper.vm.canSendReminder(signer)).toBe(true)
		})

		it('blocks reminder when signer already signed', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					signed: ['signature'],
					status: 1,
					signRequestId: 10,
				}],
			})
			const signer = { email: 'test@example.com', signed: ['signature'], status: 1, signRequestId: 10 }

			expect(wrapper.vm.canSendReminder(signer)).toBe(false)
		})

		it('blocks reminder when document is draft', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					signed: [],
					status: 1,
					signRequestId: 10,
				}],
			})
			const signer = { email: 'test@example.com', signed: [], status: 1, signRequestId: 10 }

			expect(wrapper.vm.canSendReminder(signer)).toBe(false)
		})

		it('blocks reminder for observers', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'observer@example.com',
					status: SIGN_REQUEST_STATUS.OBSERVING,
					signRequestId: 10,
					participantRole: PARTICIPANT_ROLE.OBSERVER,
				}],
			})
			const observer = {
				email: 'observer@example.com',
				status: SIGN_REQUEST_STATUS.OBSERVING,
				signRequestId: 10,
				participantRole: PARTICIPANT_ROLE.OBSERVER,
			}

			expect(wrapper.vm.canSendReminder(observer)).toBe(false)
		})
	})

	describe('RULE: authenticated observer uses a read-only request sidebar', () => {
		it('hides edit and signing actions when the current user only observes', async () => {
			filesStore.canRequestSign = false
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				detailsLoaded: true,
				signatureFlow: 'parallel',
				signers: [
					{
						displayName: 'Observer Me',
						me: true,
						status: SIGN_REQUEST_STATUS.OBSERVING,
						signRequestId: 10,
						participantRole: PARTICIPANT_ROLE.OBSERVER,
						sign_request_uuid: 'observer-uuid',
					},
					{
						displayName: 'Signer Name',
						me: false,
						status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
						signRequestId: 11,
						participantRole: PARTICIPANT_ROLE.SIGNER,
						sign_request_uuid: 'signer-uuid',
					},
				],
			})

			expect(filesStore.isObservingOnly()).toBe(true)
			expect(wrapper.vm.isReadOnlyObserver).toBe(true)
			expect(wrapper.vm.showSaveButton).toBe(false)
			expect(wrapper.vm.showRequestButton).toBe(false)
			expect(wrapper.vm.showViewPositionsButton).toBe(true)
			expect(wrapper.vm.participantListEvent).toBe('')
			expect(filesStore.canSign()).toBe(false)
		})

		it('hides signature position actions when the request has only observers', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				detailsLoaded: true,
				signatureFlow: 'parallel',
				signers: [
					{
						displayName: 'Only Observer',
						me: false,
						status: SIGN_REQUEST_STATUS.DRAFT,
						signRequestId: 10,
						participantRole: PARTICIPANT_ROLE.OBSERVER,
					},
				],
			})

			expect(wrapper.vm.signingParticipantCount).toBe(0)
			expect(wrapper.vm.showsPositionEditor).toBe(false)
			expect(wrapper.vm.showSaveButton).toBe(false)
			expect(wrapper.vm.showViewPositionsButton).toBe(false)
		})
	})

	describe('RULE: resend notifications through the existing endpoint', () => {
		it('blocks concurrent submissions for the same signer and resets after success', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{
					email: 'synthetic@example.invalid',
					signRequestId: 23,
					status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
				}],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			expect(signer).toBeDefined()
			let resolveRequest!: (value: unknown) => void
			const pending = new Promise((resolve) => {
				resolveRequest = resolve
			})
			vi.mocked(axios.post).mockImplementation(async () => pending as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'completed', complete: true, channels: [{ channel: 'mail', state: 'accepted' }] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			const first = wrapper.vm.sendNotify(signer)
			const second = wrapper.vm.sendNotify(signer)
			expect(wrapper.vm.isSendingNotification(signer)).toBe(true)
			expect(vi.mocked(axios.post)).toHaveBeenCalledTimes(1)
			expect(vi.mocked(axios.post)).toHaveBeenCalledWith(
				'/ocs/apps/libresign/api/v1/notify/signer',
				expect.objectContaining({
					fileId: 1,
					signRequestId: 23,
					requestId: expect.stringMatching(/^[a-f0-9]{32}$/),
				}),
			)
			await second
			resolveRequest({ data: { ocs: { data: { message: 'Notification request processed. Delivery is not confirmed.' } } } })
			await first
			expect(wrapper.vm.isSendingNotification(signer)).toBe(false)
			expect(showSuccess).toHaveBeenCalledWith('Notification sent for delivery')
		})

		it('shows only transient success feedback after provider acceptance', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ displayName: 'Synthetic signer', email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.get).mockClear()
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed. Delivery is not confirmed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'completed', complete: true, channels: [{ channel: 'mail', state: 'accepted' }] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(vi.mocked(axios.get)).toHaveBeenCalledWith(
				'/ocs/apps/libresign/api/v1/notify/status',
				expect.objectContaining({
					params: expect.objectContaining({ fileId: 1, signRequestId: 23, requestId: expect.stringMatching(/^[a-f0-9]{32}$/) }),
				}),
			)
			expect(wrapper.find('.notification-issue').exists()).toBe(false)
			expect(showSuccess).toHaveBeenCalledWith('Notification sent for delivery')
			expect(wrapper.vm.isSendingNotification(signer)).toBe(false)
			expect(vi.mocked(axios.get)).toHaveBeenCalledTimes(1)
		})

		it('preserves a specific validation error instead of replacing it with a generic warning', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockRejectedValueOnce({
				response: {
					status: 422,
					data: { ocs: { data: { messages: [{ type: 'danger', message: 'The signer has already signed' }] } } },
				},
			})
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(showError).toHaveBeenCalledWith('The signer has already signed')
			expect(wrapper.find('.notification-issue').exists()).toBe(false)
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('warns about partial or unknown results instead of treating them as a safe retry', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockRejectedValueOnce({
				response: {
					status: 502,
					data: { ocs: { data: { messages: [{ type: 'danger', message: 'Unconfirmed submission' }] } } },
				},
			})
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(showWarning).not.toHaveBeenCalled()
			expect(wrapper.find('.notification-issue').attributes('data-note-type')).toBe('warning')
			expect(wrapper.find('.notification-issue').text()).toContain('Could not check whether the notification was sent')
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('displays a warning with partial and ambiguous provider results', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ displayName: 'Synthetic signer', email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed. Delivery is not confirmed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'attention_required', complete: true, channels: [
					{ channel: 'mail', state: 'accepted' },
					{ channel: 'gateway', state: 'unknown' },
				] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			const card = wrapper.find('.notification-issue')
			expect(card.attributes('data-note-type')).toBe('warning')
			expect(card.text()).toContain('Synthetic signer')
			expect(card.text()).toContain('Some notifications may not have been sent')
			expect(card.find('details').attributes('open')).toBeUndefined()
			expect(card.find('summary').text()).toBe('View sending details')
			expect(card.findAll('dt').map((element) => element.text())).toEqual(['Email', 'Messaging service'])
			expect(card.findAll('dd').map((element) => element.text())).toEqual(['Sent for delivery', 'Not confirmed'])
			expect(showWarning).not.toHaveBeenCalled()
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('isolates mixed-direction signer names and unrecognized delivery methods', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ displayName: 'ليلى <img src=x>', email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Request processed' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'attention_required', complete: true, channels: [{ channel: 'transport-עברית', state: 'unknown' }] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			const card = wrapper.find('.notification-issue')
			const name = card.find('.notification-issue__signer bdi')
			expect(name.attributes('dir')).toBe('auto')
			expect(name.text()).toBe('ليلى <img src=x>')
			expect(card.find('img').exists()).toBe(false)
			const method = card.find('dt bdi')
			expect(method.attributes('dir')).toBe('auto')
			expect(method.text()).toBe('transport-עברית')
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('displays an error only when no provider accepted the message', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'attention_required', complete: true, channels: [{ channel: 'mail', state: 'failed' }] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(wrapper.find('.notification-issue').attributes('data-note-type')).toBe('error')
			expect(wrapper.find('.notification-issue').text()).toContain('Could not send the notification')
			expect(showError).not.toHaveBeenCalled()
			expect(showWarning).not.toHaveBeenCalled()
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('does not show a success toast when the request has no delivery status', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'not_found', complete: true, channels: [] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(wrapper.find('.notification-issue').attributes('data-note-type')).toBe('warning')
			expect(wrapper.find('.notification-issue').text()).toContain('Could not check whether the notification was sent')
			expect(showWarning).not.toHaveBeenCalled()
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('clears a previous warning when a later submission is accepted', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockRejectedValueOnce(new Error('Synthetic timeout'))
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(wrapper.find('.notification-issue').exists()).toBe(true)
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed. Delivery is not confirmed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			vi.mocked(axios.get).mockResolvedValueOnce({
				data: { ocs: { data: { status: 'completed', complete: true, channels: [{ channel: 'mail', state: 'accepted' }] } } },
			} as Awaited<ReturnType<typeof axios.get>>)
			await wrapper.vm.sendNotify(signer)
			await wrapper.vm.$nextTick()
			expect(wrapper.find('.notification-issue').exists()).toBe(false)
		})

		it('allows a new explicit attempt after the previous HTTP request failed', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ email: 'synthetic@example.invalid', signRequestId: 23, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN }],
			})
			const signer = filesStore.getFile()?.signers?.[0]
			vi.mocked(axios.post).mockRejectedValueOnce(new Error('Synthetic transport failure'))
			await wrapper.vm.sendNotify(signer)
			expect(wrapper.vm.isSendingNotification(signer)).toBe(false)
			vi.mocked(axios.post).mockResolvedValueOnce({
				data: { ocs: { data: { message: 'Notification request processed. Delivery is not confirmed.' } } },
			} as Awaited<ReturnType<typeof axios.post>>)
			await wrapper.vm.sendNotify(signer)
			expect(vi.mocked(axios.post)).toHaveBeenCalledTimes(2)
		})
	})

	describe('RULE: canSendObserverNotification for observers', () => {
		it('allows sending a notification when the observer is watching the request', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'observer@example.com',
					status: SIGN_REQUEST_STATUS.OBSERVING,
					signRequestId: 10,
					participantRole: PARTICIPANT_ROLE.OBSERVER,
				}],
			})
			const observer = {
				email: 'observer@example.com',
				status: SIGN_REQUEST_STATUS.OBSERVING,
				signRequestId: 10,
				participantRole: PARTICIPANT_ROLE.OBSERVER,
			}

			expect(wrapper.vm.canSendObserverNotification(observer)).toBe(true)
		})

		it('blocks observer notification while the document is still a draft', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signatureFlow: 'parallel',
				signers: [{
					email: 'observer@example.com',
					status: SIGN_REQUEST_STATUS.DRAFT,
					signRequestId: 10,
					participantRole: PARTICIPANT_ROLE.OBSERVER,
				}],
			})
			const observer = {
				email: 'observer@example.com',
				status: SIGN_REQUEST_STATUS.DRAFT,
				signRequestId: 10,
				participantRole: PARTICIPANT_ROLE.OBSERVER,
			}

			expect(wrapper.vm.canSendObserverNotification(observer)).toBe(false)
		})

		it('blocks observer notification for signing participants', async () => {
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
					signRequestId: 10,
				}],
			})
			const signer = {
				email: 'test@example.com',
				status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
				signRequestId: 10,
			}

			expect(wrapper.vm.canSendObserverNotification(signer)).toBe(false)
		})
	})

	describe('RULE: canCustomizeMessage permission', () => {
		it('allows customizing message when signer unsigned', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signatureFlow: 'parallel',
				signers: [{
					email: 'test@example.com',
					signRequestId: 10,
					identifyMethods: [{ method: 'email' }],
					status: 0,
				}],
			})
			const signer = {
				email: 'test@example.com',
				signRequestId: 10,
				identifyMethods: [{ method: 'email' }],
				status: 0,
			}

			expect(wrapper.vm.canCustomizeMessage(signer)).toBe(true)
		})

		it('blocks customizing when signer signed', () => {
			const signer = { email: 'test@example.com', signed: ['signature'] }

			expect(wrapper.vm.canCustomizeMessage(signer)).toBe(false)
		})
	})

	describe('RULE: signatureFlow calculation with effective policy bootstrap', () => {
		it('refreshes policy state from effective policies endpoint on mount', async () => {
			wrapper.unmount()
			vi.mocked(axios.get).mockImplementation(async (url: string) => {
				if (url.includes('/apps/libresign/api/v1/policies/effective')) {
					return createEffectivePoliciesResponse({
						effectiveValue: 'ordered_numeric',
						sourceScope: 'group',
						canUseAsRequestOverride: false,
						blockedBy: 'group',
					}) as Awaited<ReturnType<typeof axios.get>>
				}

				return { data: { ocs: { data: null } } } as Awaited<ReturnType<typeof axios.get>>
			})

			wrapper = shallowMount(RequestSignatureTab, {
				mocks: {
					t: (_app: string, text: string) => text,
				},
				global: {
					stubs: {
						EnvelopeFilesList: { name: 'EnvelopeFilesList', template: '<div><slot /></div>' },
						NcButton: true,
						NcCheckboxRadioSwitch: true,
						NcNoteCard: true,
						NcActionInput: true,
						NcActionButton: true,
						NcFormBox: true,
						NcLoadingIcon: true,
						Signers: true,
						SigningProgress: true,
						AccountPlus: true,
						ChartGantt: true,
						FileMultiple: true,
						Send: true,
						Delete: true,
						Bell: true,
						Draw: true,
						Pencil: true,
						MessageText: true,
						OrderNumericAscending: true,
					},
				},
			}) as VueWrapper<any>

			await flushPromises()

			expect(wrapper.vm.signatureFlowPolicy.effectiveValue).toBe('ordered_numeric')
			expect(wrapper.vm.signatureFlowPolicy.sourceScope).toBe('group')
			expect(wrapper.vm.signatureFlowPolicy.canUseAsRequestOverride).toBe(false)
		})

		it('returns ordered_numeric when file flow is ordered_numeric', async () => {
			await updateFile({ signatureFlow: 'ordered_numeric' })
			expect(wrapper.vm.signatureFlow).toBe('ordered_numeric')
		})

		it('returns parallel when file flow is parallel', async () => {
			await updateFile({ signatureFlow: 'parallel' })
			expect(wrapper.vm.signatureFlow).toBe('parallel')
		})

		it('returns parallel when file flow is none and no effective policy applies', async () => {
			await updateFile({ signatureFlow: 'none' })
			expect(wrapper.vm.signatureFlow).toBe('parallel')
		})

		it('uses effective policy when file flow is none', async () => {
			await updatePolicies({ effectiveValue: 'ordered_numeric' })
			await updateFile({ signatureFlow: 'none' })
			expect(wrapper.vm.signatureFlow).toBe('ordered_numeric')
		})

		it('uses fixed effective policy even when file flow was parallel', async () => {
			await updatePolicies({ effectiveValue: 'ordered_numeric', canUseAsRequestOverride: false })
			await updateFile({ signatureFlow: 'parallel' })
			expect(wrapper.vm.signatureFlow).toBe('ordered_numeric')
		})

		it('uses fixed effective policy when value comes as object with flow', async () => {
			await updatePolicies({ effectiveValue: { flow: 'ordered_numeric' }, canUseAsRequestOverride: false })
			await updateFile({ signatureFlow: 'parallel' })
			expect(wrapper.vm.signatureFlow).toBe('ordered_numeric')
		})

		it('keeps request-level file flow when policy defaults to ordered_numeric but still allows overrides', async () => {
			await updatePolicies({ effectiveValue: 'ordered_numeric', canUseAsRequestOverride: true })
			await updateFile({ signatureFlow: 'parallel' })
			expect(wrapper.vm.signatureFlow).toBe('parallel')
		})

		it('defaults to parallel when both file and policy are none', async () => {
			await updatePolicies({ effectiveValue: 'none' })
			await updateFile({ signatureFlow: 'none' })
			expect(wrapper.vm.signatureFlow).toBe('parallel')
		})
	})

	describe('RULE: a frozen request keeps the signature flow it was sent with', () => {
		const twoSigners = [
			{ email: 'test1@example.com', signed: [] },
			{ email: 'test2@example.com', signed: [] },
		]

		it('sends the stored flow, none included, instead of the current policy', async () => {
			await updatePolicies({ effectiveValue: 'ordered_numeric' })
			await updateFile({
				status: FILE_STATUS.DRAFT,
				policySnapshotFrozen: true,
				signatureFlow: 'none',
				signers: twoSigners,
			})

			expect(wrapper.vm.signatureFlow).toBe('none')
			expect(wrapper.vm.getSignatureFlowPayloadForSave()).toBe('none')
		})

		it('does not offer the signing order switch', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				signatureFlow: 'parallel',
				signers: twoSigners,
			})

			expect(wrapper.vm.showPreserveOrder).toBe(false)
			expect(wrapper.vm.showRememberSignatureFlow).toBe(false)
		})

		it('is not rewritten by a flow the policy now forces', async () => {
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				signatureFlow: 'parallel',
				signers: twoSigners,
			})
			await updatePolicies({
				canUseAsRequestOverride: false,
				effectiveValue: 'ordered_numeric',
			})

			expect(wrapper.vm.signatureFlow).toBe('parallel')
			expect(filesStore.files[1].signatureFlow).toBe('parallel')
		})

		it('keeps the switch and the computed flow while the request is a draft', async () => {
			await updatePolicies({ effectiveValue: 'ordered_numeric' })
			await updateFile({
				status: FILE_STATUS.DRAFT,
				policySnapshotFrozen: false,
				signatureFlow: 'none',
				signers: twoSigners,
			})

			expect(wrapper.vm.showPreserveOrder).toBe(true)
			expect(wrapper.vm.getSignatureFlowPayloadForSave()).toBe('ordered_numeric')
		})
	})

	describe('RULE: a frozen request keeps the observer profile it was sent with', () => {
		const updateObserverProfilePolicy = async (effectiveValue: boolean) => {
			usePoliciesStore().setPolicies({
				enable_observer_profile: createSignatureFlowPolicy({
					policyKey: 'enable_observer_profile',
					effectiveValue,
					allowedValues: [true, false],
				}),
			})
			await wrapper.vm.$nextTick()
		}
		const storedObserverProfile = (effectiveValue: boolean) => ({
			policy_snapshot: { enable_observer_profile: { effectiveValue, sourceScope: 'system' } },
		})

		it('does not offer observers when the request was sent without the profile', async () => {
			await updateObserverProfilePolicy(true)
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				metadata: storedObserverProfile(false),
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(false)
		})

		it('offers observers when the request was sent with the profile', async () => {
			await updateObserverProfilePolicy(false)
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				metadata: storedObserverProfile(true),
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(true)
		})

		it('uses the first value its documents store when the envelope stores none', async () => {
			await updateObserverProfilePolicy(true)
			await updateFile({
				nodeType: 'envelope',
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				metadata: {},
				files: [
					{ id: 2, metadata: {} },
					{ id: 3, metadata: storedObserverProfile(false) },
					{ id: 4, metadata: storedObserverProfile(true) },
				],
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(false)
		})

		it('keeps Observer hidden after the details load for a request sent without the profile', async () => {
			await updateObserverProfilePolicy(true)
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				metadata: storedObserverProfile(false),
			})
			await updateFile({
				policySnapshotFrozen: true,
				observerProfileEnabled: false,
				metadata: {},
				detailsLoaded: true,
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(false)
			expect(wrapper.text()).toContain('Add signer')
		})

		it('offers Observer when a later response stores the profile after the details said otherwise', async () => {
			await updateObserverProfilePolicy(false)
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				observerProfileEnabled: false,
				metadata: {},
				detailsLoaded: true,
			})
			await updateFile({ metadata: storedObserverProfile(true) })

			expect(wrapper.vm.observerProfileEnabled).toBe(true)
		})

		it('follows the current policy when the request stores no profile', async () => {
			await updateObserverProfilePolicy(true)
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				policySnapshotFrozen: true,
				metadata: {},
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(true)
		})

		it('follows the current policy while the request is a draft', async () => {
			await updateObserverProfilePolicy(true)
			await updateFile({
				status: FILE_STATUS.DRAFT,
				policySnapshotFrozen: false,
				metadata: storedObserverProfile(false),
			})

			expect(wrapper.vm.observerProfileEnabled).toBe(true)
		})
	})

	describe('RULE: isAdminFlowForced detection', () => {
		it('returns true when policy blocks request overrides', async () => {
			await updatePolicies({ canUseAsRequestOverride: false })
			expect(wrapper.vm.isAdminFlowForced).toBe(true)
		})

		it('returns false when policy allows request overrides', async () => {
			await updatePolicies({ canUseAsRequestOverride: true })
			expect(wrapper.vm.isAdminFlowForced).toBe(false)
		})

		it('hides request-level signing order controls when policy state is missing', async () => {
			usePoliciesStore().setPolicies({})
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [] },
					{ email: 'test2@example.com', signed: [] },
				],
			})

			expect(wrapper.vm.isAdminFlowForced).toBe(true)
			expect(wrapper.vm.showSigningOrderOptions).toBe(false)
			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})

		it('hides preserve order switch when policy forces flow', async () => {
			await updatePolicies({
				canUseAsRequestOverride: false,
				effectiveValue: 'ordered_numeric',
			})
			await updateFile({
				signers: [
					{ email: 'test1@example.com' },
					{ email: 'test2@example.com' },
				],
			})
			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})

		it('hides preserve order switch when fixed policy comes as object with flow', async () => {
			await updatePolicies({
				canUseAsRequestOverride: false,
				effectiveValue: { flow: 'ordered_numeric' },
			})
			await updateFile({
				signers: [
					{ email: 'test1@example.com' },
					{ email: 'test2@example.com' },
				],
			})
			expect(wrapper.vm.showPreserveOrder).toBe(false)
		})
	})

	describe('RULE: canSignerActInOrder for ordered signatures', () => {
		it('allows all signers in parallel flow', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'test1@example.com', signingOrder: 1, identifyMethods: [{ method: 'email' }] },
					{ email: 'test2@example.com', signingOrder: 2, identifyMethods: [{ method: 'email' }] },
				],
			})
			const signer2 = filesStore.files[1]!.signers![1]!
			expect(wrapper.vm.canSignerActInOrder(signer2)).toBe(true)
		})

		it('blocks signer when earlier order pending in ordered_numeric', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'test1@example.com', signed: [], signingOrder: 1, identifyMethods: [{ method: 'email' }] },
					{ email: 'test2@example.com', signed: [], signingOrder: 2, identifyMethods: [{ method: 'email' }] },
				],
			})
			const signer2 = filesStore.files[1]!.signers![1]!
			expect(wrapper.vm.canSignerActInOrder(signer2)).toBe(false)
		})

		it('allows signer when earlier signers signed in ordered_numeric', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'test1@example.com', signed: ['sig'], signingOrder: 1, identifyMethods: [{ method: 'email' }] },
					{ email: 'test2@example.com', signed: [], signingOrder: 2, identifyMethods: [{ method: 'email' }] },
				],
			})
			const signer2 = filesStore.files[1]!.signers![1]!
			expect(wrapper.vm.canSignerActInOrder(signer2)).toBe(true)
		})

		it('blocks signer with disabled method', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'test1@example.com', identifyMethods: [{ method: 'sms' }] },
				],
			})
			const signer = filesStore.files[1]!.signers![0]!
			expect(wrapper.vm.canSignerActInOrder(signer)).toBe(false)
		})
	})

	describe('RULE: hasDraftSigners detection for ordered_numeric', () => {
		it('detects draft signers at current order', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1, status: 0 },
					{ email: 'signer2@example.com', signed: [], signingOrder: 2, status: 0 },
				],
			})
			expect(wrapper.vm.hasDraftSigners).toBe(true)
		})

		it('returns false when all signers are pending (status=1)', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1, status: 1 },
					{ email: 'signer2@example.com', signed: [], signingOrder: 2, status: 1 },
				],
			})
			expect(wrapper.vm.hasDraftSigners).toBe(false)
		})

		it('detects draft at order 2 after order 1 signed', async () => {
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'signer1@example.com', signed: ['sig'], signingOrder: 1, status: 2 },
					{ email: 'signer2@example.com', signed: [], signingOrder: 2, status: 0 },
				],
			})
			expect(wrapper.vm.hasDraftSigners).toBe(true)
		})

		it('uses any draft logic for parallel flow', async () => {
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [], status: 0 },
					{ email: 'signer2@example.com', signed: [], status: 1 },
				],
			})
			expect(wrapper.vm.hasDraftSigners).toBe(true)
		})
	})

	describe('RULE: hasSignersWithDisabledMethods warning', () => {
		it('detects signers using disabled methods', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			await updateFile({
				signers: [
					{ email: 'test1@example.com', signed: [], identifyMethods: [{ method: 'sms' }] },
				],
			})
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(true)
		})

		it('returns false when all methods enabled', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				signers: [
					{ email: 'test1@example.com', signed: [], identifyMethods: [{ method: 'email' }] },
				],
			})
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(false)
		})

		it('ignores signed signers when checking disabled methods', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			await updateFile({
				signers: [
					{ email: 'test1@example.com', signed: ['sig'], identifyMethods: [{ method: 'sms' }] },
				],
			})
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(false)
		})

		it('does not treat missing policy catalog as disabled methods', async () => {
			await updateMethods([])
			await updateFile({
				signers: [
					{ email: 'test1@example.com', signed: [], identifyMethods: [{ method: 'email' }] },
				],
			})
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(false)
		})

		it('does not treat unknown identify methods as disabled', async () => {
			await updateMethods([{ name: 'email', enabled: true }])
			await updateFile({
				signers: [
					{ email: 'test1@example.com', signed: [], identifyMethods: [{ method: 'account' }] },
				],
			})
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(false)
		})

		it('hides disabled-methods warning for read-only observers', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			filesStore.canRequestSign = false
			await updateFile({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [
					{
						displayName: 'Observer Me',
						me: true,
						status: SIGN_REQUEST_STATUS.OBSERVING,
						signRequestId: 10,
						participantRole: PARTICIPANT_ROLE.OBSERVER,
						signed: [],
						identifyMethods: [{ method: 'sms' }],
					},
					{
						displayName: 'Signer Name',
						me: false,
						status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
						signRequestId: 11,
						participantRole: PARTICIPANT_ROLE.SIGNER,
						signed: [],
						identifyMethods: [{ method: 'sms' }],
					},
				],
			})
			expect(filesStore.isObservingOnly()).toBe(true)
			expect(wrapper.vm.isReadOnlyObserver).toBe(true)
			expect(wrapper.vm.hasSignersWithDisabledMethods).toBe(false)
		})

		it('hides save button when has signers with disabled methods', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			filesStore.canRequestSign = true
			await updateFile({
				status: FILE_STATUS.DRAFT,
				signers: [
					{ email: 'test1@example.com', signed: [], identifyMethods: [{ method: 'sms' }] },
				],
			})
			expect(wrapper.vm.showSaveButton).toBe(false)
		})
	})

	describe('RULE: onPreserveOrderChange synchronization', () => {
		it('sets ordered_numeric flow when enabling', async () => {
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [] },
				],
			})
			wrapper.vm.onPreserveOrderChange(true)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1].signatureFlow).toBe('ordered_numeric')
		})

			it('persists user preference when remember choice is enabled', async () => {
				vi.mocked(axios.put).mockResolvedValue({
					data: {
						ocs: {
							data: {
								policy: createSignatureFlowPolicy({
									effectiveValue: 'ordered_numeric',
									sourceScope: 'user',
									canSaveAsUserDefault: true,
									canUseAsRequestOverride: true,
								}),
							},
						},
					},
				})
				await updatePolicies({
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
				})
				await updateFile({
					signatureFlow: 'parallel',
					signers: [
						{ email: 'signer1@example.com', signed: [] },
						{ email: 'signer2@example.com', signed: [] },
					],
				})

				wrapper.vm.rememberSignatureFlow = true
				wrapper.vm.onPreserveOrderChange(true)
				await flushPromises()

				expect(axios.put).toHaveBeenCalledWith(
					'/ocs/apps/libresign/api/v1/policies/user/signature_flow',
					{ value: 'ordered_numeric' },
				)
			})

		it('assigns sequential orders when enabling', async () => {
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [] },
					{ email: 'signer2@example.com', signed: [] },
				],
			})
			wrapper.vm.onPreserveOrderChange(true)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1]!.signers![0]!.signingOrder).toBe(1)
			expect(filesStore.files[1]!.signers![1]!.signingOrder).toBe(2)
		})

		it('does not assign signing order numbers to observers when enabling', async () => {
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [], participantRole: 'signer' },
					{ email: 'observer@example.com', signed: [], participantRole: 'observer', signingOrder: 2 },
					{ email: 'signer2@example.com', signed: [], participantRole: 'signer' },
				],
			})
			wrapper.vm.onPreserveOrderChange(true)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1]!.signers![0]!.signingOrder).toBe(1)
			expect(filesStore.files[1]!.signers![1]!.signingOrder).toBeUndefined()
			expect(filesStore.files[1]!.signers![2]!.signingOrder).toBe(2)
		})

		it('reassigns sequential orders when all signers share the same signingOrder', async () => {
			// Signers saved via the API return signingOrder: 1 as default for all of them.
			// The old check (!signer.signingOrder) would skip them because !1 === false,
			// leaving both at order 1 and causing the backend to notify both simultaneously.
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1 },
					{ email: 'signer2@example.com', signed: [], signingOrder: 1 },
				],
			})
			wrapper.vm.onPreserveOrderChange(true)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1]!.signers![0]!.signingOrder).toBe(1)
			expect(filesStore.files[1]!.signers![1]!.signingOrder).toBe(2)
		})

		it('reverts to parallel when disabling', async () => {
			await updatePolicies({
				effectiveValue: 'none',
				canUseAsRequestOverride: true,
			})
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1 },
				],
			})
			wrapper.vm.onPreserveOrderChange(false)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1].signatureFlow).toBe('parallel')
		})

		it('preserves admin flow when disabling user preference', async () => {
			await updatePolicies({
				effectiveValue: 'ordered_numeric',
				canUseAsRequestOverride: false,
			})
			await updateFile({
				signatureFlow: 'ordered_numeric',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1 },
				],
			})
			wrapper.vm.onPreserveOrderChange(false)
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1].signatureFlow).toBe('ordered_numeric')
		})
	})

	describe('RULE: syncPreserveOrderWithFile on file change', () => {
		it('enables preserve order for ordered_numeric flow', async () => {
			await updateFile({ signatureFlow: 'ordered_numeric' })
			wrapper.vm.syncPreserveOrderWithFile()
			expect(wrapper.vm.preserveOrder).toBe(true)
		})

		it('enables preserve order for ordered_numeric flow', async () => {
			await updateFile({ signatureFlow: 'ordered_numeric' })
			wrapper.vm.syncPreserveOrderWithFile()
			expect(wrapper.vm.preserveOrder).toBe(true)
		})

		it('disables preserve order for parallel flow', async () => {
			await updateFile({ signatureFlow: 'parallel' })
			wrapper.vm.syncPreserveOrderWithFile()
			expect(wrapper.vm.preserveOrder).toBe(false)
		})

		it('disables preserve order when admin forces flow', async () => {
			await updatePolicies({
				effectiveValue: 'ordered_numeric',
				canUseAsRequestOverride: false,
			})
			await updateFile({ signatureFlow: 'ordered_numeric' })
			await flushPromises()
			wrapper.vm.syncPreserveOrderWithFile()
			expect(wrapper.vm.isAdminFlowForced).toBe(true)
			expect(wrapper.vm.preserveOrder).toBe(false)
		})

		it('synchronizes stale draft flow and signing orders when policy locks ordered_numeric', async () => {
			await updatePolicies({
				effectiveValue: 'ordered_numeric',
				canUseAsRequestOverride: false,
			})
			await updateFile({
				signatureFlow: 'parallel',
				signers: [
					{ email: 'signer1@example.com', signed: [], signingOrder: 1 },
					{ email: 'signer2@example.com', signed: [], signingOrder: 1 },
				],
			})

			wrapper.vm.syncFileSignatureFlowWithPolicy()

			const syncedFile = filesStore.getEditableFile()
			expect(syncedFile.signatureFlow).toBe('ordered_numeric')
			expect(syncedFile.signers?.[0]?.signingOrder).toBe(1)
			expect(syncedFile.signers?.[1]?.signingOrder).toBe(2)
		})
	})

	describe('RULE: updateSigningOrder and sort signers', () => {
		it('updates signer order and sorts', async () => {
			await updateFile({
				signers: [
					{ email: 'signer1@example.com', signRequestId: 1, signingOrder: 2 },
					{ email: 'signer2@example.com', signRequestId: 2, signingOrder: 3 },
				],
			})
			const signer2 = filesStore.files[1]!.signers![1]!
			wrapper.vm.updateSigningOrder(signer2, '1')
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1]!.signers![0]!.signRequestId).toBe(2)
		})

		it('ignores invalid order values', async () => {
			await updateFile({
				signers: [
					{ email: 'signer1@example.com', signRequestId: 1, signingOrder: 1 },
				],
			})
			const signer1 = filesStore.files[1]!.signers![0]!
			wrapper.vm.updateSigningOrder(signer1, 'invalid')
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1]!.signers![0]!.signingOrder).toBe(1)
		})

		it('handles signer not found gracefully', async () => {
			await updateFile({
				signers: [
					{ email: 'signer1@example.com', signRequestId: 1, signingOrder: 1 },
				],
			})
			const fakeSigner = { localKey: 'signer:999' }
			wrapper.vm.updateSigningOrder(fakeSigner, '2')
			await wrapper.vm.$nextTick()
			expect(filesStore.files[1].signers).toHaveLength(1)
		})
	})

	describe('RULE: enabledMethods filter for modal', () => {
		it('does not propagate legacy signRequestId into signerToEdit', async () => {
			await updateFile({
				signers: [
					{ email: 'signer1@example.com', displayName: 'Signer 1', signRequestId: 42, identifyMethods: [{ method: 'email', value: 'signer1@example.com' }] },
				],
			})

			const signer = filesStore.files[1]!.signers![0]!
			wrapper.vm.editSigner(signer)

			expect(wrapper.vm.signerToEdit.identify).toBeUndefined()
			expect(wrapper.vm.signerToEdit.identifyMethods).toEqual([{ method: 'email', value: 'signer1@example.com' }])
			expect('signRequestId' in wrapper.vm.signerToEdit).toBe(false)
		})

		it('shows all enabled methods when adding new signer', async () => {
			await updateMethods([
				{ name: 'email', enabled: true, friendly_name: 'Email' },
				{ name: 'sms', enabled: true, friendly_name: 'SMS' },
				{ name: 'account', enabled: false, friendly_name: 'Account' },
			])
			await setVmState({ signerToEdit: {} })
			expect(wrapper.vm.enabledMethods).toHaveLength(2)
			expect(wrapper.vm.enabledMethods.map((m: { name: string }) => m.name)).toContain('email')
			expect(wrapper.vm.enabledMethods.map((m: { name: string }) => m.name)).toContain('sms')
		})

		it('shows only signer method when editing even if disabled', async () => {
			await updateMethods([
				{ name: 'email', enabled: true, friendly_name: 'Email' },
				{ name: 'sms', enabled: false, friendly_name: 'SMS' },
			])
			await setVmState({
				signerToEdit: {
					identifyMethods: [{ method: 'sms' }],
				},
			})
			expect(wrapper.vm.enabledMethods).toHaveLength(1)
			expect(wrapper.vm.enabledMethods[0].name).toBe('sms')
		})

		it('detects disabled method for edited signer', async () => {
			await updateMethods([{ name: 'sms', enabled: false }])
			await setVmState({
				signerToEdit: {
					identifyMethods: [{ method: 'sms' }],
				},
			})
			expect(wrapper.vm.isSignerMethodDisabled).toBe(true)
		})
	})

	describe('RULE: warn requesters when signers have no visible signature field (#8323)', () => {
		const alice = {
			signRequestId: 101,
			displayName: 'Alice',
			email: 'alice@example.com',
			participantRole: 'signer',
			status: 0,
		}
		const bob = {
			signRequestId: 102,
			displayName: 'Bob',
			email: 'bob@example.com',
			participantRole: 'signer',
			status: 0,
		}
		const daveObserver = {
			signRequestId: 103,
			displayName: 'Dave',
			email: 'dave@example.com',
			participantRole: 'observer',
			status: 0,
		}

		it('does not show warning when all signing participants have visible signature fields', async () => {
			await updateFile({
				signers: [alice, bob],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 101, type: 'signature', coordinates: { page: 1, left: 10, top: 10 } },
					{ elementId: 2, fileId: 1, signRequestId: 102, type: 'signature', coordinates: { page: 1, left: 20, top: 20 } },
				],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(false)
			expect(wrapper.vm.signersWithoutVisibleSignatureForFullRequest).toEqual([])
			expect(wrapper.text()).toContain('Send signature request?')
			expect(wrapper.text()).not.toContain('Some signers have no visible signature field.')
		})

		it('shows warning with all signers listed when no signing participant has a visible signature field', async () => {
			await updateFile({
				signers: [alice, bob],
				visibleElements: [],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(true)
			expect(wrapper.vm.signersWithoutVisibleSignatureForFullRequest).toHaveLength(2)
			expect(wrapper.text()).toContain('Some signers have no visible signature field.')
			expect(wrapper.text()).toContain('A PDF can be digitally signed without showing a signature on the page.')
			expect(wrapper.text()).toContain('No visible signature:')
			expect(wrapper.text()).toContain('Alice')
			expect(wrapper.text()).toContain('Bob')
			expect(wrapper.text()).toContain('Do not warn me again when signers have no visible signature field')
			expect(wrapper.text()).toContain('You can enable this warning again in LibreSign preferences.')
		})

		it('shows warning with only affected signers when signers are mixed', async () => {
			await updateFile({
				signers: [alice, bob],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 101, type: 'signature', coordinates: { page: 1, left: 10, top: 10 } },
				],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(true)
			expect(wrapper.vm.signersWithoutVisibleSignatureForFullRequest).toEqual([expect.objectContaining({ signRequestId: 102 })])
			expect(wrapper.text()).toContain('Bob')
			const listItems = wrapper.findAll('.nc-dialog ul li')
			expect(listItems.map((li) => li.text())).toContain('Bob')
			expect(listItems.map((li) => li.text())).not.toContain('Alice')
		})

		it('ignores observer participants and does not show warning when only signers are covered', async () => {
			await updateFile({
				signers: [alice, daveObserver],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 101, type: 'signature', coordinates: { page: 1, left: 10, top: 10 } },
				],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(false)
			expect(wrapper.vm.signersWithoutVisibleSignatureForFullRequest).toEqual([])
			expect(wrapper.text()).not.toContain('Dave')
			expect(wrapper.text()).not.toContain('Some signers have no visible signature field.')
		})

		it('does not count text or date fields as visible signature fields', async () => {
			await updateFile({
				signers: [bob],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 102, type: 'text', coordinates: { page: 1, left: 10, top: 10 } },
					{ elementId: 2, fileId: 1, signRequestId: 102, type: 'date', coordinates: { page: 1, left: 20, top: 20 } },
				],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(true)
			expect(wrapper.vm.signersWithoutVisibleSignatureForFullRequest).toEqual([expect.objectContaining({ signRequestId: 102 })])
		})

		it('does not show warning for individual request when selected signer has a visible signature field', async () => {
			await updateFile({
				signers: [alice, bob],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 101, type: 'signature', coordinates: { page: 1, left: 10, top: 10 } },
				],
			})

			await wrapper.vm.requestSignatureForSigner(alice)

			expect(wrapper.vm.showConfirmRequestSigner).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForSingleSigner).toBe(false)
			expect(wrapper.vm.signersWithoutVisibleSignatureForSingleSigner).toEqual([])
			expect(wrapper.text()).not.toContain('Some signers have no visible signature field.')
		})

		it('shows warning for individual request when selected signer has no visible signature field', async () => {
			await updateFile({
				signers: [alice, bob],
				visibleElements: [
					{ elementId: 1, fileId: 1, signRequestId: 101, type: 'signature', coordinates: { page: 1, left: 10, top: 10 } },
				],
			})

			await wrapper.vm.requestSignatureForSigner(bob)

			expect(wrapper.vm.showConfirmRequestSigner).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForSingleSigner).toBe(true)
			expect(wrapper.vm.signersWithoutVisibleSignatureForSingleSigner).toEqual([expect.objectContaining({ signRequestId: 102 })])
			expect(wrapper.text()).toContain('Some signers have no visible signature field.')
			expect(wrapper.text()).toContain('Bob')
		})

		it('hides warning when warn_without_visible_signature_fields preference is false', async () => {
			userConfigStore.onUpdate('warn_without_visible_signature_fields', false)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()

			expect(wrapper.vm.showConfirmRequest).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForFullRequest).toBe(false)
			expect(wrapper.text()).not.toContain('Some signers have no visible signature field.')

			await wrapper.vm.requestSignatureForSigner(bob)
			expect(wrapper.vm.showConfirmRequestSigner).toBe(true)
			expect(wrapper.vm.showMissingVisibleSignatureWarningForSingleSigner).toBe(false)
		})

		it('initializes the checkbox as unchecked every time the confirmation opens', async () => {
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const checkbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			expect(checkbox.exists()).toBe(true)
			expect((checkbox.element as HTMLInputElement).checked).toBe(false)
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)

			await checkbox.setValue(true)
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(true)

			wrapper.vm.closeConfirmRequestDialog()
			await wrapper.vm.$nextTick()

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)

			const checkboxReopened = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			expect((checkboxReopened.element as HTMLInputElement).checked).toBe(false)
		})

		it('does not save preference and resets checkbox when Cancel is clicked or dialog closed', async () => {
			const updateSpy = vi.spyOn(userConfigStore, 'update')
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const checkbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			await checkbox.setValue(true)
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(true)

			const cancelButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Cancel'))
			await cancelButton?.trigger('click')
			await wrapper.vm.$nextTick()

			expect(updateSpy).not.toHaveBeenCalled()
			expect(wrapper.vm.showConfirmRequest).toBe(false)
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)

			// Individual request dialog closing
			await wrapper.vm.requestSignatureForSigner(bob)
			await wrapper.vm.$nextTick()

			const singleCheckbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			await singleCheckbox.setValue(true)

			const singleCancelButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Cancel'))
			await singleCancelButton?.trigger('click')
			await wrapper.vm.$nextTick()

			expect(updateSpy).not.toHaveBeenCalled()
			expect(wrapper.vm.showConfirmRequestSigner).toBe(false)
			expect(wrapper.vm.selectedSigner).toBeNull()
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)
		})

		it('saves preference only upon Send when the checkbox is selected', async () => {
			const updateSpy = vi.spyOn(userConfigStore, 'update').mockResolvedValue(undefined as never)
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ success: true } as never)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const checkbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			await checkbox.setValue(true)

			const sendButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Send'))
			await sendButton?.trigger('click')
			await flushPromises()
			await wrapper.vm.$nextTick()

			expect(updateSpy).toHaveBeenCalledWith('warn_without_visible_signature_fields', false)
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)
			expect(wrapper.vm.showConfirmRequest).toBe(false)
		})

		it('saves preference upon Send for individual request when the checkbox is selected', async () => {
			const updateSpy = vi.spyOn(userConfigStore, 'update').mockResolvedValue(undefined as never)
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ success: true } as never)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.requestSignatureForSigner(bob)
			await wrapper.vm.$nextTick()

			const checkbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			await checkbox.setValue(true)

			const sendButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Send'))
			await sendButton?.trigger('click')
			await flushPromises()
			await wrapper.vm.$nextTick()

			expect(updateSpy).toHaveBeenCalledWith('warn_without_visible_signature_fields', false)
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.disableMissingVisibleSignatureWarning).toBe(false)
			expect(wrapper.vm.showConfirmRequestSigner).toBe(false)
		})

		it('rolls back local state and displays error toast when preference update fails', async () => {
			expect(userConfigStore.warn_without_visible_signature_fields).toBe(true)

			vi.spyOn(userConfigStore, 'update').mockImplementation(async (key, value) => {
				userConfigStore.onUpdate(key, value)
				throw new Error('Network error')
			})
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ success: true } as never)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const checkbox = wrapper.find('.nc-dialog .nc-checkbox-radio-switch input')
			await checkbox.setValue(true)

			const sendButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Send'))
			await sendButton?.trigger('click')
			await flushPromises()
			await wrapper.vm.$nextTick()

			expect(userConfigStore.warn_without_visible_signature_fields).toBe(true)
			expect(showError).toHaveBeenCalledWith('Could not save your preference. Try again.')
			expect(showSuccess).not.toHaveBeenCalled()
			expect(wrapper.vm.showConfirmRequest).toBe(false)
		})

		it('does not save preference upon Send when the checkbox is not selected', async () => {
			const updateSpy = vi.spyOn(userConfigStore, 'update').mockResolvedValue(undefined as never)
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ success: true } as never)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const sendButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Send'))
			await sendButton?.trigger('click')
			await flushPromises()
			await wrapper.vm.$nextTick()

			expect(updateSpy).not.toHaveBeenCalled()
			expect(showSuccess).not.toHaveBeenCalled()
		})

		it('never blocks request when signers have no visible signature fields', async () => {
			vi.spyOn(filesStore, 'saveOrUpdateSignatureRequest').mockResolvedValue({ success: true } as never)
			await updateFile({
				signers: [bob],
				visibleElements: [],
			})

			await wrapper.vm.request()
			await wrapper.vm.$nextTick()

			const sendButton = wrapper.findAll('.nc-dialog button').find((btn) => btn.text().includes('Send'))
			await sendButton?.trigger('click')
			await flushPromises()
			await wrapper.vm.$nextTick()

			expect(showSuccess).not.toHaveBeenCalled()
			expect(showError).not.toHaveBeenCalled()
		})
	})
})
