# VÉLOXI — CLAUDE HANDOFF

## [2026-10-09] Audit récupération livreur — commande #137 (TestFlight 1.0.1 (9), iPhone)

**Lecture seule.** Aucun code modifié, aucun commit, aucun déploiement, aucune build. Le backend a été lu dans la copie `backup/ftp`, qui peut différer de la production.

**Résumé** : deux causes indépendantes.
- **R1** : le spinner est le loader global, resté bloqué. Il n'a rien à voir avec la signature.
- **R2** : si l'OTP retrait est actif, « Confirmer » ne lance aucune requête. Il démarre d'abord une vérification SMS Firebase. Le message vu sur l'iPhone correspond à un échec iOS de FirebaseAuth et il est affiché par `sendOtp`.

C'est cohérent avec ce qu'indique le serveur : #137 reste `active`, sans historique `courier_picked_up`.

### R1 — Spinner infini dans « Signature de l'utilisateur » (PROUVÉ par le code)
- **Fichiers** : `DeliveryDashBoard.dart:229` `afterBuildCreated(() => appStore.setLoading(true))`, à la toute fin de `init()`, juste après `await getOrderListApiCall()` qui venait de remettre le loader à `false`. Affichage : `ReceivedScreenOrderScreen.dart:684-686` `Observer(loaderWidget().visible(appStore.isLoading))`. Ce `Center` est en plein écran, donc le spinner apparaît au milieu, à la hauteur du bloc signature. Il n'est pas modal, d'où la possibilité de dessiner quand même.
- **Pourquoi avec V2** : accepter depuis le pop-up appelle `pushReplacement(DeliveryDashBoard(selectedIndex: 2))` (`NewDeliveryProposalScreen.dart:338-341`), qui crée un tableau de bord neuf. Son `init` se termine avec le loader à `true`, et rien ne le remet à `false` : `selectedIndex == 2`, donc pas de `jumpToPage` (`:219`, condition `> 2`) et pas de `onPageChanged`. Dans l'ancien parcours (bouton ✓ de l'onglet Attribué), le `jumpToPage` relançait `getOrderListApiCall` et remettait le loader à `false`. La ligne existe déjà dans HEAD (`:178`).
- **Effet sur #137** : uniquement visuel. L'interface ressemble à un chargement en cours, mais l'envoi n'est pas bloqué. `AppButton` ne dépend pas de `isLoading`.
- **Correction minimale** : supprimer la ligne `:229`, ou remplacer `true` par `false`.
- **Risque** : faible. Vérifier qu'aucun écran ne comptait sur ce `true`. Aucun usage trouvé.
- **Test** : accepter via le pop-up → tableau de bord → Récupérer : pas de spinner.
- Remarque (mineure, hors périmètre) : `selectedIndex: 2` sans `jumpToPage` affiche le contenu Accepté alors que la page affichée est la n°0.

### R2 — « Confirmer la récupération » sans effet (chemin PROUVÉ, valeur de prod À CONFIRMER)
- **Chemin** : `ReceivedScreenOrderScreen.dart:580-611`, `onTap`.
  1. `_isClientPaymentCollectionEnabled` (`:91-92`) exige `USER_TYPE == client`. Il est donc toujours `false` pour un livreur : pas de blocage paiement.
  2. Si `appStore.isOtpVerifyOnPickupDelivery` → `sendOtp()` (`AuthServices.dart:690-727`) → `FirebaseAuth.verifyPhoneNumber`. L'OTPDialog, `saveOrderData` et la requête **ne partent qu'après `codeSent`**. En cas d'échec, `verificationFailed` ou `on FirebaseException` affiche juste `e.message` en toast, puis rien.
  3. Sinon → `saveOrderData()`.
