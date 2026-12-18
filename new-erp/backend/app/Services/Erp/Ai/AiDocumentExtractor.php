<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use DOMDocument;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;
use ZipArchive;

/** 对话、个人索引和压缩包共用相同的真实格式校验和只读解析器。 */
final class AiDocumentExtractor
{
    private const IMAGE_MIMES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const DOCUMENTS = ['txt', 'md', 'csv', 'json', 'docx', 'xlsx', 'xls', 'pdf'];

    public function __construct(private readonly AiPdfExtractor $pdf, private readonly AiImageEncoder $images) {}

    public static function supports(string $extension): bool
    {
        return isset(self::IMAGE_MIMES[$extension]) || in_array($extension, self::DOCUMENTS, true);
    }

    public function extract(string $path, string $extension, int $maxChars, bool $allowImages, bool $archive = false): array
    {
        if ($extension === 'pdf') {
            $data = $this->pdf->extract($path, $maxChars, $allowImages);
            $data['images'] = array_map(static fn (string $url) => ['data_url' => $url], $data['images'] ?? []);
            return $data;
        }
        if (isset(self::IMAGE_MIMES[$extension])) {
            abort_unless($allowImages, 422, '图片请通过媒体附件上传。');
            $image = $this->images->prepare(file_get_contents($path), self::IMAGE_MIMES[$extension]);
            return ['kind' => 'image', 'text' => '', 'images' => [$image], 'truncated' => false,
                'width' => $image['width'], 'height' => $image['height'], 'message' => '请在 10 分钟内发送。图片仅参与本轮识别，发送后按配置归档原件。'];
        }
        abort_unless(in_array($extension, self::DOCUMENTS, true), 422,
            '支持 TXT、MD、CSV、JSON、PDF、DOCX、XLSX、XLS 文档。'.($allowImages ? '对话也支持 JPG、JPEG、PNG、WebP 图片和 ZIP、RAR 压缩包。' : ''));
        try {
            if (in_array($extension, ['docx', 'xlsx'], true)) AiPersonalMediaService::validateOfficeArchive($path, $extension);
            $text = match ($extension) {
                'docx' => $this->word($path, $maxChars),
                'xlsx', 'xls' => $this->spreadsheet($path, $extension, $maxChars, $archive),
                default => $this->plainText($path),
            };
        } catch (Throwable) {
            abort(422, '文件无法安全解析，请检查文件格式、加密状态或减少文件内容。');
        }
        $text = trim(str_replace("\0", '', $text));
        abort_if($text === '', 422, '文件中没有可提取的文字，请使用包含文字的文档。');
        return ['kind' => 'document', 'text' => mb_substr($text, 0, $maxChars), 'images' => [],
            'truncated' => mb_strlen($text) > $maxChars, 'message' => '文档文字仅参与本轮对话；Excel 最多读取前三张表的前 200 行、50 列。'];
    }

    private function plainText(string $path): string
    {
        $text = file_get_contents($path);
        if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3);
        if (str_starts_with($text, "\xFF\xFE")) return mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE');
        if (str_starts_with($text, "\xFE\xFF")) return mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
        abort_unless(mb_check_encoding($text, 'UTF-8') && !str_contains($text, "\0"), 422, '文本请保存为 UTF-8 编码。');
        return $text;
    }

    private function word(string $path, int $maxChars): string
    {
        $zip = new ZipArchive();
        abort_unless($zip->open($path) === true, 422);
        try { $xml = $zip->getFromName('word/document.xml'); }
        finally { $zip->close(); }
        abort_unless(is_string($xml) && stripos($xml, '<!DOCTYPE') === false && stripos($xml, '<!ENTITY') === false, 422);
        $old = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            abort_unless($dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT), 422);
            $text = '';
            $size = 0;
            foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $paragraph) {
                $line = $text === '' ? ltrim($paragraph->textContent) : $paragraph->textContent;
                if ($text === '' && $line === '') continue;
                $text .= $line."\n";
                // 最后一个换行会被 trim，需读到实际超限的字符才能标记截断。
                $lineLength = mb_strlen(rtrim($line));
                if ($lineLength > 0 && $size + $lineLength > $maxChars) break;
                $size += mb_strlen($line) + 1;
            }
            return $text;
        } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
    }

    private function spreadsheet(string $path, string $extension, int $maxChars, bool $archive): string
    {
        // 固定 Reader，拒绝把伪装的 xls 当 HTML 读取；不执行公式、不加载图片和外部链接。
        $reader = IOFactory::createReader($extension === 'xlsx' ? 'Xlsx' : 'Xls');
        $reader->setReadDataOnly(true)->setReadEmptyCells(false);
        $reader->setReadFilter(new class($archive) implements IReadFilter {
            private int $cells = 0;

            public function __construct(private readonly bool $archive) {}

            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                // 包内需连续读到 5 万字。限制实际加载的单元格，避免稀疏表的虚高行号耗尽内存。
                if ($this->archive) return ++$this->cells <= 50001;
                return $row <= 200 && Coordinate::columnIndexFromString($columnAddress) <= 50;
            }
        });
        if (!$archive) $reader->setLoadSheetsOnly(array_slice($reader->listWorksheetNames($path), 0, 3));
        $book = $reader->load($path);
        try {
            $text = '';
            $length = 0;
            foreach ($book->getAllSheets() as $sheet) {
                $heading = '['.$sheet->getTitle()."]\n";
                $text .= $heading;
                $length += mb_strlen($heading);
                $row = null;
                foreach ($sheet->getCoordinates() as $coordinate) {
                    $cell = $sheet->getCell($coordinate);
                    $value = $cell->getValue();
                    if ($cell->isFormula()) $value = $cell->getOldCalculatedValue() ?? '[公式未缓存]';
                    if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) $value = $value->getPlainText();
                    if (!is_scalar($value) || (string) $value === '') continue;
                    $separator = $row === null ? '' : ($row === $cell->getRow() ? ' | ' : "\n");
                    $row = $cell->getRow();
                    $part = $separator.$cell->getColumn().'='.mb_substr((string) $value, 0, $maxChars + 1);
                    $text .= $part;
                    $length += mb_strlen($part);
                    if ($length > $maxChars) return $text;
                }
                $text .= "\n";
                ++$length;
            }
            return $text;
        } finally { $book->disconnectWorksheets(); }
    }
}
