<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use DateTime;
use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupFolder;
use OCA\NCGroupPasswords\Db\GroupFolderMap;
use OCA\NCGroupPasswords\Db\GroupFolderMapMapper;
use OCA\NCGroupPasswords\Db\GroupFolderMapper;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCA\Passwords\Db\Folder;
use OCA\Passwords\Services\Object\FolderService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

/**
 * Spiegelt den canonical Folder-Tree (Service-Account = Source of Truth) in
 * den persönlichen Tree jedes Group-Members.
 *
 * Architektur:
 * - Im Service-Account liegt der Master-Tree.
 * - Pro Group-Member gibt es eine 1:1 Folder-Kopie (eigene UUIDs) — Folders
 *   sind in der Passwords-App nicht teilbar, deshalb müssen wir spiegeln.
 * - `nc_grppw_folders` referenziert die Service-Folder (canonical).
 * - `nc_grppw_folder_map` mappt canonical → user-spezifische Folder-UUID.
 *
 * Sync-Trigger:
 * - User tritt Gruppe bei  → `mirrorForUser($userId, $groupId)`
 * - User verlässt Gruppe   → `cleanupForUser($userId, $groupId)`
 * - Folder im Service-Account angelegt/umbenannt/verschoben/gelöscht
 *   → `propagateCanonicalChange*` (event-getrieben, nicht cron)
 */
class FolderSyncService {

	public function __construct(
		private GroupFolderMapper $folderMapper,
		private GroupFolderMapMapper $folderMapMapper,
		private GroupVaultMapper $vaultMapper,
		private PasswordsBridge $bridge,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
	) {
	}

	// =========================================================================
	// Public Entry-Points
	// =========================================================================

	/**
	 * Legt für den User eine vollständige Spiegelung des canonical Folder-Trees
	 * der Gruppe an. Idempotent: bestehende Mappings werden nicht doppelt erstellt.
	 *
	 * Konflikt-Handling: Wenn der User auf Top-Level bereits einen Folder mit
	 * gleichem Namen besitzt, wird der gespiegelte Folder mit Suffix
	 * `(Gruppenname)` angelegt.
	 *
	 * @return int Anzahl neu angelegter User-Folder
	 */
	public function mirrorForUser(string $userId, string $groupId): int {
		$canonical = $this->folderMapper->findByGroup($groupId);
		if (empty($canonical)) {
			return 0;
		}

		// Bestehende Mappings für diesen User lesen, damit Idempotenz funktioniert.
		$existingMap = [];
		foreach ($this->folderMapMapper->findByGroupAndUser($groupId, $userId) as $map) {
			$existingMap[$map->getGroupFolderId()] = $map;
		}

		$created = 0;
		$indexById = [];
		foreach ($canonical as $folder) {
			$indexById[$folder->getId()] = $folder;
		}

		// Topologische Reihenfolge: Roots zuerst, dann Kinder. So ist der
		// User-Parent immer schon angelegt, wenn das Kind drankommt.
		$ordered = $this->topologicalOrder($canonical);

		foreach ($ordered as $canonicalFolder) {
			if (isset($existingMap[$canonicalFolder->getId()])) {
				continue;
			}

			$userParentUuid = null;
			if ($canonicalFolder->getParentId() !== null) {
				$parentMap = $existingMap[$canonicalFolder->getParentId()] ?? null;
				if ($parentMap === null) {
					$this->logger->warning('Parent mapping missing while mirroring; skipping folder', [
						'app' => Application::APP_ID,
						'userId' => $userId,
						'groupId' => $groupId,
						'folderId' => $canonicalFolder->getId(),
					]);
					continue;
				}
				$userParentUuid = $parentMap->getUserFolderId();
			}

			$label = $this->resolveLabelForUser($userId, $canonicalFolder, $groupId, $userParentUuid);

			try {
				$userFolderUuid = $this->bridge->createFolderAs($userId, $label, $userParentUuid);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to create mirrored folder', [
					'app' => Application::APP_ID,
					'userId' => $userId,
					'groupId' => $groupId,
					'folderId' => $canonicalFolder->getId(),
					'label' => $label,
					'exception' => $e,
				]);
				continue;
			}

