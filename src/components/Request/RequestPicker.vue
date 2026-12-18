<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="canRequestSign">
		<div v-if="inline" class="request-picker-buttons">
			<NcButton
				variant="secondary"
				@click="showModalUploadFromUrl()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiLink" :size="20" />
				</template>
				<!-- TRANSLATORS Button label to import a PDF for signing by providing a direct URL. -->
				{{ t('libresign', 'Upload from URL') }}
			</NcButton>
			<!-- TRANSLATORS Tooltip on the existing-files picker when selecting multiple PDF files is enabled. -->
			<NcButton
				variant="secondary"
				:title="envelopeEnabled ? t('libresign', 'Multiple files allowed') : null"
				@click="openFilePicker">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolder" :size="20" />
				</template>
				<!-- TRANSLATORS Button label to pick existing PDF file(s) from Nextcloud Files app. -->
				{{ t('libresign', 'Choose from Files') }}
			</NcButton>
			<NcButton
				variant="secondary"
				@click="uploadFile">
				<template #icon>
					<NcIconSvgWrapper :path="mdiUpload" :size="20" />
				</template>
				<!-- TRANSLATORS Button label to upload PDF file(s) from local device storage. -->
				{{ t('libresign', 'Upload') }}
			</NcButton>
		</div>
		<NcActions
			v-else
			v-model:open="openedMenu"
			:menu-name="requestMenuName"
			:variant="variant">
			<template #icon>
				<NcIconSvgWrapper :path="mdiPlus" :size="20" />
			</template>
			<NcActionButton
				:wide="true"
				@click="showModalUploadFromUrl()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiLink" :size="20" />
				</template>
				<!-- TRANSLATORS Menu action to import PDF files from a URL. -->
				{{ t('libresign', 'Upload from URL') }}
			</NcActionButton>
			<!-- TRANSLATORS Tooltip on the existing-files menu action when selecting multiple PDF files is enabled. -->
			<NcActionButton
				:wide="true"
				:title="envelopeEnabled ? t('libresign', 'Multiple files allowed') : null"
				@click="openFilePicker">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolder" :size="20" />
				</template>
				<!-- TRANSLATORS Menu action to choose existing PDF files stored in Nextcloud. -->
				{{ t('libresign', 'Choose from Files') }}
			</NcActionButton>
			<NcActionButton
				:wide="true"
				@click="uploadFile">
				<template #icon>
					<NcIconSvgWrapper :path="mdiUpload" :size="20" />
				</template>
				<!-- TRANSLATORS Menu action to upload PDF files from the local device. -->
				{{ t('libresign', 'Upload') }}
			</NcActionButton>
			<NcActionButton
				v-if="canDirectSign"
				:wide="true"
				:disabled="isDirectSigning"
				@click="signPdfNow">
				<template #icon>
					<NcIconSvgWrapper :path="mdiSignature" :size="20" />
				</template>
				<!-- TRANSLATORS Menu entry for immediate signing of one local PDF without visible fields. -->
				{{ t('libresign', 'Sign PDF now') }}
			</NcActionButton>
		</NcActions>
		<UploadProgress
			:is-uploading="isUploading"
			:upload-progress="uploadProgress"
			:uploaded-bytes="uploadedBytes"
			:total-bytes="totalBytes"
			:upload-start-time="uploadStartTime"
			@cancel="cancelUpload" />
		<NcDialog
			v-if="modalUploadFromUrl"
			:name="urlOfPdfFileTitle"
			:no-close="loading"
			is-form
			@submit.prevent="uploadUrl()"
			@closing="closeModalUploadFromUrl">
			<NcNoteCard
				v-for="message in uploadUrlErrors"
				:key="message"
				type="error">
				{{ message }}
			</NcNoteCard>
			<NcTextField
				v-model="pdfUrl"
				autofocus
				:label="urlOfPdfFileTitle">
				<NcIconSvgWrapper :path="mdiLink" :size="20" />
			</NcTextField>
			<template #actions>
				<NcButton
					:disabled="!canUploadFronUrl"
					type="submit"
					variant="primary">
					<!-- TRANSLATORS Button to submit the URL of a PDF for upload. -->
					{{ t('libresign', 'Send') }}
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiCloudUpload" :size="20" />
					</template>
				</NcButton>
			</template>
		</NcDialog>
		<NcDialog
			v-if="showEnvelopeNameDialog"
			:name="envelopeNameTitle"
			:no-close="false"
			is-form
			@submit.prevent="handleEnvelopeNameSubmit()"
			@closing="closeEnvelopeNameDialog">
			<NcTextField
				v-model="envelopeNameInput"
				autofocus
				:label="enterEnvelopeNameLabel"
				:placeholder="envelopeNameTitle"
				:minlength="ENVELOPE_NAME_MIN_LENGTH"
				:maxlength="ENVELOPE_NAME_MAX_LENGTH"
				:helper-text="`${envelopeNameInput.length} / ${ENVELOPE_NAME_MAX_LENGTH}`" />
			<template #actions>
				<NcButton
					type="submit"
					variant="primary"
					:disabled="envelopeNameInput.trim().length < ENVELOPE_NAME_MIN_LENGTH"
					@click="handleEnvelopeNameSubmit()">
					<!-- TRANSLATORS Button that creates a new envelope with the entered name. -->
					{{ t('libresign', 'Create') }}
				</NcButton>
				<NcButton @click="closeEnvelopeNameDialog">
					<!-- TRANSLATORS Button that cancels creating a new envelope. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'