- **Le message Firebase** : « If app delegate swizzling is disabled, remote notifications received by UIApplicationDelegate need to be forwarded to FirebaseAuth's canHandleNotification method. » C'est le texte de l'erreur FirebaseAuth iOS *notification-not-forwarded* (vérification SMS impossible). Le seul appel FirebaseAuth de cet écran est `sendOtp`, et ses deux chemins d'échec affichent `e.message`. Ce message est donc **un symptôme du blocage OTP, pas une cause indépendante**.
- **Valeur à confirmer** : le flag vient de `app-setting.otp_verify_on_pickup_delivery == 1` (`DeliveryDashBoard.dart:183-185`). La valeur par défaut est **`true`** (`AppStore.dart:249`). Si `getAppSetting` échoue ou renvoie `"1"` sous forme de chaîne, le résultat change. Il faut connaître la valeur exacte en production.
- **Cause iOS (HYPOTHÈSE)** : FirebaseAuth ne reçoit pas les notifications APNs nécessaires à la vérification SMS. Coupables possibles : OneSignal et `firebase_messaging` qui veulent tous deux gérer les notifications iOS, le passage au cycle de vie UIScene (`AppDelegate.swift`, enregistrement différé des plugins), et l'absence de `Auth.auth().canHandleNotification` / `setAPNSToken` dans l'AppDelegate. Le schéma d'URL `REVERSED_CLIENT_ID` est présent et correct (utilisé en secours via reCAPTCHA). Sur Android, la même fonction ne dépend pas d'APNs.
- **Effet sur #137** : aucune requête `order-update` envoyée, d'où le statut `active` et l'absence d'historique.
- **Corrections possibles (à valider, aucune faite)** :
  - (a) **Contournement sans code** : désactiver `otp_verify_on_pickup_delivery` dans l'admin. C'est une décision humaine, et cela réduit le contrôle au retrait.
  - (b) **Correctif iOS** : dans `AppDelegate`, transmettre le token APNs et les notifications à FirebaseAuth. Cela touche Firebase/iOS, ce qui est interdit à ce stade, et demande une build.
  - (c) **Flutter (UX)** : quand l'OTP échoue, afficher un message clair et rester sur l'écran. Ne pas proposer de passer outre sans décision métier.
- **Risques** : (a) baisse de sécurité du retrait. (b) régression possible des notifications OneSignal, à tester avec P1.
- **Tests** : sur iPhone, lire `otp_verify_on_pickup_delivery` en prod. Avec OTP désactivé, la récupération doit passer en `courier_picked_up`. Avec OTP activé, il faut obtenir un `codeSent` après le correctif iOS. Refaire les mêmes tests sur Android.

### R3 — Autres points du chemin sans OTP (PROUVÉS, effet sur #137 non démontré)
- **Le bouton ne fait rien de visible si une exception est levée** : `onTap` est async sans `try`. Une exception dans `saveSignature` (`:162-172`, capture d’écran) ou dans `saveOrderData` est perdue sans message.
- **Signature vide acceptée** : aucun test `toPathList().isEmpty`. Si la capture renvoie `null`, un fichier PNG vide est envoyé et refusé par le serveur (422 `image`)… mais l'erreur est ignorée (point suivant).
- **Réponse non vérifiée** : `updateOrder` (`RestApis.dart:568-628`) et `sendMultiPartRequest` (`:335-361`) ne vérifient pas le code HTTP. Un 422/500 s'affiche comme « Récupération réussie » et l'écran se ferme (`saveDelivery` `:174-222`). Même cause que P4.
- **Photo de preuve** : `saveProofData` (`:694-733`) n'attend pas `sendMultiPartRequest`. La preuve et la mise à jour partent en parallèle. Les photos sont aussi envoyées en `prof_file[]` dans `order-update`, qui les ignore.

### Backend (copie locale, non garanti en prod)
- Route `POST api/order-update/{id}` → `Controllers\OrderController@update` (`routes/api.php:136`, `auth:sanctum`). Seul `status=active` sur une commande V2 est intercepté (`:398-402`). `courier_picked_up` suit le chemin legacy : `fill($request->all())`, puis upload de `pickup_time_signature`, puis historique `courier_picked_up` (`:404-448`), puis réponse 200 `{message}`.
- Validation (`OrderRequest`) : `pickup_time_signature` et `delivery_time_signature` sont `nullable|image|mimes:jpg,jpeg,png,gif`. Une erreur renvoie 422. Aucun champ n'est obligatoire. Aucune vérification du livreur ni de la transition de statut.
- Preuve : `POST api/profOfpicture-save` (`:251`) → `order_id`, `type=pickup_time`, `prof_file[]`.

