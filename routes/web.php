<?php

use Illuminate\Support\Facades\Route;

Route::get('/session/keep-alive', function () {
    return response()->json([
        'token' => csrf_token(),
        'authenticated' => auth()->check(),
    ]);
})->name('session.keep-alive');

Route::view('/', 'welcome');
Route::view('features', 'features')->name('features');
Route::view('how-it-works', 'how-it-works')->name('how-it-works');
Route::view('for-schools', 'for-schools')->name('for-schools');
Route::view('for-printing-companies', 'for-printing-companies')->name('for-printing-companies');
Route::view('mobile-app', 'mobile-app')->name('mobile-app');
Route::get('pricing', function () {
    $plans = \App\Models\CreditPlan::where('is_active', true)->orderBy('sort_order', 'asc')->get();
    return view('pricing', ['plans' => $plans]);
})->name('pricing');
Route::view('contact', 'contact')->name('contact');
Route::view('privacy-policy', 'privacy')->name('privacy');

Route::view('dashboard', 'dashboard')
    ->middleware(['auth'])
    ->name('dashboard');

Route::get('administrator', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('administrator');
})->middleware(['auth'])->name('administrator');

Route::get('credits', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('credits');
})->middleware(['auth'])->name('credits.index');

Route::get('users', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('users');
})->middleware(['auth'])->name('users.index');

Route::get('settings', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('settings');
})->middleware(['auth'])->name('settings');

Route::get('presses', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('admin-presses');
})->middleware(['auth'])->name('presses.admin');

Route::get('press/profile', function () {
    $user = auth()->user();
    if (! $user->hasRole('printing_press') && ! $user->printingPresses()->exists() && ! $user->hasRole('saas_admin')) {
        abort(403);
    }
    return view('press-profile');
})->middleware(['auth'])->name('press.profile');

Route::get('billing', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->hasRole('saas_admin') && ! $user->isDirectOrgAdmin($activeSchoolId)) {
        abort(403);
    }
    return view('billing');
})->middleware(['auth'])->name('billing');

Route::get('schools', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    $hasAccess = $user->hasRole('saas_admin')
        || $user->hasRole('school_admin')
        || $user->hasRole('printing_press')
        || $user->activePrintingPress() !== null
        || $user->canManageOrgOperations($activeSchoolId)
        || ! empty($user->accessibleSchoolIds());

    if (! $hasAccess) {
        abort(403);
    }
    return view('schools');
})->middleware(['auth'])->name('schools');

Route::get('user-roles', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->isDirectOrgAdmin($activeSchoolId)) {
        abort(403);
    }
    return view('user-roles');
})->middleware(['auth'])->name('user-roles');

Route::get('printing-partners', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->isDirectOrgAdmin($activeSchoolId)) {
        abort(403);
    }
    return view('printing-partners');
})->middleware(['auth'])->name('printing-partners');

Route::get('templates', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->hasRole('saas_admin') && ! $user->canManageOrgOperations($activeSchoolId)) {
        abort(403);
    }
    return view('templates');
})->middleware(['auth'])->name('templates');

Route::get('templates/{template}/edit', function ($template) {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->hasRole('saas_admin') && ! $user->canManageOrgOperations($activeSchoolId)) {
        abort(403);
    }
    return view('template-editor', ['templateId' => $template]);
})->middleware(['auth'])->name('templates.edit');

Route::get('campaigns', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->canManageOrgOperations($activeSchoolId)) {
        abort(403);
    }
    return view('campaigns');
})->middleware(['auth'])->name('campaigns');

Route::get('parent-access', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->canManageOrgOperations($activeSchoolId)) {
        abort(403);
    }
    return view('parent-access');
})->middleware(['auth'])->name('parent-access');

Route::get('grades-divisions', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->canManageOrgOperations($activeSchoolId)) {
        abort(403);
    }
    return view('grades-divisions');
})->middleware(['auth'])->name('grades-divisions');

Route::get('students', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->canAccessOrgMembersOrExports($activeSchoolId)) {
        abort(403);
    }
    return view('students');
})->middleware(['auth'])->name('students');

Route::get('exports', function () {
    $user = auth()->user();
    $activeSchoolId = (int) session('active_school_id', 0);

    if (! $user->canAccessOrgMembersOrExports($activeSchoolId)) {
        abort(403);
    }
    return view('exports');
})->middleware(['auth'])->name('exports.index');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::get('/school-admin/exports/{export}/download', [\App\Http\Controllers\Api\SchoolAdminController::class, 'downloadExport'])
    ->middleware(['auth'])
    ->name('exports.download');

Route::get('/school-admin/students/{id}/export-pdf', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPdf'])
    ->middleware(['auth'])
    ->name('students.export-pdf');

Route::get('/school-admin/students/{id}/export-png', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPng'])
    ->middleware(['auth'])
    ->name('students.export-png');

// Razorpay Payment Routes
Route::middleware(['auth'])->group(function () {
    Route::post('/razorpay/create-order', [\App\Http\Controllers\RazorpayController::class, 'createOrder'])->name('razorpay.create-order');
    Route::post('/razorpay/verify-payment', [\App\Http\Controllers\RazorpayController::class, 'verifyPayment'])->name('razorpay.verify-payment');
});
Route::post('/razorpay/webhook', [\App\Http\Controllers\RazorpayController::class, 'handleWebhook'])->name('razorpay.webhook');

// WhatsApp Meta Cloud API Webhook Routes
Route::get('/whatsapp/webhook', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])->name('whatsapp.webhook.verify');
Route::post('/whatsapp/webhook', [\App\Http\Controllers\WhatsAppWebhookController::class, 'handle'])->name('whatsapp.webhook.handle');

require __DIR__.'/auth.php';
