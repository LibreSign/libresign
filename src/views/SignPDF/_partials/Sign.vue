<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="document-sign">
		<div class="sign-elements">
			<Signatures v-if="hasSignatures" :locked="externalSigningActive && externalDrawingLocked" />
		</div>
		<div v-if="!loading" class="button-wrapper">
			<!-- TRANSLATORS Heading for a reviewer signing a submitted document to record organizational approval. -->
			<NcNoteCard
				v-if="showApprovalGuidance"
				:heading="t('libresign', 'Document approval')"
				type="info">
				<!-- TRANSLATORS Explanation for a reviewer signing a submitted document to record approval. The review procedure is set by the organization. -->
				{{ t('libresign', 'Review the identification document uploaded by the signer according to the procedure defined by your organization. Signing records your approval. Once all required identification documents are approved, the signer can continue the signing process, subject to other requirements.') }}
			</NcNoteCard>
			<NcCheckboxRadioSwitch
				v-if="signatureElementsStore.emailSigner && hasSignatures && hasVisibleSignatureField && !externalSigningActive"
				v-model="rememberSignature">
				<!-- TRANSLATORS Opt-in to remember an external email signer's visible signature after confirmed signing. -->
				{{ t('libresign', 'Save my signature for future documents') }}
			</NcCheckboxRadioSwitch>
			<NcNoteCard
				v-if="requiresDeviceGeolocation"
				type="info">
				{{ geolocationRequiredBannerText }}
			</NcNoteCard>
			<NcNoteCard
				v-if="geolocationFailureMessage"
				type="error">
				<p>{{ geolocationFailureMessage }}</p>
				<div class="geolocation-failure-actions">
					<NcButton
						:disabled="loading || collectingGeolocation"
						@click="dismissGeolocationFailure">
						<!-- TRANSLATORS Button that closes the location-required failure state without signing. -->
						{{ t('libresign', 'Cancel') }}
					</NcButton>
					<NcButton
						class="geolocation-retry"
						variant="primary"
						:disabled="loading || collectingGeolocation"
						@click="retryGeolocationCollection">
						<!-- TRANSLATORS Button that retries collecting device-reported location after a failure. -->
						{{ t('libresign', 'Try again') }}
					</NcButton>
				</div>
			</NcNoteCard>
			<NcNoteCard
				v-for="(error, index) in signStore.errors"
				:key="index"
				:heading="error.title || ''"
				type="error">
				<NcRichText
					:text="error.message"
					:use-markdown="true" />
			</NcNoteCard>
			<NcNoteCard
				v-if="!isApprovalRoute && !hasVisibleSignatureField && !hasBlockingSignError"
				:heading="t('libresign', 'No visible signature is required')"
				type="info">
				<p>
					<!-- TRANSLATORS Informational message shown when the current signer has no visible signature field in the document. -->
					{{ t('libresign', 'Your digital signature will still be added to the PDF and can be validated after signing.') }}
				</p>
			</NcNoteCard>
			<NcRadioGroup
				v-if="externalSigningOffered && !externalSigningRequired"
				:model-value="externalSigningActive ? 'external' : 'libresign'"
				:label="t('libresign', 'Choose how to sign this document')"
				class="signing-path"
				@update:modelValue="chooseSigningPath">
				<NcCheckboxRadioSwitch name="signing-path" value="libresign" :disabled="externalSubmissionLocked">
					<!-- TRANSLATORS Option to sign with the usual LibreSign signing process. -->
					{{ t('libresign', 'Sign with LibreSign') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch name="signing-path" value="external" :disabled="externalSubmissionLocked">
					<!-- TRANSLATORS Option to sign with a certificate kept by a separate signing service. -->
					{{ t('libresign', 'Use a certificate from a signing service') }}
				</NcCheckboxRadioSwitch>
			</NcRadioGroup>
			<template v-if="externalSigningActive" />
			<template v-else-if="externalSigningRequired && awaitingExternalSigningOffer" />
			<NcNoteCard v-else-if="externalSigningRequired" type="warning">
				<!-- TRANSLATORS Shown instead of the usual LibreSign signature when the person who sent the document asked for a signature with a certificate from an external signing service, and no such service is available to this signer now. -->
				{{ t('libresign', 'The person who requested this signature asked you to sign with a certificate from an external signing service, which is not available right now. Contact them to continue.') }}
			</NcNoteCard>
			<DefineSignature
				v-else-if="needCreateSignature"
				:can-use-saved="canUseSavedSignature"
				:disabled="loading"
				@use-saved="useSavedSignature"
				@define="openModal('createSignature')" />
			<div v-else-if="signMethodsStore.needCertificate()">
				<p>
					<!-- TRANSLATORS Warning shown when the signer must upload a certificate before signing the document. -->
					{{ t('libresign', 'You need to upload your certificate to sign the document.') }}
				</p>
				<NcButton
					:wide="true"
					:disabled="loading"
					variant="primary"
					@click="openModal('uploadCertificate')">
					<!-- TRANSLATORS Button label that opens certificate upload for signing. -->
					{{ t('libresign', 'Upload certificate') }}
				</NcButton>
			</div>
			<div v-else-if="signMethodsStore.needCreatePassword()">
				<p>
					{{ passwordSetupInstructionText }}
				</p>
				<NcButton
					:wide="true"
					:disabled="loading"
					variant="primary"
					@click="openModal('createPassword')">
					{{ passwordSetupActionLabel }}
				</NcButton>
			</div>
			<div v-else-if="needIdentificationDocuments" class="no-identification-warning">
				<Documents :sign-request-uuid="signRequestUuid" />
			</div>
			<div v-else-if="hasBlockingSignError" class="sign-blocked-warning">
				<p>
					<!-- TRANSLATORS Shown after a non-retriable certificate validation failure. "Signing is blocked" means the signer cannot continue now and must resolve the certificate issue first. -->
					{{ t('libresign', 'Signing is blocked until the certificate validation issue is resolved.') }}
				</p>
				<NcButton
					:wide="true"
					:disabled="loading"
					@click="clearBlockingSignError">
					<!-- TRANSLATORS Button label that retries the signing flow after clearing a blocking certificate-validation error. -->
					{{ t('libresign', 'Try signing again') }}
				</NcButton>
			</div>
			<NcButton
				v-else-if="ableToSign"
				:wide="true"
				:disabled="loading"
				variant="primary"
				@click="confirmSignDocument">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
				</template>
				{{ signActionLabel }}
			</NcButton>
			<div v-else>
				<p>
					<!-- TRANSLATORS Fallback message shown when the current signer cannot sign the document. -->
					{{ t('libresign', 'Unable to sign.') }}
				</p>
			</div>
			<ExternalSigning
				v-if="externalSigningIdentity"
				:key="externalSigningIdentity.uuid"
				:identity="externalSigningIdentity"
				:active="externalSigningActive"
				:held-by-submission="externalSigningHeld"
				:elements="externalSigningElements"
				:placement="externalPlacement"
				:needs-drawing="externalNeedsDrawing"
				@drawing-lock="externalDrawingLocked = $event"
				@offered="onExternalSigningOffered"
				@submission-lock="onExternalSubmissionLock"
				@signed="onExternalSigned"
				@code-required="externalCodeDialogOpen = true"
				@code-rejected="onExternalSigningCodeRejected">
				<template #drawing>
					<DefineSignature
						:can-use-saved="canUseSavedSignature"
						:disabled="loading"
						@use-saved="useSavedSignature"
						@define="openModal('createSignature')" />
				</template>
			</ExternalSigning>
		</div>
		<NcDialog
			v-if="signMethodsStore.modal.clickToSign"
			:no-close="loading"
			:name="signDocumentDialogTitle"
			size="small"
			dialog-classes="libresign-dialog"
			@closing="signMethodsStore.closeModal('clickToSign')">
			<NcNoteCard
				v-for="(error, index) in signStore.errors"
				:key="index"
				:heading="error.title || ''"
				type="error">
				<NcRichText
					:text="error.message"
					:use-markdown="true" />
			</NcNoteCard>

			<p class="confirmation-text">
				{{ signConfirmationText }}
			</p>

			<template #actions>
				<NcButton
					:disabled="loading"
					@click="signMethodsStore.closeModal('clickToSign')">
					<!-- TRANSLATORS Dialog action button that closes signing confirmation without signing. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="loading"
					@click="signWithClick">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
					</template>
					{{ signActionLabel }}
				</NcButton>
			</template>
		</NcDialog>
		<NcDialog
			v-if="signMethodsStore.modal.password"
			:no-close="loading"
			:name="signDocumentDialogTitle"
			size="small"
			dialog-classes="libresign-dialog"
			@closing="onCloseConfirmPassword">
			<NcNoteCard
				v-for="(error, index) in signStore.errors"
				:key="index"
				:heading="error.title || ''"
				type="error">
				<NcRichText
					:text="error.message"
					:use-markdown="true" />
			</NcNoteCard>

			<p class="confirmation-text">
				{{ signPasswordInstructionText }}
			</p>

			<form @submit.prevent="signWithPassword()">
				<NcPasswordField
					v-model="signPassword"
					:label="signaturePasswordLabel"
					type="password" />
			</form>
			<a id="lost-password" @click="toggleManagePassword">
				<!-- TRANSLATORS Link text that opens the password recovery or management flow for the signing password. -->
				{{ t('libresign', 'Forgot password?') }}
			</a>
			<ManagePassword
				v-if="showManagePassword"
				@certificate:uploaded="onSignatureFileCreated" />
			<template #actions>
				<NcButton
					:disabled="signPassword.length < 3 || loading"
					type="submit"
					variant="primary"
					@click="signWithPassword()">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
					</template>
					{{ signActionLabel }}
				</NcButton>
			</template>
		</NcDialog>
		<Draw
			v-if="signMethodsStore.modal.createSignature"
			:draw-editor="true"
			:text-editor="true"
			:file-editor="true"
			:sign-request-uuid="signRequestUuid"
			type="signature"
			@save="saveSignature"
			@close="signMethodsStore.closeModal('createSignature')" />
		<CreatePassword @password:created="onSignatureFileCreated" />
		<UploadCertificate
			:useModal="true"
			:errors="signStore.errors"
			@certificate:uploaded="onSignatureFileCreated" />
		<ModalVerificationCode
			v-if="signMethodsStore.modal.token"
			mode="token"
			:phone-number="user.settings.phoneNumber"
			@change="signWithTokenCode"
			@update:phone="val => emit('update:phone', val)"
			@close="signMethodsStore.closeModal('token')" />
		<ModalVerificationCode
			v-if="signMethodsStore.modal.emailToken"
			mode="email"
			:approval-context="isApprovalRoute"
			@change="signWithEmailToken"
			@close="signMethodsStore.closeModal('emailToken')" />
		<ModalVerificationCode
			v-if="externalCodeDialogOpen && externalSigningIdentity"
			:mode="externalSigningIdentity.method === 'emailToken' ? 'email' : 'token'"
			purpose="externalSigning"
			:phone-number="user.settings.phoneNumber"
			@confirmed="onExternalSigningCodeConfirmed"
			@update:phone="val => emit('update:phone', val)"
			@close="externalCodeDialogOpen = false" />
		<ModalVerificationCode
			v-if="showSavedSignatureCode"
			mode="email"
			purpose="savedSignature"
			@unlocked="showSavedSignatureCode = false"
			@close="showSavedSignatureCode = false" />
		<NcDialog
			v-if="showGeolocationPrivacyDialog"
			:no-close="collectingGeolocation"
			:name="geolocationPrivacyDialogTitle"
			size="small"
			dialog-classes="libresign-dialog"
			@closing="cancelGeolocationPrivacyDialog">
			<p class="confirmation-text">
				{{ geolocationPrivacyDialogBody }}
			</p>
			<template #actions>
				<NcButton
					:disabled="collectingGeolocation"
					@click="cancelGeolocationPrivacyDialog">
					<!-- TRANSLATORS Dialog action that cancels device location collection and aborts signing. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="collectingGeolocation"
					@click="confirmGeolocationPrivacyDialog">
					<template #icon>
						<NcLoadingIcon v-if="collectingGeolocation" :size="20" />
					</template>
					<!-- TRANSLATORS Dialog action that continues and requests device location from the browser. -->
					{{ t('libresign', 'Continue') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import type { CollectedGeolocation, GeolocationCollectionFailureReason } from '../../../helpers/signerGeolocation.ts'
import type { ExternalSigningIdentity } from '../../../services/externalSigning.ts'
import type {
	SignatureMethodConfig,
	SignResult,
	SignSubmissionAttempt,
	SubmitSignaturePayload,
} from '../../../services/signSubmit.ts'
import type {
	LibresignCapabilities,
	SessionElementRecord,
	SignatureMethodsRecord,
	UserElementRecord,
	VisibleElementRecord,
} from '../../../types/index.ts'
import type { operations } from '../../../types/openapi/openapi.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import Draw from '../../../components/Draw/Draw.vue'
import Documents from '../../../views/Account/partials/Documents.vue'
import Signatures from '../../../views/Account/partials/Signatures.vue'
import CreatePassword from '../../../views/CreatePassword.vue'
import UploadCertificate from '../../../views/UploadCertificate.vue'
import ManagePassword from '../../Account/partials/ManagePassword.vue'
import DefineSignature from './DefineSignature.vue'
import ExternalSigning from './ExternalSigning.vue'
import ModalVerificationCode from './ModalVerificationCode.vue'
import { FILE_STATUS } from '../../../constants.js'
import {
	collectDeviceGeolocation,
	isGeolocationRequired,
	resolveFrozenGeolocationRequirement,
} from '../../../helpers/signerGeolocation.ts'
import { withCollectedDeviceGeolocation } from '../../../helpers/signGeolocationPayload.ts'
import { SignFlowHandler } from '../../../services/SignFlowHandler.ts'
import {
	normalizeDocumentForVisibleElements,
} from '../../../services/signingDocumentAdapter.ts'
import { SigningRequirementValidator } from '../../../services/SigningRequirementValidator.ts'
import {
	buildSubmitSignaturePayload,
	createBaseSubmitSignaturePayload,
	getEnvelopeSubmitRequests,
	resolveSignSubmissionOutcome,
} from '../../../services/signSubmit.ts'
import {
	getCurrentUserSignRequestIds,
	getVisibleElementsFromDocument,
	hasVisibleElementsForCurrentUser,
	idsMatch,
} from '../../../services/visibleElementsService.ts'
import { useIdentificationDocumentStore } from '../../../store/identificationDocument.js'
import { useSidebarStore } from '../../../store/sidebar.js'
import { useSignStore } from '../../../store/sign.js'
import { useSignatureElementsStore } from '../../../store/signatureElements.js'
import { useSignMethodsStore } from '../../../store/signMethods.js'
import { requestedSigningMethod } from '../../../utils/requestedSigningMethod.ts'
import { getSigningRouteUuid } from '../../../utils/signRequestUuid.ts'
import { getCurrentSigner } from '../../../utils/signRequestUuid.ts'
import { isHeldByExternalSigning, NON_RETRIABLE_SIGN_ERROR_CODE, shouldCloseCurrentModalOnSignError } from './signErrorUtils.ts'

type OpenApiAccountMe = operations['account-me']['responses'][200]['content']['application/json']['ocs']['data']
type LibreSignAccountMe = Omit<OpenApiAccountMe, 'settings'> & {
	settings: OpenApiAccountMe['settings'] & {
		phoneNumber: string
	}
}
type LibreSignUserElement = UserElementRecord | SessionElementRecord
type LibreSignVisibleElement = VisibleElementRecord
type OcsResponseData<T> = {
	ocs: {
		data: T
	}
}

defineOptions({
	name: 'Sign',
	methods: {
		// Backward-compatibility shim for legacy tests that invoke Options API methods directly.
		async submitSignature(this: SubmitSignatureCompatContext, methodConfig: SignatureMethodConfig = {}) {
			this.loading = true
			this.signStore.clearSigningErrors()

			try {
				const basePayload = createBaseSubmitSignaturePayload(methodConfig)
				const envelopeRequests = getEnvelopeSubmitRequests({
					document: this.signStore.document,
					basePayload,
					elements: this.elements ?? [],
					canCreateSignature: this.canCreateSignature,
					signatures: this.signatureElementsStore.signs,
				})

				const attempts: SignSubmissionAttempt[] = []

				if (envelopeRequests.length > 0) {
					for (const request of envelopeRequests) {
						const result = await this.signStore.submitSignature(request.payload, request.signRequestUuid, {
							documentId: this.signStore.document.id,
						})
						attempts.push({
							result,
							signRequestUuid: request.signRequestUuid,
						})
					}
				} else {
					const payload = buildSubmitSignaturePayload({
						basePayload,
						elements: this.elements ?? [],
						canCreateSignature: this.canCreateSignature,
						signatures: this.signatureElementsStore.signs,
					})

					const result = await this.signStore.submitSignature(payload, this.signRequestUuid, {
						documentId: this.signStore.document.id,
					})

					attempts.push({
						result,
						signRequestUuid: this.signRequestUuid,
					})
				}

				const outcome = resolveSignSubmissionOutcome(attempts)
				const modalCode = methodConfig.modalCode || methodConfig.method || 'token'

				if (outcome?.type === 'signed') {
					this.actionHandler.closeModal(modalCode)
					this.sidebarStore.hideSidebar()
					this.$emit('signed', outcome.payload)
				} else if (outcome?.type === 'signing-started') {
					this.actionHandler.closeModal(modalCode)
					this.$emit('signing-started', outcome.payload)
				}
			} catch (error: unknown) {
				const signError = typeof error === 'object' && error !== null ? error as SignSubmissionError : {}
				if (signError.type === 'missingCertification') {
					const modalCode = this.signMethodsStore.certificateEngine === 'none'
						? 'uploadCertificate'
						: 'createPassword'
					this.actionHandler.showModal(modalCode)
				}

				if (shouldCloseCurrentModalOnSignError(methodConfig, signError)) {
					this.actionHandler.closeModal(methodConfig.modalCode || methodConfig.method || 'token')
				}

				this.signStore.setSigningErrors(signError.errors || [])
			} finally {
				this.loading = false
			}
		},
	},
})

const emit = defineEmits<{
	(e: 'update:phone', value: string): void
	(e: 'signing-started', payload: { signRequestUuid: string, async: boolean }): void
	(e: 'signed', payload: Record<string, unknown> & { signRequestUuid: string }): void
}>()

type UserInfo = LibreSignAccountMe

type SignError = {
	title?: string
	message: string
	code?: number
}

type TokenMethodKey = 'smsToken' | 'whatsappToken' | 'signalToken' | 'telegramToken' | 'xmppToken'

type SignatureMethodSetting = {
	identifyMethod?: string
	token?: string
	needCode?: boolean
	hasSignatureFile?: boolean
	label?: string
	hashOfIdentifier?: string
	blurredEmail?: string
	hasConfirmCode?: boolean
}

type SignMethodKey = keyof SignatureMethodsRecord | TokenMethodKey

type SignMethodsSettings = Partial<Record<SignMethodKey, SignatureMethodSetting>>

type SignatureProfile = LibreSignUserElement

type SignDocument = NonNullable<ReturnType<typeof useSignStore>['document']>

type SignSubmissionError = {
	type?: string
	errors?: SignError[]
}

type SignStoreContract = ReturnType<typeof useSignStore> & {
	document: SignDocument
	errors: SignError[]
	submitSignature: (
		payload: SubmitSignaturePayload,
		signRequestUuid?: string,
		options?: { documentId?: number },
	) => Promise<SignResult>
	setSigningErrors: (errors: SignError[]) => void
}

type SignMethodsStoreContract = ReturnType<typeof useSignMethodsStore> & {
	settings: SignMethodsSettings
	certificateEngine: string
}

type SignatureElementsStoreContract = ReturnType<typeof useSignatureElementsStore> & {
	signs: Record<string, SignatureProfile>
	signRequestUuid: string
	success: string
	error: string
	emailSigner: { confirmMethod: string } | null
	useSavedSignature: (token?: string) => Promise<boolean>
}

type SidebarStoreContract = ReturnType<typeof useSidebarStore>

type IdentificationDocumentStoreContract = ReturnType<typeof useIdentificationDocumentStore>

type SubmitSignatureCompatContext = {
	loading: boolean
	signStore: SignStoreContract
	canCreateSignature: boolean
	elements: LibreSignVisibleElement[]
	signatureElementsStore: SignatureElementsStoreContract
	signRequestUuid: string
	actionHandler: SignFlowHandler
	sidebarStore: SidebarStoreContract
	signMethodsStore: SignMethodsStoreContract
	$emit: (event: string, payload: unknown) => void
}

function isSignSubmissionError(error: unknown): error is SignSubmissionError {
	return typeof error === 'object' && error !== null
}

function getSignatureMethodSetting(
	settings: SignMethodsSettings,
	method: SignMethodKey,
): SignatureMethodSetting | undefined {
	return settings[method]
}

// TRANSLATORS Field label for the password input used to unlock the signer certificate or signing credential.
const signaturePasswordLabel = t('libresign', 'Signature password')

const route = useRoute()
const isApprovalRoute = computed(() => route.name === 'IdDocsApprove')
const signActionLabel = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Action to sign a reviewed document and record its approval by the authorized reviewer.
		return t('libresign', 'Sign and approve document')
	}
	// TRANSLATORS Action to digitally sign a document as an ordinary signer, without approving a submitted document.
	return t('libresign', 'Sign document')
})
const signDocumentDialogTitle = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Title of the dialog used by a reviewer who is approving a submitted document.
		return t('libresign', 'Document approval')
	}
	// TRANSLATORS Title of the confirmation dialog shown during ordinary document signing.
	return t('libresign', 'Sign document')
})
const passwordSetupInstructionText = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Asks a reviewer to create their own signature password before approving a submitted document.
		return t('libresign', 'Define your signature password before approving this document.')
	}
	// TRANSLATORS Asks an ordinary signer to create a password before signing a document.
	return t('libresign', 'Please define your sign password')
})
const passwordSetupActionLabel = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Action to set up a signature password, then digitally sign a submitted document to record approval.
		return t('libresign', 'Define a password and sign to approve')
	}
	// TRANSLATORS Action to create a signature password and then sign a document as an ordinary signer.
	return t('libresign', 'Define a password and sign the document.')
})
const signConfirmationText = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Confirms the reviewer has examined the submitted document and wants to sign it to record approval.
		return t('libresign', 'Confirm that you have reviewed this document and want to sign it to record your approval.')
	}
	// TRANSLATORS Confirmation prompt for an ordinary signer before applying a digital signature.
	return t('libresign', 'Confirm that you want to sign this document.')
})
const signPasswordInstructionText = computed(() => {
	if (isApprovalRoute.value) {
		// TRANSLATORS Asks the reviewer for their signature password to record approval of a submitted document.
		return t('libresign', 'Enter your signature password to sign and approve the document.')
	}
	// TRANSLATORS Asks an ordinary signer for their signature password to sign the current document.
	return t('libresign', 'Enter your signature password to sign the document.')
})
const signStore = useSignStore() as SignStoreContract
const signMethodsStore = useSignMethodsStore() as SignMethodsStoreContract
const signatureElementsStore = useSignatureElementsStore() as SignatureElementsStoreContract
const sidebarStore = useSidebarStore() as SidebarStoreContract
const identificationDocumentStore = useIdentificationDocumentStore() as IdentificationDocumentStoreContract

