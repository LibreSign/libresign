<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppContent>
		<div class="id-docs-validation">
			<div class="id-docs-validation__toolbar">
				<div class="filter-wrapper" :class="{ 'filter-wrapper--active': hasActiveFilters }">
					<NcActions :aria-label="filterActionLabel">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFilter" :size="20" />
						</template>
						<NcActionInput
							v-model="filters.owner"
							:label="ownerFilterLabel"
							@update:modelValue="onFilterChange">
							<template #icon>
								<NcIconSvgWrapper :path="mdiAccount" :size="20" />
							</template>
						</NcActionInput>

						<NcActionButton
							type="radio"
							:model-value="filters.status?.value === 'signed'"
							@update:modelValue="setStatusFilter('signed', $event)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiCheckCircle" :size="20" />
							</template>
							<!-- TRANSLATORS Filter for documents that have already been approved by an authorized reviewer. -->
							{{ t('libresign', 'Approved') }}
						</NcActionButton>

						<NcActionButton
							type="radio"
							:model-value="filters.status?.value === 'pending'"
							@update:modelValue="setStatusFilter('pending', $event)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiClockAlert" :size="20" />
							</template>
							<!-- TRANSLATORS Filter for documents that have not yet completed the approval workflow. -->
							{{ t('libresign', 'Pending') }}
						</NcActionButton>

						<NcActionButton
							type="radio"
							:model-value="filters.status?.value === 'rejected'"
							@update:modelValue="setStatusFilter('rejected', $event)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiCloseCircleOutline" :size="20" />
							</template>
							<!-- TRANSLATORS Status filter for identification documents that an approver refused. -->
							{{ t('libresign', 'Rejected') }}
						</NcActionButton>

						<NcActionSeparator v-if="hasActiveFilters" />

						<NcActionButton
							v-if="hasActiveFilters"
							@click="clearFilters">
							<template #icon>
								<NcIconSvgWrapper :path="mdiClose" :size="20" />
							</template>
							<!-- TRANSLATORS Action to remove all active identification document list filters. -->
							{{ t('libresign', 'Clear filters') }}
						</NcActionButton>
					</NcActions>
					<span v-if="hasActiveFilters" class="filter-badge" aria-hidden="true">{{ activeFilterCount }}</span>
				</div>
			</div>

			<NcLoadingIcon v-if="loading" :size="44" />

			<NcEmptyContent
				v-else-if="filteredDocuments.length === 0"
				:name="emptyDocumentsLabel">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFileDocument" :size="64" />
				</template>
			</NcEmptyContent>

			<div
				v-else
				ref="scrollContainer"
				class="container-account-docs-to-validate"
				@scroll="onScroll">
				<table class="id-docs-table">
					<thead>
						<tr>
							<th class="id-docs-table__cell--spacer id-docs-table__cell--frozen-left id-docs-table__cell--frozen-spacer" />
							<th class="sortable id-docs-table__cell--frozen-left id-docs-table__cell--frozen-owner" @click="sortColumn('owner')">
								<!-- TRANSLATORS Table column for the owner of the identification document. -->
								{{ t('libresign', 'Owner') }}
								<span v-if="sortBy === 'owner'" class="sort-indicator">
									{{ sortOrder === 'ASC' ? '▲' : '▼' }}
								</span>
							</th>
							<th class="sortable" @click="sortColumn('file_type')">
								<!-- TRANSLATORS Table column for the category of the identification document. -->
								{{ t('libresign', 'Type') }}
								<span v-if="sortBy === 'file_type'" class="sort-indicator">
									{{ sortOrder === 'ASC' ? '▲' : '▼' }}
								</span>
							</th>
							<th class="sortable" @click="sortColumn('status')">
								<!-- TRANSLATORS Table column for the approval status of the identification document. -->
								{{ t('libresign', 'Status') }}
								<span v-if="sortBy === 'status'" class="sort-indicator">
									{{ sortOrder === 'ASC' ? '▲' : '▼' }}
								</span>
							</th>
							<th>
								<!-- TRANSLATORS Table column showing the reviewer who approved or rejected the identification document. -->
								{{ t('libresign', 'Reviewed by') }}
							</th>
							<th class="id-docs-table__cell--frozen-right">
								<!-- TRANSLATORS Table column containing actions available for each identification document. -->
								{{ t('libresign', 'Actions') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="(doc, index) in filteredDocuments" :key="`doc-${index}-${doc.file.file.nodeId}-${doc.file_type.type}`">
							<td class="id-docs-table__cell--spacer id-docs-table__cell--frozen-left id-docs-table__cell--frozen-spacer">
								<NcAvatar
									:user="doc.account?.userId ?? doc.account?.displayName"
									:display-name="doc.account?.displayName || doc.account?.userId"
									:size="32"
									:disable-menu="true" />
							</td>
							<td class="id-docs-table__cell--frozen-left id-docs-table__cell--frozen-owner">
								{{ doc.account?.displayName || doc.account?.userId || '-' }}
							</td>
							<td>
								{{ doc.file_type.name }}
							</td>
							<td>
								{{ doc.rejection ? rejectedStatusLabel : doc.file.status === FILE_STATUS.PARTIAL_SIGNED ? waitingApprovalStatusLabel : doc.file.statusText }}
								<p v-if="doc.rejection" class="rejection-explanation">
									{{ doc.rejection.reason }}
								</p>
							</td>
							<td>
								<template v-if="doc.rejection">
									<div v-if="doc.rejection.by" class="rejection-reviewer">
										<NcAvatar
											:user="doc.rejection.by"
											:display-name="doc.rejection.by"
											:size="32"
											:disable-menu="true" />
										<!-- TRANSLATORS Identifies the reviewer who rejected the identification document. {user} is the reviewer's username. -->
										{{ t('libresign', 'Rejected by {user}', { user: doc.rejection.by }) }}
									</div>
									<div v-if="doc.rejection.at" class="rejection-timestamp">
										{{ formatRejectionDate(doc.rejection.at) }}
									</div>
								</template>
								<template v-else-if="doc.file?.signers?.length > 0 && doc.file.signers[0].sign_date">
									<NcAvatar
										v-if="doc.file.signers[0].uid"
										:user="doc.file.signers[0].uid"
										:display-name="doc.file.signers[0].displayName"
										:size="32"
										:disable-menu="true" />
									{{ doc.file.signers[0].displayName }}
								</template>
								<template v-else>
									-
								</template>
							</td>
							<td class="id-docs-table__cell--frozen-right">
								<NcActions :force-name="true" :inline="4">
									<template v-if="doc.file?.status === FILE_STATUS.SIGNED">
										<NcActionButton @click="openValidationURL(doc)">
											<template #icon>
												<NcIconSvgWrapper :path="mdiEye" :size="20" />
											</template>
											<!-- TRANSLATORS "Validate" here is a technical process: checking the cryptographic integrity of the signatures, the certificate chain and revocation status. It does NOT mean approving or authorizing something. -->
											{{ t('libresign', 'Validate') }}
										</NcActionButton>
									</template>
									<template v-else>
										<NcActionButton @click="openFile(doc)">
											<template #icon>
												<NcIconSvgWrapper :path="mdiFileDocumentOutline" :size="20" />
											</template>
											<!-- TRANSLATORS Action to view the submitted identification document. -->
											{{ t('libresign', 'Open file') }}
										</NcActionButton>
									</template>
									<NcActionButton
										v-if="!doc.rejection && (doc.file?.status === FILE_STATUS.ABLE_TO_SIGN || doc.file?.status === FILE_STATUS.PARTIAL_SIGNED)"
										:aria-label="reviewAndApproveLabel"
										@click="openApprove(doc)">
										<template #icon>
											<NcIconSvgWrapper :path="mdiPencil" :size="20" />
										</template>
										{{ reviewAndApproveLabel }}
									</NcActionButton>
									<NcActionButton
										v-if="!doc.rejection && (doc.file?.status === FILE_STATUS.ABLE_TO_SIGN || doc.file?.status === FILE_STATUS.PARTIAL_SIGNED)"
										@click="openRejectDialog(doc)">
										<template #icon>
											<NcIconSvgWrapper :path="mdiCloseCircleOutline" :size="20" />
										</template>
										<!-- TRANSLATORS Action to refuse an identification document submitted for approval. -->
										{{ t('libresign', 'Reject') }}
									</NcActionButton>
									<NcActionButton v-if="!doc.rejection" @click="deleteDocument(doc)">
										<template #icon>
											<NcIconSvgWrapper :path="mdiDelete" :size="20" />
										</template>
										<!-- TRANSLATORS Action to delete an identification document that has not been rejected. -->
										{{ t('libresign', 'Delete') }}
									</NcActionButton>
								</NcActions>
							</td>
						</tr>
					</tbody>
				</table>

				<div v-if="loadingMore" class="id-docs-validation__loading-more">
					<NcLoadingIcon :size="32" />
				</div>

				<div v-if="!hasMore && documentList.length > 0" class="id-docs-validation__end">
					<!-- TRANSLATORS End of the paginated identification document review list. -->
					{{ t('libresign', 'No more entries to load') }}
				</div>
			</div>
			<div v-if="!loading && hasMore" class="id-docs-validation__loading-more">
				<NcButton :disabled="loadingMore" @click="loadNextPage">
					<!-- TRANSLATORS Load the next page of identification documents, including when the current filter has no matches. -->
					{{ t('libresign', 'Load more') }}
				</NcButton>
			</div>
		</div>
		<NcDialog
			v-if="rejectionDocument"
			:name="rejectDialogTitle"
			size="normal"
			:no-close="rejecting"
			@closing="closeRejectDialog">
			<!-- TRANSLATORS Explains why an approver must supply a rejection reason and what happens next to the signer's document. -->
			<p>{{ t('libresign', 'Explain why this document cannot be approved. The signer will receive the reason and can upload a replacement.') }}</p>
			<NcTextArea
				v-model="rejectionReason"
				:label="rejectionReasonLabel"
				:placeholder="rejectionReasonPlaceholder"
				:maxlength="1024"
				:disabled="rejecting" />
			<template #actions>
				<NcButton :disabled="rejecting" @click="closeRejectDialog">
					<!-- TRANSLATORS Action to close the rejection dialog without rejecting the document. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="rejecting || !rejectionReason.trim() || rejectionReason.trim().length > 1024"
					@click="rejectDocument">
					<!-- TRANSLATORS Action to confirm the rejection of an identification document after entering a reason. -->
					{{ t('libresign', 'Reject document') }}
				</NcButton>
			</template>
		</NcDialog>
	</NcAppContent>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
	mdiAccount,
	mdiCheckCircle,
	mdiClockAlert,
	mdiCloseCircleOutline,
	mdiClose,
	mdiDelete,
	mdiEye,
	mdiFileDocument,
	mdiFileDocumentOutline,
	mdiFilter,
	mdiPencil,
} from '@mdi/js'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'

import { FILE_STATUS } from '../../constants.js'
import { openDocument } from '../../utils/viewer.js'
import { useUserConfigStore } from '../../store/userconfig.js'
import logger from '../../logger.js'
import type { operations, components } from '../../types/openapi/openapi.ts'

import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

type SortField = 'owner' | 'file_type' | 'status'
type SortOrder = 'ASC' | 'DESC' | null

type StatusOption = {
	value: 'signed' | 'pending' | 'rejected'
	label: string
}

type PersistedStatusFilter = StatusOption['value'] | null
type IdDocEntry = components['schemas']['IdDocFile']
type IdDocsListQuery = NonNullable<operations['id_docs-list-to-approval']['parameters']['query']>
type IdDocsListSuccess = operations['id_docs-list-to-approval']['responses'][200]['content']['application/json']
type IdDocsListError = operations['id_docs-list-to-approval']['responses'][404]['content']['application/json']
type IdDocsDeleteError = operations['id_docs-delete']['responses'][401]['content']['application/json']
type UserConfigFilters = {
	owner?: string
	status?: PersistedStatusFilter
}
type UserConfigSort = {
	sortBy?: SortField | null
	sortOrder?: SortOrder
}
type UserConfigStore = {
	id_docs_filters?: UserConfigFilters
	id_docs_sort?: UserConfigSort
	update: (key: 'id_docs_filters' | 'id_docs_sort', value: UserConfigFilters | UserConfigSort) => Promise<unknown> | unknown
}

defineOptions({
	name: 'IdDocsValidation',
})
const SORT_FIELDS: readonly SortField[] = ['owner', 'file_type', 'status']
// TRANSLATORS Label of the filter for the owner of the submitted identification document.
const ownerFilterLabel = t('libresign', 'Owner')
// TRANSLATORS Empty state in the identification document review list when no documents match.
const emptyDocumentsLabel = t('libresign', 'No documents to validate')
// TRANSLATORS Button for opening a submitted document so a reviewer can inspect it and record approval.
const reviewAndApproveLabel = t('libresign', 'Review and approve')
// TRANSLATORS Status displayed for an identification document rejected by a reviewer.
const rejectedStatusLabel = t('libresign', 'Rejected')
// TRANSLATORS Status displayed for an identification document awaiting approval.
const waitingApprovalStatusLabel = t('libresign', 'waiting for approval')
// TRANSLATORS Title of the confirmation dialog for rejecting an identification document.
const rejectDialogTitle = t('libresign', 'Reject identification document')
// TRANSLATORS Label for the required text field explaining why the approver rejected a submitted document.
const rejectionReasonLabel = t('libresign', 'Rejection reason')
// TRANSLATORS Placeholder suggesting an expired identification document as a possible rejection reason.
const rejectionReasonPlaceholder = t('libresign', 'For example: The document has expired.')
const STATUS_OPTIONS: StatusOption[] = [
	// TRANSLATORS Filter status label meaning the document already has the required signature approval result.
	{ value: 'signed', label: t('libresign', 'Approved') },
	// TRANSLATORS Filter status label meaning the document is still waiting for validation or approval.
	{ value: 'pending', label: t('libresign', 'Pending') },
	// TRANSLATORS Filter status label indicating that an approver has rejected an identification document.
	{ value: 'rejected', label: t('libresign', 'Rejected') },
]

const router = useRouter()
const userConfigStore = useUserConfigStore() as UserConfigStore
const scrollContainer = ref<HTMLElement | null>(null)
const documentList = ref<IdDocEntry[]>([])
const rejectionDocument = ref<IdDocEntry | null>(null)
const rejectionReason = ref('')
const rejecting = ref(false)
const loading = ref(true)
const loadingMore = ref(false)
const page = ref(1)
const length = ref(50)
const total = ref(0)
const hasMore = ref(true)
let paginationGeneration = 0
const storedSort = userConfigStore.id_docs_sort
const initialSortBy = isSortField(storedSort?.sortBy)
	? storedSort.sortBy
	: null
const initialSortOrder = isSortOrder(storedSort?.sortOrder)
	? storedSort.sortOrder
	: null
const sortBy = ref<SortField | null>(initialSortBy)
const sortOrder = ref<SortOrder>(initialSortOrder)
const filters = reactive({
	owner: userConfigStore.id_docs_filters?.owner || '',
	status: getStatusOption(userConfigStore.id_docs_filters?.status) as StatusOption | null,
})

const hasActiveFilters = computed(() => !!(filters.owner || filters.status))
const activeFilterCount = computed(() => {
	let count = 0
	if (filters.owner) {
		count++
	}
	if (filters.status) {
		count++
	}
	return count
})
const filterActionLabel = computed(() => {
	if (hasActiveFilters.value) {
		// TRANSLATORS {count} is the number of active filters on the submitted-document approval list.
		return t('libresign', 'Filters ({count})', { count: activeFilterCount.value })
	}
	// TRANSLATORS Name of the button that opens the list of approval-queue filters.
	return t('libresign', 'Filters')
})
const filteredDocuments = computed(() => {
	let docs = [...documentList.value]

	if (filters.owner) {
		const ownerLower = filters.owner.toLowerCase()
		docs = docs.filter((doc) => {
			const displayName = doc.account.displayName || doc.account.userId
			return displayName.toLowerCase().includes(ownerLower)
		})
	}

	if (filters.status?.value === 'signed') {
		docs = docs.filter((doc) => !doc.rejection && doc.file.status === FILE_STATUS.SIGNED)
	} else if (filters.status?.value === 'pending') {
		docs = docs.filter((doc) => !doc.rejection && doc.file.status !== FILE_STATUS.SIGNED)
	} else if (filters.status?.value === 'rejected') {
		docs = docs.filter((doc) => Boolean(doc.rejection))
	}

	return docs
})

let filterTimeout: ReturnType<typeof setTimeout> | undefined

function isSortField(value: unknown): value is SortField {
	return typeof value === 'string' && SORT_FIELDS.includes(value as SortField)
}

function isSortOrder(value: unknown): value is Exclude<SortOrder, null> {
	return value === 'ASC' || value === 'DESC'
}

/**
 * Database rejection datetimes are UTC without a timezone suffix.
 * Parse SQL and ISO-8601 timestamps consistently in the viewer's timezone.
 */
function formatRejectionDate(value: string): string {
	const timestamp = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value)
		? value.replace(' ', 'T') + 'Z'
		: value
	const parsed = new Date(timestamp)
	return Number.isNaN(parsed.getTime()) ? '-' : parsed.toLocaleString()
}

