<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use DateTime;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use OC\AppFramework\Http as AppFrameworkHttp;
use OCA\Libresign\BackgroundJob\SignSingleFileJob;
use OCA\Libresign\DataObjects\VisibleElementAssoc;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest as SignRequestEntity;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Db\UserElementMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Events\SignedEventFactory;
use OCA\Libresign\Exception\FooterStampUnavailableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Exception\SigningDeferredException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Handler\SignEngine\IPkcs12SignEngineHandler;
use OCA\Libresign\Handler\SignEngine\ISignEngineHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Handler\SignEngine\SignEngineFactory;
use OCA\Libresign\Handler\SignEngine\SignEngineHandler;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\Crl\CrlService;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\IdDoc\IdDocApprovalGuard;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\IToken;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\SignRequest\SignRequestService;
use OCA\Libresign\Service\SignRequest\StatusService;
use OCA\Libresign\Service\Validation\IdentityDocumentValidator;
use OCA\Libresign\Service\Validation\SignerValidator;
use OCA\Libresign\Service\Validation\SigningRequestValidator;
use OCA\Libresign\Service\Webhook\NativeWebhookEventPublisher;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ICredentialsManager;
use OCP\Security\ISecureRandom;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sabre\DAV\UUIDUtil;

class SignFileService {
	use TTransactional;

	private const string PENDING_SIGNATURE_PUBLICATION = SignRequestEntity::PENDING_SIGNATURE_PUBLICATION;

	private ?string $signatureSessionId = null;
	private ?SignRequestEntity $signRequest = null;
	private string $password = '';
	private ?FileEntity $libreSignFile = null;
	/** @var array<int, VisibleElementAssoc> indexed by fileElementId */
	private $elements = [];
	private array $elementsInput = [];
	private bool $signWithoutPassword = false;
	private ?string $signatureMethodName = null;
	private ?File $fileToSign = null;
	private ?File $createdSignedFile = null;
	private string $userUniqueIdentifier = '';
	private string $friendlyName = '';
	private ?IUser $user = null;
	private ?ISignEngineHandler $engine = null;
	// The stamp and the validation URL read the footer of the same file.
	private ?FileEntity $footerPolicyFile = null;
	private string $footerPolicyValue = '';

	public function __construct(
		protected IL10N $l10n,
		private FileMapper $fileMapper,
		private SignRequestMapper $signRequestMapper,
		private IdDocsMapper $idDocsMapper,
		private FooterHandler $footerHandler,
		protected FolderService $folderService,
		protected LoggerInterface $logger,
		private IAppConfig $appConfig,
		protected IdentityDocumentValidator $identityDocumentValidator,
		protected SigningRequestValidator $signingRequestValidator,
		protected SignerValidator $signerValidator,
		private SignerElementsService $signerElementsService,
		private IUserSession $userSession,
		private IDateTimeZone $dateTimeZone,
		private FileElementMapper $fileElementMapper,
		private UserElementMapper $userElementMapper,
		private IEventDispatcher $eventDispatcher,
		protected ISecureRandom $secureRandom,
		private IURLGenerator $urlGenerator,
		private IdentifyMethodMapper $identifyMethodMapper,
		private ITempManager $tempManager,
		private SigningCoordinatorService $signingCoordinatorService,
		private IdentifyMethodService $identifyMethodService,
		private ITimeFactory $timeFactory,
		protected SignEngineFactory $signEngineFactory,
		private SignedEventFactory $signedEventFactory,
		private Pdf $pdf,
		private DocMdpHandler $docMdpHandler,
		private PdfSignatureDetectionService $pdfSignatureDetectionService,
		private SequentialSigningService $sequentialSigningService,
		private FileStatusService $fileStatusService,
		private StatusService $statusService,
		private IJobList $jobList,
		private ICredentialsManager $credentialsManager,
		private EnvelopeStatusDeterminer $envelopeStatusDeterminer,
		private CrlService $crlService,
		private TsaValidationService $tsaValidationService,
		private PfxProvider $pfxProvider,
		private SubjectAlternativeNameService $subjectAlternativeNameService,
		private SignRequestService $signRequestService,
		private PolicyService $policyService,
		private TemporarySignatureImageService $temporarySignatureImageService,
		private NotificationDeliveryMapper $notificationDeliveries,
		private SigningWorkflowStatusResolver $signingWorkflowStatusResolver,
		private IDBConnection $db,
		private ILockingProvider $lockingProvider,
		private NativeWebhookEventPublisher $webhooks,
		private IdDocApprovalGuard $idDocApprovalGuard,
	) {
	}

	/**
	 * Can delete sing request
	 */
	public function canDeleteRequestSignature(array $data): void {
		if (!empty($data['uuid'])) {
			$signatures = $this->signRequestMapper->getByFileUuid($data['uuid']);
		} elseif (!empty($data['file']['nodeId'])) {
			$signatures = $this->signRequestMapper->getByNodeId($data['file']['nodeId']);
		} else {
			// TRANSLATORS Error shown when a signing action is missing both the document identifier and the file object.
			throw new \Exception($this->l10n->t('Please provide either UUID or File object'));
		}
		$signed = array_filter($signatures, fn ($s) => $s->getSigned());
		if ($signed) {
			// TRANSLATORS Error shown when trying to sign a document that is already fully signed.
			throw new \Exception($this->l10n->t('Document already signed'));
		}
		array_walk($data['signers'], function ($signer) use ($signatures): void {
			$exists = array_filter($signatures, function (SignRequestEntity $signRequest) use ($signer) {
				$identifyMethod = $this->identifyMethodService->getIdentifiedMethod($signRequest->getId());
				if ($identifyMethod->getName() === 'email') {
					return $identifyMethod->getEntity()->getIdentifierValue() === $signer['email'];
				}
				return false;
			});
			if (!$exists) {
				// TRANSLATORS Error shown when notifying or signing for a person who was never asked to sign. %s is their email.
				throw new \Exception($this->l10n->t('No signature was requested from %s', $signer['email']));
			}
		});
	}

	/**
	 * @return static
	 */
	public function setLibreSignFile(FileEntity $libreSignFile): self {
		$this->libreSignFile = $libreSignFile;
		return $this;
	}

	public function setUserUniqueIdentifier(string $identifier): self {
		$this->userUniqueIdentifier = $identifier;
		return $this;
	}

	public function setFriendlyName(string $friendlyName): self {
		$this->friendlyName = $friendlyName;
		return $this;
	}

	/**
	 * @return static
	 */
	public function setSignRequest(SignRequestEntity $signRequest): self {
		$this->signRequest = $signRequest;
		return $this;
	}

	/**
	 * @return static
	 */
	public function setSignWithoutPassword(bool $signWithoutPassword = true): self {
		$this->signWithoutPassword = $signWithoutPassword;
		return $this;
	}

	public function setSignatureMethod(?string $signatureMethodName): self {
		$this->signatureMethodName = $signatureMethodName;
		return $this;
	}

	/**
	 * @return static
	 */
	public function setPassword(?string $password = null): self {
		$this->password = $password;
		return $this;
	}

	public function setCurrentUser(?IUser $user): self {
		$this->user = $user;
		return $this;
	}

	public function prepareForSigning(
		FileEntity $libreSignFile,
		SignRequestEntity $signRequest,
		?IUser $user,
		string $userIdentifier,
		string $displayName,
		bool $signWithoutPassword,
		?string $password = null,
		?string $signatureMethodName = null,
	): self {
		if ($signWithoutPassword) {
			$this->setSignWithoutPassword();
		} else {
			$this->setPassword($password);
		}

		return $this
			->setLibreSignFile($libreSignFile)
			->setSignRequest($signRequest)
			->setCurrentUser($user)
			->setUserUniqueIdentifier($userIdentifier)
			->setFriendlyName($displayName)
			->setSignatureMethod($signatureMethodName);
	}

	public function setVisibleElements(array $list): self {
		$this->elementsInput = $list;
		if (!$this->signRequest instanceof SignRequestEntity) {
			return $this;
		}
		$fileId = $this->signRequest->getFileId();
		$signRequestId = $this->signRequest->getId();

		if (empty($list) && ($fileId === null || $signRequestId === null)) {
			return $this;
		}

		if ($fileId === null || $signRequestId === null) {
			// TRANSLATORS Error shown when the document to sign cannot be found.
			throw new LibresignException($this->l10n->t('File not found'));
		}

		$fileElements = $this->fileElementMapper->getByFileIdAndSignRequestId($fileId, $signRequestId);
		$canCreateSignature = $this->signerElementsService->canCreateSignature();
		$newElements = [];

		foreach ($fileElements as $fileElement) {
			$fileElementId = $fileElement->getId();
			if (!$canCreateSignature) {
				$newElements[$fileElementId] = new VisibleElementAssoc($fileElement);
				continue;
			}
			$element = $this->array_find($list, fn (array $element): bool => ($element['documentElementId'] ?? '') === $fileElementId);
			if (!$element) {
				// No user-submitted image for this element (e.g. clickToSign).
				// Still include the file element so the admin background image (n0 layer)
				// is rendered in the signature stamp on the document.
				$newElements[$fileElementId] = new VisibleElementAssoc($fileElement);
				continue;
			}
			$nodeId = $this->getNodeId($element, $fileElement);

			$existing = $this->elements[$fileElementId] ?? null;
			if ($existing instanceof VisibleElementAssoc && $this->temporarySignatureImageService->isAvailable($existing->getTempFile())) {
				$newElements[$fileElementId] = $existing;
				continue;
			}

			$newElements[$fileElementId] = $this->bindFileElementWithTempFile($fileElement, $nodeId);
		}

		$this->elements = $newElements;

		return $this;
	}

	private function restoreMissingVisibleElementImages(): void {
		foreach ($this->elements as $element) {
			if ($element->getTempFile() !== '' && !$this->temporarySignatureImageService->isAvailable($element->getTempFile())) {
				// Rebuild from the stored signature, not from a temporary path that may have been cleaned.
				$this->setVisibleElements($this->elementsInput);
				return;
			}
		}
	}

	private function getNodeId(?array $element, FileElement $fileElement): int {
		if ($this->isValidElement($element)) {
			return (int)$element['profileNodeId'];
		}

		return $this->retrieveUserElement($fileElement);
	}

	private function isValidElement(?array $element): bool {
		if (is_array($element) && !empty($element['profileNodeId']) && is_int($element['profileNodeId'])) {
			return true;
		}
		$this->logger->error('Invalid data provided for signing file.', ['element' => $element]);
		// TRANSLATORS Error shown when the data required to apply a digital signature is missing or invalid.
		throw new LibresignException($this->l10n->t('Invalid data to sign file'), 1);
	}

	private function retrieveUserElement(FileElement $fileElement): int {
		try {
			if (!$this->user instanceof IUser) {
				throw new Exception('User not set');
			}
			$userElement = $this->userElementMapper->findOne([
				'user_id' => $this->user->getUID(),
				'type' => $fileElement->getType(),
			]);
		} catch (MultipleObjectsReturnedException|DoesNotExistException|Exception) {
			// TRANSLATORS Error shown when signing requires a visible signature or initials image and the signer has not defined one yet.
			throw new LibresignException($this->l10n->t('You need to define a visible signature or initials to sign this document.'));
		}
		return $userElement->getNodeId();
	}

