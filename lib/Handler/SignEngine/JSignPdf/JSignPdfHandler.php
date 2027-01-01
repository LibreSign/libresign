<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine\JSignPdf;

use Imagick;
use ImagickPixel;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\SignEngine\Pkcs12Handler;
use OCA\Libresign\Helper\JavaHelper;
use OCA\Libresign\Service\DocMdp\ConfigService as DocMdpConfigService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\TemporarySignatureImageService;
use OCA\Libresign\Vendor\Jeidison\JSignPDF\JSignPDF;
use OCA\Libresign\Vendor\Jeidison\JSignPDF\Sign\JSignParam;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

class JSignPdfHandler extends Pkcs12Handler {
	private const int PAGE_FIRST = 1;
	private const int SCALE_FACTOR_MIN = 5;

	private ?JSignPDF $jSignPdf = null;
	private ?\OCA\Libresign\Vendor\Jeidison\JSignPDF\Sign\JSignParam $jSignParam = null;
	private array $parsedSignatureText = [];

	public function __construct(
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
		private SignatureTextService $signatureTextService,
		private ITempManager $tempManager,
		private SignatureBackgroundService $signatureBackgroundService,
		private PolicyService $policyService,
		protected CertificateEngineFactory $certificateEngineFactory,
		protected JavaHelper $javaHelper,
		private DocMdpConfigService $docMdpConfigService,
		private HashAlgorithmResolver $hashAlgorithmResolver,
		private TemporarySignatureImageService $temporarySignatureImageService,
	) {
	}

	public function setJSignPdf(JSignPDF $jSignPdf): void {
		$this->jSignPdf = $jSignPdf;
	}

	public function getJSignPdf(): JSignPDF {
		if (!$this->jSignPdf instanceof JSignPDF) {
			// @codeCoverageIgnoreStart
			$this->jSignPdf = new JSignPDF();
			// @codeCoverageIgnoreEnd
		}
		return $this->jSignPdf;
	}

	/**
	 * @psalm-suppress MixedReturnStatement
	 */
	public function getJSignParam(): JSignParam {
		if (!$this->jSignParam instanceof JSignParam) {
			$javaPath = $this->javaHelper->getJavaPath();
			$tempPath = $this->appConfig->getValueString(Application::APP_ID, 'jsignpdf_temp_path', sys_get_temp_dir() . DIRECTORY_SEPARATOR);
			if (!is_writable($tempPath)) {
				throw new \Exception('The path ' . $tempPath . ' is not writtable. Fix this or change the LibreSign app setting jsignpdf_temp_path to a writtable path');
			}
			$jSignPdfPath = $this->appConfig->getValueString(Application::APP_ID, 'jsignpdf_path');
			if (!is_dir($jSignPdfPath)) {
				throw new \Exception('Invalid JSignPdf path. Run occ libresign:install --jsignpdf');
			}
			$home = $this->getHome();
			$this->jSignParam = (new JSignParam())
				->setTempPath($tempPath)
				->setIsUseJavaInstalled(empty($javaPath))
				->setJavaDownloadUrl('')
				->setJSignPdfDownloadUrl('')
				->setJSignPdfPath($jSignPdfPath)
				->setJavaOptions(['-Duser.home=' . $home])
				->setEnvironmentVariables(['JSIGNPDF_HOME' => $home]);
			if (!empty($javaPath)) {
				if (!file_exists($javaPath)) {
					throw new \Exception('Invalid Java binary. Run occ libresign:install --java');
				}
				$this->jSignParam->setJavaPath($javaPath);
			}
		}
		return $this->jSignParam;
	}

	/**
	 * It's a workaround to create the folder structure that JSignPdf needs. Without
	 * this, the JSignPdf will return the follow message to all commands:
	 * > FINE Config file conf/conf.properties doesn't exists.
	 * > FINE Default property file /root/.JSignPdf doesn't exists.
	 */
	private function getHome(): string {
		$configuredHome = $this->getConfiguredHome();
		if ($configuredHome !== null) {
			return $configuredHome;
		}

		$tempFolder = $this->createJSignPdfTempFolder();
		$this->initializeJSignPdfConfigurationFiles($tempFolder);
		return $tempFolder;
	}