function getStatusOption(status: UserConfigFilters['status']): StatusOption | null {
	if (!status) {
		return null
	}

	return STATUS_OPTIONS.find((option) => option.value === status) || null
}

function getErrorMessage(error: unknown): string | null {
	if (typeof error !== 'object' || error === null || !('response' in error)) {
		return null
	}

	const response = error.response
	if (typeof response !== 'object' || response === null || !('data' in response)) {
		return null
	}

	const data = response.data as IdDocsListError | IdDocsDeleteError | undefined
	if (!data?.ocs?.data || typeof data.ocs.data !== 'object') {
		return null
	}

	if ('message' in data.ocs.data && typeof data.ocs.data.message === 'string') {
		return data.ocs.data.message
	}

	if ('messages' in data.ocs.data && Array.isArray(data.ocs.data.messages)) {
		return data.ocs.data.messages[0] ?? null
	}

	return null
}

async function loadDocuments(append = false) {
	if (!append) {
		paginationGeneration++
		loading.value = true
		loadingMore.value = false
		page.value = 1
		documentList.value = []
		hasMore.value = false
	} else {
		loadingMore.value = true
	}
	const generation = paginationGeneration

	try {
		const params: IdDocsListQuery = {
			page: page.value,
			length: length.value,
		}

		if (sortBy.value) {
			params.sortBy = sortBy.value
			params.sortOrder = sortOrder.value
		}

		const response = await axios.get(
			generateOcsUrl('/apps/libresign/api/v1/id-docs/approval/list'),
			{ params },
		)

		if (generation !== paginationGeneration) {
			return
		}

		const data = (response.data as IdDocsListSuccess).ocs.data
		const documents = data.data ?? []

		if (append) {
			documentList.value.push(...documents)
		} else {
			documentList.value = documents
		}

		total.value = data.pagination.total
		hasMore.value = documentList.value.length < total.value
	} catch (error: unknown) {
		if (generation !== paginationGeneration) {
			return
		}
		if (append) {
			page.value--
		}
		// TRANSLATORS Fallback error shown when the identification document list cannot be loaded.
		showError(getErrorMessage(error) || t('libresign', 'Failed to load documents'))
	} finally {
		if (generation === paginationGeneration) {
			loading.value = false
			loadingMore.value = false
		}
	}
}

