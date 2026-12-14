/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '@playwright/test'
import { login } from '../support/nc-login.ts'
import { configureOpenSsl, deleteAppConfig, resetUserSigningCertificate, setCertificateEngine, setSystemPolicy } from '../support/nc-provisioning.ts'
import { createMailpitClient, waitForEmailTo, extractSignLink, extractTokenFromEmail } from '../support/mailpit.ts'
import { clickAddSigner, selectEmailSigner } from '../support/request-signature.ts'
import { useFooterPolicyGuard, useRequestSignPolicyGuard } from '../support/system-policies.ts'

useFooterPolicyGuard()
useRequestSignPolicyGuard()

test.setTimeout(120_000)

/**
 * An authenticated Nextcloud user can sign a document via the email+token
 * identify method when the signer's email matches their Nextcloud account email.
 *
 * The admin's Nextcloud account email is admin@email.tld. This test adds that
 * same email as the signer's email, keeps the admin logged in, and verifies the
 * full email-token flow succeeds (the backend allows it because the session
 * email matches the signer email in throwIfIsAuthenticatedWithDifferentAccount).
 */
test('sign document with email token as authenticated signer', async ({ page }) => {
	const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
	const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

	await login(page.request, adminUser, adminPassword)
	await resetUserSigningCertificate(page.request, adminUser, adminPassword)

	await configureOpenSsl(page.request, 'LibreSign Test', {
		C: 'BR',
		OU: ['Organization Unit'],
		ST: 'Rio de Janeiro',
		O: 'LibreSign',
		L: 'Rio de Janeiro',
	})

	await setSystemPolicy(
		page.request,
		'identify_methods',
		JSON.stringify({
			can_create_account: false,
			factors: [
				{ name: 'account', enabled: false, requirement: 'optional' },
				{ name: 'email', enabled: true, requirement: 'required', signatureMethods: { emailToken: { enabled: true } } },
			],
		}),
	)
	await setCertificateEngine(page.request, 'openssl')
	await deleteAppConfig(page.request, 'libresign', 'tsa_url')
	const mailpit = createMailpitClient()
	await mailpit.deleteMessages()
	await page.goto('./apps/libresign/f/request')
	await page.getByRole('button', { name: 'Upload from URL' }).click()
	await page.getByRole('textbox', { name: 'URL of a PDF file' }).fill('https://raw.githubusercontent.com/LibreSign/libresign/main/tests/php/fixtures/pdfs/small_valid.pdf')
	await page.getByRole('button', { name: 'Send' }).click()

	// Add signer by email to exercise the email-token flow deterministically.
	await clickAddSigner(page)
	await selectEmailSigner(page, 'admin@email.tld')
	await page.getByRole('textbox', { name: 'Signer name' }).first().fill('Admin')
	await page.getByRole('button', { name: 'Save' }).click()

	await page.getByRole('button', { name: 'Request signatures' }).click()
	await page.getByRole('button', { name: 'Send' }).click()

	// Get the sign link from the notification email sent to admin@email.tld.
	// The admin is intentionally NOT logged out — this tests the authenticated path.
	const notificationEmail = await waitForEmailTo(mailpit, 'admin@email.tld', 'LibreSign: A document is ready for your signature')
	const signLink = extractSignLink(notificationEmail.Text)
	if (!signLink) {
		throw new Error('Sign link not found in notification email')
	}

	// Navigate to the sign link while still logged in as admin.
	// throwIfIsAuthenticatedWithDifferentAccount allows this because
	// admin@email.tld === the signer's email address.
	await page.goto(signLink)
	const openSignButton = page.getByRole('button', { name: 'Sign document' }).first()
	const emailTextbox = page.getByRole('textbox', { name: 'Email' }).first()
	await Promise.any([
		openSignButton.waitFor({ state: 'visible', timeout: 10_000 }),
		emailTextbox.waitFor({ state: 'visible', timeout: 10_000 }),
	])
	if (await openSignButton.isVisible().catch(() => false)) {
		await openSignButton.click()
	}

	// Email-token verification must happen in this scenario.
	await expect(emailTextbox).toBeVisible()
	await emailTextbox.fill('admin@email.tld')
	await page.getByRole('button', { name: 'Send verification code' }).click()

	const tokenEmail = await waitForEmailTo(mailpit, 'admin@email.tld', 'LibreSign: Verification code to sign a document', { timeout: 60_000 })
	const token = extractTokenFromEmail(tokenEmail.Text)
	if (!token) {
		throw new Error('Token not found in email')
	}
	await page.getByRole('textbox', { name: 'Enter your code' }).fill(token)
	await page.getByRole('button', { name: 'Validate code' }).click()

	await expect(page.getByRole('heading', { name: 'Signature confirmation' })).toBeVisible()
	await expect(page.getByText('Your identity has been')).toBeVisible()
	const signResponsePromise = page.waitForResponse((response) =>
		response.request().method() === 'POST'
		&& response.url().includes('/apps/libresign/api/v1/sign/'))
	await page.getByRole('dialog', { name: 'Signature confirmation' }).getByRole('button', { name: 'Sign document' }).click()
	const signResponse = await signResponsePromise
	const signResponseBody = await signResponse.text()
	expect(
		signResponse.ok(),
		`Sign API failed with status ${signResponse.status()}: ${signResponseBody}`,
	).toBeTruthy()
	await expect(page.getByText('This document is valid')).toBeVisible()
	await expect(page.getByText('Congratulations you have')).toBeVisible()
})
