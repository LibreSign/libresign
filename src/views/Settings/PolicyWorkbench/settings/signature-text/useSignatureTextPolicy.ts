/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ComputedRef } from 'vue'
import type { SignatureTextPolicyConfig } from './model.ts'

import { computed } from 'vue'
import { usePoliciesStore } from '../../../../../store/policies.ts'
import {
	getDefaultSignatureTextPolicyConfig,
	normalizeSignatureTextPolicyConfig,
} from './model.ts'

const SIGNATURE_TEXT_DEFAULTS = getDefaultSignatureTextPolicyConfig()

type SignatureTextValues = SignatureTextPolicyConfig

export type SignatureTextUiDefaults = SignatureTextPolicyConfig

export function getSignatureTextUiDefaults(): SignatureTextUiDefaults {
	return {
		...SIGNATURE_TEXT_DEFAULTS,
		renderMode: 'default',
	}
}

export function useSignatureTextPolicy(): { values: ComputedRef<SignatureTextValues> } {
	const policiesStore = usePoliciesStore()

	const values = computed<SignatureTextValues>(() => {
		const signatureTextPolicy = policiesStore.policies.signature_stamp

		return signatureTextPolicy?.effectiveValue
			? normalizeSignatureTextPolicyConfig(signatureTextPolicy.effectiveValue)
			: getSignatureTextUiDefaults()
	})

	return { values }
}
