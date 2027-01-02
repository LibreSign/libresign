<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

/** The signed copy link is unknown, expired, revoked or no longer eligible. */
final class SignedCopyAccessDeniedException extends \RuntimeException {
}
