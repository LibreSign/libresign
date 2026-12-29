<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<td ref="rootElement" class="files-list__row-actions">
		<!-- Menu actions -->
		<NcActions
			v-model:open="openedMenu"
			:boundaries-element="boundariesElement"
			:container="boundariesElement"
			:force-name="true"
			variant="tertiary"
			@close="openedMenu = false">
			<!-- Default actions list-->
			<NcActionButton
				v-for="action in visibleMenu"
				:key="action.id"
				:ref="`action-${action.id}`"
				:class="{
					[`files-list__row-action-${action.id}`]: true,
				}"
				:aria-label="action.title"
				:title="action.title"
				@click.stop="onActionClick(action)">
				<template #icon>
					<NcLoadingIcon v-if="loading === action.id" :size="18" />
					<NcIconSvgWrapper v-else :svg="action.iconSvgInline" />
				</template>
				{{ action.title }}
			</NcActionButton>
		</NcActions>
		<NcDialog
			v-if="confirmDelete"
			v-model:open="confirmDelete"
			:name="confirmDialogTitle"
			:no-close="deleting">
			{{ deleteConfirmationMessage }}
			<NcCheckboxRadioSwitch
				v-model="deleteFile"
				type="switch"
				:disabled="deleting">
				{{ alsoDeleteFileLabel }}
			</NcCheckboxRadioSwitch>
			<template #actions>
				<NcButton
					variant="primary"
					:disabled="deleting"
					@click="doDelete()">
					<template #icon>
						<NcLoadingIcon v-if="deleting" :size="20" />
					</template>
					{{ okLabel }}
				</NcButton>
				<NcButton
					:disabled="deleting"
					@click="confirmDelete = false">
					{{ cancelLabel }}
				</NcButton>
			</template>
		</NcDialog>
	</td>
</template>

<script setup lang="ts">
import type { FileEntrySource } from '../../../composables/useFileEntry.js'

import svgAccountCheck from '@mdi/svg/svg/account-check.svg?raw'
import svgDelete from '@mdi/svg/svg/delete.svg?raw'
import svgFileDocument from '@mdi/svg/svg/file-document-outline.svg?raw'
import svgInformation from '@mdi/svg/svg/information-outline.svg?raw'
import svgPencil from '@mdi/svg/svg/pencil-outline.svg?raw'
import svgSignature from '@mdi/svg/svg/signature.svg?raw'
import svgTextBoxCheck from '@mdi/svg/svg/text-box-check.svg?raw'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { addCurrentAccountAsSigner, isAccountIdentificationEnabled } from '../../../services/selfSigning.ts'
import { useActionsMenuStore } from '../../../store/actionsmenu.js'
import { useFilesStore } from '../../../store/files.js'
import { usePoliciesStore } from '../../../store/policies.ts'
import { useSidebarStore } from '../../../store/sidebar.js'
import { useSignStore } from '../../../store/sign.js'
import { deletionErrorMessage } from '../../../utils/deletionError.ts'
import { openFilesListSidebarForFile } from '../../../utils/filesListSidebar.ts'
import { getSigningRouteUuid } from '../../../utils/signRequestUuid.ts'
import { openDocument } from '../../../utils/viewer.js'

defineOptions({
	name: 'FileEntryActions',
})

const props = withDefaults(defineProps<{
	opened?: boolean
	source: SourceFile
	loading: boolean | string
}>(), {
	opened: false,
})

const emit = defineEmits<{
	(e: 'rename'): void
	(e: 'start-rename'): void
}>()

type SourceFile = FileEntrySource & {
	settings?: {
		isApprover?: boolean
	}
	signers?: Array<{
		me?: boolean
		sign_request_uuid?: string | null
	}>
}

type MenuAction = {
	id: string
	title: string
	iconSvgInline: string
}

const router = useRouter()
const actionsMenuStore = useActionsMenuStore()
const filesStore = useFilesStore()
const policiesStore = usePoliciesStore()
const sidebarStore = useSidebarStore()
const signStore = useSignStore()

const rootElement = ref<HTMLElement | null>(null)
const enabledMenuActions = ref<MenuAction[]>([])
const confirmDelete = ref(false)
const deleteFile = ref(true)
const deleting = ref(false)
const documentData = ref(loadState('libresign', 'file_info', {}))
const hasInfo = ref(false)