### Logs minimaux proposés (`veloxiTrace`, visibles dans la console Xcode en release)
- **A** : en tête de `onTap` : `PICKUP/TAP status=… otp=… pay=…`.
- **B** : `PICKUP/OTP_START`, `OTP_CODE_SENT`, `OTP_FAILED code=…` (dans `verificationFailed` et le `catch` de `sendOtp`), `PICKUP/BLOCKED reason=…` avant chaque `return`.
- **C** : autour de `saveSignature` : `SIGNATURE_OK bytes=…` / `SIGNATURE_NULL` / `SIGNATURE_FAIL`.
- **D** : dans `sendMultiPartRequest` (ou `updateOrder`) : `ORDER_UPDATE http=… status_sent=…` + exception.
- **E** : dans `saveDelivery.then` : `PICKUP/SUCCESS_THEN mounted=…`, puis `PICKUP/FINISH`.

**Ordre proposé** : 1) lire `otp_verify_on_pickup_delivery` en prod ; 2) R1 (une ligne) ; 3) les logs A à E ; 4) décider entre (a) et (b) pour R2 ; 5) traiter la réponse HTTP (avec P4). **Rien n'est corrigé avant validation.**

---

## [2026-10-08] P1 implémentée — pop-up Auto-Assign V2 sans dépendre de la notification

**Statut** : code et tests unitaires OK. **Pas encore testé sur téléphone.** Aucun commit, aucun déploiement, aucune build. Rien n'a été modifié côté Laravel, OneSignal/Firebase, 120 s, gains, paiements, P4/P5/P6. Copie des fichiers avant modification : `scratchpad/p1_backup/` (session Claude).

**Fichiers modifiés (`~/Developer/veloxi`)**
- `lib/delivery/services/DriverProposalLauncher.dart` : ajout de `scanAssigned({force})`, `checkAssignedOrders(ids)`, `enterCriticalScreen()`/`exitCriticalScreen()`. Nouvelles protections : `_checking` (vérifications en cours), `_scanInFlight` (un seul scan à la fois), au moins 10 s entre deux scans (`Stopwatch`) sauf `force`. Avant toute ouverture automatique, on revérifie : temps restant > 0, aucun pop-up déjà ouvert, pas d'écran critique. `_open` revérifie `isOpen` et la session livreur.
- `lib/main/utils/Common.dart` : l'instance du launcher reçoit `loadAssignedOrderIds` (page 1 de `order-list?status=courier_assigned`) et `isDriverSession` (`isLoggedIn` + `USER_TYPE == delivery_man`). Ajout de `assignedOrderIdsFor()` et de l'import `OrderListModel`. Les listeners OneSignal n'ont pas changé.
- `lib/delivery/fragment/DHomeFragment.dart` : `scanAssigned()` après `attachHome()`, et au retour au premier plan (`WidgetsBindingObserver`, retiré dans `dispose`).
- `lib/delivery/screens/DeliveryDashBoard.dart` : quand la liste Attribué est chargée, `checkAssignedOrders()` reçoit les ids déjà reçus. Aucun appel de liste en plus.
- `lib/delivery/screens/ReceivedScreenOrderScreen.dart` : seulement `enterCriticalScreen()` dans `initState` et `exitCriticalScreen()` dans un nouveau `dispose`. Le workflow de récupération, signature et livraison n'a pas changé.
- `test/delivery/new_delivery_proposal_test.dart` : nouveau groupe « P1 scan » (17 tests).

