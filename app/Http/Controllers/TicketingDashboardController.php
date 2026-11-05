<?php

namespace App\Http\Controllers;

use App\Services\Travel\TicketingDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketingDashboardController extends Controller
{
    public function records(Request $request, string $type, TicketingDashboardService $dashboard): JsonResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['CLERK', 'TICKETING'], true), 403);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($dashboard->records($request, $type))->header('Cache-Control', 'private, no-store');
    }
}