	private function getConfiguredHome(): ?string {
		$jSignPdfHome = $this->appConfig->getValueString(Application::APP_ID, 'jsignpdf_home', '');
		if ($jSignPdfHome && is_dir($jSignPdfHome)) {
			return $jSignPdfHome;
		}
		return null;
	}

	private function createJSignPdfTempFolder(): string {
		$jsignpdfTempFolder = $this->tempManager->getTemporaryFolder('jsignpdf');
		if (!$jsignpdfTempFolder) {
			throw new \Exception('Temporary file not accessible');
		}
		mkdir(
			directory: $jsignpdfTempFolder . '/conf',
			recursive: true
		);
		return $jsignpdfTempFolder;
	}

	private function initializeJSignPdfConfigurationFiles(string $folder): void {
		$this->createEmptyFile($folder . '/conf/conf.properties');
		$this->createEmptyFile($folder . '/.JSignPdf');
	}

	private function createEmptyFile(string $path): void {
		$file = fopen($path, 'w');
		fclose($file);
	}

	private function getCertificationLevel(): ?string {
		$level = $this->getDocMdpLevel();
		if (!$level instanceof DocMdpLevel && $this->docMdpConfigService->isEnabled()) {
			$level = $this->docMdpConfigService->getLevel();
		}

		return $level instanceof DocMdpLevel && $level->isCertifying() ? $level->name : null;
	}

	#[\Override]
	public function sign(): File {
		$this->beforeSign();

		$signedContent = $this->getSignedContent();
		$this->getInputFile()->putContent($signedContent);
		return $this->getInputFile();
	}

	#[\Override]
	public function getSignedContent(): string {
		$pdfContent = $this->getInputFile()->getContent();
		$hashAlgorithm = $this->hashAlgorithmResolver->forSignature();
		// Options only accumulate on the params, so a reused handler would carry
		// the certification level of the previous document into this one.
		$this->jSignParam = null;
		// The same goes for the text of the stamp, which names the signer.
		$this->parsedSignatureText = [];
		$param = $this->getJSignParam();
		$param->setCertificate($this->getCertificate())
			->setPdf($pdfContent)
			->setPassword($this->getPassword());

		$parameters = [];
		$certificationLevel = $this->getCertificationLevel();
		if ($certificationLevel !== null && !$this->getVisibleElements() && !$this->hasExistingSignatures($pdfContent)) {
			$parameters['-cl'] = $certificationLevel;
		}
		$parameters += $this->getTsaParameters();
		$param->addJSignParameters($parameters);
		$tsaPassword = $this->getTsaPassword();
		if ($tsaPassword !== '') {
			$param->setTsaPassword($tsaPassword);
		}

		$signed = $this->signUsingVisibleElements($pdfContent, $hashAlgorithm);
		if ($signed) {
			return $signed;
		}

		$param->addJSignParameters(['--hash-algorithm' => $hashAlgorithm]);
		$jSignPdf = $this->getJSignPdf();
		$jSignPdf->setParam($param);
		return $this->signWrapper($jSignPdf);
	}

