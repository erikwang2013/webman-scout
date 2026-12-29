<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace Erikwang2013\WebmanScout;

use Closure;
use Illuminate\Database\Eloquent\SoftDeletes;

class ModelObserver
{
    /**
     * Indicates if Scout will dispatch the observer's events after all database transactions have committed.
     *
     * @var bool
     */
    public $afterCommit;

    /**
     * Indicates if Scout will keep soft deleted records in the search indexes.
     *
     * @var bool
     */
    protected $usingSoftDeletes;

    /**
     * Indicates if the model is currently force saving.
     *
     * @var bool
     */
    protected $forceSaving = false;

    /**
     * The class names that syncing is disabled for.
     *
     * @var array<class-string<\Illuminate\Database\Eloquent\Model>, bool>
     */
    protected static $syncingDisabledFor = [];

    /**
     * Create a new observer instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->afterCommit = scout_config('after_commit', false);
        $this->usingSoftDeletes = scout_config('soft_delete', false);
    }

    /**
     * Enable syncing for the given class.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $class
     * @return void
     */
    public static function enableSyncingFor($class)
    {
        unset(static::$syncingDisabledFor[$class]);
    }

    /**
     * Disable syncing for the given class.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $class
     * @return void
     */
    public static function disableSyncingFor($class)
    {
        static::$syncingDisabledFor[$class] = true;
    }

    /**
     * Determine if syncing is disabled for the given class or model.
     *
     * @param  object|class-string<\Illuminate\Database\Eloquent\Model>  $class
     * @return bool
     */
    public static function syncingDisabledFor($class)
    {
        $class = is_object($class) ? get_class($class) : $class;

        return isset(static::$syncingDisabledFor[$class]);
    }

    /**
     * Handle the saved event for the model.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function saved($model)
    {
        if (static::syncingDisabledFor($model)) {
            return;
        }

        if (! $this->forceSaving && ! $model->searchIndexShouldBeUpdated()) {
            return;
        }

        $this->runAfterCommit($model, function () use ($model) {
            if (! $model->shouldBeSearchable()) {
                if ($model->wasSearchableBeforeUpdate()) {
                    $model->unsearchable();
                }

                return;
            }

            $model->searchable();
        });
    }

    /**
     * Handle the deleted event for the model.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function deleted($model)
    {
        if (static::syncingDisabledFor($model)) {
            return;
        }

        if (! $model->wasSearchableBeforeDelete()) {
            return;
        }

        if ($this->usingSoftDeletes && $this->usesSoftDelete($model)) {
            $this->runAfterCommit($model, function () use ($model) {
                $this->whileForcingUpdate(function () use ($model) {
                    $this->saved($model);
                });
            });
        } else {
            $this->runAfterCommit($model, function () use ($model) {
                $model->unsearchable();
            });
        }
    }

    /**
     * Handle the force deleted event for the model.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function forceDeleted($model)
    {
        if (static::syncingDisabledFor($model)) {
            return;
        }

        $this->runAfterCommit($model, function () use ($model) {
            $model->unsearchable();
        });
    }

    /**
     * Handle the restored event for the model.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return void
     */
    public function restored($model)
    {
        $this->runAfterCommit($model, function () use ($model) {
            $this->whileForcingUpdate(function () use ($model) {
                $this->saved($model);
            });
        });
    }

    /**
     * after_commit 开启时，交给数据库连接在事务提交后执行；宿主不支持时立即执行。
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     */
    protected function runAfterCommit($model, Closure $callback): void
    {
        if ($this->afterCommit && method_exists($model, 'getConnection')) { // @phpstan-ignore function.alreadyNarrowedType
            $connection = $model->getConnection();
            if ($connection && method_exists($connection, 'afterCommit')) { // @phpstan-ignore function.alreadyNarrowedType, booleanAnd.leftAlwaysTrue
                $connection->afterCommit($callback);

                return;
            }
        }

        $callback();
    }

    /**
     * Execute the given callback while forcing updates.
     *
     * @param  \Closure  $callback
     * @return mixed
     */
    protected function whileForcingUpdate(Closure $callback)
    {
        $this->forceSaving = true;

        try {
            return $callback();
        } finally {
            $this->forceSaving = false;
        }
    }

    /**
     * Determine if the given model uses soft deletes.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return bool
     */
    protected function usesSoftDelete($model)
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model));
    }
}
