<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Dashboard;

use OCA\Libresign\Dashboard\PendingSignaturesWidget;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Helper\Pagination;
use OCA\Libresign\Service\File\SignersLoader;
use OCA\Libresign\Service\IdentifyMethod\IIdentifyMethod;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\SignatureRejection\SignatureRejectionVisibilityService;
use OCA\Libresign\Service\SubjectAlternativeNameService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\Accounts\IAccountManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class PendingSignaturesWidgetTest extends TestCase {
	private SignRequestMapper&MockObject $mapper;
	private IdentifyMethodService&MockObject $identifyMethods;
	private IUserSession&MockObject $session;
	private IUserManager&MockObject $userManager;
	private PendingSignaturesWidget $widget;

	public function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(SignRequestMapper::class);
		$this->identifyMethods = $this->createMock(IdentifyMethodService::class);
		$this->identifyMethods->method('setIsRequest')->willReturnSelf();
		$this->session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getEMailAddress')->willReturn('alice@example.test');
		$this->session->method('getUser')->willReturn($user);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $params = []): string => $route . '/' . ($params['uuid'] ?? ''));
		$this->userManager = $this->createMock(IUserManager::class);
		$loader = new SignersLoader(
			$this->mapper,
			$this->identifyMethods,
			$this->createMock(SubjectAlternativeNameService::class),
			$this->createMock(IAccountManager::class),
			$this->createMock(IUserManager::class),
			$this->createMock(SignatureRejectionVisibilityService::class),
		);
		$this->widget = new PendingSignaturesWidget($l10n, $urls, $this->mapper, $this->session,
			$this->createMock(CertificateEngineFactory::class), $this->identifyMethods, $loader, $this->userManager);
	}

	private function file(int $id = 1, bool $ordered = false): File {
		$file = new File();
		$file->setId($id);
		$file->setName('contract-' . $id . '.pdf');
		$file->setStatus(1);
		$file->setCreatedAt(new \DateTime('2026-01-01'));
		$file->setSignatureFlowEnum($ordered ? SignatureFlow::ORDERED_NUMERIC : SignatureFlow::PARALLEL);
		return $file;
	}

	private function signer(int $id, int $order = 1, SignRequestStatus $status = SignRequestStatus::ABLE_TO_SIGN, int $fileId = 1): SignRequest {
		$signer = new SignRequest();
		$signer->setId($id);
		$signer->setFileId($fileId);
		$signer->setUuid('request-' . $id);
		$signer->setDisplayName('Participant ' . $id);
		$signer->setSigningOrder($order);
		$signer->setStatusEnum($status);
		return $signer;
	}

	private function identity(string $key, string $value): IIdentifyMethod {
		$entity = new IdentifyMethod();
		$entity->setId(100);
		$entity->setIdentifierKey($key);
		$entity->setIdentifierValue($value);
		$method = $this->createMock(IIdentifyMethod::class);
		$method->method('getEntity')->willReturn($entity);
		return $method;
	}

	private function page(array $files, bool $hasNext = false): array {
		$pagination = $this->createMock(Pagination::class);
		$pagination->method('hasNextPage')->willReturn($hasNext);
		$pagination->method('getNbPages')->willReturn($hasNext ? 2 : 1);
		return ['data' => $files, 'pagination' => $pagination];
	}

	public function testDoesNotListAnotherParticipantsRequest(): void {
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([$this->file()]));
		$this->mapper->method('getByMultipleFileId')->willReturn([$this->signer(1), $this->signer(2)]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			1 => ['account' => [$this->identity('account', 'alice')]],
			2 => ['account' => [$this->identity('account', 'bob')]],
		]);
		$items = $this->widget->getItemsV2('alice')->getItems();
		$this->assertCount(1, $items);
		$this->assertSame('libresign.page.signFPath/request-1', $items[0]->getLink());
	}
	#[DataProvider('provideEligibility')]
	public function testOnlyListsActionableRequests(string $scenario, bool $expected): void {
		$ordered = str_starts_with($scenario, 'ordered');
		$file = $this->file(1, $ordered);
		$mine = $this->signer(1, $ordered ? 2 : 1);
		$other = $this->signer(2);
		$methods = ['account' => [$this->identity('account', 'alice')]];
		switch ($scenario) {
			case 'email':
				$methods = ['email' => [$this->identity('email', 'alice@example.test')]];
				break;
			case 'account and email':
				$methods['email'] = [$this->identity('email', 'alice@example.test')];
				break;
			case 'owner only':
				$file->setUserId('alice');
				$methods = ['account' => [$this->identity('account', 'bob')]];
				break;
			case 'signed':
				$mine->setSigned(new \DateTime('2026-01-02'));
				break;
			case 'signed status':
				$mine->setStatusEnum(SignRequestStatus::SIGNED);
				break;
			case 'observer':
				$mine->setParticipantRoleEnum(ParticipantRole::OBSERVER);
				break;
			case 'draft':
				$mine->setStatusEnum(SignRequestStatus::DRAFT);
				break;
			case 'rejected':
				$mine->setStatusEnum(SignRequestStatus::REJECTED);
				break;
			case 'ordered future draft':
				$mine->setStatusEnum(SignRequestStatus::DRAFT);
				break;
			case 'ordered previous signed':
				$other->setStatusEnum(SignRequestStatus::SIGNED);
				break;
			case 'ordered previous rejected':
				$other->setStatusEnum(SignRequestStatus::REJECTED);
				break;
			case 'ordered previous observer':
				$other->setParticipantRoleEnum(ParticipantRole::OBSERVER);
				break;
			case 'ordered same turn':
				$other->setSigningOrder(2);
				break;
		}
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([$file]));
		$this->mapper->method('getByMultipleFileId')->willReturn([$mine, $other]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([1 => $methods]);
		$items = $this->widget->getItemsV2('alice')->getItems();
		$this->assertCount($expected ? 1 : 0, $items);
		if ($expected) {
			$this->assertSame('libresign.page.signFPath/request-1', $items[0]->getLink());
		}
	}

	public static function provideEligibility(): array {
		return [
			'account' => ['account', true],
			'email' => ['email', true],
			'same actor with two identifiers' => ['account and email', true],
			'outgoing only' => ['owner only', false],
			'already signed' => ['signed', false],
			'signed status' => ['signed status', false],
			'observer' => ['observer', false],
			'draft' => ['draft', false],
			'rejected' => ['rejected', false],
			'future turn' => ['ordered future', false],
			'future draft' => ['ordered future draft', false],
			'completed previous turn' => ['ordered previous signed', true],
			'rejected previous turn' => ['ordered previous rejected', true],
			'observer does not block' => ['ordered previous observer', true],
			'parallel at same order' => ['ordered same turn', true],
		];
	}

	#[DataProvider('provideRequester')]
	public function testSubtitleNamesTheRequesterAndNotTheSigner(?string $displayName, string $expected): void {
		$requester = null;
		if ($displayName !== null) {
			$requester = $this->createMock(IUser::class);
			$requester->method('getDisplayName')->willReturn($displayName);
		}
		$this->userManager->method('get')->willReturnMap([['bob', $requester]]);
		$file = $this->file();
		$file->setUserId('bob');
		$signer = $this->signer(1);
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([$file]));
		$this->mapper->method('getByMultipleFileId')->willReturn([$signer]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			1 => ['account' => [$this->identity('account', 'alice')]],
		]);

		$items = $this->widget->getItemsV2('alice')->getItems();

		$this->assertCount(1, $items);
		$this->assertStringContainsString($expected, $items[0]->getSubtitle());
		$this->assertStringNotContainsString($signer->getDisplayName(), $items[0]->getSubtitle());
	}

	public static function provideRequester(): array {
		return [
			'existing account' => ['Bob Requester', 'Bob Requester'],
			'account that no longer exists' => [null, 'bob'],
		];
	}

	public function testFindsEligibleWorkBeyondFirstPage(): void {
		$pages = [];
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturnCallback(
			function (IUser $user, array $filter, int $page, int $length, array $sort) use (&$pages): array {
				$pages[] = $page;
				$this->assertSame(100, $length);
				$this->assertSame(['sortBy' => 'created_at', 'sortDirection' => 'desc'], $sort);
				$pagination = $this->createMock(Pagination::class);
				$pagination->method('getNbPages')->willReturn(2);
				$pagination->method('hasNextPage')->willReturn($page === 1);
				return ['data' => [$this->file($page)], 'pagination' => $pagination];
			},
		);
		$this->mapper->method('getByMultipleFileId')->willReturnCallback(fn (array $ids): array => array_map(fn (int $id): SignRequest => $this->signer($id, fileId: $id), $ids));
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			1 => ['account' => [$this->identity('account', 'bob')]],
			2 => ['account' => [$this->identity('account', 'alice')]],
		]);
		$items = $this->widget->getItemsV2('alice', null, 1)->getItems();
		$this->assertCount(1, $items);
		$this->assertSame('libresign.page.signFPath/request-2', $items[0]->getLink());
		$this->assertSame([1, 2], $pages);
	}

	public function testStopsAtTheRequestedItemLimit(): void {
		$this->mapper->expects($this->once())->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([$this->file()], true));
		$this->mapper->method('getByMultipleFileId')->willReturn([$this->signer(1), $this->signer(2)]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			1 => ['account' => [$this->identity('account', 'alice')]],
			2 => ['email' => [$this->identity('email', 'alice@example.test')]],
		]);
		$items = $this->widget->getItems('alice', null, 1);
		$this->assertCount(1, $items);
		$this->assertSame('libresign.page.signFPath/request-1', $items[0]->getLink());
	}

	public function testStopsAtTheNativePageCountWhenNothingIsActionable(): void {
		$pagination = $this->createMock(Pagination::class);
		$pagination->method('getNbPages')->willReturn(3);
		$this->mapper->expects($this->exactly(3))->method('getFilesAssociatedFilesWithMe')->willReturn([
			'data' => [$this->file()], 'pagination' => $pagination,
		]);
		$this->mapper->method('getByMultipleFileId')->willReturn([$this->signer(1)]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([]);
		$this->assertSame([], $this->widget->getItemsV2('alice', null, 1)->getItems());
	}

	public function testEmptyPageDoesNotReadSigners(): void {
		$this->mapper->expects($this->once())->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([]));
		$this->mapper->expects($this->never())->method('getByMultipleFileId');
		$this->assertSame([], $this->widget->getItemsV2('alice')->getItems());
	}

	public function testReadsEachPageInBulkWhenNothingCanBeSigned(): void {
		$calls = ['files' => 0, 'signers' => 0, 'methods' => 0, 'cleared' => 0];
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturnCallback(
			function (IUser $user, array $filter, int $page, int $length) use (&$calls): array {
				$calls['files']++;
				$pagination = $this->createMock(Pagination::class);
				$pagination->method('getNbPages')->willReturn((int)ceil(1000 / $length));
				$first = ($page - 1) * $length + 1;
				return [
					'data' => array_map(fn (int $id): File => $this->file($id), range($first, min(1000, $first + $length - 1))),
					'pagination' => $pagination,
				];
			},
		);
		$this->mapper->method('getByMultipleFileId')->willReturnCallback(function (array $ids) use (&$calls): array {
			$calls['signers']++;
			return array_map(fn (int $id): SignRequest => $this->signer($id, fileId: $id), $ids);
		});
		$this->mapper->expects($this->never())->method('getByFileId');
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturnCallback(function () use (&$calls): array {
			$calls['methods']++;
			return [];
		});
		$this->identifyMethods->method('clearCache')->willReturnCallback(function () use (&$calls): void {
			$calls['cleared']++;
		});

		$this->assertSame([], $this->widget->getItemsV2('alice', null, 1)->getItems());
		$this->assertSame(['files' => 10, 'signers' => 10, 'methods' => 10, 'cleared' => 10], $calls);
	}

	public function testIgnoresTheSignersOfEnvelopeChildren(): void {
		$this->mapper->method('getFilesAssociatedFilesWithMe')->willReturn($this->page([$this->file(1)]));
		$this->mapper->method('getByMultipleFileId')->willReturn([$this->signer(1, fileId: 1), $this->signer(2, fileId: 50)]);
		$this->identifyMethods->expects($this->once())->method('getIdentifyMethodsFromSignRequestIds')->with([1])->willReturn([
			1 => ['account' => [$this->identity('account', 'alice')]],
		]);
		$items = $this->widget->getItemsV2('alice')->getItems();
		$this->assertCount(1, $items);
		$this->assertSame('libresign.page.signFPath/request-1', $items[0]->getLink());
	}

	public function testZeroLimitDoesNotQuery(): void {
		$this->mapper->expects($this->never())->method('getFilesAssociatedFilesWithMe');
		$this->assertSame([], $this->widget->getItemsV2('alice', null, 0)->getItems());
	}

	public function testReturnsCollectedItemsIfLaterPageDisappears(): void {
		$this->mapper->expects($this->exactly(2))->method('getFilesAssociatedFilesWithMe')->willReturnCallback(
			function (IUser $user, array $filter, int $page): array {
				if ($page === 2) {
					throw new \OCA\Libresign\Vendor\Pagerfanta\Exception\OutOfRangeCurrentPageException('Page 2 no longer exists');
				}
				$pagination = $this->createMock(Pagination::class);
				$pagination->method('getNbPages')->willReturn(2);
				return ['data' => [$this->file()], 'pagination' => $pagination];
			},
		);
		$this->mapper->method('getByMultipleFileId')->willReturn([$this->signer(1)]);
		$this->identifyMethods->method('getIdentifyMethodsFromSignRequestIds')->willReturn([
			1 => ['account' => [$this->identity('account', 'alice')]],
		]);
		$items = $this->widget->getItemsV2('alice', null, 2)->getItems();
		$this->assertCount(1, $items);
		$this->assertSame('libresign.page.signFPath/request-1', $items[0]->getLink());
	}
}
