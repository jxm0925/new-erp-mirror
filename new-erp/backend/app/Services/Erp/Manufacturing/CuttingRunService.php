<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\MfgCuttingBatch;
use App\Models\Erp\MfgCuttingRunInput;
use App\Models\Erp\MfgCuttingRun;
use App\Models\Erp\MfgCuttingRunAllocation;
use App\Models\Erp\MfgCuttingRunSession;
use App\Models\Erp\MfgLaborSession;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderMaterial;
use App\Models\Erp\MfgWorkOrderOperation;
use App\Models\Erp\ShipmentPackingLaborSession;
use App\Models\Erp\Item;
use App\Services\Erp\BomExplosionEngine;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Inventory\ProductionInventoryPosting;
use App\Services\Erp\CuttingDecimal;
use App\Services\Erp\CuttingQuantityCalculator;
use App\Services\Erp\DocumentNumberService;
use Illuminate\Support\Facades\DB;

/**
 * 集中开料记录（按实际工时）：
 * - 自由开料按产出物料开批，逐笔实耗出库，结束时一次入库，不再参与以下 BOM 件数分配；
 * - 旧模式一次只开一个 BOM（一种设备／半成品）的料；
 * - 开料的人各自点开始／暂停，按实际时间记工时，不参考标准工时；
 * - 下料人先选择实际原料／余料来源，逐根／逐张或按米／面积记录领入；
 * - 结束时登记实际件数，已登记的真实余料直接回库并结算净耗；逐张板材仍进入原面积池，其余来源成本挂在这批产出上；
 * - 工单下料点「已备料」时按件数领走：带走的工时 = 这批总工时 × 领走件数 ÷ 这批总件数（例如 4 小时切 160 根，领 1 根 = 4 ÷ 160 × 1），
 *   非面积池来源同时按件数带走这批实际净耗的数量和成本，不再从仓库扣。
 *   没领完的件留在这批里（结余），以后谁领谁带走；工时跟着做出来的产品出库时结算。
 */
final class CuttingRunService
{
    use ProductionActor;

    private const OPEN_WO = ['released', 'in_progress', 'paused'];

    public function __construct(private readonly DocumentNumberService $numbers) {}

