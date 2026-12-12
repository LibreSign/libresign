/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { mkdtemp, open, realpath, rm, stat } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { isAbsolute, join, relative, sep } from 'node:path'
import process from 'node:process'
import { test } from 'node:test'
import { writeCommandLog } from '../runtime-diagnostics.mjs'

async function fixture(t) {
	const root = await realpath(tmpdir())
	const directory = await realpath(await mkdtemp(join(root, 'libresign-diagnostics-')))
	const child = relative(root, directory)
	assert.ok(child && !isAbsolute(child) && child !== '..' && !child.startsWith('..' + sep))
	t.after(async () => {
		assert.equal(await realpath(directory), directory)
		await rm(directory, { recursive: true, force: true })
	})
	return join(directory, 'diagnostics.log')
}

test('collects logs larger than the former eight MiB buffer without truncation', async (t) => {
	const path = await fixture(t)
	const size = 12 * 1024 * 1024
	await writeCommandLog(path, process.execPath, ['-e', 'process.stdout.write(Buffer.alloc(' + size + ', 97)); process.stderr.write("stderr")'])
	assert.equal((await stat(path)).size, size + 6)
	const file = await open(path, 'r')
	try {
		const first = Buffer.alloc(1)
		const last = Buffer.alloc(6)
		await file.read(first, 0, 1, 0)
		await file.read(last, 0, 6, size)
		assert.equal(first.toString(), 'a')
		assert.equal(last.toString(), 'stderr')
	} finally {
		await file.close()
	}
})

test('failed diagnostic commands report an error', async (t) => {
	const path = await fixture(t)
	await assert.rejects(writeCommandLog(path, process.execPath, ['-e', 'process.exitCode = 7']), /diagnostic collection failed: 7/)
})

test('stalled diagnostic commands are terminated before cleanup can hang', async (t) => {
	const path = await fixture(t)
	await assert.rejects(writeCommandLog(path, process.execPath, ['-e', 'setInterval(() => {}, 1000)'], 100), /diagnostic collection failed: SIGKILL/)
})
