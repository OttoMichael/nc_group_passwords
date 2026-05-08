# nc_group_passwords — Architektur & Plan

**Stand:** 2026-05-06
**App-ID:** `nc_group_passwords` (Verzeichnis am 2026-05-06 von `passwords_group_share` umbenannt)
**Namespace:** `OCA\NCGroupPasswords`
**Mindest-Abhängigkeiten:** Nextcloud ≥ 30, PHP ≥ 8.1, `passwords` ≥ 2026.5.x

## User-Entscheidungen (2026-05-06)

1. **App-ID:** `nc_group_passwords`
2. **Frontend:** Nur Admin-Settings — keine Personal-Settings, keine Modifikation der Passwords-App-UI
3. **Permissions:**
   - Verwaltung (Gruppe → Vault zuordnen, Passwörter zuweisen): **Nur Admin**
   - Nutzung (Passwörter sehen/bearbeiten): **Jedes Group-Member** (via Shares in der Passwords-App-UI)
4. **CSE-Quellpasswörter:** Re-Encrypt-Wizard. Owner muss aktiv kooperieren (Browser entschlüsselt CSE → Server-Side neu verschlüsselt unter Service-Account). Vollausbau in **Phase 7**; MVP ohne Owner-Transfer (Admin legt direkt im Vault neu an).
5. **Folder-Tree:** Nahtlos in den normalen Tree des Users. Konflikt: bei Top-Level-Namenskollision Suffix `(Gruppenname)`. Sub-Folder kollidieren nicht.

---

## Architekturentscheidungen (final)

### Was wir verwerfen — und warum

| Verworfen | Grund |
|---|---|
| REST-API-Wrapper auf Passwords (`/api/1.0/...`) | HTTP-Roundtrip-Latenz, Session/CSRF-Handling, doppelte Validierung |
| Native `Share::TYPE_GROUP` der Passwords-App | Stub. Hart blockiert in `CreatePasswordShareHelper.php:138` (`if($type !== 'user') throw`) |
| Cron-Diff alle 5 Minuten für Folder-Tree | Latenz, unnötige DB-Last. NC dispatcht typed events sofort |
| `\OC::$server->get(...)` / Service-Locator | Anti-Pattern, blockiert Tests |
| Array-Routes in `appinfo/routes.php` | Veraltet — wir nutzen `#[ApiRoute]` Attribute (NC 30+) |

### Was wir nehmen — und warum

| Gewählt | Grund |
|---|---|
| **Service-Account je Gruppe** (`group_vault_<groupId>`) | Einziger Weg, ohne Passwords-App zu forken Owner-Identität sauber zu halten |
| **Direkte DI auf Passwords-Services** (`PasswordService`, `FolderService`, `ShareService`, `KeychainService`) | Kein HTTP, kein REST; nutzt dieselbe interne Validierung wie die Passwords-App selbst |
| **NC-typed Group Events** (`OCP\Group\Events\UserAddedEvent`/`UserRemovedEvent`) | Sofort-Sync, kein Cron, Push-statt-Pull |
| **Passwords-typed Events** für Folder/Password-Änderungen | Replaced den Cron-Diff durch event-getriebene Sync |
| **`IJobList` + `QueuedJob`** für Fanout-Operationen | Group mit 200 Membern blockiert nicht den HTTP-Request |
| **`ICacheFactory::createDistributed()`** für Member-Lookups | Reduziert DB-Load bei häufigen Permission-Checks |
| **PHP-Attribute-Routes** (`#[ApiRoute]`, `#[NoAdminRequired]`) | Modernster NC-Standard, siehe `calendar/lib/Controller/ProposalController.php:70` |
| **`IAppConfig` (typed)** statt `IConfig::setAppValue` | Type-safe, NC 31+ idiomatisch |
| **`LoggerInterface` (PSR-3)** via DI | Standard, log-strukturiert mit `['app' => 'passwords_group_share']` |
| **Vue 3 + Pinia + Webpack** wie `urlaubsplaner` | Etablierter Stack im Repo |

### Bekannte Constraint: E2E (CSEv1r1)
- Service-Account kann **kein** CSE-Keychain initialisieren (kein User-Login)
- → Gruppen-Passwörter laufen ausschließlich **SSE-verschlüsselt** (Server-Side, native NC-Encryption)
- UI muss explizit warnen, wenn ein Passwort, das migriert werden soll, CSE-encrypted ist
- Detection: `Password->getRevision()->getCseType() === EncryptionService::CSE_ENCRYPTION_V1R1`

---

