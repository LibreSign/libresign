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
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Events\SignedEventFactory;
use OCA\Libresign\Exception\FooterStampUnavailableException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Handler\SignEngine\IPkcs12SignEngineHandler;
use OCA\Libresign\Handler\SignEngine\ISignEngineHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Handler\SignEngine\SignEngineFactory;
use OCA\Libresign\Handler\SignEngine\SignEngineHandler;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\Envelope\EnvelopeStatusDeterminer;
use OCA\Libresign\Service\File\SigningWorkflowStatusResolver;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethod\SignatureMethod\IToken;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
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
use OCP\Security\ICredentialsManager;
use OCP\Security\ISecureRandom;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sabre\DAV\UUIDUtil;

class SignFileService {
	use TTransactional;

	private const string PENDING_SIGNATURE_PUBLICATION = 'pending_signature_publication';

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
		private TsaValidationService $tsaValidationService,
		private PfxProvider $pfxProvider,
		private SubjectAlternativeNameService $subjectAlternativeNameService,
		private SignRequestService $signRequestService,
		private PolicyService $policyService,
		private TemporarySignatureImageService $temporarySignatureImageService,
		private NotificationDeliveryMapper $notificationDeliveries,
		private SigningWorkflowStatusResolver $signingWorkflowStatusResolver,
		private IDBConnection $db,
		private NativeWebhookEventPublisher $webhooks,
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
				throw new \Exception($this->l10n->t('No signature was requested to %s', $signer['email']));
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

	public function sign(): void {
		$signRequests = $this->getSignRequestsToSign();

		if (empty($signRequests)) {
			throw new LibresignException('No sign requests found to process');
		}

		$this->executeSigningStrategy($signRequests);
	}

	private function executeSigningStrategy(array $signRequests): ?DateTimeInterface {
		if ($this->signingCoordinatorService->shouldUseParallelProcessing(count($signRequests))) {
			return $this->processParallelSigning($signRequests);
		}
		return $this->signSequentially($signRequests);
	}

