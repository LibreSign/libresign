<!--
  - SPDX-FileCopyrightText: 2026 LibreSign contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- TRANSLATORS Title of the CSV participant import dialog. -->
	<NcDialog
		:no-close="busy"
		size="large"
		:name="t('libresign', 'Import participants from CSV')"
		@closing="close">
		<p>
			<!-- TRANSLATORS Supported CSV columns and the fact that preview does not send invitations. -->
			{{ t('libresign', 'Choose a UTF-8 CSV with email and optional name and role columns. Preview does not change participants or send invitations.') }}
		</p>
		<label for="csv-participant-file">
			<!-- TRANSLATORS Label for the participant CSV file upload. -->
			{{ t('libresign', 'CSV file (maximum 1 MiB)') }}
		</label>
		<input
			id="csv-participant-file"
			type="file"
			accept=".csv,text/csv"
			:disabled="busy || imported || !enabled"
			@change="preview">
		<NcNoteCard v-if="error" type="error" role="alert">
			{{ error }}
		</NcNoteCard>
		<p v-if="busy" role="status">
			<!-- TRANSLATORS Status while CSV preview or import is running. -->
			{{ t('libresign', 'Processing CSV …') }}
		</p>
		<NcNoteCard v-if="!enabled" type="warning">
			<!-- TRANSLATORS Explain why CSV confirmation is unavailable after the draft or permission changes. -->
			{{ t('libresign', 'Save pending changes and reopen CSV import on an editable draft document.') }}
		</NcNoteCard>
		<label v-if="rows.length" class="csv-selection">
			<input
				type="checkbox"
				:checked="validRecords.length > 0 && selected.length === validRecords.length"
				:indeterminate="selected.length > 0 && selected.length < validRecords.length"
				:disabled="busy || imported || !enabled || !validRecords.length"
				@change="toggleAll">
			<!-- TRANSLATORS Select all CSV participants that passed preview validation. -->
			{{ t('libresign', 'Select all valid participants') }}
			<span role="status">
				<!-- TRANSLATORS Number of CSV participants selected for import. -->
				{{ t('libresign', '{count} selected', { count: selected.length }) }}
			</span>
		</label>
		<!-- TRANSLATORS Accessible label for the CSV preview table scroll area. -->
		<div
			v-if="rows.length"
			class="csv-preview-table"
			tabindex="0"
			:aria-label="t('libresign', 'CSV preview')">
			<table>
				<thead>
					<tr>
						<!-- TRANSLATORS CSV preview table column for selecting a valid record. -->
						<th>{{ t('libresign', 'Select') }}</th>
						<!-- TRANSLATORS CSV preview table column containing the data record number. -->
						<th>{{ t('libresign', 'Record') }}</th>
						<!-- TRANSLATORS CSV preview table column containing an email address. -->
						<th>{{ t('libresign', 'Email') }}</th>
						<!-- TRANSLATORS CSV preview table column containing the participant name. -->
						<th>{{ t('libresign', 'Name') }}</th>
						<!-- TRANSLATORS CSV preview table column containing signer or observer role. -->
						<th>{{ t('libresign', 'Role') }}</th>
						<!-- TRANSLATORS CSV preview table column containing validation errors. -->
						<th>{{ t('libresign', 'Errors') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.record">
						<td>
							<label>
								<input
									v-model="selected"
									type="checkbox"
									:value="row.record"
									:disabled="busy || imported || !enabled || row.errors.length > 0">
								<span class="hidden-visually">{{ row.signer.identifyMethods[0]?.value }}</span>
							</label>
						</td>
						<td>{{ row.record }}</td>
						<td>{{ row.signer.identifyMethods[0]?.value }}</td>
						<td>{{ row.signer.displayName }}</td>
						<td>{{ row.signer.participantRole }}</td>
						<td>{{ row.errors.join('; ') }}</td>
					</tr>
				</tbody>
			</table>
		</div>
		<template #actions>
			<NcButton :disabled="busy" @click="close">
				<!-- TRANSLATORS Close CSV preview without importing participants. -->
				{{ t('libresign', 'Cancel') }}
			</NcButton>
			<NcButton :disabled="busy || imported || !enabled || selected.length === 0" variant="primary" @click="confirmImport">
				<!-- TRANSLATORS Explicitly import the selected valid CSV records into the draft. -->
				{{ t('libresign', 'Import selected') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { operations } from '../../types/openapi/openapi.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { useFilesStore } from '../../store/files.js'

type PreviewResponse = operations['request_signature-preview-csv-participants']['responses'][200]['content']['application/json']
type ImportBody = operations['request_signature-import-csv-participants']['requestBody']['content']['application/json']
type ErrorResponse = operations['request_signature-preview-csv-participants']['responses'][422]['content']['application/json']
defineOptions({ name: 'CsvParticipantImportDialog' })
const props = defineProps<{ uuid: string, enabled: boolean }>()
const emit = defineEmits<{ close: [], imported: [] }>()
const filesStore = useFilesStore()
const rows = ref<PreviewResponse['ocs']['data']['rows']>([])
const validRecords = computed(() => rows.value.filter((row) => !row.errors.length).map((row) => row.record))
const selected = ref<number[]>([])
const csv = ref('')
const busy = ref(false)
const imported = ref(false)
const error = ref('')
function toggleAll(event: Event): void {
	selected.value = (event.target as HTMLInputElement).checked ? [...validRecords.value] : []
}
function close(): void {
	if (!busy.value) {
		emit('close')
	}
}
function errorMessage(cause: unknown): string {
	const response = cause as { response?: { data?: ErrorResponse } }
	// TRANSLATORS Fallback error for failed CSV decoding, preview or import.
	return response?.response?.data?.ocs?.data?.message || (cause instanceof Error ? cause.message : t('libresign', 'Unable to process CSV. Refresh the draft and try again.'))
}
async function preview(event: Event): Promise<void> {
	if (busy.value || imported.value || !props.enabled) {
		return
	}
	const input = event.target as HTMLInputElement
	const file = input.files?.[0]
	rows.value = []
	selected.value = []
	csv.value = ''
	error.value = ''
	if (!file) {
		return
	}
	busy.value = true
	const uuid = props.uuid
	try {
		if (file.size > 1048576) {
			// TRANSLATORS Reject CSV files larger than the server import limit.
			throw new Error(t('libresign', 'CSV must be at most 1 MiB.'))
		}
		let text: string
		try {
			text = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer())
		} catch {
			// TRANSLATORS Explain the encoding required for participant CSV files.
			throw new Error(t('libresign', 'CSV must use UTF-8 encoding.'))
		}
		const response = await axios.post<PreviewResponse>(generateOcsUrl(`/apps/libresign/api/v1/request-signature/${encodeURIComponent(uuid)}/csv/preview`), { csv: text })
		if (uuid !== props.uuid) {
			return
		}
		csv.value = text
		rows.value = response.data.ocs.data.rows
	} catch (cause: unknown) {
		// Re-selecting the same file must trigger another change event.
		input.value = ''
		error.value = errorMessage(cause)
	} finally {
		busy.value = false
	}
}
async function confirmImport(): Promise<void> {
	if (busy.value || imported.value || !props.enabled || selected.value.length === 0) {
		return
	}
	busy.value = true
	error.value = ''
	try {
		const valid = new Set(validRecords.value)
		const payload: ImportBody = { csv: csv.value, records: selected.value.filter((record) => valid.has(record)) }
		if (payload.records.length === 0) {
			return
		}
		await filesStore.importCsvParticipants(props.uuid, payload)
		imported.value = true
		emit('imported')
	} catch (cause: unknown) {
		error.value = errorMessage(cause)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.csv-selection {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
}

.csv-selection span {
	margin-inline-start: auto;
}

.csv-preview-table {
	max-width: 100%;
	overflow-x: auto;
}

.csv-preview-table table {
	width: 100%;
	min-width: 40rem;
	table-layout: fixed;
	border-collapse: collapse;
}

.csv-preview-table th,
.csv-preview-table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	text-align: start;
	vertical-align: top;
	white-space: normal;
	overflow-wrap: anywhere;
}
</style>
