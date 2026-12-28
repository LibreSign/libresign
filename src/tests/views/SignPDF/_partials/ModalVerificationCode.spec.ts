/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ModalVerificationCode from '@/views/SignPDF/_partials/ModalVerificationCode.vue'
import { useSignStore } from '@/store/sign.js'
import { useSignMethodsStore } from '@/store/signMethods.js'

type ModalVerificationCodeVm = {
	dialogTitle: string
	progressText: string
	identityVerified: boolean
	tokenRequested: boolean
	token: string
	loading: boolean
	sendTo: string
	emailIsValid: boolean
	signMethodsStore: {
		settings: {
			emailToken?: {
				hasConfirmCode?: boolean
				hashOfEmail?: string
				blurredEmail?: string
			identifyMethod?: string
			}
		}
	}
	sendCode: () => void | Promise<void>
	requestNewCode: () => void
	signDocument: () => void
	requestCode: () => Promise<void>
	$nextTick: () => Promise<void>
}

type ModalVerificationCodeWrapper = VueWrapper<any> & {
	vm: ModalVerificationCodeVm
}

type SignMethodsStoreWithSettings = ReturnType<typeof useSignMethodsStore> & {
	settings: {
		emailToken?: {
			hasConfirmCode?: boolean
			hashOfEmail?: string
			blurredEmail?: string
			identifyMethod?: string
		}
		smsToken?: {
			identifyMethod?: string
		}
	}
}

const ensureEmailToken = (store: SignMethodsStoreWithSettings) => {
	if (!store.settings.emailToken) {
		store.settings.emailToken = {}
	}
	return store.settings.emailToken
}

// Mock axios
vi.mock('@nextcloud/axios', () => {
	const post = vi.fn().mockResolvedValue({ data: { ocs: { data: { message: 'Code sent' } } } })
	return {
		default: Object.assign(vi.fn().mockResolvedValue({ data: { ocs: { data: {} } } }), { post }),
		post,
	}
})

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string, params: Record<string, string | number> = {}) => `/ocs/v2.php${path.replace(/\{(\w+)\}/g, (_match, key: string) => String(params[key]))}`),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn(() => 6),
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))

vi.mock('@nextcloud/password-confirmation', () => ({
	confirmPassword: vi.fn().mockResolvedValue(true),
}))

const savedSignatureStore = vi.hoisted(() => ({
	useSavedSignature: vi.fn(),
	error: '' as string | { message?: string },
}))

vi.mock('@/store/signatureElements.js', () => ({
	useSignatureElementsStore: () => savedSignatureStore,
}))

