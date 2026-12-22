<?php
declare(strict_types=1);
require __DIR__.'/../backend/domain.php';
$checks=0;
function check(bool $ok,string $name):void{global $checks;$checks++;if(!$ok){fwrite(STDERR,"FAIL: $name\n");exit(1);}echo "PASS: $name\n";}
check(money('12.50')===12.5,'accepts valid AFN decimal');
check(quantityValue('1.237')===1.237,'preserves three decimal quantity precision');
try{money('-1');check(false,'rejects negative amount');}catch(InvalidArgumentException){check(true,'rejects negative amount');}
try{money('abc');check(false,'rejects non-numeric amount');}catch(InvalidArgumentException){check(true,'rejects non-numeric amount');}
try{money(INF);check(false,'rejects infinite amount');}catch(InvalidArgumentException){check(true,'rejects infinite amount');}
$t=calculateSaleTotals([['quantity'=>2,'unit_price'=>15,'unit_cost'=>10]]);
check($t===['subtotal'=>30.0,'cost'=>20.0,'profit'=>10.0],'calculates sale subtotal, cost and gross profit');
try{calculateSaleTotals([]);check(false,'rejects empty sale');}catch(InvalidArgumentException){check(true,'rejects empty sale');}
$tables=backupTableNames();
check(count($tables)===11 && in_array('sales',$tables,true) && in_array('customer_ledger',$tables,true),'lists all business tables in backup');
$valid=['format'=>'baradaran-mohammadi-backup','version'=>1,'tables'=>array_fill_keys($tables,[])];
check(count(validateBackupDocument($valid))===11,'accepts a complete version 1 backup');
try{validateBackupDocument(['format'=>'other','version'=>1,'tables'=>[]]);check(false,'rejects unknown backup format');}catch(InvalidArgumentException){check(true,'rejects unknown backup format');}
$missing=$valid;unset($missing['tables']['sales']);
try{validateBackupDocument($missing);check(false,'rejects backup missing a table');}catch(InvalidArgumentException){check(true,'rejects backup missing a table');}
echo "Completed $checks checks.\n";
