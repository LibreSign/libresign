<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\File as FileEntity;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\DocMdpLevel;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Exception\ExternalSigningFooterFailedException;
use OCA\Libresign\Exception\ExternalSigningNotSubmittedException;
use OCA\Libresign\Exception\ExternalSigningPreparationTooLargeException;
use OCA\Libresign\Exception\ExternalSigningProviderUnavailableException;
use OCA\Libresign\Exception\ExternalSigningRequestNotSentException;
use OCA\Libresign\Exception\ExternalSigningTimestampUnavailableException;
use OCA\Libresign\Exception\ExternalSigningVisibleSignatureMissingException;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\RequestMetadataService;
use OCA\Libresign\Service\Signing\External\DocumentSource;
use OCA\Libresign\Service\Signing\External\PreparedStateCodec;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SignerConnection;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCA\Libresign\Vendor\LibreSign\PdfSignatureValidator\Parser\PdfSignatureInventoryReader;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\RemoteSigningOutcomeUnknownException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Domain\Exception\SignerException;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\UUIDUtil;

/**
 * @group DB
 */
final class WorkflowTest extends AppDataTestCase {
	use ExternalSigningScenario;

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

	public function testAnAuthorizedGuestListsOnlyIntegrationsThatAProviderServes(): void {
		$second = $this->enabledIntegration('Second remote service');

		$listed = $this->workflow()->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		self::assertContains(['id' => $this->integration->id, 'name' => 'Remote signing service', 'driverId' => CscDriver::ID, 'personalAuthorization' => false], $listed['integrations']);
		self::assertContains(['id' => $second->id, 'name' => 'Second remote service', 'driverId' => CscDriver::ID, 'personalAuthorization' => false], $listed['integrations']);
		self::assertSame([], $listed['credentials']);

		$this->useProviders($this->providersRefusingEveryIntegration());
		$unsupported = $this->workflow()->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		self::assertSame([], $unsupported['integrations']);
	}

