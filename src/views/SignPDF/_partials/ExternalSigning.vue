<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section v-if="active" class="external-signing" aria-labelledby="external-signing-title">
		<h3 id="external-signing-title">
			<!-- TRANSLATORS Heading for signing with a digital certificate held by an external signing service. -->
			{{ t('libresign', 'Sign with a certificate from a signing service') }}
		</h3>
		<p
			v-if="busy"
			class="external-signing__busy"
			role="status"
			aria-live="polite">
			{{ busyMessage }}
		</p>
		<NcNoteCard
			v-if="currentIntegration ? !currentIntegration.personalAuthorization : session !== null"
			data-test="external-signing-limitation"
			type="warning">
			<!-- TRANSLATORS Shown when the signing service signs without asking the signer to authorize it, so the signature does not prove who signed. -->
			{{ t('libresign', 'Experimental: this signing service does not ask you to authorize the signature yourself, so the signature does not prove your personal identity. Use it only for testing.') }}
		</NcNoteCard>
		<slot v-if="awaitingDrawing" name="drawing" />
		<div v-else-if="needsCode" class="external-signing__identity">
			<p v-if="locked">
				<!-- TRANSLATORS Shown after a reload to a signer whose signature at a signing service is not finished yet. -->
				{{ t('libresign', 'You have a signature in progress at a signing service. Confirm your identity to check its status.') }}
			</p>
			<p v-else>
				<!-- TRANSLATORS Asks a signer who receives verification codes to confirm their identity before a signing service is used. -->
				{{ t('libresign', 'First confirm your identity with the code we send you.') }}
			</p>
			<p>
				<!-- TRANSLATORS Clarifies that the verification code identifies the signer to LibreSign only, and gives the signing service no approval. -->
				{{ t('libresign', 'The code only confirms to LibreSign that you are the signer. It does not authorize the signing service.') }}
			</p>
			<NcButton
				variant="primary"
				:disabled="busy"
				@click="emit('code-required')">
				<!-- TRANSLATORS Button that opens the dialog to send or enter the verification code. -->
				{{ t('libresign', 'Confirm your identity') }}
			</NcButton>
		</div>
		<template v-else-if="!session">
			<NcButton
				v-if="loadThrottled"
				:disabled="busy"
				@click="load">
				<!-- TRANSLATORS Retry loading the signing services after too many attempts. -->
				{{ t('libresign', 'Try again') }}
			</NcButton>
			<p v-if="integrations.length === 1 && currentIntegration">
				<!-- TRANSLATORS Label before the only signing service offered to the signer. -->
				{{ t('libresign', 'Signing service') }}: <strong>{{ currentIntegration.name }}</strong>
			</p>
			<NcRadioGroup
				v-else-if="integrations.length > 1"
				:model-value="selectedIntegrationId"
				:label="t('libresign', 'Choose a signing service')"
				:description="t('libresign', 'Choose the service where your digital certificate is stored.')"
				class="external-signing__choices"
				@update:modelValue="chooseIntegration">
				<NcCheckboxRadioSwitch
					v-for="integration in integrations"
					:key="integration.id"
					name="external-signing-integration"
					:value="integration.id"
					:disabled="busy">
					{{ integration.name }}
				</NcCheckboxRadioSwitch>
			</NcRadioGroup>
			<NcButton
				v-if="selectedIntegrationId && !credentialsLoaded && errorMessage"
				:disabled="busy"
				@click="loadCredentials">
				<!-- TRANSLATORS Retry loading certificates when a signing service did not respond. -->
				{{ t('libresign', 'Try loading certificates again') }}
			</NcButton>
			<NcNoteCard v-if="credentialsLoaded && credentials.length === 0" type="info">
				<!-- TRANSLATORS The signing service has no certificate the signer can use for this document. -->
				{{ t('libresign', 'This signing service has no certificate you can use for this document. Contact the person who sent it for help.') }}
			</NcNoteCard>
			<div v-if="credentials.length > 0" class="external-signing__field">
				<p v-if="credentials.length === 1 && selectedCredential">
					<!-- TRANSLATORS Label before the only certificate offered by the signing service. -->
					{{ t('libresign', 'Your certificate') }}: <strong>{{ selectedCredential.subject }}</strong>
				</p>
				<NcRadioGroup
					v-else
					v-model="selectedCredentialId"
					:label="t('libresign', 'Choose your certificate')"
					class="external-signing__choices">
					<NcCheckboxRadioSwitch
						v-for="credential in credentials"
						:key="credential.id"
						name="external-signing-credential"
						:value="credential.id"
						:disabled="busy">
						{{ credential.subject }}
					</NcCheckboxRadioSwitch>
				</NcRadioGroup>
				<template v-if="selectedCredential">
					<p>
						<!-- TRANSLATORS Expiration date of the certificate chosen for signing. -->
						{{ t('libresign', 'Certificate expires on {date}', { date: formatDate(selectedCredential.validTo) }) }}
					</p>
					<details class="external-signing__details">
						<summary>
							<!-- TRANSLATORS Expandable technical information about the chosen certificate. -->
							{{ t('libresign', 'Technical certificate details') }}
						</summary>
						<p>{{ selectedCredential.keyType.toUpperCase() }}</p>
						<p class="external-signing__fingerprint">
							SHA-256: {{ selectedCredential.certificateSha256 }}
						</p>
					</details>
				</template>
			</div>
			<NcButton
				v-if="selectedCredential"
				variant="primary"
				:disabled="busy || mustCheckStatus || signingUnconfirmed"
				@click="prepare">
				<!-- TRANSLATORS Button that prepares the document for the signing service; nothing is signed yet. -->
				{{ t('libresign', 'Continue to sign') }}
			</NcButton>
		</template>
		<div v-else-if="session" class="external-signing__status" role="status">
			<p>
				<!-- TRANSLATORS Label before the current state of the signature at the signing service. -->
				{{ t('libresign', 'Signature progress') }}: <strong>{{ statusMessage }}</strong>
			</p>
			<NcNoteCard v-if="stateGuidance" :type="session.status === 'uncertain' ? 'warning' : 'info'">
				{{ stateGuidance }}
			</NcNoteCard>
			<NcButton
				v-if="mayContinue"
				variant="primary"
				:disabled="busy || signingUnconfirmed"
				@click="sign">
				{{ continueLabel }}
			</NcButton>
			<NcButton
				v-if="session.status === 'expired' || session.status === 'rejected'"
				:disabled="busy || signingUnconfirmed"
				@click="startAnotherAttempt">
				<!-- TRANSLATORS Button that prepares the document again after an expired or refused attempt. -->
				{{ t('libresign', 'Start another attempt') }}
			</NcButton>
		</div>
		<NcButton
			v-if="!needsCode && (session || mustCheckStatus || signingUnconfirmed)"
			:disabled="busy"
			@click="checkStatus">
			<!-- TRANSLATORS Button that reads the signature state again without signing. -->
			{{ t('libresign', 'Check status') }}
		</NcButton>
		<NcNoteCard v-if="errorMessage" type="error" role="alert">
			{{ errorMessage }}
		</NcNoteCard>
	</section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'

