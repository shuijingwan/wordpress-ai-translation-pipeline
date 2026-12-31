<?php
// Clone only the empty, prepared four-language site's InnoDB tables.
$source=getenv('SWQ_PREFIX');
$db=fixture_db();
// Mirror wpdb's date compatibility only for the DDL clone connection.
$db->query("SET SESSION sql_mode = sys.list_drop(sys.list_drop(@@SESSION.sql_mode,'NO_ZERO_DATE'),'NO_ZERO_IN_DATE')");
$tables=[];
foreach ($db->query("SELECT TABLE_NAME as t, ENGINE as e FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE()") as $row) {
    if (!str_starts_with($row['t'],$source)) continue;
    fixture_require($row['e']==='InnoDB' && preg_match('/^[a-zA-Z0-9_]+$/D',$row['t']),'template table');
    $tables[]=substr($row['t'],strlen($source));
}
fixture_require(in_array('options',$tables,true) && in_array('posts',$tables,true),'template');
foreach(array_slice($argv,1) as $prefix){
    fixture_require(preg_match('/^swq_[a-f0-9]{12}_$/D',$prefix) && $prefix!==$source,'clone name');
    foreach ($tables as $t) {
        $db->query("CREATE TABLE $prefix$t LIKE $source$t");
        $db->query("INSERT INTO $prefix$t SELECT * FROM $source$t");
    }
    foreach (['options'=>'option_name','usermeta'=>'meta_key'] as $t=>$k)
        $db->query("UPDATE $prefix$t SET $k=REPLACE($k,'$source','$prefix') WHERE LEFT($k,17)='$source'");
    $opt=$prefix.'options';
    $log=$prefix.'changes';
    $db->query("CREATE TABLE $log(seq INT AUTO_INCREMENT PRIMARY KEY,k VARCHAR(100),op CHAR(1),phase VARCHAR(14),consumed INT,writer INT,dt DATETIME(6)) ENGINE=InnoDB");
    foreach(['I'=>'INSERT','U'=>'UPDATE'] as $letter=>$op) {
        $old=$letter==='U' ? " AND LOCATE('s:11:\"consumed_at\";', OLD.option_value)=0 " : '';
        $db->query("CREATE TRIGGER ".$prefix."w$letter AFTER $op ON $opt FOR EACH ROW BEGIN
          IF NEW.option_name REGEXP '^swq_ml_(auto|overwrite|history)_api_[0-9a-f]{64}$' THEN
          INSERT INTO $log(k,op,phase,consumed,writer,dt) VALUES(NEW.option_name,'$letter',
          IF(LOCATE('s:6:\"status\";s:8:\"received\";',NEW.option_value)>0,'received','sent'),
          IF(LOCATE('s:11:\"consumed_at\";',NEW.option_value)>0 $old,1,0),CONNECTION_ID(),NOW(6)); END IF; END");
    }
}
fixture_result(['tables'=>count($tables),'sites'=>count($argv)-1]);
