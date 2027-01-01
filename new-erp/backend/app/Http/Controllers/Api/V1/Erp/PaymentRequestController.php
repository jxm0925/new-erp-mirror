<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\PaymentPhoneBookService;
use App\Services\Erp\PaymentRequestAccess;
use App\Services\Erp\PaymentRequestApplicationService;
use App\Services\Erp\PaymentRequestQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentRequestController extends Controller
{
    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestQueryService $queries,
        private readonly PaymentRequestApplicationService $payments,
        private readonly PaymentPhoneBookService $phones,
    ) {}

    public function meta(Request $request): array
    {
        $actor = $this->access->authorizeRead($request);
        return ['data' => $this->queries->meta($request->query(), $actor, $this->perPage($request))];
    }

    public function index(Request $request): array
    {
        $actor = $this->access->authorizeRead($request);
        $params = $request->query();
        if (in_array($params['mine_only'] ?? null, ['true', 'false'], true)) {
            $params['mine_only'] = $request->boolean('mine_only');
        }
        return $this->queries->listing($params, $actor, $this->perPage($request));
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request, 'create');
        $id = $this->payments->create($request->all(), $actor);
        return response()->json(['data' => $this->queries->detail($id, $actor)], 201);
    }

    public function show(Request $request, int $id): array
    {
        return ['data' => $this->queries->detail($id, $this->access->authorizeRead($request))];
    }

    public function pay(Request $request, int $id): array
    {
        return $this->change($request, $id, 'pay', 'pay');
    }

    public function returnFix(Request $request, int $id): array
    {
        return $this->change($request, $id, 'return_fix', 'pay');
    }

    public function resubmitFix(Request $request, int $id): array
    {
        return $this->change($request, $id, 'resubmit_fix', 'create');
    }

    public function reject(Request $request, int $id): array
    {
        return $this->change($request, $id, 'reject', 'pay');
    }

    public function withdraw(Request $request, int $id): array
    {
        return $this->change($request, $id, 'withdraw', 'create');
    }

    public function invoice(Request $request, int $id): array
    {
        return $this->change($request, $id, 'invoice', 'invoice');
    }

    public function refund(Request $request, int $id): array
    {
        return $this->change($request, $id, 'refund', 'refund');
    }

    private function change(Request $request, int $id, string $action, string $permission): array
    {
        $actor = $this->access->authorize($request, $permission);
        $this->payments->change($id, $action, $request->all(), $actor);
        return ['data' => $this->queries->detail($id, $actor)];
    }

    public function phoneBook(Request $request): array
    {
        $this->access->authorize($request, 'phone_book');
        $data = $request->validate(['keyword' => 'nullable|string|max:120', 'status' => 'nullable|in:enabled,disabled']);
        return $this->phones->query($data['keyword'] ?? null, $data['status'] ?? null)->paginate($this->perPage($request))->toArray();
    }

    public function storePhone(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request, 'phone_book');
        return response()->json(['data' => $this->phones->save(null, $request->all(), $actor)], 201);
    }

    public function updatePhone(Request $request, int $id): array
    {
        $actor = $this->access->authorize($request, 'phone_book');
        return ['data' => $this->phones->save($id, $request->all(), $actor)];
    }

    public function deletePhone(Request $request, int $id): array
    {
        $actor = $this->access->authorize($request, 'phone_book');
        $this->phones->delete($id, $actor);
        return ['message' => '已删除号码。'];
    }

    private function perPage(Request $request): int
    {
        $value = $request->integer('per_page', 10);
        return $value > 0 ? min(100, $value) : 10;
    }
}
