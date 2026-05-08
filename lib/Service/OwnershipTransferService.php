<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use OCA\NCGroupPasswords\Bridge\PasswordsBridge;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Migriert ein bestehendes User-Passwort zu einem Vault.
 *
 * Status: PHASE-7-STUB. Vollständige Implementierung erfordert einen
 * Browser-Wizard, weil CSE-encrypted Passwörter clientseitig entschlüsselt
 * werden müssen. Server kann den Klartext nicht selbst beschaffen.
 *
 * Roadmap:
 * 1) UI lädt das Source-Passwort beim Owner.
 * 2) Owner-Browser entschlüsselt CSE.
 * 3) Browser sendet Klartext an unseren Controller.
 * 4) Controller ruft hier `transfer($plaintext, $passwordUuid, $groupId)` auf.
 * 5) Server legt neues SSE-Passwort im Vault an + assigniert es der Gruppe.
 * 6) Original-Passwort wird soft-deleted ODER bleibt für Owner erhalten
 *    (Entscheidung pro Migration).
 */
class OwnershipTransferService {

	public function __construct(
		private PasswordsBridge $bridge,
		private GroupVaultMapper $vaultMapper,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Prüft, ob ein User-Passwort aktuell migrationsbereit ist.
	 *
	 * @throws DoesNotExistException
	 */
	public function isReadyForMigration(string $passwordUuid): bool {
		// Wenn das Passwort SSE-only ist (kein CSE), kann der Server selbst
		// migrieren. Diese Variante ist Teil eines späteren Tickets.
		return !$this->bridge->isPasswordCseEncrypted($passwordUuid);
	}

	/**
	 * @throws RuntimeException Bis Phase 7 unimplementiert.
	 */
	public function transfer(string $passwordUuid, string $groupId): void {
		throw new RuntimeException('OwnershipTransferService::transfer is not yet implemented (Phase 7).');
	}
}
