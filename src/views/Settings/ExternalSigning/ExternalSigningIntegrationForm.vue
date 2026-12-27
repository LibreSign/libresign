<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="external-signing-form" :aria-busy="saving" @submit.prevent="submit">
		<p v-if="!driver.available" role="status">
			{{ t('libresign', 'This signing service is not available right now. You can save its settings, but cannot enable it yet.') }}
		</p>
		<NcTextField
			id="external-signing-instance-name"
			v-model="draft.name"
			:label="t('libresign', 'Name shown to signers')"
			:disabled="saving"
			:aria-invalid="Boolean(errors.name)"
			autocomplete="off" />
		<p v-if="errors.name" role="alert">
			{{ t('libresign', 'This field is required.') }}
		</p>
		<div v-for="field in driver.fields" :key="field.key" class="external-signing-form__field">
			<p v-if="field.secret && existing?.configuredSecretFields.includes(field.key)">
				{{ t('libresign', 'Access information is already saved. Leave this field blank to keep it, or enter a replacement.') }}
			</p>
			<NcTextField
				:id="`external-signing-field-${field.key}`"
				:label="field.label"
				:model-value="field.secret ? draft.secretReplacements[field.key] ?? '' : draft.configuration[field.key] ?? ''"
				:type="field.secret ? 'password' : field.type"
				:required="field.required && !(field.secret && existing?.configuredSecretFields.includes(field.key))"
				:disabled="saving || Boolean(secretClears[field.key])"
				:aria-invalid="Boolean(errors[field.key])"
				:autocomplete="field.secret ? 'new-password' : 'off'"
				@update:modelValue="onFieldInput(field, $event)" />
			<div
				v-if="field.secret && existing?.configuredSecretFields.includes(field.key) && !field.required"
				class="external-signing-form__secret-clear">
				<input
					:id="`external-signing-clear-${field.key}`"
					type="checkbox"
					:checked="Boolean(secretClears[field.key])"
					:disabled="saving"
					@change="onSecretClear(field.key, $event)">
				<label :for="`external-signing-clear-${field.key}`">
					{{ t('libresign', 'Remove saved access information') }}
				</label>
			</div>
			<p v-if="errors[field.key]" role="alert">
				{{ getFieldErrorMessage(field.key) }}
			</p>
		</div>
		<p v-if="saveError" role="alert">
			{{ saveError }}
		</p>
		<div class="external-signing-form__actions">
			<NcButton type="submit" variant="primary" :disabled="saving || outcomeUnknown || locked">
				{{ getSaveButtonLabel() }}
			</NcButton>
			<NcButton variant="secondary" :disabled="saving || locked" @click="$emit('cancel')">
				{{ t('libresign', 'Cancel') }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { ExternalSigningDraft, ExternalSigningDriver, ExternalSigningField, ExternalSigningInstance } from '../../../services/externalSigningAdmin.ts'

import { t } from '@nextcloud/l10n'
import { reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { pendingSecretChanges, validateExternalSigningDraft } from '../../../services/externalSigningAdmin.ts'
import { ExternalSigningAdminError, isExternalSigningMutationOutcomeUnknown } from '../../../services/externalSigningAdminOcs.ts'
import { administrationErrorMessage } from './administrationErrorMessage.ts'

const props = defineProps<{ driver: ExternalSigningDriver, existing?: ExternalSigningInstance, save: (draft: ExternalSigningDraft) => Promise<ExternalSigningInstance>, locked?: boolean }>()
const emit = defineEmits<{ saved: [instance: ExternalSigningInstance], cancel: [], uncertain: [], conflict: [], unavailable: [] }>()
const draft = reactive<ExternalSigningDraft>({
	id: props.existing?.id,
	driverId: props.driver.id,
	name: props.existing?.name ?? '',
	configuration: { ...props.existing?.configuration },
	secretReplacements: {},
	revision: props.existing?.revision,
})
const errors = ref<Record<string, string>>({})
const secretClears = reactive<Record<string, boolean>>({})
const saveError = ref('')
const saving = ref(false)
const outcomeUnknown = ref(false)

function getFieldErrorMessage(key: string): string {
	if (errors.value[key] === 'required') {
		// TRANSLATORS Validation message for a required external signing field.
		return t('libresign', 'This field is required.')
	}
	if (errors.value[key] === 'blank') {
		// TRANSLATORS Validation message when an external signing secret was typed with spaces only.
		return t('libresign', 'This value cannot contain only spaces.')
	}
	if (props.driver.fields.find((field) => field.key === key)?.secret) {
		// TRANSLATORS Validation message for an external signing secret longer than the permitted limit.
		return t('libresign', 'The secret exceeds the allowed length.')
	}
	// TRANSLATORS Validation message for an invalid external signing service URL.
	return t('libresign', 'Enter a valid service URL.')
}

function getSaveButtonLabel(): string {
	if (saving.value) {
		// TRANSLATORS Save button label while the integration is being saved.
		return t('libresign', 'Saving…')
	}
	// TRANSLATORS Save button label for an external signing integration.
	return t('libresign', 'Save')
}

function onFieldInput(field: ExternalSigningField, input: string | number) {
	const value = String(input)
	if (field.secret) {
		draft.secretReplacements[field.key] = value
		secretClears[field.key] = false
	} else {
		draft.configuration[field.key] = value
	}
	delete errors.value[field.key]
}

function onSecretClear(key: string, event: Event) {
	const shouldClear = (event.target as HTMLInputElement).checked
	secretClears[key] = shouldClear
	draft.secretReplacements[key] = shouldClear ? null : ''
}

async function submit() {
	if (saving.value || outcomeUnknown.value || props.locked) {
		return
	}
	errors.value = validateExternalSigningDraft(props.driver, draft, props.existing)
	if (Object.keys(errors.value).length) {
		return
	}
	saving.value = true
	saveError.value = ''
	try {
		const saved = await props.save({ ...draft, secretReplacements: pendingSecretChanges(draft) })
		emit('saved', saved)
	} catch (error) {
		if (error instanceof ExternalSigningAdminError && error.status === 409) {
			emit('conflict')
		} else if (error instanceof ExternalSigningAdminError && error.status === 404) {
			emit('unavailable')
		} else if (isExternalSigningMutationOutcomeUnknown(error)) {
			outcomeUnknown.value = true
			// TRANSLATORS The result of an external signing service save is unknown; check the service list before trying again.
			saveError.value = t('libresign', 'Could not save the signing service with a confirmed result. Check the service list before trying again.')
			emit('uncertain')
		} else if (error instanceof ExternalSigningAdminError && [401, 403].includes(error.status ?? 0)) {
			saveError.value = administrationErrorMessage(error)
		} else {
			// TRANSLATORS Recoverable error when saving an external signing integration failed.
			saveError.value = t('libresign', 'Could not save the signing service. Check the information and try again.')
		}
	} finally {
		saving.value = false
	}
}
</script>

<style scoped lang="scss">
.external-signing-form { box-sizing: border-box; display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; width: 100%; min-width: 0; padding: 16px; }

.external-signing-form__field { display: grid; gap: 6px; }

.external-signing-form__actions { display: flex; gap: 8px; flex-wrap: wrap; }

.external-signing-form__secret-clear { display: flex; align-items: center; gap: 8px; }

.external-signing-form__secret-clear input { width: auto; }
</style>
