/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page, Route } from '@playwright/test'
import type { SystemPolicySnapshot } from '../support/policy-api.ts'

import { expect, test } from '@playwright/test'
import { drawSignature, requestWithVisibleSignature, visibleStampPolicy } from '../support/draw-signature.ts'
import { login } from '../support/nc-login.ts'
import { configureOpenSsl, deleteAppConfig, getAppConfig, setAppConfig } from '../support/nc-provisioning.ts'
import { deleteUser, ensureUserExists } from '../support/nc-provisioning.ts'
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

let adminRequest: APIRequestContext
let originalExperimentalFeatures: string | null
let originalExternalSigningPolicy: SystemPolicySnapshot
let originalIdentifyMethods: SystemPolicySnapshot
let originalSignatureStamp: SystemPolicySnapshot

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	adminRequest = await createAuthenticatedRequestContext(adminUser, adminPassword)
	originalExperimentalFeatures = await getAppConfig(adminRequest, 'libresign', 'experimental_features')
	originalExternalSigningPolicy = await getSystemPolicySnapshot(adminRequest, 'external_signing_enabled')
	originalIdentifyMethods = await getSystemPolicySnapshot(adminRequest, 'identify_methods')
	originalSignatureStamp = await getSystemPolicySnapshot(adminRequest, 'signature_stamp')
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
	await setSystemPolicyEntry(adminRequest, 'identify_methods', JSON.stringify({
		factors: [
			{ name: 'account', enabled: true, requirement: 'required', signatureMethods: { clickToSign: { enabled: true } } },
			{ name: 'email', enabled: false, requirement: 'optional' },
		],
	}), true)
})