import {
	mdiCloudUpload,
	mdiFolder,
	mdiLink,
	mdiPlus,
	mdiSignature,
	mdiUpload,
} from '@mdi/js'

import logger from '../../logger.js'
import { getCapabilities } from '@nextcloud/capabilities'
import { loadState } from '@nextcloud/initial-state'
import { showError } from '@nextcloud/dialogs'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import UploadProgress from '../UploadProgress.vue'
import EditNameDialog from '../Common/EditNameDialog.vue'
import DirectSignDialog from '../Signing/DirectSignDialog.vue'
import { canSignDirectly } from '../../services/directSigning.ts'
import { addCurrentAccountAsSigner } from '../../services/selfSigning.ts'
import { usePoliciesStore } from '../../store/policies.ts'

import { useActionsMenuStore } from '../../store/actionsmenu.js'
import { useFilesStore } from '../../store/files.js'
import { useSidebarStore } from '../../store/sidebar.js'
import type { EffectivePolicyValue, LibresignCapabilities } from '../../types/index.ts'
import { ENVELOPE_NAME_MIN_LENGTH, ENVELOPE_NAME_MAX_LENGTH } from '../../constants.js'

type UploadFile = {
	name: string
	size: number
}

type FilePickerNode = {
	path?: string
}

type UploadProgressEvent = {
	loaded: number
	total: number
}

type UploadConfig = {
	signal?: AbortSignal
	onUploadProgress?: (progressEvent: UploadProgressEvent) => void
}

type FilesStore = {
	upload: (payload: FormData | Record<string, unknown>, config?: UploadConfig) => Promise<number>
	selectFile: (id?: number) => void
}

type SidebarStore = {
	activeRequestSignatureTab: () => void
}

type ActionsMenuStore = {
	opened: number | null
}

defineOptions({
	name: 'RequestPicker',
})

withDefaults(defineProps<{
	inline?: boolean
	variant?: string
}>(), {
	inline: false,
	variant: 'tertiary',
})

const actionsMenuStore = useActionsMenuStore() as ActionsMenuStore
const filesStore = useFilesStore() as FilesStore
const sidebarStore = useSidebarStore() as SidebarStore
const policiesStore = usePoliciesStore()

const modalUploadFromUrl = ref(false)
const uploadUrlErrors = ref<string[]>([])
const pdfUrl = ref('')
const loading = ref(false)
const isDirectSigning = ref(false)
const openedMenu = ref(false)
const canRequestSign = ref(loadState('libresign', 'can_request_sign', false))
const effectivePolicies = loadState<{ policies?: { identify_methods?: { effectiveValue?: EffectivePolicyValue } } }>('libresign', 'effective_policies', { policies: {} })
const canDirectSign = computed(() => canRequestSign.value
	&& canSignDirectly(effectivePolicies?.policies?.identify_methods?.effectiveValue ?? null))
const uploadProgress = ref(0)
const isUploading = ref(false)
const uploadAbortController = ref<AbortController | null>(null)
const uploadedBytes = ref(0)
const totalBytes = ref(0)
const uploadStartTime = ref<number | null>(null)
const pendingPaths = ref<string[]>([])
const pendingFiles = ref<UploadFile[]>([])
const envelopeName = ref('')
const showEnvelopeNameDialog = ref(false)
const envelopeNameInput = ref('')

