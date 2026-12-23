<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PaymentPhoneBookService
{
    public function query(?string $keyword, ?string $status): Builder
    {
        $query = DB::table('erp_payment_phone_book')->orderBy('sort')->orderBy('id');
        if ($status) {
            $query->where('status', $status);
        }
        if ($keyword !== null && $keyword !== '') {
            $query->where(fn (Builder $q) => $q->where('phone_number', 'like', "%$keyword%")
                ->orWhere('owner_name', 'like', "%$keyword%")->orWhere('usage_label', 'like', "%$keyword%"));
        }

        return $query;
    }

    public function save(?int $id, array $input, object $actor): object
    {
        $required = $id === null ? 'required' : 'sometimes|required';
        $data = Validator::make($input, [
            'phone_number' => $required.'|string|max:40', 'owner_name' => $required.'|string|max:80',
            'usage_label' => $required.'|string|max:120', 'carrier' => 'nullable|string|max:40',
            'default_amount' => 'sometimes|required|numeric|gt:0|regex:/^\d{1,10}(\.\d{1,2})?$/D',
            'status' => 'sometimes|in:enabled,disabled', 'sort' => 'sometimes|integer|min:0|max:4294967295',
            'remark' => 'nullable|string|max:255',
        ], [], ['phone_number' => '号码或宽带账号', 'owner_name' => '归属部门或人员', 'usage_label' => '用途',
            'carrier' => '运营商', 'default_amount' => '默认充值金额', 'remark' => '备注'])->validate();

        try {
            return DB::transaction(function () use ($id, $actor, $data) {
                $table = DB::table('erp_payment_phone_book');
                $data += ['updated_by' => $actor->legacy_id, 'updated_at' => now()];
                $before = null;
                if ($id === null) {
                    $id = $table->insertGetId($data + ['created_by' => $actor->legacy_id, 'created_at' => now()]);
                } else {
                    $before = (clone $table)->where('id', $id)->lockForUpdate()->first();
                    abort_unless($before, 404, '号码不存在。');
                    (clone $table)->where('id', $id)->update($data);
                }

                $after = $table->find($id);
                $this->audit($id, $actor, $before, $after);
                return $after;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone_number' => '该号码或宽带账号已登记。']);
        }
    }

    public function delete(int $id, object $actor): void
    {
        // 已发起的充值单保存完整快照，不依赖号码簿行继续存在。
        DB::transaction(function () use ($id, $actor) {
            $query = DB::table('erp_payment_phone_book')->where('id', $id);
            $before = (clone $query)->lockForUpdate()->first();
            abort_unless($before, 404, '号码不存在。');
            $query->delete();
            $this->audit($id, $actor, $before, null);
        }, 3);
    }

    private function audit(int $id, object $actor, ?object $before, ?object $after): void
    {
        $snapshot = static fn (?object $row) => $row ? PaymentRequestWriter::json([
            'number_suffix' => mb_substr($row->phone_number, -4), 'status' => $row->status,
            'default_amount' => $row->default_amount, 'sort' => $row->sort,
        ]) : null;
        DB::table('erp_operation_logs')->insert([
            'module' => 'finance', 'action' => $after ? 'payment_phone_save' : 'payment_phone_delete',
            'target_type' => 'erp_payment_phone_book', 'target_id' => $id,
            'old_snapshot' => $snapshot($before), 'new_snapshot' => $snapshot($after),
            'operator_id' => $actor->legacy_id, 'operator_name' => PaymentRequestWriter::name($actor), 'created_at' => now(),
        ]);
    }
}
