<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="no-signature-warning">
		<p>
			<!-- TRANSLATORS Warning shown when the signer has not created any reusable signature yet. -->
			{{ t('libresign', 'You do not have any signature defined.') }}
		</p>
		<NcButton
			v-if="canUseSaved"
			:wide="true"
			:disabled="disabled"
			variant="primary"
			@click="emit('use-saved')">
			<!-- TRANSLATORS Button label for a signer identified by email to reuse the signature saved while signing an earlier document. -->
			{{ t('libresign', 'Use my saved signature') }}
		</NcButton>
		<NcButton
			:wide="true"
			:disabled="disabled"
			variant="primary"
			@click="emit('define')">
			<!-- TRANSLATORS Button label that opens the signature creation flow. -->
			{{ t('libresign', 'Define your signature.') }}
		</NcButton>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'

import NcButton from '@nextcloud/vue/components/NcButton'

defineOptions({ name: 'DefineSignature' })

defineProps<{
	canUseSaved: boolean
	disabled: boolean
}>()

const emit = defineEmits<{
	(event: 'use-saved'): void
	(event: 'define'): void
}>()
</script>

<style scoped lang="scss">
.no-signature-warning {
	margin-top: 1em;
}
</style>
