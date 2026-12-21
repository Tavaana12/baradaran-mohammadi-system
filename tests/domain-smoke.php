<?php
declare(strict_types=1);
require __DIR__.'/../backend/bootstrap.php';
$checks=0;
function check(bool $ok,string $name):void{global $checks;$checks++;if(!$ok){fwrite(STDERR,"FAIL: $name\n");exit(1);}echo "PASS: $name\n";}
check(money('12.50')===12.5,'accepts valid AFN decimal');
try{money('-1');check(false,'rejects negative amount');}catch(InvalidArgumentException){check(true,'rejects negative amount');}
try{money('abc');check(false,'rejects non-numeric amount');}catch(InvalidArgumentException){check(true,'rejects non-numeric amount');}
check(json_decode(json_encode(['success'=>true,'message'=>'ثبت شد'],JSON_UNESCAPED_UNICODE),true)['message']==='ثبت شد','preserves Persian JSON text');
echo "Completed $checks checks.\n";
