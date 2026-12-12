<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Service\Signing\External\CredentialEligibility;
use OCA\Libresign\Service\Signing\External\CredentialSelection;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCA\Libresign\Tests\Unit\Service\Signing\External\SyntheticCertificates;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\ExternalSigningPayload;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\HashAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAlgorithm;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureEncoding;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningInputType;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\Contract\RemoteCertificateDiscoveryInterface;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * @group DB
 */
final class CredentialSelectionTest extends AppDataTestCase {
	use SignRequestFixtures;
	use SyntheticCertificates;

	private const ADMIN = 'external-signing-selection-admin';
	private const SIGNING_CODE = '161803';
	private const GUEST = 'selection-guest@example.org';

	private CredentialSelection $selection;
	private ExternalIntegrationStore $store;
	private PolicyService $policies;
	private SignRequest $signRequest;
	private ExternalIntegrationRecord $integration;
	/** @var list<string> */
	private array $createdIntegrations = [];
	private static string $signerPem = '';

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->enableExternalSigningIdentification();
		Server::get(IUserSession::class)->setUser($this->createAccount(self::ADMIN, 'password', 'admin'));
		$this->policies = Server::get(PolicyService::class);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->store = Server::get(ExternalIntegrationStore::class);
		$this->integration = $this->enabledIntegration('Remote signing service');
		Server::get(IUserSession::class)->setUser(null);
		$this->signRequest = $this->emailSignRequest(self::GUEST, self::SIGNING_CODE);
		$experimentalFeatures = new ExperimentalFeaturesService($this->getMockAppConfig());
		$this->selection = new CredentialSelection(
			Server::get(Authorization::class),
			new IntegrationAccess(
				$this->store,
				new ExternalIntegrationAvailability($experimentalFeatures),
				new ExternalSigningDriverCatalog($experimentalFeatures, Server::get(CscDriver::class)),
				$this->policies,
			),
			new CredentialEligibility(Server::get(ITimeFactory::class)),
		);
		if (self::$signerPem === '') {
			self::$signerPem = self::certificate('rsa', 'Remote Signer', 'digitalSignature');
		}
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->restoreReplacedConfiguration();
			Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			foreach ($this->createdIntegrations as $publicId) {
				$record = $this->store->find($publicId);
				if ($record !== null) {
					$this->store->softDelete($publicId, $record->revision);
				}
			}
		} finally {
			parent::tearDown();
		}
	}

	public function testAuthorizedGuestListsTheUsableIntegrationsWithoutCredentials(): void {
		$second = $this->enabledIntegration('Second remote service');

		$integrations = $this->selection->listIntegrations($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);

		self::assertContains(['id' => $this->integration->id, 'name' => 'Remote signing service', 'driverId' => CscDriver::ID], $integrations);
		self::assertContains(['id' => $second->id, 'name' => 'Second remote service', 'driverId' => CscDriver::ID], $integrations);
	}

	public function testGuestWithOnlyTheDocumentLinkCannotListIntegrations(): void {
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->selection->listIntegrations($this->signRequest->getUuid(), 'emailToken', self::GUEST, '');
	}

	public function testAuthorizedGuestSeesOnlyEligibleCredentialsAndPublicInformation(): void {
		$discovery = new SyntheticCredentialDiscovery([
			$this->remote('signing-credential', self::$signerPem),
			$this->remote('encryption-credential', self::certificate('rsa', 'Encryption Only', 'keyEncipherment')),
		]);

		$credentials = $this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));

		self::assertSame(['signing-credential'], array_column($credentials, 'id'));
		self::assertSame(['id', 'certificateSha256', 'subject', 'keyType', 'validTo'], array_keys($credentials[0]));
		self::assertSame(1, $discovery->calls);
	}

	public function testListingAndDiscoveryDoNotRecordTheIdentificationAgain(): void {
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		[$identification] = $identifyMethods->getIdentifyMethodsFromSignRequestId($this->signRequest->getId());
		$identification->setIdentifiedAtDate(new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC')));
		$identifyMethods->update($identification);
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		$this->selection->listIntegrations($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE);
		$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));

		[$identification] = $identifyMethods->getIdentifyMethodsFromSignRequestId($this->signRequest->getId());
		self::assertSame('2026-01-02T03:04:05+00:00', $identification->getIdentifiedAtDate()?->format(DATE_ATOM));
	}

	public function testOnlyTheProviderOfTheAuthorizedIntegrationIsCalled(): void {
		$otherIntegration = $this->enabledIntegration('Another remote signing service');
		$authorizedProvider = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);
		$otherProvider = new SyntheticCredentialDiscovery([$this->remote('other-credential', self::$signerPem)]);
		$providers = [$this->integration->id => $authorizedProvider, $otherIntegration->id => $otherProvider];
		$requestedIntegrations = [];
		$providerFor = static function (ExternalIntegrationRecord $integration) use ($providers, &$requestedIntegrations): RemoteCertificateDiscoveryInterface {
			$requestedIntegrations[] = $integration->id;
			return $providers[$integration->id];
		};

		$credentials = $this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $providerFor);
		$this->selection->requireCredentialForSigning($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $providerFor, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());

		self::assertSame(['signing-credential'], array_column($credentials, 'id'));
		self::assertSame([$this->integration->id, $this->integration->id], $requestedIntegrations);
		self::assertSame(2, $authorizedProvider->calls);
		self::assertSame(0, $otherProvider->calls);
	}

	public function testWrongSigningCodeNeverReachesTheProvider(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		try {
			$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, '000000', $this->integration->id, $this->providedBy($discovery));
			self::fail('A wrong signing code must not discover credentials');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $discovery->calls);
	}

	public function testSigningCodeOfAnotherRequestNeverReachesTheProvider(): void {
		$otherRequest = $this->emailSignRequest(self::GUEST, '314159');
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		try {
			$this->selection->discover($otherRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));
			self::fail('The code of another request must not discover credentials');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $discovery->calls);
	}

	public function testPolicyDenialNeverReachesTheProvider(): void {
		$this->asAdmin(fn () => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		try {
			$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));
			self::fail('A denied policy must not discover credentials');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $discovery->calls);
	}

	public function testDisabledIntegrationNeverReachesTheProvider(): void {
		$this->store->setEnabled($this->integration->id, $this->integration->revision, false);
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		try {
			$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));
			self::fail('A disabled integration must not discover credentials');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $discovery->calls);
	}

	/** @return array<string, array{list<array{string, bool}>}> */
	public static function malformedDiscoveries(): array {
		return [
			'duplicate identifiers' => [[['same', true], ['same', true]]],
			'empty identifier' => [[['', true]]],
			'too many credentials' => [array_fill(0, 33, ['many', false])],
		];
	}

	/** @param list<array{string, bool}> $credentials */
	#[\PHPUnit\Framework\Attributes\DataProvider('malformedDiscoveries')]
	public function testMalformedProviderAnswerIsRejected(array $credentials): void {
		$remotes = [];
		foreach ($credentials as $index => [$identifier, $exact]) {
			$remotes[] = $this->remote($exact ? $identifier : $identifier . '-' . $index, self::$signerPem);
		}

		$this->expectException(\DomainException::class);
		$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy(new SyntheticCredentialDiscovery($remotes)));
	}

	public function testSigningUsesTheExactPinnedCredential(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		$credential = $this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());

		self::assertSame('signing-credential', $credential->identifier);
		self::assertSame(self::$signerPem, $credential->certificate->certificatePem);
		self::assertSame(['signing-credential'], $discovery->requestedIdentifiers);
	}

	public function testCredentialForgedByTheClientIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'forged-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
	}

	public function testCredentialWhoseCertificateChangedIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::certificate('rsa', 'Rotated Signer', 'digitalSignature'))]);

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
	}

	public function testCredentialThatCannotProduceThePreparedSignatureIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);
		$ecdsaPayload = new ExternalSigningPayload(base64_encode(str_repeat("\x02", 32)), SigningInputType::Digest, HashAlgorithm::Sha256, SignatureAlgorithm::Ecdsa, SignatureEncoding::EcdsaDer);

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), $ecdsaPayload);
	}

	public function testCredentialNoLongerEligibleIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::certificate('rsa', 'Restricted Signer', 'keyEncipherment'))]);
		$pem = $discovery->certificates()[0]->certificate->certificatePem;

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'signing-credential', self::fingerprint($pem), self::rsaPayload());
	}

	public function testProviderAnsweringWithAnotherCredentialIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('other-credential', self::$signerPem)], ignoreFilter: true);

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
	}

	public function testSigningRevalidatesTheSignerBeforeTheProvider(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);

		try {
			$this->selection->requireCredentialForSigning($this->signRequest->getUuid(), 'emailToken', self::GUEST, '000000', $this->integration->id, $this->providedBy($discovery), 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
			self::fail('A wrong signing code must not reach the provider before signing');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(0, $discovery->calls);
	}

	public function testPolicyRevokedAfterDiscoveryBlocksSigningBeforeTheProvider(): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);
		$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));
		$this->asAdmin(fn () => $this->policies->saveSystem(ExternalSigningPolicy::KEY, false));

		try {
			$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
			self::fail('A revoked policy must block signing');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(1, $discovery->calls);
	}

	public static function signerAccessLostAfterDiscovery(): array {
		return [
			'signer rejected the document' => ['rejected'],
			'signer identification was withdrawn' => ['unidentified'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('signerAccessLostAfterDiscovery')]
	public function testSignerWhoLostAccessAfterDiscoveryNeverReachesTheProviderForSigning(string $lostAccess): void {
		$discovery = new SyntheticCredentialDiscovery([$this->remote('signing-credential', self::$signerPem)]);
		$this->selection->discover($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery));
		self::assertSame(1, $discovery->calls);

		if ($lostAccess === 'rejected') {
			$signRequests = Server::get(SignRequestMapper::class);
			$signRequest = $signRequests->getByUuid($this->signRequest->getUuid());
			$signRequest->setStatusEnum(SignRequestStatus::REJECTED);
			$signRequests->update($signRequest);
		} else {
			$identifyMethods = Server::get(IdentifyMethodMapper::class);
			$identifyMethod = $identifyMethods->getIdentifyMethodsFromSignRequestId($this->signRequest->getId())[0];
			$identifyMethod->setIdentifiedAtDate(null);
			$identifyMethods->update($identifyMethod);
		}

		try {
			$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
			self::fail('A signer who lost access after discovery must not reach the provider for signing');
		} catch (ExternalSigningAccessDeniedException) {
		}
		self::assertSame(1, $discovery->calls);
	}

	public function testProviderReturningTheCredentialTwiceIsRejected(): void {
		$discovery = new SyntheticCredentialDiscovery([
			$this->remote('signing-credential', self::$signerPem),
			$this->remote('signing-credential', self::$signerPem),
		]);

		$this->expectException(\DomainException::class);
		$this->requireForSigning($discovery, 'signing-credential', self::fingerprint(self::$signerPem), self::rsaPayload());
	}

	/** @return \Closure(ExternalIntegrationRecord): RemoteCertificateDiscoveryInterface */
	private function providedBy(SyntheticCredentialDiscovery $discovery): \Closure {
		$integrationId = $this->integration->id;
		return static function (ExternalIntegrationRecord $integration) use ($discovery, $integrationId): RemoteCertificateDiscoveryInterface {
			self::assertSame($integrationId, $integration->id);
			return $discovery;
		};
	}

	private function requireForSigning(SyntheticCredentialDiscovery $discovery, string $credentialId, string $expectedCertificateSha256, ExternalSigningPayload $payload): RemoteCertificate {
		return $this->selection->requireCredentialForSigning($this->signRequest->getUuid(), 'emailToken', self::GUEST, self::SIGNING_CODE, $this->integration->id, $this->providedBy($discovery), $credentialId, $expectedCertificateSha256, $payload);
	}

	private static function rsaPayload(): ExternalSigningPayload {
		return new ExternalSigningPayload(base64_encode(str_repeat("\x01", 32)), SigningInputType::Digest, HashAlgorithm::Sha256, SignatureAlgorithm::RsaPkcs1V15, SignatureEncoding::RsaPkcs1);
	}

	private static function fingerprint(string $pem): string {
		return strtolower((string)openssl_x509_fingerprint($pem, 'sha256'));
	}

	private function remote(string $identifier, string $pem): RemoteCertificate {
		return new RemoteCertificate($identifier, new SigningCertificateDto($pem));
	}

	private function enabledIntegration(string $name): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, $name, ['baseUrl' => 'https://csc.example.org/csc/v1'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	private function asAdmin(callable $operation): void {
		$session = Server::get(IUserSession::class);
		$session->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
		try {
			$operation();
		} finally {
			$session->setUser(null);
		}
	}
}
