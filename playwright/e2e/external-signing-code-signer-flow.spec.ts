/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page, Request, Route } from '@playwright/test'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

import { expect, test } from '@playwright/test'
import { drawSignature, requestWithVisibleSignature, visibleStampPolicy } from '../support/draw-signature.ts'
import { createMailpitClient, extractSignLink, extractTokenFromEmail, waitForEmailTo } from '../support/mailpit.ts'
import { configureOpenSsl, deleteAppConfig, getAppConfig, setAppConfig } from '../support/nc-provisioning.ts'
import { getSmallValidPdfBase64 } from '../support/pdf-fixtures.ts'
import {
	createAuthenticatedRequestContext,
	getSystemPolicySnapshot,
	restoreSystemPolicySnapshot,
	setSystemPolicyEntry,
} from '../support/policy-api.ts'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

const laboratory = { id: 'laboratory', name: 'CSC laboratory', driverId: 'csc-v1', personalAuthorization: false }
const credential = {
	id: 'synthetic-credential',
	certificateSha256: 'ab'.repeat(32),
	subject: 'CN=Synthetic Signer',
	keyType: 'rsa',
	validTo: '2099-03-04T00:00:00+00:00',
}
const validCode = '123456'

let adminRequest: APIRequestContext
let originalExperimentalFeatures: string | null
let originalExternalSigningPolicy: SystemPolicySnapshot
let originalIdentifyMethods: SystemPolicySnapshot
let originalSignatureStamp: SystemPolicySnapshot
let originalIdentificationDocuments: SystemPolicySnapshot

test.describe.configure({ mode: 'serial' })
test.setTimeout(120_000)

test.beforeAll(async () => {
	adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
	originalExperimentalFeatures = await getAppConfig(adminRequest, 'libresign', 'experimental_features')
	originalExternalSigningPolicy = await getSystemPolicySnapshot(adminRequest, 'external_signing_enabled')
	originalIdentifyMethods = await getSystemPolicySnapshot(adminRequest, 'identify_methods')
	originalSignatureStamp = await getSystemPolicySnapshot(adminRequest, 'signature_stamp')
	originalIdentificationDocuments = await getSystemPolicySnapshot(adminRequest, 'identification_documents')
	await configureOpenSsl(adminRequest, 'LibreSign Test', {
		C: 'BR',
		OU: ['Organization Unit'],
		ST: 'Rio de Janeiro',
		O: 'LibreSign',
		L: 'Rio de Janeiro',
	})
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '1')
	await setSystemPolicyEntry(adminRequest, 'external_signing_enabled', JSON.stringify(true), true)
	await setSystemPolicyEntry(adminRequest, 'signature_stamp', visibleStampPolicy, true)
	await setSystemPolicyEntry(adminRequest, 'identification_documents', JSON.stringify({ enabled: false, approvers: [adminUser] }), true)
	await setSystemPolicyEntry(adminRequest, 'identify_methods', JSON.stringify({
		can_create_account: false,
		factors: [
			{ name: 'account', enabled: false, requirement: 'optional' },
			{ name: 'email', enabled: true, requirement: 'required', signatureMethods: { emailToken: { enabled: true } } },
		],
	}), true)
})

test.afterAll(async () => {
	try {
		await restoreSystemPolicySnapshot(adminRequest, 'identify_methods', originalIdentifyMethods)
		await restoreSystemPolicySnapshot(adminRequest, 'signature_stamp', originalSignatureStamp)
		await restoreSystemPolicySnapshot(adminRequest, 'identification_documents', originalIdentificationDocuments)
		await restoreSystemPolicySnapshot(adminRequest, 'external_signing_enabled', originalExternalSigningPolicy)
	} finally {
		if (originalExperimentalFeatures === null || originalExperimentalFeatures === '') {
			await deleteAppConfig(adminRequest, 'libresign', 'experimental_features')
		} else {
			await setAppConfig(adminRequest, 'libresign', 'experimental_features', originalExperimentalFeatures)
		}
		await adminRequest.dispose()
	}
})