	private function processParallelSigning(array $signRequests): ?DateTimeInterface {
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
		$this->setVisibleElements($this->elementsInput);

		try {
			$this->validateDocMdpAllowsSignatures();

			try {
				$signedFile = $this->getEngine()->sign();
			} catch (LibresignException|Exception $e) {
				$this->cleanupUnsignedSignedFile();
				$this->recordSignatureAttempt($e);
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
			}

			$this->dispatchCompletionIfTransition($completionContext, $previousCompletionStatus);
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

			if ($file->getSignedHash()) {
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
	private function signSequentially(array $signRequests): ?DateTimeInterface {
		$envelopeLastSignedDate = null;
		$envelopeContext = $this->getEnvelopeContext();
		$completionTarget = $envelopeContext['envelope'] instanceof FileEntity
			? $envelopeContext['envelope']
			: $this->libreSignFile;
		$previousCompletionStatus = $completionTarget->getStatus();
		$allChildrenPublished = true;

		foreach ($signRequests as $index => $signRequestData) {
			$this->libreSignFile = $signRequestData['file'];
			$this->signRequest = $signRequestData['signRequest'];
			if ($this->signRequest->getSigned()) {
				if (!$this->libreSignFile->hasParent()) {
					if ($this->libreSignFile->getStatus() !== FileStatus::SIGNED->value) {
						throw new RuntimeException('Unable to reconcile standalone signature publication');
					}
					continue;
				}
				// A persisted signature must not be applied again, even if its
				// publication or ordered handoff was interrupted.
				$this->resumeChildPublication();
				$signedDate = $this->signRequest->getSigned();
				if ($envelopeLastSignedDate === null || $signedDate > $envelopeLastSignedDate) {
					$envelopeLastSignedDate = $signedDate;
				}
				continue;
			}
			if ($this->libreSignFile->getStatus() === FileStatus::SIGNED->value) {
				if ($this->libreSignFile->hasParent() && $this->signRequest->getStatusEnum() !== SignRequestStatus::REJECTED) {
					$allChildrenPublished = false;
				}
				continue;
			}
			$this->engine = null;
			$this->setVisibleElements($this->elementsInput);
			$this->fileToSign = null;

			$this->validateDocMdpAllowsSignatures();

			try {
				$engine = $this->getEngine();
				$signedFile = $this->runWithVolatileActiveUser(
					$this->fileToSign?->getOwner(),
					fn (): File => $engine->sign(),
				);
			} catch (LibresignException|Exception $e) {
				$this->cleanupUnsignedSignedFile();
				$this->recordSignatureAttempt($e);

				$isEnvelope = $this->libreSignFile->isEnvelope() || $this->libreSignFile->hasParent();
				if (!$isEnvelope) {
					throw $e;
				}
				$allChildrenPublished = false;
				continue;
			}

			$hash = $this->computeHash($signedFile);
			$signedDate = $this->getEngine()->getLastSignedDate();
			if ($envelopeLastSignedDate === null || $signedDate > $envelopeLastSignedDate) {
				$envelopeLastSignedDate = $signedDate;
			}

			if ($this->libreSignFile->hasParent()) {
				$this->persistChildSignature($signedFile, $hash);
			} else {
				$this->updateSignRequest($hash);
				$this->updateLibreSignFile($this->libreSignFile, $signedFile->getId(), $hash);
				$this->dispatchSignedEvent();
			}
		}

		if ($envelopeContext['envelope'] instanceof FileEntity) {
			$this->updateEnvelopeStatus(
				$envelopeContext['envelope'],
				$allChildrenPublished ? $envelopeContext['envelopeSignRequest'] : null,
				$envelopeLastSignedDate
			);
		}

		$this->dispatchCompletionIfTransition($completionTarget, $previousCompletionStatus);
		return $envelopeLastSignedDate;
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
				$signRequestsData[] = [
					'file' => $childFile,
					'signRequest' => $childSignRequest,
				];
			}
		}

		return $signRequestsData;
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
			$result['envelopeSignRequest'] = $this->signRequest;
			return $result;
		}

		try {
			$envelopeId = $this->libreSignFile->isEnvelope()
				? $this->libreSignFile->getId()
				: $this->libreSignFile->getParentFileId();
			$result['envelope'] = $this->fileMapper->getById($envelopeId);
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
	): void {
		// Work on snapshots so a rolled-back write cannot mark the caller's
		// entities as signed. The signed PDFs already exist and remain retryable.
		$pendingEnvelope = clone $envelope;
		$pendingRequest = $envelopeSignRequest === null ? null : clone $envelopeSignRequest;
		$activated = $this->atomic(function () use ($pendingEnvelope, $pendingRequest, $signedDate): array {
			$childFiles = $this->fileMapper->getChildrenFiles($pendingEnvelope->getId());
			$signRequestsMap = $this->buildSignRequestsMap($childFiles);
			$pendingEnvelope->setStatus($this->envelopeStatusDeterminer->determineStatus($childFiles, $signRequestsMap));

			$activated = $this->handleSignedEnvelopeSignRequest($pendingEnvelope, $pendingRequest, $signedDate);
			$this->updateEnvelopeMetadata($pendingEnvelope);
			$this->fileMapper->updateWithoutCache($pendingEnvelope);
			return $activated;
		}, $this->db);

		$envelope->setStatus($pendingEnvelope->getStatus());
		$envelope->setMetadata($pendingEnvelope->getMetadata() ?? []);
		$this->fileMapper->invalidateCachedEntity($envelope);
		if ($envelopeSignRequest !== null && $pendingRequest !== null) {
			$envelopeSignRequest->setSigned($pendingRequest->getSigned());
			$envelopeSignRequest->setStatusEnum($pendingRequest->getStatusEnum());
			$this->signRequestMapper->invalidateCachedEntity($envelopeSignRequest);
		}
		$this->updateEntityCacheAfterDbSave($envelope);
		$this->sequentialSigningService->notifyActivatedSigners($activated);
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

		if ($actualHash === $hash && ($currentNodeId === null || $currentNodeId === $nodeId)) {
			$this->publishSequentialChild($file, $nodeId, $hash);
		} elseif ($currentNodeId !== $nodeId || $actualHash !== $file->getSignedHash()
			|| $actualHash === $previousHash || !$this->isLaterPublishedSignature($actualHash)) {
			// Never replace a newer published revision or adopt unverified bytes.
			throw new RuntimeException('Unable to reconcile pending signature publication');
		}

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
		if ($actualHash !== $hash
			&& ($actualHash !== $file->getSignedHash() || !$this->isLaterPublishedSignature($actualHash))) {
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
				$receipt['signed_event_dispatched'] = true;
			}
		} finally {
			try {
				// Preserve independent best-effort native webhook publication.
				if (!($receipt['webhook_dispatched'] ?? false)) {
					$this->webhooks->signerSigned($this->libreSignFile, $this->signRequest);
					$receipt['webhook_dispatched'] = true;
				}
			} finally {
				// A listener can fail after another listener has run. Event IDs
				// remain stable on replay; dispatch is not an exactly-once outbox.
				$metadata = $this->signRequest->getMetadata() ?? [];
				if (($receipt['signed_event_dispatched'] ?? false) && ($receipt['webhook_dispatched'] ?? false)) {
					unset($metadata[self::PENDING_SIGNATURE_PUBLICATION]);
				} else {
					$metadata[self::PENDING_SIGNATURE_PUBLICATION] = $receipt;
				}
				$this->signRequest->setMetadata($metadata);
				$this->signRequestMapper->update($this->signRequest);
			}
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

	private function finishSignRequest(): void {
		// A queued invitation is no longer actionable once signing completed.
		// Transient signing fixtures have no persisted request ID to invalidate.
		if ($this->signRequest->getId() !== null) {
			$this->notificationDeliveries->cancelPendingInvitations($this->signRequest->getId());
		}

		$this->sequentialSigningService
			->setFile($this->libreSignFile)
			->releaseNextOrder(
				$this->signRequest->getFileId(),
				$this->signRequest->getSigningOrder()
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
		$this->fileStatusService->update($libreSignFile);

		if ($libreSignFile->hasParent()) {
			$this->fileStatusService->propagateStatusToParent($libreSignFile->getParentFileId());
		}
	}

	private function setSignedFileIdentity(FileEntity $file, int $nodeId, string $hash): void {
		$file->setSignedNodeId($nodeId);
		$file->setSignedHash($hash);
	}

	private function publishSequentialChild(FileEntity $file, int $nodeId, string $hash): void {
		$this->setSignedFileIdentity($file, $nodeId, $hash);
		$this->setNewStatusIfNecessary($file);
		// Only the sequential envelope flow defers parent status publication.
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

	private function updateEntityCacheAfterDbSave(FileEntity $file): void {
		$this->statusService->cacheFileStatus($file);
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
				->setSignatureParams($this->getSignatureParams());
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

		try {
			$this->idDocsMapper->getByFileId($file->getId());
		} catch (\Throwable) {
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
	 * @param IUser $user
	 * @return SignRequestEntity|null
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
				fn (): File => $parentFolder->newFile($uniqueFilename, $content),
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

		$metadata = $this->libreSignFile->getMetadata() ?? [];

		if (!isset($metadata['signature_attempts'])) {
			$metadata['signature_attempts'] = [];
		}

		$attempt = [
			'timestamp' => (new DateTime())->format(\DateTime::ATOM),
			'engine' => $this->engine ? $this->engine::class : 'unknown',
			'error_message' => $exception->getMessage(),
			'error_code' => $exception->getCode(),
		];

		$metadata['signature_attempts'][] = $attempt;
		$this->libreSignFile->setMetadata($metadata);
		$this->fileMapper->update($this->libreSignFile);
	}
}
