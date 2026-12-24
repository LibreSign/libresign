<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signature;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\TemporarySignatureImageService;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

final class SignatureImage {
	public function __construct(
		private FolderService $folders,
		private SignerElementsService $signerElements,
		private TemporarySignatureImageService $temporaryImages,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	public function temporaryPathOf(int $nodeId, ?string $signatureSessionId = null): string {
		$content = $this->find($nodeId, $signatureSessionId)?->getContent();
		if (empty($content)) {
			$this->logger->error('Failed to retrieve the visible signature image.', ['nodeId' => $nodeId]);
			// TRANSLATORS Error shown when signing requires a visible signature or initials image and the signer has not defined one yet.
			throw new LibresignException($this->l10n->t('You need to define a visible signature or initials to sign this document.'));
		}
		return $this->temporaryImages->create($nodeId, $content);
	}

	private function find(int $nodeId, ?string $signatureSessionId): ?File {
		try {
			return $this->folders->getFileByNodeId($nodeId);
		} catch (\Throwable) {
			$sessionImages = $signatureSessionId === null
				? $this->signerElements->getElementsFromSession()
				: $this->signerElements->getElementsFromSession($signatureSessionId);
			foreach ($sessionImages as $sessionImage) {
				if ($sessionImage instanceof File && $sessionImage->getId() === $nodeId) {
					return $sessionImage;
				}
			}
			return null;
		}
	}
}
