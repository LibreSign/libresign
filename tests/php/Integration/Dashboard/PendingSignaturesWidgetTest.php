<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Dashboard;

use OCA\Libresign\Dashboard\PendingSignaturesWidget;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\Dashboard\Model\WidgetItem;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PendingSignaturesWidgetTest extends TestCase {
	private const int FILES_PER_PAGE = 100;

	private IUser $alice;
	private IUser $bob;
	private IUserSession $session;
	private ?IUser $previousUser = null;
	private PendingSignaturesWidget $widget;

	public function setUp(): void {
		parent::setUp();
		$this->session = Server::get(IUserSession::class);
		$this->previousUser = $this->session->getUser();
		$prefix = 'widget-' . uniqid();
		$this->alice = $this->createAccount($prefix . '-alice', bin2hex(random_bytes(24)));
		$this->alice->setEMailAddress($prefix . '-alice@example.test');
		$this->bob = $this->createAccount($prefix . '-bob', bin2hex(random_bytes(24)));
		$this->session->setUser($this->alice);
		Server::get(IdentifyMethodService::class)->clearCache();
		$this->widget = Server::get(PendingSignaturesWidget::class);
	}

	public function tearDown(): void {
		try {
			$this->session->setUser($this->previousUser);
			Server::get(IdentifyMethodService::class)->clearCache();
		} finally {
			parent::tearDown();
		}
	}

	private function file(string $label, IUser $requester, string $date = '2026-01-01', bool $ordered = false): File {
		$file = new File();
		$file->setNodeId(random_int(100000, 999999999));
		$file->setUserId($requester->getUID());
		$file->setUuid(UUIDUtil::getUUID());
		$file->setCreatedAt(new \DateTime($date, new \DateTimeZone('UTC')));
		$file->setName($label . '.pdf');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		$file->setSignatureFlowEnum($ordered ? SignatureFlow::ORDERED_NUMERIC : SignatureFlow::PARALLEL);
		return Server::get(FileMapper::class)->insert($file);
	}

	private function signer(File $file, IUser $user, string $method = 'account', int $order = 1, ParticipantRole $role = ParticipantRole::SIGNER, SignRequestStatus $status = SignRequestStatus::ABLE_TO_SIGN): SignRequest {
		$signer = new SignRequest();
		$signer->setUuid(UUIDUtil::getUUID());
		$signer->setFileId($file->getId());
		$signer->setStatusEnum($status);
		$signer->setSigningOrder($order);
		$signer->setParticipantRoleEnum($role);
		$signer->setCreatedAt(new \DateTime('2026-01-01', new \DateTimeZone('UTC')));
		$signer->setDisplayName($user->getUID());
		$signer = Server::get(SignRequestMapper::class)->insert($signer);
		$this->identify($signer, $user, $method);
		return $signer;
	}

	private function identify(SignRequest $signer, IUser $user, string $key): void {
		$method = new IdentifyMethod();
		$method->setSignRequestId($signer->getId());
		$method->setIdentifierKey($key);
		$method->setIdentifierValue($key === 'email' ? $user->getEMailAddress() : $user->getUID());
		$method->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($method);
	}

	private function fillPageWithOutgoingRequests(): void {
		for ($i = 0; $i < self::FILES_PER_PAGE; $i++) {
			$this->signer($this->file('outgoing-' . $i, $this->alice, '2026-01-02'), $this->bob);
		}
	}

	private function link(SignRequest $signer): string {
		return Server::get(IURLGenerator::class)->linkToRouteAbsolute('libresign.page.signFPath', ['uuid' => $signer->getUuid(), 'path' => 'pdf']);
	}

	public function testListsOnlyTheViewersActionableRequestsWithRealServices(): void {
		$account = $this->file('account', $this->bob);
		$mine = $this->signer($account, $this->alice);
		$this->identify($mine, $this->alice, 'email');
		$this->signer($account, $this->bob);

		$email = $this->file('email', $this->alice);
		$emailRequest = $this->signer($email, $this->alice, 'email');
		$this->signer($this->file('outgoing-only', $this->alice), $this->bob);
		$this->signer($this->file('observer', $this->bob), $this->alice, role: ParticipantRole::OBSERVER);

		$current = $this->file('current-turn', $this->bob, ordered: true);
		$this->signer($current, $this->bob, status: SignRequestStatus::SIGNED);
		$currentRequest = $this->signer($current, $this->alice, order: 2);
		$future = $this->file('future-turn', $this->bob, ordered: true);
		$this->signer($future, $this->bob);
		$this->signer($future, $this->alice, order: 2);

		$items = $this->widget->getItemsV2($this->alice->getUID())->getItems();
		$links = array_map(static fn (WidgetItem $item): string => $item->getLink(), $items);
		$this->assertSame([$this->link($currentRequest), $this->link($emailRequest), $this->link($mine)], $links);
	}

	public function testFindsOlderEligibleRequestBeyondAnUnactionableFirstPage(): void {
		$eligible = $this->file('older-eligible', $this->bob, '2026-01-01');
		$mine = $this->signer($eligible, $this->alice);
		$this->fillPageWithOutgoingRequests();
		$page = Server::get(SignRequestMapper::class)->getFilesAssociatedFilesWithMe(
			$this->alice,
			['status' => [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value]],
			1,
			self::FILES_PER_PAGE,
			['sortBy' => 'created_at', 'sortDirection' => 'desc'],
		);
		$this->assertNotContains($eligible->getId(), array_map(static fn (File $file): int => $file->getId(), $page['data']));
		$this->assertSame(2, $page['pagination']->getNbPages());

		$items = $this->widget->getItemsV2($this->alice->getUID(), null, 1)->getItems();
		$this->assertCount(1, $items);
		$this->assertSame($this->link($mine), $items[0]->getLink());
	}

	public function testHonorsTheRequestedItemLimitWithRealServices(): void {
		$older = $this->signer($this->file('older', $this->bob, '2026-01-01'), $this->alice);
		$newer = $this->signer($this->file('newer', $this->bob, '2026-01-02'), $this->alice);
		$items = $this->widget->getItemsV2($this->alice->getUID(), null, 1)->getItems();
		$this->assertCount(1, $items);
		$this->assertSame($this->link($newer), $items[0]->getLink());
		$this->assertNotSame($this->link($older), $items[0]->getLink());
	}

	public function testSharedIdentifiersKeepEachRequestsIdentityAndCurrentTurn(): void {
		$file = $this->file('shared-identity', $this->bob, ordered: true);
		$first = $this->signer($file, $this->alice);
		$second = $this->signer($file, $this->alice, order: 2);
		$service = Server::get(IdentifyMethodService::class)->setIsRequest(false);
		$batch = $service->getIdentifyMethodsFromSignRequestIds([$first->getId(), $second->getId()]);
		$this->assertArrayHasKey($first->getId(), $batch);
		$this->assertArrayHasKey($second->getId(), $batch);
		$this->assertArrayHasKey('account', $batch[$first->getId()]);
		$this->assertArrayHasKey('account', $batch[$second->getId()]);
		$firstMethod = $batch[$first->getId()]['account'][0];
		$secondMethod = $batch[$second->getId()]['account'][0];
		$this->assertNotSame($firstMethod, $secondMethod);
		$this->assertSame($first->getId(), $firstMethod->getEntity()->getSignRequestId());
		$other = $this->signer($this->file('same-identity-other-file', $this->bob), $this->alice);
		$service->getIdentifyMethodsFromSignRequestIds([$other->getId()]);
		$this->assertSame($first->getId(), $firstMethod->getEntity()->getSignRequestId());
		$this->assertSame($second->getId(), $secondMethod->getEntity()->getSignRequestId());
		$this->assertNotEmpty($service->getByUserData(['account' => $this->alice->getUID()]));
		$items = $this->widget->getItemsV2($this->alice->getUID())->getItems();
		$this->assertSame([$this->link($other), $this->link($first)], array_map(static fn (WidgetItem $item): string => $item->getLink(), $items));
	}

	public function testConcurrentShrinkUsesRealMapperOutOfRangeBehavior(): void {
		$older = $this->file('shrinking-older', $this->bob, '2026-01-01');
		$this->signer($older, $this->alice);
		$this->fillPageWithOutgoingRequests();
		$mapper = Server::get(SignRequestMapper::class);
		$tap = $this->createMock(SignRequestMapper::class);
		$tap->method('getByMultipleFileId')->willReturnCallback($mapper->getByMultipleFileId(...));
		$tap->expects($this->exactly(2))->method('getFilesAssociatedFilesWithMe')->willReturnCallback(
			function (IUser $user, array $filter, int $page, int $limit, array $sort) use ($mapper, $older): array {
				if ($page === 2) {
					$older->setStatus(FileStatus::SIGNED->value);
					Server::get(FileMapper::class)->update($older);
				}
				return $mapper->getFilesAssociatedFilesWithMe($user, $filter, $page, $limit, $sort);
			},
		);
		(new \ReflectionProperty($this->widget, 'signRequestMapper'))->setValue($this->widget, $tap);
		$this->assertCount(0, $this->widget->getItemsV2($this->alice->getUID(), null, 1)->getItems());
	}
}
