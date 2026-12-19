<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<li>
		<NcListItem
			:name="getName(signer)"
			:active="isOpen"
			@click="toggleOpen">
			<template #icon>
				<NcAvatar
					v-if="!hasValidationIssues(signer)"
					:display-name="getName(signer)"
					:is-no-user="true" />
				<NcIconSvgWrapper
					v-else
					:path="getIconValidityPath(signer)"
					:class="getSignerValidationClass(signer)" />
			</template>
			<template #subname>
				<template v-if="statusLabel !== null">
					<strong>{{ t('libresign', 'Status:') }}</strong>
					<span data-test="signer-status">{{ statusLabel }}</span>
				</template>
				<template v-else-if="signer.signed">
					<!-- TRANSLATORS Date on which this signer signed the document, not the certificate expiry date. -->
					<strong>{{ t('libresign', 'Signed on:') }}</strong>
					<span class="signer-signed-at">{{ dateFromSqlAnsi(signer.signed) }}</span>
				</template>
				<template v-else>
					<strong>{{ t('libresign', 'Status:') }}</strong>
					<span>{{ t('libresign', 'Signed') }}</span>
				</template>
			</template>
			<template #extra-actions>
				<NcButton
					v-if="isSigned(signer)"
					variant="tertiary"
					:aria-label="toggleDetailsAriaLabel"
					@click.stop="toggleOpen">
					<template #icon>
						<NcIconSvgWrapper
							v-if="isOpen"
							:path="mdiUnfoldLessHorizontal"
							:size="20" />
						<NcIconSvgWrapper
							v-else
							:path="mdiUnfoldMoreHorizontal"
							:size="20" />
					</template>
				</NcButton>
			</template>
		</NcListItem>

		<template v-if="signer.displayStatus === 'rejected' && signer.rejection">
			<NcListItem class="extra" compact data-test="signer-rejected-at">
				<template #name>
					<!-- TRANSLATORS Label before the date and time when the signer refused to sign the document. -->
					<strong>{{ t('libresign', 'Rejected on:') }}</strong>
					{{ dateFromSqlAnsi(signer.rejection.rejectedAt) }}
				</template>
			</NcListItem>
			<NcListItem
				v-if="signer.rejection.comment"
				class="extra"
				compact
				data-test="signer-rejection-comment">
				<template #name>
					<!-- TRANSLATORS Label before the reason the signer wrote when refusing to sign the document. -->
					<strong>{{ t('libresign', 'Rejection comment:') }}</strong>
					{{ signer.rejection.comment }}
					<span
						v-if="signer.rejection.commentPrivate"
						class="rejection-comment-private"
						data-test="signer-rejection-comment-private">{{ privateCommentLabel }}</span>
				</template>
			</NcListItem>
		</template>

		<NcListItem
			v-if="isOpen && isSigned(signer)"
			class="extra"
			compact
			:name="t('libresign', 'Visible signature:')">
			<template #name>
				<!-- TRANSLATORS Whether this signer has a visible signature on this document. -->
				<strong>{{ t('libresign', 'Visible signature:') }}</strong>
				{{ visibleSignatureLabel(signer) }}
			</template>
		</NcListItem>

		<!-- Certificate dates describe the signing credential, not the document lifetime. -->
		<NcListItem
			v-if="isOpen && getCertificateExpirationLabel(signer)"
			class="extra"
			compact
			data-test="signer-certificate-expiry"
			:name="getCertificateExpirationLabel(signer)">
			<template #name>
				<strong>{{ getCertificateExpirationLabel(signer) }}</strong>
				{{ dateFromSqlAnsi(signer.valid_to) }}
			</template>
		</NcListItem>
		<p v-if="isOpen && getCertificateExpirationLabel(signer)" class="certificate-validity-explanation">
			<!-- TRANSLATORS Certificate expiry by itself does not set the document expiry or invalidate an already-made signature. -->
			{{ t('libresign', 'The certificate expiry date is not the document expiry date. Expiration after signing does not, by itself, invalidate the signature.') }}
		</p>

		<!-- Timestamp Authority (TSA) -->
		<SignerTimestamp v-if="isOpen" :timestamp="signer.timestamp" />

		<!-- Validation Status Section -->
		<NcListItem
			v-if="isOpen && hasValidationStatus(signer)"
			class="extra"
			compact
			:name="t('libresign', 'Validation status')"
			:aria-expanded="validationStatusOpen ? 'true' : 'false'"
			role="button"
			@click="validationStatusOpen = !validationStatusOpen">
			<template #name>
				<strong>{{ t('libresign', 'Validation status') }}</strong>
			</template>
			<template #extra-actions>
				<NcButton
					variant="tertiary"
					:aria-label="validationStatusToggleLabel"
					@click.stop="validationStatusOpen = !validationStatusOpen">
					<template #icon>
						<NcIconSvgWrapper
							v-if="validationStatusOpen"
							:path="mdiUnfoldLessHorizontal"
							:size="20" />
						<NcIconSvgWrapper
							v-else
							:path="mdiUnfoldMoreHorizontal"
							:size="20" />
					</template>
				</NcButton>
			</template>
		</NcListItem>
		<div v-if="isOpen && validationStatusOpen" role="region">
			<NcListItem v-if="signer.signature_validation" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper
						:path="signer.signature_validation.id === 1 ? mdiCheckCircle : mdiAlertCircle"
						:class="signer.signature_validation?.id === 1 ? 'validation-icon--success' : 'validation-icon--error'" />
				</template>
				<template #name>
					{{ getSignatureValidationMessage(signer) }}
				</template>
			</NcListItem>
			<NcListItem v-if="hasDocumentModificationWarning(signer)" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper :path="mdiAlertCircle" class="validation-icon--warning" />
				</template>
				<template #name>
					{{ getDocumentModificationMessage(signer) }}
				</template>
			</NcListItem>
			<NcListItem v-if="signer.certificate_validation" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper
						:path="signer.certificate_validation.id === 1 ? mdiCheckCircle : mdiAlertCircle"
						:class="signer.certificate_validation?.id === 1 ? 'validation-icon--success' : 'validation-icon--error'" />
				</template>
				<template #name>
					{{ getCertificateTrustMessage(signer) }}
				</template>
			</NcListItem>
			<NcListItem v-if="signer.valid_from && signer.valid_to && signer.signed" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper
						:path="getValidityStatusAtSigning(signer) === 'valid' ? mdiCheckCircle : mdiCancel"
						:class="getValidityStatusAtSigning(signer) === 'valid' ? 'validation-icon--success' : 'validation-icon--error'" />
				</template>
				<template #name>
					{{ validityAtSigningLabel(signer) }}
				</template>
			</NcListItem>
			<NcListItem v-if="signer.crl_validation" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper
						:path="getCrlValidationIconPath(signer)"
						:class="getCrlValidationIconClass(signer)" />
				</template>
				<template #name>
					{{ getCrlStatusText(signer) }}
				</template>
			</NcListItem>
		</div>

		<!-- Document Certification (DocMDP) Section -->
		<NcListItem
			v-if="isOpen && hasDocMdpInfo(signer)"
			class="extra"
			compact
			:name="t('libresign', 'Document certification')"
			:aria-expanded="docMdpOpen ? 'true' : 'false'"
			role="button"
			@click="docMdpOpen = !docMdpOpen">
			<template #name>
				<strong>{{ t('libresign', 'Document certification') }}</strong>
			</template>
			<template #extra-actions>
				<NcButton
					variant="tertiary"
					:aria-label="documentCertificationToggleLabel"
					@click.stop="docMdpOpen = !docMdpOpen">
					<template #icon>
						<NcIconSvgWrapper
							v-if="docMdpOpen"
							:path="mdiUnfoldLessHorizontal"
							:size="20" />
						<NcIconSvgWrapper
							v-else
							:path="mdiUnfoldMoreHorizontal"
							:size="20" />
					</template>
				</NcButton>
			</template>
			<template #indicator>
				<NcIconSvgWrapper
					v-if="getModificationStatusIcon(signer)"
					:path="getModificationStatusIcon(signer)"
					:class="getModificationStatusClass(signer)"
					:size="20" />
			</template>
		</NcListItem>
		<div v-if="isOpen && docMdpOpen && hasDocMdpInfo(signer)" role="region">
			<NcListItem v-if="signer.docmdp" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper :path="signer.docmdp.isCertifying ? mdiShieldCheck : mdiShieldOff" />
				</template>
				<template #name>
					<strong>{{ t('libresign', 'Certification level:') }}</strong>
					{{ signer.docmdp.label }}
				</template>
			</NcListItem>
			<div v-if="signer.docmdp && signer.docmdp.description" class="validation-description">
				{{ signer.docmdp.description }}
			</div>
			<NcListItem v-if="signer.docmdp_validation" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper :path="mdiAlertCircle" class="validation-icon--warning" />
				</template>
				<template #name>
					{{ signer.docmdp_validation.message }}
				</template>
			</NcListItem>
			<NcListItem v-if="signer.modification_validation" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper
						:path="getModificationStatusIcon(signer)"
						:class="getModificationStatusClass(signer)" />
				</template>
				<template #name>
					{{ signer.modification_validation.message }}
				</template>
			</NcListItem>
			<NcListItem v-if="signer.modifications && signer.modifications.modified" class="extra-chain" compact>
				<template #icon>
					<NcIconSvgWrapper :path="mdiInformationOutline" />
				</template>
				<template #name>
					<!-- TRANSLATORS %n is the number of detected revisions after the signature workflow began. -->
					{{ n('libresign', 'Document has %n revision', 'Document has %n revisions', signer.modifications.revisionCount ?? 0) }}
				</template>
			</NcListItem>
		</div>

		<!-- Hash Algorithm, Certificate Hash -->
		<NcListItem v-if="isOpen && signer.signatureTypeSN" class="extra" compact>
			<template #name>
				<strong>{{ t('libresign', 'Hash algorithm:') }}</strong>
				{{ signer.signatureTypeSN }}
			</template>
		</NcListItem>
		<NcListItem v-if="isOpen && signer.hash" class="extra" compact>
			<template #name>
				<strong>{{ t('libresign', 'Certificate hash:') }}</strong>
				{{ signer.hash }}
			</template>
		</NcListItem>

		<!-- Remote Address and User Agent -->
		<NcListItem v-if="isOpen && signer.remote_address" class="extra" compact>
			<template #name>
				<strong>{{ t('libresign', 'Remote address:') }}</strong>
				{{ signer.remote_address }}
			</template>
		</NcListItem>
		<NcListItem v-if="isOpen && signer.user_agent" class="extra" compact>
			<template #name>
				<strong>{{ t('libresign', 'User agent:') }}</strong>
				{{ signer.user_agent }}
			</template>
		</NcListItem>
		<SignerGeolocationEvidence
			v-if="isOpen"
			:device="getStoredDeviceGeolocation(signer)"
			:ip="getStoredIpGeolocation(signer)" />

		<!-- Certificate Chain Section -->
		<CertificateChain
			v-if="isOpen && signer.chain && signer.chain.length > 0"
			:chain="signer.chain" />
	</li>
