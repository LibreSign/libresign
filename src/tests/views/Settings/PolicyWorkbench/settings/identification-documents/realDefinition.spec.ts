/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
	getLanguage: () => 'en',
	isRTL: () => false,
}))

import { identificationDocumentsRealDefinition } from '../../../../../../views/Settings/PolicyWorkbench/settings/identification-documents/realDefinition.ts'

describe('identificationDocumentsRealDefinition', () => {
	it('supports instance, group, and account rule scopes', () => {
		expect(identificationDocumentsRealDefinition.supportedScopes).toEqual(['system', 'group', 'user'])
	})

	it('allows delegated group admins to create descendant rules', () => {
		expect(identificationDocumentsRealDefinition.groupAdminBehavior?.allowGroupRuleCreationFromDescendantDelegation).toBe(true)
	})

	it('hides non-removable delegated group seed rules', () => {
		expect(identificationDocumentsRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor: false,
			canSaveAsUserDefault: true,
		} as never)).toBe(true)
	})

	it('normalizes malformed approver lists back to valid ids with admin fallback', () => {
		expect(identificationDocumentsRealDefinition.normalizeDraftValue({
			enabled: true,
			approvers: [],
		} as never)).toEqual({
			enabled: true,
			approvers: ['admin'],
		})

		expect(identificationDocumentsRealDefinition.normalizeDraftValue({
			enabled: true,
			approvers: ['finance', '', 'legal'],
		} as never)).toEqual({
			enabled: true,
			approvers: ['finance', 'legal'],
		})
	})
})
