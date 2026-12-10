<!--
  - SPDX-FileCopyrightText: 2021 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcSettingsSection
		v-if="isThisEngine && loaded"
		:name="t('libresign', 'Root certificate data')"
		:description="description">
		<div v-if="configureOk && isCertificateGenerated" id="tableRootCertificateOpenSsl" class="form-libresign">
			<table class="grid">
				<tbody>
					<tr>
						<td>{{ t('libresign', 'Common Name (CN)') }}</td>
						<td>{{ certificate.rootCert.commonName }}</td>
					</tr>
					<tr v-for="(customName) in certificate.rootCert.names" :key="customName.id" class="customNames">
						<td>{{ getLabelFromId(customName.id) }} ({{ customName.id }})</td>
						<td>
							<ul v-if="Array.isArray(customName.value)" class="certificate-list">
								<li v-for="(item, index) in customName.value" :key="index">
									{{ item }}
								</li>
							</ul>
							<span v-else>{{ customName.value }}</span>
						</td>
					</tr>
					<tr v-if="OID" class="customNames">
						<td>OID</td>
						<td>{{ OID }}</td>
					</tr>
					<tr v-if="CPS" class="customNames">
						<td>CPS</td>
						<td>{{ CPS }}</td>
					</tr>
					<tr>
						<td>{{ t('libresign', 'Config path') }}</td>
						<td>{{ certificate.configPath }}</td>
					</tr>
				</tbody>
			</table>
			<NcButton variant="primary" @click="showModal">
				<!-- TRANSLATORS Button label to regenerate root certificate for OpenSSL certificate engine. -->
				{{ t('libresign', 'Regenerate root certificate') }}
			</NcButton>
			<NcDialog
				v-if="modal"
				:name="t('libresign', 'Confirm')"
				@closing="closeModal">
				<!-- TRANSLATORS High-impact warning: regenerating root certificate invalidates existing signature keys. -->
				{{ t('libresign', 'Regenerate root certificate will invalidate all signatures keys. Do you confirm this action?') }}
				<template #actions>
					<NcButton
						variant="error"
						@click="clearAndShowForm">
						{{ t('libresign', 'Yes') }}
					</NcButton>
					<NcButton
						variant="primary"
						@click="closeModal">
						{{ t('libresign', 'No') }}
					</NcButton>
				</template>
			</NcDialog>
		</div>
		<div v-else id="formRootCertificateOpenSsl" class="form-libresign">
			<div class="form-group">
				<label for="commonName" class="form-heading--required">{{ t('libresign', 'Common Name (CN)') }}</label>
				<!-- TRANSLATORS Helper text for certificate subject Common Name (CN) field. -->
				<NcTextField
					id="commonName"
					v-model="certificate.rootCert.commonName"
					:helper-text="t('libresign', 'Full name of the main company or main person of this instance')"
					:minlength="1"
					:success="certificate.rootCert.commonName !== ''"
					:error="certificate.rootCert.commonName === ''"
					:disabled="formDisabled" />
			</div>
			<CertificateCustonOptions v-model:names="certificate.rootCert.names" />
			<div>
				<NcCheckboxRadioSwitch
					v-model="toggleCertificatePolicy"
					:disabled="formDisabled"
					type="switch">
					{{ t('libresign', 'Include certificate policy') }}
				</NcCheckboxRadioSwitch>
			</div>
			<CertificatePolicy
				v-if="toggleCertificatePolicy"
				:disabled="formDisabled"
				@certificate-policy-valid="handleCertificatePolicyValid" />
			<div>
				<NcCheckboxRadioSwitch
					v-model="customData"
					:disabled="formDisabled"
					type="switch">
					{{ t('libresign', 'Define custom values to use {engine}', {engine: 'OpenSSL'}) }}
				</NcCheckboxRadioSwitch>
			</div>
			<div v-if="customData" class="form-group">
				<label for="configPath">{{ t('libresign', 'Config path') }}</label>
				<!-- TRANSLATORS Placeholder for optional OpenSSL config path; leave empty to use default path. -->
				<NcTextField
					id="configPath"
					v-model="certificate.configPath"
					:label-outside="true"
					:placeholder="t('libresign', 'Not mandatory, leave blank to use the default value.')"
					:disabled="formDisabled" />
			</div>
			<NcButton
				:disabled="!canSave"
				variant="primary"
				@click="generateCertificate">
				{{ submitLabel }}
			</NcButton>
		</div>
	</NcSettingsSection>
