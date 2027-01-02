<?php

use Illuminate\Support\Facades\Schedule;

// 上传时已做有界清理；空闲期没有新上传，仍由现有调度器回收最后一批过期原件和解析结果。
Schedule::call(fn () => app(\App\Services\Erp\Ai\AiAttachmentTempStore::class)->gc())
    ->name('ai-attachment-temp-gc')->everyFiveMinutes();

Schedule::call(fn () => app(\App\Services\Erp\ApprovalNotificationService::class)->sendDueReminders())
    ->name('approval-sla-reminders')->everyFiveMinutes()->withoutOverlapping();

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Services\Erp\DocumentNumberService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => app(DocumentNumberService::class)->expire())
    ->name('expire-unused-document-number-reservations')
    ->everyTenMinutes();

// 车间计时超过 4 小时没停的自动停止（忘了停、人走了）。
Schedule::call(fn () => app(\App\Services\Erp\Manufacturing\TaskService::class)->closeOverdueSessions())
    ->name('mfg-labor-auto-stop')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('crm:refresh-staff-tag-suggestions')
    ->weeklyOn(1, '02:30')->name('crm-staff-profile-ai-refresh')->withoutOverlapping();

Schedule::command('erp:payment-requests:sync-dingtalk --days=2')
    ->dailyAt('02:30')->timezone('Asia/Shanghai')->withoutOverlapping();

Schedule::command('erp:attendance:sync-dingtalk --days=7')
    ->dailyAt('08:05')->timezone('Asia/Shanghai')->withoutOverlapping();
