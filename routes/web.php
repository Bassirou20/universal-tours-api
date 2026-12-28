<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// L'API n'a pas de page : on renvoie vers le site, sans dire quels outils la font tourner
Route::get('/', fn () => redirect()->away((string) config('app.frontend_url')))->withoutMiddleware('web');
