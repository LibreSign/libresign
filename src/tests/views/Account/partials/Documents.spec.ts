/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type * as documentsModule from '../../../../views/Account/partials/Documents.vue'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const loadStateMock = vi.fn()
const getCurrentUserMock = vi.fn()
const axiosGetMock = vi.fn().mockResolvedValue({ data: { ocs: { data: { data: [] } } } })

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (...args: unknown[]) => loadStateMock(...args),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => getCurrentUserMock(),
}))

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: axiosGetMock,
	},
}))

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string) => path),
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showWarning: vi.fn(),
	showSuccess: vi.fn(),
	getFilePickerBuilder: vi.fn(),
}))

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

type DocumentsComponent = typeof documentsModule.default

type DocumentsVm = {
	mdiFolder: string
	mdiUpload: string
	mdiDelete: string
}

type DocumentsWrapper = VueWrapper<any> & {
	vm: DocumentsVm
}

let Documents: DocumentsComponent

beforeAll(async () => {
	({ default: Documents } = await import('../../../../views/Account/partials/Documents.vue'))
})

describe('Documents', () => {
	beforeEach(() => {
		loadStateMock.mockReset()
		getCurrentUserMock.mockReset()
		axiosGetMock.mockClear()
	})

	it.each([
		['authenticated account', { uid: 'account-signer' }, '', true],
		['external signer', null, 'external-request-uuid', false],
	])('shows the rejection reason and replacement action without reviewer identity for %s', async (
		_signerType,
		currentUser,
		signRequestUuid,
		canPickFromFiles,
	) => {
		loadStateMock.mockImplementation((_app: string, key: string, fallback: unknown) => {
			if (key === 'config') {
				return { identificationDocumentsFlow: true }
			}
			return fallback
		})
		getCurrentUserMock.mockReturnValue(currentUser)
		axiosGetMock.mockResolvedValueOnce({ data: { ocs: { data: { data: [{
			nodeId: 55,
			status: 1,
			statusText: 'rejected',
			file_type: { key: 'IDENTIFICATION', type: 'IDENTIFICATION', name: 'Identification Document' },
			rejection: {
				reason: 'This identification document is expired',
				at: '2026-11-10T10:00:00Z',
				by: 'private-reviewer-uid',
			},
		}] } } } })
		const wrapper = mount(Documents, {
			props: { signRequestUuid },
			global: {
				stubs: {
					NcButton: { template: '<button><slot /><slot name="icon" /></button>' },
					NcNoteCard: { template: '<div class="note"><slot /></div>' },
					NcLoadingIcon: true,
					NcIconSvgWrapper: true,
				},
			},
		})
		await flushPromises()

		expect(axiosGetMock).toHaveBeenCalledWith('/apps/libresign/api/v1/id-docs', {
			params: signRequestUuid ? { uuid: signRequestUuid } : {},
		})
		expect(wrapper.text()).toContain('This identification document is expired')
		expect(wrapper.text()).toContain('Upload a replacement.')
		expect(wrapper.text()).not.toContain('private-reviewer-uid')
		const actionLabels = wrapper.findAll('button').map((button) => button.text().trim())
		expect(actionLabels).toContain('Upload file')
		expect(actionLabels.includes('Choose from Files')).toBe(canPickFromFiles)
		expect(actionLabels).not.toContain('Delete file')
	})

	it('registers icon wrapper and exposes mdi icon paths used in template', async () => {
		loadStateMock.mockImplementation((_app: string, key: string, fallback: unknown) => {
			if (key === 'config') {
				return { identificationDocumentsFlow: true }
			}
			return fallback
		})
		getCurrentUserMock.mockReturnValue({ uid: 'user' })

		const wrapper = mount(Documents, {
			global: {
				stubs: {
					NcButton: { template: '<button><slot /><slot name="icon" /></button>' },
					NcNoteCard: { template: '<div><slot /></div>' },
					NcLoadingIcon: true,
					NcIconSvgWrapper: { name: 'NcIconSvgWrapper', props: ['path'], template: '<i class="icon" :data-path="path" />' },
				},
			},
		}) as DocumentsWrapper
		await flushPromises()

		expect(wrapper.findAll('.icon')).toHaveLength(2)
		expect(wrapper.vm.mdiFolder).toBeTruthy()
		expect(wrapper.vm.mdiUpload).toBeTruthy()
		expect(wrapper.vm.mdiDelete).toBeTruthy()
	})
})
