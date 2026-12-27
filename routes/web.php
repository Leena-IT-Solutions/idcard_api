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
    $activeSchoolId = session('active_school_id');
    $isSaasAdmin = $user->hasRole('saas_admin');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$isSaasAdmin && !$isSchoolAdmin) {
        abort(403);
    }
    return view('billing');
})->middleware(['auth'])->name('billing');

Route::get('schools', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    
    $isSaasAdmin = $user->hasRole('saas_admin');
    
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    $hasAccess = $isSaasAdmin || $isSchoolAdmin || (!$activeSchoolId && $user->hasRole('school_admin'));

    if (!$hasAccess) {
        abort(403);
    }
    return view('schools');
})->middleware(['auth'])->name('schools');

Route::get('user-roles', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$isSchoolAdmin) {
        abort(403);
    }
    return view('user-roles');
})->middleware(['auth'])->name('user-roles');

Route::get('templates', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$isSchoolAdmin) {
        abort(403);
    }
    return view('templates');
})->middleware(['auth'])->name('templates');

Route::get('templates/{template}/edit', function ($template) {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$isSchoolAdmin) {
        abort(403);
    }
    return view('template-editor', ['templateId' => $template]);
})->middleware(['auth'])->name('templates.edit');

Route::get('campaigns', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$isSchoolAdmin) {
        abort(403);
    }
    return view('campaigns');
})->middleware(['auth'])->name('campaigns');

Route::get('parent-access', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $isSchoolAdmin = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$isSchoolAdmin) {
        abort(403);
    }
    return view('parent-access');
})->middleware(['auth'])->name('parent-access');

Route::get('grades-divisions', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $hasAccess = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->where('slug', 'school_admin'); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$hasAccess) {
        abort(403);
    }
    return view('grades-divisions');
})->middleware(['auth'])->name('grades-divisions');

Route::get('students', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $hasAccess = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->whereIn('slug', ['school_admin', 'teacher']); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$hasAccess) {
        abort(403);
    }
    return view('students');
})->middleware(['auth'])->name('students');

Route::get('exports', function () {
    $user = auth()->user();
    $activeSchoolId = session('active_school_id');
    $hasAccess = $activeSchoolId && \App\Models\SchoolUserRole::where('user_id', $user->id)
        ->where('school_id', $activeSchoolId)
        ->whereHas('role', function($q) { $q->whereIn('slug', ['school_admin', 'teacher']); })
        ->exists();

    if (!$user->hasRole('saas_admin') && !$hasAccess) {
        abort(403);
    }
    return view('exports');
})->middleware(['auth'])->name('exports.index');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::get('update-system', function () {
    if (! auth()->user()->hasRole('saas_admin')) {
        abort(403);
    }
    return view('update-system');
})->middleware(['auth'])->name('update-system');

Route::get('/school-admin/exports/{export}/download', [\App\Http\Controllers\Api\SchoolAdminController::class, 'downloadExport'])
    ->middleware(['auth'])
    ->name('exports.download');

