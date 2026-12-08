<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="request-signature-tab">
		<NcNoteCard v-if="showDocMdpWarning" type="warning">
			<!-- TRANSLATORS Warning shown when DocMDP certification forbids further edits/signers. -->
			{{ t('libresign', 'This document has been certified with no changes allowed. You cannot add more signers to this document.') }}
		</NcNoteCard>
		<NcNoteCard v-if="isOriginalFileDeleted" type="warning">
			<!-- TRANSLATORS Warning shown when the source file no longer exists, disabling signer and open-file actions. -->
			{{ t('libresign', 'The original file was deleted. You can no longer add signers or open it.') }}
		</NcNoteCard>
		<NcNoteCard v-if="hasSignersWithDisabledMethods" type="warning">
			<!-- TRANSLATORS Warning shown when at least one signer uses an identification method currently disabled by policy. -->
			{{ t('libresign', 'Some signers use identification methods that have been disabled. Please remove or update them before requesting signatures.') }}
		</NcNoteCard>
		<NcNoteCard v-if="shouldLoadDetail && isLoadingFileDetail" type="info">
			<!-- TRANSLATORS Status shown while the sidebar loads the list of signing participants. -->
			{{ t('libresign', 'Loading signer details\u00A0…') }}
		</NcNoteCard>
		<NcNoteCard v-if="showSignatureFlowPreferenceClearedNotice" type="info">
			<!-- TRANSLATORS Informational message shown when saved user preference was reset because policy hierarchy changed. -->
			{{ t('libresign', 'A previous signing order preference was removed because it is no longer compatible with higher-level policy.') }}
		</NcNoteCard>
		<template v-if="filesStore.canAddSigner() && !isOriginalFileDeleted">
			<NcButton
				v-if="!observerProfileEnabled"
				:variant="hasSigners ? 'secondary' : 'primary'"
				@click="addParticipant(PARTICIPANT_ROLE.SIGNER)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiAccountPlus" :size="20" />
				</template>
				<!-- TRANSLATORS Button to add a person who must sign this document. -->
				{{ t('libresign', 'Add signer') }}
			</NcButton>
			<!-- TRANSLATORS Accessible label and short menu name for adding a signer or an observer. -->
			<NcActions
				v-else
				:aria-label="t('libresign', 'Add participant')"
				:menu-name="t('libresign', 'Add')"
				:force-name="true"
				:variant="hasSigners ? 'secondary' : 'primary'">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" :size="20" />
				</template>
				<NcActionButton
					:close-after-click="true"
					@click="addParticipant(PARTICIPANT_ROLE.SIGNER)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiAccountPlus" :size="20" />
					</template>
					<!-- TRANSLATORS Participant who must sign the PDF; also used when a signer name is missing. -->
					{{ t('libresign', 'Signer') }}
				</NcActionButton>
				<NcActionButton
					:close-after-click="true"
					@click="addParticipant(PARTICIPANT_ROLE.OBSERVER)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiEyeOutline" :size="20" />
					</template>
					<!-- TRANSLATORS Participant who can follow the request without signing. -->
					{{ t('libresign', 'Observer') }}
				</NcActionButton>
			</NcActions>
		</template>
		<NcCheckboxRadioSwitch
			v-if="showPreserveOrder && !isOriginalFileDeleted"
			v-model="preserveOrder"
			type="switch"
			@update:modelValue="onPreserveOrderChange">
			<!-- TRANSLATORS Switch to require participants to sign in sequence. -->
			{{ t('libresign', 'Sign in order') }}
		</NcCheckboxRadioSwitch>
		<NcCheckboxRadioSwitch
			v-if="showRememberSignatureFlow && !isOriginalFileDeleted"
			v-model="rememberSignatureFlow"
			type="switch"
			@update:modelValue="onRememberSignatureFlowChange">
			<!-- TRANSLATORS Switch to remember this signing order for future requests. -->
			{{ t('libresign', 'Use this as my default signing order') }}
		</NcCheckboxRadioSwitch>
		<template v-if="showFooterTemplateSelector && !isOriginalFileDeleted">
			<NcCheckboxRadioSwitch
				v-for="option in footerTemplateSourceOptions"
				:key="option.value"
				v-model="selectedFooterTemplateSource"
				type="radio"
				name="footer-template-source"
				:value="option.value"
				@update:modelValue="onFooterTemplateSourceChange">
				{{ option.label }}
			</NcCheckboxRadioSwitch>
		</template>
		<NcCheckboxRadioSwitch
			v-if="showRememberFooterTemplate && !isOriginalFileDeleted"
			v-model="rememberFooterTemplate"
			type="switch"
			@update:modelValue="onRememberFooterTemplateChange">
			<!-- TRANSLATORS Switch to remember the selected PDF footer for future requests. -->
			{{ t('libresign', 'Use this as my default footer template') }}
		</NcCheckboxRadioSwitch>
		<NcCheckboxRadioSwitch
			v-if="showSignatureRejectionToggle && !isOriginalFileDeleted"
			v-model="allowSignatureRejection"
			type="switch"
			data-test="request-signature-rejection-toggle"
			@update:modelValue="onSignatureRejectionChange">
			<!-- TRANSLATORS Switch allowing signers to reject this specific signature request. -->
			{{ t('libresign', 'Allow signers to reject') }}
		</NcCheckboxRadioSwitch>
		<NcButton
			v-if="showViewOrderButton && !isOriginalFileDeleted"
			variant="tertiary"
			@click="showOrderDiagram = true">
			<template #icon>
				<NcIconSvgWrapper :path="mdiChartGantt" :size="20" />
			</template>
			<!-- TRANSLATORS Button to open a diagram of the sequence in which participants sign. -->
			{{ t('libresign', 'View signing order') }}
		</NcButton>
		<div
			v-if="(!shouldLoadDetail || isCurrentFileDetailed) && signingParticipants.length > 0"
			class="participants-section">
			<h3 class="participants-section__title">
				<!-- TRANSLATORS Section heading listing the people who must sign the document. -->
				{{ t('libresign', 'Signers') }}
			</h3>
			<Signers
				:event="participantListEvent"
				:role-filter="PARTICIPANT_ROLE.SIGNER"
				@signing-order-changed="debouncedSave">
				<template #actions="{signer, closeActions}">
					<template v-if="!isReadOnlyObserver && !isOriginalFileDeleted">
						<!-- TRANSLATORS Editable numeric field determining the position of this signer in the sequence. -->
						<NcActionInput
							v-if="canEditSigningOrder(signer)"
							:label="t('libresign', 'Signing order')"
							type="number"
							:model-value="signer.signingOrder || 1"
							@update:modelValue="updateSigningOrder(signer, $event)"
							@submit="confirmSigningOrder(signer); closeActions()"
							@blur="confirmSigningOrder(signer)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiOrderNumericAscending" :size="20" />
							</template>
						</NcActionInput>
						<NcActionButton
							v-if="canCustomizeMessage(signer)"
							:close-after-click="true"
							@click="customizeMessage(signer); closeActions()">
							<template #icon>
								<NcIconSvgWrapper :path="mdiMessageText" :size="20" />
							</template>
							<!-- TRANSLATORS Action to customize the notification message for a participant. -->
							{{ t('libresign', 'Customize message') }}
						</NcActionButton>
						<NcActionButton
							v-if="canDelete(signer)"
							aria-label="Delete"
							:close-after-click="true"
							@click="filesStore.deleteSigner(signer)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiDelete" :size="20" />
							</template>
							<!-- TRANSLATORS Action to remove this signer or observer from the request. -->
							{{ t('libresign', 'Delete') }}
						</NcActionButton>
						<NcActionButton
							v-if="canRequestSignature(signer)"
							:close-after-click="true"
							@click="requestSignatureForSigner(signer)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiSend" :size="20" />
							</template>
							<!-- TRANSLATORS Action to send the signature invitation to one participant. -->
							{{ t('libresign', 'Request signature') }}
						</NcActionButton>
						<NcActionButton
							v-if="canSendReminder(signer)"
							:disabled="isSendingNotification(signer)"
							:close-after-click="true"
							@click="sendNotify(signer)">
							<template #icon>
								<NcLoadingIcon v-if="isSendingNotification(signer)" :size="20" />
								<NcIconSvgWrapper v-else :path="mdiBell" :size="20" />
							</template>
							<!-- TRANSLATORS Action to remind a signer about the pending signature. -->
							{{ t('libresign', 'Send reminder') }}
						</NcActionButton>
					</template>
				</template>
			</Signers>
		</div>
		<div
			v-if="(!shouldLoadDetail || isCurrentFileDetailed) && observerParticipants.length > 0"
			class="participants-section">
			<h3 class="participants-section__title">
				<!-- TRANSLATORS Section heading listing observers who do not need to sign. -->
				{{ t('libresign', 'Observers') }}
			</h3>
			<Signers
				:event="participantListEvent"
				:role-filter="PARTICIPANT_ROLE.OBSERVER">
				<template #actions="{signer, closeActions}">
					<template v-if="!isReadOnlyObserver && !isOriginalFileDeleted">
						<NcActionButton
							v-if="canCustomizeMessage(signer)"
							:close-after-click="true"
							@click="customizeMessage(signer); closeActions()">
							<template #icon>
								<NcIconSvgWrapper :path="mdiMessageText" :size="20" />
							</template>
							<!-- TRANSLATORS Action to customize the notification message for a participant. -->
							{{ t('libresign', 'Customize message') }}
						</NcActionButton>
						<NcActionButton
							v-if="canDelete(signer)"
							aria-label="Delete"
							:close-after-click="true"
							@click="filesStore.deleteSigner(signer)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiDelete" :size="20" />
							</template>
							<!-- TRANSLATORS Action to remove this signer or observer from the request. -->
							{{ t('libresign', 'Delete') }}
						</NcActionButton>
						<NcActionButton
							v-if="canSendObserverNotification(signer)"
							:disabled="isSendingNotification(signer)"
							:close-after-click="true"
							@click="sendNotify(signer)">
							<template #icon>
								<NcLoadingIcon v-if="isSendingNotification(signer)" :size="20" />
								<NcIconSvgWrapper v-else :path="mdiBell" :size="20" />
							</template>
							<!-- TRANSLATORS Action to send a notification to an observer. -->
							{{ t('libresign', 'Send notification') }}
						</NcActionButton>
					</template>
				</template>
			</Signers>
		</div>
		<NcNoteCard
			v-for="item in notificationIssueItems"
			:key="item.id"
			:heading="notificationIssueHeading(item.issue)"
			:type="item.issue.type"
			:show-alert="true"
			class="notification-issue">
			<p class="notification-issue__signer">
				<strong><bdi dir="auto">{{ item.name }}</bdi></strong>
			</p>
			<p>{{ item.issue.message }}</p>
			<details v-if="item.issue.channels.length > 0" class="notification-issue__details">
				<!-- TRANSLATORS Expandable summary displaying the delivery status of notifications. -->
				<summary>{{ t('libresign', 'View sending details') }}</summary>
				<dl>
					<div v-for="channel in item.issue.channels" :key="channel.channel">
						<dt><bdi dir="auto">{{ notificationChannelName(channel.channel) }}</bdi></dt>
						<dd>{{ notificationChannelStateLabel(channel.state) }}</dd>
					</div>
				</dl>
			</details>
		</NcNoteCard>
		<NcFormBox v-if="isEnvelope && !isReadOnlyObserver" class="action-form-box">
			<NcButton
				wide
				variant="secondary"
				:disabled="hasLoading"
				@click="openManageFiles">
				<template #icon>
					<NcLoadingIcon v-if="hasLoading" :size="20" />
					<NcIconSvgWrapper v-else :path="mdiFileMultiple" :size="20" />
				</template>
				<!-- TRANSLATORS Button label in envelope mode. {count} is the number of files currently inside the envelope. -->
				{{ t('libresign', 'Manage files ({count})', { count: envelopeFilesCount }) }}
			</NcButton>
		</NcFormBox>
		<NcFormBox v-if="showSaveButton || showRequestButton || showViewPositionsButton" class="action-form-box">
			<NcButton
				v-if="showSaveButton"
				wide
				variant="secondary"
				:disabled="hasLoading"
				@click="save()">
				<template #icon>
					<NcLoadingIcon v-if="hasLoading" :size="20" />
					<NcIconSvgWrapper v-else-if="showsPositionEditor" :path="mdiPencil" :size="20" />
				</template>
				{{ saveButtonLabel }}
			</NcButton>
			<NcButton
				v-if="showViewPositionsButton"
				wide
				variant="secondary"
				:disabled="hasLoading"
				@click="viewSignaturePositions()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiEyeOutline" :size="20" />
				</template>
				<!-- TRANSLATORS Button label for observers to open signature positions in read-only mode. -->
				{{ t('libresign', 'View signature positions') }}
			</NcButton>
			<NcButton
				v-if="showRequestButton"
				wide
				:variant="filesStore.canSign() ? 'secondary' : 'primary'"
				:disabled="hasLoading"
				@click="request()">
				<template #icon>
					<NcLoadingIcon v-if="hasLoading" :size="20" />
					<NcIconSvgWrapper v-else :path="mdiSend" :size="20" />
				</template>
				<!-- TRANSLATORS Button to send the signature requests to all participants. -->
				{{ t('libresign', 'Request signatures') }}
			</NcButton>
		</NcFormBox>
		<SigningProgress
			v-if="showSigningProgress"
			:status="signingProgressStatus ?? FILE_STATUS.SIGNING_IN_PROGRESS"
			:status-text="signingProgressStatusText"
			:progress="signingProgress ?? undefined"
			:is-loading="hasLoading" />
		<NcFormBox v-if="filesStore.canSign()" class="action-form-box">
			<NcButton
				wide
				variant="primary"
				:disabled="hasLoading"
				@click="sign()">
				<template #icon>
					<NcLoadingIcon v-if="hasLoading" :size="20" />
					<NcIconSvgWrapper v-else :path="mdiPencil" :size="20" />
				</template>
				<!-- TRANSLATORS Button allowing the current user to sign the prepared document. -->
				{{ t('libresign', 'Sign document') }}
			</NcButton>
		</NcFormBox>
		<NcFormBox class="action-form-box">
			<NcButton
				v-if="filesStore.canValidate()"
				wide
				variant="secondary"
				@click="validationFile()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiInformation" :size="20" />
				</template>
				<!-- TRANSLATORS Button to display information about the document signature validation. -->
				{{ t('libresign', 'Validation info') }}
			</NcButton>
			<NcButton
				v-if="!isEnvelope && !isOriginalFileDeleted"
				wide
				variant="secondary"
				@click="openFile()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFileDocument" :size="20" />
				</template>
				<!-- TRANSLATORS Button opening the current PDF in the viewer. -->
				{{ t('libresign', 'Open file') }}
			</NcButton>
		</NcFormBox>
		<VisibleElements />
		<NcModal
			v-if="modalSrc"
			size="full"
			:name="fileName"
			:close-button-outside="true"
			@close="closeModal()">
			<iframe :src="modalSrc" class="iframe" />
		</NcModal>
		<NcDialog
			v-if="filesStore.identifyingSigner"
			id="request-signature-identify-signer"
			:size="size"
			:name="modalTitle"
			@closing="filesStore.disableIdentifySigner()">
			<NcAppSidebar
				:name="modalTitle"
				:active="activeTab"
				@update:active="onTabChange">
				<NcAppSidebarTab
					v-for="method in enabledMethods"
					:id="`tab-${method.name}`"
					:key="method.name"
					:name="method.friendly_name ?? method.name">
					<template #icon>
						<NcIconSvgWrapper
							:size="20"
							:svg="getSvgIcon(method.name)" />
					</template>
					<IdentifySigner
						:signer-to-edit="signerToEdit"
						:placeholder="method.friendly_name"
						:method="method.name"
						:methods="methods"
						:allow-self="participantRoleToAdd === PARTICIPANT_ROLE.SIGNER && canIncludeMyself"
						:participant-role="participantRoleToAdd"
						:disabled="isSignerMethodDisabled" />
				</NcAppSidebarTab>
			</NcAppSidebar>
		</NcDialog>
		<!-- TRANSLATORS Title of the dialog confirming that signature invitations will be sent. -->
		<NcDialog
			v-if="showConfirmRequest"
			:name="t('libresign', 'Confirm')"
			@closing="closeConfirmRequestDialog">
			<p>
				{{ confirmSendSignatureRequestMessage }}
			</p>
			<template v-if="showMissingVisibleSignatureWarningForFullRequest">
				<p>
					<!-- TRANSLATORS Explanation in confirmation dialog when signers have no visible signature field. -->
					{{ t('libresign', 'Some signers have no visible signature field.') }}
				</p>
				<p>
					<!-- TRANSLATORS Additional context explaining that digital signatures without visible fields are valid. -->
					{{ t('libresign', 'A PDF can be digitally signed without showing a signature on the page. The digital signatures will still be added to the PDF and can be validated.') }}
				</p>
				<p>
					<strong>
						<!-- TRANSLATORS Section header listing signers who do not have a visible signature field. -->
						{{ t('libresign', 'No visible signature:') }}
					</strong>
				</p>
				<ul>
					<li
						v-for="(signer, index) in signersWithoutVisibleSignatureForFullRequest"
						:key="signer.signRequestId ?? signer.email ?? signer.displayName ?? index">
						{{ signer.displayName || signer.email }}
					</li>
				</ul>
				<NcCheckboxRadioSwitch
					v-model="disableMissingVisibleSignatureWarning"
					type="checkbox">
					<!-- TRANSLATORS Checkbox label to suppress future warnings about missing visible signature fields. -->
					{{ t('libresign', 'Do not warn me again when signers have no visible signature field') }}
				</NcCheckboxRadioSwitch>
				<p class="missing-visible-signature-hint">
					<!-- TRANSLATORS Helper text explaining where to re-enable the suppressed warning. -->
					{{ t('libresign', 'You can enable this warning again in LibreSign preferences.') }}
				</p>
			</template>
			<template #actions>
				<NcButton @click="closeConfirmRequestDialog">
					<!-- TRANSLATORS Button closing the request confirmation without sending invitations. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="hasLoading"
					@click="confirmRequest">
					<template #icon>
						<NcLoadingIcon v-if="hasLoading" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiSend" :size="20" />
					</template>
					<!-- TRANSLATORS Button to confirm sending the signature invitation. -->
					{{ t('libresign', 'Send') }}
				</NcButton>
			</template>
		</NcDialog>
		<!-- TRANSLATORS Title of the dialog confirming that signature invitations will be sent. -->
		<NcDialog
			v-if="showConfirmRequestSigner"
			:name="t('libresign', 'Confirm')"
			@closing="closeConfirmRequestSignerDialog">
			<p>
				{{ confirmSendSignatureRequestMessage }}
			</p>
			<template v-if="showMissingVisibleSignatureWarningForSingleSigner">
				<p>
					<!-- TRANSLATORS Explanation in confirmation dialog when signers have no visible signature field. -->
					{{ t('libresign', 'Some signers have no visible signature field.') }}
				</p>
				<p>
					<!-- TRANSLATORS Additional context explaining that digital signatures without visible fields are valid. -->
					{{ t('libresign', 'A PDF can be digitally signed without showing a signature on the page. Their digital signatures will still be added to the PDF and can be validated.') }}
				</p>
				<p>
					<strong>
						<!-- TRANSLATORS Section header listing signers who do not have a visible signature field. -->
						{{ t('libresign', 'No visible signature:') }}
					</strong>
				</p>
				<ul>
					<li
						v-for="(signer, index) in signersWithoutVisibleSignatureForSingleSigner"
						:key="signer.signRequestId ?? signer.email ?? signer.displayName ?? index">
						{{ signer.displayName || signer.email }}
					</li>
				</ul>
				<NcCheckboxRadioSwitch
					v-model="disableMissingVisibleSignatureWarning"
					type="checkbox">
					<!-- TRANSLATORS Checkbox label to suppress future warnings about missing visible signature fields. -->
					{{ t('libresign', 'Do not warn me again when signers have no visible signature field') }}
				</NcCheckboxRadioSwitch>
				<p class="missing-visible-signature-hint">
					<!-- TRANSLATORS Helper text explaining where to re-enable the suppressed warning. -->
					{{ t('libresign', 'You can enable this warning again in LibreSign preferences.') }}
				</p>
			</template>
			<template #actions>
				<NcButton @click="closeConfirmRequestSignerDialog">
					<!-- TRANSLATORS Button closing the request confirmation without sending invitations. -->
					{{ t('libresign', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="hasLoading"
					@click="confirmRequestSigner">
					<template #icon>
						<NcLoadingIcon v-if="hasLoading" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiSend" :size="20" />
					</template>
					<!-- TRANSLATORS Button to confirm sending the signature invitation. -->
					{{ t('libresign', 'Send') }}
				</NcButton>
			</template>
		</NcDialog>
		<!-- TRANSLATORS Title of the window showing the signing sequence. -->
		<NcDialog
			v-if="showOrderDiagram"
			:name="t('libresign', 'Signing order diagram')"
			size="large"
			@closing="showOrderDiagram = false">
			<SigningOrderDiagram
				:signers="signingOrderDiagramSigners"
				:sender-name="currentUserDisplayName" />
			<template #actions>
				<NcButton @click="showOrderDiagram = false">
					<!-- TRANSLATORS Button closing the signing order diagram. -->
					{{ t('libresign', 'Close') }}
				</NcButton>
			</template>
		</NcDialog>
		<EnvelopeFilesList
			:open="showEnvelopeFilesDialog"
			@close="showEnvelopeFilesDialog = false" />
	</div>
</template>

<script setup lang="ts">

import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref, unref, watch } from 'vue'

import debounce from 'debounce'

import {
	mdiAccountPlus,
	mdiBell,
	mdiChartGantt,
	mdiDelete,
	mdiEyeOutline,
	mdiFileDocument,
	mdiFileMultiple,
	mdiInformation,
	mdiMessageText,
	mdiOrderNumericAscending,
	mdiPencil,
	mdiPlus,
	mdiSend,
} from '@mdi/js'

import svgAccount from '@mdi/svg/svg/account.svg?raw'
import svgEmail from '@mdi/svg/svg/email.svg?raw'
import svgSms from '@mdi/svg/svg/message-processing.svg?raw'
import svgWhatsapp from '@mdi/svg/svg/whatsapp.svg?raw'
import svgXmpp from '@mdi/svg/svg/xmpp.svg?raw'

import { getCurrentUser } from '@nextcloud/auth'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import type { Event as NextcloudEvent, EventHandler } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import EnvelopeFilesList from './EnvelopeFilesList.vue'
import IdentifySigner from '../Request/IdentifySigner.vue'
import Signers from '../Signers/Signers.vue'
import SigningOrderDiagram from '../SigningOrder/SigningOrderDiagram.vue'
import SigningProgress from '../RequestSigningProgress.vue'
import VisibleElements from '../Request/VisibleElements.vue'

import svgSignal from '../../../img/logo-signal-app.svg?raw'
import svgTelegram from '../../../img/logo-telegram-app.svg?raw'
import { FILE_STATUS, SIGN_REQUEST_STATUS } from '../../constants.js'
import { getSignRequestStatusText } from '../../utils/getSignRequestStatusText.ts'
import {
	countSigningParticipants,
	filterParticipantsByRole,
	isObserverParticipant,
	isSigningParticipant,
	PARTICIPANT_ROLE,
} from '../../utils/participantRole.ts'
import type { ParticipantRole } from '../../utils/participantRole.ts'
import { getSigningRouteUuid, getValidationRouteUuid, mergeSignDocumentForRoute } from '../../utils/signRequestUuid.ts'
import { openDocument } from '../../utils/viewer.js'
import router from '../../router/router'
import { useFilesStore } from '../../store/files.js'
import { canIncludeCurrentAccount } from '../../services/selfSigning.ts'
import { usePoliciesStore } from '../../store/policies'
import { useSidebarStore } from '../../store/sidebar.js'
import { useSignStore } from '../../store/sign.js'
import { useUserConfigStore } from '../../store/userconfig.js'
import { startLongPolling } from '../../services/longPolling'
import { newNotificationRequestId, submitAndWatchNotification } from '../../services/notificationDeliveryStatus'
import type { NotificationStatus } from '../../services/notificationDeliveryStatus'
import {
	getSignersWithoutVisibleSignatureElements,
	getVisibleElementsFromDocument,
} from '../../services/visibleElementsService'
import type { DocumentLike } from '../../services/visibleElementsService'
import { useSigningOrder } from '../../composables/useSigningOrder.js'
import logger from '../../logger.js'
import {
	normalizeIdentifyMethodsPolicy,
} from '../../views/Settings/PolicyWorkbench/settings/identify-methods/model'
import type { IdentifyMethodPolicyEntry } from '../../views/Settings/PolicyWorkbench/settings/identify-methods/model'
import {
	buildFooterTemplateSourceOptions,
	resolveFooterPolicyPayloadForRequest,
} from '../../views/Settings/PolicyWorkbench/settings/signature-footer/model'
import type {
	FooterTemplateSource,
	FooterTemplateSourceOption,
} from '../../views/Settings/PolicyWorkbench/settings/signature-footer/model'
import {
	resolveSignatureFlowMode,
	resolveSignatureFlowPayloadForRequest,
} from '../../views/Settings/PolicyWorkbench/settings/signature-flow/model'
import type { SignatureFlowMode } from '../../views/Settings/PolicyWorkbench/settings/signature-flow/model'
import {
	SIGNATURE_REJECTION_ENABLED_KEY,
} from '../../views/Settings/PolicyWorkbench/settings/signature-rejection/model'
import {
	canRequesterConfigureSignatureRejection,
	extractDocumentRejectionPolicySnapshot,
	resolveInitialRequestSignatureRejectionChoice,
	resolveSignatureRejectionPayloadForRequest,
} from '../../helpers/signatureRejection'
import type { DocumentWithRejectionMetadata } from '../../helpers/signatureRejection'
import type { components, operations } from '../../types/openapi/openapi'
import type {
	IdentifyMethodRecord,
	LibresignCapabilities as RequestSignatureTabCapabilities,
} from '../../types/index'

type FilesStoreContract = ReturnType<typeof useFilesStore>
type EditableRequestFile = ReturnType<FilesStoreContract['getEditableFile']>
type EditableRequestSigner = NonNullable<NonNullable<EditableRequestFile['signers']>[number]>

type LoadedDocumentState = EditableRequestFile

type IdentifySignerMethod = Pick<IdentifyMethodRecord, 'method' | 'value'>
type IdentifySignerToEdit = {
	localKey?: string
	displayName?: string
	description?: string
	participantRole?: ParticipantRole
	identifyMethods?: IdentifySignerMethod[]
	deviceGeolocationRequired?: boolean
	metadata?: {
		deviceGeolocationRequirement?: string
	}
}
type SigningOrderDiagramSigner = {
	displayName?: string
	signed?: boolean
	signingOrder?: number
}
type PollingStatusData = {
	status: number
	statusText?: string
	progress?: components['schemas']['ProgressPayload']
}
type RequestSignatureErrorData = operations['request_signature-request-signature']['responses'][422]['content']['application/json']['ocs']['data']
type UpdateSignatureErrorData = operations['request_signature-update-signature-request']['responses'][422]['content']['application/json']['ocs']['data']
type DeleteRequestSignatureErrorData = operations['request_signature-remove-signer']['responses'][422]['content']['application/json']['ocs']['data']
type NotifySignerErrorData = operations['notify-signer']['responses'][422 | 502 | 500]['content']['application/json']['ocs']['data']
type OcsErrorData = RequestSignatureErrorData | UpdateSignatureErrorData | DeleteRequestSignatureErrorData | NotifySignerErrorData

defineOptions({
	name: 'RequestSignatureTab',
})

const props = withDefaults(defineProps<{
	useModal?: boolean
}>(), {
	useModal: false,
})

const filesStore = useFilesStore()
const policiesStore = usePoliciesStore()
const signStore = useSignStore()
const sidebarStore = useSidebarStore()
const userConfigStore = useUserConfigStore() as ReturnType<typeof useUserConfigStore> & {
	files_list_signer_identify_tab?: string
}
const { normalizeSigningOrders, recalculateSigningOrders } = useSigningOrder()
const capabilities = getCapabilities() as RequestSignatureTabCapabilities
const EMPTY_DOCUMENT_STATE: LoadedDocumentState = {}
const EMPTY_IDENTIFY_METHODS: IdentifyMethodPolicyEntry[] = []

const hasLoading = ref(false)
const pendingNotificationIds = ref<number[]>([])
type NotificationIssue = {
	type: 'warning' | 'error'
	message: string
	channels: NotificationStatus['channels']
}
const notificationIssues = ref<Record<number, NotificationIssue>>({})
const notificationControllers = new Map<number, AbortController>()
const isLoadingFileDetail = ref(false)
const signerToEdit = ref<IdentifySignerToEdit>({})
const modalSrc = ref('')
const documentData = ref<LoadedDocumentState>(loadState<LoadedDocumentState>('libresign', 'file_info', EMPTY_DOCUMENT_STATE))
const methods = ref<IdentifyMethodPolicyEntry[]>(EMPTY_IDENTIFY_METHODS)
const showConfirmRequest = ref(false)
const showConfirmRequestSigner = ref(false)
const disableMissingVisibleSignatureWarning = ref(false)
const selectedSigner = ref<EditableRequestSigner | null>(null)
const activeTab = ref('')
const preserveOrder = ref(false)
const rememberSignatureFlow = ref(false)
const rememberFooterTemplate = ref(false)
const selectedFooterTemplateSource = ref<FooterTemplateSource>('effective')
const allowSignatureRejection = ref(false)
const localRejectionChoices = new Map<number, { value: boolean, version: number }>()
let rejectionEditVersion = 0
let pendingRejectionSave: { fileId: number, version: number } | null = null
const showOrderDiagram = ref(false)
const showEnvelopeFilesDialog = ref(false)
const participantRoleToAdd = ref<ParticipantRole>(PARTICIPANT_ROLE.SIGNER)
const signingProgress = ref<components['schemas']['ProgressPayload'] | null>(null)
const signingProgressStatus = ref<number | null>(null)
const signingProgressStatusText = ref('')
const stopPollingFunction = ref<null | (() => void)>(null)

const signatureFlowPolicy = computed(() => policiesStore.getPolicy('signature_flow'))
const footerPolicy = computed(() => policiesStore.getPolicy('add_footer'))
const signatureRejectionPolicy = computed(() => policiesStore.getPolicy(SIGNATURE_REJECTION_ENABLED_KEY))
const observerProfilePolicy = computed(() => policiesStore.getPolicy('enable_observer_profile'))
const observerProfileEnabled = computed(() => observerProfilePolicy.value?.effectiveValue === true)
const canChooseSigningOrderAtRequestLevel = computed(() => policiesStore.canUseRequestOverride('signature_flow'))
const canChooseFooterTemplateAtRequestLevel = computed(() => policiesStore.canUseRequestOverride('add_footer'))
const canChooseSignatureRejectionAtRequestLevel = computed(() => canRequesterConfigureSignatureRejection(signatureRejectionPolicy.value))
const isAdminFlowForced = computed(() => !canChooseSigningOrderAtRequestLevel.value)
// Once sent, a request keeps its signature flow and footer even if it returns to draft, so the status alone does not tell.
const isPolicySnapshotFrozen = computed(() => filesStore.getFile()?.policySnapshotFrozen === true)

watch(() => policiesStore.getEffectiveValue('identify_methods'), (value) => {
	methods.value = normalizeIdentifyMethodsPolicy(value)
}, { immediate: true })

const signatureFlow = computed(() => {
	const file = filesStore.getFile()
	const resolvedPolicy = resolveSignatureFlowMode(signatureFlowPolicy.value?.effectiveValue)
	const fileFlow = file?.signatureFlow
	const resolvedFileFlow = resolveSignatureFlowMode(fileFlow)

	if (isPolicySnapshotFrozen.value) {
		return resolvedFileFlow ?? 'none'
	}

	if (!canChooseSigningOrderAtRequestLevel.value && resolvedPolicy && resolvedPolicy !== 'none') {
		return resolvedPolicy
	}

	if (resolvedFileFlow && resolvedFileFlow !== 'none') {
		return resolvedFileFlow
	}

	if (resolvedPolicy && resolvedPolicy !== 'none') {
		return resolvedPolicy
	}

	return 'parallel'
})

const canSaveSignatureFlowPreference = computed(() => signatureFlowPolicy.value?.canSaveAsUserDefault ?? false)
const canSaveFooterPreference = computed(() => footerPolicy.value?.canSaveAsUserDefault ?? false)
const isOrderedNumeric = computed(() => signatureFlow.value === 'ordered_numeric')
const hasSigners = computed(() => filesStore.hasSigners(filesStore.getFile()))
const totalSigners = computed(() => Number(filesStore.getFile()?.signersCount || filesStore.getFile()?.signers?.length || 0))
const signingParticipants = computed(() => filterParticipantsByRole(filesStore.getFile()?.signers, PARTICIPANT_ROLE.SIGNER))
const observerParticipants = computed(() => filterParticipantsByRole(filesStore.getFile()?.signers, PARTICIPANT_ROLE.OBSERVER))
const signingParticipantCount = computed(() => countSigningParticipants(filesStore.getFile()?.signers))
const isWarnWithoutVisibleSignatureEnabled = computed(() => {
	const preferenceValue = unref(userConfigStore.warn_without_visible_signature_fields)
	return preferenceValue !== false
})
const signersWithoutVisibleSignatureForFullRequest = computed(() => {
	const file = filesStore.getFile() as DocumentLike | null
	return getSignersWithoutVisibleSignatureElements(file, signingParticipants.value)
})
const showMissingVisibleSignatureWarningForFullRequest = computed(() => {
	return isWarnWithoutVisibleSignatureEnabled.value
		&& signersWithoutVisibleSignatureForFullRequest.value.length > 0
})
const signersWithoutVisibleSignatureForSingleSigner = computed(() => {
	if (!selectedSigner.value) {
		return []
	}
	const file = filesStore.getFile() as DocumentLike | null
	return getSignersWithoutVisibleSignatureElements(file, [selectedSigner.value])
})
const showMissingVisibleSignatureWarningForSingleSigner = computed(() => {
	return isWarnWithoutVisibleSignatureEnabled.value
		&& signersWithoutVisibleSignatureForSingleSigner.value.length > 0
})
const isOriginalFileDeleted = computed(() => filesStore.isOriginalFileDeleted())
const currentFile = computed<EditableRequestFile | null>(() => (filesStore.getFile() as EditableRequestFile | null) ?? null)
const isCurrentFileDetailed = computed(() => currentFile.value?.detailsLoaded === true)
const notificationIssueItems = computed(() => Object.entries(notificationIssues.value).map(([id, issue]) => ({
	id: Number(id),
	// TRANSLATORS Participant who must sign the PDF; also used when a signer name is missing.
	name: currentFile.value?.signers?.find(signer => signer.signRequestId === Number(id))?.displayName || t('libresign', 'Signer'),
	issue,
})))

function notificationIssueHeading(issue: NotificationIssue): string {
	return issue.type === 'error'
		// TRANSLATORS Heading indicating that delivery of a participant notification failed.
		? t('libresign', 'Notification not sent')
		// TRANSLATORS Heading asking the requester to review a notification delivery issue.
		: t('libresign', 'Check notification')
}

function notificationIssueFromStatus(status: NotificationStatus | null): NotificationIssue {
	const channels = status?.channels ?? []
	const allFailed = channels.length > 0 && channels.every(channel => channel.state === 'failed' || channel.state === 'canceled')
	return {
		type: allFailed ? 'error' : 'warning',
		message: allFailed
			// TRANSLATORS Every delivery method failed or was canceled.
			? t('libresign', 'Could not send the notification. Check the request before trying again.')
			: status?.status === 'attention_required'
				// TRANSLATORS At least one delivery method has an uncertain or failed result. Retrying may cause duplicates.
				? t('libresign', 'Some notifications may not have been sent. Check with the signer before trying again.')
				// TRANSLATORS The result of the sending request is unknown. Retrying may send a duplicate.
				: t('libresign', 'Could not check whether the notification was sent. Ask the signer before trying again.'),
		channels,
	}
}

function notificationChannelName(channel: string): string {
	switch (channel) {
		case 'mail':
			// TRANSLATORS Name of the email notification channel.
			return t('libresign', 'Email')
		case 'gateway':
			// TRANSLATORS Generic name for a messaging-based notification channel.
			return t('libresign', 'Messaging service')
		case 'nextcloud':
			// TRANSLATORS Name of the notification channel internal to Nextcloud.
			return t('libresign', 'Nextcloud notification')
		default:
			return channel
	}
}

function notificationChannelStateLabel(state: string): string {
	switch (state) {
		case 'accepted':
			// TRANSLATORS Notification status showing that a message was handed off for delivery.
			return t('libresign', 'Sent for delivery')
		case 'sending':
		case 'pending':
			// TRANSLATORS Notification status shown while delivery is in progress.
			return t('libresign', 'Sending')
		case 'unknown':
			// TRANSLATORS Notification status when delivery has not been confirmed.
			return t('libresign', 'Not confirmed')
		case 'failed':
			// TRANSLATORS Notification status when no notification was sent.
			return t('libresign', 'Not sent')
		case 'canceled':
			// TRANSLATORS Notification status when a message was canceled.
			return t('libresign', 'Canceled')
		default:
			// TRANSLATORS Notification status when its delivery information cannot be retrieved.
			return t('libresign', 'Status unavailable')
	}
}

function resetNotificationTracking(): void {
	for (const controller of notificationControllers.values()) {
		controller.abort()
	}
	notificationControllers.clear()
	pendingNotificationIds.value = []
	notificationIssues.value = {}
}

watch(() => currentFile.value?.id, resetNotificationTracking)
const shouldLoadDetail = computed(() => totalSigners.value > 0)
const showSigningOrderOptions = computed(() => !isOriginalFileDeleted.value && isCurrentFileDetailed.value && hasSigners.value && filesStore.canSave() && canChooseSigningOrderAtRequestLevel.value)
const showPreserveOrder = computed(() => !isOriginalFileDeleted.value && isCurrentFileDetailed.value && signingParticipantCount.value > 1 && filesStore.canSave() && canChooseSigningOrderAtRequestLevel.value && !isPolicySnapshotFrozen.value)
const showRememberSignatureFlow = computed(() => showPreserveOrder.value && canSaveSignatureFlowPreference.value)
const footerTemplateSourceOptions = computed<FooterTemplateSourceOption[]>(() => {
	return buildFooterTemplateSourceOptions(footerPolicy.value, {
		// TRANSLATORS Option label selecting the footer template saved by the current user.
		mySavedTemplate: t('libresign', 'My saved footer template'),
		// TRANSLATORS Option label selecting footer template configured by administrators/policy.
		configuredTemplate: t('libresign', 'Configured footer template'),
		// TRANSLATORS Option label selecting system default footer template when no custom template applies.
		defaultTemplate: t('libresign', 'Default footer template'),
	})
})
const showFooterTemplateSelector = computed(() => {
	return !isOriginalFileDeleted.value
		&& isCurrentFileDetailed.value
		&& filesStore.canSave()
		&& canChooseFooterTemplateAtRequestLevel.value
		&& !isPolicySnapshotFrozen.value
		&& footerTemplateSourceOptions.value.length > 1
})
const showRememberFooterTemplate = computed(() => showFooterTemplateSelector.value && canSaveFooterPreference.value)
const showSignatureRejectionToggle = computed(() => {
	return !isOriginalFileDeleted.value
		&& (!shouldLoadDetail.value || isCurrentFileDetailed.value)
		&& filesStore.canSave()
		&& canChooseSignatureRejectionAtRequestLevel.value
		&& !isPolicySnapshotFrozen.value
})
const isReadOnlyObserver = computed(() => filesStore.isObservingOnly())
const participantListEvent = computed(() => {
	if (isReadOnlyObserver.value || isOriginalFileDeleted.value) {
		return ''
	}
	return 'libresign:edit-signer'
})
const showViewOrderButton = computed(() => !isOriginalFileDeleted.value && isCurrentFileDetailed.value && isOrderedNumeric.value && signingParticipantCount.value > 1 && hasSigners.value && (filesStore.canRequestSign || isReadOnlyObserver.value))
const shouldShowOrderedOptions = computed(() => isOrderedNumeric.value && signingParticipantCount.value > 1)
const showSignatureFlowPreferenceClearedNotice = computed(() => signatureFlowPolicy.value?.preferenceWasCleared ?? false)
const currentUserDisplayName = computed(() => getCurrentUser()?.displayName || '')
const canIncludeMyself = computed(() => canIncludeCurrentAccount(
	filesStore,
	policiesStore.getEffectiveValue('identify_methods'),
))

const showDocMdpWarning = computed(() => filesStore.isDocMdpNoChangesAllowed() && !filesStore.canAddSigner())
const fileName = computed(() => filesStore.getSelectedFileView()?.name ?? '')
const isEnvelope = computed(() => filesStore.getFile()?.nodeType === 'envelope')
const envelopeFilesCount = computed(() => filesStore.getFile()?.filesCount || 0)
const size = computed(() => window.matchMedia('(max-width: 512px)').matches ? 'full' : 'normal')
// TRANSLATORS Confirmation question shown before dispatching signature requests to signers.
const confirmSendSignatureRequestMessage = t('libresign', 'Send signature request?')
const modalTitle = computed(() => Object.keys(signerToEdit.value).length > 0
	? (isObserverParticipant(signerToEdit.value)
		// TRANSLATORS Dialog title when editing an existing observer entry in the request.
		? t('libresign', 'Edit observer')
		// TRANSLATORS Dialog title when editing an existing signer entry in the request.
		: t('libresign', 'Edit signer'))
	: (participantRoleToAdd.value === PARTICIPANT_ROLE.OBSERVER
		// TRANSLATORS Dialog title when adding a new observer entry to the request.
		? t('libresign', 'Add new observer')
		// TRANSLATORS Dialog title when adding a new signer entry to the request.
		: t('libresign', 'Add new signer')))
const showSigningProgress = computed(() => signingProgressStatus.value === FILE_STATUS.SIGNING_IN_PROGRESS)
const signingOrderDiagramSigners = computed<SigningOrderDiagramSigner[]>(() => {
	const signers = signingParticipants.value || []
	return signers.map((signer: EditableRequestSigner) => ({
		displayName: signer.displayName,
		signed: isSignerSigned(signer),
		signingOrder: signer.signingOrder,
	}))
})

function getSignatureFlowPayloadForSave(): SignatureFlowMode | null {
	const resolvedFlow = resolveSignatureFlowMode(signatureFlow.value)
	return resolveSignatureFlowPayloadForRequest(canChooseSigningOrderAtRequestLevel.value, resolvedFlow, isPolicySnapshotFrozen.value)
}

function getFooterPolicyPayloadForSave(): string | null {
	return resolveFooterPolicyPayloadForRequest(
		canChooseFooterTemplateAtRequestLevel.value,
		footerTemplateSourceOptions.value,
		selectedFooterTemplateSource.value,
		isPolicySnapshotFrozen.value,
	)
}

function getSignatureRejectionPayloadForSave(): boolean | null {
	return resolveSignatureRejectionPayloadForRequest(
		canChooseSignatureRejectionAtRequestLevel.value,
		allowSignatureRejection.value,
		isPolicySnapshotFrozen.value,
	)
}

function getPolicyPayloadForSave(): { overrides: Record<string, string | boolean> } | null {
	const overrides: Record<string, string | boolean> = {}
	const signatureFlow = getSignatureFlowPayloadForSave()
	if (signatureFlow) {
		overrides.signature_flow = signatureFlow
	}
	const footerPolicyValue = getFooterPolicyPayloadForSave()
	if (footerPolicyValue) {
		overrides.add_footer = footerPolicyValue
	}
	const rejectionEnabled = getSignatureRejectionPayloadForSave()
	if (rejectionEnabled !== null) {
		overrides[SIGNATURE_REJECTION_ENABLED_KEY] = rejectionEnabled
	}

	return Object.keys(overrides).length > 0 ? { overrides } : null
}

async function saveFooterTemplatePreference(footerPolicyValue: string): Promise<void> {
	try {
		await policiesStore.saveUserPreference('add_footer', footerPolicyValue)
		syncRememberFooterTemplateWithPolicy()
	} catch (error: unknown) {
		// TRANSLATORS Error when saving the chosen default footer template fails.
		showRequestError(error, t('libresign', 'Failed to save footer template preference'))
		rememberFooterTemplate.value = false
	}
}

async function onRememberFooterTemplateChange(value: boolean): Promise<void> {
	const previousValue = rememberFooterTemplate.value
	rememberFooterTemplate.value = value
	if (!canSaveFooterPreference.value) {
		return
	}

	try {
		if (value) {
			const footerPolicyValue = getFooterPolicyPayloadForSave()
			if (footerPolicyValue) {
				await saveFooterTemplatePreference(footerPolicyValue)
			}
			return
		}

		await policiesStore.clearUserPreference('add_footer')
		syncRememberFooterTemplateWithPolicy()
	} catch (error: unknown) {
		// TRANSLATORS Error when removing the saved default footer template fails.
		showRequestError(error, t('libresign', 'Failed to clear footer template preference'))
		rememberFooterTemplate.value = previousValue
	}
}

function getSignerMethod(signer: { identifyMethods?: Array<Pick<IdentifyMethodRecord, 'method'>> }): string | undefined {
	return signer.identifyMethods?.[0]?.method
}

function toIdentifySignerToEdit(signer: EditableRequestSigner): IdentifySignerToEdit {
	const identifyMethods = signer.identifyMethods?.map((method: IdentifyMethodRecord) => ({
		method: method.method,
		value: method.value ?? '',
	}))

	return {
		localKey: signer.localKey,
		displayName: signer.displayName,
		description: signer.description ?? undefined,
		participantRole: signer.participantRole as ParticipantRole | undefined,
		...(typeof signer.deviceGeolocationRequired === 'boolean'
			? { deviceGeolocationRequired: signer.deviceGeolocationRequired }
			: {}),
		...(signer.metadata?.deviceGeolocationRequirement
			? { metadata: { deviceGeolocationRequirement: signer.metadata.deviceGeolocationRequirement } }
			: {}),
		...(identifyMethods?.length ? { identifyMethods } : {}),
	}
}

function getMethodConfig(methodName: string | undefined): IdentifyMethodPolicyEntry | undefined {
	if (!methodName) {
		return undefined
	}
	return methods.value.find(method => method.name === methodName)
}

function getOcsErrorData(error: unknown): OcsErrorData | null {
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

	return ocs.data as OcsErrorData
}

function showRequestError(error: unknown, fallbackMessage: string): void {
	const data = getOcsErrorData(error)
	if (typeof data !== 'object' || data === null) {
		showError(fallbackMessage)
		return
	}

	const payload = data as Record<string, unknown>
	if (typeof payload.message === 'string' && payload.message.length > 0) {
		showError(payload.message)
		return
	}

	if (Array.isArray(payload.messages) && payload.messages.length > 0) {
		payload.messages.forEach((currentMessage) => {
			if (
				typeof currentMessage === 'object'
				&& currentMessage !== null
				&& 'message' in currentMessage
				&& typeof currentMessage.message === 'string'
			) {
				showError(currentMessage.message)
			}
		})
		return
	}

	if (Array.isArray(payload.errors) && payload.errors.length > 0) {
		payload.errors.forEach((currentError) => {
			if (
				typeof currentError === 'object'
				&& currentError !== null
				&& 'message' in currentError
				&& typeof currentError.message === 'string'
			) {
				showError(currentError.message)
			}
		})
		return
	}

	showError(fallbackMessage)
}

function showSaveSignatureRequestFailure(response: unknown, fallbackMessage: string): void {
	if (typeof response === 'object'
		&& response !== null
		&& 'success' in response
		&& response.success === false) {
		const message = 'message' in response && typeof response.message === 'string' && response.message.length > 0
			? response.message
			: fallbackMessage
		showError(message)
		return
	}

	showError(fallbackMessage)
}

function isSaveSignatureRequestFailure(response: unknown): response is { success: false, message?: string } {
	return typeof response === 'object'
		&& response !== null
		&& 'success' in response
		&& response.success === false
}

function isSignerSigned(signer: Partial<EditableRequestSigner>) {
	if (Array.isArray(signer?.signed)) {
		return signer.signed.length > 0
	}
	return !!signer?.signed
}

const canEditSigningOrder = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value || isObserverParticipant(signer)) {
		return false
	}
	const minSigners = isAdminFlowForced.value ? 1 : 2
	return isOrderedNumeric.value && signingParticipantCount.value >= minSigners && filesStore.canSave() && !isSignerSigned(signer)
})

