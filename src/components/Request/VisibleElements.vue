<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcModal
		v-if="modal"
		:name="signaturePositionsModalTitle"
		:close-button-outside="true"
		size="full"
		@close="closeModal">
		<div v-if="filesStore.loading">
			<NcLoadingIcon :size="64" :name="loadingLabel" />
		</div>
		<div v-else class="visible-elements-container">
			<div class="sign-details">
				<div class="modal_name">
					<NcChip
						:text="statusLabel"
						:variant="isDraft ? 'warning' : 'primary'"
						:aria-label="documentStatusAriaLabel"
						no-close />
					<h2 class="name">
						{{ document.name }}
					</h2>
				</div>
				<span
					role="status"
					aria-live="polite"
					aria-atomic="true"
					class="sr-only">
					<template v-if="!isReadOnly && !signerSelected">{{ selectSignerPositionHint }}</template>
				</span>
				<p v-if="!isReadOnly && !signerSelected">
					<NcNoteCard
						type="info"
						:text="selectSignerPositionHint" />
				</p>
				<ul class="view-sign-detail__sidebar">
					<li
						v-if="signerSelected"
						:class="{ tip: signerSelected }">
						<span>{{ clickPlacementHint }}</span>
						<NcButton
							variant="primary"
							@click="stopAddSigner">
							{{ cancelLabel }}
						</NcButton>
					</li>
					<Signer
						v-for="({ signer, index }) in sidebarSigners"
						:key="index"
						:signer="signer"
						:require-request-permission="false"
						:class="{ disabled: isReadOnly || signerSelected }"
						@select="handleSignerSelect">
						<template #actions>
							<slot name="actions" v-bind="{ signer }" />
						</template>
					</Signer>
				</ul>
				<div class="sign-details__actions">
					<NcButton
						v-if="canSave"
						:variant="variantOfSaveButton"
						:wide="true"
						:class="{ disabled: signerSelected }"
						@click="save()">
						{{ saveLabel }}
					</NcButton>

					<NcButton
						v-if="canSign && !signerSelected"
						:variant="variantOfSignButton"
						:wide="true"
						@click="goToSign">
						{{ signLabel }}
					</NcButton>
				</div>
			</div>
			<PdfEditor
				v-if="!filesStore.loading && pdfEditorFiles.length > 0"
				ref="pdfEditor"
				width="100%"
				height="100%"
				:files="pdfEditorFiles"
				:file-names="pdfFileNames"
				:signers="pdfEditorSigners"
				:read-only="isReadOnly"
				@pdf-editor:end-init="updateSigners"
				@pdf-editor:adding-ended="handleAddingEnded"
				@pdf-editor:on-delete-signer="handleDeleteSigner" />
		</div>
	</NcModal>
</template>

<script setup lang="ts">
import type { EventHandler, Event as NextcloudEvent } from '@nextcloud/event-bus'
import type { ComponentPublicInstance } from 'vue'
import type { DocumentLike, FileLike, SignerLike } from '../../services/visibleElementsService.ts'
import type {
	IdentifyMethodRecord,
	LibresignCapabilities,
	RequestSignatureVisibleElementPayload,
	SignerSummaryRecord,
	ValidationMetadataRecord,
	VisibleElementRecord,
} from '../../types/index.ts'

