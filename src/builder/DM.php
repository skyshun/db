<?php
declare(strict_types=1);

namespace bingher\db\builder;

use Exception;
use PDO;
use think\db\Builder;
use think\db\BaseQuery as Query;
use think\db\Raw;

/**
 * 达梦数据库驱动
 */
class DM extends Builder
{
    private const IDENTIFIER = '(?:"(?:[^"]|"")+"|[A-Za-z_][A-Za-z0-9_$#]*)';

    protected $selectSql = 'SELECT%DISTINCT% %FIELD% FROM %TABLE%%JOIN%%WHERE%%GROUP%%HAVING%%UNION%%ORDER% %LIMIT%%COMMENT%';

    /**
     * INSERT ALL SQL表达式.
     *
     * @var string
     */
    protected $insertAllSql = '%INSERT%%EXTRA% INTO %TABLE%%PARTITION% (%FIELD%) VALUES %DATA% %DUPLICATE%%COMMENT%';

    /**
     * 设置锁机制
     * @access protected
     * @param  Query      $query 查询对象
     * @param  bool|false $lock
     * @return string
     */
    protected function parseLock(Query $query, $lock = false): string
    {
        if (!$lock) {
            return '';
        }

        return ' FOR UPDATE NOWAIT ';
    }

    /**
     * table分析.
     *
     * @param Query $query  查询对象
     * @param array|string $tables 表名
     *
     * @return string
     */
    protected function parseTable(Query $query, array | string $tables): string
    {
        $item    = [];
        $options = $query->getOptions();

        foreach ((array) $tables as $key => $table) {
            if ($table instanceof Raw) {
                $item[] = $this->parseRaw($query, $table);
                continue;
            }

            // 在转换物理表名之前，用 ThinkORM 原始的键查找别名。
            $name = is_numeric($key) ? $table : $key;
            $alias = is_numeric($key) ? ($options['alias'][$name] ?? null) : $table;
            if (is_numeric($key) && preg_match('/^(\S+)\s+(?:AS\s+)?(' . self::IDENTIFIER . ')$/iD', $name, $match)) {
                [, $name, $alias] = $match;
            }
            $sql = $this->identifier($query, $query->fitTable($name));
            if ($alias !== null) {
                $sql .= ' ' . $this->identifier($query, $alias);
            }
            $item[] = $sql;
        }

        return implode(',', $item);
    }



    /** 只处理完整标识符路径。显式双引号、通配符和 SQL 表达式保留原意。 */
    private function identifier(Query $query, string $key, bool $strict = false, bool $field = false): string
    {
        $part = self::IDENTIFIER;
        if (!preg_match('/^(?:' . $part . '\.)*(?:' . $part . '|\*)$/D', $key)) {
            if ($strict && !ctype_digit($key)) {
                throw new Exception('not support data:' . $key);
            }
            return $key;
        }

        preg_match_all('/' . $part . '|\*/', $key, $matches);
        $parts = $matches[0];
        if ($field && count($parts) === 2) {
            $table = $parts[0];
            if ($table === '__TABLE__') {
                $table = $query->getTable();
                $table = is_array($table) ? current($table) : $table;
            }
            $qualifier = $query->getOptions('alias')[$table] ?? $table;
            if ($qualifier !== $parts[0]) {
                return $this->identifier($query, $qualifier . '.' . $parts[1], true);
            }
        }

        $case = $query->getConfig('identifier_case');
        foreach ($parts as $i => $value) {
            if ($value === '*' || $value[0] === '"') {
                continue;
            }
            $value = match ($case) {
                'upper' => strtoupper($value),
                'lower' => strtolower($value),
                default => $value,
            };
            $parts[$i] = '"' . $value . '"';
        }
        return implode('.', $parts);
    }

    /** 字段别名属于返回接口，不按物理列名转换。 */
    private function fieldAlias(int | string $key, string $field): array
    {
        if (!is_numeric($key)) {
            return [$key, $field];
        }
        if (preg_match('/^([\w.]+)\s+AS\s+(\w+)$/iD', $field, $match)) {
            return [$match[1], $match[2]];
        }
        return [$field, null];
    }

