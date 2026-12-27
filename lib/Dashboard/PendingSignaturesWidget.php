<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreSign
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Dashboard;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Service\File\FileResponseOptions;
use OCA\Libresign\Service\File\SignersLoader;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Vendor\Pagerfanta\Exception\OutOfRangeCurrentPageException;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use Override;

class PendingSignaturesWidget implements IAPIWidget, IAPIWidgetV2, IButtonWidget, IConditionalWidget, IIconWidget {
	private const int FILES_PER_PAGE = 100;

	public function __construct(
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private SignRequestMapper $signRequestMapper,
		private IUserSession $userSession,
		private CertificateEngineFactory $certificateEngineFactory,
		private IdentifyMethodService $identifyMethodService,
		private SignersLoader $signersLoader,
		private IUserManager $userManager,
	) {
	}

	#[Override]
	public function getId(): string {
		return 'libresign_pending_signatures';
	}

	#[Override]
	public function getTitle(): string {
		// TRANSLATORS Dashboard widget title listing documents still waiting for the current user's signature.
		return $this->l10n->t('Pending signatures');
	}

	#[Override]
	public function getOrder(): int {
		return 10;
	}

	#[Override]
	public function getIconClass(): string {
		return 'icon-libresign';
	}

	#[Override]
	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		);
	}

	#[Override]
	public function getUrl(): ?string {
		return $this->urlGenerator->linkToRouteAbsolute('libresign.page.index');
	}

	#[Override]
	public function load(): void {
		// No special loading required
	}

	#[Override]
	public function isEnabled(): bool {
		return $this->certificateEngineFactory->getEngine()->isSetupOk();
	}

	#[Override]
	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$user = $this->userSession->getUser();
		if (!$user) {
			// TRANSLATORS Dashboard error shown when the logged-in account cannot be resolved.
			return new WidgetItems([], $this->l10n->t('User not found'));
		}

		$items = [];
		$options = (new FileResponseOptions())->setMe($user);
		$page = 1;
		$lastPage = null;

		while ($limit > 0) {
			try {
				$result = $this->signRequestMapper->getFilesAssociatedFilesWithMe(
					$user,
					['status' => [FileStatus::ABLE_TO_SIGN->value, FileStatus::PARTIAL_SIGNED->value]],
					$page,
					self::FILES_PER_PAGE,
					['sortBy' => 'created_at', 'sortDirection' => 'desc']
				);
			} catch (OutOfRangeCurrentPageException) {
				break;
			}
			$lastPage ??= $result['pagination']->getNbPages();

			$signRequestsByFile = $this->getSignRequestsByFile($result['data']);
			$identifyMethods = $this->identifyMethodService->setIsRequest(false)->getIdentifyMethodsFromSignRequestIds(
				array_map(static fn (SignRequest $signRequest): int => $signRequest->getId(), array_merge(...$signRequestsByFile)),
			);
			// The service scans every instance it has kept, so keep only one page of them.
			$this->identifyMethodService->clearCache();

			foreach ($result['data'] as $fileEntity) {
				$signRequests = $signRequestsByFile[$fileEntity->getId()] ?? [];

				foreach ($signRequests as $signRequest) {
					if (!$options->isViewerOfSigner($identifyMethods[$signRequest->getId()] ?? [])
						|| !$this->signersLoader->isSignersTurn($fileEntity, $signRequest, $signRequests)
					) {
						continue;
					}

					$item = new WidgetItem(
						$fileEntity->getName(),
						$this->getSubtitle($fileEntity),
						$this->urlGenerator->linkToRouteAbsolute('libresign.page.signFPath', ['uuid' => $signRequest->getUuid(), 'path' => 'pdf']),
						$this->urlGenerator->getAbsoluteURL(
							$this->urlGenerator->imagePath('core', 'filetypes/application-pdf.svg')
						),
						$this->getTimestamp($fileEntity)
					);

					$items[] = $item;
					if (count($items) >= $limit) {
						break 3;
					}
				}
			}
			if ($page >= $lastPage || empty($result['data'])) {
				break;
			}
			$page++;
		}

		return new WidgetItems(
			$items,
			// TRANSLATORS Empty dashboard state shown when there are no documents waiting for the current user's signature.
			$items === [] ? $this->l10n->t('No pending signatures') : '',
		);
	}

	/**
	 * @param list<File> $files
	 * @return array<int, list<SignRequest>>
	 */
	private function getSignRequestsByFile(array $files): array {
		if ($files === []) {
			return [];
		}
		$fileIds = array_map(static fn (File $file): int => $file->getId(), $files);
		$signRequestsByFile = [];
		foreach ($this->signRequestMapper->getByMultipleFileId($fileIds) as $signRequest) {
			// The mapper also returns the signers of envelope children.
			$fileId = $signRequest->getFileId();
			if ($fileId !== null && in_array($fileId, $fileIds, true)) {
				$signRequestsByFile[$fileId][] = $signRequest;
			}
		}
		return $signRequestsByFile;
	}

	private function getSubtitle(File $fileEntity): string {
		$displayName = $this->userManager->get($fileEntity->getUserId())?->getDisplayName() ?? $fileEntity->getUserId();
		$createdAt = $fileEntity->getCreatedAt();
		if ($createdAt instanceof \DateTime) {
			$date = $createdAt->format('d/m/Y');
			// TRANSLATORS Subtitle in pending-signature widget. %1$s is the requester name and %2$s is the request creation date.
			return $this->l10n->t('From: %1$s • Date: %2$s', [$displayName, $date]);
		}
		// TRANSLATORS Subtitle in pending-signature widget. %s is the requester name.
		return $this->l10n->t('From: %s', [$displayName]);
	}

	private function getTimestamp(File $fileEntity): string {
		$createdAt = $fileEntity->getCreatedAt();
		if ($createdAt instanceof \DateTime) {
			return (string)$createdAt->getTimestamp();
		}
		return '';
	}

	#[Override]
	public function getItems(string $userId, ?string $since = null, int $limit = 7): array {
		$widgetItems = $this->getItemsV2($userId, $since, $limit);
		return array_values($widgetItems->getItems());
	}

	#[Override]
	public function getWidgetButtons(string $userId): array {
		return [
			new WidgetButton(
				WidgetButton::TYPE_MORE,
				$this->urlGenerator->linkToRouteAbsolute('libresign.page.index'),
				// TRANSLATORS Dashboard button that opens the full list of documents related to signatures.
				$this->l10n->t('View all documents')
			),
		];
	}
}
