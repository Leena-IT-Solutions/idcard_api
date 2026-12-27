<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\CampaignController;

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);
Route::get('/registration-config', [AuthController::class, 'registrationConfig']);
Route::post('/send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:10,1');
Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');
Route::post('/forgot-password/send-otp', [AuthController::class, 'sendForgotPasswordOtp'])->middleware('throttle:10,1');
Route::post('/forgot-password/verify-otp', [AuthController::class, 'verifyForgotPasswordOtp'])->middleware('throttle:15,1');
Route::post('/forgot-password/reset', [AuthController::class, 'resetForgotPassword'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/user/profile', [AuthController::class, 'updateProfile']);
    Route::put('/user/password', [AuthController::class, 'changePassword']);
    Route::delete('/user', [AuthController::class, 'deleteAccount']);
    Route::post('/logout', [AuthController::class, 'logout']);
    
    Route::post('/students/upload-photo', [StudentController::class, 'uploadPhoto']);
    Route::post('/students/sync', [StudentController::class, 'sync']);
    Route::apiResource('students', StudentController::class);

    // Campaigns & Enrollments
    Route::get('/campaigns', [CampaignController::class, 'index']);
    Route::get('/campaigns/{id}/options', [CampaignController::class, 'options']);
    Route::post('/campaigns/enroll', [CampaignController::class, 'enroll']);
    Route::get('/enrollments', [CampaignController::class, 'enrollments']);

    // School Admin API routes
    Route::get('/school-admin/schools', [\App\Http\Controllers\Api\SchoolAdminController::class, 'schools']);
    Route::get('/school-admin/options', [\App\Http\Controllers\Api\SchoolAdminController::class, 'options']);
    Route::get('/school-admin/members', [\App\Http\Controllers\Api\SchoolAdminController::class, 'members']);
    Route::get('/school-admin/invitations', [\App\Http\Controllers\Api\SchoolAdminController::class, 'invitations']);
    Route::post('/school-admin/invitations', [\App\Http\Controllers\Api\SchoolAdminController::class, 'invite']);
    Route::put('/school-admin/members/{id}', [\App\Http\Controllers\Api\SchoolAdminController::class, 'updateMember']);
    Route::delete('/school-admin/members/{id}', [\App\Http\Controllers\Api\SchoolAdminController::class, 'deleteMember']);
    Route::delete('/school-admin/invitations/{id}', [\App\Http\Controllers\Api\SchoolAdminController::class, 'revokeInvitation']);
    Route::get('/school-admin/students/lookup-mobile', [\App\Http\Controllers\Api\SchoolAdminController::class, 'lookupByMobile']);
    Route::get('/school-admin/students', [\App\Http\Controllers\Api\SchoolAdminController::class, 'students']);
    Route::post('/school-admin/students', [\App\Http\Controllers\Api\SchoolAdminController::class, 'saveStudent']);
    Route::delete('/school-admin/students/{id}', [\App\Http\Controllers\Api\SchoolAdminController::class, 'deleteStudent']);
    Route::post('/school-admin/students/{id}/verify', [\App\Http\Controllers\Api\SchoolAdminController::class, 'verifyStudent']);
    Route::post('/school-admin/students/{id}/unverify', [\App\Http\Controllers\Api\SchoolAdminController::class, 'unverifyStudent']);
    Route::post('/school-admin/students/{id}/status', [\App\Http\Controllers\Api\SchoolAdminController::class, 'updateStudentStatus']);
    Route::post('/school-admin/students/bulk-status', [\App\Http\Controllers\Api\SchoolAdminController::class, 'bulkUpdateStudentStatus']);

    // User Invitations API routes
    Route::get('/user/invitations', [\App\Http\Controllers\Api\SchoolAdminController::class, 'userInvitations']);
    Route::post('/user/invitations/{id}/accept', [\App\Http\Controllers\Api\SchoolAdminController::class, 'acceptUserInvitation']);
    Route::post('/user/invitations/{id}/decline', [\App\Http\Controllers\Api\SchoolAdminController::class, 'declineUserInvitation']);

    // Exports API routes
    Route::get('/school-admin/students/{id}/export-pdf', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPdf']);
    Route::get('/school-admin/students/{id}/export-png', [\App\Http\Controllers\Api\SchoolAdminController::class, 'exportSingleStudentPng']);
    Route::post('/school-admin/exports', [\App\Http\Controllers\Api\SchoolAdminController::class, 'createExport']);
    Route::get('/school-admin/exports', [\App\Http\Controllers\Api\SchoolAdminController::class, 'listExports']);
    Route::delete('/school-admin/exports/{export}', [\App\Http\Controllers\Api\SchoolAdminController::class, 'deleteExport']);


});
