<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OCA\Libresign\Controller\AccountController;
use OCA\Libresign\Service\AccountService;
use OCP\AppFramework\Http;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AccountControllerReadPfxDataTest extends TestCase {
	private const array CERTIFICATE_DATA = [
		'name' => '/CN=Signer',
		'subject' => ['CN' => 'Signer'],
		'issuer' => ['CN' => 'Issuer'],
		'extensions' => ['basicConstraints' => 'CA:FALSE'],
	];

	public static function certificateMaps(): array {
		return [
			'subject' => ['subject'],
			'issuer' => ['issuer'],
			'extensions' => ['extensions'],
		];
	}

	#[DataProvider('certificateMaps')]
	public function testEmptyCertificateMapIsSentAsAJsonObject(string $emptyMap): void {
		$certificateData = [$emptyMap => []] + self::CERTIFICATE_DATA;

		$sentData = $this->readPfxDataAsJson($certificateData);

		$this->assertEquals(new \stdClass(), $sentData->$emptyMap);
	}

	public function testFilledCertificateMapsAreSentUnchanged(): void {
		$sentData = $this->readPfxDataAsJson(self::CERTIFICATE_DATA);

		$this->assertSame(self::CERTIFICATE_DATA, json_decode(json_encode($sentData), true));
	}

	private function readPfxDataAsJson(array $certificateData): \stdClass {
		$accountService = $this->createMock(AccountService::class);
		$accountService->method('readPfxData')->willReturn($certificateData);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createMock(IUser::class));

		$reflection = new ReflectionClass(AccountController::class);
		$controller = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('accountService')->setValue($controller, $accountService);
		$reflection->getProperty('userSession')->setValue($controller, $userSession);

		$response = $controller->readPfxData('password');

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		return json_decode(json_encode($response->getData()));
	}
}
