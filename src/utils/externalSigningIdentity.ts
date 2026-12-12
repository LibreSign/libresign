/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const verificationMethods = new Map([
	['email', 'emailToken'],
	['sms', 'smsToken'],
	['whatsapp', 'whatsappToken'],
	['whatsappbusiness', 'whatsappToken'],
	['signal', 'signalToken'],
	['telegram', 'telegramToken'],
	['xmpp', 'xmppToken'],
])

export function externalVerificationMethod(method: string): string {
	return verificationMethods.get(method) ?? ''
}

export function isSupportedExternalIdentity(identity: { method: string, value: string }, accountUid: string): boolean {
	return identity.method === 'account'
		? Boolean(accountUid) && identity.value === accountUid
		: verificationMethods.has(identity.method)
}
