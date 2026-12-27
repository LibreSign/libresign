/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import {
	mdiCheckCircle,
	mdiCloseCircle,
} from '@mdi/js'
import { shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SignerDetails from '../../../components/validation/SignerDetails.vue'

describe('SignerDetails.vue - Business Logic', () => {
	type SignerDetailsProps = {
		signer?: Record<string, unknown>
		[key: string]: unknown
	}

		const createWrapper = (propsData: SignerDetailsProps = {}) => {
			return shallowMount(SignerDetails, {
				props: {
					signer: {
						signed: '2024-06-01T12:00:00Z',
						displayName: 'Test Signer',
						...propsData.signer,
					},
					...propsData,
				},
				global: {
					stubs: {
						NcAvatar: true,
						NcButton: true,
						NcIconSvgWrapper: true,
						NcListItem: {
							name: 'NcListItem',
							props: ['name'],
							template: '<li><slot name="icon" /><slot name="name" /><slot name="subname" /><slot /></li>',
						},
						NcNoteCard: true,
						CertificateChain: true,
					},
				},
				stubs: {
					NcAvatar: true,
					NcButton: true,
					NcIconSvgWrapper: true,
					NcListItem: true,
					NcNoteCard: true,
					CertificateChain: true,
				},
			})
		}

	let wrapper: ReturnType<typeof createWrapper>

	beforeEach(() => {
		wrapper = createWrapper()
	})

	describe('visible signature metadata', () => {
		it.each([
			{ description: 'one element', visibleElements: [{}], expected: 'Yes' },
			{ description: 'several elements', visibleElements: [{}, {}], expected: 'Yes' },
			{ description: 'empty array', visibleElements: [], expected: 'No' },
			{ description: 'missing elements', visibleElements: undefined, expected: 'No' },
		])('shows $expected for $description without changing validation', async ({ visibleElements, expected }) => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2024-06-01T12:00:00Z',
					visibleElements,
					signature_validation: { id: 1 },
					signatureTypeSN: 'SHA256',
				},
			})
			const field = wrapper.findAllComponents({ name: 'NcListItem' })
				.find((item) => item.props('name') === 'Visible signature:')
			expect(field?.text()).toBe(`Visible signature: ${expected}`)
			expect(wrapper.text()).toContain('Signed on:')
			expect(wrapper.text()).toContain('Hash algorithm: SHA256')
			expect(wrapper.text()).toContain('Validation status')
			expect(wrapper.find('.validation-icon--warning, .validation-icon--error').exists()).toBe(false)

			wrapper.vm.validationStatusOpen = true
			await wrapper.vm.$nextTick()
			expect(wrapper.get('[role="region"]').text()).toContain('Document integrity verified')
			expect(wrapper.get('[role="region"]').text()).not.toContain('Visible signature:')
		})

		it('shows metadata for signed status without a timestamp', () => {
			wrapper = createWrapper({ initiallyOpen: true, signer: { status: 2, visibleElements: [{}] } })
			expect(wrapper.text()).toContain('Visible signature: Yes')
		})

		it('does not show metadata for an unsigned signer even when initially open', () => {
			wrapper = createWrapper({ initiallyOpen: true, signer: { signed: null, status: 1, visibleElements: [{}] } })
			expect(wrapper.text()).not.toContain('Visible signature:')
		})

		it('only shows metadata while signer details are expanded', async () => {
			wrapper = createWrapper({ signer: { signed: '2024-06-01T12:00:00Z', visibleElements: [{}] } })
			expect(wrapper.text()).not.toContain('Visible signature:')
			wrapper.vm.toggleOpen()
			await wrapper.vm.$nextTick()
			expect(wrapper.text()).toContain('Visible signature: Yes')
			wrapper.vm.toggleOpen()
			await wrapper.vm.$nextTick()
			expect(wrapper.text()).not.toContain('Visible signature:')
		})
	})

	describe('certificate expiry presentation', () => {
		const now = new Date('2026-10-27T15:00:00Z')

		beforeEach(() => {
			vi.useFakeTimers({ toFake: ['Date'] })
			vi.setSystemTime(now)
		})

		afterEach(() => {
			vi.useRealTimers()
		})

		it.each([
			{ description: 'a certificate expiring tomorrow', validTo: '2026-10-28T15:00:00Z', expected: 'Certificate expires on:' },
			{ description: 'a certificate expiring in a year', validTo: '2027-10-28T15:00:00Z', expected: 'Certificate expires on:' },
			{ description: 'a certificate that expired yesterday', validTo: '2026-10-26T15:00:00Z', expected: 'Certificate expired on:' },
			{ description: 'a certificate expiring at the exact current instant', validTo: '2026-10-27T15:00:00Z', expected: 'Certificate expired on:' },
			{ description: 'an expired certificate represented in a different timezone', validTo: '2026-10-27T11:59:59-03:00', expected: 'Certificate expired on:' },
		])('shows the correct label for $description', ({ validTo, expected }) => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2026-10-23T14:32:00Z',
					valid_to: validTo,
					valid_from: '2026-10-23T14:00:00Z',
					signature_validation: { id: 1 },
				},
			})

			expect(wrapper.text()).toContain('Signed on:')
			expect(wrapper.text()).toContain(expected)
			expect(wrapper.text()).not.toContain(expected === 'Certificate expired on:' ? 'Certificate expires on:' : 'Certificate expired on:')
			expect(wrapper.text()).not.toContain('Date signed:')
			expect(wrapper.text()).toContain('not the document expiry date')
			expect(wrapper.text()).not.toContain('Expiration:')
			expect(wrapper.find('.validation-icon--warning, .validation-icon--error').exists()).toBe(false)
		})

		it('does not imply that certificate expiration after signing invalidated the signature', async () => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2026-10-23T14:32:00Z',
					valid_from: '2026-10-23T14:00:00Z',
					valid_to: '2026-10-24T14:30:00Z',
					signature_validation: { id: 1 },
				},
			})
			wrapper.vm.validationStatusOpen = true
			await wrapper.vm.$nextTick()

			expect(wrapper.text()).toContain('Certificate expired on:')
			expect(wrapper.text()).toContain('Document integrity verified')
			expect(wrapper.text()).toContain('Valid at signing time')
			expect(wrapper.find('.validation-icon--error').exists()).toBe(false)
		})

		it.each([
			{ description: 'a missing date', validTo: undefined },
			{ description: 'an invalid date', validTo: 'not-a-date' },
		])('hides certificate expiry when there is $description', ({ validTo }) => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2026-10-23T14:32:00Z',
					valid_to: validTo,
				},
			})
			expect(wrapper.text()).not.toContain('Certificate expires on:')
			expect(wrapper.text()).not.toContain('Certificate expired on:')
			expect(wrapper.text()).not.toContain('document expiry date')
		})

		it('hides certificate expiration for a participant who has not signed', () => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: null,
					status: 1,
					valid_to: '2026-10-24T14:30:00Z',
				},
			})
			expect(wrapper.text()).not.toContain('Certificate expired on:')
			expect(wrapper.text()).not.toContain('Certificate expires on:')
		})

		it('keeps certificate expiry out of the collapsed signer summary', () => {
			wrapper = createWrapper({
				signer: {
					signed: '2026-10-23T14:32:00Z',
					valid_to: '2026-10-24T14:30:00Z',
				},
			})
			expect(wrapper.text()).toContain('Signed on:')
			expect(wrapper.text()).not.toContain('Certificate expires on:')
			expect(wrapper.text()).not.toContain('Certificate expired on:')
		})
	})

	describe('getName method', () => {
		it('returns displayName when available', () => {
			const signer = { displayName: 'John Doe', email: 'john@example.com' }
			expect(wrapper.vm.getName(signer)).toBe('John Doe')
		})

		it('returns email when displayName is not available', () => {
			const signer = { email: 'john@example.com' }
			expect(wrapper.vm.getName(signer)).toBe('john@example.com')
		})

		it('returns name when displayName and email are not available', () => {
			const signer = { name: 'Fallback Name' }
			expect(wrapper.vm.getName(signer)).toBe('Fallback Name')
		})

		it('returns Unknown when no identification available', () => {
			const signer = {}
			expect(wrapper.vm.getName(signer)).toBe('Unknown')
		})

		it('prefers displayName over email and name', () => {
			const signer = {
				displayName: 'Display',
				email: 'email@test.com',
				name: 'Name',
			}
			expect(wrapper.vm.getName(signer)).toBe('Display')
		})
	})

	describe('hasValidationIssues method', () => {
		it('returns false when all validations pass', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'valid',
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(false)
		})

		it('returns true when signature validation failed', () => {
			const signer = {
				signature_validation: { id: 2 },
				certificate_validation: { id: 1 },
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(true)
		})

		it('returns true when certificate validation failed', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 2 },
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(true)
		})

		it('returns true when certificate was revoked before signing', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(true)
		})

		it('returns false when certificate was revoked after signing', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(false)
		})

		it('returns false for observers without signature validation data', () => {
			const signer = {
				participantRole: 'observer',
				signed: null,
			}
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(false)
		})
	})

	describe('isRevokedBeforeSigning method', () => {
		it('returns false when crl_validation is not revoked', () => {
			const signer = {
				crl_validation: 'valid',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(false)
		})

		it('returns true when revoked_at is missing', () => {
			const signer = {
				crl_validation: 'revoked',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})

		it('returns true when signed date is missing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})

		it('returns true when revoked before signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})

		it('returns false when revoked after signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(false)
		})

		it('returns true when revoked exactly at signing time', () => {
			const timestamp = '2024-06-01T12:00:00Z'
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: timestamp,
				signed: timestamp,
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})

		it('returns true when revoked_at date is invalid', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: 'invalid-date',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})

		it('returns true when signed date is invalid', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: 'invalid-date',
			}
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
		})
	})

	describe('signer validation severity', () => {
		it('does not treat missing certificate validation as an issue', () => {
			const signer = {
				signature_validation: { id: 1 },
				document_modification_state: 'unchanged' as const,
				modification_validation: { status: 1, valid: true },
				crl_validation: 'valid',
			}

			expect(wrapper.vm.hasValidationIssues(signer)).toBe(false)
			expect(wrapper.vm.getSignerValidationClass(signer)).toBe('validation-icon--success')
		})

		it('shows warning for a valid signature with trailing data', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				document_modification_state: 'trailing_data' as const,
				modification_validation: { status: 2, valid: true },
			}

			expect(wrapper.vm.getSignerValidationClass(signer)).toBe('validation-icon--warning')
		})

		it('shows error when DocMDP certification is violated', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				document_modification_state: 'trailing_data' as const,
				modification_validation: { status: 3, valid: false },
			}

			expect(wrapper.vm.getSignerValidationClass(signer)).toBe('validation-icon--error')
		})

		it('shows success when all validations pass', () => {
			const signer = {
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				document_modification_state: 'unchanged' as const,
				modification_validation: { status: 1, valid: true },
			}

			expect(wrapper.vm.getSignerValidationClass(signer)).toBe('validation-icon--success')
		})
	})
	describe('document modification presentation', () => {
		it('shows unchanged document as success', () => {
			const signer = {
				document_modification_state: 'unchanged' as const,
				modification_validation: { status: 1, valid: true },
			}

			expect(wrapper.vm.hasDocumentModificationWarning(signer)).toBe(false)
			expect(wrapper.vm.getModificationStatusClass(signer)).toBe('validation-icon--success')
		})

		it('shows allowed modification as warning instead of success', () => {
			const signer = {
				document_modification_state: 'trailing_data' as const,
				modification_validation: { status: 2, valid: true },
			}

			expect(wrapper.vm.hasDocumentModificationWarning(signer)).toBe(true)
			expect(wrapper.vm.getDocumentModificationMessage(signer)).toBe('Unexpected data was found after the final PDF end marker')
			expect(wrapper.vm.getModificationStatusClass(signer)).toBe('validation-icon--warning')
		})

		it('shows forbidden modification as error', () => {
			const signer = {
				document_modification_state: 'invalid_byte_range' as const,
				modification_validation: { status: 3, valid: false },
			}

			expect(wrapper.vm.hasDocumentModificationWarning(signer)).toBe(true)
			expect(wrapper.vm.getModificationStatusClass(signer)).toBe('validation-icon--error')
		})
	})
	describe('getValidityStatus method', () => {
		it('returns valid when valid_to is missing', () => {
			const signer = {}
			expect(wrapper.vm.getValidityStatus(signer)).toBe('valid')
		})

		it('returns unknown for unparseable certificate expiration metadata', () => {
			expect(wrapper.vm.getValidityStatus({ valid_to: 'not-a-date' })).toBe('unknown')
		})

		it('returns expired when certificate has expired', () => {
			const pastDate = new Date()
			pastDate.setFullYear(pastDate.getFullYear() - 1)
			const signer = { valid_to: pastDate.toISOString() }
			expect(wrapper.vm.getValidityStatus(signer)).toBe('expired')
		})

		it('returns expiring when certificate expires within 30 days', () => {
			const soonDate = new Date()
			soonDate.setDate(soonDate.getDate() + 15) // 15 days from now
			const signer = { valid_to: soonDate.toISOString() }
			expect(wrapper.vm.getValidityStatus(signer)).toBe('expiring')
		})

		it('returns valid when certificate expires in more than 30 days', () => {
			const futureDate = new Date()
			futureDate.setDate(futureDate.getDate() + 60) // 60 days from now
			const signer = { valid_to: futureDate.toISOString() }
			expect(wrapper.vm.getValidityStatus(signer)).toBe('valid')
		})

		it('returns expiring when certificate expires in exactly 29 days', () => {
			const date = new Date()
			date.setDate(date.getDate() + 29)
			const signer = { valid_to: date.toISOString() }
			expect(wrapper.vm.getValidityStatus(signer)).toBe('expiring')
		})

		it('returns valid when certificate expires in exactly 31 days', () => {
			const date = new Date()
			date.setDate(date.getDate() + 31)
			const signer = { valid_to: date.toISOString() }
			expect(wrapper.vm.getValidityStatus(signer)).toBe('valid')
		})
	})

	describe('getValidityStatusAtSigning method', () => {
		it('returns unknown when valid_from is missing', () => {
			const signer = {
				valid_to: '2025-01-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('unknown')
		})

		it('returns unknown when valid_to is missing', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('unknown')
		})

		it('returns unknown when signed is missing', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('unknown')
		})

		it('returns valid when signed within validity period', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
				signed: '2024-06-01T12:00:00Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('valid')
		})

		it('returns invalid when signed before valid_from', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
				signed: '2023-12-31T23:59:59Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('invalid')
		})

		it('returns invalid when signed after valid_to', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
				signed: '2025-01-02T00:00:00Z',
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('invalid')
		})

		it('returns valid when signed exactly at valid_from', () => {
			const timestamp = '2024-01-01T00:00:00Z'
			const signer = {
				valid_from: timestamp,
				valid_to: '2025-01-01T00:00:00Z',
				signed: timestamp,
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('valid')
		})

		it('returns valid when signed exactly at valid_to', () => {
			const timestamp = '2025-01-01T00:00:00Z'
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: timestamp,
				signed: timestamp,
			}
			expect(wrapper.vm.getValidityStatusAtSigning(signer)).toBe('valid')
		})
	})

	describe('getCrlValidationIconClass method', () => {
		it('returns icon-error when revoked before signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--error')
		})

		it('returns icon-success when revoked after signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--success')
		})

		it('returns icon-success for valid CRL', () => {
			const signer = { crl_validation: 'valid' }
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--success')
		})

		it('returns icon-warning for missing CRL', () => {
			const signer = { crl_validation: 'missing' }
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--warning')
		})

		it('returns icon-warning for unknown status', () => {
			const signer = { crl_validation: 'unknown_status' }
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--warning')
		})
	})

	describe('getCrlValidationIconPath method', () => {
		it('returns mdiCloseCircle when revoked before signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getCrlValidationIconPath(signer)).toBe(mdiCloseCircle)
		})

		it('returns mdiCheckCircle when revoked after signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.getCrlValidationIconPath(signer)).toBe(mdiCheckCircle)
		})
	})

	describe('getCrlStatusText method', () => {
		it('shows valid-at-signing message with revocation date when revoked after signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}

			const text = wrapper.vm.getCrlStatusText(signer)
			expect(text).toContain('Valid at signing time')
			expect(text).toContain('revocation date:')
		})

		it('shows revoked-before-signing message with revocation date when revoked before signing', () => {
			const signer = {
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}

			const text = wrapper.vm.getCrlStatusText(signer)
			expect(text).toContain('Certificate revoked before signing')
			expect(text).toContain('revocation date:')
		})
	})

	describe('hasValidationStatus method', () => {
		it('returns true when signature_validation exists', () => {
			const signer = { signature_validation: { id: 1 } }
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(true)
		})

		it('returns true when certificate_validation exists', () => {
			const signer = { certificate_validation: { id: 1 } }
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(true)
		})

		it('returns true when crl_validation exists', () => {
			const signer = { crl_validation: 'valid' }
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(true)
		})

		it('returns true when all date fields exist', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
				signed: '2024-06-01T00:00:00Z',
			}
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(true)
		})

		it('returns false when no validation info exists', () => {
			const signer = {}
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(false)
		})

		it('returns false when date fields are incomplete', () => {
			const signer = {
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
			}
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(false)
		})

		it('returns false for observers even when validation fields exist', () => {
			const signer = {
				participantRole: 'observer',
				signature_validation: { id: 1 },
				document_modification_state: 'trailing_data' as const,
			}
			expect(wrapper.vm.hasValidationStatus(signer)).toBe(false)
		})
	})

	describe('toggleDetailsAriaLabel computed', () => {
		it.each([
			{
				description: 'displayName, closed → expand label',
				signer: { signed: '2024-06-01T00:00:00Z', displayName: 'Alice' },
				initiallyOpen: false,
				expected: 'Expand details of Alice',
			},
			{
				description: 'displayName, open → collapse label',
				signer: { signed: '2024-06-01T00:00:00Z', displayName: 'Alice' },
				initiallyOpen: true,
				expected: 'Collapse details of Alice',
			},
			{
				description: 'no displayName → falls back to email',
				signer: { signed: '2024-06-01T00:00:00Z', email: 'bob@example.com' },
				initiallyOpen: false,
				expected: 'Expand details of bob@example.com',
			},
			{
				description: 'no displayName or email → falls back to name',
				signer: { signed: '2024-06-01T00:00:00Z', name: 'Charlie' },
				initiallyOpen: false,
				expected: 'Expand details of Charlie',
			},
			{
				description: 'no identification → falls back to Unknown',
				signer: { signed: '2024-06-01T00:00:00Z' },
				initiallyOpen: false,
				expected: 'Expand details of Unknown',
			},
		])('$description', ({ signer, initiallyOpen, expected }) => {
			wrapper = createWrapper({ signer, initiallyOpen })
			expect(wrapper.vm.toggleDetailsAriaLabel).toBe(expected)
		})

		it('updates reactively when toggleOpen is called', () => {
			wrapper = createWrapper({ signer: { signed: '2024-06-01T00:00:00Z', displayName: 'Alice' } })
			expect(wrapper.vm.toggleDetailsAriaLabel).toBe('Expand details of Alice')

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.toggleDetailsAriaLabel).toBe('Collapse details of Alice')

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.toggleDetailsAriaLabel).toBe('Expand details of Alice')
		})
	})

	describe('toggleOpen method', () => {
		it('toggles isOpen when signer has signed', () => {
			wrapper = createWrapper({ signer: { signed: '2024-06-01T00:00:00Z' } })
			expect(wrapper.vm.isOpen).toBe(false)

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.isOpen).toBe(true)

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.isOpen).toBe(false)
		})

		it('does not toggle when signer has not signed', () => {
			wrapper = createWrapper({ signer: { signed: null } })
			expect(wrapper.vm.isOpen).toBe(false)

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.isOpen).toBe(false)
		})

		it('does not toggle when signed is undefined', () => {
			wrapper = createWrapper({ signer: {} })
			expect(wrapper.vm.isOpen).toBe(false)

			wrapper.vm.toggleOpen()
			expect(wrapper.vm.isOpen).toBe(false)
		})

		it('toggles when a certificate signer has signed status without a timestamp', () => {
			wrapper = createWrapper({ signer: { signed: null, status: 2 } })

			wrapper.vm.toggleOpen()

			expect(wrapper.vm.isOpen).toBe(true)
		})
	})

	describe('rendered signature validation status', () => {
		it('shows the backend inconclusive label for an unverified signature on an unchanged document', async () => {
			const signatureValidation = { id: 5, label: 'Signature has not yet been verified.', isValid: false }
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2024-06-01T12:00:00Z',
					signature_validation: signatureValidation,
					document_modification_state: 'unchanged',
				},
			})

			expect(wrapper.find('[role="region"]').exists()).toBe(false)
			await wrapper.get('[role="button"][aria-expanded="false"]').trigger('click')

			const region = wrapper.get('[role="region"]')
			expect(region.text()).toBe(signatureValidation.label)
			expect(region.text()).not.toContain('Document integrity check failed')
			expect(region.text()).not.toContain('Document integrity verified')
			expect(region.find('.validation-icon--error').exists()).toBe(true)
			expect(region.find('.validation-icon--success').exists()).toBe(false)
			expect(wrapper.props('signer')).toMatchObject({ signature_validation: { id: 5, isValid: false } })
		})

		it.each([
			{ description: 'missing label', validation: { id: 5, isValid: false } },
			{ description: 'empty label', validation: { id: 5, label: '', isValid: false } },
		])('shows an inconclusive fallback for an unverified signature with $description', async ({ validation }) => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: { signed: '2024-06-01T12:00:00Z', signature_validation: validation },
			})
			await wrapper.get('[role="button"][aria-expanded="false"]').trigger('click')

			const region = wrapper.get('[role="region"]')
			expect(region.text()).toBe('Signature could not be verified')
			expect(region.find('.validation-icon--error').exists()).toBe(true)
			expect(region.find('.validation-icon--success').exists()).toBe(false)
			expect(wrapper.props('signer')).toMatchObject({ signature_validation: { id: 5, isValid: false } })
		})

		it.each([
			{ id: 1, message: 'Ignored detail', expected: 'Document integrity verified', success: true },
			{ id: 2, message: 'Signature invalid', expected: 'Signature invalid', success: false },
			{ id: 2, message: undefined, expected: 'Document integrity check failed', success: false },
			{ id: 3, message: 'Digest mismatch', expected: 'Digest mismatch', success: false },
			{ id: 3, message: undefined, expected: 'Document integrity check failed', success: false },
		])('preserves id $id with message $message', async ({ id, message, expected, success }) => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					signed: '2024-06-01T12:00:00Z',
					signature_validation: { id, message, label: 'Must not replace integrity result', isValid: success },
					document_modification_state: 'unchanged',
				},
			})
			await wrapper.get('[role="button"][aria-expanded="false"]').trigger('click')

			const region = wrapper.get('[role="region"]')
			expect(region.text()).toBe(expected)
			expect(region.find('.validation-icon--success').exists()).toBe(success)
			expect(region.find('.validation-icon--error').exists()).toBe(!success)
		})
	})

	describe('getSignatureValidationMessage method', () => {
		it('returns success message when validation passed', () => {
			const signer = { signature_validation: { id: 1 } }
			expect(wrapper.vm.getSignatureValidationMessage(signer)).toBe('Document integrity verified')
		})

		it('returns validation message when validation failed', () => {
			const signer = {
				signature_validation: { id: 2, message: 'Signature invalid' },
			}
			expect(wrapper.vm.getSignatureValidationMessage(signer)).toBe('Signature invalid')
		})

		it('returns default message when no message provided', () => {
			const signer = { signature_validation: { id: 2 } }
			expect(wrapper.vm.getSignatureValidationMessage(signer)).toBe('Document integrity check failed')
		})
	})

	describe('document modification messages', () => {
		it.each([
			['unsigned_content', 'The document contains unsigned content after the latest signature'],
			['trailing_data', 'Unexpected data was found after the final PDF end marker'],
			['invalid_byte_range', 'The signature ByteRange is invalid'],
			['invalid_eof_boundary', 'The signed content does not end at a valid PDF end marker'],
		] as const)('maps %s to the expected warning', (state, expected) => {
			expect(wrapper.vm.getDocumentModificationMessage({
				document_modification_state: state,
			})).toBe(expected)
		})

		it('does not warn when the document is unchanged', () => {
			expect(wrapper.vm.hasDocumentModificationWarning({
				document_modification_state: 'unchanged',
			})).toBe(false)
		})
	})

	describe('getCertificateTrustMessage method', () => {
		it('returns trusted message with trustedBy info', () => {
			const signer = {
				certificate_validation: { id: 1, trustedBy: 'Custom CA' },
			}
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toContain('Trusted')
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toContain('Custom CA')
		})

		it('returns trusted message with default LibreSign CA', () => {
			const signer = {
				certificate_validation: { id: 1 },
			}
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toContain('Trusted')
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toContain('LibreSign CA')
		})

		it('returns validation message when trust failed', () => {
			const signer = {
				certificate_validation: { id: 2, message: 'Certificate not trusted' },
			}
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toBe('Certificate not trusted')
		})

		it('returns default untrusted message when no message provided', () => {
			const signer = {
				certificate_validation: { id: 2 },
			}
			expect(wrapper.vm.getCertificateTrustMessage(signer)).toBe('Trust Chain: Not Trusted')
		})
	})

	describe('integration scenarios', () => {
		it('correctly identifies a fully valid signature', () => {
			const validSigner = {
				displayName: 'Valid Signer',
				signed: '2024-06-01T00:00:00Z',
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'valid',
				valid_from: '2024-01-01T00:00:00Z',
				valid_to: '2025-01-01T00:00:00Z',
			}

			wrapper = createWrapper({ signer: validSigner })
			expect(wrapper.vm.hasValidationIssues(validSigner)).toBe(false)
			expect(wrapper.vm.getValidityStatusAtSigning(validSigner)).toBe('valid')
			expect(wrapper.vm.hasValidationStatus(validSigner)).toBe(true)
		})

		it('correctly identifies signature with revoked certificate after signing', () => {
			const signer = {
				displayName: 'Revoked After Signing',
				signed: '2024-06-01T00:00:00Z',
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'revoked',
				crl_revoked_at: '2024-07-01T00:00:00Z',
			}

			wrapper = createWrapper({ signer })
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(false)
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(false)
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--success')
		})

		it('correctly identifies signature with revoked certificate before signing', () => {
			const signer = {
				displayName: 'Revoked Before Signing',
				signed: '2024-06-01T00:00:00Z',
				signature_validation: { id: 1 },
				certificate_validation: { id: 1 },
				crl_validation: 'revoked',
				crl_revoked_at: '2024-05-01T00:00:00Z',
			}

			wrapper = createWrapper({ signer })
			expect(wrapper.vm.isRevokedBeforeSigning(signer)).toBe(true)
			expect(wrapper.vm.hasValidationIssues(signer)).toBe(true)
			expect(wrapper.vm.getCrlValidationIconClass(signer)).toBe('validation-icon--error')
		})
	})

	describe('device-reported location', () => {
		it('renders the collapsible device-reported location section when metadata is present', () => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: {
					metadata: {
						geolocation: {
							device: {
								status: 'collected',
								latitude: -23.55,
								longitude: -46.63,
								accuracy: 12,
								timestamp: 0,
							},
						},
					},
				},
			})

			expect(wrapper.findComponent({ name: 'SignerGeolocationEvidence' }).exists()).toBe(true)
			expect(wrapper.findComponent({ name: 'SignerGeolocationEvidence' }).props('device')).toEqual({
				status: 'collected',
				latitude: -23.55,
				longitude: -46.63,
				accuracy: 12,
				timestamp: 0,
			})
		})

		it('does not render device-reported location when geolocation metadata is absent', () => {
			wrapper = createWrapper({
				initiallyOpen: true,
				signer: { displayName: 'No Geo' },
			})

			expect(wrapper.findComponent({ name: 'DeviceReportedLocation' }).exists()).toBe(false)
		})
	})
})

