<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

/** A reserved external private-key operation has an unknown outcome. */
final class ExternalSigningOutcomeUncertainException extends \DomainException {
}