import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { computed, getCurrentInstance, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import PdfEditor from '../PdfEditor/PdfEditor.vue'
import Signer from '../Signers/Signer.vue'
import { FILE_STATUS } from '../../constants.js'
import router from '../../router/router.ts'
import {
	aggregateVisibleElementsByFiles,
	findFileById,
	getFileSigners,
	getFileUrl,
	getVisibleElementsFromDocument,
	idsMatch,
} from '../../services/visibleElementsService.ts'
import { useFilesStore } from '../../store/files.js'
import { isSigningParticipant } from '../../utils/participantRole.ts'
import { getSigningRouteUuid } from '../../utils/signRequestUuid.ts'
import { ownsSavedVisibleElement } from '../PdfEditor/pdfEditorModel.ts'

type FilesStoreContract = ReturnType<typeof useFilesStore>
type EditableRequestFile = ReturnType<FilesStoreContract['getEditableFile']>
type EditableRequestChildFile = NonNullable<NonNullable<EditableRequestFile['files']>[number]>
type EditableRequestSigner = NonNullable<NonNullable<EditableRequestFile['signers']>[number]>

type EditableVisibleElementPayload = Omit<RequestSignatureVisibleElementPayload, 'type' | 'elementId'> & {
	type: 'signature'
	elementId?: RequestSignatureVisibleElementPayload['elementId']
}

type FilePageInfo = {
	id: number
	fileIndex: number
	startPage: number
	fileName: string
}

type PdfInput = string | Blob | ArrayBuffer | ArrayBufferView | Record<string, unknown>

type PdfObject = {
	id: string
	type: string
	x: number
	y: number
	width: number
	height: number
	signer?: SignerSummaryRecord | null
	visibleElement?: VisibleElementRecord | null
	visibleElementObjectId?: string
	documentIndex?: number
	pageNumber: number
}

type PdfElementsRef = {
	getAllObjects: (docIndex: number) => PdfObject[]
	pdfDocuments?: Array<{
		allObjects?: PdfObject[][]
	}>
	selectPage?: (docIndex: number, pageIndex: number) => void
	selectedDocIndex?: number
	selectedPageIndex?: number
	isAddingMode?: boolean
}

type PdfEditorRef = ComponentPublicInstance & {
	$refs?: { pdfElements?: PdfElementsRef }
	startAddingSigner?: (signer: SignerSummaryRecord | null | undefined, size: { width?: number, height?: number }) => boolean
	cancelAdding?: () => void
	addSigner?: (signer: SignerSummaryRecord, visibleElement: VisibleElementRecord, options?: { documentIndex?: number }) => Promise<void>
}

type FilesStore = Pick<ReturnType<typeof useFilesStore>, 'loading' | 'getFile' | 'getEditableFile' | 'saveOrUpdateSignatureRequest' | 'canRequestSign' | 'canSign' | 'isObservingOnly'> & {
	loading: boolean
	getFile: ReturnType<typeof useFilesStore>['getFile']
	getEditableFile: ReturnType<typeof useFilesStore>['getEditableFile']
	saveOrUpdateSignatureRequest: (payload: { visibleElements: EditableVisibleElementPayload[] }) => Promise<{ message: string }>
	canRequestSign: boolean
	canSign: ReturnType<typeof useFilesStore>['canSign']
	isObservingOnly: ReturnType<typeof useFilesStore>['isObservingOnly']
}

defineOptions({
	name: 'VisibleElements',
})

function isIdentifyMethodRecord(value: unknown): value is IdentifyMethodRecord {
	const candidate = toRecord(value)
	return candidate !== null
		&& typeof candidate.method === 'string'
		&& typeof candidate.value === 'string'
		&& (
			candidate.requirement === undefined
			|| candidate.requirement === 'required'
			|| candidate.requirement === 'optional'
		)
}

function normalizeVisibleElement(element: unknown): VisibleElementRecord | null {
	const candidate = toRecord(element)
	const coordinates = toRecord(candidate?.coordinates)
	if (!candidate || !coordinates || candidate.type !== 'signature') {
		return null
	}

	const page = Number(coordinates.page)
	const left = Number(coordinates.left)
	const top = Number(coordinates.top)
	const fileId = Number(candidate.fileId)
	const signRequestId = Number(candidate.signRequestId)
	const elementId = Number(candidate.elementId)
	const width = coordinates.width === undefined ? undefined : Number(coordinates.width)
	const height = coordinates.height === undefined ? undefined : Number(coordinates.height)

	if (![page, left, top, fileId, signRequestId, elementId].every(Number.isFinite)) {
		return null
	}

	if ((width !== undefined && !Number.isFinite(width)) || (height !== undefined && !Number.isFinite(height))) {
		return null
	}

	return {
		type: 'signature',
		elementId,
		fileId,
		signRequestId,
		coordinates: {
			page,
			left,
			top,
			...(width !== undefined ? { width } : {}),
			...(height !== undefined ? { height } : {}),
		},
	}
}

function normalizeVisibleElementList(elements: unknown): VisibleElementRecord[] | undefined {
	if (!Array.isArray(elements)) {
		return undefined
	}

	return elements
		.map(normalizeVisibleElement)
		.filter((element): element is VisibleElementRecord => element !== null)
}

function toRecord(value: unknown): Record<string, unknown> | null {
	return typeof value === 'object' && value !== null ? value as Record<string, unknown> : null
}

function getUrlValue(value: unknown): string | undefined {
	const candidate = toRecord(value)
	return candidate && typeof candidate.url === 'string' ? candidate.url : undefined
}

function normalizeMetadata(metadata: unknown): Partial<ValidationMetadataRecord> | undefined {
	const candidate = toRecord(metadata)
	return candidate ? candidate as Partial<ValidationMetadataRecord> : undefined
}

function normalizeEditableRequestSigner(signer: unknown): EditableRequestSigner | null {
	const candidate = toRecord(signer)
	if (!candidate) {
		return null
	}

	return {
		signRequestId: Number.isFinite(Number(candidate.signRequestId)) ? Number(candidate.signRequestId) : 0,
		displayName: typeof candidate.displayName === 'string' ? candidate.displayName : '',
		email: typeof candidate.email === 'string' ? candidate.email : '',
		signed: null,
		status: Number.isFinite(Number(candidate.status)) ? Number(candidate.status) : 0,
		statusText: typeof candidate.statusText === 'string' ? candidate.statusText : '',
		identifyMethods: Array.isArray(candidate.identifyMethods)
			? candidate.identifyMethods.filter(isIdentifyMethodRecord)
			: undefined,
		localKey: typeof candidate.localKey === 'string' ? candidate.localKey : undefined,
		me: typeof candidate.me === 'boolean' ? candidate.me : undefined,
		visibleElements: normalizeVisibleElementList(candidate.visibleElements),
	}
}

function toVisibleElementsSigner(signer: unknown): SignerLike | null {
	const normalizedSigner = normalizeEditableRequestSigner(signer)
	if (!normalizedSigner) {
		return null
	}

	return {
		signRequestId: normalizedSigner.signRequestId,
		displayName: normalizedSigner.displayName,
		email: normalizedSigner.email,
		identifyMethods: normalizedSigner.identifyMethods,
		signed: normalizedSigner.signed,
		status: normalizedSigner.status,
		statusText: normalizedSigner.statusText,
		me: normalizedSigner.me,
		localKey: normalizedSigner.localKey,
		visibleElements: normalizeVisibleElementList(normalizedSigner.visibleElements) ?? null,
	}
}

function toSignerSummaryRecord(signer: SignerLike | EditableRequestSigner | ReturnType<typeof getFileSigners>[number] | null | undefined): SignerSummaryRecord | null {
	if (!signer) {
		return null
	}

	return {
		signRequestId: Number.isFinite(Number(signer.signRequestId)) ? Number(signer.signRequestId) : 0,
		displayName: signer.displayName ?? '',
		email: signer.email ?? '',
		signed: null,
		status: 0,
		displayStatus: 'draft',
		statusText: '',
		...(Array.isArray(signer.identifyMethods) ? { identifyMethods: signer.identifyMethods } : {}),
	}
}

function normalizeEditableRequestFile(file: unknown): EditableRequestChildFile | null {
	const candidate = toRecord(file)
	if (!candidate) {
		return null
	}

	const id = typeof candidate.id === 'number' ? candidate.id : Number(candidate.id)
	const name = typeof candidate.name === 'string' ? candidate.name : undefined
	const nestedFiles = Array.isArray(candidate.files)
		? candidate.files.map(normalizeEditableRequestFile).filter((row): row is EditableRequestChildFile => row !== null)
		: undefined
	const signers = Array.isArray(candidate.signers)
		? candidate.signers.map(normalizeEditableRequestSigner).filter((row): row is EditableRequestSigner => row !== null)
		: undefined
	const nestedFileReference = typeof candidate.file === 'object' && candidate.file !== null
		? normalizeEditableRequestFile(candidate.file)
		: undefined
	const fileReference = typeof candidate.file === 'string' || candidate.file === null
		? candidate.file
		: nestedFileReference && Object.keys(nestedFileReference).length > 0
			? nestedFileReference
			: undefined
	const url = getUrlValue(candidate)

	return {
		...(Number.isFinite(id) ? { id } : {}),
		...(name !== undefined ? { name } : {}),
		...(url !== undefined ? { url } : {}),
		...(fileReference !== undefined ? { file: fileReference } : {}),
		...(nestedFiles !== undefined ? { files: nestedFiles } : {}),
		...(normalizeMetadata(candidate.metadata) !== undefined ? { metadata: normalizeMetadata(candidate.metadata) } : {}),
		...(normalizeVisibleElementList(candidate.visibleElements) !== undefined ? { visibleElements: normalizeVisibleElementList(candidate.visibleElements) } : {}),
		...(signers !== undefined ? { signers } : {}),
	} as EditableRequestChildFile
}

function toVisibleElementsFile(file: EditableRequestChildFile): FileLike {
	const nestedFiles = Array.isArray(file.files)
		? file.files.map((nestedFile) => toVisibleElementsFile(nestedFile as EditableRequestChildFile))
		: undefined
	const signers = Array.isArray(file.signers)
		? file.signers.map(toVisibleElementsSigner).filter((row): row is SignerLike => row !== null)
		: undefined
	const fileReference = typeof file.file === 'string' || file.file === null
		? file.file
		: file.file
			? toVisibleElementsFile(file.file as EditableRequestChildFile)
			: undefined
	const fileUrl = typeof (file as { url?: unknown }).url === 'string'
		? (file as { url?: string }).url
		: undefined

	return {
		id: file.id,
		name: file.name,
		...(fileUrl !== undefined ? { url: fileUrl } : {}),
		...(fileReference !== undefined ? { file: fileReference } : {}),
		...(normalizeMetadata(file.metadata) !== undefined ? { metadata: normalizeMetadata(file.metadata) } : {}),
		...(normalizeVisibleElementList(file.visibleElements) !== undefined ? { visibleElements: normalizeVisibleElementList(file.visibleElements) } : {}),
		...(signers !== undefined ? { signers } : {}),
		...(nestedFiles !== undefined ? { files: nestedFiles } : {}),
	}
}

function toVisibleElementsDocument(document: EditableRequestFile): DocumentLike {
	return {
		id: document.id,
		uuid: document.uuid,
		name: document.name,
		status: document.status,
		statusText: document.statusText,
		metadata: normalizeMetadata(document.metadata),
		settings: document.settings,
		visibleElements: normalizeVisibleElementList(document.visibleElements) ?? null,
		signers: Array.isArray(document.signers)
			? document.signers.map(toVisibleElementsSigner).filter((row): row is SignerLike => row !== null)
			: [],
		files: Array.isArray(document.files)
			? document.files.map((file) => toVisibleElementsFile(file as EditableRequestChildFile))
			: [],
	}
}

const normalizeVisibleElements = (elements: VisibleElementRecord[]): VisibleElementRecord[] => elements.flatMap((element) => {
	if (element.type !== 'signature') {
		return []
	}

	if (!element.coordinates) {
		return []
	}

	const page = Number(element.coordinates.page)
	const left = Number(element.coordinates.left)
	const top = Number(element.coordinates.top)
	const normalizedFileId = Number(element.fileId)
	const normalizedSignRequestId = Number(element.signRequestId)
	const normalizedElementId = Number(element.elementId)
	const rawWidth = element.coordinates.width
	const rawHeight = element.coordinates.height
	const width = rawWidth === undefined ? undefined : Number(rawWidth)
	const height = rawHeight === undefined ? undefined : Number(rawHeight)

	if (![page, left, top].every(Number.isFinite)) {
		return []
	}

	if (!Number.isFinite(normalizedFileId) || !Number.isFinite(normalizedSignRequestId) || !Number.isFinite(normalizedElementId)) {
		return []
	}

	if ((width !== undefined && !Number.isFinite(width)) || (height !== undefined && !Number.isFinite(height))) {
		return []
	}

	return [{
		type: 'signature',
		elementId: normalizedElementId,
		fileId: normalizedFileId,
		signRequestId: normalizedSignRequestId,
		coordinates: {
			page,
			left,
			top,
			...(width !== undefined ? { width } : {}),
			...(height !== undefined ? { height } : {}),
		},
	} satisfies VisibleElementRecord]
})

const filesStore = useFilesStore() as FilesStore
const instance = getCurrentInstance()
const pdfEditor = ref<PdfEditorRef | null>(null)
const canRequestSign = ref(loadState('libresign', 'can_request_sign', false))
const modal = ref(false)
const loading = ref(false)
const signerSelected = ref<SignerSummaryRecord | null>(null)
const capabilities = getCapabilities() as LibresignCapabilities
const signElementsConfig = capabilities.libresign?.config['sign-elements']
const width = ref(Number(signElementsConfig?.['full-signature-width']))
const height = ref(Number(signElementsConfig?.['full-signature-height']))
const filePagesMap = ref<Record<number, FilePageInfo>>({})
const elementsLoaded = ref(false)
const fetchedFiles = ref<EditableRequestChildFile[]>([])
const pdfEditorFiles = ref<PdfInput[]>([])

const document = computed<EditableRequestFile>(() => filesStore.getEditableFile())
const fallbackDocumentFile = computed<EditableRequestChildFile | null>(() => {
	const documentUrl = typeof (document.value as { url?: unknown }).url === 'string'
		? (document.value as { url?: string }).url
		: null
	const pdfUrl = documentUrl
		|| (typeof document.value.uuid === 'string' && document.value.uuid.length > 0
			? generateUrl('/apps/libresign/p/pdf/{uuid}', { uuid: document.value.uuid })
			: null)
	const normalizedFile = normalizeEditableRequestFile({
		id: document.value.id,
		name: document.value.name,
		file: document.value.file ?? pdfUrl ?? null,
		metadata: document.value.metadata,
		signers: document.value.signers,
		visibleElements: document.value.visibleElements,
	})

	if (!normalizedFile) {
		return null
	}

	return normalizedFile
})
function hasRenderablePdfFiles(files: EditableRequestChildFile[]): boolean {
	return files.some((file) => getFileUrl(toVisibleElementsFile(file)) !== null)
}
const documentFiles = computed<EditableRequestChildFile[]>(() => {
	if (fetchedFiles.value.length > 0) {
		return fetchedFiles.value
	}

	if (Array.isArray(document.value.files) && document.value.files.length > 0 && hasRenderablePdfFiles(document.value.files)) {
		return document.value.files
	}

	// Special handling for empty files array:
	// If files exists as an empty array, check if there's a renderable fallback
	// If fallback is renderable, use it; otherwise return empty to trigger fetch
	if (Array.isArray(document.value.files) && document.value.files.length === 0 && fallbackDocumentFile.value) {
		const fallbackUrl = getFileUrl(toVisibleElementsFile(fallbackDocumentFile.value))
		if (fallbackUrl !== null) {
			// Fallback is renderable, use it
			return [fallbackDocumentFile.value]
		}
		// Fallback exists but is not renderable, return empty to trigger fetch
		return []
	}

	// Default: use fallback if available, otherwise empty
	return fallbackDocumentFile.value ? [fallbackDocumentFile.value] : []
})
const documentFileForMapping = computed<EditableRequestChildFile | null>(() => normalizeEditableRequestFile({
	id: document.value.id,
	name: document.value.name,
	file: document.value.file ?? null,
	metadata: document.value.metadata,
	signers: document.value.signers,
	visibleElements: document.value.visibleElements,
}))
const documentFilesForMapping = computed<EditableRequestChildFile[]>(() => {
	if (documentFiles.value.length > 0) {
		return documentFiles.value
	}

	return documentFileForMapping.value ? [documentFileForMapping.value] : []
})
const visibleElementsDocument = computed<DocumentLike>(() => toVisibleElementsDocument(document.value))
const visibleElementsFiles = computed<FileLike[]>(() => documentFiles.value.map(toVisibleElementsFile))
const sidebarSigners = computed<Array<{ signer: EditableRequestSigner, index: number }>>(() => {
	const signers: EditableRequestSigner[] = Array.isArray(document.value.signers) ? document.value.signers : []
	return signers
		.map((signer, index) => ({ signer, index }))
		.filter(({ signer }) => isSigningParticipant(signer) && !isSelectedSigner(signer))
})
const pdfEditorSigners = computed<SignerSummaryRecord[]>(() => (Array.isArray(document.value.signers) ? document.value.signers : [])
	.filter(isSigningParticipant)
	.map(toSignerSummaryRecord)
	.filter((signer): signer is SignerSummaryRecord => signer !== null))
const status = computed(() => Number(document.value.status))
const isDraft = computed(() => status.value === FILE_STATUS.DRAFT)
const signElementsAvailable = computed(() => signElementsConfig?.['is-available'] !== false)
const hasVisibleElements = computed(() => getVisibleElementsFromDocument(document.value as DocumentLike).length > 0)
const canSave = computed(() => !filesStore.isObservingOnly()
	&& filesStore.canRequestSign
	&& signElementsAvailable.value
	&& ([FILE_STATUS.DRAFT, FILE_STATUS.ABLE_TO_SIGN, FILE_STATUS.PARTIAL_SIGNED] as number[]).includes(status.value))
const canSign = computed(() => !filesStore.isObservingOnly()
	&& filesStore.canSign()
	&& status.value === FILE_STATUS.ABLE_TO_SIGN
	&& !!getSigningRouteUuid(document.value))
const isReadOnly = computed(() => !canSave.value)
const variantOfSaveButton = computed(() => canSave.value ? 'primary' : 'secondary')
const variantOfSignButton = computed(() => canSave.value ? 'secondary' : 'primary')
const statusLabel = computed(() => document.value.statusText || '')
// TRANSLATORS Modal title for configuring signature positions in document pages.
const signaturePositionsModalTitle = t('libresign', 'Signature positions')
// TRANSLATORS Loading label while signature position editor data is being prepared.
const loadingLabel = t('libresign', 'Loading …')
// TRANSLATORS Accessibility label for document status chip; {status} is current localized status text.
const documentStatusAriaLabel = computed(() => t('libresign', 'Document status: {status}', { status: statusLabel.value }))
// TRANSLATORS Instruction prompting user to choose signer before setting signature position.
const selectSignerPositionHint = t('libresign', 'Select a signer to set their signature position')
// TRANSLATORS Instruction shown during add-position mode telling user to click desired placement.
const clickPlacementHint = t('libresign', 'Click on the place you want to add.')
// TRANSLATORS Generic button label to cancel current action.
const cancelLabel = t('libresign', 'Cancel')
// TRANSLATORS Button label to save current signature position changes.
const saveLabel = t('libresign', 'Save')
// TRANSLATORS Button label to proceed to signing flow.
const signLabel = t('libresign', 'Sign')
const pdfFiles = computed<PdfInput[]>(() => visibleElementsFiles.value.flatMap((file) => {
	const fileUrl = getFileUrl(file)
	return fileUrl ? [fileUrl] : []
}))
const pdfFileNames = computed(() => documentFiles.value.map((file) => `${file.name}.${file.metadata?.extension || 'pdf'}`))
const documentNameWithExtension = computed(() => {
	const currentDocument = document.value
	if (!currentDocument.metadata?.extension) {
		return currentDocument.name
	}
	return `${currentDocument.name}.${currentDocument.metadata.extension}`
})

function getPdfEditor() {
	const instancePdfEditor = instance?.proxy?.$refs?.pdfEditor as PdfEditorRef | undefined
	return instancePdfEditor || pdfEditor.value
}

function getPdfElements() {
	return getPdfEditor()?.$refs?.pdfElements
}

function getOcsErrorMessage(error: unknown): string | null {
	if (typeof error !== 'object' || error === null || !('response' in error)) {
		return null
	}

	const response = error.response
	if (typeof response !== 'object' || response === null || !('data' in response)) {
		return null
	}

	const data = response.data
	if (typeof data !== 'object' || data === null || !('ocs' in data)) {
		return null
	}

	const ocs = data.ocs
	if (typeof ocs !== 'object' || ocs === null || !('data' in ocs)) {
		return null
	}

	const ocsData = ocs.data
	if (typeof ocsData !== 'object' || ocsData === null || !('message' in ocsData)) {
		return null
	}

	return typeof ocsData.message === 'string' ? ocsData.message : null
}

function isSelectedSigner(signer: EditableRequestSigner): boolean {
	if (!signerSelected.value) {
		return false
	}

	if (signer === signerSelected.value) {
		return true
	}

	if (signer.signRequestId !== undefined || signerSelected.value.signRequestId !== undefined) {
		return idsMatch(signer.signRequestId, signerSelected.value.signRequestId)
	}

	const signerIdentifyMethods = Array.isArray(signer.identifyMethods)
		? signer.identifyMethods.map((method) => `${method.method}:${method.value}`).sort().join('|')
		: ''
	const selectedIdentifyMethods = Array.isArray(signerSelected.value.identifyMethods)
		? signerSelected.value.identifyMethods.map((method) => `${method.method}:${method.value}`).sort().join('|')
		: ''
	return signerIdentifyMethods.length > 0 && signerIdentifyMethods === selectedIdentifyMethods
}

async function showModal() {
	// Observers cannot request signatures, but may open positions in read-only mode.
	if (!canRequestSign.value && !filesStore.isObservingOnly()) {
		return
	}
	if (!signElementsAvailable.value && !hasVisibleElements.value) {
		return
	}
	modal.value = true
	filesStore.loading = true
	pdfEditorFiles.value = []

	if (documentFiles.value.length === 0) {
		await fetchFiles()
	}

	await loadPdfEditorFiles()
	buildFilePagesMap()
	filesStore.loading = false
}

async function loadPdfEditorFiles() {
	const urls = pdfFiles.value.filter((file): file is string => typeof file === 'string' && file.length > 0)
	if (urls.length === 0) {
		pdfEditorFiles.value = []
		return
	}

	const blobs: File[] = []
	for (const [index, url] of urls.entries()) {
		const response = await fetch(url)
		const contentType = response.headers.get('Content-Type') ?? ''
		const isPdfContent = /application\/pdf/i.test(contentType)
			|| /application\/octet-stream/i.test(contentType)
		if (!response.ok || contentType.includes('application/json') || contentType.includes('text/html') || !isPdfContent) {
			showError(t('libresign', 'Document not found'))
			pdfEditorFiles.value = []
			return
		}

		const blob = await response.blob()
		blobs.push(new File([blob], pdfFileNames.value[index] || `document-${index + 1}.pdf`, { type: 'application/pdf' }))
	}

	pdfEditorFiles.value = blobs
}

async function fetchFiles() {
	const response = await axios.get(generateOcsUrl('/apps/libresign/api/v1/file/list'), {
		params: {
			parentFileId: document.value.id,
			details: true,
			force_fetch: true,
		},
	})
	const childFiles = response?.data?.ocs?.data?.data || []
	fetchedFiles.value = Array.isArray(childFiles)
		? childFiles.map(normalizeEditableRequestFile).filter((file): file is EditableRequestChildFile => file !== null)
		: []
	const currentFile = filesStore.getEditableFile()
	if (currentFile) {
		currentFile.files = fetchedFiles.value as typeof currentFile.files
	}

	const allVisibleElements = aggregateVisibleElementsByFiles(visibleElementsFiles.value)
	if (allVisibleElements.length > 0) {
		document.value.visibleElements = normalizeVisibleElements(allVisibleElements)
		return
	}

	const nestedDocumentElements = getVisibleElementsFromDocument(visibleElementsDocument.value)
	if (nestedDocumentElements.length > 0) {
		document.value.visibleElements = normalizeVisibleElements(nestedDocumentElements)
	}
}

function buildFilePagesMap() {
	filePagesMap.value = {}

	const filesToProcess = documentFilesForMapping.value

	let currentPage = 1
	filesToProcess.forEach((file, index) => {
		const pageCount = file.metadata?.p || 0
		const fileId = typeof file.id === 'number' ? file.id : Number(file.id)
		if (!Number.isFinite(fileId)) {
			currentPage += pageCount
			return
		}
		for (let pageIndex = 0; pageIndex < pageCount; pageIndex++) {
			filePagesMap.value[currentPage + pageIndex] = {
				id: fileId,
				fileIndex: index,
				startPage: currentPage,
				fileName: file.name ?? '',
			}
		}
		currentPage += pageCount
	})
}

function closeModal() {
	modal.value = false
	filesStore.loading = false
	elementsLoaded.value = false
	fetchedFiles.value = []
	pdfEditorFiles.value = []
	stopAddSigner()
}

function getPageHeightForFile(fileId: number, page: number) {
	const filesToSearch = documentFilesForMapping.value
	const fileInfo = filesToSearch.find((file) => file.id === fileId)
	return fileInfo?.metadata?.d?.[page - 1]?.h
}

async function updateSigners() {
	const filesToProcess = documentFiles.value
	if (elementsLoaded.value || filesToProcess.length === 0) {
		return
	}
	const pdfElements = getPdfElements()
	const pdfEditorRef = getPdfEditor()

	const fileIndexById = new Map<string, number>(filesToProcess.map((file, index) => [String(file.id), index]))
	const elements = getVisibleElementsFromDocument(visibleElementsDocument.value)
	const elementsByDoc = new Map<number, Array<{ element: VisibleElementRecord, signer: SignerSummaryRecord }>>()

	elements.forEach((element) => {
		const normalizedElement = normalizeVisibleElement(element)
		if (!normalizedElement) {
			return
		}
		const fileInfo = findFileById(visibleElementsFiles.value, normalizedElement.fileId)
		if (!fileInfo) {
			return
		}
		const docIndex = fileIndexById.get(String(normalizedElement.fileId))
		if (docIndex === undefined) {
			return
		}
		const signer = getFileSigners(fileInfo).find((item) => idsMatch(item.signRequestId, normalizedElement.signRequestId))
		const signerRecord = toSignerSummaryRecord(signer)
		if (!signerRecord) {
			return
		}
		const items = elementsByDoc.get(docIndex) || []
		items.push({ element: normalizedElement, signer: signerRecord })
		elementsByDoc.set(docIndex, items)
	})

	for (const [docIndex, items] of elementsByDoc.entries()) {
		if (typeof pdfElements?.selectPage === 'function') {
			pdfElements.selectPage(docIndex, 0)
		} else if (pdfElements) {
			pdfElements.selectedDocIndex = docIndex
			pdfElements.selectedPageIndex = 0
		}
		await nextTick()
		await nextTick()

		items.forEach(({ element, signer }) => {
			pdfEditorRef?.addSigner?.(signer, element, { documentIndex: docIndex })
		})
	}

	elementsLoaded.value = true
	filesStore.loading = false
}

function onSelectSigner(signer: SignerSummaryRecord) {
	const pdfEditorRef = getPdfEditor()
	if (!pdfEditorRef) {
		return
	}
	signerSelected.value = signer
	const started = pdfEditorRef.startAddingSigner?.(signerSelected.value, {
		width: width.value,
		height: height.value,
	})
	if (!started) {
		signerSelected.value = null
	}
	if (!started) {
		return
	}
}

function handleSignerSelect(signer: unknown) {
	if (!canSave.value || !signElementsAvailable.value) {
		return
	}
	const normalizedSigner = normalizeEditableRequestSigner(signer)
	const pdfEditorSigner = toSignerSummaryRecord(normalizedSigner)
	if (!pdfEditorSigner) {
		return
	}
	onSelectSigner(pdfEditorSigner)
}

function handleAddingEnded() {
	stopAddSigner()
}

function stopAddSigner() {
	getPdfEditor()?.cancelAdding?.()
	signerSelected.value = null
}

async function onDeleteSigner(visibleElement: VisibleElementRecord) {
	if (!canSave.value || !visibleElement?.elementId) {
		return
	}
	await axios.delete(generateOcsUrl('/apps/libresign/api/v1/file-element/{uuid}/{elementId}', {
		uuid: document.value.uuid,
		elementId: visibleElement.elementId,
	}))
}

function handleDeleteSigner(object: unknown) {
	if (!canSave.value) {
		return
	}
	const visibleElement = normalizeVisibleElement(object)
	if (!visibleElement) {
		return
	}
	void onDeleteSigner(visibleElement)
}

async function goToSign() {
	const uuid = getSigningRouteUuid(document.value)
	if (await save()) {
		window.location.href = router.resolve({ name: 'SignPDF', params: { uuid } }).href
	}
}

async function save() {
	loading.value = true
	await nextTick()
	await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()))
	const visibleElements = buildVisibleElements()

	try {
		const response = await filesStore.saveOrUpdateSignatureRequest({ visibleElements })
		if ('success' in response && response.success === false) {
			showError(response.message)
			loading.value = false
			return false
		}
		const successMessage = typeof response.message === 'string' && response.message.length > 0
			? response.message
			: t('libresign', 'Settings saved')
		showSuccess(t('libresign', successMessage))
		closeModal()
		loading.value = false
		return true
	} catch (error) {
		showError(getOcsErrorMessage(error) || t('libresign', 'An error occurred'))
		loading.value = false
		return false
	}
}

