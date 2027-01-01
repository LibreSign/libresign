<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\IdDoc;

use OC\AppFramework\Services\AppConfig as ScopedAppConfig;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdDocs;
use OCA\Libresign\Db\IdDocsMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\PermissionSetBindingMapper;
use OCA\Libresign\Db\PermissionSetMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Enum\IdentifyMethodRequirement;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Notification\Notifier;
use OCA\Libresign\Service\ActivitySettingsStore;
use OCA\Libresign\Service\IdDoc\IdDocApprovalNotifier;
use OCA\Libresign\Service\IdDoc\IdDocApproverRecipientResolver;
use OCA\Libresign\Service\IdDoc\IdDocEventDispatcher;
use OCA\Libresign\Service\IdDoc\IdDocRejectionNotifier;
use OCA\Libresign\Service\IdDoc\IdDocRejectionRecipientResolver;
use OCA\Libresign\Service\IdDoc\IdDocsPolicyService;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionNotifier;
use OCA\Libresign\Service\IdDoc\IdDocSubmissionThrottle;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Notification\IdDocStaleNoticeGuard;
use OCA\Libresign\Service\Notification\InAppChannel;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\NotificationChannel;
use OCA\Libresign\Service\Notification\NotificationDeliveryModeResolver;
use OCA\Libresign\Service\Notification\NotificationDeliveryProcessor;
use OCA\Libresign\Service\Notification\NotificationDeliveryRegistrar;
use OCA\Libresign\Service\Notification\NotificationEnvelopeCodec;
use OCA\Libresign\Service\Notification\NotificationModule;
use OCA\Libresign\Service\Notification\NotificationModuleCatalog;
use OCA\Libresign\Service\Notification\NotificationSubmissionService;
use OCA\Libresign\Service\Notification\NotificationTransportRegistry;
use OCA\Libresign\Service\NotificationDeliveryService;
use OCA\Libresign\Service\NotificationPreferenceResolver;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\NotificationDelivery\NotificationDeliveryModePolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicyAppConfigValueReader;
use OCA\Libresign\Service\Policy\Runtime\PolicyContextFactory;
use OCA\Libresign\Service\Policy\Runtime\PolicyRegistry;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Service\Worker\WorkerActivationService;
use OCA\Libresign\Tests\Integration\TestCase as IntegrationTestCase;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * End-to-end integration test for identification document submission notifications
 * over real SQLite persistence in both synchronous and asynchronous delivery modes.
 */
