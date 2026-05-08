<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupAssignment;
use OCA\NCGroupPasswords\Db\GroupAssignmentMapper;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

/**
 * Erzeugt und entfernt Passwords-Shares zwischen Service-Account (Vault) und
 * Group-Members.
 *
 * Vault-Account ist Owner aller Group-Passwörter. Für jedes Member legen wir
 * einen `editable` User-zu-User-Share mit `userId = vault-account` an, damit
 * der Share auch dann fortbesteht, wenn der ursprünglich auslösende Admin
 * später gelöscht wird.
 *
 * Idempotenz: Bevor ein Share angelegt wird, prüft die Methode via Bridge,
 * ob bereits ein Share `(passwordUuid, receiverUserId)` existiert.
 */
class ShareFanoutService {

	public function __construct(
		private GroupAssignmentMapper $assignmentMapper,
		private GroupVaultMapper $vaultMapper,
		private PasswordsBridge $bridge,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
	) {
	}

	// =========================================================================
	// Per-User
	// =========================================================================

	/**
	 * Stellt sicher, dass `$userId` Shares für ALLE Passwörter dieser Gruppe besitzt.
	 *
	 * @return int Anzahl neu angelegter Shares
	 */
	public function fanoutToUser(string $userId, string $groupId): int {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			$this->logger->warning('No vault for group; skipping fanout', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
			]);
			return 0;
		}

		if (!$vault->getEnabled()) {
			return 0;
		}

		$assignments = $this->assignmentMapper->findByGroup($groupId);
		$created = 0;

		foreach ($assignments as $assignment) {
			if ($this->bridge->findShareByPasswordAndReceiver($assignment->getPasswordId(), $userId) !== null) {
				continue;
			}

			try {
				$this->bridge->createShareAs(
					$vault->getServiceUserId(),
					$assignment->getPasswordId(),
					$userId,
					editable: true,
				);
				$created++;
			} catch (\Throwable $e) {
				$this->logger->error('Fanout share-create failed', [
					'app' => Application::APP_ID,
					'userId' => $userId,
					'groupId' => $groupId,
					'passwordId' => $assignment->getPasswordId(),
					'exception' => $e,
				]);
			}
		}

		return $created;
	}

	/**
	 * Entfernt alle Group-Shares von `$userId` für diese Gruppe.
	 *
	 * @return int Anzahl gelöschter Shares
	 */
	public function removeFromUser(string $userId, string $groupId): int {
		$assignments = $this->assignmentMapper->findByGroup($groupId);
		$deleted = 0;

		foreach ($assignments as $assignment) {
			$share = $this->bridge->findShareByPasswordAndReceiver($assignment->getPasswordId(), $userId);
			if ($share === null) {
				continue;
			}

			try {
				$this->bridge->deleteShare($share->getUserId(), $share->getUuid());
				$deleted++;
			} catch (\Throwable $e) {
				$this->logger->warning('Fanout share-delete failed', [
					'app' => Application::APP_ID,
					'userId' => $userId,
					'groupId' => $groupId,
					'shareId' => $share->getUuid(),
					'exception' => $e,
				]);
			}
		}

		return $deleted;
	}

	// =========================================================================
	// Per-Password
	// =========================================================================

	/**
	 * Verteilt ein neu der Gruppe zugewiesenes Passwort an alle Member.
	 *
	 * @return int Anzahl neuer Shares
	 */
	public function fanoutToGroup(GroupAssignment $assignment): int {
		try {
			$vault = $this->vaultMapper->findByGroupId($assignment->getGroupId());
		} catch (DoesNotExistException) {
			$this->logger->warning('No vault for group; skipping fanout', [
				'app' => Application::APP_ID,
				'groupId' => $assignment->getGroupId(),
			]);
			return 0;
		}

		if (!$vault->getEnabled()) {
			return 0;
		}

		$group = $this->groupManager->get($assignment->getGroupId());
		if ($group === null) {
			$this->logger->warning('Group not found in NC; cannot fan out', [
				'app' => Application::APP_ID,
				'groupId' => $assignment->getGroupId(),
			]);
			return 0;
		}

		$created = 0;
		foreach ($group->getUsers() as $member) {
			$memberUid = $member->getUID();
			if ($memberUid === $vault->getServiceUserId()) {
				continue;
			}

			if ($this->bridge->findShareByPasswordAndReceiver($assignment->getPasswordId(), $memberUid) !== null) {
				continue;
			}

			try {
				$this->bridge->createShareAs(
					$vault->getServiceUserId(),
					$assignment->getPasswordId(),
					$memberUid,
					editable: true,
				);
				$created++;
			} catch (\Throwable $e) {
				$this->logger->error('Fanout share-create failed', [
					'app' => Application::APP_ID,
					'userId' => $memberUid,
					'groupId' => $assignment->getGroupId(),
					'passwordId' => $assignment->getPasswordId(),
					'exception' => $e,
				]);
			}
		}

		return $created;
	}

	/**
	 * Entfernt alle Shares eines Passworts (bei Unassign aus der Gruppe).
	 *
	 * @return int Anzahl gelöschter Shares
	 */
	public function removeFromGroup(string $passwordUuid): int {
		// Owner-Filter im ShareMapper schließt admin's Sicht auf Vault-Shares aus.
		// Wir ermitteln den Vault-Owner via Assignment + VaultMapper und führen
		// die Suche im runAsUser-Kontext.
		$assignments = $this->assignmentMapper->findByPassword($passwordUuid);
		if (empty($assignments)) {
			return 0;
		}
		$assignment = $assignments[0];
		try {
			$vault = $this->vaultMapper->findByGroupId($assignment->getGroupId());
		} catch (DoesNotExistException) {
			return 0;
		}

		$shares = $this->bridge->findSharesAsUser($vault->getServiceUserId(), $passwordUuid);
		$deleted = 0;

		foreach ($shares as $share) {
			try {
				$this->bridge->deleteShare($share->getUserId(), $share->getUuid());
				$deleted++;
			} catch (\Throwable $e) {
				$this->logger->warning('Share-delete failed', [
					'app' => Application::APP_ID,
					'shareId' => $share->getUuid(),
					'exception' => $e,
				]);
			}
		}

		return $deleted;
	}
}
