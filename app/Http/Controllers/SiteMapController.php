<?php

namespace App\Http\Controllers;

use App\Services\SiteMapService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

final class SiteMapController extends Controller
{
    public function index(SiteMapService $map): View
    {
        $data = $map->points();

        return view('infrastruktur.site-map.index', [
            'pageTitle' => 'Site Map',
            'totals' => $data['totals'],
            'withoutCoordinates' => $data['without_coordinates'],
            'pointCount' => count($data['points']),
        ]);
    }

    public function data(SiteMapService $map): JsonResponse
    {
        return response()->json(['points' => $map->points()['points']])
            ->header('Cache-Control', 'private, no-store');
    }
}
