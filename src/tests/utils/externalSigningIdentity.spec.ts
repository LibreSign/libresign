/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { externalVerificationMethod, isSupportedExternalIdentity } from '../../utils/externalSigningIdentity.ts'

describe('external signing identity choices', () => {
	it.each([
		['email', 'emailToken'],
		['sms', 'smsToken'],
		['whatsapp', 'whatsappToken'],
		['whatsappbusiness', 'whatsappToken'],
		['signal', 'signalToken'],
		['telegram', 'telegramToken'],
		['xmpp', 'xmppToken'],
	])('uses the same %s verification method for eligibility and selection', (method, token) => {
		expect(isSupportedExternalIdentity({ method, value: 'bound-value' }, '')).toBe(true)
		expect(externalVerificationMethod(method)).toBe(token)
	})

	it.each(['unknown', 'constructor', 'toString', '__proto__'])('rejects unsupported method %s', method => {
		expect(isSupportedExternalIdentity({ method, value: 'bound-value' }, '')).toBe(false)
		expect(externalVerificationMethod(method)).toBe('')
	})

	it('requires the actual authenticated account for account identity', () => {
		expect(isSupportedExternalIdentity({ method: 'account', value: 'alice' }, 'alice')).toBe(true)
		expect(isSupportedExternalIdentity({ method: 'account', value: 'alice' }, 'bob')).toBe(false)
		expect(isSupportedExternalIdentity({ method: 'account', value: '' }, '')).toBe(false)
	})
})
