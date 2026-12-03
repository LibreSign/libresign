/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { spawnSync } from 'node:child_process'
import { closeSync, openSync } from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'

const checkoutLabel = 'libresign.playwright.checkout'
const ownerLabel = 'libresign.playwright.owner'

// flock locks the shared open file description. The child acquires the lock
// on fd 3, then exits; the launcher retains its descriptor until cleanup.
// This also protects direct launcher invocations, not only webServer callers.
export function acquireCheckoutLock(directory) {
	const fd = openSync(directory, 'r')
	try {
		const result = spawnSync('flock', ['--nonblock', '3'], {
			stdio: ['ignore', 'ignore', 'pipe', fd],
			timeout: 5000,
		})
		if (result.error) {
			throw result.error
		}
		if (result.status !== 0) {
			throw new Error('Another managed Playwright server holds this checkout lock')
		}
		return () => closeSync(fd)
	} catch (error) {
		closeSync(fd)
		throw error
	}
}

export function runtimeLabels(checkout, owner) {
	return { [checkoutLabel]: checkout, [ownerLabel]: owner }
}

function assertManagedResource(resource, checkout, owner, network) {
	const resourceOwner = resource.Labels?.[ownerLabel]
	const name = 'libresign-playwright-' + resourceOwner
	if (!resource.Id || resource.Labels?.[checkoutLabel] !== checkout
		|| !/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/.test(resourceOwner ?? '')
		|| (owner && owner !== resourceOwner)
		|| (network ? resource.Name !== name : !resource.Names?.some((value) => value === '/' + name + '-nextcloud' || value === '/' + name + '-mailpit'))) {
		throw new Error('Refusing to remove an unrelated Docker resource')
	}
}

// Only call checkout-wide recovery while the managed server holds its
// exclusive checkout flock. All deletion uses immutable IDs, never names.
// Re-list after a removal or transient error; two empty observations allow
// a timed-out create to settle. Later orphans are recovered on next startup.
export async function cleanupRuntime(docker, checkout, { owner, timeout = 50_000, retryDelay = 250 } = {}) {
	const deadline = AbortSignal.timeout(timeout)
	const options = () => {
		deadline.throwIfAborted()
		return { abortSignal: AbortSignal.any([deadline, AbortSignal.timeout(5000)]) }
	}
	const labels = [checkoutLabel + '=' + checkout]
	if (owner) {
		labels.push(ownerLabel + '=' + owner)
	}
	const filters = { label: labels }
	let empty = 0
	let errors = []
	while (!deadline.aborted) {
		let found = 0
		errors = []
		for (const network of [false, true]) {
			try {
				const resources = network
					? await docker.listNetworks({ filters, ...options() })
					: await docker.listContainers({ all: true, filters, ...options() })
				found += resources.length
				for (const resource of resources) {
					try {
						assertManagedResource(resource, checkout, owner, network)
						if (network) {
							await docker.getNetwork(resource.Id).remove(options())
						} else {
							await docker.getContainer(resource.Id).remove({ force: true, v: true, ...options() })
						}
					} catch (error) {
						if (error.statusCode !== 404) {
							errors.push(error)
						}
					}
				}
			} catch (error) {
				errors.push(error)
			}
		}
		empty = !found && !errors.length ? empty + 1 : 0
		if (empty === 2) {
			return
		}
		try {
			await delay(retryDelay, undefined, { signal: deadline })
		} catch (error) {
			if (!deadline.aborted) {
				throw error
			}
		}
	}
	throw new AggregateError(errors, 'Unable to verify removal of all owned Playwright Docker resources')
}
