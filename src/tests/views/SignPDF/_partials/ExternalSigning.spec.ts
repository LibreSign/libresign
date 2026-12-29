/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type * as externalSigningModule from '../../../../services/externalSigning.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ExternalSigning from '../../../../views/SignPDF/_partials/ExternalSigning.vue'
import {
	continueExternalSigning,
	discoverExternalSigning,
	startExternalSigning,
	statusExternalSigning,
} from '../../../../services/externalSigning.ts'

vi.mock('../../../../services/externalSigning.ts', async (importOriginal) => ({
	...await importOriginal<typeof externalSigningModule>(),
	continueExternalSigning: vi.fn(),
	discoverExternalSigning: vi.fn(),
	startExternalSigning: vi.fn(),
	statusExternalSigning: vi.fn(),
}))

const discover = vi.mocked(discoverExternalSigning)
const start = vi.mocked(startExternalSigning)
const proceed = vi.mocked(continueExternalSigning)
const status = vi.mocked(statusExternalSigning)

const identity = { uuid: 'sign-request-uuid', method: 'clickToSign', identifyValue: 'signer', token: '' }
const laboratory = { id: 'laboratory', name: 'CSC laboratory', driverId: 'csc-v1', personalAuthorization: false }
const qualified = { id: 'qualified', name: 'Qualified provider', driverId: 'csc-v1', personalAuthorization: true }
const credential = {
	id: 'credential-1',
	certificateSha256: 'ab'.repeat(32),
	subject: 'CN=Synthetic Signer',
	keyType: 'rsa' as const,
	validTo: '2099-03-04T00:00:00+00:00',
}
const otherCredential = { ...credential, id: 'credential-2', subject: 'CN=Second Signer', certificateSha256: 'cd'.repeat(32) }

function session(state: string, id = 'session-1') {
	return {
		id,
		status: state,
		revision: 1,
		integrationId: laboratory.id,
		credentialId: credential.id,
		certificateSha256: credential.certificateSha256,
		expiresAt: '2099-01-01T00:00:00+00:00',
	}
}

const firstAttempt = '01'.repeat(16)

function httpError(statusCode: number, error = '') {
	return Object.assign(new Error('request failed'), { response: { status: statusCode, data: { ocs: { data: { error } } } } })
}

function offering(integrations: typeof laboratory[], credentials: typeof credential[] = [credential]) {
	discover.mockImplementation(async (_identity, integrationId) => integrationId
		? { integrations: [], credentials }
		: { integrations, credentials: [] })
}

function buttonNamed(wrapper: VueWrapper, label: string) {
	return wrapper.findAll('button').find((button) => button.text().trim() === label)
}

