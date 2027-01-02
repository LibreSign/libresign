<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\SignedCopy;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Service\FolderService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Security\ISecureRandom;

/**
 * Recipient-specific, expiring and revocable access to ONE signed document.
 *
 * A grant belongs to the recipient's own sign request, and a sign request
 * belongs to exactly one document, so a grant can never open another
 * document of the same envelope. The grant state lives in the metadata of
 * that sign request: only a hash of the secret is stored, issuing a new link
 * replaces the previous one, and revoking it (or deleting the sign request
 * or the document) ends the access. Neither the validation URL nor the
 * participant uuid is used as the credential.
 */
class SignedCopyAccessService {
	public const METADATA_KEY = 'signedCopyAccess';
	private const SECRET_LENGTH = 40;

	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private FileMapper $fileMapper,
		private FolderService $folderService,
		private ISecureRandom $secureRandom,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Issues a new token for the recipient's sign request and invalidates the
	 * previous one.
	 *
	 * @throws SignedCopyAccessDeniedException when the sign request is not eligible
	 */
	public function issue(SignRequest $signRequest, int $validityDays): string {
		$this->assertEligible($signRequest, $this->loadDocument($signRequest));

		$secret = $this->secureRandom->generate(self::SECRET_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);
		$expiresAt = $this->timeFactory->getTime() + max(1, $validityDays) * 86400;
		$this->signRequestMapper->mutateMetadata($signRequest, static function (array $metadata) use ($secret, $expiresAt): array {
			$metadata[self::METADATA_KEY] = [
				'hash' => hash('sha256', $secret),
				'expiresAt' => $expiresAt,
			];
			return $metadata;
		});
		return $signRequest->getUuid() . '.' . $secret;
	}

	/** Ends the access of the recipient. Safe to call without an issued link. */
	public function revoke(SignRequest $signRequest): void {
		$revokedAt = $this->timeFactory->getTime();
		$this->signRequestMapper->mutateMetadata($signRequest, static function (array $metadata) use ($revokedAt): array {
			if (isset($metadata[self::METADATA_KEY])) {
				$metadata[self::METADATA_KEY]['revokedAt'] = $revokedAt;
			}
			return $metadata;
		});
	}

	/** @throws SignedCopyAccessDeniedException */
	public function resolve(string $token): SignedCopyGrant {
		[$uuid, $secret] = array_pad(explode('.', $token, 2), 2, '');
		if ($uuid === '' || $secret === '') {
			throw new SignedCopyAccessDeniedException();
		}
		try {
			$signRequest = $this->signRequestMapper->getByUuidUncached($uuid);
		} catch (DoesNotExistException) {
			throw new SignedCopyAccessDeniedException();
		}

		$grant = ($signRequest->getMetadata() ?? [])[self::METADATA_KEY] ?? null;
		if (!is_array($grant)
			|| !is_string($grant['hash'] ?? null)
			|| !hash_equals($grant['hash'], hash('sha256', $secret))
			|| isset($grant['revokedAt'])
			|| (int)($grant['expiresAt'] ?? 0) <= $this->timeFactory->getTime()
		) {
			throw new SignedCopyAccessDeniedException();
		}

		$document = $this->loadDocument($signRequest);
		$this->assertEligible($signRequest, $document);
		return new SignedCopyGrant($signRequest, $document);
	}

	/** @throws SignedCopyAccessDeniedException */
	public function readSignedFile(SignedCopyGrant $grant): File {
		$nodeId = $grant->document->getSignedNodeId();
		try {
			$node = $nodeId === null
				? null
				: $this->folderService->getReadableNodeById($grant->document->getUserId(), $nodeId);
		} catch (\Exception) {
			$node = null;
		}
		if (!$node instanceof File) {
			throw new SignedCopyAccessDeniedException();
		}
		return $node;
	}

	private function loadDocument(SignRequest $signRequest): FileEntity {
		try {
			return $this->fileMapper->getById((int)$signRequest->getFileId());
		} catch (DoesNotExistException) {
			throw new SignedCopyAccessDeniedException();
		}
	}

	/**
	 * The recipient must have signed this very document, the document must be
	 * a single PDF (never an envelope container) and the whole request must
	 * be complete.
	 */
	private function assertEligible(SignRequest $signRequest, FileEntity $document): void {
		if ($signRequest->getSigned() === null || $document->isEnvelope() || $document->getSignedNodeId() === null) {
			throw new SignedCopyAccessDeniedException();
		}
		$request = $document;
		if ($document->hasParent()) {
			try {
				$request = $this->fileMapper->getById((int)$document->getParentFileId());
			} catch (DoesNotExistException) {
				throw new SignedCopyAccessDeniedException();
			}
		}
		if ($request->getStatus() !== FileStatus::SIGNED->value) {
			throw new SignedCopyAccessDeniedException();
		}
	}
}
