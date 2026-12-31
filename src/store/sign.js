/*!
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { FILE_STATUS } from '../constants.js'
import { isIdDocApprovalContext } from '../utils/signRequestUuid.ts'
import { useFilesStore } from './files.js'
import { useIdentificationDocumentStore } from './identificationDocument.js'
import { useSidebarStore } from './sidebar.js'
import { useSignMethodsStore } from './signMethods.js'

/** @typedef {import('../types/index').SignatureMethodsRecord} SignatureMethodsRecord */

/**
 * @typedef {{
 * 	signRequestId?: number
 * 	displayName?: string
 * 	email?: string
 * 	sign_request_uuid?: string | null
 * 	metadata?: { signingMethodRequirement?: 'libresign' | 'external_certificate' | 'signer_choice', deviceGeolocationRequirement?: string, geolocation?: { device?: import('../helpers/signerGeolocation').DeviceReportedLocation } }
 * 	identifyMethods?: Array<{ method: string, value: string, requirement?: string }>
 * 	me?: boolean
 * 	displayStatus?: string
 * 	status?: number
 * 	statusText?: string
 * 	signed?: string | null | boolean | unknown[]
 * 	signatureMethods?: SignatureMethodsRecord
 * 	identifyMethods?: Array<{ method: string, value: string, requirement?: string }>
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
			? file.signers.find((row) => row?.me === true)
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
		parseSignResponse,
		parseSignError,
		clearSigningErrors,
		setSigningErrors,
	}
})
