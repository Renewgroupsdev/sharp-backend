<?php

use App\Http\Controllers\Api\MobileApp as M;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile app API   —   /api/mobile/*
|--------------------------------------------------------------------------
| Spec: API_ENDPOINTS.md. Every endpoint except auth/* and the public tools lives under the role id: /api/mobile/{role_id}/...
| {role_id} is the position of the role in App\Enums\Role (1 super_admin ... 8 institution); the role key also works.
| Registered from routes/api.php (after the legacy mobile routes; the later route wins) under /api/mobile, so its auth/login and auth/logout answer the app. Controllers: app/Http/Controllers/Api/MobileApp.
*/

// ---- Public tools: the API collection and the browser tester ------------------------------------------------------
Route::get('collection', [M\CollectionController::class, 'postman'])->name('mobile_app.collection');
Route::get('collection/routes', [M\CollectionController::class, 'routes']);
Route::get('tester', [M\CollectionController::class, 'tester'])->name('mobile_app.tester');
Route::get('health', fn () => response()->json(['success' => true, 'code' => 'OK', 'message' => 'Mobile API is up.', 'data' => ['time' => now()->toIso8601String()], 'meta' => (object) [], 'errors' => null]));

// Issued-certificate download page (signed, expiring link made by GET /{role_id}/certificates/{id}/download).
Route::get('certificate-file/{id}', [M\CertificateController::class, 'file'])->where('id', '[0-9]+')->middleware('signed')->name('mobile_app.certificate-file');

// Certificate preview image (signed, expiring link in preview.image_url).
Route::get('certificate-image/{id}', [M\CertificateController::class, 'previewFile'])->where('id', '[0-9]+')->middleware('signed')->name('mobile_app.certificate-image');

// Uploaded files open through a signed, expiring link so the app can show them without a token.
Route::get('files/{owner}/{name}', [M\UploadController::class, 'show'])->where('owner', '[0-9]+')->middleware('signed')->name('mobile_app.file');

// ---- 1-2. Splash, login, logout --------------------------------------------------------------------------------------
Route::prefix('auth')->group(function () {
    Route::post('login', [M\AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('bootstrap', [M\AuthController::class, 'bootstrap']);
        Route::post('logout', [M\AuthController::class, 'logout']);
        Route::post('refresh', [M\AuthController::class, 'refresh']);
    });
});

