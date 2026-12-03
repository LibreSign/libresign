<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="sign-pdf-sidebar">
		<header>
			<div class="document-status">
				<span class="document-status__label">{{ t('libresign', 'Status') }}</span>
				<span class="document-status__dot" aria-hidden="true" />
				<span class="document-status__text">{{ displayedStatusText }}</span>
			</div>
		</header>

		<main>
			<div v-if="!signStore.mounted && !shouldReviewBeforeSigning" class="sidebar-loading">
				<p>
					{{ t('libresign', 'Loading …') }}
				</p>
			</div>
			<div v-if="!signEnabled()">
				<template v-if="isWorkflowCanceled">
					<!-- TRANSLATORS Message shown in the signing sidebar when a signature rejection canceled the signing workflow. -->
					{{ t('libresign', 'This signing request has been canceled.') }}
				</template>
				<template v-else>
					{{ t('libresign', 'Document not available for signature.') }}
				</template>
			</div>
			<div v-else-if="shouldReviewBeforeSigning" class="sidebar-review-sign">
				<p>
					{{ t('libresign', 'Open the document to review it before signing.') }}
				</p>
				<NcButton
					:wide="true"
					:disabled="!canOpenSignDocument"
					variant="primary"
					@click="openSignDocument">
					{{ t('libresign', 'Review and sign document') }}
				</NcButton>
			</div>
			<Sign
				v-else-if="signStore.mounted"
				@signed="onSigned"
				@signing-started="onSigningStarted"
				@rejected="onRejected" />
		</main>
	</div>
</template>

<script setup lang="ts">
import { computed, getCurrentInstance, onMounted } from 'vue'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'

import NcButton from '@nextcloud/vue/components/NcButton'

import Sign from '../../views/SignPDF/_partials/Sign.vue'

import { FILE_STATUS } from '../../constants.js'
import { useFilesStore } from '../../store/files.js'
import { useSidebarStore } from '../../store/sidebar.js'
import { useSignStore } from '../../store/sign.js'
import { getSigningRouteUuid } from '../../utils/signRequestUuid.ts'

type SignRoutePayload = {
	signRequestUuid?: string | null
}

type RejectRoutePayload = {
	documentId?: number
	documentUuid?: string | null
	signRequestUuid?: string | null
	workflowCanceled?: boolean
}

type RouterLocation = {
	name: string
	params: {
		uuid: string
	}
	state?: {
		isAfterSigned?: boolean
		isAsync?: boolean
	}
}

type RouterLike = {
	push: (location: RouterLocation) => unknown
}

type RouteLike = {
	path?: string
}

defineOptions({
	name: 'SignTab',
})

const signStore = useSignStore()
const sidebarStore = useSidebarStore()
const filesStore = useFilesStore()
const currentDocument = computed(() => signStore.document ?? {
	status: null,
	statusText: '',
	signers: [],
})
const isWorkflowCanceled = computed(() => Number(currentDocument.value.status) === FILE_STATUS.CANCELED)
const shouldReviewBeforeSigning = computed(() => getRoute()?.path?.startsWith('/f/filelist/sign') === true)
const canOpenSignDocument = computed(() => Boolean(getSignRequestUuid()))
const displayedStatusText = computed(() => {
	if (getRoute()?.path?.startsWith('/f/id-docs/approve/')
		&& (currentDocument.value.status === FILE_STATUS.ABLE_TO_SIGN
			|| currentDocument.value.status === FILE_STATUS.PARTIAL_SIGNED)) {
		// TRANSLATORS A document awaiting review by an authorized approver, rather than a normal signer.
		return t('libresign', 'waiting for approval')
	}
	return currentDocument.value.statusText
})

const instance = getCurrentInstance()

function getRouter() {
	const router = instance?.appContext.config.globalProperties.$router
		|| instance?.proxy?.$router

	if (typeof router === 'object' && router !== null && typeof router.push === 'function') {
		return router as RouterLike
	}

	return undefined
}

function getRoute() {
	const route = instance?.appContext.config.globalProperties.$route
		|| instance?.proxy?.$route

	if (typeof route === 'object' && route !== null) {
		return route as RouteLike
	}

	return undefined
}

function signEnabled() {
	return FILE_STATUS.ABLE_TO_SIGN === currentDocument.value.status
		|| FILE_STATUS.PARTIAL_SIGNED === currentDocument.value.status
}

function getSignRequestUuid() {
	const fromState = loadState<string | null>('libresign', 'sign_request_uuid', null)
	return getSigningRouteUuid(
		currentDocument.value,
		typeof fromState === 'string' && fromState.length > 0 ? fromState : null,
	)
}

