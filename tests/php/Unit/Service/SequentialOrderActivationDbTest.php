<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\SequentialSigningService;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
final class SequentialOrderActivationDbTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private SignRequestMapper $requests;
	/** @var list<File> */
	private array $files = [];

	public function setUp(): void {
		parent::setUp();
		$this->requests = Server::get(SignRequestMapper::class);
	}

	public function tearDown(): void {
		foreach ($this->files as $file) {
			foreach ($this->requests->getByFileId($file->getId()) as $request) {
				Server::get(IdentifyMethodService::class)->deleteBySignRequestId($request->getId());
				$this->requests->delete($request);
			}
			Server::get(FileMapper::class)->delete($file);
		}
		parent::tearDown();
	}

	public function testASignerAddedToAnOrderTheWorkflowHasReachedCanSign(): void {
		$file = $this->createOrderedFile(FileStatus::PARTIAL_SIGNED);
		$this->createSigner($file, 'First signer', 'first@example.test', 1, SignRequestStatus::SIGNED);

		$this->saveSigners($file, [
			$this->signer('First signer', 'first@example.test', 1),
			$this->signer('Joins order 2', 'joins@example.test', 2),
			$this->signer('Waits for order 2', 'waits@example.test', 3),
		]);

		$this->assertEquals([
			'First signer' => SignRequestStatus::SIGNED,
			'Joins order 2' => SignRequestStatus::ABLE_TO_SIGN,
			'Waits for order 2' => SignRequestStatus::DRAFT,
		], $this->statuses($file));
	}

	public function testOrdersThatDoNotStartAtOneCanBeSigned(): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);

		$this->saveSigners($file, [
			$this->signer('Order 2', 'second@example.test', 2),
			$this->signer('Order 3', 'third@example.test', 3),
		]);

		$this->assertEquals([
			'Order 2' => SignRequestStatus::ABLE_TO_SIGN,
			'Order 3' => SignRequestStatus::DRAFT,
		], $this->statuses($file));
	}

	public function testSignersSentInAnyOrderStillWaitForTheFirstOrder(): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);

		$this->saveSigners($file, [
			$this->signer('Order 2', 'second@example.test', 2),
			$this->signer('Order 1', 'first@example.test', 1),
		]);

		$this->assertEquals([
			'Order 2' => SignRequestStatus::DRAFT,
			'Order 1' => SignRequestStatus::ABLE_TO_SIGN,
		], $this->statuses($file));
	}

	public static function payloadOrders(): array {
		return ['earlier signer first' => [true], 'earlier signer last' => [false]];
	}

	#[DataProvider('payloadOrders')]
	public function testEarlierSignerAddedAfterSending(bool $first): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);
		$alex = $this->signer('Alex', 'alex@example.test', 1);
		$riley = $this->signer('Riley', 'riley@example.test', 2);
		$cara = $this->signer('Cara', 'cara@example.test', 3);
		$this->saveSigners($file, [$riley, $cara]);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->statuses($file)['Riley']);
		$this->saveSigners($file, $first ? [$alex, $riley, $cara] : [$riley, $cara, $alex]);
		$this->assertEquals([
			'Alex' => SignRequestStatus::ABLE_TO_SIGN,
			'Riley' => SignRequestStatus::DRAFT,
			'Cara' => SignRequestStatus::DRAFT,
		], $this->statuses($file));
	}

	public function testSavingAReorderAsDraftWaitsForConfirmation(): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);
		$this->saveSigners($file, [
			$this->signer('Alex', 'alex@example.test', 1),
			$this->signer('Riley', 'riley@example.test', 2),
		]);
		$reordered = [
			$this->signer('Alex', 'alex@example.test', 2),
			$this->signer('Riley', 'riley@example.test', 1),
		];
		$this->saveSigners($file, $reordered, FileStatus::DRAFT);
		$this->assertSame(SignRequestStatus::DRAFT, $this->statuses($file)['Riley']);
		$this->saveSigners($file, $reordered, FileStatus::ABLE_TO_SIGN);
		$this->assertSame(SignRequestStatus::ABLE_TO_SIGN, $this->statuses($file)['Riley']);
		$this->assertSame(SignRequestStatus::DRAFT, $this->statuses($file)['Alex']);
	}

	public function testOrderZeroGoesFirst(): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);
		$this->saveSigners($file, [
			$this->signer('Zero', 'zero@example.test', 0),
			$this->signer('Two', 'two@example.test', 2),
		]);
		$this->assertEquals([
			'Zero' => SignRequestStatus::ABLE_TO_SIGN,
			'Two' => SignRequestStatus::DRAFT,
		], $this->statuses($file));
	}

	public function testASignatureSavedMeanwhileIsNotTakenBack(): void {
		$file = $this->createOrderedFile(FileStatus::ABLE_TO_SIGN);
		$this->createSigner($file, 'Signs meanwhile', 'meanwhile@example.test', 2, SignRequestStatus::ABLE_TO_SIGN);
		[$readBefore] = $this->requests->getByFileId($file->getId());
		[$signing] = $this->requests->getByFileId($file->getId());
		$signing->setStatusEnum(SignRequestStatus::SIGNED);
		$signing->setSigned(new \DateTime('2026-01-02T00:00:00Z'));
		$this->requests->update($signing);

		$this->assertFalse($this->requests->returnToWaitIfUnsigned($readBefore));
		$this->assertSame(SignRequestStatus::SIGNED, $this->statuses($file)['Signs meanwhile']);
	}

	private function createOrderedFile(FileStatus $status): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName('sequential-order.pdf');
		$file->setUserId('admin');
		$file->setNodeType('file');
		$file->setStatus($status->value);
		$file->setSignatureFlowEnum(SignatureFlow::ORDERED_NUMERIC);
		$file->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		Server::get(FileMapper::class)->insert($file);
		$this->files[] = $file;
		return $file;
	}

	private function createSigner(File $file, string $name, string $email, int $order, SignRequestStatus $status): void {
		$signer = new SignRequest();
		$signer->setUuid(UUIDUtil::getUUID());
		$signer->setFileId($file->getId());
		$signer->setDisplayName($name);
		$signer->setSigningOrder($order);
		$signer->setStatusEnum($status);
		$signer->setCreatedAt(new \DateTime('2026-01-01T00:00:00Z'));
		$this->requests->insert($signer);

		$method = new IdentifyMethod();
		$method->setSignRequestId($signer->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue($email);
		$method->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($method);
	}

	private function signer(string $name, string $email, int $order): array {
		return [
			'displayName' => $name,
			'signingOrder' => $order,
			'notify' => 0,
			'identifyMethods' => [['method' => 'email', 'value' => $email]],
		];
	}

	private function saveSigners(File $file, array $signers, ?FileStatus $status = null): void {
		Server::get(SequentialSigningService::class)->setFile($file);
		self::invokePrivate(Server::get(RequestSignatureService::class), 'associateToSigners', [
			['status' => $status?->value ?? $file->getStatus(), 'signers' => $signers],
			$file,
		]);
	}

	/** @return array<string, SignRequestStatus> */
	private function statuses(File $file): array {
		$statuses = [];
		foreach ($this->requests->getByFileId($file->getId()) as $request) {
			$statuses[$request->getDisplayName()] = $request->getStatusEnum();
		}
		return $statuses;
	}
}