import { useLatestOperation } from '../../../composables/useLatestOperation.ts'
import { newRandomId } from '../../../utils/randomId.ts'
import {
	continueExternalSigning,
	discoverExternalSigning,
	mayContinueExternalSigning,
	startExternalSigning,
	statusExternalSigning,
} from '../../../services/externalSigning.ts'
import type {
	ExternalSigningCredential,
	ExternalSigningElements,
	ExternalSigningIdentity,
	ExternalSigningIntegration,
	ExternalSigningSession,
} from '../../../services/externalSigning.ts'

const props = withDefaults(defineProps<{
	identity: ExternalSigningIdentity
	active: boolean
	heldBySubmission?: boolean
	elements?: ExternalSigningElements
	needsDrawing?: boolean
}>(), {
	heldBySubmission: false,
	elements: () => [],
	needsDrawing: false,
})

const emit = defineEmits<{
	(event: 'offered', offered: boolean): void
	(event: 'submission-lock', locked: boolean): void
	(event: 'drawing-lock', locked: boolean): void
	(event: 'signed', payload: { signRequestUuid: string }): void
	(event: 'code-required'): void
	(event: 'code-rejected'): void
}>()

type SigningAction = 'load' | 'credentials' | 'prepare' | 'sign' | 'status'

const SUBMITTED_STATES = ['interaction_required', 'authorization_pending', 'signing_pending', 'uncertain', 'signature_received', 'completing', 'failed']

