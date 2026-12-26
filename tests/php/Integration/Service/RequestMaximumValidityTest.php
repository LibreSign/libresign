<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\FileStatusService;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

/**
 * An external signer opens a request its requester's group limits to one hour.
 */
#[Group('DB')]
final class RequestMaximumValidityTest extends TestCase {
	private const string KEY = ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY;
	private const string GROUP = 'maximum-validity-finance';

	private PolicySource $policies;
	private IUser $requester;
	/** @var array<string, array{0: string, 1: mixed}|null> raw system entries before the test */
	private array $systemEntries = [];
	private ?PolicyLayer $groupPolicy = null;

	public function setUp(): void {
		parent::setUp();
		$this->policies = Server::get(PolicySource::class);
		$this->requester = $this->createAccount('maximum-validity-requester', 'Requester-Pass-2026!', self::GROUP);
		// The signer has no account: nobody is logged in.
		Server::get(IUserSession::class)->setUser(null);
		$this->rememberPolicies();
		$this->policies->saveSystemPolicy(self::KEY, 0, true);
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 3600, false, true);
	}

	public function tearDown(): void {
		try {
			$this->restorePolicies();
		} finally {
			parent::tearDown();
		}
	}

	/** Policy values are app config, which the database cleanup does not restore. */
	private function rememberPolicies(): void {
		$appConfig = Server::get(IAppConfig::class);
		foreach ([self::KEY, self::KEY . '.allow_child_override'] as $key) {
			if (!$appConfig->hasKey(Application::APP_ID, $key)) {
				$this->systemEntries[$key] = null;
				continue;
			}
			$this->systemEntries[$key] = $appConfig->getValueType(Application::APP_ID, $key) === IAppConfig::VALUE_INT
				? ['int', $appConfig->getValueInt(Application::APP_ID, $key)]
				: ['string', $appConfig->getValueString(Application::APP_ID, $key)];
		}
		$this->groupPolicy = $this->policies->loadGroupPolicyConfig(self::KEY, self::GROUP);
	}

	private function restorePolicies(): void {
		if (!$this->groupPolicy instanceof PolicyLayer) {
			$this->policies->clearGroupPolicy(self::KEY, self::GROUP);
		} else {
			$this->policies->saveGroupPolicy(self::KEY, self::GROUP, $this->groupPolicy->getValue(), $this->groupPolicy->isAllowChildOverride(), $this->groupPolicy->isCreatedBySystemAdmin());
		}
		$appConfig = Server::get(IAppConfig::class);
		foreach ($this->systemEntries as $key => $entry) {
			$appConfig->deleteKey(Application::APP_ID, $key);
			if ($entry === null) {
				continue;
			}
			if ($entry[0] === 'int') {
				$appConfig->setValueInt(Application::APP_ID, $key, (int)$entry[1]);
			} else {
				$appConfig->setValueString(Application::APP_ID, $key, (string)$entry[1]);
			}
		}
	}

	public function testASentRequestExpiresAfterTheRequestersMaximumValidityEvenIfThePolicyChanges(): void {
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: true);
		// The group lifts the limit after the request was sent.
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 0, false, true);

		$this->assertSame('This signing request has expired and can no longer be used.', $this->openAsTheSigner($signRequest));
	}

	public function testARequestSentWithoutALimitDoesNotExpireWhenALimitIsAddedLater(): void {
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 0, false, true);
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: true);
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 3600, false, true);

		$this->assertNull($this->openAsTheSigner($signRequest));
	}

	public function testLegacyRequestKeepsTheExternalSignersUnlimitedRuntimePolicy(): void {
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: false);
		$this->assertNull($this->openAsTheSigner($signRequest));
	}

	public function testLegacyRequestUsesTheSystemLimitEvenWhenTheRequesterHasNoLimit(): void {
		$this->policies->saveSystemPolicy(self::KEY, 3600, true);
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 0, false, true);
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: false);

		$this->assertSame('This signing request has expired and can no longer be used.', $this->openAsTheSigner($signRequest));
	}

	public function testStoredSystemLimitSurvivesItsRemoval(): void {
		$this->policies->clearGroupPolicy(self::KEY, self::GROUP);
		$this->policies->saveSystemPolicy(self::KEY, 3600, true);
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: true);
		$this->policies->saveSystemPolicy(self::KEY, 0, true);
		$this->assertSame('This signing request has expired and can no longer be used.', $this->openAsTheSigner($signRequest));
	}

	public function testEnvelopeSentAtCreationStoresTheRequesterLimit(): void {
		Server::get(IUserSession::class)->setUser($this->requester);
		$pdf = base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'));
		$result = Server::get(RequestSignatureService::class)->saveEnvelope([
			'name' => 'Contracts',
			'userManager' => $this->requester,
			'files' => [
				['name' => 'first.pdf', 'file' => ['base64' => $pdf]],
				['name' => 'second.pdf', 'file' => ['base64' => $pdf]],
			],
			'status' => FileStatus::ABLE_TO_SIGN->value,
		]);

		$stored = Server::get(FileMapper::class)->getByIdForUpdate($result['envelope']->getId());
		$this->assertSame(3600, $stored->getMetadata()['policy_snapshot'][self::KEY]['effectiveValue'] ?? null);
	}

	public function testAnEnvelopeKeepsTheValueItWasSentWithWhicheverDocumentIsSentFirst(): void {
		$files = Server::get(FileMapper::class);
		$envelope = $this->createDraft('envelope', null);
		$first = $this->createDraft('file', $envelope->getId());
		$second = $this->createDraft('file', $envelope->getId());
		// The requester's limit grows to a day before the second document is sent on its own.
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 86400, false, true);
		Server::get(FilePolicyApplier::class)->syncCoreFlowPolicies($second, []);
		Server::get(FileStatusService::class)->updateFileStatusIfUpgrade($second, FileStatus::ABLE_TO_SIGN->value);
		$this->assertSame(FileStatus::ABLE_TO_SIGN->value, $files->getById($envelope->getId())->getStatus());

		$signerOfTheFirst = $this->addSignerTwoHoursAgo($first);
		$this->assertNull($this->openAsTheSigner($signerOfTheFirst), 'the envelope was sent with a day');

		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 3600, false, true);
		$this->assertNull($this->openAsTheSigner($signerOfTheFirst), 'a later policy change does not apply');
	}

	private function createDraft(string $nodeType, ?int $envelopeId): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType . '.pdf');
		$file->setUserId($this->requester->getUID());
		$file->setNodeType($nodeType);
		$file->setParentFileId($envelopeId);
		$file->setStatusEnum(FileStatus::DRAFT);
		$file->setCreatedAt(new \DateTime('-2 hours'));
		$file->setMetadata($nodeType === 'envelope' ? ['filesCount' => 2] : []);
		if ($nodeType !== 'envelope') {
			Server::get(FilePolicyApplier::class)->applyAll($file, ['userManager' => $this->requester]);
		}
		return Server::get(FileMapper::class)->insert($file);
	}

	private function addSignerTwoHoursAgo(File $file): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setUuid(UUIDUtil::getUUID());
		$signRequest->setFileId($file->getId());
		$signRequest->setDisplayName('External signer');
		$signRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$signRequest->setCreatedAt(new \DateTime('-2 hours'));
		Server::get(SignRequestMapper::class)->insert($signRequest);

		$method = new IdentifyMethod();
		$method->setSignRequestId($signRequest->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue('external.signer@example.test');
		$method->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($method);
		return $signRequest;
	}

	private function sendRequestTwoHoursAgo(bool $storeItsPolicies): SignRequest {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('contract.pdf');
		$file->setUserId($this->requester->getUID());
		$file->setNodeType('file');
		$file->setStatusEnum(FileStatus::ABLE_TO_SIGN);
		$file->setCreatedAt(new \DateTime('-2 hours'));
		if ($storeItsPolicies) {
			Server::get(FilePolicyApplier::class)->applyAll($file, ['userManager' => $this->requester]);
		}
		Server::get(FileMapper::class)->insert($file);

		$signRequest = new SignRequest();
		$signRequest->setUuid(UUIDUtil::getUUID());
		$signRequest->setFileId($file->getId());
		$signRequest->setDisplayName('External signer');
		$signRequest->setStatusEnum(SignRequestStatus::ABLE_TO_SIGN);
		$signRequest->setCreatedAt(new \DateTime('-2 hours'));
		Server::get(SignRequestMapper::class)->insert($signRequest);

		$method = new IdentifyMethod();
		$method->setSignRequestId($signRequest->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue('external.signer@example.test');
		$method->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($method);
		return $signRequest;
	}

	/** @return string|null the error the signer gets, null when the request can still be used */
	private function openAsTheSigner(SignRequest $signRequest): ?string {
		$email = Server::get(IdentifyMethodService::class)->getIdentifyMethodsFromSignRequestId($signRequest->getId())['email'][0];
		try {
			self::invokePrivate($email, 'throwIfMaximumValidityExpired');
			return null;
		} catch (LibresignException $e) {
			return json_decode($e->getMessage(), true)['errors'][0]['message'];
		}
	}
}
