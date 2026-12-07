<?php

namespace hammer\db;


use hammer\error\Interruption;
use hammer\sys\Sys;
use models\Manger;

class DbModel
{
    public         $isAlive           = false;
    private        $pk                = null;
    private static $columnInfo      = [];//表的字段结构
    private        $attrsRecord     = array();
    private        $className         = '';
    private        $hasInitAttrs    = false;
    private        $forceInsert     = false;
    private        $onDuplicateSets = [];
    public         $attributes        = array();
    public         $bindArray         = array();
    public         $conditions        = array();
    public         $order             = '';
    public         $page              = array(
        'pageNo' => 0,
        'size'   => 100,
    );
    private        $_logState         = false;
    private        $_logs             = [];

    private $dbCnn = null;


    /**
     * @return static
     */
    public static function model()
    {
        $calledClass = get_called_class();
        return new $calledClass($calledClass);
    }

    public function __construct($className = __CLASS__)
    {
        $this->className = $className;
        $this->afterConstruct();
    }

    /**
     * @param $key
     * @param $val
     * @throws \Exception
     */
    public function __set($key, $val)
    {
        $this->initAttributes();
        if (isset($this->getFileds()[$key]))
            $key = $this->getFileds()[$key];
        if (isset($this->attrsRecord[$key]))
        {
            if($this->attrsRecord[$key]['isReadOnly']){
                return false;
            }
            //var_dump([$key,$val]);
            if ((is_null($this->attrsRecord[$key]['value']) && !is_null($val)) || $this->attrsRecord[$key]['value'] != $val)
            {
                $this->attrsRecord[$key]['isChange'] = true;
            }
            $this->attrsRecord[$key]['value'] = $val;
            $this->attributes[$key]             = $val;
        }
        else
        {
            Sys::app()->logData([$this, $this->getFileds()], 'getFileds');
            throw new \Exception($this->className . '.' . $key . ' not exist(set');
        }
    }

    public function __get($key)
    {
        $this->initAttributes();
        if (isset($this->getFileds()[$key]))
            $key = $this->getFileds()[$key];
        if (isset($this->attrsRecord[$key]))
        {
            return $this->attrsRecord[$key]['value'];
        }
        else
        {
            Sys::app()->logData([$this, $this->getFileds()], 'getFileds');
            throw new \Exception($this->className . '.' . $key . ' not exist(get');
        }
    }

    public function clearRecord()
    {
        foreach ($this->attrsRecord as $attr => $_)
        {
            $this->attrsRecord[$attr]['value']    = null;
            $this->attrsRecord[$attr]['isChange'] = false;
            unset($this->attrsRecord[$attr]['bindValue']);
            $this->attributes[$attr] = null;
        }
        $this->conditions = [];
        $this->bindArray  = [];
    }

    /**
     * 字段映射，有些原数据库字段起的不尽人意，或者有歧义，又不方便修改
     * @return array
     */
    public function getFileds()
    {
        return [];
    }

    public function getConnection()
    {
        return Sys::app()->db('sl_master');
    }

    public function getReadDb()
    {
        return Sys::app()->db('sl_slave');
    }

    public function getWriteDb()
    {
        return Sys::app()->db('sl_master');
    }

    /**
     * @return string
     */
    public function getTableName()
    {
        return '';
    }

    public function getAttributes()
    {
        return $this->attributes;
    }

    public function initAttributes()
    {
        if ($this->hasInitAttrs)
            return false;
        $tableName = $this->getTableName();
        if (!isset(self::$columnInfo[$tableName]))
        {
            self::$columnInfo[$tableName] = ['columns' => [], 'pk' => ''];
            $result                         = $this->getConnection()->setText('show full columns from ' . $this->getTableName() . ';')->queryAll();
            foreach ($result as $row)
            {
                $row['value']                                             = null;
                $row['isChange']                                          = false;
                $row['isReadOnly']=false;
                if($row['Extra']==='VIRTUAL GENERATED'){
                    $row['isReadOnly'] = true;
                }
                self::$columnInfo[$tableName]['columns'][$row['Field']] = $row;
                if (is_null($this->pk) && strstr($row['Key'], 'PRI'))
                    self::$columnInfo[$tableName]['pk'] = $row['Field'];
            }
        }
        $this->attrsRecord  = self::$columnInfo[$tableName]['columns'];
        $this->pk             = self::$columnInfo[$tableName]['pk'];
        $this->hasInitAttrs = true;
    }

