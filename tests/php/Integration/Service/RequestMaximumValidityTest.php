<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\FilePolicyApplier;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use Sabre\DAV\UUIDUtil;

/**
 * An external signer opens a request its requester's group limits to one hour.
 *
 * @group DB
 */
final class RequestMaximumValidityTest extends TestCase {
	private const KEY = ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY;
	private const GROUP = 'maximum-validity-finance';

	private PolicySource $policies;
	private IUser $requester;

	public function setUp(): void {
		parent::setUp();
		$this->policies = Server::get(PolicySource::class);
		$this->requester = $this->createAccount('maximum-validity-requester', 'Requester-Pass-2026!', self::GROUP);
		// The signer has no account: nobody is logged in.
		Server::get(IUserSession::class)->setUser(null);
		$this->policies->saveSystemPolicy(self::KEY, 0, true);
		$this->policies->saveGroupPolicy(self::KEY, self::GROUP, 3600, false, true);
	}

	public function tearDown(): void {
		try {
			$this->policies->clearGroupPolicy(self::KEY, self::GROUP);
			$this->policies->clearSystemPolicy(self::KEY);
		} finally {
			parent::tearDown();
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

	public function testARequestSentBeforeTheValueWasStoredUsesTheRequestersCurrentPolicy(): void {
		$signRequest = $this->sendRequestTwoHoursAgo(storeItsPolicies: false);

		$this->assertSame('This signing request has expired and can no longer be used.', $this->openAsTheSigner($signRequest));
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
