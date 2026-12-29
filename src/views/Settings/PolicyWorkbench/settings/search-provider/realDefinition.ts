/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import type { RealPolicySettingDefinition } from '../realTypes.ts'

import { t } from '@nextcloud/l10n'
import SearchProviderRuleEditor from './SearchProviderRuleEditor.vue'

function resolveSearchProvider(value: EffectivePolicyValue): boolean | null {
	if (typeof value === 'boolean') {
		return value
	}

	if (typeof value === 'number') {
		if (value === 1) {
			return true
		}

		if (value === 0) {
			return false
		}

		return null
	}

	if (typeof value === 'string') {
		const normalized = value.trim().toLowerCase()
		if (['1', 'true'].includes(normalized)) {
			return true
		}

		if (['0', 'false', ''].includes(normalized)) {
			return false
		}
	}

	return null
}

export const searchProviderRealDefinition: RealPolicySettingDefinition = {
	key: 'search_provider_enabled',
	// TRANSLATORS Policy title. Search results are the ones shown by the Nextcloud unified search, the search box in the top bar.
	title: t('libresign', 'LibreSign search results'),
	// TRANSLATORS Policy description. Unified Search is the Nextcloud search box in the top bar.
	description: t('libresign', 'Control whether LibreSign documents appear in Nextcloud Unified Search. This does not change document permissions or internal LibreSign file lists.'),
	supportedScopes: ['system', 'group', 'user'],
	groupAdminBehavior: {
		allowGroupRuleCreationFromDescendantDelegation: true,
		hideNonRemovableGroupRules: (policy) => policy?.editableByCurrentActor === false && policy?.meta?.canCreateDescendantRules === true,
	},
	editor: SearchProviderRuleEditor,
	createEmptyValue: () => true,
	normalizeDraftValue: (value: EffectivePolicyValue) => {
		const resolved = resolveSearchProvider(value)
		return resolved ?? true
	},
	hasSelectableDraftValue: (value: EffectivePolicyValue) => resolveSearchProvider(value) !== null,
	normalizeAllowChildOverride: (_scope, allowChildOverride: boolean) => allowChildOverride,
	getFallbackSystemDefault: (policyValue: EffectivePolicyValue | null | undefined, sourceScope?: string | null) => {
		if (sourceScope === 'system' && policyValue !== null && policyValue !== undefined) {
			return policyValue
		}

		return true
	},
	summarizeValue: (value: EffectivePolicyValue) => {
		const resolved = resolveSearchProvider(value)
		if (resolved === true) {
			// TRANSLATORS Policy value meaning LibreSign documents appear in the search results.
			return t('libresign', 'Enabled')
		}

		if (resolved === false) {
			// TRANSLATORS Policy value meaning LibreSign documents do not appear in the search results.
			return t('libresign', 'Disabled')
		}

		// TRANSLATORS Fallback policy summary shown when no explicit search results rule is set.
		return t('libresign', 'Not configured')
	},
	formatAllowOverride: (allowChildOverride: boolean) => {
		if (allowChildOverride) {
			// TRANSLATORS Policy inheritance message indicating group and account scopes may choose their own search results setting.
			return t('libresign', 'Groups and accounts can set their own rule')
		}

		// TRANSLATORS Policy inheritance message indicating child scopes must keep the search results setting defined here.
		return t('libresign', 'Groups and accounts must follow this value')
	},
}
