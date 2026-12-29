<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace Erikwang2013\WebmanScout\Concerns;

use InvalidArgumentException;

/**
 * 过滤器/排序字符串会把字段名直接拼进查询语法，字段名来自 where()/orderBy()，
 * 必须校验，避免把查询语法（AND/OR/逗号、空白）注入到引擎侧。
 */
trait ValidatesFilterField
{
    protected function assertFilterField(string $field): void
    {
        if (preg_match('/^[A-Za-z0-9_.\-]+$/', $field) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid filter field [%s].', $field));
        }
    }
}