const canDelete = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value) {
		return false
	}
	return filesStore.canSave() && !isSignerSigned(signer)
})

function canSignerActInOrder(signer: Partial<EditableRequestSigner>) {
	if (isIdentifyMethodDisabled(getSignerMethod(signer))) {
		return false
	}

	if (!isOrderedNumeric.value) {
		return true
	}

	const file = filesStore.getFile()
	const signerOrder = signer.signingOrder || 1
	const signers = Array.isArray(file?.signers) ? file.signers.filter(isSigningParticipant) : []
	const hasPendingLowerOrder = signers.some((currentSigner: EditableRequestSigner) => {
		const otherOrder = currentSigner.signingOrder || 1
		return otherOrder < signerOrder && !isSignerSigned(currentSigner)
	})

	return !hasPendingLowerOrder
}

const canCustomizeMessage = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value) {
		return false
	}
	if (!filesStore.canRequestSign) {
		return false
	}
	if (isSignerSigned(signer) || !signer.signRequestId || signer.me) {
		return false
	}

	const method = getSignerMethod(signer)
	if (method === 'account' && !signer.acceptsEmailNotifications) {
		return false
	}

	if (!canSignerActInOrder(signer)) {
		return false
	}

	return !!method
})

const canRequestSignature = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value || isObserverParticipant(signer)) {
		return false
	}
	const file = filesStore.getFile()
	if (!filesStore.canRequestSign
		|| file?.status === FILE_STATUS.DRAFT
		|| isSignerSigned(signer)
		|| !signer.signRequestId
		|| signer.me
		|| signer.status !== 0) {
		return false
	}

	return canSignerActInOrder(signer)
})

