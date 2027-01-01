<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use DateTimeInterface;
use InvalidArgumentException;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignerDisplayStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Helper\FileUploadHelper;
use OCA\Libresign\ResponseDefinitions;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Service\File\CertificateChainService;
use OCA\Libresign\Service\File\EnvelopeAssembler;
use OCA\Libresign\Service\File\EnvelopeProgressService;
use OCA\Libresign\Service\File\FileContentProvider;
use OCA\Libresign\Service\File\FileResponseOptions;
use OCA\Libresign\Service\File\MessagesLoader;
use OCA\Libresign\Service\File\MetadataLoader;
use OCA\Libresign\Service\File\MimeService;
use OCA\Libresign\Service\File\Pdf\PdfValidator;
use OCA\Libresign\Service\File\SettingsLoader;
use OCA\Libresign\Service\File\SignersLoader;
use OCA\Libresign\Service\File\UploadProcessor;
use OCA\Libresign\Service\File\ValidationMetadataNormalizer;
use OCA\Libresign\Service\Policy\FrozenFilePolicySnapshotResolver;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicy;
use OCA\Libresign\Service\Policy\Provider\ObserverProfile\ObserverProfilePolicyValue;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use stdClass;
use TypeError;

/**
 * @psalm-import-type LibresignValidatedFile from ResponseDefinitions
 * @psalm-import-type LibresignSignerDetail from ResponseDefinitions
 * @psalm-import-type LibresignValidatedChildSigner from ResponseDefinitions
 * @psalm-import-type LibresignIdentifyMethod from ResponseDefinitions
 */
class FileService {
	use TTransactional;
	private string $fileContent = '';
	private ?File $file = null;
	private array $certData = [];
	private stdClass $fileData;
	private FileResponseOptions $options;
	public const int IDENTIFICATION_DOCUMENTS_DISABLED = 0;
	public const int IDENTIFICATION_DOCUMENTS_NEED_SEND = 1;
	public const int IDENTIFICATION_DOCUMENTS_NEED_APPROVAL = 2;
	public const int IDENTIFICATION_DOCUMENTS_APPROVED = 3;
	public function __construct(
		protected FileMapper $fileMapper,
		protected SignRequestMapper $signRequestMapper,
		protected FileElementMapper $fileElementMapper,
		protected FileElementService $fileElementService,
		protected FolderService $folderService,
		private IdDocsMapper $idDocsMapper,
		private IdentifyMethodService $identifyMethodService,
		private IUserManager $userManager,
		private IURLGenerator $urlGenerator,
		protected IMimeTypeDetector $mimeTypeDetector,
		protected Pkcs12Handler $pkcs12Handler,
		protected DocMdpHandler $docMdpHandler,
		protected PdfValidator $pdfValidator,
		protected LoggerInterface $logger,
		protected IL10N $l10n,
		private EnvelopeService $envelopeService,
		private SignersLoader $signersLoader,
		protected FileUploadHelper $uploadHelper,
		private EnvelopeAssembler $envelopeAssembler,
		private EnvelopeProgressService $envelopeProgressService,
		private CertificateChainService $certificateChainService,
		private MimeService $mimeService,
		private FileContentProvider $contentProvider,
		private UploadProcessor $uploadProcessor,
		private MetadataLoader $metadataLoader,
		private SettingsLoader $settingsLoader,
		private MessagesLoader $messagesLoader,
		private FileStatusService $fileStatusService,
		private IDBConnection $db,
	) {
		$this->initializeFileData();
		$this->options = new FileResponseOptions();
	}

	private function initializeFileData(): void {
		$this->fileData = new stdClass();
		$this->fileData->id = 0;
		$this->fileData->uuid = '';
		$this->fileData->name = '';
		$this->fileData->status = FileStatus::DRAFT->value;
		$this->fileData->statusText = '';
		$this->fileData->nodeId = 0;
		$this->fileData->nodeType = 'file';
		$this->fileData->created_at = '';
		$this->fileData->metadata = [];
		$this->fileData->signatureFlow = SignatureFlow::PARALLEL->value;
		$this->fileData->signers = [];
		$this->fileData->signersCount = 0;
		$this->fileData->requested_by = [
			'userId' => '',
			'displayName' => '',
		];
		$this->fileData->filesCount = 0;
		$this->fileData->files = [];
	}

