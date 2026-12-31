/*!
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as authModule from '@nextcloud/auth'
import type * as initialStateModule from '@nextcloud/initial-state'
import type * as routerModuleTypes from '@nextcloud/router'
import type { MockedFunction } from 'vitest'
import type {
	RouteLocationNormalized,
	Router,
	RouteRecordNormalized,
} from 'vue-router'
import type * as isExternalModuleTypes from '../../helpers/isExternal.js'
import type * as selectActionModuleTypes from '../../helpers/SelectAction.js'

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

// Mock @nextcloud packages that router components may import
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn(),
		post: vi.fn(),
		put: vi.fn(),
		delete: vi.fn(),
	},
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: vi.fn(() => ({
		uid: 'test-user',
		displayName: 'Test User',
	})),
	getRequestToken: vi.fn(() => 'test-csrf-token'),
}))

vi.mock('@nextcloud/files', () => ({
	formatFileSize: vi.fn((size) => `${size} B`),
}))

vi.mock('@nextcloud/logger', () => ({
	getLogger: vi.fn(() => ({
		error: vi.fn(),
		warn: vi.fn(),
		info: vi.fn(),
		debug: vi.fn(),
	})),
	getLoggerBuilder: vi.fn(() => ({
		setApp: vi.fn().mockReturnThis(),
		detectUser: vi.fn().mockReturnThis(),
		build: vi.fn(() => ({
			error: vi.fn(),
			warn: vi.fn(),
			info: vi.fn(),
			debug: vi.fn(),
		})),
	})),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn(() => ''),
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((path: string) => path),
	getRootUrl: vi.fn(() => ''),
}))

vi.mock('../../helpers/isExternal.js', () => ({
	isExternal: vi.fn(() => false),
}))

vi.mock('../../helpers/SelectAction.js', () => ({
	selectAction: vi.fn(() => null),
}))

const makeRoute = (overrides: Partial<RouteLocationNormalized>): RouteLocationNormalized => ({
	fullPath: overrides.fullPath ?? '',
	hash: overrides.hash ?? '',
	matched: overrides.matched ?? [],
	meta: overrides.meta ?? {},
	name: overrides.name,
	params: overrides.params ?? {},
	path: overrides.path ?? '/',
	query: overrides.query ?? {},
	redirectedFrom: overrides.redirectedFrom,
})

describe('router business rules', () => {
	let router: Router
	let loadState: MockedFunction<typeof initialStateModule.loadState>
	let generateUrl: MockedFunction<typeof routerModuleTypes.generateUrl>
	let getRootUrl: MockedFunction<typeof routerModuleTypes.getRootUrl>
	let getCurrentUser: MockedFunction<typeof authModule.getCurrentUser>
	let isExternal: MockedFunction<typeof isExternalModuleTypes.isExternal>
	let selectAction: MockedFunction<typeof selectActionModuleTypes.selectAction>
	const getRoutes = (): RouteRecordNormalized[] => router.getRoutes()

	beforeAll(async () => {
		const { getCurrentUser: getCurrentUserModule } = await import('@nextcloud/auth')
		const { loadState: loadStateModule } = await import('@nextcloud/initial-state')
		const { generateUrl: generateUrlModule, getRootUrl: getRootUrlModule } = await import('@nextcloud/router')
		const { isExternal: isExternalModule } = await import('../../helpers/isExternal.js')
		const { selectAction: selectActionModule } = await import('../../helpers/SelectAction.js')

		getCurrentUser = getCurrentUserModule as MockedFunction<typeof getCurrentUserModule>
		loadState = loadStateModule as MockedFunction<typeof loadStateModule>
		generateUrl = generateUrlModule as MockedFunction<typeof generateUrlModule>
		getRootUrl = getRootUrlModule as MockedFunction<typeof getRootUrlModule>
		isExternal = isExternalModule as MockedFunction<typeof isExternalModule>
		selectAction = selectActionModule as MockedFunction<typeof selectActionModule>

		const routerModule = await import('../../router/router.ts')
		router = routerModule.default as Router
	})

	beforeEach(() => {
		vi.clearAllMocks()
		getCurrentUser.mockReturnValue({
			uid: 'test-user',
			displayName: 'Test User',
		} as ReturnType<typeof getCurrentUser>)
		loadState.mockReturnValue('')
		generateUrl.mockImplementation((path) => path)
		getRootUrl.mockReturnValue('')
		isExternal.mockReturnValue(false)
		selectAction.mockReturnValue(null)
	})

	afterEach(() => {
		vi.clearAllMocks()
	})

	describe('public routes structure', () => {
		it('has public sign route with uuid parameter', () => {
			const route = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid')
			expect(route).toBeDefined()
			expect((route as RouteRecordNormalized).path).toContain('uuid')
		})

		it('has public validation route with uuid parameter', () => {
			const route = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/validation/:uuid')
			expect(route).toBeDefined()
		})

		it('public routes use dynamic component imports', () => {
			const publicRoutes = getRoutes().filter((r: RouteRecordNormalized) => r.path.startsWith('/p/'))
			publicRoutes.forEach((route: RouteRecordNormalized) => {
				// Skip redirect-only routes (they don't have components)
				if (route.redirect) {
					return
				}
				const component = route.components?.default
				if (component) {
					expect(typeof component).toBe('function')
				}
			})
		})
	})

	describe('sign route redirect', () => {
		it('has redirect function for /p/sign/:uuid route', () => {
			const signRoute = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid')
			expect(signRoute).toBeDefined()
			expect(signRoute?.redirect).toBeDefined()
			expect(typeof signRoute?.redirect).toBe('function')
		})

		it('redirects to action route when action is determined', () => {
			selectAction.mockReturnValue('CreateAccountExternal')
			loadState.mockReturnValue('some-action')

			const signRoute = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid')
			const redirectFn = signRoute?.redirect as (to: RouteLocationNormalized) => { name: string, params: Record<string, string> }

			const to = makeRoute({ name: undefined, params: { uuid: 'test-uuid' } })
			const result = redirectFn(to)

			expect(result).toEqual({
				name: 'CreateAccountExternal',
				params: { uuid: 'test-uuid' },
			})
		})

		it('redirects to SignPDFExternal when no action', () => {
			selectAction.mockReturnValue(null)
			loadState.mockReturnValue('')

			const signRoute = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid')
			const redirectFn = signRoute?.redirect as (to: RouteLocationNormalized) => { name: string, params: Record<string, string> }

			const to = makeRoute({ name: undefined, params: { uuid: 'test-uuid' } })
			const result = redirectFn(to)

			expect(result).toEqual({
				name: 'SignPDFExternal',
				params: { uuid: 'test-uuid' },
			})
		})
	})

	describe('route parameter handling', () => {
		it('handles valid UUID in sign route', () => {
			const route = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid/pdf')
			expect(route).toBeDefined()
			expect((route as RouteRecordNormalized).path).toContain('uuid')
		})

		it('handles numeric parameter in validation route', () => {
			const resolved = router.resolve({
				path: '/p/validation/12345',
			})

			expect(resolved.params.uuid).toBeDefined()
		})
	})

	describe('internal vs external route separation', () => {
		it('internal routes do not start with /p/', () => {
			const internalRoutes = getRoutes().filter((r: RouteRecordNormalized) => !r.path.startsWith('/p/'))

			expect(internalRoutes.length).toBeGreaterThan(0)
			internalRoutes.forEach((route: RouteRecordNormalized) => {
				expect(route.path).not.toMatch(/^\/p\//)
			})
		})

		it('all public routes start with /p/', () => {
			const publicRoutes = getRoutes().filter((r: RouteRecordNormalized) => r.path.startsWith('/p/'))

			expect(publicRoutes.length).toBeGreaterThan(0)
			publicRoutes.forEach((route: RouteRecordNormalized) => {
				expect(route.path).toMatch(/^\/p\//)
			})
		})
	})

	describe('component lazy loading', () => {
		it('uses dynamic imports for main views', () => {
			const signPdfRoute = getRoutes().find((r: RouteRecordNormalized) => r.name === 'SignPDFExternal')

			expect(signPdfRoute).toBeDefined()
				const component = signPdfRoute?.components?.default
				expect(typeof component).toBe('function')
		})

		it('dynamic component returns thenable', async () => {
			const validationRoute = getRoutes().find((r: RouteRecordNormalized) => r.name === 'ValidationFileExternal')

				const component = validationRoute?.components?.default
				expect(component).toBeDefined()
				const componentImport = (component as () => Promise<unknown>)()
			expect(componentImport).toHaveProperty('then')
			await expect(componentImport).resolves.toBeDefined()
		})
	})

	describe('route props configuration', () => {
		it('passes props to routed components', () => {
			// /p/sign/:uuid is now a redirect-only route, test /p/sign/:uuid/pdf instead
			const signRoute = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/sign/:uuid/pdf')

				expect(signRoute).toBeDefined()
				const props = (signRoute as RouteRecordNormalized).props
				// Vue Router normalizes `props: true` to `{default: true}` internally
				expect(typeof props === 'object' && props !== null && props.default === true).toBe(true)
		})

		it('enables param passing to component', () => {
			const validationRoute = getRoutes().find((r: RouteRecordNormalized) => r.path === '/p/validation/:uuid')

				expect(validationRoute).toBeDefined()
				const props = (validationRoute as RouteRecordNormalized).props
				// Vue Router normalizes `props: true` to `{default: true}` internally
				expect(typeof props === 'object' && props !== null && props.default === true).toBe(true)
		})
	})

	describe('router history mode', () => {
		it('uses history mode for clean URLs', () => {
			expect(router.options.history).toBeDefined()
		})

		it('sets correct link active class', () => {
			const linkActiveClass = router.options?.linkActiveClass
			expect(linkActiveClass).toBeDefined()
			expect(linkActiveClass).toBe('active')
		})
	})

	describe('browser address when the router loads', () => {
		const initialAddress = window.location.href

		const loadRouterAt = async (address: string) => {
			vi.resetModules()
			window.history.replaceState(null, '', address)
			const { default: pageRouter } = await import('../../router/router.ts')
			return pageRouter
		}
		const currentAddress = () => window.location.pathname + window.location.search

		afterEach(() => {
			window.history.replaceState(null, '', initialAddress)
		})

		it.each([
			'/apps/files/files/98?dir=/&opendetails=true',
			'/apps/libresign-other/files',
		])('keeps the address of another app: %s', async (address) => {
			const pageRouter = await loadRouterAt(address)

			expect(currentAddress()).toBe(address)
			expect(pageRouter.resolve({ name: 'ValidationFileExternal', params: { uuid: 'test-uuid' } }).href)
				.toBe('/apps/libresign/p/validation/test-uuid')
		})

		it.each([
			['/apps/libresign', '/'],
			['/apps/libresign/f/validation?from=menu', '/f/validation?from=menu'],
		])('follows the address of a LibreSign page: %s', async (address, location) => {
			const pageRouter = await loadRouterAt(address)

			expect(pageRouter.options.history.location).toBe(location)
			await pageRouter.push({ name: 'ValidationFile', params: { uuid: 'test-uuid' } })
			expect(currentAddress()).toBe('/apps/libresign/f/validation/test-uuid')
		})
	})

	describe('root routes redirection based on can_request_sign', () => {
		const rootPaths = [
			{ path: '/', description: 'root path /' },
			{ path: '/f/', description: 'root path /f/' },
		]

		describe.each(rootPaths)('$description', ({ path }) => {
			it.each([
				{ canRequestSign: true, expectedRoute: 'requestFiles', description: 'when user can create signature requests' },
				{ canRequestSign: false, expectedRoute: 'fileslist', description: 'when user cannot create signature requests' },
				{ canRequestSign: undefined, expectedRoute: 'fileslist', description: 'by default when can_request_sign is undefined' },
			])('redirects to $expectedRoute $description', ({ canRequestSign, expectedRoute }) => {
				loadState.mockImplementation((app, key, defaultValue) => {
					if (key === 'can_request_sign') {
						return canRequestSign !== undefined ? canRequestSign : defaultValue
					}
					return defaultValue
				})

				const route = getRoutes().find((r: RouteRecordNormalized) => r.path === path)
				expect(route).toBeDefined()
				expect(route?.redirect).toBeDefined()

				const redirectFn = route?.redirect as () => { name: string }
				const result = redirectFn()

				expect(result).toEqual({ name: expectedRoute })
			})
		})
	})

	describe('initial action provided by the server', () => {
		const loadRouterForPage = async (actionState: number | undefined) => {
			vi.resetModules()
			const { loadState: freshLoadState } = await import('@nextcloud/initial-state')
			const { selectAction: freshSelectAction } = await import('../../helpers/SelectAction.js')
			const { initialActionCode } = await import('../../helpers/ActionMapping.ts')
			const pageLoadState = freshLoadState as MockedFunction<typeof freshLoadState>
			const pageSelectAction = freshSelectAction as MockedFunction<typeof freshSelectAction>
			pageLoadState.mockImplementation((app, key, defaultValue) => key === 'action' && actionState !== undefined ? actionState : defaultValue)
			pageSelectAction.mockReturnValue('TestAction')
			const { default: pageRouter } = await import('../../router/router.ts')
			pageRouter.addRoute({ path: '/f/test-start', name: 'TestStart', component: {} })
			pageRouter.addRoute({ path: '/f/test-action', name: 'TestAction', component: {} })
			return { pageRouter, pageSelectAction, initialActionCode }
		}

		it('applies the action on the first navigation when the page has no legacy initial state input', async () => {
			expect(document.querySelector('#initial-state-libresign-action')).toBeNull()
			const { pageRouter, pageSelectAction, initialActionCode } = await loadRouterForPage(1500)

			await pageRouter.push('/f/test-start')

			expect(pageSelectAction).toHaveBeenCalledWith(1500, expect.anything(), expect.anything())
			expect(initialActionCode.value).toBe(1500)
			expect(pageRouter.currentRoute.value.name).toBe('TestAction')
		})

		it('applies the action only once', async () => {
			const { pageRouter, pageSelectAction } = await loadRouterForPage(1500)
			await pageRouter.push('/f/test-start')
			pageSelectAction.mockClear()

			await pageRouter.push('/f/test-start')

			expect(pageSelectAction).not.toHaveBeenCalled()
			expect(pageRouter.currentRoute.value.name).toBe('TestStart')
		})

		it('keeps the requested route when the page provides no action', async () => {
			const { pageRouter, pageSelectAction, initialActionCode } = await loadRouterForPage(undefined)

			await pageRouter.push('/f/test-start')

			expect(pageSelectAction).not.toHaveBeenCalled()
			expect(initialActionCode.value).toBe(0)
			expect(pageRouter.currentRoute.value.name).toBe('TestStart')
		})
	})
})