// TRANSLATORS Dropdown menu label for actions that start a new signature request.
const requestMenuName = t('libresign', 'Request')
// TRANSLATORS Dialog title and field label requesting a direct URL to a PDF document.
const urlOfPdfFileTitle = t('libresign', 'URL of a PDF file')
// TRANSLATORS Dialog title shown when naming an envelope (a container with multiple files).
const envelopeNameTitle = t('libresign', 'Envelope name')
// TRANSLATORS Field label asking user to define a custom name for the envelope.
const enterEnvelopeNameLabel = t('libresign', 'Enter a name for the envelope')
// TRANSLATORS File-picker title when multi-file envelope mode is available.
const selectYourFilesTitle = t('libresign', 'Select your files')
// TRANSLATORS File-picker title when only a single file can be selected.
const selectYourFileTitle = t('libresign', 'Select your file')

function getLibresignConfig() {
	const capabilities = getCapabilities() as LibresignCapabilities | undefined
	return capabilities?.libresign?.config ?? null
}

const envelopeEnabled = computed(() => {
	const config = getLibresignConfig()
	return config?.envelope['is-available'] === true
})

const canUploadFronUrl = computed(() => {
	if (loading.value) {
		return false
	}
	try {
		new URL(pdfUrl.value)
		return true
	} catch {
		return false
	}
})

async function openFilePicker() {
	openedMenu.value = false

	const filePicker = getFilePickerBuilder(envelopeEnabled.value
			? selectYourFilesTitle
			: selectYourFileTitle)
		.setMultiSelect(envelopeEnabled.value)
		.setMimeTypeFilter(['application/pdf'])
		.addButton({
			// TRANSLATORS File-picker confirmation button label.
			label: t('libresign', 'Choose'),
			callback: (nodes: FilePickerNode[]) => handleFileChoose(nodes),
		})
		.build()

	const nodes = await Promise.resolve(filePicker.pick()).catch(() => null)
	if (nodes) {
		await handleFileChoose(nodes as FilePickerNode[])
	}
}

function getMaxFileUploads() {
	const config = getLibresignConfig()
	const capabilitiesMax = config?.upload['max-file-uploads']
	return typeof capabilitiesMax === 'number' && Number.isFinite(capabilitiesMax) && capabilitiesMax > 0 ? Math.floor(capabilitiesMax) : 20
}

function validateMaxFileUploads(filesCount: number) {
	const maxFileUploads = getMaxFileUploads()
	if (filesCount > maxFileUploads) {
		// TRANSLATORS {max} is the maximum number of files allowed in one upload action.
		showError(t('libresign', 'You can upload at most {max} files at once.', { max: maxFileUploads }))
		return false
	}
	return true
}

function handleEnvelopeNameSubmit() {
	const trimmedName = envelopeNameInput.value.trim()
	if (trimmedName.length >= ENVELOPE_NAME_MIN_LENGTH && pendingFiles.value.length > 0) {
		showEnvelopeNameDialog.value = false
		void upload(pendingFiles.value, trimmedName)
		pendingFiles.value = []
		envelopeNameInput.value = ''
	}
}

function closeEnvelopeNameDialog() {
	showEnvelopeNameDialog.value = false
	pendingFiles.value = []
	envelopeNameInput.value = ''
}

function showModalUploadFromUrl() {
	actionsMenuStore.opened = null
	modalUploadFromUrl.value = true
	openedMenu.value = false
	loading.value = false
}

function closeModalUploadFromUrl() {
	uploadUrlErrors.value = []
	pdfUrl.value = ''
	modalUploadFromUrl.value = false
	loading.value = false
}