async function createRequestForGuest(guestEmail: string): Promise<string> {
	const response = await adminRequest.post('./ocs/v2.php/apps/libresign/api/v1/request-signature', {
		headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
		data: {
			name: `external-signing-code-${Date.now()}.pdf`,
			status: 1,
			file: { name: 'external-signing-code.pdf', base64: await getSmallValidPdfBase64() },
			signers: [{ displayName: 'Guest signer', identifyMethods: [{ method: 'email', value: guestEmail, mandatory: 1 }], signingMethodRequirement: 'signer_choice' }],
		},
	})
	expect(response.ok(), await response.text()).toBeTruthy()
	return signRequestUuidFromInvitation(guestEmail)
}

async function signRequestUuidFromInvitation(guestEmail: string): Promise<string> {
	const invitation = await waitForEmailTo(createMailpitClient(), guestEmail, 'LibreSign: A document is ready for your signature')
	const signRequestUuid = extractSignLink(invitation.Text)?.match(/\/p\/sign\/([^/?#]+)/)?.[1]
	expect(signRequestUuid, 'the invitation carries the signing link').toBeTruthy()
	return signRequestUuid!
}

function guestEmail(): string {
	return `external-code-${Date.now()}@libresign.coop`
}

function ocs(route: Route, data: unknown, status = 200) {
	return route.fulfill({
		status,
		contentType: 'application/json',
		body: JSON.stringify({ ocs: { meta: { status: status < 300 ? 'ok' : 'failure', statuscode: status, message: '' }, data } }),
	})
}

function session(state: string) {
	return {
		id: 'synthetic-session',
		status: state,
		revision: 1,
		integrationId: laboratory.id,
		credentialId: credential.id,
		certificateSha256: credential.certificateSha256,
		expiresAt: '2099-01-01T00:00:00+00:00',
	}
}

async function tellThePageAboutExternalSigning(page: Page, externalSigning: { offered: boolean, unresolved: boolean }) {
	await page.route((url) => /\/apps\/libresign\/p\/sign\/[^/]+(\/pdf)?$/.test(url.pathname), async (route) => {
		if (route.request().resourceType() !== 'document') {
			return route.fallback()
		}
		const response = await route.fetch()
		const html = await response.text()
		const pattern = /(<script type="application\/json" id="initial-state">)(.+?)(<\/script>)/s
		expect(html, 'the signing page carries the initial state').toMatch(pattern)
		const body = html.replace(pattern, (_match, before: string, json: string, after: string) => {
			const initialState = JSON.parse(json) as { libresign: { signers: Array<Record<string, unknown>> } }
			initialState.libresign.signers = initialState.libresign.signers.map((signer) => signer.me ? { ...signer, externalSigning } : signer)
			return before + JSON.stringify(initialState).replaceAll('<', '\\u003c') + after
		})
		return route.fulfill({ response, body })
	})
}

type ExternalSigningResponses = {
	status: () => unknown
	continue: () => { data: unknown, status: number }
}

async function simulateCodeSigning(page: Page, responses: ExternalSigningResponses) {
	const requests: Request[] = []
	const calls = { sessions: 0, continue: 0 }
	const refuseAnotherCode = (route: Route) => {
		requests.push(route.request())
		const body = route.request().postDataJSON() as { token?: string }
		return body.token === validCode ? null : ocs(route, { error: 'external_signing_invalid_code' }, 403)
	}
	await page.route('**/api/v1/sign/uuid/*/code', (route) => ocs(route, { message: 'The code to sign file was successfully requested.' }))
	await page.route('**/api/v1/signing/external/*/status', (route) => refuseAnotherCode(route) ?? ocs(route, { session: responses.status() }))
	await page.route('**/api/v1/signing/external/*/availability', (route) => {
		const refused = refuseAnotherCode(route)
		if (refused) {
			return refused
		}
		const body = route.request().postDataJSON() as { integrationId?: string }
		return ocs(route, body.integrationId
			? { integrations: [], credentials: [credential] }
			: { integrations: [laboratory], credentials: [] })
	})
	await page.route('**/api/v1/signing/external/*/sessions', (route) => {
		calls.sessions++
		return refuseAnotherCode(route) ?? ocs(route, { session: session('preparing') })
	})
	await page.route('**/api/v1/signing/external/*/continue', (route) => {
		calls.continue++
		const refused = refuseAnotherCode(route)
		if (refused) {
			return refused
		}
		const { data, status } = responses.continue()
		return ocs(route, data, status)
	})
	return { requests, calls }
}

async function openSigningPageAsGuest(page: Page, signRequestUuid: string) {
	await page.context().clearCookies()
	await page.goto(`./apps/libresign/p/sign/${signRequestUuid}`)
	await expect(page.getByLabel('PDF document to sign')).toBeVisible({ timeout: 15_000 })
}

function signingSidebar(page: Page) {
	return page.locator('.sign-pdf-sidebar .button-wrapper')
}

async function confirmIdentity(page: Page, email: string, code: string) {
	await signingSidebar(page).getByRole('button', { name: 'Confirm your identity' }).click()
	const dialog = page.getByRole('dialog')
	const emailField = dialog.getByRole('textbox', { name: 'Email' })
	if (await emailField.isVisible({ timeout: 1_000 }).catch(() => false)) {
		await emailField.fill(email)
		await dialog.getByRole('button', { name: 'Send verification code' }).click()
	}
	await dialog.getByRole('textbox', { name: 'Enter your code' }).fill(code)
	await dialog.getByRole('button', { name: 'Validate code' }).click()
	await expect(dialog).toBeHidden()
}

test('a guest confirms the email code and signs with a signing service', async ({ page }) => {
	const email = guestEmail()
	const signRequestUuid = await createRequestForGuest(email)
	await tellThePageAboutExternalSigning(page, { offered: true, unresolved: false })
	const { requests, calls } = await simulateCodeSigning(page, {
		status: () => null,
		continue: () => ({
			status: 200,
			data: {
				session: session('completed'),
				publication: { status: 'completed', sessionId: 'synthetic-session', signedNodeId: 1, signedHash: 'ff'.repeat(32) },
			},
		}),
	})

	await openSigningPageAsGuest(page, signRequestUuid)
	await signingSidebar(page).getByText('Use a certificate from a signing service').click()
	await expect(signingSidebar(page).getByText('The code only confirms to LibreSign that you are the signer. It does not authorize the signing service.')).toBeVisible()
	expect(requests).toEqual([])

	await confirmIdentity(page, email, validCode)
	await expect(signingSidebar(page).getByText('CN=Synthetic Signer')).toBeVisible()
	await expect(page.getByText('Experimental: this signing service does not ask you to authorize the signature yourself')).toBeVisible()
	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
	await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()

	await page.waitForURL(`**/validation/${signRequestUuid}`)
	expect(calls).toEqual({ sessions: 1, continue: 1 })
	for (const request of requests) {
		expect(request.url()).not.toContain(validCode)
		expect(request.postDataJSON()).toMatchObject({ method: 'emailToken', identifyValue: email, token: validCode })
	}
})

test('a guest draws the visible signature before confirming the email code', async ({ page }) => {
	const email = guestEmail()
	await requestWithVisibleSignature(adminRequest, {
		displayName: 'Guest with a drawing',
		identifyMethods: [{ method: 'email', value: email, mandatory: 1 }],
		signingMethodRequirement: 'signer_choice',
	}, await getSmallValidPdfBase64())
	const signRequestUuid = await signRequestUuidFromInvitation(email)
	await tellThePageAboutExternalSigning(page, { offered: true, unresolved: false })
	await simulateCodeSigning(page, {
		status: () => null,
		continue: () => ({
			status: 200,
			data: {
				session: session('completed'),
				publication: { status: 'completed', sessionId: 'synthetic-session', signedNodeId: 1, signedHash: 'ff'.repeat(32) },
			},
		}),
	})

	await openSigningPageAsGuest(page, signRequestUuid)
	await signingSidebar(page).getByText('Use a certificate from a signing service').click()
	await expect(signingSidebar(page).getByRole('button', { name: 'Confirm your identity' })).toBeHidden()
	await signingSidebar(page).getByRole('button', { name: 'Define your signature.' }).click()
	await drawSignature(page)
	await expect(signingSidebar(page).getByText('Save my signature for future documents')).toBeHidden()

	await confirmIdentity(page, email, validCode)
	const preparation = page.waitForRequest('**/api/v1/signing/external/*/sessions')
	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
	expect((await preparation).postDataJSON()).toMatchObject({
		token: validCode,
		elements: [{ documentElementId: expect.any(Number), profileNodeId: expect.any(Number) }],
	})
	await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()
	await page.waitForURL(`**/validation/${signRequestUuid}`)
})

test('a refused code is asked again without leaving the signing service', async ({ page }) => {
	const email = guestEmail()
	const signRequestUuid = await createRequestForGuest(email)
	await tellThePageAboutExternalSigning(page, { offered: true, unresolved: false })
	await simulateCodeSigning(page, { status: () => null, continue: () => ({ status: 500, data: {} }) })

	await openSigningPageAsGuest(page, signRequestUuid)
	await signingSidebar(page).getByText('Use a certificate from a signing service').click()
	await confirmIdentity(page, email, '000000')

	await expect(signingSidebar(page).getByText('This code is not valid. Confirm your identity again.')).toBeVisible()
	await expect(signingSidebar(page).getByText('Use a certificate from a signing service')).toBeVisible()

	await confirmIdentity(page, email, validCode)
	await expect(signingSidebar(page).getByText('CN=Synthetic Signer')).toBeVisible()
})

test('a signature in progress keeps the guest on the signing service after a reload until the code is confirmed', async ({ page }) => {
	const email = guestEmail()
	const signRequestUuid = await createRequestForGuest(email)
	await tellThePageAboutExternalSigning(page, { offered: true, unresolved: true })
	const { calls } = await simulateCodeSigning(page, { status: () => session('uncertain'), continue: () => ({ status: 500, data: {} }) })

	await openSigningPageAsGuest(page, signRequestUuid)
	await expect(signingSidebar(page).getByText('You have a signature in progress at a signing service. Confirm your identity to check its status.')).toBeVisible()
	await expect(signingSidebar(page).getByRole('radio', { name: 'Sign with LibreSign' })).toBeDisabled()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toBeHidden()

	await confirmIdentity(page, email, validCode)
	await expect(signingSidebar(page).getByText('We could not confirm the result')).toBeVisible()

	await page.reload()
	await expect(page.getByLabel('PDF document to sign')).toBeVisible({ timeout: 15_000 })
	await expect(signingSidebar(page).getByText('You have a signature in progress at a signing service. Confirm your identity to check its status.')).toBeVisible()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toBeHidden()
	expect(calls).toEqual({ sessions: 0, continue: 0 })
})

async function postFromThePage(page: Page, url: string, body: Record<string, string>) {
	return page.evaluate(async ({ url, body }) => {
		const response = await fetch(url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'OCS-APIRequest': 'true', Accept: 'application/json' },
			body: JSON.stringify(body),
		})
		return { status: response.status, data: (await response.json()).ocs?.data }
	}, { url, body })
}

test('the backend accepts only the code sent to the guest by email', async ({ page }) => {
	const email = guestEmail()
	const signRequestUuid = await createRequestForGuest(email)
	const mailpit = createMailpitClient()

	await openSigningPageAsGuest(page, signRequestUuid)
	await expect(signingSidebar(page).getByText('Use a certificate from a signing service')).toBeHidden()
	await signingSidebar(page).getByRole('button', { name: 'Sign document' }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByRole('textbox', { name: 'Email' }).fill(email)
	await dialog.getByRole('button', { name: 'Send verification code' }).click()
	await expect(dialog.getByRole('textbox', { name: 'Enter your code' })).toBeVisible()
	const codeEmail = await waitForEmailTo(mailpit, email, 'LibreSign: Verification code to sign a document', { timeout: 60_000 })
	const code = extractTokenFromEmail(codeEmail.Text)
	expect(code).not.toBeNull()

	const endpoint = `${new URL(page.url()).origin}/ocs/v2.php/apps/libresign/api/v1/signing/external/${signRequestUuid}/availability`
	const identity = { method: 'emailToken', identifyValue: email }
	const wrongCode = code === '000000' ? '111111' : '000000'

	expect(await postFromThePage(page, endpoint, { ...identity, token: wrongCode }))
		.toEqual({ status: 403, data: { error: 'external_signing_invalid_code' } })
	expect(await postFromThePage(page, endpoint, { ...identity, token: code! }))
		.toEqual({ status: 200, data: { integrations: [], credentials: [] } })
})
