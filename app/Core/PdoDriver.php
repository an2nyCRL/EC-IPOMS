<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class PdoDriver implements Driver {
    private \PDO $pdo;
    private string $dialect;
    public function __construct(Config $c){
        $this->pdo=new \PDO($c->get('DB_DSN'),$c->get('DB_USER'),$c->get('DB_PASSWORD'),[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false]);
        $this->dialect=$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if($c->production()&&$this->dialect!=='mysql')throw new \RuntimeException('Production requires MySQL/InnoDB.');
        if($this->dialect==='mysql'){
            $this->pdo->exec("SET time_zone='+00:00'");
            $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        else {
            $this->pdo->exec('PRAGMA foreign_keys=ON');
            $this->pdo->exec('PRAGMA busy_timeout=5000');
        }
    }
    public function execute(string $sql,array $params=[]):array {
        $s=$this->pdo->prepare($sql);
        $s->execute(array_values($params));
        return ['rows'=>$s->columnCount()?$s->fetchAll():[],'count'=>$s->rowCount()];
    }
    public function lastId():int {
        return (int)$this->pdo->lastInsertId();
    }
    public function begin():void {
        if($this->dialect==='sqlite')$this->pdo->exec('BEGIN IMMEDIATE');
        else $this->pdo->beginTransaction();
    }
    public function commit():void {
        if($this->dialect==='sqlite')$this->pdo->exec('COMMIT');
        else $this->pdo->commit();
    }
    public function rollback():void {
        if($this->dialect==='sqlite')$this->pdo->exec('ROLLBACK');
        else $this->pdo->rollBack();
    }
    public function dialect():string{
        return $this->dialect;
    }
}
