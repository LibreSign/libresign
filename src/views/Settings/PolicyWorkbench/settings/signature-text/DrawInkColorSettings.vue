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
		<div v-if="confirmed" class="draw-ink-settings__controls">
			<NcColorPicker :model-value="draft" advanced-fields @update:modelValue="selectColor">
				<button
					type="button"
					class="draw-ink-settings__swatch"
					:style="{ backgroundColor: draft }"
					:aria-label="chooseColorLabel"
					:disabled="busy" />
			</NcColorPicker>
			<code>{{ draft }}</code>
			<NcButton
				variant="primary"
				:disabled="busy || draft === confirmed.color"
				@click="saveColor(draft)">
				{{ saveLabel }}
			</NcButton>
			<NcButton
				:disabled="busy || (!confirmed.explicit && draft === confirmed.color)"
				@click="resetColor">
				{{ resetLabel }}
			</NcButton>
		</div>
		<NcButton v-else-if="!busy" @click="loadColor">
			{{ retryLabel }}
		</NcButton>
		<p v-else>
			{{ loadingLabel }}
		</p>
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
	</section>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import { DEFAULT_DRAW_INK_COLOR, resolveDrawInkColor } from '../../../../../helpers/drawInkColor.ts'
import { usePoliciesStore } from '../../../../../store/policies.ts'

defineOptions({ name: 'DrawInkColorSettings' })

const props = defineProps<{ canConfigure: boolean }>()

const policyKey = 'draw_ink_color'
const policiesStore = usePoliciesStore()

interface InkColorState {
	color: string
	explicit: boolean
}

const confirmed = ref<InkColorState | null>(null)
const draft = ref(DEFAULT_DRAW_INK_COLOR)
const busy = ref(false)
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

// TRANSLATORS Error shown when the current instance ink color cannot be confirmed.
const loadError = t('libresign', 'Could not load the default ink color.')
// TRANSLATORS Status while loading the current instance ink color.
const loadingLabel = t('libresign', 'Loading …')
// TRANSLATORS Button to retry loading the current instance ink color.
const retryLabel = t('libresign', 'Retry')

function readColorState(value: unknown, scope: string): InkColorState {
	if (scope !== 'system' && scope !== 'global') {
		throw new Error('Unexpected system policy scope')
	}
	return {
		color: resolveDrawInkColor(value) ?? DEFAULT_DRAW_INK_COLOR,
		explicit: scope === 'global',
	}
}

async function readSystemColor(): Promise<InkColorState> {
	const result = await policiesStore.fetchSystemPolicy(policyKey)
	if (!result || result.policyKey !== policyKey) {
		throw new Error('Missing system policy')
	}
	return readColorState(result.value, result.scope)
}

async function loadColor() {
	if (!props.canConfigure || busy.value) {
		return
	}
	busy.value = true
	error.value = ''
	try {
		confirmed.value = await readSystemColor()
		draft.value = confirmed.value.color
	} catch {
		confirmed.value = null
		error.value = loadError
	} finally {
		busy.value = false
	}
}

watch(() => props.canConfigure, (canConfigure) => {
	if (canConfigure) {
		void loadColor()
	}
}, { immediate: true })

function selectColor(value: string | undefined) {
	const normalized = resolveDrawInkColor(value)
	if (normalized !== null && confirmed.value && !busy.value) {
		draft.value = normalized
		error.value = ''
	}
}

function matchesRequestedColor(state: InkColorState, value: string | null): boolean {
	return value === null
		? !state.explicit && state.color === DEFAULT_DRAW_INK_COLOR
		: state.explicit && state.color === value
}

async function saveColor(value: string | null) {
	if (!props.canConfigure || !confirmed.value || busy.value) {
		return
	}

	busy.value = true
	error.value = ''
	try {
		const result = await policiesStore.saveSystemPolicy(policyKey, value, false)
		if (!result || result.policyKey !== policyKey) {
			throw new Error('Missing saved policy')
		}
		const state = readColorState(result.effectiveValue, result.sourceScope)
		if (!matchesRequestedColor(state, value)) {
			throw new Error('Unexpected saved policy')
		}
		confirmed.value = state
		draft.value = state.color
	} catch {
		// A rejected or missing response does not prove the write failed.
		// Read the authoritative system layer before deciding what Reset means.
		try {
			confirmed.value = await readSystemColor()
			if (matchesRequestedColor(confirmed.value, value)) {
				draft.value = confirmed.value.color
			} else {
				error.value = saveError
			}
		} catch {
			confirmed.value = null
			error.value = loadError
		}
	} finally {
		busy.value = false
	}
}

function resetColor() {
	if (!props.canConfigure || busy.value || !confirmed.value) {
		return
	}
	if (confirmed.value.explicit) {
		void saveColor(null)
	} else {
		draft.value = confirmed.value.color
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
