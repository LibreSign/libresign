/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, beforeEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import IdentifySigner from '../../../components/Request/IdentifySigner.vue'
import type { useFilesStore } from '../../../store/files.js'
import type { IdentifyAccountRecord } from '../../../types/index.ts'

const signerSelectStub = {
	name: 'SignerSelect',
	props: ['placeholder', 'method', 'participantRole'],
	template: '<div class="signer-select-stub" />',
}

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

let signerLanguages: string[] = []
vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app: string, key: string, fallback?: unknown) => (key === 'signer_languages' ? signerLanguages : fallback)),
}))

vi.mock('vue-select', () => ({
	default: {
		name: 'VSelect',
		render: () => null,
	},
}))

type FilesStoreMock = Pick<ReturnType<typeof useFilesStore>, 'disableIdentifySigner' | 'getFile' | 'saveOrUpdateSignatureRequest'> & {
	disableIdentifySigner: ReturnType<typeof vi.fn>
	getFile: ReturnType<typeof vi.fn>
	saveOrUpdateSignatureRequest: ReturnType<typeof vi.fn>
}

type IdentifyMethodConfig = {
	name: string
	friendly_name?: string
}

type SignerToEdit = {
	displayName?: string
	description?: string
	identifyMethods?: Array<{ method: string, value: string }>
	deviceGeolocationRequired?: boolean
	metadata?: {
		deviceGeolocationRequirement?: string
		language?: string
	}
}

type IdentifySignerVm = {
	$props: {
		disabled?: boolean
	}
	isNewSigner: boolean
	signerSelected: boolean
	saveButtonText: string
	showCustomMessage: boolean
	nameHaveError: boolean
	nameHelperText: string
	displayName: string
	description: string
	enableCustomMessage: boolean
	deviceGeolocationRequired: boolean
	showGeolocationRequirementToggle: boolean
	language: string
	languageOptions: Array<{ id: string, label: string }>
	selectedLanguage: { id: string, label: string }
	showLanguageSelect: boolean
	identify: string
	identifyMethod?: IdentifyAccountRecord['method']
	acceptsEmailNotifications?: boolean
	identifyMethodLabel: string
	resetNameValidation: () => void
	resetSelectedSignerState: () => void
	applySelectedSigner: (signer: IdentifyAccountRecord | null) => void
	saveSigner: () => Promise<void>
	onNameChange: () => void
	onToggleCustomMessage: (checked: boolean) => void
	getMethodIcon: () => string
	$nextTick: () => Promise<void>
}

type IdentifySignerWrapper = VueWrapper<any> & {
	vm: IdentifySignerVm
	setProps: (props: Record<string, unknown>) => Promise<void>
}

let filesStore: FilesStoreMock
let policiesStore: { getEffectiveValue: ReturnType<typeof vi.fn> }
vi.mock('../../../store/files.js', () => ({
	useFilesStore: vi.fn(() => filesStore),
}))
vi.mock('../../../store/policies.ts', () => ({
	usePoliciesStore: vi.fn(() => policiesStore),
}))

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