## Komponentenkarte (Final)

```
┌─────────────────────────────────────────────────────────────────┐
│ Frontend (Vue 3, Pinia, eigener Settings-Bereich)              │
│ → GroupManager.vue: Gruppe → Vault zuordnen, Passwörter zuweisen│
└────────────────────┬────────────────────────────────────────────┘
                     │ /apps/passwords_group_share/api/v1/...
┌────────────────────▼────────────────────────────────────────────┐
│ GroupVaultController (#[ApiRoute] Attributes)                   │
└────────────────────┬────────────────────────────────────────────┘
                     │
┌────────────────────▼────────────────────────────────────────────┐
│ Application Services (Orchestrierung)                           │
│  • GroupSyncService     (Haupt-Einstiegspunkt)                  │
│  • ServiceAccountService (Vault-User-Lifecycle)                 │
│  • ShareFanoutService    (Fan-out auf Group-Members)            │
│  • FolderSyncService     (Mirror Tree pro User)                 │
│  • OwnershipTransferService (Password → Service-Account)        │
│  • E2EDetectionService   (CSE-Status)                           │
└────────────────────┬────────────────────────────────────────────┘
                     │
┌────────────────────▼────────────────────────────────────────────┐
│ PasswordsBridge (Anti-Corruption-Layer)                         │
│ ─ Wrapper-Klasse, die Passwords-App-Services per DI bündelt    │
│ ─ Single Point of Change wenn Passwords-API sich ändert        │
│   uses: PasswordService, FolderService, ShareService,           │
│         KeychainService, EncryptionService                      │
└────────────────────┬────────────────────────────────────────────┘
                     │
┌────────────────────▼────────────────────────────────────────────┐
│ NC OCP + passwords-App (extern)                                 │
└─────────────────────────────────────────────────────────────────┘

Async-Pfad:
  Listener (User added) → IJobList::add(FanoutJob) → QueuedJob::run()

Event-Pfad:
  Passwords-App: FolderUpdatedEvent → unser Listener
   → FolderSyncService::propagateChange()
```

---

## Verzeichnisstruktur

```
passwords_group_share/
├── appinfo/
│   └── info.xml
├── composer.json
├── package.json
├── webpack.config.js
├── lib/
│   ├── AppInfo/
│   │   └── Application.php                  ← IBootstrap, alle Listener registrieren
│   ├── Controller/
│   │   └── GroupVaultController.php         ← #[ApiRoute] Attribute
│   ├── Service/
│   │   ├── GroupSyncService.php
│   │   ├── ServiceAccountService.php
│   │   ├── ShareFanoutService.php
│   │   ├── FolderSyncService.php
│   │   ├── OwnershipTransferService.php
│   │   └── E2EDetectionService.php
│   ├── Bridge/
│   │   └── PasswordsBridge.php              ← Adapter um Passwords-App-Services
│   ├── Listener/
│   │   ├── UserAddedToGroupListener.php
│   │   ├── UserRemovedFromGroupListener.php
│   │   ├── PasswordChangedListener.php      ← optional, für Audit-Trail
│   │   └── FolderChangedListener.php        ← ersetzt Cron-Diff
│   ├── BackgroundJob/
│   │   └── FanoutJob.php                    ← QueuedJob
│   ├── Db/
│   │   ├── GroupFolder.php / Mapper
│   │   ├── GroupFolderMap.php / Mapper
│   │   └── GroupAssignment.php / Mapper
│   ├── Migration/
│   │   └── Version000001Date20260506000000.php
│   └── Cache/
│       └── GroupMemberCache.php             ← Wrapper um ICacheFactory
├── src/
│   ├── main.js
│   ├── App.vue
│   ├── views/GroupManager.vue
│   ├── store/groups.js                      ← Pinia
│   └── api/groupVault.js
├── templates/
│   └── settings.php
└── tasks/
    ├── todo.md (dieses Dokument)
    └── lessons.md
```

---

## Implementierungsreihenfolge (Checkliste)

### Phase 1 — Skeleton & Persistenz
- [ ] `appinfo/info.xml` mit `<dependencies>`, `<types>`, `<navigations>` und `depends-on: passwords`
- [ ] `composer.json` mit Autoload `OCA\\PasswordsGroupShare\\`
- [ ] `lib/AppInfo/Application.php` — `IBootstrap`, leerer `register()`/`boot()`
- [ ] `package.json` + `webpack.config.js` (Skelett, Vue 3 Setup)
- [ ] `Migration/Version000001...php` — drei Tabellen
- [ ] Entity-Klassen `GroupFolder`, `GroupFolderMap`, `GroupAssignment`
- [ ] Mapper-Klassen via `QBMapper`

