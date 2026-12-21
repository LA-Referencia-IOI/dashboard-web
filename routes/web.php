<?php
use App\Http\Controllers\SiteController;
use App\Http\Controllers\Dashboard\HomeController;
use App\Http\Controllers\Dashboard\UserController;
use App\Http\Controllers\Dashboard\AccountController;
use App\Http\Controllers\Dashboard\BlockchainController;
use App\Http\Controllers\Dashboard\InstitutionController;
use App\Http\Controllers\Dashboard\AuthorityController;
use App\Http\Controllers\Dashboard\ImageController;
use App\Http\Controllers\Dashboard\ArkController;
use App\Http\Controllers\Dashboard\SettingController;
use App\Http\Controllers\Dashboard\TestController;
use App\Http\Controllers\Dashboard\NaanController;
use App\Http\Controllers\Dashboard\ServerResourceController;
use App\Http\Controllers\Dashboard\WorkerController;
use Illuminate\Support\Facades\Auth;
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

Route::group(['middleware' => ['https.protocol']], function () {
    Route::redirect('/', '/login')->name('site.index');
    Route::get('/documentation', [SiteController::class, 'documentation'])->name('site.documentation');

    Route::group(['middleware' => ['auth'], 'namespace' => 'Dashboard', 'prefix' => 'dashboard'], function () {
        Route::get('/', [HomeController::class, 'index'])->name('home.index');

        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('user/create', [UserController::class, 'create'])->name('users.create');
        Route::get('user/edit/{user}', [UserController::class, 'edit'])->name('users.edit');
        Route::post('user/create', [UserController::class, 'store'])->name('users.store');
        Route::put('user/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('user/destroy/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        // ── Authorities ────────────────────────────────────────────────
        Route::get('authorities', [AuthorityController::class, 'index'])->name('authorities.index');
        Route::get('authority/create', [AuthorityController::class, 'create'])->name('authorities.create');
        Route::post('authority/create', [AuthorityController::class, 'store'])->name('authorities.store');
        Route::get('authority/{authority}/edit', [AuthorityController::class, 'edit'])->name('authorities.edit');
        Route::put('authority/{authority}', [AuthorityController::class, 'update'])->name('authorities.update');
        Route::post('authority/{authority}/deactivate', [AuthorityController::class, 'deactivate'])->name('authorities.deactivate');
        Route::get('authority/{authority}/pids', [AuthorityController::class, 'pids'])->name('authorities.pids');
        Route::post('authority/{authority}/transfer-pids', [AuthorityController::class, 'transferPids'])->name('authorities.transferPids');
        Route::post('authority/{authority}/register', [AuthorityController::class, 'registerAuthority'])->name('authorities.register');
        Route::put('authority/{authority}/client-key', [AuthorityController::class, 'saveClientKey'])->name('authorities.clientKey');
        Route::get('authority/{authority}/api-data', [AuthorityController::class, 'apiData'])->name('authorities.apiData');
        Route::post('authority/{authority}/fund', [AuthorityController::class, 'fund'])->name('authorities.fund');
        Route::post('authority/{authority}/authorize-naan', [AuthorityController::class, 'authorizeNaan'])->name('authorities.authorizeNaan');
        Route::get('authority/{authority}/add-naans', [AuthorityController::class, 'addNaans'])->name('authorities.addNaans');
        Route::post('authority/{authority}/sync-naans', [AuthorityController::class, 'syncNaans'])->name('authorities.syncNaans');
        Route::get('authority/{authority}/balance-history', [AuthorityController::class, 'balanceHistoryData'])->name('authorities.balanceHistoryData');
        Route::get('authority/{authority}', [AuthorityController::class, 'show'])->name('authorities.show');

        // ── Institutions (create only via Authority show page) ─────────
        Route::get('institutions', [InstitutionController::class, 'index'])->name('institutions.index');
        Route::get('institution/create', [InstitutionController::class, 'create'])->name('institutions.create');
        Route::post('institution/create', [InstitutionController::class, 'store'])->name('institutions.store');
        Route::get('institution/edit/{institution}', [InstitutionController::class, 'edit'])->name('institutions.edit');
        Route::put('institution/{institution}', [InstitutionController::class, 'update'])->name('institutions.update');
        Route::delete('institution/destroy/{institution}', [InstitutionController::class, 'destroy'])->name('institutions.destroy');

        // ── NAANs ───────────────────────────────────────────────────────
        Route::get('naans', [NaanController::class, 'index'])->name('naans.index');
        Route::get('naan/create', [NaanController::class, 'create'])->name('naans.create');
        Route::post('naans', [NaanController::class, 'store'])->name('naans.store');
        Route::get('naan/{naan}/edit', [NaanController::class, 'edit'])->name('naans.edit');
        Route::put('naan/{naan}', [NaanController::class, 'update'])->name('naans.update');
        Route::delete('naan/destroy/{naan}', [NaanController::class, 'destroy'])->name('naans.destroy');

        // ── ARKs ───────────────────────────────────────────────────────
        Route::get('arks', [ArkController::class, 'index'])->name('institutions.index-ark');
        Route::get('arks/api/recent', [ArkController::class, 'recentApiData'])->name('arks.api.recent');
        Route::get('arks/api/count', [ArkController::class, 'countApiData'])->name('arks.api.count');
        Route::get('arks/api/metadata', [ArkController::class, 'metadataApiData'])->name('arks.api.metadata');
        Route::get('ark/create-ark/', [ArkController::class, 'create'])->name('institutions.create-ark');
        Route::get('ark/create-ark/{institution}', [ArkController::class, 'create'])->name('institutions.create-ark-institution');
        Route::post('ark/create-ark', [ArkController::class, 'store'])->name('institutions.store-ark');
        Route::get('ark/edit/{ark}', [ArkController::class, 'edit'])->name('institutions.edit-ark');
        Route::put('ark/update/{ark}', [ArkController::class, 'update'])->name('institutions.update-ark');
        Route::delete('ark/destroy/{ark}', [ArkController::class, 'destroy'])->name('institutions.destroy-ark');
        Route::get('ark/txt', [ArkController::class, 'exportTxt'])->name('institutions.export-ark-txt');
        Route::get('/ark/{id}/json', [ArkController::class, 'downloadJson'])->name('institutions.ark-json');
        Route::get('/ark/json/all', [ArkController::class, 'downloadAll'])->name('institutions.ark-json-all');

        // ── Accounts ───────────────────────────────────────────────────
        Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('account/create/{institution?}', [AccountController::class, 'create'])->name('accounts.create');
        Route::get('account/edit/{account}', [AccountController::class, 'edit'])->name('accounts.edit');
        Route::post('account/create', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('account/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::delete('account/destroy/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('account/wallet/{account}', [AccountController::class, 'createWallet'])->name('accounts.account-create');
        Route::get('account/card-profile/{account}', [AccountController::class, 'cardProfile'])->name('accounts.card_profile');
        Route::post('account/manager', [AccountController::class, 'accountManager'])->name('accounts.manager');
        Route::get('account/transfer-funds', [AccountController::class, 'transferFunds'])->name('accounts.transfer_funds');
        Route::get('account/balance/{account}', [AccountController::class, 'getBalance'])->name('accounts.get_balance');

        // ── Blockchains ────────────────────────────────────────────────
        Route::get('blockchains', [BlockchainController::class, 'index'])->name('blockchains.index');
        Route::get('blockchains/master-wallet-data', [BlockchainController::class, 'masterWalletData'])->name('blockchains.masterWalletData');
        Route::get('blockchain/create', [BlockchainController::class, 'create'])->name('blockchains.create');
        Route::get('blockchain/edit/{blockchain}', [BlockchainController::class, 'edit'])->name('blockchains.edit');
        Route::post('blockchain/create', [BlockchainController::class, 'store'])->name('blockchains.store');
        Route::put('blockchain/{blockchain}', [BlockchainController::class, 'update'])->name('blockchains.update');
        Route::delete('blockchain/destroy/{blockchain}', [BlockchainController::class, 'destroy'])->name('blockchains.destroy');
        Route::get('blockchain/logs', [BlockchainController::class, 'showLogs'])->name('blockchains.log');
        Route::get('blockchain/backup-blockchain', [BlockchainController::class, 'backup'])->name('blockchains.backup_blockchain');
        Route::get('blockchain/logs/fetch', [BlockchainController::class, 'fetchLogs'])->name('blockchain.logs_fetch');

        // ── Settings ───────────────────────────────────────────────────
        Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
        Route::put('settings/{user}', [SettingController::class, 'update'])->name('settings.update');
        Route::post('settings/change-menu', [SettingController::class, 'changeMenu'])->name('settings.changeMenu');

        // ── Server Resources ───────────────────────────────────────────
        Route::get('server-resources', [ServerResourceController::class, 'index'])->name('server-resources.index');
        Route::get('server-resources/api-data', [ServerResourceController::class, 'apiData'])->name('server-resources.apiData');

        // ── Workers ────────────────────────────────────────────────────
        Route::get('workers', [WorkerController::class, 'index'])->name('workers.index');
        Route::get('workers/api-data', [WorkerController::class, 'apiData'])->name('workers.apiData');
        Route::get('workers/errors', [WorkerController::class, 'errorsPage'])->name('workers.errors');
        Route::get('workers/errors/api-data', [WorkerController::class, 'errors'])->name('workers.errors.apiData');

        Route::put('image/{id}/upload', [ImageController::class, 'upload'])->name('image.upload');
        Route::delete('image/destroy/{file}', [ImageController::class, 'destroy'])->name('image.destroy');

        Route::get('tests', [TestController::class, 'index'])->name('tests.index');
        Route::post('tests/run', [TestController::class, 'run'])->name('tests.run');
        Route::get('tests/download', [TestController::class, 'download'])->name('tests.download');
        Route::get('tests/api-health', [TestController::class, 'apiHealth'])->name('tests.api_health');
        Route::post('tests/api-health/check', [TestController::class, 'checkApis'])->name('tests.check_apis');
        Route::post('tests/api-health/update-url', [TestController::class, 'updateApiUrl'])->name('tests.update_api_url');

    });

    // Account provisioning stays in the authenticated user-management flow.
    Auth::routes(['register' => false]);
});
