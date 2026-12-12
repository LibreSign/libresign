/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type {
	ActionErrorResponse,
	DetailedFile,
	FileListResponseDataInner,
	FileRuntimeMetadata,
	FileSave422ResponseOcsData,
	FileSummary,
	MessageResponse,
	RequestPolicyOverridesValue,
	SessionElement,
	UserElement,
	UserElementsMessageResponseElementsInner,
} from '../../build/sdk-generation/typescript/api.js'
// Guards for the anyOf constructs generated as unions (generateAnyOfAsUnion=true
// in generate.sh). Each valid value must be accepted and each invalid value must
// be rejected: a @ts-expect-error fails compilation (TS2578) when the generated
// type widens again, and a plain assignment fails (TS2322) when it narrows.
declare const summary: FileSummary
declare const detailed: DetailedFile
declare const sessionElement: SessionElement
declare const userElement: UserElement
declare const actionError: ActionErrorResponse
declare const messageResponse: MessageResponse

// anyOf of FileSummary|DetailedFile: both branches are accepted as they are,
// including the nullable nodeId that the merged interface used to narrow.
const itemSummary: FileListResponseDataInner = summary
const itemDetailed: FileListResponseDataInner = detailed
const itemNullNode: FileListResponseDataInner = { ...summary, nodeId: null }
// @ts-expect-error an object that satisfies neither branch is rejected
const itemInvalid: FileListResponseDataInner = { id: 1 }
// @ts-expect-error a number is not a file list item
const itemNumber: FileListResponseDataInner = 42

// anyOf of ValidateMetadata|{[k]: DynamicMetadataValue}: the dynamic branch is kept.
const metadataKnown: FileRuntimeMetadata = { extension: 'pdf', p: 1 }
const metadataDynamic: FileRuntimeMetadata = { custom: {} }
// @ts-expect-error extension without p is neither branch (a string is not a DynamicMetadataValue object)
const metadataInvalid: FileRuntimeMetadata = { extension: 'pdf' }
// @ts-expect-error a number is not metadata
const metadataNumber: FileRuntimeMetadata = 42

// anyOf of EffectivePolicyValue|array of EffectivePolicyValue.
const overrideScalar: RequestPolicyOverridesValue = true
const overrideObject: RequestPolicyOverridesValue = { nested: {} }
const overrideList: RequestPolicyOverridesValue = [1, 'a', null, { mode: 'disabled' }]
// @ts-expect-error a list of lists is not a flat list of policy values
const overrideNested: RequestPolicyOverridesValue = [[1]]
// @ts-expect-error a triple-nested list is invalid by contract
const overrideTriple: RequestPolicyOverridesValue = [[[1]]]
// @ts-expect-error undefined is not a policy value
const overrideUndefined: RequestPolicyOverridesValue = undefined

// anyOf of ActionErrorResponse|MessageResponse (the 422 bodies).
const errorAction: FileSave422ResponseOcsData = actionError
const errorMessage: FileSave422ResponseOcsData = messageResponse
// @ts-expect-error neither the action/errors body nor the message body
const errorInvalid: FileSave422ResponseOcsData = {}
// @ts-expect-error action without errors is not an ActionErrorResponse
const errorPartial: FileSave422ResponseOcsData = { action: 1 }

// anyOf of UserElement|SessionElement.
const elementUser: UserElementsMessageResponseElementsInner = userElement
const elementSession: UserElementsMessageResponseElementsInner = sessionElement
// @ts-expect-error a bare id is not an element
const elementInvalid: UserElementsMessageResponseElementsInner = { id: 1 }

void [
	itemSummary, itemDetailed, itemNullNode, itemInvalid, itemNumber,
	metadataKnown, metadataDynamic, metadataInvalid, metadataNumber,
	overrideScalar, overrideObject, overrideList, overrideNested, overrideTriple, overrideUndefined,
	errorAction, errorMessage, errorInvalid, errorPartial,
	elementUser, elementSession, elementInvalid,
]
