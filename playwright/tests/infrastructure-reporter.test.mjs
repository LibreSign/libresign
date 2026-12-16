/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { mkdtemp, realpath, rm, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { isAbsolute, join, relative, sep } from 'node:path'
import { test } from 'node:test'
import InfrastructureReporter from '../infrastructure-reporter.mjs'

test('only a current-run infrastructure failure changes a passing result', async (t) => {
	const root = await realpath(tmpdir())
	const directory = await realpath(await mkdtemp(join(root, 'libresign-reporter-')))
	const child = relative(root, directory)
	assert.ok(child && !isAbsolute(child) && child !== '..' && !child.startsWith('..' + sep))
	t.after(async () => {
		assert.equal(await realpath(directory), directory)
		await rm(directory, { recursive: true, force: true })
	})
	const marker = join(directory, 'infrastructure-failure')
	const reporter = new InfrastructureReporter({ runId: 'current-run', marker })
	assert.equal(await reporter.onEnd({ status: 'passed' }), undefined)
	await writeFile(marker, 'previous-run')
	assert.equal(await reporter.onEnd({ status: 'passed' }), undefined)
	await writeFile(marker, 'current-run')
	assert.deepEqual(await reporter.onEnd({ status: 'passed' }), { status: 'failed' })
	assert.equal(await reporter.onEnd({ status: 'failed' }), undefined)
	assert.equal(await reporter.onEnd({ status: 'interrupted' }), undefined)
})