const loading = ref(true)
const user = ref<UserInfo>({
	account: { uid: '', emailAddress: '', displayName: '' },
	settings: { canRequestSign: false, hasSignatureFile: false, phoneNumber: '' },
})
const signPassword = ref('')
const showManagePassword = ref(false)
const showGeolocationPrivacyDialog = ref(false)
const collectingGeolocation = ref(false)
const geolocationFailureReason = ref<GeolocationCollectionFailureReason | null>(null)
const pendingSignMethodConfig = ref<SignatureMethodConfig | null>(null)
const collectedGeolocation = ref<CollectedGeolocation | null>(null)
let unwatchPendingAction: null | (() => void) = null
let requirementValidator: SigningRequirementValidator | null = null
let actionHandler: SignFlowHandler | null = null
const currentDocument = computed<SignDocument>(() => signStore.document)
const showApprovalGuidance = computed(() => isApprovalRoute.value
	&& (currentDocument.value?.status === FILE_STATUS.ABLE_TO_SIGN
		|| currentDocument.value?.status === FILE_STATUS.PARTIAL_SIGNED))
const visibleElementsDocument = computed(() => normalizeDocumentForVisibleElements(currentDocument.value))
const currentUserSignRequestIds = computed(() => new Set(getCurrentUserSignRequestIds(visibleElementsDocument.value)))