const canSendReminder = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value || isObserverParticipant(signer)) {
		return false
	}
	const file = filesStore.getFile()
	if (!filesStore.canRequestSign
		|| file?.status === FILE_STATUS.DRAFT
		|| isSignerSigned(signer)
		|| !signer.signRequestId
		|| signer.me
		|| signer.status !== SIGN_REQUEST_STATUS.ABLE_TO_SIGN) {
		return false
	}

	return canSignerActInOrder(signer)
})

const canSendObserverNotification = computed(() => (signer: Partial<EditableRequestSigner>) => {
	if (isOriginalFileDeleted.value || !isObserverParticipant(signer)) {
		return false
	}
	const file = filesStore.getFile()
	return !!filesStore.canRequestSign
		&& file?.status !== FILE_STATUS.DRAFT
		&& !!signer.signRequestId
		&& !signer.me
		&& signer.status === SIGN_REQUEST_STATUS.OBSERVING
})

function isIdentifyMethodDisabled(methodName: string | undefined): boolean {
	if (!methodName) {
		return false
	}

	const methodConfig = getMethodConfig(methodName)
	// Match Signer.vue: unknown/missing catalog entries are not treated as disabled.
	// An empty methods list usually means the identify_methods policy is still loading.
	return methodConfig ? !methodConfig.enabled : false
}

