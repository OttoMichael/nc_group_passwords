<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\AppInfo;

use OCA\NCGroupPasswords\Listener\FolderRevisionUpdatedListener;
use OCA\NCGroupPasswords\Listener\UserAddedToGroupListener;
use OCA\NCGroupPasswords\Listener\UserRemovedFromGroupListener;
use OCA\Passwords\Events\FolderRevision\AfterFolderRevisionCreatedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'nc_group_passwords';

	public const SERVICE_ACCOUNT_PREFIX = 'group_vault_';

	public const APPCONFIG_VAULT_PW_PREFIX = 'vault_pw_';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(UserAddedEvent::class, UserAddedToGroupListener::class);
		$context->registerEventListener(UserRemovedEvent::class, UserRemovedFromGroupListener::class);

		// Folder-Renames im Service-Account → Mirror-Updates für alle User.
		// Der Listener prüft selbst, ob der Folder zu einem Vault gehört;
		// für andere Folder ist das ein No-Op.
		$context->registerEventListener(AfterFolderRevisionCreatedEvent::class, FolderRevisionUpdatedListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