    /**
     * 如果有 $this->pk，一般被视为update,但是有整体插入的设置，所以加个强制插入标识
     */
    public function setForceInsert()
    {
        $this->forceInsert = true;
    }

    public function setConditions($param = [])
    {
        $this->conditions = $param;
    }

    public function compare($attr, $isEq = false)
    {
        $this->initAttributes();
        $value = $this->$attr;
        if (is_null($value))
            return;
        $this->conditions[$attr]                 = $isEq ? "`$attr`=:$attr" : "`$attr` like :$attr";
        $this->attrsRecord[$attr]['bindValue'] = $isEq ? $value : "%$value%";
        $this->bindArray[':' . $attr]            = $isEq ? $value : "%$value%";
    }

    public function in($key, $range)
    {
        if (count($range))
            $this->conditions[] = '`' . $key . '` in ("' . join('","', $range) . '")';
    }

    public function notIn($key, $range)
    {
        if (count($range))
            $this->conditions[] = '`' . $key . '` not in ("' . join('","', $range) . '")';
    }

    public function addCondition($str)
    {
        $this->conditions[] = $str;
    }

    /**
     * @param $order
     * @return $this
     */
    public function order($order)
    {
        if ($order)
            $this->order = ' ' . $order . ' ';
        return $this;
    }

    public function page($pageNo = 1, $size = 20)
    {
        $this->page = array(
            'pageNo' => $pageNo,
            'start'  => intval($pageNo - 1) * $size,
            'length' => $size,
            'size'   => $size,
        );
    }

    public function count()
    {
        return $this->getConnection()->setText('SELECT count(*) FROM ' . $this->getTableName() . (count($this->conditions) ? ' where ' . join(' and ', $this->conditions) : '') . ' LIMIT 1')->bindArray($this->bindArray)->queryScalar();
    }

    public function find()
    {
        $this->page['total']     = $this->count();
        $this->page['pageTotal'] = ceil($this->page['total'] / intval($this->page['size']));
        return $this->getConnection()->setText('SELECT * FROM ' . $this->getTableName() . (count($this->conditions) ? ' where ' . join(' and ', $this->conditions) : '') . $this->order . ' LIMIT ' . intval($this->page['start']) . ',' . intval($this->page['length']))->bindArray($this->bindArray)->queryAll();
    }

    /**
     * @param $data
     * @return $this/DbModel
     */
    private function __loadValues($data)
    {
        $this->initAttributes();
        foreach ($this->attrsRecord as $key => $attribute)
        {
            if (isset($data[$key]))
            {
                if ($attribute['Type'] === 'json')
                {
                    $tmp                                = json_decode($data[$key], true);
                    $this->attrsRecord[$key]['value'] = $tmp;
                    $this->attributes[$key]             = $tmp;
                }
                else
                {
                    $this->attrsRecord[$key]['value'] = $data[$key];
                    $this->attributes[$key]             = $data[$key];
                }

            }
        }
        $this->afterLoadValues();
        return $this;
    }

    public function afterLoadValues()
    {

    }

    public function afterConstruct()
    {

    }

    /**
     * @param $data
     * @return $this
     */
    public function loadValues($data)
    {
        $this->initAttributes();
        foreach ($this->attrsRecord as $key => $attribute)
        {
            if (isset($data[$key]))
                $this->$key = $data[$key];
        }
        $this->afterLoadValues();
        return $this;
    }

    /**
     * @param $pk
     * @return $this|bool
     */
    public function findByPk($pk)
    {
        $this->initAttributes();
        $row = $this->getConnection()->setText('SELECT * FROM ' . $this->getTableName() . ' WHERE `' . $this->pk . '`=:' . $this->pk . ';')->bind(':' . $this->pk, $pk)->queryRow();
        if ($row)
        {
            $this->loadValues($row);
            return $this;
        }
        else
        {
            return false;
        }
    }

    /**
     * @param $pk
     * @param $msg
     * @param $code
     * @return $this|DbModel
     */
    public function findByPkNotNull($pk, $msg, $code)
    {
        $result = $this->findByPk($pk);
        if ($result === false)
        {
            Interruption::model($msg, $code)->setDebugData([$this->getTableName(), $pk])->run();
        }
        return $result;
    }

    /**
     * @param $pk
     * @return $this|DbModel
     */
    public function tryFindByPk($pk)
    {
        $result = $this->findByPk($pk);
        if ($result === false)
        {
            return static::model();
        }
        return $result;
    }