</template>

<script setup lang="ts">
import { n, t } from '@nextcloud/l10n'
import Moment from '@nextcloud/moment'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import { computed, ref } from 'vue'

import {
	mdiAlert,
	mdiAlertCircle,
	mdiCancel,
	mdiCheck,
	mdiCheckCircle,
	mdiCloseCircle,
	mdiHelpCircle,
	mdiInformationOutline,
	mdiShieldAlert,
	mdiShieldCheck,
	mdiShieldOff,
	mdiUnfoldLessHorizontal,
	mdiUnfoldMoreHorizontal,
} from '@mdi/js'

import CertificateChain from './CertificateChain.vue'
import SignerGeolocationEvidence from './SignerGeolocationEvidence.vue'
import {
	getStoredDeviceGeolocation,
	getStoredIpGeolocation,
} from '../../helpers/signerStoredGeolocation.ts'
import SignerTimestamp from './SignerTimestamp.vue'
import { isObserverParticipant } from '../../utils/participantRole.ts'
import type { DeviceReportedLocation as DeviceReportedLocationData } from '../../helpers/signerGeolocation.ts'
import type { SignerIpGeolocationEvidence } from '../../helpers/signerIpGeolocation.ts'
import { getSignerStatusLabel, isSignedSigner } from '../../utils/signerStatusPresentation.ts'
import type { DocumentModificationState } from '../../services/validationDocument.ts'
import type { CertificateChainEntry, SignerDetailRecord, VisibleElementRecord } from '../../types/index.ts'

