<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section
		v-if="canConfigure"
		class="draw-ink-settings"
		data-cy="draw-ink-settings"
		:aria-label="title">
		<strong>{{ title }}</strong>
		<p>{{ description }}</p>
		<div class="draw-ink-settings__controls">
			<NcColorPicker :model-value="draft" advanced-fields @update:modelValue="selectColor">
				<button
					type="button"
					class="draw-ink-settings__swatch"
					:style="{ backgroundColor: draft }"
					:aria-label="chooseColorLabel"
					:disabled="saving || !policy" />
			</NcColorPicker>
			<code>{{ draft }}</code>
			<NcButton
				variant="primary"
				:disabled="saving || !policy || draft === savedColor"
				@click="saveColor(draft)">
				{{ saveLabel }}
			</NcButton>
			<NcButton
				:disabled="saving || !policy || (!hasExplicitRule && draft === savedColor)"
				@click="resetColor">
				{{ resetLabel }}
			</NcButton>
		</div>
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
	</section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import { DEFAULT_DRAW_INK_COLOR, resolveDrawInkColor } from '../../../../../helpers/drawInkColor'
import { usePoliciesStore } from '../../../../../store/policies'

defineOptions({ name: 'DrawInkColorSettings' })

const props = defineProps<{ canConfigure: boolean }>()

const policyKey = 'draw_ink_color'
const policiesStore = usePoliciesStore()
const policy = computed(() => policiesStore.getPolicy(policyKey))
const savedColor = computed(() => resolveDrawInkColor(policy.value?.effectiveValue) ?? DEFAULT_DRAW_INK_COLOR)
const hasExplicitRule = computed(() => policy.value?.sourceScope === 'global')
const draft = ref(savedColor.value)
const saving = ref(false)
const error = ref('')

// TRANSLATORS Title for the instance-wide initial ink color of the built-in signature drawing pad.
const title = t('libresign', 'Default ink color for drawn signatures')
// TRANSLATORS Description of the instance-wide ink color setting; this is not a restriction on the signer's choice.
const description = t('libresign', 'Applies to the drawing pad for the entire instance. Signers can still choose another color while drawing.')
// TRANSLATORS Accessible label for opening the default signature ink color picker.
const chooseColorLabel = t('libresign', 'Choose color')
// TRANSLATORS Button that saves the default signature drawing color independently of stamp rules.
const saveLabel = t('libresign', 'Save ink color')
// TRANSLATORS Button that restores the built-in black signature drawing color.
const resetLabel = t('libresign', 'Reset ink color')
// TRANSLATORS Error shown when the instance-wide signature drawing color could not be saved.
const saveError = t('libresign', 'Could not save the default ink color.')

watch(savedColor, (value, previous) => {
	if (draft.value === previous || saving.value) {
		draft.value = value
	}
})

function selectColor(value: string | undefined) {
	const normalized = resolveDrawInkColor(value)
	if (normalized !== null && !saving.value) {
		draft.value = normalized
		error.value = ''
	}
}

async function saveColor(value: string | null) {
	if (!props.canConfigure || !policy.value || saving.value) {
		return
	}

	saving.value = true
	error.value = ''
	try {
		const result = await policiesStore.saveSystemPolicy(policyKey, value, false)
		if (!result) {
			throw new Error('Missing saved policy')
		}
		draft.value = resolveDrawInkColor(result.effectiveValue) ?? DEFAULT_DRAW_INK_COLOR
	} catch {
		error.value = saveError
	} finally {
		saving.value = false
	}
}

function resetColor() {
	if (hasExplicitRule.value) {
		void saveColor(null)
	} else {
		draft.value = savedColor.value
		error.value = ''
	}
}
</script>

<style scoped lang="scss">
.draw-ink-settings {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;
	margin-block: 0.75rem;

	p {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__controls {
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 0.5rem;
	}

	&__swatch {
		width: 44px;
		height: 44px;
		border-radius: var(--border-radius-large);
		border: 2px solid var(--color-border);
		cursor: pointer;
	}
}
</style>