describe('ModalVerificationCode (email mode)', () => {
	let wrapper: ModalVerificationCodeWrapper
	let signMethodsStore: SignMethodsStoreWithSettings

	const stubs = {
		NcDialog: { template: '<div><slot /></div>' },
		NcTextField: { template: '<input />' },
		NcButton: { template: '<button><slot /></button>' },
		NcLoadingIcon: { template: '<div />' },
		NcIconSvgWrapper: { template: '<div />' },
	}

	const stubsWithActions = {
		...stubs,
		NcDialog: { template: '<div><slot name="actions" /></div>' },
	}

	const stubsWithName = {
		...stubs,
		NcDialog: { props: ['name'], template: '<div><slot :name="name" /></div>' },
	}

	const mountEmail = (extraProps = {}) => mount(ModalVerificationCode, {
		props: { mode: 'email', ...extraProps },
		global: { stubs },
	}) as ModalVerificationCodeWrapper

	beforeEach(() => {
		setActivePinia(createPinia())
		signMethodsStore = useSignMethodsStore() as SignMethodsStoreWithSettings
		signMethodsStore.modal.emailToken = true
		ensureEmailToken(signMethodsStore)
		signMethodsStore.settings.emailToken = {
			hasConfirmCode: false,
			hashOfEmail: '5d41402abc4b2a76b9719d911017c592',
			blurredEmail: 'u***@email.com',
		}
	})

	it('does not send the entered email as a verification-code destination', async () => {
		vi.mocked(axios.post).mockClear()

		const signStore = useSignStore()
		signStore.document = {
			...signStore.document,
			fileId: 42,
			signers: [{ me: true, sign_request_uuid: '11111111-1111-4111-8111-111111111111' }],
		} as typeof signStore.document

		signMethodsStore.settings.emailToken = {
			hasConfirmCode: false,
			hashOfEmail: '86d912b85700794cef9540e274bc07fe',
			blurredEmail: 's*****@example.com',
			identifyMethod: 'email',
		}

		wrapper = mountEmail()
		wrapper.vm.sendTo = 'signer@example.com'

		expect(wrapper.vm.emailIsValid).toBe(true)

		await wrapper.vm.requestCode()

		expect(axios.post).toHaveBeenCalledTimes(1)

		const [url, body] = vi.mocked(axios.post).mock.calls[0]
		expect(url).toBe('/ocs/v2.php/apps/libresign/api/v1/sign/uuid/11111111-1111-4111-8111-111111111111/code')

		expect(body).toEqual({
			identifyMethod: 'email',
			signMethod: 'emailToken',
		})
		expect(body).not.toHaveProperty('identify')
	})

	it('displays progress indicator on step 1 in email mode', async () => {
		wrapper = mountEmail()

		const progressIndicator = wrapper.find('.progress-indicator')
		expect(progressIndicator.exists()).toBe(true)
		expect(progressIndicator.text()).toContain('Step 1 of 3 - Email verification')
	})

	it('displays explanatory text on step 1', async () => {
		wrapper = mountEmail()

		const explanation = wrapper.find('.step-explanation')
		expect(explanation.exists()).toBe(true)
		expect(explanation.text()).toContain('verify your identity')
		expect(explanation.text()).toContain('verification code')
	})

	it.each([
		{
			approvalContext: true,
			instruction: 'Confirm the email address associated with your own account.',
			excluded: 'where you received the signature request',
			completion: 'You can now sign to record your approval of the document.',
			action: 'Sign and approve document',
		},
		{
			approvalContext: false,
			instruction: 'enter the same email address where you received the signature request',
			excluded: 'your own account',
			completion: 'You can now sign the document.',
			action: 'Sign document',
		},
	])('renders verification and confirmation text for approval context $approvalContext', async ({ approvalContext, instruction, excluded, completion, action }) => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email', approvalContext },
			global: {
				stubs: {
					...stubs,
					NcDialog: { template: '<div><slot /><slot name="actions" /></div>' },
				},
			},
		}) as ModalVerificationCodeWrapper

		const explanation = wrapper.find('.step-explanation').text()
		expect(explanation).toContain(instruction)
		expect(explanation).not.toContain(excluded)

		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.signature-ready').text()).toBe(completion)
		const actionLabels = wrapper.findAll('button').map((button) => button.text().trim())
		expect(actionLabels).toContain(action)
		expect(actionLabels).not.toContain(approvalContext ? 'Sign document' : 'Sign and approve document')
	})

	it('shows correct dialog title for step 1 in email mode', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email' },
			global: { stubs: stubsWithName },
		})

		expect(wrapper.vm.dialogTitle).toBe('Email verification')
	})

	it('renders step-content class for styling in email mode', async () => {
		wrapper = mountEmail()

		expect(wrapper.find('.step-content').exists()).toBe(true)
	})

	it('shows contact on step 2', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		const contactDisplay = wrapper.find('.contact-display')
		expect(contactDisplay.exists()).toBe(true)
		expect(contactDisplay.text()).toContain('u***@email.com')
	})

	it('shows correct state on step 1 in email mode', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email' },
			global: { stubs: stubsWithActions },
		})

		expect(wrapper.vm.signMethodsStore.settings.emailToken.hasConfirmCode).toBe(false)
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('shows correct state on step 2 in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email' },
			global: { stubs: stubsWithActions },
		})

		expect(wrapper.vm.signMethodsStore.settings.emailToken.hasConfirmCode).toBe(true)
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('updates to step 3 when identityVerified is true in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.progress-indicator').text()).toContain('Step 3 of 3 - Signature confirmation')
	})

	it('shows verification success message on step 3 in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		const verificationSuccess = wrapper.find('.verification-success')
		expect(verificationSuccess.exists()).toBe(true)
		expect(verificationSuccess.text()).toContain('Your identity has been verified')
		expect(verificationSuccess.text()).toContain('You can now sign the document')
	})

	it('shows correct dialog title on step 3 in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email' },
			global: { stubs: stubsWithActions },
		})

		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.dialogTitle).toBe('Signature confirmation')
	})

	it('sendCode sets identityVerified to true in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		wrapper.vm.token = '123456'
		wrapper.vm.sendCode()

		expect(wrapper.vm.identityVerified).toBe(true)
	})

	it('requestNewCode resets identityVerified', async () => {
		wrapper = mountEmail()

		wrapper.vm.identityVerified = true
		wrapper.vm.requestNewCode()

		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('signDocument sets loading=true, emits change with token and does NOT self-close in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		wrapper.vm.token = '123456'
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		wrapper.vm.signDocument()

		expect(wrapper.vm.loading).toBe(true)
		expect(wrapper.emitted('change')).toBeTruthy()
		expect(wrapper.emitted('change')![0]).toEqual(['123456'])
		expect(wrapper.emitted('close')).toBeFalsy()
	})

	it('signStore.errors watcher resets loading when signing fails in email mode', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		const signStore = useSignStore()
		wrapper.vm.loading = true

		signStore.setSigningErrors([{ message: 'Signing failed' }])
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.loading).toBe(false)
	})

	it('signStore.errors watcher does NOT reset loading when loading is already false', async () => {
		ensureEmailToken(signMethodsStore).hasConfirmCode = true
		wrapper = mountEmail()

		const signStore = useSignStore()
		wrapper.vm.loading = false

		signStore.setSigningErrors([{ message: 'Signing failed' }])
		await wrapper.vm.$nextTick()

		// loading was already false, no change expected
		expect(wrapper.vm.loading).toBe(false)
	})
})

