/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { createMailpitClient, extractSignLink, waitForEmailTo } from '../support/mailpit.ts'
import { configureOpenSsl, setCertificateEngine, setSystemPolicy } from '../support/nc-provisioning.ts'
import { getSmallValidPdfBase64 } from '../support/pdf-fixtures.ts'
import { clickSignDocumentButton } from '../support/sign-flow.ts'
import { useFooterPolicyGuard, useRequestSignPolicyGuard } from '../support/system-policies.ts'

useFooterPolicyGuard()
useRequestSignPolicyGuard()
test.setTimeout(60_000)

const signatureCoordinates = { page: 1, left: 32, top: 48, width: 180, height: 64 }

type NativePdfDocument = {
	numPages: number
	getPage: (page: number) => Promise<{
		getAnnotations: (options: { intent: 'display' }) => Promise<Array<{
			fieldType?: string
			hasAppearance?: boolean
			rect?: number[]
		}>>
		getViewport: (options: { scale: number }) => {
			width: number
			height: number
			convertToViewportRectangle: (rect: number[]) => number[]
		}
	}>
}

type EnvelopeSigningScenario = {
	envelopeName: string
	signerEmail: string
	signerName: string
}

type OcsEnvelopeChildSigner = {
	signRequestId?: number
	sign_request_uuid?: string
	email?: string
	displayName?: string
}

type OcsEnvelopeChildFile = {
	id?: number
	name?: string
	signers?: OcsEnvelopeChildSigner[]
}

type OcsEnvelopeResponse = {
	uuid?: string
	files?: OcsEnvelopeChildFile[]
}

function buildSigningScenario(): EnvelopeSigningScenario {
	const runId = Date.now()
	return {
		envelopeName: `Envelope with visible signature ${runId}`,
		signerEmail: `visible-signature-${runId}@libresign.coop`,
		signerName: 'Signer 01',
	}
}

async function requestLibreSignApiAsAdmin(
	request: APIRequestContext,
	method: 'POST' | 'PATCH',
	path: string,
	body: Record<string, unknown>,
) {
	const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
	const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'
	const auth = 'Basic ' + Buffer.from(`${adminUser}:${adminPassword}`).toString('base64')
	const response = await request.fetch(`./ocs/v2.php/apps/libresign/api/v1${path}`, {
		method,
		headers: {
			'OCS-ApiRequest': 'true',
			Accept: 'application/json',
			Authorization: auth,
			'Content-Type': 'application/json',
		},
		data: JSON.stringify(body),
		failOnStatusCode: false,
	})

	if (!response.ok()) {
		throw new Error(`LibreSign OCS request failed: ${method} ${path} -> ${response.status()} ${await response.text()}`)
	}

	return response.json() as Promise<{ ocs: { data: OcsEnvelopeResponse } }>
}

async function enableEnvelopeScenario(request: APIRequestContext) {
	await configureOpenSsl(request, 'LibreSign Test', {
		C: 'BR',
		OU: ['Organization Unit'],
		ST: 'Rio de Janeiro',
		O: 'LibreSign',
		L: 'Rio de Janeiro',
	})

	await setCertificateEngine(request, 'openssl')

	// This flow opens signed PDFs as an anonymous signer; do not inherit a
	// private validation policy left by another Playwright scenario.
	await setSystemPolicy(request, 'make_validation_url_private', '0')
	await setSystemPolicy(request, 'envelope_enabled', '1')
	await setSystemPolicy(request, 'identification_documents', JSON.stringify({ enabled: false, approvers: ['admin'] }))
	await setSystemPolicy(
		request,
		'identify_methods',
		JSON.stringify({
			can_create_account: false,
			factors: [
				{ name: 'account', enabled: false, requirement: 'optional' },
				{ name: 'email', enabled: true, requirement: 'required', signatureMethods: { clickToSign: { enabled: true } } },
			],
		}),
	)
	await setSystemPolicy(request, 'signature_stamp', JSON.stringify({
		template: '{{SignerCommonName}}',
		template_font_size: 9.8,
		signature_font_size: 20,
		signature_width: 350,
		signature_height: 100,
		render_mode: 'default',
		background_type: 'default',
	}))
}

