/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { useExternalSigningDiscovery } from '../../../../views/Settings/ExternalSigning/useExternalSigningDiscovery.ts'

describe('external signing discovery', () => {
	it.each([401, 403, 404])('hides the feature on authoritative HTTP %s', async (status) => {
		const loader = vi.fn().mockResolvedValueOnce([]).mockRejectedValueOnce({ response: { status } })
		const state = useExternalSigningDiscovery(loader)
		await state.discover()
		expect(state.visible.value).toBe(true)
		await state.discover()
		expect(state.visible.value).toBe(false)
		expect(state.discoveryError.value).toBe(false)
	})
	it('offers recovery without granting access on a first temporary failure', async () => {
		const loader = vi.fn().mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce([])
		const state = useExternalSigningDiscovery(loader)
		await state.discover()
		expect(state.visible.value).toBe(false)
		expect(state.discoveryError.value).toBe(true)
		await state.discover()
		expect(state.visible.value).toBe(true)
		expect(state.discoveryError.value).toBe(false)
	})
	it('preserves already confirmed policy visibility during a transient failure', async () => {
		const loader = vi.fn().mockResolvedValueOnce([]).mockRejectedValueOnce({ response: { status: 503 } })
		const state = useExternalSigningDiscovery(loader)
		await state.discover()
		await state.discover()
		expect(state.visible.value).toBe(true)
		expect(state.discoveryError.value).toBe(true)
	})
})
