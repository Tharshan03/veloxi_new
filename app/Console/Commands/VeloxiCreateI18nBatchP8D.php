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
 * P7E-8D — one-shot batch creator for the 2 new i18n keys (725-726), Home Client widget.
 *
 * Same fan-out mechanism as VeloxiCreateI18nBatch (P7E-3): DefaultKeyword row per
 * key, one LanguageWithKeyword row per LanguageList row seeded with the same
 * FR/default value, then a single LanguageVersionDetail#1 version bump.
 *
 * Scoped strictly to 725-726. Never touches keyword_id 1-724.
 *
 * screen_id = 20 (DashboardScreen) for both keys — verified against the local
 * `screens` table and against existing DefaultKeyword rows on that same
 * screen_id: keyword_id 140 "myOrders"/"My orders", 142 "hey"/"Hey",
 * 376 "whatCanWeGetYou"/"What can we get you?" — this is the Home Client
 * landing screen (greeting + "my orders" shortcut + home widget prompt),
 * confirmed by direct vocabulary match, not guessed.
 *
 * This file is meant to be deleted after the batch has been run once.
 */
class VeloxiCreateI18nBatchP8D extends Command
{
    protected $signature = 'veloxi:i18n-create-p8d {--commit : Actually write to the database. Without this flag the command only reports what it would do.}';

    protected $description = 'P7E-8D: create the 2 new DefaultKeyword/LanguageWithKeyword rows (725-726) in one guarded transaction. Dry-run by default.';

    private const EXPECTED_COUNT = 2;
    private const EXPECTED_FIRST_ID = 725;
    private const EXPECTED_LAST_ID = 726;
    private const REQUIRED_MAX_BEFORE = 724;
    private const MYSQL_LOCK_NAME = 'veloxi_i18n_batch_p8d';
    private const MYSQL_LOCK_TIMEOUT_SECONDS = 10;

    public function handle(): int
    {
        $isCommit = (bool) $this->option('commit');

        $manifest = $this->manifest();

        $shapeErrors = $this->validateManifestShape($manifest);
        if (!empty($shapeErrors)) {
            $this->error('Manifest shape validation failed:');
            foreach ($shapeErrors as $e) {
                $this->error('  - ' . $e);
            }
            return self::FAILURE;
        }

        $usedScreenIds = collect($manifest)->pluck('screen_id')->unique()->sort()->values()->all();
        $existingScreenIds = Screen::whereIn('screenId', $usedScreenIds)->pluck('screenId')->map(fn ($v) => (int) $v)->all();
        $missingScreenIds = array_values(array_diff($usedScreenIds, $existingScreenIds));
        if (!empty($missingScreenIds)) {
            $this->error('The following screen_id values used in the manifest do not exist in the screens table: ' . implode(', ', $missingScreenIds));
            $this->error('Refusing to guess a screen_id. Aborting before any write.');
            return self::FAILURE;
        }

        $currentMax = $this->currentMaxKeywordId();
        $languageCount = LanguageList::count();
        $versionRow = LanguageVersionDetail::find(1);
        $versionBefore = $versionRow?->version_no;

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
            $this->info('DRY-RUN COMPLETE — no database write was made. Re-run with --commit to execute for real (after re-verifying MAX(keyword_id) is still 724).');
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
                $maxInTx = $this->currentMaxKeywordId();
                if ($maxInTx !== self::REQUIRED_MAX_BEFORE) {
                    throw new \RuntimeException(sprintf(
                        'In-transaction MAX(keyword_id) is %s, expected %d. Aborting and rolling back.',
                        $maxInTx === null ? 'NULL' : $maxInTx,
                        self::REQUIRED_MAX_BEFORE
                    ));
                }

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

                $expectedLwkCount = self::EXPECTED_COUNT * $languages->count();

                $dkCount = DefaultKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
                if ($dkCount !== self::EXPECTED_COUNT) {
                    throw new \RuntimeException("Assertion failed: DefaultKeyword count for 725-726 is $dkCount, expected " . self::EXPECTED_COUNT);
                }

                $lwkCount = LanguageWithKeyword::whereBetween('keyword_id', [self::EXPECTED_FIRST_ID, self::EXPECTED_LAST_ID])->count();
                if ($lwkCount !== $expectedLwkCount) {
                    throw new \RuntimeException("Assertion failed: LanguageWithKeyword count for 725-726 is $lwkCount, expected $expectedLwkCount");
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
        $this->line("New DefaultKeyword count (725-726): $dkCountAfter (expected " . self::EXPECTED_COUNT . ')');
        $this->line("New LanguageWithKeyword count (725-726): $lwkCountAfter (expected $expectedLwkCount)");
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
        $this->error('Handle rollback deliberately using these exact PK lists.');
        return self::FAILURE;
    }

    /**
     * @return array<int, array{keyword_id:int, keyword_name:string, screen_id:int, value_fr:string, value_en_reference:string}>
     */
    private function manifest(): array
    {
        // value_en_reference is NEVER written by this command: it is kept only so a
        // later CSV-based English update phase has the intended target string next
        // to the real language_with_keywords.id once that CSV is exported.
        //
        // screen_id = 20 (DashboardScreen) for both keys: verified against the local
        // `screens` table (screenId=20 => "DashboardScreen") and against existing
        // DefaultKeyword rows already living on that screen_id — 140:myOrders/"My
        // orders", 142:hey/"Hey", 376:whatCanWeGetYou/"What can we get you?" — the
        // greeting + "my orders" shortcut + home widget prompt cluster that is the
        // Home Client landing screen.
        return [
            ['keyword_id' => 725, 'keyword_name' => 'newDeliveryAction', 'screen_id' => 20, 'value_fr' => "Nouvelle livraison", 'value_en_reference' => "New delivery"],
            ['keyword_id' => 726, 'keyword_name' => 'activeOrdersTitle', 'screen_id' => 20, 'value_fr' => "Commandes actives", 'value_en_reference' => "Active orders"],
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
        $this->line('=== VELOXI P7E-8D i18n batch — ' . ($isCommit ? 'COMMIT' : 'DRY-RUN') . ' ===');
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
