<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace Erikwang2013\WebmanScout\Engines;

use Erikwang2013\WebmanScout\Builder as AdvancedScoutBuilder;
use Erikwang2013\WebmanScout\Exceptions\NotSupportedException;
use Erikwang2013\WebmanScout\Support\Log;
use Erikwang2013\WebmanScout\Support\Cache;


class AdvancedXunSearchEngine extends XunSearchEngine
{
    use \Erikwang2013\WebmanScout\Concerns\RestoresBuilderPagination;

    /**
     * 高级查询条件处理器
     */
    protected array $conditionHandlers = [];

    /**
     * 高级搜索缓存键前缀
     */
    protected string $cachePrefix = 'xunsearch_advanced:';

    /**
     * 写操作递增该版本号，使旧缓存整体失效。
     */
    protected const CACHE_VERSION_KEY = 'xunsearch_advanced:version';
    protected const CACHE_VERSION_TTL = 315360000; // 10 年

    /**
     * 执行高级搜索
     */
    public function advancedSearch(AdvancedScoutBuilder $builder): array
    {
        $cacheEnabled = $builder->options['cache'] ?? scout_config('xunsearch.cache.enabled', true);
        $cacheTtl = $builder->options['cache_ttl'] ?? scout_config('xunsearch.cache.ttl', 300);
        $cacheKey = null;

        // 检查缓存
        if ($cacheEnabled) {
            $cacheKey = $this->getCacheKey($builder);
            if ($cached = $this->getAdvancedSearchCache($cacheKey)) {
                Log::debug('Advanced XunSearch cache hit', ['key' => $cacheKey]);
                return $this->applyResultProcessors($cached, $builder);
            }
        }

        $result = $this->performAdvancedSearch($builder);

        // 缓存未处理的结果，结果处理器在缓存读取后再应用
        if ($cacheEnabled && $cacheTtl > 0) {
            $this->setAdvancedSearchCache($cacheKey, $result, $cacheTtl);
        }

        return $this->applyResultProcessors($result, $builder);
    }

    /**
     * 应用结果处理器
     */
    protected function applyResultProcessors(array $result, AdvancedScoutBuilder $builder): array
    {
        if (method_exists($builder, 'getResultProcessors')) {
            foreach ($builder->getResultProcessors() as $processor) {
                $result = $processor($result);
            }
        }

        return $result;
    }

    /**
     * 执行高级搜索
     */
    protected function performAdvancedSearch(AdvancedScoutBuilder $builder): array
    {
        $indexName = $builder->index ?: $builder->model->searchableAs();

        // 空 IN 条件应匹配 0 条，而不是跳过条件后返回全部
        if ($this->hasEmptyInCondition($builder)) {
            return [
                'hits' => [],
                'total' => 0,
                'search_time' => 0.0,
                'search_cost' => 0,
                'related_queries' => [],
                'suggestions' => [],
                'facets' => [],
                'aggregations' => [],
            ];
        }

        $search = $this->xunsearch->refresh($indexName)->getSearch();

        // 构建查询
        $query = $this->buildAdvancedQuery($builder);
        $search->setQuery($query);

        // 设置搜索选项
        $this->applySearchOptions($search, $builder);

        // 应用高级条件
        $this->applyAdvancedConditions($search, $builder);

        // 应用排序
        $this->applyAdvancedSorts($search, $builder);

        // 设置分页
        $limit = $builder->limit ?: 20;
        $offset = $builder->offset ?: 0;
        
        // 执行搜索
        $rawResults = $search->setLimit($limit, $offset)->search();

        // 处理结果
        return $this->processAdvancedResults($rawResults, $search, $builder);
    }

