<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use Illuminate\Filesystem\Filesystem;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final class AiPdfExtractor
{
    public function __construct(private readonly AiImageEncoder $encoder = new AiImageEncoder()) {}

    /** @return array{kind:string,text:string,page_count:int,truncated:bool,message:string,images:list<string>} */
    public function extract(string $path, int $maxChars, bool $allowScannedImages = true, int $maxScanPages = 3): array
    {
        $header = @file_get_contents($path, false, null, 0, 1024);
        abort_unless(is_string($header) && str_contains($header, '%PDF-'), 422, 'PDF 文件头无效，请检查文件格式。');

        $maxChars = max(1, $maxChars);
        $scanLimit = $allowScannedImages ? max(0, min(3, $maxScanPages)) : 0;
        try {
            // Smalot 的上限按单流生效，且在读取第一页前就会解压整本 PDF。
            // 每次解码都复核累计占用，留出建对象及编码所需的空间，避免多个小压缩流耗尽进程内存。
            $config = new class extends Config {
                public function getDecodeMemoryLimit(): int
                {
                    $limit = ini_parse_quantity(ini_get('memory_limit'));
                    if ($limit > 0 && memory_get_usage(true) + 40 * 1024 * 1024 > $limit) {
                        throw new \RuntimeException('PDF 解压超出可用内存。');
                    }
                    return 8 * 1024 * 1024;
                }
            };
            $config->setRetainImageContent($scanLimit > 0);
            $pages = (new Parser(['ignore_filter_decoding_errors' => false], $config))->parseFile($path)->getPages();
            $count = count($pages);
            [$text, $effective, $truncated] = $this->pageText($pages, $maxChars);
            if ($scanLimit > 0 && $effective < 40) {
                $images = $this->embeddedImages($pages, $scanLimit);
                // 简短信函没有内嵌图时仍应返回原文，不能因服务器安装了渲染工具就变成扫描件。
                if (!$images && $text === '') $images = $this->renderPages($path, min($scanLimit, $count));
                if ($images) {
                    $n = count($images);
                    return ['kind' => 'scanned_pdf', 'images' => $images, 'text' => '', 'page_count' => $count,
                        'truncated' => $n < $count, 'message' => "该 PDF 为扫描件，已提取前 {$n} 页图片用于 AI 识图。"];
                }
            }
            if ($text !== '') {
                return ['kind' => 'document', 'text' => $text, 'page_count' => $count, 'truncated' => $truncated,
                    'images' => [], 'message' => $truncated ? "PDF 共 {$count} 页，已截取前 {$maxChars} 字。" : "已提取 PDF 正文，共 {$count} 页。"];
            }
        } catch (Throwable) {
            // 不向调用端泄漏解析器异常中的原文、临时文件路径或加密信息。
        } finally {
            // Smalot 的页面和文档存在循环引用。压缩包连续处理多份 PDF 时及时释放已用完的流。
            unset($pages);
            gc_collect_cycles();
        }

        abort(422, $allowScannedImages
            ? '该 PDF 暂无可提取文字（可能为加密文档或纯矢量图纸），请解密后上传或截图作为图片上传。'
            : '该 PDF 为扫描件或无可提取文字，请直接通过上方『添加文档原件』原样保存到私有 OSS');
    }

    private function pageText(array $pages, int $maxChars): array
    {
        $text = '';
        $effective = 0;
        $truncated = false;
        $remaining = $maxChars;
        foreach ($pages as $index => $page) {
            if (!$page instanceof Page) continue;
            $line = mb_scrub($page->getText(), 'UTF-8');
            $line = preg_replace(['/\R/u', '/(?!\n)[\p{Cc}\p{Cf}]/u', '/\h+/u', '/ *\n */u', '/\n{3,}/u'],
                ["\n", ' ', ' ', "\n", "\n\n"], $line);
            $line = trim((string) $line);
            if ($line === '') continue;

            // 不能把页码标记计入有效文字，也不能把短正文截断后误认为扫描件。
            if ($effective < 40) $effective += mb_strlen(preg_replace('/\s+/u', '', $line));
            $block = ($text === '' ? '' : "\n\n").'--- 第 '.($index + 1)." 页 ---\n".$line;
            $length = mb_strlen($block);
            if ($length > $remaining) $truncated = true;
            if ($remaining > 0) $text .= $length > $remaining ? mb_substr($block, 0, $remaining) : $block;
            $remaining -= $length;
            if ($truncated && $effective >= 40) break;
        }
        return [$text, $effective, $truncated];
    }

    private function embeddedImages(array $pages, int $limit): array
    {
        $images = [];
        foreach (array_slice($pages, 0, $limit) as $page) {
            try {
                // 只选本页实际绘制的 Image。资源表可能被全书共享，且解析器会为同一张图创建多个别名。
                $draws = [];
                $matrix = [];
                foreach ($page->extractRawData() as $command) {
                    $operator = $command[PDFObject::OPERATOR];
                    if ($operator === 'cm') $matrix = preg_split('/\s+/', trim($command[PDFObject::COMMAND]));
                    if ($operator !== 'Do') continue;
                    $object = $page->getXObject($command[PDFObject::COMMAND]);
                    if ($object && $object->get('Subtype')->equals('Image')) $draws[] = [$object, $matrix];
                    $matrix = [];
                }
                // 一页只发最清晰的一张可解码图，避免页眉、章印挤占后续扫描页的名额。
                $area = static fn ($draw) => (float) $draw[0]->get('Width')->getContent() * (float) $draw[0]->get('Height')->getContent();
                usort($draws, static fn ($a, $b) => $area($b) <=> $area($a));
                foreach ($draws as [$image, $transform]) {
                    try {
                        $bytes = $this->imageBytes($image);
                        if (!$bytes || !($info = @getimagesizefromstring($bytes))) continue;
                        if (min($info[0], $info[1]) < 120 && (count($draws) !== 1 || !$this->fillsPage($page, $transform))) continue;
                        $images[] = $this->encoder->encode($bytes);
                        break;
                    } catch (Throwable) {
                        continue;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }
        return $images;
    }

    private function imageBytes(PDFObject $image): ?string
    {
        // DCTDecode 保留 JPEG，部分生成器也直接嵌入完整 PNG/WebP。均须再次检查真实格式并解码。
        $raw = $image->getContent();
        if (!$raw || !$image->get('Filter')->equals('FlateDecode') || @getimagesizefromstring($raw)) return $raw;

        // 规范的 PDF 常只保存 PNG 像素行。Smalot 已解压 Flate，只在行长、位深和颜色空间均明确时还原 PNG。
        $width = (int) $image->get('Width')->getContent();
        $height = (int) $image->get('Height')->getContent();
        $channels = match ($image->get('ColorSpace')->getContent()) {
            'DeviceRGB' => 3,
            'DeviceGray' => 1,
            default => 0,
        };
        if (!$channels || (int) $image->get('BitsPerComponent')->getContent() !== 8
            || min($width, $height) < 1 || max($width, $height) > 12000) return null;
        $stride = $width * $channels;
        $params = $image->get('DecodeParms');
        $predictor = method_exists($params, 'get') ? (int) $params->get('Predictor')->getContent() : 1;
        if ($predictor <= 1 && strlen($raw) === $stride * $height) {
            $rows = '';
            for ($i = 0; $i < $height; $i++) $rows .= "\0".substr($raw, $i * $stride, $stride);
        } elseif ($predictor >= 10 && $predictor <= 15 && strlen($raw) === ($stride + 1) * $height) {
            $rows = $raw;
        } else {
            return null;
        }
        $chunk = static fn (string $name, string $data) => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, $channels === 3 ? 2 : 0, 0, 0, 0))
            .$chunk('IDAT', gzcompress($rows, 2)).$chunk('IEND', '');
    }

    /** 低分辨率图片仅在独占页面且绘制范围覆盖整页时视作扫描页，小图标和印章仍按 120px 过滤。 */
    private function fillsPage(Page $page, array $matrix): bool
    {
        if (count($matrix) !== 6) return false;
        $box = $page->get('MediaBox');
        if (!$page->has('MediaBox')) $box = $page->get('Parent')->get('MediaBox');
        $coords = $box->getDetails(false);
        if (count($coords) !== 4) return false;
        [$x, $y, $right, $top] = $coords;
        [$a, $b, $c, $d, $e, $f] = array_map('floatval', $matrix);
        return min($e, $e + $a, $e + $c, $e + $a + $c) <= $x + 1
            && min($f, $f + $b, $f + $d, $f + $b + $d) <= $y + 1
            && max($e, $e + $a, $e + $c, $e + $a + $c) >= $right - 1
            && max($f, $f + $b, $f + $d, $f + $b + $d) >= $top - 1;
    }

    private function renderPages(string $path, int $limit): array
    {
        $bin = (new ExecutableFinder())->find('pdftoppm');
        $path = realpath($path);
        if (!$bin || !$path || $limit < 1) return [];
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'erp-pdf-'.bin2hex(random_bytes(16));
        if (!@mkdir($dir, 0700)) return [];
        try {
            $process = new Process([$bin, '-f', '1', '-l', (string) $limit, '-scale-to', '1600',
                '-png', '--', $path, $dir.DIRECTORY_SEPARATOR.'page']);
            $process->setTimeout(15)->disableOutput()->run();
            if (!$process->isSuccessful()) return [];
            $images = [];
            foreach (glob($dir.DIRECTORY_SEPARATOR.'page-*.png') ?: [] as $png) {
                if (is_link($png) || filesize($png) > 12 * 1024 * 1024) continue;
                $images[] = $this->encoder->encode(file_get_contents($png));
                if (count($images) >= $limit) break;
            }
            return $images;
        } finally {
            (new Filesystem())->deleteDirectory($dir);
        }
    }
}
