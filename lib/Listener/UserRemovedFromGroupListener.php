<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Listener;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Service\GroupSyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserRemovedEvent;
use Psr\Log\LoggerInterface;

/**
 * @implements IEventListener<UserRemovedEvent>
 */
class UserRemovedFromGroupListener implements IEventListener {

	public function __construct(
		private GroupSyncService $groupSync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserRemovedEvent) {
			return;
		}

		$userId = $event->getUser()->getUID();
		$groupId = $event->getGroup()->getGID();

		try {
			$this->groupSync->onUserLeftGroup($userId, $groupId);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to sync user leave', [
				'app' => Application::APP_ID,
				'userId' => $userId,
				'groupId' => $groupId,
				'exception' => $e,
			]);
		}
	}
}
