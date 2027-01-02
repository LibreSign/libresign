<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use DateTime;
use OCA\Libresign\BackgroundJob\DeliverNotification;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\NotificationDelivery;
use OCA\Libresign\Db\NotificationDeliveryMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\SignedCopyAccessDeniedException;
use OCA\Libresign\Listener\SignedCopyMailListener;
use OCA\Libresign\Service\File\FileResponseOptions;
use OCA\Libresign\Service\File\SignersLoader;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Notification\NotificationDeliveryKeyFactory;
use OCA\Libresign\Service\NotificationPreferenceResolver;
use OCA\Libresign\Service\Policy\Provider\SignedCopyMail\SignedCopyMailPolicy;
use OCA\Libresign\Service\SignedCopy\SignedCopyAccessService;
use OCA\Libresign\Service\SignedCopyMailService;
use OCA\Libresign\Service\SignerGeolocation\SignerGeolocationPolicyService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class SignedCopyIntegrationTest extends TestCase {
	private FileMapper $fileMapper;
	private SignRequestMapper $signRequestMapper;
	private IdentifyMethodMapper $identifyMethodMapper;
	private NotificationDeliveryMapper $deliveryMapper;
	private NotificationDeliveryKeyFactory $keyFactory;
	/** @var list<File> */
	private array $createdFiles = [];
	/** @var list<SignRequest> */
	private array $createdSignRequests = [];
	/** @var list<IdentifyMethod> */
	private array $createdIdentifyMethods = [];
	private ?string $previousAppEmailSetting = null;
	private bool $hadAppEmailSetting = false;
	private ?string $previousSignedCopyPolicy = null;
	private bool $hadSignedCopyPolicy = false;

	public function setUp(): void {
		parent::setUp();
		$this->fileMapper = Server::get(FileMapper::class);
		$this->signRequestMapper = Server::get(SignRequestMapper::class);
		$this->identifyMethodMapper = Server::get(IdentifyMethodMapper::class);
		$this->deliveryMapper = Server::get(NotificationDeliveryMapper::class);
		$this->keyFactory = Server::get(NotificationDeliveryKeyFactory::class);

		$appConfig = Server::get(IAppConfig::class);
		$emailKey = 'notify_email_' . SignedCopyMailService::ACTIVITY_TYPE;
		$this->hadAppEmailSetting = $appConfig->hasKey('activity', $emailKey);
		$this->previousAppEmailSetting = $this->hadAppEmailSetting
			? $appConfig->getValueString('activity', $emailKey)
			: null;

		$this->hadSignedCopyPolicy = $appConfig->hasKey('libresign', SignedCopyMailPolicy::SYSTEM_APP_CONFIG_KEY);
		$this->previousSignedCopyPolicy = $this->hadSignedCopyPolicy
			? $appConfig->getValueString('libresign', SignedCopyMailPolicy::SYSTEM_APP_CONFIG_KEY)
			: null;
	}

	public function tearDown(): void {
		$appConfig = Server::get(IAppConfig::class);
		$emailKey = 'notify_email_' . SignedCopyMailService::ACTIVITY_TYPE;
		if ($this->hadAppEmailSetting && $this->previousAppEmailSetting !== null) {
			$appConfig->setValueString('activity', $emailKey, $this->previousAppEmailSetting);
		} else {
			$appConfig->deleteKey('activity', $emailKey);
		}

		if ($this->hadSignedCopyPolicy && $this->previousSignedCopyPolicy !== null) {
			$appConfig->setValueString('libresign', SignedCopyMailPolicy::SYSTEM_APP_CONFIG_KEY, $this->previousSignedCopyPolicy);
		} else {
			$appConfig->deleteKey('libresign', SignedCopyMailPolicy::SYSTEM_APP_CONFIG_KEY);
		}

		foreach ($this->createdFiles as $file) {
			if ($file->getId() === null) {
				continue;
			}
			foreach ($this->findDeliveriesForFile($file) as $delivery) {
				Server::get(IJobList::class)->remove(DeliverNotification::class, ['id' => $delivery->getId()]);
				$this->deliveryMapper->delete($delivery);
			}
		}

		foreach ($this->createdIdentifyMethods as $im) {
			try {
				$this->identifyMethodMapper->delete($im);
			} catch (\Throwable) {
			}
		}
		$this->createdIdentifyMethods = [];

		foreach ($this->createdSignRequests as $sr) {
			try {
				$this->signRequestMapper->delete($sr);
			} catch (\Throwable) {
			}
		}
		$this->createdSignRequests = [];

		foreach ($this->createdFiles as $file) {
			try {
				$this->fileMapper->delete($file);
			} catch (\Throwable) {
			}
		}
		$this->createdFiles = [];

		$this->deleteUsers();
		parent::tearDown();
	}

	public function testContainerResolvesSignedCopyServicesAndMutateMetadataPreservesConcurrentGrants(): void {
		$this->assertInstanceOf(SignedCopyMailListener::class, Server::get(SignedCopyMailListener::class));
		$accessService = Server::get(SignedCopyAccessService::class);
		$geolocationService = Server::get(SignerGeolocationPolicyService::class);

		$requester = $this->createTestUser('sc_req_' . bin2hex(random_bytes(4)), 'requester@example.com');
		$file = $this->insertSignedFile($requester->getUID());
		$staleCopy = $this->insertSignRequest($file, 'Signer One', signed: true, sendSignedCopy: false);
		$this->insertIdentifyMethod($staleCopy, IdentifyMethodService::IDENTIFY_EMAIL, 'one@example.com');

		// Issue a real grant in the database while $staleCopy holds pre-issuance metadata.
		$token = $accessService->issue($staleCopy, 15);
		$this->assertArrayNotHasKey(SignedCopyAccessService::METADATA_KEY, $staleCopy->getMetadata() ?? []);

		// Concurrent metadata mutations via mutateMetadata() and persistEffectiveRequirement() must preserve the live grant.
		$updated = $this->signRequestMapper->mutateMetadata($staleCopy, static function (array $metadata): array {
			$metadata[SignedCopyMailService::METADATA_KEY] = true;
			return $metadata;
		});
		$staleCopy->setMetadata($updated->getMetadata());
		$geolocationService->persistEffectiveRequirement($staleCopy, $file, false);

		$reloaded = $this->signRequestMapper->getByIdUncached($staleCopy->getId());
		$this->assertTrue($reloaded->getMetadata()[SignedCopyMailService::METADATA_KEY] ?? false);
		$this->assertSame('disabled', $reloaded->getMetadata()[SignerGeolocationPolicyService::METADATA_REQUIREMENT_KEY] ?? null);

		// Issued token still resolves and revocation afterwards denies access.
		$grant = $accessService->resolve($token);
		$this->assertSame($file->getId(), $grant->document->getId());

		$accessService->revoke($reloaded);
		$this->expectException(SignedCopyAccessDeniedException::class);
		$accessService->resolve($token);
	}

	public function testSignersLoaderReloadExposesChoiceToRequesterAndMailServiceHonorsXmppAndEmailOptOut(): void {
		$requester = $this->createTestUser('sc_owner_' . bin2hex(random_bytes(4)), 'owner@example.com');
		$optedOutUser = $this->createTestUser('sc_optout_' . bin2hex(random_bytes(4)), 'optedout@example.com');
		Server::get(IUserConfig::class)->setValueString(
			$optedOutUser->getUID(),
			'activity',
			'notify_email_' . SignedCopyMailService::ACTIVITY_TYPE,
			'0',
		);
		$this->assertTrue(
			Server::get(NotificationPreferenceResolver::class)->isEmailNotificationDisabled(
				$optedOutUser->getUID(),
				SignedCopyMailService::ACTIVITY_TYPE,
				true,
			),
		);

		$this->mockConfig([
			'libresign' => [
				SignedCopyMailPolicy::SYSTEM_APP_CONFIG_KEY => '{"enabled":true,"link_validity_days":15}',
			],
		]);

		$file = $this->insertSignedFile($requester->getUID());

		// 1) Opted-out Nextcloud account holder invited ONLY by email.
		$emailOnlyAccountSr = $this->insertSignRequest($file, 'Opted Out Email Signer', signed: true, sendSignedCopy: true);
		$this->insertIdentifyMethod($emailOnlyAccountSr, IdentifyMethodService::IDENTIFY_EMAIL, 'optedout@example.com');

		// 2) XMPP signer whose JID looks like an email address.
		$xmppSr = $this->insertSignRequest($file, 'XMPP Signer', signed: true, sendSignedCopy: true);
		$this->insertIdentifyMethod($xmppSr, IdentifyMethodService::IDENTIFY_XMPP, 'ana@xmpp.example.com');

		// 3) Eligible external email signer.
		$externalSr = $this->insertSignRequest($file, 'External Signer', signed: true, sendSignedCopy: true);
		$this->insertIdentifyMethod($externalSr, IdentifyMethodService::IDENTIFY_EMAIL, 'external@example.com');

		// Reload presentation check via SignersLoader: requester sees sendSignedCopy, other account does not.
		$loader = Server::get(SignersLoader::class);
		$loader->reset();
		$requesterOptions = new FileResponseOptions();
		$requesterOptions->setMe($requester);
		$requesterView = new \stdClass();
		$loader->loadLibreSignSigners($file, $requesterView, $requesterOptions);
		$this->assertCount(3, $requesterView->signers);
		foreach ($requesterView->signers as $presented) {
			$this->assertTrue($presented->sendSignedCopy ?? false);
		}

		$loader->reset();
		$otherOptions = new FileResponseOptions();
		$otherOptions->setMe($optedOutUser);
		$otherView = new \stdClass();
		$loader->loadLibreSignSigners($file, $otherView, $otherOptions);
		foreach ($otherView->signers as $presented) {
			$this->assertObjectNotHasProperty('sendSignedCopy', $presented);
		}

		// Queueing must queue ONLY the eligible external email signer (1 delivery), skipping XMPP and opted-out email-invited user.
		$queued = Server::get(SignedCopyMailService::class)->queue($file);
		$this->assertSame(1, $queued);

		$deliveries = $this->findDeliveriesForFile($file);
		$this->assertCount(1, $deliveries);
		$this->assertSame($externalSr->getId(), $deliveries[0]->getSignRequestId());
	}

	/** @return list<NotificationDelivery> */
	private function findDeliveriesForFile(File $file): array {
		$found = [];
		foreach ($this->createdSignRequests as $sr) {
			if ($sr->getFileId() !== $file->getId()) {
				continue;
			}
			$correlation = $this->keyFactory->correlationId(
				SignedCopyMailService::EVENT_TYPE . ':' . $file->getUuid(),
				SignedCopyMailService::EVENT_TYPE,
				$file->getId(),
				$sr->getId(),
			);
			foreach ($this->deliveryMapper->findForEvent($correlation) as $delivery) {
				$found[] = $delivery;
			}
		}
		return $found;
	}

	private function createTestUser(string $uid, string $email): IUser {
		$user = $this->createAccount($uid, 'TestPass_' . bin2hex(random_bytes(8)) . '!');
		$this->assertInstanceOf(IUser::class, $user);
		$user->setEMailAddress($email);
		return $user;
	}

	private function insertSignedFile(string $userId): File {
		$file = new File();
		$file->setUuid('file-' . bin2hex(random_bytes(8)));
		$file->setName('integration-contract.pdf');
		$file->setUserId($userId);
		$file->setNodeTypeEnum(NodeType::FILE);
		$file->setSignedNodeId(999);
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		$persisted = $this->fileMapper->insert($file);
		$this->createdFiles[] = $persisted;
		return $persisted;
	}

	private function insertSignRequest(File $file, string $displayName, bool $signed, bool $sendSignedCopy): SignRequest {
		$sr = new SignRequest();
		$sr->setFileId($file->getId());
		$sr->setUuid('sr-' . bin2hex(random_bytes(8)));
		$sr->setDisplayName($displayName);
		$sr->setParticipantRole('signer');
		$sr->setStatus(SignRequestStatus::SIGNED->value);
		$sr->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		if ($signed) {
			$sr->setSigned(new DateTime('2026-01-02T00:00:00Z'));
		}
		if ($sendSignedCopy) {
			$sr->setMetadata([SignedCopyMailService::METADATA_KEY => true]);
		}
		$persisted = $this->signRequestMapper->insert($sr);
		$this->createdSignRequests[] = $persisted;
		return $persisted;
	}

	private function insertIdentifyMethod(SignRequest $sr, string $key, string $value): IdentifyMethod {
		$im = new IdentifyMethod();
		$im->setSignRequestId($sr->getId());
		$im->setIdentifierKey($key);
		$im->setIdentifierValue($value);
		$im->setMandatory(1);
		$persisted = $this->identifyMethodMapper->insert($im);
		$this->createdIdentifyMethods[] = $persisted;
		return $persisted;
	}
}
