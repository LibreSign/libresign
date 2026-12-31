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
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\AuthorizedRequest;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\External\NativeSigningRequirements;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Service\Signing\RequestedSigningMethod;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
final class IntegrationAccessTest extends TestCase {
	use FreshLibresignServices;

	private const string ADMIN = 'external-signing-policy-admin';
	private const string OWNER_IN_ENABLED_GROUP = 'external-signing-owner-enabled';
	private const string OWNER_ELSEWHERE = 'external-signing-owner-elsewhere';
	private const string ENABLED_GROUP = 'external-signing-enabled-group';

	private IntegrationAccess $access;
	private ExternalIntegrationStore $store;
	private PolicyService $policies;
	private SelectiveRemoteSigningProviders $providers;
	/** @var list<string> */
	private array $createdIntegrations = [];
	/** @var list<FileElement> */
	private array $createdElements = [];

	#[\Override]
	public function setUp(): void {
		parent::setUp();
		$this->forgetServicesResolvedByOtherTests();
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', true);
		$admin = $this->createAccount(self::ADMIN, 'password', 'admin');
		$this->createAccount(self::OWNER_IN_ENABLED_GROUP, 'password', self::ENABLED_GROUP);
		$this->createAccount(self::OWNER_ELSEWHERE, 'password', 'external-signing-other-group');
		self::assertTrue(Server::get(IGroupManager::class)->isAdmin(self::ADMIN));
		Server::get(IUserSession::class)->setUser($admin);
		$this->policies = Server::get(PolicyService::class);
		$this->clearPolicies();
		$this->store = Server::get(ExternalIntegrationStore::class);
		$experimentalFeatures = new ExperimentalFeaturesService($this->getMockAppConfig());
		$this->providers = new SelectiveRemoteSigningProviders();
		$this->access = new IntegrationAccess(
			$this->store,
			new ExternalIntegrationAvailability($experimentalFeatures),
			new ExternalSigningDriverCatalog($experimentalFeatures, Server::get(CscDriver::class)),
			$this->policies,
			$this->providers,
			Server::get(NativeSigningRequirements::class),
		);
	}

	#[\Override]
	public function tearDown(): void {
		try {
			Server::get(IUserSession::class)->setUser(Server::get(\OCP\IUserManager::class)->get(self::ADMIN));
			$this->clearPolicies();
			foreach ($this->createdElements as $element) {
				Server::get(FileElementMapper::class)->delete($element);
			}
			foreach ($this->createdIntegrations as $publicId) {
				$record = $this->store->find($publicId);
				if ($record instanceof ExternalIntegrationRecord) {
					$this->store->softDelete($publicId, $record->revision);
				}
			}
		} finally {
			Server::get(IUserSession::class)->setUser(null);
			parent::tearDown();
		}
	}

	public function testEnabledIntegrationIsUsableWhenThePolicyAllowsTheRequestOwner(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Allowed service');

		$usable = $this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);

