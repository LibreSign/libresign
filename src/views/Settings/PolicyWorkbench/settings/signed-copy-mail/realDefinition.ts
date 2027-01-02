/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import type { RealPolicySettingDefinition } from '../realTypes.ts'
import SignedCopyMailRuleEditor from './SignedCopyMailRuleEditor.vue'
import {
	normalizeSignedCopyMailPolicyConfig,
	serializeSignedCopyMailPolicyConfig,
	SIGNED_COPY_MAIL_POLICY_DEFAULTS,
	SIGNED_COPY_MAIL_POLICY_KEY,
} from './model.ts'

export const signedCopyMailRealDefinition: RealPolicySettingDefinition = {
	key: SIGNED_COPY_MAIL_POLICY_KEY,
	// TRANSLATORS Policy title for mailing the fully signed document after the last signature.
	title: t('libresign', 'Email a link to the signed document'),
	// TRANSLATORS Policy description. The email contains a personal, expiring link and never the document itself.
	description: t('libresign', 'After the last signature, send chosen signers a personal link to the signed document. The link expires and the document is not attached.'),
	groupAdminBehavior: {
		allowGroupRuleCreationFromDescendantDelegation: true,
		hideNonRemovableGroupRules: (policy) => policy?.editableByCurrentActor === false && policy?.canSaveAsUserDefault === true,
	},
	editor: SignedCopyMailRuleEditor,
	supportedScopes: ['system', 'group', 'user'],
	createEmptyValue: () => serializeSignedCopyMailPolicyConfig(SIGNED_COPY_MAIL_POLICY_DEFAULTS),
	normalizeDraftValue: (value: EffectivePolicyValue) => serializeSignedCopyMailPolicyConfig(normalizeSignedCopyMailPolicyConfig(value)),
	hasSelectableDraftValue: () => true,
	normalizeAllowChildOverride: (_scope, allowChildOverride: boolean) => allowChildOverride,
	getFallbackSystemDefault: (policyValue: EffectivePolicyValue | null | undefined, sourceScope?: string | null) => {
		if (sourceScope === 'system' && policyValue !== null && policyValue !== undefined) {
			return policyValue
		}

		return serializeSignedCopyMailPolicyConfig(SIGNED_COPY_MAIL_POLICY_DEFAULTS)
	},
	summarizeValue: (value: EffectivePolicyValue) => {
		const normalized = normalizeSignedCopyMailPolicyConfig(value)
		if (!normalized.enabled) {
			// TRANSLATORS Policy summary meaning signed documents are not sent by email.
			return t('libresign', 'Disabled')
		}

		// TRANSLATORS Policy summary when a link to the signed document is sent by email. {days} is the number of days the link stays valid.
		return t('libresign', 'Enabled • link valid for {days} days', {
			days: String(normalized.link_validity_days),
		})
	},
	formatAllowOverride: (allowChildOverride: boolean) => {
		if (allowChildOverride) {
			// TRANSLATORS Policy inheritance message indicating group and account scopes may define their own signed document email rule.
			return t('libresign', 'Groups and accounts can set their own rule')
		}

		// TRANSLATORS Policy inheritance message indicating child scopes must use the signed document email rule defined here.
		return t('libresign', 'Groups and accounts must follow this value')
	},
}
