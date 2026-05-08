<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use DateTime;
use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupAssignment;
use OCA\NCGroupPasswords\Db\GroupAssignmentMapper;
use OCA\NCGroupPasswords\Db\GroupFolder;
use OCA\NCGroupPasswords\Db\GroupFolderMapMapper;
use OCA\NCGroupPasswords\Db\GroupFolderMapper;
use OCA\NCGroupPasswords\Db\GroupVault;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

/**
 * Orchestrator. Bündelt FolderSync + ShareFanout + ServiceAccount in
 * fachliche Operationen, die von Listenern, Controllern und Jobs gerufen
 * werden.
 */
class GroupSyncService {

	public function __construct(
		private ServiceAccountService $serviceAccount,
		private FolderSyncService $folderSync,
		private ShareFanoutService $shareFanout,
		private PasswordsBridge $bridge,
		private GroupAssignmentMapper $assignmentMapper,
		private GroupFolderMapper $folderMapper,
		private GroupFolderMapMapper $folderMapMapper,
		private GroupVaultMapper $vaultMapper,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Aktiviert eine Gruppe als Vault: legt Service-Account an, registriert
	 * Vault-Eintrag, fan-out für alle aktuellen Mitglieder.
	 */
	public function setupGroupVault(string $groupId, string $createdByUserId): GroupVault {
		$group = $this->groupManager->get($groupId);
		$displayName = $group?->getDisplayName() ?? $groupId;

		$vault = $this->serviceAccount->getOrCreateVault($groupId, $displayName, $createdByUserId);

		// Initial-Fanout für alle aktuellen Member.
		if ($group !== null) {
			foreach ($group->getUsers() as $member) {
				$this->onUserJoinedGroup($member->getUID(), $groupId);
			}
		}

		return $vault;
	}

	/**
	 * Demontiert einen Vault: löscht alle Shares, alle gespiegelten Folders
	 * (pro Member), die Vault-Tabelle, und schließlich den Service-Account-User.
	 *
	 * NICHT idempotent gegen Aufruf während aktiver Sync-Jobs — vor Aufruf
	 * sicherstellen, dass keine FanoutJobs queued sind.
	 */
	public function teardownGroupVault(string $groupId): void {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return;
		}

		$assignments = $this->assignmentMapper->findByGroup($groupId);
		foreach ($assignments as $assignment) {
			try {
				$this->shareFanout->removeFromGroup($assignment->getPasswordId());
			} catch (\Throwable $e) {
				$this->logger->warning('Failed to remove shares for password during teardown', [
					'app' => Application::APP_ID,
					'groupId' => $groupId,
					'passwordId' => $assignment->getPasswordId(),
					'exception' => $e,
				]);
			}
		}
		$this->assignmentMapper->deleteByGroup($groupId);

		$group = $this->groupManager->get($groupId);
		if ($group !== null) {
			foreach ($group->getUsers() as $member) {
				$this->folderSync->cleanupForUser($member->getUID(), $groupId);
			}
		}

		// Canonical-Folder + verbliebene Mirror-Map aufräumen, damit ein
		// späteres Re-Setup nicht stale Folder mit fremder service_folder_id sieht.
		foreach ($this->folderMapper->findByGroup($groupId) as $folder) {
			$this->folderMapMapper->deleteByGroupFolder($folder->getId());
		}
		$this->folderMapper->deleteByGroup($groupId);

		$this->serviceAccount->destroyVault($groupId);
		unset($vault);
	}

	/**
	 * Hook: User trat einer Gruppe bei → Folder spiegeln + alle Shares fan-out.
	 */
	public function onUserJoinedGroup(string $userId, string $groupId): void {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			// Gruppe ist kein Vault — nichts zu tun.
			return;
		}

		if (!$vault->getEnabled()) {
			return;
		}

		if ($userId === $vault->getServiceUserId()) {
			return;
		}

		$createdFolders = $this->folderSync->mirrorForUser($userId, $groupId);
		$createdShares = $this->shareFanout->fanoutToUser($userId, $groupId);

