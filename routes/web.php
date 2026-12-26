<?php

use App\Http\Controllers\Admin\CitySearchController;
use App\Http\Controllers\Admin\EventCreateController;
use App\Http\Controllers\Admin\EventsExportController;
use App\Http\Controllers\Admin\EventWizardController;
use App\Http\Controllers\Admin\PhotoProxyController;
use App\Http\Controllers\Admin\ProfilePasswordController;
use App\Http\Controllers\Admin\ProfileUpdateController;
use App\Http\Controllers\Admin\VenueFavoriteController;
use Illuminate\Support\Facades\Route;
use MoonShine\Laravel\Http\Middleware\Authenticate as MoonShineAuthenticate;

Route::get('/', function () {
    return redirect('/admin');
});

Route::post('/admin/event-create', EventCreateController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.event-create');

Route::get('/admin/event-create/cities', CitySearchController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.event-create.cities');

// шаги мастера создания заявки (площадка/зал/питание/доп. услуги)
Route::post('/admin/event-wizard/supplier', [EventWizardController::class, 'selectSupplier'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.supplier');
Route::post('/admin/event-wizard/request', [EventWizardController::class, 'requestSupplier'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.request');
Route::post('/admin/event-wizard/hall', [EventWizardController::class, 'addHall'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.hall');
Route::post('/admin/event-wizard/meal', [EventWizardController::class, 'addMeal'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.meal');
Route::post('/admin/event-wizard/extra', [EventWizardController::class, 'addExtra'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.extra');
Route::post('/admin/event-wizard/amenity-delete', [EventWizardController::class, 'deleteAmenity'])
    ->middleware(['moonshine', MoonShineAuthenticate::class])->name('admin.event-wizard.amenity-delete');

// тот же поиск городов для фильтра списка заявок
Route::get('/admin/cities/search', CitySearchController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.cities.search');

Route::get('/admin/events/export', EventsExportController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.events.export');

Route::post('/admin/profile-update', ProfileUpdateController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.profile-update');

Route::post('/admin/profile-password', ProfilePasswordController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.profile-password');

// прокси фото платформы (см. PhotoProxyController)
Route::get('/admin/photos/{uuid}', PhotoProxyController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->where('uuid', '[A-Za-z0-9-]{10,64}')
    ->name('admin.photos');

// избранное площадок (см. VenueFavoriteController)
Route::post('/admin/venues/favorite', VenueFavoriteController::class)
    ->middleware(['moonshine', MoonShineAuthenticate::class])
    ->name('admin.venues.favorite');
