<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Command\Crl;

use DateTime;
use OCA\Libresign\Service\Crl\CrlService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'libresign:crl:cleanup', description: 'Clean up expired certificates from the CRL database')]
class Cleanup extends Command {
	public function __construct(
		private CrlService $crlService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->addOption(
				'period',
				'p',
				InputOption::VALUE_REQUIRED,
				'Clean up expired certificates older than specified period (e.g., "1 year", "6 months")',
				'1 year'
			)
			->addOption(
				'dry-run',
				null,
				InputOption::VALUE_NONE,
				'Show what would be cleaned without making changes'
			);
	}

	private const string PERIOD_PART = '(\\d{1,4})\\s*(minute|hour|day|week|month|year)s?';

	/**
	 * Only explicit amounts are accepted. DateTime::modify() parses other text
	 * too, and how it reads a sign depends on the PHP version: on some, "-1 year"
	 * became a cleanup of everything older than a year.
	 */
	private function getCleanupDate(string $period): ?DateTime {
		if (preg_match('/^\\s*(?:' . self::PERIOD_PART . '\\s*)+$/i', $period) !== 1) {
			return null;
		}
		preg_match_all('/' . self::PERIOD_PART . '/i', $period, $parts, PREG_SET_ORDER);
		$cleanupDate = new DateTime();
		// Each part is subtracted: "-1 year 6 months" would add the months.
		foreach ($parts as [, $amount, $unit]) {
			$cleanupDate->modify('-' . (int)$amount . ' ' . strtolower($unit));
		}
		// Certificates expiring before the cutoff are deleted: never let it
		// reach the future, where it would include valid ones.
		return $cleanupDate <= new DateTime() ? $cleanupDate : null;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$io = new SymfonyStyle($input, $output);
		$isDryRun = $input->getOption('dry-run');
		$period = $input->getOption('period');

		if ($isDryRun) {
			$io->note('Running in DRY-RUN mode - no changes will be made');
		}

		$io->title('LibreSign CRL Cleanup');

		$cleanupDate = $this->getCleanupDate(is_string($period) ? $period : '');
		if (!$cleanupDate instanceof \DateTime) {
			$io->error("Invalid period format: {$period}. Use formats like '1 year', '6 months', '30 days'");
			return Command::FAILURE;
		}

		$io->section('Cleanup Configuration');
		$io->text("Period: {$period}");
		$io->text('Cleanup date: ' . $cleanupDate->format('Y-m-d H:i:s'));

		try {
			$stats = $this->crlService->getStatistics();

			$totalCertificates = array_sum($stats);
			$validCertificates = $stats['issued'] ?? 0;
			$revokedCertificates = $stats['revoked'] ?? 0;
			$expiredCertificates = $stats['expired'] ?? 0;

			$io->section('Current Statistics');
			$io->table(
				['Metric', 'Count'],
				[
					['Total Certificates', $totalCertificates],
					['Valid Certificates', $validCertificates],
					['Revoked Certificates', $revokedCertificates],
					['Expired Certificates', $expiredCertificates],
				]
			);

			if ($isDryRun) {
				$io->section('Dry Run Results');
				$io->text('Would clean up expired certificates older than ' . $cleanupDate->format('Y-m-d H:i:s'));
				$io->warning('Use --dry-run=false or remove --dry-run to perform actual cleanup');
				return Command::SUCCESS;
			}

			$io->section('Performing Cleanup');
			$deletedCount = $this->crlService->cleanupExpiredCertificates($cleanupDate);

			if ($deletedCount > 0) {
				$io->success("Successfully cleaned up {$deletedCount} expired certificate(s)");
			} else {
				$io->info('No expired certificates found for cleanup');
			}

			$newStats = $this->crlService->getStatistics();

			$newTotalCertificates = array_sum($newStats);
			$newValidCertificates = $newStats['issued'] ?? 0;
			$newRevokedCertificates = $newStats['revoked'] ?? 0;
			$newExpiredCertificates = $newStats['expired'] ?? 0;

			$io->section('Updated Statistics');
			$io->table(
				['Metric', 'Before', 'After', 'Change'],
				[
					['Total Certificates', $totalCertificates, $newTotalCertificates, $newTotalCertificates - $totalCertificates],
					['Valid Certificates', $validCertificates, $newValidCertificates, $newValidCertificates - $validCertificates],
					['Revoked Certificates', $revokedCertificates, $newRevokedCertificates, $newRevokedCertificates - $revokedCertificates],
					['Expired Certificates', $expiredCertificates, $newExpiredCertificates, $newExpiredCertificates - $expiredCertificates],
				]
			);

		} catch (\Exception $e) {
			$io->error('Error during cleanup: ' . $e->getMessage());
			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}
}
