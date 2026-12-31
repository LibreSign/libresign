/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { useLatestOperation } from '../../composables/useLatestOperation.ts'

function deferred<T>() {
	let resolve!: (value: T) => void
	let reject!: (reason: unknown) => void
	const promise = new Promise<T>((yes, no) => {
		resolve = yes
		reject = no
	})
	return { promise, resolve, reject }
}

describe('useLatestOperation', () => {
	it('runs only one operation in a context and reports its result', async () => {
		const operation = useLatestOperation<'first' | 'second'>()
		const first = deferred<number>()
		const onSuccess = vi.fn()
		const onError = vi.fn()
		const other = vi.fn(async () => 2)
		const pending = operation.run('first', () => first.promise, onSuccess, onError)
		expect(operation.busy.value).toBe(true)
		expect(operation.busyAction.value).toBe('first')
		await operation.run('second', other, onSuccess, onError)
		expect(other).not.toHaveBeenCalled()
		first.resolve(1)
		await pending
		expect(onSuccess).toHaveBeenCalledExactlyOnceWith(1)
		expect(onError).not.toHaveBeenCalled()
		expect(operation.busy.value).toBe(false)
	})

	it.each(['resolve', 'reject'] as const)('ignores a stale %s after invalidating the context', async (outcome) => {
		const operation = useLatestOperation<'old' | 'new'>()
		const old = deferred<number>()
		const next = deferred<number>()
		const success = vi.fn()
		const error = vi.fn()
		let oldIsCurrent!: () => boolean
		const previous = operation.run('old', (isCurrent) => {
			oldIsCurrent = isCurrent
			return old.promise
		}, success, error)
		expect(oldIsCurrent()).toBe(true)
		operation.invalidate()
		expect(oldIsCurrent()).toBe(false)
		const current = operation.run('new', () => next.promise, success, error)
		if (outcome === 'resolve') {
			old.resolve(1)
		} else {
			old.reject(new Error('old context'))
		}
		await previous
		expect(success).not.toHaveBeenCalled()
		expect(error).not.toHaveBeenCalled()
		expect(operation.busyAction.value).toBe('new')
		next.resolve(2)
		await current
		expect(success).toHaveBeenCalledExactlyOnceWith(2)
		expect(operation.busy.value).toBe(false)
	})

	it('reports an active failure and permits a later operation', async () => {
		const operation = useLatestOperation<'load'>()
		const failure = new Error('network unavailable')
		const success = vi.fn()
		const error = vi.fn()
		await operation.run('load', async () => {
			throw failure
		}, success, error)
		expect(error).toHaveBeenCalledExactlyOnceWith(failure)
		expect(operation.busy.value).toBe(false)
		await operation.run('load', async () => 1, success, error)
		expect(success).toHaveBeenCalledExactlyOnceWith(1)
	})
})
