/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type * as focusTrapModule from 'focus-trap'
import type * as vueRouterModule from 'vue-router'
import type { RequestedSigningMethod } from '../../../../utils/requestedSigningMethod.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import Signatures from '../../../../views/Account/partials/Signatures.vue'
import DefineSignature from '../../../../views/SignPDF/_partials/DefineSignature.vue'
import ExternalSigning from '../../../../views/SignPDF/_partials/ExternalSigning.vue'
import ModalVerificationCode from '../../../../views/SignPDF/_partials/ModalVerificationCode.vue'
import Sign from '../../../../views/SignPDF/_partials/Sign.vue'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../../../constants.js'
import { useIdentificationDocumentStore } from '../../../../store/identificationDocument.js'
import { useSidebarStore } from '../../../../store/sidebar.js'
import { useSignStore } from '../../../../store/sign.js'
import { useSignatureElementsStore } from '../../../../store/signatureElements.js'
import { useSignMethodsStore } from '../../../../store/signMethods.js'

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
})

describe('Sign.vue external signing path', () => {
	let wrapper: VueWrapper | undefined
	const uuid = 'external-sign-request-uuid'

	afterEach(() => {
		wrapper?.unmount()
		wrapper = undefined
		document.body.replaceChildren()
		vi.mocked(getCurrentUser).mockReturnValue(null)
		vi.mocked(loadState).mockImplementation((_app, _key, defaultValue) => defaultValue)
		vi.mocked(axios.get).mockResolvedValue({ data: { ocs: { data: { elements: [] } } } })
	})

	type CodeSigner = {
		method: string
		identifyMethod: string
		value: string
		externalSigning?: { offered: boolean, unresolved: boolean }
	}

	async function renderSigner({ experimental = true, method = 'clickToSign', account = 'signer', loggedUser = account, codeSigner, requirement, externalSigning, visibleField = false, drawing = false, otherInvitation = false }: { otherInvitation?: boolean, visibleField?: boolean, drawing?: boolean, experimental?: boolean, method?: string, account?: string | null, loggedUser?: string | null, codeSigner?: CodeSigner, requirement?: RequestedSigningMethod, externalSigning?: { offered: boolean, unresolved: boolean } } = {}) {
		setActivePinia(createPinia())
		vi.mocked(getCurrentUser).mockReturnValue(loggedUser === null ? null : { uid: loggedUser, displayName: loggedUser, isAdmin: false } as ReturnType<typeof getCurrentUser>)
		vi.mocked(loadState).mockImplementation((_app, key, defaultValue) => key === 'experimental_features' ? experimental : defaultValue)
		const signStore = useSignStore()
		const signMethodsStore = useSignMethodsStore()
		const methods = codeSigner
			? { [codeSigner.method]: { label: 'Code', identifyMethod: codeSigner.identifyMethod, needCode: true, hasConfirmCode: true } }
			: method === 'password'
				? { password: { name: 'password', label: 'Signature password', hasSignatureFile: true } }
				: { clickToSign: { name: 'clickToSign', label: 'Click to Sign', enabled: true } }
		const identifyMethods = codeSigner
			? [{ method: codeSigner.identifyMethod, value: codeSigner.value, requirement: 'required' }]
			: account === null
				? [{ method: 'email', value: 'signer@example.org', requirement: 'required' }]
				: [{ method: 'account', value: account, requirement: 'required' }]
		signStore.document = {
			id: 42,
			name: 'Contract.pdf',
			description: '',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Ready to sign',
			url: '/apps/libresign/p/pdf/contract',
			nodeId: 42,
			nodeType: 'file',
			uuid: 'contract-file-uuid',
			signers: [{
				me: true,
				signRequestId: 601,
				status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
				sign_request_uuid: uuid,
				identifyMethods,
				...(codeSigner?.externalSigning ? { externalSigning: codeSigner.externalSigning } : {}),
				...(externalSigning ? { externalSigning } : {}),
				...(requirement ? { metadata: { signingMethodRequirement: requirement } } : {}),
			}, ...(otherInvitation
				? [{ me: true, signRequestId: 602, status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN, sign_request_uuid: 'other-uuid', identifyMethods }]
				: [])],
			visibleElements: visibleField ? [...(otherInvitation ? [{ elementId: 32, signRequestId: 602, fileId: 42, type: 'signature', coordinates: { page: 1, llx: 1, lly: 2, urx: 3, ury: 4, left: 1, top: 1, width: 2, height: 2 } }] : []), { elementId: 31, signRequestId: 601, fileId: 42, type: 'signature', coordinates: { page: 1, llx: 10, lly: 40, urx: 110, ury: 90, left: 10, top: 10, width: 100, height: 50 } }] : [],
			settings: { canSign: true, signatureMethods: methods },
		} as unknown as typeof signStore.document
		if (drawing) {
			useSignatureElementsStore().signs.signature = { id: 9, type: 'signature', createdAt: '2026-01-01', file: { url: '/drawing', nodeId: 42 } } as never
		}
		signMethodsStore.settings = methods
		currentRoute.name = 'SignPDF'
		currentRoute.params.uuid = uuid
		currentRoute.query = {}
		currentRoute.path = `/f/sign/${uuid}/pdf`
		wrapper = mount(Sign, {
			global: {
				stubs: {
					Draw: true,
					Documents: true,
					Signatures: true,
					ManagePassword: true,
					CreatePassword: true,
					UploadCertificate: true,
					ExternalSigning: { ...ExternalSigning, setup: undefined, render: undefined, template: '<div><slot name="drawing" /></div>' },
					ModalVerificationCode: true,
				},
			},
		})
		await flushPromises()
		return wrapper
	}

	const external = () => wrapper!.findComponent(ExternalSigning)
	const nativeSignButton = () => wrapper!.findAll('button').find((button) => button.text().trim() === 'Sign document')

	it('looks for a signing service for an account signer who signs with a click', async () => {
		await renderSigner()

		expect(external().exists()).toBe(true)
		expect(external().props()).toEqual({
			identity: { uuid, method: 'clickToSign', identifyValue: 'signer', token: '' },
			active: false,
			sidebarHidden: true,
			heldBySubmission: false,
			elements: [],
			placement: '',
			needsDrawing: false,
		})
		expect(wrapper!.text()).not.toContain('Choose how to sign this document')
	})

	it('tells the signing service when the signer opens and closes the sidebar', async () => {
		await renderSigner()

		useSidebarStore().activeSignTab()
		await flushPromises()
		expect(external().props('sidebarHidden')).toBe(false)

		useSidebarStore().hideSidebar()
		await flushPromises()
		expect(external().props('sidebarHidden')).toBe(true)
	})

	it('looks for a signing service on the public sign page, where only the signer tells the account', async () => {
		await renderSigner({ loggedUser: null })

		expect(external().props('identity')).toEqual({ uuid, method: 'clickToSign', identifyValue: 'signer', token: '' })
	})

	it.each([
		['experimental features are off', { experimental: false }],
		['the signer signs with a password', { method: 'password' }],
		['the signer is not bound to an account', { account: null }],
	])('keeps the external path out when %s', async (_case, options) => {
		await renderSigner(options)

		expect(external().exists()).toBe(false)
	})

	it('lets the signer choose the signing service once one is offered', async () => {
		await renderSigner()
		external().vm.$emit('offered', true)
		await flushPromises()

		expect(wrapper!.text()).toContain('Choose how to sign this document')
		expect(nativeSignButton()).toBeDefined()

		await wrapper!.find('input[value="external"]').setValue(true)

		expect(external().props('active')).toBe(true)
		expect(nativeSignButton()).toBeUndefined()

		await wrapper!.find('input[value="libresign"]').setValue(true)

		expect(external().props('active')).toBe(false)
		expect(nativeSignButton()).toBeDefined()
	})

	it.each([
		['password setup', 'Define a password and sign the document.'],
		['certificate upload', 'Upload certificate'],
		['signature creation', 'Define your signature.'],
	])('keeps %s available while identification documents are enabled', async (setup, label) => {
		await renderSigner({ method: 'password' })
		const signMethods = useSignMethodsStore()
		signMethods.settings = { password: { name: 'password', label: 'Signature password', hasSignatureFile: setup === 'signature creation' } }
		if (setup === 'certificate upload') {
			signMethods.certificateEngine = 'none'
		}
		if (setup === 'signature creation') {
			useSignStore().document!.visibleElements = [{ elementId: 1, signRequestId: 601, fileId: 42, type: 'signature', coordinates: { page: 1, left: 0, top: 0, width: 10, height: 10 } }]
		}
		useIdentificationDocumentStore().setEnabled(true)
		await flushPromises()

		expect(wrapper!.findAll('button').map((button) => button.text().trim())).toContain(label)
		expect(wrapper!.find('documents-stub').exists()).toBe(false)
	})

	describe('when the requester requires a certificate from a signing service', () => {
		const requiredExternalSignatureNotice = 'The person who requested this signature asked you to sign with a certificate from an external signing service'

		it.each([false, true])('shows identification documents when waitingApproval is %s', async (waitingApproval) => {
			await renderSigner({ requirement: 'external_certificate', account: null, codeSigner: { method: 'emailToken', identifyMethod: 'email', value: 'guest@example.org' } })
			const documents = useIdentificationDocumentStore()
			documents.setEnabled(true)
			documents.setWaitingApproval(waitingApproval)
			await flushPromises()

			expect(wrapper!.find('documents-stub').exists()).toBe(true)
			expect(wrapper!.text()).not.toContain(requiredExternalSignatureNotice)
			expect(nativeSignButton()).toBeUndefined()
		})

		it.each([false, true])('blocks native actions when service discovery has finished: %s', async (finished) => {
			await renderSigner({ requirement: 'external_certificate', externalSigning: { offered: true, unresolved: false } })
			if (finished) {
				external().vm.$emit('offered', false)
				await flushPromises()
			}
			const store = useSignStore()
			const submit = vi.spyOn(store, 'submitSignature').mockResolvedValue({ status: 'signed', data: {} })
			store.queueAction('sign')
			await flushPromises()

			expect(useSignMethodsStore().modal.clickToSign).toBeFalsy()
			await (wrapper!.vm as unknown as { submitSignature: (config: { method: string }) => Promise<void> }).submitSignature({ method: 'clickToSign' })
			expect(submit).not.toHaveBeenCalled()
		})

		it('goes straight to the signing service without offering LibreSign', async () => {
			await renderSigner({ requirement: 'external_certificate', externalSigning: { offered: true, unresolved: false } })
			external().vm.$emit('offered', true)
			await flushPromises()

			expect(wrapper!.text()).not.toContain('Choose how to sign this document')
			expect(external().props('active')).toBe(true)
			expect(nativeSignButton()).toBeUndefined()
			expect(wrapper!.text()).not.toContain(requiredExternalSignatureNotice)
		})

		it.each([
			['the server does not offer a signing service', { externalSigning: { offered: false, unresolved: false } }],
			['experimental features are off', { experimental: false }],
		])('never shows the usual signature and explains why when %s', async (_case, options) => {
			await renderSigner({ requirement: 'external_certificate', ...options })

			expect(nativeSignButton()).toBeUndefined()
			expect(wrapper!.text()).toContain(requiredExternalSignatureNotice)
		})

		it('waits for the signing service before explaining that none is available', async () => {
			await renderSigner({ requirement: 'external_certificate', externalSigning: { offered: true, unresolved: false } })

			expect(nativeSignButton()).toBeUndefined()
			expect(wrapper!.text()).not.toContain(requiredExternalSignatureNotice)

			external().vm.$emit('offered', false)
			await flushPromises()

			expect(nativeSignButton()).toBeUndefined()
			expect(wrapper!.text()).toContain(requiredExternalSignatureNotice)
		})

		it('keeps the usual choice for a signer who may choose', async () => {
			await renderSigner({ requirement: 'signer_choice', externalSigning: { offered: true, unresolved: false } })
			external().vm.$emit('offered', true)
			await flushPromises()

			expect(wrapper!.text()).toContain('Choose how to sign this document')
			expect(nativeSignButton()).toBeDefined()
		})
	})

	describe('with a visible signature field', () => {
		const button = (label: string) => wrapper!.findAll('button').filter((candidate) => candidate.text().trim() === label)

		async function chooseExternal(options: Parameters<typeof renderSigner>[0]) {
			await renderSigner({ visibleField: true, ...options })
			external().vm.$emit('offered', true)
			await flushPromises()
			await wrapper!.find('input[value="external"]').setValue(true)
		}

		it('asks for the drawing inside the external path', async () => {
			await chooseExternal({})

			expect(external().props('needsDrawing')).toBe(true)
			expect(external().props('placement')).toBe('31:1:10:40:110:90')
			expect(external().props('elements')).toEqual([])
			expect(button('Define your signature.')).toHaveLength(1)

			await button('Define your signature.')[0]!.trigger('click')

			expect(useSignMethodsStore().modal.createSignature).toBe(true)
		})

		it('hands the drawing to the external path', async () => {
			await chooseExternal({ drawing: true })

			expect(external().props('needsDrawing')).toBe(false)
			expect(external().props('elements')).toEqual([{ documentElementId: 31, profileNodeId: 42 }])
		})

		it('sends only the field of the invitation being signed', async () => {
			await chooseExternal({ drawing: true, otherInvitation: true })

			expect(external().props('placement')).toBe('31:1:10:40:110:90')
			expect(external().props('elements')).toEqual([{ documentElementId: 31, profileNodeId: 42 }])
		})

		it('sends no placement when only another invitation has a field', async () => {
			await chooseExternal({ otherInvitation: true })
			useSignStore().document!.visibleElements = useSignStore().document!.visibleElements!.filter((element: { signRequestId?: number }) => element.signRequestId === 602)
			await flushPromises()

			expect(external().props('placement')).toBe('')
			expect(external().props('needsDrawing')).toBe(false)
		})

		it('asks for the drawing even when the field of another invitation already has one', async () => {
			await chooseExternal({ otherInvitation: true })
			const signStore = useSignStore()
			signStore.document!.visibleElements = signStore.document!.visibleElements!.map((element: { elementId?: number }) => element.elementId === 32 ? { ...element, type: 'initial' } : element)
			useSignatureElementsStore().signs.initial = { id: 10, type: 'initial', createdAt: '2026-01-01', file: { url: '/initial', nodeId: 43 } } as never
			await flushPromises()

			expect(external().props('needsDrawing')).toBe(true)
			expect(external().props('elements')).toEqual([])

			useSignatureElementsStore().emailSigner = { confirmMethod: 'emailToken' } as never
			await flushPromises()

			expect(external().findComponent(DefineSignature).props('canUseSaved')).toBe(true)
		})

		it('locks the drawing of a prepared external signature only on the external path', async () => {
			await chooseExternal({ drawing: true })
			const signatures = () => wrapper!.findComponent(Signatures)
			expect(signatures().props('locked')).toBe(false)

			external().vm.$emit('drawing-lock', true)
			await flushPromises()

			expect(signatures().props('locked')).toBe(true)

			await wrapper!.find('input[value="libresign"]').setValue(true)

			expect(signatures().props('locked')).toBe(false)
		})

		it('offers to save the drawing for future documents only when signing with LibreSign', async () => {
			await renderSigner({ visibleField: true, drawing: true })
			useSignatureElementsStore().emailSigner = { confirmMethod: 'emailToken' } as never
			external().vm.$emit('offered', true)
			await flushPromises()
			expect(wrapper!.text()).toContain('Save my signature for future documents')

			await wrapper!.find('input[value="external"]').setValue(true)

			expect(wrapper!.text()).not.toContain('Save my signature for future documents')
		})
	})

	it('keeps the signer on the external path while a submission is unresolved', async () => {
		await renderSigner()
		external().vm.$emit('offered', true)
		external().vm.$emit('submission-lock', true)
		await flushPromises()

		expect(external().props('active')).toBe(true)
		expect(nativeSignButton()).toBeUndefined()
		expect(wrapper!.find('input[value="libresign"]').attributes('disabled')).toBeDefined()
	})

	it.each([
		['opens the native confirmation when the signer is not locked to the external path', false, true],
		['ignores a native signing action while an external submission is unresolved', true, false],
	])('%s', async (_case, locked, opened) => {
		await renderSigner()
		external().vm.$emit('offered', true)
		external().vm.$emit('submission-lock', locked)
		await flushPromises()

		useSignStore().queueAction('sign')
		await flushPromises()

		expect(Boolean(useSignMethodsStore().modal.clickToSign)).toBe(opened)
	})

	it('closes a native confirmation opened before the external submission lock arrives', async () => {
		await renderSigner()
		external().vm.$emit('offered', true)
		useSignStore().queueAction('sign')
		await flushPromises()
		expect(useSignMethodsStore().modal.clickToSign).toBe(true)

		external().vm.$emit('submission-lock', true)
		await flushPromises()

		expect(useSignMethodsStore().modal.clickToSign).toBe(false)
	})

	it('keeps the external panel open when a lock restored on load is released', async () => {
		await renderSigner()
		external().vm.$emit('offered', true)
		external().vm.$emit('submission-lock', true)
		await flushPromises()

		external().vm.$emit('submission-lock', false)
		await flushPromises()

		expect(external().props('active')).toBe(true)
	})

	it('returns to native signing when the external path stops applying to the signer', async () => {
		await renderSigner()
		external().vm.$emit('offered', true)
		external().vm.$emit('submission-lock', true)
		await flushPromises()

		useSignMethodsStore().settings = { password: { name: 'password', label: 'Signature password', hasSignatureFile: true } }
		await flushPromises()

		expect(external().exists()).toBe(false)
		expect(wrapper!.text()).not.toContain('Choose how to sign this document')
		expect(nativeSignButton()).toBeDefined()
	})

	async function signNativelyAndGetRefused(code: number) {
		const signStore = useSignStore()
		signStore.submitSignature = vi.fn().mockRejectedValue({
			type: 'signError',
			errors: [{ message: 'An external signature of this document is still pending.', code }],
		}) as typeof signStore.submitSignature
		signStore.queueAction('sign')
		await flushPromises()
		const element = document.body.querySelector<HTMLElement>('[role="dialog"]')
		await new DOMWrapper(element as HTMLElement).find('.dialog__actions .button-vue--primary').trigger('click')
		await flushPromises()
		expect(signStore.submitSignature).toHaveBeenCalledOnce()
	}

	it('holds the signer on the external path when the server refuses native signing for a pending external signature', async () => {
		await renderSigner()
		expect(external().props('heldBySubmission')).toBe(false)

		await signNativelyAndGetRefused(409)

		expect(external().props('heldBySubmission')).toBe(true)
		expect(useSignStore().errors).toEqual([{ message: 'An external signature of this document is still pending.', code: 409 }])
	})

	it('shows the external path held to a code signer who was not offered it when native signing is refused', async () => {
		await renderSigner({ account: null, loggedUser: null, codeSigner: { method: 'emailToken', identifyMethod: 'email', value: 'signer@example.org', externalSigning: { offered: false, unresolved: false } } })
		expect(external().exists()).toBe(false)
		const signStore = useSignStore()
		signStore.submitSignature = vi.fn().mockRejectedValue({
			type: 'signError',
			errors: [{ message: 'An external signature of this document is still pending.', code: 409 }],
		}) as typeof signStore.submitSignature

		await (wrapper!.vm as unknown as { submitSignature: (config: { method: string, token: string }) => Promise<void> }).submitSignature({ method: 'emailToken', token: '123456' })
		await flushPromises()

		expect(signStore.submitSignature).toHaveBeenCalledOnce()
		expect(external().exists()).toBe(true)
		expect(external().props('heldBySubmission')).toBe(true)
	})

	it('stops holding the signer once the external status shows that nothing holds them anymore', async () => {
		await renderSigner()
		await signNativelyAndGetRefused(409)
		external().vm.$emit('submission-lock', true)
		await flushPromises()

		external().vm.$emit('submission-lock', false)
		await flushPromises()

		expect(external().props('heldBySubmission')).toBe(false)
	})

	it('holds the signer again on a new refusal after a hold that came with the page was released', async () => {
		await renderSigner({ account: null, loggedUser: null, codeSigner: { method: 'emailToken', identifyMethod: 'email', value: 'signer@example.org', externalSigning: { offered: true, unresolved: true } } })
		expect(external().props('heldBySubmission')).toBe(true)
		external().vm.$emit('submission-lock', false)
		await flushPromises()
		expect(external().props('heldBySubmission')).toBe(false)
		await wrapper!.find('input[value="libresign"]').setValue(true)
		const signStore = useSignStore()
		signStore.submitSignature = vi.fn().mockRejectedValue({
			type: 'signError',
			errors: [{ message: 'An external signature of this document is still pending.', code: 409 }],
		}) as typeof signStore.submitSignature

		await (wrapper!.vm as unknown as { submitSignature: (config: { method: string, token: string }) => Promise<void> }).submitSignature({ method: 'emailToken', token: '123456' })
		await flushPromises()

		expect(external().props('heldBySubmission')).toBe(true)
	})

	it('holds the signer when the page later says a signature is pending, even after the panel reported no lock', async () => {
		await renderSigner()
		external().vm.$emit('submission-lock', false)
		await flushPromises()

		Object.assign(useSignStore().document!.signers![0], { externalSigning: { offered: true, unresolved: true } })
		await flushPromises()

		expect(external().props('heldBySubmission')).toBe(true)
	})

	it('keeps native signing for any other refusal', async () => {
		await renderSigner()

		await signNativelyAndGetRefused(422)

		expect(external().props('heldBySubmission')).toBe(false)
	})

	it('reports the external signature as a finished signing', async () => {
		await renderSigner()
		external().vm.$emit('signed', { signRequestUuid: uuid })
		await flushPromises()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: uuid }]])
	})

	describe('for a signer who confirms their identity with a code', () => {
		const guest = { method: 'emailToken', identifyMethod: 'email', value: 'signer@example.org', externalSigning: { offered: true, unresolved: false } }
		const codeDialog = () => wrapper!.findAllComponents(ModalVerificationCode).find((dialog) => dialog.props('purpose') === 'externalSigning')

		it('offers a signing service to a guest before the code is confirmed', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })

			expect(external().props('identity')).toEqual({ uuid, method: 'emailToken', identifyValue: 'signer@example.org', token: '' })
			expect(wrapper!.text()).toContain('Choose how to sign this document')
		})

		it.each([
			['an account signer with an email code', { ...guest, identifyMethod: 'account', value: 'signer' }, 'emailToken', 'signer'],
			['a signer with a code by text message', { ...guest, method: 'smsToken', identifyMethod: 'sms', value: '+5511999999999' }, 'smsToken', '+5511999999999'],
		])('binds the identity of %s', async (_case, codeSigner, signatureMethod, identifyValue) => {
			await renderSigner({ loggedUser: null, codeSigner })

			expect(external().props('identity')).toEqual({ uuid, method: signatureMethod, identifyValue, token: '' })
		})

		it.each([
			['the server does not offer it', { ...guest, externalSigning: { offered: false, unresolved: false } }],
			['the server tells nothing about it', { ...guest, externalSigning: undefined }],
		])('keeps the external path out when %s', async (_case, codeSigner) => {
			await renderSigner({ account: null, loggedUser: null, codeSigner })

			expect(external().exists()).toBe(false)
			expect(wrapper!.text()).not.toContain('Choose how to sign this document')
		})

		it('keeps a signer held by a submitted signature on the external path before the code is confirmed', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: { ...guest, externalSigning: { offered: false, unresolved: true } } })

			expect(external().props('heldBySubmission')).toBe(true)
			expect(external().props('active')).toBe(true)
			expect(nativeSignButton()).toBeUndefined()
			expect(wrapper!.find('input[value="libresign"]').attributes('disabled')).toBeDefined()
		})

		it('hands the confirmed code only to the external path', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })
			await wrapper!.find('input[value="external"]').setValue(true)

			external().vm.$emit('code-required')
			await flushPromises()

			expect(codeDialog()!.props('mode')).toBe('email')
			codeDialog()!.vm.$emit('confirmed', '123456')
			await flushPromises()

			expect(codeDialog()).toBeUndefined()
			expect(external().props('identity')).toEqual({ uuid, method: 'emailToken', identifyValue: 'signer@example.org', token: '123456' })
			expect(Boolean(useSignMethodsStore().modal.emailToken)).toBe(false)
		})

		it('asks for a code sent by message in the message mode of the dialog', async () => {
			await renderSigner({ loggedUser: null, codeSigner: { ...guest, method: 'smsToken', identifyMethod: 'sms', value: '+5511999999999' } })

			external().vm.$emit('code-required')
			await flushPromises()

			expect(codeDialog()!.props('mode')).toBe('token')
		})

		it('forgets a code the server refused', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })
			external().vm.$emit('code-required')
			await flushPromises()
			codeDialog()!.vm.$emit('confirmed', '123456')
			await flushPromises()

			external().vm.$emit('code-rejected')
			await flushPromises()

			expect(external().props('identity')).toEqual({ uuid, method: 'emailToken', identifyValue: 'signer@example.org', token: '' })
		})

		it('does not fill the email dialog again with a code the server refused', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })
			useSignMethodsStore().setEmailToken('000000')

			external().vm.$emit('code-rejected')
			await flushPromises()

			expect(useSignMethodsStore().settings.emailToken?.token).toBe('')
		})

		it('keeps the code of the email dialog while the server accepts it', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })
			useSignMethodsStore().setEmailToken('123456')
			external().vm.$emit('code-required')
			await flushPromises()

			codeDialog()!.vm.$emit('confirmed', '123456')
			await flushPromises()

			expect(useSignMethodsStore().settings.emailToken?.token).toBe('123456')
		})

		it('asks for a new code when the page moves to another sign request', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: guest })
			external().vm.$emit('code-required')
			await flushPromises()
			codeDialog()!.vm.$emit('confirmed', '123456')
			await flushPromises()
			useSignMethodsStore().setEmailToken('123456')

			const signStore = useSignStore()
			const signerOfAnotherRequest = { ...signStore.document!.signers![0], signRequestId: 602, sign_request_uuid: 'another-sign-request-uuid', externalSigning: { offered: false, unresolved: true } }
			signStore.document = { ...signStore.document!, signers: [signerOfAnotherRequest] }
			currentRoute.params.uuid = 'another-sign-request-uuid'
			await flushPromises()

			expect(external().props('identity')).toEqual({ uuid: 'another-sign-request-uuid', method: 'emailToken', identifyValue: 'signer@example.org', token: '' })
			expect(useSignMethodsStore().settings.emailToken?.token).toBe('')
			expect(external().props('active')).toBe(true)
			expect(external().props('heldBySubmission')).toBe(true)
		})

		it('keeps a signer who confirms with a code by message on the external path when the page moves to another sign request', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: { ...guest, method: 'smsToken', identifyMethod: 'sms', value: '+5511999999999' } })
			external().vm.$emit('code-required')
			await flushPromises()
			codeDialog()!.vm.$emit('confirmed', '123456')
			await flushPromises()

			const signStore = useSignStore()
			const signerOfAnotherRequest = { ...signStore.document!.signers![0], signRequestId: 602, sign_request_uuid: 'another-sign-request-uuid', externalSigning: { offered: false, unresolved: true } }
			signStore.document = { ...signStore.document!, signers: [signerOfAnotherRequest] }
			currentRoute.params.uuid = 'another-sign-request-uuid'
			await flushPromises()

			expect(useSignMethodsStore().settings.emailToken).toBeUndefined()
			expect(external().props('identity')).toEqual({ uuid: 'another-sign-request-uuid', method: 'smsToken', identifyValue: '+5511999999999', token: '' })
			expect(external().props('heldBySubmission')).toBe(true)
		})

		it('keeps the external panel open when the lock of another sign request is released after the page moves to it', async () => {
			await renderSigner({ account: null, loggedUser: null, codeSigner: { ...guest, externalSigning: { offered: true, unresolved: true } } })
			const signStore = useSignStore()
			const signerOfAnotherRequest = { ...signStore.document!.signers![0], signRequestId: 602, sign_request_uuid: 'another-sign-request-uuid' }
			signStore.document = { ...signStore.document!, signers: [signerOfAnotherRequest] }
			currentRoute.params.uuid = 'another-sign-request-uuid'
			await flushPromises()

			external().vm.$emit('submission-lock', false)
			await flushPromises()

			expect(external().props('active')).toBe(true)
		})

		it('gives the code dialog the phone number of a signed in signer', async () => {
			vi.mocked(axios.get).mockImplementation(async (url: string) => ({
				data: { ocs: { data: url.endsWith('/account/me') ? { settings: { canRequestSign: false, hasSignatureFile: false, phoneNumber: '+5511999999999' } } : { elements: [] } } },
			}))
			await renderSigner({ codeSigner: { ...guest, method: 'smsToken', identifyMethod: 'account', value: 'signer' } })

			external().vm.$emit('code-required')
			await flushPromises()

			expect(codeDialog()!.props('phoneNumber')).toBe('+5511999999999')
		})
	})
})
