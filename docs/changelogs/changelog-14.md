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

## 14.2.12 - 2026-12-31

This release fixes an infinite loop on malformed PDFs. Updating is recommended.

### Changed
- Update translations
- Update dependencies

### Fixed
- stamp the name of each signer with JSignPdf
  [#10247](https://github.com/LibreSign/libresign/pull/10247)
- fix an infinite loop on malformed PDFs
  [#10261](https://github.com/LibreSign/libresign/pull/10261)

## 14.2.11 - 2026-12-30

### Changed
- Update translations
- Internal maintenance

### Fixed
- require the code sent by email to create an account to sign

## 14.2.10 - 2026-12-29

### Changed
- Update translations
- Internal maintenance
- Update dependencies
- Fix signing with legacy PKCS#12 certificates
  [#9797](https://github.com/LibreSign/libresign/pull/9797)

### Fixed
- reuse verified Java after config reset
  [#9381](https://github.com/LibreSign/libresign/pull/9381)
- propagate TypeScript generation failures (stable34 backport)
  [#9463](https://github.com/LibreSign/libresign/pull/9463)
- make ID document upload error type non-nullable
  [#9467](https://github.com/LibreSign/libresign/pull/9467)
- document optional sign request UUID headers
  [#9485](https://github.com/LibreSign/libresign/pull/9485)
- detect multipart file uploads and reject truncated batches (#9435)
  [#9488](https://github.com/LibreSign/libresign/pull/9488)
- reject ambiguous file inputs without extractor changes (#9435)
  [#9492](https://github.com/LibreSign/libresign/pull/9492)
- reject failed verification-code recipients
  [#9507](https://github.com/LibreSign/libresign/pull/9507)
- deliver sign invitations to email-identified existing users
  [#9510](https://github.com/LibreSign/libresign/pull/9510)
- end unified search pagination and order results stably
  [#9574](https://github.com/LibreSign/libresign/pull/9574)
- scope managed workflow synchronization
  [#9578](https://github.com/LibreSign/libresign/pull/9578)
- preserve frozen PDF DocMDP certification (#9375)
  [#9583](https://github.com/LibreSign/libresign/pull/9583)
- prevent OpenSSL system defaults in signer certificate subjects
  [#9586](https://github.com/LibreSign/libresign/pull/9586)
- avoid exposing unexpected ID document upload errors
  [#9592](https://github.com/LibreSign/libresign/pull/9592)
- accept chains that repeat a certificate name
  [#9645](https://github.com/LibreSign/libresign/pull/9645)
- ignore unreferenced signature dictionaries
  [#9654](https://github.com/LibreSign/libresign/pull/9654)
- never certify a document that is already signed
  [#9671](https://github.com/LibreSign/libresign/pull/9671)
- accept DSS and document timestamp updates after certification
  [#9693](https://github.com/LibreSign/libresign/pull/9693)
- encode native signature stamps as WinAnsi
  [#9706](https://github.com/LibreSign/libresign/pull/9706)
- restore initial crop selection for uploaded signatures
  [#9750](https://github.com/LibreSign/libresign/pull/9750)
- patch phpseclib for ECDSA CMS id-ecPublicKey signatures
  [#9767](https://github.com/LibreSign/libresign/pull/9767)
- distinguish session and account signature element contracts
  [#9771](https://github.com/LibreSign/libresign/pull/9771)
- load envelope files with details on /f/sign (#9571)
  [#9775](https://github.com/LibreSign/libresign/pull/9775)
- restore folder service user and skip already signed children in envelopes
  [#9931](https://github.com/LibreSign/libresign/pull/9931)
- distinguish unverified signatures from integrity failures
  [#9934](https://github.com/LibreSign/libresign/pull/9934)
- count distinct documents in list pagination total
  [#9937](https://github.com/LibreSign/libresign/pull/9937)
- fetch LDAP CRL distribution points again
  [#9946](https://github.com/LibreSign/libresign/pull/9946)
- make document list sorting deterministic
  [#9948](https://github.com/LibreSign/libresign/pull/9948)
- cover the whole document with the RFC 3161 timestamp
  [#10062](https://github.com/LibreSign/libresign/pull/10062)
- do not show the owner's folders to other participants
  [#10074](https://github.com/LibreSign/libresign/pull/10074)
- preserve signing data when files move between storages
  [#10098](https://github.com/LibreSign/libresign/pull/10098)
- keep opaque images visible with ImageMagick 7
  [#10105](https://github.com/LibreSign/libresign/pull/10105)
- accept an account given by email without a display name
  [#10109](https://github.com/LibreSign/libresign/pull/10109)
- show only my actionable signing requests
  [#10112](https://github.com/LibreSign/libresign/pull/10112)
- only remind people who can sign now
  [#10121](https://github.com/LibreSign/libresign/pull/10121)
- accept only explicit periods in the cleanup command
  [#10124](https://github.com/LibreSign/libresign/pull/10124)
- keep the signing order of an envelope created with its signers
  [#10128](https://github.com/LibreSign/libresign/pull/10128)
- apply the waiting-participant rule when notifying in bulk
  [#10134](https://github.com/LibreSign/libresign/pull/10134)
- edit saved signers from the sidebar
  [#10138](https://github.com/LibreSign/libresign/pull/10138)
- find people by uid when notifying in bulk
  [#10148](https://github.com/LibreSign/libresign/pull/10148)
- restore eligible draft signers after the v12.2.0 and v13.0.0 backfill
  [#10152](https://github.com/LibreSign/libresign/pull/10152)
- keep the envelope pending until every document is signed
  [#10156](https://github.com/LibreSign/libresign/pull/10156)
- remove an envelope's documents when keeping its files
  [#10159](https://github.com/LibreSign/libresign/pull/10159)
- keep a document while its signing job may still be running
  [#10162](https://github.com/LibreSign/libresign/pull/10162)
- save where saved signature boxes were moved to
  [#10165](https://github.com/LibreSign/libresign/pull/10165)
- let every signer sign an envelope in background
  [#10170](https://github.com/LibreSign/libresign/pull/10170)
- refuse sending one document of a draft envelope
  [#10174](https://github.com/LibreSign/libresign/pull/10174)
- use the uploaded file name when upload receives no name
  [#10177](https://github.com/LibreSign/libresign/pull/10177)
- keep the address when the LibreSign tab opens
  [#10186](https://github.com/LibreSign/libresign/pull/10186)
- open the sign page from the signature positions dialog
  [#10191](https://github.com/LibreSign/libresign/pull/10191)
- let the order the workflow has reached sign
  [#10194](https://github.com/LibreSign/libresign/pull/10194)
- enforce structural DocMDP compliance in PDF validation and signing
- limit the attempts of verification code
- refuse to sign documents of a deleted envelope
- escape the signer name in the PDF signature
- select the document only by the identifier of the route
- show signer metadata only to who may see it
- only change visible elements of the own request
- apply the local access rules of the server to CRL downloads

## 14.2.9 - 2026-11-04

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- preserve envelope child signing-field deletion
  [#9346](https://github.com/LibreSign/libresign/pull/9346)

## 14.2.8 - 2026-10-29

### Changed
- Update translations
- keep public validation assets consistent
  [#9275](https://github.com/LibreSign/libresign/pull/9275)
- Internal maintenance

### Fixed
- isolate guest signing-session elements (#9248)
  [#9269](https://github.com/LibreSign/libresign/pull/9269)
- distinguish signing date from certificate expiry
  [#9283](https://github.com/LibreSign/libresign/pull/9283)

## 14.2.7 - 2026-10-26

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- preserve completed signer records (#9086)
  [#9251](https://github.com/LibreSign/libresign/pull/9251)

## 14.2.6 - 2026-10-24

### Changed
- Update translations
- Update dependencies
- Fix npm audit
  [#9083](https://github.com/LibreSign/libresign/pull/9083)
- Internal maintenance

### Fixed
- apply signer removal to every document in an envelope
  [#9115](https://github.com/LibreSign/libresign/pull/9115)
- install Java when using the native signature engine
  [#9132](https://github.com/LibreSign/libresign/pull/9132)
- open signed PDF by UUID instead of owner node ID
  [#9135](https://github.com/LibreSign/libresign/pull/9135)
- base the validation summary on applied signatures only
  [#9139](https://github.com/LibreSign/libresign/pull/9139)
- allow clearing a signer custom message Fixed #9124
  [#9153](https://github.com/LibreSign/libresign/pull/9153)
- preserve hexadecimal certificate serial numbers
  [#9156](https://github.com/LibreSign/libresign/pull/9156)
- restore and validate temporary visible signature PNGs
  [#9192](https://github.com/LibreSign/libresign/pull/9192)
- prevent duplicate files after failed updates
  [#9197](https://github.com/LibreSign/libresign/pull/9197)

## 14.2.5 - 2026-10-05

### Changed
- Update translations
- Internal maintenance
- Update dependencies
- Fix npm audit
  [#9004](https://github.com/LibreSign/libresign/pull/9004)

### Fixed
- isolate RequestSignatureTab debounced callbacks
  [#8910](https://github.com/LibreSign/libresign/pull/8910)
- isolate PFX and certificate validation state
  [#9017](https://github.com/LibreSign/libresign/pull/9017)

## 14.2.4 - 2026-09-29

### Changed
- Update translations
- Internal maintenance

### Fixed
- validate downloaded visible element bytes (stable34)
  [#8821](https://github.com/LibreSign/libresign/pull/8821)
- include setup integrity metadata in release packages
  [#8828](https://github.com/LibreSign/libresign/pull/8828)

## 14.2.3 - 2026-09-28

### Changed
- Update translations
- Internal maintenance
- Update dependencies

### Fixed
- repair legacy metadata and stale distribution points
  [#8674](https://github.com/LibreSign/libresign/pull/8674)
- prevent account lookups from reusing another UUID
  [#8722](https://github.com/LibreSign/libresign/pull/8722)
- avoid argumentless signing jobs
  [#8744](https://github.com/LibreSign/libresign/pull/8744)
- skip JSignPdf when native engine is selected
  [#8747](https://github.com/LibreSign/libresign/pull/8747)

## 14.2.2 - 2026-09-22

### Changed
- Update translations
- Internal maintenance

### Fixed
- stop nested develop/pdf fetches causing cURL 52 flakes
  [#8488](https://github.com/LibreSign/libresign/pull/8488)
- align file id authorization contract
  [#8516](https://github.com/LibreSign/libresign/pull/8516)

## 14.2.1 - 2026-09-20

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Changed
- update translations

### Fixed
- use the installed JSignPdf release version as the single source of truth [#8471](https://github.com/LibreSign/libresign/pull/8471)
- validate setup signatures with CA-signed certificates [#8473](https://github.com/LibreSign/libresign/pull/8473)

## 14.2.0 - 2026-09-19

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Added
- support drag-and-drop PDF upload on the Validation page [#7934](https://github.com/LibreSign/libresign/pull/7934)
- add drag-and-drop document upload to the Files page [#7944](https://github.com/LibreSign/libresign/pull/7944)
- update JSignPdf to 3.1.0 with jsignpdf-php 3.0.0 [#8259](https://github.com/LibreSign/libresign/pull/8259)

### Changed
- update translations
- bump dependencies

### Fixed
- correct iOS Safari viewport height on sign requests [#7969](https://github.com/LibreSign/libresign/pull/7969)
- keep the signature-position step visible when the stamp still renders [#7998](https://github.com/LibreSign/libresign/pull/7998)
- improve identification-document LDAP join and approval status handling [#8022](https://github.com/LibreSign/libresign/pull/8022)
- promote certificate validity dates to the signer root [#8042](https://github.com/LibreSign/libresign/pull/8042)
- fix uploaded signature scaling [#8061](https://github.com/LibreSign/libresign/pull/8061)
- expose semantic PDF parser and validator error codes [#8189](https://github.com/LibreSign/libresign/pull/8189)
- improve external PDF validation [#8226](https://github.com/LibreSign/libresign/pull/8226) [#8251](https://github.com/LibreSign/libresign/pull/8251)
- trigger group search on the correct select event [#8244](https://github.com/LibreSign/libresign/pull/8244)
- improve TSA failure diagnostics [#8278](https://github.com/LibreSign/libresign/pull/8278)
- detect when signer search has more results [#8289](https://github.com/LibreSign/libresign/pull/8289)
- enforce envelope ownership when adding files [#8317](https://github.com/LibreSign/libresign/pull/8317)
- populate signer visible elements in validation responses [#8351](https://github.com/LibreSign/libresign/pull/8351)
- store identification documents of external signers under the file owner [#8371](https://github.com/LibreSign/libresign/pull/8371)
- stop overriding the pdf-elements worker [#8386](https://github.com/LibreSign/libresign/pull/8386)
- use the approver's own identity when signing an identification document [#8391](https://github.com/LibreSign/libresign/pull/8391)
- accept string node IDs from the Files sidebar when requesting a signature [#8396](https://github.com/LibreSign/libresign/pull/8396)
- stop deleting LibreSign appdata on every update [#8427](https://github.com/LibreSign/libresign/pull/8427)
- fix external page layout [#8436](https://github.com/LibreSign/libresign/pull/8436)

## 14.1.0 - 2026-07-15

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Added
- validate PDF signatures without requiring Java [#7874](https://github.com/LibreSign/libresign/pull/7874)

### Changed
- update translations

### Fixed
- improve CRL generation performance and reliability [#7890](https://github.com/LibreSign/libresign/pull/7890)
- avoid stale autoload misses during upgrades [#7899](https://github.com/LibreSign/libresign/pull/7899)

## 14.0.2 - 2026-07-06

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Changed
- update translations
- bump dependencies [#7780](https://github.com/LibreSign/libresign/pull/7780) [#7805](https://github.com/LibreSign/libresign/pull/7805) [#7818](https://github.com/LibreSign/libresign/pull/7818) [#7850](https://github.com/LibreSign/libresign/pull/7850)
- surface setup checks in the admin overview and `occ setupchecks:check` [#7841](https://github.com/LibreSign/libresign/pull/7841)

### Fixed
- avoid autoload issues from the authoritative classmap configuration [#7776](https://github.com/LibreSign/libresign/pull/7776)
- cache generated CRL data in appdata correctly [#7783](https://github.com/LibreSign/libresign/pull/7783)
- prevent invalid user element rows from breaking node ID writes [#7811](https://github.com/LibreSign/libresign/pull/7811)
- honor notification preferences more consistently for email notifications [#7835](https://github.com/LibreSign/libresign/pull/7835)
- avoid transient CFSSL startup failures during setup [#7838](https://github.com/LibreSign/libresign/pull/7838)
- clarify the error shown when a signing link is opened in the wrong authenticated session [#7857](https://github.com/LibreSign/libresign/pull/7857)

## 14.0.1 - 2026-06-14

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Fixed
- skip non-signature /Contents entries while preserving valid signature extraction [#7735](https://github.com/LibreSign/libresign/pull/7735)
- run playwright in official container [#7743](https://github.com/LibreSign/libresign/pull/7743)
- psalm fixes [#7746](https://github.com/LibreSign/libresign/pull/7746)
- match local CRL distribution points by path, not by request host [#7752](https://github.com/LibreSign/libresign/pull/7752)

## 14.0.0 - 2026-06-12

💝 **SUPPORT LIBRESIGN** — If you find this project useful, please consider supporting its development: https://github.com/sponsors/LibreSign

🏢 **ENTERPRISE SUPPORT** — Need help with migration or custom implementations? Contact us: contact@librecode.coop

### Changed
- update translations
- bump dependencies [#7636](https://github.com/LibreSign/libresign/pull/7636) [#7620](https://github.com/LibreSign/libresign/pull/7620) [#7618](https://github.com/LibreSign/libresign/pull/7618) [#7633](https://github.com/LibreSign/libresign/pull/7633)
- harden openapi contracts for sdk generators [#7662](https://github.com/LibreSign/libresign/pull/7662)
- use default DataResponse success constructor in id docs [#7661](https://github.com/LibreSign/libresign/pull/7661)

### Fixed
- align getArchitectures typing with main [#7680](https://github.com/LibreSign/libresign/pull/7680)
- keep groups_request_sign JSON unicode serialization consistent [#7675](https://github.com/LibreSign/libresign/pull/7675)
- align openapi signatureflow structure [#7668](https://github.com/LibreSign/libresign/pull/7668)
- align openapi file metadata contract with runtime payloads [#7656](https://github.com/LibreSign/libresign/pull/7656)
- expose ValidationURL and qrcode in signature stamp templates [#7650](https://github.com/LibreSign/libresign/pull/7650)
- render envelope validation data correctly for multi-file requests [#7647](https://github.com/LibreSign/libresign/pull/7647)
- remove stale addStyle icons call from TemplateLoader [#7641](https://github.com/LibreSign/libresign/pull/7641)
- support Twig date filter for ServerSignatureDate in JSign [#7644](https://github.com/LibreSign/libresign/pull/7644)
