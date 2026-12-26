/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { components } from '../../../types/openapi/openapi.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import IdDocsValidation from '../../../views/Documents/IdDocsValidation.vue'
import { FILE_STATUS } from '../../../constants.js'

const axiosGetMock = vi.fn()
const axiosDeleteMock = vi.fn()
const axiosPostMock = vi.fn()
const showErrorMock = vi.fn()
const showSuccessMock = vi.fn()
const openDocumentMock = vi.fn()
const routerPushMock = vi.fn()
const userConfigUpdateMock = vi.fn()

const userConfigStore = {
	id_docs_filters: {
		owner: '',
		status: null,
	},
	id_docs_sort: {
		sortBy: 'owner',
		sortOrder: 'DESC',
	},
	update: vi.fn((...args: unknown[]) => userConfigUpdateMock(...args)),
}

vi.mock('@nextcloud/vue/components/NcAppContent', () => ({
	default: { name: 'NcAppContent', template: '<div><slot /></div>' },
}))

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((...args: unknown[]) => axiosGetMock(...args)),
		delete: vi.fn((...args: unknown[]) => axiosDeleteMock(...args)),
		post: vi.fn((...args: unknown[]) => axiosPostMock(...args)),
	},
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn((...args: unknown[]) => showErrorMock(...args)),
	showSuccess: vi.fn((...args: unknown[]) => showSuccessMock(...args)),
}))

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string, params?: Record<string, string | number>) => {
		let resolvedPath = path
		for (const [key, value] of Object.entries(params || {})) {
			resolvedPath = resolvedPath.replace(`{${key}}`, String(value))
		}
		return `/ocs/v2.php${resolvedPath}`
	}),
}))

vi.mock('vue-router', () => ({
	useRouter: vi.fn(() => ({
		push: routerPushMock,
	})),
}))

vi.mock('../../../store/userconfig.js', () => ({
	useUserConfigStore: vi.fn(() => userConfigStore),
}))

vi.mock('../../../utils/viewer.js', () => ({
	openDocument: vi.fn((...args: unknown[]) => openDocumentMock(...args)),
}))

vi.mock('@nextcloud/vue/components/NcActions', () => ({
	default: { name: 'NcActions', template: '<div class="nc-actions-stub"><slot /><slot name="icon" /></div>' },
}))

vi.mock('@nextcloud/vue/components/NcActionButton', () => ({
	default: {
		name: 'NcActionButton',
		emits: ['click', 'update:modelValue'],
		template: '<button class="nc-action-button-stub" @click="$emit(\'click\')"><slot /><slot name="icon" /></button>',
	},
}))

vi.mock('@nextcloud/vue/components/NcActionInput', () => ({
	default: {
		name: 'NcActionInput',
		props: ['modelValue', 'label'],
		emits: ['update:modelValue'],
		template: '<input class="nc-action-input-stub" />',
	},
}))

vi.mock('@nextcloud/vue/components/NcActionSeparator', () => ({
	default: { name: 'NcActionSeparator', template: '<hr class="nc-action-separator-stub" />' },
}))

vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: { name: 'NcDialog', template: '<div class="dialog-stub"><slot /><slot name="actions" /></div>' },
}))
vi.mock('@nextcloud/vue/components/NcTextArea', () => ({
	default: { name: 'NcTextArea', props: ['modelValue'], emits: ['update:modelValue'], template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: { name: 'NcButton', template: '<button @click="$emit(\'click\')"><slot /></button>', emits: ['click'] },
}))

vi.mock('@nextcloud/vue/components/NcAvatar', () => ({
	default: { name: 'NcAvatar', template: '<div class="nc-avatar-stub" />' },
}))

vi.mock('@nextcloud/vue/components/NcEmptyContent', () => ({
	default: { name: 'NcEmptyContent', template: '<div class="nc-empty-content-stub"><slot /><slot name="icon" /></div>' },
}))

vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({
	default: { name: 'NcLoadingIcon', template: '<span class="nc-loading-icon-stub" />' },
}))

vi.mock('@nextcloud/vue/components/NcIconSvgWrapper', () => ({
	default: { name: 'NcIconSvgWrapper', template: '<i class="nc-icon-stub" />' },
}))