type ValidationState = {
	id?: number
	label?: string
	message?: string
	trustedBy?: string
}

type SignerDocMdp = {
	isCertifying?: boolean
	label?: string
	description?: string
}

type SignerModificationValidation = {
	status?: number
	message?: string
}

type SignerModifications = {
	modified?: boolean
	revisionCount?: number
}

type SignerTimestamp = {
	genTime?: string
	policy?: string
	policyName?: string
	hash?: string
	hashAlgorithm?: string
	serialNumber?: string | number
	authority?: string
	tsaName?: string
	cnHints?: {
		commonName?: string
	}
}

type SignerModel = {
	displayName?: string
	email?: string | null
	name?: string
	participantRole?: string | null
	status?: number | null
	displayStatus?: SignerDetailRecord['displayStatus']
	rejection?: SignerDetailRecord['rejection']
	remote_address?: string
	user_agent?: string
	metadata?: {
		geolocation?: {
			device?: DeviceReportedLocationData
			ip?: SignerIpGeolocationEvidence
		}
	}
	valid_from?: string | number
	valid_to?: string | number
	signed?: string | null
	visibleElements?: VisibleElementRecord[]
	signature_validation?: ValidationState
	certificate_validation?: ValidationState
	covers_entire_document?: boolean
	document_modification_state?: DocumentModificationState
	crl_validation?: string
	crl_revoked_at?: string
	docmdp?: SignerDocMdp
	docmdp_validation?: { message?: string }
	modification_validation?: SignerModificationValidation
	modifications?: SignerModifications
	timestamp?: SignerTimestamp
	signatureTypeSN?: string
	hash?: string
	chain?: CertificateChainEntry[]
}

