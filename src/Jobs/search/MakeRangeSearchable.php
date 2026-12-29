<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace app\queue\redis\search;

use Erikwang2013\WebmanScout\Searchable;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use Webman\RedisQueue\Consumer;
use Webman\RedisQueue\Redis as QueueRedis;

class MakeRangeSearchable implements Consumer
{


    // 要消费的队列名
    public $queue = 'scout_make_range';

    // 连接名，对应 plugin/webman/redis-queue/redis.php 里的连接`
    public $connection = 'default';


    /**
     * Handle the job.
     *
     * @return void
     */
    public function consume($data)
    {
        if (empty($data['model']) || !isset($data['start']) || !isset($data['end'])) {
            throw new \InvalidArgumentException('scout_make_range payload is missing model/start/end.');
        }

        $modelClass = $data['model'];
        if (
            ! is_string($modelClass)
            || ! class_exists($modelClass)
            || ! is_subclass_of($modelClass, Model::class)
            || ! in_array(Searchable::class, class_uses_recursive($modelClass), true)
        ) {
            throw new \InvalidArgumentException('scout_make_range payload model must be a searchable Eloquent model class.');
        }

        try {
            $model = new $modelClass();

            $models = $model::makeAllSearchableQuery() // @phpstan-ignore staticMethod.notFound
                ->whereBetween($model->getScoutKeyName(), [(int) $data['start'], (int) $data['end']]) // @phpstan-ignore method.notFound
                ->get()
                ->filter(function ($m) {
                    return $m->shouldBeSearchable();
                });

            if ($models->isEmpty()) {
                return;
            }

            // 与 MakeSearchable / syncMakeSearchable 保持一致：回调可能过滤掉全部模型
            $models = $models->first()->makeSearchableUsing($models);

            if ($models->isEmpty()) {
                return;
            }

            $models->first()->searchableUsing()->update($models);
        } catch (Throwable $e) {
            $attempts = (int) ($data['attempts'] ?? 1);
            if ($attempts < 5) {
                $data['attempts'] = $attempts + 1;
                QueueRedis::send('scout_make_range', $data, 5);
            }
            throw $e;
        }
    }
}
