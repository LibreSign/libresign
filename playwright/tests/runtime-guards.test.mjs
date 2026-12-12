/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { test } from 'node:test'
import { assertMakePath, assertNativeDocker, assertOwnedContainer, nextcloudContainerOptions, waitForNextcloud } from '../runtime-guards.mjs'
import { managedPorts } from '../managed-ports.mjs'

test('native rootful Docker is supported', () => {
	assert.doesNotThrow(() => assertNativeDocker('linux', { ServerVersion: '28.0.0', SecurityOptions: ['name=seccomp,profile=builtin'] }))
})

test('rootless Docker and other platforms are rejected before startup', () => {
	assert.throws(() => assertNativeDocker('linux', { ServerVersion: '28.0.0', SecurityOptions: ['name=rootless'] }), /PLAYWRIGHT_BASE_URL/)
	assert.throws(() => assertNativeDocker('darwin', { ServerVersion: '28.0.0' }), /PLAYWRIGHT_BASE_URL/)
	assert.throws(() => assertNativeDocker('linux', { ServerVersion: '28.0.0', OperatingSystem: 'Docker Desktop' }), /PLAYWRIGHT_BASE_URL/)
})

test('managed runtime requires a Docker version with loopback isolation', () => {
	assert.doesNotThrow(() => assertNativeDocker('linux', { ServerVersion: '29.10.0' }))
	for (const version of ['27.5.1', '', undefined]) {
		assert.throws(() => assertNativeDocker('linux', { ServerVersion: version }), /Docker Engine 28/)
	}
})

test('rejects unsafe packaging paths before invoking make', () => {
	assert.equal(assertMakePath('/tmp/libresign-e2e-123'), '/tmp/libresign-e2e-123')
	for (const path of ['/tmp/QA Runs', '/tmp/$(command)', '/tmp/;test', '/tmp/\nline', '/tmp/line\n', 'relative']) {
		assert.throws(() => assertMakePath(path), /shell-safe/)
	}
})

test('managed ports support defaults and separate local runs', () => {
	assert.deepEqual(managedPorts({}), { nextcloud: 8042, mailpit: 8025 })
	assert.deepEqual(managedPorts({ NEXTCLOUD_PORT: '18042', MAILPIT_PORT: '18025' }), { nextcloud: 18042, mailpit: 18025 })
	assert.throws(() => managedPorts({ NEXTCLOUD_PORT: '8025' }), /must be different/)
	for (const value of ['', '1023', '65536', '1.5', 'invalid']) {
		assert.throws(() => managedPorts({ MAILPIT_PORT: value }), /MAILPIT_PORT/)
		assert.throws(() => managedPorts({ NEXTCLOUD_PORT: value }), /NEXTCLOUD_PORT/)
	}
})

test('container ownership requires this run label and read-only source mount', () => {
	const source = '/tmp/libresign-e2e-owned/sign/libresign'
	const owner = 'run-owner'
	const mount = { Destination: '/var/www/html/libresign-source', Source: source, RW: false }
	const state = { Id: 'owned-id', Config: { Labels: { 'libresign.playwright.owner': owner } }, Mounts: [mount] }
	assert.doesNotThrow(() => assertOwnedContainer(state, owner, source))
	assert.throws(() => assertOwnedContainer(state, 'other-owner', source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Mounts: [{ ...mount, Source: '/tmp/another-run' }] }, owner, source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Mounts: [{ ...mount, RW: true }] }, owner, source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Id: '' }, owner, source), /does not belong/)
})

test('each run creates a unique container with anonymous apps storage and loopback port', () => {
	const common = { checkout: 'checkout-hash', branch: 'master', port: 8042, appSource: '/tmp/app', binaryCache: '/tmp/cache', network: 'mailpit-network' }
	const first = nextcloudContainerOptions({ ...common, name: 'run-1-nextcloud', owner: 'run-1' })
	const second = nextcloudContainerOptions({ ...common, name: 'run-2-nextcloud', owner: 'run-2' })
	assert.notEqual(first.name, second.name)
	assert.notDeepEqual(first.Labels, second.Labels)
	assert.deepEqual(first.HostConfig.PortBindings, { '80/tcp': [{ HostIp: '127.0.0.1', HostPort: '8042' }] })
	assert.deepEqual(first.HostConfig.Mounts.find((mount) => mount.Target === '/var/www/html/apps-writable'), {
		Type: 'volume',
		Target: '/var/www/html/apps-writable',
	})
	assert.equal(first.HostConfig.NetworkMode, 'mailpit-network')
	assert.equal(first.HostConfig.Mounts.filter((mount) => mount.Type === 'bind').every((mount) => mount.ReadOnly), true)
})

async function serve(t, status) {
	const server = createServer((_request, response) => {
		response.writeHead(status)
		response.end()
	})
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
	t.after(() => {
		server.closeAllConnections()
		return new Promise((resolve) => server.close(resolve))
	})
	return '127.0.0.1:' + server.address().port
}

test('official readiness helper completes for a healthy HTTP endpoint', async (t) => {
	const address = await serve(t, 200)
	await waitForNextcloud(address, new AbortController().signal, 15_000)
})

test('official readiness helper stops after the configured deadline', async (t) => {
	const address = await serve(t, 500)
	await assert.rejects(waitForNextcloud(address, new AbortController().signal, 1000), { name: 'TimeoutError' })
})

test('official readiness helper stops when cancelled', async (t) => {
	const address = await serve(t, 500)
	const controller = new AbortController()
	const pending = waitForNextcloud(address, controller.signal, 30_000)
	setTimeout(() => controller.abort(new Error('cancelled during startup')), 500)
	await assert.rejects(pending, /cancelled during startup/)
})
