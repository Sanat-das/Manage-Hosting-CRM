<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BusinessSummaryReport;
use App\Support\Notifications\NotificationMatrix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ReportPreviewController extends Controller
{
    public function index(Request $request): View
    {
        $days = (int) $request->query('days', 1);

        $user = Auth::user();
        $showFinancials = $user === null || NotificationMatrix::audienceFor($user) !== 'support';

        $html = (new BusinessSummaryReport($days))->toHtml($showFinancials);

        return view('admin.reports.preview', compact('html'));
    }
}