// TRANSLATORS Generic confirm dialog title.
const confirmDialogTitle = t('libresign', 'Confirm')
// TRANSLATORS Warning message shown before deleting a signature request.
const deleteConfirmationMessage = t('libresign', 'The signature request will be deleted. Do you confirm this action?')
// TRANSLATORS Switch label enabling deletion of the underlying file in addition to request metadata.
const alsoDeleteFileLabel = t('libresign', 'Also delete the file.')
// TRANSLATORS Confirmation button label.
const okLabel = t('libresign', 'Ok')
// TRANSLATORS Cancel button label.
const cancelLabel = t('libresign', 'Cancel')
// TRANSLATORS Context-menu action label for creating a new signature request from file.
const actionRequestSignatureLabel = t('libresign', 'Request signature')
// TRANSLATORS Context menu action to prepare the current account as signer.
const actionSignMyselfLabel = t('libresign', 'Sign myself')
// TRANSLATORS Context-menu action label opening request details.
const actionDetailsLabel = t('libresign', 'Details')
// TRANSLATORS Context-menu action label to rename entry.
const actionRenameLabel = t('libresign', 'Rename')
// TRANSLATORS Context-menu action label to open validation view.
const actionValidateLabel = t('libresign', 'Validate')
// TRANSLATORS Context-menu action label to begin signing flow.
const actionSignLabel = t('libresign', 'Sign')
// TRANSLATORS Context-menu action label to delete entry.
const actionDeleteLabel = t('libresign', 'Delete')
// TRANSLATORS Context-menu action label to open file in viewer.
const actionOpenFileLabel = t('libresign', 'Open file')

const openedMenu = computed({
	get: () => actionsMenuStore.opened === props.source.id,
	set: (opened) => {
		actionsMenuStore.opened = opened ? props.source.id : null
		// Only a right-click positions the menu; `closed` is not reliably emitted to reset it
		resetMenuPosition()
	},
})

const visibleMenu = computed(() => enabledMenuActions.value.filter((action) => visibleIf(action)))
const file = computed(() => filesStore.files[props.source.id])
const boundariesElement = computed(() => document.querySelector('.app-content > .files-list')
	|| document.querySelector('.app-content')
	|| document.body)

function registerAction(action: MenuAction) {
	enabledMenuActions.value = [...enabledMenuActions.value, action]
}

function getSignRouteUuid(file: SourceFile | null | undefined) {
	return getSigningRouteUuid(file) || ''
}

function visibleIf(action: Pick<MenuAction, 'id'>) {
	let visible = false
	if (action.id === 'request-signature' || action.id === 'sign-myself') {
		visible = filesStore.canRequestSign
			&& (props.source?.signersCount ?? props.source?.signers?.length ?? 0) === 0
			&& (action.id !== 'sign-myself' || (props.source.nodeType !== 'envelope'
				&& isAccountIdentificationEnabled(policiesStore.getEffectiveValue('identify_methods'))))
	} else if (action.id === 'details') {
		visible = (props.source?.signersCount ?? props.source?.signers?.length ?? 0) > 0
	} else if (action.id === 'rename') {
		visible = true
	} else if (action.id === 'sign') {
		visible = filesStore.canSign(file.value)
	} else if (action.id === 'validate') {
		visible = filesStore.canValidate(file.value)
	} else if (action.id === 'delete') {
		visible = filesStore.canDelete(file.value)
	} else if (action.id === 'open') {
		visible = props.source?.nodeType !== 'envelope'
			&& !filesStore.isOriginalFileDeleted(file.value)
	}
	return visible
}

