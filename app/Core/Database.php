<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Database {
    private int $depth=0;
    public function __construct(public readonly Driver $driver){
    }
    public function rows(string $sql,array $p=[]):array{
        return $this->driver->execute($sql,$p)['rows'];
    }
    public function one(string $sql,array $p=[]):?array{
        return $this->rows($sql,$p)[0]??null;
    }
    public function run(string $sql,array $p=[]):int{
        return $this->driver->execute($sql,$p)['count'];
    }
    public function lock(string $sql,array $p=[]):?array{
        Problem::require($this->depth>0,'TRANSACTION','Lock requested outside a transaction.',500);
        return $this->one($sql.($this->driver->dialect()==='mysql'?' FOR UPDATE':''),$p);
    }
    public function insert(string $table,array $data):int {
        $this->identifier($table);
        foreach(array_keys($data) as $k)$this->identifier($k);
        $cols='`'.implode('`,`',array_keys($data)).'`';
        $this->run("INSERT INTO `$table` ($cols) VALUES (".implode(',',array_fill(0,count($data),'?')).')',array_values($data));
        return $this->driver->lastId();
    }
    public function update(string $table,int|string $id,array $data,string $pk='id'):int {
        $this->identifier($table);
        $this->identifier($pk);
        $set=[];
        foreach(array_keys($data)as $k){
            $this->identifier($k);
            $set[]="`$k`=?";
        }
        return $this->run("UPDATE `$table` SET ".implode(',',$set)." WHERE `$pk`=?",[...array_values($data),$id]);
    }
    public function transaction(callable $fn):mixed{
        if($this->depth>0)return $fn();
        $this->driver->begin();
        $this->depth++;
        try{
            $r=$fn();
            $this->driver->commit();
            return $r;
        }
        catch(\Throwable $e){
            $this->driver->rollback();
            throw $e;
        }
        finally{
            $this->depth--;
        }
    }
    public function record(string $table,int $id,bool $lock=false):array{
        $this->identifier($table);
        $sql="SELECT * FROM `$table` WHERE id=?";
        $r=$lock?$this->lock($sql,[$id]):$this->one($sql,[$id]);
        if(!$r)throw new Problem('NOT_FOUND','Record not found.',404);
        return $r;
    }
    /** A report uses one stable read-only snapshot, separate from recording its generation. */
    public function snapshot(callable $fn):mixed {
        if($this->depth>0) return $fn();
        if($this->driver->dialect()==='mysql') {
            $this->run('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->run('SET TRANSACTION READ ONLY');
        }
        return $this->transaction($fn);
    }
    public function identifier(string $s):void{
        if(!preg_match('/^[a-z][a-z0-9_]*$/D',$s))throw new \LogicException('Unsafe SQL identifier.');
    }
    public function inTransaction():bool{
        return $this->depth>0;
    }
}