function getValidationRouteName() {
	const path = getRoute()?.path || ''
	return path.startsWith('/p/') ? 'ValidationFileExternal' : 'ValidationFile'
}

function getSignRouteName() {
	const path = getRoute()?.path || ''
	return path.startsWith('/p/') ? 'SignPDFExternal' : 'SignPDF'
}

function openSignDocument() {
	const signRequestUuid = getSignRequestUuid()
	if (!signRequestUuid) {
		return
	}

	sidebarStore.hideSidebar()
	getRouter()?.push({
		name: getSignRouteName(),
		params: { uuid: signRequestUuid },
	})
}

function onSigned(data: SignRoutePayload): void {
	if (typeof data?.signRequestUuid !== 'string' || data.signRequestUuid.length === 0) {
		return
	}

	getRouter()?.push({
		name: getValidationRouteName(),
		params: { uuid: data.signRequestUuid },
		state: { isAfterSigned: true },
	})
}

function onSigningStarted(payload: SignRoutePayload): void {
	if (typeof payload?.signRequestUuid !== 'string' || payload.signRequestUuid.length === 0) {
		return
	}

	getRouter()?.push({
		name: getValidationRouteName(),
		params: { uuid: payload.signRequestUuid },
		state: { isAfterSigned: false, isAsync: true },
	})
}

async function onRejected(payload: RejectRoutePayload): Promise<void> {
	const path = getRoute()?.path || ''
	const expectedDocumentId = typeof payload?.documentId === 'number'
		? payload.documentId
		: ('id' in currentDocument.value ? currentDocument.value.id : undefined)
	const expectedDocumentUuid = payload?.documentUuid !== undefined
		? payload.documentUuid
		: ('uuid' in currentDocument.value ? currentDocument.value.uuid : undefined)
	const isSameCurrentDocument = () => {
		const doc = signStore.document
		if (!doc) {
			return false
		}
		if (typeof expectedDocumentId === 'number' && doc.id !== expectedDocumentId) {
			return false
		}
		if (expectedDocumentUuid && doc.uuid !== expectedDocumentUuid) {
			return false
		}
		return true
	}

	if (!path.startsWith('/p/') && typeof expectedDocumentId === 'number' && typeof filesStore.fetchFileDetail === 'function') {
		try {
			const refreshed = await filesStore.fetchFileDetail({ fileId: expectedDocumentId, force: true })
			if (refreshed && isSameCurrentDocument()) {
				signStore.document = refreshed as typeof signStore.document
			}
		} catch {
			// Keep the local state already updated from the rejection response.
		}
	}

	if (payload?.workflowCanceled && isSameCurrentDocument()) {
		sidebarStore.hideSidebar()
	}
}

onMounted(() => {
	if (currentDocument.value.status === FILE_STATUS.SIGNING_IN_PROGRESS) {
		const signRequestUuid = getSignRequestUuid()
		if (signRequestUuid) {
			onSigningStarted({ signRequestUuid })
		}
	}
})

defineExpose({
	signStore,
	sidebarStore,
	signEnabled,
	getSignRequestUuid,
	shouldReviewBeforeSigning,
	canOpenSignDocument,
	openSignDocument,
	onSigned,
	onSigningStarted,
	onRejected,
	isWorkflowCanceled,
})
</script>

<style lang="scss" scoped>
header {
	display: flex;
	justify-content: center;
	align-items: center;
	width: 100%;

	.document-status {
		display: flex;
		align-items: center;
		gap: 6px;
		color: var(--color-text-maxcontrast);
		font-size: 0.85em;

		&__label {
			text-transform: uppercase;
			letter-spacing: 0.05em;
			margin-inline-end: -0.05em; /* compensate trailing letter-spacing in both LTR and RTL */
			font-weight: 600;
		}

		&__dot {
			display: inline-block;
			width: 8px;
			height: 8px;
			border-radius: 50%;
			background-color: var(--color-primary-element);
			flex-shrink: 0;
		}

		&__text {
			color: var(--color-main-text);
			font-weight: 500;
		}
	}
}
@media (min-width: 513px) {
	header {
		margin-top: 1em;
		margin-bottom: 3em;
	}
}
main {
	flex-direction: column;
	align-items: center;
	width: 100%;
	.sidebar-review-sign,
	.sidebar-loading {
		text-align: center;
	}

	.sidebar-review-sign {
		display: flex;
		flex-direction: column;
		gap: 12px;
		width: 100%;
	}
}
</style>
