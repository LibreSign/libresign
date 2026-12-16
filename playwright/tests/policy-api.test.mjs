/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { test } from 'node:test'
import { getEffectivePolicy, policyRequest } from '../support/policy-api.ts'

function context(statuscode) {
	return {
		async get() {
			return {
				status: () => 200,
				text: async () => JSON.stringify({
					ocs: { meta: { statuscode }, data: { policies: { example: { effectiveValue: true } } } },
				}),
			}
		},
	}
}

test('effective policy requires a real OCS success status', async () => {
	const valid = context(200)
	assert.deepEqual(await getEffectivePolicy(valid, 'example'), { effectiveValue: true })
	const malformed = context(undefined)
	const result = await policyRequest(malformed, 'GET', '/test')
	assert.equal(result.httpStatus, 200)
	assert.equal(result.statusCode, undefined)
	await assert.rejects(getEffectivePolicy(malformed, 'example'), /expected a successful OCS response/)
	await assert.rejects(getEffectivePolicy(context(500), 'example'), /expected a successful OCS response/)
})