async function createEnvelopeWithVisibleSignatureRequirement(
	request: APIRequestContext,
	scenario: EnvelopeSigningScenario,
) {
	const pdfBase64 = await getSmallValidPdfBase64()

	const createResponse = await requestLibreSignApiAsAdmin(request, 'POST', '/request-signature', {
		name: scenario.envelopeName,
		files: [
			{ name: 'issue-7344-a.pdf', base64: pdfBase64 },
			{ name: 'issue-7344-b.pdf', base64: pdfBase64 },
		],
		signers: [{
			displayName: scenario.signerName,
			identifyMethods: [{
				method: 'email',
				value: scenario.signerEmail,
				mandatory: 1,
			}],
		}],
	})

	const envelope = createResponse.ocs.data
	if (!envelope.uuid || envelope.files?.length !== 2) {
		throw new Error('Expected an envelope containing two PDFs')
	}

	const visibleElements = envelope.files.map((file) => {
		const signer = file.signers?.find(signer =>
			signer.email === scenario.signerEmail || signer.displayName === scenario.signerName)
		if (!file.id || !signer?.signRequestId) {
			throw new Error('Missing file or signer ID in envelope response')
		}
		return {
			type: 'signature',
			fileId: file.id,
			signRequestId: signer.signRequestId,
			coordinates: signatureCoordinates,
		}
	})
	await requestLibreSignApiAsAdmin(request, 'PATCH', '/request-signature', {
		uuid: envelope.uuid,
		status: 1,
		visibleElements,
	})
}

async function waitForSignerInvitationLink(signerEmail: string) {
	const email = await waitForEmailTo(
		createMailpitClient(),
		signerEmail,
		undefined, // Notification language can differ from the test browser locale.
		{ interval: 250 },
	)
	const signLink = extractSignLink(email.Text)
	if (!signLink) {
		throw new Error('Sign link not found in email')
	}
	return signLink
}

async function openInvitationAsExternalSigner(page: Page, signLink: string) {
	await page.context().clearCookies()
	await page.goto('about:blank')

	const signLinkCandidates = signLink.startsWith('/index.php/')
		? [signLink, signLink.replace(/^\/index\.php/, '')]
		: [signLink, `/index.php${signLink.startsWith('/') ? '' : '/'}${signLink}`]

	for (const candidate of signLinkCandidates) {
		await page.goto(candidate, { waitUntil: 'domcontentloaded' })
		const loginHeading = page.getByRole('heading', { name: 'Log in to Nextcloud' })
		if (!await loginHeading.isVisible({ timeout: 1_500 }).catch(() => false)) {
			return
		}
	}

	throw new Error(`Invitation link redirected to login instead of public sign page: ${page.url()}`)
}

async function drawSignatureOnCanvas(signatureDialog: Locator, page: Page) {
	const canvas = signatureDialog.locator('canvas').first()
	await expect(canvas).toBeVisible()
	const box = await canvas.boundingBox()
	if (!box) {
		throw new Error('Signature canvas bounding box is not available')
	}

	const padding = 10
	const startX = box.x + Math.max(padding, box.width * 0.2)
	const endX = box.x + Math.min(box.width - padding, box.width * 0.8)
	const y = box.y + Math.min(box.height - padding, Math.max(padding, box.height * 0.5))

	await page.mouse.move(startX, y)
	await page.mouse.down()
	await page.mouse.move(endX, y)
	await page.mouse.up()
}

async function defineVisibleSignature(page: Page) {
	const defineSignatureButton = page.getByRole('button', { name: /Define your signature\.?/i }).first()
	const deleteSignatureButton = page.getByRole('button', { name: /Delete signature/i }).first()
	const createSignatureLink = page.getByText(/No signature, click here to create a new one/i).first()

	if (await deleteSignatureButton.isVisible().catch(() => false)) {
		await deleteSignatureButton.click()
		await expect(defineSignatureButton.or(createSignatureLink)).toBeVisible({ timeout: 15_000 })
	}

	if (await createSignatureLink.isVisible().catch(() => false)) {
		await createSignatureLink.click()
	} else {
		await expect(defineSignatureButton).toBeVisible({ timeout: 15_000 })
		await defineSignatureButton.click()
	}

	const signatureDialog = page.getByRole('dialog', { name: 'Customize your signatures' })
	await expect(signatureDialog).toBeVisible()
	await drawSignatureOnCanvas(signatureDialog, page)
	await signatureDialog.getByRole('button', { name: 'Save' }).click()

	const confirmDialog = page.getByLabel('Confirm your signature')
	await expect(confirmDialog).toBeVisible()
	await confirmDialog.getByRole('button', { name: 'Save' }).click()

	await expect(page.getByRole('button', { name: 'Sign document' }).first()).toBeVisible({ timeout: 15_000 })
}

