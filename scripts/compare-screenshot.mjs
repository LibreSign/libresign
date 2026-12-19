/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Compares a freshly generated screenshot with the committed one.
 *
 * Usage:
 *   node scripts/compare-screenshot.mjs <expected.png> <actual.png> <diff.png> <result.json>
 *
 * Exit codes: 0 when the images match within the tolerance, 1 when they do
 * not (the visual diff is written to <diff.png>), 2 on invalid usage.
 */

import { readFileSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import process from 'node:process'
import { pathToFileURL } from 'node:url'

import pixelmatch from 'pixelmatch'
import { PNG } from 'pngjs'

/**
 * Maximum per-pixel color distance (pixelmatch `threshold`, 0 to 1) for two
 * pixels to be considered equal. 0.1 is the pixelmatch default and absorbs
 * small color shifts from different rasterizers.
 */
export const PIXEL_THRESHOLD = 0.1

/**
 * Size, in pixels, of the square area scanned for concentrated differences.
 */
export const WINDOW_SIZE = 16

/**
 * Maximum number of different pixels accepted inside any WINDOW_SIZE x
 * WINDOW_SIZE area. Real interface changes are concentrated: changing the
 * "Upload" label to "Upload file" differs in 90 pixels of a single 16x16 area,
 * although only 345 pixels (0.035%) differ in the whole screenshot. Scattered
 * rendering noise stays far below this limit, and anti-aliased pixels are
 * detected by pixelmatch and never counted.
 */
export const MAX_WINDOW_DIFF_PIXELS = 16

/**
 * @typedef {object} ComparisonResult
 * @property {boolean} match Whether the images match within the tolerance
 * @property {string|null} reason Why the images cannot be compared, if so
 * @property {number} width Width of the expected image
 * @property {number} height Height of the expected image
 * @property {number|null} diffPixels Number of different pixels
 * @property {number} totalPixels Number of pixels in the expected image
 * @property {number|null} diffRatio Share of different pixels (0 to 1)
 * @property {number|null} maxWindowDiffPixels Most different pixels found in a single window
 * @property {Buffer} diffPng Visual diff. When the dimensions differ, both
 *   images are padded with transparent pixels to the larger size, so the
 *   missing or extra area is highlighted
 */

/**
 * Place an image on a transparent canvas of the given size.
 *
 * @param {PNG} png Image to pad
 * @param {number} width Canvas width
 * @param {number} height Canvas height
 * @return {PNG}
 */
function padPng(png, width, height) {
	if (png.width === width && png.height === height) {
		return png
	}
	const padded = new PNG({ width, height })
	PNG.bitblt(png, padded, 0, 0, png.width, png.height, 0, 0)
	return padded
}

/**
 * Compare two PNG images.
 *
 * @param {Buffer} expectedBuffer Committed screenshot
 * @param {Buffer} actualBuffer Generated screenshot
 * @param {{ threshold?: number, windowSize?: number, maxWindowDiffPixels?: number }} [options] Tolerance overrides
 * @return {ComparisonResult}
 */
export function comparePngBuffers(expectedBuffer, actualBuffer, {
	threshold = PIXEL_THRESHOLD,
	windowSize = WINDOW_SIZE,
	maxWindowDiffPixels = MAX_WINDOW_DIFF_PIXELS,
} = {}) {
	const expected = PNG.sync.read(expectedBuffer)
	const actual = PNG.sync.read(actualBuffer)
	const { width, height } = expected
	const totalPixels = width * height

	if (actual.width !== width || actual.height !== height) {
		const diffWidth = Math.max(width, actual.width)
		const diffHeight = Math.max(height, actual.height)
		const diff = new PNG({ width: diffWidth, height: diffHeight })
		pixelmatch(
			padPng(expected, diffWidth, diffHeight).data,
			padPng(actual, diffWidth, diffHeight).data,
			diff.data,
			diffWidth,
			diffHeight,
			{ threshold, includeAA: false },
		)
		return {
			match: false,
			reason: `Image dimensions differ: expected ${width}x${height}, got ${actual.width}x${actual.height}`,
			width,
			height,
			diffPixels: null,
			totalPixels,
			diffRatio: null,
			maxWindowDiffPixels: null,
			diffPng: PNG.sync.write(diff),
		}
	}

	const diff = new PNG({ width, height })
	const diffPixels = pixelmatch(expected.data, actual.data, diff.data, width, height, {
		threshold,
		includeAA: false,
	})
	const windowDiffPixels = pixelmatch(expected.data, actual.data, null, width, height, {
		threshold,
		includeAA: false,
		windowSize,
	})

	return {
		match: windowDiffPixels <= maxWindowDiffPixels,
		reason: null,
		width,
		height,
		diffPixels,
		totalPixels,
		diffRatio: diffPixels / totalPixels,
		maxWindowDiffPixels: windowDiffPixels,
		diffPng: PNG.sync.write(diff),
	}
}

/**
 * Compare two PNG files and write the diff and a JSON summary.
 *
 * @param {string[]} args Command line arguments
 * @return {number} Process exit code
 */
export function main(args) {
	if (args.length !== 4) {
		process.stderr.write('Usage: node scripts/compare-screenshot.mjs <expected.png> <actual.png> <diff.png> <result.json>\n')
		return 2
	}

	const [expectedPath, actualPath, diffPath, resultPath] = args.map((path) => resolve(path))
	const result = comparePngBuffers(readFileSync(expectedPath), readFileSync(actualPath))

	if (!result.match && result.diffPng) {
		writeFileSync(diffPath, result.diffPng)
	}

	const summary = {
		match: result.match,
		reason: result.reason,
		diffPixels: result.diffPixels,
		totalPixels: result.totalPixels,
		diffPercent: result.diffRatio === null ? null : Number((result.diffRatio * 100).toFixed(4)),
		maxWindowDiffPixels: result.maxWindowDiffPixels,
		windowSize: WINDOW_SIZE,
		maxAllowedWindowDiffPixels: MAX_WINDOW_DIFF_PIXELS,
		pixelThreshold: PIXEL_THRESHOLD,
	}
	writeFileSync(resultPath, JSON.stringify(summary, null, 2) + '\n')

	if (result.reason) {
		process.stderr.write(result.reason + '\n')
	} else {
		process.stdout.write(`${result.diffPixels} of ${result.totalPixels} pixels differ (${summary.diffPercent}%); `
			+ `at most ${result.maxWindowDiffPixels} in a ${WINDOW_SIZE}x${WINDOW_SIZE} area (limit ${MAX_WINDOW_DIFF_PIXELS})\n`)
	}

	return result.match ? 0 : 1
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
	process.exitCode = main(process.argv.slice(2))
}