describe('ModalVerificationCode (token mode)', () => {
	let wrapper: ModalVerificationCodeWrapper
	let signMethodsStore: SignMethodsStoreWithSettings

	const stubs = {
		NcDialog: { template: '<div><slot /></div>' },
		NcTextField: { template: '<input />' },
		NcButton: { template: '<button><slot /></button>' },
		NcLoadingIcon: { template: '<div />' },
		NcIconSvgWrapper: { template: '<div />' },
	}

	const stubsWithActions = {
		...stubs,
		NcDialog: { template: '<div><slot name="actions" /></div>' },
	}

	const stubsWithName = {
		...stubs,
		NcDialog: { props: ['name'], template: '<div><slot :name="name" /></div>' },
	}

	const mountToken = (extraProps = {}) => mount(ModalVerificationCode, {
		props: { mode: 'token', phoneNumber: '', ...extraProps },
		global: { stubs },
	}) as ModalVerificationCodeWrapper

	beforeEach(() => {
		setActivePinia(createPinia())
		signMethodsStore = useSignMethodsStore() as SignMethodsStoreWithSettings
		signMethodsStore.modal.token = true
		signMethodsStore.settings.smsToken = {
			identifyMethod: 'email',
		}
	})

	it('displays progress indicator on step 1', async () => {
		wrapper = mountToken()

		const progressIndicator = wrapper.find('.progress-indicator')
		expect(progressIndicator.exists()).toBe(true)
		expect(progressIndicator.text()).toContain('Step 1 of 3 - Identity verification')
	})

	it('displays generic explanatory text (not phone-specific) on step 1', async () => {
		wrapper = mountToken()

		const explanation = wrapper.find('.step-explanation')
		expect(explanation.exists()).toBe(true)
		expect(explanation.text()).toContain('verify your identity')
		expect(explanation.text()).toContain('contact information')
		expect(explanation.text()).not.toContain('phone')
	})

	it('shows correct dialog title for step 1', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'token', phoneNumber: '' },
			global: { stubs: stubsWithName },
		})

		expect(wrapper.vm.dialogTitle).toBe('Identity verification')
	})

	it('uses generic "Contact information" label, not phone-specific', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'token', phoneNumber: '' },
			global: {
				stubs: {
					...stubs,
					NcTextField: { props: ['label'], template: '<input :label="label" />' },
				},
			},
		})

		expect(wrapper.html()).toContain('Contact information')
		expect(wrapper.html()).not.toContain('Phone number')
	})

	it('renders step-content class for styling', async () => {
		wrapper = mountToken()

		expect(wrapper.find('.step-content').exists()).toBe(true)
	})

	it('displays progress with correct 3-step numbering', async () => {
		wrapper = mountToken()

		expect(wrapper.vm.progressText).toContain('of 3')
		expect(wrapper.vm.progressText).not.toContain('of 2')
	})

	it('updates to step 2 when tokenRequested is true', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.progress-indicator').text()).toContain('Step 2 of 3 - Code validation')
	})

	it('updates to step 3 when identityVerified is true', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		expect(wrapper.find('.progress-indicator').text()).toContain('Step 3 of 3 - Signature confirmation')
	})

	it('shows correct state on step 1', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'token', phoneNumber: '' },
			global: { stubs: stubsWithActions },
		})

		expect(wrapper.vm.tokenRequested).toBe(false)
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('shows correct state on step 2', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'token', phoneNumber: '+5511999999999' },
			global: { stubs: stubsWithActions },
		})

		wrapper.vm.tokenRequested = true
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.tokenRequested).toBe(true)
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('shows verification success message on step 3', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		const verificationSuccess = wrapper.find('.verification-success')
		expect(verificationSuccess.exists()).toBe(true)
		expect(verificationSuccess.text()).toContain('Your identity has been verified')
		expect(verificationSuccess.text()).toContain('You can now sign the document')
	})

	it('shows correct dialog title on step 3', async () => {
		wrapper = mount(ModalVerificationCode, {
			props: { mode: 'token', phoneNumber: '+5511999999999' },
			global: { stubs: stubsWithActions },
		})

		wrapper.vm.tokenRequested = true
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.dialogTitle).toBe('Signature confirmation')
	})

	it('sendCode sets identityVerified to true', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		wrapper.vm.token = '123456'
		wrapper.vm.sendCode()

		expect(wrapper.vm.identityVerified).toBe(true)
	})

	it('requestNewCode resets tokenRequested state', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		wrapper.vm.token = '123456'
		wrapper.vm.identityVerified = true

		wrapper.vm.requestNewCode()

		expect(wrapper.vm.tokenRequested).toBe(false)
		expect(wrapper.vm.token).toBe('')
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('signDocument sets loading=true, emits change with token and does NOT self-close', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		wrapper.vm.tokenRequested = true
		wrapper.vm.token = '654321'
		wrapper.vm.identityVerified = true
		await wrapper.vm.$nextTick()

		wrapper.vm.signDocument()

		expect(wrapper.vm.loading).toBe(true)
		expect(wrapper.emitted('change')).toBeTruthy()
		expect(wrapper.emitted('change')![0]).toEqual(['654321'])
		expect(wrapper.emitted('close')).toBeFalsy()
	})

	it('signStore.errors watcher resets loading when signing fails', async () => {
		wrapper = mountToken({ phoneNumber: '+5511999999999' })

		const signStore = useSignStore()
		wrapper.vm.loading = true

		signStore.setSigningErrors([{ message: 'Signing failed' }])
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.loading).toBe(false)
	})
})

