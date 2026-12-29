/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
	getLanguage: () => 'en',
	isRTL: () => false,
}))

import { searchProviderRealDefinition } from '../../../../../../views/Settings/PolicyWorkbench/settings/search-provider/realDefinition.ts'

describe('searchProviderRealDefinition', () => {
	it('can be set for the instance, groups and accounts', () => {
		expect(searchProviderRealDefinition.supportedScopes).toEqual(['system', 'group', 'user'])
	})

	it('starts enabled, like the backend default', () => {
		expect(searchProviderRealDefinition.createEmptyValue()).toBe(true)
		expect(searchProviderRealDefinition.getFallbackSystemDefault?.(null, null)).toBe(true)
	})

	it.each([
		[true, true, 'Enabled'],
		['1', true, 'Enabled'],
		[1, true, 'Enabled'],
		[false, false, 'Disabled'],
		['0', false, 'Disabled'],
		[0, false, 'Disabled'],
	])('reads the stored value %j as %s', (stored, normalized, summary) => {
		expect(searchProviderRealDefinition.normalizeDraftValue(stored)).toBe(normalized)
		expect(searchProviderRealDefinition.summarizeValue(stored)).toBe(summary)
	})

	it('keeps a disabled system rule as the fallback', () => {
		expect(searchProviderRealDefinition.getFallbackSystemDefault?.(false, 'system')).toBe(false)
	})

	it.each([
		['the group admin cannot edit but may create rules below', false, true, true],
		['the group admin can edit', true, true, false],
		['the group admin cannot create rules', false, false, false],
	])('hides non-removable group rules when %s', (_case, editableByCurrentActor, canCreateDescendantRules, hidden) => {
		expect(searchProviderRealDefinition.groupAdminBehavior?.hideNonRemovableGroupRules?.({
			editableByCurrentActor,
			canSaveAsUserDefault: false,
			meta: { canCreateDescendantRules },
		} as never)).toBe(hidden)
	})
})
