# VÉLOXI — AUTO-ASSIGN V2 — PAQUET CPANEL (PRÉPARÉ, NON DÉPLOYÉ)

Date : 2026-10-05. Préparé par Claude en local uniquement. Exécution : humain, via le gestionnaire de fichiers cPanel et le terminal production (commandes `php artisan` seulement).

- `L` = `/Users/litharsanchristy/Documents/Veloxi/backup/ftp` (source locale)
- `P` = `/home/sc4bera6697/hub.veloxi.fr` (production ; chemin confirmé par les SHA prod obtenus)
- Local : Laravel 11.45.2. Tests : 17 suites, 598 tests, 2171 assertions, 0 failure, 0 error.
- Le flag `AUTO_ASSIGN_V2_ENABLED` reste absent ou `false` pendant toute l'installation.

---

## A. NOUVEAUX FICHIERS (19) — TYPE : NOUVEAU — BACKUP : NON

Avant l'upload, vérifier que chaque destination n'existe pas déjà (contrôle F0). Si une destination existe : STOP, copie et comparaison.

| # | Source locale absolue | Destination cPanel absolue | SHA-256 local | Dépend de | Lot |
|---|---|---|---|---|---|
| A1 | `L/config/auto_assign_v2.php` | `P/config/auto_assign_v2.php` | `a7adcc2ef8ceae60b5159dabf412f96efe301434ba1697e3fa84f09c57b540fa` | `.env` (flag absent = OFF) | F2 |
| A2 | `L/app/Exceptions/AutoAssignV2ConfigurationException.php` | `P/app/Exceptions/AutoAssignV2ConfigurationException.php` | `482fd252aaad38abd94c55eaf863854e1da8fcd3e1cee4117a0f90f96b0f5d9a` | — | F2 |
| A3 | `L/app/Services/AutoAssignEngineV2.php` | `P/app/Services/AutoAssignEngineV2.php` | `7127a244a65c2e2b62e4f12d8c3d6cd5bb74a4818e8fa8f8bf933341f7eb4be8` | A2, Order, User, AppSetting | F2 |
| A4 | `L/app/Services/AutoAssignV2AcceptanceHook.php` | `P/app/Services/AutoAssignV2AcceptanceHook.php` | `9eeeab550b07286e71aea3f89e5e2df46a9e7c810942453b743b43059be6ee10` | A5, A16 | F2 |
| A5 | `L/app/Services/AutoAssignV2AcceptanceResult.php` | `P/app/Services/AutoAssignV2AcceptanceResult.php` | `dde72500b0ac79f7c703cb4e6d12cdc8f0a9e8811341198120527c081102b9c5` | — | F2 |
| A6 | `L/app/Services/AutoAssignV2Bindings.php` | `P/app/Services/AutoAssignV2Bindings.php` | `0f3009516a22dc3e01f595bd11ed968b5fe0284ae1ec594816346fc05c9f7a8b` | A10, A9, A16 | F2 |
| A7 | `L/app/Services/AutoAssignV2ContinueResult.php` | `P/app/Services/AutoAssignV2ContinueResult.php` | `3a247c51ae0af6e8ba9d2df4286f5f862e2636e85c342e26b7d12077a7844c28` | — | F2 |
| A8 | `L/app/Services/AutoAssignV2DriverProposal.php` | `P/app/Services/AutoAssignV2DriverProposal.php` | `099b2ee358868f0a436add70c1db002c9f695866cc0a9da27af6f5bedda04964` | Order, Payment, AppSetting | F2 |
| A9 | `L/app/Services/AutoAssignV2EffectsOrchestrator.php` | `P/app/Services/AutoAssignV2EffectsOrchestrator.php` | `0ccea8210b862e1407e69cdda714ac91efcde2a5a3d1c47ae03d8e8cc5ace12f` | A11, A17 | F2 |
| A10 | `L/app/Services/AutoAssignV2Feature.php` | `P/app/Services/AutoAssignV2Feature.php` | `ab180eaf3891fb7cfc26d57cab79e7cd6d925270efa4c37a6e07c7168d29fc82` | A1 | F2 |
| A11 | `L/app/Services/AutoAssignV2ProposalEffects.php` | `P/app/Services/AutoAssignV2ProposalEffects.php` | `4b646d20692bbc0479f3f37c018a25e1681b04f7afc800fa5f819949428660a4` | A12, OrderHistory, `getPriceFormat` (HEAD) | F2 |
| A12 | `L/app/Services/AutoAssignV2ProposalNotifier.php` | `P/app/Services/AutoAssignV2ProposalNotifier.php` | `c76951224b77fdf67d9a054425dd1d336c747a97ec6622ad78ba17e05c60ea22` | OrderNotification, CommonNotification | F2 |
| A13 | `L/app/Services/AutoAssignV2ReleaseResult.php` | `P/app/Services/AutoAssignV2ReleaseResult.php` | `9e35123e8abb30416206da2020430602530932c0841b73cb4f99ee07a8b95158` | — | F2 |
| A14 | `L/app/Services/AutoAssignV2Runtime.php` | `P/app/Services/AutoAssignV2Runtime.php` | `b2801dae92ce733c5b772d8edcc544e691489e8a0b9a7879847e0c6ab01f200f` | A3, A13, A15, A7 | F2 |
| A15 | `L/app/Services/AutoAssignV2SearchOrchestrator.php` | `P/app/Services/AutoAssignV2SearchOrchestrator.php` | `4d20112e45315ae70540c5ce246280fee88c1ca30f55f7eaa043cbdeb67d1a8c` | A3, A16 | F2 |
| A16 | `L/app/Services/AutoAssignV2SearchTickResult.php` | `P/app/Services/AutoAssignV2SearchTickResult.php` | `d7e0a8542b1baaa0d6238a6a9332d2544f0b074e22dfb5e88edab9c1458faffa` | — | F2 |
| A17 | `L/app/Services/AutoAssignV2WalletStart.php` | `P/app/Services/AutoAssignV2WalletStart.php` | `17c5e1f86d793176734995ed79842fc371069788e03d10f20a82822fcc7a0ffb` | A10, A14 | F2 |
| A18 | `L/app/Http/Controllers/API/DriverProposalController.php` | `P/app/Http/Controllers/API/DriverProposalController.php` | `016019e460e4a7d7cf1b096ce4af448dab6a7b764031bd96128fdbe2e882c15d` | A8 ; route seulement en C1 | F2 |
| A19 | `L/app/Console/Commands/AutoAssignV2RunCommand.php` | `P/app/Console/Commands/AutoAssignV2RunCommand.php` | `b3eb319ff969cc15f69e83119b414ffb38fb6aa8921e8df839b8dc7f98d58dfe` | A14 + **migrations 1–4** | **F13** (après les migrations) |

