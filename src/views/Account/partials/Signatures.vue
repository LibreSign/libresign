<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="isSignaturesAvailable()" class="signatures">
		<h1>{{ t('libresign', 'Your signatures') }}</h1>

		<Signature type="signature" :locked="locked">
			<template #title>
				{{ t('libresign', 'Signature') }}
			</template>

			<template #no-signatures>
				{{ t('libresign', 'No signature, click here to create a new one') }}
			</template>
		</Signature>

		<Signature v-if="false" type="initial">
			<template #title>
				{{ t('libresign', 'Initials') }}
			</template>

			<template #no-signatures>
				{{ t('libresign', 'No initials, click here to create a new one') }}
			</template>
		</Signature>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'

import { getCapabilities } from '@nextcloud/capabilities'

import Signature from './Signature.vue'
import type { LibresignCapabilities } from '../../../types/index.ts'

defineOptions({
	name: 'Signatures',
})

withDefaults(defineProps<{
	locked?: boolean
}>(), {
	locked: false,
})

function isSignaturesAvailable() {
	const capabilities = getCapabilities() as LibresignCapabilities
	const signElementsConfig = capabilities.libresign?.config['sign-elements']
	return signElementsConfig?.['is-available'] === true
		&& signElementsConfig['can-create-signature'] === true
}

defineExpose({
	isSignaturesAvailable,
})
</script>

<style lang="scss" scoped>
.signatures {
	align-items: flex-start;
	max-width: 350px;

	h1{
		font-size: 1.3rem;
		font-weight: bold;
		border-bottom: 1px solid #000;
		padding-left: 5px;
		width: 100%;
	}
}
</style>
