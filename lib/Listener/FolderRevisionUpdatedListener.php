<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Listener;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Service\FolderSyncService;
use OCA\Passwords\Events\FolderRevision\AfterFolderRevisionCreatedEvent;
use OCA\Passwords\Events\FolderRevision\GenericFolderRevisionEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Reagiert auf neue FolderRevisions im Service-Account, um Umbenennungen
 * (= neue Revision auf bestehendem Folder-Model) in alle User-Mirrors zu
 * propagieren. Ersetzt den Cron-Diff aus der ursprünglichen Spec.
 *
 * Filterung passiert tiefer: `FolderSyncService::propagateLabelChange()`
 * findet anhand der `service_folder_id` heraus, ob der Folder zu einem
 * Vault gehört. Falls nicht, no-op — keine Performance-Sorge.
 *
 * @implements IEventListener<AfterFolderRevisionCreatedEvent>
 */
class FolderRevisionUpdatedListener implements IEventListener {

	public function __construct(
		private FolderSyncService $folderSync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof GenericFolderRevisionEvent) {
			return;
		}

		$revision = $event->getFolderRevision();

		try {
			$this->folderSync->propagateLabelChange($revision->getModel(), $revision->getLabel());
		} catch (\Throwable $e) {
			$this->logger->warning('Folder propagation failed', [
				'app' => Application::APP_ID,
				'modelUuid' => $revision->getModel(),
				'exception' => $e,
			]);
		}
	}
}
