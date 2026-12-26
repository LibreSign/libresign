<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\File;

use DateTimeInterface;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignerGeolocationCollectionStatus;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Enum\SignerIpGeolocationStatus;
use OCA\Libresign\Enum\SignerIpGeolocationUnavailableReason;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\ResponseDefinitions;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SignatureRejection\RejectionViewer;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionVisibilityService;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationMetadataValidator;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\Files\File as NodeFile;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;

/**
 * @psalm-import-type LibresignVisibleElement from ResponseDefinitions
 * @psalm-import-type LibresignFileSummary from ResponseDefinitions
 * @psalm-import-type LibresignDetailedFile from ResponseDefinitions
 * @psalm-import-type LibresignDetailedFileResponse from ResponseDefinitions
 * @psalm-import-type LibresignFileListItem from ResponseDefinitions
 * @psalm-import-type LibresignPagination from ResponseDefinitions
 * @psalm-import-type LibresignSignerDetail from ResponseDefinitions
 * @psalm-import-type LibresignSignerSummary from ResponseDefinitions
 * @psalm-import-type LibresignGeolocationRequirement from ResponseDefinitions
 * @psalm-import-type LibresignSignerDeviceGeolocation from ResponseDefinitions
 * @psalm-import-type LibresignSignerIpGeolocation from ResponseDefinitions
 * @psalm-import-type LibresignSignerGeolocation from ResponseDefinitions
 * @psalm-import-type LibresignSignerCertificateInfo from ResponseDefinitions
 * @psalm-import-type LibresignValidatedFile from ResponseDefinitions
 */
class FileListService {
	public function __construct(
		private SignRequestMapper $signRequestMapper,
		private IdentifyMethodService $identifyMethodService,
		private FileElementService $fileElementService,
		private FileMapper $fileMapper,
		private IURLGenerator $urlGenerator,
		private IAppConfig $appConfig,
		private IL10N $l10n,
		private IUserManager $userManager,
		private FolderService $folderService,
		private SignatureRejectionVisibilityService $signatureRejectionVisibilityService,
	) {
	}

	/**
	 * @return array{data: list<LibresignFileSummary|LibresignDetailedFile>, pagination: LibresignPagination}
	 */
	public function listAssociatedFilesOfSignFlow(
		IUser $user,
		$page = null,
		$length = null,
		array $filter = [],
		array $sort = [],
		bool $details = false,
	): array {
		$page ??= 1;
		$length ??= $this->appConfig->getValueInt(Application::APP_ID, 'length_of_page', 100);

		$return = $this->signRequestMapper->getFilesAssociatedFilesWithMe(
			$user,
			$filter,
			$page,
			$length,
			$sort,
		);

		$signers = $this->signRequestMapper->getByMultipleFileId(array_map(fn (File $file) => $file->getId(), $return['data']));
		$identifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($signers);
		$envelopes = $this->getEnvelopesByFileId($return['data']);
		if ($details) {
			$visibleElements = $this->signRequestMapper->getVisibleElementsFromSigners($signers);
			$return['data'] = $this->associateAllAndFormat($user, $return['data'], $signers, $identifyMethods, $visibleElements, $envelopes);
		} else {
			$return['data'] = $this->associateAllAndFormatSummary($user, $return['data'], $signers, $identifyMethods, $envelopes);
		}

		$return['pagination']->setRouteName('ocs.libresign.File.list');
		return [
			'data' => $return['data'],
			'pagination' => $return['pagination']->getPagination($page, $length, $filter),
		];
	}

	/**
	 * @param File[] $files
	 * @param SignRequest[] $signers
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @param array<int, File> $envelopes
	 * @return list<LibresignFileSummary>
	 */
	private function associateAllAndFormatSummary(
		IUser $user,
		array $files,
		array $signers,
		array $identifyMethods,
		array $envelopes,
	): array {
		$formattedFiles = [];
		foreach ($files as $file) {
			$fileSigners = array_filter($signers, fn (SignRequest $signer): bool => $signer->getFileId() === $file->getId());
			$formattedFiles[] = $this->formatSingleFileSummary($file, $fileSigners, $identifyMethods, $user, $envelopes[$file->getId()] ?? null);
		}
		return $formattedFiles;
	}

	public function formatSingleFile(IUser $user, File $file): array {
		$signers = $this->signRequestMapper->getByMultipleFileId([$file->getId()]);
		$identifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($signers);
		$visibleElements = $this->signRequestMapper->getVisibleElementsFromSigners($signers);
		$envelope = $this->getEnvelopesByFileId([$file])[$file->getId()] ?? null;

		return $this->formatSingleFileData($file, $signers, $identifyMethods, $visibleElements, $user, null, $envelope);
	}

	public function formatSingleFileForSignRequest(File $file, ?SignRequest $currentSignRequest = null): array {
		$signers = $this->signRequestMapper->getByMultipleFileId([$file->getId()]);
		$identifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($signers);
		$visibleElements = $this->signRequestMapper->getVisibleElementsFromSigners($signers);

		return $this->formatSingleFileData(
			$file,
			$signers,
			$identifyMethods,
			$visibleElements,
			null,
			$currentSignRequest?->getId(),
		);
	}

	/**
	 * Format multiple envelope child files for a sign request with preloaded data.
	 * Avoids N+1 queries by reusing the provided sign request collection.
	 *
	 * @param File[] $childFiles
	 * @param SignRequest[] $childSignRequests
	 * @return list<array<string, mixed>>
	 */
	public function formatEnvelopeChildFilesForSignRequest(
		array $childFiles,
		array $childSignRequests,
		?SignRequest $currentSignRequest = null,
	): array {
		$identifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($childSignRequests);
		$visibleElements = $this->signRequestMapper->getVisibleElementsFromSigners($childSignRequests);
		$signRequestsByFileId = [];
		foreach ($childSignRequests as $signRequest) {
			$signRequestsByFileId[$signRequest->getFileId()][] = $signRequest;
		}
		$currentIdentifyKey = null;
		if ($currentSignRequest instanceof SignRequest) {
			if (!isset($identifyMethods[$currentSignRequest->getId()])) {
				$currentIdentifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners([$currentSignRequest]);
				$identifyMethods += $currentIdentifyMethods;
			}
			$currentIdentifyMethods = $identifyMethods[$currentSignRequest->getId()] ?? [];
			$currentIdentifyKey = $this->buildIdentifyKey($currentIdentifyMethods);
		}

		$formatted = [];
		foreach ($childFiles as $childFile) {
			$signers = $signRequestsByFileId[$childFile->getId()] ?? [];
			$meSignRequestId = null;
			if ($currentIdentifyKey !== null) {
				foreach ($signers as $signer) {
					$signerIdentifyKey = $this->buildIdentifyKey($identifyMethods[$signer->getId()] ?? []);
					if ($signerIdentifyKey === $currentIdentifyKey) {
						$meSignRequestId = $signer->getId();
						break;
					}
				}
			}

			$formatted[] = $this->formatSingleFileData(
				$childFile,
				$signers,
				$identifyMethods,
				$visibleElements,
				null,
				$meSignRequestId,
			);
		}

		return $formatted;
	}

