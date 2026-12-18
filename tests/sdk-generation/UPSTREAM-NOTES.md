<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Extractor and generator follow-ups

Items found while re-running the #9089 evaluation against `main` at
`40ee2280737e54ebf798bbc1f77bf4272cbe9320` (`openapi-full.json` SHA-256
`64c52fa2…c405`; the LibreSign-side fixes below change it). The items here cannot
be fixed in LibreSign without a local workaround, which the epic (#9087) forbids. Nothing here has been filed upstream yet; the
"Upstream status" lines say only what was checked. Reproduce evidence with
`tests/sdk-generation/README.md` and the checks named per item.

Toolchain: `nextcloud/openapi-extractor` 1.9.1 (pinned in
`vendor-bin/openapi-extractor/composer.lock`), OpenAPI Generator 7.29.0-SNAPSHOT
from the LibreSign fork (`ghcr.io/libresign/openapi-generator-cli`, upstream plus
#25744) `typescript-axios`, `useSingleRequestParameter=true`,
`generateAnyOfAsUnion=true`.

## nextcloud/openapi-extractor

### E1. Multipart request bodies for uploads (blocks the SDK)

Six operations read `IRequest::getUploadedFile()` and have no multipart body
in the contract. Five have no `requestBody` at all: `account-upload-pfx`
(`file`), `file-validate-binary` (`file`), `file-add-file-to-envelope`
(`files[]`, optional `expectedFilesCount`), `admin-signature-background-save`
(`image`) and `admin-save-certificate-policy` (`pdf`). `file-save` has only an
`application/json` body; its multipart `file`, `files[]` and legacy `file[]`
are missing.

Needed from the extractor: a `multipart/form-data` body with binary parts,
repeated array parts, optional/required semantics, and coexistence with a JSON
alternative on `file-save`.

Upstream status: `nextcloud/openapi-extractor#343` (issue) and `#401` (PR) are
open; #401 is awaiting review. LibreSign keeps direct `getUploadedFile()`
calls in `FileController::save()` to stay compatible with that detection.
After it lands: regenerate, then verify that the generated client serializes
single and repeated files (not yet testable, see G5).

### E2. Unions of objects and arrays are emitted as `anyOf`

As #9494 showed, the extractor emitted `oneOf` for the policy value once its
scalar branches became disjoint. Unions that include objects or arrays (the policy-override one pairs a value with
an array of values) are still emitted as `anyOf`,
and stock OpenAPI Generator mishandles them (G1; the fork's
`generateAnyOfAsUnion` generates unions). The spec now has 31 `anyOf` keywords:
the 13 below, two `UserElements*` item schemas
(`UserElement | SessionElement`) and 16 more implicit 401/403 envelopes of the
external-signing admin endpoints (same shape as the footer-template case):

- `FileListResponse.data[]` items: `FileSummary | DetailedFile`;
- `FileRuntimeMetadata`: `ValidateMetadata | array<string, DynamicMetadataValue>`;
- `RequestPolicyOverrides` values: `EffectivePolicyValue | list<EffectivePolicyValue>`;
- 9 `422` bodies: `MessageResponse | ActionErrorResponse` (notify-signers,
  notify-signer, request-signature, update-signature-request, `removeSigner`,
  `file-save`, `file-add-file-to-envelope`, `deleteFile` and
  `deleteSignatureRequest`). The union is real. The notify endpoints have no
  `RequireManager`: `NotifyService` calls `canRequestSign()` inside the action,
  `NotifyController::sendNotification()` rethrows, and `afterException`
  serializes both bodies (a JSON message becomes `{action, errors}`, a plain one
  `{message}`). The other seven get `{action, errors}` from `#[RequireManager]`
  (`canRequestSign()` runs before the method; `afterException` serializes the
  `LibresignException`) and `{message}` from a `DataResponse` built in their own
  `catch` blocks;
- 1 error body (the footer-template 403): an envelope `anyOf` whose second
  branch has an untyped `data: {}`. Cause confirmed: for every non-public OCS
  method the extractor adds an implicit 401 with an untyped `data`, and a 403 for
  admin methods (`ControllerMethod.php`, about lines 414-440 in 1.9.1). The
  `anyOf` appears exactly when the controller also declares that same status in
  its `@return` for a method that is not `#[PublicPage]` (401) or not
  `#[NoAdminRequired]` (403). Six more cases existed (the 401 of
  `AccountController::signatureGenerate`, the two certificate generators,
  `FileController::deleteFile`, `RequestSignatureController::removeSigner` and
  `deleteSignatureRequest`), but there the LibreSign annotation was wrong: those
  methods used 401 for failures that are not authentication failures. They now
  answer 422 or 500, the explicit 401 is gone and so are those six `anyOf`.
  `saveFooterTemplate` really answers 403 (`NoAdminRequired` is absent on
  purpose: it writes the global template), so its two bodies coexist. Public
  methods that declare a 401 (for example `IdDocsController::delete`) generate a
  single typed response, and the other 401/403 responses have an untyped
  `data: {}`, mostly the implicit ones (a few are explicit `list<empty>`
  declarations, for example `FileController.php:138`). The request to the
  extractor is to give the implicit 401/403 a typed body (or to let the
  controller refine it), not to let an explicit declaration replace the implicit
  one: the implicit response models what the framework sends (not verified here,
  Nextcloud's security middleware was not read), so both bodies are plausible and
  `anyOf` is correct. The generator then produces a union with an untyped
  branch (`data: unknown` with `any=unknown`), a faithful reading of `X | {}`.

For the object unions, `anyOf` is semantically correct: without
`additionalProperties: false` an object carrying every key of two alternatives
matches both (a detailed file can match both `FileSummary` and `DetailedFile`),
so `oneOf` would be wrong. The defect is the generator's merge (G1), not the
extractor's choice. Evidence: `npm run test:anyof` (`anyof-unions.ts`) and
`npm run test:normalized`, which renames the 31 keywords in a disposable copy
and passes.

### E3. `mixed` maps to `{ type: object }`

`EffectivePolicyValue`'s object branch and `UserConfigValue` are emitted with
`additionalProperties: { type: object }`, `UserConfigValue`'s `list<mixed>`
becomes `Array<object>`, and `DynamicMetadataValue` (PHP `mixed`) is
`{ type: object }`. Generated types therefore reject scalar-valued entries that
the PHP type allows. This was already noted in #9494 as an open limitation.

### E4. `nullable` on a composed schema

`EffectivePolicyValue` is `nullable: true` plus `oneOf`, with no explicit
`null` alternative. The generator applies `| null` at properties that
reference it (`EffectivePolicyState.effectiveValue`) but not at array items
(`allowedValues: Array<EffectivePolicyValue>` and the `values` maps), and OpenAPI 3.0.3 defines
`nullable` only next to `type`. Decide whether the extractor should emit a
construct generators handle consistently. Not tested with another generator.

### E5. Binary responses are typed `*/*`

Thumbnails, signature element preview, the CRL and the admin background image
were all generated with the media type `*/*` and `format: binary`, while the PDF
operations use `application/pdf`. The CRL and the background have a fixed type
in the code and now declare it in LibreSign. Thumbnails and the element preview
depend on the previewed file; their `FileDisplayResponse` only states
`Content-Type: string`, so `*/*` remains. The extractor already accepts literal
`Content-Type` values (`ResponseType.php`, 1.9.1), so nothing is missing there:
the media type set of a previewed file is not closed, which is why LibreSign
keeps `string`.

### E6. Every OCS operation repeats the header parameter

`OCS-APIRequest` is a required header parameter with `default: true` on the
87 OCS operations (the 3 non-OCS ones have none). Generated clients make it
a required field of every request object (positional in the lower-level
functions). Consider whether the extractor can mark OCS operations through a
reusable component or security-like default so SDK generators can inject it
once.

## OpenAPI Generator (`typescript-axios`, LibreSign fork of 7.29.0-SNAPSHOT)

### G1. `anyOf` of objects becomes one merged interface

Stock 7.27.0 merged the alternatives of an `anyOf` into one interface that kept
required fields from one of them (`FileListResponseDataInner` required `files`,
`size` and `visibleElements`; `FileRuntimeMetadata` lost its dynamic branch;
`RequestPolicyOverridesValue` was an empty interface; the 422 bodies required
`action` and `errors`). Upstream: `OpenAPITools/openapi-generator#8894` (open)
describes the merge; `#25744` (merged on 2026-12-18, not yet released) adds the
`generateAnyOfAsUnion` option for `typescript-axios`. `generate.sh` uses the
fork image that carries #25744 with the option on, so the generated models are
unions and `anyof-unions.ts` guards them. Until a release includes #25744
(expected 7.29.0) the pinned image is a fork, not an upstream release; move the
pin to that release once it is out. Without the option, or
with another generator, the merge is back. A union of two arrays
(`list<A>|list<B>` as `anyOf`) was an empty interface in 7.27.0 and was not
re-tested with the fork.

### G2. Error responses are not part of method return types

Models for 4xx/5xx bodies exist, but method return types only describe the
success response. The SDK layer must expose typed access to
`error.response.data` itself (for example through a wrapper or documented type
guards). Do not assume this is unwrapped or typed automatically. The success
types can also carry misleading names: `notifySigners` returns
`AxiosPromise<AccountSignatureGenerate422Response>`, a model named after the 422
body of another operation, deduplicated against the 200 `MessageResponse` shape. If this matters for
the public SDK surface, it needs naming control (for example
`inlineSchemaNameMapping`), which was not tested.

### G3. The schema named `File` is renamed but its references become `any`

`File` is renamed to `ModelFile` because it matches a global TypeScript type
(generator warning, repeated per usage), but the references to it are not
updated: `IdDocsListResponse.data` and `IdDocsApprovalListResponse.data` are
generated as `Array<any>`, the only unbounded `any` in the model section. On a
disposable copy of the spec with the schema renamed to `IdDocFile` both become
`Array<IdDocFile>` and no `Array<any>` remains, so the defect is the
generator's handling of reserved model names. LibreSign renamed its schema to
`IdDocFile` (decided by the maintainer, because the name was also too generic),
which removes the `any` from its contract; `anyof-defect.ts` guards it. The
generator defect itself is not fixed.

Binary responses are typed as the DOM `File`, while transport with
`responseType: arraybuffer` yields bytes, so callers must reconcile types. To
evaluate in the generator configuration: `typeMappings` (for example
`file=Blob` or `ArrayBuffer`) and `modelNameMappings`. Neither was tested.

### G4. Ergonomics

- Header parameter name is `oCSAPIRequest`; `parameterNameMappings` may allow a
  readable name (untested).
- Generated Markdown examples use positional arguments although
  `useSingleRequestParameter=true` is set; real signatures take one object.
- The OCS envelope is not unwrapped: callers read `response.data.ocs.data`.
- `BASE_PATH` defaults to `http://localhost` and LibreSign's paths mix
  `/ocs/v2.php/...` and `/index.php/...`; subdirectory installs work only
  because callers pass the full base URL (tested), not through `servers`.

### G5. Multipart serialization is unverified

Because the contract has no multipart bodies (E1), serialization of single and
repeated file parts by `typescript-axios` (FormData in browsers and Node,
`files[]` naming, `expectedFilesCount`) could not be tested. Add these checks
to the harness once E1 is available and record any generator limitation
separately.

## Left in LibreSign

Rule for this work: packages (`vendor/`, `vendor-bin/`, the generator) are not
patched locally and no local extractor workaround is added; defects above are
reported upstream. Anything whose cause is in LibreSign's own code is adjusted
in LibreSign. Candidates, each needing its cause confirmed first:

- the six 401 error bodies of E2 (done, breaking change): they came from LibreSign
  methods that answered 401 for failures that are not authentication failures.
  `AccountController::signatureGenerate`, the `AdminController` certificate
  generators, `FileController::deleteFile`,
  `RequestSignatureController::deleteSignatureRequest` and `removeSigner` now
  answer 422 for a `LibresignException` (and an `InvalidArgumentException` in the
  PFX and certificate generators) and 500 for any other failure they already
  caught, with the same `{message}` body. The framework's own 401 is the only one
  left in those operations. Behat scenarios, the API test and the frontend type
  of `removeSigner` were updated;
- the footer-template 403 (E2): the explicit 403 describes what the code returns,
  so the untyped implicit body is the extractor's and needs no LibreSign change;
- annotations that did not match the data (done): `removeSigner`, `file-save`
  and `file-add-file-to-envelope` now document `MessageResponse |
  ActionErrorResponse` for 422 (their `catch` answers `{message}`, the
  middleware answers `{action, errors}`); `identify-account/search` documents the
  middleware 422 (`ActionErrorResponse`), it has no `try` block; and `nodeId` is
  nullable in `DetailedFile`, `ValidatedFile` and `ValidatedChildFile` like the
  database column. Guarded by
  `tests/php/openapi/tests/OpenApiErrorBodyContractTest.php`. The 422 documentation of
  `request-signature`, `deleteFile` and `deleteSignatureRequest` was checked and
  is correct: `#[RequireManager]` rejects a user without permission with an
  `{action, errors}` 422 before the method runs. `SignFileController::signByFileId`
  is public and documents `SignActionErrorResponse`, which accommodates that
  payload; unchanged;
- `DetailedFile.policySnapshotFrozen` is declared required, but
  `formatSingleFileData` omits it without a user (`FileListService.php:273-275`)
  while `formatFileWithChildren` always sets it (`:881`); not changed because it
  was not established which builder feeds each typed OCS response;
- `src/services/validationDocument.ts` (`isValidatedChildFileRecord` and
  `isValidationDocumentRecord`) treats a validation payload with a null
  `nodeId` as invalid, although the backend can send it once the original file
  was deleted (`FileService.php`, `EnvelopeAssembler.php`). Not changed here: it
  is a frontend behavior decision, not an annotation;
- the three `anyOf` schemas in `lib/ResponseDefinitions.php` (E2/G1):
  investigated, no change recommended. `FileSummary|DetailedFile` is a
  per-item approximation, because `FileListService.php:99-103` makes the
  `details` flag switch the whole list; the more faithful
  `list<FileSummary>|list<DetailedFile>` is still an `anyOf`, and on a
  disposable copy of the spec `typescript-axios` turned it into an empty
  interface (`FileListResponseData`), which is worse. `FileRuntimeMetadata`
  (`ValidateMetadata|array<string, mixed>`) and `RequestPolicyOverrides`
  (`value|list<value>`) are deliberate unions that the runtime treats as
  `array<string, mixed>`; no evidence was found that they are wrong. So the
  defects are the generator's (G1) and the extractor's `mixed` mapping (E3);
- the schema `File` name (G3): done. `LibresignFile` became `LibresignIdDocFile`
  (`lib/ResponseDefinitions.php`, imports in `FileController`,
  `IdDocsController` and `AccountController`), the frontend alias in
  `src/views/Documents/IdDocsValidation.vue` and its spec follow, the three
  contracts and the TypeScript types were regenerated, and
  `tests/php/openapi/tests/OpenApiIdDocSchemaTest.php` guards the name;
- the `*/*` media types (E5): done where the type is fixed in the code. The CRL
  now declares `application/pkix-crl` (`CrlController.php`) and the admin
  background `image/png` (`AdminController.php`), with
  `tests/php/openapi/tests/OpenApiBinaryMediaTypesTest.php`. Thumbnails and the
  signature element preview keep `*/*` because their media type depends on the
  previewed file (`Content-Type: string` is accurate).
- **Go/No-Go**: see the handoff in [REPORT.md](REPORT.md). It must be re-run
  after the toolchain or contract changes.
- **Not verified**: a real browser with the real XHR adapter and a real
  Nextcloud server; state-changing signature requests; runtime JSON
  validation against the contract.
