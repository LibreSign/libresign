<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# TypeScript Axios generation evaluation

This harness evaluates disposable generated code; it is not an SDK. Docker,
Node.js and npm are required. From the repository root:

```sh
tests/sdk-generation/setup.sh
tests/sdk-generation/generate.sh
tests/sdk-generation/generate.sh build/sdk-generation/repeat
diff -qr build/sdk-generation/typescript build/sdk-generation/repeat
npm run compile --prefix tests/sdk-generation
npm test --prefix tests/sdk-generation
npm run test:anyof --prefix tests/sdk-generation
```

`test:anyof` has two parts, both regression guards. `anyof-defect.ts`: the
generated `EffectivePolicyValue` must accept objects with mixed property types
and keep rejecting arrays and `undefined`. `anyof-unions.ts`: the `anyOf`
constructs generated as unions accept each valid branch and reject invalid
values. A `@ts-expect-error` fails with TS2578 when the generated type widens
again, a plain assignment with TS2322 when it narrows. `npm test` checks
transport, generation cleanup, live-check error handling and real `@nextcloud/axios`
injection under jsdom, and writes the generated operation inventory to
`build/sdk-generation/inventory.md`.
Compare that inventory with the checked-in evaluation snapshot when changing the
specification. This does not prove every operation's runtime serialization.

The generator validates the full specification first and never uses
`--skip-validate-spec`. Its Docker image digest pins the LibreSign fork of
OpenAPI Generator (`ghcr.io/libresign/openapi-generator-cli`, 7.29.0-SNAPSHOT,
public, no credentials needed to pull). The fork is upstream plus
OpenAPITools/openapi-generator#25744, which adds `generateAnyOfAsUnion`
(merged upstream, not yet released). The image is built from the
`libresign/release` branch of https://github.com/LibreSign/openapi-generator by
its `.github/workflows/libresign-generator-image.yml` workflow; its
`org.opencontainers.image.revision` label names the fork commit. A generator
that ignores the option exits successfully, so `generate.sh` fails when
`FileListResponseDataInner` comes out as a merged interface.
`useSingleRequestParameter=true` and `generateAnyOfAsUnion=true` are enabled:
an `anyOf` is generated as a TypeScript union instead of one interface merging
its branches. A `typescript-axios` SDK generated
from this contract also needs `--type-mappings any=unknown`: with the default
`any`, an open object such as the one in `EffectivePolicyValue` also accepts
arrays and functions. Consumers must narrow `unknown` properties before using
them, and a value typed as an `interface` without an index signature is not
assignable to such an object (a type alias or an object literal is).
`--language-specific-primitives unknown` stops the generated documentation from
linking `unknown` as a model. npm dependencies are pinned by
`package-lock.json`. After validating the input, the script clears only the
selected output subdirectory before generation. It rejects the build root,
symlinked output paths and inputs inside the output directory. Generated code
stays under ignored `build/` and must not be edited.
See [REPORT.md](REPORT.md) and [inventory.md](inventory.md) for results.

## Normalized-input experiment

This separate experiment changes all 31 `anyOf` keywords to `oneOf` in a
**disposable generator input**, never in the committed specification. It was the
workaround for the merged-interface defect and is no longer needed to get unions
(see REPORT.md); it still generates and passes:

```sh
node tests/sdk-generation/normalize-input.cjs
tests/sdk-generation/generate.sh build/sdk-generation/normalized/typescript build/sdk-generation/normalized/openapi-full.oneof.json
npm run test:normalized --prefix tests/sdk-generation
```

The positive/negative type checks pass. They also record that `null` is still
rejected by the standalone union; how `nullable` should work on a composed schema
is itself unresolved (see UPSTREAM-NOTES.md E4).
`oneOf` and `anyOf` are not equivalent validation contracts: overlapping object
branches would violate `oneOf`. The transformed file must never replace the
source contract.

## Real Nextcloud Axios

```sh
npm test --prefix tests/sdk-generation   # includes nextcloud-axios.test.ts
npm run test:nextcloud --prefix tests/sdk-generation
```

`nextcloud-axios.test.ts` installs a jsdom window, injects the real locked
`@nextcloud/axios` instance into a generated API class and checks its default
`requesttoken`/`X-Requested-With` headers, the `OCS-APIRequest` header and the
package's own 412 CSRF retry. Only the network adapter and `fetch` are
replaced. `test:nextcloud` is the Node-only probe without browser globals; it
**fails** with `ReferenceError: window is not defined`, recording that the
package needs a browser-like environment. A real browser and Nextcloud server
remain unverified.

## Optional live Nextcloud check

After generation and setup, set `SDK_TEST_URL` to the local HTTPS Nextcloud
base URL, and `SDK_TEST_USER` / `SDK_TEST_PASSWORD` to a local administrator's
credentials, then run `npm run test:live --prefix tests/sdk-generation`. Do not
store credentials in files or commit them. The live test performs read-only
requests plus one deliberately invalid authentication attempt. It requires a
local instance and is not part of the deterministic harness. It accepts only
localhost hostnames and always verifies TLS certificates. To trust the local
development proxy's self-signed certificate, export it as PEM and run the check
with `NODE_EXTRA_CA_CERTS=/path/to/cert.pem`; do not use it with remote
systems. The PDF check reports a 404 as unverified when no certificate policy
PDF is configured. Other PDF errors mark the run as failed but still allow the
invalid-credentials check to run. That check requires HTTP 401; HTTP 403 and
429 do not count as authentication success for this negative test.

## Policy value contract regression

After regenerating the OpenAPI TypeScript types, run
`npm run test:policy-contract --prefix tests/sdk-generation` to check all eight
policy write contracts and the shared response value. This check uses the
published-contract types directly, independently of SDK generator workarounds.
It accepts heterogeneous nested object properties and explicit null, while
rejecting missing required values, top-level lists, functions and undefined.
