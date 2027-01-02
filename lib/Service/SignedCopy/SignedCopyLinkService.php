<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\SignedCopy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;

/**
 * Turns the sign requests of one recipient into one access link per signed
 * document. Only documents that belong to the completed request are linked:
 * a sign request that points elsewhere is skipped, so a mail never reaches a
 * document the recipient was not part of.
 */
class SignedCopyLinkService {
	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private FileMapper $fileMapper,
		private SignedCopyAccessService $accessService,
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * @param list<int> $signRequestIds
	 * @return list<array{name: string, url: string}>
	 * @throws SignedCopyAccessDeniedException when no document can be linked
	 */
	public function build(FileEntity $request, array $signRequestIds, int $validityDays): array {
		$links = [];
		foreach ($signRequestIds as $signRequestId) {
			try {
				$signRequest = $this->signRequestMapper->getById($signRequestId);
				$document = $this->fileMapper->getById((int)$signRequest->getFileId());
				if ($document->getId() !== $request->getId() && $document->getParentFileId() !== $request->getId()) {
					continue;
				}
				$token = $this->accessService->issue($signRequest, $validityDays);
			} catch (DoesNotExistException|SignedCopyAccessDeniedException) {
				continue;
			}
			$links[] = [
				'name' => $document->getName(),
				'url' => $this->urlGenerator->linkToRouteAbsolute('libresign.download.signedCopy', ['token' => $token]),
			];
		}
		if ($links === []) {
			throw new SignedCopyAccessDeniedException();
		}
		return $links;
	}
}