const routeSignRequestUuid = computed(() => {
	const uuid = route.params.uuid
	if (typeof uuid === 'string') {
		return uuid
	}
	return Array.isArray(uuid) ? uuid[0] ?? '' : ''
})
const signRequestUuid = computed(() => {
	const fallbackUuid = loadState('libresign', 'sign_request_uuid', '')
	return String(getSigningRouteUuid(signStore.document, fallbackUuid, routeSignRequestUuid.value) || '')
})
const currentSignerGeolocationRequirement = computed(() => resolveFrozenGeolocationRequirement(signStore.document, {
	signRequestUuid: signRequestUuid.value || routeSignRequestUuid.value,
}))
const requiresDeviceGeolocation = computed(() => isGeolocationRequired(currentSignerGeolocationRequirement.value))
// TRANSLATORS Early notice shown on the signing screen when device-reported location is mandatory.
const geolocationRequiredBannerText = t('libresign', 'Device-reported location is required to sign this document.')
// TRANSLATORS Dialog title before requesting browser geolocation permission for signing.
const geolocationPrivacyDialogTitle = t('libresign', 'Device-reported location required')
// TRANSLATORS Privacy explanation shown before the browser asks for location permission.
const geolocationPrivacyDialogBody = t('libresign', 'LibreSign will request your device-reported location and store it as signing metadata. Providing location is required to complete this signature.')