    /**
     * 构建高级查询
     */
    protected function buildAdvancedQuery(AdvancedScoutBuilder $builder): string
    {
        $queryParts = [];

        // 添加主查询
        if ($builder->query) {
            // 检查是否为布尔查询
            if ($this->isBooleanQuery($builder->query)) {
                $queryParts[] = $builder->query;
            } else {
                // 添加字段限制
                $fields = $this->getQueryFields($builder);
                if ($fields) {
                    $queryParts[] = sprintf('%s:"%s"', $fields, addcslashes($builder->query, '"\\'));
                } else {
                    $queryParts[] = $builder->query;
                }
            }
        } else {
            // 如果没有查询词，使用通配符查询所有
            $queryParts[] = '*';
        }

        // 添加基础 where 条件
        foreach ($builder->wheres as $field => $value) {
            if (! $this->isValidField($field)) {
                continue;
            }
            if (is_array($value)) {
                // 范围查询
                if (count($value) === 2 && isset($value[0], $value[1])) {
                    $queryParts[] = "{$field}:[{$this->escapeRangeValue($value[0])} TO {$this->escapeRangeValue($value[1])}]";
                } elseif (!empty($value)) {
                    // IN 查询（XunSearch 无 IN，转为 OR 表达式）
                    $conditions = [];
                    foreach ($value as $item) {
                        $conditions[] = sprintf('%s:"%s"', $field, addcslashes((string) $item, '"\\'));
                    }
                    $queryParts[] = '(' . implode(' OR ', $conditions) . ')';
                }
            } else {
                // 精确匹配
                $queryParts[] = sprintf('%s:"%s"', $field, addcslashes((string) $value, '"\\'));
            }
        }

        // 添加 whereIn 条件
        foreach ($builder->whereIns as $field => $values) {
            if (! $this->isValidField($field)) {
                continue;
            }
            if ($conditions = $this->buildInQuery($field, (array) $values)) {
                $queryParts[] = $conditions;
            }
        }

        // 添加 whereNotIn 条件
        foreach ($builder->whereNotIns as $field => $values) {
            if (! $this->isValidField($field)) {
                continue;
            }
            if ($conditions = $this->buildNotInQuery($field, (array) $values)) {
                $queryParts[] = $conditions;
            }
        }

        // 添加高级 where 条件
        if (method_exists($builder, 'getAdvancedWheres')) {
            foreach ($builder->getAdvancedWheres() as $condition) {
                $queryParts[] = $this->buildConditionQuery($condition);
            }
        }

        // 组合查询
        $query = implode(' ', array_filter($queryParts));
        
        return $query;
    }

    /**
     * 检查是否为布尔查询
     */
    protected function isBooleanQuery(string $query): bool
    {
        if (str_contains($query, '(') || str_contains($query, ')')) {
            return true;
        }

        return preg_match('/\b(?:AND|OR|NOT|NEAR|SENTENCE|PARAGRAPH)\b/i', $query) === 1;
    }

    /**
     * 获取查询字段
     */
    protected function getQueryFields(AdvancedScoutBuilder $builder): string
    {
        if (isset($builder->options['fields'])) {
            $fields = $builder->options['fields'];
            return is_array($fields) ? implode(',', $fields) : $fields;
        }

        // 使用模型定义的搜索字段
        if (method_exists($builder->model, 'searchableFields')) {
            $fields = $builder->model->searchableFields();
            
            if (is_array($fields)) {
                return implode(',', array_keys($fields));
            }
        }

        return '';
    }

