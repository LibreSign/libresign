<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\DataObjects\VisibleElementAssoc;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureMissingException;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureOutdatedException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\Signature\SignatureImage;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserSession;

final class VisibleSignature {
	public function __construct(
		private FileElementMapper $fileElements,
		private VisibleElementValidator $validator,
		private SignerElementsService $signerElements,
		private SignatureImage $signatureImage,
		private IUserSession $userSession,
		private SessionService $session,
	) {
	}

	/** @param array<array-key, mixed> $elements */
	public function select(AuthorizedRequest $signer, array $elements, string $placement): ?VisibleElementAssoc {
		$field = $this->fieldOf($signer);
		$current = $field instanceof \OCA\Libresign\Db\FileElement ? implode(':', $this->placementOf($field)) : '';
		if ($placement !== $current) {
			throw new ExternalSigningVisibleSignatureOutdatedException('The displayed signature field has changed');
		}
		if (!$field instanceof \OCA\Libresign\Db\FileElement && $elements === []) {
			return null;
		}
		$drawsSignature = $this->signerElements->canCreateSignature();
		if ($field instanceof \OCA\Libresign\Db\FileElement && $elements === []) {
			if ($drawsSignature) {
				throw new ExternalSigningVisibleSignatureMissingException('The signer has not sent the visible signature');
			}
			return new VisibleElementAssoc($field);
		}
		$element = $elements[0] ?? null;
		if (count($elements) !== 1 || !is_array($element) || !is_int($element['documentElementId'] ?? null)
			|| ($drawsSignature && !is_int($element['profileNodeId'] ?? null))) {
			throw new \InvalidArgumentException('Invalid visible signature element');
		}
		if ($element['documentElementId'] !== $field?->getId()) {
			throw new ExternalSigningVisibleSignatureOutdatedException('The field of the visible signature has changed');
		}
		$this->session->followSignRequest($signer->signRequest->getUuid());
		try {
			$this->validator->validateVisibleElementsRelation([$element], $signer->signRequest, $this->userSession->getUser());
		} catch (LibresignException|DoesNotExistException $exception) {
			throw new ExternalSigningVisibleSignatureMissingException('The visible signature was refused', 0, $exception);
		}
		if (!$drawsSignature) {
			return new VisibleElementAssoc($field);
		}
		try {
			return new VisibleElementAssoc($field, $this->signatureImage->temporaryPathOf($element['profileNodeId']));
		} catch (LibresignException|DoesNotExistException $exception) {
			throw new ExternalSigningVisibleSignatureMissingException('The visible signature could not be read', 0, $exception);
		}
	}

	/** @param array<array-key, mixed> $elements */
	public function describe(?VisibleElementAssoc $selected, array $elements): string {
		if (!$selected instanceof \OCA\Libresign\DataObjects\VisibleElementAssoc) {
			return '';
		}
		$drawing = $selected->getTempFile();
		return json_encode([
			'field' => $this->placementOf($selected->getFileElement()),
			'drawingNodeId' => $drawing === '' ? 0 : (int)($elements[0]['profileNodeId'] ?? 0),
			'drawingSha256' => $drawing === '' ? '' : (string)hash_file('sha256', $drawing),
		], JSON_THROW_ON_ERROR);
	}

	public function isCurrent(AuthorizedRequest $signer, string $description): bool {
		$field = $this->fieldOf($signer);
		if (!$field instanceof \OCA\Libresign\Db\FileElement || $description === '') {
			return !$field instanceof \OCA\Libresign\Db\FileElement && $description === '';
		}
		/** @var array{field: list<int>, drawingNodeId: int, drawingSha256: string} $prepared */
		$prepared = json_decode($description, true, 4, JSON_THROW_ON_ERROR);
		if ($prepared['field'] !== $this->placementOf($field)) {
			return false;
		}
		if ($prepared['drawingNodeId'] === 0) {
			return true;
		}
		$this->session->followSignRequest($signer->signRequest->getUuid());
		try {
			return hash_equals($prepared['drawingSha256'], (string)hash_file('sha256', $this->signatureImage->temporaryPathOf($prepared['drawingNodeId'])));
		} catch (LibresignException|DoesNotExistException) {
			return false;
		}
	}

	private function fieldOf(AuthorizedRequest $signer): ?FileElement {
		return $this->fileElements->getByFileIdAndSignRequestId($signer->file->getId(), $signer->signRequest->getId())[0] ?? null;
	}

	/** @return list<int> */
	private function placementOf(FileElement $field): array {
		return [$field->getId(), (int)$field->getPage(), (int)$field->getLlx(), (int)$field->getLly(), (int)$field->getUrx(), (int)$field->getUry()];
	}
}