const geolocationFailureMessage = computed(() => {
	switch (geolocationFailureReason.value) {
	case 'permission_denied':
		// TRANSLATORS Error when the browser denied location permission and location is required to sign.
		return t('libresign', 'Location permission was denied. Device-reported location is required to sign this document.')
	case 'position_unavailable':
		// TRANSLATORS Error when the device cannot determine its location and location is required to sign.
		return t('libresign', 'Your device-reported location is unavailable. Device-reported location is required to sign this document.')
	case 'timeout':
		// TRANSLATORS Error when location collection timed out and location is required to sign.
		return t('libresign', 'Getting your device-reported location timed out. Device-reported location is required to sign this document.')
	case 'unsupported':
		// TRANSLATORS Error when the browser cannot provide geolocation and location is required to sign.
		return t('libresign', 'This browser cannot provide device-reported location. Device-reported location is required to sign this document.')
	case 'unknown':
		// TRANSLATORS Generic error when location collection failed and location is required to sign.
		return t('libresign', 'Could not get your device-reported location. Device-reported location is required to sign this document.')
	default:
		return ''
	}
})

const elements = computed(() => {
	const signRequestIds = currentUserSignRequestIds.value
	if (signRequestIds.size === 0) {
		return []
	}

	return getVisibleElementsFromDocument(visibleElementsDocument.value)
		.filter((row) => {
			// Access signatureElementsStore.signs[row.type] directly to ensure reactivity
			if (!row.type || row.signRequestId === undefined) {
				return false
			}
			const signatureData = signatureElementsStore.signs[row.type]
			const hasSignature = Boolean(signatureData?.createdAt)
			return hasSignature && signRequestIds.has(row.signRequestId)
		})
})

