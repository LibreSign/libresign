<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Service\Signature\PreparedExternalOperation;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreparedStateCodecTest extends TestCase {
	private const string CERTIFICATE = "-----BEGIN CERTIFICATE-----\nsynthetic-public-data\n-----END CERTIFICATE-----";

	/** @return array<string, int|string> */
	private static function validData(): array {
		return [
			'version' => PreparedStateCodec::FORMAT,
			'inputBase64' => base64_encode('synthetic-digest'),
			'inputType' => SigningInputType::Digest->value,
			'digestAlgorithm' => HashAlgorithm::Sha256->value,
			'signatureAlgorithm' => SignatureAlgorithm::RsaPkcs1V15->value,
			'signatureEncoding' => SignatureEncoding::RsaPkcs1->value,
			'state' => 'opaque-server-side-preparation',
			'preparationInputSha256' => hash('sha256', 'synthetic-pdf'),
			'certificatePem' => self::CERTIFICATE,
			'visibleSignature' => '',
			'connection' => '[]',
			'preparationInputLength' => '13',
			'footer' => '',
		];
	}

	private static function prepared(string $state = 'opaque-server-side-preparation'): PreparedExternalOperation {
		$data = self::validData();
		return new PreparedExternalOperation(
			new PreparedExternalSignature(
				new ExternalSigningPayload(
					(string)$data['inputBase64'],
					SigningInputType::Digest,
					HashAlgorithm::Sha256,
					SignatureAlgorithm::RsaPkcs1V15,
					SignatureEncoding::RsaPkcs1,
				),
				$state,
			),
			(string)$data['preparationInputSha256'],
			(int)$data['preparationInputLength'],
		);
	}

	public function testRoundTripPreservesExactlyThePreparedOperationAndPinnedCertificate(): void {
		$prepared = self::prepared();

		$json = PreparedStateCodec::encode($prepared, self::CERTIFICATE);
		self::assertSame(self::validData(), json_decode($json, true, 16, JSON_THROW_ON_ERROR));
		self::assertEquals($prepared, PreparedStateCodec::decode($json));
		self::assertSame(self::CERTIFICATE, PreparedStateCodec::pinnedCertificate($json));
	}

	/** @return array<string, array{string}> */
	public static function invalidStates(): array {
		$valid = self::validData();
		$cases = [
			'unsupported schema version' => array_replace($valid, ['version' => 2]),
			'missing state' => array_diff_key($valid, ['state' => true]),
			'missing pinned certificate' => array_diff_key($valid, ['certificatePem' => true]),
			'empty pinned certificate' => array_replace($valid, ['certificatePem' => '']),
			'oversized pinned certificate' => array_replace($valid, ['certificatePem' => str_repeat('c', 16385)]),
			'field order changed' => array_reverse($valid, true),
			'non-string state' => array_replace($valid, ['state' => 123]),
			'empty opaque state' => array_replace($valid, ['state' => '']),
			'invalid base64' => array_replace($valid, ['inputBase64' => '***']),
			'invalid document hash' => array_replace($valid, ['preparationInputSha256' => str_repeat('z', 64)]),
			'length of the prepared PDF that is not a number' => array_replace($valid, ['preparationInputLength' => '-1']),
			'unknown signature algorithm' => array_replace($valid, ['signatureAlgorithm' => 'invented']),
		];
		$values = [
			'malformed JSON' => ['{"version":1'],
			'JSON list instead of object' => ['[]'],
			'JSON scalar instead of object' => ['null'],
		];
		foreach ($cases as $label => $value) {
			$values[$label] = [json_encode($value, JSON_THROW_ON_ERROR)];
		}
		return $values;
	}

	#[DataProvider('invalidStates')]
	public function testUntrustedStoredStateIsRejectedWithoutLeakingItsContents(string $json): void {
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Prepared signing session cannot be restored');
		PreparedStateCodec::decode($json);
	}

	public function testTheVisibleSignatureUsedInThePreparationIsKept(): void {
		$json = PreparedStateCodec::encode(self::prepared(), self::CERTIFICATE, 'synthetic-visible-signature');

		self::assertSame('synthetic-visible-signature', PreparedStateCodec::visibleSignature($json));
	}

	public function testAPreparationStoredWithoutThatInformationHadNoVisibleSignature(): void {
		self::assertSame('', PreparedStateCodec::visibleSignature(json_encode(array_diff_key(self::validData(), ['visibleSignature' => true, 'connection' => true, 'preparationInputLength' => true, 'footer' => true]), JSON_THROW_ON_ERROR)));
	}

	public function testTheFooterPolicyUsedInThePreparationIsKept(): void {
		$json = PreparedStateCodec::encode(self::prepared(), self::CERTIFICATE, footer: 'synthetic-footer');

		self::assertSame('synthetic-footer', PreparedStateCodec::footer($json));
	}

	public function testAPreparationStoredWithoutThatInformationHadNoFooter(): void {
		self::assertSame('', PreparedStateCodec::footer(json_encode(array_diff_key(self::validData(), ['footer' => true]), JSON_THROW_ON_ERROR)));
	}

	public function testAPreparationStoredWithoutTheLengthOfItsPdfIsStillRestored(): void {
		$json = json_encode(array_diff_key(self::validData(), ['preparationInputLength' => true, 'footer' => true]), JSON_THROW_ON_ERROR);

		self::assertSame(0, PreparedStateCodec::decode($json)->preparationInputLength);
	}

	public function testAPreparationStoredBeforeTheFooterKeepsTheSignerConnection(): void {
		$stored = array_replace(self::validData(), ['connection' => '{"remote-address":"192.0.2.10"}']);
		$json = json_encode(array_diff_key($stored, ['preparationInputLength' => true, 'footer' => true]), JSON_THROW_ON_ERROR);

		self::assertSame(['remote-address' => '192.0.2.10'], PreparedStateCodec::connection($json));
		self::assertSame('', PreparedStateCodec::footer($json));
	}

	public function testPinnedCertificateIsRejectedFromUntrustedState(): void {
		$this->expectException(\UnexpectedValueException::class);
		PreparedStateCodec::pinnedCertificate(json_encode(array_diff_key(self::validData(), ['certificatePem' => true]), JSON_THROW_ON_ERROR));
	}

	#[DataProvider('invalidCertificates')]
	public function testEncodingRejectsInvalidPinnedCertificate(string $certificatePem): void {
		$this->expectException(\InvalidArgumentException::class);
		PreparedStateCodec::encode(self::prepared(), $certificatePem);
	}

	/** @return array<string, array{string}> */
	public static function invalidCertificates(): array {
		return [
			'empty' => [''],
			'oversized' => [str_repeat('c', 16385)],
		];
	}

	private static function validJsonOfLength(int $bytes): string {
		$data = self::validData();
		$data['state'] = '';
		$data['state'] = str_repeat('x', $bytes - strlen(json_encode($data, JSON_THROW_ON_ERROR)));
		return json_encode($data, JSON_THROW_ON_ERROR);
	}

	public function testDecodingAcceptsAValidStateAtTheSizeLimit(): void {
		$json = self::validJsonOfLength(PreparedStateCodec::MAX_JSON_BYTES);

		$this->assertSame(PreparedStateCodec::MAX_JSON_BYTES, strlen($json));
		$this->assertSame(json_decode($json, true)['state'], PreparedStateCodec::decode($json)->upstream->state);
	}

	public function testDecodingRejectsAValidStateOneByteOverTheSizeLimit(): void {
		$json = self::validJsonOfLength(PreparedStateCodec::MAX_JSON_BYTES + 1);

		$this->expectException(\UnexpectedValueException::class);
		PreparedStateCodec::decode($json);
	}

	public function testEncodingRejectsOversizedOpaquePreparation(): void {
		$this->expectException(ExternalSigningPreparationTooLargeException::class);
		PreparedStateCodec::encode(self::prepared(str_repeat('x', PreparedStateCodec::MAX_JSON_BYTES)), self::CERTIFICATE);
	}

	public function testEncodingRejectsAnOversizedPreparationWithoutSerializingIt(): void {
		$script = <<<'PHP'
			require $argv[1];
			$payload = new OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload(
				base64_encode('synthetic-digest'),
				OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType::Digest,
				OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm::Sha256,
				OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm::RsaPkcs1V15,
				OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding::RsaPkcs1,
			);
			$prepared = new OCA\Libresign\Service\Signature\PreparedExternalOperation(
				new OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PreparedExternalSignature($payload, str_repeat('x', 40 * 1024 * 1024)),
				hash('sha256', 'synthetic-pdf'),
			);
			try {
				OCA\Libresign\Service\Signing\External\PreparedStateCodec::encode($prepared, 'synthetic-certificate');
			} catch (InvalidArgumentException) {
				echo 'rejected';
			}
			PHP;
		$process = new \Symfony\Component\Process\Process([
			PHP_BINARY, '-d', 'memory_limit=64M', '-r', $script, dirname(__DIR__, 6) . '/vendor/autoload.php',
		]);
		$process->run();

		$this->assertSame('rejected', $process->getOutput(), $process->getErrorOutput());
	}

	/** @return array<string, array{PreparedExternalOperation}> */
	public static function unrestorablePreparations(): array {
		$valid = self::validData();
		$payload = static fn (string $inputBase64): ExternalSigningPayload => new ExternalSigningPayload(
			$inputBase64, SigningInputType::Digest, HashAlgorithm::Sha256, SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1,
		);
		return [
			'empty opaque state' => [new PreparedExternalOperation(new PreparedExternalSignature($payload((string)$valid['inputBase64']), ''), (string)$valid['preparationInputSha256'])],
			'invalid base64 input' => [new PreparedExternalOperation(new PreparedExternalSignature($payload('***'), 'opaque'), (string)$valid['preparationInputSha256'])],
			'invalid document hash' => [new PreparedExternalOperation(new PreparedExternalSignature($payload((string)$valid['inputBase64']), 'opaque'), str_repeat('z', 64))],
		];
	}

	#[DataProvider('unrestorablePreparations')]
	public function testEncodingRefusesAPreparationThatCouldNotBeRestored(PreparedExternalOperation $prepared): void {
		$this->expectException(\InvalidArgumentException::class);
		PreparedStateCodec::encode($prepared, self::CERTIFICATE);
	}

	public function testANewPreparationAcceptsAPdfAtTheBudget(): void {
		PreparedStateCodec::assertSourceSize(PreparedStateCodec::MAX_SOURCE_BYTES);
		self::assertSame(PreparedStateCodec::MAX_SOURCE_BYTES, 4 * 1024 * 1024);
	}

	public function testANewPreparationRejectsAPdfOneByteOverTheBudget(): void {
		$this->expectException(ExternalSigningPreparationTooLargeException::class);
		PreparedStateCodec::assertSourceSize(PreparedStateCodec::MAX_SOURCE_BYTES + 1);
	}
}
