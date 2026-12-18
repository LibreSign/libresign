/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import {
	MAX_LINK_VALIDITY_DAYS,
	normalizeLinkValidityDays,
	normalizeSignedCopyMailPolicyConfig,
	serializeSignedCopyMailPolicyConfig,
} from '../../../../../../views/Settings/PolicyWorkbench/settings/signed-copy-mail/model.ts'

describe('signed copy mail policy model', () => {
	it('treats missing and invalid values as disabled', () => {
		expect(normalizeSignedCopyMailPolicyConfig(null)).toEqual({ enabled: false, link_validity_days: 30 })
		expect(normalizeSignedCopyMailPolicyConfig('{not json')).toEqual({ enabled: false, link_validity_days: 30 })
	})

	it('reads the serialized backend value', () => {
		expect(normalizeSignedCopyMailPolicyConfig('{"enabled":true,"link_validity_days":7}'))
			.toEqual({ enabled: true, link_validity_days: 7 })
	})

	it('ignores the removed archive addresses', () => {
		expect(normalizeSignedCopyMailPolicyConfig('{"enabled":true,"archive_addresses":["a@example.com"]}'))
			.toEqual({ enabled: true, link_validity_days: 30 })
	})

	it('serializes to the canonical payload', () => {
		expect(serializeSignedCopyMailPolicyConfig({ enabled: true, link_validity_days: 14 }))
			.toBe('{"enabled":true,"link_validity_days":14}')
	})

	it('keeps the validity inside the supported range', () => {
		expect(normalizeLinkValidityDays(0)).toBe(1)
		expect(normalizeLinkValidityDays(4000)).toBe(MAX_LINK_VALIDITY_DAYS)
		expect(normalizeLinkValidityDays('12')).toBe(12)
		expect(normalizeLinkValidityDays('soon')).toBe(30)
	})
})
