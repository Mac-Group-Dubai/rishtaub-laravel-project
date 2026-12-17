<?php

use Illuminate\Support\Facades\Route;

// Route::view is safe for "php artisan route:cache" (a Closure here would not be)
Route::view('/', 'welcome');