const { busy, busyAction, invalidate, run } = useLatestOperation<SigningAction>()
const integrations = ref<ExternalSigningIntegration[]>([])
const selectedIntegrationId = ref('')
const credentials = ref<ExternalSigningCredential[]>([])
const credentialsLoaded = ref(false)
const selectedCredentialId = ref('')
const session = ref<ExternalSigningSession | null>(null)
const errorMessage = ref('')
const mustCheckStatus = ref(props.heldBySubmission)
const signingUnconfirmed = ref(props.heldBySubmission)
const loadThrottled = ref(false)
let attemptId = ''
let holdsRaised = 0
let holdsRaisedBeforeAction = 0
let signedAnnounced = false
let unmounted = false
let loaded = false

const needsCode = computed(() => props.identity.method !== 'clickToSign' && props.identity.token === '')

const selectedCredential = computed(() => credentials.value.find(credential => credential.id === selectedCredentialId.value))
const currentIntegration = computed(() => integrations.value.find(integration => integration.id === (session.value?.integrationId ?? selectedIntegrationId.value)))
const mayContinue = computed(() => session.value !== null && mayContinueExternalSigning(session.value.status))
const signatureReceived = computed(() => session.value !== null && ['signature_received', 'completing'].includes(session.value.status))
const locked = computed(() => signingUnconfirmed.value || (session.value !== null && SUBMITTED_STATES.includes(session.value.status)))

const awaitingDrawing = computed(() => props.needsDrawing && session.value === null && !signingUnconfirmed.value)
const drawingLocked = computed(() => busyAction.value === 'prepare'
	|| signingUnconfirmed.value
	|| mustCheckStatus.value
	|| (session.value !== null && !['expired', 'rejected'].includes(session.value.status)))

watch(drawingLocked, value => emit('drawing-lock', value), { immediate: true })
watch(locked, value => emit('submission-lock', value), { immediate: true })
watch(() => props.heldBySubmission, (held) => {
	if (held) {
		holdsRaised++
	}
	if (held && !signingUnconfirmed.value) {
		signingUnconfirmed.value = true
		mustCheckStatus.value = true
		emit('offered', true)
	}
})

// The certificates belong to the signing service they were listed for.
watch(selectedIntegrationId, () => {
	credentials.value = []
	credentialsLoaded.value = false
	selectedCredentialId.value = ''
}, { flush: 'sync' })

const busyMessage = computed(() => {
	switch (busyAction.value) {
	case 'credentials': return t('libresign', 'Loading your certificates…')
	case 'prepare': return t('libresign', 'Getting your document ready…')
	case 'sign': return t('libresign', 'Contacting your signing service…')
	case 'status': return t('libresign', 'Checking the signature status…')
	default: return ''
	}
})

const statusMessage = computed(() => {
	switch (session.value?.status) {
	// TRANSLATORS Signature state: the prepared document can be sent to the signing service.
	case 'preparing': case 'ready_to_sign': return t('libresign', 'Ready for you to sign')
	// TRANSLATORS Signature state: the signing service waits for an action of the signer.
	case 'interaction_required': return t('libresign', 'Waiting for an action at your signing service')
	// TRANSLATORS Signature state: the signing service waits for the signer to approve the signature.
	case 'authorization_pending': return t('libresign', 'Waiting for your approval')
	// TRANSLATORS Signature state: the document was sent to the signing service and the result is not known yet.
	case 'signing_pending': return t('libresign', 'Your signature is being processed')
	// TRANSLATORS Signature state: the signature arrived and the signed PDF is being checked.
	case 'signature_received': return t('libresign', 'Checking your signed document')
	// TRANSLATORS Signature state: the signed PDF is being saved.
	case 'completing': return t('libresign', 'Saving your signed document')
	// TRANSLATORS Signature state: the signed document was saved.
	case 'completed': return t('libresign', 'Document signed successfully')
	// TRANSLATORS Signature state: the signing service may have signed, so the document must not be sent again.
	case 'uncertain': return t('libresign', 'We could not confirm the result')
	// TRANSLATORS Signature state: the signing service refused the signature.
	case 'rejected': return t('libresign', 'Signature was not approved')
	// TRANSLATORS Signature state: the prepared signature is no longer valid.
	case 'expired': return t('libresign', 'Your signing session expired')
	// TRANSLATORS Signature state: the signature could not be completed.
	case 'failed': return t('libresign', 'Could not complete the signature')
	default: return t('libresign', 'Signature status unavailable')
	}
})