    protected function parseField(Query $query, array $fields): string
    {
        if (!$query->getConfig('identifier_case') || !$fields) {
            return parent::parseField($query, $fields);
        }
        $sql = [];
        foreach ($fields as $key => $field) {
            if ($field instanceof Raw) {
                $sql[] = $this->parseRaw($query, $field);
                continue;
            }
            [$field, $alias] = $this->fieldAlias($key, (string) $field);
            $column = $this->parseKey($query, $field);
            if ($alias !== null) {
                if (!preg_match('/^' . self::IDENTIFIER . '$/D', $alias)) {
                    throw new Exception('not support data:' . $alias);
                }
                $column .= ' AS ' . ($alias[0] === '"' ? $alias : '"' . $alias . '"');
            }
            $sql[] = $column;
        }
        return implode(',', $sql);
    }

    /** ORDER BY 允许引用 SELECT 的别名，引用时须与 AS 中的拼写完全一致。 */
    protected function parseOrder(Query $query, array $order): string
    {
        if ($order && $query->getConfig('identifier_case')) {
            $aliases = [];
            foreach ((array) $query->getOptions('field') as $key => $field) {
                if (is_string($field)) {
                    [, $alias] = $this->fieldAlias($key, $field);
                    if ($alias !== null && preg_match('/^\w+$/D', $alias)) {
                        $aliases[$alias] = true;
                    }
                }
            }
            foreach ($order as $key => $value) {
                if (!is_string($value)) {
                    continue;
                }
                [$name, $sort] = is_numeric($key) ? explode(' ', $value . ' ', 2) : [$key, $value];
                if (isset($aliases[$name])) {
                    $sort = strtoupper(trim($sort));
                    $order[$key] = new Raw('"' . $name . '"' . (in_array($sort, ['ASC', 'DESC'], true) ? ' ' . $sort : ''));
                }
            }
        }
        return parent::parseOrder($query, $order);
    }

    /**
     * 字段和表名处理
     * @access public
     *
     * @param Query $query  查询对象
     * @param mixed $key    字段名
     * @param bool  $strict 严格检测
     *
     * @return string
     */
    public function parseKey(Query $query, mixed $key, bool $strict = false): string
    {
        if (is_int($key)) {
            return (string) $key;
        } elseif ($key instanceof Raw) {
            return $this->parseRaw($query, $key);
        }

        $key = trim($key);

        if (preg_match('/^([\w.]+)->(\w+)$/D', $key, $match)) {
            return $this->identifier($query, $match[1], $strict, true) . '."' . $match[2] . '"';
        }
        return $this->identifier($query, $key, $strict, true);
    }

    /**
     * 随机排序
     * @access protected
     * @param  Query $query 查询对象
     * @return string
     */
    protected function parseRand(Query $query): string
    {
        return 'DBMS_RANDOM.value';
    }


    /**
     * 设置是否REPLACE.
     *
     * @param bool $replace 是否使用REPLACE写入数据
     *
     * @return $this
     */
    public function replace(bool $replace = true)
    {
        return $this;
    }

    /**
     * Partition 分析.
     *
     * @param Query        $query     查询对象
     * @param string|array $partition 分区
     *
     * @return string
     */
    protected function parsePartition(Query $query, $partition): string
    {
        if ('' == $partition) {
            return '';
        }

        if (is_string($partition)) {
            $partition = explode(',', $partition);
        }

        return ' PARTITION (' . implode(' , ', $partition) . ') ';
    }