async function upload(files: UploadFile[], selectedEnvelopeName: string | null = null): Promise<number | null> {
	if (!validateMaxFileUploads(files.length)) {
		return null
	}

	loading.value = true
	isUploading.value = true
	uploadProgress.value = 0
	uploadedBytes.value = 0
	totalBytes.value = 0
	uploadStartTime.value = Date.now()

	const formData = new FormData()
	formData.append('expectedFilesCount', String(files.length))
	// A plain field does not count against PHP's max_file_uploads. The server
	// rejects empty settings when the documents alone fill that limit, because
	// it can not tell omitted settings from a settings part PHP dropped.
	formData.append('settings', '{}')

	if (files.length === 1) {
		const name = files[0].name.replace(/\.pdf$/i, '')
		formData.append('name', name)
		formData.append('file', files[0] as unknown as Blob)
		totalBytes.value = files[0].size
	} else {
		formData.append('name', selectedEnvelopeName?.trim() ?? '')
		let totalSize = 0
		files.forEach((file) => {
			formData.append('files[]', file as unknown as Blob)
			totalSize += file.size
		})
		totalBytes.value = totalSize
	}

	const abortController = new AbortController()
	uploadAbortController.value = abortController

	return await filesStore.upload(formData, {
		signal: abortController.signal,
		onUploadProgress: (progressEvent) => {
			if (progressEvent.total) {
				uploadedBytes.value = progressEvent.loaded
				uploadProgress.value = Math.round((progressEvent.loaded / progressEvent.total) * 100)
			}
		},
	})
		.then((id) => {
			filesStore.selectFile(id)
			sidebarStore.activeRequestSignatureTab()
			return id
		})
		.catch((error: { code?: string, response?: { data?: { ocs?: { data?: { message?: string } } } } }) => {
			if (error.code === 'ERR_CANCELED') {
				return null
			}
			if (error.response?.data?.ocs?.data?.message) {
				showError(error.response.data.ocs.data.message)
			} else {
				// TRANSLATORS Generic error message when file upload fails and server did not provide details.
				showError(t('libresign', 'Upload failed'))
			}
			return null
		})
		.finally(() => {
			loading.value = false
			isUploading.value = false
			uploadAbortController.value = null
			pendingFiles.value = []
			envelopeName.value = ''
		})
}

function cancelUpload() {
	uploadAbortController.value?.abort()
}

async function handleFilesSelected(files: UploadFile[]) {
	if (files.length === 0) {
		return
	}

	if (!validateMaxFileUploads(files.length)) {
		return
	}

	if (files.length > 1 && !envelopeEnabled.value) {
		// TRANSLATORS Shown when more than one file is selected/dropped but envelopes (multi-file requests) are not enabled.
		showError(t('libresign', 'Only one file can be uploaded at a time.'))
		return
	}

	if (files.length > 1 && envelopeEnabled.value) {
		pendingFiles.value = files
		envelopeNameInput.value = ''
		showEnvelopeNameDialog.value = true
		return
	}

	await upload(files)
}

function signPdfNow() {
	if (isDirectSigning.value) {
		return
	}
	openedMenu.value = false
	const input = document.createElement('input')
	input.type = 'file'
	input.accept = 'application/pdf'
	input.onchange = async () => {
		const pdf = input.files?.item(0)
		input.remove()
		if (!pdf) {
			return
		}
		if (!pdf.name.toLowerCase().endsWith('.pdf')) {
			// TRANSLATORS Error when the selected file is not a PDF document.
			showError(t('libresign', 'Select a PDF file.'))
			return
		}
		isDirectSigning.value = true
		try {
			const result = await spawnDialog(DirectSignDialog, { name: pdf.name, pdf })
			if (result === true) {
				try {
					await useFilesStore().updateAllFiles()
				} catch (error) {
					logger.warn('Could not refresh the file list after direct signing', { error })
				}
			} else if (result === 'prepare') {
				const id = await upload([pdf])
				if (id !== null) {
					try {
						await policiesStore.fetchEffectivePolicies()
						const response = await addCurrentAccountAsSigner(
						useFilesStore(),
						policiesStore.getEffectiveValue('identify_methods'),
						{ readyToSign: true },
						)
						if (response && 'success' in response && response.success === false) {
							// TRANSLATORS Error shown when the current account cannot be added as signer during request preparation.
							showError(('message' in response && response.message) || t('libresign', 'Cannot add your account as signer'))
						}
					} catch {
						// TRANSLATORS Error shown if adding the current account as signer during request preparation fails.
						showError(t('libresign', 'Failed to add signer'))
					}
				}
			}
		} finally {
			isDirectSigning.value = false
		}
	}
	input.click()
}

