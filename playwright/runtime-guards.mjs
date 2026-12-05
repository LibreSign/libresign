/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { Worker } from 'node:worker_threads'
import { runtimeLabels } from './runtime-cleanup.mjs'

// The managed runtime uses a native Linux Docker socket and host bind mounts.
// Reject unsupported daemon types before creating any resources.
export function assertNativeDocker(platform, info) {
	if (platform !== 'linux' || /docker desktop/i.test(info.OperatingSystem ?? '')
		|| info.SecurityOptions?.some((option) => option.split(',').includes('name=rootless'))) {
		throw new Error('Managed Playwright requires rootful native Linux Docker; use an explicit PLAYWRIGHT_BASE_URL otherwise')
	}
	// Docker versions before 28 do not reliably isolate loopback-published ports.
	const major = Number(/^(\d+)\./.exec(info.ServerVersion ?? '')?.[1])
	if (!Number.isInteger(major) || major < 28) {
		throw new Error('Managed Playwright requires Docker Engine 28 or newer for loopback isolation; use PLAYWRIGHT_BASE_URL otherwise')
	}
}

// The shared Makefile uses some unquoted path expansions. Do not hand it
// whitespace, shell metacharacters or Make substitutions.
export function assertMakePath(path) {
	if (!path.startsWith('/') || /[^A-Za-z0-9_./-]/.test(path)) {
		throw new Error('Managed Playwright requires shell-safe checkout and TMPDIR paths: ' + path)
	}
	return path
}

// Keep the official readiness helper, but bound its otherwise unbounded
// polling in a worker that can be terminated on cancellation.
export async function waitForNextcloud(address, signal, timeout) {
	const deadline = AbortSignal.any([signal, AbortSignal.timeout(timeout)])
	deadline.throwIfAborted()
	const worker = new Worker(new URL('./nextcloud-helper-worker.mjs', import.meta.url), {
		workerData: { address },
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

// The upstream startNextcloud() reuses/removes containers by checkout basename
// and prunes the fixed apps_writable volume. Use the same shallow server image
// and mounts with Docker's non-replacing create API and an anonymous apps
// volume; all higher-level configuration and readiness use the public helpers.
export function nextcloudContainerOptions({ name, owner, checkout, branch, port, appSource, binaryCache, network }) {
	return {
		Image: 'ghcr.io/nextcloud/continuous-integration-shallow-server',
		name,
		Labels: runtimeLabels(checkout, owner),
		Env: ['BRANCH=' + branch, 'APCU=1'],
		ExposedPorts: { '80/tcp': {} },
		HostConfig: {
			NetworkMode: network,
			PortBindings: { '80/tcp': [{ HostIp: '127.0.0.1', HostPort: String(port) }] },
			Mounts: [
				{ Type: 'tmpfs', Target: '/var/www/html/data' },
				{ Type: 'volume', Target: '/var/www/html/apps-writable' },
				{ Type: 'bind', Source: appSource, Target: '/var/www/html/libresign-source', ReadOnly: true },
				{ Type: 'bind', Source: binaryCache, Target: '/var/www/html/libresign-binary-cache', ReadOnly: true },
			],
		},
	}
}

export function assertOwnedContainer(state, owner, source) {
	if (!state?.Id || !owner || state.Config?.Labels?.['libresign.playwright.owner'] !== owner
		|| (source && !state.Mounts?.some((mount) => mount.Destination === '/var/www/html/libresign-source'
			&& mount.Source === source && mount.RW === false))) {
		throw new Error('Container does not belong to this Playwright run')
	}
}