describe('ModalVerificationCode requestCode route (#8365)', () => {
	let signMethodsStore: SignMethodsStoreWithSettings

	const stubs = {
		NcDialog: { template: '<div><slot /></div>' },
		NcTextField: { template: '<input />' },
		NcButton: { template: '<button><slot /></button>' },
		NcLoadingIcon: { template: '<div />' },
		NcIconSvgWrapper: { template: '<div />' },
	}

	const mountToken = () => mount(ModalVerificationCode, {
		props: { mode: 'token', phoneNumber: '+5511999999999' },
		global: { stubs },
	}) as ModalVerificationCodeWrapper

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.mocked(axios.post).mockClear()
		signMethodsStore = useSignMethodsStore() as SignMethodsStoreWithSettings
		signMethodsStore.modal.token = true
		signMethodsStore.settings.smsToken = {
			identifyMethod: 'account',
		}
	})

	it('requests the code for an approver with the file uuid and the id-doc approval context', async () => {
		const signStore = useSignStore()
		// The document was uploaded by an external signer; the approver is not
		// among the signers (no entry with me: true), like the backend returns it.
		signStore.document = {
			...signStore.document,
			uuid: 'id-doc-file-uuid',
			fileId: 42,
			signers: [{ me: false, sign_request_uuid: 'external-signer-uuid', email: 'external@example.com' }],
			settings: { isApprover: true },
		} as typeof signStore.document

		const wrapper = mountToken()
		await wrapper.vm.requestCode()

		expect(axios.post).toHaveBeenCalledTimes(1)
		const [url] = vi.mocked(axios.post).mock.calls[0]
		expect(url).toBe('/ocs/v2.php/apps/libresign/api/v1/sign/uuid/id-doc-file-uuid/code?idDocApproval=true')
		expect(url).not.toContain('external-signer-uuid')
		expect(wrapper.vm.tokenRequested).toBe(true)
	})

	it('keeps requesting the code with the signer uuid for a regular signer', async () => {
		const signStore = useSignStore()
		signStore.document = {
			...signStore.document,
			uuid: 'file-uuid',
			fileId: 42,
			signers: [{ me: true, sign_request_uuid: 'my-signer-uuid' }],
			settings: { isApprover: false },
		} as typeof signStore.document

		const wrapper = mountToken()
		await wrapper.vm.requestCode()

		const [url] = vi.mocked(axios.post).mock.calls[0]
		expect(url).toBe('/ocs/v2.php/apps/libresign/api/v1/sign/uuid/my-signer-uuid/code')
	})

	it('uses the signer uuid when the approver is also a regular signer of the document', async () => {
		const signStore = useSignStore()
		signStore.document = {
			...signStore.document,
			uuid: 'file-uuid',
			fileId: 42,
			signers: [{ me: true, sign_request_uuid: 'my-signer-uuid' }],
			settings: { isApprover: true },
		} as typeof signStore.document

		const wrapper = mountToken()
		await wrapper.vm.requestCode()

		const [url] = vi.mocked(axios.post).mock.calls[0]
		expect(url).toBe('/ocs/v2.php/apps/libresign/api/v1/sign/uuid/my-signer-uuid/code')
	})
	it('does not request a code with fileId alone when signer UUID is unavailable', async () => {
		const signStore = useSignStore()
		signStore.document = {
			...signStore.document,
			fileId: 42,
			uuid: 'file-uuid',
			signers: [],
			settings: { isApprover: false },
		} as typeof signStore.document

		const wrapper = mountToken()
		await wrapper.vm.requestCode()

		expect(axios.post).not.toHaveBeenCalled()
		expect(wrapper.vm.tokenRequested).toBe(false)
		expect(wrapper.vm.loading).toBe(false)
	})
})

