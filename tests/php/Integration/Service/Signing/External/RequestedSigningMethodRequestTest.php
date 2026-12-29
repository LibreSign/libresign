<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignerGeolocationMode;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\FileElementService;
use OCA\Libresign\Service\FolderService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Policy\Provider\SignerGeolocation\SignerGeolocationPolicy;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Service\Signing\RequestedSigningMethodValidator;
use OCA\Libresign\Tests\Integration\AppDataTestCase;
use OCP\AppFramework\Http;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @group DB
 */
final class RequestedSigningMethodRequestTest extends AppDataTestCase {
	use SignRequestFixtures;

	private const string ADMIN = 'requested-method-request-admin';
	private const string SIGNER_EMAIL = 'requested-method-signer@example.org';

	private PolicyService $policies;

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->enableExternalSigningIdentification();
		Server::get(IUserSession::class)->setUser($this->createAccount(self::ADMIN, 'password', 'admin'));
		$this->policies = Server::get(PolicyService::class);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->useRequestServicesOfThisTest();
	}

	#[\Override]
	public function tearDown(): void {
		try {
			Server::get(IUserSession::class)->setUser(Server::get(\OCP\IUserManager::class)->get(self::ADMIN));
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			$this->policies->clearSystem(SignerGeolocationPolicy::KEY);
			$this->restoreReplacedConfiguration();
		} finally {
			parent::tearDown();
		}
	}

	public function testTheRequesterSavesTheExternalCertificateRequirementOfASigner(): void {
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);

		self::assertSame(RequestedSigningMethod::EXTERNAL_CERTIFICATE, RequestedSigningMethod::forRequest($this->onlySignerOf($file)));
	}

	public function testARequirementTheSignerCannotFulfilIsRefusedWithoutSavingTheRequest(): void {
		$this->configureForEveryService('experimental_features', false);

		try {
			$this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);
			self::fail('The request was saved with a signing method the signer cannot use');
		} catch (LibresignException $exception) {
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
		}
	}

	public function testTheRequesterPlacesOneVisibleSignatureForASignerWhoMustSignExternally(): void {
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);
		$signRequestId = $this->onlySignerOf($file)->getId();
		$place = static fn (): FileElement => Server::get(FileElementService::class)->saveVisibleElement([
			'fileId' => $file->getId(),
			'signRequestId' => $signRequestId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'left' => 10, 'top' => 10, 'width' => 100, 'height' => 50],
		]);

		$place();
		try {
			$place();
			self::fail('A second visible signature was saved for a signer who must sign externally');
		} catch (LibresignException $exception) {
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
		}

		self::assertCount(1, Server::get(FileElementMapper::class)->getByFileIdAndSignRequestId($file->getId(), $signRequestId));
	}

	public function testTheRequesterSwapsTheVisibleSignaturesOfTwoSignersWhoMustSignExternally(): void {
		$secondSigner = ['displayName' => 'Second signer', 'identifyMethods' => [['method' => 'email', 'value' => 'requested-method-second@example.org', 'mandatory' => 1]],
			RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::EXTERNAL_CERTIFICATE->value];
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE, otherSigners: [$secondSigner]);
		[$first, $second] = array_map(static fn (SignRequest $signRequest): int => $signRequest->getId(), Server::get(SignRequestMapper::class)->getByFileId($file->getId()));
		$element = static fn (int $signRequestId, ?int $elementId = null): array => [
			'elementId' => $elementId,
			'fileId' => $file->getId(),
			'signRequestId' => $signRequestId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'left' => 10, 'top' => 10, 'width' => 100, 'height' => 50],
		];
		$elements = Server::get(FileElementService::class);
		$ofFirst = $elements->saveVisibleElement($element($first))->getId();
		$ofSecond = $elements->saveVisibleElement($element($second))->getId();

		$elements->saveVisibleElements([$element($second, $ofFirst), $element($first, $ofSecond)]);

		$saved = Server::get(FileElementMapper::class);
		self::assertSame([$ofSecond], array_map(static fn (FileElement $field): int => $field->getId(), $saved->getByFileIdAndSignRequestId($file->getId(), $first)));
		self::assertSame([$ofFirst], array_map(static fn (FileElement $field): int => $field->getId(), $saved->getByFileIdAndSignRequestId($file->getId(), $second)));
	}

	public function testSavingFieldsDoesNotWaitForTheUncommittedFieldsOfOtherSigners(): void {
		$config = Server::get(\OC\SystemConfig::class);
		if ($config->getValue('dbtype') !== 'mysql') {
			self::markTestSkipped('Only MySQL and MariaDB lock the rows a locking read merely scans');
		}
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);
		$signRequestId = $this->onlySignerOf($file)->getId();
		$factory = Server::get(\OC\DB\ConnectionFactory::class);
		$other = $factory->getConnection('mysql', $factory->createConnectionParams());
		$main = Server::get(\OCP\IDBConnection::class);
		$main->executeStatement('SET SESSION innodb_lock_wait_timeout = 2');
		$other->beginTransaction();
		try {
			$other->executeStatement('INSERT INTO `*PREFIX*libresign_file_element` (`file_id`, `sign_request_id`, `type`, `page`, `created_at`) VALUES (?, ?, ?, ?, ?)',
				[$file->getId() + 1000, $signRequestId + 1000, 'signature', 1, '2026-01-01 00:00:00']);

			$saved = Server::get(FileElementService::class)->saveVisibleElements([[
				'fileId' => $file->getId(),
				'signRequestId' => $signRequestId,
				'type' => 'signature',
				'coordinates' => ['page' => 1, 'left' => 10, 'top' => 10, 'width' => 100, 'height' => 50],
			]]);

			self::assertCount(1, $saved);
		} finally {
			$other->rollBack();
			$other->close();
			$main->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
		}
	}

	/** @return array<string, array{\Closure(FileElementService, array<string, mixed>): mixed}> */
	public static function waysToPlaceAField(): array {
		return [
			'one field' => [static fn (FileElementService $elements, array $element): mixed => $elements->saveVisibleElement($element)],
			'several fields' => [static fn (FileElementService $elements, array $element): mixed => $elements->saveVisibleElements([$element])],
		];
	}

	/** @param \Closure(FileElementService, array<string, mixed>): mixed $place */
	#[DataProvider('waysToPlaceAField')]
	public function testTwoRequestsPlacingAFieldAtTheSameTimeLeaveOnlyOne(\Closure $place): void {
		$config = Server::get(\OC\SystemConfig::class);
		if ($config->getValue('dbtype') !== 'mysql') {
			self::markTestSkipped('The lock wait limit used here is specific to MySQL and MariaDB');
		}
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);
		$signRequestId = $this->onlySignerOf($file)->getId();
		$element = [
			'fileId' => $file->getId(),
			'signRequestId' => $signRequestId,
			'type' => 'signature',
			'coordinates' => ['page' => 1, 'left' => 10, 'top' => 10, 'width' => 100, 'height' => 50],
		];
		$elements = Server::get(FileElementService::class);
		$factory = Server::get(\OC\DB\ConnectionFactory::class);
		$other = $factory->getConnection('mysql', $factory->createConnectionParams());
		$main = Server::get(\OCP\IDBConnection::class);
		$main->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
		$other->beginTransaction();
		try {
			$other->executeQuery('SELECT `id` FROM `*PREFIX*libresign_sign_request` WHERE `id` = ? FOR UPDATE', [$signRequestId])->fetchOne();
			$other->executeStatement('INSERT INTO `*PREFIX*libresign_file_element` (`file_id`, `sign_request_id`, `type`, `page`, `created_at`) VALUES (?, ?, ?, ?, ?)',
				[$file->getId(), $signRequestId, 'signature', 1, '2026-01-01 00:00:00']);
			try {
				$place($elements, $element);
				self::fail('A field was placed while another request was placing one for the same signer');
			} catch (\OCP\DB\Exception $exception) {
				self::assertSame(\OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT, $exception->getReason());
			}
			$other->commit();
			try {
				$place($elements, $element);
				self::fail('A second field was placed after the other request finished');
			} catch (LibresignException $exception) {
				self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
			}
		} finally {
			if ($other->inTransaction()) {
				$other->rollBack();
			}
			$other->close();
			$main->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
		}

		self::assertCount(1, Server::get(FileElementMapper::class)->getByFileIdAndSignRequestId($file->getId(), $signRequestId));
	}

	public function testTheSavedRequirementSurvivesAnEditAfterExternalSigningWasSwitchedOff(): void {
		$file = $this->saveRequest(RequestedSigningMethod::SIGNER_CHOICE);
		$this->configureForEveryService('experimental_features', false);

		$this->saveRequest(RequestedSigningMethod::SIGNER_CHOICE, $file, 'Renamed signer');

		$signer = $this->onlySignerOf($file);
		self::assertSame('Renamed signer', $signer->getDisplayName());
		self::assertSame(RequestedSigningMethod::SIGNER_CHOICE, RequestedSigningMethod::forRequest($signer));
	}

	/** @return array<string, array{?RequestedSigningMethod}> */
	public static function editsOfASignerWhoMustSignExternally(): array {
		return [
			'requirement sent again' => [RequestedSigningMethod::EXTERNAL_CERTIFICATE],
			'requirement left out' => [null],
		];
	}

	#[DataProvider('editsOfASignerWhoMustSignExternally')]
	public function testGeolocationCannotBeRequiredFromASignerWhoMustSignExternally(?RequestedSigningMethod $requirementSentInEdit): void {
		$this->policies->saveSystem(SignerGeolocationPolicy::KEY, ['mode' => SignerGeolocationMode::OPTIONAL->value]);
		$file = $this->saveRequest(RequestedSigningMethod::EXTERNAL_CERTIFICATE);
		$signRequestId = $this->onlySignerOf($file)->getId();

		try {
			$this->saveRequest($requirementSentInEdit, $file, signerChanges: ['deviceGeolocationRequired' => true]);
			self::fail('A signer who must sign externally was asked for a geolocation that only the usual signature can collect');
		} catch (LibresignException $exception) {
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
		}
		self::assertNotSame('required', Server::get(SignRequestMapper::class)->getById($signRequestId)->getMetadata()['deviceGeolocationRequirement'] ?? null);
		self::assertNotSame('required', $this->onlySignerOf($file)->getMetadata()['deviceGeolocationRequirement'] ?? null);
	}

	private function useRequestServicesOfThisTest(): void {
		$experimentalFeatures = new ExperimentalFeaturesService($this->getMockAppConfig());
		$nativeRequirements = Server::get(NativeSigningRequirements::class);
		$this->overwriteService(RequestedSigningMethodValidator::class, new RequestedSigningMethodValidator(
			$experimentalFeatures,
			new IntegrationAccess(
				Server::get(ExternalIntegrationStore::class),
				new ExternalIntegrationAvailability($experimentalFeatures),
				new ExternalSigningDriverCatalog($experimentalFeatures, Server::get(CscDriver::class)),
				$this->policies,
				Server::get(RemoteSigningProviders::class),
				$nativeRequirements,
			),
			$nativeRequirements,
			Server::get(IFactory::class)->get('libresign', 'en'),
		));
		$appContainer = \OC::$server->getRegisteredAppContainer(Application::APP_ID);
		$this->overwriteService(RequestSignatureService::class, $appContainer->resolve(RequestSignatureService::class));
	}

	/**
	 * @param array<string, mixed> $signerChanges
	 * @param list<array<string, mixed>> $otherSigners
	 */
	private function saveRequest(?RequestedSigningMethod $requirement, ?File $existing = null, string $displayName = 'Signer', array $signerChanges = [], array $otherSigners = []): File {
		$this->requestOwnerId ??= 'requested-method-owner-' . bin2hex(random_bytes(4));
		$owner = $this->account($this->requestOwnerId);
		$folders = Server::get(FolderService::class);
		$previousFolderUser = $folders->getUserId();
		$folders->setUserId($owner->getUID());
		$signer = [
			'displayName' => $displayName,
			'identifyMethods' => [['method' => 'email', 'value' => self::SIGNER_EMAIL, 'mandatory' => 1]],
			...$signerChanges,
		];
		if ($requirement instanceof \OCA\Libresign\Service\Signing\RequestedSigningMethod) {
			$signer[RequestedSigningMethod::METADATA_KEY] = $requirement->value;
		}
		$request = [
			'name' => 'requested signing method',
			'status' => FileStatus::ABLE_TO_SIGN->value,
			'signers' => [$signer, ...$otherSigners],
			'userManager' => $owner,
		];
		if (!$existing instanceof \OCA\Libresign\Db\File) {
			$request['file'] = ['base64' => base64_encode((string)file_get_contents(__DIR__ . '/../../../../fixtures/pdfs/small_valid.pdf'))];
		} else {
			$request['uuid'] = $existing->getUuid();
		}
		try {
			return $this->requestSignFile($request);
		} finally {
			$folders->setUserId($previousFolderUser);
		}
	}

	private function onlySignerOf(File $file): SignRequest {
		$signRequests = Server::get(SignRequestMapper::class)->getByFileId($file->getId());
		self::assertCount(1, $signRequests);
		return $signRequests[0];
	}
}
