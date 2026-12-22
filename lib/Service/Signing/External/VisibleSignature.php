<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Signing\External;

use OCA\Libresign\DataObjects\VisibleElementAssoc;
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
	public function select(AuthorizedRequest $signer, array $elements): ?VisibleElementAssoc {
		$field = $this->fileElements->getByFileIdAndSignRequestId($signer->file->getId(), $signer->signRequest->getId())[0] ?? null;
		if ($field === null && $elements === []) {
			return null;
		}
		$drawsSignature = $this->signerElements->canCreateSignature();
		if ($field !== null && $elements === []) {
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
		} catch (LibresignException $exception) {
			throw new ExternalSigningVisibleSignatureMissingException('The visible signature could not be read', 0, $exception);
		}
	}
}
