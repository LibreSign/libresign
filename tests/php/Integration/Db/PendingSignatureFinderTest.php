<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Db;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\PendingSignature;
use OCA\Libresign\Db\PendingSignatureFinder;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdentifyMethod\AccountResolver;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
final class PendingSignatureFinderTest extends \OCA\Libresign\Tests\Integration\TestCase {
	private const array ME = ['who' => 'alice'];
	private const array OTHER = ['who' => 'bob'];

	private IUser $alice;
	private IUserManager&Stub $userManager;
	private PendingSignatureFinder $finder;
	/** @var list<File> */
	private array $files = [];
	/** @var list<SignRequest> */
	private array $signRequests = [];

	public function setUp(): void {
		parent::setUp();
		$this->alice = $this->createStub(IUser::class);
		$this->alice->method('getUID')->willReturn('alice');
		$this->alice->method('getEMailAddress')->willReturn('alice@example.test');
		$this->alice->method('getSystemEMailAddress')->willReturn('alice@system.test');
		$this->userManager = $this->createStub(IUserManager::class);
		$this->finder = new PendingSignatureFinder(Server::get(IDBConnection::class), new AccountResolver($this->userManager));
	}

	public function tearDown(): void {
		foreach ($this->signRequests as $signRequest) {
			Server::get(IdentifyMethodMapper::class)->deleteBySignRequestId($signRequest->getId());
			Server::get(SignRequestMapper::class)->delete($signRequest);
		}
		foreach ($this->files as $file) {
			Server::get(FileMapper::class)->delete($file);
		}
		parent::tearDown();
	}

	/**
	 * @param list<array{who: string, value?: string, methods?: list<string>, order?: int, role?: ParticipantRole, status?: SignRequestStatus}> $signers
	 * @param list<int> $expected positions in $signers
	 */
	#[DataProvider('provideDocuments')]
	public function testFindsOnlyWhatTheAccountCanSignNow(array $signers, array $expected, SignatureFlow $flow = SignatureFlow::PARALLEL, FileStatus $status = FileStatus::ABLE_TO_SIGN, string $owner = 'bob'): void {
		$uuids = $this->insertDocument($signers, $flow, $status, $owner);

		$this->assertSame(
			array_map(static fn (int $position): string => $uuids[$position], $expected),
			$this->uuids($this->finder->findForUser($this->alice, 10)),
		);
	}

	public static function provideDocuments(): array {
		$ordered = SignatureFlow::ORDERED_NUMERIC;
		$second = self::ME + ['order' => 2];
		return [
			'mine, not the one of another participant' => [[self::OTHER, self::ME], [1]],
			'only requested by me' => [[self::OTHER], [], SignatureFlow::PARALLEL, FileStatus::ABLE_TO_SIGN, 'alice'],
			'identified by email' => [[self::ME + ['methods' => ['email']]], [0]],
			'identified by account and email appears once' => [[self::ME + ['methods' => ['account', 'email']]], [0]],
			'two requests with the same identity' => [[self::ME, self::ME], [0, 1]],
			'partially signed document' => [[self::ME], [0], SignatureFlow::PARALLEL, FileStatus::PARTIAL_SIGNED],
			'draft document' => [[self::ME], [], SignatureFlow::PARALLEL, FileStatus::DRAFT],
			'canceled document' => [[self::ME], [], SignatureFlow::PARALLEL, FileStatus::CANCELED],
			'observer' => [[self::ME + ['role' => ParticipantRole::OBSERVER]], []],
			'draft request' => [[self::ME + ['status' => SignRequestStatus::DRAFT]], []],
			'already signed' => [[self::ME + ['status' => SignRequestStatus::SIGNED]], []],
			'rejected by me' => [[self::ME + ['status' => SignRequestStatus::REJECTED]], []],
			'parallel ignores the order' => [[self::OTHER, $second], [1]],
			'not my turn yet' => [[self::OTHER, $second], [], $ordered],
			'same turn as another signer' => [[self::OTHER + ['order' => 2], $second], [1], $ordered],
			'previous signer signed' => [[self::OTHER + ['status' => SignRequestStatus::SIGNED], $second], [1], $ordered],
			'previous signer rejected' => [[self::OTHER + ['status' => SignRequestStatus::REJECTED], $second], [1], $ordered],
			'observer does not block' => [[self::OTHER + ['role' => ParticipantRole::OBSERVER], $second], [1], $ordered],
		];
	}