describe('SignerDetails.vue - rejection presentation', () => {
	const mountSigner = (signer: Record<string, unknown>, workflowCanceled = false) => shallowMount(SignerDetails, {
		props: {
			signer: { displayName: 'Signer', signed: null, ...signer },
			workflowCanceled,
		},
		global: {
			stubs: {
				NcAvatar: true,
				NcButton: true,
				NcIconSvgWrapper: true,
				NcListItem: {
					name: 'NcListItem',
					props: ['name'],
					template: '<li><slot name="name" /><slot name="subname" /><slot /></li>',
				},
				CertificateChain: true,
			},
		},
	})

	const statusOf = (wrapper: ReturnType<typeof mountSigner>) => wrapper.find('[data-test="signer-status"]').text()

	it.each([
		['draft', 'Not signed yet'],
		['ready_to_sign', 'Not signed yet'],
		['rejected', 'Rejected'],
		['not_signed', 'Not signed'],
	])('shows the %s display status as "%s"', (displayStatus, label) => {
		expect(statusOf(mountSigner({ displayStatus }))).toBe(label)
	})

	it('shows when the signer rejected and the visible comment', () => {
		const wrapper = mountSigner({
			displayStatus: 'rejected',
			rejection: { rejectedAt: '2026-09-09T12:00:00+00:00', comment: 'I do not agree', commentPrivate: false },
		})

		expect(wrapper.find('[data-test="signer-rejected-at"]').text()).toContain('Rejected on:')
		expect(wrapper.find('[data-test="signer-rejection-comment"]').text()).toContain('I do not agree')
		expect(wrapper.find('[data-test="signer-rejection-comment-private"]').exists()).toBe(false)
	})

	it('marks a private comment the viewer is allowed to see', () => {
		const wrapper = mountSigner({
			displayStatus: 'rejected',
			rejection: { rejectedAt: '2026-09-09T12:00:00+00:00', comment: 'Only for the requester', commentPrivate: true },
		})

		expect(wrapper.find('[data-test="signer-rejection-comment-private"]').text()).toBe('Private')
	})

	it('shows no comment row when the rejection has no comment', () => {
		const wrapper = mountSigner({
			displayStatus: 'rejected',
			rejection: { rejectedAt: '2026-09-09T12:00:00+00:00' },
		})

		expect(wrapper.find('[data-test="signer-rejected-at"]').exists()).toBe(true)
		expect(wrapper.find('[data-test="signer-rejection-comment"]').exists()).toBe(false)
	})

	it('shows no signature or certificate information for a rejected signer', () => {
		const wrapper = mountSigner({
			displayStatus: 'rejected',
			rejection: { rejectedAt: '2026-09-09T12:00:00+00:00' },
		})

		expect(wrapper.text()).not.toContain('Expiration:')
		expect(wrapper.text()).not.toContain('Date signed:')
		expect(wrapper.findComponent({ name: 'CertificateChain' }).exists()).toBe(false)
	})

	it('shows nothing about a rejection the viewer may not see', () => {
		const wrapper = mountSigner({ displayStatus: 'not_signed' })

		expect(wrapper.find('[data-test="signer-rejected-at"]').exists()).toBe(false)
		expect(wrapper.text()).not.toContain('Rejected')
	})

	it.each(['draft', 'ready_to_sign', 'not_signed'])(
		'shows a %s signer of a canceled workflow as no longer able to sign',
		(displayStatus) => {
			expect(statusOf(mountSigner({ displayStatus }, true))).toBe('No longer able to sign')
		},
	)

	it('keeps the signed presentation in a canceled workflow', () => {
		const wrapper = mountSigner({ displayStatus: 'signed', signed: '2026-09-09T12:00:00+00:00' }, true)

		expect(wrapper.find('[data-test="signer-status"]').exists()).toBe(false)
		expect(wrapper.text()).toContain('Signed on:')
	})
})
