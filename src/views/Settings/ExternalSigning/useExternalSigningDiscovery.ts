/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { ref } from 'vue'
import { fetchExternalSigningDrivers } from '../../../services/externalSigningAdmin'
import type { ExternalSigningDriver } from '../../../services/externalSigningAdmin'

/** A successful administrator-only response establishes the server-owned gate. */
export function useExternalSigningDiscovery(loader: () => Promise<ExternalSigningDriver[]> = fetchExternalSigningDrivers) {
	const drivers = ref<ExternalSigningDriver[]>([])
	const visible = ref(false)
	const discoveryError = ref(false)
	const discovering = ref(false)

	async function discover() {
		if (discovering.value) {
			return
		}
		discovering.value = true
		try {
			drivers.value = await loader()
			visible.value = true
			discoveryError.value = false
		} catch (error) {
			const status = (error as { response?: { status?: unknown } })?.response?.status
			if (status === 401 || status === 403 || status === 404) {
				visible.value = false
				drivers.value = []
				discoveryError.value = false
			} else {
				// Do not revoke previously verified access because discovery is temporarily unavailable.
				discoveryError.value = true
			}
		} finally {
			discovering.value = false
		}
	}

	return { drivers, visible, discoveryError, discovering, discover }
}