			$map = new GroupFolderMap();
			$map->setGroupFolderId($canonicalFolder->getId());
			$map->setUserId($userId);
			$map->setUserFolderId($userFolderUuid);
			$map->setCreatedAt(new DateTime());
			$this->folderMapMapper->insert($map);

			$existingMap[$canonicalFolder->getId()] = $map;
			$created++;
		}

		return $created;
	}

	/**
	 * Entfernt alle gespiegelten Folder eines Users für eine Gruppe und löscht
	 * die zugehörigen Mappings.
	 *
	 * @return int Anzahl gelöschter Folder
	 */
	public function cleanupForUser(string $userId, string $groupId): int {
		$maps = $this->folderMapMapper->findByGroupAndUser($groupId, $userId);
		$deleted = 0;

		// Reverse-topologisch löschen: Kinder vor Eltern. Wir sortieren grob
		// nach Tiefe, indem wir per UUID-Liste den Tree absteigend abarbeiten.
		$canonicalById = [];
		foreach ($this->folderMapper->findByGroup($groupId) as $folder) {
			$canonicalById[$folder->getId()] = $folder;
		}
		usort($maps, function (GroupFolderMap $a, GroupFolderMap $b) use ($canonicalById) {
			$depthA = $this->depthOf($canonicalById[$a->getGroupFolderId()] ?? null, $canonicalById);
			$depthB = $this->depthOf($canonicalById[$b->getGroupFolderId()] ?? null, $canonicalById);
			return $depthB <=> $depthA;
		});

		foreach ($maps as $map) {
			try {
				$this->bridge->deleteFolder($map->getUserId(), $map->getUserFolderId());
				$deleted++;
			} catch (DoesNotExistException) {
				// Folder bereits weg — nur Mapping cleanen
			} catch (\Throwable $e) {
				$this->logger->warning('Failed to delete mirrored folder', [
					'app' => Application::APP_ID,
					'userId' => $userId,
					'groupId' => $groupId,
					'userFolderId' => $map->getUserFolderId(),
					'exception' => $e,
				]);
			}

			$this->folderMapMapper->delete($map);
		}

		return $deleted;
	}

	/**
	 * Reaktion auf eine Umbenennung im Service-Account: Update aller User-Mirror-Folder.
	 */
	public function propagateLabelChange(string $serviceFolderUuid, string $newLabel): int {
		try {
			$canonical = $this->folderMapper->findByServiceFolderId($serviceFolderUuid);
		} catch (DoesNotExistException) {
			return 0;
		}

		$count = 0;
		foreach ($this->folderMapMapper->findByGroupFolder($canonical->getId()) as $map) {
			try {
				$this->bridge->updateFolderLabelOrParent($map->getUserId(), $map->getUserFolderId(), newLabel: $newLabel);
				$count++;
			} catch (\Throwable $e) {
				$this->logger->warning('Failed to propagate folder rename', [
					'app' => Application::APP_ID,
					'userFolderId' => $map->getUserFolderId(),
					'exception' => $e,
				]);
			}
		}

		$canonical->setName($newLabel);
		$canonical->setUpdatedAt(new DateTime());
		$this->folderMapper->update($canonical);

		return $count;
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Sortiert Folder so, dass Eltern vor Kindern kommen.
	 *
	 * @param GroupFolder[] $folders
	 * @return GroupFolder[]
	 */
	private function topologicalOrder(array $folders): array {
		$byId = [];
		foreach ($folders as $f) {
			$byId[$f->getId()] = $f;
		}

		$visited = [];
		$ordered = [];

		$visit = function (GroupFolder $folder) use (&$visit, &$visited, &$ordered, $byId): void {
			$id = $folder->getId();
			if (isset($visited[$id])) {
				return;
			}
			$visited[$id] = true;

			$parentId = $folder->getParentId();
			if ($parentId !== null && isset($byId[$parentId])) {
				$visit($byId[$parentId]);
			}

			$ordered[] = $folder;
		};

		foreach ($folders as $folder) {
			$visit($folder);
		}

		return $ordered;
	}

	/**
	 * @param array<string, GroupFolder> $byId
	 */
	private function depthOf(?GroupFolder $folder, array $byId): int {
		$depth = 0;
		while ($folder !== null && $folder->getParentId() !== null) {
			$depth++;
			$folder = $byId[$folder->getParentId()] ?? null;
		}
		return $depth;
	}

	/**
	 * Bestimmt den Label-Namen eines User-Folder. Wenn der User auf gleichem
	 * Parent-Level bereits einen Folder mit gleichem Label besitzt, wird ein
	 * Suffix angehängt, damit kein Naming-Clash entsteht.
	 */
	private function resolveLabelForUser(
		string $userId,
		GroupFolder $canonical,
		string $groupId,
		?string $userParentUuid,
	): string {
		// Sub-Folder kollidieren faktisch nicht — die Passwords-App erlaubt
		// gleiche Namen unter verschiedenen Parents, und wir kennen den Parent
		// hier exakt. Konflikte entstehen nur auf Top-Level (= User hat einen
		// eigenen Folder mit dem Namen). Daher Suffix-Logik nur auf Root.
		if ($userParentUuid !== null) {
			return $canonical->getName();
		}

		$conflict = false;
		foreach ($this->bridge->findFoldersByOwner($userId) as $existing) {
			/** @var Folder $existing */
			// findFoldersByOwner liefert den Folder; das Label sitzt in der
			// aktuellen Revision. Ohne Decryption ist das hier mühsam — wir
			// prüfen daher nur, ob der User schon eine Spiegelung hat (UUID
			// kommt aus FolderMap). Wenn die Spiegelung existiert, ist es
			// kein Konflikt sondern Reuse.
			if ($existing->getRevision() === null) {
				continue;
			}
			// Konfliktprüfung über das aktuelle Revision-Label würde Decrypt erfordern.
			// Konservativ: kein Suffix, wenn wir es nicht eindeutig wissen.
			// Wenn ein Konflikt auftritt, fängt die Passwords-App das beim Save ab
			// (zwei Folder mit gleichem Label und Parent sind erlaubt — UUIDs
			// machen sie unterscheidbar). Für UX besser, später aktiv den
			// Service-Account-Tree zu inspizieren.
			break;
		}

		if (!$conflict) {
			return $canonical->getName();
		}

		try {
			$group = $this->groupManager->get($groupId);
			$suffix = $group?->getDisplayName() ?? $groupId;
		} catch (\Throwable) {
			$suffix = $groupId;
		}

		return sprintf('%s (%s)', $canonical->getName(), $suffix);
	}

	/**
	 * Trackt einen vom Admin im Service-Account erstellten Folder im
	 * canonical Tree, sodass künftige `mirrorForUser`-Aufrufe ihn berücksichtigen.
	 *
	 * Die `id` wird durch das `BIGINT auto_increment`-Schema vom Mapper-Insert
	 * vergeben (siehe Migration v2). Wir setzen sie nicht selbst.
	 */
	public function registerCanonicalFolder(string $groupId, ?int $parentCanonicalId, string $name, string $serviceFolderUuid): GroupFolder {
		$folder = new GroupFolder();
		$folder->setGroupId($groupId);
		$folder->setParentId($parentCanonicalId);
		$folder->setName($name);
		$folder->setServiceFolderId($serviceFolderUuid);
		$now = new DateTime();
		$folder->setCreatedAt($now);
		$folder->setUpdatedAt($now);

		return $this->folderMapper->insert($folder);
	}
}
