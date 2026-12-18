<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\TodoController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

// -------------------------------------------------------------
// Guest Authentication Routes (Login, Signup, Forgot Password, Reset Password)
// -------------------------------------------------------------


Route::get('/dssd', function () {
    Artisan::call("storage:link");
    return Hash::make('Admin@123');
});

Route::middleware('guest')->group(function () {
    // Login
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);

    // User Signup / Registration
    Route::get('/register', [AuthController::class, 'showRegisterForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/register/verify-otp', [AuthController::class, 'verifyRegistrationOtp'])->middleware('throttle:10,1');
    Route::post('/register/resend-otp', [AuthController::class, 'resendRegistrationOtp'])->middleware('throttle:5,1');
    Route::post('/register/cancel', [AuthController::class, 'cancelRegistration']);
    Route::get('/signup', fn() => redirect('/register'));
    Route::post('/signup', [AuthController::class, 'register'])->middleware('throttle:5,1');

    // Forgot Password & Password Reset
    Route::get('/forgot-password', [AuthController::class, 'showForgotPasswordForm'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPasswordForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update');
});

// -------------------------------------------------------------
// Email Verification Routes
// -------------------------------------------------------------
Route::get('/verify-email/{id}/{hash}', [AuthController::class, 'verifyEmail'])->name('verification.verify');
Route::post('/email/verification-notification', [AuthController::class, 'resendVerificationEmail'])->name('verification.send');
Route::get('/verify-email', [AuthController::class, 'verifyAuthEmail'])->name('verify.email');

// -------------------------------------------------------------
// Authenticated Protected Routes
// -------------------------------------------------------------
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', function () {
        return redirect('/dashboard');
    });

    Route::get('/dashboard', [UserController::class, 'dashboardPage'])->name('dashboard');
    Route::get('/chat', [ChatController::class, 'page'])->name('chat.index');

    // Dedicated User Panel Routes
    Route::get('/my-folders', [UserController::class, 'myFoldersPage'])->name('user.folders');
    Route::get('/profile', [UserController::class, 'profilePage'])->name('user.profile');
    Route::match(['patch', 'post', 'put'], '/profile/password', [UserController::class, 'changePassword'])->name('password.change');

    Route::get('/users', [UserController::class, 'usersDirectoryPage'])->name('users.directory');
    Route::get('/directories', [UserController::class, 'usersDirectoryPage'])->name('directories.index');
    Route::get('/clientPage', [UserController::class, 'usersDirectoryPage']);
    Route::get('/clients', [UserController::class, 'usersDirectoryPage']);

    Route::get('/manageUsers', [UserController::class, 'manageUsersPage'])->name('users.index');
    Route::get('/manageusersscreen', [UserController::class, 'manageUsersPage']);

    Route::get('/users/folders', [UserController::class, 'usersDirectoryPage']);

    Route::get('/users/{id}/folders', function ($id) {
        return redirect("/directories?userId={$id}&file=false");
    });

    Route::get('/clients/folders', function () {
        return redirect('/users/folders');
    });

    Route::get('/clients/{id}/folders', function ($id) {
        return redirect("/directories?userId={$id}&file=false");
    });
});

// -------------------------------------------------------------
// User & Folder CRUD REST APIs (Repository Pattern)
// -------------------------------------------------------------
Route::match(['get', 'post'], '/api/verify-email-domain', [AuthController::class, 'verifyEmailDomain']);

Route::middleware('auth')->prefix('api')->group(function () {
    Route::match(['patch', 'post', 'put'], '/profile', [UserController::class, 'updateProfile']);
    Route::match(['patch', 'post', 'put'], '/profile/password', [UserController::class, 'changePassword']);

    Route::middleware(\App\Http\Middleware\EnsureUserIsAdmin::class)->group(function () {
        Route::get('/users', [UserController::class, 'apiIndex']);
        Route::post('/users', [UserController::class, 'apiStore']);
        Route::get('/users/{id}', [UserController::class, 'apiShow']);
        Route::put('/users/{id}', [UserController::class, 'apiUpdate']);
        Route::delete('/users/{id}', [UserController::class, 'apiDestroy']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/toggle-status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/toggle-verify', [UserController::class, 'apiToggleVerify']);
    });

    Route::get('/users/{userId}/folders-files', [FolderController::class, 'getUserFoldersAndFiles']);
    Route::get('/folders/{folderId}/subfolders', [FolderController::class, 'indexSubfolders']);
    Route::post('/folders/{folderId}/subfolders', [FolderController::class, 'storeSubfolder']);
    Route::put('/subfolders/{id}', [FolderController::class, 'updateSubfolder']);
    Route::delete('/subfolders/{id}', [FolderController::class, 'deleteSubfolder']);
    Route::post('/folders', [FolderController::class, 'createFolder']);
    Route::put('/folders/{id}', [FolderController::class, 'updateFolder']);
    Route::delete('/folders/{id}', [FolderController::class, 'deleteFolder']);

    Route::post('/files', [FolderController::class, 'storeFile']);
    Route::post('/files/batch', [FolderController::class, 'storeFiles']);
    Route::get('/files/{id}/view', [FolderController::class, 'viewFile']);
    Route::put('/files/{id}', [FolderController::class, 'updateFile']);
    Route::patch('/files/{id}/note', [FolderController::class, 'updateFileNote']);
    Route::delete('/files/{id}', [FolderController::class, 'deleteFile']);

    Route::get('/todos', [TodoController::class, 'index']);
    Route::post('/todos', [TodoController::class, 'store']);
    Route::post('/todos/bulk-assign', [TodoController::class, 'bulkAssign']);
    Route::get('/todos/{id}/history', [TodoController::class, 'history']);
    Route::post('/todos/{id}/handoff', [TodoController::class, 'handoff']);
    Route::post('/todos/{id}/users/{userId}/assignment', [TodoController::class, 'setUserAssignment']);
    Route::put('/todos/{id}', [TodoController::class, 'update']);
    Route::match(['patch', 'post', 'put'], '/todos/{id}/toggle', [TodoController::class, 'toggle']);
    Route::match(['patch', 'post', 'put'], '/todos/{id}/assign', [TodoController::class, 'assignUsers']);
    Route::delete('/todos/{id}', [TodoController::class, 'destroy']);

    Route::middleware(\App\Http\Middleware\EnsureUserIsAdmin::class)->group(function () {
        Route::get('/clients', [UserController::class, 'apiIndex']);
        Route::post('/clients', [UserController::class, 'apiStore']);
        Route::get('/clients/{id}', [UserController::class, 'apiShow']);
        Route::put('/clients/{id}', [UserController::class, 'apiUpdate']);
        Route::delete('/clients/{id}', [UserController::class, 'apiDestroy']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/toggle-status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/toggle-verify', [UserController::class, 'apiToggleVerify']);
    });
});

// Dedicated direct file view route (In-browser viewer in new tab, NO downloads)
Route::middleware('auth')->group(function () {
    Route::get('/files/{id}/view', [FolderController::class, 'viewFile'])->name('files.view');
    Route::get('/files/{id}/raw', [FolderController::class, 'rawFile'])->name('files.raw');
    Route::get('/files/{id}/download', [FolderController::class, 'downloadFile'])->name('files.download');
});

// Direct /storage fallback route (Serve file directly as it is)
Route::get('/storage/{path}', function ($path) {
    $fullPath = storage_path('app/public/' . $path);
    if (!file_exists($fullPath)) {
        abort(404, 'File not found');
    }

    return response()->file($fullPath, [
        'Content-Disposition' => 'inline',
    ]);
})->where('path', '.*');
