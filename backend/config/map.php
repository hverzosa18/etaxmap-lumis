<?php

/*
 * Optional map layers from outside tile services (plan Day 48). Each needs a licence that allows
 * government use, so none is set by default: a layer with no URL is shown as not set up.
 * URLs use {z}/{x}/{y} (XYZ tiles), e.g. https://tiles.example.com/{z}/{x}/{y}.png.
 */
return [
    'satellite' => [
        'url' => env('MAP_SATELLITE_URL'),
        'attribution' => env('MAP_SATELLITE_ATTRIBUTION', ''),
        'max_zoom' => (int) env('MAP_SATELLITE_MAX_ZOOM', 19),
    ],
    // A transparent overlay of roads and road names drawn over the parcels.
    'roads' => [
        'url' => env('MAP_ROADS_URL'),
        'attribution' => env('MAP_ROADS_ATTRIBUTION', ''),
        'max_zoom' => (int) env('MAP_ROADS_MAX_ZOOM', 19),
    ],
];