describe('ModalVerificationCode reusing the saved signature of an email signer', () => {
	const stubs = {
		NcDialog: { template: '<div><slot /></div>' },
		NcTextField: { template: '<input />' },
		NcButton: { template: '<button><slot /></button>' },
		NcLoadingIcon: { template: '<div />' },
		NcIconSvgWrapper: { template: '<div />' },
	}

	const mountSavedSignature = () => mount(ModalVerificationCode, {
		props: { mode: 'email', purpose: 'savedSignature' },
		global: { stubs },
	}) as ModalVerificationCodeWrapper

	beforeEach(() => {
		setActivePinia(createPinia())
		savedSignatureStore.useSavedSignature.mockReset()
		savedSignatureStore.error = ''
		const signMethodsStore = useSignMethodsStore() as SignMethodsStoreWithSettings
		signMethodsStore.settings.emailToken = {
			hasConfirmCode: true,
			hashOfEmail: '5d41402abc4b2a76b9719d911017c592',
			blurredEmail: 'u***@email.com',
		}
	})

	it('shows a two step progress', () => {
		const wrapper = mountSavedSignature()

		expect(wrapper.vm.progressText).toBe('Step 2 of 2 - Code validation')
	})

	it('sends the typed code to unlock the saved signature instead of continuing to sign', async () => {
		savedSignatureStore.useSavedSignature.mockResolvedValue(true)
		const wrapper = mountSavedSignature()
		wrapper.vm.token = '123456'
		await wrapper.vm.$nextTick()

		await wrapper.vm.sendCode()

		expect(savedSignatureStore.useSavedSignature).toHaveBeenCalledWith('123456')
		expect(wrapper.emitted('unlocked')).toHaveLength(1)
		expect(wrapper.emitted('change')).toBeUndefined()
		expect(wrapper.vm.identityVerified).toBe(false)
	})

	it('keeps the dialog open and shows the server error when the code is rejected', async () => {
		const { showError } = await import('@nextcloud/dialogs')
		vi.mocked(showError).mockClear()
		savedSignatureStore.useSavedSignature.mockResolvedValue(false)
		savedSignatureStore.error = { message: 'Invalid code.' }
		const wrapper = mountSavedSignature()
		wrapper.vm.token = '000000'
		await wrapper.vm.$nextTick()

		await wrapper.vm.sendCode()

		expect(wrapper.emitted('unlocked')).toBeUndefined()
		expect(showError).toHaveBeenCalledWith('Invalid code.')
	})

	it('prefills the signing modal after unlocking with the typed code', async () => {
		savedSignatureStore.useSavedSignature.mockResolvedValue(true)
		const unlockDialog = mountSavedSignature()
		unlockDialog.vm.token = '123456'
		await unlockDialog.vm.$nextTick()
		await unlockDialog.vm.sendCode()
		expect(unlockDialog.emitted('unlocked')).toHaveLength(1)
		unlockDialog.unmount()

		const wrapper = mount(ModalVerificationCode, {
			props: { mode: 'email' },
			global: { stubs },
		}) as ModalVerificationCodeWrapper

		expect(wrapper.vm.token).toBe('123456')
	})
})

