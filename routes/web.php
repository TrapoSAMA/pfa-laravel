<?php

declare(strict_types=1);

use App\Http\Controllers\AccountListController;
use App\Http\Controllers\ActiveStatusController;
use App\Http\Controllers\AdminBackupController;
use App\Http\Controllers\AdminLogController;
use App\Http\Controllers\AdminMainController;
use App\Http\Controllers\AdminPreferenceController;
use App\Http\Controllers\AdminSendMailController;
use App\Http\Controllers\AdminUpdateController;
use App\Http\Controllers\ApiDocumentationController;
use App\Http\Controllers\ApiTokensController;
use App\Http\Controllers\AppPasswordsController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\DeleteAccountItemController;
use App\Http\Controllers\DeleteInactiveAliasesController;
use App\Http\Controllers\DomainDnsController;
use App\Http\Controllers\DomainSmtpController;
use App\Http\Controllers\EditAccountItemController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MailboxMainController;
use App\Http\Controllers\MailboxPasswordController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Controllers\RecoveredPasswordController;
use App\Http\Controllers\RouteRepairController;
use App\Http\Controllers\SchemaUpgradeController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\TotpExceptionsController;
use App\Http\Controllers\TotpSettingsController;
use App\Http\Controllers\VacationController;
use App\Http\Controllers\ValidateFetchmailController;
use App\Http\Controllers\VirtualListController;
use App\Http\Middleware\PostfixAdminHeaders;
use App\Http\Middleware\RequireApiAdministrator;
use App\Http\Middleware\ValidatePortalSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

Route::get('/', function (): RedirectResponse|View {
    if (config('postfixadmin.configured')) {
        return redirect()->route('postfixadmin.admin.login');
    }

    return view('postfixadmin.index');
})->name('postfixadmin.index');

Route::get('/images/index.php', function (): RedirectResponse {
    return redirect()->route('postfixadmin.index');
});

Route::get('/users', fn (): RedirectResponse => redirect()->route('postfixadmin.mailbox.login'));
Route::get('/users/index.php', fn (): RedirectResponse => redirect()->route('postfixadmin.mailbox.login'));