const hasSignatures = computed(() => elements.value.length > 0)
const canCreateSignature = computed(() => {
	const capabilities = getCapabilities() as LibresignCapabilities
	return capabilities.libresign?.config['sign-elements']['can-create-signature'] === true
})
const needCreateSignature = computed(() => {
	if (!canCreateSignature.value || hasSignatures.value) {
		return false
	}
	return hasVisibleElementsForCurrentUser(visibleElementsDocument.value)
})
const showSavedSignatureCode = ref(false)
const rememberSignature = ref(false)
const canUseSavedSignature = computed(() => needCreateSignature.value && Boolean(signatureElementsStore.emailSigner))
const hasVisibleSignatureField = computed(() => hasVisibleElementsForCurrentUser(visibleElementsDocument.value))
const needIdentificationDocuments = computed(() => identificationDocumentStore.showDocumentsComponent())
const ableToSign = computed(() => signStore.ableToSign)
const experimentalFeaturesEnabled = loadState<boolean>('libresign', 'experimental_features', false)
const externalSigningOffered = ref(false)
const externalSigningChosen = ref(false)
const externalSubmissionLocked = ref(false)
const externalDrawingLocked = ref(false)
const externalSigningCode = ref('')
const externalCodeDialogOpen = ref(false)
const CODE_SIGNATURE_METHODS: SignMethodKey[] = ['emailToken', 'smsToken', 'whatsappToken', 'signalToken', 'telegramToken', 'xmppToken']
// The account may hold more than one invitation; the external signature is for the one the link opens.
const currentSigner = computed(() => getCurrentSigner({
	signers: signStore.document?.signers?.filter((signer) => signer.sign_request_uuid === routeSignRequestUuid.value),
}) ?? getCurrentSigner(signStore.document))
const externalSignRequestUuid = computed(() => String(currentSigner.value?.sign_request_uuid || signRequestUuid.value))
const currentSignerAccount = computed(() => {
	return currentSigner.value?.identifyMethods?.find((identifyMethod) => identifyMethod.method === 'account')?.value ?? ''
})
const nativeSigningRefusedForExternalSigning = ref(false)
const pageHoldReleased = ref(false)
const externalSigningHeld = computed(() => (currentSigner.value?.externalSigning?.unresolved === true && !pageHoldReleased.value)
	|| nativeSigningRefusedForExternalSigning.value)
const codeSigningIdentity = computed(() => {
	if (!currentSigner.value?.externalSigning?.offered && !externalSigningHeld.value) {
		return null
	}
	const method = CODE_SIGNATURE_METHODS.find((candidate) => Object.hasOwn(signMethodsStore.settings, candidate))
	const identifyMethod = method ? getSignatureMethodSetting(signMethodsStore.settings, method)?.identifyMethod : undefined
	const identifyValue = currentSigner.value?.identifyMethods?.find((bound) => bound.method === identifyMethod)?.value ?? ''
	return method && identifyValue !== '' ? { method, identifyValue } : null
})
const externalSigningIdentity = computed<ExternalSigningIdentity | null>(() => {
	if (!experimentalFeaturesEnabled || isApprovalRoute.value || externalSignRequestUuid.value === '' || !ableToSign.value) {
		return null
	}
	const accountUid = currentSignerAccount.value
	if (accountUid !== '' && Object.hasOwn(signMethodsStore.settings, 'clickToSign')) {
		return { uuid: externalSignRequestUuid.value, method: 'clickToSign', identifyValue: accountUid, token: '' }
	}
	const codeSigner = codeSigningIdentity.value
	return codeSigner ? { uuid: externalSignRequestUuid.value, ...codeSigner, token: externalSigningCode.value } : null
})
const externalSigningOfferAnswered = ref(false)
const awaitingExternalSigningOffer = computed(() => currentSigner.value?.externalSigning?.offered === true
	&& externalSigningIdentity.value !== null
	&& !externalSigningOfferAnswered.value)
