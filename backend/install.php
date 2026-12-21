<?php
declare(strict_types=1);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Content-Type: text/html; charset=utf-8'); echo '<meta charset="utf-8"><form method="post"><h2>نصب مدیر سیستم</h2><label>نام کاربری <input name="username" required value="admin"></label><br><label>نام مدیر <input name="full_name" required value="مدیر سیستم"></label><br><label>رمز عبور قوی <input name="password" type="password" minlength="10" required></label><br><button>ایجاد مدیر</button></form>'; exit; }
$configFile=__DIR__.'/config.php';
if (!is_file($configFile)) { http_response_code(500); exit('ابتدا config.example.php را به config.php کاپی و تنظیم کنید.'); }
if (strlen((string)($_POST['password'] ?? '')) < 10 || !preg_match('/^[a-zA-Z0-9_.-]{3,80}$/', (string)($_POST['username'] ?? ''))) { http_response_code(422); exit('نام کاربری باید حداقل ۳ حرف و رمز عبور حداقل ۱۰ کاراکتر باشد.'); }
$config=require $configFile; $d=$config['db'];
try {
 $pdo=new PDO("mysql:host={$d['host']};charset={$d['charset']}",$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$d['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
 $pdo->exec("USE `{$d['name']}`");
 $schema=file_get_contents(dirname(__DIR__).'/database/schema.sql');
 $schema=preg_replace('/^CREATE DATABASE.*?;|^USE .*?;/mi','',$schema);
 foreach(array_filter(array_map('trim',explode(';',$schema))) as $sql) $pdo->exec($sql);
 $pdo->exec("INSERT IGNORE INTO customers(code,name,is_walk_in) VALUES('WALKIN','متفرقه',1)");
 if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) { throw new RuntimeException('مدیر قبلاً ساخته شده است. برای امنیت، نصب مجدد مجاز نیست.'); }
 $stmt=$pdo->prepare('INSERT INTO users(username,password_hash,full_name) VALUES(?,?,?)');
 $stmt->execute([trim($_POST['username']),password_hash($_POST['password'],PASSWORD_DEFAULT),trim($_POST['full_name'])]);
 echo 'مدیر ساخته شد. فوراً فایل install.php را حذف یا تغییرنام دهید و سپس وارد سیستم شوید.';
} catch(Throwable $e) { http_response_code(500); echo 'نصب ناموفق: '.htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8'); }
