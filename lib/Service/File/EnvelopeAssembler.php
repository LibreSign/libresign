<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use DateTimeInterface;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SignatureRejection\RejectionViewer;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionVisibilityService;
use OCP\IURLGenerator;
use OCP\IUser;
use Psr\Log\LoggerInterface;

class EnvelopeAssembler {
	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodService $identifyMethodService,
		private FileMapper $fileMapper,
		private FolderService $folderService,
		private IURLGenerator $urlGenerator,
		private SignersLoader $signersLoader,
		private ?CertificateChainService $certificateChainService,
		private \OCA\Libresign\Handler\SignEngine\Pkcs12Handler $pkcs12Handler,
		private LoggerInterface $logger,
		private FileElementService $fileElementService,
		private SignatureRejectionVisibilityService $signatureRejectionVisibilityService,
	) {
	}

	public function buildEnvelopeChildData(File $childFile, \OCA\Libresign\Service\File\FileResponseOptions $options): \stdClass {
		$fileData = new \stdClass();
		$fileData->id = $childFile->getId();
		$fileData->uuid = $childFile->getUuid();
		$fileData->name = $childFile->getName();
		$fileData->status = $childFile->getStatus();
		$fileData->statusText = $this->fileMapper->getTextOfStatus($childFile->getStatus());
		$fileData->nodeId = $childFile->getNodeId();
		$fileData->file = $this->urlGenerator->linkToRoute('libresign.page.getPdf', ['uuid' => $childFile->getUuid()]);
		$childMetadata = $childFile->getMetadata() ?? [];
		$fileData->totalPages = (int)($childMetadata['p'] ?? 0);
		$fileData->pdfVersion = (string)($childMetadata['pdfVersion'] ?? '');

		$childMetadata = ValidationMetadataNormalizer::normalize($childMetadata, $childFile->getName(), $fileData->totalPages);
		$fileData->metadata = $childMetadata;

		$nodeId = $childFile->getSignedNodeId() ?: $childFile->getNodeId();
		$fileNode = $this->folderService->getReadableNodeById($childFile->getUserId(), $nodeId);
		if ($fileNode instanceof \OCP\Files\File) {
			$fileData->size = $fileNode->getSize();
			$fileData->mime = $fileNode->getMimeType();
		}
		$fileData->size ??= 0;

		$fileData->signers = [];
		$fileData->visibleElements = [];

		$signRequests = $this->signRequestMapper->getByFileId($childFile->getId());
		if ($signRequests === []) {
			return $fileData;
		}
		$signRequestIds = array_column(array_map(fn (SignRequest $sr): array => ['id' => $sr->getId()], $signRequests), 'id');
		$identifyMethodsBatch = $this->identifyMethodService
			->setIsRequest(false)
			->getIdentifyMethodsFromSignRequestIds($signRequestIds);

		// A child document follows the same rejection visibility rules as a
		// single file: the viewer must be known for every signer first.
		$isRequester = $options->getMe() instanceof IUser && $options->getMe()->getUID() === $childFile->getUserId();
		$viewer = new RejectionViewer(
			$isRequester,
			array_filter(
				$signRequests,
				fn (SignRequest $candidate): bool => $options->isViewerOfSigner($identifyMethodsBatch[$candidate->getId()] ?? []),
			),
		);
		$hiddenRejection = $this->signatureRejectionVisibilityService->hasHiddenRejection($childFile, $signRequests, $viewer);

		foreach ($signRequests as $signRequest) {
			$identifyMethods = $identifyMethodsBatch[$signRequest->getId()] ?? [];
			$identifyMethodsArray = [];
			$signerUid = null;
			foreach ($identifyMethods as $methods) {
				foreach ($methods as $identifyMethod) {
					$entity = $identifyMethod->getEntity();
					$identifyMethodsArray[] = [
						'method' => $entity->getIdentifierKey(),
						'value' => $entity->getIdentifierValue(),
						'requirement' => $entity->getRequirement(),
					];
					$signerUid ??= $entity->getUniqueIdentifier();
				}
			}

			$email = '';
			foreach ($identifyMethods[IdentifyMethodService::IDENTIFY_EMAIL] ?? [] as $identifyMethod) {
				$entity = $identifyMethod->getEntity();
				if ($entity->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL) {
					$email = $entity->getIdentifierValue();
					break;
				}
			}

			$signed = null;
			if ($signRequest->getSigned()) {
				$signed = $signRequest->getSigned()->format(DateTimeInterface::ATOM);
			}

			$displayName = $signRequest->getDisplayName();
			if ($displayName === '' && $email !== '') {
				$displayName = $email;
			}

			$signer = new \stdClass();
			$signer->signRequestId = $signRequest->getId();
			$signer->displayName = $displayName;
			$signer->email = $email;
			$signer->uid = $signerUid;
			$signer->signed = $signed;
			$this->signatureRejectionVisibilityService->presentSigner(
				$signRequest,
				$childFile,
				$viewer,
				$hiddenRejection,
			)->applyToObject($signer);
			$signer->identifyMethods = $identifyMethodsArray;
			$signer->metadata = SignerMetadataPresenter::present(
				$signRequest->getMetadata(),
				$options->isAuthenticatedAsSigner($identifyMethods),
				$isRequester,
			);
			$signer->visibleElements = [];
			$fileData->signers[] = $signer;
		}

		if ($options->isShowVisibleElements()) {
			$childMetadata = $childFile->getMetadata();
			$formattedElementsBySigner = [];
			foreach ($this->signRequestMapper->getVisibleElementsFromSigners($signRequests) as $signRequestId => $row) {
				if (empty($row)) {
					continue;
				}
				$formattedElementsBySigner[$signRequestId] = $this->fileElementService->formatVisibleElements($row, $childMetadata);
				$fileData->visibleElements = array_merge(
					$formattedElementsBySigner[$signRequestId],
					$fileData->visibleElements
				);
			}
			foreach ($fileData->signers as $signer) {
				$signer->visibleElements = $formattedElementsBySigner[$signer->signRequestId] ?? [];
			}
		}

		if ($options->isValidateFile() && $childFile->getSignedNodeId()) {
			try {
				$fileNode = $this->folderService->getReadableNodeById($childFile->getUserId(), $childFile->getSignedNodeId());
				if ($fileNode instanceof \OCP\Files\File) {
					if ($this->certificateChainService instanceof CertificateChainService) {
						$certData = $this->certificateChainService->getCertificateChain($fileNode, $childFile, $options);
					} else {
						$resource = $fileNode->fopen('rb');
						if (!is_resource($resource)) {
							throw new \RuntimeException('unable to open signed file stream');
						}
						$sha256 = $this->getSha256FromResource($resource);
						rewind($resource);
						$this->pkcs12Handler->setIsLibreSignFile($sha256 === $childFile->getSignedHash());
						$this->pkcs12Handler->setPolicyUserIdForValidation($childFile->getUserId());
						$certData = $this->pkcs12Handler->getCertificateChain($resource);
						fclose($resource);
					}
					if ($certData !== []) {
						$this->signersLoader->loadSignersFromCertData($fileData, $certData, $options->getHost());
					}
				}
			} catch (\Exception $e) {
				$this->logger->warning('Failed to load envelope child certificate chain: ' . $e->getMessage());
			}
		}

		return $fileData;
	}

	/**
	 * @param resource $resource
	 */
	private function getSha256FromResource($resource): string {
		if (!is_resource($resource)) {
			return '';
		}

		$hashContext = hash_init('sha256');
		while (!feof($resource)) {
			$buffer = fread($resource, 8192);
			if ($buffer === false) {
				break;
			}
			hash_update($hashContext, $buffer);
		}
		return hash_final($hashContext);
	}

}