const externalSigningRequired = computed(() => requestedSigningMethod(currentSigner.value?.metadata?.signingMethodRequirement) === 'external_certificate')
const externalSigningActive = computed(() => externalSubmissionLocked.value
	|| (externalSigningOffered.value && (externalSigningChosen.value || externalSigningRequired.value)))

// The external signature belongs to one sign request, even when the account has other invitations in the document.
const belongsToCurrentSigner = (signRequestId: unknown) => currentSigner.value?.signRequestId !== undefined
	&& idsMatch(signRequestId, currentSigner.value.signRequestId)
const externalPlacement = computed(() => {
	const field = getVisibleElementsFromDocument(visibleElementsDocument.value)
		.find((row) => belongsToCurrentSigner(row.signRequestId))
	if (!field) {
		return ''
	}
	const { page, llx, lly, urx, ury } = field.coordinates
	return [field.elementId, page, llx, lly, urx, ury].join(':')
})
const externalSigningElements = computed(() => buildSubmitSignaturePayload({
	basePayload: {},
	elements: elements.value.filter((row) => belongsToCurrentSigner(row.signRequestId)),
	canCreateSignature: canCreateSignature.value,
	signatures: signatureElementsStore.signs,
}).elements ?? [])
// A drawing for the field of another invitation does not fill the one being signed.
const externalNeedsDrawing = computed(() => canCreateSignature.value
	&& externalPlacement.value !== ''
	&& externalSigningElements.value.length === 0)

watch(externalSubmissionLocked, (locked) => {
	if (locked) {
		// A lock restored on load must keep the panel open after it is released.
		externalSigningChosen.value = true
		Object.keys(signMethodsStore.modal || {}).forEach((key) => {
			signMethodsStore.closeModal(key)
		})
	}
})

watch(signRequestUuid, () => {
	nativeSigningRefusedForExternalSigning.value = false
	pageHoldReleased.value = false
})

watch(externalSigningIdentity, (identity, previous) => {
	if (identity === null) {
		externalSigningOffered.value = false
		externalSigningOfferAnswered.value = false
		externalSigningChosen.value = false
		externalSubmissionLocked.value = false
		externalDrawingLocked.value = false
		externalSigningCode.value = ''
		externalCodeDialogOpen.value = false
		return
	}
	if (identity.method !== 'clickToSign' && !previous) {
		externalSigningOffered.value = true
		externalSubmissionLocked.value = externalSigningHeld.value
	}
}, { immediate: true })

function onExternalSigningCodeConfirmed(code: string) {
	externalCodeDialogOpen.value = false
	externalSigningCode.value = code
}

function onExternalSigningCodeRejected() {
	externalSigningCode.value = ''
	if (externalSigningIdentity.value?.method === 'emailToken') {
		signMethodsStore.setEmailToken('')
	}
}

function onExternalSubmissionLock(locked: boolean) {
	if (externalSubmissionLocked.value && !locked) {
		nativeSigningRefusedForExternalSigning.value = false
		pageHoldReleased.value = true
	}
	externalSubmissionLocked.value = locked
}

function onExternalSigningOffered(offered: boolean) {
	externalSigningOffered.value = offered
	externalSigningOfferAnswered.value = true
}

function chooseSigningPath(path: string) {
	if (!externalSubmissionLocked.value) {
		externalSigningChosen.value = path === 'external'
	}
}

function onExternalSigned(payload: { signRequestUuid: string }) {
	externalSubmissionLocked.value = false
	externalSigningChosen.value = false
	sidebarStore.hideSidebar()
	emit('signed', payload)
}
const hasBlockingSignError = computed(() => signStore.errors.some((error) => Number(error?.code) === NON_RETRIABLE_SIGN_ERROR_CODE))

function openModal(modalCode: string) {
	ensureServices()
	actionHandler?.showModal(modalCode)
}

function initializeServices() {
	requirementValidator = new SigningRequirementValidator(
		signStore,
		signMethodsStore,
		identificationDocumentStore,
	)

	actionHandler = new SignFlowHandler(signMethodsStore)
}

function ensureServices() {
	if (!requirementValidator || !actionHandler) {
		initializeServices()
	}
}

async function loadUser() {
	if (getCurrentUser()) {
		const response = await Promise.resolve(axios.get<OcsResponseData<UserInfo>>(generateOcsUrl('/apps/libresign/api/v1/account/me'))).catch(() => null)
		if (response) {
			user.value = response.data.ocs.data
		}
	}
}

function toggleManagePassword() {
	showManagePassword.value = !showManagePassword.value
}

function onCloseConfirmPassword() {
	showManagePassword.value = false
	signMethodsStore.closeModal('password')
}

function resetSignMethodsState() {
	Object.keys(signMethodsStore.modal || {}).forEach((key) => {
		signMethodsStore.closeModal(key)
	})
	// Keep signature method settings across Sign remounts. Clearing them here
	// races with setFileToSign/navigation and leaves ableToSign with no modal.
	signStore.clearSigningErrors()
	showManagePassword.value = false
	signPassword.value = ''
}

function syncSignatureMethodsFromDocument() {
	const document = signStore.document
	if (!document) {
		return
	}
	const methods = signStore.getSignatureMethodsForFile(document)
	if (methods && typeof methods === 'object' && Object.keys(methods).length > 0) {
		signMethodsStore.settings = methods
	}
}

function onSignatureFileCreated() {
	signStore.clearSigningErrors()
	showManagePassword.value = false
}

function clearBlockingSignError() {
	signStore.clearSigningErrors()
}

function saveSignature() {
	if (signatureElementsStore.success.length) {
		showSuccess(signatureElementsStore.success)
	} else if (signatureElementsStore.error.length) {
		showError(signatureElementsStore.error)
	}
	signMethodsStore.closeModal('createSignature')
}

async function useSavedSignature() {
	// The server releases the saved signature only through the confirm method
	// configured for the Email identification factor.
	if (signatureElementsStore.emailSigner?.confirmMethod === 'emailToken') {
		showSavedSignatureCode.value = true
		return
	}
	if (!await signatureElementsStore.useSavedSignature()) {
		const error = signatureElementsStore.error as unknown
		const message = typeof error === 'object' && error !== null ? (error as { message?: string }).message : ''
		// TRANSLATORS Error shown when the signature saved while signing an earlier document cannot be reused.
		showError(message || t('libresign', 'Unable to use the saved signature'))
	}
}