La colonne « Dépend de » est indicative. La fermeture des dépendances a été vérifiée : 17 classes V2, toutes présentes dans A ; classes `App\` hors V2 et helpers utilisés (`json_custom_response`, `json_message_response`, `getPriceFormat`) présents dans HEAD.

**Inertie avec le flag OFF** : aucun fichier existant de production ne référence A1–A18 avant les étapes F11–F15. A19 est chargé par `artisan` (`Kernel::load('Commands')`) : il n'est uploadé qu'après les migrations, pour ne jamais risquer de casser `artisan migrate`.

**Exclu de A** : `app/Http/Controllers/API/DriverLocationController.php` est déjà en production (SHA prod `8326fb8c…` = local). **Pas d'upload.**

---

## B. REMPLACEMENTS COMPLETS (6) — TYPE : REMPLACEMENT — BACKUP AVANT UPLOAD : OUI

| # | Source → Destination | SHA PROD ACTUEL (à revérifier en F0) | SHA LOCAL À UPLOADER | Pourquoi c'est sûr |
|---|---|---|---|---|
| B1 | `L/app/Models/Order.php` → `P/app/Models/Order.php` | `b2375fb184caa4aa4afbeb00e30c4244dd797750a34eadff252ecc7e09abab87` | `1a7536838512c24d5035b51ab8da36ba425d87ac9a2e8ed266717ecae77606de` | prod = HEAD (prouvé) ; local = HEAD + 6 `$casts` V2 + nouveau `$hidden` (7 colonnes V2). Aucun autre diff, pas de `v2_driver_gain` |
| B2 | `L/app/Models/AppSetting.php` → `P/app/Models/AppSetting.php` | `86dab7a2ac1970638ec3becc03f7a4e38e421ed0a9ea88bf2f80e34e4f5a25dc` | `0bde078aa23d3c6bb295b7926b2dd8ebd7984df377e64fabdaf2de3490060b86` | prod = HEAD (prouvé) ; local = HEAD + 9 `$casts` + `$hidden` (9 réglages V2). Aucun autre diff |
| B3 | `L/app/Console/Commands/OrderAutoCancelCommand.php` → `P/app/Console/Commands/OrderAutoCancelCommand.php` | `e8b06fce4975e0215386df48e8c5d293e414ac0f068f2aa704fcb81892638ee8` | `f7753baa6aaa623b291fa5cd8776b3f97a73bc6c285f8328c3b1a1db3451c130` | prod = HEAD (prouvé) ; local = HEAD + exclusion des recherches V2 + re-contrôle sous verrou (règle historique inchangée pour le legacy). **Exige les migrations 1 et 4** (cron `order:autocancel` toutes les 5 min) |
| B4 | `L/app/Providers/AppServiceProvider.php` → `P/app/Providers/AppServiceProvider.php` | `de8f7acc74f81c2cc1cb4fe8a479448aa7d1f52a90125979d6ec7b44b91e20f2` | `4fdce7b4212039554773e3d8c4b6fc0975eb2ddca4a1c676999a5c72210ccb59` | prod = HEAD (prouvé) ; local = HEAD avec `//` → `\App\Services\AutoAssignV2Bindings::register($this->app);`. **Exige A6, A10, A14, A9 et leurs dépendances**, sinon erreur fatale sur TOUTE l'application |
| B5 | `L/app/Http/Controllers/API/PaymentController.php` → `P/app/Http/Controllers/API/PaymentController.php` | `c990bdd0ede5652dc40a5c1f52c6b369b62c414e5cd8dc336585edcbb76b4b2e` | `aec48388732de31235c4b731a533d20a94eaf703a82659555f626dafaa85f507` | prod F4.1C+E+F prouvée (rebase) ; diff = `use` + branche `if handlesWalletPayment … elseif`. Avec le flag OFF, `handlesWalletPayment()` vaut `false`, donc la branche F4.1 s'exécute à l'identique |
| B6 | `L/app/Http/Controllers/OrderController.php` → `P/app/Http/Controllers/OrderController.php` | `0607b00a07d2f4c29f998545f1b49a09617be2b57a7cb4b5ccc03500299686ca` | `dae2541fbb6096f584c3a9c321d13ede4bbc836647a86436fd7b4ac09afd43cf` | prod F4.1F prouvée (reconstruction au bit près) ; diff = 3 `use`, garde `!$heldForV2` (vaut `false` avec le flag OFF), refus 3L et acceptation 3M (seulement pour une commande V2 : `search_started_at`/`assignment_proposed_at` non NULL, aucune n'existe) |

---

## C. PATCHS — COPIE PRODUCTION NÉCESSAIRE AVANT UPLOAD (2)

Aucune copie fiable de ces deux fichiers n'existe en local. Les reconstructions testées (16 variantes pour routes, la version Phase 2 dérivée pour le contrôleur) ne correspondent **pas** aux SHA prod. → **NE PAS DEVINER.** Télécharger ces deux fichiers via le gestionnaire de fichiers cPanel et me les fournir. Je préparerai alors le fichier patché exact, avec un diff limité aux lignes ci-dessous.

### C1. `routes/api.php` — PROD `d4c7448f95999b26b0108b9b9a753e1e13644bab6ce878f83a1923da490c2414`
- **À télécharger** : `/home/sc4bera6697/hub.veloxi.fr/routes/api.php`
- **Ligne V2 à ajouter (1 seule)**, dans le groupe `auth:sanctum` + `assign_user_role`, juste après `Route::post('driver-location', [API\DriverLocationController::class, 'update']);` :
  ```php
      Route::get('driver-proposal/{order}', [API\DriverProposalController::class, 'show'])->whereNumber('order');
  ```
- **`use` à ajouter** : aucun, car `use App\Http\Controllers\API;` existe déjà dans HEAD (ligne 4). À vérifier sur la copie prod.
- **À conserver de la production** : tout le reste, notamment les routes `driver-availability` (Phase 2), `driver-location` (3E), ainsi que toute route F4.1 ou autre ajoutée en production et absente du local. Ne **pas** prendre le `routes/api.php` local.
- Dépend de A18 + A8.

### C2. `app/Http/Controllers/API/DriverAvailabilityController.php` — PROD `d88f089e38103bc28669894c004fd951ad36f8a517b55ecc6e65df2d39b25800`
- **À télécharger** : `/home/sc4bera6697/hub.veloxi.fr/app/Http/Controllers/API/DriverAvailabilityController.php`
- **Imports à ajouter** (avec les autres `use`) :
  ```php
  use App\Services\AutoAssignV2Runtime;
  use Illuminate\Support\Facades\Log;
  use Throwable;
  ```
- **Dans `update()`**, juste avant `$user->is_available = $is_available;` :
  ```php
          $wasAvailable = $user->is_available === true;
  ```
- **Juste après `$user->save();`** et avant le `return` :
  ```php
          if ($is_available && !$wasAvailable) {
              try {
                  app(AutoAssignV2Runtime::class)->onDriverBecameAvailable($user);
              } catch (Throwable $e) {
                  Log::warning('Auto-Assign V2 wake on availability failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
              }
          }
  ```
- Optionnel (commentaire) : 2 lignes de docblock « Phase 3L ».
- **À conserver de la production** : `show()` intégralement ; dans `update()` le contrôle `user_type`, le `Validator`, le refus ON si `status != 1`, le `save()` et la réponse `{"is_available": …}` relue en DB. Toute différence prod ↔ attendu Phase 2 sera signalée avant patch.
- Dépend de A14, B4. Avec le flag OFF : sans effet (aucune recherche V2 `searching`), toute erreur est capturée et journalisée, et la réponse Phase 2 reste inchangée.

---

## D. MIGRATIONS (4) — TYPE : MIGRATION — une par une

Destination : `P/database/migrations/<fichier>`. Source : `L/database/migrations/<fichier>`.

| Ordre | Fichier | SHA-256 | But | Commande future exacte |
|---|---|---|---|---|
| 1 | `2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php` | `75a5b323039fe9b2372f54a00e81593ca8ecc8737341e92c2a539fc0e8af8e13` | `orders` : `assignment_proposed_at`, `search_started_at`, `search_radius_current`, `search_retry_count` (défaut 0), `search_status` — tous nullable | `php artisan migrate --path=database/migrations/2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php --force` |
| 2 | `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php` | `3ef144bc41346350d26fdb51ad738e70d990d2e96f7f548d397d0f7b30d837e3` | `app_settings` : 9 réglages V2 avec défauts (max 5 commandes, GPS 5 min, rayon 2/+1/7 km, retry 30 s, recherche 15 min, **timeout 120 s**, tolérance 500 m) | `php artisan migrate --path=database/migrations/2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php --force` |
| 3 | `2026_10_01_120000_create_order_driver_exclusions_table.php` | `19eef8aa955df29553d89331bf8ea9c1a4a97fc49bd2684436316ddb653f8eb1` | nouvelle table `order_driver_exclusions` (unique `order_id`+`delivery_man_id`, FK → `orders.id` / `users.id` cascade) | `php artisan migrate --path=database/migrations/2026_10_01_120000_create_order_driver_exclusions_table.php --force` |
| 4 | `2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table.php` | `d8d63267d0ece3e7a6eb86d056a7c4b70d18e171264fb7384d94447863a41b6c` | `orders` : `search_last_attempt_at`, `search_window_started_at` (nullable) | `php artisan migrate --path=database/migrations/2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table.php --force` |

Toutes ont un `down()` ciblé. **Exclues** (ne pas uploader) :
- `2026_10_03_100000_add_v2_driver_gain_to_orders_table.php` : supprimée, design abandonné ;
- `2026_09_26_194947_add_auto_assign_v2_fields_to_users_table.php` : déjà `Ran` en prod (Phase 2) ;
- `2026_09_26_193847_create_jobs_table.php` : pas de queue V2 ;
- `2026_09_13_112026_add_contact_name_to_user_addresses_table.php` : hors V2 ;
- toute autre migration.

---

## E. NE PAS UPLOADER

| Fichier local | Raison |
|---|---|
| `app/Traits/PaymentTrait.php` | identique à la prod F4.1 (`ee498728…`) ; aucun besoin V2 |
| `app/Http/Controllers/HomeController.php` | F4.1D, identique à la prod ; hors V2 |
| `app/Models/User.php` | prod déjà patchée en Phase 2 (`is_available`, `last_assigned_at`) ; le local diffère par `getPayment()` (F4.1D) → rien de V2 à ajouter |
| `app/Helpers/helper.php` | F4.1H, statut prod non confirmé ; ajouterait « Votre gain » aux pushes V1 |
| `app/Notifications/CommonNotification.php` | F4.1H, statut prod non confirmé (voir J5) |
| `app/Http/Resources/OrderResource.php`, `OrderDetailResource.php` | F4.1G, statut prod non confirmé ; hors V2 |
| `app/Models/UserAddress.php`, `app/Http/Resources/UserAddressResource.php` | chantier `contact_name`, hors V2 |
| `app/Console/Commands/VeloxiCreateI18nBatch.php`, `VeloxiCreateI18nBatchP8D.php` | outils i18n, hors V2 |
| `app/Http/Controllers/API/DriverLocationController.php` | déjà en prod, identique |
| `routes/api.php` local, `DriverAvailabilityController.php` local | **jamais tels quels** → patch C1/C2 sur la copie prod |
| 4 migrations exclues (§ D) | voir D |
| `app/Services/DriverGainCalculator.php` | supprimé, n'existe plus |
| `.env`, `.env.localtest`, `.DS_Store`, `tests/`, `docs/`, `veloxi_new/`, `vendor/` | local, tests, documentation |

---

## F. ORDRE COMPLET D'INSTALLATION (flag OFF du début à la fin)

**F0 — Pré-contrôles READ-ONLY** (STOP au moindre écart) :
```
cd /home/sc4bera6697/hub.veloxi.fr
sha256sum app/Models/Order.php app/Models/AppSetting.php app/Console/Commands/OrderAutoCancelCommand.php app/Providers/AppServiceProvider.php app/Http/Controllers/API/PaymentController.php app/Http/Controllers/OrderController.php routes/api.php app/Http/Controllers/API/DriverAvailabilityController.php
ls config/auto_assign_v2.php app/Exceptions/AutoAssignV2ConfigurationException.php app/Services/AutoAssign* app/Http/Controllers/API/DriverProposalController.php app/Console/Commands/AutoAssignV2RunCommand.php 2>&1
grep -n "AUTO_ASSIGN_V2" .env ; echo "exit=$?"
ls -la bootstrap/cache/
php artisan migrate:status | grep -E "auto_assign_v2|order_driver_exclusions"
php artisan tinker --execute="print_r(DB::select(\"SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('orders','users','app_settings')\")); print_r(DB::select(\"SELECT TABLE_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('orders','users') AND COLUMN_NAME = 'id'\")); var_dump(Schema::hasTable('order_driver_exclusions'), Schema::hasColumn('orders','search_status'), Schema::hasColumn('app_settings','max_active_orders'));"
```
Valeurs attendues :
- SHA = B1–B6 « prod actuel », C1 = `d4c7448f…`, C2 = `d88f089e…` ;
- `ls` : tous « No such file » ;
- `grep` : rien (`exit=1`), ou `=false` ;
- `migrate:status` : les 4 V2 sont soit `Pending`, soit absentes (fichiers non encore uploadés) ; seule `…users_table` est `Ran` ;
- moteur `InnoDB` pour les 3 tables ; `orders.id` et `users.id` = `bigint unsigned` (sinon la FK de la migration 3 échoue → STOP) ;
- `false false false`.

**F1 — Sauvegardes** (cPanel, copier dans `/home/sc4bera6697/veloxi_backups/v2_<AAAAMMJJ>/`) :
- les 8 fichiers existants : B1–B6, `routes/api.php`, `DriverAvailabilityController.php` ;
- **export DB complet** (phpMyAdmin / Backup cPanel) avant toute migration.

**F2 — Upload des fichiers nouveaux inertes** : A1 → A18 (dans n'importe quel ordre ; aucun n'est référencé). **Pas A19.**
**F3 — Contrôle** : `php -l` sur A1–A18 (§ H1) ; `php artisan --version` répond.

**F4 — Upload des 4 fichiers de migration** (§ D) dans `database/migrations/`.
**F5 — Contrôle** : `php artisan migrate:status | grep -E "auto_assign_v2|order_driver_exclusions"` → 4 `Pending` (+ users `Ran`). **Ne jamais lancer `php artisan migrate` sans `--path`.**

**F6 — Migration 1** (commande § D-1), puis `migrate:status` → `Ran`.
**F7 — Migration 2**, puis `migrate:status` et contrôle des valeurs `app_settings` (§ H4).
**F8 — Migration 3**, puis `migrate:status` + `Schema::hasTable('order_driver_exclusions')` = true.
**F9 — Migration 4**, puis `migrate:status`.
→ À ce stade, la prod tourne exactement comme avant (colonnes inutilisées).

**F10 — Modèles** : remplacer B1 `Order.php`, B2 `AppSetting.php` → `php -l` ; `curl` appsetting (§ H6).
**F11 — AutoCancel** : remplacer B3 → `php -l`. Les colonnes existent déjà (F6/F9).
**F12 — Provider** : remplacer B4 → **immédiatement** `php -l` + `php artisan --version` + `curl` appsetting. En cas d'erreur fatale : restaurer la sauvegarde B4 sur-le-champ.
**F13 — Commande runner** : upload A19 → `php -l` ; `php artisan list veloxi` affiche `veloxi:auto-assign-v2-run`. **Ne pas l'exécuter.**
**F14 — Contrôleurs prouvés** : remplacer B5 `API/PaymentController.php`, puis B6 `OrderController.php` → `php -l`.
**F15 — Patch C2** `DriverAvailabilityController.php` (fichier patché fourni après la copie prod) → `php -l`.
**F16 — Patch C1** `routes/api.php` (fichier patché fourni après la copie prod) → `php -l` ; `route:list` (§ H2).
**F17 — Contrôles complets § H.** V2 reste OFF. Pas de cron. Fin de l'installation.

---

## G. ROLLBACK (avant activation V2) — ciblé, jamais global

Principe : restaurer dans l'ordre **inverse** des étapes effectuées, uniquement ce qui a été posé. Les fichiers se restaurent via cPanel (copie de la sauvegarde F1 vers la destination).

1. **Fichiers existants** (restaurer depuis `veloxi_backups/v2_<date>/`), dans cet ordre : `routes/api.php` (C1) → `DriverAvailabilityController.php` (C2) → `OrderController.php` (B6) → `API/PaymentController.php` (B5) → `AppServiceProvider.php` (B4) → `OrderAutoCancelCommand.php` (B3) → `AppSetting.php` (B2) → `Order.php` (B1). Après chaque restauration : `php -l <fichier>` ; puis `sha256sum` = SHA prod d'origine.
2. **A19** `AutoAssignV2RunCommand.php` : le supprimer via cPanel **avant** toute migration de rollback (il est chargé par `artisan`).
3. **Migrations** (seulement si nécessaire, et **après** la restauration de B3 : sinon le cron `order:autocancel` interroge des colonnes supprimées). D'abord `php artisan migrate:status` pour vérifier que chaque migration à annuler est bien le **dernier batch**. Puis, une par une, dans l'ordre inverse :
   ```
   php artisan migrate:rollback --path=database/migrations/2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table.php --force
   php artisan migrate:rollback --path=database/migrations/2026_10_01_120000_create_order_driver_exclusions_table.php --force
   php artisan migrate:rollback --path=database/migrations/2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php --force
   php artisan migrate:rollback --path=database/migrations/2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php --force
   ```
   Avec `--path`, Laravel n'annule que le fichier indiqué s'il appartient au dernier batch ; sinon il affiche « Migration not found » et ne fait rien. Après chaque commande : `migrate:status`.
   Cas d'une migration en échec en cours d'exécution (non enregistrée) : **ne rien relancer**, STOP, me transmettre l'erreur exacte et l'état `Schema::hasTable` / `hasColumn`.
4. **Nouveaux fichiers A1–A18** : inertes une fois B4/B5/B6/C1/C2 restaurés ; à supprimer via cPanel seulement en dernier, si souhaité (A6/A10/A14 jamais avant la restauration de B4).
5. **Ne jamais** restaurer la DB complète sauf incident majeur, sur décision humaine.

---

## H. CONTRÔLES APRÈS INSTALLATION, AVANT ACTIVATION (READ-ONLY / safe)

Depuis `/home/sc4bera6697/hub.veloxi.fr` :

**H1 — Syntaxe** :
```
for f in config/auto_assign_v2.php app/Exceptions/AutoAssignV2ConfigurationException.php app/Services/AutoAssign*.php app/Http/Controllers/API/DriverProposalController.php app/Console/Commands/AutoAssignV2RunCommand.php app/Models/Order.php app/Models/AppSetting.php app/Console/Commands/OrderAutoCancelCommand.php app/Providers/AppServiceProvider.php app/Http/Controllers/API/PaymentController.php app/Http/Controllers/OrderController.php app/Http/Controllers/API/DriverAvailabilityController.php routes/api.php; do php -l "$f"; done
```

**H2 — Routes** :
```
php artisan route:list --path=driver -v
```
Attendu : 4 routes `driver-availability` (GET+POST), `driver-location` (POST), `driver-proposal/{order}` (GET), middleware `auth:sanctum` + `assign_user_role`.

**H3 — Migrations** :
```
php artisan migrate:status | grep -E "auto_assign_v2|order_driver_exclusions"
```
Attendu : 5 `Ran` (users + 4).

**H4 — Schéma et données V2 vides** :
```
php artisan tinker --execute="var_dump(Schema::hasColumns('orders',['assignment_proposed_at','search_started_at','search_radius_current','search_retry_count','search_status','search_last_attempt_at','search_window_started_at']), Schema::hasTable('order_driver_exclusions')); print_r((array) DB::table('app_settings')->select('max_active_orders','gps_max_age_minutes','initial_search_radius_km','search_radius_step_km','max_search_radius_km','auto_assign_retry_interval_seconds','max_initial_search_duration_minutes','assignment_response_timeout_seconds','close_driver_tolerance_meters')->first()); var_dump(DB::table('order_driver_exclusions')->count(), DB::table('orders')->whereNotNull('search_started_at')->orWhereNotNull('assignment_proposed_at')->count());"
```
Attendu : `true true`, réglages 5/5/2/1/7/30/15/120/500, `0 0`.

**H5 — Flag OFF** :
```
grep -n "AUTO_ASSIGN_V2" .env ; ls -la bootstrap/cache/
php artisan tinker --execute="var_dump(config('auto_assign_v2.enabled'), App\Services\AutoAssignV2Feature::enabled());"
```
Attendu : rien dans `.env` ; `bool(false) bool(false)` (ou `NULL bool(false)` si la config est en cache : OFF dans les deux cas).

**H6 — Application toujours F4.1** (HTTP, non mutant) :
```
curl -s -o /dev/null -w "%{http_code}\n" https://hub.veloxi.fr/api/appsetting
curl -s https://hub.veloxi.fr/api/appsetting | grep -c -E "max_active_orders|assignment_response_timeout_seconds|search_radius"
curl -s -o /dev/null -w "%{http_code}\n" https://hub.veloxi.fr/api/driver-proposal/1
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://hub.veloxi.fr/api/driver-availability
```
Attendu : `200` ; `0` (réglages V2 masqués) ; `401` (route présente, protégée ; avant C1 : `404`) ; `401`.

**H7 — Journal et cron historique** :
```
php artisan schedule:list
tail -n 80 storage/logs/laravel.log
```
`order:autocancel` toujours planifié toutes les 5 min. Relire le log **après** le passage suivant du cron : aucune erreur SQL `Unknown column` ni `Class … not found`.

**H8 — SHA finaux** : `sha256sum` des 27 fichiers posés = SHA locaux A/B/D (C1/C2 = SHA des fichiers patchés fournis).

**Interdit pendant les contrôles** :
- `php artisan veloxi:auto-assign-v2-run` ;
- `php artisan order:autocancel` manuel ;
- création de commande ;
- `payment-save` ;
- proposition Driver ;
- `config:cache` / `route:cache` / `optimize` ;
- modification du `.env` ;
- cron.

Le comportement F4.1 (wallet `order-save` → `payment-save`, commission figée, V1) est observé passivement sur les commandes réelles suivantes : `payments.delivery_man_commission` renseigné, `orders.search_started_at` NULL.

---

## I. TOTAL

| Catégorie | Nombre |
|---|---|
| Nouveaux fichiers | 19 |
| Remplacements | 6 |
| Patchs | 2 |
| Migrations | 4 |
| **Total fichiers à uploader** | **31** |

## J. BLOQUANTS AVANT DÉPLOIEMENT

1. **BLOQUANT** : copies production de `routes/api.php` et `DriverAvailabilityController.php` (chemins § C) → je dois produire et diffuser les 2 fichiers patchés avant F15/F16.
2. **BLOQUANT** : validation humaine de ce paquet et de l'ordre F.
3. **À vérifier en F0 (STOP si écart)** : les 8 SHA existants ; InnoDB et `id` en `bigint unsigned` (FK migration 3) ; aucune migration ni fichier V2 déjà présent ; flag absent.
4. **À faire en F1** : export DB complet avant la migration 1.
5. **Non bloquant pour l'installation, bloquant pour l'activation** :
   - `CommonNotification` prod (F4.1H non confirmé) : sans F4.1H, le push V2 Driver garde « Votre gain : X » dans le texte, mais `data.delivery_man_commission` est absent (la validation 3N-B s'appuyait sur la version locale). Vérifier : `sha256sum app/Notifications/CommonNotification.php` : HEAD = `b23c8eda5d81fb8e67b7d2cf3d566b9c11640dff7c46bebe0101f01bec2c467b` (sans F4.1H), local F4.1H = `555f550225152261f48bd4f315e472c5749c5a4ab5723db180daec3212a6cb27`.
   - Cron du runner, `AUTO_ASSIGN_V2_ENABLED=true`, rafraîchissement de la config si elle est en cache, driver de cache compatible `Cache::lock`.
   - Flutter 3N-E : parser `delivery_man_commission` en `num`.
