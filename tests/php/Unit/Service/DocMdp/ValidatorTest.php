<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\DocMdp;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\DocMdp\ConfigService;
use OCA\Libresign\Service\DocMdp\Validator;
use OCA\Libresign\Service\File\Pdf\PdfValidator;
use OCA\Libresign\Service\Policy\Provider\DocMdp\FilePolicy\DocMdpFilePolicyApplier;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase {
	private IL10N&MockObject $l10n;
	private FileMapper&MockObject $fileMapper;
	private ConfigService&MockObject $configService;
	private PdfValidator&MockObject $pdfValidator;
	private IRootFolder&MockObject $root;
	private DocMdpFilePolicyApplier&MockObject $docMdpFilePolicyApplier;

	protected function setUp(): void {
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n
			->method('t')
			->willReturnArgument(0);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->pdfValidator = $this->createMock(PdfValidator::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->docMdpFilePolicyApplier = $this->createMock(DocMdpFilePolicyApplier::class);
	}

	private function createValidator(): Validator {
		return new Validator(
			$this->l10n,
			$this->fileMapper,
			$this->configService,
			$this->pdfValidator,
			$this->root,
			$this->docMdpFilePolicyApplier,
		);
	}

	#[DataProvider('providerValidateSignersCountFromFile')]
	public function testValidateSignersCountFromFile(
		DocMdpLevel $docMdpLevel,
		?string $signedHash,
		array $signers,
		bool $expectsException,
	): void {
		$file = new File();
		$file->setDocmdpLevel($docMdpLevel->value);
		$file->setSignedHash($signedHash);

		$this->fileMapper->expects($this->atLeastOnce())
			->method('getByUuid')
			->with('uuid-1')
			->willReturn($file);
		$this->docMdpFilePolicyApplier->expects($this->atLeastOnce())
			->method('resolveLevel')
			->with($this->identicalTo($file))
			->willReturn($docMdpLevel);

		$validator = $this->createValidator();

		if ($expectsException) {
			$this->expectException(LibresignException::class);
		}

		$validator->validateSignersCount([
			'uuid' => 'uuid-1',
			'signers' => $signers,
		]);

		if (!$expectsException) {
			$this->addToAssertionCount(1);
		}
	}

	public static function providerValidateSignersCountFromFile(): array {
		return [
			'signed and no-changes forbids new signer' => [
				DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'hash',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
				],
				true,
			],
			'no-changes forbids multiple signers' => [
				DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
					['identifyMethods' => [['method' => 'email', 'value' => 'two@example.com']]],
				],
				true,
			],
			'no-changes allows single signer before signing' => [
				DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
				],
				false,
			],
			'no-changes allows single signer with observer before signing' => [
				DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED,
				'',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
					[
						'participantRole' => 'observer',
						'identifyMethods' => [['method' => 'email', 'value' => 'witness@example.com']],
					],
				],
				false,
			],
			'docmdp level 2 allows multiple signers after signing' => [
				DocMdpLevel::CERTIFIED_FORM_FILLING,
				'hash',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
					['identifyMethods' => [['method' => 'email', 'value' => 'two@example.com']]],
				],
				false,
			],
			'docmdp level 3 allows multiple signers after signing' => [
				DocMdpLevel::CERTIFIED_FORM_FILLING_AND_ANNOTATIONS,
				'hash',
				[
					['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
					['identifyMethods' => [['method' => 'email', 'value' => 'two@example.com']]],
				],
				false,
			],
		];
	}

	public function testValidateSignersCountSkipsWhenNoSigners(): void {
		$this->fileMapper
			->expects($this->never())
			->method('getByUuid');

		$validator = $this->createValidator();
		$validator->validateSignersCount([
			'signers' => [],
		]);
		$this->addToAssertionCount(1);
	}

	public function testValidateSignersCountUsesTheLevelResolvedForANewRequest(): void {
		$data = [
			'policyOverrides' => ['docmdp' => DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED->value],
			'signers' => [
				['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
				['identifyMethods' => [['method' => 'email', 'value' => 'two@example.com']]],
			],
		];
		$this->fileMapper
			->expects($this->never())
			->method('getByUuid');
		$this->docMdpFilePolicyApplier
			->expects($this->once())
			->method('resolveLevel')
			->with(null, $data)
			->willReturn(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);
		$this->configService
			->method('getLevel')
			->willReturn(DocMdpLevel::CERTIFIED_FORM_FILLING);

		$validator = $this->createValidator();
		$this->expectException(LibresignException::class);

		$validator->validateSignersCount($data);
	}

	public function testValidateSignersCountKeepsAStoredUncertifiedLevel(): void {
		$file = new File();
		$file->setDocmdpLevel(0);

		$this->fileMapper->expects($this->atLeastOnce())
			->method('getByUuid')
			->with('uuid-1')
			->willReturn($file);
		$this->docMdpFilePolicyApplier
			->method('resolveLevel')
			->willReturn(DocMdpLevel::NOT_CERTIFIED);
		$this->configService
			->method('getLevel')
			->willReturn(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);

		$this->createValidator()->validateSignersCount([
			'uuid' => 'uuid-1',
			'signers' => [
				['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
				['identifyMethods' => [['method' => 'email', 'value' => 'two@example.com']]],
			],
		]);
		$this->addToAssertionCount(1);
	}

	public function testValidateSignersCountUsesTheCurrentLevelWhenNoneIsStored(): void {
		$file = new File();
		$file->setDocmdpLevel(0);
		$file->setSignedHash('hash');

		$this->fileMapper->expects($this->atLeastOnce())
			->method('getByUuid')
			->with('uuid-1')
			->willReturn($file);
		$this->docMdpFilePolicyApplier
			->method('resolveLevel')
			->willReturn(null);
		$this->configService
			->method('getLevel')
			->willReturn(DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);

		$validator = $this->createValidator();
		$this->expectException(LibresignException::class);

		$validator->validateSignersCount([
			'uuid' => 'uuid-1',
			'signers' => [
				['identifyMethods' => [['method' => 'email', 'value' => 'one@example.com']]],
			],
		]);
	}

	public function testValidatePdfRestrictionsSkipsWhenUnsigned(): void {
		$file = new File();
		$file->setSignedHash(null);

		$this->pdfValidator
			->expects($this->never())
			->method('validate');

		$validator = $this->createValidator();
		$validator->validatePdfRestrictions($file);
	}

	public function testValidatePdfRestrictionsValidatesSignedContent(): void {
		$file = new File();
		$file->setSignedHash('hash');
		$file->setNodeId(123);

		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('getContent')->willReturn('pdf-content');
		$node->method('getName')->willReturn('doc.pdf');

		$this->root->expects($this->atLeastOnce())
			->method('getById')
			->with(123)
			->willReturn([$node]);

		$this->pdfValidator
			->expects($this->once())
			->method('validate')
			->with('pdf-content', 'doc.pdf');

		$validator = $this->createValidator();
		$validator->validatePdfRestrictions($file);
	}
}
