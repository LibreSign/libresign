/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EffectivePolicyState } from '../types/index.ts'
import {
	normalizeSignatureRejectionCommentMode,
	normalizeSignatureRejectionEnabled,
} from '../views/Settings/PolicyWorkbench/settings/signature-rejection/model.ts'
import type { SignatureRejectionCommentMode } from '../views/Settings/PolicyWorkbench/settings/signature-rejection/model.ts'

type PolicySnapshotBooleanEntry = {
	effectiveValue?: unknown
	sourceScope?: string
}

type PolicySnapshotCommentModeEntry = {
	effectiveValue?: unknown
	sourceScope?: string
}

type DocumentPolicySnapshot = {
	rejection_enabled?: PolicySnapshotBooleanEntry
	rejection_comment_mode?: PolicySnapshotCommentModeEntry
}

export type DocumentWithRejectionMetadata = {
	metadata?: {
		policy_snapshot?: DocumentPolicySnapshot
	} | Record<string, unknown> | null
	effective_policies?: {
		policies?: DocumentPolicySnapshot | Record<string, unknown>
	} | null
	files?: Array<{
		metadata?: {
			policy_snapshot?: DocumentPolicySnapshot
		} | Record<string, unknown> | null
	}>
}

export type ResolvedDocumentRejectionPolicy = {
	hasStoredEnabled: boolean
	enabled: boolean
	commentMode: SignatureRejectionCommentMode
}

function readPolicySnapshot(metadata: unknown): DocumentPolicySnapshot | null {
	if (!metadata || typeof metadata !== 'object' || Array.isArray(metadata)) {
		return null
	}

	const snapshot = (metadata as Record<string, unknown>).policy_snapshot
	if (!snapshot || typeof snapshot !== 'object' || Array.isArray(snapshot)) {
		return null
	}

	return snapshot as DocumentPolicySnapshot
}

function readEffectivePoliciesSnapshot(effectivePolicies: unknown): DocumentPolicySnapshot | null {
	if (!effectivePolicies || typeof effectivePolicies !== 'object' || Array.isArray(effectivePolicies)) {
		return null
	}

	const policies = (effectivePolicies as Record<string, unknown>).policies
	if (!policies || typeof policies !== 'object' || Array.isArray(policies)) {
		return null
	}

	return policies as DocumentPolicySnapshot
}

function findDocumentPolicySnapshot(document: DocumentWithRejectionMetadata | null | undefined): DocumentPolicySnapshot | null {
	if (!document || typeof document !== 'object') {
		return null
	}

	const topLevelSnapshot = readPolicySnapshot(document.metadata)
	if (topLevelSnapshot && (topLevelSnapshot.rejection_enabled !== undefined || topLevelSnapshot.rejection_comment_mode !== undefined)) {
		return topLevelSnapshot
	}

	const projectedSnapshot = readEffectivePoliciesSnapshot(document.effective_policies)
	if (projectedSnapshot && (projectedSnapshot.rejection_enabled !== undefined || projectedSnapshot.rejection_comment_mode !== undefined)) {
		return projectedSnapshot
	}

	if (Array.isArray(document.files)) {
		for (const childFile of document.files) {
			const childSnapshot = readPolicySnapshot(childFile?.metadata)
			if (childSnapshot && (childSnapshot.rejection_enabled !== undefined || childSnapshot.rejection_comment_mode !== undefined)) {
				return childSnapshot
			}
		}
	}

	return topLevelSnapshot ?? projectedSnapshot
}

/**
 * Extract the effective signature-rejection rules frozen in the document metadata snapshot.
 *
 * For envelopes, child documents may carry the snapshot when the envelope root does not.
 *
 * @param document Signing document or editable request draft
 * @return Resolved snapshot state for rejection availability and comment requirements
 */
export function extractDocumentRejectionPolicySnapshot(document: DocumentWithRejectionMetadata | null | undefined): ResolvedDocumentRejectionPolicy {
	const snapshot = findDocumentPolicySnapshot(document)
	const enabledEntry = snapshot?.rejection_enabled
	const hasStoredEnabled = enabledEntry !== undefined && enabledEntry !== null && enabledEntry.effectiveValue !== undefined

	return {
		hasStoredEnabled,
		enabled: hasStoredEnabled ? normalizeSignatureRejectionEnabled(enabledEntry.effectiveValue) : false,
		commentMode: normalizeSignatureRejectionCommentMode(snapshot?.rejection_comment_mode?.effectiveValue),
	}
}