const stateGuidance = computed(() => {
	switch (session.value?.status) {
	// TRANSLATORS The document may already be signed by the signing service, so signing again would be unsafe.
	case 'uncertain': return t('libresign', 'We could not confirm whether this document was signed. Do not sign it again. Check the status or contact the person who sent it.')
	// TRANSLATORS The signing service asks the signer to do something outside LibreSign.
	case 'interaction_required': return t('libresign', 'Your signing service needs an action from you. Complete it there, then return here and check the status.')
	// TRANSLATORS The signer must approve the signature at the signing service.
	case 'authorization_pending': return t('libresign', 'If your signing service asks for approval, complete it there. Then return here and check the status. Do not start another signature.')
	// TRANSLATORS The signing service is still working; a second signature would be unsafe.
	case 'signing_pending': return t('libresign', 'Your signing service is processing the document. Check its status here; do not start another signature.')
	// TRANSLATORS The signature failed after the document was sent to the signing service.
	case 'failed': return t('libresign', 'Contact the person who sent the document for help.')
	default: return ''
	}
})

const continueLabel = computed(() => signatureReceived.value
	// TRANSLATORS Button that saves the signed document after the signature was already received; nothing is signed again.
	? t('libresign', 'Finish signing')
	// TRANSLATORS Button that sends the prepared document to the signing service.
	: t('libresign', 'Sign this document'))

function formatDate(value: string): string {
	const date = new Date(value)
	return Number.isNaN(date.getTime())
		? value
		: new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: 'UTC' }).format(date)
}

function execute<T>(action: SigningAction, work: () => Promise<T>, onSuccess: (result: T) => void): Promise<void> {
	return run(action, () => {
		errorMessage.value = ''
		holdsRaisedBeforeAction = holdsRaised
		return work()
	}, onSuccess, error => handleError(action, error))
}

function isInvalidCode(error: unknown): boolean {
	const response = (error as { response?: { status?: number, data?: { ocs?: { data?: { error?: string } } } } } | null)?.response
	return response?.status === 403 && response.data?.ocs?.data?.error === 'external_signing_invalid_code'
}

function visibleSignatureChangedMessage(): string {
	// TRANSLATORS The person who sent the document added, moved or removed the place of the visible signature after the signer opened the page. The signature was not requested yet.
	return t('libresign', 'The place of your visible signature in this document has changed. Reload the page and try again. Nothing was signed.')
}

function preparationRefusalMessage(error: string | undefined): string {
	switch (error) {
	case 'external_signing_preparation_too_large':
		return props.elements.length > 0
			// TRANSLATORS The PDF plus the image of the visible signature exceed what external signing accepts. The signature was not requested yet.
			? t('libresign', 'This document and your signature image are too large together. Use a simpler signature image or ask the sender for a smaller PDF. Nothing was signed.')
			// TRANSLATORS The PDF is larger than what external signing accepts.
			: t('libresign', 'This document is too large for this signing service. Ask the sender for a smaller PDF.')
	case 'external_signing_visible_signature_missing':
		return props.elements.length > 0
			// TRANSLATORS The image the signer drew or uploaded as visible signature is no longer available. The signature was not requested yet.
			? t('libresign', 'Your signature image could not be read. Edit your signature and try again. Nothing was signed.')
			: visibleSignatureChangedMessage()
	case 'external_signing_visible_signature_outdated':
		return visibleSignatureChangedMessage()
	case 'external_signing_stamp_text_unsupported':
		// TRANSLATORS The font of the visible signature has no characters for the name of the signer, for example in Japanese. The signature was not requested yet.
		return t('libresign', 'The visible signature cannot show some characters of your name. Contact the person who sent the document. Nothing was signed.')
	case 'external_signing_stamp_unusable':
		// TRANSLATORS LibreSign could not generate the visible signature because of a server configuration problem. The signature was not requested yet.
		return t('libresign', 'The visible signature could not be created. Contact the person who sent the document. Nothing was signed.')
	case 'external_signing_footer_failed':
		// TRANSLATORS LibreSign could not add the footer (validation link and QR code) printed on the pages of the PDF. The signature was not requested yet.
		return t('libresign', 'The footer of this document could not be created. Contact the person who sent the document. Nothing was signed.')
	case 'external_signing_timestamp_not_ready':
		// TRANSLATORS The document needs a certified date and time (timestamp authority), but that service is not reachable. The signature was not requested yet.
		return t('libresign', 'The date and time service required for this document is not available. Try again later. Nothing was signed.')
	case 'external_signing_timestamp_unsupported':
		// TRANSLATORS The internal structure of this PDF does not allow adding the certified date and time (timestamp). The signature was not requested yet.
		return t('libresign', 'This document cannot receive the required date and time stamp. Ask the sender for another PDF. Nothing was signed.')
	default:
		return ''
	}
}

