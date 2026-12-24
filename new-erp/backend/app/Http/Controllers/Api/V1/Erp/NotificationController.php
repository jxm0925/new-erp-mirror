<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Notification\ErpNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotificationController extends Controller
{
    public function __construct(private readonly ErpNotificationService $notifications) {}

    public function summary(Request $request): JsonResponse
    {
        $params = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        return $this->data($this->notifications->summary($request->attributes->getInt('erp_legacy_id'), (int) ($params['limit'] ?? 10)));
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'category' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'in:all,unread,read,pending,resolved'],
            'keyword' => ['nullable', 'string', 'max:200'],
            'event_group_key' => ['nullable', 'string', 'max:160'],
        ]);
        return $this->data($this->notifications->paginate($request->attributes->getInt('erp_legacy_id'), $filters));
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        return $this->data($this->notifications->markRead($id, $request->attributes->getInt('erp_legacy_id')));
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $params = $request->validate(['category' => ['nullable', 'string', 'max:40']]);
        $count = $this->notifications->markAllRead($request->attributes->getInt('erp_legacy_id'), $params['category'] ?? null);
        return $this->data(['updated' => $count]);
    }

    public function publicScreenNotices(string $screenKey): JsonResponse
    {
        return $this->data($this->notifications->activeScreenNotices($screenKey, limit: 0));
    }

    private function data(mixed $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
