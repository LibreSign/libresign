<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

/** Classification at the provider's private-key submission boundary. */
enum SubmissionFailure: string {
	case NOT_SUBMITTED = 'not_submitted';
	case UNCERTAIN = 'uncertain';
}