    /** 集中开料只选公共有效版本，工单的临时 BOM 不加入其他订单的候选。 */
    public function boms(array $filters): array
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $boms = DB::table('erp_boms as b')->join('erp_items as i', 'i.id', '=', 'b.output_item_id')
            ->whereIn('b.id', app(BomExplosionEngine::class)->eligibleQuery()->select('id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('erp_bom_items as bi')->whereColumn('bi.bom_id', 'b.id')->whereNull('bi.deleted_at')->whereNotNull('bi.cutting_quantity_snapshot'))
            ->when($keyword !== '', fn ($q) => $q->where(fn ($w) => $w->where('b.bom_no', 'like', "%{$keyword}%")->orWhere('b.bom_name', 'like', "%{$keyword}%")
                ->orWhere('i.item_name', 'like', "%{$keyword}%")->orWhere('i.item_code', 'like', "%{$keyword}%")))
            ->orderBy('i.item_name')->orderBy('b.id')
            ->paginate(min(50, max(1, (int) ($filters['per_page'] ?? 10))),
                ['b.id', 'b.bom_no', 'b.bom_name', 'b.version', 'b.output_item_id', 'i.item_name', 'i.item_code', 'i.spec', 'i.model'],
                'page', max(1, (int) ($filters['page'] ?? 1)));
        $demand = $this->demandByItem($boms->pluck('output_item_id')->unique()->all());
        $runs = MfgCuttingRun::query()->where('mode', 'bom')->whereIn('output_item_id', $boms->pluck('output_item_id')->unique()->all() ?: [0])->whereIn('status', ['running', 'awaiting_confirm', 'finished'])->get();
        $out = [];
        foreach ($boms as $b) {
            $lines = $this->bomLines((int) $b->id);
            if (! $lines) continue;
            $mine = $runs->where('output_item_id', $b->output_item_id);
            $out[] = ['bom_id' => (int) $b->id, 'bom_no' => $b->bom_no, 'bom_name' => $b->bom_name, 'version' => $b->version,
                'output_item_id' => (int) $b->output_item_id, 'item_name' => $b->item_name, 'item_code' => $b->item_code, 'specification' => $b->spec ?: $b->model,
                'lines' => array_values($lines), 'pieces_per_set' => array_sum(array_column($lines, 'per_set')),
                'need_sets' => (int) ($demand[$b->output_item_id] ?? 0),
                'stock_sets' => $this->availableSets($mine->where('status', 'finished')),
                'running' => $mine->whereIn('status', ['running', 'awaiting_confirm'])->count()];
        }
        usort($out, fn ($a, $b) => [$b['need_sets'] > 0, $b['need_sets']] <=> [$a['need_sets'] > 0, $a['need_sets']]);
        return ['items' => $out, 'total' => $boms->total(), 'current_page' => $boms->currentPage(),
            'last_page' => $boms->lastPage(), 'per_page' => $boms->perPage()];
    }

    public function index(array $filters): array
    {
        $this->closeOverdueSessions();
        $page = MfgCuttingRun::query()
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']), fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->when(! empty($filters['output_item_id']), fn ($q) => $q->where('output_item_id', (int) $filters['output_item_id']))
            ->when(! empty($filters['only_left']), fn ($q) => $q->whereColumn('allocated_pieces', '<', 'total_pieces'))
            ->orderByRaw("status = 'running' DESC")->orderByDesc('id')
            ->paginate(min(50, max(1, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $timing = MfgCuttingRunSession::query()->whereIn('cutting_run_id', $page->getCollection()->pluck('id') ?: [0])->where('status', 'active')
            ->get(['cutting_run_id', 'employee_name'])->groupBy('cutting_run_id');
        $page->getCollection()->transform(fn ($run) => $this->summary($run) + ['timing_names' => $timing->get($run->id, collect())->pluck('employee_name')->values()->all()]);
        return $page->toArray();
    }

    public function show(int $id, ?object $actor = null): array
    {
        $this->closeOverdueSessions();
        return $this->detail(MfgCuttingRun::query()->findOrFail($id), $actor);
    }

    /** 两种模式共用账号互斥、取号与首段实名计时。 */
    public function start(array $data, object $actor): array
    {
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($data, $actor) {
            $me = (int) $this->actorId($actor);
            DB::table('erp_legacy_admin_users')->where('legacy_id', $me)->lockForUpdate()->first();
            $this->assertFree($me);
            $target = ($data['mode'] ?? 'bom') === 'free_stock'
                ? $this->freeTarget((int) ($data['output_item_id'] ?? 0))
                : $this->bomTarget($data);
            $run = MfgCuttingRun::create($target + [
                'run_no' => $this->numbers->next('mfg_cutting_run', 'MCR'), 'status' => 'running', 'business_version' => 1,
                'started_by_legacy_id' => $me, 'started_by_name' => $this->actorName($actor), 'started_at' => now(),
                'remark' => trim((string) ($data['remark'] ?? '')) ?: null,
            ]);
            MfgCuttingRunSession::create(['cutting_run_id' => $run->id, 'employee_legacy_id' => $me, 'employee_name' => $this->actorName($actor),
                'status' => 'active', 'started_at' => now()]);
            return $this->detail($run->fresh(), $actor);
        }, 5);
    }

    private function freeTarget(int $itemId): array
    {
        $item = app(CuttingRunItems::class)->lockItem($itemId, true);
        return ['mode' => 'free_stock', 'output_item_id' => $item->id, 'output_item_name' => $item->item_name,
            'output_unit_name' => $item->unit->unit_name, 'lines' => []];
    }

    private function bomTarget(array $data): array
    {
        $bom = DB::table('erp_boms as b')->join('erp_items as i', 'i.id', '=', 'b.output_item_id')->where('b.id', (int) $data['bom_id'])
            ->whereIn('b.id', app(BomExplosionEngine::class)->eligibleQuery()->select('id'))
            ->lockForUpdate()->first(['b.id', 'b.bom_no', 'b.bom_name', 'b.output_item_id', 'i.item_name']);
        if (! $bom) $this->fail('bom_invalid', '请选择已启用且在有效期内的非临时 BOM。');
        $lines = $this->bomLines((int) $bom->id);
        if (! $lines) $this->fail('bom_no_cutting', '这个 BOM 里没有要下料的板材／管材。');
        $sets = max(1, (int) $data['set_qty']);
        foreach ($lines as &$line) $line += ['source_tracked' => true, 'planned_pieces' => $line['per_set'] * $sets, 'actual_pieces' => $line['per_set'] * $sets, 'allocated_pieces' => 0];
        unset($line);
        return ['mode' => 'bom', 'bom_id' => $bom->id, 'bom_no' => $bom->bom_no, 'bom_name' => $bom->bom_name,
            'output_item_id' => $bom->output_item_id, 'output_item_name' => $bom->item_name, 'set_qty' => $sets, 'lines' => array_values($lines)];
    }

    /** 开始／暂停自己的计时（几个人一起开料，各自点）。 */
    public function timing(int $id, string $action, object $actor): array
    {
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($id, $action, $actor) {
            $me = (int) $this->actorId($actor);
            DB::table('erp_legacy_admin_users')->where('legacy_id', $me)->lockForUpdate()->first();
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            if ($run->status !== 'running') $this->fail('status_invalid', '这批开料已经结束，不能再计时。');
            $active = MfgCuttingRunSession::query()->where('cutting_run_id', $run->id)->where('employee_legacy_id', $me)->where('status', 'active')->lockForUpdate()->first();
            if ($action === 'pause') {
                if (! $active) $this->fail('not_timing', '你在这批开料没有正在计时。');
                $this->close($active, 'paused');
            } else {
                if ($active) $this->fail('already_timing', '你已经在计时了。');
                $this->assertFree($me);
                MfgCuttingRunSession::create(['cutting_run_id' => $run->id, 'employee_legacy_id' => $me, 'employee_name' => $this->actorName($actor),
                    'status' => 'active', 'started_at' => now()]);
            }
            return $this->detail($run->fresh(), $actor);
        }, 5);
    }

    /** 批次锁将登记、撤销、完工和作废串行化。业务命令只认本批、本人和同一组参数。 */
    public function registerInput(int $id, array $data, object $actor): array
    {
        $data = validator($data, [
            'item_id' => 'required|integer|min:1', 'qty' => 'required|numeric|decimal:0,4|min:0.0001|max:9999999999.9999',
            'client_command_id' => 'required|string|max:120', 'remark' => 'nullable|string|max:500',
        ])->validate();
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($id, $actor, $data) {
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            $me = (int) $this->actorId($actor);
            $command = trim($data['client_command_id']);
            $qty = number_format((float) $data['qty'], 4, '.', '');
            $remark = trim((string) ($data['remark'] ?? ''));
            $prior = MfgCuttingRunInput::where('cutting_run_id', $id)->where('client_command_id', $command)->lockForUpdate()->first();
            if ($prior) {
                if ((int) $prior->operator_legacy_id !== $me || (int) $prior->item_id !== (int) $data['item_id']
                    || $prior->qty !== $qty || (string) $prior->remark !== $remark) {
                    $this->fail('command_conflict', '该登记请求已用于其他内容，请刷新后确认。', 409);
                }
                if ($prior->status !== 'active') $this->fail('already_revoked', '这笔实耗已撤销，请重新登记。');
                return $this->detail($run, $actor);
            }
            $this->assertInputOpen($run);
            $item = app(CuttingRunItems::class)->lockItem((int) $data['item_id'], false);
            $unit = $item->unit->unit_name;
            [$picks, $short] = app(MaterialIssueService::class)->freeStockPicks($item, (float) $qty);
            if ($short > 0) {
                $available = round((float) $qty - $short, 4);
                throw new WorkOrderDomainException('stock_short',
                    "「{$item->item_name}」可用 {$available} {$unit}，还差 {$short} {$unit}，请联系仓库先办理入库后再登记。",
                    422, ['available_qty' => $available, 'short_qty' => $short, 'unit_name' => $unit]);
            }
            $input = MfgCuttingRunInput::create([
                'cutting_run_id' => $id, 'client_command_id' => $command, 'item_id' => $item->id, 'item_code' => $item->item_code,
                'item_name' => $item->item_name, 'spec' => $item->spec === null ? null : mb_substr($item->spec, 0, 191),
                'model' => $item->model, 'material_grade' => $item->material_grade, 'unit_name' => $unit, 'qty' => $qty,
                'picks' => $picks, 'status' => 'active', 'operator_legacy_id' => $me, 'operator_name' => $this->actorName($actor),
                'remark' => $remark === '' ? null : $remark,
            ]);
            app(ProductionInventoryPosting::class)->postCuttingRunInputIssue($input, $run, $me);
            return $this->inputsChanged($run, $actor);
        }, 5);
    }

    private function assertInputOpen(MfgCuttingRun $run): void
    {
        if ($run->mode !== 'free_stock' || $run->status !== 'running') {
            $this->fail('status_invalid', '只有进行中的自由开料批次可以登记或撤销原料实耗。');
        }
    }

    private function access(?object $actor, MfgCuttingRun $run): array
    {
        if (!$actor) return [false, false];
        $auth = app(AuthContextService::class);
        $codes = $auth->permissionCodes($actor);
        $admin = in_array('production.work_order.edit', $codes, true) || $auth->isSuperAdmin($actor);
        $write = $admin || in_array('production.task.execute', $codes, true);
        return [$write, $admin || ($write && $this->actorId($actor) === (int) $run->started_by_legacy_id)];
    }

    public function revokeInput(int $id, int $inputId, object $actor): array
    {
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($id, $inputId, $actor) {
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            $this->assertInputOpen($run);
            $input = MfgCuttingRunInput::where('cutting_run_id', $id)->lockForUpdate()->findOrFail($inputId);
            $me = (int) $this->actorId($actor);
            [$write, $all] = $this->access($actor, $run);
            if (!$write || (!$all && (int) $input->operator_legacy_id !== $me)) {
                $this->fail('permission_denied', '仅原登记人、批次发起人或工单管理员可以撤销这笔实耗。', 403);
            }
            if ($input->status !== 'active') $this->fail('already_revoked', '这笔原料实耗已撤销。');
            $return = app(ProductionInventoryPosting::class)->reverseCuttingRunInputIssue($input, $run, $me);
            $input->update(['status' => 'revoked', 'reversal_transaction_id' => $return->id, 'cost_amount' => '0.0000',
                'revoked_by_legacy_id' => $me, 'revoked_at' => now()]);
            return $this->inputsChanged($run, $actor);
        }, 5);
    }

    /** 当前读避免仓库命令的前置查询建立旧快照。零金额的真实领料仍算有效实耗。 */
    private function inputCost(MfgCuttingRun $run): ?string
    {
        $inputs = MfgCuttingRunInput::where('cutting_run_id', $run->id)->where('status', 'active')
            ->orderBy('id')->lockForUpdate()->get(['cost_amount', 'inventory_transaction_id']);
        $cost = null;
        foreach ($inputs as $input) {
            if (!$input->inventory_transaction_id) $this->fail('input_unposted', '原料实耗缺少出库凭证，请核对。');
            $cost = bcadd($cost ?? '0', $input->cost_amount, 4);
        }
        if ($cost !== null && bccomp($cost, '99999999999999.9999', 4) > 0) $this->fail('cost_overflow', '本批原料成本超出库存金额范围。');
        return $cost;
    }

    private function inputsChanged(MfgCuttingRun $run, object $actor): array
    {
        $run->update(['material_cost_amount' => $this->inputCost($run) ?? '0.0000', 'business_version' => $run->business_version + 1]);
        return $this->detail($run, $actor);
    }

