<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Admin\AuditController as AdminAuditController;
use App\Http\Controllers\Admin\InstanceController as AdminInstanceController;
use App\Http\Controllers\Admin\QueueController as AdminQueueController;
use App\Http\Controllers\Admin\ScreenController as AdminScreenController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\DeployController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\InstanceBackupController;
use App\Http\Controllers\InstanceController;
use App\Http\Controllers\InstanceDiskController;
use App\Http\Controllers\InstanceHealthController;
use App\Http\Controllers\InstanceHoldController;
use App\Http\Controllers\InstanceLogController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('instances.index')
        : redirect()->route('login');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/activity', [ActivityController::class, 'index'])->name('activity.index');
    Route::get('/changelog', [ChangelogController::class, 'index'])->name('changelog.index');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');

    Route::get('/instances', [InstanceController::class, 'index'])->name('instances.index');
    Route::get('/instances/{instance}', [InstanceController::class, 'show'])->name('instances.show');
    Route::get('/instances/{instance}/health', [InstanceHealthController::class, 'show'])
        ->middleware('throttle:30,1')
        ->name('instances.health');
    Route::get('/instances/{instance}/backups', [InstanceBackupController::class, 'index'])
        ->middleware('throttle:30,1')
        ->name('instances.backups.index');
    Route::get('/instances/{instance}/disk/dependencies', [InstanceDiskController::class, 'dependencies'])
        ->middleware('throttle:10,1')
        ->name('instances.disk.dependencies');
    Route::get('/instances/{instance}/log', [InstanceLogController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('instances.log.show');
    Route::delete('/instances/{instance}/log', [InstanceLogController::class, 'destroy'])
        ->middleware('throttle:10,1')
        ->name('instances.log.destroy');
    Route::get('/instances/{instance}/branches', [BranchController::class, 'index'])->name('instances.branches.index');
    Route::post('/instances/{instance}/branches/refresh', [BranchController::class, 'refresh'])->name('instances.branches.refresh');
    Route::post('/instances/{instance}/deploy', [DeployController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('instances.deploy');
    Route::post('/instances/{instance}/hold', [InstanceHoldController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('instances.hold.store');
    Route::delete('/instances/{instance}/hold', [InstanceHoldController::class, 'destroy'])
        ->middleware('throttle:20,1')
        ->name('instances.hold.destroy');
    Route::post('/instances/{instance}/restore', [DeployController::class, 'restore'])
        ->middleware('throttle:10,1')
        ->name('instances.restore');
    Route::post('/instances/{instance}/rollback', [DeployController::class, 'rollback'])
        ->middleware('throttle:10,1')
        ->name('instances.rollback');

    // scopeBindings: деплой ищется среди деплоев этого инстанса, чужой id даёт 404.
    Route::scopeBindings()->group(function () {
        Route::get('/instances/{instance}/deployments/{deployment}', [DeploymentController::class, 'show'])
            ->name('instances.deployments.show');
        Route::get('/instances/{instance}/deployments/{deployment}/commits', [DeploymentController::class, 'commits'])
            ->middleware('throttle:30,1')
            ->name('instances.deployments.commits');
        Route::post('/instances/{instance}/deployments/{deployment}/cancel', [DeploymentController::class, 'cancel'])
            ->name('instances.deployments.cancel');
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('audit', [AdminAuditController::class, 'index'])->name('audit.index');
        Route::get('queues', [AdminQueueController::class, 'index'])->name('queues.index');
        Route::get('screens', [AdminScreenController::class, 'index'])->name('screens.index');
        Route::post('screens', [AdminScreenController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('screens.store');
        Route::delete('screens', [AdminScreenController::class, 'destroy'])
            ->middleware('throttle:10,1')
            ->name('screens.destroy');
        Route::post('queues/failed/{uuid}/retry', [AdminQueueController::class, 'retry'])->name('queues.retry');
        Route::delete('queues/failed/{uuid}', [AdminQueueController::class, 'forget'])->name('queues.forget');
        Route::get('instances/{instance}/env', [AdminInstanceController::class, 'env'])->name('instances.env');
        Route::post('instances/{instance}/env', [AdminInstanceController::class, 'createEnv'])->name('instances.env.store');
        Route::put('instances/{instance}/env', [AdminInstanceController::class, 'updateEnv'])->name('instances.env.update');
        Route::post('instances/{instance}/env/keys', [AdminInstanceController::class, 'storeEnvKey'])
            ->name('instances.env.keys.store');
        Route::delete('instances/{instance}/env/keys/{key}', [AdminInstanceController::class, 'destroyEnvKey'])
            ->name('instances.env.keys.destroy');
        Route::post('instances/{instance}/caches/clear', [AdminInstanceController::class, 'clearCaches'])
            ->middleware('throttle:10,1')
            ->name('instances.caches.clear');
        Route::get('instances/{instance}/duplicate', [AdminInstanceController::class, 'duplicate'])->name('instances.duplicate');
        Route::post('instances/{instance}/clone', [AdminInstanceController::class, 'clone'])->name('instances.clone');
        Route::resource('instances', AdminInstanceController::class)->except(['show']);
        Route::resource('users', AdminUserController::class)->except(['show']);
    });
});

require __DIR__.'/auth.php';
