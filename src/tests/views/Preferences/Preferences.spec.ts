/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EffectivePolicyState, SignatureFlowMode } from '../../../types/index.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { createL10nMock } from '../../testHelpers/l10n.js'

const fetchEffectivePoliciesMock = vi.fn()
const saveUserPreferenceMock = vi.fn()
const saveUserPreferenceCompoundMock = vi.fn()
const clearUserPreferenceMock = vi.fn()
const getPolicyMock = vi.fn<(policyKey: string) => EffectivePolicyState | null>()
const loadStateMock = vi.fn()

vi.mock('@nextcloud/vue/components/NcAppContent', () => ({
	default: { name: 'NcAppContent', template: '<div><slot /></div>' },
}))

vi.mock('@nextcloud/l10n', () => createL10nMock())

vi.mock('../../../logger.js', () => ({
	default: {
		error: vi.fn(),
		warn: vi.fn(),
		info: vi.fn(),
		debug: vi.fn(),
	},
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (...args: unknown[]) => loadStateMock(...args),
}))

vi.mock('../../../store/policies', () => ({
	usePoliciesStore: () => ({
		fetchEffectivePolicies: fetchEffectivePoliciesMock,
		saveUserPreference: saveUserPreferenceMock,
		saveUserPreferenceCompound: saveUserPreferenceCompoundMock,
		clearUserPreference: clearUserPreferenceMock,
		getPolicy: getPolicyMock,
	}),
}))

const userConfigUpdateMock = vi.fn()
const userConfigOnUpdateMock = vi.fn()
const userConfigState: { warn_without_visible_signature_fields?: boolean, skip_direct_sign_confirmation?: boolean } = {}

vi.mock('../../../store/userconfig.js', () => ({
	useUserConfigStore: () => ({
		get warn_without_visible_signature_fields() {
			return userConfigState.warn_without_visible_signature_fields
		},
		get skip_direct_sign_confirmation() {
			return userConfigState.skip_direct_sign_confirmation
		},
		update: userConfigUpdateMock,
		onUpdate: userConfigOnUpdateMock,
	}),
}))

const NcSettingsSection = defineComponent({
	name: 'NcSettingsSection',
	props: ['name', 'description'],
	template: '<section><h2>{{ name }}</h2><p>{{ description }}</p><slot /></section>',
})

const NcNoteCard = defineComponent({
	name: 'NcNoteCard',
	props: ['type'],
	template: '<div class="note-card"><slot /></div>',
})

const NcCheckboxRadioSwitch = defineComponent({
	name: 'NcCheckboxRadioSwitch',
	props: ['value', 'modelValue', 'type', 'disabled', 'name'],
	emits: ['update:modelValue'],
	template: '<label class="switch"><slot /></label>',
})

const NcButton = defineComponent({
	name: 'NcButton',
	props: ['type', 'disabled'],
	emits: ['click'],
	template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
})

const NcIconSvgWrapper = defineComponent({
	name: 'NcIconSvgWrapper',
	template: '<span class="icon-wrapper" />',
})

const NcLoadingIcon = defineComponent({
	name: 'NcLoadingIcon',
	template: '<span class="loading-icon" />',
})

const SignatureFooterRuleEditor = defineComponent({
	name: 'SignatureFooterRuleEditor',
	props: ['modelValue', 'inheritedTemplate'],
	emits: ['update:modelValue'],
	template: '<div class="signature-footer-rule-editor-stub">Footer editor</div>',
})

const SignatureFlowScalarRuleEditor = defineComponent({
	name: 'SignatureFlowScalarRuleEditor',
	props: ['modelValue', 'editorScope', 'editorMode'],
	emits: ['update:modelValue'],
	template: '<div class="signature-flow-rule-editor-stub">Flow editor</div>',
})

const SignatureTextRuleEditor = defineComponent({
	name: 'SignatureTextRuleEditor',
	props: ['modelValue', 'editorScope', 'editorMode'],
	emits: ['update:modelValue'],
	template: '<div class="signature-text-rule-editor-stub">Signature stamp editor</div>',
})

