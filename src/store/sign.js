/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { generateOcsUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'

import { useFilesStore } from './files.js'
import { useSidebarStore } from './sidebar.js'
import { useSignMethodsStore } from './signMethods.js'
import { useIdentificationDocumentStore } from './identificationDocument.js'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../constants.js'
import { getStatusLabel } from '../utils/fileStatus.js'
import { isIdDocApprovalContext } from '../utils/signRequestUuid.ts'

/** @typedef {import('../types/index').SignatureMethodsRecord} SignatureMethodsRecord */

/**
 * @typedef {{
 * 	signRequestId?: number
 * 	displayName?: string
 * 	email?: string
 * 	sign_request_uuid?: string | null
 * 	me?: boolean
 * 	displayStatus?: string
 * 	status?: number
 * 	statusText?: string
 * 	signed?: string | null | boolean | unknown[]
 * 	signatureMethods?: SignatureMethodsRecord
 * }} SignDocumentSigner
 */

/**
 * @typedef {Record<string, unknown> & {
 * 	canSign?: boolean
 * 	canRequestSign?: boolean
 * 	phoneNumber?: string
 * 	hasSignatureFile?: boolean
 * 	isApprover?: boolean
 * 	needIdentificationDocuments?: boolean
 * 	identificationDocumentsWaitingApproval?: boolean
 * 	signatureMethods?: SignatureMethodsRecord
 * }} SignDocumentSettings
 */

/**
 * @typedef {{
 * 	elementId?: number
 * 	signRequestId?: number
 * 	fileId?: number
 * 	type?: string | null
 * 	coordinates?: {
 * 		page?: number | string
 * 		left?: number | string
 * 		top?: number | string
 * 		width?: number | string
 * 		height?: number | string
 * 	}
 * }} SignDocumentVisibleElement
 */

/**
 * @typedef {{
 * 	id?: number
 * 	name?: string
 * 	file?: string | Record<string, unknown> | null
 * 	metadata?: Record<string, unknown> | null
 * 	status?: number | string
 * 	statusText?: string
 * 	signers?: SignDocumentSigner[]
 * 	visibleElements?: SignDocumentVisibleElement[]
 * }} SignDocumentFile
 */

/**
 * @typedef {{
 * 	id?: number
 * 	name?: string
 * 	description?: string
 * 	uuid?: string | null
 * 	nodeId?: number
 * 	nodeType?: string
 * 	status?: number | string
 * 	statusText?: string
 * 	url?: string
 * 	metadata?: Record<string, unknown> | null
 * 	canSign?: boolean
 * 	signatureMethods?: SignatureMethodsRecord
 * 	settings?: SignDocumentSettings
 * 	files?: SignDocumentFile[]
 * 	signers?: SignDocumentSigner[]
 * 	visibleElements?: SignDocumentVisibleElement[]
 * }} SignDocument
 */

/**
 * @typedef {Record<string, unknown> & {
 * 	message?: string
 * 	code?: number | string
 * }} SignError
 */
const defaultState = {
	errors: /** @type {SignError[]} */ ([]),
	document: /** @type {SignDocument | undefined} */ (undefined),
	mounted: false,
	pendingAction: null,
}

export const useSignStore = defineStore('sign', () => {
	const errors = ref([...defaultState.errors])
	const document = ref(/** @type {SignDocument | undefined} */ (defaultState.document))
	const mounted = ref(defaultState.mounted)
	const pendingAction = ref(defaultState.pendingAction)

	// Whether the viewer may sign now is decided by the backend
	// (settings.canSign): it applies the signing order and knows the real state
	// of the viewer's own entry, which the signers list may present redacted
	// while a rejection is hidden (#8388).
	const ableToSign = computed(() => {
		const allowedStatuses = [FILE_STATUS.ABLE_TO_SIGN, FILE_STATUS.PARTIAL_SIGNED]
		if (!allowedStatuses.includes(Number(document.value?.status))) {
			return false
		}

		// Prefer settings.canSign (validate), then top-level canSign (file list).
		if (!document.value?.settings?.canSign && document.value?.canSign !== true) {
			return false
		}

		const identificationDocumentStore = useIdentificationDocumentStore()
		if (identificationDocumentStore.isDocumentPending()) {
			return false
		}

		return true
	})

	const getSignatureMethodsForFile = (file) => {
		const pickMethods = (value) => {
			if (!value || typeof value !== 'object' || Array.isArray(value)) {
				return null
			}
			return Object.keys(value).length > 0 ? value : null
		}

		const currentUserAsSigner = Array.isArray(file?.signers)
			? file.signers.find(row => row?.me === true)
			: null
		return pickMethods(currentUserAsSigner?.signatureMethods)
			|| pickMethods(file?.signatureMethods)
			|| pickMethods(file?.settings?.signatureMethods)
			|| {}
	}

	const setFileToSign = (file) => {
		if (file) {
			errors.value = []
			document.value = file
			mounted.value = true

			const sidebarStore = useSidebarStore()
			sidebarStore.activeSignTab()

			const signMethodsStore = useSignMethodsStore()
			signMethodsStore.settings = getSignatureMethodsForFile(file)
			return
		}

		useSignStore().reset()
	}

	const initFromState = async () => {
		errors.value = loadState('libresign', 'errors', [])

		const file = {
			id: loadState('libresign', 'id', 0),
			name: loadState('libresign', 'filename', ''),
			description: loadState('libresign', 'description', ''),
			status: loadState('libresign', 'status', 0),
			statusText: loadState('libresign', 'statusText', ''),
			nodeId: loadState('libresign', 'nodeId', 0),
			nodeType: loadState('libresign', 'nodeType', 'file'),
			uuid: loadState('libresign', 'uuid', null),
			signers: loadState('libresign', 'signers', []),
			visibleElements: loadState('libresign', 'visibleElements', []),
			metadata: loadState('libresign', 'metadata', {}),
			settings: { canSign: loadState('libresign', 'canSign', false) },
		}

		const filesStore = useFilesStore()
		const sidebarStore = useSidebarStore()
		await filesStore.addFile(file)
		filesStore.selectFile(file.id)
		setFileToSign(file)
		sidebarStore.activeSignTab()
	}

	const reset = () => {
		errors.value = []
		document.value = defaultState.document
		mounted.value = defaultState.mounted
		const sidebarStore = useSidebarStore()
		sidebarStore.setActiveTab()
	}

	const queueAction = (action) => {
		pendingAction.value = action
	}

	const clearPendingAction = () => {
		pendingAction.value = null
	}

	const buildSignUrl = (signRequestUuid, options = {}) => {
		const { documentId } = options

		let url
		if (signRequestUuid) {
			url = generateOcsUrl('/apps/libresign/api/v1/sign/uuid/{uuid}', { uuid: signRequestUuid }) + '?async=true'
		} else {
			url = generateOcsUrl('/apps/libresign/api/v1/sign/file_id/{id}', { id: documentId }) + '?async=true'
		}

		if (isIdDocApprovalContext(document.value, signRequestUuid)) {
			url += '&idDocApproval=true'
		}

		return url
	}

	/**
	 * Same route/context decision as buildSignUrl().
	 *
	 * @param {string} signRequestUuid
	 * @return {string}
	 */
	const buildRequestCodeUrl = (signRequestUuid) => {
		let url = generateOcsUrl('/apps/libresign/api/v1/sign/uuid/{uuid}/code', { uuid: signRequestUuid })
		if (isIdDocApprovalContext(document.value, signRequestUuid)) {
			url += '?idDocApproval=true'
		}
		return url
	}

	const parseSignResponse = (data) => {
		const responseData = data.ocs?.data

		if (responseData?.job?.status === 'SIGNING_IN_PROGRESS') {
			return {
				status: 'signingInProgress',
				data: responseData,
			}
		}

		if (responseData?.action === 3500) {
			return {
				status: 'signed',
				data: responseData,
			}
		}

		return {
			status: 'unknown',
			data: responseData,
		}
	}

	const parseSignError = (error) => {
		const errorData = error.response?.data?.ocs?.data
		const action = errorData?.action

		if (action === 4000) {
			return {
				type: 'missingCertification',
				action,
				errors: errorData?.errors || [],
			}
		}

		return {
			type: 'signError',
			action,
			errors: errorData?.errors || [],
		}
	}

	const submitSignature = async (payload, signRequestUuid, options = {}) => {
		const url = buildSignUrl(signRequestUuid, options)
		try {
			const response = await axios.post(url, payload)
			return parseSignResponse(response.data)
		} catch (error) {
			throw parseSignError(error)
		}
	}

	/**
	 * Build the reject endpoint URL for either the public signer UUID flow or the authenticated file flow.
	 *
	 * @param {string | null | undefined} signRequestUuid
	 * @param {{ documentId?: number | string | null }} [options]
	 * @return {string}
	 */
	const buildRejectUrl = (signRequestUuid, options = {}) => {
		const { documentId = document.value?.id } = options

		if (signRequestUuid) {
			return generateOcsUrl('/apps/libresign/api/v1/sign/uuid/{uuid}/reject', { uuid: signRequestUuid })
		}

		return generateOcsUrl('/apps/libresign/api/v1/sign/file_id/{fileId}/reject', { fileId: documentId })
	}

	/**
	 * Submit a signature rejection to the backend.
	 *
	 * @param {{ comment?: string, privateComment?: boolean }} payload
	 * @param {string | null | undefined} signRequestUuid
	 * @param {{ documentId?: number | string | null }} [options]
	 * @return {Promise<{ message: string, signRequestId: number, status: number, statusText: string, rejectedAt: string, workflowCanceled: boolean }>}
	 */
	const submitRejection = async (payload, signRequestUuid, options = {}) => {
		const url = buildRejectUrl(signRequestUuid, options)
		try {
			const response = await axios.post(url, {
				comment: typeof payload?.comment === 'string' ? payload.comment : '',
				privateComment: Boolean(payload?.privateComment),
			})
			return response.data?.ocs?.data
		} catch (error) {
			const message = error?.response?.data?.ocs?.data?.message
				|| error?.response?.data?.ocs?.meta?.message
				|| error?.message
				|| ''
			throw {
				type: 'rejectError',
				status: error?.response?.status,
				message,
				errors: message ? [{ message }] : [],
			}
		}
	}

	/**
	 * Update local signing document state strictly from the backend rejection outcome.
	 *
	 * @param {{ message?: string, signRequestId?: number, status?: number, statusText?: string, rejectedAt?: string, workflowCanceled?: boolean } | null | undefined} outcome
	 */
	const applyRejectionOutcome = (outcome) => {
		if (!document.value || !outcome) {
			return
		}

		const nextSignerStatus = typeof outcome.status === 'number'
			? outcome.status
			: SIGN_REQUEST_STATUS.REJECTED
		const updateSigners = (signers) => {
			if (!Array.isArray(signers)) {
				return signers
			}
			return signers.map((signer) => {
				const matches = (typeof outcome.signRequestId === 'number' && signer?.signRequestId === outcome.signRequestId)
					|| signer?.me === true
				if (!matches) {
					return signer
				}
				return {
					...signer,
					status: nextSignerStatus,
					statusText: outcome.statusText ?? signer.statusText,
					displayStatus: 'rejected',
				}
			})
		}

		const nextDoc = {
			...document.value,
			canSign: false,
			settings: {
				...(document.value.settings || {}),
				canSign: false,
			},
			signers: updateSigners(document.value.signers),
		}

		if (Array.isArray(document.value.files)) {
			nextDoc.files = document.value.files.map((childFile) => ({
				...childFile,
				...(outcome.workflowCanceled === true ? { status: FILE_STATUS.CANCELED } : {}),
				signers: updateSigners(childFile.signers),
			}))
		}

		if (outcome.workflowCanceled === true) {
			nextDoc.status = FILE_STATUS.CANCELED
			nextDoc.statusText = getStatusLabel(FILE_STATUS.CANCELED)
		}

		document.value = nextDoc
	}

	const clearSigningErrors = () => {
		errors.value = []
	}

	const setSigningErrors = (newErrors) => {
		errors.value = newErrors || []
	}

	return {
		errors,
		document,
		mounted,
		pendingAction,
		ableToSign,
		getSignatureMethodsForFile,
		initFromState,
		setFileToSign,
		reset,
		queueAction,
		clearPendingAction,
		submitSignature,
		buildSignUrl,
		buildRequestCodeUrl,
		buildRejectUrl,
		submitRejection,
		applyRejectionOutcome,
		parseSignResponse,
		parseSignError,
		clearSigningErrors,
		setSigningErrors,
	}
})
