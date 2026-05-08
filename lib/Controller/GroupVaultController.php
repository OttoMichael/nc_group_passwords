<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Controller;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupAssignmentMapper;
use OCA\NCGroupPasswords\Db\GroupFolderMapper;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCA\NCGroupPasswords\Service\GroupSyncService;
use OCA\NCGroupPasswords\Service\OwnershipTransferService;
use OCA\NCGroupPasswords\Service\ServiceAccountService;
use OCA\Passwords\Db\Folder;
use OCA\Passwords\Db\Password;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class GroupVaultController extends Controller {

	public function __construct(
		IRequest $request,
		private GroupSyncService $groupSync,
		private ServiceAccountService $serviceAccount,
		private OwnershipTransferService $ownershipTransfer,
		private GroupVaultMapper $vaultMapper,
		private GroupAssignmentMapper $assignmentMapper,
		private GroupFolderMapper $folderMapper,
		private PasswordsBridge $bridge,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function listGroups(): DataResponse {
		$vaultsByGroup = [];
		foreach ($this->vaultMapper->findAllVaults() as $vault) {
			$vaultsByGroup[$vault->getGroupId()] = $vault;
		}

		$result = [];
		foreach ($this->groupManager->search('') as $group) {
			$gid = $group->getGID();
			$vault = $vaultsByGroup[$gid] ?? null;

			$result[] = [
				'id' => $gid,
				'displayName' => $group->getDisplayName(),
				'memberCount' => count($group->getUsers()),
				'vault' => $vault ? [
					'serviceUserId' => $vault->getServiceUserId(),
					'enabled' => $vault->getEnabled(),
					'assignedPasswords' => count($this->assignmentMapper->findByGroup($gid)),
				] : null,
			];
		}

		return new DataResponse($result);
	}

	public function setupVault(string $groupId): DataResponse {
		$adminId = $this->getAdminId();
		if ($adminId === null) {
			return new DataResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->groupManager->get($groupId) === null) {
			return new DataResponse(['error' => 'group_not_found'], Http::STATUS_NOT_FOUND);
		}

		try {
			$vault = $this->groupSync->setupGroupVault($groupId, $adminId);
		} catch (\Throwable $e) {
			$this->logger->error('setupVault failed', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse($vault->jsonSerialize(), Http::STATUS_CREATED);
	}

	public function teardownVault(string $groupId): DataResponse {
		try {
			$this->groupSync->teardownGroupVault($groupId);
		} catch (\Throwable $e) {
			$this->logger->error('teardownVault failed', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse(['ok' => true]);
	}

	public function enableVault(string $groupId): DataResponse {
		try {
			$vault = $this->serviceAccount->enableVault($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($vault->jsonSerialize());
	}

	public function disableVault(string $groupId): DataResponse {
		try {
			$vault = $this->serviceAccount->disableVault($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($vault->jsonSerialize());
	}

	public function listPasswords(string $groupId): DataResponse {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}

		$assignments = [];
		foreach ($this->assignmentMapper->findByGroup($groupId) as $a) {
			$assignments[$a->getPasswordId()] = $a;
		}

		$result = [];
		foreach ($this->bridge->findPasswordsByOwner($vault->getServiceUserId()) as $password) {
			/** @var Password $password */
			$assignment = $assignments[$password->getUuid()] ?? null;
			if ($assignment === null) {
				continue;
			}

			$result[] = [
				'id' => $password->getUuid(),
				'createdBy' => $assignment->getAddedBy(),
				'createdAt' => $assignment->getCreatedAt()?->format(\DateTimeImmutable::ATOM),
				'folderId' => $assignment->getGroupFolderId(),
			];
		}

		return new DataResponse($result);
	}

	public function createPassword(
		string $groupId,
		string $label,
		string $password,
		string $username = '',
		string $url = '',
		string $notes = '',
		?string $folderId = null,
	): DataResponse {
		$adminId = $this->getAdminId();
		if ($adminId === null) {
			return new DataResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}

		$serviceFolderUuid = null;
		$folderIdInt = null;
		if ($folderId !== null && $folderId !== '') {
			$folderIdInt = (int)$folderId;
			try {
				$folder = $this->folderMapper->findById($folderIdInt);
			} catch (DoesNotExistException) {
				return new DataResponse(['error' => 'folder_not_found'], Http::STATUS_NOT_FOUND);
			}
			if ($folder->getGroupId() !== $groupId) {
				return new DataResponse(['error' => 'folder_group_mismatch'], Http::STATUS_BAD_REQUEST);
			}
			$serviceFolderUuid = $folder->getServiceFolderId();
		}

		try {
			$passwordUuid = $this->bridge->createPasswordAs(
				$vault->getServiceUserId(),
				$password,
				$label,
				$username,
				$url,
				$notes,
				$serviceFolderUuid,
			);

			$assignment = $this->groupSync->assignPassword($passwordUuid, $groupId, $folderIdInt, $adminId);
		} catch (\Throwable $e) {
			$this->logger->error('createPassword failed', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse([
			'id' => $passwordUuid,
			'assignment' => $assignment->jsonSerialize(),
		], Http::STATUS_CREATED);
	}

	// =========================================================================
	// Folders
	// =========================================================================

	public function listFolders(string $groupId): DataResponse {
		try {
			$this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}

		$folders = array_map(
			fn ($f) => $f->jsonSerialize(),
			$this->folderMapper->findByGroup($groupId),
		);

		return new DataResponse($folders);
	}

	public function createFolder(string $groupId, string $label, ?string $parentId = null): DataResponse {
		$adminId = $this->getAdminId();
		if ($adminId === null) {
			return new DataResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}

		$parentIdInt = ($parentId !== null && $parentId !== '') ? (int)$parentId : null;

		try {
			$folder = $this->groupSync->createGroupFolder($groupId, $label, $parentIdInt, $adminId);
		} catch (\Throwable $e) {
			$this->logger->error('createFolder failed', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse($folder->jsonSerialize(), Http::STATUS_CREATED);
	}

	public function renameFolder(string $groupId, string $folderId, string $label): DataResponse {
		$folderIdInt = (int)$folderId;
		try {
			$folder = $this->folderMapper->findById($folderIdInt);
			if ($folder->getGroupId() !== $groupId) {
				return new DataResponse(['error' => 'folder_group_mismatch'], Http::STATUS_BAD_REQUEST);
			}
			$folder = $this->groupSync->renameGroupFolder($folderIdInt, $label);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'folder_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('renameFolder failed', [
				'app' => Application::APP_ID,
				'folderId' => $folderId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse($folder->jsonSerialize());
	}

	public function deleteFolder(string $groupId, string $folderId): DataResponse {
		$folderIdInt = (int)$folderId;
		try {
			$folder = $this->folderMapper->findById($folderIdInt);
			if ($folder->getGroupId() !== $groupId) {
				return new DataResponse(['error' => 'folder_group_mismatch'], Http::STATUS_BAD_REQUEST);
			}
			$this->groupSync->deleteGroupFolder($folderIdInt);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'folder_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('deleteFolder failed', [
				'app' => Application::APP_ID,
				'folderId' => $folderId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse(['ok' => true]);
	}

	public function deletePassword(string $groupId, string $passwordUuid): DataResponse {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'vault_not_found'], Http::STATUS_NOT_FOUND);
		}

		try {
			$this->groupSync->unassignPassword($passwordUuid, $groupId);
			$this->bridge->deletePassword($vault->getServiceUserId(), $passwordUuid);
		} catch (DoesNotExistException) {
			return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('deletePassword failed', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
				'passwordUuid' => $passwordUuid,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse(['ok' => true]);
	}

	// =========================================================================
	// Ownership Transfer (Phase 7 — server-side SSE→Vault)
	// =========================================================================

	public function listTransferable(string $userId): DataResponse {
		if ($this->getAdminId() === null) {
			return new DataResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$rows = $this->ownershipTransfer->listMigratable($userId);
		} catch (\Throwable $e) {
			$this->logger->error('listTransferable failed', [
				'app' => Application::APP_ID,
				'userId' => $userId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataResponse($rows);
	}

	public function transferPassword(
		string $groupId,
		string $sourceOwnerUserId,
		string $sourcePasswordUuid,
		?string $folderId = null,
	): DataResponse {
		$adminId = $this->getAdminId();
		if ($adminId === null) {
			return new DataResponse(['error' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}

		$folderIdInt = ($folderId !== null && $folderId !== '') ? (int)$folderId : null;

		try {
			$assignment = $this->ownershipTransfer->transferToVault(
				$sourceOwnerUserId,
				$sourcePasswordUuid,
				$groupId,
				$folderIdInt,
				$adminId,
			);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return new DataResponse(['error' => 'source_password_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('transferPassword failed', [
				'app' => Application::APP_ID,
				'sourceOwner' => $sourceOwnerUserId,
				'sourceUuid' => $sourcePasswordUuid,
				'groupId' => $groupId,
				'exception' => $e,
			]);
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new DataResponse($assignment->jsonSerialize(), Http::STATUS_CREATED);
	}

	private function getAdminId(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}
		if (!$this->groupManager->isAdmin($user->getUID())) {
			return null;
		}
		return $user->getUID();
	}
}
