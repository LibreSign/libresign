<!--
 - SPDX-FileCopyrightText: 2020-2026 LibreCode coop and contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and follows the requirements of the [Nextcloud Appstore Metadata specification](https://nextcloudappstore.readthedocs.io/en/latest/developer.html#changelog).

Types of changes:
- *Added* for new features.
- *Changed* for changes in existing functionality.
- *Deprecated* for soon-to-be removed features.
- *Removed* for now removed features.
- *Fixed* for any bug fixes.
- *Security* in case of vulnerabilities.

<!-- changelog-linker -->
<!-- changelog-linker -->

## 15.0.15 - 2026-12-31

This release fixes an infinite loop on malformed PDFs. Updating is recommended.

### Changed
- Update translations
- Update dependencies

### Fixed
- stamp the name of each signer with JSignPdf
  [#10245](https://github.com/LibreSign/libresign/pull/10245)
- fix an infinite loop on malformed PDFs
  [#10260](https://github.com/LibreSign/libresign/pull/10260)

## 15.0.14 - 2026-12-30

### Changed
- Update translations
- Internal maintenance

### Fixed
- require the code sent by email to create an account to sign

## 15.0.13 - 2026-12-29

### Changed
- Update translations
- Internal maintenance
- Update dependencies
- Fix signing with legacy PKCS#12 certificates
  [#9796](https://github.com/LibreSign/libresign/pull/9796)

### Fixed
- reuse verified Java after config reset
  [#9380](https://github.com/LibreSign/libresign/pull/9380)
- propagate TypeScript generation failures (stable35 backport)
  [#9462](https://github.com/LibreSign/libresign/pull/9462)
- make ID document upload error type non-nullable
  [#9468](https://github.com/LibreSign/libresign/pull/9468)
- reject requests without a value
  [#9469](https://github.com/LibreSign/libresign/pull/9469)
- document optional sign request UUID headers
  [#9486](https://github.com/LibreSign/libresign/pull/9486)
- detect multipart file uploads and reject truncated batches (#9435)
  [#9489](https://github.com/LibreSign/libresign/pull/9489)
- reject ambiguous file inputs without extractor changes (#9435)
  [#9493](https://github.com/LibreSign/libresign/pull/9493)
- backport requester-mail duplicate prevention
  [#9496](https://github.com/LibreSign/libresign/pull/9496)
- reject failed verification-code recipients
  [#9506](https://github.com/LibreSign/libresign/pull/9506)
- deliver sign invitations to email-identified existing users
  [#9511](https://github.com/LibreSign/libresign/pull/9511)
- end unified search pagination and order results stably
  [#9575](https://github.com/LibreSign/libresign/pull/9575)
- scope managed workflow synchronization
  [#9577](https://github.com/LibreSign/libresign/pull/9577)
- freeze PDF DocMDP certification (#9375)
  [#9581](https://github.com/LibreSign/libresign/pull/9581)
- prevent OpenSSL system defaults in signer certificate subjects
  [#9587](https://github.com/LibreSign/libresign/pull/9587)
- avoid exposing unexpected ID document upload errors
  [#9593](https://github.com/LibreSign/libresign/pull/9593)
- stop logging AppConfig type-conflict warnings on every page load
  [#9594](https://github.com/LibreSign/libresign/pull/9594)
- accept chains that repeat a certificate name
  [#9646](https://github.com/LibreSign/libresign/pull/9646)
- ignore unreferenced signature dictionaries
  [#9653](https://github.com/LibreSign/libresign/pull/9653)
- backport persisted signature method owner resolution to stable35
  [#9658](https://github.com/LibreSign/libresign/pull/9658)
- never certify a document that is already signed
  [#9672](https://github.com/LibreSign/libresign/pull/9672)
- accept DSS and document timestamp updates after certification
  [#9694](https://github.com/LibreSign/libresign/pull/9694)
- prevent stale target searches from replacing newer results
  [#9697](https://github.com/LibreSign/libresign/pull/9697)
- encode native signature stamps as WinAnsi
  [#9704](https://github.com/LibreSign/libresign/pull/9704)
- restore initial crop selection for uploaded signatures
  [#9751](https://github.com/LibreSign/libresign/pull/9751)
- patch phpseclib for ECDSA CMS id-ecPublicKey signatures
  [#9768](https://github.com/LibreSign/libresign/pull/9768)
- distinguish session and account signature element contracts
  [#9772](https://github.com/LibreSign/libresign/pull/9772)
- load envelope files with details on /f/sign (#9571)
  [#9776](https://github.com/LibreSign/libresign/pull/9776)
- restore folder service user and skip already signed children in envelopes
  [#9932](https://github.com/LibreSign/libresign/pull/9932)
- distinguish unverified signatures from integrity failures
  [#9935](https://github.com/LibreSign/libresign/pull/9935)
- count distinct documents in list pagination total
  [#9938](https://github.com/LibreSign/libresign/pull/9938)
- make document list sorting deterministic
  [#9949](https://github.com/LibreSign/libresign/pull/9949)
- fetch LDAP CRL distribution points again
  [#9950](https://github.com/LibreSign/libresign/pull/9950)
- cover the whole document with the RFC 3161 timestamp
  [#9974](https://github.com/LibreSign/libresign/pull/9974)
- do not show the owner's folders to other participants
  [#10075](https://github.com/LibreSign/libresign/pull/10075)
- preserve signing data when files move between storages
  [#10097](https://github.com/LibreSign/libresign/pull/10097)
- keep opaque images visible with ImageMagick 7
  [#10106](https://github.com/LibreSign/libresign/pull/10106)
- accept an account given by email without a display name
  [#10110](https://github.com/LibreSign/libresign/pull/10110)
- show only my actionable signing requests
  [#10113](https://github.com/LibreSign/libresign/pull/10113)
- only remind people who can sign now
  [#10122](https://github.com/LibreSign/libresign/pull/10122)
- accept only explicit periods in the cleanup command
  [#10125](https://github.com/LibreSign/libresign/pull/10125)
- keep the signing order of an envelope created with its signers
  [#10127](https://github.com/LibreSign/libresign/pull/10127)
- apply the waiting-participant rule when notifying in bulk
  [#10133](https://github.com/LibreSign/libresign/pull/10133)
- edit saved signers from the sidebar
  [#10139](https://github.com/LibreSign/libresign/pull/10139)
- find people by uid when notifying in bulk
  [#10149](https://github.com/LibreSign/libresign/pull/10149)
- restore eligible draft signers after the v12.2.0 and v13.0.0 backfill
  [#10151](https://github.com/LibreSign/libresign/pull/10151)
- keep the envelope pending until every document is signed
  [#10155](https://github.com/LibreSign/libresign/pull/10155)
- remove an envelope's documents when keeping its files
  [#10160](https://github.com/LibreSign/libresign/pull/10160)
- keep a document while its signing job may still be running
  [#10163](https://github.com/LibreSign/libresign/pull/10163)
- save where saved signature boxes were moved to
  [#10166](https://github.com/LibreSign/libresign/pull/10166)
- let every signer sign an envelope in background
  [#10169](https://github.com/LibreSign/libresign/pull/10169)
- let external signers view the document
  [#10172](https://github.com/LibreSign/libresign/pull/10172)
- refuse sending one document of a draft envelope
  [#10173](https://github.com/LibreSign/libresign/pull/10173)
- use the uploaded file name when upload receives no name
  [#10176](https://github.com/LibreSign/libresign/pull/10176)
- keep the address when the LibreSign tab opens
  [#10187](https://github.com/LibreSign/libresign/pull/10187)
- open the sign page from the signature positions dialog
  [#10192](https://github.com/LibreSign/libresign/pull/10192)
- let the order the workflow has reached sign
  [#10195](https://github.com/LibreSign/libresign/pull/10195)
- do not let a late save change a request already sent
  [#10196](https://github.com/LibreSign/libresign/pull/10196)
- enforce structural DocMDP compliance in PDF validation and signing
- limit the attempts of verification code
- apply the maximum validity of the requester
- refuse to sign documents of a deleted envelope
- escape the signer name in the PDF signature
- only accept interface settings as user config
- select the document only by the identifier of the route
- show signer metadata only to who may see it
- only change visible elements of the own request
- apply the local access rules of the server to CRL downloads

## 15.0.12 - 2026-11-04

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- complete the workflow when the last pending signer rejects
  [#9331](https://github.com/LibreSign/libresign/pull/9331)
- preserve frozen signing footer and validation URL
  [#9337](https://github.com/LibreSign/libresign/pull/9337)
- preserve envelope child signing-field deletion
  [#9347](https://github.com/LibreSign/libresign/pull/9347)

## 15.0.11 - 2026-10-29

### Added
- forward structured gateway delivery options
  [#9287](https://github.com/LibreSign/libresign/pull/9287)

### Changed
- Update translations
- keep public validation assets consistent
  [#9276](https://github.com/LibreSign/libresign/pull/9276)
- Internal maintenance

### Fixed
- isolate guest signing-session elements (#9248)
  [#9268](https://github.com/LibreSign/libresign/pull/9268)
- keep asking for the email code after a page reload
  [#9272](https://github.com/LibreSign/libresign/pull/9272)
- distinguish signing date from certificate expiry
  [#9284](https://github.com/LibreSign/libresign/pull/9284)
- reconcile AppConfig types after recorded repair
  [#9285](https://github.com/LibreSign/libresign/pull/9285)

## 15.0.10 - 2026-10-26

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- avoid phantom system rules from child-only overrides
  [#9237](https://github.com/LibreSign/libresign/pull/9237)
- keep an explicitly saved default as an enforceable system rule
  [#9239](https://github.com/LibreSign/libresign/pull/9239)
- make signing workers safer and easier to recover
  [#9240](https://github.com/LibreSign/libresign/pull/9240)
- preserve completed signer records (#9086)
  [#9252](https://github.com/LibreSign/libresign/pull/9252)

## 15.0.9 - 2026-10-24

### Changed
- Update translations
- Update dependencies
- Fix npm audit
  [#9079](https://github.com/LibreSign/libresign/pull/9079)
- Internal maintenance

### Fixed
- apply signer removal to every document in an envelope
  [#9114](https://github.com/LibreSign/libresign/pull/9114)
- install Java when using the native signature engine
  [#9131](https://github.com/LibreSign/libresign/pull/9131)
- open signed PDF by UUID instead of owner node ID
  [#9134](https://github.com/LibreSign/libresign/pull/9134)
- base the validation summary on applied signatures only
  [#9140](https://github.com/LibreSign/libresign/pull/9140)
- allow clearing a signer custom message Fixed #9124
  [#9152](https://github.com/LibreSign/libresign/pull/9152)
- preserve hexadecimal certificate serial numbers
  [#9157](https://github.com/LibreSign/libresign/pull/9157)
- repair LibreSign appconfig type conflicts
  [#9171](https://github.com/LibreSign/libresign/pull/9171)
- restore and validate temporary visible signature PNGs
  [#9193](https://github.com/LibreSign/libresign/pull/9193)
- prevent duplicate files after failed updates
  [#9196](https://github.com/LibreSign/libresign/pull/9196)

## 15.0.8 - 2026-10-07

### Changed
- Update translations
- Internal maintenance

### Fixed
- clarify request expiration and certificate validity fields
  [#9035](https://github.com/LibreSign/libresign/pull/9035)

## 15.0.7 - 2026-10-05

### Changed
- Update translations
- Internal maintenance
- Update dependencies
- Fix npm audit
  [#9002](https://github.com/LibreSign/libresign/pull/9002)

### Fixed
- keep signature rejection frozen after signing starts
  [#8993](https://github.com/LibreSign/libresign/pull/8993)
- fail closed when request policy state is missing
  [#9011](https://github.com/LibreSign/libresign/pull/9011)
- isolate PFX and certificate validation state
  [#9018](https://github.com/LibreSign/libresign/pull/9018)

## 15.0.6 - 2026-10-01

### Changed
- Update translations
- Internal maintenance

### Fixed
- isolate RequestSignatureTab debounced callbacks
  [#8911](https://github.com/LibreSign/libresign/pull/8911)
- use identify method friendly name getter in defaults
  [#8921](https://github.com/LibreSign/libresign/pull/8921)

## 15.0.5 - 2026-09-29

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- repair legacy metadata and stale distribution points
  [#8675](https://github.com/LibreSign/libresign/pull/8675)
- prevent account lookups from reusing another UUID
  [#8723](https://github.com/LibreSign/libresign/pull/8723)
- avoid argumentless signing jobs
  [#8745](https://github.com/LibreSign/libresign/pull/8745)
- skip JSignPdf when native engine is selected
  [#8748](https://github.com/LibreSign/libresign/pull/8748)
- validate downloaded visible element bytes (stable35)
  [#8820](https://github.com/LibreSign/libresign/pull/8820)
- include setup integrity metadata in release packages
  [#8829](https://github.com/LibreSign/libresign/pull/8829)

## 15.0.4 - 2026-09-22

### Changed
- Update translations
- Internal maintenance

### Fixed
- stop nested develop/pdf fetches causing cURL 52 flakes
  [#8487](https://github.com/LibreSign/libresign/pull/8487)
- align file id authorization contract
  [#8515](https://github.com/LibreSign/libresign/pull/8515)
- prefer pull requests in nightly release notes
  [#8567](https://github.com/LibreSign/libresign/pull/8567)

## 15.0.3 - 2026-09-20

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Changed
- update translations

### Fixed
- use the installed JSignPdf release version as the single source of truth [#8470](https://github.com/LibreSign/libresign/pull/8470)

## 15.0.2 - 2026-09-19

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Fixed
- fix identification documents migration for typed app config values [#8457](https://github.com/LibreSign/libresign/pull/8457)

## 15.0.1 - 2026-09-19

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Fixed
- fix binary integrity validation for CA-signed setup certificates [#8449](https://github.com/LibreSign/libresign/pull/8449)

## 15.0.0 - 2026-09-19

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Added
- add signer geolocation support [#8221](https://github.com/LibreSign/libresign/pull/8221) [#8359](https://github.com/LibreSign/libresign/pull/8359)
- add `mail_sender_strategy` policy to send notifications as the requester [#8206](https://github.com/LibreSign/libresign/pull/8206)
- add backend support for signature rejection [#8319](https://github.com/LibreSign/libresign/pull/8319)
- allow administrators to choose the TSA timestamp-query hash algorithm [#8283](https://github.com/LibreSign/libresign/pull/8283)
- update JSignPdf to 3.1.0 with jsignpdf-php 3.0.0 [#8260](https://github.com/LibreSign/libresign/pull/8260)

### Changed
- update translations
- bump dependencies

### Fixed
- improve external PDF signature validation [#8227](https://github.com/LibreSign/libresign/pull/8227) [#8252](https://github.com/LibreSign/libresign/pull/8252)
- improve TSA failure diagnostics [#8279](https://github.com/LibreSign/libresign/pull/8279)
- detect when signer search has more results [#8290](https://github.com/LibreSign/libresign/pull/8290)
- enforce envelope ownership when adding files [#8318](https://github.com/LibreSign/libresign/pull/8318)
- populate signer visible elements in validation responses [#8352](https://github.com/LibreSign/libresign/pull/8352)
- store identification documents of external signers under the file owner [#8372](https://github.com/LibreSign/libresign/pull/8372)
- stop overriding the pdf-elements worker [#8387](https://github.com/LibreSign/libresign/pull/8387)
- use the approver's own identity when signing an identification document [#8392](https://github.com/LibreSign/libresign/pull/8392)
- accept string node IDs from the Files sidebar when requesting a signature [#8395](https://github.com/LibreSign/libresign/pull/8395)
- stop deleting LibreSign appdata on every update [#8428](https://github.com/LibreSign/libresign/pull/8428)
- fix external page layout [#8437](https://github.com/LibreSign/libresign/pull/8437)
