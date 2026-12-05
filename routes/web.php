<?php

use App\Http\Controllers\Admin\CitySearchController;
use App\Http\Controllers\Admin\EventCreateController;
use App\Http\Controllers\Admin\EventsExportController;
use App\Http\Controllers\Admin\ProfileUpdateController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

Route::post('/admin/event-create', EventCreateController::class)
    ->middleware('moonshine')
    ->name('admin.event-create');

Route::get('/admin/event-create/cities', CitySearchController::class)
    ->middleware('moonshine')
    ->name('admin.event-create.cities');

// тот же поиск городов для фильтра списка заявок
Route::get('/admin/cities/search', CitySearchController::class)
    ->middleware('moonshine')
    ->name('admin.cities.search');

Route::get('/admin/events/export', EventsExportController::class)
    ->middleware('moonshine')
    ->name('admin.events.export');

Route::post('/admin/profile-update', ProfileUpdateController::class)
    ->middleware('moonshine')
    ->name('admin.profile-update');
