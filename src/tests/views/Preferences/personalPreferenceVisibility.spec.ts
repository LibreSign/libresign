/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EffectivePolicyState } from '../../../types/index.ts'

import { describe, expect, it } from 'vitest'
import { canRenderPersonalPreferencePolicy } from '../../../views/Preferences/personalPreferenceVisibility.ts'

function createAdminAssignedUserPolicy(policyKey: string, effectiveValue: EffectivePolicyState['effectiveValue']): EffectivePolicyState {
	return {
		policyKey,
		effectiveValue,
		inheritedValue: null,
		sourceScope: 'user',
		visible: true,
		editableByCurrentActor: false,
		allowedValues: [],
		blockedBy: 'system',
		canSaveAsUserDefault: false,
		canUseAsRequestOverride: false,
		preferenceWasCleared: false,
		groupCount: 0,
		userCount: 0,
		everyoneCount: 0,
		meta: {
			supportsUserPreference: false,
		},
	}
}

describe('personalPreferenceVisibility', () => {
	it('does not render tsa_settings when an administrator assigns it at user scope', () => {
		const policy = createAdminAssignedUserPolicy(
			'tsa_settings',
			'{"url":"https://freetsa.org/tsr","policy_oid":"","auth_type":"none","username":""}',
		)

		expect(canRenderPersonalPreferencePolicy('tsa_settings', policy)).toBe(false)
	})

	it('does not render crl_external_validation_enabled when an administrator assigns it at user scope', () => {
		const policy = createAdminAssignedUserPolicy('crl_external_validation_enabled', true)

		expect(canRenderPersonalPreferencePolicy('crl_external_validation_enabled', policy)).toBe(false)
	})

	it('does not render expiration-rules preferences when an administrator assigns them at user scope', () => {
		const maximumValidityPolicy = createAdminAssignedUserPolicy('maximum_validity', 86400)
		const renewalIntervalPolicy = createAdminAssignedUserPolicy('renewal_interval', 3600)
		const expiryInDaysPolicy = createAdminAssignedUserPolicy('expiry_in_days', 365)

		expect(canRenderPersonalPreferencePolicy('maximum_validity', maximumValidityPolicy)).toBe(false)
		expect(canRenderPersonalPreferencePolicy('renewal_interval', renewalIntervalPolicy)).toBe(false)
		expect(canRenderPersonalPreferencePolicy('expiry_in_days', expiryInDaysPolicy)).toBe(false)
	})

	describe('when personal preference support is not explicitly declared', () => {
		function createSavablePolicy(meta: EffectivePolicyState['meta']): EffectivePolicyState {
			return {
				...createAdminAssignedUserPolicy('signature_flow', 'parallel'),
				sourceScope: 'system',
				blockedBy: null,
				canSaveAsUserDefault: true,
				meta,
			}
		}

		it.each([
			['meta is missing', undefined],
			['supportsUserPreference is missing', {}],
			['supportsUserPreference is not a boolean', { supportsUserPreference: 'true' as unknown as boolean }],
		])('does not render the preference when %s', (_label, meta) => {
			expect(canRenderPersonalPreferencePolicy('signature_flow', createSavablePolicy(meta))).toBe(false)
		})

		it('renders the preference when the backend explicitly supports it', () => {
			expect(canRenderPersonalPreferencePolicy('signature_flow', createSavablePolicy({ supportsUserPreference: true }))).toBe(true)
		})
	})
})
