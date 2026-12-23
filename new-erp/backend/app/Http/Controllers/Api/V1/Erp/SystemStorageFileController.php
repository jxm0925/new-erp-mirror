<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\StorageFileCatalog;
use App\Services\Erp\StorageFileCleanupService;
use App\Services\Erp\StorageFileManagementService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SystemStorageFileController extends Controller
{
    public function __construct(
        private readonly AuthContextService $auth,
        private readonly StorageFileManagementService $files,
    ) {}

    public function index(Request $request)
    {
        [, $manage] = $this->authorizeActor($request);
        $filters = $request->validate([
            'page' => 'nullable|integer|min:1|max:2147483647',
            'per_page' => 'nullable|integer|min:1|max:100',
            'keyword' => 'nullable|string|max:200',
            'module' => ['nullable', Rule::in(array_keys(StorageFileCatalog::MODULES))],
            'disk' => 'nullable|in:oss,public,local',
            'usage_status' => 'nullable|in:in_use,historical,unused',
            'file_type' => 'nullable|in:image,video,pdf,cad,document,archive,other',
            'can_clean' => 'nullable|boolean',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json($this->files->listing($filters, $manage));
    }

    public function detail(Request $request)
    {
        $this->authorizeActor($request);

        return response()->json(['data' => $this->files->detail($this->fileKey($request))]);
    }

    public function preview(Request $request)
    {
        [$actor] = $this->authorizeActor($request);

        return $this->files->stream($this->fileKey($request), true, $actor);
    }

    public function download(Request $request)
    {
        [$actor] = $this->authorizeActor($request);

        return $this->files->stream($this->fileKey($request), false, $actor);
    }

    public function scanOrphans(Request $request)
    {
        $this->authorizeActor($request);

        return response()->json($this->files->scan());
    }

    public function cleanup(Request $request, StorageFileCleanupService $cleanup)
    {
        [$user] = $this->authorizeActor($request, true);
        $payload = $request->validate([
            'items' => 'required|array|list|min:1|max:100',
            'items.*' => 'required|array',
            'items.*.file_key' => 'required|string|max:2048',
        ]);

        return response()->json($cleanup->cleanup($payload['items'], $user));
    }

    private function fileKey(Request $request): string
    {
        return $request->validate(['file_key' => 'required|string|max:2048'])['file_key'];
    }

    private function authorizeActor(Request $request, bool $write = false): array
    {
        $user = $request->attributes->get('erp_user') ?: $this->auth->currentUser($request);
        abort_unless($user, 401, '请先登录 ERP。');
        $permissions = $this->auth->permissionCodes($user);
        $manage = $this->auth->isSuperAdmin($user) || in_array('system.storage_files.manage', $permissions, true);
        abort_unless($manage || (! $write && in_array('system.storage_files.view', $permissions, true)),
            403, '没有执行此业务文件操作的权限。');

        return [$user, $manage];
    }
}
