<?php

use App\Http\Controllers\ApiAuthController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\TodoController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/register', [ApiAuthController::class, 'register']);
    Route::post('/auth/register/verify', [ApiAuthController::class, 'verifyRegistration']);
    Route::post('/auth/register/resend', [ApiAuthController::class, 'resendRegistrationOtp']);
    Route::post('/auth/login', [ApiAuthController::class, 'login']);
    Route::get('/profile-photos/{id}', [UserController::class, 'showProfilePhoto'])
        ->name('api.v1.profile-photos.show');

    Route::match(['get', 'post'], '/verify-email-domain', [AuthController::class, 'verifyEmailDomain']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [ApiAuthController::class, 'me']);
        Route::post('/auth/logout', [ApiAuthController::class, 'logout']);
        Route::get('/dashboard', [UserController::class, 'dashboardApi']);

        Route::get('/chat/users', [ChatController::class, 'users']);
        Route::get('/chat/conversations', [ChatController::class, 'index']);
        Route::post('/chat/conversations', [ChatController::class, 'store']);
        Route::post('/chat/conversations/{conversation}/participants', [ChatController::class, 'addParticipant']);
        Route::delete('/chat/conversations/{conversation}/participants/{participant}', [ChatController::class, 'removeParticipant']);
        Route::patch('/chat/conversations/{conversation}', [ChatController::class, 'renameGroup']);
        Route::delete('/chat/conversations/{conversation}', [ChatController::class, 'deleteConversation']);
        Route::get('/chat/conversations/{conversation}/messages', [ChatController::class, 'messages']);
        Route::patch('/chat/conversations/{conversation}/read', [ChatController::class, 'markRead']);
        Route::post('/chat/conversations/{conversation}/messages', [ChatController::class, 'sendMessage']);
        Route::get('/chat/conversations/{conversation}/attachments/{attachment}', [ChatController::class, 'showAttachment'])
            ->name('api.v1.chat.attachments.show');
        Route::patch('/chat/conversations/{conversation}/messages/{message}', [ChatController::class, 'updateMessage']);
        Route::delete('/chat/conversations/{conversation}/messages/{message}', [ChatController::class, 'deleteMessage']);

        Route::match(['patch', 'post', 'put'], '/profile', [UserController::class, 'updateProfile']);
        Route::match(['patch', 'post', 'put'], '/profile/password', [UserController::class, 'changePassword']);
        Route::post('/account/deactivate', [UserController::class, 'deactivateAccount']);

        Route::middleware(\App\Http\Middleware\EnsureUserIsAdmin::class)->get('/admin/dashboard', [UserController::class, 'adminDashboardApi']);
        Route::get('/admin/users/{userId}/folders-files', [FolderController::class, 'getAdminUserFoldersAndFiles']);
        Route::get('/admin/users/{userId}/folder-tree', [FolderController::class, 'getAdminUserFolderTree']);
        Route::get('/admin/users/{userId}/folders/{folderId}/subfolders', [FolderController::class, 'indexAdminUserSubfolders']);
        Route::get('/admin/users/{userId}/folders/{folderId}/files', [FolderController::class, 'indexAdminUserFolderFiles']);
        Route::get('/admin/users/{userId}/folders/{folderId}/subfolders/{subfolderId}/files', [FolderController::class, 'indexAdminUserSubfolderFiles']);

        Route::get('/users', [UserController::class, 'apiIndex']);
        Route::post('/users', [UserController::class, 'apiStore']);
        Route::get('/users/{id}', [UserController::class, 'apiShow']);
        Route::put('/users/{id}', [UserController::class, 'apiUpdate']);
        Route::delete('/users/{id}', [UserController::class, 'apiDestroy']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/toggle-status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/users/{id}/toggle-verify', [UserController::class, 'apiToggleVerify']);

        Route::get('/clients', [UserController::class, 'apiIndex']);
        Route::post('/clients', [UserController::class, 'apiStore']);
        Route::get('/clients/{id}', [UserController::class, 'apiShow']);
        Route::put('/clients/{id}', [UserController::class, 'apiUpdate']);
        Route::delete('/clients/{id}', [UserController::class, 'apiDestroy']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/toggle-status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/status', [UserController::class, 'apiToggleStatus']);
        Route::match(['patch', 'post', 'put'], '/clients/{id}/toggle-verify', [UserController::class, 'apiToggleVerify']);

        Route::get('/me/folders-files', [FolderController::class, 'getMyFoldersAndFiles']);
        Route::get('/me/folders/{folderId}/subfolders', [FolderController::class, 'indexMySubfolders']);
        Route::get('/me/folders/{folderId}/files', [FolderController::class, 'indexMyFolderFiles']);
        Route::get('/me/folders/{folderId}/subfolders/{subfolderId}/files', [FolderController::class, 'indexMySubfolderFiles']);

        Route::get('/users/{userId}/folders-files', [FolderController::class, 'getUserFoldersAndFiles']);
        Route::get('/folders/{folderId}/subfolders', [FolderController::class, 'indexSubfolders']);
        Route::post('/folders/{folderId}/subfolders', [FolderController::class, 'storeSubfolder']);
        Route::put('/subfolders/{id}', [FolderController::class, 'updateSubfolder']);
        Route::delete('/subfolders/{id}', [FolderController::class, 'deleteSubfolder']);
        Route::post('/folders', [FolderController::class, 'createFolder']);
        Route::put('/folders/{id}', [FolderController::class, 'updateFolder']);
        Route::delete('/folders/{id}', [FolderController::class, 'deleteFolder']);

        // Route::post('/files', [FolderController::class, 'storeFile']);
        Route::post('/files/batch', [FolderController::class, 'storeFiles']);
        Route::get('/files/{id}/view', [FolderController::class, 'viewFile']);
        Route::get('/files/{id}/download', [FolderController::class, 'downloadFile']);
        Route::put('/files/{id}', [FolderController::class, 'updateFile']);
        Route::patch('/files/{id}/note', [FolderController::class, 'updateFileNote']);
        Route::delete('/files/{id}', [FolderController::class, 'deleteFile']);

        Route::get('/todos', [TodoController::class, 'index']);
        Route::get('/todos/previous', [TodoController::class, 'previousForCurrentUser']);
        Route::post('/todos', [TodoController::class, 'store']);
        Route::post('/todos/bulk-assign', [TodoController::class, 'bulkAssign']);
        Route::get('/todos/{id}/history', [TodoController::class, 'history']);
        Route::get('/todos/{id}/attachments/{attachmentId}', [TodoController::class, 'showAttachment']);
        Route::delete('/todos/{id}/attachments/{attachmentId}', [TodoController::class, 'deleteAttachment']);
        Route::post('/todos/{id}/handoff', [TodoController::class, 'handoff']);
        Route::post('/todos/{id}/users/{userId}/assignment', [TodoController::class, 'setUserAssignment']);
        Route::put('/todos/{id}', [TodoController::class, 'update']);
        Route::match(['patch', 'post', 'put'], '/todos/{id}/toggle', [TodoController::class, 'toggle']);
        Route::match(['patch', 'post', 'put'], '/todos/{id}/assign', [TodoController::class, 'assignUsers']);
        Route::delete('/todos/{id}', [TodoController::class, 'destroy']);

    });
});
