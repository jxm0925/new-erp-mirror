<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

/** 对话图片、压缩包图片和 PDF 扫描页共用同一套像素与编码预算。 */
final class AiImageEncoder
{
    public function encode(#[\SensitiveParameter] string $bytes): string
    {
        return $this->prepare($bytes)['data_url'];
    }

    /** @return array{mime:string, data_url:string, width:int, height:int} */
    public function prepare(#[\SensitiveParameter] string $bytes, ?string $expectedMime = null): array
    {
        $header = @getimagesizefromstring($bytes);
        $mime = $header['mime'] ?? null;
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            && ($expectedMime === null || $expectedMime === $mime)
            && (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === $mime, 422, '图片格式无效或与扩展名不符。');
        [$width, $height] = $header;
        abort_if(min($width, $height) <= 0 || max($width, $height) > 12000 || $width * $height > 40000000,
            422, '图片尺寸无效，单边不得超过 12000 像素，总像素不得超过 4000 万。');

        // PDF 内嵌流即使尺寸很小也要经过真实解码、重新编码，避免将尾随的非图片内容发往模型。
        if (extension_loaded('gd')) {
            [$bytes, $mime, $width, $height] = $this->resize($bytes, $mime, $width, $height);
        } else {
            abort_if($expectedMime === null || max($width, $height) > 1600 || strlen($bytes) > 1536 * 1024,
                422, '当前环境无法解码或缩放此图片，请先转换为不超过 1600 像素、1.5 MB 的图片。');
        }

        return ['mime' => $mime, 'data_url' => 'data:'.$mime.';base64,'.base64_encode($bytes), 'width' => $width, 'height' => $height];
    }

    private function resize(#[\SensitiveParameter] string $bytes, string $mime, int $width, int $height): array
    {
        // GD 的真彩色源图每像素至少占 4 字节，另为目标画布和编码预留空间。
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        abort_if($limit > 0 && memory_get_usage(true) + $width * $height * 5 + 24 * 1024 * 1024 > $limit,
            422, '图片解码所需内存过大，请先缩小图片。');
        $source = @imagecreatefromstring($bytes);
        abort_unless($source && imagesx($source) === $width && imagesy($source) === $height,
            422, '图片无法解码，请检查文件格式或转换后再上传。');

        // PNG 优先保留透明通道，超出预算时改为白底 JPEG，避免黑底遮住文字。
        $attempts = [['image/jpeg', 1600], ['image/jpeg', 1280], ['image/jpeg', 1024], ['image/jpeg', 800]];
        if ($mime !== 'image/jpeg') array_unshift($attempts, ['image/png', 1600]);
        foreach ($attempts as [$format, $maxSide]) {
            $scale = min(1, $maxSide / max($width, $height));
            $w = max(1, (int) round($width * $scale));
            $h = max(1, (int) round($height * $scale));
            $target = imagecreatetruecolor($w, $h);
            abort_unless($target, 422, '图片无法缩放，请先缩小图片。');
            $png = $format === 'image/png';
            if ($png) {
                imagealphablending($target, false);
                imagesavealpha($target, true);
            } else {
                imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
            }
            abort_unless(imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height), 422, '图片缩放失败。');
            ob_start();
            try {
                $ok = $png ? @imagepng($target) : @imagejpeg($target, null, 82);
                $encoded = ob_get_contents();
            } finally {
                ob_end_clean();
                unset($target);
            }
            if ($ok && is_string($encoded) && $encoded !== '' && strlen($encoded) <= 1536 * 1024) {
                return [$encoded, $format, $w, $h];
            }
        }
        abort(422, '图片无法压缩至 1.5MB 以内，请缩小后重新上传。');
    }
}