</template>

<script setup lang="ts">
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import type { Event as NextcloudEvent, EventHandler } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import CertificateCustonOptions from './CertificateCustonOptions.vue'
import CertificatePolicy from './CertificatePolicy.vue'

import { selectCustonOption } from '../../helpers/certification.ts'
import logger from '../../logger.js'
import { useConfigureCheckStore } from '../../store/configureCheck.js'

type CertificateName = {
	id: string
	value: string | string[]
}

type RootCertificatePayload = {
	generated?: boolean
	rootCert: {
		commonName: string
		names: CertificateName[]
	}
	configPath: string
}

defineOptions({
	name: 'RootCertificateOpenSsl',
})

const configureCheckStore = useConfigureCheckStore()
const OID = String(loadState('libresign', 'certificate_policies_oid', ''))
const CPS = String(loadState('libresign', 'certificate_policies_cps', ''))

const isThisEngine = ref(String(loadState('libresign', 'certificate_engine', '')) === 'openssl')
const modal = ref(false)
const certificate = ref<RootCertificatePayload>({
	rootCert: {
		commonName: '',
		names: [],
	},
	configPath: '',
})
const error = ref(false)
const customData = ref(false)
const formDisabled = ref(false)
const toggleCertificatePolicy = ref(!!(OID || CPS))
const certificatePolicyValid = ref(!!CPS || (!!CPS && !!OID))
const description = ref('')
const submitLabel = ref('')

const includeCertificatePolicy = computed(() => toggleCertificatePolicy.value || !!CPS || !!OID)
const canSave = computed(() => {
	if (formDisabled.value) {
		return false
	}
	if (!toggleCertificatePolicy.value) {
		return true
	}
	return certificatePolicyValid.value
})
const configureOk = computed(() => configureCheckStore.isConfigureOk('openssl'))
const isCertificateGenerated = computed(() => !!certificate.value.generated)
const loaded = computed(() => configureCheckStore.items.length > 0)

function handleCertificatePolicyValid(valid: boolean) {
	certificatePolicyValid.value = valid
}

function updateNames(names: CertificateName[]) {
	certificate.value.rootCert.names = names
}

function getLabelFromId(id: string) {
	return selectCustonOption(id).unwrap().label
}

async function changeEngine(engine: string) {
	isThisEngine.value = engine === 'openssl'
	await loadRootCertificate()
}

const handleChangeEngine = ((event: NextcloudEvent) => {
	void changeEngine(String(event as unknown as string))
}) as EventHandler<NextcloudEvent>

const handleUpdateNames = ((event: NextcloudEvent) => {
	updateNames(event as unknown as CertificateName[])
}) as EventHandler<NextcloudEvent>

function showModal() {
	modal.value = true
}

function closeModal() {
	modal.value = false
}

function clearAndShowForm() {
	certificate.value = {
		rootCert: {
			commonName: '',
			names: [],
		},
		configPath: '',
	}
	customData.value = false
	formDisabled.value = false
	modal.value = false
	// TRANSLATORS Submit button label before generating root certificate.
	submitLabel.value = t('libresign', 'Generate root certificate')
}

