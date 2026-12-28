<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;

final class PublicationEligibility {
	public function __construct(
		private IdDocApprovalGuard $identificationDocuments,
	) {
	}

	public function assertOpen(FileEntity $file): void {
		if ($file->hasParent() || $file->isEnvelope()) {
			throw new ExternalSigningPublicationClosedException('Envelope documents cannot be published by external signing');
		}
		try {
			$current = $this->identificationDocuments->assertSignable($file);
		} catch (LibresignException $exception) {
			throw new ExternalSigningPublicationClosedException($exception->getMessage(), 0, $exception);
		}
		if ($current->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value) {
			throw new \DomainException('The document is being signed by another request');
		}
		if (!in_array($current->getStatus(), [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value], true)) {
			throw new ExternalSigningPublicationClosedException('The document can no longer be signed');
		}
	}
}
