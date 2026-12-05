<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<tr
		class="files-list__row"
		@contextmenu="onRightClick">
		<td
			class="files-list__row-name"
			@click="openDetailsIfAvailable">
			<FileEntryPreview :source="source" />
			<FileEntryName
				:basename="source.name"
				:extension="fileExtension" />
		</td>

		<!-- Checkbox -->
		<FileEntryCheckbox
			:is-loading="filesStore.loading"
			:source="source" />

		<!-- Status -->
		<td
			class="files-list__row-status"
			@click="openDetailsIfAvailable">
			<FileEntryStatus
				:status="source.status"
				:status-text="source.statusText"
				:signers="source.signers || []" />
		</td>

		<!-- Signers Count -->
		<td
			class="files-list__row-signers"
			@click="openDetailsIfAvailable">
			<FileEntrySigners
				:signers-count="source.signersCount || 0"
				:signers="source.signers || []" />
		</td>

		<!-- Mtime -->
		<td
			:style="mtimeOpacity"
			class="files-list__row-mtime"
			@click="openDetailsIfAvailable">
			<NcDateTime v-if="source.created_at" :timestamp="mtime" :ignore-seconds="true" />
		</td>

		<!-- Actions -->
		<FileEntryActions
			v-model:opened="openedMenu"
			:class="`files-list__row-actions-${source.id}`"
			:source="source"
			:loading="loading" />
	</tr>
</template>

<script setup lang="ts">
import NcDateTime from '@nextcloud/vue/components/NcDateTime'

import FileEntryActions from './FileEntryActions.vue'
import FileEntryCheckbox from './FileEntryCheckbox.vue'
import FileEntryName from './FileEntryName.vue'
import FileEntryPreview from './FileEntryPreview.vue'
import FileEntrySigners from './FileEntrySigners.vue'
import FileEntryStatus from './FileEntryStatus.vue'

import { useFileEntry } from '../../../composables/useFileEntry.js'
import type { FileEntrySource } from '../../../composables/useFileEntry.js'
import { useActionsMenuStore } from '../../../store/actionsmenu.js'
import { useFilesStore } from '../../../store/files.js'

defineOptions({
	name: 'FileEntryGrid',
})

const props = defineProps<{
	source: FileEntrySource
	loading: boolean
}>()

const actionsMenuStore = useActionsMenuStore()
const filesStore = useFilesStore()
const { mtime, openedMenu, mtimeOpacity, fileExtension, onRightClick, openDetailsIfAvailable } = useFileEntry(props, {
	actionsMenuStore,
	filesStore,
})

defineExpose({
	actionsMenuStore,
	filesStore,
	mtime,
	openedMenu,
	mtimeOpacity,
	fileExtension,
	onRightClick,
	openDetailsIfAvailable,
})
</script>
