<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign;

/**
 * Base contracts
 *
 * @psalm-type LibresignPagination = array{
 *     total: non-negative-int,
 *     current: ?string,
 *     next: ?string,
 *     prev: ?string,
 *     last: ?string,
 *     first: ?string,
 * }
 * @psalm-type LibresignSettings = array{
 *     canSign: bool,
 *     canRequestSign: bool,
 *     phoneNumber: string,
 *     hasSignatureFile: bool,
 *     isApprover?: bool,
 *     needIdentificationDocuments: bool,
 *     identificationDocumentsWaitingApproval: bool,
 * }
 * @psalm-type LibresignIdentifyMethodRequirement = 'required'|'optional'
 *
 * Request input contracts
 *
 * @psalm-type LibresignFolderSettings = array{
 *     folderName?: string,
 *     path?: string,
 *     separator?: string,
 *     folderPatterns?: list<array{
 *         name: string,
 *         setting?: string,
 *     }>,
 *     envelopeFolderId?: int,
 * }
 * @psalm-type LibresignParticipantRole = 'signer'|'observer'
 * @psalm-type LibresignGeolocationCollectionStatus = 'collected'|'denied'|'unavailable'|'skipped'
 * @psalm-type LibresignSignerGeolocationPolicyMode = 'disabled'|'optional'|'required'
 * @psalm-type LibresignSignerIpGeolocationPolicyMode = 'disabled'|'enabled'
 * @psalm-type LibresignGeolocationRequirement = 'disabled'|'required'
 * @psalm-type LibresignSignerIpGeolocationStatus = 'resolved'|'not_found'|'unavailable'
 * @psalm-type LibresignSignerIpGeolocationUnavailableReason = 'database_not_ready'|'address_unavailable'|'lookup_failed'
 * @psalm-type LibresignGeoIpDatabaseStatus = 'not_configured'|'not_found'|'not_readable'|'invalid_database'|'unsupported_database'|'ready'
 * @psalm-type LibresignSigningElement = array{
 *     documentElementId: int,
 *     profileNodeId?: int,
 * }
 * @psalm-type LibresignSavedSignatureFile = array{
 *     base64?: string,
 *     url?: string,
 * }
 * @psalm-type LibresignSavedSignatureElement = array{
 *     type?: 'signature'|'initial'|'date'|'datetime'|'text',
 *     elementId?: int,
 *     nodeId?: int,
 *     starred?: bool,
 *     file?: LibresignSavedSignatureFile,
 *     coordinates?: LibresignCoordinate,
 * }
 * @psalm-type LibresignSignerDeviceGeolocation = array{
 *     status: LibresignGeolocationCollectionStatus,
 *     latitude?: float,
 *     longitude?: float,
 *     accuracy?: float,
 *     timestamp?: int,
 * }
 * @psalm-type LibresignSignerIpGeolocation = array{
 *     status: LibresignSignerIpGeolocationStatus,
 *     sourceIp?: string,
 *     countryCode?: string,
 *     country?: string,
 *     regionCode?: string,
 *     region?: string,
 *     city?: string,
 *     latitude?: float,
 *     longitude?: float,
 *     accuracyRadius?: int,
 *     reason?: LibresignSignerIpGeolocationUnavailableReason,
 * }
 * @psalm-type LibresignSignerGeolocation = array{
 *     device?: LibresignSignerDeviceGeolocation,
 *     ip?: LibresignSignerIpGeolocation,
 * }
 * @psalm-type LibresignExternalSigningField = array{
 *     key: string,
 *     label: string,
 *     type: 'url'|'password',
 *     required: bool,
 *     secret: bool,
 *     validation?: array{schemes?: list<string>, allowUserInfo?: bool},
 * }
 * @psalm-type LibresignExternalSigningDriver = array{
 *     id: string,
 *     name: string,
 *     description: string,
 *     experimental: bool,
 *     available: bool,
 *     unavailableReason: ?string,
 *     fields: list<LibresignExternalSigningField>,
 * }
 * @psalm-type LibresignExternalSigningDriversResponse = array{
 *     drivers: list<LibresignExternalSigningDriver>,
 * }
 * @psalm-type LibresignExternalIntegrationSecretField = array{
 *     key: string,
 *     isConfigured: bool,
 * }
 * @psalm-type LibresignExternalIntegrationSummary = array{
 *     id: string,
 *     driverId: string,
 *     name: string,
 *     configuration: object,
 *     enabled: bool,
 *     hasSecrets: bool,
 *     revision: int,
 *     createdAt: string,
 *     updatedAt: string,
 *     driverAvailable: bool,
 * }
 * @psalm-type LibresignExternalIntegrationResponse = array{
 *     id: string,
 *     driverId: string,
 *     name: string,
 *     configuration: object,
 *     enabled: bool,
 *     hasSecrets: bool,
 *     revision: int,
 *     createdAt: string,
 *     updatedAt: string,
 *     driverAvailable: bool,
 *     secretFields: list<LibresignExternalIntegrationSecretField>,
 * }
 * @psalm-type LibresignExternalIntegrationListResponse = array{
 *     items: list<LibresignExternalIntegrationSummary>,
 *     nextCursor: ?int,
 * }
 * @psalm-type LibresignExternalIntegrationDeletionResponse = array{
 *     deleted: bool,
 * }
 * @psalm-type LibresignGeoIpConfig = array{
 *     path: ?string,
 *     status: LibresignGeoIpDatabaseStatus,
 *     databaseType?: string,
 *     buildEpoch?: int,
 *     modifiedAt?: string,
 * }
 * @psalm-type LibresignNewSigner = array{
 *     identifyMethods: list<array{
 *         method: string,
 *         value: string,
 *         requirement: LibresignIdentifyMethodRequirement,
 *     }>,
 *     displayName?: string,
 *     description?: string,
 *     notify?: non-negative-int,
 *     signingOrder?: non-negative-int,
 *     status?: int,
 *     participantRole?: LibresignParticipantRole,
 *     deviceGeolocationRequired?: bool,
 *     signingMethodRequirement?: 'libresign'|'external_certificate'|'signer_choice',
 * }
 * @psalm-type LibresignNewFile = array{
 *     base64?: string,
 *     nodeId?: non-negative-int|numeric-string,
 *     path?: string,
 *     url?: string,
 *     name?: string,
 * }
 * @psalm-type LibresignIdDocs = array{
 *     file: LibresignNewFile,
 *     name?: string,
 *     type?: string,
 * }
 *
 * Identity and signer contracts
 *
 * @psalm-type LibresignIdentifyMethod = array{
 *     method: 'account'|'email'|'signal'|'sms'|'telegram'|'whatsapp'|'whatsappbusiness'|'xmpp',
 *     value: string,
 *     requirement: LibresignIdentifyMethodRequirement,
 * }
 * @psalm-type LibresignCoordinate = array{
 *     page?: int,
 *     urx?: int,
 *     ury?: int,
 *     llx?: int,
 *     lly?: int,
 *     top?: int,
 *     left?: int,
 *     width?: int,
 *     height?: int,
 * }
 * @psalm-type LibresignVisibleElement = array{
 *     elementId: int,
 *     signRequestId: int,
 *     fileId: int,
 *     type: string,
 *     coordinates: LibresignCoordinate,
 * }
 * @psalm-type LibresignSignatureMethod = array{
 *     enabled: bool,
 *     label: string,
 *     name: string,
 * }
 * @psalm-type LibresignSignatureMethodEmailToken = array{
 *     label: string,
 *     identifyMethod: "email"|"account",
 *     needCode: bool,
 *     hasConfirmCode: bool,
 *     blurredEmail: string,
 *     hashOfEmail: string,
 * }
 * @psalm-type LibresignSignatureMethodPassword = array{
 *     label: string,
 *     name: string,
 *     hasSignatureFile: bool,
 * }
 * @psalm-type LibresignAdminSignatureMethodSetting = array{
 *     enabled: bool,
 *     label: string,
 *     name: string,
 * }
 * @psalm-type LibresignPolicySnapshotSignatureMethodSetting = array{
 *     enabled: bool,
 *     label: string,
 *     name: string,
 *     identifyMethod?: string|null,
 *     needCode?: bool,
 *     hasConfirmCode?: bool,
 *     blurredEmail?: string,
 *     hashOfEmail?: string,
 *     blurredIdentifier?: string,
 *     hashOfIdentifier?: string,
 *     hasSignatureFile?: bool,
 * }
 * @psalm-type LibresignSignatureMethods = array{
 *     clickToSign?: LibresignSignatureMethod,
 *     emailToken?: LibresignSignatureMethodEmailToken,
 *     password?: LibresignSignatureMethodPassword,
 * }
 * @psalm-type LibresignIdentifyMethodAdminSetting = array{
 *     name: string,
 *     friendly_name: string,
 *     enabled: bool,
 *     requirement: LibresignIdentifyMethodRequirement,
 *     minimumTotalVerifiedFactors?: positive-int,
 *     can_create_account?: bool,
 *     test_url?: string,
 *     signatureMethods?: array<string, LibresignAdminSignatureMethodSetting>,
 * }
 * @psalm-type LibresignIdentifyAccount = array{
 *     identify: string,
 *     isNoUser: boolean,
 *     displayName: string,
 *     subname: string,
 *     shareType?: 0|4,
 *     method?: 'account'|'email'|'signal'|'sms'|'telegram'|'whatsapp'|'whatsappbusiness'|'xmpp',
 *     iconName?: 'account'|'email'|'signal'|'sms'|'telegram'|'whatsapp'|'xmpp',
 *     emailAddress?: string,
 *     acceptsEmailNotifications?: boolean,
 * }
 * @psalm-type LibresignIdentifyAccountsResponse = list<LibresignIdentifyAccount>
 * @psalm-type LibresignNotify = array{
 *     date: non-negative-int,
 *     method: "activity"|"notify"|"mail",
 *     description?: string,
 * }
 * @psalm-type LibresignRequestedBy = array{
 *     userId: string,
 *     displayName: ?string,
 * }
 * @psalm-type LibresignDynamicMetadataValue = mixed
 * @psalm-type LibresignCertificateSubject = array<string, string|list<string>>
 * @psalm-type LibresignSignerCertificateInfo = array{
 *     serialNumber?: string,
 *     serialNumberHex?: string,
 *     hash?: string,
 *     subject?: LibresignDynamicMetadataValue,
 * }
 * @psalm-type LibresignSignerMetadata = array{
 *     remote-address?: string,
 *     user-agent?: string,
 *     deviceGeolocationRequirement?: LibresignGeolocationRequirement,
 *     signingMethodRequirement?: 'libresign'|'external_certificate'|'signer_choice',
 *     geolocation?: LibresignSignerGeolocation,
 *     notify?: list<LibresignNotify>,
 *     certificate_info?: LibresignSignerCertificateInfo,
 * }
 * @psalm-type LibresignSignerDisplayStatus = 'draft'|'ready_to_sign'|'signed'|'rejected'|'observing'|'not_signed'
 * @psalm-type LibresignSignerSummary = array{
 *     signRequestId: int,
 *     displayName: string,
 *     email?: ?string,
 *     identifyMethods?: list<LibresignIdentifyMethod>,
 *     signed: ?string,
 *     displayStatus: LibresignSignerDisplayStatus,
 *     status?: 0|1|2|3|4,
 *     statusText: string,
 *     participantRole?: LibresignParticipantRole,
 * }
 * @psalm-type LibresignSignerRejection = array{
 *     rejectedAt: string,
 *     comment?: string,
 *     commentPrivate?: bool,
 * }
 * @psalm-type LibresignSignerExternalSigning = array{
 *     offered: bool,
 *     unresolved: bool,
 * }
 * @psalm-type LibresignSignerDetail = array{
 *     signRequestId: int,
 *     displayName: string,
 *     email?: ?string,
 *     identifyMethods?: list<LibresignIdentifyMethod>,
 *     signed: ?string,
 *     displayStatus: LibresignSignerDisplayStatus,
 *     status?: 0|1|2|3|4,
 *     statusText: string,
 *     participantRole?: LibresignParticipantRole,
 *     description: ?string,
 *     subject?: LibresignCertificateSubject,
 *     request_sign_date: string,
 *     valid_from?: string,
 *     valid_to?: string,
 *     remote_address?: string,
 *     user_agent?: string,
 *     notify?: list<LibresignNotify>,
 *     userId?: string,
 *     sign_date?: ?string,
 *     sign_request_uuid?: string,
 *     hash_algorithm?: string,
 *     covers_entire_document?: bool,
 *     document_modification_state?: 'unchanged'|'unsigned_content'|'trailing_data'|'invalid_byte_range'|'invalid_eof_boundary',
 *     me: bool,
 *     signingOrder?: non-negative-int,
 *     visibleElements: list<LibresignVisibleElement>,
 *     signatureMethods?: LibresignSignatureMethods,
 *     externalSigning?: LibresignSignerExternalSigning,
 *     uid?: string,
 *     metadata?: LibresignSignerMetadata,
 *     rejection?: LibresignSignerRejection,
 * }
 *
 * Notification delivery status
 *
 * @psalm-type LibresignNotificationStatusResponse = array{
 *     status: 'processing'|'completed'|'attention_required'|'not_found',
 *     complete: bool,
 *     channels: list<array{
 *         channel: string,
 *         state: string,
 *     }>,
 * }
 *
 * Shared feedback and action contracts
 *
 * @psalm-type LibresignInfoMessage = array{
 *     type: 'info',
 *     message: string,
 * }
 * @psalm-type LibresignErrorItem = array{
 *     message: string,
 *     title?: string,
 * }
 * @psalm-type LibresignErrorsResponse = array{
 *     errors: list<LibresignErrorItem>,
 * }
 * @psalm-type LibresignMessageResponse = array{
 *     message: string,
 * }
 * @psalm-type LibresignMessagesResponse = array{
 *     messages: list<string>,
 * }
 * @psalm-type LibresignErrorResponse = array{
 *     error: string,
 * }
 * @psalm-type LibresignDangerMessage = array{
 *     type: 'danger',
 *     message: string,
 * }
 * @psalm-type LibresignDangerMessagesResponse = array{
 *     messages: list<LibresignDangerMessage>,
 * }
 * @psalm-type LibresignActionErrorWithCode = array{
 *     message: string,
 *     title?: string,
 *     code?: int,
 * }
 * @psalm-type LibresignStatusMessageResponse = array{
 *     message: string,
 *     status: string,
 * }
 * @psalm-type LibresignSuccessStatusResponse = array{
 *     status: 'success',
 * }
 * @psalm-type LibresignFailureStatusResponse = array{
 *     status: 'failure',
 *     message: string,
 * }
 * @psalm-type LibresignActionErrorResponse = array{
 *     action: int,
 *     errors: list<LibresignErrorItem>,
 *     messages?: list<LibresignInfoMessage>,
 *     message?: string,
 * }
 * @psalm-type LibresignActionMessageResponse = array{
 *     action: int,
 *     message: string,
 * }
 * @psalm-type LibresignSignerCreateAccountResponse = array{
 *     action: int,
 *     settings: array{
 *         accountHash: string,
 *     },
 *     message: string,
 * }
 * @psalm-type LibresignSignerAuthenticationRequiredResponse = array{
 *     action: int,
 *     page_state: 'authentication_required',
 *     page_state_data: array{
 *         title: string,
 *         description: string,
 *         noteType: string,
 *         icon: string,
 *     },
 *     errors: list<LibresignErrorItem>,
 * }
 * @psalm-type LibresignSignerRenewPromptResponse = array{
 *     action: int,
 *     title: string,
 *     body: string,
 *     uuid: string,
 *     renewButton: string,
 * }
 * @psalm-type LibresignSignerLoginRequiredResponse = array{
 *     action: int,
 *     errors: list<string>,
 *     redirect: string,
 * }
 * @psalm-type LibresignFileUuidReference = array{
 *     uuid: string,
 * }
 * @psalm-type LibresignSigningJob = array{
 *     status: 'SIGNING_IN_PROGRESS',
 *     file: LibresignFileUuidReference,
 * }
 * @psalm-type LibresignSignActionResponse = array{
 *     action: int,
 *     message?: string,
 *     file?: LibresignFileUuidReference,
 *     job?: LibresignSigningJob,
 *     signatureSaveStatus?: 'saved'|'failed',
 * }
 * @psalm-type LibresignSignActionErrorResponse = array{
 *     action: int,
 *     errors: list<LibresignActionErrorWithCode>,
 *     redirect?: string,
 * }
 * @psalm-type LibresignSignatureRejectionResponse = array{
 *     message: string,
 *     signRequestId: int,
 *     status: int,
 *     statusText: string,
 *     rejectedAt: string,
 *     workflowCanceled: bool,
 * }
 *
 * Certificate and admin contracts
 *
 * @psalm-type LibresignConfigureCheck = array{
 *     message: string,
 *     resource: string,
 *     status: "error"|"info"|"success",
 *     tip: string,
 * }
 * @psalm-type LibresignConfigureChecksResponse = list<LibresignConfigureCheck>
 * @psalm-type LibresignParsedCertificate = array{
 *     name: string,
 *     subject: LibresignCertificateSubject,
 *     hash: string,
 *     issuer: LibresignCertificateSubject,
 *     version: int,
 *     serialNumber: string,
 *     serialNumberHex: string,
 *     validFrom: string,
 *     validTo: string,
 *     validFrom_time_t: int,
 *     validTo_time_t: int,
 *     signatureTypeSN: string,
 *     signatureTypeLN: string,
 *     signatureTypeNID: int,
 *     purposes: array<string, list<bool|string>>,
 *     extensions: array<string, string>,
 *     valid_from: string,
 *     valid_to: string,
 *     crl_urls: list<string>,
 *     crl_validation: 'valid'|'revoked'|'disabled'|'legacy_distribution_point'|'urls_inaccessible'|'validation_error'|'validation_failed'|'no_urls'|'missing',
 *     crl_revoked_at?: string,
 * }
 * @psalm-type LibresignCertificatePfxData = array{
 *     name: string,
 *     subject: LibresignCertificateSubject,
 *     hash: string,
 *     issuer: LibresignCertificateSubject,
 *     version: int,
 *     serialNumber: string,
 *     serialNumberHex: string,
 *     validFrom: string,
 *     validTo: string,
 *     validFrom_time_t: int,
 *     validTo_time_t: int,
 *     signatureTypeSN: string,
 *     signatureTypeLN: string,
 *     signatureTypeNID: int,
 *     purposes: array<string, list<bool|string>>,
 *     extensions: array<string, string>,
 *     valid_from: string,
 *     valid_to: string,
 *     crl_urls: list<string>,
 *     crl_validation: 'valid'|'revoked'|'disabled'|'legacy_distribution_point'|'urls_inaccessible'|'validation_error'|'validation_failed'|'no_urls'|'missing',
 *     crl_revoked_at?: string,
 *     extracerts?: list<LibresignParsedCertificate>,
 * }
 * @psalm-type LibresignRootCertificateName = array{
 *     id: string,
 *     value: string|list<string>|null,
 * }
 * @psalm-type LibresignRootCertificate = array{
 *     commonName: string,
 *     names: list<LibresignRootCertificateName>,
 * }
 * @psalm-type LibresignPolicySection = array{
 *      OID: string,
 *      CPS: string,
 *  }
 * @psalm-type LibresignEngineHandler = array{
 *     configPath: string,
 *     cfsslUri?: string,
 *     policySection: list<LibresignPolicySection>,
 *     rootCert: LibresignRootCertificate,
 * }
 * @psalm-type LibresignCertificateDataGenerated = array{
 *     configPath: string,
 *     cfsslUri?: string,
 *     policySection: list<LibresignPolicySection>,
 *     rootCert: LibresignRootCertificate,
 *     generated: boolean,
 * }
 * @psalm-type LibresignEngineHandlerResponse = array{
 *     data: LibresignEngineHandler,
 * }
 * @psalm-type LibresignCertificateEngineConfigResponse = array{
 *     engine: 'cfssl'|'none'|'openssl',
 *     identify_methods: list<LibresignIdentifyMethodAdminSetting>,
 * }
 * @psalm-type LibresignHasRootCertResponse = array{
 *     hasRootCert: bool,
 * }
 * @psalm-type LibresignCertificatePolicyResponse = array{
 *     status: 'success',
 *     CPS: string,
 * }
 * @psalm-type LibresignFooterTemplateResponse = array{
 *     template: string,
 *     isDefault: bool,
 *     template_variables: array<string, array{
 *         description?: string,
 *         type?: string,
 *         example?: string|int,
 *         default?: string,
 *     }>,
 *     preview_width: int,
 *     preview_height: int,
 *     preview_zoom: int,
 * }
 * @psalm-type LibresignActiveSigningItem = array{
 *     id: int,
 *     uuid: string,
 *     name: string,
 *     signerEmail: string,
 *     signerDisplayName: string,
 *     updatedAt: int,
 * }
 * @psalm-type LibresignActiveSigningsResponse = array{
 *     data: list<LibresignActiveSigningItem>,
 * }
 *
 * Validation and progress contracts
 *
 * @psalm-type LibresignPolicyScope = 'system'|'group'|'user'
 * @psalm-type LibresignUserConfigValue = string|bool|numeric|list<mixed>|array<string, mixed>
 * @psalm-type LibresignEffectivePolicyValue = null|bool|numeric|string|array<string, mixed>
 * @psalm-type LibresignPolicyValueMap = array<string, LibresignEffectivePolicyValue>
 * @psalm-type LibresignPolicyActiveContext = array{
 *     type: 'group',
 *     id: non-empty-string,
 * }
 * @psalm-type LibresignRequestPolicyOverrides = array<string, LibresignEffectivePolicyValue|list<LibresignEffectivePolicyValue>>
 * @psalm-type LibresignRequestPolicy = array{
 *     overrides?: LibresignRequestPolicyOverrides,
 *     activeContext?: LibresignPolicyActiveContext,
 * }
 * @psalm-type LibresignEffectivePolicyMeta = array{
 *     defaultSystemValue?: LibresignEffectivePolicyValue,
 *     appConfigKey?: string,
 *     userPreferenceKey?: string,
 *     resolutionMode?: string,
 *     supportsGroupAdminDelegation?: bool,
 *     canCreateDescendantRules?: bool,
 *     supportsUserPreference?: bool,
 *     supportedScopes?: list<LibresignPolicyScope>,
 *     backendOnly?: bool,
 *     helper?: bool,
 *     parentPolicyKey?: string,
 *     compositeChildren?: list<string>,
 *     mailProviderAvailable?: bool,
 *     validationUrlIsPrivate?: bool,
 *     observerProfileEnabled?: bool,
 * }
 * @psalm-type LibresignEffectivePolicyWriteState = array{
 *     policyKey: string,
 *     effectiveValue: LibresignEffectivePolicyValue,
 *     inheritedValue: LibresignEffectivePolicyValue,
 *     meta?: LibresignEffectivePolicyMeta,
 *     sourceScope: string,
 *     visible: bool,
 *     editableByCurrentActor: bool,
 *     allowedValues: list<LibresignEffectivePolicyValue>,
 *     canSaveAsUserDefault: bool,
 *     canUseAsRequestOverride: bool,
 *     preferenceWasCleared: bool,
 *     blockedBy: ?string,
 * }
 * @psalm-type LibresignEffectivePolicyState = array{
 *     policyKey: string,
 *     effectiveValue: LibresignEffectivePolicyValue,
 *     inheritedValue: LibresignEffectivePolicyValue,
 *     meta?: LibresignEffectivePolicyMeta,
 *     sourceScope: string,
 *     visible: bool,
 *     editableByCurrentActor: bool,
 *     allowedValues: list<LibresignEffectivePolicyValue>,
 *     canSaveAsUserDefault: bool,
 *     canUseAsRequestOverride: bool,
 *     preferenceWasCleared: bool,
 *     blockedBy: ?string,
 *     groupCount: non-negative-int,
 *     userCount: non-negative-int,
 *     everyoneCount: non-negative-int,
 * }
 * @psalm-type LibresignPublicValidationPolicyState = array{
 *     policyKey: string,
 *     effectiveValue: string,
 * }
 * @psalm-type LibresignPublicValidationEffectivePoliciesResponse = array{
 *     policies: array<string, LibresignPublicValidationPolicyState>,
 * }
 * @psalm-type LibresignEffectivePoliciesResponse = array{
 *     policies: array<string, LibresignEffectivePolicyState>,
 * }
 * @psalm-type LibresignGroupPolicyState = array{
 *     policyKey: string,
 *     scope: 'group',
 *     targetId: string,
 *     value: null|LibresignEffectivePolicyValue,
 *     effectiveValue?: null|LibresignEffectivePolicyValue,
 *     allowChildOverride: bool,
 *     visibleToChild: bool,
 *     allowedValues: list<LibresignEffectivePolicyValue>,
 *     deletableByCurrentActor: bool,
 * }
 * @psalm-type LibresignGroupPolicyResponse = array{
 *     policy: LibresignGroupPolicyState,
 * }
 * @psalm-type LibresignSystemPolicyState = array{
 *     policyKey: string,
 *     scope: 'system'|'global',
 *     value: null|LibresignEffectivePolicyValue,
 *     allowChildOverride: bool,
 *     visibleToChild: bool,
 *     allowedValues: list<LibresignEffectivePolicyValue>,
 * }
 * @psalm-type LibresignSystemPolicyResponse = array{
 *     policy: LibresignSystemPolicyState,
 * }
 * @psalm-type LibresignUserPolicyState = array{
 *     policyKey: string,
 *     scope: 'user_policy',
 *     targetId: string,
 *     value: null|LibresignEffectivePolicyValue,
 *     allowChildOverride: bool,
 * }
 * @psalm-type LibresignUserPolicyResponse = array{
 *     policy: LibresignUserPolicyState,
 * }
 * @psalm-type LibresignEffectiveCompoundPolicyWriteResponse = array{
 *     message: string,
 *     policies: array<string, LibresignEffectivePolicyWriteState>,
 * }
 * @psalm-type LibresignGroupCompoundPolicyWriteResponse = array{
 *     message: string,
 *     policies: array<string, LibresignGroupPolicyState>,
 * }
 * @psalm-type LibresignUserCompoundPolicyWriteResponse = array{
 *     message: string,
 *     policies: array<string, LibresignUserPolicyState>,
 * }
 * @psalm-type LibresignGroupPolicyWriteResponse = array{
 *     message: string,
 *     policy: LibresignGroupPolicyState,
 * }
 * @psalm-type LibresignSystemPolicyWriteResponse = array{
 *     message: string,
 *     policy: LibresignEffectivePolicyWriteState,
 * }
 * @psalm-type LibresignUserPolicyWriteResponse = array{
 *     message: string,
 *     policy: LibresignUserPolicyState,
 * }
 * @psalm-type LibresignPolicySnapshotEntry = array{
 *     effectiveValue: string,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotLegalInformationEntry = array{
 *     effectiveValue: string,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotNumericEntry = array{
 *     effectiveValue: int,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotBooleanEntry = array{
 *     effectiveValue: bool,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotIdentificationDocumentsValue = array{
 *     enabled: bool,
 *     approvers: list<string>,
 * }
 * @psalm-type LibresignPolicySnapshotIdentificationDocumentsEntry = array{
 *     effectiveValue: LibresignPolicySnapshotIdentificationDocumentsValue,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotIdentifyMethodFactor = array{
 *     name: string,
 *     enabled: bool,
 *     signatureMethods?: array<string, LibresignPolicySnapshotSignatureMethodSetting>,
 *     signatureMethodEnabled?: string,
 *     requirement?: LibresignIdentifyMethodRequirement,
 *     minimumTotalVerifiedFactors?: positive-int,
 *     friendly_name?: string,
 * }
 * @psalm-type LibresignPolicySnapshotIdentifyMethodsEntry = array{
 *     effectiveValue: list<LibresignPolicySnapshotIdentifyMethodFactor>,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotSignerGeolocationValue = array{
 *     mode: LibresignSignerGeolocationPolicyMode,
 * }
 * @psalm-type LibresignPolicySnapshotSignerGeolocationEntry = array{
 *     effectiveValue: LibresignPolicySnapshotSignerGeolocationValue,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotSignerIpGeolocationValue = array{
 *     mode: LibresignSignerIpGeolocationPolicyMode,
 * }
 * @psalm-type LibresignPolicySnapshotSignerIpGeolocationEntry = array{
 *     effectiveValue: LibresignPolicySnapshotSignerIpGeolocationValue,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignSignatureRejectionCommentMode = 'disabled'|'optional'|'required'
 * @psalm-type LibresignSignatureRejectionBehavior = 'cancel'|'continue'
 * @psalm-type LibresignSignatureRejectionVisibility = 'requester'|'participants'|'public'
 * @psalm-type LibresignPolicySnapshotSignatureRejectionBehaviorEntry = array{
 *     effectiveValue: LibresignSignatureRejectionBehavior,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotSignatureRejectionCommentModeEntry = array{
 *     effectiveValue: LibresignSignatureRejectionCommentMode,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignPolicySnapshotSignatureRejectionVisibilityEntry = array{
 *     effectiveValue: LibresignSignatureRejectionVisibility,
 *     sourceScope: string,
 * }
 * @psalm-type LibresignValidatePolicySnapshot = array{
 *     docmdp?: LibresignPolicySnapshotNumericEntry,
 *     signature_flow?: LibresignPolicySnapshotEntry,
 *     add_footer?: LibresignPolicySnapshotEntry,
 *     legal_information?: LibresignPolicySnapshotLegalInformationEntry,
 *     identification_documents?: LibresignPolicySnapshotIdentificationDocumentsEntry,
 *     identify_methods?: LibresignPolicySnapshotIdentifyMethodsEntry,
 *     signer_device_geolocation?: LibresignPolicySnapshotSignerGeolocationEntry,
 *     signer_ip_geolocation?: LibresignPolicySnapshotSignerIpGeolocationEntry,
 *     enable_observer_profile?: LibresignPolicySnapshotBooleanEntry,
 *     rejection_enabled?: LibresignPolicySnapshotBooleanEntry,
 *     rejection_behavior?: LibresignPolicySnapshotSignatureRejectionBehaviorEntry,
 *     rejection_comment_mode?: LibresignPolicySnapshotSignatureRejectionCommentModeEntry,
 *     rejection_visibility?: LibresignPolicySnapshotSignatureRejectionVisibilityEntry,
 *     rejection_comment_visibility?: LibresignPolicySnapshotSignatureRejectionVisibilityEntry,
 * }
 * @psalm-type LibresignValidateMetadata = array{
 *     extension: string,
 *     p: int,
 *     d?: list<array{w: float, h: float}>,
 *     original_file_deleted?: bool,
 *     policy_snapshot?: LibresignValidatePolicySnapshot,
 *     pdfVersion?: string,
 *     status_changed_at?: string,
 * }
 * @psalm-type LibresignFileRuntimeMetadata = LibresignValidateMetadata|array<string, mixed>
 * @psalm-type LibresignValidationPageResolution = array{
 *     w: float,
 *     h: float,
 * }
 * @psalm-type LibresignValidationPage = array{
 *     number: int,
 *     url: string,
 *     resolution: LibresignValidationPageResolution,
 * }
 * @psalm-type LibresignValidatedChildSigner = array{
 *     signRequestId: int,
 *     displayName: string,
 *     email?: ?string,
 *     identifyMethods?: list<LibresignIdentifyMethod>,
 *     signed: ?string,
 *     displayStatus: LibresignSignerDisplayStatus,
 *     status?: 0|1|2|3|4,
 *     statusText: string,
 *     participantRole?: LibresignParticipantRole,
 *     visibleElements?: list<LibresignVisibleElement>,
 * }
 * @psalm-type LibresignValidatedChildFile = array{
 *     id: int,
 *     uuid: string,
 *     name: string,
 *     status: int,
 *     statusText: string,
 *     nodeId: ?int,
 *     totalPages?: non-negative-int,
 *     size: non-negative-int,
 *     pdfVersion?: string,
 *     signers: list<LibresignValidatedChildSigner>,
 *     file?: string,
 *     metadata: LibresignValidateMetadata,
 * }
 * @psalm-type LibresignValidatedFile = array{
 *     id: int,
 *     uuid: string,
 *     name: string,
 *     status: 0|1|2|3|4|6,
 *     statusText: string,
 *     nodeId: non-negative-int|null,
 *     nodeType: 'file'|'envelope',
 *     signatureFlow: 'none'|'parallel'|'ordered_numeric',
 *     policySnapshotFrozen?: bool,
 *     observerProfileEnabled?: bool,
 *     docmdpLevel?: int,
 *     filesCount: int<0, max>,
 *     files: list<LibresignValidatedChildFile>,
 *     totalPages: non-negative-int,
 *     size: non-negative-int,
 *     pdfVersion: string,
 *     created_at: string,
 *     requested_by: LibresignRequestedBy,
 *     file?: string,
 *     url?: string,
 *     mime?: string,
 *     pages?: list<LibresignValidationPage>,
 *     metadata?: LibresignValidateMetadata,
 *     signers?: list<LibresignSignerDetail>,
 *     signersCount?: int<0, max>,
 *     settings?: LibresignSettings,
 *     messages?: list<LibresignInfoMessage>,
 *     visibleElements?: list<LibresignVisibleElement>,
 * }
 * @psalm-type LibresignValidatedFileResponse = array{
 *     id: int,
 *     uuid: string,
 *     name: string,
 *     status: 0|1|2|3|4|6,
 *     statusText: string,
 *     nodeId: non-negative-int|null,
 *     nodeType: 'file'|'envelope',
 *     signatureFlow: 'none'|'parallel'|'ordered_numeric',
 *     policySnapshotFrozen?: bool,
 *     observerProfileEnabled?: bool,
 *     docmdpLevel?: int,
 *     filesCount: int<0, max>,
 *     files: list<LibresignValidatedChildFile>,
 *     totalPages: non-negative-int,
 *     size: non-negative-int,
 *     pdfVersion: string,
 *     created_at: string,
 *     requested_by: LibresignRequestedBy,
 *     file?: string,
 *     url?: string,
 *     mime?: string,
 *     pages?: list<LibresignValidationPage>,
 *     metadata?: LibresignValidateMetadata,
 *     signers?: list<LibresignSignerDetail>,
 *     signersCount?: int<0, max>,
 *     settings?: LibresignSettings,
 *     messages?: list<LibresignInfoMessage>,
 *     visibleElements?: list<LibresignVisibleElement>,
 *     effective_policies?: LibresignPublicValidationEffectivePoliciesResponse,
 * }
 * @psalm-type LibresignProgressError = array{
 *     message: string,
 *     code?: int,
 *     timestamp?: string,
 *     fileId?: int,
 *     signRequestId?: int,
 *     signRequestUuid?: string,
 * }
 * @psalm-type LibresignProgressFile = array{
 *     id: int,
 *     name: string,
 *     status: int,
 *     statusText: string,
 *     error?: LibresignProgressError,
 * }
 * @psalm-type LibresignProgressSigner = array{
 *     id: int,
 *     displayName: string,
 *     signed: ?string,
 *     status: int,
 * }
 * @psalm-type LibresignProgressPayload = array{
 *     total: int,
 *     signed: int,
 *     inProgress: int,
 *     pending: int,
 *     errors?: int,
 *     files?: list<LibresignProgressFile>,
 *     signers?: list<LibresignProgressSigner>,
 * }
 * @psalm-type LibresignProgressResponse = array{
 *     status: 'NOT_LIBRESIGN_FILE'|'DRAFT'|'ABLE_TO_SIGN'|'PARTIAL_SIGNED'|'SIGNED'|'DELETED'|'SIGNING_IN_PROGRESS'|'ERROR'|'UNKNOWN',
 *     statusCode: int,
 *     statusText: string,
 *     fileId: int,
 *     progress: LibresignProgressPayload,
 *     file?: LibresignValidatedFile,
 *     error?: LibresignProgressError,
 * }
 *
 * File and listing contracts
 *
 * @psalm-type LibresignFileSummary = array{
 *     id: int,
 *     nodeId: ?int,
 *     uuid: string,
 *     name: non-falsy-string,
 *     status: int,
 *     statusText: string,
 *     nodeType: 'file'|'envelope',
 *     created_at: string,
 *     metadata: LibresignFileRuntimeMetadata,
 *     docmdpLevel: int,
 *     signatureFlow: 'none'|'parallel'|'ordered_numeric',
 *     policySnapshotFrozen: bool,
 *     signersCount: int,
 *     signers: list<LibresignSignerSummary>,
 *     requested_by: LibresignRequestedBy,
 *     filesCount: int<0, max>,
 *     canSign: bool,
 * }
 * @psalm-type LibresignFileListItem = array{
 *     fileId: int,
 *     id: int,
 *     nodeId: ?int,
 *     uuid: string,
 *     name: non-falsy-string,
 *     status: int,
 *     statusText: string,
 *     docmdpLevel: int,
 *     signersCount: int,
 *     file: string,
 *     metadata: LibresignFileRuntimeMetadata,
 *     size: non-negative-int,
 *     signers: list<LibresignSignerSummary>,
 * }
 * @psalm-type LibresignDetailedFile = array{
 *     created_at: string,
 *     files: list<LibresignFileListItem>,
 *     filesCount: int<0, max>,
 *     id: int,
 *     nodeId: ?int,
 *     uuid: string,
 *     name: non-falsy-string,
 *     status: int,
 *     statusText: string,
 *     nodeType: 'file'|'envelope',
 *     metadata: LibresignFileRuntimeMetadata,
 *     size: non-negative-int,
 *     docmdpLevel: int,
 *     signatureFlow: 'none'|'parallel'|'ordered_numeric',
 *     policySnapshotFrozen: bool,
 *     visibleElements: list<LibresignVisibleElement>,
 *     signers: list<LibresignSignerDetail>,
 *     signersCount: int,
 *     requested_by: LibresignRequestedBy,
 * }
 * @psalm-type LibresignDetailedFileResponse = array{
 *     created_at: string,
 *     files: list<LibresignFileListItem>,
 *     filesCount: int<0, max>,
 *     id: int,
 *     nodeId: ?int,
 *     uuid: string,
 *     name: non-falsy-string,
 *     status: int,
 *     statusText: string,
 *     nodeType: 'file'|'envelope',
 *     metadata: LibresignFileRuntimeMetadata,
 *     size: non-negative-int,
 *     docmdpLevel: int,
 *     signatureFlow: 'none'|'parallel'|'ordered_numeric',
 *     policySnapshotFrozen: bool,
 *     visibleElements: list<LibresignVisibleElement>,
 *     signers: list<LibresignSignerDetail>,
 *     signersCount: int,
 *     requested_by: LibresignRequestedBy,
 *     message: string,
 * }
 * @psalm-type LibresignFileListResponse = array{
 *     pagination: LibresignPagination,
 *     data: list<LibresignFileSummary|LibresignDetailedFile>,
 *     settings?: LibresignSettings,
 * }
 *
 * Account, elements, and ID document contracts
 *
 * @psalm-type LibresignIdDocFile = array{
 *     account: array{
 *         userId: string,
 *         displayName: string,
 *     },
 *     file_type: array{
 *         type: string,
 *         name: string,
 *         description: ?string,
 *     },
 *     created_at: string,
 *     rejection: ?array{
 *         reason: string,
 *         at: string,
 *         by?: string,
 *     },
 *     file: array{
 *         name: string,
 *         status: 0|1|2|3|4|6,
 *         statusText: string,
 *         created_at: string,
 *         file: array{
 *             type: string,
 *             nodeId: non-negative-int,
 *             signedNodeId: non-negative-int,
 *             url: string,
 *         },
 *         uuid: string,
 *         signers: list<LibresignSignerDetail>,
 *     },
 * }
 * @psalm-type LibresignFileElementIdResponse = array{
 *     fileElementId: int,
 * }
 * @psalm-type LibresignUserElement = array{
 *     id: int,
 *     type: string,
 *     file: array{
 *         url: string,
 *         nodeId: int,
 *     },
 *     userId: string,
 *     starred: bool,
 *     createdAt: string,
 * }
 * @psalm-type LibresignSessionElement = array{
 *     type: string,
 *     file: array{
 *         url: string,
 *         nodeId: int,
 *     },
 *     starred: bool,
 *     createdAt: string,
 * }
 * @psalm-type LibresignSessionElementsResponse = array{
 *     elements: list<LibresignSessionElement>,
 * }
 * @psalm-type LibresignUserElementsResponse = array{
 *     elements: list<LibresignUserElement|LibresignSessionElement>,
 * }
 * @psalm-type LibresignUserElementsMessageResponse = array{
 *     elements: list<LibresignUserElement|LibresignSessionElement>,
 *     message: string,
 * }
 * @psalm-type LibresignAccountMeResponse = array{
 *     account: array{
 *         uid: string,
 *         emailAddress: string,
 *         displayName: string,
 *     },
 *     settings: array{
 *         canRequestSign: bool,
 *         hasSignatureFile: bool,
 *         phoneNumber: string,
 *     },
 * }
 * @psalm-type LibresignAccountSettingsUpdateResponse = array{
 *     data: array{
 *         userId: string,
 *         phone: string,
 *         message: string,
 *     },
 * }
 * @psalm-type LibresignConfigValueResponse = array{
 *     key: string,
 *     value: ?string,
 * }
 * @psalm-type LibresignIdDocsUploadErrorResponse = array{
 *     file: ?int,
 *     type: 'info'|'warning'|'danger',
 *     message: string,
 * }
 * @psalm-type LibresignIdDocsListResponse = array{
 *     pagination: LibresignPagination,
 *     data: list<LibresignIdDocFile>,
 * }
 * @psalm-type LibresignIdDocsApprovalListResponse = array{
 *     pagination: LibresignPagination,
 *     data: list<LibresignIdDocFile>,
 * }
 * @psalm-type LibresignCreateToSignPdfReference = array{
 *     url: string,
 * }
 * @psalm-type LibresignCreateToSignResponse = array{
 *     action: 2000|2500,
 *     message: string,
 *     description?: null|string,
 *     filename?: string,
 *     pdf?: LibresignCreateToSignPdfReference,
 * }
 *
 * CRL contracts
 *
 * @psalm-type LibresignCrlErrorResponse = array{
 *     error: string,
 *     message: string,
 * }
 * @psalm-type LibresignCrlCertificateStatusResponse = array{
 *     serial_number: string,
 *     status: 'valid'|'revoked'|'expired'|'unknown',
 *     checked_at: string,
 *     reason_code?: null|int,
 *     revoked_at?: string,
 *     valid_to?: string,
 * }
 * @psalm-type LibresignCrlListItem = array{
 *     id: int,
 *     serial_number: string,
 *     owner: string,
 *     status: 'issued'|'revoked',
 *     certificate_type: string,
 *     engine: string,
 *     instance_id: ?string,
 *     generation: ?int,
 *     issued_at: ?string,
 *     valid_to: ?string,
 *     revoked_at: ?string,
 *     reason_code: ?int,
 *     comment: ?string,
 *     revoked_by: ?string,
 *     invalidity_date: ?string,
 *     crl_number: ?int,
 * }
 * @psalm-type LibresignCrlListResponse = array{
 *     data: list<LibresignCrlListItem>,
 *     total: int,
 *     page: int,
 *     length: int,
 * }
 * @psalm-type LibresignCrlRevokeResponse = array{
 *     success: bool,
 *     message: string,
 * }
 *
 * Capabilities contracts
 *
 * @psalm-type LibresignCapabilities = array{
 *     features: list<string>,
 *     config: array{
 *         show-confetti: bool,
 *         sign-elements: array{
 *             is-available: bool,
 *             can-create-signature: bool,
 *             full-signature-width: float,
 *             full-signature-height: float,
 *             signature-width: float,
 *             signature-height: float,
 *             draw-ink-color: string,
 *         },
 *         envelope: array{
 *             is-available: bool,
 *         },
 *         upload: array{
 *             max-file-uploads: int,
 *         },
 *     },
 *     version: string,
 * }
 *
 * @psalm-type LibresignExternalSigningSession = array{
 *     id: string,
 *     status: string,
 *     revision: int,
 *     integrationId: string,
 *     credentialId: string,
 *     certificateSha256: string,
 *     expiresAt: string,
 * }
 * @psalm-type LibresignExternalSigningIntegrationOption = array{
 *     id: string,
 *     name: string,
 *     driverId: string,
 *     personalAuthorization: bool,
 * }
 * @psalm-type LibresignExternalSigningCredential = array{
 *     id: string,
 *     certificateSha256: string,
 *     subject: string,
 *     keyType: 'rsa'|'ec',
 *     validTo: string,
 * }
 * @psalm-type LibresignExternalSigningAvailabilityResponse = array{
 *     integrations: list<LibresignExternalSigningIntegrationOption>,
 *     credentials: list<LibresignExternalSigningCredential>,
 * }
 * @psalm-type LibresignExternalSigningStartResponse = array{
 *     session: LibresignExternalSigningSession,
 * }
 * @psalm-type LibresignExternalSigningStatusResponse = array{
 *     session: null|LibresignExternalSigningSession,
 * }
 * @psalm-type LibresignExternalSigningPublication = array{
 *     status: string,
 *     sessionId: string,
 *     signedNodeId: int,
 *     signedHash: string,
 * }
 * @psalm-type LibresignExternalSigningContinueResponse = array{
 *     session: LibresignExternalSigningSession,
 *     publication: null|LibresignExternalSigningPublication,
 * }
 */
class ResponseDefinitions {
}
