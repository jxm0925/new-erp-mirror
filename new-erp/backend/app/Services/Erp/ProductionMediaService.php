<?php

namespace App\Services\Erp;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 生产和发货影像共用文件校验；上传不授予任何单据操作权限。 */
final class ProductionMediaService
{
    private const MEDIA_PATH = 'erp/production/media/\d{8}/([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})\.(?:jpg|png|gif|bmp|webp|mp4|mov)';

    public static function rules(string $field = 'media'): array
    {
        return [$field => 'nullable|array|max:9', $field.'.*' => 'array:type,url,path,poster_url,duration,size',
            $field.'.*.type' => 'required|in:image,video', $field.'.*.url' => 'required|url:http,https|max:1000',
            $field.'.*.path' => 'required|string|max:500',
            $field.'.*.poster_url' => ['nullable', 'string', 'max:1000', Rule::anyOf([
                ['url:http,https'], ['regex:#\A/storage/'.self::MEDIA_PATH.'\z#i'],
            ])],
            $field.'.*.duration' => 'nullable|numeric|min:0|max:86400', $field.'.*.size' => 'nullable|integer|min:1|max:104857600'];
    }

    public function upload(UploadedFile $file, object $actor): array
    {
        $mime = strtolower((string) $file->getMimeType());
        $image = str_starts_with($mime, 'image/');
        Validator::make(['file' => $file], ['file' => $image ? 'required|image|max:10240'
            : 'required|file|mimetypes:video/mp4,video/quicktime|max:102400'])->validate();
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/bmp' => 'bmp',
            'image/x-ms-bmp' => 'bmp', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/quicktime' => 'mov'];
        if (! isset($extensions[$mime])) $this->fail('不支持此文件类型，请选择图片或 MP4、MOV 视频。');
        $id = (string) Str::uuid();
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(
            config('erp.production_media_disk', env('ERP_PRODUCTION_MEDIA_DISK', 'oss')), 'public'
        );
        $path = UploadStorage::putFileAs($disk, 'erp/production/media/'.date('Ymd'), $file, $id.'.'.$extensions[$mime],
            $disk === 'oss' ? ['visibility' => 'public'] : []);
        $receiptPath = 'erp/production/media-receipts/'.$id.'.json';
        try {
            $media = ['type' => $image ? 'image' : 'video', 'url' => $this->url($path, $disk), 'path' => $path,
                'poster_url' => '', 'duration' => null, 'size' => (int) $file->getSize()];
            // 凭据始终留在私有盘，归属和原始磁盘都不能从客户端或当前上传配置推断。
            $saved = Storage::disk('local')->put($receiptPath, json_encode([
                'uploader_legacy_id' => (int) ($actor->legacy_id ?? $actor->id), 'mime' => $mime, 'disk' => $disk, 'media' => $media,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if (! $saved) $this->fail('影像上传凭据保存失败，请重试。');
        } catch (\Throwable $e) {
            UploadStorage::discard($disk, $path);
            UploadStorage::discard('local', $receiptPath);
            throw $e;
        }
        return $media;
    }

    public function normalize(array $media, object $actor, string $stage): array
    {
        Validator::make(['media' => $media], self::rules())->validate();
        // 凭据是文件，无法随报工事务加行锁。与清理端按上传人互斥，覆盖凭据校验至业务提交。
        if ($media && DB::transactionLevel() > 0) {
            DB::table('erp_legacy_admin_users')->where('legacy_id', $actor->legacy_id ?? $actor->id)
                ->sharedLock()->first(['legacy_id']);
        }
        $result = [];
        foreach ($media as $row) {
            $stored = $this->owned($row['path'], $actor);
            if ($stored['type'] !== $row['type']) $this->fail('影像类型与已上传文件不一致，请重新上传。');
            $stored['stage'] = $stage;
            if ($stored['type'] === 'video') {
                $stored['duration'] = isset($row['duration']) ? (float) $row['duration'] : null;
                if (! empty($row['poster_url'])) {
                    // 路径尾段仅用于定位凭据；域名、协议和前缀仍须与凭据指定磁盘生成的地址完全一致。
                    $posterUrl = $row['poster_url'];
                    $posterPath = self::mediaPath((string) parse_url($posterUrl, PHP_URL_PATH));
                    if ($posterPath === null) $this->fail('视频封面不是已上传的图片。');
                    $poster = $this->owned($posterPath, $actor);
                    if ($poster['type'] !== 'image') $this->fail('视频封面必须是图片。');
                    if (str_starts_with($posterUrl, '/storage/')) $posterUrl = request()->getSchemeAndHttpHost().$posterUrl;
                    if ($posterUrl !== $poster['url']) $this->fail('视频封面地址与已上传的图片不一致。');
                    $stored['poster_url'] = $poster['url'];
                }
            }
            $result[$stored['type'].'|'.$stored['path']] = $stored;
        }
        return array_values($result);
    }

    /** 只将旧 photos 补为图片；已有 media 的不同阶段记录保持原样。 */
    public static function forRead(array $media = [], array $photos = []): array
    {
        $result = array_values(array_filter($media, fn ($row) => is_array($row) && in_array($row['type'] ?? '', ['image', 'video'], true)));
        $key = function (array $row): string {
            $path = ltrim((string) (($row['path'] ?? '') ?: parse_url($row['url'] ?? '', PHP_URL_PATH)), '/');
            return ($row['type'] ?? 'image').'|'.(self::mediaPath($path) ?? preg_replace('#^storage/#', '', $path));
        };
        $known = array_fill_keys(array_map($key, $result), true);
        foreach ($photos as $url) {
            if (! is_string($url) || $url === '') continue;
            $row = ['type' => 'image', 'url' => $url, 'path' => '', 'poster_url' => '', 'duration' => null, 'size' => null];
            if (! isset($known[$key($row)])) $result[] = $row;
            $known[$key($row)] = true;
        }
        return $result;
    }

    private static function mediaPath(string $path): ?string
    {
        return preg_match('#(?:^|/)('.self::MEDIA_PATH.')\z#i', $path, $match) ? $match[1] : null;
    }

    private function owned(string $path, object $actor): array
    {
        if (! preg_match('#\A'.self::MEDIA_PATH.'\z#i', $path, $match))
            $this->fail('请选择通过影像入口上传的文件。');
        $receipt = Storage::disk('local')->get('erp/production/media-receipts/'.$match[1].'.json');
        $receipt = $receipt ? json_decode($receipt, true) : null;
        $disk = (string) ($receipt['disk'] ?? 'public');
        if (! isset($receipt['uploader_legacy_id']) || (int) $receipt['uploader_legacy_id'] !== (int) ($actor->legacy_id ?? $actor->id)
            || ($receipt['media']['path'] ?? null) !== $path || ! Storage::disk($disk)->exists($path))
            $this->fail('影像不属于当前上传人或已失效，请重新上传。');
        $receipt['media']['url'] = $this->url($path, $disk);
        return $receipt['media'];
    }

    private function url(string $path, string $disk = 'public'): string
    {
        return $disk === 'public' ? UploadStorage::publicUrl(request(), $path) : Storage::disk($disk)->url($path);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['media' => $message]);
    }
}
