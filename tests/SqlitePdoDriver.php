<?php
declare(strict_types=1);
namespace EclissiTests;
use Eclissi\Core\Driver;
/** Isolated test adapter only. Production uses PdoDriver and MySQL. */
final class SqlitePdoDriver implements Driver {
    private \PDO $pdo;
    public function __construct(string $path=':memory:') {
        $this->pdo=new \PDO('sqlite:'.$path,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_STRINGIFY_FETCHES=>false]);
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->pdo->exec('PRAGMA busy_timeout=5000');
    }
    public function execute(string $sql,array $params=[]):array {
        $q=$this->pdo->prepare($sql);
        foreach(array_values($params) as $i=>$v)$q->bindValue($i+1,is_bool($v)?(int)$v:$v,$v===null?\PDO::PARAM_NULL:((is_int($v)||is_bool($v))?\PDO::PARAM_INT:\PDO::PARAM_STR));
        $q->execute();
        return ['rows'=>$q->columnCount()>0?$q->fetchAll():[],'count'=>$q->rowCount()];
    }
    public function lastId():int{return (int)$this->pdo->lastInsertId();}
    public function begin():void{$this->pdo->exec('BEGIN IMMEDIATE');}
    public function commit():void{$this->pdo->exec('COMMIT');}
    public function rollback():void{$this->pdo->exec('ROLLBACK');}
    public function dialect():string{return 'sqlite';}
}
