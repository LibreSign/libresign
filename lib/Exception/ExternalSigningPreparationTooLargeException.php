<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

/** New signing preparation cannot fit within the supported storage budget. */
final class ExternalSigningPreparationTooLargeException extends \InvalidArgumentException {
}