	/**
	 * @param File[] $files
	 * @param SignRequest[] $signers
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @param array<int, FileElement[]> $visibleElements
	 * @param array<int, File> $envelopes
	 * @return list<LibresignDetailedFile>
	 */
	private function associateAllAndFormat(
		IUser $user,
		array $files,
		array $signers,
		array $identifyMethods,
		array $visibleElements,
		array $envelopes,
	): array {
		$formattedFiles = [];
		foreach ($files as $file) {
			$fileSigners = array_filter($signers, fn (SignRequest $signer): bool => $signer->getFileId() === $file->getId());
			$formattedFiles[] = $this->formatSingleFileData($file, $fileSigners, $identifyMethods, $visibleElements, $user, null, $envelopes[$file->getId()] ?? null);
		}
		return $formattedFiles;
	}

	/**
	 * Format a single file with its signers, identifyMethods and visibleElements.
	 * Core formatting used by list and single file operations.
	 *
	 * @param SignRequest[] $signers
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @param array<int, FileElement[]> $visibleElements
	 * @return LibresignDetailedFile
	 */
	private function formatSingleFileData(
		File $fileEntity,
		array $signers,
		array $identifyMethods,
		array $visibleElements,
		?IUser $user,
		?int $meSignRequestId = null,
		?File $envelope = null,
	): array {
		$file = [
			'id' => $fileEntity->getId(),
			'nodeId' => $fileEntity->getNodeId(),
			'uuid' => $fileEntity->getUuid(),
			'name' => $fileEntity->getName(),
			'status' => $fileEntity->getStatus(),
			'metadata' => self::publicMetadata($fileEntity),
			'docmdpLevel' => $fileEntity->getDocmdpLevel(),
			'createdAt' => $fileEntity->getCreatedAt(),
			'userId' => $fileEntity->getUserId(),
			'signatureFlow' => $fileEntity->getSignatureFlow(),
			'nodeType' => $fileEntity->getNodeType(),
		];
		// The sign page formats files without a user and may be public.
		if ($user instanceof IUser) {
			$file['policySnapshotFrozen'] = FileStatusService::isPolicySnapshotFrozen($fileEntity, $envelope);
		}
		$file['signatureFlow'] = SignatureFlow::fromNumeric($file['signatureFlow'])->value;
		$file['statusText'] = $this->fileMapper->getTextOfStatus($file['status']);
		$file['requested_by'] = [
			'userId' => $file['userId'],
			'displayName' => $this->userManager->get($file['userId'])?->getDisplayName(),
		];
		$file['created_at'] = $file['createdAt']->setTimezone(new \DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
		$file['size'] = $this->getFileSize($fileEntity);

		if ($file['nodeType'] === 'envelope') {
			$file['filesCount'] = $file['metadata']['filesCount'] ?? 0;
			$file['files'] = [];
		} else {
			$file['filesCount'] = 1;
			$file['files'] = $this->formatChildFilesResponse([$fileEntity], $signers, $identifyMethods, $user, $meSignRequestId);
		}

		// Remove raw fields not needed in response
		unset($file['userId'], $file['createdAt']);

		$file['signers'] = [];
		$signersOfFile = array_values(array_filter($signers, static fn (SignRequest $signer): bool => $signer->getFileId() === $fileEntity->getId()));
		$rejectionViewer = $this->rejectionViewer($fileEntity, $signersOfFile, $identifyMethods, $user, $meSignRequestId);
		$hiddenRejection = $this->signatureRejectionVisibilityService->hasHiddenRejection($fileEntity, $signersOfFile, $rejectionViewer);
		foreach ($signersOfFile as $signer) {
			$signerData = $this->formatSignerData(
				$signer,
				$identifyMethods,
				$visibleElements,
				$file['metadata'],
				$user,
				$meSignRequestId,
				$fileEntity,
				$rejectionViewer,
				$hiddenRejection,
			);
			$file['signers'][] = $signerData;
			if (!empty($signerData['me']) && isset($signerData['sign_request_uuid']) && !isset($file['url'])) {
				$file['url'] = $this->urlGenerator->linkToRoute('libresign.page.getPdfFile', ['uuid' => $signerData['sign_request_uuid']]);
			}
		}

		$file['statusText'] = $this->fileMapper->getTextOfStatus((int)$file['status']);

		$file['signersCount'] = count($file['signers']);

		if (count($file['signers']) > 0) {
			usort($file['signers'], function (array $a, array $b): int {
				$orderA = $a['signingOrder'] ?? PHP_INT_MAX;
				$orderB = $b['signingOrder'] ?? PHP_INT_MAX;
				return $orderA <=> $orderB ?: (($a['signRequestId'] ?? 0) <=> ($b['signRequestId'] ?? 0));
			});

			$file['visibleElements'] = [];
			foreach ($file['signers'] as $signer) {
				if (!empty($signer['visibleElements']) && is_array($signer['visibleElements'])) {
					$file['visibleElements'] = array_merge($file['visibleElements'], $signer['visibleElements']);
				}
			}
		} else {
			$file['visibleElements'] = [];
		}

		ksort($file);
		/** @var LibresignDetailedFile $file */
		return $file;
	}

	/**
	 * @param SignRequest[] $signers
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @return LibresignFileSummary
	 */
	private function formatSingleFileSummary(
		File $fileEntity,
		array $signers,
		array $identifyMethods,
		IUser $user,
		?File $envelope = null,
	): array {
		$metadata = self::publicMetadata($fileEntity);
		$nodeType = $fileEntity->getNodeType();
		$filesCount = $nodeType === 'envelope'
			? max(0, (int)($metadata['filesCount'] ?? 0))
			: 1;

		$mySigners = array_values(array_filter($signers, fn (SignRequest $signer): bool
			=> $this->isCurrentUserSigner($identifyMethods[$signer->getId()] ?? [], $user),
		));
		$mySigningParticipants = array_values(array_filter(
			$mySigners,
			fn (SignRequest $signer): bool => $signer->getParticipantRoleEnum()->canSign(),
		));
		$pendingSigners = array_values(array_filter(
			$signers,
			fn (SignRequest $signer): bool => $signer->getSigned() === null
				&& $signer->getStatusEnum() !== SignRequestStatus::REJECTED
				&& $signer->getParticipantRoleEnum()->canSign(),
		));
		$isOrderedNumeric = SignatureFlow::fromNumeric($fileEntity->getSignatureFlow())->value === SignatureFlow::ORDERED_NUMERIC->value;
		$minOrder = $pendingSigners === []
			? null
			: min(array_map(fn (SignRequest $signer) => $signer->getSigningOrder() ?: 1, $pendingSigners));

		$canSign = $fileEntity->getStatus() > 0
			&& $mySigningParticipants !== []
			&& $pendingSigners !== []
			&& !array_filter($mySigningParticipants, fn (SignRequest $signer): bool => $signer->getSigned() !== null)
			&& !array_filter($mySigningParticipants, fn (SignRequest $signer): bool => $signer->getStatusEnum() === SignRequestStatus::REJECTED)
			&& (!$isOrderedNumeric || array_filter($mySigningParticipants, fn (SignRequest $signer): bool => ($signer->getSigningOrder() ?: 1) === $minOrder));

		return [
			'id' => $fileEntity->getId(),
			'nodeId' => $fileEntity->getNodeId(),
			'uuid' => $fileEntity->getUuid(),
			'name' => $fileEntity->getName(),
			'status' => $fileEntity->getStatus(),
			'statusText' => $this->fileMapper->getTextOfStatus($fileEntity->getStatus()),
			'nodeType' => $nodeType,
			'created_at' => $fileEntity->getCreatedAt()->setTimezone(new \DateTimeZone('UTC'))->format(DateTimeInterface::ATOM),
			'metadata' => $metadata,
			'docmdpLevel' => $fileEntity->getDocmdpLevel(),
			'signatureFlow' => SignatureFlow::fromNumeric($fileEntity->getSignatureFlow())->value,
			'policySnapshotFrozen' => FileStatusService::isPolicySnapshotFrozen($fileEntity, $envelope),
			'signersCount' => count($signers),
			'signers' => [],
			'requested_by' => [
				'userId' => $fileEntity->getUserId(),
				'displayName' => $this->userManager->get($fileEntity->getUserId())?->getDisplayName(),
			],
			'filesCount' => $filesCount,
			'canSign' => $canSign,
		];
	}

	/**
	 * Format a single signer with its identify methods and visible elements
	 *
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @param array<int, FileElement[]> $visibleElements
	 * @param IUser $user
	 * @return LibresignSignerDetail
	 */
	private function formatSignerData(
		SignRequest $signer,
		array $identifyMethods,
		array $visibleElements,
		array $metadata,
		?IUser $user,
		?int $meSignRequestId = null,
		?File $fileEntity = null,
		?RejectionViewer $rejectionViewer = null,
		bool $hiddenRejection = false,
	): array {
		$identifyMethodsOfSigner = $identifyMethods[$signer->getId()] ?? [];
		$resolvedDisplayName = $this->resolveSignerDisplayName($signer, $identifyMethodsOfSigner);
		$me = $this->isSignerTheViewer($signer, $identifyMethodsOfSigner, $user, $meSignRequestId);
		/** @var LibresignSignerDetail */
		$data = [
			'email' => array_reduce($identifyMethodsOfSigner, function (string $carry, IdentifyMethod $identifyMethod): string {
				if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL) {
					return $identifyMethod->getIdentifierValue();
				}
				if (filter_var($identifyMethod->getIdentifierValue(), FILTER_VALIDATE_EMAIL)) {
					return $identifyMethod->getIdentifierValue();
				}
				return $carry;
			}, ''),
			'description' => $signer->getDescription(),
			'displayName' => $resolvedDisplayName,
			'request_sign_date' => $signer->getCreatedAt()->format(DateTimeInterface::ATOM),
			'signed' => null,
			'signRequestId' => $signer->getId(),
			'signingOrder' => $signer->getSigningOrder(),
			'participantRole' => $signer->getParticipantRoleEnum()->value,
			'me' => $me,
			'visibleElements' => isset($visibleElements[$signer->getId()])
				? $this->fileElementService->formatVisibleElements(
					$visibleElements[$signer->getId()],
					$metadata,
				)
				: [],
			'identifyMethods' => array_map(fn (IdentifyMethod $identifyMethod): array => [
				'method' => $identifyMethod->getIdentifierKey(),
				'value' => $identifyMethod->getIdentifierValue(),
				'requirement' => $identifyMethod->getRequirement(),
			], array_values($identifyMethodsOfSigner)),
		];

		if ($data['me'] && !empty($identifyMethodsOfSigner)) {
			$temp = array_map(function (IdentifyMethod $identifyMethodEntity): array {
				$this->identifyMethodService->setCurrentIdentifyMethod($identifyMethodEntity);
				$identifyMethod = $this->identifyMethodService
					->setIsRequest(false)
					->getInstanceOfIdentifyMethod(
						$identifyMethodEntity->getIdentifierKey(),
						$identifyMethodEntity->getIdentifierValue(),
					);
				$signatureMethods = $identifyMethod->getSignatureMethods();
				$return = [];
				foreach ($signatureMethods as $signatureMethod) {
					if (!$signatureMethod->isEnabled()) {
						continue;
					}
					$signatureMethod->setEntity($identifyMethod->getEntity());
					$return[$signatureMethod->getName()] = $signatureMethod->toArray();
				}
				return $return;
			}, array_values($identifyMethodsOfSigner));
			$data['signatureMethods'] = [];
			foreach ($temp as $methods) {
				$data['signatureMethods'] = array_merge($data['signatureMethods'], $methods);
			}
			$data['sign_request_uuid'] = $signer->getUuid();
		}

		if ($signer->getSigned()) {
			$data['signed'] = $signer->getSigned()->format(DateTimeInterface::ATOM);
		}

		$requesterUserId = $fileEntity?->getUserId() ?? '';
		$canViewSensitiveSignerMetadata = $data['me']
			|| ($requesterUserId !== '' && $user?->getUID() === $requesterUserId);

		$metadata = [];

		$geolocationMetadata = $this->extractGeolocationMetadataFromSignRequest(
			$signer,
			$canViewSensitiveSignerMetadata,
		);
		if ($geolocationMetadata !== []) {
			$metadata = $geolocationMetadata;
		}

		if ($canViewSensitiveSignerMetadata) {
			$certificateInfo = $this->extractCertificateInfoFromSignRequest($signer);
			if ($certificateInfo !== []) {
				$metadata['certificate_info'] = $certificateInfo;
			}
		}

		if ($metadata !== []) {
			$data['metadata'] = $metadata;
		}

		/** @var LibresignSignerDetail $data */
		$data = $this->signatureRejectionVisibilityService->presentSigner(
			$signer,
			$fileEntity,
			$rejectionViewer ?? new RejectionViewer($this->isRequester($fileEntity, $user), $data['me'] ? [$signer] : []),
			$hiddenRejection,
		)->applyTo($data);

		ksort($data);
		return $data;
	}