	private function bindFileElementWithTempFile(FileElement $fileElement, int $nodeId): VisibleElementAssoc {
		try {
			$node = $this->getNode($nodeId);
			if (!$node) {
				throw new \Exception('Node content is empty or unavailable.');
			}
		} catch (\Throwable) {
			// TRANSLATORS Error shown when signing requires a visible signature or initials image and the signer has not defined one yet.
			throw new LibresignException($this->l10n->t('You need to define a visible signature or initials to sign this document.'));
		}

		$content = $node->getContent();
		if (empty($content)) {
			$this->logger->error('Failed to retrieve content for node.', ['nodeId' => $nodeId, 'fileElement' => $fileElement]);
			// TRANSLATORS Error shown when signing requires a visible signature or initials image and the signer has not defined one yet.
			throw new LibresignException($this->l10n->t('You need to define a visible signature or initials to sign this document.'));
		}
		$tempFile = $this->temporarySignatureImageService->create($nodeId, $content);
		return new VisibleElementAssoc($fileElement, $tempFile);
	}

	private function getNode(int $nodeId): ?File {
		try {
			return $this->folderService->getFileByNodeId($nodeId);
		} catch (\Throwable) {
			$filesOfElementes = $this->signatureSessionId === null
				? $this->signerElementsService->getElementsFromSession()
				: $this->signerElementsService->getElementsFromSession($this->signatureSessionId);
			return $this->array_find($filesOfElementes, fn ($file) => $file->getId() === $nodeId);
		}
	}

	/**
	 * Fallback to PHP < 8.4
	 *
	 * Reference: https://www.php.net/manual/en/function.array-find.php#130257
	 *
	 * @todo remove this after minor PHP version is >= 8.4
	 * @deprecated This method will be removed once the minimum PHP version is >= 8.4. Use native array_find instead.
	 */
	private function array_find(array $array, callable $callback): mixed {
		foreach ($array as $key => $value) {
			if ($callback($value, $key)) {
				return $value;
			}
		}

		return null;
	}

	public function getVisibleElements(): array {
		return $this->elements;
	}

	/** Use only the storage context captured by a server-created signing job. */
	public function setSignatureSessionId(?string $sessionId): self {
		$this->signatureSessionId = $sessionId;
		return $this;
	}

	public function getJobArgumentsWithoutCredentials(): array {
		$args = [];
		if ($this->signatureSessionId !== null || !$this->user instanceof IUser) {
			$sessionId = $this->signatureSessionId ?? $this->signerElementsService->getSessionStorageId();
			if ($sessionId !== '') {
				$args['signatureSessionId'] = $sessionId;
			}
		}

		if (!empty($this->userUniqueIdentifier)) {
			$args['userUniqueIdentifier'] = $this->userUniqueIdentifier;
		}

		if (!empty($this->friendlyName)) {
			$args['friendlyName'] = $this->friendlyName;
		}

		if (!empty($this->elements)) {
			$args['visibleElements'] = $this->elements;
		}

		if ($this->signRequest instanceof SignRequestEntity && $this->signRequest->getMetadata()) {
			$args['metadata'] = $this->signRequest->getMetadata();
		}

		if ($this->user instanceof IUser) {
			$args['userId'] = $this->user->getUID();
		}

		return $args;
	}

	public function validateSigningRequirements(): void {
		$this->tsaValidationService->validateConfiguration();
	}

	public function sign(bool $queued = false): void {
		$signRequests = $this->getSignRequestsToSign();

		if (empty($signRequests)) {
			throw new LibresignException('No sign requests found to process');
		}

		$this->executeSigningStrategy($signRequests, $queued);
	}

	private function executeSigningStrategy(array $signRequests, bool $queued): ?DateTimeInterface {
		if ($this->signingCoordinatorService->shouldUseParallelProcessing(count($signRequests))) {
			return $this->processParallelSigning($signRequests);
		}
		return $this->signSequentially($signRequests, $queued);
	}

	/** Reconcile any already started child before enqueuing new writes. */
	private function requiresPublicationRecovery(array $signRequests): bool {
		foreach ($signRequests as $data) {
			if ($data['file']->hasParent() && ($data['signRequest']->hasPendingSignaturePublication() || $data['signRequest']->getSigned() !== null)) {
				return true;
			}
		}
		return false;
	}

	private function processParallelSigning(array $signRequests): ?DateTimeInterface {
		if ($this->requiresPublicationRecovery($signRequests)) {
			return $this->signSequentially($signRequests);
		}
		$this->enqueueParallelSigningJobs($signRequests, $this->getJobArgumentsWithoutCredentials());
		return $this->getLatestSignedDate($signRequests);
	}

	private function getLatestSignedDate(array $signRequests): ?DateTimeInterface {
		$latestSignedDate = null;

		foreach ($signRequests as $signRequestData) {
			try {
				$signRequest = $this->signRequestMapper->getById($signRequestData['signRequest']->getId());
				if ($signRequest->getSigned()) {
					$latestSignedDate = $signRequest->getSigned();
				}
			} catch (DoesNotExistException) {
			}
		}

		return $latestSignedDate;
	}

	public function signSingleFile(FileEntity $libreSignFile, SignRequestEntity $signRequest): void {
		if ($libreSignFile->hasParent()) {
			$previousState = $this->saveCachedState();
			$previousFile = $this->libreSignFile;
			$previousRequest = $this->signRequest;
			try {
				$signedDate = $this->signEnvelopeChild($libreSignFile, $signRequest);
				$context = $this->getEnvelopeContext();
				if (!$context['envelope'] instanceof FileEntity) {
					throw new RuntimeException('Envelope was not found after signing');
				}
				$this->updateEnvelopeStatus($context['envelope'], $context['envelopeSignRequest'], $signedDate, partialBatch: true);
			} finally {
				$this->libreSignFile = $previousFile;
				$this->signRequest = $previousRequest;
				$this->restoreCachedState($previousState);
			}
			return;
		}
		$this->signSingleFileUnlocked($libreSignFile, $signRequest);
	}

	private function signSingleFileUnlocked(FileEntity $libreSignFile, SignRequestEntity $signRequest): void {
		$previousState = $this->saveCachedState();
		$this->resetCachedState();

		if ($libreSignFile->getSignedHash()) {
			$this->restoreCachedState($previousState);
			return;
		}

		$completionContext = $libreSignFile->hasParent() || $libreSignFile->isEnvelope()
			? $this->getCompletionTarget($libreSignFile)
			: $libreSignFile;
		$previousCompletionStatus = $completionContext->getStatus();

		$previousLibreSignFile = $this->libreSignFile;
		$previousSignRequest = $this->signRequest;
		$this->libreSignFile = $libreSignFile;
		$this->signRequest = $signRequest;

		try {
			$previousApprovalStatus = $this->idDocApprovalGuard->beginSigning($libreSignFile, true);
			try {
				$this->setVisibleElements($this->elementsInput);
				$this->validateDocMdpAllowsSignatures();
			} catch (\Throwable $e) {
				$this->idDocApprovalGuard->releaseFailedSigning($libreSignFile, $previousApprovalStatus, $signRequest);
				throw $e;
			}

			try {
				$signedFile = $this->getEngine()->sign();
			} catch (LibresignException|Exception $e) {
				try {
					$this->cleanupUnsignedSignedFile();
					$this->recordSignatureAttempt($e);
				} finally {
					$this->idDocApprovalGuard->releaseFailedSigning($libreSignFile, $previousApprovalStatus, $signRequest);
				}
				throw $e;
			}

			$hash = $this->computeHash($signedFile);
			$this->updateSignRequest($hash);
			$this->updateLibreSignFile($libreSignFile, $signedFile->getId(), $hash);

			$this->dispatchSignedEvent();

			$envelopeContext = $this->getEnvelopeContext();
			if ($envelopeContext['envelope'] instanceof FileEntity) {
				$this->updateEnvelopeStatus(
					$envelopeContext['envelope'],
					$envelopeContext['envelopeSignRequest'] ?? null,
					$signRequest->getSigned()
				);
			} else {
				$this->dispatchCompletionIfTransition($completionContext, $previousCompletionStatus);
			}
		} finally {
			$this->libreSignFile = $previousLibreSignFile;
			$this->signRequest = $previousSignRequest;
			$this->restoreCachedState($previousState);
		}
	}

	private function saveCachedState(): array {
		return [
			'fileToSign' => $this->fileToSign,
			'createdSignedFile' => $this->createdSignedFile,
			'engine' => $this->engine,
		];
	}

	private function resetCachedState(): void {
		$this->fileToSign = null;
		$this->createdSignedFile = null;
		$this->engine = null;
	}

	private function restoreCachedState(array $state): void {
		$this->fileToSign = $state['fileToSign'];
		$this->createdSignedFile = $state['createdSignedFile'];
		$this->engine = $state['engine'];
	}

	public function enqueueParallelSigningJobs(array $signRequests, array $jobArguments = []): int {

		if (empty($signRequests)) {
			throw new LibresignException('No sign requests found to process');
		}

		$enqueued = 0;
		foreach ($signRequests as $signRequestData) {
			$file = $signRequestData['file'];
			$signRequest = $signRequestData['signRequest'];

			if ($file->hasParent() ? $signRequest->hasCompletedSigning() : (bool)$file->getSignedHash()) {
				continue;
			}

			$nodeId = $file->getNodeId();
			$userId = $file->getUserId() ?? $signRequest->getUserId();

			if ($nodeId === null || !$this->verifyFileExists($userId, $nodeId)) {
				continue;
			}

			$this->enqueueSigningJobForFile($signRequest, $file, $jobArguments);
			$enqueued++;
		}

		return $enqueued;
	}

	private function enqueueSigningJobForFile(SignRequestEntity $signRequest, FileEntity $file, array $jobArguments): void {
		$args = $jobArguments;
		$args = $this->addCredentialsToJobArgs($args, $signRequest, $file);
		$args = array_merge($args, [
			'fileId' => $file->getId(),
			'signRequestId' => $signRequest->getId(),
			'signRequestUuid' => $signRequest->getUuid(),
			'userId' => $file->getUserId(),
			'isExternalSigner' => !str_starts_with($args['userUniqueIdentifier'] ?? '', 'account:'),
		]);

		$this->jobList->add(SignSingleFileJob::class, $args);
	}

