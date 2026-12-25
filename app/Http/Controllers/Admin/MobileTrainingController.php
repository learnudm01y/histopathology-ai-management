<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\MobileTrainingMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

/** Mobile Training: watching the phone model being trained. Read-only. */
class MobileTrainingController extends Controller
{
    public function index(MobileTrainingMonitor $monitor): View
    {
        return view('admin.mobile-training', ['page' => $monitor->page(), 'datasets' => $monitor->datasets()]);
    }

    public function status(MobileTrainingMonitor $monitor): JsonResponse
    {
        return response()->json($monitor->page());
    }
}
