<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace app\queue\redis\search;

use Erikwang2013\WebmanScout\Support\QueuePayload;
use Webman\RedisQueue\Consumer;

class MakeSearchable implements Consumer
{
    // 要消费的队列名
    public $queue = 'scout_make';

    // 连接名，对应 plugin/webman/redis-queue/redis.php 里的连接`
    public $connection = 'default';

    // 消费
    public function consume($models)
    {
        $models = QueuePayload::unserializeModels($models);

        $models = $models->first()->makeSearchableUsing($models);
        if ($models->isEmpty()) {
            return;
        }

        $models->first()->searchableUsing()->update($models);
    }
}