const hasSignersWithDisabledMethods = computed(() => {
	if (isReadOnlyObserver.value) {
		return false
	}

	const file = filesStore.getFile()
	if (!file?.signers) {
		return false
	}

	return file.signers.some((signer: EditableRequestSigner) => {
		if (isSignerSigned(signer)) {
			return false
		}
		return isIdentifyMethodDisabled(getSignerMethod(signer))
	})
})

function hasAnyDraftSigner(file: EditableRequestFile | null | undefined) {
	const fileSigners = file?.signers
	const signers: EditableRequestSigner[] = Array.isArray(fileSigners) ? fileSigners : []
	return signers
		.filter(isSigningParticipant)
		.some((signer: EditableRequestSigner) => signer.status === SIGN_REQUEST_STATUS.DRAFT)
}

function getSigningParticipantsFromFile(file: EditableRequestFile | null | undefined) {
	const fileSigners = file?.signers
	const signers: EditableRequestSigner[] = Array.isArray(fileSigners) ? fileSigners : []
	return signers.filter(isSigningParticipant)
}

function ensureHasSigningParticipants(): boolean {
	const fileSigners = filesStore.getFile()?.signers
	const participants = Array.isArray(fileSigners) ? fileSigners : []
	const hasSigningParticipant = participants.some((participant) => !isObserverParticipant(participant))

	if (hasSigningParticipant) {
		return true
	}

	// TRANSLATORS Error toast shown when requesting signatures with only observers and no signers.
	showError(t('libresign', 'At least one signer is required'))
	return false
}

