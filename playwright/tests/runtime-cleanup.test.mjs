/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { mkdtemp, realpath, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { isAbsolute, join, relative, sep } from 'node:path'
import { test } from 'node:test'
import { setTimeout as delay } from 'node:timers/promises'
import { acquireCheckoutLock, cleanupRuntime, runtimeLabels } from '../runtime-cleanup.mjs'

const checkout = 'checkout-a'
const owner = '00112233-4455-4677-8899-aabbccddeeff'
const otherOwner = '00112233-4455-4677-8899-aabbccddee00'
const name = 'libresign-playwright-' + owner
const container = { Id: 'container-id', Names: ['/' + name + '-nextcloud'], Labels: runtimeLabels(checkout, owner) }
const network = { Id: 'network-id', Name: name, Labels: runtimeLabels(checkout, owner) }

function fixture({ containers = [container], networks = [network], listFailures = 0, removeFailure = false } = {}) {
	let containerList = [...containers]
	let networkList = [...networks]
	const removed = []
	const filters = []
	const docker = {
		async listContainers(options) {
			filters.push(options.filters.label)
			assert.equal(options.all, true)
			if (listFailures > 0) {
				listFailures--
				throw Error('transient list failure')
			}
			return containerList
		},
		async listNetworks() {
			return networkList
		},
		getContainer(id) {
			return { async remove(options) {
				assert.equal(options.force, true)
				assert.equal(options.v, true)
				if (removeFailure) {
					removeFailure = false
					throw Error('transient removal failure')
				}
				removed.push(id)
				containerList = containerList.filter((item) => item.Id !== id)
			} }
		},
		getNetwork(id) {
			return { async remove() {
				removed.push(id)
				networkList = networkList.filter((item) => item.Id !== id)
			} }
		},
	}
	return { docker, removed, filters }
}

test('recovers only the specified checkout and removes containers before networks', async () => {
	const { docker, removed, filters } = fixture()
	await cleanupRuntime(docker, checkout, { retryDelay: 1 })
	assert.deepEqual(removed, ['container-id', 'network-id'])
	assert.ok(filters.every((labels) => labels.length === 1 && labels[0] === 'libresign.playwright.checkout=' + checkout))
})

test('shutdown uses the exact run filter and retries a transient removal failure', async () => {
	const { docker, removed, filters } = fixture({ removeFailure: true, networks: [] })
	await cleanupRuntime(docker, checkout, { owner, retryDelay: 1 })
	assert.deepEqual(removed, ['container-id'])
	assert.ok(filters.every((labels) => labels.includes('libresign.playwright.owner=' + owner)))
})

test('a transient listing failure does not prevent recovery', async () => {
	const { docker, removed } = fixture({ listFailures: 1, networks: [] })
	await cleanupRuntime(docker, checkout, { retryDelay: 1 })
	assert.deepEqual(removed, ['container-id'])
})

test('verifies removal after repeated transient listing failures', async () => {
	const { docker, removed } = fixture({ listFailures: 3, networks: [] })
	await cleanupRuntime(docker, checkout, { retryDelay: 1 })
	assert.deepEqual(removed, ['container-id'])
})

test('does not delete unrelated or differently owned resources even if returned by Docker', async () => {
	const { docker, removed } = fixture({
		containers: [{ ...container, Labels: runtimeLabels('other-checkout', owner) }, {
			...container, Labels: runtimeLabels(checkout, otherOwner),
		}],
		networks: [{ ...network, Name: 'unrelated-network' }],
	})
	await assert.rejects(cleanupRuntime(docker, checkout, { owner, retryDelay: 1, timeout: 30 }), /Unable to verify/)
	assert.deepEqual(removed, [])
})

test('checks again after an initially empty listing to recover a late create', async () => {
	const { docker, removed } = fixture({ networks: [] })
	const list = docker.listContainers
	let first = true
	docker.listContainers = async (options) => {
		if (first) {
			first = false
			return []
		}
		return list(options)
	}
	await cleanupRuntime(docker, checkout, { owner, retryDelay: 1 })
	assert.deepEqual(removed, ['container-id'])
})

test('checkout lock is retained by the launcher and released explicitly', { skip: process.platform !== 'linux' }, async (t) => {
	const root = await realpath(tmpdir())
	const directory = await realpath(await mkdtemp(join(root, 'libresign-runtime-lock-')))
	const child = relative(root, directory)
	assert.ok(child && !isAbsolute(child) && child !== '..' && !child.startsWith('..' + sep))
	t.after(async () => {
		assert.equal(await realpath(directory), directory)
		await rm(directory, { recursive: true, force: true })
	})
	const release = acquireCheckoutLock(directory)
	try {
		assert.throws(() => acquireCheckoutLock(directory), /checkout lock/)
	} finally {
		release()
	}
	acquireCheckoutLock(directory)()
})

test('cleanup cannot wait indefinitely on a stalled Docker call', async () => {
	const { docker, removed } = fixture()
	docker.listContainers = async ({ abortSignal }) => {
		await delay(1000, undefined, { signal: abortSignal })
		return []
	}
	const start = performance.now()
	await assert.rejects(cleanupRuntime(docker, checkout, { timeout: 25, retryDelay: 1 }))
	assert.ok(performance.now() - start < 900)
	assert.deepEqual(removed, [])
})
