<?php
namespace bingher\db\query;

use think\db\Query;
use think\db\Raw;
use think\helper\Str;

class DM extends Query
{
    /**
     * 表名添加schema
     *
     * @param string $tableName
     * @return string
     */
    public function fitTable(string $tableName)
    {
        // 闭包子查询会清空 options。显式空字符串表示使用会话的当前 Schema。
        $schema = $this->options['schema'] ?? $this->getConfig('schema')
            ?? strtoupper($this->getConfig('database'));
        if ($schema === '' || str_contains($tableName, '.') || str_contains($tableName, '(')) {
            return $tableName;
        }
        return $schema . '.' . $tableName;
    }

    /**
     * 得到当前或者指定名称的数据表.
     * @param bool $alias 是否返回数据表别名
     *
     * @return string|array|Raw
     */
    public function getTable(bool $alias = false)
    {
        if (isset($this->options['table'])) {
            $table =  $this->options['table'];
            if ($alias && is_string($table) && !empty($this->options['alias'][$table])) {
                return $this->options['alias'][$table];
            }
            return $table;
        }
        $name = $this->name;
        // Str::snake('USER') 会得到 u_s_e_r。保留已经是全大写的物理名称。
        if (!$this->getConfig('identifier_case') || strtoupper($name) !== $name) {
            $name = Str::snake($name);
        }
        return $this->fitTable($this->prefix . $name . $this->suffix);
    }

    /** 父类以表名为键，同一张表两次使用不同别名时会覆盖前一个。 */
    protected function tableStr(string $table): array | string
    {
        $tables = parent::tableStr($table);
        if (is_array($tables) && count($tables) <= substr_count($table, ',')) {
            return array_map('trim', explode(',', $table));
        }
        return $tables;
    }

    /** JOIN 的表名前缀由 ThinkORM 单独处理，同样要避免拆分全大写名称。 */
    protected function getJoinTable(array | string | Raw $join, ?string &$alias = null)
    {
        if (is_string($join) && $this->getConfig('identifier_case') && $this->prefix
            && preg_match('/^([A-Z_][A-Z0-9_]*|"(?:""|[^"])+")(?:\s+(?:[Aa][Ss]\s+)?(\w+))?$/D', trim($join), $match)) {
            $table = $match[1];
            $alias = $match[2] ?? $table;
            if (!str_starts_with($table, '"') && !str_starts_with($table, $this->prefix)) {
                $table = $this->prefix . $table . $this->suffix;
            }
            return $alias === $table ? $table : [$table => $alias];
        }
        return parent::getJoinTable($join, $alias);
    }
}