function getCurrentSigningOrder(signersNotSigned: EditableRequestSigner[]) {
	return Math.min(...signersNotSigned.map(s => s.signingOrder || 1))
}

function hasOrderDraftSigners(file: EditableRequestFile | null | undefined, order: number) {
	const fileSigners = file?.signers
	const signers: EditableRequestSigner[] = Array.isArray(fileSigners) ? fileSigners : []
	return signers
		.filter(isSigningParticipant)
		.some((signer: EditableRequestSigner) => {
			const signerOrder = signer.signingOrder || 1
			return signerOrder === order && signer.status === SIGN_REQUEST_STATUS.DRAFT
		})
}

function hasSequentialDraftSigners(file: EditableRequestFile | null | undefined) {
	const signers = getSigningParticipantsFromFile(file)
	const signersNotSigned = signers.filter((signer: EditableRequestSigner) => !isSignerSigned(signer))
	if (signersNotSigned.length === 0) {
		return false
	}

	const currentOrder = getCurrentSigningOrder(signersNotSigned)
	return hasOrderDraftSigners(file, currentOrder)
}

const hasDraftSigners = computed(() => {
	const file = filesStore.getEditableFile()
	if (!isCurrentFileDetailed.value || !file?.signers) {
		return false
	}

	return isOrderedNumeric.value ? hasSequentialDraftSigners(file) : hasAnyDraftSigner(file)
})

const showsPositionEditor = computed(() => signingParticipantCount.value > 0
	&& (isSignElementsAvailable()
		|| getVisibleElementsFromDocument(filesStore.getFile() as DocumentLike).length > 0))

const showSaveButton = computed(() => {
	if (isReadOnlyObserver.value) {
		return false
	}
	if (shouldLoadDetail.value && !isCurrentFileDetailed.value) {
		return false
	}
	if (isOriginalFileDeleted.value || !filesStore.canSave() || !showsPositionEditor.value) {
		return false
	}
	const file = filesStore.getFile()
	if (file.status === FILE_STATUS.PARTIAL_SIGNED || file.status === FILE_STATUS.SIGNED) {
		return false
	}
	if (hasSignersWithDisabledMethods.value) {
		return false
	}
	return true
})

const showViewPositionsButton = computed(() => {
	if (!isReadOnlyObserver.value || isOriginalFileDeleted.value) {
		return false
	}
	if (shouldLoadDetail.value && !isCurrentFileDetailed.value) {
		return false
	}
	return showsPositionEditor.value
})

const showRequestButton = computed(() => {
	if (isReadOnlyObserver.value) {
		return false
	}
	if (shouldLoadDetail.value && !isCurrentFileDetailed.value) {
		return false
	}
	if (isOriginalFileDeleted.value || !filesStore.canSave() || hasSignersWithDisabledMethods.value) {
		return false
	}
	return hasDraftSigners.value
})

const enabledMethods = computed(() => {
	if (Object.keys(signerToEdit.value).length > 0 && signerToEdit.value.identifyMethods?.length) {
		const signerMethod = getSignerMethod(signerToEdit.value)
		const signerMethodConfig = getMethodConfig(signerMethod)
		if (signerMethodConfig) {
			return [signerMethodConfig]
		}
	}
	return methods.value.filter(method => method.enabled)
})

const isSignerMethodDisabled = computed(() => {
	if (Object.keys(signerToEdit.value).length > 0 && signerToEdit.value.identifyMethods?.length) {
		return isIdentifyMethodDisabled(getSignerMethod(signerToEdit.value))
	}
	return false
})

const disabledMethodName = computed(() => {
	if (isSignerMethodDisabled.value && signerToEdit.value.identifyMethods?.length) {
		const signerMethod = getSignerMethod(signerToEdit.value)
		const methodConfig = getMethodConfig(signerMethod)
		return methodConfig?.friendly_name || signerMethod
	}
	return ''
})

const debouncedSave = debounce(async () => {
	const file = filesStore.getFile()
	const fileId = typeof file?.id === 'number' ? file.id : null
	const localRejectionVersion = fileId !== null ? localRejectionChoices.get(fileId)?.version : undefined
	try {
		const signers = isOrderedNumeric.value ? file?.signers : null
		const policy = getPolicyPayloadForSave()
		const response = await filesStore.saveOrUpdateSignatureRequest({
			...(fileId !== null ? { fileId } : {}),
			signers,
			...(policy ? { policy } : {}),
		})
		if (isSaveSignatureRequestFailure(response)) {
			// TRANSLATORS Error when the current signature request cannot be saved.
			showSaveSignatureRequestFailure(response, t('libresign', 'Failed to save signature request'))
			return
		}
		if (fileId !== null && localRejectionVersion !== undefined) {
			clearSettledRejectionChoice(fileId, localRejectionVersion)
		}
	} catch (error: unknown) {
		// TRANSLATORS Error when the current signature request cannot be saved.
		showRequestError(error, t('libresign', 'Failed to save signature request'))
	}
}, 1000)

