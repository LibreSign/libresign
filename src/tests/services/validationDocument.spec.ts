/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../constants.js'
import {
	isLoadedValidationEnvelopeDocument,
	isLoadedValidationFileDocument,
	MODIFICATION_ALLOWED,
	MODIFICATION_UNMODIFIED,
	MODIFICATION_VIOLATION,
	toValidationDocument,
} from '../../services/validationDocument.ts'

function createSigner(patch: Record<string, unknown> = {}): Record<string, unknown> {
	return {
		signRequestId: 1,
		displayName: 'Signer',
		email: 'signer@example.com',
		signed: null,
		status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
		displayStatus: 'ready_to_sign',
		statusText: 'Pending',
		description: null,
		request_sign_date: '2026-01-01T00:00:00Z',
		me: false,
		visibleElements: [],
		...patch,
	}
}

function createValidationPayload(patch: Record<string, unknown> = {}): Record<string, unknown> {
	return {
		id: 100,
		uuid: '550e8400-e29b-41d4-a716-446655440000',
		name: 'contract.pdf',
		statusText: 'Pending',
		nodeId: 100,
		nodeType: 'file',
		signatureFlow: 'none',
		docmdpLevel: 0,
		filesCount: 1,
		files: [{
			id: 100,
			uuid: '550e8400-e29b-41d4-a716-446655440000',
			name: 'contract.pdf',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Pending',
			nodeId: 100,
			totalPages: 1,
			size: 10,
			pdfVersion: '1.7',
			signers: [],
			file: '/apps/libresign/p/pdf/550e8400-e29b-41d4-a716-446655440000',
			metadata: { extension: 'pdf', p: 1 },
		}],
		totalPages: 1,
		size: 10,
		pdfVersion: '1.7',
		created_at: '2026-01-01T00:00:00Z',
		requested_by: { userId: 'creator-user', displayName: 'Creator User' },
		status: FILE_STATUS.ABLE_TO_SIGN,
		signers: [],
		...patch,
	}
}

function createChildSigner(patch: Record<string, unknown> = {}): Record<string, unknown> {
	return {
		signRequestId: 2,
		displayName: 'Child signer',
		email: 'child@example.com',
		signed: null,
		status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
		displayStatus: 'ready_to_sign',
		statusText: 'Pending',
		visibleElements: [],
		...patch,
	}
}

function createEnvelopePayload(childPatch: Record<string, unknown> = {}): Record<string, unknown> {
	return createValidationPayload({
		name: 'envelope',
		nodeType: 'envelope',
		files: [{
			id: 101,
			uuid: '550e8400-e29b-41d4-a716-446655440001',
			name: 'contract.pdf',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Pending',
			nodeId: 101,
			totalPages: 1,
			size: 10,
			pdfVersion: '1.7',
			signers: [createChildSigner()],
			file: '/apps/libresign/p/pdf/550e8400-e29b-41d4-a716-446655440001',
			metadata: { extension: 'pdf', p: 1 },
			...childPatch,
		}],
	})
}