    public static function finishRules(string $mode): array
    {
        $base = ['expected_version' => 'required|integer|min:1', 'remark' => 'nullable|string|max:500'];
        if ($mode === 'free_stock') {
            return $base + ['output_qty' => 'required|numeric|decimal:0,4|min:0|max:9999999999.9999',
                'warehouse_id' => 'nullable|integer|min:1', 'location_id' => 'nullable|integer|min:1', 'lines' => 'prohibited'];
        }
        return $base + ['lines' => 'required|array|min:1|max:1000', 'lines.*.line_key' => 'required|string|max:160|distinct',
            'lines.*.actual_pieces' => 'required|integer|min:0|max:100000', 'output_qty' => 'prohibited'];
    }

    /** 结束时按已保存模式分流，不能让客户端选择是否走 BOM 结算。 */
    public function finish(int $id, array $data, object $actor): array
    {
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($id, $data, $actor) {
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            if ($run->status !== 'running') $this->fail('status_invalid', '该开料批次已停止，不能再次结束。');
            if ($run->mode === 'free_stock') {
                $data = validator($data, self::finishRules($run->mode))->validate();
            }
            if ((int) $run->business_version !== (int) $data['expected_version']) $this->fail('version_conflict', '这批开料有变化，请刷新后再确认。', 409);
            if ($run->mode === 'free_stock') return $this->finishFreeStock($run, $data, $actor);
            $rows = collect($data['lines'] ?? []);
            $counts = $rows->mapWithKeys(fn ($l) => [(string) $l['line_key'] => (int) $l['actual_pieces']]);
            if ($counts->count() !== $rows->count() || $counts->count() !== count($run->lines)
                || $counts->keys()->diff(collect($run->lines)->pluck('line_key'))->isNotEmpty()) $this->fail('output_lines_invalid', '请逐一确认本批全部板件和管件的实际件数，不能重复或遗漏。');
            $lines = $run->lines; $total = 0;
            foreach ($lines as &$line) {
                $pieces = $counts[$line['line_key']];
                if ($pieces < 0 || $pieces > 100000) $this->fail('pieces_invalid', '实际件数必须是0至100000的整数。');
                $line['actual_pieces'] = $pieces;
                $line['source_tracked'] = true;
                $total += $pieces;
            }
            unset($line);
            $this->assertSourcesSelected($run, $lines);
            $this->recordOutputWarnings($run, $lines);
            $this->assertZeroOutputClose($run, $lines, (string) ($data['remark'] ?? $run->remark), $total === 0);
            foreach (MfgCuttingRunSession::query()->where('cutting_run_id', $run->id)->where('status', 'active')->lockForUpdate()->get() as $session) $this->close($session, 'closed');
            $minutes = round((float) MfgCuttingRunSession::query()->where('cutting_run_id', $run->id)->sum('labor_minutes'), 2);
            if ($total > 0 && $minutes <= 0) $this->fail('labor_required', '这批开料没有计时记录，请先点开始计时。');
            // 所有未结束批次都从下料人选定来源结算，已结束历史不再扣库。
            $run->update(['status' => 'awaiting_confirm', 'lines' => $lines, 'total_pieces' => $total, 'labor_minutes' => $minutes,
                'material_cost_amount' => '0.0000',
                'business_version' => (int) $run->business_version + 1, 'finished_by_legacy_id' => $this->actorId($actor),
                'finished_by_name' => $this->actorName($actor), 'finished_at' => now(),
                'remark' => array_key_exists('remark', $data) ? (mb_substr(trim((string) $data['remark']), 0, 500) ?: null) : $run->remark]);
            $this->finalizeAwaitingRun((int) $run->id, $actor);
            return $this->detail($run->fresh(), $actor);
        }, 5);
    }

    /** 自由开料的成本只来自仍有效的实耗，产出已进普通库存，不能同时生成可分摊的件数。 */
    private function finishFreeStock(MfgCuttingRun $run, array $data, object $actor): array
    {
        $qty = number_format((float) $data['output_qty'], 4, '.', '');
        $positive = bccomp($qty, '0', 4) > 0;
        $reason = trim((string) ($data['remark'] ?? ''));
        $cost = $this->inputCost($run);
        if ($positive) {
            if ($cost === null) $this->fail('input_required', '有实际产出时，至少要先登记一笔有效原料实耗。');
            if (empty($data['warehouse_id']) || empty($data['location_id'])) $this->fail('location_required', '请选择入库仓库和库位。');
            $item = app(CuttingRunItems::class)->lockItem((int) $run->output_item_id, true);
            if ($item->unit->unit_name !== $run->output_unit_name) $this->fail('unit_changed', '产出单位已变化，请先核对物料资料。');
        } elseif ($reason === '') {
            $this->fail('loss_reason_required', '零产出时必须填写切废或损耗原因。');
        }
        $run->fill(['output_qty' => $qty, 'material_cost_amount' => $cost ?? '0.0000',
            'output_warehouse_id' => $positive ? $data['warehouse_id'] : null,
            'output_location_id' => $positive ? $data['location_id'] : null,
            'labor_minutes' => $this->stopTiming($run)]);
        if ($positive) {
            $receipt = app(ProductionInventoryPosting::class)->postCuttingRunOutputReceipt($run, (int) $this->actorId($actor));
            $run->inventory_receipt_transaction_id = $receipt->id;
        }
        $run->update(['status' => 'finished', 'business_version' => $run->business_version + 1,
            'finished_by_legacy_id' => $this->actorId($actor), 'finished_by_name' => $this->actorName($actor),
            'finished_at' => now(), 'remark' => $reason === '' ? $run->remark : $reason]);
        return $this->detail($run, $actor);
    }

    private function stopTiming(MfgCuttingRun $run): string
    {
        $minutes = '0.00';
        $now = now();
        foreach (MfgCuttingRunSession::where('cutting_run_id', $run->id)->orderBy('id')->lockForUpdate()->get() as $session) {
            if ($session->status === 'active') $this->close($session, 'closed', $now);
            $minutes = bcadd($minutes, (string) $session->labor_minutes, 2);
        }
        return $minutes;
    }

    /** 补齐实际余料后结算净耗，不重报件数、不重记加工时间。 */
    public function finalizeAwaitingRun(int $id, object $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            if ($run->status !== 'awaiting_confirm') return;
            $this->assertZeroOutputClose($run, $run->lines, (string) $run->remark, (int) $run->total_pieces === 0);
            foreach (MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->where('status', 'awaiting_confirm')->orderBy('id')->lockForUpdate()->get() as $batch)
                app(CuttingRemnantReceiptService::class)->settleRecordedBatch($batch, $actor);
            if (MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->whereIn('status', ['issued', 'awaiting_confirm'])->lockForUpdate()->first(['id'])) return;
            $lines = $run->lines;
            $this->recordOutputWarnings($run, $lines);
            $costs = []; $quantities = [];
            foreach (MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->where('status', 'settled')->orderBy('id')->lockForUpdate()->get() as $batch) {
                if (! empty($batch->input_lines[0]['physical_material_id']) && ($batch->input_lines[0]['mode'] ?? null) === 'sheet') continue;
                $costs[$batch->item_id] = bcadd($costs[$batch->item_id] ?? '0', (string) $batch->net_cost_amount, 4);
                $inputs = collect($batch->input_lines)->keyBy('source_key');
                foreach ($batch->remnants as $remnant) {
                    $input = $inputs->get($remnant['source_key']);
                    $qty = bcdiv(bcmul((string) ($input['inventory_qty'] ?? $input['qty']), (string) $remnant['consumed_measure'], 16), (string) $input['input_measure'], 8);
                    $quantities[$batch->item_id] = bcadd($quantities[$batch->item_id] ?? '0', $qty, 8);
                }
            }
            $measures = [];
            foreach ($lines as $line) if (! empty($line['source_tracked']) && (empty($line['physical']) || $line['mode'] !== 'sheet'))
                $measures[$line['component_item_id']] = bcadd($measures[$line['component_item_id']] ?? '0', self::lineMeasure($line), 8);
            $totalCost = '0.0000';
            foreach ($lines as &$line) {
                if (empty($line['source_tracked']) || (! empty($line['physical']) && $line['mode'] === 'sheet')) { $totalCost = bcadd($totalCost, (string) ($line['material_cost'] ?? '0'), 4); continue; }
                $itemId = $line['component_item_id']; $measure = self::lineMeasure($line);
                $noOutput = bccomp($measures[$itemId] ?? '0', '0', 8) === 0;
                // 零产出损耗保留在本批无可领件的行上，不摊给其他产品或伪造一件产出。
                $cost = $noOutput ? ($costs[$itemId] ?? '0.0000') : (bccomp($measure, '0', 8) > 0 ? CuttingDecimal::share($costs[$itemId] ?? '0', $measures[$itemId], $measure) : '0.0000');
                $qty = $noOutput ? ($quantities[$itemId] ?? '0.0000') : (bccomp($measure, '0', 8) > 0 ? CuttingDecimal::share($quantities[$itemId] ?? '0', $measures[$itemId], $measure) : '0.0000');
                $line['material_qty'] = $qty;
                $line['material_cost'] = $cost; $line['allocated_material_qty'] = '0.0000'; $line['allocated_material_cost'] = '0.0000';
                $costs[$itemId] = bcsub($costs[$itemId] ?? '0', $cost, 4); $measures[$itemId] = bcsub($measures[$itemId] ?? '0', $measure, 8);
                $quantities[$itemId] = bcsub($quantities[$itemId] ?? '0', $qty, 8);
                $totalCost = bcadd($totalCost, $cost, 4);
            }
            unset($line);
            $run->update(['status' => 'finished', 'lines' => $lines, 'material_cost_amount' => $totalCost, 'business_version' => (int) $run->business_version + 1]);
        }, 5);
    }

    /** 理论耗用可能大于净领入，仅给出差异提示。分摊仍只使用已过账的批次净耗。 */
    private function recordOutputWarnings(MfgCuttingRun $run, array &$lines): void
    {
        $batches = MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->orderBy('id')->lockForUpdate()->get();
        $inputs = []; $remnants = []; $outputs = [];
        foreach ($batches as $batch) {
            foreach ($batch->input_lines as $input) $inputs[$input['item_id']] = bcadd($inputs[$input['item_id']] ?? '0', (string) $input['input_measure'], 12);
            foreach ($batch->remnants ?? [] as $line) $remnants[$line['item_id']] = bcadd($remnants[$line['item_id']] ?? '0', (string) $line['measure_qty'], 12);
        }
        foreach ($lines as $line) {
            if ((empty($line['physical']) && empty($line['source_tracked'])) || (int) $line['actual_pieces'] <= 0) continue;
            $measure = self::lineMeasure($line);
            $outputs[$line['component_item_id']] = bcadd($outputs[$line['component_item_id']] ?? '0', $measure, 8);
        }
        foreach ($lines as &$line) {
            $itemId = $line['component_item_id'];
            $line['output_warnings'] = bccomp(bcadd($outputs[$itemId] ?? '0', $remnants[$itemId] ?? '0', 12), $inputs[$itemId] ?? '0', 12) > 0
                ? [$line['component_item_name'].' 的理论用量与已登记余料之和超过领入量，成本按实际净耗分摊。'] : [];
        }
        unset($line);
    }

    /** 零件数不是未登记：全部来源逐项登记后，全退可关闭，有净耗则必须留原因。 */
    private function assertZeroOutputClose(MfgCuttingRun $run, array $lines, string $reason, bool $requireAll): void
    {
        $batches = MfgCuttingBatch::where('cutting_run_id', $run->id)->orderBy('id')->lockForUpdate()->get();
        if ($requireAll && $batches->isEmpty() && trim($reason) === '')
            $this->fail('cutting_loss_reason_required', '零产出结束请填写原因；选错批次尚未领料可直接作废。');
        foreach ($batches as $batch) {
            $hasOutput = collect($lines)->contains(fn ($line) => (int) $line['component_item_id'] === (int) $batch->item_id && (int) $line['actual_pieces'] > 0);
            if (! $requireAll && $hasOutput) continue;
            if (! in_array($batch->status, ['awaiting_confirm', 'settled'], true) || ! $batch->settlement_key
                || count($batch->remnants ?? []) !== count($batch->input_lines)
                || ! collect($batch->remnants)->every(fn ($line) => ! empty($line['self_recorded'])))
                $this->fail('cutting_remnants_required', '零产出结束或作废前，请先逐项登记批次 '.$batch->batch_no.' 的实际余料；误领未切请登记全额原料退回。');
            $consumed = collect($batch->remnants)->contains(fn ($line) => bccomp((string) $line['consumed_measure'], '0', 12) > 0);
            if (! $hasOutput && $consumed && trim($reason) === '' && trim((string) $batch->remark) === '')
                $this->fail('cutting_loss_reason_required', '批次 '.$batch->batch_no.' 零合格产出但存在净耗，请填写切废或损耗原因。');
        }
    }

    public static function lineMeasure(array $line): string
    {
        if ((int) ($line['actual_pieces'] ?? 0) === 0) return '0.00000000';
        // 缺少几何资料时用冻结用量作权重，不把分摊权重写回库存或伪造长宽。
        $length = $line['total_length_mm'] ?? $line['length_mm'] ?? null;
        if ((float) $length <= 0 || (($line['mode'] ?? null) === 'sheet' && (float) ($line['width_mm'] ?? 0) <= 0)) {
            $qty = (float) ($line['qty_per_set'] ?? 0);
            $weight = $qty > 0 ? sprintf('%.8F', $qty) : '1';
            // 按用量填写的行以库存单位表达。只有本批冻结过换算时，才折回与几何行相同的基准量。
            $factor = CuttingQuantityCalculator::snapshotMeasure($line) ?? '1';
            return bcdiv(bcmul(bcmul($weight, $factor, 16), (string) $line['actual_pieces'], 16), (string) max(1, (int) ($line['per_set'] ?? 1)), 8);
        }
        if (($line['mode'] ?? null) === 'length') {
            return bcdiv(bcmul((string) $length, (string) $line['actual_pieces'], 12), '1000', 8);
        }
        return bcdiv(bcmul(bcmul((string) $line['length_mm'], (string) $line['width_mm'], 12), (string) $line['actual_pieces'], 12), '1000000', 8);
    }

    /** 误领或整批切废统一先结算真实退料和损耗，再作废并停止计时。 */
    public function cancel(int $id, object $actor, array $data = []): array
    {
        $this->closeOverdueSessions();
        return DB::transaction(function () use ($id, $actor, $data) {
            $run = MfgCuttingRun::query()->lockForUpdate()->findOrFail($id);
            if ($run->status === 'cancelled') return $this->detail($run, $actor);
            if ($run->status !== 'running') $this->fail('status_invalid', '只有还没结束的开料记录能作废。');
            if ($run->mode === 'free_stock' && $this->inputCost($run) !== null) {
                $this->fail('active_inputs', '请先逐笔撤销已登记的原料实耗，退回库存后再作废。');
            }
            if (isset($data['expected_version']) && (int) $data['expected_version'] !== (int) $run->business_version)
                $this->fail('version_conflict', '这批开料有变化，请刷新后再作废。', 409);
            if ($run->mode === 'bom' && MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->exists()) {
                $this->finish($id, ['expected_version' => (int) $run->business_version, 'remark' => $data['remark'] ?? $run->remark,
                    'lines' => array_map(fn ($line) => ['line_key' => $line['line_key'], 'actual_pieces' => 0], $run->lines)], $actor);
                $run->refresh();
                if ($run->status !== 'finished') $this->fail('cutting_remnants_required', '请先补齐全部来源的实际余料登记，再作废。');
            }
            $run->update(['status' => 'cancelled', 'labor_minutes' => $this->stopTiming($run),
                'remark' => $data['remark'] ?? $run->remark, 'business_version' => (int) $run->business_version + 1,
                'finished_by_legacy_id' => $this->actorId($actor), 'finished_by_name' => $this->actorName($actor), 'finished_at' => now()]);
            return $this->detail($run->fresh(), $actor);
        }, 5);
    }

    /** 临时 BOM 不进入集中开料候选。转临时版本后只可承接原版本中物料、规格仍相符的产出。 */
    public static function sourceBomId(MfgWorkOrder $wo): ?int
    {
        $snapshot = $wo->bom_snapshot;
        if (($snapshot['bom_type'] ?? null) === 'temporary' && ! empty($snapshot['source_standard_bom_id']))
            return (int) $snapshot['source_standard_bom_id'];
        return $wo->bom_id ? (int) $wo->bom_id : null;
    }

    /**
     * 本次台号缺多少套就从本产品、本 BOM 的已结束 Run 领多少件，指定批次优先。
     * 原料实耗与覆盖套数分别记账，任何短缺均回滚，不能退回全局面积池或普通收料补洞。
     */
    public function allocate(MfgWorkOrder $wo, MfgWorkOrderOperation $op, int $units, float $upTo, object $actor, ?int $preferRunId = null, ?array $unitIds = null): array
    {
        if ($units <= 0) return [];
        abort_unless($unitIds !== null && count(array_unique($unitIds)) === $units, 422, '请明确本次领用开料产出的设备编号。');
        CancellationProductionService::assertProductionAllowed((int) $wo->id, $unitIds);
        $materials = MfgWorkOrderMaterial::query()->where('work_order_operation_id', $op->id)->whereIn('cutting_mode', ['sheet', 'length'])
            ->where('required_qty', '>', 0)->orderBy('id')->lockForUpdate()->get();
        if ($materials->isEmpty()) return [];
        $issues = app(MaterialIssueService::class);
        $physical = Item::query()->whereIn('id', $materials->pluck('component_item_id')->unique())->where('material_management_mode', 'physical')
            ->where('cutting_mode', 'sheet')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $snap = collect(data_get($wo->bom_snapshot, 'items', []))->keyBy('id');
        $doneIds = \App\Models\Erp\MfgUnitReport::where('work_order_operation_id', $op->id)->where('result', 'passed')
            ->whereIn('unit_id', CancellationProductionService::productionUnitIds((int) $wo->id))->distinct()->pluck('unit_id')->all();
        $needs = [];
        foreach ($materials as $m) {
            $snapshot = $snap->get($m->bom_item_id)['cutting_quantity_snapshot'] ?? [];
            $per = self::perSet($snapshot) * (float) ($m->qty_ratio ?: 1);
            if ($per <= 0) $this->fail('cutting_snapshot_missing', $m->component_item_name.' 缺少冻结下料件数，不能分配集中开料。');
            $coverage = $issues->cuttingCoverage($m, $wo);
            $anonymous = max(0, $coverage['unassigned'] - array_sum(array_map(fn ($id) => max(0, 1 - ($coverage['units'][$id] ?? 0)), $doneIds)));
            foreach ($unitIds as $unitId) {
                $gap = max(0, 1 - ($coverage['units'][$unitId] ?? 0));
                $old = min($gap, $anonymous); $anonymous -= $old; $gap -= $old;
                if ($gap <= 0.00001) continue;
                $pieces = (int) round($per * $gap);
                if ($pieces <= 0 || abs($pieces - $per * $gap) > 0.00001)
                    $this->fail('cutting_piece_conflict', $m->component_item_name.' 既有分配不能折成完整件数，请先核对。', 409);
                $needs[] = ['m' => $m, 'key' => self::lineKey((int) $m->component_item_id, $snapshot),
                    'name' => $m->component_item_name.' '.self::sizeText($snapshot), 'unit_id' => (int) $unitId,
                    'pool_tracked' => in_array((int) $m->component_item_id, $physical, true), 'left' => $pieces];
            }
        }
        if (! $needs) return [];
        $runs = MfgCuttingRun::query()->where('mode', 'bom')->where('output_item_id', $wo->item_id)->where('bom_id', self::sourceBomId($wo))
            ->where('status', 'finished')->whereColumn('allocated_pieces', '<', 'total_pieces')
            ->orderByRaw('id = ? DESC', [(int) $preferRunId])->orderBy('finished_at')->orderBy('id')->lockForUpdate()->get();
        if ($runs->isEmpty()) $this->fail('cutting_run_unavailable', '该产品暂无可用的集中开料成品，请先完成本产品的集中开料批次');
        if ($preferRunId && ! $runs->contains('id', $preferRunId)) $this->fail('cutting_run_invalid', '所选开料记录不是这个产品及 BOM 的、还没结束或已经领完，请刷新后重选。');
        $out = []; $issued = [];
        foreach ($runs as $run) {
            $lines = $run->lines; $taken = 0; $rows = [];
            foreach ($lines as &$line) {
                foreach ($needs as &$n) {
                    if ($n['left'] <= 0 || $n['key'] !== $line['line_key']) continue;
                    $left = max(0, (int) $line['actual_pieces'] - (int) $line['allocated_pieces']);
                    $take = min($left, $n['left']);
                    if ($take <= 0) continue;
                    $qty = '0.0000'; $cost = '0.0000';
                    if (! $n['pool_tracked']) {
                        if (! isset($line['material_qty'])) $this->fail('cutting_material_missing', '开料记录 '.$run->run_no.' 缺少实际净耗结算，请先核对本批来源。');
                        $qty = CuttingDecimal::share(bcsub((string) $line['material_qty'], (string) ($line['allocated_material_qty'] ?? '0'), 4), (string) $left, (string) $take);
                        $cost = CuttingDecimal::share(bcsub((string) ($line['material_cost'] ?? '0'), (string) ($line['allocated_material_cost'] ?? '0'), 4), (string) $left, (string) $take);
                        $line['allocated_material_qty'] = bcadd((string) ($line['allocated_material_qty'] ?? '0'), $qty, 4);
                        $line['allocated_material_cost'] = bcadd((string) ($line['allocated_material_cost'] ?? '0'), $cost, 4);
                        $issued[$n['m']->id] = bcadd($issued[$n['m']->id] ?? '0', $qty, 4);
                    }
                    $line['allocated_pieces'] = (int) $line['allocated_pieces'] + $take;
                    $n['left'] -= $take; $taken += $take;
                    $rows[] = ['run_id' => (int) $run->id, 'run_no' => $run->run_no, 'line_key' => $line['line_key'], 'material_id' => (int) $n['m']->id,
                        'unit_ids' => [$n['unit_id']], 'pool_tracked' => $n['pool_tracked'], 'name' => $line['name'],
                        'pieces' => $take, 'material_qty' => $qty, 'cost_amount' => $cost];
                }
                unset($n);
            }
            unset($line);
            if ($taken <= 0) continue;
            $after = (int) $run->allocated_pieces + $taken;
            $runMinutes = $after >= (int) $run->total_pieces ? bcsub((string) $run->labor_minutes, (string) $run->allocated_minutes, 4)
                : bcdiv(bcmul((string) $run->labor_minutes, (string) $taken, 8), (string) $run->total_pieces, 4);
            $minutesLeft = $runMinutes; $piecesLeft = $taken;
            foreach ($rows as &$row) {
                $minutes = CuttingDecimal::share($minutesLeft, (string) $piecesLeft, (string) $row['pieces']);
                $minutesLeft = bcsub($minutesLeft, $minutes, 4); $piecesLeft -= $row['pieces'];
                $allocation = MfgCuttingRunAllocation::create(['cutting_run_id' => $run->id, 'work_order_id' => $wo->id, 'work_order_operation_id' => $op->id,
                    'unit_ids' => $row['unit_ids'], 'work_order_material_id' => $row['material_id'], 'line_key' => $row['line_key'],
                    'unit_qty' => count($row['unit_ids']), 'pieces' => $row['pieces'], 'labor_minutes' => $minutes,
                    'material_qty' => $row['material_qty'], 'cost_amount' => $row['cost_amount'],
                    'allocated_by_legacy_id' => $this->actorId($actor), 'allocated_by_name' => $this->actorName($actor)]);
                $row['allocation_id'] = (int) $allocation->id;
                $row['labor_minutes'] = (float) $minutes;
            }
            unset($row);
            $run->update(['lines' => $lines, 'allocated_pieces' => $after, 'allocated_minutes' => bcadd((string) $run->allocated_minutes, $runMinutes, 4)]);
            $out = array_merge($out, $rows);
        }
        $short = array_filter($needs, fn ($n) => $n['left'] > 0);
        if ($short) $this->fail('cutting_run_short', implode('、', array_map(fn ($n) => $n['name'].' 还差 '.$n['left'].' 件', $short)).'。请先完成本产品的集中开料批次。');
        foreach ($materials as $m) if (isset($issued[$m->id])) $m->update(['issued_qty' => bcadd((string) $m->issued_qty, $issued[$m->id], 4)]);
        return $out;
    }

    /** 这道下料工序能从哪些开料记录领（同一产品、已结束、还有剩），以及还在开的批次数。 */
    public function availableFor(MfgWorkOrder $wo, MfgWorkOrderOperation $op): array
    {
        $lines = $this->woLines($wo, $op);
        if (! $lines) return ['runs' => [], 'running' => 0];
        $matching = MfgCuttingRun::query()->where('mode', 'bom')->where('output_item_id', $wo->item_id)->where('bom_id', self::sourceBomId($wo));
        $runs = (clone $matching)
            ->where('status', 'finished')->whereColumn('allocated_pieces', '<', 'total_pieces')
            ->orderBy('finished_at')->orderBy('id')->limit(20)->get();
        $rows = [];
        foreach ($runs as $run) {
            $sets = null;
            foreach ($lines as $key => $l) {
                $line = collect($run->lines)->firstWhere('line_key', $key);
                $left = $line ? (int) $line['actual_pieces'] - (int) $line['allocated_pieces'] : 0;
                $sets = min($sets ?? PHP_INT_MAX, $l['per_set'] > 0 ? (int) floor($left / $l['per_set'] + 1e-9) : PHP_INT_MAX);
            }
            $perSet = array_sum(array_column($lines, 'per_set'));
            $rows[] = ['id' => (int) $run->id, 'run_no' => $run->run_no, 'finished_at' => $run->finished_at?->toDateTimeString(),
                'left_pieces' => (int) $run->total_pieces - (int) $run->allocated_pieces, 'left_sets' => (int) ($sets ?? 0),
                'minutes_per_set' => (int) $run->total_pieces > 0 ? round((float) $run->labor_minutes * $perSet / (int) $run->total_pieces, 1) : null];
        }
        $waitingRuns = (clone $matching)->where('status', 'awaiting_confirm')->orderBy('id')->get();
        return ['runs' => $rows, 'running' => $matching->whereIn('status', ['running', 'awaiting_confirm'])->count(),
            'awaiting_confirmation' => $waitingRuns->count(), 'waiting_reasons' => $waitingRuns->map(fn ($run) => $this->waitingReason($run))->values()->all()];
    }

    /** 某人有没有正在计时的开料记录（工单计时、打包计时开始前要查）。 */
    public static function activeFor(int $employeeId): ?string
    {
        $session = MfgCuttingRunSession::query()->where('employee_legacy_id', $employeeId)->where('status', 'active')->first(['cutting_run_id']);
        return $session ? (string) MfgCuttingRun::query()->whereKey($session->cutting_run_id)->value('run_no') : null;
    }

    /** 计时超过 4 小时没停的，按开始后 4 小时自动停止。 */
    public function closeOverdueSessions(): void
    {
        $limit = now()->subHours(MfgTaskStateService::AUTO_STOP_HOURS);
        foreach (MfgCuttingRunSession::query()->where('status', 'active')->where('started_at', '<=', $limit)->limit(200)->pluck('id') as $id) {
            DB::transaction(function () use ($id, $limit) {
                $s = MfgCuttingRunSession::query()->where('status', 'active')->where('started_at', '<=', $limit)->lockForUpdate()->find($id);
                if ($s) $this->close($s, 'paused', $s->started_at->copy()->addHours(MfgTaskStateService::AUTO_STOP_HOURS));
            }, 5);
        }
    }

    /** 本工单这道工序要切的料（按物料 + 尺寸），每套几件。 */
    public function woLines(MfgWorkOrder $wo, MfgWorkOrderOperation $op): array
    {
        $snap = collect(data_get($wo->bom_snapshot, 'items', []))->keyBy('id');
        $out = [];
        foreach (MfgWorkOrderMaterial::query()->where('work_order_operation_id', $op->id)->whereIn('cutting_mode', ['sheet', 'length'])->where('required_qty', '>', 0)->orderBy('id')->get() as $m) {
            $line = $snap->get($m->bom_item_id) ?? [];
            $snapshot = $line['cutting_quantity_snapshot'] ?? null;
            if (! is_array($snapshot)) continue;
            $key = self::lineKey((int) $m->component_item_id, $snapshot);
            $per = self::perSet($snapshot) * (float) ($m->qty_ratio ?: 1);
            if ($per <= 0) continue;
            $out[$key] ??= ['per_set' => 0.0, 'material_id' => (int) $m->id, 'name' => $m->component_item_name.' '.self::sizeText($snapshot)];
            $out[$key]['per_set'] += $per;
        }
        return $out;
    }

    public static function lineKey(int $itemId, array $snapshot): string
    {
        $n = fn ($v) => $v === null ? '' : rtrim(rtrim(sprintf('%.2F', (float) $v), '0'), '.');
        if (($snapshot['quantity_basis'] ?? null) === 'total_length') return $itemId.'|T'.$n($snapshot['total_length_mm'] ?? null);
        $d = $snapshot['dimensions'] ?? [];
        return $itemId.'|'.$n($d['length_mm'] ?? null).'x'.$n($d['width_mm'] ?? null).'x'.$n($d['thickness_mm'] ?? null);
    }

    public static function perSet(?array $snapshot): int
    {
        if (($snapshot['quantity_basis'] ?? null) === 'total_length') return 1;
        // 仅按用量登记的下料行按每套一份分配，真实扣库量仍由来源决定。
        if (empty($snapshot['dimensions']['piece_qty']) && (float) ($snapshot['theoretical_qty'] ?? 0) > 0) return 1;
        return max(0, (int) ($snapshot['dimensions']['piece_qty'] ?? 0));
    }

    private static function sizeText(array $snapshot): string
    {
        $n = fn ($v) => rtrim(rtrim(sprintf('%.2F', (float) $v), '0'), '.');
        if (($snapshot['quantity_basis'] ?? null) === 'total_length') return '总长 '.$n($snapshot['total_length_mm'] ?? 0).'mm';
        $d = $snapshot['dimensions'] ?? [];
        if (empty($d['length_mm']) || (($snapshot['mode'] ?? null) === 'sheet' && empty($d['width_mm']))) return '按用量';
        return implode('×', array_map($n, array_filter([$d['length_mm'] ?? null, $d['width_mm'] ?? null, $d['thickness_mm'] ?? null], fn ($v) => $v !== null))).'mm';
    }

    /** BOM 里要下料的行（按物料 + 尺寸合并）。 */
    private function bomLines(int $bomId): array
    {
        $rows = DB::table('erp_bom_items as bi')->join('erp_items as i', 'i.id', '=', 'bi.component_item_id')->where('bi.bom_id', $bomId)->whereNull('bi.deleted_at')
            ->whereNotNull('bi.cutting_quantity_snapshot')->orderBy('bi.line_no')->orderBy('bi.id')
            ->leftJoin('erp_units as u', 'u.id', '=', 'i.unit_id')
            ->get(['bi.id', 'bi.line_no', 'bi.component_item_id', 'bi.component_item_name', 'bi.remark', 'bi.cutting_quantity_snapshot', 'bi.qty', 'bi.loss_rate',
                'i.material_management_mode', 'i.spec', 'i.model', 'u.unit_name', 'u.unit_code']);
        $out = [];
        foreach ($rows as $r) {
            $snapshot = json_decode((string) $r->cutting_quantity_snapshot, true);
            if (! is_array($snapshot) || ! in_array($snapshot['mode'] ?? null, ['sheet', 'length'], true)) continue;
            $per = self::perSet($snapshot);
            if ($per <= 0) continue;
            $key = self::lineKey((int) $r->component_item_id, $snapshot);
            $d = $snapshot['dimensions'] ?? [];
            $out[$key] ??= ['line_key' => $key, 'bom_item_id' => (int) $r->id, 'component_item_id' => (int) $r->component_item_id,
                'component_item_name' => $r->component_item_name, 'specification' => $r->spec ?: $r->model, 'mode' => $snapshot['mode'],
                'physical' => $r->material_management_mode === 'physical', 'part_name' => $r->remark ?: null,
                'stock_dimensions' => array_replace(['thickness_mm' => $d['thickness_mm'] ?? null], $snapshot['stock_dimensions'] ?? []), 'stock_unit_id' => data_get($snapshot, 'unit.id'),
                'length_mm' => $d['length_mm'] ?? null, 'width_mm' => $d['width_mm'] ?? null, 'thickness_mm' => $d['thickness_mm'] ?? null,
                'total_length_mm' => $snapshot['total_length_mm'] ?? null, 'name' => $r->component_item_name.' '.self::sizeText($snapshot), 'per_set' => 0,
                'unit_name' => $snapshot['unit']['name'] ?? $r->unit_name, 'unit_code' => $snapshot['unit']['code'] ?? $r->unit_code,
                'cutting_measure_role' => $snapshot['cutting_measure_role'] ?? null, 'unit_metric_factor' => $snapshot['unit_metric_factor'] ?? null,
                'qty_per_set' => 0.0, 'warnings' => []];
            $out[$key]['warnings'] = array_values(array_unique(array_merge($out[$key]['warnings'], $snapshot['warnings'] ?? [])));
            $out[$key]['per_set'] += $per;
            // 每套用量和工单定额同一口径：理论用量（没有就用 BOM 用量）× (1 + 损耗率)，固定用量按工单加，不算进开料。
            $out[$key]['qty_per_set'] = round($out[$key]['qty_per_set'] + (float) ($snapshot['theoretical_qty'] ?? $r->qty) * (1 + (float) $r->loss_rate / 100), 6);
        }
        return $out;
    }

    /** 还在生产的工单里，各产品的下料工序还要做多少套。 */
    private function demandByItem(array $itemIds): array
    {
        if (! $itemIds) return [];
        $rows = DB::table('erp_mfg_work_order_operations as o')->join('erp_mfg_work_orders as w', 'w.id', '=', 'o.work_order_id')
            ->whereIn('w.item_id', $itemIds)->whereIn('w.status', self::OPEN_WO)->where('o.execution_context', 'production')->where('o.status', '!=', 'done')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('erp_mfg_work_order_materials as m')->whereColumn('m.work_order_operation_id', 'o.id')
                ->whereIn('m.cutting_mode', ['sheet', 'length'])->where('m.required_qty', '>', 0))
            ->get(['w.item_id', 'w.planned_qty', 'o.completed_qty']);
        $out = [];
        foreach ($rows as $r) $out[$r->item_id] = ($out[$r->item_id] ?? 0) + max(0, (int) round((float) $r->planned_qty - (float) $r->completed_qty));
        return $out;
    }

    private function availableSets($runs): int
    {
        $sets = 0;
        foreach ($runs as $run) {
            $min = null;
            foreach ($run->lines as $l) if ((int) $l['per_set'] > 0) $min = min($min ?? PHP_INT_MAX, intdiv(max(0, (int) $l['actual_pieces'] - (int) $l['allocated_pieces']), (int) $l['per_set']));
            $sets += (int) ($min ?? 0);
        }
        return $sets;
    }

    /** 旧的已结束记录保留成本事实；尚未结束的记录统一要求下料人先选择实际来源。 */
    private function assertSourcesSelected(MfgCuttingRun $run, array $lines): void
    {
        if ($run->inventory_issue_transaction_id) $this->fail('cutting_issue_conflict', '这批已有历史扣料记录，请先核对原出库事实，不能重复领用。');
        foreach ($lines as $line) {
            if ((int) $line['actual_pieces'] <= 0) continue;
            if (! MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->where('item_id', $line['component_item_id'])
                ->whereIn('status', ['issued', 'awaiting_confirm', 'settled'])->exists())
                $this->fail('source_required', $line['component_item_name'].' 这批还没选择实际原料或余料，请先从本批选择来源。');
        }
    }

    private static function num(float $v): string { return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') ?: '0'; }

    private function assertFree(int $me): void
    {
        DispositionLaborService::assertNotTiming($me);
    }

    private function close(MfgCuttingRunSession $s, string $status, $endedAt = null): void
    {
        $ended = $endedAt ?? now();
        if ($ended->gt($deadline = $s->started_at->copy()->addHours(MfgTaskStateService::AUTO_STOP_HOURS))) $ended = $deadline;
        $s->update(['status' => $status, 'ended_at' => $ended, 'labor_minutes' => round(max(0, $s->started_at->diffInSeconds($ended, false)) / 60, 2)]);
    }

    private function summary(MfgCuttingRun $run): array
    {
        $minutes = $run->status === 'running' ? $this->liveMinutes($run) : (float) $run->labor_minutes;
        return ['id' => (int) $run->id, 'run_no' => $run->run_no, 'mode' => $run->mode,
            'bom_id' => $run->bom_id, 'bom_no' => $run->bom_no, 'bom_name' => $run->bom_name,
            'output_qty' => $run->output_qty, 'output_unit_name' => $run->output_unit_name,
            'output_warehouse_id' => $run->output_warehouse_id, 'output_location_id' => $run->output_location_id,
            'inventory_receipt_transaction_id' => $run->inventory_receipt_transaction_id,
            'output_item_id' => (int) $run->output_item_id, 'output_item_name' => $run->output_item_name, 'status' => $run->status,
            'status_label' => ['running' => '开料中', 'awaiting_confirm' => '产出已记录，待补齐实际余料', 'finished' => '已结束', 'cancelled' => '已作废'][$run->status] ?? $run->status,
            'business_version' => (int) $run->business_version, 'set_qty' => (int) $run->set_qty, 'total_pieces' => (int) $run->total_pieces,
            'allocated_pieces' => (int) $run->allocated_pieces, 'left_pieces' => max(0, (int) $run->total_pieces - (int) $run->allocated_pieces),
            'labor_minutes' => round($minutes, 1), 'allocated_minutes' => round((float) $run->allocated_minutes, 1),
            'minutes_per_piece' => (int) $run->total_pieces > 0 ? round((float) $run->labor_minutes / (int) $run->total_pieces, 3) : null,
            'started_by_name' => $run->started_by_name, 'started_at' => $run->started_at?->toDateTimeString(),
            'finished_by_name' => $run->finished_by_name, 'finished_at' => $run->finished_at?->toDateTimeString(), 'remark' => $run->remark,
            'warnings' => collect($run->lines)->flatMap(fn ($line) => array_merge($line['warnings'] ?? [], $line['output_warnings'] ?? []))->unique()->values()->all(),
            'waiting_reason' => $run->status === 'awaiting_confirm' ? $this->waitingReason($run) : null];
    }

    private function waitingReason(MfgCuttingRun $run): string
    {
        $batches = MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->whereIn('status', ['issued', 'awaiting_confirm'])->orderBy('id')->get();
        return '开料记录 '.$run->run_no.' 已登记实际产出并停止计时；'.($batches->isEmpty() ? '成本阶段待完成。' : $batches->map(fn ($batch) =>
            $batch->status === 'issued' ? '批次 '.$batch->batch_no.' 尚未登记余料' : app(CuttingRemnantReceiptService::class)->waitingReason($batch))
                ->implode('；').'登记完成后即可分配本批净耗和工时。');
    }

    private function liveMinutes(MfgCuttingRun $run): float
    {
        $sum = 0.0;
        foreach (MfgCuttingRunSession::query()->where('cutting_run_id', $run->id)->get() as $s)
            $sum += $s->status === 'active' ? min(MfgTaskStateService::AUTO_STOP_HOURS * 60, max(0, $s->started_at->diffInSeconds(now(), false)) / 60) : (float) $s->labor_minutes;
        return $sum;
    }

    private function detail(MfgCuttingRun $run, ?object $actor): array
    {
        $me = $actor ? (int) $this->actorId($actor) : 0;
        $row = $this->summary($run);
        [$write, $revokeAll] = $this->access($actor, $run);
        $row['can_operate'] = $row['can_cancel'] = $write && $run->status === 'running';
        $stock = [];
        if ($run->mode === 'bom' && $run->status === 'running') {
            $issues = app(MaterialIssueService::class);
            foreach (Item::query()->whereIn('id', array_column($run->lines ?? [], 'component_item_id'))->get() as $item)
                if ($item->materialManagementMode() !== 'physical') $stock[(int) $item->id] = $issues->freeStockQty($item);
        }
        $row['lines'] = array_map(fn ($l) => array_diff_key($l, ['material_cost' => 1, 'allocated_material_cost' => 1, 'source_tracked' => 1]) + [
            'source_tracked' => $run->status === 'running' || ! empty($l['source_tracked']),
            'left_pieces' => max(0, (int) $l['actual_pieces'] - (int) $l['allocated_pieces']),
            // BOM 单件用量只供加工参考，实际库存与成本来自下料人选定来源及登记的余料。
            'material_per_piece' => empty($l['physical']) && isset($l['qty_per_set']) && (int) $l['per_set'] > 0 ? round((float) $l['qty_per_set'] / (int) $l['per_set'], 6) : null,
            'stock_available' => $stock[(int) $l['component_item_id']] ?? null,
            'left_material_qty' => isset($l['material_qty']) ? (float) bcsub((string) $l['material_qty'], (string) ($l['allocated_material_qty'] ?? '0'), 4) : null,
        ], $run->lines ?? []);
        $people = [];
        foreach (MfgCuttingRunSession::query()->where('cutting_run_id', $run->id)->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->get() as $s) {
            $p = &$people[(int) $s->employee_legacy_id];
            $p ??= ['employee_legacy_id' => (int) $s->employee_legacy_id, 'employee_name' => $s->employee_name, 'labor_minutes' => 0.0, 'timing' => false, 'started_at' => null];
            if ($s->status === 'active') {
                $p['timing'] = true; $p['started_at'] = $s->started_at?->toIso8601String();
                $p['labor_minutes'] += min(MfgTaskStateService::AUTO_STOP_HOURS * 60, max(0, $s->started_at->diffInSeconds(now(), false)) / 60);
            } else $p['labor_minutes'] += (float) $s->labor_minutes;
            unset($p);
        }
        $row['people'] = array_values(array_map(fn ($p) => ['labor_minutes' => round($p['labor_minutes'], 1)] + $p, $people));
        $row['my'] = ['timing' => (bool) ($people[$me]['timing'] ?? false), 'joined' => isset($people[$me])];
        if ($run->mode === 'free_stock') {
            $inputs = MfgCuttingRunInput::where('cutting_run_id', $run->id)->orderByDesc('id')
                ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->get();
            $row['inputs'] = $inputs->map(function ($input) use ($me, $revokeAll, $row) {
                $own = (int) $input->operator_legacy_id === $me;
                return $input->only(['id', 'item_id', 'item_code', 'item_name', 'spec', 'model', 'material_grade',
                    'unit_name', 'qty', 'status', 'operator_name', 'remark']) + [
                    'can_revoke' => $row['can_operate'] && $input->status === 'active' && ($revokeAll || $own),
                    'created_at' => $input->created_at?->toDateTimeString(), 'revoked_at' => $input->revoked_at?->toDateTimeString(),
                ] + ($own ? ['client_command_id' => $input->client_command_id] : []);
            })->all();
            $row['can_cancel'] = $row['can_cancel'] && !$inputs->contains('status', 'active');
            $row['output_warehouse_name'] = $run->output_warehouse_id
                ? DB::table('erp_warehouses')->where('id', $run->output_warehouse_id)->value('warehouse_name') : null;
            $row['output_location_name'] = $run->output_location_id
                ? DB::table('erp_locations')->where('id', $run->output_location_id)->value('location_name') : null;
            return $row + ['allocations' => [], 'sheet_batches' => [], 'sheet_items' => [], 'material_items' => []];
        }
        $row['allocations'] = MfgCuttingRunAllocation::query()->from('erp_mfg_cutting_run_allocations as a')->join('erp_mfg_work_orders as w', 'w.id', '=', 'a.work_order_id')
            ->leftJoin('erp_mfg_work_order_operations as o', 'o.id', '=', 'a.work_order_operation_id')->where('a.cutting_run_id', $run->id)
            ->orderBy('a.id')->select(['a.work_order_id', 'a.work_order_operation_id', 'w.work_order_no', 'w.sales_order_no', 'w.item_name',
                'o.operation_name', 'a.allocated_by_name', 'a.unit_ids', 'a.unit_qty', 'a.pieces', 'a.labor_minutes'])->selectRaw('DATE(a.created_at) AS date')
            ->get()->groupBy(fn ($a) => json_encode([$a->work_order_id, $a->work_order_operation_id, $a->allocated_by_name, $a->date]))
            ->map(function ($allocations) {
                $a = $allocations->first();
                $numbered = $allocations->flatMap(fn ($allocation) => $allocation->unit_ids ?? [])->unique()->count();
                return ['work_order_id' => (int) $a->work_order_id, 'work_order_no' => $a->work_order_no, 'sales_order_no' => $a->sales_order_no,
                    'item_name' => $a->item_name, 'operation_name' => $a->operation_name, 'allocated_by_name' => $a->allocated_by_name, 'date' => $a->date,
                    'unit_qty' => max($numbered, (int) $allocations->whereNull('unit_ids')->max('unit_qty')),
                    'pieces' => (int) $allocations->sum('pieces'), 'labor_minutes' => round((float) $allocations->sum('labor_minutes'), 1)];
            })->values()->all();
        $row['sheet_batches'] = MfgCuttingBatch::query()->where('cutting_run_id', $run->id)->orderBy('id')->get(['id', 'batch_no', 'item_id', 'cutting_run_id', 'status', 'business_version'])
            ->map(fn ($b) => ['id' => (int) $b->id, 'batch_no' => $b->batch_no, 'item_id' => (int) $b->item_id, 'status' => $b->status,
                'business_version' => (int) $b->business_version, 'waiting_reason' => app(CuttingRemnantReceiptService::class)->waitingReason($b),
                'status_label' => ['issued' => '切割中，待登记余料', 'awaiting_confirm' => '待下料人登记结算', 'settled' => '已结算'][$b->status] ?? $b->status]
                + app(CuttingRemnantReceiptService::class)->batchConfirmation($b, false, $actor))->values()->all();
        $row['sheet_items'] = array_values(array_map(fn ($l) => ['item_id' => $l['component_item_id'], 'item_name' => $l['component_item_name']],
            collect($run->lines)->filter(fn ($l) => $l['mode'] === 'sheet' && ! empty($l['physical']))->unique('component_item_id')->all()));
        $row['material_items'] = array_values(array_map(fn ($l) => ['item_id' => $l['component_item_id'], 'item_name' => $l['component_item_name'], 'mode' => $l['mode'],
            'physical' => (bool) $l['physical'], 'unit_name' => $l['unit_name'] ?? null, 'unit_code' => $l['unit_code'] ?? null,
            'cutting_measure_role' => $l['cutting_measure_role'] ?? null, 'cutting_metric_factor' => $l['unit_metric_factor'] ?? null,
            'measure_unit' => $l['mode'] === 'sheet' ? 'm2' : 'm'],
            collect($run->lines)->filter(fn ($l) => $run->status === 'running' || ! empty($l['source_tracked']) || ! empty($l['physical']))->unique('component_item_id')->all()));
        return $row;
    }
}