    /**
     * @param $attributes
     * @return static[]
     */
    public function findAllByAttributes($attributes)
    {
        $this->initAttributes();
        $sqls = array();
        $bind = array();
        foreach ($attributes as $key => $val)
        {

            if (!isset($this->attrsRecord[$key]))
            {
                if (is_numeric($key))
                {
                    $sqls[] = $val;
                }
                continue;
            }
            if (is_array($val))
            {
                $vkeys = [];
                foreach ($val as $vi => $v)
                {
                    $vkey        = ":{$key}_{$vi}";
                    $vkeys[]     = $vkey;
                    $bind[$vkey] = $v;
                }
                $sqls[':' . $key] = "`$key` in (" . join(',', $vkeys) . ")";
            }
            else
            {
                $sqls[':' . $key] = "`$key`=:$key";
                $bind[':' . $key] = $val;
            }


        }
        $sql='SELECT * FROM ' . $this->getTableName() . ' WHERE ' . join(' and ', $sqls) . $this->order . ';';
        //var_dump($sql,$bind);
        $table       = $this->getConnection()->setText('SELECT * FROM ' . $this->getTableName() . ' WHERE ' . join(' and ', $sqls) . $this->order . ';')->bindArray($bind)->queryAll();
        //var_dump($table);
        $this->order = '';
        $list        = array();
        if ($table)
        {
            foreach ($table as $row)
            {
                $tmp    = call_user_func_array(array(
                    get_class($this),
                    'model'
                ), array());
                $list[] = $tmp->loadValues($row);
            }
            return $list;
        }
        else
        {
            return array();
        }
    }

    /**
     * @param $attributes
     * @return $this
     */
    public function findByAttributes($attributes)
    {
        $this->initAttributes();
        $sqls = array();
        $bind = array();
        foreach ($attributes as $key => $val)
        {
            if (!isset($this->attrsRecord[$key]))
                continue;
            $sqls[':' . $key] = "`$key`=:$key";
            $bind[':' . $key] = $val;
        }
        $row = $this->getConnection()->setText('SELECT * FROM ' . $this->getTableName() . ' WHERE ' . join(' and ', $sqls) . ' LIMIT 1;')->bindArray($bind)->queryRow();
        if ($this->_logState)
        {
            $this->_logs[] = ['SELECT * FROM ' . $this->getTableName() . ' WHERE ' . join(' and ', $sqls) . ' LIMIT 1;', $bind];
        }
        if ($row)
        {
            return $this->loadValues($row);
        }
        else
        {
            return false;
        }
    }

    /**
     * @return static[]
     */
    public function findAll()
    {
        $table = $this->getConnection()->setText('SELECT * FROM ' . $this->getTableName())->queryAll();
        $list  = array();
        if ($table)
        {
            foreach ($table as $row)
            {
                $tmp    = call_user_func_array(array(
                    get_class($this),
                    'model'
                ), array());
                $list[] = $tmp->loadValues($row);
            }
            return $list;
        }
        else
        {
            return array();
        }
    }

