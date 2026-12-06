<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCA\Libresign\Service\IdDoc\IdDocEventEmailTemplateBuilder;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdDocEventEmailTemplateBuilderTest extends TestCase {
	#[DataProvider('events')]
	public function testComposesRecipientLocalizedEmail(
		IdDocEvent $event,
		?string $userId,
		string $button,
		string $expectedUrl,
		string $body,
	): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($userId === null ? null : $this->createMock(IUser::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('getLanguageCode')->willReturn('en');
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $args = []): string => vsprintf($text, $args));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => $route . '?' . http_build_query($parameters),
		);
		$template = $this->createMock(IEMailTemplate::class);
		$template->expects($this->once())->method('addBodyText')->with($body);
		$template->expects($this->once())->method('addBodyButton')->with($button, $expectedUrl);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createEMailTemplate')->willReturn($template);
		$request = new SignRequest();
		$request->setUuid('request-42');
		$file = new File();
		$file->setName('rg.pdf');

		$builder = new IdDocEventEmailTemplateBuilder($users, $factory, $mailer, $urls);
		$this->assertSame($template, $builder->build($event, $request, $file, $userId !== null, $userId));
	}

	public static function events(): array {
		$submitted = 'The identification document "rg.pdf" was submitted for approval.';
		$approved = 'The identification document "rg.pdf" was approved. You can now continue signing.';
		return [
			'CA03: approver opens the approval list' => [
				IdDocEvent::Submitted, 'approver', 'Review identification documents',
				'libresign.page.indexFPath?path=docs%2Fid-docs%2Fvalidation', $submitted,
			],
			'CA07: account signer returns to the app' => [
				IdDocEvent::Approved, 'signer', 'Continue signing', 'libresign.page.indexF?', $approved,
			],
			'CA07: external signer opens the signing link' => [
				IdDocEvent::Approved, null, 'Continue signing',
				'libresign.page.signFPath?uuid=request-42&path=pdf', $approved,
			],
		];
	}
}
