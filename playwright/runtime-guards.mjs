/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { Worker } from 'node:worker_threads'

// The pinned helper publishes a wildcard port or returns a native bridge IP.
// Reject incompatible daemons before acquiring any Docker resources.
export function assertNativeDocker(platform, info) {
	if (platform !== 'linux' || info.SecurityOptions?.some((option) => option.split(',').includes('name=rootless'))) {
		throw new Error('Managed Playwright requires rootful native Linux Docker; use an explicit PLAYWRIGHT_BASE_URL otherwise')
	}
}

// Keep the official Nextcloud helpers. Isolate their unbounded polling and
// Docker startup in a terminable worker, rather than implementing a second
// readiness protocol or leaving a pending poll after shutdown.
export async function runNextcloudHelper(operation, args, signal, timeout) {
	const deadline = AbortSignal.any([signal, AbortSignal.timeout(timeout)])
	deadline.throwIfAborted()
	const worker = new Worker(new URL('./nextcloud-helper-worker.mjs', import.meta.url), {
		workerData: { operation, args },
	})
	let onAbort
	try {
		return await new Promise((resolve, reject) => {
			onAbort = () => reject(deadline.reason)
			deadline.addEventListener('abort', onAbort, { once: true })
			if (deadline.aborted) {
				onAbort()
			}
			worker.once('message', ({ value, error }) => error ? reject(new Error(error)) : resolve(value))
			worker.once('error', reject)
			worker.once('exit', (code) => reject(new Error('Nextcloud helper exited without a result: ' + code)))
		})
	} finally {
		deadline.removeEventListener('abort', onAbort)
		await worker.terminate()
	}
}

// The helper can reuse an existing container by name. Verify the unique
// read-only staging mount before taking ownership or mutating that container.
export function assertOwnedContainer(state, source) {
	if (!source || !state?.Id || !state.Mounts?.some((mount) => mount.Destination === '/var/www/html/libresign-source'
		&& mount.Source === source && mount.RW === false)) {
		throw new Error('Nextcloud container does not belong to this Playwright run')
	}
}

// Docker's volume labels cannot be updated after creation, and the helper
// hardcodes apps_writable. Recover the association using the immutable
// container ID in Docker's create/mount events, even if startup removed it.
// Missing, ambiguous or truncated history must never authorize removal.
export function ownsVolumeFromEvents(events, name, volume, createdAt, since) {
	const containerEvents = events.filter((event) => event.Type === 'container'
		&& event.Action === 'create' && event.Actor.Attributes.name === name)
	const volumeEvents = events.filter((event) => event.Type === 'volume' && event.Actor.ID === volume)
	const creation = volumeEvents.findLastIndex((event) => event.Action === 'create')
	if (containerEvents.length !== 1 || creation < 0) {
		return false
	}
	const id = containerEvents[0].Actor.ID
	const created = volumeEvents[creation]
	if (created.time * 1000 < Math.floor(since / 1000) * 1000
		|| Math.floor(Date.parse(createdAt) / 1000) !== created.time) {
		return false
	}
	const history = volumeEvents.slice(creation + 1)
	const mounts = history.filter((event) => event.Action === 'mount')
	return mounts.length > 0
		&& !history.some((event) => event.Action === 'destroy')
		&& mounts.every((event) => event.Actor.Attributes.container === id
			&& event.Actor.Attributes.destination === '/var/www/html/apps-writable')
		&& events.some((event) => event.Type === 'container' && event.Action === 'destroy' && event.Actor.ID === id)
}