    /**
     * 构建条件查询
     */
    protected function buildConditionQuery(array $condition): string
    {
        $operator = $condition['operator'] ?? '';
        $options = $condition['options'] ?? [];

        if ($operator === 'fulltext') {
            $query = addcslashes((string) ($condition['query'] ?? $condition['value'] ?? ''), '"\\');
            $fields = $condition['fields'] ?? [];

            return $fields ? implode(',', $fields) . ':"' . $query . '"' : '"' . $query . '"';
        }

        $field = (string) ($condition['field'] ?? '');
        $value = $condition['value'] ?? null;

        if (! $this->isValidField($field)) {
            Log::warning('Invalid field name in XunSearch condition', ['field' => $field]);
            return '';
        }

        // 检查是否有自定义处理器
        if (isset($this->conditionHandlers[$operator])) {
            return $this->conditionHandlers[$operator]($field, $value, $options);
        }

        if ($operator === 'geo_distance' || $operator === 'geo_radius' || $operator === 'geo_bounding_box' || $operator === 'geo_polygon') {
            throw new NotSupportedException('XunSearch does not support geo filters.');
        }

        return match($operator) {
            'range' => $this->buildRangeQuery($field, $value),
            'date_range' => $this->buildDateRangeQuery($field, $value, $options),
            'in' => $this->buildInQuery($field, (array)$value),
            'not_in' => $this->buildNotInQuery($field, (array)$value),
            '>' => sprintf('%s:>"%s"', $field, addcslashes((string) $value, '"\\')),
            '>=' => sprintf('%s:>="%s"', $field, addcslashes((string) $value, '"\\')),
            '<' => sprintf('%s:<"%s"', $field, addcslashes((string) $value, '"\\')),
            '<=' => sprintf('%s:<="%s"', $field, addcslashes((string) $value, '"\\')),
            '!=' => sprintf('NOT %s:"%s"', $field, addcslashes((string) $value, '"\\')),
            'like' => sprintf('%s:*"%s"*', $field, addcslashes((string) $value, '"\\')),
            'starts_with' => sprintf('%s:"%s"*', $field, addcslashes((string) $value, '"\\')),
            'ends_with' => sprintf('%s:*"%s"', $field, addcslashes((string) $value, '"\\')),
            'exists' => "{$field}:[* TO *]",
            'missing' => "NOT {$field}:[* TO *]",
            'fuzzy' => $this->buildFuzzyQuery($field, $value, $options),
            'proximity' => $this->buildProximityQuery($field, $value, $options),
            default => sprintf('%s:%s%s', $field, $operator, addcslashes((string) $value, '"\\')),
        };
    }

    /**
     * 构建范围查询
     */
    protected function buildRangeQuery(string $field, array $range): string
    {
        $min = $range['range'][0] ?? null;
        $max = $range['range'][1] ?? null;
        
        if ($min !== null && $max !== null) {
            return "{$field}:[{$this->escapeRangeValue($min)} TO {$this->escapeRangeValue($max)}]";
        } elseif ($min !== null) {
            return "{$field}:>={$this->escapeRangeValue($min)}";
        } elseif ($max !== null) {
            return "{$field}:<={$this->escapeRangeValue($max)}";
        }

        return '';
    }

    /**
     * 构建日期范围查询
     */
    protected function buildDateRangeQuery(string $field, array $range, array $options): string
    {
        $min = $range['range'][0] ?? null;
        $max = $range['range'][1] ?? null;
        $format = $options['format'] ?? 'Y-m-d';

        if ($min instanceof \DateTime) {
            $min = $min->format($format);
        } elseif ($min === '') {
            $min = null;
        }

        if ($max instanceof \DateTime) {
            $max = $max->format($format);
        } elseif ($max === '') {
            $max = null;
        }

        return $this->buildRangeQuery($field, ['range' => [$min, $max]]);
    }

    /**
     * 构建模糊查询
     */
    protected function buildFuzzyQuery(string $field, $value, array $options): string
    {
        $distance = $options['distance'] ?? 1;
        return sprintf('%s:%s~%s', $field, addcslashes((string) $value, '"\\'), $distance);
    }

    /**
     * 构建邻近查询
     */
    protected function buildProximityQuery(string $field, $value, array $options): string
    {
        $distance = $options['distance'] ?? 5;
        return sprintf('"%s:%s"~%s', $field, addcslashes((string) $value, '"\\'), $distance);
    }

    /**
     * 应用搜索选项
     */
    protected function applySearchOptions(\XSSearch $search, AdvancedScoutBuilder $builder): void
    {
        // 设置模糊搜索
        if ($builder->options['fuzzy'] ?? scout_config('xunsearch.search.fuzzy', true)) {
            $search->setFuzzy(true);
        }

        // 设置自动同义词
        if ($builder->options['auto_synonym'] ?? scout_config('xunsearch.search.auto_synonym', true)) {
            if (method_exists($search, 'setAutoSynonyms')) {
                $search->setAutoSynonyms();
            }
        }

        // 设置搜索范围
        if ($range = $builder->options['range'] ?? null) {
            if (is_array($range) && count($range) === 2) {
                $search->setRange($range[0], $range[1]);
            }
        }

        // 设置权重
        if ($weights = $builder->options['weights'] ?? []) {
            foreach ($weights as $field => $weight) {
                $search->setWeight($field, $weight);
            }
        }

        // 设置折叠（去重）
        if ($collapse = $builder->options['collapse'] ?? null) {
            if (method_exists($search, 'setCollapse')) {
                $search->setCollapse($collapse);
            }
        }
    }

