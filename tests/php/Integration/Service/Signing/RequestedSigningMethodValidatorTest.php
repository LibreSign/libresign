<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileElement;
use OCA\Libresign\Db\FileElementMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Service\Signing\RequestedSigningMethodValidator;
use OCA\Libresign\Tests\Integration\Service\Signing\External\FreshLibresignServices;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\AppFramework\Http;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @group DB
 */
final class RequestedSigningMethodValidatorTest extends TestCase {
	use FreshLibresignServices;

	private const string ADMIN = 'requested-method-admin';
	private const string OWNER = 'requested-method-owner';
	private const int FILE_ID = 5151;
	private const int SIGN_REQUEST_ID = 5252;

	private PolicyService $policies;
	private RequestedSigningMethodValidator $validator;
	/** @var list<FileElement> */
	private array $createdElements = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->forgetServicesResolvedByOtherTests();
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', true);
		Server::get(IUserSession::class)->setUser($this->createAccount(self::ADMIN, 'password', 'admin'));
		$this->createAccount(self::OWNER, 'password');
		$this->policies = Server::get(PolicyService::class);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$experimentalFeatures = new ExperimentalFeaturesService($this->getMockAppConfig());
		$nativeRequirements = Server::get(NativeSigningRequirements::class);
		$this->validator = new RequestedSigningMethodValidator(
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
		);
	}

	#[\Override]
	public function tearDown(): void {
		try {
			$this->policies->clearSystem(ExternalSigningPolicy::KEY);
			foreach ($this->createdElements as $element) {
				Server::get(FileElementMapper::class)->delete($element);
			}
		} finally {
			parent::tearDown();
		}
	}

	/** @return array<string, array{RequestedSigningMethod}> */
	public static function externalRequirements(): array {
		return [
			'external certificate' => [RequestedSigningMethod::EXTERNAL_CERTIFICATE],
			'signer chooses' => [RequestedSigningMethod::SIGNER_CHOICE],
		];
	}

	/** @return array<string, array{RequestedSigningMethod}> */
	public static function everyRequirement(): array {
		return [
			'LibreSign' => [RequestedSigningMethod::LIBRESIGN],
			...self::externalRequirements(),
		];
	}

	#[DataProvider('externalRequirements')]
	public function testTheRequesterCanAskForExternalSigningWhenEverythingAllowsIt(RequestedSigningMethod $requirement): void {
		$this->validator->assertCanRequire($this->file(), $this->signRequest(), $requirement);

		$this->addToAssertionCount(1);
	}

	public function testLibreSignCanAlwaysBeRequested(): void {
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', false);
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);
		$file = $this->file();
		$file->setNodeTypeEnum(NodeType::ENVELOPE);

		$this->validator->assertCanRequire($file, $this->signRequest(ParticipantRole::OBSERVER), RequestedSigningMethod::LIBRESIGN);

		$this->addToAssertionCount(1);
	}

	#[DataProvider('externalRequirements')]
	public function testExternalSigningCannotBeRequestedWhileExperimentalFeaturesAreOff(RequestedSigningMethod $requirement): void {
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', false);

		$this->assertRefused($this->file(), $this->signRequest(), $requirement);
	}

	#[DataProvider('externalRequirements')]
	public function testExternalSigningCannotBeRequestedWhenThePolicyDeniesTheOwner(RequestedSigningMethod $requirement): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);

		$this->assertRefused($this->file(), $this->signRequest(), $requirement);
	}

	#[DataProvider('externalRequirements')]
	public function testAnObserverCannotBeAskedToSignExternally(RequestedSigningMethod $requirement): void {
		$this->assertRefused($this->file(), $this->signRequest(ParticipantRole::OBSERVER), $requirement);
	}

	/** @return array<string, array{RequestedSigningMethod, \Closure(File): void}> */
	public static function envelopeDocuments(): array {
		$envelopes = [
			'envelope' => static fn (File $file) => $file->setNodeTypeEnum(NodeType::ENVELOPE),
			'document inside an envelope' => static fn (File $file) => $file->setParentFileId(4141),
		];
		$cases = [];
		foreach (self::externalRequirements() as $requirementName => [$requirement]) {
			foreach ($envelopes as $envelopeName => $placeInEnvelope) {
				$cases[$requirementName . ', ' . $envelopeName] = [$requirement, $placeInEnvelope];
			}
		}
		return $cases;
	}

	/** @param \Closure(File): void $placeInEnvelope */
	#[DataProvider('envelopeDocuments')]
	public function testExternalSigningCannotBeRequestedForAnEnvelope(RequestedSigningMethod $requirement, \Closure $placeInEnvelope): void {
		$file = $this->file();
		$placeInEnvelope($file);

		$this->assertRefused($file, $this->signRequest(), $requirement);
	}

	#[DataProvider('externalRequirements')]
	public function testExternalSigningCannotBeRequestedForASignerWhoseGeolocationIsRequired(RequestedSigningMethod $requirement): void {
		$signRequest = $this->signRequest();
		$signRequest->setMetadata(['deviceGeolocationRequirement' => 'required']);

		$this->assertRefused($this->file(), $signRequest, $requirement);
	}

	#[DataProvider('externalRequirements')]
	public function testExternalSigningCanBeRequestedForASignerWithOneVisibleSignature(RequestedSigningMethod $requirement): void {
		$this->visibleElement();

		$this->validator->assertCanRequire($this->file(), $this->signRequest(), $requirement);

		$this->addToAssertionCount(1);
	}

	public function testAnExternalCertificateCannotBeRequiredFromASignerWithTwoVisibleSignatures(): void {
		$this->visibleElement();
		$this->visibleElement();

		$this->assertRefused($this->file(), $this->signRequest(), RequestedSigningMethod::EXTERNAL_CERTIFICATE);
	}

	public function testTheSignerCanStillChooseWhenTheyHaveTwoVisibleSignatures(): void {
		$this->visibleElement();
		$this->visibleElement();

		$this->validator->assertCanRequire($this->file(), $this->signRequest(), RequestedSigningMethod::SIGNER_CHOICE);

		$this->addToAssertionCount(1);
	}

	#[DataProvider('everyRequirement')]
	public function testTheRequirementAlreadySavedCanBeSavedAgainAfterExternalSigningWasSwitchedOff(RequestedSigningMethod $requirement): void {
		$signRequest = $this->signRequest();
		$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => $requirement->value]);
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', false);

		$this->validator->assertCanRequire($this->file(), $signRequest, $requirement);

		$this->addToAssertionCount(1);
	}

	public function testASavedRequirementCannotBeChangedToAnotherExternalOneAfterExternalSigningWasSwitchedOff(): void {
		$signRequest = $this->signRequest();
		$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::SIGNER_CHOICE->value]);
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', false);

		$this->assertRefused($this->file(), $signRequest, RequestedSigningMethod::EXTERNAL_CERTIFICATE);
	}

	/** @return array<string, array{\Closure(File, SignRequest): void}> */
	public static function conditionsOnlyTheUsualSignatureMeets(): array {
		return [
			'geolocation required' => [static fn (File $file, SignRequest $signRequest) => $signRequest->setMetadata([
				...$signRequest->getMetadata() ?? [],
				'deviceGeolocationRequirement' => 'required',
			])],
			'envelope' => [static fn (File $file, SignRequest $signRequest) => $file->setNodeTypeEnum(NodeType::ENVELOPE)],
			'document inside an envelope' => [static fn (File $file, SignRequest $signRequest) => $file->setParentFileId(4141)],
		];
	}

	/** @param \Closure(File, SignRequest): void $requireTheUsualSignature */
	#[DataProvider('conditionsOnlyTheUsualSignatureMeets')]
	public function testASavedExternalCertificateRequirementIsRefusedOnceOnlyTheUsualSignatureCanBeUsed(\Closure $requireTheUsualSignature): void {
		$file = $this->file();
		$signRequest = $this->signRequest();
		$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::EXTERNAL_CERTIFICATE->value]);
		$requireTheUsualSignature($file, $signRequest);

		$this->assertRefused($file, $signRequest, RequestedSigningMethod::EXTERNAL_CERTIFICATE);
	}

	public function testASavedSignerChoiceSurvivesWhenOnlyTheUsualSignatureCanBeUsed(): void {
		$signRequest = $this->signRequest();
		$signRequest->setMetadata([
			RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::SIGNER_CHOICE->value,
			'deviceGeolocationRequirement' => 'required',
		]);

		$this->validator->assertCanRequire($this->file(), $signRequest, RequestedSigningMethod::SIGNER_CHOICE);

		$this->addToAssertionCount(1);
	}

	public function testASignerWhoMustSignExternallyCanGetOneVisibleSignature(): void {
		$this->validator->assertCanHaveVisibleSignature($this->signRequestThatMustSignExternally(), $this->newElement());

		$this->addToAssertionCount(1);
	}

	public function testTheOnlyVisibleSignatureOfASignerWhoMustSignExternallyCanBeMoved(): void {
		$this->visibleElement();

		$this->validator->assertCanHaveVisibleSignature($this->signRequestThatMustSignExternally(), $this->createdElements[0]);

		$this->addToAssertionCount(1);
	}

	public function testASignerWhoMustSignExternallyCannotGetASecondVisibleSignature(): void {
		$this->visibleElement();

		try {
			$this->validator->assertCanHaveVisibleSignature($this->signRequestThatMustSignExternally(), $this->newElement());
			self::fail('A second visible signature was allowed for a signer who must sign externally');
		} catch (LibresignException $exception) {
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
			self::assertSame('A signer who must sign with a certificate from an external signing service can have only one visible signature.', $exception->getMessage());
		}
	}

	private function signRequestThatMustSignExternally(): SignRequest {
		$signRequest = $this->signRequest();
		$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => RequestedSigningMethod::EXTERNAL_CERTIFICATE->value]);
		return $signRequest;
	}

	/** @return array<string, array{?RequestedSigningMethod}> */
	public static function requirementsThatAllowAVisibleSignature(): array {
		return [
			'requester chose nothing' => [null],
			'LibreSign' => [RequestedSigningMethod::LIBRESIGN],
			'signer chooses' => [RequestedSigningMethod::SIGNER_CHOICE],
		];
	}

	#[DataProvider('requirementsThatAllowAVisibleSignature')]
	public function testOtherSignersCanGetAVisibleSignature(?RequestedSigningMethod $requirement): void {
		$signRequest = $this->signRequest();
		if ($requirement instanceof \OCA\Libresign\Service\Signing\RequestedSigningMethod) {
			$signRequest->setMetadata([RequestedSigningMethod::METADATA_KEY => $requirement->value]);
		}

		$this->visibleElement();

		$this->validator->assertCanHaveVisibleSignature($signRequest, $this->newElement());

		$this->addToAssertionCount(1);
	}

	private function assertRefused(File $file, SignRequest $signRequest, RequestedSigningMethod $requirement): void {
		try {
			$this->validator->assertCanRequire($file, $signRequest, $requirement);
			self::fail('The requester could ask for a signing method the signer cannot use');
		} catch (LibresignException $exception) {
			self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $exception->getCode());
			self::assertSame('This signer cannot be asked to sign with a certificate from an external signing service.', $exception->getMessage());
		}
	}

	private function file(): File {
		$file = new File();
		$file->setId(self::FILE_ID);
		$file->setUserId(self::OWNER);
		return $file;
	}

	private function signRequest(ParticipantRole $role = ParticipantRole::SIGNER): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setId(self::SIGN_REQUEST_ID);
		$signRequest->setFileId(self::FILE_ID);
		$signRequest->setParticipantRoleEnum($role);
		return $signRequest;
	}

	private function visibleElement(): void {
		$this->createdElements[] = Server::get(FileElementMapper::class)->insert($this->newElement());
	}

	private function newElement(): FileElement {
		$element = new FileElement();
		$element->setFileId(self::FILE_ID);
		$element->setSignRequestId(self::SIGN_REQUEST_ID);
		$element->setType('signature');
		$element->setPage(1);
		$element->setUrx(200);
		$element->setUry(100);
		$element->setLlx(100);
		$element->setLly(50);
		$element->setCreatedAt(new \DateTime());
		return $element;
	}
}
