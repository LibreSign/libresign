/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import type { RealPolicySettingDefinition } from '../realTypes.ts'
import TsaRuleEditor from './TsaRuleEditor.vue'
import { DEFAULT_TSA_SETTINGS, normalizeTsaSettings, serializeTsaSettings } from './model.ts'

export const tsaRealDefinition: RealPolicySettingDefinition = {
	key: 'tsa_settings',
	// TRANSLATORS Policy title for configuring trusted timestamps applied to digital signatures.
	title: t('libresign', 'Timestamp Authority'),
	// TRANSLATORS Short technical context label. TSA means Time-Stamp Authority.
	context: t('libresign', 'TSA'),
	// TRANSLATORS Policy description for trusted timestamp evidence used during digital signing and long-term validation.
	description: t('libresign', 'Configure trusted timestamp evidence (TSA) applied when digitally signing documents.'),
	supportedScopes: ['system'],
	groupAdminBehavior: {
		canRenderPolicy: () => false,
	},
	editor: TsaRuleEditor,
	createEmptyValue: () => serializeTsaSettings(DEFAULT_TSA_SETTINGS),
	normalizeDraftValue: (value: EffectivePolicyValue) => serializeTsaSettings(value),
	hasSelectableDraftValue: () => true,
	normalizeAllowChildOverride: () => false,
	getFallbackSystemDefault: (policyValue: EffectivePolicyValue | null | undefined, sourceScope?: string | null) => {
		if (sourceScope === 'system' && policyValue !== null && policyValue !== undefined) {
			return policyValue
		}

		return serializeTsaSettings(DEFAULT_TSA_SETTINGS)
	},
	summarizeValue: (value: EffectivePolicyValue) => {
		const config = normalizeTsaSettings(value)
		if (!config.url) {
			// TRANSLATORS Policy summary meaning timestamp server usage is turned off.
			return t('libresign', 'Disabled')
		}

		if (config.auth_type === 'basic') {
			// TRANSLATORS Policy summary meaning TSA is enabled and uses HTTP Basic authentication.
			return t('libresign', 'Enabled • basic authentication')
		}

		// TRANSLATORS Policy summary meaning TSA is enabled without authentication details in this summary.
		return t('libresign', 'Enabled')
	},
	formatAllowOverride: () => {
		// TRANSLATORS Policy inheritance message indicating group and user scopes cannot override this TSA setting.
		return t('libresign', 'Lower-level customization is disabled for this setting')
	},
}
