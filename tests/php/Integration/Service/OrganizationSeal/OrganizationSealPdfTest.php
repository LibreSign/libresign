<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\OrganizationSeal;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File as LibreSignFile;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\CertificateEngine\IEngineHandler;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Handler\SignEngine\JSignPdf\JSignPdfHandler;
use OCA\Libresign\Handler\SignEngine\PhpNativeHandler;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\OrganizationSeal\OrganizationSealService;
use OCA\Libresign\Service\OrganizationSeal\OrganizationSealStore;
use OCA\Libresign\Service\Policy\Provider\OrganizationSeals\OrganizationSealsPolicy;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\L10N\IFactory as IL10NFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Organization seals applied to real PDF files with both signing engines.
 *
 * The signers and the seals are synthetic PKCS#12 credentials. Every
 * signature is verified with LibreSign's validation service and, for the
 * native engine and for JSignPdf alike, the earlier signatures must keep
 * their exact bytes.
 *
 * @group DB
 */
#[Group('DB')]
final class OrganizationSealPdfTest extends TestCase {
	private IAppConfig $appConfig;
	/** @var list<string> */
	private array $cleanupPaths = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->getMockAppConfigWithReset();
	}

	#[\Override]
	public function tearDown(): void {
		foreach ($this->cleanupPaths as $path) {
			if (is_file($path)) {
				@unlink($path);
			}
		}
		parent::tearDown();
	}

	public static function providerEngine(): array {
		return [
			'native engine' => ['native'],
			'JSignPdf' => ['jsignpdf'],
		];
	}

	#[DataProvider('providerEngine')]
	public function testASealIsAddedAfterTheSigner(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), null);

		$sealed = $this->seal($engine, $pdf, ['first']);

		$this->assertSame(2, $this->countSignatures($sealed['pdf']));
		$this->assertSame('sealed', $sealed['file']->getMetadata()[OrganizationSealService::RESULT_METADATA_KEY]['first']['status']);
		$this->assertEarlierSignaturesUntouched($pdf, $sealed['pdf']);
		$this->assertAllSignaturesValid($sealed['pdf'], 2);
	}

	#[DataProvider('providerEngine')]
	public function testSeveralSealsAreAddedInOrder(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), null);

		$sealed = $this->seal($engine, $pdf, ['first', 'second', 'third']);

		$this->assertSame(4, $this->countSignatures($sealed['pdf']));
		$this->assertEarlierSignaturesUntouched($pdf, $sealed['pdf']);
		$this->assertAllSignaturesValid($sealed['pdf'], 4);
		foreach (['first', 'second', 'third'] as $id) {
			$this->assertSame('sealed', $sealed['file']->getMetadata()[OrganizationSealService::RESULT_METADATA_KEY][$id]['status']);
		}
	}

	#[DataProvider('providerEngine')]
	public function testARetryDoesNotAddTheSameSealsAgain(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), null);
		$sealed = $this->seal($engine, $pdf, ['first', 'second']);

		$retry = $this->seal($engine, $sealed['pdf'], ['first', 'second'], $sealed['file']);

		$this->assertSame($sealed['pdf'], $retry['pdf']);
		$this->assertSame(3, $this->countSignatures($retry['pdf']));
	}

	#[DataProvider('providerEngine')]
	public function testSealsKeepTheCertificationOfTheFirstSignature(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), DocMdpLevel::CERTIFIED_FORM_FILLING);
		$this->assertSame(1, $this->countDocMdpTransforms($pdf));

		$sealed = $this->seal($engine, $pdf, ['first', 'second']);

		$this->assertSame(1, $this->countDocMdpTransforms($sealed['pdf']), 'a seal never certifies the document again');
		$this->assertSame(3, $this->countSignatures($sealed['pdf']));
		$this->assertEarlierSignaturesUntouched($pdf, $sealed['pdf']);
		$this->assertAllSignaturesValid($sealed['pdf'], 3);
	}

	#[DataProvider('providerEngine')]
	public function testNoSealIsAddedWhenTheDocumentAllowsNoChanges(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), DocMdpLevel::CERTIFIED_NO_CHANGES_ALLOWED);

		$sealed = $this->seal($engine, $pdf, ['first']);

		$this->assertSame($pdf, $sealed['pdf']);
		$this->assertSame(1, $this->countSignatures($sealed['pdf']));
		$result = $sealed['file']->getMetadata()[OrganizationSealService::RESULT_METADATA_KEY]['first'];
		$this->assertSame('failed', $result['status']);
		$this->assertSame(OrganizationSealService::ERROR_DOCMDP, $result['error']);
		$this->assertAllSignaturesValid($sealed['pdf'], 1);
	}

	#[DataProvider('providerEngine')]
	public function testASealTheOwnerMayNotUseIsNotAdded(string $engine): void {
		$pdf = $this->signWithSigner($engine, $this->simplePdf(), null);

		$sealed = $this->seal($engine, $pdf, ['first'], null, false);

		$this->assertSame($pdf, $sealed['pdf']);
		$this->assertSame(
			OrganizationSealService::ERROR_NOT_ALLOWED,
			$sealed['file']->getMetadata()[OrganizationSealService::RESULT_METADATA_KEY]['first']['error'],
		);
	}

	/**
	 * @param list<string> $sealIds
	 * @return array{pdf: string, file: LibreSignFile}
	 */
	private function seal(string $engine, string $pdf, array $sealIds, ?LibreSignFile $file = null, bool $ownerMayUseSeals = true): array {
		$credentials = [];
		foreach ($sealIds as $id) {
			$identity = $this->generatePkcs12('Seal ' . $id);
			$credentials[$id] = ['pfx' => $identity['pfx'], 'password' => $identity['password'], 'subject' => 'Seal ' . $id];
		}

		$store = $this->createMock(OrganizationSealStore::class);
		$store->method('getCredentials')->willReturnCallback(static fn (string $id): ?array => $credentials[$id] ?? null);
		$store->method('canUse')->willReturn($ownerMayUseSeals);

		if ($file === null) {
			$file = new LibreSignFile();
			$file->setUuid('seal-test-uuid');
			$file->setUserId('seal-owner');
			$file->setMetadata([
				'policy_snapshot' => [
					OrganizationSealsPolicy::KEY => [
						'effectiveValue' => json_encode($sealIds),
						'sourceScope' => 'request',
					],
				],
			]);
		}

		$engineFactory = fn (): Pkcs12Handler => $this->createEngine($engine, null);
		$arguments = [
			$this->createMock(FileMapper::class),
			$store,
			$this->createEngine($engine, null),
			\OCP\Server::get(DocMdpHandler::class),
			\OCP\Server::get(ITimeFactory::class),
			\OCP\Server::get(LoggerInterface::class),
			$engineFactory,
		];
		$service = new class(...$arguments) extends OrganizationSealService {
			public function __construct(
				FileMapper $fileMapper,
				OrganizationSealStore $sealStore,
				Pkcs12Handler $pkcs12Handler,
				DocMdpHandler $docMdpHandler,
				ITimeFactory $timeFactory,
				LoggerInterface $logger,
				private \Closure $engineFactory,
			) {
				parent::__construct($fileMapper, $sealStore, $pkcs12Handler, $docMdpHandler, $timeFactory, $logger);
			}

			#[\Override]
			protected function getEngine(): Pkcs12Handler {
				return ($this->engineFactory)();
			}
		};

		$node = $this->fileNode($pdf);
		$service->apply($file, $node);

		return ['pdf' => $node->getContent(), 'file' => $file];
	}

	private function signWithSigner(string $engine, string $pdf, ?DocMdpLevel $level): string {
		$identity = $this->generatePkcs12('Signer');
		$node = $this->fileNode($pdf);
		$this->createEngine($engine, $level)
			->setInputFile($node)
			->setCertificate($identity['pfx'])
			->setPassword($identity['password'])
			->sign();

		return $node->getContent();
	}

	private function createEngine(string $engine, ?DocMdpLevel $level): Pkcs12Handler {
		$docMdpConfigService = $this->createMock(DocMdpConfigService::class);
		$docMdpConfigService->method('isEnabled')->willReturn($level !== null);
		$docMdpConfigService->method('getLevel')->willReturn($level ?? DocMdpLevel::NOT_CERTIFIED);

		if ($engine === 'jsignpdf') {
			$jSignPdfPath = $this->appConfig->getValueString(Application::APP_ID, 'jsignpdf_path');
			if ($jSignPdfPath === '' || !is_file($jSignPdfPath) || $this->appConfig->getValueString(Application::APP_ID, 'java_path') === '') {
				$this->markTestSkipped('JSignPdf and Java are not installed');
			}
			$handler = \OCP\Server::get(JSignPdfHandler::class);
			$property = new \ReflectionProperty($handler, 'docMdpConfigService');
			$property->setValue($handler, $docMdpConfigService);
			return $handler;
		}

		$certificateEngine = $this->createMock(IEngineHandler::class);
		$certificateEngine->method('setPolicyUserIdForValidation')->willReturnSelf();
		$certificateEngine->method('isSetupOk')->willReturn(true);
		$certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$certificateEngineFactory->method('getEngine')->willReturn($certificateEngine);
		return new PhpNativeHandler(
			$this->appConfig,
			$docMdpConfigService,
			\OCP\Server::get(\OCA\Libresign\Service\SignatureTextService::class),
			\OCP\Server::get(\OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder::class),
			\OCP\Server::get(\OCA\Libresign\Service\SignatureBackgroundService::class),
			\OCP\Server::get(\OCA\Libresign\Service\Policy\PolicyService::class),
			$certificateEngineFactory,
		);
	}

	private function fileNode(string $content): File {
		$node = $this->createMock(File::class);
		$node->method('getContent')->willReturnCallback(static function () use (&$content): string {
			return $content;
		});
		$node->method('putContent')->willReturnCallback(static function (mixed $data) use (&$content): void {
			$content = (string)$data;
		});
		$node->method('fopen')->willReturnCallback(static function () use (&$content) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $content);
			rewind($stream);
			return $stream;
		});
		return $node;
	}

	private function assertAllSignaturesValid(string $pdf, int $expectedCount): void {
		$validationService = new PdfSignatureValidationService(
			$this->appConfig,
			\OCP\Server::get(IL10NFactory::class)->get(Application::APP_ID),
			\OCP\Server::get(LoggerInterface::class),
		);
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, $pdf);
		rewind($stream);
		$entries = $validationService->validateFromResource($stream);
		fclose($stream);

		$this->assertCount($expectedCount, $entries);
		foreach ($entries as $index => $entry) {
			$this->assertTrue(
				$entry['signatureValidation']['isValid'] ?? false,
				"signature #$index must be valid (reason: " . ($entry['signatureValidation']['reason'] ?? 'n/a') . ')',
			);
		}
	}

	/**
	 * A seal is an incremental update: everything the earlier signatures
	 * covered stays byte-identical at the start of the new file.
	 */
	private function assertEarlierSignaturesUntouched(string $before, string $after): void {
		$this->assertSame($before, substr($after, 0, strlen($before)));
	}

	private function countSignatures(string $pdf): int {
		return (int)preg_match_all('/\/ByteRange\s*\[/', $pdf);
	}

	private function countDocMdpTransforms(string $pdf): int {
		return (int)preg_match_all('/\/TransformMethod\s*\/DocMDP/', $pdf);
	}

	/**
	 * @return array{pfx: string, password: string}
	 */
	private function generatePkcs12(string $commonName): array {
		$configPath = tempnam(sys_get_temp_dir(), 'seal-openssl-');
		$this->cleanupPaths[] = $configPath;
		file_put_contents($configPath, <<<'CONF'
			[req]
			distinguished_name = dn
			[dn]
			[v3_ca]
			basicConstraints = critical,CA:TRUE
			keyUsage = critical,keyCertSign,cRLSign
			[signing_cert]
			basicConstraints = CA:FALSE
			keyUsage = critical,digitalSignature,nonRepudiation
			CONF);
		$options = ['config' => $configPath, 'digest_alg' => 'sha256'];
		$keyOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];

		$caKey = openssl_pkey_new($keyOptions);
		$caCsr = openssl_csr_new(['commonName' => $commonName . ' Root'], $caKey, $options);
		$caCert = openssl_csr_sign($caCsr, null, $caKey, 2, $options + ['x509_extensions' => 'v3_ca'], random_int(1, 0x7fffffff));
		$leafKey = openssl_pkey_new($keyOptions);
		$leafCsr = openssl_csr_new(['commonName' => $commonName], $leafKey, $options);
		$leafCert = openssl_csr_sign($leafCsr, $caCert, $caKey, 2, $options + ['x509_extensions' => 'signing_cert'], random_int(1, 0x7fffffff));

		$password = 'seal-' . bin2hex(random_bytes(4));
		$this->assertTrue(openssl_pkcs12_export($leafCert, $pfx, $leafKey, $password, ['extra_certs' => [$caCert]]));
		return ['pfx' => $pfx, 'password' => $password];
	}

	private function simplePdf(): string {
		$textLine = 'Organization seal test';
		$objects = [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R >>',
			4 => '<< /Length ' . strlen($textLine) . " >>\nstream\n{$textLine}\nendstream",
		];

		$pdf = "%PDF-1.4\n";
		$offsets = [];
		foreach ($objects as $number => $body) {
			$offsets[$number] = strlen($pdf);
			$pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
		}
		$xrefOffset = strlen($pdf);
		$pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
		foreach ($offsets as $offset) {
			$pdf .= sprintf("%010d 00000 n \n", $offset);
		}
		$pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
		$pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

		return $pdf;
	}
}
