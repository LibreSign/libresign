/*
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useSignStore } from '../../store/sign.js'
import { FILE_STATUS } from '../../constants.js'

type SignStore = ReturnType<typeof useSignStore>
type SignDocument = NonNullable<SignStore['document']>

const createDocument = (overrides: Partial<SignDocument> = {}): SignDocument => ({
	id: 1,
	name: 'test.pdf',
	description: '',
	status: FILE_STATUS.DRAFT,
	statusText: 'Draft',
	url: '/apps/libresign/f/1',
	nodeId: 1,
	nodeType: 'file',
	uuid: 'uuid-1',
	signers: [],
	visibleElements: [],
	...overrides,
})

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path, params) => {
		let url = `/ocs/v2.php/apps/libresign${path}`
		if (params) {
			Object.keys(params).forEach(key => {
				url = url.replace(`{${key}}`, params[key])
			})
		}
		return url
	}),
}))

vi.mock('@nextcloud/initial-state', () => {
	const loadState = vi.fn((app, key, defaultValue) => defaultValue)
	return {
		loadState,
	}
})

vi.mock('@nextcloud/axios')

vi.mock('../../store/files.js', () => {
	const filesInstance = {
		addFile: vi.fn(),
		selectFile: vi.fn(),
	}
	return {
		useFilesStore: vi.fn(() => filesInstance),
	}
})

vi.mock('../../store/sidebar.js', () => {
	const sidebarInstance = {
		activeSignTab: vi.fn(),
		setActiveTab: vi.fn(),
	}
	return {
		useSidebarStore: vi.fn(() => sidebarInstance),
	}
})

vi.mock('../../store/signMethods.js', () => {
	const signMethodsInstance = {
		settings: {},
	}
	return {
		useSignMethodsStore: vi.fn(() => signMethodsInstance),
	}
})

vi.mock('../../store/identificationDocument.js', () => {
	const identificationDocumentInstance = {
		isDocumentPending: vi.fn(() => false),
	}
	return {
		useIdentificationDocumentStore: vi.fn(() => identificationDocumentInstance),
	}
})

describe('useSignStore', () => {
	beforeEach(async () => {
		setActivePinia(createPinia())
	})

	describe('pendingAction', () => {
		it('initializes pendingAction as null', () => {
			const store = useSignStore()
			expect(store.pendingAction).toBe(null)
		})

		it('sets pendingAction when queueAction is called', () => {
			const store = useSignStore()
			store.queueAction('sign')
			expect(store.pendingAction).toBe('sign')
		})

		it('clears pendingAction when clearPendingAction is called', () => {
			const store = useSignStore()
			store.queueAction('sign')
			store.clearPendingAction()
			expect(store.pendingAction).toBe(null)
		})

		it('allows queuing different action types', () => {
			const store = useSignStore()

			store.queueAction('sign')
			expect(store.pendingAction).toBe('sign')

			store.queueAction('createSignature')
			expect(store.pendingAction).toBe('createSignature')

			store.queueAction('createPassword')
			expect(store.pendingAction).toBe('createPassword')
		})
	})

	describe('ableToSign getter', () => {
		it('returns false when document status is not ABLE_TO_SIGN or PARTIAL_SIGNED', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.DRAFT,
				signers: [{ me: true, status: 1 }],
				settings: { canSign: true },
			})
			expect(store.ableToSign).toBe(false)
		})

		it('returns true when document status is ABLE_TO_SIGN and the backend allows signing', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ me: true, status: 1 }],
				settings: { canSign: true },
			})
			expect(store.ableToSign).toBe(true)
		})

		it('returns true when document status is PARTIAL_SIGNED and the backend allows signing', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.PARTIAL_SIGNED,
				signers: [{ me: true, status: 1 }],
				settings: { canSign: true },
			})
			expect(store.ableToSign).toBe(true)
		})

		it('does not infer signing from the signer status when the backend says it is not their turn', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ me: true, status: 1, displayStatus: 'ready_to_sign' }],
				settings: { canSign: false },
			})
			expect(store.ableToSign).toBe(false)
		})

		it('returns false when the backend does not send canSign', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ me: true, status: 1 }],
			})
			expect(store.ableToSign).toBe(false)
		})

		it.each([
			[true, true],
			[false, false],
		])('follows canSign=%s when the own entry is redacted while a rejection is hidden (#8388)', (canSign, expected) => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [{ me: true, displayStatus: 'not_signed', statusText: 'Not signed' }],
				settings: { canSign },
			})
			expect(store.ableToSign).toBe(expected)
		})

		it('returns false when document is undefined', () => {
			const store = useSignStore()
			store.document = undefined
			expect(store.ableToSign).toBe(false)
		})

		it('returns true for an approver the backend allows to sign', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [],
				settings: { isApprover: true, canSign: true },
			})
			expect(store.ableToSign).toBe(true)
		})

		it('returns false for approver when identification document is pending', async () => {
			const { useIdentificationDocumentStore } = await import('../../store/identificationDocument.js')
			const identificationDocumentStore = useIdentificationDocumentStore() as unknown as {
				isDocumentPending: ReturnType<typeof vi.fn<() => boolean>>
			}
			identificationDocumentStore.isDocumentPending.mockReturnValue(true)

			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				signers: [],
				settings: { isApprover: true, canSign: true },
			})
			expect(store.ableToSign).toBe(false)

			identificationDocumentStore.isDocumentPending.mockReturnValue(false)
		})

		it('returns false for approver when document status is DRAFT', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.DRAFT,
				signers: [],
				settings: { isApprover: true, canSign: true },
			})
			expect(store.ableToSign).toBe(false)
		})
	})

	describe('mounted state', () => {
		it('marks the sign interface as ready when a file is selected for signing', () => {
			const store = useSignStore()

			expect(store.mounted).toBe(false)

			store.setFileToSign(createDocument())

			expect(store.mounted).toBe(true)
		})

		it('clears the mounted state when resetting the sign store', () => {
			const store = useSignStore()

			store.setFileToSign(createDocument())
			store.reset()

			expect(store.mounted).toBe(false)
			expect(store.document).toBeUndefined()
		})
	})

	describe('buildSignUrl', () => {
		it('uses /sign/uuid endpoint when signRequestUuid is provided', () => {
			const store = useSignStore()
			const url = store.buildSignUrl('abc-123-def-456', { documentId: 999 })

			expect(url).toContain('/sign/uuid/abc-123-def-456')
			expect(url).toContain('?async=true')
			expect(url).not.toContain('/sign/file_id/')
		})

		it('uses /sign/file_id endpoint when signRequestUuid is not provided', () => {
			const store = useSignStore()
			const url = store.buildSignUrl(null, { documentId: 271 })

			expect(url).toContain('/sign/file_id/271')
			expect(url).toContain('?async=true')
			expect(url).not.toContain('/sign/uuid/')
		})

		it('uses /sign/file_id endpoint when signRequestUuid is undefined', () => {
			const store = useSignStore()
			const url = store.buildSignUrl(undefined, { documentId: 100 })

			expect(url).toContain('/sign/file_id/100')
			expect(url).toContain('?async=true')
		})

		it('uses /sign/file_id endpoint when signRequestUuid is empty string', () => {
			const store = useSignStore()
			const url = store.buildSignUrl('', { documentId: 42 })

			expect(url).toContain('/sign/file_id/42')
			expect(url).toContain('?async=true')
		})

		it('prioritizes signRequestUuid over documentId when both are provided', () => {
			const store = useSignStore()
			const url = store.buildSignUrl('uuid-from-email', { documentId: 999 })

			// Should use UUID endpoint, not file_id
			expect(url).toContain('/sign/uuid/uuid-from-email')
			expect(url).not.toContain('/sign/file_id/')
		})

		it('handles valid UUID format', () => {
			const store = useSignStore()
			const validUuid = '550e8400-e29b-41d4-a716-446655440000'
			const url = store.buildSignUrl(validUuid, { documentId: 100 })

			expect(url).toContain(`/sign/uuid/${validUuid}`)
		})

		it('appends idDocApproval param when user is approver', () => {
			const store = useSignStore()
			store.document = createDocument({
				uuid: 'approver-file-uuid',
				settings: { isApprover: true },
			})
			const url = store.buildSignUrl('approver-file-uuid', { documentId: 1 })

			expect(url).toContain('&idDocApproval=true')
		})

		it('does not append idDocApproval param for approver signing as regular signer', () => {
			const store = useSignStore()
			store.document = createDocument({
				uuid: 'file-uuid',
				settings: { isApprover: true },
			})
			const url = store.buildSignUrl('sign-request-uuid', { documentId: 1 })

			expect(url).toContain('/sign/uuid/sign-request-uuid')
			expect(url).not.toContain('idDocApproval')
		})

		it('does not append idDocApproval param when user is not approver', () => {
			const store = useSignStore()
			store.document = createDocument({
				settings: { isApprover: false },
			})
			const url = store.buildSignUrl('some-uuid', { documentId: 1 })

			expect(url).not.toContain('idDocApproval')
		})
	})

	describe('buildRequestCodeUrl', () => {
		it('takes the same id-doc approval decision as buildSignUrl for an approver', () => {
			const store = useSignStore()
			store.document = createDocument({
				uuid: 'approver-file-uuid',
				settings: { isApprover: true },
			})

			const url = store.buildRequestCodeUrl('approver-file-uuid')

			expect(url).toContain('/sign/uuid/approver-file-uuid/code')
			expect(url).toContain('?idDocApproval=true')
		})

		it('does not add the id-doc approval context for a signer uuid', () => {
			const store = useSignStore()
			store.document = createDocument({
				uuid: 'file-uuid',
				settings: { isApprover: true },
			})

			const url = store.buildRequestCodeUrl('sign-request-uuid')

			expect(url).toContain('/sign/uuid/sign-request-uuid/code')
			expect(url).not.toContain('idDocApproval')
		})
	})

	describe('getSignatureMethodsForFile', () => {
		it('returns signatureMethods from current user signer', () => {
			const store = useSignStore()
			const file = {
				signers: [{ me: true, signatureMethods: { clickToSign: true } }],
				settings: { signatureMethods: { emailToken: true } },
			}
			expect(store.getSignatureMethodsForFile(file)).toEqual({ clickToSign: true })
		})

		it('falls back to file.settings.signatureMethods when no signer with me: true', () => {
			const store = useSignStore()
			const file = {
				signers: [{ me: false, signatureMethods: { clickToSign: true } }],
				settings: { signatureMethods: { emailToken: true } },
			}
			expect(store.getSignatureMethodsForFile(file)).toEqual({ emailToken: true })
		})

		it('returns empty object when no signer and no settings', () => {
			const store = useSignStore()
			const file = {
				signers: [],
			}
			expect(store.getSignatureMethodsForFile(file)).toEqual({})
		})
	})

	describe('sign response parsing', () => {
		it('returns signingInProgress when job status matches', () => {
			const store = useSignStore()
			const result = store.parseSignResponse({
				ocs: { data: { job: { status: 'SIGNING_IN_PROGRESS' } } },
			})

			expect(result.status).toBe('signingInProgress')
		})

		it('returns signed when action is signed', () => {
			const store = useSignStore()
			const result = store.parseSignResponse({
				ocs: { data: { action: 3500 } },
			})

			expect(result.status).toBe('signed')
		})

		it('returns unknown for other responses', () => {
			const store = useSignStore()
			const result = store.parseSignResponse({
				ocs: { data: { action: 1234 } },
			})

			expect(result.status).toBe('unknown')
		})
	})

	describe('sign error parsing', () => {
		it('returns missingCertification when action indicates it', () => {
			const store = useSignStore()
			const error = {
				response: { data: { ocs: { data: { action: 4000, errors: ['err'] } } } },
			}

			const result = store.parseSignError(error)

			expect(result.type).toBe('missingCertification')
			expect(result.errors).toEqual(['err'])
		})

		it('returns signError for other actions', () => {
			const store = useSignStore()
			const error = {
				response: { data: { ocs: { data: { action: 123, errors: ['err'] } } } },
			}

			const result = store.parseSignError(error)

			expect(result.type).toBe('signError')
			expect(result.errors).toEqual(['err'])
		})

		it('returns signError for certificate validation errors and preserves API message', () => {
			const store = useSignStore()
			const apiErrors = [{ message: 'Certificate has been revoked', code: 422 }]
			const error = {
				response: { data: { ocs: { data: { errors: apiErrors } } } },
			}

			const result = store.parseSignError(error)

			expect(result.type).toBe('signError')
			expect(result.action).toBeUndefined()
			expect(result.errors).toEqual(apiErrors)
		})
	})

	describe('setFileToSign', () => {
		it('clears errors when setting file', () => {
			const store = useSignStore()
			store.errors = [{ code: 'TEST_ERROR', message: 'Test' }]

			store.setFileToSign(createDocument({ signatureMethods: {} }))

			expect(store.errors).toEqual([])
		})

		it('updates document reference', () => {
			const store = useSignStore()
			const file = createDocument({ signatureMethods: {} })

			store.setFileToSign(file)

			expect(store.document!.id).toBe(1)
			expect(store.document!.name).toBe('test.pdf')
		})

		it('extracts signer methods for current user', async () => {
			const { useSignMethodsStore } = await import('../../store/signMethods.js')
			const signMethodsStore = useSignMethodsStore()
			const store = useSignStore()

			const file = createDocument({
				signers: [{
					me: true,
					signatureMethods: {
						emailToken: {
							label: '',
							identifyMethod: 'email',
							needCode: true,
							hasConfirmCode: false,
							blurredEmail: '',
							hashOfEmail: '',
						},
						password: {
							label: '',
							name: 'password',
							hasSignatureFile: false,
						},
					},
				}],
			})

			store.setFileToSign(file)

			expect(signMethodsStore.settings).toEqual({
				emailToken: {
					label: '',
					identifyMethod: 'email',
					needCode: true,
					hasConfirmCode: false,
					blurredEmail: '',
					hashOfEmail: '',
				},
				password: {
					label: '',
					name: 'password',
					hasSignatureFile: false,
				},
			})
		})

		it('activates sign tab in sidebar', async () => {
			const { useSidebarStore } = await import('../../store/sidebar.js')
			const sidebarStore = useSidebarStore()
			const store = useSignStore()

			store.setFileToSign(createDocument({ signatureMethods: {} }))

			expect(sidebarStore.activeSignTab).toHaveBeenCalled()
		})

		it('handles file with no signer methods', () => {
			const store = useSignStore()

			store.setFileToSign(createDocument())

			expect(store.document!.id).toBe(1)
		})

		it('calls reset when file is null', () => {
			const store = useSignStore()
			const spy = vi.spyOn(store, 'reset')

			store.setFileToSign(null)

			expect(spy).toHaveBeenCalled()
		})

		it('calls reset when file is undefined', () => {
			const store = useSignStore()
			const spy = vi.spyOn(store, 'reset')

			store.setFileToSign(undefined)

			expect(spy).toHaveBeenCalled()
		})
	})

	describe('reset', () => {
		it('clears document when resetting', () => {
			const store = useSignStore()
			store.document = createDocument({
				id: 999,
				name: 'some-file.pdf',
				signers: [{ me: true }],
			})

			store.reset()

			expect(store.document).toBeUndefined()
		})

		it('clears errors when resetting', () => {
			const store = useSignStore()
			store.errors = [{ code: 'ERROR' }]

			store.reset()

			expect(store.errors).toEqual([])
		})

		it('clears sidebar tab when resetting', async () => {
			const { useSidebarStore } = await import('../../store/sidebar.js')
			const sidebarStore = useSidebarStore()
			const store = useSignStore()

			store.reset()

			expect(sidebarStore.setActiveTab).toHaveBeenCalled()
		})

		it('removes the previous document reference entirely', () => {
			const store = useSignStore()
			store.document = createDocument({
				id: 1,
				name: 'file.pdf',
				description: 'desc',
				status: FILE_STATUS.SIGNED,
				statusText: 'Assinado',
				url: 'http://example.com',
				nodeId: 123,
				nodeType: 'file',
				uuid: 'uuid-123',
				signers: [{ me: true }],
				visibleElements: [{ elementId: 1 }],
			})

			store.reset()

			expect(store.document).toBeUndefined()
		})
	})

	describe('submitSignature', () => {
		beforeEach(() => {
			vi.clearAllMocks()
		})

		it('makes POST request to correct URL with uuid', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()

			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: { action: 3500 } } },
			})

			const payload = { signature: 'base64data' }
			await store.submitSignature(payload, 'uuid-123')

			expect(axiosPost).toHaveBeenCalledWith(
				expect.stringContaining('/sign/uuid/uuid-123'),
				payload,
			)
		})

		it('makes POST request to correct URL with file_id', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()

			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: { action: 3500 } } },
			})

			const payload = { signature: 'base64data' }
			await store.submitSignature(payload, null, { documentId: 999 })

			expect(axiosPost).toHaveBeenCalledWith(
				expect.stringContaining('/sign/file_id/999'),
				payload,
			)
		})

		it('returns parsed sign response on success', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()

			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: { action: 3500 } } },
			})

			const result = await store.submitSignature({}, 'uuid-123')

			expect(result.status).toBe('signed')
		})

		it('throws parsed error on failure', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()

			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockRejectedValue({
				response: {
					data: {
						ocs: { data: { action: 4000, errors: ['No certificate'] } },
					},
				},
			})

			await expect(store.submitSignature({}, 'uuid-123')).rejects.toMatchObject({
				type: 'missingCertification',
			})
		})

		it('preserves response data on success', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()

			const responseData = { action: 3500, jobId: '123' }
			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: responseData } },
			})

			const result = await store.submitSignature({}, 'uuid-123')

			expect(result.data).toEqual(responseData)
		})
	})

	describe('buildRejectUrl', () => {
		it('uses /sign/uuid/{uuid}/reject when signRequestUuid is provided', () => {
			const store = useSignStore()
			const url = store.buildRejectUrl('abc-123-def-456', { documentId: 999 })

			expect(url).toContain('/api/v1/sign/uuid/abc-123-def-456/reject')
			expect(url).not.toContain('/sign/file_id/')
		})

		it('uses /sign/file_id/{fileId}/reject when signRequestUuid is absent', () => {
			const store = useSignStore()
			const url = store.buildRejectUrl(null, { documentId: 271 })

			expect(url).toContain('/api/v1/sign/file_id/271/reject')
			expect(url).not.toContain('/sign/uuid/')
		})

		it('falls back to document.id when documentId option is omitted', () => {
			const store = useSignStore()
			store.document = createDocument({ id: 512 })
			const url = store.buildRejectUrl(undefined)

			expect(url).toContain('/api/v1/sign/file_id/512/reject')
		})
	})

	describe('submitRejection', () => {
		beforeEach(() => {
			vi.clearAllMocks()
		})

		it('posts rejection payload to uuid endpoint and returns backend response', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()
			const responseData = {
				message: 'Signature request rejected.',
				signRequestId: 42,
				status: FILE_STATUS.CANCELED,
				statusText: 'Canceled',
				rejectedAt: '2026-12-02T12:00:00+00:00',
				workflowCanceled: true,
			}
			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: responseData } },
			})

			const payload = { comment: 'Wrong terms', privateComment: true }
			const result = await store.submitRejection(payload, 'uuid-123')

			expect(axiosPost).toHaveBeenCalledWith(
				expect.stringContaining('/api/v1/sign/uuid/uuid-123/reject'),
				payload,
			)
			expect(result).toEqual(responseData)
		})

		it('posts rejection payload to file_id endpoint when no uuid is provided', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()
			const responseData = {
				message: 'Signature request rejected.',
				signRequestId: 42,
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				rejectedAt: '2026-12-02T12:00:00+00:00',
				workflowCanceled: false,
			}
			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockResolvedValue({
				data: { ocs: { data: responseData } },
			})

			const payload = { comment: '', privateComment: false }
			const result = await store.submitRejection(payload, null, { documentId: 77 })

			expect(axiosPost).toHaveBeenCalledWith(
				expect.stringContaining('/api/v1/sign/file_id/77/reject'),
				payload,
			)
			expect(result).toEqual(responseData)
		})

		it('surfaces backend error message when rejection fails with 422', async () => {
			const { default: axios } = await import('@nextcloud/axios')
			const store = useSignStore()
			const axiosPost = vi.mocked(axios.post)
			axiosPost.mockRejectedValue({
				response: {
					status: 422,
					data: {
						ocs: {
							data: {
								message: 'A rejection comment is required.',
							},
						},
					},
				},
			})

			await expect(store.submitRejection({ comment: '', privateComment: false }, 'uuid-123'))
				.rejects.toMatchObject({
					type: 'rejectError',
					status: 422,
					message: 'A rejection comment is required.',
				})
		})
	})

	describe('applyRejectionOutcome', () => {
		it('marks document canceled and disables signing when backend reports workflowCanceled true', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				signers: [
					{ me: true, signRequestId: 10, status: 1, displayStatus: 'ready_to_sign' },
					{ me: false, signRequestId: 11, status: 1, displayStatus: 'ready_to_sign' },
				],
				settings: { canSign: true },
			})

			store.applyRejectionOutcome({
				message: 'Signature request rejected.',
				signRequestId: 10,
				status: 6,
				statusText: 'Rejected',
				workflowCanceled: true,
			})

			expect(store.document.status).toBe(FILE_STATUS.CANCELED)
			expect(store.document.statusText).toBe('Canceled')
			expect(store.document.settings?.canSign).toBe(false)
			expect(store.document.canSign).toBe(false)
			expect(store.ableToSign).toBe(false)
			expect(store.document.signers?.[0]?.displayStatus).toBe('rejected')
			expect(store.document.signers?.[0]?.statusText).toBe('Rejected')
			expect(store.document.signers?.[1]?.displayStatus).toBe('ready_to_sign')
		})

		it('keeps document active while disabling current signer actions when backend reports workflowCanceled false', () => {
			const store = useSignStore()
			store.document = createDocument({
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				signers: [
					{ me: true, signRequestId: 10, status: 1, displayStatus: 'ready_to_sign' },
				],
				settings: { canSign: true },
			})

			store.applyRejectionOutcome({
				message: 'Signature request rejected.',
				signRequestId: 10,
				status: FILE_STATUS.ABLE_TO_SIGN,
				statusText: 'Ready to sign',
				workflowCanceled: false,
			})

			expect(store.document.status).toBe(FILE_STATUS.ABLE_TO_SIGN)
			expect(store.document.statusText).toBe('Ready to sign')
			expect(store.document.settings?.canSign).toBe(false)
			expect(store.document.canSign).toBe(false)
			expect(store.ableToSign).toBe(false)
			expect(store.document.signers?.[0]?.displayStatus).toBe('rejected')
		})
	})

	describe('initFromState', () => {
		beforeEach(async () => {
			const { loadState } = await import('@nextcloud/initial-state')
			vi.mocked(loadState).mockReset()
			vi.mocked(loadState).mockImplementation(<T>(_app: string, key: string, defaultValue: T): T => {
				const values: Record<string, unknown> = {
					errors: [{ code: 'TEST' }],
					id: 100,
					filename: 'test.pdf',
					status: FILE_STATUS.ABLE_TO_SIGN,
					signers: [{ me: true }],
					canSign: true,
					metadata: {
						policy_snapshot: {
							rejection_enabled: { effectiveValue: true },
							rejection_comment_mode: { effectiveValue: 'required' },
						},
					},
				}
				if (Object.hasOwn(values, key)) {
					return values[key] as T
				}
				return defaultValue
			})
		})

		it('loads state from nextcloud initial state', async () => {
			const store = useSignStore()

			await store.initFromState()

			// Note: errors are cleared by setFileToSign() called within initFromState()
			expect(store.errors).toHaveLength(0)
			expect(store.document!.id).toBe(100)
			expect(store.document!.name).toBe('test.pdf')
		})

		it('lets the external signer sign when the page says it is their turn', async () => {
			const store = useSignStore()

			await store.initFromState()

			expect(store.document!.settings).toEqual({ canSign: true })
			expect(store.ableToSign).toBe(true)
			expect(store.document!.metadata).toEqual({
				policy_snapshot: {
					rejection_enabled: { effectiveValue: true },
					rejection_comment_mode: { effectiveValue: 'required' },
				},
			})
		})

		it('adds file to files store', async () => {
			const { useFilesStore } = await import('../../store/files.js')
			const filesStore = useFilesStore()
			const store = useSignStore()

			await store.initFromState()

			expect(filesStore.addFile).toHaveBeenCalled()
		})

		it('selects file in files store', async () => {
			const { useFilesStore } = await import('../../store/files.js')
			const filesStore = useFilesStore()
			const store = useSignStore()

			await store.initFromState()

			expect(filesStore.selectFile).toHaveBeenCalled()
		})

		it('activates sign tab', async () => {
			const { useSidebarStore } = await import('../../store/sidebar.js')
			const sidebarStore = useSidebarStore()
			const store = useSignStore()

			await store.initFromState()

			expect(sidebarStore.activeSignTab).toHaveBeenCalled()
		})
	})
})
