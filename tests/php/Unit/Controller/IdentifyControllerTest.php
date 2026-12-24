<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Controller;

use OCA\Libresign\Collaboration\Collaborators\AccountPhonePlugin;
use OCA\Libresign\Collaboration\Collaborators\ContactPhonePlugin;
use OCA\Libresign\Collaboration\Collaborators\ManualPhonePlugin;
use OCA\Libresign\Collaboration\Collaborators\SignerPlugin;
use OCA\Libresign\Controller\IdentifyController;
use OCA\Libresign\Service\Identify\ResultEnricher;
use OCA\Libresign\Service\Identify\ResultFilter;
use OCA\Libresign\Service\Identify\ResultFormatter;
use OCA\Libresign\Service\Identify\SearchNormalizer;
use OCA\Libresign\Service\Identify\ShareTypeResolver;
use OCA\Libresign\Service\Identify\SignerSearchContext;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IRequest;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class FakeCollaboratorSearch implements ISearch {
	public array $pluginList = [];
	public array $lastSearchCall = [];

	public function search($search, array $shareTypes, $lookup, $limit, $offset): array {
		$this->lastSearchCall = [
			'search' => $search,
			'shareTypes' => $shareTypes,
			'lookup' => $lookup,
			'limit' => $limit,
			'offset' => $offset,
		];
		return [['exact' => [], 'wide' => []], false];
	}

	public function filteredSearch(string $search, array $shareTypes, bool $lookup, ?string $itemType, ?string $itemId, int $limit, int $offset): array {
		return $this->search($search, $shareTypes, $lookup, $limit, $offset);
	}

	public function registerPlugin(array $pluginInfo): void {
	}
}

class IdentifyControllerTest extends TestCase {
	private FakeCollaboratorSearch $collaboratorSearch;
	private ShareTypeResolver&MockObject $shareTypeResolver;
	private IdentifyController $controller;

	protected function setUp(): void {
		$request = $this->createStub(IRequest::class);
		$this->collaboratorSearch = new FakeCollaboratorSearch();
		$this->shareTypeResolver = $this->createMock(ShareTypeResolver::class);
		$searchNormalizer = $this->createMock(SearchNormalizer::class);
		$signerSearchContext = $this->createStub(SignerSearchContext::class);
		$resultFilter = $this->createMock(ResultFilter::class);
		$resultFormatter = $this->createMock(ResultFormatter::class);
		$resultEnricher = $this->createMock(ResultEnricher::class);
		$policyService = $this->createMock(PolicyService::class);

		$this->controller = new IdentifyController(
			$request,
			$this->collaboratorSearch,
			$this->shareTypeResolver,
			$searchNormalizer,
			$signerSearchContext,
			$resultFilter,
			$resultFormatter,
			$resultEnricher,
			$policyService,
		);

		$searchNormalizer
			->method('normalize')
			->willReturnCallback(fn (string $search): string => $search);

		$resultFilter
			->method('unify')
			->willReturnCallback(fn (array $value): array => $value);
		$resultFilter
			->method('excludeEmpty')
			->willReturnCallback(fn (array $value): array => $value);
		$resultFilter
			->method('excludeNotAllowed')
			->willReturnCallback(fn (array $value, ...$_): array => $value);

		$policyService
			->method('resolve')
			->willReturn(
				(new ResolvedPolicy())->setEffectiveValue([
					['name' => 'whatsapp', 'enabled' => true],
					['name' => 'whatsappbusiness', 'enabled' => true],
					['name' => 'email', 'enabled' => true],
				]),
			);

		$resultFormatter
			->method('formatForNcSelect')
			->willReturn([]);
		$resultFormatter
			->method('replaceShareTypeWithMethod')
			->willReturnCallback(fn (array $value): array => $value);

		$resultEnricher
			->method('addHerselfAccount')
			->willReturnCallback(fn (array $value): array => $value);
		$resultEnricher
			->method('addHerselfEmail')
			->willReturnCallback(fn (array $value): array => $value);
		$resultEnricher
			->method('addEmailNotificationPreference')
			->willReturnCallback(fn (array $value): array => $value);
	}

	public function testSearchWithWhatsappMethodDoesNotRequestAccountOrEmailShareTypes(): void {
		$expectedShareTypes = [
			SignerPlugin::TYPE_SIGNER,
			AccountPhonePlugin::TYPE_SIGNER_ACCOUNT_PHONE,
			ContactPhonePlugin::TYPE_SIGNER_CONTACT_PHONE,
			ManualPhonePlugin::TYPE_SIGNER_MANUAL_PHONE,
		];

		$this->shareTypeResolver
			->expects($this->once())
			->method('resolve')
			->with('whatsapp')
			->willReturn($expectedShareTypes);

		$response = $this->controller->search('a', 'whatsapp');
		$shareTypes = $this->collaboratorSearch->lastSearchCall['shareTypes'];

		$this->assertSame($expectedShareTypes, $shareTypes);
		$this->assertSame([], $response->getData());
	}

	public function testSearchWithWhatsappBusinessMethodDoesNotRequestAccountOrEmailShareTypes(): void {
		$expectedShareTypes = [
			SignerPlugin::TYPE_SIGNER,
			AccountPhonePlugin::TYPE_SIGNER_ACCOUNT_PHONE,
			ContactPhonePlugin::TYPE_SIGNER_CONTACT_PHONE,
			ManualPhonePlugin::TYPE_SIGNER_MANUAL_PHONE,
		];

		$this->shareTypeResolver
			->expects($this->once())
			->method('resolve')
			->with('whatsappbusiness')
			->willReturn($expectedShareTypes);

		$response = $this->controller->search('a', 'whatsappbusiness');
		$shareTypes = $this->collaboratorSearch->lastSearchCall['shareTypes'];

		$this->assertSame($expectedShareTypes, $shareTypes);
		$this->assertSame([], $response->getData());
	}

	public function testSearchWithEmailMethodRequestsEmailShareTypeAndNotUserShareType(): void {
		$expectedShareTypes = [
			SignerPlugin::TYPE_SIGNER,
			IShare::TYPE_EMAIL,
		];

		$this->shareTypeResolver
			->expects($this->once())
			->method('resolve')
			->with('email')
			->willReturn($expectedShareTypes);

		$response = $this->controller->search('a', 'email');
		$shareTypes = $this->collaboratorSearch->lastSearchCall['shareTypes'];

		$this->assertSame($expectedShareTypes, $shareTypes);
		$this->assertSame([], $response->getData());
	}
}