	private function signUsingVisibleElements(string $pdfContent, string $hashAlgorithm): string {
		$visibleElements = $this->getVisibleElements();
		if ($visibleElements !== []) {
			$signed = '';
			$jSignPdf = $this->getJSignPdf();

			$renderMode = $this->signatureTextService->getRenderMode();

			$params = [
				'--l2-text' => $this->getSignatureText(),
				'-V' => null,
			];

			// When l2-text is empty, add hash-algorithm at the beginning
			if ($params['--l2-text'] === '') {
				$params = [
					'--hash-algorithm' => $hashAlgorithm,
					'--l2-text' => $params['--l2-text'],
					'-V' => null,
				];
			}

			$fontSize = $this->parseSignatureText()['templateFontSize'];
			if ($fontSize === SignatureTextPolicyValue::DEFAULT_SIGNATURE_FONT_SIZE || !$fontSize || $params['--l2-text'] === '') {
				$fontSize = 0;
			}

			$backgroundType = $this->signatureBackgroundService->getSignatureBackgroundType();
			if ($backgroundType !== 'deleted') {
				$backgroundPath = $this->signatureBackgroundService->getImagePath();
			} else {
				$backgroundPath = '';
			}

			$certificationLevel = $this->getCertificationLevel();
			$applyCertification = $certificationLevel !== null && !$this->hasExistingSignatures($pdfContent);
			$elementIndex = 0;

			$originalParam = $this->getJSignParam();

			foreach ($visibleElements as $element) {
				$elementIndex++;
				$params['-pg'] = $element->getFileElement()->getPage();
				if ($params['-pg'] <= self::PAGE_FIRST) {
					unset($params['-pg']);
				}
				$params['-llx'] = $element->getFileElement()->getLlx();
				$params['-lly'] = $element->getFileElement()->getLly();
				$params['-urx'] = $element->getFileElement()->getUrx();
				$params['-ury'] = $element->getFileElement()->getUry();

				$scaleFactor = $this->getScaleFactor($params['-urx'] - $params['-llx']);
				if ($fontSize) {
					$params['--font-size'] = $fontSize * $scaleFactor;
				}

				$backgroundPathForElement = $backgroundPath
					? $this->prepareBackgroundForPdf($backgroundPath, $this->normalizeScaleFactor($scaleFactor))
					: '';

				$signatureImagePath = $element->getTempFile();
				$this->temporarySignatureImageService->requireAvailable($signatureImagePath);
				if ($backgroundType === 'deleted') {
					if ($renderMode === SignerElementsService::RENDER_MODE_SIGNAME_AND_DESCRIPTION) {
						$params['--render-mode'] = SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION;
						$params['--img-path'] = $this->createTextImage(
							width: ($params['-urx'] - $params['-llx']),
							height: ($params['-ury'] - $params['-lly']),
							fontSize: $this->signatureTextService->getSignatureFontSize() * $scaleFactor,
							scaleFactor: $this->normalizeScaleFactor($scaleFactor),
						);
					} elseif ($signatureImagePath) {
						$params['--bg-path'] = $signatureImagePath;
					}
				} elseif ($params['--l2-text'] === '') {
					if ($backgroundPathForElement && $signatureImagePath) {
						$params['--bg-path'] = $this->mergeBackgroundWithSignature(
							$backgroundPathForElement,
							$signatureImagePath,
							$this->normalizeScaleFactor($scaleFactor),
						);
					} elseif ($backgroundPathForElement) {
						$params['--bg-path'] = $backgroundPathForElement;
					} elseif ($signatureImagePath) {
						$params['--bg-path'] = $signatureImagePath;
					}
				} else {
					if ($renderMode === SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION) {
						$params['--render-mode'] = SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION;
						$params['--bg-path'] = $backgroundPathForElement;
						if ($signatureImagePath) {
							$params['--img-path'] = $signatureImagePath;
						}
					} elseif ($renderMode === SignerElementsService::RENDER_MODE_SIGNAME_AND_DESCRIPTION) {
						$params['--render-mode'] = SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION;
						$params['--bg-path'] = $backgroundPathForElement;
						$params['--img-path'] = $this->createTextImage(
							width: (int)(($params['-urx'] - $params['-llx']) / 2),
							height: $params['-ury'] - $params['-lly'],
							fontSize: $this->signatureTextService->getSignatureFontSize() * $scaleFactor,
							scaleFactor: $this->normalizeScaleFactor($scaleFactor),
						);

					} else {
						$params['--bg-path'] = $backgroundPathForElement;
					}
				}

				// Only add hash-algorithm at the end if l2-text is not empty
				if ($params['--l2-text'] !== '') {
					$params['--hash-algorithm'] = $hashAlgorithm;
				}

				$param = clone $originalParam;
				if ($applyCertification && $elementIndex === 1) {
					$param->addJSignParameters(['-cl' => $certificationLevel]);
				}
				$param->addJSignParameters($this->toJSignParameters($params));
				$param->setPdf($pdfContent);
				$jSignPdf->setParam($param);
				$signed = $this->signWrapper($jSignPdf);
				$pdfContent = $signed;
			}
			return $signed;
		}
		return '';
	}

