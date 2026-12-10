/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import type { VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../../../constants.js'
import { useIdentificationDocumentStore } from '../../../../store/identificationDocument.js'
import { useSignMethodsStore } from '../../../../store/signMethods.js'
import { useSignStore } from '../../../../store/sign.js'
import Sign from '../../../../views/SignPDF/_partials/Sign.vue'
import type * as vueRouterModule from 'vue-router'
import type * as focusTrapModule from 'focus-trap'

const currentRoute = vi.hoisted(() => ({
	name: 'SignPDF',
	params: { uuid: '' },
	query: {} as Record<string, string>,
	path: '',
}))

vi.mock('vue-router', async (importOriginal) => ({
	...await importOriginal<typeof vueRouterModule>(),
	useRoute: () => currentRoute,
}))

vi.mock('@nextcloud/axios', () => {
	const response = { data: { ocs: { data: { elements: [] } } } }
	return {
		default: Object.assign(vi.fn().mockResolvedValue(response), {
			get: vi.fn().mockResolvedValue(response),
			post: vi.fn().mockResolvedValue(response),
		}),
	}
})

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => null) }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app, _key, defaultValue) => defaultValue),
}))
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string) => `/ocs/v2.php/apps/libresign${path}`),
}))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: vi.fn(() => ({
		libresign: {
			config: {
				'sign-elements': { 'can-create-signature': true },
			},
		},
	})),
}))
vi.mock('vue-select', () => ({
	default: {
		name: 'VSelect',
		props: ['modelValue'],
		emits: ['update:modelValue'],
		render: () => null,
	},
}))

// NcDialog uses a focus trap inside a body teleport. The real dialog is
// rendered in these tests, but DOM focus management is outside their scope.
vi.mock('focus-trap', async (importOriginal) => ({
	...await importOriginal<typeof focusTrapModule>(),
	createFocusTrap: vi.fn(() => ({
		activate: vi.fn(),
		deactivate: vi.fn(),
		updateContainerElements: vi.fn(),
	})),
}))

