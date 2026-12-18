<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="external-signer-integration-editor">
		<NcCheckboxRadioSwitch
			v-for="option in options"
			:key="String(option.value)"
			class="external-signer-integration-editor__option"
			type="radio"
			:model-value="normalizedValue === option.value"
			name="external-signer-integration-editor"
			@update:modelValue="onChange(option.value, $event)">
			<div class="external-signer-integration-editor__copy">
				<strong>{{ option.label }}</strong>
				<p>{{ option.description }}</p>
			</div>
		</NcCheckboxRadioSwitch>
		<NcNoteCard
			type="warning"
			:show-alert="true">
			{{ securityImplicationsNote }}
		</NcNoteCard>
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import { resolveExternalSignerIntegration } from './model.ts'

defineOptions({
	name: 'ExternalSignerIntegrationRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
}>()

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

const options = [
	{
		value: true,
		// TRANSLATORS Option label in the policy editor that allows authorized accounts to obtain external signer invitations.
		label: t('libresign', 'Allow external signer integration'),
		// TRANSLATORS Option description explaining that authorized accounts may obtain signing invitations for eligible external signers in their own signature requests.
		description: t('libresign', 'Authorized accounts may obtain signing invitations for eligible external signers in their own signature requests.'),
	},
	{
		value: false,
		// TRANSLATORS Option label in the policy editor that denies external signer integration access.
		label: t('libresign', 'Deny external signer integration'),
		// TRANSLATORS Option description explaining that accounts cannot obtain signing invitations for external signers.
		description: t('libresign', 'Prevent accounts from obtaining signing invitations for external signers.'),
	},
]

// TRANSLATORS Security notice shown in the external signer integration policy editor warning that previously disclosed signing invitations remain valid after revocation.
const securityImplicationsNote = t('libresign', 'Authorized accounts may obtain signing invitations for eligible external signers in their own signature requests. Revoking authorization does not invalidate previously disclosed signing invitations.')

const normalizedValue = computed<boolean | null>(() => resolveExternalSignerIntegration(props.modelValue))

function onChange(value: boolean, selected?: unknown) {
	if (selected === false) {
		return
	}

	emit('update:modelValue', value)
}
</script>

<style scoped lang="scss">
.external-signer-integration-editor {
	display: flex;
	flex-direction: column;
	gap: 0.75rem;

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}

	:deep(.external-signer-integration-editor__option.checkbox-radio-switch) {
		width: 100%;
	}

	:deep(.external-signer-integration-editor__option .checkbox-radio-switch__content) {
		width: 100%;
		max-width: none;
	}

	:deep(.external-signer-integration-editor__option.checkbox-radio-switch--checked:focus-within .checkbox-radio-switch__content) {
		background-color: transparent;
	}
}
</style>