const handleShowVisibleElements: EventHandler<NextcloudEvent> = () => {
	void showModal()
}

function resolveVisibleElementSignRequestId(
	object: PdfObject,
	fileInfo: EditableRequestChildFile,
): number | null {
	const directSignRequestId = Number(object.signer?.signRequestId)
	if (Number.isFinite(directSignRequestId) && directSignRequestId > 0) {
		return directSignRequestId
	}

	const existingElementSignRequestId = Number(object.visibleElement?.signRequestId)
	if (Number.isFinite(existingElementSignRequestId) && existingElementSignRequestId > 0) {
		return existingElementSignRequestId
	}

	if (!Array.isArray(fileInfo.signers) || fileInfo.signers.length === 0) {
		return null
	}

	const envIdentifyMethods = Array.isArray(object.signer?.identifyMethods) ? object.signer.identifyMethods : []
	const envIdMethods = envIdentifyMethods.map((method: IdentifyMethodRecord) => `${method.method}:${method.value}`).sort().join('|')
	if (envIdMethods.length > 0) {
		const candidate = fileInfo.signers.find((signer) => {
			const childIdentifyMethods = Array.isArray(signer.identifyMethods) ? signer.identifyMethods : []
			const childIdMethods = childIdentifyMethods.map((method: IdentifyMethodRecord) => `${method.method}:${method.value}`).sort().join('|')
			return childIdMethods === envIdMethods
		})
		const candidateSignRequestId = Number(candidate?.signRequestId)
		if (Number.isFinite(candidateSignRequestId) && candidateSignRequestId > 0) {
			return candidateSignRequestId
		}
	}

	const objectEmail = typeof object.signer?.email === 'string' ? object.signer.email : ''
	const objectDisplayName = typeof object.signer?.displayName === 'string' ? object.signer.displayName : ''
	const matchedSigner = fileInfo.signers.find((signer) => {
		if (objectEmail && signer.email === objectEmail) {
			return true
		}
		return objectDisplayName.length > 0 && signer.displayName === objectDisplayName
	})
	const matchedSignRequestId = Number(matchedSigner?.signRequestId)
	if (Number.isFinite(matchedSignRequestId) && matchedSignRequestId > 0) {
		return matchedSignRequestId
	}

	if (fileInfo.signers.length === 1) {
		const singleSignerId = Number(fileInfo.signers[0]?.signRequestId)
		if (Number.isFinite(singleSignerId) && singleSignerId > 0) {
			return singleSignerId
		}
	}

	return null
}

