/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { test } from 'node:test'
import { assertNativeDocker, assertOwnedContainer, ownsVolumeFromEvents, runNextcloudHelper } from '../runtime-guards.mjs'

test('native rootful Docker is supported', () => {
	assert.doesNotThrow(() => assertNativeDocker('linux', { SecurityOptions: ['name=seccomp,profile=builtin'] }))
})

test('rootless Docker and other platforms are rejected before startup', () => {
	assert.throws(() => assertNativeDocker('linux', { SecurityOptions: ['name=rootless'] }), /PLAYWRIGHT_BASE_URL/)
	assert.throws(() => assertNativeDocker('darwin', {}), /PLAYWRIGHT_BASE_URL/)
})

test('container ownership requires the current run source mount and immutable identity', () => {
	const source = '/tmp/libresign-e2e-owned/sign/libresign'
	const mount = { Destination: '/var/www/html/libresign-source', Source: source, RW: false }
	const state = { Id: 'owned-id', Mounts: [mount] }
	assert.doesNotThrow(() => assertOwnedContainer(state, source))
	assert.throws(() => assertOwnedContainer({ ...state, Mounts: [{ ...mount, Source: '/tmp/another-run' }] }, source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Mounts: [{ ...mount, RW: true }] }, source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Mounts: [] }, source), /does not belong/)
	assert.throws(() => assertOwnedContainer({ ...state, Id: '' }, source), /does not belong/)
	assert.throws(() => assertOwnedContainer(state, undefined), /does not belong/)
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
	await runNextcloudHelper('wait', [address], new AbortController().signal, 15_000)
})

test('official readiness helper stops after the configured deadline', async (t) => {
	const address = await serve(t, 500)
	await assert.rejects(runNextcloudHelper('wait', [address], new AbortController().signal, 1000), { name: 'TimeoutError' })
})

test('official readiness helper stops when cancelled', async (t) => {
	const address = await serve(t, 500)
	const controller = new AbortController()
	const pending = runNextcloudHelper('wait', [address], controller.signal, 30_000)
	setTimeout(() => controller.abort(new Error('cancelled during startup')), 500)
	await assert.rejects(pending, /cancelled during startup/)
})

const name = 'nextcloud-e2e-test-server_libresign'
const volume = 'apps_writable'
const createdAt = '2026-12-01T13:00:00Z'
const since = Date.parse(createdAt)
const time = since / 1000
const event = (Type, Action, ID, Attributes = {}) => ({ Type, Action, Actor: { ID, Attributes }, time })
const containerCreate = event('container', 'create', 'owned-id', { name })
const volumeCreate = event('volume', 'create', volume)
const volumeMount = event('volume', 'mount', volume, { container: 'owned-id', destination: '/var/www/html/apps-writable' })
const containerDestroy = event('container', 'destroy', 'owned-id')
const history = [volumeCreate, containerCreate, volumeMount, containerDestroy]
const owned = (events) => ownsVolumeFromEvents(events, name, volume, createdAt, since)

test('recovers ownership when the helper destroys the container during startup', () => {
	assert.equal(owned(history), true)
})

test('does not infer ownership without a recorded mount or container identity', () => {
	assert.equal(owned(history.filter((entry) => entry !== volumeMount)), false)
	assert.equal(owned(history.filter((entry) => entry !== containerCreate)), false)
})

test('refuses a shared or recreated volume', () => {
	assert.equal(owned([...history, event('volume', 'mount', volume, { container: 'other-id', destination: '/var/www/html/apps-writable' })]), false)
	assert.equal(owned([...history, event('volume', 'destroy', volume), volumeCreate]), false)
	assert.equal(owned([...history, event('container', 'create', 'other-id', { name })]), false)
	assert.equal(ownsVolumeFromEvents(history, name, volume, '2026-12-01T12:59:59Z', since), false)
})