function onScroll(event: Event) {
	const container = event.target as HTMLElement
	const scrollPosition = container.scrollTop + container.clientHeight
	const scrollHeight = container.scrollHeight

	if (scrollPosition >= scrollHeight * 0.8) {
		void loadNextPage()
	}
}

async function loadNextPage() {
	if (loading.value || loadingMore.value || !hasMore.value) {
		return
	}
	page.value++
	await loadDocuments(true)
}

function openApprove(doc: IdDocEntry) {
	router.push({
		name: 'IdDocsApprove',
		params: { uuid: doc.file.uuid },
		query: { idDocApproval: 'true' },
	})
}

function openRejectDialog(doc: IdDocEntry) {
	rejectionDocument.value = doc
	rejectionReason.value = ''
}

function closeRejectDialog() {
	if (!rejecting.value) {
		rejectionDocument.value = null
		rejectionReason.value = ''
	}
}

async function rejectDocument() {
	if (!rejectionDocument.value || !rejectionReason.value.trim() || rejecting.value) {
		return
	}
	rejecting.value = true
	try {
		await axios.post(
			generateOcsUrl('/apps/libresign/api/v1/id-docs/{nodeId}/reject', {
				nodeId: rejectionDocument.value.file.file.nodeId,
			}),
			{ reason: rejectionReason.value.trim() },
		)
		rejectionDocument.value = null
		rejectionReason.value = ''
		// TRANSLATORS Confirmation shown to an approver after rejecting an identification document.
		showSuccess(t('libresign', 'Identification document rejected.'))
		await loadDocuments()
	} catch (error: unknown) {
		// TRANSLATORS Fallback error shown when a document rejection request fails.
		showError(getErrorMessage(error) || t('libresign', 'Unable to reject document'))
	} finally {
		rejecting.value = false
	}
}

