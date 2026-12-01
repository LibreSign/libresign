<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\UserElementMapper;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignerElementsSessionContractTest extends TestCase {
	public function testGetElementsFromSessionAsArrayReturnsSessionElementWithoutAccountIdentity(): void {
		$folderService = $this->createMock(FolderService::class);
		$sessionService = $this->createMock(SessionService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$root = $this->createMock(Folder::class);
		$folder = $this->createMock(Folder::class);
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('signature_1700000000.png');
		$file->method('getId')->willReturn(42);
		$file->method('getMTime')->willReturn(1700000000);
		$folderService->method('getFolder')->willReturn($root);
		$sessionService->method('getSessionId')->willReturn('session-id');
		$root->method('get')->with('session-id')->willReturn($folder);
		$folder->method('getDirectoryListing')->willReturn([$file]);
		$urlGenerator->expects($this->once())->method('linkToRoute')->with(
			'ocs.libresign.SignatureElements.getSignatureElementPreview',
			['apiVersion' => 'v1', 'nodeId' => 42, 'mtime' => 1700000000],
		)->willReturn('/preview/42');

		$service = new SignerElementsService(
			$folderService,
			$sessionService,
			$urlGenerator,
			$this->createMock(UserElementMapper::class),
			$this->createMock(SignatureBackgroundService::class),
			$this->createMock(SignatureTextService::class),
		);
		$this->assertSame([[
			'type' => 'signature',
			'file' => ['url' => '/preview/42', 'nodeId' => 42],
			'starred' => 0,
			'createdAt' => '2023-11-14 22:13:20',
		]], $service->getElementsFromSessionAsArray());
	}

	/** @return array<string, array{string}> */
	public static function specificationProvider(): array {
		return [
			'default scope' => ['openapi.json'],
			'full scope' => ['openapi-full.json'],
		];
	}

	#[DataProvider('specificationProvider')]
	public function testSessionAndAccountElementsHaveDistinctContracts(string $file): void {
		$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
		self::assertNotFalse($source);
		$schemas = json_decode($source, true, 512, JSON_THROW_ON_ERROR)['components']['schemas'];

		self::assertArrayHasKey('SessionElement', $schemas);
		self::assertSame(['type', 'file', 'starred', 'createdAt'], $schemas['SessionElement']['required']);
		self::assertArrayNotHasKey('id', $schemas['SessionElement']['properties']);
		self::assertArrayNotHasKey('userId', $schemas['SessionElement']['properties']);
		self::assertContains('id', $schemas['UserElement']['required']);
		self::assertContains('userId', $schemas['UserElement']['required']);
		self::assertSame('integer', $schemas['SessionElement']['properties']['starred']['type']);
		self::assertSame([0, 1], $schemas['SessionElement']['properties']['starred']['enum']);
		foreach (['UserElementsResponse', 'UserElementsMessageResponse'] as $response) {
			self::assertEqualsCanonicalizing(
				['#/components/schemas/UserElement', '#/components/schemas/SessionElement'],
				array_column($schemas[$response]['properties']['elements']['items']['anyOf'], '$ref'),
			);
		}
	}
}
