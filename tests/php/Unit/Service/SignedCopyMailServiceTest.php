<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Notification\MailChannel;
use OCA\Libresign\Service\Notification\MailPayload;
use OCA\Libresign\Service\Notification\NotificationDeliveryKeyFactory;
use OCA\Libresign\Service\Notification\NotificationDeliveryRegistrar;
use OCA\Libresign\Service\Notification\NotificationEnvelopeCodec;
use OCA\Libresign\Service\NotificationPreferenceResolver;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\SignedCopy\SignedCopyLinkService;
use OCA\Libresign\Service\SignedCopyMailService;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;

final class SignedCopyMailServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private FileMapper&Stub $fileMapper;
	private SignRequestMapper&Stub $signRequestMapper;
	private IdentifyMethodMapper&Stub $identifyMethodMapper;
	private IUserManager&Stub $userManager;
	private PolicyService&Stub $policyService;
	private NotificationPreferenceResolver&Stub $preferences;
	private LoggerInterface&Stub $logger;
	/** @var array<string, true> */
	private array $failRegistrationRecipients = [];
	/** @var array<int, true> */
	private array $failIdentifyLookupSignRequestIds = [];
	private NotificationEnvelopeCodec $codec;
	private NotificationDeliveryRegistrar $registrar;
	/** @var array<int, list<IdentifyMethod>> */
	private array $identifyMethods = [];
	/** @var array<int, SignRequest[]> */
	private array $signRequests = [];
	/** @var array<string, NotificationDelivery> Stored deliveries by event key, like the unique index. */
	private array $deliveries = [];
	/** @var list<array{delivery: NotificationDelivery, message: string}> */
	private array $registered = [];
	/** @var list<int> */
	private array $queuedJobs = [];

	public function setUp(): void {
		parent::setUp();
		$this->fileMapper = $this->createStub(FileMapper::class);
		$this->signRequestMapper = $this->createStub(SignRequestMapper::class);
		$this->identifyMethodMapper = $this->createStub(IdentifyMethodMapper::class);
		$this->userManager = $this->createStub(IUserManager::class);
		$this->policyService = $this->createStub(PolicyService::class);
		$this->preferences = $this->createStub(NotificationPreferenceResolver::class);
		$this->logger = $this->createStub(LoggerInterface::class);
		$this->failRegistrationRecipients = [];
		$this->failIdentifyLookupSignRequestIds = [];

		$this->signRequestMapper->method('getByFileId')
			->willReturnCallback(fn (int $fileId): array => $this->signRequests[$fileId] ?? []);
		$this->identifyMethodMapper->method('getIdentifyMethodsFromSignRequestId')
			->willReturnCallback(function (int $id): array {
				if (isset($this->failIdentifyLookupSignRequestIds[$id])) {
					throw new \RuntimeException('simulated recipient resolution error');
				}
				return $this->identifyMethods[$id] ?? [];
			});

		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $value): string => 'sealed:' . base64_encode($value));
		$crypto->method('decrypt')->willReturnCallback(static fn (string $value): string => (string)base64_decode(substr($value, 7)));
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('test-secret');
		$deliveryMapper = $this->createStub(NotificationDeliveryMapper::class);
		$deliveryMapper->method('register')->willReturnCallback($this->registerDelivery(...));
		$this->codec = new NotificationEnvelopeCodec($crypto, $this->createStub(IManager::class));
		$this->registrar = new NotificationDeliveryRegistrar(
			$deliveryMapper,
			new NotificationDeliveryKeyFactory($config),
			$crypto,
			$this->createStub(IDBConnection::class),
		);
	}

	private function getService(?LoggerInterface $logger = null, ?NotificationPreferenceResolver $preferences = null): SignedCopyMailService {
		$jobList = $this->createStub(IJobList::class);
		$jobList->method('has')
			->willReturnCallback(fn (string $job, array $argument): bool => in_array($argument['id'], $this->queuedJobs, true));
		$jobList->method('add')
			->willReturnCallback(function (string $job, array $argument): void {
				$this->assertSame(DeliverNotification::class, $job);
				$this->queuedJobs[] = $argument['id'];
			});
		return new SignedCopyMailService(
			$this->fileMapper,
			$this->signRequestMapper,
			$this->identifyMethodMapper,
			$this->userManager,
			$preferences ?? $this->preferences,
			$this->policyService,
			$this->registrar,
			$this->codec,
			new MailChannel($this->createStub(MailService::class), $this->createStub(SignedCopyLinkService::class)),
			$jobList,
			$logger ?? $this->logger,
		);
	}

	public function testQueuesNothingWhenPolicyIsDisabled(): void {
		$this->mockPolicy(['enabled' => false]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'signer@example.com', true);

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testQueuesNothingWhenRequestIsNotSigned(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testQueuesOneDeliveryPerChosenSigner(): void {
		$this->mockPolicy(['enabled' => true, 'link_validity_days' => 7]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'chosen@example.com', true, 'Chosen');
		$this->addSigner(1, 11, 'email', 'other@example.com', false);

		$this->assertSame(1, $this->getService()->queue($file));

		$this->assertSame([
			['chosen@example.com', 'Chosen', 10, [10], 7],
		], $this->registeredSummary());
		foreach ($this->registered as $entry) {
			$this->assertSame('signed_copy', $entry['delivery']->getEventType());
			$this->assertSame('mail', $entry['delivery']->getChannel());
			$this->assertSame(1, $entry['delivery']->getFileId());
		}
		$this->assertSame([1], $this->queuedJobs);
	}

	public function testNoArchiveRecipientIsQueued(): void {
		// The removed archive_addresses setting must not mail anybody.
		$this->mockPolicy(['enabled' => true, 'archive_addresses' => ['archive@example.com']]);
		$file = $this->newFile(1, 'contract.pdf');

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testSecondCompletionOfTheSameRequestQueuesNothing(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'chosen@example.com', true);

		$this->assertSame(1, $this->getService()->queue($file));
		// The first mail was sent before the event fired again.
		foreach ($this->deliveries as $delivery) {
			$delivery->setState(NotificationDeliveryState::ACCEPTED->value);
		}

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertCount(1, $this->deliveries);
		$this->assertCount(1, $this->queuedJobs);
	}

	public function testRepeatedQueueDoesNotDuplicateAPendingJob(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'chosen@example.com', true);

		$this->getService()->queue($file);
		$this->assertSame(0, $this->getService()->queue($file));

		$this->assertSame([1], $this->queuedJobs);
	}

	public function testResolvesAccountSignerEmail(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'account', 'jane', true, 'Jane');
		$user = $this->accountUser('jane', 'jane@example.com');
		$this->userManager->method('get')->willReturnCallback(static fn (string $uid): ?IUser => $uid === 'jane' ? $user : null);
		$preferences = $this->createMock(NotificationPreferenceResolver::class);
		$preferences->expects($this->once())
			->method('isEmailNotificationDisabled')
			->with('jane', SignedCopyMailService::ACTIVITY_TYPE, true)
			->willReturn(false);

		$this->getService(preferences: $preferences)->queue($file);

		$this->assertSame([['jane@example.com', 'Jane', 10, [10], 30]], $this->registeredSummary());
	}

	public function testAccountHolderWhoDisabledTheNotificationIsSkipped(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'account', 'jane', true, 'Jane');
		$this->addSigner(1, 11, 'email', 'external@example.com', true, 'External');
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'jane' ? $this->accountUser('jane', 'jane@example.com') : null);
		$this->preferences->method('isEmailNotificationDisabled')
			->willReturnCallback(static fn (string $uid): bool => $uid === 'jane');

		$this->assertSame(1, $this->getService()->queue($file));

		// An external signer has no account preference to respect.
		$this->assertSame([['external@example.com', 'External', 11, [11], 30]], $this->registeredSummary());
	}

	public function testEnvelopeRecipientOnlyReceivesTheirOwnDocuments(): void {
		$this->mockPolicy(['enabled' => true]);
		$envelope = $this->newFile(1, 'Envelope');
		$envelope->setNodeTypeEnum(NodeType::ENVELOPE);
		$first = $this->newFile(2, 'first.pdf', 1);
		$second = $this->newFile(3, 'second.pdf', 1);
		$this->addSigner(2, 20, 'email', 'both@example.com', true, 'Both');
		$this->addSigner(3, 30, 'email', 'BOTH@example.com', true, 'Both');
		$this->addSigner(2, 21, 'email', 'first-only@example.com', true, 'First');
		// Same person, but not part of the second document: no link for it.
		$this->addSigner(3, 31, 'email', 'first-only@example.com', false, 'First');
		// Only on the second document.
		$this->addSigner(3, 32, 'email', 'second-only@example.com', true, 'Second');
		$this->fileMapper->method('getChildrenFiles')->willReturn([$first, $second]);

		$this->assertSame(3, $this->getService()->queue($envelope));

		$this->assertSame([
			['both@example.com', 'Both', 20, [20, 30], 30],
			['first-only@example.com', 'First', 21, [21], 30],
			['second-only@example.com', 'Second', 32, [32], 30],
		], $this->registeredSummary());
	}

	public function testEnvelopeContainerSignRequestsAreNeverUsed(): void {
		$this->mockPolicy(['enabled' => true]);
		$envelope = $this->newFile(1, 'Envelope');
		$envelope->setNodeTypeEnum(NodeType::ENVELOPE);
		$first = $this->newFile(2, 'first.pdf', 1);
		// A sign request on the container would address every document.
		$this->addSigner(1, 10, 'email', 'container@example.com', true);
		$this->fileMapper->method('getChildrenFiles')->willReturn([$first]);

		$this->assertSame(0, $this->getService()->queue($envelope));
	}

	public function testSkipsUnsignedAndDeletedAccountSigners(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'unsigned@example.com', true, signed: false);
		$this->addSigner(1, 11, 'email', 'deleted@example.com', true);
		$this->identifyMethods[11][0]->setMetadata(['deleted_account' => ['email' => 'deleted@example.com']]);

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testSkipsXmppSignerWhileQueueingEmailSigner(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'xmpp', 'ana@xmpp.example.com', true, 'Ana XMPP');

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);

		$this->addSigner(1, 11, 'email', 'ana@example.com', true, 'Ana Email');
		$this->assertSame(1, $this->getService()->queue($file));
		$this->assertSame([
			['ana@example.com', 'Ana Email', 11, [11], 30],
		], $this->registeredSummary());
	}

	public function testOptedOutAccountHolderWithBothEmailAndAccountMethodsIsSkippedRegardlessOfOrder(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'jane@example.com', true, 'Jane Email First');
		$accountFirst = new IdentifyMethod();
		$accountFirst->setIdentifierKey('account');
		$accountFirst->setIdentifierValue('jane');
		$this->identifyMethods[10][] = $accountFirst;

		$this->addSigner(1, 11, 'account', 'bob', true, 'Bob Account First');
		$emailSecond = new IdentifyMethod();
		$emailSecond->setIdentifierKey('email');
		$emailSecond->setIdentifierValue('bob@example.com');
		$this->identifyMethods[11][] = $emailSecond;

		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => match ($uid) {
			'jane' => $this->accountUser('jane', 'jane@example.com'),
			'bob' => $this->accountUser('bob', 'bob@example.com'),
			default => null,
		});
		$this->preferences->method('isEmailNotificationDisabled')->willReturn(true);

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testAccountHolderInvitedOnlyByEmailRespectsUserOptOut(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'jane@example.com', true, 'Jane');
		$jane = $this->accountUser('jane', 'jane@example.com');
		$this->userManager->method('getByEmail')
			->willReturnCallback(static fn (string $email): array => $email === 'jane@example.com' ? [$jane] : []);
		$this->preferences->method('isEmailNotificationGloballyDisabled')->willReturn(false);
		$this->preferences->method('isEmailNotificationDisabled')
			->willReturnCallback(static fn (string $uid): bool => $uid === 'jane');

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testAccountHolderInvitedOnlyByEmailSkippedWhenUserAndAdminSettingsBothOff(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'jane@example.com', true, 'Jane');
		$jane = $this->accountUser('jane', 'jane@example.com');
		$this->userManager->method('getByEmail')
			->willReturnCallback(static fn (string $email): array => $email === 'jane@example.com' ? [$jane] : []);
		$this->preferences->method('isEmailNotificationGloballyDisabled')->willReturn(true);
		$this->preferences->method('isEmailNotificationDisabled')->willReturn(true);

		$this->assertSame(0, $this->getService()->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testExternalEmailSignerRespectsAdministratorGlobalEmailSetting(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'external@example.com', true, 'External');
		$this->userManager->method('getByEmail')->willReturn([]);

		$disabledPrefs = $this->createStub(NotificationPreferenceResolver::class);
		$disabledPrefs->method('isEmailNotificationGloballyDisabled')->willReturn(true);
		$this->assertSame(0, $this->getService(preferences: $disabledPrefs)->queue($file));
		$this->assertSame([], $this->registered);

		$enabledPrefs = $this->createStub(NotificationPreferenceResolver::class);
		$enabledPrefs->method('isEmailNotificationGloballyDisabled')->willReturn(false);
		$this->assertSame(1, $this->getService(preferences: $enabledPrefs)->queue($file));
		$this->assertSame([
			['external@example.com', 'External', 10, [10], 30],
		], $this->registeredSummary());
	}

	public function testRegistrationFailureOnSecondRecipientLogsAndStillQueuesFirstAndThird(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'first@example.com', true, 'First');
		$this->addSigner(1, 11, 'email', 'second@example.com', true, 'Second');
		$this->addSigner(1, 12, 'email', 'third@example.com', true, 'Third');
		$this->failRegistrationRecipients['sealed:' . base64_encode('second@example.com')] = true;

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$this->assertSame(2, $this->getService(logger: $logger)->queue($file));
		$this->assertSame([
			['first@example.com', 'First', 10, [10], 30],
			['third@example.com', 'Third', 12, [12], 30],
		], $this->registeredSummary());
	}

	public function testQueuesAllThreeRecipientsWhenNoRegistrationErrorOccurs(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'first@example.com', true, 'First');
		$this->addSigner(1, 11, 'email', 'second@example.com', true, 'Second');
		$this->addSigner(1, 12, 'email', 'third@example.com', true, 'Third');

		$this->assertSame(3, $this->getService()->queue($file));
		$this->assertSame([
			['first@example.com', 'First', 10, [10], 30],
			['second@example.com', 'Second', 11, [11], 30],
			['third@example.com', 'Third', 12, [12], 30],
		], $this->registeredSummary());
	}

	public function testRecipientResolutionFailureOnSecondSignerLogsAndStillQueuesFirstAndThird(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'first@example.com', true, 'First');
		$this->addSigner(1, 11, 'email', 'second@example.com', true, 'Second');
		$this->addSigner(1, 12, 'email', 'third@example.com', true, 'Third');
		$this->failIdentifyLookupSignRequestIds[11] = true;

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with(
				$this->stringContains('signed copy'),
				$this->callback(static fn (array $ctx): bool => ($ctx['fileId'] ?? null) === 1
					&& ($ctx['signRequestId'] ?? null) === 11
					&& ($ctx['exception'] ?? null) instanceof \RuntimeException),
			);

		$this->assertSame(2, $this->getService(logger: $logger)->queue($file));
		$this->assertSame([
			['first@example.com', 'First', 10, [10], 30],
			['third@example.com', 'Third', 12, [12], 30],
		], $this->registeredSummary());
	}

	public function testDualEmailSignRequestWithOptedOutEmailDoesNotFallThroughToSecondAlias(): void {
		$this->mockPolicy(['enabled' => true]);
		$file = $this->newFile(1, 'contract.pdf');

		// Signer 10: opted-out Nextcloud email first, external alias second.
		$this->addSigner(1, 10, 'email', 'optedout@example.com', true, 'Jane Alias');
		$aliasSecond = new IdentifyMethod();
		$aliasSecond->setIdentifierKey('email');
		$aliasSecond->setIdentifierValue('external-alias@example.com');
		$this->identifyMethods[10][] = $aliasSecond;

		// Signer 11: external alias first, opted-out Nextcloud email second.
		$this->addSigner(1, 11, 'email', 'second-alias@example.com', true, 'Bob Alias');
		$optedOutSecond = new IdentifyMethod();
		$optedOutSecond->setIdentifierKey('email');
		$optedOutSecond->setIdentifierValue('bob-optedout@example.com');
		$this->identifyMethods[11][] = $optedOutSecond;

		$jane = $this->accountUser('jane', 'optedout@example.com');
		$bob = $this->accountUser('bob', 'bob-optedout@example.com');
		$this->userManager->method('getByEmail')
			->willReturnCallback(static fn (string $email): array => match ($email) {
				'optedout@example.com' => [$jane],
				'bob-optedout@example.com' => [$bob],
				default => [],
			});

		$preferences = $this->createMock(NotificationPreferenceResolver::class);
		$preferences->expects($this->exactly(2))
			->method('isEmailNotificationGloballyDisabled')
			->with(SignedCopyMailService::ACTIVITY_TYPE, true)
			->willReturn(false);
		$preferences->method('isEmailNotificationDisabled')
			->willReturnCallback(static fn (string $uid): bool => in_array($uid, ['jane', 'bob'], true));

		$this->assertSame(0, $this->getService(preferences: $preferences)->queue($file));
		$this->assertSame([], $this->registered);
	}

	public function testDeliveryCanBeRestoredFromTheQueue(): void {
		$this->mockPolicy(['enabled' => true, 'link_validity_days' => 14]);
		$file = $this->newFile(1, 'contract.pdf');
		$this->addSigner(1, 10, 'email', 'chosen@example.com', true);

		$this->getService()->queue($file);

		$delivery = $this->registered[0]['delivery'];
		$delivery->setMessageEnc($this->registered[0]['message']);
		$restored = $this->codec->decode($delivery);
		$this->assertSame('chosen@example.com', $restored->recipient);
		$this->assertSame('signed_copy', $restored->eventType);
		$this->assertInstanceOf(MailPayload::class, $restored->payload);
		$this->assertSame([10], $restored->payload->signRequestIds);
		$this->assertSame(14, $restored->payload->linkValidityDays);
	}

	private function accountUser(string $uid, string $email): IUser&Stub {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	/** @return list<array{string, string, ?int, list<int>, int}> */
	private function registeredSummary(): array {
		return array_map(function (array $entry): array {
			$entry['delivery']->setMessageEnc($entry['message']);
			$message = $this->codec->decode($entry['delivery']);
			$this->assertInstanceOf(MailPayload::class, $message->payload);
			return [
				$message->recipient,
				(string)$message->payload->displayName,
				$entry['delivery']->getSignRequestId(),
				$message->payload->signRequestIds,
				$message->payload->linkValidityDays,
			];
		}, $this->registered);
	}

	private function registerDelivery(
		string $eventKey,
		string $correlationId,
		string $eventType,
		string $channel,
		int $fileId,
		?int $signRequestId,
		string $ownerId,
		string $encryptedRecipient,
		?string $encryptedMessage = null,
	): NotificationDelivery {
		if (isset($this->failRegistrationRecipients[$encryptedRecipient])) {
			throw new \RuntimeException('simulated database registration error');
		}
		if (isset($this->deliveries[$eventKey])) {
			return $this->deliveries[$eventKey];
		}
		$delivery = new NotificationDelivery();
		$delivery->setId(count($this->deliveries) + 1);
		$delivery->setEventKey($eventKey);
		$delivery->setEventType($eventType);
		$delivery->setChannel($channel);
		$delivery->setFileId($fileId);
		$delivery->setSignRequestId($signRequestId);
		$delivery->setRecipientEnc($encryptedRecipient);
		$delivery->setState(NotificationDeliveryState::PENDING->value);
		$this->deliveries[$eventKey] = $delivery;
		$this->registered[] = ['delivery' => $delivery, 'message' => (string)$encryptedMessage];
		return $delivery;
	}

	private function mockPolicy(array $value): void {
		$this->policyService->method('resolveForUserId')
			->willReturn((new ResolvedPolicy())->setEffectiveValue(json_encode($value)));
	}

	private function newFile(int $id, string $name, ?int $parentId = null): FileEntity {
		$file = new FileEntity();
		$file->setId($id);
		$file->setName($name);
		$file->setUuid('uuid-' . $id);
		$file->setUserId('requester');
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setNodeTypeEnum(NodeType::FILE);
		if ($parentId !== null) {
			$file->setParentFileId($parentId);
		}
		return $file;
	}

	private function addSigner(int $fileId, int $signRequestId, string $method, string $value, bool $sendSignedCopy, string $displayName = '', bool $signed = true): void {
		$signRequest = new SignRequest();
		$signRequest->setId($signRequestId);
		$signRequest->setFileId($fileId);
		$signRequest->setUuid('sign-request-' . $signRequestId);
		$signRequest->setDisplayName($displayName);
		$signRequest->setParticipantRole('signer');
		if ($signed) {
			$signRequest->setSigned(new \DateTime());
		}
		if ($sendSignedCopy) {
			$signRequest->setMetadata([SignedCopyMailService::METADATA_KEY => true]);
		}
		$this->signRequests[$fileId][] = $signRequest;

		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setIdentifierKey($method);
		$identifyMethod->setIdentifierValue($value);
		$this->identifyMethods[$signRequestId] = [$identifyMethod];
	}
}
