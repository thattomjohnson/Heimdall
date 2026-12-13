<?php

use App\Application;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\AppearanceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ItemRestController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WidgetController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\DiagnosticsController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

if (config('app.url') !== 'http://localhost') {
    URL::forceRootUrl(config('app.url'));
}

Route::get('/userselect/{user}', [LoginController::class, 'setUser'])->name('user.set');
Route::get('/userselect', [UserController::class, 'selectUser'])->name('user.select');
Route::get('/autologin/{uuid}', [LoginController::class, 'autologin'])->name('user.autologin');

Route::get('/', [ItemController::class,'dash'])->name('dash');
Route::get('/glass', [ItemController::class,'glass'])->name('dash.glass');
Route::get('/classic', [ItemController::class,'classic'])->name('dash.classic');
Route::put('/widgets', [WidgetController::class,'update'])->name('widgets.update');
Route::get('/widgets/data', [WidgetController::class,'data'])->name('widgets.data');
Route::get('/status', StatusController::class)->name('status.data');
Route::post('/appearance', [AppearanceController::class,'update'])->name('appearance.update');
Route::get('check_app_list', [ItemController::class,'checkAppList'])->name('applist');

Route::get('single/{appid}', function ($appid) {
    return json_encode(Application::single($appid));
})->name('single');

/**
 * Tag Routes
 */
// heimdall-gusgato 0.10.0: adding and changing tags is for admins and works on the library.
Route::resource('tags', TagController::class)->except(['show'])->middleware('manage-apps');

Route::name('tags.')->prefix('tag')->group(function () {
    Route::get('/{slug}', [TagController::class, 'show'])->name('show');
    Route::get('/add/{tag}/{item}', [TagController::class, 'add'])->name('add')->middleware('manage-apps');
    Route::get('/restore/{id}', [TagController::class, 'restore'])->name('restore')->middleware('manage-apps');
});


/**
 * Item Routes
 */
Route::middleware(['throttle:10,1'])->group(function () {
    Route::get('/items/websitelookup/{url}', [ItemController::class, 'websitelookup'])->name('lookup');
});

// heimdall-gusgato 0.10.0: adding and changing apps is for admins and works on the library.
// Pinning and ordering stay with each user and act on their own copies.
Route::resource('items', ItemController::class)->except(['show'])->middleware('manage-apps');

Route::name('items.')->prefix('items')->group(function () {
    Route::get('/pin/{id}', [ItemController::class, 'pin'])->name('pin');
    Route::get('/restore/{id}', [ItemController::class, 'restore'])->name('restore')->middleware('manage-apps');
    Route::get('/unpin/{id}', [ItemController::class, 'unpin'])->name('unpin');
    Route::get('/pintoggle/{id}/{ajax?}/{tag?}', [ItemController::class, 'pinToggle'])->name('pintoggle');
});

Route::post('order', [ItemController::class,'setOrder'])->name('items.order');
Route::post('appload', [ItemController::class,'appload'])->name('appload')->middleware('manage-apps');
Route::post('test_config', [ItemController::class,'testConfig'])->name('test_config')->middleware('manage-apps');
Route::get('get_stats/{id}', [ItemController::class,'getStats'])->name('get_stats');

Route::get('/search', [SearchController::class,'index'])->name('search');
Route::get('/search/items', [SearchController::class,'items'])->name('search.items');
Route::get('/search/autocomplete', [SearchController::class,'autocomplete'])->name('search.autocomplete');

Route::get('view/{name_view}', function ($name_view) {
    return view('SupportedApps::'.$name_view)->render();
});

Route::get('titlecolour', function (Request $request) {
    $color = $request->input('color');
    if ($color) {
        return title_color($color);
    }
    return '';
})->name('titlecolour');

Route::resource('users', UserController::class);

/**
 * Settings.
 */
Route::name('settings.')->prefix('settings')->group(function () {
    Route::get('/', [SettingsController::class,'index'])->name('index');
    Route::get('diagnostics', DiagnosticsController::class)->name('diagnostics');
    // heimdall-gusgato 0.10.0: who gets which app.
    Route::get('applications', [LibraryController::class, 'index'])->name('applications')->middleware('manage-apps');
    Route::post('applications', [LibraryController::class, 'update'])->middleware('manage-apps');
    Route::get('edit/{id}', [SettingsController::class,'edit'])->name('edit');
    Route::get('clear/{id}', [SettingsController::class,'clear'])->name('clear');
    Route::patch('edit/{id}', [SettingsController::class,'update']);
});

Auth::routes(['register' => false]);

Route::get('/home', [HomeController::class,'index'])->name('home');

Route::get('api/item', [ItemRestController::class, 'index'])->name('item.index');
// Importing adds apps, so it is for admins (into the library, given to the importer).
Route::post('api/item', [ItemRestController::class, 'store'])->name('item.store')->middleware('manage-apps');
Route::get('import', ImportController::class)->name('items.import')->middleware('manage-apps');

Route::get('/health', HealthController::class)->name('health');
