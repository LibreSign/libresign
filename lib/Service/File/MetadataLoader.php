<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use OCA\Libresign\Db\File;
use OCA\Libresign\Service\FolderService;
use OCP\Files\IMimeTypeDetector;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use stdClass;

class MetadataLoader {
	public function __construct(
		private FolderService $folderService,
		private IMimeTypeDetector $mimeTypeDetector,
		private IURLGenerator $urlGenerator,
		private FileContentProvider $contentProvider,
		private LoggerInterface $logger,
	) {
	}

	public function loadMetadata(?File $file, stdClass $fileData): void {
		if (!$file instanceof File) {
			return;
		}

		$rawMetadata = $file->getMetadata() ?? [];

		try {
			$fileNode = $this->getFileNode($file);
			$metadata = $rawMetadata;

			if (method_exists($fileNode, 'getSize')) {
				$fileData->size = $fileNode->getSize();
			}

			if (method_exists($fileNode, 'getMimeType')) {
				$fileData->mime = $fileNode->getMimeType();
			} else {
				$content = $this->contentProvider->getContentFromLibresignFile($file);
				$fileData->mime = $this->mimeTypeDetector->detectString($content);
			}

			$fileData->pages = $this->getPages($file);
			$fileData->totalPages = (int)($metadata['p'] ?? count($fileData->pages ?? []));
			$fileData->pdfVersion = (string)($metadata['pdfVersion'] ?? '');

			$metadata = ValidationMetadataNormalizer::normalize($metadata, $file->getName(), $fileData->totalPages);
			$fileData->metadata = $metadata;
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to load file metadata: ' . $e->getMessage());
		}

		$fileData->size ??= 0;
		$fileData->totalPages ??= 0;
		$fileData->pdfVersion ??= '';
		$fileData->metadata = ValidationMetadataNormalizer::normalize(
			is_array($fileData->metadata ?? null) ? $fileData->metadata : $rawMetadata,
			$file->getName(),
			(int)$fileData->totalPages,
		);
	}

	/**
	 * Get file node from File entity
	 *
	 * @throws \OCA\Libresign\Exception\LibresignException
	 */
	private function getFileNode(File $file): \OCP\Files\File|\OCP\Files\Folder {
		$nodeId = $file->getSignedNodeId();
		if (!$nodeId) {
			$nodeId = $file->getNodeId();
		}

		$fileNode = $this->folderService->getReadableNodeById($file->getUserId(), $nodeId);

		if (!$fileNode instanceof \OCP\Files\File && !$fileNode instanceof \OCP\Files\Folder) {
			throw new \OCA\Libresign\Exception\LibresignException('File not found', 404);
		}

		return $fileNode;
	}

	/**
	 * Get pages array with URLs and resolutions
	 *
	 * @return array<int, array{number: int, url: string, resolution: mixed}>
	 */
	private function getPages(File $file): array {
		$return = [];

		$metadata = $file->getMetadata();
		$pageCount = $metadata['p'] ?? 0;

		for ($page = 1; $page <= $pageCount; $page++) {
			$return[] = [
				'number' => $page,
				'url' => $this->urlGenerator->linkToRoute('libresign.page.getPdf', [
					'uuid' => $file->getUuid(),
					'page' => $page,
				]),
				'resolution' => $metadata['d'][$page - 1] ?? null,
			];
		}

		return $return;
	}
}
