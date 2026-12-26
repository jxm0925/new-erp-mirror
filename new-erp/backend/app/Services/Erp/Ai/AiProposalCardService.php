<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Domain\Finance\Money;
use DOMDocument;
use DOMElement;
use DOMText;
use JsonException;

/** 只投影用于审阅、打印的方案字段。报价和供货范围取自本次方案，不推算单价或代替业务审批。 */
final class AiProposalCardService
{
    private const MAX_JSON_BYTES = 131072;
    private const MAX_SVG_BYTES = 98304;
    // 同坐标的文字两两重叠，异常图即使很小也可能产生数百万对。封顶后不能凭同样封顶的新稿判为改善。
    private const MAX_DIAGRAM_ISSUES = 64;
    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const SVG_SHAPES = ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon'];
    private const SVG_TAGS = [
        ...self::SVG_SHAPES, 'svg', 'g', 'defs', 'marker', 'text', 'tspan', 'title', 'desc', 'lineargradient', 'stop',
    ];
    private const SVG_REFS = ['marker-end', 'marker-start', 'marker-mid', 'fill', 'stroke'];
    private const SVG_ATTRS = [
        ...self::SVG_REFS, 'viewBox', 'preserveAspectRatio', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r',
        'rx', 'ry', 'width', 'height', 'd', 'points', 'transform', 'fill-opacity', 'stroke-width', 'stroke-dasharray',
        'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'opacity', 'font-size', 'font-weight', 'font-family',
        'text-anchor', 'dominant-baseline', 'dy', 'dx', 'textLength', 'lengthAdjust', 'id', 'markerWidth',
        'markerHeight', 'refX', 'refY', 'orient', 'markerUnits', 'offset', 'stop-color', 'stop-opacity', 'role', 'aria-label',
    ];
    private const INVALID = [
        'type' => 'proposal_doc', 'valid' => false, 'message' => '方案书结构不完整，请点击重新生成或继续生成。',
    ];
    private const ICONS = [
        'well_pump', 'aerator', 'sand_tank', 'carbon_tank', 'precision_filter', 'uf_membrane',
        'ro_system', 'uv_lamp', 'control_cabinet', 'water_tank', 'tap', 'generic',
    ];

    public function __construct(private readonly AiToolOutput $output) {}