Route::get('/school-admin/students/{id}/export-pdf', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPdf'])
    ->middleware(['auth'])
    ->name('students.export-pdf');

Route::get('/school-admin/students/{id}/export-png', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPng'])
    ->middleware(['auth'])
    ->name('students.export-png');


Route::middleware(['auth'])->group(function () {
    Route::get('/git-info', function () {
        if (! auth()->user()->hasAnyRole(['saas_admin', 'school_admin'])) {
            abort(403);
        }
        try {
            $basePath = base_path();
            $currentUser = trim(shell_exec('whoami') ?? 'unknown');
            $gitDir = $basePath . '/.git';
            $gitExists = file_exists($gitDir);
            $gitReadable = $gitExists ? is_readable($gitDir) : false;

            $commitHash = trim(shell_exec('git -c safe.directory="' . $basePath . '" rev-parse --short HEAD') ?? '');
            $commitMessage = trim(shell_exec('git -c safe.directory="' . $basePath . '" log -1 --pretty=%B') ?? '');
            $branch = trim(shell_exec('git -c safe.directory="' . $basePath . '" rev-parse --abbrev-ref HEAD') ?? '');
            $commitDate = trim(shell_exec('git -c safe.directory="' . $basePath . '" log -1 --date=format:"%Y-%m-%d %H:%M:%S" --pretty=%cd') ?? '');
            $commitRelative = trim(shell_exec('git -c safe.directory="' . $basePath . '" log -1 --date=relative --pretty=%cd') ?? '');
            $remotes = trim(shell_exec('git -c safe.directory="' . $basePath . '" remote -v') ?? 'None');

            return response()->json([
                'success' => true,
                'branch' => ($branch && $branch !== 'HEAD') ? $branch : 'main',
                'commit_hash' => $commitHash ?: 'N/A',
                'commit_message' => $commitMessage ? strtok($commitMessage, "\n") : 'Git not initialized or not accessible',
                'commit_date' => $commitDate ?: 'N/A',
                'commit_relative' => $commitRelative ?: 'N/A',
                'diagnostics' => [
                    'php_user' => $currentUser,
                    'git_dir_exists' => $gitExists,
                    'git_dir_readable' => $gitReadable,
                    'remotes' => $remotes
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    })->name('git.info');

    Route::get('/check-env', function () {
        if (! auth()->user()->hasRole('saas_admin')) {
            abort(403);
        }
        return response()->json([
            'app_url' => config('app.url'),
            'livewire_asset_url' => config('livewire.asset_url'),
            'app_env' => config('app.env'),
            'app_debug' => config('app.debug'),
        ]);
    })->name('git.check-env');

    Route::post('/git-update', function () {
        if (! auth()->user()->hasAnyRole(['saas_admin', 'school_admin'])) {
            abort(403);
        }
        $basePath = base_path();
        
        $branch = trim(shell_exec('git -c safe.directory="' . $basePath . '" rev-parse --abbrev-ref HEAD') ?? 'main');
        if ($branch === 'HEAD' || empty($branch) || $branch === 'Unknown') {
            $branch = 'main';
        }
        
        $commands = [
            'git -c safe.directory="' . $basePath . '" fetch origin ' . $branch . ' 2>&1',
            'git -c safe.directory="' . $basePath . '" reset --hard origin/' . $branch . ' 2>&1',
            'composer install --no-interaction --prefer-dist --optimize-autoloader 2>&1',
            'php artisan migrate --force 2>&1',
            'php artisan optimize:clear 2>&1',
        ];

        $output = ["Starting update process on branch '{$branch}'...\n"];
        $success = true;

        foreach ($commands as $command) {
            $output[] = "$ " . $command;
            $cmdOutput = [];
            $status = null;
            exec("cd " . $basePath . " && " . $command, $cmdOutput, $status);
            $output[] = implode("\n", $cmdOutput);
            $output[] = "Exit Code: " . $status . "\n";
            if ($status !== 0) {
                $success = false;
            }
        }

        if (function_exists('opcache_reset')) {
            opcache_reset();
            $output[] = "OPcache reset successfully.\n";
        }

        return response()->json([
            'success' => $success,
            'output' => implode("\n", $output),
        ]);
    })->name('git.update');

    Route::post('/artisan-run', function (\Illuminate\Http\Request $request) {
        if (! auth()->user()->hasAnyRole(['saas_admin', 'school_admin'])) {
            abort(403);
        }
        $commandKey = $request->input('command');
        $success = true;
        $output = '';

        try {
            switch ($commandKey) {
                case 'migrate':
                    \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
                    $output = \Illuminate\Support\Facades\Artisan::output();
                    break;
                case 'migrate-fresh':
                    \Illuminate\Support\Facades\Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
                    $output = \Illuminate\Support\Facades\Artisan::output();
                    break;
                case 'seed':
                    \Illuminate\Support\Facades\Artisan::call('db:seed', ['--force' => true]);
                    $output = \Illuminate\Support\Facades\Artisan::output();
                    break;
                case 'clear-cache':
                    \Illuminate\Support\Facades\Artisan::call('optimize:clear');
                    $output = \Illuminate\Support\Facades\Artisan::output();
                    
                    // Clear the Livewire Volt compiled classes folder
                    $livewireCachePath = storage_path('framework/cache/livewire');
                    if (\Illuminate\Support\Facades\File::exists($livewireCachePath)) {
                        \Illuminate\Support\Facades\File::cleanDirectory($livewireCachePath);
                        $output .= "\nLivewire/Volt cache directory cleared successfully.";
                    }

                    if (function_exists('opcache_reset')) {
                        opcache_reset();
                        $output .= "\nOPcache memory reset successfully.";
                    }
                    break;
                case 'optimize':
                    \Illuminate\Support\Facades\Artisan::call('optimize');
                    $output = \Illuminate\Support\Facades\Artisan::output();
                    break;
                case 'composer-install':
                    $basePath = base_path();
                    $cmdOutput = [];
                    $status = null;
                    exec("cd " . $basePath . " && COMPOSER_HOME=" . $basePath . "/.composer composer install --no-dev --optimize-autoloader 2>&1", $cmdOutput, $status);
                    $output = implode("\n", $cmdOutput) . "\nExit Code: " . $status;
                    $success = ($status === 0);
                    break;
                case 'fix-permissions':
                    $basePath = base_path();
                    $cmdOutput = [];
                    $status = null;
                    exec("chmod -R 777 " . $basePath . " 2>&1", $cmdOutput, $status);
                    $output = implode("\n", $cmdOutput) . "\nExit Code: " . $status;
                    $success = ($status === 0);
                    break;
                default:
                    return response()->json([
                        'success' => false,
                        'output' => 'Invalid command request.',
                    ], 400);
            }
        } catch (\Exception $e) {
            $success = false;
            $output = $e->getMessage();
        }

        return response()->json([
            'success' => $success,
            'output' => $output,
        ]);
    })->name('artisan.run');
});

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