async function generateCertificate() {
	formDisabled.value = true
	// TRANSLATORS Submit button label shown while root certificate generation is running.
	submitLabel.value = t('libresign', 'Generating certificate.')

	try {
		const { data } = await axios.post(
			generateOcsUrl('/apps/libresign/api/v1/admin/certificate/openssl'),
			getDataToSave(),
		)

		if (!data.ocs.data || data.ocs.data.message) {
			throw new Error(data.ocs.data)
		}

		certificate.value = data.ocs.data.data
		afterCertificateGenerated()
		configureCheckStore.checkSetup()
	} catch (caughtError: unknown) {
		const response = (caughtError as {
			response?: { data?: { ocs?: { data?: { message?: string } } }, length?: number }
		}).response
		const responseMessage = response?.data?.ocs?.data?.message
		if (responseMessage && responseMessage.length > 0) {
			// TRANSLATORS Error prefix for certificate generation failure; backend detail is appended after newline.
			showError(t('libresign', 'Could not generate certificate.') + '\n' + responseMessage)
		} else if (response?.length) {
			// TRANSLATORS Error prefix for certificate generation failure with raw response content appended.
			showError(t('libresign', 'Could not generate certificate.') + '\n' + String(response))
		} else {
			// TRANSLATORS Generic certificate generation failure message when no details are available.
			showError(t('libresign', 'Could not generate certificate.'))
		}
		// TRANSLATORS Submit button label after failure to allow retry.
		submitLabel.value = t('libresign', 'Generate root certificate')
	} finally {
		formDisabled.value = false
	}
}

function getDataToSave() {
	if (!customData.value) {
		certificate.value.configPath = ''
	}
	return certificate.value
}

async function loadRootCertificate() {
	if (!isThisEngine.value) {
		return
	}

	formDisabled.value = true
	try {
		const { data } = await axios.get(generateOcsUrl('/apps/libresign/api/v1/admin/certificate'))
		if (!data.ocs.data || data.ocs.data.message) {
			throw new Error(data.ocs.data)
		}

		certificate.value = data.ocs.data
		customData.value = loadState('libresign', 'config_path', '').length > 0
			&& certificate.value.configPath.length > 0
		if (certificate.value.generated) {
			afterCertificateGenerated()
		}
	} catch (caughtError) {
		logger.debug('Error when generate certificate', { error: caughtError })
	} finally {
		formDisabled.value = false
	}
}

function afterCertificateGenerated() {
	// TRANSLATORS Submit button label shown after successful certificate generation.
	submitLabel.value = t('libresign', 'Generated certificate!')
	description.value = ''
}

onMounted(() => {
	// TRANSLATORS Intro text explaining that generating root certificate is prerequisite for new signatures.
	description.value = t('libresign', 'To generate new signatures, you must first generate the root certificate.')
	// TRANSLATORS Initial submit button label before any generation action.
	submitLabel.value = t('libresign', 'Generate root certificate')
	void loadRootCertificate()
	subscribe('libresign:certificate-engine:changed', handleChangeEngine)
	subscribe('libresign:update:certificateToSave', handleUpdateNames)
})

onBeforeUnmount(() => {
	unsubscribe('libresign:certificate-engine:changed', handleChangeEngine)
	unsubscribe('libresign:update:certificateToSave', handleUpdateNames)
})

defineExpose({
	t,
	configureCheckStore,
	OID,
	CPS,
	isThisEngine,
	modal,
	certificate,
	error,
	customData,
	formDisabled,
	toggleCertificatePolicy,
	certificatePolicyValid,
	description,
	submitLabel,
	includeCertificatePolicy,
	canSave,
	configureOk,
	isCertificateGenerated,
	loaded,
	handleCertificatePolicyValid,
	updateNames,
	getLabelFromId,
	changeEngine,
	showModal,
	closeModal,
	clearAndShowForm,
	generateCertificate,
	getDataToSave,
	loadRootCertificate,
	afterCertificateGenerated,
})
</script>

<style lang="scss" scoped>
#formRootCertificateOpenSsl{
	text-align: left;
	margin: 20px;
}

.form-group > input[type='text'], .form-group .multiselect {
	width: 100%;
}

.customNames {
	.item {
		display: grid;
		grid-template-columns: auto 54px;
		input[type='text'] {
			width: 100%;
		}
		.button-vue {
			margin-left: 10px;
		}
	}
}

.form-heading--required:after {
	content:" *";
}

.certificate-list {
	margin: 0;
	padding-left: 16px;
	li {
		margin: 2px 0;
	}
}

@media screen and (max-width: 500px){
	#formRootCertificateOpenSsl{
		width: 100%;
	}
}

</style>
