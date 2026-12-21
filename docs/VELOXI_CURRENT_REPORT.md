# Véloxi — Audit : Algorithme Auto-Assign (attribution automatique des courses)

Statut : **READ-ONLY**. Aucun fichier de code métier modifié. Aucune donnée DB modifiée. Aucun accès production.

Périmètre : tracer et documenter le fonctionnement RÉEL du code actuel (branche `dev`, working directory `~/Documents/Veloxi/backup/ftp`), pour comprendre pourquoi certaines commandes restent en `status=create` / `delivery_man_id=null` / `assign_datetime=null`.

Le parcours Driver Assigné → Livré et son affichage financier restent **FROZEN** (voir `docs/VELOXI_TECHNICAL_AUDITS.md`) — non touchés ici, non ré-audités en détail.

---

## 0. Fichiers sources de cet audit

- `app/Traits/OrderTrait.php` — `autoAssignOrder()` (L16-84), `nearByDeliveryman()` (L126-182, bidding uniquement)
- `app/Http/Controllers/OrderController.php` — `store()` (L~150-267), `autoAssignCancelOrder()` (L269-283), `assignOrder()` (L1274-1290)
- `app/Http/Controllers/API/PaymentController.php` — `paymentSave()` (L28-157), `callback()` (paytr, L~370-407)
- `app/Console/Commands/OrderAutoCancelCommand.php` — job planifié `order:autocancel`
- `app/Console/Kernel.php` — planification
- `app/Helpers/helper.php` — `saveOrderHistory()` case `courier_assigned` (L~1164-1223)
- `routes/api.php`, `routes/web.php`
- `database/migrations/2022_06_02_065520_add_distance_to_app_settings.php`, `database/migrations/2024_07_25_123845_alter_orders_table.php`, `database/migrations/2014_10_12_000000_create_users_table.php`
- `resources/views/setting/order-setting.blade.php` (formulaire admin des réglages)

---

## 1. Point de départ de l'auto-assign — parcours exact

**FAIT : il existe 3 points d'entrée distincts qui peuvent appeler `autoAssignOrder()`. Pas un système "unique".**

### Point d'entrée A — `order-save` (commande créée directement en statut `create`, ex. cash)

```
POST /api/order-save
FILE    routes/api.php:131
METHOD  Controllers\OrderController::store()
```

1. `Order::updateOrCreate(...)` (L189) — sauvegarde la commande.
2. Pour `api/*`, si `payment_type` ∈ `['online','wallet']` → `status` forcé à `pending` (L184-188). Sinon (`cash`) → `status` = ce que le client a envoyé, peut être `create` directement.
3. `if ($result->status === 'create')` (L247) :
   - si `bid_type === 1` → `nearByDeliveryman()` (bidding, hors auto-assign standard)
   - sinon → `if ($app_setting && $app_setting->auto_assign == 1) { $this->autoAssignOrder($result, $request->all()); }` (L253-254)

CONDITION déclenchante : `order.status == 'create'` ET `app_setting.auto_assign == 1` ET `order.bid_type != 1`.
DB FIELDS lus : `orders.status`, `orders.bid_type`, `app_settings.auto_assign`.

### Point d'entrée B — `payment-save` (paiement `wallet` ou `online` confirmé)

```
POST /api/payment-save
FILE    routes/api.php:150
METHOD  API\PaymentController::paymentSave()
```

1. `Payment::updateOrCreate(...)` + calcul commission (hors périmètre de cet audit, voir `VELOXI_TECHNICAL_AUDITS.md`).
2. `DB::commit()`.
3. `$order->payment_id = $result->id; $order->save();` (L115-117).
4. `$isWalletPaid = payment_type=='wallet' && payment_status=='paid'` / `$isOnlinePaid = is_online==true && payment_status=='paid'` (L119-120).
5. Si l'un des deux est vrai : `$order->status = 'create'; $order->save();` puis (L128-131) `if ($app_setting && $app_setting->auto_assign == 1) { $this->autoAssignOrder($order); }`.

CONDITION déclenchante : (`payment_type=='wallet'` OU `is_online==true`) ET `payment_status=='paid'` ET `app_setting.auto_assign == 1`.
DB FIELDS lus : `payments.payment_type`, `payments.payment_status`, `app_settings.auto_assign`.

### Point d'entrée C — `paytr-callback` (webhook passerelle PayTR)

```
POST /api/paytr-callback
FILE    routes/api.php:32
METHOD  API\PaymentController::callback()
```

Même schéma : `order->update(['status'=>'create'])` puis `if ($app_setting->auto_assign == 1) { $this->autoAssignOrder($order); }` (L~402-405).

### Réponses aux questions posées

- **L'auto-assign est-il réellement appelé après le order-save actuel ?** Oui pour le cas `cash` avec `status` envoyé directement à `create` par le client (point A). Pour `online`/`wallet`, `order-save` force `status=pending` — l'auto-assign n'est PAS appelé à cette étape-là, il l'est plus tard via `payment-save` (point B) ou `paytr-callback` (point C).
- **Avant ou après paiement ?** Cash : avant tout paiement réel (paiement à la livraison). Online/Wallet : après confirmation du paiement (`payment_status=='paid'`).
- **Synchrone ou job/queue ?** 100% synchrone, dans la requête HTTP elle-même. Aucun `dispatch()`, aucune `Job`, aucune queue trouvée dans tout le flux.
- **Déclenché une seule fois ou plusieurs fois ?** Selon le canal de paiement, un seul des 3 points d'entrée s'exécute par commande (cash → A ; online normal → B ; online via PayTR webhook → B et/ou C selon la configuration de la passerelle — non vérifié plus loin, hors périmètre). Il existe aussi un **4ᵉ déclencheur manuel** : `POST /api/order-auto-assign` → `autoAssignCancelOrder()` (`OrderController.php:269-283`), qui rappelle `autoAssignOrder()` à la demande (ex. après qu'un livreur refuse une course, avec `cancelled_delivery_man_ids`).
- **Existe-t-il plusieurs systèmes d'assignation dans le projet ?** Oui, deux mécanismes distincts et non interchangeables :
  1. `OrderTrait::autoAssignOrder()` — flux standard, assignation directe et silencieuse au premier livreur éligible.
  2. `OrderTrait::nearByDeliveryman()` — flux **bidding uniquement** (`bid_type===1`), notifie tous les livreurs proches, ne fait AUCUNE assignation lui-même (attend qu'un livreur poste un bid).

---

## 2. Conditions d'éligibilité livreur (`autoAssignOrder`, `OrderTrait.php` L16-42)

| CONDITION | DB FIELD | EXPECTED VALUE | WHERE CHECKED | ELIMINATORY |
|---|---|---|---|---|
| Type de compte | `users.user_type` | `'delivery_man'` | L30 `->where('user_type','delivery_man')` | YES |
| Statut compte actif | `users.status` | `1` | L29 `->where('status', 1)` | YES |
| Ville | `users.city_id` | `== order.city_id` | L28 `->where('city_id', $order_data->city_id)` | YES |
| Email vérifié | `users.email_verified_at` | `NOT NULL` | L33 | YES |
| OTP vérifié | `users.otp_verify_at` | `NOT NULL` | L34 | YES |
| Documents vérifiés | `users.document_verified_at` | `NOT NULL` | L35 | YES |
| Véhicule (si commande en exige un) | `users.vehicle_id` | `== order.vehicle_id` | L36-38, uniquement si `$order_data->vehicle_id` est renseigné | YES (conditionnel) |
| Distance au pickup | calculée (`latitude`/`longitude`) | `<= app_setting.distance` | L27, L31 `having('distance','<=',$radius)` | YES |
| Exclusion livreurs déjà refusés | `users.id` | `NOT IN cancelled_delivery_man_ids` | L40-42 | YES (si présent en requête) |
| Charge active (≤ 2) | `orders.delivery_man_id` + `orders.status` | `count(actifs) <= 2` | L52-57, **après** la requête SQL, en boucle PHP | YES (par candidat) |

### Conditions PAS vérifiées (absentes du code, malgré ce qu'on pourrait attendre)

- **Online/disponibilité en temps réel** : AUCUN champ `is_online`/`available` n'existe nulle part dans le projet (recherche exhaustive sur `app/` et les migrations — zéro résultat pertinent). `users.status=1` est un flag de compte actif/bloqué (généraliste, mis à `1` par défaut à la création), **pas** un toggle "en service maintenant".
- **Fraîcheur de la position GPS** : aucune vérification, voir section 3.
- **Rating / note du livreur** : non vérifié.
- **Wallet du livreur** : non vérifié (le wallet n'intervient que côté paiement client).
- **Dernière activité (`last_actived_at`)** : colonne existante sur `users` (migration `2024_03_22_103006_add_app_verison_in_users_table.php`) mais **jamais lue** dans `autoAssignOrder()`.
- **Document model** (`use App\Models\Document;` importé en L7 de `OrderTrait.php`) : **jamais utilisé** dans le fichier — seul `users.document_verified_at` (un timestamp global) est vérifié, pas une validation document par document via le modèle `Document`.

---

## 3. Calcul de distance

```
FILE     app/Traits/OrderTrait.php
METHOD   autoAssignOrder() L18-19, L27
```

- **Coordonnées pickup** : `$order_data->pickup_point['latitude']` / `['longitude']` — JSON stocké sur la commande au moment de sa création, jamais recalculé.
- **Coordonnées livreur** : `users.latitude` / `users.longitude` — colonnes brutes sur la table `users`, mises à jour on ne sait où dans ce fichier précis (probablement par un endpoint séparé côté app livreur, non audité ici).
- **Formule** : Haversine standard (`acos(cos(rad(lat1))*cos(rad(lat2))*cos(rad(lon2-lon1))+sin(rad(lat1))*sin(rad(lat2))) * R`), en SQL brut (`selectRaw`).
- **Unité** : `R = 6371` (km) par défaut, `3956` (miles) si `app_setting.distance_unit == 'mile'` (`convertUnitvalue()`, `helper.php:695-705`).
- **Rayon maximal** : `app_setting.distance`, lu ligne 24 : `$radius = $app_setting->distance ?? 50;`.
  **⚠️ Ce `?? 50` ne se déclenche JAMAIS en pratique** — voir BLOCKER en section 12 : la colonne `app_settings.distance` a un `default('0')` en DB (migration `2022_06_02_065520_add_distance_to_app_settings.php:19`), donc si l'admin n'a jamais explicitement enregistré le formulaire de réglages (`resources/views/setting/order-setting.blade.php`), `$app_setting->distance` vaut `0` (pas `null`), et `0 ?? 50 = 0` (le fallback ne s'applique qu'à `null`/absence de ligne, pas à `0`).
- **Distance route ou vol d'oiseau ?** Vol d'oiseau (Haversine pure), aucun appel à une API de routage.
- **Arrondis** : aucun arrondi explicite, valeur `double` brute comparée dans le `HAVING`.

### Fraîcheur des coordonnées livreur — RÉPONSE EXPLICITE

**Un livreur avec une position vieille de plusieurs heures/jours PEUT être considéré comme "proche" et candidat.** Aucune vérification de fraîcheur n'existe dans `autoAssignOrder()`. La colonne `users.last_location_update_at` (migration `2024_03_22_103006_add_app_verison_in_users_table.php:18`, `dateTime nullable`) **existe dans le schéma mais n'est lue nulle part dans `OrderTrait.php`**. Recherche exhaustive `updated_at` / `last_location_update` / `last_seen` / `heartbeat` dans le fichier : aucune occurrence liée au calcul de distance.

---

## 4. Comment le livreur est choisi — pseudo-code fidèle au code réel

```
eligibleQuery = User
    .select(id, distance_haversine(pickup, user.lat/lng))
    .where(city_id == order.city_id)
    .where(status == 1)
    .where(user_type == 'delivery_man')
    .having(distance <= app_setting.distance)   // == 0 par défaut si jamais configuré, voir §12
    .where(email_verified_at != null)
    .where(otp_verify_at != null)
    .where(document_verified_at != null)
    .when(order.vehicle_id, where(vehicle_id == order.vehicle_id))
    .whereNotIn(id, cancelled_delivery_man_ids)  // si fourni en requête
    .orderBy(distance, ASC)                       // <-- LE PLUS PROCHE D'ABORD

candidates = eligibleQuery.get()

for candidate in candidates:                       // dans l'ordre "plus proche" -> "plus loin"
    activeCount = Order.where(delivery_man_id == candidate.id)
                        .whereNotIn(status, ['create','cancelled','draft','completed'])
                        .count()
    if activeCount <= 2:
        selectedDriver = candidate                 // PREMIER candidat qui passe le test = GAGNANT
        assign(order, selectedDriver)
        return

// aucun candidat n'a passé le test de charge
order.status = 'create'
order.delivery_man_id = null
```

**Le classement est un pur "nearest-first" (ORDER BY distance ASC), le premier candidat sous la limite de charge gagne.** Ce n'est **PAS** aléatoire (`random()` n'existe nulle part dans cette fonction), ce n'est **PAS** un round-robin, ce n'est **PAS** basé sur un rating. Simplement : le livreur le plus proche géographiquement, à condition d'avoir ≤ 2 commandes actives.

---

## 5. Charge maximale

```
FILE      app/Traits/OrderTrait.php
CONDITION L53-57 : $orderCount = Order::where('delivery_man_id', X)->whereNotIn('status', ['create','cancelled','draft','completed'])->count(); if ($orderCount <= 2) { assign }
```

- **Statuts considérés "actifs"** (comptent dans la limite) : **tout sauf** `create`, `cancelled`, `draft`, `completed`. Concrètement, cela inclut `pending`, `courier_assigned`, et tout statut ultérieur du cycle de vie (pickup/en cours/etc.) — non-exhaustif dans le code (la colonne `orders.status` est un simple `string`, pas un enum contraint en DB).
- **`activeOrders <= 2` signifie-t-il qu'un livreur peut recevoir une 3ᵉ commande ?** OUI. Un livreur avec 0, 1 ou 2 commandes actives passe le test (`<=2`) et peut en recevoir une nouvelle — donc un livreur peut légitimement se retrouver avec **3 commandes actives simultanées** (2 existantes + celle qu'on vient de lui assigner). Ce n'est pas une limite "max 2 commandes", c'est une limite "max 2 commandes déjà actives **avant** d'en accepter une nouvelle".
- **Après atteinte de la limite** : ce candidat est simplement ignoré (`continue` implicite de la boucle `foreach`), le candidat suivant (plus loin) est testé. Si tous les candidats éligibles dépassent la limite, la commande retombe en section 6.

---

## 6. Que se passe-t-il si personne n'est éligible ?

```
FILE    app/Traits/OrderTrait.php L75-83
```

```php
$order_data->fill([
    'status' => 'create',
    'auto_assign' => 0,
    'cancelled_delivery_man_ids' => data_get($request_data, 'cancelled_delivery_man_ids'),
    'delivery_man_id' => null,
])->update();
```

- **Reste simplement en `create`** : OUI, exactement ce que l'utilisateur observe (`Delivery Man = aucun`, `Assign Date = aucun` puisque `assign_datetime` n'est écrit que dans le cas `courier_assigned`, voir section 9).
- **Nouvelle tentative automatique ?** NON, aucune (recherche exhaustive du code, aucun retry programmé).
- **Cron/queue/scheduler dédié à ré-essayer l'assignation ?** NON. Le seul job planifié pertinent est `order:autocancel` (`app/Console/Commands/OrderAutoCancelCommand.php`, exécuté toutes les 5 min via `Kernel.php:22`) — **mais il ne ré-essaie JAMAIS l'assignation** : il **annule** (passe `status='cancelled'`) les commandes encore en `create` dont `pickup_point.end_time` est dépassé de moins de 30 minutes (comparaison `< now()+30min`). C'est un filet d'annulation, pas un filet d'assignation.
- **Admin doit assigner manuellement ?** Oui, c'est le seul mécanisme de récupération observé : l'admin (back-office) ou le livreur lui-même via `POST /api/assign-order-update` (`OrderController::assignOrder()`, L1274-1290) peut réclamer manuellement une commande `create`.
- **Tous les livreurs reçoivent-ils la course ?** NON dans ce flux (`autoAssignOrder`). C'est le comportement de `nearByDeliveryman()` (bidding), un mécanisme séparé, non applicable ici.
- **Notification plus tard ?** Aucune notification n'est envoyée quand `autoAssignOrder()` échoue à trouver un candidat — la fonction se termine silencieusement.
- **Rien du tout ?** C'est essentiellement ça : la commande reste `create` indéfiniment jusqu'à intervention manuelle (assign) ou expiration (annulation via `order:autocancel`).

---

## 7. Concurrence / double assignation

Recherche exhaustive dans tout le flux (`autoAssignOrder`, `assignOrder`, `paymentSave`, `store`) : **aucune occurrence** de `lockForUpdate`, `DB::transaction` autour de l'assignation, `sharedLock`, contrainte `unique` sur `orders.delivery_man_id`, ou recheck atomique de statut.

### Scénario A — deux commandes créées quasi simultanément, même livreur candidat

`autoAssignOrder()` fait : `SELECT candidats` → boucle PHP → `SELECT COUNT(*) commandes actives du candidat` → `UPDATE order SET delivery_man_id=X`. Si deux requêtes HTTP exécutent cette séquence en parallèle pour le même livreur au même instant, les deux `COUNT()` peuvent lire le même état (ex. 2 commandes actives) **avant** que l'un des deux `UPDATE` ne s'exécute. Les deux passent le test `<=2` et assignent — le livreur se retrouve avec 4 commandes actives au lieu de la limite théorique de 3.

### Scénario B — `assignOrder()` (réclamation manuelle, L1274-1290)

```php
if ($order->status === 'create') {
    $order->status = 'courier_assigned';
    $order->delivery_man_id = auth()->id();
    $order->save();
}
```
Classique **check-then-act non atomique**. Deux livreurs appelant `POST /api/assign-order-update` sur la même commande au même instant peuvent tous deux lire `status === 'create'` avant que le premier `save()` ne s'exécute. Le second `save()` écrase alors silencieusement le premier (`delivery_man_id` du 2ᵉ livreur gagne, sans erreur ni conflit signalé) — les deux livreurs pensent avoir la course.

### Réponse

**Une commande peut-elle théoriquement être attribuée deux fois ?** OUI (scénario B, via `assign-order-update`, écrasement silencieux).
**Un livreur peut-il dépasser sa capacité à cause de deux assignations simultanées ?** OUI (scénario A, `autoAssignOrder`, race sur le `COUNT()`).

**Verdict : UNSAFE**, avec preuve : absence totale de `DB::transaction`/`lockForUpdate`/contrainte unique sur les 3 méthodes d'assignation (`autoAssignOrder`, `assignOrder`, et le bloc `courier_assigned` de `helper.php`).

---

## 8. Équité entre livreurs

Recherche exhaustive (`last_assigned_at`, `assignment count`, `daily order count`, `rotation`, `fairness`, `round_robin`, `idle time`) dans `app/` et les migrations : **zéro résultat**.

**NONE.** Le classement est strictement `ORDER BY distance ASC` (section 4). Rien dans le code n'empêche qu'un même livreur très bien placé géographiquement (proche du centre d'une zone à forte densité de pickups) reçoive systématiquement toutes les commandes de cette zone tant qu'il reste sous la limite de charge (≤2 actives).

---

## 9. Cas réel : commandes récentes non assignées — checklist de diagnostic

À vérifier soi-même (lecture DB seule, aucune modification) :

**CHECK 1 — Auto-assign est-il activé globalement ?**
DB field à regarder : `app_settings.auto_assign`
Valeur attendue : `1`
Si `0` ou `null` → `autoAssignOrder()` n'est **jamais appelé**, quel que soit le canal de paiement. C'est la cause la plus probable si TOUTES les commandes récentes restent en `create`.

**CHECK 2 — Le rayon de recherche est-il configuré ?**
DB field à regarder : `app_settings.distance` et `app_settings.distance_unit`
Valeur attendue : `distance > 0` (ex. `5`, `10`...)
Si `distance == 0` (valeur par défaut en DB si le formulaire de réglages n'a jamais été explicitement sauvegardé) → **quasiment aucun livreur ne peut jamais matcher** (`having distance <= 0` exige une coïncidence quasi parfaite de coordonnées). Voir BLOCKER §12.

**CHECK 3 — Le livreur a-t-il les 3 vérifications de compte ?**
DB fields à regarder : `users.email_verified_at`, `users.otp_verify_at`, `users.document_verified_at` (pour les livreurs de la ville concernée)
Valeur attendue : les 3 `NOT NULL`
Si un seul est `NULL` → le livreur est totalement exclu de la requête, même s'il apparaît "en ligne" dans le back-office (Delivery Man Location).

**CHECK 4 — Le livreur est-il dans la bonne ville ?**
DB field à regarder : `users.city_id` vs `orders.city_id`
Valeur attendue : identiques
Une correspondance approximative (zone/quartier) ne suffit pas — c'est une égalité stricte sur `city_id`.

**CHECK 5 — Le livreur est-il réellement dans le rayon (et sa position est-elle à jour) ?**
DB fields à regarder : `users.latitude`, `users.longitude`, comparés à `orders.pickup_point->latitude/longitude`
Point d'attention : **aucune fraîcheur n'est vérifiée** — une position vieille de plusieurs jours compte comme valide. Si le livreur n'a pas ouvert l'app récemment, sa position en DB peut être obsolète mais sera quand même utilisée.

**CHECK 6 — Compatibilité véhicule**
DB fields à regarder : `orders.vehicle_id` vs `users.vehicle_id`
Si `orders.vehicle_id` est renseigné et qu'aucun livreur éligible n'a exactement ce `vehicle_id` → exclusion de tous les autres, même s'ils seraient physiquement capables de livrer.

**CHECK 7 — Charge déjà maximale**
DB field à regarder : `orders.delivery_man_id` + `orders.status` (commandes existantes du/des livreur(s) candidats)
Valeur attendue : `<= 2` commandes dans un statut ≠ `create`/`cancelled`/`draft`/`completed`
Si tous les candidats proches ont déjà 3+ commandes actives → tous ignorés.

**CHECK 8 — `status` du compte livreur**
DB field à regarder : `users.status`
Valeur attendue : `1`
Un compte suspendu/désactivé (`status != 1`) est exclu même s'il a des coordonnées GPS récentes.

**CHECK 9 — Exclusions précédentes**
DB field à regarder : `orders.cancelled_delivery_man_ids` (colonne JSON sur la commande, alimentée par un précédent essai raté/refusé)
Si un livreur a déjà refusé/été retiré de cette commande, il est explicitement exclu des tentatives suivantes (y compris via le retry manuel `order-auto-assign`).

**CHECK 10 — `bid_type` de la commande**
DB field à regarder : `orders.bid_type`
Si `== 1` → `autoAssignOrder()` n'est **jamais** appelé pour cette commande (elle suit le flux bidding, `nearByDeliveryman()`, complètement différent).

---

## 10. Comparaison avec la cible potentielle

| Élément cible | État | Justification |
|---|---|---|
| Livreurs ONLINE + APPROUVÉS | **PARTIAL** | "Approuvés" existe (`email_verified_at`/`otp_verify_at`/`document_verified_at` + `status=1`). "ONLINE" (disponibilité temps réel) **n'existe pas du tout** dans le schéma actuel. |
| Position GPS suffisamment récente | **MISSING** | `last_location_update_at` existe en colonne mais n'est jamais lu dans `autoAssignOrder()`. |
| Dans le rayon autorisé | **CURRENTLY EXISTS** (avec un bug de configuration par défaut, §12) | `having distance <= app_setting.distance`. |
| Capacité disponible | **CURRENTLY EXISTS** | Règle `activeOrders <= 2`, mais non atomique (§7). |
| Compatibilité véhicule si nécessaire | **CURRENTLY EXISTS** | `when($vehicle, ...)`, condition stricte sur égalité `vehicle_id`. |
| Classement principalement par distance | **CURRENTLY EXISTS** | `ORDER BY distance ASC`. |
| Critère d'équité entre candidats proches | **MISSING** | Aucun mécanisme, voir §8. |
| Assignation atomique | **MISSING** | Aucune transaction/lock, voir §7. |
| Notification | **PARTIAL** | `saveOrderHistory()` envoie Email + SMS + (probablement) push au client et au livreur assigné à l'`courier_assigned`. Rien n'est envoyé en cas d'échec d'assignation (personne dispo). |
| Si personne disponible : retry contrôlé | **MISSING** | Le seul filet est `order:autocancel` (annulation après délai), pas un retry d'assignation. Un retry existe mais est **manuel uniquement** (`order-auto-assign`, déclenché côté client/app, pas automatique). |

---

## 11. Proposer V2 — sans coder

### MUST HAVE avant lancement

1. **Corriger le bug de configuration `distance=0` par défaut** (§12, BLOCKER) — soit forcer une valeur par défaut non nulle en DB/seed, soit distinguer explicitement "non configuré" (`null`) de "0 km volontaire" dans le code (`$app_setting->distance ?? 50` ne fonctionne que si la colonne peut être `null`).
2. **Ajouter un concept réel de disponibilité** (`is_online` ou équivalent, avec toggle explicite côté app livreur) — condition éliminatoire dans la requête.
3. **Vérifier la fraîcheur GPS** (`last_location_update_at` déjà en DB) — exclure ou déprioriser les positions trop anciennes (ex. > 5-10 min pour un modèle 10-25 min de livraison).
4. **Rendre l'assignation atomique** — `DB::transaction()` + `lockForUpdate()` sur la ligne candidate (livreur) et/ou recheck du statut de la commande juste avant l'`UPDATE`, pour éliminer les races des §7.
5. **Retry automatique borné** en cas d'échec (ex. réessayer toutes les X minutes pendant Y minutes, en élargissant progressivement le rayon), avant de tomber dans `order:autocancel`.

### NICE TO HAVE après lancement

1. Mécanisme d'équité léger (ex. pénaliser dans le tri les livreurs ayant reçu une commande dans les N dernières minutes, sans les exclure).
2. Extension progressive du rayon (4-5 km → 7 km) si aucun candidat trouvé au rayon initial, avant de déclarer l'échec.
3. Notification explicite (admin ou client) en cas d'échec total d'assignation, plutôt que le silence actuel.
4. Historisation dédiée des tentatives d'auto-assign ratées (aujourd'hui : rien n'est loggé si la boucle ne trouve personne, hors l'état final de la commande).

### Pseudo-code V2 (simple, non sur-engineeré)

```
candidates = User.where(user_type=='delivery_man', status==1,
                        is_online==true,                         // NOUVEAU
                        city_id==order.city_id,
                        email_verified_at!=null, otp_verify_at!=null, document_verified_at!=null,
                        last_location_update_at >= now()-10min,   // NOUVEAU
                        distance <= radius)
             .when(order.vehicle_id, vehicle_id==order.vehicle_id)
             .whereNotIn(id, cancelled_delivery_man_ids)

candidates = candidates.filter(activeOrders(candidate) <= MAX_ACTIVE)   // recheck DANS la transaction
candidates = candidates.sort(by: [distance ASC, last_assigned_at ASC])  // NOUVEAU : tie-break équité

DB::transaction {
    lockForUpdate(selected_order)
    if order.status != 'create': abort   // recheck atomique
    for candidate in candidates:
        lockForUpdate(candidate.active_orders_count)
        if count <= MAX_ACTIVE:
            assign(order, candidate)
            candidate.last_assigned_at = now()
            commit; notify; return
}

if no candidate assigned:
    if radius < MAX_RADIUS: retry with radius += step   // NOUVEAU, borné
    else: leave status=create, log failure, let order:autocancel handle expiry
```

---

## 12. Risques (uniquement avec preuves du code)

### BLOCKER

**B1 — `app_settings.distance` par défaut à `0` neutralise le fallback `?? 50` et peut bloquer TOUT auto-assign.**
- Problème : `OrderTrait.php:24` : `$radius = $app_setting->distance ?? 50;`. La colonne DB a `default('0')` (migration `2022_06_02_065520_add_distance_to_app_settings.php:19`), donc si le formulaire admin (`order-setting.blade.php`) n'a jamais été explicitement enregistré, `$app_setting->distance` vaut `0`, pas `null` → le fallback `?? 50` ne se déclenche pas → `radius = 0`.
- Conséquence utilisateur : quasiment aucun livreur ne peut jamais être trouvé (`having distance <= 0`), toutes les commandes en `cash`/`wallet`/`online` avec `auto_assign=1` restent en `create` indéfiniment.
- Scénario de reproduction : `SELECT auto_assign, distance, distance_unit FROM app_settings;` — si `distance = 0` ou `NULL` alors que `auto_assign = 1`, le bug est actif.
- Correction conceptuelle minimale : traiter `distance <= 0` comme "non configuré" explicitement dans le code (`$radius = ($app_setting->distance ?? 0) > 0 ? $app_setting->distance : 50;`), ou imposer une valeur par défaut > 0 en DB/formulaire.

### HIGH

**H1 — Assignation non atomique → double assignation / dépassement de capacité possible.**
- Problème : aucune transaction ni verrou dans `autoAssignOrder()` ni `assignOrder()` (§7).
- Conséquence utilisateur : un livreur peut recevoir plus de commandes que la limite prévue (§5) sous charge concurrente (plusieurs commandes créées en même temps) ; deux livreurs peuvent croire avoir la même commande via `assign-order-update`.
- Scénario de reproduction : envoyer deux requêtes `POST /api/assign-order-update` quasi simultanées (même `order_id`, deux comptes livreurs différents authentifiés) — observer que la 2ᵉ écrase silencieusement `delivery_man_id` sans erreur pour le 1ᵉʳ.
- Correction conceptuelle minimale : `DB::transaction` + `lockForUpdate` sur la commande, recheck du statut juste avant l'`UPDATE`.

**H2 — Aucune vérification de fraîcheur GPS.**
- Problème : `users.last_location_update_at` existe en DB mais n'est jamais lu par `autoAssignOrder()` (§3).
- Conséquence utilisateur : un livreur ayant quitté l'app depuis des heures/jours peut être sélectionné comme "le plus proche", générant une commande jamais honorée (client attend, personne ne vient), avant de retomber sur le manuel ou l'annulation à 30 min.
- Scénario de reproduction : `SELECT id, latitude, longitude, last_location_update_at FROM users WHERE user_type='delivery_man' AND status=1;` — identifier un livreur avec des coordonnées proches d'un pickup mais `last_location_update_at` vieux de plusieurs heures.
- Correction conceptuelle minimale : ajouter une condition `last_location_update_at >= now() - X minutes` dans la requête d'éligibilité.

**H3 — Pas de concept "online" réel — un livreur "visible sur la carte" n'est pas nécessairement disponible.**
- Problème confirmé dans le contexte de l'utilisateur : "plusieurs livreurs ont des coordonnées visibles... cela ne prouve pas qu'ils sont éligibles/online" — exact, le code ne distingue pas "coordonnées connues" de "disponible maintenant".
- Conséquence utilisateur : un livreur hors service (déconnecté, en pause, fin de journée) mais dont le compte reste `status=1` et les coordonnées en DB reste un candidat valide.
- Scénario de reproduction : consulter la table `users` pour un livreur connu comme actuellement hors service — vérifier que `status=1`, `email_verified_at`/`otp_verify_at`/`document_verified_at` non nuls → il apparaîtrait comme candidat.
- Correction conceptuelle minimale : introduire un champ de disponibilité explicite avec toggle actif côté app livreur.

### MEDIUM

**M1 — Aucune équité entre livreurs (§8)** : un livreur très bien placé peut capter systématiquement toutes les commandes d'une zone tant qu'il reste sous la limite de charge. Conséquence : distribution inégale des revenus entre livreurs indépendants, sans mécanisme de correction.

**M2 — Aucun retry automatique (§6)** : une commande sans candidat au moment T reste bloquée jusqu'à action manuelle ou expiration/annulation 30 min avant `pickup_point.end_time` — pas de nouvelle tentative si un livreur devient éligible entre-temps (ex. se reconnecte, termine une course).

### LOW

**L1 — Import `Document` inutilisé** (`OrderTrait.php:7`) — laisse penser qu'une vérification document-par-document existe, alors que seule `users.document_verified_at` (timestamp global) est vérifiée. Risque de confusion pour un futur développeur, pas de conséquence fonctionnelle actuelle.

**L2 — `orders.status` est un `string` libre (pas d'enum DB)** — la liste des statuts "actifs" dans `whereNotIn(['create','cancelled','draft','completed'])` (§5) dépend d'une conviction implicite sur toutes les valeurs possibles de `status` ailleurs dans le code ; une faute de frappe future sur un nouveau statut ne serait pas détectée par la DB.

---

## 13. Sortie terminal (résumé)

Voir résumé fourni en fin de conversation.

---

**Rappel** : ce document est un audit READ-ONLY. Aucune des observations ci-dessus n'a été corrigée. Toute correction proposée en §11/§12 doit faire l'objet d'une décision et d'une implémentation séparées, hors périmètre de cet audit.

---
---

# Véloxi — Audit : Cycle de vie des statuts `orders.status`

Statut : **READ-ONLY**. Aucun fichier de code métier modifié. Aucune donnée DB modifiée. Aucun accès production.

Périmètre : comprendre le cycle de vie réel de `orders.status`, pour évaluer si la règle actuelle de "commande active du livreur" dans `autoAssignOrder()` (`whereNotIn('status', ['create','cancelled','draft','completed'])`) est correcte, ou si elle bloque à tort des livreurs ayant de vieilles commandes restées `courier_assigned`/`courier_arrived`/`active` pendant des semaines/mois.

**Recherche Flutter** : ce dépôt (`~/Documents/Veloxi/backup/ftp`) ne contient **aucun code source Flutter/Dart** (`find -iname pubspec.yaml` → aucun résultat ; le seul autre dossier, `veloxi_new/`, est une copie du même backend Laravel, pas l'app mobile). Cet audit ne peut donc tracer que ce que le **backend Laravel** fait réellement : ce qu'il accepte en entrée, ce qu'il déclenche en sortie, et ce que ses propres vues admin (Blade) déclenchent. Le détail de "quel écran Flutter envoie quel statut" n'est pas vérifiable depuis ce dépôt — noté explicitement partout où c'est pertinent ci-dessous.

---

## 1. Recherche exhaustive des valeurs de `orders.status`

```
FILE   database/migrations/2022_01_13_074756_create_orders_table.php:32
```
`status` est une colonne `string` libre, **sans enum DB, sans contrainte CHECK**. N'importe quelle chaîne peut y être écrite.

```
FILE   app/Http/Requests/OrderRequest.php
```
Aucune règle de validation ne contraint les valeurs acceptées pour `status`, ni dans `store()` (order-save) ni dans `update()` (order-update/{id}).

**Valeurs réellement utilisées, confirmées par le code** (recoupement de `app/Helpers/helper.php::saveOrderHistory()` switch, `OrderController::update()` L390-399, `API/OrderController::getList()` L106-147, requêtes admin) :

`draft`, `pending`, `create`, `courier_assigned`, `active`, `courier_picked_up`, `courier_departed`, `courier_arrived`, `delayed`, `reschedule`, `completed`, `cancelled`, `failed`.

**Faux positifs écartés** (trouvés par grep large mais non liés à `orders.status`) :
- `'requested'` → appartient exclusivement à `WithdrawRequest.status` (demandes de retrait de solde livreur), aucun rapport avec les commandes.
- `courier_auto_assign_cancelled`, `courier_transfer`, `payment_status_message`, `bid_placed`, `reject_bid`, `deliveryman_reject_bid`, `bid_accept`, `return` → ce sont des **`history_type` d'événements** journalisés dans `order_histories` (déclenchent notification/email/SMS), **pas des valeurs de `orders.status`** elles-mêmes. Certains (`courier_transfer`) sont déclenchés en même temps qu'un `status` réel (`courier_assigned`), d'autres (`bid_placed`, `return`) ne changent jamais `orders.status` du tout.

---

## 2. Table des statuts

| Statut | Signification | Déclenché par | Statut précédent attendu | Statut suivant attendu | Terminal | Doit compter comme "course active du livreur" |
|---|---|---|---|---|---|---|
| `draft` | Commande enregistrée mais non soumise (brouillon client, pas encore visible des livreurs) | Client (via `order-save` avec `status` envoyé explicitement à `draft`) | — (état initial) | `pending` ou `create` | NO | **NO** — aucun livreur n'est encore concerné |
| `pending` | Paiement online/wallet en attente de confirmation ; commande invisible côté client (`Order::scopeMyOrder()` l'exclut explicitement, `Order.php:135`) | Backend (`OrderController::store()` force ce statut pour `payment_type` ∈ `online`/`wallet`) | `draft` ou création directe | `create` (paiement confirmé) ou `cancelled` (paiement échoué) | NO | **NO** — pas encore de livreur possible, `bid_type`/`autoAssignOrder` non déclenchés à ce stade |
| `create` | Commande active, en attente d'un livreur (recherche manuelle ou auto-assign) | Backend (après confirmation paiement) ou Client directement (`cash`) | `pending`/`draft`/direct | `courier_assigned` (assignation) ou `cancelled` (timeout/annulation) | NO | **NO** — explicitement exclu par `autoAssignOrder()`, et à raison : pas encore de livreur, rien à compter |
| `courier_assigned` | Un livreur a été assigné (auto ou manuel), doit encore démarrer la course | `autoAssignOrder()` (backend) ou `assignOrder()`/`saveOrderHistory` (livreur réclame) | `create` | `active`/`courier_picked_up`/`courier_departed` (selon la convention app) | NO | **YES** — le livreur a la charge de la commande |
| `active` | La course a démarré côté livreur (interprétation déduite du message `message.order_active`, aucune autre précision dans ce dépôt backend) | Driver (déduit — `update()` accepte tout `status` posté, aucune preuve directe côté Flutter dans ce dépôt) | `courier_assigned` | `courier_picked_up`/`courier_departed`/`courier_arrived` | NO | **YES** |
| `courier_picked_up` | Le livreur a récupéré le colis (envoi d'un code OTP de vérification pickup/livraison, `helper.php:1341-1377`) | Driver (déduit) | `active`/`courier_assigned` | `courier_departed`/`courier_arrived` | NO | **YES** |
| `courier_departed` | Le livreur a quitté le point de pickup, en route (aussi déclenché automatiquement par le backend pour les commandes `reschedule` du jour, voir §3) | Driver (déduit) OU Backend automatique (`API/OrderController::getList()` L74-79, effet de bord d'un `GET` avec `status=courier_departed`) | `courier_picked_up`/`active`/`reschedule` | `courier_arrived` | NO | **YES** |
| `courier_arrived` | Le livreur est arrivé au point de livraison | Driver (déduit) | `courier_departed` | `completed`/`failed` | NO | **YES** |
| `delayed` | Commande signalée en retard (raison stockée dans `orders.reason`) | Driver ou Admin (déduit, `update()` accepte tout statut) | n'importe quel statut intermédiaire | retour à un statut intermédiaire ou `cancelled`/`failed` | NO | **YES** (implicitement, via l'exclusion générique de `autoAssignOrder()`) |
| `reschedule` | Livraison reportée à une date ultérieure (`orders.rescheduledatetime`) | Driver (déduit, `OrderController.php:907` `$order->status = 'reschedule'`) | n'importe quel statut intermédiaire | `courier_departed` (automatiquement, le jour J, voir §3) | NO | **YES** (compte dans `autoAssignOrder()`, alors que la commande peut être en pause pour des jours) |
| `completed` | Livraison terminée avec succès (déclenche `walletTransactionCompleted()`, calcul gains, parrainage) | `OrderController::update()` (payload client, `$order->status=='completed'` check L372) | `courier_arrived` normalement | — (terminal) | **YES** | NO (explicitement exclu) |
| `cancelled` | Commande annulée (client, admin, timeout, échec paiement) | Client/Admin (`saveCancelOrder`, `cancelorderreturn`) ou Backend (`order:autocancel`, échec paiement) | n'importe quel statut non-terminal | — (terminal) | **YES** | NO (explicitement exclu) |
| `failed` | Livraison échouée définitivement (raison stockée) | Driver/Admin (déduit) | `courier_picked_up`/`courier_arrived`/etc. | — (probablement terminal, mais **pas exclu de `autoAssignOrder()`**) | Vraisemblablement OUI, mais **PAS traité comme terminal par le code** | **YES** (bug potentiel, voir §7) |

---

## 3. Workflow réel reconstitué (déduit du code, pas supposé)

```
draft ────────────────────┐
                           │
(direct cash)  create ◄───┴─── pending ◄── (order-save, online/wallet)
                 │                              │
                 │                        payment confirmé (payment-save / paytr-callback)
                 │                              │
                 └──────────────► create ◄──────┘
                                    │
                         autoAssignOrder() / assignOrder() / saveOrderHistory(courier_assigned)
                                    │
                                    ▼
                          courier_assigned
                                    │
                     ┌──────────────┼───────────────────────┐
                     ▼              ▼                        ▼
                  active   courier_picked_up            reschedule
                     │              │                        │
                     ▼              ▼                        │ (le jour J, via GET
              courier_picked_up  courier_departed             │  order-status=courier_departed,
                     │              │                         │  OrderController/API L74-79)
                     └──────►  courier_departed ◄──────────────┘
                                    │
                                    ▼
                             courier_arrived
                                    │
                        ┌───────────┼────────────┐
                        ▼           ▼             ▼
                   completed     failed        delayed
                   (terminal)  (pas terminal   (pas terminal
                                 dans le code)   dans le code)

cancelled : atteignable depuis PRATIQUEMENT N'IMPORTE QUEL statut non-terminal
            (order:autocancel sur 'create', saveCancelOrder() sans restriction de
             statut précédent, échec paiement sur 'pending')
```

**Point capital, confirmé dans le code** : cet enchaînement est une **convention d'usage côté app cliente**, PAS une machine à états appliquée par le backend. `OrderController::update()` (L361-436, route `order-update/{id}`) fait :

```php
$order->fill($request->all())->update();
```

**Aucune vérification que `status` actuel → nouveau `status` est une transition valide.** N'importe quel appelant authentifié peut faire passer une commande de `create` directement à `completed`, ou de `completed` retour à `active`, sans erreur, sans log d'anomalie. Le tableau `$allowedStatuses` (L390-399) ne sert qu'à décider si `saveOrderHistory()` (notifications) doit être appelée — **ce n'est pas une liste de transitions autorisées, c'est une liste de statuts qui déclenchent un email/SMS.**

---

## 4. Signification spécifique des statuts demandés

- **`active`** : la course a démarré côté livreur, entre l'assignation et le ramassage. Interprétation déduite du seul indice disponible dans ce dépôt (clé de traduction `message.order_active`, déclenchement d'email `order_active_mail`). Le détail exact de l'action Flutter qui pose ce statut n'est pas vérifiable ici (absence de code Flutter dans ce dépôt).
- **`courier_assigned`** : livreur assigné (auto ou manuel), n'a pas encore bougé. Confirmé : déclenche `assign_datetime = now()` (`helper.php:1178`), email+SMS au client ET au livreur.
- **`courier_arrived`** : le livreur est physiquement arrivé au point de livraison, juste avant la remise du colis. Déclenche un SMS avec lien de suivi au destinataire (`helper.php:1409-1483`).
- **`completed`** : livraison terminée. Seul statut qui déclenche `walletTransactionCompleted()` (gains figés/wallet crédité) et le programme de parrainage (`processReferral`). **Confirmé terminal** dans le sens métier (fin du cycle normal), mais **le code ne l'empêche pas techniquement d'être réécrit** (`update()` n'a aucune garde).
- **`cancelled`** : annulation, à n'importe quel stade. Déclenche `walletTransactionCancelled()` (`OrderController::update()` L375-377). Techniquement terminal dans l'usage, non verrouillé dans le code.
- **`pending`** : paiement online/wallet en cours de confirmation, commande invisible au client lui-même (exclue de `scopeMyOrder()`), pas encore de recherche de livreur.
- **`create`** : commande active, en recherche de livreur (manuelle ou auto). C'est l'état "en attente d'attribution".
- **`draft`** : brouillon, non soumis, hors du cycle livreur.

---

## 5. Mécanismes de sortie automatique pour commandes bloquées

Recherche exhaustive de tout `app/Console/Commands/*.php` (5 fichiers au total dans tout le projet) :

| Command | Signature | Cible | Action |
|---|---|---|---|
| `OrderAutoCancelCommand` | `order:autocancel`, planifié toutes les 5 min (`Kernel.php:22`) | `orders.status == 'create'` ET `pickup_point.end_time < now()+30min` | passe à `cancelled` |
| `AnonymizeInactiveUsersCommand` | `users:anonymize-inactive`, quotidien | Utilisateurs, pas commandes | hors sujet |
| `DatabaseBackupCommand` | `backup:database` | Base entière | hors sujet |
| `VeloxiCreateI18nBatch*` (x2) | i18n Flutter | Traductions | hors sujet |

**Aucun mécanisme, nulle part dans le projet (cron, scheduler, job, queue, commande artisan), ne traite les statuts `courier_assigned`, `courier_arrived`, `active`, `courier_picked_up`, `courier_departed`, `delayed`, `reschedule`, `failed`.** Le seul filet de sécurité existant (`order:autocancel`) est **strictement limité à `status == 'create'`**.

Réponse directe : **timeout NON, expiration NON, auto-cancel NON (sauf `create`), retry NON — pour tout statut après `courier_assigned`.**

---

## 6. Une vieille commande `courier_assigned`/`courier_arrived`/`active` de plusieurs jours/mois est-elle comptée comme active par l'auto-assign ?

**OUI, confirmé sans ambiguïté.**

```
FILE      app/Traits/OrderTrait.php L53-57
CONDITION whereNotIn('status', ['create', 'cancelled', 'draft', 'completed'])
```

Cette requête ne regarde **ni `updated_at`, ni `assign_datetime`, ni aucune notion d'âge**. Une commande créée il y a 8 mois, assignée à un livreur qui n'a plus jamais rouvert l'app, et restée en `courier_assigned` depuis, est comptée EXACTEMENT comme une commande `courier_assigned` d'il y a 30 secondes. Elle occupe une des 2 places de la limite de charge (`activeOrders <= 2`, voir audit auto-assign §5) **indéfiniment**, jusqu'à intervention manuelle (l'admin doit changer son statut à la main — aucune vue admin dédiée à ce nettoyage n'a été trouvée dans `resources/views/order/`).

**Conséquence directe et vérifiable** : un livreur ayant 2 (ou plus) vieilles commandes de test/abandonnées bloquées en `courier_assigned` ne pourra **plus jamais** recevoir de nouvelle commande via l'auto-assign, silencieusement, sans qu'aucune erreur ni log ne le signale.

---

## 7. Définition proposée de `isActiveOrderForDriver` — SANS CODER

Avant de proposer quoi que ce soit, les timestamps réellement disponibles sur `orders` ont été vérifiés (`app/Models/Order.php` `$fillable`, migration `2024_07_25_123845_alter_orders_table.php`) :

- `created_at` / `updated_at` — standard Eloquent, mis à jour à **chaque** `save()`/`update()` sur la ligne, y compris un changement de statut.
- `assign_datetime` — posé une seule fois à l'assignation (`courier_assigned`/`courier_transfer`), **jamais remis à jour** aux étapes suivantes (`active`, `courier_picked_up`, etc.) — donc ne reflète PAS "depuis quand le statut actuel est actif", seulement "depuis quand un livreur a été assigné, potentiellement il y a plusieurs statuts".
- Pas de colonne dédiée `picked_up_at`, `departed_at`, `arrived_at`, `delayed_at` — ces événements ne sont journalisés que dans `order_histories` (table séparée, avec son propre `created_at` par ligne).
- `rescheduledatetime` — existe, spécifique au statut `reschedule` uniquement.

**Conséquence pour la conception** : le seul signal de fraîcheur fiable et disponible pour N'IMPORTE QUEL statut, sans modification de schéma, est **`orders.updated_at`** (il bouge à chaque transition de statut, y compris celles qui n'ont pas de colonne dédiée) — ou, plus précisément, la date de la dernière ligne dans `order_histories` pour cette commande.

### Proposition conceptuelle

`isActiveOrderForDriver(order)` devrait être VRAI si, et seulement si :

1. `order.status` fait partie d'un ensemble **explicite et fini** de statuts "en cours de traitement par ce livreur" — proposition : `courier_assigned`, `active`, `courier_picked_up`, `courier_departed`, `courier_arrived` (exclure `reschedule` et `delayed` de ce cœur, voir point 3),

   **ET**

2. la commande n'est PAS restée dans ce statut au-delà d'une durée raisonnable — mesurée sur `orders.updated_at` (ou la dernière ligne `order_histories`), **PAS sur `assign_datetime`** (qui ne bouge plus après la 1ère assignation). Aucune durée n'est proposée arbitrairement ici — c'est une décision produit (ex. lié aux 10-25 min de livraison cible mentionnés dans l'audit auto-assign), pas une déduction du code existant.

3. **Cas particulier `reschedule`** : ce statut représente une pause volontaire et légitime, potentiellement longue (report à un jour précis, `rescheduledatetime`). Le compter comme "actif" en continu pénaliserait le livreur sans raison — mais NE PAS le compter du tout créerait un trou de capacité non suivi pendant l'attente. Décision à trancher séparément (hors périmètre "sans coder" de cet audit) : probablement à exclure du calcul de charge tant que `rescheduledatetime` n'est pas aujourd'hui, et à re-inclure automatiquement le jour J (cohérent avec le mécanisme déjà existant en §3 qui bascule `reschedule → courier_departed` ce jour-là).

4. **Cas `delayed`/`failed`** : ces deux statuts n'ont aujourd'hui **aucune transition de sortie codée** (ni retour à un statut actif, ni passage à un état terminal). Avant de décider s'ils comptent comme "actifs", il faut d'abord déterminer côté produit ce qu'ils signifient réellement en pratique (retard temporaire vs échec définitif) — recherche qui dépasse ce qui est observable depuis le seul backend Laravel dans ce dépôt.

**Je ne propose pas de durée arbitraire (30 min, 2h, etc.)** — conformément à la consigne, cela nécessite de connaître le comportement réel attendu du produit (temps de livraison cible 10-25 min mentionné dans l'audit précédent suggère qu'une commande `courier_assigned` non progressée depuis, disons, plusieurs heures est manifestement anormale — mais c'est une décision produit à valider, pas une déduction du code).

---

## 8. Séparation DATA / ALGORITHM / LIFECYCLE-CLEANUP

### DATA PROBLEM (commandes de test/anciennes n'ayant jamais terminé leur cycle normalement)

**PARTIEL, à vérifier soi-même** (lecture DB seule) :
```sql
SELECT id, status, delivery_man_id, assign_datetime, updated_at, created_at
FROM orders
WHERE status IN ('courier_assigned','courier_arrived','active','courier_picked_up','courier_departed')
ORDER BY updated_at ASC
LIMIT 50;
```
Si ces lignes montrent des `updated_at` vieux de plusieurs semaines/mois → confirme que d'anciennes commandes (test ou réelles jamais closes proprement) occupent silencieusement les places de capacité des livreurs concernés (`delivery_man_id`). C'est exactement le scénario décrit dans le contexte de la demande.

### ALGORITHM PROBLEM (confirmé dans le code, indépendamment des données)

**OUI, confirmé.** Même avec des données parfaitement propres, la conception actuelle a 2 défauts structurels :
1. `autoAssignOrder()` définit "actif" par **exclusion** (`whereNotIn(create,cancelled,draft,completed)`) plutôt que par **inclusion explicite** des statuts réellement "en cours de livraison" — cela inclut de facto `pending`, `delayed`, `reschedule`, et tout futur statut ajouté par erreur, sans revue.
2. Aucune notion de fraîcheur/âge n'existe dans cette règle, quelle que soit la propreté des données — une commande légitimement bloquée depuis 2 jours (livreur ayant un problème) compterait tout autant qu'une commande vieille de 8 mois.
3. **Incohérence interne déjà présente dans le code** : `API/OrderController::getList()` (L128) utilise une **définition différente** de "en cours" (`whereIn('status', ['draft','courier_departed','courier_picked_up','courier_assigned','courier_arrived','active'])`) pour l'onglet "inprogress" de l'UI — qui **inclut `draft`** (que `autoAssignOrder()` exclut) et **exclut `pending`/`delayed`/`reschedule`** (que `autoAssignOrder()` inclut). Il existe donc déjà **deux définitions contradictoires de "commande active"** dans le même projet, sans qu'aucune ne soit la référence documentée.

### LIFECYCLE/CLEANUP PROBLEM (confirmé)

**OUI, confirmé.** Absence totale de mécanisme de sortie pour tout statut après `create` (§5). Une commande peut rester `courier_assigned` indéfiniment sans qu'aucun processus du système (cron, job, notification, alerte admin) ne la signale ou ne la débloque. C'est un problème de conception du cycle de vie (pas seulement de données historiques) : même une commande créée aujourd'hui, si le livreur assigné disparaît (désinstalle l'app, perd sa connexion), restera `courier_assigned` pour toujours sans filet de sécurité.

### Conclusion combinée

Les trois catégories sont **toutes les trois réelles et cumulatives** : de vieilles données non nettoyées (DATA) exploitent une règle de capacité mal conçue (ALGORITHM) dans un système qui n'a jamais eu de mécanisme pour les faire sortir proprement (LIFECYCLE/CLEANUP). Nettoyer uniquement les données sans corriger la règle ne ferait que repousser le même problème à la prochaine commande bloquée ; corriger uniquement la règle sans jamais nettoyer les données existantes laisserait les livreurs concernés bloqués jusqu'à ce que ces vieilles lignes changent enfin de statut.

---

**Rappel** : ce document est un audit READ-ONLY. Aucune des observations ci-dessus n'a été corrigée. Aucune règle, aucune durée, aucun statut n'a été modifié dans le code ou la base de données.

---

# Véloxi — Audit : Annulation / Refus / Abandon / Réassignation

Statut : **READ-ONLY**. Aucun fichier de code métier modifié. Aucune donnée DB modifiée. Aucun accès production.

Périmètre : documenter tous les mécanismes RÉELS déjà existants permettant au client, au livreur, à l'admin ou au backend d'annuler, refuser, abandonner ou réassigner une course — avant d'implémenter Auto-Assign V2, pour réutiliser sans régresser ce qui est correct.

Le parcours Driver Assigné → Livré reste **FROZEN** — non touché ici.

## 0. Limite majeure de cet audit — CÔTÉ FLUTTER NON AUDITABLE

Le dossier de travail (`~/Documents/Veloxi/backup/ftp`) est un **dépôt Laravel pur**. Recherche exhaustive effectuée :

```
find . -iname "pubspec.yaml" -not -path "*/vendor/*"   → aucun résultat
find . -iname "*.dart" -not -path "*/vendor/*"          → aucun résultat
```

Aucun projet Flutter (client ou livreur) n'est présent dans ce répertoire ni dans `veloxi_new/` (qui est une seconde copie du même backend Laravel, pas une app mobile). Ce fait est cohérent avec `docs/VELOXI_TECHNICAL_AUDITS.md` L948 qui précise explicitement que le travail Flutter est *"rapporté complet par l'opérateur/Flutter-side... non ré-audité indépendamment dans ce worktream Laravel-only"*.

**Conséquence directe** : les sections 1 et 2 de la demande (FILE / SCREEN côté client et livreur, wording des boutons, popups de confirmation) **ne peuvent pas être auditées depuis ce dépôt**. Je ne les invente pas. Ce qui suit à la place : l'inventaire exact des endpoints API que le mobile *doit* nécessairement utiliser (ce sont les seuls existants), avec pour chacun le comportement backend réel — ce qui permet de déduire objectivement ce qu'un écran Flutter *peut* déclencher, sans supposer ce qu'il déclenche réellement.

**Recommandation** : avant de coder Auto-Assign V2, obtenir le dépôt Flutter (client + livreur) pour un second audit ciblé sections 1/2, ou faire confirmer par l'opérateur Flutter quels endpoints exacts sont appelés pour chaque bouton cité dans la demande.

## 1-2. CÔTÉ CLIENT / DRIVER FLUTTER — NON AUDITABLE (voir §0)

Rien à documenter ici sans le code source Flutter. Voir §3 pour l'inventaire des endpoints que ces apps peuvent appeler.

## 3. BACKEND LARAVEL — Inventaire complet des endpoints cancel/reject/assign/reassign/transfer

### 3.1 Table des routes (`routes/api.php`, groupe `auth:sanctum + assign_user_role` sauf mention contraire)

| Route | Controller::method | Namespace | Rôle exigé (code) |
|---|---|---|---|
| `POST order-save` | `OrderController::store` | `Controllers\` | Aucun contrôle de rôle |
| `POST order-update/{id}` | `OrderController::update` | `Controllers\` | Aucun contrôle de rôle |
| `POST order-action` | `OrderController::action` | `Controllers\` | Aucun contrôle de rôle |
| `POST assign-order-update` | `OrderController::assignOrder` | `Controllers\` | Aucun contrôle de rôle |
| `POST order-auto-assign` | `OrderController::autoAssignCancelOrder` | `Controllers\` | Aucun contrôle de rôle |
| `POST order-status/{id}` | `OrderController::orderStatusUpdate` | `API\` | Aucun contrôle de rôle |
| `POST order-trasfer-deliveryman/{id}` | `OrderController::transferDeliverymanOrder` | `API\` | Aucun contrôle de rôle |
| `POST apply-bid` | `OrderController::applyBidOrder` | `Controllers\` | Aucun (implicite delivery_man) |
| `POST order-bid-respond` | `OrderController::acceptBidRequest` | `Controllers\` | Aucun contrôle de rôle |
| `GET order-list` / `order-detail` | `API\OrderController::getList/getDetail` | `API\` | Filtré par `Order::scopeMyOrder()` (lecture seule) |

**`AssignUserRole` middleware** (`app/Http/Middleware/AssignUserRole.php`) ne fait qu'attribuer un rôle Spatie au premier login (`admin`/`delivery_man`/`client`) — **il ne restreint l'accès à AUCUNE route**. Aucun des 8 endpoints d'écriture ci-dessus n'appelle `auth()->user()->can(...)` ni ne vérifie `client_id`/`delivery_man_id` == utilisateur courant. **Un client authentifié peut donc appeler `order-status/{id}` ou `order-update/{id}` sur une course qui n'est pas la sienne, et y écrire n'importe quel statut.** C'est vérifiable directement dans le code lu (voir §3.2, §8) — pas une supposition.

### 3.2 Comportement détaillé de chaque mécanisme

**`OrderController::update()`** (`order-update/{id}`, `app/Http/Controllers/OrderController.php:361-436`)
- `$order->fill($request->all())->update()` — **aucune validation de transition**, tout champ du payload (y compris `status`) écrase l'existant.
- Effet de bord conditionnel : si `payment.payment_status=='paid'` ET `status=='completed'` → `walletTransactionCompleted()`. Si `status=='cancelled'` → `walletTransactionCancelled()` (remboursement complet, voir §6).
- Historique : uniquement si le nouveau statut est dans `['active','delayed','cancelled','failed','courier_picked_up','courier_arrived','completed','courier_departed']` (`courier_assigned` et `create` sont **absents** de cette liste → pas d'historique/notification si on repasse via cette route à ces statuts-là).
- **STATUS EXPECTED** : aucun — accepte tout statut source → tout statut cible.

**`API\OrderController::orderStatusUpdate()`** (`order-status/{id}`, `app/Http/Controllers/API/OrderController.php:430-442`)
```php
$order = Order::findOrFail($id);
$order->status = $request->input('status');
$order->save();
```
- **Zéro effet de bord.** Pas de `walletTransactionCancelled()`, pas de `saveOrderHistory()`, pas de notification, pas de vérification de transition. C'est un endpoit "brut" qui écrit un statut arbitraire sans aucune garde. Si le mobile l'utilise pour annuler (`status=cancelled`), **aucun remboursement, aucune notif, aucun historique n'est déclenché.**

**`OrderController::action()`** (`order-action`, `OrderController.php:483-561`)
- `type=='courier_assigned'` : assigne/transfère un livreur (`delivery_man_id` + `status` venant du payload, sans vérifier le statut actuel de la course) → historique `courier_assigned` ou `courier_transfer` selon que `delivery_man_id` était déjà rempli.
- `type=='courier_departed'` / `type=='completed'` : change juste le statut + historique correspondant.
- **STATUS EXPECTED** : aucun contrôle — accepte l'action demandée quel que soit le statut courant de la course.

**`OrderController::assignOrder()`** (`assign-order-update`, `OrderController.php:1274-1290`) — réclamation manuelle par un livreur
```php
if ($order->status === 'create') {
    $order->status = 'courier_assigned';
    $order->delivery_man_id = auth()->id();
    ...
}
$order->fill($request->all())->update();  // s'exécute TOUJOURS, même hors du if
```
- La garde `status === 'create'` protège l'assignation initiale, mais la ligne `fill($request->all())->update()` juste après **s'exécute inconditionnellement** — un appelant peut donc écraser n'importe quel champ (y compris `status`) même si la garde `create` n'a pas matché. Autrement dit la garde ne protège que l'auto-assignation `delivery_man_id`/`status`, pas le reste du payload.

**`OrderController::autoAssignCancelOrder()`** (`order-auto-assign`, `OrderController.php:269-283`) — retry manuel
- Rappelle `autoAssignOrder()` (voir §4) sans vérifier le statut actuel de la course avant d'agir. Si la course est déjà `courier_picked_up` par exemple, cet appel réassignerait quand même un nouveau livreur si un candidat éligible est trouvé (aucune garde de statut dans `autoAssignOrder()`, voir §4).

**`API\OrderController::transferDeliverymanOrder()`** (`order-trasfer-deliveryman/{id}`, `API/OrderController.php:443-459`)
```php
public function transferDeliverymanOrder($id)
{
    $order = Order::find($id);
    $deliveryMenQuery = User::where('city_id', $order->city_id)...->get();
    return response()->json(['message' => 'Order successfully transferred...', 'delivery_person' => $deliveryMen]);
}
```
- **Ne transfère RIEN.** Malgré son nom et son message de retour trompeur, cette méthode **ne modifie aucune ligne en base** — elle retourne juste la liste des livreurs disponibles dans la ville. C'est un stub/code mort qui simule un succès sans effet réel. **Verdict : DEAD CODE, potentiellement dangereux si le Flutter s'y fie pour du feedback UI ("transféré avec succès") alors que rien n'a changé côté serveur.**

**Admin web only (`routes/web.php:413-414`, PAS dans `routes/api.php`, donc inaccessibles au mobile)**
- `GET cancel-order{id?}` → `OrderController::ordercancel` (affiche juste une modale)
- `POST cancelorder-save` → `OrderController::saveCancelOrder` (`OrderController.php:1324-1372`) — **implémentation de remboursement différente et incomplète** : ne rembourse QUE si `payment_type !== 'cash' && payment_type !== 'wallet'` (donc **aucun remboursement wallet ni cash via ce chemin admin**, alors que `walletTransactionCancelled()` gère les deux). Deux logiques de remboursement différentes coexistent dans le même projet (voir §6).

**`OrderController::acceptBidRequest()`** (`order-bid-respond`) — uniquement pour les courses `bid_type==1` (bidding). `is_bid_accept==2` ou `==3` = un livreur refuse une offre de bid, alimente `reject_delivery_man_ids` (accumulatif, voir §3.3). **Ce mécanisme ne s'applique pas aux courses auto-assign standard** (`bid_type` != 1).

### 3.3 `reject_delivery_man_ids` / `accept_delivery_man_ids` / `nearby_driver_ids` — mécanisme voisin, PAS le même que `cancelled_delivery_man_ids`

Ces 3 colonnes (`text`, migration `2024_10_22_100011_add_bid_data_migation_to_orders_table.php`) sont utilisées **uniquement dans le flux bidding** (`bid_type==1`, `nearByDeliveryman()`, `applyBidOrder()`, `acceptBidRequest()`). Contrairement à `cancelled_delivery_man_ids`, `acceptBidRequest()` fait un vrai `array_search`/`unset`/append en PHP côté serveur (accumulatif, correct). **Mais ce mécanisme est isolé du flux auto-assign standard** — il ne partage aucune logique avec `autoAssignOrder()`/`cancelled_delivery_man_ids`. Bon candidat de référence pour corriger le pattern d'accumulation de `cancelled_delivery_man_ids` (§4), mais pas directement réutilisable tel quel puisqu'il vit dans un tout autre code path.

## 4. `cancelled_delivery_man_ids` — audit précis

**Où est-il créé ?** Colonne `orders.cancelled_delivery_man_ids`, migration `2022_05_31_101332_add_auto_assign_to_orders.php` : `$table->text('cancelled_delivery_man_ids')->after('auto_assign')->nullable();`

**Type DB** : `TEXT` nullable — pas de type JSON natif MySQL, encodage/décodage géré manuellement côté modèle.

**Accessor/mutator** (`app/Models/Order.php:279-288`) :
```php
public function getCancelledDeliveryManIdsAttribute($value) {
    return isset($value) ? json_decode($value, true) : [];
}
public function setCancelledDeliveryManIdsAttribute($value) {
    $this->attributes['cancelled_delivery_man_ids'] = isset($value) ? json_encode($value) : [];
}
```
- **Bug mineur identifié** : quand `$value` est `null`/absent, le setter assigne un **tableau PHP `[]`** (pas `json_encode([])`, donc pas la chaîne `"[]"`) directement à l'attribut brut. Comme la colonne est `TEXT`, Eloquent/PDO devra convertir ce tableau en chaîne au moment du bind SQL → conversion PHP implicite (`Warning: Array to string conversion`), le contenu stocké devient littéralement la chaîne `"Array"` au lieu de `NULL` ou `"[]"`. Se produit à **chaque** appel de `autoAssignOrder()` où `cancelled_delivery_man_ids` n'est pas fourni dans la requête (le cas normal à la création d'une course). Pas vérifié en DB live (READ-ONLY), mais déductible directement du code.

**Qui l'écrit, quand ?** Uniquement `OrderTrait::autoAssignOrder()` (`app/Traits/OrderTrait.php:16-84`), appelé depuis `store()` (création), `autoAssignCancelOrder()` (`order-auto-assign`, retry manuel), et indirectement depuis les points d'entrée paiement déjà documentés dans l'audit auto-assign (§1 de la première partie de ce document).

**Comment un livreur y est-il ajouté ?**
```php
$data = [
    ...
    'cancelled_delivery_man_ids' => data_get($request_data, 'cancelled_delivery_man_ids'),
    ...
];
$order_data->fill($data)->update();
```
— La valeur écrite est **exactement ce que l'appelant envoie dans la requête HTTP courante** (`$request_data`, càd `$request->all()` du endpoint `order-auto-assign`). Le backend ne lit **jamais** `$order_data->cancelled_delivery_man_ids` (la valeur déjà en base) avant d'écrire — il n'y a **aucun `array_merge` avec l'existant**.

**Est-ce cumulatif ?** **NON, pas côté backend.** Chaque appel **écrase** entièrement la colonne avec le contenu du payload reçu. Si l'app mobile ne renvoie pas elle-même la liste cumulée de tous les livreurs déjà refusés à chaque nouvel appel de `order-auto-assign`, l'exclusion précédente est perdue. La cumulativité, si elle existe, est **entièrement à la charge du client Flutter** (non vérifiable, voir §0) — rien ne le garantit côté serveur.

**Peut-il être écrasé ?** Oui, systématiquement, par conception (voir ci-dessus). Pas de protection.

**`autoAssignOrder()` l'utilise-t-il correctement ?** Il l'utilise correctement **comme filtre de requête pour l'appel en cours** (`whereNotIn('id', request('cancelled_delivery_man_ids'))`, `OrderTrait.php:40-42`) — note : ce filtre lit `request('cancelled_delivery_man_ids')` (le global helper Laravel) et non la variable `$request_data` passée en paramètre ; dans la pratique les deux pointent vers la même requête HTTP donc le résultat est identique ici, mais c'est une incohérence de style qui pourrait diverger si la méthode est un jour appelée par un job en dehors d'un contexte HTTP (ex. un futur cron de retry). Le vrai défaut est en amont : ce filtre ne s'appuie **jamais** sur la colonne déjà persistée en base, uniquement sur ce que le payload courant fournit.

**Est-il déjà conçu pour empêcher de réassigner une course au livreur qui vient de la refuser ?** Partiellement, et seulement **si et seulement si** l'appelant (le mobile) prend la responsabilité d'envoyer un tableau cumulé complet à chaque appel. Le backend seul, sans coopération du client, ne l'empêche pas : un deuxième appel à `order-auto-assign` sans `cancelled_delivery_man_ids` dans le payload effacerait la protection (le champ redeviendrait vide/`"Array"`, voir bug ci-dessus).

**Verdict : REUSABLE WITH FIX.**
Fix minimal nécessaire avant V2 : dans `autoAssignOrder()`, fusionner (`array_unique(array_merge(...))`) la valeur déjà persistée (`$order_data->cancelled_delivery_man_ids`, qui se décode déjà correctement en array grâce à l'accessor) avec ce que le payload ajoute, plutôt que d'écraser. Corriger aussi le bug du setter (`[]` → `json_encode([])`) pour éviter la valeur `"Array"` en base.

## 5. Réassignation existante — usage réel de `order-auto-assign`

Endpoint : `POST order-auto-assign` → `OrderController::autoAssignCancelOrder()` → `autoAssignOrder()`.

**Qui l'appelle ?** Non déterminable avec certitude (pas de code Flutter, §0). Ce qui est établi côté backend :
- Il n'y a **aucune restriction de rôle** sur cette route (§3.1) — client, livreur ou admin authentifié peuvent tous l'appeler techniquement.
- Le endpoint attend juste `id` (l'order id) et optionnellement `cancelled_delivery_man_ids` dans le payload — rien d'autre n'est lu (`Request $request`, `$request->all()` passé tel quel).
- **Aucune vérification que l'appelant est le livreur actuellement assigné à cette course**, ni que la course est dans un statut cohérent avec un refus (`courier_assigned`). Un appel de cet endpoint fonctionne quel que soit le statut actuel de la course.

**Parcours reconstitué (déductible du code backend uniquement)** :
```
[Statut avant : indéterminé, aucune garde]
   → mobile appelle POST order-auto-assign { id, cancelled_delivery_man_ids: [...] }
   → autoAssignOrder() cherche un nouveau livreur (exclut cancelled_delivery_man_ids DU PAYLOAD)
   → trouvé  : status='courier_assigned', delivery_man_id=nouveau, historique 'courier_assigned'
   → absent  : status='create', delivery_man_id=null, historique 'courier_auto_assign_cancelled' (notifie le CLIENT uniquement)
```
Ce parcours **existe réellement côté backend** et est fonctionnel pour retrouver un nouveau livreur — mais sa correction dépend entièrement de ce que le mobile envoie (voir §4), et rien ne garantit qu'il est déclenché au bon moment (aucune garde de statut avant réassignation).

## 6. Annulation client + paiement — comportements RÉELS par chemin

Trois implémentations de remboursement **différentes et incohérentes entre elles** coexistent :

| Chemin | Endpoint | Accessible au mobile ? | Remboursement wallet | Remboursement cash | Remboursement online | Historique | Notification |
|---|---|---|---|---|---|---|---|
| `walletTransactionCancelled()` | `order-update/{id}` avec `status=cancelled` | Oui (API) | Oui (crédit wallet client, logique commission driver si `order_history` picked_up/departed existe) | Non concerné (rien à rembourser en ligne) | Oui | Oui (`saveOrderHistory`) | Oui (admin+client+delivery_man minus acteur) |
| `saveCancelOrder()` | `cancelorder-save` (admin web only) | **Non** (route web, pas API) | **Non** — exclu explicitement (`payment_type !== 'wallet'`) | **Non** — exclu explicitement (`payment_type !== 'cash'`) | Oui | Oui | Non (pas d'appel à `saveOrderHistory` avec le bon format de notif, juste `OrderHistory::create` direct) |
| `orderStatusUpdate()` | `order-status/{id}` | Oui (API) | **Non** | **Non** | **Non** | **Non** | **Non** |

**Trou fonctionnel #1 (majeur)** : si le mobile client annule via `order-status/{id}` (le endpoint le plus "naturel" pour un simple changement de statut depuis une app), **aucun remboursement n'a lieu, quel que soit le mode de paiement**, et le client ni personne n'est notifié. Rien ne permet de savoir depuis ce dépôt lequel des deux endpoints (`order-update` vs `order-status`) le client Flutter utilise réellement pour annuler (§0) — c'est **le point le plus critique à vérifier manuellement avant tout développement V2**.

**Trou fonctionnel #2** : le chemin admin (`saveCancelOrder`) n'a **jamais** remboursé les paiements wallet ni cash, contrairement au chemin API (`walletTransactionCancelled`). Ce n'est pas documenté comme volontaire dans le code (pas de commentaire) — a priori une divergence non intentionnelle entre deux implémentations censées faire la même chose.

**Cash / template legacy** : `walletTransactionCancelled()` gère le cash uniquement via un ajustement de commission driver (`delivery_man_wallet->decrement`) si `payment_status=='paid'` — logique de correction de commission, pas un "remboursement" au sens propre puisqu'un paiement cash n'a jamais transité par le système.

**Stripe** : absent du code lu, aucune trace de gateway Stripe dans `PaymentTrait`/`OrderController`/`PaymentController` — cohérent avec l'indication "Stripe pas encore configuré" de la demande. Pas de trou à signaler puisqu'il n'y a rien à casser.

## 7. Annulation après pickup — protection existante ?

**Aucune protection backend n'existe.** Vérifié précisément :
- `OrderController::update()` : `fill($request->all())->update()` sans condition sur le statut actuel — un `status=cancelled` envoyé alors que la course est déjà `courier_picked_up`/`courier_departed`/`courier_arrived` **est accepté sans erreur**.
- `orderStatusUpdate()` : idem, écrit `$request->input('status')` sans aucune condition.
- Seule différence de comportement une fois `cancelled` accepté après pickup : `walletTransactionCancelled()` (si on passe par `order-update`) **détecte** ce cas via `$order->orderHistory()->whereIn('history_type', ['courier_picked_up','courier_departed'])->count()` et adapte le calcul (le livreur garde sa commission au lieu du client étant remboursé intégralement, voir logique `$order_history > 0` en §6/PaymentTrait). C'est une **adaptation du calcul financier**, pas un **blocage** — la course peut toujours passer à `cancelled` après pickup, rien ne l'en empêche.

**Conclusion §7** : rien n'empêche techniquement client OU driver de déclencher une annulation après pickup physique du colis. Seul le calcul du remboursement s'adapte (partiellement, et uniquement sur le chemin `order-update`/`walletTransactionCancelled` — pas sur `order-status`).

## 8. Validation backend des transitions — classement SAFE/PARTIAL/UNSAFE

Reprise et confirmation de l'observation de l'audit précédent (`OrderController::update()` → `fill($request->all())->update()` sans validation de cycle), étendue à **tous** les endpoints d'écriture de statut :

| Endpoint | Transition illégale testée (par lecture de code) | Résultat |
|---|---|---|
| `order-update/{id}` | `completed → cancelled` | **Acceptée** — rien ne bloque, déclenche même un remboursement complet a posteriori sur une course déjà terminée |
| `order-status/{id}` | `courier_picked_up → create` | **Acceptée** — `$order->status = $request->input('status')` sans aucune condition |
| `order-update/{id}` ou `order-status/{id}` | `cancelled → courier_assigned` | **Acceptée** — même mécanisme, aucun état n'est considéré "terminal" au niveau code (uniquement documenté comme terminal "dans l'usage" par l'audit précédent, jamais verrouillé) |
| `order-auto-assign` | Réassignation d'une course déjà `courier_picked_up` | **Acceptée** — `autoAssignOrder()` ne lit jamais le statut courant avant d'agir |
| `assign-order-update` | Écrase des champs hors `status`/`delivery_man_id` même quand la garde `status==='create'` ne matche pas | **Acceptée** — `fill($request->all())->update()` s'exécute toujours, garde ou pas |

**Verdict global : UNSAFE.** Aucun endpoint parmi les 5 audités ne fait respecter une machine à états. `orders.status` reste une colonne `string` libre, sans enum DB (déjà noté dans l'audit lifecycle précédent, confirmé ici pour la dimension "annulation").

## 9. Notifications — matrice par scénario (déduite de `saveOrderHistory()`, `app/Helpers/helper.php:802-1713`)

| Scénario (`history_type`) | Déclenché par | Destinataires (`sendTo`) | Push (OneSignal) | Email | SMS |
|---|---|---|---|---|---|
| `cancelled` | Tout appel à `saveOrderHistory` avec ce type (uniquement via `order-update`/admin web — **PAS** via `order-status`, §6) | admin + client + delivery_man, **moins l'acteur courant** (`removeValueFromArray`) | Oui, si `player_id` renseigné | Oui, si `order_cancel_mail` activé en settings | Non |
| `failed` | `saveOrderHistory('failed', ...)` — déclencheur exact non localisé dans les endpoints audités ici | admin + client + delivery_man moins acteur | Oui | Non (pas d'email dans ce case) | Non |
| `courier_auto_assign_cancelled` (retry après refus) | `autoAssignOrder()` quand `cancelled_delivery_man_ids` est présent dans la requête et qu'aucun livreur n'est retrouvé | **client uniquement** | Oui | Non | Non |
| `courier_transfer` | `action()` type=`courier_assigned` avec `delivery_man_id` déjà existant | **delivery_man uniquement** (le nouveau) | Oui | Non | Non |
| `courier_assigned` (nouvelle assignation) | `action()`, `assignOrder()`, `autoAssignOrder()`, `acceptBidRequest()` | client + delivery_man | Oui | Oui si `order_courier_assigned_mail` activé | Oui (via Twilio pour le driver) |
| `reject_bid` / `deliveryman_reject_bid` (bidding uniquement) | `acceptBidRequest()` `is_bid_accept=2/3` | admin + client (+ `deliveryMan` pour `deliveryman_reject_bid`) | Oui | Non | Non |
| `order-status/{id}` (annulation via ce endpoint) | — | **AUCUN — aucune notification, aucun historique** | Non | Non | Non |

Aucune ligne "Admin annule" dédiée n'existe dans le switch — un admin qui annule déclenche le même `history_type=cancelled` que n'importe quel acteur, simplement exclu lui-même de la liste des destinataires via `removeValueFromArray`.

## 10. Compatibilité avec Auto-Assign V2 — classement (SANS CODER)

| # | Mécanisme existant | Verdict |
|---|---|---|
| A | Driver refuse avant pickup | **ADAPT** — aucun endpoint dédié "refuser une course assignée" n'existe pour le flux standard (non-bid). Seul `order-auto-assign` permet indirectement de "sortir" un livreur en le mettant dans `cancelled_delivery_man_ids` puis en relançant la recherche, mais rien ne garantit que l'appelant est bien le livreur assigné, ni que la course était dans un état cohérent avec un refus. À formaliser en V2. |
| B | Driver ne répond pas (timeout) | **REPLACE** — n'existe pas du tout aujourd'hui. Aucun mécanisme de timeout d'acceptation n'a été trouvé nulle part dans le code lu. |
| C | Driver abandonne avant pickup | **ADAPT** — même mécanisme que A (`order-auto-assign`), mêmes lacunes (pas de vérification d'identité de l'appelant, pas de garde de statut). |
| D | Client annule avant assignation | **KEEP + HARDEN** — `order-update`/`walletTransactionCancelled` fonctionne correctement pour ce cas (rien à rembourser, juste passage à `cancelled`), mais à durcir : vérifier explicitement `status=='create'` avant d'accepter, et s'assurer que le endpoint réellement utilisé par le mobile est bien celui-là et non `order-status` (§6). |
| E | Client annule après assignation avant pickup | **KEEP + HARDEN** — idem D, `walletTransactionCancelled` gère déjà correctement l'absence de `courier_picked_up`/`courier_departed` dans l'historique (remboursement intégral). Durcir : notifier explicitement le livreur qui vient d'être décommandé (aujourd'hui inclus dans `sendTo` de `cancelled` mais pas de message spécifique "la course a été annulée après votre assignation"). |
| F | Annulation après pickup | **REPLACE** — comportement actuel = calcul financier différent mais **aucun blocage réel** (§7). V2 doit décider explicitement si c'est autorisé et, si oui, sous quelles règles (remboursement partiel, frais, etc. — actuellement géré mais jamais formalisé comme une politique produit, juste un sous-effet de `$order_history > 0`). |
| G | Réassignation automatique | **ADAPT** — `autoAssignOrder()` fonctionne comme moteur de recherche mais doit être durci : fusion cumulative de `cancelled_delivery_man_ids` (§4), garde de statut avant de réassigner (§5, §8), retry borné (déjà signalé MISSING dans l'audit auto-assign précédent). |
| H | Exclusion de l'ancien livreur | **REUSABLE WITH FIX** — voir verdict détaillé §4. Le concept existe et la colonne existe ; seule l'accumulation côté serveur manque. |
| I | Remboursement futur (Stripe) | **KEEP** le pattern de `walletTransactionCancelled()` (distinction `payment_type` + `order_history` picked_up/departed) comme structure à étendre pour Stripe plus tard — ne pas réinventer une 4ᵉ logique de remboursement en plus des 2 déjà incohérentes entre elles (§6). |

## 11. Matrice finale

| ACTEUR | MOMENT | ACTION ACTUELLE | RÉSULTAT ACTUEL | AUTO-REASSIGN | RISQUE |
|---|---|---|---|---|---|
| CLIENT | avant assignation | `order-update` (`status=cancelled`) ou `order-status` (indéterminé lequel, §0) | Si `order-update` : annulé + remboursement correct. Si `order-status` : annulé mais **zéro remboursement/notif** | Non applicable (pas encore de livreur) | **ÉLEVÉ** si `order-status` est le chemin réel utilisé |
| CLIENT | après assignation, avant pickup | idem | idem — `walletTransactionCancelled` rembourse intégralement si atteint | Non — la course reste `cancelled`, pas de relance | ÉLEVÉ (même incertitude sur l'endpoint réel) |
| CLIENT | après pickup | idem, aucun blocage backend (§7) | Statut passe à `cancelled` même après récupération physique du colis ; calcul financier adapté seulement si `order-update` | Non | **ÉLEVÉ** — aucune règle produit formalisée, juste un sous-effet de calcul |
| DRIVER | juste après assignation | Aucun endpoint dédié identifié ; probablement `order-auto-assign` avec `cancelled_delivery_man_ids` | Course repassée en recherche si un nouveau livreur est trouvé, sinon reste `create` | Oui, mais non cumulatif de façon fiable (§4) | ÉLEVÉ (pas de vérification d'identité de l'appelant, §5) |
| DRIVER | avant pickup | idem | idem | idem | ÉLEVÉ |
| DRIVER | après pickup | Aucun mécanisme spécifique trouvé ; les endpoints génériques (`order-update`, `order-status`) n'ont aucune garde empêchant un changement de statut à ce stade | Techniquement possible d'annuler/modifier même après pickup | Non prévu spécifiquement | ÉLEVÉ (non couvert, non testé) |
| ADMIN | n'importe quel moment | `order-update`, `order-action`, `cancelorder-save` (web), tous sans garde de transition | Accepté sans validation d'état (§8) | Dépend du endpoint | MOYEN (admin de confiance, mais aucun garde-fou technique) |

## 12. Sortie terminal (résumé)

CANCELLATION / REASSIGN AUDIT

CLIENT
- cancel exists: YES (au moins 2 chemins API divergents : `order-update` et `order-status`)
- before assignment: accepté sans garde de statut, remboursement correct SI le chemin `order-update` est utilisé
- after assignment before pickup: idem, remboursement intégral correct via `walletTransactionCancelled` SI `order-update`
- after pickup: **non bloqué techniquement**, juste un calcul financier différent, et seulement sur le chemin `order-update`
- refund handled: PARTIAL (dépend entièrement de l'endpoint appelé — `order-status` = aucun remboursement du tout)

DRIVER
- reject/cancel exists: PARTIAL — pas d'endpoint dédié "reject" pour le flux standard (non-bid) ; seul le retry manuel `order-auto-assign` permet une sortie indirecte
- before pickup: possible via `order-auto-assign`, sans vérification d'identité de l'appelant ni de statut
- after pickup: aucun mécanisme dédié trouvé, mais aussi aucun blocage des endpoints génériques
- existing reassign after rejection: PARTIAL — le mécanisme tourne mais dépend du client mobile pour être cumulatif (§4)

BACKEND
- cancelled_delivery_man_ids: **REUSABLE WITH FIX** (pas cumulatif côté serveur, bug mineur de sérialisation quand vide)
- order-auto-assign actually used by Flutter: INDÉTERMINABLE (pas de code Flutter dans ce dépôt, §0) — mais c'est le seul endpoint backend cohérent avec le besoin décrit
- status transition protection: **UNSAFE** (aucun des 5 endpoints d'écriture de statut audités ne valide la transition)
- stale-order handling: NO (confirmé par l'audit lifecycle précédent, reconfirmé ici — `order:autocancel` ne couvre que `status=='create'`)

AUTO-ASSIGN V2
- mechanisms safe to KEEP: `walletTransactionCancelled()` (structure de remboursement, chemin `order-update`) ; colonne `cancelled_delivery_man_ids` (concept) ; pattern accumulatif de `reject_delivery_man_ids` (bidding) comme modèle à copier
- mechanisms to HARDEN: garde de statut avant réassignation (`autoAssignOrder`, `order-auto-assign`) ; vérification d'identité de l'appelant sur `order-auto-assign`/`assign-order-update`
- mechanisms to ADAPT: refus/abandon driver (pas de endpoint dédié aujourd'hui, à construire sur le squelette de `order-auto-assign`)
- major regression risks: (1) deux endpoints d'annulation aux effets de bord radicalement différents (`order-update` vs `order-status`) — si V2 branche sa logique sur l'un en pensant couvrir l'autre, des annulations resteront silencieusement non remboursées ; (2) `transferDeliverymanOrder()` est un stub qui ne fait rien malgré son nom — si un futur flux V2 s'appuie dessus en pensant qu'il transfère réellement la course, régression garantie ; (3) `assign-order-update` exécute `fill($request->all())->update()` inconditionnellement même hors de sa garde `status==='create'`, donc un payload malveillant/erroné peut écraser des champs sensibles sur une course déjà assignée.

NEXT
- comportement le plus important à reproduire manuellement avant de coder : déterminer avec certitude, en interrogeant l'opérateur Flutter ou en obtenant le dépôt mobile, **lequel de `order-update/{id}` ou `order-status/{id}` le client et le livreur utilisent réellement pour annuler/agir** — c'est le seul point qui change complètement le diagnostic de remboursement (§6, §11) et qui ne peut pas être tranché depuis ce dépôt seul.

- code modified: NO
- DB modified: NO
- production touched: NO
- report: docs/VELOXI_CURRENT_REPORT.md

---

**Rappel** : ce document est un audit READ-ONLY. Aucune des observations ci-dessus n'a été corrigée. Aucune règle, aucun statut, aucun mécanisme n'a été modifié dans le code ou la base de données.

---

# Véloxi — Mini-audit : "Annuler et retourner" après pickup (`cancelorderreturn`)

Statut : **READ-ONLY**. Aucun fichier de code métier modifié. Aucune donnée DB modifiée. Aucun accès production.

Périmètre strict : que fait réellement `OrderController::store()` quand le Flutter driver envoie `POST order-save` avec `cancelorderreturn=1` après avoir récupéré physiquement le colis. Le parcours Driver Assigné → Livré reste FROZEN, non ré-audité ici. Auto-Assign V2 n'est pas réévalué dans son ensemble — seul l'impact de ce flux spécifique sur lui est traité (§4/§8).

## 1. Point d'entrée

`POST /api/order-save` → `App\Http\Controllers\OrderController::store()` (`app/Http/Controllers/OrderController.php:137-267`).

Usages exacts de `cancelorderreturn` : **2 occurrences**, toutes dans `store()` :
- L192 : `if ($request->cancelorderreturn == 1) { $message = __('message.return_order'); }` — uniquement cosmétique (message de retour affiché), ne change aucun comportement métier.
- L215-227 : le seul bloc qui a un effet réel (détaillé §2).

`parent_order_id` : colonne `fillable` du modèle `Order` (`app/Models/Order.php:30`), lue et écrite tel quel depuis `$data = $request->all()` — **aucune logique serveur ne la calcule ou ne la valide** ; c'est entièrement ce que Flutter envoie qui détermine le lien. Relation Eloquent associée : `Order::retunOrdered()` (`app/Models/Order.php:123-126`, `hasMany(Order::class, 'parent_order_id')` — nom mal orthographié, "return" manque un 'r', non fonctionnellement grave). Cette relation n'est utilisée nulle part dans le code applicatif (ni `store()`, ni `show()`, ni les Resources) — `show()` (L312) refait une requête directe équivalente au lieu de l'appeler.

`order_id` (dans le payload, distinct de l'`id` de la nouvelle commande) : utilisé une seule fois, L216, comme cible du `UPDATE` de la commande originale.

Aucun autre champ dédié au retour (`cancel_order_return`, etc.) n'existe dans le code — seul `cancelorderreturn` (avec ce nom exact) est lu.

## 2. Commande originale — ce qui lui arrive EXACTEMENT

Code exact (L215-227) :
```php
if ($request->cancelorderreturn == 1) {
    $updateSuccessful = Order::where('id', $request->order_id)
        ->update(['status' => 'cancelled', 'reason' => $request->reason]);
    if ($updateSuccessful) {
        $data['history_type'] = 'cancelled';
        $data['history_message'] = __('message.cancelled_order');
        $history_data = [ 'reason' => $request->reason, 'status' => 'cancelled' ]; // jamais utilisée plus loin
        OrderHistory::create($data);
    }
}
```

- **status avant** : indéterminé depuis ce code (probablement `courier_picked_up`/`courier_departed` puisque le colis a déjà été récupéré — non vérifiable sans le Flutter, mais sans importance ici : ce bloc ne lit ni ne vérifie le statut actuel avant d'écrire).
- **status après** : `cancelled`, écrit via `Order::where(...)->update()` — requête de masse directe, **pas de chargement du modèle** (`Order::find()->save()`), donc aucun événement/observer Eloquent ne peut se déclencher dessus (il n'y en a de toute façon aucun d'enregistré, §7).
- **delivery_man_id** : **conservé tel quel** — seuls `status` et `reason` sont dans le `update()`. Le livreur original reste donc historiquement lié à la commande annulée.
- **reason** : enregistrée directement sur `orders.reason` de la commande originale (`$request->reason`).
- **payment_id** : **non touché**, reste ce qu'il était.
- **payment_status** : **non touché**.
- **auto_assign** : **non touché**.
- **historique créé** : OUI mais **dégradé** — `OrderHistory::create($data)` est un appel **direct au modèle**, PAS un appel à l'helper `saveOrderHistory()`. Conséquences vérifiées sur le modèle `OrderHistory` (`$fillable = ['order_id','datetime','history_type','history_message','history_data']`) :
  - `order_id` = `$data['order_id']` = ce que Flutter a mis dans le payload (censé être l'id de la commande originale — non garanti par le serveur, juste supposé).
  - `datetime` = **jamais renseigné dans `$data`** avant cet appel → colonne NULL (contrairement à `saveOrderHistory()`/`processOrderHistory()` qui le fait toujours).
  - `history_data` = **NULL** — la variable locale `$history_data` (contenant `reason`+`status`) est construite (L221-224) mais **jamais assignée à `$data['history_data']`**, donc jamais persistée. Code mort.
  - Tous les autres champs du payload (`pickup_point`, `client_id`, `status`, etc., présents dans `$data` car `$data = $request->all()`) sont silencieusement ignorés par le mass-assignment (`$fillable` restrictif) — pas d'erreur, juste ignorés.
- **notification envoyée** : **NON**. Parce que `saveOrderHistory()` (seul point du code qui envoie push/email/SMS, §9 de l'audit précédent) n'est **jamais appelé** pour cette annulation de la commande originale. Ni le client, ni l'admin, ni le livreur ne sont notifiés que la commande originale a été annulée à ce stade précis.
- **`walletTransactionCancelled()` appelée** : **NON**. Recherche exhaustive dans `store()` : aucun appel à `$this->walletTransactionCancelled(...)`. Cette méthode n'est appelée que depuis `OrderController::update()` (`order-update/{id}`) quand `$order->status == 'cancelled'` — pas depuis `store()`.
- **`walletTransactionCompleted()` appelée** : NON, sans rapport avec ce bloc.
- **gain livreur crédité/débité** : **AUCUN mouvement wallet, dans un sens ou dans l'autre**, pour la commande originale à ce stade. Le livreur garde ce qu'il avait déjà gagné/pas gagné jusque-là (rien n'est recalculé).
- **commission Véloxi modifiée** : **NON**, aucun mouvement.

**Verdict §2** : la commande originale est marquée `cancelled` et reçoit une ligne d'historique minimaliste et silencieuse, mais **aucune conséquence financière n'est recalculée à cet instant** — ni pour le client, ni pour le livreur, ni pour Véloxi.

## 3. Nouvelle commande retour — ce qui est créé EXACTEMENT

`$result = Order::updateOrCreate(['id' => $request->id], $data)` (L189) — puisque le payload de retour n'envoie pas d'`id` existant (nouvelle commande), ceci **crée** une nouvelle ligne (`$result->wasRecentlyCreated === true`).

| Champ | Réponse | Source |
|---|---|---|
| nouvelle ligne `orders` | **YES** | `updateOrCreate` crée car `id` absent du payload |
| nouvel order id | **YES**, auto-incrément standard | Laravel/MySQL, pas dérivé de l'original |
| `client_id` | **Ce que Flutter envoie dans le payload** — le backend ne va JAMAIS lire l'original (`Order::find($request->order_id)`) pour copier quoi que ce soit dedans | `store()` L137-189, aucune lecture de l'original avant `updateOrCreate` |
| `delivery_man_id` initial | **Ce que Flutter envoie** (si envoyé), sinon `null` — **pas copié automatiquement depuis l'original**, et de toute façon écrasé par `autoAssignOrder()` si `status==='create'` (§4) | idem + `OrderTrait.php:58-64` |
| `pickup_point` = ancienne destination ? | **Uniquement si Flutter les a effectivement inversés dans le payload envoyé** — le backend ne fait aucune inversion lui-même, il stocke tel quel ce qui est reçu dans `pickup_point`/`delivery_point` | `store()`, aucune logique d'inversion trouvée côté serveur |
| `parent_order_id` | = ce que Flutter envoie (présumé = id de l'original) — champ `fillable`, jamais validé contre l'existence réelle de cet id | `Order.php:30` |
| `order_id` (dans le payload) | Sert **uniquement** de cible au `UPDATE` de la commande originale (§2) — n'est **pas** une colonne de la table `orders`, donc ignoré par `updateOrCreate` lui-même (silencieusement absorbé dans `$data` sans effet, sauf usage explicite en L216) | — |
| `payment_type` | Ce que Flutter envoie | idem |
| `payment_status` | Ce que Flutter envoie (aucun défaut serveur sauf via le branchement `status` décrit ci-dessous) | idem |
| `payment_id` | Ce que Flutter envoie, très probablement `null`/absent — **`store()` ne crée jamais de ligne `Payment`**, seul `PaymentController::paymentSave` (`payment-save`) le fait, jamais appelé automatiquement ici | Recherche exhaustive : aucun `Payment::create`/`new Payment` dans `store()` |
| `total_amount` | Ce que Flutter envoie | idem |
| `delivery_man_commission` / `admin_commission` | **N'existent pas comme colonnes sur `orders`** (ce sont des colonnes de `payments`) — sans appel à `payment-save`, aucune valeur n'est calculée nulle part pour cette commande retour | `app/Traits/PaymentTrait.php::calculateDeliveryManCommission` — jamais invoquée depuis `store()` |
| `auto_assign` | Écrit par `autoAssignOrder()` si déclenché (§4) : `1` si un livreur trouvé, `0` sinon. Avant ça, whatever Flutter envoie | `OrderTrait.php:58-81` |
| `bid_type` | Ce que Flutter envoie — détermine si `nearByDeliveryman()` ou `autoAssignOrder()` est utilisé (§4) | `store()` L250 |

**Données financières : envoyées par Flutter, point.** Ni recalculées, ni copiées automatiquement depuis l'original par le backend, ni garanties non-nulles — strictement ce que le payload contient. Ceci est vérifié en lisant le code (aucune ligne ne fait référence à l'original pour peupler ces champs), pas déduit du nom des variables.

**Point critique dérivé (statut initial réel)** — L184-188 :
```php
if ($request->is('api/*')) {
    $data['status'] = in_array($data['payment_type'] ?? null, ['online', 'wallet'])
        ? 'pending'
        : ($data['status'] ?? null);
}
```
Ce bloc **écrase** le `status='create'` que Flutter a explicitement envoyé (selon l'énoncé de la demande) **si et seulement si** `payment_type` vaut `online` ou `wallet`. Dans ce cas, la commande retour est créée en **`pending`**, pas `create` — et **`pending` est explicitement exclu de `Order::scopeMyOrder()`** (`Order.php:135`, `whereNotIn('status',['pending'])`), donc **invisible au client ET indétectable dans les listes standards** tant qu'un `payment-save` ultérieur ne la fait pas passer à `create`. Rien n'indique que Flutter appelle `payment-save` pour une commande retour (pas de paiement réel attendu pour un simple trajet retour). **Si `payment_type` du retour est `online`/`wallet`, la commande retour risque de rester bloquée en `pending`, invisible, sans jamais être auto-assignée.** Seul le cas `payment_type=cash` (ou toute valeur hors `online`/`wallet`) laisse `status='create'` intact et déclenche immédiatement l'auto-assign (§4).

## 4. Auto-assign du retour

**OUI, déclenché**, sous les mêmes conditions strictes que n'importe quelle nouvelle commande (`store()` L247-261) : `status === 'create'` (donc uniquement si le point critique du §3 n'a pas forcé `pending`) ET `bid_type != 1` ET `app_setting.auto_assign == 1` → `autoAssignOrder($result, $request->all())`.

**Aucune ligne de code, nulle part dans `store()`, `OrderTrait::autoAssignOrder()` ou `nearByDeliveryman()`, ne fait référence à `parent_order_id` ni à `cancelorderreturn`.** L'appel est strictement identique à celui d'une commande neuve normale.

- **Le retour peut-il être assigné à N'IMPORTE QUEL livreur éligible ?** OUI — `autoAssignOrder()` reconstruit sa liste de candidats depuis zéro (ville + rayon + véhicule + charge ≤ 2), sans aucune préférence pour un livreur en particulier.
- **Le livreur qui possède physiquement le colis est-il privilégié ?** **NON, confirmé.** Aucun code ne lit `delivery_man_id` de la commande originale, ni ne le propage en priorité vers la commande retour. Le livreur original n'est ni exclu ni favorisé — c'est un candidat comme un autre parmi tous les livreurs éligibles à proximité.
- **Est-il déjà assigné ?** Seulement si Flutter envoie explicitement `delivery_man_id` dans le payload — mais même dans ce cas, puisque `status==='create'` déclenche `autoAssignOrder()` inconditionnellement, celui-ci **réécrit** `delivery_man_id` avec le résultat de sa propre recherche (`OrderTrait.php:58-64` fait `$order_data->fill($data)->update()` où `$data['delivery_man_id']` = le candidat trouvé par l'algorithme) dès qu'un candidat éligible existe — **peu importe la valeur pré-existante**. Aucune garde du type "si `delivery_man_id` déjà rempli, ne pas relancer la recherche" n'existe.
- **Peut-il perdre la course retour au profit d'un autre livreur ?** **OUI, structurellement possible** — si un autre livreur éligible a une charge inférieure ou est plus proche du point de pickup (qui est ici l'ancienne destination), l'algorithme peut assigner quelqu'un d'autre.
- **`cancelled_delivery_man_ids` intervient-il ?** Uniquement si présent dans le payload de cette requête précise — pour une commande retour fraîchement créée, ce serait à Flutter de le renseigner explicitement (peu probable pour une première création). Par défaut : non, aucune exclusion.

**Conclusion §4** : le livreur physiquement en possession du colis **n'est jamais garanti** de récupérer la course retour. C'est un vrai risque opérationnel (colis chez le livreur A, course retour assignée au livreur B) déjà présent dans le code actuel, indépendamment d'Auto-Assign V2.

## 5. Paiement / gain — comportement existant

**CLIENT**
- Commande originale : **aucun mouvement wallet** — pas de remboursement (car `walletTransactionCancelled()` jamais appelée dans ce flux, §2). Le client garde ce qu'il a déjà payé pour le trajet aller.
- Commande retour : **aucun débit garanti par le backend** — `store()` ne crée ni ne débite de paiement ; tout dépend de ce que Flutter envoie (`payment_type`/`payment_status`) et si un `payment-save` séparé est appelé côté Flutter pour cette commande retour (non vérifiable ici).
- **Débité une deuxième fois ?** Pas par ce code — aucun mécanisme serveur ne déclenche un second débit automatique. Si le client est effectivement débité deux fois, ce serait uniquement parce que Flutter l'a explicitement orchestré ailleurs (hors périmètre auditable).

**DRIVER**
- Gagne la course originale : commission déjà figée par le `payment-save` initial (si applicable), **non recalculée ni retirée** par ce flux — le livreur garde son gain déjà acquis sur le trajet aller, quel que soit son statut `cancelled` final.
- Gagne la course retour : **seulement quand/si** la commande retour atteint `completed` et qu'un `Payment` existe pour elle (§6 — risque identifié si aucun `Payment` n'a jamais été créé).
- **Aucun mouvement tant que retour non completed** : confirmé — `walletTransactionCompleted()` est le seul point qui crédite le livreur, et il n'est appelé que depuis `OrderController::update()` quand `status=='completed'` (§6).

**VÉLOXI**
- `admin_commission` originale : déjà figée lors du paiement initial du trajet aller, non retouchée par l'annulation de ce flux.
- `admin_commission` retour : dépend entièrement d'un futur calcul via `payment-save`/`walletTransactionCompleted` pour la commande retour — non garanti se produire.
- **Double commission possible ?** Pas par construction du code (deux commandes distinctes, deux calculs indépendants et non liés) — mais rien n'empêche non plus une incohérence si le trajet retour est censé être "gratuit" (compris dans le prix initial) et que Flutter lui attribue quand même un `total_amount`/`payment_type` facturable : le backend ne fait aucune vérification de cohérence entre commande originale et commande retour sur ce point.

## 6. Fin du retour — cycle normal jusqu'à `completed`

Si la commande retour suit `create → courier_assigned → active → courier_picked_up/courier_departed → courier_arrived → completed` via les endpoints génériques déjà audités (`order-update`, `order-action`, `order-status` — voir audit précédent §3), **aucune condition spéciale liée à `cancelorderreturn` ou `parent_order_id` n'existe nulle part** dans `OrderController::update()`, `action()`, `orderStatusUpdate()`, ni dans `saveOrderHistory()`. La commande retour est traitée **exactement comme une livraison normale** une fois créée — c'est une commande `orders` comme les autres, le lien `parent_order_id` n'est qu'une donnée d'affichage/traçabilité, jamais lue par la logique de complétion.

- `walletTransactionCompleted()` : appelée normalement (`OrderController::update()`, si `payment.payment_status=='paid' && status=='completed'`).
- Gain driver / commission : calculés normalement, **à condition qu'un `Payment` existe** pour cette commande retour.

**Risque concret identifié (lecture directe du code, `app/Traits/PaymentTrait.php:304-348`)** : `walletTransactionCompleted($order_id)` fait `$payment = Payment::where('order_id',$order_id)->first();` **sans vérifier `$payment !== null`** avant de l'utiliser (contrairement à `$order == null` qui, lui, est bien vérifié L308). Si aucune ligne `Payment` n'existe pour la commande retour (cas plausible d'après §3 — `store()` n'en crée jamais), la méthode :
  - accède à `$payment->total_amount`, `$payment->admin_commission`, `$payment->payment_type` sur `null` (avertissements PHP silencieux, pas de crash à ce stade),
  - puis exécute `$payment->save();` (L348) sur `null` → **erreur fatale PHP `Call to a member function save() on null`**, non interceptée (ce `save()` est situé **avant** le `try { DB::beginTransaction(); ... } catch` qui commence seulement en L352).
  
  **Ce n'est pas spécifique à `cancelorderreturn`** (le même crash surviendrait pour n'importe quelle commande complétée sans `Payment` associé) mais le flux retour est un cas concret où ce risque est structurellement probable, puisque rien dans `store()` ne garantit qu'un `Payment` sera un jour créé pour la commande retour.

## 7. Relation Original ↔ Retour

- **#100 connaît-il #101 ?** Oui, indirectement via la requête inverse `Order::where('parent_order_id', 100)` (utilisée dans `show()` L312 pour l'admin) et via la relation Eloquent `retunOrdered()` (définie mais non appelée ailleurs).
- **#101 connaît-il #100 ?** Oui directement, colonne `parent_order_id` sur #101 elle-même, exposée dans `OrderResource`/`OrderDetailResource` (donc visible côté API/mobile si consultée).
- **L'admin peut-il identifier clairement le retour ?** Oui — colonne dédiée dans les DataTables admin (`OrderDataTable.php:325`, libellé `message.is_return`) et vue détail (`show()` charge `$complate_data` = la commande retour liée).
- **Une suppression/annulation de #101 affecte-t-elle #100 ?** **NON, aucun code ne propage quoi que ce soit de #101 vers #100** après la création initiale — pas d'observer, pas de listener trouvé (recherche `find app -iname "*Observer*"` → vide, pas d'`Order::observe()` dans les providers).
- **Completing #101 modifie-t-il #100 ?** **NON**, confirmé §6 — le cycle de vie de #101 est totalement indépendant de #100 une fois créé.

## 8. Verdict pour Auto-Assign V2

- **AFTER-PICKUP RETURN FLOW** = un mécanisme réel mais **partiel et fragile** : il annule proprement le statut de l'original et crée une vraie commande retour liée par `parent_order_id`, mais sans aucune garantie financière (§5/§6) ni de continuité de livreur (§4), et avec un historique/notification dégradé pour l'original (§2).
- **PHYSICAL PARCEL STAYS WITH SAME DRIVER** = **NOT GUARANTEED** (§4, confirmé par lecture directe de `autoAssignOrder()` — aucune préférence, aucune garde).
- **ORIGINAL ORDER PROPERLY CLOSED** = **PARTIAL** — statut correctement `cancelled` et raison enregistrée, mais historique dégradé (pas de `datetime`, pas de `history_data`) et **zéro notification** à qui que ce soit (§2).
- **RETURN ORDER FINANCIALS** = **UNSAFE** — aucune donnée financière garantie/cohérente par le backend (tout vient de Flutter sans vérification), et risque de crash fatal non intercepté à la complétion si aucun `Payment` n'a jamais été créé pour elle (§6).
- **AUTO-ASSIGN V2 CAN REUSE THIS FLOW** = **YES WITH CHANGES** — la structure (nouvelle commande liée par `parent_order_id`, réutilisation de `autoAssignOrder()`) est un point de départ correct, mais V2 doit explicitement décider et coder : (1) préférence/priorité du livreur physique pour la course retour, (2) garantie qu'un `Payment` cohérent existe avant que la commande retour puisse atteindre `completed`, (3) notification réelle (via `saveOrderHistory()`, pas un `OrderHistory::create()` brut) pour l'annulation de l'original dans ce flux spécifique.

## 9. Sortie terminal (résumé)

AFTER-PICKUP RETURN AUDIT

ORIGINAL
- resulting status: `cancelled` (écrit directement, `reason` enregistrée)
- refund: NON — `walletTransactionCancelled()` jamais appelée dans ce flux
- driver earning: aucun mouvement (ni crédit ni débit) à ce stade
- history/notification: historique créé mais dégradé (pas de `datetime`, pas de `history_data`) ; **aucune notification envoyée** (push/email/SMS) car `saveOrderHistory()` n'est pas utilisée ici

RETURN ORDER
- new order created: YES, nouvel id auto-incrémenté
- initial status: `create` **sauf si** `payment_type` ∈ {online, wallet} → alors `pending` (invisible, non auto-assigné tant qu'aucun `payment-save` ne la fait avancer)
- assigned driver: déterminé par `autoAssignOrder()` normal (ville/rayon/charge/proximité) — **pas** garanti être le livreur qui a le colis
- parent link: `parent_order_id` = ce que Flutter envoie, colonne réelle exploitée côté admin/API
- auto-assign triggered: YES, sans aucune condition spéciale liée au retour

FINANCIAL
- client: aucun remboursement automatique de l'original ; aucun débit garanti pour le retour (tout dépend de Flutter)
- driver: gain original conservé tel quel ; gain retour uniquement si/quand la commande retour est complétée ET qu'un `Payment` existe pour elle
- Veloxi: pas de double-commission par construction, mais pas de vérification de cohérence non plus

CRITICAL
- same physical driver guaranteed: **NO**
- original properly closed: **PARTIAL** (statut correct, historique/notification dégradés)
- main risk: commande retour bloquée en `pending` invisible (paiement online/wallet) OU commande retour complétée sans `Payment` associé → crash fatal non intercepté dans `walletTransactionCompleted()`

VERDICT
- flow: KEEP + HARDEN (structure réutilisable, mais financièrement et opérationnellement UNSAFE en l'état)
- reusable for Auto-Assign V2: YES WITH CHANGES

NEXT
- décision produit à trancher avant V2 : le livreur physiquement en possession du colis doit-il être **prioritaire ou automatiquement assigné** à la course retour (au lieu de repasser par l'algorithme normal) ? C'est la seule question produit, le reste (notifications, `Payment` manquant) relève de corrections techniques déjà identifiées avec preuve.

code modified: NO
DB modified: NO
production touched: NO

---

**Rappel** : ce document est un audit READ-ONLY. Aucune des observations ci-dessus n'a été corrigée. Aucune règle, aucun statut, aucun mécanisme n'a été modifié dans le code ou la base de données.

---

# Véloxi — Mini-audit : transition Driver `courier_assigned → active` avant pickup

Statut : **READ-ONLY**. Aucun fichier de code métier modifié. Aucune donnée DB modifiée. Aucun accès production.

Périmètre strict : comprendre ce qui fait passer une course de `courier_assigned` à `active`, côté Driver, avant `courier_picked_up`. Le parcours Assigné → Livré reste FROZEN, non ré-audité dans son ensemble. Question produit unique : acceptation explicite (A), simple bouton "démarrer" (B), changement automatique (C), ou autre (D) ?

## Limite majeure — re-confirmée

Recherche exhaustive refaite avant ce mini-audit :
```
find . -iname "pubspec.yaml" -not -path "*/vendor/*"   → aucun résultat
find . -iname "*.dart" -not -path "*/vendor/*"          → aucun résultat
```
**Toujours aucun code Flutter dans ce dépôt** (cohérent avec les audits précédents de ce même document). Les sections 1, 2 (partie écran/bouton), 3 (boutons réels, timer visuel, comportement app fermée), et 5 (appel réseau réel tracé dans le code Flutter) **ne peuvent pas être auditées depuis ce dépôt** — je ne les invente pas. Ce qui suit documente précisément ce qui est prouvable côté backend, et distingue explicitement le prouvé de l'inconnu, comme demandé en §6 de la consigne.

**Recommandation inchangée** : obtenir le dépôt Flutter driver pour trancher avec certitude ce mini-audit (écran affiché, libellé du bouton, présence d'un timer, comportement app fermée, endpoint réseau réellement appelé).

## 1-2. Écran Flutter Driver sur `courier_assigned` / bouton déclencheur — NON AUDITABLE (voir ci-dessus)

## 3. Ce qui EST prouvable depuis le backend seul

**Aucun endpoint dédié n'existe pour la transition `courier_assigned → active`.** Recherche exhaustive dans tous les fichiers déjà cartographiés par les audits précédents de ce document :

- `OrderController::action()` (`order-action`, `app/Http/Controllers/OrderController.php:483-561`) — seuls 3 `type` sont gérés : `courier_assigned`, `courier_departed`, `completed`. **Aucun `type == 'active'` n'existe dans ce switch.** Donc `action()` ne peut pas être le mécanisme dédié à cette transition précise (sauf si le Flutter envoie un `type` non reconnu qui tomberait dans le vide — auquel cas rien ne se passerait du tout, ni statut ni historique).
- Donc, par élimination, le passage à `active` **doit nécessairement transiter par un des deux endpoints génériques déjà audités** :
  - `OrderController::update()` (`order-update/{id}`) — `fill($request->all())->update()`, accepte `status=active` sans aucune garde de transition (confirmé dans l'audit annulation/réassignation précédent, §8 de ce document).
  - `API\OrderController::orderStatusUpdate()` (`order-status/{id}`) — `$order->status = $request->input('status'); $order->save();`, même absence totale de garde.
- **Lequel des deux le Flutter utilise réellement : NON DÉTERMINABLE depuis ce dépôt** (§5 de la demande — l'appel réseau réel ne peut être tracé sans le code Flutter). C'est exactement la même incertitude déjà signalée dans l'audit annulation/réassignation pour le cas `cancelled` — elle s'étend ici à `active`.
- **Effet de bord backend selon le endpoint utilisé** : si c'est `order-update/{id}`, la liste `allowedStatuses` de `OrderController.php:390-399` **inclut `active`** → une ligne d'historique est créée (`saveOrderHistory(['history_type'=>'active', ...])`), ce qui déclenche le cas `active` de `app/Helpers/helper.php:1078-1106` (email au client si `order_active_mail` activé, pas de SMS, pas de push explicite en dehors du mécanisme générique de fin de fonction). Si c'est `order-status/{id}`, **aucun effet de bord, aucune notification, aucun historique** (déjà établi comme comportement générique de ce endpoint dans l'audit précédent).

**Bouton REFUSER/ANNULER avant pickup** : aucun endpoint dédié à un "refus" de la course assignée n'a été trouvé dans le backend (confirmé et déjà documenté en détail dans l'audit annulation/réassignation, §5 et §10-A/C de ce document : seul le retry manuel `order-auto-assign` permet une sortie indirecte, sans garantie de cumulativité de `cancelled_delivery_man_ids`). Rien de nouveau à ajouter ici — le mécanisme est identique quel que soit le moment précis avant pickup.

**Timeout / acceptation automatique après X secondes / notification nécessitant réponse** : **aucun mécanisme de ce type n'existe côté backend.** Recherche exhaustive dans les Console Commands planifiés (`app/Console/Kernel.php`) : le seul job planifié pertinent au cycle de vie des commandes est `order:autocancel` (`OrderAutoCancelCommand`, déjà documenté dans l'audit auto-assign de ce document), qui **ne s'applique qu'aux commandes `status=='create'`** — il ne touche jamais `courier_assigned`. **Aucun cron, job ou scheduler ne surveille une commande restée en `courier_assigned` trop longtemps.** Si un timeout ou une ré-assignation automatique après un délai existe, ce ne peut être que côté Flutter (non vérifiable, §0) — le backend seul n'offre aucun filet de ce type.

**Si le Driver ferme l'app sans agir** : depuis le backend seul, rien ne se passe automatiquement — la commande reste `courier_assigned` indéfiniment (cohérent avec le constat déjà établi dans l'audit lifecycle de ce document : "Aucun mécanisme, nulle part dans le projet... ne traite les statuts `courier_assigned`..."). Le comportement réel de l'app (reconnexion, notification renvoyée, etc.) n'est pas auditable ici.

**`cancelled_delivery_man_ids` construit côté Flutter** : non auditable (§0). Ce qui est prouvé côté backend (déjà établi dans l'audit annulation/réassignation, §4 de ce document, reconfirmé ici sans nouvelle recherche) : le backend **écrase** systématiquement cette colonne avec exactement le contenu du payload reçu à chaque appel — il ne fusionne jamais avec la valeur déjà persistée. Que ce soit cumulatif ou non dépend à 100 % de ce que le Flutter construit et envoie ; le backend ne le garantit dans aucun cas.

## 4. Workflow reconstitué — branches réellement prouvées

```
AUTO-ASSIGN (autoAssignOrder(), OrderTrait.php:16-84)
    ↓
status = courier_assigned, delivery_man_id = X
    ↓ [historique 'courier_assigned' + notification client+driver, saveOrderHistory()]
    ↓
[QUE VOIT / FAIT LE DRIVER ?]  ← NON AUDITABLE (pas de code Flutter, §0)
    ↓
   ... un appel à order-update/{id} OU order-status/{id} avec status=active
   ... (le mécanisme précis déclencheur — bouton, timer, ou automatique — est inconnu)
    ↓
status = active
    ↓ [SI order-update : historique 'active' + email client si activé. SI order-status : rien.]
    ↓
status = courier_picked_up (hors périmètre de ce mini-audit, cycle déjà FROZEN)
```

**Branches alternatives réellement prouvées avant `courier_picked_up`** (toutes déjà documentées en détail dans l'audit annulation/réassignation de ce document, non redétaillées ici) :
- Retry manuel `order-auto-assign` → nouvelle recherche de livreur, sans garde de statut (peut techniquement s'exécuter même depuis `courier_assigned`).
- Annulation via `order-update` (remboursement complet si `walletTransactionCancelled` déclenchée) ou via `order-status` (zéro effet de bord) — les deux acceptent `status=cancelled` sans vérifier que la commande est encore `courier_assigned`.
- `action()` avec `type=courier_assigned` et `delivery_man_id` déjà rempli → `courier_transfer` (réassignation manuelle admin, notifie uniquement le nouveau livreur).

Aucune autre branche n'a été trouvée dans le code backend entre `courier_assigned` et `courier_picked_up`.

## 5. Endpoint réellement utilisé par Flutter

**NON DÉTERMINABLE depuis ce dépôt** (§0, §3). Ce qui est établi avec certitude côté backend : **deux chemins possibles existent et coexistent**, avec des effets de bord radicalement différents (historique+email vs rien du tout) — exactement le même problème déjà signalé pour l'annulation dans l'audit précédent. Cette incertitude s'applique identiquement ici.

## 6. `active` signifie-t-il réellement "Driver a accepté la course" ?

**Ce qui est prouvé par le code (3 indices croisés, aucune extrapolation) :**

1. **Dashboard ADMIN** (`app/Http/Controllers/HomeController.php:142`) :
   ```php
   'total_accepetd_order' => $totalAcceptedOrderQuery->where('status', 'active')->count(),
   ```
   Le nom de la clé (`total_accepetd_order`, coquille pour "accepted") assimile explicitly `status=='active'` à une commande **acceptée**.

2. **Dashboard DRIVER** (`app/Http/Controllers/API/DashboardController.php:255`) :
   ```php
   $data['pending_order'] = $pendingOrder->where('status', 'courier_assigned')->count();
   ```
   `courier_assigned` est étiqueté **`pending_order`** (en attente) côté API consommée par le mobile — cohérent avec l'idée qu'une action du driver est attendue à ce stade, sans préciser laquelle.

3. **Message client envoyé à l'entrée en `active`** (`resources/lang/en/message.php:631`, utilisé par `saveOrderHistory()` cas `active`) :
   ```php
   'order_active' => 'Delivery Person is on the way. Ready with your courier',
   ```
   Ce texte décrit un livreur **déjà en route vers le point de pickup**, pas seulement "a cliqué accepter". Sémantiquement plus proche d'un **B (bouton "démarrer"/"en route")** que d'un simple **A (accusé de réception passif)**.

**Ce qui reste ambigu (non tranché par le code)** :
- Les indices 1 et 3 pointent dans des directions légèrement différentes : le dashboard admin parle d'"acceptation" (un accord/accusé), le message client parle de "en route" (un déplacement déjà commencé). Le code ne permet pas de trancher si `active` correspond à un geste d'acceptation isolé (A) suivi automatiquement d'un départ, ou si "accepter" et "démarrer" sont **fusionnés en une seule et même transition** côté Flutter faute de statut intermédiaire dédié dans `orders.status` (aucun statut du type `courier_accepted` n'existe dans la liste exhaustive déjà établie dans l'audit lifecycle de ce document : `draft, pending, create, courier_assigned, active, courier_picked_up, courier_departed, courier_arrived, delayed, reschedule, completed, cancelled, failed`).
- Rien dans le backend ne prouve si la transition est déclenchée par un geste explicite du driver (bouton) ou automatiquement (ex. dès que le driver ouvre l'écran de la course, ou dès que sa position GPS bouge) — cette question ne peut être tranchée que par le code Flutter (§0).

## SORTIE ATTENDUE

DRIVER ACCEPTANCE AUDIT

ASSIGNED
- screen: NON AUDITABLE (pas de code Flutter dans ce dépôt)
- driver sees: NON AUDITABLE
- explicit acceptance required: **UNCLEAR** (aucun statut DB intermédiaire dédié à une "acceptation" distincte d'un "démarrage" — voir §6)

TRANSITION
- user action: NON AUDITABLE côté Flutter ; côté backend, aucun endpoint dédié n'existe pour cette transition précise (pas de `type=='active'` dans `action()`)
- resulting status: `active`
- endpoint: `order-update/{id}` OU `order-status/{id}` — **lequel réellement, indéterminable depuis ce dépôt** (§5)
- automatic: **NON DÉTERMINABLE** — aucun mécanisme automatique de ce type n'existe côté backend ; si c'est automatique, ce ne peut être que côté Flutter

REJECT BEFORE PICKUP
- exists: PARTIEL — pas d'endpoint dédié "refuser" ; seul le retry manuel `order-auto-assign` permet une sortie indirecte (déjà documenté en détail dans l'audit annulation/réassignation de ce document)
- user action: NON AUDITABLE côté Flutter
- endpoint: `order-auto-assign` → `OrderController::autoAssignCancelOrder()`
- reassign triggered: OUI si un livreur éligible est trouvé, sans aucune garde sur le statut courant de la commande
- cancelled_delivery_man_ids behavior: **écrasé à chaque appel côté backend** (jamais fusionné avec la valeur déjà persistée) — cumulatif uniquement si le Flutter le construit lui-même ainsi (non vérifiable, §0)

TIMEOUT
- Flutter timeout exists: NON AUDITABLE (pas de code Flutter)
- automatic reassignment exists: **NON côté backend** — aucun cron/job ne surveille les commandes `courier_assigned` (seul `order:autocancel` existe, et il ne s'applique qu'à `status=='create'`)
- if driver does nothing: la commande reste `courier_assigned` indéfiniment côté backend, sans filet de sécurité

VERDICT
- meaning of `courier_assigned`: étiqueté "pending_order" côté API driver — un statut d'attente d'une action non spécifiée du driver
- meaning of `active`: étiqueté "accepté" côté dashboard admin, mais décrit comme "en route vers le pickup" dans le message envoyé au client — **sens double/fusionné, non tranché par le code** (§6)
- safe point for automatic reassignment: `courier_assigned` (tant que `delivery_man_id` n'a montré aucune activité), car c'est le seul statut déjà couvert conceptuellement par le mécanisme de retry existant (`order-auto-assign`) — mais actuellement sans aucune garde de timeout pour le déclencher automatiquement
- remaining ambiguity: si "accepter" et "démarrer vers le pickup" sont censés être deux gestes produits distincts, le schéma actuel de `orders.status` ne peut pas les représenter séparément — un seul statut (`active`) couvre les deux

NEXT
- décision produit unique nécessaire avant Auto-Assign V2 Point 5 : la course doit-elle avoir un **statut d'acceptation explicite distinct** du statut "en route" (ex. séparer "accepté" de "active"/"en route"), ou le produit assume-t-il volontairement que ces deux gestes sont fusionnés en une seule transition `courier_assigned → active` ? Cette décision conditionne directement où placer le timeout/la ré-assignation automatique de V2 (immédiatement après assignation vs après un délai sans mouvement GPS).

code modified: NO
DB modified: NO
production touched: NO

---

**Rappel** : ce document est un audit READ-ONLY. Aucune des observations ci-dessus n'a été corrigée. Aucune règle, aucun statut, aucun mécanisme n'a été modifié dans le code ou la base de données.

---

# Véloxi — Auto-Assign V2 — Plan technique d'implémentation

Statut : **PLAN UNIQUEMENT. Aucun code métier écrit. Aucune donnée modifiée. Aucune production touchée.**

Ce plan s'appuie exclusivement sur les audits déjà réalisés dans ce document (Auto-Assign actuel, cycle de vie des statuts, annulation/réassignation, retour après pickup, transition `courier_assigned → active`) et sur les Points 1 à 5 validés fonctionnellement par le produit. Ces points ne sont pas rediscutés ici sauf ambiguïté strictement bloquante pour coder (§N). Le parcours Driver Assigné → Livré reste FROZEN — chaque proposition ci-dessous est explicitement évaluée sous l'angle "risque de régression sur ce parcours".

## A. Architecture proposée

**Principe directeur** : un seul point d'entrée logique, appelé identiquement depuis tous les déclencheurs listés dans la Mission (création/paiement, retry périodique, refus Driver, timeout, Driver disponible, capacité libérée, GPS redevenu valide). Aujourd'hui, la logique d'assignation est dupliquée/éparpillée entre `OrderTrait::autoAssignOrder()`, `OrderTrait::nearByDeliveryman()`, et appelée directement depuis 3 endroits différents de `OrderController::store()` et depuis `autoAssignCancelOrder()` — sans jamais passer par un point central.

Proposition : extraire un **service unique** (nouvelle classe, ex. `App\Services\AutoAssignEngineV2`), avec une seule méthode d'entrée publique (ex. `attempt(Order $order)`), interne à 3 étapes séquentielles :

1. **Résolution des candidats** (Points 1+2) — construit la liste des livreurs éligibles pour CETTE commande à CET instant (statut compte, rôle, vérifications, toggle Disponible, fraîcheur GPS, ville/zone, véhicule, rayon courant de la commande, capacité < MAX_ACTIVE_ORDERS, exclusions persistantes).
2. **Sélection** (Point 3) — charge minimale d'abord, puis groupe de proximité (tolérance configurable), puis équité (`last_assigned_at` le plus ancien dans le groupe).
3. **Écriture atomique** (Point E) — verrouille la commande, revérifie son statut, assigne ou échoue proprement, journalise le résultat (Point J).

`OrderTrait::autoAssignOrder()` et `nearByDeliveryman()` : **ADAPT progressif**, pas de suppression immédiate. Le plan de phasage (§L) prévoit de faire pointer ces deux méthodes vers le nouveau service en interne, pour que les 3 appelants existants (`store()` x2 branches, `autoAssignCancelOrder()`) bénéficient de V2 sans que leur signature change — limite le risque de régression sur les points d'entrée déjà FROZEN/documentés.

**Déclenchement événementiel** (Point 4, seconde partie) : utiliser les **Events/Listeners natifs Laravel** déjà disponibles dans la stack (aucune dépendance nouvelle) — ex. `DriverBecameAvailable`, `DriverCapacityFreed`, `DriverLocationRefreshed`, chacun déclenchant un appel au moteur pour les commandes actuellement en recherche compatibles avec ce livreur. C'est la façon la plus simple, avec le stack actuel (`QUEUE_CONNECTION=sync`, voir §D), d'obtenir une réaction "immédiate" sans construire une architecture de message queue qui n'existe pas aujourd'hui.

## B. DB / configuration

| Élément | Statut | Détail |
|---|---|---|
| `users.last_location_update_at` (datetime) | **KEEP** | Colonne déjà existante et castée `datetime` (`app/Models/User.php:36,62`) — couvre exactement le besoin GPS_MAX_AGE du Point 1. Aucune nouvelle colonne GPS nécessaire. |
| `users.status` (integer) | **KEEP, ne pas réutiliser pour disponibilité** | Conforme à la règle produit : reste un statut de compte, pas de disponibilité temps réel. |
| `users.is_available` (ou nom équivalent, boolean) | **ADD** | N'existe pas actuellement (absent du `$fillable` de `User.php`). Nécessaire pour le toggle Disponible explicite du Point 1. |
| Timestamp dédié à la proposition (ex. `orders.assignment_proposed_at`) | **ADD, ne pas réutiliser `assign_datetime`** | `assign_datetime` existe déjà (`orders`, `Order.php:52`) mais est **déjà utilisé pour l'affichage admin** ("Assign date" dans 3 DataTables : `OrderDataTable.php:133`, `OrderPrintDataTable.php:123`, `ClientOrderDataTable.php:125`) et touché par le cas `courier_transfer`. Le réutiliser pour une mesure de timeout critique en concurrence (§F) mélangerait une donnée d'affichage avec une donnée de contrôle — voir détail §F. |
| `orders.search_started_at` | **ADD** | Nécessaire pour mesurer `MAX_INITIAL_SEARCH_DURATION` (5 min) indépendamment des tentatives individuelles. |
| `orders.search_radius_current` | **ADD** | Rayon courant de la recherche pour cette commande — nécessaire pour le retry progressif (Point 4) et l'observabilité (§J). |
| `orders.search_retry_count` | **ADD** | Compteur de tentatives — observabilité + condition d'arrêt/élargissement. |
| `orders.search_status` (enum-like string : `searching`/`proposed`/`found`/`exhausted`/`cancelled_by_client`) | **ADD** | État de la recherche V2, **distinct de `orders.status`** — évite de surcharger encore la colonne `status` déjà en free-text non contrainte (déjà signalé UNSAFE dans l'audit annulation/réassignation, §8 de ce document). Garder `orders.status` pour le cycle de vie métier existant (create/courier_assigned/active/...), et `search_status` comme métadonnée interne du moteur V2 — ne touche pas au FROZEN. |
| `orders.cancelled_delivery_man_ids` | **HARDEN** | Colonne conservée telle quelle (`text`, JSON manuel) — voir §E pour la correction d'accumulation. Pas de migration de schéma nécessaire, uniquement un changement de logique d'écriture. |
| `users.last_assigned_at` | **ADD** | Nécessaire pour l'équité (Point 3, étape 7) — n'existe pas actuellement sur `users`. |
| Table de configuration V2 (nouvelle, ou extension de `app_settings`) | **ADD (probable extension de `app_settings`)** | `app_settings` existe déjà et centralise `auto_assign`, `distance`, `distance_unit` (déjà utilisés par le moteur actuel). Ajouter en colonnes : `max_active_orders`, `initial_search_radius`, `search_radius_step`, `max_search_radius`, `auto_assign_retry_interval`, `close_candidate_tolerance`, `assignment_response_timeout`, `max_initial_search_duration`, `gps_max_age`. **Ne pas créer de nouvelle table** pour ça — `app_settings` est un singleton déjà lu partout (`AppSetting::first()`), cohérent avec l'existant. |
| Modèles concernés | — | `User` (ADAPT : fillable + casts), `Order` (ADAPT : fillable + casts), `AppSetting` (ADAPT : fillable), nouveau `AutoAssignEngineV2` (ADD, service, pas un modèle Eloquent). |
| Migrations probables | — | 1 migration `users` (is_available, last_assigned_at), 1 migration `orders` (assignment_proposed_at, search_started_at, search_radius_current, search_retry_count, search_status), 1 migration `app_settings` (les 9 réglages listés ci-dessus). 3 migrations, additives uniquement (`nullable()`/valeurs par défaut), zéro colonne existante modifiée ou supprimée — conforme à "minimiser les régressions sur le parcours FROZEN". |
| Scheduler/job | Voir §D | Nécessaire, mais l'infrastructure actuelle ne le supporte pas nativement à la cadence demandée (30s) — détaillé §D. |

## C. Moteur d'assignation — pseudo-workflow technique

```
AutoAssignEngineV2::attempt(Order $order)

  1. GARDE D'ENTRÉE (avant tout calcul)
     - relire $order depuis la DB (pas l'instance en mémoire, pour éviter un état périmé)
     - si $order->status n'est plus dans un état "cherchable" (ex. déjà courier_picked_up,
       déjà cancelled, déjà completed) → ABANDONNER silencieusement, journaliser la raison (§J)
     - c'est la garde qui MANQUE aujourd'hui dans autoAssignOrder() (déjà signalé §8 de
       l'audit annulation/réassignation) — première correction structurelle de V2

  2. RÉSOLUTION DES CANDIDATS (Points 1+2)
     - requête unique sur `users` : user_type=delivery_man, vérifications de compte,
       is_available=1, last_location_update_at >= now()-GPS_MAX_AGE, ville/zone compatible,
       véhicule compatible si requis, dans le rayon COURANT de $order (search_radius_current)
     - calcul de active_count par candidat = COUNT(orders) WHERE delivery_man_id=candidat
       AND status IN (courier_assigned, active, courier_picked_up, courier_departed,
       courier_arrived)  ← définition EXPLICITE demandée par le Point 2, remplace le
       whereNotIn() générique actuel
     - exclure les candidats déjà dans orders.cancelled_delivery_man_ids (liste fusionnée,
       voir §E) pour CETTE commande

  3. SÉLECTION (Point 3)
     - min(active_count) parmi les candidats restants → sous-ensemble A
     - distance de chacun au pickup → nearest_distance = min(distance) dans A
     - groupe de proximité = A ∩ { distance <= nearest_distance + CLOSE_CANDIDATE_TOLERANCE }
     - dans ce groupe, choisir users.last_assigned_at le plus ancien (NULL = jamais assigné,
       priorité maximale)
     - si aucun candidat → passer à l'étape 5 (RÉSULTAT NÉGATIF)

  4. ÉCRITURE ATOMIQUE (voir §E pour le détail transactionnel)
     - dans une transaction : verrouiller la ligne order, revérifier son statut ET sa capacité
       du candidat choisi, écrire delivery_man_id + status=courier_assigned +
       assignment_proposed_at=now() + search_status=proposed, incrémenter
       users.last_assigned_at=now() pour le candidat
     - si le verrou échoue ou la revérification échoue (capacité dépassée entre temps,
       commande déjà prise) → ne PAS écrire, relancer une sélection (retour étape 2/3)
       avec le candidat fautif exclu de cette tentative
     - historique + notifications : réutiliser saveOrderHistory() (KEEP) — cas
       'courier_assigned' déjà correct (§9 de l'audit annulation/réassignation)

  5. RÉSULTAT NÉGATIF (aucun candidat trouvé à ce rayon)
     - incrémenter search_retry_count, élargir search_radius_current (Point 4),
       search_status reste 'searching'
     - si search_started_at + MAX_INITIAL_SEARCH_DURATION dépassé → search_status='exhausted',
       déclencher la notification client (§H)
     - ne PAS toucher orders.status (reste 'create') — cohérent avec le comportement actuel
       déjà documenté (audit auto-assign initial, §6)
```

Ce pseudo-workflow est appelé **identiquement** par tous les déclencheurs (§A) — seule la garde d'entrée (étape 1) filtre naturellement les appels non pertinents (ex. un événement "Driver disponible" déclenche `attempt()` pour toutes les commandes en `search_status='searching'` compatibles, chacune repasse par la garde).

## D. Retry / scheduler — état réel de l'infrastructure actuelle

**Vérifié directement dans la configuration du projet** (pas supposé) :
```
.env : QUEUE_CONNECTION=sync   CACHE_DRIVER=file   REDIS_HOST=127.0.0.1 (présent mais...)
composer.json : aucun package "predis" ni "laravel/horizon" installé
database/migrations : create_failed_jobs_table présent, MAIS AUCUNE migration "jobs"
  (celle générée par `php artisan queue:table`) — absente
app/Console/Kernel.php : scheduler Laravel déjà actif en production (order:autocancel
  toutes les 5 min, confirmé par l'audit auto-assign initial) → le cron système
  `* * * * * php artisan schedule:run` est donc déjà configuré et fonctionnel
```

**Conclusion directe** : `QUEUE_CONNECTION=sync` signifie que **tout job "dispatché" aujourd'hui s'exécute immédiatement et de façon synchrone dans la requête HTTP courante** — il n'existe **aucun worker de queue persistant** actuellement. `REDIS_HOST` est configuré dans `.env` mais **aucun client Redis n'est installé** (`predis` absent de `composer.json`, pas de vérification possible de l'extension PHP `phpredis` depuis ce dépôt) — Redis n'est donc **pas réellement exploitable par Laravel aujourd'hui** sans ajout de dépendance.

**Le rythme de 30 secondes demandé par le Point 4 n'est PAS supporté nativement par le scheduler Laravel standard**, dont la granularité minimale fiable est la minute (le cron système appelle `schedule:run` une fois par minute ; Laravel peut ensuite dérouler plusieurs exécutions dans ce même processus via `->everyMinute()` combiné à un `sleep()` interne, mais c'est une pratique fragile et déconseillée en production — un run qui dépasse la minute bloque le suivant, et `withoutOverlapping()` empêcherait justement ce chevauchement).

**Option recommandée (compatible stack actuel, sans sur-engineering)** :
1. **Passer `QUEUE_CONNECTION` de `sync` à `database`** (ajouter la migration `jobs` manquante) — c'est le changement d'infrastructure minimal, déjà supporté nativement par Laravel/MySQL, sans nouvelle dépendance externe (pas besoin de Redis/Horizon pour démarrer).
2. **Ajouter un worker persistant** (`php artisan queue:work` géré par Supervisor ou équivalent) — **c'est un changement d'infrastructure serveur, pas seulement applicatif**, à signaler explicitement à l'équipe ops : rien de tel n'existe aujourd'hui.
3. Le job de retry lui-même : plutôt qu'un scheduler à 30s (irréaliste avec Laravel scheduler seul), utiliser un **job auto-réarmant** — chaque exécution du job de retry, à la fin, se re-dispatch lui-même avec `delay(30)` s'il reste des commandes en `search_status='searching'` sous `MAX_INITIAL_SEARCH_DURATION`. Ce pattern ne nécessite qu'un worker actif (étape 2), pas de scheduler à haute fréquence.
4. Le scheduler Laravel existant (`Kernel.php`) garde son rôle actuel (`order:autocancel` toutes les 5 min, **KEEP, non touché**) + un nouveau job planifié à la minute (`->everyMinute()`) qui sert uniquement de **filet de secours** : relance tout job de retry auto-réarmant qui se serait arrêté anormalement (ex. worker redémarré). Pas la mécanique principale, juste une garantie de reprise.

**Si l'ajout d'un worker persistant est refusé/reporté**, alternative dégradée à signaler comme compromis explicite : garder le scheduler à la minute, ce qui revient à un retry réel toutes les ~60s plutôt que 30s — **écart direct avec la règle produit**, à faire valider explicitement si l'infra ne peut pas évoluer avant V2 (voir §N).

## E. Concurrence / atomicité

**Compatible avec le stack actuel sans nouvelle dépendance** : utiliser les **verrous de ligne MySQL natifs** (`lockForUpdate()` dans une transaction Eloquent/DB), déjà supportés par `DB_CONNECTION=mysql` sans rien ajouter. Pas besoin de `Cache::lock()` (qui fonctionnerait aussi avec `CACHE_DRIVER=file` via `flock()`, mais uniquement de façon fiable sur un serveur unique — le verrou DB est plus robuste si l'infra scale un jour sur plusieurs serveurs applicatifs).

- **Ce qui doit être transactionnel** : l'étape 4 du moteur (§C) dans son intégralité — lecture verrouillée de la commande + revérification de son statut + revérification de la capacité du candidat + écriture. Tout dans une seule transaction DB (`DB::transaction()`), comme `OrderController::update()` le fait déjà partiellement (`DB::beginTransaction()`, déjà présent dans le code actuel — **KEEP le pattern**, il existe déjà dans le projet).
- **Lignes à verrouiller** : la ligne `orders` concernée (`Order::where('id', $id)->lockForUpdate()->first()` à l'intérieur de la transaction) — empêche deux exécutions concurrentes du moteur de lire un statut périmé avant d'écrire.
- **Empêcher deux workers de prendre la même commande** : le verrou de ligne sur `orders` suffit — la seconde exécution concurrente attend le verrou, puis relit un statut déjà `courier_assigned` par la première, et abandonne proprement (retour à l'étape 1, garde d'entrée).
- **Empêcher deux commandes simultanées de dépasser MAX_ACTIVE_ORDERS pour le même livreur** : c'est le cas le plus délicat — verrouiller uniquement la ligne `orders` ne protège pas contre deux commandes DIFFÉRENTES assignant le même livreur en parallèle. Nécessite de recompter `active_count` **à l'intérieur de la même transaction verrouillée**, juste avant l'écriture finale (déjà prévu à l'étape 4 du moteur) — la revérification post-verrou est la protection, pas un verrou sur `users` (verrouiller la ligne `users` serait plus restrictif et risquerait des deadlocks avec d'autres écritures utilisateur non liées à l'assignation).
- **Idempotence des retries** : chaque exécution du moteur commence par relire l'état réel (`search_status`, `orders.status`) avant d'agir — un retry qui s'exécute deux fois sur la même commande (ex. double déclenchement événementiel) ne produit pas de double effet, car la seconde exécution trouve `search_status` déjà changé par la première et s'arrête à la garde d'entrée.

## F. Timeout proposition (`courier_assigned` → 60s)

**Ne pas utiliser `updated_at`** (déjà écarté par la consigne produit — cohérent, `updated_at` bouge à chaque `fill()->update()` quel que soit le champ modifié, y compris par des endpoints sans rapport, déjà démontré non fiable dans l'audit annulation/réassignation §8).

**Ne pas réutiliser `assign_datetime`** — raison précise (voir aussi §B) : cette colonne est déjà un champ d'affichage admin consommé par 3 `DataTables`. La conserver pour son usage actuel (KEEP) et créer `orders.assignment_proposed_at` (ADD) dédié exclusivement au calcul du timeout, jamais lu/modifié ailleurs que par le moteur V2. Sépare clairement "donnée de reporting" et "donnée de contrôle critique en concurrence" — exactement la distinction que la consigne demande de trancher.

**Mesure du timeout** : un check déclenché soit par le même mécanisme de retry auto-réarmant (§D) — à chaque exécution, avant de chercher de nouveaux candidats, vérifier d'abord s'il existe des commandes `status='courier_assigned' AND assignment_proposed_at < now() - ASSIGNMENT_RESPONSE_TIMEOUT` et les traiter comme des refus implicites (retour à la recherche, §Point5).

**Race condition `T+59.9 accepte / T+60 timeout`** : résolue par le même mécanisme d'atomicité que §E — le check de timeout et l'acceptation du driver (`order-update`/`order-status` avec `status=active`) doivent TOUS LES DEUX passer par une écriture transactionnelle avec `lockForUpdate()` sur la ligne `orders`, et **tous les deux revérifier `orders.status == 'courier_assigned'` juste avant d'écrire** (le timeout ne fait rien si le statut a déjà changé entre-temps ; l'acceptation ne fait rien si le statut a déjà été remis en recherche). Le verrou de ligne MySQL garantit qu'une seule des deux écritures gagne, l'autre trouve un état déjà changé après avoir obtenu le verrou et abandonne. **Aucun nouveau mécanisme nécessaire** — c'est directement une application du pattern déjà décrit en §E, pas un cas spécial.

## G. Flutter Driver — plan uniquement (aucun code)

Rappel : le comportement Flutter actuel (§ mini-audit "transition courier_assigned → active" de ce document) reste partiellement non auditable en détail (pas de code Flutter dans ce dépôt), mais le Point 5 de la consigne confirme désormais que `courier_assigned` = proposition avec ✓/✕, et ✓ appelle `order-update/{id}` avec `status=active`. Le plan V2 doit **préserver ce comportement existant** (FROZEN) et y ajouter, sans le réécrire :

- **Toggle Disponible** : nouvel état UI persistant (probablement un switch sur l'écran d'accueil driver), appelant un nouvel endpoint API (à créer, ex. `POST driver-availability-toggle`) qui écrit `users.is_available` (§B). Comportement lancement/fermeture app : la règle produit est explicite ("fermer l'app ne doit pas nécessairement désactiver le toggle") — donc c'est un état serveur persistant, pas un simple état mémoire local ; l'app doit le relire au démarrage pour resynchroniser l'UI, pas le réinitialiser.
- **Fraîcheur GPS** : l'app doit continuer d'envoyer sa position régulièrement (mécanisme d'envoi déjà existant puisque `latitude`/`longitude`/`last_location_update_at` sont déjà des champs actifs du modèle `User`) — le plan V2 ne change pas la façon dont Flutter envoie sa position, seulement la façon dont le backend l'utilise (fraîcheur, §C étape 2).
- **✓ / ✕ actuels** : à préserver tels quels comportementalement — ✓ continue d'appeler `order-update/{id}` avec `status=active` (déjà conforme au moteur V2, aucun changement Flutter nécessaire ici). ✕ doit suivre "conceptuellement le même chemin" que le timeout (Point 5) — ceci nécessite un endpoint backend explicite pour le refus manuel (aujourd'hui inexistant en tant que tel, seul `order-auto-assign` sert de sortie indirecte, §5 de l'audit annulation/réassignation) : **ADD** un point d'entrée dédié (ou HARDEN `order-auto-assign` pour qu'il exprime clairement une intention de refus plutôt qu'un simple retry générique) — c'est une décision d'API à trancher (§N), pas seulement du Flutter.
- **Proposition en attente / compte à rebours** : si le produit veut un timer visuel des 60 secondes côté Flutter (non confirmé, non auditable), il doit être alimenté par `assignment_proposed_at` renvoyé par le backend dans le detail de la commande (déjà exposable via `OrderDetailResource`, à étendre, ADAPT).

## H. Flutter Client — plan uniquement (aucun code)

- **Recherche initiale** : état "recherche en cours" affiché tant que `search_status='searching'` (nouveau champ exposé via `OrderResource`/`OrderDetailResource`, ADAPT).
- **Rayon élargi** : pas d'affichage obligatoire du rayon exact au client (détail technique interne), mais l'état reste "recherche en cours" de façon continue — aucun changement d'écran nécessaire entre les paliers de rayon, seulement en cas de dépassement de `MAX_INITIAL_SEARCH_DURATION`.
- **Recherche > 5 minutes** : afficher le message produit déjà spécifié ("Aucun livreur n'est encore disponible") avec les deux choix `[ Continuer la recherche ]` / `[ Annuler ]`, déclenché quand `search_status` passe à `exhausted`.
- **Choix "Continuer"** : ré-arme simplement la fenêtre de recherche côté backend (reset `search_started_at`, garde `search_radius_current` au maximum déjà atteint plutôt que de repartir de `INITIAL_SEARCH_RADIUS` — pas de régression de rayon). Nouvel endpoint nécessaire (ADD, ex. `POST order-search-continue`).
- **Choix "Annuler"** : réutilise le mécanisme d'annulation déjà existant — **mais lequel exactement reste l'ambiguïté déjà signalée** (`order-update` vs `order-status`, §6 de l'audit annulation/réassignation) : ce choix doit explicitement passer par le chemin qui déclenche `walletTransactionCancelled()` pour garantir un remboursement cohérent si un paiement a déjà été pris — **decision à trancher avant de coder cette partie précise** (déjà dans la liste des décisions ouvertes de l'audit précédent, rappelée ici §N).
- **Livreur finalement trouvé** : aucun changement — le flux existant `courier_assigned` (proposition envoyée au driver) reprend normalement, déjà couvert par le FROZEN.
- **Pas de paiement/remboursement Stripe inventé ici** — conforme à la consigne, le plan n'introduit aucune nouvelle logique de paiement, seulement le point d'intégration UI (le bouton "Annuler" doit appeler le mécanisme de remboursement EXISTANT, pas un nouveau).

## I. Back-office — réglages

| Réglage | Configurable au lancement ? | Justification |
|---|---|---|
| `auto_assign` (disponibilité globale) | **OUI** | Existe déjà (`app_settings.auto_assign`), KEEP tel quel. |
| `gps_max_age` (5 min) | **OUI** | Valeur produit explicitement donnée comme "au lancement" — probable besoin d'ajustement post-lancement selon densité réelle de livreurs. |
| `max_active_orders` (5) | **OUI** | Valeur métier centrale, forte probabilité d'ajustement par ville/période de charge. |
| `initial_search_radius` / `search_radius_step` / `max_search_radius` | **OUI, les 3 ensemble** | La consigne signale explicitement que la prod utilise actuellement 40km pour les TESTS et qu'il faut pouvoir configurer différemment test/lancement — ces 3 valeurs sont exactement ce qui doit varier entre les deux environnements. |
| `auto_assign_retry_interval` (30s) | **Configurable, mais avec un plancher technique documenté** | Sa valeur réelle est bornée par l'infrastructure (§D) — le back-office peut l'exposer, mais un plancher (ex. ne pas descendre sous ~30s sans worker dédié correctement dimensionné) doit être documenté pour éviter qu'un admin configure une valeur que l'infra ne peut pas tenir. |
| `close_candidate_tolerance` (500m) | **Pourrait rester constante** | Paramètre fin d'équité, moins susceptible d'ajustement fréquent que les rayons de recherche — à exposer seulement si le produit veut vraiment le faire varier par ville (pas demandé explicitement) ; **recommandation : configurable quand même**, coût d'exposition faible (un seul champ de plus dans `app_settings`), évite un futur aller-retour développeur pour une valeur que le produit changera probablement en observant le comportement réel. |
| `assignment_response_timeout` (60s) | **OUI** | Décision produit sensible (§Point5), susceptible d'ajustement après observation réelle du taux d'acceptation driver. |
| `max_initial_search_duration` (5 min) | **OUI** | Directement lié à l'expérience client affichée (§H), probable ajustement produit. |

**Aucun réglage listé ci-dessus n'est recommandé comme "constante en dur"** — le coût d'exposer un champ supplémentaire dans une table `app_settings` déjà existante (§B) est faible, et tous ont une justification produit raisonnable de varier. Seul `close_candidate_tolerance` est un candidat marginal, mais l'exposer ne complexifie pas le back-office de façon significative (un champ de plus dans un formulaire déjà existant).

## J. Observabilité — minimum viable

Sur la commande (`orders`, déjà couvert par les champs ADD de §B, pas de nouvelle table de logs) :
- `search_status` : recherche en cours / proposée / trouvée / épuisée / annulée par le client
- `search_started_at` : début de la fenêtre de recherche
- `search_retry_count` : nombre de tentatives
- `search_radius_current` : rayon courant
- `assignment_proposed_at` : horodatage de la proposition en cours (si `search_status='proposed'`)
- Livreur actuellement proposé : déjà couvert par `orders.delivery_man_id` existant tant que `status='courier_assigned'`

**Dernière tentative / dernier résultat / raison** : plutôt qu'une nouvelle table de logs dédiée (rejetée comme "surdimensionné" par la consigne), réutiliser le mécanisme d'historique **déjà existant** (`order_histories`, déjà utilisé pour tout le cycle de vie métier) en y ajoutant un `history_type` supplémentaire dédié aux tentatives V2 (ex. `auto_assign_v2_attempt`) avec `history_message` décrivant la raison (candidat trouvé / aucun candidat / capacité dépassée / GPS périmé pour X candidats, etc. — la donnée existe déjà en mémoire à l'étape 2 du moteur, §C, coût marginal de la journaliser). **KEEP/HARDEN le mécanisme existant plutôt que d'en créer un nouveau** — cohérent avec "minimum viable, pas un système de logs surdimensionné".

## K. Migration des données existantes — plan futur, aucune exécution ici

**Séparation stricte demandée, respectée** :
- **Nettoyage historique one-shot** (à planifier séparément, hors de ce document d'implémentation V2) : identifier les commandes actuellement bloquées en `courier_assigned`/`active`/etc. depuis un délai anormal (déjà quantifié comme un problème confirmé dans l'audit lifecycle de ce document, §6 : "un livreur ayant 2 vieilles commandes bloquées ne pourra plus jamais recevoir de nouvelle commande") — un script ponctuel (commande Artisan à écrire dans une phase dédiée, PAS incluse dans le déploiement V2 lui-même) pourrait les repasser à un statut terminal après revue manuelle. **Ne pas exécuter avant que V2 soit en place et validé**, pour ne pas perturber l'observation du comportement V2 avec du bruit historique.
- **Logique V2 empêchant le problème de revenir** : directement couverte par §C étape 2 (définition explicite de `active_count` sur les 5 statuts listés par le Point 2, remplaçant le `whereNotIn()` générique) — une fois V2 en place, une commande bloquée n'occupe plus une capacité indéfiniment de la même façon incontrôlée, MAIS le Point 2 ne couvre explicitement pas `delayed`/`reschedule`/`failed` (signalé comme décision séparée à prendre, non incluse ici) — donc le risque n'est pas totalement éliminé pour ces 3 statuts tant que cette décision produit séparée n'est pas prise (§N).

## L. Phases d'implémentation — petites, testables, arrêtables

**Phase 0 — Infrastructure préalable (bloquante pour tout le reste)**
- Objectif : rendre l'infra capable de supporter un vrai worker de queue.
- Zones concernées : `.env` (QUEUE_CONNECTION), migration `jobs` (`php artisan queue:table`), configuration serveur (Supervisor ou équivalent).
- Migration DB : la table `jobs` uniquement.
- Test manuel : dispatcher un job trivial de test, vérifier qu'il s'exécute en asynchrone sans bloquer la requête HTTP.
- Critère PASS : un job dispatché avec `delay()` s'exécute bien après le délai, pas immédiatement.
- Dépendances : aucune (peut démarrer immédiatement, indépendant du reste).
- Risque de régression : **quasi nul sur le parcours FROZEN** — ce changement n'affecte aucun code métier existant, seulement l'infra.

**Phase 1 — Nouveaux champs DB (sans logique)**
- Objectif : ajouter toutes les colonnes listées en §B, sans encore les utiliser.
- Zones concernées : 3 migrations additives (`users`, `orders`, `app_settings`).
- Test manuel : `php artisan migrate`, vérifier que l'application existante fonctionne toujours à l'identique (aucune colonne existante touchée).
- Critère PASS : parcours FROZEN entièrement inchangé en test manuel (assigner, accepter, livrer une commande normalement).
- Dépendances : aucune.
- Risque de régression : **nul** (colonnes nouvelles, nullable, jamais lues par l'ancien code).

**Phase 2 — Moteur V2 en lecture seule (dry-run)**
- Objectif : construire `AutoAssignEngineV2` complet (candidats, sélection, atomicité) mais **sans qu'il écrive réellement** — logger uniquement ce qu'il AURAIT fait, en parallèle de l'ancien `autoAssignOrder()` qui continue de tourner normalement.
- Zones concernées : nouvelle classe `app/Services/AutoAssignEngineV2.php`, appelée en mode dry-run depuis un unique point de test (pas encore branchée sur les vrais déclencheurs de production).
- Migration DB : aucune nouvelle.
- Test manuel : comparer sur des commandes réelles récentes le choix que V2 AURAIT fait vs ce que l'algorithme actuel a réellement fait — vérifier la cohérence de la logique de sélection sans aucun risque, puisque rien n'est écrit.
- Critère PASS : le moteur dry-run produit des décisions cohérentes avec les règles produit (Points 1-3) sur un échantillon de commandes réelles observées.
- Dépendances : Phase 1.
- Risque de régression : **nul** (aucune écriture réelle).

**Phase 3 — Bascule de l'écriture, sans retry ni timeout**
- Objectif : `autoAssignOrder()`/`nearByDeliveryman()` délèguent réellement à `AutoAssignEngineV2` pour l'écriture (candidats + sélection + atomicité §E), mais **sans encore le retry automatique ni le timeout** — comportement one-shot comme aujourd'hui, juste avec la nouvelle logique de sélection/capacité/atomicité.
- Zones concernées : `OrderTrait.php` (ADAPT, délègue au service), `OrderController::store()` inchangé (appelle toujours `autoAssignOrder()`, qui appelle maintenant V2 en interne).
- Migration DB : aucune nouvelle.
- Test manuel : créer plusieurs commandes simultanément (test de charge manuel simple, ex. 2 onglets/requêtes en parallèle) sur une ville avec peu de livreurs, vérifier qu'aucun livreur ne dépasse `MAX_ACTIVE_ORDERS` et qu'aucune commande n'est assignée deux fois.
- Critère PASS : zéro double-assignation, zéro dépassement de capacité observé sur le test de concurrence manuel.
- Dépendances : Phase 2 validée.
- Risque de régression : **MOYEN — phase la plus sensible du parcours FROZEN** (c'est la première fois que le comportement réel d'assignation change) — à isoler dans son propre déploiement, avec rollback trivial possible (revert du seul point de délégation dans `OrderTrait`).

**Phase 4 — Retry automatique + événements**
- Objectif : activer le job auto-réarmant (§D) et les événements Driver-disponible/capacité-libérée/GPS-valide (§A).
- Zones concernées : nouveau Job Laravel, nouveaux Events/Listeners, déclenchement depuis les endpoints concernés (toggle disponible, complétion de commande libérant de la capacité).
- Migration DB : aucune nouvelle (les champs `search_*` de Phase 1 sont maintenant réellement utilisés).
- Test manuel : créer une commande dans une zone sans livreur disponible, rendre un livreur disponible 1 minute après, vérifier que la commande lui est proposée sans attendre un nouveau `order-save`.
- Critère PASS : assignation déclenchée par l'événement, pas seulement par retry périodique.
- Dépendances : Phase 0 (worker) + Phase 3.
- Risque de régression : **FAIBLE sur le FROZEN** (nouveau comportement additif, le chemin one-shot de Phase 3 continue de fonctionner en parallèle).

**Phase 5 — Timeout `courier_assigned` (60s)**
- Objectif : implémenter §F (timeout + race condition résolue par verrouillage).
- Zones concernées : le job de retry (§D) vérifie aussi les propositions expirées ; endpoint d'acceptation (`order-update`/`order-status`, à confirmer §N) adapté pour la revérification transactionnelle décrite en §F.
- Migration DB : aucune nouvelle.
- Test manuel : assigner une commande de test à un livreur, ne rien faire pendant 60+ secondes, vérifier qu'elle repasse en recherche et que l'ancien livreur est bien exclu (`cancelled_delivery_man_ids` durci, §E).
- Critère PASS : timeout déclenché au bon moment, ancien livreur exclu de la tentative suivante, pas de double-assignation si le driver accepte juste avant l'expiration (test manuel du cas limite si possible).
- Dépendances : Phase 4.
- Risque de régression : **MOYEN** — touche directement le comportement `courier_assigned` du parcours FROZEN (une commande peut maintenant changer de statut sans action driver, ce qui n'existait pas avant) — nécessite un test manuel dédié du cas limite avant activation en production.

**Phase 6 — Hardening `cancelled_delivery_man_ids` + refus manuel explicite**
- Objectif : §E (accumulation serveur, dédoublonnage, correction sérialisation) + endpoint de refus dédié (§G).
- Zones concernées : `Order.php` (accessor/mutator), `AutoAssignEngineV2` (fusion au lieu d'écrasement), nouvel endpoint ou durcissement de `order-auto-assign`.
- Migration DB : aucune (colonne existante, juste la logique qui change).
- Test manuel : refuser une commande deux fois de suite avec deux livreurs différents, vérifier que les deux restent exclus des tentatives suivantes sur cette même commande.
- Critère PASS : liste d'exclusion réellement cumulative, vérifiable en DB.
- Dépendances : Phase 3.
- Risque de régression : **FAIBLE** (comportement corrigé, pas de nouveau chemin critique).

**Phase 7 — Retour après pickup : continuité du livreur physique**
- Objectif : garantir que la commande retour (`cancelorderreturn`) n'est PAS remise en compétition V2, et que le même livreur physique y est forcé (déjà classé KEEP+HARDEN, §8 de la demande — pas de réécriture du flux, seulement l'adaptation ciblée).
- Zones concernées : `OrderController::store()`, bloc `cancelorderreturn` (adaptation ciblée : ne pas laisser `autoAssignOrder`/V2 s'exécuter sur cette commande précise, assigner directement le livreur d'origine).
- Migration DB : aucune nouvelle.
- Test manuel : reproduire un retour après pickup, vérifier que le livreur original est bien celui assigné à la commande retour, sans passage par le moteur V2.
- Critère PASS : livreur retour = livreur original, dans 100% des cas testés.
- Dépendances : Phase 3 (le moteur doit exister pour qu'on puisse explicitement le court-circuiter ici).
- Risque de régression : **FAIBLE**, changement localisé à un seul bloc déjà identifié précisément (audit retour après pickup de ce document).

**Phase 8 — Flutter Client (UI recherche/timeout 5 min)**
- Objectif : §H, écrans recherche en cours / recherche épuisée / continuer / annuler.
- Zones concernées : Flutter client (hors dépôt actuel), nouveaux endpoints `order-search-continue` + exposition `search_status` dans les Resources API.
- Dépendances : Phase 4.
- Risque de régression : **FAIBLE côté backend** (endpoints additifs) — risque normal de développement Flutter, hors périmètre de ce dépôt.

**Phase 9 — Back-office (réglages §I)**
- Objectif : exposer les 9 réglages configurables dans l'admin.
- Zones concernées : vue admin `app_settings`, formulaire existant à étendre (ADAPT, pattern déjà existant pour `auto_assign`/`distance`).
- Dépendances : Phase 1.
- Risque de régression : **nul** (ajout de champs de formulaire admin).

## M. Risques de régression — synthèse transverse

- **Le plus grand risque global** : Phase 3 et Phase 5 sont les seules qui changent un comportement déjà observable par les utilisateurs actuels du parcours FROZEN (la logique de sélection réelle, puis l'apparition d'un timeout qui n'existait pas avant). Toutes les autres phases sont additives ou changent une logique interne déjà non fiable (donc sans "comportement correct" à régresser).
- **Dépendance infra non applicative** (Phase 0) : si elle est refusée/reportée, TOUT le reste du plan de retry/timeout (Phases 4-5) doit être revu à la baisse (granularité minute au lieu de 30s, §D) — c'est une dépendance externe au code, à faire valider tôt.
- **Ambiguïté `order-update` vs `order-status`** (déjà signalée dans 2 audits précédents de ce document) : tant qu'elle n'est pas tranchée, toute phase touchant l'acceptation/le refus/l'annulation (Phases 5, 6, 8) travaille sur une hypothèse non confirmée à 100% — risque de brancher la bonne logique sur le mauvais endpoint.
- **`transferDeliverymanOrder()` stub** (déjà signalé, audit annulation/réassignation) : si un futur développeur Flutter ou back-office suppose qu'il fonctionne réellement, aucune phase de ce plan n'en dépend — mais il reste un piège latent à corriger séparément, hors périmètre V2 strict.

## N. Décisions encore nécessaires (strictement pour coder sans ambiguïté)

Les Points 1 à 5 sont considérés VALIDÉS et ne sont pas rouverts. Seules les décisions suivantes bloquent une implémentation non ambiguë :

1. **Quel endpoint exact pour accepter/refuser/annuler côté API V2** (`order-update` vs `order-status`, déjà signalé dans 2 audits précédents) — nécessaire pour brancher correctement §F (timeout/course de vitesse) et §H (bouton Annuler → bon mécanisme de remboursement).
2. **Politique de capacité pour `delayed`/`reschedule`/`failed`** — le Point 2 exclut explicitement cette décision de son périmètre ; sans elle, §K ("logique V2 empêchant le problème de revenir") reste incomplète pour ces 3 statuts.
3. **Validation infra Phase 0** (worker de queue persistant) — décision d'infrastructure/ops, pas produit, mais bloque directement la faisabilité du rythme de retry à 30s tel que spécifié.
4. **Nom/forme exacte du endpoint de refus manuel driver** (✕) — ADD nouveau endpoint dédié, ou HARDEN `order-auto-assign` existant pour porter cette intention explicitement — les deux sont possibles techniquement, c'est un choix d'API à trancher une fois, pas une ambiguïté produit.

## Sortie terminal (résumé)

AUTO-ASSIGN V2 TECH PLAN

ARCHITECTURE
- engine: service unique `AutoAssignEngineV2`, appelé identiquement par tous les déclencheurs (création, retry, refus, timeout, événements disponibilité/capacité/GPS)
- retry mechanism: job auto-réarmant (`delay(30)`) sur worker de queue persistant, PAS le scheduler Laravel seul (granularité minute insuffisante pour 30s)
- queue required: **OUI — n'existe pas aujourd'hui** (`QUEUE_CONNECTION=sync`, pas de table `jobs`, pas de worker) — c'est un changement d'infra, pas seulement de code
- main DB additions: `users.is_available`, `users.last_assigned_at`, `orders.assignment_proposed_at`, `orders.search_started_at`/`search_radius_current`/`search_retry_count`/`search_status`, 9 réglages dans `app_settings` — `users.last_location_update_at` déjà existant, réutilisé tel quel (KEEP)

ATOMICITY
- order protection: verrouillage de ligne MySQL (`lockForUpdate()` + transaction), revérification du statut juste avant écriture
- driver capacity protection: recomptage de `active_count` à l'intérieur de la même transaction verrouillée, juste avant l'écriture finale
- timeout vs accept race: les deux chemins (timeout et acceptation driver) passent par le même verrouillage + la même revérification — un seul gagne, l'autre abandonne proprement

FLUTTER
- Driver changes: nouveau toggle Disponible persistant + endpoint dédié ; ✓ inchangé (déjà conforme) ; ✕ nécessite un chemin backend explicite (décision N°4 ouverte)
- Client changes: écrans recherche en cours / recherche épuisée (5 min) / continuer / annuler, alimentés par `search_status` exposé en API

BACK-OFFICE
- settings: 9 réglages, tous recommandés configurables dans `app_settings` existant (aucune nouvelle table)

IMPLEMENTATION
- number of phases: 10 (Phase 0 à Phase 9)
- first phase: Phase 0 — infrastructure queue (préalable bloquant, mais risque de régression quasi nul)
- highest-risk phase: Phase 3 (bascule réelle de l'écriture d'assignation) et Phase 5 (timeout 60s) — les deux seules à changer un comportement déjà observable du parcours FROZEN

OPEN DECISIONS
- count: 4
- list: (1) endpoint exact accept/reject/cancel à utiliser, (2) politique de capacité pour delayed/reschedule/failed, (3) validation infra worker de queue (décision ops), (4) forme exacte du endpoint de refus manuel driver

VERDICT
- technically feasible with current stack: **WITH CONDITIONS** — faisable avec l'infra Laravel/MySQL actuelle pour l'atomicité et la logique métier, MAIS le rythme de retry 30s tel que spécifié nécessite un ajout d'infrastructure (worker de queue persistant) qui n'existe pas aujourd'hui
- coding started: NO
- source modified: NO
- DB modified: NO
- production touched: NO
- report updated: YES

---

**Rappel** : ce document est un plan technique READ-ONLY. Aucun code métier n'a été écrit. Aucune donnée n'a été modifiée. Aucune décision produit déjà validée (Points 1-5) n'a été rouverte sauf mention explicite en §N.

---

# AUTO-ASSIGN V2 — PHASE 0 — DATABASE QUEUE PROOF

Date : 2026-09-26. Statut : **exécuté localement, techniquement PASS — en attente de validation humaine** (NON marqué VALIDATED/FROZEN dans `VELOXI_TECHNICAL_AUDITS.md`).

Périmètre strict : infrastructure uniquement. Aucune logique d'assignation, aucun code métier, aucun Flutter, aucun paiement/wallet, aucune notification, aucune production, aucun cron, aucun worker permanent. Le parcours Driver Assigné → Livré reste FROZEN, non touché.

## 1. Précheck

- Laravel 11.45.2 (PHP local 8.4.23 ; prod PHP CLI 8.2.33).
- `QUEUE_CONNECTION` initial : `sync` (dans `.env` ET `.env.localtest`).
- `config/queue.php` : connexion `database` déjà définie (table `jobs`, `retry_after` 90) → aucune modif de config nécessaire.
- Migration `jobs` avant la phase : **absente**. `job_batches` : absente (non requise, non créée). `failed_jobs` : migration + table présentes, colonne `uuid` présente (compatible driver `database-uuids`), 0 ligne.
- `app/Jobs` : inexistant, aucun `dispatch()`/`ShouldQueue` dans le code applicatif.
- **Blocage initial** : `.env` actif = `APP_ENV=production`, base cPanel `sc4bera6697_veloxi_stg` via `localhost` → injoignable localement et non destinée aux tests. Serveur MySQL local (DBngin 8.4.7) non démarré au premier essai.
- **Résolution** (après démarrage de DBngin par l'utilisateur) : réutilisation de la convention déjà documentée dans `VELOXI_TECHNICAL_AUDITS.md` → `--env=localtest` (`.env.localtest`, `127.0.0.1:3306`, base `veloxi_local_test`). `.env` jamais utilisé ni modifié.
- Note : `veloxi_local_test` contient une migration sans rapport déjà en attente (`2026_09_13_112026_add_contact_name_to_user_addresses_table`) → **non exécutée** ; seule la migration `jobs` a été lancée via `--path`.

## 2. Fichiers

- Créé (conservé) : `database/migrations/2026_09_26_193847_create_jobs_table.php` — généré par `php artisan make:queue-table` (schéma Laravel standard : `id, queue(index), payload, attempts, reserved_at, available_at, created_at`). Destiné à devenir l'infra réelle d'Auto-Assign V2.
- Créé puis **supprimé** : `app/Jobs/VeloxiQueueInfrastructureTestJob.php` (ShouldQueue, écrit seulement `VELOXI_QUEUE_PHASE0_TEST_OK` dans le log ; aucune dépendance Order/User/API/notification/paiement). Le dossier `app/Jobs` vide a aussi été retiré.
- Modifié : `docs/VELOXI_CURRENT_REPORT.md` (cette section) uniquement.
- Aucun fichier `.env*`, `config/*`, contrôleur, trait, modèle, route, Flutter modifié.

## 3. Migration locale

`--pretend` affiché avant exécution : `create table jobs …` + `index jobs_queue_index`. Puis :
`php artisan migrate --env=localtest --path=database/migrations/2026_09_26_193847_create_jobs_table.php` → DONE (batch 2). Aucune autre table altérée.

## 4. Preuve job immédiat

`QUEUE_CONNECTION=database` fourni **uniquement comme variable d'environnement du process** (prioritaire sur le dotenv, aucune écriture de fichier).
- avant dispatch : `jobs=0`, `failed_jobs=0`, `queue.default=database`.
- dispatch d'1 job (tag `IMMEDIATE-193914`) → `jobs=1` (id=1, queue=default, attempts=0, reserved_at=NULL), 0 marqueur dans le log → le job est bien stocké et NON exécuté.
- `php artisan queue:work database --once --tries=1 --timeout=30` → `RUNNING` / `DONE 7.19ms`.
- log : `localtest.INFO: VELOXI_QUEUE_PHASE0_TEST_OK {"tag":"IMMEDIATE-193914"}`.
- après : `jobs=0`, `failed_jobs=0`.

## 5. Preuve job différé 30 s

- dispatch 19:39:33 avec `->delay(now()->addSeconds(30))` → `jobs=1`, `available_at=19:40:03` (+30 s, futur confirmé), attempts=0.
- 3 tentatives de worker bornées **avant** l'échéance (`--once`, à ~19:39:33, ~19:39:43, 19:39:59) → aucune exécution : job toujours présent, attempts=0, reserved_at=NULL, aucun nouveau marqueur log.
- tentative à 19:40:09 (après échéance) → `RUNNING` / `DONE 7.80ms`, log `VELOXI_QUEUE_PHASE0_TEST_OK {"tag":"DELAYED30-193933","executed_at":"2026-09-26 19:40:09"}`.
- après : `jobs=0`, `failed_jobs=0`.

## 6. Nettoyage

- Job de test supprimé. 0 job en attente, 0 failed job. Aucun process `queue:work` actif (vérifié `pgrep`). Aucun cron, Supervisor, systemd ajouté.
- Les lignes de log de test restent dans `storage/logs/laravel-2026-09-26.log` (gitignoré, local).

## 7. Non-régression

- Checksums (`CHECKSUM TABLE`) des 66 tables métier de `veloxi_local_test` (hors `jobs`, `failed_jobs`, `migrations`) pris avant et après : **identiques**.
- `php -l` OK sur les 2 fichiers PHP créés. `php artisan about` OK (Laravel 11.45.2, queue `sync` sans override). `migrate:status` : `create_jobs_table` Ran, la migration sans rapport reste Pending.
- Scan des fichiers modifiés depuis le début de la phase (hors vendor/node_modules/storage) : seule la migration `jobs` (+ ce rapport).
- `git diff` **indisponible** sur ce poste (licence Xcode non acceptée → toute commande git échoue) — à refaire après `sudo xcodebuild -license`.
- Non touchés : OrderController / OrderTrait (assignation), paiement, wallet, Flutter, flux d'acceptation Driver, notifications.

## 8. État local restant exact

- `.env` et `.env.localtest` : **inchangés**, `QUEUE_CONNECTION=sync`. Comportement de l'application strictement identique à avant.
- Base `veloxi_local_test` : nouvelle table `jobs` (vide), migration enregistrée batch 2.
- Pour réutiliser la queue database en local : préfixer les commandes par `QUEUE_CONNECTION=database` avec `--env=localtest` (ou, plus tard, décider explicitement de passer `.env.localtest` à `database`).

## 9. Changements production encore requis (NON faits)

1. Déployer la migration `create_jobs_table` et l'exécuter en prod (`--path` ou `migrate` après revue des autres migrations en attente).
2. Passer `QUEUE_CONNECTION=database` dans le `.env` de prod — **uniquement quand** un code dispatchera réellement des jobs asynchrones (Phase 4+), sinon aucun effet ; attention : tout `dispatch()` existant deviendrait asynchrone (aucun aujourd'hui).
3. Worker à durée de vie finie relancé par Cron o2switch (ex. `queue:work database --stop-when-empty` ou `--max-time=…` + garde anti-chevauchement), à concevoir et valider séparément. `failed_jobs` prod à vérifier (présence colonne `uuid`).
4. Vérifier la compatibilité PHP 8.2 prod (le test a tourné en PHP 8.4 local ; code 100 % framework standard).

## 10. Verdict

- Preuve queue database : **PASS**.
- Jobs différés ~30 s : **prouvés** (aucune exécution anticipée, exécution après échéance).
- Phase 0 techniquement réussie en local. Prête pour la configuration prod ultérieure et pour la Phase 1 **sous réserve de validation humaine**.

---

# AUTO-ASSIGN V2 — PHASE 1 — DATA/CONFIG FOUNDATIONS

Date : 2026-09-26. Statut : **exécutée localement, techniquement PASS — en attente de validation humaine** (NON marquée VALIDATED/FROZEN dans `VELOXI_TECHNICAL_AUDITS.md`).

Périmètre strict : fondations DB + configuration uniquement. Aucun moteur V2, aucun job retry/timeout, aucun branchement sur `order-save` / `payment-save` / `order-auto-assign` / `assign-order-update`, `autoAssignOrder()` inchangé, flux Driver ✓/✕ inchangé, aucun Flutter, aucun paiement/wallet, aucune production.

## 0. Rappels confirmés depuis les rapports (non ré-audités)

- Phase 0 (queue database + job différé ~30 s) PASS puis validée humainement → archivée dans `VELOXI_TECHNICAL_AUDITS.md` (§ "AUTO-ASSIGN V2 — PHASE 0 — VALIDATED"). C'est la **seule** entrée ajoutée à ce fichier.
- Parcours Driver Assigné → Livré et flux financier Driver : FROZEN.
- Acceptation Driver ✓ = `POST order-update/{id}` avec `status=active` (inchangé).
- Auto-Assign actuel (`OrderTrait::autoAssignOrder()`, limite `<= 2`, `app_settings.distance`) : opérationnel, non touché.

## 1. Précheck — schéma réel (base locale `veloxi_local_test`, `--env=localtest`)

**users** (44 colonnes) : `status tinyint NULL default 1` (autorisation de compte), `user_type varchar`, `latitude/longitude varchar`, `last_location_update_at datetime` (déjà casté `datetime`), `last_actived_at datetime` (activité de connexion, filtres admin DataTables — **pas** une disponibilité), `is_autoverified_* tinyint(1) NOT NULL default 0`.
→ Aucun champ de disponibilité volontaire, aucun horodatage de dernière assignation. **Rien à réutiliser.**

**orders** (54 colonnes) : `status varchar(255)` free-text, `delivery_man_id`, `auto_assign tinyint`, `cancelled_delivery_man_ids text`, `assign_datetime datetime` (affichage admin "Assign date", `courier_transfer` — **non réutilisé**, conformément au plan §B validé), `nearby_driver_ids/accept_delivery_man_ids/reject_delivery_man_ids text` (bidding), `created_at/updated_at timestamp`.
→ Aucun champ d'état de recherche / retry / proposition. **Rien à réutiliser.**

**Configuration** : deux mécanismes existants.
- `app_settings` : singleton (1 ligne), une colonne par réglage (`auto_assign tinyint`, `distance double`, `distance_unit varchar`), modèle `AppSetting` avec `$fillable` explicite + `$casts`, lu partout via `AppSetting::first()` (dont `autoAssignOrder()`, L22 et L131).
- `settings` : clé/valeur (`type`, `key`, `value text`), lu via `SettingData($type, $key)`.
- Valeur locale actuelle : `distance=60`, `distance_unit=km`, `auto_assign=1` (prod : 40 km, valeur de TEST intentionnelle — jamais touchée).

**Aucun conflit matériel avec le plan Phase 1 → pas de STOP.**

## 2. Choix d'implémentation des réglages

**Choix : colonnes additionnelles sur `app_settings`** (conforme au plan technique §B), avec les valeurs V2 comme `DEFAULT` de colonne.

Justification (preuves) :
- La table `settings` a été écartée : `GET api/get-setting` (`API\SettingController::getList`) liste **toutes** les lignes (paginées, ordre par `key`) à tout utilisateur authentifié → ajouter 9 lignes aurait modifié la réponse et décalé la pagination ; `POST api/save-setting` permet à tout utilisateur authentifié d'écrire n'importe quel `type/key` → réglages V2 modifiables par n'importe quel client/driver.
- `app_settings` : les valeurs par défaut arrivent sur la ligne existante via le `DEFAULT` de colonne — **aucune écriture de données**, aucune valeur existante réécrite.
- Isolation garantie par le modèle :
  - colonnes **absentes de `$fillable`** → `POST api/update-appsetting` / formulaire admin (`updateOrCreate(..., $request->all())`) les ignorent silencieusement ;
  - colonnes dans **`$hidden`** → `GET api/appsetting` (public, non authentifié) et `get-appsetting` renvoient **exactement les mêmes 30 clés qu'avant** (vérifié par requête in-process).
- Unités explicites dans les noms (`_km`, `_seconds`, `_minutes`, `_meters`) : les rayons V2 sont en km, **indépendants de `distance`/`distance_unit`**, qui ne sont ni lus ni réinterprétés.
- Pas d'UI admin (non requise en Phase 1) ; modification uniquement en DB pour l'instant.

## 3. Migrations créées (additives uniquement)

| Fichier | Table | Colonnes ajoutées |
|---|---|---|
| `2026_09_26_194947_add_auto_assign_v2_fields_to_users_table.php` | users | 2 |
| `2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php` | orders | 5 |
| `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php` | app_settings | 9 |

`down()` = `dropColumn` des seules colonnes ajoutées (rollback trivial). Aucune colonne existante modifiée, renommée ou supprimée ; aucune donnée écrite ; aucun index ajouté.

### Champs exacts

**users**
| Colonne | SQL | Défaut | Sens |
|---|---|---|---|
| `is_available` | `tinyint(1) NOT NULL` | `0` | disponibilité opérationnelle volontaire du Driver (≠ `users.status`) — **indisponible par défaut** |
| `last_assigned_at` | `datetime NULL` | `NULL` | équité ; NULL = aucune assignation V2 enregistrée (pas de valeur historique inventée) |

**orders**
| Colonne | SQL | Défaut | Sens futur |
|---|---|---|---|
| `assignment_proposed_at` | `datetime NULL` | `NULL` | émission de la proposition `courier_assigned` |
| `search_started_at` | `datetime NULL` | `NULL` | début du cycle de recherche V2 courant |
| `search_radius_current` | `double NULL` | `NULL` | rayon courant (km) ; NULL = pas de recherche V2 |
| `search_retry_count` | `int unsigned NOT NULL` | `0` | compteur de tentatives |
| `search_status` | `varchar(32) NULL` | `NULL` | NULL = commande **non gérée par V2** ; valeurs futures : `searching`/`proposed`/`found`/`exhausted`/`cancelled_by_client` ; totalement distinct de `orders.status` |

**app_settings — 9 réglages V2 (noms/valeurs validés)**
| Réglage validé | Colonne | SQL | Défaut |
|---|---|---|---|
| MAX_ACTIVE_ORDERS | `max_active_orders` | int unsigned NOT NULL | 5 |
| GPS_MAX_AGE_MINUTES | `gps_max_age_minutes` | int unsigned NOT NULL | 5 |
| INITIAL_SEARCH_RADIUS_KM | `initial_search_radius_km` | double NOT NULL | 2 |
| SEARCH_RADIUS_STEP_KM | `search_radius_step_km` | double NOT NULL | 1 |
| MAX_SEARCH_RADIUS_KM | `max_search_radius_km` | double NOT NULL | 7 |
| AUTO_ASSIGN_RETRY_INTERVAL_SECONDS | `auto_assign_retry_interval_seconds` | int unsigned NOT NULL | 30 |
| MAX_INITIAL_SEARCH_DURATION_MINUTES | `max_initial_search_duration_minutes` | int unsigned NOT NULL | 5 |
| ASSIGNMENT_RESPONSE_TIMEOUT_SECONDS | `assignment_response_timeout_seconds` | int unsigned NOT NULL | 60 |
| CLOSE_DRIVER_TOLERANCE_METERS | `close_driver_tolerance_meters` | int unsigned NOT NULL | 500 |

`app_settings.distance` (prod 40 km test / local 60 km) : **inchangé, non concerné**.

## 4. Définition de capacité active V2 (documentation uniquement, non implémentée)

Statuts comptés pour `MAX_ACTIVE_ORDERS` (défaut lancement : **5**) : `courier_assigned`, `active`, `courier_picked_up`, `courier_departed`, `courier_arrived`.
Non comptés : `pending`, `create`, `draft`, `completed`, `cancelled`, `failed`, `delayed`, `reschedule`.
La requête candidate actuelle et sa limite `<= 2` dans `autoAssignOrder()` restent **inchangées** jusqu'à la phase moteur.

## 5. Exécution locale

1. `--pretend` sur les 3 fichiers (via `--path`) : 16 instructions `ALTER TABLE … ADD`, 0 mot-clé destructif (`drop/modify/change/update/delete/rename`).
2. `php artisan migrate --env=localtest --force --path=<users> --path=<orders> --path=<app_settings>` → 3× DONE, batch 3.
3. `migrate:status` : les 3 migrations Ran (batch 3), `create_jobs_table` Ran (batch 2), **`2026_09_13_112026_add_contact_name_to_user_addresses_table` toujours Pending (non exécutée)**.
Production : non migrée, non contactée.

## 6. Vérification DB locale

- **users** (17 dont 2 drivers) : `is_available=1` → 0 ligne ; les 2 drivers à 0 ; `last_assigned_at` non NULL → 0.
- **orders** (93) : `search_status`, `search_started_at`, `assignment_proposed_at`, `search_radius_current` non NULL → 0 ; `search_retry_count<>0` → 0. **Aucune commande placée en recherche V2.** Distribution `status` identique avant/après (`draft 4, create 39, cancelled 21, pending 8, courier_assigned 7, courier_arrived 1, completed 12, active 1`).
- **Hash MD5 de toutes les colonnes d'origine**, avant/après, identiques : users (44 col.), orders (54 col.), app_settings (30 col.) → `status`, `delivery_man_id`, `auto_assign`, `cancelled_delivery_man_ids`, `users.status`, `distance`, etc. strictement préservés.
- `CHECKSUM TABLE` des 63 autres tables : identiques.
- app_settings : 9 réglages V2 présents avec les défauts validés ; `distance=60 km`, `auto_assign=1` inchangés.

## 7. Modèles / casts

- `User` : casts `is_available => boolean`, `last_assigned_at => datetime` ; ajout des 2 champs à `$hidden`.
- `Order` : casts `assignment_proposed_at/search_started_at => datetime`, `search_radius_current => double`, `search_retry_count => integer` ; nouveau `$hidden` limité aux 5 champs V2 (le modèle n'en avait pas).
- `AppSetting` : casts integer/double des 9 réglages ; nouveau `$hidden` limité aux 9 réglages (le modèle n'en avait pas).
- **Aucun ajout à `$fillable`** sur aucun des trois modèles (vérifié : `fill()` avec ces clés → 0 attribut accepté).
- Vérifié : `toArray()` de User/Order/AppSetting → 0 champ V2 exposé ; `GET /api/appsetting` → HTTP 200, 30 clés identiques à la liste d'origine, 0 clé V2.
- Conséquence voulue : les futures écritures V2 devront se faire par affectation explicite côté serveur (`$order->search_status = …`), jamais via `$request->all()`. Le futur endpoint de disponibilité Driver et toute exposition API devront retirer explicitement le champ concerné de `$hidden` / l'ajouter à une Resource.

## 8. Observations sécurité / mass-assignment (préexistantes, NON corrigées — hors périmètre)

- `POST api/update-appsetting` (`SettingController::updateAppSetting`) : accessible à **tout utilisateur authentifié** (groupe `auth:sanctum` sans contrôle de rôle), écrit `$request->all()` filtré par `$fillable` → un client/driver peut aujourd'hui modifier `auto_assign`, `distance`, `distance_unit`, etc. Les réglages V2 en sont protégés (hors `$fillable`).
- `POST api/save-setting` / `GET api/get-setting` : écriture/lecture de toute la table `settings` par tout utilisateur authentifié.
- `Order::$fillable` contient déjà `status`, `delivery_man_id`, `auto_assign`, `cancelled_delivery_man_ids` ; `order-update/{id}` sans contrôle de rôle (déjà documenté plus haut dans ce rapport). `User::$fillable` contient `status`, `user_type`. Ces risques existants ne sont pas élargis par la Phase 1.
- Ambiguïté de nommage : `HomeController::highDemandAreas` (L~479) construit un tableau avec une clé `is_available` **calculée** (livreur sans commande `pending/processing/assigned`) pour la carte admin — sans lien avec la nouvelle colonne, aucune collision technique (tableau PHP, pas l'attribut du modèle), mais sémantique différente à garder en tête.

## 9. Non-régression

- `php -l` OK : 3 migrations + `User.php`, `Order.php`, `AppSetting.php`.
- `php artisan about --env=localtest` : OK (Laravel 11.45.2, mysql, queue `sync`).
- Aucune référence aux 16 nouveaux noms en dehors des 3 migrations et 3 modèles (hors clé calculée admin ci-dessus) → `autoAssignOrder()` et tout code existant ne les lisent pas.
- Fichiers modifiés depuis le début de la phase (scan mtime hors vendor/node_modules/storage) : uniquement les 3 migrations, les 3 modèles, `docs/VELOXI_TECHNICAL_AUDITS.md` (archive Phase 0) et ce rapport. `OrderTrait`, `OrderController`, `PaymentController`, wallet, notifications, routes : **non modifiés**.
- Tests : `tests/` ne contient que les `ExampleTest` Laravel par défaut (le Feature test démarre sur le `.env` par défaut de type serveur, non pertinent) → non exécutés ; remplacés par les vérifications ciblées ci-dessus.
- `git diff` : **indisponible** (licence Xcode non acceptée — toute commande git échoue) ; revue alternative par scan mtime + diff des modèles contre copies prises avant modification (User +5 lignes, Order +13, AppSetting +22, 0 ligne supprimée).

## 10. Fichiers

- Créés : `database/migrations/2026_09_26_194947_add_auto_assign_v2_fields_to_users_table.php`, `database/migrations/2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php`, `database/migrations/2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php`.
- Modifiés : `app/Models/User.php`, `app/Models/Order.php`, `app/Models/AppSetting.php`, `docs/VELOXI_TECHNICAL_AUDITS.md` (archive Phase 0 uniquement), `docs/VELOXI_CURRENT_REPORT.md`.
- `.env` / `.env.localtest` : inchangés.

## 11. Volontairement NON implémenté

Moteur V2, requête candidate, capacité 5, jobs retry/timeout, événements/listeners, endpoint de disponibilité Driver, exposition API de `is_available`, UI admin des réglages V2, index sur `search_status`, modification de `autoAssignOrder()` (limite `<= 2`, `distance`), config queue/Cron prod, Flutter.

## 12. Risques / points ouverts

1. **Dépendance de déploiement** : `is_available=0` pour tous les Drivers → le jour où le moteur V2 filtrera sur `is_available`, **aucun Driver ne sera éligible** tant que l'app Driver n'expose pas le toggle et que les Drivers ne l'activent pas. Le basculement moteur doit être séquencé après le toggle Flutter (ou avec une stratégie d'activation explicite validée produit).
2. Précheck prod obligatoire avant migration prod : vérifier que ces 16 colonnes n'existent pas déjà (les migrations échoueraient franchement plutôt que de dupliquer — voulu) et que `app_settings` a bien 1 ligne (si 0 ligne, le moteur V2 devra prévoir des valeurs de repli).
3. `ALTER TABLE` sur `orders`/`users` en prod : additif, MySQL/MariaDB o2switch — prévoir exécution hors pic.
4. Index `search_status` (et éventuellement `is_available`) à décider lors de la phase moteur selon les requêtes réelles.
5. Réglages V2 modifiables uniquement en DB (pas d'UI) — UI admin à planifier si besoin, en conservant la protection hors `$fillable` des endpoints API ouverts.
6. Failles d'autorisation préexistantes (§8) — à traiter dans un chantier sécurité dédié.
7. Timezone app = UTC : les futurs horodatages V2 seront en UTC comme le reste.

## 13. Verdict

- Fondations Phase 1 : **PASS** (local).
- Comportement actuel préservé : **OUI** (aucun code existant ne lit les nouveaux champs ; données et réponses API inchangées).
- Moteur V2 connecté aux commandes réelles : **NON**.
- Prête pour validation humaine : **OUI**. Prête pour Phase 2 après validation humaine : **OUI**.

---

# AUTO-ASSIGN V2 — PHASE 2 — DRIVER VOLUNTARY AVAILABILITY

Date : 2026-09-26. Statut initial : implémentée et vérifiée localement (backend). **MISE À JOUR 2026-09-27 : déployée en production et VALIDÉE HUMAINEMENT sur Android réel → voir § "AUTO-ASSIGN V2 — PHASE 2 — HUMAN VALIDATION (PRODUCTION)" ci-dessous. FROZEN.**

Périmètre strict : disponibilité volontaire du Driver uniquement (endpoint backend + toggle Flutter Driver). Aucun moteur V2, `autoAssignOrder()` ne filtre PAS sur `is_available`, aucun job, aucune commande touchée, flux ✓/✕ inchangé, aucun paiement/wallet, aucun déploiement.

## 0. État confirmé (Step 0)

- Phase 0 VALIDATED : queue database PASS, jobs différés ~30 s prouvés.
- Phase 1 VALIDATED : `users.is_available` (default 0), `users.last_assigned_at`, 5 champs `orders` V2, 9 réglages `app_settings` ; non connectés au runtime ; hors `$fillable`, dans `$hidden` ; Auto-Assign actuel inchangé.
- FROZEN préservés : Driver Assigné → Livré, flux financier Driver, ✓ = `POST order-update/{id}` + `status=active`.

## 1. Archive Phase 1

Entrée compacte "AUTO-ASSIGN V2 — PHASE 1 — VALIDATED" ajoutée dans `VELOXI_TECHNICAL_AUDITS.md` (avant le protocole), avec la **dette sécurité** `update-appsetting` (+ `save-setting`/`get-setting`). Aucune entrée Phase 2 ajoutée à ce fichier.

## 2. Audit backend (lecture seule, avant code)

- Groupe API authentifié : `Route::group(['middleware' => ['auth:sanctum', 'assign_user_role']])`. `AssignUserRole` ne fait qu'attribuer un rôle Spatie depuis `user_type` s'il manque — **aucune route API n'est filtrée par rôle** ; le contrôle de rôle doit se faire dans le contrôleur (convention existante : `user_type`).
- Utilisateur résolu par token Sanctum (`$request->user()`), les `User` soft-deleted ne s'authentifient pas (scope SoftDeletes).
- `users.status` : 1 = autorisé, 0 = inactif (filtres `DeliverymanDataTable`). **Aucune application backend de `status` au login (`newlogin`) ni par middleware** — rien n'empêche aujourd'hui un compte `status=0` d'appeler l'API avec son token.
- Endpoints profil existants **non réutilisables** :
  - `POST update-user-status` : `$user_id = $request->id ?? auth()->user()->id` → **identité prise dans la requête (IDOR préexistant)**.
  - `GET user-detail?id=` : enregistré **aussi hors auth** (routes publiques L31) → exposer `is_available` dans `UserResource` le rendrait public pour tout Driver.
  - `GET user-profile-detail?id=` : même schéma `id` depuis la requête.
  - Réponse `new-login` = modèle `User` sérialisé → `is_available` y est masqué par `$hidden` (Phase 1).
- `User` : seuls événements `deleted`/`restoring` → `save()` sans effet de bord ; aucun observer.

## 3. Flutter — audit

- App active identifiée : `~/Documents/Veloxi/App Mobile/new design app/veloxi` (package `mighty_delivery`, dernière modif. 2026-09-18, contient les clés P7E `driverTermsLabel`/`userTermsLabel`). Autres copies (`veloxi-main`, `V2/flutter`, `New Version/…`, `old V1/…`) non touchées.
- Réseau : `buildHttpResponse()` + `handleResponse()` (`lib/main/network/NetworkUtils.dart`) — token Bearer depuis `USER_TOKEN`, `Accept: application/json` ; erreur HTTP → `throw body['message']`.
- Accueil Driver après login/splash/vérification : **`DHomeFragment`** (`lib/delivery/fragment/DHomeFragment.dart`) ; `DeliveryDashBoard` = liste des commandes (non touchée).
- i18n : `language.xxx` → `getContentValueFromKey(id)` ; quand les données serveur sont chargées, une clé absente du serveur renvoie `KEY_NOT_FOUND` (pas de repli local) → ajouter des clés exigerait des `DefaultKeyword` côté DB prod (process P7E). **Choix : libellés FR littéraux isolés dans le composant**, dette i18n documentée.
- Aucun switch réutilisable dans l'UI Driver → composant dédié au style de `DHomeFragment` (palette navy/green/mint, `boldTextStyle`/`secondaryTextStyle`).

## 4. Endpoint implémenté

| Méthode | Route | Action |
|---|---|---|
| GET | `/api/driver-availability` | `API\DriverAvailabilityController@show` → `{"is_available": bool}` |
| POST | `/api/driver-availability` | `API\DriverAvailabilityController@update` — body `{"is_available": true|false}` → `{"is_available": bool}` (valeur relue en DB après save) |

- Middleware : `api`, `auth:sanctum`, `assign_user_role` (groupe existant ; vérifié par `route:list -v`). Nommage kebab-case plat conforme aux routes existantes.
- **Autorisation** : `user_type === 'delivery_man'` sinon 403 ; passage à ON refusé (403) si `users.status != 1` ; passage à OFF toujours autorisé pour un Driver.
- **Validation** : `Validator::make($request->only('is_available'), ['is_available' => 'required|boolean'])` → 422 JSON (`{"message": ...}`) ; accepte `true/false/1/0/"1"/"0"`, rejette `"yes"`, `"on"`, `"abc"`, `2`, `null`, tableau, absence.
- **Identité** : exclusivement `$request->user()` ; aucun `id`/`user_id` lu dans la requête.
- **Écriture** : `$user->is_available = $bool; $user->save();` (affectation explicite ; `is_available` reste hors `$fillable`). Effet collatéral normal Eloquent : `users.updated_at` mis à jour.
- Aucun appel Auto-Assign, aucune notification, aucune commande, aucun GPS, `users.status` jamais écrit.

## 5. Exposition de `is_available`

- `User::$hidden` **conservé** (Phase 1) : `is_available` et `last_assigned_at` restent absents de login, `UserResource`, `user-detail` (public), profils, commandes.
- Lecture uniquement via `GET /api/driver-availability`, **pour le Driver authentifié lui-même**. `last_assigned_at`, champs `orders` V2 et réglages V2 : jamais exposés.

## 6. Fichiers modifiés

Backend (`~/Documents/Veloxi/backup/ftp`) :
- Créé : `app/Http/Controllers/API/DriverAvailabilityController.php`
- Modifié : `routes/api.php` (+2 lignes, après `update-user-status`)
- Docs : `docs/VELOXI_TECHNICAL_AUDITS.md` (archive Phase 1), `docs/VELOXI_CURRENT_REPORT.md`

Flutter (`~/Documents/Veloxi/App Mobile/new design app/veloxi`) :
- Créé : `lib/delivery/components/DriverAvailabilityCard.dart`
- Modifié : `lib/main/network/RestApis.dart` (+20 lignes : `getDriverAvailability()`, `updateDriverAvailability(bool)` ; 0 ligne supprimée)
- Modifié : `lib/delivery/fragment/DHomeFragment.dart` (+6 lignes : import, `GlobalKey`, carte en tête du contenu, `refresh()` dans le pull-to-refresh ; 0 ligne supprimée)

## 7. UI Driver

- Emplacement : `DHomeFragment`, première carte du contenu, juste sous le bandeau héro (`_dashboardHero()`), avant les cartes d'enchère/commande et les actions rapides.
- OFF : **Indisponible** — « Vous ne recevrez pas de nouvelles courses ». ON : **Disponible** — « Disponible pour recevoir de nouvelles courses ». Aucune mention d'obligation, horaires, quotas ou pénalités.
- Valeur inconnue (chargement échoué) : libellé Indisponible + « Statut non chargé · touchez pour réessayer », switch désactivé, tap = nouvelle lecture.
- **Backend autoritaire** : l'état affiché (`_isAvailable`) n'est jamais la valeur demandée ; il n'est mis à jour qu'avec la valeur retournée par le serveur (GET ou réponse POST). Défaut `false` si la clé est absente.
- **Anti double-tap** : `_isBusy` → switch remplacé par un indicateur de chargement et tap désactivé pendant la requête ; les appels concurrents sont ignorés.
- **Échec API** : toast FR « Impossible de mettre à jour votre disponibilité. Réessayez. », l'état précédent confirmé reste affiché, puis re-lecture serveur.
- Navigation, cartes de commande actives, écrans ✓/✕, livraison, gains : non modifiés.

## 8. Persistance / rafraîchissement

- Valeur stockée en DB (`users.is_available`), relue : à chaque création de `DHomeFragment` (login, splash = redémarrage app, retour vérification), à chaque reprise d'app (`AppLifecycleState.resumed`, observer propre au composant), et au pull-to-refresh de l'accueil.
- Preuve HTTP réelle (serveur `artisan serve --env=localtest` temporaire, en-têtes identiques à `buildHeaderTokens()`, token Sanctum de test du Driver #9) :
  1. POST ON → `{"is_available":true}` 200 → DB = 1 ; 2. GET → `true`
  3. POST OFF → `{"is_available":false}` 200 → DB = 0 ; 4. GET → `false`
  Serveur arrêté (port libre vérifié), token de test supprimé.
- **Limite** : l'application Flutter n'a pas été exécutée sur appareil/émulateur ici (outil `flutter` bloqué par la licence Xcode non acceptée) — l'affichage runtime (étapes 3/5/9 côté écran) reste à valider humainement ; la chaîne de lecture est la même méthode `getDriverAvailability()` que celle prouvée par HTTP.

## 9. Tests de sécurité (local, `veloxi_local_test`, requêtes in-process avec vrais tokens Sanctum, 28/28 PASS)

Comptes : Driver #9 (actif, 3 commandes en cours), Driver #15 (`status=0`, 6 commandes en cours), Client #2.
| Test | Résultat |
|---|---|
| A — non authentifié GET/POST | 401 / 401, DB inchangée — **PASS** |
| B — Client GET/POST | 403 / 403, `is_available` client inchangé — **PASS** |
| C — Driver ON puis OFF + re-lecture | 200 `true` DB=1, GET `true` ; 200 `false` DB=0, GET `false` — **PASS** |
| D — body avec `user_id`/`id`/`delivery_man_id` = 15 | seul #9 modifié (1), #15 reste 0 — **PASS** |
| E — `"yes"`, `"abc"`, `null`, absent, `2`, `[true]`, `"on"` | 422 ×7, DB inchangée ; `1` et `"0"` acceptés — **PASS** |
| F — `users.status`/`user_type`/GPS/`last_assigned_at`/`deleted_at` de tous les users | hash identique — **PASS** |
| G — table `orders` complète | hash identique — **PASS** |
| H — ON : commandes, `jobs`, toutes les autres tables (notifications, historiques, wallets…) | inchangées, 0 job — **PASS** |
| I — OFF : 3 commandes en cours du Driver #9 | `status` et `delivery_man_id` identiques — **PASS** |
| Bonus — Driver inactif (#15) | ON → 403, OFF → 200, GET → 200 — **PASS** |
Nettoyage : 3 tokens de test supprimés (total `personal_access_tokens` revenu à 88) ; tous les `is_available` revenus à 0.

## 10. Vérification DB locale finale

`users.is_available=1` : 0 ; `jobs` : 0 ; `failed_jobs` : 0 ; `orders.search_status` non NULL : 0 ; hash `orders` identique avant/après les tests.

## 11. Non-régression

- `php -l` OK (contrôleur, `routes/api.php`) ; `route:list` : 2 nouvelles routes, middlewares attendus.
- `dart analyze` (SDK 3.11.1 embarqué dans Flutter, `flutter analyze` bloqué par la licence Xcode) sur les 3 fichiers Dart : 0 erreur ; 1 seul warning **préexistant** (`unused_import` `AutoCompletePlacesListModel.dart`, `RestApis.dart:40`, hors de mes lignes).
- Revue des changements (git indisponible : licence Xcode) : scan mtime des deux arborescences + diff contre copies prises avant modification → uniquement les fichiers listés §6, lignes **ajoutées** uniquement.
- Non modifiés : `OrderTrait::autoAssignOrder()`/`nearByDeliveryman()`, `OrderController` (order-save, order-auto-assign, assign-order-update, order-update), `PaymentController` (payment-save), wallet, notifications, modèles ; Flutter : écrans ✓/✕, livraison, pickup, gains, `DeliveryDashBoard`, tout `lib/user` (Client).
- Queue : aucun job créé, aucun worker, aucune config prod.

## 12. Volontairement NON implémenté

Filtrage `is_available` dans l'Auto-Assign actuel ou V2 ; déclenchement d'assignation au passage ON ; mise à jour de `last_assigned_at` ; exposition de `is_available` dans login/profil/admin ; UI admin de disponibilité ; clés i18n serveur ; correction des failles préexistantes ; déploiement.

## 13. Risques / dette

1. **Ordre de déploiement** : migration Phase 1 (colonne) → backend (contrôleur + routes) → app Flutter. Si l'app sort avant le backend, GET renvoie 404 → carte en « Statut non chargé » (dégradation propre, aucun impact commandes).
2. **Dette i18n** : 6 libellés FR littéraux dans `DriverAvailabilityCard.dart` (TODO) ; message 403 serveur en anglais (clé `permission_denied_for_account` absente de `resources/lang/fr`) — non affiché, l'app affiche son propre toast FR.
3. **Failles préexistantes (non corrigées, hors périmètre)** : `update-user-status` (IDOR via `id`), `user-detail` public, `user-profile-detail?id=`, absence d'application de `users.status` au login/middleware, `update-appsetting`/`save-setting` ouverts.
4. Tous les Drivers sont à `is_available=0` : dès que le moteur V2 filtrera dessus, seuls les Drivers ayant activé le toggle (app mise à jour) seront éligibles — séquencement produit à décider avant Phase 3+.
5. Validation runtime Flutter sur appareil non faite ici.

## 14. Verdict

- Phase 2 : **PASS** (backend prouvé ; Flutter compilé/analysé sans erreur, non exécuté sur appareil).
- Comportement d'assignation actuel préservé : **OUI**.
- Prête pour validation runtime humaine : **OUI**. Phase 3 : **uniquement après validation humaine**.

---

# AUTO-ASSIGN V2 — PHASE 2 — HUMAN VALIDATION (PRODUCTION)

Date : 2026-09-27. Faits fournis par l'utilisateur (déploiement et tests effectués par l'humain sur la production) ; consignés ici tels quels. Aucune action production effectuée par Claude.

## PHASE 2 — HUMAN VALIDATION

- **production deployment** :
  - `app/Http/Controllers/API/DriverAvailabilityController.php` déployé ; `php -l` production : PASS.
  - `app/Models/User.php` production **NON remplacé** par le fichier local. Patch chirurgical ajoutant UNIQUEMENT : `$hidden` += `is_available`, `last_assigned_at` ; `$casts` += `is_available => boolean`, `last_assigned_at => datetime`. Vérifié par diff contre la sauvegarde production → aucun changement F4.1D / financier local déployé accidentellement.
- **migration** : seule `2026_09_26_194947_add_auto_assign_v2_fields_to_users_table.php` déployée et exécutée (statut prod : `[3] Ran`). Schéma prod vérifié : `users.is_available` et `users.last_assigned_at` présents. Autres migrations Phase 1 (`orders`, `app_settings`) **NON déployées**. Migration Phase 0 `jobs` **NON déployée**.
- **routes** : `routes/api.php` prod a reçu UNIQUEMENT `Route::get('driver-availability', [API\DriverAvailabilityController::class, 'show']);` et `Route::post('driver-availability', [API\DriverAvailabilityController::class, 'update']);` ; `route:list` prod vérifié (2 routes). Aucun vidage de cache route/config nécessaire.
- **pré-déploiement** : `GET /api/driver-availability` → HTTP 404 ; Flutter affichait correctement « Statut non chargé · touchez pour réessayer » (dégradation propre prévue au risque §13.1).
- **runtime OFF** (Driver id=9 « Velox Driver », Android réel) : « Indisponible » — « Vous ne recevrez pas de nouvelles courses » — switch OFF.
- **DB OFF** : `users.is_available = false` (prod).
- **runtime ON** : « Disponible » — « Disponible pour recevoir de nouvelles courses » — switch ON.
- **DB ON** : `users.is_available = true` (prod).
- `last_assigned_at` = NULL : **attendu** (moteur de sélection V2 non actif).
- **verdict** : chaîne réelle Flutter Driver UI → API authentifiée → Laravel prod → persistance `users.is_available` prod → relecture GET : **HUMAN VALIDATED**. Phase 2 **VALIDATED / FROZEN**. Aucune phase V2 ultérieure n'est validée ; `autoAssignOrder()` ne filtre toujours PAS sur `is_available`.

---

# OLD DRIVER "ONLINE" BADGE AUDIT (lecture seule)

Date : 2026-09-27. App auditée : `~/Documents/Veloxi/App Mobile/new design app/veloxi` (app active, cf. Phase 2 §3). Aucun fichier source modifié.

## SOURCE

- **file** : `lib/delivery/fragment/DHomeFragment.dart`
- **lines** : 638 (`SizedBox(width: 10)` espaceur) + **639–680** (`Container` badge), dans `_dashboardHero()` (L448), 2ᵉ enfant du `Row` qui contient le sélecteur de ville (`Material`/`InkWell` → `UserCitySelectScreen`, L583–636).
- **widget** : `Container` (minHeight 48, fond `_green` 22 %, bordure `_mint` 55 %, radius 22) → `Row` : pastille = `SizedBox 8×8` + `DecoratedBox(color: _mint, shape: circle)` (L654–663) ; texte = `Text(language.online, boldTextStyle(12, blanc))` (L665–671) ; `Icon(Icons.keyboard_arrow_down_rounded, color: _mint)` (L673–677). Couleurs `static const` : `_mint = 0xFF4FD1B5` (L59), `_green = 0xFF0E9C61` (L60).
- **rendered text source** : `language.online` → `BaseLanguage.dart:313` `getContentValueFromKey(303)` → valeur serveur du keyword **303 `online`**, qui appartient à l'écran **19 `CreateOrderScreen`** (`database/seeders/ScreenkeywordSeeder.php` L828-829 / L1115-1117, valeur « Online » ; même entrée dans `assets/staticjson/keyword_list.json` L1086-1091). C'est le libellé du **mode de paiement « Online »**.

## DATA FLOW

- **hardcoded** : OUI — le widget est rendu inconditionnellement (aucun `if`, `visible()`, `Observer`, ternaire). Pastille et couleurs constantes.
- **translation** : le texte est une clé i18n, mais **empruntée** au paiement (keyword 303, écran CreateOrderScreen). Aucune clé propre au statut Driver.
- **backend field** : AUCUN. Pas de lecture de `users.status`, `is_available`, `last_location_update_at`, `latitude/longitude`, `CITY_DATA` pour ce widget.
- **reactive state** : AUCUN. Pas de variable d'état, pas de MobX, pas de stream (connectivité, GPS, Firestore), pas de lien avec `DriverAvailabilityCard`/`_availabilityKey`.
- **tap action** : AUCUNE. Le `Container` n'est enveloppé dans aucun `InkWell`/`GestureDetector` ; la flèche ▾ suggère un menu déroulant qui n'existe pas.

## MEANING

- **ce que « Online » signifie dans le code actuel** : rien — c'est une maquette statique (élément de design du nouveau hero) réutilisant le libellé paiement « Online ». Elle affiche « Online » dans tous les cas.
- **effet sur la logique métier** : AUCUN.
- **indépendant de `is_available`** : OUI, totalement (ni lecture ni écriture).

## CROSS-SCREEN SEARCH

- **`Online`/`online`** (lib, *.dart) : `DHomeFragment.dart:666` (badge) ; `main/models/PaymentModel.dart:18` (`language.online` = titre du mode de paiement index 2, utilisé par `CreateOrderScreen`) ; `delivery/fragment/NewDHomeFragmenet.dart:61` (`'Ahmedabad • Online'` littéral dans `DriverDashboardUI`, **classe jamais référencée** = maquette morte) ; le reste = paiement (`PAYMENT_TYPE_ONLINE`, `isOnline`, `onlineReceived`, `onlinePaymentDesc`).
- **`Offline`** : 0 occurrence.
- **`is_available` / `availability`** : uniquement `DriverAvailabilityCard.dart`, `RestApis.dart` (`getDriverAvailability`/`updateDriverAvailability`), `DHomeFragment.dart` (import, `GlobalKey`, carte L934, `refresh()` L916). Aucun lien avec le badge.
- **`status` utilisateur** : aucune lecture de `users.status` dans `DHomeFragment`.
- **connectivité/réseau** : `connectivity_plus` → `main.dart:160-175` (listener global → `NoInternetScreen`) et `extensions/common.dart:384` `isNetworkAvailable()` (utilisé par `NetworkUtils`). Aucun lien avec le badge.
- **GPS / `last_location_update_at`** : `last_location_update_at` absent du Flutter. GPS Driver = `DeliveryDashBoard.dart:256-282` (`initLocationStream()` → `updateUserStatus` = `POST update-user-status` lat/lng) et `TrackingScreen.dart:71`. Indépendants du badge.
- **shared state/concept** : AUCUN état « online/offline » Driver n'existe dans l'app. Seul concept réel de disponibilité = `is_available` (Phase 2).

## REGRESSION ANALYSIS (modifier/supprimer le widget badge L638–680)

- **account status** (`users.status`) : aucun impact — non lu, non écrit.
- **auth/session** : aucun impact — aucune interaction token/`USER_TOKEN`/login.
- **GPS** : aucun impact — le flux GPS vit dans `DeliveryDashBoard`/`TrackingScreen`.
- **notifications** : aucun impact — pas de FCM/OneSignal/Firestore dans le badge (le compteur notifications du header est un widget distinct, L~540-567).
- **assignment** : aucun impact — aucune API appelée ; l'auto-assign backend ignore l'UI.
- **active orders** : aucun impact — cartes enchère/commande (L936+) indépendantes.
- **⚠ seul piège** : **ne PAS modifier la valeur de la clé 303 `online`** côté serveur/back-office pour « corriger » le badge — elle est aussi le libellé du mode de paiement « Online » dans `CreateOrderScreen` (Client). Toute correction doit se faire dans le widget, pas dans la traduction.

## RUNTIME CONTRADICTION

- **Disponible + Online** : coïncidence visuelle — le badge affiche « Online » en permanence.
- **Indisponible + Online** : contradiction reproduite.
- **root cause** : badge statique inconditionnel (L639–680) sans source de données ; texte emprunté au libellé paiement (keyword 303). Il n'a jamais été relié à un état Driver ; la carte `DriverAvailabilityCard` (Phase 2) est la seule source autoritaire.

## CLASSIFICATION

**A. PURE LEGACY/DECORATIVE** — preuves : rendu inconditionnel, aucune variable/état/API, aucun tap, texte = libellé paiement réutilisé, aucun autre écran ne partage un concept online/offline.

## RECOMMENDATION (NON implémentée)

Plus petites options sûres, au choix produit :
1. **Supprimer le badge** (L638 espaceur + L639–680 `Container`) dans `DHomeFragment.dart` — le sélecteur de ville (`Expanded`) occupe alors toute la largeur. Diff minimal, zéro dépendance. **Option recommandée** (une seule source de vérité visible : la carte Disponible/Indisponible).
2. Alternative : faire refléter au badge l'état confirmé de `DriverAvailabilityCard` (lecture seule, sans second appel API, sans le rendre interactif). Plus de code (remontée d'état carte → hero) et doublon visuel ; seulement si le produit veut l'indicateur dans le hero.
- Dans les deux cas : ne pas toucher la clé 303, ne pas toucher `DriverAvailabilityCard`/API/backend. `NewDHomeFragmenet.dart` (code mort) peut être ignoré.
- Aucune raison légitime, dans le code actuel, d'afficher à la fois « Online » et Disponible/Indisponible : « Online » ne représente aucun état.

## FILES MODIFIED

- `docs/VELOXI_TECHNICAL_AUDITS.md` (entrée Phase 2 VALIDATED/FROZEN + entrée badge Online)
- `docs/VELOXI_CURRENT_REPORT.md` (statut Phase 2 mis à jour + ces deux sections)
- application source (Laravel/Flutter) : **NONE**

## FINAL VERDICT

- Phase 2 frozen : **OUI** (HUMAN VALIDATED en production).
- old Online badge understood : **OUI** — décoratif statique, classe A.
- safe to decide next UX change : **OUI** (changement limité au widget, sans toucher la clé 303).

---

# OLD DRIVER "ONLINE" BADGE — REMOVAL — HUMAN RUNTIME VALIDATED

Date : 2026-09-28. Validation runtime effectuée par l'humain (faits fournis par l'utilisateur, consignés tels quels).

- Badge « Online » : **absent** de l'accueil Driver (`DHomeFragment`). Vérification source (lecture seule) : `language.online` n'apparaît plus dans `lib/delivery/fragment/DHomeFragment.dart` ; `DriverAvailabilityCard(key: _availabilityKey)` toujours présent (L890).
- Sélecteur de ville : utilise visuellement toute la largeur disponible.
- `DriverAvailabilityCard` : ON/OFF fonctionne toujours.
- Aucune régression observée.
- Clé 303 `online` (libellé paiement) : non touchée.
- Statut : **HUMAN RUNTIME VALIDATED**. Phase 2 reste **VALIDATED / FROZEN** (non rouverte).

---

# AUTO-ASSIGN V2 — PHASE 3 — CAPACITY — OBSERVATION / REPRODUCTION (READ-ONLY)

Date : 2026-09-28. **Aucun code source, migration, donnée DB ni production modifié.** Seuls fichiers modifiés : ce rapport et `docs/VELOXI_TECHNICAL_AUDITS.md`.

Décision produit déjà prise (non implémentée) : `MAX_ACTIVE_ORDERS = 5` ; statuts comptés V2 = `courier_assigned`, `active`, `courier_picked_up`, `courier_departed`, `courier_arrived` ; éligible ⇔ `active_count < 5`.

## A. Code de capacité actuel (reconfirmé sur la source, pas supposé)

- **Fichier** : `app/Traits/OrderTrait.php` (inchangé par rapport à HEAD `7639594` — `git diff` vide).
- **Méthode** : `OrderTrait::autoAssignOrder($order_data, $request_data = null)` (L16-84). Appelée par `OrderController::store()` L254, `OrderController::autoAssignCancelOrder()` L273, `API\PaymentController::paymentSave()` L130 et callback L404.
- **Requête** (L53-55) :
  ```php
  $orderCount = Order::where('delivery_man_id', $deliveryperson->id)
      ->whereNotIn('status', ['create', 'cancelled', 'draft', 'completed'])
      ->count();
  ```
  SQL réel (via `toSql()`) : `select * from orders where delivery_man_id = ? and status not in (?, ?, ?, ?) and orders.deleted_at is null` → `Order` utilise `SoftDeletes` : **les commandes soft-deleted ne sont PAS comptées**.
- **Statuts exclus** : `create`, `cancelled`, `draft`, `completed` (exactement 4). Tout autre statut — y compris une valeur inconnue, `orders.status` étant un `string` libre sans enum — est compté.
- **Comparaison** (L57) : `if ($orderCount <= 2)`.
- **Existants autorisant l'assignation** : 0, 1 ou 2.
- **Total atteignable** : **3** commandes actives (2 existantes + la nouvelle). Oui : `existing = 2` → éligible → l'assignation crée une 3ᵉ commande active. À 3 existantes → rejeté.
- Le premier candidat (tri distance ASC) qui passe le test est assigné (`status=courier_assigned`, `auto_assign=1`) ; si aucun ne passe → commande remise à `create`, `auto_assign=0`, `delivery_man_id=null` (L77-82). **C'est exactement la signature observée sur la commande #129.**
- **Statuts comptés à tort par la logique d'exclusion** (vérifié source : ils ne figurent pas dans la liste exclue) : `pending`, `delayed`, `reschedule`, `failed` (+ toute valeur non prévue, ex. `courier_pending` si jamais écrite en DB).

## B. Reproduction sur données locales (`veloxi_local_test`, SELECT uniquement)

Méthode : script PHP bootstrappant Laravel avec `.env.localtest`, reproduisant **la même requête Eloquent** que `autoAssignOrder()` (même `whereNotIn`, même scope SoftDeletes) ; comptage V2 = `whereIn('status', [5 statuts])` (même scope SoftDeletes). Serveur MySQL DBngin local démarré temporairement pour la lecture puis arrêté. Aucune écriture.

Données locales : 93 commandes (id max 93) ; distribution `draft 4, create 39, cancelled 21, pending 8, courier_assigned 7, courier_arrived 1, completed 12, active 1` (identique à Phase 1). Seulement 2 Drivers : #9 et #15. **Aucune commande avec `delivery_man_id` renseigné n'est en `pending`/`delayed`/`reschedule`/`failed` localement.**

| Driver | Actuel | V2 | Différence | Éligible actuel (`<=2`) | Éligible V2 (`<5`) |
|---|---|---|---|---|---|
| #9 Velox Driver (status=1, city 1, vehicle 1) | **3** (80 active, 92 courier_assigned, 93 courier_assigned) | **3** | aucune | **NON** (3 > 2) | **OUI** (3 < 5) — capacité seule |
| #15 Suwen (status=0, city 1, vehicle 1) | **5** (18, 19, 35, 66 courier_assigned ; 20 courier_arrived) | **5** | aucune (65 courier_assigned soft-deleted, exclu des deux) | **NON** (5 > 2) | **NON** (5 = MAX → saturé) |
| #22 Pavi | **ABSENT** de la DB locale | — | — | — | — |

Notes :
- Driver #15 a `users.status=0` localement → il n'est même pas candidat dans la requête actuelle (`where('status', 1)`), avant tout test de capacité.
- Le « 6 commandes en cours » de #15 cité en Phase 2 §9 incluait la commande **65 soft-deleted** ; les deux algorithmes (actuel et V2 via Eloquent) donnent 5.
- **Les données locales diffèrent de la production** (pas de commande > 93, pas de #22, #9 = 3 et non 10). Les nombres de production ne sont pas reproduits ici et ne sont pas inventés.

### Commande production READ-ONLY (à lancer manuellement si confirmation nécessaire)

```sql
-- 1) Détail par Driver : statut, soft-delete, âge
SELECT id, delivery_man_id, status, deleted_at, assign_datetime, updated_at
FROM orders
WHERE delivery_man_id IN (9,15,22)
  AND status NOT IN ('create','cancelled','draft','completed')
ORDER BY delivery_man_id, id;

-- 2) Comptes actuel vs V2 (les deux avec deleted_at IS NULL, comme Eloquent)
SELECT delivery_man_id,
       SUM(status NOT IN ('create','cancelled','draft','completed')) AS current_count,
       SUM(status IN ('courier_assigned','active','courier_picked_up','courier_departed','courier_arrived')) AS v2_count
FROM orders
WHERE delivery_man_id IN (9,15,22) AND deleted_at IS NULL
GROUP BY delivery_man_id;

-- 3) Autres filtres candidats (pour la #129)
SELECT id, name, status, city_id, vehicle_id, is_available, latitude, longitude, last_location_update_at,
       email_verified_at IS NOT NULL AS email_ok, otp_verify_at IS NOT NULL AS otp_ok,
       document_verified_at IS NOT NULL AS doc_ok, deleted_at
FROM users WHERE id IN (9,15,22);

-- 4) Commande 129
SELECT id, status, city_id, vehicle_id, delivery_man_id, auto_assign, pickup_point, deleted_at
FROM orders WHERE id = 129;
```

## C. Cas historique commande #129

- **Recherche documentaire** : `docs/VELOXI_CURRENT_REPORT.md` et `docs/VELOXI_TECHNICAL_AUDITS.md` ne contiennent **aucune** mention de la commande 129, de « Suwen », « Pavi », du Driver #22, des comptes 10/5/3, ni des listes d'ordres 98-124. **L'observation historique n'est donc PAS confirmée par la documentation projet** ; elle est consignée ici comme **fait fourni par l'utilisateur (observation production)**.
- **Corroboration partielle par la DB locale** : Driver 15 → 18, 19, 35, 66 `courier_assigned` + 20 `courier_arrived` : **identique** à la liste fournie. Driver 9 → 80 `active`, 92 `courier_assigned` identiques ; 93 (`courier_assigned` local) n'est pas dans la liste prod fournie ; 98-119 absentes localement (commandes postérieures au snapshot local). Driver 22 : absent localement.
- **Cohérence cause historique** : la signature de #129 (`status=create`, `delivery_man_id=null`, `auto_assign=0`) est exactement le chemin « aucun candidat éligible » de `autoAssignOrder()` L77-82. Avec 10 / 5 / 3 commandes comptées, les trois échouent `<= 2`. Cause = **gate de capacité** (cohérent avec la source) ; les autres filtres de la requête candidate (status=1, vérifications, ville, rayon `app_settings.distance`) ne sont pas re-vérifiables sans la requête prod n°3.
- **Calcul V2 à partir des listes fournies** (toutes les commandes listées sont dans les 5 statuts V2) :
  - Driver 9 : 10 commandes (6 `active` : 80, 98, 103, 106, 107, 115 ; 4 `courier_assigned` : 92, 100, 101, 119) → V2 = **10** → saturé (10 ≥ 5).
  - Driver 15 : 5 → V2 = **5** → saturé (5 ≥ 5).
  - Driver 22 : 3 `courier_assigned` → V2 = **3** → **capacité disponible** (3 < 5).
  - Compte actuel = compte V2 pour les 3 Drivers (10/5/3 = 10/5/3) : aucune commande `pending`/`delayed`/`reschedule`/`failed` ne contribuait. **La différence de résultat viendrait uniquement du seuil (`<= 2` → `< 5`), pas de la liste de statuts.**
- **Le résultat serait-il nécessairement le même en V2 ? NON.** Driver 22 passerait le filtre de capacité V2. Mais son assignation effective **n'est pas garantie** : V2 ajoute d'autres filtres (`users.is_available = 1`, fraîcheur GPS `gps_max_age_minutes`, rayon progressif 2→7 km au lieu de `distance`=40 km), non évalués ici. Conclusion stricte : **capacité V2 → #22 éligible, #9 et #15 saturés** ; éligibilité finale = à confirmer par les requêtes prod n°1-3.
- **Observation importante** : Driver 9 et 15 restent saturés en V2 à cause de commandes **anciennes non clôturées** (problème DATA/LIFECYCLE déjà documenté § lifecycle, « Une vieille commande … est-elle comptée »). La capacité V2 seule ne résout pas ce blocage ; un nettoyage/gestion des commandes bloquées reste nécessaire.

## D. Table des cas limites (MAX_ACTIVE_ORDERS = 5)

| Existantes comptées | `count < 5` (V2 voulu) | Total après assignation | `count <= 5` (INCORRECT) |
|---|---|---|---|
| 0 | éligible | 1 | éligible |
| 1 | éligible | 2 | éligible |
| 2 | éligible | 3 | éligible |
| 3 | éligible | 4 | éligible |
| 4 | éligible | 5 (plafond atteint) | éligible |
| 5 | **saturé** | — | éligible → **6ᵉ commande** ✗ |
| 6 | saturé | — | saturé |

L'implémentation devra utiliser `active_count < MAX_ACTIVE_ORDERS` (équivalent : `active_count >= MAX` ⇒ exclure). `<=` reproduirait le décalage « off-by-one » de la règle actuelle (`<= 2` = 3 commandes). Le recomptage doit se faire dans la transaction verrouillée juste avant l'écriture (déjà spécifié, § protection capacité).

## E. Sémantique des statuts (réponse limitée à la capacité)

Sources : Laravel (`OrderTrait`, `OrderController`, `API\OrderController`, `helper.php`) ; Flutter `lib/main/utils/Constants.dart` L219-233, `lib/delivery/screens/DeliveryDashBoard.dart`.

**Les 5 statuts V2 — consomment la capacité (le Driver détient la course)** :
- `courier_assigned` : posé par `autoAssignOrder()` L62 / réclamation (`assignOrder`) ; Flutter : onglet Driver `ORDER_ASSIGNED`, bouton « accepter » → `active` (`DeliveryDashBoard.dart:1579-1583`). Driver responsable de la course.
- `active` (`ORDER_ACCEPTED`) : course acceptée par le Driver (`DeliveryDashBoard.dart:1581`), en route vers le pickup (tracking vers `pickupPoint`, `TrackingScreen.dart:89`, `OrderTrackingScreen.dart:73`).
- `courier_arrived` : posé par le Driver (`DeliveryDashBoard.dart:1528`) ; dans l'ordre des onglets Flutter (`assigned → accepted → arrived → picked_up → departed → delivered`, L80-89) il intervient **au pickup** (nuance vs l'audit lifecycle backend qui le plaçait à la livraison — sans incidence sur la capacité : dans les deux cas le Driver détient la course).
- `courier_picked_up` : colis récupéré (`ReceivedScreenOrderScreen.dart:181-182`, OTP backend `helper.php`).
- `courier_departed` : en route vers la livraison (`DeliveryDashBoard.dart:1648`).
Tous ont le Driver assigné, non terminaux, et figurent dans l'onglet « inprogress » backend (`API/OrderController::getList()` L128).

**Statuts comptés par l'exclusion actuelle, hors V2** (comptés uniquement parce qu'absents de `whereNotIn`, pas par intention codée) :
- `pending` : **NE DOIT PAS consommer** — preuve source : posé par `OrderController::store()` pour paiement online/wallet **avant** toute recherche de Driver (L184-188) ; aucune assignation depuis `pending`. Flutter `ORDER_PENDING = 'courier_pending'` est un **onglet UI** distinct (commandes offertes, réclamation → `courier_assigned`, L1565-1566), pas la valeur `pending`. Compter `pending` ne peut arriver que sur une commande réassignée/incohérente.
- `reschedule` : **AMBIGUOUS** — posé par `OrderController::isReschedule()` (L907) sur une commande qui garde son `delivery_man_id` ; repasse automatiquement en `courier_departed` le jour J (`API/OrderController::getList()` L74-79). Le Driver garde la course, mais en pause potentiellement de plusieurs jours. Décision produit requise (déjà signalée § lifecycle §7.3).
- `delayed` : **AMBIGUOUS** — aucune écriture trouvée côté Flutter (seulement libellé `Common.dart:197` et compteurs dashboard) ni transition de sortie backend ; peut être posé via `order-update` générique. Aucune preuve source qu'il doive consommer la capacité.
- `failed` : **NE DOIT PAS consommer (vraisemblablement terminal)** — aucune transition de sortie codée, compté uniquement comme « total_failed_order » (`API/UserController.php:900`). Classé **AMBIGUOUS** au sens strict (le code ne le déclare pas terminal), mais aucune preuve qu'il représente une course en cours.
- `create`, `cancelled`, `draft`, `completed` : exclus dans les deux règles (pas de Driver / terminal).

La décision produit (5 statuts) exclut `reschedule`/`delayed`/`failed`/`pending` : cohérente avec les preuves ; seul effet de bord à noter : un Driver avec des `reschedule` du jour ne les verra recomptés qu'après leur bascule en `courier_departed`.

## F. Aperçu de l'impact d'implémentation (NON implémenté)

- **Emplacement** : dans le service prévu `app/Services/AutoAssignEngineV2.php` (étape « Résolution des candidats » + recomptage dans la transaction), avec la liste des 5 statuts définie **une seule fois** (constante, ex. `Order::DRIVER_CAPACITY_STATUSES`) et réutilisée par la sélection et le recomptage. **Ne pas** modifier `autoAssignOrder()` isolément : il sera délégué au moteur (plan Phase moteur). Changement minimal si une correction intermédiaire était voulue : L54 `whereNotIn(...)` → `whereIn(<5 statuts>)` et L57 `<= 2` → `< $max` — non recommandé hors moteur.
- **Migration pour la capacité** : **aucune** nouvelle. Les statuts existent ; le comptage n'utilise que `orders.delivery_man_id`/`status`/`deleted_at`. Index recommandable plus tard (`orders(delivery_man_id, status)`) — optimisation, non requise.
- **`app_settings.max_active_orders`** : existe en local (valeur 5 vérifiée) mais la migration Phase 1 `app_settings` **n'est PAS déployée en production**. Le moteur doit lire `AppSetting::first()->max_active_orders ?? 5` (repli explicite) **ou** la migration doit être déployée avant le moteur. Sans ce repli, la colonne absente en prod donnerait `null` → `count < null` = toujours faux → **aucun Driver éligible**. Point bloquant de séquencement.
- **`users.is_available`** : aucune dépendance pour le calcul de capacité lui-même ; filtre indépendant dans la requête candidate (déployé en prod, Phase 2 FROZEN, non touché). Rappel : tous les Drivers sont à 0 par défaut.
- **Queue** : aucune dépendance (`QUEUE_CONNECTION=sync` suffit). Seuls retry/timeout en dépendent.
- **`last_assigned_at`** : aucune pour la capacité ; utilisé seulement en tie-break d'équité après le filtre de capacité. Écrit à l'assignation V2 (phase moteur).
- **Effets financiers / statut** : aucun. Le comptage est une lecture ; l'écriture d'assignation (`courier_assigned`, `saveOrderHistory`) reste identique à l'existant. Aucun impact paiement/wallet/commission.
- **Donnée à traiter séparément** : commandes anciennes bloquées (#9, #15) — nettoyage/lifecycle hors périmètre capacité.

## FILES MODIFIED

- `docs/VELOXI_CURRENT_REPORT.md`, `docs/VELOXI_TECHNICAL_AUDITS.md`
- Application source (Laravel/Flutter) : **NONE** — Database : **NONE** (SELECT uniquement) — Production : **NONE**

## VERDICT

- Bug actuel reproduit : **OUI** (source : `<= 2` ⇒ 3 commandes max ; local : #9 à 3 et #15 à 5 rejetés).
- Règle V2 suffisamment spécifiée : **OUI** (5 statuts, `< MAX`, SoftDeletes respecté, recomptage transactionnel) — réserve : repli `max_active_orders` tant que la migration `app_settings` n'est pas en prod ; `reschedule`/`delayed` = exclus par décision produit (preuves AMBIGUOUS).
- Sûr de préparer l'implémentation : **OUI**, dans `AutoAssignEngineV2`, après confirmation optionnelle prod via les requêtes READ-ONLY ci-dessus.

---

# AUTO-ASSIGN V2 — PHASE 3 — CAPACITY FOUNDATION — LOCAL IMPLEMENTATION

Date : 2026-09-28. Statut : **IMPLÉMENTÉ LOCALEMENT, EN ATTENTE DE REVUE / VALIDATION HUMAINE** (non FROZEN, non archivé comme validé). Aucun basculement du moteur actuel. Aucune production.

## 1. Implémentation

- **Service** : `app/Services/AutoAssignEngineV2.php` (nouveau, n'existait pas). Squelette minimal limité à la capacité.
- **Statuts canoniques** : `AutoAssignEngineV2::CAPACITY_STATUSES` = `courier_assigned`, `active`, `courier_picked_up`, `courier_departed`, `courier_arrived`. Liste positive unique ; aucun `NOT IN`.
- **Comptage** : `activeOrderCount(int $driverId): int` → `Order::where('delivery_man_id', $id)->whereIn('status', CAPACITY_STATUSES)->count()` ; le scope `SoftDeletes` du modèle `Order` exclut les commandes supprimées (comportement Eloquent normal).
- **Condition** : `hasCapacity(int $driverId): bool` → `activeOrderCount < maxActiveOrders()` (strict ; jamais `<=`).
- **Source de configuration** : `maxActiveOrders()` → `AppSetting::first()` → colonne Phase 1 `app_settings.max_active_orders` (seule source ; aucune valeur 5 dans le service — le défaut 5 vit uniquement dans la migration Phase 1).
- **Configuration manquante/invalide** : `resolveMaxActiveOrders(?AppSetting)` lève `App\Exceptions\AutoAssignV2ConfigurationException` (nouvelle, `RuntimeException`) si : ligne `app_settings` absente ; colonne absente (état prod actuel, migration non déployée) ; `NULL` ; valeur non entière, booléenne, décimale, texte, vide, ou `< 1`. Lecture de la valeur **brute** (non castée) : le cast `integer` transformerait `NULL`/texte en 0 plausible. **Fail closed** : aucun Driver n'est jugé éligible, aucune valeur de substitution ; l'appelant (futur moteur) devra interrompre la tentative et journaliser. `0` est traité comme invalide (ni « tout le monde saturé » silencieux, ni ouverture) — la désactivation de l'auto-assign relève de `app_settings.auto_assign`.
- **Non implémenté (phases ultérieures)** : rayon progressif, retry, jobs, timeout de proposition, équité, `last_assigned_at`, fraîcheur GPS, filtre `is_available`, verrouillage/recomptage transactionnel, assignation.
- **Aucun appelant** : `AutoAssignEngineV2` n'est référencé par aucun fichier de `app/` ni `routes/` (grep vérifié). `OrderTrait::autoAssignOrder()` et ses 4 déclencheurs inchangés.

## 2. Tests — `tests/Feature/AutoAssignV2CapacityTest.php` (43 tests, 60 assertions, 43 PASS)

Sécurité d'exécution :
- `createApplication()` surchargé : charge **toujours** `.env.localtest` (jamais `.env`, qui contient les identifiants staging/prod).
- `setUp()` : échec immédiat si la base n'est pas `veloxi_local_test`.
- `DatabaseTransactions` : chaque test est rollbacké. Fixtures isolées (Drivers et commandes créés via `DB::table()->insert`, sans événements de modèle).

| Groupe | Tests | Résultat |
|---|---|---|
| A — 5 statuts comptés (1 chacun) | 5 | PASS |
| A — exclus : `create`, `draft`, `pending`, `delayed`, `reschedule`, `failed`, `completed`, `cancelled`, + `courier_pending`, `unexpected_status` (3 chacun → 0) | 10 | PASS |
| A — liste canonique exacte ; soft-delete (2 supprimées + 1 → 1) ; isolation par Driver ; mix 13 statuts → 5 | 4 | PASS |
| B — bornes max=5 : 0,1,2,3,4 → OUI ; 5,6 → NON | 7 | PASS |
| B — 4 → OUI, ajout d'une 5ᵉ → count 5 → NON (pas de 6ᵉ) | 1 | PASS |
| C — lecture `AppSetting` (7 puis 5) ; changement 5→3→4 sur 3 commandes : OUI→NON→OUI | 2 | PASS |
| C — ligne absente, colonne absente, `NULL`, `null` row, `0` en DB, invalides (0, -1, '', 'abc', '2.5', true) → exception | 11 | PASS |
| C — aucun `??`/`?:` ni littéral `5` dans le service (scan source) | 1 | PASS |
| D — Driver 9 lecture seule : count 3, max 5, capacité OUI | 1 | PASS |
| D — Driver 15 lecture seule : count 5, max 5, capacité NON | 1 | PASS |

Exécution : les dépendances dev ne sont pas installées dans `vendor/` (copie production, pas de `phpunit`, pas d'autoload `Tests\`). Pour ne modifier ni `vendor/` ni `composer.lock`, les tests ont été lancés avec un **PHPUnit 10.5.65 phar** et un bootstrap enregistrant `Tests\` placés hors projet (scratchpad) :
```
php phpunit.phar --bootstrap <bootstrap enregistrant Tests\ → tests/> tests/Feature/AutoAssignV2CapacityTest.php
```
Pour une exécution standard ultérieure : `composer install` (dev) sur un poste de développement puis `php artisan test --filter=AutoAssignV2CapacityTest` — le test force `.env.localtest` de lui-même. Avertissement PHPUnit préexistant : schéma XML de `phpunit.xml` déprécié (non modifié).

Bug trouvé et corrigé pendant les tests : `filter_var(true, FILTER_VALIDATE_INT)` renvoie `1` → rejet explicite des booléens.

## 3. Non-régression

- `CHECKSUM TABLE` avant/après la suite : `orders`, `users`, `app_settings`, `order_histories`, `jobs` **identiques** ; `orders` 93 lignes (max id 93), `users` 17 lignes (max id 17) inchangés.
- Effet de bord connu : les compteurs InnoDB `AUTO_INCREMENT` ne sont pas rollbackés (local : `orders` → 349, `users` → 108). Aucune ligne créée ; sans impact fonctionnel (base de test locale uniquement).
- SHA-1 avant/après identiques : `app/Traits/OrderTrait.php`, `API/DriverAvailabilityController.php`, `OrderController.php`, `API/PaymentController.php`, `app/Models/*.php`, `routes/api.php`. `git diff HEAD -- app/Traits/OrderTrait.php` vide.
- `php -l` OK (3 nouveaux fichiers). `route:list` : 2 routes `driver-availability` intactes.
- Flutter : aucun fichier modifié. Paiements/finances, statuts/transitions, déclencheurs production : non touchés.
- Serveur MySQL local DBngin démarré temporairement pour les tests puis arrêté.

## 4. Fichiers

- Créés : `app/Services/AutoAssignEngineV2.php`, `app/Exceptions/AutoAssignV2ConfigurationException.php`, `tests/Feature/AutoAssignV2CapacityTest.php`
- Modifié : `docs/VELOXI_CURRENT_REPORT.md`
- Migrations : aucune. DB : aucune ligne modifiée. Production : rien.

## 5. Points à trancher avant activation

1. **Déployer la migration Phase 1 `app_settings`** avant tout appel du moteur V2 en production — sinon `AutoAssignV2ConfigurationException` (voulu : fail closed).
2. Le futur moteur doit attraper l'exception au niveau de la tentative (laisser la commande en recherche/`create`, journaliser) plutôt que la propager jusqu'à `order-save`/`payment-save` (qui ne doivent pas échouer pour une erreur de config d'assignation).
3. Le recomptage dans la transaction verrouillée (phase moteur) devra réutiliser `activeOrderCount()` / `CAPACITY_STATUSES`, pas une seconde liste.
4. Déploiement : le service est inerte tant qu'il n'est pas appelé ; ne pas le déployer seul sans besoin.

## 6. Verdict

- Implémentation locale : **FAITE** (fondation capacité uniquement).
- Moteur actuel basculé : **NON**.
- Prêt production : **NON** (migration `app_settings` non déployée ; moteur V2 non construit).
- Validation humaine requise : **OUI** (revue du service et des tests avant FROZEN).

---

# AUTO-ASSIGN V2 — PHASE 3B — AVAILABILITY + CAPACITY GATE — LOCAL IMPLEMENTATION

Date : 2026-09-28. Statut : **IMPLÉMENTÉ LOCALEMENT, EN ATTENTE DE REVUE / VALIDATION HUMAINE** (Phase 3 et 3B non FROZEN, non archivées). Moteur toujours déconnecté. Aucune production.

## 1. Implémentation

- **Service** : `app/Services/AutoAssignEngineV2.php` (étendu ; seul fichier applicatif modifié).
- **Méthode** : `passesAvailabilityAndCapacityGate(?User $driver): bool` — nom volontairement partiel : ce n'est **pas** l'éligibilité complète à l'assignation. Reçoit le modèle `User` (pas de nouvelle requête utilisateur).
- **Contrôles (ET, dans cet ordre, court-circuit)** :
  1. `$driver` non null, persisté (`exists`), non soft-deleted (`User` utilise `SoftDeletes`) ;
  2. `user_type === 'delivery_man'` ;
  3. `status === 1` (cast `integer` du modèle) ;
  4. `email_verified_at`, `otp_verify_at`, `document_verified_at` non NULL ;
  5. `is_available === true` (cast `boolean`, Phase 2) — une colonne non chargée (`null`) échoue ;
  6. `hasCapacity($driver->id)` — **réutilise** la fondation Phase 3 (`CAPACITY_STATUSES`, `activeOrderCount()`, `maxActiveOrders()`), aucune liste ni comptage dupliqué.
- **`users.status`** = autorisation du compte (admin). **`users.is_available`** = disponibilité volontaire du Driver (toggle Phase 2). Deux conditions distinctes, toutes deux requises ; aucune ne remplace l'autre.
- **Configuration** : sémantique Phase 3 conservée — `AutoAssignV2ConfigurationException` si `max_active_orders` manquant/invalide, aucun repli. La capacité étant vérifiée en dernier, l'exception n'est levée que pour un Driver ayant passé tous les autres contrôles ; un Driver déjà refusé renvoie `false` (fail closed dans les deux cas).
- **Hors périmètre (non ajouté)** : GPS (fraîcheur/coordonnées), ville, véhicule, rayon/distance, exclusions `cancelled_delivery_man_ids`, équité/`last_assigned_at`, timeout, assignation, jobs, retries, verrouillage.
- Aucun changement : modèle `User`, migrations, contrôleurs, routes, Flutter, `OrderTrait`.

## 2. Tests — `tests/Feature/AutoAssignV2AvailabilityGateTest.php` (23 tests, 31 assertions, 23 PASS)

Même sécurité que Phase 3 : `.env.localtest` forcé, garde `veloxi_local_test`, `DatabaseTransactions`, fixtures via `DB::table()->insert` (sans mass assignment), `max_active_orders=5` posé dans la transaction. Chaque cas d'échec part du Driver de base valide et ne modifie **qu'une** colonne.

| Cas | Résultat attendu | Statut |
|---|---|---|
| Driver de base valide (0/5) | PASS | ✔ |
| `null` / `User` non persisté / soft-deleted | FAIL | ✔ ×3 |
| `user_type` = `client`, `admin`, `''` | FAIL | ✔ ×3 |
| `status=0` avec `is_available=1` | FAIL | ✔ |
| `email_verified_at` / `otp_verify_at` / `document_verified_at` NULL | FAIL | ✔ ×3 |
| `status=1` + `is_available=0` | FAIL | ✔ |
| disponible + 4/5 | PASS | ✔ |
| disponible + 5/5 | FAIL | ✔ |
| disponible + 6/5 | FAIL | ✔ |
| indisponible + 0/5 | FAIL (la capacité vide ne contourne pas la disponibilité) | ✔ |
| disponible + 12 commandes hors capacité (pending, delayed, reschedule, failed, completed, cancelled) | PASS | ✔ |
| limite configurée 3 puis 4 (3 commandes) | FAIL puis PASS | ✔ |
| config absente / `0` pour Driver valide | `AutoAssignV2ConfigurationException` | ✔ ×2 |
| config absente pour Driver indisponible | FAIL sans lire la config (court-circuit documenté) | ✔ |
| Driver 9 / 15 (lecture seule) | voir §3 | ✔ ×2 |

Suite Phase 3 : **43/43 PASS** (inchangée). Total : **66 tests, 91 assertions, 66 PASS**. Exécution : même PHPUnit 10.5.65 phar hors projet (voir Phase 3 §2). Seul avertissement : schéma `phpunit.xml` déprécié (préexistant).

## 3. Données représentatives locales (lecture seule, aucune modification)

| Driver | Compte | Disponibilité | Capacité V2 | Porte 3B |
|---|---|---|---|---|
| #9 Velox Driver | `delivery_man`, `status=1`, email/OTP/documents vérifiés | `is_available=0` | 3/5 | **FAIL** (indisponible) |
| #15 Suwen | `delivery_man`, `status=0`, email/OTP/documents vérifiés | `is_available=0` | 5/5 | **FAIL** (compte inactif ; serait aussi saturé et indisponible) |

- Différence avec la production : en production (Phase 2, 2026-09-27), le Driver #9 a été basculé ON (`is_available=true`) sur Android réel. La DB locale est un instantané antérieur et tous ses Drivers ont été remis à 0 après les tests Phase 2 (§9 nettoyage). La valeur prod actuelle de #9 dépend du dernier geste du Driver et n'est pas consultée ici. Avec `is_available=1`, #9 passerait la porte en local (3 < 5).
- Driver #9 n'a pas été modifié pour faire passer le test ; le test affirme l'état réel (FAIL).

## 4. Non-régression

- `CHECKSUM TABLE` avant/après : `orders`, `users`, `app_settings`, `order_histories`, `jobs` identiques ; 93 commandes / 17 utilisateurs inchangés (compteurs `AUTO_INCREMENT` avancés, comme en Phase 3).
- SHA-1 identiques : `OrderTrait.php`, `DriverAvailabilityController.php`, `OrderController.php`, `API/PaymentController.php`, `app/Models/*.php`, `routes/api.php`, `database/migrations/*.php`. `git diff HEAD -- app/Traits/OrderTrait.php` vide.
- **Appelants runtime** : `grep -rn "AutoAssignEngineV2\|passesAvailabilityAndCapacityGate" app routes` → **aucun** en dehors du service lui-même. Utilisé uniquement par `tests/Feature/`.
- Flutter : aucun fichier modifié depuis le début de la Phase 3. Paiements/finances : non touchés. Production : rien.
- MySQL local démarré pour les tests puis arrêté.

## 5. Fichiers

- Modifié : `app/Services/AutoAssignEngineV2.php` (+ `use App\Models\User`, + méthode, en-tête).
- Créé : `tests/Feature/AutoAssignV2AvailabilityGateTest.php`.
- Docs : `docs/VELOXI_CURRENT_REPORT.md`.

## 6. Verdict

- Porte locale (compte + disponibilité + capacité) : **FAITE**.
- Moteur basculé : **NON** (aucun appelant runtime).
- Production modifiée : **NON**.
- Prêt pour le filtre d'éligibilité suivant (GPS / ville / véhicule / rayon) : **OUI**, après revue humaine de 3 + 3B.

---

# AUTO-ASSIGN V2 — PHASE 3C — GPS VALIDITY + FRESHNESS GATE — LOCAL IMPLEMENTATION

Date : 2026-09-28. Statut : **IMPLÉMENTÉ LOCALEMENT, EN ATTENTE DE REVUE / VALIDATION HUMAINE** (non FROZEN, non archivé). Moteur toujours déconnecté. Aucune production.

## A. Audit du flux GPS actuel (lecture seule, avant code)

App Flutter : `~/Documents/Veloxi/App Mobile/new design app/veloxi`. Backend : ce dépôt.

1. **Source Flutter** : `lib/delivery/screens/DeliveryDashBoard.dart` `initLocationStream()` (L256-282) — `Geolocator.getPositionStream(LocationSettings(accuracy: best, distanceFilter: 100))` (plugin `geolocator ^10.1.0`). À chaque position : `placemarkFromCoordinates()` puis, **seulement si un placemark est trouvé**, `updateUserStatus({"id": USER_ID, "latitude": "<double>", "longitude": "<double>"})`. Démarré dans `init()` (L204-206, si permission) et à chaque `AppLifecycleState.resumed` (L295) ; annulé dans `dispose()` (L361).
   - Autres usages GPS **sans envoi au backend** : `TrackingScreen.dart:71` (carte locale uniquement), `extensions/common.dart:481` `getCurrentLocationData()` (stockage local `CURRENT_LATITUDE/LONGITUDE`), `DeliveryDashBoard.dart:806` (position ponctuelle pour un écran). Les autres appels `updateUserStatus` (Splash, Login, AuthServices, Verification, UserCitySelect) n'envoient **pas** de lat/lng (app_version, player_id, otp_verify_at, city…).
2. **Endpoint** : `POST /api/update-user-status` (`routes/api.php:49`, groupe `auth:sanctum`), `RestApis.dart:911`.
3. **Laravel** : `API\UserController::updateUserStatus()` (L492-573).
4. **Champs** : `users.latitude`, `users.longitude` (affectation brute `$request->latitude/longitude` si `has()`), `users.last_location_update_at`.
5. **`last_location_update_at`** : écrit **uniquement** ici (L538-540) : `if ($request->has('latitude') && $request->has('longitude')) $user->last_location_update_at = date('Y-m-d H:i:s');` — horloge **serveur** PHP, `config/app.php` timezone `UTC`. Aucune autre écriture dans `app/`.
6. **Fréquence** : écrit à **chaque** requête contenant les deux clés — mais le client n'envoie qu'après un déplacement ≥ 100 m (`distanceFilter: 100`) + au (re)démarrage du stream. **Un Driver immobile n'envoie rien** → son horodatage vieillit même app ouverte.
7. **Validité** : colonnes `string(255) nullable` (migration `create_users_table` L30-31) ; **aucune validation** (ni numérique, ni bornes) ; `has()` est vrai pour une valeur vide → horodatage rafraîchi même avec coordonnées vides/invalides. Donc lat/lng peuvent être NULL, vides ou non numériques. (Rappel dette : `id` lu dans la requête → IDOR déjà documenté.)
8. **Premier plan / arrière-plan / app fermée** :
   - Premier plan : **OUI, mais uniquement tant que `DeliveryDashBoard` est monté** (écran liste des commandes, ouvert depuis `DHomeFragment.goToCountScreen()` L134-138). `DHomeFragment` (accueil Driver, où se trouve `DriverAvailabilityCard`) **n'envoie aucune position**.
   - Arrière-plan : **non prouvé / vraisemblablement NON** — aucune config de service de localisation en arrière-plan (`AndroidManifest` : seulement `ACCESS_FINE_LOCATION`, pas `ACCESS_BACKGROUND_LOCATION` ni service foreground ; iOS `UIBackgroundModes` = `remote-notification` uniquement ; pas de `ForegroundNotificationConfig`, `workmanager`, etc.). Le comportement exact du stream à l'écran verrouillé dépend de l'OS : **AMBIGUOUS**, non testé.
   - App fermée : **NON** (stream annulé au `dispose`, aucun mécanisme persistant).
9. **`autoAssignOrder()` actuel** : ne vérifie **pas** la fraîcheur GPS (ni `last_location_update_at`, ni validité) ; utilise lat/lng bruts dans la formule de distance (déjà documenté § audit auto-assign).
10. **Concept d'âge GPS existant** : aucun dans `app/` ; seul `app_settings.gps_max_age_minutes` (Phase 1, cast `integer`, `$hidden`) — réutilisé comme source unique.

**⚠ Constat produit important (non corrigé, hors périmètre)** : avec la règle 5 min, un Driver Disponible resté sur l'accueil (`DHomeFragment`) ou immobile > 5 min sera **inéligible** (GPS « stale »). Avant d'activer le moteur V2, il faudra un envoi périodique de position côté app pour les Drivers Disponibles (ex. heartbeat toutes les 1-2 min et/ou suppression du `distanceFilter`, stream actif hors `DeliveryDashBoard`). À décider en phase dédiée.

## B. Implémentation

- **Service** : `app/Services/AutoAssignEngineV2.php` (seul fichier applicatif modifié).
- **Méthode GPS** : `hasFreshUsableLocation(User $driver): bool` — répond uniquement à « coordonnées utilisables et assez récentes pour une NOUVELLE proposition ? ». Aucune distance/rayon.
  - Lit d'abord la config (`gpsMaxAgeMinutes()`) : une config invalide lève toujours l'exception, jamais masquée par des coordonnées invalides.
  - Coordonnées : valeurs **brutes** ; non booléen, `is_numeric`, finie, latitude ∈ [-90, 90], longitude ∈ [-180, 180] (bornes incluses). `0` / `"0"` valides. Colonne non chargée = absente = échec.
  - Horodatage : `last_location_update_at` (cast `datetime`) doit être un Carbon ; NULL/illisible → échec.
  - **Fraîcheur** : `now - gps_max_age_minutes ≤ last_location_update_at ≤ now`. **Borne inclusive** : exactement 5:00 → FRESH ; 5:01 → STALE.
  - **Horodatage futur** : strictement > now → **échec** (tolérance 0). Justification : l'horodatage est écrit par l'horloge du **serveur** (`date()`, UTC) et lu par le même serveur (même timezone `UTC`) — un futur ne peut venir que d'une donnée corrompue/manuelle ou d'un problème d'horloge ; il ne doit pas contourner la fraîcheur. Précision DB à la seconde, donc « now » exact passe.
- **Config** : `gpsMaxAgeMinutes()` / `resolveGpsMaxAgeMinutes(?AppSetting)` → `app_settings.gps_max_age_minutes`. Validation mutualisée avec `max_active_orders` via `resolvePositiveIntegerSetting()` (même règle : ligne/colonne absente, NULL, non entier, booléen, décimal, texte, vide, `< 1` → `AutoAssignV2ConfigurationException`). Aucun repli, aucun littéral 5.
- **Porte combinée** : `passesAvailabilityCapacityAndGpsGate(?User $driver)` = `passesAvailabilityAndCapacityGate($driver) && hasFreshUsableLocation($driver)` — nom limité à ce qu'elle vérifie (pas « éligible à l'assignation » : manquent ville, véhicule, rayon/distance, exclusions, équité). Aucune logique dupliquée. `passesAvailabilityAndCapacityGate()` (3B) inchangée et toujours valable pour son sous-ensemble.
- **Sémantique « nouvelle proposition uniquement »** : méthodes en lecture seule ; aucune écriture, aucune annulation/réassignation. Un GPS périmé n'affecte jamais une livraison déjà assignée (test dédié : commandes du Driver identiques avant/après).
- Non ajouté : ville, véhicule, rayon, distance, exclusions, équité, `last_assigned_at`, timeout, assignation, jobs, retries, verrouillage.

## C. Tests — `tests/Feature/AutoAssignV2GpsGateTest.php` (58 tests, 74 assertions, 58 PASS)

Même sécurité (`.env.localtest` forcé, garde `veloxi_local_test`, `DatabaseTransactions`). Temps figé : `Carbon::setTestNow('2026-09-28 12:00:00')`, réinitialisé au `tearDown`. Config posée dans la transaction (`max_active_orders=5`, `gps_max_age_minutes=5`).

| Groupe | Cas | Résultat |
|---|---|---|
| Coordonnées valides | normal, lat 0, lng 0, 0/0, négatives, lat ±90, lng ±180, types float | PASS ×10 |
| Coordonnées invalides | lat/lng NULL, vides, `' '`, `abc`, `"null"`, `48,85`, lat ±90.0001, lng ±180.0001, `INF`, booléen ; colonnes non chargées | FAIL ×16 |
| Horodatage | NULL → FAIL ; now, −4:59, −5:00 → PASS ; −5:01, −2 h, −90 j → FAIL ; +1 s, +10 min → FAIL ; via vraie ligne DB −300 s PASS / −301 s FAIL | ✔ ×10 |
| Config | lecture 12 ; 7 min avec 5 → FAIL, 10 → PASS, 6 → FAIL ; ligne absente, `0` en DB, colonne absente, NULL/0/-1/'2.5'/'abc'/''/true → exception ; config invalide + coordonnées invalides → exception ; aucun `??`/`?:`/`5` dans le service | ✔ ×15 |
| Porte combinée | dispo+capacité 4/5+GPS frais → PASS ; dispo+capacité+GPS périmé → FAIL (alors que 3B PASS) ; latitude NULL → FAIL ; indisponible+GPS frais → FAIL ; 5/5+GPS frais → FAIL ; compte inactif → FAIL ; GPS périmé ne modifie pas les commandes existantes | ✔ ×7 |

Suites précédentes : Capacity **43/43**, Availability gate **23/23**. **Total : 124 tests, 165 assertions, 124 PASS.** (Même PHPUnit 10.5.65 phar hors projet ; seul avertissement : schéma `phpunit.xml` préexistant.) Note : `tests/Feature/ExampleTest.php` (préexistant) ne doit pas être lancé tel quel : il démarre sur `.env` (identifiants staging/prod).

## D. Données locales représentatives (lecture seule, heure réelle 2026-09-28 ~13:15 UTC)

| Driver | lat / lng | `last_location_update_at` | Âge | GPS utilisable | Frais (5 min) | Porte 3B | Porte 3C |
|---|---|---|---|---|---|---|---|
| #9 | 48.94291577655998 / 2.442384241232523 | 2026-06-20 20:38:34 | ~100 jours | OUI | NON | FAIL (`is_available=0`) | **FAIL** |
| #15 | 48.9429817 / 2.4424654 | 2026-03-25 20:53:15 | ~187 jours | OUI | NON | FAIL (`status=0`, indispo, 5/5) | **FAIL** |

GPS périmé attendu (instantané local ancien) — **pas un bug**. Aucune modification de ces Drivers.

## E. Non-régression

- `CHECKSUM TABLE` avant/après : `orders`, `users`, `app_settings`, `order_histories`, `jobs` identiques.
- SHA-1 identiques : `OrderTrait.php`, `DriverAvailabilityController.php`, **`API/UserController.php`** (flux GPS actuel), `OrderController.php`, `API/PaymentController.php`, `app/Models/*.php`, `routes/api.php`, `database/migrations/*.php`.
- Appelants runtime : `grep "AutoAssignEngineV2|passesAvailability|hasFreshUsableLocation" app routes` → **aucun** hors service.
- Flutter (`lib`, `pubspec.yaml`, `android`, `ios`) : aucun fichier modifié. Paiements/finances, cycle de vie commandes : non touchés. Pas de queue, retry, assignation, distance.
- MySQL local démarré pour les tests puis arrêté.

## F. Fichiers

- Modifié : `app/Services/AutoAssignEngineV2.php` (GPS + config mutualisée + porte combinée).
- Créé : `tests/Feature/AutoAssignV2GpsGateTest.php`.
- Docs : `docs/VELOXI_CURRENT_REPORT.md`.

## G. Verdict

- Fondation GPS : **FAITE** (locale).
- Moteur basculé : **NON**.
- Production modifiée : **NON**.
- Prêt pour ville / véhicule / rayon : **OUI** côté code, après revue humaine de 3 / 3B / 3C — **avec réserve produit** : le flux GPS Flutter actuel (envoi uniquement sur `DeliveryDashBoard`, filtre 100 m, pas d'arrière-plan) rendra la plupart des Drivers Disponibles « stale » sous 5 min ; à traiter avant activation du moteur.

---

# AUTO-ASSIGN V2 — PHASE 3E — SECURE DRIVER LOCATION ENDPOINT — LOCAL IMPLEMENTATION

Date : 2026-09-28. Statut : **IMPLÉMENTÉ LOCALEMENT (backend), EN ATTENTE DE REVUE / VALIDATION HUMAINE** (non FROZEN, non archivé). Flutter non modifié. Moteur V2 toujours déconnecté. Aucune production.

## 0. Contexte

Décisions Phase 3D (fournies par l'utilisateur ; **aucune section Phase 3D n'existe dans ces docs**, consignées ici telles quelles) : heartbeat GPS au premier plan toutes les 2 min, uniquement si `is_available=true` et app au premier plan ; pas de suivi en arrière-plan ; passage ON conditionné plus tard à un envoi GPS frais réussi ; ne pas réutiliser le contrat d'identité de `update-user-status` (id fourni par Flutter).

Patterns vérifiés avant code : `DriverAvailabilityController` (identité `$request->user()`, 403 `permission_denied_for_account`, `Validator` → 422 `json_message_response`, affectation explicite), groupe `auth:sanctum` + `assign_user_role` (`routes/api.php:38`), `UserController::updateUserStatus()` (L492-573, affectation brute sans validation, `id` lu dans la requête), colonnes `users.latitude/longitude` `string(255) nullable` sans cast, `last_location_update_at` cast `datetime`. Flutter `buildHttpResponse` envoie `jsonEncode(request)` seul (aucun champ ajouté) → liste blanche stricte compatible.

## 1. Implémentation

- **Contrôleur** : `app/Http/Controllers/API/DriverLocationController.php` (nouveau), méthode `update`.
- **Route** : `POST /api/driver-location` (`routes/api.php`, +1 ligne après `driver-availability`). Middleware (vérifié `route:list -v`) : `api`, `Authenticate:sanctum`, `AssignUserRole`.
- **Identité** : exclusivement `$request->user()`.
- **Autorisation** : `user_type === 'delivery_man'` ET `(int) status === 1`, sinon 403 (`message.permission_denied_for_account`). `users.status` = autorisation du compte (sémantique Phase 2).
- **`is_available` NON requis** : la séquence ON future est 1) obtenir GPS, 2) l'envoyer avec succès, 3) puis `is_available=true`. Exiger `is_available=true` ici rendrait cette séquence impossible. L'endpoint ne modifie jamais `is_available` (ni ON ni OFF).
- **Payload accepté** : uniquement `latitude`, `longitude`. **Toute autre clé** (corps ou query string) → **422** `Unexpected fields: …` — donc `id`, `user_id`, `delivery_man_id`, `last_location_update_at`, `timestamp`, `created_at`, `updated_at`, `status`, `is_available`, etc. sont rejetés (pas ignorés silencieusement).
- **Validation** : `latitude` `required|numeric|between:-90,90`, `longitude` `required|numeric|between:-180,180` → 422. `numeric` = `is_numeric` : rejette NULL, vide (converti en NULL par `ConvertEmptyStringsToNull`), texte, `"null"`, `48,85`, `INF`, `NaN`, booléen, tableau ; `1e3` numérique mais hors bornes. `0` valide.
- **Écriture** : `latitude`/`longitude` = valeur validée convertie en chaîne (colonnes `string`, aucune normalisation) ; `last_location_update_at = now()` (horloge serveur, timezone app `UTC`, même source que `updateUserStatus()` et que la porte GPS 3C). Aucun horodatage client accepté. `$user->save()` (effet Eloquent normal : `users.updated_at` mis à jour).
- **Réponse** : `200 {"location_updated": true}` — aucun champ utilisateur exposé.
- **Non touché** : `status`, `is_available`, `last_assigned_at`, profil, FCM, ville, véhicule, vérifications, commandes, Auto-Assign.

## 2. Tests — `tests/Feature/DriverLocationEndpointTest.php` (57 tests, 145 assertions, 57 PASS)

Même sécurité : `.env.localtest` forcé, garde `veloxi_local_test`, `DatabaseTransactions`, temps figé `2026-09-28 12:00:00`. Authentification par **vrais tokens Sanctum** (créés dans la transaction, rollbackés) via toute la pile middleware (`Sanctum::actingAs` indisponible : requiert Mockery, dépendance dev non installée).

| Groupe | Cas | Résultat |
|---|---|---|
| Autorisation | non authentifié 401 ; Client 403 ; Admin 403 ; Driver `status=0` 403 (lignes inchangées) ; Driver actif 200 + lat/lng/horodatage écrits ; token réel bout en bout 200 | ✔ ×6 |
| Identité | A met à jour A seul, B identique ; `id`/`user_id`/`delivery_man_id`=B → 422, A et B identiques ; `?id=B` en query → 422 | ✔ ×5 |
| Coordonnées valides | France (chaînes, nombres), lat 0, lng 0, 0/0, lat ±90, lng ±180, négatives | 200 ×10 |
| Coordonnées invalides | lat/lng/les deux manquants, NULL, vides, `abc`, `"null"`, `48,85`, ±90.0001, ±180.0001, `INF`, `NaN`, `1e3`, booléen, tableau | 422 ×20, ligne inchangée |
| Horodatage | écrit à l'heure serveur ; +2 min → nouvelle valeur ; `last_location_update_at`/`timestamp`/`created_at`/`updated_at` client → 422, rien écrit | ✔ ×5 |
| Autres champs | `status`, `is_available`, `last_assigned_at`, `city_id`, `vehicle_id`, `fcm_token`, `name` → 422, rien écrit | ✔ ×7 |
| Effets de bord | Driver indisponible → 200 et reste `is_available=0` ; disponible reste 1 ; toutes les colonnes `users` sauf lat/lng/horodatage/`updated_at` identiques (status, is_available, last_assigned_at, vérifications, city_id, vehicle_id…) ; `orders` (dont 2 actives du Driver), `payments`, `wallets`, `wallet_histories`, `withdraw_requests` identiques ; réponse = `{"location_updated": true}` exactement | ✔ ×4 |

Suites précédentes inchangées : Capacity 43/43, Availability gate 23/23, GPS gate 58/58. **Total : 181 tests, 310 assertions, 181 PASS.**

## 3. Ancien endpoint `update-user-status` (NON modifié)

`UserController::updateUserStatus()` : hash identique, route inchangée ; Flutter actuel en dépend toujours (GPS `DeliveryDashBoard`, app_version, player_id, otp_verify_at, ville…). **Dette sécurité documentée, non corrigée** : `$user_id = $request->id ?? auth()->user()->id` → tout utilisateur authentifié peut modifier un autre utilisateur (dont `status`, `otp_verify_at`, `document_verified_at`, lat/lng) ; aucune validation des coordonnées ; horodatage rafraîchi même avec coordonnées vides. À traiter dans une phase dédiée après migration de Flutter vers `driver-location`.

## 4. Non-régression

- `CHECKSUM TABLE` avant/après : `orders`, `users`, `app_settings`, `order_histories`, `jobs`, `payments`, `wallets`, `wallet_histories`, `personal_access_tokens`, `model_has_roles` identiques.
- SHA-1 identiques : `AutoAssignEngineV2.php`, `OrderTrait.php`, `DriverAvailabilityController.php`, `API/UserController.php`, `OrderController.php`, `API/PaymentController.php`, `app/Models/*.php`, `database/migrations/*.php`.
- `routes/api.php` : seule ligne ajoutée `Route::post('driver-location', …)`.
- `AutoAssignEngineV2` : aucun appelant runtime (grep `app/` `routes/`).
- Flutter (`lib`, `pubspec.yaml`, `android`, `ios`) : aucun fichier modifié. Aucune migration, aucun schéma, aucune production.
- `php -l` OK. MySQL local démarré pour les tests puis arrêté.

## 5. Fichiers

- Créés : `app/Http/Controllers/API/DriverLocationController.php`, `tests/Feature/DriverLocationEndpointTest.php`.
- Modifiés : `routes/api.php` (+1 ligne), `docs/VELOXI_CURRENT_REPORT.md`.

## 6. Déploiement futur (non fait)

Contrôleur + 1 ligne de route uniquement (patch chirurgical sur `routes/api.php` prod, comme Phase 2). Aucune migration requise (colonnes existantes). Indépendant de la migration `app_settings`.

## 7. Verdict

- Endpoint sécurisé : **FAIT** (local).
- Flutter l'utilise : **NON** (phase heartbeat à venir).
- Production modifiée : **NON**.
- Sûr pour l'intégration heartbeat : **OUI**, après revue humaine.

---

# AUTO-ASSIGN V2 — PHASE 3E — PRODUCTION DEPLOYMENT — PREPARED, NOT EXECUTED BY CLAUDE

Date : 2026-09-28. Statut : **NON DÉPLOYÉ** (en attente d'exécution humaine). Phase 3E reste « implémentée localement » ; Phase 3F non concernée.

- **Accès** : SSH `cornufer.o2switch.net:22` injoignable depuis ce poste (timeout ; hôte absent de `known_hosts` → les déploiements précédents n'ont pas été faits d'ici ; o2switch exige l'autorisation d'IP SSH). Aucune modification production effectuée par Claude.
- **Pré-contrôle HTTPS non mutant (sans authentification)** : `POST https://hub.veloxi.fr/api/driver-location` → **404** (route absente en production, attendu) ; `POST /api/driver-availability` → **401** (route Phase 2 présente et protégée).
- **Runbook** : `docs/deploy/phase3e_production_runbook.sh` (bash, cPanel Terminal). Périmètre strict : contrôleur `DriverLocationController.php` (contenu embarqué, vérifié SHA-256 `8326fb8c17cb161362606cd56778a97fb1694b46bd2de49f7d5116cec57aea70`) + insertion chirurgicale d'1 ligne après la route `driver-availability` POST (même groupe `auth:sanctum` + `assign_user_role`, même indentation / fin de ligne). Garde-fous STOP : chemin, contrôleur/route déjà présents, syntaxe, ancre unique, cache de routes présent, checksum, `php -l`, diff = exactement 1 ligne ajoutée (sinon restauration automatique de la sauvegarde + suppression du contrôleur). Sauvegarde `~/veloxi_backups/phase3e_<horodatage>/api.php`. Vérifications : `route:list -v`, smoke non authentifié (attendu 401), dernières lignes du log, hashes `OrderTrait`/`DriverAvailabilityController`/`UserController`/`PaymentController` inchangés, absence de `AutoAssignEngineV2`. Aucune migration, aucune commande de cache, aucune écriture DB.
- **Dry-run local** (copie de `routes/api.php` sans la ligne, shim `sha256sum`) : checksum OK, contrôleur identique octet par octet, patch → diff d'exactement 1 ligne, résultat identique au `routes/api.php` local.
- À compléter après exécution humaine : chemin de sauvegarde, sortie `route:list -v`, résultats smoke, puis validation runtime authentifiée Android (Phase 3F).

---

# AUTO-ASSIGN V2 — PHASE 3G — ÉLIGIBILITÉ COMMANDE + SÉLECTION DU MEILLEUR DRIVER

Date : 2026-10-01. Statut : **PHASE 3G — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md` § "AUTO-ASSIGN V2 — PHASE 3G — HUMAN VALIDATED / FROZEN"). Moteur toujours déconnecté. Aucune production.

Contexte : Phase 3F (heartbeat GPS Android + iOS) HUMAN VALIDATED / FROZEN — voir `~/Developer/veloxi/docs/VELOXI_CURRENT_REPORT.md` (docs Flutter et backend divergentes, non fusionnées ici). Phase 3E (`POST /api/driver-location`) en production selon ce même rapport Flutter.

## 1. Inspection préalable (lecture seule)

**Véhicule — représentation actuelle :**
- `users.vehicle_id` (`bigint unsigned NULL`, migration `2024_08_06_124051`), relation `User::vehicle()` → table `vehicles` (`title`, `type` all/city_wise, `city_ids`, `status`…). Local : un seul véhicule « Velo ou scooter » (id 1) ; Drivers #9/#15 → `vehicle_id=1`.
- `deliveryman_vehicle_histories` (historique `vehicle_info` JSON, `is_active`) et `order_vehicle_histories` existent.
- `orders.vehicle_id` / `vehicle_data` existent (héritage du template) ; local : **0 commande** avec `vehicle_id` ; `app_settings.is_vehicle_in_order = 0`.
- Ancien `autoAssignOrder()` : `->when($vehicle, where('vehicle_id', $vehicle))` (correspondance Order ↔ Driver si la commande a un véhicule). **Non modifié.**
- Documents : modèle générique `documents` (`is_required`, `status`) + `delivery_man_documents` ; la vérification se résume à `users.document_verified_at`. **Aucune notion « véhicule validé »** (type vélo/moto, immatriculation, assurance) dans le modèle actuel ; les gates V2 ne l'exigent pas.
- **Règle appliquée** : le client ne choisit jamais le véhicule → **aucune correspondance Order ↔ Driver véhicule dans V2** ; aucune exigence véhicule ajoutée (rien inventé).
- **Gap documenté (futur chantier Driver Vehicle, hors scope)** : type vélo/moto déclaré à l'inscription, immatriculation + assurance pour moto, validation véhicule Véloxi, demande de changement depuis l'onglet Véhicule.

**Pickup — format réel** : `orders.pickup_point` = `longtext` JSON (contrainte CHECK JSON en local), décodé par l'accessor `Order::getPickupPointAttribute()` (`json_decode(..., true)`). Coordonnées stockées en **chaînes** : `{"address": "...", "latitude": "48.943348", "longitude": "2.4422247", ...}` ; certaines commandes ont `latitude`/`longitude` à `null` (ex. #89).

**Ville/zone** : `orders.city_id` et `users.city_id` (`bigint unsigned`), même modèle que l'ancien moteur (`where('city_id', $order->city_id)`).

## 2. Implémentation — `app/Services/AutoAssignEngineV2.php` (seul fichier applicatif modifié)

- `selectCandidate(Order $order, float $radiusKm, array $excludedDriverIds = []): ?User` — meilleur Driver, **lecture seule**.
- `eligibleCandidates(Order, radiusKm, excluded): array` — candidats éligibles (triés par id) avec `distance_km`, `active_count` (structure exposée pour les tests / un futur dry-run).
- `activeOrderCounts(int[] $ids): array` — comptage **groupé** (1 requête) avec exactement `CAPACITY_STATUSES` + scope SoftDeletes, testé égal à `activeOrderCount()` ; évite un second N+1 pour le classement.
- `normalizeExcludedDriverIds(array)` — entiers > 0 (int ou chaîne entière, espaces tolérés), dédoublonnés ; booléens, null, décimaux, texte, tableaux ignorés.
- `distanceKm()` — Haversine, km, `EARTH_RADIUS_KM = 6371.0` (même rayon que l'unité km de l'ancien moteur).
- `closeDriverToleranceMeters()` / `resolveCloseDriverToleranceMeters()` — `app_settings.close_driver_tolerance_meters`, validation stricte (entier ≥ 0 ; ligne/colonne absente, NULL, négatif, décimal, texte, vide, booléen → `AutoAssignV2ConfigurationException`). `0` valide = « plus proche uniquement ». Aucun repli.
- Refactor interne : `resolvePositiveIntegerSetting()` → `resolveIntegerSetting($setting, $column, $min)` (privé) ; `max_active_orders` et `gps_max_age_minutes` gardent `min = 1` (comportement identique, suites 3/3C vertes).
- Docblocks 3B/3C mis à jour (renvoi vers les règles commande de 3G ; plus de mention « vehicle »).

### Pipeline d'éligibilité (`eligibleCandidates`)
1. Rayon : nombre fini > 0, sinon `InvalidArgumentException` (paramètre interne).
2. Pickup : tableau avec `latitude` ∈ [-90, 90] et `longitude` ∈ [-180, 180] numériques finis (même `isValidCoordinate` que la porte GPS ; `0` valide). Absent/invalide → **aucun candidat**.
3. `orders.city_id` entier > 0, sinon aucun candidat.
4. SQL : `users.city_id = order.city_id`, `user_type = delivery_man`, `id NOT IN (exclusions normalisées)`, hors soft-deleted. (Pré-filtre de performance ; la porte reste l'autorité.)
5. PHP : coordonnées Driver invalides → ignoré (la porte GPS les rejetterait) ; `distance ≤ radiusKm` (**borne incluse**, tolérance flottante 1 mm).
6. `passesAvailabilityCapacityAndGpsGate()` (3B + 3C) **réutilisée telle quelle** — aucune règle dupliquée.
7. Charge par `activeOrderCounts()` (groupé).

Les exclusions sont **uniquement** celles passées en paramètre : `orders.cancelled_delivery_man_ids` (héritage) **n'est pas lu**.

### Sélection (`selectCandidate`) — ordre produit figé
0. Lecture de la tolérance **en premier** (config invalide → exception même sans candidat).
1. Garder la **charge minimale** (`active_count`) — la charge prime sur la proximité.
2. `d0` = distance du plus proche **dans ce groupe**.
3. Groupe proche : `distance ≤ d0 + tolérance` (inclus, ±1 mm).
4. Tri : `last_assigned_at` **NULL d'abord** (jamais assigné par V2), puis le plus ancien ; puis distance ; puis plus petit `user.id`. Une valeur `last_assigned_at` illisible est classée comme la plus récente (jamais comme NULL).

Exemple produit vérifié : A 1,0 km récent / B 1,4 km ancien / C 1,7 km NULL, tolérance 500 m → **B** (C hors groupe : 1,7 > 1,5).

### Lecture seule
Aucune écriture : ni `delivery_man_id`, `status`, `assignment_proposed_at`, `search_*`, `last_assigned_at`, `is_available` ; aucun job, notification, OneSignal. Vérifié par journal de requêtes (SELECT uniquement) et comparaison complète `users`/`orders` avant/après.

## 3. Tests — `tests/Feature/AutoAssignV2SelectionTest.php` (78 tests, 151 assertions, 78 PASS)

Même sécurité : `.env.localtest` forcé, garde `veloxi_local_test`, `DatabaseTransactions`, temps figé `2026-10-01 12:00:00`, réglages posés dans la transaction (`max_active_orders=5`, `gps_max_age_minutes=5`, `close_driver_tolerance_meters=500`). Fixtures dans une ville dédiée (`990001`) → Drivers réels #9/#15 (ville 1) jamais impliqués. Géométrie : pickup (48.9, 2.4), Drivers plein nord sur le même méridien à N km.

| Groupe | Cas | Résultat |
|---|---|---|
| A — Commande/zone | même ville ✔ ; autre ville / `city_id` NULL exclus ; commande sans ville → null ; pickup invalide (NULL, `{}`, lat/lng manquant, null, vide, texte, `48,9`, hors bornes, booléen, scalaire JSON, liste JSON) → aucun candidat ; pickup (0,0) valide | PASS |
| B — Véhicule | `order.vehicle_id` ≠ `driver.vehicle_id` → candidat ; commande avec véhicule + Driver sans véhicule → candidat ; commande sans véhicule → tous ; aucun `vehicle_id` dans le service (scan source) | PASS |
| C — Exclusions | exclu jamais candidat, autres restent ; tous exclus → null ; liste mixte (chaînes, doublons, espaces, `abc`, vide, null, booléens, 0, négatif, 2.5, `1e3`, tableau) ; normalisation unitaire | PASS |
| D — Rayon | intérieur ✔ ; distance exacte calculée par le moteur = rayon ✔ ; 2 km nominal / rayon 2 ✔ ; 2,001 km / rayon 2 exclu ; distance en km ; référence Haversine (1° méridien = R·π/180, Paris–Londres ≈ 343,5 km, symétrie) ; rayon 0 / négatif / NAN / INF → exception | PASS |
| E — Gates existants | indisponible, compte inactif, non-Driver, email/OTP/documents non vérifiés, GPS périmé (5:01), sans horodatage, futur (+1 s), latitude NULL, soft-deleted → exclus ; 5/5 exclu ; GPS à exactement 5:00 candidat ; candidats = exactement ceux qui passent `passesAvailabilityCapacityAndGpsGate()` | PASS |
| F — Charge | A 1 active / 3 km vs B 2 actives / 0,5 km → **A** ; statuts hors capacité non comptés ; comptage groupé = comptage unitaire | PASS |
| G — Proximité | à charge égale le plus proche gagne ; proximité évaluée seulement dans le groupe à charge minimale | PASS |
| H — Fairness | exemple produit → B ; +400 m plus ancien gagne ; +500 m exact dans le groupe ; +501 m hors groupe ; NULL prioritaire ; plusieurs NULL → plus proche ; même date → plus proche ; égalité complète (NULL et daté) → plus petit id ; fairness ne contourne jamais la charge ; tolérance 0 ; tolérance lue en base (500 → 900 change le résultat) | PASS |
| I — Config | 500/750 lus ; 0 valide ; NULL, -1, '', 'abc', '2.5', true, colonne absente → exception ; ligne `app_settings` absente → exception à la sélection ; aucun `??`/`?:`/`500` dans le service | PASS |
| J — Lecture seule | SELECT uniquement (query log) ; `users`/`orders` identiques ; `delivery_man_id`, `status`, `assignment_proposed_at`, `search_*`, `last_assigned_at` inchangés ; modèle retourné non modifié | PASS |
| K — Runtime | aucun fichier de `app/`, `routes/`, `resources/` (hors service) ne référence `AutoAssignEngineV2` / `selectCandidate` / `eligibleCandidates` | PASS |

**Non-régression V2** (relancées après modification) : Capacity **43/43**, Availability gate **23/23**, GPS gate **58/58**, Driver location endpoint **57/57**. **Total V2 : 259 tests, 461 assertions, 259 PASS.** Exécution : PHPUnit 10.5.65 phar + bootstrap `Tests\` hors projet (cf. Phase 3 §2). Seul avertissement : schéma `phpunit.xml` déprécié (préexistant).

Corrections en cours de phase (tests uniquement) : valeur de référence Haversine erronée dans le test ; helper de fixture adapté aux Drivers soft-deleted (`withTrashed`) ; cas « pickup non-JSON » retiré (impossible : contrainte CHECK JSON sur `orders.pickup_point` en local).

## 4. Non-régression

- `CHECKSUM TABLE` avant/après (suites complètes) : `orders`, `users`, `app_settings`, `order_histories`, `jobs`, `payments`, `wallets` **identiques**.
- SHA-1 avant/après : `OrderTrait.php`, `OrderController.php`, `app/Http/Controllers/API/*.php`, `app/Models/*.php`, `routes/*.php`, `database/migrations/*.php` **identiques** ; seul `AutoAssignEngineV2.php` a changé. `git diff HEAD -- app/Traits/OrderTrait.php` vide.
- Appelants runtime : `grep -rn "AutoAssignEngineV2|selectCandidate|eligibleCandidates" app routes resources` → **aucun** hors service.
- Flutter, `DriverLocationHeartbeat`, paiements/finances, routes, contrôleurs : non touchés. Aucune migration, aucune queue, aucune production.

## 5. Fichiers

- Modifié : `app/Services/AutoAssignEngineV2.php`.
- Créé : `tests/Feature/AutoAssignV2SelectionTest.php`.
- Docs : `docs/VELOXI_CURRENT_REPORT.md` (cette section).

## 6. Limites connues / points pour la suite

- Requêtes par candidat dans le rayon : la porte 3B/3C réutilisée fait ~3 requêtes par Driver (2× `AppSetting::first()` + 1 comptage). Acceptable au lancement (filtrage ville + rayon avant la porte) ; à optimiser seulement si nécessaire, sans changer la définition de capacité.
- La sélection ne vérifie pas le statut de la commande (ex. déjà assignée) : responsabilité de la future transaction d'assignation (verrou + recomptage).
- Hors scope (non implémenté) : rayon progressif 2→7 km, retry 30 s, queue/jobs, état `search_*`, proposition 60 s, accept/refuse/timeout, écriture `last_assigned_at`, transaction/verrouillage, push/OneSignal, choix client après 5 min, workflow véhicule Driver, Flutter, production.

## 7. Verdict

- Sélection read-only : **FAITE** (locale).
- Moteur basculé / runtime caller : **NON**. Ancien `autoAssignOrder()` : **non modifié**.
- Production : **NON touchée**. Flutter : **NON**. Paiement : **NON**.
- **PHASE 3G — HUMAN VALIDATED / FROZEN**.

## 8. Clôture humaine (2026-10-01)

**PHASE 3G — HUMAN VALIDATED / FROZEN.** Documentation uniquement : aucun code, test, migration, Flutter ni production modifié lors de la clôture.

Décisions humaines (les deux points laissés ouverts) :
1. **`close_driver_tolerance_meters = 0` AUTORISÉ** : aucune tolérance géographique supplémentaire ; seuls les candidats à la distance minimale d0 entrent dans le départage fairness ; aucun minimum artificiel de 1 m.
2. **`radiusKm` invalide = ERREUR** (`InvalidArgumentException`) : 0, négatif, NaN, infini/non fini. Jamais converti en « aucun Driver disponible ».

Règles 3G FROZEN :
- aucun choix de véhicule par le client ; aucune correspondance `order.vehicle_id` ↔ `driver.vehicle_id` dans V2 ;
- même `city_id` ; commande sans `city_id` → aucun candidat ;
- exclusions fournies explicitement (l'ancien `cancelled_delivery_man_ids` n'est pas lu) ;
- pickup obligatoire et valide ; distance Haversine (km) ; rayon inclusif ;
- gates Availability + Capacity + GPS (3B/3C) réutilisés ;
- charge active minimale PRIORITAIRE sur la proximité → distance minimale d0 → groupe `d0 + close_driver_tolerance_meters` → `last_assigned_at` le plus ancien, **NULL prioritaire** → égalité : distance puis plus petit `user.id` ;
- sélection strictement READ-ONLY : aucune assignation, aucune écriture `last_assigned_at` ;
- aucun runtime caller ; ancien `OrderTrait::autoAssignOrder()` inchangé.

Résultats validés : Phase 3G **78/78 PASS (151 assertions)** ; non-régression V2 Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57 → **259/259 PASS**. Production : NON touchée. Flutter : NON touché. Paiement : NON touché. Runtime : NON branché.

Dette séparée conservée : **DRIVER VEHICLE WORKFLOW** (vélo/moto, immatriculation moto, assurance moto, validation, demande de changement depuis l'onglet Véhicule) — chantier distinct d'Auto-Assign 3G.

---

# AUTO-ASSIGN V2 — PHASE 3H — PROPOSITION ATOMIQUE

Date : 2026-10-01. Statut : **PHASE 3H — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). **Réserve production** : voir §8. Moteur toujours déconnecté (aucun appelant runtime). Aucune production. Phase 3G (FROZEN) réutilisée sans modification de règle.

## 1. Constats préalables (lecture seule)

- État d'entrée réel : l'ancien moteur est appelé sur des commandes `status = 'create'` (`OrderController::store` L247-254, `PaymentController` L122-130 et L395-404).
- **Mode enchère** : le mode enchère est actuellement désactivé et hors scope du lancement Auto-Assign V2 (local : `app_settings.is_bidding_in_order = 0`). Toute réactivation future nécessitera une revue de compatibilité avec Auto-Assign V2. Aucune logique d'enchère dans V2.
- `saveOrderHistory('courier_assigned')` déclenche des notifications (`$sendTo = ['client','delivery_man']`) → **non utilisé** en 3H.
- `Order`/`User` : aucun observer sur save (seulement `deleted`/`restoring`).
- MySQL local 8.4.7, InnoDB, isolation par défaut **REPEATABLE READ**. **`orders.delivery_man_id` n'a aucun index** (seuls PRIMARY, `client_id`, `is_reschedule`).

## 2. Implémentation — `app/Services/AutoAssignEngineV2.php` (seul fichier applicatif modifié)

`proposeAssignment(Order $order, float $radiusKm, array $excludedDriverIds = []): ?User`

Pré-conditions (avant toute transaction) : rayon fini > 0 sinon `InvalidArgumentException` ; commande persistée sinon `InvalidArgumentException` ; connexion MySQL/MariaDB sinon `LogicException` ; **aucune transaction ouverte** sinon `LogicException` (la méthode doit posséder sa transaction pour garantir isolation et atomicité).

Transaction (isolation **READ COMMITTED**, posée par `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` juste avant chaque `BEGIN`, n'affecte que cette transaction) :
1. Recharge + verrou de la commande : `Order::whereKey($id)->lockForUpdate()->first()` — l'instance passée n'est ni utilisée pour décider ni modifiée.
2. Commande proposable : `status = 'create'`, `delivery_man_id` NULL, non soft-deleted. Sinon **null sans écriture** (idempotent : commande déjà `courier_assigned`/assignée/autre statut laissée intacte).
3. `selectCandidate()` (3G) sur la commande verrouillée.
4. Verrou de la ligne `users` du Driver choisi (`lockForUpdate`).
5. Revalidation **après verrou** : le Driver doit encore figurer dans `eligibleCandidates()` (3G) — ville, rayon, exclusions, porte 3B/3C complète (compte, rôle, vérifications, `is_available`, GPS) et **recomptage de capacité** dans la transaction. Aucune règle dupliquée.
6. Si le Driver n'est plus éligible : **exclu pour cet appel uniquement** (liste locale, non persistée), puis nouvelle sélection 3G → candidat suivant. Boucle finie (la liste d'exclusion croît strictement). Plus de candidat → null sans écriture.
7. Sinon écriture explicite (pas d'affectation de masse), même instant `now()` :
   `order.delivery_man_id`, `order.status = 'courier_assigned'`, `order.assignment_proposed_at` ; `driver.last_assigned_at`. Commit.

**Pourquoi READ COMMITTED** :
- `orders.delivery_man_id` n'a aucun index : un recomptage verrouillant (`FOR UPDATE` / `LOCK IN SHARE MODE`) parcourrait et verrouillerait toute la table `orders`, bloquant tout le flux commandes pendant chaque proposition.
- Le verrou `FOR UPDATE` sur la ligne `users` du Driver choisi **sérialise les propositions V2 concurrentes pour ce Driver** : une seconde proposition visant le même Driver attend que la première ait commité ou annulé.
- En READ COMMITTED, chaque lecture voit les données commitées au moment de la lecture : le recomptage effectué **après** ce verrou voit donc la proposition commitée juste avant. En REPEATABLE READ (défaut MySQL), il relirait l'instantané pris au début de la transaction et accepterait une 6ᵉ course.
- **Démontré avec une vraie seconde connexion MySQL** : sans `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, le test de course de capacité produit **6/5** (mutation M1, §3) ; avec, jamais plus de 5.
- **Compatibilité production NON validée** : testé uniquement sur MySQL 8.4.7 local. Avant tout branchement production, le moteur et la version réels de la base o2switch (MySQL ou MariaDB) devront être vérifiés, et les tests de concurrence rejoués sur un moteur équivalent. À ce moment-là, l'intérêt d'un index sur `orders.delivery_man_id` (migration) pourra être réévalué. **Aucun index ni migration ajouté en 3H.**

**Deadlock** : deux propositions peuvent détenir chacune un Driver rejeté puis viser l'autre ; MySQL annule alors l'une (1213/40001). La transaction est **rejouée intégralement** (isolation reposée) jusqu'à 3 tentatives au total ; au-delà, l'exception remonte. Les autres erreurs SQL (ex. 1205 lock wait timeout) ne sont pas rejouées.

**Aucun effet secondaire** : pas d'historique de commande, notification, OneSignal, job, `dispatch`, `search_*`, persistance d'exclusions, colonnes héritées `auto_assign`/`assign_datetime`/`cancelled_delivery_man_ids`. Aucun point d'extension réservé aux tests dans le code métier.

Constantes : `PROPOSABLE_ORDER_STATUS = 'create'`, `PROPOSAL_STATUS = 'courier_assigned'`. `CAPACITY_STATUSES` et `max_active_orders` inchangés : la proposition compte immédiatement dans la capacité.

## 3. Tests — `tests/Feature/AutoAssignV2ProposalTest.php` (51 tests, 214 assertions, 51 PASS — après mini-correction §7)

Sécurité : `.env.localtest` forcé, garde `veloxi_local_test`. **Pas de `DatabaseTransactions`** (la méthode refuse une transaction englobante, et le concurrent ne voit que du commité) : fixtures commitées dans une ville dédiée (`990101`), supprimées en `tearDown()` ; `app_settings` restauré. **Concurrence réelle** : processus PHP enfant avec sa propre connexion PDO MySQL qui prend un verrou de ligne, modifie, attend 1,5 s puis commite ; le test vérifie que `proposeAssignment()` a réellement attendu le verrou (> 0,9 s).

| Groupe | Cas | Résultat |
|---|---|---|
| Proposition valide | `delivery_man_id`, `courier_assigned`, `assignment_proposed_at`, `last_assigned_at` (même instant) ; seules ces colonnes (+ `updated_at`) changent ; `search_*`, `auto_assign`, `assign_datetime`, `cancelled_delivery_man_ids` intacts ; instance appelante non modifiée ; suit la sélection 3G ; exclusions explicites ; rotation fairness après proposition | PASS |
| Aucun candidat | aucun Driver éligible / pickup invalide → null, commandes et Drivers identiques | PASS |
| État commande | 12 statuts non proposables (draft, pending, courier_assigned, active, picked_up, departed, arrived, completed, cancelled, delayed, reschedule, failed) → null, rien écrit ; `create` avec Driver déjà présent ; 2ᵉ appel idempotent (instance périmée) ; soft-deleted | PASS |
| Capacité | 4/5 reçoit → 5/5 → commande suivante refusée ; 5/5 jamais proposé | PASS |
| Revalidation après verrou (connexion réelle) | pendant le verrou concurrent : dispo OFF, compte désactivé, documents dévalidés, GPS périmé, GPS effacé, sorti du rayon, autre ville → Driver écarté, **candidat suivant** proposé ; sans autre candidat → null, rien écrit | PASS |
| Concurrence (connexion réelle) | même commande proposée par le concurrent → null, une seule proposition, aucun `last_assigned_at` écrit ; course capacité (concurrent ajoute la 5ᵉ) → jamais 6, repli sur le suivant ou null ; capacité libérée pendant le verrou → vue après verrou | PASS |
| Rollback (vraies erreurs MySQL, cf. §7) | trigger MySQL `SIGNAL 45000` sur la 2ᵉ écriture (`users`) → exception, commande déjà écrite **annulée**, `last_assigned_at` NULL, 1 seule tentative ; trigger `SIGNAL 40001 / 1213` une fois → transaction rejouée, succès (2 tentatives) ; trigger 1213 permanent → 3 tentatives puis exception, rien écrit ; **vrai deadlock** commande ↔ Driver avec une 2ᵉ connexion → proposition victime, rejouée, succès (2 tentatives, stable 3/3) | PASS |
| Garde-fous | transaction ouverte → `LogicException` ; rayon 0/négatif/NAN/INF → exception sans écriture ; commande non persistée → exception ; config invalide → exception, rien écrit | PASS |
| Effets | aucun `saveOrderHistory`/notification/OneSignal/dispatch/job/affectation de masse/`search_*` dans le service ; aucune ligne `order_histories`/`notifications`/`jobs` créée | PASS |
| Runtime | aucun appelant de `proposeAssignment`/`AutoAssignEngineV2` dans `app/`, `routes/`, `resources/` | PASS |

**Preuve que les tests ne sont pas vides (mutations temporaires, service restauré, SHA vérifié ; rejouées après mini-correction)** :
- M1 sans READ COMMITTED (REPEATABLE READ) → **6/5** : 2 tests capacité échouent.
- M2 sans `lockForUpdate` sur la commande → seconde proposition créée : test même commande échoue.
- M3 sans transaction → demi-proposition (commande écrite, Driver non) : test rollback échoue.

**Non-régression V2** : Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 310 tests, 675 assertions, 310 PASS** (après mini-correction). `CHECKSUM TABLE` (`orders`, `users`, `app_settings`, `order_histories`, `notifications`, `jobs`, `payments`, `wallets`) et nombres de lignes identiques avant/après toutes les suites. SHA-1 `OrderTrait`, `OrderController`, `API/*`, `Models/*`, `routes/*`, migrations identiques ; `git diff HEAD -- app/Traits/OrderTrait.php` vide.

## 4. Fichiers

- Modifié : `app/Services/AutoAssignEngineV2.php`.
- Créé : `tests/Feature/AutoAssignV2ProposalTest.php`.
- Docs : `docs/VELOXI_CURRENT_REPORT.md` (cette section), `docs/CLAUDE_HANDOFF.md`.
- Aucune migration, route, contrôleur, Flutter, paiement, production.

## 5. Limites / points à valider

1. **Isolation READ COMMITTED** par transaction : conservée (voir §2). Compatibilité production **non validée** tant que le moteur/version de la base o2switch n'est pas vérifié ; index `orders.delivery_man_id` à réévaluer à ce moment-là.
2. **État proposable** = `create` + sans Driver + non supprimée. Mode enchère désactivé et hors scope (aucun filtre `bid_type`).
3. **Ancien `autoAssignOrder()`** ne verrouille rien : une course entre V2 et l'ancien moteur n'est pas protégée (sans objet tant que V2 n'est pas branché ; à traiter au remplacement).
4. Pas d'historique ni de notification : la future phase de branchement devra décider historique (`courier_assigned`) + push, et `assign_datetime`/`auto_assign` hérités (affichage admin/Flutter).
5. Coût : `eligibleCandidates()` est réexécuté après chaque verrou Driver (correct, plus coûteux) ; acceptable au lancement.
6. Les tests de rollback créent un trigger MySQL temporaire (`v2t_proposal_users_fail`) sur `users` en local, supprimé en `tearDown` (vérifié : 0 trigger après les suites).
7. Les tests 3H commitent des fixtures dans `veloxi_local_test` (nettoyées en `tearDown`) ; un processus tué en cours de test laisserait des lignes dans la ville `990101`.

## 6. Verdict

- Proposition atomique : **FAITE** (locale). Runtime caller : **NON**. Ancien `autoAssignOrder()` : **non modifié**.
- Production : **NON**. Flutter : **NON**. Paiement : **NON**.
- **PHASE 3H — HUMAN VALIDATED / FROZEN** (voir §8).

## 7. Mini-correction avant validation humaine (2026-10-01)

Statut au moment de la mini-correction : en attente de validation humaine (depuis : **HUMAN VALIDATED / FROZEN**, §8).

1. **Hook `afterProposalWritten()` supprimé** du code applicatif : il n'avait aucune utilité métier (appel unique, no-op, surchargé uniquement par 4 tests). Les tests de rollback/deadlock utilisent désormais de **vraies erreurs MySQL** levées pendant la transaction :
   - trigger temporaire `BEFORE UPDATE ON users` (filtré sur l'id du Driver de test) qui fait `SIGNAL` sur la 2ᵉ écriture : prouve qu'une erreur réelle annule la commande déjà écrite (aucune demi-proposition) et laisse `last_assigned_at` NULL ;
   - même trigger avec `SQLSTATE '40001' / MYSQL_ERRNO 1213` (une fois via variable de session non transactionnelle, ou en permanence) : prouve le rejeu complet et l'abandon après 3 tentatives (comptage des `SET TRANSACTION` dans le journal de requêtes) ;
   - vrai deadlock commande ↔ Driver provoqué par une seconde connexion MySQL (processus enfant ; lignes « lest » modifiées pour qu'InnoDB choisisse la proposition comme victime) : rejeu puis succès.
   Aucun mock ; la mutation M3 (transaction retirée) fait échouer le test de rollback.
2. **READ COMMITTED conservé**, confirmé par les tests de concurrence réels (M1 → 6/5 sans lui). Aucun index, aucune migration. Compatibilité production non validée (§2).
3. **Filtre `bid_type ≠ 1` retiré** : il avait été **ajouté par 3H** (dans `isProposable()`) sur l'hypothèse d'un mode enchère actif, avec 2 tests dédiés (retirés). Décision produit : le mode enchère est actuellement désactivé et hors scope du lancement Auto-Assign V2 ; toute réactivation future nécessitera une revue de compatibilité avec Auto-Assign V2. L'ancien système d'enchère n'est pas touché.
4. Tests : 3H **51/51** (214 assertions) ; V2 total **310/310**. Checksums DB identiques, 0 trigger résiduel, aucun appelant runtime, `OrderTrait::autoAssignOrder()` inchangé, aucune route/contrôleur/job/push/Flutter/production.

## 8. Clôture humaine (2026-10-01)

**PHASE 3H — HUMAN VALIDATED / FROZEN** (fonctionnellement / localement). Documentation uniquement : aucun code modifié lors de la clôture.

Décisions validées : proposition atomique dans une transaction ; commande verrouillée ; Driver verrouillé ; gates critiques revérifiés après verrou ; capacité recomptée dans la transaction ; `courier_assigned` compte immédiatement dans la capacité ; `assignment_proposed_at` et `last_assigned_at` écrits à la proposition (`last_assigned_at` = dernière opportunité de proposition reçue) ; READ COMMITTED conservé pour l'architecture locale actuelle ; rejeu des deadlocks tel qu'implémenté et testé ; aucun hook de test dans le code métier ; enchères désactivées et hors scope ; aucun runtime caller V2.

Résultats validés : Phase 3H **51/51 PASS** ; toutes suites V2 **310/310 PASS** ; concurrence testée avec vraie seconde connexion MySQL ; rollback réel testé ; deadlock réel testé.

**RÉSERVE PRODUCTION (ne bloque pas le freeze local ; BLOQUE tout branchement production tant qu'elle n'est pas levée)** — à confirmer avant tout branchement Auto-Assign V2 en production :
- moteur DB réel o2switch : MySQL ou MariaDB ;
- version exacte ;
- compatibilité du comportement transactionnel / verrouillage utilisé (`SELECT … FOR UPDATE`, détection de deadlock) ;
- isolation READ COMMITTED (`SET TRANSACTION ISOLATION LEVEL READ COMMITTED`) ;
- réévaluation éventuelle d'un index `orders.delivery_man_id`.

---

# AUTO-ASSIGN V2 — PHASE 3I — ACCEPTATION ATOMIQUE D'UNE PROPOSITION V2

Date : 2026-10-01. Statut : **PHASE 3I — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`, voir §7). Moteur toujours déconnecté (aucun appelant runtime). Aucune production. Phases 3G/3H (FROZEN) : règles inchangées.

## 1. Constat préalable

Acceptation actuelle (inchangée) : `POST order-update/{id}` → `OrderController::update` → `$order->fill($request->all())` : ni contrôle du Driver proposé, ni délai, ni verrou. `app_settings.assignment_response_timeout_seconds` (Phase 1, défaut 60) jamais lu jusqu'ici. 3I n'est **pas** branché sur `order-update`.

## 2. Implémentation

Fichiers applicatifs : `app/Services/AutoAssignEngineV2.php` (modifié), `app/Services/AutoAssignV2AcceptanceResult.php` (nouveau).

`acceptProposal(Order $order, User $driver): AutoAssignV2AcceptanceResult`
- Commande / Driver non persistés → `InvalidArgumentException`. Timeout lu **en premier** (`assignmentResponseTimeoutSeconds()`, entier ≥ 1, validation stricte, aucun repli) → `AutoAssignV2ConfigurationException` sinon.
- Transaction possédée (READ COMMITTED, refus si transaction ouverte, rejeu deadlock — **même helper que 3H**) :
  1. commande rechargée + `lockForUpdate` (instance passée ni utilisée pour décider ni modifiée) ; absente / soft-deleted → `NotPending` ;
  2. `status = courier_assigned` et `delivery_man_id` non NULL, sinon `NotPending` ;
  3. `delivery_man_id` = Driver qui accepte, sinon `WrongDriver` (le Driver n'est jamais rechoisi) ;
  4. Driver rechargé : non supprimé, `user_type = delivery_man`, `status = 1`, sinon `DriverAccountInvalid` ;
  5. `assignment_proposed_at` présent et lisible, sinon `NotV2Proposal` (**aucun repli** sur `created_at`/`updated_at`, aucune conversion d'une proposition legacy) ;
  6. horloge lue **après** le verrou : expirée → `Expired` (aucune écriture, aucune libération) ;
  7. sinon `status = active`, `save()` → `Accepted`.
- **Non revérifié à l'acceptation** (règles de NOUVELLES propositions uniquement) : `is_available`, GPS/coordonnées, rayon, ville, proximité, fairness, capacité, vérifications email/OTP/documents. La capacité est déjà réservée par `courier_assigned` ; `courier_assigned → active` ne change pas la charge.
- **Inchangés** : `delivery_man_id`, `assignment_proposed_at` (trace de la proposition), `last_assigned_at`, `search_*`, colonnes héritées.
- Aucun historique, notification, push, job ; pas de libération/exclusion/retry en cas d'expiration.

`isProposalExpired(Order $order, CarbonInterface $now): bool` (public, réutilisable par le futur timeout ; logique unique `isExpiredAt()` partagée avec `acceptProposal()`) — règle figée (Option C, §6) sur l'instant **stocké** S : valide tant que `now <= S + timeout + 1 s`, expirée strictement après (comparaison Carbon exacte à la microseconde). Proposition sans `assignment_proposed_at` → `InvalidArgumentException`.

**Type de retour** : enum PHP adossé à une chaîne `AutoAssignV2AcceptanceResult` (`accepted`, `not_pending`, `not_v2_proposal`, `wrong_driver`, `driver_account_invalid`, `expired`) — distingue expiration, identité, état et compte pour les futures couches runtime ; PHP 8.1+ (prod PHP 8.2). Premier enum du projet. Seul `Accepted` écrit.

**Refactor sans changement de comportement** : la boucle de transaction de 3H (garde MySQL, garde transaction ouverte, `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, rejeu deadlock 3 tentatives) est extraite dans le helper privé `runOwnedTransaction()` partagé par `proposeAssignment()` et `acceptProposal()`. Messages d'erreur identiques ; suite 3H 51/51 relancée.

## 3. Tests — `tests/Feature/AutoAssignV2AcceptanceTest.php` (67 tests, 189 assertions, 67 PASS — après mini-correction §6)

Même dispositif que 3H : `.env.localtest`, garde `veloxi_local_test`, pas de `DatabaseTransactions`, fixtures commitées (ville `990201`) supprimées en `tearDown`, `app_settings` restauré. Horloge figée (microsecondes) pour les bornes ; horloge réelle + **processus PHP enfant avec sa propre connexion MySQL** pour la concurrence.

| Groupe | Cas | Résultat |
|---|---|---|
| Acceptation | Driver proposé dans les temps → `active` ; bout en bout `proposeAssignment()` → `acceptProposal()` ; instance appelante non modifiée | PASS |
| Identité / compte | mauvais Driver → `WrongDriver`, rien écrit ; compte inactif, devenu client/admin, soft-deleted → `DriverAccountInvalid` ; utilisateur non Driver non proposé → `WrongDriver` | PASS |
| État commande | 12 statuts ≠ `courier_assigned` → `NotPending` ; sans Driver ; commande soft-deleted ; legacy sans `assignment_proposed_at` (avec `created_at`/`updated_at` récents) → `NotV2Proposal`, jamais inventé ; identité vérifiée avant le contrôle legacy | PASS |
| Borne (sur S stocké, §6) | S + 0 / 59.999 / 60.000 / 60.001 / 60.999 / **61.000 s → acceptée** ; S + **61.000001** / 61.001 / 62 s / 1 h → `Expired` sans écriture ; timeout lu en base (60 → 120) ; helper `isProposalExpired()` aux mêmes bornes ; **garantie produit** : pour tout T ∈ [S, S + 0.999999 s], encore valide à T + 60 s ; helper refuse une proposition legacy | PASS |
| Config | NULL, 0, -1, '', 'abc', '2.5', true, colonne absente, ligne absente → exception ; 0 en base → exception, rien écrit | PASS |
| Non revérifié | après proposition : dispo OFF, GPS périmé, GPS perdu, éloigné, autre ville, documents dévalidés → **acceptée** ; Driver à 5/5 → acceptée, charge inchangée (5) ; au-delà (7) → acceptée | PASS |
| Écritures | seules `status` (+ `updated_at`) changent ; `delivery_man_id`, `assignment_proposed_at`, `search_*`, colonnes héritées inchangés ; ligne Driver identique (`last_assigned_at` compris) | PASS |
| Idempotence | 2ᵉ acceptation (instance périmée) → `NotPending`, rien écrit | PASS |
| Concurrence réelle | autre acceptation détient le verrou et active → `NotPending`, une seule transition ; autre Driver tente pendant ce temps → `NotPending`, commande jamais prise (et `WrongDriver` sans concurrence) ; proposition à S + 59-60 s bloquée 3 s par le verrou → `Expired` (délai évalué après verrou) ; détenteur du verrou sans changement → attente puis `Accepted` | PASS |
| Garde-fous / effets | transaction ouverte → `LogicException` ; commande ou Driver non persisté → exception ; valeurs d'enum distinctes ; aucune ligne `order_histories`/`notifications`/`jobs` ; aucun appelant runtime | PASS |

**Mutations (temporaires, service restauré, SHA vérifié)** : M1 sans `lockForUpdate` à l'acceptation → double transition non détectée par le code → test concurrence échoue ; M2 horloge lue avant le verrou → test « expiré après verrou » échoue ; M3 borne exclusive (`>=`) → cas de la borne exacte échoue. Après §6 : MA marge à 0 → 4 échecs (bornes + garantie) ; MB `>=` → cas S + 61.000 s échoue.

**Non-régression V2** : Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 377 tests, 864 assertions, 377 PASS** (après §6). `CHECKSUM TABLE` (`orders`, `users`, `app_settings`, `order_histories`, `notifications`, `jobs`, `payments`, `wallets`) et nombres de lignes identiques ; 0 trigger résiduel ; SHA-1 `OrderTrait`, `OrderController`, `API/*`, `Models/*`, `routes/*`, migrations identiques ; aucun appelant runtime.

## 4. Limites / points à valider

1. Précision : traitée par §6 (marge technique de 1 s, aucune migration).
2. Une proposition expirée reste `courier_assigned` (et occupe une place de capacité) jusqu'au futur timeout/libération : à implémenter avant tout branchement.
3. L'ancien `order-update` reste la seule voie d'acceptation runtime, non protégée.
4. Historique `active` / notifications de l'acceptation : à décider au branchement (l'ancien flux appelle `saveOrderHistory`).
5. Premier `enum` PHP du projet (`AutoAssignV2AcceptanceResult`).
6. Réserve DB production 3H toujours ouverte.

## 5. Verdict

- Acceptation atomique : **FAITE** (locale). Runtime caller : **NON**. Ancien `autoAssignOrder()` / `order-update` : **non modifiés**.
- Production : **NON**. Flutter : **NON**. Paiement : **NON**.
- **PHASE 3I — HUMAN VALIDATED / FROZEN** (§7).

## 6. Mini-correction précision temporelle — Option C (2026-10-01)

Statut au moment de la mini-correction : en attente de validation (depuis : **HUMAN VALIDATED / FROZEN**, §7). Décisions humaines validées : enum de retour ; aucune revérification email/OTP/documents/dispo/GPS/capacité à l'acceptation ; Option C.

Audit (read-only) : migration `dateTime('assignment_proposed_at')` (précision 0) ; MySQL 8.4.7 `datetime` DATETIME_PRECISION 0 ; cast `datetime`, pas de `$dateFormat`. La fraction de seconde est perdue **en PHP** lors de l'affectation Eloquent (`fromDateTime()` → `Y-m-d H:i:s`), avant l'envoi SQL. D'où : instant stocké S, instant réel T, `S <= T < S + 1 s`.

- **Timeout produit** : `assignment_response_timeout_seconds = 60` s (inchangé).
- **Stockage** : `DATETIME(0)` (inchangé, aucune migration).
- **Marge technique** : `AutoAssignEngineV2::PROPOSED_AT_STORAGE_MARGIN_SECONDS = 1` — compense la troncature DATETIME(0), ne fait **pas** partie du timeout produit.
- **Règle** (`isExpiredAt()`, unique, réutilisée par le futur timeout) : expirée seulement si `now > S + 60 s + 1 s` ; S + 61.000 s exactement → valide ; S + 61.001 s → expirée.
- **Garantie réelle** : le Driver dispose **toujours d'au moins 60 s** depuis l'instant réel T ; fenêtre réelle ≈ 60 s à < 61 s (pire cas T = S + 0.999999 s → expire à T + 60.000002 s).
- Fichiers : `app/Services/AutoAssignEngineV2.php` (constante + `isExpiredAt()` + docblock), `tests/Feature/AutoAssignV2AcceptanceTest.php` (bornes, helper, garantie, test concurrence ajusté à S + 59 s). 3H, 3G, schéma, `last_assigned_at` non modifiés.

## 7. Clôture humaine (2026-10-01)

**PHASE 3I — HUMAN VALIDATED / FROZEN.** Documentation uniquement, aucun code modifié lors de la clôture. Décisions figées : acceptation atomique, commande verrouillée, seul le Driver proposé accepte, `courier_assigned → active`, proposition legacy sans `assignment_proposed_at` refusée ; timeout produit 60 s, `assignment_proposed_at` en DATETIME(0), marge technique 1 s (compense uniquement la troncature), fenêtre réelle garantie ≥ 60 s et < 61 s (S + 61.000 valide, S + 61.001 expirée) ; disponibilité, GPS, capacité, email/OTP/documents non revérifiés ; compte/rôle Driver contrôlés ; enum interne conservé ; concurrence réelle testée. Résultats au freeze : 3I **67/67**, V2 **377/377**. Aucune migration, aucun runtime, aucune production. Réserve DB production 3H toujours applicable.

---

# AUTO-ASSIGN V2 — AUDIT READ-ONLY : REFUS / TIMEOUT / LIBÉRATION / EXCLUSION (après 3I)

Date : 2026-10-01. **READ-ONLY** : aucun code, test, migration, route, job, Flutter ni production modifié.

## 1. Champs `orders` (schéma local `veloxi_local_test`)

| Champ | Existe | Type / null / défaut | Écrit par | Utile refus/timeout |
|---|---|---|---|---|
| `delivery_man_id` | OUI | bigint unsigned NULL | legacy + V2 (3H) | OUI (libérer = NULL) |
| `status` | OUI | varchar(255) NULL | legacy + V2 (3H/3I) | OUI |
| `assignment_proposed_at` | OUI | datetime(0) NULL | V2 (3H) | OUI (expiration 3I) |
| `search_started_at` | OUI | datetime NULL | personne | clé possible d'une « recherche » (jamais écrit aujourd'hui) |
| `search_radius_current` | OUI | double NULL | personne | non (rayon progressif) |
| `search_retry_count` | OUI | int unsigned NOT NULL 0 | personne | non |
| `search_status` | OUI | varchar(32) NULL | personne | possible plus tard (état recherche) |
| `search_radius_km` | **NON** | — | — | — |
| `next_search_at` | **NON** | — | — | — |
| `cancelled_delivery_man_ids` | OUI | text NULL (JSON) | legacy | **NON fiable** (§2) |
| `nearby_driver_ids` / `accept_delivery_man_ids` / `reject_delivery_man_ids` | OUI | text NULL | enchères (désactivées) | NON (hors scope ; `reject_*` : 0 ligne) |
| `auto_assign`, `assign_datetime` | OUI | tinyint / datetime | legacy | NON |

## 2. Ancien mécanisme d'exclusion `cancelled_delivery_man_ids`

- Stockage : `orders.cancelled_delivery_man_ids` TEXT, JSON via mutator (`json_encode`) / accessor (`json_decode`, `[]` si NULL) ; dans `$fillable` ; exposé tel quel par `OrderResource`/`OrderDetailResource`.
- Écrit par : `OrderTrait::autoAssignOrder()` (L60, L79) avec `data_get($request_data, ...)` → **valeur fournie par le client** (Flutter : ✕ envoie la liste lue + son id), **écrasée** à chaque appel ; aussi via `order-update` (`fill($request->all())`).
- Lu par : `autoAssignOrder()` / `nearByDeliveryman()` via `request('cancelled_delivery_man_ids')` (requête HTTP, pas la base).
- Sert au refus legacy (✕) : OUI ; au timeout : NON (aucun timeout legacy).
- Données locales : `[]` ×55, NULL ×23, `[9]` ×14, **`[9,9]` ×1** (doublon).
- Verdict : **non fiable** pour V2 (client-autoritaire, écrasable, sans dédoublonnage, sans raison ni horodatage, modifiable par `order-update`). Décision 3G conservée : V2 ne le lit pas.

## 3. Refus (comportement minimal souhaitable)

Une seule transaction (pattern 3H/3I) : verrou commande → `courier_assigned` + `delivery_man_id` = Driver qui refuse + `assignment_proposed_at` présent (V2) → enregistrer l'exclusion (Driver, raison `refused`) → `delivery_man_id = NULL`, `status = 'create'`, `assignment_proposed_at = NULL` (la proposition n'existe plus ; trace conservée dans l'exclusion) → commit. Pas de nouvelle proposition dans la même opération (continuation = phase retry).

**Statut après libération : `create`** (sans nouveau statut) : c'est l'état écrit par l'ancien moteur quand aucun Driver n'est trouvé (`autoAssignOrder()` L77-82) et l'unique état proposable de 3H (`PROPOSABLE_ORDER_STATUS`).

## 4. Timeout

Même transaction et même libération, avec : réutilisation de `isProposalExpired()` (3I, horloge après verrou, marge DATETIME(0)) — libération **uniquement** si expirée ; raison `expired` ; pas de contrôle d'identité (aucun Driver n'agit). Si acceptée entre-temps → `active` → rien à faire.
Identique refus/timeout : verrou, contrôle `courier_assigned` + V2, exclusion, libération, idempotence. Différent : refus = identité du Driver requise (et refus possible même après expiration ? → décision) ; timeout = expiration requise, pas d'identité. → **Un helper atomique privé commun « release proposal »** (raison en paramètre) est pertinent.

## 5. Persistance des exclusions

| | A — JSON sur `orders` | B — table dédiée | C — mécanisme existant |
|---|---|---|---|
| Gain | 1 colonne, lecture directe, format = tableau attendu par 3G | append-only, unicité SQL, raison + horodatages, requêtable | aucune migration |
| Limite | pas d'unicité SQL, pas de raison/horodatage, lecture-modification-écriture | 1 table + 1 requête | non fiable (§2), client-autoritaire, exposé et écrasé par `order-update` |
| Migration | OUI | OUI | NON |
| Concurrence | sûre seulement sous verrou commande (toutes les opérations V2 verrouillent la commande) | INSERT + clé unique, sûre même hors verrou | NON sûre |
| Reset nouvelle recherche | écrire `[]` | filtrer par clé de recherche ou supprimer | — |
| Traçabilité | faible | forte (refus vs expiration, quand, quelle proposition) | nulle |
| Complexité | faible | moyenne | — |
| Compatible 3G | OUI (tableau) | OUI (`pluck('delivery_man_id')`) | refusé par décision 3G |

**Recommandation : B — table dédiée** (ex. `auto_assign_v2_exclusions` : `order_id`, `delivery_man_id`, `reason` refused|expired, `assignment_proposed_at`, `created_at`, clé unique sur la portée retenue §6). Raisons : unicité garantie par la base, distinction refus/expiration utile au support et au futur réglage produit, aucune donnée sur la ligne `orders` déjà exposée aux API legacy (`$fillable`/Resources).

## 6. Durée de l'exclusion

Défaut produit envisagé : exclusion valable pour **cette recherche V2** de la commande (rayon qui augmente, retries, autres refus, plusieurs minutes). Les données actuelles **ne permettent pas** de distinguer deux recherches : `search_started_at` existe mais n'est jamais écrit, et le « Continuer la recherche » client après 5 min n'est pas défini (même recherche ou nouvelle ?). **Décision humaine nécessaire** :
- (i) portée = toute la vie de la commande (le plus simple, clé unique `order_id + delivery_man_id`, aucune dépendance à `search_started_at`) ;
- (ii) portée = une recherche, identifiée par `search_started_at` (impose d'écrire `search_started_at` avant/avec la première proposition ; clé unique incluant cette valeur, NOT NULL).

## 7. Refus ≠ indisponibilité

Confirmé architecturalement : la libération ne touche que la commande + l'exclusion. Elle ne doit pas modifier `is_available`, GPS, `last_assigned_at` (déjà écrit à la proposition 3H), ni les autres commandes : l'exclusion porte sur la paire (commande, Driver), donc #151 reste proposable à A.

## 8. Capacité après libération

`activeOrderCount()` compte `delivery_man_id = A` ET `status ∈ CAPACITY_STATUSES`. Après libération (`delivery_man_id = NULL`, `status = create`) la commande ne compte plus pour A (les deux conditions tombent) ; elle redevient proposable par 3H.

## 9. Courses critiques à tester (phase suivante)

Acceptation vs refus ; acceptation vs timeout ; refus vs timeout ; double refus ; double timeout ; retry démarrant pendant la libération ; autre Driver proposé avant commit ; exclusion écrite sans libération / libération sans exclusion (→ **exclusion + libération dans UNE transaction**, sous verrou commande).

⚠️ **Course identifiée avec 3H (FROZEN)** : `proposeAssignment()` reçoit ses exclusions en paramètre, lues par l'appelant **avant** le verrou de la commande. Un retry qui lit les exclusions juste avant qu'un refus ne commite pourrait reproposer la commande au Driver qui vient de refuser. Correction propre : relire les exclusions persistées **après** le verrou de la commande, dans la transaction de proposition → nécessite une **réouverture ciblée de 3H** (fusion des exclusions persistées dans `proposeInTransaction`) ou une règle d'appel équivalente. Décision humaine nécessaire (au plus tard avant la phase retry).

## 10. Risque préexistant

`order:autocancel` (toutes les 5 min, sans verrou) passe en `cancelled` les commandes `create` dont `pickup_point.end_time` < maintenant + 30 min. Une commande libérée en `create` y est exposée comme aujourd'hui ; et cette commande ne verrouille pas la ligne (course possible avec une proposition V2). À traiter au branchement.

## 11. Phase proposée

**Phase 3J — Libération atomique d'une proposition (refus + expiration) avec exclusion persistante** (moteur seul, local) : nouvelle table d'exclusions (migration locale), helper privé commun de libération, `refuseProposal(Order, User)` et `expireProposal(Order)` (enum de résultat), lecture `excludedDriverIds(Order)` utilisable par 3G. Le timeout n'est pas séparé : même helper, mêmes courses à tester (acceptation vs refus vs expiration). Pas de nouvelle proposition automatique, pas de scheduler. Migration : OUI (locale). Queue : NON. Push : NON. Flutter : NON. Production : NON.

---

# AUTO-ASSIGN V2 — PHASE 3J — EXCLUSION PERSISTANTE + LIBÉRATION ATOMIQUE (REFUS / EXPIRATION)

Date : 2026-10-01. Statut : **PHASE 3J — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`, §9). Aucun appelant runtime. Aucune production. 3G/3H/3I (FROZEN) : règles inchangées, 3H non modifié.

## 1. Décisions produit (figées pour 3J)

- **Une commande = une recherche Auto-Assign continue** (pas de `search_id` ni de cycles).
- **Exclusion = toute la vie de la commande** : un Driver refused/expired ne reçoit plus cette commande (rayon qui augmente, retries, minutes qui passent), mais reste proposable pour les autres commandes.
- **« Continuer » ne réinitialise pas les exclusions.**
- **Message client « Aucun livreur pour le moment. Continuer ? » prévu à 15 minutes** (remplace 5 min). Non implémenté (ni timer, ni écran, ni Flutter).
- **Refus après expiration** (évalué sous verrou) → raison `expired`.
- `orders.cancelled_delivery_man_ids` reste legacy, jamais source V2, non modifié.

## 2. Réglage durée de recherche — état exact (NON modifié)

Le réglage s'appelle `app_settings.max_initial_search_duration_minutes` (pas `search_duration_minutes`) : `unsignedInteger(...)->default(5)` dans la migration Phase 1 `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table` (exécutée en local, batch 3 ; **non déployée en production**). Local : colonne DEFAULT 5, ligne `app_settings` = **5**. Aucun code ne le lit encore. Passer à 15 exigerait soit de modifier une migration déjà exécutée (dérive fichier/schéma local, et la ligne resterait à 5), soit une nouvelle migration de schéma + données → **non improvisé**, laissé à décision (options : modifier le défaut de la migration Phase 1 non déployée + mise à jour locale manuelle, ou migration dédiée `default(15)` + mise à jour de la ligne si elle vaut 5). La règle produit documentée est **15 minutes**.

## 3. Persistance — table `order_driver_exclusions` (migration locale)

`database/migrations/2026_10_01_120000_create_order_driver_exclusions_table.php` (exécutée en local seulement, `--path`, batch 4 ; la migration sans rapport `contact_name` reste en attente) :
`id`, `order_id` (FK `orders` ON DELETE CASCADE), `delivery_man_id` (FK `users` ON DELETE CASCADE, indexé), `reason` ENUM(`refused`, `expired`) NOT NULL, `assignment_proposed_at` DATETIME NOT NULL (trace de la proposition), `created_at`/`updated_at`. **UNIQUE(`order_id`, `delivery_man_id`)** ; pas de `search_id`/`search_started_at`. Nom aligné sur les tables du projet (`order_histories`, `order_bids`…). Tables existantes inchangées (checksums identiques après migration).

## 4. Moteur — `app/Services/AutoAssignEngineV2.php` + `app/Services/AutoAssignV2ReleaseResult.php` (enum)

- `refuseProposal(Order, User): AutoAssignV2ReleaseResult` et `expireProposal(Order): AutoAssignV2ReleaseResult`, transaction possédée (`runOwnedTransaction()` : READ COMMITTED, rejeu deadlock), corps commun privé `releaseInTransaction()` :
  1. commande rechargée + `lockForUpdate` ; absente/soft-deleted, ≠ `courier_assigned` ou sans Driver → `NotPending` ;
  2. refus : Driver ≠ `delivery_man_id` → `WrongDriver` (compte du Driver non revérifié : un refus libère, il ne prend rien) ;
  3. `assignment_proposed_at` absent → `NotV2Proposal` (legacy jamais traité) ;
  4. expiration évaluée **après verrou** avec la règle 3I (`isExpiredAt()`, timeout produit + marge DATETIME(0) 1 s, aucune autre logique temporelle) ; timeout non expiré → `NotExpired`, rien écrit ;
  5. **même transaction** : INSERT exclusion (raison `refused` si non expirée, sinon `expired` ; `assignment_proposed_at` d'origine) **puis** libération `status = 'create'`, `delivery_man_id = NULL`, `assignment_proposed_at = NULL` ;
  6. résultat `ReleasedRefused` / `ReleasedExpired`.
- Unicité : protégée par la contrainte UNIQUE ; les libérations d'une même commande sont sérialisées par le verrou ; si la paire existe déjà (scénario de reproposition périmée, cf. §6), l'erreur 1062 est absorbée, la **première raison est conservée** et la commande est quand même libérée.
- Jamais modifiés : `is_available`, GPS, `last_assigned_at`, autres commandes, `cancelled_delivery_man_ids`, `search_*`. Aucun historique, notification, push, job, nouvelle proposition.
- `excludedDriverIds(Order): int[]` — lecture seule (1 SELECT) de la table V2, triée, au format attendu par 3G/3H (`$excludedDriverIds`). **Non branchée dans 3H.**
- Capacité : après libération, la commande n'est plus comptée pour l'ancien Driver (`delivery_man_id` NULL et `create` hors `CAPACITY_STATUSES`).

## 5. Tests — `tests/Feature/AutoAssignV2ReleaseTest.php` (49 tests, 259 assertions, 49 PASS)

Même dispositif que 3H/3I (`.env.localtest`, garde `veloxi_local_test`, fixtures commitées ville `990301`, nettoyage en `tearDown` avec cascade des exclusions, triggers de test supprimés). **Concurrence moteur réel contre moteur réel** : un processus PHP enfant démarre l'application et exécute la vraie opération (`refuseProposal` / `acceptProposal` / `expireProposal`) ; un trigger temporaire `SLEEP(1.5)` sur l'UPDATE de la commande lui fait garder le verrou ; le parent exécute la vraie opération concurrente et doit attendre (> 0,5 s vérifié).

| Groupe | Cas | Résultat |
|---|---|---|
| Refus valide | exclusion `refused` + libération (`create`, Driver NULL, `assignment_proposed_at` NULL) ; trace de la proposition conservée ; ligne Driver identique (`is_available`, GPS, `last_assigned_at`) ; `cancelled_delivery_man_ids` intact ; seules les colonnes attendues changent ; instance appelante non modifiée | PASS |
| Refus rejeté | mauvais Driver ; 12 statuts ≠ `courier_assigned` (refus et timeout) ; sans Driver ; soft-deleted ; legacy sans `assignment_proposed_at` → rien écrit | PASS |
| Raison sous verrou | refus à S + 10 / 60.000 / **61.000 s → `refused`** ; S + **61.001 s** / 5 min → `expired` | PASS |
| Timeout | S + 10 / **61.000 s → `NotExpired`, rien écrit** ; S + **61.001 s** / 5 min → `expired` + libération ; timeout lu en base (120 → non expiré, 60 → expiré) | PASS |
| Capacité / portée | 5/5 → 4/5 après refus, Driver de nouveau éligible ; exclusion limitée à la commande (#150 → B, #151 → A) ; exclusions cumulées sur toute la vie de la commande (A puis B exclus → plus personne) | PASS |
| Unicité / idempotence | doublon de paire refusé par la base (1062) ; raison hors ENUM refusée ; double refus / double timeout / timeout après refus → `NotPending`, une seule ligne ; paire existante → première raison conservée, commande libérée | PASS |
| Rollback réel | trigger `SIGNAL` sur l'UPDATE de la commande (après l'INSERT de l'exclusion) → **aucune exclusion ne survit** (cas interdit A) ; trigger `SIGNAL` sur l'INSERT de l'exclusion → **commande non libérée** (cas interdit B) | PASS |
| Concurrence réelle (moteur vs moteur) | refus gagne → acceptation `NotPending` ; acceptation gagne → refus `NotPending`, **aucune exclusion** ; acceptation gagne → timeout sans effet ; timeout gagne → acceptation impossible ; timeout gagne sur refus tardif ; refus tardif gagne sur timeout → raison `expired` ; double refus et double timeout concurrents → une seule exclusion | PASS |
| Lecture exclusions | `excludedDriverIds()` lit uniquement la table V2 (ignore `cancelled_delivery_man_ids`), triée, 1 SELECT | PASS |
| Garde-fous / effets | transaction ouverte → `LogicException` ; commande/Driver non persistés → exception ; config timeout invalide → exception, rien écrit ; aucune ligne `order_histories`/`notifications`/`jobs` ; aucun appelant runtime | PASS |

**Mutations (service restauré, SHA vérifié)** : sans transaction → test rollback échoue ; sans verrou à la libération → 2 tests concurrence échouent ; raison toujours `refused` → 4 tests échouent.

**Non-régression V2** : Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 426 tests, 1123 assertions, 426 PASS.** Checksums (`orders`, `users`, `app_settings`, `order_histories`, `notifications`, `jobs`, `payments`, `wallets`) et nombres de lignes identiques ; 0 trigger et 0 exclusion résiduels ; SHA-1 `OrderTrait`, `OrderController`, `API/*`, `Models/*`, `routes/*` identiques.

## 6. ⚠️ BLOCKER avant tout retry / runtime

**« Avant le retry runtime, la proposition V2 devra relire la source autoritaire d'exclusions après verrouillage de la commande. »** `proposeAssignment()` (3H, FROZEN, non modifié) reçoit `$excludedDriverIds` lu par l'appelant avant le verrou : une liste périmée pourrait reproposer la commande à un Driver qui vient d'être exclu. 3J fournit la source fiable (`order_driver_exclusions` + `excludedDriverIds()`), mais la relecture après verrou dans la transaction de proposition reste à faire (réouverture ciblée de 3H à décider). Effet d'une reproposition périmée aujourd'hui (local) : la libération suivante conserve la première exclusion (aucun doublon).

## 7. Limites

- `order:autocancel` (préexistant, sans verrou) peut annuler une commande libérée en `create` proche de la fin du créneau pickup.
- Rien ne déclenche encore `expireProposal()` (pas de scheduler/queue) : une proposition expirée reste `courier_assigned` tant qu'aucun appel n'a lieu.
- Réserve DB production 3H applicable (la nouvelle table et ses FK seront à vérifier sur le moteur réel).

## 8. Verdict

- Exclusion persistante + libération atomique : **FAITES** (local). Runtime caller : **NON**. Production : **NON**. Flutter : **NON**. Paiement : **NON**.
- **PHASE 3J — HUMAN VALIDATED / FROZEN** (§9).

## 9. Clôture humaine (2026-10-01)

**PHASE 3J — HUMAN VALIDATED / FROZEN.** Documentation uniquement. Figé : table `order_driver_exclusions` (UNIQUE(`order_id`, `delivery_man_id`), raison `refused`/`expired`) ; refus et expiration atomiques, exclusion + libération dans une même transaction ; libération = `create` + `delivery_man_id` NULL + `assignment_proposed_at` NULL ; `last_assigned_at` et `is_available` inchangés ; capacité libérée ; `cancelled_delivery_man_ids` jamais utilisé par V2 ; exclusion valable toute la vie de la commande, « Continuer » ne réinitialise pas ; concurrence réelle et rollback réel testés. Résultats au freeze : 3J **49/49**, V2 **426/426**. Aucun runtime, aucune production.

---

# AUTO-ASSIGN V2 — DURÉE DE RECHERCHE 15 MIN + MINI-CORRECTION POST-3J — EXCLUSIONS AUTORITAIRES

Date : 2026-10-01. Statut : **MINI-CORRECTION POST-3J — EXCLUSIONS AUTORITAIRES — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`, §5). 3J reste **HUMAN VALIDATED / FROZEN**. 3H : seule la lecture des exclusions est corrigée, sa logique métier n'est pas redessinée. Aucun retry, aucun runtime, aucune production.

## 1. Durée de recherche : 15 minutes (configuration seulement)

- Décision produit : « Aucun livreur pour le moment. Continuer ? » après **15 minutes** (remplace 5). Non implémenté (pas de compteur, popup, « Continuer », arrêt, reprise, retry, rayon progressif).
- Préalable vérifié : la migration Phase 1 `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table` **n'est pas déployée en production** (Phase 2 HUMAN VALIDATION : « Autres migrations Phase 1 (`orders`, `app_settings`) NON déployées » ; rappels Phases 3/3B ; runbook 3E sans `migrate` ; aucune mention dans les docs Flutter).
- Modifié : migration source `max_initial_search_duration_minutes` `->default(5)` → **`->default(15)`** (aucune nouvelle migration 5→15).
- Alignement local contrôlé (`veloxi_local_test`, la migration étant déjà exécutée) : `ALTER TABLE app_settings ALTER COLUMN max_initial_search_duration_minutes SET DEFAULT 15` + `UPDATE app_settings SET max_initial_search_duration_minutes = 15 WHERE max_initial_search_duration_minutes = 5` (1 ligne). Diff complet de la ligne `app_settings` avant/après : seul ce champ change (5 → 15).
- Vérifié : migration source = 15 ; DEFAULT colonne locale = 15 ; valeur locale = 15. Autres réglages V2 inchangés (`max_active_orders` 5, `gps_max_age_minutes` 5, rayons 2/1/7, retry 30 s, timeout 60 s, tolérance 500 m).

## 2. Mini-correction 3H — exclusions autoritaires

**Problème** : `proposeAssignment()` recevait `$excludedDriverIds` lu par l'appelant avant le verrou ; un futur retry avec une liste périmée pouvait reproposer #150 au Driver qui venait de la refuser (3J committé entre-temps).

**Correction** (`app/Services/AutoAssignEngineV2.php`, `proposeInTransaction()`, 1 instruction + commentaires) : juste après le verrou de la commande et le contrôle « proposable », les exclusions sont relues depuis `order_driver_exclusions` (`excludedDriverIds()`), dans la transaction READ COMMITTED :

`effective_exclusions = normalize(DB exclusions ∪ exclusions de l'appelant)`

- La DB est la source autoritaire ; la liste de l'appelant **ne peut qu'ajouter**, jamais retirer une exclusion DB ; IDs normalisés/dédoublonnés (règle 3G existante).
- La liste effective sert à la sélection 3G et à la revalidation après verrou du Driver (même variable) ; boucle « candidat suivant » inchangée.
- Inchangés : sélection 3G, disponibilité, GPS, capacité, min-load, proximité, fairness, tolérance, `last_assigned_at`, `assignment_proposed_at`, READ COMMITTED, ordre des verrous (commande → Driver), 3I, 3J. `cancelled_delivery_man_ids` toujours ignoré.
- Pas de retry : un refus ne déclenche aucune nouvelle proposition ; la garantie s'applique quand un futur orchestrateur appellera `proposeAssignment()`.
- Le BLOCKER 3J §6 (« la proposition V2 devra relire la source autoritaire d'exclusions après verrouillage ») est **traité** par cette correction (sous réserve de validation humaine).

## 3. Tests — `tests/Feature/AutoAssignV2AuthoritativeExclusionsTest.php` (11 tests, 33 assertions, 11 PASS)

| Cas | Résultat |
|---|---|
| Exclusion DB respectée avec liste appelant `[]` | PASS |
| DB {A} ∪ appelant {B} → A et B exclus | PASS |
| Doublons `[A, A, "A"]` normalisés | PASS |
| La liste appelant ne retire jamais une exclusion DB (`[]`, inconnu, invalide, négatif) | PASS |
| Plusieurs Drivers exclus | PASS |
| Exclusion d'une autre commande sans effet sur #150 | PASS |
| Driver exclu de #150 reste proposable pour #151 (`is_available` inchangé) | PASS |
| `cancelled_delivery_man_ids` ni source d'exclusion ni d'annulation, non modifié | PASS |
| Sélection inchangée sans exclusion (charge, d0 + 500 m, fairness) | PASS |
| Capacité toujours appliquée avec exclusions | PASS |
| **Course réelle** : processus enfant = vrai `refuseProposal()` (verrou tenu par trigger `SLEEP`) ; parent = vrai `proposeAssignment(#150, [])` avec liste périmée ; le commit du refus a lieu **après** le début de l'appel parent (horodatage vérifié) → **A jamais reproposé**, B proposé, exclusions = [A] | PASS (stable 3/3) |

**Mutations (service restauré, SHA vérifié)** : M1 relecture DB supprimée → A reproposé, test échoue ; M2 relecture DB déplacée **avant** le verrou (dans `proposeAssignment()`) → A reproposé, test échoue.
Note : une première version du test lisait `stderr` de façon bloquante dans un message d'assertion (évaluation immédiate) : le parent ne démarrait qu'après le commit de l'enfant et la course n'avait pas lieu (M2 passait). Corrigé (lecture différée + preuve de chevauchement par horodatage) ; les suites 3H/3I/3J utilisent déjà la forme différée.

**Non-régression V2** : Release 49/49, Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 437 tests, 1156 assertions, 437 PASS.** Checksums (dont `order_driver_exclusions`) et nombres de lignes identiques ; 0 trigger résiduel ; SHA-1 `OrderTrait`, `OrderController`, `API/*`, `Models/*`, `routes/*` identiques ; aucun appelant runtime.

## 4. Fichiers

- `database/migrations/2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php` (défaut 5 → 15)
- `app/Services/AutoAssignEngineV2.php` (relecture autoritaire + docblocks)
- `tests/Feature/AutoAssignV2AuthoritativeExclusionsTest.php` (créé)
- DB locale : `app_settings.max_initial_search_duration_minutes` 5 → 15 (DEFAULT + valeur)

## 5. Clôture humaine (2026-10-01)

**MINI-CORRECTION POST-3J — EXCLUSIONS AUTORITAIRES — HUMAN VALIDATED / FROZEN.** Documentation uniquement. Figé : source autoritaire V2 = `order_driver_exclusions`, relue après verrouillage de la commande dans la transaction de proposition ; exclusions effectives = DB ∪ exclusions explicites de l'appelant (l'appelant peut ajouter, jamais retirer) ; `cancelled_delivery_man_ids` ignoré ; vraie course concurrente testée (une ancienne liste vide ne permet pas de reproposer un Driver exclu) ; mutation sans relecture après verrou → échec. Résultats : **11/11** tests ciblés, **437/437** V2. Aucun retry, runtime ni production. Durée de recherche `max_initial_search_duration_minutes` = 15 (source + local).

---

# AUTO-ASSIGN V2 — AUDIT READ-ONLY : MACHINE TEMPORELLE DE RECHERCHE / ORCHESTRATEUR (avant code)

Date : 2026-10-01. **READ-ONLY** : aucun code, test, migration, configuration, job, queue ni production modifié.

## 1. Champs `orders` liés à la recherche

| Champ | Migration (Phase 1) | DB locale | Cast Laravel | `$fillable` / `$hidden` | Écrit par | Lu par |
|---|---|---|---|---|---|---|
| `search_started_at` | `dateTime()->nullable()` | `datetime` (précision 0) NULL, défaut NULL | `datetime` | non fillable / hidden | personne | personne |
| `search_radius_current` | `double()->nullable()` | `double` NULL | `double` | non fillable / hidden | personne | personne |
| `search_retry_count` | `unsignedInteger()->default(0)` | `int unsigned` NOT NULL, défaut 0 | `integer` | non fillable / hidden | personne | personne |
| `search_status` | `string(32)->nullable()` | `varchar(32)` NULL | aucun | non fillable / hidden | personne | personne |
| `search_radius_km` | — | **n'existe pas** | — | — | — | — |
| `next_search_at` | — | **n'existe pas** | — | — | — | — |
| `assignment_proposed_at` | `dateTime()->nullable()` | `datetime(0)` | `datetime` | hidden | 3H (écrit), 3J (remet NULL) | 3I, 3J |

Valeurs prévues en Phase 1 pour `search_status` (jamais utilisées) : `searching` / `proposed` / `found` / `exhausted` / `cancelled_by_client`.

## 2. Configuration V2 réelle (`app_settings`, local)

`initial_search_radius_km` = **2** ; `search_radius_step_km` = **1** ; `max_search_radius_km` = **7** ; `auto_assign_retry_interval_seconds` = **30** (le nom n'est pas `search_retry_interval_seconds`) ; `max_initial_search_duration_minutes` = **15** ; `assignment_response_timeout_seconds` = 60. Conforme aux décisions produit (2 / +1 / 7 / 30 s / 15 min). Aucun code ne lit encore les rayons, l'intervalle ni la durée.

## 3. Machine temporelle recommandée (déterministe)

Avec T0 = `search_started_at`, `elapsed = now − T0`, `slot = floor(elapsed / 30 s)` :

**rayon(now) = min(7, 2 + 1 × slot)** → T0 : 2 km ; T+30 : 3 ; T+60 : 4 ; T+90 : 5 ; T+120 : 6 ; T+150 : 7 ; ensuite 7 km, tentative toutes les 30 s. C'est la lecture cohérente des décisions produit et de la configuration (le rayon atteint 7 km à T+150 s).

## 4. Worker en retard (ex. tentative due à 14:00:30, worker à 14:01:12)

- A (une étape par passage, 2 → 3) : le rayon dépend du nombre de passages du worker ; un worker lent ou un cron irrégulier ralentit l'élargissement. Non déterministe.
- B (rattrapage par étapes) : correct mais compliqué et redondant avec C.
- **C (recommandé) : rayon calculé directement depuis `now − search_started_at`** → à 14:01:12 (T+72 s) : 4 km. Le résultat ne dépend que du temps écoulé, quel que soit le nombre ou le retard des passages. `search_radius_current` devient une simple trace (« dernier rayon tenté »), jamais la source de vérité.
- `search_started_at` étant en DATETIME(0) (troncature ≤ 1 s, comme 3I), un palier peut arriver jusqu'à 1 s plus tôt : sans impact produit (à documenter, pas à compenser).

## 5. Début de la recherche

- A (création de la commande) : faux. Les commandes passent par `draft`/`pending` avant paiement ; la recherche n'a de sens que pour une commande prête à être assignée.
- **B (recommandé) : au premier appel de l'orchestrateur sur une commande en `create` sans Driver et sans `search_started_at`.** Initialisation idempotente sous verrou de la commande : `search_started_at = now`, `search_status = searching`, `search_retry_count = 0`. Au branchement runtime, ce premier appel aura lieu exactement là où l'ancien moteur est appelé aujourd'hui (`order-save` en statut `create`, `payment-save` / callback après paiement).
- C (premier succès 3H) : faux. La recherche existe avant qu'un Driver soit trouvé.

## 6. Proposition en attente (`courier_assigned`)

**Aucun retry pendant `courier_assigned`** : une seule proposition à la fois (3H refuse déjà une commande non `create`, sous verrou). Pendant ce temps, l'orchestrateur ne propose rien ; il vérifie seulement si la proposition est expirée (règle 3I) et, si oui, appelle `expireProposal()` (3J). Le rayon continue de « vieillir » (calcul C) : après un refus à T+95 s, la tentative suivante se fait à 5 km.
`next_search_at` n'est pas nécessaire : l'échéance se déduit de T0 et du slot (§8).

## 7. Après refus / expiration (3J remet `create`)

- **Immédiat (`now`)** : client plus rapide ; pas de spam (le Driver qui a refusé est exclu, chaque Driver ne reçoit cette commande qu'une fois) ; c'est un événement, pas un retry « à vide ».
- **+30 s** : plus lent pour le client (jusqu'à 30 s perdues par refus), sans bénéfice pour les Drivers, mais strictement aligné sur un rythme fixe.
- Recommandation technique : immédiat (la libération est traitée comme un événement). **Décision humaine nécessaire.**

## 8. Événements (Driver disponible, libération, capacité libérée)

Compatible avec C : un événement déclenche une tentative immédiate **au rayon du temps écoulé** (pas de reset), avec les exclusions autoritaires (relues après verrou par 3H) et seulement si la commande est `create` et en recherche. Pour savoir si une tentative périodique est due sans `next_search_at` : mémoriser le **dernier slot tenté** ; tentative périodique due si `slot courant > dernier slot tenté`. Un événement peut tenter à tout moment et marque le slot courant comme tenté. Le champ existant `search_retry_count` peut porter ce « dernier slot tenté » (changement de sens documenté, aucune migration) ; sinon, il faut un nouveau champ (`search_last_attempt_at` ou `next_search_at`, migration). **Décision technique à valider.**

## 9. Seuil 15 minutes (`search_started_at + 15 min`)

| | A — la recherche continue à 7 km pendant la question | B — pause à 15 min jusqu'à la réponse | C — continue, question informative, seul « Annuler » arrête |
|---|---|---|---|
| Gain | aucune perte de chance ; un Driver peut encore accepter | le client garde le contrôle ; pas d'envoi d'un Driver « non désiré » | simple ; aucune attente |
| Limite | un Driver peut être proposé ou accepter pendant que le client hésite ou veut annuler | temps perdu si le client ne répond pas ; nécessite un état de pause | proche de A ; le message n'a pas d'effet moteur |
| Double proposition | non (verrou + statut) | non | non |
| Expérience client | fluide mais question peu engageante | claire mais peut bloquer la commande | ambiguë (« Continuer ? » sans effet) |
| Complexité backend | faible (rien à arrêter) | moyenne (état pause, reprise, que faire d'une proposition en cours à 15:00) | faible |

**Décision humaine nécessaire.** À trancher aussi : si une proposition est en attente à 15:00 pile, la question attend-elle sa fin ? Et pendant une pause, `order:autocancel` (préexistant, statuts `create`) peut toujours annuler la commande.

## 10. « Continuer »

Même recherche : `search_started_at` n'est pas réinitialisé, les exclusions restent. En pause (option B), `search_status` (varchar libre, existant) peut représenter l'état (`awaiting_client`). Mais pour savoir quand reposer la question (à nouveau 15 min après « Continuer » ? jamais ?), il faudra un repère temporel (`search_continued_at` ou un compteur) : **À DÉTERMINER** selon la décision 9 ; aucun champ créé.

## 11. Prochaine phase proposée (sous réserve des décisions)

**Phase 3K — Orchestrateur de recherche : tick déterministe (moteur seul, sans queue)**. Une méthode moteur `searchTick(Order)` (et sa variante événement) qui :
- initialise la recherche (B, idempotent, sous verrou) ;
- si `courier_assigned` : attend, ou appelle `expireProposal()` si expiré ;
- si `create` et en recherche : calcule le rayon (C) et le slot, décide si une tentative est due (slot ou événement), appelle `proposeAssignment()` (3H, exclusions autoritaires), puis enregistre `search_radius_current` / dernier slot ;
- expose « seuil 15 min atteint » sans action client.

Point de conception à valider : `proposeAssignment()` possède sa transaction ; l'enregistrement de `search_*` se fera dans une transaction séparée et idempotente (aucun risque de double proposition, le verrou 3H fait foi). Si une atomicité stricte proposition + `search_*` est exigée, il faudra une réouverture ciblée de 3H.

- GAIN : la recherche V2 devient complète côté serveur (élargissement 2 → 7 km, retries, enchaînement après refus/expiration), testable en simulant l'horloge.
- LIMITE : rien ne l'appelle encore (pas de scheduler/queue/cron) ; pas de push ; pas d'écran client ; comportement à 15 min limité à la décision prise.
- CE QUE LE DRIVER VERRA : rien.
- PEUT-ELLE EMPÊCHER DE NOUVELLES COMMANDES ? NON : aucun appelant runtime, ancien moteur intact.
- MIGRATION : NON si `search_retry_count` porte le dernier slot tenté ; OUI si un champ dédié est préféré. QUEUE : NON. PUSH : NON. FLUTTER : NON. PRODUCTION : NON.

## 12. Décisions humaines nécessaires avant code

1. Après refus/expiration : tentative suivante immédiate ou à +30 s ?
2. Comportement à 15 min : A (continue), B (pause) ou C ; et cas d'une proposition en attente à 15:00.
3. Après « Continuer » : la question est-elle reposée, et quand ?
4. Mémoire du dernier slot tenté : réutiliser `search_retry_count` (sans migration) ou créer un champ dédié (migration) ?
5. Atomicité : accepter une transaction séparée pour `search_*` (recommandé), ou exiger une réouverture de 3H.

---

# AUTO-ASSIGN V2 — PHASE 3K — ORCHESTRATEUR DE RECHERCHE DÉTERMINISTE (LOCAL)

Date : 2026-10-01. Statut : **PHASE 3K — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Aucune queue, worker, cron, push, Flutter, route ni production. 3G/3H/3I/3J et la mini-correction : **comportement inchangé** (`AutoAssignEngineV2.php` identique, SHA `389c431b…`).

## 1. Règles produit appliquées

Une commande = une recherche continue. Démarrage au premier tick sur une commande `create` sans Driver (idempotent, sous verrou). Rayon 2 → 7 km (+1 km / 30 s) calculé depuis le temps. Une tentative maximum par créneau de 30 s. Retry immédiat après refus / expiration (événement). Événement « Driver disponible » = tentative immédiate. Proposition en attente : jamais de second Driver ; expirée → libération 3J. Pause à la fin de chaque fenêtre active de 15 min ; « Continuer » = même recherche (exclusions, `search_started_at`, rayon conservés) + nouvelle fenêtre complète de 15 min ; le temps passé en pause ne consomme pas la fenêtre. Proposition en attente au seuil : conservée ; refus/expiration après le seuil → pause, pas de nouveau Driver.

## 2. Modèle temporel retenu

| Besoin | Champ | Origine |
|---|---|---|
| A. début historique | `search_started_at` | existant (Phase 1), jamais réinitialisé |
| B. rayon | calculé : `min(max, initial + step × floor((now − search_started_at) / interval))` ; `search_radius_current` = trace du dernier rayon tenté | existant |
| C. dernier créneau tenté | **`search_last_attempt_at`** (nouveau) : instant de la dernière tentative, tous déclencheurs ; son créneau de 30 s compte comme tenté | nouveau |
| D. état | `search_status` = `searching` / `paused` (distinct de `orders.status`) | existant (valeurs Phase 1 jamais utilisées ; `paused` remplace `exhausted` prévu) |
| E. fenêtre active | **`search_window_started_at`** (nouveau) : début de la fenêtre de 15 min courante, remis à `now` par « Continuer » | nouveau |
| compteur | `search_retry_count` = nombre de tentatives (sens Phase 1 conservé, non détourné) | existant |

Migration locale `2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table.php` (2 colonnes `datetime NULL`, exécutée en local uniquement via `--path` ; données existantes de `orders` identiques). `Order` : casts `datetime` + `$hidden`, hors `$fillable` (aucun contrôle client).

Configuration autoritaire (aucune valeur codée en dur) : `initial_search_radius_km` 2, `search_radius_step_km` 1, `max_search_radius_km` 7, `auto_assign_retry_interval_seconds` 30, `max_initial_search_duration_minutes` 15 (validation stricte, fail closed ; `max >= initial`).

## 3. Implémentation — `app/Services/AutoAssignV2SearchOrchestrator.php` (nouvelle classe)

Classe séparée construite **uniquement sur l'API publique du moteur** : `proposeAssignment()` (3H + exclusions autoritaires), `isProposalExpired()` (3I), `expireProposal()` (3J). Le moteur n'est pas modifié.

- `tick(Order, bool $immediate = false): AutoAssignV2SearchTickResult` (`proposed`, `no_candidate`, `not_due`, `waiting`, `paused`, `not_eligible`) :
  1. décision dans une transaction possédée, commande `lockForUpdate` : init si besoin ; `paused` → Paused ; fenêtre terminée (`now >= search_window_started_at + 15 min`) → passage en `paused`, aucune proposition ; `courier_assigned` V2 non expirée → Waiting ; expirée → action « expire » ;
  2. tentative due si `$immediate`, jamais tentée, ou créneau courant > créneau de `search_last_attempt_at` ; la tentative est **réservée et commitée avant** la proposition (`search_last_attempt_at`, `search_retry_count + 1`, `search_radius_current`) ;
  3. hors transaction : `expireProposal()` puis nouvelle décision avec `$immediate = true` (retry immédiat, ou pause si fenêtre terminée), ou `proposeAssignment(order, rayon)`.
- `continueSearch(Order): AutoAssignV2ContinueResult` (`resumed`, `not_paused`, `not_eligible`) : exige `paused` sur une commande `create` sans Driver ; `search_status = searching`, `search_window_started_at = now` ; puis tick immédiat.
- `radiusKmAt(start, now)`, `settings()`.
- Unicité des propositions garantie par 3H (verrou commande) même si plusieurs ticks/événements tentent en parallèle ; une seule tentative périodique par créneau garantie par le verrou de la décision.

## 4. Retouche des tests FROZEN (sans changement de comportement)

Les scans « aucun appelant runtime » de 4 suites FROZEN (`Selection`, `Proposal`, `Acceptance`, `Release`) signalaient le nouveau fichier `AutoAssignV2SearchOrchestrator.php` (il référence le moteur). Seule modification : ajout de ce fichier à leur liste d'exclusion « famille V2 » (2-3 lignes par fichier). La nouvelle suite 3K vérifie que l'orchestrateur lui-même n'a aucun appelant. Aucune assertion métier modifiée.

## 5. Tests — `tests/Feature/AutoAssignV2SearchOrchestratorTest.php` (53 tests, 190 assertions, 53 PASS)

| Groupe | Cas | Résultat |
|---|---|---|
| Rayon | T0 2 ; T+29.999 2 ; T+30 3 ; T+59.999 3 ; T+60 4 ; **T+72 4** ; T+90 5 ; T+120 6 ; T+150 7 ; T+180 / T+900 / T+3 h 7 ; rayon réellement utilisé (Driver à 3,5 km trouvé à T+60) ; worker en retard (T0 puis T+72 → 4 km directement) | PASS |
| Démarrage / cadence | init idempotente (started = window, `searching`, compteur) ; 1 tentative par créneau (T+1/10/29.999 NotDue, T+30 tente) ; événement immédiat dans le créneau + créneau marqué | PASS |
| Proposition / refus / expiration | en attente → Waiting, jamais un autre Driver ; expirée à S+61.001 → exclusion `expired` + proposition immédiate à B (4 km) ; refus puis événement → B immédiatement, `search_started_at` et exclusions conservés ; commande acceptée → NotEligible, rien écrit | PASS |
| Fenêtre 15 min | T+899.999 tente ; **T+900 → paused** (même avec Driver disponible et événement), `orders.status` inchangé ; proposition à T+885 conservée au seuil puis acceptée ; refus après seuil → pause sans B ; expiration après seuil → exclusion + pause sans B | PASS |
| Continuer | pause 30 min puis Continue → `searching`, même `search_started_at`, nouvelle fenêtre = now, rayon 7 km, Driver refusé toujours exclu ; pause suivante à Continue + 900 s (pas avant) ; Continue propose immédiatement ; Continue exige `paused` | PASS |
| Éligibilité / garde-fous | 8 statuts non éligibles et proposition legacy → NotEligible sans écriture ; `cancelled_delivery_man_ids` ignoré ; config invalide (intervalle 0, fenêtre 0, rayon initial 0, max < initial) → exception sans écriture ; transaction ouverte → LogicException ; nouveaux champs cachés et non fillables ; aucun historique/notification/job ; aucun appelant runtime | PASS |
| Concurrence réelle (processus enfant = vrai orchestrateur + trigger `SLEEP`, chevauchement prouvé par horodatage) | 2 ticks (recherche neuve et **recherche en cours**) → une seule tentative du créneau, une seule proposition ; tick + événement ; 2 événements ; seuil + tick → pause, aucune proposition ; Continue + tick → une seule proposition ; 2 Continue → un seul `resumed` (l'autre `not_paused`) | PASS |

**Mutations (orchestrateur restauré, SHA vérifié)** : décision sans verrou → course « recherche en cours » échoue (détectée après ajout de ce test : la première course sur recherche neuve ne la détectait pas) ; pause supprimée → 5 échecs ; fenêtre calculée depuis `search_started_at` → 2 échecs ; rayon depuis le nombre de ticks → échec ; Continue sans contrôle `paused` → 2 échecs.

**Non-régression V2** : AuthoritativeExclusions 11/11, Release 49/49, Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 490 tests, 1346 assertions, 490 PASS.** Checksums et nombres de lignes identiques ; 0 trigger résiduel ; `AutoAssignEngineV2.php`, `OrderTrait`, contrôleurs, routes identiques ; aucun appelant runtime.

## 6. Limites / points ouverts

1. **« Ne pas continuer » non implémenté** : relève de l'annulation/remboursement client (décision métier, `orders.status`) → la recherche reste `paused`.
2. Retry immédiat après refus : passe par l'événement `tick(order, true)` que le futur appelant du refus devra déclencher ; un tick périodique seul attendrait le créneau suivant (≤ 30 s). L'expiration est, elle, traitée automatiquement par le tick.
3. Rayon calculé depuis `search_started_at` (temps mural) : avec la configuration actuelle (7 km atteint à 150 s ≪ 15 min) la pause n'a aucun effet sur le rayon ; si la configuration rendait l'élargissement plus long qu'une fenêtre, le temps de pause élargirait le rayon.
4. Décision et proposition sont deux transactions : un arrêt du processus entre la réservation et la proposition consomme le créneau sans proposition (nouvelle tentative au créneau suivant, ≤ 30 s).
5. `search_status` reste `searching` sur une commande acceptée/annulée (`orders.status` fait foi ; tick → NotEligible).
6. Champs DATETIME(0) : seuil de pause et paliers jusqu'à 1 s en avance (négligeable).
7. `order:autocancel` (préexistant) peut annuler une commande `create` en recherche ou en pause ; réserve DB production (nouvelles colonnes, table d'exclusions, READ COMMITTED) toujours ouverte.

## 7. Verdict

- Orchestrateur déterministe local : **FAIT**. Runtime : **NON**. Production : **NON**. Flutter : **NON**. Paiement : **NON**.
- **PHASE 3K — HUMAN VALIDATED / FROZEN**.

---

# AUTO-ASSIGN V2 — AUTOCANCEL / V2 SAFETY FIX

Date : 2026-10-01. Statut : **AUTOCANCEL / V2 SAFETY FIX — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). 3K : **HUMAN VALIDATED / FROZEN**. Aucune production, aucun runtime V2, aucun scheduler/cron modifié.

## 1. Problèmes traités (audit précédent)

1. **Race** : `order:autocancel` lisait la liste des commandes `create` puis faisait `save()` sur des modèles périmés, sans verrou. Une proposition 3H commitée entre-temps pouvait finir `cancelled` avec `delivery_man_id` et `assignment_proposed_at` (proposition orpheline).
2. **Recherche V2** : autocancel ignorait `search_status` et pouvait annuler une commande en recherche (`searching`) ou en attente de « Continuer » (`paused`).

## 2. Correction — `app/Console/Commands/OrderAutoCancelCommand.php` (seul fichier métier modifié)

- Règle historique **inchangée** : `status = 'create'` ET `STR_TO_DATE(pickup_point.end_time, '%Y-%m-%d %H:%i') < now + 30 min` (même délai codé en dur, même comparaison stricte, même interprétation du fuseau).
- **Critère V2** ajouté à la sélection : une commande est une recherche V2 protégée si `search_started_at IS NOT NULL` **ET** `search_status IN ('searching', 'paused')`. Ces deux champs ne sont écrits que par l'orchestrateur 3K ; ils valent NULL sur toutes les commandes historiques (aucune valeur par défaut ambiguë : `search_status` NULL par défaut, `search_retry_count` non utilisé dans le critère). Une commande sans ce double critère suit la règle historique.
- **Anti-race** : la liste des candidates est lue sans verrou, puis pour **chaque** commande une transaction recharge la ligne avec `lockForUpdate()` **en réappliquant toutes les conditions** (toujours `create`, toujours échue, pas une recherche V2 protégée) ; sinon elle est ignorée. Écriture identique à avant : `status = 'cancelled'` + `save()`.
- **Ordre des verrous** : chaque transaction ne verrouille qu'une seule ligne `orders` (le premier verrou de 3H, 3I, 3J et 3K) → aucun cycle de deadlock possible ; au pire une attente.
- `orders.status` reste prioritaire : `courier_assigned`, `active`, etc. ne sont jamais annulés (filtre + revalidation), même si `search_status` est resté `searching` après acceptation (3K).
- Non modifiés : délai 30 min, `end_time`, fuseau, paiement/wallet/remboursement, scheduler (`Kernel.php`), 3G/3H/3I/3J (moteur SHA `389c431b…`), 3K (orchestrateur SHA `730e1a75…`). La commande ne référence aucune classe V2 (statuts V2 en littéraux commentés).

## 3. Tests — `tests/Feature/AutoAssignV2AutocancelSafetyTest.php` (10 tests, 60 assertions, 10 PASS)

Garde de sécurité : avant chaque exécution d'autocancel, le test vérifie que les seules commandes échues de toute la table sont ses propres fixtures (aucune commande locale réelle ne peut être annulée).

| Cas | Résultat |
|---|---|
| Legacy `create` échue → `cancelled` ; seules `status` (+ `updated_at`) changent ; `cancelled_delivery_man_ids` sans effet | PASS |
| Legacy `end_time` passé → annulée ; `end_time` dans 2 h → non ; `end_time` NULL → non | PASS |
| V2 `searching` échue → **non annulée** | PASS |
| V2 `paused` échue → **non annulée** | PASS |
| V2 sans `end_time` → intacte | PASS |
| Critère strict : `search_status` seul, `search_started_at` seul, ou statut V2 autre (`exhausted`) → règle historique (annulée) | PASS |
| `courier_assigned` (V2 et legacy), `active` (avec `search_status` resté `searching`), soft-deleted → jamais annulés | PASS |
| Intégration 3K : commande en recherche (tick réel), en pause (tick réel), puis après « Continuer » → protégées ; commande legacy voisine → annulée | PASS |
| **Course réelle 3H gagne** : processus enfant = vraie proposition 3H tenant le verrou ; parent = vrai `order:autocancel` qui avait lu la commande en `create` → après verrou il voit `courier_assigned` → **aucune annulation**, Driver conservé | PASS |
| **Course réelle autocancel gagne** : enfant = vrai `order:autocancel` tenant le verrou ; parent = vraie proposition 3H → voit `cancelled` → **aucune proposition** (`last_assigned_at` NULL) | PASS |

Dans les deux courses : jamais `cancelled` avec Driver ou `assignment_proposed_at` ; chevauchement prouvé par horodatage.

**Mutations (commande restaurée, SHA vérifié)** : sans verrou/rechargement (ancien `get()` + `save()`) → la commande proposée devient `cancelled` → échec ; verrou sans revalidation des conditions → même échec.

**Non-régression V2** : SearchOrchestrator 53/53, AuthoritativeExclusions 11/11, Release 49/49, Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 500 tests, 1406 assertions, 500 PASS.** Checksums, nombres de lignes et distribution des statuts identiques ; 0 trigger résiduel.

## 4. Dettes séparées (non traitées, hors périmètre)

1. **Annulation sans remboursement** : une commande `create` payée (wallet/online) annulée par autocancel ne déclenche ni remboursement ni mouvement wallet (`walletTransactionCancelled()` n'est appelé que dans `OrderController::update`). Blocker avant toute utilisation réelle d'autocancel sur des commandes payées.
2. **Fuseau `end_time`** : Flutter envoie l'heure locale de l'appareil (`DateTime.toString()`), comparée à `now` UTC serveur (décalage de 1 à 2 h en France).
3. **Production** : présence d'un cron `schedule:run` inconnue ; ce fichier (`OrderAutoCancelCommand.php`, suivi par git) n'est pas déployé.
4. « Ne pas continuer » toujours non défini (3K) : une commande en pause reste protégée jusqu'à une future décision métier.

## Clôture humaine 3K + AutoCancel Safety (2026-10-01)

**PHASE 3K — HUMAN VALIDATED / FROZEN** et **AUTOCANCEL / V2 SAFETY FIX — HUMAN VALIDATED / FROZEN**. Résultats au freeze : 3K **53/53**, AutoCancel **10/10**, V2 **500/500**.

**BLOCKER du futur raccord runtime (pas un bug du moteur 3K)** : le futur flux de REFUS Driver devra déclencher explicitement le tick événementiel immédiat (`tick(order, true)`) après `refuseProposal()` ; sinon le tick périodique seul peut attendre jusqu'à 30 s.

---

# AUTO-ASSIGN V2 — AUDIT READ-ONLY : FUTUR RUNTIME / QUEUE (après 3K)

Date : 2026-10-01. **READ-ONLY** : aucun Job, migration, `.env`, cron, scheduler, contrôleur, worker ni production modifié.

## A/B. État queue Laravel (local)

- `QUEUE_CONNECTION=sync` dans `.env`, `.env.localtest` et `.env.example` ; `config/queue.php` : défaut `env('QUEUE_CONNECTION','sync')`, connexions `sync`, `database` (table `jobs`, `retry_after` 90), beanstalkd, sqs, redis ; échecs `database-uuids` (`failed_jobs`).
- Migrations : `2019_08_19_000000_create_failed_jobs_table` (batch 1) et `2026_09_26_193847_create_jobs_table` (Phase 0, batch 2) ; tables `jobs` et `failed_jobs` présentes en local, **vides**. Pas de `job_batches`.
- Code : aucun `app/Jobs`, aucun `dispatch()`. Seul `ShouldQueue` effectif : `App\Mail\LoginAlertMail`, envoyé par `Mail::to(...)->send()` (`LoginHistoryTrait.php:96`) → **basculer `QUEUE_CONNECTION` globalement sur `database` mettrait les alertes de connexion en file d'attente** (elles n'iraient plus en temps réel sans worker).
- Phase 0 (VALIDATED) toujours valide sur le fond : table `jobs` présente, connexion `database` configurée, preuve job immédiat + job différé 30 s documentée ; rien n'a régressé (aucun changement de config queue depuis).
- Cache `file` (verrous atomiques Laravel disponibles pour une garde anti-chevauchement).

## C. Déclenchement de 3K toutes les 30 s — comparaison

| | A — Job auto-reprogrammé par commande (delay 30 s) | B — Scanner périodique (pas de queue pour le cycle) | C — Scanner + Jobs pour événements |
|---|---|---|---|
| Simplicité | moyenne (chaîne de jobs par commande, démarrage/arrêt de chaîne) | **forte** (une commande artisan, une requête, `tick()` par commande) | moyenne |
| Robustesse après crash | faible : un job perdu = recherche arrêtée tant qu'aucun scanner ne la retrouve | **forte** : la DB (`search_*`) est l'état autoritaire, le passage suivant reprend tout | forte |
| Doublons | possibles (re-dispatch, retry) — absorbés par l'idempotence 3K | rares (garde anti-chevauchement) — absorbés par 3K | absorbés par 3K |
| Worker indisponible | jobs différés en retard puis rattrapés | passages manqués, reprise au suivant | idem B |
| Charge DB | 1 job/commande/30 s + table `jobs` | 1 requête de scan/30 s + `tick()` par recherche active | B + jobs d'événements |
| Pause 15 min | la chaîne doit s'arrêter (job inoffensif grâce à 3K) | naturel : le scan ignore `paused` | naturel |
| Événements immédiats | dispatch d'un job | appel direct `tick(order, true)` dans la requête HTTP | job dédié |
| Exclusions | 3H (autoritaires) | 3H | 3H |
| Déploiement cPanel | worker + cron obligatoires | **un seul cron** | worker + cron |
| Maintenance | élevée | **faible** | moyenne |

**Recommandation : B — scanner périodique fini, lancé par cron, sans queue pour le cycle de recherche** ; événements traités par appel direct à l'orchestrateur (une seule commande concernée, coût faible). Une queue `database` reste possible plus tard pour des événements lourds, sur une **connexion dédiée** (`onConnection('database')`) sans changer `QUEUE_CONNECTION` global (effet `LoginAlertMail`).

## D/E. Contraintes o2switch / cadence 30 s

- Confirmé dans les docs : PHP CLI prod 8.2.33, Laravel 11, opérations via cPanel Terminal, SSH depuis ce poste non disponible ; queue prod `sync`, Cron/queue V2 non configurés. **Non documenté localement** (à vérifier) : absence de Supervisor/systemd, disponibilité de screen/nohup, présence d'un cron `schedule:run` (inconnue, cf. AutoCancel), intervalle minimal du cron cPanel (supposé 1 min).
- Cadence : cron cPanel **chaque minute** → lance un processus fini (ex. `artisan autoassign:v2-run`, ≤ ~55 s) qui fait un passage à ~:00 et ~:30 puis sort ; garde anti-chevauchement (verrou cache ou `GET_LOCK`) pour qu'un passage lent ne double pas le suivant. Précision réaliste : ±quelques secondes autour de chaque créneau.
- Worker absent 20 / 40 / 90 s : 0 / 1 / 2-3 créneaux manqués ; le rayon reste juste (calculé depuis le temps, 3K) ; propositions retardées d'autant ; une proposition expirée reste `courier_assigned` jusqu'au passage suivant mais **ne peut plus être acceptée** (règle 3I) → aucun état faux, seulement du délai.

## F. Jobs / points d'entrée minimaux

Tout passe par **le même orchestrateur 3K**, sans dupliquer de règle :
1. passage périodique → `tick(order)` pour chaque recherche active ;
2. refus → `refuseProposal()` (3J) puis `tick(order, true)` ;
3. expiration → incluse dans le passage périodique (`tick` sur `courier_assigned` appelle `expireProposal()`) ;
4. Driver OFF → ON → `tick(order, true)` sur les recherches concernées (ou attente du passage suivant, ≤ 30 s).
Sélection du scan : `search_status = 'searching'` ET `status IN ('create','courier_assigned')` (les `paused` sont ignorées ; aucun index sur `search_*` aujourd'hui → scan complet de `orders` toutes les 30 s ; index `search_status` à décider selon le volume prod).

## G. Raccord refus immédiat (BLOCKER)

Flux réel actuel : Flutter `DeliveryDashBoard.dart:338` `cancelOrder()` (✕) → `RestApis.cancelAutoAssignOrder()` → `POST /api/order-auto-assign` (`routes/api.php:139`) → `OrderController::autoAssignCancelOrder()` → **ancien** `autoAssignOrder()` avec liste client. Futur point de raccord : un chemin de refus V2 (nouveau endpoint ou branchement contrôlé de ce contrôleur) qui appellera `refuseProposal()` puis `tick(order, true)`. Acceptation actuelle : `POST order-update/{id}` (`status=active`) → futur `acceptProposal()`.

## H. Expiration 60 s

Garantie par le scanner : toute commande `courier_assigned` en recherche V2 est tickée à chaque passage ; `tick` utilise `isProposalExpired()` (3I : 60 s + marge 1 s) puis `expireProposal()` (3J). Aucune seconde formule. Délai maximal de libération ≈ 61 s + intervalle de passage.

## I. Driver OFF → ON

Point de raccord : `DriverAvailabilityController::update` (`POST /api/driver-availability`), transition `false → true`. Commandes à réveiller : recherches `searching` en `create` de la même `city_id` que le Driver (filtre SQL), puis `tick(order, true)` — le rayon/la distance sont décidés par 3G. Charge : bornée au nombre de recherches actives de la ville. Alternative sans raccord : laisser le passage suivant (≤ 30 s) les trouver.

## J. Pause 15 min

Compatible : le scan ignore `paused` ; un appel tardif sur une recherche en pause renvoie `Paused` sans proposer (idempotence 3K) ; « Continuer » (`continueSearch`) tente immédiatement.

## K. Crash / redémarrage

Worker tombé 2 min : reprise au passage suivant (rayon correct, expirations libérées). Redémarrage serveur : aucun état en mémoire, la DB fait foi. Passage perdu : rattrapé au suivant. Exécution double : garde anti-chevauchement + 3K (verrou commande, créneau réservé, 3H unique) → aucune double proposition. Exécution très tardive : `tick` recalcule tout depuis le temps (rayon, fenêtre, expiration).

## L. Migrations V2 locales non déployées nécessaires avant runtime

1. `2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table` (`assignment_proposed_at`, `search_*`).
2. `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table` (9 réglages V2, défaut durée 15).
3. `2026_10_01_120000_create_order_driver_exclusions_table`.
4. `2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table` (`search_last_attempt_at`, `search_window_started_at`).
5. `2026_09_26_193847_create_jobs_table` : **seulement si** une queue est utilisée (non nécessaire avec la recommandation B).
(Déjà en prod : `users` `is_available`/`last_assigned_at`. Sans rapport : `contact_name` en attente.)

## M. Réserve MySQL production (3H, inchangée)

Avant activation : moteur et version (MySQL/MariaDB), InnoDB des tables concernées, transactions, `SELECT … FOR UPDATE`, `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, comportement concurrent, besoin d'index `orders.delivery_man_id` (et `search_status` pour le scan), FK de `order_driver_exclusions`.

## N. Prochaine phase proposée

**Phase 3L — Runner local du moteur V2** : une commande artisan finie (passages à :00/:30, garde anti-chevauchement) qui appelle `tick()` sur les recherches actives, plus les points d'appel événementiels testés localement (refus → `tick(true)`, Driver ON). Local uniquement : pas de cron/production, pas de push, pas de Flutter, pas de branchement des contrôleurs existants. Queue `database` non requise (optionnelle, connexion dédiée).
- GAIN : la recherche V2 tourne seule (élargissement, retries, expirations) et récupère toute seule après une panne.
- LIMITE : toujours non branchée sur `order-save`/`payment-save` ni sur les actions Driver ; pas de push ; cadence ±quelques secondes.
- CE QUE LE DRIVER VERRA : rien (local).
- PEUT-ELLE EMPÊCHER DE NOUVELLES COMMANDES : NON (ne concerne que les commandes déjà en recherche V2 ; ancien moteur intact).
- SI LE WORKER TOMBE : la recherche s'arrête puis reprend au passage suivant, sans état faux.
- SI UN JOB EST DUPLIQUÉ : sans effet (idempotence 3K + 3H).

## Décisions humaines nécessaires avant 3L

1. Architecture : scanner périodique sans queue (recommandé) ou jobs en queue.
2. Si une queue est utilisée : connexion dédiée V2 (recommandé) ou bascule globale de `QUEUE_CONNECTION` (impacte `LoginAlertMail`).
3. Événements (refus, Driver ON) : appel direct synchrone dans la requête (recommandé) ou job.
4. Driver ON : réveil immédiat des recherches de la ville, ou attente du passage suivant (≤ 30 s).
5. Index `orders.search_status` (migration) maintenant ou après mesure du volume prod.

---

# AUTO-ASSIGN V2 — PHASE 3L — RUNNER LOCAL DU MOTEUR V2

Date : 2026-10-01. Statut : **3L — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-01, avec réserve ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Aucune production, aucun cron, aucune queue/Job V2, aucun push, aucun Flutter. `QUEUE_CONNECTION` reste `sync`.

## 1. Décisions appliquées

Scanner périodique sans queue ; événements → appel direct de l'orchestrateur 3K ; refus V2 réussi → retry immédiat ; Driver OFF → ON → réveil immédiat des recherches `searching` de sa ville ; pas d'index ; la DB est l'état autoritaire.

## 2. Implémentation

- **`app/Services/AutoAssignV2Runtime.php`** (nouveau) — aucun calcul métier (rayon, fenêtre, expiration, sélection, exclusions restent dans 3G/3H/3I/3J/3K) :
  - `run(passes = 2, interval = 30)` : verrou `Cache::lock('veloxi:auto-assign-v2-runner', 90 s)` (non bloquant : un second runner sort « skipped » ; libéré en fin normale ; expire seul après un crash) ; passage 1 immédiat, passage 2 à `début + 30 s` (attente via un « sleeper » injectable → tests sans attente réelle), puis fin ;
  - `scanOnce()` : `chunkById(100)` sur `activeSearches()` puis `tick(order)` 3K par commande (une erreur SQL transitoire sur une commande est journalisée, la commande sera reprise au passage suivant ; une erreur de configuration remonte, fail closed) ;
  - `activeSearches()` : `search_started_at IS NOT NULL` ET ( (`status = 'create'` ET `search_status = 'searching'`) OU (`status = 'courier_assigned'` ET `search_status IN ('searching','paused')`) ). Les `courier_assigned` sont inclus pour que 3K traite l'expiration (y compris une proposition en attente au moment d'une pause) ; les `create` en pause, les autres statuts et les commandes historiques (`search_started_at` NULL) sont exclus ;
  - `onDriverRefusal(order, driver)` : `refuseProposal()` (3J) puis, si la commande a été libérée (`released_refused` / `released_expired`), `tick(order, true)` ;
  - `onDriverBecameAvailable(driver)` : recherches `create` + `searching` + `search_started_at` non NULL de la même `city_id` (`chunkById`) → `tick(order, true)` ; l'éligibilité réelle du Driver (GPS, capacité, rayon) reste décidée par 3G/3H ;
  - `isV2Order(order)` : `search_started_at` OU `assignment_proposed_at` non NULL (NULL pour toute commande historique).
- **`app/Console/Commands/AutoAssignV2RunCommand.php`** (nouveau) : `php artisan veloxi:auto-assign-v2-run {--passes=2} {--interval=30}` (préfixe `veloxi:` aligné sur les commandes du projet) ; finie ; aucun cron/scheduler défini.
- **`app/Http/Controllers/OrderController.php`** (raccord refus) : en tête de `autoAssignCancelOrder()`, si la commande est V2 et la requête API → `autoAssignV2Refusal()` (refus par le Driver authentifié, jamais l'ancien `autoAssignOrder()`) ; réponse identique en forme (`order_id`, `message` : `updated` si un Driver est de nouveau proposé, sinon `save_form`) ; refus par un autre Driver → 403. **Commandes non V2 : chemin historique strictement inchangé.**
- **`app/Http/Controllers/API/DriverAvailabilityController.php`** (raccord Driver ON) : mémorise `is_available` avant sauvegarde ; uniquement sur transition réelle `false → true` → `onDriverBecameAvailable()`, en *best effort* (une erreur V2 est journalisée, la réponse `{"is_available": true}` et le flux Phase 2 / 3F sont inchangés).
- Les contrôleurs et la commande ne référencent que `AutoAssignV2Runtime` (aucune classe moteur directe).

## 3. Retouche des tests FROZEN (sans changement de comportement)

Comme en 3K : les scans « aucun appelant runtime » de `Selection`, `Proposal`, `Acceptance`, `Release` signalaient le nouveau fichier `AutoAssignV2Runtime.php` ; ajout de ce fichier à leur liste d'exclusion « famille V2 ». **Un runtime local existe désormais par conception** : la suite 3L fixe la liste exacte des points d'entrée (voir ci-dessous).

## 4. Tests — `tests/Feature/AutoAssignV2RuntimeTest.php` (24 tests, 133 assertions, 24 PASS, stable sur 3 exécutions complètes)

| Groupe | Cas | Résultat |
|---|---|---|
| Runner fini | 2 passages espacés de 30 s puis fin (attente 30,00 s demandée) ; passage 1 dans un créneau déjà tenté → `not_due`, passage 2 → tentative ; commande Artisan → « pass 1 / pass 2 », code 0 | PASS |
| Sélection | seules 3 commandes scannées (`create`+searching, `courier_assigned`+searching, `courier_assigned`+paused) ; ignorées et intactes : `create`+paused, legacy `create`, legacy proposée, active, completed, cancelled, draft, `search_status` sans `search_started_at` | PASS |
| Retard / crash | runner absent 40 s → 3 km ; absent 90 s de plus → 6 km pour les deux commandes (rayon du temps écoulé, pas du nombre de passages) ; T+72 → Driver à 3,8 km trouvé à 4 km ; double scan dans le même créneau → `not_due` | PASS |
| Expiration | proposition non expirée intacte à T+30 ; à T+61,001 → exclusion `expired` + nouveau Driver ; aucune formule temporelle dans le runtime (scan source) | PASS |
| Pause | recherche en pause jamais réveillée (plusieurs runs jusqu'à T+1 h) | PASS |
| Refus (HTTP réel, token Sanctum) | V2 → exclusion `refused` + Driver B proposé immédiatement (même créneau), `cancelled_delivery_man_ids` intact ; autre Driver → 403, rien changé ; **legacy → ancien flux** (liste enregistrée, `create`, `auto_assign` 0, aucune trace V2) | PASS |
| Driver ON (HTTP réel) | OFF → ON → recherche réveillée immédiatement, réponse exacte `{"is_available":true}` ; ON → ON → aucun réveil ; autre ville et pause → intactes ; GPS périmé → réveillé mais non sélectionné ; config V2 cassée → réponse inchangée | PASS |
| Verrou | verrou d'un runner « crashé » → runner et commande « skipped » ; après 91 s → expiré, le runner reprend ; libéré en fin normale | PASS |
| Points d'entrée | hors famille V2, seuls `AutoAssignV2RunCommand.php`, `API/DriverAvailabilityController.php`, `OrderController.php` référencent le runtime ; aucun autre fichier ne référence le moteur/l'orchestrateur ; queue `sync`, pas de `app/Jobs`, table `jobs` vide | PASS |
| Concurrence réelle (processus enfant = vrai code runtime, trigger `SLEEP`, chevauchement prouvé) | 2 runners → le second est « skipped », une seule proposition ; runner + refus → Driver refusé jamais reproposé, une seule proposition ; runner + Driver ON → une seule proposition ; refus + Driver ON sur la même commande → une seule proposition, jamais A ; proposition expirée pendant un passage + refus tardif → exclusion `expired`, une seule proposition | PASS |

Note de test : `phpunit.xml` force `CACHE_DRIVER=array` (mémoire par processus) ; la suite 3L utilise le store `file` réel pour que le verrou soit partagé entre processus (comme pour les runners lancés par cron). Lors d'une toute première exécution (avant cette correction et celle d'une assertion JSON), le test « refus + Driver ON » a échoué une fois ; non reproduit ensuite (5/5 isolé, 3/3 en suite complète) — cause non démontrée, à surveiller.

**Mutations (code restauré, SHA vérifiés)** : scanner incluant `paused` → test de sélection échoue ; runner sans verrou → 2 échecs ; refus sans retry immédiat → échec ; réveil sur tout ON (sans transition) → échec. Retrait temporaire de verrous FROZEN (3H seul, puis 3H + décision 3K) : **non détecté par les courses 3L** — toutes les écritures portent sur la même ligne de commande (verrou de ligne de l'UPDATE) et convergent vers le même Driver ; la protection « jamais deux propositions à deux Drivers » reste prouvée par les mutations des suites 3H et 3K (défense en profondeur).

**Non-régression V2** : AutocancelSafety 10/10, SearchOrchestrator 53/53, AuthoritativeExclusions 11/11, Release 49/49, Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 524 tests, 1539 assertions, 524 PASS.** DB identique (checksums, statuts, jetons Sanctum nettoyés), 0 trigger ; `AutoAssignEngineV2.php`, `AutoAssignV2SearchOrchestrator.php`, `OrderAutoCancelCommand.php` identiques (SHA) ; aucune route ajoutée.

## 5. Requêtes à mesurer avant production (aucun index créé)

- Scan : `orders WHERE search_started_at IS NOT NULL AND ((status='create' AND search_status='searching') OR (status='courier_assigned' AND search_status IN ('searching','paused')))` + `chunkById` (toutes les 30 s).
- Driver ON : `orders WHERE search_started_at IS NOT NULL AND search_status='searching' AND status='create' AND city_id=?`.
- Index potentiel futur : `orders(search_status, status, city_id)` ou `(search_status, city_id, search_started_at)` — à décider après mesure du volume.

## 6. Risques / blockers restants

- **Démarrage d'une recherche non raccordé** : le runner ne réveille que des recherches déjà démarrées ; le premier `tick()` (à la place de l'ancien `autoAssignOrder()` dans `order-save` / `payment-save`) reste à brancher (phase dédiée, décision ancien moteur ↔ V2).
- **Acceptation** : Flutter accepte toujours via `order-update/{id}` (non protégé, hors 3I) ; raccord à faire.
- **Push** : aucune notification de proposition au Driver ; sans push, le Driver ne sait pas qu'il a une proposition V2.
- **Production** : `CACHE_DRIVER` partagé requis pour le verrou (local `file`) ; cron cPanel (intervalle, chemin PHP CLI) ; migrations V2 locales ; réserve DB 3H (moteur/version, READ COMMITTED, FOR UPDATE, index).
- Dettes AutoCancel inchangées ; « Ne pas continuer » non défini.

## 7. Verdict

- Runner local + raccords refus / Driver ON : **FAITS** (local). Production : **NON**. Cron : **NON**. Queue : **NON**. Push : **NON**. Flutter : **NON**.
- **3L — IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION**.

---

# AUTO-ASSIGN V2 — 3L — INVESTIGATION DE L'ÉCHEC « REFUS + DRIVER OFF→ON » (avant freeze)

Date : 2026-10-01. **3L reste IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION** (non FROZEN). Aucun code métier modifié ; seul le test a été renforcé.

## 1. Échec initial (premier passage de la suite 3L, ~17:10 UTC)

- Test : `AutoAssignV2RuntimeTest::test_refusal_and_driver_on_concurrently_on_same_order`.
- État initial : commande `create`, recherche V2 en cours (`search_started_at` −45 s, `search_last_attempt_at` −44 s, `search_retry_count` 1), proposée à A par 3H (rayon 2 km). A 0,5 km disponible ; B 1,0 km disponible ; C 0,8 km **indisponible**.
- Processus : enfant = vrai `onDriverRefusal(A)` (refus 3J puis `tick(true)`), trigger `SLEEP(1.2)` sur chaque UPDATE de la commande ; parent démarré 0,4 s après « STARTING » : passe C disponible puis `onDriverBecameAvailable(C)`.
- Assertion en échec : `assertSingleActiveProposal` → `status` attendu `courier_assigned`, obtenu **`create`** (aucun Driver proposé après le refus). Le résultat de l'enfant (`released_refused`) était correct. État DB détaillé non capturé (fixtures nettoyées en `tearDown`).
- Attendu : `courier_assigned` à B ou C, exclusion A `refused`, une seule proposition, jamais A.

## 2. Analyse de la synchronisation du test initial

**Insuffisante** : à t+0,4 s, la transaction de refus de l'enfant n'est pas encore commitée (son UPDATE dort 1,2 s) ; la requête de réveil du parent lit la commande en `courier_assigned` et ne réveille **rien** (0 recherche). Le chevauchement était réel dans le temps, mais **le réveil ne concourait jamais avec le retry post-refus**. Confirmé par le stress : dans les modes reproduisant cette synchronisation, `woken = 0` (≈ 98 % des cas).

## 3. Stress (harnais hors projet, vrai code dans de vrais processus MySQL)

300 itérations, 4 interleavings × 75 : A refus légèrement avant ON (gigue 0-150 ms) ; B ON légèrement avant refus ; C quasi simultané ; D **après-commit du refus** (le parent attend l'exclusion commitée puis réveille pendant le retry de l'enfant — vraie compétition). `SLEEP` 0 / 0,2 / 0,3 s. Invariants vérifiés à chaque itération : résultat enfant `released_refused` ; `courier_assigned` à B ou C ; exclusions = {A: refused} ; exactement un Driver nouvellement proposé ; A jamais reproposé ; `search_started_at` / `search_status` inchangés ; `search_retry_count` ∈ {2, 3} ; capacité ≤ 5 ; aucune erreur du réveil.

**Résultat : 300/300 sans violation.** 237 itérations avec chevauchement temporel prouvé ; mode D : 75/75 réveils effectifs (`woken = 1`, `retry = 3`). Un premier lancement de 300 itérations (`SLEEP` jusqu'à 1,2 s, trop lent) a été arrêté par la limite de temps : nettoyage des fixtures restantes (ville 990801) et du trigger, DB vérifiée identique à l'état d'avant stress.

## 4. Classification

**G — cause toujours inconnue** pour l'état `create` observé une fois. Éléments :
- non reproduit : 300 itérations de stress, 25 exécutions du test renforcé, 4 exécutions complètes de la suite 3L ;
- journal Laravel : aucun « tick failed » ni erreur SQL côté réveil lors du premier passage (seuls les 4 avertissements attendus du test de configuration cassée) ;
- l'enfant s'est terminé normalement avec `released_refused` : le retry immédiat a donc tourné sans exception mais n'a trouvé aucun Driver éligible ou n'a pas tenté (hypothèses non démontrées : contexte de ce premier passage — cache `array` côté parent, erreurs `assertJson` dans des tests précédents —, horloge/fixture) ;
- défaut de test (A) avéré et corrigé, mais il n'explique pas à lui seul l'état `create`.

Aucune violation d'invariant métier observée (pas de double proposition, pas de Driver refusé reproposé, pas d'exclusion perdue, pas de dépassement de capacité, pas d'état incohérent, pas de pause réveillée).

## 5. Test renforcé (test uniquement)

Le parent attend que l'exclusion soit commitée avant de réveiller, puis vérifie `woken = 1` (le réveil a réellement concouru) et `search_retry_count ∈ {2, 3}`. 25/25 exécutions isolées PASS. Non-régression : 3L 24/24 (135 assertions), 3K 53/53, **V2 524/524**. SHA métier inchangés (`AutoAssignV2Runtime.php` `e4b73abf…`, moteur `389c431b…`, orchestrateur `730e1a75…`). DB identique.

## 6. Conclusion

Selon la règle fixée (cause inconnue après renforcement) : **3L ne doit pas être marqué FROZEN**. Recommandation : garder le harnais de stress, le relancer (au moins 300 itérations, mode D) dans un environnement propre avant validation, et capturer automatiquement l'état DB complet en cas d'échec du test (actuellement nettoyé en `tearDown`).

---

# AUTO-ASSIGN V2 — 3L — INVESTIGATION FINALE DU CAS `create` INEXPLIQUÉ

Date : 2026-10-01. **3L reste IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION.** Aucun code métier modifié (SHA identiques : moteur `389c431b…`, orchestrateur `730e1a75…`, runtime `e4b73abf…`, `OrderController` `3e7e519e…`, `DriverAvailabilityController` `fe2c961f…`, AutoCancel `da5a933e…`).

## 1. Instrumentation (hors métier)

- Harnais de stress hors projet : vrai `onDriverRefusal()` dans un processus enfant, vrai `onDriverBecameAvailable()` dans le parent. Une **sous-classe de journalisation de l'orchestrateur**, injectée via le constructeur existant de `AutoAssignV2Runtime`, enregistre chaque `tick()` (PID, mode immédiat, résultat, horodatages, état avant) et délègue au vrai code.
- **Préconditions prouvées avant chaque itération** avec les règles du moteur : A proposé par 3H ; B dans `eligibleCandidates(order, rayon courant, [A])` et `passesAvailabilityCapacityAndGpsGate(B)` ; C conforme à toutes les règles sauf `is_available = 0` (compte, rôle, vérifications, GPS frais, capacité, ville, rayon).
- **Capture complète avant nettoyage** en cas d'anomalie : commande (`status`, `delivery_man_id`, `assignment_proposed_at`, `search_*`, `city_id`), exclusions, Drivers A/B/C (statut, rôle, ville, disponibilité, coordonnées, GPS, `last_assigned_at`, commandes actives, porte 3B/3C au moment de la capture), résultats du refus et de chaque tick, fenêtres temporelles et PID.
- Test 3L : capture automatique de l'état complet dans un fichier temporaire si l'assertion de proposition unique échoue (avant `tearDown`).

## 2. Stress ciblé : 500 itérations

- 400 « refus commité puis Driver ON pendant le retry immédiat » (`SLEEP` 0,05 / 0,15 / 0,3 s) ; 100 reproduisant exactement la synchronisation du test initial (`SLEEP` 1,2 s, réveil à +0,4 s).
- Préconditions vraies : **500/500**. Chevauchement réel : **500/500**. Réveil ayant réellement concouru : **400/400** (mode après-commit).
- Résultats : **0 cas `create`**, **0 violation**. Après-commit : enfant `proposed`, réveil `no_candidate` (sa tentative réservée puis 3H voit la commande déjà proposée), `search_retry_count = 3`, proposition à B ou C. Synchronisation initiale : enfant `proposed`, réveil n'ayant rien réveillé, `retry = 2`.
- DB identique au baseline d'avant stress, aucune fixture ni trigger résiduel.

## 3. Hypothèses auditées

- **Slot / `search_last_attempt_at`** : `tick(order, true)` est toujours dû (`$due = $immediate || …`) ; prouvé par un test dédié (refus à T+5 dans le créneau 0 déjà tenté : tick périodique `not_due`, tick événementiel `proposed`, `search_last_attempt_at` 12:00:00 → 12:00:05, `search_retry_count` 1 → 2). `search_last_attempt_at` ne bloque pas le retry événementiel. Interaction concurrente : chaque acteur événementiel réserve sa propre tentative (compteur 2 → 3) ; le perdant reçoit `no_candidate` de 3H parce que la commande est déjà proposée — aucun chemin ne laisse la commande en `create` tant qu'un Driver éligible existe.
- **Candidats temporairement inéligibles** : aucun observé (GPS, disponibilité, capacité, ville, rayon, exclusions, verrous vérifiés avant et après chaque itération).
- **Rattrapage périodique** : test dédié — refus sans retry immédiat (événement perdu) à T+5 → commande `create` + `searching` ; runner lancé à T+10 : passage 1 `not_due`, passage 2 à T+40 `proposed` à B. Un retry événementiel raté ne perd jamais la commande ; retard maximal conceptuel ≈ jusqu'au créneau de 30 s suivant (+ cadence du runner, quelques secondes), tant que le runner tourne.

## 4. Classification

**ANOMALIE HISTORIQUE NON REPRODUITE / TEST INITIAL INSUFFISAMMENT INSTRUMENTÉ.** Aucune cause exacte n'est inventée. Seule l'observation du premier passage (sans capture d'état, dans un contexte où d'autres tests échouaient : cache `array`, `assertJson`) reste inexpliquée ; 500 itérations ciblées + 5 exécutions complètes de la suite 3L (26/26) ne la reproduisent pas, et le rattrapage périodique en borne l'impact.

## 5. Tests

3L **26/26** (148 assertions ; +2 tests : retry événementiel dans le même créneau, rattrapage périodique), 5 exécutions complètes sans échec ni capture ; 3K 53/53 ; **V2 526/526**. Aucun changement métier.

## Clôture humaine 3L (2026-10-01)

**3L — HUMAN VALIDATED / FROZEN**, avec réserve documentée : une anomalie historique `status = create` (refus réussi, aucune reproposition) observée une seule fois lors du tout premier passage ; non reproduite sur 500 itérations ciblées (préconditions B/C prouvées, vrai chevauchement prouvé) ni sur 5 exécutions complètes de la suite ; rattrapage périodique prouvé (commande jamais définitivement perdue, reprise au créneau de 30 s suivant) ; instrumentation automatique désormais présente. Classification : **ANOMALIE HISTORIQUE NON REPRODUITE / TEST INITIAL INSUFFISAMMENT INSTRUMENTÉ**. Résultats : 3L 26/26, V2 526/526.

---

# AUTO-ASSIGN V2 — AUDIT READ-ONLY : DÉMARRAGE RECHERCHE + PROPOSITION/PUSH + ACCEPTATION

Date : 2026-10-01. **READ-ONLY** : aucun code, DB, route, Flutter, push ni production modifié.

## A. Création / paiement réels (backend + Flutter)

- **Création** : `POST /api/order-save` → `OrderController::store()` (L138). En API : `payment_type` `online`/`wallet` → `status = pending`, sinon le `status` envoyé. Flutter (`CreateOrderScreen.createOrderApiCall`) envoie `status = create` (ou `draft`) et `payment_type = online` uniquement pour le paiement en ligne (`""` pour le wallet).
- **Paiement** : `POST /api/payment-save` → `PaymentController::paymentSave()` : wallet payé ou `is_online` payé → `status = create`, `saveOrderHistory('create')`, puis `autoAssignOrder()`. **PayTR** : `POST /api/paytr-callback` → `callback()` → `create`, `OrderHistory` create, `autoAssignOrder()`.
- **Apparition de `create`** : online → au paiement (`payment-save` / callback) ; **wallet → dès `order-save`** (`payment_type` vide → `status = create` conservé), puis à nouveau à `payment-save`.
- **Appels de l'ancien moteur** : `store()` L255 (si `create`, `bid_type ≠ 1`, `auto_assign = 1` ; `bid_type = 1` → `nearByDeliveryman()`), `paymentSave()` L130, `callback()` L404, `autoAssignCancelOrder()` L280 (refus legacy). ⚠️ Wallet : `autoAssignOrder()` part **avant** le paiement (`order-save`), puis `payment-save` repasse la commande en `create` et relance le moteur (préexistant).
- Autres chemins : admin web (`store()` non-API, statut du formulaire), commande retour (`cancelorderreturn = 1` : création d'une commande liée, annulation de l'originale, puis même logique `create`), import CSV, enchères (désactivées).

## B. Condition de démarrage V2

`status = create` seul ne suffit pas (wallet en `create` avant paiement). Condition candidate : commande `create`, paiement confirmé (`payment.payment_status = paid`, wallet ou online), `bid_type ≠ 1`, pickup avec coordonnées valides, `city_id` présent. **Meilleur point potentiel** : les deux points « paiement confirmé » (`paymentSave()` après le passage en `create`, `callback()` PayTR), là où l'ancien moteur est appelé aujourd'hui ; `store()` reste à arbitrer (commandes admin/cash éventuelles, retours). Décision humaine nécessaire (flux multiples).

## C. Primitive d'initialisation existante

Pas de méthode `start` dédiée : **`AutoAssignV2SearchOrchestrator::tick(order)`** initialise sous verrou (`search_started_at = search_window_started_at = now`, `search_status = searching`, compteur 0) puis tente immédiatement. Idempotent : un second appel trouve `search_started_at` non NULL et ne réinitialise rien (créneau déjà tenté → `not_due`).

## D. Ancien moteur — effets à conserver ou remplacer

`OrderTrait::autoAssignOrder()` : sélection legacy (ville, distance `app_settings.distance`, `<= 2` commandes, véhicule) ; `fill()` `auto_assign = 1`, `cancelled_delivery_man_ids` (requête), `delivery_man_id`, `courier_assigned` ; **`saveOrderHistory('courier_assigned')`** ; sans candidat → `create`, `auto_assign = 0`, Driver NULL. `saveOrderHistory('courier_assigned')` produit : `OrderHistory` (+ `sleep(1)`), `assign_datetime = now()`, e-mail client (si réglage), SMS Driver (Twilio si activé), notification DB (`OrderNotification`) et **push OneSignal** (`CommonNotification`) au client et au Driver (« Votre gain : X »). → Un remplacement isolé par V2 est possible, **mais** V2 (3H) n'émet aucun de ces effets : historique, `assign_datetime`, push Driver/client, SMS, e-mail devront être réintroduits explicitement (sans la logique de sélection legacy).

## E/F. Notification Driver

- Système : OneSignal (`laravel-notification-channels/onesignal`, `CommonNotification::toOneSignal`, envoi si `users.player_id` non NULL, synchrone). Payload : sujet, corps (« commande #id assignée » + gain), `data.id` = id commande, `data.type` = `courier_assigned`, `data.delivery_man_commission`. Pas de TTL, pas d'ouverture d'écran dédiée. Android et iOS : même SDK `onesignal_flutter ^5.3.0` ; `player_id` enregistré au login/inscription.
- Flutter (`Common.dart`) : premier plan → affichage + **sonnerie 60 s** si `type` contient `courier_assigned`/`courier_transfer` (Driver) ; arrière-plan / app fermée → notification système affichée par OneSignal ; tap → `data.id` numérique (pas de préfixe `ORDER_`) → Driver : `DeliveryDashBoard`. Aucun popup de proposition.
- Échec push : notification synchrone dans la requête ; l'affectation DB est déjà écrite (non transactionnelle) et reste valide.

## G/H. UI Driver et acceptation

- UI : `DeliveryDashBoard`, onglet « assignées » (liste `order-list?status=courier_assigned`, filtrée sur le Driver authentifié) ; ✓ → `updateOrder(status = active)` → `POST order-update/{id}` ; ✕ → `POST order-auto-assign` (raccord V2 3L). Gain affiché : `DriverGain(amount: data.deliveryManCommission)` ; total client caché, pas de cash (FROZEN). **Aucun minuteur visuel** (seulement la sonnerie de 60 s), rafraîchissement par retour au premier plan / actions.
- Acceptation actuelle : `OrderController::update()` → `$order->fill($request->all())->update()` (`OrderRequest::authorize()` = `true`) puis `saveOrderHistory('active')` (historique + notifications admin/client). Aucun contrôle d'identité, d'état, d'expiration ni verrou ; n'importe quel utilisateur authentifié peut passer n'importe quelle commande en `active`.

| Effet | Ancienne acceptation | 3I | Verdict |
|---|---|---|---|
| `status = active` | oui (fill) | oui (sous verrou) | remplacé par 3I |
| Identité Driver / état / délai 60 s | non | oui | remplacé par 3I |
| Autres champs de la requête (fill) | oui | non | incompatible (à ne pas conserver) |
| `saveOrderHistory('active')` (historique + push admin/client) | oui | non | **à conserver** au raccord |
| Wallet (completed/cancelled seulement) | non concerné | non | sans objet |

## I. Refus (après 3L)

Raccord confirmé : `autoAssignCancelOrder()` → `AutoAssignV2Runtime::isV2Order()` → `onDriverRefusal()` (3J + `tick(true)`) ; legacy inchangé. Effets historiques non reproduits côté V2 : `saveOrderHistory('courier_auto_assign_cancelled')` et le push de la nouvelle affectation.

## J/K. Délai côté Driver / push tardif

Aucun minuteur visuel ; le backend (3I : 60 s + marge 1 s) reste l'autorité. À afficher plus tard : temps restant calculé depuis `assignment_proposed_at` fourni par l'API (indicatif). Si l'acceptation retourne `expired` / `not_pending` / `wrong_driver` : message « proposition expirée / plus disponible » et rafraîchissement de la liste, sans jamais forcer l'état côté app.

## L/M/N/O. Client

- Driver trouvé : push OneSignal `courier_assigned` au client (legacy) + rafraîchissement manuel ; aucun polling du statut (`OrderTrackingScreen` ne relit que la position Driver toutes les 5 s ; le minuteur de `OrderDetailScreen` est un compte à rebours d'1 h sans lien).
- Pause : `search_status` est caché (`$hidden`). Option : exposer un champ dérivé minimal (ex. `search_state` `searching`/`paused`) dans `OrderDetailResource` pour les seules commandes V2, avec push ou rafraîchissement de l'écran détail.
- Continuer : primitive existante **`AutoAssignV2SearchOrchestrator::continueSearch(order)`** (paused → searching, nouvelle fenêtre, tick immédiat) ; aucun endpoint.
- Ne pas continuer (impacts seulement) : `orders.status` (annulation), paiement / wallet / remboursement (chantier séparé), historique, notification éventuelle, `search_status`, aucune proposition en cours (pause seulement en `create`), exclusions conservées.

## P. Échec push

Si 3H propose à A et que le push échoue : A reste `courier_assigned` ; l'expiration 3I/3J libère après 61 s ; 3L retente aussitôt → résilient sans action. Annuler immédiatement sur échec push : réaffectation plus rapide, mais un échec d'envoi n'est pas toujours détectable (un push accepté par OneSignal peut ne jamais arriver) et risque de faux négatifs. Laisser l'expiration agir : comportement unique et prouvé, au prix d'au plus ~61 s perdues. Décision humaine.

## Q. Sécurité

Conventions V2 : groupe `auth:sanctum` + `assign_user_role`, identité depuis `$request->user()`, validation explicite (`Validator`), affectation explicite. IDOR legacy pertinents : `order-update/{id}` (tout champ, toute commande), `order-detail` (tout id), `order-list` (`client_id`/`delivery_man_id` lus dans la requête), `order-status/{id}`, `order-auto-assign` legacy, `update-user-status` (id de la requête). Tout futur endpoint V2 (acceptation, continuer) : identité par token, contrôle Driver proposé / client propriétaire, aucun id d'utilisateur dans le corps.

## R. Découpage proposé

3M — Acceptation V2 raccordée (backend) ; 3N — Démarrage V2 aux points de paiement confirmé, derrière un interrupteur désactivé par défaut + effets de proposition (historique, `assign_datetime`, push Driver/client) ; 3O — UI Driver (proposition, minuteur indicatif, gestion `expired`) ; 3P — Client (recherche / pause / continuer).

**Prochaine phase recommandée : 3M — Acceptation V2 raccordée à `order-update`** : branche V2 isolée (comme le refus 3L) : si la commande est V2 et que la requête demande `status = active`, `acceptProposal()` (3I) avec le Driver authentifié ; effets conservés : `saveOrderHistory('active')` ; réponses claires pour `expired`/`not_pending`/`wrong_driver` ; commandes non V2 : `update()` inchangé.
- GAIN : la paire d'actions Driver (refuser / accepter) est entièrement protégée côté serveur pour les commandes V2.
- LIMITE : aucune commande V2 n'est encore créée en runtime (démarrage non raccordé), pas de push de proposition, pas d'UI dédiée.
- DRIVER VOIT : rien de nouveau (même bouton ✓, même endpoint).
- CLIENT VOIT : rien de nouveau (notification « active » conservée).
- PEUT EMPÊCHER DE NOUVELLES COMMANDES : NON (branche limitée aux commandes V2, inexistantes en runtime).
- RISQUE ANCIEN AUTO-ASSIGN : nul si la branche est strictement limitée à `isV2Order()` (même critère que 3L).
- ROLLBACK : retrait de la branche (quelques lignes), aucune donnée ni migration.

## Décisions humaines nécessaires avant 3M

1. Conserver `saveOrderHistory('active')` (historique + notifications admin/client) lors d'une acceptation V2 ?
2. Comportement des autres champs envoyés avec `status = active` pour une commande V2 (ignorés — recommandé — ou refus de la requête).
3. Codes HTTP / messages pour `expired`, `not_pending`, `wrong_driver`, `driver_account_invalid` (compatibles avec le `toast(value.message)` actuel de Flutter).

---

# AUTO-ASSIGN V2 — PHASE 3M — ACCEPTATION V2 SÉCURISÉE

Date : 2026-10-01. Statut : **3M — HUMAN VALIDATED / FROZEN** (revue humaine ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Aucune production, migration, Flutter, nouveau push, cron ni queue. 3G–3L et AutoCancel inchangés (SHA identiques).

## 1. Flutter (lecture seule, non modifié)

Bouton ✓ (`DeliveryDashBoard`) → `updateOrder(orderStatus: 'active')` → multipart `POST order-update/{id}`, corps `status=active` (rien d'autre). `sendMultiPartRequest()` **ignore le code HTTP** : tout corps JSON va dans `onSuccess` (no-op, pas de toast) ; corps non JSON → toast « Failed to decode response ». Après l'appel, toujours : bascule d'onglet + `getOrderListApiCall()`. → Un contrat **JSON** 200 / 409 / 403 est compatible (aucune casse), mais le Driver ne voit **aucun message d'échec** (dette Flutter, à traiter en phase UI).

## 2. Implémentation

- **`app/Services/AutoAssignV2AcceptanceHook.php`** (nouveau) : `accept(order, driver)` → `acceptProposal()` (3I) ; si `accepted` uniquement → `saveOrderHistory('active')` (historique + notifications admin/client existantes), en *best effort* (une erreur d'historique/notification est journalisée, l'acceptation commitée n'est jamais présentée comme un échec) ; mappage HTTP. Aucune logique d'expiration/libération.
- **`OrderController::update()`** : en tête, si requête API **et** `status === 'active'` **et** `AutoAssignV2Runtime::isV2Order($order)` (critère 3L réutilisé : `search_started_at` ou `assignment_proposed_at` non NULL) → hook avec `$request->user()` ; **aucun `fill($request->all())`**, aucun autre champ appliqué. Sinon (commande historique, ou autre statut sur une commande V2 : `courier_arrived`, `courier_picked_up`…) → ancien chemin strictement inchangé.
- Contrat HTTP (JSON `{"message", "result"}`) : `accepted` → **200** ; `expired` / `not_pending` / `not_v2_proposal` → **409** (« This delivery proposal is no longer available. ») ; `wrong_driver` / `driver_account_invalid` → **403** (`permission_denied_for_account`).
- `saveOrderHistory('active')` vérifié compatible V2 : recharge la commande sans l'écrire (pas de `assign_datetime`), crée une `OrderHistory`, e-mail client selon réglage, `OrderNotification` (DB) + `CommonNotification` (OneSignal si `player_id`) pour admin et client. Dépendance découverte : il lit `auth()->user()` (toujours présent en HTTP réel).
- Retouche des tests FROZEN : ajout de `AutoAssignV2AcceptanceHook.php` à la liste d'exclusion des scans « runtime caller » de 4 suites (comme 3K/3L). Le test 3L des points d'entrée passe sans changement (le contrôleur ne référence que des classes V2 « runtime »).

## 3. Tests — `tests/Feature/AutoAssignV2AcceptanceHookTest.php` (16 tests, 95 assertions, 16 PASS)

Requêtes HTTP réelles (tokens Sanctum, multipart). Commandes sans client dans les processus enfants (aucun e-mail possible) ; mailer `array` dans le processus de test.

| Cas | Résultat |
|---|---|
| Acceptation valide → 200 `accepted`, `active` ; `delivery_man_id`, `assignment_proposed_at`, `search_*`, `assign_datetime`, montants, client, exclusions, `last_assigned_at` inchangés ; **1** historique `active`, 0 `courier_assigned` ajouté ; notification client 1 fois, admin 1 fois | PASS |
| Borne S + 61,000 s → acceptée | PASS |
| Champs parasites (`delivery_man_id`, `total_amount`, commissions, `client_id`, `payment_status`, `reason`, `auto_assign`, `cancelled_delivery_man_ids`, `search_status`, `assignment_proposed_at`) → ignorés, succès ou échec | PASS |
| Mauvais Driver → 403 `wrong_driver`, ligne identique, 0 historique, 0 notification | PASS |
| Compte désactivé → 403 `driver_account_invalid` (le middleware `assign_user_role` ne bloque pas), rien écrit | PASS |
| Expirée (S + 61,001 s) → 409 `expired`, reste `courier_assigned`, 0 historique ; puis passage 3L normal → exclusion `expired` + Driver B | PASS |
| Double tap → 200 puis 409 `not_pending`, 1 historique, 1 notification | PASS |
| Commande V2 sans `assignment_proposed_at` → 409 `not_v2_proposal` | PASS |
| **Legacy** `courier_assigned` → ancien chemin (200, réponse `message` seule, `fill()` appliqué y compris par un autre Driver — IDOR historique **non corrigé**, documenté), historique `active` | PASS |
| Autre statut sur commande V2 (`courier_arrived`) → ancien chemin | PASS |
| Concurrence réelle (processus enfant = vrai hook/runtime, trigger `SLEEP`, chevauchement prouvé) : double accept A/A → 1 transition, 1 historique, 1 notification ; accept A vs B → jamais B ; refus commité puis accept tardif → refusé, exclusion `refused` ; accept commité puis refus tardif → `not_pending`, reste `active`, 0 exclusion ; expiration runtime vs accept tardif → jamais accepté, exclusion `expired` | PASS |

**Mutations (code restauré, SHA vérifiés)** : branche V2 retirée → 4 échecs ; historique écrit quel que soit le résultat → 4 échecs ; tout statut routé vers 3I → échec.

**Non-régression V2** : Runtime 26/26, AutocancelSafety 10/10, SearchOrchestrator 53/53, AuthoritativeExclusions 11/11, Release 49/49, Acceptance 67/67, Proposal 51/51, Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 542 tests, 1649 assertions, 542 PASS.** DB identique (orders, users, histories, notifications, exclusions, tokens, rôles), 0 trigger.

**Nettoyage de pollution de test** : le middleware `assign_user_role` attribue un rôle Spatie aux utilisateurs de fixture lors des requêtes HTTP commitées (3L/3M) ; 135 lignes `model_has_roles` orphelines (ids 4877-10115, utilisateurs de test supprimés) ont été retirées de `veloxi_local_test` ; les `tearDown` 3L/3M suppriment désormais ces rôles (vérifié : DB identique rôles compris).

## 4. Dettes / limites

- IDOR historique de `order-update` (toute commande non V2, tout champ) : **non corrigé** (hors périmètre, chantier sécurité).
- Flutter n'affiche aucun message d'échec d'acceptation (code HTTP ignoré) : UI Driver à prévoir.
- `saveOrderHistory()` dépend de `auth()->user()` : un appel futur hors requête authentifiée (ex. job) devra fournir l'utilisateur.
- Le démarrage V2 n'est toujours pas raccordé ; pas de push de proposition V2.

---

# AUTO-ASSIGN V2 — PHASE 3N-A — STOP AVANT IMPLÉMENTATION (HISTORIQUE — SUPERSEDED)

> **Historique.** Ce STOP a été levé par les décisions humaines du 2026-10-02 ; 3N-A a ensuite été **implémentée** puis **HUMAN VALIDATED / FROZEN** (section « PHASE 3N-A — START V2 WALLET + EFFETS DE PROPOSITION » ci-dessous). Les mentions « aucun code » et « décisions 1 à 6 » ci-dessous ne décrivent plus l'état actuel.

Date : 2026-10-02. **STOP déclenché** (conditions de la consigne). **Aucun code, config, migration ni DB modifié** ; seule la documentation est mise à jour. 3M clôturée HUMAN VALIDATED / FROZEN (CURRENT_REPORT + TECHNICAL_AUDITS).

## 1. Cartographie confirmée

| Chemin | Où passe `create` | Ancien moteur |
|---|---|---|
| A. Wallet | `order-save` (`store()`) : Flutter envoie `status=create`, `payment_type` vide → `create` **avant paiement** ; puis `payment-save` : solde vérifié et `payment_status='paid'` posé **par le serveur**, `create` réécrit | `store()` L255 **avant paiement**, puis `paymentSave()` L130 |
| B. Online (Stripe côté Flutter) | `order-save` : `payment_type=online` → `pending` ; `payment-save` avec `is_online=true` + `payment_status='paid'` **fourni par le client** (`$data = $request->all()`, aucune vérification Stripe serveur) | `paymentSave()` L130 |
| C. PayTR | route **publique** `paytr-callback` : `merchant_oid` + `status=success` du corps, **sans signature** (P8B B2) → `payments`/`pay_t_r_payments` payés, `orders.status='create'` **sans condition**, crédit wallet du client | `callback()` L404 |
| D. Admin web / import | `store()` non API (statut du formulaire) | `store()` L255 |
| E. Retour | `store()` avec `cancelorderreturn=1` (commande liée, originale annulée) | `store()` L255 |
| Refus legacy | `autoAssignCancelOrder()` | L280 (V2 déjà isolé en 3L) |

Données locales : `payments` = wallet/paid ×65, cash/paid ×3 ; aucune passerelle configurée (`payment_gateways` vide), aucune ligne PayTR.

## 2. Raisons du STOP

1. **« Payé / prêt » non autoritaire hors wallet.** Le flux distingue bien « `create` avant paiement » de « après `payment-save` » (ligne `payments` payée), mais seul le **wallet** a un état payé posé par le serveur. En **online**, `payment_status='paid'` est déclaré par le client (aucune vérification serveur du paiement Stripe) ; en **PayTR**, le callback est falsifiable (B2). Démarrer V2 sur ces signaux reviendrait à chercher un Driver pour une commande potentiellement impayée.
2. **Sémantiques incompatibles `paymentSave()` / callback PayTR.** Le callback n'est **pas idempotent** : un rejeu force `orders.status='create'` **quel que soit l'état** (y compris `courier_assigned` / `active`) et recrédite le wallet. Raccordé à V2, un rejeu pourrait remettre en recherche une commande déjà proposée/acceptée (nouvelle proposition, état incohérent). Il est de plus non authentifié.
3. **Helper d'effets inutilisable hors requête authentifiée.** `saveOrderHistory()` lit `auth()->user()->user_type` sans condition (L808) : il **plante** dans le runner CLI (3L) et dans le callback PayTR non authentifié (bug legacy existant : l'ancien callback écrit l'affectation puis plante dans l'historique). Les effets de proposition V2 (créées surtout par le runner et les événements) ne peuvent donc pas réutiliser ce helper sans le modifier ou sans usurper un utilisateur authentifié.
4. **Wallet : l'ancien moteur assigne avant paiement dans `store()`.** Tant que `store()` reste sur l'ancien moteur (consigne : ne pas le raccorder sans preuve), une commande wallet est assignée par V1 dès `order-save` ; au `payment-save`, la commande est `create` avec un `delivery_man_id` déjà posé → non recherchable par V2. Flag ON ⇒ V1 et V2 se mélangent sur le chemin wallet.
5. **Effets « une fois par proposition » pour toutes les propositions** : la plupart des propositions V2 naissent dans le runner/les événements (`AutoAssignV2Runtime`, 3L FROZEN). Les accrocher sans modifier 3K/3L exige un décorateur de l'orchestrateur injecté par le conteneur (binding `AutoAssignV2Runtime` → orchestrateur à effets) — faisable sans toucher les fichiers FROZEN, mais c'est un choix d'architecture à valider.

## 3. Analyse préparée (non implémentée)

- **Ready for search (proposition)** : `orders.status='create'` ET `delivery_man_id` NULL ET non supprimée ET `bid_type ≠ 1` ET pickup + `city_id` valides ET ligne `payments` de la commande avec `payment_status='paid'` **dont l'origine est serveur** (aujourd'hui : wallet uniquement).
- **Start** : `AutoAssignV2SearchOrchestrator::tick(order)` (initialisation idempotente sous verrou, déjà prouvée) derrière `config('auto_assign_v2.enabled')` (env `AUTO_ASSIGN_V2_ENABLED`, défaut `false`), sans réutiliser `app_settings.auto_assign` (rollback V1/V2 indépendant).
- **Effets de proposition** (répartition de `saveOrderHistory('courier_assigned')`) : A. propres à V2 : `OrderHistory courier_assigned`, notification DB + OneSignal au Driver proposé (avec `delivery_man_commission`, sans `total_amount` ni cash) et au client ; D. à conserver mais isoler : `assign_datetime` (affichage admin), e-mail client et SMS Driver (décision produit) ; B/C. legacy uniquement : sélection, `auto_assign`, `cancelled_delivery_man_ids` (non touchés par le helper `courier_assigned`, ils viennent de `autoAssignOrder()`).
- **Idempotence sans migration** : clé `(order_id, assignment_proposed_at, delivery_man_id)` inscrite dans `order_histories.history_data` de l'historique `courier_assigned`, vérifiée et écrite sous verrou de la ligne commande ; notifications envoyées après commit de cette « réservation ».
- **Échec push** : la proposition 3H reste autoritaire ; expiration 3I/3J + retry 3L déjà prouvés.

## 4. Options et décisions humaines nécessaires

1. **Sources de démarrage V2 au lancement** : wallet seul (seul état payé posé par le serveur) ; online Stripe seulement après vérification serveur du paiement (chantier P8) ; PayTR exclu tant que B2 (signature) et l'idempotence du callback ne sont pas corrigés — à confirmer.
2. **`store()` avec flag ON** : laisser V1 assigner les commandes wallet avant paiement (mélange V1/V2), ou, flag ON uniquement, ne plus appeler l'ancien moteur dans `store()` pour les commandes API wallet en attente de `payment-save` (raccord ciblé de `store()`).
3. **Effets de proposition** : nouveau service V2 isolé (sans `saveOrderHistory`, aucune modification du helper legacy) **recommandé**, ou correction du helper (`auth()->user()` optionnel) qui touche tout le legacy.
4. **E-mail client / SMS Driver** à la proposition V2 : conservés (comme V1) ou non.
5. **Accrochage des effets** : décorateur de l'orchestrateur lié dans le conteneur (aucun fichier FROZEN modifié) — à valider.
6. **Idempotence** : clé dans `order_histories.history_data` sous verrou commande (sans migration) — à valider.

## 5. État

- Code métier modifié : **NON**. Production : **NON**. Flutter : **NON**. Push/e-mail/SMS envoyés : **NON**.
- ~~3N-A — STOP (non implémentée)~~ — état historique, superseded.
- **Mise à jour 2026-10-02** : décisions humaines reçues (périmètre réduit : wallet seul, service d'effets isolé, décorateur, clé dans `order_histories`, sans e-mail ni SMS). Voir la section « PHASE 3N-A — START V2 WALLET + EFFETS DE PROPOSITION » ci-dessous.

---

# AUTO-ASSIGN V2 — PHASE 3N-A — START V2 WALLET + EFFETS DE PROPOSITION (périmètre réduit)

Date : 2026-10-02. Statut : **3N-A — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-02 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Fichiers figés : `AutoAssignV2ProposalEffects` `ad4ed4a8…`, `AutoAssignV2EffectsOrchestrator` `30c97745…`, `AutoAssignV2WalletStart` `1eb014b5…`, `AutoAssignV2Bindings` `5969f115…`, `AutoAssignV2Feature` `91347bf9…`, `AutoAssignV2ProposalNotifier` `5dd0403f…`, `config/auto_assign_v2.php` `3623f88b…`. Implémentée le même jour (statut initial IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION). Local uniquement : aucune production, migration, queue, cron, Flutter, ni push/SMS/e-mail réel. Aucun paiement réel. Les fichiers FROZEN sont inchangés : moteur `389c431b…`, orchestrateur `730e1a75…`, runtime `e4b73abf…`, AutoCancel `da5a933e…`, `DriverAvailabilityController` `fe2c961f…`, AcceptanceHook non modifié en 3N-A (SHA `2eaa8fd5…`).

## 1. Implémentation

- **Flag** `config/auto_assign_v2.php` : `enabled` vient de `AUTO_ASSIGN_V2_ENABLED` (défaut **false**). Il est lu par `AutoAssignV2Feature::enabled()`. Avec le flag OFF, toutes les nouvelles méthodes sont inertes et le comportement legacy est strict.
- **`AutoAssignV2WalletStart`** :
  - `holdsWalletOrderAtOrderSave()` — flag ON, appel API, `create`, `payment_type` vide (wallet de l'app actuelle), ni retour, ni bidding, ni `parent_order_id` : `store()` n'appelle **pas** `autoAssignOrder()`, et V2 ne démarre pas.
  - `handlesWalletPayment()` — flag ON et ligne `payments` de la commande en `wallet` / `paid`. Ce statut est posé **par le serveur** après sa propre vérification du solde, avec le débit dans la même transaction.
  - `startAfterWalletPayment()` :
    - verrou de la commande ;
    - si `search_started_at` est déjà posé, aucun reset ni redémarrage ;
    - l'historique `create` (parité legacy) n'est écrit qu'à la 1re confirmation ;
    - puis `tick()` immédiat via l'orchestrateur à effets.
- **`OrderController::store()`** : seul l'appel legacy est conditionné par `!$heldForV2`. Admin, retours, bidding et autres flux sont inchangés.
- **`API\PaymentController::paymentSave()`** : flag ON + wallet payé + éligible V2 → start V2 ; sinon, branche legacy inchangée. `callback()` (PayTR) et le chemin online ne sont **pas** touchés.
- **`AutoAssignV2ProposalEffects`** — n'utilise pas `saveOrderHistory()`.
  - Transaction :
    1. verrou de la commande ;
    2. relecture de la proposition (`courier_assigned`, Driver, `assignment_proposed_at`, `search_started_at`) ;
    3. contrôle du ledger par lecture verrouillante : `order_histories.history_data.v2_proposal_key = "order_id|assignment_proposed_at|delivery_man_id"` ;
    4. écriture de l'historique `courier_assigned` et de `assign_datetime`.
  - Après commit : notification DB + OneSignal au **Driver**, avec la charge utile `id`, `type=courier_assigned`, `delivery_man_commission` (jamais `total_amount`, jamais cash). Puis notification au **client**.
  - Pas d'e-mail ni de SMS.
  - Un échec de notification est journalisé (`Auto-Assign V2 proposal notification failed`) et n'annule jamais la proposition.
- **`AutoAssignV2ProposalNotifier`** : envoi `OrderNotification` + `CommonNotification`, remplaçable en test.
- **`AutoAssignV2EffectsOrchestrator`** — décorateur qui étend l'orchestrateur 3K FROZEN, sans modifier de règle :
  - `tick()` → effets si le résultat est `Proposed` ;
  - `continueSearch()` → effets idempotents si le résultat est `Resumed`.
- **`AutoAssignV2Bindings`** (dans `AppServiceProvider::register()`) — le conteneur résout `AutoAssignV2Runtime` :
  - flag ON : runtime avec l'orchestrateur à effets ;
  - flag OFF : runtime FROZEN d'origine.

## 2. Inventaire des points d'appel runtime (tous couverts)

| Point d'appel | Chemin | Effets |
|---|---|---|
| Start wallet | `paymentSave()` → `WalletStart` → `EffectsOrchestrator::tick` | oui |
| Runner (scan, expiration + retry) | `AutoAssignV2RunCommand::handle(AutoAssignV2Runtime)` → conteneur | oui |
| Refus immédiat + retry | `OrderController` → `app(AutoAssignV2Runtime::class)->onDriverRefusal` | oui |
| Driver OFF→ON | `DriverAvailabilityController` → `app(AutoAssignV2Runtime::class)->onDriverBecameAvailable` | oui |
| Continue futur | `EffectsOrchestrator::continueSearch` (aucun appelant aujourd'hui) | oui |

Un test de scan source vérifie qu'aucun fichier hors de la famille V2 n'instancie lui-même (`new`) le runtime ou un orchestrateur.

## 3. Tests — `tests/Feature/AutoAssignV2WalletStartTest.php` (21 tests, 149 assertions, 21 PASS)

- **Flag OFF :**
  - wallet `order-save` → V1 assigne comme avant ;
  - wallet `payment-save` → legacy ;
  - runtime du conteneur = orchestrateur FROZEN (aucun effet).
- **Flag ON :**
  - wallet `order-save` → ni V1 ni V2 ;
  - confirmation wallet → V2 démarre, une proposition, **1** historique (clé exacte), **1** notification Driver (sans `total_amount` ni cash), **1** client, `assign_datetime` posé ;
  - solde insuffisant (400) → aucun start ;
  - confirmation répétée (avec Driver, ou sans Driver en recherche) → aucun reset, aucun 2e historique `create`, aucun doublon.
- **Événements :**
  - Driver OFF→ON → proposition avec effets ×1 ;
  - A refuse (HTTP) → B proposé et notifié une fois, A non notifié pour B, 2 clés distinctes ;
  - retraitement de la même proposition, et passage du runner → 0 doublon.
- **Résilience** : échec du notifier → la proposition reste, l'erreur est journalisée, puis expiration (A `expired`) et retry du runner → B notifié ×1.
- **Non raccordés :**
  - online `paid` (déclaré par le client) → legacy, `handlesWalletPayment()=false` ;
  - callback PayTR → legacy ;
  - retour → V1 inchangé.
- **Concurrence réelle** — processus PHP enfant + trigger `SLEEP` sur l'UPDATE de la commande, recouvrement prouvé par `DONE_AT` :
  - double confirmation wallet ;
  - deux handlers d'effets ;
  - start vs Driver ON ;
  - start vs runner ;
  - refus/retry vs handler d'effets.
  - Dans tous les cas : 1 historique et 1 notification DB par proposition.
- **Mutations (11)** — tuées :
  - suppression du contrôle du ledger ;
  - suppression **des deux** verrous (commande + ledger) ;
  - décorateur sans émission ;
  - suppression du hold V1 ;
  - online accepté comme start ;
  - binding vers le runtime nu ;
  - flag ignoré ;
  - suppression du garde `search_started_at` ;
  - échec du notifier non isolé.
- **Mutations survivantes, attendues** : la suppression d'**un seul** des deux verrous (commande ou lecture verrouillante du ledger) survit, car chaque verrou suffit seul. C'est une double protection volontaire.
- **Non-régression** : 3M AcceptanceHook 16/16, 3L Runtime 26/26, AutocancelSafety 10/10, 3K SearchOrchestrator 53/53, AuthoritativeExclusions 11/11, 3J Release 49/49, 3I Acceptance 67/67, 3H Proposal 51/51, 3G Selection 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 563 tests, 1798 assertions, 563 PASS** (542 + 21 nouveaux). 0 trigger résiduel.
- **DB** : identique avant/après (orders, users, app_settings, order_histories, notifications, jobs, payments, wallets — dont le wallet admin réel —, wallet_histories, order_driver_exclusions, personal_access_tokens, model_has_roles, pay_t_r_payments).

## 4. Limites / à valider

- **Hold `order-save`** : le critère « `payment_type` vide » vise le wallet de l'app actuelle (cash commenté dans `PaymentModel.dart`). Une ancienne app qui enverrait du cash avec un `payment_type` vide serait aussi retenue, et ne démarrerait jamais V2 sans paiement wallet. **À valider.**
- **Double `payment-save` concurrent** :
  - le wallet peut être débité deux fois (dette P8B B4 existante, non corrigée) ;
  - l'historique `create` peut être dupliqué sous vraie concurrence, comme en legacy ;
  - V2 ne démarre qu'une fois (initialisation 3K sous verrou), avec une seule proposition et un seul effet.
- **Effets émis seulement si l'appel courant crée la proposition.** Un crash entre la proposition et les effets fait perdre la notification ; l'expiration (60 s) puis le retry la rattrapent.
- **Notification en échec** : journalisée, sans renvoi. Le ledger empêche tout doublon.
- **`CommonNotification`** préfixe l'id en `ORDER_<id>`, et le tap ouvre `OrderDetailScreen` (comportement existant).
- **Pas d'e-mail ni de SMS** à la proposition V2 (décision 3N-A).

## 5. Dettes de sécurité paiement (documentées, NON corrigées en 3N-A)

1. **Online** : `payment_status='paid'` est déclaré par le client dans `payment-save` (aucune vérification serveur Stripe). C'est pourquoi online ne démarre pas V2.
2. **PayTR** : le callback public n'a **pas de signature** (P8B B2), donc il est falsifiable.
3. **PayTR** : le callback **n'est pas idempotent**. Un rejeu force `status='create'` quel que soit l'état et recrédite le wallet.
4. **Legacy** : le callback et `saveOrderHistory()` dépendent d'un utilisateur authentifié (`auth()->user()->user_type`, L808). Ils plantent hors requête authentifiée.
5. **Wallet `payment-save`** : `client_id` vient de la requête (IDOR historique, non V2). Aucune correction n'est apportée ici.

---

# AUTO-ASSIGN V2 — PHASE 3N-B — LIVRAISON DE LA PROPOSITION AU DRIVER (AUDIT + TESTS)

Date : 2026-10-02. Statut : **3N-B — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-02 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Statut initial : AUDIT + TESTS LOCAUX TERMINÉS.

Aucun code métier, paiement, Flutter, FROZEN ni production n'a été modifié. Aucun vrai push, e-mail ni SMS n'a été envoyé : le canal OneSignal est remplacé par un enregistreur, avec un contrôle fail closed. Flutter a été audité en lecture seule dans `~/Developer/veloxi`, working tree actuel (`onesignal_flutter` 5.3.4).

## A. Payload Driver exact (prouvé par test)

Chaîne : `AutoAssignV2ProposalEffects::driverPayload()` → `AutoAssignV2ProposalNotifier` → `OrderNotification` (DB) + `CommonNotification` → `OneSignalChannel` (seulement si `player_id` non nul) → `routeNotificationForOneSignal()` = `users.player_id` du **Driver proposé**.

Corps REST OneSignal (commande 150, gain 7,50 €) — `app_id` ajouté par le client OneSignal :

```json
{
  "headings": {"en": "Order #150"},
  "contents": {"en": "New Order #150 has been assigned to you.\n\nVotre gain : 7.50€"},
  "data": {"id": "ORDER_150", "type": "courier_assigned", "delivery_man_commission": 7.5},
  "include_player_ids": ["<player_id du Driver proposé>"]
}
```

- **Notification DB du Driver** : `{id: 150, type, subject, message, delivery_man_commission: 7.5}`.
- **Absents** du payload Driver (testé) : `total_amount`, `admin_commission`, `cash`, « encaisser », `payment_type`, `client_id`, le prix client.
- **Gain** : `payments.delivery_man_commission`, figé dans `payment-save` (`calculateDeliveryManCommission`) **avant** le start V2. C'est la même valeur pour A et pour B.
- **Client** : push séparé, sur son propre `player_id`, avec le texte « Your Order #150 has been assigned to <Driver>. ». Son `delivery_man_commission` vaut `null`, sans « Votre gain ».
- **Driver sans `player_id`** : notification DB seule, pas de push.
- **Langue** : les textes sont en anglais même avec `DEFAULT_LANGUAGE=fr`, car `resources/lang/fr/message.php` contient les chaînes anglaises. Seul « Votre gain » est en français.

## B. Format de l'id (tracé exact)

1. `150` (entier, `driverPayload`).
2. `CommonNotification::__construct` : la commande existe, donc l'id devient `'ORDER_150'`. Ce changement ne touche que la copie locale du tableau ; la notification DB garde `150`.
3. OneSignal : `data.id = "ORDER_150"`.
4. Flutter `addClickListener` : `additionalData["id"]` vaut `"ORDER_150"`.
5. `contains('ORDER_')` est vrai, puis `replaceAll(RegExp(r'\D'), '')` donne `"150"`, puis `int.parse` donne `150`.
6. `OrderDetailScreen(orderId: 150)` appelle `GET order-detail?id=150`.

Le parsing Flutter est reproduit à l'identique dans le test.

## C. Handlers Flutter (`lib/main/utils/Common.dart`, `oneSignalSettings()`, appelé depuis `SplashScreen` L54)

- **Clic** (`addClickListener`, L425) : seul `data.id` est utilisé, **le type n'est pas lu**.
  - Non connecté → `LoginScreen`.
  - `CHAT_…` → chat.
  - `ORDER_…` → `OrderDetailScreen`.
  - Sinon → tableau de bord.
- **Premier plan** (`addForegroundWillDisplayListener`, L453) :
  - `preventDefault()` puis `display()`, donc la notification système est affichée ;
  - si `data.type` contient `courier_transfer` ou `courier_assigned` **et** que l'utilisateur est Driver → `playSoundForDuration()`.
  - Risque : `additionalData!` plante si `data` est absent. Ce n'est pas le cas pour V2.

## D. Premier plan (comportement actuel)

- Notification système affichée, et sonnerie `assets/ringtone/ringtone.mp3` **en boucle pendant 60 s**.
- Pas d'ouverture automatique, pas de changement d'onglet, pas de rafraîchissement automatique de la liste `DeliveryDashBoard` ni de l'accueil `DHomeFragment`.

## E. Arrière-plan

- La notification est affichée par l'OS (SDK OneSignal). Le listener de premier plan n'est pas appelé, donc **pas de sonnerie 60 s** : seul le son système par défaut est joué. Le backend ne fixe ni `android_channel_id` ni son, et `mOneSignalChannelId` est vide.
- Il faut taper la notification : `OrderDetailScreen(150)` est alors empilé sur l'écran courant, avec le bon id.

## F. App terminée

- **Ce que le code prouve** :
  - le listener de clic n'est enregistré que dans le splash (`oneSignalSettings()`) ;
  - le splash navigue **ensuite** avec `isNewTask: true` vers `DHomeFragment`, ce qui vide la pile.
- **Selon le SDK 5** (à confirmer sur appareil), le clic en attente est livré à l'enregistrement du listener. `OrderDetailScreen` serait alors poussé, puis **remplacé** par l'accueil. Le Driver arrive très probablement sur l'accueil, pas sur la commande.
- **Force quit** (règle OS, non prouvable par le code) :
  - Android « Forcer l'arrêt » : aucun push n'est livré avant la relance manuelle. Un balayage depuis les apps récentes n'est pas un arrêt forcé.
  - iOS : l'alerte reste affichée par le système.

## G. Notification périmée (A à T+70, B proposé)

- **Tap de A** : `OrderDetailScreen` charge `order-detail`. Cet endpoint n'a **aucun filtre de propriétaire** (IDOR legacy, non V2, non corrigé). A voit la commande en `courier_assigned` avec `delivery_man_id = B`, le détail de B, du client et du paiement.
- **Boutons dans `OrderDetailScreen`** : aucun ✓/✕ pour `courier_assigned`. Le bouton d'annulation Driver n'existe que pour `courier_transfer` et `active`. **A ne peut donc pas accepter depuis cet écran.**
- **Onglet « Assigned » de `DeliveryDashBoard`** :
  - le seul ✓ est là ;
  - après rafraîchissement, la liste serveur est filtrée sur `delivery_man_id` = utilisateur connecté, et la commande disparaît ;
  - avec une liste en mémoire périmée, ✓ envoie `order-update` → **3M répond 403 `wrong_driver`** (testé), et la proposition de B reste intacte ;
  - Flutter ignore le code HTTP : aucun message d'erreur, il change d'onglet et recharge la liste.

## H. A refuse → B (testé en HTTP)

- A n'a reçu que son propre push.
- B reçoit exactement 1 push, sur **son** `player_id`, avec `data.id = ORDER_<même commande>` et le gain 7,50 €.
- Aucune confusion de `player_id`, et le parsing Flutter ouvre la même commande.

## I. Sonnerie 60 s

| Question | Réponse |
|---|---|
| Où démarre-t-elle ? | `playSoundForDuration()`, uniquement dans le listener de premier plan. |
| Pourquoi 60 s ? | `Future.delayed(60 s)` est **codé en dur**. Ce n'est pas lu depuis `assignment_response_timeout_seconds`, et la durée court depuis la réception, pas depuis `assignment_proposed_at`. |
| Liée à `courier_assigned` ? | Oui, ainsi qu'à `courier_transfer`, et aussi pour V1. |
| S'arrête si le Driver accepte ? | Oui, au tap ✓ dans `DeliveryDashBoard` (L884, L1568). |
| S'arrête si le Driver refuse ? | **Non** (✕ n'appelle pas `stop()`). |
| S'arrête si la proposition expire côté serveur ? | **Non**. |
| Continue indépendamment du backend ? | **Oui**. Une 2e proposition reçue dans les 60 s peut aussi être coupée par le `stop()` de la 1re. |

L'autorité de l'expiration est le backend (3I) : un ✓ après expiration donne 409 `expired` (testé). La sonnerie ne décide de rien.

## J. OrderDetailScreen

- **Données chargées** : `GET order-detail?id=` renvoie `data.status`, `data.delivery_man_id` et `data.delivery_man_commission` (via le paiement).
- **Pas d'`assignment_proposed_at`** ni d'échéance (testé).
- **Ce que l'écran ne peut pas savoir** : si la proposition est encore valide, ou si elle a expiré.
- **Proposition destinée à un autre Driver** : l'écran pourrait le déduire en comparant `delivery_man_id` à l'utilisateur connecté, mais il ne le fait pas.
- **Aucun bouton ✓/✕** sur cet écran.

## K. Sécurité backend (tests HTTP réels)

- **✓ de A** :
  - B proposé → 403 `wrong_driver` ;
  - A expiré avant le passage du runner → 409 `expired` ;
  - B a accepté → 409 ;
  - commande revenue en recherche → 409.
- **✕ de A** :
  - B proposé → 403 `WrongDriver`, rien n'est écrit ;
  - B a accepté → 200 `not_pending`, rien n'est écrit ;
  - commande en recherche → `not_pending`, **aucun retry immédiat** (aucun tick).
- Dans tous les cas, la commande, les exclusions et les pushes restent inchangés. **Un refus périmé de A ne peut pas perturber B.**

## L. Échec du push

- Si OneSignal échoue :
  - la notification DB est écrite et l'historique existe ;
  - la proposition reste à A, puis expire ;
  - le retry propose B, qui reçoit 1 push ;
  - **aucun renvoi automatique à A** (décision conservée).

## M. Tests — `tests/Feature/AutoAssignV2DriverDeliveryTest.php` (11 tests, 89 assertions, 11 PASS)

- Les tests passent par le vrai notifier, les vraies notifications et le vrai routage de canal. Seul l'envoi HTTP OneSignal est remplacé (enregistreur, contrôle fail closed dans `setUp`).
- Couverture :
  - payload exact de A et `player_id` de A ;
  - format `ORDER_id` et parsing Flutter ;
  - push client séparé, sans gain ;
  - Driver sans `player_id` ;
  - A → B (payload, `player_id`, gain) ;
  - notification périmée : `order-detail`, liste « Assigned », ✓ en 403 ;
  - refus périmé avec B proposé, avec B accepté, et en recherche ;
  - acceptation expirée en 409 ;
  - échec OneSignal puis B ;
  - préfixe `ORDER_` sans fuite vers la notification DB.
- **Mutations (4, toutes tuées)** :
  - `total_amount` ajouté au payload Driver ;
  - payload Driver envoyé au client ;
  - mauvais destinataire ;
  - `wrong_driver` non signalé.
- **Non-régression** : 3N-A 21/21, 3M 16/16, 3L 26/26, AutocancelSafety 10/10, 3K 53/53, AuthoritativeExclusions 11/11, 3J 49/49, 3I 67/67, 3H 51/51, 3G 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 574 tests, 1887 assertions, 574 PASS** (563 + 11). DB identique avant/après (13 tables), 0 trigger. Incident de nettoyage corrigé : un premier run 3N-B laissait les notifications admin legacy (`saveOrderHistory` create/active → user 1) ; les 26 lignes orphelines (commandes de fixture supprimées) ont été effacées et le `tearDown` supprime désormais les notifications par id de commande ; checksum `notifications` revenu à la référence.

## N. Faut-il une UI dédiée avant lancement ?

**OUI.** Avec le Flutter actuel, accepter une proposition V2 demande ce parcours :

1. Push.
2. Tap.
3. `OrderDetailScreen` (sans ✓/✕).
4. Retour.
5. Accueil.
6. Compteur.
7. `DeliveryDashBoard`.
8. Onglet « Assigned ».
9. ✓ puis confirmation.

Le tout en moins de 60 s.

Les autres limites :
- au démarrage à froid, le Driver arrive sur l'accueil ;
- la sonnerie ne joue qu'au premier plan et n'est pas synchronisée avec le serveur ;
- aucun écran n'affiche l'échéance ;
- les erreurs 403/409 sont muettes.

Il faut donc un écran « Nouvelle livraison », ouvert directement au tap. Il afficherait :
- le gain ;
- la distance du pickup ;
- un compte à rebours calculé sur l'échéance **serveur** (`assignment_proposed_at` + délai, à exposer en lecture) ;
- les boutons Accepter et Refuser, qui appellent 3M et 3L ;
- les messages 403 et 409.

Non implémenté en 3N-B.

## Observations hors périmètre (documentées, non corrigées)

- **Clé REST OneSignal embarquée en clair** dans l'app Flutter (`lib/main/utils/Constants.dart`, `mOneSignalRestKey`). Elle sert à envoyer les pushes de chat depuis le client. N'importe qui peut l'extraire de l'APK et envoyer des pushes à tous les utilisateurs. **Chantier sécurité à planifier** (rotation de la clé + envoi côté serveur).
- **Push client prématuré** : « assigned to <Driver> » est envoyé dès la **proposition**, avant l'acceptation. Si A refuse ou expire, le client reçoit un 2e push nommant B. C'est une décision produit (texte « recherche en cours », ou client notifié seulement à l'acceptation).
- **`order-detail`** expose toute commande à tout utilisateur authentifié (IDOR legacy).

---

# AUTO-ASSIGN V2 — PHASE 3N-C — SPÉCIFICATION ÉCRAN DRIVER « NOUVELLE LIVRAISON » + PROPOSITION 120 s

Date : 2026-10-02. Statut : **3N-C — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-02 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Statut initial : SPÉCIFICATION.

Cette phase est une spécification. Aucun code de production, Flutter, FROZEN, paiement, migration ni donnée de production n'a été modifié. Le seul ajout est un test de contrat en lecture seule.

Décision produit autoritaire du 2026-10-02 : **une proposition V2 dure 120 s**. Le backend reste l'autorité de l'expiration. Un refus déclenche un retry immédiat ; une absence de réponse déclenche l'expiration à 120 s, puis le Driver suivant.

## 1. Durée : état actuel et plan 60 → 120 s

### Source backend actuelle (unique)

- La durée vient de `app_settings.assignment_response_timeout_seconds` :
  - casté en `integer` dans `AppSetting` ;
  - validé (entier ≥ 1, fail closed) par `AutoAssignEngineV2::resolveAssignmentResponseTimeoutSeconds()` ;
  - lu par `assignmentResponseTimeoutSeconds()`.
- **Aucune constante 60 dans le code métier.** La règle unique est `isExpiredAt()` (privée) :
  - expirée si `now > S + timeout + PROPOSED_AT_STORAGE_MARGIN_SECONDS` (1 s) ;
  - publique via `isProposalExpired()` ;
  - utilisée par `acceptProposal` (3I), `refuseProposal` / `expireProposal` (3J) et le `tick` 3K.
- Valeur locale : 60.
- Migration `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php` : `->default(60)`. Cette migration **n'est pas déployée en production** (cf. § Phase 3).

### Ce qui dépend des 60 s

| Zone | Élément | Nature |
|---|---|---|
| Donnée | `app_settings.assignment_response_timeout_seconds = 60` (local) | **source** |
| Migration Phase 1 (validée, non déployée en prod) | `default(60)` | valeur initiale au déploiement |
| 3I/3J/3K/3L (FROZEN) | lisent le réglage, **aucune valeur en dur** | aucun changement de code |
| `AutoAssignV2AcceptanceHook.php` (3M FROZEN) | docblock « 60 s window » | commentaire seulement |
| `AutoAssignV2AcceptanceResult.php` | docblock générique (`elapsed > assignment_response_timeout_seconds`) | aucun |
| Tests (9 fichiers) | posent eux-mêmes `assignment_response_timeout_seconds => 60` en `setUp` (Acceptance et Release testent aussi 0 et 120) | **restent valides** : ils testent le mécanisme avec leur propre valeur |
| Docs | ~26 mentions « 60 s » dans CURRENT_REPORT, 2 dans TECHNICAL_AUDITS (sections historiques) | note de décision à ajouter, sans réécrire l'historique |
| Flutter `lib/main/utils/Common.dart` L475-484 | `playSoundForDuration()` : `Future.delayed(Duration(seconds: 60))` | **en dur**, indépendant du backend |
| Flutter | aucun compte à rebours de proposition existant | — |

### Stratégie future 120 s (implémentation suivante)

1. **Une seule source** : la donnée `app_settings.assignment_response_timeout_seconds = 120`.
   - Recommandé : mini-réouverture contrôlée de la migration Phase 1, non encore déployée en production, pour passer `default(60)` à `default(120)` et obtenir 120 dès le premier déploiement.
   - En local : `UPDATE` de la ligne `app_settings`.
   - Alternative sans toucher la migration : garder `default(60)` et poser 120 par une étape de données au déploiement (risque d'oubli).
2. **Aucune modification** de `AutoAssignEngineV2` (3G–3J), de l'orchestrateur 3K ni du runtime 3L : tous lisent le réglage.
3. **Compensation DATETIME(0) conservée** (+1 s, `PROPOSED_AT_STORAGE_MARGIN_SECONDS`). Échéance = S + 121 s. C'est une compensation technique, pas une extension produit.
4. **Tests** : les tests FROZEN restent tels quels. Ajouter un test « valeur produit = 120 » (réglage et défaut de migration), en complément du test de contrat 3N-C ci-dessous, qui couvre déjà 60 et 120 contre la règle 3I.
5. **Flutter** : supprimer le 60 s en dur ; la sonnerie et le compteur sont bornés par l'échéance serveur (§ 7). **Aucun « 120 » dans Flutter.**
6. **Docs** : note de décision « 60 → 120 » ; le docblock 3M (« 60 s window ») est à corriger lors de la réouverture (commentaire seulement).

**Classes FROZEN à rouvrir : aucune classe de code.** Seuls la migration Phase 1 (`default`) et, en option, le commentaire 3M sont concernés.

### Conséquences mesurables

- **Fenêtre de recherche** : la fenêtre active de 15 min (`max_initial_search_duration_minutes`) compte le temps réel, attente des propositions comprise. Avec des Drivers qui ne répondent pas, on tente au plus environ 7 Drivers par fenêtre (contre environ 14 à 60 s), puis pause. **Les refus, eux, sont immédiats.**
- **Latence du runner (3L)** : l'expiration est constatée au passage suivant (2 passages à 30 s d'intervalle par exécution, cron non encore installé). B peut donc être proposé jusqu'à environ 30 s après S + 121 s.

## 2. Écran « Nouvelle livraison » (spécification, non implémenté)

```
┌─────────────────────────────┐
│     Nouvelle livraison      │
│         Votre gain          │
│           7,50 €            │
│  Distance retrait : 1,2 km  │
│            01:16            │
│        pour répondre        │
│  [ Refuser ]   [ Accepter ] │
└─────────────────────────────┘
```

- **Affiché** :
  - le gain Driver (`delivery_man_commission`) ;
  - la distance jusqu'au retrait (« — » si inconnue) ;
  - le temps restant (mm:ss) avec une barre de progression ;
  - les boutons Refuser et Accepter.
- **Interdit** : `total_amount`, prix payé par le client, `admin_commission`, cash, montant à encaisser, nom, téléphone et adresse exacte du client.
- **Option produit** (non incluse par défaut) : une indication de zone du retrait (ville ou quartier), si l'humain juge la distance insuffisante pour décider. Pas d'adresse de livraison ni de distance de livraison au stade de la proposition.

## 3. Temps restant : serveur autoritaire

- **Échéance** = `S + assignment_response_timeout_seconds + 1 s` (S = `assignment_proposed_at` stocké).
- **Prouvé par le test de contrat** : c'est exactement la frontière de `isProposalExpired()`.
  - valide **à** l'échéance, expirée 1 µs après ;
  - vrai à 60 comme à 120.
- **Exemples à 120 s** (S = 10:30:00, échéance 10:32:01) :
  - ouverture à 10:30:45 → **76 s** ;
  - ouverture à 10:31:50 → **11 s** ;
  - ouverture à 10:32:02 → `EXPIRED`.
- **Flutter ne crée jamais une fenêtre** : il affiche uniquement l'échéance reçue.
- **Sans modifier de classe FROZEN** : le futur service en lecture seule calcule `expires_at` à partir des valeurs publiques (`assignmentResponseTimeoutSeconds()` + `PROPOSED_AT_STORAGE_MARGIN_SECONDS`).
  - **À chaque appel**, il vérifie l'équivalence avec l'autorité : `isProposalExpired(order, expires_at) === false` et `isProposalExpired(order, expires_at + 1 µs) === true`.
  - En cas d'écart (fuseau, parsing), il échoue fermé et ne publie aucune échéance.
  - L'état (`PENDING` / `EXPIRED`) est **toujours** donné par `isProposalExpired(order, now)`.
- **Alternative** (réouverture 3I) : ajouter une méthode publique `proposalDeadline()` utilisée par `isExpiredAt()`. Ce n'est pas nécessaire.

## 4. Endpoint lecture seule Driver (contrat recommandé)

- **Route** : `GET /api/driver-proposal/{order}`.
- **Authentification** :
  - `auth:sanctum` (identité = token, jamais un `delivery_man_id` de la requête) ;
  - `user_type = delivery_man`, sinon 403 ;
  - aucune écriture, aucun verrou.
- **Décision**, dans cet ordre :

| État | Condition | HTTP | Corps |
|---|---|---|---|
| `NOT_V2` | commande legacy (`search_started_at` et `assignment_proposed_at` NULL) | 200 | `{state}` → Flutter garde le comportement V1 actuel |
| `NOT_PENDING` | commande absente, statut ≠ `courier_assigned`, aucun Driver, ou `assignment_proposed_at` NULL | 200 | `{state}` |
| `WRONG_DRIVER` | `delivery_man_id` ≠ utilisateur du token | 200 | `{state}` **seul** : aucune donnée de la commande ni du Driver courant |
| `EXPIRED` | `isProposalExpired(order, now)` (même si le runner n'est pas encore passé) | 200 | `{state}` |
| `PENDING` | sinon | 200 | voir ci-dessous |

- **Payload `PENDING`** :

```json
{
  "state": "pending",
  "order_id": 150,
  "delivery_man_commission": 7.5,
  "pickup_distance_km": 1.2,
  "expires_at": "2026-10-02T10:32:01.000Z",
  "server_now": "2026-10-02T10:30:45.123Z",
  "remaining_ms": 75877,
  "timeout_seconds": 120
}
```

- **Recommandation argumentée** : publier `expires_at` + `server_now` + `remaining_ms`. Flutter n'utilise **que** `remaining_ms`, mesuré sur une horloge monotone (`Stopwatch`) démarrée à la réception, moins RTT/2.
  - L'horloge du téléphone n'intervient pas (elle peut être fausse de plusieurs minutes).
  - La latence est absorbée de façon conservatrice : le compteur arrive à zéro légèrement avant l'échéance réelle, et le +1 s serveur protège le Driver.
  - `expires_at` et `server_now` servent au diagnostic et à la resynchronisation : rappeler l'endpoint au retour au premier plan, puis recalculer.
  - `timeout_seconds` sert seulement à la barre de progression.
  - Un `remaining_seconds` seul suffirait, mais il perd jusqu'à 1 s de précision et ne permet aucune vérification.

## 5. Distance

- **Définition** : position actuelle connue du Driver → point de retrait, à vol d'oiseau (Haversine). Ce n'est ni la distance facturée, ni la distance retrait → livraison.
- **Sources existantes** :
  - `users.latitude` / `longitude` / `last_location_update_at` (heartbeat 3F, gate GPS 3G) ;
  - `orders.pickup_point` (JSON avec lat/lng).
- **Recommandation : calcul backend**, avec `AutoAssignEngineV2::distanceKm()` (public, même formule que la sélection 3G).
  - Aucune API externe, aucune permission Flutter supplémentaire, valeur cohérente avec la sélection.
  - `pickup_distance_km = null` si la position est absente ou plus vieille que `gps_max_age_minutes`.
  - Le calcul côté Flutter dépendrait de la permission GPS au moment de l'ouverture et dupliquerait la formule.

## 6. Ouverture depuis le push

- **Premier plan** : `addForegroundWillDisplayListener` avec `type = courier_assigned` et un utilisateur Driver.
  1. Appel de l'endpoint.
  2. `PENDING` → ouvrir directement « Nouvelle livraison » (une seule instance par commande) et démarrer la sonnerie.
  3. `NOT_V2` → comportement actuel inchangé.
  4. Autre état → ne rien ouvrir, ne pas sonner.
- **Arrière-plan** : notification OS ; au tap, le listener de clic avec `type = courier_assigned` ouvre l'écran en état « chargement » (sans boutons), puis appelle l'endpoint.
  - `PENDING` → écran actif.
  - Sinon → « Cette proposition n'est plus disponible » (ou « a expiré »).
  - Aucune ouverture automatique sans interaction ; un *full-screen intent* Android serait une décision séparée.
- **Démarrage à froid** : le listener de clic ne doit plus naviguer immédiatement (aujourd'hui, la navigation `isNewTask` du splash écrase l'écran ouvert).
  1. Mémoriser le deep link en attente (`orderId`, `type`).
  2. Après l'initialisation, l'authentification et la navigation vers l'accueil, consommer ce deep link.
  3. Appeler l'endpoint, puis ouvrir l'écran si `PENDING`, sinon afficher le message.

## 7. Sonnerie

- **Actuelle** : `Common.dart` L476-484, `playSoundForDuration()`.
  - Joue `ringtone.mp3` en boucle pendant `Future.delayed(60 s)`.
  - Démarre dans le listener de premier plan pour `courier_assigned` et `courier_transfer`.
  - S'arrête seulement sur ✓ (`DeliveryDashBoard` L884 et L1568).
  - **À remplacer lors de l'implémentation, pas dans 3N-C.**
- **Futur comportement** :
  - la sonnerie appartient à l'écran ;
  - elle démarre uniquement sur `PENDING` affiché ;
  - sa durée maximale vaut le temps restant serveur (≤ 120 s), sans durée propre ;
  - arrêt immédiat sur : Accepter (dès le tap), Refuser, compteur à 0, `EXPIRED`, `NOT_PENDING`, `WRONG_DRIVER`, fermeture de l'écran, passage en arrière-plan ;
  - une vieille notification ne redémarre jamais la sonnerie (l'endpoint ne renvoie pas `PENDING`).
- **Legacy V1** (`NOT_V2`, flag OFF) : comportement actuel conservé tant que V1 existe.

## 8. Accepter (chemin 3M réutilisé)

- `POST /api/order-update/{id}` avec `{status: "active"}` → `OrderController::update` → `AutoAssignV2AcceptanceHook`.
- Aucune seconde logique d'acceptation.
- **UI** :
  - tap → les deux boutons sont désactivés (anti double tap) et un loader s'affiche ;
  - le résultat est lu dans `{message, result}` et le code HTTP (le `updateOrder` actuel l'ignore, donc il faut un appel dédié).
- **Mapping** :

| Réponse | Action UI |
|---|---|
| 200 `accepted` | stop timer + sonnerie, fermer, ouvrir `DeliveryDashBoard(selectedIndex: 2)` (onglet `active`) ou le détail de la commande, dont le Driver est désormais propriétaire |
| 403 `wrong_driver` ou `driver_account_invalid` | actions désactivées, « Cette proposition n'est plus disponible » |
| 409 `expired` | actions désactivées, « Cette proposition a expiré » |
| 409 `not_pending` ou `not_v2_proposal` | actions désactivées, « Cette proposition n'est plus disponible » |
| erreur réseau | réactiver les boutons tant que le compteur est > 0, avec le message « Réessayez » |

- Aucun succès optimiste.

## 9. Refuser (chemin 3L/3J réutilisé)

- `POST /api/order-auto-assign` avec `{id}` → branche V2 → `AutoAssignV2Runtime::onDriverRefusal(order, utilisateur du token)`.
- `cancelled_delivery_man_ids` est ignoré par V2.
- Exclusion immédiate puis `tick(order, true)` : **B est recherché tout de suite**, sans attendre les 110 s restantes (prouvé en 3L / 3N-A).
- **UI** : anti double tap ; 200 → arrêter la sonnerie et le timer, fermer ; 403 → « plus disponible », fermer.
- Un refus périmé ne touche jamais B (prouvé en 3N-B).

## 10. Expiration pendant que l'écran est ouvert

- À 0, le compteur désactive les boutons, coupe la sonnerie et affiche « Proposition expirée ». Aucune acceptation optimiste.
- **Il ne modifie pas la commande** : le runner constate l'expiration, libère et exclut A, puis cherche B (3I/3J/3K/3L).
- **Recommandation UX : option A.** Le message reste environ 3 s, avec un bouton « OK » pour fermer plus tôt, puis l'écran se ferme. Une fermeture instantanée laisserait croire à un plantage.

## 11. Client (constat, non modifié)

- **Actuel** : dès la **proposition**, 3N-A envoie au client « Your Order #N has been assigned to <Driver> » (push + notification DB). L'app client affiche le statut `courier_assigned` comme « Assigned » (`orderStatus()`) avec le détail du Driver (`OrderDetailScreen`, `deliveryManDetail`).
  - Si A refuse ou expire, le client reçoit un 2e message nommant B.
  - **Ce comportement est incorrect en V2** : `courier_assigned` n'est qu'une proposition temporaire.
- **Futur recommandé** :
  - aucun push client à la proposition ; le client voit « Recherche d'un livreur en cours » tant qu'aucun Driver n'a accepté ;
  - à l'acceptation (statut `active`), un message client existe déjà via `saveOrderHistory('active')` dans le hook 3M (« Delivery Person is on the way… ») ; il pourrait devenir « Votre livreur a accepté la livraison ».
- **Ce que cela demande** :
  - réouverture 3N-A FROZEN (`AutoAssignV2ProposalEffects` : retirer la notification client de la proposition) ;
  - adaptation de l'affichage client des commandes V2 en `courier_assigned` (API et/ou Flutter client) ;
  - une décision produit.

## 12. Vieille notification (futur)

- A tape son ancien push → endpoint → `WRONG_DRIVER` / `NOT_PENDING` / `EXPIRED`.
- Pas de boutons, pas de gain, aucune donnée de B, sonnerie coupée, message « Cette proposition n'est plus disponible ».
- **`order-detail` n'est jamais utilisé comme autorité** de validité d'une proposition.

## 13. IDOR `order-detail` (legacy, non corrigé)

- **Impact** : n'importe quel utilisateur authentifié lit n'importe quelle commande par son id.
  - client : nom, téléphone, adresses ;
  - Driver assigné ;
  - paiement, dont `total_amount` et `admin_commission`.
  - En V2, chaque Driver qui a reçu une proposition connaît l'id et peut relire la commande ensuite.
- **Le nouvel endpoint évite la fuite** sur le parcours proposition : pour un autre Driver, il renvoie `{state}` seul. L'écran n'appelle `order-detail` qu'après une acceptation `200`.
- **Recommandation** : corriger avant la production V2, dans un **chantier séparé** (filtre propriétaire : client, Driver assigné, admin). Non bloquant pour l'implémentation 3N-D.

## 14. Clé REST OneSignal dans Flutter (audit, non modifiée)

- **Constat** :
  - `lib/main/utils/Constants.dart` : `mOneSignalRestKey`, présente dans l'historique Git depuis le commit `v-8.5`, donc dans les builds publiés ;
  - usage unique : `NotificationService.sendPushNotifications()`, appelé par `ChatScreen` pour les pushes de chat envoyés directement depuis le téléphone.
- **Besoin pour le Driver V2** : aucun. Tous les pushes V2 (et ceux de commandes) partent **du serveur** (`CommonNotification` → `OneSignalChannel`).
- **Risque** : la clé s'extrait de l'APK/IPA et permet d'envoyer n'importe quel push à tous les utilisateurs de l'app, y compris un faux `courier_assigned` qui déclencherait l'écran et la sonnerie.
  - Avec l'endpoint autoritaire, un faux push ne donnerait jamais `PENDING`.
  - Mais le spam et le phishing restent possibles.
- **Recommandation : OUI**, avant la publication de la prochaine version mobile (celle qui contiendra l'écran V2) :
  1. déplacer l'envoi des pushes de chat côté serveur ;
  2. retirer la clé du code ;
  3. **la régénérer** dans OneSignal.
- Retirer la clé du code ne suffit pas : elle reste valide dans les anciens builds tant qu'elle n'est pas régénérée. La régénération coupe le push de chat des anciennes versions, ce qui demande une décision de calendrier.

## 15. Conséquence produit

- **Gain** : le Driver dispose de 2 minutes pour répondre.
- **Limite** : si A ne répond pas, la commande reste proposée à A jusqu'à environ 121 s, plus la latence du runner (≤ environ 30 s), avant de passer à B. Moins de Drivers silencieux sont tentés par fenêtre de 15 min. **Si A refuse, B est recherché immédiatement.**
- **Le Driver voit** : un compteur au plus proche de 02:00, synchronisé sur l'échéance serveur, qui ne revient jamais à 02:00.
- **Le client voit** (futur) : « Recherche d'un livreur en cours » jusqu'à l'acceptation.
- **Effet sur les autres commandes** : une proposition en attente immobilise **cette** commande, et une unité de capacité du Driver proposé (`max_active_orders`), jusqu'à l'acceptation, au refus ou à l'expiration. Le runner et les autres commandes continuent d'être traités dans les limites de capacité.

## 16. Test de contrat — `tests/Feature/AutoAssignV2ProposalDeadlineContractTest.php` (3 tests, 16 assertions, 3 PASS)

- Lecture seule : seul `app_settings` est modifié, puis restauré ; aucune commande n'est écrite.
- La formule d'échéance publiable coïncide avec la frontière 3I à 60 s et à 120 s.
- Le réglage est la source unique.
- Exemples 76 s, 11 s et `EXPIRED`.
- **Non-régression** : V2 complet **577/577** (1903 assertions = 574 + 3), DB identique avant/après (13 tables), réglage restauré à 60.

---

# AUTO-ASSIGN V2 — PHASE 3N-D — TIMEOUT 120 s + ENDPOINT `driver-proposal` (BACKEND LOCAL)

Date : 2026-10-02. Statut : **3N-D — HUMAN VALIDATED / FROZEN** (revue humaine 2026-10-02 ; archivée dans `VELOXI_TECHNICAL_AUDITS.md`). Statut initial : IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION.

Hors périmètre de cette phase : Flutter, production, push, paiement et notifications client. Aucune migration supplémentaire.

## 1. Timeout produit = 120 s

- **Source unique inchangée** : `app_settings.assignment_response_timeout_seconds`, lue et validée par le moteur. Aucune constante métier ajoutée, aucun 120 en dur dans le moteur.
- **Migration Phase 1** (`2026_09_26_194948_…`, jamais déployée en production) : `default(60)` → `default(120)`, sans migration supplémentaire.
  - Vérification SQL réelle sur une base temporaire (`veloxi_scratch_3nd`, créée puis supprimée) : `up()` donne `COLUMN_DEFAULT = 120` et la ligne existante reçoit 120 ; `down()` fonctionne.
- **DB locale de test** : `ALTER … SET DEFAULT 120` + `UPDATE … = 120`. Le défaut SQL réel lu dans `information_schema` vaut 120.
- **Moteur** : non modifié. Les SHA FROZEN sont identiques :

| Fichier | SHA |
|---|---|
| moteur | `389c431b…` |
| orchestrateur | `730e1a75…` |
| runtime | `e4b73abf…` |
| effets 3N-A | `ad4ed4a8…` |
| `OrderController` | `5f732bb9…` |
| `PaymentController` | `d9701f6c…` |
| AutoCancel | `da5a933e…` |

- **Compensation DATETIME(0)** : inchangée (+1 s). Échéance = S + 121 s.
- **Commentaire 3M** : « 60 s window » → « configured proposal response window » dans `AutoAssignV2AcceptanceHook.php`. Les tokens PHP sont identiques hors commentaires (comparaison `token_get_all`).

## 2. Endpoint `GET /api/driver-proposal/{order}` (lecture seule)

- **Middleware** : groupe existant `auth:sanctum` + `assign_user_role` (le groupe API applique `api`), avec `whereNumber('order')`.
- **Contrôleur** `API/DriverProposalController` :
  - Driver actif uniquement (`user_type = delivery_man`, `status = 1`), sinon 403 ; sans token, 401 ;
  - identité = `$request->user()` ; les `delivery_man_id` / `user_id` passés en query sont ignorés (testé).
- **Service** `AutoAssignV2DriverProposal` (famille V2) : une lecture committée de la ligne commande sert de snapshot, sans verrou ni écriture. Ordre de décision :

| État | Condition | Corps |
|---|---|---|
| `NOT_PENDING` | commande inconnue | `{"state":"NOT_PENDING"}` |
| `NOT_V2` | commande legacy (`isV2Order` faux) | `{"state":"NOT_V2"}` |
| `NOT_PENDING` | statut ≠ `courier_assigned`, aucun Driver, aucun `assignment_proposed_at` (`active`, `completed`, `cancelled`, `draft`, `create`/recherche, `courier_picked_up` testés), ou instant illisible | `{"state":"NOT_PENDING"}` |
| `WRONG_DRIVER` | Driver proposé ≠ token | `{"state":"WRONG_DRIVER"}` |
| `EXPIRED` | `isProposalExpired(order, now)` (3I), même si le runner n'est pas encore passé | `{"state":"EXPIRED"}` |
| `PENDING` | sinon | payload ci-dessous |

- **Payload `PENDING`** (exact, testé ; aucun autre champ) :

```json
{"state":"PENDING","order_id":150,"delivery_man_commission":7.5,"pickup_distance_km":0.5,
 "expires_at":"2026-10-02T10:32:01.000Z","server_now":"2026-10-02T10:30:45.000Z",
 "remaining_ms":76000,"timeout_seconds":120}
```

- **Gain** : `payments.delivery_man_commission` via `orders.payment_id`. C'est la même autorité que le push 3N-A, figée au `payment-save`. Sans paiement, la valeur est `null` : rien n'est inventé, pas de repli.
- **Distance** : dernière position du Driver → `pickup_point`, avec `AutoAssignEngineV2::distanceKm()` (Haversine 3G), arrondie à 0,01 km.
  - Vaut `null` si la gate GPS 3G (`hasFreshUsableLocation`) échoue (absente, invalide ou trop ancienne) ou si le pickup est inutilisable.
  - L'état `PENDING` n'est jamais affecté.
- **Temps** : `expires_at = assignment_proposed_at + timeout courant + 1 s`.
  - Vérifié à **chaque appel** contre 3I : `isProposalExpired(expires_at)` doit être faux et `isProposalExpired(expires_at + 1 µs)` vrai, sinon `LogicException` (échec fermé, rien n'est publié).
  - `remaining_ms` = échéance − `server_now`, plancher 0.
  - Le Flutter futur utilisera `remaining_ms` comme valeur initiale, sur une horloge monotone.
- **Interdits, absents** (testé, y compris sur le JSON brut) : `total_amount`, `admin_commission`, cash, `amount_to_collect`, paiement, client, adresses, téléphones, `pickup_point` / `delivery_point`, `delivery_man_id`.

## 3. Lecture seule

- **Journal SQL** : uniquement des `SELECT`, plus les écritures des middlewares d'authentification existants (`personal_access_tokens.last_used_at` de Sanctum, `model_has_roles` d'`assign_user_role` à la première requête d'un utilisateur).
- **Inchangés**, même pour une proposition `EXPIRED` non encore libérée : commandes (dont `search_*`), Drivers (GPS, `last_assigned_at`), paiements, exclusions, historiques, notifications, jobs et wallets.

## 4. Tests — `tests/Feature/AutoAssignV2DriverProposalEndpointTest.php` (15 tests, 237 assertions au dernier run, 15 PASS)

- **Configuration** : défaut 120 (fichier de migration, défaut SQL réel, valeur DB, moteur) ; marge = 1.
- **Payload `PENDING`** exact et sans fuite.
- **Compte à rebours** sur une même proposition : 121 000 → 76 000 (T+45) → 75 000 → 11 000 → 500 ms. Il **ne revient jamais à 120 s**.
- **Frontière DATETIME(0)** : l'état de l'endpoint est identique à `isProposalExpired()` sur 8 instants. Il reste valide **à** S+121 (0 ms restant) et passe `{"state":"EXPIRED"}` 1 µs après.
- **Réglage courant** utilisé : avec 90 s, `timeout_seconds` vaut 90 et l'échéance est S+91. Le moteur reste configurable.
- **GPS ancien, absent ou pickup invalide** : distance `null`, état `PENDING` conservé. Paiement absent : gain `null`.
- **Réponses sans données** : `WRONG_DRIVER`, même avec une identité forgée en query ; `NOT_PENDING` (6 statuts, recherche, commande inconnue) ; `NOT_V2`, avec la commande legacy intacte.
- **Accès** : client → 403, Driver inactif → 403, sans token → 401.
- **Lecture seule** : journal SQL et snapshot de la DB.
- **Refus à T+10 (HTTP)** : B est proposé immédiatement, avec son propre délai de 120 s (échéance S'+121). A reçoit `WRONG_DRIVER`, et l'exclusion `refused` est créée.
- **Runner** :
  - à T+100, le runner garde A (21 s restantes ; une règle à 60 s l'aurait libéré) ;
  - à S+121,5 avant le passage du runner : la DB indique encore A, mais l'endpoint répond déjà `EXPIRED` ;
  - le passage du runner pose l'exclusion `expired` de A et propose B. A reçoit `WRONG_DRIVER`, et B obtient sa propre échéance.
- **Concurrence réelle** :
  - un processus enfant fait refuser A (runtime 3L) pendant qu'un trigger SLEEP de 1 s retient l'UPDATE de la commande ;
  - le parent interroge l'endpoint en boucle comme A et comme B.
  - Résultats :
    - A voit sa propre proposition `PENDING` (avec son échéance), puis ne la revoit jamais ;
    - B ne voit jamais l'échéance de A ;
    - les lectures ne sont jamais bloquées (< 0,9 s pendant le SLEEP).
  - 5/5 exécutions stables.
- **Mutations (9/9 tuées)** :
  - contrôle du propriétaire retiré ;
  - fenêtre calculée depuis l'ouverture ;
  - marge +1 s retirée ;
  - formule parallèle au lieu de 3I ;
  - `total_amount` ajouté ;
  - gate GPS retirée ;
  - `NOT_V2` retiré ;
  - lecture verrouillante ;
  - données renvoyées sur `EXPIRED`.
- **Scans FROZEN** :
  - les tests 3G/3H/3I/3J « no runtime caller » ont détecté le nouveau lecteur du moteur ;
  - il a été ajouté à leur liste d'autorisation (1 ligne par test, même schéma que 3K/3L/3M), sans changer d'assertion ni de regex ;
  - le contrôleur et la route ne référencent ni le moteur ni le runtime (3L : points d'entrée inchangés).
- **Non-régression** : 3N-D 15/15, 3N-C 3/3, 3N-B 11/11, 3N-A 21/21, 3M 16/16, 3L 26/26, AutocancelSafety 10/10, 3K 53/53, AuthoritativeExclusions 11/11, 3J 49/49, 3I 67/67, 3H 51/51, 3G 78/78, Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57. **Total V2 : 592 tests, 2130 assertions, 592 PASS** (577 + 15 ; le nombre d'assertions 3N-D n'est pas fixe : il dépend du nombre d'itérations de la boucle de polling du test de concurrence — dernier run constaté = **237 assertions** ; l'ancienne fourchette « 227 à 231 » est obsolète). DB identique avant/après la régression (13 tables) ; seul écart par rapport à la référence 3N-A : la ligne `app_settings` (timeout volontairement passé à 120). 0 trigger résiduel.

## 5. Dettes non modifiées (documentées)

- **Notification client à la proposition** : le client reçoit « assigned to <Driver> » au stade `courier_assigned`.
  - Futur voulu : « Recherche d'un livreur en cours » pendant la recherche et la proposition, puis « Votre livreur a accepté la livraison » au passage en `active`.
  - Demande une réouverture de 3N-A.
- **IDOR `order-detail`** : chantier sécurité obligatoire avant la production V2. Le nouvel endpoint est indépendant de `order-detail` et ne reproduit pas la fuite.
- **Clé REST OneSignal dans Flutter** : à retirer et à régénérer avant la prochaine publication mobile, après le passage du push de chat côté serveur.
- **Paiement** : non modifié.

## 6. Conséquences

- **Gain** : le Driver a 2 minutes pour répondre, et l'app peut afficher une échéance serveur exacte qui ne revient jamais à zéro.
- **Limite** : un Driver qui ne répond pas immobilise la commande jusqu'à S+121 s, plus le délai du runner. Un refus fait passer à B immédiatement.
- **Ce que voit le Driver** : rien de nouveau tant que l'écran Flutter n'existe pas. L'endpoint est prêt.
- **Ce que voit le client** : inchangé (dette ci-dessus).
- **Effet sur les nouvelles commandes** : aucun blocage. L'endpoint est en lecture seule et sans verrou ; une proposition immobilise seulement sa commande et une unité de capacité du Driver proposé.

---

# AUTO-ASSIGN V2 — PHASE 3N-E — ÉCRAN FLUTTER DRIVER « NOUVELLE LIVRAISON »

Date : 2026-10-02. Statut : **3N-E — IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION**.

Flutter officiel uniquement (`~/Developer/veloxi`, SDK `~/Developer/flutter`, Flutter 3.41.4). Backend **non modifié** (SHA moteur `389c431b…`, orchestrateur `730e1a75…`, runtime `e4b73abf…`, `OrderController` `5f732bb9…` identiques ; aucun fichier backend plus récent que le handoff 3N-D). Aucune production, aucun vrai push, aucun paiement, aucune migration.

Préalable : 3N-D passée **HUMAN VALIDATED / FROZEN** (ce rapport + archive TECHNICAL_AUDITS) ; fourchette d'assertions 3N-D corrigée (dernier run = 237).

## 1. Audit ciblé (lecture seule, avant modification)

| Point | Constat |
|---|---|
| Foreground OneSignal | `Common.dart` `oneSignalSettings()` → `addForegroundWillDisplayListener` : affiche la notif, `playSoundForDuration()` pour `courier_transfer` / `courier_assigned` (Driver) |
| Tap background / cold start | même fichier, `addClickListener` : `ORDER_<id>` → `\D` supprimés → `OrderDetailScreen(id).launch(getContext)` immédiat |
| Cold start | listeners enregistrés depuis `SplashScreen._runInitialFlow()` ; le splash lance ensuite `DHomeFragment().launch(isNewTask: true)` qui écrase l'écran ouvert (constat 3N-B) |
| Sonnerie | `playSoundForDuration()` : `FlutterRingtonePlayer` en boucle + `Future.delayed(60 s)` ; utilisée aussi pour `courier_transfer` ; `EmergencyAlertScreen` utilise le même plugin |
| ✓ accept | `DeliveryDashBoard.onTapData` → `updateOrder(status: active)` (multipart `order-update/{id}`, code HTTP ignoré) |
| ✕ refuse | `DeliveryDashBoard.cancelOrder` → `cancelAutoAssignOrder` (`POST order-auto-assign`, `{id, cancelled_delivery_man_ids}`) |
| Client HTTP | `NetworkUtils.buildHttpResponse` (Bearer token, renvoie la `Response` avec son code) |
| Modèle Order | `OrderData` (énorme, contient `total_amount` etc.) → **non réutilisé** : petit modèle dédié |
| i18n | clés serveur `getContentValueFromKey(id)` (dernière 726) ; précédent de repli local (`getCreateOrderStepOneContent`) |

Conclusion : architecture compatible avec le plan, pas de refonte du bootstrap nécessaire → pas de STOP.

## 2. Fichiers

- **Nouveaux** :
  - `lib/delivery/models/DriverProposal.dart` — modèle minimal (`state`, `order_id`, gain, distance, `remaining_ms`, `timeout_seconds`, latence) ; hors `PENDING`, aucune donnée conservée ; état inconnu = indisponible (échec fermé).
  - `lib/delivery/services/DriverProposalService.dart` — `GET driver-proposal/{id}` ; accept = `POST order-update/{id}` `{status: active}` (3M) ; refus = `POST order-auto-assign` `{id}` (3L) ; mapping HTTP.
  - `lib/delivery/services/ProposalCountdown.dart` — compteur monotone (`Stopwatch`) + sonnerie V2 dédiée `RingtoneProposalSound` (bornée par le temps restant).
  - `lib/delivery/services/DriverProposalLauncher.dart` — routage push (foreground / tap / cold start) + `parseOrderNotificationId`.
  - `lib/delivery/screens/NewDeliveryProposalScreen.dart` — écran.
  - `test/delivery/new_delivery_proposal_test.dart` — 45 tests.
- **Modifiés** :
  - `lib/main/utils/Common.dart` : listeners click + foreground (branche V2 limitée à Driver + `type == courier_assigned` + `ORDER_<id>`), instance `driverProposalLauncher`. `playSoundForDuration()` inchangée.
  - `lib/delivery/fragment/DHomeFragment.dart` : `attachHome()` après la 1ʳᵉ frame, `detachHome()` au dispose.
  - `lib/languageConfiguration/BaseLanguage.dart` + `LanguageDataConstant.dart` : clés 727–739.

## 3. Écran « Nouvelle livraison »

- Titre, « Votre gain » (`delivery_man_commission` serveur, formaté `7,50 €`), « Distance jusqu'au retrait » (`1,2 km`), compte à rebours `mm:ss` + « pour répondre », boutons Refuser / Accepter. Palette Driver existante (navy/blue/green), aucune dépendance ajoutée.
- Gain `null` → « Gain indisponible » ; distance `null` → « Distance indisponible » ; actions conservées dans les deux cas (le backend reste l'autorité de l'acceptation ; aucune valeur inventée).
- Jamais affichés : `total_amount`, prix client, `admin_commission`, cash, paiement, identité / téléphone / adresse client (le modèle ne lit même pas ces champs ; testé avec un JSON qui les contient).

## 4. Temps

- Valeur initiale = `remaining_ms` serveur − RTT/2 (mesuré sur `Stopwatch`) : le compteur finit légèrement avant l'échéance, jamais après.
- Décompte local monotone (`Stopwatch`), jamais `DateTime.now()`, aucun `120` / `Duration(seconds: …)` d'échéance dans Flutter (scan statique testé).
- Arrondi à la seconde supérieure : 76 000 ms → `01:16` ; jamais `02:00` à l'ouverture.
- L'état du compteur vit dans le `State` : un rebuild (nouvelle instance du widget) ne le remet pas à zéro (testé).
- **Retour au premier plan** (après `paused`) : sonnerie coupée en arrière-plan, puis **un seul** appel `driver-proposal` ; boutons désactivés pendant la revalidation ; `PENDING` → resynchronisation sur la nouvelle valeur serveur ; sinon message. Aucun polling périodique.
- **Zéro** : boutons retirés, sonnerie arrêtée, « Proposition expirée », bouton OK, fermeture auto après ~3 s (seulement si l'écran est la route visible). Aucune écriture serveur depuis le timer. Pendant une action en vol, c'est la réponse serveur qui décide (pas d'expiration locale par-dessus un 200).

## 5. Navigation push

- **Foreground** `courier_assigned` (Driver) : `driver-proposal` d'abord. `PENDING` → écran (une seule instance par commande) + sonnerie V2. `NOT_V2` → `playSoundForDuration()` legacy. `EXPIRED` / `NOT_PENDING` / `WRONG_DRIVER` / erreur réseau → rien (ni écran, ni sonnerie ; la notif système reste).
- **Tap background** : intention mémorisée puis consommée immédiatement (accueil Driver déjà monté) → écran en état « chargement » sans données ni boutons → `driver-proposal` → `PENDING` actif, `NOT_V2` → `OrderDetailScreen` legacy (remplacement), autre → « Cette proposition n'est plus disponible » / « Cette proposition a expiré ».
- **Cold start** : le tap mémorise `ORDER_<id>` ; rien n'est poussé tant que `DHomeFragment` n'a pas affiché sa 1ʳᵉ frame (donc après splash → auth → accueil). Aucun `Future.delayed` ; déclencheur = la route d'accueil elle-même. Intention consommée une seule fois.
- **Vieille notification A → B** : `WRONG_DRIVER` / `NOT_PENDING` → aucune donnée (même si le JSON en contenait), aucun bouton, aucune sonnerie, message ; **jamais** de repli `order-detail`.
- Clients et `courier_transfer` : chemins legacy inchangés.

## 6. Actions

- **Accepter** (3M) : sonnerie coupée au tap, 2 boutons désactivés, loader. 200 `accepted` → timer/sonnerie arrêtés, écran remplacé par `DeliveryDashBoard(selectedIndex: 2)` (onglet `active`, liste rechargée). 403 → « …n'est plus disponible ». 409 `expired` → « Cette proposition a expiré ». 409 `not_pending` / `not_v2_proposal` → « …n'est plus disponible ». Réseau / réponse inattendue → jamais considéré accepté ; revalidation `driver-proposal` ; boutons réactivés seulement si `PENDING` (message « Connexion impossible… ») ; sinon état d'erreur avec « Réessayer ».
- **Refuser** (3L/3J) : même protocole. 200 → fermeture immédiate (le backend cherche B tout de suite). 403 → « …n'est plus disponible ». Réseau → revalidation (refus non supposé).
  - Limite : le backend répond 200 aussi pour un refus d'une proposition déjà libérée (non `WRONG_DRIVER`) ; l'écran se ferme alors simplement (aucun effet sur B, prouvé 3N-B).
- **Une seule action réseau à la fois** : double Accepter, double Refuser, Accepter→Refuser, Refuser→Accepter bloqués (testé, y compris par appel direct des méthodes).

## 7. Sonnerie V2

- Démarre uniquement sur `PENDING` affiché, durée max = temps restant ; arrêt sur Accepter (dès le tap), Refuser, zéro, `EXPIRED` / `NOT_PENDING` / `WRONG_DRIVER`, passage en arrière-plan, dispose. Pas de redémarrage sur rebuild, revalidation ou retour au premier plan.
- `playSoundForDuration()` (60 s) non modifiée : toujours utilisée pour `courier_transfer` et `NOT_V2`.
- Limite connue : `FlutterRingtonePlayer().stop()` est global au plugin ; un arrêt V2 coupe aussi une éventuelle sonnerie legacy simultanée (et inversement le `stop()` à 60 s d'une sonnerie legacy concurrente coupe la V2). Cas rare (deux pushes simultanés de types différents).

## 8. i18n

- Clés 727–739 ajoutées à `BaseLanguage` via `getDriverProposalContent()` : valeur serveur si la clé existe, sinon repli local.
- FR : Nouvelle livraison, Votre gain, Distance jusqu'au retrait, pour répondre, Refuser, Accepter, Proposition expirée, Cette proposition n'est plus disponible, Distance indisponible, Gain indisponible, Réessayer, Cette proposition a expiré, Connexion impossible. Vérifiez votre réseau. ; bouton « OK ».
- EN : repli anglais si la langue serveur sélectionnée est `en`.
- `ar` / `ne` : repli **français** tant que les clés ne sont pas créées côté serveur (pas de traduction inventée).
- **Non fait (backend)** : création des `DefaultKeyword` 727–739 (batch type `VeloxiCreateI18nBatch`) — écriture DB hors périmètre 3N-E.

## 9. Tests — `test/delivery/new_delivery_proposal_test.dart` (45 tests, 45 PASS)

- Modèle / compteur / mapping HTTP / parsing `ORDER_<id>` (7) ; écran (24) ; routage push (10) ; garanties statiques (4 : pas de 120 ni `DateTime.now`, pas de `total_amount` / `admin_commission` / cash / `order-detail`, pas d'arithmétique sur le gain, endpoints 3M/3L/3N-D réutilisés).
- Couvre les 29 cas demandés (PENDING, gain, distance, nulls, 76 000 → 01:16, jamais 02:00, décompte, rebuild, zéro, sonnerie, 200/403/409/409, refus succès/stale, double tap, WRONG_DRIVER/NOT_PENDING/EXPIRED, A après B, foreground, tap background, cold start, NOT_V2 legacy, aucune formule, aucun `total_amount`, aucun cash) + réseau, retour premier plan, dispose.
- **Mutations (6/6 tuées)** : fenêtre 120 s locale ; ouverture sur tout état foreground ; garde anti double action retirée ; garde « accueil prêt » retirée (cold start) ; expiration locale retirée ; revalidation au retour retirée.
- Suite `test/delivery/` complète : **66/66** (45 + 21 heartbeat existants).
- `flutter analyze` : 0 erreur, 0 warning, 37 infos **préexistantes** (aucune dans le code 3N-E).
- `flutter build apk --debug` : OK. Aucun build release, iOS / Pods non modifiés.

## 10. Dettes inchangées

Notification client « assigned » dès la proposition ; IDOR `order-detail` (l'écran V2 ne l'utilise pas) ; clé REST OneSignal dans Flutter (aucun nouvel usage, aucun envoi push depuis Flutter).

## 11. Conséquences

- **Gain** : le Driver décide sur un écran dédié avec gain, distance et temps serveur réel ; refus = B immédiatement.
- **Limite** : test téléphone non réalisé ; clés i18n serveur 727–739 non créées (repli local) ; sonnerie partagée avec le legacy (plugin global).
- **Driver voit** : « Nouvelle livraison » (gain, distance, compteur, Refuser / Accepter) pour une proposition V2 en attente ; message « plus disponible » pour une vieille notification.
- **Client voit** : inchangé (dette notification).
- **Peut empêcher nouvelles commandes** : NON (lecture seule + endpoints existants ; aucun changement backend).

---

# AUTO-ASSIGN V2 — GAIN DRIVER FIGÉ (`orders.v2_driver_gain`) + DÉCOUPLAGE PAIEMENT F4.1 — **SUPERSEDED / RETIRÉ**

> **CORRECTION 2026-10-05 — section invalidée.** Son hypothèse de départ est **fausse** : la production réelle n'est **pas** `HEAD`. F4.1C, F4.1D, F4.1E et F4.1F **sont en production** (preuves SHA-256 et runtime : voir la section « REBASE SUR LA PRODUCTION RÉELLE F4.1 » plus bas). Toutes les affirmations ci-dessous selon lesquelles F4.1C/D/E/F « ne sont pas en production », sont « exclues », ou que la production est « `HEAD` » sont **fausses**. Le chantier `v2_driver_gain` (migration, `DriverGainCalculator`, gel, patch `PaymentTrait`) a été **retiré** localement ; 3N-A et 3N-D sont revenus à `payments.delivery_man_commission`. Contenu conservé uniquement pour l'historique.

Date : 2026-10-03. Statut : **SUPERSEDED (2026-10-05)** — statut initial : IMPLEMENTED LOCALLY / AWAITING HUMAN VALIDATION. Local uniquement : aucune production, aucun cPanel, aucune migration production, aucun Flutter, aucun Stripe/PayTR/PayPal modifié.

## 1. Décision et principe

- ~~V2 démarre après un paiement wallet confirmé par le flux **legacy de production** (`HEAD`), sans F4.1C/D/E/F.~~ **FAUX** : la production contient F4.1C/D/E/F.
- Gain Driver : formule legacy calculée **une fois** au démarrage V2, arrondie au centime, **figée** dans `orders.v2_driver_gain`, affichée avant acceptation (push 3N-A + endpoint 3N-D), créditée **exactement** à la complétion. Aucun crédit anticipé ; `payments.*_commission` restent à 0 jusqu'à la livraison (comme en production).
- Commandes legacy (`v2_driver_gain` NULL) : complétion strictement inchangée (non arrondie, ex. 3.4958).

## 2. Implémentation

| Fichier | Nature | Contenu |
|---|---|---|
| `database/migrations/2026_10_03_100000_add_v2_driver_gain_to_orders_table.php` | nouveau | `orders.v2_driver_gain DECIMAL(10,2) NULL`, sans défaut ; `down()` supprime la seule colonne. Exécutée en local (`--path`, `veloxi_local_test`) : `decimal(10,2)`, NULL, défaut NULL. |
| `app/Services/DriverGainCalculator.php` | nouveau | `calculate($payment, $order)` : bloc de calcul legacy extrait **à l'identique** de `walletTransactionCompleted()` (`HEAD`), lecture seule, sans arrondi. Seule implémentation de la formule. |
| `app/Models/Order.php` | modifié | `$casts['v2_driver_gain'] = 'decimal:2'`, ajouté à `$hidden`, **absent** de `$fillable`. |
| `app/Services/AutoAssignV2WalletStart.php` (3N-A rouvert) | modifié | `startAfterWalletPayment()` : sous le `lockForUpdate` existant, après les contrôles « déjà démarrée » / « pas prête », avant le passage en `create` et avant tout `tick` : si `v2_driver_gain` NULL → `round(calculate(...)['delivery_man_commission'], 2)` sur la même ligne `payments` que la complétion (`where('order_id')->first()`) ; sinon jamais recalculé. |
| `app/Services/AutoAssignV2ProposalEffects.php` (3N-A rouvert) | modifié | source du gain du push Driver = `orders.v2_driver_gain` (ligne verrouillée), `null` si absent ; plus de lecture de `payments`. |
| `app/Services/AutoAssignV2DriverProposal.php` (3N-D rouvert) | modifié | `delivery_man_commission` = `v2_driver_gain` de la même lecture de ligne (snapshot), sans repli vers `payments`. Reste de 3N-D inchangé. |
| `app/Traits/PaymentTrait.php` | **reconstruit depuis `HEAD`** | `walletTransactionCompleted()` : si `payment_type == wallet` et `v2_driver_gain` non NULL → `delivery_man_commission = gain`, `delivery_man_fee = gain − tip`, `admin_commission = total − fee` ; sinon `DriverGainCalculator::calculate()` (legacy, non arrondi). `received_by`, mouvements wallet et `WalletHistory` inchangés. |
| `app/Http/Controllers/API/PaymentController.php` | **reconstruit depuis `HEAD`** | +1 `use` ; après `$order->save()` : si wallet payé et `handlesWalletPayment()` → `startAfterWalletPayment()`. Aucun `else`. |
| `app/Http/Controllers/OrderController.php` | **reconstruit depuis `HEAD`** | +3 `use` ; garde `!holdsWalletOrderAtOrderSave()` devant V1 dans `store` ; branche refus V2 (3L) + `autoAssignV2Refusal()` ; branche acceptation V2 (3M) dans `update`. |

## 3. F4.1 exclus (préservés en archive) — **FAUX : F4.1C/D/E/F sont en production ; exclusion annulée le 2026-10-05**

Les versions locales F4.1+V2 des 3 fichiers paiement sont archivées avant reconstruction : `docs/archive/f41_local_2026-10-03/` (`PaymentController.php.txt` `d9701f6c…`, `OrderController.php.txt` `5f732bb9…`, `PaymentTrait.php.txt` `11c4de2d…`, diff complet `f41_plus_v2_vs_HEAD.diff`). Hunks volontairement exclus :

- **F4.1C** : `calculateDeliveryManCommission()` + calcul/écriture des commissions à `payment-save` ; `walletTransactionCompleted()` qui lit la valeur figée + filet legacy.
- **F4.1E** : suppression du bloc online en tête de `paymentSave()` ; `Order::find($result->order_id)`.
- **F4.1F** : `use PaymentTrait, OrderTrait` dans `PaymentController` ; `else` relançant `status=create` + `autoAssignOrder()` après paiement wallet/online ; `order-save` `wallet → pending` (ligne `in_array(['online','wallet'])`).
- Non touchés (restent modifiés en local, hors déploiement V2) : F4.1D `HomeController`, `User::getPayment()` ; F4.1G `OrderResource` ; F4.1H `helper.php`, `CommonNotification`.

Vérification : `OrderController` reconstruit = ancien diff local moins la seule ligne F4.1F (comparaison des hunks).

## 4. Arrondi

- Types SQL monétaires existants : tous `double`. Nouvelle colonne : `DECIMAL(10,2)` (valeur exacte).
- Exemple (ville 23 %, total 4,54) : legacy 3,4958 → figé **3,50** ; complétion V2 : Driver +3,50, `WalletHistory` 3,50, admin −3,50, `admin_commission` 1,04 (absorbe 0,0042), `fee + admin = total`.

## 5. Tests

- **Nouvelle suite** `tests/Feature/AutoAssignV2DriverGainTest.php` (8 tests) : gel 3,4958 → 3,50 ; gain déjà en DB au moment du premier push ; push 3,50 (aucun 3.4958, aucun `total_amount`) ; immuable (ville modifiée + `payment-save` rejoué + `startAfterWalletPayment()` rappelé) ; valeur NON NULL préexistante jamais écrasée ; endpoint 3,50 avec `payments` à 0 ; aucun crédit ni `WalletHistory` Driver avant complétion ; complétion V2 = 3,50 exact, admin 1,04 ; flag OFF : pas de gel, pas de V2, V1 legacy, complétion 3,4958 non arrondie (formule recalculée indépendamment dans le test) ; paiement cash avec gain figé → chemin legacy ; non mass-assignable (`fill()->update()` comme `OrderController::update`) ; caché (`toArray`/`toJson`).
- **3N-D** : +1 test « jamais de repli vers `payments` » (paiement 7,5 + gain NULL → `null` ; gain 3,5 → 3,5). Fixture : gain figé 7,5 sur la commande, ligne `payments` dans son état production (0).
- **3N-B** : fixture ville `fixed` 34,5 (42 → 7,5) et ligne `payments` à 0 ; assertions inchangées.
- **3N-A (WalletStart)** :
  - `test_flag_off_payment_save_wallet_keeps_legacy_path` : l'ancienne assertion encodait F4.1F (V1 relancé à `payment-save`). Elle vérifie désormais le comportement production : statut `create` inchangé, aucun `autoAssignOrder()`, pas de gain figé.
  - `test_paytr_callback_never_starts_v2` : `auto_assign = 0` pour isoler la vérification V2 (voir défaut legacy §6).
- **3N-D concurrence** (`test_polling_during_refusal_and_reproposal_never_mixes_proposals`) : intermittence **préexistante** mesurée 1/10 avec l'ancienne source du gain (fenêtre légitime `NOT_PENDING` entre la libération et la proposition de B, échantillonnée par la dernière itération de la boucle). Assertion finale faite sur une lecture après la fin du processus enfant : 0/10 échec. Garanties de la boucle inchangées.
- **Mutations** : 8/9 tuées (arrondi complétion legacy, garde NULL du gel, source push, repli endpoint, branche V2 complétion, condition wallet, `$fillable`, appel `startAfterWalletPayment`). Survivante : suppression du `round()` explicite (la colonne `DECIMAL(10,2)` arrondit déjà 3,4958 → 3,50 à l'écriture) ; conservé pour ne pas dépendre de SQL.
- **Non-régression** : AcceptanceHook 16/16, 3I 67/67, AuthoritativeExclusions 11/11, AutocancelSafety 10/10, Availability 23/23, Capacity 43/43, 3N-B 11/11, **Gain 8/8**, 3N-D 16/16, GPS 58/58, 3N-C 3/3, 3H 51/51, 3J 49/49, 3L 26/26, 3K 53/53, 3G 78/78, 3N-A 21/21, Driver location 57/57. **Total V2 : 601/601 PASS** (592 + 1 + 8).
- **DB** : identique à la référence (70 tables) hors migration volontaire (`migrations` +1, colonne `orders.v2_driver_gain`, 0 valeur non NULL). 0 trigger résiduel. Un crash intermédiaire (voir §6) avait laissé des résidus (réglage timeout 60, 1 client de test) et une mutation un wallet orphelin `user_id` NULL : nettoyés et vérifiés par checksum.
- **SHA inchangés** : moteur `389c431b`, orchestrateur `730e1a75`, runtime `e4b73abf`, EffectsOrchestrator `30c97745`, AutoCancel, contrôleurs Driver, config. Changés (voulu) : `WalletStart`, `ProposalEffects`, `DriverProposal`.
- Flutter : aucun fichier modifié.

## 6. Défauts legacy constatés (~~production `HEAD`~~ — **`HEAD` n'est pas la production** ; les défauts `autoAssignOrder()`/`OrderTrait` de `PaymentController` sont **corrigés en production par F4.1F**)

- `PaymentController` (`HEAD`) n'utilise pas `OrderTrait` : `callback()` PayTR et le bloc online de `paymentSave()` appellent `$this->autoAssignOrder()` → erreur si `auto_assign = 1` (déjà identifié en F4.1F). En test, la page d'erreur HTML a épuisé la mémoire PHP (crash du processus).
- Complétion d'une commande sans Driver : `Wallet::firstOrCreate(['user_id' => null])` crédite un wallet orphelin.
- Aucune garde contre une double complétion (double crédit).
- `helper.php` local (F4.1H, non déployé) ajouterait « Votre gain : 0,00 € » aux pushes V1 `courier_assigned` sans F4.1C : ne pas l'uploader.

## 7. Points à valider humainement

1. Reconstruction depuis `HEAD` des 3 fichiers paiement (F4.1 archivé, non perdu).
2. Arrondi half-up au centime ; l'admin absorbe l'écart.
3. Gain figé inclut le pourboire présent au gel (0 aujourd'hui) ; un pourboire ajouté ensuite ne serait pas crédité pour une commande V2.
4. Aucune règle « gain ≤ 0 » ajoutée (comportement legacy conservé).
5. Les 2 adaptations de tests 3N-A (F4.1F, PayTR) et la correction du test de concurrence 3N-D.
6. Avant déploiement : comparer les SHA production de `PaymentController`, `OrderController`, `PaymentTrait` avec `HEAD`.

---

# AUTO-ASSIGN V2 — REBASE SUR LA PRODUCTION RÉELLE F4.1 (retrait `v2_driver_gain`)

Date : 2026-10-05. Statut : **IMPLEMENTED LOCALLY / TESTS NOT EXECUTED / AWAITING HUMAN VALIDATION**. Local uniquement : aucune production, aucun upload, aucune migration production, aucun `.env`, aucun cron, aucun Flutter.

## 1. Preuves production (fournies par l'humain, vérifiées localement)

| Fichier production | SHA-256 production | Correspondance locale |
|---|---|---|
| `app/Traits/PaymentTrait.php` | `ee49872898b5eae17cbcf43d2a0f7d37a7c88e6c7757e16d9624817bee0a879f` | = F4.1C (`docs/archive/f41_local_2026-10-03/PaymentTrait.php.txt`, `~/Documents/Veloxi/prod_compare/PaymentTrait.php`) |
| `app/Http/Controllers/API/PaymentController.php` | `c990bdd0ede5652dc40a5c1f52c6b369b62c414e5cd8dc336585edcbb76b4b2e` | = `~/Documents/Veloxi/prod_compare/PaymentController.php` (F4.1C + E + F, sans V2) |
| `app/Http/Controllers/OrderController.php` (racine) | `0607b00a07d2f4c29f998545f1b49a09617be2b57a7cb4b5ccc03500299686ca` | reconstruit **au bit près** : `HEAD` + ligne F4.1F `in_array($data['payment_type'] ?? null, ['online', 'wallet'])` (3 lignes, LF) |
| `app/Http/Controllers/HomeController.php` | `06bc667b3015431e84b0b5c1c67c51b253293a5f2b45710b4c9a73cd6d0b9bdd` | = local (F4.1D) |
| `app/Models/User.php` | — | contient `->where('orders.status', 'completed')` (F4.1D dans `getPayment()`) |

Note : `~/Documents/Veloxi/prod_compare/OrderController.php` (`474c14b8…`) est le contrôleur **API** (`namespace App\Http\Controllers\API`), identique à `HEAD` et au local ; ce n'est pas le contrôleur racine.

**Runtime production — commande #129** : `status = create`, `payment_type = wallet`, `payment_status = paid`, `total_amount = 3.89`, `payments.delivery_man_commission = 2.9953` (ville à 23 % : 3.89 − 0.8947). La commission est donc **calculée et figée à `payment-save` (F4.1C), avant toute assignation/livraison**.

**Conséquence** : l'hypothèse « `payments.*_commission` restent à 0 jusqu'à la livraison » qui avait motivé `orders.v2_driver_gain` est fausse pour la production réelle. Retour au design FROZEN initial : push 3N-A et endpoint 3N-D → `payments.delivery_man_commission`. Aucune formule (ni backend V2 ni Flutter), aucun repli, gain backend autoritaire.

## 2. Retrait du chantier `v2_driver_gain` (local)

| Élément | Action | Résultat |
|---|---|---|
| `database/migrations/2026_10_03_100000_add_v2_driver_gain_to_orders_table.php` | supprimé | — |
| `app/Services/DriverGainCalculator.php` | supprimé (seuls usages : gel V2 + `PaymentTrait` du chantier) | — |
| `tests/Feature/AutoAssignV2DriverGainTest.php` | supprimé | — |
| `app/Models/Order.php` | `v2_driver_gain` retiré de `$casts` et `$hidden` | casts/hidden V2 Phase 1 seuls |
| `app/Services/AutoAssignV2WalletStart.php` | gel retiré | **SHA-1 `1eb014b5` = FROZEN 3N-A** |
| `app/Services/AutoAssignV2ProposalEffects.php` | source gain = `optional($order->payment)->delivery_man_commission` | **SHA-1 `ad4ed4a8` = FROZEN 3N-A** |
| `app/Services/AutoAssignV2DriverProposal.php` | source gain = `optional($order->payment)->delivery_man_commission` | SHA-1 `13a1b3fc` = version 3N-D (snapshot du 2026-10-02) |
| `app/Traits/PaymentTrait.php` | copie de la production | **SHA-256 `ee498728…` = production F4.1C** |

Les deux fichiers 3N-A ont été reconstruits puis vérifiés par SHA-1 contre les empreintes FROZEN publiées (§ 3N-A). Copies pré-rebase : scratchpad de session (`pre_rebase/`).

**DB locale** : la colonne `orders.v2_driver_gain` existe encore dans `veloxi_local_test` (migration exécutée le 2026-10-03). Script de retrait **préparé, non exécuté** : `~/Documents/Veloxi/v2_test_run/rollback_v2_driver_gain.php` (refuse toute base ≠ `veloxi_local_test` ; `DROP COLUMN` + suppression de la ligne `migrations`). Les tests V2 ne dépendent plus de cette colonne.

## 3. Fichiers paiement : base production F4.1 + hunks V2 uniquement

- **`API/PaymentController.php`** (local SHA-1 `d9701f6c`, SHA-256 `aec48388…`) = production `c990bdd0…` + **exactement** :
  - `use App\Services\AutoAssignV2WalletStart;`
  - avant le bloc d'activation F4.1F : `if ($isWalletPaid && $order && $walletStart->handlesWalletPayment($order)) { startAfterWalletPayment($order); } elseif (($isWalletPaid || $isOnlinePaid) && $order) { …F4.1F inchangé… }`.
  - Vérifié par `diff` contre le fichier production : aucune autre ligne. F4.1C (calcul commission à `payment-save`), F4.1E, F4.1F, wallet client/admin, PayTR, PayPal, online : intacts.
  - Flag OFF : `handlesWalletPayment()` = false → branche `elseif` = code production à l'identique.
  - Flag ON + wallet payé + éligible V2 : V2 démarre ; la branche F4.1F (`create` + `autoAssignOrder()`) n'est **pas** exécutée → V1 ne concurrence pas V2. La commission F4.1C est écrite **avant** ce point (même requête, plus haut).
- **`OrderController.php`** (local SHA-1 `5f732bb9`, SHA-256 `dae2541f…`) = production `0607b00a…` + **exactement** : 3 `use` V2 ; garde `!$heldForV2` devant `autoAssignOrder()` dans `store()` ; branche refus V2 3L + `autoAssignV2Refusal()` ; branche acceptation V2 3M dans `update()`. Ligne F4.1F (`wallet → pending`) **conservée**.
  - Note : `store()` n'appelle V1 que pour `status = create`. Une commande API `payment_type = wallet` est `pending` (F4.1F) → jamais V1 à `order-save` ; une commande à `payment_type` vide (app actuelle) est `create` → retenue par `holdsWalletOrderAtOrderSave()` si flag ON.
- **`PaymentTrait.php`** : **aucune raison V2** de le modifier. V2 ne lit que `payments.delivery_man_commission` (déjà écrit par F4.1C) ; la complétion wallet F4.1C (lecture de la valeur figée + filet legacy) crédite cette même valeur. → **hors déploiement V2**.

## 4. Tests

Modifiés (adaptés à la production réelle) :
- `AutoAssignV2WalletStartTest` (3N-A) :
  - `test_flag_off_payment_save_wallet_keeps_legacy_path` : assertion **F4.1F** restaurée (V1 relancé à `payment-save`, `courier_assigned`).
  - `test_paytr_callback_never_starts_v2` : contournement `auto_assign = 0` retiré (production = F4.1F, `OrderTrait` présent).
  - Nouveaux : `flag_off_wallet_typed_order_pending_then_v1_after_payment` (F4.1F de bout en bout, flag OFF) ; `flag_off_payment_save_computes_commission_f41c` (réplique #129 : 23 %, 3.89 → 2.9953, `payment_id` posé) ; `flag_on_wallet_paid_commission_exists_before_v2_and_push_uses_it` (commission lue en DB **au moment** de la notification V2 = 2.9953 ; push = valeur `payments`) ; `push_gain_is_payment_column_never_a_formula` (7.5 stocké vs 7.7 formule → 7.5 ; sans paiement → pas de clé gain) ; `flag_on_wallet_typed_pending_order_only_v2_after_payment` (`pending` F4.1F, aucune V1 à `order-save` ni `payment-save`, 1 seul historique `courier_assigned` = proposition V2).
  - Le notifier de test accepte un callback `onSend` (instrumentation).
- `AutoAssignV2DriverProposalEndpointTest` (3N-D) : fixture revenue à `payments` 34.5/7.5/7.5 ; test `v2_driver_gain` remplacé par `test_gain_is_exactly_the_payment_commission_never_a_formula` (2.9953 stocké → 2.9953 ; 0 stocké → 0.0, pas de repli). Correctif du test de concurrence (lecture finale après le processus enfant) **conservé** : indépendant du gain.
- `AutoAssignV2DriverDeliveryTest` (3N-B) : ligne `payments` revenue à l'état F4.1C (34.5/7.5/7.5).

**Exécution : NON FAITE.** Pendant la session, macOS a retiré l'accès au dossier `Documents` (TCC) : `vendor/`, `artisan`, `.env.localtest` et la plupart des fichiers du projet sont devenus illisibles (« Operation not permitted »), pour Claude **et** pour le Terminal de l'utilisateur. Seule vérification faite : `php -l` OK sur les 9 fichiers PHP modifiés lisibles. Runner prêt : `~/Documents/Veloxi/v2_test_run/run_v2_tests.sh` (rollback DB local puis les 20 suites, PHPUnit 10.5.66 phar, `results.txt` + `out_*.txt`). Prérequis : réglages Système → Confidentialité et sécurité → Fichiers et dossiers (ou Accès complet au disque) pour Terminal, et DBngin démarré.

## 5. Inventaire de déploiement V2 (NE RIEN DÉPLOYER sans validation)

**Règle** : avant tout remplacement, comparer le SHA-256 production du fichier à la base attendue ; si différent → STOP.

**A. Nouveaux fichiers à uploader** (inertes avec flag OFF)
- `config/auto_assign_v2.php`
- `app/Exceptions/AutoAssignV2ConfigurationException.php`
- `app/Services/` : `AutoAssignEngineV2.php`, `AutoAssignV2AcceptanceHook.php`, `AutoAssignV2AcceptanceResult.php`, `AutoAssignV2Bindings.php`, `AutoAssignV2ContinueResult.php`, `AutoAssignV2DriverProposal.php`, `AutoAssignV2EffectsOrchestrator.php`, `AutoAssignV2Feature.php`, `AutoAssignV2ProposalEffects.php`, `AutoAssignV2ProposalNotifier.php`, `AutoAssignV2ReleaseResult.php`, `AutoAssignV2Runtime.php`, `AutoAssignV2SearchOrchestrator.php`, `AutoAssignV2SearchTickResult.php`, `AutoAssignV2WalletStart.php`
- `app/Console/Commands/AutoAssignV2RunCommand.php`
- `app/Http/Controllers/API/DriverProposalController.php`
- `app/Http/Controllers/API/DriverLocationController.php` — **seulement si absent** en production (3E : rapport Flutter = en production ; runbook backend = non exécuté par Claude → vérifier `route:list`).

**B. Fichiers existants à remplacer intégralement** (base locale = base production prouvée + hunks V2 seuls)
- `app/Http/Controllers/API/PaymentController.php` — attendu prod `c990bdd0…` → local `aec48388…`.
- `app/Http/Controllers/OrderController.php` — attendu prod `0607b00a…` → local `dae2541f…`.
- `app/Http/Controllers/API/DriverAvailabilityController.php` — prod = version Phase 2 ; local = Phase 2 + raccord 3L Driver ON (FROZEN SHA-1 `fe2c961f`). Remplacer seulement si le SHA prod = version Phase 2 locale d'origine, sinon patch chirurgical.
- `app/Console/Commands/OrderAutoCancelCommand.php` — correctif AutoCancel/V2 (FROZEN `da5a933e`) ; remplacer seulement si prod = `HEAD`.

**C. Patchs chirurgicaux (remplacement dangereux : fichiers locaux contenant d'autres chantiers ou base prod non prouvée)**
- `app/Models/Order.php` : ajouter uniquement les `$casts` V2 (`assignment_proposed_at`, `search_started_at`, `search_radius_current`, `search_retry_count`, `search_last_attempt_at`, `search_window_started_at`) et le bloc `$hidden` V2 (mêmes colonnes + `search_status`). **Pas** de `v2_driver_gain`.
- `app/Models/AppSetting.php` : uniquement les hunks V2 Phase 1 (9 réglages V2).
- `app/Providers/AppServiceProvider.php` : uniquement l'enregistrement `AutoAssignV2Bindings` dans `register()`.
- `routes/api.php` : uniquement `Route::get('driver-proposal/{order}', …)->whereNumber('order')` dans le groupe `auth:sanctum` + `assign_user_role` (+ `driver-location` si absent).
- (`app/Models/User.php` : **rien** — prod a déjà `is_available`/`last_assigned_at` depuis Phase 2.)

**D. Migrations à uploader puis exécuter (`--path`, une par une)**
1. `2026_09_26_194948_add_auto_assign_v2_fields_to_orders_table.php`
2. `2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php` (timeout défaut 120, durée 15)
3. `2026_10_01_120000_create_order_driver_exclusions_table.php`
4. `2026_10_01_130000_add_auto_assign_v2_search_timing_to_orders_table.php`

**E. Migrations à NE PAS uploader**
- `2026_10_03_100000_add_v2_driver_gain_to_orders_table.php` (supprimée, design abandonné)
- `2026_09_26_194947_add_auto_assign_v2_fields_to_users_table.php` (déjà `Ran` en prod)
- `2026_09_26_193847_create_jobs_table.php` (pas de queue V2)
- `2026_09_13_112026_add_contact_name_to_user_addresses_table.php` (hors V2)

**F. Fichiers locaux hors V2 à NE PAS uploader**
- `app/Traits/PaymentTrait.php` (identique prod, aucun besoin), `app/Http/Controllers/HomeController.php` (identique prod), `app/Models/User.php` (local ≠ prod, rien de V2 à ajouter).
- `app/Helpers/helper.php`, `app/Notifications/CommonNotification.php` (F4.1H), `app/Http/Resources/OrderResource.php` (F4.1G), `app/Http/Resources/OrderDetailResource.php` — statut production de F4.1G/H **non confirmé** ; hors V2.
- `app/Models/UserAddress.php`, `app/Http/Resources/UserAddressResource.php`, `app/Console/Commands/VeloxiCreateI18nBatch*.php`.
- `app/Services/DriverGainCalculator.php` (supprimé), `tests/`, `docs/`, `veloxi_new/`, `.env.localtest`, `.DS_Store`.

**G. Ordre exact de déploiement**
1. Sauvegarde : dump DB + copie de tous les fichiers de B et C ; relever leurs SHA-256 et comparer aux bases attendues (STOP si écart).
2. Vérifier `.env` prod : `AUTO_ASSIGN_V2_ENABLED` absent ou `false` (défaut `false`).
3. Uploader A (aucun appelant tant que B/C absents).
4. Uploader D, puis `php artisan migrate --path=…` dans l'ordre 1→4 ; vérifier le schéma (réserve MySQL § M de 3K : InnoDB, `FOR UPDATE`, index).
5. C : `Order.php`, `AppSetting.php`, puis `AppServiceProvider.php`.
6. B : `OrderController.php`, `API/PaymentController.php`, `DriverAvailabilityController.php`, `OrderAutoCancelCommand.php`.
7. C : `routes/api.php`.
8. `php -l` sur chaque fichier ; `php artisan config:clear` seulement si la config est en cache ; `route:list` (`driver-proposal`, `driver-location`).
9. Smoke **flag OFF** : commande wallet (`order-save` → `payment-save`) = comportement F4.1 actuel (commission figée, `create`, V1).
10. Hors de ce déploiement (décision séparée) : cron du runner `AutoAssignV2RunCommand`, puis `AUTO_ASSIGN_V2_ENABLED=true`, puis Flutter 3N-E.

## 6. Dettes / points ouverts

- ~~Tests V2 à exécuter~~ → exécutés 2026-10-05 : 598/598 verts (voir « VALIDATION FINALE » ci-dessous).
- ~~Colonne locale `orders.v2_driver_gain`~~ → retirée (absente, 0 trigger).
- Base production de `Order.php`, `AppSetting.php`, `AppServiceProvider.php`, `routes/api.php`, `DriverAvailabilityController.php`, `OrderAutoCancelCommand.php` non prouvée par SHA → patchs chirurgicaux.
- Dettes inchangées : notification client à la proposition, IDOR `order-detail`, clé REST OneSignal Flutter, double `payment-save` concurrent (double débit legacy), PayTR sans signature ni idempotence.

---

# AUTO-ASSIGN V2 — VALIDATION FINALE APRÈS REBASE F4.1 (2026-10-05, local)

**Runner** : `~/Documents/Veloxi/v2_test_run/run_v2_tests.sh` → `php -d memory_limit=1G v2_test_run/phpunit.phar --bootstrap v2_test_run/bootstrap.php <suite>` (PHPUnit 10.5.66, PHP 8.4.23, `phpunit.xml` du dépôt, `.env.localtest`, DBngin MySQL `127.0.0.1:3307`, base `veloxi_local_test`). Le rollback `v2_driver_gain` est idempotent (« column already absent », 0 trigger).

**Seul échec (avant correction)** : `AutoAssignV2DriverProposalEndpointTest::test_gain_is_exactly_the_payment_commission_never_a_formula`, ligne 339 : `assertSame(0.0, …)` → « Failed asserting that 0 is identical to 0.0 ».

- **Cause** : le **test** était faux. `AutoAssignV2DriverProposal` renvoie bien `(float) 0` = `0.0` à partir de `payments.delivery_man_commission = 0`. Mais `json_encode(0.0)` écrit `0` (pas de `JSON_PRESERVE_ZERO_FRACTION`), et `TestResponse::json()` le décode en `int 0`. JSON n'a qu'un seul type numérique : le type PHP `float` ne survit pas à l'aller-retour HTTP. Ce test avait été écrit pendant le rebase sans pouvoir être exécuté (TCC).
- **Code** : non modifié (`AutoAssignV2DriverProposal.php` SHA-1 `13a1b3fc`, identique au 3N-D FROZEN). Le contrat est respecté : valeur stockée 0 → endpoint `0` (pas `null`, pas de repli). Valeur 2.9953 → `2.9953`. Paiement absent → `null`.
- **Correction (test uniquement)** : l'assertion vérifie maintenant la valeur transmise (`"delivery_man_commission":0,` dans le contenu brut), puis `assertNotNull` + `assertEquals(0, …)`.

**Résultats** : 17 suites, **598 tests, 2171 assertions, 0 failure, 0 error**. 3N-D : 16/16 (231 assertions sur ce run ; ce nombre varie avec la boucle de polling du test de concurrence). L'unique « PHPUnit Deprecation » de chaque suite vient de `phpunit.xml`, qui valide contre un schéma déprécié (`--migrate-configuration`). Elle n'est pas fonctionnelle.

**Vérifications** :
- `v2_driver_gain` / `DriverGainCalculator` : 0 référence dans `app/ config/ routes/ database/ bootstrap/ tests/ resources/`.
- `PaymentTrait` SHA-256 `ee498728…0bee0a879f` = prod F4.1 (= `prod_compare`).
- `API/PaymentController` (SHA-256 local `aec48388…`) : diff contre prod `c990bdd0…` = `use AutoAssignV2WalletStart` + branche `if handlesWalletPayment → startAfterWalletPayment / elseif` F4.1 inchangé.
- `OrderController` racine (SHA-256 local `dae2541f…`) : HEAD + ligne F4.1F reconstruit = `0607b00a…` (prod prouvée). Le diff local par rapport à cette base se limite à 3 `use`, à la garde `!$heldForV2`, au refus 3L et à l'acceptation 3M.

**Statut** : paquet local V2 **validé par les tests** et en attente de validation humaine. Rien n'a été déployé.