function getPdfObjectsForDocument(docIndex: number): PdfObject[] {
	const pdfElements = getPdfElements()
	const resolvedObjects = pdfElements?.getAllObjects?.(docIndex)
	if (Array.isArray(resolvedObjects) && resolvedObjects.length > 0) {
		return resolvedObjects as PdfObject[]
	}

	const rawPages = pdfElements?.pdfDocuments?.[docIndex]?.allObjects
	if (!Array.isArray(rawPages)) {
		return []
	}

	return rawPages.flatMap((pageObjects: unknown, pageIndex: number) => {
		if (!Array.isArray(pageObjects)) {
			return []
		}
		return pageObjects.map((object) => ({
			...(object as PdfObject),
			pageIndex,
			pageNumber: pageIndex + 1,
		}))
	})
}

function buildVisibleElements() {
	const visibleElements: EditableVisibleElementPayload[] = []
	const currentFiles = documentFilesForMapping.value
	const numDocuments = currentFiles.length

	for (let docIndex = 0; docIndex < numDocuments; docIndex++) {
		const objects = getPdfObjectsForDocument(docIndex)
		objects.forEach((object: PdfObject) => {
			if (!object.signer) {
				return
			}

			const placed = buildPlacedVisibleElement(object, docIndex, currentFiles)
			if (placed) {
				visibleElements.push(placed)
				return
			}

			// Keep a saved element where it is stored when its page is not measured
			// yet, so saving does not drop it. Its signer may still have changed.
			if (object.visibleElement
				&& ownsSavedVisibleElement(object)
				&& object.visibleElement.fileId !== undefined
				&& object.visibleElement?.signRequestId !== undefined
				&& object.visibleElement?.coordinates) {
				const { fileId } = object.visibleElement
				const storedFile = currentFiles.find((file) => file.id === fileId)
				const signRequestId = storedFile ? resolveVisibleElementSignRequestId(object, storedFile) : null
				visibleElements.push({
					type: 'signature',
					fileId,
					signRequestId: signRequestId ?? object.visibleElement.signRequestId,
					...(object.visibleElement.elementId !== undefined ? { elementId: object.visibleElement.elementId } : {}),
					coordinates: {
						...object.visibleElement.coordinates,
					},
				})
			}
		})
	}

	return visibleElements
}

