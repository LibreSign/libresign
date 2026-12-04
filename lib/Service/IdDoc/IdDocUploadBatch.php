<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/** Tracks side effects owned by one upload transaction, never pre-existing storage nodes. */
final class IdDocUploadBatch {
	/** @var list<Node> */
	private array $nodes = [];
	/** @var list<File> */
	private array $files = [];
	/** @var list<SignRequest> */
	private array $requests = [];

	public function trackNode(Node $node): void {
		$this->nodes[] = $node;
	}

	public function trackFile(File $file): void {
		$this->files[] = $file;
	}

	public function trackRequest(SignRequest $request): void {
		$this->requests[] = $request;
	}

	public function rollbackStorage(LoggerInterface $logger): void {
		foreach (array_reverse($this->nodes) as $node) {
			try {
				$node->delete();
			} catch (\Throwable $e) {
				$logger->error('Unable to remove newly created identification document after upload failure', ['exception' => $e]);
			}
		}
	}

	public function invalidateCaches(FileMapper $files, SignRequestMapper $requests, LoggerInterface $logger): void {
		foreach ($this->files as $file) {
			try {
				$files->invalidateCachedEntity($file);
			} catch (\Throwable $e) {
				$logger->warning('Unable to invalidate identification document file cache after rollback', ['exception' => $e]);
			}
		}
		foreach ($this->requests as $request) {
			try {
				$requests->invalidateCachedEntity($request);
			} catch (\Throwable $e) {
				$logger->warning('Unable to invalidate identification document request cache after rollback', ['exception' => $e]);
			}
		}
	}
}
