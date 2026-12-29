<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningOutcomeUncertainException;
use OCA\Libresign\Exception\ExternalSigningPublicationClosedException;
use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Exception\ExternalSigningTimestampNotReadyException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnsupportedException;
use OCA\Libresign\Handler\DocMdpHandler;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Signature\ExternalPdfSigningService;
use OCA\Libresign\Service\Signature\PdfSignatureValidationService;
use OCA\Libresign\Service\Signing\External\DatabasePacketLimit;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SigningOperation;
use OCA\Libresign\Service\Signing\External\SubmissionExecutor;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Model\ActiveSignature;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\PdfContentDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningContextDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningOptionsDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignProcessException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\IDBConnection;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;

/** @group DB */
final class SigningOperationTest extends \OCA\Libresign\Tests\Integration\TestCase {
	use SyntheticSigningKeys;
	use SyntheticTimestamps;

	private const int SIGN_REQUEST_ID = 917_000_001;
	private const string ACTOR = 'sign-request:917000001';
	private const string DOCUMENT_REVISION = 'synthetic-etag';

	private IDBConnection $db;
	private ExternalIntegrationStore $integrations;
	private SessionStore $sessions;
	private ExternalPdfSigningService $pdfSigning;
	/** @var list<string> */
	private array $createdSessions = [];
	/** @var list<string> */
	private array $createdIntegrations = [];
	private RemoteCertificate $certificate;
	private \OpenSSLAsymmetricKey $key;
	private string $pdf;
	private SyntheticTimestampAuthority $timestampAuthority;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->integrations = Server::get(ExternalIntegrationStore::class);
		$features = $this->createMock(ExperimentalFeaturesService::class);
		$features->method('isEnabled')->willReturn(true);
		$this->sessions = new SessionStore($this->db, Server::get(ICrypto::class), $features, $this->integrations, new DatabasePacketLimit($this->db));
		$l10n = Server::get(IFactory::class)->get('libresign');
		$this->pdfSigning = new ExternalPdfSigningService(
			new PdfSignatureValidationService($this->getMockAppConfigWithReset(), $l10n, Server::get(LoggerInterface::class)),
			new DocMdpHandler($l10n),
		);
		[$pem, $this->key] = $this->signer();
		$this->certificate = new RemoteCertificate('synthetic-credential', new SigningCertificateDto($pem));
		$pdf = file_get_contents(dirname(__DIR__, 4) . '/fixtures/pdfs/small_valid.pdf');
		self::assertIsString($pdf);
		$this->pdf = $pdf;
		$this->timestampAuthority = new SyntheticTimestampAuthority();
	}

	#[\Override]
	public function tearDown(): void {
		try {
			foreach ($this->createdSessions as $id) {
				foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq('session_id', $qb->createNamedParameter($id)))->executeStatement();
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_ext_sign_session')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			foreach ($this->createdIntegrations as $id) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('libresign_signing_integration')
					->where($qb->expr()->eq('public_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		} finally {
			parent::tearDown();
		}
	}

	public function testOneProviderSubmissionReceivesTheSignatureWithoutReservingThePublication(): void {
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();

		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		self::assertSame(1, $provider->calls);
		self::assertSame(SessionState::SIGNATURE_RECEIVED->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);
	}

	public function testAReceivedSignatureProducesAValidatedPdfAndReservesThePublication(): void {
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		$result = $operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
			self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);

		self::assertSame(SessionState::COMPLETING->value, $result['session']['status']);
		self::assertStringStartsWith($this->pdf, $result['pdf']);
		self::assertGreaterThan(strlen($this->pdf), strlen($result['pdf']));
	}

	public function testAPdfPreparedFromTheSourceIsSignedWhileTheSourceStaysTheReference(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$preparedPdf = $this->pdf . "% footer\n";
		[$operation, $integration, $session] = $this->prepared($preparedPdf);
		self::assertSame(hash('sha256', $this->pdf), $session['documentSha256']);
		$operation->sign(new SyntheticRemoteSigner($this->key), $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		$result = $operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
			self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);

		self::assertStringStartsWith($preparedPdf, $result['pdf']);
		self::assertSame([false, true], $this->documentTimestampsOf($result['pdf']));
	}

	public function testThePreparedPdfIsTheOneCheckedForTheTimestampBeforeTheProviderSigns(): void {
		$withAnnotation = str_replace('/MediaBox', '/Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] >>] /MediaBox', $this->pdf);
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared($withAnnotation);
		$this->timestampUrl = 'https://tsa.example.org';

		$this->expectException(ExternalSigningTimestampUnsupportedException::class);
		try {
			$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
				self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		} finally {
			self::assertSame(0, $provider->calls);
		}
	}

	public function testNothingIsPreparedWhileTheTimestampServiceIsMisconfigured(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$this->timestampHostUnknown = true;

		$this->expectException(ExternalSigningTimestampNotReadyException::class);
		try {
			$this->prepared();
		} finally {
			self::assertNull($this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR));
		}
	}

	public function testAMisconfiguredTimestampServiceIsNoticedBeforeTheProviderSigns(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$sign = fn () => $operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		$this->timestampHostUnknown = true;
		try {
			$sign();
			self::fail('The signing service must not be used while the document cannot be finished');
		} catch (ExternalSigningTimestampNotReadyException) {
		}
		self::assertSame(0, $provider->calls);

		$this->timestampHostUnknown = false;
		$sign();

		self::assertSame(1, $provider->calls);
	}

	public function testThePublicationIsReservedTogetherWithTheTimestampOfTheSignedPdf(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		$result = $operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
			self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);

		self::assertSame(1, $this->timestampAuthority->calls);
		self::assertNotNull($this->sessions->documentTimestamp((string)$session['id'], self::ACTOR));
		self::assertSame([false, true], $this->documentTimestampsOf($result['pdf']));
	}

	public function testADocumentThatCannotReceiveATimestampEnabledAfterSigningReleasesTheSigner(): void {
		$this->pdf = str_replace('/MediaBox', '/Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] >>] /MediaBox', $this->pdf);
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		$this->timestampUrl = 'https://tsa.example.org';

		try {
			$operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
				self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);
			self::fail('A document must not be published without the configured timestamp');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame(SessionState::FAILED->value, $this->sessions->getForSignRequest((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR)['status']);
		self::assertNull($this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR));
		$qb = $this->db->getQueryBuilder();
		$events = $qb->select('event')->from('libresign_ext_sign_audit')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($session['id'])))
			->executeQuery()->fetchAllAssociative();
		$events = array_column($events, 'event');
		self::assertContains('released_timestamp_unsupported', $events);
		self::assertNotContains('released_after_source_change', $events);
		$this->timestampUrl = '';
		[, , $nextSession] = $this->prepared();
		self::assertNotSame($session['id'], $nextSession['id']);
	}

	public function testAnUnavailableTimestampKeepsTheReceivedSignatureForAnotherAttempt(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$this->timestampAuthority->unavailable = true;
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		$complete = fn (): array => $operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
			self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);

		try {
			$complete();
			self::fail('A document must not be published without the configured timestamp');
		} catch (ExternalSigningTimestampUnavailableException) {
		}
		self::assertSame(SessionState::SIGNATURE_RECEIVED->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);

		$this->timestampAuthority->unavailable = false;
		$result = $complete();

		self::assertSame(SessionState::COMPLETING->value, $result['session']['status']);
		self::assertSame([false, true], $this->documentTimestampsOf($result['pdf']));
		self::assertSame(1, $provider->calls);
	}

	public function testTheNextAttemptPublishesWithoutTimestampOnceTheAdministratorDisablesIt(): void {
		$this->timestampUrl = 'https://tsa.example.org';
		$this->timestampAuthority->unavailable = true;
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign(new SyntheticRemoteSigner($this->key), $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		$complete = fn (): array => $operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
			self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);
		try {
			$complete();
			self::fail('A document must not be published without the configured timestamp');
		} catch (ExternalSigningTimestampUnavailableException) {
		}

		$this->timestampUrl = '';

		self::assertSame([false], $this->documentTimestampsOf($complete()['pdf']));
	}

	/** @return list<bool> */
	private function documentTimestampsOf(string $pdf): array {
		return array_map(static fn (ActiveSignature $signature): bool => $signature->isDocumentTimestamp,
			(new PdfSignatureInventoryReader())->readFromString($pdf)->activeSignatures);
	}

	public function testAReceivedSignatureForContentRewrittenUnderTheSameRevisionIsFailed(): void {
		$provider = new SyntheticRemoteSigner($this->key);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		try {
			$operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
				self::DOCUMENT_REVISION, $this->pdf . "\n", $this->certificate->certificate->certificatePem);
			self::fail('A signature for other content must not be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		self::assertSame(SessionState::FAILED->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);
		self::assertNull($this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR));
	}

	public function testAReceivedSignatureThatFailsValidationKeepsTheSignerForTheOperator(): void {
		[, $otherKey] = $this->signer();
		$provider = new SyntheticRemoteSigner($otherKey);
		[$operation, $integration, $session] = $this->prepared();
		$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
			self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);

		try {
			$operation->completeAndReserve((string)$session['id'], self::SIGN_REQUEST_ID, self::ACTOR,
				self::DOCUMENT_REVISION, $this->pdf, $this->certificate->certificate->certificatePem);
			self::fail('A signature that fails validation must not be published');
		} catch (ExternalSigningPublicationClosedException) {
		}

		$held = $this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR);
		self::assertSame(SessionState::FAILED->value, $held['status'] ?? null);
		$this->sessions->releaseForOperator((string)$session['id'], (int)$held['revision']);
		self::assertNull($this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR));
	}

	public function testAnUncertainOutcomeIsNeverSubmittedAgain(): void {
		$provider = new SyntheticRemoteSigner($this->key, new RemoteSigningOutcomeUnknownException('timeout after sending'));
		[$operation, $integration, $session] = $this->prepared();

		try {
			$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
				self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
			self::fail('An unknown outcome must not look like a result');
		} catch (ExternalSigningOutcomeUncertainException) {
		}
		self::assertSame(SessionState::UNCERTAIN->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);

		$provider->failure = null;
		$this->expectException(ExternalSigningRevisionConflictException::class);
		try {
			$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
				self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		} finally {
			self::assertSame(1, $provider->calls);
		}
	}

	public function testAProviderThatConfirmsNothingWasSentRejectsTheSession(): void {
		$provider = new SyntheticRemoteSigner($this->key, new ExternalSigningNotSubmittedException('refused before sending'));
		[$operation, $integration, $session] = $this->prepared();

		$this->expectException(ExternalSigningNotSubmittedException::class);
		try {
			$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
				self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		} finally {
			self::assertSame(SessionState::REJECTED->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);
		}
	}

	public static function failuresThatDoNotProveNothingWasSent(): array {
		return [
			'signing library failure' => [new SignProcessException('provider error')],
			'unexpected failure' => [new \RuntimeException('provider error')],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('failuresThatDoNotProveNothingWasSent')]
	public function testAFailureThatDoesNotProveNothingWasSentLeavesTheOutcomeUncertain(\Throwable $failure): void {
		$provider = new SyntheticRemoteSigner($this->key, $failure);
		[$operation, $integration, $session] = $this->prepared();

		$this->expectException(ExternalSigningOutcomeUncertainException::class);
		try {
			$operation->sign($provider, $this->certificate, $integration, (string)$session['id'],
				self::SIGN_REQUEST_ID, self::ACTOR, self::DOCUMENT_REVISION, $this->pdf);
		} finally {
			self::assertSame(SessionState::UNCERTAIN->value, $this->sessions->get((string)$session['id'], self::ACTOR)['status']);
		}
	}

	public function testAnEllipticCurveCredentialIsPreparedWithTheAlgorithmOfItsCertificate(): void {
		[$pem] = $this->signer(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$this->certificate = new RemoteCertificate('synthetic-ec-credential', new SigningCertificateDto($pem));

		[, , $session] = $this->prepared();

		self::assertSame(SessionState::PREPARING->value, $session['status']);
		self::assertSame('synthetic-ec-credential', $session['credentialId']);
	}

	public function testACertificateThatDoesNotMatchThePreparedSignerIsRefusedBeforePreparing(): void {
		[$otherPem] = $this->signer();
		$operation = $this->operation();
		$integration = $this->integration();

		$this->expectException(\DomainException::class);
		try {
			$operation->prepare($this->certificate, $integration,
				$this->contextWith(new SigningCertificateDto($otherPem)),
				self::ACTOR, self::SIGN_REQUEST_ID, 'attempt-' . bin2hex(random_bytes(4)), self::DOCUMENT_REVISION, $this->pdf,
				new \DateTimeImmutable('+15 minutes'));
		} finally {
			self::assertNull($this->sessions->findForSignRequest(self::SIGN_REQUEST_ID, self::ACTOR));
		}
	}

	/** @return array{SigningOperation, ExternalIntegrationRecord, array<string, int|string>} */
	private function prepared(?string $preparedPdf = null): array {
		$operation = $this->operation();
		$integration = $this->integration();
		$session = $operation->prepare($this->certificate, $integration,
			$this->contextWith($this->certificate->certificate, $preparedPdf),
			self::ACTOR, self::SIGN_REQUEST_ID, 'attempt-' . bin2hex(random_bytes(4)), self::DOCUMENT_REVISION, $this->pdf,
			new \DateTimeImmutable('+15 minutes'), footer: $preparedPdf === null ? '' : 'synthetic-footer');
		$this->createdSessions[] = (string)$session['id'];
		return [$operation, $integration, $session];
	}

	private function operation(): SigningOperation {
		return new SigningOperation($this->pdfSigning, $this->sessions, new SubmissionExecutor($this->sessions),
			$this->timestamper($this->timestampAuthority));
	}

	private function integration(): ExternalIntegrationRecord {
		$record = $this->integrations->create('csc', 'Synthetic provider', ['serviceUrl' => 'https://example.invalid'], []);
		$this->createdIntegrations[] = $record->id;
		return $this->integrations->setEnabled($record->id, $record->revision, true);
	}

	private function contextWith(SigningCertificateDto $certificate, ?string $preparedPdf = null): SigningContextDto {
		return new SigningContextDto(new PdfContentDto($preparedPdf ?? $this->pdf), new SigningOptionsDto(useDefaultAppearance: false), $certificate);
	}
}
