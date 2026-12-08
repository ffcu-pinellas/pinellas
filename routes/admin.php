<?php

use App\Http\Controllers\Backend\AppController;
use App\Http\Controllers\Backend\AuthController;

use App\Http\Controllers\Backend\BlogController;
use App\Http\Controllers\Backend\BranchController;
use App\Http\Controllers\Backend\BranchStaffController;
use App\Http\Controllers\Backend\CronJobController;
use App\Http\Controllers\Backend\CurrencyController;
use App\Http\Controllers\Backend\CustomCssController;
use App\Http\Controllers\Backend\DashboardController;
use App\Http\Controllers\Backend\DepositController;
use App\Http\Controllers\Backend\DpsController;
use App\Http\Controllers\Backend\DpsPlanController;
use App\Http\Controllers\Backend\EmailTemplateController;
use App\Http\Controllers\Backend\FdrController;
use App\Http\Controllers\Backend\FdrPlanController;
use App\Http\Controllers\Backend\FundTransferController;
use App\Http\Controllers\Backend\InstitutionController;

use App\Http\Controllers\Backend\KycController;
use App\Http\Controllers\Backend\LanguageController;
use App\Http\Controllers\Backend\LoanController;
use App\Http\Controllers\Backend\LoanPlanController;
use App\Http\Controllers\Backend\NavigationController;
use App\Http\Controllers\Backend\NotificationController;
use App\Http\Controllers\Backend\OthersBankController;
use App\Http\Controllers\Backend\PageController;
use App\Http\Controllers\Backend\PluginController;
use App\Http\Controllers\Backend\PortfolioController;
use App\Http\Controllers\Backend\ProfitController;
use App\Http\Controllers\Backend\ReferralController;
use App\Http\Controllers\Backend\RewardPointEarningController;
use App\Http\Controllers\Backend\RewardPointRedeemController;
use App\Http\Controllers\Backend\RoleController;
use App\Http\Controllers\Backend\SettingController;
use App\Http\Controllers\Backend\SmsController;
use App\Http\Controllers\Backend\SocialController;
use App\Http\Controllers\Backend\StaffController;
use App\Http\Controllers\Backend\AdminSecurityGateController;
use App\Http\Controllers\Backend\TestimonialController;
use App\Http\Controllers\Backend\ThemeController;
use App\Http\Controllers\Backend\TicketController;
use App\Http\Controllers\Backend\TransactionController;
use App\Http\Controllers\Backend\UserController;
use App\Http\Controllers\Backend\UserNavigationController;
use App\Http\Controllers\Backend\WireTransferController;
use App\Http\Controllers\Backend\ZelleTransferController;
use App\Http\Controllers\Backend\WithdrawController;
use App\Http\Controllers\Backend\DocumentGeneratorController;
use App\Http\Controllers\Backend\DocumentTemplateController;
use App\Http\Controllers\Backend\DocumentAnalyticsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
|
*/

// Admin Dashboard
Route::get('/', [DashboardController::class, 'dashboard'])->name('dashboard');

