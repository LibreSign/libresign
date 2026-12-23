/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect } from '@playwright/test'

export async function drawSignature(page: Page) {
	const editor = page.getByRole('dialog', { name: 'Customize your signatures' })
	const canvas = editor.locator('canvas').first()
	await expect(canvas).toBeVisible()
	const area = await canvas.boundingBox()
	expect(area, 'the drawing area is on the screen').not.toBeNull()
	const middle = area!.y + area!.height / 2
	await page.mouse.move(area!.x + area!.width * 0.2, middle)
	await page.mouse.down()
	await page.mouse.move(area!.x + area!.width * 0.8, middle)
	await page.mouse.up()
	await editor.getByRole('button', { name: 'Save' }).click()
	await page.getByLabel('Confirm your signature').getByRole('button', { name: 'Save' }).click()
	await expect(page.getByLabel('Confirm your signature')).toBeHidden()
}

export const visibleStampPolicy = JSON.stringify({
	template: '{{SignerCommonName}}',
	template_font_size: 9.8,
	signature_font_size: 20,
	signature_width: 350,
	signature_height: 100,
	render_mode: 'default',
	background_type: 'default',
})

export async function requestWithVisibleSignature(request: APIRequestContext, signer: Record<string, unknown>, pdfBase64: string): Promise<void> {
	const send = async (method: 'POST' | 'PATCH', data: Record<string, unknown>) => {
		const response = await request.fetch('./ocs/v2.php/apps/libresign/api/v1/request-signature', {
			method,
			headers: { 'OCS-ApiRequest': 'true', Accept: 'application/json' },
			data,
		})
		expect(response.ok(), await response.text()).toBeTruthy()
		return (await response.json() as { ocs: { data: { id: number, uuid: string, signers: Array<{ signRequestId: number }> } } }).ocs.data
	}
	const draft = await send('POST', {
		name: `external-signing-visible-${Date.now()}.pdf`,
		status: 0,
		file: { name: 'external-signing-visible.pdf', base64: pdfBase64 },
		signers: [signer],
	})
	await send('PATCH', {
		uuid: draft.uuid,
		status: 1,
		signers: [signer],
		visibleElements: [{
			type: 'signature',
			fileId: draft.id,
			signRequestId: draft.signers[0].signRequestId,
			coordinates: { page: 1, left: 32, top: 48, width: 180, height: 64 },
		}],
	})
}