	public function update(File $file): File {
		return $this->fileStatusService->update($file);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function getNodeFromData(array $data): Node {
		$data['userManager'] ??= '';
		if (!$this->folderService->getUserId() && $data['userManager'] instanceof \OCP\IUser) {
			$this->folderService->setUserId($data['userManager']->getUID());
		}

		if (isset($data['uploadedFile'])) {
			return $this->uploadProcessor->getNodeFromUploadedFile($data);
		}

		if (isset($data['file']['fileNode']) && $data['file']['fileNode'] instanceof Node) {
			return $data['file']['fileNode'];
		}
		if (isset($data['file']['path'])) {
			return $this->folderService->getFileByPath($data['file']['path']);
		}
		if (isset($data['file']['nodeId'])) {
			return $this->folderService->getFileByNodeId($data['file']['nodeId']);
		}

		$content = $this->getFileRaw($data);
		$extension = $this->getExtension($content);

		$fileName = $data['name'];
		$this->validateFileContent($content, $fileName, $extension);

		$folderToFile = $this->folderService->getFolderForFile($data, $data['userManager']);
		$filename = $this->resolveFileName($data, $extension);
		return $folderToFile->newFile($filename, $content);
	}

	public function validateFileContent(string $content, string $fileName, string $extension): void {
		if ($extension === 'pdf') {
			$this->pdfValidator->validate($content, $fileName);
		}
	}

	private function getExtension(string $content): string {
		return $this->mimeService->getExtension($content);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function getFileRaw(array $data): string {
		return $this->contentProvider->getContentFromData($data);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function resolveFileName(array $data, string $extension): string {
		$name = '';
		if (isset($data['name'])) {
			$name = trim((string)$data['name']);
		}

		if ($name === '') {
			$basename = '';
			if (!empty($data['file']['url'])) {
				$path = (string)parse_url((string)$data['file']['url'], PHP_URL_PATH);
				if ($path !== '') {
					$basename = basename($path);
				}
			}
			if ($basename !== '') {
				$filenameNoExt = pathinfo($basename, PATHINFO_FILENAME);
				$name = $filenameNoExt !== '' ? $filenameNoExt : $basename;
			} else {
				$name = 'document';
			}
		}

		$name = preg_replace('/\s+/', '_', $name) ?? $name;
		$name = $name !== '' ? $name : 'document';
		$extensionSuffix = '.' . $extension;
		if (str_ends_with(strtolower((string)$name), strtolower($extensionSuffix))) {
			return $name;
		}
		return $name . $extensionSuffix;
	}

	/**
	 * @return static
	 */
	public function showSigners(bool $show = true): self {
		$this->options->showSigners($show);
		return $this;
	}

	/**
	 * @return static
	 */
	public function showSettings(bool $show = true): self {
		$this->options->showSettings($show);
		if ($show) {
			$this->fileData->settings = [
				'canSign' => false,
				'canRequestSign' => false,
				'phoneNumber' => '',
			];
		} else {
			unset($this->fileData->settings);
		}
		return $this;
	}

	/**
	 * @return static
	 */
	public function showVisibleElements(bool $show = true): self {
		$this->options->showVisibleElements($show);
		return $this;
	}

	/**
	 * @return static
	 */
	public function showMessages(bool $show = true): self {
		$this->options->showMessages($show);
		return $this;
	}

	/**
	 * @return static
	 */
	public function setMe(?IUser $user): self {
		$this->options->setMe($user);
		return $this;
	}

	public function setSignRequest(?\OCA\Libresign\Db\SignRequest $signRequest): self {
		$this->options->setSignRequest($signRequest);
		return $this;
	}

	public function setSignerIdentified(bool $identified = true): self {
		$this->options->setSignerIdentified($identified);
		return $this;
	}

	public function setIdentifyMethodId(?int $id): self {
		$this->options->setIdentifyMethodId($id);
		return $this;
	}

	public function setHost(string $host): self {
		$this->options->setHost($host);
		return $this;
	}

	/**
	 * @return static
	 */
	public function setFile(File $file): self {
		$this->initializeFileData();
		$this->file = $file;
		$this->fileData->status = $this->file->getStatus();
		return $this;
	}

	public function showValidateFile(bool $validateFile = true): self {
		$this->options->validateFile($validateFile);
		return $this;
	}

	private function setFileOrFail(callable $resolver): self {
		try {
			$file = $resolver();
		} catch (\Throwable $e) {
			// TRANSLATORS Error shown when LibreSign cannot validate the uploaded or referenced document for signing.
			throw new LibresignException($this->l10n->t('Invalid data to validate file'), 404, $e);
		}

		if (!$file instanceof File) {
			// TRANSLATORS Error shown when the document identifier used in a signing flow is invalid.
			throw new LibresignException($this->l10n->t('Invalid file identifier'), 404);
		}

		return $this->setFile($file);
	}

	public function setFileById(int $fileId): self {
		return $this->setFileOrFail(fn (): File => $this->fileMapper->getById($fileId));
	}

	public function setFileByUuid(string $uuid): self {
		return $this->setFileOrFail(fn (): File => $this->fileMapper->getByUuid($uuid));
	}

	public function setFileBySignerUuid(string $uuid): self {
		return $this->setFileOrFail(fn (): File => $this->fileMapper->getBySignerUuid($uuid));
	}

	public function setFileByNodeId(int $nodeId): self {
		return $this->setFileOrFail(fn (): File => $this->fileMapper->getByNodeId($nodeId));
	}

	public function validateUploadedFile(array $file): void {
		$this->uploadHelper->validateUploadedFile($file);
	}

	public function setFileFromRequest(?array $file): self {
		if ($file === null) {
			// TRANSLATORS Error shown when an action expected an uploaded document and none was provided.
			throw new InvalidArgumentException($this->l10n->t('No file provided'));
		}
		$this->initializeFileData();
		$this->uploadHelper->validateUploadedFile($file);

		$this->fileContent = file_get_contents($file['tmp_name']);
		$mimeType = $this->mimeService->getMimeType($this->fileContent);
		if ($mimeType !== 'application/pdf') {
			$this->fileContent = '';
			unlink($file['tmp_name']);
			// TRANSLATORS Error shown when the uploaded document is invalid for LibreSign.
			throw new InvalidArgumentException($this->l10n->t('Invalid file provided'));
		}
		$this->fileData->size = $file['size'];

		$memoryFile = fopen($file['tmp_name'], 'rb');
		try {
			$this->certData = $this->pkcs12Handler->getCertificateChain($memoryFile);
			$this->fileData->status = FileStatus::SIGNED->value;
		} catch (LibresignException) {
			$this->fileData->status = FileStatus::DRAFT->value;
		}
		fclose($memoryFile);
		unlink($file['tmp_name']);
		$this->fileData->hash = hash('sha256', $this->fileContent);
		try {
			$libresignFile = $this->fileMapper->getBySignedHash($this->fileData->hash);
			$this->setFile($libresignFile);
		} catch (DoesNotExistException) {
			$this->fileData->status = FileStatus::NOT_LIBRESIGN_FILE->value;
			// There is no stored record to read the page count, PDF version and
			// metadata from, so report the same empty values MetadataLoader uses
			// when a record has none, instead of leaving them out of the response.
			$this->fileData->totalPages = 0;
			$this->fileData->pdfVersion = '';
			$this->fileData->metadata = ValidationMetadataNormalizer::normalize([], (string)$file['name'], 0);
		}
		$this->fileData->name = $file['name'];
		return $this;
	}

	private function getFile(): \OCP\Files\File {
		$nodeId = $this->file->getSignedNodeId();
		if (!$nodeId) {
			$nodeId = $this->file->getNodeId();
		}
		$fileToValidate = $this->folderService->getReadableNodeById($this->file->getUserId(), $nodeId);
		if (!$fileToValidate instanceof \OCP\Files\File) {
			// TRANSLATORS Error shown when the requested document cannot be found.
			throw new LibresignException($this->l10n->t('File not found'), 404);
		}
		return $fileToValidate;
	}

	public function getStatus(): int {
		return $this->file->getStatus();
	}

	public function isLibresignFile(int $nodeId): bool {
		return $this->fileMapper->nodeIdExists($nodeId);
	}

	public function getSignedNodeId(): ?int {
		$status = $this->file->getStatus();

		if (!in_array($status, [FileStatus::PARTIAL_SIGNED->value, FileStatus::SIGNED->value])) {
			return null;
		}
		return $this->file->getSignedNodeId();
	}

	private function loadSigners(): void {
		if (!$this->options->isShowSigners()) {
			return;
		}

		if (!$this->file instanceof File) {
			if ($this->certData) {
				$this->signersLoader->loadSignersFromCertData($this->fileData, $this->certData, $this->options->getHost());
			}
			return;
		}

		$this->signersLoader->loadLibreSignSigners($this->file, $this->fileData, $this->options, $this->certData);

		if ($this->file->getSignedNodeId()) {
			$fileNode = $this->getFile();
			$certData = $this->certificateChainService->getCertificateChain($fileNode, $this->file, $this->options);
			if ($certData !== []) {
				$this->signersLoader->loadSignersFromCertData($this->fileData, $certData, $this->options->getHost());
			}
		}
		$this->loadSignRequestData();
	}

	private function loadSignRequestData(): void {
		if (empty($this->fileData->uuid)) {
			return;
		}

		$pdfRouteUuid = $this->fileData->uuid;

		if (!empty($this->fileData->signers) && is_array($this->fileData->signers)) {
			foreach ($this->fileData->signers as $signer) {
				if (!empty($signer->me) && isset($signer->sign_request_uuid)) {
					$pdfRouteUuid = $signer->sign_request_uuid;
					break;
				}
			}
		}

		$this->fileData->url = $this->urlGenerator->linkToRoute('libresign.page.getPdfFile', ['uuid' => $pdfRouteUuid]);
	}

	private function loadFileMetadata(): void {
		$this->metadataLoader->loadMetadata($this->file, $this->fileData);
	}

	private function loadSettings(): void {
		$this->settingsLoader->loadSettings($this->fileData, $this->options);
	}

	private function loadLibreSignData(): void {
		if (!$this->file instanceof File) {
			return;
		}
		$this->fileData->id = $this->file->getId();
		$this->fileData->uuid = $this->file->getUuid();
		$this->fileData->name = $this->file->getName();
		$this->fileData->status = $this->file->getStatus();
		$this->fileData->created_at = $this->file->getCreatedAt()->format(DateTimeInterface::ATOM);
		$this->fileData->statusText = $this->fileMapper->getTextOfStatus($this->file->getStatus());
		$this->fileData->nodeId = $this->file->getNodeId();
		$this->fileData->signatureFlow = SignatureFlow::fromNumeric($this->file->getSignatureFlow())->value;
		$this->fileData->docmdpLevel = $this->file->getDocmdpLevel();
		$this->fileData->nodeType = $this->file->getNodeType();
		// Validation is public: only the requester learns about the freeze.
		if ($this->options->getMe() instanceof IUser && $this->options->getMe()->getUID() === $this->file->getUserId()) {
			$this->fileData->policySnapshotFrozen = FileStatusService::isPolicySnapshotFrozen(
				$this->file,
				$this->file->hasParent() ? $this->envelopeService->getEnvelopeByFileId($this->file->getId()) : null,
			);
			$observerProfileEnabled = $this->getStoredObserverProfile();
			if ($observerProfileEnabled !== null) {
				$this->fileData->observerProfileEnabled = $observerProfileEnabled;
			}
		}

		if ($this->fileData->nodeType !== 'envelope' && !$this->file->getParentFileId()) {
			$fileId = $this->file->getId();

			$childrenFiles = $this->fileMapper->getChildrenFiles($fileId);

			if ($childrenFiles !== []) {
				$this->file->setNodeType('envelope');
				$this->fileMapper->update($this->file);

				$this->fileData->nodeType = 'envelope';
				$this->fileData->filesCount = count($childrenFiles);
				$this->fileData->files = [];
			}
		}

		if ($this->fileData->nodeType === 'envelope') {
			$metadata = $this->file->getMetadata();
			$this->fileData->filesCount = $metadata['filesCount'] ?? 0;
			$this->fileData->files = [];
			$this->loadEnvelopeFiles();
			if ($this->file->getStatus() === FileStatus::SIGNED->value) {
				$latestSignedDate = $this->getLatestSignedDateFromEnvelope();
				if ($latestSignedDate instanceof \DateTime) {
					$this->fileData->signedDate = $latestSignedDate->format(DateTimeInterface::ATOM);
				}
			}
		}

		$this->fileData->requested_by = [
			'userId' => $this->file->getUserId(),
			'displayName' => $this->userManager->get($this->file->getUserId())->getDisplayName(),
		];
		$this->fileData->file = $this->urlGenerator->linkToRoute('libresign.page.getPdf', ['uuid' => $this->file->getUuid()]);

		$this->loadEnvelopeData();

		if (!isset($this->fileData->files) || !is_array($this->fileData->files)) {
			$this->fileData->files = [];
		}
	}

	private function getStoredObserverProfile(): ?bool {
		$stored = (new FrozenFilePolicySnapshotResolver(
			$this->fileMapper,
			ObserverProfilePolicy::KEY,
			static fn (mixed $value): array => ['enabled' => ObserverProfilePolicyValue::normalize($value)],
		))->findSnapshot($this->file);
		return $stored['enabled'] ?? null;
	}

	private function loadVisibleElements(): void {
		if (!$this->options->isShowVisibleElements()) {
			return;
		}
		$this->fileData->visibleElements = [];

		if (!$this->file instanceof File) {
			return;
		}

		$fileIds = [$this->file->getId()];
		$childMetadataMap = [];
		if ($this->file->getNodeType() === 'envelope') {
			$childrenFiles = $this->fileMapper->getChildrenFiles($this->file->getId());
			foreach ($childrenFiles as $childFile) {
				$fileIds[] = $childFile->getId();
				$childMetadataMap[$childFile->getId()] = $childFile->getMetadata();
			}
		}

		$signers = $this->signRequestMapper->getByMultipleFileId($fileIds);
		$fileMetadata = $this->file->getMetadata();
		$formattedElementsBySigner = [];
		foreach ($this->signRequestMapper->getVisibleElementsFromSigners($signers) as $signRequestId => $visibleElements) {
			if (empty($visibleElements)) {
				continue;
			}
			$elementFileId = $visibleElements[0]->getFileId();
			$metadata = $childMetadataMap[$elementFileId] ?? $fileMetadata;
			$formattedElementsBySigner[$signRequestId] = $this->fileElementService->formatVisibleElements($visibleElements, $metadata);
			$this->fileData->visibleElements = array_merge(
				$formattedElementsBySigner[$signRequestId],
				$this->fileData->visibleElements
			);
		}
		foreach ($this->fileData->signers as $signer) {
			$signer->visibleElements = $formattedElementsBySigner[$signer->signRequestId ?? null] ?? [];
		}
	}

	private function getLatestSignedDateFromEnvelope(): ?\DateTime {
		if (!$this->file instanceof File || $this->file->getNodeType() !== 'envelope') {
			return null;
		}

		$childrenFiles = $this->fileMapper->getChildrenFiles($this->file->getId());
		$latestDate = null;

		$childFileIds = array_map(fn (File $childFile) => $childFile->getId(), $childrenFiles);
		if ($childFileIds === []) {
			return null;
		}

		$signRequests = $this->signRequestMapper->getByMultipleFileId($childFileIds);
		foreach ($signRequests as $signRequest) {
			$signed = $signRequest->getSigned();
			if ($signed && (!$latestDate || $signed > $latestDate)) {
				$latestDate = $signed;
			}
		}

		return $latestDate;
	}

	private function loadEnvelopeFiles(): void {
		if (!$this->file instanceof File || $this->file->getNodeType() !== 'envelope') {
			return;
		}

		$childrenFiles = $this->fileMapper->getChildrenFiles($this->file->getId());
		foreach ($childrenFiles as $childFile) {
			$this->fileData->files[] = $this->buildEnvelopeChildData($childFile);
		}
	}

	private function buildEnvelopeChildData(File $childFile): stdClass {
		return $this->envelopeAssembler->buildEnvelopeChildData($childFile, $this->options);
	}

	private function loadEnvelopeData(): void {
		if (!$this->file instanceof File || !$this->file->hasParent()) {
			return;
		}

		$envelope = $this->envelopeService->getEnvelopeByFileId($this->file->getId());
		if (!$envelope instanceof File) {
			return;
		}

		$envelopeMetadata = $envelope->getMetadata();
		$this->fileData->envelope = [
			'id' => $envelope->getId(),
			'uuid' => $envelope->getUuid(),
			'name' => $envelope->getName(),
			'status' => $envelope->getStatus(),
			'statusText' => $this->fileMapper->getTextOfStatus($envelope->getStatus()),
			'filesCount' => $envelopeMetadata['filesCount'] ?? 0,
			'files' => [],
		];
	}

	private function loadMessages(): void {
		$this->messagesLoader->loadMessages($this->file, $this->fileData, $this->options, $this->certData);
	}

	/**
	 * @return LibresignValidatedFile
	 */
	public function toArray(): array {
		$this->loadLibreSignData();
		$this->loadFileMetadata();
		$this->loadSettings();
		$this->loadSigners();
		$this->loadVisibleElements();
		$this->loadMessages();
		$this->computeEnvelopeSignersProgress();
		$this->syncSingleFileCollection();

		$return = json_decode(json_encode($this->fileData), true);
		$return['signers'] = array_values($return['signers'] ?? []);
		ksort($return);
		return $return;
	}

	private function syncSingleFileCollection(): void {
		if ($this->fileData->nodeType === 'envelope') {
			return;
		}

		$this->fileData->filesCount = 1;
		$file = (object)[
			'id' => $this->fileData->id,
			'uuid' => $this->fileData->uuid,
			'name' => $this->fileData->name,
			'status' => $this->fileData->status,
			'statusText' => $this->fileData->statusText,
			'nodeId' => $this->fileData->nodeId,
			'metadata' => $this->fileData->metadata,
			'totalPages' => $this->fileData->totalPages ?? 0,
			'pdfVersion' => $this->fileData->pdfVersion ?? '',
			'size' => $this->fileData->size ?? 0,
			'signers' => $this->mapSignerDetailsToSummary($this->fileData->signers ?? []),
		];
		if ($this->fileData->uuid !== '') {
			$file->file = $this->urlGenerator->linkToRoute('libresign.page.getPdf', ['uuid' => $this->fileData->uuid]);
		}
		$this->fileData->files = [$file];
	}

	/**
	 * @param LibresignSignerDetail[] $signers
	 * @return LibresignValidatedChildSigner[]
	 */
	private function mapSignerDetailsToSummary(array $signers): array {
		$summaries = [];

		foreach ($signers as $signer) {
			$signerData = is_object($signer) ? (array)$signer : $signer;
			if (!is_array($signerData)) {
				continue;
			}

			$signRequestId = $this->extractValidSignRequestId($signerData);
			if ($signRequestId === null) {
				continue;
			}

			$email = $signerData['email'] ?? null;
			$signed = $signerData['signed'] ?? null;
			$identifyMethods = $this->normalizeSignerIdentifyMethods($signerData['identifyMethods'] ?? null);

			// The signer entries were already presented for the current viewer
			// (see SignersLoader): the summary keeps that decision as it is,
			// including the absence of the real status of a redacted signer.
			$summary = [
				'signRequestId' => $signRequestId,
				'displayName' => isset($signerData['displayName']) ? (string)$signerData['displayName'] : '',
				'email' => is_string($email) ? $email : null,
				'signed' => is_string($signed) ? $signed : null,
				'displayStatus' => $this->normalizeSignerDisplayStatus($signerData['displayStatus'] ?? null, $signerData['status'] ?? null),
				'statusText' => isset($signerData['statusText']) ? (string)$signerData['statusText'] : '',
			];
			$status = $this->normalizeSignerSummaryStatus($signerData['status'] ?? null);
			if ($status !== null) {
				$summary['status'] = $status;
			}

			if ($identifyMethods !== null) {
				$summary['identifyMethods'] = $identifyMethods;
			}
			if (isset($signerData['visibleElements'])) {
				$summary['visibleElements'] = $signerData['visibleElements'];
			}

			$summaries[] = $summary;
		}

		return $summaries;
	}

	/**
	 * @return 0|1|2|3|4|null
	 */
	private function normalizeSignerSummaryStatus(mixed $status): ?int {
		if ($status === null || $status === '') {
			return null;
		}
		return SignRequestStatus::tryFrom((int)$status)?->value;
	}

	/**
	 * @return 'draft'|'ready_to_sign'|'signed'|'rejected'|'observing'|'not_signed'
	 */
	private function normalizeSignerDisplayStatus(mixed $displayStatus, mixed $status): string {
		if (is_string($displayStatus) && ($known = SignerDisplayStatus::tryFrom($displayStatus)) !== null) {
			return $known->value;
		}
		$normalizedStatus = $this->normalizeSignerSummaryStatus($status);
		if ($normalizedStatus === null) {
			return SignerDisplayStatus::NOT_SIGNED->value;
		}
		return SignerDisplayStatus::fromSignRequestStatus(SignRequestStatus::from($normalizedStatus))->value;
	}

	/**
	 * @return list<LibresignIdentifyMethod>|null
	 */
	private function normalizeSignerIdentifyMethods(mixed $identifyMethods): ?array {
		if (!is_array($identifyMethods)) {
			return null;
		}

		/** @var list<LibresignIdentifyMethod> $normalizedMethods */
		$normalizedMethods = [];

		foreach ($identifyMethods as $identifyMethod) {
			$identifyMethodData = is_object($identifyMethod) ? (array)$identifyMethod : $identifyMethod;
			if (!is_array($identifyMethodData)) {
				continue;
			}

			$method = match ($identifyMethodData['method'] ?? null) {
				'account', 'email', 'signal', 'sms', 'telegram', 'whatsapp', 'whatsappbusiness', 'xmpp' => $identifyMethodData['method'],
				default => null,
			};

			$value = $identifyMethodData['value'] ?? null;
			$requirement = $this->normalizeIdentifyMethodRequirement(
				$identifyMethodData['requirement'] ?? null,
				$identifyMethodData['mandatory'] ?? null,
			);

			if ($method === null || !is_string($value) || $requirement === null) {
				continue;
			}

			/** @var LibresignIdentifyMethod $normalizedMethod */
			$normalizedMethod = [
				'method' => $method,
				'value' => $value,
				'requirement' => $requirement,
			];

			$normalizedMethods[] = $normalizedMethod;
		}

		return $normalizedMethods === [] ? null : $normalizedMethods;
	}

	private function normalizeIdentifyMethodRequirement(mixed $requirement, mixed $mandatory): ?string {
		if (is_string($requirement)) {
			$normalizedRequirement = IdentifyMethodRequirement::tryFrom(trim($requirement));
			if ($normalizedRequirement !== null) {
				return $normalizedRequirement->value;
			}
		}

		$mandatoryValue = $this->normalizeNonNegativeInt($mandatory);

		return match ($mandatoryValue) {
			0 => IdentifyMethodRequirement::OPTIONAL->value,
			1 => IdentifyMethodRequirement::REQUIRED->value,
			default => null,
		};
	}

	/**
	 * @psalm-return non-negative-int|null
	 */
	private function normalizeNonNegativeInt(mixed $value): ?int {
		if (is_int($value) && $value >= 0) {
			return $value;
		}

		if (is_string($value) && ctype_digit($value)) {
			$normalizedValue = (int)$value;
			/** @var non-negative-int $normalizedValue */
			return $normalizedValue;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $signerData
	 */
	private function extractValidSignRequestId(array $signerData): ?int {
		$signRequestId = $signerData['signRequestId'] ?? null;

		if (is_int($signRequestId)) {
			return $signRequestId;
		}

		if (is_string($signRequestId) && ctype_digit($signRequestId)) {
			return (int)$signRequestId;
		}

		return null;
	}

	private function computeEnvelopeSignersProgress(): void {
		if (!$this->file instanceof File || $this->file->getParentFileId() || empty($this->fileData->signers)) {
			return;
		}

		$childrenFiles = $this->fileMapper->getChildrenFiles($this->file->getId());
		if ($childrenFiles === []) {
			return;
		}

		$childFileIds = array_map(fn (File $childFile) => $childFile->getId(), $childrenFiles);
		$allSignRequests = $this->signRequestMapper->getByMultipleFileId($childFileIds);

		$signRequestsByFileId = array_fill_keys($childFileIds, []);
		foreach ($allSignRequests as $signRequest) {
			$signRequestsByFileId[$signRequest->getFileId()][] = $signRequest;
		}

		$identifyMethodsBySignRequest = [];
		if (!empty($allSignRequests)) {
			$allSignRequestIds = array_map(fn (SignRequest $sr) => $sr->getId(), $allSignRequests);
			$identifyMethodsBySignRequest = $this->identifyMethodService
				->setIsRequest(false)
				->getIdentifyMethodsFromSignRequestIds($allSignRequestIds);
		}

		$this->envelopeProgressService->computeProgress(
			$this->fileData,
			$this->file,
			$childrenFiles,
			$signRequestsByFileId,
			$identifyMethodsBySignRequest
		);
	}

	public function delete(int $fileId, bool $deleteFile = true): void {
		$files = [];
		$updatedEnvelopes = [];
		try {
			$files = $this->atomic(function () use ($fileId, &$updatedEnvelopes): array {
				$files = $this->collectFilesForDeletion($fileId);
				$this->decrementSurvivingEnvelopeCounts($files, $updatedEnvelopes);
				foreach ($files as $file) {
					$this->deleteFileRecords($file);
				}
				return $files;
			}, $this->db);
		} finally {
			// A concurrent reader may have cached a deleted row before commit.
			foreach ([...$updatedEnvelopes, ...$files] as $file) {
				try {
					$this->fileMapper->invalidateCachedEntity($file);
				} catch (\Exception $e) {
					$this->logger->warning('Unable to invalidate file cache after deletion transaction', ['exception' => $e]);
				}
			}
		}

		if ($deleteFile) {
			$this->deletePhysicalFiles($files);
		}
	}

	/** @param list<File> $files */
	private function deletePhysicalFiles(array $files): void {
		$failure = null;
		foreach ($files as $file) {
			foreach (array_unique([$file->getSignedNodeId(), $file->getNodeId()]) as $nodeId) {
				try {
					$this->deletePhysicalFileIfPossible($nodeId);
				} catch (\Exception $e) {
					$failure ??= $e;
					$this->logger->error('Unable to remove storage node after LibreSign record deletion', [
						'fileId' => $file->getId(),
						'nodeId' => $nodeId,
						'exception' => $e,
					]);
				}
			}
		}
		if ($failure instanceof \Exception) {
			throw $failure;
		}
	}

	/** @return list<File> All records are locked and checked before any deletion. */
	private function collectFilesForDeletion(int $fileId): array {
		$file = $this->fileMapper->lockForIdDocDecision($fileId);
		try {
			$document = $this->idDocsMapper->getByFileId($fileId, true);
			if ($document->getRejectedAt() !== null) {
				// TRANSLATORS Error shown when trying to delete a rejected identification document that must remain in the audit history.
				throw new LibresignException($this->l10n->t('Rejected documents are retained for audit purposes.'));
			}
			if ($file->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value) {
				// TRANSLATORS Error when a document cannot be deleted because it, or its approval, is being signed.
				throw new LibresignException($this->l10n->t('This document is being signed.'));
			}
		} catch (DoesNotExistException) {
			// Ordinary signature requests have no identification-document record.
			$this->assertSigningJobIsNotRunning($file);
		}
		$files = [];
		if ($file->getNodeType() === 'envelope') {
			foreach ($this->fileMapper->getChildrenFiles($fileId) as $childFile) {
				array_push($files, ...$this->collectFilesForDeletion($childFile->getId()));
			}
		}
		$files[] = $file;
		return $files;
	}

	/**
	 * A document being signed is kept while its worker may still write it, but
	 * not forever: nothing releases the status of an interrupted job.
	 */
	private function assertSigningJobIsNotRunning(File $file): void {
		if ($file->getStatus() === FileStatus::SIGNING_IN_PROGRESS->value
			&& !FileMapper::isStaleSigning($file, new \DateTime('-' . FileMapper::SIGNING_STALE_AFTER_MINUTES . ' minutes'))
		) {
			// TRANSLATORS Error when a document cannot be deleted because it, or its approval, is being signed.
			throw new LibresignException($this->l10n->t('This document is being signed.'));
		}
	}

	private function deleteFileRecords(File $file): void {
		$this->fileElementService->deleteVisibleElements($file->getId());
		$list = $this->signRequestMapper->getByFileId($file->getId());
		foreach ($list as $signRequest) {
			$this->identifyMethodService->deleteBySignRequestId($signRequest->getId());
			$this->signRequestMapper->delete($signRequest);
		}
		$this->idDocsMapper->deleteByFileId($file->getId());
		$this->fileMapper->delete($file);
	}

	private function deletePhysicalFileIfPossible(?int $nodeId): void {
		if ($nodeId === null) {
			return;
		}

		try {
			$nextcloudFile = $this->folderService->getFileByNodeId($nodeId);
			$parentFolder = $nextcloudFile->getParent();
			$nextcloudFile->delete();
			$this->deleteEmptyFolder($parentFolder);
		} catch (NotFoundException|TypeError) {
		}
	}

	private function deleteEmptyFolder(\OCP\Files\Folder $folder): void {
		try {
			$contents = $folder->getDirectoryListing();
			if (count($contents) === 0) {
				$folder->delete();
			}
		} catch (\Exception $e) {
			$this->logger->debug('Could not delete empty folder: ' . $e->getMessage(), [
				'exception' => $e,
			]);
		}
	}

	public function processUploadedFilesWithRollback(array $filesArray, IUser $user, array $settings): array {
		return $this->uploadProcessor->processUploadedFilesWithRollback($filesArray, $user, $settings);
	}

	public function updateEnvelopeFilesCount(File $envelope, int $delta = 0): void {
		$this->changeEnvelopeFilesCount($envelope, $delta);
		$this->fileMapper->update($envelope);
	}

	private function changeEnvelopeFilesCount(File $envelope, int $delta): void {
		$metadata = $envelope->getMetadata() ?? [];
		$currentCount = $metadata['filesCount'] ?? 0;
		$metadata['filesCount'] = max(0, $currentCount + $delta);
		$envelope->setMetadata($metadata);
	}

	/**
	 * @param list<File> $files
	 * @param array<int, File> $updatedEnvelopes
	 */
	private function decrementSurvivingEnvelopeCounts(array $files, array &$updatedEnvelopes): void {
		$deletedIds = array_fill_keys(array_map(static fn (File $file): int => $file->getId(), $files), true);
		$decrements = [];
		foreach ($files as $file) {
			$parentId = $file->getParentFileId();
			if ($parentId !== null && !isset($deletedIds[$parentId])) {
				$decrements[$parentId] = ($decrements[$parentId] ?? 0) + 1;
			}
		}
		foreach ($decrements as $parentId => $count) {
			try {
				$envelope = $this->fileMapper->getByIdForUpdate($parentId);
			} catch (DoesNotExistException) {
				// Older versions could leave a document pointing to a deleted envelope.
				continue;
			}
			if ($envelope->isEnvelope()) {
				// The job of an envelope signs its documents.
				$this->assertSigningJobIsNotRunning($envelope);
				$updatedEnvelopes[$parentId] = $envelope;
				$this->changeEnvelopeFilesCount($envelope, -$count);
				$this->fileMapper->updateWithoutCache($envelope);
			}
		}
	}
}
