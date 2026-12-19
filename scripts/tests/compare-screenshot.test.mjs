/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { test } from 'node:test'

import { PNG } from 'pngjs'

import { comparePngBuffers, MAX_WINDOW_DIFF_PIXELS } from '../compare-screenshot.mjs'

const scriptPath = fileURLToPath(new URL('../compare-screenshot.mjs', import.meta.url))

/**
 * A black rectangle drawn on the test image.
 *
 * @typedef {{ x: number, y: number, width: number, height: number }} Block
 */

/**
 * Build a 100x100 white PNG with black rectangles.
 *
 * @param {Block[]} blocks Rectangles to paint black
 * @param {number} [height] Image height
 * @return {Buffer}
 */
function createPng(blocks = [], height = 100) {
	const png = new PNG({ width: 100, height })
	png.data.fill(255)
	for (const block of blocks) {
		for (let y = block.y; y < block.y + block.height; y++) {
			for (let x = block.x; x < block.x + block.width; x++) {
				const index = (y * 100 + x) * 4
				png.data[index] = 0
				png.data[index + 1] = 0
				png.data[index + 2] = 0
			}
		}
	}
	return PNG.sync.write(png)
}

test('matches identical images', () => {
	const image = createPng()
	const result = comparePngBuffers(image, image)

	assert.equal(result.match, true)
	assert.equal(result.diffPixels, 0)
	assert.equal(result.maxWindowDiffPixels, 0)
})

test('accepts a concentrated difference up to the window limit', () => {
	const result = comparePngBuffers(createPng(), createPng([{ x: 10, y: 10, width: 4, height: MAX_WINDOW_DIFF_PIXELS / 4 }]))

	assert.equal(result.maxWindowDiffPixels, MAX_WINDOW_DIFF_PIXELS)
	assert.equal(result.match, true)
})

test('rejects a concentrated difference above the window limit and returns a visual diff', () => {
	const result = comparePngBuffers(createPng(), createPng([{ x: 10, y: 10, width: 5, height: 5 }]))

	assert.equal(result.match, false)
	assert.equal(result.diffPixels, 25)
	assert.equal(result.maxWindowDiffPixels, 25)
	assert.equal(result.diffRatio, 0.0025)
	const diff = PNG.sync.read(result.diffPng)
	assert.equal(diff.width, 100)
	assert.equal(diff.height, 100)
})

test('accepts scattered differences even when their total exceeds the window limit', () => {
	const blocks = []
	for (let y = 0; y < 100; y += 40) {
		for (let x = 0; x < 100; x += 40) {
			blocks.push({ x: x + 5, y: y + 5, width: 2, height: 2 })
		}
	}
	const result = comparePngBuffers(createPng(), createPng(blocks))

	assert.equal(result.diffPixels, 36)
	assert.equal(result.maxWindowDiffPixels, 4)
	assert.equal(result.match, true)
})

test('rejects images with different dimensions and highlights the missing area', () => {
	const result = comparePngBuffers(createPng(), createPng([], 50))

	assert.equal(result.match, false)
	assert.equal(result.diffPixels, null)
	assert.match(result.reason, /expected 100x100, got 100x50/)
	const diff = PNG.sync.read(result.diffPng)
	assert.equal(diff.width, 100)
	assert.equal(diff.height, 100)
	const pixel = (x, y) => Array.from(diff.data.subarray((y * 100 + x) * 4, (y * 100 + x) * 4 + 3))
	assert.deepEqual(pixel(50, 75), [255, 0, 0])
	assert.notDeepEqual(pixel(50, 25), [255, 0, 0])
})

test('command line writes the summary and the diff when images differ', () => {
	const dir = mkdtempSync(join(tmpdir(), 'libresign-compare-'))
	try {
		const expected = join(dir, 'expected.png')
		const actual = join(dir, 'actual.png')
		const diff = join(dir, 'diff.png')
		const result = join(dir, 'result.json')
		writeFileSync(expected, createPng())
		writeFileSync(actual, createPng([{ x: 0, y: 0, width: 10, height: 10 }]))

		const run = spawnSync(process.execPath, [scriptPath, expected, actual, diff, result], { encoding: 'utf8' })

		assert.equal(run.status, 1)
		assert.equal(existsSync(diff), true)
		const summary = JSON.parse(readFileSync(result, 'utf8'))
		assert.equal(summary.match, false)
		assert.equal(summary.diffPixels, 100)
		assert.equal(summary.diffPercent, 1)
		assert.equal(summary.maxWindowDiffPixels, 100)
		assert.equal(summary.maxAllowedWindowDiffPixels, MAX_WINDOW_DIFF_PIXELS)
	} finally {
		rmSync(dir, { recursive: true, force: true })
	}
})

test('command line succeeds without writing a diff when images match', () => {
	const dir = mkdtempSync(join(tmpdir(), 'libresign-compare-'))
	try {
		const image = join(dir, 'image.png')
		const diff = join(dir, 'diff.png')
		const result = join(dir, 'result.json')
		writeFileSync(image, createPng())

		const run = spawnSync(process.execPath, [scriptPath, image, image, diff, result], { encoding: 'utf8' })

		assert.equal(run.status, 0)
		assert.equal(existsSync(diff), false)
		assert.equal(JSON.parse(readFileSync(result, 'utf8')).match, true)
	} finally {
		rmSync(dir, { recursive: true, force: true })
	}
})

test('command line rejects invalid usage', () => {
	const run = spawnSync(process.execPath, [scriptPath], { encoding: 'utf8' })

	assert.equal(run.status, 2)
	assert.match(run.stderr, /Usage/)
})