**Comportement**
- PENDING avec temps restant : le pop-up s'ouvre une fois, avec le compte à rebours du serveur et la sonnerie de l'écran V2.
- EXPIRED, NOT_PENDING, WRONG_DRIVER, NOT_V2, PENDING à 0 ms, erreur réseau : rien, **aucune sonnerie**. Le scan ne déclenche jamais l'ancienne sonnerie. Le chemin des notifications NOT_V2 n'a pas changé (sonnerie legacy conservée).
- Écran critique ouvert : pas de scan ni d'ouverture automatique. Une notification PENDING reçue au premier plan n'ouvre rien, et un appui sur la notification est mis de côté. En quittant l'écran critique : l'appui mis de côté est traité, puis un scan forcé est lancé.
- Course notification / scan / appui : un seul écran (`_checking`, `_openOrderIds`, revérification dans `_open`).
- Pas de vérification périodique (non demandée).

**Résultats**
- `flutter test` (tout le dossier test) : **83/83 OK**, dont 62 dans le fichier proposition (45 existants + 17 nouveaux).
- `flutter analyze` sur les 6 fichiers : 0 erreur, 0 warning. 1 info déjà présente avant (`Common.dart:823`, `fromBytes` déprécié).

**Risques résiduels**
- Si le token a expiré, un scan au retour au premier plan affiche la boîte « session expirée » (`handleResponse` 401). C'est le même comportement que les autres chargements de l'app, mais il peut désormais apparaître au retour au premier plan.
- Seule la page 1 de la liste Attribué est scannée (en pratique 0 ou 1 commande).
- Si `DeliveryDashBoard` est l'écran racine (cas P3), le scan au retour au premier plan n'a pas lieu. La vérification au chargement de l'onglet Attribué reste active.
- Accepter depuis un pop-up ouvert par-dessus `DeliveryDashBoard` empile un second tableau de bord. C'est déjà le cas avec les notifications, et ce n'est pas traité ici.
- Si la notification au premier plan iOS ne fonctionne pas (H1), un livreur qui reste sur l'accueil ne voit la proposition qu'au prochain retour au premier plan ou au prochain chargement de l'onglet Attribué.

**Tests à faire sur iPhone (puis Android)**
1. App en arrière-plan, nouvelle commande, la notification arrive, on rouvre **par l'icône** : le pop-up s'ouvre avec le temps restant.
2. App fermée, proposition en cours, ouverture par l'icône : le pop-up s'ouvre après le splash et l'accueil.
3. Appui sur la notification, à chaud puis à froid : **un seul** pop-up.
4. App au premier plan sur l'accueil : un seul pop-up à la réception.
5. Livreur sur l'écran Récupération/Livraison quand une proposition arrive : pas de pop-up. Au retour, le pop-up s'ouvre si la proposition est encore valide.
6. Proposition expirée (attendre > 2 min) puis ouverture de l'app : pas de pop-up, pas de sonnerie.
7. Commande attribuée manuellement (admin) dans Attribué, puis plusieurs allers-retours arrière-plan / premier plan et des changements d'onglet : jamais de pop-up ni de sonnerie.
8. Refus depuis le pop-up, puis retour au premier plan : il ne se rouvre pas.
9. Déconnexion puis reconnexion : aucun pop-up tant qu'on n'est pas connecté comme livreur.

---

## [2026-10-08] Audit Flutter — commande #136 (pop-up V2 + workflow après Accepter)

**Lecture seule.** Aucun fichier de code modifié, aucun commit, aucun déploiement. Seul ce rapport a été mis à jour. Le code serveur a été lu dans la copie de `backup/ftp`, qui peut différer de la production.

**Vérifié côté serveur (backup)** : la notif V2 envoie `type=courier_assigned` et `id=ORDER_136` (`CommonNotification.php:25,76-77`). C'est exactement ce que filtre `_isDriverProposalPush` (`Common.dart:495-500`). `driver-proposal/{order}` renvoie PENDING pour le livreur 9 pendant 120 s. Le filtre de type et d'id n'est donc pas en cause.

### AUDIT 1 — Pop-up 120 s non ouvert