const TsaRuleEditor = defineComponent({
	name: 'TsaRuleEditor',
	props: ['modelValue', 'editorScope', 'editorMode'],
	emits: ['update:modelValue'],
	template: '<div class="tsa-rule-editor-stub">TSA editor</div>',
})

const CrlValidationRuleEditor = defineComponent({
	name: 'CrlValidationRuleEditor',
	props: ['modelValue', 'editorScope', 'editorMode'],
	emits: ['update:modelValue'],
	template: '<div class="crl-validation-rule-editor-stub">CRL validation editor</div>',
})

function createPolicyState(overrides: Partial<EffectivePolicyState> & Pick<EffectivePolicyState, 'policyKey'>): EffectivePolicyState {
	const { policyKey, ...rest } = overrides

	return {
		policyKey,
		effectiveValue: 'parallel',
		inheritedValue: null,
		sourceScope: 'system',
		visible: true,
		editableByCurrentActor: true,
		allowedValues: ['parallel', 'ordered_numeric'],
		blockedBy: null,
		canSaveAsUserDefault: true,
		canUseAsRequestOverride: true,
		preferenceWasCleared: false,
		groupCount: 0,
		userCount: 0,
		everyoneCount: 0,
		meta: { supportsUserPreference: true },
		...rest,
	}
}

const signatureStampPreferenceValue = JSON.stringify({
	template: 'Signed by {{SignerCommonName}}',
	template_font_size: 9.8,
	signature_font_size: 20,
	signature_width: 350,
	signature_height: 100,
	background_type: 'default',
	render_mode: 'GRAPHIC_AND_DESCRIPTION',
})

const signatureStampEditorValue = JSON.stringify({
	template: 'Signed by {{SignerCommonName}}',
	template_font_size: 9.8,
	signature_font_size: 20,
	signature_width: 350,
	signature_height: 100,
	background_type: 'default',
	render_mode: 'default',
})

