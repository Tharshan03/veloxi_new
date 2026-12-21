<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\AutoAssignV2DriverProposal;
use Illuminate\Http\Request;

/**
 * Auto-Assign V2 — Phase 3N-D: READ-ONLY proposal of the authenticated Driver
 * (GET /api/driver-proposal/{order}). The Driver is always $request->user(): no identity is ever
 * read from the body or the query string. Nothing is written.
 */
class DriverProposalController extends Controller
{
    public function show(Request $request, int $order)
    {
        $user = $request->user();

        if ($user->user_type !== 'delivery_man' || (int) $user->status !== 1) {
            return json_message_response(__('message.permission_denied_for_account'), 403);
        }

        return json_custom_response(app(AutoAssignV2DriverProposal::class)->forDriver($order, $user));
    }
}