    /**
     * 应用高级条件
     */
    protected function applyAdvancedConditions(\XSSearch $search, AdvancedScoutBuilder $builder): void
    {
        // 这里可以添加更复杂的条件处理逻辑
        // XunSearch 的条件主要通过查询字符串实现，已在上面的 buildAdvancedQuery 中处理
    }

    /**
     * 应用高级排序
     */
    protected function applyAdvancedSorts(\XSSearch $search, AdvancedScoutBuilder $builder): void
    {
        $sorts = [];
        if (method_exists($builder, 'getSorts')) {
            $sorts = $builder->getSorts();
        }
        
        if (!empty($sorts)) {
            // XunSearch 只支持单字段排序，取第一个
            $sort = $sorts[0];
            $field = $sort['field'] ?? null;
            
            if ($field) {
                $type = $sort['type'] ?? null;
                // orderByVectorSimilarity / orderByGeoDistance 不写 direction，缺省按升序处理
                $descending = ($sort['direction'] ?? 'asc') === 'desc';
                if ($type === 'relevance' || $field === '_score') {
                    // 相关度排序（默认）
                    $search->setSort('_score', $descending);
                } elseif ($field === 'random') {
                    // 随机排序 - XunSearch 不支持，这里不做处理
                    Log::warning('XunSearch does not support random sorting');
                } else {
                    // 字段排序
                    $search->setSort($field, $descending);
                }
            }
        }
    }

    /**
     * 处理高级搜索结果
     */
    protected function processAdvancedResults(array $rawResults, \XSSearch $search, AdvancedScoutBuilder $builder): array
    {
        $results = [
            'hits' => [],
            'total' => $search->getLastCount(),
            'search_time' => $search->getLastTime(),
            'search_cost' => $search->getLastCost(),
            'related_queries' => [],
            'suggestions' => [],
            'facets' => [],
            'aggregations' => [],
        ];

        // 处理匹配的文档
        foreach ($rawResults as $doc) {
            $hit = [
                '_id' => $doc->id(),
                '_score' => $doc->score(),
                '_percent' => $doc->percent(),
                '_doc' => $doc->getFields(),
                '_terms' => $doc->terms(),
                '_matched' => $doc->matched(),
            ];

            // 添加高亮
            if ($builder->options['highlight'] ?? false) {
                if (method_exists($doc, 'highlight')) {
                    $hit['_highlight'] = $doc->highlight();
                }
            }

            // 添加相关性
            if ($builder->options['relevance'] ?? false) {
                if (method_exists($doc, 'relevance')) {
                    $hit['_relevance'] = $doc->relevance();
                }
            }

            $results['hits'][] = $hit;
        }

        // 获取相关查询
        if ($builder->query && ($builder->options['related'] ?? false)) {
            try {
                $results['related_queries'] = $search->getRelatedQuery($builder->query, 10);
            } catch (\Exception $e) {
                Log::warning('Failed to get related queries', ['error' => $e->getMessage()]);
            }
        }

        // 获取搜索建议
        if ($builder->options['suggest'] ?? false) {
            try {
                $results['suggestions'] = $search->getExpandedQuery($builder->query);
            } catch (\Exception $e) {
                Log::warning('Failed to get search suggestions', ['error' => $e->getMessage()]);
            }
        }

        // 添加分面信息
        if (method_exists($builder, 'getFacetConfig')) {
            $facets = $builder->getFacetConfig();
            if ($facets) {
                $results['facets'] = $this->buildFacets($search, $facets);
            }
        }

        // 添加聚合信息
        if (method_exists($builder, 'getAggregationConfig')) {
            $aggregations = $builder->getAggregationConfig();
            if ($aggregations) {
                $results['aggregations'] = $this->buildAggregations($search, $aggregations);
            }
        }

        return $results;
    }

