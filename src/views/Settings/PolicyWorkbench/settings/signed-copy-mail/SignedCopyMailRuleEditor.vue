<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="signed-copy-mail-editor">
		<NcCheckboxRadioSwitch class="signed-copy-mail-editor__switch"
			type="switch"
			:model-value="value.enabled"
			@update:modelValue="onToggleEnabled">
			<div class="signed-copy-mail-editor__copy">
				<strong>{{ title }}</strong>
				<p>{{ description }}</p>
			</div>
		</NcCheckboxRadioSwitch>

		<NcTextField v-if="value.enabled"
			type="number"
			:model-value="String(value.link_validity_days)"
			:label="validityLabel"
			:helper-text="validityHelperText"
			@update:modelValue="onValidityChange" />
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import {
	normalizeLinkValidityDays,
	normalizeSignedCopyMailPolicyConfig,
	serializeSignedCopyMailPolicyConfig,
} from './model.ts'

defineOptions({
	name: 'SignedCopyMailRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
}>()

const emit = defineEmits<{
	'update:modelValue': [value: string]
}>()

// TRANSLATORS Toggle title for mailing the fully signed document after the last signature.
const title = t('libresign', 'Email a link to the signed document')
// TRANSLATORS Toggle description. The requester chooses, for each signer, whether that signer receives a link to the signed document by email.
const description = t('libresign', 'After the last signature, send a personal link to the signed document to the signers chosen by the requester. The document is not attached.')
// TRANSLATORS Label of the field with the number of days the emailed link stays valid.
const validityLabel = t('libresign', 'Link validity (days)')
// TRANSLATORS Helper text below the link validity field.
const validityHelperText = t('libresign', 'The link in the email stops working after this many days.')

const value = computed(() => normalizeSignedCopyMailPolicyConfig(props.modelValue))

function onToggleEnabled(enabled: boolean) {
	emit('update:modelValue', serializeSignedCopyMailPolicyConfig({ ...value.value, enabled }))
}

function onValidityChange(text: string | number) {
	emit('update:modelValue', serializeSignedCopyMailPolicyConfig({
		...value.value,
		link_validity_days: normalizeLinkValidityDays(text),
	}))
}
</script>

<style scoped lang="scss">
.signed-copy-mail-editor {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}

	:deep(.signed-copy-mail-editor__switch.checkbox-radio-switch) {
		width: 100%;
	}

	:deep(.signed-copy-mail-editor__switch .checkbox-radio-switch__content) {
		width: 100%;
		max-width: none;
	}

	:deep(.signed-copy-mail-editor__switch.checkbox-radio-switch--checked:focus-within .checkbox-radio-switch__content) {
		background-color: transparent;
	}
}
</style>
