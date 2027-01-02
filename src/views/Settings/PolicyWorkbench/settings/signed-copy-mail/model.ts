/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EffectivePolicyValue } from '../../../../../types/index.ts'

export const SIGNED_COPY_MAIL_POLICY_KEY = 'signed_copy_mail'

/** Same limits as the backend normalizer. */
export const DEFAULT_LINK_VALIDITY_DAYS = 30
export const MIN_LINK_VALIDITY_DAYS = 1
export const MAX_LINK_VALIDITY_DAYS = 365

export type SignedCopyMailPolicyConfig = {
	enabled: boolean
	link_validity_days: number
}

export const SIGNED_COPY_MAIL_POLICY_DEFAULTS: SignedCopyMailPolicyConfig = {
	enabled: false,
	link_validity_days: DEFAULT_LINK_VALIDITY_DAYS,
}

/**
 * Normalizes a raw effective policy value to the canonical payload.
 *
 * @param value Raw effective policy value from API/runtime.
 */
export function normalizeSignedCopyMailPolicyConfig(value: EffectivePolicyValue): SignedCopyMailPolicyConfig {
	const normalized = coerceObject(value)

	return {
		enabled: normalized.enabled === true || normalized.enabled === 'true' || normalized.enabled === 1,
		link_validity_days: normalizeLinkValidityDays(normalized.link_validity_days),
	}
}

/**
 * Serializes the policy config to the canonical JSON string payload.
 *
 * @param config Policy value to serialize.
 */
export function serializeSignedCopyMailPolicyConfig(config: SignedCopyMailPolicyConfig): string {
	return JSON.stringify(normalizeSignedCopyMailPolicyConfig(config as unknown as EffectivePolicyValue))
}

/**
 * Keeps the link validity inside the supported range.
 *
 * @param value Raw number of days.
 */
export function normalizeLinkValidityDays(value: unknown): number {
	const days = typeof value === 'number' ? value : Number.parseInt(String(value ?? ''), 10)
	if (!Number.isInteger(days)) {
		return DEFAULT_LINK_VALIDITY_DAYS
	}
	return Math.max(MIN_LINK_VALIDITY_DAYS, Math.min(MAX_LINK_VALIDITY_DAYS, days))
}

/**
 * Coerces an effective policy value to an object payload.
 *
 * @param value Raw effective policy value.
 */
function coerceObject(value: EffectivePolicyValue): Record<string, unknown> {
	if (typeof value === 'string') {
		try {
			const parsed = JSON.parse(value.trim())
			if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
				return parsed as Record<string, unknown>
			}
		} catch {
			return {}
		}
		return {}
	}

	if (value && typeof value === 'object' && !Array.isArray(value)) {
		return value as Record<string, unknown>
	}

	return {}
}
