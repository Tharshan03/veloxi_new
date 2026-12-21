<?php

namespace App\Console\Commands;

use App\Models\DefaultKeyword;
use App\Models\LanguageList;
use App\Models\LanguageVersionDetail;
use App\Models\LanguageWithKeyword;
use App\Models\Screen;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P7E-3 — one-shot batch creator for the 69 new i18n keys (656-724).
 *
 * Reproduces, on purpose, the exact fan-out performed by
 * DefaultkeywordController::store() (screen_id/keyword_id/keyword_name/
 * keyword_value on DefaultKeyword, then one LanguageWithKeyword per
 * LanguageList row seeded with the same keyword_value, then a single
 * LanguageVersionDetail#1 version bump) — but as one transactional batch
 * instead of 69 individual admin-panel submissions.
 *
 * This file is meant to be deleted after the batch has been run once.
 */
class VeloxiCreateI18nBatch extends Command
{
    protected $signature = 'veloxi:i18n-create-p7 {--commit : Actually write to the database. Without this flag the command only reports what it would do.}';

    protected $description = 'P7E-3: create the 69 new DefaultKeyword/LanguageWithKeyword rows (656-724) in one guarded transaction. Dry-run by default.';

    private const EXPECTED_COUNT = 69;
    private const EXPECTED_FIRST_ID = 656;
    private const EXPECTED_LAST_ID = 724;
    private const REQUIRED_MAX_BEFORE = 655;
    private const MYSQL_LOCK_NAME = 'veloxi_i18n_batch_p7';
    private const MYSQL_LOCK_TIMEOUT_SECONDS = 10;

    public function handle(): int
    {
        $isCommit = (bool) $this->option('commit');

        $manifest = $this->manifest();

        // --- C: static manifest shape checks (run regardless of mode) ---
        $shapeErrors = $this->validateManifestShape($manifest);
        if (!empty($shapeErrors)) {
            $this->error('Manifest shape validation failed:');
            foreach ($shapeErrors as $e) {
                $this->error('  - ' . $e);
            }
            return self::FAILURE;
        }

        // --- resolve + sanity-check screen_ids actually exist in this DB ---
        $usedScreenIds = collect($manifest)->pluck('screen_id')->unique()->sort()->values()->all();
        $existingScreenIds = Screen::whereIn('screenId', $usedScreenIds)->pluck('screenId')->map(fn ($v) => (int) $v)->all();
        $missingScreenIds = array_values(array_diff($usedScreenIds, $existingScreenIds));
        if (!empty($missingScreenIds)) {
            $this->error('The following screen_id values used in the manifest do not exist in the screens table: ' . implode(', ', $missingScreenIds));
            $this->error('Refusing to guess a screen_id. Aborting before any write.');
            return self::FAILURE;
        }

        // --- preflight MAX(keyword_id) check (same expression style as DefaultkeywordController::create()) ---
        $currentMax = $this->currentMaxKeywordId();
        $languageCount = LanguageList::count();
        $versionRow = LanguageVersionDetail::find(1);
        $versionBefore = $versionRow?->version_no;

        // --- D: pre-write collision check against the live DB ---
        $collisions = $this->findCollisions($manifest);

        $this->printSummary($isCommit, $currentMax, $languageCount, $manifest, $versionBefore, $usedScreenIds, $collisions);

        if (!empty($collisions['ids']) || !empty($collisions['names'])) {
            $this->error('Collision(s) detected against the live database. ABORTING ENTIRE BATCH. No write attempted.');
            return self::FAILURE;
        }

        if ($currentMax !== self::REQUIRED_MAX_BEFORE) {
            $this->warn(sprintf(
                'Preflight MAX(keyword_id) is %s, expected %d.%s',
                $currentMax === null ? 'NULL' : $currentMax,
                self::REQUIRED_MAX_BEFORE,
                $isCommit ? ' Commit would be aborted before any write.' : ' (dry-run: reporting only)'
            ));
            if ($isCommit) {
                $this->error('Aborting before any write: MAX(keyword_id) precondition not met.');
                return self::FAILURE;
            }
        }

        if (!$isCommit) {
            $this->info('DRY-RUN COMPLETE — no database write was made. Re-run with --commit to execute for real (after re-verifying MAX(keyword_id) is still 655).');
            return self::SUCCESS;
        }

        // ===================== COMMIT PATH =====================

        $lockAcquired = $this->acquireMysqlLock();
        if (!$lockAcquired) {
            $this->error('Could not acquire MySQL named lock "' . self::MYSQL_LOCK_NAME . '" within ' . self::MYSQL_LOCK_TIMEOUT_SECONDS . 's. Another run of this command may already be in progress. Aborting before any write.');
            return self::FAILURE;
        }

        $createdDefaultKeywordIds = [];
        $createdLanguageWithKeywordIds = [];
        $versionAfter = null;

        try {
            DB::transaction(function () use (
                $manifest,
                &$createdDefaultKeywordIds,
                &$createdLanguageWithKeywordIds,
                &$versionAfter
            ) {
                // --- F: re-check MAX(keyword_id) again, as close to the writes as this schema allows ---
                // NOTE: keyword_id has no unique index (confirmed in P7E-1 audit), so an ordinary
                // SELECT ... FOR UPDATE / MAX() aggregate on it does not provide a true gap lock in
                // InnoDB. The MySQL named lock acquired above only serializes concurrent RUNS OF THIS
                // COMMAND; it does NOT block the admin "Add Keyword" UI from racing it. This in-transaction
                // re-check plus the collision checks below are the actual safety net for that gap.
                $maxInTx = $this->currentMaxKeywordId();
                if ($maxInTx !== self::REQUIRED_MAX_BEFORE) {
                    throw new \RuntimeException(sprintf(
                        'In-transaction MAX(keyword_id) is %s, expected %d. Aborting and rolling back.',
                        $maxInTx === null ? 'NULL' : $maxInTx,
                        self::REQUIRED_MAX_BEFORE
                    ));
                }

                // --- D (repeated in-transaction): re-check collisions immediately before writing ---
                $collisionsInTx = $this->findCollisions($manifest);
                if (!empty($collisionsInTx['ids']) || !empty($collisionsInTx['names'])) {
                    throw new \RuntimeException('Collision detected inside transaction (keyword_id: [' .
                        implode(',', $collisionsInTx['ids']) . '], keyword_name: [' .
                        implode(',', $collisionsInTx['names']) . ']). Aborting and rolling back.');
                }

                $languages = LanguageList::all();
                if ($languages->count() < 1) {
                    throw new \RuntimeException('LanguageList::all() returned zero rows — refusing to create a batch with no fan-out target.');
                }

                // --- G/H/I: explicit fields only, ALL LanguageList rows, keyword_value copied from DefaultKeyword ---
                foreach ($manifest as $candidate) {
                    $defaultKeyword = DefaultKeyword::create([
                        'screen_id'     => $candidate['screen_id'],
                        'keyword_id'    => $candidate['keyword_id'],
                        'keyword_name'  => $candidate['keyword_name'],
                        'keyword_value' => $candidate['value_fr'],
                    ]);
                    $createdDefaultKeywordIds[] = $defaultKeyword->id;

                    foreach ($languages as $language) {
                        $lwk = LanguageWithKeyword::create([
                            'language_id'   => $language->id,
                            'keyword_id'    => $defaultKeyword->keyword_id,
                            'screen_id'     => $defaultKeyword->screen_id,
                            'keyword_value' => $defaultKeyword->keyword_value,
                        ]);
                        $createdLanguageWithKeywordIds[] = $lwk->id;
                    }
                }

                // --- Step 6: in-transaction assertions ---
                $expectedLwkCount = self::EXPECTED_COUNT * $languages->count();

                $dkCount = DefaultKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
                if ($dkCount !== self::EXPECTED_COUNT) {
                    throw new \RuntimeException("Assertion failed: DefaultKeyword count for 656-724 is $dkCount, expected " . self::EXPECTED_COUNT);
                }

                $lwkCount = LanguageWithKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
                if ($lwkCount !== $expectedLwkCount) {
                    throw new \RuntimeException("Assertion failed: LanguageWithKeyword count for 656-724 is $lwkCount, expected $expectedLwkCount");
                }

                foreach ($manifest as $candidate) {
                    $byId = DefaultKeyword::where('keyword_id', $candidate['keyword_id'])->count();
                    if ($byId !== 1) {
                        throw new \RuntimeException("Assertion failed: expected exactly 1 DefaultKeyword for keyword_id {$candidate['keyword_id']}, found $byId");
                    }
                    $byName = DefaultKeyword::where('keyword_name', $candidate['keyword_name'])->count();
                    if ($byName !== 1) {
                        throw new \RuntimeException("Assertion failed: expected exactly 1 DefaultKeyword for keyword_name {$candidate['keyword_name']}, found $byName");
                    }
                    $pairCount = LanguageWithKeyword::where('keyword_id', $candidate['keyword_id'])->count();
                    if ($pairCount !== $languages->count()) {
                        throw new \RuntimeException("Assertion failed: expected {$languages->count()} LanguageWithKeyword rows for keyword_id {$candidate['keyword_id']}, found $pairCount");
                    }
                    foreach ($languages as $language) {
                        $exactPair = LanguageWithKeyword::where('keyword_id', $candidate['keyword_id'])
                            ->where('language_id', $language->id)
                            ->count();
                        if ($exactPair !== 1) {
                            throw new \RuntimeException("Assertion failed: expected exactly 1 LanguageWithKeyword for (language_id={$language->id}, keyword_id={$candidate['keyword_id']}), found $exactPair");
                        }
                    }
                }

                // --- J: single version increment, implemented directly here (not via the helper) ---
                $versionRow = LanguageVersionDetail::find(1);
                if ($versionRow === null) {
                    throw new \RuntimeException('Assertion failed: LanguageVersionDetail id=1 does not exist. Aborting and rolling back.');
                }
                $versionRow->increment('version_no', 1);
                $versionAfter = $versionRow->fresh()->version_no;
            });
        } catch (\Throwable $e) {
            $this->releaseMysqlLock();
            $this->error('COMMIT FAILED — transaction rolled back. Nothing was persisted.');
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->releaseMysqlLock();

        $this->info('Transaction committed.');
        $this->line('Created DefaultKeyword PKs: ' . $this->summarizeIdList($createdDefaultKeywordIds));
        $this->line('Created LanguageWithKeyword PKs: ' . $this->summarizeIdList($createdLanguageWithKeywordIds));

        // --- Step 7: post-commit, read-only verification ---
        return $this->postCommitVerification($manifest, $languageCount, $versionBefore, $versionAfter, $createdDefaultKeywordIds, $createdLanguageWithKeywordIds);
    }

    private function postCommitVerification(
        array $manifest,
        int $languageCount,
        $versionBefore,
        $versionAfter,
        array $createdDefaultKeywordIds,
        array $createdLanguageWithKeywordIds
    ): int {
        $maxAfter = $this->currentMaxKeywordId();
        $dkCountAfter = DefaultKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
        $lwkCountAfter = LanguageWithKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
        $languageCountAfter = LanguageList::count();
        $versionRowAfter = LanguageVersionDetail::find(1);
        $expectedLwkCount = self::EXPECTED_COUNT * $languageCountAfter;

        $this->line('--- POST-COMMIT VERIFICATION (read-only) ---');
        $this->line("MAX(keyword_id): $maxAfter (expected " . self::EXPECTED_LAST_ID . ')');
        $this->line("New DefaultKeyword count (656-724): $dkCountAfter (expected " . self::EXPECTED_COUNT . ')');
        $this->line("New LanguageWithKeyword count (656-724): $lwkCountAfter (expected $expectedLwkCount)");
        $this->line("LanguageList count: $languageCountAfter (was $languageCount at preflight)");
        $this->line("LanguageVersionDetail#1 version_no: " . ($versionRowAfter?->version_no ?? 'MISSING') . " (before=$versionBefore, expected after=" . (($versionBefore ?? 0) + 1) . ')');

        $ok = $maxAfter === self::EXPECTED_LAST_ID
            && $dkCountAfter === self::EXPECTED_COUNT
            && $lwkCountAfter === $expectedLwkCount
            && $languageCountAfter === $languageCount
            && $versionRowAfter !== null
            && (int) $versionRowAfter->version_no === (int) (($versionBefore ?? 0) + 1);

        if ($ok) {
            $this->info('POST-COMMIT VERIFICATION: SUCCESS — state matches expected values.');
            return self::SUCCESS;
        }

        $this->error('POST-COMMIT VERIFICATION: MISMATCH.');
        $this->error('The transaction already committed. NOTHING was auto-deleted.');
        $this->error('DefaultKeyword PKs created this run: ' . $this->summarizeIdList($createdDefaultKeywordIds));
        $this->error('LanguageWithKeyword PKs created this run: ' . $this->summarizeIdList($createdLanguageWithKeywordIds));
        $this->error('Handle rollback deliberately using these exact PK lists (see docs/VELOXI_TECHNICAL_AUDITS.md P7E-1 section P).');
        return self::FAILURE;
    }

    /**
     * @return array<int, array{keyword_id:int, keyword_name:string, screen_id:int, value_fr:string, value_en_reference:string}>
     */
    private function manifest(): array
    {
        // value_en_reference is NEVER written by this command (see P7E-3 section 4):
        // it is kept only so the later CSV-based English update phase has the intended
        // target string next to the real language_with_keywords.id once that CSV is exported.
        return [
            ['keyword_id' => 656, 'keyword_name' => 'deliveryIntroTitle',              'screen_id' => 19, 'value_fr' => "Où livrer votre colis ?", 'value_en_reference' => "Where should we deliver your parcel?"],
            ['keyword_id' => 657, 'keyword_name' => 'deliveryIntroSubtitle',           'screen_id' => 19, 'value_fr' => "Indiquez l'adresse et la personne qui réceptionnera votre colis.", 'value_en_reference' => "Enter the address and the person who will receive your parcel."],
            ['keyword_id' => 658, 'keyword_name' => 'deliveryHeaderSubtitle',          'screen_id' => 19, 'value_fr' => "Indiquez où et comment livrer votre colis", 'value_en_reference' => "Tell us where and how to deliver your parcel"],
            ['keyword_id' => 659, 'keyword_name' => 'addressSectionSubtitle',          'screen_id' => 19, 'value_fr' => "Adresse et personne à contacter", 'value_en_reference' => "Address and contact person"],
            ['keyword_id' => 660, 'keyword_name' => 'courierInfoSectionTitle',         'screen_id' => 19, 'value_fr' => "Informations pour le livreur", 'value_en_reference' => "Information for the courier"],
            ['keyword_id' => 661, 'keyword_name' => 'courierInfoSubtitlePrefix',       'screen_id' => 19, 'value_fr' => "Ajoutez les détails utiles pour la", 'value_en_reference' => "Add useful details for the"],
            ['keyword_id' => 662, 'keyword_name' => 'routeVerificationHeaderSubtitle', 'screen_id' => 19, 'value_fr' => "Vérifiez les informations avant de continuer", 'value_en_reference' => "Check the information before continuing"],
            ['keyword_id' => 663, 'keyword_name' => 'finalizeOrderHeaderTitle',        'screen_id' => 19, 'value_fr' => "Finaliser la commande", 'value_en_reference' => "Finalize the order"],
            ['keyword_id' => 664, 'keyword_name' => 'finalizeOrderHeaderSubtitle',     'screen_id' => 19, 'value_fr' => "Choisissez votre mode de paiement", 'value_en_reference' => "Choose your payment method"],
            ['keyword_id' => 665, 'keyword_name' => 'routeIntroTitle',                 'screen_id' => 19, 'value_fr' => "Votre trajet", 'value_en_reference' => "Your route"],
            ['keyword_id' => 666, 'keyword_name' => 'routeIntroSubtitle',              'screen_id' => 19, 'value_fr' => "Vérifiez les adresses de récupération et de livraison.", 'value_en_reference' => "Check the pickup and delivery addresses."],
            ['keyword_id' => 667, 'keyword_name' => 'routeOverviewTitle',              'screen_id' => 19, 'value_fr' => "Aperçu du trajet", 'value_en_reference' => "Route overview"],
            ['keyword_id' => 668, 'keyword_name' => 'routeOverviewSubtitle',           'screen_id' => 19, 'value_fr' => "Itinéraire entre les deux adresses", 'value_en_reference' => "Route between both addresses"],
            ['keyword_id' => 669, 'keyword_name' => 'routeDetailsTitle',               'screen_id' => 19, 'value_fr' => "Détails du trajet", 'value_en_reference' => "Route details"],
            ['keyword_id' => 670, 'keyword_name' => 'routeDetailsSubtitle',            'screen_id' => 19, 'value_fr' => "Récupération et livraison", 'value_en_reference' => "Pickup and delivery"],
            ['keyword_id' => 671, 'keyword_name' => 'labelDelivery',                   'screen_id' => 19, 'value_fr' => "Livraison", 'value_en_reference' => "Delivery"],
            ['keyword_id' => 672, 'keyword_name' => 'parcelSummaryTitle',              'screen_id' => 19, 'value_fr' => "Résumé du colis", 'value_en_reference' => "Parcel summary"],
            ['keyword_id' => 673, 'keyword_name' => 'parcelSummarySubtitle',           'screen_id' => 19, 'value_fr' => "Informations principales", 'value_en_reference' => "Main information"],
            ['keyword_id' => 674, 'keyword_name' => 'deliveryModeLabel',               'screen_id' => 19, 'value_fr' => "Mode de livraison", 'value_en_reference' => "Delivery mode"],
            ['keyword_id' => 675, 'keyword_name' => 'courseSummaryTitle',              'screen_id' => 19, 'value_fr' => "Résumé de la course", 'value_en_reference' => "Trip summary"],
            ['keyword_id' => 676, 'keyword_name' => 'courseSummarySubtitle',           'screen_id' => 19, 'value_fr' => "Distance et tarif calculés", 'value_en_reference' => "Calculated distance and fare"],
            ['keyword_id' => 677, 'keyword_name' => 'vehicleChargeLabel',              'screen_id' => 19, 'value_fr' => "Frais véhicule", 'value_en_reference' => "Vehicle charge"],
            ['keyword_id' => 678, 'keyword_name' => 'localDeliveryTag',                'screen_id' => 19, 'value_fr' => "Livraison locale", 'value_en_reference' => "Local delivery"],
            ['keyword_id' => 679, 'keyword_name' => 'fastReliableTag',                 'screen_id' => 19, 'value_fr' => "rapide et fiable", 'value_en_reference' => "fast and reliable"],
            ['keyword_id' => 680, 'keyword_name' => 'securePaymentPill',               'screen_id' => 19, 'value_fr' => "Paiement sécurisé", 'value_en_reference' => "Secure payment"],
            ['keyword_id' => 681, 'keyword_name' => 'noHiddenFeesPill',                'screen_id' => 19, 'value_fr' => "Aucun frais caché", 'value_en_reference' => "No hidden fees"],
            ['keyword_id' => 682, 'keyword_name' => 'payAction',                       'screen_id' => 19, 'value_fr' => "Payer", 'value_en_reference' => "Pay"],
            ['keyword_id' => 683, 'keyword_name' => 'recommendedBadge',                'screen_id' => 19, 'value_fr' => "Recommandé", 'value_en_reference' => "Recommended"],
            ['keyword_id' => 684, 'keyword_name' => 'onlinePaymentDesc',               'screen_id' => 19, 'value_fr' => "Rapide, sécurisé et confirmation immédiate.", 'value_en_reference' => "Fast, secure, and instant confirmation."],
            ['keyword_id' => 685, 'keyword_name' => 'walletBalanceAvailableLabel',     'screen_id' => 19, 'value_fr' => "Solde disponible", 'value_en_reference' => "Available balance"],
            ['keyword_id' => 686, 'keyword_name' => 'pickupAddressHint',               'screen_id' => 19, 'value_fr' => "Saisissez l'adresse de récupération", 'value_en_reference' => "Enter the pickup address"],
            ['keyword_id' => 687, 'keyword_name' => 'deliveryAddressHint',             'screen_id' => 19, 'value_fr' => "Saisissez l'adresse de livraison", 'value_en_reference' => "Enter the delivery address"],
            ['keyword_id' => 688, 'keyword_name' => 'pickupPersonNameHint',            'screen_id' => 19, 'value_fr' => "Nom de la personne présente sur place", 'value_en_reference' => "Name of the person present on site"],
            ['keyword_id' => 689, 'keyword_name' => 'deliveryPersonNameHint',          'screen_id' => 19, 'value_fr' => "Nom de la personne qui réceptionne le colis", 'value_en_reference' => "Name of the person receiving the parcel"],
            ['keyword_id' => 690, 'keyword_name' => 'locationInfoHint',                'screen_id' => 19, 'value_fr' => "Bâtiment, étage, société, code d'accès...", 'value_en_reference' => "Building, floor, company, access code..."],
            ['keyword_id' => 691, 'keyword_name' => 'pickupInstructionsHint',          'screen_id' => 19, 'value_fr' => "Appeler à l'arrivée, prévenir la réception...", 'value_en_reference' => "Call on arrival, notify reception..."],
            ['keyword_id' => 692, 'keyword_name' => 'deliveryInstructionsHint',        'screen_id' => 19, 'value_fr' => "Sonner, appeler à l'arrivée, laisser à l'accueil...", 'value_en_reference' => "Ring the bell, call on arrival, leave at reception..."],
            ['keyword_id' => 693, 'keyword_name' => 'locationServicesDisabledTitle',   'screen_id' => 4,  'value_fr' => "Services de localisation désactivés", 'value_en_reference' => "Location Services Disabled"],
            ['keyword_id' => 694, 'keyword_name' => 'locationServicesDisabledMsg',     'screen_id' => 4,  'value_fr' => "Veuillez activer les services de localisation pour sélectionner votre adresse.", 'value_en_reference' => "Please enable location services to select your address."],
            ['keyword_id' => 695, 'keyword_name' => 'openSettingsAction',              'screen_id' => 4,  'value_fr' => "Ouvrir les réglages", 'value_en_reference' => "Open Settings"],
            ['keyword_id' => 696, 'keyword_name' => 'locationServicesStillDisabledMsg','screen_id' => 4,  'value_fr' => "Les services de localisation sont toujours désactivés", 'value_en_reference' => "Location services still disabled"],
            ['keyword_id' => 697, 'keyword_name' => 'locationAccessNeededTitle',       'screen_id' => 4,  'value_fr' => "Accès à la localisation requis", 'value_en_reference' => "Location Access Needed"],
            ['keyword_id' => 698, 'keyword_name' => 'locationAccessNeededMsg',         'screen_id' => 4,  'value_fr' => "Nous avons besoin de votre position pour livrer/récupérer votre colis", 'value_en_reference' => "We need your location in order to deliver/pickup your parcel"],
            ['keyword_id' => 699, 'keyword_name' => 'contactNameHintOptional',         'screen_id' => 19, 'value_fr' => "Nom de la personne à contacter (optionnel)", 'value_en_reference' => "Contact person's name (optional)"],
            ['keyword_id' => 700, 'keyword_name' => 'estimatedDeliveryTimeTag',        'screen_id' => 19, 'value_fr' => "10–25 min estimées*", 'value_en_reference' => "10–25 min estimated*"],
            ['keyword_id' => 701, 'keyword_name' => 'availableNowTag',                 'screen_id' => 19, 'value_fr' => "Disponible maintenant", 'value_en_reference' => "Available now"],
            ['keyword_id' => 702, 'keyword_name' => 'callAction',                      'screen_id' => 28, 'value_fr' => "Appeler", 'value_en_reference' => "Call"],
            ['keyword_id' => 703, 'keyword_name' => 'directionsAction',                'screen_id' => 28, 'value_fr' => "Itinéraire", 'value_en_reference' => "Directions"],
            ['keyword_id' => 704, 'keyword_name' => 'userTermsLabel',                  'screen_id' => 21, 'value_fr' => "CGU utilisateur", 'value_en_reference' => "User Terms & Conditions"],
            ['keyword_id' => 705, 'keyword_name' => 'driverTermsLabel',                'screen_id' => 21, 'value_fr' => "CGU livreur", 'value_en_reference' => "Driver Terms & Conditions"],
            ['keyword_id' => 706, 'keyword_name' => 'quickActionsTitle',               'screen_id' => 43, 'value_fr' => "Actions rapides", 'value_en_reference' => "Quick actions"],
            ['keyword_id' => 707, 'keyword_name' => 'payoutReportsTitle',              'screen_id' => 38, 'value_fr' => "Rapports de versement", 'value_en_reference' => "Payout Reports"],
            ['keyword_id' => 708, 'keyword_name' => 'payoutWeeklyOverviewSubtitle',    'screen_id' => 38, 'value_fr' => "Aperçu des gains hebdomadaires", 'value_en_reference' => "Weekly earnings overview"],
            ['keyword_id' => 709, 'keyword_name' => 'totalPayoutLabel',                'screen_id' => 38, 'value_fr' => "TOTAL VERSÉ", 'value_en_reference' => "TOTAL PAYOUT"],
            ['keyword_id' => 710, 'keyword_name' => 'totalPendingPayoutLabel',         'screen_id' => 38, 'value_fr' => "TOTAL EN ATTENTE", 'value_en_reference' => "TOTAL PENDING PAYOUT"],
            ['keyword_id' => 711, 'keyword_name' => 'noMoreRecordsMsg',                'screen_id' => 38, 'value_fr' => "Plus aucun enregistrement", 'value_en_reference' => "No more records"],
            ['keyword_id' => 712, 'keyword_name' => 'pullToRefreshMsg',                'screen_id' => 38, 'value_fr' => "Tirez vers le bas pour actualiser", 'value_en_reference' => "Pull down to refresh"],
            ['keyword_id' => 713, 'keyword_name' => 'tryAgainAction',                  'screen_id' => 38, 'value_fr' => "Réessayer", 'value_en_reference' => "Try Again"],
            ['keyword_id' => 714, 'keyword_name' => 'generatedOnPrefix',               'screen_id' => 38, 'value_fr' => "Généré le", 'value_en_reference' => "Generated"],
            ['keyword_id' => 715, 'keyword_name' => 'totalFareLabel',                  'screen_id' => 38, 'value_fr' => "Course totale", 'value_en_reference' => "Total Fare"],
            ['keyword_id' => 716, 'keyword_name' => 'tipsLabel',                       'screen_id' => 38, 'value_fr' => "Pourboires", 'value_en_reference' => "Tips"],
            ['keyword_id' => 717, 'keyword_name' => 'payoutAmountLabel',               'screen_id' => 38, 'value_fr' => "Montant du versement", 'value_en_reference' => "Payout Amount"],
            ['keyword_id' => 718, 'keyword_name' => 'viewDocumentAction',              'screen_id' => 38, 'value_fr' => "Voir le document", 'value_en_reference' => "View Document"],
            ['keyword_id' => 719, 'keyword_name' => 'processingStatusLabel',           'screen_id' => 38, 'value_fr' => "En cours", 'value_en_reference' => "Processing"],
            ['keyword_id' => 720, 'keyword_name' => 'payoutDocumentTitle',             'screen_id' => 38, 'value_fr' => "Document de versement livreur", 'value_en_reference' => "Driver Payout Report Document"],
            ['keyword_id' => 721, 'keyword_name' => 'invoiceDownloadedPrefix',         'screen_id' => 38, 'value_fr' => "Facture téléchargée dans", 'value_en_reference' => "Invoice downloaded at"],
            ['keyword_id' => 722, 'keyword_name' => 'storagePermissionMsg',            'screen_id' => 38, 'value_fr' => "Merci d'autoriser l'accès au stockage et de réessayer.", 'value_en_reference' => "Please allow storage permission and try again."],
            ['keyword_id' => 723, 'keyword_name' => 'attachmentDownloadedPrefix',      'screen_id' => 50, 'value_fr' => "Pièce jointe téléchargée dans", 'value_en_reference' => "Attachment downloaded at"],
            ['keyword_id' => 724, 'keyword_name' => 'checkForBidAction',               'screen_id' => 57, 'value_fr' => "Vérifier les enchères", 'value_en_reference' => "Check for Bid"],
        ];
    }

    /**
     * @return string[] validation errors, empty when the manifest shape is fine
     */
    private function validateManifestShape(array $manifest): array
    {
        $errors = [];

        $count = count($manifest);
        if ($count !== self::EXPECTED_COUNT) {
            $errors[] = "count is $count, expected " . self::EXPECTED_COUNT;
        }

        if ($count > 0) {
            $ids = array_column($manifest, 'keyword_id');
            $first = $ids[0];
            $last = $ids[$count - 1];
            if ($first !== self::EXPECTED_FIRST_ID) {
                $errors[] = "first id is $first, expected " . self::EXPECTED_FIRST_ID;
            }
            if ($last !== self::EXPECTED_LAST_ID) {
                $errors[] = "last id is $last, expected " . self::EXPECTED_LAST_ID;
            }

            $sorted = $ids;
            sort($sorted);
            for ($i = 1; $i < count($sorted); $i++) {
                if ($sorted[$i] !== $sorted[$i - 1] + 1) {
                    $errors[] = "IDs are not strictly contiguous: gap between {$sorted[$i - 1]} and {$sorted[$i]}";
                    break;
                }
            }

            if (count(array_unique($ids)) !== count($ids)) {
                $errors[] = 'duplicate keyword_id values inside the manifest itself';
            }

            $names = array_column($manifest, 'keyword_name');
            if (count(array_unique($names)) !== count($names)) {
                $errors[] = 'duplicate keyword_name values inside the manifest itself';
            }
        }

        return $errors;
    }

    private function currentMaxKeywordId(): ?int
    {
        $max = DefaultKeyword::selectRaw('MAX(CAST(keyword_id AS UNSIGNED)) as max_keyword_id')->value('max_keyword_id');
        return $max === null ? null : (int) $max;
    }

    /**
     * @return array{ids: int[], names: string[]}
     */
    private function findCollisions(array $manifest): array
    {
        $ids = array_column($manifest, 'keyword_id');
        $names = array_column($manifest, 'keyword_name');

        $collidingIds = DefaultKeyword::whereIn('keyword_id', $ids)->pluck('keyword_id')->map(fn ($v) => (int) $v)->all();
        $collidingNames = DefaultKeyword::whereIn('keyword_name', $names)->pluck('keyword_name')->all();

        return [
            'ids' => $collidingIds,
            'names' => $collidingNames,
        ];
    }

    private function acquireMysqlLock(): bool
    {
        $result = DB::selectOne('SELECT GET_LOCK(?, ?) as acquired', [self::MYSQL_LOCK_NAME, self::MYSQL_LOCK_TIMEOUT_SECONDS]);
        return $result !== null && (int) $result->acquired === 1;
    }

    private function releaseMysqlLock(): void
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) as released', [self::MYSQL_LOCK_NAME]);
    }

    private function summarizeIdList(array $ids): string
    {
        if (empty($ids)) {
            return '(none)';
        }
        $count = count($ids);
        $min = min($ids);
        $max = max($ids);
        return "$count rows, PK range $min-$max";
    }

    private function printSummary(
        bool $isCommit,
        ?int $currentMax,
        int $languageCount,
        array $manifest,
        $versionBefore,
        array $usedScreenIds,
        array $collisions
    ): void {
        $this->line('=== VELOXI P7E-3 i18n batch — ' . ($isCommit ? 'COMMIT' : 'DRY-RUN') . ' ===');
        $this->line('Mode: ' . ($isCommit ? 'COMMIT (will write if all checks pass)' : 'DRY-RUN (no write regardless of checks)'));
        $this->line('Current MAX(keyword_id): ' . ($currentMax === null ? 'NULL' : $currentMax) . ' (required: ' . self::REQUIRED_MAX_BEFORE . ')');
        $this->line('LanguageList count (fan-out width): ' . $languageCount);
        $this->line('Planned new DefaultKeyword count: ' . count($manifest));
        $this->line('Planned new LanguageWithKeyword count: ' . (count($manifest) * $languageCount));
        $this->line('Planned range: ' . self::EXPECTED_FIRST_ID . '-' . self::EXPECTED_LAST_ID);
        $this->line('Screen IDs used: ' . implode(', ', $usedScreenIds));
        $this->line('LanguageVersionDetail#1 version_no before: ' . ($versionBefore ?? 'MISSING ROW'));
        $this->line('LanguageVersionDetail#1 version_no expected after (commit only): ' . (($versionBefore ?? 0) + 1));
        if (!empty($collisions['ids'])) {
            $this->error('Colliding keyword_id already in DB: ' . implode(', ', $collisions['ids']));
        }
        if (!empty($collisions['names'])) {
            $this->error('Colliding keyword_name already in DB: ' . implode(', ', $collisions['names']));
        }
    }
}