const submitSignature = async (methodConfig: SignatureMethodConfig = {}) => {
	if (externalSigningActive.value) {
		return
	}
	geolocationFailureReason.value = null

	if (requiresDeviceGeolocation.value && !collectedGeolocation.value) {
		pendingSignMethodConfig.value = methodConfig
		// Close the active sign confirmation first; stacked NcDialogs hide the privacy prompt.
		ensureServices()
		actionHandler!.closeModal(methodConfig.modalCode || methodConfig.method || 'token')
		await nextTick()
		showGeolocationPrivacyDialog.value = true
		return
	}

	loading.value = true
	signStore.clearSigningErrors()

	try {
		const basePayload = withCollectedDeviceGeolocation(
			createBaseSubmitSignaturePayload(methodConfig),
			collectedGeolocation.value,
		)
		if (signatureElementsStore.emailSigner && rememberSignature.value) {
			basePayload.saveSignature = true
		}
		const envelopeRequests = getEnvelopeSubmitRequests({
			document: signStore.document,
			basePayload,
			elements: elements.value,
			canCreateSignature: canCreateSignature.value,
			signatures: signatureElementsStore.signs,
		})
		const attempts: SignSubmissionAttempt[] = []

		if (envelopeRequests.length > 0) {
			for (const request of envelopeRequests) {
				const result = await signStore.submitSignature(request.payload, request.signRequestUuid, {
					documentId: signStore.document.id,
				})

				attempts.push({
					result,
					signRequestUuid: request.signRequestUuid,
				})
			}
		} else {
			const payload = buildSubmitSignaturePayload({
				basePayload,
				elements: elements.value,
				canCreateSignature: canCreateSignature.value,
				signatures: signatureElementsStore.signs,
			})

			const result = await signStore.submitSignature(
				payload,
				signRequestUuid.value,
				{
					documentId: signStore.document.id,
				},
			)

			attempts.push({
				result,
				signRequestUuid: signRequestUuid.value,
			})
		}

		const outcome = resolveSignSubmissionOutcome(attempts)
		if (attempts.some((attempt) => attempt.result.data?.signatureSaveStatus === 'failed')) {
			showError(t('libresign', 'Your signature could not be saved for future documents'))
		}
		const modalCode = methodConfig.modalCode || methodConfig.method || 'token'

		ensureServices()
		if (outcome?.type === 'signed') {
			actionHandler!.closeModal(modalCode)
			sidebarStore.hideSidebar()
			collectedGeolocation.value = null
			emit('signed', outcome.payload)
		} else if (outcome?.type === 'signing-started') {
			actionHandler!.closeModal(modalCode)
			collectedGeolocation.value = null
			emit('signing-started', outcome.payload)
		}
	} catch (error: unknown) {
		const signError = isSignSubmissionError(error) ? error : {}
		ensureServices()
		if (signError.type === 'missingCertification') {
			const modalCode = signMethodsStore.certificateEngine === 'none'
				? 'uploadCertificate'
				: 'createPassword'
			actionHandler!.showModal(modalCode)
		}

		if (shouldCloseCurrentModalOnSignError(methodConfig, signError)) {
			actionHandler!.closeModal(methodConfig.modalCode || methodConfig.method || 'token')
		}

		signStore.setSigningErrors(signError.errors || [])
		if (isHeldByExternalSigning(signError)) {
			nativeSigningRefusedForExternalSigning.value = true
		}
		collectedGeolocation.value = null
	} finally {
		loading.value = false
	}
}

async function signWithClick() {
	await submitSignature({ method: 'clickToSign' })
}

async function signWithPassword() {
	await submitSignature({
		method: 'password',
		token: signPassword.value,
	})
}

async function signWithTokenCode(token: string) {
	const tokenMethods: TokenMethodKey[] = ['smsToken', 'whatsappToken', 'signalToken', 'telegramToken', 'xmppToken']
	const activeMethod = tokenMethods.find((method) => Object.hasOwn(signMethodsStore.settings, method))

	if (!activeMethod) {
		throw new Error('No active token method found')
	}

	const signatureMethodData = getSignatureMethodSetting(signMethodsStore.settings, activeMethod)
	if (!signatureMethodData) {
		throw new Error('No active token method settings found')
	}
	const identifyMethod = signatureMethodData.identifyMethod
	if (!identifyMethod) {
		throw new Error('No identify method found for active token method')
	}

	await submitSignature({
		method: identifyMethod,
		modalCode: 'token',
		token,
	})
}

async function signWithEmailToken() {
	const identifyMethod = getSignatureMethodSetting(signMethodsStore.settings, 'emailToken')?.identifyMethod
	if (!identifyMethod) {
		throw new Error('No identify method found for email token')
	}
	await submitSignature({
		method: identifyMethod,
		modalCode: 'emailToken',
		token: signMethodsStore.settings.emailToken?.token,
	})
}

function cancelGeolocationPrivacyDialog() {
	showGeolocationPrivacyDialog.value = false
	pendingSignMethodConfig.value = null
	collectingGeolocation.value = false
}

async function confirmGeolocationPrivacyDialog() {
	collectingGeolocation.value = true
	geolocationFailureReason.value = null
	const result = await collectDeviceGeolocation()
	collectingGeolocation.value = false

	if (!result.ok) {
		showGeolocationPrivacyDialog.value = false
		geolocationFailureReason.value = result.reason
		return
	}

	collectedGeolocation.value = result.geolocation
	showGeolocationPrivacyDialog.value = false
	const methodConfig = pendingSignMethodConfig.value ?? {}
	pendingSignMethodConfig.value = null
	await submitSignature(methodConfig)
}

function retryGeolocationCollection() {
	geolocationFailureReason.value = null
	collectedGeolocation.value = null
	showGeolocationPrivacyDialog.value = true
}

function dismissGeolocationFailure() {
	geolocationFailureReason.value = null
	collectedGeolocation.value = null
	pendingSignMethodConfig.value = null
	showGeolocationPrivacyDialog.value = false
	collectingGeolocation.value = false
}

function confirmSignDocument() {
	ensureServices()
	signStore.clearSigningErrors()
	syncSignatureMethodsFromDocument()

	const unmetRequirement = requirementValidator!.getFirstUnmetRequirement({
		errors: signStore.errors,
		hasSignatures: hasSignatures.value,
		canCreateSignature: canCreateSignature.value,
	})

	const result = actionHandler!.handleAction('sign', { unmetRequirement: unmetRequirement || undefined })

	if (result === 'ready') {
		proceedWithSigning()
	}
}

