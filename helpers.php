<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

use Erikwang2013\WebmanScout\EngineManager;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Meilisearch\Client as MeilisearchClient;

// ThinkPHP loads its own guarded helpers (app/event/config/base_path) when the
// App boots, after Composer autoload files. Defining them here would shadow
// ThinkPHP's versions and break `php think service:discover` with exit 255.
$scoutThinkPhp = class_exists(\think\App::class);

if (! $scoutThinkPhp && ! function_exists('app')) {
    /**
     * Get the available container instance.
     *
     * @param  string|null  $abstract
     * @param  array  $parameters
     * @return mixed|\Illuminate\Contracts\Foundation\Application
     */
    function app($abstract = null, array $parameters = [])
    {
        if (is_null($abstract)) {
            return Container::getInstance();
        }

        return Container::getInstance()->make($abstract, $parameters);
    }
}

if (! $scoutThinkPhp && ! function_exists('event')) {
    /**
     * Dispatch an event and call the listeners.
     *
     * @param  string|object  $event
     * @param  mixed  $payload
     * @param  bool  $halt
     * @return array|null
     */
    function event(...$args)
    {
        return Container::getInstance()->make(Dispatcher::class)->dispatch(...$args);
    }
}

if (! $scoutThinkPhp && ! function_exists('base_path')) {
    /**
     * Webman / Laravel 提供 base_path()，其他宿主（Hyperf / ThinkPHP / Yii / 原生 PHP）没有，
     * 而包内 src/config/.../app.php 会用它取 XunSearch 配置目录，缺了就 fatal。
     *
     * @param  string  $path
     * @return string
     */
    function base_path($path = '')
    {
        $base = getcwd();

        return $path === '' ? $base : rtrim($base, '/\\') . '/' . ltrim($path, '/');
    }
}

if (! function_exists('scout_config')) {
    /**
     * Read a Scout option relative to the active config root (see ScoutConfig).
     *
     * @param  string|null  $key
     * @return mixed
     */
    function scout_config(?string $key = null, $default = null)
    {
        return \Erikwang2013\WebmanScout\ScoutConfig::get($key, $default);
    }
}

if (! $scoutThinkPhp && ! function_exists('config')) {
    /**
     * Laravel-style config() polyfill for hosts without one (Yii2 / Yii3).
     *
     * Yii2: reads Yii::$app->params via dot notation.
     * Yii3: reads the params source registered by ScoutConfig::setSource()
     * (see Erikwang2013\WebmanScout\Yii3\ScoutConfigProvider).
     */
    function config($key = null, $default = null)
    {
        if (class_exists(\yii\base\Application::class) && isset(\Yii::$app)) {
            if ($key === 'app.debug') {
                return (bool) \Yii::$app->debug;
            }

            $params = \Yii::$app->params;
            foreach (explode('.', (string) $key) as $segment) {
                if (! is_array($params) || ! array_key_exists($segment, $params)) {
                    return $default;
                }
                $params = $params[$segment];
            }

            return $params;
        }

        return \Erikwang2013\WebmanScout\ScoutConfig::getSource((string) $key, $default);
    }
}

// Illuminate is optional since v2.3.6 (ThinkPHP apps must not get Illuminate's
// global env() helper via illuminate/support). Bind only when it is installed.
if (class_exists(Container::class)) {
    if (class_exists(MeilisearchClient::class)) {
        Container::getInstance()->singleton(MeilisearchClient::class, function () {
            $c = scout_config('meilisearch', []);

            return new MeilisearchClient(
                $c['host'] ?? 'http://127.0.0.1:7700',
                $c['key'] ?? null
            );
        });
    }

    Container::getInstance()->singleton(Dispatcher::class, function ($app) {
        return new Dispatcher($app);
    });

    Container::getInstance()->singleton(EngineManager::class, function ($app) {
        return new EngineManager($app);
    });
}
