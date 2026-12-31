<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Command\Signing;

use OCA\Libresign\Exception\ExternalSigningRevisionConflictException;
use OCA\Libresign\Service\Signing\External\PublicationArtifact;
use OCA\Libresign\Service\Signing\External\PublicationArtifactCleanup;
use OCA\Libresign\Service\Signing\External\SessionState;
use OCA\Libresign\Service\Signing\External\SessionStore;
use OCA\Libresign\Service\Signing\External\SignedFileUpdate;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ReconcileExternal extends Command {
	public function __construct(
		private SessionStore $sessions,
		private PublicationArtifactCleanup $artifacts,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('libresign:external-signing:reconcile')
			->setDescription('Inspect an external signing session or explicitly close an irrecoverable submission')
			->addArgument('session', InputArgument::OPTIONAL, 'Public signing session ID (omit to list unresolved submissions and closed ones still holding their signer)')
			->addOption('integration', null, InputOption::VALUE_REQUIRED, 'Filter the listed submissions by integration ID')
			->addOption('after', null, InputOption::VALUE_REQUIRED, 'List the next page using the printed cursor', '0')
			->addOption('abandon', null, InputOption::VALUE_REQUIRED, 'Close the session at the inspected revision; never permits another submission')
			->addOption('release-signer', null, InputOption::VALUE_REQUIRED, 'Let the signer of a closed submission start a new external signing, at the inspected revision')
			->setHelp(
				"Read-only unless --abandon=REVISION or --release-signer=REVISION is supplied. First try normal signer recovery.\n"
				. "Abandonment is irreversible: it does not establish whether the remote provider signed.\n"
				. "The encrypted prepared state, any received provider signature and the continuation data are deleted.\n"
				. "The submission ledger is retained while its sign request exists, and the signer keeps the request slot until --release-signer=REVISION is supplied.\n"
				. "Once the sign request is deleted and the session has expired, the retention job removes the session with its ledger.\n"
				. "Releasing lets that signer submit again, so the provider may produce a second signature for the request.\n"
				. 'An unpublished signed PDF left by the session is removed when it is unchanged and no document uses it,'
				. ' and an unpublished update of a signed PDF is undone when the file still holds exactly that update;'
				. ' run again with the new revision on a failed session to retry that removal.'
			);
	}

	private function unpublishedArtifact(PublicationArtifact|SignedFileUpdate|null $artifact, string $status, bool $removed, bool $kept): string {
		if ($artifact === null || $status === SessionState::COMPLETED->value) {
			return '-';
		}
		if ($removed) {
			return 'removed';
		}
		if ($kept) {
			return 'kept';
		}
		return $artifact instanceof SignedFileUpdate ? 'update of file ' . $artifact->nodeId : $artifact->name;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$io = new SymfonyStyle($input, $output);
		$id = $input->getArgument('session');
		try {
			if ($id === null) {
				if ($input->getOption('abandon') !== null || $input->getOption('release-signer') !== null) {
					$io->error('Select an individual session before abandonment or release.');
					return self::INVALID;
				}
				$after = filter_var($input->getOption('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
				if ($after === false) {
					$io->error('--after requires a nonnegative cursor');
					return self::INVALID;
				}
				$integration = $input->getOption('integration');
				$page = $this->sessions->listForOperator($integration === null ? null : (string)$integration, $after);
				$io->table(['Session', 'SignRequest', 'Integration', 'Revision', 'Status'], array_map(array_values(...), $page['items']));
				if ($page['nextCursor'] !== null) {
					$io->note('Next page: --after=' . $page['nextCursor']);
				}
				return self::SUCCESS;
			}
			if ($input->getOption('integration') !== null || $input->getOption('after') !== '0') {
				$io->error('--integration and --after are only for listing sessions');
				return self::INVALID;
			}
			$release = $input->getOption('release-signer');
			if ($release !== null) {
				if ($input->getOption('abandon') !== null) {
					$io->error('--abandon and --release-signer are separate steps');
					return self::INVALID;
				}
				$revision = filter_var($release, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
				if ($revision === false) {
					$io->error('--release-signer requires the inspected positive revision');
					return self::INVALID;
				}
				$this->sessions->releaseForOperator((string)$id, $revision);
				$io->success('The signer can start a new external signing for this request.');
				return self::SUCCESS;
			}
			$id = (string)$id;
			$state = $this->sessions->inspectForOperator($id);
			$io->definitionList(
				['Session' => $state['id']],
				['SignRequest' => (string)$state['signRequestId']],
				['Integration' => $state['integrationId']],
				['Revision' => (string)$state['revision']],
				['Status' => $state['status']],
				['Local operation' => $state['operationId'] ?? '-'],
				['Attempt status' => $state['attemptStatus'] ?? '-'],
				['Unpublished signed PDF' => $this->unpublishedArtifact($state['artifact'], $state['status'], $state['artifactRemoved'], $state['artifactKept'])],
			);
			$abandon = $input->getOption('abandon');
			if ($abandon === null) {
				$io->note('Inspection only: no state was changed.');
				return self::SUCCESS;
			}
			$revision = filter_var($abandon, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($revision === false) {
				$io->error('--abandon requires the inspected positive revision');
				return self::INVALID;
			}
			if ($state['status'] === SessionState::FAILED->value && $state['artifact'] !== null && !$state['artifactRemoved']) {
				if ($revision !== $state['revision']) {
					throw new ExternalSigningRevisionConflictException('Signing session changed concurrently');
				}
			} else {
				$this->sessions->abandonForOperator($id, $revision);
				$io->success('Session closed without authorizing a new submission.');
			}
			try {
				$removal = $this->artifacts->discard($id);
			} catch (\Throwable $exception) {
				$current = $this->sessions->inspectForOperator($id);
				$io->error('The unpublished signed PDF could not be removed (' . $exception::class . '). '
					. 'Retry with --abandon=' . $current['revision'] . '.');
				return self::FAILURE;
			}
			if ($removal === 'preserved') {
				$io->warning('The unpublished signed PDF was changed or is used by a document; it was kept.');
			} elseif ($removal === 'removed') {
				$io->success('The unpublished signed PDF was removed.');
			}
			return self::SUCCESS;
		} catch (\InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return self::INVALID;
		} catch (\DomainException|\OutOfBoundsException $exception) {
			$io->error($exception->getMessage());
			return self::FAILURE;
		}
	}
}
