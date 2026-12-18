<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\{ExecutableFinder, Process};
use Throwable;
use ZipArchive;

/** 仅在工作台本轮挂载。包内路径只做展示和精确选取，绝不拼成本地文件名。 */
final class AiArchiveService
{
    private const MAX_BYTES = 30 * 1024 * 1024;
    private const MAX_ENTRIES = 200;
    private const MAX_MEMBER = 15 * 1024 * 1024;
    private const MAX_TOTAL = 100 * 1024 * 1024;
    private const MAX_DEPTH = 5;
    private const MAX_CHARS = 50000;
    private const RAR_TIMEOUT = 30;
    private const ENCRYPTED = '暂不支持加密压缩包，请先在本地解压后上传';
    private const INVALID = '压缩包目录不完整或格式异常，请在本地解压后重新打包。';
    private const TOO_MANY = '压缩包最多包含 200 个条目，请先在本地解压整理后分批上传。';

    public function __construct(
        private readonly AiDocumentExtractor $extractor,
        private readonly AiToolOutput $output,
        private readonly AiAttachmentTempStore $temp,
    ) {}

    public function store(UploadedFile $file, object $actor): array
    {
        $owner = (int) ($actor->legacy_id ?? 0);
        abort_unless($owner > 0, 403);
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($ext, ['zip', 'rar'], true) && $file->isValid() && $file->getSize() > 0, 422, '请选择有效的 ZIP 或 RAR 文件。');
        abort_if($file->getSize() > self::MAX_BYTES, 422, '压缩包超出在线分析上限（30 MB），请先在本地电脑解压整理后分批上传。');
        $path = $file->getRealPath();
        $id = (string) Str::uuid();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'erp-ai-'.$id;
        abort_unless(@mkdir($dir, 0700), 503, '压缩包临时目录不可用。');
        $target = $dir.DIRECTORY_SEPARATOR.'member';
        $files = [];
        $skipped = 0;
        $zip = null;
        try {
            if ($ext === 'zip') {
                $entries = $this->zipEntries($path, $zip);
            } else {
                // 分文件输出避免在本机恢复不可信目录。列表和后续所有解压进程共用一个超时。
                $deadline = microtime(true) + self::RAR_TIMEOUT;
                [$bin, $unrar, $entries] = $this->rarEntries($path, $deadline);
            }
            $total = 0;
            // 先检查全部声明大小和加密标志，再打开任何一份文件，包括超过 30 份的尾部条目。
            foreach ($entries as $entry) {
                abort_if($entry['encrypted'], 422, self::ENCRYPTED);
                $total += $entry['size'];
                abort_if($entry['size'] < 0 || $entry['size'] > self::MAX_MEMBER || $total > self::MAX_TOTAL,
                    422, '压缩包内单个文件不得超过 15 MB，解压总量不得超过 100 MB，请在本地解压整理后分批上传。');
            }
            foreach ($entries as $entry) {
                if ($entry['directory']) continue;
                $name = str_replace('\\', '/', $entry['name']);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (count($files) >= AiAttachmentTempStore::MAX_MEMBERS || !$entry['size'] || $entry['link'] || !$this->safePath($name)
                    || !AiDocumentExtractor::supports($extension)) {
                    ++$skipped;
                    continue;
                }
                try {
                    $out = fopen($target, 'xb');
                    try {
                        if ($zip) {
                            $stream = $zip->getStreamIndex($entry['index']);
                            abort_unless($stream, 422, self::INVALID);
                            try {
                                // 同时限制实际字节数，不信任可伪造的中央目录大小。
                                $written = stream_copy_to_stream($stream, $out, $entry['size'] + 1);
                                abort_unless($written === $entry['size'] && feof($stream), 422, self::INVALID);
                            } finally { fclose($stream); }
                        } else {
                            $args = $unrar ? ['p', '-inul', '-p-'] : ['x', '-so', '-spd', '-p-', '-bd', '-bsp0'];
                            $this->runRar([$bin, ...$args, '--', $path, $entry['name']], $deadline, $out, $entry['size']);
                        }
                    } finally { fclose($out); }
                    if ($zip) abort_unless(hash_file('crc32b', $target) === sprintf('%08x', $entry['crc']), 422, self::INVALID);
                    try {
                        $data = $this->extractor->extract($target, $extension, self::MAX_CHARS, true, true);
                    } catch (HttpExceptionInterface $e) {
                        // 单个文档损坏、无法解密或无正文时继续处理其余文件，不吞掉缓存或系统错误。
                        if ($e->getStatusCode() !== 422) throw $e;
                        ++$skipped;
                        continue;
                    }
                    $index = count($files);
                    // 整篇脱敏后再分页，避免偏移量跨过凭证字段名而泄漏字段值。
                    $text = mb_substr($this->output->sanitizeSecretsOnly($data['text']), 0, self::MAX_CHARS);
                    $info = ['file_index' => $index, 'path' => $this->output->sanitizeSecretsOnly($name),
                        'kind' => $data['kind'], 'ext' => $extension, 'size_bytes' => $entry['size'], 'char_count' => mb_strlen($text),
                        'page_count' => $data['page_count'] ?? null, 'image_count' => count($data['images']), 'truncated' => $data['truncated']];
                    $this->temp->putMember($id, $owner, $index, ['file' => $info, 'text' => $text, 'images' => $data['images']]);
                    $files[] = $info;
                    unset($data);
                } finally {
                    if (is_file($target)) unlink($target);
                    clearstatcache(true, $target);
                }
            }
            abort_unless($files, 422, '压缩包内没有可安全分析的文件，请检查文件类型、路径及加密状态。');
            $counts = ['file_count' => count($files), 'skipped_count' => $skipped];
            $metadata = ['name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
                'type' => $ext, 'size' => $file->getSize(), 'oss_key' => null, 'kind' => 'archive'] + $counts;
            $manifest = ['archive_id' => $id, 'name' => $metadata['name'], 'metadata' => $metadata, 'files' => $files] + $counts;
            $this->temp->put($id, $owner, $manifest, $file->get());
            return $manifest + ['extraction_id' => $id, 'expires_in' => AiAttachmentTempStore::ARCHIVE_TTL, 'supported' => true, 'kind' => 'archive',
                'text' => '', 'truncated' => false, 'message' => '已加载 '.count($files).' 份文件，跳过 '.$skipped.' 项。请在 30 分钟内发送，发送后按配置归档原件。'];
        } catch (Throwable $e) {
            $this->temp->delete($id, $owner);
            if ($e instanceof HttpExceptionInterface) throw $e;
            abort(422, self::INVALID);
        } finally {
            if ($zip) $zip->close();
            rmdir($dir);
        }
    }

    private function safePath(string $path): bool
    {
        if (!mb_check_encoding($path, 'UTF-8') || mb_strlen($path) > 512 || preg_match('~[\p{Cc}\p{Cf}:*?]|^[/@-]~u', $path)) return false;
        $parts = explode('/', $path);
        if (count($parts) > self::MAX_DEPTH) return false;
        foreach ($parts as $part) {
            if (in_array(strtolower($part), ['', '.', '..', '__macosx', '.ds_store', 'thumbs.db'], true)
                || str_starts_with($part, '~$') || rtrim($part, ". ") !== $part) return false;
        }
        return true;
    }

    public function manifest(string $archiveId, object $actor): array
    {
        $manifest = $this->temp->get($archiveId, (int) $actor->legacy_id);
        abort_unless(($manifest['metadata']['kind'] ?? null) === 'archive', 422, '压缩包编号无效。');
        return $manifest;
    }

    public function readDocument(string $archiveId, int $fileIndex, object $actor, int $offset = 0, int $limit = 8000): array
    {
        $row = $this->temp->get($archiveId, (int) $actor->legacy_id, $fileIndex);
        abort_unless($row['file']['kind'] === 'document', 422, '请改用 ai_archive_inspect_image 查看图片或扫描件。');
        abort_if($offset < 0 || $offset >= $row['file']['char_count'] || $limit < 1 || $limit > 8000, 422, '正文偏移量无效或每次读取超过 8000 字。');
        $text = mb_substr($row['text'], $offset, $limit);
        $next = $offset + mb_strlen($text);
        $more = $next < $row['file']['char_count'];
        return $row['file'] + ['text' => $text, 'offset' => $offset, 'has_more' => $more, 'next_offset' => $more ? $next : null];
    }

    public function getImages(string $archiveId, int $fileIndex, object $actor): array
    {
        $row = $this->temp->get($archiveId, (int) $actor->legacy_id, $fileIndex);
        abort_unless($row['images'], 422, '请改用 ai_archive_read_file 读取正文。');
        return $row['images'];
    }

    /**
     * libzip 的 statIndex 不暴露语言位，默认文件名还可能已按 CP437 转过一次。
     * 从 EOCD 定位中央目录，按序核对原始名称和本地头，按索引取流，不用转码后的名称反查。
     */
    private function zipEntries(string $path, ?ZipArchive &$zip): array
    {
        $handle = fopen($path, 'rb');
        try {
            $length = filesize($path);
            $tail = min($length, 65535 + 22);
            fseek($handle, -$tail, SEEK_END);
            $buffer = fread($handle, $tail);
            $end = strrpos($buffer, "PK\x05\x06");
            abort_if($end === false || $end + 22 > $tail, 422, self::INVALID);
            $dir = unpack('vdisk/vstart/vcount/vtotal/Vsize/Voffset/vcomment', $buffer, $end + 4);
            abort_if($dir['total'] > self::MAX_ENTRIES, 422, self::TOO_MANY);
            abort_unless(!$dir['disk'] && !$dir['start'] && $dir['count'] === $dir['total']
                && $end + 22 + $dir['comment'] === $tail && $dir['offset'] + $dir['size'] === $length - $tail + $end, 422, self::INVALID);
            $reader = new ZipArchive();
            abort_unless($reader->open($path, ZipArchive::RDONLY) === true, 422, self::INVALID);
            $zip = $reader;
            abort_unless($zip->numFiles === $dir['total'], 422, self::INVALID);
            $position = $dir['offset'];
            $entries = [];
            for ($i = 0; $i < $dir['total']; ++$i) {
                fseek($handle, $position);
                $header = fread($handle, 46);
                abort_unless(strlen($header) === 46 && str_starts_with($header, "PK\x01\x02"), 422, self::INVALID);
                $item = unpack('vflags/x18/vname/vextra/vcomment/x4/Vattr/Vlocal', $header, 8);
                abort_if(!$item['name'] || $item['local'] >= $dir['offset'], 422, self::INVALID);
                $raw = fread($handle, $item['name']);
                $position += 46 + $item['name'] + $item['extra'] + $item['comment'];
                fseek($handle, $item['local']);
                $local = fread($handle, 30);
                abort_unless(strlen($local) === 30 && str_starts_with($local, "PK\x03\x04"), 422, self::INVALID);
                $flags = unpack('v', $local, 6)[1];
                $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
                abort_unless($stat && unpack('v', $local, 26)[1] === strlen($raw) && fread($handle, strlen($raw)) === $raw,
                    422, self::INVALID);
                // 少数打包器写入 UTF-8 却未置 bit 11；已合法的 UTF-8 不要二次转码。
                $utf8 = ($item['flags'] & 0x0800) !== 0 || mb_check_encoding($raw, 'UTF-8');
                $encoding = $utf8 ? 'UTF-8' : 'GB18030';
                $name = mb_check_encoding($raw, $encoding) ? mb_convert_encoding($raw, 'UTF-8', $encoding) : '';
                $mode = ($item['attr'] >> 16) & 0170000;
                $entries[] = ['name' => $name, 'index' => $i, 'size' => $stat['size'], 'crc' => $stat['crc'],
                    'directory' => str_ends_with($raw, '/') || $mode === 0040000,
                    'link' => !in_array($mode, [0, 0100000, 0040000], true) || ($item['attr'] & 0x400),
                    'encrypted' => (($item['flags'] | $flags) & 0x41) || ($stat['encryption_method'] ?? 0) !== 0];
            }
            abort_unless($position === $dir['offset'] + $dir['size'], 422, self::INVALID);
            return $entries;
        } finally { fclose($handle); }
    }

    private function rarEntries(string $path, float $deadline): array
    {
        $header = file_get_contents($path, false, null, 0, 32);
        $rar4 = str_starts_with($header, "Rar!\x1A\x07\x00");
        abort_unless($rar4 || str_starts_with($header, "Rar!\x1A\x07\x01\x00"), 422, 'RAR 文件头无效，请检查文件是否为真实的 RAR 压缩包。');
        // 文件名也加密时命令行可能连清单都无法返回。RAR4 的主头标志和 RAR5 的首个加密头可提前识别。
        if ($rar4) {
            abort_if(strlen($header) > 10 && ord($header[9]) === 0x73 && (ord($header[10]) & 0x80), 422, self::ENCRYPTED);
        } else {
            // 签名和 CRC 后是变长头部大小，其后才是块类型。
            for ($offset = 12; isset($header[$offset + 1]); ++$offset) {
                if (ord($header[$offset]) & 0x80) continue;
                abort_if(ord($header[$offset + 1]) === 4, 422, self::ENCRYPTED);
                break;
            }
        }
        $finder = new ExecutableFinder();
        $bin = null;
        foreach ([env('ERP_ARCHIVE_RAR_BIN'), '7z', '7zz', 'unrar', 'C:\Program Files\7-Zip\7z.exe',
            'C:\Program Files (x86)\7-Zip\7z.exe', 'C:\Program Files\WinRAR\UnRAR.exe'] as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') continue;
            $resolved = strpbrk($candidate, '/\\') !== false ? $candidate : $finder->find($candidate);
            if ($resolved && is_file($resolved) && is_executable($resolved)) {
                $bin = $resolved;
                break;
            }
        }
        abort_unless($bin, 422, '当前服务器暂未安装 RAR 解压组件（7z / unrar），请先在本地将 RAR 转为 ZIP 后上传（超大文件包请先在本地解压分批处理）。');
        $unrar = str_contains(strtolower(basename($bin)), 'unrar');
        $args = $unrar ? ['lt', '-c-', '-p-', '-scf'] : ['l', '-slt', '-ba', '-sccUTF-8', '-p-'];
        $list = $this->runRar([$bin, ...$args, '--', $path], $deadline);
        abort_unless(mb_check_encoding($list, 'UTF-8'), 422, self::INVALID);
        $list = str_replace("\r\n", "\n", $list);
        $entries = [];
        $seen = [];
        foreach (preg_split('/\n[ \t]*\n/', trim($list), -1, PREG_SPLIT_NO_EMPTY) as $block) {
            $fields = [];
            foreach (explode("\n", $block) as $line) {
                $pair = explode($unrar ? ': ' : ' = ', ltrim($line), 2);
                if (count($pair) !== 2) continue;
                $key = strtolower(trim($pair[0]));
                abort_if(isset($fields[$key]), 422, self::INVALID);
                $fields[$key] = $pair[1];
            }
            if ($unrar && !isset($fields['name'])) continue; // UnRAR 的软件版本和卷信息。
            abort_if(count($entries) >= self::MAX_ENTRIES, 422, self::TOO_MANY);
            $name = $fields[$unrar ? 'name' : 'path'] ?? '';
            $directory = ($fields['folder'] ?? '') === '+' || strtolower($fields['type'] ?? '') === 'directory';
            $size = trim($fields['size'] ?? ($directory ? '0' : ''));
            abort_unless($name !== '' && mb_check_encoding($name, 'UTF-8') && ctype_digit($size) && !isset($seen[$name]), 422, self::INVALID);
            $seen[$name] = true;
            $entries[] = ['name' => $name, 'size' => (int) $size, 'directory' => $directory,
                'link' => !empty($fields['symbolic link']) || !empty($fields['hard link']) || !empty($fields['copy link'])
                    || preg_match('/(?:^|\s)l[rwx-]{9}/i', $fields['attributes'] ?? '')
                    || ($unrar && strtolower($fields['type'] ?? '') !== 'file'),
                'encrypted' => ($fields['encrypted'] ?? '-') === '+' || str_contains(strtolower($fields['flags'] ?? ''), 'encrypted')];
        }
        abort_unless($entries, 422, self::INVALID);
        return [$bin, $unrar, $entries];
    }

    /** 只允许工具输出字节到本进程，绝不让外部解压器在磁盘上创建包内路径、链接或覆盖文件。 */
    private function runRar(array $command, float $deadline, $out = null, int $limit = 524288): string
    {
        $remaining = $deadline - microtime(true);
        abort_if($remaining <= 0, 422, 'RAR 解压超时，请先在本地解压后上传。');
        $process = new Process($command, null, ['LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8'], null, $remaining);
        $process->disableOutput();
        $text = $error = '';
        $written = 0;
        try {
            $process->run(function (string $type, string $chunk) use ($out, $limit, &$text, &$error, &$written): void {
                if ($type === Process::ERR) {
                    $error .= substr($chunk, 0, max(0, 4096 - strlen($error)));
                    return;
                }
                $written += strlen($chunk);
                abort_if($written > $limit, 422, self::INVALID);
                if ($out) abort_unless(fwrite($out, $chunk) === strlen($chunk), 503, '临时文件写入失败。');
                else $text .= $chunk;
            });
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            abort(422, 'RAR 解压失败或超时，请先在本地解压后上传。');
        } finally {
            if ($process->isRunning()) $process->stop(0);
        }
        if (!$process->isSuccessful()) {
            abort_if($process->getExitCode() === 11 || preg_match('/password|encrypted|密码|加密/i', $error.$text), 422, self::ENCRYPTED);
            abort(422, self::INVALID);
        }
        abort_if($out && $written !== $limit, 422, self::INVALID);
        return $text;
    }
}
