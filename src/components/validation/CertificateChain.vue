<!--
  - SPDX-FileCopyrightText: 2025 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcListItem
			class="extra"
			compact
			role="button"
			:aria-expanded="chainOpen ? 'true' : 'false'"
			@click="chainOpen = !chainOpen">
			<template #name>
				<!-- TRANSLATORS "Certificate chain" is the sequence of digital identity cards that prove who signed the document — starting with the signer's own certificate and going up to the authority that vouches for everyone (the root CA). Like a chain of trust: "I trust you because this institution trusts you." -->
				<strong>{{ t('libresign', 'Certificate chain') }}</strong>
			</template>
			<template #extra-actions>
				<NcButton
					variant="tertiary"
					:aria-label="getToggleAriaLabel()"
					@click.stop="chainOpen = !chainOpen">
					<template #icon>
						<NcIconSvgWrapper
							v-if="chainOpen"
							:path="mdiUnfoldLessHorizontal" />
						<NcIconSvgWrapper
							v-else
							:path="mdiUnfoldMoreHorizontal" />
					</template>
				</NcButton>
			</template>
		</NcListItem>

		<!-- TRANSLATORS Label read aloud by screen readers (for blind users) when they navigate into this section. It is not visible on screen. Describes the area that shows the certificate chain (the sequence of digital identity cards behind the signature) -->
		<div
			v-if="chainOpen"
			class="chain-wrapper"
			role="region"
			:aria-label="t('libresign', 'Certificate chain details')">
			<div
				v-for="(cert, certIndex) in chain"
				:key="certIndex"
				class="extra-chain certificate-item"
				:aria-label="getCertItemLabel(certIndex)">
				<dl class="cert-details">
					<div class="cert-field">
						<dt>{{ getCertRoleLabel(certIndex) }}</dt>
						<dd>{{ cert.subject?.CN || cert.name || cert.displayName }}</dd>
					</div>
					<div v-if="cert.issuer?.CN" class="cert-field cert-issuer">
						<!-- TRANSLATORS Label shown next to the name of the organization or authority (Certificate Authority, CA) that issued and digitally signed the certificate, vouching for authenticity. Like the government agency that issues a passport. -->
						<dt>{{ t('libresign', 'Issued by:') }}</dt>
						<dd>{{ cert.issuer.CN }}</dd>
					</div>
					<div v-if="cert.serialNumber" class="cert-field">
						<!-- TRANSLATORS Label shown next to the unique number assigned to a certificate by the issuing authority (CA), used to identify and, if necessary, revoke it. Like a passport number — every certificate has a different one. -->
						<dt>{{ t('libresign', 'Serial Number:') }}</dt>
						<dd>
							{{ cert.serialNumber }}
							<span v-if="cert.serialNumberHex" class="serial-hex">
								(hex: {{ cert.serialNumberHex }})
							</span>
						</dd>
					</div>
					<div v-if="cert.validFrom_time_t" class="cert-field">
						<!-- TRANSLATORS Label shown next to the date and time from which a certificate becomes valid. Before that date the certificate cannot be trusted, even if it looks genuine. -->
						<dt>{{ t('libresign', 'Certificate valid from:') }}</dt>
						<dd>{{ formatTimestamp(cert.validFrom_time_t) }}</dd>
					</div>
					<div v-if="cert.validTo_time_t" class="cert-field">
						<!-- TRANSLATORS The date and time after which this certificate expires and can no longer be trusted. Like an expiry date on an ID card. -->
						<dt>{{ t('libresign', 'Certificate valid until:') }}</dt>
						<dd>{{ formatTimestamp(cert.validTo_time_t) }}</dd>
					</div>
				</dl>
			</div>
		</div>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import Moment from '@nextcloud/moment'
import { ref } from 'vue'

import type { CertificateChainEntry } from '../../types/index.ts'

import {
	mdiUnfoldLessHorizontal,
	mdiUnfoldMoreHorizontal,
} from '@mdi/js'

defineOptions({
	name: 'CertificateChain',
})

defineProps<{
	chain: CertificateChainEntry[]
}>()

const chainOpen = ref(false)

function formatTimestamp(timestamp?: number) {
	if (!timestamp) {
		return ''
	}
	return Moment.unix(timestamp).format('LLL')
}

function getToggleAriaLabel() {
	if (chainOpen.value) {
		return t('libresign', 'Collapse certificate chain')
	}
	return t('libresign', 'Expand certificate chain')
}

function getCertItemLabel(certIndex: number) {
	if (certIndex === 0) {
		return t('libresign', 'Signer certificate')
	}
	return t('libresign', 'Certificate {index}', { index: certIndex + 1 })
}

function getCertRoleLabel(certIndex: number) {
	if (certIndex === 0) {
		return t('libresign', 'Signer:')
	}
	return t('libresign', 'Issuer:')
}

defineExpose({
	chainOpen,
	formatTimestamp,
	getToggleAriaLabel,
	getCertItemLabel,
	getCertRoleLabel,
})
</script>

<style scoped lang="scss">
.extra {
	padding-left: 44px;

	:deep(.list-item-content__name) {
		white-space: unset;
		display: flex;
		align-items: center;
		gap: 8px;
	}
	:deep(.list-item__anchor) {
		height: unset;
	}
}

.chain-wrapper {
	padding-left: 44px;
}

.extra-chain {
	padding: 0;
}

.certificate-item {
	border-bottom: 1px solid var(--color-border);
	padding-bottom: 4px;
	margin-bottom: 4px;

	&:last-child {
		border-bottom: none;
		margin-bottom: 0;
		padding-bottom: 0;
	}
}

.cert-details {
	display: flex;
	flex-direction: column;
	gap: 2px;
	width: 100%;
	margin: 0;
	padding: 4px 0;
	list-style: none;
}

.cert-field {
	display: grid;
	grid-template-columns: 180px minmax(0, 1fr);
	align-items: baseline;
	gap: 8px;
	line-height: 1.5;

	dt {
		font-weight: bold;
		text-align: end;
		white-space: nowrap;
		margin: 0;
		padding: 0;
	}

	dd {
		margin: 0;
		padding: 0;
		overflow-wrap: anywhere;
	}
}

@media screen and (max-width: 700px) {
	.cert-field {
		grid-template-columns: minmax(0, 1fr);
		gap: 0;

		dt {
			text-align: start;
			white-space: normal;
		}
	}
}

.cert-issuer {
	font-size: 0.9em;
	opacity: 0.8;
}

.serial-hex {
	opacity: 0.7;
}

@media screen and (max-width: 700px) {
	.extra {
		padding-left: 8px !important;
	}

	.cert-details {
		padding-left: 8px !important;
	}
}
</style>
