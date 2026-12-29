<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Handler\FooterHandler;
use OCA\Libresign\Handler\PdfTk\Pdf;
use OCA\Libresign\Service\FooterPolicyResolver;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicy;
use OCA\Libresign\Service\SessionService;
use OCA\Libresign\Service\Signature\DocumentTimestamper;
use OCA\Libresign\Service\Signature\FooterStamper;
use OCA\Libresign\Service\Signature\SignatureImage;
use OCA\Libresign\Service\Signature\VisibleSignatureAppearance;
use OCA\Libresign\Service\SignatureStampPreview\SignatureStampAppearanceBuilder;
use OCA\Libresign\Service\SignerElementsService;
use OCA\Libresign\Service\Signing\External\Authorization;
use OCA\Libresign\Service\Signing\External\ContextFactory;
use OCA\Libresign\Service\Signing\External\CredentialEligibility;
use OCA\Libresign\Service\Signing\External\CredentialSelection;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\External\SigningOperation;
use OCA\Libresign\Service\Signing\External\SourceFooter;
use OCA\Libresign\Service\Signing\External\VisibleSignature;
use OCA\Libresign\Service\Signing\External\Workflow;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Service\Validation\VisibleElementValidator;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SignatureAppearanceXObjectDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\Application\DTO\SigningCertificateDto;
use OCA\Libresign\Vendor\SignerPHP\PdfSigner\RemoteSigning\DTO\RemoteCertificate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

trait ExternalSigningScenario {
	use SignRequestFixtures;
	use SyntheticSigningKeys;
	use SyntheticTimestamps;

	private const ADMIN = 'external-signing-workflow-admin';
	private const SIGNING_CODE = '577215';
	private const GUEST = 'workflow-guest@example.org';

	private ExternalIntegrationStore $store;
	private PolicyService $policies;
	private SignRequest $signRequest;
	private ExternalIntegrationRecord $integration;
	private SyntheticRemoteSigningProviders $providers;
	private string $signerPem;
	private \OpenSSLAsymmetricKey $signerKey;
	/** @var list<string> */
	private array $createdIntegrations = [];
	/** @var list<int> */
	private array $signRequestIds = [];
	/** @var list<FileElement> */
	private array $visibleFields = [];
	/** @var list<int> */
	private array $drawnSignatures = [];

	private function setUpScenario(): void {
		$this->enableExternalSigningIdentification();
		$this->configureForEveryService(SignatureTextPolicy::SYSTEM_APP_CONFIG_KEY, json_encode([
			'template' => 'Signed with LibreSign by {{SignerCommonName}}',
			'render_mode' => 'default',
		], JSON_THROW_ON_ERROR));
		$this->keepDrawingsOfTheBrowserSession();
		Server::get(IUserSession::class)->setUser($this->createAccount(self::ADMIN, 'password', 'admin'));
		$this->policies = Server::get(PolicyService::class);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->store = Server::get(ExternalIntegrationStore::class);
		$this->integration = $this->enabledIntegration('Remote signing service');
		Server::get(IUserSession::class)->setUser(null);
		$this->signRequest = $this->guestSignRequest(self::GUEST);
		[$this->signerPem, $this->signerKey] = $this->signer();
		$this->providers = new SyntheticRemoteSigningProviders(
			new SyntheticCredentialDiscovery([new RemoteCertificate('signing-credential', new SigningCertificateDto($this->signerPem))]),
			new SyntheticRemoteSigner($this->signerKey),
		);
		$this->useProviders($this->providers);
	}

	/** @param \Closure(string, string): string $applyStamp */
	private function stampFootersWith(\Closure $applyStamp): void {
		Server::get(SourceFooter::class);
		$pdf = $this->createMock(Pdf::class);
		$pdf->method('applyStamp')->willReturnCallback(
			static fn (string $input, string $stamp): string => $applyStamp((string)file_get_contents($input), (string)file_get_contents($stamp)));
		$this->overwriteService(Pdf::class, $pdf);
		$this->storeFooterPolicy(FooterPolicyValue::defaults());
	}