    /**
     * 获取分面信息
     */
    protected function buildFacets(\XSSearch $search, array $facets): array
    {
        $facetResults = [];
        
        foreach ($facets as $field => $options) {
            try {
                $limit = $options['size'] ?? 10;
                $facetResults[$field] = $search->getFacets($field, $limit);
            } catch (\Exception $e) {
                Log::warning("Failed to get facet for field {$field}", ['error' => $e->getMessage()]);
                $facetResults[$field] = [];
            }
        }
        
        return $facetResults;
    }

    /**
     * 获取聚合信息
     */
    protected function buildAggregations(\XSSearch $search, array $aggregations): array
    {
        $aggResults = [];
        
        foreach ($aggregations as $name => $config) {
            try {
                $field = $config['field'];
                $type = $config['type'];
                
                switch ($type) {
                    case 'terms':
                        $size = $config['options']['size'] ?? 10;
                        $aggResults[$name] = $search->getTerms($field, $size);
                        break;
                        
                    case 'stats':
                        // XunSearch 不支持统计聚合，需要手动计算
                        $aggResults[$name] = $this->calculateStats($search, $field);
                        break;
                        
                    case 'range':
                        // XunSearch 支持范围聚合
                        $ranges = $config['options']['ranges'] ?? [];
                        $aggResults[$name] = $this->calculateRanges($search, $field, $ranges);
                        break;
                        
                    default:
                        Log::warning("Unsupported aggregation type: {$type}");
                        $aggResults[$name] = [];
                }
            } catch (\Exception $e) {
                Log::warning("Failed to get aggregation {$name}", ['error' => $e->getMessage()]);
                $aggResults[$name] = [];
            }
        }
        
        return $aggResults;
    }

    /**
     * 计算统计信息
     */
    protected function calculateStats(\XSSearch $search, string $field): array
    {
        $empty = ['count' => 0, 'min' => 0, 'max' => 0, 'avg' => 0, 'sum' => 0];

        try {
            // getTerms 返回 [字段值 => 文档数]；统计应基于字段值本身，而非文档数
            $terms = $search->getTerms($field, 1000);

            $count = 0;
            $sum = 0.0;
            $min = null;
            $max = null;

            foreach ($terms as $value => $freq) {
                if (! is_numeric($value) || (int) $freq <= 0) {
                    continue;
                }
                $number = (float) $value;
                $freq = (int) $freq;
                $count += $freq;
                $sum += $number * $freq;
                $min = $min === null ? $number : min($min, $number);
                $max = $max === null ? $number : max($max, $number);
            }

            if ($count === 0) {
                return $empty;
            }

            return [
                'count' => $count,
                'min' => $min,
                'max' => $max,
                'avg' => $sum / $count,
                'sum' => $sum,
            ];
        } catch (\Exception $e) {
            Log::warning("Failed to calculate stats for field {$field}", ['error' => $e->getMessage()]);
            return $empty;
        }
    }

    /**
     * 计算范围聚合
     */
    protected function calculateRanges(\XSSearch $search, string $field, array $ranges): array
    {
        $result = [];
        
        foreach ($ranges as $range) {
            try {
                $from = $range['from'] ?? null;
                $to = $range['to'] ?? null;
                $key = $range['key'] ?? "{$from}-{$to}";
                
                if ($from !== null && $to !== null) {
                    $query = "{$field}:[{$from} TO {$to}]";
                    $count = $search->count($query);
                    $result[$key] = $count;
                }
            } catch (\Exception $e) {
                Log::warning("Failed to calculate range for field {$field}", ['error' => $e->getMessage()]);
                $result[$range['key'] ?? 'unknown'] = 0;
            }
        }
        
        return $result;
    }

    /**
     * 获取缓存键
     */
    protected function getCacheKey(AdvancedScoutBuilder $builder): string
    {
        $params = [
            'index' => $builder->index ?: $builder->model->searchableAs(),
            'query' => $builder->query,
            'wheres' => $builder->wheres,
            'where_ins' => $builder->whereIns,
            'where_not_ins' => $builder->whereNotIns,
            'limit' => $builder->limit,
            'offset' => $builder->offset,
            'options' => $builder->options,
        ];

        // 添加高级条件
        if (method_exists($builder, 'getAdvancedWheres')) {
            $params['advanced_wheres'] = $builder->getAdvancedWheres();
        }

        if (method_exists($builder, 'getSorts')) {
            $params['sorts'] = $builder->getSorts();
        }

        // 分面 / 聚合结果也在缓存里，配置不同必须区分缓存键，否则会命中别的配置的结果
        if (method_exists($builder, 'getFacetConfig')) {
            $params['facets'] = $builder->getFacetConfig();
        }
        if (method_exists($builder, 'getAggregationConfig')) {
            $params['aggregations'] = $builder->getAggregationConfig();
        }

        $version = (int) $this->cacheStore()->get(self::CACHE_VERSION_KEY, 0);

        return $this->cachePrefix . $version . ':' . md5(serialize($params));
    }

