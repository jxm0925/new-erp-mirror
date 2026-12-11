<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use DOMDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;
use ZipArchive;

/** 文档只在短期加密缓存中参与本轮推理，消息表仅保存文件元信息。 */
final class AiAttachmentService
{
    public function extract(UploadedFile $file): array
    {
        abort_unless($file->isValid() && $file->getSize() > 0 && $file->getSize() <= 5 * 1024 * 1024, 422, '请选择不超过 5MB 的有效文件。');
        $extension = strtolower($file->getClientOriginalExtension());
        $metadata = ['name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'type' => $extension, 'size' => $file->getSize(), 'oss_key' => null];
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return ['supported' => false, 'metadata' => $metadata, 'text' => '',
                'message' => '当前已接入 DeepSeek 文本推理模型，暂不支持直接识图；您可粘贴文字或上传 Word/Excel/TXT 文档，后续在第三方服务补配视觉模型后即可直接识图'];
        }
        abort_unless(in_array($extension, ['txt', 'md', 'csv', 'json', 'docx', 'xlsx', 'xls'], true), 422, '支持 Word、Excel、TXT、Markdown、CSV 和 JSON 文件。');
        $path = $file->getRealPath();
        try {
            if (in_array($extension, ['docx', 'xlsx'], true)) $this->inspectZip($path);
            $text = match ($extension) {
                'docx' => $this->word($path),
                'xlsx', 'xls' => $this->spreadsheet($path, $extension),
                default => $this->plainText($path),
            };
        } catch (Throwable) {
            abort(422, '文件无法安全解析，请检查文件格式、加密状态或减少文件内容。');
        }
        $text = trim(str_replace("\0", '', $text));
        abort_if($text === '', 422, '文件中没有可提取的文字，请使用包含文字的文档。');
        return ['supported' => true, 'metadata' => $metadata, 'text' => mb_substr($text, 0, 12000),
            'truncated' => mb_strlen($text) > 12000, 'message' => '文档文字仅参与本轮对话；Excel 最多读取前三张表的前 200 行、50 列。'];
    }

    public function store(UploadedFile $file, object $actor): array
    {
        $result = $this->extract($file);
        if (!$result['supported']) return $result;
        $id = (string) Str::uuid();
        // 固定文件缓存避免默认数据库缓存把文档正文写入数据库；缓存值加密且十分钟失效。
        Cache::store('file')->put('erp:ai:attachment:'.$id, Crypt::encryptString(json_encode([
            'owner' => (int) $actor->legacy_id, 'text' => $result['text'], 'metadata' => $result['metadata'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 600);
        return $result + ['extraction_id' => $id, 'expires_in' => 600];
    }

    public function forTurn(array $ids, object $actor): array
    {
        $texts = [];
        $metadata = [];
        foreach (array_unique($ids) as $id) {
            $encrypted = Cache::store('file')->get('erp:ai:attachment:'.$id);
            abort_unless(is_string($encrypted), 422, '附件文字已过期，请重新上传。');
            try { $row = json_decode(Crypt::decryptString($encrypted), true, 16, JSON_THROW_ON_ERROR); }
            catch (Throwable) { abort(422, '附件文字无法读取，请重新上传。'); }
            abort_unless((int) ($row['owner'] ?? 0) === (int) $actor->legacy_id, 403, '无权使用该附件。');
            $texts[] = '文件：'.$row['metadata']['name']."\n".$row['text'];
            $metadata[] = $row['metadata'];
        }
        return ['text' => mb_substr(implode("\n\n", $texts), 0, 12000), 'metadata' => $metadata];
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

    private function inspectZip(string $path): void
    {
        $zip = new ZipArchive();
        abort_unless($zip->open($path) === true, 422);
        try {
            abort_if($zip->numFiles > 2048, 422);
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                abort_unless($stat, 422);
                $total += $stat['size'];
                // 5MB 压缩包仍可能解开到 GB，先校验所有条目；禁止解压到磁盘或跟随外部关系。
                abort_if($stat['size'] > 16 * 1024 * 1024 || $total > 64 * 1024 * 1024, 422);
            }
        } finally { $zip->close(); }
    }

    private function word(string $path): string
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
            $lines = [];
            $size = 0;
            foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $paragraph) {
                $line = $paragraph->textContent;
                $lines[] = $line;
                $size += mb_strlen($line) + 1;
                if ($size > 12000) break;
            }
            return implode("\n", $lines);
        } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
    }

    private function spreadsheet(string $path, string $extension): string
    {
        // 固定 Reader，拒绝把伪装的 xls 当 HTML 读取；不执行公式、不加载图片和外部链接。
        $reader = IOFactory::createReader($extension === 'xlsx' ? 'Xlsx' : 'Xls');
        $reader->setReadDataOnly(true)->setReadEmptyCells(false);
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                return $row <= 200 && Coordinate::columnIndexFromString($columnAddress) <= 50;
            }
        });
        $reader->setLoadSheetsOnly(array_slice($reader->listWorksheetNames($path), 0, 3));
        $book = $reader->load($path);
        try {
            $text = '';
            foreach ($book->getAllSheets() as $sheet) {
                $text .= '['.$sheet->getTitle()."]\n";
                foreach ($sheet->getRowIterator(1, min(200, $sheet->getHighestDataRow())) as $row) {
                    $cells = $row->getCellIterator('A', 'AX');
                    $cells->setIterateOnlyExistingCells(true);
                    $values = [];
                    foreach ($cells as $cell) {
                        $value = $cell->getValue();
                        if ($cell->isFormula()) $value = $cell->getOldCalculatedValue() ?? '[公式未缓存]';
                        if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) $value = $value->getPlainText();
                        if (is_scalar($value) && (string) $value !== '') $values[] = $cell->getColumn().'='.mb_substr((string) $value, 0, 12000);
                    }
                    $text .= implode(' | ', $values)."\n";
                    if (mb_strlen($text) > 12000) return $text;
                }
            }
            return $text;
        } finally { $book->disconnectWorksheets(); }
    }
}
