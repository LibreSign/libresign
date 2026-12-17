/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { components as ApiComponents, operations as ApiOperations } from './openapi/openapi.ts'
import type { components as AdminComponents, operations as AdminOperations } from './openapi/openapi-administration.ts'

type ApiJsonBody<TRequestBody> = TRequestBody extends {
	content: {
		'application/json': infer Body
	}
}
	? Body
	: never

type ApiOperationRequestBody<TOperation> = TOperation extends {
	requestBody?: infer RequestBody
}
	? NonNullable<RequestBody>
	: never

type ApiOperationResponses<TOperation> = TOperation extends {
	responses: infer Responses
}
	? Responses
	: never

type ApiOcsJsonData<TResponse> = TResponse extends {
	content: {
		'application/json': {
			ocs: {
				data: infer Data
			}
		}
	}
}
	? Data
	: never

type ApiRequestJsonBody<TOperation> = ApiJsonBody<ApiOperationRequestBody<TOperation>>

type ApiOcsResponseData<TOperation, TStatusCode extends keyof ApiOperationResponses<TOperation>>
	= ApiOcsJsonData<ApiOperationResponses<TOperation>[TStatusCode]>

type ApiRecordValue<TRecord> = TRecord extends Record<string, infer TValue>
	? TValue
	: never

export type SignatureFlowMode = ApiComponents['schemas']['DetailedFileResponse']['signatureFlow']
export type SignatureFlowValue = SignatureFlowMode
export type EffectivePoliciesResponse = ApiOcsResponseData<ApiOperations['policy-effective'], 200>
export type EffectivePoliciesState = EffectivePoliciesResponse['policies']
type OpenApiEffectivePolicyState = ApiRecordValue<EffectivePoliciesState>
type OpenApiEffectivePolicyMeta = Exclude<OpenApiEffectivePolicyState['meta'], undefined>
export type EffectivePolicyMeta = OpenApiEffectivePolicyMeta & {
	appConfigKey?: string
	userPreferenceKey?: string
	resolutionMode?: string
	canCreateDescendantRules?: boolean
	supportsGroupAdminDelegation?: boolean
	supportsUserPreference?: boolean
	supportedScopes?: Array<'system' | 'group' | 'user'>
	backendOnly?: boolean
	helper?: boolean
	parentPolicyKey?: string
	compositeChildren?: string[]
	mailProviderAvailable?: boolean
	validationUrlIsPrivate?: boolean
	observerProfileEnabled?: boolean
}
export type EffectivePolicyState = Omit<OpenApiEffectivePolicyState, 'meta'> & {
	meta?: EffectivePolicyMeta
}
type OpenApiEffectivePolicyValue = Exclude<OpenApiEffectivePolicyState['effectiveValue'], undefined>
type OpenApiEffectivePolicyObjectValue = Extract<NonNullable<OpenApiEffectivePolicyValue>, { [key: string]: Record<string, never> }>
type OpenApiEffectivePolicyPrimitiveValue = Exclude<NonNullable<OpenApiEffectivePolicyValue>, OpenApiEffectivePolicyObjectValue>
export type EffectivePolicyObjectValue = object
export type EffectivePolicyValue = OpenApiEffectivePolicyPrimitiveValue | EffectivePolicyObjectValue | null
export type PolicyWriteValue = Exclude<ApiRequestJsonBody<AdminOperations['policy-set-system']>['value'], undefined>
export type GroupPolicyResponse = ApiOcsResponseData<ApiOperations['policy-get-group'], 200>
type OpenApiGroupPolicyState = GroupPolicyResponse['policy']
export type GroupPolicyState = OpenApiGroupPolicyState & {
	deletableByCurrentActor: boolean
}
export type GroupPolicyListResponse = {
	policies: GroupPolicyState[]
}

type OpenApiSystemPolicyResponse = ApiOcsResponseData<AdminOperations['policy-get-system'], 200>
type OpenApiSystemPolicyState = OpenApiSystemPolicyResponse['policy']
type OpenApiUserPolicyResponse = ApiOcsResponseData<ApiOperations['policy-get-user-policy-for-user'], 200>
type OpenApiUserPolicyState = OpenApiUserPolicyResponse['policy']

