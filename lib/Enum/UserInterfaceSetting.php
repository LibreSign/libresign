<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Enum;

/**
 * User config keys that belong to the interface and that any account may
 * change. Everything else that LibreSign stores in the user config, such as
 * the policies assigned by an administrator, is not up to the account.
 */
enum UserInterfaceSetting: string {
	case CRL_FILTERS = 'crl_filters';
	case CRL_SORT = 'crl_sort';
	case FILES_LIST_FILTER_MODIFIED = 'files_list_filter_modified';
	case FILES_LIST_FILTER_STATUS = 'files_list_filter_status';
	case FILES_LIST_GRID_VIEW = 'files_list_grid_view';
	case FILES_LIST_SIGNER_IDENTIFY_TAB = 'files_list_signer_identify_tab';
	case FILES_LIST_SORTING_DIRECTION = 'files_list_sorting_direction';
	case FILES_LIST_SORTING_MODE = 'files_list_sorting_mode';
	case ID_DOCS_FILTERS = 'id_docs_filters';
	case ID_DOCS_SORT = 'id_docs_sort';
	case POLICY_WORKBENCH_CATALOG_COLLAPSED = 'policy_workbench_catalog_collapsed';
	case POLICY_WORKBENCH_CATALOG_COMPACT_VIEW = 'policy_workbench_catalog_compact_view';
	case POLICY_WORKBENCH_CATEGORY_COLLAPSED_STATE = 'policy_workbench_category_collapsed_state';
	case SKIP_DIRECT_SIGN_CONFIRMATION = 'skip_direct_sign_confirmation';
	case WARN_WITHOUT_VISIBLE_SIGNATURE_FIELDS = 'warn_without_visible_signature_fields';
}