function clearSettledRejectionChoice(fileId: number, version: number): void {
	const current = localRejectionChoices.get(fileId)
	if (current && current.version === version) {
		localRejectionChoices.delete(fileId)
	}
}

const debouncedRejectionSave = debounce(() => {
	void flushPendingRejectionSave()
}, 1000)

async function flushPendingRejectionSave(targetFileId?: number): Promise<void> {
	const pending = pendingRejectionSave
	if (!pending || (targetFileId !== undefined && pending.fileId !== targetFileId)) {
		return
	}
	pendingRejectionSave = null
	debouncedRejectionSave.clear()

	const choice = localRejectionChoices.get(pending.fileId)
	if (!choice) {
		return
	}

	const file = filesStore.files[pending.fileId]
	if (!file || file.policySnapshotFrozen === true || !canChooseSignatureRejectionAtRequestLevel.value) {
		clearSettledRejectionChoice(pending.fileId, choice.version)
		return
	}

	const overrides: Record<string, string | boolean> = {
		[SIGNATURE_REJECTION_ENABLED_KEY]: choice.value,
	}
	if (filesStore.selectedFileId === pending.fileId) {
		const currentPolicy = getPolicyPayloadForSave()
		if (currentPolicy?.overrides) {
			Object.assign(overrides, currentPolicy.overrides, {
				[SIGNATURE_REJECTION_ENABLED_KEY]: choice.value,
			})
		}
	}

	try {
		const response = await filesStore.saveOrUpdateSignatureRequest({
			fileId: pending.fileId,
			signers: null,
			policy: { overrides },
		})
		if (!isSaveSignatureRequestFailure(response)) {
			clearSettledRejectionChoice(pending.fileId, choice.version)
		}
	} catch (error: unknown) {
		// TRANSLATORS Error when the current signature request cannot be saved.
		showRequestError(error, t('libresign', 'Failed to save signature request'))
	}
}

function onFooterTemplateSourceChange(): void {
	if (rememberFooterTemplate.value && canSaveFooterPreference.value) {
		const footerPolicyValue = getFooterPolicyPayloadForSave()
		if (footerPolicyValue) {
			void saveFooterTemplatePreference(footerPolicyValue)
		}
	}

	debouncedSave()
}

const debouncedTabChange = debounce((tabId: string) => {
	userConfigStore.update('files_list_signer_identify_tab', tabId)
}, 500)

function synchronizeOrderedSigningNumbers(participants: EditableRequestSigner[]): void {
	const signingParticipants = participants.filter(isSigningParticipant)
	const orders = signingParticipants.map((signer) => signer.signingOrder || 0)
	const hasDuplicateOrders = orders.length !== new Set(orders).size

	let nextOrder = 1
	participants.forEach((participant) => {
		if (isObserverParticipant(participant)) {
			delete participant.signingOrder
			return
		}

		if (!participant.signingOrder || hasDuplicateOrders) {
			participant.signingOrder = nextOrder
		}
		nextOrder++
	})
}

function onPreserveOrderChange(value: boolean) {
	preserveOrder.value = value
	const file = filesStore.getEditableFile()
	const nextFlow = value ? 'ordered_numeric' : 'parallel'

	if (value) {
		if (file?.signers) {
			synchronizeOrderedSigningNumbers(file.signers)
		}
		if (file) {
			file.signatureFlow = nextFlow
		}
	} else if (!isAdminFlowForced.value) {
		if (file?.signers) {
			file.signers.forEach((signer: EditableRequestSigner) => {
				if (isObserverParticipant(signer)) {
					delete signer.signingOrder
					return
				}
				if (!isSignerSigned(signer)) {
					signer.signingOrder = 1
				}
			})
		}
		if (file) {
			file.signatureFlow = nextFlow
		}
	}

	if (rememberSignatureFlow.value && canSaveSignatureFlowPreference.value) {
		void saveSignatureFlowPreference(nextFlow)
	}

	debouncedSave()
}

async function saveSignatureFlowPreference(flow: 'parallel' | 'ordered_numeric'): Promise<void> {
	try {
		await policiesStore.saveUserPreference('signature_flow', flow)
		syncRememberSignatureFlowWithPolicy()
	} catch (error: unknown) {
		// TRANSLATORS Error when saving the default signing order fails.
		showRequestError(error, t('libresign', 'Failed to save signing order preference'))
		rememberSignatureFlow.value = false
	}
}

async function onRememberSignatureFlowChange(value: boolean): Promise<void> {
	const previousValue = rememberSignatureFlow.value
	rememberSignatureFlow.value = value
	if (!canSaveSignatureFlowPreference.value) {
		return
	}

	try {
		if (value) {
			await saveSignatureFlowPreference(isOrderedNumeric.value ? 'ordered_numeric' : 'parallel')
			return
		}

		await policiesStore.clearUserPreference('signature_flow')
		syncRememberSignatureFlowWithPolicy()
	} catch (error: unknown) {
		// TRANSLATORS Error when clearing the default signing order fails.
		showRequestError(error, t('libresign', 'Failed to clear signing order preference'))
		rememberSignatureFlow.value = previousValue
	}
}

function syncPreserveOrderWithFile() {
	preserveOrder.value = signatureFlow.value === 'ordered_numeric' && canChooseSigningOrderAtRequestLevel.value
}

function syncFileSignatureFlowWithPolicy() {
	const resolvedPolicy = resolveSignatureFlowMode(signatureFlowPolicy.value?.effectiveValue)
	if (isPolicySnapshotFrozen.value || canChooseSigningOrderAtRequestLevel.value || !resolvedPolicy || resolvedPolicy === 'none') {
		return
	}

	const file = currentFile.value
	if (!file) {
		return
	}

	file.signatureFlow = resolvedPolicy

	if (resolvedPolicy !== 'ordered_numeric' || !Array.isArray(file.signers)) {
		return
	}

	synchronizeOrderedSigningNumbers(file.signers)

	const signingParticipants = file.signers.filter(isSigningParticipant)
	if (signingParticipants.every((signer: EditableRequestSigner) => typeof signer.signingOrder === 'number')) {
		normalizeSigningOrders(signingParticipants as Array<{ signingOrder: number }>)
	}
}

function syncRememberSignatureFlowWithPolicy() {
	rememberSignatureFlow.value = signatureFlowPolicy.value?.sourceScope === 'user'
}

function syncSelectedFooterTemplateSourceWithPolicy() {
	if (footerTemplateSourceOptions.value.length === 0) {
		selectedFooterTemplateSource.value = 'effective'
		return
	}

	if (!footerTemplateSourceOptions.value.some(option => option.value === selectedFooterTemplateSource.value)) {
		selectedFooterTemplateSource.value = footerTemplateSourceOptions.value[0]?.value ?? 'effective'
	}
}

function syncRememberFooterTemplateWithPolicy() {
	rememberFooterTemplate.value = footerPolicy.value?.sourceScope === 'user'
}

function syncSignatureRejectionWithFile() {
	const file = filesStore.getFile()
	const fileId = typeof file?.id === 'number' ? file.id : null
	if (fileId !== null) {
		const localChoice = localRejectionChoices.get(fileId)
		if (localChoice) {
			allowSignatureRejection.value = localChoice.value
			return
		}
	}
	allowSignatureRejection.value = resolveInitialRequestSignatureRejectionChoice(file as DocumentWithRejectionMetadata | null)
}

function onSignatureRejectionChange(value: boolean) {
	if (isPolicySnapshotFrozen.value || !canChooseSignatureRejectionAtRequestLevel.value) {
		return
	}

	const nextValue = Boolean(value)
	allowSignatureRejection.value = nextValue

	const fileId = currentFile.value?.id
	if (typeof fileId === 'number') {
		const version = ++rejectionEditVersion
		localRejectionChoices.set(fileId, { value: nextValue, version })
		pendingRejectionSave = { fileId, version }
		debouncedRejectionSave()
		return
	}

	debouncedSave()
}

async function ensureCurrentFileDetail(force = false) {
	const file = currentFile.value
	if (typeof file?.id !== 'number' || (!force && (!shouldLoadDetail.value || isCurrentFileDetailed.value))) {
		return
	}

	isLoadingFileDetail.value = true
	try {
		await filesStore.fetchFileDetail({ fileId: file.id, force })
		syncFileSignatureFlowWithPolicy()
		syncPreserveOrderWithFile()
		syncSelectedFooterTemplateSourceWithPolicy()
		syncSignatureRejectionWithFile()
	} catch (error: unknown) {
		// TRANSLATORS Error when details of a signer cannot be retrieved.
		showRequestError(error, t('libresign', 'Failed to load signer details'))
	} finally {
		isLoadingFileDetail.value = false
	}
}

function getSvgIcon(name: string) {
	const iconByMethod: Record<string, string> = {
		account: svgAccount,
		email: svgEmail,
		signal: svgSignal,
		sms: svgSms,
		telegram: svgTelegram,
		whatsapp: svgWhatsapp,
		whatsappbusiness: svgWhatsapp,
		xmpp: svgXmpp,
	}
	return iconByMethod[name] || svgAccount
}

function isSignElementsAvailable() {
	return capabilities.libresign?.config['sign-elements']?.['is-available'] === true
}

const saveButtonLabel = computed(() => {
	if (showsPositionEditor.value) {
		// TRANSLATORS Button label used to enter the visual signature position editor before sending requests.
		return t('libresign', 'Setup signature positions')
	}
	// TRANSLATORS Button label used to store the signature request without sending it to the signers.
	return t('libresign', 'Save')
})

function closeModal() {
	modalSrc.value = ''
	filesStore.flushSelectedFile()
}

function getValidationFileUuid() {
	return getValidationRouteUuid(filesStore.getFile())
}

function getSignRouteUuid() {
	return getSigningRouteUuid(filesStore.getFile())
}

function validationFile() {
	const targetUuid = getValidationFileUuid()
	if (!targetUuid) {
		// TRANSLATORS Error shown when the requested document cannot be found.
		showError(t('libresign', 'Document not found'))
		return
	}

	if (props.useModal) {
		const absoluteUrl = generateUrl('/apps/libresign/p/validation/{uuid}', { uuid: targetUuid })
		const route = router.resolve({ name: 'ValidationFileExternal', params: { uuid: targetUuid } })
		modalSrc.value = route.href || absoluteUrl
		return
	}
	router.push({ name: 'ValidationFile', params: { uuid: targetUuid } })
	sidebarStore.hideSidebar()
}

function addParticipant(role: ParticipantRole) {
	participantRoleToAdd.value = role
	signerToEdit.value = {}
	activeTab.value = userConfigStore.files_list_signer_identify_tab || ''
	filesStore.enableIdentifySigner()
}

function editSigner(signer: EditableRequestSigner) {
	signerToEdit.value = toIdentifySignerToEdit(signer)
	const signerMethod = getSignerMethod(signer)
	if (signerMethod) {
		activeTab.value = `tab-${signerMethod}`
	}
	filesStore.enableIdentifySigner()
}

function customizeMessage(signer: EditableRequestSigner) {
	signerToEdit.value = toIdentifySignerToEdit(signer)
	filesStore.enableIdentifySigner()
}

function onTabChange(tabId: string) {
	if (activeTab.value !== tabId) {
		activeTab.value = tabId
		debouncedTabChange(tabId)
	}
}

