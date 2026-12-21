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
 if ($path==='dashboard' && $method==='GET') {
  $p=db()->query('SELECT COUNT(*) products, COALESCE(SUM(stock),0) stock FROM products')->fetch();
  $c=db()->query('SELECT COUNT(*) customers FROM customers')->fetch();
  $s=db()->query("SELECT COALESCE(SUM(subtotal),0) sales, COALESCE(SUM(subtotal-cost_total),0) profit FROM sales WHERE MONTH(sale_date)=MONTH(CURDATE()) AND YEAR(sale_date)=YEAR(CURDATE())")->fetch();
  $cash=db()->query("SELECT COALESCE(SUM(CASE WHEN type='income' THEN amount ELSE -amount END),0) balance FROM cash_transactions")->fetch();
  respond(['success'=>true,'data'=>['products'=>(int)$p['products'],'stock'=>(float)$p['stock'],'customers'=>(int)$c['customers'],'sales'=>(float)$s['sales'],'profit'=>(float)$s['profit'],'cash'=>(float)$cash['balance']]]);
 }
 if ($path==='products' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT * FROM products ORDER BY name')->fetchAll()]);
 if ($path==='products' && $method==='POST') { $v=input(); if(trim($v['code']??'')===''||trim($v['name']??'')==='') throw new InvalidArgumentException('کد و نام جنس ضروری است.'); $q=db()->prepare('INSERT INTO products(code,name,unit,purchase_price,sale_price,stock) VALUES(?,?,?,?,?,?)'); $q->execute([trim($v['code']),trim($v['name']),trim($v['unit']??'عدد'),money($v['purchase_price']??0),money($v['sale_price']??0),money($v['stock']??0)]); respond(['success'=>true,'id'=>(int)db()->lastInsertId()],201); }
 if ($path==='customers' && $method==='GET') respond(['success'=>true,'data'=>db()->query("SELECT c.*, c.opening_balance + COALESCE((SELECT SUM(debit-credit) FROM customer_ledger l WHERE l.customer_id=c.id),0) balance FROM customers c ORDER BY c.name")->fetchAll()]);
 if ($path==='customers' && $method==='POST') { $v=input(); if(trim($v['code']??'')===''||trim($v['name']??'')==='') throw new InvalidArgumentException('کد و نام مشتری ضروری است.'); $q=db()->prepare('INSERT INTO customers(code,name,phone,address,is_walk_in) VALUES(?,?,?,?,?)'); $q->execute([trim($v['code']),trim($v['name']),$v['phone']??null,$v['address']??null,!empty($v['is_walk_in'])?1:0]); respond(['success'=>true,'id'=>(int)db()->lastInsertId()],201); }
 if ($path==='sales' && $method==='GET') respond(['success'=>true,'data'=>db()->query('SELECT s.*,c.name customer_name FROM sales s JOIN customers c ON c.id=s.customer_id ORDER BY s.id DESC LIMIT 100')->fetchAll()]);
 if ($path==='sales' && $method==='POST') {
  $v=input(); $items=$v['items']??[]; if(!$items) throw new InvalidArgumentException('حداقل یک قلم جنس لازم است.');
  $pdo=db(); $pdo->beginTransaction();
  try {
   $subtotal=0; $cost=0; $prepared=[];
   foreach($items as $it){$qty=money($it['quantity']??0); if($qty<=0) throw new InvalidArgumentException('تعداد باید بیشتر از صفر باشد.'); $q=$pdo->prepare('SELECT id,stock,purchase_price,sale_price FROM products WHERE id=? FOR UPDATE'); $q->execute([(int)($it['product_id']??0)]); $p=$q->fetch(); if(!$p || (float)$p['stock']<$qty) throw new InvalidArgumentException('جنس موجودی کافی ندارد.'); $price=money($it['unit_price']??$p['sale_price']); $line=$qty*$price; $subtotal+=$line; $cost+=$qty*(float)$p['purchase_price']; $prepared[]=[$p,$qty,$price,$line]; }
   $customer=(int)($v['customer_id']??0); $q=$pdo->prepare('SELECT id,is_walk_in FROM customers WHERE id=?'); $q->execute([$customer]); $cust=$q->fetch(); if(!$cust) throw new InvalidArgumentException('مشتری انتخاب‌شده معتبر نیست.');
   $payment=($v['payment_type']??'cash')==='credit'?'credit':'cash'; if((int)$cust['is_walk_in']===1 && $payment==='credit') throw new InvalidArgumentException('مشتری متفرقه فقط نقدی است.');
   $date=$v['sale_date']??date('Y-m-d'); $invoice='BM-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
   $q=$pdo->prepare('INSERT INTO sales(invoice_no,customer_id,sale_date,payment_type,subtotal,cost_total,note) VALUES(?,?,?,?,?,?,?)'); $q->execute([$invoice,$customer,$date,$payment,$subtotal,$cost,$v['note']??null]); $saleId=(int)$pdo->lastInsertId();
   foreach($prepared as [$p,$qty,$price,$line]) { $q=$pdo->prepare('INSERT INTO sale_items(sale_id,product_id,quantity,unit_price,unit_cost,line_total) VALUES(?,?,?,?,?,?)'); $q->execute([$saleId,$p['id'],$qty,$price,$p['purchase_price'],$line]); $q=$pdo->prepare('UPDATE products SET stock=stock-? WHERE id=?'); $q->execute([$qty,$p['id']]); }
   if($payment==='credit') { $q=$pdo->prepare("INSERT INTO customer_ledger(customer_id,entry_date,description,debit,reference_type,reference_id) VALUES(?,?,?,?,'sale',?)"); $q->execute([$customer,$date,'فروش قرضه '.$invoice,$subtotal,$saleId]); }
   else { $q=$pdo->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description,related_customer_id) VALUES('income','فروش نقدی',?,?,?,?)"); $q->execute([$subtotal,$date,'فاکتور '.$invoice,$customer]); }
   $pdo->commit(); respond(['success'=>true,'invoice_no'=>$invoice,'total'=>$subtotal,'profit'=>$subtotal-$cost],201);
  } catch(Throwable $e){$pdo->rollBack(); throw $e;}
 }
 if ($path==='expenses' && $method==='POST') { $v=input(); $q=db()->prepare("INSERT INTO cash_transactions(type,category,amount,transaction_date,description) VALUES('expense',?,?,?,?)"); $q->execute([trim($v['category']??'مصارف عمومی'),money($v['amount']??0),$v['date']??date('Y-m-d'),$v['description']??null]); respond(['success'=>true],201); }
 if ($path==='expenses' && $method==='GET') respond(['success'=>true,'data'=>db()->query("SELECT * FROM cash_transactions WHERE type='expense' ORDER BY id DESC LIMIT 100")->fetchAll()]);
 respond(['success'=>false,'message'=>'مسیر مورد نظر پیدا نشد.'],404);
} catch(InvalidArgumentException $e){respond(['success'=>false,'message'=>$e->getMessage()],422);} catch(Throwable $e){error_log((string)$e);respond(['success'=>false,'message'=>'خطای داخلی سیستم. تنظیمات و گزارش سرور را بررسی کنید.'],500);}
