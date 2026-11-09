<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WhatsAppAnalyticsController extends Controller
{
    public function __invoke(Request $request): InertiaResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $todayStart = now('Asia/Kuala_Lumpur')->startOfDay()->utc();
        $today = DB::table('TravelConversation as conversation')
            ->join('WhatsAppNumberMapping as mapping', function ($join): void {
                $join->on('mapping.id', '=', 'conversation.mappingId')->on('mapping.accountBookId', '=', 'conversation.accountBookId');
            })
            ->leftJoin('User as staff', 'staff.id', '=', 'conversation.assignedToUserId')
            ->where('conversation.accountBookId', $companyId)->where('mapping.accountBookId', $companyId)
            ->where('conversation.firstInboundAt', '>=', $todayStart)
            ->get(['conversation.id', 'conversation.firstInboundAt', 'conversation.firstStaffResponseAt',
                'mapping.displayPhoneNumber', 'mapping.targetPackageName', 'staff.name as staffName']);
        $responseMinutes = $today->filter(fn ($row) => $row->firstStaffResponseAt)
            ->map(fn ($row) => max(0, Carbon::parse($row->firstInboundAt)->diffInMinutes(Carbon::parse($row->firstStaffResponseAt), false)));
        $unattended = DB::table('TravelConversation')->where('accountBookId', $companyId)
            ->where('status', 'OPEN')->whereNull('firstStaffResponseAt')
            ->where('lastInboundAt', '<=', now()->subMinutes(15))->count();
        $group = function (string $column, string $label) use ($today): array {
            return $today->groupBy(fn ($row) => $row->{$column} ?: 'Unassigned')->map(fn ($rows, $key) => [
                $label => $key, 'leads' => $rows->count(),
                'responded' => $rows->filter(fn ($row) => $row->firstStaffResponseAt)->count(),
            ])->values()->all();
        };
        $recent = DB::table('TravelCommunicationLog as log')
            ->join('TravelConversation as conversation', function ($join): void {
                $join->on('conversation.id', '=', 'log.conversationId')->on('conversation.accountBookId', '=', 'log.accountBookId');
            })
            ->join('WhatsAppNumberMapping as mapping', function ($join): void {
                $join->on('mapping.id', '=', 'conversation.mappingId')->on('mapping.accountBookId', '=', 'conversation.accountBookId');
            })
            ->leftJoin('User as staff', 'staff.id', '=', 'conversation.assignedToUserId')
            ->where('log.accountBookId', $companyId)->where('conversation.accountBookId', $companyId)
            ->orderByDesc('log.createdAt')->limit(100)
            ->get(['log.id', 'log.conversationId', 'log.senderType', 'log.body', 'log.status', 'log.createdAt',
                'conversation.customerName', 'conversation.customerPhone', 'mapping.displayPhoneNumber',
                'staff.name as staffName']);

        return Inertia::render('Travel/WhatsAppAnalytics', [
            'metrics' => ['totalInboundToday' => $today->count(),
                'averageResponseMinutes' => $responseMinutes->isEmpty() ? null : round($responseMinutes->average(), 1),
                'unattended' => $unattended],
            'byLine' => $group('displayPhoneNumber', 'name'),
            'byStaff' => $group('staffName', 'name'),
            'byCampaign' => $group('targetPackageName', 'name'),
            'recent' => $recent,
        ]);
    }
}