async function deleteDocument(doc: IdDocEntry) {
	try {
		await axios.delete(generateOcsUrl('/apps/libresign/api/v1/id-docs/{nodeId}', { nodeId: doc.file.file.nodeId }))
		await loadDocuments()
	} catch (error: unknown) {
		// TRANSLATORS Fallback error shown when deletion of an identification document fails.
		showError(getErrorMessage(error) || t('libresign', 'Failed to delete document'))
	}
}

function openFile(doc: IdDocEntry) {
	const fileUrl = doc.file.file.url

	if (!fileUrl) {
		// TRANSLATORS Error shown when the submitted identification document has no accessible file URL.
		showError(t('libresign', 'File not found'))
		return
	}

	return openDocument({
		fileUrl,
		filename: doc.file.name,
		nodeId: doc.file.file.nodeId,
	})
}

function openValidationURL(doc: IdDocEntry) {
	router.push({
		name: 'ValidationFile',
		params: { uuid: doc.file.uuid },
	})
}

function onFilterChange() {
	clearTimeout(filterTimeout)
	filterTimeout = setTimeout(() => {
		saveFilters()
	}, 500)
}

async function saveFilters() {
	try {
		await userConfigStore.update('id_docs_filters', {
			owner: filters.owner,
			status: filters.status?.value ?? null,
		})
	} catch (error) {
		logger.error('Failed to save filters', { error })
	}
}

