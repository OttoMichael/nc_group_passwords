# Lessons — nc_group_passwords

Korrekturen und bestätigte Patterns sammeln. Format: kurz, mit Datum.

## 2026-05-06 — Bootstrap

- **Passwords-App `Share::TYPE_GROUP` ist Stub.** `CreatePasswordShareHelper.php:138` blockiert hart auf `$type !== 'user'`. Nicht versuchen, das Feature zu nutzen — Service-Account-Pattern bleibt der einzige saubere Weg.
- **Direkte DI auf Passwords-Services ist gangbar.** `PasswordService`, `FolderService`, `ShareService` sind alle public-DI-fähig (`passwords/lib/Services/Object/`). Kein REST-Wrapper nötig.
- **Cron-Diff durch typed events ersetzbar.** Passwords-App dispatcht `FolderUpdatedEvent`, `PasswordCreatedEvent` etc. via `IEventDispatcher::dispatchTyped()`.

## 2026-05-06 — Cross-User-Operationen

- **`EnvironmentService::userId` ist immutable.** Konstruktor-Setter only. Per Reflection setzen ist machbar, aber:
  - **Auch `AbstractService::$userId` muss umgesetzt werden** (Service-instance copy aus Konstruktor).
  - **Auch `AbstractMapper::$userId` muss umgesetzt werden** (jeder Mapper hat eigene Kopie).
  - **`AbstractMapper::$entityCache` muss geflusht werden** — sonst hat man cross-user-cache-leaks beim 2. Aufruf von runAsUser.
- **`findByUuid()` läuft mit user_id-WHERE-Filter** (`getStatement()` in passwords/Db/AbstractMapper). Cross-User-Reads sind nur _innerhalb_ von `runAsUser($ownerId, ...)` zuverlässig. Daher: alle Bridge-Methoden, die ein Passwords-App-Object ändern, brauchen `string $ownerUserId` als ersten Param und müssen das `findByUuid` _innerhalb_ der Closure aufrufen.
- **`Share::findBySourcePasswordAndReceiver` ist nullable-Bug**: Method declaration `?Share`, aber Implementation wirft `DoesNotExistException`. Bridge fängt das.
- **Passwords-App `BeforeUserCreatedListener` blockt für ~6h** wenn ein Username gerade gelöscht wurde ("queued for deletion"). Lösung: ServiceUserId mit Random-Suffix erzeugen, statt deterministisch aus groupId. Vault ↔ Group-Mapping liegt eh in `nc_grppw_vaults`.

## 2026-05-06 — DB-Schema und QBMapper

- **`Entity::$id` ohne `addType('id', ...)` defaultet zu int**. Wenn man auf einer VARCHAR(36)-PK eine UUID via `setId(uuid)` setzt, casts der Entity-Setter zu `(int)$uuid` und Datensätze landen mit numerischen IDs in der DB. **Lösung:** id-Spalte als BIGINT auto-increment definieren (Migration v2), Entity-doc-comments auf `int` setzen, `addType('id', 'integer')` zur Klarheit.
- **`QBMapper::update($entity)` und `delete($entity)` setzen `WHERE id = $entity->id` voraus.** Bei Tabellen mit composite PK (`group_id` / `(password_id, group_id)` / `(group_folder_id, user_id)`) muss `update()` und `delete()` im jeweiligen Mapper überschrieben werden, sonst `InvalidArgumentException` ("Entity which should be updated has no id").
- **`createNamedParameter($value, PARAM_BOOL)` für Booleans bei MariaDB nötig.** Ohne expliziten Type wird `false` zu leerem String — MariaDB strict mode lehnt das für tinyint(1) ab.
- **`createNamedParameter($value, PARAM_INT)` für Foreign-Key-Ints.** Auch wenn die Entity-Property als int deklariert ist, schadet es nicht und verhindert subtle TypeErrors.

## 2026-05-06 — Routing

- **`#[ApiRoute]` Attribute registriert OCS-Routen** (`/ocs/v2.php/<root>/<url>`), nicht App-Routen (`/apps/<app>/<url>`). Wer normale `/apps/...`-URLs will, muss `appinfo/routes.php` als Array-Routen führen — wie wir es jetzt tun.

## 2026-05-06 — Vue 3 Konventionen mit @nextcloud/vue 9.x

- **`v-model:value` statt `:value.sync`** (Vue 2 Syntax) für `NcTextField`/`NcPasswordField`/`NcTextArea`.
- **`NcTextField` nutzt `modelValue`** (Vue 3 Standard), also `v-model="form.field"`. Nicht `v-model:value`.
- **`NcCheckboxRadioSwitch` nutzt `modelValue`** und emittiert `update:modelValue`. `:checked`/`@update:checked` greift NICHT.
- **HTML `<option :value="null">` rendert als String "null" oder Display-Text.** Für "kein Wert"-Option lieber `value=""` mit Submit-Time-Mapping zu `null`.
- **URL-Parameter aus Vue/Pinia an PHP-Backend mit strict types** brauchen explizite String-Casts. JSON Number `697` matcht nicht `?string`-Param → 400.

## 2026-05-06 — Lifecycle Cleanup

- **`teardownGroupVault` muss canonical Folders + folder_map aufräumen**, nicht nur Service-Account-User. Sonst zeigt ein späteres Re-Setup stale folder-Einträge mit toten `service_folder_id`-Referenzen.
- **NC-User `setEnabled(false)` blockiert nicht alle Backend-Operationen.** Service-Account kann weiterhin Owner für Passwords/Folders sein, kann Shares haben. Login ist blockiert, Backend nicht.
- **Passwords-App-`PasswordDeletedListener` triggert `findByModel`** im gleichen Request, was "dirty table reads" Warnings produziert (NC-Sanity-Check). Funktional unkritisch.

## 2026-05-06 — Browser-Test-Limitationen

- **Passwords-App-SPA hängt im "busy"-Zustand** durch perpetual polling. MCP-Browser-a11y-Tree wird nicht aktualisiert solange page busy ist. Visual-Test der Member-Sicht ist über DevTools-MCP nicht zuverlässig durchführbar — DB-Verify ist der pragmatische Pfad.
- **Passwords-App fordert `https://` im Frontend** (`https-debug.js` redirected jede HTTP-URL zu `?https=false`). Lokaler HTTP-Dev-Server: entweder Caddy/Traefik mit TLS davor oder die App temporär patchen (Dev-Patches markieren).
- **`nc_group_policy` blockiert Apps gruppenbasiert** via eigenes `AppAccessMiddleware` mit "Access denied"-403-JSON. Wenn `passwords` in `hidden_apps` einer Group-Policy steht, sehen Members es nicht — auch wenn die App global enabled ist.
