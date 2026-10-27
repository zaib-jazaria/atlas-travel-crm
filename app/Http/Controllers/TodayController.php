<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

final class TodayController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Today', [
            'today' => ['assistantEnabled' => (bool) config('assistant.enabled')],
        ]);
    }
}
