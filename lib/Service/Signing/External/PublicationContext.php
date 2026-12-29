<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\SignRequest;
use OCP\Files\File as NextcloudFile;

final readonly class PublicationContext {
	public function __construct(
		public FileEntity $file,
		public SignRequest $signRequest,
		public string $actorId,
		public string $sessionId,
		public int $sessionRevision,
		public DocumentRevision $document,
		public NextcloudFile $output,
		public string $signedHash,
		#[\SensitiveParameter] public string $certificatePem,
		public string $driverId,
		public ?SignedFileUpdate $update = null,
		#[\SensitiveParameter] public ?string $pendingContent = null,
	) {
	}
}