function updateSigningOrder(signer: EditableRequestSigner, value: string) {
	const order = parseInt(value, 10)
	const file = filesStore.getEditableFile()
	if (isNaN(order) || isObserverParticipant(signer)) {
		return
	}

	const signerLocalKey = signer.localKey
	const currentIndex = file.signers?.findIndex((currentSigner: EditableRequestSigner) => currentSigner.localKey === signerLocalKey) ?? -1
	if (currentIndex === -1) {
		return
	}

	if (!file.signers) {
		return
	}

	const currentSigner = file.signers[currentIndex]
	if (!currentSigner) {
		return
	}

	currentSigner.signingOrder = order
	file.signers = [...file.signers].sort((left: EditableRequestSigner, right: EditableRequestSigner) => {
		const orderLeft = left.signingOrder || 999
		const orderRight = right.signingOrder || 999
		if (orderLeft === orderRight) {
			return 0
		}
		return orderLeft - orderRight
	})
}

function confirmSigningOrder(signer: EditableRequestSigner) {
	const file = filesStore.getEditableFile()
	if (isObserverParticipant(signer)) {
		return
	}
	const signerLocalKey = signer.localKey
	const currentIndex = file.signers?.findIndex((currentSigner: EditableRequestSigner) => currentSigner.localKey === signerLocalKey) ?? -1
	if (currentIndex === -1) {
		return
	}
	if (!file.signers) {
		return
	}

	const currentSigner = file.signers[currentIndex]
	if (!currentSigner) {
		return
	}

	const order = currentSigner.signingOrder
	const oldOrder = signer.signingOrder
	if (order === undefined || oldOrder === undefined) {
		return
	}

	for (let index = 0; index < file.signers.length; index++) {
		if (index === currentIndex) {
			continue
		}
		const currentItem = file.signers[index]
		if (!currentItem || isObserverParticipant(currentItem)) {
			continue
		}
		const currentItemOrder = currentItem.signingOrder
		if (currentItemOrder === undefined) {
			continue
		}
		if (order < oldOrder) {
			if (currentItemOrder >= order && currentItemOrder < oldOrder) {
				currentItem.signingOrder = currentItemOrder + 1
			}
		} else if (order > oldOrder) {
			if (currentItemOrder > oldOrder && currentItemOrder <= order) {
				currentItem.signingOrder = currentItemOrder - 1
			}
		}
	}

	const signingParticipants = file.signers.filter(isSigningParticipant)
	const sortedSigners = [...signingParticipants].sort((left: EditableRequestSigner, right: EditableRequestSigner) => {
		const orderLeft = left.signingOrder || 999
		const orderRight = right.signingOrder || 999
		return orderLeft - orderRight
	})
	const observers = file.signers.filter(isObserverParticipant)
	observers.forEach((observer) => {
		delete observer.signingOrder
	})

	if (sortedSigners.every(currentSigner => typeof currentSigner.signingOrder === 'number')) {
		normalizeSigningOrders(sortedSigners as Array<{ signingOrder: number }>)
	}
	file.signers = [...sortedSigners, ...observers]
	debouncedSave()
}

function isSendingNotification(signer: Partial<EditableRequestSigner>): boolean {
	return pendingNotificationIds.value.includes(signer.signRequestId ?? -1)
}

async function sendNotify(signer: EditableRequestSigner): Promise<void> {
	if (!signer.signRequestId) {
		// TRANSLATORS Error shown when the selected participant signature request cannot be found.
		showError(t('libresign', 'Signer request not found'))
		return
	}
	if (isSendingNotification(signer)) {
		return
	}
	const file = filesStore.getEditableFile()
	if (!file?.id) {
		// TRANSLATORS Error shown when the requested document cannot be found.
		showError(t('libresign', 'Document not found'))
		return
	}

	const signerId = signer.signRequestId
	const controller = new AbortController()
	notificationControllers.set(signerId, controller)
	pendingNotificationIds.value = [...pendingNotificationIds.value, signerId]
	const query = { fileId: Number(file.id), signRequestId: signerId, requestId: newNotificationRequestId() }
	delete notificationIssues.value[signerId]
	let latestStatus: NotificationStatus | null = null
	try {
		const result = await submitAndWatchNotification(query, {
			signal: controller.signal,
			onUpdate: status => {
				latestStatus = status
			},
		})
		if (controller.signal.aborted) {
			return
		}
		if (result.kind === 'invalid_request') {
			// Keep actionable validation errors from the server; no duplicate status card.
			// TRANSLATORS Error when sending a notification to a participant fails.
			showRequestError(result.error, t('libresign', 'Could not send the notification'))
		} else if (result.kind === 'accepted') {
			// TRANSLATORS A delivery service accepted the message, but the recipient's receipt is not known.
			showSuccess(t('libresign', 'Notification sent for delivery'))
		} else {
			notificationIssues.value[signerId] = notificationIssueFromStatus(latestStatus)
		}
	} finally {
		if (notificationControllers.get(signerId) === controller) {
			notificationControllers.delete(signerId)
			pendingNotificationIds.value = pendingNotificationIds.value.filter(id => id !== signerId)
		}
	}
}

function closeConfirmRequestSignerDialog() {
	showConfirmRequestSigner.value = false
	selectedSigner.value = null
	disableMissingVisibleSignatureWarning.value = false
}

async function requestSignatureForSigner(signer: EditableRequestSigner) {
	selectedSigner.value = signer
	disableMissingVisibleSignatureWarning.value = false
	showConfirmRequestSigner.value = true
}

async function saveMissingVisibleSignaturePreference(): Promise<void> {
	if (!disableMissingVisibleSignatureWarning.value) {
		return
	}
	const previous = userConfigStore.warn_without_visible_signature_fields
	try {
		await userConfigStore.update('warn_without_visible_signature_fields', false)
	} catch (error: unknown) {
		userConfigStore.onUpdate('warn_without_visible_signature_fields', previous)
		logger.error('Failed to update warn_without_visible_signature_fields preference', { error })
		// TRANSLATORS Error when saving a personal preference fails; asks the user to retry.
		showError(t('libresign', 'Could not save your preference. Try again.'))
	}
}

async function confirmRequestSigner() {
	if (!selectedSigner.value) {
		return
	}

	hasLoading.value = true
	try {
		const selectedSignRequestId = selectedSigner.value.signRequestId
		if (!selectedSignRequestId) {
			// TRANSLATORS Error shown when the selected participant signature request cannot be found.
			showError(t('libresign', 'Signer request not found'))
			return
		}
		const file = filesStore.getEditableFile()
		const signers = (file.signers || []).map((signer: EditableRequestSigner) => {
			if (signer.signRequestId === selectedSignRequestId) {
				return {
					...signer,
					status: SIGN_REQUEST_STATUS.ABLE_TO_SIGN,
					statusText: getSignRequestStatusText(SIGN_REQUEST_STATUS.ABLE_TO_SIGN),
				}
			}
			return signer
		})
		const policy = getPolicyPayloadForSave()
		const response = await filesStore.saveOrUpdateSignatureRequest({
			signers: signers as never,
			status: 1,
			...(policy ? { policy } : {}),
		})
		if (isSaveSignatureRequestFailure(response)) {
			// TRANSLATORS Error when creating the signature request for one signer fails.
			showSaveSignatureRequestFailure(response, t('libresign', 'Failed to create signature request'))
			return
		}
		await saveMissingVisibleSignaturePreference()
		// The updated signer status confirms success in the sidebar. A toast
		// would cover the action buttons in the mobile request view.
		closeConfirmRequestSignerDialog()
	} catch (error: unknown) {
		// TRANSLATORS Error when creating the signature request for one signer fails.
		showRequestError(error, t('libresign', 'Failed to create signature request'))
	}
	hasLoading.value = false
}

async function sign() {
	await ensureCurrentFileDetail(true)
	const file = filesStore.getFile()
	if (file?.status === FILE_STATUS.SIGNING_IN_PROGRESS) {
		validationFile()
		return
	}

	const initialUuid = getSignRouteUuid()
	if (!initialUuid) {
		// TRANSLATORS Error shown when the selected participant signature request cannot be found.
		showError(t('libresign', 'Signer request not found'))
		return
	}
	if (props.useModal) {
		const absoluteUrl = generateUrl('/apps/libresign/p/sign/{uuid}/pdf', { uuid: initialUuid })
		const route = router.resolve({ name: 'SignPDFExternal', params: { uuid: initialUuid } })
		modalSrc.value = route.href || absoluteUrl
		return
	}
	// Prefer a forced validate payload so frozen geolocation metadata is present
	// before the sign route mounts; drafts may only keep the requester toggle.
	// When initialUuid is the LibreSign file uuid (approver fallback), validate
	// by file id so `me` / sign_request_uuid are enriched for the current user.
	const fileId = typeof file?.id === 'number' ? file.id : null
	const detailedFile = await filesStore.fetchFileDetail({
		fileId,
		uuid: initialUuid !== file?.uuid ? initialUuid : null,
		force: true,
	})
	const fileToSign = mergeSignDocumentForRoute(file, detailedFile, initialUuid) || detailedFile || file
	// After detail load, prefer a real sign_request_uuid over a file-uuid
	// approver fallback so /f/sign/:uuid and POST /sign use the same signer.
	const uuid = getSigningRouteUuid(fileToSign, null, initialUuid) || initialUuid
	signStore.setFileToSign(fileToSign)
	router.push({ name: 'SignPDF', params: { uuid } })
}

async function save() {
	await ensureCurrentFileDetail()
	const fileId = typeof currentFile.value?.id === 'number' ? currentFile.value.id : null
	const localRejectionVersion = fileId !== null ? localRejectionChoices.get(fileId)?.version : undefined
	if (fileId !== null && pendingRejectionSave?.fileId === fileId) {
		pendingRejectionSave = null
		debouncedRejectionSave.clear()
	}
	hasLoading.value = true
	try {
		const policy = getPolicyPayloadForSave()
		const response = await filesStore.saveOrUpdateSignatureRequest({
			...(policy ? { policy } : {}),
		})
		if (fileId !== null && localRejectionVersion !== undefined && !isSaveSignatureRequestFailure(response)) {
			clearSettledRejectionChoice(fileId, localRejectionVersion)
		}
		emit('libresign:show-visible-elements', new CustomEvent('libresign:show-visible-elements'))
	} catch (error: unknown) {
		// TRANSLATORS Error when the current signature request cannot be saved.
		showRequestError(error, t('libresign', 'Failed to save signature request'))
	}
	hasLoading.value = false
}

function viewSignaturePositions() {
	emit('libresign:show-visible-elements', new CustomEvent('libresign:show-visible-elements'))
}

function closeConfirmRequestDialog() {
	showConfirmRequest.value = false
	disableMissingVisibleSignatureWarning.value = false
}

async function request() {
	await ensureCurrentFileDetail()

	if (!ensureHasSigningParticipants()) {
		return
	}

	disableMissingVisibleSignatureWarning.value = false
	showConfirmRequest.value = true
}

