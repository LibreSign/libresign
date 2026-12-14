/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import type { RealPolicySettingDefinition } from '../realTypes.ts'
import ExternalSignerIntegrationRuleEditor from './ExternalSignerIntegrationRuleEditor.vue'
import { resolveExternalSignerIntegration } from './model.ts'

export const externalSignerIntegrationRealDefinition: RealPolicySettingDefinition = {
	key: 'external_signer_integration',
	// TRANSLATORS Policy title for controlling whether authorized accounts may obtain external signer signing invitations via integrations.
	title: t('libresign', 'External signer integration'),
	// TRANSLATORS Policy description explaining integration authorization scope and that revoking authorization does not invalidate previously disclosed signing invitations.
	description: t('libresign', 'Control whether authorized accounts may obtain signing invitations for eligible external signers in their own signature requests. Revoking authorization does not invalidate previously disclosed signing invitations.'),
	supportedScopes: ['system', 'group', 'user'],
	groupAdminBehavior: {
		allowGroupRuleCreationFromDescendantDelegation: true,
		hideNonRemovableGroupRules: (policy) => policy?.editableByCurrentActor === false && (policy?.canSaveAsUserDefault === true || policy?.meta?.canCreateDescendantRules === true),
	},
	editor: ExternalSignerIntegrationRuleEditor,
	createEmptyValue: () => false,
	normalizeDraftValue: (value: EffectivePolicyValue) => {
		const resolved = resolveExternalSignerIntegration(value)
		return resolved ?? false
	},
	hasSelectableDraftValue: (value: EffectivePolicyValue) => resolveExternalSignerIntegration(value) !== null,
	normalizeAllowChildOverride: (_scope, allowChildOverride: boolean) => allowChildOverride,
	getFallbackSystemDefault: (policyValue: EffectivePolicyValue | null | undefined, sourceScope?: string | null) => {
		if (sourceScope === 'system' && policyValue !== null && policyValue !== undefined) {
			return resolveExternalSignerIntegration(policyValue) ?? false
		}

		return false
	},
	summarizeValue: (value: EffectivePolicyValue) => {
		const resolved = resolveExternalSignerIntegration(value)
		if (resolved === true) {
			// TRANSLATORS Policy value meaning authorized accounts may obtain signing invitations for eligible external signers.
			return t('libresign', 'Allowed')
		}

		if (resolved === false) {
			// TRANSLATORS Policy value meaning accounts cannot obtain signing invitations for external signers.
			return t('libresign', 'Denied')
		}

		// TRANSLATORS Fallback policy summary shown when no explicit external signer integration rule is set.
		return t('libresign', 'Not configured')
	},
	formatAllowOverride: (allowChildOverride: boolean) => {
		if (allowChildOverride) {
			// TRANSLATORS Policy inheritance message indicating group and account scopes may define their own external signer integration rule.
			return t('libresign', 'Groups and accounts can set their own rule')
		}

		// TRANSLATORS Policy inheritance message indicating child scopes must use the external signer integration value defined here.
		return t('libresign', 'Groups and accounts must follow this value')
	},
}
