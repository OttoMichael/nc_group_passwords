# CLAUDE.md – nc_group_passwords

Nextcloud App: **Gruppen-basiertes Passwort-Sharing** als transparente Erweiterung der offiziellen [Nextcloud Passwords App](https://github.com/marius-wieschollek/passwords).

> **Status:** MVP — Backend + Admin-UI vollständig, durch DevTools End-to-End verifiziert. Phase 7 (OwnershipTransfer) ist Stub.

---

## Projektziel

Passwörter in der Nextcloud Passwords App können nur User-zu-User geteilt werden. Diese App ermöglicht **Gruppen-Sharing** – Passwörter werden einer Nextcloud-Gruppe zugewiesen und automatisch für alle Mitglieder freigegeben. Für den Endnutzer ist alles **transparent in der normalen Passwords App** sichtbar, ohne eine zweite Passwort-App zu benötigen.

---

## Architektur-Überblick

```
[Nextcloud Passwords App]  ← bestehend, unverändert, kein Fork
         ↑ direkter DI-Zugriff (PasswordService/FolderService/ShareService)
[nc_group_passwords]       ← diese App
         ↑ NC-typed events (UserAdded/Removed, FolderRevisionUpdated)
[Nextcloud Groups API / OCP\IGroupManager]
```

### Kernprinzip: Service-Account als Owner

Für jede Nextcloud-Gruppe wird ein dedizierter **Service-Account** angelegt:

```
group_vault_<sha1(groupId)[:12]>_<random4>
  z.B.  group_vault_7ab548e1c228_5619
```

- **Hash der Group-ID + Random-Suffix.** Group-IDs können Sonderzeichen enthalten, die in NC-User-IDs verboten sind. Random-Suffix verhindert, dass nach `destroyVault()` der gleiche Username sofort wieder versucht wird (Passwords-App `BeforeUserCreatedListener` blockt 6h für "queued for deletion").
- Mapping Group ↔ ServiceUserId liegt verbindlich in `nc_grppw_vaults`, ist NICHT aus der Group-ID rekonstruierbar.

Der Service-Account ist **Owner** aller Gruppen-Passwörter. Alle Gruppenmitglieder erhalten ein `editable` User-zu-User-Share auf die Passwörter des Service-Accounts. Ändert ein User ein Passwort, ändert er den Master im Service-Account – alle anderen sehen die Änderung sofort (nativer Passwords-App-Mechanismus).

**Vorteile:**
- Kein Ownership-Problem wenn User die Gruppe verlässt
- Passwort-Änderungen propagieren automatisch (kein eigener Sync nötig)
- Vollständige Kompatibilität mit der Passwords App UI

---

## Cross-User-Operationen — `PasswordsBridge::runAsUser()`

Die Passwords-App-Services sind an `EnvironmentService::userId` gebunden (Konstruktor-Set, immutable). Operationen, die im Namen des Vault-Users laufen müssen (Folder anlegen, Share von Vault zu Member), nutzen ein Reflection-basiertes `runAsUser($ownerUserId, fn)`:

- Setzt `EnvironmentService::userId` + `appMode` für die Dauer der Closure
- Setzt `AbstractService::userId` jeder injizierten Service-Instanz
- Setzt `AbstractMapper::userId` der zugehörigen Mapper
- Flusht `AbstractMapper::entityCache` (sonst stale Cross-User-Reads)
- Wickelt `try/finally`, um Original-State zu restaurieren

→ Caller geben den `ownerUserId` explizit an (`createFolderAs`, `createPasswordAs`, `createShareAs`, `deleteFolder($owner, ...)`, `deleteShare($owner, ...)`).

---

## Ordnerstruktur-Synchronisation

Folders in der Passwords App sind **nicht sharebar** – sie werden pro User gespiegelt.

```
Service Account (Canonical Tree)     User A             User B
📁 Server                       →   📁 Server          📁 Server
  📁 Produktion                 →     📁 Produktion       📁 Produktion
  📁 Staging                    →     📁 Staging          📁 Staging
```

### Tabellen

- **`nc_grppw_folders`** — canonical tree. PK = BIGINT auto_increment.
- **`nc_grppw_folder_map`** — Mapping canonical → user-eigener Folder. Composite PK (group_folder_id, user_id).

### Sync-Trigger (event-getrieben, kein Cron)

| Event | Listener | Reaktion |
|---|---|---|
| `OCP\Group\Events\UserAddedEvent` | `UserAddedToGroupListener` | `mirrorForUser` + `fanoutToUser` |
| `OCP\Group\Events\UserRemovedEvent` | `UserRemovedFromGroupListener` | `removeFromUser` + `cleanupForUser` |
| `OCA\Passwords\Events\FolderRevision\AfterFolderRevisionCreatedEvent` | `FolderRevisionUpdatedListener` | `propagateLabelChange` für alle Mirror-Folders |

---

## Technologie-Stack

| Schicht | Technologie |
|---|---|
| Backend | PHP 8.1+, Nextcloud OCP API |
| Frontend | Vue 3 + Pinia + @nextcloud/vue 9.x |
| DB-Migration | Nextcloud `SimpleMigrationStep` (Schema v2 = Migration `Version000002Date20260506110000`) |
| Events | `OCP\EventDispatcher\IEventDispatcher`, NC-Group-Events, Passwords-typed Events |
| Passwords-Integration | **Direkte DI** (kein REST), Reflection-basierter Owner-Override |

---

## Verzeichnisstruktur

```
nc_group_passwords/
├── appinfo/
│   ├── info.xml                        ← depends-on: passwords
│   └── routes.php                      ← Array-Routes (NICHT ApiRoute, weil das OCS landet)
├── lib/
│   ├── AppInfo/Application.php         ← IBootstrap, Listener-Registrierung
│   ├── Bridge/
│   │   └── PasswordsBridge.php         ← Single Point of Change zur Passwords-App, runAsUser
│   ├── Controller/
│   │   └── GroupVaultController.php    ← Admin-API (Vault, Folder, Password CRUD)
│   ├── Service/
│   │   ├── GroupSyncService.php        ← Orchestrator
│   │   ├── ServiceAccountService.php   ← Vault-Lifecycle
│   │   ├── ShareFanoutService.php      ← Share create/delete in Vault-Owner-Kontext
│   │   ├── FolderSyncService.php       ← Mirror, propagate, register
│   │   ├── OwnershipTransferService.php ← Phase 7 Stub (CSE→SSE Re-Encrypt)
│   │   └── E2EDetectionService.php
│   ├── Listener/
│   │   ├── UserAddedToGroupListener.php
│   │   ├── UserRemovedFromGroupListener.php
│   │   └── FolderRevisionUpdatedListener.php
│   ├── BackgroundJob/
│   │   └── FanoutJob.php               ← QueuedJob für Bulk-Operationen
│   ├── Db/                             ← Entities + Mapper, mit composite-PK Overrides
│   ├── Migration/
│   │   ├── Version000001Date20260506000000.php
│   │   └── Version000002Date20260506110000.php  ← BIGINT auto_increment + Cleanup
│   └── Settings/
│       ├── AdminSection.php
│       └── AdminSettings.php
├── src/                                ← Vue 3 + Pinia
│   ├── admin-settings.js
│   ├── App.vue
│   ├── api.js
│   ├── store.js
│   └── components/
│       ├── GroupRow.vue
│       ├── PasswordList.vue
│       └── PasswordCreateDialog.vue
├── templates/
│   └── admin-settings.php
└── tasks/
    ├── todo.md
    └── lessons.md                      ← gelernte Patterns/Fallen
```

---

## Datenbankschema (Schema v2)

```sql
-- Vault-Mapping (Group ↔ ServiceUser)
CREATE TABLE nc_grppw_vaults (
    group_id        VARCHAR(64)  PRIMARY KEY,
    service_user_id VARCHAR(64)  NOT NULL UNIQUE,
    enabled         TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL,
    created_by      VARCHAR(64)  NOT NULL
);

-- Canonical Folder-Struktur (im Service-Account)
CREATE TABLE nc_grppw_folders (
    id                BIGINT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    group_id          VARCHAR(64)      NOT NULL,
    parent_id         BIGINT UNSIGNED  DEFAULT NULL,
    name              VARCHAR(255)     NOT NULL,
    service_folder_id VARCHAR(36)      NOT NULL UNIQUE,
    created_at        DATETIME         NOT NULL,
    updated_at        DATETIME         NOT NULL,
    INDEX (group_id),
    INDEX (parent_id)
);

-- Mirror: canonical folder → user-eigener Folder (UUID in Passwords-App)
CREATE TABLE nc_grppw_folder_map (
    group_folder_id BIGINT UNSIGNED  NOT NULL,
    user_id         VARCHAR(64)      NOT NULL,
    user_folder_id  VARCHAR(36)      NOT NULL UNIQUE,
    created_at      DATETIME         NOT NULL,
    PRIMARY KEY (group_folder_id, user_id),
    INDEX (user_id)
);

-- Welches Passwort gehört welcher Gruppe + Ordner
CREATE TABLE nc_grppw_assignments (
    password_id     VARCHAR(36)      NOT NULL,  -- UUID im Service Account
    group_id        VARCHAR(64)      NOT NULL,
    group_folder_id BIGINT UNSIGNED  DEFAULT NULL,
    added_by        VARCHAR(64)      NOT NULL,
    created_at      DATETIME         NOT NULL,
    PRIMARY KEY (password_id, group_id),
    INDEX (group_id),
    INDEX (group_folder_id)
);
```

**Composite-PK-Tabellen** (`vaults`, `folder_map`, `assignments`) brauchen Mapper-Override für `update()`/`delete()`, weil der Standard-`QBMapper` `WHERE id = $entity->id` voraussetzt.

---

## Kritische Flows

### Vault aktivieren (`POST /api/v1/groups/{groupId}/vault`)

```
GroupSyncService::setupGroupVault($groupId, $adminId)
  → ServiceAccountService::getOrCreateVault   ← Random-Suffix-Username
  → für jedes Member: onUserJoinedGroup
      ↳ FolderSyncService::mirrorForUser  (no-op, keine Folder)
      ↳ ShareFanoutService::fanoutToUser  (no-op, keine Passwords)
```

### Folder anlegen (`POST /api/v1/groups/{groupId}/folders`)

```
GroupSyncService::createGroupFolder
  → PasswordsBridge::createFolderAs($vault.serviceUserId, $label, $parent)
      ↳ runAsUser  → folderService.create + revision + setRevision
  → FolderSyncService::registerCanonicalFolder  → nc_grppw_folders.insert
  → für jedes Member: mirrorForUser  ← legt user-eigenen Mirror-Folder an
```

### Passwort anlegen (`POST /api/v1/groups/{groupId}/passwords`)

```
GroupVaultController::createPassword
  → PasswordsBridge::createPasswordAs($vault.serviceUserId, ...)
      ↳ runAsUser  → passwordService.create + revision + setRevision
  → GroupSyncService::assignPassword  → nc_grppw_assignments.insert
  → ShareFanoutService::fanoutToGroup  → für jedes Member: shareService.create
```

### User tritt Gruppe bei

```
OCP\Group\Events\UserAddedEvent
  → UserAddedToGroupListener
  → GroupSyncService::onUserJoinedGroup
      ↳ FolderSyncService::mirrorForUser  (alle canonical-Folder spiegeln)
      ↳ ShareFanoutService::fanoutToUser  (alle Vault-Passwords sharen)
```

### Folder umbenannt (im Vault)

```
PasswordsBridge::updateFolderLabelOrParent
  → folderRevisionService.create + save  → AfterFolderRevisionCreatedEvent
  → FolderRevisionUpdatedListener
  → FolderSyncService::propagateLabelChange  (für alle Mirror-Folders neue Revision)
```

### Vault-Teardown

```
GroupSyncService::teardownGroupVault
  → für jede Assignment: ShareFanoutService::removeFromGroup  (löscht Shares)
  → assignmentMapper::deleteByGroup
  → für jedes Member: FolderSyncService::cleanupForUser  (löscht Mirror-Folder)
  → für jeden canonical-Folder: folderMapMapper::deleteByGroupFolder
  → folderMapper::deleteByGroup
  → ServiceAccountService::destroyVault  (löscht NC-User)
```

---

## Frontend (Admin-UI)

- Pfad: `/index.php/settings/admin/nc_group_passwords`
- Nur für Admins (NC-Settings-Section, `IDelegatedSettings`)
- Vue 3 + Pinia + @nextcloud/vue 9.x
- Komponenten: GroupRow (Liste), PasswordList (Folder-Bar + Tabelle), PasswordCreateDialog (Modal)
- API-Calls via `@nextcloud/axios` + `generateUrl('/apps/nc_group_passwords/...')`

### Vue 3 / @nextcloud/vue 9.x Konventionen

- `v-model="form.field"` für `NcTextField`/`NcPasswordField`/`NcTextArea` (nicht `:value.sync`)
- `:model-value="..."` + `@update:model-value="..."` für `NcCheckboxRadioSwitch`
- IDs konsequent als String an JSON-API senden (`String(folderId)`), Backend casted intern zu int

---

## Nextcloud Coding Standards

- **Dependency Injection** überall – kein `\OC::$server->get()` (außer in Logger-Hot-Paths)
- **OCP-Layer** nutzen, nie OC-interne Klassen
- Fehlerbehandlung mit `\OCP\AppFramework\Http\DataResponse` + HTTP-Statuscodes
- DB-Queries über **Mapper-Pattern** mit composite-PK-Overrides bei Bedarf
- Migrations: rückwärts-inkompatibel ist OK in MVP-Phase mit DROP+CREATE; sonst additive

---

## Entwicklungsumgebung

- Nextcloud Docker Dev unter `~/nextcloud-dev`
- App-Verzeichnis: `~/nextcloud-dev/custom_apps/nc_group_passwords` (volume-mount nach `/var/www/html/custom_apps/`)
- Passwords-App muss installiert und aktiviert sein
- Admin-Login: `admin / NCgrouptest!2026` (Test-Setup)
- Test-User: `MaxMustermann` (Member von `CDL-Medien`)
- `nc_group_policy` blockt für Member den Zugriff auf `passwords` — für Tests temporär aus `hidden_apps` entfernen.

```bash
# Build
cd ~/nextcloud-dev/custom_apps/nc_group_passwords
composer dump-autoload
npm install && npm run build

# Im Container
docker exec -u www-data nextcloud-app php occ app:enable nc_group_passwords
docker exec -u www-data nextcloud-app php occ migrations:migrate nc_group_passwords
```

---

## Bekannte Limitationen

- **CSE-encrypted Passwörter** können nicht migriert werden (Phase 7, OwnershipTransferService).
- **Folder-Konflikt-Handling** beim Mirror: Wenn ein User auf Top-Level einen Folder mit gleichem Namen hat, wird der Mirror trotzdem angelegt (UUID macht ihn eindeutig). Suffix-Logik ist dokumentiert deaktiviert, weil sie Decryption brauchen würde.
- **Passwords-App-Listener** wirft "dirty table reads" Warnings bei Cascade-Deletes — funktional unkritisch, NC-Sanity-Check.
- **Dev-Patches** in der Passwords-App noch aktiv (HTTPS-Bypass): `passwords/lib/Controller/PageController.php:checkIfHttpsUsed` und `passwords/js/Static/https-debug.js`. Vor Production: `git checkout`.

---

## Status der TODOs (siehe `tasks/todo.md` für Details)

- [x] App-Skeleton, info.xml, routes.php, Application
- [x] DB-Schema v2 (BIGINT auto_increment)
- [x] PasswordsBridge mit runAsUser, alle CRUD-Operationen
- [x] ServiceAccountService mit Random-Suffix-IDs
- [x] ShareFanoutService (DI, owner-aware)
- [x] FolderSyncService (event-getriebene Propagation)
- [x] GroupSyncService (Orchestrator, Teardown mit Cleanup)
- [x] Listener (UserAdded, UserRemoved, FolderRevisionUpdated)
- [x] FanoutJob (Queue für Bulk)
- [x] Admin-UI (Vue 3 + Pinia, Folder-Bar + Tree)
- [x] Browser-/DB-End-to-End verifiziert
- [ ] OwnershipTransferService (Phase 7) — bestehende User-Passwörter migrieren
- [ ] PHPUnit-Tests für Bridge + Mappers + Services
- [ ] Folder-Suffix bei Top-Level-Konflikten (mit Decrypt)
