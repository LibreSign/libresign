<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Controller;

use OCA\Libresign\Controller\ExternalSigningWorkflowController;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\DocMdp\CertificationLevelResolver;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\SignatureStampContext;
use OCA\Libresign\Service\Signature\SignerIdentity;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Service\SignatureBackgroundService;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignatureTextService;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\Signing\External\ContextFactory;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SigningOperation;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCA\Libresign\Tests\Integration\Service\Signing\External\ExternalSigningScenario;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticCredentialDiscovery;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticRemoteSigner;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticRemoteSigningProviders;
use OCA\Libresign\Tests\Integration\Service\Signing\External\SyntheticTimestampAuthority;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * @group DB
 */
final class ExternalSigningWorkflowControllerTest extends AppDataTestCase {
	use ExternalSigningScenario;

	private const array SESSION_FIELDS = ['id', 'status', 'revision', 'integrationId', 'credentialId', 'certificateSha256', 'expiresAt'];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->setUpScenario();
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->tearDownScenario();
		} finally {
			parent::tearDown();
		}
	}

	public function testAGuestSignsThroughTheApiWithoutReceivingPrivateSessionData(): void {
		$controller = $this->controller();

		$available = $controller->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);
		$started = $controller->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-attempt');
		$session = $started->getData()['session'];
		$continued = $controller->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $session['id']);

		self::assertSame(Http::STATUS_OK, $available->getStatus());
		self::assertSame(['signing-credential'], array_column($available->getData()['credentials'], 'id'));
		self::assertSame(Http::STATUS_OK, $started->getStatus());
		self::assertSame(self::SESSION_FIELDS, array_keys($session));
		self::assertSame('preparing', $session['status']);
		self::assertSame(Http::STATUS_OK, $continued->getStatus());
		self::assertSame(self::SESSION_FIELDS, array_keys($continued->getData()['session']));
		self::assertSame('completed', $continued->getData()['session']['status']);
		self::assertSame(['status', 'sessionId', 'signedNodeId', 'signedHash'], array_keys($continued->getData()['publication']));
	}

	public function testAnUncertainOutcomeIsAcceptedWithoutRetrying(): void {
		$this->providers->signer->failure = new RemoteSigningOutcomeUnknownException('timeout after sending');
		$controller = $this->controller();
		$session = $controller->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-uncertain')->getData()['session'];

		$first = $controller->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $session['id']);
		$second = $controller->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $session['id']);

		self::assertSame(Http::STATUS_ACCEPTED, $first->getStatus());
		self::assertSame(Http::STATUS_ACCEPTED, $second->getStatus());
		self::assertSame('uncertain', $second->getData()['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAProviderThatIsDownBeforeSubmissionIsReportedAsUnavailable(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with(self::anything(), ['exceptionClass' => ExternalSigningRequestNotSentException::class]);
		$logger->expects(self::never())->method('error');
		$controller = $this->controller(logger: $logger);
		$session = $controller->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-provider-down')->getData()['session'];
		$this->providers->discovery->beforeListing = static fn (): never => throw new ExternalSigningRequestNotSentException('connection refused');

		$response = $controller->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $session['id']);

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertSame(['error' => 'external_signing_provider_unavailable'], $response->getData());
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testTheStatusOfASignerWithoutASessionIsEmpty(): void {
		$response = $this->controller()->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['session' => null], $response->getData());
	}

	public function testASigningTokenInTheQueryStringIsRejectedBeforeAnyWork(): void {
		$response = $this->controller(query: 'token=' . self::SIGNING_CODE)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(0, $this->providers->discovery->calls);
	}

	public function testAnAuthenticatedRequestWithoutCsrfProtectionIsForbidden(): void {
		$response = $this->controller(user: $this->createMock(IUser::class), csrf: false)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(0, $this->providers->discovery->calls);
	}

	/** @return array<string, array{string}> */
	public static function endpointsThatCheckTheSigningCode(): array {
		return ['availability' => ['availability'], 'start' => ['start'], 'continue' => ['continue'], 'status' => ['status']];
	}

	#[DataProvider('endpointsThatCheckTheSigningCode')]
	public function testAWrongSigningCodeIsForbiddenWithItsOwnErrorAndThrottled(string $endpoint): void {
		$controller = $this->controller();
		$uuid = $this->signRequest->getUuid();
		$response = match ($endpoint) {
			'availability' => $controller->availability($uuid, 'emailToken', self::GUEST, '000000', $this->integration->id),
			'start' => $controller->start($uuid, 'emailToken', self::GUEST, '000000', $this->integration->id, 'signing-credential', 'wrong-code-attempt'),
			'continue' => $controller->continue($uuid, 'emailToken', self::GUEST, '000000', str_repeat('a', 32)),
			'status' => $controller->status($uuid, 'emailToken', self::GUEST, '000000'),
		};

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['error' => 'external_signing_invalid_code'], $response->getData());
		self::assertTrue($response->isThrottled());
		self::assertSame(['signRequestUuid' => $uuid], $response->getThrottleMetadata());
		self::assertSame(0, $this->providers->discovery->calls);
	}

	public function testAnAcceptedCodeClearsTheThrottledAttemptsOfItsOwnRequestOnly(): void {
		$throttler = $this->createMock(IThrottler::class);
		$throttler->expects(self::once())->method('resetDelay')
			->with('198.51.100.7', 'libresign_external_signing_code', ['signRequestUuid' => $this->signRequest->getUuid()]);

		$response = $this->controller(throttler: $throttler)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testAFailureToClearTheThrottledAttemptsDoesNotHideASuccessfulCall(): void {
		$throttler = $this->createMock(IThrottler::class);
		$throttler->method('resetDelay')->willThrowException(new \RuntimeException('bruteforce table unavailable'));

		$response = $this->controller(throttler: $throttler)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['signing-credential'], array_column($response->getData()['credentials'], 'id'));
	}

	public function testARefusedCodeKeepsTheThrottledAttempts(): void {
		$throttler = $this->createMock(IThrottler::class);
		$throttler->expects(self::never())->method('resetDelay');

		$response = $this->controller(throttler: $throttler)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, '000000', $this->integration->id);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAnIdentityThatIsNotTheSignerIsForbiddenWithoutBlamingTheCode(): void {
		$response = $this->controller()->availability($this->signRequest->getUuid(), 'emailToken', 'someone-else@example.com', self::SIGNING_CODE, $this->integration->id);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['error' => 'External signing authorization required'], $response->getData());
		self::assertFalse($response->isThrottled());
	}

	public function testAnUnknownSessionIsNotFound(): void {
		$response = $this->controller()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, str_repeat('a', 32));

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testAPdfOverThePreparationBudgetIsABadRequestWithAClearError(): void {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . str_repeat("\n", PreparedStateCodec::MAX_SOURCE_BYTES));

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-large');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_preparation_too_large'], $response->getData());
	}

	public function testAPreparationTheDatabaseCannotStoreIsABadRequestThatTellsTheAdministratorWhy(): void {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . str_repeat("\n", 1024 * 1024));
		$this->overwriteService(DatabasePacketLimit::class, new class(Server::get(IDBConnection::class)) extends DatabasePacketLimit {
			#[\Override]
			public function bytes(): int {
				return 1024 * 1024;
			}
		});
		$appContainer = \OC::$server->getRegisteredAppContainer('libresign');
		$this->overwriteService(SessionStore::class, $appContainer->resolve(SessionStore::class));
		$this->overwriteService(SigningOperation::class, $appContainer->resolve(SigningOperation::class));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('max_allowed_packet'), $this->callback(
				static fn (array $context): bool => $context['limitBytes'] === 1024 * 1024 && $context['requiredBytes'] > 2 * 1024 * 1024,
			));

		try {
			$response = $this->controller(logger: $logger)->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'api-packet');
		} finally {
			$this->restoreService(SigningOperation::class);
			$this->restoreService(SessionStore::class);
			$this->restoreService(DatabasePacketLimit::class);
		}

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_preparation_too_large'], $response->getData());
	}

	public function testAnUnavailableTimestampServiceIsReportedAndTellsTheAdministratorWhy(): void {
		$authority = new SyntheticTimestampAuthority();
		$authority->unavailable = true;
		$this->useTimestampAuthority($authority);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('timestamp'), ['reason' => 'Synthetic timestamp authority is unavailable']);
		$controller = $this->controller(logger: $logger);
		$session = $controller->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-timestamp')->getData()['session'];

		$response = $controller->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $session['id']);

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertSame(['error' => 'external_signing_timestamp_unavailable'], $response->getData());
	}

	public function testAWrongTimestampAddressIsReportedBeforeThePreparation(): void {
		$this->timestampHostUnknown = true;
		$this->useTimestampAuthority(new SyntheticTimestampAuthority());
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('timestamp'), ['reason' => 'Synthetic timestamp host is unknown']);

		$response = $this->controller(logger: $logger)->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-timestamp-address');

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertSame(['error' => 'external_signing_timestamp_not_ready'], $response->getData());
		self::assertSame(0, $this->sessionCount());
	}

	public function testADocumentThatCannotBeTimestampedIsABadRequestWithItsOwnError(): void {
		$this->useTimestampAuthority(new SyntheticTimestampAuthority());
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$bodies = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] >>] >>'];
		$pdf = "%PDF-1.4\n";
		$entries = '';
		foreach ($bodies as $index => $body) {
			$entries .= sprintf("%010d 00000 n \n", strlen($pdf));
			$pdf .= ($index + 1) . " 0 obj\n$body\nendobj\n";
		}
		$node->putContent($pdf . "xref\n0 4\n0000000000 65535 f \n{$entries}trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n");

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-timestamp-document');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_timestamp_unsupported'], $response->getData());
	}

	public function testAMissingDrawnSignatureIsABadRequestWithItsOwnError(): void {
		$field = $this->visibleField();

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-missing-drawing', [], $field->getId() . ':1:100:50:200:100');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_visible_signature_missing'], $response->getData());
	}

	public function testAFieldThatIsNoLongerOfTheSignerIsABadRequestWithItsOwnError(): void {
		$this->visibleField();

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-foreign-element', [['documentElementId' => PHP_INT_MAX, 'profileNodeId' => 1]]);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_visible_signature_outdated'], $response->getData());
	}

	public function testAStampTheFontCannotWriteIsABadRequestWithItsOwnError(): void {
		[$certificatePem, $key] = $this->signer(commonName: '山田太郎');
		$this->useProviders(new SyntheticRemoteSigningProviders(
			new SyntheticCredentialDiscovery([new RemoteCertificate('signing-credential', new SigningCertificateDto($certificatePem))]),
			new SyntheticRemoteSigner($key),
		));
		$field = $this->visibleField();

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-stamp-text', [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]], $field->getId() . ':1:100:50:200:100');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_stamp_text_unsupported'], $response->getData());
	}

	public function testAStampTemplateThatCannotBeUsedIsABadRequestWithItsOwnError(): void {
		$field = $this->visibleField();
		$signatureText = $this->createMock(SignatureTextService::class);
		$signatureText->method('getRenderMode')->willReturn(SignerElementsService::RENDER_MODE_GRAPHIC_AND_DESCRIPTION);
		$signatureText->method('parse')->willThrowException(new LibresignException('The template of the stamp is not supported'));
		$this->overwriteService(ContextFactory::class, new ContextFactory(
			Server::get(SignerIdentity::class),
			Server::get(IUserSession::class),
			Server::get(CertificationLevelResolver::class),
			Server::get(SignatureStampContext::class),
			new VisibleSignatureAppearance($signatureText, new SignatureStampAppearanceBuilder($signatureText), Server::get(SignatureBackgroundService::class)),
		));

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-stamp-template', [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]], $field->getId() . ':1:100:50:200:100');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_stamp_unusable'], $response->getData());
	}

	public function testAFooterThatCannotBeAddedIsABadRequestWithItsOwnError(): void {
		$this->stampFootersWith(static fn (): string => throw new \RuntimeException('Failed to merge the PDF with the footer.'));

		$response = $this->controller()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'api-footer');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'external_signing_footer_failed'], $response->getData());
	}

	public function testTheApiDoesNotExistWhileExperimentalFeaturesAreOff(): void {
		$response = $this->controller(experimental: false)
			->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame(0, $this->providers->discovery->calls);
	}

	private function controller(string $query = '', ?IUser $user = null, bool $csrf = true, bool $experimental = true, ?LoggerInterface $logger = null, ?IThrottler $throttler = null): ExternalSigningWorkflowController {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('198.51.100.7');
		$request->method('getRequestUri')->willReturn('/ocs/v2.php/apps/libresign/api/v1/signing/external/request' . ($query === '' ? '' : '?' . $query));
		$request->method('passesCSRFCheck')->willReturn($csrf);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn($experimental);
		return new ExternalSigningWorkflowController($request, $session, $features, $this->workflow(), $logger ?? Server::get(LoggerInterface::class), $throttler ?? $this->createMock(IThrottler::class));
	}
}
