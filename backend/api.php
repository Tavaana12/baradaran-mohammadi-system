<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$method=$_SERVER['REQUEST_METHOD'];
$requestPath=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) ?: '/';
$scriptPath=$_SERVER['SCRIPT_NAME'] ?? '';
$path=trim(str_starts_with($requestPath,$scriptPath) ? substr($requestPath,strlen($scriptPath)) : $requestPath,'/');
try {
 if ($path==='login' && $method==='POST') {
  $v=input(); $q=db()->prepare('SELECT id,username,password_hash,full_name FROM users WHERE username=?'); $q->execute([trim((string)($v['username']??''))]); $u=$q->fetch();
  if(!$u || !password_verify((string)($v['password']??''),$u['password_hash'])) respond(['success'=>false,'message'=>'نام کاربری یا رمز عبور نادرست است.'],401);
  session_regenerate_id(true); $_SESSION['user_id']=$u['id']; $_SESSION['full_name']=$u['full_name']; respond(['success'=>true,'user'=>['name'=>$u['full_name']]]);
 }
 if ($path==='logout' && $method==='POST') { $_SESSION=[]; session_destroy(); respond(['success'=>true]); }
 if ($path==='me' && $method==='GET') { require_auth(); respond(['success'=>true,'user'=>['name'=>$_SESSION['full_name']]]); }
 require_auth();
 if ($path==='backup' && $method==='GET') {
  $tables=[];
  foreach(backupTableNames() as $table) $tables[$table]=db()->query('SELECT * FROM `'.$table.'`')->fetchAll();
  $document=['format'=>'baradaran-mohammadi-backup','version'=>1,'app'=>'شرکت برادران محمدی','created_at'=>date(DATE_ATOM),'tables'=>$tables];
  $filename='baradaran-mohammadi-backup-'.date('Y-m-d_H-i-s').'.json';
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="'.$filename.'"');
  header('X-Content-Type-Options: nosniff');
  echo json_encode($document,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
  exit;
 }
 if ($path==='backup' && $method==='POST') {
  $document=input();
  $tables=validateBackupDocument($document);
  $pdo=db();
  $columns=[];
  foreach(backupTableNames() as $table) {
   $columns[$table]=array_column($pdo->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(),'Field');
   foreach($tables[$table] as $row) {
    if(array_diff($columns[$table],array_keys($row)) || array_diff(array_keys($row),$columns[$table])) throw new InvalidArgumentException('ستون‌های فایل پشتیبان با جدول '.$table.' مطابقت ندارد.');
   }
  }
  try {
   $pdo->beginTransaction();
   $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
   foreach(array_reverse(backupTableNames()) as $table) $pdo->exec('DELETE FROM `'.$table.'`');
   foreach(backupTableNames() as $table) {
    if(!$tables[$table]) continue;
    $names=$columns[$table];
    $quoted=implode(',',array_map(static fn($name)=>'`'.$name.'`',$names));
    $marks=implode(',',array_fill(0,count($names),'?'));
    $stmt=$pdo->prepare('INSERT INTO `'.$table.'` ('.$quoted.') VALUES ('.$marks.')');
    foreach($tables[$table] as $row) $stmt->execute(array_map(static fn($name)=>$row[$name],$names));
   }
   $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
   $pdo->commit();
   respond(['success'=>true,'message'=>'بازیابی اطلاعات با موفقیت انجام شد.']);
  } catch(Throwable $e) {
   if($pdo->inTransaction()) $pdo->rollBack();
   try{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}catch(Throwable $ignored){}
   throw $e;
  }
 }
 if ($path==='dashboard' && $method==='GET') {
  $p=db()->query('SELECT COUNT(*) products, COALESCE(SUM(stock),0) stock FROM products')->fetch();
  $c=db()->query('SELECT COUNT(*) customers FROM customers')->fetch();
  $s=db()->query("SELECT COALESCE(SUM(subtotal),0) sales, COALESCE(SUM(subtotal-cost_total),0) profit FROM sales WHERE MONTH(sale_date)=MONTH(CURDATE()) AND YEAR(sale_date)=YEAR(CURDATE())")->fetch();
  $cash=db()->query("SELECT COALESCE(SUM(CASE WHEN type='income' THEN amount ELSE -amount END),0) balance FROM cash_transactions")->fetch();
  respond(['success'=>true,'data'=>['products'=>(int)$p['products'],'stock'=>(float)$p['stock'],'customers'=>(int)$c['customers'],'sales'=>(float)$s['sales'],'profit'=>(float)$s['profit'],'cash'=>(float)$cash['balance']]]);
 }
 if ($path==='products' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT * FROM products ORDER BY name')->fetchAll()]);
 if ($path==='products' && $method==='POST') { $v=input(); if(trim($v['code']??'')===''||trim($v['name']??'')==='') throw new InvalidArgumentException('کد و نام جنس ضروری است.'); $pdo=db();$pdo->beginTransaction();try{$stock=quantityValue($v['stock']??0);$q=$pdo->prepare('INSERT INTO products(code,name,unit,purchase_price,sale_price,stock) VALUES(?,?,?,?,?,?)');$q->execute([trim($v['code']),trim($v['name']),trim($v['unit']??'عدد'),money($v['purchase_price']??0),money($v['sale_price']??0),$stock]);$id=(int)$pdo->lastInsertId();if($stock>0){$q=$pdo->prepare("INSERT INTO stock_movements(product_id,movement_type,quantity,description,movement_date) VALUES(?,'opening',?,'موجودی اولیه',CURDATE())");$q->execute([$id,$stock]);}$pdo->commit();respond(['success'=>true,'id'=>$id],201);}catch(Throwable $e){$pdo->rollBack();throw $e;} }
 if ($path==='customers' && $method==='GET') respond(['success'=>true,'data'=>db()->query("SELECT c.*, (CASE WHEN c.balance_type='debit' THEN c.opening_balance WHEN c.balance_type='credit' THEN -c.opening_balance ELSE 0 END) + COALESCE((SELECT SUM(debit-credit) FROM customer_ledger l WHERE l.customer_id=c.id),0) balance FROM customers c ORDER BY c.name")->fetchAll()]);
 if (preg_match('#^customer-ledger/(\\d+)$#',$path,$match) && $method==='GET') {
  $id=(int)$match[1];$q=db()->prepare("SELECT id,code,name,opening_balance,balance_type FROM customers WHERE id=?");$q->execute([$id]);$customer=$q->fetch();if(!$customer)respond(['success'=>false,'message'=>'مشتری پیدا نشد.'],404);
  $q=db()->prepare("SELECT entry_date,description,CASE WHEN balance_type='debit' THEN opening_balance ELSE 0 END debit,CASE WHEN balance_type='credit' THEN opening_balance ELSE 0 END credit,0 sort_order,0 sort_id FROM customers WHERE id=? UNION ALL SELECT entry_date,description,debit,credit,1 sort_order,id sort_id FROM customer_ledger WHERE customer_id=? ORDER BY entry_date,sort_order,sort_id");$q->execute([$id,$id]);respond(['success'=>true,'customer'=>$customer,'entries'=>$q->fetchAll()]);
 }
 if ($path==='customers' && $method==='POST') { $v=input(); if(trim($v['code']??'')===''||trim($v['name']??'')==='') throw new InvalidArgumentException('کد و نام مشتری ضروری است.'); $q=db()->prepare('INSERT INTO customers(code,name,phone,address,opening_balance,balance_type,is_walk_in) VALUES(?,?,?,?,?,?,?)'); $q->execute([trim($v['code']),trim($v['name']),$v['phone']??null,$v['address']??null,money($v['opening_balance']??0),in_array(($v['balance_type']??'debit'),['debit','credit','zero'],true)?($v['balance_type']??'debit'):'debit',!empty($v['is_walk_in'])?1:0]); respond(['success'=>true,'id'=>(int)db()->lastInsertId()],201); }

 if (preg_match('#^invoice/(\\d+)$#',$path,$match) && $method==='GET') {
  $id=(int)$match[1];$q=db()->prepare('SELECT s.*,c.name customer_name,c.phone customer_phone,c.address customer_address FROM sales s JOIN customers c ON c.id=s.customer_id WHERE s.id=?');$q->execute([$id]);$sale=$q->fetch();if(!$sale)respond(['success'=>false,'message'=>'فاکتور پیدا نشد.'],404);$q=db()->prepare('SELECT si.*,p.code product_code,p.name product_name,p.unit FROM sale_items si JOIN products p ON p.id=si.product_id WHERE si.sale_id=?');$q->execute([$id]);respond(['success'=>true,'sale'=>$sale,'items'=>$q->fetchAll()]);
 }
 if ($path==='sales' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT s.*,c.name customer_name FROM sales s JOIN customers c ON c.id=s.customer_id ORDER BY s.id DESC LIMIT 100')->fetchAll()]);
 if ($path==='sales' && $method==='POST') {
  $v=input(); $items=$v['items']??[]; if(!$items) throw new InvalidArgumentException('حداقل یک قلم جنس لازم است.');
  $pdo=db(); $pdo->beginTransaction();
  try {
   $subtotal=0; $cost=0; $prepared=[];
   foreach($items as $it){$qty=quantityValue($it['quantity']??0); if($qty<=0) throw new InvalidArgumentException('تعداد باید بیشتر از صفر باشد.'); $q=$pdo->prepare('SELECT id,stock,purchase_price,sale_price FROM products WHERE id=? FOR UPDATE'); $q->execute([(int)($it['product_id']??0)]); $p=$q->fetch(); if(!$p || (float)$p['stock']<$qty) throw new InvalidArgumentException('جنس موجودی کافی ندارد.'); $price=money($it['unit_price']??$p['sale_price']); $line=$qty*$price; $subtotal+=$line; $cost+=$qty*(float)$p['purchase_price']; $prepared[]=[$p,$qty,$price,$line]; }
   $customer=(int)($v['customer_id']??0); $q=$pdo->prepare('SELECT id,is_walk_in FROM customers WHERE id=?'); $q->execute([$customer]); $cust=$q->fetch(); if(!$cust) throw new InvalidArgumentException('مشتری انتخاب‌شده معتبر نیست.');
   $payment=($v['payment_type']??'cash')==='credit'?'credit':'cash'; if((int)$cust['is_walk_in']===1 && $payment==='credit') throw new InvalidArgumentException('مشتری متفرقه فقط نقدی است.');
   $date=$v['sale_date']??date('Y-m-d'); $invoice='BM-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
   $q=$pdo->prepare('INSERT INTO sales(invoice_no,customer_id,sale_date,payment_type,subtotal,cost_total,note) VALUES(?,?,?,?,?,?,?)'); $q->execute([$invoice,$customer,$date,$payment,$subtotal,$cost,$v['note']??null]); $saleId=(int)$pdo->lastInsertId();
   foreach($prepared as [$p,$qty,$price,$line]) { $q=$pdo->prepare('INSERT INTO sale_items(sale_id,product_id,quantity,unit_price,unit_cost,line_total) VALUES(?,?,?,?,?,?)'); $q->execute([$saleId,$p['id'],$qty,$price,$p['purchase_price'],$line]); $q=$pdo->prepare('UPDATE products SET stock=stock-? WHERE id=?'); $q->execute([$qty,$p['id']]);$q=$pdo->prepare("INSERT INTO stock_movements(product_id,movement_type,quantity,reference_id,description,movement_date) VALUES(?,'sale',?,?,?,?)");$q->execute([$p['id'],-$qty,$saleId,'فروش '.$invoice,$date]); }
   if($payment==='credit') { $q=$pdo->prepare("INSERT INTO customer_ledger(customer_id,entry_date,description,debit,reference_type,reference_id) VALUES(?,?,?,?,'sale',?)"); $q->execute([$customer,$date,'فروش قرضه '.$invoice,$subtotal,$saleId]); }
   else { $q=$pdo->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description,related_customer_id) VALUES('income','فروش نقدی',?,?,?,?)"); $q->execute([$subtotal,$date,'فاکتور '.$invoice,$customer]); }
   $pdo->commit(); respond(['success'=>true,'invoice_no'=>$invoice,'total'=>$subtotal,'profit'=>$subtotal-$cost],201);
  } catch(Throwable $e){$pdo->rollBack(); throw $e;}
 }

 if ($path==='purchases' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT * FROM purchases ORDER BY id DESC LIMIT 100')->fetchAll()]);
 if ($path==='purchases' && $method==='POST') {
  $v=input(); $items=$v['items']??[]; $supplier=trim((string)($v['supplier_name']??'')); if($supplier===''||!$items) throw new InvalidArgumentException('نام فروشنده و حداقل یک جنس ضروری است.');
  $pdo=db(); $pdo->beginTransaction();
  try {
   $total=0; $prepared=[];
   foreach($items as $it){$qty=money($it['quantity']??0);$unit=money($it['unit_cost']??0);if($qty<=0)throw new InvalidArgumentException('تعداد خرید باید بیشتر از صفر باشد.');$q=$pdo->prepare('SELECT id,stock,purchase_price FROM products WHERE id=? FOR UPDATE');$q->execute([(int)($it['product_id']??0)]);$p=$q->fetch();if(!$p)throw new InvalidArgumentException('جنس انتخاب‌شده پیدا نشد.');$line=$qty*$unit;$total+=$line;$prepared[]=[$p,$qty,$unit,$line];}
   $date=$v['purchase_date']??date('Y-m-d');$payment=($v['payment_type']??'cash')==='credit'?'credit':'cash';
   $q=$pdo->prepare('INSERT INTO purchases(supplier_name,purchase_date,payment_type,total,note) VALUES(?,?,?,?,?)');$q->execute([$supplier,$date,$payment,$total,$v['note']??null]);$purchaseId=(int)$pdo->lastInsertId();
   foreach($prepared as [$p,$qty,$unit,$line]){$q=$pdo->prepare('INSERT INTO purchase_items(purchase_id,product_id,quantity,unit_cost,line_total) VALUES(?,?,?,?,?)');$q->execute([$purchaseId,$p['id'],$qty,$unit,$line]);$newStock=(float)$p['stock']+$qty;$avg=$newStock>0?(((float)$p['stock']*(float)$p['purchase_price'])+($qty*$unit))/$newStock:$unit;$q=$pdo->prepare('UPDATE products SET stock=?,purchase_price=? WHERE id=?');$q->execute([$newStock,$avg,$p['id']]);$q=$pdo->prepare("INSERT INTO stock_movements(product_id,movement_type,quantity,reference_id,description,movement_date) VALUES(?,'purchase',?,?,?,?)");$q->execute([$p['id'],$qty,$purchaseId,'خرید از '.$supplier,$date]);}
   if($payment==='cash'){$q=$pdo->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description) VALUES('expense','خرید نقدی',?,?,?)");$q->execute([$total,$date,'خرید از '.$supplier]);}
   else{$q=$pdo->prepare('INSERT INTO supplier_ledger(supplier_name,entry_date,description,credit) VALUES(?,?,?,?)');$q->execute([$supplier,$date,'خرید قرضه شماره '.$purchaseId,$total]);}
   $pdo->commit();respond(['success'=>true,'purchase_id'=>$purchaseId,'total'=>$total],201);
  }catch(Throwable $e){$pdo->rollBack();throw $e;}
 }
 if ($path==='customer-payments' && $method==='POST') {
  $v=input();$customer=(int)($v['customer_id']??0);$amount=money($v['amount']??0);if($amount<=0)throw new InvalidArgumentException('مبلغ باید بیشتر از صفر باشد.');$date=$v['date']??date('Y-m-d');
  $pdo=db();$pdo->beginTransaction();try{$q=$pdo->prepare('SELECT id,is_walk_in FROM customers WHERE id=? FOR UPDATE');$q->execute([$customer]);$c=$q->fetch();if(!$c||$c['is_walk_in'])throw new InvalidArgumentException('این مشتری برای دریافت قرضه معتبر نیست.');$q=$pdo->prepare("INSERT INTO customer_ledger(customer_id,entry_date,description,credit,reference_type) VALUES(?,?,? ,?,'receipt')");$q->execute([$customer,$date,$v['description']??'دریافت از مشتری',$amount]);$q=$pdo->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description,related_customer_id) VALUES('income','دریافت از مشتری',?,?,?,?)");$q->execute([$amount,$date,$v['description']??'دریافت از مشتری',$customer]);$pdo->commit();respond(['success'=>true],201);}catch(Throwable $e){$pdo->rollBack();throw $e;}
 }
 if ($path==='supplier-payments' && $method==='POST') {
  $v=input();$supplier=trim((string)($v['supplier_name']??''));$amount=money($v['amount']??0);if($supplier===''||$amount<=0)throw new InvalidArgumentException('نام فروشنده و مبلغ معتبر ضروری است.');$date=$v['date']??date('Y-m-d');$pdo=db();$pdo->beginTransaction();try{$q=$pdo->prepare("INSERT INTO supplier_ledger(supplier_name,entry_date,description,debit) VALUES(?,?,?,?)");$q->execute([$supplier,$date,$v['description']??'پرداخت به فروشنده',$amount]);$q=$pdo->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description) VALUES('expense','پرداخت به فروشنده',?,?,?)");$q->execute([$amount,$date,'پرداخت به '.$supplier]);$pdo->commit();respond(['success'=>true],201);}catch(Throwable $e){$pdo->rollBack();throw $e;}
 }
 if ($path==='supplier-balances' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT supplier_name,SUM(credit-debit) balance FROM supplier_ledger GROUP BY supplier_name ORDER BY supplier_name')->fetchAll()]);

 if ($path==='cashbook' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT * FROM cash_transactions ORDER BY transaction_date DESC,id DESC LIMIT 500')->fetchAll()]);
 if ($path==='stock-movements' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT m.*,p.code product_code,p.name product_name,p.unit FROM stock_movements m JOIN products p ON p.id=m.product_id ORDER BY m.id DESC LIMIT 200')->fetchAll()]);
 if ($path==='reports' && $method==='GET') {
  $from=$_GET['from']??date('Y-m-01');$to=$_GET['to']??date('Y-m-d');
  if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$from)||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$to)||$from>$to)throw new InvalidArgumentException('بازه تاریخ معتبر نیست.');
  $q=db()->prepare('SELECT COUNT(*) invoices,COALESCE(SUM(subtotal),0) sales,COALESCE(SUM(cost_total),0) cost,COALESCE(SUM(subtotal-cost_total),0) profit FROM sales WHERE sale_date BETWEEN ? AND ?');$q->execute([$from,$to]);$sales=$q->fetch();
  $q=db()->prepare("SELECT COALESCE(SUM(amount),0) expenses FROM cash_transactions WHERE type='expense' AND category NOT IN ('خرید نقدی','پرداخت به فروشنده') AND transaction_date BETWEEN ? AND ?");$q->execute([$from,$to]);$expenses=$q->fetch();
  $q=db()->prepare("SELECT COALESCE(SUM(CASE WHEN type='income' THEN amount ELSE -amount END),0) net_cash FROM cash_transactions WHERE transaction_date BETWEEN ? AND ?");$q->execute([$from,$to]);$cash=$q->fetch();
  respond(['success'=>true,'data'=>['from'=>$from,'to'=>$to,'invoices'=>(int)$sales['invoices'],'sales'=>(float)$sales['sales'],'cost'=>(float)$sales['cost'],'gross_profit'=>(float)$sales['profit'],'expenses'=>(float)$expenses['expenses'],'net_profit'=>(float)$sales['profit']-(float)$expenses['expenses'],'net_cash'=>(float)$cash['net_cash']]]);
 }
 if ($path==='expenses' && $method==='POST') { $v=input(); $q=db()->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description) VALUES('expense',?,?,?,?)"); $q->execute([trim($v['category']??'مصارف عمومی'),money($v['amount']??0),$v['date']??date('Y-m-d'),$v['description']??null]); respond(['success'=>true],201); }
 if ($path==='expenses' && $method==='GET') respond(['success'=>true,'data'=>db()->query("SELECT * FROM cash_transactions WHERE type='expense' ORDER BY id DESC LIMIT 100")->fetchAll()]);
 respond(['success'=>false,'message'=>'مسیر مورد نظر پیدا نشد.'],404);
} catch(InvalidArgumentException $e){respond(['success'=>false,'message'=>$e->getMessage()],422);} catch(Throwable $e){error_log((string)$e);respond(['success'=>false,'message'=>'خطای داخلی سیستم. تنظیمات و گزارش سرور را بررسی کنید.'],500);}
