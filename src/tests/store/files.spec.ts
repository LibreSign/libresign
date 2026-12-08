/*
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { interpolateL10n } from '../testHelpers/l10n.js'
import type { Mock } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import { emit } from '@nextcloud/event-bus'
import { generateOCSResponse } from '../test-helpers.ts'
import { usePoliciesStore } from '../../store/policies.ts'
import type * as filesModule from '../../store/files.js'

type AxiosMock = Mock & {
	get: Mock
	post: Mock
	delete: Mock
	patch: Mock
}

type TranslationParams = {
	name?: string
	date?: string
}

type IdentifyMethodName = 'account' | 'email' | 'signal' | 'sms' | 'telegram' | 'whatsapp' | 'xmpp'

type Signer = {
	email: string
	identifyMethods?: Array<{ method: IdentifyMethodName, value: string, requirement: 'required' | 'optional' }>
	localKey?: string
	signRequestId?: number
}

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n({
	t: (_app: string, msg: string, params?: TranslationParams) => interpolateL10n(msg, params),
}))

// Mock @nextcloud/logger to avoid import-time errors
vi.mock('@nextcloud/logger', () => ({
	getLogger: vi.fn(() => ({
		error: vi.fn(),
		warn: vi.fn(),
		info: vi.fn(),
		debug: vi.fn(),
	})),
	getLoggerBuilder: vi.fn(() => ({
		setApp: vi.fn().mockReturnThis(),
		detectUser: vi.fn().mockReturnThis(),
		build: vi.fn(() => ({
			error: vi.fn(),
			warn: vi.fn(),
			info: vi.fn(),
			debug: vi.fn(),
		})),
	})),
}))

vi.mock('@nextcloud/axios', () => {
	const axiosInstanceMock = Object.assign(vi.fn(), {
		get: vi.fn(),
		post: vi.fn(),
		delete: vi.fn(),
		patch: vi.fn(),
	})
	return {
		default: axiosInstanceMock,
	}
})

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string, params?: Record<string, string>) => (
		`/ocs/v2.php${path.replace(/{(\w+)}/g, (_match: string, key: string) => params?.[key] ?? '')}`
	)),
}))

vi.mock('vue', async () => {
	const actual = await vi.importActual('vue')
	return {
		...actual,
		default: {
			...(actual.default ?? {}),
			del: vi.fn((obj: Record<string, unknown>, key: string) => { delete obj[key] }),
			set: vi.fn((obj: Record<string, unknown>, key: string, value: unknown) => { obj[key] = value }),
		},
	}
})

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((app, key, defaultValue) => defaultValue),
}))

vi.mock('@nextcloud/event-bus', () => ({
	emit: vi.fn(),
	subscribe: vi.fn(),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: vi.fn(() => ({
		uid: 'testuser',
		displayName: 'Test User',
		email: 'test@example.com',
	})),
}))

vi.mock('@nextcloud/moment', () => ({
	default: vi.fn(() => ({
		fromNow: () => '2 days ago',
		format: () => 'January 1, 2026 10:00 AM',
	})),
}))

vi.mock('../../store/filesSorting.js', () => ({
	useFilesSortingStore: vi.fn(() => ({ sortedFiles: [] })),
}))

vi.mock('../../store/filters.js', () => ({
	useFiltersStore: vi.fn(() => ({
		filterStatusArray: [],
		filterModifiedRange: null,
		filter_modified: '',
		filter_status: '',
	})),
}))

vi.mock('../../store/identificationDocument.js', () => ({
	useIdentificationDocumentStore: vi.fn(() => ({ documents: [] })),
}))

vi.mock('../../store/sidebar.js', () => ({
	useSidebarStore: vi.fn(() => ({ hideSidebar: vi.fn() })),
}))

vi.mock('../../store/sign.js', () => ({
	useSignStore: vi.fn(() => ({ signData: {} })),
}))

describe('files store - critical business rules', () => {
	const axiosMock = axios as unknown as AxiosMock
	let useFilesStore: typeof filesModule.useFilesStore

	beforeAll(async () => {
		const module = await import('../../store/files.js')
		useFilesStore = module.useFilesStore
	})

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.clearAllMocks()
		axiosMock.get.mockResolvedValue(generateOCSResponse({ payload: null }))
	})

	describe('RULE: removing selected file clears selection', () => {
		it('removing selected file resets selectedFileId', () => {
			const store = useFilesStore()
			store.files[123] = { id: 123, name: 'test.pdf' }
			store.selectedFileId = 123

			store.removeFileById(123)

			expect(store.selectedFileId).toBe(0)
		})

		it('selectFile without arguments resets to 0 (deselection)', () => {
			const store = useFilesStore()
			store.selectedFileId = 123

			store.selectFile()

			expect(store.selectedFileId).toBe(0)
		})

		it('selectFile with fileId sets the file', () => {
			const store = useFilesStore()
			store.selectedFileId = 0

			store.selectFile(456)

			expect(store.selectedFileId).toBe(456)
		})

		it('selectFile with 0 is treated as deselection', () => {
			const store = useFilesStore()
			store.selectedFileId = 789

			store.selectFile(0)

			expect(store.selectedFileId).toBe(0)
		})
	})

	describe('RULE: file settings are merged, not replaced', () => {
		it('updating a file preserves previous settings', async () => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				settings: { allowEdit: true, requireAuth: false },
			}

			await store.addFile({
				id: 123,
				signers: [],
				settings: { requireAuth: true, newSetting: 'value' },
			})

			expect(store.files[123].settings).toEqual({
				allowEdit: true,
				requireAuth: true,
				newSetting: 'value',
			})
		})

		it('discards stale request draft when server returns signed status', async () => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				status: 1,
				name: 'contract.pdf',
				signers: [{ me: true, signed: [] }],
			}
			store.selectedFileId = 123

			const editableFile = store.getEditableFile()
			editableFile.status = 1
			editableFile.statusText = 'Ready to sign'

			await store.addFile({
				id: 123,
				status: 3,
				statusText: 'Signed',
				name: 'contract.pdf',
				signers: [{ me: true, signed: '2026-03-17 10:00:00' }],
			})

			expect(store.files[123].status).toBe(3)
			expect(store.files[123].statusText).toBe('Signed')
		})
		it('returns the authoritative server detail even when a local draft exists', async () => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				uuid: 'file-uuid',
				status: 1,
				name: 'contract.pdf',
				signers: [],
			}
			store.selectedFileId = 123

			const editableFile = store.getEditableFile()
			editableFile.signers = []

			axiosMock.get.mockResolvedValue(generateOCSResponse({
				payload: {
					id: 123,
					uuid: 'file-uuid',
					status: 1,
					name: 'contract.pdf',
					settings: { isApprover: true },
					signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
				},
			}))

			const detailedFile = await store.fetchFileDetail({ fileId: 123, force: true })

			expect(detailedFile?.uuid).toBe('file-uuid')
			expect(detailedFile?.signers?.[0]?.sign_request_uuid).toBe('sign-request-uuid')
		})
	})

	describe('RULE: validation refreshes authorization after a signing request activates', () => {
		it.each([
			{ listCanSign: false, detailCanSign: true },
			{ listCanSign: true, detailCanSign: false },
		])('overrides a stale list permission from $listCanSign to $detailCanSign', async ({ listCanSign, detailCanSign }) => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				uuid: 'file-uuid',
				status: 1,
				canSign: listCanSign,
				signers: [{ me: true, sign_request_uuid: 'current-signer-uuid', status: 1 }],
			}
			store.selectedFileId = 123
			axiosMock.get.mockResolvedValue(generateOCSResponse({
				payload: {
					id: 123,
					uuid: 'file-uuid',
					status: 1,
					settings: { canSign: detailCanSign },
					signers: [{ me: true, sign_request_uuid: 'current-signer-uuid', status: 1 }],
				},
			}))
			const detailed = await store.fetchFileDetail({ fileId: 123, force: true })
			expect(detailed?.canSign).toBe(detailCanSign)
			expect(store.canSign()).toBe(detailCanSign)
		})
	})

	describe('RULE: activating an existing request reloads signing authorization', () => {
		it.each([
			{ granted: true },
			{ granted: false },
		])('uses validated canSign=$granted instead of an earlier draft permission', async ({ granted }) => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				uuid: 'file-uuid',
				name: 'contract.pdf',
				status: 0,
				canSign: false,
				signers: [{ identifyMethods: [{ method: 'account', value: 'testuser', requirement: 'required' }] }],
			}
			store.selectedFileId = 123
			axiosMock.mockResolvedValue({
				data: { ocs: { data: {
					id: 123, uuid: 'file-uuid', status: 1,
					signers: [{ status: 1, identifyMethods: [{ method: 'account', value: 'testuser', requirement: 'required' }] }],
				} } },
			})
			axiosMock.get.mockResolvedValue(generateOCSResponse({
				payload: {
					id: 123, uuid: 'file-uuid', status: 1,
					settings: { canSign: granted },
					signers: [{ me: granted, status: 1, sign_request_uuid: 'signer-uuid' }],
				},
			}))

			await store.saveOrUpdateSignatureRequest({ status: 1 })

			expect(axiosMock.get).toHaveBeenCalledWith(
				expect.stringContaining('/file/validate/file_id/123'),
				expect.objectContaining({ params: expect.objectContaining({ showValidateFile: false }) }),
			)
			expect(store.getFile()?.canSign).toBe(granted)
			expect(store.canSign()).toBe(granted)
		})

		it('does not resubmit an activated request if authorization refresh fails', async () => {
			const store = useFilesStore()
			store.files[123] = {
				id: 123,
				uuid: 'file-uuid',
				name: 'contract.pdf',
				status: 0,
				canSign: false,
				signers: [{ identifyMethods: [{ method: 'account', value: 'testuser', requirement: 'required' }] }],
			}
			store.selectedFileId = 123
			axiosMock.mockResolvedValue({
				data: { ocs: { data: {
					id: 123, uuid: 'file-uuid', status: 1,
					signers: [{ status: 1, identifyMethods: [{ method: 'account', value: 'testuser', requirement: 'required' }] }],
				} } },
			})
			axiosMock.get.mockRejectedValue(new Error('Authorization detail temporarily unavailable'))

			const result = await store.saveOrUpdateSignatureRequest({ status: 1 })

			expect(result).toMatchObject({ id: 123, status: 1 })
			expect(axiosMock).toHaveBeenCalledTimes(1)
			expect(axiosMock.get).toHaveBeenCalledTimes(1)
			expect(store.canSign()).toBe(false)
		})

		it('does not refresh an active request when saving a draft', async () => {
			const store = useFilesStore()
			store.files[123] = { id: 123, status: 0, signers: [] }
			store.selectedFileId = 123
			axiosMock.mockResolvedValue({ data: { ocs: { data: { id: 123, status: 0, signers: [] } } } })

			await store.saveOrUpdateSignatureRequest({ status: 0 })

			expect(axiosMock.get).not.toHaveBeenCalled()
		})
	})

	describe('RULE: the detail reload is the source of the policy snapshot freeze', () => {
		it('replaces the flag loaded with the list', async () => {
			const store = useFilesStore()
			store.files[123] = { id: 123, status: 0, policySnapshotFrozen: false }
			axiosMock.get.mockResolvedValue(generateOCSResponse({
				payload: { id: 123, status: 1, policySnapshotFrozen: true },
			}))

			const detailedFile = await store.fetchFileDetail({ fileId: 123, force: true })

			expect(detailedFile?.policySnapshotFrozen).toBe(true)
		})

		it('does not keep the flag loaded with the list when the detail omits it', async () => {
			const store = useFilesStore()
			store.files[123] = { id: 123, status: 1, policySnapshotFrozen: true }
			axiosMock.get.mockResolvedValue(generateOCSResponse({
				payload: { id: 123, status: 1 },
			}))

			const detailedFile = await store.fetchFileDetail({ fileId: 123, force: true })

			expect(detailedFile?.policySnapshotFrozen).toBeUndefined()
		})
	})

	describe('RULE: envelope filesCount reflects file operations', () => {
		it('adding files increments envelope filesCount', async () => {
			const store = useFilesStore()
			store.selectedFileId = 100
			store.files[100] = { id: 100, filesCount: 2 }

			axiosMock.post.mockResolvedValue(generateOCSResponse({
				payload: { filesCount: 5 },
			}))

			await store.addFilesToEnvelope('uuid', new FormData())

			expect(store.files[100].filesCount).toBe(5)
		})

		it('removing files decrements filesCount correctly', async () => {
			const store = useFilesStore()
			store.selectedFileId = 100
			store.files[100] = { id: 100, filesCount: 5 }

			axiosMock.delete.mockResolvedValue({})

			await store.removeFilesFromEnvelope([1, 2, 3])

			expect(store.files[100].filesCount).toBe(2) // 5 - 3 = 2
		})

		it('filesCount never goes negative', async () => {
			const store = useFilesStore()
			store.selectedFileId = 100
			store.files[100] = { id: 100, filesCount: 1 }

			axiosMock.delete.mockResolvedValue({})

			await store.removeFilesFromEnvelope([1, 2, 3, 4, 5])

			expect(store.files[100].filesCount).toBe(0) // Math.max(0, 1 - 5)
		})
	})

	describe('RULE: upload cancellation has special handling', () => {
		it('ERR_CANCELED returns a specific message', async () => {
			const store = useFilesStore()

			const error = new Error('Cancelled') as Error & { code?: string }
			error.code = 'ERR_CANCELED'
			axiosMock.post.mockRejectedValue(error)

			const result = await store.addFilesToEnvelope('uuid', new FormData())

			expect(result.success).toBe(false)
			expect(result.message).toBe('Upload cancelled')
		})
	})

	describe('RULE: signing order affects signing permission', () => {
		it('in ordered flow, signer with higher order cannot sign', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'file-uuid',
				status: 1,
				signatureFlow: 'ordered_numeric',
				signers: [
					{ me: false, signingOrder: 1, signed: [] },
					{ me: true, signingOrder: 2, signed: [], sign_request_uuid: 'sign-request-uuid' },
				],
			}

			expect(store.canSign()).toBe(false)
		})

		it('in ordered flow, signer with lowest pending order can sign', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'file-uuid',
				status: 1,
				signatureFlow: 'ordered_numeric',
				signers: [
					{ me: false, signingOrder: 1, signed: ['signed'] },
					{ me: true, signingOrder: 2, signed: [], sign_request_uuid: 'sign-request-uuid' },
				],
			}

			expect(store.canSign()).toBe(true)
		})

		it('in parallel flow, order does not block signing', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'file-uuid',
				status: 1,
				signatureFlow: 'parallel',
				signers: [
					{ me: false, signingOrder: 1, signed: [] },
					{ me: true, signingOrder: 2, signed: [], sign_request_uuid: 'sign-request-uuid' },
				],
			}

			expect(store.canSign()).toBe(true)
		})

		it('in none flow, signing keeps parallel behavior', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'file-uuid',
				status: 1,
				signatureFlow: 'none',
				signers: [
					{ me: false, signingOrder: 1, signed: [] },
					{ me: true, signingOrder: 2, signed: [], sign_request_uuid: 'sign-request-uuid' },
				],
			}

			expect(store.canSign()).toBe(true)
		})

		it('allows signing for approvers when no signer me flag exists but the file uuid is available', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'approver-file-uuid',
				status: 1,
				signatureFlow: 'parallel',
				signers: [
					{ me: false, signingOrder: 1, signed: [] },
				],
				settings: {
					isApprover: true,
				},
			}

			expect(store.canSign()).toBe(true)
		})

		it('blocks signing when there is no current signer and the viewer is not an approver', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'another-file-uuid',
				status: 1,
				signatureFlow: 'parallel',
				signers: [
					{ me: false, signingOrder: 1, signed: [] },
				],
				settings: {
					isApprover: false,
				},
			}

			expect(store.canSign()).toBe(false)
		})
	})

	describe('RULE: adding signers respects document state', () => {
		it('blocks adding signers when original file was deleted', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				metadata: { original_file_deleted: true },
				signers: [],
			}

			expect(store.canAddSigner()).toBe(false)
		})

		it('blocks adding signers when DocMDP forbids changes', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				docmdpLevel: 1,
				signers: [{ me: true }],
				requested_by: { userId: 'testuser' },
			}

			expect(store.isDocMdpNoChangesAllowed()).toBe(true)
			expect(store.canAddSigner()).toBe(false)
		})

		it.each([
			{ level: 1, expected: true },
			{ level: '1', expected: true },
			{ level: 2, expected: false },
			{ level: 3, expected: false },
		])('docmdp level %s controls no-changes rule', ({ level, expected }) => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				docmdpLevel: level,
				signers: [{ me: true }],
			}

			expect(store.isDocMdpNoChangesAllowed()).toBe(expected)
		})

		it('blocks adding signers when document is partially signed', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				status: 2,
				signers: [
					{ signed: ['signature'] },
					{ signed: [] },
				],
				requested_by: { userId: 'testuser' },
			}

			expect(store.canAddSigner()).toBe(false)
		})

		it('allows adding signers when user is requester and no signatures yet', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				signers: [{ signed: [] }],
				requested_by: { userId: 'testuser' },
			}

			expect(store.canAddSigner()).toBe(true)
		})
	})

	describe('RULE: validation permissions based on signature status', () => {
		it('allows validation when document is partially signed', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: ['sig1'] },
					{ signed: [] },
				],
			}

			expect(store.canValidate()).toBe(true)
		})

		it('allows validation when document is fully signed', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: ['sig1'] },
					{ signed: ['sig2'] },
				],
			}

			expect(store.canValidate()).toBe(true)
		})

		it('blocks validation when no signatures present', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: [] },
					{ signed: [] },
				],
			}

			expect(store.canValidate()).toBe(false)
		})
	})

	describe('RULE: save permissions require requisite conditions', () => {
		it('blocks saving when original file deleted', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				signers: [{ signed: [] }],
				metadata: { original_file_deleted: true },
			}

			expect(store.canSave()).toBe(false)
		})

		it('blocks saving when no signers present', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				signers: [],
			}

			expect(store.canSave()).toBe(false)
		})

		it('blocks saving when user cannot create signature requests', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = false
			store.files[1] = {
				id: 1,
				signers: [{ signed: [] }],
			}

			expect(store.canSave()).toBe(false)
		})

		it('blocks saving when document partially signed', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				status: 2,
				signers: [
					{ signed: ['sig'] },
					{ signed: [] },
				],
				requested_by: { userId: 'testuser' },
			}

			expect(store.canSave()).toBe(false)
		})

		it('allows saving when all conditions met', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				signers: [{ signed: [] }],
				requested_by: { userId: 'testuser' },
			}

			expect(store.canSave()).toBe(true)
		})
	})

	describe('RULE: delete permissions based on ownership', () => {
		it('allows deletion when user is requester', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				requested_by: { userId: 'testuser' },
			}

			expect(store.canDelete()).toBe(true)
		})

		it('blocks deletion when user is not requester', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
				requested_by: { userId: 'otheruser' },
			}

			expect(store.canDelete()).toBe(false)
		})

		it('allows deletion when no requester set', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = true
			store.files[1] = {
				id: 1,
			}

			expect(store.canDelete()).toBe(true)
		})

		it('blocks deletion when user cannot create signature requests', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.canRequestSign = false
			store.files[1] = {
				id: 1,
			}

			expect(store.canDelete()).toBe(false)
		})
	})

	describe('RULE: signer operations maintain consistency', () => {
		it('deleting signer updates signing order for remaining signers', async () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signatureFlow: 'ordered_numeric',
				signers: [
					{ localKey: 'draft-1', signingOrder: 1 },
					{ localKey: 'draft-2', signingOrder: 2 },
					{ localKey: 'draft-3', signingOrder: 3 },
				],
			}

			axiosMock.delete.mockResolvedValue({})

			await store.deleteSigner({ localKey: 'draft-2', signingOrder: 2 })

			const remainingSigners = store.files[1].signers! as Array<{ localKey: string, signingOrder: number }>
			expect(remainingSigners).toHaveLength(2)
			const signer = remainingSigners.find((s: { localKey: string }) => s.localKey === 'draft-3')
			expect(signer?.signingOrder).toBe(2)
		})

			it('deleting signer updates signersCount for file list badges', async () => {
				const store = useFilesStore()
				store.selectedFileId = 1
				store.files[1] = {
					id: 1,
					signatureFlow: 'none',
					signersCount: 2,
					signers: [
						{ localKey: 'draft-1' },
						{ localKey: 'draft-2' },
					],
				}

				axiosMock.delete.mockResolvedValue({})

				await store.deleteSigner({ localKey: 'draft-2' })

				expect(store.files[1].signers).toHaveLength(1)
				expect(store.files[1].signersCount).toBe(1)
			})

		it('adding signer assigns next signing order in ordered flow', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signatureFlow: 'ordered_numeric',
				signers: [
					{ localKey: 'draft-1', signingOrder: 1 },
					{ localKey: 'draft-2', signingOrder: 2 },
				],
			}

			const newSigner = { email: 'new@example.com', status: 0, statusText: 'Draft' }
			store.signerUpdate(newSigner)

			const addedSigner = store.files[1].signers!.find((s) => s.email === 'new@example.com')
			expect(addedSigner?.signingOrder).toBe(3)
		})

		it('updating existing signer replaces old signer data', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ email: 'test@example.com', signRequestId: 123, localKey: 'signer:123' },
				],
			}

			const updatedSigner = {
				email: 'updated@example.com',
				signRequestId: 123,
				localKey: 'signer:123',
				statusText: 'Draft',
				description: 'new',
			}
			store.signerUpdate(updatedSigner)

			expect(store.files[1].signers).toHaveLength(1)
			expect(store.files[1].signers![0]!.email).toBe('updated@example.com')
			expect(store.files[1].signers![0]!.description).toBe('new')
		})
	})

	describe('RULE: temporary IDs handled specially', () => {
		it('identifies negative numbers as temporary IDs', () => {
			const store = useFilesStore()
			expect(store.isTemporaryId(-1)).toBe(true)
			expect(store.isTemporaryId(-999)).toBe(true)
		})

		it('does not identify strings as temporary IDs', () => {
			const store = useFilesStore()
			expect(store.isTemporaryId('envelope_123')).toBe(false)
			expect(store.isTemporaryId('envelope_abc')).toBe(false)
		})

		it('does not identify positive numbers as temporary', () => {
			const store = useFilesStore()
			expect(store.isTemporaryId(1)).toBe(false)
			expect(store.isTemporaryId(999)).toBe(false)
		})

		it('does not identify other strings as temporary', () => {
			const store = useFilesStore()
			expect(store.isTemporaryId('file_123')).toBe(false)
			expect(store.isTemporaryId('uuid-123')).toBe(false)
		})
	})

	describe('RULE: file status checks', () => {
		it('identifies document with no signers', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = { id: 1, signers: [] }

			expect(store.hasSigners()).toBe(false)
		})

		it('identifies document with signers', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [{ email: 'test@example.com' }],
			}

			expect(store.hasSigners()).toBe(true)
		})

		it('identifies fully signed document', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: ['sig1'] },
					{ signed: ['sig2'] },
					{ signed: ['sig3'] },
				],
			}

			expect(store.isFullSigned()).toBe(true)
		})

		it('identifies partially signed document', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: ['sig1'] },
					{ signed: [] },
				],
			}

			expect(store.isPartialSigned()).toBe(true)
			expect(store.isFullSigned()).toBe(false)
		})

		it('treats fully signed signers as complete even with unsigned observers', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				signers: [
					{ signed: ['sig1'], participantRole: 'signer' },
					{ signed: [], participantRole: 'observer', status: 4 },
				],
			}

			expect(store.isFullSigned()).toBe(true)
			expect(store.isPartialSigned()).toBe(true)
		})
	})

	describe('RULE: signing permission with deleted file', () => {
		it('blocks signing when original file deleted', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				status: 1,
				signers: [{ me: true, signed: [] }],
				metadata: { original_file_deleted: true },
			}

			expect(store.canSign()).toBe(false)
		})

		it('blocks signing when the current user is only an observer', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				status: 1,
				canSign: true,
				signers: [
					{ me: true, signed: [], participantRole: 'observer', sign_request_uuid: 'observer-uuid' },
					{ me: false, signed: [], participantRole: 'signer', sign_request_uuid: 'signer-uuid' },
				],
			}

			expect(store.isObservingOnly()).toBe(true)
			expect(store.canSign()).toBe(false)
		})
	})

	describe('RULE: rename operations', () => {
		it('successfully updates file name in store', async () => {
			const store = useFilesStore()
			store.files[1] = {
				id: 1,
				uuid: 'test-uuid',
				name: 'old-name.pdf',
			}

			axiosMock.patch.mockResolvedValue({
				data: { ocs: { meta: { status: 'ok' } } },
			})

			const result = await store.rename('test-uuid', 'new-name.pdf')

			expect(result).toBe(true)
			expect(store.files[1].name).toBe('new-name.pdf')
		})

		it('returns false on rename error', async () => {
			const store = useFilesStore()
			const consoleErrorSpy = vi.spyOn(console, 'error').mockImplementation(() => {})

			axiosMock.patch.mockRejectedValue(new Error('Network error'))

			const result = await store.rename('test-uuid', 'new-name.pdf')

			expect(result).toBe(false)
			consoleErrorSpy.mockRestore()
		})
	})

	describe('RULE: multiple file deletion', () => {
		it('deletes multiple files sequentially', async () => {
			const store = useFilesStore()
			store.files[1] = { id: 1, name: 'file1.pdf' }
			store.files[2] = { id: 2, name: 'file2.pdf' }
			store.files[3] = { id: 3, name: 'file3.pdf' }

			axiosMock.delete.mockResolvedValue({})

			await store.deleteMultiple([1, 2, 3], false)

			expect(store.files[1]).toBeUndefined()
			expect(store.files[2]).toBeUndefined()
			expect(store.files[3]).toBeUndefined()
		})

		it('sets loading state during bulk deletion', async () => {
			const store = useFilesStore()
			store.files[1] = { id: 1, name: 'file1.pdf' }
			store.files[2] = { id: 2, name: 'file2.pdf' }

			axiosMock.delete.mockImplementation(() => {
				expect(store.loading).toBe(true)
				return Promise.resolve({})
			})

			await store.deleteMultiple([1, 2], false)

			expect(store.loading).toBe(false)
		})
	})

	describe('RULE: adding local signer keys', () => {
		it('generates localKey for new signer', () => {
			const store = useFilesStore()
			const signer: Signer = { email: 'test@example.com' }

			store.addLocalKeyToSigner(signer)

			expect(signer.localKey).toBeDefined()
			expect(typeof signer.localKey).toBe('string')
		})

		it('uses signRequestId to build localKey when available', () => {
			const store = useFilesStore()
			const signer: Signer = { email: 'test@example.com', signRequestId: 456 }

			store.addLocalKeyToSigner(signer)

			expect(signer.localKey).toBe('signer:456')
		})

		it('preserves existing localKey', () => {
			const store = useFilesStore()
			const signer: Signer = { email: 'test@example.com', localKey: 'existing-key' }

			store.addLocalKeyToSigner(signer)

			expect(signer.localKey).toBe('existing-key')
		})
	})

	describe('RULE: addFile sets localKey on all signers', () => {
		it('sets localKey from signRequestId when present', async () => {
			const store = useFilesStore()
			await store.addFile({ id: 1, signers: [{ email: 'a@example.com', signRequestId: 42 }] })

			expect(store.files[1].signers![0]!.localKey).toBe('signer:42')
		})

		it('generates localKey for new signers without signRequestId', async () => {
			const store = useFilesStore()
			await store.addFile({ id: 1, signers: [{ email: 'b@example.com' }] })

			expect(store.files[1].signers![0]!.localKey).toBeDefined()
			expect(typeof store.files[1].signers![0]!.localKey).toBe('string')
		})

		it('sets localKey on every signer in a multi-signer file', async () => {
			const store = useFilesStore()
			await store.addFile({
				id: 2,
				signers: [
					{ email: 'c@example.com', signRequestId: 10 },
					{ email: 'd@example.com' },
					{ email: 'e@example.com', signRequestId: 20 },
				],
			})

			const signers = store.files[2].signers!
			for (const signer of signers) {
				expect(signer.localKey).toBeDefined()
			}
			expect(signers[0].localKey).toBe('signer:10')
			expect(signers[2].localKey).toBe('signer:20')
		})

		it('hydrates nested child signers and deep-clones metadata in editable draft', async () => {
			const store = useFilesStore()
			const sourceFile = {
				id: 1,
				signers: [{ email: 'parent@example.com', signRequestId: 10 }],
				files: [{
					id: 2,
					metadata: { d: [{ w: 100, h: 200 }] },
					signers: [{ email: 'child@example.com', signRequestId: 20 }],
				}],
			}
			await store.addFile(sourceFile, { detailsLoaded: true })

			store.selectedFileId = 1
			const draft = store.getEditableFile()

			expect(draft.files?.[0]?.signers?.[0]?.localKey).toBe('signer:20')
			if (draft.files?.[0]?.metadata?.d?.[0]) {
				draft.files[0].metadata.d[0].w = 300
			}
			expect(sourceFile.files[0].metadata.d[0].w).toBe(100)
		})
	})

	describe('RULE: file lookup by nodeId', () => {
		it('returns file id when nodeId matches', () => {
			const store = useFilesStore()
			store.files[10] = { id: 10, nodeId: 999 }

			expect(store.getFileIdByNodeId(999)).toBe(10)
			expect(store.getFileIdByNodeId(123)).toBe(null)
		})

		it('selects file when nodeId exists', async () => {
			const store = useFilesStore()
			store.files[10] = { id: 10, nodeId: 111 }

			const result = await store.selectFileByNodeId(111)
			expect(result).toBe(10)
			expect(store.selectedFileId).toBe(10)
		})

		it('does not reuse a temporary ID removed by a forced refresh', async () => {
			const store = useFilesStore()
			store.files[-222] = { id: -222, nodeId: 222, name: 'temporary.pdf' }
			vi.spyOn(store, 'getAllFiles').mockImplementation(async () => {
				delete store.files[-222]
				return {}
			})

			expect(await store.selectFileByNodeId(222)).toBeNull()
			expect(store.selectedFileId).toBe(0)
		})

		it('selects a signed copy whose record retains the original nodeId', async () => {
			const store = useFilesStore()
			const getAllFiles = vi.spyOn(store, 'getAllFiles').mockResolvedValue({
				91: { id: 91, nodeId: 999, name: 'original.pdf', status: 3 },
			})

			expect(await store.selectFileByNodeId(222)).toBe(91)
			expect(getAllFiles).toHaveBeenCalledWith({
				'nodeIds[]': [222],
				force_fetch: true,
			})
			expect(store.selectedFileId).toBe(91)
			expect(store.files[91]).toMatchObject({ id: 91, nodeId: 999, status: 3 })
		})

		it('fetches file when nodeId missing', async () => {
			const store = useFilesStore()
			const addFileSpy = vi.spyOn(store, 'addFile')
			const getAllSpy = vi.spyOn(store, 'getAllFiles').mockResolvedValue({
				10: { id: 10, nodeId: 222, signers: [] },
			})

			const result = await store.selectFileByNodeId(222)

			expect(getAllSpy).toHaveBeenCalledWith({
				'nodeIds[]': [222],
				force_fetch: true,
			})
			expect(addFileSpy).toHaveBeenCalled()
			expect(result).toBe(10)
			expect(store.selectedFileId).toBe(10)
		})
	})

	describe('RULE: file lookup by UUID', () => {
		it('returns file id when uuid matches', () => {
			const store = useFilesStore()
			store.files[10] = { id: 10, uuid: 'abc-123-def' }

			expect(store.getFileIdByUuid('abc-123-def')).toBe(10)
			expect(store.getFileIdByUuid('invalid-uuid')).toBe(null)
		})

		it('selects file when uuid exists', async () => {
			const store = useFilesStore()
			store.files[10] = { id: 10, uuid: 'xyz-789-uvw' }

			const result = await store.selectFileByUuid('xyz-789-uvw')
			expect(result).toBe(10)
			expect(store.selectedFileId).toBe(10)
		})

		it('fetches file when uuid missing', async () => {
			const store = useFilesStore()
			const addFileSpy = vi.spyOn(store, 'addFile')
			const getAllSpy = vi.spyOn(store, 'getAllFiles').mockResolvedValue({
				10: { id: 10, uuid: 'new-uuid-pqr', signers: [] },
			})

			const result = await store.selectFileByUuid('new-uuid-pqr')

			expect(getAllSpy).toHaveBeenCalledWith({
				'uuids[]': ['new-uuid-pqr'],
				force_fetch: true,
			})
			expect(addFileSpy).toHaveBeenCalled()
			expect(result).toBe(10)
			expect(store.selectedFileId).toBe(10)
		})

		it('returns null when uuid not found', async () => {
			const store = useFilesStore()
			vi.spyOn(store, 'getAllFiles').mockResolvedValue({})

			const result = await store.selectFileByUuid('nonexistent-uuid')

			expect(result).toBe(null)
			expect(store.selectedFileId).toBe(0)
		})
	})

	describe('RULE: selected file refresh', () => {
		it('updates selected file when flushed', async () => {
			const store = useFilesStore()
			store.selectedFileId = 10
			store.files[10] = { id: 10, name: 'old' }
			const addFileSpy = vi.spyOn(store, 'addFile')
				axiosMock.get.mockResolvedValue(generateOCSResponse({
					payload: { id: 10, name: 'new', signers: [] },
				}))

			await store.flushSelectedFile()

				expect(axiosMock.get).toHaveBeenCalledOnce()
				expect(addFileSpy).toHaveBeenCalledWith({ id: 10, name: 'new', signers: [] }, { detailsLoaded: true })
		})
	})

	describe('RULE: subtitle formatting', () => {
		it('returns empty subtitle when no selection', () => {
			const store = useFilesStore()
			store.selectedFileId = 0

			expect(store.getSubtitle()).toBe('')
		})

		it('returns formatted subtitle when data present', () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				requested_by: { userId: 'user1' },
				created_at: '2026-01-01T10:00:00Z',
			}

			expect(store.getSubtitle()).toBe('Requested by user1, at January 1, 2026 10:00 AM')
		})
	})

	describe('RULE: upload emits events and stores file', () => {
		it('uploads FormData with multipart headers', async () => {
			const store = useFilesStore()
			const formData = new FormData()
			const addFileSpy = vi.spyOn(store, 'addFile')
			axiosMock.post.mockResolvedValue({
				data: { ocs: { data: { id: 5, nodeId: 9, settings: { path: '/path' }, signers: [] } } },
			})

			const result = await store.upload(formData)

			expect(axiosMock.post).toHaveBeenCalled()
			expect(addFileSpy).toHaveBeenCalledWith(
				expect.objectContaining({ id: 5, nodeId: 9 }),
				{ position: 'start' },
			)
			expect(emit).toHaveBeenCalledWith('libresign:file:created', {
				path: '/path',
				nodeId: 9,
			})
			expect(result).toBe(5)
		})

		it('uploads plain payload without multipart headers', async () => {
			const store = useFilesStore()
			axiosMock.post.mockResolvedValue({
				data: { ocs: { data: { id: 6, nodeId: 10, settings: {}, signers: [] } } },
			})

			const result = await store.upload({ file: { path: '/file.pdf' } })

			expect(axiosMock.post).toHaveBeenCalled()
			expect(result).toBe(6)
		})
	})

	describe('RULE: saveOrUpdateSignatureRequest payload rules', () => {
			it('sends signers field as canonical payload', async () => {
				const store = useFilesStore()
				store.selectedFileId = 1
				store.files[1] = {
					id: 1,
					name: 'contract.pdf',
					signatureFlow: 'parallel',
					signers: [{
						email: 'signer@example.com',
						identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
						localKey: 'draft-signer:1',
						statusText: 'Draft',
					}],
				}
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({ status: 1 })

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.signers).toEqual([{
					identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
				}])
			})

			it('removes UI-only signer fields and preserves backend-facing fields', async () => {
				const store = useFilesStore()
				store.selectedFileId = 1
				store.files[1] = {
					id: 1,
					name: 'contract.pdf',
					signatureFlow: 'parallel',
					signers: [{
						identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'required' }],
						displayName: 'Signer',
						description: 'Needs review',
						notify: 0,
						status: 1,
						deviceGeolocationRequired: true,
						localKey: 'draft-signer:1',
						statusText: 'Draft',
						me: true,
						signed: ['sig'],
						visibleElements: [{ elementId: 10 }],
					}],
				}
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({ status: 1 })

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.signers).toEqual([{
					identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'required' }],
					displayName: 'Signer',
					description: 'Needs review',
					notify: 0,
					status: 1,
					deviceGeolocationRequired: true,
				}])
			})

			it('rehydrates deviceGeolocationRequired from frozen signer metadata', async () => {
				const store = useFilesStore()
				store.selectedFileId = 1
				store.files[1] = {
					id: 1,
					name: 'contract.pdf',
					signatureFlow: 'parallel',
					signers: [{
						identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
						metadata: { deviceGeolocationRequirement: 'required' },
						localKey: 'draft-signer:1',
						statusText: 'Draft',
					}],
				}
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({ status: 1 })

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.signers).toEqual([{
					identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }],
					deviceGeolocationRequired: true,
				}])
			})

		const allowRequestOverrides = (...policyKeys: string[]) => {
			usePoliciesStore().setPolicies(Object.fromEntries(policyKeys.map(policyKey => [policyKey, {
				policyKey,
				effectiveValue: null,
				sourceScope: 'system',
				visible: true,
				editableByCurrentActor: false,
				allowedValues: [],
				canSaveAsUserDefault: false,
				canUseAsRequestOverride: true,
				preferenceWasCleared: false,
				blockedBy: null,
			}])))
		}

		it('omits request overrides when policy state is missing', async () => {
			const store = useFilesStore()
			const footerPolicyValue = '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Footer C</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}'
			usePoliciesStore().setPolicies({})
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'ordered_numeric',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'ordered_numeric', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({ status: 1, policy: { overrides: { add_footer: footerPolicyValue } } })

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy).toBeUndefined()
		})

		it('sends canonical signature_flow override from selected file', async () => {
			const store = useFilesStore()
			allowRequestOverrides('signature_flow')
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'ordered_numeric',
				signers: [],
				settings: { path: '/files/contract.pdf' },
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'ordered_numeric', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({ status: 1 })

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy.overrides.signature_flow).toBe('ordered_numeric')
			expect(config.data.file.nodeId).toBe(99)
			expect(config.data.file.settings).toEqual({ path: '/files/contract.pdf' })
		})

		it('omits signatureFlow when policy blocks request overrides', async () => {
			const store = useFilesStore()
			const policiesStore = usePoliciesStore()
			policiesStore.setPolicies({
				signature_flow: {
					policyKey: 'signature_flow',
					effectiveValue: 'ordered_numeric',
					sourceScope: 'global',
					visible: true,
					editableByCurrentActor: false,
					allowedValues: ['ordered_numeric'],
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: false,
					preferenceWasCleared: false,
					blockedBy: 'global',
				},
			})
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'ordered_numeric',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'ordered_numeric', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({ status: 1 })

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy).toBeUndefined()
		})

		it('sends footerPolicy when footer request override is allowed', async () => {
			const store = useFilesStore()
			const footerPolicyValue = '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Footer A</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}'
			allowRequestOverrides('add_footer')
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({ status: 1, policy: { overrides: { add_footer: footerPolicyValue } } })

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy.overrides.add_footer).toBe(footerPolicyValue)
		})

		it('omits footerPolicy when policy blocks add_footer request overrides', async () => {
			const store = useFilesStore()
			const policiesStore = usePoliciesStore()
			const footerPolicyValue = '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Footer B</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}'
			allowRequestOverrides('signature_flow')
			policiesStore.setPolicies({
				...policiesStore.policies,
				add_footer: {
					policyKey: 'add_footer',
					effectiveValue: footerPolicyValue,
					sourceScope: 'global',
					visible: true,
					editableByCurrentActor: false,
					allowedValues: [],
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: false,
					preferenceWasCleared: false,
					blockedBy: 'global',
				},
			})
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({ status: 1, policy: { overrides: { add_footer: footerPolicyValue } } })

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy?.overrides?.add_footer).toBeUndefined()
			expect(config.data.policy?.overrides?.signature_flow).toBe('parallel')
		})

		it('sends boolean rejection_enabled override when request overrides are allowed and preserves other overrides and activeContext', async () => {
			const store = useFilesStore()
			const footerPolicyValue = '{"enabled":true,"writeQrcodeOnFooter":true,"validationSite":"","customizeFooterTemplate":true,"footerTemplate":"<p>Footer A</p>","previewWidth":595,"previewHeight":100,"previewZoom":100}'
			allowRequestOverrides('signature_flow', 'add_footer', 'rejection_enabled')
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				status: 1,
				policy: {
					activeContext: { type: 'group', id: 'team-a' },
					overrides: {
						add_footer: footerPolicyValue,
						rejection_enabled: true,
					},
				},
			})

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy).toEqual({
				activeContext: { type: 'group', id: 'team-a' },
				overrides: {
					signature_flow: 'parallel',
					add_footer: footerPolicyValue,
					rejection_enabled: true,
				},
			})
		})

		it('sends rejection_enabled: false explicitly when requester keeps rejection disabled', async () => {
			const store = useFilesStore()
			allowRequestOverrides('rejection_enabled')
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				status: 1,
				policy: {
					overrides: {
						rejection_enabled: false,
					},
				},
			})

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy?.overrides).toEqual({
				rejection_enabled: false,
			})
		})

		it('omits rejection_enabled when policy blocks request overrides while preserving allowed overrides', async () => {
			const store = useFilesStore()
			const policiesStore = usePoliciesStore()
			allowRequestOverrides('signature_flow')
			policiesStore.setPolicies({
				...policiesStore.policies,
				rejection_enabled: {
					policyKey: 'rejection_enabled',
					effectiveValue: true,
					sourceScope: 'global',
					visible: true,
					editableByCurrentActor: false,
					allowedValues: [false, true],
					canSaveAsUserDefault: false,
					canUseAsRequestOverride: false,
					preferenceWasCleared: false,
					blockedBy: 'global',
				},
			})
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				nodeId: 99,
				name: 'contract.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, nodeId: 99, signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				status: 1,
				policy: {
					overrides: {
						rejection_enabled: true,
					},
				},
			})

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.policy?.overrides?.rejection_enabled).toBeUndefined()
			expect(config.data.policy?.overrides?.signature_flow).toBe('parallel')
		})

		it('sends rejection_enabled override for envelope requests', async () => {
			const store = useFilesStore()
			allowRequestOverrides('rejection_enabled')
			store.selectedFileId = -1
			store.files[-1] = {
				id: -1,
				nodeType: 'envelope',
				name: 'Envelope',
				files: [
					{ id: -7, nodeId: 70, name: 'first.pdf' },
					{ id: -8, nodeId: 80, name: 'second.pdf' },
				],
				signatureFlow: 'parallel',
				signers: [{ email: 'signer@example.com' }],
			}
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 12, nodeId: 'real-envelope', signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				status: 1,
				policy: {
					overrides: {
						rejection_enabled: true,
					},
				},
			})

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.files).toEqual([{ nodeId: 70 }, { nodeId: 80 }])
			expect(config.data.policy?.overrides).toEqual({
				rejection_enabled: true,
			})
		})

		it('saves the explicitly targeted fileId even when another file is already selected', async () => {
			const store = useFilesStore()
			allowRequestOverrides('rejection_enabled')
			store.files[1] = {
				id: 1,
				uuid: 'file-1-uuid',
				name: 'first.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			store.files[2] = {
				id: 2,
				uuid: 'file-2-uuid',
				name: 'second.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			store.selectedFileId = 2
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, uuid: 'file-1-uuid', name: 'first.pdf', signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				fileId: 1,
				policy: {
					overrides: {
						rejection_enabled: true,
					},
				},
			})

			const config = axiosMock.mock.calls[0][0]
			expect(config.data.uuid).toBe('file-1-uuid')
			expect(config.data.policy?.overrides?.rejection_enabled).toBe(true)
			expect(store.selectedFileId).toBe(2)
		})

		it('does not delete an unrelated selected temporary draft when a background fileId save finishes', async () => {
			const store = useFilesStore()
			allowRequestOverrides('rejection_enabled')
			store.files[1] = {
				id: 1,
				uuid: 'file-1-uuid',
				name: 'first.pdf',
				signatureFlow: 'parallel',
				signers: [],
			}
			store.files[-99] = {
				id: -99,
				nodeId: 99,
				name: 'unsaved-temp.pdf',
				signatureFlow: 'parallel',
				signers: [{ email: 'temp@example.com' }],
			}
			store.ordered = [1, -99]
			store.selectedFileId = -99
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 1, uuid: 'file-1-uuid', name: 'first.pdf', signatureFlow: 'parallel', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest({
				fileId: 1,
				policy: {
					overrides: {
						rejection_enabled: true,
					},
				},
			})

			expect(store.selectedFileId).toBe(-99)
			expect(store.files[-99]).toBeDefined()
			expect(store.files[-99]?.name).toBe('unsaved-temp.pdf')
			expect(store.ordered).toContain(-99)
		})

		it('sorts ordered_numeric signers by signingOrder', async () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = { id: 1, signatureFlow: 'ordered_numeric', signers: [] }
			axiosMock.mockResolvedValue({
				data: {
					ocs: {
						data: {
							id: 1,
							signatureFlow: 'ordered_numeric',
							signers: [
								{ email: 'b@example.com', signingOrder: 2 },
								{ email: 'a@example.com', signingOrder: 1 },
							],
						},
					},
				},
			})

			await store.saveOrUpdateSignatureRequest()

			expect(store.files[1].signers![0]!.signingOrder).toBe(1)
			expect(store.files[1].signers![1]!.signingOrder).toBe(2)
		})

		it('preserves detailed selected file state after updating request signature', async () => {
			const store = useFilesStore()
			store.selectedFileId = 1
			store.files[1] = {
				id: 1,
				uuid: 'file-uuid',
				name: 'contract.pdf',
				detailsLoaded: true,
				signatureFlow: 'parallel',
				settings: { path: '/files/contract.pdf' },
				visibleElements: [{ id: 77 }],
				signers: [{ identifyMethods: [{ method: 'email', value: 'signer01@libresign.coop', requirement: 'optional' }], signRequestId: 10 }],
			}
			axiosMock.mockResolvedValue({
				data: {
					ocs: {
						data: {
							id: 1,
							uuid: 'file-uuid',
							signatureFlow: 'parallel',
							signers: [{ identifyMethods: [{ method: 'email', value: 'signer01@libresign.coop', requirement: 'optional' }], signRequestId: 10 }],
						},
					},
				},
			})

			await store.saveOrUpdateSignatureRequest({ status: 1 })

			expect(store.files[1].detailsLoaded).toBe(true)
			expect(store.files[1].settings).toEqual({ path: '/files/contract.pdf' })
			expect(store.files[1].visibleElements).toEqual([{ id: 77 }])
		})

		it('uses PATCH when the selected draft only has an existing uuid', async () => {
			const store = useFilesStore()
			store.selectedFileId = -1
			store.files[-1] = {
				id: -1,
				uuid: 'existing-request-uuid',
				name: 'contract.pdf',
				signers: [{ identifyMethods: [{ method: 'email', value: 'signer01@libresign.coop', requirement: 'optional' }] }],
				signatureFlow: 'parallel',
			}
			axiosMock.mockResolvedValue({
				data: {
					ocs: {
						data: {
							id: 1,
							uuid: 'existing-request-uuid',
							signatureFlow: 'parallel',
							signers: [],
						},
					},
				},
			})

			await store.saveOrUpdateSignatureRequest({})

			const config = axiosMock.mock.calls[0][0]
			expect(config.method).toBe('patch')
			expect(config.data.uuid).toBe('existing-request-uuid')
		})

		it('replaces envelope nodeId when server returns new id', async () => {
			const store = useFilesStore()
			store.selectedFileId = 10
			store.files[10] = {
				id: 10,
				nodeType: 'envelope',
				nodeId: 'temp-node',
				signers: [],
			}
			store.ordered = [10]
			axiosMock.mockResolvedValue({
				data: { ocs: { data: { id: 12, nodeId: 'real-node', signers: [] } } },
			})

			await store.saveOrUpdateSignatureRequest()

			expect(store.files[10]).toBeUndefined()
			expect(store.files[12]).toBeDefined()
			expect(store.selectedFileId).toBe(12)
			expect(store.ordered).toContain(12)
		})

		/**
		 * Regression: POST /request-signature missing "file" parameter.
		 *
		 * When init.ts uploads a file and the WebDAV PROPFIND response is missing
		 * the Nextcloud-specific fileid (because getDefaultPropfind() was not used),
		 * AppFilesTab.update() receives fileInfo.id = '' and creates a temp object
		 * { id: -0 = 0, nodeId: '' }. addFile() silently rejects this (both falsy),
		 * selectedFileId stays 0, and getFile() returns the shared emptyFile reference.
		 * The signer gets pushed into emptyFile.signers (mutation of shared state),
		 * and saveOrUpdateSignatureRequest sends POST with signers but no "file".
		 *
		 * Correct path (after fix): init.ts uses getDefaultPropfind() → fileid is
		 * populated → AppFilesTab creates a properly keyed temp file with a valid
		 * negative id and a valid nodeId → saveOrUpdateSignatureRequest includes
		 * file: { nodeId } in the request body.
		 */
		describe('RULE: file reference in request-signature payload (init.ts upload flow)', () => {
			it('includes file.nodeId when file has a temporary negative id', async () => {
				const store = useFilesStore()
				// Simulate the state AppFilesTab creates when the LibreSign API has not
				// yet indexed the file (fallback path in AppFilesTab.update):
				// id is -nodeId (temporary), nodeId is the real Nextcloud file id.
				const nodeId = 12345
				const tempId = -nodeId
				store.files[tempId] = {
					id: tempId,
					nodeId,
					name: 'test.pdf',
					signers: [{ email: 'signer@example.com', identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }] }],
					signatureFlow: 'parallel',
				}
				store.selectedFileId = tempId

				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: nodeId, nodeId, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.file).toEqual({ nodeId })
			})

			/**
			 * Regression #8363: `@nextcloud/files` exposes `Node.id` as a string and
			 * the Files sidebar hands it to AppFilesTab as is (a file copied in the
			 * Files app, or any node id above Number.MAX_SAFE_INTEGER). The store
			 * keeps it as nodeId; the request must carry it unchanged instead of
			 * dropping the whole "file" (422 "File or files parameter is required").
			 */
			it('includes file.nodeId as the string the Files sidebar provided', async () => {
				const store = useFilesStore()
				const nodeId = '9007199254740993'
				const tempId = -Number(nodeId)
				store.files[tempId] = {
					id: tempId,
					nodeId,
					name: 'copy of contract.pdf',
					signers: [{ email: 'signer@example.com', identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }] }],
					signatureFlow: 'parallel',
				}
				store.selectedFileId = tempId

				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 77, nodeId: 77, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.file).toEqual({ nodeId: '9007199254740993' })
			})

			it('serializes envelope files with string and number node ids as they are', async () => {
				const store = useFilesStore()
				store.selectedFileId = -1
				store.files[-1] = {
					id: -1,
					name: 'Envelope',
					files: [
						{ id: -7, nodeId: '9007199254740993', name: 'first.pdf' },
						{ id: -22, nodeId: 22, name: 'second.pdf' },
					],
					signers: [{ email: 'signer@example.com' }],
					signatureFlow: 'parallel',
				}
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 12, nodeId: 'real-node', signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.files).toEqual([{ nodeId: '9007199254740993' }, { nodeId: 22 }])
			})

			it('does not send the empty node id tab.ts falls back to when the node has none', async () => {
				const store = useFilesStore()
				store.files[-1] = {
					id: -1,
					nodeId: '',
					name: 'unknown.pdf',
					signers: [{ email: 'signer@example.com' }],
					signatureFlow: 'parallel',
				}
				store.selectedFileId = -1
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 12, nodeId: 12, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.file).toBeNull()
			})

			it('serializes envelope files with nodeId-based references for creation flows', async () => {
				const store = useFilesStore()
				store.selectedFileId = -1
				store.files[-1] = {
					id: -1,
					name: 'Envelope',
					files: [
						{ id: 7, nodeId: 12345, name: 'first.pdf', signers: [{ email: 'ignored@example.com' }] },
						{ id: -22, nodeId: 22, name: 'second.pdf', metadata: { d: [{ w: 100, h: 200 }] } },
					],
					signers: [{ email: 'signer@example.com' }],
					signatureFlow: 'parallel',
				}
				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 12, nodeId: 'real-node', signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.files).toEqual([{ nodeId: 12345 }, { nodeId: 22 }])
			})

			it('includes file.nodeId when a known file is turned into a new request', async () => {
				const store = useFilesStore()
				// Simulate the state when LibreSign already knows about the file
				// (returned by getAllFiles after the /api/v1/file POST in init.ts).
				store.files[7] = {
					id: 7,
					nodeId: 12345,
					name: 'test.pdf',
					signers: [{ email: 'signer@example.com', identifyMethods: [{ method: 'email', value: 'signer@example.com', requirement: 'optional' }] }],
					signatureFlow: 'parallel',
				}
				store.selectedFileId = 7

				axiosMock.mockResolvedValue({
					data: { ocs: { data: { id: 7, nodeId: 12345, signatureFlow: 'parallel', signers: [] } } },
				})

				await store.saveOrUpdateSignatureRequest({})

				const config = axiosMock.mock.calls[0][0]
				expect(config.data.file).toEqual({ nodeId: 12345 })
			})

			it('does NOT mutate the shared emptyFile when no file is selected', () => {
				const store = useFilesStore()
				store.selectedFileId = 0 // nothing selected

				const signer = { email: 'a@example.com', localKey: 'draft-signer:test', statusText: 'Draft' }
				// If emptyFile were mutated, the signerUpdate below would persist
				// across store instances and corrupt subsequent tests.
				store.signerUpdate(signer)

				// Create a fresh store — it must start with empty signers
				const store2 = useFilesStore()
				store2.selectedFileId = 0
				const file2 = store2.getFile()
				expect(file2.signers).toHaveLength(0)
			})

			it('returns a typed selected file view only for loaded files', () => {
				const store = useFilesStore()
				store.files[7] = {
					id: 7,
					nodeId: 12345,
					name: 'test.pdf',
					status: 3,
					statusText: 'Signed',
				}
				store.selectedFileId = 7

				expect(store.getSelectedFileView()).toEqual({
					id: 7,
					nodeId: 12345,
					name: 'test.pdf',
					status: 3,
					statusText: 'Signed',
				})
			})

			it('returns null when the selected draft is missing view fields', () => {
				const store = useFilesStore()
				store.files[7] = {
					id: 7,
					signers: [],
				}
				store.selectedFileId = 7

				expect(store.getSelectedFileView()).toBeNull()
			})
		})
	})
})
