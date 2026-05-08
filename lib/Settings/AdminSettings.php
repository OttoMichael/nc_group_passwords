<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Settings;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\Settings\ISettings;
use OCP\Util;

class AdminSettings implements ISettings {

	public function __construct(
		private IInitialState $initialState,
		private IGroupManager $groupManager,
		private GroupVaultMapper $vaultMapper,
	) {
	}

	public function getForm(): TemplateResponse {
		$vaults = [];
		foreach ($this->vaultMapper->findAllVaults() as $vault) {
			$vaults[$vault->getGroupId()] = [
				'serviceUserId' => $vault->getServiceUserId(),
				'enabled' => $vault->getEnabled(),
			];
		}

		$groups = [];
		foreach ($this->groupManager->search('') as $group) {
			$groups[] = [
				'id' => $group->getGID(),
				'displayName' => $group->getDisplayName(),
				'memberCount' => count($group->getUsers()),
			];
		}

		$this->initialState->provideInitialState('groups', $groups);
		$this->initialState->provideInitialState('vaults', $vaults);

		Util::addScript(Application::APP_ID, 'nc_group_passwords-admin-settings');

		return new TemplateResponse(Application::APP_ID, 'admin-settings');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 50;
	}
}
