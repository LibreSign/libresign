/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import {
	buildSignatureRejectionPayload,
	canRequesterConfigureSignatureRejection,
	canSignerRejectDocument,
	extractDocumentRejectionPolicySnapshot,
	resolveInitialRequestSignatureRejectionChoice,
	resolveSignatureRejectionPayloadForRequest,
	validateRejectionComment,
} from '../../helpers/signatureRejection.ts'
import type { EffectivePolicyState } from '../../types/index.ts'

const createPolicy = (overrides: Partial<EffectivePolicyState> = {}): EffectivePolicyState => ({
	policyKey: 'rejection_enabled',
	effectiveValue: true,
	sourceScope: 'system',
	visible: true,
	editableByCurrentActor: false,
	allowedValues: [false, true],
	canSaveAsUserDefault: false,
	canUseAsRequestOverride: true,
	preferenceWasCleared: false,
	blockedBy: null,
	groupCount: 0,
	userCount: 0,
	everyoneCount: 0,
	...overrides,
})

describe('signatureRejection helpers', () => {
	describe('extractDocumentRejectionPolicySnapshot', () => {
		it('returns disabled defaults when snapshot metadata is missing', () => {
			expect(extractDocumentRejectionPolicySnapshot(null)).toEqual({
				hasStoredEnabled: false,
				enabled: false,
				commentMode: 'disabled',
			})
		})

		it('reads rejection_enabled and rejection_comment_mode from document metadata snapshot', () => {
			expect(extractDocumentRejectionPolicySnapshot({
				metadata: {
					policy_snapshot: {
						rejection_enabled: { effectiveValue: true, sourceScope: 'request' },
						rejection_comment_mode: { effectiveValue: 'required', sourceScope: 'system' },
					},
				},
			})).toEqual({
				hasStoredEnabled: true,
				enabled: true,
				commentMode: 'required',
			})
		})

		it('falls back to envelope child file policy snapshot when envelope root has none', () => {
			expect(extractDocumentRejectionPolicySnapshot({
				metadata: {},
				files: [
					{
						metadata: {
							policy_snapshot: {
								rejection_enabled: { effectiveValue: true, sourceScope: 'request' },
								rejection_comment_mode: { effectiveValue: 'optional', sourceScope: 'group' },
							},
						},
					},
				],
			})).toEqual({
				hasStoredEnabled: true,
				enabled: true,
				commentMode: 'optional',
			})
		})

		it('reads projected frozen rejection snapshot from effective_policies when policy_snapshot is stripped', () => {
			expect(extractDocumentRejectionPolicySnapshot({
				metadata: {},
				effective_policies: {
					policies: {
						rejection_enabled: { effectiveValue: true },
						rejection_comment_mode: { effectiveValue: 'required' },
					},
				},
			})).toEqual({
				hasStoredEnabled: true,
				enabled: true,
				commentMode: 'required',
			})
		})
	})

	describe('canRequesterConfigureSignatureRejection', () => {
		it('fails closed when policy is missing', () => {
			expect(canRequesterConfigureSignatureRejection(null)).toBe(false)
			expect(canRequesterConfigureSignatureRejection(undefined)).toBe(false)
		})

		it('returns false when administrative policy disables rejection', () => {
			expect(canRequesterConfigureSignatureRejection(createPolicy({ effectiveValue: false }))).toBe(false)
		})

		it('returns false when request override is disallowed', () => {
			expect(canRequesterConfigureSignatureRejection(createPolicy({ canUseAsRequestOverride: false }))).toBe(false)
		})

		it('returns false when true is not in allowedValues', () => {
			expect(canRequesterConfigureSignatureRejection(createPolicy({ allowedValues: [false] }))).toBe(false)
		})

		it('returns true when administrative policy enables rejection and allows request override', () => {
			expect(canRequesterConfigureSignatureRejection(createPolicy())).toBe(true)
		})
	})

	describe('resolveInitialRequestSignatureRejectionChoice', () => {
		it('defaults new requests without a stored snapshot to disabled', () => {
			expect(resolveInitialRequestSignatureRejectionChoice({ metadata: {} })).toBe(false)
		})

		it('preserves stored disabled choice on existing draft', () => {
			expect(resolveInitialRequestSignatureRejectionChoice({
				metadata: {
					policy_snapshot: {
						rejection_enabled: { effectiveValue: false, sourceScope: 'request' },
					},
				},
			})).toBe(false)
		})

		it('preserves stored enabled choice on existing draft', () => {
			expect(resolveInitialRequestSignatureRejectionChoice({
				metadata: {
					policy_snapshot: {
						rejection_enabled: { effectiveValue: true, sourceScope: 'request' },
					},
				},
			})).toBe(true)
		})
	})

	describe('resolveSignatureRejectionPayloadForRequest', () => {
		it('returns null when request snapshot is frozen', () => {
			expect(resolveSignatureRejectionPayloadForRequest(true, true, true)).toBeNull()
			expect(resolveSignatureRejectionPayloadForRequest(true, false, true)).toBeNull()
		})

		it('returns null when administrative policy does not allow request choice', () => {
			expect(resolveSignatureRejectionPayloadForRequest(false, true, false)).toBeNull()
		})

		it('returns boolean override when requester can configure rejection on editable request', () => {
			expect(resolveSignatureRejectionPayloadForRequest(true, true, false)).toBe(true)
			expect(resolveSignatureRejectionPayloadForRequest(true, false, false)).toBe(false)
		})
	})

	describe('canSignerRejectDocument', () => {
		const enabledDoc = {
			metadata: {
				policy_snapshot: {
					rejection_enabled: { effectiveValue: true, sourceScope: 'request' },
				},
			},
		}

		it('returns true when signer can sign and rejection is enabled in snapshot', () => {
			expect(canSignerRejectDocument(enabledDoc, true, false)).toBe(true)
		})

		it('returns false when signer cannot sign or on ID-document approval route', () => {
			expect(canSignerRejectDocument(enabledDoc, false, false)).toBe(false)
			expect(canSignerRejectDocument(enabledDoc, true, true)).toBe(false)
		})

		it('returns false when snapshot disables rejection', () => {
			expect(canSignerRejectDocument({
				metadata: {
					policy_snapshot: {
						rejection_enabled: { effectiveValue: false, sourceScope: 'request' },
					},
				},
			}, true, false)).toBe(false)
		})
	})

	describe('validateRejectionComment & buildSignatureRejectionPayload', () => {
		it('validates comment requirements by mode', () => {
			expect(validateRejectionComment('', 'disabled')).toBe(true)
			expect(validateRejectionComment('', 'optional')).toBe(true)
			expect(validateRejectionComment('', 'required')).toBe(false)
			expect(validateRejectionComment('   ', 'required')).toBe(false)
			expect(validateRejectionComment('Wrong amount', 'required')).toBe(true)
		})

		it('omits comment and privacy flag when comment mode is disabled', () => {
			expect(buildSignatureRejectionPayload('ignored', true, 'disabled')).toEqual({
				comment: '',
				privateComment: false,
			})
		})

		it('trims comment and preserves privateComment when comments are allowed', () => {
			expect(buildSignatureRejectionPayload('  Wrong clause  ', true, 'optional')).toEqual({
				comment: 'Wrong clause',
				privateComment: true,
			})
			expect(buildSignatureRejectionPayload('  Required reason ', false, 'required')).toEqual({
				comment: 'Required reason',
				privateComment: false,
			})
		})
	})
})
