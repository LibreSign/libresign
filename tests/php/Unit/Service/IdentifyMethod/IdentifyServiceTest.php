<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\IdentifyMethod;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\IdentifyMethod\IdentifyService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicy;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Tests\Unit\TestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\IHasher;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class IdentifyServiceTest extends TestCase {
	private IdentifyMethodMapper&MockObject $identifyMethodMapper;
	private PolicyService&MockObject $policyService;
	private SignRequestMapper&MockObject $signRequestMapper;
	private FileMapper&MockObject $fileMapper;
	private IdentifyService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->identifyMethodMapper = $this->createMock(IdentifyMethodMapper::class);
		$sessionService = $this->createStub(SessionService::class);
		$timeFactory = $this->createStub(ITimeFactory::class);
		$eventDispatcher = $this->createStub(IEventDispatcher::class);
		$rootFolder = $this->createStub(IRootFolder::class);
		$appConfig = $this->createStub(IAppConfig::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->signRequestMapper = $this->createMock(SignRequestMapper::class);
		$l10n = $this->createStub(IL10N::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$hasher = $this->createStub(IHasher::class);
		$userManager = $this->createStub(IUserManager::class);
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$logger = $this->createStub(LoggerInterface::class);
		$folderService = $this->createStub(\OCA\Libresign\Service\FolderService::class);

		$this->service = new IdentifyService(
			$this->identifyMethodMapper,
			$sessionService,
			$timeFactory,
			$eventDispatcher,
			$rootFolder,
			$appConfig,
			$this->signRequestMapper,
			$l10n,
			$this->fileMapper,
			$hasher,
			$userManager,
			$urlGenerator,
			$logger,
			$folderService,
			$this->policyService,
		);
	}

	public function testPropagateIdentifiedDateSkipsCurrentRequestAndUpdatesSiblings(): void {
		$identifyMethod = new IdentifyMethod();
		$identifyMethod->setSignRequestId(1);
		$identifyMethod->setIdentifierKey('email');
		$identifyMethod->setIdentifierValue('user@example.com');
		$identifyMethod->setIdentifiedAtDate('2024-01-01T00:00:00Z');

		$parentEnvelopeId = 99;

		$currentFile = new File();
		$currentFile->setId(10);
		$currentFile->setParentFileId($parentEnvelopeId);

		$currentSignRequest = new SignRequest();
		$currentSignRequest->setId(1);
		$currentSignRequest->setFileId($currentFile->getId());

		$siblingFile = new File();
		$siblingFile->setId(11);
		$siblingFile->setParentFileId($parentEnvelopeId);

		$siblingSignRequest = new SignRequest();
		$siblingSignRequest->setId(2);
		$siblingSignRequest->setFileId($siblingFile->getId());

		$this->signRequestMapper
			->expects($this->once())
			->method('getById')
			->with($identifyMethod->getSignRequestId())
			->willReturn($currentSignRequest);

		$this->fileMapper
			->expects($this->once())
			->method('getById')
			->with($currentFile->getId())
			->willReturn($currentFile);

		$this->signRequestMapper
			->expects($this->once())
			->method('getByEnvelopeChildrenAndIdentifyMethod')
			->with($parentEnvelopeId, $currentSignRequest->getId())
			->willReturn([$currentSignRequest, $siblingSignRequest]);

		$siblingIdentifyMethod = new IdentifyMethod();
		$siblingIdentifyMethod->setSignRequestId($siblingSignRequest->getId());
		$siblingIdentifyMethod->setIdentifierKey($identifyMethod->getIdentifierKey());
		$siblingIdentifyMethod->setIdentifierValue($identifyMethod->getIdentifierValue());

		$this->identifyMethodMapper
			->expects($this->exactly(2))
			->method('getIdentifyMethodsFromSignRequestId')
			->willReturnMap([
				[$identifyMethod->getSignRequestId(), []],
				[$siblingSignRequest->getId(), [$siblingIdentifyMethod]],
			]);

		$this->identifyMethodMapper
			->expects($this->once())
			->method('insertOrUpdate')
			->with($identifyMethod);

		$this->identifyMethodMapper
			->expects($this->once())
			->method('update')
			->with($this->callback(function (IdentifyMethod $updated) use ($siblingIdentifyMethod, $identifyMethod): bool {
				$this->assertSame($siblingIdentifyMethod->getSignRequestId(), $updated->getSignRequestId());
				$this->assertEquals($identifyMethod->getIdentifiedAtDate(), $updated->getIdentifiedAtDate());
				return true;
			}));

		$this->service->save($identifyMethod);
	}

	public function testGetSavedSettingsReturnsEmptyArrayWhenPolicyValueIsInvalid(): void {
		$resolvedPolicy = (new ResolvedPolicy())
			->setPolicyKey(IdentifyMethodsPolicy::KEY)
			->setEffectiveValue('invalid');

		$this->policyService
			->expects($this->once())
			->method('resolve')
			->with(IdentifyMethodsPolicy::KEY)
			->willReturn($resolvedPolicy);

		$this->assertSame([], $this->service->getSavedSettings());
	}

	public function testGetSavedSettingsReloadsAppConfigBeforeReading(): void {
		$expected = [[
			'name' => 'account',
			'enabled' => true,
			'signatureMethods' => [],
		]];
		$resolvedPolicy = (new ResolvedPolicy())
			->setPolicyKey(IdentifyMethodsPolicy::KEY)
			->setEffectiveValue([
				[
					'name' => 'account',
					'enabled' => true,
				],
			]);

		$this->policyService
			->expects($this->once())
			->method('resolve')
			->with(IdentifyMethodsPolicy::KEY)
			->willReturn($resolvedPolicy);

		$this->assertSame($expected, $this->service->getSavedSettings());
	}
}
