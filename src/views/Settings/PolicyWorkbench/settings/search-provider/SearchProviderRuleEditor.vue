<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="search-provider-editor">
		<NcCheckboxRadioSwitch
			class="search-provider-editor__switch"
			type="switch"
			:model-value="normalizedValue === true"
			@update:modelValue="onChange">
			<div class="search-provider-editor__copy">
				<strong>{{ title }}</strong>
				<p>{{ description }}</p>
			</div>
		</NcCheckboxRadioSwitch>
	</div>
</template>

<script setup lang="ts">
import type { EffectivePolicyValue } from '../../../../../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'

defineOptions({
	name: 'SearchProviderRuleEditor',
})

const props = defineProps<{
	modelValue: EffectivePolicyValue
}>()

const emit = defineEmits<{
	'update:modelValue': [value: EffectivePolicyValue]
}>()

// TRANSLATORS Toggle title for the policy editor that shows LibreSign documents in the Nextcloud unified search, the search box in the top bar.
const title = t('libresign', 'Show LibreSign documents in search results')
// TRANSLATORS Toggle description. Unified Search is the Nextcloud search box in the top bar. The document list inside LibreSign is not affected.
const description = t('libresign', 'When disabled, Nextcloud Unified Search does not return LibreSign documents.')

const normalizedValue = computed<boolean | null>(() => {
	if (typeof props.modelValue === 'boolean') {
		return props.modelValue
	}

	if (props.modelValue === '1' || props.modelValue === 'true') {
		return true
	}

	if (props.modelValue === '0' || props.modelValue === 'false') {
		return false
	}

	return null
})

function onChange(enabled: boolean) {
	emit('update:modelValue', enabled)
}
</script>

<style scoped lang="scss">
.search-provider-editor {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;

	&__copy p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}

	:deep(.search-provider-editor__switch.checkbox-radio-switch) {
		width: 100%;
	}

	:deep(.search-provider-editor__switch .checkbox-radio-switch__content) {
		width: 100%;
		max-width: none;
	}

	:deep(.search-provider-editor__switch.checkbox-radio-switch--checked:focus-within .checkbox-radio-switch__content) {
		background-color: transparent;
	}
}
</style>
