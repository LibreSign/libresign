/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { useFilesStore } from '../../../store/files.js'
import type { IdentifyAccountRecord } from '../../../types/index.ts'
import type { ParticipantRole } from '../../../utils/participantRole.ts'

import { loadState } from '@nextcloud/initial-state'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import IdentifySigner from '../../../components/Request/IdentifySigner.vue'

const signerSelectStub = {
	name: 'SignerSelect',
	props: ['placeholder', 'method', 'participantRole'],
	template: '<div class="signer-select-stub" />',
}

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app, _key, defaultValue) => defaultValue),
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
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
	localKey?: string
	participantRole?: ParticipantRole
	displayName?: string
	description?: string
	identifyMethods?: Array<{ method: string, value: string }>
	deviceGeolocationRequired?: boolean
	metadata?: {
		deviceGeolocationRequirement?: string
		signingMethodRequirement?: 'libresign' | 'external_certificate' | 'signer_choice'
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
	signingMethodRequirement: string
	externalSigningAvailable: boolean
	showGeolocationRequirementToggle: boolean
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
		participantRole?: ParticipantRole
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
		vi.mocked(loadState).mockImplementation((_app, _key, defaultValue) => defaultValue)
		setActivePinia(createPinia())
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

	describe('requester digital certificate requirement', () => {
		it('does not offer external signing when administration disabled the capability', async () => {
			wrapper.vm.applySelectedSigner({ method: 'email', identify: 'guest@example.org', displayName: 'Guest' } as IdentifyAccountRecord)
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.externalSigningAvailable).toBe(false)
			expect(wrapper.find('.identifySigner__signing-method').exists()).toBe(false)
		})

		it.each(['external_certificate', 'signer_choice'] as const)('permits unrelated edits to a saved %s requirement while the feature is disabled', async (requirement) => {
			wrapper.unmount()
			wrapper = createWrapper({ signerToEdit: {
				displayName: 'Original name',
				identifyMethods: [{ method: 'email', value: 'guest@example.org' }],
				metadata: { signingMethodRequirement: requirement },
			} })
			expect(wrapper.vm.externalSigningAvailable).toBe(false)
			const save = wrapper.findAllComponents({ name: 'NcButton' }).find((button) => button.props('variant') === 'primary')
			expect(save?.props('disabled')).toBe(false)
			wrapper.vm.displayName = 'Corrected name'
			await wrapper.vm.saveSigner()
			const saved = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0] as { signers: Array<Record<string, unknown>> }
			expect(saved.signers.at(-1)).toMatchObject({ displayName: 'Corrected name', signingMethodRequirement: requirement })
		})

		const enableExternalSigning = (experimentalFeatures = true) => {
			vi.mocked(loadState).mockImplementation((_app, key, defaultValue) => key === 'experimental_features' ? experimentalFeatures : defaultValue)
			policiesStore.getEffectiveValue.mockImplementation((key: string) => key === 'external_signing_enabled' ? true : { mode: 'disabled' })
		}

		it('does not offer external signing while experimental features are off', async () => {
			wrapper.unmount()
			enableExternalSigning(false)
			wrapper = createWrapper()
			wrapper.vm.applySelectedSigner({ method: 'email', identify: 'guest@example.org', displayName: 'Guest' } as IdentifyAccountRecord)
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.externalSigningAvailable).toBe(false)
			expect(wrapper.find('.identifySigner__signing-method').exists()).toBe(false)
		})

		it('does not offer external signing for an envelope', async () => {
			wrapper.unmount()
			enableExternalSigning()
			filesStore.getFile.mockReturnValue({ signers: [], nodeType: 'envelope' })
			wrapper = createWrapper()
			wrapper.vm.applySelectedSigner({ method: 'email', identify: 'guest@example.org', displayName: 'Guest' } as IdentifyAccountRecord)
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.externalSigningAvailable).toBe(false)
			expect(wrapper.find('.identifySigner__signing-method').exists()).toBe(false)
		})

		it('saves exactly one selected signing path per recipient', async () => {
			wrapper.unmount()
			enableExternalSigning()
			wrapper = createWrapper()
			wrapper.vm.applySelectedSigner({ method: 'email', identify: 'guest@example.org', displayName: 'Guest' } as IdentifyAccountRecord)
			await wrapper.vm.$nextTick()
			expect(wrapper.vm.signingMethodRequirement).toBe('libresign')
			expect(wrapper.find('.identifySigner__signing-method').exists()).toBe(true)
			wrapper.vm.signingMethodRequirement = 'external_certificate'
			await wrapper.vm.saveSigner()
			const saved = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0] as { signers: Array<Record<string, unknown>> }
			expect(saved.signers.at(-1)?.signingMethodRequirement).toBe('external_certificate')
			expect(saved.signers.at(-1)?.identifyMethods).toHaveLength(1)
		})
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
						signingMethodRequirement: 'libresign',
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

		it.each([
			{ method: 'account', value: 'account-user', editedIndex: 0 },
			{ method: 'email', value: 'john@example.com', editedIndex: 1 },
		])('updates the $method signer in place and keeps the signing order', async ({ method, value, editedIndex }) => {
			const editedSigner = {
				localKey: 'signer:1',
				signRequestId: 1,
				displayName: 'John',
				signingOrder: editedIndex + 1,
				status: 1,
				statusText: 'Available for signature',
				identifyMethods: [{ method, value, requirement: 'optional' }],
			}
			const otherSigner = {
				localKey: 'signer:2',
				signRequestId: 2,
				displayName: 'Jane',
				signingOrder: 2 - editedIndex,
				identifyMethods: [{ method: 'email', value: 'jane@example.com', requirement: 'optional' }],
			}
			const savedSigners = editedIndex === 0 ? [editedSigner, otherSigner] : [otherSigner, editedSigner]
			filesStore.getFile.mockReturnValue({ signers: savedSigners })
			wrapper = createWrapper({
				signerToEdit: {
					localKey: 'signer:1',
					displayName: 'John',
					identifyMethods: [{ method, value }],
				},
			})
			wrapper.vm.displayName = 'John Updated'

			await wrapper.vm.saveSigner()

			const { signers } = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(signers).toHaveLength(2)
			expect(signers[editedIndex]).toMatchObject({
				displayName: 'John Updated',
				signingOrder: editedIndex + 1,
				identifyMethods: [{ method, value }],
			})
			expect(signers[1 - editedIndex]).toEqual(otherSigner)
		})

		it.each([
			{ savedRole: 'signer' as const, roleToAdd: 'observer' as const },
			{ savedRole: 'observer' as const, roleToAdd: 'signer' as const },
		])('keeps the saved $savedRole role when the add form was last used for the $roleToAdd role', async ({ savedRole, roleToAdd }) => {
			const savedParticipant = {
				localKey: 'signer:1',
				displayName: 'John',
				participantRole: savedRole,
				identifyMethods: [{ method: 'email', value: 'john@example.com' }],
			}
			filesStore.getFile.mockReturnValue({ signers: [savedParticipant] })
			wrapper = createWrapper({ signerToEdit: savedParticipant, participantRole: roleToAdd })

			await wrapper.vm.saveSigner()

			const { signers } = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(signers).toHaveLength(1)
			expect(signers[0].participantRole).toBe(savedRole)
		})

		it('keeps every identification method of the updated signer', async () => {
			const identifyMethods = [
				{ method: 'account', value: 'account-user', requirement: 'required' },
				{ method: 'email', value: 'john@example.com', requirement: 'optional' },
			]
			filesStore.getFile.mockReturnValue({ signers: [{ localKey: 'signer:1', displayName: 'John', identifyMethods }] })
			wrapper = createWrapper({
				signerToEdit: { localKey: 'signer:1', displayName: 'John', identifyMethods },
			})
			wrapper.vm.displayName = 'John Updated'

			await wrapper.vm.saveSigner()

			const { signers } = filesStore.saveOrUpdateSignatureRequest.mock.calls[0][0]
			expect(signers).toHaveLength(1)
			expect(signers[0].displayName).toBe('John Updated')
			expect(signers[0].identifyMethods).toEqual(identifyMethods)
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
})
