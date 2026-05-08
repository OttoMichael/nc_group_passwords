# Group Passwords (nc_group_passwords)

Nextcloud-App: **Gruppen-basiertes Passwort-Sharing** als transparente Erweiterung der offiziellen [Passwords](https://github.com/marius-wieschollek/passwords)-App.

[![CI](../../actions/workflows/ci.yml/badge.svg)](../../actions/workflows/ci.yml)

## Was die App tut

Die Standard-Passwords-App teilt Passwörter nur **User-zu-User**. Diese App erlaubt **Gruppen-Sharing**:

- Pro Nextcloud-Gruppe wird ein dedizierter, login-gesperrter **Service-Account** als Vault angelegt.
- Vault-Folders und -Passwörter werden im Service-Account abgelegt; Mitglieder erhalten editierbare User-Shares auf jedes Passwort.
- Folder-Trees werden pro Mitglied gespiegelt (Folders sind in der Passwords-App nicht teilbar).
- Tritt jemand der Gruppe bei, fan-out automatisch via NC-typed events. Verlässt jemand die Gruppe, werden seine Shares revoked.
- Verwaltung ausschließlich über den **Admin-Bereich** (`Settings → Group Passwords`).

## Stack

- **Backend:** PHP 8.1+, Nextcloud App-Framework (NC 30+, getestet mit NC 33)
- **Frontend:** Vue 3 + Pinia + `@nextcloud/vue@9`
- **DB:** Schema v2 — BIGINT auto-increment, composite-PK Mapper-Overrides
- **Integration:** Direkte DI auf `OCA\Passwords\Services\Object\*` (kein REST-Wrapper), Reflection-basierter Owner-Override (`PasswordsBridge::runAsUser`)
- **Events:** `OCP\Group\Events\UserAdded/RemovedEvent` + `AfterFolderRevisionCreatedEvent` (kein Cron-Diff)

## Installation (Dev)

```bash
# Lokal vorbereiten
composer install
npm ci --legacy-peer-deps
npm run build

# Im Container aktivieren
docker exec -u www-data nextcloud-app php occ app:enable nc_group_passwords
docker exec -u www-data nextcloud-app php occ migrations:migrate nc_group_passwords
```

## Voraussetzungen

- Nextcloud ≥ 30
- App `passwords` ≥ 2026.5.x installiert und aktiviert
- Service-Side-Encryption (SSE) für Vault-Passwörter — CSE-Quellen brauchen Re-Encrypt-Wizard (Phase 7).

## Kommandos

```bash
# PHP-Lint lokal
find lib appinfo -name '*.php' -type f -exec php -l {} \;

# Production-Build
npm run build
```

## Architektur-Doku

Vollständige Architektur, Flows und Konventionen: [.claude/CLAUDE.md](.claude/CLAUDE.md)
Lessons Learned (Patterns, Fallen): [tasks/lessons.md](tasks/lessons.md)

## Status

| | |
|---|---|
| Backend (Bridge, Services, Listener, Job) | ✅ |
| DB-Schema (v2, BIGINT auto-increment) | ✅ |
| Admin-UI (Vue 3 + Pinia, Folder-Tree) | ✅ |
| End-to-End verifiziert (DevTools + DB) | ✅ |
| OwnershipTransfer (server-side SSE→Vault) | ✅ Phase 7a |
| OwnershipTransfer (client-wizard CSE→SSE) | ⏳ Phase 7b |
| PHPUnit-Tests | ⏳ ausstehend |

## Lizenz

AGPL-3.0-or-later