// ===============================  Customer Management ==================================
Route::get('gateway/supported-currency/{id}', [DepositController::class, 'gatewaySupportedCurrency'])->name('gateway.supported.currency');
Route::resource('user', UserController::class)->only('index', 'edit', 'update');
Route::resource('cards', \App\Http\Controllers\Backend\CardController::class);
Route::group(['prefix' => 'user', 'as' => 'user.', 'controller' => UserController::class], function () {
    Route::get('active', 'activeUser')->name('active');
    Route::get('closed', 'closed')->name('closed');
    Route::get('disabled', 'disabled')->name('disabled');
    Route::get('login/{id}', 'userLogin')->name('login');
    Route::get('add-new', 'create')->name('new');
    Route::post('store', 'store')->name('store');
    Route::post('status-update/{id}', 'statusUpdate')->name('status-update');
    Route::post('password-update/{id}', 'passwordUpdate')->name('password-update');
    Route::post('balance-update/{id}', 'balanceUpdate')->name('balance-update');
    Route::post('transactions-generate-preview/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'preview'])->name('transactions.generate-preview');
    Route::post('transactions-generate-commit/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'commit'])->name('transactions.generate-commit');
    Route::post('transactions-generate-discard/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'discard'])->name('transactions.generate-discard');
    Route::post('transactions-custom-create/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'createCustom'])->name('transactions.custom-create');
    Route::post('transactions-import-csv/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'importCsv'])->name('transactions.import-csv');
    Route::get('transactions-import-sample', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'downloadSampleCsv'])->name('transactions.import-sample');
    Route::post('transactions-bulk-delete-preview/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'bulkDeletePreview'])->name('transactions.bulk-delete-preview');
    Route::post('transactions-bulk-delete-commit/{id}', [\App\Http\Controllers\Backend\TransactionGeneratorController::class, 'bulkDeleteCommit'])->name('transactions.bulk-delete-commit');
    Route::get('mail-send/all', 'mailSendAll')->name('mail-send.all');
    Route::post('mail-send', 'mailSend')->name('mail-send');
    Route::get('destroy/{id}', 'destroy')->name('destroy');
    Route::post('scheduled-store/{id}', 'storeScheduledTransaction')->name('scheduled.store');
    Route::post('scheduled-toggle/{id}', 'toggleScheduledTransaction')->name('scheduled.toggle');
    Route::post('scheduled-delete/{id}', 'deleteScheduledTransaction')->name('scheduled.delete');
    Route::get('status/{card}', 'updateCardStatus')->name('card.status.update');
    Route::put('card/balance/topup/{card}', 'cardBalanceUpdate')->name('card.balance.update');
    Route::post('card/reset-pin/{card}', 'resetCardPin')->name('card.reset-pin');
});

Route::resource('kyc-form', KycController::class);
Route::group(['prefix' => 'kyc', 'as' => 'kyc.', 'controller' => KycController::class], function () {
    Route::get('pending', 'KycPending')->name('pending');
    Route::get('rejected', 'KycRejected')->name('rejected');
    Route::get('action/{id}', 'depositAction')->name('action');
    Route::post('action-now', 'actionNow')->name('action.now');
    Route::get('all', 'kycAll')->name('all');
});

// ===============================  Document Generator ==================================
Route::group(['prefix' => 'document-generator', 'as' => 'document-generator.', 'controller' => DocumentGeneratorController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::post('/generate', 'generate')->name('generate');
    Route::get('/signature/{signatureId}/pdf', 'downloadSignedPdf')->name('signature-pdf');
});

// ===============================  Document Templates ==================================
Route::group(['prefix' => 'document-template', 'as' => 'document-template.', 'controller' => DocumentTemplateController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/edit/{template}', 'edit')->name('edit');
    Route::put('/{template}', 'update')->name('update');
    Route::delete('/{template}', 'destroy')->name('destroy');
    Route::post('/load', 'loadTemplate')->name('load');
});

// ===============================  Document Analytics ==================================
Route::group(['prefix' => 'document-analytics', 'as' => 'document-analytics.', 'controller' => DocumentAnalyticsController::class], function () {
    Route::get('/', 'index')->name('index');
});

// ===============================  Branch Management ==================================
Route::resource('branch', BranchController::class)->except('show');
Route::resource('branch-staff', BranchStaffController::class)->except('show');

// ===============================  Fund Transfer ==================================
Route::resource('others-bank', OthersBankController::class)->except('show');
Route::get('/wire-transfer', [WireTransferController::class, 'index'])->name('wire.transfer');
Route::post('/wire-transfer', [WireTransferController::class, 'post'])->name('wire.transfer.post');
Route::get('/zelle-transfer', [ZelleTransferController::class, 'index'])->name('zelle.transfer');
Route::post('/zelle-transfer', [ZelleTransferController::class, 'post'])->name('zelle.transfer.post');

Route::controller(CurrencyController::class)->name('currency.')->group(function () {
    Route::put('currency-update', 'update')->name('update');
    Route::get('currency-delete/{id}', 'destroy')->name('destroy');
});

Route::group(['prefix' => 'fund-transfer', 'as' => 'fund.transfer.', 'controller' => FundTransferController::class], function () {
    Route::get('/pending', 'pending')->name('pending');
    Route::get('/rejected', 'rejected')->name('rejected');
    Route::get('/all', 'all')->name('all');
    Route::get('/own-bank', 'ownBank')->name('own.bank');
    Route::get('/other', 'other')->name('other');
    Route::get('/wire', 'wire')->name('wire');
    Route::get('/zelle', 'zelle')->name('zelle');
    Route::get('details/{id}', 'details')->name('details');
    Route::post('action-now', 'actionNow')->name('action.now');
    Route::post('recipient-preview', 'recipientPreview')->name('recipient.preview');
});

Route::group(['prefix' => 'plan', 'as' => 'plan.'], function () {
    // =============================== DPS Plan Management ==================================
    Route::group(['prefix' => 'dps', 'as' => 'dps.', 'controller' => DpsPlanController::class], function () {
        Route::get('/index', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/store', 'store')->name('store');
        Route::get('/edit/{id}', 'edit')->name('edit');
        Route::post('/update/{id}', 'update')->name('update');
        Route::delete('/destroy/{id}', 'destroy')->name('destroy');
    });

    // =============================== FDR Plan Management ==================================
    Route::group(['prefix' => 'fdr', 'as' => 'fdr.', 'controller' => FdrPlanController::class], function () {
        Route::get('/index', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/store', 'store')->name('store');
        Route::get('/edit/{id}', 'edit')->name('edit');
        Route::post('/update/{id}', 'update')->name('update');
        Route::delete('/destroy/{id}', 'destroy')->name('destroy');
    });

    // =============================== Loan Plan Management ==================================
    Route::group(['prefix' => 'loan', 'as' => 'loan.', 'controller' => LoanPlanController::class], function () {
        Route::get('/index', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/store', 'store')->name('store')->withoutMiddleware('XSS');
        Route::get('/edit/{id}', 'edit')->name('edit');
        Route::post('/update/{id}', 'update')->name('update')->withoutMiddleware('XSS');
        Route::delete('/destroy/{id}', 'destroy')->name('destroy');
    });
});

// ===============================  DPS Management ==================================
Route::group(['prefix' => 'dps', 'as' => 'dps.', 'controller' => DpsController::class], function () {
    Route::get('/all', 'all')->name('all');
    Route::get('/ongoing', 'ongoing')->name('ongoing');
    Route::get('/payable', 'payable')->name('payable');
    Route::get('/complete', 'complete')->name('complete');
    Route::get('/close', 'close')->name('close');
    Route::get('/details/{id}', 'details')->name('details');
    Route::get('/create/dps-request', 'createDpsRequest')->name('request.create');
    Route::post('/subscribe/dps-request', 'subscribeDpsRequest')->name('request.subscribe');
});

// ===============================  FDR Management ==================================
Route::group(['prefix' => 'fdr', 'as' => 'fdr.', 'controller' => FdrController::class], function () {
    Route::get('/all', 'all')->name('all');
    Route::get('/ongoing', 'ongoing')->name('ongoing');
    Route::get('/completed', 'completed')->name('completed');
    Route::get('/close', 'close')->name('close');
    Route::get('/details/{id}', 'details')->name('details');
    Route::get('/create/fdr-request', 'createFdrRequest')->name('request.create');
    Route::post('/subscribe/fdr', 'subscribeFdrRequest')->name('request.subscribe');
});

// ===============================  Loan Management ==================================
Route::group(['prefix' => 'loan', 'as' => 'loan.', 'controller' => LoanController::class], function () {
    Route::get('/all', 'all')->name('all');
    Route::post('/approval-action/{id}', 'approvalAction')->name('approval.action');
    Route::get('/request', 'request')->name('request');
    Route::get('/rejected', 'rejected')->name('rejected');
    Route::get('/approved', 'approved')->name('approved');
    Route::get('/payable', 'payable')->name('payable');
    Route::get('/completed', 'completed')->name('completed');
    Route::get('/details/{id}', 'details')->name('details');
    Route::post('status', 'status')->name('status');
    Route::get('/subscribe/loan', 'createLoanRequest')->name('subscribe.preview');
    Route::post('/loan-subscribe', 'subscribeLoanRequest')->name('subscribe');
});

// ===============================  Role Management ==================================
Route::resource('roles', RoleController::class)->except('show', 'destroy');
Route::resource('staff', StaffController::class)->except('show', 'destroy', 'create');

// ===============================  Transactions ==================================
// Transactions
Route::prefix('transactions')->name('transactions')->group(function () {
    Route::get('/', [TransactionController::class, 'transactions']);
    Route::get('export/csv', [TransactionController::class, 'transactionExportCSV'])->name('.export.csv');
    Route::post('{id}/revert', [TransactionController::class, 'revertTransaction'])->name('.revert');
});

// ===============================  Reg E Transaction Disputes ==================================
Route::group(['prefix' => 'disputes', 'as' => 'disputes.', 'controller' => \App\Http\Controllers\Backend\DisputeController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{id}', 'show')->name('show');
    Route::get('/{id}/attachment', 'viewAttachment')->name('attachment');
    Route::post('/{id}/provisional-credit', 'provisionalCredit')->name('provisional-credit');
    Route::post('/{id}/resolve-fraud', 'resolveFraud')->name('resolve-fraud');
    Route::post('/{id}/deny', 'deny')->name('deny');
    Route::post('/{id}/note', 'addNote')->name('note');
});

Route::get('wallets', [TransactionController::class, 'wallets'])->name('wallets');
Route::get('paybacks', [ProfitController::class, 'userPaybacks'])->name('paybacks');
Route::get('bank-profits', [ProfitController::class, 'bankProfit'])->name('bank.profit');

// ===============================  Essentials ==================================


Route::group(['prefix' => 'deposit', 'as' => 'deposit.', 'controller' => DepositController::class], function () {
    // =============================== deposit Method ================================
    Route::group(['prefix' => 'method', 'as' => 'method.'], function () {
        Route::get('list/{type}', 'methodList')->name('list');
        Route::get('create/{type}', 'createMethod')->name('create');
        Route::post('store', 'methodStore')->name('store')->withoutMiddleware('XSS');
        Route::get('edit/{type}', 'methodEdit')->name('edit');
        Route::post('update/{id}', 'methodUpdate')->name('update')->withoutMiddleware('XSS');
    });
    // =============================== end deposit Method ================================

    Route::get('manual-pending', 'pending')->name('manual.pending');
    Route::get('history', 'history')->name('history');
    Route::get('action/{id}', 'depositAction')->name('action');
    Route::post('action-now', 'actionNow')->name('action.now');
});

// Remote Deposits (Custom)
Route::group(['prefix' => 'remote-deposit', 'as' => 'remote.deposit.', 'controller' => \App\Http\Controllers\Backend\RemoteDepositController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::post('approve/{id}', 'approve')->name('approve');
    Route::post('approve-regcc/{id}', 'approveRegCc')->name('approve_regcc');
    Route::post('full-hold/{id}', 'fullHold')->name('full_hold');
    Route::post('release-hold/{id}', 'releaseHold')->name('release_hold');
    Route::post('reject/{id}', 'reject')->name('reject');
});
Route::group(['prefix' => 'withdraw', 'as' => 'withdraw.', 'controller' => WithdrawController::class], function () {
    // =============================== withdraw Method ================================
    Route::group(['prefix' => 'method', 'as' => 'method.'], function () {
        Route::get('list/{type}', 'methods')->name('list');
        Route::get('create/{type}', 'methodCreate')->name('create');
        Route::post('store', 'methodStore')->name('store')->withoutMiddleware('XSS');
        Route::get('edit/{type}', 'methodEdit')->name('edit');
        Route::post('update/{id}', 'methodUpdate')->name('update')->withoutMiddleware('XSS');
    });

    // Schedule
    Route::get('schedule', 'schedule')->name('schedule');
    Route::post('schedule-update', 'scheduleUpdate')->name('schedule.update');

    Route::get('history', 'history')->name('history');
    Route::get('pending', 'pending')->name('pending');

    Route::get('action/{id}', 'withdrawAction')->name('action');
    Route::post('action-now', 'actionNow')->name('action.now');
});
Route::group(['prefix' => 'referral', 'as' => 'referral.', 'controller' => ReferralController::class], function () {
    Route::get('settings', 'settings')->name('settings');
    Route::get('index', 'index')->name('index');
    Route::post('store', 'store')->name('store');
    Route::post('update/{id}', 'update')->name('update');
    Route::post('delete/{id}', 'destroy')->name('delete');
    Route::post('level-status', 'statusUpdate')->name('status');
});

// Portfolio
Route::resource('portfolio', PortfolioController::class)->only('index', 'store', 'update');

// Reward Point
Route::group(['prefix' => 'reward-point', 'as' => 'reward.point.'], function () {
    Route::resource('earnings', RewardPointEarningController::class)->only('index', 'store', 'update', 'destroy');
    Route::resource('redeem', RewardPointRedeemController::class)->only('index', 'store', 'update', 'destroy');
});
// ===============================  Site Essentials ==================================

Route::group(['prefix' => 'theme', 'as' => 'theme.', 'controller' => ThemeController::class], function () {

    Route::get('site', 'siteTheme')->name('site');
    Route::get('dynamic-landing', 'dynamicLanding')->name('dynamic-landing');

    Route::get('status-update', 'statusUpdate')->name('status-update');

    Route::post('dynamic-landing-update', 'dynamicLandingUpdate')->name('dynamic-landing-update');
    Route::get('dynamic-landing-status-update', 'dynamicLandingStatusUpdate')->name('dynamic-landing-status-update');
    Route::post('dynamic-landing-delete/{id}', 'dynamicLandingDelete')->name('dynamic-landing-delete');
});

Route::group(['prefix' => 'navigation', 'as' => 'navigation.', 'controller' => NavigationController::class], function () {
    Route::get('menu', 'index')->name('menu');
    Route::post('menu-add', 'store')->name('menu.add');
    Route::get('menu-edit/{id}', 'edit')->name('menu.edit');
    Route::post('menu-update', 'update')->name('menu.update');
    Route::post('menu-delete', 'delete')->name('menu.delete');
    Route::get('menu-delete/{id}/{type}', 'typeDelete')->name('menu.type.delete');
    Route::post('menu-position-update', 'positionUpdate')->name('position.update');

    Route::get('header', 'header')->name('header');
    Route::get('footer', 'footer')->name('footer');

    Route::get('translate/{id}', 'translate')->name('translate');
    Route::post('translate', 'translateNow')->name('translate.now');
});

Route::group(['prefix' => 'user-navigations', 'as' => 'user.navigation.', 'controller' => UserNavigationController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::get('edit/{id}', 'edit')->name('edit');
    Route::post('update', 'update')->name('update');
    Route::post('position-update', 'positionUpdate')->name('position.update');
});

Route::group(['prefix' => 'page', 'as' => 'page.', 'controller' => PageController::class], function () {
    Route::get('create', 'create')->name('create');
    Route::post('store', 'store')->name('store')->withoutMiddleware('XSS');
    Route::get('edit/{name}', 'edit')->name('edit');
    Route::post('update', 'update')->name('update')->withoutMiddleware('XSS');
    Route::post('delete/now', 'deleteNow')->name('delete.now');

    Route::get('section/{section}', 'landingSection')->name('section.section');
    Route::post('section/update', 'landingSectionUpdate')->name('section.section.update');
    Route::post('content-store', 'contentStore')->name('content-store');
    Route::get('content-edit/{id}', 'contentEdit')->name('content-edit');
    Route::post('content-update', 'contentUpdate')->name('content-update');
    Route::post('content-delete', 'contentDelete')->name('content-delete');
    Route::get('landing-section-management', 'management')->name('section.management');
    Route::post('landing-section-update', 'managementUpdate')->name('section.management.update');

    Route::resource('blog', BlogController::class)->except('show')->withoutMiddleware('XSS');

    Route::group(['prefix' => 'testimonial', 'as' => 'testimonial.', 'controller' => TestimonialController::class], function () {
        Route::post('store', 'store')->name('store');
        Route::post('update/{id}', 'update')->name('update');
        Route::get('edit/{id}', 'edit')->name('edit');
        Route::post('delete', 'destroy')->name('delete');
    });

    Route::get('settings', 'pageSetting')->name('setting');
    Route::post('setting-update', 'pageSettingUpdate')->name('setting.update');
});
Route::get('footer-content', [PageController::class, 'footerContent'])->name('footer-content');

Route::group(['prefix' => 'social', 'as' => 'social.', 'controller' => SocialController::class], function () {
    Route::post('store', 'store')->name('store');
    Route::post('update', 'update')->name('update');
    Route::post('delete', 'delete')->name('delete');
    Route::post('position-update', 'positionUpdate')->name('position.update');
});

// ===============================  site Settings ==================================
Route::group(['prefix' => 'settings', 'as' => 'settings.', 'controller' => SettingController::class], function () {
    Route::get('site', 'siteSetting')->name('site');
    Route::get('seo-meta', 'seoMeta')->name('seo.meta');
    Route::get('mail', 'mailSetting')->name('mail');
    Route::post('mail-connection-test', 'mailConnectionTest')->name('mail.connection.test');
    Route::post('update', 'update')->name('update');

    // Audit & Ledger Reconciliation
    Route::get('reconcile', [\App\Http\Controllers\Backend\ReconciliationController::class, 'index'])->name('reconcile.index');
    Route::post('reconcile/sync/{userId}/{walletKey}', [\App\Http\Controllers\Backend\ReconciliationController::class, 'syncBalance'])->name('reconcile.sync');
    Route::post('reconcile/balancing/{userId}/{walletKey}', [\App\Http\Controllers\Backend\ReconciliationController::class, 'insertBalancing'])->name('reconcile.balancing');

    Route::get('plugin/{name}', [PluginController::class, 'plugin'])->name('plugin');
    Route::get('plugin-data/{id}', [PluginController::class, 'pluginData'])->name('plugin.data');
    Route::post('plugin-update/{id}', [PluginController::class, 'update'])->name('plugin.update');

    // notification tune
    Route::group(['prefix' => 'notification', 'as' => 'notification.', 'controller' => NotificationController::class], function () {
        Route::get('tune', 'setTune')->name('tune');
        Route::get('tune/status/{id}', 'status')->name('tune.status');
    });
});

// ===============================  Institutions Manager ==================================
Route::group(['prefix' => 'institutions', 'as' => 'institutions.', 'controller' => InstitutionController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::get('switch/{institutionId?}', 'switchScope')->name('switch');
    Route::get('control/{institution?}', 'control')->name('control');
    Route::post('{institution}/officer-access', 'updateOfficerAccess')->name('officer-access');
    Route::get('create', 'create')->name('create');
    Route::post('store', 'store')->name('store');
    Route::get('{institution}/edit', 'edit')->name('edit');
    Route::put('{institution}', 'update')->name('update');
    Route::patch('{institution}/toggle', 'toggleActive')->name('toggle');
    Route::delete('{institution}', 'destroy')->name('destroy');
});

// show all notifications
Route::get('notification/all', [NotificationController::class, 'all'])->name('notification.all');
Route::get('latest-notification', [NotificationController::class, 'latestNotification'])->name('latest-notification');
Route::get('notification-read/{id}', [NotificationController::class, 'readNotification'])->name('read-notification');

Route::resource('language', LanguageController::class);
Route::get('language-keyword/{language}', [LanguageController::class, 'languageKeyword'])->name('language-keyword');
Route::post('language-keyword-update', [LanguageController::class, 'keywordUpdate'])->name('language-keyword-update');
Route::get('language-sync-missing', [LanguageController::class, 'syncMissing'])->name('language-sync-missing');

Route::get('email-template', [EmailTemplateController::class, 'index'])->name('email-template');
Route::get('email-template-create', [EmailTemplateController::class, 'create'])->name('email-template-create');
Route::post('email-template-store', [EmailTemplateController::class, 'store'])->name('email-template-store');
Route::get('email-template-edit/{id}', [EmailTemplateController::class, 'edit'])->name('email-template-edit');
Route::post('email-template-update', [EmailTemplateController::class, 'update'])->name('email-template-update');

Route::group(['prefix' => 'template', 'as' => 'template.'], function () {
    Route::group(['prefix' => 'sms', 'as' => 'sms.', 'controller' => SmsController::class], function () {
        Route::get('/', 'template')->name('index');
        Route::get('template-edit/{id}', 'edit_template')->name('template-edit');
        Route::post('template-update', 'update_template')->name('template-update');
    });

    Route::group(['prefix' => 'notification', 'as' => 'notification.', 'controller' => NotificationController::class], function () {
        Route::get('/', 'template')->name('index');
        Route::get('template-edit/{id}', 'editTemplate')->name('template-edit');
        Route::post('template-update', 'updateTemplate')->name('template-update');
    });
});

// ===============================  Others ==================================
Route::group(['controller' => AppController::class], function () {
    Route::get('push-test', 'pushTest')->name('push.test');
    Route::get('subscribers', 'subscribers')->name('subscriber');
    Route::get('mail-send-subscriber', 'mailSendSubscriber')->name('mail.send.subscriber');
    Route::post('mail-send-subscriber-now', 'mailSendSubscriberNow')->name('mail.send.subscriber.now');
});

Route::group(['prefix' => 'support-ticket', 'as' => 'ticket.', 'controller' => TicketController::class], function () {
    Route::get('index/{id?}', 'index')->name('index');
    Route::post('reply', 'reply')->name('reply');
    Route::get('show/{uuid}', 'show')->name('show');
    Route::get('close-now/{uuid}', 'closeNow')->name('close.now');
});

Route::controller(CronJobController::class)->as('cron.jobs.')->prefix('cron-jobs')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('store', 'store')->name('store');
    Route::post('update/{id}', 'update')->name('update');
    Route::post('delete/{id}', 'delete')->name('delete');
    Route::get('run-now/{id}', 'runNow')->name('run.now');
    Route::get('logs/{id}', 'logs')->name('logs');
    Route::get('clear-logs/{id}', 'clearLogs')->name('clear.logs');
});

Route::get('custom-css', [CustomCssController::class, 'customCss'])->name('custom-css');
Route::post('custom-css-update', [CustomCssController::class, 'customCssUpdate'])->name('custom-css.update');

Route::get('profile', [AppController::class, 'profile'])->name('profile');
Route::post('profile-update', [AppController::class, 'profileUpdate'])->name('profile-update');
Route::get('profile/telegram', [AppController::class, 'telegramSettings'])->name('profile.telegram');
Route::post('profile/telegram', [AppController::class, 'telegramSettingsUpdate'])->name('profile.telegram.update');

Route::get('password-change', [AppController::class, 'passwordChange'])->name('password-change');
Route::post('password-update', [AppController::class, 'passwordUpdate'])->name('password-update');

Route::get('application-info', [AppController::class, 'applicationInfo'])->name('application-info');
Route::get('clear-cache', [AppController::class, 'clearCache'])->name('clear-cache');
Route::post('update-push-token', [AppController::class, 'updatePushToken'])->name('update-push-token');

Route::post('logout', [AuthController::class, 'logout'])->name('logout')->withoutMiddleware('isDemo');

// Security Gate & Staff Management (4-digit PIN)
Route::group(['prefix' => 'security-gate', 'as' => 'security_gate.'], function () {
    Route::get('/', [AdminSecurityGateController::class, 'show'])->name('show');
    Route::post('/verify', [AdminSecurityGateController::class, 'verify'])->name('verify');
    Route::post('/send-email', [AdminSecurityGateController::class, 'sendEmailFallback'])->name('send_email');
    Route::post('/verify-email', [AdminSecurityGateController::class, 'verifyEmailFallback'])->name('verify_email');
});

Route::group(['prefix' => 'staff', 'as' => 'staff.'], function () {
    Route::get('/login-as/{id}', [StaffController::class, 'loginAs'])->name('login_as');
    Route::post('/update-pin/{id}', [StaffController::class, 'updateStaffPin'])->name('update-pin');
});

// Share Dividends & APY Engine
Route::controller(\App\Http\Controllers\Backend\DividendAdminController::class)->prefix('dividends')->name('dividends.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/process', 'processBatch')->name('process');
    Route::post('/single-pay/{id}', 'processSingle')->name('single-pay');
    Route::post('/settings', 'updateSettings')->name('settings');
});

// Database Backup & Telegram Exporter
Route::group(['prefix' => 'backup', 'as' => 'backup.', 'controller' => \App\Http\Controllers\Backend\DatabaseBackupController::class], function () {
    Route::get('/', 'index')->name('index');
    Route::get('/download', 'download')->name('download');
    Route::get('/download-file/{filename}', 'downloadFile')->name('download.file');
    Route::post('/delete-file/{filename}', 'deleteFile')->name('delete.file');
    Route::post('/telegram-settings', 'updateTelegramSettings')->name('telegram.settings');
    Route::post('/telegram-test', 'testTelegramBackup')->name('telegram.test');
});
