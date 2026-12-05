<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Settings;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Handler\CertificateEngine\OpenSslHandler;
use OCA\Libresign\Service\AccountService;
use OCA\Libresign\Service\CertificatePolicyService;
use OCA\Libresign\Service\ExperimentalFeaturesService;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Settings\Admin;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @internal
 */
final class AdminTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private Admin $admin;
	private IInitialState&MockObject $initialState;
	private AccountService&MockObject $accountService;
	private IUserSession&MockObject $userSession;
	private CertificateEngineFactory&MockObject $certificateEngineFactory;
	private CertificatePolicyService&MockObject $certificatePolicyService;
	private IAppConfig $appConfig;
	private PolicyService&MockObject $policyService;
	private ExperimentalFeaturesService&MockObject $experimentalFeatures;
	#[\Override]
	public function setUp(): void {
		$this->initialState = $this->createMock(IInitialState::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->certificateEngineFactory = $this->createMock(CertificateEngineFactory::class);
		$this->certificatePolicyService = $this->createMock(CertificatePolicyService::class);
		$this->appConfig = static::getMockAppConfigWithReset();
		$this->policyService = $this->createMock(PolicyService::class);
		$this->experimentalFeatures = $this->createMock(ExperimentalFeaturesService::class);
		$this->admin = new Admin(
			$this->initialState,
			$this->accountService,
			$this->userSession,
			$this->certificateEngineFactory,
			$this->certificatePolicyService,
			$this->appConfig,
			$this->policyService,
			$this->experimentalFeatures,
		);
		$this->stubGetFormDependencies();
	}

	/**
	 * Stubs all service dependencies of getForm() with safe neutral values so
	 * individual tests only need to configure what they actually exercise.
	 */
	private function stubGetFormDependencies(): void {
		$this->accountService->method('getConfig')->willReturn([]);
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->policyService->method('getAllRuleCounts')->willReturn([]);
		$this->policyService->method('resolveKnownPolicyStatesWithRuleCounts')->willReturn([]);

		$engine = $this->createMock(OpenSslHandler::class);
		$engine->method('getName')->willReturn('openssl');
		$this->certificateEngineFactory->method('getEngine')->willReturn($engine);

		$this->certificatePolicyService->method('getOid')->willReturn('');
		$this->certificatePolicyService->method('getCps')->willReturn('');
	}

	public function testGetSessionReturningAppId():void {
		$this->assertEquals($this->admin->getSection(), Application::APP_ID);
	}

	public function testGetPriority():void {
		$this->assertEquals($this->admin->getPriority(), 100);
	}

	public function testGetFormSetsWorkerSrcCspForPdfPreview(): void {
		$response = $this->admin->getForm();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		$this->assertStringContainsString("worker-src 'self' blob:", $policy);
	}

	#[DataProvider('provideExperimentalFeaturesStates')]
	public function testGetFormProvidesTheExperimentalFeaturesGate(bool $enabled): void {
		$this->experimentalFeatures->method('isEnabled')->willReturn($enabled);
		$providedState = [];
		$this->initialState
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$providedState): void {
				$providedState[$key] = $value;
			});

		$this->admin->getForm();

		$this->assertSame($enabled, $providedState['experimental_features'] ?? null);
	}

	public static function provideExperimentalFeaturesStates(): array {
		return ['enabled' => [true], 'disabled' => [false]];
	}

	public function testGetFormDoesNotProvideLegacyFooterDefaultInitialState(): void {
		$providedState = [];

		$this->initialState
			->expects($this->atLeastOnce())
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$providedState): void {
				$providedState[$key] = $value;
			});

		$this->admin->getForm();

		$this->assertArrayNotHasKey('footer_default_template', $providedState);
	}
}