describe('Sign.vue approval labels and signing methods', () => {
	let wrapper: VueWrapper | undefined

	afterEach(() => {
		wrapper?.unmount()
		wrapper = undefined
		document.body.replaceChildren()
	})

	it.each([
		{
			method: 'clickToSign',
			approval: true,
			confirmation: 'Confirm that you have reviewed this document and want to sign it to record your approval.',
		},
		{
			method: 'clickToSign',
			approval: false,
			confirmation: 'Confirm that you want to sign this document.',
		},
		{
			method: 'password',
			approval: true,
			confirmation: 'Enter your signature password to sign and approve the document.',
		},
		{
			method: 'password',
			approval: false,
			confirmation: 'Enter your signature password to sign the document.',
		},
	] as const)('keeps $method submission and labels correct (approval: $approval)', async ({ method, approval, confirmation }) => {
		setActivePinia(createPinia())
		const signStore = useSignStore()
		const signMethodsStore = useSignMethodsStore()
		const uuid = approval ? 'approval-file-uuid' : 'regular-sign-request-uuid'
		const methods = method === 'password'
			? { password: { name: 'password', label: 'Signature password', hasSignatureFile: true } }
			: { clickToSign: { name: 'clickToSign', label: 'Click to Sign', enabled: true } }

		signStore.document = {
			id: 42,
			name: 'Review document.pdf',
			description: '',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Ready to sign',
			url: '/apps/libresign/p/pdf/test-file',
			nodeId: 42,
			nodeType: 'file',
			uuid: approval ? uuid : 'regular-file-uuid',
			signers: approval
				? []
				: [{
					me: true,
					signRequestId: 501,
					status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
					sign_request_uuid: uuid,
				}],
			visibleElements: [],
			settings: {
				canSign: true,
				isApprover: approval,
				signatureMethods: methods,
			},
		}
		signMethodsStore.settings = methods
		const submitSignature = vi.fn().mockResolvedValue({ status: 'signed', data: {} })
		signStore.submitSignature = submitSignature as typeof signStore.submitSignature
		signStore.queueAction('sign')

		currentRoute.name = approval ? 'IdDocsApprove' : 'SignPDF'
		currentRoute.params.uuid = uuid
		currentRoute.query = approval ? { idDocApproval: 'true' } : {}
		currentRoute.path = approval ? `/f/id-docs/approve/${uuid}` : `/f/sign/${uuid}/pdf`

		wrapper = mount(Sign, {
			global: {
				stubs: {
					Draw: true,
					Documents: true,
					Signatures: true,
					ManagePassword: true,
					CreatePassword: true,
					UploadCertificate: true,
				},
			},
		})
		await flushPromises()

		expect(wrapper.text().includes('Review the identification document uploaded by the signer')).toBe(approval)
		expect(signMethodsStore.modal[method]).toBe(true)
		const element = document.body.querySelector<HTMLElement>('[role="dialog"]')
		expect(element).not.toBeNull()
		const dialog = new DOMWrapper(element as HTMLElement)
		expect(dialog.find('.dialog__name').text()).toBe(approval ? 'Document approval' : 'Sign document')
		expect(dialog.text()).toContain(confirmation)

		if (method === 'password') {
			await dialog.find('input').setValue('test-password')
		}
		const action = dialog.find('.dialog__actions .button-vue--primary')
		expect(action.text().trim()).toBe(approval ? 'Sign and approve document' : 'Sign document')
		expect(action.attributes('disabled')).toBeUndefined()
		await action.trigger('click')
		await flushPromises()

		expect(submitSignature).toHaveBeenCalledWith(
			expect.objectContaining({
				method,
				...(method === 'password' ? { token: 'test-password' } : {}),
			}),
			uuid,
			{ documentId: 42 },
		)
	})
	it.each([
		{ needsDocuments: false, fieldRecipient: 50, expected: true },
		{ needsDocuments: true, fieldRecipient: 50, expected: false },
		{ needsDocuments: false, fieldRecipient: 51, expected: false },
	])('uses only routed recipient fields (documents: $needsDocuments, field recipient: $fieldRecipient)', async ({ needsDocuments, fieldRecipient, expected }) => {
		setActivePinia(createPinia())
		const signStore = useSignStore()
		useIdentificationDocumentStore().setEnabled(needsDocuments)
		const signMethodsStore = useSignMethodsStore()
		const uuid = 'bound-sign-request'
		signStore.document = {
			id: 75, name: 'Required certificate.pdf', description: '',
			status: FILE_STATUS.ABLE_TO_SIGN, statusText: 'Ready to sign',
			url: '/apps/libresign/p/pdf/example', nodeId: 75, nodeType: 'file', uuid: 'file-uuid',
			signers: [
				{ me: true, signRequestId: 50, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN, sign_request_uuid: 'another-request',
					metadata: { signingMethodRequirement: 'libresign' } },
				{ me: true, signRequestId: 51, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN, sign_request_uuid: uuid,
					metadata: { signingMethodRequirement: 'external_certificate' },
					identifyMethods: [{ method: 'email', value: 'guest@example.org', requirement: 'required' }] },
			],
			visibleElements: [{ elementId: 3, fileId: 75, signRequestId: fieldRecipient, type: 'signature', coordinates: { page: 1, left: 10, top: 10, width: 20, height: 20 } }], settings: { canSign: true, isApprover: false,
				signatureMethods: { emailToken: { label: 'Email', identifyMethod: 'email' as const, needCode: true, hasConfirmCode: true, blurredEmail: 'g***@example.org', hashOfEmail: 'test-hash' } } },
		}
		signMethodsStore.settings = { emailToken: { label: 'Email', identifyMethod: 'email' as const, needCode: true, hasConfirmCode: true, blurredEmail: 'g***@example.org', hashOfEmail: 'test-hash' } }
		currentRoute.name = 'SignPDF'
		currentRoute.params.uuid = uuid
		currentRoute.query = {}
		currentRoute.path = `/f/sign/${uuid}/pdf`
		wrapper = mount(Sign, { global: { stubs: { ExternalSigning: true, Documents: true, CreatePassword: true, UploadCertificate: true } } })
		await flushPromises()
		expect(wrapper.find('section.external-signing, external-signing-stub').exists()).toBe(expected)
		expect(wrapper.find('.no-identification-warning').exists()).toBe(needsDocuments)
		expect(wrapper.find('input[name="signing-path"]').exists()).toBe(false)
		expect(wrapper.findAll('button').some(button => button.text().trim() === 'Sign document')).toBe(false)
	})

	it.each([
		{ approval: false, available: true, requirement: 'signer_choice', boundIdentity: true },
		{ approval: false, available: false, requirement: undefined, boundIdentity: true },
		{ approval: true, available: false, requirement: 'signer_choice', boundIdentity: true },
		{ approval: false, available: false, requirement: 'signer_choice', boundIdentity: false },
	] as const)('requires an explicit sender choice and signer identity (approval: $approval, requirement: $requirement, bound: $boundIdentity)', async ({ approval, available, requirement, boundIdentity }) => {
		setActivePinia(createPinia())
		const signStore = useSignStore()
		const signMethodsStore = useSignMethodsStore()
		const uuid = 'bound-sign-request'
		const methods = { emailToken: { label: 'Email', identifyMethod: 'email' as const, needCode: true, hasConfirmCode: true, blurredEmail: 'g***@example.org', hashOfEmail: 'test-hash' } }
		signStore.document = {
			id: 75,
			name: 'Document.pdf',
			description: '',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Ready to sign',
			url: '/apps/libresign/p/pdf/example',
			nodeId: 75,
			nodeType: 'file',
			uuid: 'file-uuid',
			signers: [{ me: true, signRequestId: 51, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN, sign_request_uuid: uuid,
				...(requirement ? { metadata: { signingMethodRequirement: requirement } } : {}),
				identifyMethods: boundIdentity ? [{ method: 'email', value: 'guest@example.org', requirement: 'required' }] : [],
			}],
			visibleElements: [],
			settings: { canSign: true, isApprover: approval, signatureMethods: methods },
		}
		signMethodsStore.settings = methods
		currentRoute.name = approval ? 'IdDocsApprove' : 'SignPDF'
		currentRoute.params.uuid = uuid
		currentRoute.query = approval ? { idDocApproval: 'true' } : {}
		currentRoute.path = approval ? `/f/id-docs/approve/${uuid}` : `/f/sign/${uuid}/pdf`
		wrapper = mount(Sign, {
			global: { stubs: {
				Draw: true,
				Documents: true,
				Signatures: true,
				ManagePassword: true,
				CreatePassword: true,
				UploadCertificate: true,
				ExternalSigning: true,
			} },
		})
		await flushPromises()
		const signingPathOptions = wrapper.findAll('input[type="radio"][name="signing-path"]')
		expect(signingPathOptions).toHaveLength(available ? 2 : 0)
		if (available) {
			expect(wrapper.findAll('button').some(button => button.text().trim() === 'Sign document')).toBe(true)
			expect(wrapper.find('section.external-signing, external-signing-stub').exists()).toBe(false)
			await wrapper.find('input[value="external"][name="signing-path"]').setValue()
			expect(wrapper.find('section.external-signing, external-signing-stub').exists()).toBe(true)
			const external = wrapper.findComponent({ name: 'ExternalSigning' })
			external.vm.$emit('submission-lock', true)
			await flushPromises()
			expect(wrapper.find('input[value="libresign"][name="signing-path"]').attributes('disabled')).toBeDefined()
			expect(wrapper.find('section.external-signing, external-signing-stub').exists()).toBe(true)
			external.vm.$emit('submission-lock', false)
			await flushPromises()
			await wrapper.find('input[value="libresign"][name="signing-path"]').setValue()
			expect(wrapper.find('section.external-signing, external-signing-stub').exists()).toBe(false)
		}
	})
})