async function onActionClick(action: Pick<MenuAction, 'id'>) {
	openedMenu.value = false
	if (action.id === 'details' || action.id === 'request-signature' || action.id === 'sign-myself') {
		if (action.id === 'details') {
			await openFilesListSidebarForFile(props.source.id, {
				filesStore,
				sidebarStore,
				signStore,
			})
			return
		}
		if (!filesStore.canRequestSign) {
			return
		}
		filesStore.selectFile(props.source.id)
		sidebarStore.activeRequestSignatureTab()
		if (action.id === 'sign-myself') {
			try {
				await policiesStore.fetchEffectivePolicies()
				const response = await addCurrentAccountAsSigner(filesStore, policiesStore.getEffectiveValue('identify_methods'), { readyToSign: true })
				if (response && 'success' in response && response.success === false) {
					// TRANSLATORS Error shown when the signed-in account cannot join a signature request.
					showError(('message' in response && response.message) || t('libresign', 'Cannot add your account as signer'))
				}
			} catch {
				// TRANSLATORS Error shown when adding the current account to a signature request fails.
				showError(t('libresign', 'Failed to add signer'))
			}
		}
	} else if (action.id === 'sign') {
		const detailedFile = await filesStore.fetchFileDetail({ fileId: props.source.id, force: true }) as SourceFile | undefined
		const signRequestUuid = getSignRouteUuid(detailedFile)
		if (!signRequestUuid || !detailedFile) {
			return
		}
		filesStore.selectFile(props.source.id)
		signStore.setFileToSign(detailedFile)
		await router.push({
			name: 'SignPDF',
			params: {
				uuid: signRequestUuid,
			},
		})
		sidebarStore.activeSignTab()
	} else if (action.id === 'validate') {
		if (!props.source.uuid) {
			return
		}
		sidebarStore.hideSidebar()
		router.push({
			name: 'ValidationFile',
			params: {
				uuid: props.source.uuid,
			},
		})
	} else if (action.id === 'delete') {
		confirmDelete.value = true
	} else if (action.id === 'rename') {
		emit('start-rename')
	} else if (action.id === 'open') {
		await openFile()
	}
}

async function doDelete() {
	deleting.value = true
	try {
		await filesStore.delete(props.source, deleteFile.value)
	} catch (error) {
		showError(deletionErrorMessage(error))
	} finally {
		deleting.value = false
	}
}

function openFile() {
	const fileUrl = props.source.file
		|| generateUrl('/apps/libresign/p/pdf/{uuid}', { uuid: props.source.uuid })

	return openDocument({
		fileUrl,
		filename: props.source.name,
		nodeId: props.source.nodeId ?? 0,
	})
}

function doRename(newName: string) {
	if (!props.source.uuid) {
		return Promise.resolve()
	}
	return filesStore.rename(props.source.uuid, newName)
}

function resetMenuPosition() {
	const root = rootElement.value?.closest('.app-content') as HTMLElement | null
	if (root) {
		root.style.removeProperty('--mouse-pos-x')
		root.style.removeProperty('--mouse-pos-y')
	}
}

onMounted(() => {
	registerAction({
		id: 'request-signature',
		title: actionRequestSignatureLabel,
		iconSvgInline: svgSignature,
	})
	registerAction({
		id: 'sign-myself',
		title: actionSignMyselfLabel,
		iconSvgInline: svgAccountCheck,
	})
	registerAction({
		id: 'details',
		title: actionDetailsLabel,
		iconSvgInline: svgInformation,
	})
	registerAction({
		id: 'rename',
		title: actionRenameLabel,
		iconSvgInline: svgPencil,
	})
	registerAction({
		id: 'validate',
		title: actionValidateLabel,
		iconSvgInline: svgTextBoxCheck,
	})
	registerAction({
		id: 'sign',
		title: actionSignLabel,
		iconSvgInline: svgSignature,
	})
	registerAction({
		id: 'delete',
		title: actionDeleteLabel,
		iconSvgInline: svgDelete,
	})
	registerAction({
		id: 'open',
		title: actionOpenFileLabel,
		iconSvgInline: svgFileDocument,
	})
	hasInfo.value = Object.keys(documentData.value as Record<string, unknown>).length > 0
})

defineExpose({
	enabledMenuActions,
	confirmDelete,
	deleteFile,
	deleting,
	documentData,
	hasInfo,
	visibleIf,
	onActionClick,
	registerAction,
	doDelete,
	openFile,
	doRename,
})
</script>

<style lang="scss">
// Allow right click to define the position of the menu
.app-content[style*="mouse-pos-x"] .v-popper__popper {
	transform: translate3d(var(--mouse-pos-x), var(--mouse-pos-y), 0px) !important;

	// If the menu is too close to the bottom, we move it up
	&[data-popper-placement="top"] {
		// 34px added to align with the top of the cursor
		transform: translate3d(var(--mouse-pos-x), calc(var(--mouse-pos-y) - 50vh + 34px), 0px) !important;
	}
	// Hide arrow if floating
	.v-popper__arrow-container {
		display: none;
	}
}
</style>

<style lang="scss" scoped>
:deep(.button-vue--icon-and-text, .files-list__row-action-sharing-status) {
	.button-vue__text {
		color: var(--color-primary-element);
	}
	.button-vue__icon {
		color: var(--color-primary-element);
	}
}
</style>
