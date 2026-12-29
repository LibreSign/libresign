/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FileEntrySource } from '../../../composables/useFileEntry.js'

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FileEntryActions from '../../../views/FilesList/FileEntry/FileEntryActions.vue'

type FileDetailMock = Partial<FileEntrySource> & {
	id: number
}

const getCurrentUserMock = vi.hoisted(() => vi.fn(() => ({ uid: 'admin' })))
const addSelfMock = vi.hoisted(() => vi.fn(async () => ({ success: true })))

const showErrorMock = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({ showError: showErrorMock }))

const openDocumentMock = vi.fn()

const actionsMenuStoreMock = {
	opened: null as number | null,
}

const filesStoreMock = {
	files: {
		1: {
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
		},
	},
	canRequestSign: true,
	canSign: vi.fn(() => true),
	canValidate: vi.fn(() => true),
	canDelete: vi.fn(() => true),
	isOriginalFileDeleted: vi.fn(() => false),
	selectFile: vi.fn(),
	fetchFileDetail: vi.fn(async () => ({
		id: 1,
		uuid: 'file-uuid',
		name: 'contract.pdf',
		nodeId: 17,
		nodeType: 'file',
		signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
		settings: { isApprover: false },
	} as FileDetailMock)),
	getAllFiles: vi.fn(async () => ({
		1: { id: 1, uuid: 'file-uuid' },
	})),
	delete: vi.fn(async () => undefined),
	rename: vi.fn(async () => undefined),
}

const policiesStoreMock = {
	getEffectiveValue: vi.fn(() => [{ name: 'account', enabled: true }]),
	fetchEffectivePolicies: vi.fn(async () => undefined),
}

const sidebarStoreMock = {
	hideSidebar: vi.fn(),
	activeSignTab: vi.fn(),
	activeRequestSignatureTab: vi.fn(),
}

const signStoreMock = {
	setFileToSign: vi.fn(),
}

const routerPushMock = vi.fn()

vi.mock('vue-router', () => ({
	useRouter: vi.fn(() => ({
		push: routerPushMock,
	})),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: getCurrentUserMock,
}))

vi.mock('@nextcloud/l10n', () => globalThis.mockNextcloudL10n())

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app: string, _key: string, defaultValue: unknown) => defaultValue),
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((path: string, params?: Record<string, string>) => path.replace('{uuid}', params?.uuid ?? '')),
}))

vi.mock('../../../utils/viewer.js', () => ({
	openDocument: vi.fn((...args: unknown[]) => openDocumentMock(...args)),
}))

vi.mock('../../../store/actionsmenu.js', () => ({
	useActionsMenuStore: vi.fn(() => actionsMenuStoreMock),
}))

vi.mock('../../../store/files.js', () => ({
	useFilesStore: vi.fn(() => filesStoreMock),
}))

vi.mock('../../../store/sidebar.js', () => ({
	useSidebarStore: vi.fn(() => sidebarStoreMock),
}))

vi.mock('../../../store/policies.ts', () => ({
	usePoliciesStore: vi.fn(() => policiesStoreMock),
}))

vi.mock('../../../services/selfSigning.ts', () => ({
	isAccountIdentificationEnabled: vi.fn((value: unknown) => Array.isArray(value)
		&& value.some((entry) => entry.name === 'account' && entry.enabled)),
	addCurrentAccountAsSigner: addSelfMock,
}))

vi.mock('../../../store/sign.js', () => ({
	useSignStore: vi.fn(() => signStoreMock),
}))

vi.mock('@nextcloud/vue/components/NcActions', () => ({
	default: {
		name: 'NcActions',
		template: '<div class="nc-actions-stub"><slot /></div>',
	},
}))

vi.mock('@nextcloud/vue/components/NcActionButton', () => ({
	default: {
		name: 'NcActionButton',
		emits: ['click'],
		template: '<button class="nc-action-button-stub" @click="$emit(\'click\')"><slot /><slot name="icon" /></button>',
	},
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: {
		name: 'NcButton',
		emits: ['click'],
		template: '<button class="nc-button-stub" @click="$emit(\'click\')"><slot /><slot name="icon" /></button>',
	},
}))

vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
	default: {
		name: 'NcCheckboxRadioSwitch',
		template: '<label class="checkbox-radio-switch-stub"><slot /></label>',
	},
}))

vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: {
		name: 'NcDialog',
		template: '<div class="nc-dialog-stub"><slot /><slot name="actions" /></div>',
	},
}))

vi.mock('@nextcloud/vue/components/NcIconSvgWrapper', () => ({
	default: {
		name: 'NcIconSvgWrapper',
		template: '<i class="nc-icon-svg-wrapper-stub" />',
	},
}))

vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({
	default: {
		name: 'NcLoadingIcon',
		template: '<span class="nc-loading-icon-stub" />',
	},
}))

describe('FileEntryActions.vue', () => {
	const source = {
		id: 1,
		uuid: 'file-uuid',
		name: 'contract.pdf',
		nodeId: 17,
		nodeType: 'file',
		status: 1,
		statusText: 'Pending',
		signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
		settings: { isApprover: false },
	}

	const createWrapper = () => mount(FileEntryActions, {
		props: {
			opened: false,
			source,
			loading: false,
		},
	})

	beforeEach(() => {
		getCurrentUserMock.mockReset()
		getCurrentUserMock.mockReturnValue({ uid: 'admin' })
		actionsMenuStoreMock.opened = null
		filesStoreMock.files[1] = { ...source }
		filesStoreMock.canRequestSign = true
		policiesStoreMock.getEffectiveValue.mockReturnValue([{ name: 'account', enabled: true }])
		policiesStoreMock.fetchEffectivePolicies.mockClear()
		addSelfMock.mockClear()
		filesStoreMock.canSign.mockReturnValue(true)
		filesStoreMock.canValidate.mockReturnValue(true)
		filesStoreMock.canDelete.mockReturnValue(true)
		filesStoreMock.isOriginalFileDeleted.mockReturnValue(false)
		filesStoreMock.selectFile.mockReset()
		filesStoreMock.fetchFileDetail.mockClear()
		filesStoreMock.getAllFiles.mockClear()
		filesStoreMock.delete.mockReset()
		filesStoreMock.rename.mockReset()
		sidebarStoreMock.hideSidebar.mockReset()
		sidebarStoreMock.activeSignTab.mockReset()
		sidebarStoreMock.activeRequestSignatureTab.mockReset()
		signStoreMock.setFileToSign.mockReset()
		routerPushMock.mockReset()
		openDocumentMock.mockReset()
	})

	it('registers the default action menu on mount', async () => {
		const wrapper = createWrapper()
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.enabledMenuActions.map((action: { id: string }) => action.id)).toEqual([
			'request-signature',
			'sign-myself',
			'details',
			'rename',
			'validate',
			'sign',
			'delete',
			'open',
		])
	})

	it('shows self signing only for unsigned requests with account identification enabled', async () => {
		const wrapper = createWrapper()
		expect(wrapper.vm.visibleIf({ id: 'sign-myself' })).toBe(false)
		await wrapper.setProps({ source: { ...source, signers: [], signersCount: 0 } })
		expect(wrapper.vm.visibleIf({ id: 'sign-myself' })).toBe(true)
		await wrapper.setProps({ source: { ...source, nodeType: 'envelope', signers: [], signersCount: 0 } })
		expect(wrapper.vm.visibleIf({ id: 'sign-myself' })).toBe(false)
		await wrapper.setProps({ source: { ...source, signers: [], signersCount: 0 } })
		policiesStoreMock.getEffectiveValue.mockReturnValue([{ name: 'account', enabled: false }])
		expect(wrapper.vm.visibleIf({ id: 'sign-myself' })).toBe(false)
		filesStoreMock.canRequestSign = false
		expect(wrapper.vm.visibleIf({ id: 'sign-myself' })).toBe(false)
	})

	it('routes self signing into the normal draft request, never directly into signing', async () => {
		const wrapper = createWrapper()
		await wrapper.vm.onActionClick({ id: 'sign-myself' })
		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(sidebarStoreMock.activeRequestSignatureTab).toHaveBeenCalledOnce()
		expect(policiesStoreMock.fetchEffectivePolicies).toHaveBeenCalledOnce()
		expect(addSelfMock).toHaveBeenCalledExactlyOnceWith(
			expect.anything(),
			expect.anything(),
			{ readyToSign: true },
		)
		expect(signStoreMock.setFileToSign).not.toHaveBeenCalled()
		expect(routerPushMock).not.toHaveBeenCalled()
	})

	it('shows request-signature instead of details when the file has no signers', async () => {
		const wrapper = createWrapper()
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.visibleIf({ id: 'request-signature' })).toBe(false)
		expect(wrapper.vm.visibleIf({ id: 'details' })).toBe(true)

		await wrapper.setProps({
			source: {
				...source,
				signers: [],
			},
		})

		expect(wrapper.vm.visibleIf({ id: 'request-signature' })).toBe(true)
		expect(wrapper.vm.visibleIf({ id: 'details' })).toBe(false)
	})

	it('hides request-signature when the user cannot request signatures', async () => {
		filesStoreMock.canRequestSign = false
		const wrapper = createWrapper()
		await wrapper.setProps({
			source: {
				...source,
				signers: [],
			},
		})

		expect(wrapper.vm.visibleIf({ id: 'request-signature' })).toBe(false)
	})

	it('opens the sign flow for the current signer', async () => {
		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'sign' })

		expect(sidebarStoreMock.hideSidebar).not.toHaveBeenCalled()
		expect(filesStoreMock.fetchFileDetail).toHaveBeenCalledWith({
			fileId: 1,
			force: true,
		})
		expect(signStoreMock.setFileToSign).toHaveBeenCalledWith(expect.objectContaining({
			id: 1,
			uuid: 'file-uuid',
		}))
		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'SignPDF',
			params: { uuid: 'sign-request-uuid' },
		})
		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(sidebarStoreMock.activeSignTab).toHaveBeenCalledTimes(1)
		expect(sidebarStoreMock.activeRequestSignatureTab).not.toHaveBeenCalled()
	})

	it('opens the sign sidebar from details when the current user can sign but cannot manage the request', async () => {
		filesStoreMock.canRequestSign = false
		const detailedFile = {
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			status: 1,
			statusText: 'Ready to sign',
			signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
			visibleElements: [],
			settings: { isApprover: false },
		}
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce(detailedFile)

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'details' })

		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(filesStoreMock.fetchFileDetail).toHaveBeenCalledWith({
			fileId: 1,
			force: true,
		})
		expect(signStoreMock.setFileToSign).toHaveBeenCalledWith(detailedFile)
		expect(sidebarStoreMock.activeSignTab).toHaveBeenCalledTimes(1)
		expect(sidebarStoreMock.activeRequestSignatureTab).not.toHaveBeenCalled()
		expect(routerPushMock).not.toHaveBeenCalled()
	})

	it('opens the request sidebar from details when the requester is also a signer', async () => {
		const detailedFile = {
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			status: 1,
			statusText: 'Ready to sign',
			requested_by: { userId: 'admin' },
			signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
			visibleElements: [],
			settings: { isApprover: false },
		}
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce(detailedFile)

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'details' })

		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(signStoreMock.setFileToSign).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeSignTab).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeRequestSignatureTab).toHaveBeenCalledTimes(1)
		expect(routerPushMock).not.toHaveBeenCalled()
	})

	it('closes details instead of opening an empty sidebar when the file is signed and the user cannot request signatures', async () => {
		filesStoreMock.canRequestSign = false
		filesStoreMock.canSign.mockReturnValue(false)
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce({
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			status: 3,
			statusText: 'Signed',
			signers: [{ me: true, sign_request_uuid: 'sign-request-uuid' }],
			visibleElements: [],
			settings: { isApprover: false },
		})

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'details' })

		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(signStoreMock.setFileToSign).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeSignTab).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeRequestSignatureTab).not.toHaveBeenCalled()
		expect(sidebarStoreMock.hideSidebar).toHaveBeenCalledTimes(1)
	})

	it('keeps request-signature on the request sidebar', async () => {
		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'request-signature' })

		expect(filesStoreMock.selectFile).toHaveBeenCalledWith(1)
		expect(filesStoreMock.fetchFileDetail).not.toHaveBeenCalled()
		expect(signStoreMock.setFileToSign).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeSignTab).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeRequestSignatureTab).toHaveBeenCalledTimes(1)
	})

	it('does not open request-signature when the user lacks permission', async () => {
		filesStoreMock.canRequestSign = false
		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'request-signature' })

		expect(filesStoreMock.selectFile).not.toHaveBeenCalled()
		expect(sidebarStoreMock.activeRequestSignatureTab).not.toHaveBeenCalled()
	})

	it('closes the sidebar before routing to validation', async () => {
		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'validate' })

		expect(sidebarStoreMock.hideSidebar).toHaveBeenCalledTimes(1)
		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'ValidationFile',
			params: { uuid: 'file-uuid' },
		})
	})

	it('uses the current signer sign_request_uuid from file detail', async () => {
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce({
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			signers: [{ me: true, sign_request_uuid: 'signer-uuid' }],
			settings: { isApprover: false },
		})

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'sign' })

		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'SignPDF',
			params: { uuid: 'signer-uuid' },
		})
	})

	it('uses the file uuid for approver signing routes', async () => {
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce({
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			signers: [],
			settings: { isApprover: true },
		})

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'sign' })

		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'SignPDF',
			params: { uuid: 'file-uuid' },
		})
	})

	it('does not route when the detail has no current signer uuid and the viewer is not an approver', async () => {
		filesStoreMock.fetchFileDetail.mockResolvedValueOnce({
			id: 1,
			uuid: 'file-uuid',
			name: 'contract.pdf',
			nodeId: 17,
			nodeType: 'file',
			signers: [],
			settings: { isApprover: false },
		})

		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'sign' })

		expect(routerPushMock).not.toHaveBeenCalled()
		expect(signStoreMock.setFileToSign).not.toHaveBeenCalled()
	})

	it('routes validation, rename and open actions to the expected targets', async () => {
		const wrapper = createWrapper()

		await wrapper.vm.onActionClick({ id: 'validate' })
		await wrapper.vm.onActionClick({ id: 'rename' })
		await wrapper.vm.onActionClick({ id: 'open' })

		expect(routerPushMock).toHaveBeenCalledWith({
			name: 'ValidationFile',
			params: { uuid: 'file-uuid' },
		})
		expect(wrapper.emitted('start-rename')).toBeTruthy()
		expect(openDocumentMock).toHaveBeenCalledWith({
			fileUrl: '/apps/libresign/p/pdf/file-uuid',
			filename: 'contract.pdf',
			nodeId: 17,
		})
	})

	it('shows the refusal and enables the dialog again', async () => {
		const wrapper = createWrapper()
		const message = 'This document is being signed.'
		filesStoreMock.delete.mockRejectedValueOnce({ response: { data: { ocs: { data: { message } } } } })

		await wrapper.vm.doDelete()

		expect(showErrorMock).toHaveBeenCalledWith(message)
		expect(wrapper.vm.deleting).toBe(false)
	})

	it('confirms deletion through the store and clears the deleting state', async () => {
		const wrapper = createWrapper()

		wrapper.vm.confirmDelete = true
		wrapper.vm.deleteFile = false
		await wrapper.vm.doDelete()

		expect(filesStoreMock.delete).toHaveBeenCalledWith(source, false)
		expect(wrapper.vm.deleting).toBe(false)
	})

	it.each([
		['closes', false],
		['opens from its button', true],
	])('resets the right-click menu position when the menu %s', (_action, open) => {
		const appContent = document.createElement('main')
		appContent.className = 'app-content'
		appContent.style.setProperty('--mouse-pos-x', '100px')
		appContent.style.setProperty('--mouse-pos-y', '200px')
		document.body.appendChild(appContent)
		actionsMenuStoreMock.opened = open ? 2 : 1
		const wrapper = mount(FileEntryActions, {
			props: {
				opened: false,
				source,
				loading: false,
			},
			attachTo: appContent,
		})

		wrapper.findComponent({ name: 'NcActions' }).vm.$emit('update:open', open)

		expect(actionsMenuStoreMock.opened).toBe(open ? 1 : null)
		expect(appContent.style.getPropertyValue('--mouse-pos-x')).toBe('')
		expect(appContent.style.getPropertyValue('--mouse-pos-y')).toBe('')
		wrapper.unmount()
		appContent.remove()
	})
})