/**
 * Where the element is now in the editor: its page, position, size and
 * signer, which the requester may have changed since it was saved.
 */
function buildPlacedVisibleElement(
	object: PdfObject,
	docIndex: number,
	currentFiles: EditableRequestChildFile[],
): EditableVisibleElementPayload | null {
	let globalPageNumber = object.pageNumber
	const pageInfos = Object.keys(filePagesMap.value).map((page) => filePagesMap.value[Number(page)])
	for (const info of pageInfos) {
		if (info.fileIndex === docIndex) {
			globalPageNumber = info.startPage + object.pageNumber - 1
			break
		}
	}

	// Without a page count, this document has no pages in the map and the number
	// can match a page of another document.
	const pageInfo = filePagesMap.value[globalPageNumber]
	if (!pageInfo || pageInfo.fileIndex !== docIndex) {
		return null
	}
	const pageHeight = getPageHeightForFile(pageInfo.id, object.pageNumber)
	if (!pageHeight) {
		return null
	}

	// A click can return a whole PDF point just below its original value after scaling.
	const tolerance = 0.001
	const coordinates = {
		page: globalPageNumber,
		width: Math.floor(object.width + tolerance),
		height: Math.floor(object.height + tolerance),
		left: Math.floor(object.x + tolerance),
		top: Math.floor(object.y + tolerance),
	}

	const targetFileId = pageInfo.id
	const pageNumber = globalPageNumber - pageInfo.startPage + 1

	const fileInfo = currentFiles.find((file) => file.id === targetFileId)
	if (!fileInfo) {
		return null
	}
	const signRequestId = resolveVisibleElementSignRequestId(object, fileInfo)
	if (signRequestId === null) {
		return null
	}

	return {
		type: 'signature',
		fileId: targetFileId,
		signRequestId,
		// A copy of a saved element is saved as a new element.
		...(object.visibleElement?.elementId !== undefined && ownsSavedVisibleElement(object)
			? { elementId: object.visibleElement.elementId }
			: {}),
		coordinates: {
			...coordinates,
			page: pageNumber,
		},
	}
}