describe('IdDocsValidation.vue', () => {
	type IdDocEntry = components['schemas']['IdDocFile']

	const signedDoc: IdDocEntry = {
		account: {
			userId: 'alice',
			displayName: 'Alice',
		},
		file_type: {
			type: 'passport',
			name: 'Passport',
			description: null,
		},
		created_at: '2026-03-06T10:00:00Z',
		rejection: null,
		file: {
			uuid: 'file-1',
			status: FILE_STATUS.SIGNED,
			statusText: 'Signed',
			name: 'alice-passport.pdf',
			created_at: '2026-03-06T10:00:00Z',
			file: {
				type: 'application/pdf',
				nodeId: 10,
				signedNodeId: 10,
				url: '/files/alice-passport.pdf',
			},
			signers: [{
				description: null,
				displayName: 'Approver',
				email: 'approver@example.com',
				request_sign_date: '2026-03-06T10:00:00Z',
				signed: '2026-03-06T12:00:00Z',
				sign_date: '2026-03-06T12:00:00Z',
				me: false,
				signRequestId: 1,
				status: 2,
				displayStatus: 'signed',
				statusText: 'Signed',
				visibleElements: [],
				uid: 'approver',
			}],
		},
	}

	const pendingDoc: IdDocEntry = {
		account: {
			userId: 'bob',
			displayName: 'Bob',
		},
		file_type: {
			type: 'driver-license',
			name: 'Driver License',
			description: null,
		},
		created_at: '2026-03-07T10:00:00Z',
		rejection: null,
		file: {
			uuid: 'file-2',
			status: FILE_STATUS.ABLE_TO_SIGN,
			statusText: 'Pending',
			name: 'bob-license.pdf',
			created_at: '2026-03-07T10:00:00Z',
			file: {
				type: 'application/pdf',
				nodeId: 11,
				signedNodeId: 11,
				url: '/files/bob-license.pdf',
			},
			signers: [],
		},
	}

	const createWrapper = () => mount(IdDocsValidation)

	beforeEach(() => {
		axiosGetMock.mockReset()
		axiosDeleteMock.mockReset()
		axiosPostMock.mockReset()
		showSuccessMock.mockReset()
		showErrorMock.mockReset()
		openDocumentMock.mockReset()
		routerPushMock.mockReset()
		userConfigUpdateMock.mockReset()
		userConfigStore.update.mockClear()
		userConfigStore.id_docs_filters = { owner: '', status: null }
		userConfigStore.id_docs_sort = { sortBy: 'owner', sortOrder: 'DESC' }

		axiosGetMock.mockResolvedValue({
			data: {
				ocs: {
					data: {
						pagination: {
							total: 2,
							current: null,
							next: null,
							prev: null,
							last: null,
							first: null,
						},
						data: [signedDoc, pendingDoc],
					},
				},
			},
		})

		axiosPostMock.mockResolvedValue({ data: { ocs: { data: { rejected: true } } } })
		axiosDeleteMock.mockResolvedValue({
			data: {
				ocs: {
					data: {
						success: true,
					},
				},
			},
		})
	})

	it('loads documents on mount using saved sort', async () => {
		const wrapper = createWrapper()
		await flushPromises()

		expect(axiosGetMock).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/id-docs/approval/list', {
			params: {
				page: 1,
				length: 50,
				sortBy: 'owner',
				sortOrder: 'DESC',
			},
		})
		expect(wrapper.vm.documentList).toHaveLength(2)
		expect(wrapper.vm.hasMore).toBe(false)
	})

	it('filters by owner and status and persists filter changes', async () => {
		vi.useFakeTimers()
		const wrapper = createWrapper()
		await flushPromises()

		wrapper.vm.filters.owner = 'bob'
		wrapper.vm.setStatusFilter('pending', true)
		vi.runAllTimers()
		await flushPromises()

		expect(wrapper.vm.hasActiveFilters).toBe(true)
		expect(wrapper.vm.activeFilterCount).toBe(2)
		expect(wrapper.vm.filteredDocuments).toEqual([pendingDoc])
		expect(userConfigUpdateMock).toHaveBeenCalledWith('id_docs_filters', {
			owner: 'bob',
			status: 'pending',
		})

		vi.useRealTimers()
	})

	it('toggles sort direction and then clears the sort for the same column', async () => {
		const wrapper = createWrapper()
		await flushPromises()

		await wrapper.vm.sortColumn('owner')
		expect(wrapper.vm.sortOrder).toBe('ASC')

		await wrapper.vm.sortColumn('owner')
		expect(wrapper.vm.sortBy).toBeNull()
		expect(wrapper.vm.sortOrder).toBeNull()
		expect(userConfigUpdateMock).toHaveBeenCalledWith('id_docs_sort', {
			sortBy: null,
			sortOrder: null,
		})
	})

	it('presents approval rather than a generic signing action', async () => {
		const wrapper = createWrapper()
		await flushPromises()

		const actionLabels = wrapper.findAll('.nc-action-button-stub').map((action) => action.text().trim())
		expect(actionLabels).toContain('Review and approve')
		expect(actionLabels).not.toContain('Sign')
		expect(wrapper.text()).toContain('Approved')
	})

	it('keeps partially signed identification documents available for approval', async () => {
		const wrapper = createWrapper()
		await flushPromises()
		const partiallySignedDoc: IdDocEntry = {
			...pendingDoc,
			file: {
				...pendingDoc.file,
				status: FILE_STATUS.PARTIAL_SIGNED,
				statusText: 'Partially signed',
				uuid: 'file-partial',
			},
		}
		wrapper.vm.documentList = [partiallySignedDoc]
		await wrapper.vm.$nextTick()

		const row = wrapper.find('tbody tr')
		expect(row.text()).toContain('waiting for approval')
		expect(row.text()).not.toContain('Partially signed')
		const approveAction = row.findAll('.nc-action-button-stub')
			.find((action) => action.text().trim() === 'Review and approve')
		expect(approveAction).toBeDefined()
		await approveAction!.trigger('click')
		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'IdDocsApprove',
			params: { uuid: 'file-partial' },
			query: { idDocApproval: 'true' },
		})
	})

	it('separates rejected documents from pending and approved, and exposes the reason', async () => {
		const wrapper = createWrapper()
		await flushPromises()
		const rejectedDoc = {
			...pendingDoc,
			rejection: { at: '2026-11-10T10:00:00Z', reason: 'Expired document', by: 'reviewer' },
		}
		wrapper.vm.documentList = [signedDoc, pendingDoc, rejectedDoc]
		await wrapper.vm.$nextTick()

		wrapper.vm.setStatusFilter('rejected', true)
		await wrapper.vm.$nextTick()
		expect(wrapper.findAll('tbody tr')).toHaveLength(1)
		expect(wrapper.find('tbody tr').text()).toContain('Expired document')
		expect(wrapper.vm.filteredDocuments).toEqual([rejectedDoc])
		expect(wrapper.text()).toContain('Expired document')
		expect(wrapper.find('tbody tr').findAll('button').map((button) => button.text().trim())).not.toContain('Reject')

		wrapper.vm.setStatusFilter('pending', true)
		expect(wrapper.vm.filteredDocuments).toEqual([pendingDoc])
		wrapper.vm.setStatusFilter('signed', true)
		expect(wrapper.vm.filteredDocuments).toEqual([signedDoc])
	})

	it('loads a later page when the rejected filter has no matches on the first page', async () => {
		const rejectedDoc: IdDocEntry = {
			...pendingDoc,
			rejection: { at: '2026-11-10T10:00:00Z', reason: 'Expired document', by: 'reviewer' },
		}
		const firstPage = Array.from({ length: 50 }, (_, index) => ({
			...pendingDoc,
			file: { ...pendingDoc.file, uuid: `pending-${index}`, file: { ...pendingDoc.file.file, nodeId: 100 + index } },
		}))
		axiosGetMock.mockResolvedValueOnce({ data: { ocs: { data: { data: firstPage, pagination: { total: 51 } } } } })
		axiosGetMock.mockResolvedValueOnce({ data: { ocs: { data: { data: [rejectedDoc], pagination: { total: 51 } } } } })
		const wrapper = createWrapper()
		await flushPromises()
		wrapper.vm.setStatusFilter('rejected', true)
		await wrapper.vm.$nextTick()
		expect(wrapper.findAll('tbody tr')).toHaveLength(0)
		const loadMore = wrapper.findAll('button').find((button) => button.text().trim() === 'Load more')
		expect(loadMore).toBeDefined()
		await loadMore!.trigger('click')
		await flushPromises()
		expect(axiosGetMock).toHaveBeenLastCalledWith('/ocs/v2.php/apps/libresign/api/v1/id-docs/approval/list', {
			params: { page: 2, length: 50, sortBy: 'owner', sortOrder: 'DESC' },
		})
		expect(wrapper.findAll('tbody tr')).toHaveLength(1)
		expect(wrapper.find('tbody tr').text()).toContain('Expired document')
		expect(wrapper.findAll('button').some((button) => button.text().trim() === 'Load more')).toBe(false)
		wrapper.unmount()
	})

	it.each(['success', 'failure'] as const)('ignores a stale append after sorting (%s)', async (outcome) => {
		const firstPage = Array.from({ length: 50 }, (_, index) => ({
			...pendingDoc,
			file: { ...pendingDoc.file, uuid: `original-${index}` },
		}))
		const sortedPage = firstPage.map((doc) => ({ ...doc, file: { ...doc.file, uuid: `sorted-${doc.file.uuid}` } }))
		const lastPage = [signedDoc]
		const expected = [...sortedPage, ...lastPage]
		const response = (data: IdDocEntry[]) => ({ data: { ocs: { data: { data, pagination: { total: 51 } } } } })
		let settleOld!: () => void
		const staleRequest = new Promise((resolve, reject) => {
			settleOld = () => outcome === 'success' ? resolve(response(lastPage)) : reject(new Error('Stale append'))
		})
		axiosGetMock.mockResolvedValueOnce(response(firstPage))
			.mockReturnValueOnce(staleRequest)
			.mockResolvedValueOnce(response(sortedPage))
			.mockResolvedValueOnce(response(lastPage))
		const wrapper = createWrapper()
		await flushPromises()
		const loadMore = () => wrapper.findAll('button').find((button) => button.text().trim() === 'Load more')!
		await loadMore().trigger('click')
		wrapper.vm.sortColumn('owner')
		await flushPromises()
		settleOld()
		await flushPromises()

		expect(wrapper.vm.page).toBe(1)
		expect(wrapper.vm.documentList).toEqual(sortedPage)
		expect(wrapper.vm.hasMore).toBe(true)
		expect(showErrorMock).not.toHaveBeenCalled()
		await loadMore().trigger('click')
		await flushPromises()
		expect(axiosGetMock).toHaveBeenLastCalledWith('/ocs/v2.php/apps/libresign/api/v1/id-docs/approval/list', {
			params: { page: 2, length: 50, sortBy: 'owner', sortOrder: 'ASC' },
		})
		expect(wrapper.vm.documentList).toEqual(expected)
		expect(wrapper.vm.hasMore).toBe(false)
		wrapper.unmount()
	})

	it('shows the rejecting reviewer and the correct local time, preserving approved-by attribution', async () => {
		const rejectedDoc: IdDocEntry = {
			...pendingDoc,
			rejection: {
				by: 'reviewer-17',
				at: '2026-11-10 10:00:00',
				reason: 'The identification document has expired',
			},
		}
		axiosGetMock.mockResolvedValueOnce({
			data: { ocs: { data: {
				pagination: { total: 2 },
				data: [signedDoc, rejectedDoc],
			} } },
		})
		const wrapper = createWrapper()
		await flushPromises()

		const rows = wrapper.findAll('tbody tr')
		expect(rows).toHaveLength(2)
		expect(wrapper.find('thead').text()).toContain('Reviewed by')
		expect(rows[0].text()).toContain('Approver')
		expect(rows[0].find('.rejection-reviewer').exists()).toBe(false)

		const rejectedRow = rows[1]
		expect(rejectedRow.find('.rejection-reviewer').text()).toBe('Rejected by reviewer-17')
		expect(rejectedRow.find('.rejection-timestamp').text()).toBe(new Date('2026-11-10T10:00:00Z').toLocaleString())
		expect(rejectedRow.text()).toContain('The identification document has expired')
		expect(rejectedRow.findAll('.nc-action-button-stub').map((button) => button.text().trim()))
			.not.toContain('Review and approve')
	})

	it('shows a rejection date without inventing reviewer identity when the API omits it', async () => {
		const rejectedDoc: IdDocEntry = {
			...pendingDoc,
			rejection: { at: '2026-11-10T10:00:00Z', reason: 'Unreadable scan' },
		}
		axiosGetMock.mockResolvedValueOnce({
			data: { ocs: { data: {
				pagination: { total: 1 },
				data: [rejectedDoc],
			} } },
		})
		const wrapper = createWrapper()
		await flushPromises()

		const row = wrapper.find('tbody tr')
		expect(row.find('.rejection-reviewer').exists()).toBe(false)
		expect(row.find('.rejection-timestamp').text()).toBe(new Date('2026-11-10T10:00:00Z').toLocaleString())
		expect(row.text()).toContain('Unreadable scan')
		expect(row.text()).not.toContain('undefined')
		expect(row.text()).not.toContain('Invalid Date')
	})

	it('requires a reason before submitting an ID document rejection', async () => {
		const wrapper = createWrapper()
		await flushPromises()
		wrapper.vm.openRejectDialog(pendingDoc)
		await wrapper.vm.$nextTick()
		expect(wrapper.find('.dialog-stub').exists()).toBe(true)
		expect(wrapper.find('.dialog-stub textarea').exists()).toBe(true)
		await wrapper.vm.rejectDocument()
		expect(axiosPostMock).not.toHaveBeenCalled()

		wrapper.vm.rejectionReason = 'Document has expired'
		await wrapper.vm.rejectDocument()
		await flushPromises()
		expect(axiosPostMock).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/id-docs/11/reject',
			{ reason: 'Document has expired' },
		)
		expect(showSuccessMock).toHaveBeenCalledWith('Identification document rejected.')
		expect(wrapper.vm.rejectionDocument).toBeNull()
	})

	it('preserves the rejection dialog and displays an error if the API rejects the action', async () => {
		const wrapper = createWrapper()
		await flushPromises()
		axiosPostMock.mockRejectedValueOnce(new Error('network'))
		wrapper.vm.openRejectDialog(pendingDoc)
		wrapper.vm.rejectionReason = 'Unreadable image'
		await wrapper.vm.rejectDocument()
		expect(showErrorMock).toHaveBeenCalledWith('Unable to reject document')
		expect(wrapper.vm.rejectionDocument).not.toBeNull()
		expect(wrapper.vm.rejecting).toBe(false)
	})

	it('routes to approve and validation pages using document uuid', async () => {
		const wrapper = createWrapper()
		await flushPromises()

		wrapper.vm.openApprove(pendingDoc)
		wrapper.vm.openValidationURL(signedDoc)

		expect(routerPushMock).toHaveBeenNthCalledWith(1, {
			name: 'IdDocsApprove',
			params: { uuid: 'file-2' },
			query: { idDocApproval: 'true' },
		})
		expect(routerPushMock).toHaveBeenNthCalledWith(2, {
			name: 'ValidationFile',
			params: { uuid: 'file-1' },
		})
	})

	it('opens the file in the viewer and reports missing urls', async () => {
		const wrapper = createWrapper()
		await flushPromises()
		const missingUrlDoc: IdDocEntry = {
			...signedDoc,
			file: {
				...signedDoc.file,
				name: 'missing.pdf',
				file: {
					...signedDoc.file.file,
					nodeId: 12,
					url: '',
				},
			},
		}

		wrapper.vm.openFile(signedDoc)
		wrapper.vm.openFile(missingUrlDoc)

		expect(openDocumentMock).toHaveBeenCalledWith({
			fileUrl: '/files/alice-passport.pdf',
			filename: 'alice-passport.pdf',
			nodeId: 10,
		})
		expect(showErrorMock).toHaveBeenCalledWith('File not found')
	})

	it('deletes a document and reloads the list', async () => {
		const wrapper = createWrapper()
		await flushPromises()

		await wrapper.vm.deleteDocument(signedDoc)
		await flushPromises()

		expect(axiosDeleteMock).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/id-docs/10')
		expect(axiosGetMock).toHaveBeenCalledTimes(2)
	})
})
