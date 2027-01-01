<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Policy\Provider\ExpirationRules\FilePolicy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An external signer opens, two hours later, a request whose requester belongs
 * to a group with its own maximum validity.
 */
#[Group('DB')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ExpirationRulesFilePolicyApplierTest extends TestCase {
	private const string KEY = ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY;
	private const int NO_LIMIT = 0;
	private const int ONE_HOUR = 3600;
	private const int ONE_DAY = 86400;

	private IUser $requester;
	private string $group;

	public function setUp(): void {
		parent::setUp();
		$this->group = self::getUniqueID('maximum-validity-group-');
		$this->requester = $this->createAccount(self::getUniqueID('maximum-validity-requester-'), 'Requester-Pass-2026!', $this->group);
	}

	public function tearDown(): void {
		try {
			Server::get(PolicySource::class)->clearGroupPolicy(self::KEY, $this->group);
			Server::get(IGroupManager::class)->get($this->group)?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @return array<string, array{0: ?int, 1: int, 2: ?int, 3: int, 4: bool}> */
	public static function policyChangesAfterSending(): array {
		return [
			'group limit removed' => [self::ONE_HOUR, self::NO_LIMIT, self::NO_LIMIT, self::NO_LIMIT, true],
			'group limit extended' => [self::ONE_HOUR, self::NO_LIMIT, self::ONE_DAY, self::NO_LIMIT, true],
			'group limit shortened' => [self::ONE_DAY, self::NO_LIMIT, self::ONE_HOUR, self::NO_LIMIT, false],
			'group limit added' => [self::NO_LIMIT, self::NO_LIMIT, self::ONE_HOUR, self::NO_LIMIT, false],
			'system limit removed' => [null, self::ONE_HOUR, null, self::NO_LIMIT, true],
			'system limit added' => [null, self::NO_LIMIT, null, self::ONE_HOUR, false],
		];
	}

	#[DataProvider('policyChangesAfterSending')]
	public function testASentRequestKeepsTheMaximumValidityItWasSentWith(
		?int $groupLimit,
		int $systemLimit,
		?int $laterGroupLimit,
		int $laterSystemLimit,
		bool $expired,
	): void {
		$this->setLimits($groupLimit, $systemLimit);
		$file = $this->request(FileStatus::ABLE_TO_SIGN);
		$this->setLimits($laterGroupLimit, $laterSystemLimit);

		$this->assertSame($expired, $this->isExpiredTwoHoursLater($file));
	}

	/** @return array<string, array{0: ?int, 1: int, 2: bool}> */
	public static function limitsForALegacyRequest(): array {
		return [
			'only the requester group has a limit' => [self::ONE_HOUR, self::NO_LIMIT, true],
			'the requester group removes the system limit' => [self::NO_LIMIT, self::ONE_HOUR, false],
			'the requester group has no rule' => [null, self::ONE_HOUR, true],
		];
	}

	/** The signer has no account, so the limit cannot come from whoever opens the link. */
	#[DataProvider('limitsForALegacyRequest')]
	public function testARequestSentBeforeTheValueWasStoredFollowsThePolicyOfTheRequester(?int $groupLimit, int $systemLimit, bool $expired): void {
		$this->setLimits($groupLimit, $systemLimit);
		$file = $this->request(FileStatus::ABLE_TO_SIGN);
		$metadata = $file->getMetadata();
		unset($metadata['policy_snapshot'][self::KEY]);
		$file->setMetadata($metadata);
		Server::get(FileMapper::class)->update($file);

		$this->assertSame($expired, $this->isExpiredTwoHoursLater($file));
	}

	public function testADraftFollowsTheCurrentLimitOfTheRequester(): void {
		$this->setLimits(self::ONE_DAY, self::NO_LIMIT);
		$file = $this->request(FileStatus::DRAFT);
		$this->setLimits(self::ONE_HOUR, self::NO_LIMIT);

		$this->assertTrue($this->isExpiredTwoHoursLater($file));
	}

	public function testAnEnvelopeSentAtCreationKeepsItsLimit(): void {
		$this->setLimits(self::ONE_HOUR, self::NO_LIMIT);
		$envelope = $this->requestEnvelope(FileStatus::ABLE_TO_SIGN);
		$this->setLimits(self::NO_LIMIT, self::NO_LIMIT);

		$this->assertEnvelopeExpiration(true, $envelope);
	}

	public function testAnEnvelopeSentLaterKeepsTheLimitOfWhenItWasSent(): void {
		$this->setLimits(self::ONE_HOUR, self::NO_LIMIT);
		$envelope = $this->requestEnvelope(FileStatus::DRAFT);
		$this->setLimits(self::ONE_DAY, self::NO_LIMIT);
		Server::get(RequestSignatureService::class)->save([
			'uuid' => $envelope->getUuid(),
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'userManager' => $this->requester,
			'signers' => $this->signers(),
		]);
		$this->setLimits(self::ONE_HOUR, self::NO_LIMIT);

		$this->assertEnvelopeExpiration(false, $envelope);
	}

	private function setLimits(?int $group, int $system): void {
		$policies = Server::get(PolicySource::class);
		$policies->saveSystemPolicy(self::KEY, $system, true);
		if ($group === null) {
			$policies->clearGroupPolicy(self::KEY, $this->group);
			return;
		}
		$policies->saveGroupPolicy(self::KEY, $this->group, $group, false, true);
	}

	private function request(FileStatus $status): File {
		Server::get(IUserSession::class)->setUser($this->requester);
		return Server::get(RequestSignatureService::class)->save([
			'name' => 'contract',
			'file' => ['base64' => $this->pdf()],
			'userManager' => $this->requester,
			'status' => $status->value,
			'signers' => $this->signers(),
		]);
	}

	private function requestEnvelope(FileStatus $status): File {
		Server::get(IUserSession::class)->setUser($this->requester);
		return Server::get(RequestSignatureService::class)->saveEnvelope([
			'name' => 'Contracts',
			'userManager' => $this->requester,
			'files' => [
				['name' => 'first.pdf', 'file' => ['base64' => $this->pdf()]],
				['name' => 'second.pdf', 'file' => ['base64' => $this->pdf()]],
			],
			'status' => $status->value,
			'signers' => $this->signers(),
		])['envelope'];
	}

	private function pdf(): string {
		return base64_encode((string)file_get_contents(__DIR__ . '/../../../../../../fixtures/pdfs/small_valid.pdf'));
	}

	/** @return list<array<string, mixed>> */
	private function signers(): array {
		return [[
			'displayName' => 'External signer',
			'identifyMethods' => [['method' => 'email', 'value' => 'external.signer@example.test']],
		]];
	}

	private function assertEnvelopeExpiration(bool $expired, File $envelope): void {
		$documents = Server::get(FileMapper::class)->getChildrenFiles($envelope->getId());
		$this->assertCount(2, $documents);
		foreach ([$envelope, ...$documents] as $file) {
			$this->assertSame($expired, $this->isExpiredTwoHoursLater($file), $file->getName());
		}
	}

	private function isExpiredTwoHoursLater(File $file): bool {
		$signRequests = Server::get(SignRequestMapper::class);
		[$signRequest] = $signRequests->getByFileId($file->getId());

		// The signer has no account: nobody is logged in.
		Server::get(IUserSession::class)->setUser(null);
		$email = Server::get(IdentifyMethodService::class)->getIdentifyMethodsFromSignRequestId($signRequest->getId())['email'][0];
		// Accepted now, so only the time that passes can make it refused.
		$email->validateToRenew();

		$signRequest->setCreatedAt(new \DateTime('-2 hours'));
		$signRequests->update($signRequest);
		try {
			$email->validateToRenew();
			return false;
		} catch (LibresignException $e) {
			$this->assertSame(JSActions::ACTION_DO_NOTHING, json_decode($e->getMessage(), true)['action'] ?? null, $e->getMessage());
			return true;
		}
	}
}
