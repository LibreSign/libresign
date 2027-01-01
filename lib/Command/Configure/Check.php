<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Command\Configure;

use OC\Core\Command\Base;
use OCA\Libresign\Service\SetupCheck\ConfigureCheckResult;
use OCA\Libresign\Service\SetupCheckResultService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableCell;
use Symfony\Component\Console\Helper\TableCellStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'libresign:configure:check', description: 'Check configure')]
class Check extends Base {

	public function __construct(
		private SetupCheckResultService $setupCheckResultService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->addOption(
				name: 'sign',
				shortcut: 's',
				mode: InputOption::VALUE_NONE,
				description: 'Check requirements to sign document'
			)
			->addOption(
				name: 'certificate',
				shortcut: 'c',
				mode: InputOption::VALUE_NONE,
				description: 'Check requirements to use root certificate'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$sign = $input->getOption('sign');
		$certificate = $input->getOption('certificate');
		$all = (!$sign && !$certificate);

		$allChecks = $this->setupCheckResultService->getFormattedChecks();

		$filteredRows = array_filter($allChecks, function (ConfigureCheckResult $check) use ($all, $sign, $certificate): bool {
			if ($all) {
				return true;
			}
			if ($sign && $check->getCategory() === 'system') {
				return true;
			}
			return $certificate && $check->getCategory() === 'security';
		});

		if ($filteredRows !== []) {
			$table = new Table($output);
			$table->setColumnMaxWidth(3, 40);
			foreach ($filteredRows as $row) {
				$table->addRow([
					new TableCell($row->getStatus(), ['style' => new TableCellStyle([
						'bg' => $this->getStatusColor($row->getStatus()),
						'fg' => 'black',
						'align' => 'center',
					])]),
					$row->getResource(),
					$row->getMessage(),
					$row->getTip(),
				]);
			}
			$table
				->setHeaders([
					'Status',
					'Resource',
					'Message',
					'Tip',
				])
				->setStyle('symfony-style-guide')
				->render();
		}

		return Command::SUCCESS;
	}

	private function getStatusColor(string $status): string {
		return match ($status) {
			'success' => 'green',
			'error' => 'red',
			'info' => 'bright-yellow',
			default => 'red',
		};
	}
}
