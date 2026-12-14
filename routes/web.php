<?php

use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\MoodController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ProductivityReportController;
use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\StudentMonitoringController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\StudyPlannerController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\PenguinController;
use App\Http\Controllers\AdminStudentController;
use App\Http\Controllers\AdminStudentImportController;
use App\Http\Controllers\AdminStudentInvitationController;
use App\Http\Controllers\AdminEmotionController;
use App\Http\Controllers\AdminNotificationController;
use App\Http\Controllers\AdminProfileController;

Route::middleware(['auth', 'active-account', 'verified', 'demo.student', 'student.mood.checked'])->group(function () {

    Route::resource('tasks', TaskController::class);

    Route::patch('/tasks/{task}/complete', 
        [TaskController::class, 'complete']
    )->name('tasks.complete');

});

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'active-account', 'verified', 'demo.student', 'student.mood.checked'])
    ->name('dashboard');

Route::middleware(['auth', 'active-account', 'verified', 'demo.student', 'student.mood.checked'])->group(function () {
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');
    Route::get('/my-penguin', [PenguinController::class, 'index'])
    ->name('penguin');
});

Route::middleware(['auth', 'active-account', 'verified', 'demo.student', 'student.mood.checked'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'active-account', 'verified', 'role:student', 'demo.student', 'student.mood.checked'])->group(function () {
    Route::get('/study-planner', [StudyPlannerController::class, 'index'])->name('study-planner.index');
    Route::post('/study-planner/preview', [StudyPlannerController::class, 'preview'])->name('study-planner.preview');

    Route::patch('/profile/emotion-reminder', [ProfileController::class, 'updateEmotionReminder'])
        ->name('profile.emotion-reminder.update');
});

Route::middleware(['auth', 'active-account', 'verified', 'role:student', 'demo.student'])->group(function () {
    Route::get('/moods/create', [MoodController::class, 'create'])->name('moods.create');
    Route::post('/moods', [MoodController::class, 'store'])->name('moods.store');
});

Route::middleware(['auth', 'active-account', 'verified', 'demo.student', 'student.mood.checked'])->group(function () {
    Route::resource('moods', MoodController::class)->except(['create', 'store']);
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
});

Route::middleware(['auth', 'active-account', 'verified', 'role:admin'])->group(function () {

    Route::get('/admin/dashboard', [AdminController::class, 'dashboard'])
        ->middleware('demo.safe')->name('admin.dashboard');

    Route::get('/admin/reports', [AdminReportController::class, 'index'])->middleware('demo.safe')->name('admin.reports.index');
    Route::get('/admin/reports/print', [AdminReportController::class, 'print'])->middleware('demo.safe')->name('admin.reports.print');
    Route::get('/admin/reports/excel', [AdminReportController::class, 'excel'])->middleware('demo.safe')->name('admin.reports.excel');

    Route::get('/admin/reports/students', [StudentMonitoringController::class, 'index'])->middleware('demo.safe')->name('admin.reports.students.index');
    Route::get('/admin/reports/students/{student}', [StudentMonitoringController::class, 'show'])->whereNumber('student')->middleware('demo.safe')->name('admin.reports.students.show');
    Route::get('/admin/reports/students/{student}/print', [StudentMonitoringController::class, 'print'])->whereNumber('student')->middleware('demo.safe')->name('admin.reports.students.print');
    Route::get('/admin/reports/students/{student}/excel', [StudentMonitoringController::class, 'excel'])->whereNumber('student')->middleware('demo.safe')->name('admin.reports.students.excel');

    Route::get('/admin/productivity', [ProductivityReportController::class, 'index'])->middleware('demo.safe')
        ->name('admin.productivity');

    Route::get('/admin/students', [AdminStudentController::class, 'index'])
    ->name('admin.students.index');

Route::get('/admin/students/create', [AdminStudentController::class, 'create'])
    ->middleware('demo.onboarding')->name('admin.students.create');

Route::post('/admin/students', [AdminStudentController::class, 'store'])
    ->middleware('demo.onboarding')->name('admin.students.store');

    Route::prefix('/admin/students/import')->name('admin.students.import.')->middleware('demo.onboarding')->controller(AdminStudentImportController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/template', 'template')->name('template');
        Route::get('/template.xlsx', 'excelTemplate')->name('template.xlsx');
        Route::post('/preview', 'preview')->middleware('throttle:10,1')->name('preview');
        Route::post('/errors', 'errors')->middleware('throttle:10,1')->name('errors');
        Route::post('/confirm', 'confirm')->middleware('throttle:10,1')->name('confirm');
    });

Route::get('/admin/students/{user}', [AdminStudentController::class, 'show'])
    ->middleware('demo.safe')->name('admin.students.show');

    Route::delete('/admin/students/{user}', [AdminStudentController::class, 'destroy'])
        ->middleware('demo.onboarding')->name('admin.students.destroy');

    Route::get('/admin/emotions', [AdminEmotionController::class, 'index'])->middleware('demo.safe')->name('admin.emotions.index');
    Route::get('/admin/emotions/{user}', [AdminEmotionController::class, 'show'])->middleware('demo.safe')->name('admin.emotions.show');

        Route::post('/admin/students/{user}/activation-invitation', [AdminStudentInvitationController::class, 'store'])
        ->middleware(['demo.onboarding', 'throttle:10,1'])->name('admin.students.activation-invitation');

    Route::get('/admin/students/{user}/edit', [AdminStudentController::class, 'edit'])
    ->middleware('demo.onboarding')->name('admin.students.edit');

Route::patch('/admin/students/{user}', [AdminStudentController::class, 'update'])
    ->middleware('demo.onboarding')->name('admin.students.update');

    Route::get('/admin/notifications', [AdminNotificationController::class, 'index'])->name('admin.notifications.index');
    Route::get('/admin/notifications/create', [AdminNotificationController::class, 'create'])->name('admin.notifications.create');
    Route::post('/admin/notifications', [AdminNotificationController::class, 'store'])->name('admin.notifications.store');

    Route::get('/admin/profile', [AdminProfileController::class, 'edit'])->name('admin.profile.edit');
    Route::patch('/admin/profile', [AdminProfileController::class, 'update'])
        ->middleware('demo.onboarding')->name('admin.profile.update');

});

require __DIR__.'/auth.php';
