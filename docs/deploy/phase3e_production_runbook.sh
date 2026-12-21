#!/bin/bash
# VÉLOXI — Auto-Assign V2 — Phase 3E — PRODUCTION DEPLOYMENT (POST /api/driver-location ONLY)
# Run in the o2switch cPanel Terminal (bash). Deploys ONLY:
#   - app/Http/Controllers/API/DriverLocationController.php (new)
#   - one route line in routes/api.php (surgical insert after driver-availability POST)
# No migration, no cache command, no Flutter, no AutoAssignEngineV2, no queue.
# Every check STOPs the script on failure. Rollback instructions at the end.
# Paste-safe: everything runs in a subshell, so a STOP never closes the terminal.
(
set -u
APP=/home/sc4bera6697/hub.veloxi.fr
CTRL=app/Http/Controllers/API/DriverLocationController.php
ANCHOR="Route::post('driver-availability', [API\DriverAvailabilityController::class, 'update']);"
fail() { echo; echo "=== STOP: $* ==="; exit 1; }

echo "=== PRECHECK"
cd "$APP" || fail "app path $APP not found"
pwd
php artisan --version
[ -e "$CTRL" ] && fail "DriverLocationController already exists: back it up and review, do not overwrite"
grep -n "driver-location\|DriverLocationController" routes/api.php && fail "driver-location route already present"
php -l routes/api.php || fail "routes/api.php syntax invalid BEFORE change"
grep -nF "$ANCHOR" routes/api.php || fail "driver-availability POST route (anchor) not found"
[ "$(grep -cF "$ANCHOR" routes/api.php)" = "1" ] || fail "anchor found more than once"
grep -n "driver-availability\|update-user-status\|'middleware' => \['auth:sanctum', 'assign_user_role'\]" routes/api.php
ls -la bootstrap/cache/
if ls bootstrap/cache/routes*.php >/dev/null 2>&1; then fail "route cache present (bootstrap/cache/routes*.php): review before continuing"; fi
echo "route cache: none"
[ -e app/Services/AutoAssignEngineV2.php ] && echo "WARNING: AutoAssignEngineV2.php exists in production (unexpected)" || echo "AutoAssignEngineV2: not deployed (expected)"
php artisan route:list --path=driver-availability -v
echo "--- hashes before (must be identical after)"
sha256sum app/Traits/OrderTrait.php app/Http/Controllers/API/DriverAvailabilityController.php app/Http/Controllers/API/UserController.php app/Http/Controllers/API/PaymentController.php | tee /tmp/p3e_hashes_before.txt

echo "=== BACKUP"
TS=$(date +%Y%m%d_%H%M%S)
B="$HOME/veloxi_backups/phase3e_$TS"
mkdir -p "$B" && cp -p routes/api.php "$B/api.php" || fail "backup failed"
sha256sum routes/api.php "$B/api.php"
echo "backup: $B"

echo "=== DEPLOY CONTROLLER"
cat > "$CTRL" <<'PHPEOF'
<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Auto-Assign V2 — Phase 3E: secure Driver GPS endpoint (future foreground heartbeat).
 *
 * The Driver is always the authenticated user: no user id is ever read from the request,
 * and identity fields are rejected. Only users.latitude, users.longitude and
 * users.last_location_update_at (server time) are written.
 *
 * users.is_available is NOT required: the future ON sequence is "send GPS, then turn
 * availability ON", so a Driver who is currently unavailable must be able to publish
 * a location. This endpoint never changes is_available, status, orders or Auto-Assign.
 */
class DriverLocationController extends Controller
{
    private const ACCEPTED_FIELDS = ['latitude', 'longitude'];

    public function update(Request $request)
    {
        $user = $request->user();

        // users.status = account authorization: an inactive Driver cannot publish a location.
        if ($user->user_type !== 'delivery_man' || (int) $user->status !== 1) {
            return json_message_response(__('message.permission_denied_for_account'), 403);
        }

        // Only latitude/longitude are accepted: identity fields (id, user_id, delivery_man_id)
        // and client timestamps are rejected instead of being silently ignored.
        $unexpected = array_diff(array_keys($request->all()), self::ACCEPTED_FIELDS);
        if (!empty($unexpected)) {
            return json_message_response('Unexpected fields: ' . implode(', ', $unexpected), 422);
        }

        $validator = Validator::make($request->only(self::ACCEPTED_FIELDS), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return json_message_response($validator->errors()->first(), 422);
        }

        $user->latitude = (string) $request->input('latitude');
        $user->longitude = (string) $request->input('longitude');
        $user->last_location_update_at = now();
        $user->save();

        return json_custom_response(['location_updated' => true]);
    }
}
PHPEOF
echo "8326fb8c17cb161362606cd56778a97fb1694b46bd2de49f7d5116cec57aea70  $CTRL" | sha256sum -c - || { rm -f "$CTRL"; fail "controller checksum mismatch (paste altered): controller removed"; }
php -l "$CTRL" || { rm -f "$CTRL"; fail "controller syntax error: controller removed"; }

echo "=== PATCH ROUTE"
cat > /tmp/p3e_patch.php <<'PHP'
<?php
$f = 'routes/api.php';
$s = file_get_contents($f);
$anchor = "Route::post('driver-availability', [API\\DriverAvailabilityController::class, 'update']);";
if (substr_count($s, $anchor) !== 1) { fwrite(STDERR, "anchor count != 1\n"); exit(1); }
if (strpos($s, 'driver-location') !== false) { fwrite(STDERR, "already present\n"); exit(1); }
if (!preg_match('/^([ \t]*)' . preg_quote($anchor, '/') . '(\r?\n)/m', $s, $m)) { fwrite(STDERR, "anchor line not matched\n"); exit(1); }
$line = $m[1] . "Route::post('driver-location', [API\\DriverLocationController::class, 'update']);" . $m[2];
$s = str_replace($anchor . $m[2], $anchor . $m[2] . $line, $s);
file_put_contents($f, $s);
echo "PATCHED\n";
PHP
php /tmp/p3e_patch.php || { rm -f "$CTRL"; fail "route patch failed: controller removed, routes untouched"; }
rm -f /tmp/p3e_patch.php
php -l routes/api.php || { cp -p "$B/api.php" routes/api.php; rm -f "$CTRL"; fail "routes syntax error: restored backup, controller removed"; }
echo "--- diff vs backup"
diff -u "$B/api.php" routes/api.php
CHANGED=$(diff "$B/api.php" routes/api.php | grep -c '^[<>]')
ADDED=$(diff "$B/api.php" routes/api.php | grep -c "^> .*Route::post('driver-location', \[API.DriverLocationController::class, 'update'\]);")
if [ "$CHANGED" != "1" ] || [ "$ADDED" != "1" ]; then cp -p "$B/api.php" routes/api.php; rm -f "$CTRL"; fail "unexpected diff: restored backup, controller removed"; fi
echo "diff OK: exactly 1 added line"

echo "=== VERIFY ROUTES"
php artisan route:list --path=driver-location -v
php artisan route:list --path=driver-availability
php artisan route:list --path=update-user-status

echo "=== SMOKE (unauthenticated, non-mutating)"
curl -s -o /dev/null -w "POST driver-location no auth: %{http_code}\n" -X POST -H "Accept: application/json" https://hub.veloxi.fr/api/driver-location
curl -s -o /dev/null -w "POST driver-location no auth + id payload: %{http_code}\n" -X POST -H "Accept: application/json" -H "Content-Type: application/json" -d '{"id":9,"latitude":0,"longitude":0}' https://hub.veloxi.fr/api/driver-location
curl -s -o /dev/null -w "POST driver-availability no auth: %{http_code}\n" -X POST -H "Accept: application/json" https://hub.veloxi.fr/api/driver-availability

echo "=== LOGS / NO REGRESSION"
LOG=$(ls -t storage/logs/*.log 2>/dev/null | head -1); echo "latest log: $LOG"
[ -n "$LOG" ] && tail -n 30 "$LOG" | grep -n "ERROR\|Exception\|DriverLocation" || echo "no error/exception in last 30 log lines"
sha256sum -c /tmp/p3e_hashes_before.txt && rm -f /tmp/p3e_hashes_before.txt
[ -e app/Services/AutoAssignEngineV2.php ] && echo "WARNING: AutoAssignEngineV2.php present" || echo "AutoAssignEngineV2: not deployed"
echo "No migration, no cache command, no queue, no DB write were executed by this script."
echo
echo "=== DONE. Backup: $B"
echo "ROLLBACK if ever needed:  cd $APP && cp -p $B/api.php routes/api.php && rm -f $CTRL"
)