**P1 — PROUVÉ : seule une notif peut ouvrir l'écran. Aucun rattrapage au rafraîchissement.**
- Fichiers : `DriverProposalLauncher.dart:62-99`, `Common.dart:436-441` (clic), `Common.dart:466-472` (premier plan), `DHomeFragment.dart:193-199` (sert seulement à consommer un clic en attente), `DeliveryDashBoard.dart:309-335` (liste).
- Cause : `NewDeliveryProposalScreen` ne s'ouvre que dans deux cas : (a) une notif reçue app au premier plan, (b) un clic sur la notif. Ni `DHomeFragment` ni `DeliveryDashBoard` n'appellent `driver-proposal`. Une proposition V2 est en statut `courier_assigned`, donc elle apparaît dans « Attribué » avec l'ancien bouton ✓.
- Reproduction : livreur iOS avec l'app en arrière-plan. La notif arrive. Il ouvre l'app par l'icône ou le sélecteur d'apps, **sans toucher la notif**. Résultat : pas de pop-up, commande visible dans « Attribué ». Il suffit aussi que l'app soit au premier plan et que P2 se produise.
- Correction minimale : au `resume` et à l'ouverture de `DHomeFragment`/`DeliveryDashBoard`, appeler `driverProposalLauncher.onForegroundAssigned(id)` pour chaque commande `courier_assigned` du livreur. L'appel est déjà protégé par `isOpen` et validé par le backend. Option : faire ouvrir la proposition par le bouton ✓ de l'onglet Attribué (voir P5).
- Risques : double ouverture (couverte par `_openOrderIds`), appels réseau en plus, sonnerie déclenchée à chaque reprise si l'état est PENDING.
- Tests : app en arrière-plan + ouverture par l'icône → pop-up. Liste contenant 2 commandes attribuées. Proposition expirée → pas de pop-up.

**P2 — PROUVÉ (chemin silencieux) / À CONFIRMER sur le téléphone (cause réelle du #136)**
- `DriverProposalLauncher.dart:65-71` : si `driver-proposal` échoue (réseau, 401, 5xx, timeout), l'erreur est ignorée. Pas d'écran, pas de nouvel essai, pas de trace. `:79-80` : les états EXPIRED, NOT_PENDING et WRONG_DRIVER ne font rien non plus.
- Correction : ajouter `veloxiTrace('PROPOSAL', …)` sur les événements reçu, fetch OK/KO et état, puis un nouvel essai unique après environ 2 s.
- Test : reproduire avec l'app au premier plan sur iOS et lire les logs Xcode (`NOTIFICATION WILL DISPLAY LISTENER CALLED` est déjà affiché par `Common.dart:461`).

**H1 — HYPOTHÈSE iOS (à tester sur le téléphone) : les callbacks OneSignal ne seraient pas reçus.**
- `ios/Runner/AppDelegate.swift` (modifié, non commité) : passage au cycle de vie UIScene (`FlutterImplicitEngineDelegate`). L'enregistrement des plugins est désormais différé. `firebase_messaging` (pubspec l.83) cohabite avec `onesignal_flutter` 5.3, et les deux veulent être le `UNUserNotificationCenter.delegate`.
- Effet possible : `addForegroundWillDisplayListener` et/ou `addClickListener` ne sont jamais appelés sur iOS, surtout au démarrage à froid depuis la notif (les `launchOptions` arrivent par la scène).
- Test : sur un build TestFlight/debug iOS, vérifier dans les logs (OneSignal est en `verbose`) que le listener premier plan est appelé, puis que le clic l'est aussi, à froid et à chaud. Comparer avec Android.
- Correction : seulement si c'est confirmé. Ne pas toucher à la config iOS sans validation.

**P3 — PROUVÉ (cas limite)** : `DriverProposalLauncher.dart:92` met le clic de côté tant que `DHomeFragment` n'est pas affiché. Si le livreur arrive sur un autre écran racine (`VerificationListScreen`, `UserCitySelectScreen`, `DeliveryDashBoard` ouvert avec `isNewTask` depuis `LoadPaytrWebView`), le pop-up ne s'ouvre pas. Correction : appeler aussi `attachHome()` depuis `DeliveryDashBoard`. Risque faible.

### AUDIT 2 — Workflow après Accepter (onglet Attribué)

**P4 — PROUVÉ : le bouton Accepter appelle le même endpoint V2, mais ignore la réponse.**
- `DeliveryDashBoard.dart:872-901` → `onTapData` `:1583-1591` → `updateOrder(status: active)` (`RestApis.dart:568-628`) → `POST order-update/{id}` en multipart. C'est le même endpoint et le même `status=active` que `HttpDriverProposalApi.accept` (`DriverProposalService.dart:68-80`). Le serveur applique donc bien l'acceptation V2 (3M), ce que confirme l'historique (`active` à 22:01:55).
- Mais `sendMultiPartRequest` (`RestApis.dart:335-361`) ne regarde ni le code HTTP ni `result`. Un 409 `expired`/`not_pending` ou un 403 est traité comme un succès : le `.then` change d'onglet sans afficher d'erreur.
- Correction minimale : dans l'onglet Attribué, appeler `HttpDriverProposalApi().accept(id)` et utiliser `mapAcceptResponse` (toast selon le résultat, changement d'onglet seulement si `accepted`). Pour une commande non V2, garder l'ancien chemin. Ou plus simple : faire ouvrir `NewDeliveryProposalScreen` par le bouton ✓.
- Risques : les commandes non V2 (legacy) doivent garder le même comportement. Tests : acceptation à moins de 120 s, après 120 s (409), par un autre livreur (403), commande legacy.