test.afterAll(async () => {
	try {
		await restoreSystemPolicySnapshot(adminRequest, 'identify_methods', originalIdentifyMethods)
		await restoreSystemPolicySnapshot(adminRequest, 'signature_stamp', originalSignatureStamp)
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

async function createRequestForAdmin(): Promise<string> {
	const response = await adminRequest.post('./ocs/v2.php/apps/libresign/api/v1/request-signature', {
		headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
		data: {
			name: `external-signing-${Date.now()}.pdf`,
			status: 1,
			file: { name: 'external-signing.pdf', base64: await getSmallValidPdfBase64() },
			signers: [{ displayName: 'Admin', identifyMethods: [{ method: 'account', value: adminUser, mandatory: 1 }], signingMethodRequirement: 'signer_choice' }],
		},
	})
	expect(response.ok(), await response.text()).toBeTruthy()
	const body = await response.json() as { ocs: { data: { signers: Array<{ sign_request_uuid: string }> } } }
	return body.ocs.data.signers[0].sign_request_uuid
}

function ocs(route: Route, data: unknown, status = 200) {
	return route.fulfill({
		status,
		contentType: 'application/json',
		body: JSON.stringify({ ocs: { meta: { status: 'ok', statuscode: status, message: 'OK' }, data } }),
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

type ExternalSigningResponses = {
	status: () => unknown
	preparationRefusal?: string
	continue: () => { data: unknown, status: number }
}

async function simulateExternalSigning(page: Page, responses: ExternalSigningResponses) {
	const calls = { sessions: 0, continue: 0 }
	await page.route('**/api/v1/signing/external/*/status', (route) => ocs(route, { session: responses.status() }))
	await page.route('**/api/v1/signing/external/*/availability', (route) => {
		const body = route.request().postDataJSON() as { integrationId?: string }
		return ocs(route, body.integrationId
			? { integrations: [], credentials: [credential] }
			: { integrations: [laboratory], credentials: [] })
	})
	await page.route('**/api/v1/signing/external/*/sessions', (route) => {
		calls.sessions++
		if (responses.preparationRefusal) {
			return ocs(route, { error: responses.preparationRefusal }, 400)
		}
		return ocs(route, { session: session('preparing') })
	})
	await page.route('**/api/v1/signing/external/*/continue', (route) => {
		calls.continue++
		const { data, status } = responses.continue()
		return ocs(route, data, status)
	})
	return calls
}

async function openSigningPage(page: Page, signRequestUuid: string) {
	await page.goto(`./apps/libresign/p/sign/${signRequestUuid}`)
	await expect(page.getByLabel('PDF document to sign')).toBeVisible({ timeout: 15_000 })
}

function signingSidebar(page: Page) {
	return page.locator('.sign-pdf-sidebar .button-wrapper')
}

async function chooseSigningService(page: Page) {
	await signingSidebar(page).getByText('Use a certificate from a signing service').click()
	await expect(signingSidebar(page).getByText('CN=Synthetic Signer')).toBeVisible()
}

test('an account signer signs with the certificate of a signing service', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	const calls = await simulateExternalSigning(page, {
		status: () => null,
		continue: () => ({
			status: 200,
			data: {
				session: session('completed'),
				publication: { status: 'completed', sessionId: 'synthetic-session', signedNodeId: 1, signedHash: 'ff'.repeat(32) },
			},
		}),
	})

	await openSigningPage(page, signRequestUuid)
	await chooseSigningService(page)

	await expect(page.getByText('Experimental: this signing service does not ask you to authorize the signature yourself')).toBeVisible()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toBeHidden()

	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
	await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()

	await page.waitForURL(`**/validation/${signRequestUuid}`)
	expect(calls).toEqual({ sessions: 1, continue: 1 })
})

async function onlySignRequestOf(page: Page): Promise<string> {
	const response = await page.request.get('./ocs/v2.php/apps/libresign/api/v1/file/list?details=true', {
		headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
	})
	expect(response.ok(), await response.text()).toBeTruthy()
	const body = await response.json() as { ocs: { data: { data: Array<{ signers: Array<{ me: boolean, sign_request_uuid?: string }> }> } } }
	const signRequestUuid = body.ocs.data.data[0]?.signers.find((signer) => signer.me)?.sign_request_uuid
	expect(signRequestUuid, 'the signer sees the document to sign').toBeTruthy()
	return signRequestUuid!
}

test('the signing panel on a phone keeps the document and its own header visible', async ({ page }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	await simulateExternalSigning(page, {
		status: () => null,
		continue: () => ({ status: 503, data: { error: 'external_signing_provider_unavailable' } }),
	})
	await openSigningPage(page, signRequestUuid)
	await chooseSigningService(page)
	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
	await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()
	const failure = signingSidebar(page).getByText('The document was not signed because the signing service is not responding.')
	await expect(failure).toBeVisible()

	const panel = page.locator('.app-sidebar')
	const closeButton = panel.getByRole('button', { name: 'Close sidebar' })
	const panelTop = async () => (await panel.boundingBox())!.y
	await expect.poll(panelTop).toBeGreaterThanOrEqual(844 * 0.24)
	await expect(failure).toBeInViewport({ ratio: 1 })
	await expect(closeButton).toBeInViewport({ ratio: 1 })
	expect(await panel.evaluate((element) => window.innerHeight - element.getBoundingClientRect().bottom)).toBeCloseTo(0, 0)
	await expect(panel.locator('.app-sidebar-header')).toHaveCSS('border-bottom-style', 'solid')

	await closeButton.click()

	await expect(panel).toBeHidden()
	await expect(page.getByLabel('PDF document to sign')).toBeInViewport()
})

test('an account signer draws the visible signature before using the signing service', async ({ page }) => {
	const signer = `external-visible-${Date.now()}`
	await ensureUserExists(adminRequest, signer, signer)
	try {
		await login(page.request, signer, signer)
		await requestWithVisibleSignature(adminRequest, {
			displayName: 'Signer with a drawing',
			identifyMethods: [{ method: 'account', value: signer, mandatory: 1 }],
			signingMethodRequirement: 'external_certificate',
		}, await getSmallValidPdfBase64())
		const signRequestUuid = await onlySignRequestOf(page)
		await simulateExternalSigning(page, {
			status: () => null,
			continue: () => ({
				status: 200,
				data: {
					session: session('completed'),
					publication: { status: 'completed', sessionId: 'synthetic-session', signedNodeId: 1, signedHash: 'ff'.repeat(32) },
				},
			}),
		})

		await openSigningPage(page, signRequestUuid)
		await expect(signingSidebar(page).getByRole('button', { name: 'Continue to sign' })).toBeHidden()
		await signingSidebar(page).getByRole('button', { name: 'Define your signature.' }).click()
		await drawSignature(page)
		await expect(page.getByRole('button', { name: 'Edit signature' })).toBeVisible()

		const preparation = page.waitForRequest('**/api/v1/signing/external/*/sessions')
		await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
		expect((await preparation).postDataJSON()).toMatchObject({
			elements: [{ documentElementId: expect.any(Number), profileNodeId: expect.any(Number) }],
		})
		await expect(signingSidebar(page).getByRole('button', { name: 'Sign this document' })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Edit signature' })).toBeHidden()

		await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()
		await page.waitForURL(`**/validation/${signRequestUuid}`)
	} finally {
		await deleteUser(adminRequest, signer)
	}
})

test('a footer that cannot be added is explained before the signing service is used', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	const calls = await simulateExternalSigning(page, {
		status: () => null,
		preparationRefusal: 'external_signing_footer_failed',
		continue: () => ({ status: 500, data: {} }),
	})

	await openSigningPage(page, signRequestUuid)
	await chooseSigningService(page)
	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()

	await expect(signingSidebar(page).getByText('The footer of this document could not be created.')).toBeVisible()
	await expect(signingSidebar(page).getByRole('button', { name: 'Continue to sign' })).toBeEnabled()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign this document' })).toBeHidden()
	expect(calls).toEqual({ sessions: 1, continue: 0 })
})

test('an uncertain result survives a reload without a second submission', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	let submitted = false
	const calls = await simulateExternalSigning(page, {
		status: () => submitted ? session('uncertain') : null,
		continue: () => {
			submitted = true
			return { status: 202, data: { session: session('uncertain'), publication: null } }
		},
	})

	await openSigningPage(page, signRequestUuid)
	await chooseSigningService(page)
	await signingSidebar(page).getByRole('button', { name: 'Continue to sign' }).click()
	await signingSidebar(page).getByRole('button', { name: 'Sign this document' }).click()
	await expect(signingSidebar(page).getByText('We could not confirm whether this document was signed. Do not sign it again.')).toBeVisible()

	await page.reload()
	await expect(page.getByLabel('PDF document to sign')).toBeVisible({ timeout: 15_000 })

	await expect(signingSidebar(page).getByText('We could not confirm the result')).toBeVisible()
	await expect(signingSidebar(page).getByRole('radio', { name: 'Sign with LibreSign' })).toBeDisabled()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign this document' })).toBeHidden()
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toBeHidden()
	await signingSidebar(page).getByRole('button', { name: 'Check status' }).click()
	await expect(signingSidebar(page).getByText('We could not confirm the result')).toBeVisible()
	expect(calls).toEqual({ sessions: 1, continue: 1 })
})

async function postFromThePage(page: Page, url: string, body: Record<string, string>) {
	return page.evaluate(async ({ url, body }) => {
		const response = await fetch(url, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
				requesttoken: (window as unknown as { OC: { requestToken: string } }).OC.requestToken,
			},
			body: JSON.stringify(body),
		})
		return { status: response.status, data: (await response.json()).ocs?.data }
	}, { url, body })
}

test('the backend refuses a credential the signer was never offered', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	await openSigningPage(page, signRequestUuid)
	const endpoint = `${new URL(page.url()).origin}/ocs/v2.php/apps/libresign/api/v1/signing/external/${signRequestUuid}`
	const identity = { method: 'clickToSign', identifyValue: adminUser, token: '' }

	const offered = await postFromThePage(page, `${endpoint}/availability`, identity)
	expect(offered).toEqual({ status: 200, data: { integrations: [], credentials: [] } })
	await expect(signingSidebar(page).getByText('Use a certificate from a signing service')).toBeHidden()

	const forged = await postFromThePage(page, `${endpoint}/sessions`, {
		...identity,
		integrationId: 'f'.repeat(32),
		credentialId: 'forged-credential',
		attemptId: 'forged-attempt',
	})
	expect(forged.status).toBe(403)
})

test('external signing stays hidden and closed while experimental features are off', async ({ page }) => {
	await login(page.request, adminUser, adminPassword)
	const signRequestUuid = await createRequestForAdmin()
	await setAppConfig(adminRequest, 'libresign', 'experimental_features', '0')
	let availabilityRequested = false
	page.on('request', (request) => {
		availabilityRequested ||= request.url().includes('/signing/external/')
	})

	await openSigningPage(page, signRequestUuid)
	await expect(signingSidebar(page).getByRole('button', { name: 'Sign document' })).toBeVisible()
	await expect(signingSidebar(page).getByText('Use a certificate from a signing service')).toBeHidden()
	expect(availabilityRequested).toBe(false)

	const endpoint = `${new URL(page.url()).origin}/ocs/v2.php/apps/libresign/api/v1/signing/external/${signRequestUuid}`
	const closed = await postFromThePage(page, `${endpoint}/availability`, { method: 'clickToSign', identifyValue: adminUser, token: '' })
	expect(closed.status).toBe(404)
})