	/** @return \ArrayObject<int, array<string, mixed>> what each visible stamp was rendered with */
	private function recordStampContexts(): \ArrayObject {
		$contexts = new \ArrayObject();
		// Built before the recorder exists, so that restoring them does not bring it back.
		Server::get(VisibleSignatureAppearance::class);
		Server::get(ContextFactory::class);
		$builder = Server::get(SignatureStampAppearanceBuilder::class);
		$recorder = $this->createMock(SignatureStampAppearanceBuilder::class);
		$recorder->method('buildXObject')->willReturnCallback(
			static function (mixed ...$arguments) use ($builder, $contexts): SignatureAppearanceXObjectDto {
				$contexts->append($arguments[3]);
				return $builder->buildXObject(...$arguments);
			});
		$this->overwriteService(SignatureStampAppearanceBuilder::class, $recorder);
		$appContainer = \OC::$server->getRegisteredAppContainer('libresign');
		foreach ([VisibleSignatureAppearance::class, ContextFactory::class] as $serviceRenderingTheStamp) {
			$this->restoreService($serviceRenderingTheStamp);
			$this->overwriteService($serviceRenderingTheStamp, $appContainer->resolve($serviceRenderingTheStamp));
		}
		return $contexts;
	}

	private function useProviders(RemoteSigningProviders $providers): void {
		foreach ([CredentialSelection::class, IntegrationAccess::class, RemoteSigningProviders::class] as $replaced) {
			$this->restoreService($replaced);
		}
		$access = new IntegrationAccess(
			Server::get(ExternalIntegrationStore::class),
			Server::get(ExternalIntegrationAvailability::class),
			Server::get(ExternalSigningDriverCatalog::class),
			Server::get(PolicyService::class),
			$providers,
			Server::get(NativeSigningRequirements::class),
		);
		$this->overwriteService(IntegrationAccess::class, $access);
		$this->overwriteService(CredentialSelection::class,
			new CredentialSelection(Server::get(Authorization::class), $access, Server::get(CredentialEligibility::class)));
		$this->overwriteService(RemoteSigningProviders::class, $providers);
	}

	/** @param array<string, bool|int|string> $footerPolicy */
	private function storeFooterPolicy(array $footerPolicy): void {
		$files = Server::get(FileMapper::class);
		$file = $files->getById((int)$this->signRequest->getFileId());
		$metadata = $file->getMetadata() ?? [];
		$metadata['policy_snapshot'][FooterPolicy::KEY] = ['effectiveValue' => FooterPolicyValue::encode($footerPolicy)];
		$file->setMetadata($metadata);
		$files->update($file);
		$appContainer = \OC::$server->getRegisteredAppContainer('libresign');
		foreach ([FooterPolicyResolver::class, FooterHandler::class, FooterStamper::class, SourceFooter::class] as $serviceKeepingTheFooter) {
			$this->restoreService($serviceKeepingTheFooter);
			$this->overwriteService($serviceKeepingTheFooter, $appContainer->resolve($serviceKeepingTheFooter));
		}
	}

	private function useTimestampAuthority(SyntheticTimestampAuthority $authority): void {
		Server::get(SigningOperation::class);
		$this->timestampUrl = 'https://tsa.example.org';
		$this->overwriteService(DocumentTimestamper::class, $this->timestamper($authority));
		$operation = \OC::$server->getRegisteredAppContainer('libresign')->resolve(SigningOperation::class);
		$this->overwriteService(SigningOperation::class, $operation);
	}

