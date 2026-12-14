/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref } from 'vue'
import { beforeEach, describe, expect, it } from 'vitest'

import {
	configState,
	currentUserState,
	fetchGroupPolicy,
	fetchSystemPolicy,
	getPolicy,
	resetWorkbenchHarness,
	saveGroupPolicy,
	saveSystemPolicy,
	saveUserPolicyForUser,
} from '../workbenchTestUtils.ts'
import type { EffectivePolicyState } from '../../../../../../types/index.ts'
import {
	canRenderPersonalPreferencePolicy,
	canRenderWorkbenchPolicyForGroupAdmin,
} from '../../../../../../views/Preferences/personalPreferenceVisibility.ts'
import { useCatalogPresentation } from '../../../../../../views/Settings/PolicyWorkbench/Catalog/composables/useCatalogPresentation.ts'
import { useCatalogRuleCreation } from '../../../../../../views/Settings/PolicyWorkbench/Catalog/composables/useCatalogRuleCreation.ts'
import { createRealPolicyWorkbenchState } from '../../../../../../views/Settings/PolicyWorkbench/useRealPolicyWorkbench.ts'

const POLICY_KEY = 'external_signer_integration'

function createIntegrationPolicyState(overrides: Partial<EffectivePolicyState> = {}): EffectivePolicyState {
	return {
		policyKey: POLICY_KEY,
		effectiveValue: false,
		sourceScope: 'system',
		visible: true,
		editableByCurrentActor: true,
		allowedValues: [false, true],
		blockedBy: null,
		canSaveAsUserDefault: false,
		canUseAsRequestOverride: false,
		preferenceWasCleared: false,
		groupCount: 0,
		userCount: 0,
		everyoneCount: 0,
		meta: {
			supportedScopes: ['system', 'group', 'user'],
			supportsUserPreference: false,
			canCreateDescendantRules: true,
		},
		...overrides,
	}
}