describe('validationDocument', () => {
	it('normalizes a valid payload to internal document state', () => {
		const normalized = toValidationDocument(createValidationPayload())

		expect(normalized).not.toBeNull()
		expect(normalized?.uuid).toBe('550e8400-e29b-41d4-a716-446655440000')
		expect(normalized?.signatureFlow).toBe('none')
		expect(normalized?.metadata).toEqual({ extension: 'pdf', p: 1 })
		expect(normalized?.settings).toEqual(expect.objectContaining({
			canSign: false,
			canRequestSign: false,
			phoneNumber: '',
			hasSignatureFile: false,
			needIdentificationDocuments: false,
			identificationDocumentsWaitingApproval: false,
		}))
		expect(normalized?.signers).toEqual([])
	})

	it('fills missing optional fields with internal defaults', () => {
		const payload = createValidationPayload()
		delete payload.signers
		delete payload.settings
		delete payload.metadata

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.signers).toEqual([])
		expect(normalized?.metadata).toEqual({ extension: 'pdf', p: 1 })
		expect(normalized?.settings).toEqual(expect.objectContaining({
			canSign: false,
			canRequestSign: false,
			phoneNumber: '',
			hasSignatureFile: false,
			needIdentificationDocuments: false,
			identificationDocumentsWaitingApproval: false,
		}))
	})

	it('accepts the external PDF upload payload without a LibreSign UUID', () => {
		const payload = createValidationPayload({
			id: 0,
			uuid: '',
			status: FILE_STATUS.NOT_LIBRESIGN_FILE,
			statusText: '',
			nodeId: 0,
			metadata: [],
			files: [{
				id: 0,
				uuid: '',
				name: 'external.pdf',
				status: FILE_STATUS.NOT_LIBRESIGN_FILE,
				statusText: '',
				nodeId: 0,
				totalPages: 0,
				size: 1163,
				pdfVersion: '',
				signers: [],
				metadata: [],
			}],
			totalPages: 0,
			size: 1163,
			pdfVersion: '',
			created_at: '',
			requested_by: { userId: '', displayName: '' },
			signers: [],
		})

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.status).toBe(FILE_STATUS.NOT_LIBRESIGN_FILE)
		expect(normalized?.files[0]).not.toHaveProperty('file')
	})

	it('accepts unsigned external PDF without LibreSign-only metadata', () => {
		const payload = createValidationPayload({
			id: 0,
			uuid: '',
			status: FILE_STATUS.NOT_LIBRESIGN_FILE,
			statusText: '',
			nodeId: 0,
			metadata: [],
			files: [{
				id: 0,
				uuid: '',
				name: 'unsigned-external.pdf',
				status: FILE_STATUS.NOT_LIBRESIGN_FILE,
				statusText: '',
				nodeId: 0,
				totalPages: 1,
				size: 12345,
				pdfVersion: '1.7',
				signers: [],
				metadata: [],
			}],
			size: 12345,
			created_at: '',
			requested_by: { userId: '', displayName: '' },
			signers: [],
		})

		delete payload.docmdpLevel
		delete payload.totalPages
		delete payload.pdfVersion

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.status).toBe(FILE_STATUS.NOT_LIBRESIGN_FILE)
		expect(normalized?.docmdpLevel).toBe(0)
		expect(normalized?.totalPages).toBe(1)
		expect(normalized?.pdfVersion).toBe('1.7')
		expect(normalized?.signers).toEqual([])
	})
	it('accepts external modified PDF payload without LibreSign-only metadata', () => {
		const payload = createValidationPayload({
			id: 0,
			uuid: '',
			status: FILE_STATUS.NOT_LIBRESIGN_FILE,
			statusText: '',
			nodeId: 0,
			metadata: [],
			files: [{
				id: 0,
				uuid: '',
				name: 'external-modified.pdf',
				status: FILE_STATUS.NOT_LIBRESIGN_FILE,
				statusText: '',
				nodeId: 0,
				totalPages: 0,
				size: 280163,
				pdfVersion: '',
				signers: [],
				metadata: [],
			}],
			size: 280163,
			created_at: '',
			requested_by: { userId: '', displayName: '' },
			signers: [{
				displayName: 'admin',
				status: SIGN_REQUEST_STATUS.SIGNED,
				statusText: 'Signed',
				signed: '2026-09-03T13:15:24+00:00',
				signature_validation: {
					id: 1,
					label: 'Signature is valid.',
				},
				certificate_validation: {
					id: 2,
					label: "Certificate issuer isn't trusted.",
				},
				document_modification_state: 'trailing_data',
				modification_validation: {
					valid: true,
					status: MODIFICATION_ALLOWED,
				},
				chain: [{
					subject: { CN: 'admin' },
					document_modification_state: 'trailing_data',
				}],
			}],
		})

		delete payload.docmdpLevel
		delete payload.totalPages
		delete payload.pdfVersion

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.docmdpLevel).toBe(0)
		expect(normalized?.totalPages).toBe(0)
		expect(normalized?.pdfVersion).toBe('')
		expect(normalized?.signers).toHaveLength(1)
		expect(normalized?.signers[0]?.displayName).toBe('admin')
		expect(normalized?.signers[0]?.document_modification_state).toBe('trailing_data')
		expect(normalized?.signers[0]?.signature_validation?.id).toBe(1)
	})
	it('accepts certificate signers from an external signed PDF', () => {
		const payload = createValidationPayload({
			id: 0,
			uuid: '',
			status: FILE_STATUS.NOT_LIBRESIGN_FILE,
			statusText: '',
			nodeId: 0,
			metadata: [],
			files: [{
				id: 0,
				uuid: '',
				name: 'external-signed.pdf',
				status: FILE_STATUS.NOT_LIBRESIGN_FILE,
				statusText: '',
				nodeId: 0,
				totalPages: 0,
				size: 1163,
				pdfVersion: '',
				signers: [],
				metadata: [],
			}],
			totalPages: 0,
			size: 1163,
			pdfVersion: '',
			created_at: '',
			requested_by: { userId: '', displayName: '' },
			signers: [{
				displayName: 'External signer',
				status: SIGN_REQUEST_STATUS.SIGNED,
				statusText: 'Signed',
				signature_validation: { id: 1, label: 'Signature is valid.' },
				certificate_validation: { id: 3, label: 'Certificate issuer is unknown.' },
				chain: [{ subject: { CN: 'External signer' } }],
			}],
		})

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.signers[0]?.displayName).toBe('External signer')
	})

	it('rejects payload with string values in numeric contract fields', () => {
		const normalized = toValidationDocument(createValidationPayload({
			id: '100',
			nodeId: '100',
			signatureFlow: 'parallel',
			docmdpLevel: '0',
			filesCount: '1',
			totalPages: '1',
			size: '10',
			signers: [createSigner({ signRequestId: '1', status: '1' })],
			files: [{
				id: '100',
				uuid: '550e8400-e29b-41d4-a716-446655440000',
				name: 'contract.pdf',
				status: '1',
				statusText: 'Pending',
				nodeId: '100',
				totalPages: 1,
				size: '10',
				pdfVersion: '1.7',
				signers: [],
				file: '/apps/libresign/p/pdf/550e8400-e29b-41d4-a716-446655440000',
				metadata: { extension: 'pdf', p: '1' },
			}],
		}))

		expect(normalized).toBeNull()
	})

	it('rejects legacy numeric signatureFlow payloads', () => {
		const normalized = toValidationDocument(createValidationPayload({
			signatureFlow: 2,
		}))

		expect(normalized).toBeNull()
	})

	it.each(['draft', 'ready_to_sign', 'signed', 'rejected', 'observing', 'not_signed'])('accepts the %s display status', (displayStatus) => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [createSigner({ displayStatus })],
		}))

		expect(normalized?.signers?.[0].displayStatus).toBe(displayStatus)
	})

	it('rejects a display status outside the contract', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({ displayStatus: 'pending' })],
		}))).toBeNull()
	})

	it('rejects a signer without display status', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({ displayStatus: undefined })],
		}))).toBeNull()
	})

	it('accepts a canceled document', () => {
		const normalized = toValidationDocument(createValidationPayload({
			status: FILE_STATUS.CANCELED,
			statusText: 'Canceled',
		}))

		expect(normalized?.status).toBe(FILE_STATUS.CANCELED)
	})

	it('accepts a canceled document inside an envelope', () => {
		const childSigner = createChildSigner({ displayStatus: 'not_signed', statusText: 'Not signed' })
		delete childSigner.status

		const normalized = toValidationDocument(createEnvelopePayload({
			status: FILE_STATUS.CANCELED,
			statusText: 'Canceled',
			signers: [childSigner],
		}))

		expect(normalized?.nodeType).toBe('envelope')
		expect(normalized?.files[0]?.status).toBe(FILE_STATUS.CANCELED)
		expect(normalized?.files[0]?.signers[0]).toEqual(expect.objectContaining({ displayStatus: 'not_signed' }))
		expect(normalized?.files[0]?.signers[0]).not.toHaveProperty('status')
	})

	it('accepts a rejected signer with its rejection inside an envelope', () => {
		const rejection = { rejectedAt: '2026-09-09T12:00:00+00:00', comment: 'I do not agree' }

		const normalized = toValidationDocument(createEnvelopePayload({
			signers: [createChildSigner({
				status: SIGN_REQUEST_STATUS.REJECTED,
				displayStatus: 'rejected',
				statusText: 'Rejected',
				rejection,
			})],
		}))

		expect(normalized?.files[0]?.signers[0]).toEqual(expect.objectContaining({ rejection }))
	})

	it.each([
		['a display status outside the contract', { displayStatus: 'pending' }],
		['no display status', { displayStatus: undefined }],
		['an invalid rejection', { displayStatus: 'rejected', rejection: { comment: 'I do not agree' } }],
		['an invalid status', { status: 99 }],
	])('rejects an envelope child signer with %s', (_, patch) => {
		expect(toValidationDocument(createEnvelopePayload({
			signers: [createChildSigner(patch)],
		}))).toBeNull()
	})

	it('rejects a LibreSign signer with certificate data and a display status outside the contract', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({
				status: SIGN_REQUEST_STATUS.SIGNED,
				displayStatus: 'pending',
				statusText: 'Signed',
				chain: [{ subject: { CN: 'Signer' } }],
			})],
		}))).toBeNull()
	})

	it('rejects a LibreSign signer with certificate data and an invalid rejection', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({
				status: SIGN_REQUEST_STATUS.SIGNED,
				displayStatus: 'rejected',
				statusText: 'Signed',
				rejection: { comment: 'I do not agree' },
				chain: [{ subject: { CN: 'Signer' } }],
			})],
		}))).toBeNull()
	})

	it('rejects a certificate signer with an invalid rejection', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [{
				displayName: 'External signer',
				status: SIGN_REQUEST_STATUS.SIGNED,
				statusText: 'Signed',
				rejection: 'rejected',
				chain: [{ subject: { CN: 'External signer' } }],
			}],
		}))).toBeNull()
	})

	it('accepts a rejected signer with its rejection', () => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [createSigner({
				status: SIGN_REQUEST_STATUS.REJECTED,
				displayStatus: 'rejected',
				statusText: 'Rejected',
				rejection: { rejectedAt: '2026-09-09T12:00:00+00:00' },
			})],
		}))

		expect(normalized?.signers?.[0].rejection).toEqual({ rejectedAt: '2026-09-09T12:00:00+00:00' })
	})

	it.each([
		['a public comment', { comment: 'I do not agree', commentPrivate: false }],
		['a private comment the viewer may see', { comment: 'Only for the requester', commentPrivate: true }],
	])('accepts a rejection with %s', (_, comment) => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [createSigner({
				status: SIGN_REQUEST_STATUS.REJECTED,
				displayStatus: 'rejected',
				rejection: { rejectedAt: '2026-09-09T12:00:00+00:00', ...comment },
			})],
		}))

		expect(normalized?.signers?.[0].rejection).toEqual(expect.objectContaining(comment))
	})

	it.each([
		['without a date', { comment: 'I do not agree' }],
		['with a non-string comment', { rejectedAt: '2026-09-09T12:00:00+00:00', comment: 42 }],
		['with a non-boolean private flag', { rejectedAt: '2026-09-09T12:00:00+00:00', commentPrivate: 'yes' }],
		['that is not an object', 'rejected'],
	])('rejects a rejection %s', (_, rejection) => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({ displayStatus: 'rejected', rejection })],
		}))).toBeNull()
	})

	it('accepts a signer whose status the viewer may not see', () => {
		const signer = createSigner({ displayStatus: 'not_signed', statusText: 'Not signed' })
		delete signer.status

		const normalized = toValidationDocument(createValidationPayload({ signers: [signer] }))

		expect(normalized?.signers?.[0].displayStatus).toBe('not_signed')
		expect(normalized?.signers?.[0].status).toBeUndefined()
	})

	it('rejects payload with invalid signer status', () => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [createSigner({ status: 99, statusText: 'Invalid' })],
		}))

		expect(normalized).toBeNull()
	})

	it('accepts production-shaped payload when signer email is null', () => {
		const normalized = toValidationDocument(createValidationPayload({
			uuid: '72a2d63b-772b-4ed7-8b79-5d5b1549fd15',
			id: 551,
			nodeId: 28111,
			signatureFlow: 'none',
			docmdpLevel: 2,
			filesCount: 1,
			totalPages: 1,
			size: 182873,
			status: FILE_STATUS.SIGNED,
			statusText: 'Signed',
			created_at: '2026-04-23T20:46:58+00:00',
			requested_by: { userId: 'owner', displayName: null },
			signers: [createSigner({
				signRequestId: 637,
				displayName: 'External signer',
				email: null,
				status: SIGN_REQUEST_STATUS.SIGNED,
				statusText: 'Signed',
				request_sign_date: '2026-04-23T20:46:58+00:00',
				me: false,
			})],
			files: [{
				id: 551,
				uuid: '72a2d63b-772b-4ed7-8b79-5d5b1549fd15',
				name: 'document.pdf',
				status: FILE_STATUS.SIGNED,
				statusText: 'Signed',
				nodeId: 28111,
				totalPages: 1,
				size: 182873,
				pdfVersion: '1.7',
				signers: [],
				file: '/apps/libresign/p/pdf/72a2d63b-772b-4ed7-8b79-5d5b1549fd15',
				metadata: {
					extension: 'pdf',
					p: 1,
					d: [{ w: 595.3, h: 841.9 }],
					pdfVersion: '1.7',
					status_changed_at: '2026-04-23T20:57:29+00:00',
				},
			}],
		}))

		expect(normalized).not.toBeNull()
		expect(normalized?.signers[0]?.email).toBeNull()
	})

	it('accepts payload when a signer has observing status', () => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [
				createSigner({
					signRequestId: 62,
					displayName: 'signer1',
					status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
					statusText: 'Ready to sign',
					participantRole: 'signer',
				}),
				createSigner({
					signRequestId: 63,
					displayName: 'observer1',
					email: 'observer1@test.com',
					status: SIGN_REQUEST_STATUS.OBSERVING,
					statusText: 'Observing',
					participantRole: 'observer',
				}),
			],
		}))

		expect(normalized).not.toBeNull()
		expect(normalized?.signers).toHaveLength(2)
		expect(normalized?.signers[1]?.status).toBe(SIGN_REQUEST_STATUS.OBSERVING)
	})

	it('accepts payload when signer email is omitted', () => {
		const signerWithoutEmail = createSigner()
		delete signerWithoutEmail.email

		const normalized = toValidationDocument(createValidationPayload({
			signers: [signerWithoutEmail],
		}))

		expect(normalized).not.toBeNull()
		expect(Object.hasOwn(normalized?.signers[0] ?? {}, 'email')).toBe(false)
	})

	it('rejects payload when technical timestamp entry is mixed into signers array', () => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [
				createSigner({
					signRequestId: 638,
					displayName: 'Daiane Alves',
					email: null,
					status: SIGN_REQUEST_STATUS.SIGNED,
					statusText: 'Signed',
					request_sign_date: '2026-04-25T18:35:29+00:00',
				}),
				{
					status: SIGN_REQUEST_STATUS.SIGNED,
					statusText: 'Signed',
					signed: '2026-04-25T18:36:28+00:00',
					timestamp: {
						genTime: '2026-04-25T18:36:28+00:00',
						policy: '1.2.3.4.1',
					},
					chain: [],
				},
			],
		}))

		expect(normalized).toBeNull()
	})

	it.each([
		['status null', { status: null }],
		['status outside allowed values', { status: 99 }],
		['invalid nodeType', { nodeType: 'folder' }],
		['invalid requested_by payload', { requested_by: { displayName: 'Creator User' } }],
		['files is not an array', { files: {} }],
	])('rejects payload with invalid top-level contract: %s', (_, patch) => {
		expect(toValidationDocument(createValidationPayload(patch))).toBeNull()
	})

	it.each([
		['metadata explicitly undefined', { metadata: undefined }],
		['settings explicitly undefined', { settings: undefined }],
		['signers explicitly undefined', { signers: undefined }],
	])('rejects payload when optional field is present with invalid value: %s', (_, patch) => {
		expect(toValidationDocument(createValidationPayload(patch))).toBeNull()
	})

	it('accepts metadata with optional extension fields when valid', () => {
		const normalized = toValidationDocument(createValidationPayload({
			metadata: {
				extension: 'pdf',
				p: 7,
				d: [{ w: 100, h: 200 }],
				original_file_deleted: false,
				pdfVersion: '1.7',
				status_changed_at: '2026-02-02T10:10:10Z',
			},
		}))

		expect(normalized).not.toBeNull()
		expect(normalized?.metadata).toEqual({
			extension: 'pdf',
			p: 7,
			d: [{ w: 100, h: 200 }],
			original_file_deleted: false,
			pdfVersion: '1.7',
			status_changed_at: '2026-02-02T10:10:10Z',
		})
	})

	it('rejects payload with malformed metadata dimensions', () => {
		expect(toValidationDocument(createValidationPayload({
			metadata: {
				extension: 'pdf',
				p: 1,
				d: [{ w: '100', h: 200 }],
			},
		}))).toBeNull()
	})

	it('rejects payload with malformed child file metadata', () => {
		expect(toValidationDocument(createValidationPayload({
			files: [{
				id: 100,
				uuid: '550e8400-e29b-41d4-a716-446655440000',
				name: 'contract.pdf',
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Pending',
				nodeId: 100,
				totalPages: 1,
				size: 10,
				pdfVersion: '1.7',
				signers: [],
				file: '/apps/libresign/p/pdf/550e8400-e29b-41d4-a716-446655440000',
				metadata: { extension: 'pdf', p: '1' },
			}],
		}))).toBeNull()
	})

	it('accepts settings when optional isApprover is boolean', () => {
		const normalized = toValidationDocument(createValidationPayload({
			settings: {
				canSign: true,
				canRequestSign: false,
				phoneNumber: '5551',
				hasSignatureFile: true,
				needIdentificationDocuments: false,
				identificationDocumentsWaitingApproval: false,
				isApprover: true,
			},
		}))

		expect(normalized).not.toBeNull()
		expect(normalized?.settings).toEqual(expect.objectContaining({ isApprover: true }))
	})

	it('rejects settings when isApprover has invalid type', () => {
		expect(toValidationDocument(createValidationPayload({
			settings: {
				canSign: true,
				canRequestSign: false,
				phoneNumber: '5551',
				hasSignatureFile: true,
				needIdentificationDocuments: false,
				identificationDocumentsWaitingApproval: false,
				isApprover: 'yes',
			},
		}))).toBeNull()
	})

	it.each([
		MODIFICATION_UNMODIFIED,
		MODIFICATION_ALLOWED,
		MODIFICATION_VIOLATION,
	])('accepts signer modification validation with allowed status %s', (status) => {
		const normalized = toValidationDocument(createValidationPayload({
			signers: [createSigner({
				modification_validation: { status, valid: status !== MODIFICATION_VIOLATION },
			})],
		}))

		expect(normalized).not.toBeNull()
	})

	it('rejects signer modification validation with unknown status', () => {
		expect(toValidationDocument(createValidationPayload({
			signers: [createSigner({ modification_validation: { status: 42, valid: false } })],
		}))).toBeNull()
	})

	it('narrows loaded document types by nodeType', () => {
		const envelope = toValidationDocument(createValidationPayload({ nodeType: 'envelope' }))
		const file = toValidationDocument(createValidationPayload({ nodeType: 'file' }))

		expect(isLoadedValidationEnvelopeDocument(envelope)).toBe(true)
		expect(isLoadedValidationFileDocument(envelope)).toBe(false)
		expect(isLoadedValidationFileDocument(file)).toBe(true)
		expect(isLoadedValidationEnvelopeDocument(file)).toBe(false)
		expect(isLoadedValidationEnvelopeDocument(null)).toBe(false)
		expect(isLoadedValidationFileDocument(null)).toBe(false)
	})

	it('accepts requested_by.displayName as null (missing profile info)', () => {
		// OpenAPI contract allows requested_by.displayName to be null
		// when requester profile info is not available
		const payload = createValidationPayload({
			requested_by: { userId: 'creator-user', displayName: null },
		})

		const normalized = toValidationDocument(payload)

		expect(normalized).not.toBeNull()
		expect(normalized?.requested_by).toEqual({
			userId: 'creator-user',
			displayName: null,
		})
	})

	it('rejects requested_by when displayName is neither string nor null', () => {
		const payload = createValidationPayload({
			requested_by: { userId: 'creator-user', displayName: 123 },
		})

		expect(toValidationDocument(payload)).toBeNull()
	})

	it('rejects requested_by when displayName is missing', () => {
		const payload = createValidationPayload({
			requested_by: { userId: 'creator-user' },
		})

		expect(toValidationDocument(payload)).toBeNull()
	})
})
