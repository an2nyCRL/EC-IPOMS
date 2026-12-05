<?php
declare(strict_types=1);
namespace EclissiTests;
use Eclissi\Core\Driver;
/** Test-only SQLite adapter when this sandbox lacks pdo_sqlite. Not loaded by production bootstrap. */
final class SqliteFfiDriver implements Driver {
    private \FFI $ffi;private mixed $handle;
    public function __construct(string $path=':memory:'){
        $this->ffi=\FFI::cdef('typedef struct sqlite3 sqlite3; typedef struct sqlite3_stmt sqlite3_stmt;
            int sqlite3_open(const char*,sqlite3**); int sqlite3_close(sqlite3*);
            const char* sqlite3_errmsg(sqlite3*); int sqlite3_prepare_v2(sqlite3*,const char*,int,sqlite3_stmt**,const char**);
            int sqlite3_bind_text(sqlite3_stmt*,int,const char*,int,void*); int sqlite3_bind_int64(sqlite3_stmt*,int,long long);
            int sqlite3_bind_null(sqlite3_stmt*,int); int sqlite3_step(sqlite3_stmt*); int sqlite3_finalize(sqlite3_stmt*);
            int sqlite3_column_count(sqlite3_stmt*); const char* sqlite3_column_name(sqlite3_stmt*,int);
            const unsigned char* sqlite3_column_text(sqlite3_stmt*,int); long long sqlite3_column_int64(sqlite3_stmt*,int);
            int sqlite3_column_type(sqlite3_stmt*,int); int sqlite3_changes(sqlite3*); long long sqlite3_last_insert_rowid(sqlite3*);','libsqlite3.so.0');
        $p=$this->ffi->new('sqlite3 *');$r=$this->ffi->sqlite3_open($path,\FFI::addr($p));if($r!==0)throw new \RuntimeException('SQLite open failed');$this->handle=$p;$this->execute('PRAGMA foreign_keys=ON');$this->execute('PRAGMA busy_timeout=5000');
    }
    private function str(mixed $v):string {return is_string($v)?$v:\FFI::string(\FFI::cast('char *',$v));}
    public function execute(string $sql,array $params=[]):array{
        $s=$this->ffi->new('sqlite3_stmt *');$r=$this->ffi->sqlite3_prepare_v2($this->handle,$sql,-1,\FFI::addr($s),null);
        if($r!==0)throw new \RuntimeException($this->str($this->ffi->sqlite3_errmsg($this->handle)).' SQL: '.$sql);
        try{
            foreach(array_values($params) as $i=>$v){if($v===null)$this->ffi->sqlite3_bind_null($s,$i+1);elseif(is_int($v)||is_bool($v))$this->ffi->sqlite3_bind_int64($s,$i+1,(int)$v);else $this->ffi->sqlite3_bind_text($s,$i+1,(string)$v,strlen((string)$v),\FFI::cast('void *',-1));}
            $out=[];
            while(($rc=$this->ffi->sqlite3_step($s))===100){$row=[];for($i=0;$i<$this->ffi->sqlite3_column_count($s);$i++){$name=$this->str($this->ffi->sqlite3_column_name($s,$i));$type=$this->ffi->sqlite3_column_type($s,$i);$row[$name]=$type===5?null:($type===1?(int)$this->ffi->sqlite3_column_int64($s,$i):$this->str($this->ffi->sqlite3_column_text($s,$i)));}$out[]=$row;}
            if($rc!==101)throw new \RuntimeException($this->str($this->ffi->sqlite3_errmsg($this->handle)).' SQL: '.$sql);
            return ['rows'=>$out,'count'=>$this->ffi->sqlite3_changes($this->handle)];
        }finally{$this->ffi->sqlite3_finalize($s);}
    }
    public function lastId():int{return (int)$this->ffi->sqlite3_last_insert_rowid($this->handle);}
    public function begin():void{$this->execute('BEGIN IMMEDIATE');}
    public function commit():void{$this->execute('COMMIT');}
    public function rollback():void{$this->execute('ROLLBACK');}
    public function dialect():string{return 'sqlite';}
}
