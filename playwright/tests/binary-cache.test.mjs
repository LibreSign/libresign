/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmod, mkdir, mkdtemp, realpath, rm, symlink, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { isAbsolute, join, relative, sep } from 'node:path'
import { test } from 'node:test'
import { binaryCacheProbe, publishCacheSnapshot, withSnapshotStaging } from '../binary-cache.mjs'

const required = ['complete', 'root.crt', 'install-x86_64-linux-java.json', 'install-x86_64-jsignpdf.json', 'install-x86_64-pdftk.json']
const java = 'payload/linux/java/jdk-test-jre/bin/java'
const jsignpdf = 'payload/jsignpdf/jsignpdf-test/lib/jsignpdf-test.jar'
const pdftk = 'payload/pdftk/pdftk.jar'

async function fixture(t) {
	const root = await realpath(tmpdir())
	const directory = await realpath(await mkdtemp(join(root, 'libresign-cache-test-')))
	const child = relative(root, directory)
	assert.ok(child && !isAbsolute(child) && child !== '..' && !child.startsWith('..' + sep))
	t.after(async () => {
		assert.equal(await realpath(directory), directory)
		await rm(directory, { recursive: true, force: true })
	})
	for (const file of required) {
		await writeFile(join(directory, file), 'fixture')
	}
	for (const path of ['payload/linux/java/jdk-test-jre/bin', 'payload/jsignpdf/jsignpdf-test/lib', 'payload/pdftk']) {
		await mkdir(join(directory, path), { recursive: true })
	}
	await writeFile(join(directory, java), 'fixture', { mode: 0o755 })
	await writeFile(join(directory, jsignpdf), 'fixture')
	await writeFile(join(directory, pdftk), 'fixture')
	return directory
}

function probe(directory) {
	const result = spawnSync('sh', ['-ec', binaryCacheProbe, 'sh', directory, ...required])
	assert.ifError(result.error)
	assert.equal(result.signal, null)
	return result.status
}

test('accepts complete cache with executable Java launcher', async (t) => {
	assert.equal(probe(await fixture(t)), 0)
})

for (const file of required) {
	test('rejects cache without ' + file, async (t) => {
		const directory = await fixture(t)
		await rm(join(directory, file))
		assert.equal(probe(directory), 1)
	})
}

for (const file of [jsignpdf, pdftk]) {
	test('rejects cache without ' + file, async (t) => {
		const directory = await fixture(t)
		await rm(join(directory, file))
		assert.equal(probe(directory), 1)
	})
}

test('rejects unreadable required cache files', { skip: process.getuid?.() === 0 }, async (t) => {
	const directory = await fixture(t)
	for (const file of required) {
		const path = join(directory, file)
		await chmod(path, 0o000)
		try {
			assert.equal(probe(directory), 1, file)
		} finally {
			await chmod(path, 0o644)
		}
	}
})

test('rejects unreadable nested payload entries', { skip: process.getuid?.() === 0 }, async (t) => {
	const directory = await fixture(t)
	const nested = join(directory, 'payload/pdftk/nested')
	await mkdir(nested)
	const file = join(nested, 'pdftk.jar')
	await writeFile(file, 'fixture')
	assert.equal(probe(directory), 0)
	for (const path of [file, nested]) {
		await chmod(path, 0o000)
		try {
			assert.equal(probe(directory), 1, path)
		} finally {
			await chmod(path, path === nested ? 0o755 : 0o644)
		}
	}
	assert.equal(probe(directory), 0)
})

test('rejects a symlinked certificate', async (t) => {
	const directory = await fixture(t)
	await rm(join(directory, 'root.crt'))
	await symlink('complete', join(directory, 'root.crt'))
	assert.equal(probe(directory), 1)
})

test('rejects Java launcher without execute permission', async (t) => {
	const directory = await fixture(t)
	await chmod(join(directory, java), 0o644)
	assert.equal(probe(directory), 1)
})

test('cache publication failure is optional, but cancellation is fatal', async () => {
	const controller = new AbortController()
	assert.equal(await publishCacheSnapshot(async () => {}, controller.signal), true)
	assert.equal(await publishCacheSnapshot(async () => {
		throw Error('disk full')
	}, controller.signal), false)
	controller.abort(new Error('cancelled'))
	await assert.rejects(publishCacheSnapshot(async () => {
		throw Error('copy interrupted')
	}, controller.signal), /cancelled/)
})

test('a published snapshot remains successful after staging cleanup fails', async () => {
	const controller = new AbortController()
	const operations = []
	const result = await publishCacheSnapshot(() => withSnapshotStaging(async () => {
		operations.push('published')
	}, async () => {
		operations.push('cleanup')
		throw Error('temporary staging unavailable')
	}, controller.signal), controller.signal)
	assert.deepEqual(operations, ['published', 'cleanup'])
	assert.equal(result, true)
})

test('publication failure is not mistaken for a saved snapshot', async () => {
	const controller = new AbortController()
	let cleaned = false
	const result = await publishCacheSnapshot(() => withSnapshotStaging(async () => {
		throw Error('rename failed')
	}, async () => {
		cleaned = true
	}, controller.signal), controller.signal)
	assert.equal(cleaned, true)
	assert.equal(result, false)
})

test('publication and cleanup failures both remain visible', async () => {
	const controller = new AbortController()
	const publication = Error('rename failed')
	const cleanup = Error('staging removal failed')
	await assert.rejects(withSnapshotStaging(async () => {
		throw publication
	}, async () => {
		throw cleanup
	}, controller.signal), (error) => {
		assert.ok(error instanceof AggregateError)
		assert.deepEqual(error.errors, [publication, cleanup])
		return true
	})
})

test('cancellation during staging cleanup remains fatal after publication', async () => {
	const controller = new AbortController()
	await assert.rejects(publishCacheSnapshot(() => withSnapshotStaging(async () => {}, async () => {
		controller.abort(new Error('cancelled'))
		throw Error('cleanup interrupted')
	}, controller.signal), controller.signal), /cancelled/)
})
