<?php

namespace App\Http\Controllers;

use App\Services\PrometheusMetricsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Prometheus scrape endpoint. There is no user session here: Prometheus
 * sends METRICS_TOKEN as a bearer token. Without a configured token the
 * endpoint does not exist.
 */
class MetricsController extends Controller
{
    public function __invoke(Request $request, PrometheusMetricsService $metrics): Response
    {
        $token = (string) config('services.metrics.token', '');
        abort_if($token === '', 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 403);

        return response($metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
