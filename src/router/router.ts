/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Router, RouteRecordRaw, RouterHistory } from 'vue-router'

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { createMemoryHistory, createRouter, createWebHistory } from 'vue-router'
import { initialActionCode } from '../helpers/ActionMapping.ts'
import { isExternal } from '../helpers/isExternal.ts'
import { selectAction } from '../helpers/SelectAction.ts'

/**
 * Generate Vue Router base url
 */
function generateWebBasePath(): string {
	// if index.php is in the url AND we got this far, then it's working:
	// let's keep using index.php in the url
	const webRootWithIndexPHP = getRootUrl() + '/index.php'
	const doesURLContainIndexPHP = window.location.pathname.startsWith(webRootWithIndexPHP)
	return generateUrl('/apps/libresign', {}, {
		noRewrite: doesURLContainIndexPHP,
	})
}

/**
 * Create the router history for the current page
 *
 * The Files sidebar tab imports this router as well. There, a web history would
 * rewrite the address of the Files page to one below the LibreSign base path, so
 * other apps get a memory history, which still resolves LibreSign addresses.
 */
function createHistory(): RouterHistory {
	const base = generateWebBasePath()
	const { pathname } = window.location
	const isLibreSignPage = pathname === base || pathname.startsWith(base + '/')
	return isLibreSignPage ? createWebHistory(base) : createMemoryHistory(base)
}

function canAccessPoliciesWorkbench(): boolean {
	const config = loadState<{ can_manage_group_policies?: boolean }>('libresign', 'config', {})
	return getCurrentUser()?.isAdmin === true || config.can_manage_group_policies === true
}

const routes: RouteRecordRaw[] = [
	// public
	{
		path: '/p/sign/:uuid',
		redirect: (to) => {
			const action = selectAction(loadState('libresign', 'action', 0), to, { path: '/' })
			if (action) {
				return {
					name: action,
					params: to.params as Record<string, string>,
				}
			}
			return {
				name: 'SignPDFExternal',
				params: to.params as Record<string, string>,
			}
		},
	},
	{
		path: '/p/sign/:uuid/pdf',
		name: 'SignPDFExternal',
		component: () => import('../views/SignPDF/SignPDF.vue'),
		props: true,
	},
	{
		path: '/p/sign/:uuid/sign-in',
		name: 'CreateAccountExternal',
		component: () => import('../views/CreateAccount.vue'),
		props: true,
	},
	{
		path: '/p/error',
		name: 'DefaultPageErrorExternal',
		component: () => import('../views/DefaultPageError.vue'),
		props: true,
	},
	{
		path: '/p/sign/:uuid/renew/email',
		name: 'RenewEmailExternal',
		component: () => import('../views/RenewEmail.vue'),
	},
	{
		path: '/p/validation/:uuid',
		name: 'ValidationFileExternal',
		component: () => import('../views/Validation.vue'),
		props: true,
	},
	{
		path: '/validation/:uuid',
		name: 'ValidationFileShortUrl',
		component: () => import('../views/Validation.vue'),
		props: true,
	},
	{
		path: '/p/incomplete',
		name: 'IncompleteExternal',
		meta: {
			hideLeftSidebar: true,
		},
		beforeEnter: (to, from, next) => {
			const action = selectAction(loadState('libresign', 'action', 0), to, from)
			if (action) {
				if (to.name !== 'IncompleteExternal') {
					next({
						name: action,
						params: to.params as Record<string, string>,
					})
					return
				}
			}
			next()
		},
		component: () => import('../views/IncompleteCertification.vue'),
	},

	// internal pages
	{
		path: '/f/',
		redirect: () => {
			const canRequestSign = loadState('libresign', 'can_request_sign', false)
			return { name: canRequestSign ? 'requestFiles' : 'fileslist' }
		},
	},
	{
		path: '/',
		redirect: () => {
			const canRequestSign = loadState('libresign', 'can_request_sign', false)
			return { name: canRequestSign ? 'requestFiles' : 'fileslist' }
		},
	},
	{
		path: '/f/incomplete',
		name: 'Incomplete',
		meta: {
			hideLeftSidebar: true,
		},
		beforeEnter: (to, from, next) => {
			const action = selectAction(loadState('libresign', 'action', 0), to, from)
			if (action) {
				if (to.name !== 'Incomplete') {
					next({
						name: action,
						params: to.params as Record<string, string>,
					})
					return
				}
			}
			next()
		},
		component: () => import('../views/IncompleteCertification.vue'),
	},
	{
		path: '/f/validation',
		name: 'validation',
		component: () => import('../views/Validation.vue'),
	},
	{
		path: '/f/validation/:uuid',
		name: 'ValidationFile',
		component: () => import('../views/Validation.vue'),
		props: true,
	},
	{
		path: '/f/filelist/sign',
		name: 'fileslist',
		component: () => import('../views/FilesList/FilesList.vue'),
	},
	{
		path: '/f/request',
		name: 'requestFiles',
		beforeEnter: (to, from, next) => {
			if (!loadState('libresign', 'can_request_sign', false)) {
				return { path: '/' }
			}
			next()
		},
		component: () => import('../views/Request.vue'),
	},
	{
		path: '/f/sign/:uuid/pdf',
		name: 'SignPDF',
		component: () => import('../views/SignPDF/SignPDF.vue'),
		props: true,
	},
	{
		path: '/f/id-docs/approve/:uuid',
		name: 'IdDocsApprove',
		component: () => import('../views/SignPDF/SignPDF.vue'),
		props: true,
	},
	{
		path: '/f/account',
		name: 'Account',
		component: () => import('../views/Account/Account.vue'),
	},
	{
		path: '/f/certificates',
		name: 'MyCertificates',
		component: () => import('../views/Certificates/MyCertificates.vue'),
	},
	{
		path: '/f/preferences',
		name: 'Preferences',
		component: () => import('../views/Preferences/Preferences.vue'),
	},
	{
		path: '/f/policies',
		name: 'Policies',
		beforeEnter: () => {
			if (!canAccessPoliciesWorkbench()) {
				return { path: '/' }
			}

			return true
		},
		component: () => import('../views/Policies/Policies.vue'),
	},
	{
		path: '/f/docs/id-docs/validation',
		name: 'DocsIdDocsValidation',
		component: () => import('../views/Documents/IdDocsValidation.vue'),
	},
	{
		path: '/f/crl/management',
		name: 'CrlManagement',
		component: () => import('../views/CrlManagement/CrlManagement.vue'),
	},
	{
		path: '/f/create-password',
		name: 'CreatePassword',
		component: () => import('../views/CreatePassword.vue'),
	},
	{
		path: '/f/reset-password',
		name: 'ResetPassword',
		component: () => import('../views/ResetPassword.vue'),
	},
]

const router: Router = createRouter({
	history: createHistory(),
	linkActiveClass: 'active',
	routes,
})

let initialActionApplied = false

router.beforeEach((to, from) => {
	let action
	if (!initialActionApplied) {
		initialActionApplied = true
		const actionValue = loadState<number | null>('libresign', 'action', null)
		if (actionValue !== null) {
			initialActionCode.value = actionValue
			action = selectAction(actionValue, to, from)
		}
	}
	if (Object.hasOwn(to, 'name') && typeof to.name === 'string' && !to.name.endsWith('External') && isExternal(to, from)) {
		return {
			name: to.name + 'External',
			params: to.params as Record<string, string>,
		}
	}
	if (action) {
		return {
			name: action,
			params: to.params as Record<string, string>,
		}
	}
	return true
})

export default router