		$this->logger->info('User joined group vault', [
			'app' => Application::APP_ID,
			'userId' => $userId,
			'groupId' => $groupId,
			'foldersCreated' => $createdFolders,
			'sharesCreated' => $createdShares,
		]);
	}

	/**
	 * Hook: User verließ Gruppe → alle Shares revoken + Folder-Mirrors löschen.
	 */
	public function onUserLeftGroup(string $userId, string $groupId): void {
		try {
			$this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return;
		}

		$deletedShares = $this->shareFanout->removeFromUser($userId, $groupId);
		$deletedFolders = $this->folderSync->cleanupForUser($userId, $groupId);

		$this->logger->info('User left group vault', [
			'app' => Application::APP_ID,
			'userId' => $userId,
			'groupId' => $groupId,
			'sharesDeleted' => $deletedShares,
			'foldersDeleted' => $deletedFolders,
		]);
	}

	/**
	 * Weist ein bestehendes Vault-Passwort einer Gruppe zu (Source-of-Truth ist
	 * `nc_grppw_assignments`) und fan-out an alle Member.
	 *
	 * Voraussetzung: Das Passwort ist BEREITS im Service-Account gespeichert.
	 * Migration eines bestehenden User-Passworts: siehe OwnershipTransferService.
	 */
	public function assignPassword(
		string $passwordUuid,
		string $groupId,
		?int $groupFolderId,
		string $addedByUserId,
	): GroupAssignment {
		try {
			$existing = $this->assignmentMapper->findOne($passwordUuid, $groupId);
			return $existing;
		} catch (DoesNotExistException) {
			// Fall-through to insert
		}

		$assignment = new GroupAssignment();
		$assignment->setPasswordId($passwordUuid);
		$assignment->setGroupId($groupId);
		$assignment->setGroupFolderId($groupFolderId);
		$assignment->setAddedBy($addedByUserId);
		$assignment->setCreatedAt(new DateTime());
		$assignment = $this->assignmentMapper->insert($assignment);

		$this->shareFanout->fanoutToGroup($assignment);

		return $assignment;
	}

	public function unassignPassword(string $passwordUuid, string $groupId): void {
		try {
			$assignment = $this->assignmentMapper->findOne($passwordUuid, $groupId);
		} catch (DoesNotExistException) {
			return;
		}

		$this->shareFanout->removeFromGroup($passwordUuid);
		$this->assignmentMapper->delete($assignment);
	}

	// =========================================================================
	// Folder-CRUD
	// =========================================================================

	/**
	 * Legt einen neuen Folder im Vault einer Gruppe an. Spiegelt ihn anschließend
	 * in den persönlichen Tree jedes aktuellen Group-Members.
	 *
	 * @param string|null $groupFolderParentId UUID eines existierenden GroupFolder, oder null = Root
	 */
	public function createGroupFolder(
		string $groupId,
		string $label,
		?int $groupFolderParentId,
		string $addedByUserId,
	): GroupFolder {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			throw new \RuntimeException("Group '$groupId' has no vault");
		}

		$parentServiceFolderUuid = null;
		if ($groupFolderParentId !== null && $groupFolderParentId > 0) {
			$parent = $this->folderMapper->findById($groupFolderParentId);
			if ($parent->getGroupId() !== $groupId) {
				throw new \RuntimeException('Parent folder belongs to different group');
			}
			$parentServiceFolderUuid = $parent->getServiceFolderId();
		}

		$serviceFolderUuid = $this->bridge->createFolderAs(
			$vault->getServiceUserId(),
			$label,
			$parentServiceFolderUuid,
		);

		$folder = $this->folderSync->registerCanonicalFolder(
			$groupId,
			$groupFolderParentId,
			$label,
			$serviceFolderUuid,
		);

		// Mirror an alle current Members. mirrorForUser ist idempotent —
		// wir verlieren bei großen Gruppen Latenz, aber Konsistenz ist gegeben.
		$group = $this->groupManager->get($groupId);
		if ($group !== null) {
			foreach ($group->getUsers() as $member) {
				$memberId = $member->getUID();
				if ($memberId === $vault->getServiceUserId()) {
					continue;
				}
				try {
					$this->folderSync->mirrorForUser($memberId, $groupId);
				} catch (\Throwable $e) {
					$this->logger->warning('Folder mirror after create failed', [
						'app' => Application::APP_ID,
						'userId' => $memberId,
						'groupId' => $groupId,
						'folderId' => $folder->getId(),
						'exception' => $e,
					]);
				}
			}
		}

		return $folder;
	}

	/**
	 * Benennt einen Vault-Folder um. Folder-Revisions-Update fired das
	 * Passwords-App-Event, das unser FolderRevisionUpdatedListener für
	 * jeden Mirror nachzieht.
	 */
	public function renameGroupFolder(int $groupFolderId, string $newName): GroupFolder {
		$folder = $this->folderMapper->findById($groupFolderId);
		$vault = $this->vaultMapper->findByGroupId($folder->getGroupId());

		$this->bridge->updateFolderLabelOrParent($vault->getServiceUserId(), $folder->getServiceFolderId(), newLabel: $newName);

		$folder->setName($newName);
		$folder->setUpdatedAt(new DateTime());
		return $this->folderMapper->update($folder);
	}

	/**
	 * Löscht einen Vault-Folder inkl. aller Mirror-Folder pro User.
	 * Children werden ebenfalls rekursiv gelöscht.
	 */
	public function deleteGroupFolder(int $groupFolderId): void {
		$folder = $this->folderMapper->findById($groupFolderId);
		$vault = $this->vaultMapper->findByGroupId($folder->getGroupId());

		// Rekursiv: erst Kinder löschen
		foreach ($this->folderMapper->findChildren($groupFolderId) as $child) {
			$this->deleteGroupFolder($child->getId());
		}

		// Mirror-Folder pro User löschen
		foreach ($this->folderMapMapper->findByGroupFolder($groupFolderId) as $map) {
			try {
				$this->bridge->deleteFolder($map->getUserId(), $map->getUserFolderId());
			} catch (\Throwable $e) {
				$this->logger->warning('Mirror folder delete failed', [
					'app' => Application::APP_ID,
					'userFolderId' => $map->getUserFolderId(),
					'exception' => $e,
				]);
			}
		}
		$this->folderMapMapper->deleteByGroupFolder($groupFolderId);

		// Service-Folder löschen
		try {
			$this->bridge->deleteFolder($vault->getServiceUserId(), $folder->getServiceFolderId());
		} catch (\Throwable $e) {
			$this->logger->warning('Service folder delete failed', [
				'app' => Application::APP_ID,
				'serviceFolderId' => $folder->getServiceFolderId(),
				'exception' => $e,
			]);
		}

		// Assignments aufräumen, die auf diesen Folder zeigten (Passwörter
		// fallen damit zurück auf "kein Folder").
		foreach ($this->assignmentMapper->findByGroupFolder($groupFolderId) as $assignment) {
			$assignment->setGroupFolderId(null);
			$this->assignmentMapper->update($assignment);
		}

		$this->folderMapper->delete($folder);
	}
}
