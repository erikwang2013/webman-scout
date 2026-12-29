<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace Erikwang2013\WebmanScout\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * 队列消费者只接受 Eloquent Collection / Model 的序列化数据。
 *
 * unserialize 会执行对象里的 __wakeup/__destruct 等魔术方法，若队列被其他服务写入，
 * 任意对象都能变成对象注入入口。这里先用 allowed_classes 只放行 Collection / Model
 * 子类，其余对象变成 __PHP_Incomplete_Class（不触发魔术方法），随后再校验元素类型。
 */
class QueuePayload
{
    public static function unserializeModels($payload): Collection
    {
        if (! is_string($payload) || $payload === '') {
            throw new \RuntimeException('scout queue payload is not a serialized string.');
        }

        preg_match_all('/[OC]:\d+:"([^"]+)"/', $payload, $matches);

        $allowed = [];
        foreach (array_unique($matches[1]) as $class) {
            if (class_exists($class) && (is_a($class, Collection::class, true) || is_subclass_of($class, Model::class))) {
                $allowed[] = $class;
            }
        }

        $models = unserialize($payload, ['allowed_classes' => $allowed]);

        if (! $models instanceof Collection || $models->isEmpty()) {
            throw new \RuntimeException('scout queue payload is not a serialized Eloquent collection.');
        }

        foreach ($models as $model) {
            if (! $model instanceof Model) { // @phpstan-ignore instanceof.alwaysTrue
                throw new \RuntimeException('scout queue payload contains a non-model item.');
            }
        }

        return $models;
    }
}