    /**
     * ON DUPLICATE KEY UPDATE 分析.
     *
     * @param Query $query     查询对象
     * @param mixed $duplicate
     *
     * @return string
     */
    protected function parseDuplicate(Query $query, $duplicate): string
    {
        if ('' == $duplicate) {
            return '';
        }

        if ($duplicate instanceof Raw) {
            return ' ON DUPLICATE KEY UPDATE ' . $this->parseRaw($query, $duplicate) . ' ';
        }

        if (is_string($duplicate)) {
            $duplicate = explode(',', $duplicate);
        }

        $updates = [];
        foreach ($duplicate as $key => $val) {
            if (is_numeric($key)) {
                $val       = $this->parseKey($query, $val);
                $updates[] = $val . ' = VALUES(' . $val . ')';
            } elseif ($val instanceof Raw) {
                $updates[] = $this->parseKey($query, $key) . ' = ' . $this->parseRaw($query, $val);
            } else {
                $name      = $query->bindValue($val, $query->getConnection()->getFieldBindType($key));
                $updates[] = $this->parseKey($query, $key) . ' = :' . $name;
            }
        }

        return ' ON DUPLICATE KEY UPDATE ' . implode(' , ', $updates) . ' ';
    }

    /**
     * 生成insertall SQL.
     *
     * @param Query $query   查询对象
     * @param array $dataSet 数据集
     *
     * @return string
     */
    public function insertAll(Query $query, array $dataSet): string
    {
        $options = $query->getOptions();
        $bind    = $query->getFieldsBindType();

        // 获取合法的字段
        if (empty($options['field']) || '*' == $options['field']) {
            $allowFields = array_keys($bind);
        } else {
            $allowFields = $options['field'];
        }

        $fields = [];
        $values = [];

        foreach ($dataSet as $data) {
            $data = $this->parseData($query, $data, $allowFields, $bind);

            $values[] = '( ' . implode(',', array_values($data)) . ' )';

            if (!isset($insertFields)) {
                $insertFields = array_keys($data);
            }
        }

        foreach ($insertFields as $field) {
            $fields[] = $this->parseKey($query, $field);
        }

        return str_replace(
            ['%INSERT%', '%EXTRA%', '%TABLE%', '%PARTITION%', '%FIELD%', '%DATA%', '%DUPLICATE%', '%COMMENT%'],
            [
                !empty($options['replace']) ? 'REPLACE' : 'INSERT',
                $this->parseExtra($query, $options['extra']),
                $this->parseTable($query, $options['table']),
                $this->parsePartition($query, $options['partition']),
                implode(' , ', $fields),
                implode(' , ', $values),
                $this->parseDuplicate($query, $options['duplicate']),
                $this->parseComment($query, $options['comment']),
            ],
            $this->insertAllSql
        );
    }

    /**
     * 生成insertall SQL
     * @access public
     * @param  Query    $query   查询对象
     * @param  array    $keys 键值
     * @param  array    $values 数据
     * @return string
     */
    public function insertAllByKeys(Query $query, array $keys, array $datas): string
    {
        $options = $query->getOptions();
        $bind    = $query->getFieldsBindType();
        $fields  = [];
        $values  = [];

        foreach ($keys as $field) {
            $fields[] = $this->parseKey($query, $field);
        }

        foreach ($datas as $data) {
            foreach ($data as $key => &$val) {
                if (!$query->isAutoBind()) {
                    $val = PDO::PARAM_STR == $bind[$keys[$key]] ? '\'' . $val . '\'' : $val;
                } else {
                    $val = $this->parseDataBind($query, $keys[$key], $val, $bind);
                }
            }
            $values[] = '( ' . implode(',', $data) . ' )';
        }

        return str_replace(
            ['%INSERT%', '%EXTRA%', '%TABLE%', '%PARTITION%', '%FIELD%', '%DATA%', '%DUPLICATE%', '%COMMENT%'],
            [
                !empty($options['replace']) ? 'REPLACE' : 'INSERT',
                $this->parseExtra($query, $options['extra']),
                $this->parseTable($query, $options['table']),
                $this->parsePartition($query, $options['partition']),
                implode(' , ', $fields),
                implode(' , ', $values),
                $this->parseDuplicate($query, $options['duplicate']),
                $this->parseComment($query, $options['comment']),
            ],
            $this->insertAllSql
        );
    }

}
