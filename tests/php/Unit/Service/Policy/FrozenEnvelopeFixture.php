<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Policy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Builds the envelope a document is added to after the envelope entered the
 * signing flow and returned to DRAFT, for the file policy applier tests.
 */
trait FrozenEnvelopeFixture {
	/** @return array{policy_snapshot_frozen_at: string} */
	private static function frozenMarker(): array {
		return ['policy_snapshot_frozen_at' => '2026-01-01T00:00:00+00:00'];
	}

	/**
	 * Makes $file a document of an envelope and answers $fileMapper->findEnvelope()
	 * with it.
	 *
	 * @param array<string, mixed> $snapshot Stored on the envelope itself
	 * @param array<string, mixed> $metadata Added to the envelope metadata, a freeze marker by default
	 */
	private function addToEnvelope(
		FileMapper&MockObject $fileMapper,
		File $file,
		array $snapshot,
		?array $metadata = null,
		int $status = FileStatus::DRAFT->value,
	): File {
		$envelope = new File();
		$envelope->setId(10);
		$envelope->setNodeType('envelope');
		$envelope->setStatus($status);
		$envelope->setMetadata(($metadata ?? self::frozenMarker()) + ($snapshot === [] ? [] : ['policy_snapshot' => $snapshot]));
		$file->setParentFileId(10);
		$fileMapper->method('findEnvelope')->willReturn($envelope);
		return $envelope;
	}
}
