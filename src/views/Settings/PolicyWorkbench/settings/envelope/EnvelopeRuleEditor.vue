<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="envelope-editor">
		<NcCheckboxRadioSwitch
			type="switch"
			:model-value="normalizedValue"
			@update:modelValue="onChange">
			<div class="envelope-editor__copy">
				<span>{{ envelopeTitle }}</span>
				<p>{{ envelopeDescription }}</p>
			</div>
		</NcCheckboxRadioSwitch>
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import type { EffectivePolicyValue } from '../../../../../types/index.ts'

defineOptions({
	name: 'EnvelopeRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
}>()

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

// TRANSLATORS Toggle label for enabling signing envelopes, which let users bundle multiple files in one signing workflow.
const envelopeTitle = t('libresign', 'Signing envelopes')
// TRANSLATORS Toggle description explaining that multiple files can be grouped together into a signing envelope.
const envelopeDescription = t('libresign', 'Allow accounts to group multiple files into envelopes for signing.')

const normalizedValue = computed<boolean>(() => {
	if (typeof props.modelValue === 'boolean') {
		return props.modelValue
	}

	if (props.modelValue === '1' || props.modelValue === 'true') {
		return true
	}

	if (props.modelValue === '0' || props.modelValue === 'false') {
		return false
	}

	return false
})

function onChange(enabled: boolean) {
	emit('update:modelValue', enabled)
}
</script>

<style scoped lang="scss">
.envelope-editor {
	display: flex;
	flex-direction: column;
	gap: 0.75rem;

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}
}
</style>
