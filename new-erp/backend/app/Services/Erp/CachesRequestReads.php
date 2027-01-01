<?php

namespace App\Services\Erp;

use Illuminate\Http\Request;

/** 仅供 scoped 服务的只读查询使用。长驻进程和同一 Kernel 下的连续请求都不能串用授权快照。 */
trait CachesRequestReads
{
    private ?Request $readRequest = null;
    private array $requestReads = [];

    public function clearCache(): void
    {
        $this->requestReads = [];
        $this->readRequest = null;
    }

    private function rememberRead(string $key, callable $load): mixed
    {
        $request = request();
        // 看板 GET 在同一事务内读取多个投影，仍应共用读快照。写请求、后台命令及显式锁读不复用。
        if (!$request->isMethodSafe() || !$request->route()) {
            $this->clearCache();
            return $load();
        }
        if ($request !== $this->readRequest) {
            $this->clearCache();
            $this->readRequest = $request;
        }
        if (!array_key_exists($key, $this->requestReads)) $this->requestReads[$key] = $load();

        return $this->requestReads[$key];
    }
}