describe('ModalVerificationCode for external signing', () => {
	const stubs = {
		NcDialog: { template: '<div><slot /></div>' },
		NcTextField: { template: '<input />' },
		NcButton: { template: '<button><slot /></button>' },
		NcLoadingIcon: { template: '<div />' },
		NcIconSvgWrapper: { template: '<div />' },
	}

	const mountForExternalSigning = (mode: 'email' | 'token') => mount(ModalVerificationCode, {
		props: { mode, purpose: 'externalSigning' },
		global: { stubs },
	}) as ModalVerificationCodeWrapper

	beforeEach(() => {
		setActivePinia(createPinia())
		const signMethodsStore = useSignMethodsStore() as SignMethodsStoreWithSettings
		signMethodsStore.settings.emailToken = {
			hasConfirmCode: true,
			hashOfEmail: '5d41402abc4b2a76b9719d911017c592',
			blurredEmail: 'u***@email.com',
		}
	})

	it('shows a two step progress for an email code', () => {
		const wrapper = mountForExternalSigning('email')

		expect(wrapper.vm.progressText).toBe('Step 2 of 2 - Code validation')
	})

	it('shows a two step progress for a code sent by message', () => {
		const wrapper = mountForExternalSigning('token')

		expect(wrapper.vm.progressText).toBe('Step 1 of 2 - Identity verification')
	})

	it.each(['email', 'token'] as const)('hands the typed %s code back instead of signing natively', async (mode) => {
		const wrapper = mountForExternalSigning(mode)
		if (mode === 'token') {
			wrapper.vm.tokenRequested = true
		}
		wrapper.vm.token = '123456'
		await wrapper.vm.$nextTick()

		await wrapper.vm.sendCode()

		expect(wrapper.emitted('confirmed')).toEqual([['123456']])
		expect(wrapper.emitted('change')).toBeUndefined()
		expect(wrapper.vm.identityVerified).toBe(false)
	})
})
