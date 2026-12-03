<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

/** An operation that may safely be retried without repeating an ambiguous signature. */
final class SigningDeferredException extends LibresignException {
}
