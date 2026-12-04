<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="worker-type-rule-editor">
		<NcCheckboxRadioSwitch
			type="radio"
			name="worker-type-rule-editor"
			:model-value="normalizedValue === 'local'"
			@update:modelValue="onWorkerTypeChange('local', $event)">
			<div class="worker-type-rule-editor__copy">
				<!-- TRANSLATORS Option label for using Nextcloud's local background worker service to process signing jobs. -->
				<strong>{{ t('libresign', 'Local worker') }}</strong>
				<!-- TRANSLATORS Option description meaning Nextcloud itself runs the background workers that process signing jobs. -->
				<p>{{ t('libresign', 'Nextcloud manages and executes background workers locally.') }}</p>
			</div>
		</NcCheckboxRadioSwitch>

		<NcCheckboxRadioSwitch
			type="radio"
			name="worker-type-rule-editor"
			:model-value="normalizedValue === 'external'"
			@update:modelValue="onWorkerTypeChange('external', $event)">
			<div class="worker-type-rule-editor__copy">
				<!-- TRANSLATORS Option label for using an external background worker service instead of Nextcloud's local workers. -->
				<strong>{{ t('libresign', 'External worker') }}</strong>
				<!-- TRANSLATORS Option description meaning a separate external service processes signing jobs. -->
				<p>{{ t('libresign', 'An external service processes signing jobs.') }}</p>
			</div>
		</NcCheckboxRadioSwitch>
	</div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'

import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import type { EffectivePolicyValue } from '../../../../../types/index.ts'
import type { WorkerTypeValue } from './model.ts'
import { resolveWorkerType } from './model.ts'

defineOptions({
	name: 'WorkerTypeRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
}>()

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

const normalizedValue = computed<WorkerTypeValue>(() => resolveWorkerType(props.modelValue))

function onWorkerTypeChange(workerType: WorkerTypeValue, selected?: unknown) {
	if (selected === false) {
		return
	}

	emit('update:modelValue', workerType)
}
</script>

<style scoped lang="scss">
.worker-type-rule-editor {
	display: flex;
	flex-direction: column;
	gap: 0.75rem;

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}
}
</style>