    public function save()
    {
        $this->initAttributes();
        $sqls = array();
        $bind = array();
        //var_export($this->attrsRecord);
        foreach ($this->attrsRecord as $key => $attribute)
        {
            if (!$attribute['isChange'])
                continue;
            $sqls[':' . $key] = "`$key`=:$key";
            if ($attribute['Type'] === 'json' && !is_string($attribute['value']))
            {
                $bind[':' . $key] = json_encode($attribute['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            else
            {
                $bind[':' . $key] = $attribute['value'];
            }
            $this->attrsRecord[$key]['isChange'] = false;
        }
        if (isset($this->attrsRecord['utime']))
            $sqls[] = 'utime=unix_timestamp()';
        if (count($bind))
        {
            if (!is_null($this->pk) && !$this->attrsRecord[$this->pk]['isChange'] && $this->attrsRecord[$this->pk]['value'])
            {
                $bind[':' . $this->pk] = $this->attrsRecord[$this->pk]['value'];
                return $this->getConnection()->setText('update ' . $this->getTableName() . ' set ' . join(',', $sqls) . ' where `' . $this->pk . '`=:' . $this->pk . ';')->bindArray($bind)->execute();
            }
            else
            {
                $cmd      = $this->getConnection()->setText('INSERT  INTO ' . $this->getTableName() . ' SET ' . join(',', $sqls) . ';')->bindArray($bind);
                $rowCount = $cmd->execute();
                $id       = $cmd->lastInsertId();
                if (empty($id))
                    return false;
                $pk        = $this->pk;
                $this->$pk = $id;;
                return $rowCount;
            }
        }
        return 0;
    }

    public function setOnDuplicateSet(array $keyVals)
    {
        $this->onDuplicateSets = $keyVals;
    }

    public function trySave()
    {
        $this->initAttributes();
        $sqls       = array();
        $bind       = array();
        $isPkChange = false;
        foreach ($this->attrsRecord as $key => $attribute)
        {
            if (!$attribute['isChange'])
                continue;
            $sqls[':' . $key]                      = "`$key`=:$key";
            $bind[':' . $key]                      = $attribute['value'];
            $this->attrsRecord[$key]['isChange'] = false;
            if ($key == $this->pk)
                $isPkChange = true;
        }
        if (isset($this->attrsRecord['utime']))
            $sqls[] = 'utime=unix_timestamp()';
        if (count($bind))
        {
            if ($isPkChange === false && !is_null($this->pk) && !$this->attrsRecord[$this->pk]['isChange'] && $this->attrsRecord[$this->pk]['value'] && $this->forceInsert === false)
            {
                $bind[':' . $this->pk] = $this->attrsRecord[$this->pk]['value'];
                try
                {
                    $sql = 'update ' . $this->getTableName() . ' set ' . join(',', $sqls) . ' where `' . $this->pk . '`=:' . $this->pk . ';';
                    if (count($this->conditions))
                    {
                        $conds = [];
                        foreach ($this->conditions as $ci => $cv)
                        {
                            if (isset($this->attrsRecord[$ci]))
                            {
                                $conds[':c_' . $ci] = "`$ci`=:c_$ci";
                                $bind[':c_' . $ci]  = $cv;
                            }
                            else
                            {
                                $conds[] = $cv;
                            }
                        }
                        $sql                = str_replace(';', ' and ' . join(' and ', $conds) . ';', $sql);
                        $this->conditions = [];
                    }
                    return $this->getConnection()->setText($sql)->bindArray($bind)->execute();
                } catch (\Exception $e)
                {
                    return false;
                }
            }
            else
            {
                $sql = 'INSERT IGNORE  INTO ' . $this->getTableName() . ' SET ' . join(',', $sqls) . ' ;';

                if (count($this->onDuplicateSets))
                {
                    $sets = [];
                    foreach ($this->onDuplicateSets as $si => $sv)
                    {
                        if (intval($si) === $si)
                        {
                            $sets[] = $sv;
                        }
                        else
                        {
                            $sets[':s_' . $si] = "`$si`=:s_$si";
                            $bind[':s_' . $si] = $sv;
                        }
                    }
                    $sql                     = str_replace(';', 'on duplicate key update ' . join(',', $sets) . ';', $sql);
                    $this->onDuplicateSets = [];
                }
                $cmd = $this->getConnection()->setText($sql)->bindArray($bind);
                $cmd->execute();
                $id = $cmd->lastInsertId();
                if (empty($id))
                    return false;
                $pk                                    = $this->pk;
                $this->$pk                             = $id;
                $this->attrsRecord['id']['isChange'] = false;
                return true;
            }
        }

    }

    /**
     * 查询表详情详细信息
     * @param string $field
     * @param array $where
     * @param bool $isSlave
     * @return array|bool
     * @throws \models\error\ArgsError
     * @throws \models\error\DbError
     */
    public function simpleSelect($field = "*", $where = array(), $isSlave = false)
    {
        if (empty($where))
        {
            return false;
        }
        $bind    = [];
        $bindVal = [];
        foreach ($where as $key => $value)
        {
            if (!empty($value))
            {
                $bindVal[":$key"] = $value;
                $bind[]           = "$key=:$key";
            }
        }
        if (empty($bind))
        {
            return false;
        }
        $whereStr = implode(" and ", $bind);
        $sql      = "select {$field} from " . $this->getTableName() . " where {$whereStr}";
        if ($isSlave)
        {
            return $this->getReadDb()->setText($sql)->bindArray($bindVal)->queryRow();
        }
        else
        {
            return $this->getWriteDb()->setText($sql)->bindArray($bindVal)->queryRow();
        }
    }

    /**
     * 设置utf8mb4链接
     */
    public static function setUtf8mb4()
    {
        self::model()->getConnection()->setText('set names utf8mb4;')->execute();
    }

    public function getPkVal()
    {
        return $this->attrsRecord[$this->getPkField()]['value'];
    }

    public function getPkField()
    {
        $this->initAttributes();
        return $this->pk;
    }

    public function setLogState($state)
    {
        $this->_logState = $state === true;
    }

    public function getLogs()
    {
        return $this->_logs;
    }
}