#[Group('DB')]
// Resolves services that would stay bound to this test's app config in later tests.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IdDocSubmissionNotificationTest extends IntegrationTestCase {
	private IDBConnection $db;
	private FileMapper $files;
	private SignRequestMapper $requests;
	private IdentifyMethodMapper $identifyMethods;
	private IdDocsMapper $documents;
	private NotificationDeliveryMapper $deliveries;
	private IJobList $jobs;
	private PolicySource $policySource;
	private IdDocSubmissionNotifier $notifier;
	private IdDocRejectionNotifier $rejectionNotifier;
	private IdDocApprovalNotifier $approvalNotifier;
	private NotificationDeliveryProcessor $processor;
	private string $approverGroupId;
	private int $sequence = 0;
	private int $clockOffsetSeconds = 0;
	/** @var list<File> */
	private array $createdFiles = [];
	/** @var list<SignRequest> */
	private array $createdRequests = [];
	/** @var list<array{event: IdDocEvent, signRequestId: ?int, email: string, fileId: ?int, fileName: string, accountRecipient: bool, recipientUserId: ?string}> */
	private array $deliveredSubmissionEmails = [];
	/** @var list<INotification> */
	private array $deliveredInAppNotifications = [];

	public function setUp(): void {
		parent::setUp();
		self::getMockAppConfigWithReset();
		$this->mockConfig([
			Application::APP_ID => [
				'notification_worker_type' => 'cron',
			],
		]);

		$this->db = Server::get(IDBConnection::class);
		$this->files = Server::get(FileMapper::class);
		$this->requests = Server::get(SignRequestMapper::class);
		$this->identifyMethods = Server::get(IdentifyMethodMapper::class);
		$this->documents = Server::get(IdDocsMapper::class);
		$this->deliveries = Server::get(NotificationDeliveryMapper::class);
		$this->jobs = Server::get(IJobList::class);
		$this->cleanNotificationTables();

		$this->approverGroupId = 'id-doc-approvers-' . bin2hex(random_bytes(4));
		$this->clockOffsetSeconds = 0;
		$this->deliveredSubmissionEmails = [];
		$this->deliveredInAppNotifications = [];

		$this->wirePipeline();
		$this->policySource->saveSystemPolicy(ApprovalGroupsPolicy::KEY, [$this->approverGroupId]);
		$this->policySource->saveSystemPolicy(
			NotificationDeliveryModePolicy::KEY,
			NotificationDeliveryModePolicy::MODE_SYNC,
		);
	}

	public function tearDown(): void {
		try {
			$this->removeQueuedNotificationJobs();
			$this->cleanNotificationTables();
			foreach ($this->createdFiles as $file) {
				$this->files->invalidateCachedEntity($file);
			}
			foreach ($this->createdRequests as $request) {
				$this->requests->invalidateCachedEntity($request);
			}
			$this->createdFiles = [];
			$this->createdRequests = [];
			Server::get(IGroupManager::class)->get($this->approverGroupId)?->delete();
		} finally {
			self::getMockAppConfigWithReset();
			parent::tearDown();
		}
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function signerContexts(): array {
		return [
			'account signer' => [true],
			'external signer' => [false],
		];
	}

	/**
	 * @return array<string, array{bool, string}>
	 */
	public static function signerReviewDecisions(): array {
		return [
			'account signer after rejection' => [true, 'rejected'],
			'account signer after approval' => [true, 'approved'],
			'external signer after rejection' => [false, 'rejected'],
			'external signer after approval' => [false, 'approved'],
		];
	}

	#[DataProvider('signerContexts')]
	public function testSuppressesSubmissionNotificationsWhenPolicyIsDisabled(bool $accountSigner): void {
		$this->seedApprovers();
		$uploader = $this->prepareSignerUid($accountSigner);
		$this->setIdentificationDocumentsPolicy(false);

		$this->submitDocuments($uploader, [
			['type' => 'IDENTIFICATION', 'name' => 'disabled-global.pdf'],
		]);

		$this->assertSame([], $this->deliveredSubmissionEmails);
		$this->assertSame([], $this->deliveredSubmissionInApp());
		$this->assertSame([], $this->findSubmissionDeliveries());

		// Even if global policy is enabled later, a request whose frozen snapshot disabled ID docs stays silent.
		$this->setIdentificationDocumentsPolicy(true);
		$disabledSnapshot = $this->policySnapshotMetadata(false);
		$externalRequest = $accountSigner ? null : $this->createExternalSignRequest('owner-user', $disabledSnapshot);
		$this->submitDocuments(
			$uploader,
			[['type' => 'PROOF_OF_ADDRESS', 'name' => 'disabled-snapshot.pdf', 'metadata' => $disabledSnapshot]],
			$externalRequest,
		);

		$this->assertSame([], $this->deliveredSubmissionEmails);
		$this->assertSame([], $this->deliveredSubmissionInApp());
		$this->assertSame([], $this->findSubmissionDeliveries());
	}

	#[DataProvider('signerContexts')]
	public function testNotifiesEligibleApproversExcludingUploaderAndDeliversMultiFileInitialBatch(
		bool $accountSigner,
	): void {
		$this->seedApprovers();
		// Maria belongs to the approver group too; when she uploads her own document she must be excluded.
		$this->createApprover('maria-signer', 'maria@example.test');
		$this->createAccount('owner-user', 'password-123456')->setEMailAddress('owner@example.test');
		$this->setIdentificationDocumentsPolicy(true);

		$uploader = $accountSigner ? 'maria-signer' : null;
		$expectedRecipients = $accountSigner
			? ['approver-one' => 'approver1@example.test', 'approver-two' => 'approver2@example.test']
			: [
				'approver-one' => 'approver1@example.test',
				'approver-two' => 'approver2@example.test',
				'maria-signer' => 'maria@example.test',
			];

		$batch = $this->submitDocuments($uploader, [
			['type' => 'IDENTIFICATION', 'name' => 'rg-front.pdf'],
			['type' => 'PROOF_OF_ADDRESS', 'name' => 'utility-bill.pdf'],
		]);
		$this->assertCount(2, $batch);

		$expectedCount = count($expectedRecipients) * 2;
		$this->assertCount($expectedCount, $this->deliveredSubmissionEmails);
		$inApp = $this->deliveredSubmissionInApp();
		$this->assertCount($expectedCount, $inApp);

		$emailRecipients = array_values(array_unique(array_column($this->deliveredSubmissionEmails, 'email')));
		sort($emailRecipients);
		$expectedEmails = array_values($expectedRecipients);
		sort($expectedEmails);
		$this->assertSame($expectedEmails, $emailRecipients);

		$inAppUsers = array_values(array_unique(array_map(
			static fn (INotification $n): string => $n->getUser(),
			$inApp,
		)));
		sort($inAppUsers);
		$expectedUids = array_keys($expectedRecipients);
		sort($expectedUids);
		$this->assertSame($expectedUids, $inAppUsers);

		$prepared = Server::get(Notifier::class)->prepare($inApp[0], 'en');
		$this->assertNotSame('', $prepared->getParsedSubject());
		$this->assertStringContainsString('rg-front.pdf', $prepared->getParsedMessage());

		foreach ($this->findSubmissionDeliveries() as $delivery) {
			$this->assertSame(NotificationDeliveryState::ACCEPTED->value, $delivery->getState());
		}
	}

	/**
	 * @return array<string, array{string, list<string>, list<string>}>
	 */
	public static function approverPreferences(): array {
		return [
			'email turned off' => ['email', ['approver2@example.test'], ['approver-one', 'approver-two']],
			'in-app notice turned off' => ['notification', ['approver1@example.test', 'approver2@example.test'], ['approver-two']],
		];
	}

	/**
	 * @param list<string> $expectedEmails
	 * @param list<string> $expectedUsers
	 */
	#[DataProvider('approverPreferences')]
	public function testRespectsTheChannelEachApproverTurnedOff(
		string $channel,
		array $expectedEmails,
		array $expectedUsers,
	): void {
		$this->seedApprovers();
		$this->prepareSignerUid(false);
		$this->setIdentificationDocumentsPolicy(true);
		Server::get(IUserConfig::class)->setValueString(
			'approver-one',
			'activity',
			'notify_' . $channel . '_' . IdDocEvent::Submitted->activityType(),
			'0',
		);

		$this->submitDocuments(null, [['type' => 'IDENTIFICATION', 'name' => 'id.pdf']]);

		$this->assertEqualsCanonicalizing($expectedEmails, array_column($this->deliveredSubmissionEmails, 'email'));
		$this->assertEqualsCanonicalizing($expectedUsers, array_map(
			static fn (INotification $notification): string => $notification->getUser(),
			$this->deliveredSubmissionInApp(),
		));
	}

	#[DataProvider('signerContexts')]
	public function testSuppressesRepeatedUnreviewedReplacementsWithinOneHourAndResumesAfterOneHour(
		bool $accountSigner,
	): void {
		$this->seedApprovers();
		$uploader = $this->prepareSignerUid($accountSigner);
		$this->setIdentificationDocumentsPolicy(true);

		$externalRequest = $accountSigner ? null : $this->createExternalSignRequest('owner-user');
		[[$firstRequest, $firstFile, $firstDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-v1.pdf']],
			$externalRequest,
		);
		$sharedExternalRequest = $accountSigner ? null : $firstRequest;

		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$this->assertCount(2, $this->deliveredSubmissionInApp());
		$this->assertCount(4, $this->findSubmissionDeliveries());

		// Replacement 1 at +15 minutes without review: must be suppressed.
		$this->clockOffsetSeconds = 15 * 60;
		$this->deleteUnreviewedDocument($firstDoc, $firstFile);
		[[, $secondFile, $secondDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-v2.pdf']],
			$sharedExternalRequest,
		);

		// Replacement 2 at +45 minutes without review: must remain suppressed.
		$this->clockOffsetSeconds = 45 * 60;
		$this->deleteUnreviewedDocument($secondDoc, $secondFile);
		[[, $thirdFile, $thirdDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-v3.pdf']],
			$sharedExternalRequest,
		);

		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$this->assertCount(2, $this->deliveredSubmissionInApp());
		$this->assertCount(4, $this->findSubmissionDeliveries());
		$this->assertSame(['id-v1.pdf', 'id-v1.pdf'], array_column($this->deliveredSubmissionEmails, 'fileName'));

		// After the 1-hour window expires (+3601 seconds), a new replacement notifies again.
		$this->clockOffsetSeconds = IdDocSubmissionThrottle::COOLDOWN_SECONDS + 1;
		$this->deleteUnreviewedDocument($thirdDoc, $thirdFile);
		$this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-v4.pdf']],
			$sharedExternalRequest,
		);

		$this->assertCount(4, $this->deliveredSubmissionEmails);
		$this->assertCount(4, $this->deliveredSubmissionInApp());
		$this->assertSame(
			['id-v1.pdf', 'id-v1.pdf', 'id-v4.pdf', 'id-v4.pdf'],
			array_column($this->deliveredSubmissionEmails, 'fileName'),
		);
	}

	#[DataProvider('signerReviewDecisions')]
	public function testNotifiesAgainWithinOneHourAfterRejectionOrApproval(
		bool $accountSigner,
		string $decision,
	): void {
		$this->seedApprovers();
		$uploader = $this->prepareSignerUid($accountSigner);
		$this->setIdentificationDocumentsPolicy(true);

		$externalRequest = $accountSigner ? null : $this->createExternalSignRequest('owner-user');
		[[$firstRequest, $firstFile, $firstDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-initial.pdf']],
			$externalRequest,
		);
		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$this->assertCount(2, $this->deliveredSubmissionInApp());

		if ($decision === 'rejected') {
			$this->rejectDocument($firstDoc, $firstFile, 'Expired identification document');
		} else {
			$this->approveDocument($firstFile);
		}

		// Re-submission within the same 1-hour window (+5 minutes) must notify approvers again.
		$this->clockOffsetSeconds = 5 * 60;
		$nextType = $decision === 'approved' ? 'PROOF_OF_ADDRESS' : 'IDENTIFICATION';
		$this->submitDocuments(
			$uploader,
			[['type' => $nextType, 'name' => 'id-after-review.pdf']],
			$accountSigner ? null : $firstRequest,
		);

		$this->assertCount(4, $this->deliveredSubmissionEmails);
		$this->assertCount(4, $this->deliveredSubmissionInApp());
		$this->assertSame(
			['id-initial.pdf', 'id-initial.pdf', 'id-after-review.pdf', 'id-after-review.pdf'],
			array_column($this->deliveredSubmissionEmails, 'fileName'),
		);
	}

	public function testIsolatesSuppressionWindowPerSignRequestWithinSameHour(): void {
		$this->seedApprovers();
		$this->createAccount('owner-user', 'password-123456')->setEMailAddress('owner@example.test');
		$this->setIdentificationDocumentsPolicy(true);

		$requestA = $this->createExternalSignRequest('owner-user');
		$requestB = $this->createExternalSignRequest('owner-user');

		[[, $fileA1, $docA1]] = $this->submitDocuments(
			null,
			[['type' => 'IDENTIFICATION', 'name' => 'request-a-v1.pdf']],
			$requestA,
		);
		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$this->assertCount(2, $this->deliveredSubmissionInApp());

		// Uploading on a second distinct sign request 10 minutes later must notify separately.
		$this->clockOffsetSeconds = 10 * 60;
		$this->submitDocuments(
			null,
			[['type' => 'IDENTIFICATION', 'name' => 'request-b-v1.pdf']],
			$requestB,
		);
		$this->assertCount(4, $this->deliveredSubmissionEmails);
		$this->assertCount(4, $this->deliveredSubmissionInApp());
		$this->assertSame(
			[$requestA->getId(), $requestA->getId(), $requestB->getId(), $requestB->getId()],
			array_column($this->deliveredSubmissionEmails, 'signRequestId'),
		);

		// Meanwhile, an unreviewed replacement on Request A is still suppressed.
		$this->clockOffsetSeconds = 15 * 60;
		$this->deleteUnreviewedDocument($docA1, $fileA1);
		$this->submitDocuments(
			null,
			[['type' => 'IDENTIFICATION', 'name' => 'request-a-v2.pdf']],
			$requestA,
		);
		$this->assertCount(4, $this->deliveredSubmissionEmails);
		$this->assertCount(4, $this->deliveredSubmissionInApp());
	}

	#[DataProvider('signerContexts')]
	public function testAsyncReplacementBeforeQueueProcessingCancelsStaleNoticeAndDeliversSubstitute(
		bool $accountSigner,
	): void {
		$this->seedApprovers();
		$uploader = $this->prepareSignerUid($accountSigner);
		$this->setIdentificationDocumentsPolicy(true);
		$this->policySource->saveSystemPolicy(
			NotificationDeliveryModePolicy::KEY,
			NotificationDeliveryModePolicy::MODE_ASYNC,
		);

		$externalRequest = $accountSigner ? null : $this->createExternalSignRequest('owner-user');
		[[$firstRequest, $firstFile, $firstDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-queued-obsolete.pdf']],
			$externalRequest,
		);
		$firstFileId = $firstFile->getId();

		// Async mode queues deliveries as PENDING without contacting transports yet.
		$this->assertSame([], $this->deliveredSubmissionEmails);
		$this->assertSame([], $this->deliveredSubmissionInApp());
		$queuedFirst = $this->findSubmissionDeliveries();
		$this->assertCount(4, $queuedFirst);
		foreach ($queuedFirst as $delivery) {
			$this->assertSame(NotificationDeliveryState::PENDING->value, $delivery->getState());
		}

		// Before the queue runs, the signer deletes the first document and uploads a substitute.
		$this->clockOffsetSeconds = 5 * 60;
		$this->deleteUnreviewedDocument($firstDoc, $firstFile);
		[[, $substituteFile, $substituteDoc]] = $this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-queued-substitute.pdf']],
			$accountSigner ? null : $firstRequest,
		);
		$substituteFileId = $substituteFile->getId();

		$this->assertCount(8, $this->findSubmissionDeliveries());

		// Processing the async queue cancels the stale first batch and delivers the live substitute.
		$this->drainQueuedDeliveries();

		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$inApp = $this->deliveredSubmissionInApp();
		$this->assertCount(2, $inApp);
		$this->assertSame(
			['id-queued-substitute.pdf', 'id-queued-substitute.pdf'],
			array_column($this->deliveredSubmissionEmails, 'fileName'),
		);
		foreach ($inApp as $notification) {
			$this->assertSame(
				'id-queued-substitute.pdf',
				$notification->getSubjectParameters()['documentName'] ?? null,
			);
		}

		foreach ($this->findSubmissionDeliveries() as $delivery) {
			$expectedState = $delivery->getFileId() === $firstFileId
				? NotificationDeliveryState::CANCELED->value
				: NotificationDeliveryState::ACCEPTED->value;
			$this->assertSame($expectedState, $delivery->getState());
			$this->assertContains($delivery->getFileId(), [$firstFileId, $substituteFileId]);
		}

		// Once the substitute notice was ACCEPTED, a further unreviewed replacement within 1h is suppressed.
		$this->clockOffsetSeconds = 10 * 60;
		$this->deleteUnreviewedDocument($substituteDoc, $substituteFile);
		$this->submitDocuments(
			$uploader,
			[['type' => 'IDENTIFICATION', 'name' => 'id-after-accepted-async.pdf']],
			$accountSigner ? null : $firstRequest,
		);
		$this->drainQueuedDeliveries();
		$this->assertCount(2, $this->deliveredSubmissionEmails);
		$this->assertCount(2, $this->deliveredSubmissionInApp());
		$this->assertCount(8, $this->findSubmissionDeliveries());
	}

	private function wirePipeline(): void {
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getDateTime')->willReturnCallback(function (): \DateTime {
			$now = new \DateTime('now', new \DateTimeZone('UTC'));
			if ($this->clockOffsetSeconds !== 0) {
				$now->modify(($this->clockOffsetSeconds > 0 ? '+' : '') . $this->clockOffsetSeconds . ' seconds');
			}
			return $now;
		});

		$realNotifications = Server::get(IManager::class);
		$notificationManager = $this->createStub(IManager::class);
		$notificationManager->method('createNotification')
			->willReturnCallback(static fn (): INotification => $realNotifications->createNotification());
		$notificationManager->method('notify')
			->willReturnCallback(function (INotification $notification): void {
				$this->deliveredInAppNotifications[] = $notification;
			});

		$mailService = $this->createStub(MailService::class);
		$mailService->method('notifyIdentificationDocumentEvent')
			->willReturnCallback(function (
				IdDocEvent $event,
				SignRequest $signRequest,
				string $email,
				File $document,
				bool $accountRecipient,
				?string $recipientUserId = null,
			): void {
				if ($event !== IdDocEvent::Submitted) {
					return;
				}
				$this->deliveredSubmissionEmails[] = [
					'event' => $event,
					'signRequestId' => $signRequest->getId(),
					'email' => $email,
					'fileId' => $document->getId(),
					'fileName' => $document->getName(),
					'accountRecipient' => $accountRecipient,
					'recipientUserId' => $recipientUserId,
				];
			});

		$appContainer = \OC::$server->getRegisteredAppContainer(Application::APP_ID);
		$l10n = $appContainer->get(IL10N::class);
		$appConfig = Server::get(IAppConfig::class);
		$this->policySource = new PolicySource(
			new ScopedAppConfig(Server::get(IConfig::class), $appConfig, Application::APP_ID),
			new PolicyAppConfigValueReader($appConfig),
			Server::get(PermissionSetMapper::class),
			Server::get(PermissionSetBindingMapper::class),
			Server::get(PolicyRegistry::class),
			$this->db,
			$l10n,
		);
		$policyService = new PolicyService(
			Server::get(PolicyContextFactory::class),
			$this->policySource,
			Server::get(PolicyRegistry::class),
			$l10n,
			$this->db,
		);
		$idDocsPolicy = new IdDocsPolicyService(
			$policyService,
			Server::get(IGroupManager::class),
			$l10n,
			$this->documents,
			$this->files,
			$this->requests,
		);

		$codec = new NotificationEnvelopeCodec(Server::get(ICrypto::class), $notificationManager);
		$staleGuard = new IdDocStaleNoticeGuard($this->requests, $this->documents, $this->files, $this->deliveries);
		$submission = Server::get(NotificationSubmissionService::class);
		$deliveryService = new NotificationDeliveryService(
			Server::get(NotificationDeliveryRegistrar::class),
			$submission,
			$codec,
			new NotificationDeliveryModeResolver($policyService),
			$this->jobs,
			$this->db,
			$this->deliveries,
			Server::get(WorkerActivationService::class),
			$staleGuard,
		);

		$mailChannel = new MailChannel($mailService);
		$inAppChannel = new InAppChannel($notificationManager);
		$eventDispatcher = new IdDocEventDispatcher(
			$deliveryService,
			$mailChannel,
			$inAppChannel,
			$notificationManager,
			$clock,
			new NotificationPreferenceResolver(
				Server::get(IAppConfig::class),
				Server::get(IUserConfig::class),
				new ActivitySettingsStore(Server::get(IActivityManager::class)),
			),
		);
		$approverResolver = new IdDocApproverRecipientResolver($idDocsPolicy, Server::get(IGroupManager::class));
		$throttle = new IdDocSubmissionThrottle($this->db, $clock);

		$this->notifier = new IdDocSubmissionNotifier($approverResolver, $eventDispatcher, $idDocsPolicy, $throttle);

		$signerResolver = new IdDocRejectionRecipientResolver($this->identifyMethods, Server::get(IUserManager::class));
		$this->rejectionNotifier = new IdDocRejectionNotifier(
			$signerResolver,
			$this->requests,
			$clock,
			$deliveryService,
			$mailChannel,
			$inAppChannel,
			$notificationManager,
		);
		$this->approvalNotifier = new IdDocApprovalNotifier(
			$this->documents,
			$this->requests,
			$signerResolver,
			$eventDispatcher,
			$this->db,
			$this->files,
		);

		$transports = new NotificationTransportRegistry(new NotificationModuleCatalog([
			$this->transportModule($mailChannel),
			$this->transportModule($inAppChannel),
		]));
		$this->processor = new NotificationDeliveryProcessor(
			$this->deliveries,
			$this->requests,
			$codec,
			$transports,
			$submission,
			Server::get(LoggerInterface::class),
			$staleGuard,
		);
	}

	private function transportModule(NotificationChannel $channel): NotificationModule {
		return new class($channel) implements NotificationModule {
			public function __construct(
				private NotificationChannel $channel,
			) {
			}

			#[\Override]
			public static function supportedEvents(): array {
				return [];
			}

			#[\Override]
			public function handle(Event $event): void {
			}

			#[\Override]
			public function transport(): NotificationChannel {
				return $this->channel;
			}
		};
	}

	private function seedApprovers(): void {
		$this->createApprover('approver-one', 'approver1@example.test');
		$this->createApprover('approver-two', 'approver2@example.test');
	}

	private function createApprover(string $uid, string $email): void {
		$this->createAccount($uid, 'password-123456', $this->approverGroupId)->setEMailAddress($email);
	}

	private function prepareSignerUid(bool $accountSigner): ?string {
		$this->createAccount('owner-user', 'password-123456')->setEMailAddress('owner@example.test');
		if (!$accountSigner) {
			return null;
		}
		$this->createAccount('maria-signer', 'password-123456')->setEMailAddress('maria@example.test');
		return 'maria-signer';
	}

	private function setIdentificationDocumentsPolicy(bool $enabled): void {
		$this->policySource->saveSystemPolicy(IdentificationDocumentsPolicy::KEY, [
			'enabled' => $enabled,
			'approvers' => [$this->approverGroupId],
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function policySnapshotMetadata(bool $enabled): array {
		return [
			'policy_snapshot' => [
				IdentificationDocumentsPolicy::KEY => [
					'effectiveValue' => [
						'enabled' => $enabled,
						'approvers' => [$this->approverGroupId],
					],
				],
			],
		];
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 */
	private function createExternalSignRequest(string $ownerUid, ?array $metadata = null): SignRequest {
		$contractFile = $this->insertFile($ownerUid, 'contract-' . (++$this->sequence) . '.pdf', $metadata);
		$request = $this->insertSignRequest($contractFile->getId(), 'External Signer');
		$method = new IdentifyMethod();
		$method->setSignRequestId($request->getId());
		$method->setIdentifierKey(IdentifyMethodService::IDENTIFY_EMAIL);
		$method->setIdentifierValue('guest@example.test');
		$method->setRequirement(IdentifyMethodRequirement::REQUIRED->value);
		$this->identifyMethods->insert($method);
		return $request;
	}

	/**
	 * Mirrors IdDocsService transactional batch persistence + post-commit flush.
	 *
	 * @param list<array{type: string, name: string, metadata?: array<string, mixed>}> $items
	 * @return list<array{SignRequest, File, IdDocs}>
	 */
	private function submitDocuments(
		?string $uploaderUid,
		array $items,
		?SignRequest $existingExternalRequest = null,
	): array {
		$ownerUid = $uploaderUid ?? 'owner-user';
		if ($uploaderUid === null && !$existingExternalRequest instanceof SignRequest) {
			$existingExternalRequest = $this->createExternalSignRequest($ownerUid);
		}

		$persisted = [];
		$this->db->beginTransaction();
		try {
			foreach ($items as $item) {
				$file = $this->insertFile($ownerUid, $item['name'], $item['metadata'] ?? null);
				if ($uploaderUid !== null) {
					$request = $this->insertSignRequest($file->getId(), $uploaderUid);
					$method = new IdentifyMethod();
					$method->setSignRequestId($request->getId());
					$method->setIdentifierKey(IdentifyMethodService::IDENTIFY_ACCOUNT);
					$method->setIdentifierValue($uploaderUid);
					$method->setRequirement(IdentifyMethodRequirement::REQUIRED->value);
					$this->identifyMethods->insert($method);
				} else {
					/** @var SignRequest $request */
					$request = $existingExternalRequest;
				}
				$document = $this->documents->save(
					$file->getId(),
					$request->getId(),
					$uploaderUid,
					$item['type'],
				);
				$this->notifier->queue($document, $file, $request, $uploaderUid);
				$persisted[] = [$request, $file, $document];
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}

		$this->notifier->flushCommitted();
		return $persisted;
	}

	private function deleteUnreviewedDocument(IdDocs $document, File $file): void {
		$this->assertTrue($this->documents->deleteIfUnrejected($document));
		$this->files->delete($file);
	}

	private function rejectDocument(IdDocs $document, File $file, string $reason): void {
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$this->db->beginTransaction();
		try {
			$this->assertTrue($this->documents->rejectIfPending($document, 'approver-one', $reason, $now));
			$rejected = $this->documents->getByFileId($file->getId());
			$this->rejectionNotifier->queue($rejected, $file, $reason);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->rejectionNotifier->flushCommitted();
	}

	private function approveDocument(File $file): void {
		$now = new \DateTime('now', new \DateTimeZone('UTC'));
		$file->setStatus(FileStatus::SIGNED->value);
		$this->files->update($file);

		$approverRequest = $this->insertSignRequest($file->getId(), 'Approver One');
		$approverRequest->setStatusEnum(SignRequestStatus::SIGNED);
		$approverRequest->setSigned($now);
		$this->requests->update($approverRequest);

		$this->approvalNotifier->notify($file);
	}

	private function drainQueuedDeliveries(): void {
		$afterId = 0;
		while (($batch = $this->deliveries->findDue(50, $afterId)) !== []) {
			foreach ($batch as $delivery) {
				$afterId = $delivery->getId();
				$this->processor->process($delivery->getId());
				$this->jobs->remove(DeliverNotification::class, ['id' => $delivery->getId()]);
			}
		}
	}

	/**
	 * @return list<INotification>
	 */
	private function deliveredSubmissionInApp(): array {
		return array_values(array_filter(
			$this->deliveredInAppNotifications,
			static fn (INotification $n): bool => $n->getSubject() === IdDocEvent::Submitted->notificationSubject(),
		));
	}

	/**
	 * @return list<NotificationDelivery>
	 */
	private function findSubmissionDeliveries(): array {
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('id')
			->from('libresign_notification_delivery')
			->where($qb->expr()->eq('event_type', $qb->createNamedParameter(IdDocEvent::Submitted->value)))
			->orderBy('id', \SortDirection::Ascending)
			->executeQuery()
			->fetchAllAssociative();
		return array_map(
			fn (array $row): NotificationDelivery => $this->deliveries->findById((int)$row['id']),
			$rows,
		);
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 */
	private function insertFile(string $ownerUid, string $name, ?array $metadata = null): File {
		$seq = ++$this->sequence;
		$file = new File();
		$file->setNodeId(970000 + $seq);
		$file->setUserId($ownerUid);
		$file->setUuid(sprintf('c0000000-0000-4000-8000-%012d', $seq));
		$file->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$file->setName($name);
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		if ($metadata !== null) {
			$file->setMetadata($metadata);
		}
		$created = $this->files->insert($file);
		$this->createdFiles[] = $created;
		return $created;
	}

	private function insertSignRequest(int $fileId, string $displayName): SignRequest {
		$seq = ++$this->sequence;
		$request = new SignRequest();
		$request->setFileId($fileId);
		$request->setDisplayName($displayName);
		$request->setUuid(sprintf('d0000000-0000-4000-8000-%012d', $seq));
		$request->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$created = $this->requests->insert($request);
		$this->createdRequests[] = $created;
		return $created;
	}

	private function removeQueuedNotificationJobs(): void {
		$qb = $this->db->getQueryBuilder();
		$rows = $qb->select('id')
			->from('libresign_notification_delivery')
			->executeQuery()
			->fetchAllAssociative();
		foreach ($rows as $row) {
			$this->jobs->remove(DeliverNotification::class, ['id' => (int)$row['id']]);
		}
	}

	private function cleanNotificationTables(): void {
		$this->db->getQueryBuilder()->delete('libresign_notification_attempt')->executeStatement();
		$this->db->getQueryBuilder()->delete('libresign_notification_delivery')->executeStatement();
	}
}