	public function testAnAuthorizedGuestDiscoversPreparesContinuesAndPublishesOnce(): void {
		$workflow = $this->workflow();

		$available = $workflow->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);
		self::assertSame(['signing-credential'], array_column($available['credentials'], 'id'));

		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'first-attempt');
		self::assertSame(SessionState::PREPARING->value, $session['status']);

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
		self::assertGreaterThan(0, $result['publication']['signedNodeId']);
		self::assertSame(1, $this->providers->signer->calls);
		self::assertTrue(Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->hasCompletedSigning());
	}

	public function testThePublishedSignatureCarriesTheCertificateChainOfTheProvider(): void {
		[$issuerPem] = $this->signer(commonName: 'Synthetic issuing authority');
		$this->providers = new SyntheticRemoteSigningProviders(
			new SyntheticCredentialDiscovery([new RemoteCertificate('signing-credential', new SigningCertificateDto($this->signerPem, [$issuerPem]))]),
			new SyntheticRemoteSigner($this->signerKey),
		);
		$this->useProviders($this->providers);

		$signedPdf = $this->signedByTheGuest('certificate-chain');

		self::assertStringContainsString(bin2hex($this->derOf($issuerPem)), $signedPdf);
	}

	public function testTheFirstExternalSignatureCertifiesTheDocumentWithTheLevelOfTheRequest(): void {
		$files = Server::get(FileMapper::class);
		$file = $files->getById((int)$this->signRequest->getFileId());
		$file->setDocmdpLevelEnum(DocMdpLevel::CERTIFIED_FORM_FILLING);
		$file->setMetadata(array_merge($file->getMetadata() ?? [], ['policy_snapshot' => [DocMdpPolicy::KEY => ['effectiveValue' => 2]]]));
		$files->update($file);

		$signedPdf = $this->signedByTheGuest('certifying-signature');

		$inventory = (new PdfSignatureInventoryReader())->readFromString($signedPdf);
		self::assertSame(1, $inventory->activeSignatureCount);
		self::assertSame(DocMdpLevel::CERTIFIED_FORM_FILLING->value, $inventory->docMdpPermission?->value);
	}

	public function testThePublishedPdfCarriesTheConfiguredDocumentTimestamp(): void {
		$authority = new SyntheticTimestampAuthority();
		$this->useTimestampAuthority($authority);

		$signatures = (new PdfSignatureInventoryReader())->readFromString($this->signedByTheGuest('timestamped'))->activeSignatures;

		self::assertCount(2, $signatures);
		self::assertFalse($signatures[0]->isDocumentTimestamp);
		self::assertTrue($signatures[1]->isDocumentTimestamp);
		self::assertSame(1, $authority->calls);
	}

	public function testContinuingAfterTheTimestampServiceRecoversPublishesWithoutSigningAgain(): void {
		$authority = new SyntheticTimestampAuthority();
		$authority->unavailable = true;
		$this->useTimestampAuthority($authority);
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'timestamp-recovery');
		$continue = fn (): array => $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		try {
			$continue();
			self::fail('A document must not be published without the configured timestamp');
		} catch (ExternalSigningTimestampUnavailableException) {
		}

		$authority->unavailable = false;

		self::assertSame(SessionState::COMPLETED->value, $continue()['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAForgedPreparationIsRefusedWhenTheSignerHasTwoVisibleSignatureElements(): void {
		$this->visibleField();
		$this->visibleField();

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'forged-preparation');
			self::fail('A signer with two visible signature elements must sign natively');
		} catch (ExternalSigningAccessDeniedException) {
			self::assertSame(0, $this->providers->signer->calls);
			self::assertSame([], $this->providers->integrationsUsed);
		}
	}

	public function testThePublishedPdfShowsTheSignatureTheSignerDrew(): void {
		$field = $this->visibleField();

		$signedPdf = $this->signedByTheGuest('visible-signature', [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]], $field->getId() . ':1:100:50:200:100');

		self::assertSame(1, (new PdfSignatureInventoryReader())->readFromString($signedPdf)->activeSignatureCount);
		self::assertSame(1, preg_match('~/Rect\s*\[([^\]]+)\]~', $signedPdf, $field));
		self::assertSame([100.0, 100.0, 200.0, 50.0], array_map(static fn (string $edge): float => round((float)$edge), explode(' ', $field[1])));
		self::assertStringContainsString('/n2 ', $signedPdf);
		self::assertGreaterThan(0, substr_count($signedPdf, '/Subtype/Image'));
	}

	public function testThePublishedPdfIsTheSourceWithTheFooterAndTheSignature(): void {
		$stampedPdfs = [];
		$this->stampFootersWith(static function (string $input, string $stamp) use (&$stampedPdfs): string {
			self::assertStringStartsWith('%PDF-', $stamp);
			return $stampedPdfs[] = $input . '% footer ' . bin2hex(random_bytes(8)) . "\n";
		});
		$source = $this->publishedPdf();

		$signedPdf = $this->signedByTheGuest('footer');

		self::assertCount(1, $stampedPdfs);
		self::assertStringStartsWith($source, $stampedPdfs[0]);
		self::assertStringStartsWith($stampedPdfs[0], $signedPdf);
		self::assertSame(1, (new PdfSignatureInventoryReader())->readFromString($signedPdf)->activeSignatureCount);
	}

	public function testTheSessionBindsTheSourcePdfWhenTheSignedOneCarriesTheFooterAndTheConnection(): void {
		$this->stampFootersWith(static fn (string $input): string => $input . "% footer\n");
		$stampContexts = $this->recordStampContexts();
		$field = $this->visibleField();
		$elements = [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]];
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(CollectMetadataPolicy::KEY, true));
		try {
			$connection = $this->createMock(RequestMetadataService::class);
			$connection->method('collectMetadata')->willReturn(['remote-address' => '192.0.2.10', 'user-agent' => 'Synthetic browser']);
			$this->overwriteService(SignerConnection::class, new SignerConnection($this->policies, $connection));
			$source = $this->publishedPdf();
			$workflow = $this->workflow();
			$uuid = $this->signRequest->getUuid();

			$session = $workflow->start($uuid, 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'footer-and-connection', $elements, $field->getId() . ':1:100:50:200:100');
			$workflow->continue($uuid, 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		} finally {
			$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->clearSystem(CollectMetadataPolicy::KEY));
		}

		self::assertSame(hash('sha256', $source), $session['documentSha256']);
		self::assertStringStartsWith($source . "% footer\n", $this->publishedPdf());
		self::assertSame(['192.0.2.10'], array_column($stampContexts->getArrayCopy(), 'SignerIP'));
		self::assertSame(['Synthetic browser'], array_column($stampContexts->getArrayCopy(), 'SignerUserAgent'));
		$metadata = Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->getMetadata() ?? [];
		self::assertSame('192.0.2.10', $metadata['remote-address']);
	}

	/** @return array<string, array{array<string, bool>, array<string, bool>}> */
	public static function footerPolicyChanges(): array {
		return [
			'the footer changed' => [['enabled' => true], ['enabled' => true, 'writeQrcodeOnFooter' => false]],
			'the footer was turned off' => [['enabled' => true], ['enabled' => false]],
			'the footer was turned on' => [['enabled' => false], ['enabled' => true]],
		];
	}

	/**
	 * @param array<string, bool> $preparedWith
	 * @param array<string, bool> $changedTo
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('footerPolicyChanges')]
	public function testAPreparationWithAnOutdatedFooterIsDiscardedBeforeSigning(array $preparedWith, array $changedTo): void {
		$this->stampFootersWith(static fn (string $input): string => $input . "% footer\n");
		$this->storeFooterPolicy($preparedWith);
		$session = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'outdated-footer');
		$this->storeFooterPolicy($changedTo);

		$continued = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::EXPIRED->value, $continued['session']['status']);
		self::assertNull($continued['publication']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testASignerAddedWhileTheFooterWasCreatedDiscardsThePreparation(): void {
		$signRequests = Server::get(SignRequestMapper::class);
		$addedSigner = null;
		$this->stampFootersWith(function (string $input) use ($signRequests, &$addedSigner): string {
			$signer = new SignRequest();
			$signer->setFileId($this->signRequest->getFileId());
			$signer->setUuid(UUIDUtil::getUUID());
			$signer->setDisplayName('Added signer');
			$signer->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
			$addedSigner = $signRequests->insert($signer);
			return $input . "% footer\n";
		});
		try {
			$session = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'added-signer');

			$continued = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

			self::assertSame(SessionState::EXPIRED->value, $continued['session']['status']);
			self::assertSame(0, $this->providers->signer->calls);
		} finally {
			if ($addedSigner instanceof \OCA\Libresign\Db\SignRequest) {
				$signRequests->delete($addedSigner);
			}
		}
	}

	public function testAnExpiredPreparationIsClosedWithoutSigningAndAllowsAnotherAttempt(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'expired-attempt');
		$this->moveExpiryToThePast((string)$session['id']);

		$continued = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::EXPIRED->value, $continued['session']['status']);
		self::assertNull($continued['publication']);
		self::assertSame(0, $this->providers->signer->calls);

		$another = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'another-attempt');
		$completed = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$another['id']);

		self::assertSame(SessionState::COMPLETED->value, $completed['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAPreparationOfAnEditedIntegrationIsClosedWithoutSigning(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'edited-integration');
		$this->asAdmin(function (): void {
			$current = $this->store->get($this->integration->id);
			$this->store->update($current->id, $current->revision, 'Renamed remote service', $current->configuration);
		});

		$continued = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::EXPIRED->value, $continued['session']['status']);
		self::assertNull($continued['publication']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testAFooterThatFailsStopsThePreparationBeforeAnyProviderCall(): void {
		$this->stampFootersWith(static fn (): string => throw new \RuntimeException('Failed to merge the PDF with the footer.'));

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'failed-footer');
			self::fail('The document must not be prepared without its footer');
		} catch (ExternalSigningFooterFailedException) {
		}
		self::assertSame(0, $this->providers->discovery->calls);
		self::assertSame(0, $this->sessionCount());
	}

	public function testTheDrawnSignatureIsAskedBeforeAnyProviderCall(): void {
		$field = $this->visibleField();

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'missing-drawing', [], $field->getId() . ':1:100:50:200:100');
			self::fail('The signature must not be prepared without the drawing');
		} catch (ExternalSigningVisibleSignatureMissingException) {
		}
		self::assertSame(0, $this->providers->discovery->calls);
		self::assertSame(0, $this->sessionCount());
	}

	public function testASecondFieldPlacedAfterThePreparationStopsTheSubmission(): void {
		$field = $this->visibleField();
		$session = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'second-field', [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]], $field->getId() . ':1:100:50:200:100');
		$this->visibleField();

		try {
			$this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			self::fail('A document with two fields must not be sent to the signing service');
		} catch (ExternalSigningAccessDeniedException) {
			self::assertSame(0, $this->providers->signer->calls);
		}
	}

	/** @return array<string, array{bool, string}> */
	public static function changesAfterThePreparation(): array {
		return [
			'a field placed for a signer who had none' => [false, 'place'],
			'the field moved' => [true, 'move'],
			'the field removed' => [true, 'remove'],
			'the drawing removed' => [true, 'remove drawing'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('changesAfterThePreparation')]
	public function testAPreparationWithAnOutdatedVisibleSignatureIsDiscardedBeforeSigning(bool $startsWithField, string $change): void {
		$fields = Server::get(FileElementMapper::class);
		$field = $startsWithField ? $this->visibleField() : null;
		$elements = $field instanceof \OCA\Libresign\Db\FileElement ? [['documentElementId' => $field->getId(), 'profileNodeId' => $this->drawnSignature()]] : [];
		$session = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'outdated-visible-signature', $elements, $field instanceof \OCA\Libresign\Db\FileElement ? $field->getId() . ':1:100:50:200:100' : '');
		if (!$field instanceof \OCA\Libresign\Db\FileElement) {
			$this->visibleField();
		} elseif ($change === 'move') {
			$field->setLlx(110);
			$fields->update($field);
		} elseif ($change === 'remove') {
			$fields->delete($field);
		} else {
			$this->deleteDrawnSignatures();
		}

		$continued = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::EXPIRED->value, $continued['session']['status']);
		self::assertNull($continued['publication']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	/** @return array<string, array{bool, string, array<string, string>}> */
	public static function collectedConnections(): array {
		return [
			'allowed by the policy' => [true, 'Synthetic browser', ['remote-address' => '192.0.2.10', 'user-agent' => 'Synthetic browser']],
			'browser that does not identify itself' => [true, '', ['remote-address' => '192.0.2.10']],
			'not allowed by the policy' => [false, 'Synthetic browser', []],
		];
	}

	public function testARejectedAttemptCannotReplaceTheConnectionOfThePublishedSession(): void {
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(CollectMetadataPolicy::KEY, true));
		try {
			$connection = $this->createMock(RequestMetadataService::class);
			$connection->method('collectMetadata')->willReturn(
				['remote-address' => '192.0.2.10', 'user-agent' => 'First browser'],
				['remote-address' => '192.0.2.11', 'user-agent' => 'Second browser'],
			);
			$this->overwriteService(SignerConnection::class, new SignerConnection($this->policies, $connection));
			$workflow = $this->workflow();
			$uuid = $this->signRequest->getUuid();
			$session = $workflow->start($uuid, 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'first-browser');
			try {
				$workflow->start($uuid, 'emailToken', self::GUEST, self::SIGNING_CODE,
					$this->integration->id, 'signing-credential', 'second-browser');
				self::fail('A competing preparation must be rejected');
			} catch (\DomainException) {
			}
			$mapper = Server::get(SignRequestMapper::class);
			self::assertArrayNotHasKey('remote-address', $mapper->getByIdUncached($this->signRequest->getId())->getMetadata() ?? []);
			$workflow->continue($uuid, 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			$metadata = $mapper->getByIdUncached($this->signRequest->getId())->getMetadata();
			self::assertSame('192.0.2.10', $metadata['remote-address']);
			self::assertSame('First browser', $metadata['user-agent']);
		} finally {
			$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->clearSystem(CollectMetadataPolicy::KEY));
		}
	}

	/** @param array<string, string> $expected */
	#[\PHPUnit\Framework\Attributes\DataProvider('collectedConnections')]
	public function testPublicationRecordsThePreparingConnectionWhenThePolicyAllows(bool $allowed, string $browser, array $expected): void {
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(CollectMetadataPolicy::KEY, $allowed));
		$connection = $this->createMock(RequestMetadataService::class);
		$connection->method('collectMetadata')->willReturn(['remote-address' => '192.0.2.10', 'user-agent' => $browser]);
		$this->overwriteService(SignerConnection::class, new SignerConnection($this->policies, $connection));
		try {
			$this->signedByTheGuest('collected-metadata');
		} finally {
			$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->clearSystem(CollectMetadataPolicy::KEY));
		}

		$metadata = Server::get(SignRequestMapper::class)->getById($this->signRequest->getId())->getMetadata() ?? [];
		self::assertEquals($expected, array_intersect_key($metadata, ['remote-address' => true, 'user-agent' => true]));
		self::assertArrayHasKey('external_signing', $metadata);
	}

	public function testContinuingAPublishedSessionAgainReportsItWithoutSigningAgain(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'repeated-continue');
		$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		$repeated = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $repeated['session']['status']);
		self::assertNull($repeated['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testASignatureReceivedByAConcurrentContinuationIsPublishedInsteadOfLeftPending(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'concurrent-continuation');
		$this->providers->discovery->beforeListing = function () use ($session): void {
			$this->receiveSignatureFor($session);
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
	}

	/** @return array<string, array{string, SessionState, int}> */
	public static function movesByAnotherRequest(): array {
		return [
			'the signature was already received' => ['receive', SessionState::COMPLETED, 1],
			'the signature was already submitted' => ['submit', SessionState::SIGNING_PENDING, 0],
			'the attempt expired' => ['expire', SessionState::EXPIRED, 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('movesByAnotherRequest')]
	public function testAContinuationReportsTheStatusAnotherRequestLeftBehind(string $move, SessionState $expected, int $publications): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'moved-after-reading');
		// Runs after the continuation has read the session as unsubmitted.
		$this->providers->beforeSupportCheck = function () use ($session, $move): void {
			match ($move) {
				'receive' => $this->receiveSignatureFor($session),
				'submit' => $this->claimSigningOf($session),
				'expire' => $this->expireAsTheCleanupDoes((string)$session['id']),
			};
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame($expected->value, $result['session']['status']);
		self::assertSame($publications, $result['publication'] === null ? 0 : 1);
		self::assertSame(0, $this->providers->signer->calls);
	}

	/** @return array<string, array{\Throwable}> */
	public static function providerFailuresBeforeSubmission(): array {
		return [
			'request not sent' => [new ExternalSigningRequestNotSentException('connection refused')],
			'unusable answer' => [new SignerException('CSC transport failed.')],
		];
	}

	#[DataProvider('providerFailuresBeforeSubmission')]
	public function testAProviderThatIsDownBeforeSubmissionKeepsThePreparationForAnotherTry(\Throwable $failure): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'provider-down');
		$this->providers->discovery->beforeListing = static fn (): never => throw $failure;

		try {
			$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			self::fail('The unavailable provider was not reported');
		} catch (ExternalSigningProviderUnavailableException $unavailable) {
			self::assertSame($failure, $unavailable->getPrevious());
		}
		self::assertSame(0, $this->providers->signer->calls);

		$retried = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame($session['id'], $retried['session']['id']);
		self::assertSame(SessionState::COMPLETED->value, $retried['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAProviderThatGoesDownDuringAConcurrentContinuationIsNotReportedAsNothingSigned(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'down-after-concurrent-signature');
		$this->providers->discovery->beforeListing = function () use ($session): never {
			$this->receiveSignatureFor($session);
			throw new ExternalSigningRequestNotSentException('connection refused');
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
	}

	public function testATimestampPreflightFailureReconcilesAConcurrentSignature(): void {
		$this->useTimestampAuthority(new SyntheticTimestampAuthority());
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'timestamp-down-after-concurrent-signature');
		$this->beforeTimestampCheck = function () use ($session): never {
			$this->receiveSignatureFor($session);
			throw new LibresignException('Synthetic timestamp host is unknown');
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertIsArray($result['publication']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testADocumentThatCannotBeTimestampedReconcilesAConcurrentSignature(): void {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($this->pdfWithAnnotationWrittenInsideThePage());
		$this->useTimestampAuthority(new SyntheticTimestampAuthority());
		$this->timestampUrl = '';
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'untimestampable-after-concurrent-signature');
		$this->timestampUrl = 'https://tsa.example.org';
		$this->beforeTimestampCheck = function () use ($session): void {
			$this->receiveSignatureFor($session);
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::FAILED->value, $result['session']['status']);
		self::assertNull($result['publication']);
	}

	private function pdfWithAnnotationWrittenInsideThePage(): string {
		$bodies = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Annots [<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] >>] >>'];
		$pdf = "%PDF-1.4\n";
		$entries = '';
		foreach ($bodies as $index => $body) {
			$entries .= sprintf("%010d 00000 n \n", strlen($pdf));
			$pdf .= ($index + 1) . " 0 obj\n$body\nendobj\n";
		}
		return $pdf . "xref\n0 4\n0000000000 65535 f \n{$entries}trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
	}

	public function testAReceivedSignatureForADocumentThatChangedIsClosedAsFailed(): void {
		$received = $this->receivedSignature('received-before-the-document-changed');
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . "\n");
		$workflow = $this->workflow();

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$received['id']);
		$again = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$received['id']);

		self::assertSame(SessionState::FAILED->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(SessionState::FAILED->value, $again['session']['status']);
	}

	public function testAReceivedSignatureThatFailsValidationIsClosedAsFailed(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'invalid-signature-received');
		$this->providers->signer->returnedSignature = str_repeat("\x01", 256);

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$again = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::FAILED->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(SessionState::FAILED->value, $again['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testADocumentThatChangesWhileTheProviderSignsIsReportedAsFailedOnTheFirstContinue(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'document-changes-while-signing');
		$this->providers->signer->whileSigning = function (): void {
			$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
			$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
			self::assertInstanceOf(File::class, $node);
			$node->putContent($node->getContent() . "\n");
		};

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::FAILED->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAPreparedSessionIsNotSubmittedWhenTheCodeIsNoLongerValid(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'code-not-valid-on-continue');

		try {
			$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, 'wrong-code', (string)$session['id']);
			self::fail('A wrong code must not submit the prepared session');
		} catch (ExternalSigningAccessDeniedException) {
		}

		self::assertSame(0, $this->providers->signer->calls);
		$stored = Server::get(SessionStore::class)->get((string)$session['id'], 'sign-request:' . $this->signRequest->getId());
		self::assertSame(SessionState::PREPARING->value, $stored['status']);
	}

	public function testADocumentThatIsAnEnvelopeChildIsRefusedBeforeAnyProviderCall(): void {
		$this->putTheDocumentInsideAnEnvelope();

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'envelope-child');
			self::fail('An envelope child must not be prepared');
		} catch (ExternalSigningAccessDeniedException) {
		}

		self::assertSame(0, $this->providers->signer->calls);
		self::assertSame(0, $this->providers->discovery->calls);
	}

	public function testAnEnvelopeChildIsNotOfferedAnyIntegrationOrCredential(): void {
		$this->putTheDocumentInsideAnEnvelope();
		$workflow = $this->workflow();

		$integrations = $workflow->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		$credentials = $workflow->availability($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id);

		self::assertSame(['integrations' => [], 'credentials' => []], $integrations);
		self::assertSame(['integrations' => [], 'credentials' => []], $credentials);
		self::assertSame(0, $this->providers->discovery->calls);
	}

	public function testASignerWhoLosesAccessWhileTheProviderSignsIsDeniedBeforeThePublicationIsReserved(): void {
		$userSession = Server::get(IUserSession::class);
		$accountSigner = $this->account('workflow-account-signer');
		$accountSigner->setSystemEMailAddress('two-factor-guest@example.org');
		$userSession->setUser($accountSigner);
		$this->signRequest = $this->emailAndAccountSignRequest('two-factor-guest@example.org', self::SIGNING_CODE, 'workflow-account-signer');
		$this->signRequestIds[] = $this->signRequest->getId();
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', 'two-factor-guest@example.org', self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'access-lost-while-signing');
		$this->providers->signer->whileSigning = static fn () => $userSession->setUser(null);

		try {
			$workflow->continue($this->signRequest->getUuid(), 'emailToken', 'two-factor-guest@example.org', self::SIGNING_CODE, (string)$session['id']);
			self::fail('The signer was not denied');
		} catch (ExternalSigningAccessDeniedException) {
		}

		self::assertSame(1, $this->providers->signer->calls);
		$stored = Server::get(SessionStore::class)->get((string)$session['id'], 'sign-request:' . $this->signRequest->getId());
		self::assertSame(SessionState::SIGNATURE_RECEIVED->value, $stored['status']);
	}

	public function testASignerWhoCannotSignAnymoreIsDeniedBeforeThePublicationIsReserved(): void {
		$userSession = Server::get(IUserSession::class);
		$accountSigner = $this->account('workflow-account-signer');
		$accountSigner->setSystemEMailAddress('two-factor-guest@example.org');
		$userSession->setUser($accountSigner);
		$this->signRequest = $this->emailAndAccountSignRequest('two-factor-guest@example.org', self::SIGNING_CODE, 'workflow-account-signer');
		$this->signRequestIds[] = $this->signRequest->getId();
		$received = $this->receivedSignature('denied-before-reservation', 'two-factor-guest@example.org');
		$userSession->setUser(null);

		try {
			$this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', 'two-factor-guest@example.org', self::SIGNING_CODE, (string)$received['id']);
			self::fail('The signer was not denied');
		} catch (ExternalSigningAccessDeniedException) {
		}

		$session = Server::get(SessionStore::class)->get((string)$received['id'], 'sign-request:' . $this->signRequest->getId());
		self::assertSame(SessionState::SIGNATURE_RECEIVED->value, $session['status']);
	}

	public function testACredentialThatWasNotDiscoveredIsRejectedBeforePreparing(): void {
		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'forged-credential', 'forged-attempt');
			self::fail('A credential the provider did not offer must not be prepared');
		} catch (\InvalidArgumentException) {
		}
		self::assertSame(0, $this->providers->signer->calls);
		self::assertSame(0, $this->sessionCount());
	}

	public function testAnUncertainOutcomeIsReportedAndNeverSubmittedAgain(): void {
		$this->providers->signer->failure = new RemoteSigningOutcomeUnknownException('timeout after sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'uncertain-attempt');

		$first = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->providers->signer->failure = null;
		$second = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $first['session']['status']);
		self::assertSame(SessionState::UNCERTAIN->value, $second['session']['status']);
		self::assertNull($second['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testASignatureThatCannotBeStoredLeavesTheOutcomeUncertainInsteadOfPending(): void {
		$this->providers->signer->returnedSignature = '';
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'unstorable-signature');

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testAPreparationForADocumentThatChangedIsClosedAndTheSignerCanStartAgain(): void {
		$workflow = $this->workflow();
		$stale = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'before-the-document-changed');
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . "\n");

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$stale['id']);
		$fresh = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'after-the-document-changed');

		self::assertSame(SessionState::EXPIRED->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(0, $this->providers->signer->calls);
		self::assertSame(SessionState::PREPARING->value, $fresh['status']);
	}

	public function testAPreparationForADocumentRewrittenWithoutANewRevisionIsClosed(): void {
		$workflow = $this->workflow();
		$stale = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'before-the-document-was-rewritten');
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$revision = $node->getEtag();
		$node->putContent($node->getContent() . "\n");
		$node->getStorage()->getCache()->update($node->getId(), ['etag' => $revision]);

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$stale['id']);

		self::assertSame(SessionState::EXPIRED->value, $result['session']['status']);
		self::assertNull($result['publication']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testASignerWhoCannotSignAnymoreCannotCloseAnOutdatedPreparation(): void {
		$userSession = Server::get(IUserSession::class);
		$accountSigner = $this->account('workflow-account-signer');
		$accountSigner->setSystemEMailAddress('two-factor-guest@example.org');
		$userSession->setUser($accountSigner);
		$this->signRequest = $this->emailAndAccountSignRequest('two-factor-guest@example.org', self::SIGNING_CODE, 'workflow-account-signer');
		$this->signRequestIds[] = $this->signRequest->getId();
		$prepared = $this->workflow()->start($this->signRequest->getUuid(), 'emailToken', 'two-factor-guest@example.org', self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'outdated-but-unauthorized');
		$userSession->setUser(null);
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . "\n");

		try {
			$this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', 'two-factor-guest@example.org', self::SIGNING_CODE, (string)$prepared['id']);
			self::fail('The signer was not denied');
		} catch (ExternalSigningAccessDeniedException) {
		}

		$session = Server::get(SessionStore::class)->get((string)$prepared['id'], 'sign-request:' . $this->signRequest->getId());
		self::assertSame(SessionState::PREPARING->value, $session['status']);
	}

	public function testAProviderThatConfirmsNothingWasSentLetsTheSignerStartAgain(): void {
		$this->providers->signer->failure = new ExternalSigningNotSubmittedException('refused before sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'refused-attempt');

		$refused = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->providers->signer->failure = null;
		$again = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'second-attempt');

		self::assertSame(SessionState::REJECTED->value, $refused['session']['status']);
		self::assertSame(SessionState::PREPARING->value, $again['status']);
		self::assertNotSame($session['id'], $again['id']);
	}

	public function testAnotherSignerCannotContinueTheSession(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'owned-attempt');
		$other = $this->guestSignRequest('workflow-other-guest@example.org');

		try {
			$workflow->continue($other->getUuid(), 'emailToken', 'workflow-other-guest@example.org', self::SIGNING_CODE, (string)$session['id']);
			self::fail('A session must not be continued by another signer');
		} catch (\OutOfBoundsException) {
		}
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testTheApplicationRefusesToStartAnIntegrationThatNoProviderServes(): void {
		$this->useProviders($this->providersRefusingEveryIntegration());

		$this->expectException(\DomainException::class);
		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'unsupported-attempt');
		} finally {
			self::assertSame(0, $this->sessionCount());
		}
	}

	/** @return array<string, array{string}> */
	public static function integrationWithdrawals(): array {
		return [
			'disabled' => ['disable'],
			'deleted' => ['delete'],
		];
	}

	private function withdrawIntegration(string $withdrawal): void {
		$this->asAdmin(function () use ($withdrawal): void {
			$current = $this->store->get($this->integration->id);
			match ($withdrawal) {
				'disable' => $this->store->setEnabled($current->id, $current->revision, false),
				'delete' => $this->store->softDelete($current->id, $current->revision),
			};
		});
	}

	#[DataProvider('integrationWithdrawals')]
	public function testAWithdrawnIntegrationCannotStartASigning(string $withdrawal): void {
		$this->withdrawIntegration($withdrawal);

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'withdrawn-before-starting');
			self::fail('A withdrawn integration must not start a signing');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $this->sessionCount());
		self::assertSame(0, $this->providers->discovery->calls);
		self::assertSame(0, $this->providers->signer->calls);
	}

	#[DataProvider('integrationWithdrawals')]
	public function testAPreparationOfAWithdrawnIntegrationIsNotSubmittedAndTheSignerCanUseAnotherService(string $withdrawal): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'withdrawn-after-preparing');
		$this->withdrawIntegration($withdrawal);

		try {
			$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			self::fail('A preparation of a withdrawn integration must not be submitted');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $this->providers->signer->calls);

		$this->asAdmin(function (): void {
			$this->integration = $this->enabledIntegration('Replacement service');
		});
		$replacement = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'replacement-attempt');
		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$replacement['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	#[DataProvider('integrationWithdrawals')]
	public function testASignatureIsPublishedWhenTheIntegrationIsWithdrawnWhileTheProviderSigns(string $withdrawal): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'withdrawn-while-signing');
		$this->providers->signer->whileSigning = fn () => $this->withdrawIntegration($withdrawal);

		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertNotNull($result['publication']);
		self::assertSame(1, $this->providers->signer->calls);
	}

	#[DataProvider('integrationWithdrawals')]
	public function testASignatureAlreadyReceivedIsPublishedAfterTheIntegrationIsWithdrawn(string $withdrawal): void {
		$session = $this->receivedSignature('received-then-withdrawn');
		$this->withdrawIntegration($withdrawal);

		$result = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testARevokedPolicyStillPublishesASignatureAlreadyReceived(): void {
		$session = $this->receivedSignature('received-then-revoked');
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));

		$result = $this->workflow()->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		self::assertNotNull($result['publication']);
	}

	public function testARevokedPolicyStillReportsTheStatusOfASubmittedSession(): void {
		$session = $this->receivedSignature('reported-after-revocation');
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));

		$status = $this->workflow()->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::SIGNATURE_RECEIVED->value, $status['status'] ?? null);
	}

	public function testARevokedPolicyBlocksSubmittingAPreparedSession(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'prepared-then-revoked');
		$this->asAdmin(fn (): \OCA\Libresign\Service\Policy\Model\ResolvedPolicy => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));

		try {
			$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
			self::fail('A revoked policy must block a new submission');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $this->providers->signer->calls);
	}

	public function testAnUncertainSessionIsStillReportedAfterTheIntegrationIsDeleted(): void {
		$this->providers->signer->failure = new RemoteSigningOutcomeUnknownException('timeout after sending');
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'uncertain-then-deleted');
		$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$this->asAdmin(function (): void {
			$current = $this->store->get($this->integration->id);
			$disabled = $this->store->setEnabled($current->id, $current->revision, false);
			$this->store->softDelete($disabled->id, $disabled->revision);
		});

		$continued = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$status = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		self::assertSame(SessionState::UNCERTAIN->value, $continued['session']['status']);
		self::assertSame(SessionState::UNCERTAIN->value, $status['status'] ?? null);
		self::assertSame(1, $this->providers->signer->calls);
	}

	public function testTheStatusOfACompletedSigningCanBeRecoveredBySessionOrAttempt(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'completed-attempt');
		$workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);

		$bySession = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		$byAttempt = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, '', 'completed-attempt');

		self::assertSame(SessionState::COMPLETED->value, $bySession['status'] ?? null);
		self::assertSame($session['id'], $byAttempt['id'] ?? null);
	}

	public function testTheStatusOfAnExpiredPreparationReleasesTheSignerForANewAttempt(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'expired-attempt');
		$this->moveExpiryToThePast((string)$session['id']);

		$status = $workflow->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, '', 'expired-attempt');
		$again = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'after-expiry-attempt');

		self::assertSame(SessionState::EXPIRED->value, $status['status'] ?? null);
		self::assertNotSame($session['id'], $again['id']);
	}

	public function testTheStatusOfAnotherSignersSessionIsNotDisclosed(): void {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', 'private-attempt');
		$other = $this->guestSignRequest('workflow-curious-guest@example.org');

		self::assertNull($workflow->status($other->getUuid(), 'emailToken', 'workflow-curious-guest@example.org', self::SIGNING_CODE, (string)$session['id']));
		self::assertNull($workflow->status($other->getUuid(), 'emailToken', 'workflow-curious-guest@example.org', self::SIGNING_CODE, '', 'private-attempt'));
	}

	public function testAPdfOverThePreparationBudgetIsRefusedBeforeAnyProviderCall(): void {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		$node = Server::get(IRootFolder::class)->getUserFolder((string)$file->getUserId())->getFirstNodeById((int)$file->getNodeId());
		self::assertInstanceOf(File::class, $node);
		$node->putContent($node->getContent() . str_repeat("\n", PreparedStateCodec::MAX_SOURCE_BYTES));

		try {
			$this->workflow()->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
				$this->integration->id, 'signing-credential', 'large-attempt');
			self::fail('A PDF over the preparation budget must be refused');
		} catch (ExternalSigningPreparationTooLargeException) {
		}
		self::assertSame(0, $this->providers->discovery->calls);
		self::assertSame(0, $this->sessionCount());
	}

	/** @return array<string, array{string, string}> */
	public static function invalidStatusReferences(): array {
		return [
			'session and attempt together' => [str_repeat('a', 32), 'attempt'],
			'malformed session' => ['not-a-session', ''],
			'oversized attempt' => ['', str_repeat('a', 129)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidStatusReferences')]
	public function testAnInvalidStatusReferenceIsRejected(string $sessionId, string $attemptId): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->workflow()->status($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $sessionId, $attemptId);
	}

	/** @return array<string, int|string> */
	private function receivedSignature(string $attemptId, string $identifyValue = self::GUEST): array {
		return $this->receiveSignatureFor($this->workflow()->start($this->signRequest->getUuid(), 'emailToken', $identifyValue, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', $attemptId));
	}

	/**
	 * @param array<string, int|string> $session
	 * @return array<string, int|string>
	 */
	private function receiveSignatureFor(array $session): array {
		$sessions = Server::get(SessionStore::class);
		$source = Server::get(DocumentSource::class)->get(Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId()));
		$actor = 'sign-request:' . $this->signRequest->getId();
		$id = (string)$session['id'];
		$current = $sessions->get($id, $actor);
		$ready = $current['status'] === SessionState::READY_TO_SIGN->value ? $current
			: $sessions->advance($id, $actor, (int)$current['revision'], SessionState::READY_TO_SIGN, $source->revision, $source->pdf, $this->signerPem);
		$prepared = $sessions->resume($id, $actor, $source->revision, $source->pdf, $this->signerPem);
		$reservation = $sessions->claimSigning($id, $actor, (int)$ready['revision'], $source->revision, $source->pdf, $this->signerPem);
		$signature = (new SyntheticRemoteSigner($this->signerKey))->sign($prepared->upstream->payload,
			new RemoteCertificate('signing-credential', new SigningCertificateDto($this->signerPem)));
		$sessions->recordReservedSignature($reservation, $signature->bytes);
		return $sessions->get($id, $actor);
	}

	/** @param array<string, int|string> $session */
	private function claimSigningOf(array $session): void {
		$sessions = Server::get(SessionStore::class);
		$source = Server::get(DocumentSource::class)->get(Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId()));
		$actor = 'sign-request:' . $this->signRequest->getId();
		$id = (string)$session['id'];
		$ready = $sessions->advance($id, $actor, (int)$session['revision'], SessionState::READY_TO_SIGN, $source->revision, $source->pdf, $this->signerPem);
		$sessions->claimSigning($id, $actor, (int)$ready['revision'], $source->revision, $source->pdf, $this->signerPem);
	}

	private function putTheDocumentInsideAnEnvelope(): void {
		$mapper = Server::get(FileMapper::class);
		$document = $mapper->getById((int)$this->signRequest->getFileId());
		$envelope = new FileEntity();
		$envelope->setUuid(UUIDUtil::getUUID());
		$envelope->setName('envelope');
		$envelope->setUserId($document->getUserId());
		$envelope->setNodeType('envelope');
		$envelope->setStatus($document->getStatus());
		$envelope->setCreatedAt(new \DateTime('now', new \DateTimeZone('UTC')));
		$envelope->setMetadata(['filesCount' => 1]);
		$document->setParentFileId($mapper->insert($envelope)->getId());
		$mapper->update($document);
	}

	private function moveExpiryToThePast(string $sessionId): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('libresign_ext_sign_session')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-1 minute', new \DateTimeZone('UTC')), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('public_id', $qb->createNamedParameter($sessionId)))
			->executeStatement();
	}

	private function expireAsTheCleanupDoes(string $sessionId): void {
		$update = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$update->update('libresign_ext_sign_session')
			->set('status', $update->createNamedParameter(SessionState::EXPIRED->value))
			->set('prepared_enc', $update->createNamedParameter(''))
			->where($update->expr()->eq('public_id', $update->createNamedParameter($sessionId)));
		self::assertSame(1, $update->executeStatement());
	}

	private function providersRefusingEveryIntegration(): SelectiveRemoteSigningProviders {
		$providers = new SelectiveRemoteSigningProviders();
		$providers->refusesEveryIntegration = true;
		return $providers;
	}

	/** @param list<array{documentElementId: int, profileNodeId?: int}> $elements */
	private function signedByTheGuest(string $attemptId, array $elements = [], string $placement = ''): string {
		$workflow = $this->workflow();
		$session = $workflow->start($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE,
			$this->integration->id, 'signing-credential', $attemptId, $elements, $placement);
		$result = $workflow->continue($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, (string)$session['id']);
		self::assertSame(SessionState::COMPLETED->value, $result['session']['status']);
		return $this->publishedPdf();
	}

	private function publishedPdf(): string {
		$file = Server::get(FileMapper::class)->getById((int)$this->signRequest->getFileId());
		return Server::get(DocumentSource::class)->get($file)->pdf;
	}

	private function derOf(string $certificatePem): string {
		return (string)base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $certificatePem), true);
	}
}
