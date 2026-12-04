/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import { login } from '../support/nc-login.ts'
import { configureOpenSsl, setSystemPolicy } from '../support/nc-provisioning.ts'
import { createMailpitClient, waitForEmailTo, extractSignLink } from '../support/mailpit.ts'
import { clickAddSigner } from '../support/request-signature.ts'
import { useRequestSignPolicyGuard } from '../support/system-policies.ts'

useRequestSignPolicyGuard()

/**
 * When an authenticated Nextcloud user visits a sign link that belongs to a
 * different email address, LibreSign must block the attempt with clear
 * authentication guidance instead of silently failing or allowing the wrong
 * user to sign.
 *
 * The admin is logged in as admin@email.tld but the email sign request is for
 * signer01@libresign.coop — they do NOT match, so the backend must render the
 * neutral authentication-required state and keep the signing UI unavailable.
 */
test('authenticated user sees authentication guidance when accessing another signer\'s email link', async ({ page }) => {
	test.setTimeout(90_000)

	await login(
		page.request,
		process.env.NEXTCLOUD_ADMIN_USER ?? 'admin',
		process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin',
	)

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
				{ name: 'email', enabled: true, requirement: 'required', signatureMethods: { clickToSign: { enabled: true } } },
			],
		}),
	)

	const mailpit = createMailpitClient()
	await mailpit.deleteMessages()

	await page.goto('./apps/libresign')
	await page.getByRole('button', { name: 'Upload from URL' }).click()
	await page.getByRole('textbox', { name: 'URL of a PDF file' }).fill('https://raw.githubusercontent.com/LibreSign/libresign/main/tests/php/fixtures/pdfs/small_valid.pdf')
	await page.getByRole('button', { name: 'Send' }).click()

	// Email signer — only the email method is active so there are no tabs in the Add signer dialog.
	await clickAddSigner(page)
	await page.getByPlaceholder('Email').fill('signer01@libresign.coop')
	await page.getByRole('option', { name: 'signer01@libresign.coop' }).click()
	await page.getByRole('textbox', { name: 'Signer name' }).fill('Signer 01')
	await page.getByRole('button', { name: 'Save' }).click()

	await page.getByRole('button', { name: 'Request signatures' }).click()
	await page.getByRole('button', { name: 'Send' }).click()

	// Retrieve the sign link from the notification email sent to the signer.
	// The admin is intentionally NOT logged out — this simulates the wrong-session scenario.
	const email = await waitForEmailTo(mailpit, 'signer01@libresign.coop', 'LibreSign: A document is ready for your signature', {
		timeout: 60_000,
	})
	const signLink = extractSignLink(email.Text)
	if (!signLink) {
		throw new Error('Sign link not found in email')
	}

	// Admin is still logged in (admin@email.tld) but navigates to a link
	// that belongs to signer01@libresign.coop — the emails do NOT match.
	// The identity check runs on page load; the "Sign the document." button is
	// never rendered — the authentication-required guidance is shown directly.
	await page.goto(signLink)

	// Backend must keep blocking the flow via ACTION_DO_NOTHING while explaining
	// how to continue safely without exposing either account identity.
	await expect(page.getByText('Authentication required')).toBeVisible()
	await expect(page.getByText('The current authenticated session cannot be used to sign this document.')).toBeVisible()
	await expect(page.getByText('To continue, sign out from the current account and open the signing link again, or open the signing link in a browser session where this account is not active.')).toBeVisible()
	await expect(page.getByRole('button', { name: 'Sign the document.' })).toHaveCount(0)
})
