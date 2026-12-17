<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="signature-flow-scalar-editor">
		<div class="signature-flow-scalar-editor__options">
			<NcCheckboxRadioSwitch
				v-for="flow in flows"
				:key="flow.value"
				class="signature-flow-scalar-editor__option"
				type="radio"
				:model-value="normalizedValue === flow.value"
				name="signature-flow-scalar-editor"
				@update:modelValue="onFlowChange(flow.value, $event)">
				<div class="signature-flow-scalar-editor__copy">
					<strong>{{ flow.label }}</strong>
					<p>{{ flow.description }}</p>
				</div>
			</NcCheckboxRadioSwitch>
		</div>
		<div class="signature-flow-scalar-editor__info" role="note" aria-live="polite">
			<strong>{{ usingInstanceDefaultLabel }}</strong>
			<p>{{ usingInstanceDefaultDescription }}</p>
		</div>
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import type { EffectivePolicyValue, SignatureFlowMode } from '../../../../../types/index.ts'

defineOptions({
	name: 'SignatureFlowScalarRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
	editorScope?: 'system' | 'group' | 'user'
	editorMode?: 'create' | 'edit' | null
}>()

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

// TRANSLATORS Informational label shown when no explicit signing-flow rule is configured and the instance default applies.
const usingInstanceDefaultLabel = t('libresign', 'Using instance default')
// TRANSLATORS Informational text explaining that accounts can still choose signing order when no explicit policy is configured.
const usingInstanceDefaultDescription = t('libresign', 'Accounts can choose the signing order unless an explicit rule is configured.')

const baseFlows: Array<{ value: SignatureFlowMode | 'none', label: string, description: string }> = [
	{
		value: 'parallel',
		// TRANSLATORS Option label for the signing flow where all signers may sign at the same time.
		label: t('libresign', 'Parallel'),
		// TRANSLATORS Option description explaining that all signers receive the document simultaneously and may sign in any order.
		description: t('libresign', 'All signers receive the document at the same time and can sign in any order.'),
	},
	{
		value: 'ordered_numeric',
		// TRANSLATORS Option label for the signing flow where signers proceed one after another in sequence.
		label: t('libresign', 'Sequential'),
		// TRANSLATORS Option description explaining that only the next signer in the configured sequence may proceed.
		description: t('libresign', 'Signers follow a defined order. Only the next signer can proceed.'),
	},
]

const flows = computed(() => baseFlows)

const normalizedValue = computed<SignatureFlowMode | 'none' | null>(() => {
	const value = props.modelValue
	if (value === 'parallel' || value === 'ordered_numeric' || value === 'none') {
		return value
	}

	return null
})

function onFlowChange(flow: SignatureFlowMode | 'none', selected?: unknown) {
	if (selected === false) {
		return
	}

	emit('update:modelValue', flow)
}
</script>

<style scoped lang="scss">
.signature-flow-scalar-editor {
	display: flex;
	flex-direction: column;
	gap: 1rem;

	&__options {
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
	}

	&__option {
		width: 100%;
	}

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__info {
		margin: 0;
		padding: 0.65rem 0.75rem;
		border-radius: 8px;
		background: var(--color-background-darker);

		p {
			margin: 0.35rem 0 0;
		}
}

	&__info,
	&__info p {
		font-size: 0.84rem;
		color: var(--color-text-maxcontrast);
	}

	:deep(.signature-flow-scalar-editor__option.checkbox-radio-switch) {
		width: 100%;
	}

	:deep(.signature-flow-scalar-editor__option .checkbox-radio-switch__content) {
		width: 100%;
		max-width: none;
	}

	:deep(.signature-flow-scalar-editor__option.checkbox-radio-switch--checked:focus-within .checkbox-radio-switch__content) {
		background-color: transparent;
	}
}
</style>
