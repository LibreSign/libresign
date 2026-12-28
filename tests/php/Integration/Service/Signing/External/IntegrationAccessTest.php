<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\ExternalSigningAccessDeniedException;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\ExternalSigning\ExternalSigningPolicy;
use OCA\Libresign\Service\Signing\External\AuthorizedRequest;
use OCA\Libresign\Service\Signing\External\IntegrationAccess;
use OCA\Libresign\Service\Signing\ExternalIntegrationAvailability;
use OCA\Libresign\Service\Signing\ExternalIntegrationRecord;
use OCA\Libresign\Service\Signing\ExternalIntegrationStore;
use OCA\Libresign\Service\Signing\Provider\Drivers\Csc\CscDriver;
use OCA\Libresign\Service\Signing\Provider\ExternalSigningDriverCatalog;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * @group DB
 */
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
		);
	}

	#[\Override]
	public function tearDown(): void {
		try {
			Server::get(IUserSession::class)->setUser(Server::get(\OCP\IUserManager::class)->get(self::ADMIN));
			$this->clearPolicies();
			foreach ($this->createdIntegrations as $publicId) {
				$record = $this->store->find($publicId);
				if ($record instanceof \OCA\Libresign\Service\Signing\ExternalIntegrationRecord) {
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

	private function enabledIntegration(string $name): ExternalIntegrationRecord {
		$created = $this->store->create(CscDriver::ID, $name, ['baseUrl' => 'https://csc.example.org'], []);
		$this->createdIntegrations[] = $created->id;
		return $this->store->setEnabled($created->id, $created->revision, true);
	}

	private function requestOwnedBy(?string $ownerId): AuthorizedRequest {
		$file = new File();
		$file->setId(4242);
		if ($ownerId !== null) {
			$file->setUserId($ownerId);
		}
		$signRequest = new SignRequest();
		$signRequest->setId(4343);
		return new AuthorizedRequest($file, $signRequest, 'sign-request:4343');
	}

	private function clearPolicies(): void {
		$this->policies->clearGroupPolicy(ExternalSigningPolicy::KEY, self::ENABLED_GROUP);
		$this->policies->clearSystem(ExternalSigningPolicy::KEY);
	}
}