Route::middleware([PostfixAdminHeaders::class, ValidatePortalSession::class])->group(function (): void {
    Route::match(['get', 'post'], '/setup.php', SetupController::class)->name('postfixadmin.setup');
    Route::get('/upgrade.php', fn (): RedirectResponse => redirect()->route('postfixadmin.setup'));
    Route::post('/upgrade.php', SchemaUpgradeController::class)->name('postfixadmin.upgrade');
    Route::get('/login.php', [LoginController::class, 'show'])->name('postfixadmin.admin.login');
    Route::post('/login.php', [LoginController::class, 'authenticate']);
    Route::get('/login-mfa.php', [LoginController::class, 'mfa'])->name('postfixadmin.admin.mfa');
    Route::post('/login-mfa.php', [LoginController::class, 'confirmMfa'])->name('postfixadmin.admin.mfa.confirm');
    Route::post('/logout', [LoginController::class, 'endSession'])->name('postfixadmin.admin.logout');
    Route::get('/main.php', AdminMainController::class)->name('postfixadmin.admin.main');
    Route::match(['get', 'post'], '/list.php', AccountListController::class)->name('postfixadmin.admin.list');
    Route::get('/delete.php', fn (): RedirectResponse => redirect()->route('postfixadmin.admin.main'));
    Route::post('/delete.php', DeleteAccountItemController::class)->name('postfixadmin.admin.delete');
    Route::get('/delete-inactive.php', fn (): RedirectResponse => redirect()->route('postfixadmin.admin.virtual'));
    Route::post('/delete-inactive.php', DeleteInactiveAliasesController::class)->name('postfixadmin.admin.delete_inactive');
    Route::match(['get', 'post'], '/edit.php', EditAccountItemController::class)->name('postfixadmin.admin.edit');
    Route::post('/editactive.php', ActiveStatusController::class)->name('postfixadmin.admin.active');
    Route::get('/fetchmail-oauth.php', ValidateFetchmailController::class)->name('postfixadmin.admin.fetchmail.callback');
    Route::post('/validate-fetchmail.php', ValidateFetchmailController::class)->name('postfixadmin.admin.fetchmail.validate');
    Route::match(['get', 'post'], '/totp.php', TotpSettingsController::class)->name('postfixadmin.admin.totp');
    Route::match(['get', 'post'], '/password-change.php', RecoveredPasswordController::class)->name('postfixadmin.admin.password_change');
    Route::match(['get', 'post'], '/password-recover.php', PasswordRecoveryController::class)->name('postfixadmin.admin.password_recover');
    Route::middleware(RequireApiAdministrator::class)->name('postfixadmin.admin.')->group(function (): void {
        Route::match(['get', 'post'], '/api-tokens.php', ApiTokensController::class)->block()->name('api_tokens');
        Route::view('/api-docs', 'postfixadmin.api-docs')->name('api_docs');
        Route::get('/openapi.json', [ApiDocumentationController::class, 'specification'])->name('api_spec');
        Route::get('/api-docs/{file}', [ApiDocumentationController::class, 'asset'])->name('api_asset');
    });
    Route::match(['get', 'post'], '/app-passwords.php', AppPasswordsController::class)->name('postfixadmin.admin.app_passwords');
    Route::match(['get', 'post'], '/totp-exceptions.php', TotpExceptionsController::class)->name('postfixadmin.admin.totp_exceptions');
    Route::match(['get', 'post'], '/vacation.php', VacationController::class)->name('postfixadmin.admin.vacation');
    Route::post('/domain-smtp.php', DomainSmtpController::class)->name('postfixadmin.admin.domain_smtp');
    Route::post('/refresh-domain-dns.php', DomainDnsController::class)->name('postfixadmin.admin.dns');
    Route::match(['get', 'post'], '/list-virtual.php', VirtualListController::class)->name('postfixadmin.admin.virtual');
    Route::match(['get', 'post'], '/broadcast-message.php', [BroadcastController::class, 'compose'])->name('postfixadmin.admin.broadcast');
    Route::match(['get', 'post'], '/broadcast-status.php', [BroadcastController::class, 'status'])->name('postfixadmin.admin.broadcast.status');
    Route::match(['get', 'post'], '/sendmail.php', AdminSendMailController::class)->name('postfixadmin.admin.sendmail');
    Route::match(['get', 'post'], '/route-repair.php', RouteRepairController::class)->name('postfixadmin.admin.route_repair');
    Route::match(['get', 'post'], '/backup.php', AdminBackupController::class)->name('postfixadmin.admin.backup');
    Route::get('/update-check.php', AdminUpdateController::class)->name('postfixadmin.admin.update');
    Route::get('/delete-preference.php', fn (): RedirectResponse => redirect()->route('postfixadmin.admin.main'));
    Route::post('/delete-preference.php', AdminPreferenceController::class)->name('postfixadmin.admin.preference.delete');
    Route::match(['get', 'post'], '/viewlog.php', AdminLogController::class)->name('postfixadmin.admin.log');
});

Route::prefix('users')->middleware([PostfixAdminHeaders::class, ValidatePortalSession::class])->name('postfixadmin.mailbox.')->group(function (): void {
    Route::get('/login.php', [LoginController::class, 'show'])->name('login');
    Route::post('/login.php', [LoginController::class, 'authenticate']);
    Route::get('/login-mfa.php', [LoginController::class, 'mfa'])->name('mfa');
    Route::post('/login-mfa.php', [LoginController::class, 'confirmMfa'])->name('mfa.confirm');
    Route::post('/logout', [LoginController::class, 'endSession'])->name('logout');
    Route::match(['get', 'post'], '/list.php', AccountListController::class)->name('list');
    Route::post('/editactive.php', ActiveStatusController::class)->name('active');
    Route::post('/validate-fetchmail.php', ValidateFetchmailController::class)->name('fetchmail.validate');
    Route::get('/fetchmail-oauth.php', ValidateFetchmailController::class)->name('fetchmail.callback');
    Route::post('/delete.php', DeleteAccountItemController::class)->name('delete');
    Route::match(['get', 'post'], '/edit.php', EditAccountItemController::class)->name('edit');
    Route::get('/main.php', MailboxMainController::class)->name('main');
    Route::match(['get', 'post'], '/totp.php', TotpSettingsController::class)->name('totp');
    Route::match(['get', 'post'], '/password-change.php', RecoveredPasswordController::class)->name('password_change');
    Route::match(['get', 'post'], '/password-recover.php', PasswordRecoveryController::class)->name('password_recover');
    Route::match(['get', 'post'], '/app-passwords.php', AppPasswordsController::class)->name('app_passwords');
    Route::match(['get', 'post'], '/totp-exceptions.php', TotpExceptionsController::class)->name('totp_exceptions');
    Route::match(['get', 'post'], '/vacation.php', VacationController::class)->name('vacation');
    Route::match(['get', 'post'], '/password.php', MailboxPasswordController::class)->name('password');
});
