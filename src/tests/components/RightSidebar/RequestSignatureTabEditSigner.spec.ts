/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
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

const { identifyMethodsPolicy } = vi.hoisted(() => ({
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
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app: string, key: string, defaultValue: unknown) => {
		if (key === 'can_request_sign') {
			return true
		}
		if (key === 'effective_policies') {
			return { policies: { identify_methods: identifyMethodsPolicy } }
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
	getCurrentUser: vi.fn(() => ({ uid: 'admin', displayName: 'Administrator' })),
}))
vi.mock('@nextcloud/dialogs')
vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())
vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), patch: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string) => `/ocs${path}`),
	generateUrl: vi.fn((path: string) => path),
	getRootUrl: vi.fn(() => ''),
}))
vi.mock('@libresign/pdf-elements', () => ({
	setWorkerPath: vi.fn(),
}))

const accountSigner = {
	signRequestId: 11,
	displayName: 'Account signer',
	description: 'Account message',
	participantRole: 'signer',
	status: SIGN_REQUEST_STATUS.DRAFT,
	statusText: 'Draft',
	identifyMethods: [{ method: 'account' as const, value: 'account-user', requirement: 'optional' as const }],
}
const emailSigner = {
	signRequestId: 12,
	displayName: 'Email signer',
	description: 'Email message',
	participantRole: 'signer',
	status: SIGN_REQUEST_STATUS.DRAFT,
	statusText: 'Draft',
	identifyMethods: [{ method: 'email' as const, value: 'signer@example.com', requirement: 'optional' as const }],
}

describe('RequestSignatureTab - open a saved signer from the sidebar', () => {
	let wrapper: VueWrapper

	beforeEach(async () => {
		vi.mocked(axios.get).mockResolvedValue({
			data: { ocs: { data: { policies: { identify_methods: identifyMethodsPolicy } } } },
		})
		setActivePinia(createPinia())
		usePoliciesStore().setPolicies({ identify_methods: identifyMethodsPolicy })
		const filesStore = useFilesStore()
		await filesStore.addFile({
			id: 1,
			name: 'test.pdf',
			status: FILE_STATUS.DRAFT,
			nodeType: 'file',
			signersCount: 2,
			signers: [structuredClone(accountSigner), structuredClone(emailSigner)],
			detailsLoaded: true,
		}, { detailsLoaded: true })
		filesStore.selectFile(1)
		filesStore.canRequestSign = true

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
	})

	afterEach(() => {
		wrapper.unmount()
		vi.clearAllMocks()
	})

	it.each([
		{ savedSigner: accountSigner, method: 'account' },
		{ savedSigner: emailSigner, method: 'email' },
	])('opens the $method signer with the saved data', async ({ savedSigner, method }) => {
		await wrapper.get(`a[aria-label="Edit signer ${savedSigner.displayName}"]`).trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="dialog"][aria-label="Edit signer"]').exists()).toBe(true)
		const signerForms = wrapper.findAllComponents(IdentifySigner)
		expect(signerForms).toHaveLength(1)
		expect(signerForms[0].props('method')).toBe(method)
		expect(signerForms[0].props('signerToEdit')).toEqual({
			localKey: `signer:${savedSigner.signRequestId}`,
			displayName: savedSigner.displayName,
			description: savedSigner.description,
			participantRole: 'signer',
			identifyMethods: [{ method, value: savedSigner.identifyMethods[0].value }],
		})
	})

	it.each([
		{ acceptsEmailNotifications: true, messageOffered: true },
		{ acceptsEmailNotifications: false, messageOffered: false },
	])('offers the custom message to an account signer only when emails are accepted ($acceptsEmailNotifications)', async ({ acceptsEmailNotifications, messageOffered }) => {
		useFilesStore().getFile().signers![0].acceptsEmailNotifications = acceptsEmailNotifications

		await wrapper.get('a[aria-label="Edit signer Account signer"]').trigger('click')
		await flushPromises()

		expect(wrapper.get('[role="dialog"]').text().includes('Add custom message')).toBe(messageOffered)
	})

	it('still opens an empty form to add a signer after editing another one', async () => {
		await wrapper.get('a[aria-label="Edit signer Email signer"]').trigger('click')
		await flushPromises()
		const addSignerButton = wrapper.findAll('button').find((button) => button.text() === 'Add signer')
		await addSignerButton!.trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="dialog"][aria-label="Add new signer"]').exists()).toBe(true)
		const signerForms = wrapper.findAllComponents(IdentifySigner)
		expect(signerForms.map((signerForm) => signerForm.props('method'))).toEqual(['account', 'email'])
		expect(signerForms.every((signerForm) => Object.keys(signerForm.props('signerToEdit') ?? {}).length === 0)).toBe(true)
	})
})