	private function addCredentialsToJobArgs(array $args, SignRequestEntity $signRequest, FileEntity $file): array {
		if (!($this->signWithoutPassword || !empty($this->password))) {
			return $args;
		}

		$credentialsId = 'libresign_sign_' . $signRequest->getId() . '_' . $file->getId() . '_' . $this->secureRandom->generate(8, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->credentialsManager->store(
			$this->user?->getUID() ?? '',
			$credentialsId,
			[
				'signWithoutPassword' => $this->signWithoutPassword,
				'password' => $this->password,
				'timestamp' => time(),
				'expires' => time() + 3600,
			]
		);
		$args['credentialsId'] = $credentialsId;

		return $args;
	}

	private function runWithVolatileActiveUser(?IUser $user, callable $callback): mixed {
		$currentUser = $this->userSession->getUser();

		if ($user === null || $currentUser?->getUID() === $user->getUID()) {
			return $callback();
		}

		$this->userSession->setVolatileActiveUser($user);

		try {
			return $callback();
		} finally {
			$this->userSession->setVolatileActiveUser($currentUser);
		}
	}

	/**
	 * @return DateTimeInterface|null Last signed date
	 */
	private function signSequentially(array $signRequests, bool $queued = false): ?DateTimeInterface {
		$envelopeLastSignedDate = null;
		$envelopeContext = $this->getEnvelopeContext();
		$completionTarget = $envelopeContext['envelope'] instanceof FileEntity
			? $envelopeContext['envelope']
			: $this->libreSignFile;
		$previousCompletionStatus = $completionTarget->getStatus();
		foreach ($signRequests as $index => $signRequestData) {
			$this->resetCachedState();
			if ($signRequestData['file']->hasParent()) {
				try {
					$signedDate = $this->signEnvelopeChild($signRequestData['file'], $signRequestData['signRequest']);
				} catch (\Throwable $error) {
					// Refresh progress without completing the parent request.
					// Preserve the signing error even if this refresh fails.
					if ($envelopeContext['envelope'] instanceof FileEntity) {
						try {
							$this->fileStatusService->propagateStatusToParent($envelopeContext['envelope']->getId());
						} catch (\Throwable $refreshError) {
							$this->logger->warning('Could not refresh envelope progress after signing failure', ['exception' => $refreshError]);
						}
					}
					throw $error;
				}
				if ($signedDate !== null && ($envelopeLastSignedDate === null || $signedDate > $envelopeLastSignedDate)) {
					$envelopeLastSignedDate = $signedDate;
				}
				continue;
			}

			if ($signRequestData['signRequest']->getSigned() && $signRequestData['file']->getStatus() !== FileStatus::SIGNED->value) {
				throw new RuntimeException('Unable to reconcile standalone signature publication');
			}
			$this->libreSignFile = $signRequestData['file'];
			if ($this->libreSignFile->getStatus() === FileStatus::SIGNED->value) {
				continue;
			}
			$this->signRequest = $signRequestData['signRequest'];
			$this->engine = null;
			$this->fileToSign = null;

			$previousApprovalStatus = $this->idDocApprovalGuard->beginSigning($this->libreSignFile, $queued);
			try {
				$this->setVisibleElements($this->elementsInput);
				$this->validateDocMdpAllowsSignatures();
			} catch (\Throwable $e) {
				$this->idDocApprovalGuard->releaseFailedSigning($this->libreSignFile, $previousApprovalStatus, $queued ? $this->signRequest : null);
				throw $e;
			}

			try {
				$engine = $this->getEngine();
				$signedFile = $this->runWithVolatileActiveUser(
					$this->fileToSign?->getOwner(),
					fn (): File => $engine->sign(),
				);
			} catch (LibresignException|Exception $e) {
				try {
					$this->cleanupUnsignedSignedFile();
					$this->recordSignatureAttempt($e);
				} finally {
					$this->idDocApprovalGuard->releaseFailedSigning($this->libreSignFile, $previousApprovalStatus, $queued ? $this->signRequest : null);
				}

				$isEnvelope = $this->libreSignFile->isEnvelope() || $this->libreSignFile->hasParent();
				if (!$isEnvelope) {
					throw $e;
				}
				continue;
			}

			$hash = $this->computeHash($signedFile);
			$envelopeLastSignedDate = $this->getEngine()->getLastSignedDate();

			$this->updateSignRequest($hash);
			$this->updateLibreSignFile($this->libreSignFile, $signedFile->getId(), $hash);

			$this->dispatchSignedEvent();
		}

		if ($envelopeContext['envelope'] instanceof FileEntity) {
			$this->updateEnvelopeStatus(
				$envelopeContext['envelope'],
				$envelopeContext['envelopeSignRequest'],
				$envelopeLastSignedDate,
			);
		} else {
			$this->dispatchCompletionIfTransition($completionTarget, $previousCompletionStatus);
		}
		return $envelopeLastSignedDate;
	}

	private function signEnvelopeChild(FileEntity $file, SignRequestEntity $request): ?DateTimeInterface {
		$this->resetCachedState();
		return $this->withEnvelopeChildSigningLock($file, $request, function (FileEntity $current, SignRequestEntity $signer): ?DateTimeInterface {
			$this->libreSignFile = $current;
			$this->signRequest = $signer;
			if ($signer->getSigned()) {
				$this->resumeChildPublication();
				return $signer->getSigned();
			}
			if ($signer->getStatusEnum() === SignRequestStatus::REJECTED) {
				return null;
			}
			if ($current->getStatusEnum() === FileStatus::SIGNED) {
				throw new RuntimeException('Envelope contains an unsigned document');
			}
			return $this->signSequentialDocument();
		});
	}

	/**
	 * Reload the document only after acquiring its exclusive signing lock.
	 * Fail fast on contention, so the signer can retry instead of waiting
	 * during another expensive signing operation. Refuse to write when
	 * transactional locking is disabled. Crash recovery of the lock itself
	 * follows the configured Nextcloud provider's expiration policy.
	 * A durable prepared write belongs to its signer until reconciled.
	 *
	 * @template T
	 * @param callable(FileEntity, SignRequestEntity): T $sign
	 * @return T
	 */
	private function withEnvelopeChildSigningLock(FileEntity $file, SignRequestEntity $request, callable $sign): mixed {
		$key = 'libresign:document-signing:' . $file->getId();
		try {
			$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $exception) {
			throw new SigningDeferredException(
				// TRANSLATORS Error when another signing operation holds the document lock. The signer may retry later.
				$this->l10n->t('This document is being signed. Please try again later.'),
				AppFrameworkHttp::STATUS_LOCKED,
				$exception,
			);
		}
		try {
			if (!$this->lockingProvider->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new LibresignException(
					// TRANSLATORS Error when the server does not provide the exclusive lock required to prevent conflicting signatures.
					$this->l10n->t('Document signing requires file locking to be enabled. Contact your administrator.'),
					AppFrameworkHttp::STATUS_SERVICE_UNAVAILABLE,
				);
			}
			$current = $this->fileMapper->getByIdUncached($file->getId());
			if ($current->getParentFileId() !== $file->getParentFileId()
				|| in_array($current->getStatusEnum(), [FileStatus::CANCELED, FileStatus::DELETED], true)) {
				throw new RuntimeException('Document is no longer available for signing');
			}
			$currentRequest = null;
			foreach ($this->signRequestMapper->getByFileId($current->getId()) as $signer) {
				if ($signer->getId() === $request->getId()) {
					$currentRequest = $signer;
					continue;
				}
				if ($signer->hasPendingSignaturePublication($current)) {
					throw new SigningDeferredException(
						// TRANSLATORS Error when another signer must recover their interrupted signature before this document can be signed.
						$this->l10n->t('Another signer has an interrupted signature on this document'),
						AppFrameworkHttp::STATUS_LOCKED,
					);
				}
				// A published hash proves the bytes, not the signer handoff.
				// Complete the repeatable handoff before retiring the receipt.
				// Do not dispatch another signer's best-effort events.
				if ($signer->hasPendingSignaturePublication()) {
					$node = $this->getNodeByIdUsingUid($current->getUserId(), $current->getSignedNodeId());
					$node->lock(ILockingProvider::LOCK_SHARED);
					try {
						if ($this->computeHash($node) !== $signer->getSignedHash()) {
							throw new RuntimeException('Published PDF does not match its recorded hash');
						}
						$this->finishSignRequest($current, $signer);
						$this->revokePreparedCertificate($signer);
						$signer->markSignaturePublished();
						$this->signRequestMapper->update($signer);
					} finally {
						$node->unlock(ILockingProvider::LOCK_SHARED);
					}
				}
			}
			if ($currentRequest === null) {
				throw new RuntimeException('Signing request no longer exists');
			}
			return $sign($current, $currentRequest);
		} finally {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function signSequentialDocument(): DateTimeInterface {
		$prepared = $this->libreSignFile->hasParent()
			? $this->resumePreparedSignature()
			: null;
		if ($prepared !== null) {
			return $prepared;
		}

		$this->setVisibleElements($this->elementsInput);
		$this->validateDocMdpAllowsSignatures();
		try {
			$engine = $this->getEngine();
			if ($this->libreSignFile->hasParent() && $engine instanceof Pkcs12Handler) {
				return $this->signPreparedPdf($engine);
			}
			$signedFile = $this->runWithVolatileActiveUser(
				$this->fileToSign?->getOwner(),
				fn (): File => $engine->sign(),
			);
		} catch (LibresignException|Exception $e) {
			// A prepared write may already be durable. Its node is no longer
			// temporary and must survive even when the caller receives an error.
			if (!$this->signRequest->hasPendingSignaturePublication()) {
				$this->cleanupUnsignedSignedFile();
			}
			$this->recordSignatureAttempt($e);
			throw $e;
		}

		$hash = $this->computeHash($signedFile);
		$signedDate = $engine->getLastSignedDate();
		if ($this->libreSignFile->hasParent()) {
			$this->persistChildSignature($signedFile, $hash);
		} else {
			$this->updateSignRequest($hash);
			$this->updateLibreSignFile($this->libreSignFile, $signedFile->getId(), $hash);
			$this->dispatchSignedEvent();
		}
		return $signedDate;
	}

	private function signPreparedPdf(Pkcs12Handler $engine): DateTimeInterface {
		$file = $engine->getInputFile();
		$file->lock(ILockingProvider::LOCK_SHARED);
		try {
			$inputHash = $this->computeHash($file);
			$previousHash = $this->libreSignFile->getSignedHash();
			if ($previousHash !== null && $inputHash !== $previousHash) {
				throw new RuntimeException('Published PDF does not match its recorded hash');
			}
			$content = $this->runWithVolatileActiveUser(
				$file->getOwner(),
				fn (): string => $engine->prepareSignedContent(),
			);
		} finally {
			$file->unlock(ILockingProvider::LOCK_SHARED);
		}
		$signedDate = $engine->getSigningDateFromContent($content);
		$hash = hash('sha256', $content);
		if ($hash === $inputHash) {
			throw new RuntimeException('Signing did not change the PDF');
		}
		$certificate = $engine->readCertificate();
		if ($this->signWithoutPassword
			&& (!is_string($certificate['serialNumber'] ?? null) || $certificate['serialNumber'] === '')) {
			throw new RuntimeException('Unable to resolve temporary signing certificate serial number');
		}
		$this->storeCertificateInfoInMetadata($certificate);
		$this->folderService->stagePreparedSignature($this->signRequest->getId(), $content);
		$metadata = $this->signRequest->getMetadata() ?? [];
		$metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE] = [
			'node_id' => $file->getId(),
			'input_hash' => $inputHash,
			'output_hash' => $hash,
			'write_started' => false,
			'signed_date' => $signedDate->format(DateTimeInterface::ATOM),
			'signed_without_password' => $this->signWithoutPassword,
		];
		$this->signRequest->setMetadata($metadata);
		// Persist the expected identity only after the complete output is durable.
		// An interrupted write can be reconciled without invoking the engine again.
		try {
			$this->signRequestMapper->update($this->signRequest);
		} catch (Exception $exception) {
			$this->discardUnregisteredCandidate();
			throw $exception;
		}
		$this->createdSignedFile = null;

		$this->beginPreparedWrite($file, $inputHash);
		$this->writePreparedSignature($file, $content, $hash, $inputHash);
		$this->completePreparedSignature($file, $signedDate, $hash, $this->signWithoutPassword);
		return $signedDate;
	}

	/**
	 * A failed DB response is ambiguous. Delete a newly created unsigned copy
	 * only when a fresh read proves that no write receipt was persisted.
	 */
	private function discardUnregisteredCandidate(): void {
		try {
			$persisted = $this->signRequestMapper->getByIdUncached($this->signRequest->getId());
			if (!$persisted->hasPendingSignaturePublication() && !$persisted->hasCompletedSigning()) {
				$this->discardPreparedSignature();
				$this->cleanupUnsignedSignedFile();
			}
		} catch (\Throwable $exception) {
			$this->logger->warning('Could not confirm whether the prepared PDF was registered', [
				'exception' => $exception,
				'signRequestId' => $this->signRequest->getId(),
			]);
		}
	}

	/**
	 * A retry can reuse an unchanged candidate or finish publishing the exact
	 * signed bytes that were prepared by the interrupted request. No engine is
	 * invoked for bytes that have already been signed.
	 */
	private function resumePreparedSignature(): ?DateTimeInterface {
		$metadata = $this->signRequest->getMetadata() ?? [];
		if (!array_key_exists(SignRequestEntity::PREPARED_SIGNATURE_WRITE, $metadata)) {
			return null;
		}
		$receipt = $metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE];
		if (!is_array($receipt) || !is_int($receipt['node_id'] ?? null) || $receipt['node_id'] <= 0
			|| !is_string($receipt['input_hash'] ?? null) || !is_string($receipt['output_hash'] ?? null)
			|| $receipt['input_hash'] === $receipt['output_hash']
			|| !is_bool($receipt['write_started'] ?? null)
			|| !is_string($receipt['signed_date'] ?? null) || !is_bool($receipt['signed_without_password'] ?? null)) {
			throw new RuntimeException('Invalid prepared signature receipt');
		}
		$file = $this->libreSignFile;
		$nodeId = $receipt['node_id'];
		if ($file->getSignedNodeId() !== null && $file->getSignedNodeId() !== $nodeId) {
			throw new RuntimeException('Prepared signature refers to a different PDF');
		}
		$currentHash = $file->getSignedHash();
		$outputHash = $receipt['output_hash'];
		if ($currentHash !== null && $currentHash !== $receipt['input_hash'] && $currentHash !== $outputHash) {
			throw new RuntimeException('Unable to reconcile prepared signature write');
		}
		$date = new DateTime($receipt['signed_date']);
		$node = $this->getNodeByIdUsingUid($file->getUserId(), $nodeId);
		$actualHash = $this->computeHash($node);
		if ($actualHash !== $outputHash) {
			if (!$receipt['write_started']) {
				$this->beginPreparedWrite($node, $receipt['input_hash']);
			}
			// Unknown bytes could be a torn write or a subsequent owner edit.
			// Never overwrite them. Retain the staged output for recovery.
			if ($actualHash !== $receipt['input_hash']) {
				throw new RuntimeException('PDF changed during an interrupted signature; manual recovery is required');
			}
			$content = $this->folderService->readPreparedSignature($this->signRequest->getId());
			$this->writePreparedSignature($node, $content, $outputHash, $receipt['input_hash']);
		}
		$this->completePreparedSignature($node, $date, $outputHash, $receipt['signed_without_password']);
		return $date;
	}

	private function beginPreparedWrite(File $file, string $inputHash): void {
		$metadata = $this->signRequest->getMetadata() ?? [];
		if ($this->computeHash($file) !== $inputHash) {
			if (($metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE]['write_started'] ?? null) === false) {
				unset($metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE]);
				$this->signRequest->setMetadata($metadata);
				$this->signRequestMapper->update($this->signRequest);
				$this->discardPreparedSignature();
			}
			throw new RuntimeException('PDF changed while preparing the signature');
		}
		$metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE]['write_started'] = true;
		$this->signRequest->setMetadata($metadata);
		$this->signRequestMapper->update($this->signRequest);
	}

	private function writePreparedSignature(File $file, string $content, string $hash, string $inputHash): void {
		if (hash('sha256', $content) !== $hash) {
			throw new RuntimeException('Staged PDF does not match its prepared hash');
		}
		if ($this->computeHash($file) !== $inputHash) {
			throw new RuntimeException('PDF changed during an interrupted signature; manual recovery is required');
		}
		try {
			$this->runWithVolatileActiveUser(
				$file->getOwner(),
				fn () => $this->folderService->replacePreparedSignature($file, $content, $inputHash),
			);
		} catch (Exception $exception) {
			// The persisted receipt and staged bytes allow a retry only if
			// the node is still the original or the exact prepared revision.
			if (in_array($this->computeHash($file), [$inputHash, $hash], true)) {
				throw new SigningDeferredException(
					$exception->getMessage(),
					AppFrameworkHttp::STATUS_SERVICE_UNAVAILABLE,
					$exception,
				);
			}
			throw $exception;
		}
		if ($this->computeHash($file) !== $hash) {
			throw new RuntimeException('Signed PDF does not match its prepared hash');
		}
	}

	private function discardPreparedSignature(): void {
		try {
			$this->folderService->deletePreparedSignature($this->signRequest->getId());
		} catch (\Throwable $e) {
			$this->logger->warning('Could not remove private prepared signature', [
				'exception' => $e,
				'signRequestId' => $this->signRequest->getId(),
			]);
		}
	}

	private function completePreparedSignature(File $file, DateTime $date, string $hash, bool $withoutPassword): void {
		$file->lock(ILockingProvider::LOCK_SHARED);
		try {
			if ($this->computeHash($file) !== $hash) {
				throw new RuntimeException('Signed PDF does not match its prepared hash');
			}
			$metadata = $this->signRequest->getMetadata() ?? [];
			unset($metadata[SignRequestEntity::PREPARED_SIGNATURE_WRITE]);
			$metadata[self::PENDING_SIGNATURE_PUBLICATION] = [
				'node_id' => $file->getId(),
				'previous_hash' => $this->libreSignFile->getSignedHash(),
				'signed_without_password' => $withoutPassword,
			];
			$this->signRequest->setMetadata($metadata);
			$this->signRequest->setSigned($date);
			$this->signRequest->setSignedHash($hash);
			$this->signRequest->setStatusEnum(SignRequestStatus::SIGNED);
			try {
				$this->signRequestMapper->update($this->signRequest);
			} catch (Exception $exception) {
				// A durable prepared receipt preceded this write. If the
				// acknowledgement was lost, the signed publication receipt
				// is also recoverable. Neither case requires a new signature.
				throw new SigningDeferredException(
					$exception->getMessage(),
					AppFrameworkHttp::STATUS_SERVICE_UNAVAILABLE,
					$exception,
				);
			}
			// The durable publication receipt now identifies the complete signed node.
			$this->discardPreparedSignature();
			$this->publishSequentialChild($this->libreSignFile, $file->getId(), $hash);
		} finally {
			$file->unlock(ILockingProvider::LOCK_SHARED);
		}
		$this->finishChildPublication($file);
	}

	/**
	 * @return array Array of sign request data with 'file' => FileEntity, 'signRequest' => SignRequestEntity
	 */
	private function getSignRequestsToSign(): array {
		if (!$this->libreSignFile->isEnvelope()
			&& !$this->libreSignFile->hasParent()
		) {
			return [[
				'file' => $this->libreSignFile,
				'signRequest' => $this->signRequest,
			]];
		}

		return $this->buildEnvelopeSignRequests();
	}

	/**
	 * @return array Array of sign request data with 'file' => FileEntity, 'signRequest' => SignRequestEntity
	 */
	private function buildEnvelopeSignRequests(): array {
		$envelopeId = $this->libreSignFile->isEnvelope()
			? $this->libreSignFile->getId()
			: $this->libreSignFile->getParentFileId();

		$childFiles = $this->fileMapper->getChildrenFiles($envelopeId);
		if (empty($childFiles)) {
			throw new LibresignException('No files found in envelope');
		}

		$childSignRequests = $this->signRequestMapper->getByEnvelopeChildrenAndIdentifyMethod(
			$envelopeId,
			$this->signRequest->getId()
		);

		if (empty($childSignRequests)) {
			throw new LibresignException('No sign requests found for envelope files');
		}

		$signRequestsData = [];
		foreach ($childSignRequests as $childSignRequest) {
			$childFile = $this->array_find(
				$childFiles,
				fn (FileEntity $file) => $file->getId() === $childSignRequest->getFileId()
			);

			if ($childFile) {
				$signRequestsData[$childSignRequest->getId()] = [
					'file' => $childFile,
					'signRequest' => $childSignRequest,
				];
			}
		}

		return array_values($signRequestsData);
	}

	/**
	 * @return array Array with 'envelope' => FileEntity or null, 'envelopeSignRequest' => SignRequestEntity or null
	 */
	private function getEnvelopeContext(): array {
		$result = [
			'envelope' => null,
			'envelopeSignRequest' => null,
		];

		if (!$this->libreSignFile->isEnvelope() && !$this->libreSignFile->hasParent()) {
			return $result;
		}

		if ($this->libreSignFile->isEnvelope()) {
			$result['envelope'] = $this->libreSignFile;
			if ($this->signRequest->getFileId() === $this->libreSignFile->getId()) {
				$result['envelopeSignRequest'] = $this->signRequest;
				return $result;
			}
		}

		try {
			$result['envelope'] ??= $this->fileMapper->getById($this->libreSignFile->getParentFileId());
			$identifyMethod = $this->identifyMethodService->getIdentifiedMethod($this->signRequest->getId());
			$result['envelopeSignRequest'] = $this->signRequestMapper->getByIdentifyMethodAndFileId(
				$identifyMethod,
				$result['envelope']->getId()
			);
		} catch (DoesNotExistException) {
		}

		return $result;
	}

	private function updateEnvelopeStatus(
		FileEntity $envelope,
		?SignRequestEntity $envelopeSignRequest = null,
		?DateTimeInterface $signedDate = null,
		bool $partialBatch = false,
	): void {
		// Work on snapshots so a rolled-back write cannot mark the caller's
		// entities as signed. The signed PDFs already exist and remain retryable.
		$activated = [];
		try {
			[$pendingEnvelope, $pendingRequest, $previousStatus] = $this->atomic(function () use ($envelope, $envelopeSignRequest, $signedDate, $partialBatch, &$activated): array {
				// Match signer-removal lock order: requests, then the root file.
				$rootRequests = $this->signRequestMapper->getByFileIdForUpdate($envelope->getId());
				$pendingEnvelope = $this->fileMapper->getByIdForUpdate($envelope->getId());
				$previousStatus = $pendingEnvelope->getStatus();
				if ($pendingEnvelope->getStatusEnum() === FileStatus::CANCELED) {
					throw new RuntimeException('Envelope was canceled before finalization');
				}
				$pendingRequest = null;
				if ($envelopeSignRequest !== null) {
					$pendingRequest = $this->array_find(
						$rootRequests,
						fn (SignRequestEntity $request): bool => $request->getId() === $envelopeSignRequest->getId(),
					);
					if ($pendingRequest === null || $pendingRequest->getStatusEnum() === SignRequestStatus::REJECTED) {
						throw new RuntimeException('Envelope signing request no longer exists or was rejected');
					}
				}
				$childFiles = $this->fileMapper->getChildrenFiles($pendingEnvelope->getId());
				$signRequestsMap = $this->buildSignRequestsMap($childFiles);
				if ($partialBatch && $pendingRequest !== null) {
					$relatedRequests = $this->signRequestMapper->getByEnvelopeChildrenAndIdentifyMethod($pendingEnvelope->getId(), $pendingRequest->getId());
					$completed = $relatedRequests !== [];
					foreach ($relatedRequests as $candidate) {
						// Resolve membership separately, but use the same child
						// observations as the envelope status calculation.
						$related = $this->array_find(
							$signRequestsMap[$candidate->getFileId()] ?? [],
							fn (SignRequestEntity $request): bool => $request->getId() === $candidate->getId(),
						);
						if ($related === null) {
							$completed = false;
							break;
						}
						if ($related->getStatusEnum() === SignRequestStatus::REJECTED || $related->isObserver()) {
							continue;
						}
						$relatedFile = $this->array_find($childFiles, fn (FileEntity $child): bool => $child->getId() === $related->getFileId());
						if ($related->getSigned() === null || $relatedFile === null || $related->hasPendingSignaturePublication()) {
							$completed = false;
							break;
						}
						if ($signedDate === null || $related->getSigned() > $signedDate) {
							$signedDate = $related->getSigned();
						}
					}
					if (!$completed) {
						$pendingRequest = null;
					}
				}
				$activated = $this->handleSignedEnvelopeSignRequest($pendingEnvelope, $pendingRequest, $signedDate);
				$pendingEnvelope->setStatus($this->envelopeStatusDeterminer->determineStatus($childFiles, $signRequestsMap, $rootRequests));
				$this->updateEnvelopeMetadata($pendingEnvelope);
				$this->fileMapper->updateWithoutCache($pendingEnvelope);
				$this->sequentialSigningService->registerActivatedSignerNotifications($pendingEnvelope, $activated);
				return [$pendingEnvelope, $pendingRequest, $previousStatus];
			}, $this->db);
		} finally {
			$this->sequentialSigningService->invalidateActivatedSigners($activated);
		}

		$envelope->setStatus($pendingEnvelope->getStatus());
		$envelope->setMetadata($pendingEnvelope->getMetadata() ?? []);
		$this->fileMapper->invalidateCachedEntity($envelope);
		if ($envelopeSignRequest !== null && $pendingRequest !== null) {
			$envelopeSignRequest->setSigned($pendingRequest->getSigned());
			$envelopeSignRequest->setStatusEnum($pendingRequest->getStatusEnum());
			$this->signRequestMapper->invalidateCachedEntity($envelopeSignRequest);
		}
		$this->fileStatusService->invalidateCachedStatus($envelope);
		if ($previousStatus !== FileStatus::SIGNED->value && $pendingEnvelope->getStatus() === FileStatus::SIGNED->value) {
			$this->dispatchCompletionIfTransition($pendingEnvelope, $previousStatus);
		}
		$this->sequentialSigningService->flushActivatedSignerNotifications();
	}

	private function buildSignRequestsMap(array $childFiles): array {
		$signRequestsMap = [];
		foreach ($childFiles as $childFile) {
			$signRequestsMap[$childFile->getId()] = $this->signRequestMapper->getByFileId($childFile->getId());
		}
		return $signRequestsMap;
	}

	/** @return list<SignRequestEntity> */
	private function handleSignedEnvelopeSignRequest(
		FileEntity $envelope,
		?SignRequestEntity $envelopeSignRequest,
		?DateTimeInterface $signedDate,
	): array {
		if ($envelopeSignRequest === null) {
			return [];
		}

		$envelopeSignRequest->setSigned($envelopeSignRequest->getSigned() ?? $signedDate ?? new DateTime());
		$envelopeSignRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$this->signRequestMapper->updateWithoutCache($envelopeSignRequest);
		return $this->sequentialSigningService
			->setFile($envelope)
			->activateNextOrder(
				$envelopeSignRequest->getFileId(),
				$envelopeSignRequest->getSigningOrder()
			);
	}

	private function updateEnvelopeMetadata(FileEntity $envelope): void {
		$meta = $envelope->getMetadata() ?? [];
		$meta['status_changed_at'] = (new DateTime())->format(DateTimeInterface::ATOM);
		$envelope->setMetadata($meta);
	}

	/**
	 * @throws LibresignException If the document has DocMDP level 1 (no changes allowed)
	 */
	protected function validateDocMdpAllowsSignatures(): void {
		$resource = $this->getLibreSignFileAsResource();

		try {
			if (!$this->docMdpHandler->allowsAdditionalSignatures($resource)) {
				throw new LibresignException(
					// TRANSLATORS Error shown when trying to add more signers to a document certified with DocMDP level that forbids further changes.
					$this->l10n->t('This document has been certified with no changes allowed. You cannot add more signers to this document.'),
					AppFrameworkHttp::STATUS_UNPROCESSABLE_ENTITY
				);
			}
		} finally {
			fclose($resource);
		}
	}

	/**
	 * @return resource
	 * @throws LibresignException
	 */
	protected function getLibreSignFileAsResource() {
		$files = $this->getNextcloudFiles($this->libreSignFile);
		if (empty($files)) {
			throw new LibresignException('File not found');
		}
		$fileToSign = current($files);
		$content = $fileToSign->getContent();
		$resource = fopen('php://memory', 'r+');
		if ($resource === false) {
			throw new LibresignException('Failed to create temporary resource for PDF validation');
		}
		fwrite($resource, $content);
		rewind($resource);
		return $resource;
	}

	protected function computeHash(File $file): string {
		return hash('sha256', $file->getContent());
	}

	/**
	 * Persist a recovery receipt with the signer before publishing the file.
	 * The engine has already written the bytes; rolling back only the DB
	 * would permit a retry to sign those bytes again.
	 */
	private function persistChildSignature(File $signedFile, string $hash): void {
		$nodeId = $signedFile->getId();
		$metadata = $this->signRequest->getMetadata() ?? [];
		$metadata[self::PENDING_SIGNATURE_PUBLICATION] = [
			'node_id' => $nodeId,
			'previous_hash' => $this->libreSignFile->getSignedHash(),
			'signed_without_password' => $this->signWithoutPassword,
		];
		$this->signRequest->setMetadata($metadata);
		$this->updateSignRequest($hash, deferCompletion: true);

		$this->publishSequentialChild($this->libreSignFile, $nodeId, $hash);
		$this->finishChildPublication($signedFile);
	}

	private function resumeChildPublication(): void {
		if (!$this->libreSignFile->hasParent()) {
			return;
		}
		$metadata = $this->signRequest->getMetadata() ?? [];
		if (!array_key_exists(self::PENDING_SIGNATURE_PUBLICATION, $metadata)) {
			$this->reconcileLegacyChildPublication();
			return;
		}
		$receipt = $metadata[self::PENDING_SIGNATURE_PUBLICATION];

		if (!is_array($receipt)) {
			throw new RuntimeException('Invalid pending signature publication receipt');
		}
		$nodeId = $receipt['node_id'] ?? null;
		$previousHash = $receipt['previous_hash'] ?? null;
		$hash = $this->signRequest->getSignedHash();
		if (!is_int($nodeId) || $nodeId <= 0 || !$hash
			|| ($previousHash !== null && !is_string($previousHash))
			|| !is_bool($receipt['signed_without_password'] ?? null)
			|| !is_bool($receipt['signed_event_dispatched'] ?? false)
			|| !is_bool($receipt['webhook_dispatched'] ?? false)) {
			throw new RuntimeException('Invalid pending signature publication receipt');
		}

		$file = $this->libreSignFile;
		$node = $this->getNodeByIdUsingUid($file->getUserId(), $nodeId);
		$actualHash = $this->computeHash($node);
		$currentNodeId = $file->getSignedNodeId();

		if ($actualHash === $hash && ($currentNodeId === null || $currentNodeId === $nodeId)
			&& in_array($file->getSignedHash(), [$previousHash, $hash], true)) {
			$this->publishSequentialChild($file, $nodeId, $hash);
		} elseif ($currentNodeId !== $nodeId || $actualHash !== $file->getSignedHash()
			|| $actualHash === $previousHash || !$this->isLaterPublishedSignature($actualHash)) {
			// Never replace a newer published revision or adopt unverified bytes.
			throw new RuntimeException('Unable to reconcile pending signature publication');
		}

		$this->discardPreparedSignature();
		$this->finishChildPublication($node);
	}

	/**
	 * Older interrupted writes have no publication receipt. Never guess a
	 * missing signed node or sign the child again. Verify the existing node
	 * against durable signer evidence before repairing its metadata or handoff.
	 */
	private function reconcileLegacyChildPublication(): void {
		$file = $this->libreSignFile;
		$nodeId = $file->getSignedNodeId();
		$hash = $this->signRequest->getSignedHash();
		if (!$nodeId || !$hash || !$file->getUserId()) {
			throw new RuntimeException('Unable to reconcile legacy signature publication');
		}

		$node = $this->getNodeByIdUsingUid($file->getUserId(), $nodeId);
		$actualHash = $this->computeHash($node);
		$currentHash = $file->getSignedHash();
		if (($actualHash === $hash && $currentHash !== null && $currentHash !== $hash
				&& $this->isLaterPublishedSignature($currentHash))
			|| ($actualHash !== $hash
				&& ($actualHash !== $currentHash || !$this->isLaterPublishedSignature($actualHash)))) {
			throw new RuntimeException('Unable to reconcile legacy signature publication');
		}

		if ($file->getSignedHash() !== $actualHash) {
			$this->publishSequentialChild($file, $nodeId, $actualHash);
		} elseif ($this->setNewStatusIfNecessary($file)) {
			$this->fileStatusService->update($file, propagateToParent: false);
		}
		// Ordered activation and cancellation of obsolete invitations are
		// repeatable. Do not replay historical events without a receipt.
		$this->finishSignRequest();
	}

	private function isLaterPublishedSignature(string $hash): bool {
		foreach ($this->getSigners() as $signer) {
			if ($signer->getId() !== $this->signRequest->getId()
				&& $signer->getSigned() !== null
				&& $signer->getSigned() >= $this->signRequest->getSigned()
				&& $signer->getSignedHash() === $hash) {
				return true;
			}
		}
		return false;
	}

	private function finishChildPublication(File $signedFile): void {
		$this->finishSignRequest();
		$metadata = $this->signRequest->getMetadata() ?? [];
		$receipt = $metadata[self::PENDING_SIGNATURE_PUBLICATION];
		// Publication recovery protects the signed bytes, not event delivery.
		// Consume the receipt before best-effort lifecycle dispatch: replaying
		// arbitrary listeners after an ambiguous failure is not safe.
		$this->revokePreparedCertificate($this->signRequest);
		$this->signRequest->markSignaturePublished();
		$this->signRequestMapper->update($this->signRequest);
		// The retry may use different credentials. Use the original signing
		// method and certificate, not a newly configured signing engine.
		$signedWithoutPassword = $receipt['signed_without_password'];
		$serialNumber = $metadata['certificate_info']['serialNumber'] ?? null;

		try {
			if (!($receipt['signed_event_dispatched'] ?? false)) {
				$this->dispatchLegacySignedEvent(
					$signedFile,
					$signedWithoutPassword,
					$signedWithoutPassword && is_string($serialNumber) ? $serialNumber : null,
				);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Signature listener failed after document publication', [
				'signRequestId' => $this->signRequest->getId(),
				'exception' => $e,
			]);
		}
		try {
			if (!($receipt['webhook_dispatched'] ?? false)) {
				$this->webhooks->signerSigned($this->libreSignFile, $this->signRequest);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Signature webhook failed after document publication', [
				'signRequestId' => $this->signRequest->getId(),
				'exception' => $e,
			]);
		}
	}

	/** Required certificate lifecycle action, independent of event delivery. */
	private function revokePreparedCertificate(SignRequestEntity $request): void {
		$metadata = $request->getMetadata() ?? [];
		$receipt = $metadata[self::PENDING_SIGNATURE_PUBLICATION] ?? [];
		if (!($receipt['signed_without_password'] ?? false)) {
			return;
		}
		$serialNumber = $metadata['certificate_info']['serialNumber'] ?? null;
		if (!is_string($serialNumber) || $serialNumber === '') {
			throw new RuntimeException('Unable to resolve temporary signing certificate serial number');
		}
		if (!$this->crlService->revokeClickToSignCertificate($serialNumber)) {
			throw new SigningDeferredException('Unable to revoke temporary signing certificate', AppFrameworkHttp::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	protected function updateSignRequest(string $hash, bool $deferCompletion = false): void {
		$lastSignedDate = $this->getEngine()->getLastSignedDate();
		$this->signRequest->setSigned($lastSignedDate);
		$this->signRequest->setSignedHash($hash);
		$this->signRequest->setStatusEnum(\OCA\Libresign\Enum\SignRequestStatus::SIGNED);

		$certificateInfo = $this->getPkcs12Engine()->readCertificate();
		$this->storeCertificateInfoInMetadata($certificateInfo);

		$this->signRequestMapper->update($this->signRequest);
		if (!$deferCompletion) {
			$this->finishSignRequest();
		}
	}

	private function finishSignRequest(?FileEntity $file = null, ?SignRequestEntity $request = null): void {
		$file ??= $this->libreSignFile;
		$request ??= $this->signRequest;
		// A queued invitation is no longer actionable once signing completed.
		// Transient signing fixtures have no persisted request ID to invalidate.
		if ($request->getId() !== null) {
			$this->notificationDeliveries->cancelPendingInvitations($request->getId());
		}

		$this->sequentialSigningService
			->setFile($file)
			->releaseNextOrder(
				$request->getFileId(),
				$request->getSigningOrder()
			);
	}

	private function storeCertificateInfoInMetadata(array $certificateInfo): void {
		$metadata = $this->signRequest->getMetadata() ?? [];

		$certificateData = [];

		if (isset($certificateInfo['serialNumber'])) {
			$certificateData['serialNumber'] = $certificateInfo['serialNumber'];
		}
		if (isset($certificateInfo['serialNumberHex'])) {
			$certificateData['serialNumberHex'] = $certificateInfo['serialNumberHex'];
		}
		if (isset($certificateInfo['hash'])) {
			$certificateData['hash'] = $certificateInfo['hash'];
		}
		if (isset($certificateInfo['subject'])) {
			$certificateData['subject'] = $certificateInfo['subject'];
		}

		if (!empty($certificateData)) {
			$metadata['certificate_info'] = $certificateData;
			$this->signRequest->setMetadata($metadata);
		}
	}

	protected function updateLibreSignFile(FileEntity $libreSignFile, int $nodeId, string $hash): void {
		$this->setSignedFileIdentity($libreSignFile, $nodeId, $hash);
		$this->setNewStatusIfNecessary($libreSignFile);
		$this->idDocApprovalGuard->clearCompletedReservation($libreSignFile);
		$this->fileStatusService->update($libreSignFile);
	}

	private function setSignedFileIdentity(FileEntity $file, int $nodeId, string $hash): void {
		$file->setSignedNodeId($nodeId);
		$file->setSignedHash($hash);
	}

	private function publishSequentialChild(FileEntity $file, int $nodeId, string $hash): void {
		$this->setSignedFileIdentity($file, $nodeId, $hash);
		$this->setNewStatusIfNecessary($file);
		// Both queued and synchronous child signatures defer parent status publication.
		$this->fileStatusService->update($file, propagateToParent: false);
	}

	private function getCompletionTarget(FileEntity $file): FileEntity {
		if (!$file->hasParent()) {
			return $file;
		}
		return $this->fileMapper->getById($file->getParentFileId());
	}

	private function dispatchCompletionIfTransition(FileEntity $request, int $previousStatus): void {
		$this->webhooks->requestCompleted($request, $previousStatus);
	}

	protected function dispatchSignedEvent(): void {
		$certificateSerialNumber = null;
		if ($this->signWithoutPassword) {
			try {
				$certificateInfo = $this->getPkcs12Engine()->readCertificate();
				if (isset($certificateInfo['serialNumber']) && is_string($certificateInfo['serialNumber'])) {
					$certificateSerialNumber = $certificateInfo['serialNumber'];
				} else {
					$this->logger->warning('Unable to extract certificate serial number for event payload');
				}
			} catch (\Throwable $e) {
				$this->logger->error('Failed to get certificate info for event', [
					'exception' => $e,
					'signRequestId' => $this->signRequest->getId()
				]);
			}
		}

		try {
			$this->dispatchLegacySignedEvent($this->getEngine()->getInputFile(), $this->signWithoutPassword, $certificateSerialNumber);
		} finally {
			$this->webhooks->signerSigned($this->libreSignFile, $this->signRequest);
		}
	}

	private function dispatchLegacySignedEvent(File $signedFile, bool $signedWithoutPassword, ?string $certificateSerialNumber): void {
		$event = $this->signedEventFactory->make(
			$this->signRequest,
			$this->libreSignFile,
			$signedFile,
			$signedWithoutPassword,
			$certificateSerialNumber,
		);
		$this->eventDispatcher->dispatchTyped($event);
	}

	protected function identifyEngine(File $file): ISignEngineHandler {
		return $this->signEngineFactory->resolve($file->getExtension());
	}

	protected function getSignatureParams(): array {
		$certificateData = $this->readCertificate();
		$signatureParams = $this->buildBaseSignatureParams($certificateData);
		$signatureParams = $this->addEmailToSignatureParams($signatureParams, $certificateData);
		$signatureParams = $this->addMetadataToSignatureParams($signatureParams);
		return $signatureParams;
	}

	private function buildBaseSignatureParams(array $certificateData): array {
		$issuerCommonName = $this->normalizeCertificateFieldToString($certificateData['issuer']['CN'] ?? '');
		$signerCommonName = $this->normalizeCertificateFieldToString($certificateData['subject']['CN'] ?? '');
		$documentUuid = $this->libreSignFile?->getUuid() ?? '';
		$validationUrl = $documentUuid ? $this->buildValidationUrl($documentUuid) : '';

		return [
			'DocumentUUID' => $documentUuid,
			'IssuerCommonName' => $issuerCommonName,
			'SignerCommonName' => $signerCommonName,
			'LocalSignerTimezone' => $this->dateTimeZone->getTimeZone()->getName(),
			'ValidationURL' => $validationUrl,
			'LocalSignerSignatureDateTime' => (new DateTime('now', new \DateTimeZone('UTC')))
				->format(DateTimeInterface::ATOM)
		];
	}

	private function buildValidationUrl(string $uuid): string {
		$footerPolicy = FooterPolicyValue::normalize($this->getFooterPolicyValue());
		$validationSite = trim($footerPolicy['validationSite']);
		if ($validationSite !== '') {
			return rtrim($validationSite, '/') . '/' . $uuid;
		}

		return $this->urlGenerator->linkToRouteAbsolute('libresign.page.validationFileWithShortUrl', [
			'uuid' => $uuid,
		]);
	}

	private function normalizeCertificateFieldToString(mixed $value): string {
		if (is_array($value)) {
			$flattened = [];
			array_walk_recursive($value, static function (mixed $item) use (&$flattened): void {
				if ($item !== null) {
					$flattened[] = (string)$item;
				}
			});
			$displayValues = array_values(array_filter(
				$flattened,
				static fn (string $item) => !preg_match('/^account:\s*/i', $item),
			));
			return implode(', ', $displayValues);
		}

		return $value === null ? '' : (string)$value;
	}

	private function addEmailToSignatureParams(array $signatureParams, array $certificateData): array {
		$email = $this->subjectAlternativeNameService->extractEmailFromCertificate($certificateData);
		if ($email) {
			$signatureParams['SignerEmail'] = $email;
		}

		if (empty($signatureParams['SignerEmail']) && $this->user instanceof IUser) {
			$signatureParams['SignerEmail'] = $this->user->getEMailAddress();
		}

		if (empty($signatureParams['SignerEmail']) && $this->signRequest instanceof SignRequestEntity) {
			$identifyMethod = $this->identifyMethodService->getIdentifiedMethod($this->signRequest->getId());
			if ($identifyMethod->getName() === IdentifyMethodService::IDENTIFY_EMAIL) {
				$signatureParams['SignerEmail'] = $identifyMethod->getEntity()->getIdentifierValue();
			}
		}
		return $signatureParams;
	}

	private function addMetadataToSignatureParams(array $signatureParams): array {
		$signRequestMetadata = $this->signRequest->getMetadata();
		if (isset($signRequestMetadata['remote-address'])) {
			$signatureParams['SignerIP'] = $signRequestMetadata['remote-address'];
		}
		if (isset($signRequestMetadata['user-agent'])) {
			$signatureParams['SignerUserAgent'] = $signRequestMetadata['user-agent'];
		}
		if ($this->libreSignFile?->getMetadata()) {
			$metadata = $this->libreSignFile->getMetadata();
			if (isset($metadata['d']) && !empty($metadata['d'])) {
				$signatureParams['PageDimensions'] = $metadata['d'];
			}
		}
		return $signatureParams;
	}

	public function storeUserMetadata(array $metadata = []): self {
		$patch = [];

		if ($this->isCollectMetadataEnabled()) {
			if (isset($metadata['user-agent'])) {
				$patch['user-agent'] = $metadata['user-agent'];
			}
			if (isset($metadata['remote-address'])) {
				$patch['remote-address'] = $metadata['remote-address'];
			}
		}

		if (isset($metadata['geolocation']) && is_array($metadata['geolocation'])) {
			$existingMetadata = $this->signRequest->getMetadata() ?? [];
			$existingGeolocation = is_array($existingMetadata['geolocation'] ?? null)
				? $existingMetadata['geolocation']
				: [];
			$patch['geolocation'] = array_merge($existingGeolocation, $metadata['geolocation']);
		}

		if ($patch === []) {
			return $this;
		}

		$this->signRequest->setMetadata(array_merge(
			$this->signRequest->getMetadata() ?? [],
			$patch,
		));
		$this->signRequestMapper->update($this->signRequest);
		return $this;
	}

	private function isCollectMetadataEnabled(): bool {
		return (bool)$this->policyService->resolve(CollectMetadataPolicy::KEY)->getEffectiveValue();
	}

	/**
	 * @return SignRequestEntity[]
	 */
	protected function getSigners(): array {
		return $this->signRequestMapper->getByFileId($this->signRequest->getFileId());
	}

	protected function setNewStatusIfNecessary(FileEntity $libreSignFile): bool {
		$newStatus = $this->evaluateStatusFromSigners($libreSignFile);

		if ($newStatus === null || $newStatus === $libreSignFile->getStatus()) {
			return false;
		}

		$libreSignFile->setStatus($newStatus);

		return true;
	}

	private function evaluateStatusFromSigners(FileEntity $libreSignFile): ?int {
		return $this->signingWorkflowStatusResolver->resolve($libreSignFile, $this->getSigners())?->value;
	}

	private function getOrGeneratePfxContent(SignEngineHandler $engine): string {
		$result = $this->pfxProvider->getOrGeneratePfx(
			$engine,
			$this->signWithoutPassword,
			$this->signatureMethodName,
			$this->userUniqueIdentifier,
			$this->friendlyName,
			$this->password,
		);
		if ($result['password'] !== null) {
			$this->setPassword($result['password']);
		}
		return $result['pfx'];
	}

	/**
	 * Return the engine that holds the PKCS#12/PFX credential material.
	 *
	 * The current signing workflow receives the PKCS#12/PFX credential inside
	 * LibreSign, so the engine must implement the PKCS#12 credential contract.
	 * The common sign engine contract does not require it.
	 *
	 * @throws LibresignException When the resolved engine has no PKCS#12 credential contract
	 */
	protected function getPkcs12Engine(): IPkcs12SignEngineHandler {
		$engine = $this->getEngine();
		if (!$engine instanceof IPkcs12SignEngineHandler) {
			throw new LibresignException('The sign engine does not support PKCS#12 credentials.');
		}
		return $engine;
	}

	protected function readCertificate(): array {
		return $this->getPkcs12Engine()
			->readCertificate();
	}

	/**
	 * Get file to sign
	 *
	 * @throws LibresignException
	 */
	protected function getFileToSign(): File {
		if ($this->fileToSign instanceof File) {
			return $this->fileToSign;
		}

		$userId = $this->libreSignFile->getUserId()
			?? $this->user?->getUID()
			?? null;
		$nodeId = $this->libreSignFile->getNodeId();

		if ($userId === null) {
			// TRANSLATORS Error shown when the data required to apply a digital signature is missing or invalid.
			throw new LibresignException($this->l10n->t('Invalid data to sign file'), 1);
		}

		try {
			$originalFile = $this->getNodeByIdUsingUid($userId, $nodeId);
		} catch (\Throwable $e) {
			$this->logger->error('[file-access] FAILED to find file - userId={userId} nodeId={nodeId} error={error}', [
				'userId' => $userId,
				'nodeId' => $nodeId,
				'error' => $e->getMessage(),
			]);
			throw $e;
		}

		if ($originalFile->getOwner()->getUID() !== $userId) {
			$originalFile = $this->getNodeByIdUsingUid($originalFile->getOwner()->getUID(), $nodeId);
		}
		if ($this->isPdf($originalFile)) {
			$this->fileToSign = $this->getPdfToSign($originalFile);
		} else {
			$this->fileToSign = $originalFile;
		}
		return $this->fileToSign;
	}

	private function isPdf(File $file): bool {
		return strcasecmp($file->getExtension(), 'pdf') === 0;
	}

	protected function getEngine(): ISignEngineHandler {
		if (!$this->engine) {
			$originalFile = $this->getFileToSign();
			$this->engine = $this->identifyEngine($originalFile);

			$this->configureEngine();
		}
		return $this->engine;
	}

	private function configureEngine(): void {
		$engine = $this->getPkcs12Engine();
		$engine->setInputFile($this->getFileToSign());
		$engine->setCertificate($this->getOrGeneratePfxContent($this->engine));
		$engine->setPassword($this->password);

		if ($this->engine::class === Pkcs12Handler::class) {
			$this->restoreMissingVisibleElementImages();
			$this->engine
				->setVisibleElements($this->getVisibleElements())
				->setSignatureParams($this->getSignatureParams())
				->setDocMdpLevel($this->getDocMdpLevel());
		}
	}

	public function getLibresignFile(?int $fileId, ?string $signRequestUuid = null): FileEntity {
		try {
			if ($fileId) {
				return $this->fileMapper->getById($fileId);
			}

			if ($signRequestUuid) {
				$signRequest = $this->signRequestMapper->getByUuid($signRequestUuid);
				return $this->fileMapper->getById($signRequest->getFileId());
			}

			throw new \Exception('Invalid arguments');
		} catch (DoesNotExistException) {
			// TRANSLATORS Error shown when the document to sign cannot be found.
			throw new LibresignException($this->l10n->t('File not found'), 1);
		}
	}

	public function renew(SignRequestEntity $signRequest, string $method): void {
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		if (empty($identifyMethods[$method])) {
			// TRANSLATORS Error shown when the chosen method to identify the signer (account, email, SMS, etc.) is invalid.
			throw new LibresignException($this->l10n->t('Invalid identification method'));
		}

		$signRequest->setUuid(UUIDUtil::getUUID());
		$this->signRequestMapper->update($signRequest);

		array_map(function (IIdentifyMethod $identifyMethod): void {
			$entity = $identifyMethod->getEntity();
			$entity->setAttempts($entity->getAttempts() + 1);
			$entity->setLastAttemptDate($this->timeFactory->getDateTime());
			$identifyMethod->save();
		}, $identifyMethods[$method]);
	}

	public function requestCode(
		SignRequestEntity $signRequest,
		string $identifyMethodName,
		string $signMethodName,
	): void {
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		if (empty($identifyMethods[$identifyMethodName])) {
			// TRANSLATORS Error shown when the chosen method to identify the signer (account, email, SMS, etc.) is invalid.
			throw new LibresignException($this->l10n->t('Invalid identification method'));
		}
		foreach ($identifyMethods[$identifyMethodName] as $identifyMethod) {
			try {
				$signatureMethod = $identifyMethod->getEmptyInstanceOfSignatureMethodByName($signMethodName);
				$signatureMethod->setEntity($identifyMethod->getEntity());
			} catch (InvalidArgumentException) {
				continue;
			}
			/** @var IToken $signatureMethod */
			$signatureMethod->requestCode();
			return;
		}
		// TRANSLATORS Error shown when sending a signing verification code is disabled by configuration.
		throw new LibresignException($this->l10n->t('Sending authorization code not enabled.'));
	}

	private function getOrCreateApproverSignRequest(FileEntity $file, IUser $user): ?SignRequestEntity {
		if (!$this->identityDocumentValidator->userCanApproveValidationDocuments($user, false)) {
			return null;
		}

		if (!$this->identityDocumentValidator->canApproverSignIdDoc($user, $file->getId(), $file->getStatus())) {
			return null;
		}

		try {
			$this->sequentialSigningService->setFile($file);
			$signRequest = $this->signRequestService->createOrUpdateSignRequest(
				identifyMethods: [IdentifyMethodService::IDENTIFY_ACCOUNT => $user->getUID()],
				displayName: $user->getDisplayName(),
				description: null,
				notify: false,
				fileId: $file->getId(),
				signingOrder: 0,
				fileStatus: FileStatus::ABLE_TO_SIGN->value,
			);

			return $signRequest;
		} catch (\Throwable $e) {
			$this->logger->error('Failed to create/get SignRequest for approver', [
				'exception' => $e,
				'fileId' => $file->getId(),
				'userId' => $user->getUID(),
			]);
			return null;
		}
	}

	/**
	 * @param SignRequestEntity[] $signRequests
	 */
	private function findSignRequestByIdentifyMethod(array $signRequests, IUser $user): ?SignRequestEntity {
		foreach ($signRequests as $signRequest) {
			$identifyMethods = $this->identifyMethodMapper->getIdentifyMethodsFromSignRequestId($signRequest->getId());
			foreach ($identifyMethods as $method) {
				if ($method->getIdentifierKey() === IdentifyMethodService::IDENTIFY_EMAIL
					&& ($method->getIdentifierValue() === $user->getUID()
						|| $method->getIdentifierValue() === $user->getEMailAddress())
				) {
					return $signRequest;
				}
				if ($method->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT
					&& $method->getIdentifierValue() === $user->getUID()
				) {
					return $signRequest;
				}
			}
		}
		return null;
	}

	public function getSignRequestToSign(FileEntity $libresignFile, ?string $signRequestUuid, ?IUser $user): SignRequestEntity {
		$this->signingRequestValidator->fileCanBeSigned($libresignFile);
		try {
			$idDoc = $this->idDocsMapper->getByFileId($libresignFile->getId());
			if ($idDoc instanceof IdDocs && $idDoc->getRejectedAt() !== null) {
				// TRANSLATORS Error when a rejected identification document is submitted for signing by any route.
				throw new LibresignException($this->l10n->t('Rejected identification documents cannot be signed.'));
			}
		} catch (DoesNotExistException) {
			// Ordinary signing files are not identification documents.
		}
		try {
			if (!empty($signRequestUuid)) {
				$signRequest = $this->getSignRequestByUuid($signRequestUuid);
			} elseif ($user) {
				$signRequest = $this->getOrCreateApproverSignRequest($libresignFile, $user);
			}

			if (!isset($signRequest)) {
				if ($libresignFile->isEnvelope() && $user instanceof IUser) {
					$signRequest = $this->findSignRequestByIdentifyMethod(
						$this->signRequestMapper->getByFileId($libresignFile->getId()),
						$user,
					);
				}
				if (!isset($signRequest)) {
					if ($libresignFile->isEnvelope()) {
						$childFiles = $this->fileMapper->getChildrenFiles($libresignFile->getId());
						$signRequests = [];
						foreach ($childFiles as $childFile) {
							$childSignRequests = $this->signRequestMapper->getByFileId($childFile->getId());
							$signRequests = array_merge($signRequests, $childSignRequests);
						}
					} else {
						$signRequests = $this->signRequestMapper->getByFileId($libresignFile->getId());
					}
					$signRequest = $this->findSignRequestByIdentifyMethod($signRequests, $user);
				}
			}

			if (!$signRequest) {
				throw new DoesNotExistException('Sign request not found');
			}
			$signRequestFile = $libresignFile;
			if ($signRequestFile->getId() !== $signRequest->getFileId()) {
				$signRequestFile = $this->fileMapper->getById($signRequest->getFileId());
			}
			$this->sequentialSigningService->setFile($signRequestFile);
			if (
				$this->sequentialSigningService->isOrderedNumericFlow()
				&& $this->sequentialSigningService->hasPendingLowerOrderSigners(
					$signRequest->getFileId(),
					$signRequest->getSigningOrder()
				)
			) {
				throw new LibresignException(json_encode([
					'action' => JSActions::ACTION_DO_NOTHING,
					// TRANSLATORS Error shown when the signer tries to sign before they are allowed to (for example, earlier steps are incomplete).
					'errors' => [['message' => $this->l10n->t('You are not allowed to sign this document yet')]],
				]));
			}
			if ($signRequest->getSigned()) {
				// TRANSLATORS Error shown when the current user already signed this document.
				throw new LibresignException($this->l10n->t('File already signed by you'), 1);
			}
			if ($signRequest->getStatusEnum() === SignRequestStatus::REJECTED) {
				// TRANSLATORS Error shown when someone who refused to sign a document tries to sign it anyway.
				throw new LibresignException($this->l10n->t('You rejected this document, so you cannot sign it.'), 1);
			}
			return $signRequest;
		} catch (DoesNotExistException) {
			// TRANSLATORS Error shown when the data required to apply a digital signature is missing or invalid.
			throw new LibresignException($this->l10n->t('Invalid data to sign file'), 1);
		}
	}

	protected function getPdfToSign(File $originalFile): File {
		$file = $this->getSignedFile();
		if ($file instanceof File) {
			return $file;
		}

		$originalContent = $originalFile->getContent();

		if ($this->pdfSignatureDetectionService->hasSignatures($originalContent)) {
			return $this->createSignedFile($originalFile, $originalContent);
		}
		$metadata = $this->footerHandler->getMetadata($originalFile, $this->libreSignFile);
		$this->footerHandler->setPolicyValue($this->getFooterPolicyValue());
		$footer = $this->footerHandler
			->setTemplateVar('uuid', $this->libreSignFile->getUuid())
			->setTemplateVar('signers', array_map(fn (SignRequestEntity $signer) => [
				'displayName' => $signer->getDisplayName(),
				'signed' => $signer->getSigned()
					? $signer->getSigned()->format(DateTimeInterface::ATOM)
					: null,
			], $this->getSigners()))
			->getFooter($metadata['d']);
		if ($footer) {
			$stamp = $this->tempManager->getTemporaryFile('stamp.pdf');
			file_put_contents($stamp, $footer);

			$input = $this->tempManager->getTemporaryFile('input.pdf');
			file_put_contents($input, $originalContent);

			try {
				$pdfContent = $this->pdf->applyStamp($input, $stamp);
			} catch (FooterStampUnavailableException $e) {
				$this->logger->warning('Using original PDF because footer stamping is unavailable.', [
					'exception' => $e,
				]);
				$pdfContent = $originalContent;
			} catch (RuntimeException|LibresignException $e) {
				throw new LibresignException($e->getMessage());
			}
		} else {
			$pdfContent = $originalContent;
		}
		return $this->createSignedFile($originalFile, $pdfContent);
	}

	/**
	 * Once frozen, the request signs with the footer it stores: it was resolved
	 * and validated when stored, so later policy changes do not apply to it.
	 */
	private function getFooterPolicyValue(): string {
		if ($this->footerPolicyFile !== $this->libreSignFile) {
			$storedFooter = FooterPolicyValue::getSnapshotEffectiveValue($this->libreSignFile);
			$this->footerPolicyValue = $storedFooter !== null && FileStatusService::isPolicySnapshotFrozen($this->libreSignFile, $this->fileMapper->findEnvelope($this->libreSignFile))
				? $storedFooter
				: (string)$this->policyService->resolve(FooterPolicy::KEY)->getEffectiveValue();
			$this->footerPolicyFile = $this->libreSignFile;
		}

		return $this->footerPolicyValue;
	}

	/**
	 * Once frozen, the request certifies with the level it stores, whatever the
	 * current level. Without a stored level, the current one applies.
	 */
	private function getDocMdpLevel(): ?DocMdpLevel {
		$policySnapshot = ($this->libreSignFile->getMetadata() ?? [])['policy_snapshot'] ?? null;
		if (!is_array($policySnapshot) || !array_key_exists(DocMdpPolicy::KEY, $policySnapshot)) {
			return null;
		}

		return FileStatusService::isPolicySnapshotFrozen($this->libreSignFile, $this->fileMapper->findEnvelope($this->libreSignFile))
			? $this->libreSignFile->getDocmdpLevelEnum()
			: null;
	}

	protected function getSignedFile(): ?File {
		$nodeId = $this->libreSignFile->getSignedNodeId();
		if (!$nodeId) {
			return null;
		}

		$fileToSign = $this->getNodeByIdUsingUid($this->libreSignFile->getUserId(), $nodeId);

		if ($fileToSign->getOwner()->getUID() !== $this->libreSignFile->getUserId()) {
			$fileToSign = $this->getNodeByIdUsingUid($fileToSign->getOwner()->getUID(), $nodeId);
		}
		return $fileToSign;
	}

	protected function getNodeByIdUsingUid(string $uid, int $nodeId): File {
		try {
			$fileToSign = $this->folderService->getReadableNodeById($uid, $nodeId);
		} catch (UserNotFoundException) {
			$this->logger->error('[file-access] UserNotFoundException for uid={uid}', ['uid' => $uid]);
			// TRANSLATORS Error shown when the Nextcloud user linked to the signer cannot be found.
			throw new LibresignException($this->l10n->t('User not found.'));
		} catch (NotPermittedException) {
			$this->logger->error('[file-access] NotPermittedException for uid={uid}', ['uid' => $uid]);
			// TRANSLATORS Permission error shown when the current user cannot perform the requested signing action.
			throw new LibresignException($this->l10n->t('You do not have permission for this action.'));
		} catch (\Throwable $e) {
			$this->logger->error('[file-access] Failed to resolve node - nodeId={nodeId} error={error}', [
				'nodeId' => $nodeId,
				'error' => $e->getMessage(),
			]);
			throw $e;
		}

		if (!$fileToSign instanceof File) {
			$this->logger->error('[file-access] Node is not a File - nodeId={nodeId} type={type}', [
				'nodeId' => $nodeId,
				'type' => $fileToSign ? $fileToSign::class : 'NULL',
			]);
			// TRANSLATORS Error shown when the document to sign cannot be found.
			throw new LibresignException($this->l10n->t('File not found'));
		}
		return $fileToSign;
	}

	/**
	 * Verify if file exists in filesystem before enqueuing background job
	 *
	 * @param string|null $uid User ID
	 * @param int $nodeId File node ID
	 * @return bool True if file exists and is accessible
	 */
	private function verifyFileExists(?string $uid, int $nodeId): bool {
		if ($uid === null || $nodeId === 0) {
			return false;
		}

		try {
			return $this->folderService->getReadableNodeById($uid, $nodeId) instanceof File;
		} catch (\Throwable $e) {
			$this->logger->warning('[verify-file] File not accessible - nodeId={nodeId} uid={uid} error={error}', [
				'nodeId' => $nodeId,
				'uid' => $uid,
				'error' => $e->getMessage(),
			]);
			return false;
		}
	}

	private function cleanupUnsignedSignedFile(): void {
		if (!$this->createdSignedFile instanceof File) {
			return;
		}

		try {
			$this->createdSignedFile->delete();
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete temporary signed file: ' . $e->getMessage());
		} finally {
			$this->createdSignedFile = null;
		}
	}

	private function createSignedFile(File $originalFile, string $content): File {
		$filename = preg_replace(
			'/' . $originalFile->getExtension() . '$/',
			// TRANSLATORS Filename suffix used when saving the signed document copy. Appears before the original file extension.
			$this->l10n->t('signed') . '.' . $originalFile->getExtension(),
			basename($originalFile->getPath())
		);
		$owner = $originalFile->getOwner();
		$ownerUid = $owner->getUID();

		$fileId = $this->libreSignFile->getId();
		$extension = $originalFile->getExtension();
		$uniqueFilename = substr((string)$filename, 0, -strlen($extension) - 1) . '_' . $fileId . '.' . $extension;

		try {
			$parentFolder = $originalFile->getParent();

			$this->createdSignedFile = $this->runWithVolatileActiveUser(
				$owner,
				fn (): File => $parentFolder->newFile(
					$this->libreSignFile->hasParent() && $parentFolder->nodeExists($uniqueFilename)
						? $parentFolder->getNonExistingName($uniqueFilename)
						: $uniqueFilename,
					$content,
				),
			);

			return $this->createdSignedFile;
		} catch (NotPermittedException) {
			// TRANSLATORS Permission error shown when the current user cannot perform the requested signing action.
			throw new LibresignException($this->l10n->t('You do not have permission for this action.'));
		} catch (\Exception $e) {
			throw $e;
		}
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getSignRequestByUuid(string $uuid): SignRequestEntity {
		$this->signerValidator->validateUuidFormat($uuid);
		return $this->signRequestMapper->getByUuid($uuid);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getFile(int $signRequestId): FileEntity {
		return $this->fileMapper->getById($signRequestId);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getFileByUuid(string $uuid): FileEntity {
		return $this->fileMapper->getByUuid($uuid);
	}

	public function getIdDocById(int $fileId): IdDocs {
		return $this->idDocsMapper->getByFileId($fileId);
	}

	/**
	 * @return File[] Array of files
	 */
	public function getNextcloudFiles(FileEntity $fileData): array {
		if ($fileData->getNodeType() === 'envelope') {
			$children = $this->fileMapper->getChildrenFiles($fileData->getId());
			$files = [];
			foreach ($children as $child) {
				$nodeId = $child->getNodeId();
				if ($nodeId === null) {
					throw new LibresignException(json_encode([
						'action' => JSActions::ACTION_DO_NOTHING,
						// TRANSLATORS Error shown when the document to sign cannot be found.
						'errors' => [['message' => $this->l10n->t('File not found')]],
					]), AppFrameworkHttp::STATUS_NOT_FOUND);
				}
				$file = $this->folderService->getReadableNodeById($child->getUserId(), $nodeId);
				if ($file instanceof File) {
					$files[] = $file;
				}
			}
			return $files;
		}

		$nodeId = $fileData->getNodeId();
		if ($nodeId === null) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_DO_NOTHING,
				// TRANSLATORS Error shown when the document to sign cannot be found.
				'errors' => [['message' => $this->l10n->t('File not found')]],
			]), AppFrameworkHttp::STATUS_NOT_FOUND);
		}
		$storageUserId = $this->fileMapper->getStorageUserIdByUuid($fileData->getUuid());
		$previousUserId = $this->folderService->getUserId();
		$this->folderService->setUserId($storageUserId);
		try {
			$fileToSign = $this->folderService->getFileByNodeId($nodeId);
		} finally {
			// Restore the signer context, otherwise later lookups (e.g. visible elements of the next
			// envelope child) run as the file owner
			$this->folderService->setUserId($previousUserId);
		}
		if (!$fileToSign instanceof File) {
			throw new LibresignException(json_encode([
				'action' => JSActions::ACTION_DO_NOTHING,
				// TRANSLATORS Error shown when the document to sign cannot be found.
				'errors' => [['message' => $this->l10n->t('File not found')]],
			]), AppFrameworkHttp::STATUS_NOT_FOUND);
		}
		return [$fileToSign];
	}

	public function validateSigner(string $uuid, ?IUser $user = null): void {
		$this->signerValidator->validateSigner($uuid, $user);
	}

	public function validateRenewSigner(string $uuid, ?IUser $user = null): void {
		$this->signerValidator->validateRenewSigner($uuid, $user);
	}

	public function getSignerData(?IUser $user, ?SignRequestEntity $signRequest = null): array {
		$return = ['user' => ['name' => null]];
		if ($signRequest) {
			$return['user']['name'] = $signRequest->getDisplayName();
		} elseif ($user) {
			$return['user']['name'] = $user->getDisplayName();
		}
		return $return;
	}

	public function getAvailableIdentifyMethodsFromSettings(): array {
		$identifyMethods = $this->identifyMethodService->getIdentifyMethodsSettings();
		$return = array_map(fn (array $identifyMethod): array => [
			'requirement' => IdentifyMethodRequirement::tryFrom((string)($identifyMethod['requirement'] ?? ''))?->value
				?? IdentifyMethodRequirement::OPTIONAL->value,
			'identifiedAtDate' => null,
			'validateCode' => false,
			'method' => $identifyMethod['name'],
		], $identifyMethods);
		return $return;
	}

	public function getFileUrl(int $fileId, string $uuid): string {
		try {
			$this->idDocsMapper->getByFileId($fileId);
			return $this->urlGenerator->linkToRoute('libresign.page.getPdf', ['uuid' => $uuid]);
		} catch (DoesNotExistException) {
			return $this->urlGenerator->linkToRoute('libresign.page.getPdfFile', ['uuid' => $uuid]);
		}
	}

	/**
	 * Get PDF URLs for signing
	 * For envelopes: returns URLs for all child files
	 * For regular files: returns URL for the file itself
	 *
	 * @return string[]
	 */
	public function getPdfUrlsForSigning(FileEntity $fileEntity, SignRequestEntity $signRequestEntity): array {
		if (!$fileEntity->isEnvelope()) {
			return [
				$this->getFileUrl($fileEntity->getId(), $signRequestEntity->getUuid())
			];
		}

		$childSignRequests = $this->signRequestMapper->getByEnvelopeChildrenAndIdentifyMethod(
			$fileEntity->getId(),
			$signRequestEntity->getId()
		);

		$pdfUrls = [];
		foreach ($childSignRequests as $childSignRequest) {
			$pdfUrls[] = $this->getFileUrl(
				$childSignRequest->getFileId(),
				$childSignRequest->getUuid()
			);
		}

		return $pdfUrls;
	}

	private function recordSignatureAttempt(Exception $exception): void {
		if (!$this->libreSignFile) {
			return;
		}

		try {
			// A failed publication may have mutated the active entity without
			// saving it. Log only against the persisted document snapshot.
			$file = $this->libreSignFile->hasParent()
				? $this->fileMapper->getByIdUncached($this->libreSignFile->getId())
				: $this->libreSignFile;
			$metadata = $file->getMetadata() ?? [];
			$metadata['signature_attempts'][] = [
				'timestamp' => (new DateTime())->format(\DateTime::ATOM),
				'engine' => $this->engine ? $this->engine::class : 'unknown',
				'error_message' => $exception->getMessage(),
				'error_code' => $exception->getCode(),
			];
			$file->setMetadata($metadata);
			$this->fileMapper->update($file);
		} catch (\Throwable $loggingError) {
			if (!$this->libreSignFile->hasParent()) {
				throw $loggingError;
			}
			$this->logger->warning('Could not record the failed signature attempt', ['exception' => $loggingError]);
		}
	}
}
