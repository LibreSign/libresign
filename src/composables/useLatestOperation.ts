/*
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, shallowRef } from 'vue'

/**
 * Run a single UI operation for the current context. Invalidation abandons
 * the UI result, not the server operation. Late responses cannot mutate the
 * next context or clear its busy state.
 */
export function useLatestOperation<Action extends string>() {
	const busyAction = shallowRef<Action | null>(null)
	const busy = computed(() => busyAction.value !== null)
	let generation = 0

	function invalidate() {
		generation++
		busyAction.value = null
	}

	async function run<T>(
		action: Action,
		work: (isCurrent: () => boolean) => Promise<T>,
		onSuccess: (result: T) => void,
		onError: (error: unknown) => void,
	): Promise<void> {
		if (busy.value) {
			return
		}
		const current = ++generation
		const isCurrent = () => current === generation
		busyAction.value = action
		try {
			const result = await work(isCurrent)
			if (isCurrent()) {
				onSuccess(result)
			}
		} catch (error: unknown) {
			if (isCurrent()) {
				onError(error)
			}
		} finally {
			if (isCurrent()) {
				busyAction.value = null
			}
		}
	}

	return { busy, busyAction, invalidate, run }
}