function proceedWithSigning() {
	ensureServices()
	syncSignatureMethodsFromDocument()
	if (rememberSignature.value && signatureElementsStore.emailSigner?.confirmMethod === 'emailToken') {
		actionHandler!.showModal('emailToken')
	} else if (signMethodsStore.needClickToSign()) {
		actionHandler!.showModal('clickToSign')
	} else if (signMethodsStore.needSignWithPassword()) {
		actionHandler!.showModal('password')
	} else if (signMethodsStore.needTokenCode()) {
		actionHandler!.showModal('token')
	} else if (Object.hasOwn(signMethodsStore.settings, 'emailToken')) {
		// The sign endpoint always requires the email code, so ask for it
		// even when the server reports that it is not needed.
		actionHandler!.showModal('emailToken')
	}
}

function executeSigningAction(action: string) {
	if (externalSigningActive.value) {
		return
	}
	ensureServices()
	signStore.clearSigningErrors()

	const unmetRequirement = requirementValidator!.getFirstUnmetRequirement({
		errors: signStore.errors,
		hasSignatures: hasSignatures.value,
		canCreateSignature: canCreateSignature.value,
	})

	const config = unmetRequirement ? { unmetRequirement } : { unmetRequirement: undefined }
	const result = actionHandler!.handleAction(action, config)

	if (result === 'ready') {
		proceedWithSigning()
	}
}

onMounted(async () => {
	loading.value = true
	try {
		signatureElementsStore.signRequestUuid = signRequestUuid.value
		signatureElementsStore.loadSignatures()

		initializeServices()
		syncSignatureMethodsFromDocument()

		unwatchPendingAction = watch(
			() => signStore.pendingAction,
			(newAction) => {
				if (newAction) {
					executeSigningAction(newAction)
					signStore.clearPendingAction()
				}
			},
		)

		if (signStore.pendingAction) {
			await nextTick()
			executeSigningAction(signStore.pendingAction)
			signStore.clearPendingAction()
		}

		await Promise.all([
			loadUser(),
		])

		if (signStore.document?.status === FILE_STATUS.SIGNING_IN_PROGRESS) {
			emit('signing-started', {
				signRequestUuid: signRequestUuid.value,
				async: true,
			})
		}
	} finally {
		loading.value = false
	}
})

watch(signRequestUuid, (newUuid, oldUuid) => {
	if (newUuid && oldUuid && newUuid !== oldUuid) {
		Object.keys(signMethodsStore.modal).forEach((key) => {
			signMethodsStore.closeModal(key)
		})
		signStore.clearSigningErrors()
		showManagePassword.value = false
		signPassword.value = ''
		externalCodeDialogOpen.value = false
		if (externalSigningCode.value !== '') {
			externalSigningCode.value = ''
			if (Object.hasOwn(signMethodsStore.settings, 'emailToken')) {
				signMethodsStore.setEmailToken('')
			}
		}
		const codeSignerOnNewRequest = externalSigningIdentity.value !== null && externalSigningIdentity.value.method !== 'clickToSign'
		externalSigningOffered.value = codeSignerOnNewRequest
		externalSubmissionLocked.value = codeSignerOnNewRequest && externalSigningHeld.value
		externalSigningChosen.value = externalSubmissionLocked.value
	}
})

onBeforeUnmount(() => {
	resetSignMethodsState()
	if (unwatchPendingAction) {
		unwatchPendingAction()
	}
})

defineExpose({
	elements,
	hasSignatures,
	needCreateSignature,
	canUseSavedSignature,
	showSavedSignatureCode,
	rememberSignature,
	useSavedSignature,
	canCreateSignature,
	submitSignature,
	signWithTokenCode,
	requiresDeviceGeolocation,
	geolocationRequiredBannerText,
	showGeolocationPrivacyDialog,
	geolocationFailureMessage,
	geolocationFailureReason,
	geolocationPrivacyDialogBody,
	collectingGeolocation,
	collectedGeolocation,
	confirmGeolocationPrivacyDialog,
	cancelGeolocationPrivacyDialog,
	retryGeolocationCollection,
	dismissGeolocationFailure,
})
</script>

<style lang="scss" scoped>
.document-sign {
	display: flex;
	flex-direction: column;
	height: 100%;
	width: 100%;
	overscroll-behavior: contain;
	-webkit-user-select: none;
	user-select: none;
	-webkit-touch-callout: none;
}

.sign-elements {
	flex: 1;
	overflow: hidden;
	width: 100%;
}

.progress-indicator {
	font-weight: bold;
	color: var(--color-primary-element);
	text-align: center;
	margin-bottom: 16px;
	padding: 8px;
	background-color: var(--color-primary-element-light);
	border-radius: var(--border-radius-large);
}

.step-explanation {
	margin-bottom: 16px;
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
}

.confirmation-text {
	margin-bottom: 16px;
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
	text-align: center;
}

.geolocation-failure-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 0.5rem;
	margin-block-start: 0.75rem;
}

.geolocation-retry {
	margin-inline-start: 0;
}

.no-identification-warning {
	margin-top: 1em;
}

.sign-blocked-warning {
	margin-top: 1em;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.button-wrapper {
	padding: calc(var(--default-grid-baseline, 4px)*2);
}

.sign-elements {
	img {
		max-width: 100%;
	}
}

.modal {
	&__content {
		display: flex;
		flex-direction: column;
		align-items: center;
		padding: 20px;
		gap: 4px 0;
	}
	&__header {
		font-weight: bold;
		font-size: 20px;
		margin-bottom: 12px;
		line-height: 30px;
		color: var(--color-text-light);
	}
	&__button-row {
		display: flex;
		width: 100%;
		justify-content: space-between;
	}
}
</style>

<style lang="scss">
/* Targeted override: keep small dialog compact on guest/mobile */
@media only screen and ((max-width: 512px) or (max-height: 400px)) {
	.libresign-dialog .modal-wrapper--small > .modal-container {
		width: fit-content !important;
		height: unset !important;
		max-height: 90% !important;
		position: relative !important;
		top: unset !important;
		border-radius: var(--border-radius-large) !important;
	}

	/* Apply same rule to NcDialog's default wrapper class */
	.dialog__modal .modal-wrapper--small > .modal-container {
		width: fit-content !important;
		height: unset !important;
		max-height: 90% !important;
		position: relative !important;
		top: unset !important;
		border-radius: var(--border-radius-large) !important;
	}
}
</style>