type CrlStatusMeta = {
	icon: string
	text: string
	class: string
}

defineOptions({
	name: 'SignerDetails',
})

const props = withDefaults(defineProps<{
	signer: SignerModel
	initiallyOpen?: boolean
	workflowCanceled?: boolean
}>(), {
	initiallyOpen: false,
	workflowCanceled: false,
})

const statusLabel = computed(() => getSignerStatusLabel(props.signer, props.workflowCanceled))
// TRANSLATORS Marks a rejection comment that the signer chose to keep private; it is shown only to people allowed to read it.
const privateCommentLabel = t('libresign', 'Private')

const isOpen = ref(props.initiallyOpen)
const validationStatusOpen = ref(false)
const docMdpOpen = ref(false)
const validationStatusToggleLabel = computed(() => {
	if (validationStatusOpen.value) {
		// TRANSLATORS Accessibility label for collapsing the signature validation details.
		return t('libresign', 'Collapse validation status')
	}
	// TRANSLATORS Accessibility label for expanding the signature validation details.
	return t('libresign', 'Expand validation status')
})
const documentCertificationToggleLabel = computed(() => {
	if (docMdpOpen.value) {
		// TRANSLATORS Accessibility label for collapsing the document certification details.
		return t('libresign', 'Collapse document certification')
	}
	// TRANSLATORS Accessibility label for expanding the document certification details.
	return t('libresign', 'Expand document certification')
})
function visibleSignatureLabel(signer: SignerModel) {
	if (Array.isArray(signer.visibleElements) && signer.visibleElements.length > 0) {
		// TRANSLATORS Indicates that a signer has a visible signature field.
		return t('libresign', 'Yes')
	}
	// TRANSLATORS Indicates that a signer has no visible signature field.
	return t('libresign', 'No')
}
function validityAtSigningLabel(signer: SignerModel) {
	if (getValidityStatusAtSigning(signer) === 'valid') {
		// TRANSLATORS Signing certificate was valid when the document was signed.
		return t('libresign', 'Valid at signing time')
	}
	// TRANSLATORS Signing certificate was invalid when the document was signed.
	return t('libresign', 'NOT valid at signing time')
}
const chainOpen = ref(false)
const MODIFICATION_UNMODIFIED = 1
const MODIFICATION_ALLOWED = 2
const MODIFICATION_VIOLATION = 3
const crlStatusMap: Record<string, CrlStatusMeta> = {
	// TRANSLATORS CRL status text indicating certificate was checked and is not revoked.
	valid: { icon: mdiCheckCircle, text: t('libresign', 'CRL: Not revoked'), class: 'validation-icon--success' },
	// TRANSLATORS CRL status text indicating certificate is revoked.
	revoked: { icon: mdiCloseCircle, text: t('libresign', 'CRL: Certificate revoked'), class: 'validation-icon--error' },
	// TRANSLATORS CRL status text indicating revocation information is unavailable.
	missing: { icon: mdiAlertCircle, text: t('libresign', 'CRL: No information'), class: 'validation-icon--warning' },
	// TRANSLATORS CRL status text indicating no CRL distribution URLs were found in certificate metadata.
	no_urls: { icon: mdiAlertCircle, text: t('libresign', 'CRL: No URLs found'), class: 'validation-icon--warning' },
	// TRANSLATORS CRL status indicating that the signer certificate uses LibreSign's obsolete CRL URL.
	legacy_distribution_point: { icon: mdiAlertCircle, text: t('libresign', 'CRL: Outdated URL; regenerate certificate'), class: 'validation-icon--warning' },
	// TRANSLATORS CRL status text indicating CRL URLs exist but were unreachable.
	urls_inaccessible: { icon: mdiHelpCircle, text: t('libresign', 'CRL: URLs inaccessible'), class: 'validation-icon--warning' },
	// TRANSLATORS CRL status text indicating CRL validation process failed.
	validation_failed: { icon: mdiHelpCircle, text: t('libresign', 'CRL: Validation failed'), class: 'validation-icon--warning' },
	// TRANSLATORS CRL status text indicating unexpected error during CRL validation.
	validation_error: { icon: mdiHelpCircle, text: t('libresign', 'CRL: Validation error'), class: 'validation-icon--warning' },
}

