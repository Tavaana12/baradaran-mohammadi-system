/* Offline accounting API adapter. Keeps the existing UI response contract. */
(function (root) {
  'use strict';
  const C = root.BMLocal;
  let activeUser = null;
  const money = v => { const n = Number(v); if (!Number.isFinite(n) || n < 0) throw new Error('مبلغ معتبر نیست.'); return Math.round(n * 100) / 100; };
  const qty = v => { const n = Number(v); if (!Number.isFinite(n) || n <= 0) throw new Error('تعداد باید بیشتر از صفر باشد.'); return Math.round(n * 1000) / 1000; };
  const today = () => { const d=new Date(); d.setMinutes(d.getMinutes()-d.getTimezoneOffset()); return d.toISOString().slice(0,10); };
  const sum = (rows, fn) => rows.reduce((n, row) => n + Number(fn(row) || 0), 0);
  const ok = data => ({ success:true, data });
  const fail = message => { throw new Error(message); };
  async function tables() { return (await C.snapshot()).tables; }
  async function commit(t) { await C.replaceAll(t); }
  function body(options) { try { return options.body ? JSON.parse(options.body) : {}; } catch { return {}; } }
  function requireLogin() { if (!activeUser || !C.isUnlocked()) { activeUser = null; fail('نشست شما قفل شده است. دوباره وارد شوید.'); } C.touch(); }
  async function request(path, options = {}) {
    path = String(path).replace(/^\/+|\/+$/g,'');
    const method = String(options.method || 'GET').toUpperCase();
    const input = body(options);
    if (path === 'setup-status' && method === 'GET') return { success:true, setup_required:(await C.countUsers())===0 };
    if (path === 'setup' && method === 'POST') {
      await C.setupAdmin({username:input.username,password:input.password,full_name:input.full_name});
      activeUser = await C.login(input.username,input.password);
      return {success:true,user:{name:activeUser.full_name}};
    }
    if (path === 'login' && method === 'POST') {
      activeUser = await C.login(input.username,input.password);
      return {success:true,user:{name:activeUser.full_name}};
    }
    if (path === 'logout' && method === 'POST') { activeUser=null; C.lock(); return {success:true}; }
    if (path === 'me' && method === 'GET' && !activeUser) activeUser = await C.resumeSession();
    requireLogin();
    if (path === 'me' && method === 'GET') return {success:true,user:{name:activeUser.full_name}};
    if (path === 'change-password' && method === 'POST') {
      await C.changePassword(input.current_password, input.new_password);
      return {success:true,message:'رمز عبور تغییر کرد.'};
    }
    if (path === 'dashboard' && method === 'GET') {
      const t=await tables(), now=today().slice(0,7);
      const sales=t.sales.filter(x=>String(x.sale_date).startsWith(now));
      const cash=sum(t.cash_transactions,x=>x.type==='income'?x.amount:-Number(x.amount));
      return ok({products:t.products.length,stock:sum(t.products,x=>x.stock),customers:t.customers.length,sales:sum(sales,x=>x.subtotal),profit:sum(sales,x=>Number(x.subtotal)-Number(x.cost_total)),cash});
    }
    if (path==='products' && method==='GET') return ok((await tables()).products.sort((a,b)=>String(a.name).localeCompare(String(b.name))));
    if (path==='products' && method==='POST') {
      const t=await tables(); if(!String(input.code||'').trim()||!String(input.name||'').trim())fail('کد و نام جنس ضروری است.');
      if(t.products.some(x=>x.code===String(input.code).trim()))fail('کد جنس تکراری است.');
      const id=Math.max(0,...t.products.map(x=>Number(x.id)))+1, stock=Number(input.stock||0);
      const p={id,code:String(input.code).trim(),name:String(input.name).trim(),unit:input.unit||'عدد',purchase_price:money(input.purchase_price||0),sale_price:money(input.sale_price||0),stock:money(stock)};
      t.products.push(p);
      if(stock>0)t.stock_movements.push({id:Math.max(0,...t.stock_movements.map(x=>Number(x.id)))+1,product_id:id,movement_type:'opening',quantity:stock,description:'موجودی اولیه',movement_date:today()});
      await commit(t);return {success:true,id};
    }
    if (path==='customers' && method==='GET') {
      const t=await tables();
      return ok(t.customers.map(c=>({...c,balance:(c.balance_type==='debit'?Number(c.opening_balance):c.balance_type==='credit'?-Number(c.opening_balance):0)+sum(t.customer_ledger.filter(l=>Number(l.customer_id)===Number(c.id)),l=>Number(l.debit)-Number(l.credit))})));
    }
    if(path==='customers'&&method==='POST'){
      const t=await tables();if(!String(input.code||'').trim()||!String(input.name||'').trim())fail('کد و نام مشتری ضروری است.');
      if(t.customers.some(x=>x.code===String(input.code).trim()))fail('کد مشتری تکراری است.');
      const id=Math.max(0,...t.customers.map(x=>Number(x.id)))+1;
      t.customers.push({id,code:String(input.code).trim(),name:String(input.name).trim(),phone:input.phone||null,address:input.address||null,opening_balance:money(input.opening_balance||0),balance_type:['debit','credit','zero'].includes(input.balance_type)?input.balance_type:'debit',is_walk_in:input.is_walk_in?1:0});
      await commit(t);return {success:true,id};
    }
    let m=path.match(/^customer-ledger\/(\d+)$/);
    if(m&&method==='GET'){
      const t=await tables(),id=Number(m[1]),customer=t.customers.find(x=>Number(x.id)===id);if(!customer)fail('مشتری پیدا نشد.');
      const entries=[];if(Number(customer.opening_balance))entries.push({entry_date:customer.entry_date||today(),description:'مانده اول دوره',debit:customer.balance_type==='debit'?customer.opening_balance:0,credit:customer.balance_type==='credit'?customer.opening_balance:0});
      entries.push(...t.customer_ledger.filter(x=>Number(x.customer_id)===id).map(x=>({...x})));
      entries.sort((a,b)=>String(a.entry_date).localeCompare(String(b.entry_date)));
      return {success:true,customer,entries};
    }
    if(path==='stock-movements'&&method==='GET'){
      const t=await tables();return ok(t.stock_movements.map(x=>({...x,...(t.products.find(p=>Number(p.id)===Number(x.product_id))||{}),product_code:(t.products.find(p=>Number(p.id)===Number(x.product_id))||{}).code,product_name:(t.products.find(p=>Number(p.id)===Number(x.product_id))||{}).name})).sort((a,b)=>Number(b.id)-Number(a.id)).slice(0,200));
    }
    if(path==='sales'&&method==='GET'){
      const t=await tables();return ok(t.sales.map(s=>({...s,customer_name:s.customer_name||(t.customers.find(c=>Number(c.id)===Number(s.customer_id))||{}).name})).sort((a,b)=>b.id-a.id).slice(0,100));
    }
    if(path==='sales'&&method==='POST'){
      const t=await tables();if(!Array.isArray(input.items)||!input.items.length)fail('حداقل یک قلم جنس لازم است.');
      const customer=t.customers.find(x=>Number(x.id)===Number(input.customer_id));if(!customer)fail('مشتری انتخاب‌شده معتبر نیست.');
      const payment=input.payment_type==='credit'?'credit':'cash';if(Number(customer.is_walk_in)&&payment==='credit')fail('مشتری متفرقه فقط نقدی است.');
      const invoiceCustomerName=Number(customer.is_walk_in)?String(input.customer_name||customer.name).trim().slice(0,160):customer.name;
      const prepared=input.items.map(it=>{const p=t.products.find(x=>Number(x.id)===Number(it.product_id)),q=qty(it.quantity);if(!p||Number(p.stock)<q)fail('جنس موجودی کافی ندارد.');const price=money(it.unit_price??p.sale_price);return {p,q,price,line:q*price};});
      const subtotal=sum(prepared,x=>x.line),cost=sum(prepared,x=>x.q*x.p.purchase_price),id=Math.max(0,...t.sales.map(x=>Number(x.id)))+1,invoice='BM-'+today().replaceAll('-','').slice(2)+'-'+Array.from(crypto.getRandomValues(new Uint8Array(3)),x=>x.toString(16).padStart(2,'0')).join('').toUpperCase(),date=input.sale_date||today();
      t.sales.push({id,invoice_no:invoice,customer_id:customer.id,customer_name:invoiceCustomerName||customer.name,sale_date:date,payment_type:payment,subtotal,cost_total:cost,note:input.note||null});
      for(const x of prepared){x.p.stock=Number(x.p.stock)-x.q;t.sale_items.push({id:Math.max(0,...t.sale_items.map(z=>Number(z.id)))+1,sale_id:id,product_id:x.p.id,quantity:x.q,unit_price:x.price,unit_cost:x.p.purchase_price,line_total:x.line});t.stock_movements.push({id:Math.max(0,...t.stock_movements.map(z=>Number(z.id)))+1,product_id:x.p.id,movement_type:'sale',quantity:-x.q,reference_id:id,description:'فروش '+invoice,movement_date:date});}
      if(payment==='credit')t.customer_ledger.push({id:Math.max(0,...t.customer_ledger.map(x=>Number(x.id)))+1,customer_id:customer.id,entry_date:date,description:'فروش قرضه '+invoice,debit:subtotal,credit:0,reference_type:'sale',reference_id:id});
      else t.cash_transactions.push({id:Math.max(0,...t.cash_transactions.map(x=>Number(x.id)))+1,type:'income',category:'فروش نقدی',amount:subtotal,transaction_date:date,description:'فاکتور '+invoice,related_customer_id:customer.id});
      await commit(t);return {success:true,invoice_no:invoice,total:subtotal,profit:subtotal-cost};
    }
    m=path.match(/^invoice\/(\d+)$/);
    if(m&&method==='GET'){
      const t=await tables(),sale=t.sales.find(x=>Number(x.id)===Number(m[1]));if(!sale)fail('فاکتور پیدا نشد.');
      const customer=t.customers.find(x=>Number(x.id)===Number(sale.customer_id))||{};
      return {success:true,sale:{...sale,customer_name:sale.customer_name||customer.name,customer_phone:customer.phone,customer_address:customer.address},items:t.sale_items.filter(x=>Number(x.sale_id)===Number(sale.id)).map(x=>{const p=t.products.find(p=>Number(p.id)===Number(x.product_id))||{};return {...x,product_code:p.code||'',product_name:p.name||'نامشخص',unit:p.unit||'عدد'};})};
    }
    if(path==='purchases'&&method==='GET')return ok((await tables()).purchases.sort((a,b)=>b.id-a.id).slice(0,100));
    if(path==='purchases'&&method==='POST'){
      const t=await tables();if(!String(input.supplier_name||'').trim()||!Array.isArray(input.items)||!input.items.length)fail('نام فروشنده و حداقل یک جنس ضروری است.');
      const prepared=input.items.map(it=>{const p=t.products.find(x=>Number(x.id)===Number(it.product_id)),q=qty(it.quantity),unit=money(it.unit_cost||0);if(!p)fail('جنس انتخاب‌شده پیدا نشد.');return {p,q,unit,line:q*unit};});
      const total=sum(prepared,x=>x.line),id=Math.max(0,...t.purchases.map(x=>Number(x.id)))+1,date=input.purchase_date||today(),supplier=String(input.supplier_name).trim(),payment=input.payment_type==='credit'?'credit':'cash';
      t.purchases.push({id,supplier_name:supplier,purchase_date:date,payment_type:payment,total,note:input.note||null});
      for(const x of prepared){const old=Number(x.p.stock),next=old+x.q;x.p.purchase_price=next?((old*Number(x.p.purchase_price)+x.q*x.unit)/next):x.unit;x.p.stock=next;t.purchase_items.push({id:Math.max(0,...t.purchase_items.map(z=>Number(z.id)))+1,purchase_id:id,product_id:x.p.id,quantity:x.q,unit_cost:x.unit,line_total:x.line});t.stock_movements.push({id:Math.max(0,...t.stock_movements.map(z=>Number(z.id)))+1,product_id:x.p.id,movement_type:'purchase',quantity:x.q,reference_id:id,description:'خرید از '+supplier,movement_date:date});}
      if(payment==='cash')t.cash_transactions.push({id:Math.max(0,...t.cash_transactions.map(x=>Number(x.id)))+1,type:'expense',category:'خرید نقدی',amount:total,transaction_date:date,description:'خرید از '+supplier});
      else t.supplier_ledger.push({id:Math.max(0,...t.supplier_ledger.map(x=>Number(x.id)))+1,supplier_name:supplier,entry_date:date,description:'خرید قرضه شماره '+id,debit:0,credit:total});
      await commit(t);return {success:true,purchase_id:id,total};
    }
    if(path==='customer-payments'&&method==='POST'){
      const t=await tables(),customer=t.customers.find(x=>Number(x.id)===Number(input.customer_id)),amount=money(input.amount),date=input.date||today();if(!customer||Number(customer.is_walk_in))fail('این مشتری برای دریافت قرضه معتبر نیست.');if(amount<=0)fail('مبلغ باید بیشتر از صفر باشد.');
      t.customer_ledger.push({id:Math.max(0,...t.customer_ledger.map(x=>Number(x.id)))+1,customer_id:customer.id,entry_date:date,description:input.description||'دریافت از مشتری',debit:0,credit:amount,reference_type:'receipt'});
      t.cash_transactions.push({id:Math.max(0,...t.cash_transactions.map(x=>Number(x.id)))+1,type:'income',category:'دریافت از مشتری',amount,transaction_date:date,description:input.description||'دریافت از مشتری',related_customer_id:customer.id});
      await commit(t);return {success:true};
    }
    if(path==='supplier-payments'&&method==='POST'){
      const t=await tables(),supplier=String(input.supplier_name||'').trim(),amount=money(input.amount),date=input.date||today();if(!supplier||amount<=0)fail('نام فروشنده و مبلغ معتبر ضروری است.');
      t.supplier_ledger.push({id:Math.max(0,...t.supplier_ledger.map(x=>Number(x.id)))+1,supplier_name:supplier,entry_date:date,description:input.description||'پرداخت به فروشنده',debit:amount,credit:0});
      t.cash_transactions.push({id:Math.max(0,...t.cash_transactions.map(x=>Number(x.id)))+1,type:'expense',category:'پرداخت به فروشنده',amount,transaction_date:date,description:'پرداخت به '+supplier});
      await commit(t);return {success:true};
    }
    if(path==='supplier-balances'&&method==='GET'){
      const t=await tables(),names=[...new Set(t.supplier_ledger.map(x=>x.supplier_name))];return ok(names.map(supplier_name=>({supplier_name,balance:sum(t.supplier_ledger.filter(x=>x.supplier_name===supplier_name),x=>Number(x.credit)-Number(x.debit))})));
    }
    if(path==='cashbook'&&method==='GET')return ok((await tables()).cash_transactions.sort((a,b)=>String(b.transaction_date).localeCompare(String(a.transaction_date))||b.id-a.id).slice(0,500));
    if(path==='expenses'&&method==='GET')return ok((await tables()).cash_transactions.filter(x=>x.type==='expense').sort((a,b)=>b.id-a.id).slice(0,100));
    if(path==='expenses'&&method==='POST'){
      const t=await tables(),amount=money(input.amount);if(amount<=0)fail('مبلغ باید بیشتر از صفر باشد.');
      t.cash_transactions.push({id:Math.max(0,...t.cash_transactions.map(x=>Number(x.id)))+1,type:'expense',category:String(input.category||'مصارف عمومی'),amount,transaction_date:input.date||today(),description:input.description||null});await commit(t);return {success:true};
    }
    if(path.startsWith('reports?')||path==='reports'){
      const query=new URLSearchParams(path.split('?')[1]||''),from=query.get('from')||today().slice(0,7)+'-01',to=query.get('to')||today();if(from>to)fail('بازه تاریخ معتبر نیست.');
      const t=await tables(),sales=t.sales.filter(x=>x.sale_date>=from&&x.sale_date<=to),expenses=t.cash_transactions.filter(x=>x.type==='expense'&&!['خرید نقدی','پرداخت به فروشنده'].includes(x.category)&&x.transaction_date>=from&&x.transaction_date<=to),cash=t.cash_transactions.filter(x=>x.transaction_date>=from&&x.transaction_date<=to);
      const gross=sum(sales,x=>Number(x.subtotal)-Number(x.cost_total)),expenseTotal=sum(expenses,x=>x.amount);
      return ok({from,to,invoices:sales.length,sales:sum(sales,x=>x.subtotal),cost:sum(sales,x=>x.cost_total),gross_profit:gross,expenses:expenseTotal,net_profit:gross-expenseTotal,net_cash:sum(cash,x=>x.type==='income'?x.amount:-Number(x.amount))});
    }
    if(path==='backup'&&method==='GET')return ok(await C.exportEncrypted(''));
    fail('مسیر مورد نظر پیدا نشد.');
  }
  root.BMLocalAPI=Object.freeze({request});
})(window);
