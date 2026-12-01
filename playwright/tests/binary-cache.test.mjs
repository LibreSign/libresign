/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmod, mkdir, mkdtemp, rm, symlink, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { test } from 'node:test'
import { binaryCacheProbe } from '../binary-cache.mjs'

const required = ['complete', 'root.crt', 'install-x86_64-linux-java.json', 'install-x86_64-jsignpdf.json', 'install-x86_64-pdftk.json']
const java = 'payload/linux/java/jdk-test-jre/bin/java'

async function fixture(t) {
	const directory = await mkdtemp(join(tmpdir(), 'libresign-cache-test-'))
	t.after(() => rm(directory, { recursive: true, force: true }))
	for (const file of required) {
		await writeFile(join(directory, file), 'fixture')
	}
	for (const path of ['payload/linux/java/jdk-test-jre/bin', 'payload/jsignpdf', 'payload/pdftk']) {
		await mkdir(join(directory, path), { recursive: true })
	}
	await writeFile(join(directory, java), 'fixture', { mode: 0o755 })
	return directory
}

function probe(directory) {
	return spawnSync('sh', ['-ec', binaryCacheProbe, 'sh', directory, ...required]).status
}

test('accepts complete cache with executable Java launcher', async (t) => {
	assert.equal(probe(await fixture(t)), 0)
})

for (const file of required) {
	test('rejects cache without ' + file, async (t) => {
		const directory = await fixture(t)
		await rm(join(directory, file))
		assert.notEqual(probe(directory), 0)
	})
}

test('rejects unreadable required cache files', { skip: process.getuid?.() === 0 }, async (t) => {
	const directory = await fixture(t)
	for (const file of required) {
		const path = join(directory, file)
		await chmod(path, 0o000)
		try {
			assert.notEqual(probe(directory), 0, file)
		} finally {
			await chmod(path, 0o644)
		}
	}
})

test('rejects a symlinked certificate', async (t) => {
	const directory = await fixture(t)
	await rm(join(directory, 'root.crt'))
	await symlink('complete', join(directory, 'root.crt'))
	assert.notEqual(probe(directory), 0)
})

test('rejects Java launcher without execute permission', async (t) => {
	const directory = await fixture(t)
	await chmod(join(directory, java), 0o644)
	assert.notEqual(probe(directory), 0)
})