function clearFilters() {
	filters.owner = ''
	filters.status = null
	saveFilters()
}

function setStatusFilter(status: StatusOption['value'], value: boolean) {
	if (value) {
		filters.status = STATUS_OPTIONS.find((option) => option.value === status) || null
	} else {
		filters.status = null
	}
	onFilterChange()
}

function sortColumn(column: SortField) {
	if (sortBy.value === column) {
		if (sortOrder.value === 'DESC') {
			sortOrder.value = 'ASC'
		} else if (sortOrder.value === 'ASC') {
			sortBy.value = null
			sortOrder.value = null
		}
	} else {
		sortBy.value = column
		sortOrder.value = 'DESC'
	}
	saveSort()
	loadDocuments()
}

async function saveSort() {
	try {
		await userConfigStore.update('id_docs_sort', {
			sortBy: sortBy.value,
			sortOrder: sortOrder.value,
		})
	} catch (error) {
		logger.error('Failed to save sort', { error })
	}
}

onMounted(() => {
	loadDocuments()
})

onBeforeUnmount(() => {
	paginationGeneration++
	clearTimeout(filterTimeout)
})

defineExpose({
	t,
	FILE_STATUS,
	userConfigStore,
	scrollContainer,
	documentList,
	loading,
	loadingMore,
	page,
	length,
	total,
	hasMore,
	sortBy,
	sortOrder,
	filters,
	statusOptions: STATUS_OPTIONS,
	hasActiveFilters,
	activeFilterCount,
	filteredDocuments,
	formatRejectionDate,
	loadDocuments,
	onScroll,
	openApprove,
	deleteDocument,
	openRejectDialog,
	closeRejectDialog,
	rejectDocument,
	rejectionDocument,
	rejectionReason,
	rejecting,
	openFile,
	openValidationURL,
	onFilterChange,
	saveFilters,
	clearFilters,
	setStatusFilter,
	sortColumn,
	saveSort,
	mdiAccount,
	mdiCheckCircle,
	mdiClockAlert,
	mdiCloseCircleOutline,
	mdiClose,
	mdiDelete,
	mdiEye,
	mdiFileDocument,
	mdiFileDocumentOutline,
	mdiFilter,
	mdiPencil,
})
</script>

