<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="identifySigner">
		<SignerSelect
			v-if="isNewSigner"
			:key="participantRole"
			:placeholder="placeholder"
			:method="method"
			:participant-role="props.participantRole"
			:allow-self="props.allowSelf"
			@update:signer="applySelectedSigner" />
		<NcNoteCard v-else type="info">
			<template #icon>
				<NcIconSvgWrapper :size="20" :svg="getMethodIcon()" />
			</template>
			<strong>{{ identifyMethodLabel }}:</strong> {{ identify }}
		</NcNoteCard>

		<NcNoteCard v-if="disabled" type="warning" class="disabled-warning">
			<!-- TRANSLATORS Warning when the selected signing identity method is disabled; {method} is its display name. -->
			{{ t('libresign', 'This signer cannot be used because the identification method "{method}" has been disabled by the administrator.', { method: identifyMethodLabel }) }}
		</NcNoteCard>

		<NcTextField
			v-if="signerSelected && !disabled"
			v-model="displayName"
			aria-describedby="name-input"
			autocapitalize="none"
			maxlength="64"
			:label="signerNameLabel"
			:required="true"
			:error="nameHaveError"
			:helper-text="nameHelperText"
			@update:modelValue="onNameChange" />

		<div v-if="signerSelected && showCustomMessage && !disabled" class="description-wrapper">
			<NcCheckboxRadioSwitch
				v-model="enableCustomMessage"
				type="switch"
				@update:model-value="onToggleCustomMessage">
				<!-- TRANSLATORS Switch label to enable personalized message for signer. -->
				{{ t('libresign', 'Add custom message') }}
			</NcCheckboxRadioSwitch>
			<NcTextArea
				v-if="enableCustomMessage"
				v-model="description"
				aria-describedby="description-input"
				maxlength="500"
				:label="customMessageLabel"
				:placeholder="customMessagePlaceholder"
				:rows="3"
				resize="none" />
		</div>

		<div
			v-if="signerSelected && !isObserver && !disabled && (externalSigningAvailable || signingMethodRequirement !== 'libresign')"
			class="identifySigner__signing-method">
			<!-- TRANSLATORS Signing method requested for this recipient, independent of the identity check by email or SMS. -->
			<NcRadioGroup v-model="signingMethodRequirement" :label="t('libresign', 'How should this person sign?')">
				<NcCheckboxRadioSwitch name="requested-signing-method" value="libresign">
					<!-- TRANSLATORS Use the existing LibreSign-managed signing process. -->
					{{ t('libresign', 'Sign using LibreSign') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-if="externalSigningAvailable || signingMethodRequirement === 'external_certificate'"
					name="requested-signing-method"
					value="external_certificate"
					:disabled="!externalSigningAvailable">
					<!-- TRANSLATORS Require a certificate held by an external signing service. -->
					{{ t('libresign', 'Require a digital certificate from a signing service') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-if="externalSigningAvailable || signingMethodRequirement === 'signer_choice'"
					name="requested-signing-method"
					value="signer_choice"
					:disabled="!externalSigningAvailable">
					<!-- TRANSLATORS Recipient may choose exactly one of two available signing paths. -->
					{{ t('libresign', 'Let the signer choose one method') }}
				</NcCheckboxRadioSwitch>
			</NcRadioGroup>
			<p class="identifySigner__signing-method-help">
				<!-- TRANSLATORS The recipient cannot sign twice with both alternatives in the same request. -->
				{{ t('libresign', 'Only one signature is needed. Identity checks are configured separately.') }}
			</p>
			<NcNoteCard v-if="!externalSigningAvailable" type="warning">
				<!-- TRANSLATORS A saved requirement cannot be fulfilled while the external signing policy is disabled. -->
				{{ t('libresign', 'Digital certificate services are currently unavailable. Choose LibreSign signing or ask an administrator.') }}
			</NcNoteCard>
		</div>

		<div v-if="signerSelected && showGeolocationRequirementToggle && !disabled" class="geolocation-wrapper">
			<NcCheckboxRadioSwitch
				v-model="deviceGeolocationRequired"
				type="switch">
				<!-- TRANSLATORS Switch label allowing the requester to require device-reported location for this signer. -->
				{{ t('libresign', 'Require device-reported location to sign') }}
			</NcCheckboxRadioSwitch>
		</div>

		<div v-if="!disabled" class="identifySigner__footer">
			<div class="button-group">
				<NcButton @click="filesStore.disableIdentifySigner()">
					<!-- TRANSLATORS Button label to close signer editor without saving changes. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="!signerSelected || !canSaveSigningRequirement"
					@click="saveSigner">
					{{ saveButtonText }}
				</NcButton>
			</div>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { IdentifyAccountRecord } from '../../types/index.ts'
import type { ParticipantRole } from '../../utils/participantRole.ts'
import type { RequestedSigningMethod } from '../../utils/requestedSigningMethod.ts'

import svgAccount from '@mdi/svg/svg/account.svg?raw'
import svgEmail from '@mdi/svg/svg/email.svg?raw'
import svgSms from '@mdi/svg/svg/message-processing.svg?raw'
import svgWhatsapp from '@mdi/svg/svg/whatsapp.svg?raw'
import svgXmpp from '@mdi/svg/svg/xmpp.svg?raw'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeMount, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SignerSelect from './SignerSelect.vue'
import svgSignal from '../../../img/logo-signal-app.svg?raw'
import svgTelegram from '../../../img/logo-telegram-app.svg?raw'
import { SIGN_REQUEST_STATUS } from '../../constants.js'
import { useFilesStore } from '../../store/files.js'
import { usePoliciesStore } from '../../store/policies.ts'
import { getSignRequestStatusText } from '../../utils/getSignRequestStatusText.ts'
import { isObserverParticipant, PARTICIPANT_ROLE } from '../../utils/participantRole.ts'
import { requestedSigningMethod } from '../../utils/requestedSigningMethod.ts'
import { resolveSignerGeolocationMode } from '../../views/Settings/PolicyWorkbench/settings/signer-geolocation/model.ts'

defineOptions({
	name: 'IdentifySigner',
})

const props = withDefaults(defineProps<{
	signerToEdit?: SignerToEdit
	method?: string
	placeholder?: string
	methods?: IdentifyMethodConfig[]
	disabled?: boolean
	participantRole?: ParticipantRole
	allowSelf?: boolean
}>(), {
	signerToEdit: () => ({
		displayName: '',
		identifyMethods: [],
	}),
	method: 'all',
	// TRANSLATORS Default placeholder in signer picker input field.
	placeholder: t('libresign', 'Name'),
	methods: () => [],
	disabled: false,
	participantRole: PARTICIPANT_ROLE.SIGNER,
	allowSelf: false,
})

const iconMap = {
	svgAccount,
	svgEmail,
	svgSignal,
	svgSms,
	svgTelegram,
	svgWhatsapp,
	svgXmpp,
}

const methodIconMap: Record<string, keyof typeof iconMap> = {
	account: 'svgAccount',
	email: 'svgEmail',
	signal: 'svgSignal',
	sms: 'svgSms',
	telegram: 'svgTelegram',
	whatsapp: 'svgWhatsapp',
	whatsappbusiness: 'svgWhatsapp',
	xmpp: 'svgXmpp',
}

type IdentifyMethodConfig = {
	name: string
	friendly_name?: string
}

type SignerMethodValue = {
	method: string
	value: string
}

type SignerToEdit = {
	localKey?: string
	displayName?: string
	description?: string
	participantRole?: ParticipantRole
	identifyMethods?: SignerMethodValue[]
	deviceGeolocationRequired?: boolean
	metadata?: {
		deviceGeolocationRequirement?: string
		signingMethodRequirement?: RequestedSigningMethod
	}
}

type FilesStore = ReturnType<typeof useFilesStore>
type StoredSigner = NonNullable<ReturnType<FilesStore['getFile']>['signers']>[number]

const isNewSigner = computed(() => !props.signerToEdit || Object.keys(props.signerToEdit).length === 0)
const isObserver = computed(() => isNewSigner.value
	? props.participantRole === PARTICIPANT_ROLE.OBSERVER
	: isObserverParticipant(props.signerToEdit))
const signerNameLabel = computed(() => isObserver.value
	// TRANSLATORS Field label for observer display name.
	? t('libresign', 'Observer name')
	// TRANSLATORS Field label for signer display name.
	: t('libresign', 'Signer name'))
const customMessagePlaceholder = computed(() => isObserver.value
	// TRANSLATORS Placeholder inviting user to write a personalized message for observer.
	? t('libresign', 'Add a personal message for this observer')
	// TRANSLATORS Placeholder inviting user to write a personalized message for signer.
	: t('libresign', 'Add a personal message for this signer'))
// TRANSLATORS Field label for optional personalized message sent to signer.
const customMessageLabel = t('libresign', 'Custom message')
// TRANSLATORS Primary button label to save a newly added signer.
const saveSignerButtonLabel = t('libresign', 'Save')
// TRANSLATORS Primary button label to update an existing signer.
const updateSignerButtonLabel = t('libresign', 'Update')

const filesStore = useFilesStore()
const policiesStore = usePoliciesStore()

const nameHelperText = ref('')
const nameHaveError = ref(false)
const displayName = ref('')
const description = ref('')
const enableCustomMessage = ref(false)
const deviceGeolocationRequired = ref(false)
const signingMethodRequirement = ref<RequestedSigningMethod>('libresign')
const identify = ref('')
const identifyMethod = ref<IdentifyAccountRecord['method'] | undefined>()
const acceptsEmailNotifications = ref<boolean | undefined>()

const signerGeolocationMode = computed(() => {
	const file = filesStore.getFile()
	const policySnapshot = file?.metadata?.policy_snapshot
	if (
		policySnapshot
		&& typeof policySnapshot === 'object'
		&& Object.hasOwn(policySnapshot, 'signer_device_geolocation')
	) {
		return resolveSignerGeolocationMode(policySnapshot.signer_device_geolocation?.effectiveValue)
			?? 'disabled'
	}
	return resolveSignerGeolocationMode(policiesStore.getEffectiveValue('signer_device_geolocation'))
		?? 'disabled'
})
const showGeolocationRequirementToggle = computed(() => signerGeolocationMode.value === 'optional')
const experimentalFeaturesEnabled = loadState<boolean>('libresign', 'experimental_features', false)
const externalSigningAvailable = computed(() => experimentalFeaturesEnabled
	&& filesStore.getFile()?.nodeType !== 'envelope'
	&& policiesStore.getEffectiveValue('external_signing_enabled') === true)

const signerSelected = computed(() => identify.value.length > 0)
const canSaveSigningRequirement = computed(() => externalSigningAvailable.value
	|| signingMethodRequirement.value === 'libresign'
	|| (!isNewSigner.value && signingMethodRequirement.value === requestedSigningMethod(props.signerToEdit?.metadata?.signingMethodRequirement)))

const saveButtonText = computed(() => isNewSigner.value ? saveSignerButtonLabel : updateSignerButtonLabel)
const identifyMethodLabel = computed(() => {
	if (!identifyMethod.value) {
		return ''
	}
	const methodConfig = props.methods.find((item) => item.name === identifyMethod.value)
	if (!methodConfig?.friendly_name) {
		return ''
	}
	return methodConfig.friendly_name
})
const showCustomMessage = computed(() => {
	if (identifyMethod.value === 'account') {
		return acceptsEmailNotifications.value === true
	}
	return !!identifyMethod.value
})

function resetNameValidation() {
	nameHelperText.value = ''
	nameHaveError.value = false
}

function resetSelectedSignerState() {
	displayName.value = ''
	description.value = ''
	enableCustomMessage.value = false
	deviceGeolocationRequired.value = false
	signingMethodRequirement.value = 'libresign'
	identify.value = ''
	identifyMethod.value = undefined
	acceptsEmailNotifications.value = undefined
	resetNameValidation()
}

function getMethodIcon() {
	const method = identifyMethod.value
	if (!method) {
		return iconMap.svgAccount
	}
	const iconKey = methodIconMap[method] || 'svgAccount'
	return iconMap[iconKey]
}

function applySelectedSigner(nextSigner: IdentifyAccountRecord | null) {
	if (!nextSigner) {
		resetSelectedSignerState()
		return
	}

	displayName.value = nextSigner?.displayName ?? ''
	identify.value = nextSigner?.identify ?? ''
	identifyMethod.value = nextSigner?.method
	acceptsEmailNotifications.value = nextSigner?.acceptsEmailNotifications
	resetNameValidation()

	if (nextSigner?.method === 'account' && nextSigner?.acceptsEmailNotifications === false) {
		enableCustomMessage.value = false
		description.value = ''
	}
}

function getSignerToEditIdentify(signerToEdit: SignerToEdit | undefined): string {
	if (!signerToEdit) {
		return ''
	}
	return signerToEdit.identifyMethods?.[0]?.value ?? ''
}

type FailedSaveResponse = {
	success: false
	message?: string
	error?: unknown
}

function isFailedSaveResponse(response: unknown): response is FailedSaveResponse {
	return typeof response === 'object'
		&& response !== null
		&& 'success' in response
		&& response.success === false
}

function getOcsErrorMessage(error: unknown): string | null {
	if (typeof error !== 'object' || error === null || !('response' in error)) {
		return null
	}

	const response = error.response
	if (typeof response !== 'object' || response === null || !('data' in response)) {
		return null
	}

	const data = response.data
	if (typeof data !== 'object' || data === null || !('ocs' in data)) {
		return null
	}

	const ocs = data.ocs
	if (typeof ocs !== 'object' || ocs === null || !('data' in ocs)) {
		return null
	}

	const ocsData = ocs.data
	if (typeof ocsData !== 'object' || ocsData === null) {
		return null
	}

	if ('message' in ocsData && typeof ocsData.message === 'string' && ocsData.message.length > 0) {
		return ocsData.message
	}

	if ('errors' in ocsData && Array.isArray(ocsData.errors) && ocsData.errors.length > 0) {
		const firstError = ocsData.errors[0]
		if (typeof firstError === 'object' && firstError !== null && 'message' in firstError && typeof firstError.message === 'string') {
			return firstError.message
		}
	}

	return null
}

function getParticipantSaveErrorMessage(error: unknown): string {
	// TRANSLATORS Error shown when signer save/update operation fails.
	const fallbackMessage = t('libresign', 'Failed to save or update signature request')
	if (isFailedSaveResponse(error)) {
		return getOcsErrorMessage(error.error) ?? (error.message || fallbackMessage)
	}

	return getOcsErrorMessage(error) ?? fallbackMessage
}

async function saveSigner() {
	if (!identifyMethod.value || !identify.value || !canSaveSigningRequirement.value) {
		return
	}
	const file = filesStore.getFile()
	const signers: StoredSigner[] = Array.isArray(file?.signers) ? [...file.signers] : []
	const participantRole = isObserver.value ? PARTICIPANT_ROLE.OBSERVER : PARTICIPANT_ROLE.SIGNER
	const signerData: StoredSigner = {
		displayName: displayName.value,
		// Always send the description: an empty string tells the backend to clear it.
		description: description.value.trim(),
		participantRole,
		...(identifyMethod.value === 'email' ? { email: identify.value } : {}),
		...(!isObserver.value
			? { signingMethodRequirement: signingMethodRequirement.value }
			: {}),
		// Persist the toggle whenever it is on, even if the checkbox was hidden
		// after the user flipped it (for example when file metadata refreshes).
		...(deviceGeolocationRequired.value || showGeolocationRequirementToggle.value
			? { deviceGeolocationRequired: deviceGeolocationRequired.value }
			: {}),
		status: SIGN_REQUEST_STATUS.DRAFT,
		statusText: getSignRequestStatusText(SIGN_REQUEST_STATUS.DRAFT),
		identifyMethods: [
			{
					method: identifyMethod.value,
					requirement: 'optional',
					value: identify.value,
			},
		],
	}
	const editedSignerIndex = props.signerToEdit?.localKey
		? signers.findIndex((signer) => signer.localKey === props.signerToEdit.localKey)
		: -1
	if (editedSignerIndex === -1) {
		signers.push(signerData)
	} else {
		const savedSigner = signers[editedSignerIndex]
		signers[editedSignerIndex] = {
			...savedSigner,
			...signerData,
			identifyMethods: savedSigner.identifyMethods,
		}
	}

	try {
		const response = await filesStore.saveOrUpdateSignatureRequest({ signers })
		if (isFailedSaveResponse(response)) {
			showError(getParticipantSaveErrorMessage(response))
			return
		}
	} catch (error) {
		showError(getParticipantSaveErrorMessage(error))
		return
	}

	resetSelectedSignerState()
	filesStore.disableIdentifySigner()
}

function onNameChange() {
	const name = displayName.value.trim()
	if (name.length > 2) {
		nameHelperText.value = ''
		nameHaveError.value = false
		return
	}
	if (isObserver.value) {
		// TRANSLATORS Validation helper text requesting a valid observer name.
		nameHelperText.value = t('libresign', 'Please enter observer name.')
	} else {
		// TRANSLATORS Validation helper text requesting a valid signer name.
		nameHelperText.value = t('libresign', 'Please enter signer name.')
	}
	nameHaveError.value = true
}

function onToggleCustomMessage(checked: boolean) {
	if (!checked) {
		description.value = ''
	}
}

onBeforeMount(() => {
	if (!props.signerToEdit) {
		return
	}
	displayName.value = props.signerToEdit.displayName ?? ''
	description.value = props.signerToEdit.description ?? ''
	enableCustomMessage.value = !!props.signerToEdit.description
	signingMethodRequirement.value = props.signerToEdit.metadata?.signingMethodRequirement
		? requestedSigningMethod(props.signerToEdit.metadata.signingMethodRequirement)
		: 'libresign'
	deviceGeolocationRequired.value = props.signerToEdit.deviceGeolocationRequired === true
		|| props.signerToEdit.metadata?.deviceGeolocationRequirement === 'required'
	identify.value = getSignerToEditIdentify(props.signerToEdit)
	if (Object.keys(props.signerToEdit).length > 0 && props.signerToEdit.identifyMethods?.length) {
		const method = props.signerToEdit.identifyMethods[0]
		identifyMethod.value = method.method as IdentifyAccountRecord['method']
	}
})

defineExpose({
	props,
	t,
	filesStore,
	nameHelperText,
	nameHaveError,
	displayName,
	description,
	enableCustomMessage,
	deviceGeolocationRequired,
	signingMethodRequirement,
	externalSigningAvailable,
	showGeolocationRequirementToggle,
	identify,
	identifyMethod,
	acceptsEmailNotifications,
	signerSelected,
	isNewSigner,
	saveButtonText,
	identifyMethodLabel,
	showCustomMessage,
	getMethodIcon,
	resetNameValidation,
	resetSelectedSignerState,
	applySelectedSigner,
	saveSigner,
	onNameChange,
	onToggleCustomMessage,
})
</script>

<style lang="scss" scoped>
.identifySigner {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	width: 96%;
	margin: 0 auto;

	.disabled-warning {
		margin-top: 12px;
		width: 100%;
	}

	#account-or-email {
		width: 100%;
	}

	:deep(.notecard) {
		width: 100%;
		margin-bottom: 16px;

		div {
			display: flex;
			align-items: center;
			gap: 0.5em;
		}
	}
	.description-wrapper,
	.geolocation-wrapper {
		width: 100%;
		margin-block-end: 16px;

		:deep(textarea) {
			margin-block-start: 8px;
		}
	}

	&__signing-method {
		width: 100%;
		margin-block: 16px;

		:deep(fieldset) {
			box-sizing: border-box;
			width: 100%;
		}

		&-help {
			color: var(--color-text-maxcontrast);
			margin-block: 12px 0;
		}
	}

	&__footer {
		width: 100%;
		display: flex;
		position: sticky;
		bottom: 0;
		flex-direction: column;
		justify-content: space-between;
		align-items: flex-start;
		background: linear-gradient(to bottom, rgba(255, 255, 255, 0), var(--color-main-background));
		padding-top: 24px;

		.button-group {
			display: flex;
			justify-content: space-between;
			width: 100%;
			margin-top: 16px;

			button {
				margin-left: 16px;

				&:first-child {
					margin-left: 0;
				}
			}
		}
	}
}
</style>
