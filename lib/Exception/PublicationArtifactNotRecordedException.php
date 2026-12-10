<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Exception;

/** The new artifact's journal write did not begin or was rolled back before commit. */
final class PublicationArtifactNotRecordedException extends \RuntimeException {
	public function __construct(\Throwable $cause) {
		parent::__construct('CSC publication artifact was not recorded', 0, $cause);
	}
}