<style lang="scss" scoped>
.id-docs-validation {
	height: 100%;
	display: flex;
	flex-direction: column;

	&__toolbar {
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 12px;
		margin-right: 12px;
		margin-bottom: 12px;

		.filter-wrapper {
			position: relative;

			&--active :deep(button) {
				background-color: var(--color-primary-element-light) !important;

				&:hover {
					background-color: var(--color-primary-element-light-hover) !important;
				}
			}
		}

		.filter-badge {
			position: absolute;
			top: -8px;
			right: -8px;
			z-index: 100;
			min-width: 18px;
			height: 18px;
			padding: 0 5px;
			background-color: var(--color-primary-element);
			color: var(--color-primary-element-text);
			border-radius: 9px;
			font-size: 11px;
			font-weight: 600;
			line-height: 18px;
			box-shadow: 0 0 0 2px var(--color-main-background);
			pointer-events: none;
		}
	}

	&__loading-more {
		padding: 20px;
		text-align: center;
	}

	&__end {
		padding: 20px;
		text-align: center;
		color: var(--color-text-maxcontrast);
		font-size: 14px;
	}
}

.container-account-docs-to-validate {
	flex: 1;
	overflow-y: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	width: 100%;
}

.id-docs-table {
	$spacer-width: 44px;
	$cell-padding: 12px;
	$frozen-z-body: 2;
	$frozen-z-head: 20;
	$sticky-z-head: 10;

	width: 100%;
	border-collapse: collapse;

	@mixin frozen-separator($side) {
		content: '';
		position: absolute;
		top: 0;
		bottom: 0;
		width: 1px;
		background-color: var(--color-border);
		@if $side == 'right' {
			right: 0;
		} @else {
			left: 0;
		}
	}

	thead {
		th {
			position: sticky;
			top: 0;
			background-color: var(--color-main-background);
			z-index: $sticky-z-head;
			padding: $cell-padding;
			text-align: left;
			font-weight: 600;
			border-bottom: 2px solid var(--color-border);
			white-space: nowrap;

			&.id-docs-table__cell--frozen-spacer,
			&.id-docs-table__cell--frozen-owner,
			&.id-docs-table__cell--frozen-right {
				z-index: $frozen-z-head;
			}

			&.sortable {
				cursor: pointer;
				user-select: none;
				transition: background-color 0.2s;

				&:hover {
					background-color: var(--color-background-hover);
				}

				.sort-indicator {
					margin-left: 4px;
					font-size: 10px;
					color: var(--color-primary);
				}
			}
		}
	}

	tbody {
		tr {
			border-bottom: 1px solid var(--color-border);

			&:hover {
				background-color: var(--color-background-hover);

				.id-docs-table__cell--frozen-left,
				.id-docs-table__cell--frozen-right {
					background-color: var(--color-background-hover);
				}
			}
		}

		td {
			padding: $cell-padding;
			font-size: 14px;
		}
	}

	&__cell--spacer {
		width: $spacer-width;
		min-width: $spacer-width;
		max-width: $spacer-width;
		padding: 6px;
		text-align: center;
	}

	&__cell--frozen-left,
	&__cell--frozen-right {
		position: sticky;
		z-index: $frozen-z-body;
		background-color: var(--color-main-background);
	}

	&__cell--frozen-left::after {
		@include frozen-separator('right');
	}

	&__cell--frozen-right {
		right: 0;

		&::before {
			@include frozen-separator('left');
		}
	}

	&__cell--frozen-spacer {
		left: 0;
	}

	&__cell--frozen-owner {
		left: $spacer-width;
	}
}

.rejection-reviewer {
	display: flex;
	align-items: center;
	gap: 8px;
}

.rejection-timestamp {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-top: 4px;
}
</style>
