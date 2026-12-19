/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import logger from '../../logger.js'

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn(),
		post: vi.fn(),
		put: vi.fn(),
		delete: vi.fn(),
	},
}))

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: vi.fn((path: string) => `/ocs/v2.php${path}`),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn((_app, _key, defaultValue) => defaultValue),
}))

vi.mock('../../logger.js', () => ({
	default: {
		error: vi.fn(),
	},
}))

describe('policies store', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.clearAllMocks()
	})

	it('stores backend policy payload as provided', async () => {
		vi.mocked(axios.get).mockResolvedValue({
			data: {
				ocs: {
					data: {
						policies: {
							signature_flow: {
								policyKey: 'signature_flow',
								effectiveValue: 'banana',
								allowedValues: ['parallel'],
								sourceScope: 'system',
								visible: true,
								editableByCurrentActor: true,
								canSaveAsUserDefault: true,
								canUseAsRequestOverride: true,
								preferenceWasCleared: false,
								blockedBy: null,
							},
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		await store.fetchEffectivePolicies()

		expect(store.getPolicy('signature_flow')?.effectiveValue).toBe('banana')
	})

	it('replaces a policy with the latest backend payload', async () => {
		vi.mocked(axios.get).mockResolvedValue({
			data: {
				ocs: {
					data: {
						policies: {
							signature_flow: {
								policyKey: 'signature_flow',
								effectiveValue: 'ordered_numeric',
								allowedValues: ['ordered_numeric'],
								sourceScope: 'group',
								visible: true,
								editableByCurrentActor: false,
								canSaveAsUserDefault: false,
								canUseAsRequestOverride: false,
								preferenceWasCleared: false,
								blockedBy: 'group',
							},
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		await store.fetchEffectivePolicies()

		expect(store.getPolicy('signature_flow')?.effectiveValue).toBe('ordered_numeric')
		expect(store.getPolicy('signature_flow')?.canUseAsRequestOverride).toBe(false)
	})

	it('saves a system policy through the generic endpoint', async () => {
		vi.mocked(axios.post).mockResolvedValue({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							effectiveValue: 'ordered_numeric',
							allowedValues: ['none', 'parallel', 'ordered_numeric'],
							sourceScope: 'system',
							visible: true,
							editableByCurrentActor: true,
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: false,
							preferenceWasCleared: false,
							blockedBy: null,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.saveSystemPolicy('signature_flow', 'ordered_numeric')

		expect(axios.post).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/policies/system/signature_flow',
			{ value: 'ordered_numeric' },
		)
		expect(policy?.effectiveValue).toBe('ordered_numeric')
		expect(store.getPolicy('signature_flow')?.sourceScope).toBe('system')
	})

	it('saves system allowChildOverride when provided', async () => {
		vi.mocked(axios.post).mockResolvedValue({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							effectiveValue: 'ordered_numeric',
							allowedValues: [],
							sourceScope: 'system',
							visible: true,
							editableByCurrentActor: true,
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: true,
							preferenceWasCleared: false,
							blockedBy: null,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		await store.saveSystemPolicy('signature_flow', 'ordered_numeric', true)

		expect(axios.post).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/policies/system/signature_flow',
			{ value: 'ordered_numeric', allowChildOverride: true },
		)
	})

	it('saves a user preference through the generic endpoint', async () => {
		vi.mocked(axios.put).mockResolvedValue({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							effectiveValue: 'parallel',
							allowedValues: ['parallel', 'ordered_numeric'],
							sourceScope: 'user',
							visible: true,
							editableByCurrentActor: true,
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: true,
							preferenceWasCleared: false,
							blockedBy: null,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.saveUserPreference('signature_flow', 'parallel')

		expect(axios.put).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/policies/user/signature_flow',
			{ value: 'parallel' },
		)
		expect(policy?.sourceScope).toBe('user')
	})

	it('loads a group policy through the generic endpoint', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'group',
							targetId: 'finance',
							value: 'parallel',
							allowChildOverride: true,
							visibleToChild: true,
							allowedValues: [],
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.fetchGroupPolicy('finance', 'signature_flow')

		expect(axios.get).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/policies/group/finance/signature_flow')
		expect(policy?.targetId).toBe('finance')
		expect(policy?.value).toBe('parallel')
	})

	it('loads an explicit system policy through the generic endpoint', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'global',
							value: 'ordered_numeric',
							allowChildOverride: false,
							visibleToChild: true,
							allowedValues: ['ordered_numeric'],
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.fetchSystemPolicy('signature_flow')

		expect(axios.get).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/policies/system/signature_flow')
		expect(policy?.scope).toBe('global')
		expect(policy?.value).toBe('ordered_numeric')
	})

	it('loads a target user policy through the admin endpoint', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'user_policy',
							targetId: 'user1',
							value: 'parallel',
							allowChildOverride: true,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.fetchUserPolicyForUser('user1', 'signature_flow')

		expect(axios.get).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/policies/user/user1/signature_flow')
		expect(policy?.targetId).toBe('user1')
		expect(policy?.value).toBe('parallel')
	})

	it('saves a group policy through the generic endpoint', async () => {
		vi.mocked(axios.put).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'group',
							targetId: 'finance',
							value: 'ordered_numeric',
							allowChildOverride: false,
							visibleToChild: true,
							allowedValues: ['ordered_numeric'],
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.saveGroupPolicy('finance', 'signature_flow', 'ordered_numeric', false)

		expect(axios.put).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/policies/group/finance/signature_flow',
			{ value: 'ordered_numeric', allowChildOverride: false },
		)
		expect(policy?.value).toBe('ordered_numeric')
		expect(policy?.allowChildOverride).toBe(false)
	})

	it('saves a user policy for a target user through the admin endpoint', async () => {
		vi.mocked(axios.put).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'user_policy',
							targetId: 'user1',
							value: 'ordered_numeric',
							allowChildOverride: false,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.saveUserPolicyForUser('user1', 'signature_flow', 'ordered_numeric', false)

		expect(axios.put).toHaveBeenCalledWith(
			'/ocs/v2.php/apps/libresign/api/v1/policies/user/user1/signature_flow',
			{ value: 'ordered_numeric', allowChildOverride: false },
		)
		expect(policy?.scope).toBe('user_policy')
		expect(policy?.value).toBe('ordered_numeric')
		expect(policy?.allowChildOverride).toBe(false)
	})

	it('clears a user policy for a target user through the admin endpoint', async () => {
		vi.mocked(axios.delete).mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						policy: {
							policyKey: 'signature_flow',
							scope: 'user_policy',
							targetId: 'user1',
							value: null,
							allowChildOverride: true,
						},
					},
				},
			},
		})

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		const policy = await store.clearUserPolicyForUser('user1', 'signature_flow')

		expect(axios.delete).toHaveBeenCalledWith('/ocs/v2.php/apps/libresign/api/v1/policies/user/user1/signature_flow')
		expect(policy?.scope).toBe('user_policy')
		expect(policy?.value).toBeNull()
		expect(policy?.allowChildOverride).toBe(true)
	})
})

it('saves a compound system policy through the compound endpoint', async () => {
	vi.mocked(axios.post).mockResolvedValueOnce({
		data: {
			ocs: {
				data: {
					message: 'Settings saved',
					policies: {
						rejection_enabled: {
							policyKey: 'rejection_enabled',
							effectiveValue: true,
							allowedValues: [],
							sourceScope: 'system',
							visible: true,
							editableByCurrentActor: true,
							canSaveAsUserDefault: false,
							canUseAsRequestOverride: false,
							preferenceWasCleared: false,
							blockedBy: null,
						},
					},
				},
			},
		},
	})

	const { usePoliciesStore } = await import('../../store/policies.ts')
	const store = usePoliciesStore()
	const policies = await store.saveSystemPolicyCompound('signature_rejection', { rejection_enabled: true })

	expect(axios.post).toHaveBeenCalledWith(
		'/ocs/v2.php/apps/libresign/api/v1/policies/compound/system/signature_rejection',
		{ values: { rejection_enabled: true } },
	)
	expect(policies?.rejection_enabled?.effectiveValue).toBe(true)
	expect(store.getPolicy('rejection_enabled')).toBeNull()
})

it('saves compound system allowChildOverride when provided', async () => {
	vi.mocked(axios.post).mockResolvedValueOnce({
		data: { ocs: { data: { message: 'Settings saved', policies: {} } } },
	})

	const { usePoliciesStore } = await import('../../store/policies.ts')
	const store = usePoliciesStore()
	await store.saveSystemPolicyCompound(
		'signature_rejection',
		{ rejection_enabled: true, rejection_comment_mode: 'optional' },
		{ rejection_enabled: false, rejection_comment_mode: true },
	)

	expect(axios.post).toHaveBeenCalledWith(
		'/ocs/v2.php/apps/libresign/api/v1/policies/compound/system/signature_rejection',
		{
			values: { rejection_enabled: true, rejection_comment_mode: 'optional' },
			allowChildOverride: { rejection_enabled: false, rejection_comment_mode: true },
		},
	)
})

it('saves a compound group policy through the compound endpoint', async () => {
	vi.mocked(axios.put).mockResolvedValueOnce({
		data: {
			ocs: {
				data: {
					message: 'Settings saved',
					policies: {
						rejection_enabled: {
							policyKey: 'rejection_enabled',
							scope: 'group',
							targetId: 'finance',
							value: true,
							allowChildOverride: false,
							visibleToChild: true,
							allowedValues: [],
						},
					},
				},
			},
		},
	})

	const { usePoliciesStore } = await import('../../store/policies.ts')
	const store = usePoliciesStore()
	const policies = await store.saveGroupPolicyCompound(
		'finance',
		'signature_rejection',
		{ rejection_enabled: true },
		{ rejection_enabled: false },
	)

	expect(axios.put).toHaveBeenCalledWith(
		'/ocs/v2.php/apps/libresign/api/v1/policies/compound/group/finance/signature_rejection',
		{ values: { rejection_enabled: true }, allowChildOverride: { rejection_enabled: false } },
	)
	expect(policies?.rejection_enabled?.scope).toBe('group')
	expect(store.getPolicy('rejection_enabled')).toBeNull()
})

it('saves a compound user preference without allowChildOverride', async () => {
	vi.mocked(axios.put).mockResolvedValueOnce({
		data: {
			ocs: {
				data: {
					message: 'Settings saved',
					policies: {
						rejection_comment_mode: {
							policyKey: 'rejection_comment_mode',
							effectiveValue: 'required',
							allowedValues: ['disabled', 'optional', 'required'],
							sourceScope: 'user',
							visible: true,
							editableByCurrentActor: true,
							canSaveAsUserDefault: true,
							canUseAsRequestOverride: false,
							preferenceWasCleared: false,
							blockedBy: null,
						},
					},
				},
			},
		},
	})

	const { usePoliciesStore } = await import('../../store/policies.ts')
	const store = usePoliciesStore()
	const policies = await store.saveUserPreferenceCompound('signature_rejection', { rejection_comment_mode: 'required' })

	expect(axios.put).toHaveBeenCalledWith(
		'/ocs/v2.php/apps/libresign/api/v1/policies/compound/user/signature_rejection',
		{ values: { rejection_comment_mode: 'required' } },
	)
	expect(policies?.rejection_comment_mode?.effectiveValue).toBe('required')
})

it('saves a compound user policy for a target user through the admin endpoint', async () => {
	vi.mocked(axios.put).mockResolvedValueOnce({
		data: {
			ocs: {
				data: {
					message: 'Settings saved',
					policies: {
						rejection_enabled: {
							policyKey: 'rejection_enabled',
							scope: 'user_policy',
							targetId: 'user1',
							value: false,
							allowChildOverride: true,
						},
					},
				},
			},
		},
	})

	const { usePoliciesStore } = await import('../../store/policies.ts')
	const store = usePoliciesStore()
	const policies = await store.saveUserPolicyForUserCompound(
		'user1',
		'signature_rejection',
		{ rejection_enabled: false },
		{ rejection_enabled: true },
	)

	expect(axios.put).toHaveBeenCalledWith(
		'/ocs/v2.php/apps/libresign/api/v1/policies/compound/user/user1/signature_rejection',
		{ values: { rejection_enabled: false }, allowChildOverride: { rejection_enabled: true } },
	)
	expect(policies?.rejection_enabled?.scope).toBe('user_policy')
	expect(store.getPolicy('rejection_enabled')).toBeNull()
})

describe('canUseRequestOverride', () => {
	const loadedPolicy = (canUseAsRequestOverride: unknown) => ({
		policyKey: 'signature_flow',
		effectiveValue: 'parallel',
		allowedValues: ['none', 'parallel', 'ordered_numeric'],
		sourceScope: 'system',
		visible: true,
		editableByCurrentActor: false,
		canSaveAsUserDefault: false,
		canUseAsRequestOverride,
		preferenceWasCleared: false,
		blockedBy: null,
	})

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.clearAllMocks()
	})

	it('denies request overrides when no policy state was provided', async () => {
		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()

		expect(store.canUseRequestOverride('signature_flow')).toBe(false)
		expect(store.canUseRequestOverride('add_footer')).toBe(false)
	})

	it('denies request overrides when loading effective policies fails', async () => {
		vi.mocked(axios.get).mockRejectedValueOnce(new Error('Network Error'))

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		await store.fetchEffectivePolicies()

		expect(logger.error).toHaveBeenCalledWith('Failed to load effective policies', expect.anything())
		expect(store.canUseRequestOverride('signature_flow')).toBe(false)
	})

	it.each([
		['the request is rejected', () => vi.mocked(axios.get).mockRejectedValueOnce(new Error('Network Error'))],
		['the response has no OCS data', () => vi.mocked(axios.get).mockResolvedValueOnce({ data: {} })],
		['the response has no policies', () => vi.mocked(axios.get).mockResolvedValueOnce({ data: { ocs: { data: {} } } })],
	])('revokes a previously granted request override when %s', async (_label, failRefresh) => {
		vi.mocked(loadState).mockReturnValueOnce({ policies: { signature_flow: loadedPolicy(true) } })

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()
		expect(store.canUseRequestOverride('signature_flow')).toBe(true)

		failRefresh()
		await store.fetchEffectivePolicies()

		expect(logger.error).toHaveBeenCalledWith('Failed to load effective policies', expect.anything())
		expect(store.canUseRequestOverride('signature_flow')).toBe(false)
		expect(store.getEffectiveValue('signature_flow')).toBe('parallel')
	})

	it('allows request overrides again after a later successful refresh', async () => {
		vi.mocked(loadState).mockReturnValueOnce({ policies: { signature_flow: loadedPolicy(true) } })

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()

		vi.mocked(axios.get).mockRejectedValueOnce(new Error('Network Error'))
		await store.fetchEffectivePolicies()
		expect(store.canUseRequestOverride('signature_flow')).toBe(false)

		vi.mocked(axios.get).mockResolvedValueOnce({
			data: { ocs: { data: { policies: { signature_flow: loadedPolicy(true) } } } },
		})
		await store.fetchEffectivePolicies()

		expect(store.canUseRequestOverride('signature_flow')).toBe(true)
	})

	it.each([
		['missing', undefined],
		['non-boolean', 'true'],
		['null', null],
	])('denies request overrides when the loaded entry has a %s flag', async (_label, flag) => {
		vi.mocked(loadState).mockReturnValueOnce({ policies: { signature_flow: loadedPolicy(flag) } })

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()

		expect(store.canUseRequestOverride('signature_flow')).toBe(false)
	})

	it('denies request overrides when the backend explicitly disallows them', async () => {
		vi.mocked(loadState).mockReturnValueOnce({ policies: { signature_flow: loadedPolicy(false) } })

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()

		expect(store.canUseRequestOverride('signature_flow')).toBe(false)
	})

	it('allows request overrides only when the backend explicitly grants them', async () => {
		vi.mocked(loadState).mockReturnValueOnce({ policies: { signature_flow: loadedPolicy(true) } })

		const { usePoliciesStore } = await import('../../store/policies.ts')
		const store = usePoliciesStore()

		expect(store.canUseRequestOverride('signature_flow')).toBe(true)
		expect(store.canUseRequestOverride('add_footer')).toBe(false)
	})
})