		self::assertSame($integration->id, $usable->id);
	}

	public function testPolicyThatWasNeverConfiguredDeniesExternalSigning(): void {
		$integration = $this->enabledIntegration('Default policy service');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testSystemPolicyDenialBlocksAnEnabledIntegration(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);
		$integration = $this->enabledIntegration('Denied service');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testGroupRuleOfTheRequestOwnerAllowsExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false, true);
		$this->policies->saveGroupPolicy(ExternalSigningPolicy::KEY, self::ENABLED_GROUP, true, false);
		$integration = $this->enabledIntegration('Group service');

		$usable = $this->access->requireUsable($this->requestOwnedBy(self::OWNER_IN_ENABLED_GROUP), $integration->id);

		self::assertSame($integration->id, $usable->id);
	}

	public function testGroupRuleOfAnotherGroupDoesNotAllowTheRequestOwner(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false, true);
		$this->policies->saveGroupPolicy(ExternalSigningPolicy::KEY, self::ENABLED_GROUP, true, false);
		$integration = $this->enabledIntegration('Other group service');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testRequestWithoutOwnerIsDenied(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Ownerless request service');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(null), $integration->id);
	}

	public function testDisabledIntegrationIsNotUsable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Disabled service');
		$this->store->setEnabled($integration->id, $integration->revision, false);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testDeletedIntegrationIsNotUsable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Deleted service');
		$this->store->softDelete($integration->id, $integration->revision);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testUnknownIntegrationIsNotUsable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), str_repeat('0', 32));
	}

	public function testExperimentalGateOffMakesEveryIntegrationUnusable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Gated service');
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', false);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testListsOnlyTheEnabledIntegrationsAllowedForTheRequest(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$first = $this->enabledIntegration('First service');
		$disabled = $this->enabledIntegration('Switched off service');
		$this->store->setEnabled($disabled->id, $disabled->revision, false);
		$second = $this->enabledIntegration('Second service');

		$usable = $this->access->listUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE));

		$usableIds = array_map(static fn (ExternalIntegrationRecord $record): string => $record->id, $usable);
		self::assertContains($first->id, $usableIds);
		self::assertContains($second->id, $usableIds);
		self::assertNotContains($disabled->id, $usableIds);
	}

	public function testIntegrationThatNoProviderAcceptsIsNotUsable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Service without a provider');
		$this->providers->refusedIds[] = $integration->id;

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testListLeavesOutIntegrationsThatNoProviderAccepts(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$accepted = $this->enabledIntegration('Service with a provider');
		$refused = $this->enabledIntegration('Service without a provider');
		$this->providers->refusedIds[] = $refused->id;

		$usableIds = array_map(static fn (ExternalIntegrationRecord $record): string => $record->id,
			$this->access->listUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE)));

		self::assertContains($accepted->id, $usableIds);
		self::assertNotContains($refused->id, $usableIds);
	}

	public function testListIsEmptyWhenThePolicyDeniesTheRequestOwner(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);
		$this->enabledIntegration('Hidden service');

		self::assertSame([], $this->access->listUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE)));
	}

	public function testSignerWithOneVisibleSignatureElementCanUseExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Stamp service');
		$this->visibleElementFor(4242, 4343);

		$usable = $this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);

		self::assertSame($integration->id, $usable->id);
	}

	public function testSignerWithTwoVisibleSignatureElementsCannotUseExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Two stamps service');
		$this->visibleElementFor(4242, 4343);
		$this->visibleElementFor(4242, 4343);

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);
	}

	public function testListIsEmptyWhenTheSignerHasTwoVisibleSignatureElements(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration('Two stamps listed service');
		$this->visibleElementFor(4242, 4343);
		$this->visibleElementFor(4242, 4343);

		self::assertSame([], $this->access->listUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE)));
	}

	public function testVisibleSignatureElementOfAnotherSignerDoesNotBlockExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Other stamp service');
		$this->visibleElementFor(4242, 4444);

		$usable = $this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE), $integration->id);

		self::assertSame($integration->id, $usable->id);
	}

	public function testSignerWhoseGeolocationIsRequiredCannotUseExternalSigning(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Geolocation service');

		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE, ['deviceGeolocationRequirement' => 'required']), $integration->id);
	}

	/** @return array<string, array{string}> */
	public static function geolocationRequirementsThatAllowExternalSigning(): array {
		return ['optional' => ['optional'], 'disabled' => ['disabled']];
	}

	#[DataProvider('geolocationRequirementsThatAllowExternalSigning')]
	public function testGeolocationThatIsNotRequiredStillAllowsExternalSigning(string $requirement): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Unrequired geolocation service');

		$usable = $this->access->requireUsable($this->requestOwnedBy(self::OWNER_ELSEWHERE, ['deviceGeolocationRequirement' => $requirement]), $integration->id);

		self::assertSame($integration->id, $usable->id);
	}

	/** @return array<string, array{\Closure(File): void}> */
	public static function documentsThatExternalSigningCannotPublish(): array {
		return [
			'envelope' => [static fn (File $file) => $file->setNodeTypeEnum(NodeType::ENVELOPE)],
			'document inside an envelope' => [static fn (File $file) => $file->setParentFileId(4141)],
		];
	}

	/** @param \Closure(File): void $placeInEnvelope */
	#[DataProvider('documentsThatExternalSigningCannotPublish')]
	public function testEnvelopeDocumentsAreNotOfferedExternalSigning(\Closure $placeInEnvelope): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Envelope service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE);
		$placeInEnvelope($request->file);

		self::assertSame([], $this->access->listUsable($request));
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($request, $integration->id);
	}

	public function testSignerIsOfferedExternalSigningBeforeIdentificationWhenAnIntegrationIsUsable(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration('Offered service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE);

		self::assertTrue($this->access->isOfferedTo($request->file, $request->signRequest));
	}

	public function testSignerIsNotOfferedExternalSigningWithoutAUsableIntegration(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration('Unsupported offer service');
		$this->providers->refusesEveryIntegration = true;
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE);

		self::assertFalse($this->access->isOfferedTo($request->file, $request->signRequest));
	}

	public function testSignerIsNotOfferedExternalSigningWhenThePolicyDeniesIt(): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, false);
		$this->enabledIntegration('Denied offer service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE);

		self::assertFalse($this->access->isOfferedTo($request->file, $request->signRequest));
	}

	/** @param \Closure(File): void $placeInEnvelope */
	#[DataProvider('documentsThatExternalSigningCannotPublish')]
	public function testEnvelopeDocumentsAreNotOfferedBeforeIdentification(\Closure $placeInEnvelope): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$this->enabledIntegration('Envelope offer service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE);
		$placeInEnvelope($request->file);

		self::assertFalse($this->access->isOfferedTo($request->file, $request->signRequest));
	}

	/** @return array<string, array{?RequestedSigningMethod}> */
	public static function requirementsThatKeepTheSignerOnLibreSign(): array {
		return [
			'requester chose nothing' => [null],
			'requester chose LibreSign' => [RequestedSigningMethod::LIBRESIGN],
		];
	}

	#[DataProvider('requirementsThatKeepTheSignerOnLibreSign')]
	public function testSignerTheRequesterKeptOnLibreSignCannotUseExternalSigning(?RequestedSigningMethod $requirement): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Requester denied service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE, [], $requirement);

		self::assertFalse($this->access->isOfferedTo($request->file, $request->signRequest));
		self::assertSame([], $this->access->listUsable($request));
		$this->expectException(ExternalSigningAccessDeniedException::class);
		$this->access->requireUsable($request, $integration->id);
	}

	/** @return array<string, array{RequestedSigningMethod}> */
	public static function requirementsThatAllowExternalSigning(): array {
		return [
			'external certificate required' => [RequestedSigningMethod::EXTERNAL_CERTIFICATE],
			'signer chooses' => [RequestedSigningMethod::SIGNER_CHOICE],
		];
	}

	#[DataProvider('requirementsThatAllowExternalSigning')]
	public function testSignerTheRequesterAllowedCanUseExternalSigning(RequestedSigningMethod $requirement): void {
		$this->policies->saveSystem(ExternalSigningPolicy::KEY, true);
		$integration = $this->enabledIntegration('Requester allowed service');
		$request = $this->requestOwnedBy(self::OWNER_ELSEWHERE, [], $requirement);

		self::assertTrue($this->access->isOfferedTo($request->file, $request->signRequest));
		self::assertSame($integration->id, $this->access->requireUsable($request, $integration->id)->id);
	}

	private function visibleElementFor(int $fileId, int $signRequestId): void {
		$element = new FileElement();
		$element->setFileId($fileId);
		$element->setSignRequestId($signRequestId);
		$element->setType('signature');
		$element->setPage(1);
		$element->setUrx(200);
		$element->setUry(100);
		$element->setLlx(100);
		$element->setLly(50);
		$element->setCreatedAt(new \DateTime());
		$this->createdElements[] = Server::get(FileElementMapper::class)->insert($element);
	}

	private function enabledIntegration(string $name): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, $name, ['baseUrl' => 'https://csc.example.org'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	/** @param array<string, mixed> $metadata */
	private function requestOwnedBy(
		?string $ownerId,
		array $metadata = [],
		?RequestedSigningMethod $requestedSigningMethod = RequestedSigningMethod::SIGNER_CHOICE,
	): AuthorizedRequest {
		$file = new File();
		$file->setId(4242);
		if ($ownerId !== null) {
			$file->setUserId($ownerId);
		}
		$signRequest = new SignRequest();
		$signRequest->setId(4343);
		if ($requestedSigningMethod instanceof \OCA\Libresign\Service\Signing\RequestedSigningMethod) {
			$metadata[RequestedSigningMethod::METADATA_KEY] = $requestedSigningMethod->value;
		}
		$signRequest->setMetadata($metadata);
		return new AuthorizedRequest($file, $signRequest, 'sign-request:4343');
	}

	private function clearPolicies(): void {
		$this->policies->clearGroupPolicy(ExternalSigningPolicy::KEY, self::ENABLED_GROUP);
		$this->policies->clearSystem(ExternalSigningPolicy::KEY);
	}
}