function uploadFile() {
	openedMenu.value = false
	const input = document.createElement('input')
	input.accept = 'application/pdf'
	input.type = 'file'
	input.multiple = envelopeEnabled.value && getMaxFileUploads() > 1

	input.onchange = async (event) => {
		const target = event.target as HTMLInputElement | null
		const files = Array.from(target?.files ?? []) as unknown as UploadFile[]
		await handleFilesSelected(files)
		input.remove()
	}

	input.click()
}

async function uploadUrl() {
	loading.value = true
	await filesStore.upload({
		file: {
			url: pdfUrl.value,
		},
	})
		.then((id) => {
			filesStore.selectFile(id)
			sidebarStore.activeRequestSignatureTab()
			closeModalUploadFromUrl()
		})
		.catch(({ response }: { response: { data: { ocs: { data: { message: string } } } } }) => {
			uploadUrlErrors.value = [response.data.ocs.data.message]
			loading.value = false
		})
}

async function handleFileChoose(nodes: FilePickerNode[] = []) {
	const paths = nodes.map((node) => node?.path).filter((path): path is string => Boolean(path))
	if (!paths.length) {
		return
	}

	if (envelopeEnabled.value && paths.length > 1) {
		pendingPaths.value = paths
		const dialogEnvelopeName = await spawnDialog(
			EditNameDialog,
			{
				// TRANSLATORS Dialog title for naming an envelope containing multiple PDFs.
				title: t('libresign', 'Envelope name'),
				// TRANSLATORS Label for the field used to name a new envelope.
				label: t('libresign', 'Enter a name for the envelope'),
				// TRANSLATORS Placeholder for the envelope name field.
				placeholder: t('libresign', 'Envelope name'),
			},
		)

		if (dialogEnvelopeName) {
			const filesPayload = paths.map((path) => ({
				file: { path },
				name: (path.match(/([^/]*?)(?:\.[^.]*)?$/)?.[1] ?? ''),
			}))
			await filesStore.upload({
				files: filesPayload,
				name: dialogEnvelopeName.trim(),
			})
				.then((id) => {
					filesStore.selectFile(id)
					sidebarStore.activeRequestSignatureTab()
				})
				.catch(({ response }: { response?: { data?: { ocs?: { data?: { message?: string } } } } }) => {
					// TRANSLATORS Fallback error displayed when a PDF upload from Nextcloud Files fails.
					showError(response?.data?.ocs?.data?.message || t('libresign', 'Upload failed'))
				})
				.finally(() => {
					pendingPaths.value = []
				})
		} else {
			pendingPaths.value = []
		}
		return
	}

	const path = paths[0]
	await filesStore.upload({
		file: {
			path,
		},
		name: path.match(/([^/]*?)(?:\.[^.]*)?$/)?.[1] ?? '',
	})
		.then((id) => {
			filesStore.selectFile(id)
			sidebarStore.activeRequestSignatureTab()
		})
		.catch(({ response }: { response?: { data?: { ocs?: { data?: { message?: string } } } } }) => {
			// TRANSLATORS Fallback error displayed when a selected PDF upload fails.
			showError(response?.data?.ocs?.data?.message || t('libresign', 'Upload failed'))
		})
}

defineExpose({
	actionsMenuStore,
	filesStore,
	sidebarStore,
	modalUploadFromUrl,
	uploadUrlErrors,
	pdfUrl,
	loading,
	openedMenu,
	canRequestSign,
	uploadProgress,
	isUploading,
	uploadAbortController,
	uploadedBytes,
	totalBytes,
	uploadStartTime,
	pendingPaths,
	pendingFiles,
	envelopeName,
	showEnvelopeNameDialog,
	envelopeNameInput,
	ENVELOPE_NAME_MIN_LENGTH,
	ENVELOPE_NAME_MAX_LENGTH,
	envelopeEnabled,
	canUploadFronUrl,
	openFilePicker,
	getMaxFileUploads,
	validateMaxFileUploads,
	handleEnvelopeNameSubmit,
	closeEnvelopeNameDialog,
	showModalUploadFromUrl,
	closeModalUploadFromUrl,
	upload,
	cancelUpload,
	handleFilesSelected,
	uploadFile,
	uploadUrl,
	handleFileChoose,
})
</script>

<style lang="scss" scoped>
.request-picker-buttons {
	display: flex;
	gap: 12px;
	flex-direction: column;
	align-items: stretch;

	:deep(.button-vue) {
		width: 100%;
	}
}
</style>
