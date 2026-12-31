/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { operations } from '../types/openapi/openapi.ts'
import type { SubmitSignaturePayload } from './signSubmit.ts'

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

type OcsData<T> = { ocs: { data: T } }
type AvailabilityResponse = operations['external_signing_workflow-availability']['responses'][200]['content']['application/json']['ocs']['data']
type StartResponse = operations['external_signing_workflow-start']['responses'][200]['content']['application/json']['ocs']['data']
type SessionResponse = operations['external_signing_workflow-status']['responses'][200]['content']['application/json']['ocs']['data']
type ContinueResponse = operations['external_signing_workflow-continue']['responses'][200]['content']['application/json']['ocs']['data']

type Session = NonNullable<SessionResponse['session']>

export type ExternalSigningIdentity = {
	uuid: string
	method: string
	identifyValue: string
	token: string
}

export type ExternalSigningAvailability = AvailabilityResponse
export type ExternalSigningSession = Session
export type ExternalSigningContinue = ContinueResponse
export type ExternalSigningCredential = AvailabilityResponse['credentials'][number]
export type ExternalSigningIntegration = AvailabilityResponse['integrations'][number]

export type ExternalSigningElements = NonNullable<SubmitSignaturePayload['elements']>

type Action = 'availability' | 'sessions' | 'continue' | 'status'

function urlFor(uuid: string, action: Action): string {
	if (!uuid || uuid.length > 64) {
		throw new Error('Invalid external signing request')
	}
	return generateOcsUrl(`/apps/libresign/api/v1/signing/external/{uuid}/${action}`, { uuid })
}

async function post<T>(identity: ExternalSigningIdentity, action: Action, extra: Record<string, string | ExternalSigningElements> = {}): Promise<T> {
	const { uuid, ...authorization } = identity
	const response = await axios.post<OcsData<T>>(urlFor(uuid, action), {
		...authorization,
		...extra,
	}, { headers: { 'OCS-APIRequest': 'true' }, timeout: 120_000 })
	return response.data.ocs.data
}

export function discoverExternalSigning(identity: ExternalSigningIdentity, integrationId?: string): Promise<ExternalSigningAvailability> {
	return post(identity, 'availability', integrationId ? { integrationId } : {})
}

export async function startExternalSigning(
	identity: ExternalSigningIdentity,
	integrationId: string,
	credentialId: string,
	attemptId: string,
	elements: ExternalSigningElements = [],
	placement = '',
): Promise<ExternalSigningSession> {
	const result = await post<StartResponse>(identity, 'sessions', { integrationId, credentialId, attemptId, ...(placement ? { placement } : {}), ...(elements.length > 0 ? { elements } : {}) })
	if (!result.session) {
		throw new Error('Signing session was not created')
	}
	return result.session
}

export function continueExternalSigning(identity: ExternalSigningIdentity, sessionId: string): Promise<ExternalSigningContinue> {
	return post(identity, 'continue', { sessionId })
}

export async function statusExternalSigning(identity: ExternalSigningIdentity, reference?: { sessionId: string } | { attemptId: string }): Promise<ExternalSigningSession | null> {
	const result = await post<SessionResponse>(identity, 'status', reference)
	return result.session
}

export function mayContinueExternalSigning(status: string): boolean {
	return ['preparing', 'ready_to_sign', 'signature_received', 'completing'].includes(status)
}

export function externalSigningRequiresReconciliation(status: string): boolean {
	return ['signing_pending', 'uncertain', 'authorization_pending'].includes(status)
}