describe('ExternalSigning.vue', () => {
	let wrapper: VueWrapper | undefined
	let attempts = 0

	beforeEach(() => {
		vi.resetAllMocks()
		status.mockResolvedValue(null)
		attempts = 0
		vi.stubGlobal('crypto', { getRandomValues: (bytes: Uint8Array) => bytes.fill(++attempts) })
	})

	afterEach(() => {
		wrapper?.unmount()
		wrapper = undefined
		vi.unstubAllGlobals()
	})

	async function render(active = true) {
		wrapper = mount(ExternalSigning, { props: { identity, active } })
		await flushPromises()
		return wrapper
	}

	it('restores the current session before offering integrations to the signer', async () => {
		offering([laboratory])

		await render(false)

		expect(status).toHaveBeenCalledExactlyOnceWith(identity)
		expect(discover).toHaveBeenCalledWith(identity)
		expect(wrapper!.emitted('offered')).toEqual([[true]])
		expect(wrapper!.text()).toBe('')
	})

	it.each([
		['no integration is offered', () => offering([])],
		['the backend denies external signing', () => discover.mockRejectedValue(httpError(403))],
		['external signing is unavailable', () => discover.mockRejectedValue(httpError(404))],
		['the backend denies reading the current session', () => status.mockRejectedValue(httpError(403))],
		['external signing is unavailable when reading the current session', () => status.mockRejectedValue(httpError(404))],
	])('offers nothing when %s', async (_case, arrange) => {
		arrange()

		await render(false)

		expect(wrapper!.emitted('offered')).toEqual([[false]])
	})

	it.each([
		['the connection fails', new Error('timeout')],
		['the server fails', httpError(500)],
	])('keeps the signer on this path until the status is read when %s while restoring', async (_case, failure) => {
		offering([laboratory])
		status.mockRejectedValueOnce(failure)
		await render()

		expect(wrapper!.emitted('offered')).toEqual([[true]])
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(buttonNamed(wrapper!, 'Continue to sign')!.attributes('disabled')).toBeUndefined()
	})

	it.each([
		['a service is offered', [laboratory]],
		['no service is offered', []],
	])('holds the signer until the status is read once the server says an external signature is pending and %s', async (_case, offered) => {
		offering(offered)
		await render(false)
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])

		await wrapper!.setProps({ heldBySubmission: true })
		await flushPromises()

		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([true])
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		await wrapper!.setProps({ active: true })
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()
	})

	it('keeps a hold raised while the first status read is still on its way', async () => {
		offering([laboratory])
		let answerStatus: (value: null) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		wrapper = mount(ExternalSigning, { props: { identity, active: true } })
		await flushPromises()

		await wrapper.setProps({ heldBySubmission: true })
		answerStatus(null)
		await flushPromises()

		expect(wrapper.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper, 'Check status')).toBeDefined()
		expect(wrapper.text()).not.toContain('Could not check the signature status')
	})

	it.each([
		['offers nothing', [], false],
		['still offers the service', [laboratory], true],
	])('%s once the status shows that nothing holds the signer anymore', async (_case, offered, stillOffered) => {
		offering(offered)
		await render(false)
		await wrapper!.setProps({ heldBySubmission: true, active: true })
		await flushPromises()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([stillOffered])
	})

	it('keeps a hold raised while a status check is still on its way', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		let answerStatus: (value: null) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(null)
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps a hold raised while the first load is still on its way and restores a session that does not hold the signer', async () => {
		offering([laboratory])
		let answerStatus: (value: ReturnType<typeof session>) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		wrapper = mount(ExternalSigning, { props: { identity, active: true } })
		await flushPromises()

		await wrapper.setProps({ heldBySubmission: true })
		answerStatus(session('ready_to_sign'))
		await flushPromises()

		expect(wrapper.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper, 'Check status')).toBeDefined()
	})

	it('keeps a hold raised while a status check is on its way after the status could not be read', async () => {
		offering([laboratory])
		status.mockRejectedValueOnce(httpError(500))
		await render()
		let answerStatus: (value: null) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(null)
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('reads the current session when the one held by this tab was replaced by another tab', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired', 'session-1'))
		await render()
		status.mockImplementation(async (_identity, reference) => reference
			? session('expired', 'session-1')
			: session('signing_pending', 'session-2'))
		await wrapper!.setProps({ heldBySubmission: true })

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(status).toHaveBeenLastCalledWith(identity)
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('keeps Check status while a hold raised during a status check has no session and no service to show', async () => {
		offering([])
		await render()
		let answerStatus: (value: null) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		await wrapper!.setProps({ heldBySubmission: true })
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: false })
		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(null)
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps Check status when a hold is raised while the signing services are listed again', async () => {
		offering([laboratory])
		status.mockRejectedValueOnce(httpError(500))
		await render()
		status.mockResolvedValueOnce(null)
		let answerDiscover: (value: { integrations: never[], credentials: never[] }) => void = () => {}
		discover.mockReturnValueOnce(new Promise((resolve) => {
			answerDiscover = resolve
		}))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		await wrapper!.setProps({ heldBySubmission: true })
		answerDiscover({ integrations: [], credentials: [] })
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('does not prepare again when a hold is raised while the same service is listed again', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(new Error('timeout'))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')?.trigger('click')
		await flushPromises()
		status.mockResolvedValueOnce(null)
		let answerDiscover: (value: { integrations: typeof laboratory[], credentials: typeof credential[] }) => void = () => {}
		discover.mockReturnValueOnce(new Promise((resolve) => {
			answerDiscover = resolve
		}))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		await wrapper!.setProps({ heldBySubmission: true })
		answerDiscover({ integrations: [laboratory], credentials: [credential] })
		await flushPromises()
		start.mockClear()
		await buttonNamed(wrapper!, 'Continue to sign')?.trigger('click')
		await flushPromises()

		expect(start).not.toHaveBeenCalled()
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	function delayStatus() {
		let answerStatus: (value: ReturnType<typeof session> | null) => void = () => {}
		status.mockReturnValueOnce(new Promise((resolve) => {
			answerStatus = resolve
		}))
		return (value: ReturnType<typeof session> | null) => answerStatus(value)
	}

	it('keeps a hold raised while an empty certificate list is being confirmed', async () => {
		offering([laboratory], [])
		status.mockResolvedValueOnce(null)
		const answerStatus = delayStatus()
		await render()

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(session('expired', 'session-2'))
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps a hold raised while an empty list of services is being confirmed', async () => {
		offering([])
		status.mockResolvedValueOnce(null)
		const answerStatus = delayStatus()
		await render()

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(null)
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it.each([
		['no session', () => null],
		['the attempt of another tab', () => session('expired', 'session-2')],
	])('keeps a hold raised while the status is read for another attempt and shows %s', async (_case, current) => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		const answerStatus = delayStatus()
		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(current())
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(start).not.toHaveBeenCalled()
	})

	it('keeps a hold raised while the missing services of another attempt are being confirmed', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		offering([])
		status.mockResolvedValueOnce(null)
		const answerStatus = delayStatus()
		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		await wrapper!.setProps({ heldBySubmission: true })
		answerStatus(session('expired', 'session-2'))
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('does not offer another attempt while the signer is still held', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		await wrapper!.setProps({ heldBySubmission: true })

		const another = buttonNamed(wrapper!, 'Start another attempt')
		await another?.trigger('click')
		await flushPromises()

		expect(another?.attributes('disabled')).toBeDefined()
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('keeps the signer on this path when the session could not be restored and no service is listed', async () => {
		status.mockRejectedValueOnce(new Error('timeout'))
		discover.mockRejectedValue(new Error('timeout'))

		await render()

		expect(wrapper!.emitted('offered')).toEqual([[true]])
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps a restored unresolved signature even when the signing services cannot be listed', async () => {
		status.mockResolvedValue(session('uncertain'))
		discover.mockRejectedValue(new Error('timeout'))

		await render()

		expect(wrapper!.emitted('offered')).toEqual([[true]])
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.text()).toContain('We could not confirm the result')
	})

	it('selects the only integration and credential and shows the certificate without secrets', async () => {
		offering([laboratory])

		await render()

		expect(discover).toHaveBeenCalledWith(identity, laboratory.id)
		const text = wrapper!.text()
		expect(text).toContain('CSC laboratory')
		expect(text).toContain('CN=Synthetic Signer')
		expect(text).toContain('Mar 4, 2099')
		expect(text).toContain('RSA')
		expect(text).toContain('ab'.repeat(32))
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
	})

	it('warns that a provider without personal authorization is experimental', async () => {
		offering([laboratory])

		await render()

		expect(wrapper!.find('[data-test="external-signing-limitation"]').text())
			.toBe('Experimental: this signing service does not ask you to authorize the signature yourself, so the signature does not prove your personal identity. Use it only for testing.')
	})

	it('keeps the experimental warning for a restored signature whose service is not listed', async () => {
		status.mockResolvedValue(session('ready_to_sign'))
		discover.mockRejectedValue(new Error('timeout'))

		await render()

		expect(wrapper!.find('[data-test="external-signing-limitation"]').exists()).toBe(true)
	})

	it('does not warn before the signer chooses one of several services', async () => {
		offering([laboratory, qualified])

		await render()

		expect(wrapper!.find('[data-test="external-signing-limitation"]').exists()).toBe(false)
	})

	it('does not warn when the provider authorizes the signer personally', async () => {
		offering([qualified])

		await render()

		expect(wrapper!.find('[data-test="external-signing-limitation"]').exists()).toBe(false)
	})

	it('loads the credentials of the integration the signer chooses', async () => {
		offering([laboratory, qualified], [credential, otherCredential])

		await render()
		expect(discover).toHaveBeenCalledTimes(1)

		await wrapper!.find('input[value="qualified"]').setValue(true)
		await flushPromises()

		expect(discover).toHaveBeenLastCalledWith(identity, qualified.id)
		expect(wrapper!.text()).toContain('CN=Second Signer')
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()

		await wrapper!.find('input[value="credential-2"]').setValue(true)

		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
	})

	it('explains when the chosen integration has no usable certificate', async () => {
		offering([laboratory], [])

		await render()

		expect(wrapper!.text()).toContain('This signing service has no certificate you can use for this document.')
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()
	})

	it('prepares on a server reached without HTTPS, where the browser has no random UUID', async () => {
		vi.stubGlobal('crypto', { getRandomValues: (bytes: Uint8Array) => bytes.fill(7) })
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(start).toHaveBeenCalledExactlyOnceWith(identity, laboratory.id, credential.id, '07'.repeat(16), [], '')
	})

	it('prepares once even when the signer clicks twice', async () => {
		offering([laboratory])
		let finishPreparation: (value: ReturnType<typeof session>) => void = () => {}
		start.mockReturnValue(new Promise((resolve) => {
			finishPreparation = resolve
		}))
		await render()

		const prepare = buttonNamed(wrapper!, 'Continue to sign')!
		await prepare.trigger('click')
		await prepare.trigger('click')
		finishPreparation(session('preparing'))
		await flushPromises()

		expect(start).toHaveBeenCalledExactlyOnceWith(identity, laboratory.id, credential.id, firstAttempt, [], '')
		expect(wrapper!.text()).toContain('Signature progress: Ready for you to sign')
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeDefined()
	})

	it('reuses the attempt after a lost preparation response', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(new Error('timeout')).mockResolvedValueOnce(session('preparing'))
		status.mockResolvedValueOnce(null).mockResolvedValueOnce(null)
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		expect(wrapper!.text()).toContain('We could not confirm whether the document is ready. Check its status before trying again.')
		expect(buttonNamed(wrapper!, 'Continue to sign')!.attributes('disabled')).toBeDefined()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		expect(status).toHaveBeenCalledWith(identity, { attemptId: firstAttempt })

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		expect(start).toHaveBeenLastCalledWith(identity, laboratory.id, credential.id, firstAttempt, [], '')
	})

	describe('with a visible signature', () => {
		const elements = [{ documentElementId: 31, profileNodeId: 42 }]
		const drawingLock = () => wrapper!.emitted('drawing-lock')?.at(-1)

		async function renderWithDrawing(props: { needsDrawing?: boolean, elements?: typeof elements, token?: string, method?: string } = {}) {
			const { token = '', method = identity.method, ...drawing } = props
			wrapper = mount(ExternalSigning, {
				props: { identity: { ...identity, method, token }, active: true, elements, ...drawing },
				slots: { drawing: '<p>Define your signature here</p>' },
			})
			await flushPromises()
			return wrapper
		}

		it('asks for the drawing before listing certificates', async () => {
			offering([laboratory])
			await renderWithDrawing({ needsDrawing: true, elements: [] })

			expect(wrapper!.text()).toContain('Define your signature here')
			expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()
			expect(discover).not.toHaveBeenCalledWith(expect.anything(), laboratory.id)

			await wrapper!.setProps({ needsDrawing: false, elements })
			await flushPromises()

			expect(wrapper!.text()).not.toContain('Define your signature here')
			expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
		})

		it('asks for the drawing before the verification code', async () => {
			await renderWithDrawing({ needsDrawing: true, elements: [], method: 'emailToken' })

			expect(wrapper!.text()).toContain('Define your signature here')
			expect(wrapper!.text()).not.toContain('First confirm your identity with the code we send you.')

			await wrapper!.setProps({ needsDrawing: false, elements })

			expect(wrapper!.text()).toContain('First confirm your identity with the code we send you.')
		})

		it('does not ask for a drawing when a prepared signature is restored', async () => {
			offering([laboratory])
			status.mockResolvedValue(session('preparing'))
			await renderWithDrawing({ needsDrawing: true, elements: [] })

			expect(wrapper!.text()).not.toContain('Define your signature here')
			expect(buttonNamed(wrapper!, 'Sign this document')).toBeDefined()
		})

		it('prepares with the drawing of the signer and locks it afterwards', async () => {
			offering([laboratory])
			start.mockResolvedValue(session('preparing'))
			await renderWithDrawing()
			expect(drawingLock()).toEqual([false])

			await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
			expect(drawingLock()).toEqual([true])
			await flushPromises()

			expect(start).toHaveBeenCalledExactlyOnceWith(identity, laboratory.id, credential.id, firstAttempt, elements, '')
			expect(drawingLock()).toEqual([true])
		})

		it.each(['expired', 'rejected'])('lets the signer change the drawing after a %s attempt', async (state) => {
			offering([laboratory])
			status.mockResolvedValue(session(state))
			await renderWithDrawing()

			expect(drawingLock()).toEqual([false])
		})

		it('keeps the drawing locked while the result of the preparation is unknown', async () => {
			offering([laboratory])
			start.mockRejectedValue(new Error('timeout'))
			await renderWithDrawing()

			await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
			await flushPromises()

			expect(drawingLock()).toEqual([true])
		})

		it.each([
			['external_signing_preparation_too_large', 'This document and your signature image are too large together. Use a simpler signature image or ask the sender for a smaller PDF. Nothing was signed.'],
			['external_signing_visible_signature_missing', 'Your signature image could not be read. Edit your signature and try again. Nothing was signed.'],
			['external_signing_stamp_text_unsupported', 'The visible signature cannot show some characters of your name. Contact the person who sent the document. Nothing was signed.'],
			['external_signing_visible_signature_outdated', 'The place of your visible signature in this document has changed. Reload the page and try again. Nothing was signed.'],
			['external_signing_stamp_unusable', 'The visible signature could not be created. Contact the person who sent the document. Nothing was signed.'],
		])('explains %s and lets the signer try again', async (error, message) => {
			offering([laboratory])
			start.mockRejectedValue(httpError(400, error))
			await renderWithDrawing()

			await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
			await flushPromises()

			expect(wrapper!.text()).toContain(message)
			expect(drawingLock()).toEqual([false])
			expect(buttonNamed(wrapper!, 'Continue to sign')!.attributes('disabled')).toBeUndefined()
		})
	})

	it('asks to reload the page when a field was placed after it was opened', async () => {
		offering([laboratory])
		start.mockRejectedValue(httpError(400, 'external_signing_visible_signature_missing'))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('The place of your visible signature in this document has changed. Reload the page and try again. Nothing was signed.')
	})

	it('reports a document too large for external signing', async () => {
		offering([laboratory])
		start.mockRejectedValue(httpError(400, 'external_signing_preparation_too_large'))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('This document is too large for this signing service. Ask the sender for a smaller PDF.')
	})

	it.each([
		[503, 'external_signing_timestamp_not_ready', 'The date and time service required for this document is not available. Try again later. Nothing was signed.'],
		[400, 'external_signing_timestamp_unsupported', 'This document cannot receive the required date and time stamp. Ask the sender for another PDF. Nothing was signed.'],
		[400, 'external_signing_footer_failed', 'The footer of this document could not be created. Contact the person who sent the document. Nothing was signed.'],
	])('explains a %s %s before anything is signed', async (code, error, message) => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(code, error)).mockResolvedValue(session('preparing'))
		proceed.mockRejectedValue(httpError(code, error))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		expect(wrapper!.text()).toContain(message)

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain(message)
		expect(buttonNamed(wrapper!, 'Sign this document')!.attributes('disabled')).toBeUndefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
	})

	it.each([
		['Continue to sign', (answer: Promise<never>) => start.mockReturnValueOnce(answer), null],
		['Sign this document', (answer: Promise<never>) => proceed.mockReturnValueOnce(answer), session('preparing')],
	])('keeps a hold raised while "%s" is refused for the timestamp', async (button, answerWith, restored) => {
		offering([laboratory])
		status.mockResolvedValueOnce(restored)
		let refuse: (error: unknown) => void = () => {}
		answerWith(new Promise<never>((_resolve, reject) => {
			refuse = reject
		}))
		await render()
		await buttonNamed(wrapper!, button)!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: true })
		refuse(httpError(503, 'external_signing_timestamp_not_ready'))
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('signs the prepared document and announces the published signature', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockResolvedValue({
			session: session('completed'),
			publication: { status: 'completed', sessionId: 'session-1', signedNodeId: 9, signedHash: 'ff'.repeat(32) },
		})
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(proceed).toHaveBeenCalledExactlyOnceWith(identity, 'session-1')
		expect(wrapper!.text()).toContain('Document signed successfully')
		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: 'sign-request-uuid' }]])
	})

	it('keeps the received signature and finishes later when the timestamp service does not answer', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockRejectedValueOnce(httpError(503, 'external_signing_timestamp_unavailable'))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('Your signature was received, but the date and time service is not responding. Try again in a few minutes. You do not need to sign again.')
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])

		proceed.mockResolvedValue({
			session: session('completed'),
			publication: { status: 'completed', sessionId: 'session-1', signedNodeId: 9, signedHash: 'ff'.repeat(32) },
		})
		await buttonNamed(wrapper!, 'Finish signing')!.trigger('click')
		await flushPromises()

		expect(proceed).toHaveBeenLastCalledWith(identity, 'session-1')
		expect(wrapper!.text()).not.toContain('is not responding')
		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: 'sign-request-uuid' }]])
	})

	it.each(['signature_received', 'completing'])('offers to finish instead of signing again from %s', async (state) => {
		offering([laboratory])
		status.mockResolvedValue(session(state))

		await render()

		expect(buttonNamed(wrapper!, 'Finish signing')).toBeDefined()
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
	})

	it('never submits again after an uncertain result and keeps the signer on this path', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockResolvedValue({ session: session('uncertain'), publication: null })
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('We could not confirm whether this document was signed. Do not sign it again.')
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])

		status.mockResolvedValue(session('uncertain'))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(status).toHaveBeenLastCalledWith(identity, { sessionId: 'session-1' })
		expect(proceed).toHaveBeenCalledTimes(1)
	})

	it('restores an uncertain session after a reload without offering a new signature', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('uncertain'))

		await render(false)

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.emitted('offered')).toEqual([[true]])
		await wrapper!.setProps({ active: true })
		expect(wrapper!.text()).toContain('We could not confirm the result')
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
	})

	it('resumes a restored preparation with the same session', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('ready_to_sign', 'session-9'))
		proceed.mockResolvedValue({ session: session('signing_pending', 'session-9'), publication: null })

		await render()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(proceed).toHaveBeenCalledExactlyOnceWith(identity, 'session-9')
		expect(wrapper!.text()).toContain('Your signing service is processing the document.')
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
	})

	it('requires a status check after a lost signing response', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockRejectedValue(new Error('timeout'))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('We could not confirm whether the document was signed. Check its status before trying again.')
		expect(buttonNamed(wrapper!, 'Sign this document')!.attributes('disabled')).toBeDefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('lets the signer try again when the signing service was unavailable and nothing was sent', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockRejectedValueOnce(httpError(503, 'external_signing_provider_unavailable'))
		proceed.mockResolvedValueOnce({ session: session('completed'), publication: null })
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('The document was not signed because the signing service is not responding. Try again in a few minutes.')
		expect(wrapper!.text()).not.toContain('We could not confirm whether the document was signed.')
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(buttonNamed(wrapper!, 'Sign this document')!.attributes('disabled')).toBeUndefined()

		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(proceed).toHaveBeenCalledTimes(2)
		expect(proceed).toHaveBeenLastCalledWith(identity, 'session-1')
		expect(wrapper!.text()).not.toContain('The document was not signed')
	})

	it.each([
		['an error', () => proceed.mockRejectedValueOnce(httpError(503, 'external_signing_provider_unavailable')), 'The document was not signed because the signing service is not responding.'],
		['the guidance of an uncertain signature', () => proceed.mockResolvedValueOnce({ session: session('uncertain'), publication: null }), 'We could not confirm whether this document was signed.'],
	])('brings %s into view when it appears', async (_message, answer, expectedText) => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		answer()
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		const scrollIntoView = vi.spyOn(Element.prototype, 'scrollIntoView')

		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		const card = wrapper!.findAllComponents(NcNoteCard).find((card) => card.text().includes(expectedText))
		expect(card).toBeDefined()
		expect(scrollIntoView.mock.contexts.at(-1)).toBe(card!.element)
	})

	it.each([
		['the external signing section', { active: false }],
		['the sidebar', { sidebarHidden: true }],
	])('defers scrolling to an error until %s is shown', async (_label, hidden) => {
		status.mockRejectedValueOnce(httpError(429))
		const scrollIntoView = vi.spyOn(Element.prototype, 'scrollIntoView')
		wrapper = mount(ExternalSigning, { props: { identity, active: true, ...hidden } })
		await flushPromises()
		expect(scrollIntoView).not.toHaveBeenCalled()

		await wrapper.setProps({ active: true, sidebarHidden: false })

		expect(scrollIntoView.mock.contexts.at(-1)).toBe(wrapper.get('[role="alert"]').element)
	})

	it('keeps the page from moving sideways while scrolling to a message', async () => {
		status.mockRejectedValueOnce(httpError(429))
		wrapper = mount(ExternalSigning, { props: { identity, active: true, sidebarHidden: true } })
		await flushPromises()
		const page = wrapper.element as HTMLElement
		Object.defineProperty(page, 'scrollLeft', { configurable: true, writable: true, value: 0 })
		const scrollIntoView = vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(() => {
			page.scrollLeft = 336
		})

		await wrapper.setProps({ sidebarHidden: false })

		expect(scrollIntoView).toHaveBeenCalledWith({ block: 'nearest', behavior: 'instant' })
		expect(page.scrollLeft).toBe(0)
	})

	it('keeps a hold raised while the signing service was unavailable', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('preparing'))
		let refuse: (error: unknown) => void = () => {}
		proceed.mockReturnValueOnce(new Promise<never>((_resolve, reject) => {
			refuse = reject
		}))
		await render()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')

		await wrapper!.setProps({ heldBySubmission: true })
		refuse(httpError(503, 'external_signing_provider_unavailable'))
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('still requires a status check when a 503 does not tell that nothing was sent', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('preparing'))
		proceed.mockRejectedValue(httpError(503))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('We could not confirm whether the document was signed. Check its status before trying again.')
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it.each([
		['interaction_required', 'Your signing service needs an action from you.'],
		['authorization_pending', 'If your signing service asks for approval, complete it there.'],
		['failed', 'Could not complete the signature'],
	])('explains the %s state', async (state, message) => {
		offering([laboratory])
		status.mockResolvedValue(session(state))

		await render()

		expect(wrapper!.text()).toContain(message)
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
	})

	it.each(['expired', 'rejected'])('starts a new attempt after a %s session', async (state) => {
		offering([laboratory])
		status.mockResolvedValue(session(state))
		start.mockResolvedValue(session('preparing', 'session-2'))
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(start).toHaveBeenCalledExactlyOnceWith(identity, laboratory.id, credential.id, firstAttempt, [], '')
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
	})

	it('starts the new attempt on a service that is still offered', async () => {
		offering([qualified])
		status.mockResolvedValue(session('expired'))
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(discover).toHaveBeenLastCalledWith(identity, qualified.id)
		expect(wrapper!.text()).toContain('Signing service: Qualified provider')
	})

	it('asks for a service again when the previous one is no longer offered among several', async () => {
		const another = { ...qualified, id: 'another', name: 'Another provider' }
		offering([qualified, another])
		status.mockResolvedValue(session('expired'))
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(discover).not.toHaveBeenCalledWith(identity, laboratory.id)
		expect(wrapper!.text()).toContain('Choose a signing service')
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeUndefined()
	})

	it('lists the signing services again for a new attempt when they could not be listed before', async () => {
		status.mockResolvedValue(session('expired'))
		offering([laboratory])
		discover.mockRejectedValueOnce(new Error('timeout'))
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(discover).toHaveBeenLastCalledWith(identity, laboratory.id)
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
	})

	it('shows the signature another tab prepared when this tab was refused', async () => {
		offering([laboratory])
		start.mockRejectedValue(httpError(409))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockImplementation(async (_identity, reference) => reference ? null : session('ready_to_sign', 'session-other-tab'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(status).toHaveBeenCalledWith(identity, { attemptId: firstAttempt })
		expect(status).toHaveBeenLastCalledWith(identity)
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeDefined()
	})

	it('reads the current session when the failed one was released by the backend', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('failed'))
		await render()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		status.mockImplementation(async (_identity, reference) => reference ? session('failed') : null)

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(status).toHaveBeenLastCalledWith(identity)
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
	})

	it('keeps the failed session locked while the backend still holds the signer', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('failed'))
		await render()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('lists the signing services again after the status check when they could not be listed', async () => {
		status.mockRejectedValueOnce(new Error('timeout'))
		discover.mockRejectedValueOnce(new Error('timeout'))
		await render()
		offering([laboratory])

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(discover).toHaveBeenCalledWith(identity)
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
	})

	it('keeps a retry action when the services cannot be listed for another attempt', async () => {
		status.mockResolvedValue(session('expired'))
		offering([laboratory])
		discover.mockRejectedValueOnce(new Error('timeout'))
		await render()
		discover.mockRejectedValue(new Error('timeout'))

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('does not keep a status action when nothing is offered for another attempt', async () => {
		status.mockResolvedValue(session('expired'))
		offering([])
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([false])
		expect(buttonNamed(wrapper!, 'Check status')).toBeUndefined()
	})

	it('reads the current session when an unresolved session was failed and released meanwhile', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('uncertain'))
		await render()
		status.mockImplementation(async (_identity, reference) => reference ? session('failed') : null)

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
		expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
	})

	it('prepares with a new attempt after the failed session was released', async () => {
		offering([laboratory])
		start.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockImplementation(async (_identity, reference) => reference ? session('failed') : null)
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		start.mockResolvedValueOnce(session('ready_to_sign', 'session-2'))

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(start.mock.calls[1][3]).not.toBe(start.mock.calls[0][3])
	})

	it('keeps the signer locked and does not list services when the status cannot be read again', async () => {
		status.mockRejectedValue(new Error('timeout'))
		discover.mockRejectedValueOnce(new Error('timeout'))
		await render()
		offering([laboratory])
		discover.mockClear()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(discover).not.toHaveBeenCalled()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('lets the signer choose among several services for another attempt without an extra status check', async () => {
		status.mockResolvedValue(session('expired'))
		offering([{ ...laboratory, id: 'one' }, { ...laboratory, id: 'two' }])
		await render()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()
		await wrapper!.find('input[value="two"]').setValue(true)
		await flushPromises()

		expect(buttonNamed(wrapper!, 'Continue to sign')!.attributes('disabled')).toBeUndefined()
	})

	it('drops the certificate of the previous service when another one is adopted from a session', async () => {
		const other = { ...laboratory, id: 'other', name: 'Other service' }
		discover.mockImplementation(async (_identity, integrationId) => integrationId
			? { integrations: [], credentials: integrationId === 'other' ? [otherCredential] : [credential] }
			: { integrations: [laboratory, other], credentials: [] })
		await render()
		await wrapper!.find(`input[value="${laboratory.id}"]`).setValue(true)
		await flushPromises()
		start.mockRejectedValueOnce(httpError(409))
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockResolvedValueOnce({ ...session('ready_to_sign', 'session-other-tab'), integrationId: 'other' })
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		status.mockImplementation(async (_identity, reference) => reference ? session('failed', 'session-other-tab') : null)

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain(otherCredential.subject)
		expect(wrapper!.text()).not.toContain(credential.subject)
	})

	it('lists the services again on a status check without session so a withdrawn one is not offered', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(403))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		offering([qualified])
		discover.mockClear()

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(discover).toHaveBeenCalledWith(identity)
		expect(discover).toHaveBeenLastCalledWith(identity, qualified.id)
	})

	it('lists the services again before another attempt so a replaced one is not used', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('expired'))
		await render()
		offering([qualified])
		discover.mockClear()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(discover).toHaveBeenNthCalledWith(1, identity)
		expect(discover).toHaveBeenLastCalledWith(identity, qualified.id)
		expect(discover).not.toHaveBeenCalledWith(identity, laboratory.id)
	})

	it('reloads the certificates of the same service on a status check without session', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(400))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		offering([laboratory], [otherCredential])

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('CN=Second Signer')
		expect(wrapper!.text()).not.toContain(credential.subject)
	})

	it('does not offer the held service again when it could not be listed on a status check', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(403))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		discover.mockRejectedValue(new Error('timeout'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect((buttonNamed(wrapper!, 'Continue to sign')?.element as HTMLButtonElement | undefined)?.disabled ?? true).toBe(true)
		expect(wrapper!.text()).toContain('Could not load your certificates')
	})

	it.each(['expired', 'rejected'])('follows the session another tab started after a %s one on a status check', async (state) => {
		offering([laboratory])
		status.mockResolvedValue(session(state))
		await render()
		status.mockImplementation(async (_identity, reference) => reference ? session(state) : session('signing_pending', 'session-2'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('Your signature is being processed')
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('announces the signature that another tab completed after an expired session', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('expired'))
		await render()
		status.mockImplementation(async (_identity, reference) => reference ? session('expired') : session('completed', 'session-2'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
	})

	it('stays locked when the session read by reference expired and the current one cannot be read', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return session('expired')
			}
			throw new Error('timeout')
		})

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
	})

	it('follows a signature another tab completed while the services were being listed for another attempt', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		offering([])
		status.mockResolvedValueOnce(null).mockResolvedValueOnce(session('completed', 'session-2'))

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
		expect(wrapper!.emitted('offered')?.some((args) => args[0] === false)).toBe(false)
	})

	it.each([
		['a service is offered', () => offering([laboratory])],
		['nothing is offered', () => offering([])],
	])('releases the lock of an unread status once another attempt starts and %s', async (_name, offer) => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return session('expired')
			}
			throw new Error('timeout')
		})
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		status.mockResolvedValue(null)
		offer()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
	})

	it('stays locked when the session read by reference failed and the current one cannot be read', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return session('failed')
			}
			throw new Error('timeout')
		})

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
	})

	it('follows a signature another tab completed while the services were listed after a status check', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(403))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		offering([])
		status.mockResolvedValueOnce(null).mockResolvedValueOnce(null).mockResolvedValueOnce(session('completed', 'session-2'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
		expect(wrapper!.emitted('offered')?.some((args) => args[0] === false)).toBe(false)
	})

	it('drops the certificates of the ended attempt when nothing is offered and the status cannot be read', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('ready_to_sign'))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockResolvedValue(session('expired'))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		offering([])
		status.mockReset()
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('timeout'))

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).not.toContain(credential.subject)
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('follows a signature another tab completed between the first status read and the listing', async () => {
		offering([])
		status.mockResolvedValueOnce(null).mockResolvedValueOnce(session('completed', 'session-2'))

		await render()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
		expect(wrapper!.emitted('offered')?.some((args) => args[0] === false)).toBe(false)
	})

	it('locks the signer when nothing is offered and the status cannot be read again', async () => {
		offering([])
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('timeout'))

		await render()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('stays locked when the attempt lookup finds nothing and the current session cannot be read', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(409))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return null
			}
			throw new Error('timeout')
		})

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
	})

	it('follows a signature another tab completed before the certificates were requested', async () => {
		offering([laboratory], [])
		status.mockResolvedValueOnce(null).mockResolvedValueOnce(session('completed', 'session-2'))

		await render()

		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
		expect(wrapper!.text()).not.toContain('no certificate you can use')
	})

	it('keeps a status action when the signer has no certificate and the status cannot be read', async () => {
		offering([laboratory], [])
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('timeout'))

		await render()

		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect(wrapper!.text()).not.toContain('no certificate you can use')
		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
	})

	it('does not claim a missing certificate while the status is checked again', async () => {
		offering([laboratory], [])
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(new Error('timeout'))
		await render()
		status.mockResolvedValue(null)
		discover.mockImplementation((_identity, integrationId) => integrationId
			? Promise.resolve({ integrations: [], credentials: [] })
			: new Promise(() => {}))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).not.toContain('no certificate you can use')
	})

	it('locks the signer when the first status read of a held session fails', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockRejectedValue(new Error('timeout'))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		expect((buttonNamed(wrapper!, 'Sign this document')?.element as HTMLButtonElement | undefined)?.disabled).toBe(true)
		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
	})

	it('does not lock the signer when the status is not available at all', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockRejectedValue(httpError(404))

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(wrapper!.text()).toContain('not available right now')
	})

	it.each([403, 409])('offers a status check when the certificates request answers %s', async (statusCode) => {
		discover.mockImplementation(async (_identity, integrationId) => {
			if (integrationId) {
				throw httpError(statusCode)
			}
			return { integrations: [laboratory], credentials: [] }
		})

		await render()

		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('lets the signer choose another service after one keeps answering 409 for its certificates', async () => {
		const broken = { ...laboratory, id: 'broken', name: 'Broken provider' }
		discover.mockImplementation(async (_identity, integrationId) => {
			if (integrationId === 'broken') {
				throw httpError(409)
			}
			return integrationId
				? { integrations: [], credentials: [credential] }
				: { integrations: [broken, qualified], credentials: [] }
		})
		await render()
		await wrapper!.find('input[value="broken"]').setValue(true)
		await flushPromises()
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		const radio = wrapper!.find('input[value="qualified"]')
		expect((radio.element as HTMLInputElement).disabled).toBe(false)
		await radio.setValue(true)
		await flushPromises()

		expect(wrapper!.text()).toContain(credential.subject)
	})

	it('does not lock the signer when the late status read is refused', async () => {
		offering([])
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(httpError(404))

		await render()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(wrapper!.emitted('offered')?.at(-1)).toEqual([false])
	})

	it('does not lock the signer nor claim a missing certificate when the status is refused', async () => {
		offering([laboratory], [])
		status.mockResolvedValueOnce(null).mockRejectedValueOnce(httpError(404))

		await render()

		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
		expect(wrapper!.text()).not.toContain('no certificate you can use')
		expect(wrapper!.text()).toContain('not available right now')
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps the status action when the path is toggled while a status check runs', async () => {
		discover.mockImplementation(async (_identity, integrationId) => {
			if (integrationId) {
				throw httpError(409)
			}
			return { integrations: [laboratory], credentials: [] }
		})
		await render()
		let refuse: (error: unknown) => void = () => {}
		status.mockImplementation(() => new Promise((_resolve, reject) => {
			refuse = reject
		}))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await wrapper!.setProps({ active: false })
		await wrapper!.setProps({ active: true })
		refuse(httpError(404))
		await flushPromises()

		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('applies the expiry already read when the current session read is refused', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('ready_to_sign'))
		await render()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return session('expired')
			}
			throw httpError(404)
		})

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('Your signing session expired')
		expect(buttonNamed(wrapper!, 'Sign this document')).toBeUndefined()
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
	})

	it('drops the certificates of the ended attempt when the services cannot be listed for another attempt', async () => {
		offering([laboratory])
		start.mockResolvedValue(session('ready_to_sign'))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockResolvedValue(session('expired'))
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()
		status.mockReset()
		status.mockResolvedValue(null)
		discover.mockRejectedValue(new Error('timeout'))

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).not.toContain(credential.subject)
		expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
	})

	it('keeps the rate limit message when the current session cannot be read', async () => {
		offering([laboratory])
		start.mockRejectedValueOnce(httpError(409))
		await render()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		status.mockImplementation(async (_identity, reference) => {
			if (reference) {
				return null
			}
			throw httpError(429)
		})

		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('Too many attempts. Try again later.')
		expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
	})

	it('keeps the expired session when no other one replaced it', async () => {
		offering([laboratory])
		status.mockResolvedValueOnce(session('expired'))
		await render()
		status.mockImplementation(async (_identity, reference) => reference ? session('expired') : null)
		await buttonNamed(wrapper!, 'Check status')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('Your signing session expired')
		expect(buttonNamed(wrapper!, 'Start another attempt')).toBeDefined()
	})

	it('follows the session another tab completed instead of listing services for another attempt', async () => {
		offering([laboratory])
		status.mockResolvedValue(session('expired'))
		await render()
		status.mockResolvedValue(session('completed', 'session-2'))
		discover.mockClear()

		await buttonNamed(wrapper!, 'Start another attempt')!.trigger('click')
		await flushPromises()

		expect(discover).not.toHaveBeenCalled()
		expect(wrapper!.emitted('signed')).toEqual([[{ signRequestUuid: identity.uuid }]])
		expect(wrapper!.emitted('offered')?.at(-1)).not.toEqual([false])
	})

	it('does not offer to load certificates while the signature status is unknown', async () => {
		offering([laboratory])
		status.mockRejectedValueOnce(new Error('timeout'))
		await render()

		expect(wrapper!.text()).toContain('Could not check the signature status. Try again.')
		expect(buttonNamed(wrapper!, 'Try loading certificates again')).toBeUndefined()
	})

	it('does not change the signing service while the status must be checked', async () => {
		offering([laboratory, qualified])
		start.mockRejectedValueOnce(httpError(409))
		await render()
		await wrapper!.find('input[value="laboratory"]').setValue(true)
		await flushPromises()
		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()
		discover.mockClear()

		const radio = wrapper!.find('input[value="qualified"]')
		expect((radio.element as HTMLInputElement).disabled).toBe(true)
		await radio.setValue(true)
		await flushPromises()

		expect(discover).not.toHaveBeenCalled()
		expect(wrapper!.text()).toContain('Check its status')
	})

	it('asks the signer to check the status when the request changed', async () => {
		offering([laboratory])
		start.mockRejectedValue(httpError(409))
		await render()

		await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
		await flushPromises()

		expect(wrapper!.text()).toContain('This document or signing request has changed. Check its status before continuing.')
	})

	describe('for a signer who confirms their identity with a code', () => {
		const withoutCode = { uuid: 'sign-request-uuid', method: 'emailToken', identifyValue: 'signer@example.com', token: '' }
		const withCode = { ...withoutCode, token: '123456' }
		const withNewCode = { ...withoutCode, token: '654321' }
		const invalidCode = () => httpError(403, 'external_signing_invalid_code')

		async function renderForCode(props: { identity?: typeof withoutCode, heldBySubmission?: boolean } = {}) {
			wrapper = mount(ExternalSigning, { props: { identity: withoutCode, active: true, ...props } })
			await flushPromises()
			return wrapper
		}

		it('asks for the code before calling the server', async () => {
			await renderForCode()

			expect(status).not.toHaveBeenCalled()
			expect(discover).not.toHaveBeenCalled()
			expect(wrapper!.text()).toContain('First confirm your identity with the code we send you.')
			expect(wrapper!.text()).toContain('The code only confirms to LibreSign that you are the signer. It does not authorize the signing service.')

			await buttonNamed(wrapper!, 'Confirm your identity')!.trigger('click')

			expect(wrapper!.emitted('code-required')).toEqual([[]])
		})

		it('loads the signing services once the code is confirmed', async () => {
			offering([laboratory])
			await renderForCode()

			await wrapper!.setProps({ identity: withCode })
			await flushPromises()

			expect(status).toHaveBeenCalledExactlyOnceWith(withCode)
			expect(discover).toHaveBeenCalledWith(withCode)
			expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
		})

		it('keeps a signer held by a submitted signature on this path until the code is confirmed', async () => {
			await renderForCode({ heldBySubmission: true })

			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
			expect(wrapper!.text()).toContain('You have a signature in progress at a signing service. Confirm your identity to check its status.')
			expect(buttonNamed(wrapper!, 'Check status')).toBeUndefined()
		})

		it('restores the held signature once the code is confirmed', async () => {
			offering([laboratory])
			status.mockResolvedValue(session('uncertain'))
			await renderForCode({ heldBySubmission: true })

			await wrapper!.setProps({ identity: withCode })
			await flushPromises()

			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
			expect(wrapper!.text()).toContain('We could not confirm the result')
		})

		it('never releases a held signer while the signing services are still loading', async () => {
			let finishDiscovery: (value: { integrations: typeof laboratory[], credentials: never[] }) => void = () => {}
			discover.mockReturnValue(new Promise((resolve) => {
				finishDiscovery = resolve
			}))
			status.mockResolvedValue(session('uncertain'))
			await renderForCode({ heldBySubmission: true })

			await wrapper!.setProps({ identity: withCode })
			await flushPromises()

			expect(wrapper!.emitted('submission-lock')?.some(([locked]) => locked === false)).toBe(false)

			finishDiscovery({ integrations: [laboratory], credentials: [] })
			await flushPromises()

			expect(wrapper!.emitted('submission-lock')?.some(([locked]) => locked === false)).toBe(false)
			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
		})

		it('releases the signer when the held signature was resolved meanwhile', async () => {
			offering([laboratory])
			await renderForCode({ heldBySubmission: true })

			await wrapper!.setProps({ identity: withCode })
			await flushPromises()

			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([false])
			expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
		})

		it('asks for the code again without hiding the path when the server refuses it', async () => {
			offering([laboratory])
			status.mockRejectedValueOnce(invalidCode())
			await renderForCode({ identity: withCode })

			expect(wrapper!.emitted('code-rejected')).toEqual([[]])
			expect(wrapper!.emitted('offered')).toBeUndefined()
			expect(wrapper!.text()).toContain('This code is not valid. Confirm your identity again.')

			await wrapper!.setProps({ identity: withoutCode })
			await wrapper!.setProps({ identity: withNewCode })
			await flushPromises()

			expect(status).toHaveBeenLastCalledWith(withNewCode)
			expect(wrapper!.emitted('offered')).toEqual([[true]])
		})

		it('does not hold a signer whose attempts are being throttled', async () => {
			offering([laboratory])
			status.mockRejectedValueOnce(httpError(429))
			await renderForCode({ identity: withCode })

			expect(wrapper!.emitted('submission-lock')?.at(-1)).not.toEqual([true])
			expect(wrapper!.emitted('offered')).toEqual([[true]])
			expect(wrapper!.text()).toContain('Too many attempts. Try again later.')
			expect(buttonNamed(wrapper!, 'Check status')).toBeUndefined()
		})

		it('lets a throttled signer try loading the signing services again', async () => {
			offering([laboratory])
			status.mockRejectedValueOnce(httpError(429))
			await renderForCode({ identity: withCode })

			await buttonNamed(wrapper!, 'Try again')!.trigger('click')
			await flushPromises()

			expect(status).toHaveBeenCalledTimes(2)
			expect(buttonNamed(wrapper!, 'Try again')).toBeUndefined()
			expect(buttonNamed(wrapper!, 'Continue to sign')).toBeDefined()
		})

		it('asks for the code instead of a retry when the server refuses the code', async () => {
			status.mockRejectedValueOnce(invalidCode())
			await renderForCode({ identity: withCode })

			expect(buttonNamed(wrapper!, 'Try again')).toBeUndefined()
		})

		it('keeps a held signer held while their attempts are being throttled', async () => {
			offering([laboratory])
			status.mockRejectedValueOnce(httpError(429))
			await renderForCode({ identity: withCode, heldBySubmission: true })

			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
			expect(wrapper!.text()).toContain('Too many attempts. Try again later.')
		})

		it('keeps the signer held when the code is refused after a signature was sent', async () => {
			offering([laboratory])
			status.mockResolvedValue(session('ready_to_sign'))
			proceed.mockRejectedValue(invalidCode())
			await renderForCode({ identity: withCode })

			await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
			await flushPromises()
			await wrapper!.setProps({ identity: withoutCode })
			await wrapper!.setProps({ identity: withNewCode })
			await flushPromises()

			expect(wrapper!.emitted('code-rejected')).toEqual([[]])
			expect(wrapper!.emitted('submission-lock')?.at(-1)).toEqual([true])
			expect(proceed).toHaveBeenCalledTimes(1)
			expect(buttonNamed(wrapper!, 'Sign this document')!.attributes('disabled')).toBeDefined()
			expect(buttonNamed(wrapper!, 'Check status')).toBeDefined()
		})

		it('clears the refused code message once a new code is confirmed', async () => {
			offering([laboratory])
			status.mockResolvedValue(session('ready_to_sign'))
			proceed.mockRejectedValue(invalidCode())
			await renderForCode({ identity: withCode })

			await buttonNamed(wrapper!, 'Sign this document')!.trigger('click')
			await flushPromises()
			expect(wrapper!.text()).toContain('This code is not valid. Confirm your identity again.')
			await wrapper!.setProps({ identity: withoutCode })
			await wrapper!.setProps({ identity: withNewCode })
			await flushPromises()

			expect(wrapper!.text()).not.toContain('This code is not valid. Confirm your identity again.')
		})

		it('does not ask for the signing certificates without a code after a second refused code', async () => {
			offering([laboratory])
			discover.mockImplementation(async (_identity: unknown, integrationId?: string) => integrationId
				? Promise.reject(invalidCode())
				: { integrations: [laboratory], credentials: [] })
			wrapper = mount(ExternalSigning, {
				props: {
					identity: withCode,
					active: true,
					'onCode-rejected': () => wrapper!.setProps({ identity: withoutCode }),
				},
			})
			await flushPromises()
			status.mockRejectedValue(invalidCode())

			await wrapper!.setProps({ identity: withNewCode })
			await flushPromises()

			expect(wrapper!.text()).toContain('This code is not valid. Confirm your identity again.')
			expect(discover.mock.calls.every(([identity]) => (identity as { token: string }).token !== '')).toBe(true)
		})

		it('does not look for signing services without a code when the code is refused on checking the status', async () => {
			status.mockRejectedValueOnce(httpError(500)).mockRejectedValue(invalidCode())
			discover.mockRejectedValueOnce(httpError(500))
			wrapper = mount(ExternalSigning, {
				props: {
					identity: withCode,
					active: true,
					'onCode-rejected': () => wrapper!.setProps({ identity: withoutCode }),
				},
			})
			await flushPromises()

			await buttonNamed(wrapper!, 'Check status')!.trigger('click')
			await flushPromises()

			expect(wrapper!.text()).toContain('This code is not valid. Confirm your identity again.')
			expect(discover.mock.calls.every(([identity]) => (identity as { token: string }).token !== '')).toBe(true)
		})

		it('loads the certificates again when the code was refused while an empty list was being confirmed', async () => {
			offering([laboratory], [])
			status.mockResolvedValueOnce(null).mockRejectedValueOnce(invalidCode())
			await renderForCode({ identity: withCode })
			expect(wrapper!.emitted('code-rejected')).toEqual([[]])
			await wrapper!.setProps({ identity: withoutCode })
			offering([laboratory])

			await wrapper!.setProps({ identity: withNewCode })
			await flushPromises()

			expect(wrapper!.text()).toContain('CN=Synthetic Signer')
			expect(buttonNamed(wrapper!, 'Continue to sign')!.attributes('disabled')).toBeUndefined()
			expect(buttonNamed(wrapper!, 'Check status')).toBeUndefined()
		})

		it('does not ask for the code while an operation is running', async () => {
			offering([laboratory])
			let finishPreparation: (value: ReturnType<typeof session>) => void = () => {}
			start.mockReturnValue(new Promise((resolve) => {
				finishPreparation = resolve
			}))
			await renderForCode({ identity: withCode })

			await buttonNamed(wrapper!, 'Continue to sign')!.trigger('click')
			await wrapper!.setProps({ identity: withoutCode })

			expect(buttonNamed(wrapper!, 'Confirm your identity')!.attributes('disabled')).toBeDefined()
			finishPreparation(session('ready_to_sign'))
			await flushPromises()
		})
	})
})