	/** @param int $accountsWithEmail how many accounts the directory finds by the email */
	#[DataProvider('provideAccountsGivenByEmail')]
	public function testFindsAnAccountGivenByItsEmail(string $email, bool $isFound, int $accountsWithEmail = 1, ?string $userIdOfAnother = null): void {
		$another = $this->createStub(IUser::class);
		$this->userManager->method('get')->willReturnCallback(static fn (string $uid): ?IUser => $uid === $userIdOfAnother ? $another : null);
		$this->userManager->method('getByEmail')->willReturn(array_slice([$this->alice, $another], 0, $accountsWithEmail));
		$this->userManager->method('search')->willReturn([]);
		$uuids = $this->insertDocument([self::ME + ['value' => $email]]);

		$this->assertSame($isFound ? $uuids : [], $this->uuids($this->finder->findForUser($this->alice, 10)));
	}

	public static function provideAccountsGivenByEmail(): array {
		return [
			'my email' => ['alice@example.test', true],
			'my email in another case' => ['Alice@Example.test', true],
			'my system email' => ['alice@system.test', true],
			'my email, not found in the directory' => ['alice@example.test', true, 0],
			'email of another account' => ['bob@example.test', false],
			'email shared by two accounts' => ['alice@example.test', false, 2],
			'email that is the user ID of another account' => ['alice@example.test', false, 1, 'alice@example.test'],
			'user ID of another account that differs from my email only by case' => ['Alice@Example.test', false, 1, 'Alice@Example.test'],
		];
	}

	/** @param list<string> $expected */
	#[DataProvider('provideLimits')]
	public function testReturnsTheNewestDocumentsUpToTheLimit(int $limit, array $expected): void {
		foreach (['2026-01-01' => self::ME, '2026-01-02' => self::ME, '2026-01-03' => self::OTHER] as $date => $signer) {
			$this->insertDocument([$signer], owner: 'alice', date: $date);
		}

		$dates = array_map(
			static fn (PendingSignature $pending): ?string => $pending->file->getCreatedAt()?->format('Y-m-d'),
			$this->finder->findForUser($this->alice, $limit),
		);

		$this->assertSame($expected, $dates);
	}

	public static function provideLimits(): array {
		return [
			'zero' => [0, []],
			'fewer than available' => [1, ['2026-01-02']],
			'more than available' => [10, ['2026-01-02', '2026-01-01']],
		];
	}

	/**
	 * @param list<array{who: string, value?: string, methods?: list<string>, order?: int, role?: ParticipantRole, status?: SignRequestStatus}> $signers
	 * @return list<string>
	 */
	private function insertDocument(array $signers, SignatureFlow $flow = SignatureFlow::PARALLEL, FileStatus $status = FileStatus::ABLE_TO_SIGN, string $owner = 'bob', string $date = '2026-01-01'): array {
		$file = new File();
		$file->setNodeId(random_int(100000, 999999999));
		$file->setUserId($owner);
		$file->setUuid(UUIDUtil::getUUID());
		$file->setCreatedAt(new \DateTime($date, new \DateTimeZone('UTC')));
		$file->setName('contract.pdf');
		$file->setStatus($status->value);
		$file->setSignatureFlowEnum($flow);
		$file = Server::get(FileMapper::class)->insert($file);
		$this->files[] = $file;
		return array_map(fn (array $signer): string => $this->insertSigner($file, $signer), $signers);
	}

	/** @param array{who: string, value?: string, methods?: list<string>, order?: int, role?: ParticipantRole, status?: SignRequestStatus} $signer */
	private function insertSigner(File $file, array $signer): string {
		$signRequest = new SignRequest();
		$signRequest->setUuid(UUIDUtil::getUUID());
		$signRequest->setFileId($file->getId());
		$signRequest->setDisplayName($signer['who']);
		$signRequest->setSigningOrder($signer['order'] ?? 1);
		$signRequest->setParticipantRoleEnum($signer['role'] ?? ParticipantRole::SIGNER);
		$signRequest->setStatusEnum($signer['status'] ?? SignRequestStatus::ABLE_TO_SIGN);
		$signRequest->setCreatedAt(new \DateTime('2026-01-01', new \DateTimeZone('UTC')));
		$signRequest = Server::get(SignRequestMapper::class)->insert($signRequest);
		$this->signRequests[] = $signRequest;
		foreach ($signer['methods'] ?? ['account'] as $key) {
			$method = new IdentifyMethod();
			$method->setSignRequestId($signRequest->getId());
			$method->setIdentifierKey($key);
			$method->setIdentifierValue($signer['value'] ?? ($key === 'email' ? $signer['who'] . '@example.test' : $signer['who']));
			$method->setMandatory(1);
			Server::get(IdentifyMethodMapper::class)->insert($method);
		}
		return $signRequest->getUuid();
	}

	/**
	 * @param list<PendingSignature> $pending
	 * @return list<string>
	 */
	private function uuids(array $pending): array {
		return array_map(static fn (PendingSignature $signature): string => $signature->signRequestUuid, $pending);
	}
}
