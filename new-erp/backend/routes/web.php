<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    $index = public_path('index.html');

    if (file_exists($index)) {
        return response()->file($index);
    }

    return view('welcome');
});

// 未建立 public/storage 链接时，公开文件请求会落入 Laravel 的私有盘签名路由。
// 只处理 ERP 公开目录下的按日上传文件，保留其他路径的签名校验和视频 Range 读取。
Route::get('storage/{publicFile}', function (string $publicFile) {
    $disk = Storage::disk('public');
    abort_unless($disk->fileExists($publicFile), 404);

    return response()->file($disk->path($publicFile), [
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
    ]);
})->where('publicFile', '(?:erp/production/(?:media|photos|drawings)|erp/master/(?:item|sku|product)-images|erp/sales-order|'
    .preg_quote(trim((string) config('erp.sales_order_attachment_prefix'), '/'), '#').')/[0-9]{8}/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+')
    ->withoutMiddleware('web')->name('erp.public-file');

Route::fallback(function () {
    $index = public_path('index.html');

    if (file_exists($index)) {
        return response()->file($index);
    }

    abort(404);
});

// 终极缓存清理探针
Route::get('/clear', function () {
    // 1. 清除 Laravel 框架层面的所有缓存
    Artisan::call('optimize:clear');
    
    // 2. 强制清除 PHP 底层的 OPcache 字节码缓存（极其关键）
    $opcache = false;
    if (function_exists('opcache_reset')) {
        opcache_reset();
        $opcache = true;
    }

    return response()->json([
        'code' => 200,
        'message' => '底层缓存核爆清理完成！',
        'opcache_cleared' => $opcache
    ]);
});
