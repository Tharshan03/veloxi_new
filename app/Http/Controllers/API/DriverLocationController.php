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