	private function getScaleFactor(float $width): float {
		$systemWidth = $this->signatureTextService->getFullSignatureWidth();
		if (!$systemWidth) {
			return 1;
		}
		return $width / $systemWidth;
	}

	private function normalizeScaleFactor(float $scaleFactor): float {
		return max($scaleFactor, self::SCALE_FACTOR_MIN);
	}

	#[\Override]
	public function readCertificate(): array {
		$normalizedCertificate = null;
		$result = $this->certificateEngineFactory
			->getEngine()
			->readCertificate(
				$this->getCertificate(),
				$this->getPassword(),
				$normalizedCertificate,
			);

		if ($normalizedCertificate !== null) {
			$this->setCertificate($normalizedCertificate);
		}
		return $result;
	}

	private function createTextImage(int $width, int $height, float $fontSize, float $scaleFactor): string {
		$params = $this->getSignatureParams();
		if (!empty($params['SignerCommonName'])) {
			$commonName = $params['SignerCommonName'];
		} else {
			$certificateData = $this->readCertificate();
			$commonName = $certificateData['subject']['CN'] ?? throw new \RuntimeException('Certificate must have a Common Name (CN) in subject field');
		}
		$content = $this->signatureTextService->signerNameImage(
			text: $commonName,
			width: $width,
			height: $height,
			fontSize: $fontSize,
			scale: $scaleFactor,
		);

		$tmpPath = $this->tempManager->getTemporaryFile('_text_image.png');
		if (!$tmpPath) {
			throw new \Exception('Temporary file not accessible');
		}
		file_put_contents($tmpPath, $content);
		return $tmpPath;
	}

	private function mergeBackgroundWithSignature(string $backgroundPath, string $signaturePath, float $scaleFactor): string {
		if (!extension_loaded('imagick')) {
			throw new \Exception('Extension imagick is not loaded.');
		}
		$baseWidth = $this->signatureTextService->getFullSignatureWidth();
		$baseHeight = $this->signatureTextService->getFullSignatureHeight();

		$canvasWidth = round($baseWidth * $scaleFactor);
		$canvasHeight = round($baseHeight * $scaleFactor);

		$background = new Imagick($backgroundPath);
		$signature = new Imagick($signaturePath);

		$background->setImageFormat('png');
		$signature->setImageFormat('png');

		$background->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
		$signature->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);

		$background->resizeImage(
			(int)$canvasWidth,
			(int)$canvasHeight,
			Imagick::FILTER_LANCZOS,
			1,
			true
		);

		$signature->resizeImage(
			(int)$canvasWidth,
			(int)$canvasHeight,
			Imagick::FILTER_LANCZOS,
			1,
			true
		);