	/**
	 * The envelope of each file that has one, by file id. Envelopes already
	 * among the files are reused and every other one is loaded once.
	 *
	 * @param File[] $files
	 * @return array<int, File>
	 */
	private function getEnvelopesByFileId(array $files): array {
		$loaded = [];
		foreach ($files as $file) {
			$loaded[$file->getId()] = $file;
		}

		$envelopes = [];
		foreach ($files as $file) {
			$parentId = $file->getParentFileId();
			if ($parentId === null) {
				continue;
			}
			if (!array_key_exists($parentId, $loaded)) {
				try {
					$loaded[$parentId] = $this->fileMapper->getById($parentId);
				} catch (DoesNotExistException) {
					$loaded[$parentId] = null;
				}
			}
			if ($loaded[$parentId] instanceof File) {
				$envelopes[$file->getId()] = $loaded[$parentId];
			}
		}

		return $envelopes;
	}

	private function isRequester(?File $fileEntity, ?IUser $user): bool {
		$requesterUserId = $fileEntity?->getUserId() ?? '';
		return $requesterUserId !== '' && $user?->getUID() === $requesterUserId;
	}

	/**
	 * @param array<string, IdentifyMethod> $identifyMethodsOfSigner
	 */
	private function isSignerTheViewer(SignRequest $signer, array $identifyMethodsOfSigner, ?IUser $user, ?int $meSignRequestId): bool {
		if ($meSignRequestId !== null) {
			return $signer->getId() === $meSignRequestId;
		}
		if (!$user instanceof IUser) {
			return false;
		}
		return array_reduce($identifyMethodsOfSigner, function (bool $carry, IdentifyMethod $identifyMethod) use ($user): bool {
			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT) {
				return $user->getUID() === $identifyMethod->getIdentifierValue();
			}
			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL && $user->getEMailAddress()) {
				return $user->getEMailAddress() === $identifyMethod->getIdentifierValue();
			}
			return $carry;
		}, false);
	}

	/**
	 * Who is reading the signers of this file, for rejection visibility.
	 *
	 * @param SignRequest[] $signersOfFile
	 * @param array<int, array<string, IdentifyMethod>> $identifyMethods
	 */
	private function rejectionViewer(?File $fileEntity, array $signersOfFile, array $identifyMethods, ?IUser $user, ?int $meSignRequestId): RejectionViewer {
		return new RejectionViewer(
			$this->isRequester($fileEntity, $user),
			array_filter(
				$signersOfFile,
				fn (SignRequest $signer): bool => $this->isSignerTheViewer($signer, $identifyMethods[$signer->getId()] ?? [], $user, $meSignRequestId),
			),
		);
	}

	/**
	 * @psalm-return array{
	 *     deviceGeolocationRequirement?: LibresignGeolocationRequirement,
	 *     geolocation?: LibresignSignerGeolocation,
	 * }
	 */
	private function extractGeolocationMetadataFromSignRequest(
		SignRequest $signer,
		bool $includeSourceIp = false,
	): array {
		$signerMetadata = $signer->getMetadata();
		if (!is_array($signerMetadata) || $signerMetadata === []) {
			return [];
		}

		$geolocationMetadata = [];

		$storedRequirement = $signerMetadata[SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY] ?? null;
		$requirement = is_string($storedRequirement) ? SignerGeolocationMode::tryFrom($storedRequirement) : null;
		if ($requirement === SignerGeolocationMode::DISABLED || $requirement === SignerGeolocationMode::REQUIRED) {
			$geolocationMetadata[SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY] = $requirement->value;
		}

		$storedGeolocation = $signerMetadata[SignerGeolocationMetadataValidator::METADATA_GEOLOCATION_KEY] ?? null;
		if (!is_array($storedGeolocation)) {
			return $geolocationMetadata;
		}

		$geolocation = [];

		$storedDevice = $storedGeolocation[SignerGeolocationMetadataValidator::METADATA_DEVICE_KEY] ?? null;
		if (is_array($storedDevice)) {
			$status = SignerGeolocationCollectionStatus::tryFrom((string)($storedDevice['status'] ?? ''));
			if ($status !== null) {
				/** @var LibresignSignerDeviceGeolocation $device */
				$device = [
					'status' => $status->value,
				];
				if (array_key_exists('latitude', $storedDevice) && is_numeric($storedDevice['latitude'])) {
					$device['latitude'] = (float)$storedDevice['latitude'];
				}
				if (array_key_exists('longitude', $storedDevice) && is_numeric($storedDevice['longitude'])) {
					$device['longitude'] = (float)$storedDevice['longitude'];
				}
				if (array_key_exists('accuracy', $storedDevice) && is_numeric($storedDevice['accuracy'])) {
					$device['accuracy'] = (float)$storedDevice['accuracy'];
				}
				if (array_key_exists('timestamp', $storedDevice) && is_numeric($storedDevice['timestamp'])) {
					$device['timestamp'] = (int)$storedDevice['timestamp'];
				}
				$geolocation[SignerGeolocationMetadataValidator::METADATA_DEVICE_KEY] = $device;
			}
		}

		$storedIp = $storedGeolocation[SignerGeolocationMetadataValidator::METADATA_IP_KEY] ?? null;
		if (is_array($storedIp)) {
			$status = SignerIpGeolocationStatus::tryFrom((string)($storedIp['status'] ?? ''));
			if ($status !== null) {
				/** @var LibresignSignerIpGeolocation $ip */
				$ip = [
					'status' => $status->value,
				];
				$stringKeys = ['countryCode', 'country', 'regionCode', 'region', 'city'];
				if ($includeSourceIp) {
					array_unshift($stringKeys, 'sourceIp');
				}
				foreach ($stringKeys as $stringKey) {
					if (array_key_exists($stringKey, $storedIp) && is_string($storedIp[$stringKey]) && $storedIp[$stringKey] !== '') {
						$ip[$stringKey] = $storedIp[$stringKey];
					}
				}
				if (array_key_exists('reason', $storedIp) && is_string($storedIp['reason'])) {
					$reason = SignerIpGeolocationUnavailableReason::tryFrom($storedIp['reason']);
					if ($reason !== null) {
						$ip['reason'] = $reason->value;
					}
				}
				if (array_key_exists('latitude', $storedIp) && is_numeric($storedIp['latitude'])) {
					$ip['latitude'] = (float)$storedIp['latitude'];
				}
				if (array_key_exists('longitude', $storedIp) && is_numeric($storedIp['longitude'])) {
					$ip['longitude'] = (float)$storedIp['longitude'];
				}
				if (array_key_exists('accuracyRadius', $storedIp) && is_numeric($storedIp['accuracyRadius'])) {
					$ip['accuracyRadius'] = (int)$storedIp['accuracyRadius'];
				}
				$geolocation[SignerGeolocationMetadataValidator::METADATA_IP_KEY] = $ip;
			}
		}

		if ($geolocation !== []) {
			$geolocationMetadata[SignerGeolocationMetadataValidator::METADATA_GEOLOCATION_KEY] = $geolocation;
		}

		return $geolocationMetadata;
	}

	/**
	 * @return LibresignSignerCertificateInfo
	 */
	private function extractCertificateInfoFromSignRequest(SignRequest $signer): array {
		$signerMetadata = $signer->getMetadata();
		if (!is_array($signerMetadata)) {
			return [];
		}

		$storedCertificateInfo = $signerMetadata['certificate_info'] ?? null;
		if (!is_array($storedCertificateInfo)) {
			return [];
		}

		$certificateInfo = [];

		if (isset($storedCertificateInfo['serialNumber']) && is_string($storedCertificateInfo['serialNumber'])) {
			$certificateInfo['serialNumber'] = $storedCertificateInfo['serialNumber'];
		}
		if (isset($storedCertificateInfo['serialNumberHex']) && is_string($storedCertificateInfo['serialNumberHex'])) {
			$certificateInfo['serialNumberHex'] = $storedCertificateInfo['serialNumberHex'];
		}
		if (isset($storedCertificateInfo['hash']) && is_string($storedCertificateInfo['hash'])) {
			$certificateInfo['hash'] = $storedCertificateInfo['hash'];
		}
		if (isset($storedCertificateInfo['subject'])) {
			$certificateInfo['subject'] = $storedCertificateInfo['subject'];
		}

		return $certificateInfo;
	}

	/**
	 * Format signer data without user context
	 * Used when $user is null to still include basic signer information
	 * @param array<int, array<string, Entity&IdentifyMethod>> $identifyMethods
	 * @param array<int, FileElement[]> $visibleElements
	 */
	private function formatSignerDataBasic(
		SignRequest $signer,
		array $identifyMethods,
		array $visibleElements,
		?File $fileEntity = null,
		?RejectionViewer $rejectionViewer = null,
		bool $hiddenRejection = false,
	): array {
		$identifyMethodsOfSigner = $identifyMethods[$signer->getId()] ?? [];
		$resolvedDisplayName = $this->resolveSignerDisplayName($signer, $identifyMethodsOfSigner);
		/** @var LibresignSignerDetail */
		$data = [
			'email' => array_reduce($identifyMethodsOfSigner, function (string $carry, IdentifyMethod $identifyMethod): string {
				if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL) {
					return $identifyMethod->getIdentifierValue();
				}
				if (filter_var($identifyMethod->getIdentifierValue(), FILTER_VALIDATE_EMAIL)) {
					return $identifyMethod->getIdentifierValue();
				}
				return $carry;
			}, ''),
			'description' => $signer->getDescription(),
			'displayName' => $resolvedDisplayName,
			'request_sign_date' => $signer->getCreatedAt()->format(DateTimeInterface::ATOM),
			'signed' => null,
			'signRequestId' => $signer->getId(),
			'signingOrder' => $signer->getSigningOrder(),
			'participantRole' => $signer->getParticipantRoleEnum()->value,
			'me' => false,
			'visibleElements' => isset($visibleElements[$signer->getId()])
				? $this->fileElementService->formatVisibleElements(
					$visibleElements[$signer->getId()],
					[],
				)
				: [],
			'identifyMethods' => array_map(fn (IdentifyMethod $identifyMethod): array => [
				'method' => $identifyMethod->getIdentifierKey(),
				'value' => $identifyMethod->getIdentifierValue(),
				'requirement' => $identifyMethod->getRequirement(),
			], array_values($identifyMethodsOfSigner)),
		];

		if ($signer->getSigned()) {
			$data['signed'] = $signer->getSigned()->format(DateTimeInterface::ATOM);
		}

		/** @var LibresignSignerDetail $data */
		$data = $this->signatureRejectionVisibilityService->presentSigner($signer, $fileEntity, $rejectionViewer ?? new RejectionViewer(false, []), $hiddenRejection)->applyTo($data);

		ksort($data);
		return $data;
	}

	/**
	 * Prefer the sign request display name, with safe fallbacks from identify methods.
	 *
	 * @param IdentifyMethod[] $identifyMethodsOfSigner
	 */
	private function resolveSignerDisplayName(SignRequest $signer, array $identifyMethodsOfSigner): string {
		$displayName = $signer->getDisplayName();
		foreach ($identifyMethodsOfSigner as $identifyMethod) {
			if ($identifyMethod->getIdentifierKey() !== IdentifyMethodService::IDENTIFY_ACCOUNT) {
				continue;
			}
			$identifierValue = $identifyMethod->getIdentifierValue();
			if ($displayName === '' || $displayName === $identifierValue) {
				$user = $this->userManager->get($identifierValue);
				if ($user instanceof IUser) {
					return $user->getDisplayName();
				}
			}
			if ($displayName !== '') {
				return $displayName;
			}
		}
		if ($displayName !== '') {
			return $displayName;
		}

		foreach ($identifyMethodsOfSigner as $identifyMethod) {
			if ($identifyMethod->getRequirement() !== IdentifyMethodRequirement::REQUIRED->value) {
				continue;
			}
			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT) {
				$user = $this->userManager->get($identifyMethod->getIdentifierValue());
				if ($user instanceof IUser) {
					return $user->getDisplayName();
				}
			}
			return $identifyMethod->getIdentifierValue();
		}

		return '';
	}

	/**
	 * @param array<int|string, IdentifyMethod> $identifyMethodsOfSigner
	 */
	private function isCurrentUserSigner(array $identifyMethodsOfSigner, IUser $user): bool {
		return array_reduce($identifyMethodsOfSigner, function (bool $carry, IdentifyMethod $identifyMethod) use ($user): bool {
			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT) {
				return $user->getUID() === $identifyMethod->getIdentifierValue();
			}
			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL && $user->getEMailAddress()) {
				return $user->getEMailAddress() === $identifyMethod->getIdentifierValue();
			}
			return $carry;
		}, false);
	}

	/**
	 * Format file response with child files for envelopes.
	 * Used by controllers to format main entity with its children.
	 *
	 * @param File $mainEntity
	 * @param File[] $childFiles
	 * @return LibresignDetailedFileResponse Complete formatted response with metadata, signers, and child files
	 * @psalm-suppress MoreSpecificReturnType
	 */
	/**
	 * Format file with children for response
	 *
	 * @param File[] $childFiles
	 * @param IUser|null $user Optional user for formatting signers
	 * @return LibresignDetailedFileResponse
	 * @psalm-suppress MoreSpecificReturnType
	 */
	public function formatFileWithChildren(File $mainEntity, array $childFiles, ?IUser $user = null): array {
		$metadata = self::publicMetadata($mainEntity);

		$signRequestEntities = $this->signRequestMapper->getByFileId($mainEntity->getId());
		$identifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($signRequestEntities);
		$childContext = $mainEntity->getNodeType() === 'envelope' && $childFiles !== []
			? $this->getEnvelopeChildContext($childFiles)
			: null;
		$visibleElementsData = $mainEntity->getNodeType() === 'envelope'
			? []
			: $this->signRequestMapper->getVisibleElementsFromSigners($signRequestEntities);

		$signers = [];
		$currentSignerRequestUuid = null;
		$rejectionViewer = $this->rejectionViewer($mainEntity, $signRequestEntities, $identifyMethods, $user, null);
		$hiddenRejection = $this->signatureRejectionVisibilityService->hasHiddenRejection($mainEntity, $signRequestEntities, $rejectionViewer);
		foreach ($signRequestEntities as $signer) {
			if ($user instanceof IUser) {
				$signerData = $this->formatSignerData($signer, $identifyMethods, $visibleElementsData, $metadata, $user, null, $mainEntity, $rejectionViewer, $hiddenRejection);
				$signers[] = $signerData;

				if ($currentSignerRequestUuid === null && !empty($signerData['me']) && isset($signerData['sign_request_uuid'])) {
					$currentSignerRequestUuid = $signerData['sign_request_uuid'];
				}
			} else {
				$signers[] = $this->formatSignerDataBasic($signer, $identifyMethods, $visibleElementsData, $mainEntity, $rejectionViewer, $hiddenRejection);
			}
		}

		$rawFilesCount = $metadata['filesCount'] ?? null;
		$filesCount = is_numeric($rawFilesCount) ? (int)$rawFilesCount : count($childFiles);
		$filesCount = max(0, $filesCount);

		/** @var LibresignDetailedFileResponse */
		$response = [
			// TRANSLATORS Success message shown after a LibreSign file action completes successfully.
			'message' => $this->l10n->t('Success'),
			'id' => $mainEntity->getId(),
			'nodeId' => $mainEntity->getNodeId(),
			'uuid' => $mainEntity->getUuid(),
			'name' => $mainEntity->getName(),
			'status' => $mainEntity->getStatus(),
			'statusText' => $this->fileMapper->getTextOfStatus($mainEntity->getStatus()),
			'nodeType' => $mainEntity->getNodeType(),
			'created_at' => $mainEntity->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'metadata' => $metadata,
			'docmdpLevel' => $mainEntity->getDocmdpLevel(),
			'signatureFlow' => SignatureFlow::fromNumeric($mainEntity->getSignatureFlow())->value,
			'policySnapshotFrozen' => FileStatusService::isPolicySnapshotFrozen(
				$mainEntity,
				$this->getEnvelopesByFileId([$mainEntity])[$mainEntity->getId()] ?? null,
			),
			'signers' => $signers,
			'signersCount' => count($signers),
			'requested_by' => [
				'userId' => $mainEntity->getUserId(),
				'displayName' => $this->userManager->get($mainEntity->getUserId())?->getDisplayName() ?? $mainEntity->getUserId(),
			],
		];

		if ($mainEntity->getNodeType() === 'envelope' && $user instanceof IUser && $childFiles !== [] && count($signers) > 0) {
			$signers = $this->applyEnvelopeVisibleElementsByKey(
				$signers,
				$identifyMethods,
				$childContext['identifyMethods'] ?? [],
				$childContext['visibleElements'] ?? [],
				$childContext['metadataByFileId'] ?? [],
			);
			$response['signers'] = $signers;
		}

		$response['visibleElements'] = $this->collectVisibleElementsFromSigners($signers);

		if ($currentSignerRequestUuid !== null) {
			$response['url'] = $this->urlGenerator->linkToRoute('libresign.page.getPdfFile', ['uuid' => $currentSignerRequestUuid]);
		}

		if ($mainEntity->getNodeType() === 'envelope') {
			$response['filesCount'] = $filesCount;
			$response['files'] = $this->formatChildFilesResponse(
				$childFiles,
				$childContext['signers'] ?? null,
				$childContext['identifyMethods'] ?? null,
				$user,
			);
			$response['size'] = array_sum(array_map(
				static fn (array $file): int => (int)$file['size'],
				$response['files'],
			));
		} else {
			$response['filesCount'] = 1;
			$response['files'] = $this->formatChildFilesResponse([$mainEntity], $signRequestEntities, $identifyMethods, $user);
			$response['size'] = (int)$response['files'][0]['size'];
		}

		/** @psalm-suppress LessSpecificReturnStatement */
		return $response;
	}

	/**
	 * @param array<int|string, IdentifyMethod> $identifyMethods
	 */
	private function buildIdentifyKey(array $identifyMethods): string {
		if ($identifyMethods === []) {
			return '';
		}
		$pairs = array_map(
			fn (IdentifyMethod $identifyMethod): string => $identifyMethod->getIdentifierKey() . ':' . $identifyMethod->getIdentifierValue(),
			array_values($identifyMethods),
		);
		sort($pairs);
		return implode('|', $pairs);
	}

	/**
	 * @param File[] $childFiles
	 * @return array{
	 *     signers: array<int, SignRequest>,
	 *     identifyMethods: array<int, array<string, IdentifyMethod>>,
	 *     visibleElements: array<int, FileElement[]>,
	 *     metadataByFileId: array<int, array<string, mixed>>
	 * }
	 */
	private function getEnvelopeChildContext(array $childFiles): array {
		$childFileIds = array_map(fn (File $file) => $file->getId(), $childFiles);
		$childSigners = $childFileIds !== [] ? $this->signRequestMapper->getByMultipleFileId($childFileIds) : [];
		$childIdentifyMethods = $this->signRequestMapper->getIdentifyMethodsFromSigners($childSigners);
		$childVisibleElements = [];
		$fileElements = $this->fileElementService->getByFileIds($childFileIds);
		foreach ($fileElements as $fileElement) {
			$signRequestId = $fileElement->getSignRequestId();
			if ($signRequestId === null) {
				continue;
			}
			$childVisibleElements[$signRequestId][] = $fileElement;
		}

		$metadataByFileId = [];
		foreach ($childFiles as $childFile) {
			$metadataByFileId[$childFile->getId()] = $childFile->getMetadata() ?? [];
		}

		return [
			'signers' => $childSigners,
			'identifyMethods' => $childIdentifyMethods,
			'visibleElements' => $childVisibleElements,
			'metadataByFileId' => $metadataByFileId,
		];
	}

	private function applyEnvelopeVisibleElementsByKey(
		array $signers,
		array $envelopeIdentifyMethods,
		array $childIdentifyMethods,
		array $childVisibleElements,
		array $metadataByFileId,
	): array {
		if ($childVisibleElements === []) {
			return $signers;
		}

		$visibleElementsByKey = [];
		foreach ($childVisibleElements as $signRequestId => $elements) {
			if (empty($elements)) {
				continue;
			}
			$identifyMethodsOfSigner = $childIdentifyMethods[$signRequestId] ?? [];
			$signerKey = $this->buildIdentifyKey($identifyMethodsOfSigner);
			if ($signerKey === '') {
				continue;
			}

			$elementsByFileId = [];
			foreach ($elements as $element) {
				$elementsByFileId[$element->getFileId()][] = $element;
			}

			foreach ($elementsByFileId as $fileId => $fileElements) {
				$metadataForFile = $metadataByFileId[$fileId] ?? [];
				$formattedElements = $this->fileElementService->formatVisibleElements($fileElements, $metadataForFile);
				$visibleElementsByKey[$signerKey] = array_merge($visibleElementsByKey[$signerKey] ?? [], $formattedElements);
			}
		}

		foreach ($signers as $index => $signerData) {
			$signRequestId = $signerData['signRequestId'] ?? null;
			if ($signRequestId === null) {
				continue;
			}
			$identifyMethodsOfSigner = $envelopeIdentifyMethods[$signRequestId] ?? [];
			$signerKey = $this->buildIdentifyKey($identifyMethodsOfSigner);
			if ($signerKey === '') {
				continue;
			}
			$elements = $visibleElementsByKey[$signerKey] ?? [];
			if ($elements === []) {
				continue;
			}
			$existingElements = $signerData['visibleElements'] ?? [];
			$mergedElements = array_merge($existingElements, $elements);
			$signers[$index]['visibleElements'] = $this->uniqueVisibleElements($mergedElements);
		}

		return $signers;
	}

	/**
	 * @param array<int, array<string, mixed>> $elements
	 * @return array<int, array<string, mixed>>
	 */
	private function uniqueVisibleElements(array $elements): array {
		$unique = [];
		foreach ($elements as $element) {
			$elementId = $element['elementId'] ?? null;
			if ($elementId === null) {
				$unique[] = $element;
				continue;
			}
			$unique[$elementId] = $element;
		}
		return array_values($unique);
	}

	/**
	 * @param array<int, array<string, mixed>> $signers
	 * @return array<int, array<string, mixed>>
	 */
	private function collectVisibleElementsFromSigners(array $signers): array {
		$elements = [];
		foreach ($signers as $signer) {
			$signerElements = $signer['visibleElements'] ?? [];
			if (!empty($signerElements)) {
				$elements = array_merge($elements, $signerElements);
			}
		}
		return $this->uniqueVisibleElements($elements);
	}

	/**
	 * Format child files for response with signers
	 *
	 * @param File[] $files
	 * @return list<LibresignFileListItem>
	 * @psalm-suppress MoreSpecificReturnType
	 * @psalm-suppress LessSpecificReturnStatement
	 */
	private function formatChildFilesResponse(
		array $files,
		?array $allSigners = null,
		?array $identifyMethods = null,
		?IUser $user = null,
		?int $meSignRequestId = null,
	): array {
		$fileIds = array_map(fn (File $file) => $file->getId(), $files);
		$allSigners ??= $fileIds !== [] ? $this->signRequestMapper->getByMultipleFileId($fileIds) : [];
		$identifyMethods ??= $this->signRequestMapper->getIdentifyMethodsFromSigners($allSigners);

		$signersByFileId = [];
		foreach ($allSigners as $signer) {
			$signersByFileId[$signer->getFileId()][] = $signer;
		}

		return array_values(array_map(function (File $file) use ($signersByFileId, $identifyMethods, $user, $meSignRequestId): array {
			$signers = $signersByFileId[$file->getId()] ?? [];
			$metadata = self::publicMetadata($file);
			$size = $this->getFileSize($file);
			$rejectionViewer = $this->rejectionViewer($file, $signers, $identifyMethods, $user, $meSignRequestId);
			$hiddenRejection = $this->signatureRejectionVisibilityService->hasHiddenRejection($file, $signers, $rejectionViewer);
			$signersFormatted = array_map(function (SignRequest $signer) use ($identifyMethods, $file, $rejectionViewer, $hiddenRejection): array {
				$identifyMethodsOfSigner = $identifyMethods[$signer->getId()] ?? [];
				$email = array_reduce($identifyMethodsOfSigner, function (string $carry, IdentifyMethod $identifyMethod): string {
					if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL) {
						return $identifyMethod->getIdentifierValue();
					}
					if (filter_var($identifyMethod->getIdentifierValue(), FILTER_VALIDATE_EMAIL)) {
						return $identifyMethod->getIdentifierValue();
					}
					return $carry;
				}, '');
				$displayName = array_reduce($identifyMethodsOfSigner, function (string $carry, IdentifyMethod $identifyMethod): string {
					if (!$carry && $identifyMethod->getRequirement() === IdentifyMethodRequirement::REQUIRED->value) {
						return $identifyMethod->getIdentifierValue();
					}
					return $carry;
				}, $signer->getDisplayName());

				/** @var LibresignSignerSummary */
				return $this->signatureRejectionVisibilityService->presentSigner($signer, $file, $rejectionViewer, $hiddenRejection)->applyTo([
					'signRequestId' => $signer->getId(),
					'displayName' => $displayName,
					'email' => $email,
					'identifyMethods' => array_map(fn (IdentifyMethod $identifyMethod): array => [
						'method' => $identifyMethod->getIdentifierKey(),
						'value' => $identifyMethod->getIdentifierValue(),
						'requirement' => $identifyMethod->getRequirement(),
					], array_values($identifyMethodsOfSigner)),
					'signed' => $signer->getSigned()?->format(\DateTimeInterface::ATOM),
				]);
			}, $signers);

			return [
				'fileId' => $file->getId(),
				'id' => $file->getId(),
				'nodeId' => $file->getNodeId(),
				'uuid' => $file->getUuid(),
				'name' => $file->getName(),
				'status' => $file->getStatus(),
				'statusText' => $this->fileMapper->getTextOfStatus($file->getStatus()),
				'docmdpLevel' => $file->getDocmdpLevel(),
				'signersCount' => count($signers),
				'file' => $this->urlGenerator->linkToRoute('libresign.page.getPdf', ['uuid' => $file->getUuid()]),
				'metadata' => $metadata,
				'size' => $size,
				'signers' => $signersFormatted,
			];
		}, $files));
	}

	/** @return array<string, mixed> */
	private static function publicMetadata(File $file): array {
		$metadata = $file->getMetadata() ?? [];
		unset($metadata[FileStatusService::READY_EVENT_ID_METADATA_KEY]);
		return $metadata;
	}

	private function getFileSize(File $file): int {
		$nodeId = $file->getSignedNodeId() ?: $file->getNodeId();
		if ($nodeId === null || $file->getUserId() === '') {
			return 0;
		}
		try {
			$fileNode = $this->folderService->getReadableNodeById($file->getUserId(), $nodeId);
			if ($fileNode instanceof NodeFile && method_exists($fileNode, 'getSize')) {
				return max(0, (int)$fileNode->getSize());
			}
		} catch (\Throwable) {
			return 0;
		}

		return 0;
	}

	/**
	 * @param LibresignValidatedFile $file
	 * @return LibresignValidatedFile
	 */
	public function enrichValidatedFileSignersGeolocationMetadata(array $file, ?IUser $user): array {
		$requesterUserId = is_string($file['requested_by']['userId'] ?? null) ? $file['requested_by']['userId'] : '';
		$isRequester = $user instanceof IUser && $requesterUserId !== '' && $user->getUID() === $requesterUserId;

		$enrichSigners = function (array &$signers) use ($isRequester): void {
			foreach ($signers as &$signer) {
				if (!is_array($signer)) {
					continue;
				}
				$canViewSensitive = !empty($signer['me']) || $isRequester;
				if (!$canViewSensitive) {
					if (is_array($signer['metadata'] ?? null) && array_key_exists('certificate_info', $signer['metadata'])) {
						unset($signer['metadata']['certificate_info']);
						if ($signer['metadata'] === []) {
							unset($signer['metadata']);
						}
					}
					continue;
				}

				$signRequestId = $signer['signRequestId'] ?? null;
				if (!is_int($signRequestId) && !(is_string($signRequestId) && ctype_digit($signRequestId))) {
					continue;
				}
				try {
					$signRequest = $this->signRequestMapper->getById((int)$signRequestId);
				} catch (DoesNotExistException) {
					continue;
				}

				$existingMetadata = is_array($signer['metadata'] ?? null) ? $signer['metadata'] : [];
				$metadataToUpdate = $existingMetadata;

				$geolocationMetadata = $this->extractGeolocationMetadataFromSignRequest(
					$signRequest,
					!empty($signer['me']),
				);
				if ($geolocationMetadata !== []) {
					$metadataToUpdate = array_merge($metadataToUpdate, $geolocationMetadata);
				}

				$certificateInfo = $this->extractCertificateInfoFromSignRequest($signRequest);
				if ($certificateInfo !== []) {
					$metadataToUpdate['certificate_info'] = $certificateInfo;
				}

				if ($metadataToUpdate !== $existingMetadata) {
					$signer['metadata'] = $metadataToUpdate;
				}
			}
			unset($signer);
		};

		// Only enrich top-level signers (LibresignSignerDetail). Nested
		// files[].signers use ValidatedChildSigner, which does not expose
		// geolocation metadata in the OpenAPI contract.
		if (isset($file['signers']) && is_array($file['signers'])) {
			$enrichSigners($file['signers']);
			$file['signers'] = array_values($file['signers']);
		}

		return $file;
	}
}