**P5 — PROUVÉ (mineur)** : après le succès, `:1589-1590` appelle `jumpToPage` (qui déclenche `onPageChanged` puis `getOrderListApiCall`, `:546-562`) **et** `getOrderListApiCall()`. La liste est donc chargée deux fois en parallèle. `currentPage` n'est pas remis à 1 dans `onPageChanged` : si l'onglet Attribué avait été paginé, l'onglet Accepté charge une page > 1 et peut s'afficher vide. Correction : `currentPage = 1` dans `onPageChanged` et suppression de l'appel en double. Test : accepter puis vérifier que #136 apparaît bien dans Accepté.

**P6 — PROUVÉ / À CONFIRMER avec les données du #136 : blocages possibles sur Accepté → Récupération.**
- `:1592-1617` : si `pickupPoint.startTime/endTime` sont renseignés (commande programmée, `CreateOrderScreen.dart:467-470`) et que l'heure est hors créneau, seul le toast `earlyPickupMsg` s'affiche et rien d'autre ne se passe. `DateTime.parse` interprète les chaînes sans fuseau comme heure locale, donc un décalage UTC↔Paris de 2 h est possible. `pickupPoint!` provoque un crash s'il est null.
- `:1600, 1620` : `bool isCheck = await …launch()`. Le type générique est inféré comme `dynamic` (l'analyse statique ne signale rien). Si l'écran est fermé avec `null`, c'est une `TypeError` à l'exécution et la liste n'est pas rafraîchie.
- `ReceivedScreenOrderScreen.dart:169-214` : le retrait passe aussi par `updateOrder`, donc un refus serveur est affiché comme « Récupération réussie » (même cause que P4). Les validations paiement, OTP et signature (`:573-622`, `:750-778`) n'ont pas été modifiées (paiements hors périmètre).
- À fournir pour conclure : JSON `order-list` de #136 (`pickup_point.start_time/end_time`, `payment_collect_from`, `payment_id`) et le symptôme exact sur le téléphone (bouton absent, toast, écran figé ?).

### Ce qui reste à tester sur le téléphone
1. iOS au premier plan : est-ce que `NOTIFICATION WILL DISPLAY LISTENER CALLED` apparaît, et quel est le résultat de `driver-proposal` (P2/H1) ?
2. iOS en arrière-plan + clic sur la notif, à chaud puis à froid (H1/P3).
3. Ouverture par l'icône sans clic (P1, on s'attend à aucun pop-up).
4. Symptôme exact après Accepter pour #136 (P5/P6).

**Priorité proposée** : P1 + P4 (les deux corrections passent par le mécanisme V2 existant), puis P2 (traces). Ensuite H1, seulement si les tests 1 et 2 l'indiquent. **Rien n'est corrigé avant validation humaine.**

