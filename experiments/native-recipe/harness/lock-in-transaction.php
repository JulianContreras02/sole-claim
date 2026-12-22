<?php
require '/app/vendor/autoload.php';
use Symfony\Component\Lock\{LockFactory, Store\PdoStore};
foreach (['mysql'=>['mysql:host=mysql;dbname=mysql','root'],'pgsql'=>['pgsql:host=pgsql;dbname=postgres','postgres']] as $e=>[$dsn,$u]) {
  $mk=fn()=>new PDO($dsn,$u,'secret');
  $a=$mk(); $b=$mk(); $a->exec('DROP TABLE IF EXISTS lock_keys'); $sa=new PdoStore($a); $sa->createTable();
  $fa=new LockFactory($sa); $fb=new LockFactory(new PdoStore($b));
  $la=$fa->createLock('p',60,false); var_dump([$e,'A acquires',$la->acquire()]);
  $b->beginTransaction(); $b->query('SELECT 1')->fetchAll();
  try { $r=$fb->createLock('p',60,false)->acquire(); } catch(Throwable $x){ $r=get_class($x).': '.($x->getPrevious()?->getMessage() ?? $x->getMessage()); }
  echo "$e  B in open transaction, busy lock -> ".var_export($r,true)."\n";
  try { $b->query('SELECT 1')->fetchAll(); echo "$e  B's transaction still usable\n"; } catch(Throwable $x){ echo "$e  B's transaction is dead: {$x->getMessage()}\n"; }
  if ($b->inTransaction()) { $b->rollBack(); }
  $a->exec('DROP TABLE lock_keys');
}