/**
 * Determine whether the administrative `rejection_enabled` policy permits
 * the requester to choose signature rejection for a request.
 *
 * Fails closed when policy data is missing.
 *
 * @param policy Effective `rejection_enabled` policy state for the requester
 * @return True when the requester may enable or disable rejection on a request
 */
export function canRequesterConfigureSignatureRejection(policy: EffectivePolicyState | null | undefined): boolean {
	if (!policy || policy.canUseAsRequestOverride !== true) {
		return false
	}

	if (!normalizeSignatureRejectionEnabled(policy.effectiveValue)) {
		return false
	}

	if (Array.isArray(policy.allowedValues) && policy.allowedValues.length > 0 && !policy.allowedValues.includes(true)) {
		return false
	}

	return true
}

/**
 * Resolve the initial requester toggle state from a document or draft.
 *
 * Existing drafts preserve their stored backend snapshot value; new requests
 * without a stored choice default to disabled (`false`).
 *
 * @param document Current request document or draft
 * @return Boolean value for the requester rejection toggle
 */
export function resolveInitialRequestSignatureRejectionChoice(document: DocumentWithRejectionMetadata | null | undefined): boolean {
	const snapshot = extractDocumentRejectionPolicySnapshot(document)
	return snapshot.hasStoredEnabled ? snapshot.enabled : false
}

/**
 * Resolve the `policy.overrides.rejection_enabled` payload value to send on save.
 *
 * Frozen requests never attempt to alter the stored rejection configuration.
 *
 * @param canChooseAtRequestLevel Whether the administrative policy allows request overrides
 * @param selectedEnabled Current toggle state chosen for the request
 * @param isFrozen Whether the request policy snapshot is already frozen
 * @return Boolean override to send, or null when no override should be sent
 */
export function resolveSignatureRejectionPayloadForRequest(
	canChooseAtRequestLevel: boolean,
	selectedEnabled: boolean,
	isFrozen = false,
): boolean | null {
	if (isFrozen || !canChooseAtRequestLevel) {
		return null
	}

	return Boolean(selectedEnabled)
}

/**
 * Determine whether the signer UI should present the Reject action.
 *
 * Uses only the document's stored policy snapshot (never the live admin policy)
 * and hides rejection on identification-document approval routes.
 *
 * @param document Current signing document
 * @param ableToSign Whether the current signer can act on the document
 * @param isApprovalRoute Whether the current view is an ID-document approval route
 * @return True when the Reject action should be shown
 */
export function canSignerRejectDocument(
	document: DocumentWithRejectionMetadata | null | undefined,
	ableToSign: boolean,
	isApprovalRoute = false,
): boolean {
	if (isApprovalRoute || !ableToSign) {
		return false
	}

	return extractDocumentRejectionPolicySnapshot(document).enabled
}

/**
 * Check whether the signer's rejection comment satisfies the UX requirement
 * for the document's comment mode. The backend remains authoritative.
 *
 * @param comment Comment text entered by the signer
 * @param commentMode Frozen `rejection_comment_mode` value for the document
 * @return True when submission can proceed
 */
export function validateRejectionComment(
	comment: string,
	commentMode: SignatureRejectionCommentMode,
): boolean {
	if (commentMode === 'required') {
		return comment.trim().length > 0
	}

	return true
}

/**
 * Build the request payload for the reject API according to the document's comment mode.
 *
 * @param comment Raw comment text from the dialog
 * @param privateComment Whether the signer marked the comment as private
 * @param commentMode Frozen `rejection_comment_mode` value for the document
 * @return Serialized JSON body for the reject endpoint
 */
export function buildSignatureRejectionPayload(
	comment: string,
	privateComment: boolean,
	commentMode: SignatureRejectionCommentMode,
): { comment: string, privateComment: boolean } {
	if (commentMode === 'disabled') {
		return {
			comment: '',
			privateComment: false,
		}
	}

	return {
		comment: comment.trim(),
		privateComment: Boolean(privateComment),
	}
}
