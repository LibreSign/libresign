<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\File;

use DateTime;
use OCA\Libresign\Service\File\CertificateSignersMergeService;
use OCA\Libresign\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CertificateSignersMergeServiceTest extends TestCase {
	private function getService(): CertificateSignersMergeService {
		return new CertificateSignersMergeService();
	}

	public function testMergeSkipsUnmatchedTsaSignerWhenContractSignerExists(): void {
		$fileData = new \stdClass();
		$fileData->signers = [
			(object)[
				'signRequestId' => 1,
				'uid' => 'whatsapp:+5500000000',
				'displayName' => 'Contract Signer',
			],
		];

		$certData = [
			[
				'chain' => [
					[
						'subject' => [
							'UID' => 'whatsapp:+5500000000',
							'CN' => 'Contract Signer',
						],
					],
				],
			],
			[
				'timestamp' => [
					'genTime' => new DateTime('2026-04-25T18:36:28Z'),
				],
				'chain' => [
					[
						'subject' => ['CN' => 'www.freetsa.org'],
					],
				],
			],
		];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => $cert['subject']['UID'] ?? null,
			fn (string $method, string $value): string => $method . ':' . $value,
			fn (string $accountId): ?string => null,
		);

		$this->assertCount(1, $fileData->signers);
		$this->assertArrayHasKey('timestamp', (array)$fileData->signers[0]);
		$this->assertSame('2026-04-25T18:36:28+00:00', $fileData->signers[0]->timestamp['genTime']);
		$this->assertObjectNotHasProperty('tsa', $fileData);
	}

	#[DataProvider('providerDisplayNameResolution')]
	public function testMergeResolvesDisplayNameForAccountUid(?string $accountDisplayName, string $expected): void {
		$fileData = new \stdClass();

		$certData = [
			[
				'uid' => 'account:admin',
				'chain' => [
					[
						'name' => 'Admin Cert',
						'subject' => ['CN' => 'admin'],
					],
				],
			],
		];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => null,
			fn (string $method, string $value): string => $method . ':' . $value,
			fn (string $accountId): ?string => $accountDisplayName,
		);

		$this->assertSame($expected, $fileData->signers[0]->displayName);
	}

	public static function providerDisplayNameResolution(): array {
		return [
			'display name from lookup' => ['Admin User', 'Admin User'],
			'fallback to account id' => [null, 'admin'],
		];
	}

	#[DataProvider('providerCertificateInfoMatching')]
	public function testMergeMatchesExistingSignerByCertificateInfo(string $certificateField, string $value): void {
		$fileData = new \stdClass();
		$fileData->signers = [
			(object)[
				'signRequestId' => 88,
				'uid' => 'account:existing',
				'displayName' => 'Existing Display Name',
				'metadata' => [
					'certificate_info' => [
						$certificateField => $value,
					],
				],
			],
		];

		$certData = [
			[
				'chain' => [
					[
						$certificateField => $value,
						'subject' => ['CN' => 'Certificate CN'],
					],
				],
			],
		];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => 'resolved:uid',
			fn (string $method, string $rawValue): string => $method . ':' . $rawValue,
			fn (string $accountId): ?string => 'Overwritten Name',
		);

		$this->assertCount(1, $fileData->signers);
		$this->assertSame('account:existing', $fileData->signers[0]->uid);
		$this->assertSame('Existing Display Name', $fileData->signers[0]->displayName);
		$this->assertSame(2, $fileData->signers[0]->status);
	}

	public static function providerCertificateInfoMatching(): array {
		return [
			'match by serial number' => ['serialNumber', '1234567890'],
			'match by serial number hex' => ['serialNumberHex', 'ABCDEF01'],
			'match by hash' => ['hash', 'deadbeefcafebabe'],
		];
	}

	#[DataProvider('providerSerialNumberField')]
	public function testMergeKeepsSignerCertificateWhenAnotherIssuerReusedItsSerialNumber(string $serialNumberField): void {
		$fileData = new \stdClass();
		$fileData->signers = [
			(object)[
				'signRequestId' => 88,
				'uid' => 'account:existing',
				'displayName' => 'Existing Display Name',
				'metadata' => [
					'certificate_info' => [
						$serialNumberField => '1001',
						'hash' => 'fa0a6c77',
					],
				],
			],
		];
		$certificate = fn (string $commonName, string $subjectHash): array => [
			'chain' => [
				[
					'name' => '/CN=' . $commonName,
					$serialNumberField => '1001',
					'hash' => $subjectHash,
					'subject' => ['CN' => $commonName],
				],
			],
		];

		$this->getService()->merge(
			$fileData,
			[
				$certificate('Document Signer', 'fa0a6c77'),
				$certificate('Timestamp Authority', '0be1d2c3'),
			],
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => null,
			fn (string $method, string $rawValue): string => $method . ':' . $rawValue,
			fn (string $accountId): ?string => null,
		);

		$this->assertCount(1, $fileData->signers);
		$this->assertSame(2, $fileData->signers[0]->status);
		$this->assertSame(['/CN=Document Signer'], array_column($fileData->signers[0]->chain, 'name'));
	}

	public static function providerSerialNumberField(): array {
		return [
			'decimal serial number' => ['serialNumber'],
			'hexadecimal serial number' => ['serialNumberHex'],
		];
	}

	public function testMergePrefersCertificateNameOverSubjectCommonName(): void {
		$fileData = new \stdClass();
		$fileData->signers = [];

		$certData = [[
			'uid' => 'email:signer@example.com',
			'chain' => [[
				'name' => 'Certificate Name',
				'subject' => [
					'CN' => 'Subject Common Name',
				],
			]],
		]];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => null,
			fn (string $method, string $value): string => $method . ':' . $value,
			fn (string $accountId): ?string => null,
		);

		$this->assertSame(
			'Certificate Name',
			$fileData->signers[0]->chain[0]['displayName'],
		);
	}

	public function testSingleContractSignerRequiresNumericSignRequestId(): void {
		$service = $this->getService();
		$method = new \ReflectionMethod(
			CertificateSignersMergeService::class,
			'getSingleContractSignerIndex',
		);

		$signers = [
			(object)[
				'signRequestId' => 42,
			],
			(object)[
				'signRequestId' => 'not-numeric',
			],
		];

		$this->assertSame(
			0,
			$method->invoke($service, $signers),
		);
	}

	public function testCertificateRootCaFlagIsPromotedToSigner(): void {
		$service = $this->getService();
		$method = new \ReflectionMethod(
			CertificateSignersMergeService::class,
			'enrichSignerWithCertificateValidation',
		);

		$signer = new \stdClass();

		$method->invoke(
			$service,
			$signer,
			[
				'isLibreSignRootCA' => true,
			],
		);

		$this->assertTrue($signer->isLibreSignRootCA);
	}

	public function testMergePromotesLeafCertValidityDatesToSignerRoot(): void {
		$fileData = new \stdClass();
		$fileData->signers = [];

		$certData = [[
			'uid' => 'email:signer@example.com',
			'chain' => [[
				'subject' => ['CN' => 'Signer User'],
				'covers_entire_document' => false,
				'document_modification_state' => 'unsigned_content',
				'validFrom_time_t' => 1769644731,
				'validTo_time_t' => 1769731131,
			]],
		]];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => $cert['subject']['UID'] ?? null,
			fn (string $method, string $value): string => $method . ':' . $value,
			fn (string $accountId): ?string => null,
		);

		$this->assertCount(1, $fileData->signers);
		$signer = $fileData->signers[0];
		$this->assertSame('2026-01-28T23:58:51+00:00', $signer->valid_from);
		$this->assertSame('2026-01-29T23:58:51+00:00', $signer->valid_to);
		$this->assertSame('2026-01-28T23:58:51+00:00', $signer->chain[0]['valid_from']);
		$this->assertSame('2026-01-29T23:58:51+00:00', $signer->chain[0]['valid_to']);
		$this->assertFalse($signer->covers_entire_document);
		$this->assertSame(
			'unsigned_content',
			$signer->document_modification_state,
		);
	}

	public function testMergeDoesNotExportTopLevelTsaWithTimestampData(): void {
		$fileData = new \stdClass();
		$fileData->signers = [];

		$certData = [[
			'uid' => 'email:signer@example.com',
			'timestamp' => [
				'genTime' => new DateTime('2026-01-01T00:00:00Z'),
				'cnHints' => ['commonName' => 'tsa.example.org'],
			],
			'chain' => [[
				'subject' => ['CN' => 'Signer User'],
			]],
		]];

		$this->getService()->merge(
			$fileData,
			$certData,
			'example.com',
			'Signed',
			fn (array $cert, string $host): ?string => null,
			fn (string $method, string $value): string => $method . ':' . $value,
			fn (string $accountId): ?string => null,
		);

		$this->assertCount(1, $fileData->signers);
		$this->assertArrayHasKey('timestamp', (array)$fileData->signers[0]);
		$this->assertObjectNotHasProperty('tsa', $fileData);
	}
}
