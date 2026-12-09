<?php

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessObject;

final class RegisteredFieldUpdateRegistry
{
    /** 领域写入只能由服务端注册，审批配置不能指定任意处理器。 */
    private const HANDLERS = [SalesOrderRegisteredFieldHandler::class];

    /** @return array<string, RegisteredFieldUpdateHandler> */
    public function handlers(ApprovalBusinessObject $object): array
    {
        $handlers = [];
        foreach (self::HANDLERS as $class) {
            $handler = app($class);
            $target = $handler->target($object);
            if ($target !== null) $handlers[$target['value']] = $handler;
        }
        return $handlers;
    }
}