    public function parse(string $content): ?array
    {
        // 末次修订可能变更了金额或设备。即使末块尚未闭合，也不能把早期报价当成定稿。
        if (!preg_match_all('/```[ \t]*proposal_doc(?=\s|\{|$)[ \t]*(?:\R)?/i', $content, $matches, PREG_OFFSET_CAPTURE)) {
            return self::proposalSvgBlock($content) === false ? self::INVALID : null;
        }
        [$marker, $offset] = end($matches[0]);
        $start = $offset + strlen($marker);
        $end = strpos($content, '```', $start);
        if ($end === false || $end - $start > self::MAX_JSON_BYTES + 2) return self::INVALID;
        $json = preg_replace('/\R\z/', '', substr($content, $start, $end - $start));
        if (strlen($json) > self::MAX_JSON_BYTES) return self::INVALID;

        try {
            $data = json_decode($json, true, 16, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
            if (!is_array($data) || array_is_list($data)) return self::INVALID;
            $block = self::proposalSvgBlock($content);
            if ($block === false) return self::INVALID;
            if ($block !== null && !is_array($data['diagram'] ?? null)) $data['diagram'] = [];
            // 方案文案可含“降低运维成本”等描述，整对象和字段均按凭据与 L3 标记过滤，避免先丢掉正常文案。
            // XML 单独走白名单，保留键参与整对象脱敏。若方案或图被按密级移除，绝不恢复其内容。
            $diagram = $data['diagram'] ?? null;
            if (is_array($diagram)) {
                $data['diagram']['custom_svg'] = '';
                unset($data['diagram']['svg']);
            }
            $data = $this->output->sanitizeSecretsOnly($data);
            if (isset($data['diagram']['custom_svg'])) {
                $custom = $block['xml'] ?? $diagram['custom_svg'] ?? null;
                $data['diagram']['custom_svg'] = is_string($custom) && trim($custom) !== '' ? $custom : ($diagram['svg'] ?? '');
            }
            $diagram = $this->diagram($data['diagram'] ?? null);
            // 明示自绘图时不能用旧图或自动节点掩盖截断、脱敏或 XML 失败。
            if ($block !== null && empty($diagram['custom_svg'])) return self::INVALID;
        } catch (JsonException) {
            // 工具脱敏也会解析字符串内的 JSON，异常时同样只展示提示卡，不中断整次回复。
            return self::INVALID;
        }
        $title = $this->text($data['title'] ?? null);
        $isDraft = filter_var($data['is_draft'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $amount = $this->text($data['total_amount'] ?? null);
        if ($amount === '' || preg_match('/^(?:待定|待确认|待报价|待填|另议|面议|暂无|TBD)$/iu', $amount)) {
            $isDraft = true;
            $amount = $amount !== '' ? $amount : '待确认';
        }
        $mode = ($data['quote_mode'] ?? null) === 'itemized' ? 'itemized' : 'lump_sum';
        $rows = $this->equipment($data['equipment_rows'] ?? null, $mode, $isDraft);
        if ($title === '' || !$rows) return self::INVALID;

        $notes = [];
        foreach ($this->items($data['notes'] ?? null, 12) as $note) {
            $text = $this->text($note['text'] ?? null);
            if ($text !== '') $notes[] = ['label' => $this->text($note['label'] ?? null), 'text' => $text];
        }
        $card = [
            'type' => 'proposal_doc', 'valid' => true, 'is_draft' => $isDraft,
            'template_code' => $this->text($data['template_code'] ?? null) ?: 'T01',
            'brand_name' => $this->text($data['brand_name'] ?? null) ?: '简云智水',
            'company_name' => $this->text($data['company_name'] ?? null) ?: '简云智水（青岛）工业科技有限公司',
            'title' => $title,
            'target_goal' => $this->text($data['target_goal'] ?? null),
            'quote_mode' => $mode,
            'quote_label' => $this->text($data['quote_label'] ?? null) ?: '整套报价',
            'tax_shipping_note' => $this->text($data['tax_shipping_note'] ?? null),
            'total_row_label' => $this->text($data['total_row_label'] ?? null) ?: '整套设备合计',
            'diagram' => $diagram,
            'table_title' => $this->text($data['table_title'] ?? null) ?: '设备配置与处理作用',
            'equipment_rows' => $rows,
            'notes_title' => $this->text($data['notes_title'] ?? null) ?: '供货范围与使用说明',
            'notes' => $notes,
            'footer_doc_name' => $this->text($data['footer_doc_name'] ?? null) ?: $title,
        ] + $this->amounts($amount, $this->text($data['total_amount_cn'] ?? null), $isDraft);
        foreach (['raw_water', 'raw_water_description'] as $field) {
            $water = $this->text($data[$field] ?? null);
            if ($water !== '') $card[$field] = $water;
        }
        // 只附带服务端复核的结论，不能透传模型自行声称的复核结果。
        $issues = self::auditDiagram($card);
        if ($issues) {
            $card['diagram_audit_warnings'] = array_map(static fn ($issue) => mb_strimwidth($issue, 0, 160, '…'), array_slice($issues, 0, 4));
        }
        return $card;
    }

    /** null 表示旧协议或没有图，false 表示末次修订不完整，不能回退到前一张图。 */
    private static function proposalSvgBlock(string $content): array|false|null
    {
        if (!preg_match_all('/```[ \t]*proposal_svg(?=\s|<|$)[ \t]*(?:\R)?/i', $content, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        [$marker, $offset] = end($matches[0]);
        $start = $offset + strlen($marker);
        $end = strpos($content, '```', $start);
        if ($end === false || $end - $start > self::MAX_SVG_BYTES + 2) return false;
        $xml = preg_replace('/\R\z/', '', substr($content, $start, $end - $start));
        if (trim($xml) === '' || strlen($xml) > self::MAX_SVG_BYTES) return false;
        return ['offset' => $offset, 'length' => $end + 3 - $offset, 'xml' => $xml];
    }

    public function extractProposalSvg(string $content): string
    {
        $block = self::proposalSvgBlock($content);
        return $this->sanitizeSvg($block['xml'] ?? null);
    }

    public function withRepairedDiagram(string $content, string $reply): string
    {
        $svg = $this->extractProposalSvg($reply);
        // XML 实体解码后也可能生成围栏，不能让图中文字提前闭合隐藏块。
        if ($svg === '' || str_contains($svg, '```')) return '';
        $block = self::proposalSvgBlock($content);
        if ($block === false) return '';
        $replacement = "```proposal_svg\n".$svg."\n```";
        // 旧稿追加优先级更高的独立图，避免重编码 JSON 改变报价精度或任何原文。
        if ($block === null) return $content."\n".$replacement;
        return substr_replace($content, $replacement, $block['offset'], $block['length']);
    }

    /** 只复核白名单重建后的自绘图。自动排版的 nodes 有独立的渲染规则。 */
    public static function auditDiagram(array $card): array
    {
        $xml = $card['diagram']['custom_svg'] ?? null;
        if (!is_string($xml) || $xml === '') return [];
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [];
        $root = $doc->documentElement;
        $view = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        if (count($view) !== 4) return [];
        $issues = [];
        foreach (self::diagramIssues($card, $root, array_map('floatval', $view)) as $issue) {
            $issues[] = $issue;
            if (count($issues) >= self::MAX_DIAGRAM_ISSUES) break;
        }
        return array_values(array_unique($issues));
    }

    private static function diagramIssues(array $card, DOMElement $root, array $view): \Generator
    {
        [$vx, $vy, $vw, $vh] = $view;
        $boxes = $headers = $texts = $segments = [];
        $shapeCount = 0;
        $reportedBackdrop = false;

        foreach (self::diagramElements($root) as [$element, $matrix, $font, $anchor, $dashed]) {
            $tag = $element->tagName;
            $marked = $dashed || $element->hasAttribute('marker-end') || $element->hasAttribute('marker-start');
            $label = '';
            $points = [];
            $x = (float) $element->getAttribute('x');
            $y = (float) $element->getAttribute('y');
            [$a, $b, $c, $d, $tx, $ty] = $matrix;
            $point = static fn ($x, $y) => [$a * $x + $c * $y + $tx, $b * $x + $d * $y + $ty];

            if ($tag === 'text') {
                $label = trim(preg_replace('/\s+/u', ' ', $element->textContent));
                if ($label === '') continue;
                [$x, $y] = $points[] = $point($x + (float) $element->getAttribute('dx'), $y + (float) $element->getAttribute('dy'));
                // 汉字占一字宽，西文约半字宽。基准点还要按实际对齐方式还原为区间。
                $width = (float) $element->getAttribute('textLength') ?: mb_strwidth($label, 'UTF-8') * $font / 2;
                $width *= hypot($a, $b);
                $left = $x - match ($anchor) { 'middle' => $width / 2, 'end' => $width, default => 0 };
                $texts[] = ['label' => $label, 'y' => $y, 'size' => $font * hypot($c, $d),
                    'left' => $left, 'width' => $width, 'center' => $left + $width / 2];
            } elseif ($tag === 'rect') {
                // 整图背景常写成 100%，不能误读为左上角的 100 × 100 设备框。
                $width = $element->getAttribute('width');
                $height = $element->getAttribute('height');
                $w = (float) $width * (str_ends_with($width, '%') ? $vw / 100 : 1);
                $h = (float) $height * (str_ends_with($height, '%') ? $vh / 100 : 1);
                $points = [$point($x, $y), $point($x + $w, $y), $point($x, $y + $h), $point($x + $w, $y + $h)];
                // 大分区和虚线框会被下方的设备框筛选排除。在此按缩放后的尺寸单独复核，同图只提示一次。
                if (!$reportedBackdrop && $w > 0 && $h * hypot($c, $d) >= 80 && ($dashed || $w * hypot($a, $b) >= 70)
                    && self::isDiagramBackdrop($element, $dashed, $points, $view)) {
                    $reportedBackdrop = true;
                    yield '请保持纯白底面，移除大面积实心背景色块或虚线大套框，仅在顶部保留约 28px 高的无边框扁平权责色带';
                }
                // 旋转的图标不能把外接矩形当作真实的接管边界。
                if (!$b && !$c && $w > 0 && $h > 0) {
                    $box = [min($points[0][0], $points[3][0]), min($points[0][1], $points[3][1]),
                        max($points[0][0], $points[3][0]), max($points[0][1], $points[3][1])];
                    if (abs($d * $h) <= 32 && $box[1] <= $vy + $vh * 0.2) {
                        $headers[] = $box;
                    } elseif (!$dashed && abs($a * $d * $w * $h) <= $vw * $vh * 0.4) {
                        $boxes[] = $box;
                    }
                }
            } elseif ($tag === 'circle' || $tag === 'ellipse') {
                [$cx, $cy] = $point((float) $element->getAttribute('cx'), (float) $element->getAttribute('cy'));
                $r = (float) $element->getAttribute('r');
                $radiusX = $tag === 'circle' ? $r : (float) $element->getAttribute('rx');
                $radiusY = $tag === 'circle' ? $r : (float) $element->getAttribute('ry');
                $rx = hypot($a * $radiusX, $c * $radiusY);
                $ry = hypot($b * $radiusX, $d * $radiusY);
                $points = [[$cx - $rx, $cy - $ry], [$cx + $rx, $cy + $ry]];
            } else {
                $vertices = match ($tag) {
                    'path' => self::pathVertices($element->getAttribute('d')),
                    'polygon', 'polyline' => self::pathVertices('M'.$element->getAttribute('points')),
                    'line' => [
                        [(float) $element->getAttribute('x1'), (float) $element->getAttribute('y1'), false],
                        [(float) $element->getAttribute('x2'), (float) $element->getAttribute('y2'), true],
                    ],
                };
                $px = $py = null;
                foreach ($vertices as [$x, $y, $straight]) {
                    [$x, $y] = $points[] = $point($x, $y);
                    if ($tag !== 'polygon' && $straight && $px !== null && ($x == $px || $y == $py)) {
                        $segments[] = [min($x, $px), min($y, $py), max($x, $px), max($y, $py), $marked];
                    }
                    [$px, $py] = [$x, $y];
                }
            }
            // 只有画布主体内有面积的轮廓才计数。箭头、虚线和水平/竖直连接段不能充当设备细节。
            if (!$marked && $points && !in_array($tag, ['text', 'rect', 'line'], true)) {
                $xs = array_column($points, 0);
                $ys = array_column($points, 1);
                $w = max($xs) - min($xs);
                $h = max($ys) - min($ys);
                if ($w > 1 && $h > 1 && $w <= $vw * 0.45 && $h <= $vh * 0.6
                    && max($ys) > $vy + $vh * 0.12 && min($ys) < $vy + $vh * 0.9) ++$shapeCount;
            }
            foreach ($points as [$x, $y]) {
                $edges = [];
                if ($x < $vx - 4) $edges[] = '左';
                if ($x > $vx + $vw + 4) $edges[] = '右';
                if ($y < $vy - 4) $edges[] = '上';
                if ($y > $vy + $vh + 4) $edges[] = '下';
                if ($edges) {
                    $name = match ($tag) {
                        'text' => '文字「'.mb_substr($label, 0, 24).'」', 'line' => '直线', 'path' => '路径',
                        'rect' => '矩形', 'circle' => '圆形', 'ellipse' => '椭圆', 'polygon' => '多边形', 'polyline' => '折线',
                    };
                    yield $name.'（'.round($x, 1).'，'.round($y, 1).'）越出画布'.implode('、', $edges).'边界，请移回画布内';
                    break;
                }
            }
        }

        [$equipment, $equipmentIssues] = self::auditEquipment($card, $texts);
        yield from $equipmentIssues;
        $customerZones = [];
        $supplyHeader = false;
        foreach ($headers as $header) {
            $title = self::boxLabel($header, $texts);
            if (str_contains($title, '我方供货')) $supplyHeader = true;
            elseif (str_contains($title, '客户')) $customerZones[] = [...$header, $title];
        }
        $devices = [];
        $plainBoxes = 0;
        foreach ($boxes as $box) {
            [$left, $top, $right, $bottom] = $box;
            if ($right - $left <= 8 || $bottom - $top <= 8) continue;
            $label = self::boxLabel($box, $texts);
            $badge = $label === '' || preg_match('/^(?:\d+|[A-Z]{1,3}|[\d.]+\s*[tT吨])$/u', $label);
            $caption = $label;
            // 大分区、机架小零件均不视为独立设备。图标本体没有内文时，用紧邻下方的居中名称定位。
            if ($right - $left >= 18 && $bottom - $top >= 14 && $right - $left <= $vw * 0.45 && $bottom - $top <= $vh * 0.6) {
                if ($badge) $caption = self::boxCaption($box, $texts) ?: $label;
                if (!$badge && $right - $left >= 36 && $bottom - $top >= 20
                    && !preg_match('/排水口|排污口|地漏/u', $label)) ++$plainBoxes;
                $devices[] = [...$box, $caption ?: '坐标 '.round($left).','.round($top)];
            }
            foreach ($segments as [$x1, $y1, $x2, $y2, $marked]) {
                // 两端排序后再看是否跨过内缩 4px 的整个框体。反向箭头恰好停在远侧边缘也算穿框。
                $horizontal = $y1 == $y2 && $y1 > $top + 4 && $y1 < $bottom - 4 && $x1 <= $left + 4 && $x2 >= $right - 4;
                $vertical = $x1 == $x2 && $x1 > $left + 4 && $x1 < $right - 4 && $y1 <= $top + 4 && $y2 >= $bottom - 4;
                if (!$horizontal && !$vertical) continue;
                // 带编号或容量的罐体也有贴边滤料线，完全在图标内部且无箭头或虚线时不当作管线。
                if (!$marked && $badge && $x1 >= $left && $x2 <= $right && $y1 >= $top && $y2 <= $bottom) continue;
                $name = $caption ?: '坐标 '.round($left).','.round($top);
                $direction = $horizontal ? '横穿' : '纵穿';
                $advice = preg_match('/排水|排污|地漏/u', $name)
                    ? '请在设备下方独立空白通道汇流，接至排水口外侧边缘'
                    : '请绕开框体或停在接入侧边缘';
                yield "管线{$direction}了「{$name}」方框，{$advice}";
                break;
            }

            // 只在明确同时标出双方权责时判断，不能凭灰色底纹推断供货关系。
            if (!$supplyHeader || $caption === '') continue;
            foreach ($customerZones as [$start, , $end, $base, $title]) {
                $center = ($left + $right) / 2;
                if ($top >= $base && $center >= $start && $center <= $end && isset($equipment[self::equipmentKey($caption)])) {
                    yield "报价设备「{$caption}」落在「{$title}」下方，请调整顶部权责色带或设备位置";
                    break;
                }
            }
        }

        // 既要有成批的框内文字，又要缺少工程轮廓，不能仅因某台设备本身是矩形就报错。
        $deviceCount = max(count($equipment), $plainBoxes);
        if ($plainBoxes >= 2 && $plainBoxes * 2 >= $deviceCount && $shapeCount * 2 < $deviceCount) {
            yield '设备造型过于简陋（以普通方框代替设备），请改用无外框的 2D 工程设备本体轮廓图标（如罐体圆顶+阀头+支脚、蜗壳水泵、带滤芯竖筒、横向膜壳、发光紫外线管、圆柱水箱、弯管水龙头），设备名称与规格统一放在图标正下方 2 行，勿在方框内堆字';
        }
        yield from self::labelIssues($texts, $headers, $devices, $segments, $view);

        usort($texts, static fn ($a, $b) => $a['y'] <=> $b['y']);
        foreach ($texts as $i => $first) {
            for ($j = $i + 1; isset($texts[$j]); ++$j) {
                $second = $texts[$j];
                $dy = $second['y'] - $first['y'];
                if ($dy >= $first['size'] * 0.72) break;
                if ($dy >= $second['size'] * 0.72) continue;
                $overlap = min($first['left'] + $first['width'], $second['left'] + $second['width']) - max($first['left'], $second['left']);
                if ($overlap > min($first['width'], $second['width']) * 0.45) {
                    yield '文字「'.mb_substr($first['label'], 0, 24).'」与「'.mb_substr($second['label'], 0, 24).'」严重重叠，请拉开间距';
                }
            }
        }
    }

    private static function isDiagramBackdrop(DOMElement $rect, bool $dashed, array $points, array $view): bool
    {
        // fill 和 fill-opacity 可从组继承，透明填充不影响虚线边框。任一祖先整体透明则都不可见。
        $fill = $fillOpacity = null;
        for ($node = $rect; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('opacity') && (float) $node->getAttribute('opacity') <= 0) return false;
            if ($fill === null && $node->hasAttribute('fill')) $fill = strtolower(trim($node->getAttribute('fill')));
            if ($fillOpacity === null && $node->hasAttribute('fill-opacity')) $fillOpacity = (float) $node->getAttribute('fill-opacity');
        }
        $white = in_array($fill, ['#fff', '#ffffff', 'white'], true);
        if (!$dashed) return !$white && !in_array($fill, ['none', 'transparent'], true) && ($fillOpacity ?? 1) > 0;

        // 局部白底也可能套有虚线框，仅豁免覆盖整张画布的纯白底。
        [$x, $y, $w, $h] = $view;
        return !($white && min($points[0][0], $points[3][0]) <= $x && min($points[0][1], $points[3][1]) <= $y
            && max($points[0][0], $points[3][0]) >= $x + $w && max($points[0][1], $points[3][1]) >= $y + $h);
    }

    private static function labelIssues(array $texts, array $headers, array $devices, array $segments, array $view): \Generator
    {
        [, $vy, $vw, $vh] = $view;
        foreach ($texts as $text) {
            $y = $text['y'];
            $size = $text['size'];
            $left = $text['left'];
            $right = $left + $text['width'];
            if ($y >= $vy + $vh * 0.9 && ($text['width'] > $vw * 0.12 || str_contains($text['label'], '图例'))) continue;
            foreach ($headers as $header) {
                if (self::insideBox($text, $header)) continue 2;
            }
            $top = $y - $size * 0.75;
            $bottom = $y + $size * 0.1;
            $collision = null;
            foreach ($devices as $device) {
                [$x1, $y1, $x2, $y2, $name] = $device;
                if (self::insideBox($text, $device)) continue 2;
                if ($top < $y2 && $bottom > $y1 && min($right, $x2) - max($left, $x1) > 8) $collision ??= $name;
            }
            $label = mb_substr($text['label'], 0, 32);
            foreach ($segments as [$x1, $y1, $x2, $y2]) {
                if ($y1 > $bottom || $y2 < $top) continue;
                // 竖管的投影宽度为零，要求线两侧各有至少 5px 字面，避免把贴边短接误算为穿字。
                $crosses = $x1 == $x2
                    ? $y1 < $y2 && $x1 > $left + 5 && $x1 < $right - 5
                    : min($right, $x2) - max($left, $x1) > 10;
                if ($crosses) {
                    yield "文字「{$label}」被管线穿过，请将标注移至管线正上方/侧方留白处（至少距线 8px）";
                    break;
                }
            }
            if ($collision !== null) yield "文字「{$label}」与「{$collision}」边框重叠/被遮挡，请缩短标签或移至宽裕空白处";
        }
    }

    private static function insideBox(array $text, array $box): bool
    {
        [$left, $top, $right, $bottom] = $box;
        // 支路长标签的中心有时已经越过邻框边界，不能仅凭中心点把它认作框内设备名。
        return $text['y'] > $top && $text['y'] <= $bottom
            && $text['left'] >= $left - 2 && $text['left'] + $text['width'] <= $right + 2;
    }

    private static function boxCaption(array $box, array $texts): string
    {
        [$left, , $right, $bottom] = $box;
        $caption = '';
        $gap = 20;
        foreach ($texts as $text) {
            $dy = $text['y'] - $bottom;
            if ($dy > 0 && $dy <= $gap && abs($text['center'] - ($left + $right) / 2) < 5) {
                $caption = mb_substr($text['label'], 0, 32);
                $gap = $dy;
            }
        }
        return $caption;
    }

    private static function boxLabel(array $box, array $texts): string
    {
        foreach ($texts as $text) {
            if (self::insideBox($text, $box)) {
                return mb_substr($text['label'], 0, 32);
            }
        }
        return '';
    }

    /** 只遍历实际绘制的元素。defs/marker 内的箭头使用局部坐标，不是画布上的管线。 */
    private static function diagramElements(
        DOMElement $node, array $matrix = [1, 0, 0, 1, 0, 0], float $font = 12, string $anchor = 'start', bool $dashed = false,
    ): \Generator {
        if ($node->hasAttribute('transform')) {
            preg_match_all('/(translate|scale|matrix|rotate)\s*\(([^)]*)\)/', $node->getAttribute('transform'), $ops, PREG_SET_ORDER);
            foreach ($ops as [, $op, $raw]) {
                $v = array_map('floatval', preg_split('/[\s,]+/', trim($raw)));
                if ($op === 'rotate') {
                    $cos = cos(deg2rad($v[0]));
                    $sin = sin(deg2rad($v[0]));
                    $x = $v[1] ?? 0;
                    $y = $v[2] ?? 0;
                    $v = [$cos, $sin, -$sin, $cos, $x * (1 - $cos) + $y * $sin, $y * (1 - $cos) - $x * $sin];
                } elseif ($op === 'translate') {
                    $v = [1, 0, 0, 1, $v[0], $v[1] ?? 0];
                } elseif ($op === 'scale') {
                    $v = [$v[0], 0, 0, $v[1] ?? $v[0], 0, 0];
                }
                if (count($v) !== 6) continue;
                [$a, $b, $c, $d, $e, $f] = $matrix;
                [$u, $v, $w, $z, $x, $y] = $v;
                $matrix = [$a*$u + $c*$v, $b*$u + $d*$v, $a*$w + $c*$z, $b*$w + $d*$z,
                    $a*$x + $c*$y + $e, $b*$x + $d*$y + $f];
            }
        }
        $font = (float) $node->getAttribute('font-size') ?: $font;
        $anchor = $node->getAttribute('text-anchor') ?: $anchor;
        if ($node->hasAttribute('stroke-dasharray')) $dashed = !in_array($node->getAttribute('stroke-dasharray'), ['', 'none'], true);
        if (in_array($node->tagName, ['svg', 'g'], true)) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) yield from self::diagramElements($child, $matrix, $font, $anchor, $dashed);
            }
        } elseif ($node->tagName === 'text' || in_array($node->tagName, self::SVG_SHAPES, true)) {
            yield [$node, $matrix, $font, $anchor, $dashed];
        }
    }

    /** M 后的多组坐标等同于 L。曲线只核对终点和更新当前位置，不能把控制点连线当作水管。 */
    private static function pathVertices(string $path): \Generator
    {
        preg_match_all('/[a-z]|[-+]?(?:\d*\.?\d+|\d+\.)(?:e[-+]?\d+)?/i', $path, $matches);
        $arity = ['M' => 2, 'L' => 2, 'H' => 1, 'V' => 1, 'C' => 6, 'S' => 4, 'Q' => 4, 'T' => 2, 'A' => 7];
        $x = $y = $startX = $startY = 0;
        $cmd = '';
        $args = [];
        foreach ($matches[0] as $token) {
            if (!is_numeric($token)) {
                $cmd = strtoupper($token);
                $relative = $cmd !== $token;
                $args = [];
                if ($cmd === 'Z') {
                    $x = $startX;
                    $y = $startY;
                    yield [$x, $y, false];
                }
                continue;
            }
            if (!isset($arity[$cmd])) continue;
            $args[] = (float) $token;
            $n = $arity[$cmd];
            if (count($args) < $n) continue;
            if ($cmd !== 'V') $x = ($relative ? $x : 0) + $args[max(0, $n - 2)];
            if ($cmd !== 'H') $y = ($relative ? $y : 0) + $args[$n - 1];
            yield [$x, $y, in_array($cmd, ['L', 'H', 'V'], true)];
            if ($cmd === 'M') {
                $startX = $x;
                $startY = $y;
                $cmd = 'L';
            }
            $args = [];
        }
    }

    private static function normalizeEquipment(string $text): string
    {
        return strtr(preg_replace('/[\s·]+/u', '', strtoupper($text)), [
            'RO' => '反渗透', 'UF' => '超滤', 'UV' => '紫外', '紫外线' => '紫外', '树脂' => '软化',
        ]);
    }

    private static function equipmentKey(string $name): string
    {
        $name = self::normalizeEquipment($name);
        if (preg_match('/控制柜|电控柜|控制箱|电控箱/u', $name)) return '';
        if (preg_match('/增压泵|原水泵|高压泵|供水泵|循环泵|加药|曝气|锰砂|活性炭|石英砂|多介质|精密|保安|超滤|反渗透|紫外|软化|纳滤|臭氧|水箱|储水罐|砂滤/u', $name, $match)) return $match[0];
        return preg_match('/泵|滤器|滤罐|膜组|消毒器|水罐/u', $name) ? $name : '';
    }

    private static function auditEquipment(array $card, array $texts): array
    {
        $labels = self::normalizeEquipment(implode('|', array_column($texts, 'label')));
        $source = ($card['title'] ?? '').($card['target_goal'] ?? '').($card['raw_water'] ?? '').($card['raw_water_description'] ?? '');
        $equipment = $missing = $issues = [];
        foreach ($card['equipment_rows'] ?? [] as $row) {
            $name = $row['name'] ?? '';
            $source .= $name.($row['spec'] ?? '').($row['purpose'] ?? '');
            $key = self::equipmentKey($name);
            if ($key === '') continue;
            $equipment[$key] = true;
            if (!str_contains($labels, $key)) $missing[] = mb_substr($name, 0, 32);
        }
        if (!preg_match('/井水|锰砂|曝气/u', $source) && preg_match_all('/井水取水|一级锰砂罐|曝气阀/u', $labels, $matches)) {
            $issues[] = '原理图生搬硬套了本项目不存在的示例设备（'.implode('、', array_unique($matches[0])).'），请按实际原水和设备表重画';
        }
        if (count($missing) > 1) $issues[] = '原理图缺少设备表中的'.implode('、', $missing).'，请按实际水路补齐';
        return [$equipment, $issues];
    }

    /** 缺项合并为一条提醒。即使缺陷总数下降，也不能靠删掉原有设备或整张图来消除穿框。 */
    public static function retainsDiagramEquipment(array $card, array $repaired): bool
    {
        $labels = static function (array $input): array {
            $doc = new DOMDocument();
            $xml = $input['diagram']['custom_svg'] ?? '';
            if ($xml === '' || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return ['', ''];
            $text = $names = [];
            foreach (self::diagramElements($doc->documentElement) as [$element]) {
                if ($element->tagName !== 'text') continue;
                $label = trim($element->textContent);
                if ($label === '') continue;
                $text[] = $label;
                // 单独的 UF 徽标、RO 直饮支路等文字不能代替原有的设备名称。
                if (!preg_match('/^(?:UF|RO|UV)$|支路|支线|主线|浓水排放|反洗排水|图例/iu', $label)) $names[] = $label;
            }
            return [self::normalizeEquipment(implode('|', $text)), self::normalizeEquipment(implode('|', $names))];
        };
        [$after, $afterNames] = $labels($repaired);
        if ($after === '') return false;
        [$before, $beforeNames] = $labels($card);
        $required = [];
        foreach ($card['equipment_rows'] as $row) {
            // 未收录的设备也按原图中的实际名称保护。同类多台优先核对全称，防止只留下其中一台。
            $name = self::normalizeEquipment($row['name']);
            $key = self::equipmentKey($row['name']) ?: $name;
            if ($key === '') continue;
            $required[$key][] = $name;
        }
        foreach ($required as $key => $names) {
            $key = (string) $key;
            if (substr_count($after, $key) < min(count($names), substr_count($before, $key))) return false;
            if (substr_count($afterNames, $key) < min(count($names), substr_count($beforeNames, $key))) return false;
            if (count($names) < 2) continue;
            foreach ($names as $name) {
                if (str_contains($before, $name) && !str_contains($after, $name)) return false;
            }
        }
        return true;
    }

    private function equipment(mixed $input, string $mode, bool $isDraft): array
    {
        $rows = [];
        foreach ($this->items($input, 40) as $item) {
            $name = $this->text($item['name'] ?? null);
            $spec = $this->text($item['spec'] ?? null);
            if ($name === '' && $spec !== '') $name = mb_strimwidth($spec, 0, 24, '…');
            if ($name === '') continue;
            $qty = $this->text($item['qty'] ?? null);
            $row = [
                'name' => $name, 'spec' => $spec,
                'qty' => $isDraft && $qty === '' ? '待定' : $qty, 'purpose' => $this->text($item['purpose'] ?? null),
            ];
            if ($mode === 'itemized') {
                $row['unit_price'] = $this->text($item['unit_price'] ?? null);
                $row['subtotal'] = $this->text($item['subtotal'] ?? null);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function diagram(mixed $input): ?array
    {
        if (!is_array($input)) return null;
        $nodes = [];
        foreach ($this->items($input['nodes'] ?? null, 14) as $node) {
            $name = $this->text($node['name'] ?? null);
            if ($name === '') continue;
            $nodes[] = [
                'name' => $name, 'sub' => $this->text($node['sub'] ?? null),
                'icon' => in_array($node['icon'] ?? null, self::ICONS, true) ? $node['icon'] : 'generic',
                'badge' => $this->text($node['badge'] ?? null),
                'zone' => in_array($node['zone'] ?? null, ['left', 'center', 'right'], true) ? $node['zone'] : 'center',
                'drain' => filter_var($node['drain'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }
        $svg = $this->sanitizeSvg($input['custom_svg'] ?? null);
        if ($svg === '' && !$nodes) return null;
        $zones = $input['zones'] ?? [];
        return [
            'title' => $this->text($input['title'] ?? null) ?: '系统运行原理图',
            'zones' => [
                'left_label' => $this->text($zones['left_label'] ?? null) ?: '客户自备',
                'center_title' => $this->text($zones['center_title'] ?? null) ?: '我方供货：井水净化设备',
                'center_control_label' => $this->text($zones['center_control_label'] ?? null),
                'right_label' => $this->text($zones['right_label'] ?? null) ?: '客户水箱及用水端',
            ],
            'nodes' => $nodes,
            'custom_svg' => $svg,
            'drain_legend' => $this->text($input['drain_legend'] ?? null) ?: '棕色虚线表示排水',
            'drain_note' => $this->text($input['drain_note'] ?? null) ?: '反洗及冲洗水排至现场排水口',
        ];
    }

    private function sanitizeSvg(mixed $raw): string
    {
        if (!is_string($raw) || $raw === '' || $this->output->containsSecret($raw) || AiToolOutput::containsCredentialValue($raw)) return '';
        // “L3 5”也可能是合法的直线路径命令。仅豁免纯几何 d 属性，文本及说明属性仍按密级检查。
        $labels = preg_replace('~\sd\s*=\s*(["\x27])[MmZzLlHhVvCcSsQqTtAaEe0-9.,+\s-]+\1~', '', $raw);
        if ($labels === null || preg_match('/(?<![a-z0-9])L3(?![a-z0-9])/iu', $labels)
            || preg_match('/<!DOCTYPE|<!ENTITY/i', $raw) || str_contains($raw, "\0")) return '';
        $start = stripos($raw, '<svg');
        $end = strripos($raw, '</svg>');
        if ($start === false || $end === false || $end < $start || $end + 6 - $start > self::MAX_SVG_BYTES) return '';

        $source = new DOMDocument();
        if (!$source->loadXML(substr($raw, $start, $end + 6 - $start), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return '';
        $root = $source->documentElement;
        if (!$root || strtolower($root->tagName) !== 'svg') return '';

        // 重建无前缀的 SVG 树，避免透传命名空间、处理指令、事件和未知标签内的子树。
        $doc = new DOMDocument('1.0', 'UTF-8');
        $svg = $doc->createElementNS(self::SVG_NS, 'svg');
        $doc->appendChild($svg);
        $ids = $refs = [];
        if (!$this->copySvg($root, $svg, $ids, $refs)) return '';
        $svg->setAttribute('viewBox', $this->svgViewBox($root));
        $svg->setAttribute('preserveAspectRatio', 'xMidYMid meet');
        $svg->removeAttribute('width');
        $svg->removeAttribute('height');

        // 允许先画管线、后定义箭头。整图复制完成后只解析本图实际保留的定义。
        foreach ($refs as [$element, $name, $id]) {
            $type = str_starts_with($name, 'marker-') ? 'marker' : 'linearGradient';
            $definition = $ids[$id] ?? null;
            if ($definition?->tagName === $type) $element->setAttribute($name, 'url(#'.$definition->getAttribute('id').')');
        }
        // 移除未知子树后再看一次合并文本，防止跨 tspan 或被删除的元素拆分敏感词。
        if ($this->sensitiveSvgText($svg->textContent)) return '';
        $xml = $doc->saveXML($svg);
        return $xml !== false && strlen($xml) <= self::MAX_SVG_BYTES ? $xml : '';
    }

    private function sensitiveSvgText(string $value): bool
    {
        $value = preg_replace('/\p{Cf}/u', '', $value);
        return $this->output->containsSecret($value)
            || AiToolOutput::containsCredentialValue($value)
            || preg_match('/(?<![a-z0-9])L3(?![a-z0-9])/iu', $value)
            || $this->output->sanitize($value) !== $value;
    }

    /** null 表示解码后发现敏感内容，整图作废。false 表示此子树不绘图，例如只定义了箭头。 */
    private function copySvg(DOMElement $source, DOMElement $target, array &$ids, array &$refs): ?bool
    {
        foreach ($source->attributes as $attr) {
            $name = $attr->nodeName;
            if (!in_array($name, self::SVG_ATTRS, true)) continue;
            $value = trim($attr->value);
            // 禁止 CSS 转义和注释拼接。仅接受五个绘图属性上的单个本地片段引用。
            if (preg_match('~[\\\\]|/\*|(?:https?|data|javascript)\s*:|//~i', $value)) continue;
            if (preg_match('/url\s*\(/i', $value)) {
                if (in_array($name, self::SVG_REFS, true) && preg_match('/^url\(#([-a-zA-Z0-9_:]+)\)$/D', $value, $m)) {
                    $refs[] = [$target, $name, $m[1]];
                }
                continue;
            }
            if ($name === 'id') {
                if (!preg_match('/^[-a-zA-Z0-9_:]+$/D', $value) || isset($ids[$value])) continue;
                $ids[$value] = $target;
                // 局部 ID 可能与财务关键词重名。替换标识并同步引用，不能让箭头因此消失。
                if (str_starts_with($value, 'svg-ref-') || $this->sensitiveSvgText($value)) {
                    $value = 'svg-ref-'.count($ids);
                }
            } elseif ($name === 'd') {
                if (!preg_match('/^[MmZzLlHhVvCcSsQqTtAaEe0-9.,+\s-]+$/D', $value)) continue;
            } elseif ($this->sensitiveSvgText($value)) {
                return null;
            }
            $target->setAttribute($name, $value);
        }

        $hasShape = in_array($target->tagName, self::SVG_SHAPES, true);
        foreach ($source->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (!in_array($tag, self::SVG_TAGS, true)) continue;
                $element = $target->ownerDocument->createElementNS(self::SVG_NS, $tag === 'lineargradient' ? 'linearGradient' : $tag);
                $target->appendChild($element);
                $drawn = $this->copySvg($child, $element, $ids, $refs);
                if ($drawn === null) return null;
                if ($drawn && in_array($target->tagName, ['g', 'svg'], true)) $hasShape = true;
            } elseif ($child instanceof DOMText && in_array($target->tagName, ['text', 'tspan', 'title', 'desc'], true)) {
                if ($this->sensitiveSvgText($child->data)) return null;
                $target->appendChild($target->ownerDocument->createTextNode($child->data));
            }
        }
        return $hasShape;
    }

    private function svgViewBox(DOMElement $root): string
    {
        $box = trim($root->getAttribute('viewBox'));
        $values = preg_split('/\s*,\s*|\s+/', $box);
        if (count($values) === 4 && !array_filter($values, static fn ($n) => !is_numeric($n) || !is_finite((float) $n))
            && $values[2] > 0 && $values[3] > 0) return $box;
        $size = static function (string $value, int $default): float {
            $value = preg_replace('/px$/i', '', trim($value));
            return is_numeric($value) && is_finite((float) $value) && $value > 0 ? (float) $value : $default;
        };
        return '0 0 '.$size($root->getAttribute('width'), 960).' '.$size($root->getAttribute('height'), 260);
    }

    private function items(mixed $input, int $limit): array
    {
        if (!is_array($input) || !array_is_list($input)) return [];
        return array_filter(array_slice($input, 0, $limit), 'is_array');
    }

    private function text(mixed $value): string
    {
        if (is_int($value)) return (string) $value;
        if (is_float($value) && is_finite($value)) return json_encode($value, JSON_THROW_ON_ERROR);
        if (!is_string($value)) return '';
        // 保留水质指标中的小于号。移除标签、控制字符后再检查一次，防止敏感词被拆开。
        $text = trim((string) preg_replace(['/<!--[\s\S]*?-->|<\/?[a-z][^<>]*>|\p{Cf}/iu', '/[\s\p{Cc}]+/u'], ['', ' '], $value));
        if ($text === '' || $this->output->containsSecret($text) || AiToolOutput::containsCredentialValue($text)
            || preg_match('/^[\[{]|data:image\/|(?<![a-z0-9])L3(?![a-z0-9])/iu', $text)) return '';
        $safe = $this->output->sanitizeSecretsOnly($text);
        return $safe === '[已隐藏]' ? '' : $safe;
    }

    private function amounts(string $amount, string $cn, bool $isDraft = false): array
    {
        $display = $decimal = $amount;
        // 只对明确的人民币数值转换。保留“另议”等原文，不能取其中的数字冒充总价。
        if (preg_match('/^(?:人民币\s*)?[¥￥]?\s*(-?(?:\d{1,3}(?:[,，]\d{3})+|\d+)(?:\.\d+)?)\s*元?$/uD', $amount, $match)) {
            // 沿用财务模块按分舍入的十进制规则，大小写从同一个值生成，避免浮点进位不一致。
            $amount = Money::settle(str_replace([',', '，'], '', $match[1]));
            $negative = str_starts_with($amount, '-');
            [$yuan, $fraction] = explode('.', ltrim($amount, '-'));
            $grouped = ($negative ? '-' : '').strrev(implode(',', str_split(strrev($yuan), 3)));
            $decimal = '¥'.$grouped.'.'.$fraction;
            $display = $fraction === '00' ? '¥'.$grouped : $decimal;
            if ($cn === '') $cn = $this->chineseAmount($yuan, $fraction, $negative);
        } elseif ($cn === '') {
            $cn = $isDraft ? '报价待确认' : '';
        }
        return [
            'total_amount' => $amount, 'total_amount_display' => $display,
            'total_amount_decimal' => $decimal, 'total_amount_cn' => $cn,
        ];
    }

    private function chineseAmount(string $yuan, string $fraction, bool $negative): string
    {
        $digits = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'];
        $units = ['', '拾', '佰', '仟'];
        $groups = ['', '万', '亿', '万亿', '亿亿'];
        $length = strlen($yuan);
        if ($length > count($groups) * 4) return '';

        // 四位一组。连续零只在下一位非零数字出现时补一个，整组为零时省去组名。
        $result = $group = '';
        $zero = false;
        for ($i = 0; $i < $length; $i++) {
            $position = $length - $i - 1;
            $digit = (int) $yuan[$i];
            if ($digit === 0) {
                $zero = true;
            } else {
                $group .= ($zero ? '零' : '').$digits[$digit].$units[$position % 4];
                $zero = false;
            }
            if ($position % 4 === 0 && $group !== '') {
                $result .= $group.$groups[intdiv($position, 4)];
                $group = '';
            }
        }
        $result = '人民币'.($negative ? '负' : '').($result ?: '零').'元';
        if ($fraction[0] !== '0') $result .= $digits[$fraction[0]].'角';
        elseif ($fraction[1] !== '0' && $yuan !== '0') $result .= '零';
        return $result.($fraction[1] === '0' ? '整' : $digits[$fraction[1]].'分');
    }
}