function handleError(action: SigningAction, error: unknown) {
	if (isInvalidCode(error)) {
		if (action === 'load') {
			loaded = false
		}
		if (action === 'prepare') {
			mustCheckStatus.value = true
		}
		// TRANSLATORS The verification code was wrong or was replaced by a newer one.
		errorMessage.value = t('libresign', 'This code is not valid. Confirm your identity again.')
		emit('code-rejected')
		return
	}
	const response = (error as { response?: { status?: number, data?: { ocs?: { data?: { error?: string } } } } } | null)?.response
	if (action === 'load' && response?.status === 429) {
		loaded = false
		loadThrottled.value = true
		emit('offered', true)
		// TRANSLATORS Too many signing requests in a short time.
		errorMessage.value = t('libresign', 'Too many attempts. Try again later.')
		return
	}
	if (action === 'load') {
		emit('offered', signingUnconfirmed.value)
		if (signingUnconfirmed.value) {
			reportUnreadStatus()
		}
		return
	}
	if (action === 'prepare') {
		mustCheckStatus.value = true
	}
	const refusal = preparationRefusalMessage(response?.data?.ocs?.data?.error)
	if ((action === 'prepare' || action === 'sign') && refusal !== '') {
		mustCheckStatus.value = holdsRaised !== holdsRaisedBeforeAction
		signingUnconfirmed.value = holdsRaised !== holdsRaisedBeforeAction
		errorMessage.value = refusal
		return
	}
	if (action === 'sign' && session.value !== null && response?.status === 503
		&& response.data?.ocs?.data?.error === 'external_signing_timestamp_unavailable') {
		signingUnconfirmed.value = false
		session.value = { ...session.value, status: 'signature_received' }
		// TRANSLATORS The signature arrived, but the service that certifies the date and time of the signature (timestamp authority) did not answer, so the document was not saved yet.
		errorMessage.value = t('libresign', 'Your signature was received, but the date and time service is not responding. Try again in a few minutes. You do not need to sign again.')
		return
	}
	switch (response?.status) {
	case 403:
		// TRANSLATORS The server no longer allows this signer to use a signing service for this document.
		errorMessage.value = t('libresign', 'You can no longer sign this document with a signing service. Reload the page.')
		return
	case 404:
		// TRANSLATORS Signing with a signing service was turned off or the request no longer exists.
		errorMessage.value = t('libresign', 'Signing with a signing service is not available right now.')
		return
	case 409:
		// TRANSLATORS The document or the signing request changed; the signer must check before continuing.
		errorMessage.value = t('libresign', 'This document or signing request has changed. Check its status before continuing.')
		return
	case 429:
		// TRANSLATORS Too many signing requests in a short time.
		errorMessage.value = t('libresign', 'Too many attempts. Try again later.')
		return
	}
	switch (action) {
	case 'credentials':
		// TRANSLATORS The certificates of the signing service could not be loaded.
		errorMessage.value = t('libresign', 'Could not load your certificates. Check your connection and try again.')
		return
	case 'prepare':
		// TRANSLATORS The preparation may have been created, so the signer must check before trying again.
		errorMessage.value = t('libresign', 'We could not confirm whether the document is ready. Check its status before trying again.')
		return
	case 'sign':
		// TRANSLATORS The signing service may have signed even though no answer arrived.
		errorMessage.value = t('libresign', 'We could not confirm whether the document was signed. Check its status before trying again.')
		return
	default:
		reportUnreadStatus()
	}
}

