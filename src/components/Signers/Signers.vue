<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<draggable
		v-if="isOrderedNumeric && canReorder"
		v-model="sortableSigners"
		item-key="localKey"
		tag="ul"
		handle=".list-item"
		class="signers-list"
		chosenClass="signer-dragging"
		dragClass="signer-drag-ghost"
		@end="onDragEnd">
		<template #item="{ element: signer }">
			<Signer
				:signer="signer"
				:event="event"
				:draggable="!signer.signed">
				<template #actions="{closeActions}">
					<slot name="actions" :signer="signer" :closeActions="closeActions" />
				</template>
			</Signer>
		</template>
	</draggable>
	<template v-else>
		<div v-if="showProgress" class="signer-progress">
			<span role="status">
				<!-- TRANSLATORS Completed signatures out of all signers on this document, excluding observers. -->
				{{ t('libresign', '{signed} of {total} signed', { signed: signedCount, total: signers?.length ?? 0 }) }}
			</span>
			<NcCheckboxRadioSwitch v-model="hideSigned">
				<!-- TRANSLATORS Filter the sidebar list without changing the signature request. -->
				{{ t('libresign', 'Hide people who have signed') }}
			</NcCheckboxRadioSwitch>
		</div>
		<ul>
			<Signer
				v-for="signer in visibleSigners"
				:key="signer.localKey"
				:signer="signer"
				:event="event">
				<template #actions="{closeActions}">
					<slot name="actions" :signer="signer" :closeActions="closeActions" />
				</template>
			</Signer>
		</ul>
	</template>
</template>

<script setup lang="ts">
import type { ParticipantRole } from '../../utils/participantRole.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import draggable from 'vuedraggable'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import Signer from './Signer.vue'
import { FILE_STATUS } from '../../constants.js'
import logger from '../../logger.js'
import { useFilesStore } from '../../store/files.js'
import { useUserConfigStore } from '../../store/userconfig.js'
import {
	filterParticipantsByRole,
	isObserverParticipant,
	isSigningParticipant,
	PARTICIPANT_ROLE,
} from '../../utils/participantRole.ts'

defineOptions({
	name: 'Signers',
})

const props = withDefaults(defineProps<{
	event?: string
	roleFilter?: ParticipantRole | null
}>(), {
	event: '',
	roleFilter: null,
})
const emit = defineEmits<{
	(e: 'signing-order-changed'): void
}>()
type FilesStoreContract = ReturnType<typeof useFilesStore>
type SelectedFile = ReturnType<FilesStoreContract['getFile']>
type SignerListItem = NonNullable<NonNullable<SelectedFile['signers']>[number]>

const filesStore = useFilesStore()
const userConfigStore = useUserConfigStore()

const signers = computed<SignerListItem[] | undefined>(() => {
	const file = filesStore.getFile()
	const allSigners = file?.signers ?? undefined
	if (!allSigners || !props.roleFilter) {
		return allSigners
	}

	return filterParticipantsByRole(allSigners, props.roleFilter)
})

const hideSigned = computed({
	get: () => Boolean(userConfigStore.signers_hide_signed),
	set: (value: boolean) => {
		void saveHideSigned(value)
	},
})
const unsignedSigners = computed(() => signers.value?.filter(({ signed }) => {
	return Array.isArray(signed) ? signed.length === 0 : !signed
}) ?? [])
const signedCount = computed(() => (signers.value?.length ?? 0) - unsignedSigners.value.length)
const showProgress = computed(() => {
	const file = filesStore.getFile()
	return props.roleFilter === PARTICIPANT_ROLE.SIGNER
		&& file?.nodeType === 'file'
		&& file.detailsLoaded
		&& file.status === FILE_STATUS.PARTIAL_SIGNED
		&& signedCount.value > 0
		&& unsignedSigners.value.length > 0
})

async function saveHideSigned(value: boolean): Promise<void> {
	const previous = Boolean(userConfigStore.signers_hide_signed)
	try {
		await userConfigStore.update('signers_hide_signed', value)
	} catch (error: unknown) {
		userConfigStore.onUpdate('signers_hide_signed', previous)
		logger.error('Failed to update signers_hide_signed preference', { error })
		// TRANSLATORS Error when saving a personal preference fails; asks the user to retry.
		showError(t('libresign', 'Could not save your preference. Try again.'))
	}
}

const visibleSigners = computed(() => showProgress.value && hideSigned.value ? unsignedSigners.value : signers.value)

function mergeReorderedParticipants(reordered: SignerListItem[]) {
	const file = filesStore.getFile()
	if (!file?.signers) {
		return
	}

	if (props.roleFilter === PARTICIPANT_ROLE.SIGNER) {
		const observers = file.signers.filter(isObserverParticipant)
		file.signers = [...reordered, ...observers]
		return
	}

	if (props.roleFilter === PARTICIPANT_ROLE.OBSERVER) {
		const signingParticipants = file.signers.filter(isSigningParticipant)
		file.signers = [...signingParticipants, ...reordered]
		return
	}

	file.signers = reordered
}

const sortableSigners = computed<SignerListItem[] | undefined>({
	get() {
		return signers.value
	},
	set(value) {
		if (!value) {
			return
		}

		mergeReorderedParticipants(value)
	},
})

const isOrderedNumeric = computed(() => {
	return filesStore.getFile()?.signatureFlow === 'ordered_numeric'
})

const canReorder = computed(() => {
	if (props.roleFilter === PARTICIPANT_ROLE.OBSERVER) {
		return false
	}

	return filesStore.canSave() && (signers.value?.length || 0) > 1
})

function onDragEnd(evt: { oldIndex: number, newIndex: number }) {
	const { oldIndex, newIndex } = evt
	if (oldIndex === newIndex) {
		return
	}

	const file = filesStore.getFile()
	let order = 1
	file?.signers?.forEach((signer) => {
		if (isObserverParticipant(signer)) {
			delete signer.signingOrder
			return
		}
		if (isSigningParticipant(signer)) {
			signer.signingOrder = order++
		}
	})

	emit('signing-order-changed')
}

defineExpose({
	signers,
	sortableSigners,
	isOrderedNumeric,
	canReorder,
	onDragEnd,
})
</script>

<style lang="scss" scoped>
.signer-progress {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 4px 12px;
}

.signers-list {
	list-style: none;
	padding: 0;
}

:deep(.signer-dragging) {
	opacity: 0.5;
	background: var(--color-background-hover);
	border-radius: var(--border-radius-large);
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
}

:deep(.signer-drag-ghost) {
	opacity: 0.8;
	background: var(--color-primary-element-light);
	border: 2px dashed var(--color-primary-element);
	border-radius: var(--border-radius-large);
}

</style>