onMounted(() => {
	subscribe('libresign:show-visible-elements', handleShowVisibleElements)
})

onBeforeUnmount(() => {
	unsubscribe('libresign:show-visible-elements', handleShowVisibleElements)
})

defineExpose({
	filesStore,
	pdfEditor,
	t,
	canRequestSign,
	modal,
	loading,
	signerSelected,
	width,
	height,
	filePagesMap,
	elementsLoaded,
	variantOfSaveButton,
	variantOfSignButton,
	document,
	pdfFiles,
	pdfFileNames,
	documentNameWithExtension,
	canSign,
	canSave,
	isReadOnly,
	status,
	statusLabel,
	isDraft,
	sidebarSigners,
	pdfEditorSigners,
	getPdfElements,
	showModal,
	fetchFiles,
	aggregateVisibleElementsByFiles,
	buildFilePagesMap,
	closeModal,
	getPageHeightForFile,
	updateSigners,
	onSelectSigner,
	stopAddSigner,
	onDeleteSigner,
	goToSign,
	save,
	buildVisibleElements,
})
</script>

<style lang="scss" scoped>
.visible-elements-container {
	display: flex;
	flex-direction: column;
	height: 100%;
	width: 100%;

	@media (min-width: 768px) {
		flex-direction: row;
	}
}

