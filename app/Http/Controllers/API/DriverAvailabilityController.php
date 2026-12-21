<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\AutoAssignV2Runtime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Auto-Assign V2 — Phase 2: Driver voluntary availability.
 *
 * The Driver is always the authenticated user: no user id is ever read from the request.
 * Only users.is_available is touched (explicit assignment, not mass-assignable).
 * No order, no users.status, no GPS change.
 * Phase 3L: a real OFF -> ON transition wakes the Auto-Assign V2 searches of the Driver's city
 * (best effort: a V2 failure never changes this endpoint's response).
 */
class DriverAvailabilityController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();

        if ($user->user_type !== 'delivery_man') {
            return json_message_response(__('message.permission_denied_for_account'), 403);
        }

        return json_custom_response(['is_available' => (bool) $user->is_available]);
    }

    public function update(Request $request)
    {
        $user = $request->user();

        if ($user->user_type !== 'delivery_man') {
            return json_message_response(__('message.permission_denied_for_account'), 403);
        }

        $validator = Validator::make($request->only('is_available'), [
            'is_available' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return json_message_response($validator->errors()->first(), 422);
        }

        $is_available = filter_var($request->input('is_available'), FILTER_VALIDATE_BOOLEAN);

        // An inactive account (users.status != 1) cannot declare itself available; going offline is always allowed.
        if ($is_available && (int) $user->status !== 1) {
            return json_message_response(__('message.permission_denied_for_account'), 403);
        }

        $wasAvailable = $user->is_available === true;

        $user->is_available = $is_available;
        $user->save();

        if ($is_available && !$wasAvailable) {
            try {
                app(AutoAssignV2Runtime::class)->onDriverBecameAvailable($user);
            } catch (Throwable $e) {
                Log::warning('Auto-Assign V2 wake on availability failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return json_custom_response(['is_available' => (bool) $user->fresh()->is_available]);
    }
}