	private function tearDownScenario(): void {
		try {
			$this->restoreReplacedConfiguration();
			$this->deleteSessions();
			foreach ($this->visibleFields as $field) {
				Server::get(FileElementMapper::class)->delete($field);
			}
			$this->deleteDrawnSignatures();
			Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get(self::ADMIN));
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			foreach ($this->createdIntegrations as $publicId) {
				$record = $this->store->find($publicId);
				if ($record !== null) {
					$this->store->softDelete($publicId, $record->revision);
				}
			}
		} finally {
			Server::get(IUserSession::class)->setUser(null);
		}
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

	private function workflow(): Workflow {
		return \OC::$server->getRegisteredAppContainer('libresign')->resolve(Workflow::class);
	}

	private function guestSignRequest(string $email): SignRequest {
		$signRequest = $this->emailSignRequest($email, self::SIGNING_CODE);
		$this->signRequestIds[] = $signRequest->getId();
		return $signRequest;
	}

	private function keepDrawingsOfTheBrowserSession(): void {
		$sessions = $this->createMock(SessionService::class);
		$sessions->method('getSessionId')->willReturn('external-signing-' . bin2hex(random_bytes(8)));
		$this->overwriteService(SessionService::class, $sessions);
		$appContainer = \OC::$server->getRegisteredAppContainer('libresign');
		foreach ([SignerElementsService::class, VisibleElementValidator::class, SignatureImage::class, VisibleSignature::class] as $serviceReadingTheSession) {
			$this->overwriteService($serviceReadingTheSession, $appContainer->resolve($serviceReadingTheSession));
		}
	}

	private function visibleField(): FileElement {
		$field = new FileElement();
		$field->setFileId((int)$this->signRequest->getFileId());
		$field->setSignRequestId($this->signRequest->getId());
		$field->setType('signature');
		$field->setPage(1);
		$field->setLlx(100);
		$field->setLly(50);
		$field->setUrx(200);
		$field->setUry(100);
		$field->setCreatedAt(new \DateTime());
		return $this->visibleFields[] = Server::get(FileElementMapper::class)->insert($field);
	}

	private function drawnSignature(): int {
		$canvas = imagecreatetruecolor(40, 20);
		self::assertNotFalse($canvas);
		ob_start();
		imagepng($canvas);
		$drawing = (string)ob_get_clean();
		$signerElements = Server::get(SignerElementsService::class);
		$signerElements->saveVisibleElements([['type' => 'signature', 'file' => ['base64' => base64_encode($drawing)]]], $signerElements->getSessionStorageId(), null);
		$drawings = $signerElements->getElementsFromSession();
		self::assertNotSame([], $drawings);
		return $this->drawnSignatures[] = end($drawings)->getId();
	}

	private function deleteDrawnSignatures(): void {
		$signerElements = Server::get(SignerElementsService::class);
		foreach ($this->drawnSignatures as $nodeId) {
			$signerElements->deleteSignatureElement(null, $signerElements->getSessionStorageId(), $nodeId);
		}
		$this->drawnSignatures = [];
	}

	private function enabledIntegration(string $name): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, $name, ['baseUrl' => 'https://csc.example.org'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	private function sessionCount(): int {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		return (int)$qb->select($qb->func()->count('*'))->from('libresign_ext_sign_session')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($this->signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchOne();
	}

	private function deleteSessions(): void {
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$ids = $qb->select('public_id')->from('libresign_ext_sign_session')
			->where($qb->expr()->in('sign_request_id', $qb->createNamedParameter($this->signRequestIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
		foreach ($ids as $id) {
			foreach (['libresign_ext_sign_private', 'libresign_ext_sign_audit', 'libresign_ext_sign_attempt'] as $table) {
				$delete = $db->getQueryBuilder();
				$delete->delete($table)->where($delete->expr()->eq('session_id', $delete->createNamedParameter($id)))->executeStatement();
			}
			$delete = $db->getQueryBuilder();
			$delete->delete('libresign_ext_sign_session')->where($delete->expr()->eq('public_id', $delete->createNamedParameter($id)))->executeStatement();
		}
	}
}
