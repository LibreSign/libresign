<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Command\Signing;

use OCA\Libresign\Service\Signing\External\OperatorReconciliation;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ReconcileExternal extends Command {
	public function __construct(
		private OperatorReconciliation $reconciliation,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('libresign:external-signing:reconcile')
			->setDescription('Inspect a CSC session or explicitly close an irrecoverable submission')
			->addArgument('session', InputArgument::OPTIONAL, 'Public CSC session ID (omit to list unresolved submissions)')
			->addOption('integration', null, InputOption::VALUE_REQUIRED, 'Filter unresolved submissions by integration ID')
			->addOption('after', null, InputOption::VALUE_REQUIRED, 'List the next page using the printed cursor', '0')
			->addOption('abandon', null, InputOption::VALUE_REQUIRED, 'Close the session at the inspected revision; never permits another CSC submission')
			->addOption('writers-stopped', null, InputOption::VALUE_NONE, 'Confirm that HTTP, background jobs and external storage writers are stopped')
			->setHelp(
				"Read-only unless --abandon=REVISION is supplied. First try normal signer recovery.\n"
				. "Abandonment is irreversible: it does not establish whether the remote provider signed.\n"
				. "The submission ledger, exclusive request slot and encrypted signing evidence are retained.\n"
				. "A recorded, unchanged, unreferenced publication artifact is removed only when all writers are stopped.\n"
				. 'Never remove legacy or modified artifacts automatically. Inspect them manually.'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$io = new SymfonyStyle($input, $output);
		$id = $input->getArgument('session');
		try {
			if ($id === null) {
				if ($input->getOption('abandon') !== null || $input->getOption('writers-stopped')) {
					$io->error('Select an individual session before abandonment.');
					return self::INVALID;
				}
				$after = filter_var($input->getOption('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
				if ($after === false) {
					$io->error('--after requires a nonnegative cursor');
					return self::INVALID;
				}
				$integration = $input->getOption('integration');
				$page = $this->reconciliation->list($integration === null ? null : (string)$integration, $after);
				$io->table(['Session', 'SignRequest', 'Integration', 'Revision', 'Status'], array_map('array_values', $page['items']));
				if ($page['nextCursor'] !== null) {
					$io->note('Next page: --after=' . $page['nextCursor']);
				}
				return self::SUCCESS;
			}
			if ($input->getOption('integration') !== null || $input->getOption('after') !== '0') {
				$io->error('--integration and --after are only for listing sessions');
				return self::INVALID;
			}
			$id = (string)$id;
			$state = $this->reconciliation->inspect($id);
			$io->definitionList(
				['Session' => $state['id']],
				['SignRequest' => (string)$state['signRequestId']],
				['Integration' => $state['integrationId']],
				['Revision' => (string)$state['revision']],
				['Status' => $state['status']],
				['Local operation' => $state['operationId'] ?? '-'],
				['Attempt status' => $state['attemptStatus'] ?? '-'],
				['Recorded artifact node' => $state['artifact'] === null ? '-' : (string)$state['artifact']->nodeId],
				['Artifact SHA-256' => $state['artifact']?->sha256 ?? '-'],
				['Artifact removal confirmed' => $state['artifactRemoved'] ? 'yes' : 'no'],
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
			$result = $this->reconciliation->abandon($id, $revision, (bool)$input->getOption('writers-stopped'));
			$io->success('Session closed without authorizing a new CSC submission.');
			if ($result === 'removed') {
				$io->writeln('Recorded unpublished artifact removed.');
			} elseif ($result === 'already_removed') {
				$io->writeln('Recorded unpublished artifact was already removed.');
			} elseif ($result === 'absent_or_unreadable') {
				$io->warning('Recorded artifact is absent or unreadable; no file was deleted. Verify storage manually.');
				return self::FAILURE;
			} else {
				$io->note('No artifact journal. No file was deleted; inspect any legacy artifacts manually.');
			}
			return self::SUCCESS;
		} catch (\DomainException|\OutOfBoundsException|\InvalidArgumentException $e) {
			$io->error($e->getMessage());
			return self::FAILURE;
		}
	}
}