function toggleOpen() {
	if (!isSigned(props.signer)) {
		return
	}
	isOpen.value = !isOpen.value
}

function isSigned(signer: SignerModel): boolean {
	return isSignedSigner(signer)
}

function getName(signer: SignerModel) {
	// TRANSLATORS Fallback signer name when no display name, email, or name is available.
	return signer.displayName || signer.email || signer.name || t('libresign', 'Unknown')
}

function isRevokedStatus(status?: string) {
	return status === 'revoked'
}

function isRevokedBeforeSigning(signer: SignerModel) {
	if (!isRevokedStatus(signer.crl_validation)) {
		return false
	}

	const revokedAt = signer.crl_revoked_at
	const signedAt = signer.signed
	if (!revokedAt || !signedAt) {
		return true
	}

	const revokedTime = new Date(revokedAt).getTime()
	const signedTime = new Date(signedAt).getTime()
	if (Number.isNaN(revokedTime) || Number.isNaN(signedTime)) {
		return true
	}

	return revokedTime <= signedTime
}

function hasValidationIssues(signer: SignerModel) {
	if (isObserverParticipant(signer)) {
		return false
	}

	return (signer.signature_validation !== undefined
		&& signer.signature_validation.id !== 1)
	|| (signer.certificate_validation !== undefined
		&& signer.certificate_validation.id !== 1)
	|| hasDocumentModificationWarning(signer)
	|| isRevokedBeforeSigning(signer)
}

