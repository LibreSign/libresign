<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;

interface PublicationPreparation {
	public function prepare(
		FileEntity $file,
		SignRequest $signRequest,
		string $actorId,
		string $sessionId,
		#[\SensitiveParameter] string $expectedCertificatePem,
	): PublicationContext;
}
