<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Dashboard;

use OCA\Libresign\Dashboard\PendingSignaturesWidget;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\PendingSignature;
use OCA\Libresign\Db\PendingSignatureFinder;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;

final class PendingSignaturesWidgetTest extends TestCase {
	#[DataProvider('provideRequester')]
	public function testShowsTheDocumentItsRequesterAndTheSigningLink(?string $displayName, string $expectedRequester): void {
		$file = new File();
		$file->setName('contract.pdf');
		$file->setUserId('bob');
		$file->setCreatedAt(new \DateTime('2026-01-01'));

		$items = $this->widget([new PendingSignature($file, 'my-request')], $displayName)->getItems('alice');

		$this->assertCount(1, $items);
		$this->assertSame('contract.pdf', $items[0]->getTitle());
		$this->assertStringContainsString($expectedRequester, $items[0]->getSubtitle());
		$this->assertStringContainsString('my-request', $items[0]->getLink());
	}

	public static function provideRequester(): array {
		return [
			'existing account' => ['Bob Requester', 'Bob Requester'],
			'account that no longer exists' => [null, 'bob'],
		];
	}

	public function testExplainsAnEmptyList(): void {
		$items = $this->widget([])->getItemsV2('alice');

		$this->assertSame([], $items->getItems());
		$this->assertNotSame('', $items->getEmptyContentMessage());
	}

	/** @param list<PendingSignature> $pending */
	private function widget(array $pending, ?string $requesterName = null): PendingSignaturesWidget {
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $params = []): string => $route . '/' . $params['uuid']);
		$finder = $this->createStub(PendingSignatureFinder::class);
		$finder->method('findForUser')->willReturn($pending);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($this->createStub(IUser::class));
		$users = $this->createStub(IUserManager::class);
		if ($requesterName !== null) {
			$requester = $this->createStub(IUser::class);
			$requester->method('getDisplayName')->willReturn($requesterName);
			$users->method('get')->willReturn($requester);
		}
		return new PendingSignaturesWidget($l10n, $urls, $finder, $session, $users, $this->createStub(CertificateEngineFactory::class));
	}
}
