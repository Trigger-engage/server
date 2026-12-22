<?php

namespace TriggerEngage\Server\Http\Controllers\Web;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use TriggerEngage\Server\Http\Controllers\Controller;
use TriggerEngage\Server\Services\PushOpenReport;

class PushOpenReportController extends Controller
{
    public function __invoke(Request $request, PushOpenReport $report): Response
    {
        $workspace = $request->attributes->get('workspace');

        return Inertia::render('PushOpens', [
            'workspace' => $workspace->only('id', 'public_id', 'name', 'timezone'),
            ...$report->report($workspace, $request->integer('days')),
            'ranges' => PushOpenReport::RANGES,
        ]);
    }
}