---

## [2026-10-07] Android APK Release (installation manuelle)

- **Tâche** : `~/Developer/flutter/bin/flutter build apk --release` dans `~/Developer/veloxi` (Flutter 3.41.4, working tree actuel).
- **Statut** : ❌ **ÉCHEC** au moment de la signature (`:app:packageRelease`). La compilation Dart/Gradle s'est faite jusqu'au packaging (environ 2 min 31 s).
- **Erreur** : `SigningConfig "release" is missing required property "storeFile".`
  - Cause : `android/key.properties` est absent (il est gitignoré). `android/app/build.gradle` lit `storeFile`, `keyAlias` et les mots de passe dans ce fichier. Le keystore `key/veloxi.jks` est bien présent (suivi par Git, commit `v-8.5`).
  - Correction minimale proposée (EN ATTENTE D'ACCORD) : recréer `android/key.properties` (gitignoré, aucun code modifié) avec `storeFile=../../key/veloxi.jks`, `keyAlias`, `keyPassword` et `storePassword` à fournir par le propriétaire du keystore. Les signatures restent alors identiques à celles du Play Store et les mises à jour se feront par-dessus les versions installées.
  - Alternative test uniquement : signer avec la clé debug. Dans ce cas, il faut désinstaller la version Play Store avant d'installer l'APK, car les signatures sont différentes. Ce choix demande une modification de `build.gradle`, non faite.
- **Version / build** : versionName `8.5.0`, versionCode `81`, codés en dur dans `android/app/build.gradle` (pubspec `1.0.0+1` ignoré). applicationId `com.tsdigital.veloxiapp`. Non modifiés.
- **APK** : aucun APK release produit. Pas de chemin, de taille ni de SHA-256. Seul un ancien `app-debug.apk` existe dans `build/app/outputs/flutter-apk/`.
- **Fichiers modifiés** : aucun fichier suivi. `git status` et les SHA-256 des fichiers modifiés ou non suivis sont identiques avant et après. Seul changement : `android/local.properties` (gitignoré, auto-généré par Flutter), où `flutter.buildMode` est passé de debug à release. Les artefacts sont dans `build/` (gitignoré).
- **Avertissements** : `flutter doctor` signale le canal « unknown » et l'absence du simulateur iOS 27 (non bloquants pour Android). Il y a aussi des warnings `google_api_headers` sur l'implémentation des plugins par défaut (non bloquants).
- **Production** : aucune modification (hub.veloxi.fr, API, URLs, Auto-Assign V2, permissions intacts). Aucun commit, rien déployé sur Google Play.

---


## Tâche réalisée
Envoi sur TestFlight de la version iOS actuelle de Véloxi (code du working tree, tel qu'il tourne sur le simulateur), en **1.0.1 (8)**.

## Statut
UPLOAD RÉUSSI. Le build est **en traitement chez Apple** (« Uploaded package is processing »). Il apparaîtra dans TestFlight une fois traité.

## Résumé
- Bundle ID : `com.tsdigital.veloxiapp`, Team `4F2CRUXP9F`, signature automatique. Aucun changement de Bundle ID, de capacités ni de signing.
- Version et build : 1.0 (6) → **1.0.1 (8)**, aligné sur TestFlight où le dernier build était 1.0.1 (7).
- Build : `flutter build ipa --release --build-name 1.0.1 --build-number 8`. L'archive a été vérifiée (`CFBundleShortVersionString` 1.0.1, `CFBundleVersion` 8, arm64).
- Signature de distribution : « Cloud Managed Apple Distribution », créée et gérée par Xcode via `-allowProvisioningUpdates`.
- Upload : `xcodebuild -exportArchive` (destination `upload`, `app-store-connect`, `manageAppVersionAndBuildNumber=false` pour bloquer tout changement automatique du numéro de build).
  - 1re tentative : `EXPORT FAILED` (exit 70), « Couldn't communicate with a helper application » (échec de transport).
  - 2e tentative (2026-10-06, 17:26–17:30) : **EXPORT SUCCEEDED**, « Upload succeeded ».
- Archive utilisée : `~/Developer/veloxi/build/ios/archive/Runner.xcarchive`. IPA : `build/ios/ipa/Veloxi Delivery.ipa` (91,9 Mo).

## Fichiers modifiés
- `ios/Runner.xcodeproj/project.pbxproj` : seulement 6 lignes, dans la cible Runner (Debug/Release/Profile) : `MARKETING_VERSION` 1.0 → 1.0.1 et `CURRENT_PROJECT_VERSION` 6 → 8.
- `ios/Podfile.lock` (non suivi par Git) : réécrit par le `pod install` automatique de `flutter build`. Le Podfile n'a pas changé.
- `docs/CLAUDE_HANDOFF.md` (ce fichier).
- Rien d'autre. Les fichiers déjà modifiés ou non commités avant la tâche sont intacts, sans reset, checkout, clean ni commit.

## Tests
- `flutter doctor` : seulement des avertissements non bloquants (canal Flutter « unknown », simulateur iOS 27 absent).
- Le build Release, l'archive et l'export App Store sont OK. La validation App Store Connect est passée (warnings seulement).
- Pas de nouveaux tests fonctionnels : le code n'a pas changé. Le même code tournait sur le simulateur iPhone 17 Pro Max avant l'envoi.

## Décisions prises
- Seule la cible Runner a été versionnée. L'extension OneSignal est restée à 1.0 (1), conformément à la consigne « seules modifications strictement nécessaires ».
- Les erreurs du Splash n'ont pas été corrigées (`twilioSms` null, `BaseLanguage.of(context)!`), comme demandé.
- Le numéro de build marqué dans `pubspec.yaml` (1.0.0+1) n'a pas été modifié, car iOS lit les valeurs du projet Xcode.

## Points à valider par ChatGPT / humain
- Vérifier dans App Store Connect que le build 1.0.1 (8) termine son traitement, puis l'activer pour les testeurs.
- Répondre à la question sur le chiffrement (export compliance) si App Store Connect la pose : `ITSAppUsesNonExemptEncryption` n'est pas défini dans `Info.plist`.
- Décider s'il faut aligner l'extension OneSignal sur la version de l'app (voir Risques).
- Décider s'il faut commiter le changement de version du `project.pbxproj`.

## Risques / limites
- Warnings App Store Connect (non bloquants) : l'extension OneSignal est en 1.0 (1), l'app en 1.0.1 (8) (`CFBundleShortVersionString` / `CFBundleVersion` Mismatch). Pour les supprimer au prochain envoi, il faudrait aligner `MARKETING_VERSION` / `CURRENT_PROJECT_VERSION` de la cible extension, sans risque fonctionnel.
- Les dSYM manquent pour AppInvokeSDK, PaymentSDK et Razorpay : les crashs dans ces SDK ne seront pas symbolisés. Sans effet sur le fonctionnement.
- Le build contient tout le working tree non commité (36+ fichiers `lib/` modifiés, nouveaux composants delivery, downgrade webview dans le pubspec). Aucun commit Git ne correspond exactement au build 8.
- Le `Info.plist` a toujours le mode d'arrière-plan `location` et le texte d'usage « Toujours ». Apple pourra poser des questions à la review App Store, mais pas pour TestFlight interne.
- Les erreurs du Splash au démarrage sont toujours présentes dans ce build (non bloquantes sur le simulateur).

## Production
Aucune action : ni Laravel, ni `.env`, ni API. `AUTO_ASSIGN_V2_ENABLED=true` n'a pas été touché.

## Flutter
SDK `~/Developer/flutter` (3.41.4) confirmé par `Generated.xcconfig`. Aucun changement de dépendances. Aucune logique modifiée (Auto-Assign V2, GPS/heartbeat, notifications, API).

## Prochaine étape suggérée
Attendre la fin du traitement Apple, puis installer 1.0.1 (8) via TestFlight sur un iPhone physique. Valider ensuite Auto-Assign V2 en conditions réelles : proposition de course, position en arrière-plan quand le livreur est Disponible, notifications push en production.