function getIconValidityPath(signer: SignerModel) {
	if (signer.signature_validation !== undefined
		&& signer.signature_validation.id !== 1) {
		return mdiShieldAlert
	}
	if (signer.modification_validation?.status === MODIFICATION_VIOLATION
		|| isRevokedBeforeSigning(signer)) {
		return mdiShieldAlert
	}
	if (hasDocumentModificationWarning(signer)
		|| (signer.certificate_validation !== undefined
			&& signer.certificate_validation.id !== 1)) {
		return mdiAlert
	}
	return mdiCheck
}

function getSignerValidationClass(signer: SignerModel) {
	if ((signer.signature_validation !== undefined
		&& signer.signature_validation.id !== 1)
	|| signer.modification_validation?.status === MODIFICATION_VIOLATION
	|| isRevokedBeforeSigning(signer)) {
		return 'validation-icon--error'
	}
	if (hasDocumentModificationWarning(signer)
		|| (signer.certificate_validation !== undefined
			&& signer.certificate_validation.id !== 1)) {
		return 'validation-icon--warning'
	}
	return 'validation-icon--success'
}

function getValidityStatus(signer: SignerModel) {
	if (!signer.valid_to) {
		return 'valid'
	}

	const now = Date.now() / 1000
	const validTo = new Date(signer.valid_to).getTime() / 1000
	const thirtyDays = 30 * 24 * 60 * 60

	if (!Number.isFinite(validTo)) {
		return 'unknown'
	}
	if (validTo <= now) {
		return 'expired'
	}
	if (validTo - now < thirtyDays) {
		return 'expiring'
	}
	return 'valid'
}

function getCertificateExpirationLabel(signer: SignerModel): string {
	if (!isSigned(signer) || !signer.valid_to) {
		return ''
	}

	const status = getValidityStatus(signer)
	if (status === 'unknown') {
		return ''
	}
	if (status === 'expired') {
		// TRANSLATORS Label for the date on which the signing certificate expired, not the document.
		return t('libresign', 'Certificate expired on:')
	}
	// TRANSLATORS Label for the future expiration date of the signing certificate, not the document.
	return t('libresign', 'Certificate expires on:')
}

function hasValidationStatus(signer: SignerModel) {
	if (isObserverParticipant(signer)) {
		return false
	}

	return !!(signer.signature_validation
		|| signer.certificate_validation
		|| signer.crl_validation
		|| signer.document_modification_state
		|| (signer.valid_from && signer.valid_to && signer.signed))
}

function getSignatureValidationMessage(signer: SignerModel) {
	if (signer.signature_validation?.id === 1) {
		// TRANSLATORS Validation message indicating signature cryptographic integrity check passed.
		return t('libresign', 'Document integrity verified')
	}
	if (signer.signature_validation?.id === 5) {
		// TRANSLATORS Fallback when signature verification is inconclusive, not an integrity failure.
		return signer.signature_validation.label || t('libresign', 'Signature could not be verified')
	}
	// TRANSLATORS Fallback validation message when signature integrity check fails and backend does not provide custom detail.
	return signer.signature_validation?.message || t('libresign', 'Document integrity check failed')
}

function hasDocumentModificationWarning(signer: SignerModel) {
	return !!signer.document_modification_state
		&& signer.document_modification_state !== 'unchanged'
}