describe('external signer integration workbench', () => {
	beforeEach(() => {
		resetWorkbenchHarness()
	})

	it('places external_signer_integration in the who-can-sign category and lets an admin configure system, group, and user scopes', async () => {
		getPolicy.mockImplementation((key: string) => {
			if (key === POLICY_KEY) {
				return createIntegrationPolicyState({
					effectiveValue: false,
					sourceScope: 'system',
					editableByCurrentActor: true,
				})
			}

			return createIntegrationPolicyState({ policyKey: key, effectiveValue: 'parallel' })
		})

		const state = createRealPolicyWorkbenchState()
		const presentation = useCatalogPresentation({
			visibleSettingSummaries: computed(() => state.visibleSettingSummaries),
			settingsFilter: ref(''),
			catalogLayout: ref('cards'),
			isCatalogCollapsed: ref(false),
			isSmallViewport: ref(false),
		})
		const whoCanSignSection = presentation.visibleCategorySections.value.find((section) => section.key === 'who-can-sign')
		expect(whoCanSignSection?.summaries.some((summary) => summary.key === POLICY_KEY)).toBe(true)

		state.openSetting(POLICY_KEY)
		await Promise.resolve()
		await Promise.resolve()

		const ruleCreation = useCatalogRuleCreation({ state })
		expect(ruleCreation.allowedCreateScopes.value).toEqual(['system', 'group', 'user'])

		state.startEditor({ scope: 'system' })
		state.updateDraftValue(true as never)
		state.updateDraftAllowOverride(false)
		await state.saveDraft()
		expect(saveSystemPolicy).toHaveBeenCalledWith(POLICY_KEY, true, false)

		state.startEditor({ scope: 'group' })
		state.updateDraftTargets(['finance'])
		state.updateDraftValue(true as never)
		state.updateDraftAllowOverride(true)
		await state.saveDraft()
		expect(saveGroupPolicy).toHaveBeenCalledWith('finance', POLICY_KEY, true, true)

		state.startEditor({ scope: 'user' })
		state.updateDraftTargets(['user1'])
		state.updateDraftValue(true as never)
		state.updateDraftAllowOverride(false)
		await state.saveDraft()
		expect(saveUserPolicyForUser).toHaveBeenCalledWith('user1', POLICY_KEY, true, false)
	})

	it('shows delegated group admins only permitted options and preserves inheritance and override indicators', async () => {
		currentUserState.isAdmin = false
		configState.manageable_policy_group_ids = ['legal']
		getPolicy.mockImplementation((key: string) => {
			if (key === POLICY_KEY) {
				return createIntegrationPolicyState({
					effectiveValue: true,
					sourceScope: 'global',
					editableByCurrentActor: true,
					allowedValues: [false, true],
					canSaveAsUserDefault: false,
					meta: {
						supportedScopes: ['system', 'group', 'user'],
						supportsUserPreference: false,
						canCreateDescendantRules: true,
					},
				})
			}

			return createIntegrationPolicyState({
				policyKey: key,
				effectiveValue: 'parallel',
				editableByCurrentActor: false,
				meta: { supportsUserPreference: false, canCreateDescendantRules: false },
			})
		})
		fetchSystemPolicy.mockResolvedValue({
			policyKey: POLICY_KEY,
			scope: 'global',
			value: true,
			allowChildOverride: true,
			visibleToChild: true,
			allowedValues: [false, true],
		})

		const state = createRealPolicyWorkbenchState()
		state.setViewMode('group-admin')
		expect(state.visibleSettingSummaries.map((summary) => summary.key)).toEqual([POLICY_KEY])

		state.openSetting(POLICY_KEY)
		await Promise.resolve()
		await Promise.resolve()

		const ruleCreation = useCatalogRuleCreation({ state })
		expect(ruleCreation.allowedCreateScopes.value).toEqual(['group', 'user'])
		expect(ruleCreation.createScopeOptions.value.map((option) => option.scope)).toEqual(['user', 'group'])
		expect(ruleCreation.priorityNoteScopes.value).toEqual(['Account', 'Group'])
		expect(state.inheritedSystemRule?.allowChildOverride).toBe(true)

		state.startEditor({ scope: 'group' })
		expect(state.availableTargets.map((target) => target.id)).toEqual(['legal'])
		state.updateDraftTargets(['legal'])
		state.updateDraftValue(false as never)
		state.updateDraftAllowOverride(false)
		await state.saveDraft()

		expect(saveGroupPolicy).toHaveBeenCalledWith('legal', POLICY_KEY, false, false)
		expect(state.visibleGroupRules[0]).toMatchObject({
			targetId: 'legal',
			value: false,
			allowChildOverride: false,
		})
		expect(state.summary?.activeBlockCount).toBe(1)
		expect(state.createUserOverrideDisabledReason).toBe('Blocked by the legal group rule.')
		expect(ruleCreation.createScopeOptions.value.map((option) => option.scope)).toEqual(['group'])
	})

	it('preserves locked system inheritance indicators for delegated group admins', async () => {
		currentUserState.isAdmin = false
		configState.manageable_policy_group_ids = ['board', 'legal']
		getPolicy.mockImplementation((key: string) => {
			if (key === POLICY_KEY) {
				return createIntegrationPolicyState({
					effectiveValue: false,
					sourceScope: 'global',
					editableByCurrentActor: true,
					allowedValues: [false],
					canSaveAsUserDefault: false,
					meta: {
						supportedScopes: ['system', 'group', 'user'],
						supportsUserPreference: false,
						canCreateDescendantRules: false,
					},
				})
			}

			return createIntegrationPolicyState({ policyKey: key, editableByCurrentActor: false })
		})
		fetchSystemPolicy.mockResolvedValue({
			policyKey: POLICY_KEY,
			scope: 'global',
			value: false,
			allowChildOverride: false,
			visibleToChild: true,
			allowedValues: [false],
		})

		const state = createRealPolicyWorkbenchState()
		state.setViewMode('group-admin')
		state.openSetting(POLICY_KEY)
		await Promise.resolve()
		await Promise.resolve()

		const ruleCreation = useCatalogRuleCreation({ state })
		expect(state.inheritedSystemRule?.allowChildOverride).toBe(false)
		expect(state.summary?.activeBlockCount).toBe(1)
		expect(state.createGroupOverrideDisabledReason).toBe('Blocked by the global default.')
		expect(state.createUserOverrideDisabledReason).toBe('Blocked by a locked default rule.')
		expect(ruleCreation.hasCreatableScope.value).toBe(false)
		expect(ruleCreation.createScopeOptions.value).toEqual([])
	})

	it('hides non-removable group seed rules and limits descendant delegation based on manageable group count', async () => {
		currentUserState.isAdmin = false
		configState.manageable_policy_group_ids = ['board', 'legal']
		getPolicy.mockImplementation((key: string) => {
			if (key === POLICY_KEY) {
				return createIntegrationPolicyState({
					effectiveValue: true,
					sourceScope: 'group',
					editableByCurrentActor: false,
					canSaveAsUserDefault: false,
					meta: {
						supportedScopes: ['system', 'group', 'user'],
						supportsUserPreference: false,
						canCreateDescendantRules: true,
					},
				})
			}

			return createIntegrationPolicyState({ policyKey: key, editableByCurrentActor: false })
		})
		fetchGroupPolicy.mockImplementation(async (groupId: string, key: string) => {
			if (key !== POLICY_KEY || groupId !== 'board') {
				return null
			}

			return {
				policyKey: POLICY_KEY,
				scope: 'group',
				targetId: 'board',
				value: true,
				allowChildOverride: true,
				visibleToChild: true,
				allowedValues: [false, true],
				deletableByCurrentActor: false,
			}
		})

		const multiGroupState = createRealPolicyWorkbenchState()
		multiGroupState.setViewMode('group-admin')
		multiGroupState.openSetting(POLICY_KEY)
		await Promise.resolve()
		await Promise.resolve()

		expect(multiGroupState.visibleGroupRules).toEqual([])
		expect(multiGroupState.createGroupOverrideDisabledReason).toBeNull()
		expect(multiGroupState.createUserOverrideDisabledReason).toBeNull()

		multiGroupState.startEditor({ scope: 'group' })
		multiGroupState.updateDraftTargets(['legal'])
		multiGroupState.updateDraftValue(false as never)
		await multiGroupState.saveDraft()
		expect(saveGroupPolicy).toHaveBeenCalledWith('legal', POLICY_KEY, false, true)

		configState.manageable_policy_group_ids = ['board']
		const singleGroupState = createRealPolicyWorkbenchState()
		singleGroupState.setViewMode('group-admin')
		singleGroupState.openSetting(POLICY_KEY)
		await Promise.resolve()
		await Promise.resolve()

		const singleGroupCreation = useCatalogRuleCreation({ state: singleGroupState })
		expect(singleGroupState.createGroupOverrideDisabledReason).toBe('Blocked by the global default.')
		expect(singleGroupState.createUserOverrideDisabledReason).toBeNull()
		expect(singleGroupCreation.createScopeOptions.value.map((option) => option.scope)).toEqual(['user'])
	})

	it('prevents regular users from configuring external signer integration in workbench or personal preferences', () => {
		currentUserState.isAdmin = false
		configState.can_manage_group_policies = false

		const userAssignedPolicy = createIntegrationPolicyState({
			effectiveValue: true,
			sourceScope: 'user',
			editableByCurrentActor: false,
			allowedValues: [],
			blockedBy: 'system',
			canSaveAsUserDefault: false,
			meta: {
				supportedScopes: ['system', 'group', 'user'],
				supportsUserPreference: false,
				canCreateDescendantRules: false,
			},
		})
		getPolicy.mockReturnValue(userAssignedPolicy)

		expect(canRenderPersonalPreferencePolicy(POLICY_KEY, userAssignedPolicy)).toBe(false)
		expect(canRenderWorkbenchPolicyForGroupAdmin(POLICY_KEY, userAssignedPolicy)).toBe(false)

		const state = createRealPolicyWorkbenchState()
		expect(state.visibleSettingSummaries.map((summary) => summary.key)).not.toContain(POLICY_KEY)

		state.openSetting(POLICY_KEY)
		expect(state.createGroupOverrideDisabledReason).toBe('Blocked by the global default.')
		expect(state.createUserOverrideDisabledReason).toBe('Blocked by the global default.')

		state.startEditor({ scope: 'group' })
		expect(state.editorDraft).toBeNull()

		state.startEditor({ scope: 'user' })
		expect(state.editorDraft).toBeNull()
	})
})