Route::prefix('{role_id}')->middleware(['auth:sanctum', 'active', 'mobile.role', 'mobile.access'])->where(['role_id' => '[0-9]+|super_admin|admin|ob|mentor|trainer|student|member|institution'])->group(function () {
    $id = ['id' => '[0-9]+'];

    // ---- 3-4. Dashboard, profile ------------------------------------------------------------------------------------
    Route::get('dashboard', [M\DashboardController::class, 'index']);
    Route::get('profile', [M\ProfileController::class, 'show']);

    // ---- 8. Notifications ---------------------------------------------------------------------------------------------
    Route::get('notifications', [M\NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [M\NotificationController::class, 'unreadCount']);
    Route::post('notifications/read-all', [M\NotificationController::class, 'readAll']);
    Route::post('notifications/{id}/read', [M\NotificationController::class, 'markRead'])->where($id);

    // ---- 9-10. Users and student profile ---------------------------------------------------------------------------
    Route::get('users', [M\UserController::class, 'index']);
    Route::get('users/form', [M\UserController::class, 'form']);
    Route::post('users', [M\UserController::class, 'store']);
    Route::get('users/{id}', [M\UserController::class, 'show'])->where($id);
    Route::put('users/{id}', [M\UserController::class, 'update'])->where($id);
    Route::post('users/{id}/status', [M\UserController::class, 'status'])->where($id);
    Route::post('users/{id}/reset-password', [M\UserController::class, 'resetPassword'])->where($id);
    Route::delete('users/{id}', [M\UserController::class, 'destroy'])->where($id);
    Route::get('users/{id}/learning', [M\UserProfileController::class, 'learning'])->where($id);
    Route::get('users/{id}/attendance', [M\UserProfileController::class, 'attendance'])->where($id);
    Route::get('users/{id}/certificates', [M\UserProfileController::class, 'certificates'])->where($id);

    // ---- 11. Institutes -------------------------------------------------------------------------------------------------
    Route::get('institutes', [M\InstituteController::class, 'index']);
    Route::get('institutes/form', [M\InstituteController::class, 'form']);
    Route::post('institutes', [M\InstituteController::class, 'store']);
    Route::put('institutes/{id}', [M\InstituteController::class, 'update'])->where($id);
    Route::delete('institutes/{id}', [M\InstituteController::class, 'destroy'])->where($id);

    // ---- 12. Batches ------------------------------------------------------------------------------------------------------
    Route::get('batches', [M\BatchController::class, 'index']);
    Route::get('batches/form', [M\BatchController::class, 'form']);
    Route::post('batches', [M\BatchController::class, 'store']);
    Route::put('batches/{id}', [M\BatchController::class, 'update'])->where($id);
    Route::delete('batches/{id}', [M\BatchController::class, 'destroy'])->where($id);

    // ---- 13. Attendance ---------------------------------------------------------------------------------------------------
    Route::get('attendance/reports', [M\AttendanceController::class, 'reports']);
    Route::post('attendance/reports/bulk-mark', [M\AttendanceController::class, 'bulkMark']);
    Route::post('attendance/reports/{id}/mark', [M\AttendanceController::class, 'mark'])->where($id);
    Route::get('attendance/unmarked', [M\AttendanceController::class, 'unmarked']);
    Route::post('attendance/manual', [M\AttendanceController::class, 'manual']);
    Route::get('attendance/actors', [M\AttendanceController::class, 'actors']);
    Route::get('attendance/reasons', [M\AttendanceController::class, 'reasons']);

    // ---- 14. Certificates -------------------------------------------------------------------------------------------------
    Route::get('certificates', [M\CertificateController::class, 'index']);
    Route::get('certificates/mine', [M\CertificateController::class, 'mine']);
    Route::get('certificates/{id}', [M\CertificateController::class, 'show'])->where($id);
    Route::post('certificates/{id}/approve', [M\CertificateController::class, 'approve'])->where($id);
    Route::post('certificates/{id}/reject', [M\CertificateController::class, 'reject'])->where($id);
    Route::post('certificates/{id}/cancel', [M\CertificateController::class, 'cancel'])->where($id);
    Route::post('certificates/{id}/review', [M\CertificateController::class, 'review'])->where($id);
    Route::get('certificates/{id}/download', [M\CertificateController::class, 'download'])->where($id);
    Route::delete('certificates/{id}', [M\CertificateController::class, 'destroy'])->where($id);

    // ---- 15. Courses ---------------------------------------------------------------------------------------------------------
    Route::get('courses', [M\CourseController::class, 'index']);
    Route::get('courses/{id}', [M\CourseController::class, 'show'])->where($id);
    Route::get('courses/{id}/students', [M\CourseController::class, 'students'])->where($id);
    Route::post('courses/{id}/approve', [M\CourseController::class, 'approve'])->where($id);
    Route::post('courses/{id}/restore', [M\CourseController::class, 'restore'])->where($id);
    Route::delete('courses/{id}', [M\CourseController::class, 'destroy'])->where($id);
    Route::get('course-categories', [M\CourseCategoryController::class, 'index']);

    // ---- 16. Assignments ---------------------------------------------------------------------------------------------------
    Route::get('assignments', [M\AssignmentController::class, 'index']);
    Route::get('assignments/{id}', [M\AssignmentController::class, 'show'])->where($id);
    Route::get('assignments/{id}/download', [M\AssignmentController::class, 'download'])->where($id);
    Route::get('assignments/{id}/settings', [M\AssignmentController::class, 'settings'])->where($id);
    Route::put('assignments/{id}/settings', [M\AssignmentController::class, 'updateSettings'])->where($id);
    Route::delete('assignments/{id}', [M\AssignmentController::class, 'destroy'])->where($id);

    // ---- 17. Assessments ---------------------------------------------------------------------------------------------------
    Route::get('assessments', [M\AssessmentController::class, 'index']);
    Route::get('assessments/{id}', [M\AssessmentController::class, 'show'])->where($id);
    Route::get('assessments/{id}/settings', [M\AssessmentController::class, 'settings'])->where($id);
    Route::put('assessments/{id}/settings', [M\AssessmentController::class, 'updateSettings'])->where($id);
    Route::delete('assessments/{id}', [M\AssessmentController::class, 'destroy'])->where($id);
    Route::get('assessment-groups', [M\AssessmentGroupController::class, 'index']);
    Route::delete('assessment-groups/{id}', [M\AssessmentGroupController::class, 'destroy'])->where($id);
    Route::get('assessment-questions', [M\AssessmentQuestionController::class, 'index']);
    Route::delete('assessment-questions/{id}', [M\AssessmentQuestionController::class, 'destroy'])->where($id);

    // ---- 18. Quizzes ---------------------------------------------------------------------------------------------------------
    Route::get('quizzes', [M\QuizController::class, 'index']);
    Route::get('quizzes/{id}', [M\QuizController::class, 'show'])->where($id);
    Route::get('quizzes/{id}/settings', [M\QuizController::class, 'settings'])->where($id);
    Route::put('quizzes/{id}/settings', [M\QuizController::class, 'updateSettings'])->where($id);
    Route::delete('quizzes/{id}', [M\QuizController::class, 'destroy'])->where($id);
    Route::get('quiz-groups', [M\QuizGroupController::class, 'index']);
    Route::delete('quiz-groups/{id}', [M\QuizGroupController::class, 'destroy'])->where($id);
    Route::get('quiz-questions', [M\QuizQuestionController::class, 'index']);
    Route::delete('quiz-questions/{id}', [M\QuizQuestionController::class, 'destroy'])->where($id);

    // ---- 19. Submissions ---------------------------------------------------------------------------------------------------
    Route::get('submissions/quizzes', [M\SubmissionController::class, 'quizzes']);
    Route::get('submissions/assessments', [M\SubmissionController::class, 'assessments']);
    Route::get('submissions/assignments', [M\SubmissionController::class, 'assignments']);
    Route::get('submissions/attempts/{attempt_id}', [M\SubmissionController::class, 'attempt'])->where(['attempt_id' => '[0-9]+']);
    Route::post('submissions/attempts/{attempt_id}/answers/{answer_id}/mark', [M\SubmissionController::class, 'markAnswer'])->where(['attempt_id' => '[0-9]+', 'answer_id' => '[A-Za-z0-9_\-]+']);

    // ---- 20-21. Gallery -------------------------------------------------------------------------------------------------------
    Route::get('gallery/events', [M\GalleryController::class, 'index']);
    Route::post('gallery/events', [M\GalleryController::class, 'store']);
    Route::get('gallery/events/{id}', [M\GalleryController::class, 'show']);
    Route::delete('gallery/events/{id}', [M\GalleryController::class, 'destroy']);
    Route::post('gallery/events/{id}/items', [M\GalleryController::class, 'addItems']);
    Route::put('gallery/events/{id}/items/{item_id}', [M\GalleryController::class, 'renameItem'])->where(['item_id' => '[0-9]+']);
    Route::delete('gallery/events/{id}/items/{item_id}', [M\GalleryController::class, 'destroyItem'])->where(['item_id' => '[0-9]+']);

    // ---- 22-25. Chat and community groups -----------------------------------------------------------------------------
    Route::get('chat/conversations', [M\ChatController::class, 'index']);
    Route::post('chat/conversations', [M\ChatController::class, 'store']);
    Route::get('chat/people', [M\ChatController::class, 'people']);
    Route::get('chat/pinned', [M\ChatController::class, 'pinned']);
    Route::get('chat/conversations/{id}', [M\ChatController::class, 'show'])->where($id);
    Route::put('chat/conversations/{id}', [M\ChatController::class, 'update'])->where($id);
    Route::delete('chat/conversations/{id}', [M\ChatController::class, 'destroy'])->where($id);
    Route::post('chat/conversations/{id}/pin', [M\ChatController::class, 'pin'])->where($id);
    Route::post('chat/conversations/{id}/unpin', [M\ChatController::class, 'unpin'])->where($id);
    Route::post('chat/conversations/{id}/read', [M\ChatController::class, 'markRead'])->where($id);
    Route::post('chat/conversations/{id}/members', [M\ChatController::class, 'addMembers'])->where($id);
    Route::delete('chat/conversations/{id}/members/{user_id}', [M\ChatController::class, 'removeMember'])->where($id + ['user_id' => '[0-9]+']);
    Route::get('chat/conversations/{id}/messages', [M\ChatMessageController::class, 'index'])->where($id);
    Route::post('chat/conversations/{id}/messages', [M\ChatMessageController::class, 'store'])->where($id);
    Route::delete('chat/conversations/{id}/messages/{message_id}', [M\ChatMessageController::class, 'destroy'])->where($id + ['message_id' => '[0-9]+']);
    Route::post('chat/conversations/{id}/messages/{message_id}/pin', [M\ChatMessageController::class, 'pin'])->where($id + ['message_id' => '[0-9]+']);
    Route::post('chat/conversations/{id}/messages/{message_id}/unpin', [M\ChatMessageController::class, 'unpin'])->where($id + ['message_id' => '[0-9]+']);

    // ---- 26. Shared ---------------------------------------------------------------------------------------------------------------
    Route::post('uploads', [M\UploadController::class, 'store'])->middleware('throttle:60,1');
    Route::get('roles', [M\RoleController::class, 'index']);
    Route::get('permissions', [M\RoleController::class, 'permissions']);
    Route::get('access', [M\RoleController::class, 'access']);
});