function getDocumentModificationMessage(signer: SignerModel) {
	switch (signer.document_modification_state) {
	case 'unsigned_content':
		// TRANSLATORS Warning shown when content exists after the latest PDF signature.
		return t('libresign', 'The document contains unsigned content after the latest signature')
	case 'trailing_data':
		// TRANSLATORS Warning shown when unexpected bytes exist after the final PDF EOF marker.
		return t('libresign', 'Unexpected data was found after the final PDF end marker')
	case 'invalid_byte_range':
		// TRANSLATORS Warning shown when a PDF signature ByteRange is structurally invalid.
		return t('libresign', 'The signature ByteRange is invalid')
	case 'invalid_eof_boundary':
		// TRANSLATORS Warning shown when signed PDF data does not end at a valid EOF boundary.
		return t('libresign', 'The signed content does not end at a valid PDF end marker')
	default:
		return ''
	}
}

function getCertificateTrustMessage(signer: SignerModel) {
	if (signer.certificate_validation?.id === 1) {
		const trustedBy = signer.certificate_validation?.trustedBy || 'LibreSign CA'
		// TRANSLATORS Trust-chain status. {trustedBy} is the certificate authority or trust source name.
		return t('libresign', 'Trust Chain: Trusted ({trustedBy})', { trustedBy })
	}
	// TRANSLATORS Fallback trust-chain status shown when certificate chain validation fails.
	return signer.certificate_validation?.message || t('libresign', 'Trust Chain: Not Trusted')
}

function getValidityStatusAtSigning(signer: SignerModel) {
	if (!signer.valid_from || !signer.valid_to || !signer.signed) {
		return 'unknown'
	}

	const signedTime = new Date(signer.signed).getTime() / 1000
	const validFrom = new Date(signer.valid_from).getTime() / 1000
	const validTo = new Date(signer.valid_to).getTime() / 1000

	return (signedTime >= validFrom && signedTime <= validTo) ? 'valid' : 'invalid'
}

function getCrlValidationIconClass(signer: SignerModel) {
	if (isRevokedStatus(signer.crl_validation)) {
		return isRevokedBeforeSigning(signer) ? 'validation-icon--error' : 'validation-icon--success'
	}
	return crlStatusMap[signer.crl_validation ?? '']?.class || 'validation-icon--warning'
}

function getCrlValidationIconPath(signer: SignerModel) {
	if (isRevokedStatus(signer.crl_validation)) {
		return isRevokedBeforeSigning(signer) ? mdiCloseCircle : mdiCheckCircle
	}
	return crlStatusMap[signer.crl_validation ?? '']?.icon || mdiHelpCircle
}

function dateFromSqlAnsi(date?: string | number | null) {
	if (!date) {
		return ''
	}
	return Moment(String(date)).format('LLL')
}

function dateFromSqlAnsiWithSeconds(date?: string | number | null) {
	if (!date) {
		return ''
	}
	return Moment(String(date)).format('L LTS')
}

function getCrlStatusText(signer: SignerModel) {
	const status = signer.crl_validation
	if (!isRevokedStatus(status)) {
		return crlStatusMap[status ?? '']?.text || status
	}

	if (isRevokedBeforeSigning(signer)) {
		if (signer.crl_revoked_at) {
			const revokedAt = dateFromSqlAnsiWithSeconds(signer.crl_revoked_at)
			// TRANSLATORS CRL status detail. {revokedAt} is the revocation date/time showing certificate was revoked before signing happened.
			return t('libresign', 'CRL: Certificate revoked before signing (revocation date: {revokedAt})', { revokedAt })
		}
		// TRANSLATORS CRL status detail shown when revocation happened before signing and exact revocation date is unavailable.
		return t('libresign', 'CRL: Certificate revoked before signing')
	}

	if (signer.crl_revoked_at) {
		const revokedAt = dateFromSqlAnsiWithSeconds(signer.crl_revoked_at)
		// TRANSLATORS CRL status detail. {revokedAt} is revocation date/time showing certificate was valid at signing time but revoked later.
		return t('libresign', 'CRL: Valid at signing time (revocation date: {revokedAt})', { revokedAt })
	}
	// TRANSLATORS CRL status detail indicating certificate was valid when signature was applied.
	return t('libresign', 'CRL: Valid at signing time')
}

