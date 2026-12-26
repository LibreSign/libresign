/*!
 * SPDX-FileCopyrightText: 2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { reactive, toRefs } from 'vue'

/**
 * @typedef {Record<string, unknown> & {
 * 	locale?: string
 * 	files_list_grid_view?: boolean
 * 	policy_workbench_catalog_compact_view?: boolean
 * 	policy_workbench_catalog_collapsed?: boolean
 * 	policy_workbench_category_collapsed_state?: {
 * 		'who-can-sign'?: boolean
 * 		'how-signing-works'?: boolean
 * 		'signer-experience'?: boolean
 * 		'what-gets-recorded'?: boolean
 * 		'time-and-limits'?: boolean
 * 		'trust-and-verification'?: boolean
 * 		'system-behavior'?: boolean
 * 	}
 * 	files_list_signer_identify_tab?: string
 * 	crl_filters?: { serialNumber?: string, status?: string | null, owner?: string }
 * 	crl_sort?: { sortBy?: string | null, sortOrder?: 'ASC' | 'DESC' | null }
 * 	id_docs_filters?: { owner?: string, status?: string | null }
 * 	id_docs_sort?: { sortBy?: string | null, sortOrder?: string | null }
 * 	warn_without_visible_signature_fields?: boolean
 * 	skip_direct_sign_confirmation?: boolean
 * 	signers_hide_signed?: boolean
 * }} UserConfigState
 */

export const useUserConfigStore = defineStore('userconfig', () => {
	const config = reactive(/** @type {UserConfigState} */ (loadState('libresign', 'config', {})))

	const onUpdate = (key, value) => {
		config[key] = value
	}

	const update = async (key, value) => {
		onUpdate(key, value)

		await axios.put(generateOcsUrl('/apps/libresign/api/v1/account/config/{key}', { key }), {
			value,
		})
	}

	return {
		...toRefs(config),
		onUpdate,
		update,
	}
})