export type SystemPolicyState = Omit<OpenApiSystemPolicyState, 'value'> & {
	value: EffectivePolicyValue | null
}
export type SystemPolicyResponse = {
	policy: SystemPolicyState
}
export type UserPolicyState = Omit<OpenApiUserPolicyState, 'value'> & {
	value: EffectivePolicyValue | null
}
export type UserPolicyResponse = {
	policy: UserPolicyState
}
export type UserPolicyListResponse = {
	policies: UserPolicyState[]
}
export type GroupPolicyWritePayload = ApiRequestJsonBody<ApiOperations['policy-set-group']>
export type GroupPolicyWriteResponse = ApiOcsResponseData<ApiOperations['policy-set-group'], 200>
export type SystemPolicyWritePayload = ApiRequestJsonBody<AdminOperations['policy-set-system']>
export type SystemPolicyWriteResponse = ApiOcsResponseData<AdminOperations['policy-set-system'], 200>
export type SystemPolicyWriteErrorResponse = ApiOcsResponseData<AdminOperations['policy-set-system'], 400>
export type SystemCompoundPolicyWritePayload = ApiRequestJsonBody<AdminOperations['policy-set-system-compound']>
export type SystemCompoundPolicyWriteResponse = ApiOcsResponseData<AdminOperations['policy-set-system-compound'], 200>
export type GroupCompoundPolicyWritePayload = ApiRequestJsonBody<ApiOperations['policy-set-group-compound']>
export type GroupCompoundPolicyWriteResponse = ApiOcsResponseData<ApiOperations['policy-set-group-compound'], 200>
export type UserPreferenceCompoundPolicyWritePayload = ApiRequestJsonBody<ApiOperations['policy-set-user-preference-compound']>
export type UserPreferenceCompoundPolicyWriteResponse = ApiOcsResponseData<ApiOperations['policy-set-user-preference-compound'], 200>
export type UserCompoundPolicyWritePayload = ApiRequestJsonBody<ApiOperations['policy-set-user-policy-for-user-compound']>
export type UserCompoundPolicyWriteResponse = ApiOcsResponseData<ApiOperations['policy-set-user-policy-for-user-compound'], 200>
export type CompoundPolicyWriteValues = NonNullable<SystemCompoundPolicyWritePayload['values']>
export type NewFilePayload = ApiComponents['schemas']['NewFile']
type OpenApiIdentifyMethodRecord = ApiComponents['schemas']['IdentifyMethod']
export type IdentifyMethodRequirement = 'required' | 'optional'
export type IdentifyMethodRecord = Omit<OpenApiIdentifyMethodRecord, 'mandatory'> & {
	mandatory?: number
	requirement?: IdentifyMethodRequirement
}
export type IdentifyAccountRecord = ApiComponents['schemas']['IdentifyAccount']
export type VisibleElementRecord = ApiComponents['schemas']['VisibleElement']
export type FileSettings = ApiComponents['schemas']['FolderSettings']
export type IdentifyMethodSetting = AdminComponents['schemas']['IdentifyMethodAdminSetting']
export type IdentifyMethodsEffectivePolicyValue = {
	factors: IdentifyMethodSetting[]
	can_create_account?: boolean
}
export type ProgressPayload = ApiComponents['schemas']['ProgressPayload']
/**
 * One certificate of a signer's trust chain, as reported by the validation
 * endpoint. Only the fields rendered by the certificate chain view are
 * described; the backend may send more.
 */