    protected function cacheStore()
    {
        return Cache::store(scout_config('xunsearch.cache.store', 'file'));
    }

    /**
     * 写操作递增缓存版本号，旧缓存整体失效。
     */
    protected function invalidateSearchCache(): void
    {
        $store = $this->cacheStore();
        $version = (int) $store->get(self::CACHE_VERSION_KEY, 0);
        $store->put(self::CACHE_VERSION_KEY, $version + 1, self::CACHE_VERSION_TTL);
    }

    /**
     * 获取高级搜索缓存
     */
    protected function getAdvancedSearchCache(string $key)
    {
        return $this->cacheStore()->get($key);
    }

    /**
     * 设置高级搜索缓存
     */
    protected function setAdvancedSearchCache(string $key, array $data, int $ttl): void
    {
        $this->cacheStore()->put($key, $data, $ttl);
    }

    /**
     * 获取聚合结果
     */
    public function getAggregations(AdvancedScoutBuilder $builder): array
    {
        if (!method_exists($builder, 'getAggregationConfig') || $this->hasEmptyInCondition($builder)) {
            return [];
        }

        $indexName = $builder->index ?: $builder->model->searchableAs();
        $search = $this->xunsearch->refresh($indexName)->getSearch();
        
        // 设置查询
        if ($builder->query) {
            $search->setQuery($builder->query);
        }
        
        // 应用 where 条件
        $this->applyWheres($search, $builder);
        
        return $this->buildAggregations($search, $builder->getAggregationConfig());
    }

    /**
     * 获取分面结果
     */
    public function getFacets(AdvancedScoutBuilder $builder): array
    {
        if (!method_exists($builder, 'getFacetConfig') || $this->hasEmptyInCondition($builder)) {
            return [];
        }

        $indexName = $builder->index ?: $builder->model->searchableAs();
        $search = $this->xunsearch->refresh($indexName)->getSearch();
        
        // 设置查询
        if ($builder->query) {
            $search->setQuery($builder->query);
        }
        
        // 应用 where 条件
        $this->applyWheres($search, $builder);
        
        return $this->buildFacets($search, $builder->getFacetConfig());
    }

    /**
     * 语义搜索
     */
    public function semanticSearch(string $index, string $query, array $options = []): array
    {
        $search = $this->getSearch($index);
        
        // 设置语义搜索（XunSearch 3.0+）
        if (method_exists($search, 'setSemantic')) {
            $search->setSemantic(true);
        }
        
        $search->setQuery($query);
        
        // 设置参数
        $limit = $options['limit'] ?? 20;
        $offset = $options['offset'] ?? 0;
        $search->setLimit($limit, $offset);
        
        $results = $search->search();
        
        return $this->processAdvancedResults($results, $search, new AdvancedScoutBuilder(
            new class {
                public function searchableAs() { return 'dummy'; }
            },
            $query
        ));
    }

    /**
     * 拼音搜索
     */
    public function pinyinSearch(string $index, string $query, array $options = []): array
    {
        $search = $this->getSearch($index);
        
        // 设置拼音搜索
        if (method_exists($search, 'setPinyin')) {
            $search->setPinyin(true);
        }
        
        $search->setQuery($query);
        
        // 设置参数
        $limit = $options['limit'] ?? 20;
        $offset = $options['offset'] ?? 0;
        $search->setLimit($limit, $offset);
        
        $results = $search->search();
        
        return $this->processAdvancedResults($results, $search, new AdvancedScoutBuilder(
            new class {
                public function searchableAs() { return 'dummy'; }
            },
            $query
        ));
    }

