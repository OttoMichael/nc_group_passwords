<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupAssignment;
use OCA\NCGroupPasswords\Db\GroupFolderMapper;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Migriert ein bestehendes User-Passwort in den Group-Vault.
 *
 * Phase 7 (server-side, SSE→SSE): Wenn die Source-Revision SSE-encrypted ist,
 * kann der Server selbst lesen, im Service-Account neu anlegen und das
 * Original soft-deleten. Owner muss nicht aktiv mitwirken.
 *
 * CSE→SSE (Phase 7b, ausstehend): Quellen mit clientseitiger Verschlüsselung
 * können server-side nicht migriert werden — der Server hat keinen Zugriff
 * auf den Klartext. Hier müsste der Owner-Browser das Passwort entschlüsseln
 * und an `transferWithPlaintext()` schicken.
 */
class OwnershipTransferService {

	public function __construct(
		private PasswordsBridge $bridge,
		private GroupVaultMapper $vaultMapper,
		private GroupFolderMapper $folderMapper,
		private GroupSyncService $groupSync,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Listet die migrierbaren Passwörter eines Users.
	 *
	 * @return array<int, array{uuid:string, label:string, folder:string}>
	 */
	public function listMigratable(string $ownerUserId): array {
		return $this->bridge->listMigratablePasswords($ownerUserId);
	}

	/**
	 * Migriert ein Passwort vom User-Owner in den Vault einer Gruppe.
	 *
	 * Ablauf (alles in einem Request, ohne Transaktion — bei Teilfehler muss
	 * Admin manuell aufräumen, weil die Passwords-App-Operationen ihre eigenen
	 * Cascade-Effekte haben):
	 *  1. Quelle SSE-encrypted lesen (im Owner-Kontext)
	 *  2. Im Vault als neues Passwort anlegen, optional in einem Vault-Folder
	 *  3. Vault-Assignment registrieren + Fan-out an alle Group-Members
	 *  4. Quell-Passwort soft-deleten
	 *
	 * @return GroupAssignment Eintrag mit der UUID des neu angelegten Vault-Passworts
	 * @throws RuntimeException bei CSE, fehlendem Vault, fehlendem Folder
	 * @throws DoesNotExistException wenn Source nicht existiert
	 */
	public function transferToVault(
		string $sourceOwnerUserId,
		string $sourcePasswordUuid,
		string $groupId,
		?int $targetGroupFolderId,
		string $byUserId,
	): GroupAssignment {
		try {
			$vault = $this->vaultMapper->findByGroupId($groupId);
		} catch (DoesNotExistException) {
			throw new RuntimeException("Group '$groupId' has no vault");
		}

		$serviceFolderUuid = null;
		if ($targetGroupFolderId !== null && $targetGroupFolderId > 0) {
			$folder = $this->folderMapper->findById($targetGroupFolderId);
			if ($folder->getGroupId() !== $groupId) {
				throw new RuntimeException('Target folder belongs to different group');
			}
			$serviceFolderUuid = $folder->getServiceFolderId();
		}

		$source = $this->bridge->readPasswordAs($sourceOwnerUserId, $sourcePasswordUuid);

		if ($source['isCse']) {
			throw new RuntimeException(
				'Source password is CSE-encrypted; client-side migration wizard required (Phase 7b).'
			);
		}

		$this->logger->info('OwnershipTransfer: starting', [
			'app' => Application::APP_ID,
			'sourceOwner' => $sourceOwnerUserId,
			'sourceUuid' => $sourcePasswordUuid,
			'groupId' => $groupId,
			'label' => $source['label'],
		]);

		// 1. Im Vault neu anlegen
		$newPasswordUuid = $this->bridge->createPasswordAs(
			$vault->getServiceUserId(),
			$source['plaintext'],
			$source['label'],
			$source['username'],
			$source['url'],
			$source['notes'],
			$serviceFolderUuid,
			$source['customFields'],
		);

		// 2. Assignment + Fan-out
		$assignment = $this->groupSync->assignPassword(
			$newPasswordUuid,
			$groupId,
			$targetGroupFolderId,
			$byUserId,
		);

		// 3. Source soft-deleten — bewusst nach Assignment, damit bei Fehler
		// in 1./2. die Quelle erhalten bleibt.
		try {
			$this->bridge->deletePassword($sourceOwnerUserId, $sourcePasswordUuid);
		} catch (\Throwable $e) {
			$this->logger->warning('OwnershipTransfer: source delete failed (vault entry already created)', [
				'app' => Application::APP_ID,
				'sourceUuid' => $sourcePasswordUuid,
				'newVaultUuid' => $newPasswordUuid,
				'exception' => $e->getMessage(),
			]);
			// Wir werfen NICHT — die Migration selbst ist erfolgreich,
			// das Original bleibt halt als Duplikat beim Owner.
		}

		$this->logger->info('OwnershipTransfer: completed', [
			'app' => Application::APP_ID,
			'sourceUuid' => $sourcePasswordUuid,
			'newVaultUuid' => $newPasswordUuid,
		]);

		return $assignment;
	}
}
