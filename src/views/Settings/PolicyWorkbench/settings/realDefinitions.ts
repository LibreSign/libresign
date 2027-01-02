/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { RealPolicySettingDefinition } from './realTypes.ts'

import { collectMetadataRealDefinition } from './collect-metadata/realDefinition.ts'
import { confettiRealDefinition } from './confetti/realDefinition.ts'
import { crlValidationRealDefinition } from './crl-validation/realDefinition.ts'
import { defaultUserFolderRealDefinition } from './default-user-folder/realDefinition.ts'
import { docMdpRealDefinition } from './docmdp/realDefinition.ts'
import { emailSignerSignatureRealDefinition } from './email-signer-signature/realDefinition.ts'
import { envelopeRealDefinition } from './envelope/realDefinition.ts'
import {
	expiryInDaysRealDefinition,
	maximumValidityRealDefinition,
} from './expiration-rules/realDefinitions.ts'
import { externalSigningRealDefinition } from './external-signing/realDefinition.ts'
import { identificationDocumentsRealDefinition } from './identification-documents/realDefinition.ts'
import { identifyMethodsRealDefinition } from './identify-methods/realDefinition.ts'
import { legalInformationRealDefinition } from './legal-information/realDefinition.ts'
import { mailSenderStrategyRealDefinition } from './mail-sender-strategy/realDefinition.ts'
import { notificationDeliveryRealDefinition } from './notification-delivery/realDefinition.ts'
import { observerProfileRealDefinition } from './observer-profile/realDefinition.ts'
import { reminderRealDefinition } from './reminder/realDefinition.ts'
import { requestSignGroupsRealDefinition } from './request-sign-groups/realDefinition.ts'
import { searchProviderRealDefinition } from './search-provider/realDefinition.ts'
import { signatureFlowRealDefinition } from './signature-flow/realDefinition.ts'
import { signatureFooterRealDefinition } from './signature-footer/realDefinition.ts'
import { signatureHashAlgorithmRealDefinition } from './signature-hash-algorithm/realDefinition.ts'
import { signatureRejectionRealDefinition } from './signature-rejection/realDefinition.ts'
import { signatureTextRealDefinition } from './signature-text/realDefinition.ts'
import { signedCopyMailRealDefinition } from './signed-copy-mail/realDefinition.ts'
import { signerGeolocationRealDefinition } from './signer-geolocation/realDefinition.ts'
import { signerIpGeolocationRealDefinition } from './signer-ip-geolocation/realDefinition.ts'
import {
	signingModeRealDefinition,
} from './signing-mode/realDefinitions.ts'
import { tsaRealDefinition } from './tsa/realDefinition.ts'
import { validationAccessRealDefinition } from './validation-access/realDefinition.ts'

export const realDefinitions = {
	// 1. Who can sign & request
	groups_request_sign: { ...requestSignGroupsRealDefinition, category: 'who-can-sign' },
	identification_documents: { ...identificationDocumentsRealDefinition, category: 'who-can-sign' },
	identify_methods: { ...identifyMethodsRealDefinition, category: 'who-can-sign' },
	enable_observer_profile: { ...observerProfileRealDefinition, category: 'who-can-sign' },

	// 2. How signing works
	signature_flow: { ...signatureFlowRealDefinition, category: 'how-signing-works' },
	envelope_enabled: { ...envelopeRealDefinition, category: 'how-signing-works' },
	external_signing_enabled: { ...externalSigningRealDefinition, category: 'how-signing-works' },
	rejection_enabled: { ...signatureRejectionRealDefinition, category: 'how-signing-works' },

	// 3. What the signer sees
	add_footer: { ...signatureFooterRealDefinition, category: 'signer-experience' },
	signature_stamp: { ...signatureTextRealDefinition, category: 'signer-experience' },
	show_confetti_after_signing: { ...confettiRealDefinition, category: 'signer-experience' },
	persist_email_signer_signatures: { ...emailSignerSignatureRealDefinition, category: 'signer-experience' },

	// 4. What gets recorded
	collect_metadata: { ...collectMetadataRealDefinition, category: 'what-gets-recorded' },
	signer_device_geolocation: { ...signerGeolocationRealDefinition, category: 'signer-geolocation' },
	signer_ip_geolocation: { ...signerIpGeolocationRealDefinition, category: 'signer-geolocation' },
	legal_information: { ...legalInformationRealDefinition, category: 'what-gets-recorded' },

	// 5. Time & limits
	expiry_in_days: { ...expiryInDaysRealDefinition, category: 'time-and-limits' },
	maximum_validity: { ...maximumValidityRealDefinition, category: 'time-and-limits' },
	reminder_settings: { ...reminderRealDefinition, category: 'time-and-limits' },

	// 6. Trust & verification
	signature_hash_algorithm: { ...signatureHashAlgorithmRealDefinition, category: 'trust-and-verification' },
	docmdp: { ...docMdpRealDefinition, category: 'trust-and-verification' },
	tsa_settings: { ...tsaRealDefinition, category: 'trust-and-verification' },
	crl_external_validation_enabled: { ...crlValidationRealDefinition, category: 'trust-and-verification' },

	// 7. System behavior
	default_user_folder: { ...defaultUserFolderRealDefinition, category: 'system-behavior' },
	make_validation_url_private: { ...validationAccessRealDefinition, category: 'system-behavior' },
	signing_mode: { ...signingModeRealDefinition, category: 'system-behavior' },
	mail_sender_strategy: { ...mailSenderStrategyRealDefinition, category: 'system-behavior' },
	signed_copy_mail: { ...signedCopyMailRealDefinition, category: 'system-behavior' },
	notification_delivery_mode: { ...notificationDeliveryRealDefinition, category: 'system-behavior' },
	search_provider_enabled: { ...searchProviderRealDefinition, category: 'system-behavior' },
} satisfies Record<string, RealPolicySettingDefinition>