### Phase 2 — PasswordsBridge & Service-Account
- [ ] `Bridge/PasswordsBridge.php` — Konstruktor injiziert Passwords-Services per FQCN
- [ ] `Service/ServiceAccountService.php` — `getOrCreate(groupId)`, `delete(groupId)`
- [ ] App-Config: `vault_pw_<groupId>` verschlüsselt via `ICrypto`
- [ ] Unit-Test-Skelett: PHPUnit-Setup, Mock-Bridge

### Phase 3 — Sync-Logik
- [ ] `Service/FolderSyncService.php` — `mirrorForUser`, `cleanupForUser`, `propagateChange`
- [ ] `Service/ShareFanoutService.php` — `fanoutToUser`, `fanoutToGroup`, `removeFromUser`
- [ ] `BackgroundJob/FanoutJob.php` — `QueuedJob` für async Fanout
- [ ] `Service/GroupSyncService.php` — Orchestrator (kombiniert die obigen)

### Phase 4 — Events
- [ ] `Listener/UserAddedToGroupListener.php` → `OCP\Group\Events\UserAddedEvent`
- [ ] `Listener/UserRemovedFromGroupListener.php` → `OCP\Group\Events\UserRemovedEvent`
- [ ] `Listener/FolderChangedListener.php` → `OCA\Passwords\Events\Folder\FolderUpdatedEvent`
- [ ] Registrierung in `Application::register()`

### Phase 5 — API & Frontend
- [ ] `Controller/GroupVaultController.php` — Endpoints für UI
- [ ] Vue-Komponenten: `App.vue`, `GroupManager.vue`, `PasswordPicker.vue`
- [ ] Pinia-Store: `groups`, `assignments`
- [ ] Settings-Integration in NC (Personal Settings + Admin Settings)

### Phase 6 — Migration & Edge Cases
- [ ] `Service/E2EDetectionService.php` — CSE-Check
- [ ] `Service/OwnershipTransferService.php` — bestehendes Passwort umhängen
- [ ] UI-Warnung für CSE-encrypted Passwörter
- [ ] Manueller Reconcile-Befehl (`occ passwords-group-share:reconcile`)

### Phase 7 — Hardening
- [ ] Permission-Checks (User darf Gruppe verwalten?)
- [ ] Rate-Limiting auf Controller-Endpoints (`#[UserRateLimit]`)
- [ ] Logging-Coverage in allen Services
- [ ] PHPUnit-Tests für Services + Mapper
- [ ] PHPStan-Config (Level 6)

---

## Offene Fragen an den User

1. **App-ID-Bestätigung:** Soll die App tatsächlich `passwords_group_share` heißen (so wie der Ordner), oder doch `nc_group_passwords` (wie in der ursprünglichen Spec)? **Empfehlung:** `passwords_group_share` (Ordner gibt vor).
2. **Frontend-Integration:** Eigener Settings-Bereich (`/settings/user/passwords-group-share`) — ja? Oder direkte Integration in die Passwords-App-UI (deutlich aufwändiger)?
3. **Berechtigungsmodell:** Wer darf einer Gruppe Passwörter zuweisen? Optionen:
   - (a) Nur Admin-User
   - (b) Jeder Group-Manager der jeweiligen Gruppe (`OCP\IGroupManager::isInGroup` + `groupadmin`-Rolle)
   - (c) Jedes Group-Member darf alles
   **Empfehlung:** (b) als Default, Admin-Override.
4. **CSE-encrypted Quell-Passwörter:** Ablehnen oder zwingend re-encrypt-Dialog?
5. **E2E-Konsistenz:** Sollen Gruppen-Vaults eine eigene "Vault-Gruppe" in der Passwords-App-UI sein (separater Tag/Folder), oder nahtlos im Standard-Tree?

---

## Review-Sektion

### Stand 2026-05-06 — MVP scaffold komplett

**Code-Drop:** 26 Dateien angelegt:

