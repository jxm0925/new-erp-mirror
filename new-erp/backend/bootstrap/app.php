<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use App\Exceptions\Erp\WorkOrderDomainException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use OSS\Core\OssException;
use OSS\Http\RequestCore_Exception;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // 初始密码与管理员设密一样保留首尾空格，避免自动建号后无法用原密码登录。
        $middleware->trimStrings(except: ['default_password', 'default_password_confirmation']);
        $middleware->append(HandleCors::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureErpAuthenticated::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\FilterInventoryAmounts::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['default_password', 'default_password_confirmation']);
        // OSS 的原始报文可能随 Flysystem 异常链进入日志或调试响应。下载流在控制器返回后才读取，
        // 因此在框架 report 和 render 共用的入口替换异常，不保留含凭据的 previous。
        $safeOssError = static fn () => new HttpException(502, 'OSS 文件访问失败，请检查网络、访问凭据与存储空间权限。');
        $exceptions->map(OssException::class, $safeOssError);
        $exceptions->map(RequestCore_Exception::class, $safeOssError);
        $exceptions->map(FilesystemException::class, static function (FilesystemException $error) use ($safeOssError) {
            for ($cause = $error->getPrevious(); $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof OssException || $cause instanceof RequestCore_Exception) return $safeOssError();
            }
            return $error;
        });

        // 各 Controller 的按钮权限校验统一抛出“无按钮权限：<权限码>”，这里把权限码换成权限名称，
        // 让业务人员看得懂缺的是哪项权限；原权限码仍放在 details 里便于管理员排查。
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception, $request) {
            $prefix = '无按钮权限：';
            if ($exception->getStatusCode() !== 403 || !str_starts_with($exception->getMessage(), $prefix) || !$request->is('api/*')) return null;
            $codes = array_values(array_filter(array_map('trim', explode(' 或 ', substr($exception->getMessage(), strlen($prefix))))));
            $names = \Illuminate\Support\Facades\DB::table('erp_rbac_permissions')->whereIn('code', $codes)->pluck('name', 'code');
            $labels = array_map(fn ($code) => '「'.($names[$code] ?? $code).'」', $codes);
            $message = '当前账号没有'.implode('或', $labels).'权限，请联系管理员开通。';
            return response()->json(['message' => $message, 'error_code' => 'forbidden', 'errors' => ['permission' => [$message]], 'details' => ['permission_codes' => $codes]], 403);
        });
        $exceptions->render(function (WorkOrderDomainException $exception, $request) {
            // 直接调拨接口与仓库命令共用幂等账本。业务拒绝和重放必须保留同一状态码，避免被当成未知故障重试。
            if ($request->is('api/v1/erp/production/*', 'api/v1/erp/shipment-packing/operations/*', 'api/v1/erp/sales/*', 'api/v1/erp/warehouse/*', 'api/v1/erp/inventory/warehouse-*', 'api/v1/erp/inventory/scan/*',
                'api/v1/erp/inventory/transfers', 'api/v1/erp/inventory/transfers/*',
                'api/v1/erp/inventory/material-physicals/*/transfer', 'api/v1/erp/inventory/material-physical-transfers/*')) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'error_code' => $exception->errorCode,
                    'errors' => [$exception->errorCode => [$exception->getMessage()]],
                    'details' => $exception->details,
                ], $exception->status);
            }
        });
        $exceptions->render(function (ValidationException $exception, $request) {
            if ($request->is('api/v1/erp/production/*', 'api/v1/erp/shipment-packing/operations/*/actual-materials*', 'api/v1/erp/sales/*', 'api/v1/erp/warehouse/*', 'api/v1/erp/inventory/warehouse-*', 'api/v1/erp/inventory/scan/*')) {
                return response()->json([
                    'message' => '请求参数校验失败。',
                    'error_code' => 'validation_error',
                    'errors' => $exception->errors(),
                    'details' => [],
                ], 422);
            }
        });
        $exceptions->render(function (QueryException $exception, $request) {
            if (! $request->is('api/v1/erp/production/*', 'api/v1/erp/sales/*', 'api/v1/erp/warehouse/*', 'api/v1/erp/inventory/warehouse-*', 'api/v1/erp/inventory/scan/*')) return;
            $sqlState = (string) $exception->getCode();
            $driverCode = (string) ($exception->errorInfo[1] ?? '');
            $concurrency = $sqlState === '40001' || in_array($driverCode, ['1205', '1213'], true);
            $conflict = $sqlState === '23000' || $driverCode === '1062';
            $code = $concurrency ? 'concurrency_conflict' : ($conflict ? 'persistence_conflict' : 'persistence_error');
            return response()->json([
                'message' => $concurrency ? '业务数据正在被其他请求更新，请刷新后重试。' : ($conflict ? '业务数据发生唯一性冲突，请刷新后重试。' : '业务数据保存失败，请联系管理员。'),
                'error_code' => $code,
                'errors' => [$code => [$concurrency ? '并发写入未完成。' : ($conflict ? '数据冲突导致写入未完成。' : '写入未完成。')]],
                'details' => ['sql_state' => $sqlState, 'driver_code' => $driverCode],
            ], $concurrency || $conflict ? 409 : 500);
        });
    })->create();