async function finishSigning(page: Page) {
	await clickSignDocumentButton(page)
	await page.getByRole('dialog', { name: 'Sign document' }).getByRole('button', { name: 'Sign document' }).click()
}

async function expectEnvelopeSigned(page: Page, envelopeName: string) {
	await page.waitForURL('**/validation/**', { waitUntil: 'commit' })
	const envelopeInformationSection = page.locator('.section').filter({
		has: page.getByRole('heading', { name: 'Envelope information' }),
	}).first()
	await expect(envelopeInformationSection).toBeVisible()
	await expect(page.getByText('Documents in this envelope')).toBeVisible()
	await expect(page.getByText('Congratulations you have digitally signed a document using LibreSign')).toBeVisible()
	await expect(envelopeInformationSection.getByText(envelopeName)).toBeVisible()
	await expect(page.getByText('You need to define a visible signature or initials to sign this document.')).not.toBeVisible()
	const documents = page.locator('.documents-list .document-item')
	await expect(documents).toHaveCount(2)
	for (const document of await documents.all()) {
		await expect(document).toContainText('Status: Signed')
	}
}

async function expectVisibleSignatureInNativeViewer(page: Page) {
	await expect(page.locator('[role="dialog"][data-handler="pdf"]')).toBeVisible({ timeout: 15_000 })
	await expect.poll(async () => {
		const pdfFrame = page.frames().find(frame => frame.url().includes('/apps/files_pdfviewer/'))
		return pdfFrame?.evaluate(async (coordinates) => {
			const pdf = (window as typeof window & {
				PDFViewerApplication?: { pdfDocument?: NativePdfDocument }
			}).PDFViewerApplication?.pdfDocument
			if (!pdf || pdf.numPages < coordinates.page) {
				return false
			}
			const pdfPage = await pdf.getPage(coordinates.page)
			const viewport = pdfPage.getViewport({ scale: 1 })
			const annotations = await pdfPage.getAnnotations({ intent: 'display' })
			const signatureField = annotations.some((annotation) => {
				if (annotation.fieldType !== 'Sig' || !annotation.hasAppearance || !annotation.rect) {
					return false
				}
				const [x1, y1, x2, y2] = viewport.convertToViewportRectangle(annotation.rect)
				const actual = [Math.min(x1, x2), Math.min(y1, y2), Math.abs(x2 - x1), Math.abs(y2 - y1)]
				const expected = [coordinates.left, coordinates.top, coordinates.width, coordinates.height]
				return actual.every((value, index) => Math.abs(value - expected[index]) <= 2)
			})
			if (!signatureField) {
				return false
			}
			// The fixture is blank at the requested location. A real signature
			// appearance must render non-background pixels inside this region.
			const canvas = document.querySelector<HTMLCanvasElement>(`.page[data-page-number="${coordinates.page}"] .canvasWrapper canvas`)
			if (!canvas || !canvas.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) || canvas.width === 0 || canvas.height === 0) {
				return false
			}
			const context = canvas.getContext('2d')
			if (!context) {
				return false
			}
			const scaleX = canvas.width / viewport.width
			const scaleY = canvas.height / viewport.height
			const pixels = context.getImageData(
				Math.ceil((coordinates.left + 2) * scaleX),
				Math.ceil((coordinates.top + 2) * scaleY),
				Math.floor((coordinates.width - 4) * scaleX),
				Math.floor((coordinates.height - 4) * scaleY),
			).data
			let darkPixels = 0
			for (let index = 0; index < pixels.length; index += 4) {
				if (pixels[index + 3] > 0 && Math.min(pixels[index], pixels[index + 1], pixels[index + 2]) < 220) {
					darkPixels++
				}
			}
			return darkPixels > 10
		}, signatureCoordinates) ?? false
	}, { timeout: 15_000, message: 'PDF contains a visible signature field at the requested coordinates' }).toBe(true)
}