describe('Preferences view', () => {
	beforeEach(() => {
		loadStateMock.mockReset().mockImplementation((_app: string, key: string, fallback: unknown) => {
			if (key === 'can_request_sign') {
				return true
			}

			return fallback
		})
		fetchEffectivePoliciesMock.mockReset().mockResolvedValue(undefined)
		userConfigUpdateMock.mockReset().mockResolvedValue(undefined)
		userConfigOnUpdateMock.mockReset()
		delete userConfigState.warn_without_visible_signature_fields
		delete userConfigState.skip_direct_sign_confirmation
		saveUserPreferenceMock.mockReset().mockResolvedValue(undefined)
		saveUserPreferenceCompoundMock.mockReset().mockResolvedValue(null)
		clearUserPreferenceMock.mockReset().mockResolvedValue(undefined)
		getPolicyMock.mockReset().mockReturnValue({
			policyKey: 'signature_flow',
			effectiveValue: 'parallel',
			inheritedValue: null,
			sourceScope: 'system',
			visible: true,
			editableByCurrentActor: true,
			allowedValues: ['parallel', 'ordered_numeric'],
			blockedBy: null,
			canSaveAsUserDefault: true,
			canUseAsRequestOverride: true,
			preferenceWasCleared: false,
			groupCount: 0,
			userCount: 0,
			everyoneCount: 0,
			meta: { supportsUserPreference: true },
		})
	})

	async function createWrapper() {
		vi.resetModules()
		const { default: Preferences } = await import('../../../views/Preferences/Preferences.vue')
		return mount(Preferences, {
			global: {
				stubs: {
					NcSettingsSection,
					NcNoteCard,
					NcCheckboxRadioSwitch,
					NcButton,
					NcIconSvgWrapper,
					NcLoadingIcon,
					SignatureFlowScalarRuleEditor,
					SignatureFooterRuleEditor,
					SignatureTextRuleEditor,
					TsaRuleEditor,
					CrlValidationRuleEditor,
				},
			},
		})
	}

	it('restores the immediate signing confirmation from personal preferences', async () => {
		userConfigState.skip_direct_sign_confirmation = true
		const wrapper = await createWrapper()
		await nextTick()
		expect(wrapper.vm.confirmDirectSigning).toBe(false)
		expect(wrapper.text()).toContain('Confirm before signing a PDF immediately')
		await wrapper.vm.onConfirmDirectSigningChange(true)
		expect(userConfigUpdateMock).toHaveBeenCalledWith('skip_direct_sign_confirmation', false)
		expect(wrapper.vm.confirmDirectSigning).toBe(true)
	})

	it('does not claim the confirmation preference was changed when persistence fails', async () => {
		const wrapper = await createWrapper()
		await nextTick()
		userConfigUpdateMock.mockRejectedValueOnce(new Error('request failed'))
		await wrapper.vm.onConfirmDirectSigningChange(false)
		expect(wrapper.vm.confirmDirectSigning).toBe(true)
		expect(userConfigOnUpdateMock).toHaveBeenCalledWith('skip_direct_sign_confirmation', false)
		expect(wrapper.vm.errorMessageFor('skip_direct_sign_confirmation')).toContain('Could not save')
	})

	it('loads effective policies on mount', async () => {
		await createWrapper()
		await nextTick()

		expect(fetchEffectivePoliciesMock).toHaveBeenCalledTimes(1)
	}, 30000)

	it('renders preferences when personal defaults are allowed even if user cannot create signature requests', async () => {
		loadStateMock.mockImplementation((_app: string, key: string, fallback: unknown) => {
			if (key === 'can_request_sign') {
				return false
			}

			return fallback
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.findComponent({ name: 'NcSettingsSection' }).exists()).toBe(true)
		expect(wrapper.text()).toContain('Signing order')
	})

	it('renders signing order section without verbose summary labels', async () => {
		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).toContain('Signing order')
		expect(wrapper.text()).not.toContain('Effective value')
		expect(wrapper.text()).not.toContain('Source')
	})

	it('saves a user preference when requested', async () => {
		const wrapper = await createWrapper()

		await wrapper.vm.savePreference('ordered_numeric' as SignatureFlowMode)

		expect(saveUserPreferenceMock).toHaveBeenCalledWith('signature_flow', 'ordered_numeric')
	})

	it('clears a saved user preference', async () => {
		getPolicyMock.mockReturnValue({
			policyKey: 'signature_flow',
			effectiveValue: 'ordered_numeric',
			inheritedValue: null,
			sourceScope: 'user',
			visible: true,
			editableByCurrentActor: true,
			allowedValues: ['parallel', 'ordered_numeric'],
			blockedBy: null,
			canSaveAsUserDefault: true,
			canUseAsRequestOverride: true,
			preferenceWasCleared: false,
			groupCount: 0,
			userCount: 0,
			everyoneCount: 0,
			meta: { supportsUserPreference: true },
		})
		const wrapper = await createWrapper()

		await wrapper.vm.clearPreference()

		expect(clearUserPreferenceMock).toHaveBeenCalledWith('signature_flow')
	})

	it('refreshes effective policies after reset to avoid stale local value', async () => {
		let currentPolicy: EffectivePolicyState = {
			policyKey: 'signature_flow',
			effectiveValue: 'ordered_numeric',
			inheritedValue: null,
			sourceScope: 'user',
			visible: true,
			editableByCurrentActor: true,
			allowedValues: ['parallel', 'ordered_numeric'],
			blockedBy: null,
			canSaveAsUserDefault: true,
			canUseAsRequestOverride: true,
			preferenceWasCleared: false,
			groupCount: 0,
			userCount: 0,
			everyoneCount: 0,
			meta: { supportsUserPreference: true },
		}
		let shouldApplyCanonicalAfterFetch = false

		getPolicyMock.mockImplementation(() => currentPolicy)
		clearUserPreferenceMock.mockImplementation(async () => {
			currentPolicy = {
				...currentPolicy,
				sourceScope: 'user_policy',
				// Simulate a stale DELETE response payload that still carries the previous effective value.
				effectiveValue: 'ordered_numeric',
			}
			shouldApplyCanonicalAfterFetch = true
		})
		fetchEffectivePoliciesMock.mockImplementation(async () => {
			if (!shouldApplyCanonicalAfterFetch) {
				return
			}
			currentPolicy = {
				...currentPolicy,
				effectiveValue: 'parallel',
			}
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.vm.selectedPreferenceValues.signature_flow).toBe('ordered_numeric')

		await wrapper.vm.undoAutoSaveByKey('signature_flow')
		await nextTick()

		expect(clearUserPreferenceMock).toHaveBeenCalledWith('signature_flow')
		expect(fetchEffectivePoliciesMock).toHaveBeenCalledTimes(2)
		expect(wrapper.vm.selectedPreferenceValues.signature_flow).toBe('parallel')
	})

	it('shows an informational note when saving is blocked', async () => {
		getPolicyMock.mockReturnValue({
			policyKey: 'signature_flow',
			effectiveValue: 'parallel',
			inheritedValue: null,
			sourceScope: 'user',
			visible: true,
			editableByCurrentActor: false,
			allowedValues: ['parallel'],
			blockedBy: 'group',
			canSaveAsUserDefault: false,
			canUseAsRequestOverride: false,
			preferenceWasCleared: false,
			groupCount: 0,
			userCount: 0,
			everyoneCount: 0,
			meta: { supportsUserPreference: true },
		})
		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).toContain('does not allow saving a personal default')
	})

	it('does not render footer preference section when user customization is not allowed', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":false}',
					inheritedValue: null,
					sourceScope: 'system',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			return {
				policyKey: 'signature_flow',
				effectiveValue: 'parallel',
				inheritedValue: null,
				sourceScope: 'system',
				visible: true,
				editableByCurrentActor: true,
				allowedValues: ['parallel', 'ordered_numeric'],
				blockedBy: null,
				canSaveAsUserDefault: false,
				canUseAsRequestOverride: true,
				preferenceWasCleared: false,
				groupCount: 0,
				userCount: 0,
				everyoneCount: 0,
				meta: { supportsUserPreference: true },
			}
		})

		const wrapper = await createWrapper()

		expect(wrapper.text()).not.toContain('Signature footer')
		expect(wrapper.findComponent({ name: 'SignatureFooterRuleEditor' }).exists()).toBe(false)
	})

	it('renders footer preference section when user customization is allowed', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":false}',
					inheritedValue: null,
					sourceScope: 'system',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			if (key === 'docmdp') {
				return null
			}

			return {
				policyKey: 'signature_flow',
				effectiveValue: 'parallel',
				inheritedValue: null,
				sourceScope: 'system',
				visible: true,
				editableByCurrentActor: true,
				allowedValues: ['parallel', 'ordered_numeric'],
				blockedBy: null,
				canSaveAsUserDefault: true,
				canUseAsRequestOverride: true,
				preferenceWasCleared: false,
				groupCount: 0,
				userCount: 0,
				everyoneCount: 0,
				meta: { supportsUserPreference: true },
			}
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).toContain('Signature footer')
		expect(wrapper.findComponent({ name: 'SignatureFooterRuleEditor' }).exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'SignatureFooterRuleEditor' }).props('showPreview')).toBeUndefined()
	})

	it('auto-saves footer preference changes and hides manual action buttons', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Inherited footer template"}',
					inheritedValue: null,
					sourceScope: 'system',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).toContain('Signature footer')

		await wrapper.vm.onPreferenceChange('add_footer', '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Changed template"}')

		expect(saveUserPreferenceMock).toHaveBeenCalledWith(
			'add_footer',
			'{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Changed template","previewWidth":595,"previewHeight":100,"previewZoom":100}',
		)
	})

	it('auto-saves signing order changes without manual save button', async () => {
		const wrapper = await createWrapper()

		expect(wrapper.text()).not.toContain('Save as my default')

		await wrapper.vm.onPreferenceChange('signature_flow', 'ordered_numeric')

		expect(saveUserPreferenceMock).toHaveBeenCalledWith('signature_flow', 'ordered_numeric')
	})

	it('ignores no-op preference updates emitted during editor hydration', async () => {
		const wrapper = await createWrapper()
		await nextTick()

		saveUserPreferenceMock.mockClear()

		await wrapper.vm.onPreferenceChange('signature_flow', 'parallel')

		expect(saveUserPreferenceMock).not.toHaveBeenCalled()
	})

	it('does not autosave preference updates before initialization finishes', async () => {
		let resolveFetchEffectivePolicies: () => void = () => {}
		const pendingFetch = new Promise<void>((resolve) => {
			resolveFetchEffectivePolicies = () => {
				resolve()
			}
		})
		fetchEffectivePoliciesMock.mockImplementation(() => pendingFetch)

		const wrapper = await createWrapper()

		expect(wrapper.vm.preferencesReady).toBe(false)

		await wrapper.vm.onPreferenceChange('signature_flow', 'ordered_numeric')

		expect(saveUserPreferenceMock).not.toHaveBeenCalled()

		resolveFetchEffectivePolicies()
		await nextTick()
		await Promise.resolve()

		expect(wrapper.vm.preferencesReady).toBe(true)

		await wrapper.vm.onPreferenceChange('signature_flow', 'parallel')
		await wrapper.vm.onPreferenceChange('signature_flow', 'ordered_numeric')

		expect(saveUserPreferenceMock).toHaveBeenCalledWith('signature_flow', 'ordered_numeric')
	})

	it('ignores footer updates that only normalize to the current effective value', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Inherited footer template"}',
					inheritedValue: null,
					sourceScope: 'group',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		saveUserPreferenceMock.mockClear()

		await wrapper.vm.onPreferenceChange('add_footer', '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Inherited footer template","previewWidth":595,"previewHeight":100,"previewZoom":100}')

		expect(saveUserPreferenceMock).not.toHaveBeenCalled()
	})

	it('does not expose reset action after footer autosave when no persisted user default exists yet', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":false}',
					inheritedValue: null,
					sourceScope: 'system',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		wrapper.vm.onPreferenceChange('add_footer', '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Changed template"}')
		await Promise.resolve()
		await nextTick()

		expect(saveUserPreferenceMock).toHaveBeenCalledWith(
			'add_footer',
			'{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Changed template","previewWidth":595,"previewHeight":100,"previewZoom":100}',
		)
		await vi.waitFor(() => {
			expect(wrapper.vm.isAutoSaveSavedFor('add_footer')).toBe(true)
		})
		expect(wrapper.vm.canUndoAutoSaveFor('add_footer')).toBe(false)

		await wrapper.vm.undoAutoSaveByKey('add_footer')

		expect(clearUserPreferenceMock).not.toHaveBeenCalled()
		expect(wrapper.vm.canUndoAutoSaveFor('add_footer')).toBe(false)
	})

	it('renders footer preference when a user preference already exists even if saving is blocked', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":false,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"Current user template"}',
					inheritedValue: null,
					sourceScope: 'user',
					visible: true,
					editableByCurrentActor: false,
					allowedValues: [],
					blockedBy: 'group',
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: false,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}

			if (key === 'docmdp') {
				return null
			}

			return {
				policyKey: 'signature_flow',
				effectiveValue: 'parallel',
				inheritedValue: null,
				sourceScope: 'system',
				visible: true,
				editableByCurrentActor: true,
				allowedValues: ['parallel', 'ordered_numeric'],
				blockedBy: null,
				canSaveAsUserDefault: true,
				canUseAsRequestOverride: true,
				preferenceWasCleared: false,
				groupCount: 0,
				userCount: 0,
				everyoneCount: 0,
				meta: { supportsUserPreference: true },
			}
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).toContain('Signature footer')
		expect(wrapper.findComponent({ name: 'SignatureFooterRuleEditor' }).exists()).toBe(false)
		expect(wrapper.text()).toContain('does not allow saving a personal default')
	})

	it('hides the merged signature stamp preference when its companion policy blocks personal defaults', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'signature_stamp') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: signatureStampPreferenceValue,
					canSaveAsUserDefault: true,
				})
			}

			if (key === 'collect_metadata') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: true,
					inheritedValue: null,
					sourceScope: 'group',
					blockedBy: 'group',
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: false,
				})
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.text()).not.toContain('Signature appearance')
		expect(wrapper.text()).not.toContain('Collect signer metadata')
		expect(wrapper.vm.preferenceEntries.some((entry: { definition: { key: string } }) => entry.definition.key === 'signature_stamp')).toBe(false)
		expect(wrapper.findComponent({ name: 'SignatureTextRuleEditor' }).exists()).toBe(false)
	})

	it('saves signature rejection as the five values instead of an object on the parent key', async () => {
		const effectiveValues: Record<string, unknown> = {
			rejection_enabled: false,
			rejection_behavior: 'cancel',
			rejection_comment_mode: 'optional',
			rejection_visibility: 'participants',
			rejection_comment_visibility: 'requester',
		}
		getPolicyMock.mockImplementation((key: string) => key in effectiveValues
			? createPolicyState({ policyKey: key, effectiveValue: effectiveValues[key] as string, allowedValues: [] })
			: null)

		const wrapper = await createWrapper()
		await nextTick()
		await flushPromises()

		await wrapper.vm.onPreferenceChange('rejection_enabled', {
			enabled: true,
			behavior: 'cancel',
			commentMode: 'optional',
			visibility: 'participants',
			commentVisibility: 'requester',
		})
		await flushPromises()

		expect(saveUserPreferenceCompoundMock).toHaveBeenCalledWith('rejection_enabled', { ...effectiveValues, rejection_enabled: true })
		expect(saveUserPreferenceMock).not.toHaveBeenCalled()
	})

	it('clears the signature rejection preference of the five keys', async () => {
		const keys = ['rejection_enabled', 'rejection_behavior', 'rejection_comment_mode', 'rejection_visibility', 'rejection_comment_visibility']
		getPolicyMock.mockImplementation((key: string) => keys.includes(key)
			? createPolicyState({ policyKey: key, effectiveValue: true, sourceScope: 'user', allowedValues: [] })
			: null)

		const wrapper = await createWrapper()
		await flushPromises()

		await (wrapper.vm as unknown as { clearPreferenceByKey: (key: string) => Promise<void> }).clearPreferenceByKey('rejection_enabled')

		expect(clearUserPreferenceMock.mock.calls.map(([key]) => key)).toEqual(keys)
	})

	it('saves collect metadata changes through the merged signature stamp preference', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'signature_stamp') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: signatureStampPreferenceValue,
				})
			}

			if (key === 'collect_metadata') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: true,
					allowedValues: [],
				})
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()
		saveUserPreferenceMock.mockClear()

		await wrapper.vm.onPreferenceChange('signature_stamp', {
			signatureStampValue: signatureStampEditorValue,
			collectMetadataEnabled: false,
		})

		expect(saveUserPreferenceMock).toHaveBeenCalledTimes(1)
		expect(saveUserPreferenceMock).toHaveBeenCalledWith('collect_metadata', false)
	})

	it('saves signature stamp and collect metadata when both merged values change', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'signature_stamp') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: signatureStampPreferenceValue,
				})
			}

			if (key === 'collect_metadata') {
				return createPolicyState({
					policyKey: key,
					effectiveValue: true,
					allowedValues: [],
				})
			}

			return null
		})

		const wrapper = await createWrapper()
		await nextTick()
		saveUserPreferenceMock.mockClear()

		const changedSignatureStampValue = JSON.stringify({
			template: 'Signed by {{SignerCommonName}}\nCustom footer',
			template_font_size: 9.8,
			signature_font_size: 20,
			signature_width: 350,
			signature_height: 100,
			background_type: 'default',
			render_mode: 'default',
		})

		await wrapper.vm.onPreferenceChange('signature_stamp', {
			signatureStampValue: changedSignatureStampValue,
			collectMetadataEnabled: false,
		})

		expect(saveUserPreferenceMock).toHaveBeenCalledTimes(2)
		expect(saveUserPreferenceMock).toHaveBeenNthCalledWith(1, 'signature_stamp', changedSignatureStampValue)
		expect(saveUserPreferenceMock).toHaveBeenNthCalledWith(2, 'collect_metadata', false)
	})

	it('shows reset button on page load when user already has a saved preference', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'signature_flow') {
				return {
					policyKey: 'signature_flow',
					effectiveValue: 'ordered_numeric',
					inheritedValue: null,
					sourceScope: 'user',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: ['parallel', 'ordered_numeric'],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}
			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		// Reset button must be visible even without any in-session change
		expect(wrapper.vm.canUndoAutoSaveFor('signature_flow')).toBe(true)
		expect(wrapper.vm.undoLabelFor('signature_flow')).toBe('Reset to default')
	})

	it('uses reset-to-default label and only shows reset when a saved preference exists', async () => {
		const wrapper = await createWrapper()
		await nextTick()

		// Initially no saved preference → button hidden
		expect(wrapper.vm.canUndoAutoSaveFor('signature_flow')).toBe(false)
		expect(wrapper.vm.undoLabelFor('signature_flow')).toBe('Reset to default')

		// Changing value does not create temporary undo state anymore
		wrapper.vm.onPreferenceChange('signature_flow', 'ordered_numeric')
		expect(wrapper.vm.canUndoAutoSaveFor('signature_flow')).toBe(false)
		expect(wrapper.vm.undoLabelFor('signature_flow')).toBe('Reset to default')
	})
	it('shows reset button for add_footer on page load when user has a saved preference', async () => {
		getPolicyMock.mockImplementation((key: string) => {
			if (key === 'add_footer') {
				return {
					policyKey: 'add_footer',
					effectiveValue: '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"My custom template"}',
					inheritedValue: null,
					sourceScope: 'user',
					visible: true,
					editableByCurrentActor: true,
					allowedValues: [],
					blockedBy: null,
					canSaveAsUserDefault: true,
					canUseAsRequestOverride: true,
					preferenceWasCleared: false,
					groupCount: 0,
					userCount: 0,
					everyoneCount: 0,
					meta: { supportsUserPreference: true },
				}
			}
			return null
		})

		const wrapper = await createWrapper()
		await nextTick()

		expect(wrapper.vm.canUndoAutoSaveFor('add_footer')).toBe(true)
		expect(wrapper.vm.undoLabelFor('add_footer')).toBe('Reset to default')
	})

	it('shows a failed policy save only in the section of that policy', async () => {
		saveUserPreferenceMock.mockRejectedValueOnce(new Error('network'))

		const wrapper = await createWrapper()
		await nextTick()

		await wrapper.vm.savePreference('ordered_numeric' as SignatureFlowMode)
		await nextTick()

		expect(wrapper.vm.errorMessageFor('signature_flow')).toBe('Could not save your preference. Try again.')
		expect(wrapper.vm.errorMessageFor('warn_without_visible_signature_fields')).toBe('')
		const notes = wrapper.findAll('.note-card').filter((note) => note.text().includes('Could not save your preference. Try again.'))
		expect(notes).toHaveLength(1)
	})

	describe('warning about signers without visible signature fields (#8324)', () => {
		const WARN_KEY = 'warn_without_visible_signature_fields'

		function findWarnSwitch(wrapper: Awaited<ReturnType<typeof createWrapper>>) {
			return wrapper.findAllComponents(NcCheckboxRadioSwitch)
				.find((component) => component.attributes('id') === 'preferences-warn-without-visible-signature-fields')
		}

		it('renders the setting in its own section with the switch and its description', async () => {
			const wrapper = await createWrapper()
			await nextTick()

			const warnSwitch = findWarnSwitch(wrapper)
			expect(warnSwitch?.exists()).toBe(true)
			expect(warnSwitch?.props('type')).toBe('switch')
			expect(warnSwitch?.text()).toContain('Warn me when requesting signatures without visible fields')
			expect(wrapper.text()).toContain('Show a warning when one or more signers will sign without a visible signature on the PDF.')
		})

		it('renders the switch enabled by default when no value was saved', async () => {
			const wrapper = await createWrapper()
			await nextTick()

			expect(findWarnSwitch(wrapper)?.props('modelValue')).toBe(true)
		})

		it('renders the switch disabled when the saved value is false', async () => {
			userConfigState.warn_without_visible_signature_fields = false

			const wrapper = await createWrapper()
			await nextTick()

			expect(findWarnSwitch(wrapper)?.props('modelValue')).toBe(false)
		})

		it('saves the preference disabled through the user config API', async () => {
			const wrapper = await createWrapper()
			await nextTick()

			await findWarnSwitch(wrapper)?.vm.$emit('update:modelValue', false)
			await nextTick()

			expect(userConfigUpdateMock).toHaveBeenCalledWith(WARN_KEY, false)
			expect(findWarnSwitch(wrapper)?.props('modelValue')).toBe(false)
			expect(wrapper.vm.isAutoSaveSavedFor(WARN_KEY)).toBe(true)
		})

		it('saves the preference enabled again, restoring the warning', async () => {
			userConfigState.warn_without_visible_signature_fields = false

			const wrapper = await createWrapper()
			await nextTick()

			await findWarnSwitch(wrapper)?.vm.$emit('update:modelValue', true)
			await nextTick()

			expect(userConfigUpdateMock).toHaveBeenCalledWith(WARN_KEY, true)
			expect(findWarnSwitch(wrapper)?.props('modelValue')).toBe(true)
		})

		it('restores the previous value when saving fails', async () => {
			userConfigUpdateMock.mockRejectedValueOnce(new Error('network'))

			const wrapper = await createWrapper()
			await nextTick()

			await findWarnSwitch(wrapper)?.vm.$emit('update:modelValue', false)
			await nextTick()
			await nextTick()

			expect(findWarnSwitch(wrapper)?.props('modelValue')).toBe(true)
			expect(userConfigOnUpdateMock).toHaveBeenCalledWith(WARN_KEY, true)
			expect(wrapper.vm.isAutoSaveSavedFor(WARN_KEY)).toBe(false)
		})

		it('shows the preferences error feedback in its own section when saving fails', async () => {
			userConfigUpdateMock.mockRejectedValueOnce(new Error('network'))

			const wrapper = await createWrapper()
			await nextTick()

			await findWarnSwitch(wrapper)?.vm.$emit('update:modelValue', false)
			await nextTick()
			await nextTick()

			expect(wrapper.vm.errorMessageFor(WARN_KEY)).toBe('Could not save your preference. Try again.')
			expect(wrapper.vm.errorMessageFor('signature_flow')).toBe('')
			const notes = wrapper.findAll('.note-card').filter((note) => note.text().includes('Could not save your preference. Try again.'))
			expect(notes).toHaveLength(1)
		})

		it('does not save when the emitted value equals the current one', async () => {
			const wrapper = await createWrapper()
			await nextTick()

			await findWarnSwitch(wrapper)?.vm.$emit('update:modelValue', true)
			await nextTick()

			expect(userConfigUpdateMock).not.toHaveBeenCalled()
		})
	})
})
