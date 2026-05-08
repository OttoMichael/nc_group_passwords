<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\BackgroundJob;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Service\GroupSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Asynchroner Fanout für Bulk-Operationen (z.B. Initial-Setup einer Gruppe
 * mit vielen Mitgliedern). Wird via `IJobList::add(FanoutJob::class, [...])`
 * gequeued.
 *
 * Argumente:
 *   - operation: 'join' | 'leave' | 'setup' | 'teardown'
 *   - groupId: NC-Group-ID
 *   - userId:  Bei 'join'/'leave' der User; sonst leer
 *   - byUserId: Bei 'setup' der auslösende Admin
 */
class FanoutJob extends QueuedJob {

	public function __construct(
		ITimeFactory $time,
		private GroupSyncService $groupSync,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		if (!is_array($argument)) {
			$this->logger->warning('FanoutJob received non-array argument', [
				'app' => Application::APP_ID,
				'argument' => $argument,
			]);
			return;
		}

		$operation = $argument['operation'] ?? null;
		$groupId = $argument['groupId'] ?? null;

		if ($operation === null || $groupId === null) {
			$this->logger->warning('FanoutJob missing operation or groupId', [
				'app' => Application::APP_ID,
				'argument' => $argument,
			]);
			return;
		}

		try {
			match ($operation) {
				'join' => $this->groupSync->onUserJoinedGroup((string)$argument['userId'], (string)$groupId),
				'leave' => $this->groupSync->onUserLeftGroup((string)$argument['userId'], (string)$groupId),
				'setup' => $this->groupSync->setupGroupVault((string)$groupId, (string)$argument['byUserId']),
				'teardown' => $this->groupSync->teardownGroupVault((string)$groupId),
				default => $this->logger->warning('Unknown FanoutJob operation', [
					'app' => Application::APP_ID,
					'operation' => $operation,
				]),
			};
		} catch (\Throwable $e) {
			$this->logger->error('FanoutJob failed', [
				'app' => Application::APP_ID,
				'operation' => $operation,
				'groupId' => $groupId,
				'exception' => $e,
			]);
		}
	}
}