test('unauthenticated signer can define a visible signature for an envelope with multiple PDFs', async ({ page }) => {
	const scenario = buildSigningScenario()

	await test.step('Given the system is configured to allow envelope signing via e-mail', async () => {
		await enableEnvelopeScenario(page.request)
	})

	await test.step('And an envelope with two PDFs is created requiring a visible signature on both documents', async () => {
		await createEnvelopeWithVisibleSignatureRequirement(page.request, scenario)
	})

	await test.step('When the external signer opens the invitation link received by e-mail', async () => {
		const publicSignLink = await waitForSignerInvitationLink(scenario.signerEmail)
		await openInvitationAsExternalSigner(page, publicSignLink)
	})

	await test.step('And the signer draws and saves their visible signature on the document', async () => {
		await defineVisibleSignature(page)
	})

	await test.step('And the signer submits the signed document', async () => {
		await finishSigning(page)
	})

	await test.step('Then the success confirmation screen is shown with the envelope name', async () => {
		await expectEnvelopeSigned(page, scenario.envelopeName)
	})

	await test.step('Both PDFs contain exactly one signature and open without using an Office handler', async () => {
		const context = page.context()
		const openedPopups: Page[] = []
		page.on('popup', popup => {
			openedPopups.push(popup)
		})
		const officeRequests: string[] = []
		context.on('request', request => {
			if (request.url().includes('/apps/eurooffice/')) {
				officeRequests.push(request.url())
			}
		})

		// CI installs files_pdfviewer so the native PDF handler must be used.
		// A popup fallback would hide an integration regression in dialogs/Viewer.
		const pdfResponse = context.waitForEvent('response', response =>
			response.request().method() === 'GET'
			&& response.url().includes('/apps/libresign/p/pdf/'))
		await page.getByRole('button', { name: 'Show details' }).first().click()
		await page.getByRole('button', { name: 'View document' }).first().click()

		const response = await pdfResponse
		expect(response.status()).toBe(200)
		expect(response.headers()['content-type']).toContain('application/pdf')
		expect(new URL(response.url()).pathname).toMatch(/\/apps\/libresign\/p\/pdf\/[^/]+$/)

		await expectVisibleSignatureInNativeViewer(page)
		expect(openedPopups).toHaveLength(0)

		const signedPdf = await page.request.get(response.url())
		expect(signedPdf.status()).toBe(200)
		expect((await signedPdf.body()).toString('latin1').match(/\/ByteRange\s*\[/g)).toHaveLength(1)

		// Reopen the validation page for the second document, independently of the first viewer.
		await page.reload({ waitUntil: 'domcontentloaded' })
		const secondDocument = page.locator('.documents-list .document-item').nth(1)
		await expect(secondDocument).toContainText('Status: Signed')
		const secondPdfResponse = context.waitForEvent('response', response =>
			response.request().method() === 'GET'
			&& response.url().includes('/apps/libresign/p/pdf/'))
		await secondDocument.getByRole('button', { name: 'Show details' }).click()
		await secondDocument.getByRole('button', { name: 'View document' }).click()

		const secondResponse = await secondPdfResponse
		expect(secondResponse.status()).toBe(200)
		expect(secondResponse.headers()['content-type']).toContain('application/pdf')
		const secondPath = new URL(secondResponse.url()).pathname
		expect(secondPath).toMatch(/\/apps\/libresign\/p\/pdf\/[^/]+$/)
		expect(secondPath).not.toBe(new URL(response.url()).pathname)
		const secondPdf = await page.request.get(secondResponse.url())
		expect(secondPdf.status()).toBe(200)
		expect((await secondPdf.body()).toString('latin1').match(/\/ByteRange\s*\[/g)).toHaveLength(1)
		await expectVisibleSignatureInNativeViewer(page)
		expect(openedPopups).toHaveLength(0)
		expect(officeRequests).toHaveLength(0)
	})
})
