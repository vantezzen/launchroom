<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Two routes with one name: `php artisan route:cache` refuses this app.
Route::get('/about', fn () => 'about')->name('about');
Route::get('/about-us', fn () => 'about us')->name('about');