| Layer | Dateien |
|---|---|
| Config | `appinfo/info.xml`, `composer.json`, `package.json`, `webpack.config.js`, `.gitignore` |
| Bootstrap | `lib/AppInfo/Application.php` |
| DB | `lib/Migration/Version000001…` + 4× Entity/Mapper (Vault/Folder/FolderMap/Assignment) |
| Bridge | `lib/Bridge/PasswordsBridge.php` (DI-Wrapper um Passwords-Services) |
| Services | `ServiceAccountService`, `FolderSyncService`, `ShareFanoutService`, `GroupSyncService`, `OwnershipTransferService`, `ServiceAccountException` |
| Listener | `UserAddedToGroupListener`, `UserRemovedFromGroupListener`, `FolderRevisionUpdatedListener` |
| Jobs | `FanoutJob` (QueuedJob) |
| Settings | `AdminSection`, `AdminSettings`, `templates/admin-settings.php` |
| Controller | `GroupVaultController` (#[ApiRoute] Attributes, admin-required) |
| Frontend | `src/admin-settings.js`, `src/api.js`, `src/store.js`, `src/App.vue`, `src/components/GroupRow.vue`, `src/components/PasswordList.vue`, `src/components/PasswordCreateDialog.vue` |

### Architekturentscheidungen — was sich gegenüber der Spec geändert hat

1. **Keine REST-Calls auf die Passwords-App.** Stattdessen direkte DI auf `PasswordService`, `FolderService`, `ShareService`, `KeychainService`, `PasswordRevisionService`, `FolderRevisionService`. Bridge-Klasse als Anti-Corruption-Layer.
2. **Owner-Switching via Entity-Setter.** `EnvironmentService::userId` ist immutable; wir holen das Model vom Service, überschreiben `$model->setUserId($vaultUserId)` vor `save()`. Saubere, dokumentierte Abweichung.
3. **Cron-Diff entfernt.** Folder-Renames werden via `AfterFolderRevisionCreatedEvent` der Passwords-App in Echtzeit propagiert.
4. **Group-Membership-Sync per NC-typed event.** `OCP\Group\Events\UserAddedEvent` / `UserRemovedEvent` triggern synchronen Sync. Großgruppen können auf `FanoutJob` (QueuedJob) umgestellt werden — Mechanik ist bereits da.
5. **Zusätzliche Tabelle `nc_grppw_vaults`.** Explizites Group↔ServiceAccount-Mapping statt Naming-Convention.
6. **Service-User-ID = `group_vault_<sha1(groupId)[:16]>`.** NC-User-IDs erlauben nicht alle Group-ID-Zeichen → Hash-Strategie.

### Verbleibende Risiken / Smoke-Test-Items

- [x] `setEnabled(false)` auf Service-Account: blockiert NICHT — Passwords-App akzeptiert disabled User als Owner.
- [ ] `findFoldersByOwner` liefert nur Folder-Models, keine Labels (= keine Konfliktprüfung möglich ohne Decrypt). Aktuell: Suffix-Logik dokumentiert deaktiviert.
- [x] `Util::addScript` Output-Pfad: korrekt, Build läuft, Vue lädt.
- [x] OCP\Group\Events Klassennamen — funktionieren live.
- [x] `Share::TYPE_USER` Konstante — robust.

### Verifikation per DevTools / DB (2026-05-08)

End-to-End mit Schema v2 durchgespielt:
- Setup → Folder + Sub-Folder anlegen → Password im Sub-Folder → Rename → Disable/Enable → Teardown → Re-Setup (mit neuem Random-Suffix) → Teardown → Re-Setup (zweites Mal) — **alle 200/201**.
- Alle drei Layer konsistent: canonical (BIGINT id), service-folder (Passwords-App), mirror-folder pro User.
- Shares fan-outed an alle Members, beim Teardown sauber revoked.
- Cascade-Delete bei Folder-Removal: Children + Mirrors + Service-Folder + Assignments-fallback auf root.
- Composite-PK-Mapper-Overrides funktionieren (vaults, assignments, folder_map).

### Smoke-Test-Ablauf (im Docker-Container)

```bash
cd ~/nextcloud-dev/custom_apps/nc_group_passwords
composer install --no-dev
composer dump-autoload --no-dev
npm install
npm run build

docker exec -it nextcloud-app bash
php occ app:check-code nc_group_passwords
php occ app:enable nc_group_passwords
php occ migrations:migrate nc_group_passwords
# UI: Admin-Settings → Group Passwords
```

### Nächste Schritte (offen)

1. **Smoke-Test** durchführen — Service-Account `setEnabled(false)`-Verhalten besonders.
2. **OwnershipTransferService** ausimplementieren (Phase 7) — Browser-Wizard für CSE→SSE-Migration.
3. **Folder-Suffix bei Top-Level-Konflikt** — braucht Decrypt-Logik oder Service-Account-seitige Vergleichsdaten.
4. **Tests:** PHPUnit für Mappers + ServiceAccountService + GroupSyncService.