export type CertificateChainEntry = {
	subject?: { CN?: string }
	issuer?: { CN?: string }
	name?: string
	displayName?: string
	serialNumber?: string | number
	serialNumberHex?: string
	validFrom_time_t?: number
	validTo_time_t?: number
}
export type FileDetailRecord = ApiComponents['schemas']['DetailedFile']
export type ValidationFileRecord = ApiComponents['schemas']['ValidatedFile']
export type FileSummaryRecord = ApiComponents['schemas']['FileSummary']
export type FileListItemRecord = ApiComponents['schemas']['FileListItem']
type OpenApiSignerDetailRecord = ApiComponents['schemas']['SignerDetail']
export type SignerDetailRecord = Omit<OpenApiSignerDetailRecord, 'identifyMethods'> & {
	identifyMethods?: IdentifyMethodRecord[]
}
type OpenApiSignerSummaryRecord = ApiComponents['schemas']['SignerSummary']
export type SignerSummaryRecord = Omit<OpenApiSignerSummaryRecord, 'identifyMethods'> & {
	identifyMethods?: IdentifyMethodRecord[]
}
export type ValidatedChildFileRecord = ApiComponents['schemas']['ValidatedChildFile']
export type LoadedValidationDocument = ValidationFileRecord
export type LoadedValidationFileDocument = LoadedValidationDocument & {
	nodeType: 'file'
}
export type LoadedValidationEnvelopeDocument = LoadedValidationDocument & {
	nodeType: 'envelope'
}
export type SignatureMethodsRecord = ApiComponents['schemas']['SignatureMethods']
export type UserElementRecord = ApiComponents['schemas']['UserElement']
export type SessionElementRecord = ApiComponents['schemas']['SessionElement']
export type SignActionResponseRecord = ApiComponents['schemas']['SignActionResponse']
export type SigningJobRecord = ApiComponents['schemas']['SigningJob']
export type FileUuidReferenceRecord = ApiComponents['schemas']['FileUuidReference']
type OpenApiRequestSignerRecord = ApiComponents['schemas']['NewSigner']
export type RequestSignerRecord = Omit<OpenApiRequestSignerRecord, 'identifyMethods'> & {
	identifyMethods?: IdentifyMethodRecord[]
}
export type ValidationMetadataRecord = ApiComponents['schemas']['ValidateMetadata']
export type RequestedByRecord = ApiComponents['schemas']['RequestedBy']
export type SettingsRecord = ApiComponents['schemas']['Settings']
export type FileListResponseData = ApiOcsResponseData<ApiOperations['file-list'], 200>
export type FileListEntry = FileListResponseData['data'][number]
export type FileValidationResponse = ApiOcsResponseData<ApiOperations['file-validate-uuid'], 200>
export type FileValidationSigner = NonNullable<FileValidationResponse['signers']>[number]
export type RequestSignatureCreatePayload = ApiRequestJsonBody<ApiOperations['request_signature-request-signature']>
export type RequestSignatureUpdatePayload = ApiRequestJsonBody<ApiOperations['request_signature-update-signature-request']>
export type RequestSignaturePayload = RequestSignatureCreatePayload | RequestSignatureUpdatePayload
export type RequestSignatureResponse = ApiOcsResponseData<ApiOperations['request_signature-update-signature-request'], 200>
type OpenApiRequestSignatureSignerPayload = NonNullable<RequestSignatureUpdatePayload['signers']>[number]
export type RequestSignatureSignerPayload = Omit<OpenApiRequestSignatureSignerPayload, 'identifyMethods'> & {
	identifyMethods?: IdentifyMethodRecord[]
}
export type RequestSignatureSignerResponse = NonNullable<RequestSignatureResponse['signers']>[number]
export type RequestSignatureVisibleElementPayload = NonNullable<RequestSignatureUpdatePayload['visibleElements']>[number]
export type FileStatus = FileListEntry['status']
export type FileStatusText = FileListEntry['statusText']
export type SelectedFileView = Pick<FileListEntry, 'id' | 'nodeId' | 'name' | 'status' | 'statusText'>
export type SignatureEngineId = 'JSignPdf' | 'PhpNative'
export type CertificateEngineId = 'openssl' | 'cfssl' | 'none'

export type AdminInitialState = {
	signature_engine: SignatureEngineId
	ldap_extension_available: boolean
}

export type RuntimeFileSettingsRecord = FileSettings & Partial<SettingsRecord>

export type EditableFileSettingsDraft = Partial<RuntimeFileSettingsRecord> & {
	path?: string
	allowEdit?: boolean
	requireAuth?: boolean
	newSetting?: string
}

export type VisibleElementDraft = Partial<Omit<VisibleElementRecord, 'coordinates'>> & {
	id?: number | string
	coordinates?: Partial<VisibleElementRecord['coordinates']>
}

export type LibresignCapabilities = ApiComponents['schemas']['PublicCapabilities']
