/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { Pinia } from 'pinia'
import type { SignatureFlowValue } from '../../../types/index.ts'

import { showError } from '@nextcloud/dialogs'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Signers from '../../../components/Signers/Signers.vue'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../../constants.js'
import { useFilesStore } from '../../../store/files.js'
import { PARTICIPANT_ROLE } from '../../../utils/participantRole.ts'

type FilesStore = ReturnType<typeof useFilesStore>
type StoreFile = FilesStore['getFile'] extends (...args: any[]) => infer TResult ? TResult : never

type SignerRecord = {
	localKey?: string
	displayName?: string
	signed?: string | null | boolean | unknown[]
	signingOrder?: number
	participantRole?: string
	[key: string]: unknown
}

type SelectedFile = Partial<StoreFile> & {
	signers?: SignerRecord[]
	signatureFlow?: SignatureFlowValue | null
}

type FilesStoreMock = FilesStore & {
	selectedFile: SelectedFile
	getFile: ReturnType<typeof vi.fn<(file?: unknown) => StoreFile>>
	canSave: ReturnType<typeof vi.fn<() => boolean>>
}

type SignersVm = {
	signers?: SignerRecord[]
	sortableSigners?: SignerRecord[]
	isOrderedNumeric: boolean
	canReorder: boolean
	onDragEnd: (evt: { oldIndex: number, newIndex: number }) => void
}

type SignersWrapper = VueWrapper<SignersVm>

const { axiosPut, userConfig } = vi.hoisted(() => ({
	axiosPut: vi.fn(() => Promise.resolve({ data: {} })),
	userConfig: { signers_hide_signed: false },
}))

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn(), put: axiosPut },
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

vi.mock('../../../logger.js', () => ({
	default: { error: vi.fn(), warn: vi.fn(), info: vi.fn(), debug: vi.fn() },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...await importOriginal<Record<string, unknown>>(),
	generateOcsUrl: (url: string, params: Record<string, string> = {}) => url.replace('{key}', params.key ?? ''),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app: string, key: string, fallback?: unknown) => key === 'config' ? { ...userConfig } : fallback),
}))

