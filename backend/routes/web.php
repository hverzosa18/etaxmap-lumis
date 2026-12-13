<?php

use Illuminate\Support\Facades\Route;

// The user interface is the Vue app in /frontend. This backend only serves the API.
Route::get('/', fn () => redirect()->away(config('app.frontend_url')));
