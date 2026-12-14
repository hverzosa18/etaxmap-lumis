<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** The optional outside map layers this server is set up with (config/map.php, plan Day 48). */
class MapSourceController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $sources = [];
        foreach (['satellite', 'roads'] as $key) {
            $url = config("map.{$key}.url");
            $sources[$key] = is_string($url) && $url !== '' ? [
                'url' => $url,
                'attribution' => (string) config("map.{$key}.attribution"),
                'max_zoom' => (int) config("map.{$key}.max_zoom"),
            ] : null;
        }

        return response()->json(['data' => $sources]);
    }
}