describe('Signers', () => {
	let wrapper: SignersWrapper | null
	let filesStore: FilesStoreMock
	let pinia: Pinia

	const createWrapper = (props: Partial<{ event: string, roleFilter: typeof PARTICIPANT_ROLE[keyof typeof PARTICIPANT_ROLE] | null }> = {}): SignersWrapper => {
		return shallowMount(Signers, {
			props: {
				event: '',
				...props,
			},
			global: {
				plugins: [pinia],
				stubs: {
					Signer: { name: 'Signer', props: ['signer'], template: '<li>{{ signer.displayName }}</li>' },
					NcCheckboxRadioSwitch: {
						props: ['modelValue'],
						emits: ['update:modelValue'],
						template: '<label><input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)" /><slot /></label>',
					},
					// Stub for vuedraggable 4 (Vue 3) which uses #item slot per element
					draggable: {
						name: 'draggable',
						template: `
							<div>
								<template v-for="(element, index) in modelValue" :key="index">
									<slot name="item" :element="element" :index="index" />
								</template>
							</div>
						`,
						props: ['modelValue', 'itemKey', 'tag', 'handle', 'class', 'chosenClass', 'dragClass'],
					},
				},
			},
		}) as unknown as SignersWrapper
	}

	beforeEach(() => {
		userConfig.signers_hide_signed = false
		pinia = createPinia()
		setActivePinia(pinia)
		filesStore = useFilesStore() as FilesStoreMock
		filesStore.selectedFile = { signers: [] }
		filesStore.getFile = vi.fn(() => (filesStore.selectedFile || { signers: [] }) as StoreFile)
		filesStore.canSave = vi.fn(() => true)
		if (wrapper) {
			wrapper.unmount()
			wrapper = null
		}
		vi.clearAllMocks()
	})

	describe('RULE: signers returns signers from file store', () => {
		it('returns signers array from selected file', () => {
			filesStore.selectedFile = {
				signers: [
					{ localKey: 'signer:1', displayName: 'Alice' },
					{ localKey: 'signer:2', displayName: 'Bob' },
				],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.signers).toEqual([
				{ localKey: 'signer:1', displayName: 'Alice' },
				{ localKey: 'signer:2', displayName: 'Bob' },
			])
		})

		it('returns undefined when no file selected', () => {
			filesStore.selectedFile = {}
			wrapper = createWrapper()

			expect(wrapper.vm.signers).toBeUndefined()
		})
	})

	describe('Signing progress in the request sidebar', () => {
		beforeEach(() => {
			filesStore.canSave.mockReturnValue(false)
			filesStore.selectedFile = {
				id: 42,
				nodeType: 'file',
				status: FILE_STATUS.PARTIAL_SIGNED,
				detailsLoaded: true,
				signatureFlow: 'ordered_numeric',
				signers: [
					{ localKey: 'a', displayName: 'Alice', signed: '2026-01-10T10:00:00Z' },
					{ localKey: 'b', displayName: 'Bob', signed: null, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN },
					{ localKey: 'c', displayName: 'Clara', signed: [], status: SIGN_REQUEST_STATUS.DRAFT },
					{ localKey: 'd', displayName: 'Dan', participantRole: PARTICIPANT_ROLE.OBSERVER },
				],
			}
		})

		it('hides signed people without changing the stored participants or their order', async () => {
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			const names = () => wrapper!.findAll('li').map(item => item.text())
			expect(wrapper.text()).toContain('1 of 3 signed')
			expect(names()).toEqual(['Alice', 'Bob', 'Clara'])
			await wrapper.get('input').setValue(true)
			expect(names()).toEqual(['Bob', 'Clara'])
			expect(filesStore.selectedFile.signers?.map(signer => signer.localKey)).toEqual(['a', 'b', 'c', 'd'])
			await wrapper.get('input').setValue(false)
			expect(names()).toEqual(['Alice', 'Bob', 'Clara'])
		})

		it('updates as people sign and keeps the filter on document changes', async () => {
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			await wrapper.get('input').setValue(true)
			filesStore.selectedFile.signers![1].signed = true
			await wrapper.vm.$nextTick()
			expect(wrapper.text()).toContain('2 of 3 signed')
			expect(wrapper.findAll('li').map(item => item.text())).toEqual(['Clara'])
			filesStore.selectedFile = { ...filesStore.selectedFile, id: 43 }
			await wrapper.vm.$nextTick()
			expect(wrapper.findAll('li').map(item => item.text())).toEqual(['Clara'])
			expect(wrapper.get<HTMLInputElement>('input').element.checked).toBe(true)
		})

		it('starts from the saved preference', () => {
			userConfig.signers_hide_signed = true
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			expect(wrapper.get<HTMLInputElement>('input').element.checked).toBe(true)
			expect(wrapper.findAll('li').map(item => item.text())).toEqual(['Bob', 'Clara'])
			expect(axiosPut).not.toHaveBeenCalled()
		})

		it.each([true, false])('saves the preference when it changes to %s', async (value) => {
			userConfig.signers_hide_signed = !value
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			await wrapper.get('input').setValue(value)
			expect(axiosPut).toHaveBeenCalledOnce()
			expect(axiosPut).toHaveBeenCalledWith('/apps/libresign/api/v1/account/config/signers_hide_signed', { value })
		})

		it('restores the previous choice and reports the error when saving fails', async () => {
			axiosPut.mockRejectedValueOnce(new Error('Network Error'))
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			await wrapper.get('input').setValue(true)
			await flushPromises()
			expect(showError).toHaveBeenCalledWith('Could not save your preference. Try again.')
			expect(wrapper.get<HTMLInputElement>('input').element.checked).toBe(false)
			expect(wrapper.findAll('li')).toHaveLength(3)
		})

		it('keeps a visible rejection distinct from a signature in parallel requests', async () => {
			filesStore.selectedFile.signatureFlow = 'parallel'
			filesStore.selectedFile.signers![2].status = SIGN_REQUEST_STATUS.REJECTED
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			await wrapper.get('input').setValue(true)
			expect(wrapper.text()).toContain('1 of 3 signed')
			expect(wrapper.findAll('li').map(item => item.text())).toEqual(['Bob', 'Clara'])
		})

		it('keeps the full list visible when the last signer finishes', async () => {
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			await wrapper.get('input').setValue(true)
			for (const signer of filesStore.selectedFile.signers!) {
				signer.signed = true
			}
			await wrapper.vm.$nextTick()
			expect(wrapper.find('input').exists()).toBe(false)
			expect(wrapper.findAll('li')).toHaveLength(3)
		})

		it.each([
			{ status: FILE_STATUS.DRAFT },
			{ status: FILE_STATUS.CANCELED },
			{ status: FILE_STATUS.SIGNED },
			{ detailsLoaded: false },
			{ nodeType: 'envelope' },
		])('does not offer a filter for %o', (overrides) => {
			filesStore.selectedFile = { ...filesStore.selectedFile, ...overrides }
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })
			expect(wrapper.find('input').exists()).toBe(false)
			expect(wrapper.findAll('li')).toHaveLength(3)
		})

		it('leaves observers in their separate list', () => {
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.OBSERVER })
			expect(wrapper.find('input').exists()).toBe(false)
			expect(wrapper.get('li').text()).toBe('Dan')
		})
	})

	describe('RULE: sortableSigners getter and setter modify file signers', () => {
		it('getter returns signers', () => {
			filesStore.selectedFile = {
				signers: [{ localKey: 'signer:1' }],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.sortableSigners).toEqual([{ localKey: 'signer:1' }])
		})

		it('setter updates file signers', async () => {
			filesStore.selectedFile = {
				signers: [{ localKey: 'signer:1' }],
			}
			wrapper = createWrapper()

			wrapper.vm.sortableSigners = [{ localKey: 'signer:2' }, { localKey: 'signer:3' }]

			expect(filesStore.selectedFile.signers).toEqual([{ localKey: 'signer:2' }, { localKey: 'signer:3' }])
		})

		it('setter preserves observers when reordering signers', async () => {
			filesStore.selectedFile = {
				signers: [
					{ localKey: 'signer:1', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 1 },
					{ localKey: 'signer:2', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 2 },
					{ localKey: 'observer:1', participantRole: PARTICIPANT_ROLE.OBSERVER },
				],
			}
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })

			wrapper.vm.sortableSigners = [
				{ localKey: 'signer:2', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 2 },
				{ localKey: 'signer:1', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 1 },
			]

			expect(filesStore.selectedFile.signers).toEqual([
				{ localKey: 'signer:2', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 2 },
				{ localKey: 'signer:1', participantRole: PARTICIPANT_ROLE.SIGNER, signingOrder: 1 },
				{ localKey: 'observer:1', participantRole: PARTICIPANT_ROLE.OBSERVER },
			])
		})
	})

	describe('RULE: isOrderedNumeric checks if signatureFlow is ordered_numeric', () => {
		it('returns true for ordered_numeric string', () => {
			filesStore.selectedFile = {
				signatureFlow: 'ordered_numeric',
				signers: [],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(true)
		})

		it('returns false for parallel string', () => {
			filesStore.selectedFile = {
				signatureFlow: 'parallel',
				signers: [],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(false)
		})

		it('returns false for none string', () => {
			filesStore.selectedFile = {
				signatureFlow: 'none',
				signers: [],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(false)
		})

		it('returns false when signatureFlow undefined', () => {
			filesStore.selectedFile = {
				signers: [],
			}
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(false)
		})
	})

	describe('RULE: canReorder requires canSave and multiple signers', () => {
		it('returns true when can save and has multiple signers', () => {
			filesStore.selectedFile = {
				signers: [{ localKey: 'a' }, { localKey: 'b' }],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.canReorder).toBe(true)
		})

		it('returns false when cannot save', () => {
			filesStore.selectedFile = {
				signers: [{ localKey: 'a' }, { localKey: 'b' }],
			}
			filesStore.canSave = vi.fn().mockReturnValue(false)
			wrapper = createWrapper()

			expect(wrapper.vm.canReorder).toBe(false)
		})

		it('returns false with single signer', () => {
			filesStore.selectedFile = {
				signers: [{ localKey: 'a' }],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.canReorder).toBe(false)
		})

		it('returns false with no signers', () => {
			filesStore.selectedFile = {
				signers: [],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.canReorder).toBe(false)
		})

		it('returns false when filtering observers', () => {
			filesStore.selectedFile = {
				signers: [
					{ localKey: 'observer:1', participantRole: PARTICIPANT_ROLE.OBSERVER },
					{ localKey: 'observer:2', participantRole: PARTICIPANT_ROLE.OBSERVER },
				],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.OBSERVER })

			expect(wrapper.vm.canReorder).toBe(false)
		})
	})

	describe('RULE: onDragEnd recalculates signing orders sequentially', () => {
		it('updates signing orders starting from 1', () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 1 },
					{ signingOrder: 2 },
					{ signingOrder: 3 },
				],
			}
			wrapper = createWrapper()

			wrapper.vm.onDragEnd({ oldIndex: 0, newIndex: 2 })

			expect(filesStore.selectedFile.signers![0].signingOrder).toBe(1)
			expect(filesStore.selectedFile.signers![1].signingOrder).toBe(2)
			expect(filesStore.selectedFile.signers![2].signingOrder).toBe(3)
		})

		it('emits signing-order-changed event', async () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 1 },
					{ signingOrder: 2 },
				],
			}
			wrapper = createWrapper()

			wrapper.vm.onDragEnd({ oldIndex: 0, newIndex: 1 })

			expect(wrapper.emitted('signing-order-changed')).toBeTruthy()
		})

		it('does not emit when dragged to same position', () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 1 },
					{ signingOrder: 2 },
				],
			}
			wrapper = createWrapper()

			wrapper.vm.onDragEnd({ oldIndex: 1, newIndex: 1 })

			expect(wrapper.emitted('signing-order-changed')).toBeFalsy()
		})

		it('handles out of order initial values', () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 5 },
					{ signingOrder: 10 },
					{ signingOrder: 7 },
				],
			}
			wrapper = createWrapper()

			wrapper.vm.onDragEnd({ oldIndex: 1, newIndex: 2 })

			expect(filesStore.selectedFile.signers![0].signingOrder).toBe(1)
			expect(filesStore.selectedFile.signers![1].signingOrder).toBe(2)
			expect(filesStore.selectedFile.signers![2].signingOrder).toBe(3)
		})

		it('handles many signers correctly', () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 1 },
					{ signingOrder: 2 },
					{ signingOrder: 3 },
					{ signingOrder: 4 },
					{ signingOrder: 5 },
				],
			}
			wrapper = createWrapper()

			wrapper.vm.onDragEnd({ oldIndex: 0, newIndex: 4 })

			for (let i = 0; i < 5; i++) {
				expect(filesStore.selectedFile.signers![i].signingOrder).toBe(i + 1)
			}
		})

		it('does not renumber observers when recalculating signing order', () => {
			filesStore.selectedFile = {
				signers: [
					{ signingOrder: 1, participantRole: PARTICIPANT_ROLE.SIGNER },
					{ signingOrder: 2, participantRole: PARTICIPANT_ROLE.SIGNER },
					{ signingOrder: 99, participantRole: PARTICIPANT_ROLE.OBSERVER },
				],
			}
			wrapper = createWrapper({ roleFilter: PARTICIPANT_ROLE.SIGNER })

			wrapper.vm.onDragEnd({ oldIndex: 0, newIndex: 1 })

			expect(filesStore.selectedFile.signers![0].signingOrder).toBe(1)
			expect(filesStore.selectedFile.signers![1].signingOrder).toBe(2)
			expect(filesStore.selectedFile.signers![2].signingOrder).toBeUndefined()
		})
	})

	describe('RULE: component renders draggable when ordered_numeric and canReorder', () => {
		it('uses draggable component when conditions met', () => {
			filesStore.selectedFile = {
				signatureFlow: 'ordered_numeric',
				signers: [{}, {}],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(true)
			expect(wrapper.vm.canReorder).toBe(true)
		})

		it('uses regular ul when not ordered_numeric', () => {
			filesStore.selectedFile = {
				signatureFlow: 'parallel',
				signers: [{}, {}],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.isOrderedNumeric).toBe(false)
		})

		it('uses regular ul when cannot reorder', () => {
			filesStore.selectedFile = {
				signatureFlow: 'ordered_numeric',
				signers: [{}],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			expect(wrapper.vm.canReorder).toBe(false)
		})
	})

	describe('RULE: signer.localKey is the sole :key', () => {
		it('renders one Signer stub per signer when all have localKey set', () => {
			filesStore.selectedFile = {
				signers: [
					{ localKey: 'abc-1', displayName: 'Alice' },
					{ localKey: 'abc-2', displayName: 'Bob' },
					{ localKey: 'abc-3', displayName: 'Carol' },
				],
			}
			wrapper = createWrapper()

			const signerStubs = wrapper.findAllComponents({ name: 'Signer' })
			expect(signerStubs).toHaveLength(3)
		})

		it('renders one Signer stub per signer in ordered_numeric mode with localKey', () => {
			filesStore.selectedFile = {
				signatureFlow: 'ordered_numeric',
				signers: [
					{ localKey: 'x-10', signingOrder: 1 },
					{ localKey: 'x-20', signingOrder: 2 },
				],
			}
			filesStore.canSave = vi.fn().mockReturnValue(true)
			wrapper = createWrapper()

			const signerStubs = wrapper.findAllComponents({ name: 'Signer' })
			expect(signerStubs).toHaveLength(2)
		})
	})
})