function reportUnreadStatus() {
	// TRANSLATORS The signature state could not be read.
	errorMessage.value = t('libresign', 'Could not check the signature status. Try again.')
}

function applySession(result: ExternalSigningSession | null) {
	session.value = result
	if (result === null) {
		return
	}
	selectedIntegrationId.value = result.integrationId
	if (result.status === 'completed' && !signedAnnounced) {
		signedAnnounced = true
		emit('signed', { signRequestUuid: props.identity.uuid })
	}
}

async function restoreSession() {
	const holdsRaisedBeforeReading = holdsRaised
	try {
		const restored = await statusExternalSigning(props.identity)
		if (restored === null && holdsRaised === holdsRaisedBeforeReading) {
			signingUnconfirmed.value = false
			mustCheckStatus.value = false
		}
		return { restored, statusRead: true }
	} catch (error) {
		const statusCode = (error as { response?: { status?: number } } | null)?.response?.status
		if (statusCode === 403 || statusCode === 404 || statusCode === 429) {
			throw error
		}
		signingUnconfirmed.value = true
		mustCheckStatus.value = true
		return { restored: null, statusRead: false }
	}
}

async function load() {
	loaded = true
	loadThrottled.value = false
	const holdsRaisedBeforeLoading = holdsRaised
	await execute('load', async () => {
		const { restored, statusRead } = await restoreSession()
		const overview = await discoverExternalSigning(props.identity).catch((error: unknown) => {
			if (restored === null) {
				throw error
			}
			return { integrations: [], credentials: [] }
		})
		return { restored, statusRead, overview }
	}, ({ restored, statusRead, overview }) => {
		integrations.value = overview.integrations
		applySession(restored)
		if (restored !== null && holdsRaised === holdsRaisedBeforeLoading) {
			// Release the hold only once the session that now holds the signer is applied
			signingUnconfirmed.value = false
			mustCheckStatus.value = false
		}
		if (restored === null && overview.integrations.length === 1) {
			selectedIntegrationId.value = overview.integrations[0].id
		}
		if (!statusRead) {
			reportUnreadStatus()
		}
		emit('offered', signingUnconfirmed.value || restored !== null || overview.integrations.length > 0)
	})
	loadCredentialsWhenShown()
}

function loadCredentialsWhenShown() {
	if (props.active && !awaitingDrawing.value && !needsCode.value && session.value === null && !signingUnconfirmed.value && selectedIntegrationId.value && !credentialsLoaded.value) {
		void loadCredentials()
	}
}

function chooseIntegration(integrationId: string) {
	if (busy.value || !integrations.value.some(integration => integration.id === integrationId)) {
		return
	}
	selectedIntegrationId.value = integrationId
	void loadCredentials()
}

function loadCredentials() {
	const integrationId = selectedIntegrationId.value
	credentials.value = []
	credentialsLoaded.value = false
	selectedCredentialId.value = ''
	return execute('credentials', () => discoverExternalSigning(props.identity, integrationId), (result) => {
		if (integrationId !== selectedIntegrationId.value) {
			return
		}
		credentials.value = result.credentials
		credentialsLoaded.value = true
		selectedCredentialId.value = result.credentials.length === 1 ? result.credentials[0].id : ''
	})
}

function prepare() {
	if (session.value || mustCheckStatus.value || signingUnconfirmed.value || !selectedCredential.value) {
		return
	}
	attemptId ||= newRandomId()
	const integrationId = selectedIntegrationId.value
	const credentialId = selectedCredentialId.value
	return execute('prepare', () => startExternalSigning(props.identity, integrationId, credentialId, attemptId, props.elements), applySession)
}

