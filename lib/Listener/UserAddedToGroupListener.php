<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Listener;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Service\GroupSyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserAddedEvent;
use Psr\Log\LoggerInterface;

/**
 * Reagiert auf NC-natives `UserAddedEvent`. Synchroner Sync — wenn die Gruppe
 * groß und der HTTP-Request latenzkritisch ist, kann hier auf einen QueuedJob
 * umgestellt werden (siehe FanoutJob).
 *
 * @implements IEventListener<UserAddedEvent>
 */
class UserAddedToGroupListener implements IEventListener {

	public function __construct(
		private GroupSyncService $groupSync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserAddedEvent) {
			return;
		}

		$userId = $event->getUser()->getUID();
		$groupId = $event->getGroup()->getGID();

		try {
			$this->groupSync->onUserJoinedGroup($userId, $groupId);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to sync user join', [
				'app' => Application::APP_ID,
				'userId' => $userId,
				'groupId' => $groupId,
				'exception' => $e,
			]);
		}
	}
}
