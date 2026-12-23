<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\PaymentRequestAccess;
use App\Services\Erp\PaymentRequestAttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PaymentRequestAttachmentController extends Controller
{
    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestAttachmentService $files,
    ) {}

    public function upload(Request $request): JsonResponse
    {
        $actions = match ($request->input('attachment_type')) {
            'receipt' => ['pay'],
            'invoice' => ['invoice', 'pay'],
            'refund_proof' => ['refund'],
            default => ['create'],
        };
        $actor = $this->access->authorize($request, ...$actions);
        $data = $request->validate([
            'attachment_type' => ['required', 'string', Rule::in(array_keys(PaymentRequestAttachmentService::LIMITS))],
            'file' => 'required|file|max:15360',
        ], [
            'attachment_type.in' => '请选择有效的付款附件类型。',
            'file.max' => '单个附件不能超过 15 MB。',
        ]);

        return response()->json(['data' => $this->files->upload($data['file'], $data['attachment_type'], (int) $actor->legacy_id)], 201);
    }

    public function file(Request $request, int $attachmentId): StreamedResponse
    {
        return $this->files->file($attachmentId, $this->access->authorize($request), $request->boolean('download'));
    }

    public function myPayee(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request, 'create');

        return response()->json(['data' => $this->files->myPayee((int) $actor->legacy_id)]);
    }

    public function saveMyPayee(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request, 'create');
        $data = $request->validate([
            'payee_type' => 'required|string|in:wechat_qr,alipay_qr,bank',
            'qr_attachment_id' => 'exclude_if:payee_type,bank|required|integer|min:1',
            'bank_name' => 'exclude_unless:payee_type,bank|required|string|max:160',
            'bank_account' => 'exclude_unless:payee_type,bank|required|string|max:120',
            'remark' => 'nullable|string|max:255',
        ], [
            'qr_attachment_id.required' => '请上传个人收款码。',
            'bank_name.required' => '请填写开户银行。',
            'bank_account.required' => '请填写银行卡号。',
        ]);

        return response()->json(['data' => $this->files->saveMyPayee($actor, $data)]);
    }
}
