# Véloxi — Technical Audit Knowledge Base

Projet : `~/Documents/Veloxi/backup/ftp`

Ce document consolide TOUS les audits Laravel déjà réalisés sur le sujet
"gain livreur / delivery_man_commission" dans cette conversation. Il ne
contient aucune nouvelle investigation — uniquement des faits déjà établis
et vérifiés dans le code, plus les décisions/implémentations qui en ont
découlé.

## Comment utiliser cette archive

Avant tout nouvel audit :

1. Chercher ici d'abord (`grep`/`rg` sur ce fichier).
2. Réutiliser les conclusions existantes si le statut est `VALID` ou `FIXED`.
3. Ne ré-auditer que si le code concerné a changé depuis, ou si
   l'information manque explicitement ici.

Voir aussi la section **PROTOCOLE OBLIGATOIRE AVANT NOUVEL AUDIT** en fin
de document.

---

## INDEX PAR SUJET

- Pricing → [AUDIT-01](#audit-01), [HISTORIQUE DES COMMISSIONS](#historique-des-commissions)
- Payment → [AUDIT-01](#audit-01), [AUDIT-02](#audit-02)
- Driver earnings → [AUDIT-01](#audit-01), [AUDIT-06](#audit-06)
- delivery_man_commission → [HISTORIQUE DES COMMISSIONS](#historique-des-commissions), [AUDIT-01](#audit-01), [AUDIT-04](#audit-04), [F4.1C](#f41c)
- admin_commission → [HISTORIQUE DES COMMISSIONS](#historique-des-commissions)
- delivery_man_fee → [HISTORIQUE DES COMMISSIONS](#historique-des-commissions)
- delivery_man_tip → [AUDIT-05](#audit-05)
- Wallet → [AUDIT-01](#audit-01), [F4.1C](#f41c), [F4.1E](#f41e)
- Payment save → [AUDIT-02](#audit-02), [F4.1C](#f41c), [F4.1E](#f41e), [F4.1F](#f41f)
- Order creation → [AUDIT-02](#audit-02), [F4.1E](#f41e), [F4.1F](#f41f)
- Order lifecycle → [AUDIT-01](#audit-01)
- Driver assignment → [AUDIT-01](#audit-01), [F4.1E](#f41e), [F4.1F](#f41f)
- Auto assignment → [AUDIT-01](#audit-01), [AUDIT-02](#audit-02), [F4.1E](#f41e), [F4.1F](#f41f)
- Notifications → [AUDIT-01](#audit-01) (section K)
- OneSignal → [AUDIT-01](#audit-01) (section K)
- new_order_requested → [AUDIT-01](#audit-01), [AUDIT-02](#audit-02)
- courier_assigned → [AUDIT-01](#audit-01), [AUDIT-02](#audit-02)
- Order list → [AUDIT-01](#audit-01) (section H)
- Order detail → [AUDIT-00](#audit-00), [AUDIT-01](#audit-01) (section I)
- Payment list → [AUDIT-01](#audit-01) (section J), [AUDIT-03](#audit-03)
- Dashboard livreur → [AUDIT-03](#audit-03), [F4.1D](#f41d)
- Dashboard admin → [AUDIT-03](#audit-03), [F4.1D](#f41d)
- Cancellation → [AUDIT-01](#audit-01), [F4.1D](#f41d)
- Reassignment → [AUDIT-01](#audit-01), [F4.1D](#f41d)
- Legacy payments → [F4.1D](#f41d)
- Bidding → [AUDIT-01](#audit-01) (section L), [BIDDING — EXCLU DU FLUX STANDARD](#bidding--exclu-du-flux-standard)
- i18n / DefaultKeyword / LanguageWithKeyword / batch traduction Flutter → [CLIENT-P7E](#client-p7e--batch-i18n-flutter-6869-nouvelles-clés-defaultkeyword-656-724)

---

## INDEX PAR FICHIER

`app/Traits/PaymentTrait.php`
→ `calculateDeliveryManCommission($payment, $order)` (créée F4.1C)
→ `walletTransactionCompleted($order_id)` (modifiée F4.1C, F4.1D)
→ `walletTransactionCancelled($order_id)` (auditée, non modifiée)

`app/Http/Controllers/API/PaymentController.php`
→ `paymentSave(Request $request)` (modifiée F4.1C, F4.1E, F4.1F)
→ utilise désormais `use PaymentTrait, OrderTrait;` (F4.1F — accès direct à `autoAssignOrder()`, sans duplication)
→ `getList(Request $request)` (payment-list, auditée, non modifiée)
→ `getDeliveryManEarningList(Request $request)` (auditée, non modifiée)
→ `initiatePayment()`, `success()`, `fail()`, `callback()`, `paytrList()` (mentionnées, non auditées en détail)

`app/Models/User.php`
→ `getPayment()` (corrigée F4.1D)

`app/Http/Controllers/HomeController.php`
→ KPIs commissions (`total_delivery_comission` corrigé F4.1D ; `total_admin_comission` **non corrigé**, même défaut identifié)

`app/Http/Controllers/OrderController.php` *(namespace `App\Http\Controllers`, contrôleur web+API partagé)*
→ `store()` (order-save — auditée, non modifiée)
→ `update()` (order-update/{id} — auditée, non modifiée ; déclenche `walletTransactionCompleted`/`walletTransactionCancelled`)
→ `assignOrder()` (assign-order-update — auditée, non modifiée)
→ `applyBidOrder()`, `getBiddingDeliveryMan()`, `acceptBidRequest()` (bidding — auditées, non modifiées)

`app/Http/Controllers/API/OrderController.php`
→ `getList()` (order-list — auditée, non modifiée)
→ `getDetail()` (order-detail — modifiée hors-phase, avant le début de cette série d'audits)
→ `orderStatusUpdate()` (order-status/{id} — auditée, ne fait AUCUN calcul commission)
→ `transferDeliverymanOrder()` (auditée, ne notifie personne, liste seulement)
→ `calculateTotal()` (auditée — quote de prix stateless, sans rapport avec le Payment persisté)

`app/Http/Resources/OrderResource.php`
→ Expose désormais `delivery_man_commission` (F4.1G) via `optional($this->payment)->delivery_man_commission`, même pattern que `OrderDetailResource`

`app/Http/Resources/OrderDetailResource.php`
→ Expose `delivery_man_commission` depuis avant le début de cette série d'audits (modification pré-existante, non refaite ici)

`app/Http/Resources/PaymentResource.php`
→ Expose `delivery_man_tip`, `delivery_man_commission`, `admin_commission`, `delivery_man_fee` directement depuis la colonne DB (aucun recalcul)

`app/Traits/OrderTrait.php`
→ `autoAssignOrder()` (auditée, non modifiée)
→ `nearByDeliveryman()` (auditée, non modifiée — bidding uniquement)
→ `sendTwilioSMS()`, `updateFirebaseOrderData()` (mentionnées)

`app/Helpers/helper.php`
→ `saveOrderHistory()` (lue intégralement F4.1H — construit `CommonNotification`/`OrderNotification` ; case `courier_assigned`/`delivery_man` modifiée F4.1H pour ajouter le gain)
→ `getPriceFormat()` (L761, réutilisée telle quelle, non modifiée)

`app/Models/Payment.php`
→ `$fillable`, `$casts`, `client()`, `order()`, `scopeMyPayment()` (auditée, non modifiée)

`app/Models/Order.php`
→ `$fillable` (contient `total_amount`, `total_weight`, `total_distance`, `extra_charges`, `city_id` — tous modifiables via `order-update`)
→ `boot()` (auditée, sans rapport avec les commissions)

`app/Notifications/CommonNotification.php`
→ `toOneSignal()` modifiée F4.1H — transmet désormais aussi `delivery_man_commission` (brut, ou `null`) dans `additionalData`, en plus de `id`/`type`/`subject`/`message`

`app/Notifications/OrderNotification.php`
→ `toArray()` — retourne `$this->data` tel quel (non modifiée, transmet automatiquement toute nouvelle clé)

`database/migrations/2022_01_19_060358_create_payments_table.php`
→ schéma de base `payments`

`database/migrations/2022_12_06_061753_alter_payments_table.php`
→ ajout `cancel_charges`, `admin_commission`, `delivery_man_commission`, `received_by`, `delivery_man_fee`, `delivery_man_tip` (tous `double`, `nullable`, `default 0`)

---

## INDEX PAR FONCTION / MÉTHODE

| Fonction | Fichier | Rôle | Audit | Statut |
|---|---|---|---|---|
| `calculateDeliveryManCommission($payment, $order)` | `PaymentTrait.php` | Calcul pur (sans DB) admin_commission/delivery_man_fee/delivery_man_commission | [F4.1C](#f41c) | FIXED (créée) |
| `paymentSave(Request $request)` | `API/PaymentController.php` | Crée/MAJ Payment, calcule+stocke commission, déclenche assignation online+wallet | [AUDIT-02](#audit-02), [F4.1C](#f41c), [F4.1E](#f41e), [F4.1F](#f41f) | FIXED |
| `autoAssignOrder($order_data, $request_data)` *(dans PaymentController)* | `API/PaymentController.php` (via `use OrderTrait;`) | Attribution automatique après paiement confirmé (online/wallet) | [F4.1F](#f41f) | FIXED |
| `walletTransactionCompleted($order_id)` | `PaymentTrait.php` | Crédite wallet à `completed`, lit désormais la valeur déjà figée + filet legacy | [AUDIT-01](#audit-01), [F4.1C](#f41c), [F4.1D](#f41d) | FIXED |
| `walletTransactionCancelled($order_id)` | `PaymentTrait.php` | Gère remboursement/commission à l'annulation (formule différente) | [AUDIT-01](#audit-01) | VALID (non modifiée) |
| `getPayment()` | `User.php` | Relation hasManyThrough Order→Payment pour les gains livreur | [F4.1D](#f41d) | FIXED |
| `getList()` (order-list) | `API/OrderController.php` | Liste des commandes, via `OrderResource` | [AUDIT-01](#audit-01) section H | VALID |
| `getDetail()` (order-detail) | `API/OrderController.php` | Détail commande, via `OrderDetailResource` (expose déjà `delivery_man_commission`) | [AUDIT-00](#audit-00) | VALID |
| `orderStatusUpdate()` | `API/OrderController.php` | Change juste `order.status`, **aucun calcul** | [AUDIT-01](#audit-01) section C | VALID |
| `nearByDeliveryman($result, $request_data)` | `OrderTrait.php` | Diffuse `new_order_requested` aux livreurs proches (**bidding uniquement**, `bid_type===1`) | [AUDIT-01](#audit-01) section K, [F4.1E](#f41e) | VALID |
| `autoAssignOrder($order_data, $request_data)` | `OrderTrait.php` | Assigne directement le 1er livreur éligible, statut→`courier_assigned`, aucune notification propre (passe par `saveOrderHistory`) | [AUDIT-01](#audit-01), [F4.1E](#f41e) | VALID |
| `saveOrderHistory($data)` | `helper.php` | Log historique + déclenche `CommonNotification`/`OrderNotification` selon `history_type` | [AUDIT-01](#audit-01) section K | VALID |
| `acceptBidRequest()` | `OrderController.php` | Accepte un bid, écrit `order.total_amount`/`order.fixed_charges` depuis `bid_amount` — **ne resynchronise jamais `payment.total_amount`** | [AUDIT-01](#audit-01) section L | OPEN (bidding exclu) |
| `store()` (order-save) | `OrderController.php` | Création/MAJ commande ; force `status=pending` si `payment_type=online` ; sinon statut au choix du client | [AUDIT-02](#audit-02), [F4.1E](#f41e) | OPEN (wallet) |
| `assignOrder()` (assign-order-update) | `OrderController.php` | Un livreur "réclame" une commande `create` non-bid | [AUDIT-01](#audit-01) | VALID |

---

## INDEX PAR ENDPOINT API

| Endpoint | Controller::méthode | Rôle | Données financières | Conclusions connues |
|---|---|---|---|---|
| `POST /api/payment-save` | `API\PaymentController::paymentSave` | Crée/MAJ Payment | `total_amount`, `admin_commission`, `delivery_man_fee`, `delivery_man_commission`, `delivery_man_tip` | Depuis F4.1C : calcule et fige la commission ici. Depuis F4.1E : le déclenchement `online`→`create`/`autoAssignOrder` a été déplacé APRÈS ce calcul. WALLET non concerné par cette fonction (aucun déclencheur ici). |
| `POST /api/order-update/{id}` | `Controllers\OrderController::update` | Transition de statut commande (tous statuts, y compris `completed`/`cancelled`) | Déclenche `walletTransactionCompleted`/`walletTransactionCancelled` | C'est le VRAI endpoint utilisé à chaque étape du cycle de vie, pas `order-status/{id}`. |
| `POST /api/order-status/{id}` | `API\OrderController::orderStatusUpdate` | Change juste `status` | Aucune | Ne fait **aucun** calcul financier. Ne pas confondre avec `order-update/{id}`. |
| `GET /api/order-list` | `API\OrderController::getList` | Liste commandes du user courant | `OrderResource.total_amount` + `OrderResource.delivery_man_commission` (F4.1G) | `delivery_man_commission` exposé depuis F4.1G, lecture directe via `$this->payment`, aucun calcul, aucun fallback `total_amount`. |
| `GET /api/order-detail` | `API\OrderController::getDetail` | Détail d'une commande (paramètre `id`, pas `order_id`) | `OrderDetailResource.delivery_man_commission` | Exposé depuis avant le début de cette série d'audits. Valeur fiable seulement si `status==completed` (avant, colonne DB = 0 par défaut, trompeur). Vérifié en LIVE sur `hub.veloxi.fr` (commande #90, HTTP 200, valeur DB=API=3.4958). |
| `GET /api/payment-list` | `API\PaymentController::getList` | Liste des paiements | `PaymentResource` — lecture directe des colonnes, **aucun recalcul** | Peut renvoyer une commande non-`completed` si `?type=earning` n'est pas passé (filtre optionnel). |
| `POST /api/order-save` | `Controllers\OrderController::store` | Création/MAJ commande | `orders.total_amount`, déclenche `nearByDeliveryman`/`autoAssignOrder` | Pour `online` : `status` forcé à `pending`. Pour `wallet`/`cash` : `status` = ce que le client envoie → peut être `create` immédiatement. |
| `POST /api/assign-order-update` | `Controllers\OrderController::assignOrder` | Un livreur réclame une commande `create` | — | Flux non-bid, non-auto-assign. |
| `POST /api/apply-bid` | `Controllers\OrderController::applyBidOrder` | Livreur propose un bid | `order_bids.bid_amount` | Bidding — exclu du flux standard. |
| `POST /api/order-bid-respond` | `Controllers\OrderController::acceptBidRequest` | Accepte un bid | Écrit `order.total_amount`/`fixed_charges` | Ne touche jamais `payment.total_amount` — risque de désynchronisation documenté. |
| `POST /api/save-external-order` | `API\RestApiController::store` | Webhook commande externe (Rest API Key) | `rest_key` vs `api_token` (body) | Non lié à Sanctum, non lié à `order-detail`. |
| `POST /api/new-login` | `API\UserController::newlogin` | Authentification, émission token Sanctum | — | Mécanisme légitime utilisé pour les tests API en environnement local/live. |

---

## AUDIT-00 — Exposition initiale de `delivery_man_commission` (pré-existante)

### Date / phase
Avant le début de cette série d'audits (déjà présent dans `git diff` au premier message de la conversation).

### Sujet
Ajout du champ `delivery_man_commission` dans la réponse de `GET /api/order-detail`.

### Fichiers concernés
`app/Http/Resources/OrderDetailResource.php`

### Fonctions concernées
`OrderDetailResource::toArray()`

### Endpoints concernés
`GET /api/order-detail`

### Question étudiée
Exposer le gain livreur déjà stocké en DB dans la réponse API order-detail.

### Faits confirmés dans le code
Ligne ajoutée : `'delivery_man_commission' => optional($this->payment)->delivery_man_commission,` (juste après `payment_status`).

### Conclusion
Modification triviale d'une ligne, testée localement (DBngin, base `veloxi_local_test`, dump `DB-0508.sql`) puis en LIVE sur `hub.veloxi.fr` (commande #90 : DB=API=3.4958, HTTP 200).

### Décision prise
Déployée manuellement en cPanel par l'utilisateur (upload manuel du fichier, backup `OrderDetailResource_BACKUP_2026-08-30.php` recommandé).

### Risques connus
Avant `completed`, la colonne DB vaut `0` par défaut (pas `null`) → risque d'affichage trompeur si ce champ est un jour utilisé côté Flutter avant complétion (voir AUDIT-01 section I).

### Modifications effectuées depuis cet audit
Aucune sur ce fichier précis dans les phases suivantes.

### Statut
**VALID** — déployée et vérifiée en production.

Tags: `delivery_man_commission` `order-detail` `OrderDetailResource` `payment_status`

---

## AUDIT-01 — Audit F4.1 : gain livreur avant acceptation (architecture complète)

### Date / phase
F4.1 (avant F4.1C)

### Sujet
Cartographie complète : où/quand `delivery_man_commission` et `admin_commission` sont calculés, disponibilité à chaque statut du cycle de vie, notifications, bidding, architecture recommandée.

### Fichiers concernés
`app/Traits/PaymentTrait.php`, `app/Http/Controllers/OrderController.php`, `app/Http/Controllers/API/OrderController.php`, `app/Http/Resources/OrderResource.php`, `app/Http/Resources/OrderDetailResource.php`, `app/Http/Resources/PaymentResource.php`, `app/Traits/OrderTrait.php`, `app/Helpers/helper.php`, `app/Models/Order.php`, `database/migrations/*payments*`

### Fonctions concernées
`walletTransactionCompleted()`, `walletTransactionCancelled()`, `Controllers\OrderController::update()`, `API\OrderController::orderStatusUpdate()`, `API\OrderController::getList()`, `nearByDeliveryman()`, `autoAssignOrder()`, `saveOrderHistory()`, `Controllers\OrderController::acceptBidRequest()`

### Endpoints concernés
`POST /api/order-update/{id}`, `POST /api/order-status/{id}`, `GET /api/order-list`, `GET /api/order-detail`, `GET /api/payment-list`, `POST /api/order-bid-respond`

### Question étudiée
1. Où/quand la commission est calculée. 2. Disponibilité aux différents statuts. 3. order-list/order-detail avant `completed`. 4. Notifications OneSignal. 5. Bidding. 6. Architecture recommandée.

### Faits confirmés dans le code

**A. Fonction de calcul (avant F4.1C)** : `PaymentTrait::walletTransactionCompleted()`, lignes 284-318 (numérotation avant refactor), formule inline (voir [HISTORIQUE DES COMMISSIONS](#historique-des-commissions)).

**B. Moment du calcul (avant F4.1C)** : uniquement dans `Controllers\OrderController::update()` (route `order-update/{id}`), et seulement si `payment.payment_status=='paid' && order.status=='completed'`. `API\OrderController::orderStatusUpdate()` (route `order-status/{id}`) ne fait **aucun** calcul — juste `$order->status = ...; $order->save();`. Ne pas confondre les deux routes.

**D. Schéma `payments`** : `admin_commission`, `delivery_man_fee`, `delivery_man_commission` = `double`, `nullable`, **`default 0`** (pas `null`).

**E-G. Disponibilité avant `completed`** : le `Payment` existe dès `payment-save` (bien avant l'assignation), mais les 3 colonnes commission restent à `0` (valeur par défaut) jusqu'à `completed`. `order-detail` avant `completed` renverrait donc `0`, potentiellement trompeur (pas `null`).

**H. order-list** : `OrderResource` **n'expose pas du tout** `delivery_man_commission`, à aucun statut — seulement `total_amount` (celui de l'order, pas du payment).

**I. order-detail avant completed** : le `Payment` existe déjà (créé à `payment-save`), donc `optional($this->payment)->delivery_man_commission` renvoie `0` (pas `null`) — DÉCISION prise de ne pas exposer ce champ tel quel avant `completed` sans clarification (voir F4.1B/F4.1C).

**K. Notifications OneSignal** — FAIT AUDITÉ : aucun type littéral `ORDER_ASSIGNED`/`ORDER_TRANSFER` n'existe. Deux mécanismes réels :
1. `OrderTrait::nearByDeliveryman()` — type `new_order_requested`, `id` envoyé **vide** (`''`), aucun montant. **Bidding uniquement** (`bid_type===1`).
2. `saveOrderHistory()` (`helper.php` ~L1656-1701) — type `courier_assigned`/`courier_transfer`, payload = `id` (order id réel), `type`, `subject`, `message` traduit. **Ni `total_amount` ni `delivery_man_commission` dans le payload actuellement**, pour aucune notification.

**L. Bidding** — FAIT AUDITÉ : `acceptBidRequest()` (ligne ~1137) fait `$orderData->total_amount = $orderBid->bid_amount; $orderData->fixed_charges = $orderBid->bid_amount;` — **seule `orders.total_amount` est mise à jour, jamais `payments.total_amount`**. Aucune ligne ne relie `bid_amount` à `admin_commission`/`delivery_man_commission`. Mécanisme financier non garanti cohérent avec l'attribution standard.

**M. Risque de variation du gain pendant la course** — FAIT AUDITÉ : le résultat peut changer entre `courier_assigned` et `completed` pour 3 raisons :
1. `city.commission_type`/`city.admin_commission` lus en direct (pas de snapshot par commande).
2. `orders.total_amount`, `total_weight`, `total_distance`, `extra_charges`, `vehicle_charge` sont tous `$fillable` et réécrivables via `order-update/{id}` sans contrôle.
3. Bidding (voir L).

### Conclusion
Architecture C recommandée : extraire la formule en fonction pure réutilisable, appelée à `payment-save` pour figer le gain, réutilisée (lecture seule) à `completed`.

### Décision prise
Implémentation validée en F4.1C.

### Risques connus
Voir M ci-dessus. Bidding explicitement exclu de toute solution standard.

### Modifications effectuées depuis cet audit
F4.1C, F4.1D, F4.1E (voir [CHANGE LOG TECHNIQUE](#change-log-technique)).

### Statut
**SUPERSEDED** par F4.1C/F4.1D/F4.1E pour les points B/E/F/G (calcul déplacé à payment-save). **VALID** (non modifié) pour H, K, L, M.

Tags: `delivery_man_commission` `admin_commission` `walletTransactionCompleted` `order-update` `order-status` `order-list` `order-detail` `courier_assigned` `new_order_requested` `nearByDeliveryman` `autoAssignOrder` `bidding` `acceptBidRequest` `bid_amount` `OneSignal` `CommonNotification`

---

## AUDIT-02 — Audit ultra ciblé : réutilisation des colonnes `payments` existantes

### Date / phase
Entre F4.1 et F4.1C.

### Sujet
Vérifier si les colonnes existantes (`admin_commission`, `delivery_man_fee`, `delivery_man_commission`) peuvent être remplies dès `payment-save` sans migration, et sans casser les agrégats existants.

### Fichiers concernés
`app/Http/Controllers/API/PaymentController.php`, `app/Http/Controllers/OrderController.php`, `app/Models/User.php`, `app/Http/Controllers/HomeController.php`, `app/Http/Controllers/ReportController.php`, `app/Http/Controllers/API/*ReportController.php` (7 fichiers), `app/Exports/*.php` (7 fichiers)

### Fonctions concernées
`paymentSave()`, `store()` (order-save), `User::getPayment()`, `nearByDeliveryman()`, `autoAssignOrder()`

### Endpoints concernés
`POST /api/payment-save`, `POST /api/order-save`

### Question étudiée
1. Ordre réel création Order → total_amount → payment-save → nearByDeliveryman → courier_assigned. 2. Payment existe-t-il avant la 1ère proposition ? 3. Effets de bord des colonnes déjà remplies. 4. payment-list en danger ? 5. walletTransactionCompleted() adaptable ? 6-7. Annulation/réassignation. 9. Comparaison solution minimale vs `quoted_*`.

### Faits confirmés dans le code

**Ordre d'exécution (avant toute correction)** : `nearByDeliveryman()`/`autoAssignOrder()` sont appelés **synchrone, dans `store()` (order-save)**, indépendamment de `payment-save` (deux appels HTTP séparés, non séquencés par le backend). **Guaranti pour `online`** (statut forcé `pending` tant que `payment-save` n'a pas confirmé `paid`) — **non garanti pour `cash`/`wallet`** (statut = ce que le client envoie directement).

**Effets de bord confirmés — 2 consommateurs CASSÉS si commission non-nulle avant `completed`** :
1. `User::getPayment()` (`app/Models/User.php`) — filtrait uniquement `payment_status=='paid'`, **aucun filtre sur `order.status`**. Utilisé par `DashboardController.php:269` (le dashboard "vos gains" du livreur lui-même !), `UserController.php:672-681`, `DeliverymanController.php:189-200`, `PaymentController.php:190-198`.
2. `HomeController.php:158` — `Payment::sum('delivery_man_commission')`, **aucun filtre du tout**. C'est le KPI admin.

**Consommateurs vérifiés SÛRS** (filtrent déjà `status=='completed'` sur l'order) : `ReportController.php` (2 méthodes), et les 7 contrôleurs `CityByReportController`, `CountryByReportController`, `DeliverymanByReportController`, `OrderReportController`, `DeliverymanReportController`, `AdminEarningReportController`, `UserReportController`.

**payment-list** (`API\PaymentController::getList`) : ne filtre le statut commande que si `?type=earning` est explicitement passé — sans ce paramètre, une commande non-`completed` avec commission pré-remplie apparaîtrait avec un montant.

**wallet côté écriture** : déjà et strictement conditionné par `order.status=='completed'` dans `Controllers\OrderController::update()` — indépendant de la présence d'une valeur dans `delivery_man_commission`. Donc "présence d'un gain calculé ≠ gain déjà gagné" **déjà vrai côté wallet**.

### Conclusion
Solution "réutiliser colonnes existantes" recommandée, à condition explicite de corriger `User::getPayment()` et `HomeController.php:158` en même temps.

### Décision prise
Implémentation en 2 temps : F4.1C (calcul+stockage à payment-save + lecture seule à completed) puis F4.1D (correctifs des 2 consommateurs cassés + fallback legacy).

### Risques connus
`total_admin_comission` (HomeController) partage le même défaut, non corrigé (voir F4.1D).

### Modifications effectuées depuis cet audit
F4.1C, F4.1D.

### Statut
**SUPERSEDED** — remplacé par l'implémentation F4.1C/F4.1D.

Tags: `payment-save` `order-save` `getPayment` `HomeController` `total_delivery_comission` `payment-list` `nearByDeliveryman` `autoAssignOrder` `online` `wallet` `cash`

---

## AUDIT-03 — Consommateurs de `delivery_man_commission` (dashboards/reports)

*(Résultats intégrés dans AUDIT-02 ci-dessus — section "Effets de bord confirmés")*

Tags: `Dashboard livreur` `Dashboard admin` `getPayment` `total_delivery_comission` `total_admin_comission`

---

## AUDIT-04 — F4.1 : formule et disponibilité de `delivery_man_commission`

*(Intégré dans AUDIT-01 ci-dessus)*

---

## AUDIT-05 — Audit `delivery_man_tip` (exhaustif)

### Date / phase
Juste avant F4.1C.

### Sujet
Rôle réel de `delivery_man_tip` : où il est lu/écrit, s'il peut changer après `payment-save`, si la formule complète (fee+tip) peut être figée sans risque.

### Fichiers concernés
`app/Models/Payment.php`, `app/Traits/PaymentTrait.php`, `app/Http/Resources/PaymentResource.php`, `database/migrations/2022_12_06_061753_alter_payments_table.php`

### Fonctions concernées
`walletTransactionCancelled()`, `walletTransactionCompleted()` (avant F4.1C)

### Endpoints concernés
`POST /api/payment-save` (seul point d'entrée possible)

### Question étudiée
Recherche exhaustive `delivery_man_tip`/`tip`/`tips`/`gratuity`/`pourboire`. Moment de création, mutabilité, origine côté client, protection null/0.

### Faits confirmés dans le code

**Recherche exhaustive — 8 occurrences totales, aucune autre forme trouvée** (ni `tips`, ni `gratuity`, ni `pourboire`, même dans les fichiers de langue) :
- `app/Models/Payment.php:16` — `$fillable` (surface d'écriture par mass-assignment)
- `app/Models/Payment.php:26` — cast `double`
- `app/Traits/PaymentTrait.php` — lectures dans `walletTransactionCancelled()` et `walletTransactionCompleted()` (formule + logs `WalletHistory.data['tip']`)
- `app/Http/Resources/PaymentResource.php:36` — exposé dans payment-list
- Migration — schéma (`double`, `nullable`, `default 0`)

**Aucune route, aucun `Controller`, aucune classe `Request` de validation ne mentionne `delivery_man_tip` nulle part.** Pas de fonctionnalité de pourboire post-livraison implémentée.

**Seule fenêtre d'écriture possible** : `API\PaymentController::paymentSave()`, par mass-assignment (`$request->all()`), si le client l'inclut dans le payload — sans validation, sans documentation.

**Peut changer après `payment-save` ?** NON via une route dédiée (aucune n'existe). Seul vecteur théorique : ré-appel non-idempotent de `payment-save` lui-même (risque structurel partagé avec `total_amount`, pas spécifique au tip).

**Peut être `null` ?** OUI (colonne nullable, aucune validation).
**Peut être `0` ?** OUI (valeur par défaut).
**Protection null/0** : `null + x = x` en PHP — pas de crash/NaN possible dans la formule actuelle. Renforcé en F4.1C avec `$payment->delivery_man_tip ?? 0` explicite (au lieu de compter sur la seule coercion implicite).

### Conclusion
`delivery_man_tip` est stable dès `payment-save`, peut être inclus dans `delivery_man_commission` dès le départ, sans séparation `guaranteed_fee` + `tip` nécessaire (condition "jamais modifié après" remplie par le code).

### Décision prise
Formule complète (`delivery_man_fee + delivery_man_tip`) conservée telle quelle et figée dès `payment-save` (F4.1C).

### Risques connus
Aucun nouveau — hérite du risque structurel générique de `payment-save` non-idempotent (déjà documenté pour `total_amount`).

### Modifications effectuées depuis cet audit
F4.1C : `?? 0` ajouté explicitement dans `calculateDeliveryManCommission()`.

### Statut
**VALID**

Tags: `delivery_man_tip` `payment-save` `mass assignment` `PaymentResource` `null coercion`

---

## HISTORIQUE DES COMMISSIONS

### Colonnes concernées
`payment.total_amount`, `city.commission_type`, `city.admin_commission`, `payment.admin_commission`, `payment.delivery_man_fee`, `payment.delivery_man_tip`, `payment.delivery_man_commission`.

### Formule auditée (inchangée depuis l'origine, uniquement déplacée dans le temps)

**Cas `commission_type == 'percentage'`** :
```
admin_commission = payment.total_amount / 100 * city.admin_commission
delivery_man_fee = payment.total_amount - admin_commission
delivery_man_commission = delivery_man_fee + payment.delivery_man_tip
```

**Cas `commission_type == 'fixed'`** (ou toute autre valeur non-`'percentage'`) :
```
admin_commission = city.admin_commission   (valeur brute, non recalculée)
delivery_man_fee = payment.total_amount - admin_commission
delivery_man_commission = delivery_man_fee + payment.delivery_man_tip
```

FAIT AUDITÉ — cette formule est désormais implémentée dans **une seule fonction** : `PaymentTrait::calculateDeliveryManCommission($payment, $order)` (créée F4.1C). Avant F4.1C, elle était dupliquée en inline dans `walletTransactionCompleted()` (et une variante légèrement différente existe toujours dans `walletTransactionCancelled()`, non touchée par cette série d'audits).

### Exemples validés (tests conceptuels + exécution réelle Tinker, sans écriture DB)

| total_amount | commission_type | config | tip | admin_commission | delivery_man_fee | delivery_man_commission |
|---|---|---|---|---|---|---|
| 3.89 | percentage | 23 | 0 | 0.8947 | 2.9953 | 2.9953 |
| 3.89 | percentage | 23 | 1 | 0.8947 | 2.9953 | 3.9953 |
| 3.89 | fixed | 0.89 | 0 | 0.89 | 3.00 | 3.00 |
| 3.89 | percentage | 23 | null | 0.8947 | 2.9953 | 2.9953 (tip traité comme 0, aucune erreur) |

Tags: `delivery_man_commission` `admin_commission` `delivery_man_fee` `delivery_man_tip` `total_amount` `commission_type` `calculateDeliveryManCommission`

---

## MOMENT DU CALCUL

**AVANT F4.1C** : `delivery_man_commission` calculé uniquement à `completed`, dans `walletTransactionCompleted()`.

**APRÈS F4.1C — LOCAL, NON DÉPLOYÉ** : `delivery_man_commission` (et `admin_commission`, `delivery_man_fee`) calculé et **stocké dès `payment-save`**. `walletTransactionCompleted()` ne recalcule plus — lit `$payment->admin_commission`/`$payment->delivery_man_commission` déjà figés.

**APRÈS F4.1E — LOCAL, NON DÉPLOYÉ** : pour `payment_type=online`, l'ordre d'exécution dans `paymentSave()` a été corrigé pour garantir que le calcul de commission a lieu **avant** tout déclenchement `status=create`/`autoAssignOrder`. Pour `payment_type=wallet`, ce n'est **toujours pas garanti** (le déclencheur vit dans `order-save`, un appel HTTP séparé — voir [SÉQUENCEMENT CONNU](#séquencement-connu)).

**⚠️ IMPORTANT — À ce jour, aucune de ces modifications (F4.1C/F4.1D/F4.1E) n'a été déployée en production. Tout est LOCAL uniquement**, dans le répertoire de travail `~/Documents/Veloxi/backup/ftp` (`git status` : fichiers modifiés non commités, non poussés, non uploadés en cPanel).

Tags: `payment-save` `walletTransactionCompleted` `LOCAL` `NON DÉPLOYÉ`

---

## EFFETS DE BORD DÉCOUVERTS

### `User::getPayment()`
**Ancien problème** (FAIT AUDITÉ, AUDIT-02) : filtrait `payment_status=='paid'` sans jamais vérifier `order.status=='completed'`. Affectait 4 consommateurs, dont le dashboard "vos gains" du livreur lui-même.
**Correction F4.1D** (DÉCISION appliquée) : ajout de `->where('orders.status', 'completed')` sur la relation `hasManyThrough`.
**Statut** : FIXED (localement).

### `HomeController` — KPIs
**`total_delivery_comission`** : corrigé F4.1D — filtré désormais via `Payment::whereHas('order', fn($q) => $q->where('status','completed'))->sum(...)`.
**`total_admin_comission`** (ligne juste au-dessus, non modifiée) : RISQUE identifié — même défaut exact (`Payment::sum('admin_commission')`, aucun filtre), **volontairement non corrigé** dans cette phase (hors périmètre demandé). **Reste à traiter.**
**Statut** : `total_delivery_comission` = FIXED. `total_admin_comission` = **OPEN**.

Tags: `getPayment` `HomeController` `total_delivery_comission` `total_admin_comission` `Dashboard livreur` `Dashboard admin`

---

## LEGACY PAYMENTS

### Contexte
Les commandes créées AVANT le futur déploiement de F4.1C peuvent avoir un `Payment` existant dont les 3 colonnes commission n'ont jamais été calculées (valeur par défaut `0`).

### Fallback ajouté (F4.1D), dans `walletTransactionCompleted()`

Signature legacy (4 champs, DÉCISION validée après démonstration) :
```php
$isLegacyUncalculatedPayment =
    $payment->total_amount > 0
    && $payment->admin_commission == 0
    && $payment->delivery_man_fee == 0
    && $payment->delivery_man_commission == 0;
```

### Pourquoi cela ne confond jamais un vrai gain à 0 — FAIT DÉMONTRÉ
Par construction de la formule : `delivery_man_fee = total_amount - admin_commission`. Pour que `delivery_man_fee == 0` avec `total_amount > 0`, il faut nécessairement `admin_commission == total_amount` — donc `admin_commission` est alors forcément **non nul**. Il est donc structurellement impossible qu'un Payment réellement calculé ait ses 3 colonnes à 0 simultanément tant que `total_amount > 0`. Vérifié explicitement contre : commission à 100 %, commission fixe égale au total, `total_amount = 0` (exclu par la condition elle-même).

**Interdiction respectée** : la condition naïve `if ($payment->delivery_man_commission == 0)` seule n'a jamais été utilisée.

### Comportement
Si legacy détecté → `calculateDeliveryManCommission()` appelée une fois, colonnes remplies, flux `completed` normal poursuivi (wallet crédité avec la valeur tout juste calculée). Ne s'exécute que dans `walletTransactionCompleted()`, donc uniquement à `completed` — jamais en lecture API, jamais pour `cancelled`.

### Risque connu non couvert
Les commandes déjà passées à `completed` **avant** le déploiement de F4.1D (pas seulement "en cours") ne sont pas concernées par ce fallback — leurs `payments` resteront à 0 sans recalcul rétroactif, sauf backfill manuel séparé.

Tags: `legacy` `walletTransactionCompleted` `isLegacyUncalculatedPayment` `fallback`

---

## DELIVERY_MAN_TIP

*(Voir [AUDIT-05](#audit-05) ci-dessus pour le détail complet — ne pas refaire cet audit.)*

Résumé : aucune fonctionnalité active de pourboire post-livraison trouvée · `delivery_man_tip` default 0 · nullable · mass assignable uniquement via `payment-save` · aucune route dédiée ne le modifie ensuite · peut être inclus dans `delivery_man_commission` dès le départ (décision appliquée F4.1C).

Tags: `delivery_man_tip` `payment-save`

---

## NOTIFICATIONS

*(Voir [AUDIT-01](#audit-01) section K pour le détail complet — ne pas refaire cet audit.)*

Résumé des faits établis :
- `new_order_requested` (`OrderTrait::nearByDeliveryman()`) — **bidding uniquement**, `id` vide, aucun montant.
- `courier_assigned`/`courier_transfer` (`saveOrderHistory()`, `helper.php`) — `id` réel, aucun montant (`total_amount` ni `delivery_man_commission`).
- `CommonNotification` (`app/Notifications/CommonNotification.php`) — payload générique : `id`, `type`, `subject`, `message`. Pas de champ dédié au montant actuellement.
- `OrderNotification` mentionnée comme envoyée en parallèle de `CommonNotification` dans `saveOrderHistory()`, non auditée en détail (classe distincte, contenu non inspecté ligne par ligne).
- **Aucune modification de notification n'a été faite dans aucune phase** — explicitement hors périmètre à chaque fois.

Tags: `new_order_requested` `courier_assigned` `courier_transfer` `CommonNotification` `OrderNotification` `saveOrderHistory` `OneSignal`

---

## BIDDING — EXCLU DU FLUX STANDARD

FAIT AUDITÉ (AUDIT-01 section L) : `Controllers\OrderController::acceptBidRequest()` fait :
```php
$orderData->total_amount = $orderBid->bid_amount;
$orderData->fixed_charges = $orderBid->bid_amount;
$orderData->save();
```
**`payments.total_amount` n'est jamais resynchronisé avec `bid_amount`.** Aucune ligne de code ne relie `bid_amount` à `admin_commission` ou `delivery_man_commission`. À `completed`, la formule standard s'applique telle quelle sur `payment.total_amount` — potentiellement différent du montant réellement négocié.

### Conclusion
**NE PAS utiliser l'architecture standard des gains (F4.1C/F4.1D/F4.1E) pour le bidding tant que ce flux n'a pas été corrigé/audité séparément.** Explicitement exclu de TOUTES les phases F4.1C à F4.1E.

Tags: `bidding` `acceptBidRequest` `bid_amount` `OrderBid`

---

## SÉQUENCEMENT CONNU

### Dernier résultat (F4.1E)

**ONLINE** — FIXED (localement) : le bloc `status='create'` + `autoAssignOrder()` a été déplacé dans `paymentSave()` pour s'exécuter **après** `DB::commit()` du bloc Payment+commission. Garanti car `order-save` force toujours `status=pending` pour `payment_type=online` (aucun autre chemin ne peut le faire passer à `create`).

**WALLET — RÉSOLU EN F4.1F** : `Controllers\OrderController::store()` force désormais `status='pending'` pour `online` ET `wallet`. `PaymentController::paymentSave()` porte désormais un mécanisme d'activation unifié (`$isWalletPaid || $isOnlinePaid`) qui fait passer l'Order à `create` uniquement après succès du bloc Payment+commission, avec `order.payment_id` déjà renseigné avant cette activation. Voir [F4.1F](#f41f) pour le détail complet.

### Statut
`ONLINE` = FIXED (local, F4.1E). `WALLET` = **FIXED (local, F4.1F)**.

Tags: `séquencement` `payment-save` `order-save` `online` `wallet` `autoAssignOrder` `status create`

---

## F4.1C — Implémentation : gain figé à payment-save

### Date / phase
F4.1C

### Sujet
Extraire la formule de commission en fonction unique réutilisable, la faire calculer et stocker dès `payment-save`, adapter `walletTransactionCompleted()` pour lire la valeur figée au lieu de recalculer.

### Fichiers concernés
`app/Traits/PaymentTrait.php`, `app/Http/Controllers/API/PaymentController.php`

### Fonctions concernées
`calculateDeliveryManCommission()` (créée), `paymentSave()` (modifiée), `walletTransactionCompleted()` (modifiée)

### Endpoints concernés
`POST /api/payment-save`

### Question étudiée
Comment déplacer le calcul de commission de `completed` vers `payment-save`, sans dupliquer la formule.

### Faits confirmés dans le code
Voir [HISTORIQUE DES COMMISSIONS](#historique-des-commissions) pour la formule exacte. `PaymentController` ne faisait initialement pas `use PaymentTrait;` (ajouté).

### Conclusion / Décision prise
- `calculateDeliveryManCommission($payment, $order): array` créée dans `PaymentTrait.php` — pure, sans DB write, sans wallet, sans changement de statut. Retourne `['admin_commission'=>.., 'delivery_man_fee'=>.., 'delivery_man_commission'=>..]`.
- `paymentSave()` : appel juste après `Payment::updateOrCreate(...)`, écrit les 3 colonnes, `$result->save()`.
- `walletTransactionCompleted()` : ne recalcule plus — lit `$payment->admin_commission ?? 0` (réutilisé pour la branche `cash` du wallet), et `$payment->delivery_man_commission` déjà stocké (inchangé plus bas dans la fonction).

### Risques connus
Commandes déjà en cours au moment du déploiement (Payment existant, jamais calculé) → wallet créditerait `0` sans le fallback → traité en F4.1D.

### Modifications effectuées depuis cet audit
F4.1D (fallback legacy + ajustement mineur des commentaires), F4.1E (réordonnancement dans `paymentSave()`, le bloc commission lui-même non modifié).

### Statut
**FIXED** (implémenté et validé localement — 4 cas de test conceptuels + Tinker, `php -l` OK). **NON DÉPLOYÉ.**

Tags: `calculateDeliveryManCommission` `paymentSave` `walletTransactionCompleted` `PaymentTrait` `LOCAL`

---

## F4.1D — Sécurisation agrégats + commandes legacy

### Date / phase
F4.1D

### Sujet
Corriger les 2 consommateurs cassés identifiés en AUDIT-02 (`User::getPayment()`, `HomeController` KPI), ajouter un filet de sécurité pour les Payments legacy jamais calculés.

### Fichiers concernés
`app/Models/User.php`, `app/Http/Controllers/HomeController.php`, `app/Traits/PaymentTrait.php`

### Fonctions concernées
`getPayment()`, KPI `total_delivery_comission`, `walletTransactionCompleted()` (fallback legacy)

### Endpoints concernés
Aucun directement — corrections de lecture (dashboards internes).

### Question étudiée
Voir [EFFETS DE BORD DÉCOUVERTS](#effets-de-bord-découverts) et [LEGACY PAYMENTS](#legacy-payments) ci-dessus pour le détail complet.

### Faits confirmés / Conclusion / Décision
Voir sections dédiées ci-dessus (évite la duplication).

### Risques connus
`total_admin_comission` (HomeController) non corrigé — même défaut, signalé, hors périmètre de cette phase.

### Modifications effectuées depuis cet audit
F4.1E (réordonnancement `paymentSave()`, sans rapport avec ces 3 fichiers — non re-modifiés en F4.1E).

### Statut
**FIXED** (localement) pour `getPayment()` et `total_delivery_comission`. **OPEN** pour `total_admin_comission`. **NON DÉPLOYÉ.**

Tags: `getPayment` `HomeController` `legacy` `isLegacyUncalculatedPayment` `total_admin_comission`

---

## F4.1E — Garantir le gain figé avant proposition/attribution

### Date / phase
F4.1E

### Sujet
Garantir que, pour une commande standard (hors bidding), `Payment` + `delivery_man_commission` existent AVANT tout déclencheur rendant la commande visible au Driver (`nearByDeliveryman`, `autoAssignOrder`, `new_order_requested`, `courier_assigned`, etc.).

### Fichiers concernés
`app/Http/Controllers/API/PaymentController.php` (seul fichier réellement modifié). `app/Http/Controllers/OrderController.php` (diff proposé, **non appliqué**).

### Fonctions concernées
`paymentSave()` (réordonnancement interne)

### Endpoints concernés
`POST /api/payment-save`, `POST /api/order-save` (analysé, non modifié)

### Question étudiée
Cartographie exacte de l'ordre d'exécution dans `paymentSave()` ; identification de tous les déclencheurs ; correction minimale ; cas WALLET spécifique ; atomicité/échec.

### Faits confirmés dans le code
Voir [SÉQUENCEMENT CONNU](#séquencement-connu) ci-dessus pour le détail complet.

**Bug préexistant découvert (non corrigé, hors périmètre)** : `API\PaymentController` n'utilise pas `OrderTrait` — l'appel `$this->autoAssignOrder($result)` dans le bloc `online` provoquerait une erreur fatale PHP (`Call to undefined method`) si jamais atteint (online + `auto_assign=1`). Ce bug existait déjà avant F4.1E ; le réordonnancement ne l'aggrave pas (effet de bord positif : le Payment+commission sont désormais persistés avant ce crash potentiel, alors qu'avant rien n'était créé).

### Conclusion
Pour ONLINE : correction suffisante et contenue dans `PaymentController.php` seul. Pour WALLET : correction nécessite `OrderController.php`, hors fichier autorisé cette phase → **arrêt avant modification**, diff proposé uniquement.

### Décision prise
Relocation du bloc `is_online` (statut→`create` + `autoAssignOrder`) pour s'exécuter après `DB::commit()` du bloc Payment+commission, dans `paymentSave()`. Renommage de `$result`→`$onlineOrder` dans ce bloc (nécessaire pour éviter une collision avec `$result` = Payment).

### Risques connus
WALLET reste non garanti. Bug préexistant `autoAssignOrder()` non corrigé.

### Modifications effectuées depuis cet audit
Aucune (dernière phase de code à ce jour).

### Statut
**OPEN** (WALLET) / **FIXED localement** (ONLINE). **NON DÉPLOYÉ.**

**READY FOR EXPOSURE (verdict de cette phase) : NON** — bloqué par le cas WALLET.

Tags: `paymentSave` `séquencement` `online` `wallet` `autoAssignOrder` `status create` `onlineOrder`

---

## F4.1F — Finaliser le séquencement WALLET + corriger autoAssignOrder online

### Date / phase
F4.1F

### Sujet
Étendre l'invariant "Payment + commission + payment_id existent avant proposition Driver" au flux WALLET (jusqu'ici non couvert par F4.1E), et corriger l'appel `autoAssignOrder()` non résolu dans `PaymentController`.

### Fichiers concernés
`app/Http/Controllers/OrderController.php`, `app/Http/Controllers/API/PaymentController.php`

### Fonctions concernées
`store()` (order-save), `paymentSave()`, `autoAssignOrder()` (réutilisée via trait, non modifiée)

### Endpoints concernés
`POST /api/order-save`, `POST /api/payment-save`

### Question étudiée
1. Le patch `OrderController.php` seul (online+wallet→pending) suffit-il ? 2. Quel code active réellement une commande wallet payée ? 3. `autoAssignOrder()` est-elle réellement appelable depuis `PaymentController` ? 4. `order.payment_id` doit-il être renseigné avant l'activation ?

### Faits confirmés dans le code

**FAIT** : avant cette phase, **aucun code** ne faisait jamais passer une commande `wallet` de `pending` à `create`. Le bloc d'activation de `paymentSave()` (post-F4.1E) était strictement gardé par `$data['is_online'] == true`. Confirmé par relecture ciblée des lignes 33-124 de `paymentSave()` — pas de nouvel audit exhaustif nécessaire, juste vérification directe.

**FAIT** : `autoAssignOrder()` (définie dans `App\Traits\OrderTrait`) n'a **aucune dépendance interne** (`$this->`) vers d'autres méthodes du trait — utilise seulement `AppSetting`, `User`, `Order` (déjà importés dans `PaymentController.php`) et les fonctions globales `convertUnitvalue()`/`saveOrderHistory()` (déjà utilisées avec succès dans ce même fichier).

**FAIT** : aucune collision de nom entre les méthodes de `OrderTrait`, `PaymentTrait` et les méthodes propres de `PaymentController`.

**FAIT (vérifié par réflexion PHP, sans écriture DB)** : après ajout de `use PaymentTrait, OrderTrait;`, la classe `PaymentController` charge sans erreur et expose bien `autoAssignOrder`, `calculateDeliveryManCommission`, `paymentSave`.

### Conclusion
Le patch `OrderController.php` seul aurait bloqué les commandes wallet en `pending` définitivement. Un mécanisme d'activation complet était nécessaire côté `paymentSave()`.

### Décision prise

**A. `OrderController.php::store()`** — `online` ET `wallet` forcent désormais `status='pending'` à la création (au lieu de `online` seul) :
```php
$data['status'] = in_array($data['payment_type'] ?? null, ['online', 'wallet'])
    ? 'pending'
    : ($data['status'] ?? null);
```

**B. `PaymentController.php`** — ajout `use App\Traits\OrderTrait;` + `use PaymentTrait, OrderTrait;` (OPTION A retenue — cohérente avec le pattern déjà utilisé par `Controllers\OrderController`).

**C. `PaymentController.php::paymentSave()`** — le bloc d'activation (ex-`is_online` uniquement) est unifié pour couvrir `online` ET `wallet`, et déplacé après le rattachement de `order.payment_id` :
```php
$order = Order::find($result->order_id);
$order->payment_id = $result->id;
$order->save();

$isWalletPaid = $result->payment_type == 'wallet' && $result->payment_status == 'paid';
$isOnlinePaid = isset($data['is_online']) && $data['is_online'] == true && $result->payment_status == 'paid';

if (($isWalletPaid || $isOnlinePaid) && $order) {
    $order->status = 'create';
    $order->save();
    saveOrderHistory([...]);
    if ($app_setting && $app_setting->auto_assign == 1) {
        $this->autoAssignOrder($order);
    }
}
```

**D. `order.payment_id`** — désormais assigné et sauvegardé **avant** toute activation/notification (résout OP-09/le point bloquant identifié en F4.1E pour le futur usage d'`order.payment` dans `OrderResource`/notifications).

**Cash** : non touché, aucune règle modifiée (hors périmètre).
**Bidding** : non touché (`acceptBidRequest()`, `bid_amount`, `nearByDeliveryman()` bidding — intacts).

### Nouvel ordre d'exécution (ONLINE et WALLET, identique)
1. Order créé en `pending` (order-save)
2. `payment-save` : vérif solde (wallet)
3. `DB::beginTransaction()`
4. `Payment::updateOrCreate`
5. `calculateDeliveryManCommission()` + sauvegarde
6. Logique wallet ledger
7. `DB::commit()` (ou rollback + `return` immédiat — Order reste `pending`)
8. `order.payment_id` renseigné + sauvegardé
9. Statut Order → `create` (si wallet payé OU online payé — jamais pour cash)
10. `saveOrderHistory`
11. `autoAssignOrder()` si `auto_assign==1`
12. Réponse API

### Risques connus
Aucun nouveau. `total_admin_comission` (OP-03) toujours non corrigé, hors périmètre de cette phase.

### Modifications effectuées depuis cet audit
Aucune (dernière phase de code à ce jour).

### Statut
**FIXED** (localement) — WALLET et ONLINE couverts par le même invariant. `autoAssignOrder()` réellement appelable. **NON DÉPLOYÉ.**

**READY FOR EXPOSURE : OUI** — pour ONLINE et WALLET, `Payment` + `order.payment_id` + `delivery_man_commission` existent garantis avant toute activation/proposition Driver, et `autoAssignOrder()` ne peut plus provoquer d'erreur de méthode indéfinie.

Tags: `paymentSave` `store` `wallet` `online` `autoAssignOrder` `OrderTrait` `payment_id` `delivery_man_commission` `isWalletPaid` `isOnlinePaid`

---

## F4.1G — OrderResource / order-list financial exposure

### Date / phase
F4.1G

### Sujet
Exposer `delivery_man_commission` dans `GET /api/order-list` (jusqu'ici absent de `OrderResource`, contrairement à `OrderDetailResource`).

### Fichiers concernés
`app/Http/Resources/OrderResource.php`

### Fonctions concernées
`OrderResource::toArray()`

### Endpoints concernés
`GET /api/order-list`

### Question étudiée
Ajouter le champ sans recalcul, sans fallback `total_amount`, en préservant `null`/`0`, sans provoquer de N+1.

### Faits confirmés dans le code
`total_amount` reste un attribut brut de l'Order (`$this->total_amount`, inchangé). `payment_type`/`payment_status` utilisaient déjà `optional($this->payment)->...` — la relation `Order::payment()` (`belongsTo`, `Order.php:106`) était donc déjà accédée deux fois dans ce fichier, sans eager-loading dans `API\OrderController::getList()` (pas de `->with('payment')`). Ajouter `delivery_man_commission` via ce même `$this->payment` ne déclenche **aucune requête SQL supplémentaire** (relation Eloquent mémorisée par instance) — aucun N+1 nouveau introduit, le lazy-loading existant n'est pas aggravé.

### Conclusion
Même pattern exact que `OrderDetailResource.php` (AUDIT-00) — `optional($this->payment)->delivery_man_commission`, aucun calcul, `null` si Payment absent, `0` préservé si valeur réelle.

### Décision prise
```diff
             'payment_type'                   => optional($this->payment)->payment_type,
             'payment_status'                 => optional($this->payment)->payment_status,
+            'delivery_man_commission'        => optional($this->payment)->delivery_man_commission,
             'payment_collect_from'           => $this->payment_collect_from,
```
Aucune autre ligne modifiée. Aucun filtrage par rôle (client/driver) ajouté — champ additionnel simple, comme demandé.

### Risques connus
N+1 latent **préexistant** (non lié à cette phase) : `payment_type`/`payment_status` déclenchaient déjà une requête lazy par commande dans `order-list`. Optimisation possible via `->with('payment')` dans `Order::myOrder()`/`getList()` — non appliquée ici (hors déclencheur de cette phase, aucune régression introduite).

### Modifications effectuées depuis cet audit
Aucune (dernière phase à ce jour).

### Statut
**FIXED** (localement). **NON DÉPLOYÉ.**

Tags: `OrderResource` `order-list` `delivery_man_commission` `payment_id` `payment` `driver earning` `optional`

---

## F4.1H — Driver notification earning exposure

### Date / phase
F4.1H

### Sujet
Ajouter le gain réel déjà figé (`delivery_man_commission`) à la notification Driver du flux standard (`courier_assigned`), en texte visible et en donnée structurée, sans aucun calcul.

### Fichiers concernés
`app/Helpers/helper.php` (`saveOrderHistory()`), `app/Notifications/CommonNotification.php` (`toOneSignal()`)

### Fonctions concernées
`saveOrderHistory()`, `CommonNotification::toOneSignal()`. Non modifiées : `OrderNotification::toArray()` (transmet déjà `$this->data` tel quel, aucun changement nécessaire).

### Endpoints concernés
Aucun endpoint HTTP direct — déclenché en interne par `autoAssignOrder()` (F4.1F) et par toute transition `order-update`/`assign-order-update` vers `courier_assigned`.

### Question étudiée
Quelle est la première vraie notification Driver du flux standard (hors bidding) ? Comment y injecter `delivery_man_commission` sans dupliquer de calcul, sans casser les autres consommateurs (client, bidding, admin, withdraw) ?

### Faits confirmés dans le code (lecture ciblée, pas de nouvel audit exhaustif)

**`saveOrderHistory()`** (`helper.php:802-1707`, lue intégralement pour la première fois dans cette phase) :
- `case 'create':` (ligne 959) → `$sendTo = removeValueFromArray(['admin', 'client'], $user_type);` — **ne notifie jamais le livreur**. La visibilité `create` reste passive (order-list, F4.1G).
- `case 'courier_assigned':` (ligne 1164) → `$sendTo = ['client', 'delivery_man'];` — **c'est la première vraie notification Driver du flux standard**.
- Boucle finale (ligne 1663-1706) : pour `$send == 'delivery_man'`, `$notification_data['message']` est réécrit avec `message.courier_assigned_history.delivery_man`, puis `$user->notify(new OrderNotification($notification_data)); $user->notify(new CommonNotification(...))`.
- `id` transmis = `$data['order']->id` (id réel, jamais vide) — confirmé différent du cas bidding (`nearByDeliveryman()`, `id=''`, non touché).
- `$data['order']` = `Order::with('client')->find($order_id)` — `payment` non eager-loadée mais résout correctement grâce à `order.payment_id` déjà garanti par F4.1F.

**`OrderNotification::toArray()`** : retourne `$this->data` intégralement (persisté en DB via canal `database`) — toute nouvelle clé du tableau source y apparaît automatiquement, sans modification du fichier.

**`CommonNotification::toOneSignal()`** : ne transmettait explicitement au push OneSignal (`additionalData`) que `id` et `type` via `->setData(...)` — une clé supplémentaire dans `$this->data` n'atteignait PAS le payload push réel sans ajout explicite.

**`getPriceFormat()`** (`helper.php:761`, déjà utilisé pour ce même champ dans tous les Exports) : convertit `null` en `0` en interne — **la décision d'afficher ou non la ligne de gain est donc faite AVANT l'appel** (`!== null` explicite), jamais déléguée à ce helper.

**i18n** : projet en 4 locales (`ar`, `en`, `fr`, `ne`). Ajouter une clé de traduction propre aurait nécessité de modifier les 4 fichiers → **arrêt explicite sur ce point précis, comme demandé** ; libellé français "Votre gain : " utilisé en dur (cohérent avec `DEFAULT_LANGUAGE=fr`), sans toucher aux fichiers de langue.

### Conclusion
2 fichiers suffisent, aucun calcul dupliqué, source unique = `payment.delivery_man_commission` (même colonne que order-list/order-detail/wallet/payment-list).

### Décision prise
- `helper.php`, case `'delivery_man'` de `saveOrderHistory()` : si `optional($data['order']->payment)->delivery_man_commission !== null`, ajoute `"\n\nVotre gain : " . getPriceFormat($valeur)` au message existant (jamais remplacé), et ajoute la clé brute `delivery_man_commission` à `$notification_data` (donc au payload `OrderNotification` en DB).
- `CommonNotification.php` : transmet désormais aussi `delivery_man_commission` (valeur brute numérique ou `null`) dans `additionalData` du push OneSignal, pour tous les types de notification (harmless `null` pour les types non concernés — bidding, admin, withdraw).
- `courier_transfer` (réassignation) : **volontairement non touché**, hors périmètre demandé.
- Bidding (`nearByDeliveryman()`) : code totalement séparé, non touché, non audité à nouveau.

### Risques connus
Libellé "Votre gain" en dur en français uniquement — pas de traduction pour `ar`/`en`/`ne`. À traiter si l'app est réellement multilingue en production (signalé, non bloquant pour cette phase Laravel-only).

### Modifications effectuées depuis cet audit
Aucune (dernière phase à ce jour).

### Statut
**FIXED** (localement). **NON DÉPLOYÉ.**

Tags: `notification` `OneSignal` `CommonNotification` `OrderNotification` `courier_assigned` `new_order_requested` `delivery_man_commission` `autoAssignOrder` `saveOrderHistory` `getPriceFormat`

---

## POINTS OUVERTS

| ID | Sujet | Fichier/Fonction | Priorité | Bloquant | Statut |
|----|-------|------------------|----------|----------|--------|
| OP-01 | Séquencement payment-save / proposition Driver — WALLET | `OrderController.php::store()`, `PaymentController.php::paymentSave()` | Haute | Non (corrigé F4.1F) | FIXED (local) |
| OP-02 | Séquencement payment-save / proposition Driver — ONLINE | `PaymentController.php::paymentSave()` | Haute | Non (déjà corrigé) | FIXED (local) |
| OP-03 | `total_admin_comission` non filtré par statut completed | `HomeController.php` (KPI, ligne voisine de celle corrigée) | Moyenne | Non | OPEN |
| OP-04 | Exposition `delivery_man_commission` dans `OrderResource`/`order-list` | `OrderResource.php` | Moyenne | Oui pour l'objectif produit final | OPEN (volontairement non fait) |
| OP-05 | Notification de proposition sans montant | `saveOrderHistory()`, `CommonNotification` | Moyenne | Oui pour l'objectif produit final | OPEN (volontairement non fait) |
| OP-06 | Intégration Flutter "Votre gain" | Hors Laravel | Moyenne | Oui pour l'objectif produit final | OPEN (hors périmètre Laravel) |
| OP-07 | Bidding — désynchronisation `bid_amount`/`payment.total_amount` | `OrderController.php::acceptBidRequest()` | Moyenne | Exclu volontairement du flux standard | OPEN |
| OP-08 | Commandes déjà `completed` avant déploiement F4.1D (hors filet legacy) | `payments` (données) | Basse | Non | OPEN (backfill manuel à décider) |
| OP-09 | Bug préexistant `autoAssignOrder()` indéfini dans `PaymentController` (online + auto_assign=1) | `PaymentController.php::paymentSave()` | Moyenne | Non (corrigé F4.1F) | FIXED (local) |
| OP-10 | N+1 latent préexistant sur la relation `payment` dans order-list (non aggravé par F4.1G) | `API/OrderController.php::getList()`, `OrderResource.php` | Basse | Non | OPEN |
| OP-11 | Libellé "Votre gain" en dur en français uniquement, pas de traduction ar/en/ne | `helper.php::saveOrderHistory()` | Basse | Non | OPEN |
| OP-12 | `courier_transfer` (réassignation) n'affiche pas le gain, volontairement hors périmètre F4.1H | `helper.php::saveOrderHistory()` | Basse | Non | OPEN |

---

## CHANGE LOG TECHNIQUE

**Pré-existant (avant cette série d'audits)**
- `app/Http/Resources/OrderDetailResource.php` — ajout `delivery_man_commission` (déployé en cPanel, vérifié en LIVE)

**F4.1C — LOCAL, NON DÉPLOYÉ**
- `app/Traits/PaymentTrait.php` — création `calculateDeliveryManCommission()`, modification `walletTransactionCompleted()`
- `app/Http/Controllers/API/PaymentController.php` — `paymentSave()` appelle la nouvelle fonction, `use PaymentTrait;` ajouté

**F4.1D — LOCAL, NON DÉPLOYÉ**
- `app/Models/User.php` — `getPayment()` filtré par `orders.status=='completed'`
- `app/Http/Controllers/HomeController.php` — `total_delivery_comission` filtré par `status=='completed'`
- `app/Traits/PaymentTrait.php` — fallback legacy ajouté dans `walletTransactionCompleted()`

**F4.1E — LOCAL, NON DÉPLOYÉ**
- `app/Http/Controllers/API/PaymentController.php` — réordonnancement du bloc `is_online` dans `paymentSave()` (déplacé après le calcul de commission)
- `app/Http/Controllers/OrderController.php` — diff proposé en F4.1E, appliqué en F4.1F (voir ci-dessous)

**F4.1F — LOCAL, NON DÉPLOYÉ**
- `app/Http/Controllers/OrderController.php` — `store()` : `online` ET `wallet` forcent désormais `status='pending'` à la création
- `app/Http/Controllers/API/PaymentController.php` — ajout `use App\Traits\OrderTrait;` + `use PaymentTrait, OrderTrait;` ; bloc d'activation unifié online+wallet, déplacé après rattachement de `order.payment_id`

**F4.1G — LOCAL, NON DÉPLOYÉ**
- `app/Http/Resources/OrderResource.php` — ajout `delivery_man_commission` (lecture directe via `optional($this->payment)`, aucun calcul, aucun fallback)

**F4.1H — LOCAL, NON DÉPLOYÉ**
- `app/Helpers/helper.php` — `saveOrderHistory()` : ajoute "Votre gain" au message `courier_assigned` du livreur + clé `delivery_man_commission` au payload
- `app/Notifications/CommonNotification.php` — transmet désormais `delivery_man_commission` dans `additionalData` OneSignal

**⚠️ Aucune des modifications F4.1C/F4.1D/F4.1E/F4.1F/F4.1G/F4.1H n'est déployée en production.** Seule `OrderDetailResource.php` (pré-existante) l'est.

Tags: `change log` `F4.1C` `F4.1D` `F4.1E` `LOCAL` `NON DÉPLOYÉ`

---

## CLIENT-P7E — Batch i18n Flutter (68→69 nouvelles clés DefaultKeyword, 656-724)

### Date / phase
P7D → P7E-0 → P7E-1 → P7E-3 (aucune exécution ; batch non encore committé, ni en local ni en production).

### Sujet
Créer, de façon sûre et reproductible, 69 nouvelles clés `DefaultKeyword` (+ fan-out `LanguageWithKeyword` correspondant) pour combler le retard de traduction Flutter identifié en P7D/P7E-0, sans dupliquer/corrompre le catalogue existant ni casser le mécanisme de version consommé par Flutter (`language-table-list?version_no=`).

### Fichiers concernés
`app/Http/Controllers/DefaultkeywordController.php`, `app/Http/Controllers/LanguageListController.php`, `app/Http/Controllers/LanguageWithKeywordListController.php`, `app/Models/DefaultKeyword.php`, `app/Models/LanguageWithKeyword.php`, `app/Models/LanguageList.php`, `app/Models/LanguageVersionDetail.php`, `app/Models/Screen.php`, `app/Helpers/helper.php` (`updateLanguageVersion()`), `app/Http/Controllers/API/LanguageTableController.php`, `app/Http/Resources/LanguageTableResource.php`, `app/Imports/ImportLanguageWithKeyword.php`, `app/Exports/LanguageWithKeywordExport.php`, migrations `2024_05_07_*` (schéma) + les 8 migrations de seed successives (`.../*_lanuage*_table.php`, jusqu'à `2025_05_06_050542`, MAX seedé = 643), `database/seeders/ScreenkeywordSeeder.php`. **Nouveau fichier créé (P7E-3)** : `app/Console/Commands/VeloxiCreateI18nBatch.php`.

### P7D / P7E-0 (rappel, non ré-audité ici)
Travail Flutter (dédup des 79 candidats initiaux → 68 clés génériquement nouvelles + plage provisoire 656-723) rapporté complet par l'opérateur/Flutter-side avant le début du volet Laravel. **Non ré-audité indépendamment dans ce worktream Laravel-only** — repris tel quel comme donnée d'entrée.

### P7E-1 — Audit Laravel du mécanisme de création (complet)
Audit exhaustif de `DefaultkeywordController::store()`, du fan-out `LanguageWithKeyword`, du versioning, du bulk import/export et du schéma. Faits marquants (détail complet dans le rapport d'audit P7E-1, non reproduit intégralement ici pour éviter la duplication — voir historique de conversation) :
- `keyword_id` n'est **pas** auto-increment DB et **pas** recalculé à la soumission — calculé une seule fois (`MAX+1`) à l'affichage du formulaire GET, puis renvoyé tel quel par un champ `readonly` (donc soumis, et modifiable côté client). Fenêtre de course (TOCTOU) réelle.
- `DefaultKeywordRequest` ne valide que `keyword_value` — aucune validation de `keyword_id`/`keyword_name`/`screen_id`, aucune unicité.
- Fan-out : boucle contrôleur simple sur `LanguageList::all()` (**toutes** les langues, pas de filtre `status`), `keyword_value` de chaque `LanguageWithKeyword` initialisé avec la **même** valeur que `DefaultKeyword.keyword_value` (pas de valeur par langue). Aucune transaction.
- `updateLanguageVersion()` (`helper.php:62-66`) incrémente `LanguageVersionDetail#1.version_no` de 1, appelé une fois par sauvegarde individuelle. **Le bulk import ne l'appelle jamais** (lacune existante, non liée à ce batch).
- `API\LanguageTableController::getList()` : renvoie la table complète (pas un delta) dès que `version_no` du client diffère du `version_no` stocké — donc peu importe le nombre d'incréments intermédiaires pour la cohérence finale, mais **un seul incrément après commit complet** évite qu'un client interrogeant pile pendant un batch non-atomique reçoive un instantané partiel.
- CSV bulk import (`ImportLanguageWithKeyword::model()`) : **update-only** par `LanguageWithKeyword.id` (clé primaire auto-increment de la table, PAS `keyword_id`) — un `find()` qui échoue est un **no-op silencieux**, sans erreur. D'où l'obligation d'exporter un CSV **après** la création du batch, jamais avant.
- Schéma : **aucune contrainte unique** sur `default_keywords.keyword_id`, `default_keywords.keyword_name`, ni sur `(language_with_keywords.language_id, language_with_keywords.keyword_id)`. Rien n'empêche un doublon au niveau base — uniquement la logique applicative (absente ici) pourrait le faire.
- `keyword_id 149 / termAndCondition` : présent dans le seed de **8 migrations distinctes** + `ScreenkeywordSeeder.php` → fait partie du catalogue livré avec le code (pas une ligne créée par un admin), donc **réapparaîtrait** à tout reseed/fresh-install si repurposé en prod uniquement. Aucun consommateur backend actif ne référence la chaîne `termAndCondition` comme clé de traduction dynamique (le seul hit, `SettingController::termAndCondition()`, est une page de contenu statique sans rapport avec `DefaultKeyword`).
- Vérification manuelle SHA-256 des 10 fichiers critiques : **10/10 identiques** entre ce dépôt local (FTP backup) et la production. `MAX(keyword_id)` production reconfirmé manuellement à **655**.

### Statut
**149 : DO NOT REPURPOSE** (décision définitive, voir preuve ci-dessus).
**Compte final retenu : 69** (68 clés Flutter + 1 clé dédiée `userTermsLabel` en remplacement du repurposing refusé de 149 ; `driverTermsLabel` ajoutée en miroir pour le livreur).
**Plage finale : 656-724.**

### P7E-3 — Commande Artisan temporaire (créée, NON exécutée)

**Fichier** : `app/Console/Commands/VeloxiCreateI18nBatch.php` (auto-découverte via `Kernel::commands()` → `$this->load(__DIR__.'/Commands')`, Laravel 11 — aucune modification d'`app/Console/Kernel.php` nécessaire).
**Signature** : `veloxi:i18n-create-p7 {--commit}` — dry-run par défaut, écriture uniquement avec `--commit` explicite.

**Résolution des `screen_id`** (aucun ID inventé — reconstruits à partir du catalogue seedé dans `2025_05_06_050542_add_to_lanuages_new_key_wold_in_to_lanuages_table.php`, snapshot le plus complet localement disponible, seedé jusqu'à `keyword_id=643` ; **644-655 ont été créés directement en admin production et n'apparaissent dans aucune migration locale** — trou de visibilité assumé et documenté, sans impact sur la résolution ci-dessous puisqu'aucun des écrans utilisés n'en dépend) :

| screen_id | ScreenName | Clés du batch | Évidence (extrait catalogue existant) |
|---|---|---|---|
| 19 | CreateOrderScreen | 656-692 (sauf 693-698), 699-701 | `457:pickupPersonName`, `458:pickupInstructions`, `459:deliveryPersonName`, `460:deliveryInstructions`, `506:reviewRoute`, `509:contactPersonName`, `94:balanceInsufficient`, `137:choosePickupAddress`, `138:chooseDeliveryAddress`, `132-136` (charges), `302:cash`/`303:online` |
| 4 | ErrorMessages | 693-698 | `310:allowLocationPermission` (même famille : permissions/erreurs système) |
| 28 | OrderTrackingScreen | 702, 703 | `204:lastUpdatedAt`, `205:trackOrder`, `304:track` |
| 21 | AccountFragment | 704, 705 | `149:termAndCondition` (même section menu compte — nouvelle clé dédiée, 149 non modifiée) |
| 43 | DHomeFragment | 706 | `394-403` (stats tableau de bord livreur) |
| 34 | EarningHistoryScreen | 707-723 | `241:earning`, `242:adminCommission` (cluster gains/versements livreur) |
| 57 | BidListScreen | 724 | `567-597`, `610` (vocabulaire enchères) |

Confiance : forte pour 19/4/21/34/57 (correspondance directe de vocabulaire) ; moyenne pour 28/43/706-724 vers le début de leur bloc (déduction contextuelle de l'enchaînement du manifeste plutôt que correspondance littérale) — à faire confirmer par un humain métier avant `--commit` en production.

**Garde-fous implémentés** :
- Dry-run par défaut ; `--commit` requis pour toute écriture.
- Validation statique du manifeste (compte=69, premier id=656, dernier id=724, contiguïté stricte, unicité des `keyword_name`) — exécutée dans les deux modes.
- Vérification que les 7 `screen_id` utilisés existent réellement dans la table `screens` avant tout calcul d'écriture.
- Précontrôle `MAX(keyword_id) === 655` — bloque `--commit` si faux (dry-run se contente de le signaler).
- Détection de collision DB (`keyword_id` 656-724 existants, `keyword_name` du manifeste existants) — **abandon total du batch** si collision, avant toute écriture.
- `DB::transaction()` autour de toute écriture ; re-vérification du `MAX` et des collisions **à l'intérieur** de la transaction.
- Verrou nommé MySQL (`GET_LOCK`/`RELEASE_LOCK`) autour du chemin `--commit`, documenté comme protégeant uniquement contre une double exécution concurrente de cette commande — **pas** contre une course avec le panel admin (qui n'utilise pas ce verrou). `keyword_id` n'ayant aucun index, un `lockForUpdate()` classique n'offrirait pas de vrai gap lock ici ; ceci est documenté en commentaire dans le fichier.
- Assertions in-transaction : comptes exacts `DefaultKeyword`/`LanguageWithKeyword`, unicité par `keyword_id`/`keyword_name`, une ligne exacte par paire (langue, keyword_id) — tout échec lève une exception → rollback automatique complet.
- Un seul incrément de `LanguageVersionDetail#1.version_no`, effectué directement dans la transaction (pas via le helper), après toutes les assertions.
- Vérification post-commit en lecture seule (MAX, comptes, version) ; en cas d'écart, **aucune suppression automatique** — la commande imprime les PK créées (`DefaultKeyword.id` et `LanguageWithKeyword.id`) pour permettre un rollback manuel délibéré.
- Création explicite champ-par-champ (`DefaultKeyword::create([...])` avec 4 clés nommées) — **jamais** `$request->all()` (sans objet).

**Validation statique effectuée (aucune exécution de la commande, aucune connexion DB)** :
- `php -l` sur le fichier : OK, aucune erreur de syntaxe.
- Extraction et évaluation isolée (hors framework, hors DB) du tableau `manifest()` : compte=69, premier id=656, dernier id=724, IDs strictement contigus, aucun doublon d'id ni de `keyword_name`, `149`/`termAndCondition` absents, UTF-8 valide sur tous les champs FR/EN, apostrophes cohérentes.

### Risques connus
- Écart de couverture screen_id 644-655 (créés en production hors migration) — sans impact sur ce batch mais à garder en tête pour un futur audit du catalogue.
- Verrou MySQL nommé ne couvre pas une course avec l'admin panel (voir ci-dessus) — le vrai filet de sécurité reste le précontrôle + la vérification in-transaction + les contrôles de collision.
- Confiance modérée (pas forte) sur le mapping screen_id de quelques clés en fin de manifeste (706, 721-723) — déduction contextuelle documentée ci-dessus, à faire valider humainement avant `--commit` en production.
- La commande ne gère que la valeur FR/par défaut ; la mise à jour EN reste un import CSV **séparé**, à faire uniquement après un export frais post-commit (voir P7E-1 section H).

### Modifications effectuées depuis cet audit
Aucune (dernière phase à ce jour).

### Statut
**Commande créée localement, NON exécutée.** Base de données locale non modifiée. Base de données production non modifiée, non connectée.

Tags: `i18n` `DefaultKeyword` `LanguageWithKeyword` `LanguageList` `LanguageVersionDetail` `keyword_id` `screen_id` `updateLanguageVersion` `language-table-list` `bulk import` `keyword 149` `termAndCondition` `userTermsLabel` `VeloxiCreateI18nBatch` `veloxi:i18n-create-p7` `P7D` `P7E-0` `P7E-1` `P7E-3` `dry-run` `GET_LOCK`

---

## P7E-3B / P7E-4 — Sign-off screen_id + première exécution (dry-run) de la commande

### Date / phase
P7E-3B (audit dédié des `screen_id`) → P7E-4 (application du correctif + premier dry-run local).

### Sujet
Vérifier par preuve (pas par déduction contextuelle) les `screen_id` les plus incertains du batch P7E-3, appliquer le correctif au manifeste, puis exécuter pour la première fois `veloxi:i18n-create-p7` **sans** `--commit` pour valider en conditions réelles que le dry-run ne mute rien.

### Fichiers concernés
`app/Console/Commands/VeloxiCreateI18nBatch.php` (seul fichier modifié — uniquement la valeur `screen_id` de 17 entrées du manifeste).

### P7E-3B — Fait établi sur le rôle de `screen_id`
Recherche exhaustive de `screen_id` dans tout le dépôt (`app/DataTables/DefaultKeywordDataTable.php`, `app/DataTables/LanguageWithKeywordDataTable.php`, `app/Exports/LanguageWithKeywordExport.php`, `app/Http/Controllers/HomeController.php` case `'screen'`, formulaire Blade `defaultkeyword/form.blade.php`) : **toutes** les utilisations sont admin/export (filtres DataTable, filtre CSV, dropdown admin). `App\Http\Resources\LanguageTableResource::toArray()` — la seule ressource réellement consommée par Flutter (`GET /api/language-table-list`) — **n'expose jamais `screen_id`**. **FAIT CONFIRMÉ : `screen_id` n'a aucun effet sur la disponibilité runtime d'une traduction côté Flutter ; organisation admin/export uniquement.**

### P7E-3B — Correctifs identifiés (par preuve, pas par déduction)
- **707-722** (cluster "Rapports de versement" / PDF de versement) : `EarningHistoryScreen`(34) reclassé en `WithDrawScreen`(38) — le catalogue existant utilise déjà `38` pour `withdrawHistory`, `withdrawMoney`, `withdrawDetails`, `transactionId`, `createdDate` (concept "versement" déjà établi sous ce screen, `34` étant en réalité un concept différent : gain par course/trajet).
- **723** (`attachmentDownloadedPrefix`, visionneuse de pièce jointe générique) : reclassé en `AddSupportTicketScreen`(50) — seul screen du catalogue portant un triplet `attachment`/`viewPhoto`/`viewVideo`.
- Tous les autres screen_id (19, 4, 28, 21, 43, 57) confirmés inchangés après contre-vérification.

### P7E-4 — Correctif appliqué
17 lignes modifiées dans `manifest()` — uniquement le champ `screen_id`, aucune autre valeur touchée :
- `keyword_id` 707 à 722 : `34` → `38`
- `keyword_id` 723 : `34` → `50`

Revérification statique (extraction isolée du tableau, hors framework, sans DB) après patch : compte=69, plage 656-724 strictement contiguë, 69 `keyword_id`/`keyword_name` uniques, distribution exacte des screens conforme au mapping vérifié P7E-3B, `149`/`termAndCondition` absents, aucun id ≥ 725. `php -l` : OK.

### P7E-4 — Revue de sécurité du dry-run (avant exécution)
Relecture de `handle()` : le seul point de sortie du mode dry-run (`if (!$isCommit) { ...; return self::SUCCESS; }`) se situe **avant** toute mention de `GET_LOCK`, `DB::transaction()`, `DefaultKeyword::create()`, `LanguageWithKeyword::create()` ou de l'incrément de version — tous situés strictement après ce retour anticipé, dans une branche exclusivement gardée par `$isCommit`. Aucune requête d'écriture n'est syntaxiquement atteignable sans `--commit`. Dry-run prouvé en lecture seule avant exécution.

### P7E-4 — Première exécution réelle (résultat honnête, pas idéalisé)
Commande exécutée : `php artisan veloxi:i18n-create-p7 --env=localtest` (voir note environnement ci-dessous), **sans** `--commit`.

**Résultat** : `SQLSTATE[HY000] [2002] Connection refused` sur la toute première requête (`select screenId from screens where screenId in (...)`). **Aucune donnée locale numérique n'a donc pu être obtenue** — le serveur MySQL local (DBngin, base `veloxi_local_test`, celle déjà documentée dans ce fichier pour les tests locaux antérieurs) n'était pas démarré au moment de l'exécution (port 3306 non joignable, vérifié avant et après).

**Mutation locale** : **NON, prouvé structurellement** — une connexion PDO n'a jamais pu être établie, donc aucune requête d'écriture n'a pu être exécutée, avec ou sans transaction. C'est une preuve plus forte qu'une simple comparaison de compteurs avant/après (il ne peut pas y avoir eu d'écriture sans connexion réussie).

**Note environnement importante** : le fichier `.env` actif à la racine du dépôt porte `APP_ENV=production` et pointe vers une base `sc4bera6697_veloxi_stg` via `DB_HOST=localhost` — configuration qui ressemble à une copie brute d'identifiants serveur (cPanel), pas à un environnement de test local intentionnel. Un fichier dédié `.env.localtest` existe déjà dans le dépôt (`APP_ENV=localtest`, `127.0.0.1:3306`, base `veloxi_local_test`, cohérent avec les tests locaux déjà documentés plus haut dans ce fichier). Par prudence (consigne explicite : "Production must NOT be accessed"), l'exécution a été forcée sur `--env=localtest` plutôt que sur le `.env` par défaut, pour ne prendre aucun risque d'atteindre un environnement réel via des identifiants qui ressemblent à de la production. **Aucun fichier `.env` n'a été modifié.**

### Risques connus
- Aucun résultat numérique de dry-run local n'est encore disponible (bloqué par l'absence de serveur MySQL local actif) — à refaire dès que `veloxi_local_test` (DBngin) est démarré.
- Le `.env` par défaut du dépôt reste ambigu (`APP_ENV=production`) et ne doit jamais être utilisé pour un test local sans vérification préalable explicite.

### Modifications effectuées depuis cet audit
Aucune (dernière phase à ce jour).

### Statut
**Correctif screen_id appliqué et revalidé statiquement.** Première exécution réelle de la commande tentée en mode dry-run — comportement sûr confirmé (échec de connexion, zéro écriture, zéro risque) mais **pas encore de dry-run local numériquement concluant** faute de base locale démarrée. **Production non contactée, non modifiée. Commit production toujours non autorisé.**

Tags: `screen_id` `P7E-3B` `P7E-4` `VeloxiCreateI18nBatch` `dry-run` `WithDrawScreen` `AddSupportTicketScreen` `.env.localtest` `veloxi_local_test` `Connection refused`

---

## AUTO-ASSIGN V2 — PHASE 0 — VALIDATED

### Date / phase
2026-09-26 — Auto-Assign V2 Phase 0 (infrastructure queue). **Validée humainement.** Détail complet : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 0 — DATABASE QUEUE PROOF".

### Faits validés
- Queue Laravel `database` prouvée localement sur MySQL (DBngin 8.4.7, `--env=localtest`, base `veloxi_local_test`).
- Migration standard créée : `database/migrations/2026_09_26_193847_create_jobs_table.php` (`make:queue-table`), exécutée en local uniquement via `--path`.
- Job immédiat stocké en table `jobs` puis traité par `queue:work database --once`.
- Job différé ~30 s (`delay(now()->addSeconds(30))`) prouvé : non exécuté avant `available_at` (3 tentatives bornées), exécuté après.
- Aucun failed job. Job de test temporaire supprimé.
- Aucun code métier modifié. Aucun Flutter modifié. Aucun worker permanent démarré. `.env`/`.env.localtest` inchangés (`QUEUE_CONNECTION=sync`).
- Queue/Cron production **toujours non configurés**.
- Architecture prod candidate : queue `database` + worker à durée de vie finie relancé par Cron o2switch.

### Statut
**VALIDATED** (validation humaine). Tags: `auto-assign-v2` `phase-0` `queue` `database-queue` `jobs` `delay`

---

## AUTO-ASSIGN V2 — PHASE 1 — VALIDATED

### Date / phase
2026-09-26 — Auto-Assign V2 Phase 1 (fondations données/configuration). **Validée humainement.** Détail complet : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 1 — DATA/CONFIG FOUNDATIONS".

### Faits validés
- 3 migrations additives (`2026_09_26_194947_*users*`, `2026_09_26_194948_*orders*`, `2026_09_26_194948_*app_settings*`), exécutées en local uniquement (`--env=localtest`, `--path`).
- `users.is_available` : `tinyint(1) NOT NULL default 0` (disponibilité volontaire, ≠ `users.status`). `users.last_assigned_at` : `datetime NULL`.
- `orders` : `assignment_proposed_at`, `search_started_at` (datetime NULL), `search_radius_current` (double NULL), `search_retry_count` (int unsigned default 0), `search_status` (varchar(32) NULL = hors V2).
- 9 réglages V2 en colonnes `app_settings` (défauts : max_active_orders 5, gps_max_age_minutes 5, initial_search_radius_km 2, search_radius_step_km 1, max_search_radius_km 7, auto_assign_retry_interval_seconds 30, max_initial_search_duration_minutes 5, assignment_response_timeout_seconds 60, close_driver_tolerance_meters 500).
- `app_settings.distance` existant préservé (prod 40 km = test intentionnel). Aucune commande existante entrée en recherche V2.
- Champs V2 hors `$fillable` et dans `$hidden` (`User`, `Order`, `AppSetting`) — non mass-assignables, non exposés par l'API.
- Auto-Assign actuel (`autoAssignOrder()`) intact. Flutter intact. Production intacte.

### Dette sécurité connue (découverte en Phase 1, NON corrigée)
- `POST api/update-appsetting` (`SettingController::updateAppSetting`) : ouvert à tout utilisateur authentifié (`auth:sanctum` sans contrôle de rôle), écrit `$request->all()` filtré par `$fillable` → un client/driver authentifié peut potentiellement modifier `auto_assign`, `distance`, etc.
- `POST api/save-setting` / `GET api/get-setting` : écriture/lecture de toute la table `settings` par tout utilisateur authentifié.

### Statut
**VALIDATED** (validation humaine). Tags: `auto-assign-v2` `phase-1` `is_available` `last_assigned_at` `search_status` `app_settings` `security-debt` `update-appsetting`

---

## AUTO-ASSIGN V2 — PHASE 2 — VALIDATED / FROZEN

### Date / phase
2026-09-26 (implémentation) / 2026-09-27 (validation production). Disponibilité volontaire Driver. **Validée humainement en production sur Android réel.** Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 2 — DRIVER VOLUNTARY AVAILABILITY" et § "… — HUMAN VALIDATION (PRODUCTION)".

### Faits validés
- Endpoints `GET|POST /api/driver-availability` (`API\DriverAvailabilityController`) : identité = `$request->user()` uniquement, `delivery_man` sinon 403, ON refusé si `users.status != 1`, validation `required|boolean` (422).
- Prod : seule la migration `2026_09_26_194947_*users*` exécutée (`[3] Ran`) ; migrations Phase 1 `orders`/`app_settings` et Phase 0 `jobs` **NON déployées**.
- Prod `User.php` : patch chirurgical (`$hidden` + `$casts` pour `is_available`, `last_assigned_at`), fichier local NON déployé, diff vs backup vérifié (aucun changement financier F4.1D).
- Prod `routes/api.php` : +2 routes uniquement ; `route:list` OK ; contrôleur `php -l` OK.
- Runtime Driver #9 : OFF → UI « Indisponible » + DB `false` ; ON → UI « Disponible » + DB `true`. Avant déploiement : 404 → « Statut non chargé » (dégradation propre).
- `last_assigned_at` NULL (attendu). `autoAssignOrder()` ne filtre PAS sur `is_available`. Flutter : `DriverAvailabilityCard.dart` = seule source UI autoritaire.

### Statut
**VALIDATED / FROZEN** (validation humaine production). Phases 3+ non validées. Tags: `auto-assign-v2` `phase-2` `is_available` `driver-availability` `DriverAvailabilityController` `DriverAvailabilityCard` `production`

---

## DRIVER HOME — BADGE « Online » (legacy) — AUDIT VALID

### Date / phase
2026-09-27 — audit lecture seule. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "OLD DRIVER "ONLINE" BADGE AUDIT".

### Faits
- Source : `lib/delivery/fragment/DHomeFragment.dart` L638–680 (`_dashboardHero()`), `Container` + pastille `_mint` + `Text(language.online)` + flèche ▾, à côté du sélecteur de ville.
- Rendu **inconditionnel**, aucun état/API/stream, **aucun tap**. Texte = keyword **303 `online`** de l'écran 19 `CreateOrderScreen` (= libellé du **mode de paiement « Online »**, aussi utilisé par `PaymentModel.dart:18`).
- Aucun lien avec `is_available`, `users.status`, connectivité, GPS, session, notifications, commandes. Aucun concept online/offline Driver ailleurs dans l'app (`NewDHomeFragmenet.dart` = maquette morte non référencée).
- Contradiction « Indisponible + Online » = badge statique. **Classe A : PURE LEGACY/DECORATIVE.**
- ⚠ Ne jamais corriger via la clé 303 (casserait le libellé paiement Client). Correction future = widget uniquement (suppression recommandée).

### Suppression — HUMAN RUNTIME VALIDATED (2026-09-28)
- Badge supprimé du widget (`language.online` absent de `DHomeFragment.dart`) ; clé 303 intacte.
- Runtime humain : badge absent, sélecteur de ville pleine largeur, `DriverAvailabilityCard` ON/OFF OK, aucune régression.

### Statut
**VALIDATED** (suppression validée runtime humain). Tags: `online-badge` `DHomeFragment` `_dashboardHero` `keyword-303` `language.online` `is_available`

---

## AUTO-ASSIGN V2 — PHASE 3 — CAPACITY OBSERVATION — VALID (lecture seule)

### Date / phase
2026-09-28 — observation/reproduction, aucun code modifié. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3 — CAPACITY".

### Faits
- Actuel : `OrderTrait::autoAssignOrder()` L53-57 — `whereNotIn('status', [create,cancelled,draft,completed])` (+ SoftDeletes `deleted_at IS NULL`), `if ($orderCount <= 2)` ⇒ 0-2 existantes éligibles ⇒ **3 commandes max**. Compte à tort `pending`, `delayed`, `reschedule`, `failed`, toute valeur libre.
- Local : #9 actuel 3 / V2 3 (actuel NON, V2 OUI) ; #15 5 / 5 (NON / NON, et `status=0`) ; #22 absent. Commande 65 soft-deleted exclue.
- #129 / comptes prod 10/5/3 / listes 98-124 : **non présents dans la documentation** (fait utilisateur) ; #15 corroboré par la DB locale. Avec les listes fournies : V2 = 10/5/3 ⇒ #22 seul non saturé ⇒ résultat V2 **pas nécessairement identique** (autres filtres V2 non évalués).
- V2 : `active_count < MAX_ACTIVE_ORDERS` (jamais `<=`). `reschedule`/`delayed` AMBIGUOUS, `pending` non (pré-assignation), `failed` vraisemblablement terminal.
- ⚠ `app_settings.max_active_orders` non déployé en prod ⇒ repli `?? 5` obligatoire ou migration avant moteur.

### Statut
**VALID** (observation). Tags: `auto-assign-v2` `phase-3` `capacity` `max_active_orders` `order-129`

---

## AUTO-ASSIGN V2 — PHASE 3G — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01 — implémentation locale + revue humaine. Éligibilité propre à la commande + sélection du meilleur Driver, **READ-ONLY**. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3G — ÉLIGIBILITÉ COMMANDE + SÉLECTION DU MEILLEUR DRIVER".

### Périmètre
- `AutoAssignEngineV2::selectCandidate(Order, float $radiusKm, array $excludedDriverIds = []): ?User` et `eligibleCandidates()` ; helpers `activeOrderCounts()` (comptage groupé, mêmes `CAPACITY_STATUSES`), `normalizeExcludedDriverIds()`, `distanceKm()` (Haversine, `EARTH_RADIUS_KM = 6371.0`), `closeDriverToleranceMeters()` / `resolveCloseDriverToleranceMeters()`.
- Pas d'assignation, proposition, statut, `last_assigned_at`, `search_*`, queue, push.

### Règles figées
- Client ne choisit jamais de véhicule ; **aucune** correspondance `order.vehicle_id` ↔ `driver.vehicle_id` en V2.
- Même `city_id` ; commande sans `city_id` → aucun candidat. Exclusions explicites uniquement (`cancelled_delivery_man_ids` non lu).
- Pickup (`orders.pickup_point` JSON, coordonnées chaînes) obligatoire et valide ; Haversine km ; rayon **inclusif** (±1 mm flottant).
- `passesAvailabilityCapacityAndGpsGate()` (3B/3C) réutilisée sans duplication.
- Sélection : charge minimale (prioritaire) → d0 → groupe `d0 + close_driver_tolerance_meters` → `last_assigned_at` le plus ancien, **NULL prioritaire** → distance → plus petit `user.id`.
- Décisions humaines : `close_driver_tolerance_meters = 0` **autorisé** (pas de minimum 1 m) ; `radiusKm` 0 / négatif / NaN / infini → **erreur** (`InvalidArgumentException`), jamais « aucun Driver ».
- Config tolérance absente/invalide → `AutoAssignV2ConfigurationException` (fail closed, aucun repli).

### Tests
`tests/Feature/AutoAssignV2SelectionTest.php` : **78/78 PASS, 151 assertions**. Non-régression V2 : Capacity 43/43, Availability 23/23, GPS 58/58, Driver location 57/57 → **259/259 PASS**. Checksums DB et SHA-1 (hors service) identiques avant/après.

### Fichiers applicatifs
- `app/Services/AutoAssignEngineV2.php` (seul fichier applicatif modifié). Test : `tests/Feature/AutoAssignV2SelectionTest.php`.

### Impact
Aucun runtime caller (`app/`, `routes/`, `resources/`). `OrderTrait::autoAssignOrder()` inchangé. Production, Flutter, paiements : non touchés. Aucune migration.

### Dette séparée
**DRIVER VEHICLE WORKFLOW** : vélo/moto, immatriculation + assurance moto, validation véhicule, demande de changement depuis l'onglet Véhicule. Aujourd'hui seul `users.vehicle_id` (→ `vehicles`) existe, sans notion « véhicule validé ».

### Statut
**HUMAN VALIDATED / FROZEN**. Tags: `auto-assign-v2` `phase-3g` `selectCandidate` `eligibleCandidates` `fairness` `last_assigned_at` `close_driver_tolerance_meters` `haversine` `vehicle-workflow-debt`

---

## AUTO-ASSIGN V2 — PHASE 3H — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01 — proposition atomique, implémentation locale + mini-correction + revue humaine. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3H — PROPOSITION ATOMIQUE".

### Objectif
Transformer le candidat 3G en proposition `courier_assigned` de façon atomique : `AutoAssignEngineV2::proposeAssignment(Order, float $radiusKm, array $excluded = []): ?User`.

### Transaction / verrous
- Transaction possédée par la méthode (refus si transaction déjà ouverte), isolation **READ COMMITTED** posée avant chaque `BEGIN`.
- Commande rechargée + `lockForUpdate` ; proposable = `status 'create'`, sans Driver, non supprimée ; sinon null sans écriture (idempotent).
- `selectCandidate()` 3G → `lockForUpdate` du Driver → revalidation complète via `eligibleCandidates()` (gates 3B/3C, ville, rayon, exclusions, capacité recomptée) ; Driver devenu inéligible → exclu pour l'appel → candidat suivant.
- READ COMMITTED : `orders.delivery_man_id` sans index (un comptage `FOR UPDATE` verrouillerait toute la table) ; le verrou Driver sérialise les propositions concurrentes pour ce Driver, et le recomptage après verrou voit les commits.
- Deadlock (1213/40001) → transaction rejouée, 3 tentatives max ; autres erreurs non rejouées.

### Règles figées
- Écriture explicite, même instant : `order.delivery_man_id`, `order.status = courier_assigned`, `order.assignment_proposed_at`, `driver.last_assigned_at` (= dernière opportunité de proposition reçue).
- `courier_assigned` compte immédiatement dans `CAPACITY_STATUSES`.
- Aucun historique, notification, push, job, `search_*`, exclusion persistée ; aucun hook de test dans le code métier ; enchères désactivées et hors scope (aucun filtre `bid_type`).

### Tests
`tests/Feature/AutoAssignV2ProposalTest.php` **51/51 PASS (214 assertions)** ; toutes suites V2 **310/310 PASS**. Concurrence avec vraie seconde connexion MySQL (processus enfant) : même commande, course de capacité, revalidation après verrou. Rollback réel (trigger MySQL `SIGNAL` sur la 2ᵉ écriture). Deadlock réel (commande ↔ Driver) + deadlock 1213 levé par trigger (rejeu, abandon après 3). Mutations : sans READ COMMITTED → 6/5 ; sans verrou commande → double proposition ; sans transaction → demi-proposition (toutes détectées).

### Impact
Fichier applicatif : `app/Services/AutoAssignEngineV2.php`. Aucun runtime caller, `OrderTrait::autoAssignOrder()` inchangé, aucune route/contrôleur/migration, production et Flutter non touchés.

### Réserve production
Avant tout branchement V2 en production : confirmer le moteur DB o2switch (MySQL/MariaDB), sa version exacte, la compatibilité verrouillage/transactions et READ COMMITTED, et réévaluer un index `orders.delivery_man_id`. Ne bloque pas le freeze local ; bloque le branchement production.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3h` `proposeAssignment` `lockForUpdate` `read-committed` `deadlock` `last_assigned_at` `assignment_proposed_at` `prod-db-reserve`

---

## AUTO-ASSIGN V2 — PHASE 3I — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01 — acceptation atomique d'une proposition V2 (implémentation + audit précision + Option C + revue humaine). Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3I — ACCEPTATION ATOMIQUE D'UNE PROPOSITION V2".

### Périmètre
`AutoAssignEngineV2::acceptProposal(Order, User): AutoAssignV2AcceptanceResult` (enum `accepted`, `not_pending`, `not_v2_proposal`, `wrong_driver`, `driver_account_invalid`, `expired`) ; `isProposalExpired(Order, now)` ; constante `PROPOSED_AT_STORAGE_MARGIN_SECONDS = 1` ; helper `runOwnedTransaction()` partagé avec 3H (sans changement de comportement 3H).

### Règles figées
- Transaction possédée (READ COMMITTED, rejeu deadlock), commande rechargée + `lockForUpdate`, horloge lue après le verrou.
- Seul le Driver proposé (`delivery_man_id`) accepte ; `courier_assigned → active` ; seul `status` change (`delivery_man_id`, `assignment_proposed_at`, `last_assigned_at` conservés).
- Proposition legacy (`courier_assigned` sans `assignment_proposed_at`) refusée ; aucun repli sur `created_at`/`updated_at`.
- Revérifiés : compte non supprimé, `delivery_man`, `status = 1`. NON revérifiés : disponibilité, GPS, rayon, capacité, email/OTP/documents.
- Timeout produit `assignment_response_timeout_seconds = 60` ; `assignment_proposed_at` DATETIME(0) (troncature Laravel, S ≤ T < S + 1 s) ; marge technique 1 s, hors timeout produit ; expirée seulement si `now > S + 60 + 1` → S + 61.000 valide, S + 61.001 expirée ; fenêtre réelle ≥ 60 s et < 61 s.
- Expiration seulement constatée : aucune libération, exclusion, retry, historique ni push.

### Tests
`tests/Feature/AutoAssignV2AcceptanceTest.php` **67/67** ; V2 **377/377** au freeze. Concurrence réelle (2ᵉ connexion MySQL) : double acceptation, autre Driver, expiration pendant l'attente du verrou. Mutations détectées : sans verrou, horloge avant verrou, borne exclusive, marge 0.

### Impact
Fichiers : `app/Services/AutoAssignEngineV2.php`, `app/Services/AutoAssignV2AcceptanceResult.php`. Aucune migration, aucun runtime caller, `order-update` et `autoAssignOrder()` inchangés, production/Flutter non touchés. Réserve DB production 3H applicable.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3i` `acceptProposal` `isProposalExpired` `timeout-60s` `datetime-precision` `storage-margin`

---

## AUTO-ASSIGN V2 — PHASE 3J — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01 — exclusion persistante + libération atomique (refus / expiration). Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3J — EXCLUSION PERSISTANTE + LIBÉRATION ATOMIQUE (REFUS / EXPIRATION)".

### Règles figées
- Table `order_driver_exclusions` (migration locale `2026_10_01_120000_*`) : `order_id`, `delivery_man_id` (FK cascade), `reason` ENUM(`refused`, `expired`), `assignment_proposed_at`, timestamps ; **UNIQUE(order_id, delivery_man_id)** ; exclusion valable toute la vie de la commande ; « Continuer » ne réinitialise pas.
- `refuseProposal(Order, User)` / `expireProposal(Order)` → enum `AutoAssignV2ReleaseResult` ; transaction possédée (READ COMMITTED), commande verrouillée ; refus réservé au Driver proposé ; raison décidée sous verrou avec la règle 3I (refus tardif → `expired`) ; timeout non expiré → rien.
- Même transaction : INSERT exclusion puis libération `status = create`, `delivery_man_id = NULL`, `assignment_proposed_at = NULL`. `last_assigned_at`, `is_available`, GPS inchangés ; capacité libérée.
- `cancelled_delivery_man_ids` jamais lu ni écrit par V2. `excludedDriverIds(Order)` = lecture seule de la table V2.

### Tests
`tests/Feature/AutoAssignV2ReleaseTest.php` **49/49** ; V2 **426/426** au freeze. Concurrence réelle moteur contre moteur (processus enfant + trigger `SLEEP`) : acceptation/refus/timeout dans les deux sens, doublons. Rollback réel (trigger `SIGNAL` sur chacune des deux écritures).

### Impact
Fichiers : migration locale, `app/Services/AutoAssignEngineV2.php`, `app/Services/AutoAssignV2ReleaseResult.php`. Aucun runtime, aucune production. Blocker documenté : la proposition 3H devait relire les exclusions après verrou (traité par la mini-correction post-3J).

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3j` `order_driver_exclusions` `refuseProposal` `expireProposal` `release`

---

## AUTO-ASSIGN V2 — MINI-CORRECTION POST-3J (3H) — EXCLUSIONS AUTORITAIRES — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01 — réouverture ciblée de 3H (lecture des exclusions uniquement) + durée de recherche 15 min. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — DURÉE DE RECHERCHE 15 MIN + MINI-CORRECTION POST-3J — EXCLUSIONS AUTORITAIRES".

### Règles figées
- Exclusions V2 autoritaires = table `order_driver_exclusions`, relues dans `proposeInTransaction()` **après** le verrou de la commande (READ COMMITTED).
- Exclusions effectives = DB ∪ exclusions explicites de l'appelant (normalisées) ; l'appelant peut ajouter, jamais retirer.
- `cancelled_delivery_man_ids` ignoré par V2. Sélection 3G, capacité, fairness, verrous, 3I, 3J inchangés.
- `max_initial_search_duration_minutes` = 15 (défaut de la migration Phase 1 non déployée + ligne locale ; aucune nouvelle migration).

### Tests
`tests/Feature/AutoAssignV2AuthoritativeExclusionsTest.php` **11/11** ; V2 **437/437**. Vraie course (refus 3J dans un processus, proposition avec liste vide périmée dans l'autre, chevauchement prouvé par horodatage) : le Driver exclu n'est jamais reproposé. Mutations (relecture supprimée / avant verrou) → échec.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Aucun retry, runtime ni production. Tags: `auto-assign-v2` `phase-3h-fix` `authoritative-exclusions` `order_driver_exclusions` `search-duration-15`

---

## AUTO-ASSIGN V2 — PHASE 3K — ORCHESTRATEUR DE RECHERCHE — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3K — ORCHESTRATEUR DE RECHERCHE DÉTERMINISTE (LOCAL)".

### Garanties figées
- `App\Services\AutoAssignV2SearchOrchestrator` (classe séparée, API publique du moteur uniquement ; moteur inchangé) : `tick(order, immediate)`, `continueSearch(order)`.
- Une commande = une recherche continue. `search_started_at` = début historique ; `search_window_started_at` = fenêtre active courante ; `search_last_attempt_at` = contrôle des tentatives ; `search_status` = `searching` / `paused` ; `search_retry_count` = compteur de tentatives ; `search_radius_current` = dernier rayon tenté (migration locale `2026_10_01_130000_*`).
- Rayon déterministe depuis le temps : T0 2 km, T+30 3, T+60 4, T+90 5, T+120 6, T+150 7, ensuite 7 (max) ; worker retardé T+72 → 4 km.
- Tentative périodique au plus une fois par créneau de 30 s ; événement explicite compatible ; expiration avant seuil → retry immédiat ; `courier_assigned` → aucune proposition concurrente.
- Pause toutes les 15 min de recherche active ; proposition en attente au seuil conservée ; son échec après le seuil → pause ; Continue = même recherche (exclusions, rayon conservés), nouvelle fenêtre complète, temps en pause non consommé.
- Concurrence MySQL réelle validée (7 courses). Tests : 3K **53/53** ; V2 **500/500** (avec AutoCancel).
- **BLOCKER runtime** : le futur flux de refus devra appeler `tick(order, true)` (sinon jusqu'à 30 s d'attente).

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3k` `orchestrator` `search-window` `pause-15min` `continue`

---

## AUTO-ASSIGN V2 — AUTOCANCEL / V2 SAFETY FIX — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — AUTOCANCEL / V2 SAFETY FIX".

### Garanties figées
- `OrderAutoCancelCommand` : transaction par commande ; `lockForUpdate` + rechargement ; revalidation après verrou de `status = create`, de l'échéance (`end_time < now + 30 min`) et du critère V2.
- Recherche V2 protégée : `search_started_at IS NOT NULL AND search_status IN ('searching','paused')`. `courier_assigned`, `active` (statut prioritaire) jamais annulés ; commandes non V2 : comportement historique conservé.
- Vraie concurrence AutoCancel vs 3H : si AutoCancel gagne → 3H s'abstient ; si 3H gagne → AutoCancel s'abstient ; aucune proposition orpheline. Mutations sans verrou / sans revalidation détectées. Tests : **10/10**.

### Dettes séparées (non traitées)
1. Commande `create` payée annulable sans remboursement (historique).
2. `end_time` en heure locale appareil vs comparaison UTC serveur.
3. Présence réelle de `schedule:run` en production inconnue.
4. « Ne pas continuer » non défini : une recherche `paused` reste protégée en attendant cette décision métier.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `autocancel` `order-autocancel` `race` `v2-safety`

---

## AUTO-ASSIGN V2 — PHASE 3L — RUNNER LOCAL — HUMAN VALIDATED / FROZEN

### Date / phase
2026-10-01. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3L — RUNNER LOCAL DU MOTEUR V2" + investigations.

### Garanties figées
- `App\Services\AutoAssignV2Runtime` : `run()` fini (passage immédiat + passage à +30 s, verrou cache 90 s non bloquant, libéré en fin, expirant après crash), `scanOnce()` (`chunkById`), `onDriverRefusal()` (3J puis `tick(true)`), `onDriverBecameAvailable()` (recherches `searching` de la ville → `tick(true)`), `isV2Order()`.
- Commande `veloxi:auto-assign-v2-run {--passes=2} {--interval=30}` (aucun cron). Scan : `search_started_at` non NULL ET (`create`+`searching` OU `courier_assigned`+`searching`/`paused`).
- Raccords : `OrderController::autoAssignCancelOrder` (branche V2 isolée, legacy inchangé, 403 si autre Driver) ; `DriverAvailabilityController::update` (réveil sur transition false→true uniquement, best effort, réponse inchangée).
- Sans queue (`QUEUE_CONNECTION=sync`), sans Job, sans push, sans index. Tests : 3L **26/26**, V2 **526/526**.

### Réserve
Anomalie historique `create` (refus réussi sans reproposition) vue une fois, non reproduite (500 itérations ciblées, préconditions et chevauchement prouvés), rattrapage périodique prouvé, capture automatique en place. Classification : ANOMALIE HISTORIQUE NON REPRODUITE / TEST INITIAL INSUFFISAMMENT INSTRUMENTÉ.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3l` `runner` `refusal-hook` `driver-on-hook`

---

## AUTO-ASSIGN V2 — PHASE 3M — ACCEPTATION V2 SÉCURISÉE — HUMAN VALIDATED / FROZEN

### Garanties figées
- `OrderController::update()` : si API + `status === 'active'` + `AutoAssignV2Runtime::isV2Order()` → `AutoAssignV2AcceptanceHook::accept()` → `acceptProposal()` (3I) avec `$request->user()` ; aucun `fill()`, champs parasites ignorés ; sinon ancien chemin inchangé (IDOR historique non corrigé, documenté).
- Après `accepted` uniquement : `saveOrderHistory('active')` en best effort (erreur journalisée). Contrat JSON `{message, result}` : 200 accepted ; 409 expired / not_pending / not_v2_proposal ; 403 wrong_driver / driver_account_invalid (Flutter actuel ignore le code HTTP : aucun message d'échec affiché).
- Tests : 3M **16/16** (HTTP réel + 5 courses), V2 **542/542** ; tearDown des rôles Spatie corrigé (135 lignes orphelines de test nettoyées).

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3m` `acceptance-hook` `order-update`

---

## AUTO-ASSIGN V2 — PHASE 3N-A — START V2 WALLET + EFFETS DE PROPOSITION — HUMAN VALIDATED / FROZEN

### Date / contexte
2026-10-02. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3N-A — START V2 WALLET + EFFETS DE PROPOSITION (périmètre réduit)" (le § STOP du même jour est historique / superseded).

### Résumé
- Flag `AUTO_ASSIGN_V2_ENABLED` (`config/auto_assign_v2.php`), défaut **false** ; OFF = legacy strict.
- Flag ON : `order-save` API wallet (`create`, `payment_type` vide) → ni V1 ni V2 ; `payment-save` wallet `paid` (posé serveur) → start V2 + tick immédiat (`AutoAssignV2WalletStart`). Online / PayTR / retours / bidding / admin non raccordés.
- Effets de proposition (`AutoAssignV2ProposalEffects`, sans `saveOrderHistory`) : OrderHistory `courier_assigned` (clé `order_id|assignment_proposed_at|delivery_man_id` dans `history_data`), `assign_datetime`, notification DB + OneSignal Driver (`id`, `type`, `delivery_man_commission`) et client ; pas d'e-mail/SMS. Verrou commande + lecture verrouillante du ledger (chacun suffisant seul).
- Accrochage : `AutoAssignV2EffectsOrchestrator` (décorateur 3K) via le binding conteneur du runtime (`AutoAssignV2Bindings`) : start, runner, refus, Driver ON, expiration/retry, `continueSearch`.
- Tests : 3N-A **21/21** (149 assertions, 5 courses réelles), 11 mutations tuées ; V2 **563/563** ; DB identique.
- Dettes paiement documentées, non corrigées (online `paid` client, PayTR non signé / non idempotent, dépendance auth du legacy, double débit concurrent B4).

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3n-a` `wallet-start` `proposal-effects` `feature-flag`

---

## AUTO-ASSIGN V2 — PHASE 3N-B — LIVRAISON DE LA PROPOSITION AU DRIVER — HUMAN VALIDATED / FROZEN

### Date / contexte
2026-10-02. Audit + tests uniquement (aucun code métier). Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3N-B — LIVRAISON DE LA PROPOSITION AU DRIVER (AUDIT + TESTS)".

### Résumé
- **Payload OneSignal Driver** :
  - `headings.en "Order #N"` ;
  - `contents.en "New Order #N has been assigned to you.\n\nVotre gain : X€"` ;
  - `data {id: "ORDER_N", type: "courier_assigned", delivery_man_commission}` ;
  - `include_player_ids [player_id du Driver proposé]`.
  - Aucune donnée financière client.
- **Flutter** (`Common.dart`) :
  - au clic, `ORDER_N` → `\D` supprimés → `OrderDetailScreen(N)` ;
  - au premier plan, sonnerie 60 s codée en dur (`playSoundForDuration`, `Future.delayed(60 s)`), arrêtée seulement sur ✓ ;
  - au démarrage à froid, le splash relance l'accueil (`isNewTask`).
- **Sécurité prouvée** : un ✓ périmé reçoit 403 `wrong_driver` ou 409 ; un ✕ périmé n'écrit rien et ne relance rien. A ne peut pas perturber B.
- **Constats** : `order-detail` est un IDOR legacy ; clé REST OneSignal embarquée dans Flutter ; push client « assigned » dès la proposition.
- **Tests** : 3N-B **11/11** (89 assertions), 4 mutations tuées ; V2 **574/574** ; DB identique.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3n-b` `onesignal` `driver-push` `flutter-audit`

---

## AUTO-ASSIGN V2 — PHASE 3N-C — SPÉCIFICATION « NOUVELLE LIVRAISON » + PROPOSITION 120 s — HUMAN VALIDATED / FROZEN

### Date / contexte
2026-10-02. Spécification seulement, sans code de production. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3N-C — SPÉCIFICATION ÉCRAN DRIVER « NOUVELLE LIVRAISON » + PROPOSITION 120 s".

### Résumé
- **Décision produit** : proposition V2 = 120 s.
  - Source unique : `app_settings.assignment_response_timeout_seconds`, lue par le moteur ; aucun 60 en dur dans 3G–3M.
  - Défaut 60 dans la migration Phase 1, non déployée en production.
  - Marge DATETIME(0) +1 s conservée ; échéance = S + timeout + 1 s, égale à la frontière `isProposalExpired()` (test de contrat).
- **Endpoint spécifié** : `GET /api/driver-proposal/{order}`.
  - Sanctum, Driver, lecture seule.
  - États `PENDING` / `EXPIRED` / `NOT_PENDING` / `WRONG_DRIVER` / `NOT_V2`.
  - `PENDING` = gain, `pickup_distance_km` (backend), `expires_at`, `server_now`, `remaining_ms`, `timeout_seconds` ; les autres états renvoient `{state}` seul.
- **UX spécifiée** :
  - écran « Nouvelle livraison » ;
  - sonnerie bornée par l'échéance serveur, en remplacement de `playSoundForDuration()` (60 s en dur) ;
  - accepter = 3M, refuser = 3L (retry immédiat) ;
  - à zéro : message environ 3 s puis fermeture.
- **Dettes** :
  - push et affichage client « assigned » dès la proposition ;
  - IDOR `order-detail` ;
  - clé REST OneSignal dans Flutter (retirer + régénérer avant la prochaine publication mobile).
- **Tests** : contrat 3/3 ; V2 **577/577** ; DB identique.

### Statut
**HUMAN VALIDATED / FROZEN** (spécification). Tags: `auto-assign-v2` `phase-3n-c` `driver-proposal-spec` `timeout-120s`

---

## AUTO-ASSIGN V2 — PHASE 3N-D — TIMEOUT 120 s + ENDPOINT `driver-proposal` — HUMAN VALIDATED / FROZEN

### Date / contexte
2026-10-02. Backend local. Détail : `docs/VELOXI_CURRENT_REPORT.md` § "AUTO-ASSIGN V2 — PHASE 3N-D — TIMEOUT 120 s + ENDPOINT `driver-proposal` (BACKEND LOCAL)".

### Résumé
- **120 s** : source unique `app_settings.assignment_response_timeout_seconds` (valeur 120, défaut SQL 120 ; migration Phase 1 non déployée `default(120)`). Moteur / orchestrateur / runtime / 3N-A inchangés (SHA). Marge DATETIME(0) +1 s conservée (échéance S+121).
- **Endpoint** `GET /api/driver-proposal/{order}` (`auth:sanctum` + `assign_user_role`, Driver actif, identité = token, lecture seule, sans verrou ; service `AutoAssignV2DriverProposal`, contrôleur `API/DriverProposalController`).
  - États `PENDING` / `EXPIRED` / `NOT_PENDING` / `WRONG_DRIVER` / `NOT_V2` ; hors `PENDING` : `{"state": …}` seul.
  - `PENDING` = `order_id`, `delivery_man_commission` (`payments`, `null` si absent), `pickup_distance_km` (Haversine 3G, `null` si GPS ancien/absent), `expires_at`, `server_now`, `remaining_ms`, `timeout_seconds`.
  - Échéance vérifiée à chaque appel contre `isProposalExpired()` (échec fermé).
- **Tests** : 3N-D **15/15** (237 assertions au dernier run ; nombre variable selon les itérations de la boucle de polling), 9 mutations tuées ; V2 **592/592** ; MySQL localtest 8.4.7 ; DB identique avant/après (70 tables) ; 0 trigger résiduel.
- **Dettes inchangées** : push client « assigned » dès la proposition ; IDOR `order-detail` ; clé REST OneSignal dans Flutter.

### Statut
**HUMAN VALIDATED / FROZEN** (local). Tags: `auto-assign-v2` `phase-3n-d` `driver-proposal` `timeout-120s` `remaining_ms`

---

# PROTOCOLE OBLIGATOIRE AVANT NOUVEL AUDIT

1. Rechercher le sujet dans cette archive (`rg "<terme>" docs/VELOXI_TECHNICAL_AUDITS.md`).
2. Rechercher par : nom de fichier, fonction, endpoint, variable, sujet métier (voir les index ci-dessus).
3. Vérifier le statut de l'audit trouvé.
4. Si **VALID** et code non modifié depuis : NE PAS RÉAUDITER.
5. Si **FIXED** : utiliser le comportement actuel documenté.
6. Si **SUPERSEDED** : utiliser l'audit plus récent indiqué en lien.
7. Si **NEEDS_RECHECK** : auditer uniquement la partie concernée.
8. Si information absente de cette archive : faire un nouvel audit ciblé.
9. Après tout nouvel audit : mettre à jour cette archive.

## Économie de tokens

Ne jamais lancer une recherche exhaustive du repository lorsqu'une réponse
fiable existe déjà dans ce document. Ordre de priorité :

1. Cette archive.
2. Fichier/fonction directement concerné (lecture ciblée).
3. Recherche ciblée (`grep`/`rg` sur un terme précis).
4. Recherche exhaustive du repository — uniquement en dernier recours.
