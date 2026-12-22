<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Search;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequestMapper;
use OCP\App\IAppManager;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

class FileSearchProvider implements IProvider {
	public function __construct(
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IRootFolder $rootFolder,
		private IAppManager $appManager,
		private IMimeTypeDetector $mimeTypeDetector,
		private SignRequestMapper $fileMapper,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'libresign_files';
	}

	#[\Override]
	public function getName(): string {
		// TRANSLATORS Nextcloud unified search provider name for finding LibreSign documents.
		return $this->l10n->t('LibreSign documents');
	}

	#[\Override]
	public function getOrder(string $route, array $routeParameters): int {
		if (str_starts_with($route, Application::APP_ID . '.')) {
			return 0;
		}
		return 10;
	}

	#[\Override]
	public function search(IUser $user, ISearchQuery $query): SearchResult {
		if (!$this->appManager->isEnabledForUser(Application::APP_ID, $user)) {
			// TRANSLATORS Nextcloud unified search provider name for finding LibreSign documents.
			return SearchResult::complete($this->l10n->t('LibreSign documents'), []);
		}

		$term = $query->getTerm();
		$limit = $query->getLimit();
		$offset = $query->getCursor();

		$isOffsetAnInt = is_null($offset) || is_int($offset) || ctype_digit($offset);
		if ($isOffsetAnInt) {
			$offset = (int)$offset;
		} else {
			return SearchResult::complete($this->l10n->t('LibreSign documents'), []);
		}

		$isOffsetPositive = $offset >= 0;
		$isOffsetNotOverflowing = $offset + $limit < PHP_INT_MAX;

		$isLimitStrictlyPositive = $limit > 0;

		if (!$isOffsetPositive || !$isOffsetNotOverflowing || !$isLimitStrictlyPositive) {
			return SearchResult::complete($this->l10n->t('LibreSign documents'), []);
		}

		try {
			$files = $this->fileMapper->getFilesToSearchProvider($user, $term, $limit + 1, $offset);
		} catch (\Exception) {
			// TRANSLATORS Nextcloud unified search provider name for finding LibreSign documents.
			return SearchResult::complete($this->l10n->t('LibreSign documents'), []);
		}

		$hasNextPage = count($files) > $limit;
		$files = array_slice($files, 0, $limit);
		$results = array_map(fn (File $file): SearchResultEntry => $this->formatResult($file, $user), $files);

		// TRANSLATORS Nextcloud unified search provider name for finding LibreSign documents.
		$name = $this->l10n->t('LibreSign documents');

		if ($hasNextPage) {
			return SearchResult::paginated($name, $results, $offset + $limit);
		}
		return SearchResult::complete($name, $results);
	}

	private function formatResult(File $file, IUser $user): SearchResultEntry {
		// Participants find documents of other people: the place where the
		// owner keeps the file is the owner's business, not theirs.
		$isOwner = $file->getUserId() === $user->getUID();
		$userFolder = $this->rootFolder->getUserFolder($file->getUserId());
		$thumbnailUrl = '';
		$subline = '';
		$icon = '';
		$path = '';

		try {
			$nodes = $userFolder->getById($file->getNodeId());
			if (!empty($nodes)) {
				$node = array_shift($nodes);

				$icon = $this->mimeTypeDetector->mimeTypeIcon($node->getMimetype());

				$thumbnailUrl = $this->urlGenerator->linkToRouteAbsolute(
					'ocs.libresign.File.getThumbnailByFileId',
					[
						'apiVersion' => 'v1',
						'x' => 32,
						'y' => 32,
						'fileId' => $file->getId()
					]
				);

				if ($isOwner) {
					$path = $userFolder->getRelativePath($node->getPath());
					$subline = $this->formatSubline($path);
				}
			}
		} catch (\Exception) {
		}

		if ($isOwner) {
			$link = $this->urlGenerator->linkToRouteAbsolute(
				'libresign.page.indexFPath',
				['path' => 'filelist/sign']
			);
			$link .= '?uuid=' . urlencode($file->getUuid());
		} else {
			$link = $this->urlGenerator->linkToRouteAbsolute(
				'libresign.page.indexFPath',
				['path' => 'validation/' . $file->getUuid()]
			);
		}

		$searchResultEntry = new SearchResultEntry(
			$thumbnailUrl,
			$file->getName(),
			$subline,
			$link,
			$icon,
		);

		if ($isOwner) {
			$searchResultEntry->addAttribute('fileId', (string)$file->getNodeId());
			$searchResultEntry->addAttribute('path', $path);
		}

		return $searchResultEntry;
	}

	private function formatSubline(string $path): string {
		if (strrpos($path, '/') > 0) {
			$path = ltrim(dirname($path), '/');
			// TRANSLATORS This string indicates the location of a file in a given path.
			return $this->l10n->t('in %s', [$path]);
		} else {
			return '';
		}
	}
}