.modal_name {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0 0 12px 0;
}

.name {
	flex: 1;
	font-size: 18px;
	overflow-wrap: break-word;
	word-break: break-word;
	margin: 0;
}
.modal-container {
	.notecard--info {
		margin: unset;
	}
	.button-vue {
		margin: 4px;
	}
	.sign-details {
		padding: 8px;
		background-color: var(--color-main-background);
		overflow-y: auto;
		overflow-x: hidden;

		@media (max-width: 767px) {
			max-height: 30vh;
			min-height: 200px;
		}

		@media (min-width: 768px) {
			width: 320px;
			min-width: 320px;
			flex-shrink: 0;
			max-height: 100vh;
		}

		&__sidebar {
			li {
				margin: 3px 3px 1em 3px;
			}
		}
		&__actions {
			position: sticky;
			bottom: 0;
			background-color: var(--color-main-background);
			padding-top: 4px;
		}
		.disabled {
			pointer-events: none;
			visibility: hidden;
		}
		.tip {
			display: flex;
			flex-direction: column;
			justify-content: center;
			align-items: center;
			gap: 8px;
			padding: 12px 8px;
			background-color: var(--color-primary-element-light);
			border-radius: 4px;
			text-align: center;
		}
		.sr-only {
			position: absolute;
			width: 1px;
			height: 1px;
			padding: 0;
			margin: -1px;
			overflow: hidden;
			clip: rect(0, 0, 0, 0);
			white-space: nowrap;
			border: 0;
		}
	}
}
</style>