function sign() {
	if (!session.value || !mayContinue.value || signingUnconfirmed.value) {
		return
	}
	const sessionId = session.value.id
	signingUnconfirmed.value = true
	return execute('sign', () => continueExternalSigning(props.identity, sessionId), (result) => {
		signingUnconfirmed.value = false
		applySession(result.session)
	})
}

function selectOfferedIntegration() {
	if (!integrations.value.some(integration => integration.id === selectedIntegrationId.value)) {
		selectedIntegrationId.value = integrations.value.length === 1 ? integrations.value[0].id : ''
	}
}

async function listIntegrationsAgain() {
	await execute('credentials', () => discoverExternalSigning(props.identity), (overview) => {
		integrations.value = overview.integrations
		// A hold raised while the services were being listed still keeps the signer on this path.
		emit('offered', signingUnconfirmed.value || overview.integrations.length > 0)
	})
}

async function checkStatus() {
	const reference = session.value ? { sessionId: session.value.id } : (attemptId ? { attemptId } : undefined)
	let statusRead = false
	const holdsRaisedBeforeReading = holdsRaised
	await execute('status', async () => {
		const first = await statusExternalSigning(props.identity, reference)
		// A session read by reference keeps its last state even after the backend released the
		// signer, so the current session is the authority when the reference gives nothing or failed.
		const askCurrent = reference !== undefined && (first === null || first.status === 'failed')
		let current = first
		if (askCurrent) {
			current = await statusExternalSigning(props.identity)
		} else if (first !== null && first.status !== 'completed' && !SUBMITTED_STATES.includes(first.status)) {
			// A session read by reference may have been replaced by one another tab submitted since.
			current = (await statusExternalSigning(props.identity)) ?? first
		}
		return { current, askCurrent, released: first?.status === 'failed' && current === null }
	}, ({ current, askCurrent, released }) => {
		statusRead = true
		const releasesTheSigner = holdsRaised === holdsRaisedBeforeReading
		if (releasesTheSigner) {
			signingUnconfirmed.value = false
			mustCheckStatus.value = false
		}
		if (released) {
			attemptId = ''
		}
		if (askCurrent || current !== null || session.value === null) {
			applySession(current)
		}
		if (session.value === null) {
			selectOfferedIntegration()
		}
		// Without a session or a known service, the listing that follows says whether one is offered.
		if (releasesTheSigner && (session.value !== null || integrations.value.length > 0)) {
			emit('offered', true)
		}
	})
	if (!statusRead || unmounted) {
		return
	}
	// While the signer is still held, only the status can say what to do next.
	if (!signingUnconfirmed.value && session.value === null && !needsCode.value) {
		// The services offered before may have been withdrawn or replaced meanwhile.
		await listIntegrationsAgain()
		if (unmounted) {
			return
		}
		selectOfferedIntegration()
		mustCheckStatus.value = signingUnconfirmed.value || (integrations.value.length === 0 && errorMessage.value !== '')
	}
	loadCredentialsWhenShown()
}

async function startAnotherAttempt() {
	if (!session.value || !['expired', 'rejected'].includes(session.value.status) || signingUnconfirmed.value) {
		return
	}
	attemptId = ''
	session.value = null
	mustCheckStatus.value = false
	if (integrations.value.length === 0) {
		await listIntegrationsAgain()
	}
	selectOfferedIntegration()
	if (selectedIntegrationId.value) {
		return loadCredentials()
	}
	// Nothing to retry with (listing failed or empty): keep a way to read the state again.
	mustCheckStatus.value = signingUnconfirmed.value || integrations.value.length === 0
}

watch([() => props.active, awaitingDrawing], loadCredentialsWhenShown)
watch(needsCode, (missing) => {
	if (missing) {
		return
	}
	if (!loaded || session.value === null) {
		void load()
		return
	}
	errorMessage.value = ''
})
onMounted(() => {
	if (!needsCode.value) {
		void load()
	}
})
onBeforeUnmount(() => {
	unmounted = true
	invalidate()
})
</script>

<style scoped lang="scss">
.external-signing {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 12px;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	min-width: 0;

	&__field,
	&__identity,
	&__status {
		display: flex;
		flex-direction: column;
		gap: 6px;
		min-width: 0;
	}

	&__fingerprint {
		overflow-wrap: anywhere;
		font-family: monospace;
	}
}
</style>
