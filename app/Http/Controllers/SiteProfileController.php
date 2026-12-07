<?php

namespace App\Http\Controllers;

use App\Services\SiteProfileService;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SiteProfileController extends Controller
{
    /** Site 360°: search a Site ID and show every module's data for it. */
    public function index(Request $request, SiteProfileService $profiles): View
    {
        $validated = $request->validate(['site' => ['nullable', 'string', 'max:100']]);
        $siteId = SiteProfileService::normalize((string) ($validated['site'] ?? ''));

        return view('data-potensi.site-360.index', [
            'pageTitle' => 'Site 360°',
            'siteId' => $siteId,
            'profile' => $siteId === '' ? null : $profiles->profile($siteId),
        ]);
    }
}