function hasDocMdpInfo(signer: SignerModel) {
	return !!(signer.docmdp
		|| signer.docmdp_validation
		|| signer.modification_validation
		|| (signer.modifications && signer.modifications.modified))
}

function getModificationStatusIcon(signer: SignerModel) {
	if (!signer.modification_validation) {
		return undefined
	}

	const status = signer.modification_validation.status
	if (status === MODIFICATION_UNMODIFIED) {
		return mdiCheck
	}
	if (status === MODIFICATION_ALLOWED) {
		return mdiAlert
	}
	return mdiShieldOff
}

function getModificationStatusClass(signer: SignerModel) {
	if (!signer.modification_validation) {
		return ''
	}

	const status = signer.modification_validation.status
	if (status === MODIFICATION_UNMODIFIED) {
		return 'validation-icon--success'
	}
	if (status === MODIFICATION_ALLOWED) {
		return 'validation-icon--warning'
	}
	return 'validation-icon--error'
}

function formatTimestamp(timestamp?: number | null) {
	if (!timestamp) {
		return ''
	}
	return Moment.unix(timestamp).format('LLL')
}

const toggleDetailsAriaLabel = computed(() => {
	const signerName = getName(props.signer)
	if (isOpen.value) {
		// TRANSLATORS ARIA label for action that collapses signer details section. {signerName} is signer display name.
		return t('libresign', 'Collapse details of {signerName}', { signerName })
	}
	// TRANSLATORS ARIA label for action that expands signer details section. {signerName} is signer display name.
	return t('libresign', 'Expand details of {signerName}', { signerName })
})

defineExpose({
	isOpen,
	validationStatusOpen,
	docMdpOpen,
	chainOpen,
	MODIFICATION_UNMODIFIED,
	MODIFICATION_ALLOWED,
	MODIFICATION_VIOLATION,
	crlStatusMap,
	toggleDetailsAriaLabel,
	toggleOpen,
	isSigned,
	getName,
	hasValidationIssues,
	isRevokedStatus,
	isRevokedBeforeSigning,
	getIconValidityPath,
	getSignerValidationClass,
	getValidityStatus,
	getCertificateExpirationLabel,
	hasValidationStatus,
	getSignatureValidationMessage,
	hasDocumentModificationWarning,
	getDocumentModificationMessage,
	getCertificateTrustMessage,
	getValidityStatusAtSigning,
	getCrlValidationIconPath,
	getCrlValidationIconClass,
	getCrlStatusText,
	hasDocMdpInfo,
	getModificationStatusIcon,
	getModificationStatusClass,
	dateFromSqlAnsi,
	dateFromSqlAnsiWithSeconds,
	formatTimestamp,
})
</script>

<style scoped lang="scss">
.signer-signed-at {
	margin-inline-start: 4px;
}

.extra,
.extra-chain {
	:deep(.list-item) {
		--list-item-height: auto;
	}

	:deep(.list-item-content__name) {
		white-space: normal !important;
		overflow: visible !important;
		text-overflow: clip !important;
	}
}

.extra {
	padding-inline-start: 44px;
	background-color: var(--color-background-hover);
}

.rejection-comment-private {
	margin-inline-start: calc(var(--default-grid-baseline) * 2);
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.extra-chain {
	padding-left: 48px;
}

.certificate-validity-explanation {
	padding: 4px 16px 8px 44px;
	margin: 0;
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
}

.validation-description {
	padding: 8px 16px 8px 48px;
	white-space: normal;
	overflow-wrap: anywhere;
	line-height: 1.4;
}

.validation-icon--success {
	color: var(--color-element-success, var(--color-success));
	:deep(svg) {
		fill: currentColor;
	}
}

.validation-icon--error {
	color: var(--color-element-error, var(--color-error));
	:deep(svg) {
		fill: currentColor;
	}
}

.validation-icon--warning {
	color: var(--color-element-warning, var(--color-warning));
	:deep(svg) {
		fill: currentColor;
	}
}
</style>