		$canvas = new Imagick();
		$canvas->newImage((int)$canvasWidth, (int)$canvasHeight, new ImagickPixel('transparent'));
		$canvas->setImageFormat('png32');
		$canvas->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);

		$bgX = (int)(($canvasWidth - $background->getImageWidth()) / 2);
		$bgY = (int)(($canvasHeight - $background->getImageHeight()) / 2);
		$canvas->compositeImage($background, Imagick::COMPOSITE_OVER, $bgX, $bgY);

		$sigX = (int)(($canvasWidth - $signature->getImageWidth()) / 2);
		$sigY = (int)(($canvasHeight - $signature->getImageHeight()) / 2);
		$canvas->compositeImage($signature, Imagick::COMPOSITE_OVER, $sigX, $sigY);

		$tmpPath = $this->tempManager->getTemporaryFile('_merged.png');
		if (!$tmpPath) {
			throw new \Exception('Temporary file not accessible');
		}
		$canvas->writeImage($tmpPath);

		$canvas->clear();
		$background->clear();
		$signature->clear();

		return $tmpPath;
	}

	private function prepareBackgroundForPdf(string $backgroundPath, float $scaleFactor): string {
		if (!extension_loaded('imagick')) {
			throw new \Exception('Extension imagick is not loaded.');
		}
		$baseWidth = $this->signatureTextService->getFullSignatureWidth();
		$baseHeight = $this->signatureTextService->getFullSignatureHeight();

		$canvasWidth = (int)round($baseWidth * $scaleFactor);
		$canvasHeight = (int)round($baseHeight * $scaleFactor);

		$background = new Imagick($backgroundPath);
		$background->setImageFormat('png');
		$background->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
		$background->resizeImage(
			$canvasWidth,
			$canvasHeight,
			Imagick::FILTER_LANCZOS,
			1,
			true
		);

		$canvas = new Imagick();
		$canvas->newImage($canvasWidth, $canvasHeight, new ImagickPixel('transparent'));
		$canvas->setImageFormat('png32');
		$canvas->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);

		$bgX = (int)(($canvasWidth - $background->getImageWidth()) / 2);
		$bgY = (int)(($canvasHeight - $background->getImageHeight()) / 2);
		$canvas->compositeImage($background, Imagick::COMPOSITE_OVER, $bgX, $bgY);

		$tmpPath = $this->tempManager->getTemporaryFile('_background.png');
		if (!$tmpPath) {
			throw new \Exception('Temporary file not accessible');
		}
		$canvas->writeImage($tmpPath);

		$canvas->clear();
		$background->clear();

		return $tmpPath;
	}

	private function parseSignatureText(): array {
		if (!$this->parsedSignatureText) {
			$params = $this->getSignatureParams();
			$template = $this->signatureTextService->getTemplate();
			$params['ServerSignatureDate'] = $this->shouldUseJSignTimestampPlaceholder($template)
				? '${timestamp}'
				: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
					->format(\DateTimeInterface::ATOM);
			$this->parsedSignatureText = $this->signatureTextService->parse(context: $params);
		}
		return $this->parsedSignatureText;
	}

	private function shouldUseJSignTimestampPlaceholder(string $template): bool {
		if (!preg_match_all('/{{\s*(.*?)\s*}}/s', $template, $matches)) {
			return true;
		}

		$hasPlainServerSignatureDate = false;
		foreach ($matches[1] as $expression) {
			if (!str_contains($expression, 'ServerSignatureDate')) {
				continue;
			}
			if (trim($expression) === 'ServerSignatureDate') {
				$hasPlainServerSignatureDate = true;
				continue;
			}
			// Any transformation (for example Twig date filter) requires a real date value.
			return false;
		}

		return $hasPlainServerSignatureDate;
	}

	public function getSignatureText(): string {
		$renderMode = $this->signatureTextService->getRenderMode();
		if ($renderMode !== SignerElementsService::RENDER_MODE_GRAPHIC_ONLY) {
			return $this->parseSignatureText()['parsed'];
		}
		return '';
	}

	/**
	 * Options with a null value are flags. Every other value reaches the
	 * wrapper as a string; the wrapper escapes it for the shell.
	 *
	 * @param array<string, string|int|float|null> $params
	 * @return array<array-key, string>
	 */
	private function toJSignParameters(array $params): array {
		$parameters = [];
		foreach ($params as $option => $value) {
			if ($value === null) {
				$parameters[] = $option;
				continue;
			}
			$parameters[$option] = (string)$value;
		}
		return $parameters;
	}

	/**
	 * @return array<string, string>
	 */
	private function getTsaParameters(): array {
		$tsaSettings = $this->getTsaSettings();
		if (empty($tsaSettings['url'])) {
			return [];
		}

		$params = [
			'--tsa-server-url' => $tsaSettings['url'],
			'--tsa-hash-algorithm' => $this->hashAlgorithmResolver->forTsa(),
		];
		if ($tsaSettings['policy_oid']) {
			$params['--tsa-policy-oid'] = $tsaSettings['policy_oid'];
		}
		if ($this->getTsaPassword() !== '') {
			$params['--tsa-authentication'] = 'PASSWORD';
			$params['--tsa-user'] = $tsaSettings['username'];
		}

		return $params;
	}

	/**
	 * The TSA password never goes to the command line: the wrapper writes it
	 * to the stdin of JSignPdf.
	 */
	private function getTsaPassword(): string {
		$tsaSettings = $this->getTsaSettings();
		if (empty($tsaSettings['url']) || $tsaSettings['auth_type'] !== 'basic' || empty($tsaSettings['username'])) {
			return '';
		}
		return $this->appConfig->getValueString(Application::APP_ID, TsaPolicy::PASSWORD_APP_CONFIG_KEY, '');
	}

	/**
	 * @return array{url: string, policy_oid: string, auth_type: string, username: string, hash_algorithm: string}
	 */
	private function getTsaSettings(): array {
		$resolved = $this->policyService->resolve(TsaPolicy::KEY)->getEffectiveValue();
		return TsaPolicyValue::decode($resolved);
	}

	private function signWrapper(JSignPDF $jSignPDF): string {
		try {
			return $jSignPDF->sign();
		} catch (\Throwable $th) {
			$errorMessage = $th->getMessage();

			// Log before the checks below: they throw, and the original message
			// from JSignPdf is the only place where the real cause is described.
			$this->logger->error('Error at JSignPdf side. LibreSign can not do nothing. Follow the error message: ' . $errorMessage);

			$this->checkTsaError($errorMessage);
			$this->checkMissingGlyphsError($errorMessage);

			throw new \Exception($errorMessage, previous: $th);
		}
	}

	private function checkTsaError(string $errorMessage): void {
		$tsaErrors = ['TSAClientBouncyCastle', 'UnknownHostException', 'Invalid TSA'];
		$isTsaError = false;
		foreach ($tsaErrors as $error) {
			if (str_contains($errorMessage, $error)) {
				$isTsaError = true;
				break;
			}
		}

		if ($isTsaError) {
			$rejectionMessage = $this->getTsaRejectionMessage($errorMessage);
			if ($rejectionMessage !== null) {
				throw new LibresignException($rejectionMessage);
			}

			if (str_contains($errorMessage, 'Invalid TSA') && preg_match("/Invalid TSA '([^']+)'/", $errorMessage, $matches)) {
				$friendlyMessage = 'Timestamp Authority (TSA) service is unavailable. Check DNS/network/firewall connectivity from this server: ' . $matches[1];
			} else {
				$friendlyMessage = 'Timestamp Authority (TSA) service error.' . "\n"
					. 'Check TSA endpoint and DNS/network/firewall connectivity from this server.';
			}
			throw new LibresignException($friendlyMessage);
		}
	}

	/**
	 * An HTTP status in the JSignPdf output means that the TSA was reached and
	 * answered: the request was rejected. Reporting DNS/network/firewall in this
	 * case sends whoever is debugging to the wrong place.
	 */
	private function getTsaRejectionMessage(string $errorMessage): ?string {
		if (!preg_match('/HTTP response code: (?<status>\d{3})(?: for URL: (?<url>[^\s"\',]+))?/', $errorMessage, $matches)) {
			return null;
		}

		$endpoint = isset($matches['url']) ? ': ' . $matches['url'] : '.';
		return 'Timestamp Authority (TSA) rejected the request with HTTP status ' . $matches['status'] . $endpoint . "\n"
			. 'The server was reached, so this is not a DNS/network/firewall problem.' . "\n"
			. 'Check what the authority expects: hash algorithm, policy OID and authentication.';
	}

	/**
	 * JSignPdf refuses to sign when its fonts have no glyph for a character of
	 * the visible text, and suggests a menu that only its desktop app has. The
	 * wrapper reports the output of JSignPdf as JSON.
	 */
	private function checkMissingGlyphsError(string $errorMessage): void {
		if (!preg_match('/can not display these characters of the visible signature text: (?<characters>.+?)\. Choose a TrueType font/su', $errorMessage, $matches)) {
			return;
		}

		$characters = json_decode('"' . $matches['characters'] . '"') ?? $matches['characters'];
		throw new LibresignException(
			'The visible signature has characters that no available font can display: ' . $characters . "\n"
			. 'Ask the administrator to remove them from the signature text or to use a stamp without text.',
		);
	}
}