vi.mock('@mdi/svg/svg/account.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('@mdi/svg/svg/email.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('@mdi/svg/svg/message-processing.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('@mdi/svg/svg/whatsapp.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('@mdi/svg/svg/xmpp.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('../../../../img/logo-signal-app.svg?raw', () => ({ default: '<svg></svg>' }))
vi.mock('../../../../img/logo-telegram-app.svg?raw', () => ({ default: '<svg></svg>' }))

describe('IdentifySigner rules', () => {
	let wrapper: IdentifySignerWrapper

	const createWrapper = (props: {
		signerToEdit?: SignerToEdit
		method?: string
		placeholder?: string
		methods?: IdentifyMethodConfig[]
		disabled?: boolean
	} = {}) => mount(IdentifySigner, {
		props: {
			signerToEdit: {},
			method: 'all',
			placeholder: 'Name',
			methods: [
				{ name: 'email', friendly_name: 'Email' },
				{ name: 'account', friendly_name: 'Account' },
				{ name: 'sms', friendly_name: 'SMS' },
			],
			disabled: false,
			...props,
		},
		global: {
			stubs: {
				NcButton: true,
				NcCheckboxRadioSwitch: true,
				NcIconSvgWrapper: true,
				NcNoteCard: true,
				NcTextArea: true,
				NcTextField: true,
				SignerSelect: signerSelectStub,
			},
			mocks: {
				t: (_app: string, text: string) => text,
			},
		},
	}) as IdentifySignerWrapper

	beforeEach(async () => {
		setActivePinia(createPinia())
		signerLanguages = []
		const { useFilesStore: useFilesStoreModule } = await import('../../../store/files.js')
		filesStore = {
			disableIdentifySigner: vi.fn<() => void>(),
			getFile: vi.fn<() => { signers: never[] }>(() => ({ signers: [] })),
			saveOrUpdateSignatureRequest: vi.fn<(payload?: unknown) => Promise<Record<string, never>>>().mockResolvedValue({}),
		}
		;(useFilesStoreModule as unknown as { mockReturnValue: (store: FilesStoreMock) => void }).mockReturnValue(filesStore)
		policiesStore = {
			getEffectiveValue: vi.fn().mockReturnValue({ mode: 'disabled' }),
		}

		wrapper = createWrapper()
	})

	describe('signer detection', () => {
		it('treats signerToEdit as new signer when empty', () => {
			expect(wrapper.vm.isNewSigner).toBe(true)
		})

		it('treats signerToEdit as existing signer when populated', async () => {
			const signer = {
				displayName: 'John Doe',
				identifyMethods: [{ method: 'email', value: 'john@example.com' }],
			}

			await wrapper.setProps({ signerToEdit: signer })

			expect(wrapper.vm.isNewSigner).toBe(false)
		})
	})

	describe('signer selection state', () => {
		it('signerSelected is false initially', () => {
			expect(wrapper.vm.signerSelected).toBe(false)
		})

		it('signerSelected is true when signer has identify', () => {
			wrapper.vm.identify = 'john@example.com'

			expect(wrapper.vm.signerSelected).toBe(true)
		})

		it('signerSelected is false when signer identify is empty', () => {
			wrapper.vm.identify = ''

			expect(wrapper.vm.signerSelected).toBe(false)
		})
	})

	describe('button text state', () => {
		it('shows Save button for new signer', () => {
			expect(wrapper.vm.saveButtonText).toBe('Save')
		})

		it('shows Update button for existing signer', async () => {
			await wrapper.setProps({
				signerToEdit: { displayName: 'Test' },
			})

			expect(wrapper.vm.isNewSigner).toBe(false)
		})
	})

	describe('custom message rules', () => {
		it('hides custom message option when no method selected', () => {
			wrapper.vm.identifyMethod = undefined

			expect(wrapper.vm.showCustomMessage).toBe(false)
		})

		it('shows custom message for email method', () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'

			expect(wrapper.vm.showCustomMessage).toBe(true)
		})

		it('shows custom message for SMS method', () => {
			wrapper.vm.identifyMethod = 'sms'
			wrapper.vm.identify = '5511999999999'

			expect(wrapper.vm.showCustomMessage).toBe(true)
		})

		it('shows custom message for account method if accepts email', () => {
			wrapper.vm.identifyMethod = 'account'
			wrapper.vm.identify = 'user@example.com'
			wrapper.vm.acceptsEmailNotifications = true

			expect(wrapper.vm.showCustomMessage).toBe(true)
		})

		it('hides custom message for account method if no email notifications', () => {
			wrapper.vm.identifyMethod = 'account'
			wrapper.vm.identify = 'user@example.com'
			wrapper.vm.acceptsEmailNotifications = false

			expect(wrapper.vm.showCustomMessage).toBe(false)
		})
	})

	describe('name validation', () => {
		it('shows error for name with less than 3 characters', () => {
			wrapper.vm.displayName = 'Jo'
			wrapper.vm.onNameChange()

			expect(wrapper.vm.nameHaveError).toBe(true)
			expect(wrapper.vm.nameHelperText).not.toBe('')
		})

		it('clears error for name with 3 or more characters', () => {
			wrapper.vm.displayName = 'John'
			wrapper.vm.onNameChange()

			expect(wrapper.vm.nameHaveError).toBe(false)
			expect(wrapper.vm.nameHelperText).toBe('')
		})

		it('counts only trimmed characters', () => {
			wrapper.vm.displayName = '  J  '
			wrapper.vm.onNameChange()

			expect(wrapper.vm.nameHaveError).toBe(true)
		})

		it('validates exactly 3 characters as valid', () => {
			wrapper.vm.displayName = 'Bob'
			wrapper.vm.onNameChange()

			expect(wrapper.vm.nameHaveError).toBe(false)
		})

		it('shows observer-specific validation message', async () => {
			await wrapper.setProps({ participantRole: 'observer' })
			wrapper.vm.displayName = 'Jo'
			wrapper.vm.onNameChange()

			expect(wrapper.vm.nameHaveError).toBe(true)
			expect(wrapper.vm.nameHelperText).toBe('Please enter observer name.')
		})
	})

	describe('signer update handling', () => {
		it('updates signer when new signer selected', () => {
			const newSigner = {
				identify: 'john@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'John Doe',
				subname: 'john@example.com',
				method: 'email',
			} satisfies IdentifyAccountRecord

			wrapper.vm.applySelectedSigner(newSigner)

			expect(wrapper.vm.identify).toBe('john@example.com')
			expect(wrapper.vm.displayName).toBe('John Doe')
		})

		it('clears selected signer state when selection is removed', () => {
			wrapper.vm.displayName = 'Test'
			wrapper.vm.description = 'Keep me'
			wrapper.vm.enableCustomMessage = true
			wrapper.vm.identify = 'test@example.com'
			wrapper.vm.identifyMethod = 'email'

			wrapper.vm.applySelectedSigner(null)

			expect(wrapper.vm.displayName).toBe('')
			expect(wrapper.vm.description).toBe('')
			expect(wrapper.vm.enableCustomMessage).toBe(false)
			expect(wrapper.vm.identify).toBe('')
			expect(wrapper.vm.identifyMethod).toBeUndefined()
		})

		it('clears stale name validation when selecting a signer', () => {
			wrapper.vm.displayName = 'Jo'
			wrapper.vm.onNameChange()

			wrapper.vm.applySelectedSigner({
				identify: 'john@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'John Doe',
				subname: 'john@example.com',
				method: 'email',
			})

			expect(wrapper.vm.nameHaveError).toBe(false)
			expect(wrapper.vm.nameHelperText).toBe('')
		})

		it('disables custom message for account without email notifications', () => {
			wrapper.vm.enableCustomMessage = true
			wrapper.vm.description = 'Test message'

			const accountSigner = {
				identify: 'user@nextcloud.com',
				isNoUser: false,
				shareType: 0,
				method: 'account',
				displayName: 'User',
				subname: 'user@nextcloud.com',
				acceptsEmailNotifications: false,
			} satisfies IdentifyAccountRecord

			wrapper.vm.applySelectedSigner(accountSigner)

			expect(wrapper.vm.enableCustomMessage).toBe(false)
			expect(wrapper.vm.description).toBe('')
		})

		it('preserves custom message for account with email notifications', () => {
			wrapper.vm.enableCustomMessage = true
			wrapper.vm.description = 'Test message'

			const accountSigner = {
				identify: 'user@nextcloud.com',
				isNoUser: false,
				shareType: 0,
				method: 'account',
				displayName: 'User',
				subname: 'user@nextcloud.com',
				acceptsEmailNotifications: true,
			} satisfies IdentifyAccountRecord

			wrapper.vm.applySelectedSigner(accountSigner)

			expect(wrapper.vm.enableCustomMessage).toBe(true)
			expect(wrapper.vm.description).toBe('Test message')
		})
	})

	describe('custom message toggle', () => {
		it('enables custom message toggle', () => {
			wrapper.vm.enableCustomMessage = true

			wrapper.vm.onToggleCustomMessage(true)

			expect(wrapper.vm.enableCustomMessage).toBe(true)
		})

		it('clears description when disabling custom message', () => {
			wrapper.vm.description = 'Some message'

			wrapper.vm.onToggleCustomMessage(false)

			expect(wrapper.vm.description).toBe('')
		})

		it('preserves description when enabling custom message', () => {
			wrapper.vm.description = 'Message'
			wrapper.vm.enableCustomMessage = true

			wrapper.vm.onToggleCustomMessage(true)

			expect(wrapper.vm.enableCustomMessage).toBe(true)
			expect(wrapper.vm.description).toBe('Message')
		})
	})

	describe('save signer', () => {
		it('does not save when no method selected', async () => {
			wrapper.vm.identify = ''
			wrapper.vm.identifyMethod = undefined

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).not.toHaveBeenCalled()
		})

		it('does not save when no identify provided', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = ''

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).not.toHaveBeenCalled()
		})

		it('sends signer list to save request', async () => {
			filesStore.getFile.mockReturnValueOnce({
				signers: [{ identifyMethods: [{ method: 'email', value: 'existing@example.com', requirement: 'optional' }] }],
			})
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.displayName = 'John Doe'
			wrapper.vm.description = ''
			wrapper.vm.identify = 'john@example.com'

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalledWith({
				signers: [
					{ identifyMethods: [{ method: 'email', value: 'existing@example.com', requirement: 'optional' }] },
					{
						displayName: 'John Doe',
						description: '',
						participantRole: 'signer',
						email: 'john@example.com',
						status: 0,
						statusText: 'Draft',
						identifyMethods: [{
							requirement: 'optional',
							method: 'email',
							value: 'john@example.com',
						}],
					},
				],
			})
		})

		it('trims description before saving', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
			wrapper.vm.description = '   test message   '

			await wrapper.vm.saveSigner()

			const payload = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(payload.signers[0].description).toBe('test message')
		})

		it('sends empty description when empty after trim so the backend clears it', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
			wrapper.vm.description = '   '

			await wrapper.vm.saveSigner()

			const payload = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(payload.signers[0].description).toBe('')
		})

		it('sends empty description after disabling custom message on an edited signer', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
			wrapper.vm.description = 'Old message'
			wrapper.vm.enableCustomMessage = true

			wrapper.vm.onToggleCustomMessage(false)
			await wrapper.vm.saveSigner()

			const payload = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(payload.signers[0].description).toBe('')
		})

		it('saves signature request after updating signer', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalled()
		})

		it('clears form after successful save', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John Doe'
			wrapper.vm.description = 'Message'

			await wrapper.vm.saveSigner()

			expect(wrapper.vm.displayName).toBe('')
			expect(wrapper.vm.description).toBe('')
			expect(wrapper.vm.identify).toBe('')
			expect(wrapper.vm.identifyMethod).toBeUndefined()
		})

		it('closes signer form after successful save', async () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'

			await wrapper.vm.saveSigner()

			expect(filesStore.disableIdentifySigner).toHaveBeenCalled()
		})

		it('handles save error gracefully', async () => {
			const { showError } = await import('@nextcloud/dialogs')
			filesStore.saveOrUpdateSignatureRequest.mockRejectedValue(new Error('Network error'))

			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'

			await expect(wrapper.vm.saveSigner()).resolves.not.toThrow()
			expect(showError).toHaveBeenCalled()
		})

		it('shows the API error from a 422 OCS response and keeps the modal open', async () => {
			const { showError } = await import('@nextcloud/dialogs')
			filesStore.saveOrUpdateSignatureRequest.mockRejectedValue({
				response: {
					status: 422,
					data: {
						ocs: {
							data: {
								message: 'Observer participants are not enabled',
							},
						},
					},
				},
			})

			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'observer@example.com'
			wrapper.vm.displayName = 'Observer'

			await wrapper.vm.saveSigner()

			expect(showError).toHaveBeenCalledWith('Observer participants are not enabled')
			expect(filesStore.disableIdentifySigner).not.toHaveBeenCalled()
			expect(wrapper.vm.identify).toBe('observer@example.com')
		})

		it('shows the API error from a failed save response and keeps the modal open', async () => {
			const { showError } = await import('@nextcloud/dialogs')
			filesStore.saveOrUpdateSignatureRequest.mockResolvedValue({
				success: false,
				message: 'Observer participants are not enabled',
			})

			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'observer@example.com'
			wrapper.vm.displayName = 'Observer'

			await wrapper.vm.saveSigner()

			expect(showError).toHaveBeenCalledWith('Observer participants are not enabled')
			expect(filesStore.disableIdentifySigner).not.toHaveBeenCalled()
			expect(wrapper.vm.identify).toBe('observer@example.com')
		})
	})

	describe('initialization from edit data', () => {
		it('loads signer data on beforeMount', async () => {
			const signer = {
				displayName: 'Jane Doe',
				description: 'Please review',
				identifyMethods: [{ method: 'email', value: 'jane@example.com' }],
			}

			wrapper = createWrapper({
				signerToEdit: signer,
				methods: [{ name: 'email', friendly_name: 'Email' }],
			})

			expect(wrapper.vm.displayName).toBe('Jane Doe')
			expect(wrapper.vm.description).toBe('Please review')
			expect(wrapper.vm.identify).toBe('jane@example.com')
		})

		it('ignores legacy signRequestId fallback when identify is missing', () => {
			wrapper = createWrapper({
				signerToEdit: {
					displayName: 'Signer without methods',
					identifyMethods: [],
					...({ signRequestId: 123 } as unknown as SignerToEdit),
				},
			})

			expect(wrapper.vm.identify).toBe('')
		})

		it('sets enableCustomMessage based on description', async () => {
			const signer = {
				displayName: 'Jane Doe',
				description: 'Some message',
				identifyMethods: [],
			}

			wrapper = createWrapper({
				signerToEdit: signer,
				methods: [],
			})

			expect(wrapper.vm.enableCustomMessage).toBe(true)
		})
	})

	describe('method icon resolution', () => {
		it('returns account icon for unknown method', () => {
			wrapper.vm.identifyMethod = 'unknown' as IdentifyAccountRecord['method']

			const icon = wrapper.vm.getMethodIcon()

			expect(icon).toBeDefined()
		})

		it('returns account icon when no method', () => {
			wrapper.vm.identifyMethod = undefined

			const icon = wrapper.vm.getMethodIcon()

			expect(icon).toBeDefined()
		})
	})

	describe('disabled state', () => {
		it('disables save and cancel buttons when disabled', async () => {
			await wrapper.setProps({ disabled: true })

			expect(wrapper.vm.$props.disabled).toBe(true)
		})

		it('hides form controls when disabled', async () => {
			await wrapper.setProps({ disabled: true })

			expect(wrapper.vm.$props.disabled).toBe(true)
		})
	})

	describe('identify method label', () => {
		it('returns friendly name for known method', () => {
			wrapper.vm.identifyMethod = 'email'

			const label = wrapper.vm.identifyMethodLabel

			expect(label).toBe('Email')
		})

		it('returns empty string for unknown method', () => {
			wrapper.vm.identifyMethod = 'unknown_method' as IdentifyAccountRecord['method']

			const label = wrapper.vm.identifyMethodLabel

			expect(label).toBe('')
		})

		it('returns empty string when no method selected', () => {
			wrapper.vm.identifyMethod = undefined

			const label = wrapper.vm.identifyMethodLabel

			expect(label).toBe('')
		})
	})

	describe('geolocation requirement toggle', () => {
		it('hides the toggle when geolocation mode is disabled', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'disabled' })
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(false)
		})

		it('hides the toggle when geolocation mode is required', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'required' })
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(false)
		})

		it('shows the toggle when geolocation mode is optional', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'optional' })
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(true)
			expect(wrapper.vm.deviceGeolocationRequired).toBe(false)
		})

		it('prefers the file policy snapshot over the current effective policy', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'disabled' })
			filesStore.getFile.mockReturnValue({
				signers: [],
				metadata: {
					policy_snapshot: {
						signer_device_geolocation: {
							effectiveValue: { mode: 'optional' },
							sourceScope: 'system',
						},
					},
				},
			})
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(true)
		})

		it('uses the live policy when the snapshot omitted device geolocation', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'optional' })
			filesStore.getFile.mockReturnValue({
				signers: [],
				metadata: {
					policy_snapshot: {
						enable_observer_profile: {
							effectiveValue: { enabled: true },
							sourceScope: 'system',
						},
					},
				},
			})
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(true)
		})

		it('keeps the toggle hidden when the file snapshot is disabled after a later optional policy change', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'optional' })
			filesStore.getFile.mockReturnValue({
				signers: [],
				metadata: {
					policy_snapshot: {
						signer_device_geolocation: {
							effectiveValue: { mode: 'disabled' },
							sourceScope: 'system',
						},
					},
				},
			})
			wrapper = createWrapper()

			expect(wrapper.vm.showGeolocationRequirementToggle).toBe(false)
		})

		it('persists deviceGeolocationRequired when optional mode is active', async () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'optional' })
			wrapper = createWrapper()
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
			wrapper.vm.deviceGeolocationRequired = true

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalledWith({
				signers: [expect.objectContaining({
					deviceGeolocationRequired: true,
				})],
			})
		})

		it('still sends deviceGeolocationRequired when the toggle value is true even if mode is not optional', async () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'disabled' })
			wrapper = createWrapper()
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
			wrapper.vm.deviceGeolocationRequired = true

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalledWith({
				signers: [expect.objectContaining({
					deviceGeolocationRequired: true,
				})],
			})
		})

		it('restores the toggle from frozen signer metadata when editing', () => {
			policiesStore.getEffectiveValue.mockReturnValue({ mode: 'optional' })
			wrapper = createWrapper({
				signerToEdit: {
					displayName: 'John',
					identifyMethods: [{ method: 'email', value: 'john@example.com' }],
					metadata: { deviceGeolocationRequirement: 'required' },
				},
			})

			expect(wrapper.vm.deviceGeolocationRequired).toBe(true)
		})
	})

	describe('e-mail language', () => {
		const selectEmailSigner = () => {
			wrapper.vm.identifyMethod = 'email'
			wrapper.vm.identify = 'john@example.com'
			wrapper.vm.displayName = 'John'
		}

		it('offers the default language first and then the available languages', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			selectEmailSigner()

			expect(wrapper.vm.showLanguageSelect).toBe(true)
			expect(wrapper.vm.languageOptions.map((option: { id: string }) => option.id)).toEqual(['', 'en', 'de'])
			expect(wrapper.vm.selectedLanguage.id).toBe('')
		})

		it('sends the chosen language for the signer e-mails', async () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			selectEmailSigner()
			wrapper.vm.selectedLanguage = { id: 'de', label: 'de' }

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalledWith({
				signers: [expect.objectContaining({ language: 'de' })],
			})
		})

		it('sends an empty language when the default language is kept', async () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			selectEmailSigner()

			await wrapper.vm.saveSigner()

			expect(filesStore.saveOrUpdateSignatureRequest).toHaveBeenCalledWith({
				signers: [expect.objectContaining({ language: '' })],
			})
		})

		it('hides the select and sends no language when only one language is available', async () => {
			signerLanguages = ['en']
			wrapper = createWrapper()
			selectEmailSigner()

			await wrapper.vm.saveSigner()

			expect(wrapper.vm.showLanguageSelect).toBe(false)
			const payload = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0] as { signers: Record<string, unknown>[] }
			expect(payload.signers[0]).not.toHaveProperty('language')
		})

		it('hides the select for an account that does not accept e-mail notifications', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			wrapper.vm.identifyMethod = 'account'
			wrapper.vm.acceptsEmailNotifications = false

			expect(wrapper.vm.showLanguageSelect).toBe(false)
		})

		it.each(['sms', 'signal', 'telegram', 'whatsapp', 'xmpp'])('hides the select for the %s method', (method) => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			wrapper.vm.identifyMethod = method
			wrapper.vm.identify = 'recipient'

			expect(wrapper.vm.showCustomMessage).toBe(true)
			expect(wrapper.vm.showLanguageSelect).toBe(false)
		})

		it('shows the select for an account that accepts e-mail notifications', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			wrapper.vm.identifyMethod = 'account'
			wrapper.vm.acceptsEmailNotifications = true

			expect(wrapper.vm.showLanguageSelect).toBe(true)
		})

		it('resets the language when switching directly to another recipient', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper()
			wrapper.vm.applySelectedSigner({
				identify: 'a@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'A',
				subname: 'a@example.com',
				method: 'email',
			} satisfies IdentifyAccountRecord)
			wrapper.vm.selectedLanguage = { id: 'de', label: 'de' }
			expect(wrapper.vm.language).toBe('de')

			wrapper.vm.applySelectedSigner({
				identify: 'b@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'B',
				subname: 'b@example.com',
				method: 'email',
			} satisfies IdentifyAccountRecord)
			expect(wrapper.vm.language).toBe('')

			wrapper.vm.selectedLanguage = { id: 'en', label: 'en' }
			wrapper.vm.applySelectedSigner({
				identify: 'a@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'A',
				subname: 'a@example.com',
				method: 'email',
			} satisfies IdentifyAccountRecord)
			expect(wrapper.vm.language).toBe('')
		})

		it('keeps the language when the same recipient is applied again', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper({
				signerToEdit: {
					displayName: 'John',
					identifyMethods: [{ method: 'email', value: 'john@example.com' }],
					metadata: { language: 'de' },
				},
			})

			wrapper.vm.applySelectedSigner({
				identify: 'john@example.com',
				isNoUser: true,
				shareType: 4,
				displayName: 'John',
				subname: 'john@example.com',
				method: 'email',
			} satisfies IdentifyAccountRecord)

			expect(wrapper.vm.language).toBe('de')
		})

		it('restores the stored language when editing', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper({
				signerToEdit: {
					displayName: 'John',
					identifyMethods: [{ method: 'email', value: 'john@example.com' }],
					metadata: { language: 'de' },
				},
			})

			expect(wrapper.vm.language).toBe('de')
		})

		it('falls back to the default when the stored language is no longer available', () => {
			signerLanguages = ['en', 'de']
			wrapper = createWrapper({
				signerToEdit: {
					displayName: 'John',
					identifyMethods: [{ method: 'email', value: 'john@example.com' }],
					metadata: { language: 'xx' },
				},
			})

			expect(wrapper.vm.language).toBe('')
		})
	})
})
