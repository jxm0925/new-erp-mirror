<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class UploadStorage
{
    /** public 盘的 APP_URL 在开发环境可能是无端口的 localhost。OSS 地址始终由适配器生成。 */
    public static function publicUrl(Request $request, string $path): string
    {
        $url = Storage::disk('public')->url($path);
        return $request->getSchemeAndHttpHost().'/'.ltrim(parse_url($url, PHP_URL_PATH) ?: $url, '/');
    }

    /** 仅用于业务端生成唯一文件名的新上传，不能用于覆盖已有对象。 */
    public static function putFileAs(
        string $disk,
        string $directory,
        UploadedFile $file,
        string $name,
        array $options = [],
        bool $useStoreAs = false,
    ): string {
        try {
            $path = $useStoreAs
                ? $file->storeAs($directory, $name, $disk)
                : Storage::disk($disk)->putFileAs($directory, $file, $name, $options);
            if ($path) return $path;
        } catch (Throwable) {
            // 请求超时也可能已写入对象。按本次分配的唯一键清理，不转存其他盘或透传 SDK 报文。
        }

        self::discard($disk, trim($directory.'/'.$name, '/'));
        if ($disk === 'oss') abort(502, 'OSS 上传失败，请检查网络、访问凭据与存储空间权限后重试。');
        abort(500, '文件上传失败，请检查存储空间与写入权限后重试。');
    }

    /** 回滚与提交后清理逐个执行，某个对象删除失败不能中断其余清理或掩盖原业务异常。 */
    public static function discard(string $disk, string|array $paths): void
    {
        foreach ((array) $paths as $path) {
            if (!is_string($path) || $path === '') continue;
            try {
                if ($disk !== '' && Storage::disk($disk)->delete($path)) continue;
            } catch (Throwable) {
                // 只记录定位文件所需的信息。
            }
            Log::warning('业务文件清理失败，请核查存储权限和残留文件。', ['disk' => $disk, 'path' => $path]);
        }
    }
}