    /**
     * 获取搜索分析报告
     */
    public function getSearchAnalysis(string $index, array $options = []): array
    {
        $search = $this->getSearch($index);
        
        try {
            return [
                'total_searches' => $search->getDbTotal(),
                'last_search_time' => $search->getLastTime(),
                'hot_queries' => $search->getHotQuery($options['hot_limit'] ?? 10),
                'related_queries' => isset($options['query']) ? $search->getRelatedQuery($options['query'], 10) : [],
                'search_logs' => $search->getSearchLog($options['log_limit'] ?? 50),
            ];
        } catch (\Exception $e) {
            Log::error('Failed to get search analysis', [
                'index' => $index,
                'error' => $e->getMessage(),
            ]);
            
            return [
                'total_searches' => 0,
                'last_search_time' => 0,
                'hot_queries' => [],
                'related_queries' => [],
                'search_logs' => [],
            ];
        }
    }

    /**
     * 重建索引
     */
    public function rebuildIndex(string $index): bool
    {
        try {
            $xsIndex = $this->getIndex($index);

            // XunSearch 没有直接的 rebuild 方法，我们可以通过清空并重新索引来实现
            $xsIndex->clean();
            $xsIndex->flushIndex();
            $this->invalidateSearchCache();

            Log::info('XunSearch index rebuilt', ['index' => $index]);
            
            return true;
        } catch (\Exception $e) {
            Log::error('Failed to rebuild XunSearch index', [
                'index' => $index,
                'error' => $e->getMessage(),
            ]);
            
            return false;
        }
    }

    /**
     * 优化索引
     */
    public function optimizeIndex(string $index): bool
    {
        try {
            $xsIndex = $this->getIndex($index);
            
            if (method_exists($xsIndex, 'optimize')) {
                $xsIndex->optimize();
                Log::info('XunSearch index optimized', ['index' => $index]);
                return true;
            }
            
            Log::warning('XunSearch optimize method not available');
            return false;
        } catch (\Exception $e) {
            Log::error('Failed to optimize XunSearch index', [
                'index' => $index,
                'error' => $e->getMessage(),
            ]);
            
            return false;
        }
    }

    /**
     * 获取引擎信息
     */
    public function getEngineInfo(): array
    {
        try {
            $version = 'Unknown';
            
            // 尝试获取版本信息
            if (defined('XS_APP_VERSION')) {
                $version = XS_APP_VERSION;
            } elseif (function_exists('xs_version')) {
                $version = xs_version();
            }
            
            return [
                'type' => 'xunsearch',
                'version' => $version,
                'supports_advanced' => true,
                'supports_semantic' => method_exists(\XSSearch::class, 'setSemantic'),
                'supports_pinyin' => method_exists(\XSSearch::class, 'setPinyin'),
                'supports_facets' => method_exists(\XSSearch::class, 'getFacets'),
                'supports_highlight' => true,
                'supports_cache' => true,
            ];
        } catch (\Exception $e) {
            return [
                'type' => 'xunsearch',
                'error' => $e->getMessage(),
                'version' => 'Unknown',
                'supports_advanced' => false,
            ];
        }
    }

    /**
     * 优化后的搜索方法，支持 AdvancedScoutBuilder
     */
    public function search($builder)
    {
        return $this->advancedSearch($builder);
    }

    /**
     * 优化后的分页方法，支持 AdvancedScoutBuilder
     */
    public function paginate($builder, $perPage, $page)
    {
        return $this->paginateWithoutMutatingBuilder($builder, $perPage, $page, function ($builder) {
            return $this->advancedSearch($builder);
        });
    }

    /**
     * 注册条件处理器
     */
    public function registerConditionHandler(string $operator, callable $handler): self
    {
        $this->conditionHandlers[$operator] = $handler;
        return $this;
    }

    /**
     * 获取搜索实例
     */
    protected function getSearch(string $name): \XSSearch
    {
        return $this->xunsearch->refresh($name)->getSearch();
    }

    /**
     * 获取索引实例
     */
    protected function getIndex(string $name): \XSIndex
    {
        return $this->xunsearch->task($name)->getIndex();
    }
}