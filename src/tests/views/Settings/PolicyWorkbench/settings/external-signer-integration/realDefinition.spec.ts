/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
	getLanguage: () => 'en',
	isRTL: () => false,
}))

import { externalSignerIntegrationRealDefinition } from '../../../../../../views/Settings/PolicyWorkbench/settings/external-signer-integration/realDefinition.ts'

describe('externalSignerIntegrationRealDefinition', () => {
	it('describes key, scopes, and security implications accurately', () => {
		expect(externalSignerIntegrationRealDefinition.key).toBe('external_signer_integration')
		expect(externalSignerIntegrationRealDefinition.title).toBe('External signer integration')
		expect(externalSignerIntegrationRealDefinition.supportedScopes).toEqual(['system', 'group', 'user'])
		expect(externalSignerIntegrationRealDefinition.description).toContain('authorized accounts may obtain signing invitations for eligible external signers in their own signature requests')
		expect(externalSignerIntegrationRealDefinition.description).toContain('Revoking authorization does not invalidate previously disclosed signing invitations.')
	})

	it('defaults to false and normalizes draft and summary values', () => {
		expect(externalSignerIntegrationRealDefinition.createEmptyValue()).toBe(false)
		expect(externalSignerIntegrationRealDefinition.getFallbackSystemDefault(true, 'system')).toBe(true)
		expect(externalSignerIntegrationRealDefinition.getFallbackSystemDefault('1', 'system')).toBe(true)
		expect(externalSignerIntegrationRealDefinition.getFallbackSystemDefault(true, 'global')).toBe(false)
		expect(externalSignerIntegrationRealDefinition.getFallbackSystemDefault(null, null)).toBe(false)

		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue(true)).toBe(true)
		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue('1')).toBe(true)
		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue('true')).toBe(true)
		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue(false)).toBe(false)
		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue('0')).toBe(false)
		expect(externalSignerIntegrationRealDefinition.normalizeDraftValue('invalid')).toBe(false)

		expect(externalSignerIntegrationRealDefinition.hasSelectableDraftValue(true)).toBe(true)
		expect(externalSignerIntegrationRealDefinition.hasSelectableDraftValue('false')).toBe(true)
		expect(externalSignerIntegrationRealDefinition.hasSelectableDraftValue('invalid')).toBe(false)

		expect(externalSignerIntegrationRealDefinition.summarizeValue(true)).toBe('Allowed')
		expect(externalSignerIntegrationRealDefinition.summarizeValue('0')).toBe('Denied')
		expect(externalSignerIntegrationRealDefinition.summarizeValue('invalid')).toBe('Not configured')
	})

	it('preserves child override selection and formats inheritance copy', () => {
		expect(externalSignerIntegrationRealDefinition.normalizeAllowChildOverride('system', true)).toBe(true)
		expect(externalSignerIntegrationRealDefinition.normalizeAllowChildOverride('system', false)).toBe(false)
		expect(externalSignerIntegrationRealDefinition.normalizeAllowChildOverride('group', true, {
			scope: 'group',
			editorMode: 'create',
			viewMode: 'group-admin',
		})).toBe(true)
		expect(externalSignerIntegrationRealDefinition.normalizeAllowChildOverride('group', false, {
			scope: 'group',
			editorMode: 'create',
			viewMode: 'group-admin',
		})).toBe(false)
		expect(externalSignerIntegrationRealDefinition.normalizeAllowChildOverride('user', false)).toBe(false)

		expect(externalSignerIntegrationRealDefinition.formatAllowOverride(true)).toBe('Groups and accounts can set their own rule')
		expect(externalSignerIntegrationRealDefinition.formatAllowOverride(false)).toBe('Groups and accounts must follow this value')
	})

	it('allows delegated group admins to create descendant rules and hides non-removable seed rules', () => {
		expect(externalSignerIntegrationRealDefinition.groupAdminBehavior?.allowGroupRuleCreationFromDescendantDelegation).toBe(true)
		expect(externalSignerIntegrationRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor: false,
			canSaveAsUserDefault: false,
			meta: { canCreateDescendantRules: true },
		} as never)).toBe(true)
		expect(externalSignerIntegrationRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor: false,
			canSaveAsUserDefault: true,
		} as never)).toBe(true)
		expect(externalSignerIntegrationRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor: true,
			canSaveAsUserDefault: false,
			meta: { canCreateDescendantRules: true },
		} as never)).toBe(false)
		expect(externalSignerIntegrationRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor: false,
			canSaveAsUserDefault: false,
			meta: { canCreateDescendantRules: false },
		} as never)).toBe(false)
	})
})