async function confirmRequest() {
	await ensureCurrentFileDetail()

	if (!ensureHasSigningParticipants()) {
		return
	}

	const fileId = typeof currentFile.value?.id === 'number' ? currentFile.value.id : null
	const localRejectionVersion = fileId !== null ? localRejectionChoices.get(fileId)?.version : undefined
	if (fileId !== null && pendingRejectionSave?.fileId === fileId) {
		pendingRejectionSave = null
		debouncedRejectionSave.clear()
	}
	hasLoading.value = true
	try {
		const policy = getPolicyPayloadForSave()
		const response = await filesStore.saveOrUpdateSignatureRequest({
			status: 1,
			...(policy ? { policy } : {}),
		})
		if (isSaveSignatureRequestFailure(response)) {
			// TRANSLATORS Error when creating signature requests for several signers fails.
			showSaveSignatureRequestFailure(response, t('libresign', 'Failed to create signature requests'))
			return
		}
		if (fileId !== null && localRejectionVersion !== undefined) {
			clearSettledRejectionChoice(fileId, localRejectionVersion)
		}
		await saveMissingVisibleSignaturePreference()
		// The updated signer status confirms success in the sidebar. A toast
		// would cover the action buttons in the mobile request view.
		closeConfirmRequestDialog()
	} catch (error: unknown) {
		// TRANSLATORS Error when creating signature requests for several signers fails.
		showRequestError(error, t('libresign', 'Failed to create signature requests'))
	}
	hasLoading.value = false
}

async function openManageFiles() {
	hasLoading.value = true
	const policy = getPolicyPayloadForSave()
	const response = await filesStore.saveOrUpdateSignatureRequest({
		...(policy ? { policy } : {}),
	})
	hasLoading.value = false
	if (response && 'success' in response && response.success === false && response.message) {
		showError(response.message)
		return
	}
	showEnvelopeFilesDialog.value = true
}

function getCurrentFileUrl(file: { file?: string | { url?: string } | null, uuid?: string | null } | null | undefined): string | null {
	if (typeof file?.file === 'string') {
		return file.file
	}

	if (file?.file && typeof file.file === 'object' && typeof file.file.url === 'string') {
		return file.file.url
	}

	if (file?.uuid) {
		return generateUrl('/apps/libresign/p/pdf/{uuid}', { uuid: file.uuid })
	}

	return null
}

function openFile() {
	const file = filesStore.getFile()
	const fileUrl = getCurrentFileUrl(file)
	if (!fileUrl) {
		// TRANSLATORS Error when the source document URL cannot be resolved.
		showError(t('libresign', 'Document URL not found'))
		return
	}
	if (typeof file?.name !== 'string' || typeof file?.nodeId !== 'number') {
		// TRANSLATORS Error shown when the requested document cannot be found.
		showError(t('libresign', 'Document not found'))
		return
	}

	return openDocument({
		fileUrl,
		filename: file.name,
		nodeId: file.nodeId,
	})
}

function startSigningProgressPolling() {
	const file = filesStore.getFile()
	if (typeof file?.id !== 'number') {
		return
	}

	signingProgressStatus.value = file.status === undefined || file.status === null
		? null
		: Number(file.status)
	signingProgressStatusText.value = file.statusText || ''
	signingProgress.value = null

	stopPollingFunction.value = startLongPolling(
		file.id,
		Number(file.status ?? 0),
		(data: PollingStatusData) => {
			signingProgressStatus.value = data.status
			signingProgressStatusText.value = data.statusText || ''
			signingProgress.value = data.progress || null

			const currentFile = filesStore.getEditableFile()
			if (currentFile) {
				currentFile.status = data.status
				currentFile.statusText = data.statusText || currentFile.statusText
			}
		},
		() => !filesStore.getFile() || filesStore.getFile().id !== file.id,
		(error: unknown) => {
			logger.error('Error during signing progress polling', { error })
			// TRANSLATORS Error when monitoring the document signing progress fails.
			showError(t('libresign', 'Error monitoring signing progress'))
		},
	)
}

function stopSigningProgressPolling() {
	if (stopPollingFunction.value) {
		stopPollingFunction.value()
		stopPollingFunction.value = null
	}
	signingProgress.value = null
	signingProgressStatus.value = null
	signingProgressStatusText.value = ''
}

watch(() => filesStore.selectedFileId, (newFileId, oldFileId) => {
	if (typeof oldFileId === 'number' && oldFileId !== newFileId) {
		void flushPendingRejectionSave(oldFileId)
	}
	if (newFileId) {
		syncFileSignatureFlowWithPolicy()
		syncPreserveOrderWithFile()
		syncRememberSignatureFlowWithPolicy()
		syncSelectedFooterTemplateSourceWithPolicy()
		syncRememberFooterTemplateWithPolicy()
		syncSignatureRejectionWithFile()
		void ensureCurrentFileDetail()
	}
}, { immediate: true })

watch(signatureFlowPolicy, () => {
	syncFileSignatureFlowWithPolicy()
	syncPreserveOrderWithFile()
	syncRememberSignatureFlowWithPolicy()
})

watch(footerPolicy, () => {
	syncSelectedFooterTemplateSourceWithPolicy()
	syncRememberFooterTemplateWithPolicy()
})

watch(
	() => {
		const snapshot = extractDocumentRejectionPolicySnapshot(currentFile.value as DocumentWithRejectionMetadata | null)
		return snapshot.hasStoredEnabled ? snapshot.enabled : null
	},
	(storedRejectionEnabled) => {
		const fileId = currentFile.value?.id
		if (typeof fileId === 'number' && localRejectionChoices.has(fileId)) {
			return
		}
		if (typeof storedRejectionEnabled === 'boolean') {
			allowSignatureRejection.value = storedRejectionEnabled
		}
	},
)

const handleEditSigner = ((event: NextcloudEvent) => {
	editSigner((event as CustomEvent<EditableRequestSigner>).detail)
}) as EventHandler<NextcloudEvent>

watch(() => currentFile.value?.status, (newStatus) => {
	if (newStatus === FILE_STATUS.SIGNING_IN_PROGRESS) {
		startSigningProgressPolling()
	} else if (stopPollingFunction.value) {
		stopSigningProgressPolling()
	}
})

onMounted(() => {
	subscribe('libresign:edit-signer', handleEditSigner)
	filesStore.disableIdentifySigner()
	activeTab.value = userConfigStore.files_list_signer_identify_tab || ''
	void policiesStore.fetchEffectivePolicies()
	syncFileSignatureFlowWithPolicy()
	syncPreserveOrderWithFile()
	syncRememberSignatureFlowWithPolicy()
	syncSelectedFooterTemplateSourceWithPolicy()
	syncRememberFooterTemplateWithPolicy()
	syncSignatureRejectionWithFile()
	void ensureCurrentFileDetail()
})

onBeforeUnmount(() => {
	resetNotificationTracking()
	unsubscribe('libresign:edit-signer', handleEditSigner)
	debouncedSave.clear()
	void flushPendingRejectionSave()
	debouncedTabChange.clear()
	if (stopPollingFunction.value) {
		stopSigningProgressPolling()
	}
})

defineExpose({
	hasLoading,
	signerToEdit,
	modalSrc,
	document: documentData,
	methods,
	showConfirmRequest,
	showConfirmRequestSigner,
	selectedSigner,
	activeTab,
	preserveOrder,
	rememberSignatureFlow,
	rememberFooterTemplate,
	selectedFooterTemplateSource,
	allowSignatureRejection,
	showOrderDiagram,
	showEnvelopeFilesDialog,
	signatureFlowPolicy,
	footerPolicy,
	signatureRejectionPolicy,
	debouncedSave,
	debouncedTabChange,
	signingProgress,
	signingProgressStatus,
	signingProgressStatusText,
	stopPollingFunction,
	signatureFlow,
	isAdminFlowForced,
	getSignatureFlowPayloadForSave,
	getSignatureRejectionPayloadForSave,
	getPolicyPayloadForSave,
	onSignatureRejectionChange,
	isOrderedNumeric,
	showSigningOrderOptions,
	showPreserveOrder,
	showRememberSignatureFlow,
	showFooterTemplateSelector,
	showRememberFooterTemplate,
	showSignatureRejectionToggle,
	footerTemplateSourceOptions,
	showSignatureFlowPreferenceClearedNotice,
	showViewOrderButton,
	shouldShowOrderedOptions,
	currentUserDisplayName,
	canIncludeMyself,
	showDocMdpWarning,
	isOriginalFileDeleted,
	canEditSigningOrder,
	canDelete,
	canCustomizeMessage,
	canRequestSignature,
	canSendReminder,
	canSendObserverNotification,
	hasSignersWithDisabledMethods,
	showSaveButton,
	showViewPositionsButton,
	showRequestButton,
	showsPositionEditor,
	signingParticipantCount,
	isReadOnlyObserver,
	participantListEvent,
	hasDraftSigners,
	hasSigners,
	totalSigners,
	fileName,
	isEnvelope,
	envelopeFilesCount,
	size,
	modalTitle,
	enabledMethods,
	isSignerMethodDisabled,
	disabledMethodName,
	showSigningProgress,
	isSignerSigned,
	onPreserveOrderChange,
	onRememberSignatureFlowChange,
	onRememberFooterTemplateChange,
	onFooterTemplateSourceChange,
	getFooterPolicyPayloadForSave,
	syncFileSignatureFlowWithPolicy,
	syncPreserveOrderWithFile,
	getSvgIcon,
	canSignerActInOrder,
	hasAnyDraftSigner,
	hasSequentialDraftSigners,
	getCurrentSigningOrder,
	hasOrderDraftSigners,
	isSignElementsAvailable,
	saveButtonLabel,
	closeModal,
	getValidationFileUuid,
	getSignRouteUuid,
	validationFile,
	addParticipant,
	editSigner,
	customizeMessage,
	onTabChange,
	updateSigningOrder,
	confirmSigningOrder,
	sendNotify,
	isSendingNotification,
	requestSignatureForSigner,
	confirmRequestSigner,
	sign,
	save,
	request,
	confirmRequest,
	openManageFiles,
	openFile,
	startSigningProgressPolling,
	stopSigningProgressPolling,
	recalculateSigningOrders,
	normalizeSigningOrders,
	disableMissingVisibleSignatureWarning,
	signersWithoutVisibleSignatureForFullRequest,
	showMissingVisibleSignatureWarningForFullRequest,
	signersWithoutVisibleSignatureForSingleSigner,
	showMissingVisibleSignatureWarningForSingleSigner,
	isWarnWithoutVisibleSignatureEnabled,
	closeConfirmRequestDialog,
	closeConfirmRequestSignerDialog,
	saveMissingVisibleSignaturePreference,
})
</script>

<style lang="scss" scoped>

:deep(.checkbox-radio-switch) {
	margin: 8px 0;
}

.missing-visible-signature-hint {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small);
	margin-top: 4px;
}

.action-form-box {
	margin-top: 6px;
}

.notification-issue {
	&__signer {
		margin-block-end: 4px;
	}

	&__details {
		margin-block-start: 8px;
	}

	dl {
		display: grid;
		gap: 6px;
		margin-block: 8px 0;
		padding: 0;

		> div {
			display: grid;
			grid-template-columns: repeat(2, minmax(0, 1fr));
			align-items: baseline;
			gap: 8px;
		}
	}

	dt,
	dd {
		display: block;
		float: none;
		min-width: 0;
		width: auto;
		margin: 0;
		padding: 0;
		text-align: start;
		overflow-wrap: anywhere;
	}

	dt {
		font-weight: 600;
	}

	dd {
		color: var(--color-text-maxcontrast);
	}
}

.participants-section {
	margin-top: 12px;

	&__title {
		margin: 0 0 8px;
		font-size: var(--font-size-small);
		font-weight: bold;
		color: var(--color-text-maxcontrast);
	}
}

.iframe {
	width: 100%;
	height: 100%;
}

#request-signature-identify-signer {
	:deep(.app-sidebar-header) {
		display: none;
	}
	:deep(aside) {
		border-left: unset;
	}
	:deep(.app-sidebar__close) {
		display: none;
	}
	:deep(.app-sidebar__tab) {
		box-sizing: border-box;
	}
	@media (min-width: 513px) {
		:deep(#app-sidebar-vue) {
			width: unset;
		}
	}
}
</style>
