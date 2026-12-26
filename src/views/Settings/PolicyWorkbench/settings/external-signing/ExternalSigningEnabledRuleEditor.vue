<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="external-signing-enabled-editor">
		<NcCheckboxRadioSwitch
			type="switch"
			:model-value="enabled"
			@update:modelValue="onChange">
			<div>
				<strong>{{ enableLabel }}</strong>
				<p>{{ enableHelp }}</p>
			</div>
		</NcCheckboxRadioSwitch>
		<ExternalSigningAdmin
			v-if="adminAdapter"
			:adapter="adminAdapter"
			embedded
			layout="compact" />
		<p v-else class="external-signing-enabled-editor__help">
			{{ globalServicesHelp }}
		</p>
	</div>
</template>

<script setup lang="ts">
import type { EffectivePolicyValue } from '../../../../../types/index.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import ExternalSigningAdmin from '../../../ExternalSigning/ExternalSigningAdmin.vue'
import { createExternalSigningAdminOcsAdapter } from '../../../../../services/externalSigningAdminOcs.ts'

const props = withDefaults(defineProps<{
	modelValue: EffectivePolicyValue
	editorScope?: 'system' | 'group' | 'user'
}>(), {
	editorScope: 'system',
})
const emit = defineEmits<{ 'update:modelValue': [value: EffectivePolicyValue] }>()

// TRANSLATORS Policy editor toggle that permits signature requests sent by the selected scope to be signed through external signing.
const enableLabel = t('libresign', 'Allow external signing providers')
// TRANSLATORS Policy editor help: the rule follows the account that sent the signature request, not the signer.
const enableHelp = t('libresign', 'Control whether signature requests sent by the selected accounts or groups can be signed through external signing connections.')
// TRANSLATORS Help in a group or account rule: signing services are shared by the whole instance and only system administrators manage them.
const globalServicesHelp = t('libresign', 'Signing services are shared by the whole instance and are managed by system administrators.')

const enabled = computed(() => props.modelValue === true || props.modelValue === 1 || props.modelValue === 'true' || props.modelValue === '1')
const adminAdapter = computed(() => props.editorScope === 'system' ? createExternalSigningAdminOcsAdapter() : null)
function onChange(value: boolean) {
	emit('update:modelValue', value)
}
</script>

<style scoped lang="scss">
.external-signing-enabled-editor {
	p {
		margin: 0.35rem 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__help {
		margin-top: 1rem;
	}
}
</style>
